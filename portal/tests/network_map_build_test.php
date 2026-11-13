<?php
/**
 * Pure tests for the automatic network map builder (network_map_build.php). No database: the SNMP
 * diagram model comes from the real snmp_topology_build(), and every other source is a fixture in the
 * shape network_map_sources.php reads.
 *
 *   php portal/tests/network_map_build_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fixture = sys_get_temp_dir() . '/mp-network-map-' . bin2hex(random_bytes(6));
if (!mkdir($fixture . '/lib', 0700, true)) { fwrite(STDERR, "fixture mkdir failed\n"); exit(2); }
register_shutdown_function(static function () use ($fixture): void {
    foreach (glob($fixture . '/lib/*') ?: [] as $file) @unlink($file);
    @rmdir($fixture . '/lib'); @rmdir($fixture);
});
file_put_contents($fixture . '/lib/bootstrap.php', "<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
$portal = dirname(__DIR__);
foreach (['snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php',
    'snmp_health_assignment.php','snmp_interface_history.php','snmp_network_rules.php','snmp_interfaces.php',
    'snmp_lldp_topology.php','snmp_client_secrets.php','snmp_network_topology.php','network_map_types.php','network_map_build.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $fixture . '/lib/' . $file)) { fwrite(STDERR, "fixture copy failed\n"); exit(2); }
}
require $fixture . '/lib/network_map_build.php';

$pass = 0; $fail = 0;
function nm_t(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}

$now = new DateTimeImmutable('2026-11-12T18:00:00Z');
$nowTs = $now->getTimestamp();
$fresh = '2026-11-12 17:58:00';
$uuid = static fn(int $n): string => sprintf('0a000000-0000-4000-8000-%012d', $n);
function nm_device(int $id, string $name, string $status = 'discovered', string $ip = ''): array
{
    return ['id' => $id, 'sys_name' => $name, 'model' => 'USW-Pro-24', 'vendor' => 'Ubiquiti', 'device_status' => $status,
        'ip_address' => $ip !== '' ? $ip : '10.30.1.' . $id, 'site_name' => 'Studio'];
}
function nm_run(string $status, array $neighbors = [], string $failure = ''): array
{
    return ['run_id' => 1, 'run_status' => $status, 'failure_code' => $failure, 'neighbor_count' => count($neighbors),
        'observed_at' => $status === 'completed' ? '2026-11-12 17:40:00' : null, 'finished_at' => '2026-11-12 17:40:05',
        'local_chassis_subtype' => $status === 'completed' ? 4 : null, 'neighbors' => $neighbors];
}
function nm_neighbor(array $replace = []): array
{
    return array_replace([
        'local_port_num' => 1, 'local_port_id_subtype' => 5, 'local_port_id_hex' => bin2hex('Port 1'),
        'local_port_desc' => 'Port 1', 'remote_chassis_id_subtype' => 4, 'remote_chassis_id_hex' => '74acb9000002',
        'remote_port_id_subtype' => 5, 'remote_port_id_hex' => bin2hex('eth0'), 'remote_port_desc' => 'eth0',
        'remote_system_name' => 'lrk-ap-studio', 'remote_system_desc' => 'Ubiquiti U7-Pro',
        'remote_capabilities_supported' => '14', 'remote_capabilities_enabled' => '14',
        'is_present' => 1, 'last_seen_at' => '2026-11-12 17:40:00', 'resolved_device_id' => null, 'resolved_if_index' => null,
    ], $replace);
}
$noInterfaces = ['schema_available' => false, 'history_schema_available' => false, 'devices' => []];
$snmp = static fn(array $devices, array $runs, array $collecting = []): array =>
    snmp_topology_build($devices, ['schema_available' => true, 'devices' => $runs], $noInterfaces, $collecting, $now);
$udev = static fn(int $n, string $name, array $features, string $mac, string $uplink = '', string $ip = ''): array => [
    'id' => $uuid($n), 'name' => $name, 'model' => 'UniFi ' . $n, 'state' => 'ONLINE', 'ip' => $ip, 'mac' => $mac,
    'firmware' => '', 'update_available' => false, 'features' => $features, 'uplink_id' => $uplink];
$unifi = static fn(array $devices, array $clients = [], string $status = 'ok', ?string $observed = '2026-11-12 17:58:00', ?string $success = '2026-11-12 17:58:00'): array => [
    'connection_id' => 1, 'last_success_at' => $success,
    'snapshot' => ['version' => 2, 'devices' => $devices, 'clients' => $clients,
        'uplinks' => ['status' => $status, 'observed_at' => $status === 'ok' ? $observed : null, 'refresh_failure' => '']]];
$agent = static fn(int $id, string $name, array $nics = [], string $localIp = '', string $os = 'Microsoft Windows 11 Pro'): array => [
    'id' => $id, 'hostname' => $name, 'display_name' => '', 'os_name' => $os, 'local_ip' => $localIp, 'last_seen_at' => $fresh, 'network' => $nics];
$lan = static fn(int $id, string $ip, string $mac = '', array $replace = []): array => array_replace([
    'id' => $id, 'ip' => $ip, 'mac' => $mac, 'hostname' => 'host-' . $id, 'is_online' => 1, 'is_gateway' => 0,
    'matched_agent_id' => null, 'last_seen_at' => '2026-11-12 17:30:00'], $replace);
$in = static fn(array $replace = []): array => array_replace(['now' => $nowTs, 'snmp' => null, 'snmp_identity' => [], 'unifi' => [],
    'agents' => [], 'lan' => [], 'lan_fresh_sec' => 3 * 6 * 3600, 'presence' => [], 'previous' => null], $replace);
$nodeOf = static function (array $map, string $key): ?array { foreach ($map['nodes'] as $n) if ($n['key'] === $key) return $n; return null; };
$nodeWith = static function (array $map, string $alias): ?array { foreach ($map['nodes'] as $n) if (in_array($alias, $n['aliases'], true)) return $n; return null; };
$linksOf = static function (array $map, string $a, string $b): array {
    return array_values(array_filter($map['links'], static fn(array $l): bool => ($l['from'] === $a && $l['to'] === $b) || ($l['from'] === $b && $l['to'] === $a)));
};
$portAt = static fn(array $link, string $key): string => $link['from'] === $key ? $link['from_port'] : $link['to_port'];

// ── normalisers ──
nm_t('MACs normalise to lower-case colon form from any separator',
    network_map_mac('AA-BB-CC-DD-EE-F0') === 'aa:bb:cc:dd:ee:f0' && network_map_mac('aabb.ccdd.eef0') === 'aa:bb:cc:dd:ee:f0');
foreach (['00:00:00:00:00:00', 'ff:ff:ff:ff:ff:ff', '01:00:5e:00:00:01', '33:33:00:00:00:01', 'aa:bb:cc:dd:ee', 'aa:bb:cc:dd:ee:ff:00', 'not-a-mac', '', null, 7] as $bad) {
    nm_t('a zero, broadcast, multicast or malformed MAC is never an identity: ' . var_export($bad, true), network_map_mac($bad) === '');
}
nm_t('subnets from dotted masks and prefixes', network_map_subnet('192.168.1.20', '255.255.255.0') === '192.168.1.0/24'
    && network_map_subnet('10.4.7.9', 22) === '10.4.4.0/22' && network_map_subnet('10.4.7.9', '16') === '10.4.0.0/16');
foreach ([['192.168.1.20', '255.255.0.255'], ['192.168.1.20', 33], ['192.168.1.20', 4], ['fe80::1', 64], ['192.168.1.20', 'x']] as [$ip, $mask]) {
    nm_t('an unusable subnet is refused: ' . $ip . ' ' . var_export($mask, true), network_map_subnet($ip, $mask) === '');
}
nm_t('vendor object identifiers type a device only by exact prefix',
    network_map_type_from_oid('1.3.6.1.4.1.12356.101.1.1') === 'firewall' && network_map_type_from_oid('1.3.6.1.4.1.12356.106.1') === 'switch'
    && network_map_type_from_oid('1.3.6.1.4.1.12356.1') === '' && network_map_type_from_oid('1.3.6.1.4.1.123561.1') === ''
    && network_map_type_from_oid('1.3.6.1.4.1.8741') === 'firewall' && network_map_type_from_oid('1.3.6.x') === '' && network_map_type_from_oid(null) === '');

// ── RPM today: two UniFi APs saved for SNMP that do not publish LLDP-MIB, and their UniFi uplinks ──
$g = $uuid(1); $a1 = $uuid(2); $a2 = $uuid(3);
$rpmSnmp = $snmp([nm_device(1, 'ServerClosetAP'), nm_device(2, 'ShopAP')],
    [1 => nm_run('failed', [], 'unsupported'), 2 => nm_run('failed', [], 'unsupported')], [1, 2]);
$rpm = network_map_build($in(['snmp' => $rpmSnmp,
    'snmp_identity' => [1 => ['base_mac' => 'AA:00:00:00:00:02', 'sys_object_id' => '1.3.6.1.4.1.41112.1.6'], 2 => ['base_mac' => 'aa:00:00:00:00:03', 'sys_object_id' => '']],
    'unifi' => [$unifi([$udev(1, 'RPM', ['gateway', 'switching'], 'aa:00:00:00:00:01'),
        $udev(2, 'Server Closet AP', ['accessPoint'], 'aa:00:00:00:00:02', $g), $udev(3, 'Shop AP', ['accessPoint'], 'aa:00:00:00:00:03', $g)])]]));
$ap1 = $nodeOf($rpm, 'unifi:' . $a1);
nm_t('RPM: each AP is one device from UniFi and SNMP, merged by exact MAC',
    count($rpm['nodes']) === 3 && $ap1 !== null && $ap1['sources'] === ['snmp', 'unifi'] && $ap1['refs']['snmp_device_id'] === 1
    && $ap1['type'] === 'access_point' && $ap1['name'] === 'Server Closet AP' && in_array('snmp:1', $ap1['aliases'], true));
nm_t('RPM: the gateway is typed from UniFi features, gateway before switching', $nodeOf($rpm, 'unifi:' . $g)['type'] === 'gateway');
$up = $linksOf($rpm, 'unifi:' . $a1, 'unifi:' . $g);
nm_t('RPM: each AP is linked to the gateway by its UniFi uplink, confirmed, with no invented port',
    count($rpm['links']) === 2 && count($up) === 1 && $up[0]['class'] === 'confirmed' && $up[0]['sources'] === ['unifi_uplink']
    && $up[0]['parent'] === 'unifi:' . $g && $up[0]['from_port'] === '' && $up[0]['to_port'] === '' && $up[0]['state'] === 'present');
nm_t('RPM: the map state has links and keeps the LLDP "unsupported" answer per device',
    $rpm['state'] === 'links' && $rpm['sources']['lldp']['state'] === 'unsupported'
    && $rpm['sources']['lldp']['devices'][0]['failure_code'] === 'unsupported' && $rpm['sources']['unifi'][0]['uplinks'] === 'ok');

// ── LLDP from both ends plus a UniFi uplink for the same pair is one confirmed link with ports ──
$both = $snmp([nm_device(1, 'core'), nm_device(2, 'shop')], [
    1 => nm_run('completed', [nm_neighbor(['resolved_device_id' => 2])]),
    2 => nm_run('completed', [nm_neighbor(['local_port_id_hex' => bin2hex('eth0'), 'local_port_desc' => 'eth0',
        'remote_port_id_hex' => bin2hex('Port 1'), 'remote_port_desc' => 'Port 1', 'resolved_device_id' => 1])]),
], [1, 2]);
$merged = network_map_build($in(['snmp' => $both,
    'snmp_identity' => [1 => ['base_mac' => 'aa:00:00:00:00:11', 'sys_object_id' => ''], 2 => ['base_mac' => 'aa:00:00:00:00:12', 'sys_object_id' => '']],
    'unifi' => [$unifi([$udev(11, 'Core', ['switching'], 'aa:00:00:00:00:11'), $udev(12, 'Shop', ['switching'], 'aa:00:00:00:00:12', $uuid(11))])]]));
$pair = $linksOf($merged, 'unifi:' . $uuid(11), 'unifi:' . $uuid(12));
nm_t('LLDP both ends and a UniFi uplink for one pair draw one confirmed link',
    count($merged['links']) === 1 && count($pair) === 1 && $pair[0]['class'] === 'confirmed' && $pair[0]['sources'] === ['lldp', 'unifi_uplink']);
nm_t('the merged link keeps the LLDP ports on the right ends',
    $portAt($pair[0], 'unifi:' . $uuid(11)) === 'Port 1' && $portAt($pair[0], 'unifi:' . $uuid(12)) === 'eth0'
    && $pair[0]['parent'] === 'unifi:' . $uuid(11));
$oneSided = network_map_build($in(['snmp' => $snmp([nm_device(1, 'core'), nm_device(2, 'shop')],
    [1 => nm_run('completed', [nm_neighbor(['resolved_device_id' => 2])]), 2 => nm_run('completed', [])], [1, 2])]));
nm_t('LLDP from one end only is a reported link', count($oneSided['links']) === 1 && $oneSided['links'][0]['class'] === 'reported'
    && $oneSided['links'][0]['sources'] === ['lldp']);

// ── an unmanaged LLDP neighbour with a MAC chassis ID merges with the scanned host of that MAC ──
$seenSnmp = $snmp([nm_device(1, 'core')], [1 => nm_run('completed', [nm_neighbor()])], [1]);
$seen = network_map_build($in(['snmp' => $seenSnmp, 'lan' => [$lan(40, '10.30.1.50', '74:AC:B9:00:00:02')]]));
$apNode = $nodeOf($seen, 'mac:74:ac:b9:00:00:02');
$apLink = $linksOf($seen, 'mac:74:ac:b9:00:00:02', 'snmp:1');
nm_t('an LLDP neighbour and a LAN host with the same MAC are one device keyed by that MAC',
    count($seen['nodes']) === 2 && $apNode !== null && $apNode['sources'] === ['lan', 'lldp'] && $apNode['name'] === 'lrk-ap-studio'
    && in_array('lan:40', $apNode['aliases'], true));
nm_t('the one-sided LLDP sighting is a reported link with each end\'s own port',
    count($apLink) === 1 && $apLink[0]['class'] === 'reported' && $portAt($apLink[0], 'snmp:1') === 'Port 1'
    && $portAt($apLink[0], 'mac:74:ac:b9:00:00:02') === 'eth0');
$selfSnmp = network_map_build($in(['snmp' => $seenSnmp, 'snmp_identity' => [1 => ['base_mac' => '74:ac:b9:00:00:02', 'sys_object_id' => '']]]));
nm_t('a device that sees its own chassis is one node and never linked to itself',
    count($selfSnmp['nodes']) === 1 && $selfSnmp['links'] === []);
$noMacNeighbour = network_map_build($in(['snmp' => $snmp([nm_device(1, 'core')], [1 => nm_run('completed', [nm_neighbor([
    'remote_chassis_id_subtype' => 7, 'remote_chassis_id_hex' => '74acb9000002'])])], [1]),
    'lan' => [$lan(40, '10.30.1.50', '74:AC:B9:00:00:02')]]));
nm_t('a text chassis ID that only looks like a MAC never merges with that MAC', count($noMacNeighbour['nodes']) === 3);

// ── UniFi clients: exact MAC is reported, IP only is inferred, the rest are counted ──
$clientMap = network_map_build($in(['unifi' => [$unifi([$udev(1, 'GW', ['gateway'], 'aa:00:00:00:00:01'), $udev(2, 'AP', ['accessPoint'], 'aa:00:00:00:00:02', $g)], [
        ['name' => 'laptop', 'type' => 'WIRELESS', 'ip' => '192.168.1.20', 'mac' => 'BC:00:00:00:00:07', 'uplink_id' => $a1],
        ['name' => 'laptop-random-mac', 'type' => 'WIRELESS', 'ip' => '192.168.1.20', 'mac' => 'de:00:00:00:00:20', 'uplink_id' => $a1],
        ['name' => 'printer', 'type' => 'WIRED', 'ip' => '192.168.1.30', 'mac' => 'dd:00:00:00:00:30', 'uplink_id' => $a1],
        ['name' => 'tv', 'type' => 'WIRED', 'ip' => '192.168.1.99', 'mac' => 'dd:00:00:00:00:99', 'uplink_id' => $a1],
        ['name' => 'phone', 'type' => 'WIRELESS', 'ip' => '', 'mac' => 'dd:00:00:00:00:98', 'uplink_id' => $a1],
        ['name' => 'ghost', 'type' => 'WIRELESS', 'ip' => '', 'mac' => 'dd:00:00:00:00:97', 'uplink_id' => $uuid(77)],
    ])],
    'agents' => [$agent(7, 'FRONT-DESK', [['name' => 'Wi-Fi', 'ipv4' => '192.168.1.20', 'subnet' => '255.255.255.0', 'mac' => 'BC-00-00-00-00-07']])],
    'lan' => [$lan(30, '192.168.1.30', 'cc:00:00:00:00:30')]]));
$wifi = $linksOf($clientMap, 'agent:7', 'unifi:' . $a1);
nm_t('a computer whose MAC UniFi reports on an AP is a reported wireless link to that AP, and an address guess never joins it',
    count($wifi) === 1 && $wifi[0]['class'] === 'reported' && $wifi[0]['medium'] === 'wireless' && $wifi[0]['sources'] === ['unifi_client']
    && $wifi[0]['parent'] === 'unifi:' . $a1);
$byIp = $linksOf($clientMap, 'mac:cc:00:00:00:00:30', 'unifi:' . $a1);
nm_t('a UniFi client matched only by address is an inferred link that says why',
    count($byIp) === 1 && $byIp[0]['class'] === 'inferred' && $byIp[0]['sources'] === ['unifi_client_ip'] && $byIp[0]['medium'] === 'wired'
    && str_contains($byIp[0]['basis'], '192.168.1.30') && $clientMap['counts']['inferred'] === 1);
nm_t('unmatched UniFi clients are counted on their AP, never drawn',
    $nodeOf($clientMap, 'unifi:' . $a1)['clients'] === ['wired' => 1, 'wireless' => 1, 'other' => 0] && count($clientMap['nodes']) === 4);

// ── inferred: same subnet as the one gateway the scan found ──
$subnetMap = network_map_build($in(['agents' => [
        $agent(8, 'OFFICE-PC', [['name' => 'Ethernet', 'ipv4' => '192.168.1.21', 'subnet' => '255.255.255.0', 'mac' => 'bc:00:00:00:00:08']]),
        $agent(9, 'LINUX-BOX', [['name' => 'eth0', 'ipv4' => '192.168.1.22/24, 172.17.0.1/16', 'mac' => 'bc:00:00:00:00:09']]),
        $agent(10, 'ELSEWHERE', [['name' => 'eth0', 'ipv4' => '10.9.9.9', 'subnet' => '255.255.255.0', 'mac' => 'bc:00:00:00:00:10']]),
    ], 'lan' => [$lan(1, '192.168.1.1', 'ee:00:00:00:00:01', ['is_gateway' => 1, 'hostname' => 'router'])]]));
$inferred = $linksOf($subnetMap, 'agent:8', 'mac:ee:00:00:00:00:01');
nm_t('a computer in the gateway\'s subnet gets one inferred link that names the subnet',
    count($inferred) === 1 && $inferred[0]['class'] === 'inferred' && $inferred[0]['sources'] === ['subnet']
    && str_contains($inferred[0]['basis'], '192.168.1.0/24') && $nodeOf($subnetMap, 'mac:ee:00:00:00:00:01')['type'] === 'gateway');
nm_t('a CIDR address list from the Linux agent is read the same way', count($linksOf($subnetMap, 'agent:9', 'mac:ee:00:00:00:00:01')) === 1);
nm_t('a computer in no known gateway\'s subnet gets no inferred link', $linksOf($subnetMap, 'agent:10', 'mac:ee:00:00:00:00:01') === []);
$wifiAndSubnet = network_map_build($in(['unifi' => $clientMap === [] ? [] : [$unifi([$udev(2, 'AP', ['accessPoint'], 'aa:00:00:00:00:02')], [
        ['name' => 'laptop', 'type' => 'WIRELESS', 'ip' => '192.168.1.20', 'mac' => 'bc:00:00:00:00:07', 'uplink_id' => $a1]])],
    'agents' => [$agent(7, 'FRONT-DESK', [['ipv4' => '192.168.1.20', 'subnet' => '255.255.255.0', 'mac' => 'bc:00:00:00:00:07']])],
    'lan' => [$lan(1, '192.168.1.1', 'ee:00:00:00:00:01', ['is_gateway' => 1])]]));
nm_t('a device with a reported link is never also given an inferred one', $linksOf($wifiAndSubnet, 'agent:7', 'mac:ee:00:00:00:00:01') === []);
$twoGateways = network_map_build($in(['agents' => [$agent(8, 'OFFICE-PC', [['ipv4' => '192.168.1.21', 'subnet' => '255.255.255.0', 'mac' => 'bc:00:00:00:00:08']])],
    'lan' => [$lan(1, '192.168.1.1', 'ee:00:00:00:00:01', ['is_gateway' => 1]), $lan(2, '192.168.1.254', 'ee:00:00:00:00:02', ['is_gateway' => 1])]]));
nm_t('two gateways in one subnet means no guess at all', array_filter($twoGateways['links'], static fn(array $l): bool => $l['class'] === 'inferred') === []);

// ── dedupe rules ──
$ambiguous = network_map_build($in(['agents' => [
        $agent(9, 'CLONE-A', [['ipv4' => '10.0.0.9', 'mac' => 'f0:00:00:00:00:09']]), $agent(10, 'CLONE-B', [['ipv4' => '10.0.0.10', 'mac' => 'f0:00:00:00:00:09']])],
    'lan' => [$lan(5, '10.0.0.50', 'f0:00:00:00:00:09')],
    'unifi' => [$unifi([$udev(2, 'AP', ['accessPoint'], 'aa:00:00:00:00:02')], [['type' => 'WIRED', 'ip' => '', 'mac' => 'f0:00:00:00:00:09', 'uplink_id' => $a1]])]]));
nm_t('a MAC two agents claim is ambiguous: nothing merges on it and nothing is linked by it',
    count($ambiguous['nodes']) === 4 && $nodeWith($ambiguous, 'lan:5')['key'] === 'lan:5' && $ambiguous['links'] === []
    && $nodeWith($ambiguous, 'lan:5')['mac'] === '' && $nodeOf($ambiguous, 'unifi:' . $a1)['clients']['wired'] === 1);
$ipMerge = network_map_build($in(['snmp' => $snmp([nm_device(5, 'printer-snmp', 'discovered', '10.30.1.5')], [5 => nm_run('failed', [], 'unsupported')]),
    'lan' => [$lan(6, '10.30.1.5', 'c0:00:00:00:00:05'), $lan(7, '10.0.0.9', 'c0:00:00:00:00:07')],
    'agents' => [$agent(11, 'PC-11', [['ipv4' => '10.0.0.9', 'mac' => 'c0:00:00:00:00:11']]),
        $agent(12, 'PC-12', [], '10.0.0.12'), $agent(13, 'PC-13', [], '10.0.0.12')]]));
nm_t('a device with no MAC merges with the one MAC-bearing record at its address', $nodeWith($ipMerge, 'lan:6')['key'] === 'snmp:5'
    && $nodeOf($ipMerge, 'snmp:5')['mac'] === 'c0:00:00:00:00:05');
nm_t('two records with different MACs on one address stay two devices', $nodeWith($ipMerge, 'lan:7')['key'] !== $nodeWith($ipMerge, 'agent:11')['key']);
nm_t('two agents never merge, even with no MAC and the same address', $nodeOf($ipMerge, 'agent:12') !== null && $nodeOf($ipMerge, 'agent:13') !== null);
$matched = network_map_build($in(['agents' => [$agent(7, 'A7', [['ipv4' => '10.1.1.7', 'mac' => 'b0:00:00:00:00:07']]), $agent(8, 'A8', [['ipv4' => '10.1.1.8', 'mac' => 'b0:00:00:00:00:08']])],
    'lan' => [$lan(1, '10.1.1.70', 'b0:00:00:00:00:08', ['matched_agent_id' => 7]), $lan(2, '10.1.1.71', '', ['matched_agent_id' => 999])]]));
nm_t('an explicit scan match can never join two agents into one device',
    $nodeOf($matched, 'agent:7') !== null && $nodeOf($matched, 'agent:8') !== null && $nodeWith($matched, 'lan:1')['key'] === 'agent:8');
nm_t('a scan match to an agent outside this client is ignored', $nodeWith($matched, 'lan:2')['key'] === 'lan:2');
$lease = network_map_build($in(['lan' => [$lan(60, '10.1.1.60', 'c4:00:00:00:00:60', ['last_seen_at' => '2026-11-12 16:00:00', 'hostname' => 'old-lease']),
    $lan(61, '10.1.1.61', 'C4-00-00-00-00-60', ['last_seen_at' => '2026-11-12 17:30:00', 'hostname' => 'new-lease'])]]));
nm_t('two current scan rows with one MAC are one host, from the newest row',
    count($lease['nodes']) === 1 && $lease['nodes'][0]['key'] === 'mac:c4:00:00:00:00:60' && $lease['nodes'][0]['name'] === 'new-lease'
    && $lease['nodes'][0]['ip'] === '10.1.1.61' && !in_array('lan:60', $lease['nodes'][0]['aliases'], true));
$scannedThenEnrolled = network_map_build($in(['agents' => [$agent(20, 'NEW-PC', [['ipv4' => '10.1.1.20', 'mac' => 'b0:00:00:00:00:20']])],
    'lan' => [$lan(3, '10.1.1.20', 'b0:00:00:00:00:20')],
    'presence' => [['node_key' => 'mac:b0:00:00:00:00:20', 'alias_of' => null, 'first_seen_at' => '2026-10-01 09:00:00', 'last_seen_at' => '2026-11-12 17:00:00',
        'last_name' => 'host-3', 'last_type' => 'unknown']]]));
nm_t('a scanned host that becomes managed keeps its first-seen date and is not also a "not seen" device',
    count($scannedThenEnrolled['nodes']) === 1 && $scannedThenEnrolled['nodes'][0]['key'] === 'agent:20'
    && $scannedThenEnrolled['nodes'][0]['first_seen_at'] === '2026-10-01T09:00:00Z');

// ── freshness ──
$staleUnifi = network_map_build($in(['unifi' => [$unifi([$udev(1, 'GW', ['gateway'], 'aa:00:00:00:00:01'), $udev(2, 'AP', ['accessPoint'], 'aa:00:00:00:00:02', $g)],
    [], 'ok', '2026-11-12 15:00:00', '2026-11-12 15:00:00')]]));
nm_t('a UniFi snapshot older than 15 minutes makes its devices and uplinks stale',
    $nodeOf($staleUnifi, 'unifi:' . $g)['state'] === 'stale' && $staleUnifi['links'][0]['state'] === 'stale' && $staleUnifi['sources']['unifi'][0]['stale'] === true);
$oldUplinks = network_map_build($in(['unifi' => [$unifi([$udev(1, 'GW', ['gateway'], 'aa:00:00:00:00:01'), $udev(2, 'AP', ['accessPoint'], 'aa:00:00:00:00:02', $g)],
    [], 'ok', '2026-11-12 16:00:00')]]));
nm_t('kept uplinks older than 15 minutes are stale while the devices are current',
    $nodeOf($oldUplinks, 'unifi:' . $g)['state'] === 'present' && $oldUplinks['links'][0]['state'] === 'stale' && $oldUplinks['sources']['unifi'][0]['uplinks'] === 'stale');
$failedUplinks = network_map_build($in(['unifi' => [$unifi([$udev(1, 'GW', ['gateway'], 'aa:00:00:00:00:01'), $udev(2, 'AP', ['accessPoint'], 'aa:00:00:00:00:02', $g)], [], 'rate_limited')]]));
nm_t('no complete uplink set means no UniFi uplink links, and the reason is kept',
    $failedUplinks['links'] === [] && $failedUplinks['sources']['unifi'][0]['uplinks'] === 'rate_limited' && $failedUplinks['state'] === 'no_links');
$oldScan = network_map_build($in(['lan' => [$lan(1, '10.0.0.1', 'e0:00:00:00:00:01', ['last_seen_at' => '2026-11-10 10:00:00']), $lan(2, '10.0.0.2', 'e0:00:00:00:00:02', ['is_online' => 0])]]));
nm_t('scan hosts the latest scan no longer sees are not current devices', $oldScan['nodes'] === [] && $oldScan['state'] === 'no_nodes');
$retired = network_map_build($in(['snmp' => $snmp([nm_device(1, 'old-sw', 'retired'), nm_device(2, 'sw')],
    [2 => nm_run('completed', [nm_neighbor(['is_present' => 0])])], [2])]));
nm_t('a retired SNMP device and an LLDP neighbour gone from the latest check are not current devices',
    count($retired['nodes']) === 1 && $retired['nodes'][0]['key'] === 'snmp:2');

// ── hostile text from devices, providers and agents ──
$hostile = "Shop\u{202E}AP\x07<script>alert(1)</script>\u{200B}" . str_repeat('x', 200);
$dirty = network_map_build($in(['unifi' => [$unifi([$udev(1, $hostile, ['gateway'], 'aa:00:00:00:00:01')])],
    'agents' => [$agent(5, "PC\u{2066}-5\n\t", [['ipv4' => '10.0.0.5', 'mac' => 'b0:00:00:00:00:05']])],
    'lan' => [$lan(9, '10.0.0.9', '', ['hostname' => "evil\r\nhost\u{FEFF}"])],
    'presence' => [['node_key' => 'agent:99', 'alias_of' => null, 'first_seen_at' => '2026-11-01 10:00:00', 'last_seen_at' => '2026-11-10 10:00:00',
        'last_name' => "gone\u{202E}pc\x1b[0m", 'last_type' => '<img>']]]));
$names = array_column($dirty['nodes'], 'name');
$joined = implode('|', $names);
nm_t('device text loses control, bidi and zero-width characters, keeps markup as plain text, and is capped',
    !preg_match('/[\x00-\x1f\x7f\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200B}\x{FEFF}]/u', $joined) && str_contains($joined, '<script>')
    && max(array_map('mb_strlen', $names)) <= 64 && in_array('evil host', $names, true) && in_array('PC -5', $names, true));
$ghost = $nodeOf($dirty, 'agent:99');
nm_t('a stored name and type from presence are cleaned and checked again', $ghost['name'] === 'gone pc [0m' && $ghost['type'] === 'unknown');

// ── presence: first seen, not seen, aliases, caps ──
$presence = [
    ['node_key' => 'unifi:' . $g, 'alias_of' => null, 'first_seen_at' => '2026-09-01 08:00:00', 'last_seen_at' => '2026-11-12 17:50:00', 'last_name' => 'GW', 'last_type' => 'gateway'],
    ['node_key' => 'mac:aa:00:00:00:00:01', 'alias_of' => 'unifi:' . $g, 'first_seen_at' => '2026-08-01 08:00:00', 'last_seen_at' => '2026-11-12 17:50:00', 'last_name' => '', 'last_type' => 'unknown'],
    ['node_key' => 'agent:55', 'alias_of' => null, 'first_seen_at' => '2026-10-01 08:00:00', 'last_seen_at' => '2026-11-09 08:00:00', 'last_name' => 'OLD-PC', 'last_type' => 'computer'],
    ['node_key' => 'mac:dd:00:00:00:00:55', 'alias_of' => 'agent:55', 'first_seen_at' => '2026-10-01 08:00:00', 'last_seen_at' => '2026-11-09 08:00:00', 'last_name' => '', 'last_type' => 'unknown'],
];
$withPresence = network_map_build($in(['unifi' => [$unifi([$udev(1, 'GW', ['gateway'], 'aa:00:00:00:00:01')])], 'presence' => $presence]));
nm_t('first seen is the earliest of any of the device\'s identities', $nodeOf($withPresence, 'unifi:' . $g)['first_seen_at'] === '2026-08-01T08:00:00Z');
$old = $nodeOf($withPresence, 'agent:55');
nm_t('a device no source reports any more stays as "not seen since", once, with no links',
    $old !== null && $old['state'] === 'not_seen' && $old['last_seen_at'] === '2026-11-09T08:00:00Z' && $old['type'] === 'computer'
    && $nodeOf($withPresence, 'mac:dd:00:00:00:00:55') === null && $withPresence['counts'] === ['nodes' => 1, 'not_seen' => 1, 'links' => 0, 'inferred' => 0]);
$manyGhosts = [];
for ($i = 1; $i <= 60; $i++) $manyGhosts[] = ['node_key' => 'agent:' . (1000 + $i), 'alias_of' => null, 'first_seen_at' => '2026-10-01 08:00:00',
    'last_seen_at' => sprintf('2026-11-%02d 08:00:00', 1 + intdiv($i, 6)), 'last_name' => 'PC ' . $i, 'last_type' => 'computer'];
$capped = network_map_build($in(['presence' => $manyGhosts]));
nm_t('at most 48 "not seen" devices are shown, the most recently seen ones', $capped['counts']['not_seen'] === 48 && $capped['truncated'] === true
    && $nodeOf($capped, 'agent:1060') !== null && $nodeOf($capped, 'agent:1001') === null);
$crowd = [];
for ($i = 1; $i <= 200; $i++) $crowd[] = $agent($i, sprintf('PC-%03d', $i), [['ipv4' => '10.2.' . intdiv($i, 250) . '.' . ($i % 250), 'mac' => sprintf('b2:00:00:00:%02x:%02x', intdiv($i, 256), $i % 256)]]);
$big = network_map_build($in(['agents' => $crowd, 'unifi' => [$unifi([$udev(1, 'GW', ['gateway'], 'aa:00:00:00:00:01')])]]));
nm_t('a large client shows 160 devices, infrastructure first, and says it is truncated',
    $big['counts']['nodes'] === 160 && $big['truncated'] === true && $big['nodes'][0]['key'] === 'unifi:' . $g);

// ── determinism ──
$shuffledIn = $in(['agents' => array_reverse($crowd), 'unifi' => [$unifi([$udev(1, 'GW', ['gateway'], 'aa:00:00:00:00:01')])]]);
nm_t('the same inputs in another order build the same map', json_encode(network_map_build($shuffledIn)) === json_encode($big));
$rpmIn = $in(['snmp' => $rpmSnmp, 'unifi' => $rpm === [] ? [] : [$unifi([$udev(1, 'RPM', ['gateway'], 'aa:00:00:00:00:01'), $udev(2, 'AP', ['accessPoint'], 'aa:00:00:00:00:02', $g)])]]);
$later = network_map_build(array_replace($rpmIn, ['now' => $nowTs + 60]));
nm_t('a rebuild with nothing new has the same content hash', network_map_content_sha256(network_map_build($rpmIn)) === network_map_content_sha256($later));
nm_t('a real change changes the content hash', network_map_content_sha256($rpm) !== network_map_content_sha256(network_map_build($rpmIn)));

// ── changes since the previous saved map ──
nm_t('a first build reports no changes', $rpm['changes'] === []);
$previous = $rpm;
$previous['changes'] = [
    ['at' => '2026-11-09T10:00:00Z', 'kind' => 'node_new', 'subject' => 'agent:3', 'name' => "Kept\u{202E}one"],
    ['at' => '2026-10-20T10:00:00Z', 'kind' => 'node_new', 'subject' => 'agent:2', 'name' => 'Too old'],
    ['at' => '2026-11-10T10:00:00Z', 'kind' => 'delete_everything', 'subject' => 'x', 'name' => 'Bad kind'],
];
$next = network_map_build($in(['snmp' => $snmp([nm_device(1, 'ServerClosetAP')], [1 => nm_run('failed', [], 'unsupported')], [1]),
    'snmp_identity' => [1 => ['base_mac' => 'aa:00:00:00:00:02', 'sys_object_id' => '']],
    'unifi' => [$unifi([$udev(1, 'RPM', ['gateway', 'switching'], 'aa:00:00:00:00:01'), $udev(2, 'Server Closet AP', ['accessPoint'], 'aa:00:00:00:00:02', $g)])],
    'agents' => [$agent(4, 'NEW-LAPTOP', [['ipv4' => '192.168.1.40', 'mac' => 'b0:00:00:00:00:40']])],
    'presence' => [['node_key' => 'unifi:' . $a2, 'alias_of' => null, 'first_seen_at' => '2026-11-01 10:00:00', 'last_seen_at' => '2026-11-12 17:50:00', 'last_name' => 'Shop AP', 'last_type' => 'access_point']],
    'previous' => $previous]));
$kinds = array_map(static fn(array $c): string => $c['kind'] . ':' . $c['subject'], $next['changes']);
nm_t('changes name the new device, the device gone, and the uplink lost',
    in_array('node_new:agent:4', $kinds, true) && in_array('node_gone:unifi:' . $a2, $kinds, true)
    && count(array_filter($next['changes'], static fn(array $c): bool => $c['kind'] === 'link_lost' && str_contains($c['name'], 'Shop AP'))) === 1);
nm_t('the gone device is shown as "not seen"', $nodeOf($next, 'unifi:' . $a2)['state'] === 'not_seen');
nm_t('older changes are kept for 14 days, cleaned, and unknown kinds dropped',
    in_array('node_new:agent:3', $kinds, true) && !in_array('node_new:agent:2', $kinds, true) && !str_contains(json_encode($next['changes']), 'delete_everything')
    && in_array('Kept one', array_column($next['changes'], 'name'), true));
nm_t('changes are newest first and bounded', $next['changes'][0]['at'] === '2026-11-12T18:00:00Z' && count($next['changes']) <= MP_NETWORK_MAP_MAX_CHANGES);

// ── every key the builder emits is in the shared definition ──
$all = [$rpm, $merged, $oneSided, $seen, $clientMap, $subnetMap, $ambiguous, $ipMerge, $staleUnifi, $dirty, $withPresence, $next];
$ok = true;
foreach ($all as $map) {
    foreach ($map['nodes'] as $n) $ok = $ok && isset(MP_NETWORK_MAP_NODE_TYPES[$n['type']]) && in_array($n['state'], ['present', 'stale', 'not_seen'], true);
    foreach ($map['links'] as $l) {
        $ok = $ok && isset(MP_NETWORK_MAP_LINK_CLASSES[$l['class']]) && isset(MP_NETWORK_MAP_LINK_STATES[$l['state']])
            && ($l['medium'] === '' || isset(MP_NETWORK_MAP_MEDIA[$l['medium']]));
        foreach ($l['sources'] as $source) $ok = $ok && isset(MP_NETWORK_MAP_LINK_SOURCES[$source]);
        $ok = $ok && ($l['class'] !== 'inferred' || array_diff($l['sources'], ['subnet', 'unifi_client_ip']) === []);
    }
}
nm_t('every type, class, state, medium and source the builder emits is in the shared definition, and only inferred bases are inferred', $ok);
nm_t('link keys are stable and unique per map', count(array_unique(array_column($clientMap['links'], 'key'))) === count($clientMap['links'])
    && array_column(network_map_build($in(['snmp' => $rpmSnmp, 'unifi' => [$unifi([$udev(1, 'RPM', ['gateway'], 'aa:00:00:00:00:01'),
        $udev(2, 'Server Closet AP', ['accessPoint'], 'aa:00:00:00:00:02', $g), $udev(3, 'Shop AP', ['accessPoint'], 'aa:00:00:00:00:03', $g)])]]))['links'], 'key')
        === array_column($rpm['links'], 'key'));

echo "\nnetwork map builder: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
