<?php
/**
 * Default-off, exact-device LLDP neighbor snapshots and conservative topology resolution.
 *
 * LLDP uses its own operation, cadence, schema, report kind, and capability. It shares only the
 * already-fenced SNMPv3 profile lease and the bounded pilot contract. No caller-supplied OID,
 * SNMP SET, management-address inference, cross-client edge, or port-number-to-ifIndex guess exists.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_interfaces.php';

const MP_SNMP_LLDP_REPORT_KIND = 'milepost-snmp-lldp-report-v1';
const MP_SNMP_LLDP_CAPABILITY = 'snmp_lldp_topology';
const MP_SNMP_LLDP_MAX_NEIGHBORS = 256;
const MP_SNMP_LLDP_INTERVAL_SEC = 3600;
/* Server-side hard cap on one LLDP generation's total lease lifetime, measured from the claim.
   The collector's own walk deadline is 60 seconds; renewals can never stretch a lease beyond this. */
const MP_SNMP_LLDP_MAX_LEASE_SEC = 300;

/** Exact boolean gate layered on the existing recurring SNMPv3 health posture. */
function snmp_lldp_enabled(?array $raw = null): bool
{
    $configured = $raw;
    if ($configured === null) {
        $value = cfg('network_snmp', []);
        $configured = is_array($value) ? $value : [];
    }
    return ($configured['lldp_topology_enabled'] ?? false) === true
        && snmp_health_gates_exact(snmp_foundation_settings($raw));
}

function snmp_lldp_schema_available(PDO $pdo): bool
{
    if ((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $st = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'
            AND name IN ('network_lldp_runs','network_lldp_neighbors')");
        return (int)$st->fetchColumn() === 2;
    }
    $st = $pdo->prepare("SELECT COUNT(DISTINCT table_name) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name IN ('network_lldp_runs','network_lldp_neighbors')");
    $st->execute();
    return (int)$st->fetchColumn() === 2;
}

/** Lifecycle writers distinguish true code-before-schema absence from partial/error state. */
function snmp_lldp_lifecycle_schema_present(PDO $pdo): bool
{
    return mp_lifecycle_optional_tables_present(
        $pdo,
        "SELECT COUNT(*) FROM sqlite_master WHERE type='table'
          AND name IN('network_lldp_runs','network_lldp_neighbors')",
        "SELECT COUNT(*) FROM information_schema.tables
          WHERE table_schema=DATABASE()
            AND table_name IN('network_lldp_runs','network_lldp_neighbors')",
        2
    );
}

function snmp_lldp_runtime_ready(
    ?array $raw = null,
    ?PDO $pdo = null,
    ?array $pilotState = null,
    ?DateTimeImmutable $now = null
): bool {
    if (!snmp_lldp_enabled($raw) || snmp_polling_master_secret($raw) === null) return false;
    $state = $pilotState ?? snmp_health_pilot_window_load($now, false);
    $safe = $state === null ? null : snmp_health_pilot_window_sanitize($state, $now, false);
    if ($safe === null) return false;
    if ($safe['kind'] === MP_SNMP_HEALTH_PILOT_KIND
        ? snmp_health_pilot_window_deadline($safe, $now) === null
        : snmp_health_admission_opt_in($safe, 'lldp_topology_enabled', $now) === []) return false;
    return $pdo === null || snmp_lldp_schema_available($pdo);
}

/** Bounded pilot: every target until its deadline. Ongoing monitoring: only LLDP-opted-in devices. */
function snmp_lldp_window_admits(?array $window, int $deviceId, ?DateTimeImmutable $now = null): bool
{
    return snmp_health_extra_window_admits($window, 'lldp_topology_enabled', $deviceId, $now);
}

function snmp_lldp_lease_expiry(
    array $window,
    DateTimeImmutable $now,
    DateTimeImmutable $acquiredAt,
    int $leaseSec
): ?DateTimeImmutable {
    return snmp_health_extra_lease_expiry($window, $now, $acquiredAt, $leaseSec, MP_SNMP_LLDP_MAX_LEASE_SEC);
}

function snmp_lldp_agent_supported(array $agent): bool
{
    return (int)($agent['is_archived'] ?? 1) === 0
        && snmp_health_pilot_agent_supported($agent)
        && mp_agent_has_capability($agent, MP_SNMP_LLDP_CAPABILITY);
}

/** @return list<array<string,mixed>> */
function snmp_lldp_eligible_candidates(array $rows, DateTimeImmutable $freshAfter): array
{
    $eligible = array_values(array_filter(
        snmp_collector_eligible_candidates($rows, $freshAfter),
        'snmp_lldp_agent_supported'
    ));
    usort($eligible, 'snmp_collector_candidate_compare');
    return $eligible;
}

/** Tenant-first producer lock matching suspension/close and the other SNMP operations. */
function snmp_lldp_active_agent_context(PDO $pdo, int $agentId): array
{
    if (!$pdo->inTransaction()) throw new RuntimeException('LLDP agent context requires a transaction');
    if ($agentId <= 0) throw new InvalidArgumentException('invalid authenticated agent');
    $tenantId = tenant_require();
    mp_active_tenant_write($pdo, $tenantId, static function(PDO $_pdo): void {});
    $st = $pdo->prepare('SELECT id,tenant_id,client_id,site_id,is_archived,os_name,agent_version,
            last_seen_at,capabilities_json
        FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');
    $st->execute([$tenantId, $agentId]);
    $agent = $st->fetch();
    if (!is_array($agent) || (int)($agent['is_archived'] ?? 1) !== 0
        || (int)($agent['tenant_id'] ?? 0) !== $tenantId || (int)($agent['client_id'] ?? 0) <= 0) {
        throw new RuntimeException('LLDP collector agent is unavailable');
    }
    return $agent;
}

/** @return array{device_id:int,ip:string}|null */
function snmp_lldp_target_sanitize($raw): ?array
{
    return snmp_interface_target_sanitize($raw);
}

function snmp_lldp_device_due(PDO $pdo, int $tenantId, int $deviceId, DateTimeImmutable $now): bool
{
    $st = tenant_prepare($pdo, "SELECT run_status,COALESCE(finished_at,started_at) AS terminal_at
        FROM network_lldp_runs WHERE tenant_id=? AND device_id=?
        ORDER BY scheduled_at DESC,id DESC LIMIT 1", $tenantId);
    $st->execute([$tenantId, $deviceId]);
    $row = $st->fetch();
    if (!is_array($row)) return true;
    if (!in_array((string)$row['run_status'], ['completed','failed','cancelled'], true)) return false;
    try {
        $last = new DateTimeImmutable((string)$row['terminal_at'], new DateTimeZone('UTC'));
    } catch (Throwable $e) {
        return false;
    }
    return $last->modify('+' . MP_SNMP_LLDP_INTERVAL_SEC . ' seconds') <= snmp_collector_now($now);
}

/** @return array{status:string,lease?:array<string,mixed>} */
function snmp_lldp_claim(
    PDO $pdo,
    int $authenticatedAgentId,
    ?DateTimeImmutable $now = null,
    ?array $rawSettings = null,
    ?array $pilotState = null
): array {
    if (!snmp_lldp_enabled($rawSettings)) return ['status' => 'disabled'];
    if (!snmp_lldp_schema_available($pdo)) throw new RuntimeException('SNMP LLDP schema is unavailable');
    $clock = snmp_collector_now($now);
    $window = $pilotState ?? snmp_health_pilot_window_load($clock, false);
    if ($window === null || snmp_health_pilot_window_sanitize($window, $clock, false) === null) {
        return ['status' => 'disabled'];
    }
    $settings = snmp_foundation_settings($rawSettings);
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
        throw new RuntimeException('LLDP claim transaction unavailable');
    }
    try {
        $agent = snmp_lldp_active_agent_context($pdo, $authenticatedAgentId);
        if (!snmp_lldp_agent_supported($agent)) {
            $pdo->rollBack();
            return ['status' => 'unsupported'];
        }
        $tenantId = (int)$agent['tenant_id'];
        $clientId = (int)$agent['client_id'];
        $at = snmp_collector_db_time($clock);
        $st = tenant_prepare($pdo, "SELECT p.id,p.site_id,p.lease_owner_agent_id,p.lease_generation,p.lease_expires_at,
                nc.collector_role,nc.priority_rank,cr.protocol_version
            FROM network_collectors nc
            JOIN network_scan_profiles p ON p.tenant_id=nc.tenant_id AND p.id=nc.profile_id
            JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
            WHERE nc.tenant_id=? AND p.tenant_id=? AND cr.tenant_id=? AND nc.agent_id=? AND p.client_id=?
              AND p.is_enabled=1 AND nc.is_enabled=1 AND cr.is_active=1
              AND p.protocol_policy='v3_only' AND cr.protocol_version='v3'
            ORDER BY p.id FOR UPDATE", $tenantId);
        $st->execute([$tenantId, $tenantId, $tenantId, $authenticatedAgentId, $clientId]);
        $profiles = $st->fetchAll();
        $staleRunsClosed = false;
        foreach (is_array($profiles) ? $profiles : [] as $profile) {
            $profileId = (int)$profile['id'];
            $contract = snmp_health_pilot_window_contract(
                $window,
                $tenantId,
                $clientId,
                $authenticatedAgentId,
                $profileId,
                $clock
            );
            $target = $contract === null ? null : snmp_lldp_target_sanitize([
                'device_id' => $contract['device_id'] ?? null,
                'ip' => $contract['ip'] ?? null,
            ]);
            if ($contract === null || $target === null
                || !snmp_lldp_window_admits($window, $target['device_id'], $clock)) continue;
            $row = snmp_health_pilot_runtime_contract_row(
                $pdo,
                $tenantId,
                $clientId,
                $authenticatedAgentId,
                $contract
            );
            $agentSite = ($agent['site_id'] ?? null) === null ? null : (int)$agent['site_id'];
            if ($row === null || !snmp_health_pilot_runtime_contract_matches(
                $contract,
                $row,
                $authenticatedAgentId,
                $agentSite
            )) continue;
            $siteId = $profile['site_id'] === null ? null : (int)$profile['site_id'];
            if ($siteId !== null && $siteId !== (int)($agent['site_id'] ?? 0)) continue;
            $owner = (int)($profile['lease_owner_agent_id'] ?? 0);
            if ($owner > 0 && (string)($profile['lease_expires_at'] ?? '') > $at) continue;
            $reclaimed = snmp_collector_reclaim_profile_work($pdo, $tenantId, $profileId, $clock);
            if (array_sum($reclaimed) > 0) $staleRunsClosed = true;
            $freshAfter = $clock->modify('-' . $settings['collector_stale_after_sec'] . ' seconds');
            $candidates = snmp_lldp_eligible_candidates(
                snmp_collector_profile_candidates($pdo, $tenantId, $profileId),
                $freshAfter
            );
            if ($candidates === [] || (int)$candidates[0]['agent_id'] !== $authenticatedAgentId) continue;
            if (!snmp_lldp_device_due($pdo, $tenantId, $target['device_id'], $clock)) continue;
            $token = snmp_collector_token_issue();
            $generation = (int)$profile['lease_generation'] + 1;
            if ($generation < 1) throw new RuntimeException('LLDP lease generation overflow');
            $expiry = snmp_lldp_lease_expiry($window, $clock, $clock, $settings['collector_lease_sec']);
            if ($expiry === null) {
                $pdo->rollBack();
                return ['status' => 'disabled'];
            }
            $update = tenant_prepare($pdo, 'UPDATE network_scan_profiles SET lease_owner_agent_id=?,lease_token_hash=?,
                    lease_generation=?,lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=?
                WHERE tenant_id=? AND id=?', $tenantId);
            $update->execute([
                $authenticatedAgentId,
                hash('sha256', $token),
                $generation,
                $at,
                $at,
                snmp_collector_db_time($expiry),
                $tenantId,
                $profileId,
            ]);
            if ($update->rowCount() !== 1) throw new RuntimeException('LLDP lease write failed');
            if (!$pdo->commit()) throw new RuntimeException('LLDP claim commit failed');
            return ['status' => 'assigned', 'lease' => [
                'operation' => 'lldp_poll',
                'profile_id' => $profileId,
                'tenant_id' => $tenantId,
                'client_id' => $clientId,
                'site_id' => $siteId,
                'credential_id' => (int)$contract['credential_id'],
                'credential_protocol' => 'v3',
                'collector_role' => (string)$profile['collector_role'],
                'generation' => $generation,
                'lease_token' => $token,
                'expires_at' => snmp_collector_db_time($expiry),
                'target' => $target,
            ]];
        }
        if ($staleRunsClosed) {
            if (!$pdo->commit()) throw new RuntimeException('LLDP stale-run cleanup commit failed');
        } else {
            $pdo->rollBack();
        }
        return ['status' => 'no_assignment'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** @return array{run_id:int,credential:array<string,string>,target:array{device_id:int,ip:string}} */
function snmp_lldp_materialize_assignment(
    PDO $pdo,
    int $agentId,
    string $agentBearer,
    array $lease,
    ?array $rawSettings = null,
    ?array $pilotState = null,
    ?DateTimeImmutable $now = null
): array {
    $master = snmp_polling_master_secret($rawSettings);
    if (!snmp_lldp_enabled($rawSettings) || $master === null) {
        throw new RuntimeException('SNMP LLDP polling is unavailable');
    }
    if (!snmp_lldp_schema_available($pdo)) throw new RuntimeException('SNMP LLDP schema is unavailable');
    $profileId = (int)($lease['profile_id'] ?? 0);
    $generation = (int)($lease['generation'] ?? 0);
    $token = (string)($lease['lease_token'] ?? '');
    $target = snmp_lldp_target_sanitize($lease['target'] ?? null);
    if (($lease['operation'] ?? null) !== 'lldp_poll' || $profileId <= 0 || $generation <= 0
        || !snmp_collector_token_valid($token) || $target === null) {
        throw new InvalidArgumentException('invalid LLDP lease');
    }
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
        throw new RuntimeException('LLDP assignment transaction unavailable');
    }
    try {
        $clock = snmp_collector_now($now);
        $agent = snmp_lldp_active_agent_context($pdo, $agentId);
        if (!snmp_lldp_agent_supported($agent)) throw new RuntimeException('unsupported LLDP collector');
        $tenantId = (int)$agent['tenant_id'];
        $clientId = (int)$agent['client_id'];
        $hash = hash('sha256', $token);
        $window = $pilotState ?? snmp_health_pilot_window_load($clock, false);
        $contract = $window === null ? null : snmp_health_pilot_window_contract(
            $window,
            $tenantId,
            $clientId,
            $agentId,
            $profileId,
            $clock
        );
        $expectedTarget = $contract === null ? null : snmp_lldp_target_sanitize([
            'device_id' => $contract['device_id'] ?? null,
            'ip' => $contract['ip'] ?? null,
        ]);
        if ($contract === null || $expectedTarget !== $target
            || !snmp_lldp_window_admits($window, $target['device_id'], $clock)) {
            throw new RuntimeException('LLDP pilot target scope changed');
        }
        $contractRow = snmp_health_pilot_runtime_contract_row($pdo, $tenantId, $clientId, $agentId, $contract);
        $agentSite = ($agent['site_id'] ?? null) === null ? null : (int)$agent['site_id'];
        if ($contractRow === null || !snmp_health_pilot_runtime_contract_matches(
            $contract,
            $contractRow,
            $agentId,
            $agentSite
        )) throw new RuntimeException('LLDP pilot contract changed');
        $st = tenant_prepare($pdo, "SELECT p.id,p.lease_generation,p.lease_expires_at,p.site_id,p.credential_id,
                nc.id AS collector_id,cr.protocol_version,cr.security_level,cr.username,cr.auth_protocol,
                cr.privacy_protocol,cr.secret_enc,cr.key_version
            FROM network_scan_profiles p
            JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
            JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id
            JOIN network_devices d ON d.tenant_id=p.tenant_id AND d.client_id=p.client_id
                AND d.discovery_profile_id=p.id AND d.id=? AND d.device_status<>'retired'
            JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id
                AND a.is_primary=1 AND a.ip_address=?
            WHERE p.tenant_id=? AND cr.tenant_id=? AND p.id=? AND p.client_id=?
              AND p.lease_owner_agent_id=? AND p.lease_token_hash=? AND p.lease_generation=?
              AND p.lease_expires_at>NOW() AND p.is_enabled=1 AND p.protocol_policy='v3_only'
              AND cr.protocol_version='v3' AND cr.is_active=1 AND nc.agent_id=? AND nc.id=? AND nc.is_enabled=1
            FOR UPDATE", $tenantId);
        $st->execute([
            $target['device_id'],
            $target['ip'],
            $tenantId,
            $tenantId,
            $profileId,
            $clientId,
            $agentId,
            $hash,
            $generation,
            $agentId,
            $contract['collector_id'],
        ]);
        $row = $st->fetch();
        if (!is_array($row) || ($row['site_id'] !== null && (int)$row['site_id'] !== (int)($agent['site_id'] ?? 0))
            || (int)$row['credential_id'] !== (int)$contract['credential_id']) {
            throw new RuntimeException('LLDP lease is not materializable');
        }
        $secret = snmp_secret_decrypt(
            (string)$row['secret_enc'],
            $master,
            $tenantId,
            $clientId,
            'v3',
            (int)$row['key_version']
        );
        $payload = $secret === null ? null : snmp_polling_credential_payload($row, $secret, false);
        if ($payload === null) throw new RuntimeException('LLDP credential is unavailable');
        $existing = tenant_prepare($pdo, "SELECT id,device_id,collector_agent_id,run_status
            FROM network_lldp_runs WHERE tenant_id=? AND profile_id=? AND lease_generation=? FOR UPDATE", $tenantId);
        $existing->execute([$tenantId, $profileId, $generation]);
        $prior = $existing->fetch();
        if (is_array($prior)) {
            if ((int)$prior['device_id'] !== $target['device_id']
                || (int)$prior['collector_agent_id'] !== $agentId
                || (string)$prior['run_status'] !== 'running') {
                throw new RuntimeException('LLDP generation is already terminal');
            }
            $runId = (int)$prior['id'];
        } else {
            $at = snmp_collector_db_time($clock);
            $cancel = tenant_prepare($pdo, "UPDATE network_lldp_runs SET run_status='cancelled',failure_code='',
                    neighbor_count=0,sys_uptime_ticks=NULL,remote_table_change_ticks=NULL,
                    local_chassis_subtype=NULL,local_chassis_id_hex='',report_hash='',observed_at=NULL,
                    finished_at=GREATEST(started_at,?)
                WHERE tenant_id=? AND profile_id=? AND run_status='running'", $tenantId);
            $cancel->execute([$at, $tenantId, $profileId]);
            $insert = tenant_prepare($pdo, "INSERT INTO network_lldp_runs
                (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
                VALUES(?,?,?,?,?,'running',?,?)", $tenantId);
            $insert->execute([$tenantId, $profileId, $target['device_id'], $agentId, $generation, $at, $at]);
            $runId = (int)$pdo->lastInsertId();
            if ($runId <= 0) throw new RuntimeException('LLDP run was not created');
        }
        $leaseExpiry = new DateTimeImmutable((string)$row['lease_expires_at'], new DateTimeZone('UTC'));
        $ttl = $clock->modify('+' . MP_SNMP_CREDENTIAL_TTL_SEC . ' seconds');
        $bound = snmp_lldp_lease_expiry($window, $clock, $clock, MP_SNMP_LLDP_MAX_LEASE_SEC);
        if ($bound === null) throw new RuntimeException('LLDP admission is closed');
        $envelopeExpiry = $ttl < $leaseExpiry ? $ttl : $leaseExpiry;
        if ($bound < $envelopeExpiry) $envelopeExpiry = $bound;
        $expiresAt = snmp_collector_db_time($envelopeExpiry);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) throw new RuntimeException('LLDP credential encoding failed');
        $envelope = snmp_polling_envelope_seal($json, $agentBearer, $profileId, $generation, $expiresAt);
        if (!$pdo->commit()) throw new RuntimeException('LLDP assignment commit failed');
        return ['run_id' => $runId, 'credential' => $envelope, 'target' => $target];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function snmp_lldp_uint32($raw): ?int
{
    return is_int($raw) && $raw >= 0 && $raw <= 4_294_967_295 ? $raw : null;
}

function snmp_lldp_subtype($raw): ?int
{
    return is_int($raw) && $raw >= 1 && $raw <= 7 ? $raw : null;
}

function snmp_lldp_hex($raw, int $maximumBytes = 255): ?string
{
    if (!is_string($raw) || $raw === '' || strlen($raw) > $maximumBytes * 2
        || (strlen($raw) % 2) !== 0 || preg_match('/^[0-9a-f]+$/D', $raw) !== 1) return null;
    return $raw;
}

function snmp_lldp_capabilities($raw): ?string
{
    return is_string($raw) && ($raw === '' || preg_match('/^[0-9a-f]{2}$/D', $raw) === 1)
        ? $raw
        : null;
}

/** Stable server-owned identity; the transient lldpRem time/index tuple is deliberately excluded. */
function snmp_lldp_neighbor_key(array $row): string
{
    $identity = [
        (int)$row['local_port_num'],
        (int)$row['remote_chassis_id_subtype'],
        (string)$row['remote_chassis_id_hex'],
        (int)$row['remote_port_id_subtype'],
        (string)$row['remote_port_id_hex'],
    ];
    $json = json_encode($identity, JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) throw new RuntimeException('LLDP neighbor identity unavailable');
    return hash('sha256', $json);
}

/** @return array<string,mixed>|null strict completed-empty/completed-nonempty or failed report. */
function snmp_lldp_report_sanitize($raw): ?array
{
    if (!is_array($raw) || array_is_list($raw)) return null;
    $keys = array_keys($raw);
    sort($keys);
    $expected = [
        'device_id','failure_code','generation','is_truncated','kind','lease_token',
        'local_chassis_id_hex','local_chassis_id_subtype','neighbors','profile_id',
        'remote_table_change_ticks','run_id','status','sys_uptime_ticks',
    ];
    sort($expected);
    if ($keys !== $expected || ($raw['kind'] ?? null) !== MP_SNMP_LLDP_REPORT_KIND) return null;
    foreach (['run_id','profile_id','device_id','generation'] as $key) {
        if (!is_int($raw[$key]) || $raw[$key] <= 0) return null;
    }
    $token = is_string($raw['lease_token']) ? $raw['lease_token'] : '';
    if (!snmp_collector_token_valid($token) || $raw['is_truncated'] !== false) return null;
    $status = is_string($raw['status']) ? $raw['status'] : '';
    $failure = is_string($raw['failure_code']) ? $raw['failure_code'] : '';
    $failures = [
        'unsupported','timeout','auth_report_rejected','transport_error','protocol_error',
        'deadline','neighbor_limit','collector_error',
    ];
    $neighbors = $raw['neighbors'];
    if (!is_array($neighbors) || !array_is_list($neighbors)
        || count($neighbors) > MP_SNMP_LLDP_MAX_NEIGHBORS) return null;
    if ($status === 'failed') {
        if (!in_array($failure, $failures, true)
            || $raw['sys_uptime_ticks'] !== null
            || $raw['remote_table_change_ticks'] !== null
            || $raw['local_chassis_id_subtype'] !== null
            || $raw['local_chassis_id_hex'] !== ''
            || $neighbors !== []) return null;
        $uptime = null;
        $change = null;
        $localSubtype = null;
        $localChassisHex = '';
    } elseif ($status === 'completed') {
        if ($failure !== 'none') return null;
        $uptime = snmp_lldp_uint32($raw['sys_uptime_ticks']);
        $change = snmp_lldp_uint32($raw['remote_table_change_ticks']);
        $localSubtype = snmp_lldp_subtype($raw['local_chassis_id_subtype']);
        $localChassisHex = snmp_lldp_hex($raw['local_chassis_id_hex']);
        if ($uptime === null || $change === null || $localSubtype === null || $localChassisHex === null) return null;
    } else {
        return null;
    }
    $clean = [];
    $seen = [];
    foreach ($neighbors as $item) {
        if (!is_array($item) || array_is_list($item)) return null;
        $itemKeys = array_keys($item);
        sort($itemKeys);
        $wanted = [
            'local_port_desc','local_port_id_hex','local_port_id_subtype','local_port_num',
            'remote_capabilities_enabled','remote_capabilities_supported','remote_chassis_id_hex',
            'remote_chassis_id_subtype','remote_port_desc','remote_port_id_hex',
            'remote_port_id_subtype','remote_system_desc','remote_system_name',
        ];
        sort($wanted);
        if ($itemKeys !== $wanted
            || !is_int($item['local_port_num'])
            || $item['local_port_num'] < 1
            || $item['local_port_num'] > 4096) return null;
        $localPortSubtype = snmp_lldp_subtype($item['local_port_id_subtype']);
        $remoteChassisSubtype = snmp_lldp_subtype($item['remote_chassis_id_subtype']);
        $remotePortSubtype = snmp_lldp_subtype($item['remote_port_id_subtype']);
        $localPortHex = snmp_lldp_hex($item['local_port_id_hex']);
        $remoteChassisHex = snmp_lldp_hex($item['remote_chassis_id_hex']);
        $remotePortHex = snmp_lldp_hex($item['remote_port_id_hex']);
        $localPortDesc = snmp_interface_text($item['local_port_desc'], 255);
        $remotePortDesc = snmp_interface_text($item['remote_port_desc'], 255);
        $remoteSystemName = snmp_interface_text($item['remote_system_name'], 255);
        $remoteSystemDesc = snmp_interface_text($item['remote_system_desc'], 255);
        $supported = snmp_lldp_capabilities($item['remote_capabilities_supported']);
        $enabled = snmp_lldp_capabilities($item['remote_capabilities_enabled']);
        if ($localPortSubtype === null || $remoteChassisSubtype === null || $remotePortSubtype === null
            || $localPortHex === null || $remoteChassisHex === null || $remotePortHex === null
            || $localPortDesc === null || $remotePortDesc === null
            || $remoteSystemName === null || $remoteSystemDesc === null
            || $supported === null || $enabled === null) return null;
        $row = [
            'local_port_num' => $item['local_port_num'],
            'local_port_id_subtype' => $localPortSubtype,
            'local_port_id_hex' => $localPortHex,
            'local_port_desc' => $localPortDesc,
            'remote_chassis_id_subtype' => $remoteChassisSubtype,
            'remote_chassis_id_hex' => $remoteChassisHex,
            'remote_port_id_subtype' => $remotePortSubtype,
            'remote_port_id_hex' => $remotePortHex,
            'remote_port_desc' => $remotePortDesc,
            'remote_system_name' => $remoteSystemName,
            'remote_system_desc' => $remoteSystemDesc,
            'remote_capabilities_supported' => $supported,
            'remote_capabilities_enabled' => $enabled,
        ];
        $key = snmp_lldp_neighbor_key($row);
        if (isset($seen[$key])) return null;
        $seen[$key] = true;
        $row['neighbor_key'] = $key;
        $clean[] = $row;
    }
    usort($clean, static fn(array $a, array $b): int => strcmp($a['neighbor_key'], $b['neighbor_key']));
    return [
        'kind' => MP_SNMP_LLDP_REPORT_KIND,
        'run_id' => $raw['run_id'],
        'profile_id' => $raw['profile_id'],
        'device_id' => $raw['device_id'],
        'generation' => $raw['generation'],
        'lease_token' => $token,
        'status' => $status,
        'failure_code' => $failure,
        'sys_uptime_ticks' => $uptime,
        'remote_table_change_ticks' => $change,
        'local_chassis_id_subtype' => $localSubtype,
        'local_chassis_id_hex' => $localChassisHex,
        'is_truncated' => false,
        'neighbors' => $clean,
    ];
}

function snmp_lldp_report_fingerprint(array $report): string
{
    $copy = $report;
    unset($copy['lease_token']);
    $json = json_encode($copy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) throw new RuntimeException('LLDP report fingerprint unavailable');
    return hash('sha256', $json);
}

/** @return array{status:string,neighbors:int} */
function snmp_lldp_ingest_report(
    PDO $pdo,
    int $authenticatedAgentId,
    array $raw,
    ?array $rawSettings = null,
    ?DateTimeImmutable $now = null,
    ?array $pilotState = null
): array {
    if (!snmp_lldp_enabled($rawSettings)) return ['status' => 'disabled', 'neighbors' => 0];
    if (!snmp_lldp_schema_available($pdo)) throw new RuntimeException('SNMP LLDP schema is unavailable');
    $report = snmp_lldp_report_sanitize($raw);
    if ($report === null) throw new InvalidArgumentException('invalid LLDP report');
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
        throw new RuntimeException('LLDP report transaction unavailable');
    }
    try {
        $boundTenantId = tenant_require();
        $clock = snmp_collector_now($now);
        $at = snmp_collector_db_time($clock);
        $agent = snmp_lldp_active_agent_context($pdo, $authenticatedAgentId);
        if (!snmp_lldp_agent_supported($agent)) throw new RuntimeException('unsupported LLDP collector');
        $tenantId = (int)$agent['tenant_id'];
        $clientId = (int)$agent['client_id'];
        if ($tenantId !== $boundTenantId) throw new TenantLifecycleInvalid('LLDP report tenant lineage changed');
        $profileId = $report['profile_id'];
        $deviceId = $report['device_id'];
        $generation = $report['generation'];
        $window = $pilotState ?? snmp_health_pilot_window_load($clock, false);
        $contract = $window === null ? null : snmp_health_pilot_window_contract(
            $window,
            $tenantId,
            $clientId,
            $authenticatedAgentId,
            $profileId,
            $clock
        );
        $expectedTarget = $contract === null ? null : snmp_lldp_target_sanitize([
            'device_id' => $contract['device_id'] ?? null,
            'ip' => $contract['ip'] ?? null,
        ]);
        if ($contract === null || $expectedTarget === null || $expectedTarget['device_id'] !== $deviceId
            || !snmp_lldp_window_admits($window, $deviceId, $clock)) {
            throw new RuntimeException('LLDP report target is outside pilot scope');
        }
        $contractRow = snmp_health_pilot_runtime_contract_row(
            $pdo,
            $tenantId,
            $clientId,
            $authenticatedAgentId,
            $contract
        );
        $agentSite = ($agent['site_id'] ?? null) === null ? null : (int)$agent['site_id'];
        if ($contractRow === null || !snmp_health_pilot_runtime_contract_matches(
            $contract,
            $contractRow,
            $authenticatedAgentId,
            $agentSite
        )) throw new RuntimeException('LLDP pilot contract changed');
        $tokenHash = hash('sha256', $report['lease_token']);
        $st = tenant_prepare($pdo, "SELECT p.client_id,p.site_id,p.lease_generation,p.lease_expires_at,
                r.device_id,r.collector_agent_id,r.lease_generation AS run_generation,r.run_status,
                r.report_hash,r.started_at
            FROM network_scan_profiles p
            JOIN network_lldp_runs r ON r.tenant_id=p.tenant_id AND r.profile_id=p.id
            JOIN network_devices d ON d.tenant_id=p.tenant_id AND d.client_id=p.client_id
                AND d.discovery_profile_id=p.id AND d.id=r.device_id AND d.device_status<>'retired'
            WHERE p.tenant_id=? AND r.tenant_id=? AND p.id=? AND r.id=? AND p.client_id=?
              AND p.lease_owner_agent_id=? AND p.lease_token_hash=? AND p.lease_generation=?
              AND p.lease_expires_at>? AND p.is_enabled=1
            FOR UPDATE", $tenantId);
        $st->execute([
            $tenantId,
            $tenantId,
            $profileId,
            $report['run_id'],
            $clientId,
            $authenticatedAgentId,
            $tokenHash,
            $generation,
            $at,
        ]);
        $run = $st->fetch();
        if (!is_array($run) || (int)$run['device_id'] !== $deviceId
            || (int)$run['collector_agent_id'] !== $authenticatedAgentId
            || (int)$run['run_generation'] !== $generation
            || ($run['site_id'] !== null && (int)$run['site_id'] !== (int)($agent['site_id'] ?? 0))) {
            throw new RuntimeException('LLDP report lease is no longer valid');
        }
        $fingerprint = snmp_lldp_report_fingerprint($report);
        if (in_array((string)$run['run_status'], ['completed','failed'], true)) {
            if (!hash_equals((string)$run['report_hash'], $fingerprint)) {
                throw new RuntimeException('terminal LLDP report does not match stored result');
            }
            $pdo->rollBack();
            return ['status' => 'already_reported', 'neighbors' => count($report['neighbors'])];
        }
        if ((string)$run['run_status'] !== 'running') throw new RuntimeException('LLDP run is not reportable');
        $effectiveAt = max($at, (string)$run['started_at']);
        if ($report['status'] === 'failed') {
            $finish = tenant_prepare($pdo, "UPDATE network_lldp_runs SET run_status='failed',failure_code=?,
                    neighbor_count=0,sys_uptime_ticks=NULL,remote_table_change_ticks=NULL,
                    local_chassis_subtype=NULL,local_chassis_id_hex='',report_hash=?,observed_at=NULL,finished_at=?
                WHERE tenant_id=? AND id=? AND run_status='running'", $tenantId);
            $finish->execute([$report['failure_code'], $fingerprint, $effectiveAt, $tenantId, $report['run_id']]);
            if ($finish->rowCount() !== 1) throw new RuntimeException('LLDP failure completion lost ownership');
            if (!$pdo->commit()) throw new RuntimeException('LLDP report commit failed');
            return ['status' => 'stored', 'neighbors' => 0];
        }
        $priorSt = tenant_prepare($pdo, 'SELECT neighbor_key,last_seen_at,missing_since
            FROM network_lldp_neighbors WHERE tenant_id=? AND device_id=? ORDER BY neighbor_key FOR UPDATE', $tenantId);
        $priorSt->execute([$tenantId, $deviceId]);
        foreach ($priorSt->fetchAll() ?: [] as $prior) {
            if ((string)$prior['last_seen_at'] > $effectiveAt) $effectiveAt = (string)$prior['last_seen_at'];
            if ($prior['missing_since'] !== null && (string)$prior['missing_since'] > $effectiveAt) {
                $effectiveAt = (string)$prior['missing_since'];
            }
        }
        $upsert = tenant_prepare($pdo, "INSERT INTO network_lldp_neighbors
            (tenant_id,device_id,neighbor_key,last_lldp_run_id,local_port_num,local_port_id_subtype,
             local_port_id_hex,local_port_desc,remote_chassis_id_subtype,remote_chassis_id_hex,
             remote_port_id_subtype,remote_port_id_hex,remote_port_desc,remote_system_name,
             remote_system_desc,remote_capabilities_supported,remote_capabilities_enabled,
             is_present,missing_since,last_seen_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,NULL,?,?)
            ON DUPLICATE KEY UPDATE last_lldp_run_id=VALUES(last_lldp_run_id),
             local_port_num=VALUES(local_port_num),local_port_id_subtype=VALUES(local_port_id_subtype),
             local_port_id_hex=VALUES(local_port_id_hex),local_port_desc=VALUES(local_port_desc),
             remote_chassis_id_subtype=VALUES(remote_chassis_id_subtype),
             remote_chassis_id_hex=VALUES(remote_chassis_id_hex),
             remote_port_id_subtype=VALUES(remote_port_id_subtype),remote_port_id_hex=VALUES(remote_port_id_hex),
             remote_port_desc=VALUES(remote_port_desc),remote_system_name=VALUES(remote_system_name),
             remote_system_desc=VALUES(remote_system_desc),
             remote_capabilities_supported=VALUES(remote_capabilities_supported),
             remote_capabilities_enabled=VALUES(remote_capabilities_enabled),
             is_present=1,missing_since=NULL,last_seen_at=VALUES(last_seen_at),updated_at=VALUES(updated_at)", $tenantId);
        $seen = [];
        foreach ($report['neighbors'] as $item) {
            $seen[] = $item['neighbor_key'];
            $upsert->execute([
                $tenantId,$deviceId,$item['neighbor_key'],$report['run_id'],$item['local_port_num'],
                $item['local_port_id_subtype'],$item['local_port_id_hex'],$item['local_port_desc'],
                $item['remote_chassis_id_subtype'],$item['remote_chassis_id_hex'],
                $item['remote_port_id_subtype'],$item['remote_port_id_hex'],$item['remote_port_desc'],
                $item['remote_system_name'],$item['remote_system_desc'],
                $item['remote_capabilities_supported'],$item['remote_capabilities_enabled'],
                $effectiveAt,$effectiveAt,
            ]);
        }
        if ($seen === []) {
            $missing = tenant_prepare($pdo, 'UPDATE network_lldp_neighbors SET is_present=0,
                missing_since=COALESCE(missing_since,?),updated_at=?
                WHERE tenant_id=? AND device_id=? AND is_present=1', $tenantId);
            $missing->execute([$effectiveAt, $effectiveAt, $tenantId, $deviceId]);
        } else {
            $marks = implode(',', array_fill(0, count($seen), '?'));
            $missing = tenant_prepare($pdo, "UPDATE network_lldp_neighbors SET is_present=0,
                missing_since=COALESCE(missing_since,?),updated_at=?
                WHERE tenant_id=? AND device_id=? AND is_present=1 AND neighbor_key NOT IN ($marks)", $tenantId);
            $missing->execute(array_merge([$effectiveAt, $effectiveAt, $tenantId, $deviceId], $seen));
        }
        $finish = tenant_prepare($pdo, "UPDATE network_lldp_runs SET run_status='completed',failure_code='',
                neighbor_count=?,sys_uptime_ticks=?,remote_table_change_ticks=?,local_chassis_subtype=?,
                local_chassis_id_hex=?,report_hash=?,observed_at=?,finished_at=?
            WHERE tenant_id=? AND id=? AND run_status='running'", $tenantId);
        $finish->execute([
            count($report['neighbors']),$report['sys_uptime_ticks'],$report['remote_table_change_ticks'],
            $report['local_chassis_id_subtype'],$report['local_chassis_id_hex'],$fingerprint,
            $effectiveAt,$effectiveAt,$tenantId,$report['run_id'],
        ]);
        if ($finish->rowCount() !== 1) throw new RuntimeException('LLDP completion lost ownership');
        if (!$pdo->commit()) throw new RuntimeException('LLDP report commit failed');
        return ['status' => 'stored', 'neighbors' => count($report['neighbors'])];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Intercept and hard-cap an active LLDP lease before generic discovery renewal. */
function snmp_lldp_renew(
    PDO $pdo,
    int $agentId,
    string $token,
    int $generation,
    ?DateTimeImmutable $now = null,
    ?array $rawSettings = null,
    ?array $pilotState = null
): array {
    if ($agentId <= 0 || $generation <= 0 || !snmp_collector_token_valid($token)) {
        throw new InvalidArgumentException('invalid LLDP renewal');
    }
    if (!snmp_lldp_schema_available($pdo)) return ['matched' => false, 'status' => 'no_assignment'];
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
        throw new RuntimeException('LLDP renewal transaction unavailable');
    }
    try {
        $clock = snmp_collector_now($now);
        $agent = snmp_lldp_active_agent_context($pdo, $agentId);
        $tenantId = (int)$agent['tenant_id'];
        $clientId = (int)$agent['client_id'];
        $hash = hash('sha256', $token);
        $st = tenant_prepare($pdo, 'SELECT id,lease_generation,lease_acquired_at,lease_expires_at FROM network_scan_profiles
            WHERE tenant_id=? AND client_id=? AND lease_owner_agent_id=? AND lease_token_hash=? FOR UPDATE', $tenantId);
        $st->execute([$tenantId, $clientId, $agentId, $hash]);
        $profile = $st->fetch();
        if (!is_array($profile)) {
            $pdo->rollBack();
            return ['matched' => false, 'status' => 'no_assignment'];
        }
        $profileId = (int)$profile['id'];
        $runSt = tenant_prepare($pdo, 'SELECT id,device_id,run_status FROM network_lldp_runs
            WHERE tenant_id=? AND profile_id=? AND collector_agent_id=? AND lease_generation=? FOR UPDATE', $tenantId);
        $runSt->execute([$tenantId, $profileId, $agentId, $generation]);
        $run = $runSt->fetch();
        if (!is_array($run)) {
            $pdo->rollBack();
            return ['matched' => false, 'status' => 'no_assignment'];
        }
        if ((int)$profile['lease_generation'] !== $generation) {
            $pdo->rollBack();
            return ['matched' => true, 'status' => 'superseded'];
        }
        $window = $pilotState ?? snmp_health_pilot_window_load($clock, false);
        $contract = $window === null ? null : snmp_health_pilot_window_contract(
            $window,
            $tenantId,
            $clientId,
            $agentId,
            $profileId,
            $clock
        );
        $contractRow = $contract === null ? null : snmp_health_pilot_runtime_contract_row(
            $pdo,
            $tenantId,
            $clientId,
            $agentId,
            $contract
        );
        $agentSite = ($agent['site_id'] ?? null) === null ? null : (int)$agent['site_id'];
        $binding = $contract !== null && $contractRow !== null
            && snmp_health_pilot_runtime_contract_matches($contract, $contractRow, $agentId, $agentSite)
            && (int)$contract['device_id'] === (int)$run['device_id'];
        $allowed = snmp_lldp_enabled($rawSettings)
            && snmp_lldp_agent_supported($agent)
            && $binding
            && (string)$run['run_status'] === 'running'
            && (string)$profile['lease_expires_at'] > snmp_collector_db_time($clock)
            && snmp_lldp_window_admits($window, (int)$run['device_id'], $clock);
        $expiry = null;
        if ($allowed && ($profile['lease_acquired_at'] ?? null) !== null) {
            /* Total-lifetime hard cap: measured from the generation's claim, not from this renewal. */
            try {
                $acquiredAt = new DateTimeImmutable((string)$profile['lease_acquired_at'], new DateTimeZone('UTC'));
                $expiry = snmp_lldp_lease_expiry(
                    $window, $clock, $acquiredAt, snmp_foundation_settings($rawSettings)['collector_lease_sec']
                );
            } catch (Throwable $e) {
                $expiry = null;
            }
        }
        if (!$allowed || $expiry === null) {
            $at = snmp_collector_db_time($clock);
            $cancel = tenant_prepare($pdo, "UPDATE network_lldp_runs SET run_status='cancelled',failure_code='',
                    neighbor_count=0,sys_uptime_ticks=NULL,remote_table_change_ticks=NULL,
                    local_chassis_subtype=NULL,local_chassis_id_hex='',report_hash='',observed_at=NULL,
                    finished_at=GREATEST(started_at,?)
                WHERE tenant_id=? AND id=? AND run_status='running'", $tenantId);
            $cancel->execute([$at, $tenantId, (int)$run['id']]);
            $clear = tenant_prepare($pdo, 'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
                    lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
                WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_token_hash=? AND lease_generation=?', $tenantId);
            $clear->execute([$tenantId, $profileId, $agentId, $hash, $generation]);
            if (!$pdo->commit()) throw new RuntimeException('LLDP renewal stop commit failed');
            return ['matched' => true, 'status' => 'expired'];
        }
        $at = snmp_collector_db_time($clock);
        $until = snmp_collector_db_time($expiry);
        $update = tenant_prepare($pdo, 'UPDATE network_scan_profiles SET lease_renewed_at=?,lease_expires_at=?
            WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_token_hash=? AND lease_generation=?', $tenantId);
        $update->execute([$at, $until, $tenantId, $profileId, $agentId, $hash, $generation]);
        if ($update->rowCount() > 1) throw new RuntimeException('LLDP renewal matched multiple leases');
        if (!$pdo->commit()) throw new RuntimeException('LLDP renewal commit failed');
        return ['matched' => true, 'status' => 'renewed', 'expires_at' => $until];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Release remains gate-independent so shutdown cannot strand a topology run. */
function snmp_lldp_release(PDO $pdo, int $agentId, string $token, int $generation): array
{
    if ($agentId <= 0 || $generation <= 0 || !snmp_collector_token_valid($token)) {
        throw new InvalidArgumentException('invalid LLDP release');
    }
    if (!snmp_lldp_schema_available($pdo)) return ['matched' => false, 'status' => 'no_assignment'];
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
        throw new RuntimeException('LLDP release transaction unavailable');
    }
    try {
        $agent = snmp_collector_agent_context($pdo, $agentId, false);
        $tenantId = (int)$agent['tenant_id'];
        $hash = hash('sha256', $token);
        $st = tenant_prepare($pdo, 'SELECT id,lease_generation FROM network_scan_profiles
            WHERE tenant_id=? AND lease_owner_agent_id=? AND lease_token_hash=? FOR UPDATE', $tenantId);
        $st->execute([$tenantId, $agentId, $hash]);
        $profile = $st->fetch();
        if (!is_array($profile)) {
            $pdo->rollBack();
            return ['matched' => false, 'status' => 'no_assignment'];
        }
        $profileId = (int)$profile['id'];
        $runSt = tenant_prepare($pdo, 'SELECT id FROM network_lldp_runs
            WHERE tenant_id=? AND profile_id=? AND collector_agent_id=? AND lease_generation=? FOR UPDATE', $tenantId);
        $runSt->execute([$tenantId, $profileId, $agentId, $generation]);
        $runId = (int)($runSt->fetchColumn() ?: 0);
        if ((int)$profile['lease_generation'] !== $generation) {
            $pdo->rollBack();
            return ['matched' => true, 'status' => 'superseded'];
        }
        if ($runId > 0) {
            $at = snmp_collector_db_time(snmp_collector_now());
            $cancel = tenant_prepare($pdo, "UPDATE network_lldp_runs SET run_status='cancelled',failure_code='',
                    neighbor_count=0,sys_uptime_ticks=NULL,remote_table_change_ticks=NULL,
                    local_chassis_subtype=NULL,local_chassis_id_hex='',report_hash='',observed_at=NULL,
                    finished_at=GREATEST(started_at,?)
                WHERE tenant_id=? AND id=? AND run_status='running'", $tenantId);
            $cancel->execute([$at, $tenantId, $runId]);
        }
        $clear = tenant_prepare($pdo, 'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
                lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
            WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_token_hash=? AND lease_generation=?', $tenantId);
        $clear->execute([$tenantId, $profileId, $agentId, $hash, $generation]);
        if ($clear->rowCount() !== 1) throw new RuntimeException('LLDP release lost lease');
        if (!$pdo->commit()) throw new RuntimeException('LLDP release commit failed');
        return ['matched' => true, 'status' => 'released'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Cancel exact-device work during retirement while retaining its last successful topology. */
function snmp_lldp_cancel_device_runs(PDO $pdo, int $tenantId, int $deviceId, string $at): int
{
    if (!$pdo->inTransaction() || $tenantId <= 0 || $deviceId <= 0) {
        throw new InvalidArgumentException('invalid LLDP retirement');
    }
    if (!snmp_lldp_lifecycle_schema_present($pdo)) return 0;
    $st = tenant_prepare($pdo, 'SELECT id,profile_id,collector_agent_id,lease_generation FROM network_lldp_runs
        WHERE tenant_id=? AND device_id=? AND run_status=\'running\' ORDER BY id FOR UPDATE', $tenantId);
    $st->execute([$tenantId, $deviceId]);
    $runs = $st->fetchAll();
    $cancel = tenant_prepare($pdo, "UPDATE network_lldp_runs SET run_status='cancelled',failure_code='',
            neighbor_count=0,sys_uptime_ticks=NULL,remote_table_change_ticks=NULL,
            local_chassis_subtype=NULL,local_chassis_id_hex='',report_hash='',observed_at=NULL,
            finished_at=GREATEST(started_at,?)
        WHERE tenant_id=? AND device_id=? AND run_status='running'", $tenantId);
    $cancel->execute([$at, $tenantId, $deviceId]);
    foreach (is_array($runs) ? $runs : [] as $run) {
        $clear = tenant_prepare($pdo, 'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
                lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
            WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_generation=?', $tenantId);
        $clear->execute([
            $tenantId,
            (int)$run['profile_id'],
            (int)$run['collector_agent_id'],
            (int)$run['lease_generation'],
        ]);
    }
    return $cancel->rowCount();
}

/** Close one bounded batch whose shared profile lease is no longer authoritative. */
function snmp_lldp_close_stale_runs(
    PDO $pdo,
    int $tenantId,
    ?DateTimeImmutable $now = null,
    int $limit = 1000
): int {
    if ($tenantId <= 0 || $limit < 1 || $limit > 1000) {
        throw new InvalidArgumentException('invalid LLDP stale-run request');
    }
    if (!snmp_lldp_schema_available($pdo)) return 0;
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) {
        throw new RuntimeException('LLDP stale-run transaction unavailable');
    }
    try {
        $tenant = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
        $tenant->execute([$tenantId]);
        $status = (string)($tenant->fetchColumn() ?: '');
        if ($status === '') throw new TenantLifecycleInvalid('LLDP stale-run tenant is unavailable');
        if ($status !== 'active') {
            $pdo->rollBack();
            return 0;
        }
        $ids = tenant_prepare($pdo, "SELECT r.id FROM network_lldp_runs r
            JOIN network_scan_profiles p ON p.tenant_id=r.tenant_id AND p.id=r.profile_id
            WHERE r.tenant_id=? AND p.tenant_id=? AND r.run_status='running'
              AND (p.lease_owner_agent_id IS NULL OR p.lease_generation<>r.lease_generation
                OR p.lease_expires_at IS NULL OR p.lease_expires_at<NOW())
            ORDER BY r.id LIMIT " . $limit . ' FOR UPDATE', $tenantId);
        $ids->execute([$tenantId, $tenantId]);
        $staleIds = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
        if ($staleIds === []) {
            if (!$pdo->commit()) throw new RuntimeException('LLDP stale-run empty commit failed');
            return 0;
        }
        $marks = implode(',', array_fill(0, count($staleIds), '?'));
        $at = snmp_collector_db_time(snmp_collector_now($now));
        $close = tenant_prepare($pdo, "UPDATE network_lldp_runs
            SET run_status='cancelled',failure_code='',neighbor_count=0,sys_uptime_ticks=NULL,
                remote_table_change_ticks=NULL,local_chassis_subtype=NULL,local_chassis_id_hex='',
                report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,?)
            WHERE tenant_id=? AND id IN ($marks) AND run_status='running'", $tenantId);
        $close->execute(array_merge([$at, $tenantId], $staleIds));
        if ($close->rowCount() !== count($staleIds)) {
            throw new RuntimeException('LLDP stale-run batch lost ownership');
        }
        if (!$pdo->commit()) throw new RuntimeException('LLDP stale-run commit failed');
        return count($staleIds);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Preserve latest device attempts and every successful run referenced by the retained snapshot. */
function snmp_lldp_prune_runs(PDO $pdo, int $tenantId, string $cutoff, int $limit = 1000): int
{
    if ($tenantId <= 0 || $limit < 1 || $limit > 1000
        || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $cutoff) !== 1) {
        throw new InvalidArgumentException('invalid LLDP retention request');
    }
    if (!snmp_lldp_schema_available($pdo)) return 0;
    $ids = tenant_prepare($pdo, "SELECT r.id FROM network_lldp_runs r
        WHERE r.tenant_id=? AND r.run_status IN ('completed','failed','cancelled')
          AND r.finished_at<?
          AND NOT EXISTS(SELECT 1 FROM network_lldp_neighbors n
            WHERE n.tenant_id=r.tenant_id AND n.last_lldp_run_id=r.id)
          AND EXISTS(SELECT 1 FROM network_lldp_runs newer
            WHERE newer.tenant_id=r.tenant_id AND newer.device_id=r.device_id
              AND (newer.scheduled_at>r.scheduled_at
                OR (newer.scheduled_at=r.scheduled_at AND newer.id>r.id)))
        ORDER BY r.finished_at,r.id LIMIT " . $limit, $tenantId);
    $ids->execute([$tenantId, $cutoff]);
    $expired = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
    if ($expired === []) return 0;
    $marks = implode(',', array_fill(0, count($expired), '?'));
    $delete = tenant_prepare($pdo, "DELETE FROM network_lldp_runs
        WHERE tenant_id=? AND id IN ($marks)", $tenantId);
    $delete->execute(array_merge([$tenantId], $expired));
    return $delete->rowCount();
}

function snmp_lldp_retention_backlog(PDO $pdo, int $tenantId, string $cutoff): bool
{
    if ($tenantId <= 0
        || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $cutoff) !== 1) {
        throw new InvalidArgumentException('invalid LLDP retention request');
    }
    if (!snmp_lldp_schema_available($pdo)) return false;
    $st = tenant_prepare($pdo, "SELECT EXISTS(SELECT 1 FROM network_lldp_runs r
        WHERE r.tenant_id=? AND r.run_status IN ('completed','failed','cancelled') AND r.finished_at<?
          AND NOT EXISTS(SELECT 1 FROM network_lldp_neighbors n
            WHERE n.tenant_id=r.tenant_id AND n.last_lldp_run_id=r.id)
          AND EXISTS(SELECT 1 FROM network_lldp_runs newer
            WHERE newer.tenant_id=r.tenant_id AND newer.device_id=r.device_id
              AND (newer.scheduled_at>r.scheduled_at
                OR (newer.scheduled_at=r.scheduled_at AND newer.id>r.id))) LIMIT 1)", $tenantId);
    $st->execute([$tenantId, $cutoff]);
    return (int)$st->fetchColumn() === 1;
}

/** Decode a subtype-scoped textual LLDP identifier without accepting control bytes. */
function snmp_lldp_identifier_text(string $hex): ?string
{
    $clean = snmp_lldp_hex($hex);
    if ($clean === null) return null;
    $bytes = hex2bin($clean);
    if (!is_string($bytes) || $bytes === '' || !mb_check_encoding($bytes, 'UTF-8')
        || preg_match('/[\x00-\x1f\x7f]/', $bytes) === 1) return null;
    return $bytes;
}

/** @return list<int> exact runtime-ready saved device IDs for one client. */
function snmp_lldp_client_runtime_device_ids(
    PDO $pdo,
    int $tenantId,
    int $clientId,
    ?array $rawSettings = null,
    ?array $pilotState = null,
    ?DateTimeImmutable $now = null
): array {
    if ($tenantId <= 0 || $clientId <= 0) throw new InvalidArgumentException('invalid LLDP runtime scope');
    if (!snmp_lldp_enabled($rawSettings) || snmp_polling_master_secret($rawSettings) === null
        || !snmp_lldp_schema_available($pdo)) return [];
    $clock = snmp_collector_now($now);
    $window = $pilotState ?? snmp_health_pilot_window_load($clock, false);
    $clean = $window === null ? null : snmp_health_pilot_window_sanitize($window, $clock, false);
    if ($clean === null || (int)$clean['tenant_id'] !== $tenantId || (int)$clean['client_id'] !== $clientId) {
        return [];
    }
    $tenant = $pdo->prepare("SELECT status FROM tenants WHERE id=?");
    $tenant->execute([$tenantId]);
    if ((string)$tenant->fetchColumn() !== 'active') return [];
    $freshAfter = $clock->modify('-' . snmp_foundation_settings($rawSettings)['collector_stale_after_sec'] . ' seconds');
    $agentId = (int)$clean['agent_id'];
    $agentSt = $pdo->prepare('SELECT id AS agent_id,id,tenant_id,client_id,site_id,is_archived,
            os_name,agent_version,last_seen_at,capabilities_json
        FROM agents WHERE tenant_id=? AND client_id=? AND id=?');
    $agentSt->execute([$tenantId, $clientId, $agentId]);
    $agent = $agentSt->fetch();
    if (!is_array($agent) || snmp_lldp_eligible_candidates([$agent], $freshAfter) === []) return [];
    $agentSite = ($agent['site_id'] ?? null) === null ? null : (int)$agent['site_id'];
    $ids = [];
    foreach ($clean['targets'] as $contract) {
        $row = snmp_health_pilot_runtime_contract_row($pdo, $tenantId, $clientId, $agentId, $contract);
        if ($row !== null && snmp_health_pilot_runtime_contract_matches($contract, $row, $agentId, $agentSite)
            && snmp_lldp_window_admits($clean, (int)$contract['device_id'], $clock)) {
            $ids[] = (int)$contract['device_id'];
        }
    }
    sort($ids, SORT_NUMERIC);
    return array_values(array_unique($ids, SORT_NUMERIC));
}

/**
 * Tenant/client-scoped latest snapshot with conservative derived links. A remote device resolves
 * only through one exact latest local-chassis identity. A local interface resolves only through
 * one exact subtype-aware ifAlias, MAC, or ifName match; local_port_num is never consulted.
 *
 * @return array{schema_available:bool,devices:array<int,array<string,mixed>>}
 */
function snmp_lldp_client_snapshot(PDO $pdo, int $tenantId, int $clientId): array
{
    if ($tenantId <= 0 || $clientId <= 0) throw new InvalidArgumentException('invalid LLDP snapshot scope');
    if (!snmp_lldp_schema_available($pdo)) return ['schema_available' => false, 'devices' => []];
    $runs = tenant_prepare($pdo, "SELECT r.id AS run_id,r.device_id,r.run_status,r.failure_code,
            r.neighbor_count,r.sys_uptime_ticks,r.remote_table_change_ticks,r.local_chassis_subtype,
            r.local_chassis_id_hex,r.observed_at,r.finished_at
        FROM network_lldp_runs r JOIN network_devices d ON d.tenant_id=r.tenant_id AND d.id=r.device_id
        WHERE r.tenant_id=? AND d.tenant_id=? AND d.client_id=?
          AND r.id=(SELECT r2.id FROM network_lldp_runs r2
            WHERE r2.tenant_id=r.tenant_id AND r2.device_id=r.device_id
            ORDER BY r2.scheduled_at DESC,r2.id DESC LIMIT 1)
        ORDER BY r.device_id", $tenantId);
    $runs->execute([$tenantId, $tenantId, $clientId]);
    $devices = [];
    foreach ($runs->fetchAll() ?: [] as $row) {
        $deviceId = (int)$row['device_id'];
        foreach (['run_id','device_id','neighbor_count'] as $key) $row[$key] = (int)$row[$key];
        foreach (['sys_uptime_ticks','remote_table_change_ticks','local_chassis_subtype'] as $key) {
            $row[$key] = $row[$key] === null ? null : (int)$row[$key];
        }
        $row['neighbors'] = [];
        $devices[$deviceId] = $row;
    }

    $chassis = [];
    $identity = tenant_prepare($pdo, "SELECT r.device_id,r.local_chassis_subtype,r.local_chassis_id_hex
        FROM network_lldp_runs r JOIN network_devices d ON d.tenant_id=r.tenant_id AND d.id=r.device_id
        WHERE r.tenant_id=? AND d.tenant_id=? AND d.client_id=? AND r.run_status='completed'
          AND r.id=(SELECT r2.id FROM network_lldp_runs r2
            WHERE r2.tenant_id=r.tenant_id AND r2.device_id=r.device_id AND r2.run_status='completed'
            ORDER BY r2.observed_at DESC,r2.id DESC LIMIT 1)", $tenantId);
    $identity->execute([$tenantId, $tenantId, $clientId]);
    foreach ($identity->fetchAll() ?: [] as $row) {
        $key = (int)$row['local_chassis_subtype'] . ':' . (string)$row['local_chassis_id_hex'];
        $chassis[$key][] = (int)$row['device_id'];
    }

    $interfaceMatches = [];
    if (function_exists('snmp_interface_schema_available') && snmp_interface_schema_available($pdo)) {
        $interfaceSt = tenant_prepare($pdo, "SELECT i.device_id,i.if_index,i.if_name,i.if_alias,i.mac_address
            FROM network_interfaces i JOIN network_devices d ON d.tenant_id=i.tenant_id AND d.id=i.device_id
            WHERE i.tenant_id=? AND d.tenant_id=? AND d.client_id=? AND i.is_present=1
            ORDER BY i.device_id,i.if_index", $tenantId);
        $interfaceSt->execute([$tenantId, $tenantId, $clientId]);
        foreach ($interfaceSt->fetchAll() ?: [] as $row) {
            $deviceId = (int)$row['device_id'];
            foreach ([[1, (string)$row['if_alias']], [5, (string)$row['if_name']]] as [$subtype, $value]) {
                if ($value !== '') $interfaceMatches[$deviceId][$subtype . ':text:' . $value][] = (int)$row['if_index'];
            }
            $mac = strtolower((string)$row['mac_address']);
            if ($mac !== '') $interfaceMatches[$deviceId]['3:hex:' . $mac][] = (int)$row['if_index'];
        }
    }

    $neighbors = tenant_prepare($pdo, "SELECT n.* FROM network_lldp_neighbors n
        JOIN network_devices d ON d.tenant_id=n.tenant_id AND d.id=n.device_id
        WHERE n.tenant_id=? AND d.tenant_id=? AND d.client_id=?
        ORDER BY n.device_id,n.is_present DESC,n.local_port_num,n.neighbor_key", $tenantId);
    $neighbors->execute([$tenantId, $tenantId, $clientId]);
    foreach ($neighbors->fetchAll() ?: [] as $row) {
        $deviceId = (int)$row['device_id'];
        if (!isset($devices[$deviceId])) continue;
        foreach (['device_id','last_lldp_run_id','local_port_num','local_port_id_subtype',
                  'remote_chassis_id_subtype','remote_port_id_subtype','is_present'] as $key) {
            $row[$key] = (int)$row[$key];
        }
        $remoteKey = $row['remote_chassis_id_subtype'] . ':' . (string)$row['remote_chassis_id_hex'];
        $remoteIds = array_values(array_filter(
            $chassis[$remoteKey] ?? [],
            static fn(int $id): bool => $id !== $deviceId
        ));
        $row['resolved_device_id'] = count($remoteIds) === 1 ? $remoteIds[0] : null;
        $subtype = (int)$row['local_port_id_subtype'];
        $matchKey = null;
        if ($subtype === 3) {
            $matchKey = '3:hex:' . strtolower((string)$row['local_port_id_hex']);
        } elseif ($subtype === 1 || $subtype === 5) {
            $text = snmp_lldp_identifier_text((string)$row['local_port_id_hex']);
            if ($text !== null) $matchKey = $subtype . ':text:' . $text;
        }
        $matches = $matchKey === null ? [] : ($interfaceMatches[$deviceId][$matchKey] ?? []);
        $row['resolved_if_index'] = count($matches) === 1 ? $matches[0] : null;
        $devices[$deviceId]['neighbors'][] = $row;
    }
    return ['schema_available' => true, 'devices' => $devices];
}
