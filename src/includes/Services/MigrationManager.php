<?php

declare(strict_types=1);

namespace WPCF\FirewallSync\Services;


/*
 * Direct database access is intentional during controlled migration
 * of the plugin's own table. Migration results must not be cached.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
 * phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
 */
use WPCF\FirewallSync\Config;
use WPCF\FirewallSync\Plugin;

final class MigrationManager {
  public static function run(?string $from_version): void {
    $to_version = Plugin::get_version();
    if (version_compare($to_version, '1.3.17', '>=') && ($from_version === null || version_compare($from_version, '1.3.17', '<'))) {
      \WPCF\FirewallSync\AbuseIPDB\Reporter::create_tables();
    }
    if (version_compare($to_version, '1.3.14', '>=') && ($from_version === null || version_compare($from_version, '1.3.14', '<'))) {
      AuditLog::create_table();
    }

    if (
      $from_version === null
      || version_compare($from_version, '1.0.0', '<')
    ) {
      self::migrate_to_1_0_0();
    }

    if (
      version_compare($to_version, '1.1.0', '>=')
      && (
        $from_version === null
        || version_compare($from_version, '1.1.0', '<')
      )
    ) {
      self::migrate_to_1_1_0();
    }

    if (
      version_compare($to_version, '1.1.1', '>=')
      && (
        $from_version === null
        || version_compare($from_version, '1.1.1', '<')
      )
    ) {
      self::migrate_to_1_1_1();
    }

    if (
      version_compare($to_version, '1.3.8', '>=')
      && (
        $from_version === null
        || version_compare($from_version, '1.3.8', '<')
      )
    ) {
      self::migrate_to_1_3_8();
    }
  }

  private static function migrate_to_1_0_0(): void {
    self::prepare_log();
  }

  /**
   * Preserve configurations created before network inheritance existed.
   */
  private static function migrate_to_1_1_0(): void {
    $options = Config::get_site_options();

    if (!self::has_existing_configuration($options)) {
      return;
    }

    if (!isset($options['configuration_source'])) {
      $options['configuration_source'] = Config::SOURCE_SITE;
      update_option(Config::SITE_OPTION, $options);
      if ((Config::get_site_options()['configuration_source'] ?? null) !== Config::SOURCE_SITE) {
        throw new \RuntimeException('Grey Rock could not preserve the site configuration source.');
      }
    }
  }

  /**
   * Repair synchronization state and apply the retry-safe table schema.
   */
  private static function migrate_to_1_1_1(): void {
    global $wpdb;

    self::prepare_log();

    $table = $wpdb->prefix . BlockLogger::TABLE;

    /*
     * Older failed rows received a synced_at timestamp from the former
     * column default. Mark those rows as unsynchronized so retries work.
     */
    $updated = $wpdb->query(
      "UPDATE {$table}
       SET synced_at = NULL
       WHERE fail_count > 0"
    );
    if ($updated === false || $wpdb->last_error !== '') {
      throw new \RuntimeException('Grey Rock could not repair legacy synchronisation rows.');
    }
  }

  /**
   * Add explicit block ownership tracking.
   *
   * Existing synchronization rows are intentionally not backfilled. Their
   * historical source cannot be proven safely from the synchronization row
   * alone. Current owners are established by subsequent operations.
   */
  private static function migrate_to_1_3_8(): void {
    BlockOwnership::create_table();
    self::verify_schema(BlockOwnership::TABLE, ['ip', 'owner', 'created_at'], [
      'PRIMARY' => ['ip', 'owner'],
    ]);
  }

  private static function prepare_log(): void {
    BlockLogger::create_table();
    self::verify_schema(BlockLogger::TABLE, [
      'id', 'ip', 'reason', 'created_at', 'synced_at', 'expires_at', 'fail_count',
    ], ['PRIMARY' => ['id'], 'ip' => ['ip']]);
  }

  /** dbDelta descriptions alone cannot confirm the resulting schema. */
  private static function verify_schema(string $suffix, array $required, array $keys): void {
    global $wpdb;
    $table = $wpdb->prefix . $suffix;
    $columns = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $table), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($columns)
      || array_diff($required, array_column($columns, 'Field')) !== []) {
      throw new \RuntimeException('Grey Rock migration could not verify required columns.');
    }
    if ($suffix === BlockLogger::TABLE) {
      $sync = array_column($columns, null, 'Field')['synced_at'];
      if (($sync['Null'] ?? '') !== 'YES' || ($sync['Default'] ?? null) !== null) {
        throw new \RuntimeException('Grey Rock migration requires nullable synchronisation times.');
      }
    }
    $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM %i', $table), ARRAY_A);
    if ($wpdb->last_error !== '' || !is_array($indexes)) {
      throw new \RuntimeException('Grey Rock migration could not read indexes.');
    }
    $unique = [];
    foreach ($indexes as $row) {
      if ((int) $row['Non_unique'] === 0) {
        $unique[$row['Key_name']][(int) $row['Seq_in_index']] =
          $row['Sub_part'] === null ? $row['Column_name'] : null;
      }
    }
    foreach ($keys as $name => $expected) {
      $actual = $unique[$name] ?? [];
      ksort($actual);
      if (array_values($actual) !== $expected) {
        throw new \RuntimeException('Grey Rock migration could not verify a unique key.');
      }
    }
  }

  private static function has_existing_configuration(
    array $options
  ): bool {
    foreach ([
      'cloudflare_api_token',
      'cloudflare_zone_id',
      'cloudflare_account_id',
      'cloudflare_list_id',
      'cloudflare_list_name',
      'cloudflare_mode',
      'sync_interval',
    ] as $key) {
      if (isset($options[$key]) && $options[$key] !== '') {
        return true;
      }
    }

    return false;
  }
}
