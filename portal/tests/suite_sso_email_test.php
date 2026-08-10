<?php
/**
 * 8 West ID suite SSO — canonical email mapping + JWT verify. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/suite_sso_email_test.php
 *
 * Covers the two pure seams of lib/auth.php's SSO path:
 *   A. suite_sso_pick_user() — an explicit users.email match beats the local-part username row
 *      (the canonical-account rule: 'seckcey' with email frankie@8westit.com must win over an
 *      unrelated 'frankie' account whose username happens to equal the email local-part).
 *   B. suite_jwt_verify() — HS256 round-trip, tamper rejection, expiry, issuer, required claims.
 *
 * lib/auth.php requires bootstrap.php, which requires a config/config.php — so the test stands up
 * a THROWAWAY config at that path (backing up any real one and restoring it on shutdown) with a
 * dummy db block that is never connected (the functions under test never touch the database).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$cfgPath = __DIR__ . '/../config/config.php';
$backup  = null;
if (file_exists($cfgPath)) { $backup = $cfgPath . '.ssotest-bak-' . getmypid(); rename($cfgPath, $backup); }
register_shutdown_function(static function () use ($cfgPath, $backup): void {
    if (is_file($cfgPath)) @unlink($cfgPath);
    if ($backup !== null && is_file($backup)) rename($backup, $cfgPath);
});

$TESTCONFIG = [
    'db' => ['host' => '127.0.0.1', 'name' => 'unused', 'user' => 'unused', 'pass' => 'unused'],  // never connected
];
file_put_contents($cfgPath, '<?php return ' . var_export($TESTCONFIG, true) . ';' . "\n");

// mbstring polyfills (bootstrap.php calls mb_internal_encoding() at load) — keeps this pure test
// runnable under a bare `php` with no ext flags, matching the ai_multiprovider_test.php pattern.
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($e = null) { return $e === null ? 'UTF-8' : true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $enc = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $start, $len = null, $enc = null) { return $len === null ? substr((string)$s, (int)$start) : substr((string)$s, (int)$start, (int)$len); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $enc = null) { return strtolower((string)$s); } }

require_once __DIR__ . '/../lib/auth.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

// Exercise the authenticated-session boundary before any test output is emitted (session headers are
// still available). A malformed explicit mode must destroy the uid before the refusal escapes.
session_start_secure();
$_SESSION['uid'] = 777;
$CONFIG['tenancy'] = ['mode' => 'sideways'];
$rehydrateModeRefused = false;
try { current_user(); } catch (TenantModeInvalid $e) { $rehydrateModeRefused = true; }
$rehydrateUidCleared = !isset($_SESSION['uid']);
unset($CONFIG['tenancy']);

/* ── A. Canonical mapping: users.email beats the local-part username row. ───────────────────── */
$seckcey = ['id' => 1, 'username' => 'seckcey', 'email' => 'frankie@8westit.com', 'is_active' => 1];
$frankie = ['id' => 5, 'username' => 'frankie', 'email' => '',                      'is_active' => 1];

t('A1: email match wins over a DIFFERENT local-part username row (seckcey over frankie)',
    suite_sso_pick_user($seckcey, $frankie) === $seckcey);
t('A2: no email match falls back to the local-part username row (legacy convention)',
    suite_sso_pick_user(null, $frankie) === $frankie);
t('A3: neither match yields null (caller auto-provisions from claims)',
    suite_sso_pick_user(null, null) === null);
t('A4: same row on both paths passes through unchanged',
    suite_sso_pick_user($seckcey, $seckcey) === $seckcey);
t('A5: email match survives even when the local-part row is a stranger',
    suite_sso_pick_user($seckcey, ['id' => 99, 'username' => 'frankie', 'is_active' => 0]) === $seckcey);
t('A6: malformed mode destroys an existing authenticated uid before session rehydrate',
    $rehydrateModeRefused && $rehydrateUidCleared);

/* ── B. suite_jwt_verify: HS256 round-trip + every rejection path. ──────────────────────────── */
$secret = 'EXAMPLE_SSO_SIGNING_KEY';
$iss    = 'https://id.8westit.com';

$b64 = static function (string $raw): string {
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
};
$makeToken = static function (array $payload, string $key) use ($b64): string {
    $header = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $body   = $b64(json_encode($payload));
    $sig    = $b64(hash_hmac('sha256', "$header.$body", $key, true));
    return "$header.$body.$sig";
};
$goodClaims = [
    'iss' => $iss, 'sub' => '1', 'email' => 'frankie@8westit.com', 'name' => 'Frankie',
    'exp' => time() + 900, '8west:products' => ['milepost'], '8west:role' => 'owner',
];

$ok = suite_jwt_verify($makeToken($goodClaims, $secret), $secret, $iss);
t('B1: valid token verifies and returns claims', is_array($ok) && $ok['email'] === 'frankie@8westit.com');
t('B2: wrong secret rejected', suite_jwt_verify($makeToken($goodClaims, 'evil'), $secret, $iss) === null);

$tampered = $makeToken($goodClaims, $secret);
$parts = explode('.', $tampered);
$parts[1] = $b64(json_encode(array_merge($goodClaims, ['email' => 'attacker@evil.com'])));
t('B3: tampered payload rejected', suite_jwt_verify(implode('.', $parts), $secret, $iss) === null);

t('B4: expired token rejected',
    suite_jwt_verify($makeToken(array_merge($goodClaims, ['exp' => time() - 10]), $secret), $secret, $iss) === null);
t('B5: wrong issuer rejected',
    suite_jwt_verify($makeToken(array_merge($goodClaims, ['iss' => 'https://evil.example.com']), $secret), $secret, $iss) === null);
t('B6: missing sub rejected',
    suite_jwt_verify($makeToken(['iss' => $iss, 'email' => 'a@b.c', 'exp' => time() + 60], $secret), $secret, $iss) === null);
t('B7: missing email rejected',
    suite_jwt_verify($makeToken(['iss' => $iss, 'sub' => '1', 'exp' => time() + 60], $secret), $secret, $iss) === null);
t('B8: garbage rejected', suite_jwt_verify('not-a-jwt', $secret, $iss) === null);
t('B9: two-part token rejected', suite_jwt_verify('aaa.bbb', $secret, $iss) === null);

// A verified suite token reaches the same mode/schema assertion before any resolver, provision, or
// session mutation. Keep a sentinel in the session to make the no-mutation assertion discriminating.
$CONFIG['tenancy'] = ['mode' => 'sideways'];
$CONFIG['suite_sso'] = [
    'enabled' => true,
    'cookie_name' => 'ewid_test',
    'sso_secret' => $secret,
    'issuer' => $iss,
    'mfa_policy_mode' => 'off',
];
$_COOKIE['ewid_test'] = $makeToken($goodClaims, $secret);
$_SESSION = ['sentinel' => 'unchanged'];
$ssoModeRefused = false;
try { suite_sso_attempt(); } catch (TenantModeInvalid $e) { $ssoModeRefused = true; }
t('B10: malformed mode refuses valid-claim SSO before authenticated session mutation',
    $ssoModeRefused && $_SESSION === ['sentinel' => 'unchanged'] && !isset($_SESSION['uid']));
unset($CONFIG['tenancy'], $CONFIG['suite_sso'], $_COOKIE['ewid_test']);

/* ── C. b64url helper. ──────────────────────────────────────────────────────────────────────── */
t('C1: b64url decode round-trips URL-safe alphabet', suite_jwt_b64url_decode($b64('hello?/+/world')) === 'hello?/+/world');

echo "\n";
if ($FAIL > 0) { echo "SUITE SSO EMAIL TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "SUITE SSO EMAIL TESTS PASSED: all $PASS checks passed.\n";
