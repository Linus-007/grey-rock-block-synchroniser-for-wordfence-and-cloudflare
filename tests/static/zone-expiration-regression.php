<?php

declare(strict_types=1);

namespace WPCF\FirewallSync\Services {
  final class SyncScheduler { public static function assert_active_lease(): void {} }
  final class DestinationLease { public static function assert_held_leases(): void {} }
}
namespace {
  require __DIR__ . '/../fixtures/task14-unit-fence.php';
  require __DIR__ . '/../../src/includes/Services/BlockLogger.php';
  final class ExpirationDatabase {
    public string $prefix = 'wp_';
    public array $arguments = [];
    public ?string $expiry = '2030-01-02 00:00:00';
    public int $writes = 0;
    public function prepare(string $sql, ...$arguments): string { $this->arguments = $arguments; return $sql; }
    public function query(string $sql): int {
      $new = str_contains($sql, 'SET expires_at = NULL') ? null : $this->arguments[0];
      if ($new === $this->expiry) { return 0; }
      $this->expiry = $new; $this->writes++; return 1;
    }
  }
  $wpdb = new ExpirationDatabase();
  $cases = [
    ['2030-01-02 00:00:00', 0],
    ['2030-01-05 00:00:00', 1],
    ['2030-01-03 00:00:00', 2],
    [null, 3],
    ['2030-01-04 00:00:00', 4],
  ];
  foreach ($cases as [$expiry, $writes]) {
    if (!\WPCF\FirewallSync\Services\BlockLogger::refresh_expiration('8.8.8.8', $expiry)
      || $wpdb->expiry !== $expiry || $wpdb->writes !== $writes) {
      throw new \RuntimeException('Expiration transition failed.');
    }
  }
  echo "Zone expiration regression: PASS\n";
}
