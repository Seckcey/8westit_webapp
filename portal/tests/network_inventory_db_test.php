<?php
/**
 * Executed MySQL 8 proof for the one device list (network_inventory.php): every source is read for
 * one client of one tenant only (agents and lan_nodes through the client row), another tenant's or
 * client's same MAC or address never merges or shows, a scan node's match counts only for this
 * client's own computers, and nothing at all is written. Synthetic data only; requires the explicit
 * throwaway test database environment.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: ''); $port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: ''); $pass = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: ''); $allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');
if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES' || preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "Network inventory DB test requires the explicit throwaway test DB environment\n"); exit(2);
}
$schema = $base . '_network_inventory'; if (preg_match('/^[a-zA-Z0-9_]+$/', $schema) !== 1 || strlen($schema) > 64) exit(2);
$quoted = '`' . $schema . '`'; $dsn = "mysql:host=$host;port=$port;charset=utf8mb4"; $passes = 0; $fails = 0;
function nidb_t(string $name, bool $ok): void { global $passes, $fails; if ($ok) { $passes++; echo "ok $name\n"; } else { $fails++; echo "FAIL $name\n"; } }

$tmpParent = realpath(sys_get_temp_dir()); $prefix = 'mp-network-inventory-db-'; if ($tmpParent === false) exit(2);
$root = $tmpParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(9));
register_shutdown_function(static function () use ($root, $prefix): void {
    $real = realpath($root);
    if ($real === false || strncmp(basename($real), $prefix, strlen($prefix)) !== 0) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) { $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname()); }
    @rmdir($real);
});

try {
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_CASE => PDO::CASE_LOWER, PDO::ATTR_EMULATE_PREPARES => false];
    $admin = new PDO($dsn, $user, $pass, $opts); $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($dsn . ';dbname=' . $schema, $user, $pass, $opts); $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,name VARCHAR(128) NOT NULL DEFAULT \'\',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,name VARCHAR(64) NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,
        site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,hostname VARCHAR(128) NOT NULL DEFAULT '',
        display_name VARCHAR(128) NOT NULL DEFAULT '',local_ip VARCHAR(45) NOT NULL DEFAULT '',heartbeat_secs INT UNSIGNED NOT NULL DEFAULT 60,
        last_seen_at DATETIME NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('CREATE TABLE inventory(agent_id INT UNSIGNED NOT NULL,data_json MEDIUMTEXT NOT NULL,PRIMARY KEY(agent_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec("CREATE TABLE jobs(id INT UNSIGNED NOT NULL AUTO_INCREMENT,agent_id INT UNSIGNED NOT NULL,job_type ENUM('powershell') NOT NULL DEFAULT 'powershell',PRIMARY KEY(id)) ENGINE=InnoDB");
    require_once __DIR__ . '/sql_file.php';
    $portal = dirname(__DIR__);
    foreach (['2026-08-13_phase7_3_snmp_foundation.sql', '2026-08-13_phase7_3_snmp_client_secrets.sql', '2026-08-14_phase7_3_snmp_health_monitoring.sql',
        '2026-08-14_phase7_3_snmp_interfaces.sql', '2026-08-15_phase7_3_snmp_lldp_topology.sql', '2026-09-25_unifi_network.sql',
        '2026-07-23_lan_discovery.sql'] as $migration) mp_test_execute_sql_file($pdo, $portal . '/db/migrations/' . $migration);

    if (!mkdir($root . '/portal/lib', 0700, true) || !mkdir($root . '/portal/config', 0700, true)) throw new RuntimeException('fixture mkdir failed');
    foreach (['bootstrap.php', 'tenancy.php', 'unifi_network.php', 'network_inventory_merge.php', 'network_inventory.php'] as $file)
        if (!copy($portal . '/lib/' . $file, $root . '/portal/lib/' . $file)) throw new RuntimeException('fixture copy failed: ' . $file);
    file_put_contents($root . '/portal/config/config.php', "<?php\nreturn " . var_export(['db' => ['host' => $host, 'port' => $port,
        'name' => $schema, 'user' => $user, 'pass' => $pass, 'charset' => 'utf8mb4']], true) . ";\n");
    require_once $root . '/portal/lib/network_inventory.php';

    $now = time(); $clock = new DateTimeImmutable('@' . $now);
    $fresh = gmdate('Y-m-d H:i:s', $now - 60); $hourAgo = gmdate('Y-m-d H:i:s', $now - 3600);
    $pdo->exec("INSERT INTO tenants(id,status) VALUES(1,'active'),(2,'active')");
    $pdo->exec('INSERT INTO users(id,tenant_id) VALUES(1,1),(2,2)');
    $pdo->exec("INSERT INTO clients(id,tenant_id,name) VALUES(11,1,'Rocky Point'),(12,1,'Second'),(21,2,'Other MSP client')");
    $pdo->exec("INSERT INTO sites(id,client_id,name) VALUES(111,11,'Main'),(112,11,'Branch'),(121,12,'Second'),(211,21,'Theirs')");

    /* Computers. THEIR-PC has FRONT-DESK's address and adapter MAC on purpose; FOREIGN-ROW is another
       tenant's computer wrongly pointing at tenant 1's client and must never be read. */
    $agent = $pdo->prepare('INSERT INTO agents(id,tenant_id,client_id,hostname,display_name,local_ip,last_seen_at,is_archived) VALUES(?,?,?,?,?,?,?,?)');
    $inventory = $pdo->prepare('INSERT INTO inventory(agent_id,data_json) VALUES(?,?)');
    foreach ([[101, 1, 11, 'front-desk', 'FRONT-DESK', '192.168.1.20', 'BC:00:00:00:01:01', $fresh, 0],
        [102, 1, 11, 'BACK-OFFICE', '', '192.168.1.21', 'bc:00:00:00:01:02', $fresh, 0],
        [105, 1, 11, 'OLD-PC', '', '192.168.1.22', 'bc:00:00:00:01:05', $fresh, 1],
        [106, 1, 11, '', '', '192.168.1.23', '', $hourAgo, 0],
        [103, 1, 12, 'SECOND-PC', '', '10.5.0.3', 'bc:00:00:00:01:03', $fresh, 0],
        [201, 2, 21, 'THEIR-PC', '', '192.168.1.20', 'bc:00:00:00:01:01', $fresh, 0],
        [301, 2, 11, 'FOREIGN-ROW', '', '192.168.1.99', 'bc:00:00:00:03:01', $fresh, 0]] as [$id, $tenant, $client, $host2, $display, $ip, $mac, $seen, $archived]) {
        $agent->execute([$id, $tenant, $client, $host2, $display, $ip, $seen, $archived]);
        if ($mac !== '') $inventory->execute([$id, json_encode(['system' => ['x' => str_repeat('y', 1000)],
            'network' => [['name' => 'Ethernet', 'ipv4' => $ip, 'mac' => $mac]]])]);
    }
    $pdo->exec('UPDATE agents SET site_id=111 WHERE id IN (101,102,105)'); $pdo->exec('UPDATE agents SET site_id=121 WHERE id=103'); $pdo->exec('UPDATE agents SET site_id=211 WHERE id=201');

    /* LAN scan nodes. */
    $lan = $pdo->prepare('INSERT INTO lan_nodes(client_id,agent_id,ip,mac,hostname,os_guess,open_ports,is_online,is_gateway,matched_agent_id,last_seen_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
    $lan->execute([11, 101, '192.168.1.1', 'EE:00:00:00:00:01', 'router', '', '', 1, 1, null, $fresh]);
    $lan->execute([11, 101, '192.168.1.50', 'CC:00:00:00:00:50', 'printer', 'other', '', 1, 0, null, $fresh]);
    $lan->execute([11, 101, '192.168.1.21', 'BC:00:00:00:01:02', 'back-office.local', 'windows', '445,3389', 1, 0, 102, $fresh]);
    $lan->execute([11, 101, '192.168.1.60', 'CC:00:00:00:00:60', 'mystery', 'linux/ssh', '22', 1, 0, 201, $fresh]);
    $lan->execute([11, 101, '192.168.1.61', 'CC:00:00:00:00:61', 'elsewhere', '', '', 1, 0, 103, $fresh]);
    /* The LAN scan matched this phone to FRONT-DESK by its address; its MAC is not one of FRONT-DESK's. */
    $lan->execute([11, 101, '192.168.1.20', 'CC:00:00:00:00:77', 'phone-on-old-ip', '', '', 1, 0, 101, $fresh]);
    /* Matched to FRONT-DESK too, with no MAC, at an address that is not FRONT-DESK's current one. */
    $lan->execute([11, 101, '192.168.1.30', '', 'no-mac-old-ip', '', '', 1, 0, 101, $fresh]);
    $lan->execute([11, 301, '192.168.1.98', 'CC:00:00:00:03:98', 'FOREIGN-SCAN', '', '', 1, 0, null, $fresh]);
    $lan->execute([null, 101, '192.168.1.97', 'CC:00:00:00:00:97', 'nobody-node', '', '', 1, 0, null, $fresh]);
    $lan->execute([12, 103, '192.168.1.50', 'CC:00:00:00:12:01', 'second-printer', '', '', 1, 0, null, $fresh]);
    $lan->execute([21, 201, '192.168.1.50', 'CC:00:00:00:00:50', 'their-printer', '', '', 1, 0, null, $fresh]);

    /* SNMP devices; the discovery profiles are out of scope here, only the saved device rows matter. */
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $device = $pdo->prepare("INSERT INTO network_devices(id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,vendor,model,base_mac,device_status,last_seen_at)
        VALUES(?,?,?,?,100,?,'base_mac',?,?,?,?,?,?)");
    foreach ([[1000, 1, 11, 111, 'a', 'ServerClosetAP', 'Ubiquiti', 'UAP-AC-Pro', 'aa:00:00:00:00:02', 'reachable'],
        [1001, 1, 11, 111, 'b', 'retired-switch', '', '', '', 'retired'],
        [1003, 1, 11, 111, 'c', '', 'Ubiquiti', 'USW-Lite', '', 'discovered'],
        [1005, 1, 11, 112, 'f', 'branch-router', '', '', '', 'reachable'],
        [1002, 1, 12, 121, 'd', 'SECOND-SWITCH', '', '', '', 'reachable'],
        [2000, 2, 21, 211, 'e', 'THEIR-SWITCH', '', '', 'aa:00:00:00:00:02', 'reachable']] as [$id, $tenant, $client, $site, $key, $name, $vendor, $model, $mac, $status]) {
        $device->execute([$id, $tenant, $client, $site, str_repeat($key, 64), $name, $vendor, $model, $mac, $status, $fresh]);
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $address = $pdo->prepare('INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary) VALUES(?,?,?,24,?)');
    foreach ([[1, 1000, '192.168.1.2', 1], [1, 1001, '192.168.1.3', 1], [1, 1003, '192.168.3.9', 0], [1, 1003, '192.168.3.8', 1], [1, 1005, '192.168.1.1', 1],
        [1, 1002, '10.5.0.2', 1], [2, 2000, '192.168.1.2', 1]] as $row) $address->execute($row);

    /* Saved UniFi snapshots. Tenant 2's has tenant 1's gateway MAC and laptop MAC on purpose. */
    $uuid = static fn(int $n): string => sprintf('0a000000-0000-4000-8000-%012d', $n);
    $snapshot = static fn(array $devices, array $clients = []): string => json_encode(['version' => 2, 'devices' => $devices, 'clients' => $clients,
        'uplinks' => ['status' => 'ok', 'observed_at' => null, 'refresh_failure' => '']]);
    $unifiDevice = static fn(int $n, string $name, string $ip, string $mac, array $features): array => ['id' => $uuid($n), 'name' => $name, 'model' => 'U',
        'state' => 'ONLINE', 'ip' => $ip, 'mac' => $mac, 'firmware' => '', 'update_available' => false, 'features' => $features, 'uplink_id' => ''];
    $connection = $pdo->prepare('INSERT INTO unifi_connections(tenant_id,client_id,public_ref,label,console_id,unifi_site_id,available_sites_json,key_enc,is_enabled,last_success_at,snapshot_json)
        VALUES(?,?,?,?,?,?,?,?,?,?,?)');
    $connection->execute([1, 11, str_repeat('a', 32), 'RPM', '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', '[]', str_repeat('k', 44), 1, $fresh,
        $snapshot([$unifiDevice(1, 'RPM', '192.168.1.1', 'ee:00:00:00:00:01', ['gateway', 'switching']),
            $unifiDevice(2, 'Server Closet AP', '192.168.1.2', 'aa:00:00:00:00:02', ['accessPoint'])],
            [['id' => $uuid(5), 'name' => 'laptop', 'type' => 'WIRELESS', 'ip' => '192.168.4.20', 'mac' => 'bc:00:00:00:01:01', 'uplink_id' => $uuid(2)]])]);
    $connection->execute([1, 11, str_repeat('p', 32), 'Paused', '11111111-1111-4111-8111-111111111111', null, '[]', str_repeat('k', 44), 0, null, null]);
    $connection->execute([1, 12, str_repeat('c', 32), 'Second', '55555555-5555-4555-8555-555555555555', '66666666-6666-4666-8666-666666666666', '[]', str_repeat('k', 44), 1, $fresh,
        $snapshot([$unifiDevice(3, 'SECOND AP', '10.5.0.4', 'aa:00:00:00:12:02', ['accessPoint'])])]);
    $connection->execute([2, 21, str_repeat('b', 32), 'Theirs', '33333333-3333-4333-8333-333333333333', '44444444-4444-4444-8444-444444444444', '[]', str_repeat('k', 44), 1, $fresh,
        $snapshot([$unifiDevice(4, 'THEIR GATEWAY', '192.168.1.1', 'ee:00:00:00:00:01', ['gateway'])],
            [['id' => $uuid(6), 'name' => 'THEIR-LAPTOP', 'type' => 'WIRED', 'ip' => '192.168.1.20', 'mac' => 'bc:00:00:00:01:01', 'uplink_id' => '']])]);

    $pdo->exec("UPDATE unifi_connections SET local_site_id=111 WHERE public_ref='" . str_repeat('a', 32) . "'");

    /* Read-only: the checksum of every table, before and after. */
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $checksums = static fn(): array => $pdo->query('CHECKSUM TABLE `' . implode('`, `', $tables) . '`')->fetchAll(PDO::FETCH_KEY_PAIR);
    $before = $checksums();

    $list = network_inventory_for_client($pdo, 1, 11, $clock);
    $byName = array_column($list['rows'], null, 'name');
    $json = json_encode($list);
    $names = array_keys($byName); sort($names);
    $expected = ['BACK-OFFICE', 'Computer 106', 'FRONT-DESK', 'RPM', 'ServerClosetAP', 'USW-Lite', 'branch-router', 'elsewhere', 'mystery', 'no-mac-old-ip', 'phone-on-old-ip', 'printer'];
    nidb_t('the list reads every source for this client and merges them into one row per device', $list['total'] === 12 && count($list['rows']) === 12
        && $names === $expected);
    nidb_t('a computer and its UniFi Wi-Fi sighting are one row through the adapter MAC its inventory reports',
        ($byName['FRONT-DESK']['sources'] ?? []) === ['Milepost', 'UniFi'] && $byName['FRONT-DESK']['ips'] === ['192.168.1.20', '192.168.4.20']
        && $byName['FRONT-DESK']['refs'] === ['computer' => ['101'], 'unifi_client' => ['1:' . $uuid(5)]] && $byName['FRONT-DESK']['online'] === true);
    nidb_t('a scan node matched to this client\'s computer is that computer, named by Milepost',
        ($byName['BACK-OFFICE']['sources'] ?? []) === ['Milepost', 'Scan'] && $byName['BACK-OFFICE']['type'] === 'computer'
        && $byName['BACK-OFFICE']['details']['open_ports'] === '445,3389');
    nidb_t('a computer with no name shows as "Computer <id>", and one not seen for an hour is offline',
        isset($byName['Computer 106']) && $byName['Computer 106']['online'] === false);
    nidb_t('the UniFi gateway and the scan\'s gateway node are one router named by UniFi',
        ($byName['RPM']['type'] ?? '') === 'router' && $byName['RPM']['sources'] === ['UniFi', 'Scan']);
    nidb_t('the SNMP access point and the UniFi one are one row named by SNMP, with SNMP\'s vendor',
        ($byName['ServerClosetAP']['type'] ?? '') === 'access_point' && $byName['ServerClosetAP']['sources'] === ['SNMP', 'UniFi']
        && $byName['ServerClosetAP']['refs']['snmp'] === ['1000'] && $byName['ServerClosetAP']['details']['vendor'] === 'Ubiquiti'
        && $byName['ServerClosetAP']['ips'] === ['192.168.1.2'] && $byName['ServerClosetAP']['online'] === true);
    nidb_t('a device on a Device scan network shows with its primary address only, named by its model',
        ($byName['USW-Lite']['ips'] ?? []) === ['192.168.3.8'] && $byName['USW-Lite']['sources'] === ['SNMP']);
    nidb_t('a scan node matched to another tenant\'s or another client\'s computer is only a scan row',
        ($byName['mystery']['refs'] ?? []) === ['scan' => [(string)$pdo->query("SELECT id FROM lan_nodes WHERE hostname='mystery'")->fetchColumn()]]
        && $byName['mystery']['sources'] === ['Scan'] && $byName['mystery']['type'] === 'computer_guess'
        && ($byName['elsewhere']['sources'] ?? []) === ['Scan'] && !isset($byName['elsewhere']['refs']['computer']));
    nidb_t('no other tenant\'s or client\'s computer, scan host, SNMP device or UniFi device or client shows',
        !str_contains($json, 'THEIR') && !str_contains($json, 'FOREIGN') && !str_contains($json, 'SECOND') && !str_contains($json, 'second-printer')
        && !str_contains($json, 'their-printer') && !str_contains($json, 'cc:00:00:00:12:01') && !str_contains($json, '"201"') && !str_contains($json, '"301"')
        && !str_contains($json, '"2000"') && !str_contains($json, '1:' . $uuid(4)) && !str_contains($json, $uuid(6)));
    nidb_t('an archived computer, a retired SNMP device, a node no client owns, and one another tenant\'s computer reported never show',
        !str_contains($json, 'OLD-PC') && !str_contains($json, 'retired-switch') && !str_contains($json, 'nobody-node') && !str_contains($json, 'FOREIGN-SCAN'));
    nidb_t('the printer is one scan row even though another client and another tenant have a printer at its address (one with its MAC)',
        ($byName['printer']['sources'] ?? []) === ['Scan'] && $byName['printer']['macs'] === ['cc:00:00:00:00:50']);
    nidb_t('the source counts are per row', $list['counts'] === ['Milepost' => 3, 'SNMP' => 3, 'UniFi' => 3, 'Scan' => 7]);
    nidb_t('a scan node the LAN scan matched to FRONT-DESK by its address, with another MAC, is its own row; FRONT-DESK keeps only its own MAC',
        ($byName['phone-on-old-ip']['sources'] ?? []) === ['Scan'] && $byName['phone-on-old-ip']['macs'] === ['cc:00:00:00:00:77']
        && $byName['FRONT-DESK']['macs'] === ['bc:00:00:00:01:01'] && !isset($byName['FRONT-DESK']['refs']['scan']));
    nidb_t('a scan node with no MAC, matched to FRONT-DESK at an address that is not its current one, is its own row',
        ($byName['no-mac-old-ip']['sources'] ?? []) === ['Scan'] && $byName['FRONT-DESK']['ips'] === ['192.168.1.20', '192.168.4.20']);
    nidb_t('the branch office\'s router at the same 192.168.1.1 is its own row: known and different sites never join by address',
        ($byName['branch-router']['sources'] ?? []) === ['SNMP'] && $byName['RPM']['sources'] === ['UniFi', 'Scan'] && !isset($byName['RPM']['refs']['snmp']));

    $second = network_inventory_for_client($pdo, 1, 12, $clock);
    $secondNames = array_column($second['rows'], 'name'); sort($secondNames);
    nidb_t('the other client of the same tenant sees only its own devices', $secondNames === ['SECOND AP', 'SECOND-PC', 'SECOND-SWITCH', 'second-printer']);
    nidb_t('asking for a client with the wrong tenant gives an empty list, both ways',
        network_inventory_for_client($pdo, 2, 11, $clock)['total'] === 0 && network_inventory_for_client($pdo, 1, 21, $clock)['total'] === 0
        && network_inventory_sightings($pdo, 0, 11, $clock) === [] && network_inventory_sightings($pdo, 1, 0, $clock) === []);
    $theirs = network_inventory_for_client($pdo, 2, 21, $clock);
    nidb_t('the other tenant sees its own devices, never tenant 1\'s', $theirs['total'] > 0 && !str_contains(json_encode($theirs), 'FRONT-DESK')
        && !str_contains(json_encode($theirs), 'RPM') && !str_contains(json_encode($theirs), 'ServerClosetAP'));
    nidb_t('reading the list writes nothing anywhere (every table\'s checksum is unchanged)', $checksums() === $before);

    $pdo->exec('DROP TABLE lan_nodes');
    $noScan = network_inventory_for_client($pdo, 1, 11, $clock);
    nidb_t('a source whose table is missing is left out, not an error', $noScan['counts']['Scan'] === 0 && $noScan['counts']['Milepost'] === 3);
} catch (Throwable $e) {
    $fails++;
    echo 'FAIL unexpected ' . get_class($e) . ': ' . $e->getMessage() . "\n";
} finally {
    try { if (isset($admin)) $admin->exec("DROP DATABASE IF EXISTS $quoted"); } catch (Throwable $e) {}
}
echo "\n$passes passed, $fails failed\n";
exit($fails === 0 ? 0 : 1);
