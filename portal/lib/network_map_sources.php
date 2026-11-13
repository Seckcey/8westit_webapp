<?php
/**
 * Read-only inputs for one client's automatic network map.
 *
 * Every read is bound to one tenant and one client. Statements that touch a tenant-scoped table go
 * through the seam (tenant_query) with an explicit tenant predicate. agents, inventory and lan_nodes
 * are inheriting tables with no seam registration: they are read only through a JOIN to the
 * client's row in clients, which carries the tenant predicate, and agents must also agree with that
 * tenant. Nothing here writes, schedules or changes anything.
 */
declare(strict_types=1);
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/network_map_build.php';
require_once __DIR__ . '/lan.php';

const MP_NETWORK_MAP_MAX_AGENTS = 500;
const MP_NETWORK_MAP_MAX_LAN_ROWS = 1000;
const MP_NETWORK_MAP_MAX_UNIFI_CONNECTIONS = 8;
const MP_NETWORK_MAP_MAX_PRESENCE = 2000;

/** A source table that an additive migration has not created yet. */
function network_map_schema_missing(PDOException $e): bool
{
    return in_array((string)($e->errorInfo[0] ?? $e->getCode()), ['42S02', '42S22'], true);
}

/** Runs a read and returns [] when its additive table is not installed yet. */
function network_map_optional_read(callable $read): array
{
    try { return $read(); }
    catch (PDOException $e) { if (network_map_schema_missing($e)) return []; throw $e; }
}

function network_map_client_exists(PDO $pdo, int $tenantId, int $clientId): bool
{
    return tenant_query($pdo, 'SELECT c.id FROM clients c WHERE c.tenant_id = ? AND c.id = ?',
        [$tenantId, $clientId], $tenantId)->fetchColumn() !== false;
}

/** The client's agents with only the network adapters section of their inventory. */
function network_map_read_agents(PDO $pdo, int $tenantId, int $clientId): array
{
    $rows = tenant_query($pdo, "SELECT a.id, a.hostname, a.display_name, a.os_name, a.local_ip, a.last_seen_at,
            CASE WHEN JSON_VALID(i.data_json) THEN JSON_EXTRACT(i.data_json, '$.network') ELSE NULL END AS network_json
          FROM agents a
          JOIN clients c ON c.id = a.client_id AND c.tenant_id = a.tenant_id
          LEFT JOIN inventory i ON i.agent_id = a.id
         WHERE c.tenant_id = ? AND c.id = ? AND a.is_archived = 0
         ORDER BY a.id LIMIT " . MP_NETWORK_MAP_MAX_AGENTS, [$tenantId, $clientId], $tenantId)->fetchAll();
    return array_map(static function (array $row): array {
        $network = null;
        if (is_string($row['network_json'] ?? null) && strlen($row['network_json']) <= 65536) {
            try { $network = json_decode($row['network_json'], true, 8, JSON_THROW_ON_ERROR); }
            catch (Throwable $e) { $network = null; }
        }
        return ['id' => (int)$row['id'], 'hostname' => (string)($row['hostname'] ?? ''), 'display_name' => (string)($row['display_name'] ?? ''),
            'os_name' => (string)($row['os_name'] ?? ''), 'local_ip' => (string)($row['local_ip'] ?? ''),
            'last_seen_at' => $row['last_seen_at'] ?? null, 'network' => is_array($network) && array_is_list($network) ? $network : null];
    }, $rows);
}

/** LAN scan hosts of this client only (lan_nodes has no tenant column; the client row carries it). */
function network_map_read_lan(PDO $pdo, int $tenantId, int $clientId): array
{
    return tenant_query($pdo, 'SELECT n.id, n.ip, n.mac, n.hostname, n.is_online, n.is_gateway, n.matched_agent_id, n.last_seen_at
          FROM lan_nodes n
          JOIN clients c ON c.id = n.client_id
         WHERE c.tenant_id = ? AND c.id = ?
         ORDER BY n.last_seen_at DESC, n.id LIMIT ' . MP_NETWORK_MAP_MAX_LAN_ROWS, [$tenantId, $clientId], $tenantId)->fetchAll();
}

/** Base MAC and vendor object identifier of the client's saved SNMP devices. */
function network_map_read_snmp_identity(PDO $pdo, int $tenantId, int $clientId): array
{
    $out = [];
    foreach (tenant_query($pdo, 'SELECT d.id, d.base_mac, d.sys_object_id FROM network_devices d
            WHERE d.tenant_id = ? AND d.client_id = ? ORDER BY d.id LIMIT 256', [$tenantId, $clientId], $tenantId)->fetchAll() as $row) {
        $out[(int)$row['id']] = ['base_mac' => (string)$row['base_mac'], 'sys_object_id' => (string)$row['sys_object_id']];
    }
    return $out;
}

/** Saved UniFi snapshots for the client's connections, enabled or paused. */
function network_map_read_unifi(PDO $pdo, int $tenantId, int $clientId): array
{
    $out = [];
    foreach (tenant_query($pdo, 'SELECT u.id, u.last_success_at, u.snapshot_json FROM unifi_connections u
            WHERE u.tenant_id = ? AND u.client_id = ? AND u.snapshot_json IS NOT NULL
            ORDER BY u.id LIMIT ' . MP_NETWORK_MAP_MAX_UNIFI_CONNECTIONS, [$tenantId, $clientId], $tenantId)->fetchAll() as $row) {
        try { $snapshot = json_decode((string)$row['snapshot_json'], true, 16, JSON_THROW_ON_ERROR); }
        catch (Throwable $e) { continue; }
        if (is_array($snapshot)) $out[] = ['connection_id' => (int)$row['id'], 'last_success_at' => $row['last_success_at'] ?? null, 'snapshot' => $snapshot];
    }
    return $out;
}

function network_map_read_presence(PDO $pdo, int $tenantId, int $clientId): array
{
    return tenant_query($pdo, 'SELECT p.node_key, p.alias_of, p.first_seen_at, p.last_seen_at, p.last_name, p.last_type
          FROM network_map_nodes p WHERE p.tenant_id = ? AND p.client_id = ?
         ORDER BY p.last_seen_at DESC LIMIT ' . MP_NETWORK_MAP_MAX_PRESENCE, [$tenantId, $clientId], $tenantId)->fetchAll();
}

/**
 * Everything the builder needs for one client. The SNMP diagram model comes from
 * snmp_topology_client_model(), which applies the same tenant and client scope; $snmpModel replaces
 * it only in tests.
 */
function network_map_inputs(PDO $pdo, int $tenantId, int $clientId, int $now, ?array $previous, ?callable $snmpModel = null): array
{
    if ($tenantId <= 0 || $clientId <= 0) throw new InvalidArgumentException('invalid network map scope');
    if (tenant_require() !== $tenantId) throw new RuntimeException('network map tenant is not the bound tenant');
    $snmp = null;
    try {
        $snmp = $snmpModel !== null
            ? $snmpModel($pdo, $tenantId, $clientId)
            : snmp_topology_client_model($pdo, $tenantId, $clientId, (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('UTC')));
    } catch (PDOException $e) {
        if (!network_map_schema_missing($e)) throw $e;
    }
    return [
        'now' => $now,
        // Kept even when the LLDP tables are missing ('unavailable'): saved devices are still nodes.
        'snmp' => is_array($snmp) ? $snmp : null,
        'snmp_identity' => network_map_optional_read(static fn(): array => network_map_read_snmp_identity($pdo, $tenantId, $clientId)),
        'unifi' => network_map_optional_read(static fn(): array => network_map_read_unifi($pdo, $tenantId, $clientId)),
        'agents' => network_map_read_agents($pdo, $tenantId, $clientId),
        'lan' => network_map_optional_read(static fn(): array => network_map_read_lan($pdo, $tenantId, $clientId)),
        'lan_fresh_sec' => 3 * 3600 * lan_scan_interval_hours(),
        'presence' => network_map_read_presence($pdo, $tenantId, $clientId),
        'previous' => $previous,
    ];
}
