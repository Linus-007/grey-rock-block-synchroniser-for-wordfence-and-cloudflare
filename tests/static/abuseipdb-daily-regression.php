<?php
declare(strict_types=1);

namespace WPCF\FirewallSync {
  final class Config {
    public const SCHEDULER_WP_CRON = 'wp_cron';
    public static function get_schedule_method(array $options): string {
      return 'external';
    }
    public static function get_effective_options(): array {
      $id = $GLOBALS['site'];
      return ['abuseipdb_enabled' => true, 'abuseipdb_api_key' => 'fixture-' . $id,
        'abuseipdb_mode' => 'bulk', 'cloudflare_mode' => 'zone_access_rules',
        'cloudflare_zone_id' => str_repeat((string) $id, 32)];
    }
    public static function get_network_options(): array { return []; }
  }
}
namespace WPCF\FirewallSync\Services {
  final class DestinationLease {
    public static bool $held = false;
    public function __construct(private string $scope) {}
    public function acquire(): void {
      if ($this->scope !== 'abuseipdb-reporting' || self::$held) { throw new \RuntimeException('Invalid lease'); }
      self::$held = true;
    }
    public function release(): void { self::$held = false; }
  }
  final class AtomicFence {
    public static function run(callable $work, array $tables) {
      if (!DestinationLease::$held) { throw new \RuntimeException('Missing lease'); }
      return $work();
    }
  }
}
namespace WPCF\FirewallSync\Cloudflare {
  final class Client {
    public function __construct(string $token, private string $zone) {}
    public function get_current_blocked_ips(): ?array {
      if (\WPCF\FirewallSync\Services\DestinationLease::$held) { throw new \RuntimeException('Lease held during confirmation'); }
      $GLOBALS['zones'][] = $this->zone;
      return null; // Stop at the mocked membership boundary. No remote dispatch.
    }
  }
}
namespace WPCF\FirewallSync\AbuseIPDB {
  function error_log(string $text): bool { $GLOBALS['errors'][] = $text; return true; }
}
namespace {
  use WPCF\FirewallSync\AbuseIPDB\Reporter;
  use WPCF\FirewallSync\Services\DestinationLease;
  require __DIR__ . '/../../src/includes/AbuseIPDB/Reporter.php';
  require __DIR__ . '/../../src/includes/Services/SyncScheduler.php';
  const DAY_IN_SECONDS = 86400;
  function wp_clear_scheduled_hook($hook): int {
    $site = $GLOBALS['site'];
    $exists = isset($GLOBALS['scheduled'][$site][$hook]);
    unset($GLOBALS['scheduled'][$site][$hook]);
    return (int) $exists;
  }
  function wp_get_schedule($hook) {
    if (!wp_next_scheduled($hook)) { return false; }
    return $hook === 'firewall_sync_cleanup_event' ? 'hourly' : 'daily';
  }
  function add_action($hook, $callback): void { $GLOBALS['callbacks'][$GLOBALS['site']][$hook] = $callback; }
  function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$GLOBALS['site']][$hook] ?? false; }
  function wp_schedule_event($time, $period, $hook): void {
    $expected = $hook === 'firewall_sync_cleanup_event' ? 'hourly' : 'daily';
    if ($period !== $expected || wp_next_scheduled($hook)) { throw new RuntimeException('Invalid scheduling'); }
    $GLOBALS['scheduled'][$GLOBALS['site']][$hook] = $time;
  }
  function get_current_network_id(): int { return 1; }
  function get_sites($args): array { return [1, 2]; }
  function is_multisite(): bool { return true; }
  function switch_to_blog($id): void { $GLOBALS['stack'][] = $GLOBALS['site']; $GLOBALS['site'] = $id; }
  function restore_current_blog(): void { $GLOBALS['site'] = array_pop($GLOBALS['stack']); }
  function wp_json_encode($data): string { return json_encode($data, JSON_THROW_ON_ERROR); }
  function check_daily(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
  $wpdb = new class {
    public string $base_prefix = 'wp_', $last_error = '';
    public bool $fail = false;
    public array $scopes = [];
    public function prepare($sql, $scope, $network) {
      $this->scopes[] = $scope;
      return $sql;
    }
    public function query($sql) {
      if (!str_contains($sql, 'INNER JOIN')) { throw new RuntimeException('Unexpected query'); }
      return $this->fail ? false : 0;
    }
  };
  $zones = $errors = $scheduled = $callbacks = $stack = [];
  foreach ([1, 2] as $site) {
    Reporter::register();
    Reporter::register();
    check_daily((bool) wp_next_scheduled(Reporter::HOOK), 'Missing site schedule');
    $due = time() + 60;
    $scheduled[$site][Reporter::HOOK] = $due;
    \WPCF\FirewallSync\Services\SyncScheduler::reschedule();
    \WPCF\FirewallSync\Services\SyncScheduler::reschedule();
    check_daily(wp_next_scheduled(Reporter::HOOK) === $due,
      'Settings changes postponed daily reporting');
    check_daily((bool) wp_next_scheduled('firewall_sync_cleanup_event'),
      'Hourly cleanup schedule missing');
    $callbacks[$site][Reporter::HOOK]();
    check_daily(!$errors && !DestinationLease::$held && !$stack, 'Callback failed or leaked state');
  }
  check_daily($zones === [str_repeat('1', 32), str_repeat('2', 32)], 'Wrong destination or missing confirmation');
  check_daily($wpdb->scopes === [hash('sha256', 'fixture-1'), hash('sha256', 'fixture-2')], 'Wrong credential scope');
  $wpdb->fail = true;
  Reporter::daily();
  check_daily(count($errors) === 1 && !DestinationLease::$held && count($zones) === 2, 'Failure leaked lease or continued');
  $wpdb->fail = false;
  Reporter::daily();
  check_daily(count($errors) === 1 && count($zones) === 3 && !DestinationLease::$held, 'Recovery failed');
  \WPCF\FirewallSync\Services\SyncScheduler::deactivate();
  check_daily(wp_next_scheduled(Reporter::HOOK) === false,
    'Deactivation retained reporting event');
  check_daily(wp_next_scheduled('firewall_sync_cleanup_event') === false,
    'Deactivation retained cleanup event');
  echo "PASS GR-14 schedule preservation and deactivation\n";
  echo "PASS daily lease, site isolation, failure and recovery\n";
}
