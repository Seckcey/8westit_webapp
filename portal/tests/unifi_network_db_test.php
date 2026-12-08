<?php
/** Real MySQL tests with synthetic customers only; explicit throwaway database required. */
declare(strict_types=1);
$host = getenv('MILEPOST_TEST_DB_HOST') ?: ''; $port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = getenv('MILEPOST_TEST_DB_USER') ?: ''; $pass = getenv('MILEPOST_TEST_DB_PASS') ?: '';
$base = getenv('MILEPOST_TEST_DB_NAME') ?: '';
if (!$host || !$user || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES' || !preg_match('/^[a-z0-9_]*test[a-z0-9_]*$/iD', $base)) exit(2);
$schema = $base . '_unifi'; if (strlen($schema) > 64) exit(2);
$root = sys_get_temp_dir() . '/mp-unifi-test-' . bin2hex(random_bytes(8));
mkdir($root . '/lib', 0700, true); mkdir($root . '/config', 0700, true);
register_shutdown_function(static function () use ($root): void {
    foreach (['lib', 'config'] as $dir) { foreach (glob($root . '/' . $dir . '/*') ?: [] as $file) unlink($file); rmdir($root . '/' . $dir); }
    rmdir($root);
});
function verify(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); echo "ok $name\n"; }
function denied(callable $f): bool { try { $f(); return false; } catch (Throwable $e) { return true; } }
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$dsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$admin = new PDO($dsn, $user, $pass, $opts);
$admin->exec("DROP DATABASE IF EXISTS `$schema`"); $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
try {
    $pdo = new PDO($dsn . ';dbname=' . $schema, $user, $pass, $opts);
    $pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_LOWER);
    $pdo->exec("SET time_zone='+00:00'");
    $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,status VARCHAR(20) NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL,name VARCHAR(100)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE sites(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL,name VARCHAR(100)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE network_devices(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,client_id INT UNSIGNED,site_id INT UNSIGNED,base_mac CHAR(17),device_status VARCHAR(20)) ENGINE=InnoDB");
    require_once __DIR__ . '/sql_file.php';
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-09-25_unifi_network.sql'));
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-09-25_unifi_account_sites.sql'));
    verify((int)$pdo->query('SELECT (SELECT COUNT(*) FROM unifi_connections) + (SELECT COUNT(*) FROM unifi_accounts) + (SELECT COUNT(*) FROM unifi_account_site_maps)')->fetchColumn() === 0,
        'both migrations create empty tables');
    verify((string)$pdo->query("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'unifi_connections' AND COLUMN_NAME = 'is_enabled'")->fetchColumn() === '0',
        'connections are disabled by default');
    $pdo->exec("INSERT INTO tenants VALUES (1,'active'),(2,'active')");
    $pdo->exec("INSERT INTO users VALUES (1,1),(2,2)");
    $pdo->exec("INSERT INTO clients VALUES (11,1,'First'),(12,1,'Second'),(21,2,'Other MSP')");
    $pdo->exec("INSERT INTO sites VALUES (111,11,'First site'),(121,12,'Second site'),(211,21,'Other site')");
    $pdo->exec("INSERT INTO network_devices VALUES (1,1,11,111,'aa:bb:cc:dd:ee:ff','reachable'),(2,1,12,121,'aa:bb:cc:dd:ee:ff','reachable'),(3,2,21,211,'aa:bb:cc:dd:ee:ff','reachable')");
    $config = ['enabled' => true, 'credential_master_key_b64' => base64_encode(random_bytes(32))];
    file_put_contents($root . '/config/config.php', '<?php return ' . var_export(['db' => ['host' => $host, 'port' => $port, 'name' => $schema, 'user' => $user, 'pass' => $pass, 'charset' => 'utf8mb4'], 'tenancy' => ['mode' => 'strict'], 'unifi_network' => $config], true) . ';');
    foreach (['bootstrap.php', 'tenancy.php', 'unifi_network.php', 'unifi_store.php', 'unifi_account_store.php'] as $file) copy(__DIR__ . '/../lib/' . $file, $root . '/lib/' . $file);
    require $root . '/lib/unifi_account_store.php';
    $console = '11111111-1111-4111-8111-111111111111'; $site = '22222222-2222-4222-8222-222222222222';
    $site2 = '33333333-3333-4333-8333-333333333333'; $device = '44444444-4444-4444-8444-444444444444';
    $page = static fn(array $data): array => ['offset' => 0, 'count' => count($data), 'totalCount' => count($data), 'data' => $data];
    $discover = fn() => $page([['id' => $site, 'name' => 'One', 'internalReference' => 'default'], ['id' => $site2, 'name' => 'Two', 'internalReference' => 'two']]);
    $input = ['label' => 'Main office', 'console' => $console, 'api_key' => bin2hex(random_bytes(32))];
    $a = tenant_scope(1, fn() => unifi_create($pdo, 11, 1, $input, $config, $discover));
    $b = tenant_scope(1, fn() => unifi_create($pdo, 12, 1, $input, $config, $discover));
    $c = tenant_scope(2, fn() => unifi_create($pdo, 21, 2, $input, $config, $discover));
    verify($a !== $b && $b !== $c, 'any customer can have an independent connection');
    tenant_scope(1, function () use ($pdo, $a, $b, $site, $site2): void {
        verify(count(unifi_connections($pdo, 11)) === 1 && !array_key_exists('key_enc', unifi_connections($pdo, 11)[0]), 'browser projection scoped and credential-free');
        verify(denied(fn() => unifi_connection($pdo, 12, $a)), 'same-MSP customer IDOR denied');
        verify(denied(fn() => unifi_disable($pdo, 12, $a)), 'same-MSP customer mutation denied');
        verify(denied(fn() => unifi_remove($pdo, 12, $a)), 'foreign customer removal denied');
        verify(denied(fn() => unifi_connections($pdo, 21)), 'cross-MSP customer denied');
        verify(denied(fn() => unifi_enable($pdo, 11, $a, $site, 121, 1)), 'foreign customer location denied');
        unifi_enable($pdo, 11, $a, $site, 111, 1);
        verify(denied(fn() => unifi_enable($pdo, 12, $b, $site, 121, 1)), 'one provider site cannot be assigned to two customers in an MSP');
        unifi_enable($pdo, 12, $b, $site2, 121, 1);
        verify(unifi_snmp_matches($pdo, 11, 111)['aa:bb:cc:dd:ee:ff'] === 1, 'MAC reconciliation stays in customer and location');
        $pdo->exec("INSERT INTO network_devices VALUES (4,1,11,111,'aa:bb:cc:dd:ee:ff','reachable')");
        verify(unifi_snmp_matches($pdo, 11, 111)['aa:bb:cc:dd:ee:ff'] === null, 'ambiguous MAC never attaches the wrong history');
        $pdo->exec("DELETE FROM network_devices WHERE id=4");
    });
    tenant_scope(2, function () use ($pdo, $a, $c, $site): void {
        verify(denied(fn() => unifi_connection($pdo, 21, $a)), 'foreign connection ID denied');
        unifi_enable($pdo, 21, $c, $site, 211, 1);
    });
    $inventory = fn(string $path) => $page(str_ends_with($path, '/devices') ? [['id' => $device, 'name' => 'AP', 'state' => 'ONLINE', 'firmwareUpdatable' => true, 'macAddress' => 'aa:bb:cc:dd:ee:ff']] : []);
    tenant_scope(1, function () use ($pdo, $a, $c, $site, $site2, $config, $inventory, $discover): void {
        verify(unifi_sync_one($pdo, unifi_connection($pdo, 11, $a), $config, $inventory), 'complete inventory persisted');
        $saved = unifi_connection($pdo, 11, $a);
        verify($saved['last_success_at'] !== null && $saved['failure_code'] === '', 'successful verification timestamp recorded');
        $pdo->exec("UPDATE unifi_connections SET next_sync_at=NULL WHERE id=$a");
        verify(!unifi_sync_one($pdo, unifi_connection($pdo, 11, $a), $config, fn() => throw new UnifiReadError('access_denied')), 'expired key fails refresh');
        $failed = unifi_connection($pdo, 11, $a);
        verify($failed['snapshot_json'] === $saved['snapshot_json'] && $failed['last_success_at'] === $saved['last_success_at'] && $failed['failure_code'] === 'access_denied', 'failed refresh preserves last known inventory and timestamp');
        // Uplinks: a refresh whose details reads fail still saves the inventory and keeps the saved parents.
        $gateway = '55555555-5555-4555-8555-555555555555'; $ap = '44444444-4444-4444-8444-444444444444';
        $listed = [['id' => $gateway, 'name' => 'Gateway', 'state' => 'ONLINE', 'firmwareUpdatable' => false, 'features' => ['gateway']],
            ['id' => $ap, 'name' => 'AP', 'state' => 'ONLINE', 'firmwareUpdatable' => true, 'macAddress' => 'aa:bb:cc:dd:ee:ff']];
        $details = static fn(bool $fail) => static function (string $path) use ($fail, $listed, $gateway, $ap): array {
            $page = static fn(array $data): array => ['offset' => 0, 'count' => count($data), 'totalCount' => count($data), 'data' => $data];
            if (preg_match('~/devices/([0-9a-f-]{36})$~', $path, $m) === 1) {
                if ($fail) throw new UnifiReadError('rate_limited');
                return $m[1] === $ap ? ['id' => $ap, 'uplink' => ['deviceId' => $gateway]] : ['id' => $gateway];
            }
            return $page(str_ends_with($path, '/devices') ? $listed : []);
        };
        $pdo->exec("UPDATE unifi_connections SET next_sync_at=NULL WHERE id=$a");
        verify(unifi_sync_one($pdo, unifi_connection($pdo, 11, $a), $config, $details(false)), 'inventory with uplinks persisted');
        $withUplinks = json_decode(unifi_connection($pdo, 11, $a)['snapshot_json'], true);
        verify($withUplinks['uplinks']['status'] === 'ok' && array_column($withUplinks['devices'], 'uplink_id', 'id') === [$gateway => '', $ap => $gateway], 'saved snapshot records each uplink parent');
        $pdo->exec("UPDATE unifi_connections SET next_sync_at=NULL WHERE id=$a");
        verify(unifi_sync_one($pdo, unifi_connection($pdo, 11, $a), $config, $details(true)), 'failed uplink reads do not fail the inventory refresh');
        $kept = json_decode(unifi_connection($pdo, 11, $a)['snapshot_json'], true);
        // MySQL's JSON type reorders object keys, so compare fields, not array order.
        verify($kept['uplinks']['status'] === 'ok' && $kept['uplinks']['refresh_failure'] === 'rate_limited'
            && is_string($withUplinks['uplinks']['observed_at']) && $kept['uplinks']['observed_at'] === $withUplinks['uplinks']['observed_at']
            && array_column($kept['devices'], 'uplink_id', 'id')[$ap] === $gateway, 'saved uplinks survive a failed uplink read with their older time');
        // Networks: read after the inventory, at most hourly; a failed network read keeps the saved list.
        $net = '66666666-6666-4666-8666-666666666666';
        $withNetworks = static fn(bool $fail): callable => static function (string $path, int $offset = 0) use ($fail, $inventory, $net): array {
            $page = static fn(array $data): array => ['offset' => 0, 'count' => count($data), 'totalCount' => count($data), 'data' => $data];
            if (str_contains($path, '/networks')) {
                if ($fail) throw new UnifiReadError('not_supported');
                if (str_ends_with($path, '/networks')) return $page([['id' => $net, 'name' => 'Wi-Fi', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 4]]);
                return ['id' => $net, 'name' => 'Wi-Fi', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 4,
                    'ipv4Configuration' => ['autoScaleEnabled' => false, 'hostIpAddress' => '192.168.4.1', 'prefixLength' => 24]];
            }
            return $inventory($path);
        };
        $age = static fn() => $pdo->exec("UPDATE unifi_connections SET next_sync_at=NULL,
            snapshot_json=JSON_SET(snapshot_json,'$.networks.observed_at','2000-01-01 00:00:00') WHERE id=$a");
        $age();
        verify(unifi_sync_one($pdo, unifi_connection($pdo, 11, $a), $config, $withNetworks(false)), 'inventory with networks persisted');
        $block = unifi_networks_block(json_decode(unifi_connection($pdo, 11, $a)['snapshot_json'], true)['networks'] ?? null, $site);
        verify($block !== null && $block['refresh_failure'] === '' && $block['observed_at'] !== '2000-01-01 00:00:00'
            && array_column($block['list'], 'cidr', 'id') === [$net => '192.168.4.0/24'], 'saved snapshot holds the site networks and passes the strict check');
        // An identical refresh within the same second changes no column, and MySQL reports 0 changed rows,
        // which unifi_sync_one() reads as a lost race. Age the success time so this refresh changes it.
        $pdo->exec("UPDATE unifi_connections SET next_sync_at=NULL, last_success_at=last_success_at-INTERVAL 1 MINUTE WHERE id=$a");
        verify(unifi_sync_one($pdo, unifi_connection($pdo, 11, $a), $config, $withNetworks(true)), 'networks read within the hour are not read again');
        verify(unifi_networks_block(json_decode(unifi_connection($pdo, 11, $a)['snapshot_json'], true)['networks'] ?? null, $site) === $block, 'and are carried forward unchanged');
        $age();
        verify(unifi_sync_one($pdo, unifi_connection($pdo, 11, $a), $config, $withNetworks(true)), 'a failed networks read does not fail the inventory refresh');
        $keptNetworks = unifi_networks_block(json_decode(unifi_connection($pdo, 11, $a)['snapshot_json'], true)['networks'] ?? null, $site);
        verify($keptNetworks !== null && $keptNetworks['refresh_failure'] === 'not_supported' && $keptNetworks['observed_at'] === '2000-01-01 00:00:00'
            && array_column($keptNetworks['list'], 'cidr', 'id') === [$net => '192.168.4.0/24'], 'saved networks survive a failed networks read with their older time');
        // Tenant 2 has its own connection to the very same UniFi site. Its networks read lands under its
        // own connection only: this client's saved networks, and what its page is given, never change.
        $mine = unifi_connection($pdo, 11, $a)['snapshot_json'];
        $theirs = '77777777-7777-4777-8777-777777777777';
        $otherTenant = static function (string $path, int $offset = 0) use ($inventory, $theirs): array {
            $page = static fn(array $data): array => ['offset' => 0, 'count' => count($data), 'totalCount' => count($data), 'data' => $data];
            if (str_ends_with($path, '/networks')) return $page([['id' => $theirs, 'name' => 'Theirs', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 9]]);
            if (str_contains($path, '/networks/')) return ['id' => $theirs, 'name' => 'Theirs', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 9,
                'ipv4Configuration' => ['autoScaleEnabled' => false, 'hostIpAddress' => '10.99.0.1', 'prefixLength' => 24]];
            return $inventory($path);
        };
        tenant_unbind();
        try {
            tenant_scope(2, function () use ($pdo, $c, $config, $otherTenant): void {
                $pdo->exec("UPDATE unifi_connections SET next_sync_at=NULL WHERE id=$c");
                verify(unifi_sync_one($pdo, unifi_connection($pdo, 21, $c), $config, $otherTenant)
                    && str_contains((string)unifi_connection($pdo, 21, $c)['snapshot_json'], '10.99.0.0/24'), 'another tenant reads the same UniFi site\'s networks into its own connection');
            });
        } finally { tenant_bind(1); }
        verify(unifi_connection($pdo, 11, $a)['snapshot_json'] === $mine
            && !str_contains(json_encode(unifi_connections($pdo, 11), JSON_UNESCAPED_SLASHES), '10.99.0.0/24')
            && str_contains(json_encode(unifi_connections($pdo, 11), JSON_UNESCAPED_SLASHES), '192.168.4.0/24'),
            'this client\'s saved networks and its page\'s data never change or show another tenant\'s network');
        $saved = unifi_connection($pdo, 11, $a);
        $pdo->exec("UPDATE unifi_connections SET next_sync_at=NULL WHERE id=$a");
        $race = function (string $path) use ($pdo, $a, $inventory): array { static $once = false; if (!$once) { unifi_disable($pdo, 11, $a); $once = true; } return $inventory($path); };
        verify(!unifi_sync_one($pdo, unifi_connection($pdo, 11, $a), $config, $race), 'disable during request rejects delayed result');
        $paused = unifi_connection($pdo, 11, $a);
        verify((int)$paused['is_enabled'] === 0 && $paused['snapshot_json'] === $saved['snapshot_json'], 'pause retains history');
        unifi_rotate($pdo, 11, $a, 'replacement-synthetic-key', $config, $discover);
        $rotated = unifi_connection($pdo, 11, $a);
        verify((int)$rotated['is_enabled'] === 0 && unifi_open($rotated, $config) === 'replacement-synthetic-key', 'rotation encrypted and paused');
        // Release the second synthetic connection's site, then verify reassignment clears stale data.
        $pdo->exec("UPDATE unifi_connections SET unifi_site_id=NULL,is_enabled=0 WHERE client_id=12");
        unifi_enable($pdo, 11, $a, $site2, 111, (int)$rotated['revision']);
        verify(unifi_connection($pdo, 11, $a)['snapshot_json'] === null, 'site change cannot display former site data');
        $siteManagerId = str_repeat('a', 32);
        $accountRead = static fn(string $cursor, string $resource) => ['data' => $resource === 'sites'
            ? [['siteId' => $siteManagerId, 'hostId' => '11111111-1111-4111-8111-111111111111',
                'meta' => ['name' => 'default'], 'statistics' => ['counts' => ['totalDevice' => 3]]]]
            : [['id' => '11111111-1111-4111-8111-111111111111', 'reportedState' => ['name' => 'Main office']]]];
        unifi_account_save($pdo, 1, 'synthetic-account-key', $config, $accountRead);
        $account = unifi_account_record($pdo);
        verify($account !== null && !array_key_exists('key_enc', $account), 'tenant account browser projection excludes credential');
        unifi_account_map($pdo, $siteManagerId, 11, 1);
        verify(count(unifi_account_client_sites($pdo, 11)) === 1 && unifi_account_client_sites($pdo, 12) === [], 'site mapping isolates same-MSP customers');
        verify(denied(fn() => unifi_account_map($pdo, $siteManagerId, 12, 1)), 'one account site cannot silently move clients');
        verify(denied(fn() => unifi_account_map($pdo, str_repeat('b', 32), 12, 1)), 'unknown site cannot be mapped');
        verify(denied(fn() => unifi_account_save($pdo, 1, 'another-synthetic-key', $config, static fn($cursor, $resource) => $resource === 'hosts'
            ? $accountRead($cursor, $resource) : ['data' => [
                ['siteId' => str_repeat('b', 32), 'hostId' => '11111111-1111-4111-8111-111111111111']]])), 'key rotation cannot orphan mapped site');
        verify(unifi_account_open(unifi_account_record($pdo, true), $config) === 'synthetic-account-key', 'rejected rotation preserves account credential');
        $beforeDiscovery = unifi_account_record($pdo, true);
        $beforeMappings = unifi_account_mappings($pdo);
        unifi_account_refresh($pdo, $config, static fn($cursor, $key, $resource) => $accountRead($cursor, $resource));
        $enriched = unifi_account_record($pdo, true);
        verify(json_decode($enriched['sites_json'], true)[0]['host_name'] === 'Main office', 'complete discovery saves exact matched console name');
        verify($enriched['key_enc'] === $beforeDiscovery['key_enc'] && $enriched['revision'] === $beforeDiscovery['revision']
            && unifi_account_mappings($pdo) === $beforeMappings, 'name refresh preserves encrypted key revision and mappings');
        verify(denied(fn() => unifi_account_refresh($pdo, $config, static fn($cursor, $key, $resource) => $resource === 'sites'
            ? $accountRead($cursor, $resource) : throw new UnifiReadError('provider_unavailable'))), 'host failure after successful site read fails discovery');
        $hostFailure = unifi_account_record($pdo, true);
        verify($hostFailure['sites_json'] === $enriched['sites_json'] && $hostFailure['last_success_at'] === $enriched['last_success_at']
            && $hostFailure['failure_code'] === 'provider_unavailable' && unifi_account_mappings($pdo) === $beforeMappings,
            'host failure preserves complete saved inventory timestamp and assignments while exposing failure');
        verify(denied(fn() => unifi_account_refresh($pdo, $config, static fn() => throw new UnifiReadError('access_denied'))), 'failed account refresh reported');
        verify(count(unifi_account_client_sites($pdo, 11)) === 1 && unifi_account_record($pdo)['failure_code'] === 'access_denied', 'failed account refresh retains mapped snapshot');
        verify(denied(fn() => unifi_account_refresh($pdo, $config, static fn() => ['data' => []])), 'empty account refresh is unavailable');
        verify(count(unifi_account_client_sites($pdo, 11)) === 1 && unifi_account_record($pdo)['failure_code'] === 'access_denied', 'empty refresh retains mapped snapshot');

        $cronRequests = 0;
        $cronResources = [];
        $cronGet = static function (#[\SensitiveParameter] string $key, string $cursor, string $resource = 'sites') use (&$cronResources, $accountRead): array {
            $cronResources[] = $resource;
            return $accountRead($cursor, $resource);
        };
        unifi_account_refresh($pdo, $config, unifi_cron_account_reader($cronRequests, PHP_FLOAT_MAX, $cronGet));
        verify(in_array('hosts', $cronResources, true) && unifi_account_record($pdo)['failure_code'] === '',
            'cron account refresh reads hosts and clears the previous failure');

        unifi_account_unmap($pdo, $siteManagerId);
        verify(unifi_account_client_sites($pdo, 11) === [], 'explicit unmap removes only the assignment');
        $pdo->exec("UPDATE tenants SET status='suspended' WHERE id=1");
        verify(denied(fn() => unifi_connections($pdo, 11)), 'suspended tenant cannot read connection');
    });
    echo "UniFi customer isolation and lifecycle checks passed.\n";
} finally { $admin->exec("DROP DATABASE IF EXISTS `$schema`"); }
