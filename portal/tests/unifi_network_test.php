<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/unifi_network.php';
require_once __DIR__ . '/../lib/unifi_view.php';
require_once __DIR__ . '/../lib/unifi_account_view.php';
function check(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); echo "ok $name\n"; }
function rejects(callable $call): bool { try { $call(); return false; } catch (Throwable $e) { return true; } }
function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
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
$viewRow = ['id' => 1, 'label' => '<script>bad()</script>', 'console_id' => $uuid, 'unifi_site_id' => $uuid,
    'available_sites_json' => '[]', 'snapshot_json' => json_encode($snapshot), 'is_enabled' => 1,
    'failure_code' => '', 'last_success_at' => '2020-01-01 00:00:00', 'local_site_id' => null, 'revision' => 1];
check(str_starts_with(unifi_view_status($viewRow), 'Stale'), 'old successful data visibly stale');
ob_start(); render_unifi_page(['id' => 11, 'name' => 'Customer'], [$viewRow], [], [], 'csrf', true, null); $html = ob_get_clean();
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
echo "UniFi unit and rendering checks passed.\n";

// Source navigation preserves role-specific destinations and isolates the display filter.
ob_start(); render_network_navigation(['id'=>11, 'name'=>'Example & Co'], 'scan', false); $techNav = ob_get_clean();
check(str_contains($techNav, 'network.php?client=11') && !str_contains($techNav, 'network_integrations.php') && !str_contains($techNav, 'unifi_network.php'), 'technician source strip exposes only the existing scan page');
check(str_contains($techNav, 'Example &amp; Co'), 'navigation escapes the client label');
ob_start(); render_network_navigation(['id'=>11, 'name'=>'Example'], 'unifi', true); $adminNav = ob_get_clean();
check(str_contains($adminNav, 'network_integrations.php?id=11') && str_contains($adminNav, '#network-how-title') && str_contains($adminNav, 'aria-current="page"'), 'admin source strip preserves the client across all sources');
$scanTree = ['Same display name'=>['192.0.2'=>[['client_id'=>11,'id'=>1],['client_id'=>22,'id'=>2]]]];
check(network_scan_tree_for_client($scanTree, 11) === ['Same display name'=>['192.0.2'=>[['client_id'=>11,'id'=>1]]]], 'scan filter uses client ids even with matching display names');
check(network_scan_tree_for_client($scanTree, 33) === [], 'client with no scans has no scan rows');
