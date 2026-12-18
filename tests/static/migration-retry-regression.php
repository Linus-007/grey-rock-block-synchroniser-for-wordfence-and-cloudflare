<?php
declare(strict_types=1);

namespace WPCF\FirewallSync {
  final class Config {
    public const SITE_OPTION = 'fixture_config';
    public const SOURCE_SITE = 'site';
    public static function get_site_options(): array { return \get_option(self::SITE_OPTION); }
  }
}
namespace WPCF\FirewallSync\AbuseIPDB {
  final class Reporter { public static function create_tables(): void {} }
}
namespace WPCF\FirewallSync\Services {
  final class BlockLogger {
    public const TABLE = 'blocks';
    public static function create_table(): void {}
  }
  final class BlockOwnership {
    public const TABLE = 'ownership';
    public static function create_table(): void {}
  }
  final class AuditLog { public static function create_table(): void {} }
  final class SyncScheduler {
    public static int $registrations = 0;
    public static function register(): void { ++self::$registrations; }
  }
}
namespace {
  use WPCF\FirewallSync\Plugin;
  use WPCF\FirewallSync\Services\SyncScheduler;
  const ARRAY_A = 'ARRAY_A';
  require __DIR__ . '/../../src/includes/Services/MigrationManager.php';
  require __DIR__ . '/../../src/includes/Plugin.php';
  Plugin::$VERSION = '1.3.23';
  function get_option($key) { return $GLOBALS['options'][$key] ?? false; }
  function update_option($key, $value): bool {
    if ($GLOBALS['fault'] === $key) { return false; }
    $GLOBALS['options'][$key] = $value;
    return true;
  }
  $wpdb = new class {
    public string $prefix = 'wp_', $last_error = '';
    public function prepare($sql, $table): string { return str_replace('%i', $table, $sql); }
    public function query($sql): int|false {
      if (!str_contains($sql, 'WHERE fail_count > 0')) { throw new LogicException('Wrong update'); }
      return $GLOBALS['fault'] === 'legacy' ? false : 0;
    }
    public function get_results($sql, $format): array {
      $fault = $GLOBALS['fault'];
      $log = str_ends_with($sql, 'wp_blocks');
      if (str_starts_with($sql, 'SHOW COLUMNS')) {
        if ($log && $fault === 'missing-log') { return []; }
        $fields = $log ? ['id','ip','reason','created_at','synced_at','expires_at','fail_count']
                       : ['ip','owner','created_at'];
        if (!$log && $fault === 'missing-owner') { unset($fields[1]); }
        return array_map(static fn ($name) => ['Field'=>$name, 'Default'=>null,
          'Null'=>$fault === 'nullability' ? 'NO' : 'YES'], $fields);
      }
      $keys = $log ? ['PRIMARY'=>['id'], 'ip'=>['ip']] : ['PRIMARY'=>['ip','owner']];
      if ($fault === 'bad-key' && !$log) { $keys['PRIMARY'] = ['ip']; }
      $rows = [];
      foreach ($keys as $name => $columns) {
        foreach ($columns as $i => $field) {
          $rows[] = ['Key_name'=>$name, 'Column_name'=>$field, 'Seq_in_index'=>$i+1,
            'Non_unique'=>(int) ($name === 'ip' && $fault === 'nonunique'), 'Sub_part'=>null];
        }
      }
      return $rows;
    }
  };
  foreach (['legacy','missing-log','missing-owner','nullability','bad-key','nonunique',
            'fixture_config','firewall_sync_version'] as $case) {
    $fault = $case;
    $options = ['firewall_sync_version'=>'1.0.0', 'fixture_config'=>['sync_interval'=>5]];
    SyncScheduler::$registrations = 0;
    try {
      Plugin::run_site_activation();
      throw new LogicException('Failure ignored: ' . $case);
    } catch (RuntimeException $error) {
      if (get_option('firewall_sync_version') !== '1.0.0' || SyncScheduler::$registrations !== 0) {
        throw new LogicException('Premature activation: ' . $case);
      }
    }
    $fault = '';
    Plugin::run_site_activation();
    if (get_option('firewall_sync_version') !== Plugin::$VERSION || SyncScheduler::$registrations !== 1) {
      throw new LogicException('Retry failed: ' . $case);
    }
    echo "PASS migration failure and retry $case\n";
  }
}
