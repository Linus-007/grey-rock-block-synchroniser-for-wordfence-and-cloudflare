<?php

declare(strict_types=1);

namespace WPCF\FirewallSync\Services;

/** Confirmed provider rule identities scoped to the active configuration. */
final class ZoneRuleOwnershipStore {
  public const OPTION = 'firewall_sync_zone_rule_ownership';

  /** @return string[] */
  public static function ids(string $zone, string $ip): array {
    [$zone, $ip] = self::key($zone, $ip);
    $state = self::read();
    return array_keys($state[$zone][$ip] ?? []);
  }

  public static function add(string $zone, string $ip, string $id): bool {
    return self::change($zone, $ip, [$id], true);
  }

  public static function remove(string $zone, string $ip, string $id): bool {
    return self::retire($zone, $ip, [$id]);
  }

  /** Retire the snapshot in one fenced write, preserving any newer identities. */
  public static function retire(string $zone, string $ip, array $ids): bool {
    return !$ids || self::change($zone, $ip, $ids, false);
  }

  private static function change(string $zone, string $ip, array $ids, bool $add): bool {
    if (!AtomicFence::active()) {
      return AtomicFence::run(static fn () => self::change($zone, $ip, $ids, $add));
    }
    SyncScheduler::assert_active_lease();
    DestinationLease::assert_held_leases();
    [$zone, $ip] = self::key($zone, $ip);
    $state = self::read();
    $changed = false;
    foreach ($ids as $id) {
      if (!is_string($id) || preg_match('/^[a-fA-F0-9]{32}$/D', $id) !== 1) {
        throw new \InvalidArgumentException('Invalid Cloudflare rule identity.');
      }
      $id = strtolower($id);
      if ($add) {
        if (!isset($state[$zone][$ip][$id])) { $changed = true; }
        $state[$zone][$ip][$id] = true;
      } else {
        if (isset($state[$zone][$ip][$id])) { $changed = true; }
        unset($state[$zone][$ip][$id]);
      }
    }
    if (!$changed) { return true; }
    if (!$add) {
      if (empty($state[$zone][$ip])) { unset($state[$zone][$ip]); }
      if (empty($state[$zone])) { unset($state[$zone]); }
    }
    return AtomicFence::option(self::OPTION, self::network(), true, $state);
  }

  private static function key(string $zone, string $ip): array {
    $zone = CloudflareIdentifierValidator::normalize_zone_id($zone);
    $ip = IpValidator::normalize_public_ip($ip);
    if (!CloudflareIdentifierValidator::validate_zone_id($zone) || $ip === null) {
      throw new \InvalidArgumentException('Invalid Cloudflare zone or public IP.');
    }
    return [$zone, $ip];
  }

  private static function network(): bool {
    return is_multisite() && \WPCF\FirewallSync\Config::uses_network_options();
  }

  private static function read(): array {
    $state = AtomicFence::option(self::OPTION, self::network());
    if (!is_array($state)) { throw new \RuntimeException('Invalid zone rule ownership state.'); }
    foreach ($state as $zone => $ips) {
      if (!is_string($zone) || preg_match('/\A[a-f0-9]{32}\z/', $zone) !== 1 || !is_array($ips)) {
        throw new \RuntimeException('Invalid zone rule ownership state.');
      }
      foreach ($ips as $ip => $ids) {
        if (!is_string($ip) || IpValidator::normalize_public_ip($ip) !== $ip || !is_array($ids)) {
          throw new \RuntimeException('Invalid zone rule ownership state.');
        }
        foreach ($ids as $id => $owned) {
          if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1 || $owned !== true) {
            throw new \RuntimeException('Invalid zone rule ownership state.');
          }
        }
      }
    }
    return $state;
  }
}
