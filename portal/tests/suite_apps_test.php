<?php
/**
 * Milepost — 8 West IT 365 app drawer: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/suite_apps_test.php
 *
 * lib/suite_apps.php is pure, so this requires the REAL file and drives it with fixture claims.
 * The property under test is the one that matters: the drawer shows ONLY what the verified token
 * says the viewer is entitled to, and never invents a list.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/suite_apps.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$REG = suite_app_registry();

/* ── A. The registry mirrors 8 West ID and stays presentable. ───────────────────────────────── */
t('A1: registry is non-empty', $REG !== []);
foreach ($REG as $key => $entry) {
    t("A2[$key]: has name/url/desc",
        is_string($entry['name'] ?? null) && ($entry['name'] ?? '') !== ''
        && is_string($entry['url'] ?? null) && ($entry['url'] ?? '') !== ''
        && is_string($entry['desc'] ?? null));
    t("A3[$key]: url is absolute https", str_starts_with((string)$entry['url'], 'https://'));
}
t('A4: milepost itself is in the registry (the suite includes this app)', isset($REG['milepost']));

/* ── B. Entitlement filtering: closed-world, fail-closed. ──────────────────────────────────── */
t('B1: a non-array claim yields nothing', suite_apps_entitled(null, $REG) === []
    && suite_apps_entitled('milepost', $REG) === [] && suite_apps_entitled(42, $REG) === []);
t('B2: known keys pass through, order preserved',
    suite_apps_entitled(['safeharbor', 'milepost'], $REG) === ['safeharbor', 'milepost']);
t('B3: an UNKNOWN key is dropped, never rendered',
    suite_apps_entitled(['milepost', 'not_a_real_product'], $REG) === ['milepost']);
t('B4: non-string members are dropped', suite_apps_entitled(['milepost', 7, null, []], $REG) === ['milepost']);
t('B5: duplicates collapse', suite_apps_entitled(['milepost', 'milepost'], $REG) === ['milepost']);
t('B6: an empty claim list yields nothing', suite_apps_entitled([], $REG) === []);

/* ── C. The three honest states — there is no fourth, and none of them guesses. ─────────────── */
$noSuite = suite_apps_drawer(false, ['milepost', 'safeharbor'], $REG);
t('C1: WITHOUT a suite session the state is no_suite', $noSuite['state'] === 'no_suite');
t('C2: WITHOUT a suite session NO apps are listed, even if a claim was passed', $noSuite['apps'] === []);

$none = suite_apps_drawer(true, [], $REG);
t('C3: a suite session entitled to nothing is "none", not a fabricated list',
    $none['state'] === 'none' && $none['apps'] === []);

$apps = suite_apps_drawer(true, ['milepost', 'central'], $REG);
t('C4: entitled products are listed', $apps['state'] === 'apps' && count($apps['apps']) === 2);
t('C5: each app carries key/name/url/desc',
    ($apps['apps'][0]['key'] ?? '') === 'milepost'
    && ($apps['apps'][0]['name'] ?? '') === 'Milepost'
    && str_starts_with((string)($apps['apps'][0]['url'] ?? ''), 'https://'));
t('C6: an entitlement to an unknown product cannot produce a tile',
    suite_apps_drawer(true, ['ghost_app'], $REG)['state'] === 'none');

/* The regression that matters most: entitlement is never bypassed. */
$everyKey = array_keys($REG);
$one = suite_apps_drawer(true, ['milepost'], $REG);
t('C7: a viewer entitled to ONE app is never shown the whole registry',
    count($one['apps']) === 1 && count($everyKey) > 1);

/* ── D. Tile mark. ──────────────────────────────────────────────────────────────────────────── */
t('D1: initial is the first letter, upper-cased', suite_app_initial('milepost') === 'M');
t('D2: blank name degrades to a placeholder, never a crash', suite_app_initial('   ') === '?');
t('D3: multibyte names are handled', suite_app_initial('Ärend') === 'Ä');

/* ── E. The registry is the vendored w365 package, and the app you are in is not "another" app. ─ */
$vendoredFile = dirname(__DIR__) . '/public/assets/w365/w365-products.json';
$vendored = json_decode((string)file_get_contents($vendoredFile), true);
$vendoredKeys = array_map(static fn (array $p): string => (string)$p['key'], (array)($vendored['products'] ?? []));
t('E1: the registry is exactly the vendored package registry', array_keys($REG) === $vendoredKeys && $vendoredKeys !== []);
t('E2: retired Logbook and Cloudline tiles are absent, including stale entitlements',
    !isset($REG['logbook']) && !isset($REG['missioncontrol'])
    && suite_apps_drawer(true, ['logbook', 'missioncontrol'], $REG)['state'] === 'none');
t('E2a: the five active durable launch keys retain their canonical destinations',
    array_map(static fn (array $entry): string => $entry['url'], $REG) === [
        'central' => 'https://central.8westit.com/login.php',
        'milepost' => 'https://support.8westit.com',
        'safeharbor' => 'https://safeharbor.8westit.com',
        'coastmark' => 'https://coastmark.8westit.com/auth/suite',
        'coastline_control_panel' => 'https://cp.8westit.com',
    ]);
$marksOk = true;
foreach ($REG as $key => $entry) {
    $mark = (string)($entry['mark'] ?? '');
    if (preg_match('/^[a-z0-9-]+\.png$/D', $mark) !== 1 || !is_file(dirname(__DIR__) . '/public/assets/w365/marks/' . $mark)) {
        $marksOk = false;
    }
}
t('E3: every mark is a bare file name that exists in the vendored marks/ directory', $marksOk);
t('E4: the drawer shows the SHORT product name', ($REG['coastline_control_panel']['name'] ?? '') === 'Control Panel');
$others = suite_apps_drawer(true, ['milepost', 'safeharbor'], $REG, 'milepost');
t('E5: the current app is left out of its own drawer', count($others['apps']) === 1 && $others['apps'][0]['key'] === 'safeharbor');
t('E6: a viewer licensed only for this app honestly sees "none"', suite_apps_drawer(true, ['milepost'], $REG, 'milepost')['state'] === 'none');
t('E7: a missing registry file fails closed to an empty registry', suite_app_registry(sys_get_temp_dir() . '/does-not-exist-' . getmypid() . '.json') === []);
$tmp = tempnam(sys_get_temp_dir(), 'w365');
file_put_contents($tmp, json_encode(['products' => [
    ['key' => 'ok_app', 'name' => 'Ok', 'url' => 'https://ok.8westit.com', 'mark' => 'marks/ok.png'],
    ['key' => 'plain_http', 'name' => 'Bad', 'url' => 'http://insecure.example', 'mark' => 'marks/x.png'],
    ['key' => 'Bad Key', 'name' => 'Bad', 'url' => 'https://ok.8westit.com'],
    ['key' => 'remote_mark', 'name' => 'Bad', 'url' => 'https://ok.8westit.com', 'mark' => 'https://evil.example/x.png'],
]]));
$filtered = suite_app_registry($tmp);
unlink($tmp);
t('E8: non-https urls and malformed keys are dropped; a remote mark is reduced to a bare file name',
    array_keys($filtered) === ['ok_app', 'remote_mark'] && $filtered['remote_mark']['mark'] === 'x.png' && $filtered['ok_app']['mark'] === 'ok.png');

echo "\n";
if ($FAIL > 0) { echo "SUITE APP DRAWER TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "SUITE APP DRAWER TESTS PASSED: all $PASS checks passed.\n";
