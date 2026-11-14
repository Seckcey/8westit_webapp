<?php
/**
 * Milepost — the two Android enrollment result pages draw the secret-page shell. CLI only. HERMETIC
 * and DB-FREE.
 *
 *   php portal/tests/android_secret_pages_test.php
 *
 * public/api/admin/android_enrollment.php and android_reconcile.php show a one-time Android enrollment
 * token and its QR code. A page that shows a secret gets the stricter shell (layout_header()'s
 * $sensitiveResponse, as step 3 of Add a computer has it): a self-only Content-Security-Policy, no
 * Westy (so no script from westy.8westit.com), no search, and the account menu's initials instead of
 * the 8 West ID picture.
 *
 * The test reads each page's own layout_header() and layout_footer() calls out of its source and runs
 * them through the REAL shell, lifted out of lib/render.php (security_headers() out of bootstrap.php,
 * the Westy bubble out of westy.php). header() is redirected to a recorder so the policy the browser
 * would get can be read. A control run with the arguments the pages used before shows the harness sees
 * every one of those things when they are there.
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

define('MP_ASSET_VER', 'test');
define('MP_SINGLE_TENANT_ID', 1);   // the house tenant; the user below belongs to another MSP
const MP_SENSITIVE_POLL_ENDPOINTS = ['setup_status.php'];

$portal = dirname(__DIR__);
$webRoot = $portal . '/public';
require_once $portal . '/lib/settings_access.php';
require_once $portal . '/lib/suite_preferences.php';

/* ── Stand-ins for what the shell reads from the rest of the app. ───────────────────────────────── */
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function cfg(string $key, $default = null) { return $default; }
function csrf_token(): string { return 'synthetic-csrf'; }
function ai_enabled(): bool { return true; }   // Westy is configured, so the bubble would be drawn where allowed
function current_user(): ?array { return $GLOBALS['test_user'] ?? null; }
function mp_brand_descriptor(?array $u): array { return ['src' => 'assets/brand/milepost.png', 'alt' => 'Milepost']; }
function alerts_attention_count(): int { return 0; }
function alerts_open_count(): int { return 0; }

/** Every header the shell sends, by name; a later header with the same name replaces it, as header() does. */
function mp_test_header(string $line, bool $replace = true): void
{
    [$name] = explode(':', $line, 2);
    $GLOBALS['test_headers'][strtolower(trim($name))] = trim(substr($line, strlen($name) + 1));
}
function mp_test_headers_sent(): bool { return false; }

/** Lift one top-level function's source out of a file by brace matching. */
function lift_function(string $src, string $name): string
{
    $at = strpos($src, "function $name(");
    if ($at === false) { throw new RuntimeException("no longer defined: $name()"); }
    $open = strpos($src, '{', $at);
    $depth = 0;
    for ($i = $open, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}' && --$depth === 0) { break; }
    }
    return substr($src, $at, $i - $at + 1);
}

/** header() and headers_sent() go to the recorder; nothing else in the lifted code changes. */
function record_headers(string $code): string
{
    return (string)preg_replace(['/(?<![A-Za-z0-9_>$:])header\(/', '/(?<![A-Za-z0-9_>$:])headers_sent\(/'],
        ['mp_test_header(', 'mp_test_headers_sent('], $code);
}

$read = static fn(string $file): string => str_replace("\r\n", "\n", (string)file_get_contents($portal . '/' . $file));
$render = $read('lib/render.php');
$bubbleFile = tempnam(sys_get_temp_dir(), 'mp-westy-');   // layout_footer() requires lib/westy.php by path
register_shutdown_function(static function () use ($bubbleFile): void { @unlink($bubbleFile); });

$lifted = '';
foreach (['mp_nav_icon', 'mp_nav_chevron', 'mp_nav_active', 'mp_nav_link', 'mp_account_menu', 'mp_name_initials', 'mp_app_drawer',
    'mp_shell_root_for', 'mp_shell_root', 'mp_shell_rebase', 'mp_sensitive_poll_source', 'layout_header', 'layout_footer'] as $fn) {
    $lifted .= lift_function($render, $fn) . "\n";
}
$lifted .= lift_function($read('lib/bootstrap.php'), 'security_headers') . "\n";
$lifted .= lift_function($read('lib/westy.php'), 'westy_bubble_render') . "\n";
$lifted = str_replace(
    ["__DIR__ . '/suite_apps.php'", "dirname(__DIR__) . '/public'", "__DIR__ . '/westy.php'"],
    [var_export($portal . '/lib/suite_apps.php', true), var_export($webRoot, true), var_export($bubbleFile, true)],
    record_headers($lifted));
eval($lifted);

/** Draw the page's shell around a placeholder body, exactly as the page calls it. */
function draw(string $script, string $headerArgs, string $footerArgs): string
{
    global $webRoot;
    $_SERVER['SCRIPT_FILENAME'] = $webRoot . '/' . $script;
    $_SERVER['SCRIPT_NAME'] = '/' . $script;
    $_SERVER['HTTPS'] = 'on';
    $GLOBALS['test_headers'] = [];
    // An 8 West ID session with a profile picture on id.8westit.com, which the normal shell shows.
    $_SESSION = ['suite_products' => ['milepost', 'safeharbor'], 'suite_name' => 'Maya Reyes', 'suite_email' => 'maya@example.test',
        'suite_avatar' => 'https://id.8westit.com/avatars/maya.png'];
    $user = $GLOBALS['test_user'] = ['id' => 8, 'tenant_id' => 2, 'role' => 'admin', 'username' => 'maya', 'full_name' => 'Maya Reyes'];
    ob_start();
    eval('layout_header(' . $headerArgs . ');');
    echo '<section class="card">one-time token</section>';
    eval('layout_footer(' . $footerArgs . ');');
    return (string)ob_get_clean();
}

const SELF_ONLY_CSP = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
    . "connect-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";

/* ── Control: the arguments the pages used before. The harness sees each thing when it is there. ─ */
$before = draw('api/admin/android_enrollment.php', "'Android enrollment',\$user,false", '');
$beforeCsp = (string)($GLOBALS['test_headers']['content-security-policy'] ?? '');
t('control: the normal shell allows script from westy.8westit.com and pictures from id.8westit.com',
    str_contains($beforeCsp, 'https://westy.8westit.com') && str_contains($beforeCsp, 'https://id.8westit.com'));
t('control: the normal shell loads westy-layout.js beside the page', str_contains($before, 'https://westy.8westit.com/v1/westy-layout.js'));
t('control: the normal shell offers search', str_contains($before, 'data-mp-palette-open'));
t('control: the normal shell shows the 8 West ID picture', str_contains($before, '<img class="w365-avatar" src="https://id.8westit.com/avatars/maya.png"'));

/* ── The two pages as they are. ─────────────────────────────────────────────────────────────────── */
foreach (['android_enrollment.php' => 'Android enrollment', 'android_reconcile.php' => 'Android enrollment reconciliation'] as $file => $title) {
    $script = 'api/admin/' . $file;
    $source = $read('public/' . $script);
    $headers = preg_match_all('~layout_header\(([^;]*?)\);~', $source, $h);
    $footers = preg_match_all('~layout_footer\(([^;]*?)\);~', $source, $f);
    t("$file: draws the shell once, with one header and one footer call", $headers === 1 && $footers === 1);
    if ($headers !== 1 || $footers !== 1) continue;
    t("$file: asks for the secret-page shell", $h[1][0] === "'$title',\$user,false,true" && $f[1][0] === 'true');

    $html = draw($script, $h[1][0], $f[1][0]);
    $sent = $GLOBALS['test_headers'];
    t("$file: the browser gets a self-only Content-Security-Policy", ($sent['content-security-policy'] ?? '') === SELF_ONLY_CSP);
    t("$file: no other origin is named anywhere in that policy",
        !str_contains($sent['content-security-policy'] ?? '', 'westy.8westit.com') && !str_contains($sent['content-security-policy'] ?? '', 'id.8westit.com'));
    t("$file: the response is not stored and sends no referrer",
        str_starts_with($sent['cache-control'] ?? '', 'no-store') && ($sent['referrer-policy'] ?? '') === 'no-referrer');
    t("$file: no Westy bubble and no westy-layout.js",
        !str_contains($html, 'westy-layout.js') && !str_contains($html, 'id="westy-root"') && !str_contains($html, 'assets/js/westy.js'));
    t("$file: no search", !str_contains($html, 'data-mp-palette-open') && str_contains($html, 'mp-search-gap'));
    t("$file: the account menu shows initials, not the 8 West ID picture",
        str_contains($html, '<span class="w365-avatar" aria-hidden="true">MR</span>') && !str_contains($html, '<img class="w365-avatar"')
        && !str_contains($html, 'id.8westit.com/avatars'));
    t("$file: no guided-tour scripts", !str_contains($html, 'driver.js.iife.js') && !str_contains($html, 'onboarding-tour.js'));
    t("$file: the shell's own files are still found from two folders down",
        str_contains($html, 'href="../../assets/css/app.css?v=test"') && str_contains($html, 'src="../../assets/js/app.js?v=test"'));
}

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
