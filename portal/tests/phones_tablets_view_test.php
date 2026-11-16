<?php
/**
 * Phones & tablets, the technician's read-only view (lib/mobile_devices.php): its words and its layout.
 *
 * Hermetic: the real render functions with made-up clients and devices. No database, no configuration,
 * no call to Microsoft. (Who may see which client's devices is proved by customer_mobile_test.php.)
 *
 * What it proves:
 *   - the view says "client", as the rail and every other page do, and never "customer";
 *   - "Last reported" is told on the signed-in person's own clock (their time zone, 12 or 24 hours),
 *     with the exact UTC time kept beside it, and a device that never reported says "Not reported";
 *   - the how-to is open while no client is connected and one closed line after that;
 *   - the device list has a filter that only shows and hides rows;
 *   - the heading has no inline style, and both pages link the page stylesheet that replaced them;
 *   - "Read-only" stays in the summary, and names are escaped.
 *
 *   php portal/tests/phones_tablets_view_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
require __DIR__ . '/../lib/mobile_devices.php';

$checks = 0;
function phones_check(bool $ok, string $why): void { global $checks; if (!$ok) throw new RuntimeException($why); ++$checks; }
$render = static function (array $clients, ?array $selected, ?array $inventory): string {
    ob_start(); mp_mobile_tech_render($clients, $selected, $inventory); return (string)ob_get_clean();
};
$head = static function (string $view, bool $admin): string { ob_start(); mp_phones_tablets_head($view, $admin); return (string)ob_get_clean(); };
$device = static fn(string $label, string $compliance, ?string $at, string $os = '15'): array => ['id' => 'd-' . $label, 'label' => $label,
    'hardware' => '', 'platform' => 'android', 'ownership' => 'company', 'compliance' => $compliance, 'os_version' => $os, 'last_reported_at' => $at];

$alpha = ['id' => 10, 'name' => 'Alpha <Co>', 'suite_customer_id' => 'a', 'binding' => ['entra_tenant_id' => 'synthetic']];
$beta  = ['id' => 11, 'name' => 'Beta', 'suite_customer_id' => 'b', 'binding' => null];
$gamma = ['id' => 12, 'name' => 'Gamma', 'suite_customer_id' => '', 'binding' => null];
$inventory = ['state' => 'connected', 'items' => [
    $device('Front desk phone', 'compliant', '2026-10-18T09:30:00Z'),
    $device('Van tablet <2>', 'attention', '2026-10-18T23:05:00Z'),
    $device('Spare phone', 'unknown', null, ''),
]];
$_SESSION = ['suite_preferences' => ['time_zone' => 'America/New_York', 'time_format' => '12h', 'locale' => 'en-US']];

// ── "client" throughout ──
$html = $render([$alpha, $beta, $gamma], $alpha, $inventory);
phones_check(str_contains($html, '<h3 id="mobile-clients-title">Connected clients</h3>') && str_contains($html, '<th>Client</th>')
    && str_contains($html, '2 other clients are not connected to Intune.') && str_contains($html, 'How to connect a client'), 'The view says "client"');
phones_check(stripos($html, 'customer') === false, 'and never "customer"');
phones_check(str_contains($render([$alpha, $beta], null, null), '1 other client is not connected to Intune.'), 'One other client is singular');
phones_check(str_contains($html, 'Alpha &lt;Co&gt;') && !str_contains($html, 'Alpha <Co>') && str_contains($html, 'Van tablet &lt;2&gt;') && !str_contains($html, 'tablet <2>'), 'Names are escaped');
foreach (['connection_unavailable', 'provider_access_required', 'provider_busy', 'inventory_limit', 'customer_changed', 'anything else'] as $state) {
    $problem = $render([$alpha], $alpha, ['state' => $state, 'items' => []]);
    phones_check(str_contains($problem, 'Device list unavailable') && stripos($problem, 'customer') === false && !str_contains($problem, '<table class="grid" data-phone="stack"><thead><tr><th>Device'),
        'A list that could not be read says why in the same words, and shows no devices: ' . $state);
}
$unconnected = $render([$alpha, $beta], $beta, null);
phones_check(str_contains($unconnected, 'This client has no reviewed Intune connection, so Milepost does not contact Microsoft for it.') && stripos($unconnected, 'customer') === false, 'A client that is not connected');
phones_check(str_contains($render([$alpha], $alpha, ['state' => 'connected', 'items' => []]), 'Intune reports no phones, tablets or Macs for this client yet.'), 'A client with no devices');

// ── "Last reported" on the person's own clock ──
phones_check(preg_match('~<td><time datetime="2026-10-18T09:30:00Z" title="2026-10-18 09:30:00 UTC">Oct 18(, 2026)?, 5:30 am</time></td>~', $html) === 1, 'The time is told in the person\'s zone, with the exact UTC time beside it');
phones_check(preg_match('~<time datetime="2026-10-18T23:05:00Z" title="2026-10-18 23:05:00 UTC">Oct 18(, 2026)?, 7:05 pm</time>~', $html) === 1, 'An evening time');
phones_check(!str_contains(strip_tags($html), ' UTC'), 'No UTC time is printed as the reading');
$_SESSION = ['suite_preferences' => ['time_zone' => 'Europe/London', 'time_format' => '24h', 'locale' => 'en-US']];
phones_check(preg_match('~>Oct 18(, 2026)?, 10:30</time>~', $render([$alpha], $alpha, $inventory)) === 1, '24 hours when that is the choice, in another zone');
$_SESSION = ['suite_preferences' => ['time_zone' => 'Europe/London', 'time_format' => 'locale', 'locale' => 'en-GB']];
phones_check(preg_match('~>Oct 19(, 2026)?, 00:05</time>~', $render([$alpha], $alpha, $inventory)) === 1, 'Left to locale, en-GB reads 24 hours; the day is the person\'s day');
$_SESSION = ['suite_preferences' => ['time_zone' => 'Not/A_Zone', 'time_format' => '12h']];
phones_check(preg_match('~>Oct 18(, 2026)?, 2:30 am</time>~', $render([$alpha], $alpha, $inventory)) === 1, 'A zone that cannot be used reads in the suite default zone');
$_SESSION = [];
phones_check(preg_match('~<time datetime="2026-10-18T09:30:00Z" title="2026-10-18 09:30:00 UTC">Oct 18(, 2026)?, 2:30 am</time>~', $render([$alpha], $alpha, $inventory)) === 1, 'With no preferences the time is in the suite default zone');
$_SESSION = ['suite_preferences' => ['time_format' => '24h']];
phones_check(preg_match('~>Oct 18(, 2026)?, 02:30</time>~', $render([$alpha], $alpha, $inventory)) === 1, 'A missing zone keeps the chosen 24-hour format');
$_SESSION = ['suite_preferences' => ['time_zone' => 'America/New_York', 'time_format' => '12h', 'locale' => 'en-US']];
$odd = $render([$alpha], $alpha, ['state' => 'connected', 'items' => [$device('Odd', 'compliant', 'not a time <b>')]]);
phones_check(str_contains($odd, '<td>not a time &lt;b&gt; UTC</td>') && !str_contains($odd, 'a time <b>'), 'A time that is not one is shown as stored, escaped, and not guessed at');
// a device that never reported, and one with no version
$spare = (string)strstr((string)strstr($html, 'Spare phone'), '</tr>', true);
phones_check(substr_count($spare, '<td>Not reported</td>') === 2 && !str_contains($spare, '<time'), 'No version and no report read "Not reported"');

// ── the how-to: open until a client is connected, then one line ──
$none = $render([$beta, $gamma], null, null);
phones_check(str_contains($none, '<details class="card phones-howto" open><summary><h3 id="mobile-connect-title">How to connect a client</h3></summary>')
    && str_contains($none, 'No client is connected yet') && str_contains($none, 'the steps under <strong>How to connect a client</strong>'), 'Open while no client is connected, where the panel above points at it');
phones_check(str_contains($html, '<details class="card phones-howto"><summary><h3 id="mobile-connect-title">How to connect a client</h3></summary>'), 'Closed once a client is connected');
phones_check(substr_count($html, '<li>') === 5 && str_contains($html, 'Managed Google Play') && str_contains($html, 'the client appears under <strong>Connected clients</strong>'), 'The five steps are all still there');

// ── the device list's filter ──
phones_check(str_contains($html, '<label class="phones-filter">Search this list<input type="search" placeholder="Filter by device, type or compliance"')
    && str_contains($html, 'aria-controls="mobile-devices-list" data-phones-search>') && str_contains($html, '<div class="table-wrap" id="mobile-devices-list">')
    && str_contains($html, 'data-phones-status aria-live="polite">'), 'A labelled filter above the device list, with a place to say how many match');
phones_check(!str_contains($none, 'data-phones-filter') && !str_contains($unconnected, 'data-phones-filter'), 'No filter where there is no device list');
phones_check(preg_match('~<script>(.*?)</script>~s', $html, $m) === 1 && substr_count($html, '<script>') === 1, 'One small script');
phones_check(preg_match('/fetch\(|XMLHttpRequest|innerHTML|insertAdjacentHTML|sendBeacon|location\b|\.submit\(/', $m[1]) === 0 && str_contains($m[1], 'row.hidden ='), 'It shows and hides rows: no request, no markup from strings');
// the order and the counts are what they were: devices that need attention first
phones_check(strpos($html, 'Van tablet') < strpos($html, 'Front desk phone') && str_contains($html, '<b>3</b> devices') && str_contains($html, '<b>1</b> needs attention')
    && str_contains($html, '<b>1</b> compliance unknown'), 'Devices that need attention are still listed first, with the same counts');

// ── the heading ──
foreach ([['intune', false], ['intune', true], ['google', true]] as [$view, $admin]) {
    $h = $head($view, $admin);
    phones_check(!str_contains($h, 'style=') && str_contains($h, '<div class="page-head phones-head">'), 'No inline style in the heading: ' . $view);
    phones_check(stripos($h, 'customer') === false, 'No "customer" in the heading: ' . $view);
}
phones_check(str_contains($head('intune', false), 'reported by each client&rsquo;s own Microsoft Intune. Read-only.'), '"Read-only" stays in the summary');
phones_check(!str_contains($head('intune', false), 'class="seg"') && str_contains($head('intune', true), '<nav class="seg" aria-label="Phones and tablets views">'), 'The view switch is the administrator\'s, as before');
$css = (string)file_get_contents(__DIR__ . '/../public/assets/css/phones.css');
phones_check(str_contains($css, 'main .page-head.phones-head{flex-wrap:wrap}') && str_contains($css, 'main .page-head.phones-head .seg{flex:none}'), 'The two inline styles are rules in the page stylesheet');
foreach (['mobile_devices.php', 'android_devices.php'] as $page) {
    $source = (string)file_get_contents(__DIR__ . '/../public/' . $page);
    phones_check(preg_match('~assets/css/phones\.css\?v=\' ?\. ?e\(MP_ASSET_VER\) ?\. ?\'-ph1">~', $source) === 1, $page . ' links the page stylesheet');
}

echo "Phones & tablets view: $checks checks passed\n";
