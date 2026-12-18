<?php
declare(strict_types=1);
namespace WPCF\FirewallSync {
  final class Config {
    public static function get_effective_options(): array {
      return ['cloudflare_api_token' => 'mock', 'cloudflare_zone_id' => $GLOBALS['zone']];
    }
    public static function uses_network_options(): bool { return $GLOBALS['inherited']; } }
}
namespace WPCF\FirewallSync\Services {
  final class BlockLogger {
    public const TABLE = 'logs';
    public static function remove($ip): bool { unset($GLOBALS['state']['log']); return true; }
    public static function has_synced($ip): bool { return true; }
    public static function get_synced_timestamp($ip): int { return 1; }
    public static function is_blacklisted($ip): bool { return false; }
    public static function refresh_expiration($ip, $expiry): bool {
      $GLOBALS['state']['expiry'][] = $expiry;
      return true;
    }
  }
  final class BlockOwnership {
    public const TABLE = 'owners';
    public const OWNER_WORDFENCE = 'wordfence';
    public static function get_ips_for_owner($owner): array {
      return !empty($GLOBALS['state']['claim']) ? ['8.8.8.8'] : [];
    }
    public static function add($ip, $owner): bool { $GLOBALS['state']['claim'] = true; return true; }
    public static function remove($ip, $owner): bool { unset($GLOBALS['state']['claim']); return true; }
  }
  final class ResetWatermarkStore {
    public static function get($ip): int { return 0; }
    public static function set($ip, $when): bool { $GLOBALS['state']['reset'] = $when; return true; }
  }
  final class BlockOwnershipResolver {
    public static function has_other_owner_after_wordfence_removal($ip): bool { return !empty($GLOBALS['manual']); }
  }
  final class DnsAllowList { public static function get_effective_allowed_ips(): array { return []; } }
  final class HistoricalBlockReader {
    public static function get_candidates(...$args): array {
      return [['ip' => '8.8.8.8', 'latest_event' => $GLOBALS['latest'], 'event_count' => 2]];
    }
  }
  final class DestinationLease {
    public function __construct(string $scope) {}
    public function acquire(): void {}
    public function release(): void {}
    public function assert_live(): array { return ['pending' => $GLOBALS['pending']]; }
    public function pending(): string { return $GLOBALS['pending']; }
    public function set_pending(string $value): void { $GLOBALS['pending'] = $value; }
    public static function assert_held_leases(): void {}
  }
  final class AtomicFence {
    private static bool $active = false;
    public static function locked(): bool { return self::$active; }
    public static function mysql_time(): string { return '2030-01-01 00:00:00'; }
    public static function active(): bool { return self::$active; }
    public static function run(callable $work) {
      $before = $GLOBALS['state']; self::$active = true;
      try { $result = $work(); if ($result === false) { $GLOBALS['state'] = $before; } return $result; }
      catch (\Throwable $e) { $GLOBALS['state'] = $before; throw $e; }
      finally { self::$active = false; }
    }
    public static function option(string $key, bool $network, bool $write = false, $value = null) {
      if ($key === 'firewall_sync_last_run') { return true; }
      $scope = $network ? 'network' : 'site' . $GLOBALS['site'];
      if (!$write) { return $GLOBALS['state'][$scope] ?? []; }
      if ($GLOBALS['fail_write']) { throw new \RuntimeException('write failed'); }
      $GLOBALS['state'][$scope] = $value; return true;
    }
  }
}
namespace {
  use WPCF\FirewallSync\Cloudflare\Client;
  use WPCF\FirewallSync\Services\ZoneRuleOwnershipStore as Store;
  const HOUR_IN_SECONDS = 3600;
  final class wfDB { public static function networkTable($name) { return $name; } }
  final class wfBlock {
    public const DURATION_FOREVER = 0, TYPE_RATE_THROTTLE = 9;
    public string $ip = '8.8.8.8', $reason = 'fixture';
    public int $blockedTime = 1800000000, $type = 1, $expiration = 0;
    public static function ipBlocks($active): array { return $GLOBALS['active']; }
  }
  function home_url($path) { return 'https://example.invalid/'; }
  function site_url($path) { return home_url($path); }
  function wp_parse_url($url, $part) { return parse_url($url, $part); }
  function wp_timezone() { return new DateTimeZone('UTC'); }
  function wp_date($format, $time, $zone) { return gmdate($format, $time); }
  require __DIR__ . '/../../src/includes/Services/SyncScheduler.php';
  function is_multisite(): bool { return true; }
  function __($text, $domain = null): string { return $text; }
  function sanitize_text_field($text): string { return trim(strip_tags((string) $text)); }
  function wp_json_encode($value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
  class WP_Error { public function __construct(private string $code, private string $message = '') {} public function get_error_message(): string { return $this->message; } }
  function is_wp_error($value): bool { return $value instanceof WP_Error; }
  function wp_remote_post($url, $args) { return array_shift($GLOBALS['queue']); }
  function wp_remote_get($url, $args) { $GLOBALS['calls'][] = ['GET', $url]; return array_shift($GLOBALS['queue']); }
  function wp_remote_request($url, $args) { $GLOBALS['calls'][] = ['DELETE', $url]; return array_shift($GLOBALS['queue']); }
  function wp_remote_retrieve_response_code($r): int { return $r['response']['code']; }
  function wp_remote_retrieve_response_message($r): string { return 'error'; }
  function wp_remote_retrieve_body($r): string { return $r['body']; }
  function reply(int $code, $result, array $info = []): array { return ['response' => ['code' => $code], 'body' => wp_json_encode(['success' => $code < 300, 'result' => $result, 'errors' => $code < 300 ? [] : [['message' => 'conflict']], 'result_info' => $info])]; }
  function check(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
  require __DIR__ . '/../../src/includes/Services/IpValidator.php';
  require __DIR__ . '/../../src/includes/Services/CloudflareIdentifierValidator.php';
  require __DIR__ . '/../../src/includes/Services/ZoneRuleOwnershipStore.php';
  require __DIR__ . '/../../src/includes/Cloudflare/Client.php';
  $state = []; $site = 1; $inherited = false; $fail_write = false; $pending = '';
  $zone = str_repeat('a', 32); $id = str_repeat('b', 32);
  $queue = [reply(200, ['id' => strtoupper($id)])];
  $client = new Client('token', $zone);
  check($client->batch_block([['ip' => '::ffff:8.8.8.8']]) === [], 'Creation failed');
  check(Store::ids($zone, '8.8.8.8') === [$id] && $pending === '', 'Creation proof or confirmation missing');
  $site = 2; check(Store::ids($zone, '8.8.8.8') === [], 'Independent site consumed another site proof');
  $queue = [reply(409, null), reply(200, [['id' => $id, 'mode' => 'block', 'configuration' => ['target' => 'ip', 'value' => '8.8.8.8']]], ['total_pages' => 1])];
  $client->batch_block([['ip' => '8.8.8.8']]);
  check(Store::ids($zone, '8.8.8.8') === [], 'Conflict adopted ownership');
  $inherited = true; Store::add($zone, '1.1.1.1', $id); $site = 1;
  check(Store::ids($zone, '1.1.1.1') === [$id], 'Inherited network proof was not shared');
  $site = 2; $inherited = false;
  $state['site2'] = ['bad' => []];
  try { Store::ids($zone, '8.8.8.8'); throw new RuntimeException('Malformed state accepted'); } catch (RuntimeException $e) { check($e->getMessage() !== 'Malformed state accepted', $e->getMessage()); }
  $state['site2'] = []; $fail_write = true; $queue = [reply(200, ['id' => $id])];
  check($client->batch_block([['ip' => '1.1.1.1']]) === ['1.1.1.1'], 'Persistence failure reported success');
  check($pending === 'unknown' && Store::ids($zone, '1.1.1.1') === [], 'Failure cleared pending or recorded proof');
  $fail_write = false; $pending = ''; $state['site2'] = [];
  $other = str_repeat('c', 32); $otherZone = str_repeat('d', 32);
  $rule = static fn ($ruleId) => ['id' => $ruleId, 'mode' => 'block', 'configuration' => ['target' => 'ip', 'value' => '8.8.8.8']];
  Store::add($zone, '8.8.8.8', $id);
  $calls = []; $queue = [reply(200, [$rule($id), $rule($other)]), reply(200, ['id' => $id])];
  $deleted = false;
  check($client->delete_block('8.8.8.8', true, $deleted) && $deleted, 'Confirmed mixed rule deletion failed');
  check(count($calls) === 2 && str_ends_with($calls[1][1], $id), 'Independent mixed rule was deleted');
  $calls = []; $queue = [reply(200, [$rule($other)])];
  check($client->delete_block('8.8.8.8', true, $deleted) && !$deleted && count($calls) === 1, 'Unproven rule was deleted or reported deleted');
  $calls = []; $queue = [reply(200, [$rule($id)]), reply(500, null)];
  check(!$client->delete_block('8.8.8.8', true, $deleted) && Store::ids($zone, '8.8.8.8') === [$id], 'Failed deletion lost proof');
  $pending = ''; $calls = []; $queue = [reply(200, [$rule($id)]), reply(200, ['id' => $id])];
  check($client->delete_block('8.8.8.8', true, $deleted) && $deleted, 'Failed deletion retry failed');
  $calls = []; $queue = [reply(200, [$rule($id)])];
  check((new Client('token', $otherZone))->delete_block('8.8.8.8', true, $deleted) && !$deleted && count($calls) === 1, 'Wrong destination authorized deletion');
  $calls = []; $queue = [reply(200, [])];
  check($client->delete_block('8.8.8.8', true, $deleted) && !$deleted, 'Confirmed absence failed');
  // A rejected create cannot authorize a later withdrawal of the matching rule.
  $state['site2'] = []; $pending = ''; $calls = [];
  $queue = [reply(409, null), reply(200, [$rule($id)], ['total_pages' => 1])];
  $client->batch_block([['ip' => '8.8.8.8']]);
  $calls = []; $queue = [reply(200, [$rule($id)])];
  check($client->delete_block('8.8.8.8', true, $deleted) && !$deleted && count($calls) === 1, 'Rejected creation authorized withdrawal');
  // A proof for another provider identity cannot authorize this rule.
  Store::add($zone, '8.8.8.8', $other);
  $calls = []; $queue = [reply(200, [$rule($id)])];
  check($client->delete_block('8.8.8.8', true, $deleted) && !$deleted && count($calls) === 1, 'Wrong provider identity authorized deletion');
  // An incomplete inventory must neither delete a rule nor change its proof.
  Store::add($zone, '8.8.8.8', $id);
  $calls = []; $queue = [reply(200, [$rule($id), ['mode' => 'block']])];
  check(!$client->delete_block('8.8.8.8', true, $deleted) && count($calls) === 1 && in_array($id, Store::ids($zone, '8.8.8.8'), true), 'Malformed inventory changed remote state or proof');
  // Local failure after remote deletion rolls back proof, allowing absence on retry.
  $state['site2'] = []; Store::add($zone, '8.8.8.8', $id);
  Store::add($otherZone, '8.8.8.8', $other);
  $queue = [reply(200, [$rule($id)]), reply(200, ['id' => $id])];
  $retired = [];
  check($client->delete_block('8.8.8.8', true, $deleted, $retired) && $retired === [$id], 'Confirmed deletion did not identify proof');
  try {
    \WPCF\FirewallSync\Services\AtomicFence::run(static function () use ($zone, $id): void {
      Store::remove($zone, '8.8.8.8', $id);
      throw new RuntimeException('local failure');
    });
  } catch (RuntimeException $e) { check($e->getMessage() === 'local failure', 'Unexpected failure'); }
  check(Store::ids($zone, '8.8.8.8') === [$id], 'Rollback lost proof');
  $queue = [reply(200, [])];
  check($client->delete_block('8.8.8.8', true, $deleted, $retired) && !$deleted && $retired === [$id], 'Remote absence did not support retry');
  \WPCF\FirewallSync\Services\AtomicFence::run(static function () use ($zone, $retired): bool {
    foreach ($retired as $proof) { if (!Store::remove($zone, '8.8.8.8', $proof)) { return false; } }
    return true;
  });
  check(Store::ids($zone, '8.8.8.8') === [] && Store::ids($otherZone, '8.8.8.8') === [$other], 'Retry retired unrelated proof');
  $ip = '8.8.8.8';
  $wpdb = (object) ['prefix' => 'wp_', 'last_error' => ''];
  $scheduler = \WPCF\FirewallSync\Services\SyncScheduler::class;
  $sync = new ReflectionMethod($scheduler, 'execute_sync');
  $active = []; $latest = 1900000000; $calls = []; $queue = [];
  check($sync->invoke(null), 'Historical refresh failed');
  $latest += 43200;
  check($sync->invoke(null), 'Historical extension failed');
  $active = [new wfBlock()];
  check($sync->invoke(null), 'Permanent active block failed');
  check($state['expiry'] === [gmdate('Y-m-d H:i:s', 1900086400), gmdate('Y-m-d H:i:s', 1900129600), null]
    && !$calls, 'Historical refresh or permanent precedence failed');

  Store::add($zone, $ip, $id);
  foreach ([[3, 3], [3, 4]] as [$start, $end]) {
    $calls = [];
    $queue = [reply(200, [$rule($id)], ['total_pages' => 2, 'total_count' => $start]),
      reply(200, [$rule($other)], ['total_pages' => 2, 'total_count' => $end])];
    check(!$client->delete_block($ip, true, $deleted, $retired) && !$retired && !$deleted
      && array_column($calls, 0) === ['GET', 'GET'], 'Inconsistent aggregate allowed mutation');
  }
  $calls = [];
  $queue = [reply(200, [array_replace($rule($id), ['mode' => 'challenge'])])];
  check($client->delete_block($ip, false, $deleted) && !$deleted && count($calls) === 1, 'Non-block rule selected');

  $withdraw = new ReflectionMethod($scheduler, 'reconcile_wordfence_ownership');
  $run = static fn () => $withdraw->invoke(null, $client, 'zone_access_rules', '', '', []);
  $state['log'] = true; $before = $state;
  $fail_write = true; $calls = [];
  $queue = [reply(200, [$rule($id)]), reply(200, ['id' => $id])];
  check(!$run() && $state === $before && array_column($calls, 0) === ['GET', 'DELETE'],
    'Scheduler failed to roll back all local withdrawal changes');
  $fail_write = false; $calls = []; $queue = [reply(200, [])];
  check($run() && !isset($state['claim']) && !isset($state['log']) && isset($state['reset'])
    && Store::ids($zone, $ip) === [] && array_column($calls, 0) === ['GET'], 'Scheduler absence retry failed');
  $manual = true; $state['claim'] = true; $state['log'] = true; $calls = [];
  Store::add($zone, $ip, $id);
  check($run() && !$calls && isset($state['log']) && Store::ids($zone, $ip) === [$id], 'Manual claim ignored');
  $manual = false;
  $allow = new ReflectionMethod($scheduler, 'remove_allowed_ips_from_cloudflare');
  $trust = static fn () => $allow->invoke(null, $client, 'zone_access_rules', '', '', [$ip], $zone);
  $queue = [reply(200, [$rule($id)]), reply(500, null)];
  check(!$trust() && isset($state['log']) && Store::ids($zone, $ip) === [$id], 'Failed DDNS removal lost state');
  $pending = ''; $calls = [];
  $queue = [reply(200, [$rule($id), $rule($other)], ['total_count' => 2]),
    reply(200, ['id' => $id]), reply(200, ['id' => $other])];
  check($trust() && array_column($calls, 0) === ['GET', 'DELETE', 'DELETE']
    && !isset($state['log']) && Store::ids($zone, $ip) === []
    && Store::ids($otherZone, $ip) === [$other], 'Trusted exact address removal or proof isolation failed');
  echo "Zone ownership regression: PASS\n";
}
