<?php
/**
 * One device list per client (Network phase 3): the pure merge. network_inventory.php reads the
 * sightings; this file only decides which of them are one real device. No database, no clock of its
 * own, no writes.
 *
 * A sighting is one record from one source: a Milepost computer ('computer', also one per network
 * adapter MAC its inventory reports), a LAN scan node ('scan'), an SNMP device ('snmp'), or a UniFi
 * network device or connected client ('unifi_device', 'unifi_client').
 *
 * The merge (network_inventory_merge):
 * 1. The same record (source and reference) is one device.
 * 2. The same Milepost computer is one device: its adapters' MACs, and a scan node matched to it, but
 *    only a match network_inventory_scan_match() trusts (the LAN scan matches by IP before MAC, with
 *    no recency or site check).
 * 3. The same MAC is one device, except that two Milepost computers never merge.
 * 4. Then, per exact IPv4 address, among sightings seen within MP_NETWORK_INVENTORY_IP_DAYS: the rows
 *    at that address join only when nothing among them says they are different devices. Two rows
 *    with a MAC each (two different MACs), two Milepost computers, two records from the same source,
 *    or two rows at known and different sites (the same address in two offices) are different devices;
 *    when any such pair is there, nothing at that address joins.
 * 5. A Milepost computer always names its row, and its own status is the row's status: nothing from
 *    a scan, SNMP or UniFi renames it.
 *
 * A sighting's site is the Milepost site it was seen at: a computer's own, an SNMP device's, the site
 * of the computer that ran the LAN scan, and a UniFi connection's local site. Null is unknown.
 */
declare(strict_types=1);
require_once __DIR__ . '/unifi_network.php';

/** The list shows at most this many rows ("first 1,000 of N"). */
const MP_NETWORK_INVENTORY_MAX_ROWS = 1000;
/** An IP links two sightings only when both were seen within this many days. */
const MP_NETWORK_INVENTORY_IP_DAYS = 7;
/** A saved UniFi read counts as "online now" only while it is this recent (the UniFi page's 15 minutes). */
const MP_NETWORK_INVENTORY_UNIFI_LIVE_SEC = 900;
/** Each source contributes at most this many sightings. */
const MP_NETWORK_INVENTORY_SOURCE_LIMIT = 5000;
/** At most this many adapter MACs per computer (the network map's adapter limit). */
const MP_NETWORK_INVENTORY_MAX_COMPUTER_MACS = 16;
/** Row types, in the order the list shows them. */
const MP_NETWORK_INVENTORY_TYPES = ['computer', 'router', 'switch', 'access_point', 'network_device', 'computer_guess', 'unknown'];
/** Sources, and the "Seen by" label each one shows as, in the order the list shows them. */
const MP_NETWORK_INVENTORY_SOURCES = ['computer' => 'Milepost', 'snmp' => 'SNMP', 'unifi_device' => 'UniFi', 'unifi_client' => 'UniFi', 'scan' => 'Scan'];

/**
 * A MAC as aa:bb:cc:dd:ee:ff, or '' for anything that cannot be one device's own address:
 * all-zero, broadcast and multicast (group) addresses never identify a device (network_map_mac's rule).
 */
function network_inventory_mac(mixed $value): string
{
    if (!is_string($value) || preg_match('/^[0-9A-Fa-f]{2}([:-]?)[0-9A-Fa-f]{2}(?:\1[0-9A-Fa-f]{2}){4}$/D', trim($value)) !== 1) return '';
    $hex = strtolower((string)preg_replace('/[^0-9A-Fa-f]/', '', $value));
    return $hex === '000000000000' || (hexdec($hex[1]) & 1) === 1 ? '' : implode(':', str_split($hex, 2));
}

/** An IPv4 address, or ''. */
function network_inventory_ip(mixed $value): string
{
    if (!is_string($value)) return '';
    $value = trim($value);
    return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $value : '';
}

/** A saved 'Y-m-d H:i:s' UTC time, or null. */
function network_inventory_time(mixed $value): ?string
{
    if (!is_string($value)) return null;
    $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
    return $at !== false && $at->format('Y-m-d H:i:s') === $value ? $value : null;
}

/** Seconds from a saved time to now, or null without one. Negative means the future. */
function network_inventory_age(mixed $at, int $now): ?int
{
    $time = network_inventory_time($at);
    return $time === null ? null : $now - (new DateTimeImmutable($time, new DateTimeZone('UTC')))->getTimestamp();
}

/**
 * One device-supplied string for display (snmp_topology_text's rule): valid UTF-8 with no control,
 * format (bidi overrides, zero-width), private-use, surrogate or separator characters, spaces
 * collapsed, at most $max characters. Callers still escape it for HTML.
 */
function network_inventory_text(mixed $raw, int $max = 160): string
{
    if (is_int($raw)) $raw = (string)$raw;
    if (!is_string($raw) || $max < 2) return '';
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_scrub($raw, 'UTF-8');
    $clean = preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cs}\p{Zl}\p{Zp}]+/u', ' ', $raw);
    if (!is_string($clean)) return '';
    $clean = trim((string)preg_replace('/\s+/u', ' ', $clean));
    return mb_strlen($clean) <= $max ? $clean : rtrim(mb_substr($clean, 0, $max - 1)) . '…';
}

/** A sighting's source, or '' when it names none of MP_NETWORK_INVENTORY_SOURCES. */
function network_inventory_source(mixed $raw): string
{
    $source = is_array($raw) ? ($raw['source'] ?? null) : null;
    return is_string($source) && array_key_exists($source, MP_NETWORK_INVENTORY_SOURCES) ? $source : '';
}

/**
 * One sighting, with every field present and clean. Unknown keys are dropped; the caller has checked
 * the source (network_inventory_merge drops a sighting with none).
 * Only a computer, and a scan node's (unchecked) match, carry a computer id.
 * @return array{source:string,ref:string,name:string,mac:string,ip:string,seen_at:?string,online:bool,kind:string,agent_id:?int,site:?int,details:array<string,string>}
 */
function network_inventory_sighting(array $raw): array
{
    $source = network_inventory_source($raw);
    $kind = in_array($raw['kind'] ?? null, MP_NETWORK_INVENTORY_TYPES, true) ? $raw['kind'] : 'unknown';
    $agent = in_array($source, ['computer', 'scan'], true) ? ($raw['agent_id'] ?? null) : null;
    $site = $raw['site'] ?? null;
    $details = [];
    foreach (is_array($raw['details'] ?? null) ? $raw['details'] : [] as $key => $value) {
        $text = is_string($key) ? network_inventory_text($value) : '';
        if ($text !== '') $details[$key] = $text;
    }
    return ['source' => $source, 'ref' => is_string($raw['ref'] ?? null) || is_int($raw['ref'] ?? null) ? (string)$raw['ref'] : '',
        'name' => network_inventory_text($raw['name'] ?? ''), 'mac' => network_inventory_mac($raw['mac'] ?? ''), 'ip' => network_inventory_ip($raw['ip'] ?? ''),
        'seen_at' => network_inventory_time($raw['seen_at'] ?? null), 'online' => ($raw['online'] ?? false) === true, 'kind' => $kind,
        'agent_id' => is_int($agent) && $agent > 0 ? $agent : null, 'site' => is_int($site) && $site > 0 ? $site : null, 'details' => $details];
}

/**
 * Whether a LAN scan node really is the computer the scan matched it to. lan.php matches by address
 * before MAC, with no recency or site check, so a phone on an offline laptop's old address, or the same
 * address in another office, can carry the laptop's id. The match is trusted only when:
 * - the node and the computer are not at known and different sites;
 * - the node's MAC is empty or one of the computer's own adapter MACs;
 * - and, when the computer has no known adapter MAC (so the node's MAC must be empty), the node is at
 *   the computer's current address while the computer is online.
 * @param array{mac:string,ip:string,site:?int} $node a normalised scan sighting
 * @param ?array{macs:list<string>,ip:string,online:bool,site:?int} $computer the matched computer, or null when it is none of this client's
 */
function network_inventory_scan_match(array $node, ?array $computer): bool
{
    if ($computer === null) return false;
    $site = $node['site'] ?? null; $computerSite = $computer['site'] ?? null;
    if (is_int($site) && is_int($computerSite) && $site !== $computerSite) return false;
    $macs = is_array($computer['macs'] ?? null) ? $computer['macs'] : [];
    $mac = (string)($node['mac'] ?? '');
    if ($mac !== '' && !in_array($mac, $macs, true)) return false;
    if ($macs !== []) return true;
    $ip = (string)($node['ip'] ?? '');
    return $ip !== '' && $ip === (string)($computer['ip'] ?? '') && ($computer['online'] ?? false) === true;
}

/**
 * Each computer's own adapter MACs from its saved inventory, at most MP_NETWORK_INVENTORY_MAX_COMPUTER_MACS
 * each. A MAC that two computers report belongs to neither (the LAN scan matcher's rule, lan_agent_mac_map).
 * @param array<int,mixed> $networks computer id => its inventory's network section (a list of adapters)
 * @return array<int,list<string>>
 */
function network_inventory_computer_macs(array $networks): array
{
    $owners = []; $mine = [];
    foreach ($networks as $agentId => $adapters) {
        if (!is_int($agentId) || $agentId <= 0 || !is_array($adapters)) continue;
        foreach (array_slice($adapters, 0, 64) as $adapter) {
            $mac = is_array($adapter) ? network_inventory_mac($adapter['mac'] ?? '') : '';
            if ($mac === '') continue;
            $owners[$mac][$agentId] = true;
            if (!in_array($mac, $mine[$agentId] ?? [], true)) $mine[$agentId][] = $mac;
        }
    }
    $out = [];
    foreach ($mine as $agentId => $macs) {
        $own = array_values(array_filter($macs, static fn(string $mac): bool => count($owners[$mac]) === 1));
        if ($own !== []) $out[$agentId] = array_slice($own, 0, MP_NETWORK_INVENTORY_MAX_COMPUTER_MACS);
    }
    return $out;
}

/** The "Seen by" labels, in the order the list shows them. @return list<string> */
function network_inventory_labels(): array
{
    return array_values(array_unique(MP_NETWORK_INVENTORY_SOURCES));
}

/**
 * Merge sightings into one row per device (rules in the file header). Pure.
 * With $seenBy (one of network_inventory_labels()), only the rows that source saw are listed. total is
 * how many rows are listed before the cap, all is how many there are without the filter, and counts
 * holds, for each "Seen by" label, how many of all the rows it saw.
 * @param list<array> $sightings
 * @return array{rows:list<array>,total:int,all:int,counts:array<string,int>}
 */
function network_inventory_merge(array $sightings, int $now, string $seenBy = ''): array
{
    $items = array_values(array_map('network_inventory_sighting',
        array_values(array_filter($sightings, static fn(mixed $s): bool => network_inventory_source($s) !== ''))));
    $count = count($items);
    $counts = array_fill_keys(network_inventory_labels(), 0);
    if ($count === 0) return ['rows' => [], 'total' => 0, 'all' => 0, 'counts' => $counts];
    /* A scan node keeps its matched computer only when network_inventory_scan_match() trusts the match. */
    $computers = [];
    foreach ($items as $item) {
        if ($item['source'] !== 'computer' || $item['agent_id'] === null) continue;
        $c = $computers[$item['agent_id']] ?? ['macs' => [], 'ip' => '', 'online' => false, 'site' => null];
        if ($item['mac'] !== '' && !in_array($item['mac'], $c['macs'], true)) $c['macs'][] = $item['mac'];
        if ($item['ip'] !== '') $c['ip'] = $item['ip'];
        $c['online'] = $c['online'] || $item['online'];
        if ($item['site'] !== null) $c['site'] = $item['site'];
        $computers[$item['agent_id']] = $c;
    }
    foreach ($items as $i => $item) {
        if ($item['source'] === 'scan' && $item['agent_id'] !== null && !network_inventory_scan_match($item, $computers[$item['agent_id']] ?? null)) $items[$i]['agent_id'] = null;
    }
    $parent = range(0, $count - 1);
    /* What each group (kept on its root) holds: a MAC, a Milepost computer, which sources, which known sites. */
    $meta = array_map(static fn(array $item): array => ['mac' => $item['mac'] !== '', 'agent' => $item['agent_id'] !== null,
        'sources' => [$item['source'] => true], 'sites' => $item['site'] !== null ? [$item['site'] => true] : []], $items);
    $find = static function (int $i) use (&$parent): int {
        while ($parent[$i] !== $i) { $parent[$i] = $parent[$parent[$i]]; $i = $parent[$i]; }
        return $i;
    };
    $union = static function (int $a, int $b) use (&$parent, &$meta, $find): void {
        $ra = $find($a); $rb = $find($b);
        if ($ra === $rb) return;
        $root = min($ra, $rb); $child = max($ra, $rb);
        $parent[$child] = $root;
        $meta[$root] = ['mac' => $meta[$root]['mac'] || $meta[$child]['mac'], 'agent' => $meta[$root]['agent'] || $meta[$child]['agent'],
            'sources' => $meta[$root]['sources'] + $meta[$child]['sources'], 'sites' => $meta[$root]['sites'] + $meta[$child]['sites']];
    };
    /* 1 and 2: the same record, and the same Milepost computer. */
    $byRef = []; $byAgent = [];
    foreach ($items as $i => $item) {
        if ($item['ref'] !== '') { $key = $item['source'] . "\0" . $item['ref']; if (isset($byRef[$key])) $union($byRef[$key], $i); else $byRef[$key] = $i; }
        if ($item['agent_id'] !== null) { if (isset($byAgent[$item['agent_id']])) $union($byAgent[$item['agent_id']], $i); else $byAgent[$item['agent_id']] = $i; }
    }
    /* 3: the same MAC, unless that would put two Milepost computers in one row. */
    $byMac = [];
    foreach ($items as $i => $item) {
        if ($item['mac'] === '') continue;
        if (!isset($byMac[$item['mac']])) { $byMac[$item['mac']] = $i; continue; }
        $ra = $find($byMac[$item['mac']]); $rb = $find($i);
        if ($ra !== $rb && !($meta[$ra]['agent'] && $meta[$rb]['agent'])) $union($ra, $rb);
    }
    /* 4: the same recent IPv4 address, only where nothing there says the rows are different devices. */
    $limit = MP_NETWORK_INVENTORY_IP_DAYS * 86400; $byIp = [];
    foreach ($items as $i => $item) {
        $age = network_inventory_age($item['seen_at'], $now);
        if ($item['ip'] !== '' && $age !== null && $age >= -300 && $age <= $limit) $byIp[$item['ip']][] = $i;
    }
    ksort($byIp, SORT_STRING);
    $different = static fn(array $x, array $y): bool => ($x['mac'] && $y['mac']) || ($x['agent'] && $y['agent'])
        || array_intersect_key($x['sources'], $y['sources']) !== []
        || ($x['sites'] !== [] && $y['sites'] !== [] && array_intersect_key($x['sites'], $y['sites']) === []);
    foreach ($byIp as $members) {
        $roots = array_values(array_unique(array_map($find, $members)));
        /* More groups than sources means two of them share a source: never one device. */
        if (count($roots) < 2 || count($roots) > count(MP_NETWORK_INVENTORY_SOURCES)) continue;
        foreach ($roots as $x => $rx) foreach (array_slice($roots, $x + 1) as $ry) if ($different($meta[$rx], $meta[$ry])) continue 3;
        foreach (array_slice($roots, 1) as $root) $union($roots[0], $root);
    }
    /* 5: one row per group. */
    $groups = [];
    foreach ($items as $i => $item) $groups[$find($i)][] = $item;
    $rows = [];
    foreach ($groups as $members) $rows[] = network_inventory_row($members);
    $order = array_flip(MP_NETWORK_INVENTORY_TYPES);
    $ipKey = static fn(array $row): string => isset($row['ips'][0]) ? (string)inet_pton($row['ips'][0]) : "\xff\xff\xff\xff\xff";
    /* By type, named rows first by name, then by address in number order. */
    $sortKey = static fn(array $row): array => [$order[$row['type']], $row['named'] ? 0 : 1, $row['named'] ? strtolower($row['name']) : '', $ipKey($row), $row['key']];
    usort($rows, static fn(array $a, array $b): int => $sortKey($a) <=> $sortKey($b));
    foreach ($rows as $row) foreach ($row['sources'] as $label) $counts[$label]++;
    $all = count($rows);
    if (isset($counts[$seenBy])) $rows = array_values(array_filter($rows, static fn(array $row): bool => in_array($seenBy, $row['sources'], true)));
    return ['rows' => array_slice($rows, 0, MP_NETWORK_INVENTORY_MAX_ROWS), 'total' => count($rows), 'all' => $all, 'counts' => $counts];
}

/**
 * One merged row from a group of sightings. A Milepost computer always names it and gives its status.
 * @return array{key:string,name:string,named:bool,type:string,ips:list<string>,macs:list<string>,online:bool,last_seen:?string,sources:list<string>,refs:array<string,list<string>>,details:array<string,string>}
 */
function network_inventory_row(array $members): array
{
    $name = '';
    foreach (array_keys(MP_NETWORK_INVENTORY_SOURCES) as $source) {
        $named = array_values(array_filter($members, static fn(array $m): bool => $m['source'] === $source && $m['name'] !== ''));
        usort($named, static fn(array $a, array $b): int => [$a['agent_id'] ?? PHP_INT_MAX, $a['ref']] <=> [$b['agent_id'] ?? PHP_INT_MAX, $b['ref']]);
        if ($named !== []) { $name = $named[0]['name']; break; }
    }
    $order = array_flip(MP_NETWORK_INVENTORY_TYPES); $type = 'unknown';
    foreach ($members as $m) if ($order[$m['kind']] < $order[$type]) $type = $m['kind'];
    /* Addresses and details: a computer's own first, then the most recently seen. */
    usort($members, static fn(array $a, array $b): int => [$a['source'] === 'computer' ? 0 : 1, $b['seen_at'] ?? '', $a['source'], $a['ref'], $a['ip'] === '' ? 1 : 0, $a['ip'], $a['mac']]
        <=> [$b['source'] === 'computer' ? 0 : 1, $a['seen_at'] ?? '', $b['source'], $b['ref'], $b['ip'] === '' ? 1 : 0, $b['ip'], $b['mac']]);
    $computers = array_values(array_filter($members, static fn(array $m): bool => $m['source'] === 'computer'));
    $ips = []; $macs = []; $labels = []; $refs = []; $details = []; $last = null;
    foreach ($members as $m) {
        if ($m['ip'] !== '' && !in_array($m['ip'], $ips, true)) $ips[] = $m['ip'];
        if ($m['mac'] !== '' && !in_array($m['mac'], $macs, true)) $macs[] = $m['mac'];
        $labels[MP_NETWORK_INVENTORY_SOURCES[$m['source']]] = true;
        if ($m['ref'] !== '' && !in_array($m['ref'], $refs[$m['source']] ?? [], true)) $refs[$m['source']][] = $m['ref'];
        foreach ($m['details'] as $key => $value) if (!isset($details[$key])) $details[$key] = $value;
    }
    /* A computer's own check-in is the row's status and its last seen; otherwise any source's. */
    $online = false;
    foreach ($computers !== [] ? $computers : $members as $m) {
        $online = $online || $m['online'];
        if ($m['seen_at'] !== null && ($last === null || $m['seen_at'] > $last)) $last = $m['seen_at'];
    }
    $sources = array_values(array_filter(array_values(array_unique(MP_NETWORK_INVENTORY_SOURCES)), static fn(string $l): bool => isset($labels[$l])));
    ksort($refs, SORT_STRING);
    $first = $members[0];
    return ['key' => $first['source'] . ':' . $first['ref'] . ':' . $first['mac'] . ':' . $first['ip'],
        'name' => $name !== '' ? $name : ($ips[0] ?? ($macs[0] ?? 'No name')), 'named' => $name !== '', 'type' => $type, 'ips' => $ips, 'macs' => $macs,
        'online' => $online, 'last_seen' => $last, 'sources' => $sources, 'refs' => $refs, 'details' => $details];
}

/**
 * The sightings in one saved UniFi snapshot of this client's connection: its network devices and its
 * connected clients, from the fields the snapshot already holds. Pure; malformed entries are skipped.
 * @return list<array>
 */
function network_inventory_unifi_sightings(mixed $snapshotJson, int $connectionId, mixed $lastSuccess, int $now, ?int $site = null): array
{
    if (!is_string($snapshotJson) || $snapshotJson === '' || $connectionId <= 0) return [];
    try { $snapshot = json_decode($snapshotJson, true, 16, JSON_THROW_ON_ERROR); } catch (Throwable $e) { return []; }
    if (!is_array($snapshot)) return [];
    $seen = network_inventory_time($lastSuccess); $age = network_inventory_age($seen, $now);
    $live = $age !== null && $age >= -300 && $age <= MP_NETWORK_INVENTORY_UNIFI_LIVE_SEC;
    $list = static fn(mixed $value): array => is_array($value) && array_is_list($value) ? array_slice($value, 0, MP_NETWORK_INVENTORY_SOURCE_LIMIT) : [];
    $out = [];
    foreach ($list($snapshot['devices'] ?? null) as $device) {
        if (!is_array($device) || !unifi_uuid($device['id'] ?? null)) continue;
        $features = is_array($device['features'] ?? null) ? $device['features'] : [];
        $kind = in_array('gateway', $features, true) ? 'router' : (in_array('switching', $features, true) ? 'switch'
            : (in_array('accessPoint', $features, true) ? 'access_point' : 'network_device'));
        $out[] = ['source' => 'unifi_device', 'ref' => $connectionId . ':' . strtolower((string)$device['id']), 'name' => $device['name'] ?? '',
            'mac' => $device['mac'] ?? '', 'ip' => $device['ip'] ?? '', 'seen_at' => $seen, 'online' => $live && ($device['state'] ?? '') === 'ONLINE',
            'kind' => $kind, 'site' => $site, 'details' => ['model' => $device['model'] ?? '', 'firmware' => $device['firmware'] ?? '',
                'update' => ($device['update_available'] ?? false) === true ? 'Firmware update available' : '']];
    }
    foreach ($list($snapshot['clients'] ?? null) as $client) {
        if (!is_array($client) || !unifi_uuid($client['id'] ?? null)) continue;
        $out[] = ['source' => 'unifi_client', 'ref' => $connectionId . ':' . strtolower((string)$client['id']), 'name' => $client['name'] ?? '',
            'mac' => $client['mac'] ?? '', 'ip' => $client['ip'] ?? '', 'seen_at' => $seen, 'online' => $live, 'kind' => 'unknown',
            'site' => $site, 'details' => ['connection' => $client['type'] ?? '']];
    }
    return $out;
}
