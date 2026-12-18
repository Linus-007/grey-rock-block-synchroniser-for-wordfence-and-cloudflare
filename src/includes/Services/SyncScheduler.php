<?php

declare(strict_types=1);

namespace WPCF\FirewallSync\Services;

/*
 * Direct database access is intentional for synchronization-state queries
 * against the plugin's operational log and lease options. These values must remain
 * current and therefore are not object-cached.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */

use WPCF\FirewallSync\Cloudflare\Client;
use WPCF\FirewallSync\Config;

final class ExpiredCleanupWriteFailure extends \RuntimeException {}

final class SyncScheduler {
  public const RESULT_SUCCESS = 'success';
  public const RESULT_FAILURE = 'failure';
  public const RESULT_NOT_DUE = 'not_due';
  public const RESULT_DISABLED = 'disabled';

  private const HOOK = 'firewall_sync_cron_event';
  private const CLEANUP_HOOK = 'firewall_sync_cleanup_event';
  private const DELETE_BATCH_SIZE = 100;

  private const LOCK_OPTION = 'firewall_sync_is_running';
  private const LOCK_TTL_SECONDS = 900;

  private static string $lockOwnerToken = '';
  private static string $lockTable = '';
  private static bool $leaseLost = false;
  private const LAST_ATTEMPT_OPTION =
    'firewall_sync_last_attempt_timestamp';

  private const LAST_RESULT_OPTION =
    'firewall_sync_last_result';

  private const LAST_ERROR_OPTION =
    'firewall_sync_last_error';

  private static string $lastErrorMessage = '';
  private static ?array $lastReconciliationResult = null;

  public static function register(): void {
    add_action(
      self::HOOK,
      [self::class, 'run_scheduled_sync']
    );

    add_action(
      self::CLEANUP_HOOK,
      [self::class, 'run_cleanup']
    );

    add_filter(
      'cron_schedules',
      [self::class, 'custom_intervals']
    );

    self::schedule_events();
  }

  /**
   * Create or correct the synchronization and cleanup schedules.
   *
   * Synchronization follows the selected method and interval. Cleanup is
   * separate maintenance and remains hourly in every scheduling mode.
   */
  private static function schedule_events(): void {
    $options = Config::get_effective_options();
    $method = Config::get_schedule_method($options);

    if ($method === Config::SCHEDULER_WP_CRON) {
      self::ensure_event(
        self::HOOK,
        self::interval_key(
          Config::get_sync_interval_minutes($options)
        )
      );
    } else {
      wp_clear_scheduled_hook(self::HOOK);
    }

    self::ensure_event(self::CLEANUP_HOOK, 'hourly');
  }

  private static function ensure_event(
    string $hook,
    string $recurrence
  ): void {
    $next = wp_next_scheduled($hook);
    $current_recurrence = wp_get_schedule($hook);

    if (
      $next !== false
      && $current_recurrence !== $recurrence
    ) {
      wp_clear_scheduled_hook($hook);
      $next = false;
    }

    if ($next === false) {
      wp_schedule_event(time(), $recurrence, $hook);
    }
  }

  private static function interval_key(int $minutes): string {
    return match ($minutes) {
      1 => 'every_minute',
      5 => 'every_5_minutes',
      15 => 'every_15_minutes',
      default => 'hourly',
    };
  }

  public static function custom_intervals(array $schedules): array {
    $schedules['every_minute'] = [
      'interval' => MINUTE_IN_SECONDS,
      'display' => __(
        'Every Minute',
        'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
      ),
    ];

    $schedules['every_5_minutes'] = [
      'interval' => 5 * MINUTE_IN_SECONDS,
      'display' => __(
        'Every 5 Minutes',
        'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
      ),
    ];

    $schedules['every_15_minutes'] = [
      'interval' => 15 * MINUTE_IN_SECONDS,
      'display' => __(
        'Every 15 Minutes',
        'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
      ),
    ];

    return $schedules;
  }

  /**
   * Run a WP-Cron synchronization only when WP-Cron is selected.
   */
  public static function run_scheduled_sync(): void {
    self::run_if_due(Config::SCHEDULER_WP_CRON);
  }

  /**
   * Run only when the required scheduling method is selected and the
   * configured synchronization interval has elapsed.
   */
  public static function run_if_due(
    string $required_method = Config::SCHEDULER_EXTERNAL
  ): string {
    self::$lastErrorMessage = '';

    $options = Config::get_effective_options();

    if (Config::get_schedule_method($options) !== $required_method) {
      return self::RESULT_DISABLED;
    }

    if (!self::is_due($options)) {
      return self::RESULT_NOT_DUE;
    }

    return self::run_now()
      ? self::RESULT_SUCCESS
      : self::RESULT_FAILURE;
  }

  public static function is_due(?array $options = null): bool {
    $options = $options ?? Config::get_effective_options();
    $last_attempt = self::get_last_attempt_timestamp();

    if ($last_attempt <= 0) {
      return true;
    }

    $interval = (
      Config::get_sync_interval_minutes($options)
      * MINUTE_IN_SECONDS
    );

    return time() >= ($last_attempt + $interval);
  }

  public static function seconds_until_due(
    ?array $options = null
  ): int {
    $options = $options ?? Config::get_effective_options();
    $last_attempt = self::get_last_attempt_timestamp();

    if ($last_attempt <= 0) {
      return 0;
    }

    $interval = (
      Config::get_sync_interval_minutes($options)
      * MINUTE_IN_SECONDS
    );

    return max(
      0,
      ($last_attempt + $interval) - time()
    );
  }

  public static function get_last_attempt_timestamp(): int {
    return (int) get_option(self::LAST_ATTEMPT_OPTION, 0);
  }

  /**
   * Force an immediate synchronization regardless of scheduling mode.
   */
  public static function run_now(): bool {
    self::$lastErrorMessage = '';
    self::$lastReconciliationResult = null;

    if (!self::acquire_lock()) {
      return false;
    }

    try {
      self::assert_active_lease();
      AtomicFence::run(static fn () => AtomicFence::option(self::LAST_ATTEMPT_OPTION, false, true, time()), [], true);
      $success = self::execute_sync();
      self::persist_last_result($success);

      return $success;
    } catch (\Throwable) {
      if (self::$lastErrorMessage === '') {
        self::$lastErrorMessage = __('Synchronization stopped after an unexpected dependency failure. Retry after checking service and database health.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
      }
      self::persist_failure_if_owned();
      return false;
    } finally {
      self::release_lock();
      if (class_exists(\WPCF\FirewallSync\AbuseIPDB\Reporter::class)) { \WPCF\FirewallSync\AbuseIPDB\Reporter::flush(); }
    }
  }

  public static function get_last_persisted_result(): string {
    $result = get_option(self::LAST_RESULT_OPTION, '');

    return is_string($result) ? $result : '';
  }

  public static function get_last_persisted_error(): string {
    $error = get_option(self::LAST_ERROR_OPTION, '');

    return is_string($error) ? $error : '';
  }

  private static function persist_last_result(bool $success): void {
    if (!AtomicFence::active()) {
      AtomicFence::run(static fn () => self::persist_last_result($success), [], true);
      return;
    }

    self::assert_active_lease();
    AtomicFence::option(
      self::LAST_RESULT_OPTION, false, true,
      $success ? self::RESULT_SUCCESS : self::RESULT_FAILURE
    );

    AtomicFence::option(
      self::LAST_ERROR_OPTION, false, true,
      $success ? '' : self::$lastErrorMessage
    );
  }

  private static function persist_failure_if_owned(): void {
    if (self::$leaseLost) { return; }
    try { self::persist_last_result(false); } catch (\Throwable) {
      // Do not overwrite a replacement worker's result or hide the failure
      // behind a second dependency exception.
    }
  }

  public static function is_locked(): bool {
    global $wpdb;
    try {
      $lock = self::normalize_lock(self::read_lock($wpdb->options));
      return $lock !== null && !self::is_stale_lock($lock);
    } catch (\Throwable) {
      return true; // Unknown lease state must not enable an administrative action.
    }
  }

  private static function acquire_lock(): bool {
    try {
      return self::try_acquire_lock();
    } catch (\Throwable) {
      self::$lastErrorMessage = __('Synchronization lease storage is unavailable. Retry later.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
      return false;
    }
  }

  private static function try_acquire_lock(): bool {
    global $wpdb;

    // Do not replace a lease belonging to a nested invocation in this process.
    if (self::$lockOwnerToken !== '') {
      self::set_already_running_error();
      return false;
    }
    $new_lock = ['owner' => wp_generate_uuid4(), 'started_at' => self::lease_time()];
    $table = $wpdb->options;
    // add_option() is not a locking primitive: some supported core versions
    // update the value on duplicate key. Use the options table's unique key
    // without ever overwriting a concurrent insertion.
    $inserted = $wpdb->query($wpdb->prepare(
      "INSERT IGNORE INTO {$table} (option_name, option_value, autoload)
       VALUES (%s, %s, 'no')",
      self::LOCK_OPTION, maybe_serialize($new_lock)
    ));
    if ($inserted !== 1) {
      if ($inserted === false) {
        self::set_already_running_error();
        return false;
      }
      $existing_raw = self::read_lock($table);
      $existing_lock = self::normalize_lock($existing_raw);
      if ($existing_raw === null || ($existing_lock !== null && !self::is_stale_lock($existing_lock))) {
        self::set_already_running_error();
        return false;
      }
      $updated = $wpdb->query($wpdb->prepare(
        "UPDATE {$table} SET option_value = %s
         WHERE option_name = %s AND BINARY option_value = BINARY %s",
        maybe_serialize($new_lock), self::LOCK_OPTION, maybe_serialize($existing_raw)
      ));
      if ($updated !== 1) {
        self::set_already_running_error();
        return false;
      }
    }
    wp_cache_delete(self::LOCK_OPTION, 'options');
    wp_cache_delete('notoptions', 'options');
    self::$lockOwnerToken = $new_lock['owner'];
    self::$lockTable = $table;
    self::$leaseLost = false;
    return true;
  }

  private static function lease_time(): int {
    global $wpdb;
    $now = $wpdb->get_var('SELECT UNIX_TIMESTAMP()');
    if (($wpdb->last_error ?? '') !== '' || !is_numeric($now) || (int) $now <= 0) {
      throw new \RuntimeException('Synchronization lease clock is unavailable.');
    }
    return (int) $now;
  }

  /** Read authoritative storage, never a possibly stale object-cache entry. */
  private static function read_lock(string $table) {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare(
      "SELECT option_value FROM {$table} WHERE option_name = %s",
      self::LOCK_OPTION
    ));
    if (($wpdb->last_error ?? '') !== '') {
      throw new \RuntimeException('Synchronization lease storage is unavailable.');
    }
    return $raw === null ? null : maybe_unserialize($raw);
  }

  /**
   * Cooperative fence for an active scheduler invocation. An expired token
   * cannot be renewed, even if no replacement worker has acquired it yet.
   * This cannot revoke an HTTP request already dispatched to Cloudflare.
   */
  public static function fencing_leases(): array {
    if (self::$lockOwnerToken === '') { return []; }
    if (self::$leaseLost) { throw new \RuntimeException('Synchronization lease was lost.'); }
    return [['table' => self::$lockTable, 'key' => self::LOCK_OPTION,
      'owner' => self::$lockOwnerToken, 'ttl' => self::LOCK_TTL_SECONDS]];
  }

  public static function assert_active_lease(): void {
    if (AtomicFence::locked()) { return; }

    global $wpdb;
    if (self::$lockOwnerToken === '') {
      return; // Administrative workflows do not borrow a scheduler token.
    }
    if (self::$leaseLost) {
      throw new \RuntimeException('Synchronization lease was lost.');
    }
    try {
      $raw = self::read_lock(self::$lockTable);
      $lock = self::normalize_lock($raw);
      if ($lock === null || self::is_stale_lock($lock)
        || !hash_equals($lock['owner'], self::$lockOwnerToken)) {
        throw new \RuntimeException('Synchronization lease was lost.');
      }
      if (self::lease_time() - $lock['started_at'] >= intdiv(self::LOCK_TTL_SECONDS, 2)) {
        $table = self::$lockTable;
        $renewed = ['owner' => self::$lockOwnerToken, 'started_at' => self::lease_time()];
        $updated = $wpdb->query($wpdb->prepare(
          "UPDATE {$table} SET option_value = %s
           WHERE option_name = %s AND BINARY option_value = BINARY %s
             AND UNIX_TIMESTAMP() < %d",
          maybe_serialize($renewed), self::LOCK_OPTION, maybe_serialize($raw),
          $lock['started_at'] + self::LOCK_TTL_SECONDS
        ));
        if ($updated !== 1 || self::lease_time() >= $lock['started_at'] + self::LOCK_TTL_SECONDS) {
          throw new \RuntimeException('Synchronization lease renewal failed.');
        }
        wp_cache_delete(self::LOCK_OPTION, 'options');
      }
    } catch (\Throwable $error) {
      self::$leaseLost = true;
      throw $error;
    }
  }

  private static function release_lock(): void {
    global $wpdb;
    if (self::$lockOwnerToken === '') {
      return;
    }
    try {
      $raw = self::read_lock(self::$lockTable);
      $lock = self::normalize_lock($raw);
      if ($lock !== null && hash_equals($lock['owner'], self::$lockOwnerToken)) {
        $table = self::$lockTable;
        $wpdb->query($wpdb->prepare(
          "DELETE FROM {$table} WHERE option_name = %s AND BINARY option_value = BINARY %s",
          self::LOCK_OPTION, maybe_serialize($raw)
        ));
        wp_cache_delete(self::LOCK_OPTION, 'options');
      }
    } catch (\Throwable) {
      // Keep the row for expiration recovery when authoritative storage fails.
    } finally {
      self::$lockOwnerToken = '';
      self::$lockTable = '';
      self::$leaseLost = false;
    }
  }

  /**
   * Normalize both the new token lock and the legacy timestamp-only lock.
   *
   * @param mixed $raw_lock Raw option value.
   * @return array{owner:string,started_at:int}|null
   */
  private static function normalize_lock($raw_lock): ?array {
    if (is_array($raw_lock)) {
      $owner = (string) ($raw_lock['owner'] ?? '');
      $started_at = (int) ($raw_lock['started_at'] ?? 0);

      if ($owner === '' || $started_at <= 0) {
        return null;
      }

      return [
        'owner' => $owner,
        'started_at' => $started_at,
      ];
    }

    /*
     * Version 1.1.12 stored only a Unix timestamp. Treat it as a legacy
     * lock so an active pre-upgrade process remains protected.
     */
    $legacy_started_at = (int) $raw_lock;

    if ($legacy_started_at <= 0) {
      return null;
    }

    return [
      'owner' => 'legacy',
      'started_at' => $legacy_started_at,
    ];
  }

  /**
   * @param array{owner:string,started_at:int} $lock
   */
  private static function is_stale_lock(array $lock): bool {
    return (
      $lock['started_at'] <= 0
      || (self::lease_time() - $lock['started_at'])
        >= self::LOCK_TTL_SECONDS
    );
  }

  private static function set_already_running_error(): void {
    self::$lastErrorMessage = __(
      'Synchronization is already running.',
      'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
    );
  }

  private static function execute_sync(): bool {
    global $wpdb;
    $options = Config::get_effective_options();
    $token = $options['cloudflare_api_token'] ?? '';
    $zone = $options['cloudflare_zone_id'] ?? '';
    $mode = $options['cloudflare_mode'] ?? 'zone_access_rules';
    $account_id = $options['cloudflare_account_id'] ?? '';
    $list_name = $options['cloudflare_list_name'] ?? '';
    $legacy_list_id = $options['cloudflare_list_id'] ?? '';

    if (empty($token)) {
      self::$lastErrorMessage = __(
        'Cloudflare API Token is required.',
        'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
      );

      return false;
    }

    if ($mode === 'account_list') {
      if (
        empty($account_id)
        || (empty($list_name) && empty($legacy_list_id))
      ) {
        self::$lastErrorMessage = __(
          'Cloudflare Account ID and List Name are required.',
          'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
        );

        return false;
      }
    } elseif (empty($zone)) {
      self::$lastErrorMessage = __(
        'Cloudflare Zone ID is required.',
        'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
      );

      return false;
    }

    $client = new Client($token, $zone);
    if (!$client->coordinate_destination($mode, $account_id)) {
      self::$lastErrorMessage = $client->get_last_error_message();
      return false;
    }
    $list_id = '';
    $account_inventory = null;

    if ($mode === 'account_list') {
      $resolved_list_id = $client->resolve_account_list_id(
        $account_id,
        $list_name,
        $legacy_list_id
      );

      if ($resolved_list_id === null) {
        self::$lastErrorMessage =
          $client->get_last_error_message();

        return false;
      }

      $list_id = $resolved_list_id;
    }

    $allowed_ips = array_fill_keys(
      DnsAllowList::get_effective_allowed_ips(),
      true
    );

    if (
      !self::remove_allowed_ips_from_cloudflare(
        $client,
        $mode,
        $account_id,
        $list_id,
        array_keys($allowed_ips),
        $zone
      )
    ) {
      return false;
    }

    if ($mode === 'account_list') {
      $account_inventory = $client->get_current_account_list_ips(
        $account_id,
        $list_id
      );

      if ($account_inventory === null) {
        self::$lastErrorMessage = $client->get_last_error_message();
        return false;
      }
    }

    $cloudflare_set = array_fill_keys(
      $account_inventory ?? [],
      true
    );

    /*
     * Grey Rock supports the current Wordfence release only.
     *
     * Current Wordfence active IP blocks are retrieved through
     * wfBlock::ipBlocks(true). Removed Wordfence interfaces are
     * intentionally unsupported.
     */
    if (
      !class_exists('\\wfBlock')
      || !method_exists('\\wfBlock', 'ipBlocks')
      || !class_exists('\\wfDB')
      || !method_exists('\\wfDB', 'networkTable')
    ) {
      self::$lastErrorMessage = __(
        'Grey Rock requires the current Wordfence release. The required Wordfence interface is unavailable.',
        'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
      );

      return false;
    }

    $blocks = \wfBlock::ipBlocks(true);

    if (!is_array($blocks) || ($wpdb->last_error ?? '') !== '') {
      self::$lastErrorMessage = __(
        'Wordfence current IP-block evidence could not be read completely.',
        'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
      );

      return false;
    }

    /*
     * Key the batch by IP so active blocks and historical WAF events cannot
     * create duplicate Cloudflare operations.
     *
     * Track attributable Wordfence ownership separately from the Cloudflare
     * batch. An IP that is already present in Cloudflare may require no API
     * operation but must still establish current Wordfence ownership.
     */
    $batch_by_ip = [];
    $reporting_batch = [];
    $wordfence_owned_ips = [];
    $active_ips = [];

    foreach ($blocks as $block) {
      if (!$block instanceof \wfBlock) {
        self::$lastErrorMessage = __(
          'Wordfence returned an unexpected active-block entry.',
          'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
        );

        return false;
      }

      $ip = IpValidator::normalize_public_ip(
        (string) $block->ip
      ) ?? '';
      $reason = (string) $block->reason;
      $expiration = (int) $block->expiration;
      $blocked_time = (int) $block->blockedTime;
      $block_type = (int) $block->type;
      $is_permanent = (
        $expiration === \wfBlock::DURATION_FOREVER
      );
      $reset_watermark = ResetWatermarkStore::get($ip);
      $evidence_watermark = max(BlockLogger::get_synced_timestamp($ip), $reset_watermark);

      if ($reason === '') {
        $reason = __(
          'Unknown',
          'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
        );
      }

      /*
       * First decide whether this block belongs in the current Wordfence
       * desired state. Cloudflare synchronization suppression is evaluated
       * only after ownership has been established.
       */
      if (
        $ip === ''
        || !IpValidator::validate_public_ip($ip)
        || (
          !$is_permanent
          && $expiration > 0
          && time() >= $expiration
        )
        || isset($allowed_ips[$ip])
      ) {
        continue;
      }

      $record_local = true;

      if (
        is_multisite()
        && Config::uses_network_options()
        && self::requires_site_active_attribution($block_type)
      ) {
        $record_local = HistoricalBlockReader::
          has_active_block_evidence(
            $ip,
            $blocked_time,
            self::get_site_hosts()
          );

        if ($record_local === null) {
          self::$lastErrorMessage = __(
            'Wordfence active-block attribution evidence could not be read completely.',
            'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
          );

          return false;
        }
      }

      if ($block_type === \wfBlock::TYPE_RATE_THROTTLE) {
        if ($record_local) { self::audit($ip, 'skip', 'Wordfence throttle is not an IP block', $blocked_time); }
        continue;
      }
      $active_ips[$ip] = true;
      $expires_at = null;

      if (!$is_permanent && $expiration > 0) {
        $expires_at = wp_date(
          'Y-m-d H:i:s',
          $expiration,
          wp_timezone()
        );
      }

      if ($record_local) {
        $wordfence_owned_ips[$ip] = true;
      }

      // Reporting has its own incident stream: unchanged Cloudflare state
      // must not hide a genuinely new Wordfence incident for an existing IP.
      if (!empty($options['abuseipdb_enabled']) && $record_local && $blocked_time > $reset_watermark
        && class_exists(\WPCF\FirewallSync\AbuseIPDB\Evidence::class)) {
        $incident = \WPCF\FirewallSync\AbuseIPDB\Evidence::incident($ip, $blocked_time, 'active:' . $block_type,
          ($block_type === \wfBlock::TYPE_IP_MANUAL && empty($options['abuseipdb_manual'])) ? '' : $reason,
          $block_type === \wfBlock::TYPE_IP_MANUAL);
        if ($incident !== null) {
          $reporting_batch[] = ['ip' => $ip, 'record_local' => true, 'evidence' => $blocked_time, 'reporting' => [$incident]];
        }
      }

      // Complete inventory is the membership authority. A present entry
      // still needs local attribution and its current expiration refreshed.
      $suppressed = $mode === 'account_list'
        ? (($reset_watermark > 0 && !self::active_evidence_is_newer($blocked_time, $reset_watermark))
          || (!isset($cloudflare_set[$ip]) && $evidence_watermark > 0
            && !self::active_evidence_is_newer($blocked_time, $evidence_watermark)))
        : BlockLogger::has_synced($ip);
      if ($mode !== 'account_list' && $suppressed && $record_local
        && !BlockLogger::refresh_expiration($ip, $expires_at)) {
        self::$lastErrorMessage = __('Grey Rock could not refresh the block expiration.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
        return false;
      }
      // The retry limit bounds mutations. Proven present membership can
      // recover failed local state without another Cloudflare mutation.
      $retry_limited = BlockLogger::is_blacklisted($ip)
        && !($mode === 'account_list' && isset($cloudflare_set[$ip]));
      if ($suppressed || $retry_limited) {
        if ($record_local) {
          self::audit($ip, 'skip', $suppressed ? 'active evidence already handled or reset' : 'retry limit reached', $blocked_time);
        }
        continue;
      }
      if ($record_local) {
        self::audit($ip, 'detection', 'current Wordfence IP block', $blocked_time);
      }

      $batch_by_ip[$ip] = [
        'ip' => $ip,
        'reason' => (string) $reason,
        'expires_at' => $expires_at,
        'record_local' => $record_local,
        'evidence' => $blocked_time,
        'present' => isset($cloudflare_set[$ip]),
      ];
    }

    $lookback_hours = (int) (
      $options['historical_lookback_hours'] ?? 24
    );

    $minimum_events = (int) (
      $options['historical_minimum_events'] ?? 1
    );

    $historical_audit = [];
    $historical_blocks = HistoricalBlockReader::get_candidates(
      $lookback_hours,
      $minimum_events,
      self::get_site_hosts(),
      [],
      $active_ips,
      static function (string $ip, string $outcome, string $reason, int $evidence, int $source_id = 0) use (&$historical_audit, $allowed_ips): void {
        if (isset($allowed_ips[$ip])) { $outcome = 'skip'; $reason = 'trusted address excluded from forwarding'; }
        $historical_audit[] = [$ip, $outcome, $reason, $evidence, $source_id];
        if (count($historical_audit) >= 50 && class_exists(AuditLog::class)) {
          try { AuditLog::record_many($historical_audit); }
          catch (\RuntimeException $error) {
            self::$lastErrorMessage = __('Historical audit persistence failed; synchronisation is incomplete.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
            throw $error;
          }
          $historical_audit = [];
        }
      }
    );

    if ($historical_blocks === null) {
      self::$lastErrorMessage = __(
        'Wordfence historical WAF evidence could not be read completely.',
        'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
      );
      return false;
    }

    if (class_exists(AuditLog::class)) {
      try { AuditLog::record_many($historical_audit); }
      catch (\RuntimeException $error) {
        self::$lastErrorMessage = __('Historical audit persistence failed; synchronisation is incomplete.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
        throw $error;
      }
    }

    foreach ($historical_blocks as $historical_block) {
      $ip = (string) ($historical_block['ip'] ?? '');
      $event_count = (int) (
        $historical_block['event_count'] ?? 0
      );
      $latest_event = (int) (
        $historical_block['latest_event'] ?? 0
      );

      if (
        $ip === ''
        || !IpValidator::validate_public_ip($ip)
        || isset($allowed_ips[$ip])
      ) {
        self::audit($ip, 'skip', 'invalid or trusted address', $latest_event);
        continue;
      }

      /*
       * Historical evidence is part of the current Wordfence desired state
       * even when the address is already synchronized or already represented
       * by an active-block batch entry.
       */
      $wordfence_owned_ips[$ip] = true;
      if (!empty($options['abuseipdb_enabled']) && !empty($historical_block['reporting'])) {
        $reporting_batch[] = ['ip' => $ip, 'record_local' => true, 'evidence' => $latest_event, 'reporting' => $historical_block['reporting']];
      }

      if (isset($batch_by_ip[$ip]) || isset($active_ips[$ip])) {
        if (isset($batch_by_ip[$ip])) { $batch_by_ip[$ip]['record_local'] = true; }
        self::audit($ip, 'skip', 'historical evidence covered by current IP block', $latest_event);
        continue;
      }
      $expires_at = null;

      if ($latest_event > 0) {
        $expires_at = wp_date(
          'Y-m-d H:i:s',
          $latest_event + (
            $lookback_hours * HOUR_IN_SECONDS
          ),
          wp_timezone()
        );
      }

      $suppressed = $mode === 'account_list'
        ? (!isset($cloudflare_set[$ip]) && $latest_event <= BlockLogger::get_synced_timestamp($ip))
        : BlockLogger::has_synced($ip);
      // The retry limit bounds mutations. Proven present membership can
      // recover failed local state without another Cloudflare mutation.
      $retry_limited = BlockLogger::is_blacklisted($ip)
        && !($mode === 'account_list' && isset($cloudflare_set[$ip]));
      if ($suppressed && $mode !== 'account_list' && $expires_at !== null
        && !BlockLogger::refresh_expiration($ip, $expires_at)) {
        self::$lastErrorMessage = __('Grey Rock could not refresh the historical block expiration.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
        return false;
      }
      if ($suppressed || $retry_limited) {
        self::audit($ip, 'skip', $suppressed ? 'historical evidence already handled; no newer evidence' : 'retry limit reached', $latest_event);
        continue;
      }

      $batch_by_ip[$ip] = [
        'ip' => $ip,
        'record_local' => true,
        'evidence' => $latest_event,
        'present' => isset($cloudflare_set[$ip]),
        'reason' => sprintf(
          /* translators: %d: number of blocked WAF events */
          _n(
            'Wordfence historical WAF block: %d event',
            'Wordfence historical WAF block: %d events',
            $event_count,
            'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
          ),
          $event_count
        ),
        'expires_at' => $expires_at,
      ];
    }

    foreach (array_keys($wordfence_owned_ips) as $ip) {
      self::assert_active_lease();
      if (isset($batch_by_ip[$ip])) {
        $batch_by_ip[$ip]['ownership_changed'] = !BlockOwnership::has(
          $ip,
          BlockOwnership::OWNER_WORDFENCE
        );
      }
      if (
        !BlockOwnership::add(
          $ip,
          BlockOwnership::OWNER_WORDFENCE
        )
      ) {
        self::$lastErrorMessage = sprintf(
          /* translators: %s: IP address. */
          __(
            'Grey Rock could not record current Wordfence ownership for %s.',
            'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
          ),
          $ip
        );

        return false;
      }
    }

    if (
      !self::reconcile_wordfence_ownership(
        $client,
        $mode,
        $account_id,
        $list_id,
        $wordfence_owned_ips
      )
    ) {
      return false;
    }

    $batch = array_values($batch_by_ip);

    if ($mode === 'account_list') {
      $failed = self::synchronize_account_list_batch(
        $client,
        $account_id,
        $list_id,
        $batch
      );
    } else {
      $cloudflare_batch = array_map(
        static function (array $entry): array {
          return [
            'ip' => $entry['ip'],
            'reason' => $entry['reason'],
          ];
        },
        $batch
      );

      $failed = $client->batch_block($cloudflare_batch);
    }

    if ($mode !== 'account_list') {
      $failed = self::record_batch_results($batch, $failed, $client->get_retryable_failed_ips());
    }

    if (class_exists(\WPCF\FirewallSync\AbuseIPDB\Reporter::class)) {
      $confirmed = array_values(array_filter($reporting_batch, static fn ($entry) => !in_array($entry['ip'], $failed, true)));
      foreach ($confirmed as &$report_entry) { $report_entry['link_log'] = isset($batch_by_ip[$report_entry['ip']]); }
      unset($report_entry);
      \WPCF\FirewallSync\AbuseIPDB\Reporter::defer($client, $options, $list_id, $confirmed);
    }
    self::assert_active_lease();
    AtomicFence::run(static fn () => AtomicFence::option(
      'firewall_sync_last_run', false, true,
      AtomicFence::mysql_time()
    ), [], true);

    if (!empty($failed)) {
      $client_error = $client->get_last_error_message();

      self::$lastErrorMessage = $client_error !== ''
        ? $client_error
        : (
          self::$lastErrorMessage !== ''
            ? self::$lastErrorMessage
            : sprintf(
              /* translators: %d: number of failed IP addresses */
              __(
                '%d IP address could not be synchronized.',
                'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
              ),
              count($failed)
            )
        );

      return false;
    }

    if (
      $mode === 'account_list'
      && (!is_multisite() || !Config::uses_network_options())
    ) {
      $post_inventory = $client->get_current_account_list_ips(
        $account_id,
        $list_id,
        true
      );

      if ($post_inventory === null) {
        self::$lastErrorMessage = $client->get_last_error_message();
        return false;
      }

      $reconciliation = Reconciler::run(
        $client,
        $options,
        $post_inventory
      );
      self::$lastReconciliationResult = $reconciliation;

      if (empty($reconciliation['complete'])) {
        self::$lastErrorMessage = (string) (
          $reconciliation['error']
          ?? __('Reconciliation failed.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare')
        );
        return false;
      }
    }

    return true;
  }

  private static function audit(string $ip, string $outcome, string $reason, int $evidence, int $source_id = 0): void {
    // Isolated legacy unit harnesses load services individually. The plugin
    // autoloader always supplies this service in WordPress.
    if (class_exists(AuditLog::class)) {
      try { AuditLog::record($ip, $outcome, $reason, $evidence, $source_id); }
      catch (\RuntimeException $error) {
        self::$lastErrorMessage = __('Historical audit persistence failed; synchronisation is incomplete.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
        throw $error;
      }
    }
  }

  /** @return array<int, string> */
  private static function get_site_hosts(): array {
    $hosts = [];

    foreach ([home_url('/'), site_url('/')] as $url) {
      $host = wp_parse_url($url, PHP_URL_HOST);

      if (is_string($host) && $host !== '') {
        $hosts[] = strtolower(rtrim($host, '.'));
      }
    }

    return array_values(array_unique($hosts));
  }

  private static function requires_site_active_attribution(
    int $block_type
  ): bool {
    return in_array(
      $block_type,
      [
        \wfBlock::TYPE_RATE_BLOCK,
        \wfBlock::TYPE_RATE_THROTTLE,
        \wfBlock::TYPE_IP_AUTOMATIC_TEMPORARY,
      ],
      true
    );
  }

  private static function active_evidence_is_newer(
    int $blocked_time,
    int $watermark
  ): bool {
    return $blocked_time > 0 && $blocked_time > $watermark;
  }

  private static function synchronize_account_list_batch(
    Client $client,
    string $account_id,
    string $list_id,
    array $batch
  ): array {
    $failed = $client->batch_add_ips_to_account_list(
      $account_id,
      $list_id,
      $batch
    );

    return self::record_batch_results($batch, $failed, $client->get_retryable_failed_ips());
  }

  private static function record_batch_results(
    array $batch,
    array $failed,
    array $retryable = []
  ): array {
    foreach ($batch as $entry) {
      self::assert_active_lease();
      $record_local = !array_key_exists(
        'record_local',
        $entry
      ) || (bool) $entry['record_local'];

      $log_reason = 'sync: ' . $entry['reason'];

      if (in_array($entry['ip'], $failed, true)) {
        if ($record_local) { self::audit($entry['ip'], 'failure', 'Cloudflare operation failed or is unresolved', (int) ($entry['evidence'] ?? 0)); }
        if (
          $record_local
          && !BlockLogger::mark_failed(
            $entry['ip'],
            $log_reason,
            $entry['expires_at'],
            !in_array($entry['ip'], $retryable, true)
          )
        ) {
          self::$lastErrorMessage = sprintf(
            /* translators: %s: IP address. */
            __(
              'Grey Rock could not record the failed synchronization state for %s.',
              'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
            ),
            $entry['ip']
          );
        }

        continue;
      }

      if (!$record_local) {
        continue;
      }

      try {
        $state_changed = false;
        $state_stored = BlockLogger::log($entry['ip'], $log_reason, $entry['expires_at'], $state_changed);
      } catch (\RuntimeException) {
        $state_stored = false;
      }
      if (!$state_stored) {
        self::$lastErrorMessage = sprintf(
          /* translators: %s: IP address. */
          __(
            'Cloudflare synchronized %s, but Grey Rock could not record the local synchronization state.',
            'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
          ),
          $entry['ip']
        );

        self::audit($entry['ip'], 'failure', 'Cloudflare succeeded; local state could not be stored', (int) ($entry['evidence'] ?? 0));
        if (!in_array($entry['ip'], $failed, true)) {
          $failed[] = $entry['ip'];
        }

        continue;
      }

      if (empty($entry['present']) || $state_changed || !empty($entry['ownership_changed'])) {
        self::audit($entry['ip'], 'success', !empty($entry['present']) ? 'Cloudflare membership confirmed; local state refreshed' : 'Cloudflare membership established; local state stored', (int) ($entry['evidence'] ?? 0));
      }
      if (!is_multisite() || !Config::uses_network_options()) {
        ResetWatermarkStore::clear($entry['ip']);
      }
    }

    return $failed;
  }

  /**
   * Reconcile previously recorded Wordfence ownership against the complete
   * Wordfence desired set from the current successful evidence evaluation.
   *
   * Ownership is removed before deciding whether Cloudflare may be changed.
   * A Cloudflare block is deleted only when no other legitimate owner for the
   * effective destination remains.
   *
   * @param array<string, true> $desired_ips
   */
  private static function reconcile_wordfence_ownership(
    Client $client,
    string $mode,
    string $account_id,
    string $list_id,
    array $desired_ips
  ): bool {
    $previous_ips = BlockOwnership::get_ips_for_owner(
      BlockOwnership::OWNER_WORDFENCE
    );

    foreach ($previous_ips as $ip) {
      self::assert_active_lease();
      $ip = IpValidator::normalize_public_ip((string) $ip);

      if (
        $ip === null
        || isset($desired_ips[$ip])
      ) {
        continue;
      }

      $shared_destination = is_multisite() && Config::uses_network_options();
      $has_other_owner = !$shared_destination
        && BlockOwnershipResolver::has_other_owner_after_wordfence_removal($ip);


      /*
       * An inheriting multisite site must never delete from the shared
       * Cloudflare destination before every inheriting site has completed its
       * evidence evaluation.
       *
       * Retain the existing BlockLogger row temporarily even after this
       * site's Wordfence ownership is removed. It is provenance that the
       * shared Cloudflare entry was Grey Rock-managed. NetworkSynchronizer
       * evaluates ownership across every inheriting site, removes the shared
       * Cloudflare entry only when no owner remains, and then clears stale
       * synchronization rows.
       */
      if ($shared_destination || $has_other_owner) {
        if (!BlockOwnership::remove($ip, BlockOwnership::OWNER_WORDFENCE)) {
          self::$lastErrorMessage = sprintf(
            /* translators: %s: IP address of the Wordfence block. */
            __('Grey Rock could not clear stale Wordfence ownership for %s.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'),
            $ip
          );
          return false;
        }
        continue;
      }

      $retired_ids = [];
      $removed = $mode === 'account_list'
        ? $client->remove_ip_from_account_list(
          $account_id,
          $list_id,
          $ip
        )
        : $client->delete_block($ip, true, $zone_deleted, $retired_ids);

      if (!$removed) {
        $client_error = $client->get_last_error_message();

        self::$lastErrorMessage = $client_error !== ''
          ? $client_error
          : sprintf(
            /* translators: %s: IP address. */
            __(
              'Stale Wordfence block %s could not be removed from Cloudflare.',
              'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
            ),
            $ip
          );

        return false;
      }

      try {
        global $wpdb;
        $zone = (string) (Config::get_effective_options()['cloudflare_zone_id'] ?? '');
        $finalized = AtomicFence::run(static function () use ($ip, $zone, $retired_ids): bool {
          if (!BlockOwnership::remove($ip, BlockOwnership::OWNER_WORDFENCE)
            || !ResetWatermarkStore::set($ip, time())
            || !BlockLogger::remove($ip)) {
            return false;
          }
          return !$retired_ids || ZoneRuleOwnershipStore::retire($zone, $ip, $retired_ids);
        }, [$wpdb->prefix . BlockOwnership::TABLE, $wpdb->prefix . BlockLogger::TABLE]);
        if (!$finalized) { throw new \RuntimeException('Local withdrawal failed.'); }
      } catch (\Throwable $error) {
        self::$lastErrorMessage = sprintf(
          /* translators: %s: IP address of the Wordfence block. */
          __('Cloudflare removed stale Wordfence block %s, but Grey Rock could not finalize local cleanup.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'),
          $ip
        );
        return false;
      }

    }

    return true;
  }

  /**
   * Remove exact trusted addresses from the configured Cloudflare
   * block destination before processing new block candidates.
   *
   * @param array<int, string> $allowed_ips Exact public addresses.
   */
  private static function remove_allowed_ips_from_cloudflare(
    Client $client,
    string $mode,
    string $account_id,
    string $list_id,
    array $allowed_ips,
    string $zone
  ): bool {
    foreach ($allowed_ips as $ip) {
      if (!IpValidator::validate_public_ip($ip)) {
        continue;
      }

      // The explicit administrator allow list covers all exact blocks,
      // including legacy rules. Only retire proof captured before the request.
      $proof = $mode === 'account_list' ? [] : ZoneRuleOwnershipStore::ids($zone, $ip);
      $removed = $mode === 'account_list'
        ? $client->remove_ip_from_account_list(
          $account_id,
          $list_id,
          $ip
        )
        : $client->delete_block($ip);

      if (!$removed) {
        $client_error = $client->get_last_error_message();

        self::$lastErrorMessage = $client_error !== ''
          ? $client_error
          : sprintf(
            /* translators: %s: trusted IP address. */
            __(
              'Trusted address %s could not be removed from the Cloudflare block destination.',
              'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
            ),
            $ip
          );

        return false;
      }

      // Site logs may span multiple blogs. Keep proof until every removal succeeds.
      if (!self::remove_allowed_ip_from_logs($ip)
        || ($proof && !ZoneRuleOwnershipStore::retire($zone, $ip, $proof))) {
        self::$lastErrorMessage = sprintf(
          /* translators: %s: trusted IP address. */
          __(
            'Cloudflare removed trusted address %s, but Grey Rock could not clear its local synchronization record.',
            'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'
          ),
          $ip
        );

        return false;
      }
    }

    return true;
  }

  /**
   * Clear local synchronization records for a trusted address.
   *
   * Network configuration is shared by every inheriting site.
   * All site-local records must therefore be removed when the
   * shared allow-list entry becomes effective.
   */
  private static function remove_allowed_ip_from_logs(
    string $ip
  ): bool {
    if (
      !is_multisite()
      || !Config::uses_network_options()
    ) {
      return BlockLogger::remove($ip);
    }

    $removed = true;

    foreach (get_sites(['fields' => 'ids', 'number' => 0, 'network_id' => get_current_network_id()]) as $blog_id) {
      switch_to_blog((int) $blog_id);

      try {
        if (!Config::uses_network_options()) { continue; }
        if (!BlockLogger::remove($ip)) {
          $removed = false;
        }
      } finally {
        restore_current_blog();
      }
    }

    return $removed;
  }

  public static function get_last_error_message(): string {
    return self::$lastErrorMessage;
  }

  public static function get_last_reconciliation_result(): ?array {
    return self::$lastReconciliationResult;
  }

  public static function run_cleanup(): array {
    /*
     * A site inheriting Network Admin settings may share its Cloudflare
     * destination with other sites. Its local log cannot determine whether
     * another site still requires an address, so it must not delete entries
     * from that shared destination.
     */
    if (is_multisite() && Config::uses_network_options()) {
      return self::cleanup_result(
        false,
        [],
        __('Shared inherited cleanup is unavailable.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare')
      );
    }

    if (!self::acquire_lock()) {
      return self::cleanup_result(false, [], self::$lastErrorMessage);
    }
    try {
      $result = self::execute_cleanup();
      if (!$result['complete']) {
        self::$lastErrorMessage = $result['error'];
        self::persist_failure_if_owned();
      }
      return $result;
    } catch (\Throwable) {
      self::$lastErrorMessage = __('Cleanup stopped after an unexpected dependency failure. Local records were retained where cleanup was not confirmed.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
      self::persist_failure_if_owned();
      return self::cleanup_result(false, [], self::$lastErrorMessage);
    } finally {
      self::release_lock();
    }
  }

  private static function execute_cleanup(): array {
    global $wpdb;

    $options = Config::get_effective_options();
    $token = $options['cloudflare_api_token'] ?? '';
    $zone = $options['cloudflare_zone_id'] ?? '';
    $mode = $options['cloudflare_mode'] ?? 'zone_access_rules';
    $account_id = $options['cloudflare_account_id'] ?? '';
    $list_name = $options['cloudflare_list_name'] ?? '';
    $legacy_list_id = $options['cloudflare_list_id'] ?? '';

    if (empty($token)) {
      return self::cleanup_result(false, [], __('Cloudflare API Token is required.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'));
    }

    if ($mode === 'account_list') {
      if (
        empty($account_id)
        || (empty($list_name) && empty($legacy_list_id))
      ) {
        return self::cleanup_result(false, [], __('Cloudflare Account ID and List Name are required.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'));
      }
    } elseif (empty($zone)) {
      return self::cleanup_result(false, [], __('Cloudflare Zone ID is required.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare'));
    }

    $client = new Client($token, $zone);
    if (!$client->coordinate_destination($mode, $account_id)) {
      return self::cleanup_result(false, [], $client->get_last_error_message());
    }
    $list_id = '';

    if ($mode === 'account_list') {
      $resolved_list_id = $client->resolve_account_list_id(
        $account_id,
        $list_name,
        $legacy_list_id
      );

      if ($resolved_list_id === null) {
        return self::cleanup_result(false, [], $client->get_last_error_message());
      }

      $list_id = $resolved_list_id;
    }

    $table = $wpdb->prefix . BlockLogger::TABLE;
    $current_time = current_time('mysql');
    $last_id = 0;
    $removed_ips = [];
    $cleanup_error = '';

    try {
      do {
        $rows = $wpdb->get_results(
          $wpdb->prepare(
            "SELECT id, ip
             FROM {$table}
             WHERE id > %d
               AND synced_at IS NOT NULL
               AND fail_count = 0
               AND expires_at IS NOT NULL
               AND expires_at < %s
             ORDER BY id ASC
             LIMIT %d",
            $last_id,
            $current_time,
            self::DELETE_BATCH_SIZE
          ),
          ARRAY_A
        );

        if (!is_array($rows) || ($wpdb->last_error ?? '') !== '') {
          $cleanup_error = __('Expired synchronization records could not be read completely. Cleanup was stopped.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
          break;
        }

        foreach ($rows as $row) {
          self::assert_active_lease();
          $row_id = (int) ($row['id'] ?? 0);
          $ip = IpValidator::normalize_public_ip(
            (string) ($row['ip'] ?? '')
          );

          if ($row_id > $last_id) {
            $last_id = $row_id;
          }

          if ($ip === null) {
            continue;
          }

          // An expired Wordfence log must never expire independent manual ownership.
          if (BlockOwnership::has($ip, BlockOwnership::OWNER_MANUAL)) {
            continue;
          }

          $zone_deleted = false;
          $retired_ids = [];
          $deleted = $mode === 'account_list'
            ? $client->remove_ip_from_account_list(
              $account_id,
              $list_id,
              $ip
            )
            : $client->delete_block($ip, true, $zone_deleted, $retired_ids);

          /*
           * Retain the ownership record when deletion fails so a later cleanup
           * can retry instead of losing track of the Cloudflare entry.
           */
          if (!$deleted) {
            $cleanup_error = $client->get_last_error_message();
            break 2;
          }

          $local_cleanup = self::finalize_expired_local_cleanup(
            $table,
            $row_id,
            $ip,
            time(),
            $mode === 'account_list' ? '' : $zone,
            $retired_ids
          );

          if (!$local_cleanup['complete']) {
            $cleanup_error = (string) $local_cleanup['error'];
            break 2;
          }

          if ($mode === 'account_list' || $zone_deleted) {
            $removed_ips[] = $ip;
          }
        }
      } while (count($rows) === self::DELETE_BATCH_SIZE);
    } catch (\Throwable) {
      $cleanup_error = __('Cleanup stopped after an unexpected dependency failure. Completed removals are listed; unconfirmed records were retained.', 'grey-rock-block-synchroniser-for-wordfence-and-cloudflare');
    }


    return self::cleanup_result(
      $cleanup_error === '',
      $removed_ips,
      $cleanup_error
    );
  }

  private static function finalize_expired_local_cleanup(
    string $table,
    int $row_id,
    string $ip,
    int $reset_at,
    string $zone = '',
    array $retired_ids = []
  ): array {
    if (!AtomicFence::active()) {
      try {
        return AtomicFence::run(static fn () => self::finalize_expired_local_cleanup($table, $row_id, $ip, $reset_at, $zone, $retired_ids), [$table]);
      } catch (ExpiredCleanupWriteFailure $error) {
        return self::cleanup_result(false, [], 'Local cleanup failed; the synchronization record was retained.');
      }
    }

    global $wpdb;

    self::assert_active_lease();
    if (!ResetWatermarkStore::set($ip, $reset_at)) {
      throw new ExpiredCleanupWriteFailure('Could not store the cleanup reset watermark.');
    }

    self::assert_active_lease();
    if ($wpdb->delete(
      $table,
      ['id' => $row_id],
      ['%d']
    ) === false) {
      throw new ExpiredCleanupWriteFailure('Could not remove the expired synchronization record.');
    }

    if ($retired_ids && !ZoneRuleOwnershipStore::retire($zone, $ip, $retired_ids)) {
      throw new ExpiredCleanupWriteFailure('Zone rule ownership could not be retired.');
    }

    return self::cleanup_result(true, [$ip], '');
  }

  private static function cleanup_result(
    bool $complete,
    array $removed_ips,
    string $error
  ): array {
    return [
      'complete' => $complete,
      'removed' => $removed_ips,
      'error' => $error,
    ];
  }

  /**
   * Replace schedules using the currently effective configuration.
   */
  public static function reschedule(): void {
    // Preserve the independent daily reporting deadline when settings change.
    self::schedule_events();
    if (class_exists(\WPCF\FirewallSync\AbuseIPDB\Reporter::class)) { \WPCF\FirewallSync\AbuseIPDB\Reporter::register(); }
  }

  public static function deactivate(): void {
    wp_clear_scheduled_hook(self::HOOK);
    wp_clear_scheduled_hook(self::CLEANUP_HOOK);
    wp_clear_scheduled_hook('firewall_sync_abuseipdb_daily');
  }
}
