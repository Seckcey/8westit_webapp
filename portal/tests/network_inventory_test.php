<?php
/**
 * Pure tests for the one-device-list merge (network_inventory_merge.php). No database, no config.
 *
 *   php portal/tests/network_inventory_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../lib/network_inventory_merge.php';

$pass = 0; $fail = 0;
function ni_t(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}

const NI_FRESH = '2026-11-14 11:50:00';
const NI_OLDER = '2026-11-10 08:00:00';   // four days: still recent enough to link by IP
const NI_STALE = '2026-11-01 00:00:00';   // thirteen days: too old to link by IP
$now = (new DateTimeImmutable('2026-11-14 12:00:00', new DateTimeZone('UTC')))->getTimestamp();

function ni_computer(int $id, string $ip, string $name, string $seen = NI_FRESH, bool $online = true): array
{ return ['source' => 'computer', 'ref' => (string)$id, 'name' => $name, 'ip' => $ip, 'seen_at' => $seen, 'online' => $online, 'kind' => 'computer', 'agent_id' => $id]; }
function ni_nic(int $id, string $name, string $mac, string $seen = NI_FRESH, bool $online = true): array
{ return ['source' => 'computer', 'ref' => (string)$id, 'name' => $name, 'mac' => $mac, 'seen_at' => $seen, 'online' => $online, 'kind' => 'computer', 'agent_id' => $id]; }
function ni_scan(int $id, string $ip, string $mac = '', string $name = '', string $seen = NI_FRESH, ?int $agent = null, bool $online = true, string $kind = 'unknown'): array
{ return ['source' => 'scan', 'ref' => (string)$id, 'name' => $name, 'mac' => $mac, 'ip' => $ip, 'seen_at' => $seen, 'online' => $online, 'kind' => $kind, 'agent_id' => $agent,
    'details' => ['os_guess' => '', 'open_ports' => '445,3389']]; }
function ni_snmp(int $id, string $ip, string $mac = '', string $name = '', string $seen = NI_FRESH, bool $online = true): array
{ return ['source' => 'snmp', 'ref' => (string)$id, 'name' => $name, 'mac' => $mac, 'ip' => $ip, 'seen_at' => $seen, 'online' => $online, 'kind' => 'network_device',
    'details' => ['vendor' => 'Ubiquiti', 'model' => 'USW-24']]; }
function ni_uclient(string $ref, string $ip, string $mac = '', string $name = '', string $seen = NI_FRESH, bool $online = true): array
{ return ['source' => 'unifi_client', 'ref' => $ref, 'name' => $name, 'mac' => $mac, 'ip' => $ip, 'seen_at' => $seen, 'online' => $online, 'kind' => 'unknown',
    'details' => ['connection' => 'WIRELESS']]; }
/** The one row holding a source's record, or null; and whether no other row holds it too. */
function ni_row(array $result, string $source, string $ref): ?array
{
    $found = array_values(array_filter($result['rows'], static fn(array $r): bool => in_array($ref, $r['refs'][$source] ?? [], true)));
    return count($found) === 1 ? $found[0] : null;
}
function ni_same(array $result, array $pairs): bool
{
    $first = ni_row($result, $pairs[0][0], $pairs[0][1]);
    if ($first === null) return false;
    foreach ($pairs as [$source, $ref]) if (ni_row($result, $source, $ref) !== $first) return false;
    return true;
}

/* 1. Addresses. */
ni_t('MACs are lower case with colons, from colons, dashes or bare hex',
    network_inventory_mac('AA:BB:CC:00:00:01') === 'aa:bb:cc:00:00:01' && network_inventory_mac('aa-bb-cc-00-00-01') === 'aa:bb:cc:00:00:01'
    && network_inventory_mac('AABBCC000001') === 'aa:bb:cc:00:00:01' && network_inventory_mac(' aa:bb:cc:00:00:01 ') === 'aa:bb:cc:00:00:01');
ni_t('all-zero, broadcast, multicast, mixed separators, short and non-string MACs are no one\'s',
    network_inventory_mac('00:00:00:00:00:00') === '' && network_inventory_mac('ff:ff:ff:ff:ff:ff') === '' && network_inventory_mac('01:00:5e:00:00:fb') === ''
    && network_inventory_mac('33:33:00:00:00:01') === '' && network_inventory_mac('aa:bb-cc:00:00:01') === '' && network_inventory_mac('aa:bb:cc:00:00') === ''
    && network_inventory_mac('zz:bb:cc:00:00:01') === '' && network_inventory_mac(null) === '' && network_inventory_mac(12) === '');
ni_t('a locally administered (private Wi-Fi) MAC is still a device\'s own', network_inventory_mac('02:11:22:33:44:55') === '02:11:22:33:44:55'
    && network_inventory_mac('da:a1:19:00:00:01') === 'da:a1:19:00:00:01');
ni_t('only IPv4 addresses count, trimmed', network_inventory_ip(' 10.0.0.5 ') === '10.0.0.5' && network_inventory_ip('::1') === ''
    && network_inventory_ip('999.1.1.1') === '' && network_inventory_ip('10.0.0.0/24') === '' && network_inventory_ip(['10.0.0.5']) === '');
ni_t('device text loses control, bidi and zero-width characters, collapses spaces and is cut with an ellipsis',
    network_inventory_text("printer\u{202E}x") === 'printer x' && network_inventory_text("a\u{200B}b\tc\n") === 'a b c'
    && mb_check_encoding($scrubbed = network_inventory_text("bad\xC3("), 'UTF-8') && str_starts_with($scrubbed, 'bad') && str_ends_with($scrubbed, '(')
    && network_inventory_text(str_repeat('n', 200)) === str_repeat('n', 159) . '…'
    && network_inventory_text(42) === '42' && network_inventory_text(['x']) === ''
    && network_inventory_merge([ni_scan(1, '10.0.0.5', '', "evil\u{202E}name")], 0)['rows'][0]['name'] === 'evil name');
ni_t('saved times must be exact UTC datetimes', network_inventory_time('2026-11-14 11:50:00') === '2026-11-14 11:50:00'
    && network_inventory_time('2026-11-14T11:50:00Z') === null && network_inventory_time('2026-02-30 00:00:00') === null && network_inventory_time(null) === null
    && network_inventory_age(NI_FRESH, $now) === 600 && network_inventory_age('nope', $now) === null);

/* 2. MAC first. */
$r = network_inventory_merge([ni_scan(1, '10.0.0.20', 'AA:BB:CC:00:00:01', 'printer'), ni_uclient('9:a', '10.0.4.20', 'aa:bb:cc:00:00:01', 'Office printer')], $now);
ni_t('the same MAC is one device, with both addresses and both sources', $r['total'] === 1 && ni_same($r, [['scan', '1'], ['unifi_client', '9:a']])
    && $r['rows'][0]['macs'] === ['aa:bb:cc:00:00:01'] && $r['rows'][0]['sources'] === ['UniFi', 'Scan'] && $r['rows'][0]['name'] === 'Office printer');
$r = network_inventory_merge([ni_scan(1, '10.0.0.20', 'aa:bb:cc:00:00:01'), ni_uclient('9:a', '10.0.0.20', 'aa:bb:cc:00:00:02')], $now);
ni_t('two different MACs never merge, even at the same recent address', $r['total'] === 2);

/* 3. Then the IP rule. */
$r = network_inventory_merge([ni_snmp(5, '10.0.0.2', '', 'core-switch'), ni_scan(1, '10.0.0.2', 'aa:bb:cc:00:00:03', 'switch.lan')], $now);
ni_t('a row with no MAC joins the one MAC at its recent address; SNMP names it and gives the type', $r['total'] === 1
    && ni_same($r, [['snmp', '5'], ['scan', '1']]) && $r['rows'][0]['name'] === 'core-switch' && $r['rows'][0]['type'] === 'network_device'
    && $r['rows'][0]['details']['vendor'] === 'Ubiquiti' && $r['rows'][0]['details']['open_ports'] === '445,3389'
    && !array_key_exists('os_guess', $r['rows'][0]['details']));
$r = network_inventory_merge([ni_snmp(5, '10.0.0.2', '', 'core-switch', NI_OLDER), ni_scan(1, '10.0.0.2', 'aa:bb:cc:00:00:03')], $now);
ni_t('four days old still links by address', $r['total'] === 1);
$r = network_inventory_merge([ni_snmp(5, '10.0.0.2', '', 'core-switch', NI_STALE), ni_scan(1, '10.0.0.2', 'aa:bb:cc:00:00:03')], $now);
ni_t('an address seen more than seven days ago links nothing', $r['total'] === 2);
$r = network_inventory_merge([ni_snmp(5, '10.0.0.2', '', 'core-switch'), ni_scan(1, '10.0.0.2', 'aa:bb:cc:00:00:03', '', NI_STALE)], $now);
ni_t('both sightings must be recent, not just one', $r['total'] === 2);
$r = network_inventory_merge([ni_snmp(5, '10.0.0.2'), ni_scan(1, '10.0.0.2', 'aa:bb:cc:00:00:03'), ni_uclient('9:b', '10.0.0.2', 'aa:bb:cc:00:00:04')], $now);
ni_t('an address two MACs share joins nothing, the MAC-less row included', $r['total'] === 3);
$r = network_inventory_merge([ni_snmp(5, '10.0.0.2', '', 'switch'), ni_uclient('9:b', '10.0.0.2', '', 'switch?'), ni_scan(1, '10.0.0.2', 'aa:bb:cc:00:00:03')], $now);
ni_t('rows from different sources at one address with one MAC between them are one device', $r['total'] === 1
    && $r['rows'][0]['sources'] === ['SNMP', 'UniFi', 'Scan']);
$r = network_inventory_merge([ni_snmp(5, '192.168.1.1', '', 'office-a-router'), ni_snmp(6, '192.168.1.1', '', 'office-b-router')], $now);
ni_t('two SNMP records at one address (two offices) never merge', $r['total'] === 2);
$r = network_inventory_merge([ni_computer(1, '192.168.1.10', 'OFFICE-A-PC'), ni_computer(2, '192.168.1.10', 'OFFICE-B-PC'), ni_scan(3, '192.168.1.10')], $now);
ni_t('two Milepost computers at one address never merge, and the scan row there stays on its own', $r['total'] === 3);
$r = network_inventory_merge([ni_snmp(5, '10.0.0.7', '', 'nas', '2026-11-14 12:04:00'), ni_scan(1, '10.0.0.7', 'aa:bb:cc:00:00:05')], $now);
ni_t('a clock up to five minutes ahead still counts as recent', $r['total'] === 1);
$r = network_inventory_merge([ni_snmp(5, '10.0.0.7', '', 'nas', '2026-11-14 12:10:00'), ni_scan(1, '10.0.0.7', 'aa:bb:cc:00:00:05')], $now);
ni_t('a time further in the future does not', $r['total'] === 2);

/* 4. Milepost computers. */
$r = network_inventory_merge([ni_computer(7, '10.0.0.30', 'FRONT-DESK', NI_OLDER, false),
    ni_scan(11, '10.0.0.30', 'aa:bb:cc:00:00:07', 'front-desk.local', NI_FRESH, 7, true, 'computer_guess'),
    ni_uclient('9:c', '10.0.0.30', 'aa:bb:cc:00:00:07', 'Reception laptop')], $now);
$row = $r['rows'][0] ?? [];
ni_t('a Milepost computer names its row, and nothing from a scan or UniFi renames it', $r['total'] === 1 && $row['name'] === 'FRONT-DESK'
    && $row['type'] === 'computer' && $row['sources'] === ['Milepost', 'UniFi', 'Scan'] && $row['refs']['computer'] === ['7']);
ni_t('a computer\'s own status and last check-in are the row\'s, even when a scan or UniFi saw it online since', $row['online'] === false && $row['last_seen'] === NI_OLDER);
$r = network_inventory_merge([ni_snmp(5, '10.0.0.2', 'aa:bb:cc:00:00:03', 'sw', NI_OLDER, false), ni_scan(1, '10.0.0.2', 'aa:bb:cc:00:00:03', '', NI_FRESH, null, true)], $now);
ni_t('a row with no computer is online and last seen by whichever source saw it last', $r['rows'][0]['online'] === true && $r['rows'][0]['last_seen'] === NI_FRESH);
$r = network_inventory_merge([ni_computer(8, '10.0.0.31', 'LAPTOP-8'), ni_nic(8, 'LAPTOP-8', 'aa:bb:cc:00:00:08'),
    ni_uclient('9:d', '10.0.4.77', 'aa:bb:cc:00:00:08', 'Phone hotspot name')], $now);
ni_t('a computer\'s adapter MAC links its Wi-Fi sighting at another address', $r['total'] === 1 && $r['rows'][0]['ips'] === ['10.0.0.31', '10.0.4.77']
    && $r['rows'][0]['name'] === 'LAPTOP-8' && $r['rows'][0]['refs']['computer'] === ['8']);
$r = network_inventory_merge([ni_nic(1, 'PC-1', 'aa:bb:cc:00:00:09'), ni_nic(2, 'PC-2', 'aa:bb:cc:00:00:09')], $now);
ni_t('a MAC never puts two Milepost computers in one row', $r['total'] === 2);
$r = network_inventory_merge([ni_computer(3, '10.0.0.40', 'PC-3'), ni_nic(3, 'PC-3', 'aa:bb:cc:00:00:0a'), ni_nic(3, 'PC-3', 'aa:bb:cc:00:00:0c'),
    ni_scan(12, '10.0.0.41', 'aa:bb:cc:00:00:0a', '', NI_FRESH, 3), ni_scan(13, '10.0.0.42', 'aa:bb:cc:00:00:0c', '', NI_FRESH, 3)], $now);
ni_t('scan nodes matched to the same computer by its own adapter MACs (wired and wireless) are that computer', $r['total'] === 1
    && count($r['rows'][0]['macs']) === 2 && $r['rows'][0]['refs']['scan'] === ['12', '13']);
$r = network_inventory_merge([ni_computer(7, '10.0.0.30', 'LAPTOP-7', NI_OLDER, false), ni_nic(7, 'LAPTOP-7', 'aa:bb:cc:00:00:07', NI_OLDER, false),
    ni_scan(11, '10.0.0.30', 'aa:bb:cc:00:00:99', 'phone', NI_FRESH, 7)], $now);
ni_t('a scan node the LAN scan matched by an old address, with a different MAC, stays its own row (two MACs never merge)', $r['total'] === 2
    && ni_row($r, 'scan', '11')['refs'] === ['scan' => ['11']] && ni_row($r, 'computer', '7')['macs'] === ['aa:bb:cc:00:00:07']);
$r = network_inventory_merge([ni_computer(4, '10.0.0.44', 'PC-4', NI_OLDER, false), ni_scan(14, '10.0.0.45', '', 'other', NI_FRESH, 4)], $now);
ni_t('with no known adapter MAC, a match counts only at the computer\'s current address while it is online', $r['total'] === 2
    && network_inventory_merge([ni_computer(4, '10.0.0.44', 'PC-4'), ni_scan(14, '10.0.0.44', '', '', NI_FRESH, 4)], $now)['total'] === 1);
$node = ['mac' => '', 'ip' => '10.0.0.44', 'site' => null]; $pc = ['macs' => [], 'ip' => '10.0.0.44', 'online' => true, 'site' => null];
ni_t('the scan-match rule: a MAC must be the computer\'s own; no MAC means its current address while it is online; never across known sites; never another client\'s',
    network_inventory_scan_match(['mac' => 'aa:bb:cc:00:00:0a', 'ip' => '', 'site' => null], ['macs' => ['aa:bb:cc:00:00:0a'], 'ip' => '', 'online' => false, 'site' => null])
    && !network_inventory_scan_match(['mac' => '', 'ip' => '10.9.9.9', 'site' => null], ['macs' => ['aa:bb:cc:00:00:0a'], 'ip' => '10.0.0.1', 'online' => false, 'site' => null])
    && !network_inventory_scan_match(['mac' => '', 'ip' => '10.0.0.1', 'site' => null], ['macs' => ['aa:bb:cc:00:00:0a'], 'ip' => '10.0.0.1', 'online' => false, 'site' => null])
    && network_inventory_scan_match(['mac' => '', 'ip' => '10.0.0.1', 'site' => null], ['macs' => ['aa:bb:cc:00:00:0a'], 'ip' => '10.0.0.1', 'online' => true, 'site' => null])
    && !network_inventory_scan_match(['mac' => 'aa:bb:cc:00:00:0b', 'ip' => '', 'site' => null], ['macs' => ['aa:bb:cc:00:00:0a'], 'ip' => '', 'online' => true, 'site' => null])
    && network_inventory_scan_match($node, $pc) && !network_inventory_scan_match(['mac' => 'aa:bb:cc:00:00:0b'] + $node, $pc)
    && !network_inventory_scan_match($node, ['online' => false] + $pc) && !network_inventory_scan_match(['ip' => '10.0.0.45'] + $node, $pc)
    && !network_inventory_scan_match(['site' => 2] + $node, ['site' => 1] + $pc) && network_inventory_scan_match(['site' => 1] + $node, ['site' => 1] + $pc)
    && network_inventory_scan_match(['site' => 2] + $node, $pc) && !network_inventory_scan_match($node, null));
$r = network_inventory_merge([ni_computer(7, '10.0.0.31', 'LAPTOP-7', NI_OLDER, false), ni_nic(7, 'LAPTOP-7', 'aa:bb:cc:00:00:07', NI_OLDER, false),
    ni_scan(16, '10.0.0.30', '', 'no-mac', NI_FRESH, 7)], $now);
ni_t('a scan node with no MAC, matched to a computer with known MACs at an old address, stays its own row', $r['total'] === 2
    && ni_row($r, 'scan', '16')['refs'] === ['scan' => ['16']]
    && network_inventory_merge([ni_computer(7, '10.0.0.31', 'LAPTOP-7'), ni_nic(7, 'LAPTOP-7', 'aa:bb:cc:00:00:07'), ni_scan(16, '10.0.0.31', '', '', NI_FRESH, 7)], $now)['total'] === 1);
$r = network_inventory_merge([ni_computer(5, '10.0.0.10', 'OFFICE-A-PC') + ['site' => 1], ni_scan(15, '10.0.0.10', '', 'office-b-host', NI_FRESH, 5) + ['site' => 2]], $now);
ni_t('a scan node matched to a computer at another known site is not that computer, and the address does not join them', $r['total'] === 2);
ni_t('adapter MACs that two computers report belong to neither; junk is skipped; at most 16 each',
    network_inventory_computer_macs([1 => [['mac' => 'AA:BB:CC:00:01:01'], ['mac' => 'aa:bb:cc:00:01:02'], 'junk', ['mac' => '00:00:00:00:00:00']],
        2 => [['mac' => 'aa-bb-cc-00-01-02'], ['mac' => 'aa:bb:cc:00:01:03'], ['mac' => 'aa:bb:cc:00:01:03']], 'x' => [['mac' => 'aa:bb:cc:00:01:04']],
        3 => 'not a list']) === [1 => ['aa:bb:cc:00:01:01'], 2 => ['aa:bb:cc:00:01:03']]
    && count(network_inventory_computer_macs([4 => array_map(static fn(int $i): array => ['mac' => sprintf('aa:bb:cc:00:02:%02x', $i)], range(1, 40))])[4]) === 16);
$officeA = ['source' => 'unifi_device', 'ref' => '1:gw', 'name' => 'Office A gateway', 'mac' => 'aa:bb:cc:00:10:01', 'ip' => '192.168.1.1', 'seen_at' => NI_FRESH,
    'online' => true, 'kind' => 'router', 'site' => 1];
$r = network_inventory_merge([$officeA, ni_snmp(6, '192.168.1.1', '', 'office-b-router') + ['site' => 2]], $now);
ni_t('two offices, different sources, the same 192.168.1.1, one without a MAC: two rows', $r['total'] === 2);
ni_t('the same address at the same site, or where a site is unknown, still joins',
    network_inventory_merge([$officeA, ni_snmp(6, '192.168.1.1', '', 'gw') + ['site' => 1]], $now)['total'] === 1
    && network_inventory_merge([$officeA, ni_snmp(6, '192.168.1.1', '', 'gw')], $now)['total'] === 1);
$r = network_inventory_merge([ni_nic(9, 'ROAMING-LAPTOP', 'aa:bb:cc:00:00:19') + ['site' => 1], ni_uclient('2:x', '192.168.4.9', 'aa:bb:cc:00:00:19', 'laptop') + ['site' => 2]], $now);
ni_t('the same MAC is one device even at two sites (a laptop that moves between offices)', $r['total'] === 1);
ni_t('only a computer or a scan node carries a computer id', network_inventory_sighting(['source' => 'snmp', 'agent_id' => 3])['agent_id'] === null
    && network_inventory_sighting(['source' => 'unifi_client', 'agent_id' => 3, 'site' => 0])['site'] === null && network_inventory_sighting(['source' => 'scan', 'agent_id' => 3])['agent_id'] === 3);

/* 5. Names, order, cap, counts. */
$r = network_inventory_merge([ni_scan(21, '10.0.0.10'), ni_scan(22, '10.0.0.9'), ni_scan(23, '', 'aa:bb:cc:00:00:0e'), ni_scan(24, '', ''),
    ni_scan(25, '10.0.0.3', '', 'zeta'), ni_scan(26, '10.0.0.4', '', 'Alpha'), ni_scan(27, '10.0.0.1', '', 'gw', NI_FRESH, null, true, 'router'),
    ni_computer(28, '10.0.0.50', 'WORKSTATION')], $now);
ni_t('an unnamed row shows its address, then its MAC, then "No name"', ni_row($r, 'scan', '21')['name'] === '10.0.0.10' && ni_row($r, 'scan', '21')['named'] === false
    && ni_row($r, 'scan', '23')['name'] === 'aa:bb:cc:00:00:0e' && ni_row($r, 'scan', '24')['name'] === 'No name');
ni_t('rows sort by type, named first, by name, then by address in number order',
    array_column($r['rows'], 'name') === ['WORKSTATION', 'gw', 'Alpha', 'zeta', '10.0.0.9', '10.0.0.10', 'aa:bb:cc:00:00:0e', 'No name']);
$many = [];
for ($i = 1; $i <= 1005; $i++) $many[] = ni_scan($i, sprintf('10.%d.%d.%d', intdiv($i, 65536), intdiv($i, 256) % 256, $i % 256));
$r = network_inventory_merge($many, $now);
ni_t('the list keeps the first 1,000 rows and says how many there are', count($r['rows']) === 1000 && $r['total'] === 1005 && $r['all'] === 1005
    && $r['counts'] === ['Milepost' => 0, 'SNMP' => 0, 'UniFi' => 0, 'Scan' => 1005]);
$r = network_inventory_merge([ni_scan(1, '10.0.0.20', 'aa:bb:cc:00:00:01'), ni_uclient('9:a', '', 'aa:bb:cc:00:00:01'), ni_snmp(5, '10.0.0.2'),
    ['source' => 'westy', 'ref' => '1', 'ip' => '10.0.0.99'], 'not a sighting'], $now);
ni_t('counts are per row (one row seen by two sources counts once for each), and unknown sources are dropped',
    $r['total'] === 2 && $r['counts'] === ['Milepost' => 0, 'SNMP' => 1, 'UniFi' => 1, 'Scan' => 1]);
$mixedSources = [ni_scan(1, '10.0.0.20', 'aa:bb:cc:00:00:01'), ni_uclient('9:a', '', 'aa:bb:cc:00:00:01'), ni_snmp(5, '10.0.0.2'), ni_computer(6, '10.0.0.6', 'PC-6')];
$bySnmp = network_inventory_merge($mixedSources, $now, 'SNMP'); $byUnifi = network_inventory_merge($mixedSources, $now, 'UniFi');
ni_t('a source filter lists only the rows that source saw, and keeps every count and the full number',
    $bySnmp['total'] === 1 && $bySnmp['all'] === 3 && ni_row($bySnmp, 'snmp', '5') !== null && $byUnifi['total'] === 1 && ni_row($byUnifi, 'scan', '1') !== null
    && $bySnmp['counts'] === ['Milepost' => 1, 'SNMP' => 1, 'UniFi' => 1, 'Scan' => 1] && network_inventory_merge($mixedSources, $now, 'westy')['total'] === 3
    && network_inventory_labels() === ['Milepost', 'SNMP', 'UniFi', 'Scan']);
ni_t('an empty client has an empty list', network_inventory_merge([], $now) === ['rows' => [], 'total' => 0, 'all' => 0,
    'counts' => ['Milepost' => 0, 'SNMP' => 0, 'UniFi' => 0, 'Scan' => 0]]);

/* 6. The result does not depend on the order sightings arrive in. */
$mixed = [ni_snmp(5, '10.0.0.2', '', 'sw'), ni_uclient('9:b', '10.0.0.2', '', 'sw?'), ni_scan(1, '10.0.0.2', 'aa:bb:cc:00:00:03'),
    ni_scan(2, '10.0.0.3', 'aa:bb:cc:00:00:04'), ni_uclient('9:e', '10.0.0.3', 'aa:bb:cc:00:00:05'), ni_snmp(6, '10.0.0.3'),
    ni_computer(7, '10.0.0.30', 'FRONT-DESK'), ni_nic(7, 'FRONT-DESK', 'aa:bb:cc:00:00:07'), ni_uclient('9:c', '10.0.4.30', 'aa:bb:cc:00:00:07', 'x'),
    ni_computer(8, '192.168.1.10', 'A'), ni_computer(9, '192.168.1.10', 'B'), ni_snmp(10, '10.0.0.8', '', 'old', NI_STALE), ni_scan(14, '10.0.0.8', 'aa:bb:cc:00:00:06')];
$expected = network_inventory_merge($mixed, $now); $stable = true;
mt_srand(20261114);
for ($k = 0; $k < 12; $k++) { $copy = $mixed; shuffle($copy); if (network_inventory_merge($copy, $now) !== $expected) $stable = false; }
ni_t('shuffling the sightings never changes the list', $stable && $expected['total'] === 9);

/* 7. Saved UniFi snapshots. */
$uuid = static fn(int $n): string => sprintf('0a000000-0000-4000-8000-%012d', $n);
$snapshot = json_encode(['version' => 1, 'devices' => [
    ['id' => strtoupper($uuid(1)), 'name' => 'Gateway', 'model' => 'UCG-Ultra', 'state' => 'ONLINE', 'ip' => '10.0.0.1', 'mac' => 'aa:bb:cc:00:10:01',
        'firmware' => '4.1.13', 'update_available' => true, 'features' => ['gateway', 'switching']],
    ['id' => $uuid(2), 'name' => 'Switch', 'state' => 'ONLINE', 'ip' => '10.0.0.2', 'mac' => 'aa:bb:cc:00:10:02', 'update_available' => false, 'features' => ['switching']],
    ['id' => $uuid(3), 'name' => 'AP', 'state' => 'OFFLINE', 'ip' => '10.0.0.3', 'mac' => 'aa:bb:cc:00:10:03', 'features' => ['accessPoint']],
    ['id' => $uuid(4), 'name' => 'Other', 'state' => 'ONLINE', 'features' => []],
    ['id' => 'not-a-uuid', 'name' => 'Skipped'], 'junk'],
    'clients' => [['id' => $uuid(5), 'name' => 'Phone', 'type' => 'WIRELESS', 'ip' => '10.0.4.9', 'mac' => 'aa:bb:cc:00:10:05'], ['id' => 7]]]);
$live = network_inventory_unifi_sightings($snapshot, 3, '2026-11-14 11:55:00', $now);
$byRef = array_column($live, null, 'ref');
ni_t('a snapshot gives each network device a type from its features, and skips malformed entries', count($live) === 5
    && $byRef['3:' . $uuid(1)]['kind'] === 'router' && $byRef['3:' . $uuid(2)]['kind'] === 'switch' && $byRef['3:' . $uuid(3)]['kind'] === 'access_point'
    && $byRef['3:' . $uuid(4)]['kind'] === 'network_device' && $byRef['3:' . $uuid(5)]['source'] === 'unifi_client');
ni_t('a fresh snapshot shows ONLINE devices and its clients online, and the firmware update in words',
    $byRef['3:' . $uuid(1)]['online'] === true && $byRef['3:' . $uuid(3)]['online'] === false && $byRef['3:' . $uuid(5)]['online'] === true
    && $byRef['3:' . $uuid(1)]['details']['update'] === 'Firmware update available' && $byRef['3:' . $uuid(2)]['details']['update'] === ''
    && $byRef['3:' . $uuid(1)]['seen_at'] === '2026-11-14 11:55:00');
$old = network_inventory_unifi_sightings($snapshot, 3, '2026-11-14 11:30:00', $now);
ni_t('a snapshot older than 15 minutes shows nothing online, but still lists every device', count($old) === 5
    && array_filter($old, static fn(array $s): bool => $s['online']) === []);
ni_t('a broken or empty snapshot gives nothing', network_inventory_unifi_sightings('{', 3, NI_FRESH, $now) === []
    && network_inventory_unifi_sightings(null, 3, NI_FRESH, $now) === [] && network_inventory_unifi_sightings('{"devices":{"a":1}}', 3, NI_FRESH, $now) === []
    && network_inventory_unifi_sightings($snapshot, 0, NI_FRESH, $now) === []);
$r = network_inventory_merge(array_merge($live, [ni_scan(1, '10.0.0.1', 'AA:BB:CC:00:10:01', 'gateway.lan', NI_FRESH, null, true, 'router')]), $now);
ni_t('a UniFi gateway and the scan\'s gateway node are one router named by UniFi', ni_same($r, [['unifi_device', '3:' . $uuid(1)], ['scan', '1']])
    && ni_row($r, 'scan', '1')['name'] === 'Gateway' && ni_row($r, 'scan', '1')['type'] === 'router'
    && ni_row($r, 'scan', '1')['details']['model'] === 'UCG-Ultra');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
