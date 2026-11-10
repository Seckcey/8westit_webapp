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

echo $failed === 0 ? "SIGN-IN NOTICE TESTS: $passed passed, 0 failed\n" : "SIGN-IN NOTICE TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
