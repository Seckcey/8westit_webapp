<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/unifi_network.php';
require_once __DIR__ . '/../lib/unifi_view.php';
require_once __DIR__ . '/../lib/unifi_account_view.php';
function check(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); echo "ok $name\n"; }
function rejects(callable $call): bool { try { $call(); return false; } catch (Throwable $e) { return true; } }
function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
require_once __DIR__ . '/page_head_standin.php'; eval(page_head_source());   // the network head is mp_page_head()
// Load the account reader with an empty store dependency to keep this test independent of portal configuration.
$accountFixture = sys_get_temp_dir() . '/mp-unifi-reader-' . bin2hex(random_bytes(8));
if (!mkdir($accountFixture, 0700)) throw new RuntimeException('Cannot create account reader fixture');
try {
    file_put_contents($accountFixture . '/unifi_store.php', "<?php\n");
    copy(__DIR__ . '/../lib/unifi_account_store.php', $accountFixture . '/unifi_account_store.php');
    require $accountFixture . '/unifi_account_store.php';
} finally {
    if (is_file($accountFixture . '/unifi_account_store.php')) unlink($accountFixture . '/unifi_account_store.php');
    if (is_file($accountFixture . '/unifi_store.php')) unlink($accountFixture . '/unifi_store.php');
    rmdir($accountFixture);
}
$uuid = '11111111-1111-4111-8111-111111111111';
$config = ['credential_master_key_b64' => base64_encode(random_bytes(32))];
$row = ['tenant_id' => 1, 'client_id' => 11, 'console_id' => $uuid, 'public_ref' => str_repeat('a', 32)];
$key = 'synthetic-test-api-key';
$row['key_enc'] = unifi_seal($key, $row, $config);
check(unifi_open($row, $config) === $key && !str_contains($row['key_enc'], $key), 'encrypted key round trip');
foreach (['tenant_id' => 2, 'client_id' => 12, 'console_id' => str_replace('1', '2', $uuid), 'public_ref' => str_repeat('b', 32)] as $field => $value) {
    $altered = $row; $altered[$field] = $value;
    check(rejects(fn() => unifi_open($altered, $config)), 'ciphertext bound to ' . $field);
}
$altered = $row; $altered['key_enc'][40] = chr(ord($altered['key_enc'][40]) ^ 1);
check(rejects(fn() => unifi_open($altered, $config)), 'tampering refused');
check(unifi_console('https://unifi.ui.com/consoles/' . $uuid . '/network/default/dashboard') === $uuid, 'console URL parsed');
check(unifi_console('ABCDEFAB-1234-1234-1234-ABCDEFABCDEF') === 'abcdefab-1234-1234-1234-abcdefabcdef', 'console UUID canonicalized for unique site ownership');
$legacyConsole = str_repeat('a1', 28) . ':1234567890';
check(unifi_console('https://unifi.ui.com/consoles/' . $legacyConsole . '/network') === strtoupper($legacyConsole), 'older long console IDs accepted and canonicalized');
check(rejects(fn() => unifi_console(str_repeat('A', 64) . ':' . str_repeat('1', 20))), 'overlong console identifier refused before storage');
foreach (['https://evil.test/consoles/' . $uuid, 'https://user@unifi.ui.com/consoles/' . $uuid, '../x', 'http://127.0.0.1'] as $bad) check(rejects(fn() => unifi_console($bad)), 'invalid console refused');
foreach (['/v1/sites/' . $uuid . '/devices/../actions', '/v1/sites/' . $uuid . '/wifi/broadcasts', '/v1/sites?x=y', '//evil.test'] as $bad) check(rejects(fn() => unifi_read_url($uuid, $bad)), 'non-inventory path refused');
check(rejects(fn() => unifi_api_key("secret-key-secret\r\nInjected: true")), 'header injection refused');
$accountSite = ['siteId' => str_repeat('a', 32), 'hostId' => $uuid,
    'meta' => ['name' => '<script>site</script>'],
    'statistics' => ['counts' => ['totalDevice' => 5, 'offlineDevice' => 1, 'pendingUpdateDevice' => 2]],
    'permission' => 'admin', 'internalField' => 'never-store-me'];
$accountSites = unifi_account_sites(static fn(string $cursor): array => $cursor === ''
    ? ['data' => [$accountSite], 'nextToken' => 'page2:1']
    : ['data' => [['siteId' => str_repeat('b', 32), 'hostId' => $uuid, 'meta' => ['name' => 'Other']]]]);
check(count($accountSites) === 2 && $accountSites[0]['counts']['offlineDevice'] === 1, 'account discovery paginates and keeps bounded counts');
check(!str_contains(json_encode($accountSites), 'never-store-me'), 'account discovery omits raw provider fields');
check(rejects(fn() => unifi_account_sites(static fn() => ['data' => [$accountSite, $accountSite]])), 'duplicate account site refused');
check(rejects(fn() => unifi_account_sites(static fn() => ['data' => [$accountSite], 'nextToken' => 'repeat'])), 'repeated account cursor refused');
$namedSite = array_replace($accountSite, ['meta' => ['name' => 'default', 'desc' => "  Valley\n Farm  "]]);
$named = unifi_account_sites(static fn() => ['data' => [$namedSite]])[0];
check($named['name'] === 'Valley Farm' && $named['id'] === $accountSite['siteId'], 'site description wins without changing mapping identity');
foreach ([['desc' => '  ', 'name' => 'Office'], ['desc' => "\xff", 'name' => 'Office']] as $meta) {
    check(unifi_account_sites(static fn() => ['data' => [array_replace($accountSite, ['meta' => $meta])]])[0]['name'] === 'Office', 'empty or invalid description falls back to site name');
}
$hostId = 'abcdefab-1234-1234-1234-abcdefabcdef';
$host = ['id' => strtoupper($hostId), 'reportedState' => ['name' => '  Café <script>console</script>  ', 'ip' => 'omit-address'], 'userData' => ['token' => 'omit-token']];
$hostPages = [];
$hostNames = unifi_account_host_names(static function ($cursor) use ($host, $uuid, &$hostPages) {
    $hostPages[] = $cursor;
    return $cursor === '' ? ['data' => [$host], 'nextToken' => 'page:2'] : ['data' => [['id' => $uuid, 'reportedState' => null]]];
});
check($hostPages === ['', 'page:2'] && $hostNames[$hostId] === 'Café <script>console</script>' && $hostNames[$uuid] === '', 'host pages canonicalize exact identities and sanitize names');
$joined = unifi_account_discovery(static fn($cursor, $resource) => ['data' => $resource === 'sites'
    ? [array_replace($accountSite, ['hostId' => $hostId, 'meta' => ['name' => 'default']]), ['siteId' => str_repeat('b', 32), 'hostId' => $uuid, 'meta' => ['name' => 'Café <script>console</script>']]]
    : [$host]]);
check($joined[0]['host_name'] === 'Café <script>console</script>' && $joined[1]['host_name'] === '', 'console names join by canonical host ID only, never matching names');
check(!str_contains(json_encode($joined), 'omit-'), 'raw host addresses and user data never enter saved projection');
check(unifi_account_site_title($joined[0]) === $joined[0]['host_name'], 'default site uses matched console title');
check(unifi_account_site_title($named + ['host_name' => 'Short console']) === 'Valley Farm', 'meaningful site description remains the title');
foreach (['default', 'Default', '12345', 'Unnamed site', ''] as $generic) {
    check(unifi_account_site_title(['id' => 'site-12345678', 'name' => $generic]) === 'Site · 12345678', 'legacy generic title uses a distinct identity fallback');
}
check(rejects(fn() => unifi_account_host_names(static fn() => ['data' => [$host, $host]])), 'duplicate host identity rejected');
check(rejects(fn() => unifi_account_host_names(static fn() => ['data' => [['id' => '../invalid']]])), 'malformed host identity rejected');
check(rejects(fn() => unifi_account_host_names(static fn() => ['data' => [], 'nextToken' => 'repeat'])), 'repeated host cursor rejected');
$hostPageCount = 0;
check(rejects(function () use (&$hostPageCount): void { unifi_account_host_names(static function () use (&$hostPageCount) { return ['data' => [], 'nextToken' => 'page-' . ++$hostPageCount]; }); }) && $hostPageCount === 10, 'host discovery stops at ten pages');
check(rejects(fn() => unifi_account_discovery(static fn($cursor, $resource) => $resource === 'sites' ? ['data' => [$accountSite]] : throw new UnifiReadError('provider_unavailable'))), 'failed hosts read cannot return partial enriched discovery');
check(unifi_account_read_url('hosts', 'cursor&x=y') === 'https://api.ui.com/v1/hosts?pageSize=100&nextToken=cursor%26x%3Dy', 'host cursor is encoded on fixed destination');
foreach (['../hosts', 'https://other.test', 'hosts/actions'] as $resource) check(rejects(fn() => unifi_account_read_url($resource)), 'account resource outside read allowlist refused');
check(rejects(fn() => unifi_account_read_url('hosts', "bad\r\ncursor")), 'host cursor control characters refused');

$cronCalls = [];
$cronGet = static function (#[\SensitiveParameter] string $key, string $cursor, string $resource = 'sites') use (&$cronCalls): array {
    $cronCalls[] = [$key, $cursor, $resource];
    return ['data' => []];
};
$cronRequests = 78;
$cronRead = unifi_cron_account_reader($cronRequests, PHP_FLOAT_MAX, $cronGet);
$cronRead('hosts:2', $key, 'hosts');
$cronRead('sites:3', $key, 'sites');
check($cronCalls === [[$key, 'hosts:2', 'hosts'], [$key, 'sites:3', 'sites']], 'cron forwards the key, cursor and resource for both account reads');
check($cronRequests === 80, 'both account reads count toward the shared 80-request budget');
$expiredRequests = 0;
$expiredRead = unifi_cron_account_reader($expiredRequests, microtime(true) - 1, $cronGet);
foreach (['request 81' => $cronRead, 'an expired deadline' => $expiredRead] as $limit => $limitedRead) {
    $reason = null;
    try { $limitedRead('', $key, 'hosts'); } catch (UnifiReadError $e) { $reason = $e->reason; }
    check($reason === 'reader_budget', 'cron account reader reports reader_budget for ' . $limit);
}
check($cronRequests === 81 && $expiredRequests === 1 && count($cronCalls) === 2, 'both budget limits count the attempt and stop before the HTTP getter');

$page = static fn(array $data, int $offset = 0, ?int $total = null): array => ['offset' => $offset, 'count' => count($data), 'totalCount' => $total ?? count($data), 'data' => $data];
$one = ['id' => $uuid];
check(count(unifi_pages(fn() => $page([$one]), '/v1/sites', 200)) === 1, 'single complete page');
check(rejects(fn() => unifi_pages(fn() => $page([], 0, 2), '/v1/sites', 200)), 'empty partial page refused');
check(rejects(fn() => unifi_pages(fn() => $page([$one, $one]), '/v1/sites', 200)), 'duplicate IDs refused');
check(rejects(fn() => unifi_pages(fn() => $page([$one], 0, 201), '/v1/sites', 200)), 'oversized inventory refused');
$calls = 0;
check(rejects(function () use (&$calls, $page, $one): void {
    unifi_pages(function ($path, $offset) use (&$calls, $page, $one) { $calls++; return $page([$one], $offset, $calls === 1 ? 2 : 3); }, '/v1/sites', 200);
}), 'moving inventory cannot silently replace complete inventory');
$fakeProviderSecret = bin2hex(random_bytes(16));
$device = $one + ['name' => '<img src=x onerror=alert(1)>', 'state' => 'ONLINE', 'firmwareUpdatable' => false,
    'macAddress' => 'AA:BB:CC:DD:EE:FF', 'features' => ['gateway'], 'password' => $fakeProviderSecret, 'psk' => $fakeProviderSecret];
$snapshot = unifi_snapshot(fn($path) => $page(str_ends_with($path, '/devices') ? [$device] : []), $uuid);
check(!str_contains(json_encode($snapshot), $fakeProviderSecret) && $snapshot['devices'][0]['mac'] === 'aa:bb:cc:dd:ee:ff', 'allowlist omits provider secrets');

// Device uplinks come only from getAdoptedDeviceDetails (uplink.deviceId), read one device at a time.
$gw = '0a000000-0000-4000-8000-000000000001'; $sw = '0a000000-0000-4000-8000-000000000002'; $ap = '0a000000-0000-4000-8000-000000000003';
$base = 'https://api.ui.com/v1/connector/consoles/' . $uuid . '/proxy/network/integration';
check(unifi_read_url($uuid, '/v1/sites/' . $uuid . '/devices/' . $sw) === $base . '/v1/sites/' . $uuid . '/devices/' . $sw, 'device details read has a fixed path and no paging query');
check(rejects(fn() => unifi_read_url($uuid, '/v1/sites/' . $uuid . '/devices/' . $sw, 200)), 'device details read refuses paging');
foreach (['/v1/sites/' . $uuid . '/devices/' . $sw . '/actions', '/v1/sites/' . $uuid . '/devices/' . $sw . '/statistics/latest',
    '/v1/sites/' . $uuid . '/devices/' . $sw . '/interfaces/ports/1/actions', '/v1/sites/' . $uuid . '/devices/not-a-uuid',
    '/v1/sites/' . $uuid . '/devices/' . $sw . '?x=1', '/v1/sites/' . $uuid . '/clients/' . $sw, '/v1/pending-devices'] as $bad) {
    check(rejects(fn() => unifi_read_url($uuid, $bad)), 'device read outside the details allowlist refused');
}
$hostile = "Shop\u{202E}AP\x07<script>alert(1)</script>";
$listed = [
    ['id' => $gw, 'name' => 'Gateway', 'model' => 'UDM Pro', 'state' => 'ONLINE', 'firmwareUpdatable' => false, 'features' => ['gateway', 'switching']],
    ['id' => $sw, 'name' => 'Core switch', 'model' => 'USW 24', 'state' => 'ONLINE', 'firmwareUpdatable' => false, 'features' => ['switching']],
    ['id' => $ap, 'name' => $hostile, 'model' => 'AC Pro', 'state' => 'ONLINE', 'firmwareUpdatable' => true, 'features' => ['accessPoint']],
];
$details = [
    $gw => ['id' => $gw, 'name' => 'Gateway', 'configurationId' => $fakeProviderSecret, 'interfaces' => ['ports' => [['idx' => 1, 'state' => 'UP']]]],
    $sw => ['id' => $sw, 'uplink' => ['deviceId' => strtoupper($gw)], 'adoptedAt' => $fakeProviderSecret],
    $ap => ['id' => strtoupper($ap), 'uplink' => ['deviceId' => $sw, 'portIdx' => 7], 'password' => $fakeProviderSecret],
];
$detailReads = [];
$reader = static function (string $path, int $offset) use (&$detailReads, $page, $listed, &$details, $uuid): mixed {
    if (preg_match('~/devices/([0-9a-f-]{36})$~', $path, $m) === 1) {
        if ($offset !== 0) throw new RuntimeException('details read paged');
        $detailReads[] = $m[1];
        $d = $details[$m[1]] ?? null;
        if ($d instanceof Throwable) throw $d;
        return $d;
    }
    return $page(str_ends_with($path, '/devices') ? $listed : []);
};
$uplinked = unifi_snapshot($reader, $uuid, 1800000000);
$parents = array_column($uplinked['devices'], 'uplink_id', 'id');
check($uplinked['version'] === 2 && $uplinked['uplinks'] === ['status' => 'ok', 'observed_at' => gmdate('Y-m-d H:i:s', 1800000000), 'refresh_failure' => '']
    && $parents === [$gw => '', $sw => $gw, $ap => $sw], 'each device keeps its exact lower-case uplink parent');
check($detailReads === [$gw, $sw, $ap], 'one details read per listed device, after the inventory');
check(!str_contains(json_encode($uplinked), $fakeProviderSecret) && !str_contains(json_encode($uplinked), 'portIdx')
    && !str_contains(json_encode($uplinked), 'configurationId'), 'details bodies contribute only the uplink parent');
check($uplinked['devices'][2]['name'] === unifi_text($hostile) && !str_contains($uplinked['devices'][2]['name'], "\x07"), 'hostile device name stays sanitised text');

$expectFailure = static function (array $override, string $status, string $name) use ($reader, &$details, &$detailReads, $uuid): void {
    $saved = $details; $details = array_replace($details, $override); $detailReads = [];
    try { $snap = unifi_snapshot($reader, $uuid, 1800000000); } finally { $details = $saved; }
    check(count($snap['devices']) === 3 && count(array_filter(array_column($snap['devices'], 'uplink_id'))) === 0
        && $snap['uplinks'] === ['status' => $status, 'observed_at' => null, 'refresh_failure' => ''], $name);
};
$expectFailure([$ap => ['id' => $sw, 'uplink' => ['deviceId' => $gw]]], 'invalid_response', 'details for a different device keep the inventory and drop every uplink');
$expectFailure([$ap => ['id' => $ap, 'uplink' => ['deviceId' => '../' . $gw]]], 'invalid_response', 'malformed uplink parent is refused, never partly stored');
$expectFailure([$ap => ['id' => $ap, 'uplink' => $gw]], 'invalid_response', 'uplink that is not an object is refused');
$expectFailure([$ap => 'not an object'], 'invalid_response', 'non-object details body refused');
$expectFailure([$sw => new UnifiReadError('rate_limited')], 'rate_limited', 'rate-limited details read keeps the inventory and records why');
$expectFailure([$ap => new UnifiReadError('reader_budget')], 'reader_budget', 'request budget running out costs only the uplinks');
$details[$sw] = ['id' => $sw, 'uplink' => ['deviceId' => $sw]];
check(array_column(unifi_snapshot($reader, $uuid)['devices'], 'uplink_id', 'id')[$sw] === '', 'a device reported as its own parent has no uplink');
$details[$sw] = ['id' => $sw, 'uplink' => null];
check(array_column(unifi_snapshot($reader, $uuid)['devices'], 'uplink_id', 'id')[$sw] === '', 'null uplink means no reported parent');
$details[$sw] = ['id' => $sw, 'uplink' => ['deviceId' => $gw]];
check(rejects(fn() => unifi_snapshot(static fn(string $path, int $offset): array => str_ends_with($path, '/clients')
    ? throw new UnifiReadError('rate_limited') : $reader($path, $offset), $uuid)), 'an inventory page failure still fails the whole refresh');
$many = array_map(static fn(int $i): array => ['id' => sprintf('0b000000-0000-4000-8000-%012d', $i), 'state' => 'ONLINE', 'firmwareUpdatable' => false], range(1, MP_UNIFI_UPLINK_MAX_DEVICES + 1));
$manyReads = 0;
$big = unifi_snapshot(static function (string $path) use ($page, $many, &$manyReads): array {
    if (preg_match('~/devices/[0-9a-f-]{36}$~', $path) === 1) { $manyReads++; return []; }
    return $page(str_ends_with($path, '/devices') ? $many : []);
}, $uuid);
check($manyReads === 0 && $big['uplinks']['status'] === 'too_many_devices' && count($big['devices']) === MP_UNIFI_UPLINK_MAX_DEVICES + 1, 'large sites skip uplink reads instead of exceeding the request budget');

// A failed uplink read keeps the last complete set, with its older time, for devices still present.
$failed = unifi_snapshot(static fn(string $path, int $offset): array => preg_match('~/devices/[0-9a-f-]{36}$~', $path) === 1
    ? throw new UnifiReadError('rate_limited') : $reader($path, $offset), $uuid);
$kept = unifi_snapshot_keep_uplinks($failed, json_encode($uplinked));
check(array_column($kept['devices'], 'uplink_id', 'id') === [$gw => '', $sw => $gw, $ap => $sw]
    && $kept['uplinks'] === ['status' => 'ok', 'observed_at' => gmdate('Y-m-d H:i:s', 1800000000), 'refresh_failure' => 'rate_limited'], 'failed uplink refresh keeps the previous set and its time');
$older = $uplinked; $older['devices'] = array_values(array_filter($older['devices'], static fn(array $d): bool => $d['id'] !== $sw));
$older['devices'][] = ['id' => '0c000000-0000-4000-8000-000000000009', 'uplink_id' => $gw];
check(array_column(unifi_snapshot_keep_uplinks($failed, json_encode($older))['devices'], 'uplink_id', 'id') === [$gw => '', $sw => '', $ap => $sw],
    'only devices still in the inventory keep an old parent; new ones have none');
check(unifi_snapshot_keep_uplinks($uplinked, json_encode($failed)) === $uplinked, 'a successful uplink read always wins');
foreach ([null, '', '{bad', json_encode(['version' => 1, 'devices' => [], 'clients' => []]), json_encode($failed),
    json_encode(array_replace_recursive($uplinked, ['uplinks' => ['observed_at' => '2026-13-45 99:00:00']])),
    json_encode(array_replace_recursive($uplinked, ['uplinks' => ['status' => 'rate_limited']]))] as $previous) {
    check(unifi_snapshot_keep_uplinks($failed, $previous) === $failed, 'no usable previous uplink set means none is kept');
}

// Networks: the list (getNetworksOverviewPage) gives the ids; each GATEWAY or SWITCH network's private
// range comes from its own details read (getNetworkDetails, ipv4Configuration). Read at most hourly.
$n1 = '0d000000-0000-4000-8000-000000000001'; $n2 = '0d000000-0000-4000-8000-000000000002'; $n3 = '0d000000-0000-4000-8000-000000000003';
$n4 = '0d000000-0000-4000-8000-000000000004'; $n5 = '0d000000-0000-4000-8000-000000000005'; $n6 = '0d000000-0000-4000-8000-000000000006';
check(unifi_read_url($uuid, '/v1/sites/' . $uuid . '/networks') === $base . '/v1/sites/' . $uuid . '/networks?offset=0&limit=200', 'network list is a paged read');
check(unifi_read_url($uuid, '/v1/sites/' . $uuid . '/networks/' . $n1) === $base . '/v1/sites/' . $uuid . '/networks/' . $n1, 'network details read has a fixed path and no paging query');
check(rejects(fn() => unifi_read_url($uuid, '/v1/sites/' . $uuid . '/networks/' . $n1, 200)), 'network details read refuses paging');
foreach (['/v1/sites/' . $uuid . '/networks/' . $n1 . '/references', '/v1/sites/' . $uuid . '/networks/not-a-uuid',
    '/v1/sites/' . $uuid . '/networks/' . $n1 . '?x=1', '/v1/sites/' . $uuid . '/networks/', '/v1/networks'] as $bad) {
    check(rejects(fn() => unifi_read_url($uuid, $bad)), 'network read outside the allowlist refused');
}
$netList = [
    ['id' => strtoupper($n1), 'name' => 'Default', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 1, 'default' => true],
    ['id' => $n2, 'name' => 'Wi-Fi', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 4, 'default' => false],
    ['id' => $n3, 'name' => 'Cameras', 'management' => 'UNMANAGED', 'enabled' => true, 'vlanId' => 20, 'default' => false],
    ['id' => $n4, 'name' => 'Public DMZ', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 30, 'default' => false],
    ['id' => $n5, 'name' => $hostile, 'management' => 'SWITCH', 'enabled' => false, 'vlanId' => 3, 'default' => false],
    ['id' => $n6, 'name' => 'Odd', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 40, 'default' => false],
];
$netDetails = [
    $n1 => ['id' => $n1, 'name' => 'Default', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 1, 'zoneId' => $fakeProviderSecret,
        'ipv4Configuration' => ['autoScaleEnabled' => false, 'hostIpAddress' => '192.168.0.1', 'prefixLength' => 24,
            'dhcpConfiguration' => ['mode' => 'SERVER', 'leaseTimeSeconds' => 86400, 'note' => $fakeProviderSecret],
            'natOutboundIpAddressConfiguration' => [['wanInterfaceId' => $fakeProviderSecret]]]],
    $n2 => ['id' => $n2, 'name' => 'Wi-Fi', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 4,
        'ipv4Configuration' => ['autoScaleEnabled' => false, 'hostIpAddress' => '192.168.4.1', 'prefixLength' => 24]],
    $n4 => ['id' => $n4, 'name' => 'Public DMZ', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 30,
        'ipv4Configuration' => ['autoScaleEnabled' => false, 'hostIpAddress' => '203.0.113.1', 'prefixLength' => 29]],
    $n5 => ['id' => $n5, 'name' => $hostile, 'management' => 'SWITCH', 'enabled' => false, 'vlanId' => 3, 'deviceId' => $sw,
        'ipv4Configuration' => ['autoScaleEnabled' => false, 'hostIpAddress' => '10.20.3.1', 'prefixLength' => 22]],
    $n6 => ['id' => $n6, 'name' => 'Odd', 'management' => 'GATEWAY', 'enabled' => true, 'vlanId' => 40,
        'ipv4Configuration' => ['autoScaleEnabled' => false, 'hostIpAddress' => '192.168.40.1', 'prefixLength' => '24']],
];
$netReads = [];
$netReader = static function (string $path, int $offset) use (&$netReads, $page, &$netList, &$netDetails): mixed {
    $netReads[] = $path;
    if (preg_match('~/networks/([0-9a-f-]{36})$~', $path, $m) === 1) {
        if ($offset !== 0) throw new RuntimeException('network details read paged');
        $d = $netDetails[$m[1]] ?? null;
        if ($d instanceof Throwable) throw $d;
        return $d;
    }
    if (str_ends_with($path, '/networks')) return $page($netList);
    throw new RuntimeException('unexpected read');
};
$nets = unifi_networks($netReader, $uuid);
check($nets['status'] === 'ok' && array_column($nets['list'], 'cidr', 'id') === [$n1 => '192.168.0.0/24', $n5 => '10.20.0.0/22', $n2 => '192.168.4.0/24', $n3 => ''],
    'private ranges are canonical and sorted by VLAN, an unmanaged network has none, public and unreadable ones are dropped');
check($netReads === ['/v1/sites/' . $uuid . '/networks', '/v1/sites/' . $uuid . '/networks/' . $n1, '/v1/sites/' . $uuid . '/networks/' . $n2,
    '/v1/sites/' . $uuid . '/networks/' . $n4, '/v1/sites/' . $uuid . '/networks/' . $n5, '/v1/sites/' . $uuid . '/networks/' . $n6],
    'one details read per managed network, none for an unmanaged one');
$netJson = json_encode($nets);
check(!str_contains($netJson, $fakeProviderSecret) && !str_contains($netJson, 'dhcp') && !str_contains($netJson, 'zoneId')
    && !str_contains($netJson, '203.0.113') && !str_contains($netJson, 'deviceId'), 'only the allowlisted network fields are kept; DHCP, NAT, zones and public ranges never are');
check($nets['list'][1]['name'] === trim(unifi_text($hostile, 120)) && !str_contains($nets['list'][1]['name'], "\x07")
    && $nets['list'][1]['enabled'] === false && $nets['list'][1]['vlan_id'] === 3, 'a hostile network name stays sanitised text and a turned-off network is kept as off');
$goodDetail = ['id' => $n2, 'management' => 'GATEWAY', 'enabled' => true, 'name' => 'Wi-Fi',
    'ipv4Configuration' => ['autoScaleEnabled' => false, 'hostIpAddress' => '192.168.4.1', 'prefixLength' => 24]];
check(unifi_network_detail(array_replace($goodDetail, ['id' => strtoupper($n2)]), $n2)['cidr'] === '192.168.4.0/24', 'network ids compare case-blind and are kept lower-case');
check(unifi_network_detail(array_replace($goodDetail, ['vlanId' => 5000]), $n2)['vlan_id'] === null, 'an impossible VLAN is not kept');
check(unifi_network_detail(array_replace($goodDetail, ['ipv4Configuration' => ['hostIpAddress' => '172.16.0.1', 'prefixLength' => 12]]), $n2)['cidr'] === '172.16.0.0/12', 'a large private network keeps its exact range');
foreach ([
    ['enabled' => 'yes'], ['management' => 'ROUTER'], ['ipv4Configuration' => null], ['ipv4Configuration' => '192.168.4.0/24'],
    ['ipv4Configuration' => ['hostIpAddress' => '192.168.4.1', 'prefixLength' => 31]],
    ['ipv4Configuration' => ['hostIpAddress' => '192.168.4.1', 'prefixLength' => 7]],
    ['ipv4Configuration' => ['hostIpAddress' => '192.168.4.1', 'prefixLength' => '24']],
    ['ipv4Configuration' => ['hostIpAddress' => '192.168.004.001', 'prefixLength' => 24]],
    ['ipv4Configuration' => ['hostIpAddress' => '192.168.4.1/24', 'prefixLength' => 24]],
    ['ipv4Configuration' => ['hostIpAddress' => '169.254.1.1', 'prefixLength' => 16]],
    ['ipv4Configuration' => ['hostIpAddress' => '100.64.0.1', 'prefixLength' => 24]],
    ['ipv4Configuration' => ['hostIpAddress' => '127.0.0.1', 'prefixLength' => 8]],
    ['ipv4Configuration' => ['hostIpAddress' => '224.0.0.1', 'prefixLength' => 24]],
    ['ipv4Configuration' => ['hostIpAddress' => '192.168.0.1', 'prefixLength' => 15]],
    ['ipv4Configuration' => ['hostIpAddress' => 'fd00::1', 'prefixLength' => 24]],
] as $override) check(unifi_network_detail(array_replace($goodDetail, $override), $n2) === null, 'an unusable network is dropped');
check(rejects(fn() => unifi_network_detail(array_replace($goodDetail, ['id' => $n1]), $n2)) && rejects(fn() => unifi_network_detail('not an object', $n2)),
    'details for a different network, or no object at all, are refused outright');
$savedDetails = $netDetails; $netDetails[$n2] = $netDetails[$n1];
check(unifi_networks($netReader, $uuid) === ['status' => 'invalid_response', 'list' => []], 'a details body for another network fails the whole read, never part of it');
$netDetails = $savedDetails; $netDetails[$n4] = new UnifiReadError('rate_limited');
check(unifi_networks($netReader, $uuid) === ['status' => 'rate_limited', 'list' => []], 'a failed details read returns no networks and says why');
$netDetails = $savedDetails;
$manyNets = array_map(static fn(int $i): array => ['id' => sprintf('0e000000-0000-4000-8000-%012d', $i), 'name' => 'Net', 'management' => 'GATEWAY',
    'enabled' => true, 'vlanId' => $i + 1], range(1, MP_UNIFI_NETWORK_MAX + 1));
$savedList = $netList; $netList = $manyNets; $netReads = [];
check(unifi_networks($netReader, $uuid) === ['status' => 'too_many_networks', 'list' => []] && count($netReads) === 1, 'a site with too many networks is not read at all');
$netList = $savedList;
check(unifi_networks($netReader, '../x') === ['status' => 'invalid_request', 'list' => []], 'a malformed site id reads nothing');

$t0 = 1800000000;
$bare = ['version' => 2, 'devices' => [], 'clients' => [], 'uplinks' => ['status' => 'ok', 'observed_at' => null, 'refresh_failure' => '']];
$first = unifi_snapshot_networks($bare, $netReader, $uuid, null, $t0);
check($first['networks']['status'] === 'ok' && $first['networks']['observed_at'] === gmdate('Y-m-d H:i:s', $t0) && $first['networks']['refresh_failure'] === ''
    && $first['networks']['attempted_at'] === gmdate('Y-m-d H:i:s', $t0)
    && $first['networks']['site_id'] === $uuid && $first['networks']['list'] === $nets['list'], 'a complete read is saved with its time and site');
check(unifi_networks_block($first['networks'], $uuid) === $first['networks'] && unifi_networks_block(json_encode($first['networks']), $uuid) === $first['networks'],
    'a saved networks block passes the strict check, as an array or as JSON');
check($first['devices'] === [] && $first['version'] === 2, 'the networks step only adds its own block');
$netReads = [];
$carried = unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($first), $t0 + MP_UNIFI_NETWORK_REFRESH_SEC - 1);
check($netReads === [] && $carried['networks'] === $first['networks'], 'networks read less than an hour ago are carried forward without reading');
$netReads = [];
$again = unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($first), $t0 + MP_UNIFI_NETWORK_REFRESH_SEC);
check(count($netReads) === 6 && $again['networks']['observed_at'] === gmdate('Y-m-d H:i:s', $t0 + MP_UNIFI_NETWORK_REFRESH_SEC), 'after an hour the networks are read again');
$netReads = [];
unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($first), $t0 - 60);
check(count($netReads) === 6, 'a saved read time in the future is not trusted as fresh');
$otherSite = '0f000000-0000-4000-8000-000000000001'; $netReads = [];
$moved = unifi_snapshot_networks($bare, $netReader, $otherSite, json_encode($first), $t0 + 60);
check(count($netReads) === 6 && $moved['networks']['site_id'] === $otherSite, 'networks of another site are never carried over');
$notSupported = static fn(string $path, int $offset): array => throw new UnifiReadError('not_supported');
$kept = unifi_snapshot_networks($bare, $notSupported, $uuid, json_encode($first), $t0 + 7200);
check($kept['networks']['status'] === 'ok' && $kept['networks']['observed_at'] === gmdate('Y-m-d H:i:s', $t0)
    && $kept['networks']['attempted_at'] === gmdate('Y-m-d H:i:s', $t0 + 7200)
    && $kept['networks']['refresh_failure'] === 'not_supported' && $kept['networks']['list'] === $first['networks']['list']
    && unifi_networks_block($kept['networks'], $uuid) === $kept['networks'], 'a failed refresh keeps the last complete networks with their older time and says why');
$netReads = [];
$waiting = unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($kept), $t0 + 7200 + MP_UNIFI_NETWORK_RETRY_SEC - 1);
check(MP_UNIFI_NETWORK_RETRY_SEC === 1800 && $netReads === [] && $waiting['networks'] === $kept['networks'],
    'after a failed read the networks are not asked for again for 30 minutes');
$recovered = unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($kept), $t0 + 7200 + MP_UNIFI_NETWORK_RETRY_SEC);
check(count($netReads) === 6 && $recovered['networks']['refresh_failure'] === ''
    && $recovered['networks']['observed_at'] === gmdate('Y-m-d H:i:s', $t0 + 7200 + MP_UNIFI_NETWORK_RETRY_SEC), 'after 30 minutes they are read again and recover');
$budget = unifi_snapshot_networks($bare, static fn(string $path, int $offset): array => throw new UnifiReadError('reader_budget'), $uuid, json_encode($first), $t0 + 7200);
$netReads = [];
$afterBudget = unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($budget), $t0 + 7500);
check($budget['networks']['refresh_failure'] === 'reader_budget' && count($netReads) === 6 && $afterBudget['networks']['refresh_failure'] === '',
    'a read cut short by the worker\'s own budget tries again at the next refresh');
$netReads = [];
unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($kept), $t0 + 7100);
check(count($netReads) === 6, 'a failed-read time in the future never holds reading off');
$none = unifi_snapshot_networks($bare, $notSupported, $uuid, null, $t0);
check($none['networks'] === ['status' => 'not_supported', 'observed_at' => null, 'attempted_at' => gmdate('Y-m-d H:i:s', $t0), 'refresh_failure' => '',
    'site_id' => $uuid, 'list' => []] && unifi_networks_block($none['networks'], $uuid) === $none['networks'], 'with no complete read yet, a failure is recorded with no networks');
$netReads = [];
$noneWait = unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($none), $t0 + 300);
$noneRetry = unifi_snapshot_networks($bare, $netReader, $uuid, json_encode($none), $t0 + MP_UNIFI_NETWORK_RETRY_SEC);
check($noneWait['networks'] === $none['networks'] && count($netReads) === 6 && $noneRetry['networks']['status'] === 'ok',
    'with no complete read yet, a failure also waits 30 minutes before the next try');
$older = $first['networks']; unset($older['attempted_at']);
check(unifi_networks_block($older, $uuid)['attempted_at'] === null, 'a block saved before the try time existed is still read, with no try time');
$broken = unifi_snapshot_networks($bare, static fn(string $path, int $offset): array => throw new TypeError('bug'), $uuid, json_encode($first), $t0 + 7200);
check($broken['networks']['refresh_failure'] === 'invalid_response' && $broken['networks']['list'] === $first['networks']['list'],
    'an unexpected error in the networks step never fails the refresh and keeps the last list');
$entry = $first['networks']['list'][0];
foreach ([
    array_replace($first['networks'], ['site_id' => $otherSite]),
    array_replace($first['networks'], ['observed_at' => '2026-13-45 99:00:00']),
    array_replace($first['networks'], ['observed_at' => null]),
    array_replace($first['networks'], ['attempted_at' => '2026-13-45 99:00:00']),
    array_replace($first['networks'], ['attempted_at' => 1800000000]),
    array_replace($first['networks'], ['status' => 'not_supported']),
    array_replace($first['networks'], ['refresh_failure' => 'Bad Code']),
    array_replace($none['networks'], ['list' => [$entry]]),
    array_replace($first['networks'], ['list' => [$entry, $entry]]),
    array_replace($first['networks'], ['list' => [array_replace($entry, ['cidr' => '8.8.8.0/24'])]]),
    array_replace($first['networks'], ['list' => [array_replace($entry, ['cidr' => '192.168.0.1/24'])]]),
    array_replace($first['networks'], ['list' => [array_replace($entry, ['management' => 'UNMANAGED'])]]),
    array_replace($first['networks'], ['list' => [array_replace($entry, ['name' => "Office\x07"])]]),
    array_replace($first['networks'], ['list' => [array_replace($entry, ['vlan_id' => '1'])]]),
    array_replace($first['networks'], ['list' => [array_replace($entry, ['id' => strtoupper($entry['id'])])]]),
    array_replace($first['networks'], ['list' => array_fill(0, MP_UNIFI_NETWORK_MAX + 1, $entry)]),
    '{"site_id":', 42,
] as $tampered) check(unifi_networks_block($tampered, $uuid) === null, 'a saved networks block that is not exactly valid is ignored');

$viewRow = ['id' => 1, 'label' => '<script>bad()</script>', 'console_id' => $uuid, 'unifi_site_id' => $uuid,
    'available_sites_json' => '[]', 'snapshot_json' => json_encode($snapshot), 'is_enabled' => 1,
    'failure_code' => '', 'last_success_at' => '2020-01-01 00:00:00', 'local_site_id' => null, 'revision' => 1];
check(str_starts_with(unifi_view_status($viewRow), 'Stale'), 'old successful data visibly stale');
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [$viewRow], [], [], 'csrf', true, null); $html = ob_get_clean();
check(str_contains($html, 'Client location'), 'connection settings show the Client location label');
check(str_contains($html, 'Client-wide'), 'the location selector offers Client-wide');
check(!str_contains($html, 'Customer location'), 'connection settings omit the retired location label');
check(!str_contains($html, '<script>bad') && !str_contains($html, '<img src=x') && str_contains($html, '&lt;img'), 'provider names and labels escaped');
check(!str_contains($html, $key) && !str_contains($html, 'key_enc'), 'page does not display credentials');
$mapped = [['site' => $accountSites[0], 'last_success_at' => '2020-01-01 00:00:00', 'failure_code' => '']];
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [], [], [], 'csrf', true, null, $mapped); $html = ob_get_clean();
check(str_contains($html, '&lt;script&gt;site&lt;/script&gt;') && str_contains($html, 'Saved report · refresh needed'), 'mapped account site is escaped and stale status shown');
$now = 1800000000;
foreach ([null, 'invalid', gmdate('Y-m-d H:i:s', $now + 1), gmdate('Y-m-d H:i:s', $now - 901)] as $checked) {
    check(!unifi_view_recent($checked, '', $now), 'missing, invalid, future and expired observations are not recent');
}
check(unifi_view_recent(gmdate('Y-m-d H:i:s', $now - 900), '', $now), 'freshness boundary is inclusive');
check(!unifi_view_recent(gmdate('Y-m-d H:i:s', $now), 'access_denied', $now), 'failed discovery does not claim fresh evidence');
$viewRow['last_success_at'] = gmdate('Y-m-d H:i:s', $now + 1);
check(str_starts_with(unifi_view_status($viewRow, $now), 'Stale'), 'future inventory cannot claim a connection');
$viewRow['snapshot_json'] = null;
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [$viewRow], [], [], 'csrf', true, null); $html = ob_get_clean();
check(str_contains($html, 'No saved inventory yet.') && !str_contains($html, 'Reported online</span>'), 'no inventory has an explicit empty state, not zero online counts');
check(strpos($html, 'Connection settings for') < strpos($html, '>Remove connection<'), 'removal is grouped under connection settings');
$snapshot['clients'] = [['name' => 'Unknown address', 'type' => 'WIRED', 'ip' => '', 'mac' => '']];
$viewRow['snapshot_json'] = json_encode($snapshot);
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [$viewRow], [], [], 'csrf', true, null); $html = ob_get_clean();
check(str_contains($html, 'data-label="IP address">Not reported') && str_contains($html, 'data-label="MAC address">Not reported'), 'missing client addresses render explicit unknown fields');
$account = ['sites_json' => json_encode($accountSites), 'failure_code' => 'access_denied', 'last_success_at' => '2020-01-01 00:00:00'];
$maps = [['site_id' => $accountSites[0]['id'], 'client_id' => 11], ['site_id' => str_repeat('c', 32), 'client_id' => 12]];
$clients = [['id' => 11, 'name' => '<img src=x onerror=alert(1)>'], ['id' => 12, 'name' => 'Other client']];
ob_start(); render_unifi_account($account, $maps, $clients, true, true, null, 'csrf'); $html = ob_get_clean();
check(!str_contains($html, '<script>site') && !str_contains($html, '<img src=x') && str_contains($html, '&lt;img'), 'account view escapes site and client names including filter attributes');
check(str_contains($html, '<strong>1</strong><span>Mapped to clients') && str_contains($html, '<strong>1</strong><span>Need a client')
    && str_contains($html, '<strong>1</strong><span>Mapped sites missing'), 'missing sites do not inflate the discovered mapped total');
check(substr_count($html, 'data-provider-state="mapped"') === 1 && substr_count($html, 'data-provider-state="unmapped"') === 1
    && substr_count($html, 'data-provider-state="missing"') === 1, 'mapped, unmapped and missing sites remain separately reviewable');
check(str_contains($html, 'Latest discovery failed.') && !str_contains($html, 'Recent saved discovery'), 'account failure retains sites without claiming recent discovery');
check(str_contains($html, '<details class="provider-settings"><summary>Replace account key'), 'replacement key is collapsed on connected accounts');
check(substr_count($html, 'name="csrf"') === substr_count($html, '<form method="post"'), 'every rendered account action preserves CSRF');
ob_start(); render_unifi_account($account, [], [], true, true, null, 'csrf'); $html = ob_get_clean();
check(str_contains($html, 'No Milepost clients are available') && !str_contains($html, 'name="client_id"'), 'no-client state explains the next step without an unusable mapping form');
ob_start(); render_unifi_account(null, [], [], false, false, null, 'csrf'); $html = ob_get_clean();
check(str_contains($html, 'Not connected') && !str_contains($html, 'type="password"'), 'disabled setup has no credential form');
ob_start(); render_unifi_account(null, [], $clients, true, true, null, 'csrf'); $html = ob_get_clean();
check(str_contains($html, 'Verify and connect') && !str_contains($html, 'data-provider-directory'), 'first account setup shows only its actionable connection step');
$joined[0]['counts'] = [];
$joined[1]['name'] = 'default';
ob_start(); render_unifi_account(['sites_json' => json_encode($joined), 'failure_code' => '', 'last_success_at' => null], [], $clients, true, true, null, 'csrf'); $html = ob_get_clean();
check(substr_count($html, '<article class="unifi-account-site unifi-site-tile"') === 2 && str_contains($html, 'unifi-site-grid'), 'discovered sites render as individual responsive tiles');
check(str_contains($html, 'Café &lt;script&gt;console&lt;/script&gt;') && !str_contains($html, '<script>console'), 'friendly console titles are escaped in tiles and search attributes');
check(str_contains($html, 'Site · bbbbbbbb') && str_contains($html, 'Console name unavailable'), 'unmatched console shows explicit title fallback');
check(substr_count($html, 'class="unifi-count-unknown">Not reported') === 6 && !str_contains($html, '>Online<'), 'absent saved counts never imply zero or live health');
check(str_contains($html, 'name="site_id" value="' . $accountSite['siteId'] . '"') && str_contains($html, 'for="unifi-client-' . $accountSite['siteId'] . '"'), 'tile mapping retains exact site identity and labelled keyboard control');
$netView = ['id' => 2, 'label' => 'Office', 'console_id' => $uuid, 'unifi_site_id' => $uuid, 'available_sites_json' => '[]',
    'snapshot_json' => json_encode($first), 'is_enabled' => 1, 'failure_code' => '', 'last_success_at' => gmdate('Y-m-d H:i:s'),
    'local_site_id' => null, 'revision' => 1];
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [$netView], [], [], 'csrf', true, null); $html = ob_get_clean();
check(str_contains($html, 'Networks (4) · read every hour') && str_contains($html, '192.168.4.0/24') && str_contains($html, '10.20.0.0/22')
    && str_contains($html, 'No address range in UniFi') && str_contains($html, 'Turned off in UniFi')
    && !str_contains($html, '<script>alert(1)') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'saved networks render escaped, with their range, VLAN and state');
$netView['snapshot_json'] = json_encode($kept);
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [$netView], [], [], 'csrf', true, null); $html = ob_get_clean();
check(str_contains($html, e(unifi_networks_message('not_supported'))) && str_contains($html, '192.168.4.0/24'), 'a kept list still shows, with why the last read failed');
$netView['snapshot_json'] = json_encode($none);
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [$netView], [], [], 'csrf', true, null); $html = ob_get_clean();
check(str_contains($html, 'Networks (0)') && str_contains($html, e(unifi_networks_message('not_supported'))) && !str_contains($html, 'Networks in saved inventory'),
    'with no complete read, only the reason shows');
$netView['snapshot_json'] = json_encode(array_replace($first, ['networks' => array_replace($first['networks'], ['site_id' => $otherSite])]));
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [$netView], [], [], 'csrf', true, null); $html = ob_get_clean();
check(str_contains($html, 'have not been read yet') && !str_contains($html, '192.168.4.0/24'), 'networks saved for another site are never shown');
echo "UniFi unit and rendering checks passed.\n";

// Source navigation preserves role-specific destinations and isolates the display filter.
ob_start(); render_network_navigation(['id'=>11, 'name'=>'Example & Co'], 'scan', false); $techNav = ob_get_clean();
check(str_contains($techNav, 'network.php?client=11') && !str_contains($techNav, 'network_integrations.php') && !str_contains($techNav, 'unifi_network.php'), 'technician source strip exposes only the existing scan page');
check(str_contains($techNav, 'Example &amp; Co'), 'navigation escapes the client label');
ob_start(); render_network_navigation(['id'=>11, 'name'=>'Example'], 'unifi', true); $adminNav = ob_get_clean();
check(str_contains($adminNav, 'network_integrations.php?id=11') && str_contains($adminNav, '#network-how-title') && str_contains($adminNav, 'aria-current="page"'), 'admin source strip preserves the client across all sources');
check(str_contains($adminNav, '>Back to client</a>') && str_contains($techNav, '>Back to client</a>'), 'without the client\'s lead the network head keeps its Back button');
ob_start(); render_network_navigation(['id'=>11, 'name'=>'Example'], 'device_scan', true, '<div class="client-lead no-print">the client row</div>'); $ledNav = ob_get_clean();
check(substr_count($ledNav, '<div class="client-lead no-print">the client row</div>') === 1
    && strpos($ledNav, 'the client row') < strpos($ledNav, 'network-source-head') && strpos($ledNav, 'network-source-head') < strpos($ledNav, 'aria-label="Network sources"')
    && !str_contains($ledNav, 'Back to client') && str_contains($ledNav, 'href="network_device_scan.php?id=11" aria-current="page"'),
    'the client\'s lead comes first, then the network head without a Back button (the lead\'s crumb leads back), then the sources');
check(str_contains($ledNav, '<div class="page-head network-source-head"><div class="page-head-copy"><h1>Network: Example</h1></div></div>')
    && substr_count($ledNav, '<h1') === 1 && !str_contains($ledNav, '<h2') && !str_contains($ledNav, 'page-head-actions')
    && str_contains($adminNav, '<h1>Network: Example</h1></div><div class="page-head-actions"><a class="btn-ghost" href="client.php?id=11">Back to client</a></div>')
    && str_contains($techNav, '<h1>Network: Example &amp; Co</h1>'),
    'the network head is the one page head (mp_page_head): one h1, no crumbs of its own, Back to client as its action only without a lead');
$scanTree = ['Same display name'=>['192.0.2'=>[['client_id'=>11,'id'=>1],['client_id'=>22,'id'=>2]]]];
check(network_scan_tree_for_client($scanTree, 11) === ['Same display name'=>['192.0.2'=>[['client_id'=>11,'id'=>1]]]], 'scan filter uses client ids even with matching display names');
check(network_scan_tree_for_client($scanTree, 33) === [], 'client with no scans has no scan rows');
