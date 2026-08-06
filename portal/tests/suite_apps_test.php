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

$apps = suite_apps_drawer(true, ['milepost', 'missioncontrol'], $REG);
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

echo "\n";
if ($FAIL > 0) { echo "SUITE APP DRAWER TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "SUITE APP DRAWER TESTS PASSED: all $PASS checks passed.\n";
