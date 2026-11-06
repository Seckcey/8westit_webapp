<?php
/**
 * Milepost — the shared suite chrome (w365 cluster): portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/suite_chrome_test.php
 *
 * mp_app_drawer() and mp_account_menu() only ever run for a signed-in user, so no browser fixture and no
 * repo guard executes them. This suite lifts the two functions out of lib/render.php (which cannot be
 * required without bootstrap, config and a database), evaluates them against the REAL lib/suite_apps.php
 * and the REAL vendored registry, and drives them through every session shape with warnings promoted to
 * exceptions. A fatal in the header would take every authenticated page down; this is the net.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    throw new ErrorException($str, 0, $no, $file, $line);
});

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

if (!defined('MP_ASSET_VER')) { define('MP_ASSET_VER', 'test'); }
if (!function_exists('e')) {
    function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

/** Lift one top-level function's source out of render.php by brace matching (no bootstrap needed). */
function lift_function(string $src, string $name): string
{
    $at = strpos($src, "function $name(");
    if ($at === false) { throw new RuntimeException("render.php no longer defines $name"); }
    $open = strpos($src, '{', $at);
    $depth = 0;
    for ($i = $open, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') { $depth--; if ($depth === 0) { break; } }
    }
    return substr($src, $at, $i - $at + 1);
}

require_once __DIR__ . '/../lib/settings_access.php';

$render = (string)file_get_contents(__DIR__ . '/../lib/render.php');
// The lifted code resolves __DIR__ relative to THIS file, so run it from lib/ for the require of suite_apps.php.
$lifted = str_replace("__DIR__ . '/suite_apps.php'", var_export(__DIR__ . '/../lib/suite_apps.php', true),
    lift_function($render, 'mp_app_drawer') . "\n" . lift_function($render, 'mp_account_menu') . "\n" . lift_function($render, 'mp_name_initials'));
eval($lifted);

function render_cluster(array $session, array $user, bool $allowRemoteAvatar = true): string
{
    $_SESSION = $session;
    ob_start();
    mp_app_drawer();
    mp_account_menu($user, $allowRemoteAvatar);
    return (string)ob_get_clean();
}

$local = ['full_name' => 'Local Person', 'username' => 'lperson', 'role' => 'tech'];
$suite = [
    'suite_products' => ['milepost', 'central', 'safeharbor', 'coastmark', 'coastline_control_panel', 'logbook', 'missioncontrol'],
    'suite_subject' => 't1u1',
    'suite_name' => 'Frankie Gonzalez',
    'suite_email' => 'frank@8westventures.com',
    'suite_avatar' => 'https://id.8westit.com/uploads/avatars/u1-0123456789abcdef0123456789abcdef.png',
];

/* ── A. Every state renders without a warning and carries the cluster parts. ───────────────────── */
$htmlSuite = render_cluster($suite, ['full_name' => 'Frank', 'username' => 'seckcey', 'role' => 'admin']);
$htmlNone = render_cluster(['suite_products' => ['milepost'], 'suite_name' => 'Frankie Gonzalez'], ['full_name' => 'Frank', 'username' => 'seckcey', 'role' => 'admin']);
$htmlLocal = render_cluster([], $local);
foreach (['suite' => $htmlSuite, 'none' => $htmlNone, 'local' => $htmlLocal] as $label => $html) {
    t("A[$label]: drawer button and account button are both rendered",
        substr_count($html, 'data-w365-drawer-button') === 1 && substr_count($html, 'data-w365-account-button') === 1);
    t("A[$label]: every value is escaped through e() (no raw '<' from data)", !str_contains($html, '<script'));
}

/* ── B. The drawer: entitlement-driven, current app excluded, honest states, same-origin marks. ─── */
t('B1: a suite session lists the OTHER licensed apps (Milepost itself excluded)',
    substr_count($htmlSuite, 'class="w365-tile"') === 4
    && str_contains($htmlSuite, '>Central<') && str_contains($htmlSuite, '>Safeharbor<')
    && str_contains($htmlSuite, '>Coastmark<') && str_contains($htmlSuite, '>Control Panel<')
    && !str_contains($htmlSuite, '>Logbook<') && !str_contains($htmlSuite, '>Cloudline<')
    && !str_contains($htmlSuite, '>Milepost<'));
t('B2: every tile mark is a same-origin file under assets/w365/marks/',
    preg_match_all('/<img[^>]*src="([^"]+)"/', $htmlSuite, $m) > 0
    && count(array_filter($m[1], static fn (string $src): bool => !str_starts_with($src, 'assets/w365/marks/') && !str_starts_with($src, 'https://id.8westit.com/'))) === 0);
t('B3: licensed for Milepost alone reads "No other … apps"', str_contains($htmlNone, 'No other 8 West IT 365 apps are licensed'));
t('B4: a local login gets the sign-in prompt and no home link',
    str_contains($htmlLocal, 'Sign in with 8 West ID') && !str_contains($htmlLocal, '8 West IT 365 home'));
t('B5: suite states carry the launcher home link', str_contains($htmlSuite, 'https://id.8westit.com/?apps=1') && str_contains($htmlNone, 'https://id.8westit.com/?apps=1'));
t('B6: the drawer never carries an inline event handler', !preg_match('/\son(error|click|load)=/i', $htmlSuite));

/* ── C. Identity: the same person in every app. ────────────────────────────────────────────────── */
t('C1: with a suite session the menu shows the 8 West ID name, not the Milepost account name',
    str_contains($htmlSuite, '<strong>Frankie Gonzalez</strong>') && !str_contains($htmlSuite, '<strong>Frank</strong>'));
t('C2: the secondary line is the 8 West ID email plus the Milepost role',
    str_contains($htmlSuite, 'frank@8westventures.com · Administrator'));
t('C3: the 8 West ID picture is rendered from id.8westit.com',
    str_contains($htmlSuite, '<img class="w365-avatar" src="https://id.8westit.com/uploads/avatars/u1-0123456789abcdef0123456789abcdef.png"'));
t('C4: the button names the person for assistive tech', str_contains($htmlSuite, 'aria-label="Account menu for Frankie Gonzalez"'));
t('C5: both session types have one personal settings entry',
    substr_count($htmlSuite, 'href="https://id.8westit.com/settings.php">Settings<') === 1
    && substr_count($htmlLocal, 'href="account.php">My Milepost preferences<') === 1
    && !str_contains($htmlSuite, '>Suite settings<'));
t('C6: a local login shows the Milepost account name and initials',
    str_contains($htmlLocal, '<strong>Local Person</strong>') && str_contains($htmlLocal, '<span class="w365-avatar" aria-hidden="true">LP</span>'));
t('C7: Sign out and Settings are in the menu', str_contains($htmlSuite, 'href="logout.php">Sign out<') && str_contains($htmlSuite, 'href="https://id.8westit.com/settings.php">Settings<'));
t('C8: technicians have support workspace without MSP administration',
    str_contains($htmlLocal, '>Technician Workspace<') && !str_contains($htmlLocal, '>MSP Admin<'));
t('C9: administrators have both distinct workspaces',
    str_contains($htmlSuite, '>Technician Workspace<') && str_contains($htmlSuite, '>MSP Admin<'));

// ID owns hub discovery. Its panel hints cannot create a local operator role.
foreach ([1, 2] as $tenantId) {
    foreach (['admin', 'tech', 'viewer'] as $role) {
        $user = ['username'=>'synthetic', 'role'=>$role, 'tenant_id'=>$tenantId];
        $session = $suite + ['suite_settings_context'=>['panels'=>['client_admin','platform_operations']]];
        $html = render_cluster($session, $user);
        t("C10[$tenantId/$role]: exactly one ID Settings entry, no competing Client Admin route",
            substr_count($html, 'href="https://id.8westit.com/settings.php"') === 1
            && !str_contains($html, 'admin.php?panel=client_admin'));
        t("C11[$tenantId/$role]: local administration uses the actual Milepost role and house",
            str_contains($html, 'href="msp_settings.php"') === ($role === 'admin')
            && str_contains($html, 'href="tenants.php"') === ($role === 'admin' && $tenantId === 1)
            && str_contains($html, 'href="work_queue.php"') === in_array($role, ['admin','tech'], true));
        $localHtml = render_cluster([], $user);
        t("C12[$tenantId/$role]: local login retains personal recovery and permitted local workspaces",
            str_contains($localHtml, 'href="account.php">My Milepost preferences<')
            && !str_contains($localHtml, 'href="https://id.8westit.com/settings.php"')
            && str_contains($localHtml, 'href="msp_settings.php"') === ($role === 'admin')
            && str_contains($localHtml, 'href="tenants.php"') === ($role === 'admin' && $tenantId === 1));
    }
}
$_SERVER['SCRIPT_NAME'] = '/account.php';
t('C13: local recovery keeps the exact current-page marker',
    str_contains(render_cluster([], $local), 'href="account.php" aria-current="page"'));
unset($_SERVER['SCRIPT_NAME']);

/* ── D. The picture never comes from anywhere but 8 West ID or this origin. ───────────────────── */
$evil = $suite; $evil['suite_avatar'] = 'https://evil.example/x.png';
t('D1: a picture on another host is refused (initials instead)',
    !str_contains(render_cluster($evil, $local), '<img class="w365-avatar"'));
$scheme = $suite; $scheme['suite_avatar'] = '//id.8westit.com.evil.example/x.png';
t('D2: a scheme-relative picture is refused', !str_contains(render_cluster($scheme, $local), '<img class="w365-avatar"'));
$lookalike = $suite; $lookalike['suite_avatar'] = 'https://id.8westit.com.evil.example/x.png';
t('D3: a look-alike host is refused (the origin match includes the trailing slash)',
    !str_contains(render_cluster($lookalike, $local), '<img class="w365-avatar"'));
t('D4: a sensitive (self-only CSP) response renders initials even when a picture exists',
    !str_contains(render_cluster($suite, $local, false), '<img class="w365-avatar"'));
$relative = $suite; $relative['suite_avatar'] = 'assets/img/avatars/me.png';
t('D5: a same-origin relative picture is allowed', str_contains(render_cluster($relative, $local), 'src="assets/img/avatars/me.png"'));

/* ── E. Initials. ──────────────────────────────────────────────────────────────────────────────── */
t('E1: two words → two initials', mp_name_initials('Frankie Gonzalez') === 'FG');
t('E2: one word → one initial', mp_name_initials('seckcey') === 'S');
t('E3: three words → first and last', mp_name_initials('Mary Ann Lee') === 'ML');
t('E4: blank → placeholder', mp_name_initials('   ') === '?');

echo "\n";
if ($FAIL > 0) { echo "SUITE CHROME TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "SUITE CHROME TESTS PASSED: all $PASS checks passed.\n";
