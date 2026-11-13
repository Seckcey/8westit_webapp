<?php
/**
 * Read-only network diagram model for one client.
 *
 * Nodes are the client's saved SNMP devices, plus "unmanaged" neighbours: things a saved device
 * reports over LLDP that resolve to no saved device. Edges are resolved links only. Both ends are
 * saved devices of this client, matched by snmp_lldp_client_snapshot() through one exact chassis
 * identity. Nothing here guesses a link from a name, an address or a port number.
 *
 * The model is built only from snmp_lldp_client_snapshot(), snmp_interface_client_snapshot() and
 * snmp_client_saved_devices(), so it inherits their tenant and client scoping and reads no table
 * itself. Every string a network device supplied (sysName, sysDescr, port descriptions and textual
 * identifiers) passes through snmp_topology_text(), which removes control and invisible formatting
 * characters and caps the length. Those strings stay untrusted wherever they are shown or handed to
 * Westy.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_lldp_topology.php';
require_once __DIR__ . '/snmp_client_secrets.php';

const MP_SNMP_TOPOLOGY_VERSION = 1;
const MP_SNMP_TOPOLOGY_MAX_DEVICES = 64;
const MP_SNMP_TOPOLOGY_MAX_UNMANAGED = 48;
const MP_SNMP_TOPOLOGY_MAX_EDGES = 128;
const MP_SNMP_TOPOLOGY_MAX_SEEN_BY = 8;
/** A link that no check has confirmed within three hourly link-mapping checks is shown as stale. */
const MP_SNMP_TOPOLOGY_STALE_SEC = 3 * MP_SNMP_LLDP_INTERVAL_SEC;
const MP_SNMP_TOPOLOGY_FAILURES = [
    'unsupported','timeout','auth_report_rejected','transport_error','protocol_error',
    'deadline','neighbor_limit','collector_error',
];

/**
 * Clean one device-supplied string for display: valid UTF-8, no control, format (bidi overrides,
 * zero-width), private-use, surrogate or line/paragraph separator characters, whitespace collapsed,
 * at most $max characters. Never returns markup-significant escaping; callers still escape for HTML.
 */
function snmp_topology_text($raw, int $max): string
{
    if (is_int($raw)) $raw = (string)$raw;
    if (!is_string($raw) || $max < 1) return '';
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_scrub($raw, 'UTF-8');
    $clean = preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cs}\p{Zl}\p{Zp}]+/u', ' ', $raw);
    if (!is_string($clean)) return '';
    $clean = trim((string)preg_replace('/\s+/u', ' ', $clean));
    if (mb_strlen($clean) <= $max) return $clean;
    return rtrim(mb_substr($clean, 0, max(1, $max - 1))) . '…';
}

/** UTC DATETIME string to a timestamp; null for anything else. */
function snmp_topology_timestamp($raw): ?int
{
    if (!is_string($raw) || $raw === '') return null;
    $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, new DateTimeZone('UTC'));
    return $at === false ? null : $at->getTimestamp();
}

function snmp_topology_iso(?int $timestamp): ?string
{
    return $timestamp === null ? null : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
}

/** A readable LLDP identifier: a MAC address, decoded text, or bounded hex. */
function snmp_topology_identifier_label(int $subtype, string $hex, bool $chassis): string
{
    $hex = strtolower(trim($hex));
    if ($hex === '' || preg_match('/^(?:[0-9a-f]{2})+$/D', $hex) !== 1) return '';
    if ($subtype === ($chassis ? 4 : 3) && strlen($hex) === 12) return strtoupper(implode(':', str_split($hex, 2)));
    $text = strlen($hex) <= 510 ? snmp_lldp_identifier_text($hex) : null;
    if ($text !== null) return snmp_topology_text($text, 48);
    return strtoupper(substr($hex, 0, 32)) . (strlen($hex) > 32 ? '…' : '');
}

/** @return array{label:string,description:string,if_index:?int,oper_status:?string,speed_mbps:?int,in_bps:?string,out_bps:?string} */
function snmp_topology_local_port(array $neighbor, ?array $interface, bool $interfaceCurrent): array
{
    $port = ['label' => '', 'description' => '', 'if_index' => null, 'oper_status' => null,
        'speed_mbps' => null, 'in_bps' => null, 'out_bps' => null];
    if ($interface !== null) {
        $port['if_index'] = (int)$interface['if_index'];
        foreach (['if_name', 'if_descr'] as $key) {
            $value = snmp_topology_text($interface[$key] ?? '', 48);
            if ($value !== '') { $port['label'] = $value; break; }
        }
        $alias = snmp_topology_text($interface['if_alias'] ?? '', 64);
        if ($alias !== '' && $alias !== $port['label']) $port['description'] = $alias;
        if ($interfaceCurrent && (int)($interface['is_present'] ?? 0) === 1) {
            $oper = (string)($interface['oper_status'] ?? '');
            $port['oper_status'] = in_array($oper, ['up','down','testing','unknown','dormant','not_present','lower_layer_down'], true)
                ? $oper : null;
            $speed = $interface['high_speed_mbps'] ?? null;
            $port['speed_mbps'] = is_int($speed) && $speed > 0 ? $speed : null;
            if (($interface['rate_state'] ?? '') === 'current') {
                foreach (['in_bps', 'out_bps'] as $key) {
                    $rate = $interface[$key] ?? null;
                    if (is_int($rate)) $rate = (string)$rate;
                    $port[$key] = is_string($rate) && preg_match('/^[0-9]{1,24}(?:\.[0-9]{1,6})?$/D', $rate) === 1 ? $rate : null;
                }
            }
        }
    }
    if ($port['label'] === '') $port['label'] = snmp_topology_text($neighbor['local_port_desc'] ?? '', 48);
    if ($port['label'] === '') $port['label'] = snmp_topology_identifier_label(
        (int)($neighbor['local_port_id_subtype'] ?? 0), (string)($neighbor['local_port_id_hex'] ?? ''), false
    );
    if ($port['label'] === '') $port['label'] = 'LLDP port ' . max(0, (int)($neighbor['local_port_num'] ?? 0));
    return $port;
}

/** The far-end port as the observing device reported it; no interface detail is known for it. */
function snmp_topology_remote_port(array $neighbor): array
{
    $label = snmp_topology_text($neighbor['remote_port_desc'] ?? '', 48);
    if ($label === '') $label = snmp_topology_identifier_label(
        (int)($neighbor['remote_port_id_subtype'] ?? 0), (string)($neighbor['remote_port_id_hex'] ?? ''), false
    );
    return ['label' => $label !== '' ? $label : 'Unknown port', 'description' => '', 'if_index' => null,
        'oper_status' => null, 'speed_mbps' => null, 'in_bps' => null, 'out_bps' => null];
}

/**
 * Pure model builder.
 *
 * @param list<array<string,mixed>> $devices rows from snmp_client_saved_devices()
 * @param array<string,mixed> $lldp snmp_lldp_client_snapshot()
 * @param array<string,mixed> $interfaces snmp_interface_client_snapshot()
 * @param list<int> $collectionDeviceIds snmp_lldp_client_runtime_device_ids()
 * @return array<string,mixed>
 */
function snmp_topology_build(
    array $devices,
    array $lldp,
    array $interfaces,
    array $collectionDeviceIds = [],
    ?DateTimeImmutable $now = null
): array {
    $nowTs = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp();
    $schema = ($lldp['schema_available'] ?? false) === true;
    $lldpDevices = $schema && is_array($lldp['devices'] ?? null) ? $lldp['devices'] : [];
    $ifDevices = ($interfaces['schema_available'] ?? false) === true && is_array($interfaces['devices'] ?? null)
        ? $interfaces['devices'] : [];
    $collecting = [];
    foreach ($collectionDeviceIds as $id) if (is_int($id) && $id > 0) $collecting[$id] = true;
    $truncated = false;

    $managed = [];
    foreach ($devices as $device) {
        if (!is_array($device)) continue;
        $id = (int)($device['id'] ?? 0);
        if ($id <= 0 || isset($managed[$id])) continue;
        if (count($managed) >= MP_SNMP_TOPOLOGY_MAX_DEVICES) { $truncated = true; continue; }
        $managed[$id] = $device;
    }
    ksort($managed, SORT_NUMERIC);

    $interfaceRows = [];
    $interfaceCurrent = [];
    foreach (array_keys($managed) as $id) {
        $snapshot = $ifDevices[$id] ?? null;
        if (!is_array($snapshot)) continue;
        $interfaceCurrent[$id] = ($snapshot['run_status'] ?? '') === 'completed';
        foreach (is_array($snapshot['interfaces'] ?? null) ? $snapshot['interfaces'] : [] as $row) {
            if (!is_array($row) || (int)($row['if_index'] ?? 0) <= 0) continue;
            $interfaceRows[$id][(int)$row['if_index']] = $row;
        }
    }

    $nodes = [];
    $statuses = [];
    foreach ($managed as $id => $device) {
        $run = is_array($lldpDevices[$id] ?? null) ? $lldpDevices[$id] : null;
        $status = $run === null ? 'not_run' : (string)($run['run_status'] ?? '');
        if (!in_array($status, ['running', 'completed', 'failed', 'cancelled', 'not_run'], true)) $status = 'not_run';
        if ($status !== 'not_run') $statuses[] = $status;
        $failure = $status === 'failed' && in_array((string)($run['failure_code'] ?? ''), MP_SNMP_TOPOLOGY_FAILURES, true)
            ? (string)$run['failure_code'] : '';
        $observedTs = $status === 'completed' ? snmp_topology_timestamp($run['observed_at'] ?? null) : null;
        $present = 0;
        foreach (is_array($run['neighbors'] ?? null) ? $run['neighbors'] : [] as $neighbor) {
            if (is_array($neighbor) && (int)($neighbor['is_present'] ?? 0) === 1) $present++;
        }
        $ports = null;
        if (isset($interfaceRows[$id]) && ($interfaceCurrent[$id] ?? false)) {
            $ports = ['present' => 0, 'up' => 0, 'down' => 0];
            foreach ($interfaceRows[$id] as $row) {
                if ((int)($row['is_present'] ?? 0) !== 1) continue;
                $ports['present']++;
                $oper = (string)($row['oper_status'] ?? '');
                if ($oper === 'up') $ports['up']++;
                elseif (in_array($oper, ['down', 'lower_layer_down'], true) && ($row['admin_status'] ?? '') !== 'down') $ports['down']++;
            }
        }
        $name = snmp_topology_text(snmp_client_device_name($device), 64);
        $ip = (string)($device['ip_address'] ?? '');
        $nodes[] = [
            'id' => 'd' . $id,
            'kind' => 'managed',
            'device_id' => $id,
            'name' => $name !== '' ? $name : 'Network device ' . $id,
            'description' => snmp_topology_text(snmp_client_device_description($device), 96),
            'ip' => filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '',
            'site' => snmp_topology_text($device['site_name'] ?? '', 64),
            'retired' => ($device['device_status'] ?? '') === 'retired',
            'lldp' => [
                'status' => $status,
                'failure_code' => $failure,
                'observed_at' => snmp_topology_iso($observedTs),
                'checked_at' => snmp_topology_iso($run === null ? null : snmp_topology_timestamp($run['finished_at'] ?? null)),
                'stale' => $observedTs !== null && $nowTs - $observedTs > MP_SNMP_TOPOLOGY_STALE_SEC,
                'collection_on' => isset($collecting[$id]),
                'neighbors_present' => $present,
            ],
            'ports' => $ports,
        ];
    }

    $edges = [];
    $unmanaged = [];
    foreach (array_keys($managed) as $id) {
        $run = is_array($lldpDevices[$id] ?? null) ? $lldpDevices[$id] : null;
        foreach (is_array($run['neighbors'] ?? null) ? $run['neighbors'] : [] as $neighbor) {
            if (!is_array($neighbor)) continue;
            $present = (int)($neighbor['is_present'] ?? 0) === 1;
            $seenTs = snmp_topology_timestamp($neighbor['last_seen_at'] ?? null);
            $fresh = $present && $seenTs !== null && $nowTs - $seenTs <= MP_SNMP_TOPOLOGY_STALE_SEC;
            $resolvedIndex = $neighbor['resolved_if_index'] ?? null;
            $interface = is_int($resolvedIndex) ? ($interfaceRows[$id][$resolvedIndex] ?? null) : null;
            $localPort = snmp_topology_local_port($neighbor, $interface, $interfaceCurrent[$id] ?? false);
            $remotePort = snmp_topology_remote_port($neighbor);
            $remoteId = $neighbor['resolved_device_id'] ?? null;

            if (is_int($remoteId)) {
                // A resolution to this device itself or to anything outside the saved set is never drawn.
                if ($remoteId === $id || !isset($managed[$remoteId])) continue;
                $low = min($id, $remoteId);
                $high = max($id, $remoteId);
                $localKey = (int)($neighbor['local_port_id_subtype'] ?? 0) . ':' . strtolower((string)($neighbor['local_port_id_hex'] ?? ''));
                $remoteKey = (int)($neighbor['remote_port_id_subtype'] ?? 0) . ':' . strtolower((string)($neighbor['remote_port_id_hex'] ?? ''));
                $key = $low . '|' . $high . '|' . ($id === $low ? $localKey . '|' . $remoteKey : $remoteKey . '|' . $localKey);
                if (!isset($edges[$key])) {
                    if (count($edges) >= MP_SNMP_TOPOLOGY_MAX_EDGES) { $truncated = true; continue; }
                    $edges[$key] = ['low' => $low, 'high' => $high, 'from_port' => null, 'to_port' => null,
                        'from_local' => false, 'to_local' => false, 'reported_by' => [], 'present' => false,
                        'fresh' => false, 'seen' => null];
                }
                $side = $id === $low ? 'from' : 'to';
                $other = $side === 'from' ? 'to' : 'from';
                if (!$edges[$key][$side . '_local']) {
                    $edges[$key][$side . '_port'] = $localPort;
                    $edges[$key][$side . '_local'] = true;
                }
                if (!$edges[$key][$other . '_local'] && $edges[$key][$other . '_port'] === null) {
                    $edges[$key][$other . '_port'] = $remotePort;
                }
                $edges[$key]['reported_by'][$id] = true;
                $edges[$key]['present'] = $edges[$key]['present'] || $present;
                $edges[$key]['fresh'] = $edges[$key]['fresh'] || $fresh;
                if ($seenTs !== null && ($edges[$key]['seen'] === null || $seenTs > $edges[$key]['seen'])) $edges[$key]['seen'] = $seenTs;
                continue;
            }

            $chassisSubtype = (int)($neighbor['remote_chassis_id_subtype'] ?? 0);
            $chassisHex = strtolower((string)($neighbor['remote_chassis_id_hex'] ?? ''));
            $uKey = $chassisSubtype . ':' . $chassisHex;
            if (!isset($unmanaged[$uKey])) {
                if (count($unmanaged) >= MP_SNMP_TOPOLOGY_MAX_UNMANAGED) { $truncated = true; continue; }
                $unmanaged[$uKey] = ['id' => 'u' . substr(hash('sha256', $uKey), 0, 12), 'kind' => 'unmanaged',
                    'device_id' => null, 'name' => '', 'description' => '',
                    'chassis' => snmp_topology_identifier_label($chassisSubtype, $chassisHex, true),
                    // Only a MAC-address chassis ID (subtype 4) is an exact identity another source can share.
                    'chassis_mac' => $chassisSubtype === 4 && preg_match('/^[0-9a-f]{12}$/D', $chassisHex) === 1
                        ? implode(':', str_split($chassisHex, 2)) : '',
                    'present' => false, 'stale' => false, 'fresh' => false, 'seen_by' => []];
            }
            $name = snmp_topology_text($neighbor['remote_system_name'] ?? '', 64);
            $description = snmp_topology_text($neighbor['remote_system_desc'] ?? '', 120);
            if ($name !== '' && ($unmanaged[$uKey]['name'] === '' || $present)) $unmanaged[$uKey]['name'] = $name;
            if ($description !== '' && ($unmanaged[$uKey]['description'] === '' || $present)) $unmanaged[$uKey]['description'] = $description;
            $unmanaged[$uKey]['present'] = $unmanaged[$uKey]['present'] || $present;
            $unmanaged[$uKey]['fresh'] = $unmanaged[$uKey]['fresh'] || $fresh;
            $seenKey = 'd' . $id . '|' . $localPort['label'];
            if (!isset($unmanaged[$uKey]['seen_by'][$seenKey])) {
                if (count($unmanaged[$uKey]['seen_by']) >= MP_SNMP_TOPOLOGY_MAX_SEEN_BY) { $truncated = true; continue; }
                $unmanaged[$uKey]['seen_by'][$seenKey] = ['node' => 'd' . $id, 'port' => $localPort['label'],
                    'remote_port' => $remotePort['label'], 'state' => $present ? 'present' : 'missing',
                    'stale' => $present && !$fresh];
            }
        }
    }

    foreach ($unmanaged as $uKey => $node) {
        if ($node['name'] === '') $node['name'] = $node['chassis'] !== '' ? $node['chassis'] : 'Unmanaged device';
        $node['state'] = $node['present'] ? 'present' : 'missing';
        $node['stale'] = $node['present'] && !$node['fresh'];
        $node['seen_by'] = array_values($node['seen_by']);
        unset($node['present'], $node['fresh']);
        $unmanaged[$uKey] = $node;
    }
    $unmanagedNodes = array_values($unmanaged);
    usort($unmanagedNodes, static fn(array $a, array $b): int => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);

    $edgeList = [];
    $missing = 0;
    $stale = 0;
    foreach ($edges as $key => $edge) {
        $state = $edge['present'] ? 'present' : 'missing';
        $isStale = $state === 'present' && !$edge['fresh'];
        if ($state === 'missing') $missing++;
        if ($isStale) $stale++;
        $reporters = array_keys($edge['reported_by']);
        sort($reporters, SORT_NUMERIC);
        $edgeList[] = [
            'id' => 'e' . substr(hash('sha256', $key), 0, 12),
            'from' => 'd' . $edge['low'],
            'to' => 'd' . $edge['high'],
            'from_port' => $edge['from_port'],
            'to_port' => $edge['to_port'],
            'state' => $state,
            'stale' => $isStale,
            'confirmed_both_ends' => count($reporters) === 2,
            'reported_by' => array_map(static fn(int $device): string => 'd' . $device, $reporters),
            'last_seen_at' => snmp_topology_iso($edge['seen']),
        ];
    }
    usort($edgeList, static fn(array $a, array $b): int =>
        [(int)substr($a['from'], 1), (int)substr($a['to'], 1), $a['from_port']['label'], $a['id']]
        <=> [(int)substr($b['from'], 1), (int)substr($b['to'], 1), $b['from_port']['label'], $b['id']]);

    if (!$schema) $state = 'unavailable';
    elseif ($managed === []) $state = 'no_devices';
    elseif ($statuses === []) $state = 'not_collected';
    elseif ($edgeList !== []) $state = 'links';
    elseif (in_array('completed', $statuses, true) || $unmanagedNodes !== []) $state = 'no_links';
    elseif (array_diff($statuses, ['failed']) === []) {
        $codes = [];
        foreach ($nodes as $node) if ($node['lldp']['status'] === 'failed') $codes[] = $node['lldp']['failure_code'];
        $state = array_diff($codes, ['unsupported']) === [] ? 'unsupported' : 'check_failed';
    } else $state = 'not_collected';

    return [
        'version' => MP_SNMP_TOPOLOGY_VERSION,
        'state' => $state,
        'link_mapping_on' => $collecting !== [] && array_intersect_key($collecting, $managed) !== [],
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z', $nowTs),
        'stale_after_sec' => MP_SNMP_TOPOLOGY_STALE_SEC,
        'nodes' => array_merge($nodes, $unmanagedNodes),
        'edges' => $edgeList,
        'counts' => [
            'devices' => count($nodes),
            'unmanaged' => count($unmanagedNodes),
            'links' => count($edgeList),
            'missing_links' => $missing,
            'stale_links' => $stale,
        ],
        'truncated' => $truncated,
    ];
}

/** Plain words for each diagram state, shared by the page and Westy. @return array{title:string,body:string} */
function snmp_topology_state_message(string $state, bool $linkMappingOn = true): array
{
    // While link mapping is off no check runs, so nothing may promise a next check or ask for a switch
    // change that would only matter to a check that is not coming.
    $off = 'Link mapping is off right now, so no new check runs until it is turned back on.';
    if (!$linkMappingOn) return match ($state) {
        'links' => ['title' => 'Network diagram',
            'body' => 'These are the latest saved links. ' . $off],
        'no_links' => ['title' => 'No shared links in the latest check',
            'body' => 'The latest saved check found no links shared between these devices. ' . $off],
        'unsupported' => ['title' => 'These devices don’t report LLDP links',
            'body' => 'The latest saved check found that these devices don’t report their LLDP neighbours over SNMP, so they can’t map links themselves. '
                . 'The map can come from UniFi, or from a switch that reports its LLDP neighbours over SNMP. ' . $off],
        'check_failed' => ['title' => 'Link mapping could not finish',
            'body' => 'The latest link-mapping check did not complete on any device. ' . $off],
        'not_collected' => ['title' => 'Link mapping is off',
            'body' => 'Link mapping is off for these devices, so no link check has run. None will run until it is turned on.'],
        'no_devices' => ['title' => 'No saved network devices',
            'body' => 'Save a network device first. The diagram draws saved devices and the links between them.'],
        default => ['title' => 'Network diagram unavailable',
            'body' => 'The protected link-mapping database update is not installed.'],
    };
    return match ($state) {
        'links' => ['title' => 'Network diagram',
            'body' => 'Each switch reports its own links over LLDP. Only exact matches between saved devices are drawn as links.'],
        'no_links' => ['title' => 'No shared links yet',
            'body' => 'Link mapping is on but these devices don’t share links yet — turn on LLDP on the switch.'],
        // "unsupported" means the device answered but does not publish LLDP-MIB over SNMP. Many devices
        // (UniFi access points among them) run LLDP without it, so this must never say LLDP is off.
        'unsupported' => ['title' => 'These devices don’t report LLDP links',
            'body' => 'Link mapping is on, but these devices don’t report their LLDP neighbours over SNMP, so they can’t map links themselves. '
                . 'The map can come from UniFi, or from a switch that reports its LLDP neighbours over SNMP.'],
        'check_failed' => ['title' => 'Link mapping could not finish',
            'body' => 'The latest link-mapping check did not complete on any device. Links appear after a check completes.'],
        'not_collected' => ['title' => 'Link mapping has not run yet',
            'body' => 'No link-mapping check has been saved for these devices yet. Links appear after the first hourly check completes.'],
        'no_devices' => ['title' => 'No saved network devices',
            'body' => 'Save a network device first. The diagram draws saved devices and the links between them.'],
        default => ['title' => 'Network diagram unavailable',
            'body' => 'The protected link-mapping database update is not installed.'],
    };
}

/**
 * The model for one tenant-scoped client. The caller resolves the client through a tenant-scoped
 * lookup first; this re-checks that the requested tenant is the bound one.
 */
function snmp_topology_client_model(PDO $pdo, int $tenantId, int $clientId, ?DateTimeImmutable $now = null): array
{
    if ($tenantId <= 0 || $clientId <= 0) throw new InvalidArgumentException('invalid topology scope');
    if (tenant_require() !== $tenantId) throw new RuntimeException('topology tenant is not the bound tenant');
    $lldp = snmp_lldp_client_snapshot($pdo, $tenantId, $clientId);
    $interfaces = snmp_interface_client_snapshot($pdo, $tenantId, $clientId);
    try {
        $devices = snmp_client_saved_devices($pdo, $tenantId, $clientId);
    } catch (PDOException $e) {
        if (!snmp_client_secret_schema_missing($e)) throw $e;
        $devices = [];
        $lldp = ['schema_available' => false, 'devices' => []];
    }
    $collecting = $lldp['schema_available'] === true
        ? snmp_lldp_client_runtime_device_ids($pdo, $tenantId, $clientId, null, null, $now)
        : [];
    return snmp_topology_build($devices, $lldp, $interfaces, $collecting, $now);
}
