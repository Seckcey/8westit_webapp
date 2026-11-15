<?php
/**
 * One device list per client (Network phase 3): the reads. It gathers what Milepost already saved
 * about one client (its Milepost computers, its LAN scan, its SNMP devices with Device scan's networks
 * included, and its saved UniFi inventory of network devices and connected clients) and hands the
 * sightings to the pure merge in network_inventory_merge.php, which makes one row per real device.
 *
 * Nothing here writes: no source row is ever changed (health-owned devices included), and nothing new
 * is stored. Every read carries the tenant and the client and goes through the tenancy seam. agents
 * and lan_nodes are read only through the client row (lan_nodes has no tenant column), as the network
 * map reads them, and a scan node's matched computer counts only when it is one of this client's
 * computers. UniFi data comes only from the snapshots this client's own connections already saved (a
 * site change clears a snapshot): no new UniFi read or field. The page that shows it is admin-only.
 */
declare(strict_types=1);
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/network_inventory_merge.php';

/** At most this many UniFi connections per client are read (the network map's limit). */
const MP_NETWORK_INVENTORY_MAX_UNIFI_CONNECTIONS = 8;

/** Runs one source's read and returns [] when its table or column is not installed yet. */
function network_inventory_optional(callable $read): array
{
    try { return $read(); }
    catch (PDOException $e) {
        if (in_array((string)($e->errorInfo[0] ?? $e->getCode()), ['42S02', '42S22'], true)) return [];
        throw $e;
    }
}

/**
 * Every sighting of one client of one tenant, read-only (see the file header).
 * @return list<array>
 */
function network_inventory_sightings(PDO $pdo, int $tenantId, int $clientId, ?DateTimeImmutable $now = null): array
{
    if ($tenantId <= 0 || $clientId <= 0) return [];
    $clock = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp();
    $limit = MP_NETWORK_INVENTORY_SOURCE_LIMIT; $out = [];
    $site = static fn(mixed $value): ?int => is_numeric($value) && (int)$value > 0 ? (int)$value : null;

    /* Milepost computers, with only the network section of their saved inventory. */
    $agents = network_inventory_optional(static function () use ($pdo, $tenantId, $clientId, $limit): array {
        $st = tenant_prepare($pdo, "SELECT a.id, a.hostname, a.display_name, a.local_ip, a.last_seen_at, a.heartbeat_secs, a.site_id,
                CASE WHEN JSON_VALID(i.data_json) THEN JSON_EXTRACT(i.data_json, '$.network') ELSE NULL END AS network_json
              FROM agents a
              JOIN clients c ON c.id = a.client_id AND c.tenant_id = a.tenant_id
              LEFT JOIN inventory i ON i.agent_id = a.id
             WHERE c.tenant_id = ? AND c.id = ? AND a.is_archived = 0
             ORDER BY a.id LIMIT $limit", $tenantId);
        $st->execute([$tenantId, $clientId]);
        return $st->fetchAll();
    });
    $networks = []; $computers = [];
    foreach ($agents as $a) {
        $json = $a['network_json'] ?? null;
        if (!is_string($json) || strlen($json) > 65536) continue;
        try { $networks[(int)$a['id']] = json_decode($json, true, 8, JSON_THROW_ON_ERROR); } catch (Throwable $e) { continue; }
    }
    $nics = network_inventory_computer_macs($networks);
    foreach ($agents as $a) {
        $id = (int)$a['id']; $computers[$id] = true;
        $name = trim((string)($a['display_name'] ?? '')); if ($name === '') $name = trim((string)($a['hostname'] ?? '')); if ($name === '') $name = 'Computer ' . $id;
        /* agent_is_online()'s rule: seen within 2.5 times its heartbeat. */
        $age = network_inventory_age($a['last_seen_at'] ?? null, $clock);
        $online = $age !== null && $age <= max(30, (int)($a['heartbeat_secs'] ?: 60)) * 2.5;
        $computer = ['source' => 'computer', 'ref' => (string)$id, 'name' => $name, 'seen_at' => $a['last_seen_at'] ?? null, 'online' => $online,
            'kind' => 'computer', 'agent_id' => $id, 'site' => $site($a['site_id'] ?? null)];
        $out[] = $computer + ['ip' => (string)($a['local_ip'] ?? '')];
        foreach ($nics[$id] ?? [] as $mac) $out[] = $computer + ['mac' => $mac];
    }

    /* LAN scan, newest first. lan_nodes has no tenant column: it is read only through the client row,
       and only what a computer of the same tenant reported. */
    foreach (network_inventory_optional(static function () use ($pdo, $tenantId, $clientId, $limit): array {
        $st = tenant_prepare($pdo, "SELECT n.id, n.ip, n.mac, n.hostname, n.os_guess, n.open_ports, n.is_online, n.is_gateway, n.last_seen_at, n.matched_agent_id, r.site_id AS scanner_site_id
              FROM lan_nodes n
              JOIN clients c ON c.id = n.client_id
              JOIN agents r ON r.id = n.agent_id AND r.tenant_id = c.tenant_id
             WHERE c.tenant_id = ? AND c.id = ?
             ORDER BY n.last_seen_at DESC, n.id LIMIT $limit", $tenantId);
        $st->execute([$tenantId, $clientId]);
        return $st->fetchAll();
    }) as $n) {
        $matched = (int)($n['matched_agent_id'] ?? 0); $guess = (string)($n['os_guess'] ?? '');
        $out[] = ['source' => 'scan', 'ref' => (string)$n['id'], 'name' => (string)($n['hostname'] ?? ''), 'mac' => (string)($n['mac'] ?? ''),
            'ip' => (string)($n['ip'] ?? ''), 'seen_at' => $n['last_seen_at'] ?? null, 'online' => (int)($n['is_online'] ?? 0) === 1,
            'kind' => (int)($n['is_gateway'] ?? 0) === 1 ? 'router' : ($guess !== '' && $guess !== 'other' ? 'computer_guess' : 'unknown'),
            /* A scan node is a computer's only when that computer is one of this client's, and the merge trusts the
               match (network_inventory_scan_match()). Its site is the site of the computer that ran the scan. */
            'agent_id' => isset($computers[$matched]) ? $matched : null, 'site' => $site($n['scanner_site_id'] ?? null),
            'details' => ['os_guess' => $guess, 'open_ports' => (string)($n['open_ports'] ?? '')]];
    }

    /* SNMP devices, newest first, each with its primary address. */
    foreach (network_inventory_optional(static function () use ($pdo, $tenantId, $clientId, $limit): array {
        $st = tenant_prepare($pdo, "SELECT d.id, d.sys_name, d.vendor, d.model, d.base_mac, d.device_status, d.last_seen_at, d.site_id,
                (SELECT a.ip_address FROM network_device_addresses a
                  WHERE a.tenant_id = d.tenant_id AND a.device_id = d.id AND a.is_primary = 1 ORDER BY a.id DESC LIMIT 1) AS ip_address
              FROM network_devices d
             WHERE d.tenant_id = ? AND d.client_id = ? AND d.device_status <> 'retired'
             ORDER BY d.last_seen_at DESC, d.id LIMIT $limit", $tenantId);
        $st->execute([$tenantId, $clientId]);
        return $st->fetchAll();
    }) as $d) {
        $name = trim((string)($d['sys_name'] ?? '')); if ($name === '') $name = trim((string)($d['model'] ?? ''));
        $out[] = ['source' => 'snmp', 'ref' => (string)$d['id'], 'name' => $name, 'mac' => (string)($d['base_mac'] ?? ''), 'ip' => (string)($d['ip_address'] ?? ''),
            'seen_at' => $d['last_seen_at'] ?? null, 'online' => (string)($d['device_status'] ?? '') === 'reachable', 'kind' => 'network_device',
            'site' => $site($d['site_id'] ?? null), 'details' => ['vendor' => (string)($d['vendor'] ?? ''), 'model' => (string)($d['model'] ?? '')]];
    }

    /* UniFi: only what this client's own connections already saved. */
    foreach (network_inventory_optional(static function () use ($pdo, $tenantId, $clientId): array {
        $st = tenant_prepare($pdo, 'SELECT u.id, u.last_success_at, u.snapshot_json, u.local_site_id FROM unifi_connections u
             WHERE u.tenant_id = ? AND u.client_id = ? AND u.snapshot_json IS NOT NULL
             ORDER BY u.id LIMIT ' . MP_NETWORK_INVENTORY_MAX_UNIFI_CONNECTIONS, $tenantId);
        $st->execute([$tenantId, $clientId]);
        return $st->fetchAll();
    }) as $u) {
        foreach (network_inventory_unifi_sightings($u['snapshot_json'] ?? null, (int)$u['id'], $u['last_success_at'] ?? null, $clock,
            $site($u['local_site_id'] ?? null)) as $s) $out[] = $s;
    }
    return $out;
}

/**
 * The client's one device list: merged rows (at most MP_NETWORK_INVENTORY_MAX_ROWS), optionally only
 * those one source saw, how many there are, and how many of them each source saw. Read-only.
 * @return array{rows:list<array>,total:int,all:int,counts:array<string,int>}
 */
function network_inventory_for_client(PDO $pdo, int $tenantId, int $clientId, ?DateTimeImmutable $now = null, string $seenBy = ''): array
{
    $clock = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    return network_inventory_merge(network_inventory_sightings($pdo, $tenantId, $clientId, $clock), $clock->getTimestamp(), $seenBy);
}
