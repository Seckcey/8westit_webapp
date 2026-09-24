<?php
/** Bounded native observations and server-receipt-time trends. Missing is never healthy. */
declare(strict_types=1);
require_once __DIR__ . '/native_contract.php';

function mp_native_observation_number(mixed $v, float $max = 1.152921504606847e18, bool $integer = false): int|float|null
{
    if ($v === null) return null;
    if ((!is_int($v) && !is_float($v)) || !is_finite((float)$v) || $v < 0 || $v > $max || ($integer && !is_int($v))) {
        throw new InvalidArgumentException('Invalid native observation.');
    }
    return $v;
}

function mp_native_observation_map(mixed $v, array $numbers, array $texts = [], array $booleans = []): array
{
    if (!is_array($v) || ($v !== [] && array_is_list($v))) throw new InvalidArgumentException('Invalid native observation object.');
    $out = [];
    foreach ($numbers as $key => $max) if (array_key_exists($key, $v)) $out[$key] = mp_native_observation_number($v[$key], $max, !in_array($key, ['utilization_pct','load_1m','load_5m','load_15m'], true));
    foreach ($texts as $key => $max) if (array_key_exists($key, $v)) {
        $out[$key] = $v[$key] === null ? null : mp_native_text($v[$key], $max, '/^[^\x00-\x1f\x7f]+$/uD');
    }
    foreach ($booleans as $key) if (array_key_exists($key, $v)) {
        if ($v[$key] !== null && !is_bool($v[$key])) throw new InvalidArgumentException('Invalid native boolean.');
        $out[$key] = $v[$key];
    }
    return $out;
}

function mp_native_telemetry_normalize(mixed $v): array
{
    if (!is_array($v) || ($v['schema'] ?? null) !== 'milepost.native_telemetry.v1') throw new InvalidArgumentException('Invalid native telemetry schema.');
    $out = ['schema' => 'milepost.native_telemetry.v1'];
    $bytes = 1.152921504606847e18;
    if (array_key_exists('uptime_seconds', $v)) $out['uptime_seconds'] = mp_native_observation_number($v['uptime_seconds'], 3155760000, true);
    $maps = [
        'cpu' => [['logical_count' => 65536, 'utilization_pct' => 100, 'load_1m' => 1000000, 'load_5m' => 1000000, 'load_15m' => 1000000], [], []],
        'memory' => [['total_bytes' => $bytes, 'available_bytes' => $bytes, 'swap_total_bytes' => $bytes, 'swap_free_bytes' => $bytes], [], []],
        'io' => [['read_bytes' => $bytes, 'write_bytes' => $bytes, 'read_ops' => $bytes, 'write_ops' => $bytes], [], []],
        'processes' => [['total' => 10000000, 'running' => 10000000, 'blocked' => 10000000], [], []],
        'services' => [['failed_count' => 1000000], ['system_state' => 32], []],
        'updates' => [['available' => 1000000], ['backend' => 32, 'scan_status' => 32], ['reboot_required']],
        'hardware' => [[], ['architecture' => 32, 'kernel_release' => 128, 'hostname' => 128, 'virtualization' => 64], []],
        'security' => [[], ['selinux' => 32, 'apparmor' => 32], ['secure_boot', 'filevault_enabled', 'sip_enabled', 'application_firewall_enabled']],
        'containers' => [['total' => 100000, 'running' => 100000, 'unhealthy' => 100000, 'paused' => 100000], ['source' => 32], ['available']],
    ];
    foreach ($maps as $key => [$numbers, $texts, $booleans]) if (array_key_exists($key, $v)) $out[$key] = mp_native_observation_map($v[$key], $numbers, $texts, $booleans);
    foreach ([['total_bytes', 'available_bytes'], ['swap_total_bytes', 'swap_free_bytes']] as [$total, $free]) {
        if (isset($out['memory'][$total], $out['memory'][$free]) && $out['memory'][$free] > $out['memory'][$total]) throw new InvalidArgumentException('Invalid memory observation.');
    }
    if (isset($v['services']['failed_units'])) $out['services']['failed_units'] = mp_native_list($v['services']['failed_units'], 50, '/^[A-Za-z0-9][A-Za-z0-9_.@\\:-]{0,255}$/D', 256);
    if (array_key_exists('disks', $v)) {
        if (!is_array($v['disks']) || !array_is_list($v['disks']) || count($v['disks']) > 64) throw new InvalidArgumentException('Invalid native mount list.');
        $out['disks'] = [];
        foreach ($v['disks'] as $disk) {
            $d = mp_native_observation_map($disk, ['total_bytes' => $bytes, 'free_bytes' => $bytes, 'available_bytes' => $bytes, 'inodes_total' => $bytes, 'inodes_free' => $bytes], ['mountpoint' => 256, 'fs_type' => 64], ['read_only']);
            if (!isset($d['mountpoint'])) throw new InvalidArgumentException('Missing mount name.');
            foreach (['free_bytes', 'available_bytes'] as $key) if (isset($d['total_bytes'], $d[$key]) && $d[$key] > $d['total_bytes']) throw new InvalidArgumentException('Invalid mount capacity.');
            $out['disks'][] = $d;
        }
    }
    if (array_key_exists('network', $v)) {
        $interfaces = $v['network']['interfaces'] ?? null;
        if (!is_array($interfaces) || !array_is_list($interfaces) || count($interfaces) > 64) throw new InvalidArgumentException('Invalid native interface list.');
        $out['network'] = ['interfaces' => []];
        $counters = array_fill_keys(['mtu', 'rx_bytes', 'tx_bytes', 'rx_packets', 'tx_packets', 'rx_errors', 'tx_errors', 'rx_dropped', 'tx_dropped'], $bytes);
        foreach ($interfaces as $row) {
            $n = mp_native_observation_map($row, $counters, ['name' => 64], ['up']);
            if (!isset($n['name'])) throw new InvalidArgumentException('Missing interface name.');
            $out['network']['interfaces'][] = $n;
        }
    }
    $out['collection_status'] = mp_native_list($v['collection_status'] ?? [], 48, '/^[a-z][a-z0-9_]{0,63}$/D', 64);
    if (strlen(json_encode($out, JSON_THROW_ON_ERROR)) > 65536) throw new LengthException('Native telemetry is too large.');
    return $out;
}

/** Only persistent, positive-capacity filesystems represent usable storage. */
function mp_native_capacity_disk(array $disk): bool
{
    return ($disk['total_bytes'] ?? 0) > 0
        && !in_array($disk['fs_type'] ?? '', ['tmpfs','devtmpfs','proc','sysfs','squashfs','overlay','cgroup','cgroup2',
            'securityfs','pstore','debugfs','tracefs','configfs','fusectl','mqueue','hugetlbfs','rpc_pipefs','autofs',
            'binfmt_misc','efivarfs','bpf','selinuxfs','nsfs','sockfs','pipefs','ramfs','devpts'], true);
}

/** Existing history/retention/threshold engine, with native gauges under explicit native keys. */
function mp_native_telemetry_samples(array $v): array
{
    $out = [];
    $add = static function (string $key, string $instance, mixed $value) use (&$out): void {
        if ($value !== null && (is_int($value) || is_float($value))) $out[] = [$key, $instance, $value];
    };
    $add('cpu', '', $v['cpu']['utilization_pct'] ?? null);
    $mem = $v['memory'] ?? [];
    if (($mem['total_bytes'] ?? 0) > 0 && isset($mem['available_bytes'])) $add('mem', '', 100 * (1 - $mem['available_bytes'] / $mem['total_bytes']));
    if (($mem['swap_total_bytes'] ?? 0) > 0 && isset($mem['swap_free_bytes'])) $add('native_swap', '', 100 * (1 - $mem['swap_free_bytes'] / $mem['swap_total_bytes']));
    if (($v['cpu']['logical_count'] ?? 0) > 0 && isset($v['cpu']['load_1m'])) $add('native_load', '', $v['cpu']['load_1m'] / $v['cpu']['logical_count']);
    foreach ($v['disks'] ?? [] as $disk) {
        // Virtual transient mounts are visible in inventory but do not produce capacity alarms.
        if (!mp_native_capacity_disk($disk)) continue;
        $name = $disk['mountpoint'];
        $instance = strlen($name) <= 64 ? $name : substr($name, 0, 48) . '-' . substr(hash('sha256', $name), 0, 12);
        if (($disk['total_bytes'] ?? 0) > 0 && isset($disk['available_bytes'])) $add('disk_pct', $instance, 100 * (1 - $disk['available_bytes'] / $disk['total_bytes']));
        if (isset($disk['available_bytes'])) $add('disk_free_gb', $instance, $disk['available_bytes'] / 1073741824);
    }
    $add('native_failed_services', '', $v['services']['failed_count'] ?? null);
    $add('native_pending_updates', '', $v['updates']['available'] ?? null);
    if (isset($v['updates']['reboot_required'])) $add('native_reboot_required', '', $v['updates']['reboot_required'] ? 1 : 0);
    $add('native_processes', '', $v['processes']['total'] ?? null);
    $add('native_containers_unhealthy', '', $v['containers']['unhealthy'] ?? null);
    return $out;
}

/** Ownership lock also serializes the one-sample-per-minute admission limit. */
function mp_native_telemetry_store(PDO $pdo, array $agent, array $data): array
{
    require_once __DIR__ . '/native_management.php';
    $tenantId = tenant_require();
    $agentId = (int)$agent['id'];
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) throw new RuntimeException('Telemetry transaction unavailable.');
    try {
        $t = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
        $t->execute([$tenantId]);
        if ($t->fetchColumn() !== 'active') throw new RuntimeException('Telemetry tenant unavailable.');
        $a = $pdo->prepare('SELECT id,tenant_id,client_id,os_name,agent_version,capabilities_json FROM agents WHERE tenant_id=? AND id=? AND is_archived=0 AND auth_token_hash=? FOR UPDATE');
        $a->execute([$tenantId, $agentId, (string)$agent['auth_token_hash']]);
        $current = $a->fetch(PDO::FETCH_ASSOC);
        if (!is_array($current) || (int)$current['client_id'] !== (int)$agent['client_id'] || !mp_native_scope_allowed($current, mp_native_config())
            || !mp_agent_supports_capability($current, 'native_telemetry_' . mp_agent_platform($current))) throw new RuntimeException('Telemetry authorization changed.');
        $prior = tenant_prepare($pdo, 'SELECT client_id,received_at > DATE_SUB(NOW(),INTERVAL 55 SECOND) AS fresh FROM native_telemetry_latest WHERE tenant_id=? AND agent_id=? FOR UPDATE');
        $prior->execute([$tenantId, $agentId]);
        $previous = $prior->fetch(PDO::FETCH_ASSOC);
        if (is_array($previous) && (int)$previous['client_id'] === (int)$current['client_id'] && (int)$previous['fresh'] === 1) { $pdo->commit(); return []; }
        // Start at the next minute on a changed binding so the old customer's minute bucket cannot leak.
        $bindingSince = gmdate('Y-m-d H:i:00', time() + 60);
        $store = tenant_prepare($pdo, 'INSERT INTO native_telemetry_latest (tenant_id,agent_id,client_id,binding_since,data_json,received_at) VALUES (?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE binding_since=IF(client_id=VALUES(client_id),binding_since,VALUES(binding_since)), client_id=VALUES(client_id), data_json=VALUES(data_json), received_at=NOW()');
        $store->execute([$tenantId, $agentId, (int)$current['client_id'], $bindingSince, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        $samples = mp_native_telemetry_samples($data);
        $sampledAt = gmdate('Y-m-d H:i:00');
        $insert = $pdo->prepare('INSERT IGNORE INTO agent_metric_samples (agent_id,metric_key,instance,value,sampled_at) VALUES (?,?,?,?,?)');
        foreach ($samples as [$key, $instance, $value]) $insert->execute([$agentId, $key, $instance, $value, $sampledAt]);
        $pdo->commit();
        return $samples;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Null means no observations are attributable to the device's current customer. */
function mp_native_history_since(PDO $pdo, array $agent): ?string
{
    $q = tenant_prepare($pdo, 'SELECT n.binding_since FROM native_telemetry_latest n JOIN agents a ON a.id=n.agent_id AND a.tenant_id=n.tenant_id AND a.client_id=n.client_id WHERE n.tenant_id=? AND n.agent_id=? AND n.client_id=? AND a.is_archived=0');
    $q->execute([tenant_require(), (int)$agent['id'], (int)$agent['client_id']]);
    $since = $q->fetchColumn();
    return is_string($since) ? $since : null;
}
