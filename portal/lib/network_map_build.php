<?php
/**
 * The automatic network map for one client: a pure, deterministic builder. It needs no AI.
 *
 * Inputs are what Milepost already sees for the client, read by network_map_sources.php:
 *   - the SNMP diagram model (saved devices, LLDP links with ports, unmanaged LLDP neighbours);
 *   - SNMP identities (base MAC, sysObjectID) of the saved devices;
 *   - UniFi snapshots (devices, device uplinks, clients with their uplink device);
 *   - Milepost agents with their reported network adapters;
 *   - LAN scan hosts;
 *   - the node presence rows and the previous saved map.
 *
 * Devices are merged by MAC first, then by IP within the client, and never so that two different
 * records of the same managed kind (two agents, two SNMP devices, two UniFi devices) become one. A
 * MAC claimed by two records of the same kind is ambiguous and is never used.
 *
 * Every link has a class from network_map_types.php:
 *   - confirmed: LLDP from both ends, or a UniFi device uplink;
 *   - reported: one-sided LLDP, or a UniFi client whose MAC matches a map device;
 *   - inferred: a UniFi client matched only by IP, or a device in the same subnet as the one gateway
 *     the LAN scan found there.
 * Inferred links are labelled as such, are made only for devices with no confirmed or reported link,
 * and never feed an alert or an action.
 *
 * Every string a device, a provider or an agent supplied passes through snmp_topology_text()
 * (UTF-8 repair, control and invisible formatting characters removed, length caps) and stays untrusted.
 */
declare(strict_types=1);
require_once __DIR__ . '/capabilities.php';
require_once __DIR__ . '/network_map_types.php';
require_once __DIR__ . '/snmp_network_topology.php';

const MP_NETWORK_MAP_MAX_NODES = 160;
const MP_NETWORK_MAP_MAX_GHOSTS = 48;
const MP_NETWORK_MAP_MAX_LINKS = 320;
const MP_NETWORK_MAP_MAX_CHANGES = 32;
const MP_NETWORK_MAP_CHANGE_DAYS = 14;
const MP_NETWORK_MAP_MAX_AGENT_ADAPTERS = 16;
/** A UniFi snapshot or uplink set older than this is stale (the UniFi page uses the same 15 minutes). */
const MP_NETWORK_MAP_UNIFI_FRESH_SEC = 900;

/** Lower-case colon MAC, or '' for anything that cannot be one device's own address. */
function network_map_mac(mixed $raw): string
{
    if (!is_string($raw)) return '';
    $hex = strtolower((string)preg_replace('/[^0-9A-Fa-f]/', '', $raw));
    if (strlen($hex) !== 12 || strlen(trim($raw)) > 17) return '';
    // All-zero, broadcast and multicast/group addresses are never a device identity.
    if ($hex === '000000000000' || (hexdec($hex[1]) & 1) === 1) return '';
    return implode(':', str_split($hex, 2));
}

function network_map_ip(mixed $raw): string
{
    if (!is_string($raw)) return '';
    $raw = trim($raw);
    return filter_var($raw, FILTER_VALIDATE_IP) !== false ? strtolower($raw) : '';
}

/** An IPv4 network as "a.b.c.d/nn", from an address and a dotted mask or prefix; '' if unusable. */
function network_map_subnet(string $ip, mixed $mask): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return '';
    $prefix = null;
    if (is_int($mask) || (is_string($mask) && preg_match('/^[0-9]{1,2}$/D', $mask) === 1)) {
        $prefix = (int)$mask;
    } elseif (is_string($mask) && filter_var($mask, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $bits = ip2long($mask);
        $inverted = ~$bits & 0xFFFFFFFF;
        if (($inverted & ($inverted + 1)) !== 0) return '';
        $prefix = 32 - (int)round(log($inverted + 1, 2));
    }
    if ($prefix === null || $prefix < 8 || $prefix > 30) return '';
    $net = ip2long($ip) & ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
    return long2ip($net) . '/' . $prefix;
}

function network_map_in_subnet(string $ip, string $subnet): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
        || preg_match('~^([0-9.]+)/([0-9]{1,2})$~D', $subnet, $m) !== 1) return false;
    $prefix = (int)$m[2];
    $mask = (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
    return (ip2long($ip) & $mask) === (ip2long($m[1]) & $mask);
}

function network_map_ts(mixed $raw): ?int
{
    if (!is_string($raw) || $raw === '') return null;
    foreach (['!Y-m-d H:i:s', '!Y-m-d\TH:i:s\Z'] as $format) {
        $at = DateTimeImmutable::createFromFormat($format, $raw, new DateTimeZone('UTC'));
        if ($at !== false && $at->format(substr($format, 1)) === $raw) return $at->getTimestamp();
    }
    return null;
}

function network_map_type_from_oid(mixed $oid): string
{
    if (!is_string($oid) || preg_match('/^[0-9]+(?:\.[0-9]+){0,127}$/D', $oid) !== 1) return '';
    foreach (MP_NETWORK_MAP_SNMP_TYPE_PREFIXES as $prefix => $type) {
        if (str_starts_with($oid . '.', $prefix)) return $type;
    }
    return '';
}

/**
 * Pure builder. See network_map_sources.php for how each input is read.
 *
 * @param array{now:int,snmp:?array,snmp_identity:array,unifi:list<array>,agents:list<array>,lan:list<array>,
 *   lan_fresh_sec:int,presence:list<array>,previous:?array} $in
 */
function network_map_build(array $in): array
{
    $now = (int)$in['now'];
    $truncated = false;

    /* ── 1. Observations: one per source record, with its identity keys. ───────────────────── */
    $obs = [];
    $add = static function (array $o) use (&$obs): void { $obs[] = $o + ['macs' => [], 'ips' => [], 'v4' => [],
        'name' => '', 'detail' => '', 'type' => '', 'type_rank' => 9, 'stale' => false, 'gateway_ip' => '', 'refs' => [], 'status' => '']; };

    $snmp = is_array($in['snmp'] ?? null) ? $in['snmp'] : null;
    $snmpIdentity = is_array($in['snmp_identity'] ?? null) ? $in['snmp_identity'] : [];
    foreach ($snmp !== null && is_array($snmp['nodes'] ?? null) ? $snmp['nodes'] : [] as $node) {
        if (!is_array($node) || !is_string($node['id'] ?? null)) continue;
        if (($node['kind'] ?? '') === 'managed' && is_int($node['device_id'] ?? null) && $node['device_id'] > 0) {
            if (($node['retired'] ?? false) === true) continue; // a retired device is shown only as "not seen"
            $id = $node['device_id'];
            $identity = is_array($snmpIdentity[$id] ?? null) ? $snmpIdentity[$id] : [];
            $mac = network_map_mac($identity['base_mac'] ?? '');
            $type = network_map_type_from_oid($identity['sys_object_id'] ?? '');
            $ip = network_map_ip($node['ip'] ?? '');
            $add(['id' => 'snmp:' . $id, 'kind' => 'snmp', 'macs' => $mac !== '' ? [$mac] : [], 'ips' => $ip !== '' ? [$ip] : [],
                'name' => snmp_topology_text($node['name'] ?? '', 64), 'detail' => snmp_topology_text($node['description'] ?? '', 96),
                'type' => $type, 'type_rank' => $type !== '' ? 1 : 9, 'refs' => ['snmp_device_id' => $id], 'snmp_ref' => $node['id']]);
        } elseif (($node['kind'] ?? '') === 'unmanaged' && preg_match('/^u[0-9a-f]{12}$/D', $node['id']) === 1
            && ($node['state'] ?? '') !== 'missing') {
            $mac = network_map_mac($node['chassis_mac'] ?? '');
            $add(['id' => 'lldp:' . substr($node['id'], 1), 'kind' => 'lldp', 'macs' => $mac !== '' ? [$mac] : [],
                'name' => snmp_topology_text($node['name'] ?? '', 64), 'detail' => snmp_topology_text($node['description'] ?? '', 96),
                'stale' => ($node['stale'] ?? false) === true, 'snmp_ref' => $node['id']]);
        }
    }

    $unifiConnections = [];
    foreach (is_array($in['unifi'] ?? null) ? $in['unifi'] : [] as $connection) {
        $snapshot = is_array($connection['snapshot'] ?? null) ? $connection['snapshot'] : null;
        if ($snapshot === null || !is_array($snapshot['devices'] ?? null)) continue;
        $successTs = network_map_ts($connection['last_success_at'] ?? null);
        $stale = $successTs === null || $now - $successTs > MP_NETWORK_MAP_UNIFI_FRESH_SEC;
        $uplinks = is_array($snapshot['uplinks'] ?? null) ? $snapshot['uplinks'] : [];
        $uplinkTs = ($uplinks['status'] ?? '') === 'ok' ? network_map_ts($uplinks['observed_at'] ?? null) : null;
        $unifiConnections[] = ['snapshot' => $snapshot, 'stale' => $stale,
            'uplinks_ok' => $uplinkTs !== null,
            'uplinks_stale' => $stale || $uplinkTs === null || $now - $uplinkTs > MP_NETWORK_MAP_UNIFI_FRESH_SEC,
            'uplinks_status' => is_string($uplinks['status'] ?? null) && preg_match('/^[a-z_]{1,40}$/D', $uplinks['status']) === 1 ? $uplinks['status'] : 'none'];
        foreach (array_slice($snapshot['devices'], 0, 500) as $device) {
            if (!is_array($device) || !network_map_uuid($device['id'] ?? null)) continue;
            $features = is_array($device['features'] ?? null) ? $device['features'] : [];
            $type = in_array('gateway', $features, true) ? 'gateway'
                : (in_array('switching', $features, true) ? 'switch' : (in_array('accessPoint', $features, true) ? 'access_point' : ''));
            $mac = network_map_mac($device['mac'] ?? '');
            $ip = network_map_ip($device['ip'] ?? '');
            $add(['id' => 'unifi:' . strtolower($device['id']), 'kind' => 'unifi', 'macs' => $mac !== '' ? [$mac] : [],
                'ips' => $ip !== '' ? [$ip] : [], 'name' => snmp_topology_text($device['name'] ?? '', 64),
                'detail' => snmp_topology_text($device['model'] ?? '', 64), 'type' => $type, 'type_rank' => $type !== '' ? 0 : 9,
                'stale' => $stale, 'refs' => ['unifi_device_id' => strtolower($device['id'])],
                'status' => match ($device['state'] ?? null) { 'ONLINE' => 'online', 'OFFLINE' => 'offline', default => '' }]);
        }
    }

    $agentIds = [];
    foreach (is_array($in['agents'] ?? null) ? $in['agents'] : [] as $agent) {
        $id = (int)($agent['id'] ?? 0);
        if ($id <= 0 || isset($agentIds[$id])) continue;
        $agentIds[$id] = true;
        $macs = []; $ips = []; $v4 = [];
        $localIp = network_map_ip($agent['local_ip'] ?? '');
        foreach (array_slice(is_array($agent['network'] ?? null) ? $agent['network'] : [], 0, MP_NETWORK_MAP_MAX_AGENT_ADAPTERS) as $nic) {
            if (!is_array($nic)) continue;
            $mac = network_map_mac($nic['mac'] ?? '');
            if ($mac !== '') $macs[$mac] = true;
            // Windows reports one address and its mask; Mac one address; Linux a comma list, maybe CIDR.
            foreach (array_slice(explode(',', is_string($nic['ipv4'] ?? null) ? $nic['ipv4'] : ''), 0, 4) as $part) {
                $part = trim($part); $mask = $nic['subnet'] ?? null;
                if (preg_match('~^([0-9.]+)/([0-9]{1,2})$~D', $part, $m) === 1) { $part = $m[1]; $mask = $m[2]; }
                $ip = network_map_ip($part);
                if ($ip === '' || str_starts_with($ip, '169.254.') || str_starts_with($ip, '127.')) continue;
                $ips[$ip] = true;
                $subnet = network_map_subnet($ip, $mask);
                $v4[$ip] = $subnet !== '' ? $subnet : network_map_subnet($ip, 24);
            }
        }
        if ($localIp !== '') { $ips[$localIp] = true; $v4[$localIp] ??= network_map_subnet($localIp, 24); }
        $name = snmp_topology_text($agent['display_name'] ?? '', 64);
        if ($name === '') $name = snmp_topology_text($agent['hostname'] ?? '', 64);
        $os = snmp_topology_text($agent['os_name'] ?? '', 64);
        $add(['id' => 'agent:' . $id, 'kind' => 'agent', 'macs' => array_keys($macs), 'ips' => array_keys($ips),
            'v4' => array_filter($v4), 'name' => $name, 'detail' => $os,
            'type' => mp_os_name_is_server($os) ? 'server' : 'computer', 'type_rank' => 2,
            'refs' => ['agent_id' => $id], 'local_ip' => $localIp]);
    }

    $lanFresh = max(3600, (int)($in['lan_fresh_sec'] ?? 0));
    // Two scan rows with one MAC (for example a host that took a new DHCP lease) are one host: only the
    // most recently seen row counts, so the MAC is not ambiguous and the host is not drawn twice.
    $lanRows = array_values(array_filter(is_array($in['lan'] ?? null) ? $in['lan'] : [], 'is_array'));
    usort($lanRows, static fn(array $a, array $b): int =>
        [network_map_ts($b['last_seen_at'] ?? null) ?? 0, (int)($b['id'] ?? 0)] <=> [network_map_ts($a['last_seen_at'] ?? null) ?? 0, (int)($a['id'] ?? 0)]);
    $lanMacs = [];
    foreach ($lanRows as $row) {
        $id = (int)($row['id'] ?? 0);
        $seen = network_map_ts($row['last_seen_at'] ?? null);
        // Only hosts the latest scan still sees are current; the rest become "not seen" through presence.
        if ($id <= 0 || (int)($row['is_online'] ?? 0) !== 1 || $seen === null || $now - $seen > $lanFresh) continue;
        $rowMac = network_map_mac($row['mac'] ?? '');
        if ($rowMac !== '' && isset($lanMacs[$rowMac])) continue;
        if ($rowMac !== '') $lanMacs[$rowMac] = true;
        $ip = network_map_ip($row['ip'] ?? '');
        if ($ip === '' && network_map_mac($row['mac'] ?? '') === '') continue;
        $mac = network_map_mac($row['mac'] ?? '');
        $matched = (int)($row['matched_agent_id'] ?? 0);
        $gateway = (int)($row['is_gateway'] ?? 0) === 1;
        $add(['id' => 'lan:' . $id, 'kind' => 'lan', 'macs' => $mac !== '' ? [$mac] : [], 'ips' => $ip !== '' ? [$ip] : [],
            'v4' => $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? [$ip => network_map_subnet($ip, 24)] : [],
            'name' => snmp_topology_text($row['hostname'] ?? '', 64), 'type' => $gateway ? 'gateway' : '', 'type_rank' => $gateway ? 3 : 9,
            'gateway_ip' => $gateway ? $ip : '', 'refs' => ['lan_node_id' => $id],
            // Only an agent of this client read above can be joined (the union looks it up by id).
            'matched_agent' => $matched > 0 ? 'agent:' . $matched : '']);
    }

    /* ── 2. Merge: MAC first, then explicit agent links, then IP. ─────────────────────────────── */
    $parent = array_keys($obs);
    $find = static function (int $i) use (&$parent): int {
        while ($parent[$i] !== $i) { $parent[$i] = $parent[$parent[$i]]; $i = $parent[$i]; }
        return $i;
    };
    // Members of each group by managed kind, so a union never joins two agents, SNMP or UniFi records.
    $managed = [];
    foreach ($obs as $i => $o) $managed[$i] = in_array($o['kind'], ['agent', 'snmp', 'unifi'], true) ? [$o['kind'] => $o['id']] : [];
    $union = static function (int $a, int $b) use (&$parent, &$managed, $find): bool {
        $ra = $find($a); $rb = $find($b);
        if ($ra === $rb) return true;
        foreach ($managed[$rb] as $kind => $id) if (isset($managed[$ra][$kind]) && $managed[$ra][$kind] !== $id) return false;
        if ($rb < $ra) [$ra, $rb] = [$rb, $ra];
        $parent[$rb] = $ra;
        $managed[$ra] += $managed[$rb];
        return true;
    };
    $macClaims = [];
    foreach ($obs as $i => $o) foreach ($o['macs'] as $mac) $macClaims[$mac][$o['kind']][$o['id']] = $i;
    $usableMac = [];
    foreach ($macClaims as $mac => $kinds) {
        $ambiguous = false;
        foreach ($kinds as $ids) if (count($ids) > 1) $ambiguous = true;
        if ($ambiguous) continue;
        $usableMac[$mac] = true;
        $members = [];
        foreach ($kinds as $ids) foreach ($ids as $i) $members[] = $i;
        sort($members);
        foreach (array_slice($members, 1) as $i) $union($members[0], $i);
    }
    $byId = [];
    foreach ($obs as $i => $o) $byId[$o['id']] = $i;
    foreach ($obs as $i => $o) {
        if (($o['matched_agent'] ?? '') !== '' && isset($byId[$o['matched_agent']])) $union($byId[$o['matched_agent']], $i);
    }
    $groupMacs = static function (int $root) use ($obs, $find, $usableMac): array {
        $macs = [];
        foreach ($obs as $i => $o) if ($find($i) === $root) foreach ($o['macs'] as $mac) if (isset($usableMac[$mac])) $macs[$mac] = true;
        return array_keys($macs);
    };
    $ipHolders = [];
    foreach ($obs as $i => $o) foreach ($o['ips'] as $ip) $ipHolders[$ip][] = $i;
    ksort($ipHolders, SORT_STRING);
    foreach ($ipHolders as $ip => $holders) {
        $roots = array_values(array_unique(array_map($find, $holders)));
        if (count($roots) < 2) continue;
        sort($roots);
        // Two groups with different real MACs on one address are two devices (DHCP reuse, stale data).
        $withMac = array_values(array_filter($roots, static fn(int $r): bool => $groupMacs($r) !== []));
        if (count($withMac) > 1) continue;
        foreach (array_slice($roots, 1) as $r) $union($roots[0], $r);
    }

    /* ── 3. Nodes. ─────────────────────────────────────────────────────────────────────────────── */
    $groups = [];
    foreach ($obs as $i => $o) $groups[$find($i)][] = $o;
    $precedence = ['unifi' => 0, 'snmp' => 1, 'agent' => 2, 'lldp' => 4, 'lan' => 5];
    $nodes = []; $obsNode = []; $aliasNode = [];
    foreach ($groups as $members) {
        usort($members, static fn(array $a, array $b): int => [$precedence[$a['kind']], $a['id']] <=> [$precedence[$b['kind']], $b['id']]);
        $macs = [];
        foreach ($members as $o) foreach ($o['macs'] as $mac) if (isset($usableMac[$mac])) $macs[$mac] = true;
        $macs = array_keys($macs); sort($macs);
        $first = $members[0];
        // The stable identity edits are keyed to: a managed record's id, else the device's MAC.
        $key = in_array($first['kind'], ['unifi', 'snmp', 'agent'], true) || $macs === [] ? $first['id'] : 'mac:' . $macs[0];
        $aliases = array_map(static fn(array $o): string => $o['id'], $members);
        foreach ($macs as $mac) $aliases[] = 'mac:' . $mac;
        $aliases = array_values(array_unique($aliases)); sort($aliases);
        $pick = static function (string $field, array $order) use ($members): string {
            foreach ($order as $kind) foreach ($members as $o) if ($o['kind'] === $kind && $o[$field] !== '') return $o[$field];
            return '';
        };
        $typed = $members;
        usort($typed, static fn(array $a, array $b): int => $a['type_rank'] <=> $b['type_rank']);
        $type = 'unknown';
        foreach ($typed as $o) if ($o['type'] !== '' && network_map_node_type_valid($o['type'])) { $type = $o['type']; break; }
        $ips = [];
        foreach (['unifi', 'snmp', 'lan', 'agent'] as $kind) foreach ($members as $o) if ($o['kind'] === $kind) foreach ($o['ips'] as $ip) $ips[$ip] = true;
        $v4 = [];
        foreach ($members as $o) foreach ($o['v4'] as $ip => $subnet) if ($subnet !== '') $v4[$ip] = $subnet;
        $refs = [];
        foreach ($members as $o) $refs += $o['refs'];
        ksort($refs);
        $kinds = array_values(array_unique(array_map(static fn(array $o): string => $o['kind'], $members))); sort($kinds);
        $stale = true;
        foreach ($members as $o) if (!$o['stale']) $stale = false;
        $name = $pick('name', ['unifi', 'snmp', 'agent', 'lldp', 'lan']);
        $mac = $macs[0] ?? '';
        $ip = array_key_first($ips) ?? '';
        $node = ['key' => $key, 'aliases' => $aliases, 'type' => $type,
            'name' => $name !== '' ? $name : ($mac !== '' ? strtoupper($mac) : ($ip !== '' ? $ip : 'Unknown device')),
            'detail' => $pick('detail', ['unifi', 'snmp', 'agent', 'lldp']), 'ip' => $ip, 'mac' => $mac,
            'status' => $pick('status', ['unifi']),
            'sources' => $kinds, 'refs' => $refs, 'state' => $stale ? 'stale' : 'present',
            'first_seen_at' => null, 'last_seen_at' => gmdate('Y-m-d\TH:i:s\Z', $now), 'clients' => null,
            '_ips' => array_keys($ips), '_v4' => $v4, '_gateway' => $pick('gateway_ip', ['lan']) !== '', '_rank' => MP_NETWORK_MAP_NODE_TYPES[$type]['rank']];
        $nodes[$key] = $node;
        foreach ($members as $o) $obsNode[$o['id']] = $key;
        foreach ($aliases as $alias) $aliasNode[$alias] = $key;
    }

    /* ── 4. Links. ─────────────────────────────────────────────────────────────────────────────── */
    $raw = [];
    $link = static function (string $a, string $b, string $class, string $source, array $extra = []) use (&$raw): void {
        if ($a === $b) return;
        $raw[] = $extra + ['a' => $a, 'b' => $b, 'class' => $class, 'source' => $source, 'a_port' => '', 'b_port' => '',
            'state' => 'present', 'medium' => '', 'parent' => '', 'last_seen_at' => null, 'basis' => ''];
    };
    $snmpNode = static function (string $ref) use ($obsNode): ?string {
        if (preg_match('/^d([1-9][0-9]*)$/D', $ref, $m) === 1) return $obsNode['snmp:' . $m[1]] ?? null;
        if (preg_match('/^u([0-9a-f]{12})$/D', $ref, $m) === 1) return $obsNode['lldp:' . $m[1]] ?? null;
        return null;
    };
    foreach ($snmp !== null && is_array($snmp['edges'] ?? null) ? $snmp['edges'] : [] as $edge) {
        if (!is_array($edge)) continue;
        $a = $snmpNode((string)($edge['from'] ?? '')); $b = $snmpNode((string)($edge['to'] ?? ''));
        if ($a === null || $b === null) continue;
        $state = ($edge['state'] ?? '') === 'missing' ? 'missing' : (($edge['stale'] ?? false) === true ? 'stale' : 'present');
        $link($a, $b, ($edge['confirmed_both_ends'] ?? false) === true ? 'confirmed' : 'reported', 'lldp', [
            'a_port' => snmp_topology_text($edge['from_port']['label'] ?? '', 48), 'b_port' => snmp_topology_text($edge['to_port']['label'] ?? '', 48),
            'state' => $state, 'last_seen_at' => is_string($edge['last_seen_at'] ?? null) ? $edge['last_seen_at'] : null]);
    }
    foreach ($snmp !== null && is_array($snmp['nodes'] ?? null) ? $snmp['nodes'] : [] as $node) {
        if (!is_array($node) || ($node['kind'] ?? '') !== 'unmanaged') continue;
        $b = $snmpNode((string)($node['id'] ?? ''));
        foreach (is_array($node['seen_by'] ?? null) ? $node['seen_by'] : [] as $seen) {
            $a = is_array($seen) ? $snmpNode((string)($seen['node'] ?? '')) : null;
            if ($a === null || $b === null) continue;
            $link($a, $b, 'reported', 'lldp', ['a_port' => snmp_topology_text($seen['port'] ?? '', 48),
                'b_port' => snmp_topology_text($seen['remote_port'] ?? '', 48),
                'state' => ($seen['state'] ?? '') === 'missing' ? 'missing' : (($seen['stale'] ?? false) === true ? 'stale' : 'present')]);
        }
    }
    $nodeIps = [];
    foreach ($nodes as $key => $node) foreach ($node['_ips'] as $ip) $nodeIps[$ip][$key] = true;
    $clientCounts = [];
    foreach ($unifiConnections as $connection) {
        $snapshot = $connection['snapshot'];
        if ($connection['uplinks_ok']) {
            foreach (array_slice($snapshot['devices'], 0, 500) as $device) {
                if (!is_array($device) || !network_map_uuid($device['id'] ?? null) || !network_map_uuid($device['uplink_id'] ?? null)) continue;
                $a = $obsNode['unifi:' . strtolower($device['id'])] ?? null; $b = $obsNode['unifi:' . strtolower($device['uplink_id'])] ?? null;
                if ($a === null || $b === null) continue;
                $link($a, $b, 'confirmed', 'unifi_uplink', ['parent' => $b, 'state' => $connection['uplinks_stale'] ? 'stale' : 'present']);
            }
        }
        foreach (array_slice(is_array($snapshot['clients'] ?? null) ? $snapshot['clients'] : [], 0, 2000) as $client) {
            if (!is_array($client) || !network_map_uuid($client['uplink_id'] ?? null)) continue;
            $uplink = $obsNode['unifi:' . strtolower($client['uplink_id'])] ?? null;
            if ($uplink === null) continue;
            $type = strtoupper(is_string($client['type'] ?? null) ? $client['type'] : '');
            $medium = $type === 'WIRELESS' ? 'wireless' : ($type === 'WIRED' ? 'wired' : '');
            $state = $connection['stale'] ? 'stale' : 'present';
            $mac = network_map_mac($client['mac'] ?? '');
            // Aliases hold only unambiguous MACs, so an ambiguous MAC never matches here.
            $byMac = $mac !== '' ? ($aliasNode['mac:' . $mac] ?? null) : null;
            if ($byMac !== null && $byMac !== $uplink) { $link($byMac, $uplink, 'reported', 'unifi_client', ['medium' => $medium, 'state' => $state, 'parent' => $uplink]); continue; }
            $ip = network_map_ip($client['ip'] ?? '');
            $byIp = $ip !== '' && count($nodeIps[$ip] ?? []) === 1 ? array_key_first($nodeIps[$ip]) : null;
            if ($byMac === null && $byIp !== null && $byIp !== $uplink) {
                $link($byIp, $uplink, 'inferred', 'unifi_client_ip', ['medium' => $medium, 'state' => $state, 'parent' => $uplink,
                    'basis' => 'A UniFi client on this device has the same address, ' . $ip . '.']);
                continue;
            }
            if ($byMac === null) $clientCounts[$uplink][$medium === '' ? 'other' : $medium] = ($clientCounts[$uplink][$medium === '' ? 'other' : $medium] ?? 0) + 1;
        }
    }
    foreach ($clientCounts as $key => $counts) {
        $nodes[$key]['clients'] = ['wired' => $counts['wired'] ?? 0, 'wireless' => $counts['wireless'] ?? 0, 'other' => $counts['other'] ?? 0];
    }

    // Merge links per pair: distinct LLDP port pairs stay separate; other reports join the pair's link.
    $pairs = [];
    usort($raw, static fn(array $x, array $y): int => [MP_NETWORK_MAP_LINK_CLASSES[$y['class']]['strength'], $x['source'], $x['a'], $x['b'], $x['a_port'], $x['b_port']]
        <=> [MP_NETWORK_MAP_LINK_CLASSES[$x['class']]['strength'], $y['source'], $y['a'], $y['b'], $y['a_port'], $y['b_port']]);
    foreach ($raw as $r) {
        [$from, $to, $fromPort, $toPort] = strcmp($r['a'], $r['b']) < 0 ? [$r['a'], $r['b'], $r['a_port'], $r['b_port']] : [$r['b'], $r['a'], $r['b_port'], $r['a_port']];
        $pair = $from . '|' . $to;
        $ports = $r['source'] === 'lldp' ? $fromPort . '|' . $toPort : '';
        $target = null;
        foreach ($pairs[$pair] ?? [] as $i => $existing) {
            if ($r['source'] === 'lldp' && in_array('lldp', $existing['sources'], true) && $existing['ports'] !== $ports) continue;
            $target = $i; break;
        }
        if ($target === null) {
            $pairs[$pair][] = ['from' => $from, 'to' => $to, 'class' => $r['class'], 'sources' => [$r['source']], 'ports' => $ports,
                'from_port' => $fromPort, 'to_port' => $toPort, 'states' => [$r['state']], 'medium' => $r['medium'], 'parent' => $r['parent'],
                'last_seen_at' => $r['last_seen_at'], 'basis' => $r['basis'], 'inferred_basis' => $r['class'] === 'inferred' ? $r['source'] : ''];
            continue;
        }
        $e = &$pairs[$pair][$target];
        if ($r['class'] === 'inferred') { unset($e); continue; } // an inferred guess never joins a reported link
        if (MP_NETWORK_MAP_LINK_CLASSES[$r['class']]['strength'] > MP_NETWORK_MAP_LINK_CLASSES[$e['class']]['strength']) $e['class'] = $r['class'];
        $e['sources'][] = $r['source']; $e['states'][] = $r['state'];
        if ($e['from_port'] === '' && $e['to_port'] === '' && $r['source'] === 'lldp') { $e['from_port'] = $fromPort; $e['to_port'] = $toPort; $e['ports'] = $ports; }
        if ($e['medium'] === '') $e['medium'] = $r['medium'];
        if ($e['parent'] === '') $e['parent'] = $r['parent'];
        unset($e);
    }
    // Inferred: same subnet as the one gateway the LAN scan found there.
    $gateways = [];
    foreach ($nodes as $key => $node) if ($node['_gateway']) foreach ($node['_ips'] as $ip) $gateways[$ip] = $key;
    foreach ($nodes as $key => $node) {
        if ($node['_gateway'] || !in_array($node['type'], ['computer', 'server', 'printer', 'phone_tablet', 'unknown'], true)) continue;
        // A device with any link already (confirmed, reported or inferred) gets no subnet guess.
        $already = false;
        foreach ($pairs as $list) foreach ($list as $e) if ($e['from'] === $key || $e['to'] === $key) $already = true;
        if ($already) continue;
        $candidates = [];
        foreach ($node['_v4'] as $ip => $subnet) foreach ($gateways as $gatewayIp => $gatewayKey) {
            if ($gatewayKey !== $key && network_map_in_subnet($gatewayIp, $subnet)) $candidates[$gatewayKey] = $subnet;
        }
        if (count($candidates) !== 1) continue;
        $gatewayKey = array_key_first($candidates);
        [$from, $to] = strcmp($key, $gatewayKey) < 0 ? [$key, $gatewayKey] : [$gatewayKey, $key];
        $pairs[$from . '|' . $to][] = ['from' => $from, 'to' => $to, 'class' => 'inferred', 'sources' => ['subnet'], 'ports' => '',
            'from_port' => '', 'to_port' => '', 'states' => ['present'], 'medium' => '', 'parent' => $gatewayKey, 'last_seen_at' => null,
            'basis' => 'Same subnet (' . $candidates[$gatewayKey] . ') as the gateway the network scan found.', 'inferred_basis' => 'subnet'];
    }

    $links = [];
    foreach ($pairs as $pair => $list) {
        foreach ($list as $e) {
            $sources = array_values(array_unique($e['sources'])); sort($sources);
            $state = in_array('present', $e['states'], true) ? 'present' : (in_array('stale', $e['states'], true) ? 'stale' : 'missing');
            $basis = $e['class'] === 'inferred' ? $e['inferred_basis'] : 'net';
            $links[] = ['key' => 'k' . substr(hash('sha256', $pair . '|' . $e['ports'] . '|' . $basis), 0, 16),
                'from' => $e['from'], 'to' => $e['to'], 'class' => $e['class'], 'sources' => $sources, 'state' => $state,
                'medium' => $e['medium'], 'from_port' => $e['from_port'], 'to_port' => $e['to_port'], 'parent' => $e['parent'],
                'basis' => $e['basis'], 'last_seen_at' => $e['last_seen_at']];
        }
    }

    /* ── 5. Presence: first-seen times and devices that are no longer seen. ─────────────────────── */
    $presence = [];
    foreach (is_array($in['presence'] ?? null) ? $in['presence'] : [] as $row) {
        if (is_array($row) && is_string($row['node_key'] ?? null)) $presence[$row['node_key']] = $row;
    }
    foreach ($nodes as $key => &$node) {
        $firstTs = null;
        foreach ($node['aliases'] as $alias) {
            $ts = network_map_ts($presence[$alias]['first_seen_at'] ?? null);
            if ($ts !== null && ($firstTs === null || $ts < $firstTs)) $firstTs = $ts;
        }
        $node['first_seen_at'] = gmdate('Y-m-d\TH:i:s\Z', $firstTs ?? $now);
    }
    unset($node);
    $ghosts = [];
    foreach ($presence as $key => $row) {
        if (isset($aliasNode[$key]) || ($row['alias_of'] ?? null) !== null) continue;
        $seenTs = network_map_ts($row['last_seen_at'] ?? null);
        if ($seenTs === null) continue;
        $type = network_map_node_type_valid($row['last_type'] ?? null) ? $row['last_type'] : 'unknown';
        $name = snmp_topology_text($row['last_name'] ?? '', 64);
        $ghosts[] = ['key' => (string)$key, 'aliases' => [(string)$key], 'type' => $type, 'name' => $name !== '' ? $name : 'Unknown device',
            'detail' => '', 'ip' => '', 'mac' => '', 'status' => '', 'sources' => [], 'refs' => [], 'state' => 'not_seen',
            'first_seen_at' => ($f = network_map_ts($row['first_seen_at'] ?? null)) !== null ? gmdate('Y-m-d\TH:i:s\Z', $f) : null,
            'last_seen_at' => gmdate('Y-m-d\TH:i:s\Z', $seenTs), 'clients' => null, '_rank' => MP_NETWORK_MAP_NODE_TYPES[$type]['rank'], '_seen' => $seenTs];
    }
    usort($ghosts, static fn(array $a, array $b): int => [$b['_seen'], $a['key']] <=> [$a['_seen'], $b['key']]);
    if (count($ghosts) > MP_NETWORK_MAP_MAX_GHOSTS) { $truncated = true; $ghosts = array_slice($ghosts, 0, MP_NETWORK_MAP_MAX_GHOSTS); }

    /* ── 6. Caps, order and the public shape. ──────────────────────────────────────────────────── */
    $present = array_values($nodes);
    usort($present, static fn(array $a, array $b): int => [$a['_rank'], $a['name'], $a['key']] <=> [$b['_rank'], $b['name'], $b['key']]);
    if (count($present) > MP_NETWORK_MAP_MAX_NODES) { $truncated = true; $present = array_slice($present, 0, MP_NETWORK_MAP_MAX_NODES); }
    $kept = [];
    foreach ($present as $node) $kept[$node['key']] = true;
    $links = array_values(array_filter($links, static fn(array $l): bool => isset($kept[$l['from']], $kept[$l['to']])));
    usort($links, static fn(array $a, array $b): int => [MP_NETWORK_MAP_LINK_CLASSES[$b['class']]['strength'], $a['from'], $a['to'], $a['key']]
        <=> [MP_NETWORK_MAP_LINK_CLASSES[$a['class']]['strength'], $b['from'], $b['to'], $b['key']]);
    if (count($links) > MP_NETWORK_MAP_MAX_LINKS) { $truncated = true; $links = array_slice($links, 0, MP_NETWORK_MAP_MAX_LINKS); }
    usort($ghosts, static fn(array $a, array $b): int => [$a['_rank'], $a['name'], $a['key']] <=> [$b['_rank'], $b['name'], $b['key']]);
    $publicNode = static function (array $node): array {
        foreach (['_ips', '_v4', '_gateway', '_rank', '_seen'] as $private) unset($node[$private]);
        return $node;
    };
    $outNodes = array_map($publicNode, array_merge($present, $ghosts));

    $map = [
        'version' => MP_NETWORK_MAP_MODEL_VERSION,
        'generated_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
        'state' => $outNodes === [] ? 'no_nodes' : ($links === [] ? 'no_links' : 'links'),
        'nodes' => $outNodes,
        'links' => $links,
        'sources' => network_map_source_summary($snmp, $unifiConnections, $in),
        'counts' => [
            'nodes' => count($present), 'not_seen' => count($ghosts), 'links' => count($links),
            'inferred' => count(array_filter($links, static fn(array $l): bool => $l['class'] === 'inferred')),
        ],
        'truncated' => $truncated,
        'changes' => [],
    ];
    $map['changes'] = network_map_changes(is_array($in['previous'] ?? null) ? $in['previous'] : null, $map, $now);
    return $map;
}

/** UniFi device ids are UUIDs (the snapshot already enforced it; checked again here). */
function network_map_uuid(mixed $value): bool
{
    return is_string($value) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/Di', $value) === 1;
}

function network_map_source_summary(?array $snmp, array $unifiConnections, array $in): array
{
    $lldp = [];
    foreach ($snmp !== null && is_array($snmp['nodes'] ?? null) ? $snmp['nodes'] : [] as $node) {
        if (!is_array($node) || ($node['kind'] ?? '') !== 'managed' || !is_int($node['device_id'] ?? null)) continue;
        $status = (string)($node['lldp']['status'] ?? 'not_run');
        $lldp[] = ['node' => 'snmp:' . $node['device_id'],
            'status' => in_array($status, ['running', 'completed', 'failed', 'cancelled', 'not_run'], true) ? $status : 'not_run',
            'failure_code' => in_array((string)($node['lldp']['failure_code'] ?? ''), MP_SNMP_TOPOLOGY_FAILURES, true) ? (string)$node['lldp']['failure_code'] : ''];
        if (count($lldp) >= MP_SNMP_TOPOLOGY_MAX_DEVICES) break;
    }
    $unifi = [];
    foreach ($unifiConnections as $connection) {
        $unifi[] = ['stale' => $connection['stale'], 'uplinks' => $connection['uplinks_ok'] ? ($connection['uplinks_stale'] ? 'stale' : 'ok') : $connection['uplinks_status']];
    }
    return [
        'lldp' => ['state' => $snmp === null ? 'unavailable' : (string)($snmp['state'] ?? 'unavailable'),
            'link_mapping_on' => $snmp !== null && ($snmp['link_mapping_on'] ?? false) === true, 'devices' => $lldp],
        'unifi' => $unifi,
        'agents' => count(is_array($in['agents'] ?? null) ? $in['agents'] : []),
        'lan_hosts' => count(is_array($in['lan'] ?? null) ? $in['lan'] : []),
    ];
}

/**
 * What changed since the previous saved map, newest first, kept for 14 days. A first build has no
 * previous map and reports nothing, so a new map never claims every device is new.
 */
function network_map_changes(?array $previous, array $map, int $now): array
{
    if ($previous === null || ($previous['version'] ?? null) !== MP_NETWORK_MAP_MODEL_VERSION || !is_array($previous['nodes'] ?? null)) return [];
    $at = gmdate('Y-m-d\TH:i:s\Z', $now);
    $old = []; $oldAliases = [];
    foreach ($previous['nodes'] as $node) {
        if (!is_array($node) || !is_string($node['key'] ?? null)) continue;
        $old[$node['key']] = $node;
        foreach (is_array($node['aliases'] ?? null) ? $node['aliases'] : [] as $alias) if (is_string($alias)) $oldAliases[$alias] = $node['key'];
    }
    $names = [];
    foreach ($map['nodes'] as $node) $names[$node['key']] = $node['name'];
    $changes = [];
    $currentAliases = [];
    foreach ($map['nodes'] as $node) {
        if ($node['state'] === 'not_seen') continue;
        $was = null;
        foreach ($node['aliases'] as $alias) { $currentAliases[$alias] = true; if (isset($oldAliases[$alias])) $was = $old[$oldAliases[$alias]]; }
        if ($was === null) $changes[] = ['at' => $at, 'kind' => 'node_new', 'subject' => $node['key'], 'name' => $node['name']];
        elseif (($was['state'] ?? '') === 'not_seen') $changes[] = ['at' => $at, 'kind' => 'node_back', 'subject' => $node['key'], 'name' => $node['name']];
    }
    foreach ($old as $key => $node) {
        if (($node['state'] ?? '') === 'not_seen') continue;
        $still = false;
        foreach (is_array($node['aliases'] ?? null) ? $node['aliases'] : [$key] as $alias) if (isset($currentAliases[$alias])) $still = true;
        if (!$still) $changes[] = ['at' => $at, 'kind' => 'node_gone', 'subject' => (string)$key, 'name' => snmp_topology_text($node['name'] ?? '', 64)];
    }
    $current = [];
    foreach ($map['links'] as $link) $current[$link['key']] = $link;
    $oldLinkName = static function (array $link) use ($old): string {
        return snmp_topology_text($old[$link['from'] ?? '']['name'] ?? '', 64) . ' ↔ ' . snmp_topology_text($old[$link['to'] ?? '']['name'] ?? '', 64);
    };
    foreach (is_array($previous['links'] ?? null) ? $previous['links'] : [] as $link) {
        if (!is_array($link) || !is_string($link['key'] ?? null) || !in_array($link['class'] ?? '', ['confirmed', 'reported'], true)
            || ($link['state'] ?? '') === 'missing') continue;
        $now_ = $current[$link['key']] ?? null;
        if ($now_ === null || $now_['state'] === 'missing') {
            $changes[] = ['at' => $at, 'kind' => 'link_lost', 'subject' => $link['key'], 'name' => $oldLinkName($link)];
        }
    }
    $oldKeys = [];
    foreach (is_array($previous['links'] ?? null) ? $previous['links'] : [] as $link) if (is_array($link) && is_string($link['key'] ?? null)) $oldKeys[$link['key']] = true;
    foreach ($map['links'] as $link) {
        if (!isset($oldKeys[$link['key']]) && in_array($link['class'], ['confirmed', 'reported'], true) && $link['state'] !== 'missing') {
            $changes[] = ['at' => $at, 'kind' => 'link_new', 'subject' => $link['key'], 'name' => ($names[$link['from']] ?? '') . ' ↔ ' . ($names[$link['to']] ?? '')];
        }
    }
    $cutoff = $now - MP_NETWORK_MAP_CHANGE_DAYS * 86400;
    foreach (is_array($previous['changes'] ?? null) ? $previous['changes'] : [] as $change) {
        $ts = is_array($change) ? network_map_ts($change['at'] ?? null) : null;
        if ($ts === null || $ts < $cutoff || $ts > $now || !in_array($change['kind'] ?? '', ['node_new', 'node_back', 'node_gone', 'link_lost', 'link_new'], true)
            || !is_string($change['subject'] ?? null) || strlen($change['subject']) > 96) continue;
        $changes[] = ['at' => gmdate('Y-m-d\TH:i:s\Z', $ts), 'kind' => $change['kind'], 'subject' => $change['subject'],
            'name' => snmp_topology_text($change['name'] ?? '', 140)];
    }
    usort($changes, static fn(array $a, array $b): int => [$b['at'], $a['kind'], $a['subject']] <=> [$a['at'], $b['kind'], $b['subject']]);
    return array_slice($changes, 0, MP_NETWORK_MAP_MAX_CHANGES);
}

/** The content that decides whether the map changed: everything but times that move on every build. */
function network_map_content_sha256(array $map): string
{
    // Seen times move on every build (a device with no presence row yet is first seen "now").
    $nodes = array_map(static function (array $node): array { unset($node['first_seen_at'], $node['last_seen_at']); return $node; }, $map['nodes']);
    $links = array_map(static function (array $link): array { unset($link['last_seen_at']); return $link; }, $map['links']);
    return hash('sha256', json_encode([$nodes, $links, $map['state'], $map['truncated']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
}
