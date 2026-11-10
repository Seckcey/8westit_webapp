<?php
/**
 * The sign-in page's "8 West ID couldn't sign you in" notice: mp_signin_sso_refused() in
 * lib/signin_notice.php. Pure function, no database, no config. Also checks that login.php keeps the
 * pinned redirect, shows the fixed sentence only through this function, and never prints a reason.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/lib/signin_notice.php';

$failed = 0; $passed = 0;
function sn_check(string $label, bool $ok): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$on = ['enabled' => true];
$cookie = ['ewid_token' => 'x'];   // any non-empty value; never a real credential

sn_check('signed in: no notice, even with a cookie and no admission', !mp_signin_sso_refused(true, $on, $cookie, false));
sn_check('SSO off: no notice', !mp_signin_sso_refused(false, ['enabled' => false], $cookie, false));
sn_check('SSO config missing: no notice', !mp_signin_sso_refused(false, [], $cookie, false));
sn_check('SSO config not an array: no notice', !mp_signin_sso_refused(false, null, $cookie, false));
sn_check('no cookie: no notice', !mp_signin_sso_refused(false, $on, [], false));
sn_check('empty cookie: no notice', !mp_signin_sso_refused(false, $on, ['ewid_token' => ''], false));
sn_check('non-string cookie value: no notice', !mp_signin_sso_refused(false, $on, ['ewid_token' => ['x']], false));
sn_check('cookie with a refused attempt: notice', mp_signin_sso_refused(false, $on, $cookie, false));
sn_check('cookie with an admitted attempt: no notice', !mp_signin_sso_refused(false, $on, $cookie, true));
sn_check('configured cookie name is the one read',
    mp_signin_sso_refused(false, $on + ['cookie_name' => 'custom'], ['custom' => 'tok'], false)
    && !mp_signin_sso_refused(false, $on + ['cookie_name' => 'custom'], $cookie, false));

$login = (string)file_get_contents(dirname(__DIR__) . '/public/login.php');
foreach (["safe_login_return_path(\$returnCandidate)", "header('Location: ' . (\$returnTo ?? 'index.php'))",
          "suite_login_handoff_url(\$returnTo)", "(\$_GET['setup'] ?? '') === 'done'"] as $pinned) {
    sn_check("login.php keeps the pinned string $pinned", str_contains($login, $pinned));
}
sn_check('login.php attempts SSO only without a session, once',
    substr_count($login, 'suite_sso_attempt()') === 1 && str_contains($login, '!$signedIn && suite_sso_attempt()'));
sn_check('login.php asks the pure function and only on a GET',
    str_contains($login, "!== 'POST'") && str_contains($login, 'mp_signin_sso_refused($signedIn,'));
sn_check('login.php shows the fixed sentence and links to 8 West ID itself, not the launcher',
    str_contains($login, "8 West ID couldn't sign you in to Milepost.")
    && str_contains($login, 'Sign in to 8 West ID again, then retry. If it keeps happening, ask your administrator to check your Milepost access.')
    && str_contains($login, 'href="<?= e(suite_issuer_base_url()) ?>"'));
sn_check('login.php never reads or prints a refusal reason',
    !preg_match('/suite_sso_current_claims_reason|reason=|sso_deny|\$reason/', $login));
$notice = '';   // code only: comments may name the functions this helper must not call
foreach (token_get_all((string)file_get_contents(dirname(__DIR__) . '/lib/signin_notice.php')) as $tok) {
    if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
    $notice .= is_array($tok) ? $tok[1] : $tok;
}
sn_check('the notice helper never verifies claims, audits or logs',
    !preg_match('/suite_sso_|audit\(|error_log|\$_COOKIE|\$_SESSION/', $notice));

// Rendered: the real login.php in a child process, with the auth helpers stubbed (no database).
$root = sys_get_temp_dir() . '/mp-signin-notice-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
copy(dirname(__DIR__) . '/public/login.php', $root . '/public/login.php');
copy(dirname(__DIR__) . '/lib/signin_notice.php', $root . '/lib/signin_notice.php');
copy(dirname(__DIR__) . '/lib/asset_version.php', $root . '/lib/asset_version.php');
$written = ['public/login.php', 'lib/signin_notice.php', 'lib/asset_version.php', 'lib/auth.php', 'run.php'];
register_shutdown_function(static function () use ($root, $written): void {
    foreach ($written as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});
file_put_contents($root . '/lib/auth.php', <<<'PHP'
<?php
function enforce_https(): void {}
function security_headers(): void {}
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function cfg(string $key, mixed $default = null): mixed { return $key === 'suite_sso' ? $GLOBALS['t']['sso'] : $default; }
function safe_login_return_path(mixed $p): ?string { return null; }
function current_user(): ?array { return $GLOBALS['t']['signed_in'] ? ['id' => 1] : null; }
function suite_sso_attempt(): bool { $GLOBALS['attempts']++; return $GLOBALS['t']['admitted']; }
function csrf_check(): void {}
function csrf_token(): string { return 'synthetic-csrf'; }
function login_attempt(string $u, string $p): ?array { return null; }
function suite_issuer_base_url(): string { return 'https://id.example.test'; }
function suite_login_handoff_url(mixed $r = null): string { return 'https://id.example.test/launch.php?product=milepost'; }
PHP);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$GLOBALS['t'] = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['attempts'] = 0;
$_COOKIE = $GLOBALS['t']['cookies']; $_SERVER['REQUEST_METHOD'] = $GLOBALS['t']['method'];
$_POST = $GLOBALS['t']['method'] === 'POST' ? ['csrf' => 'synthetic-csrf', 'username' => 'a@example.test', 'password' => 'x'] : [];
register_shutdown_function(static function (): void { echo "\n__TEST_STATE__" . json_encode(['attempts' => $GLOBALS['attempts']]); });
require __DIR__ . '/public/login.php';
PHP);
$render = static function (array $t) use ($root): array {
    $t += ['sso' => ['enabled' => true], 'cookies' => [], 'method' => 'GET', 'signed_in' => false, 'admitted' => false];
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', base64_encode(json_encode($t, JSON_THROW_ON_ERROR))],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    if ($err !== '' || !str_contains($out, '__TEST_STATE__')) throw new RuntimeException('login.php failed: ' . $err . $out);
    [$html, $state] = explode('__TEST_STATE__', $out, 2);
    return ['html' => $html] + json_decode($state, true, 16, JSON_THROW_ON_ERROR);
};
$junk = ['ewid_token' => 'x'];
$callout = static fn(string $html): bool => str_contains($html, 'data-signin-sso-refused');
$r = $render(['cookies' => $junk]);
sn_check('rendered: SSO on, junk cookie, GET shows the callout after one attempt', $callout($r['html']) && $r['attempts'] === 1);
sn_check('rendered: the callout has the exact sentence',
    str_contains($r['html'], "<strong>8 West ID couldn't sign you in to Milepost.</strong>"));
sn_check('rendered: the callout has the exact advice',
    str_contains($r['html'], '<p>Sign in to 8 West ID again, then retry. If it keeps happening, ask your administrator to check your Milepost access.</p>'));
sn_check('rendered: Open 8 West ID goes to 8 West ID itself, not the launcher',
    str_contains($r['html'], '<a href="https://id.example.test" rel="noopener">Open 8 West ID</a>'));
sn_check('rendered: the callout sits above the 8 West ID button',
    strpos($r['html'], 'data-signin-sso-refused') < strpos($r['html'], 'login-sso'));
$r = $render([]);
sn_check('rendered: no cookie shows no callout', !$callout($r['html']) && str_contains($r['html'], 'Continue with 8 West ID'));
$r = $render(['cookies' => ['ewid_token' => '']]);
sn_check('rendered: an empty cookie shows no callout', !$callout($r['html']));
$r = $render(['cookies' => $junk, 'method' => 'POST']);
sn_check('rendered: a POST shows no callout', !$callout($r['html']) && str_contains($r['html'], 'Invalid email or password.'));
$r = $render(['cookies' => $junk, 'sso' => ['enabled' => false]]);
sn_check('rendered: SSO off shows no callout', !$callout($r['html']));
$r = $render(['cookies' => $junk, 'signed_in' => true]);
sn_check('rendered: a signed-in visitor is redirected without an SSO attempt', $r['attempts'] === 0 && trim($r['html']) === '');
$r = $render(['cookies' => $junk, 'admitted' => true]);
sn_check('rendered: an admitted visitor is redirected after exactly one attempt', $r['attempts'] === 1 && trim($r['html']) === '');

echo $failed === 0 ? "SIGN-IN NOTICE TESTS: $passed passed, 0 failed\n" : "SIGN-IN NOTICE TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
