<?php
declare(strict_types=1);

namespace WPCF\FirewallSync\Services {
  final class AtomicFence {
    public static function run(callable $work, array $tables): array { return $work(); }
  }
  final class DestinationLease {
    public function __construct(string $scope) {}
    public function acquire(): void {}
    public function assert_live(): void {}
    public function release(): void {}
  }
}

namespace WPCF\FirewallSync {
  final class Config {
    public static function get_effective_options(): array {
      throw new \RuntimeException('mock-private-credential');
    }
  }
}
namespace WPCF\FirewallSync\AbuseIPDB {
  function hrtime(bool $as_number): int { return $GLOBALS['clock_ns'] ?? 0; }
  function error_log(string $message): bool { $GLOBALS['diagnostics'][] = $message; return true; }
}

namespace {
  use WPCF\FirewallSync\AbuseIPDB\Reporter;
  require __DIR__ . '/../../src/includes/AbuseIPDB/Reporter.php';
  const ARRAY_A = 'ARRAY_A', DAY_IN_SECONDS = 86400;
  function get_current_network_id(): int { return 1; }
  function wp_json_encode($value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
  function is_wp_error($response): bool { return false; }
  function wp_remote_retrieve_response_code($response): int { return $response; }
  function wp_remote_retrieve_body($response): string { return '{}'; }
  function wp_remote_retrieve_header($response, $name): string {
    return $name === 'retry-after' && $response === 403 ? '3600' : '';
  }
  function wp_remote_post($url, $args): int {
    $GLOBALS['calls']++;
    $GLOBALS['clock_ns'] = ($GLOBALS['clock_ns'] ?? 0) + ($GLOBALS['delay_ns'] ?? 0);
    return $GLOBALS['code'];
  }
  function verify_auth(bool $ok, string $reason): void {
    if (!$ok) { throw new RuntimeException($reason); }
  }
  final class ReportingDb {
    public int $blocked = 0, $eligible = 0, $pages = 0;
    public string $base_prefix = 'wp_';
    public array $state = [], $status = [], $args = [];
    public function prepare($sql, ...$args) { $this->args = $args; return $sql; }
    public function get_var($sql) { return $this->state[$this->args[0]] ?? null; }
    public function get_results($sql, $format): array {
      $rows = [];
      if ($this->eligible) {
        $this->pages++;
        $args = $this->args;
        $limit = array_pop($args);
        verify_auth($limit === 500 && str_contains($sql, 'ORDER BY evidence_at,incident'), 'Wrong queue ordering or page size');
        $offset = 0;
        verify_auth(str_contains($sql, 'evidence_at>%d'), 'Expired evidence was not excluded from dispatch');
        if (count($args) > 4) {
          verify_auth(str_contains($sql, 'incident > %s') && $args[4] === $args[5], 'Missing timestamp tie breaker');
          $offset = (int) $args[6];
        }
        for ($i = $offset + 1; $i <= min($offset + $limit, $this->blocked + $this->eligible); $i++) {
          $ip = $i <= $this->blocked ? '1.0.0.1' : '8.8.8.' . ($i - $this->blocked);
          $rows[] = ['site_id'=>1, 'configuration'=>'cfg', 'destination'=>'dest', 'ip'=>$ip,
            'incident'=>sprintf('%064d', $i), 'categories'=>'18', 'evidence_at'=>$GLOBALS['stamp'], 'comment'=>'mock'];
        }
        return $rows;
      }
      foreach (['8.8.8.8','1.1.1.1','9.9.9.9'] as $ip) {
        $rows[] = ['site_id'=>1, 'configuration'=>'cfg', 'destination'=>'dest', 'ip'=>$ip,
          'incident'=>$ip, 'categories'=>'18', 'evidence_at'=>time()-10, 'comment'=>'mock'];
      }
      return $rows;
    }
    public function query($sql): int {
      $a = $this->args;
      if (str_starts_with($sql, 'INSERT INTO')) { $this->state[$a[0]] = $a[1]; }
      elseif (str_contains($sql, 'SET status=%s')) { $this->status[$a[3]] = $a[0]; }
      elseif (str_contains($sql, "SET status='uncertain'")) { $this->status[$a[0]] = 'uncertain'; }
      elseif (!str_contains($sql, "SET status='expired'")) { throw new RuntimeException('Unexpected query'); }
      return 1;
    }
  }
  $drain = new ReflectionMethod(Reporter::class, 'drain_once');
  $allowed = [1=>['configuration'=>'cfg', 'destination'=>'dest',
    'members'=>array_fill_keys(['8.8.8.8','1.1.1.1','9.9.9.9'], true)]];
  foreach (['immediate', 'bulk'] as $mode) {
    foreach ([401=>'pending',403=>'pending',422=>'rejected',429=>'pending',503=>'uncertain'] as $code=>$expected) {
      $wpdb = new ReportingDb();
      $calls = 0;
      $options = ['abuseipdb_api_key'=>'mock', 'abuseipdb_mode'=>$mode];
      $start = time();
      $again = $drain->invoke(null, $options, $allowed);
      verify_auth($again === ($mode === 'immediate' && $code === 422), "Continuation $mode $code");
      verify_auth($calls === 1 && count($wpdb->status) === ($mode === 'bulk' ? 3 : 1)
        && array_unique(array_values($wpdb->status)) === [$expected], "Disposition $mode $code");
      if ($code === 401 || $code === 403) {
        $limits = Reporter::limits($options, $mode === 'bulk');
        verify_auth($limits['retry_at'] >= $start + ($code === 403 ? 3600 : 900), 'Short backoff');
        $options['abuseipdb_mode'] = $mode === 'bulk' ? 'immediate' : 'bulk';
        $wpdb->state = array_filter($wpdb->state, static fn ($key) => !str_starts_with($key, 'ip:'), ARRAY_FILTER_USE_KEY);
        verify_auth(!$drain->invoke(null, $options, $allowed) && $calls === 1, 'Mode switch bypassed cooldown');
        $options['abuseipdb_api_key'] = 'other-mock';
        $drain->invoke(null, $options, $allowed);
        verify_auth($calls === 2, 'Unrelated credential blocked');
      }
    }
  }
  $stamp = time() - 60;
  $code = 422;
  $allowed[1]['members'] = array_fill_keys(array_map(static fn ($i) => '8.8.8.' . $i, range(1, 15)), true);
  foreach (['immediate', 'bulk'] as $mode) {
    $options = ['abuseipdb_api_key'=>'mock', 'abuseipdb_mode'=>$mode];
    foreach ([9999, 12500] as $blocked) {
      $wpdb = new ReportingDb();
      $wpdb->blocked = $blocked;
      $wpdb->eligible = 1;
      $calls = 0;
      $drain->invoke(null, $options, $allowed);
      if ($blocked > 12000) {
        verify_auth(!$calls && $wpdb->pages === 24 && !$wpdb->status, 'Scan overran its budget or claimed an ineligible row');
        $drain->invoke(null, $options, $allowed);
      }
      verify_auth($calls === 1 && $wpdb->status === [sprintf('%064d', $blocked + 1) => 'rejected'],
        "Queue starvation in $mode after $blocked rows");
    }
  }
  $dispatch = new ReflectionMethod(Reporter::class, 'dispatch');
  $options['abuseipdb_mode'] = 'immediate';
  foreach ([0=>10, 11=>2] as $seconds=>$expected) {
    $wpdb = new ReportingDb();
    $wpdb->eligible = 15;
    $calls = $clock_ns = 0;
    $delay_ns = $seconds * 1000000000;
    $dispatch->invoke(null, $options, $allowed);
    verify_auth($calls === $expected && count($wpdb->status) === $expected, 'Wrong immediate budget');
    $dispatch->invoke(null, $options, $allowed);
    verify_auth($calls > $expected && count($wpdb->status) === $calls, 'Remaining work did not resume');
  }
  $diagnostics = [];
  Reporter::daily();
  verify_auth(count($diagnostics) === 1 && str_contains($diagnostics[0], 'daily reporting failed')
    && !str_contains($diagnostics[0], 'mock-private-credential'), 'Unsafe or missing daily diagnostic');
  echo "PASS queue traversal, dispatch budgets and private daily diagnostic\n";
  echo "PASS AbuseIPDB immediate and bulk credential recovery\n";
}
