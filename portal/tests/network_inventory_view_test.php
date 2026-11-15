<?php
/**
 * Pure tests for the "All devices" page's address and markup (network_inventory_view.php). No database,
 * no config: the list comes from the real merge over fixture sightings.
 *
 *   php portal/tests/network_inventory_view_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
require_once __DIR__ . '/page_head_standin.php'; eval(page_head_source());   // the network head is mp_page_head()
require __DIR__ . '/../lib/network_inventory_view.php';

$pass = 0; $fail = 0;
function nv_t(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}
function nv_html(array $client, array $list, string $seen = '', string $lead = '', bool $failed = false): string
{
    ob_start(); render_network_inventory_page($client, $list, $seen, $lead, $failed); return (string)ob_get_clean();
}

/* 1. The address. */
nv_t('the page is id=<client>, or id=<client>&seen=<a source>',
    network_inventory_request(['id' => '11'], 'id=11') === ['id' => 11, 'seen' => '']
    && network_inventory_request(['id' => '11', 'seen' => 'SNMP'], 'id=11&seen=SNMP') === ['id' => 11, 'seen' => 'SNMP']
    && network_inventory_request(['id' => '11', 'seen' => 'UniFi'], null) === ['id' => 11, 'seen' => 'UniFi']);
nv_t('anything else is no page: another order, an unknown source, an extra, duplicate or encoded field, a bad id',
    network_inventory_request(['seen' => 'SNMP', 'id' => '11'], 'seen=SNMP&id=11') === null
    && network_inventory_request(['id' => '11', 'seen' => 'Westy'], 'id=11&seen=Westy') === null
    && network_inventory_request(['id' => '11', 'seen' => 'snmp'], 'id=11&seen=snmp') === null
    && network_inventory_request(['id' => '11', 'x' => '1'], 'id=11&x=1') === null
    && network_inventory_request(['id' => '11', 'seen' => 'Scan'], 'id=11&seen=Scan&seen=Scan') === null
    && network_inventory_request(['id' => '11'], 'id=%311') === null && network_inventory_request(['id' => '011'], 'id=011') === null
    && network_inventory_request(['id' => ['11']], null) === null && network_inventory_request(['id' => '0'], 'id=0') === null
    && network_inventory_request([], '') === null && network_inventory_request(['id' => '12345678901'], 'id=12345678901') === null
    && network_inventory_request(['id' => '11', 'seen' => ['SNMP']], null) === null);
nv_t('the address carries the filter', network_inventory_path(11) === 'network_inventory.php?id=11'
    && network_inventory_path(11, 'UniFi') === 'network_inventory.php?id=11&seen=UniFi');

/* 2. The list. */
$now = (new DateTimeImmutable('2026-11-14 12:00:00', new DateTimeZone('UTC')))->getTimestamp();
$fresh = '2026-11-14 11:50:00';
$sightings = [
    ['source' => 'computer', 'ref' => '7', 'name' => 'FRONT-DESK', 'ip' => '10.0.0.30', 'seen_at' => $fresh, 'online' => true, 'kind' => 'computer', 'agent_id' => 7],
    ['source' => 'computer', 'ref' => '7', 'name' => 'FRONT-DESK', 'mac' => 'aa:bb:cc:00:00:07', 'seen_at' => $fresh, 'online' => true, 'kind' => 'computer', 'agent_id' => 7],
    ['source' => 'unifi_client', 'ref' => '3:x', 'name' => 'laptop', 'mac' => 'aa:bb:cc:00:00:07', 'ip' => '10.0.4.30', 'seen_at' => $fresh, 'online' => true,
        'details' => ['connection' => 'WIRELESS']],
    ['source' => 'snmp', 'ref' => '5', 'name' => '<script>alert(1)</script>', 'mac' => 'aa:bb:cc:00:00:02', 'ip' => '10.0.0.2', 'seen_at' => '2026-11-10 08:00:00',
        'online' => false, 'kind' => 'network_device', 'details' => ['vendor' => 'Ubi"quiti', 'model' => 'U6 & co']],
    ['source' => 'unifi_device', 'ref' => '3:y', 'name' => 'Closet AP', 'mac' => 'aa:bb:cc:00:00:02', 'ip' => '10.0.0.2', 'seen_at' => $fresh, 'online' => false,
        'kind' => 'access_point', 'details' => ['update' => 'Firmware update available']],
    ['source' => 'scan', 'ref' => '9', 'name' => '', 'ip' => '10.0.0.77', 'seen_at' => $fresh, 'online' => true, 'kind' => 'unknown',
        'details' => ['os_guess' => 'windows?', 'open_ports' => '445,3389']],
];
$list = network_inventory_merge($sightings, $now);
$client = ['id' => 11, 'name' => 'Rocky & Point'];
$html = nv_html($client, $list, '', '<div class="client-lead no-print">lead</div>');
nv_t('the client\'s row leads, then the network head, then the sources with All devices first and marked',
    strpos($html, 'client-lead') < strpos($html, 'network-source-head') && strpos($html, 'network-source-head') < strpos($html, 'aria-label="Network sources"')
    && str_contains($html, '<a href="network_inventory.php?id=11" aria-current="page">All devices</a>')
    && strpos($html, '>All devices</a>') < strpos($html, '>Monitored devices</a>') && str_contains($html, 'Network: Rocky &amp; Point'));
nv_t('the filter shows each source with its count, All marked', str_contains($html, '<a href="network_inventory.php?id=11" aria-current="true">All <b>3</b></a>')
    && str_contains($html, '<a href="network_inventory.php?id=11&amp;seen=SNMP">SNMP <b>1</b></a>')
    && str_contains($html, '<a href="network_inventory.php?id=11&amp;seen=UniFi">UniFi <b>2</b></a>')
    && str_contains($html, '<a href="network_inventory.php?id=11&amp;seen=Milepost">Milepost <b>1</b></a>')
    && str_contains($html, '<a href="network_inventory.php?id=11&amp;seen=Scan">Scan <b>1</b></a>'));
nv_t('a phone shows each device as a card (the shared stacked table)', str_contains($html, '<table class="grid" data-phone="stack">')
    && substr_count($html, '<tr>') === 4);
nv_t('a Milepost computer\'s name opens the computer, and its UniFi sighting is in its row',
    str_contains($html, '<th scope="row"><a href="agent.php?id=7">FRONT-DESK</a></th>') && str_contains($html, '<span class="tag">Milepost computer</span>')
    && str_contains($html, '<a class="tag" href="unifi_network.php?id=11">UniFi<span class="sr-only"> record of FRONT-DESK</span></a>')
    && str_contains($html, '<dt>Connection</dt><dd>Wi-Fi</dd>') && str_contains($html, '<dt>Other address</dt><dd>10.0.4.30</dd>'));
nv_t('every device string is escaped, and the SNMP record link points at the saved device',
    !str_contains($html, '<script>alert') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;')
    && str_contains($html, 'Ubi&quot;quiti') && str_contains($html, 'U6 &amp; co')
    && str_contains($html, '<a class="tag" href="network_integrations.php?id=11#network-device-5">SNMP<span class="sr-only"> record of &lt;script&gt;'));
nv_t('an offline device says when it was last seen; an online one says Online',
    str_contains($html, '<span class="tag">Offline</span>') && str_contains($html, 'Last seen 2026-11-14 11:50 UTC')
    && str_contains($html, '<span class="tag tag-done">Online</span>'));
nv_t('an unnamed scan row shows its address quietly, with the scan\'s guesses in words',
    str_contains($html, '<th scope="row"><span class="muted">10.0.0.77</span></th>') && str_contains($html, '<dd>Probably Windows</dd>')
    && str_contains($html, '<dt>Open ports</dt><dd>445, 3389</dd>') && str_contains($html, '<a class="tag" href="network.php?client=11">Scan'));
nv_t('types are named in sentence case', str_contains($html, '<span class="tag">Access point</span>') && str_contains($html, '<span class="tag">Unknown</span>')
    && str_contains($html, '<dt>Updates</dt><dd>Firmware update available</dd>'));
nv_t('the page has no form, no script and no export', !str_contains($html, '<form') && !str_contains($html, '<script') && !str_contains($html, 'csv'));

/* 3. The cap, the filter and the empty states. */
$many = [];
for ($i = 1; $i <= 1003; $i++) $many[] = ['source' => 'scan', 'ref' => (string)$i, 'ip' => sprintf('10.1.%d.%d', intdiv($i, 256), $i % 256), 'seen_at' => $fresh];
$capped = nv_html($client, network_inventory_merge($many, $now));
nv_t('more than 1,000 devices: the first 1,000 are listed, and the page says how many there are',
    str_contains($capped, 'Showing the first 1,000 of 1,003 devices.') && substr_count($capped, '<tr>') === 1001);
$onlySnmp = nv_html($client, network_inventory_merge($sightings, $now, 'SNMP'), 'SNMP');
nv_t('a filter marks its source and lists only what it saw', str_contains($onlySnmp, '<a href="network_inventory.php?id=11&amp;seen=SNMP" aria-current="true">SNMP <b>1</b></a>')
    && str_contains($onlySnmp, '<a href="network_inventory.php?id=11">All <b>3</b></a>') && substr_count($onlySnmp, '<tr>') === 2);
$noneSeen = nv_html($client, network_inventory_merge(array_slice($sightings, 5), $now, 'SNMP'), 'SNMP');
nv_t('a filter with nothing in it says so and leads back to all devices', str_contains($noneSeen, 'No device of this client was seen by SNMP.')
    && str_contains($noneSeen, '<a href="network_inventory.php?id=11">Show all devices</a>') && !str_contains($noneSeen, '<table'));
$empty = nv_html($client, network_inventory_merge([], $now));
nv_t('a client with no devices yet is told the next step', str_contains($empty, '<a href="unifi_network.php?id=11">connect UniFi</a>')
    && str_contains($empty, '<a href="network_device_scan.php?id=11">turn on Device scan</a>') && str_contains($empty, '<a href="network.php?client=11">Found by scan</a>')
    && !str_contains($empty, 'network-inventory-filter'));
$failed = nv_html($client, network_inventory_merge([], $now), '', '', true);
nv_t('a read that failed says so plainly', str_contains($failed, 'Milepost could not read this client\'s devices right now.') && !str_contains($failed, 'connect UniFi'));

/* 4. The tab is administrators' only. */
ob_start(); render_network_navigation(['id' => 11, 'name' => 'X'], 'scan', false); $tech = (string)ob_get_clean();
ob_start(); render_network_navigation(['id' => 11, 'name' => 'X'], 'unifi', true); $admin = (string)ob_get_clean();
nv_t('a technician\'s Network row has no All devices; an administrator\'s starts with it',
    !str_contains($tech, 'network_inventory.php') && preg_match('/aria-label="Network sources">\s*<a href="network_inventory\.php\?id=11" >All devices<\/a>/', $admin) === 1);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
