<?php
/**
 * 8 West ID suite SSO — canonical email mapping + JWT verify. CLI only and HERMETIC.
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
 * a THROWAWAY config at that path (backing up any real one and restoring it on shutdown). Pure
 * checks run without a connection; the executed auth seams use an in-memory SQLite registry.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
define('MP_AUTH_HERMETIC_TEST', true);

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

function reset_auth_test_session(array $values): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }
    session_id('');
    session_start_secure();
    $_SESSION = $values;
    auth_request_session_refused(false);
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
    '8west:session_version' => '7.11',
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

/* ── B10. RS256/JWKS rotation-ready verification. ───────────────────────── */
$keyOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
$opensslConfig = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
if (is_file($opensslConfig)) $keyOptions['config'] = $opensslConfig;
$encodeBytes = static fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$rsa = openssl_pkey_new($keyOptions);
if ($rsa !== false) {
    $exportOptions = is_file($opensslConfig) ? ['config' => $opensslConfig] : [];
    openssl_pkey_export($rsa, $privatePem, null, $exportOptions);
    $rsaDetails = openssl_pkey_get_details($rsa);
    $kid = 'milepost-rs256-test';
    $jwks = ['keys' => [[
        'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid,
        'n' => $encodeBytes($rsaDetails['rsa']['n']), 'e' => $encodeBytes($rsaDetails['rsa']['e']),
    ]]];
    $rsHeader = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid]));
    $rsBody = $b64(json_encode($goodClaims));
    openssl_sign($rsHeader . '.' . $rsBody, $rsSignature, $privatePem, OPENSSL_ALGO_SHA256);
    $rsToken = $rsHeader . '.' . $rsBody . '.' . $encodeBytes($rsSignature);
    t('B10: RS256 token verifies by kid', suite_jwt_verify_rs256_reason($rsToken, $jwks, $iss)[0] !== null);
    t('B11: unknown RS256 kid refuses', suite_jwt_verify_rs256_reason($rsToken, ['keys' => []], $iss)[1] === 'unknown_kid');
    t('B12: RS256 tamper refuses', suite_jwt_verify_rs256_reason($rsToken . 'x', $jwks, $iss)[1] === 'bad_signature');
}

$wrongAlgHeader = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
$wrongAlgBody = $b64(json_encode($goodClaims));
$wrongAlgToken = $wrongAlgHeader . '.' . $wrongAlgBody . '.' . $encodeBytes(
    hash_hmac('sha256', $wrongAlgHeader . '.' . $wrongAlgBody, $secret, true)
);
t('B13: HS256 verifier pins the header algorithm', suite_jwt_verify_reason($wrongAlgToken, $secret, $iss)[1] === 'unexpected_algorithm');
t('B14: an optional canonical authorization version is recognized without integer coercion',
    suite_sso_session_version_claim($goodClaims)
        === ['present' => true, 'valid' => true, 'version' => '7.11']);
t('B15: a present malformed authorization version is fail-closed',
    suite_sso_session_version_claim(array_replace($goodClaims, ['8west:session_version' => '07.11']))
        === ['present' => true, 'valid' => false, 'version' => '07.11']);
t('B16: an absent version remains distinguishable for the consumer-first legacy bridge',
    suite_sso_session_version_claim(array_diff_key($goodClaims, ['8west:session_version' => true]))
        === ['present' => false, 'valid' => true, 'version' => null]);
$_SESSION = [];
suite_sso_pin_session_version($goodClaims);
$exactVersionPinned = ($_SESSION['suite_session_version'] ?? null) === '7.11';
suite_sso_pin_session_version(array_diff_key($goodClaims, ['8west:session_version' => true]));
t('B17: full admission pins the exact string and legacy admission leaves no synthetic version',
    $exactVersionPinned && !isset($_SESSION['suite_session_version']));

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
t('B18: malformed mode refuses valid-claim SSO before authenticated session mutation',
    $ssoModeRefused && $_SESSION === ['sentinel' => 'unchanged'] && !isset($_SESSION['uid']));
unset($CONFIG['tenancy'], $CONFIG['suite_sso'], $_COOKIE['ewid_test']);

/* Active-tenant and local-password containment. */
$tenantDb = new PDO('sqlite::memory:');
$tenantDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$tenantDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$tenantDb->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT NOT NULL, status TEXT NOT NULL)');
$tenantDb->exec("INSERT INTO tenants (id, slug, status) VALUES
    (1, '8west', 'active'), (2, 'drill', 'active'), (3, 'paused', 'suspended')");

$houseTenant = auth_tenant_row(1, $tenantDb);
$externalTenant = auth_tenant_row(2, $tenantDb);
$suspendedTenant = auth_tenant_row(3, $tenantDb);
t('C1: tenant lookup returns the exact requested live registry row',
    is_array($externalTenant) && (int)$externalTenant['id'] === 2 && $externalTenant['slug'] === 'drill');
t('C2: unknown tenant lookup fails closed', auth_tenant_row(99, $tenantDb) === null);
t('C3: an active house tenant admits local break-glass password auth',
    local_password_tenant_decision(1, $houseTenant) === ['ok' => true, 'reason' => 'ok']);
t('C4: an active external tenant still refuses local password auth',
    local_password_tenant_decision(2, $externalTenant)['reason'] === 'local_auth_not_house');
t('C5: a suspended tenant refuses before identity can help',
    local_password_tenant_decision(3, $suspendedTenant)['reason'] === 'tenant_not_active');
t('C6: a row for another tenant cannot satisfy the active-tenant proof',
    auth_tenant_access_decision(2, $houseTenant)['reason'] === 'tenant_mismatch');

/* Continuous SSO-session binding. */
$sessionUser = [
    'id' => 9,
    'tenant_id' => 2,
    'suite_subject' => 't2u9',
    'role' => 'admin',
];
$sessionClaims = [
    'sub' => 't2u9',
    '8west:tenant' => 'drill',
    '8west:products' => ['milepost'],
    '8west:role' => 'owner',
    '8west:session_version' => '7.11',
];
$sessionPins = [
    'auth_origin' => 'sso',
    'suite_subject' => 't2u9',
    'suite_tenant_slug' => 'drill',
    'suite_role' => 'owner',
    'suite_session_version' => '7.11',
];

t('D1: exact subject, tenant, entitlement, role, local mapping and active status remain admitted',
    suite_sso_session_decision($sessionUser, $externalTenant, $sessionClaims, $sessionPins)
        === ['ok' => true, 'reason' => 'ok']);
t('D2: a different current issuer subject refuses the existing session',
    suite_sso_session_decision($sessionUser, $externalTenant,
        array_replace($sessionClaims, ['sub' => 't2u10']), $sessionPins)['reason'] === 'subject_mismatch');
t('D3: a different current issuer tenant refuses the existing session',
    suite_sso_session_decision($sessionUser, $externalTenant,
        array_replace($sessionClaims, ['8west:tenant' => 'other']), $sessionPins)['reason'] === 'tenant_mismatch');
t('D4: removing Milepost refuses the existing session',
    suite_sso_session_decision($sessionUser, $externalTenant,
        array_replace($sessionClaims, ['8west:products' => []]), $sessionPins)['reason'] === 'product_not_entitled');
t('D5: a scalar product claim cannot impersonate the product array',
    suite_sso_session_decision($sessionUser, $externalTenant,
        array_replace($sessionClaims, ['8west:products' => 'milepost']), $sessionPins)['reason'] === 'product_not_entitled');
t('D6: a customer role remains unadmitted',
    suite_sso_session_decision($sessionUser, $externalTenant,
        array_replace($sessionClaims, ['8west:role' => 'client_owner']), $sessionPins)['reason'] === 'role_not_admitted');
t('D7: an admitted but changed issuer role requires fresh SSO',
    suite_sso_session_decision($sessionUser, $externalTenant,
        array_replace($sessionClaims, ['8west:role' => 'admin']), $sessionPins)['reason'] === 'role_mismatch');
t('D8: a stale privileged local role cannot survive a current tech claim',
    suite_sso_session_decision($sessionUser, $externalTenant,
        array_replace($sessionClaims, ['8west:role' => 'tech']),
        array_replace($sessionPins, ['suite_role' => 'tech']))['reason'] === 'role_mismatch');
t('D9: tenant suspension invalidates an otherwise exact SSO session',
    suite_sso_session_decision(
        array_replace($sessionUser, ['tenant_id' => 3]),
        $suspendedTenant,
        array_replace($sessionClaims, ['8west:tenant' => 'paused']),
        array_replace($sessionPins, ['suite_tenant_slug' => 'paused']),
    )['reason'] === 'tenant_not_active');
$missingPins = $sessionPins;
unset($missingPins['suite_role']);
t('D10: a legacy session without the complete immutable binding must reauthenticate',
    suite_sso_session_decision($sessionUser, $externalTenant, $sessionClaims, $missingPins)['reason']
        === 'session_binding_missing');
t('D11: a newer same-subject cookie cannot silently upgrade an established local session',
    suite_sso_session_decision(
        $sessionUser,
        $externalTenant,
        array_replace($sessionClaims, ['8west:session_version' => '8.11']),
        $sessionPins,
    )['reason'] === 'session_version_cookie_mismatch');
t('D12: removing the cookie version from a version-pinned session forces full admission again',
    suite_sso_session_decision(
        $sessionUser,
        $externalTenant,
        array_diff_key($sessionClaims, ['8west:session_version' => true]),
        $sessionPins,
    )['reason'] === 'session_version_cookie_mismatch');
t('D13: a malformed current cookie version is never compared loosely',
    suite_sso_session_decision(
        $sessionUser,
        $externalTenant,
        array_replace($sessionClaims, ['8west:session_version' => '07.11']),
        $sessionPins,
    )['reason'] === 'session_version_invalid');
t('D14: explicit local and SSO origins survive, legacy suite sessions fail toward SSO',
    auth_session_origin(['auth_origin' => 'local']) === 'local'
    && auth_session_origin(['auth_origin' => 'sso']) === 'sso'
    && auth_session_origin(['suite_subject' => 't2u9']) === 'sso');
t('D15: a malformed explicit session origin is not guessed',
    auth_session_origin(['auth_origin' => 'external']) === null);
t('D16: issuer roles map only to Milepost roles that exist',
    suite_sso_local_role('owner') === 'admin'
    && suite_sso_local_role('admin') === 'admin'
    && suite_sso_local_role('tech') === 'tech'
    && suite_sso_local_role('msp_owner') === 'admin'
    && suite_sso_local_role('msp_admin') === 'admin'
    && suite_sso_local_role('msp_tech') === 'tech'
    && suite_sso_local_role('msp_viewer') === null
    && suite_sso_local_role('client_owner') === null
    && suite_sso_local_role('client_admin') === null
    && suite_sso_local_role('client_tech') === null
    && suite_sso_local_role('client_viewer') === null);

$CONFIG['suite_sso'] = [
    'enabled' => true,
    'cookie_name' => 'ewid_test',
    'sso_secret' => $secret,
    'issuer' => $iss,
];
unset($_COOKIE['ewid_test']);
[, $missingCookieReason] = suite_sso_current_claims_reason();
$_COOKIE['ewid_test'] = $makeToken($goodClaims, 'wrong-secret');
[, $badCookieReason] = suite_sso_current_claims_reason();
$_COOKIE['ewid_test'] = $makeToken($goodClaims, $secret);
[$currentClaims, $currentReason] = suite_sso_current_claims_reason();
t('D17: current-cookie verification distinguishes absence, forgery and a valid issuer claim',
    $missingCookieReason === 'no_cookie'
    && $badCookieReason === 'bad_signature'
    && is_array($currentClaims)
    && $currentReason === null);
unset($CONFIG['suite_sso'], $_COOKIE['ewid_test']);

$authSource = file_get_contents(__DIR__ . '/../lib/auth.php');
t('D18: session rehydrate, suite admission and password login are wired to the containment decisions',
    is_string($authSource)
    && str_contains($authSource, 'suite_sso_session_decision($user, $tenantRow, $claims, $_SESSION)')
    && substr_count($authSource, 'suite_revocation_current(') >= 2
    && str_contains($authSource, 'suite_sso_pin_session_version($claims)')
    && str_contains($authSource, 'local_password_tenant_decision($tid, auth_tenant_row($tid, $testPdo))')
    && str_contains($authSource, 'if (auth_request_session_refused()) return false;'));
$refreshStart = strpos($authSource, 'function suite_sso_refresh_claims(');
$refreshEnd = strpos($authSource, 'function require_login(', $refreshStart === false ? 0 : $refreshStart);
$refreshSource = $refreshStart !== false && $refreshEnd !== false
    ? substr($authSource, $refreshStart, $refreshEnd - $refreshStart)
    : '';
t('D19: ordinary same-subject claim refresh cannot mutate the pinned authorization version',
    $refreshSource !== '' && !str_contains($refreshSource, 'suite_session_version'));

/* Execute the production session and password seams against a hermetic two-tenant registry. */
$tenantDb->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'));
$tenantDb->exec('CREATE TABLE users (
    id INTEGER PRIMARY KEY,
    tenant_id INTEGER NOT NULL,
    username TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    full_name TEXT NOT NULL,
    role TEXT NOT NULL,
    email TEXT NOT NULL,
    suite_subject TEXT,
    is_active INTEGER NOT NULL,
    last_login_at TEXT
)');
$houseHash = password_hash('house-secret', PASSWORD_DEFAULT);
$externalHash = password_hash('external-secret', PASSWORD_DEFAULT);
$tenantDb->prepare('INSERT INTO users
    (id, tenant_id, username, password_hash, full_name, role, email, suite_subject, is_active, last_login_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)')->execute([
        1, 1, 'house', $houseHash, 'House Admin', 'admin', 'house@8westit.com', null, null,
    ]);
$tenantDb->prepare('INSERT INTO users
    (id, tenant_id, username, password_hash, full_name, role, email, suite_subject, is_active, last_login_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)')->execute([
        9, 2, 'external', $externalHash, 'External Admin', 'admin', 'admin@drill.example', 't2u9', '2000-01-01 00:00:00',
    ]);

$CONFIG['tenancy'] = ['mode' => 'pool'];
$CONFIG['suite_sso'] = [
    'enabled' => true,
    'cookie_name' => 'ewid_test',
    'sso_secret' => $secret,
    'issuer' => $iss,
    'mfa_policy_mode' => 'off',
    'revocation_cache_path' => sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'milepost-suite-sso-email-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.json',
];
$authAudit = [];
$auditSink = static function ($userId, $agentId, string $action, string $detail) use (&$authAudit): void {
    $authAudit[] = [$userId, $agentId, $action, $detail];
};
$GLOBALS['__MP_AUTH_TEST_PDO'] = $tenantDb;
$GLOBALS['__MP_AUTH_TEST_AUDIT'] = $auditSink;
$boundClaims = array_replace($goodClaims, [
    'sub' => 't2u9',
    'email' => 'admin@drill.example',
    '8west:tenant' => 'drill',
    '8west:products' => ['milepost'],
    '8west:role' => 'owner',
    '8west:session_version' => '7.11',
]);
$boundSession = [
    'uid' => 9,
    'auth_origin' => 'sso',
    'suite_subject' => 't2u9',
    'suite_tenant_slug' => 'drill',
    'suite_role' => 'owner',
    'suite_session_version' => '7.11',
];

$revocationPayload = [
    'generated_at' => gmdate('c'),
    'count' => 0,
    'revoked' => [],
    'authorization_count' => 1,
    'authorizations' => [['sub' => 't2u9', 'session_version' => '7.11']],
];
$GLOBALS['__MP_AUTH_TEST_REVOCATION_FETCH'] = static function (string $url) use (&$revocationPayload, $secret): array {
    $body = json_encode($revocationPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return [
        'status' => 200,
        'body' => $body,
        'headers' => [
            'HTTP/1.1 200 OK',
            'X-Suite-Signature: ' . hash_hmac('sha256', $body, $secret),
        ],
    ];
};
$clearRevocationCache = static function () use (&$CONFIG): void {
    @unlink((string)$CONFIG['suite_sso']['revocation_cache_path']);
};

unset($_COOKIE['ewid_test']);
reset_auth_test_session($boundSession);
$missingResult = current_user();
$missingCleared = $missingResult === null && !isset($_SESSION['uid']) && auth_request_session_refused();
$missingRetry = suite_sso_attempt();
t('D20: a missing current issuer cookie destroys the SSO session and suppresses same-request re-entry',
    $missingCleared && $missingRetry === false);

$_COOKIE['ewid_test'] = $makeToken($boundClaims, 'wrong-secret');
reset_auth_test_session($boundSession);
$forgedResult = current_user();
$forgedCleared = $forgedResult === null && !isset($_SESSION['uid']) && auth_request_session_refused();
$forgedRetry = suite_sso_attempt();
t('D21: a forged current issuer cookie destroys the SSO session and suppresses same-request re-entry',
    $forgedCleared && $forgedRetry === false);

$tenantDb->exec("UPDATE tenants SET status = 'suspended' WHERE id = 2");
$_COOKIE['ewid_test'] = $makeToken($boundClaims, $secret);
reset_auth_test_session($boundSession);
$suspendedResult = current_user();
$suspendedCleared = $suspendedResult === null && !isset($_SESSION['uid']) && auth_request_session_refused();
$suspendedRetry = suite_sso_attempt();
t('D22: tenant suspension destroys an otherwise valid SSO session before it can be returned',
    $suspendedCleared && $suspendedRetry === false);
$tenantDb->exec("UPDATE tenants SET status = 'active' WHERE id = 2");

$clearRevocationCache();
$_COOKIE['ewid_test'] = $makeToken($boundClaims, $secret);
reset_auth_test_session($boundSession);
$matchingVersion = current_user();
t('D23: every authenticated SSO request accepts an exact subject-and-version feed match',
    is_array($matchingVersion) && (int)$matchingVersion['id'] === 9
    && ($_SESSION['suite_session_version'] ?? null) === '7.11');

$revocationPayload['authorizations'][0]['session_version'] = '8.11';
$clearRevocationCache();
reset_auth_test_session($boundSession);
$changedVersion = current_user();
t('D24: a feed version change ends only the old local session',
    $changedVersion === null
    && !isset($_SESSION['uid'])
    && (int)$tenantDb->query('SELECT is_active FROM users WHERE id = 9')->fetchColumn() === 1);

$legacyClaims = array_diff_key($boundClaims, ['8west:session_version' => true]);
$legacySession = array_diff_key($boundSession, ['suite_session_version' => true]);
$revocationPayload = [
    'generated_at' => gmdate('c'),
    'count' => 0,
    'revoked' => [],
];
$clearRevocationCache();
$_COOKIE['ewid_test'] = $makeToken($legacyClaims, $secret);
reset_auth_test_session($legacySession);
$legacyResult = current_user();
t('D25: a pre-cutover session remains valid while the signed feed is still legacy',
    is_array($legacyResult) && !isset($_SESSION['suite_session_version']));

$revocationPayload = [
    'generated_at' => gmdate('c'),
    'count' => 0,
    'revoked' => [],
    'authorization_count' => 1,
    'authorizations' => [['sub' => 't2u9', 'session_version' => '8.11']],
];
$clearRevocationCache();
reset_auth_test_session($legacySession);
$retiredLegacy = current_user();
t('D26: the first v2 feed retires a pre-cutover session with no pinned version',
    $retiredLegacy === null && !isset($_SESSION['uid']));

$revocationPayload = [
    'generated_at' => gmdate('c'),
    'count' => 0,
    'revoked' => [],
    'authorization_count' => 1,
    'authorizations' => [['sub' => 't2u9', 'session_version' => '8.11']],
];
$clearRevocationCache();
$_COOKIE['ewid_test'] = $makeToken(array_replace($boundClaims, ['8west:session_version' => '8.11']), $secret);
reset_auth_test_session($boundSession);
$replacementCookie = current_user();
t('D27: a newer same-subject cookie cannot upgrade the pinned app session',
    $replacementCookie === null && !isset($_SESSION['uid']));

$revocationPayload = [
    'generated_at' => gmdate('c'),
    'count' => 1,
    'revoked' => [[
        'sub' => 't2u9',
        'since' => '2026-08-29 00:00:00',
        'reason' => 'account_disabled',
    ]],
    'authorization_count' => 0,
    'authorizations' => [],
];
$clearRevocationCache();
$_COOKIE['ewid_test'] = $makeToken($boundClaims, $secret);
reset_auth_test_session($boundSession);
$revokedResult = current_user();
t('D28: an explicit issuer revocation ends the local session without permanently disabling the row',
    $revokedResult === null
    && !isset($_SESSION['uid'])
    && (int)$tenantDb->query('SELECT is_active FROM users WHERE id = 9')->fetchColumn() === 1);

unset($_COOKIE['ewid_test']);
reset_auth_test_session([]);
$externalBefore = $tenantDb->query('SELECT last_login_at FROM users WHERE id = 9')->fetchColumn();
$externalLogin = login_attempt('admin@drill.example', 'external-secret');
$externalAfter = $tenantDb->query('SELECT last_login_at FROM users WHERE id = 9')->fetchColumn();
t('D29: a valid external password is refused before uid or last-login mutation',
    $externalLogin === null && !isset($_SESSION['uid']) && $externalAfter === $externalBefore);

reset_auth_test_session([]);
$houseLogin = login_attempt('house@8westit.com', 'house-secret');
$houseLastLogin = $tenantDb->query('SELECT last_login_at FROM users WHERE id = 1')->fetchColumn();
t('D30: the active house password path remains a working local break-glass login',
    is_array($houseLogin) && (int)$houseLogin['id'] === 1
    && ($_SESSION['uid'] ?? null) === 1
    && ($_SESSION['auth_origin'] ?? null) === 'local'
    && is_string($houseLastLogin) && $houseLastLogin !== '');

t('D31: executed refusal audits are fixed and contain no cookie or feed payload',
    count(array_filter($authAudit, static fn(array $row): bool => $row[2] === 'sso_deny')) === 7
    && !str_contains(json_encode($authAudit), 'wrong-secret'));
$clearRevocationCache();
unset($CONFIG['tenancy'], $CONFIG['suite_sso'], $_COOKIE['ewid_test']);
unset(
    $GLOBALS['__MP_AUTH_TEST_PDO'],
    $GLOBALS['__MP_AUTH_TEST_AUDIT'],
    $GLOBALS['__MP_AUTH_TEST_REVOCATION_FETCH'],
);

/* ── C. b64url helper. ──────────────────────────────────────────────────────────────────────── */
t('E1: b64url decode round-trips URL-safe alphabet', suite_jwt_b64url_decode($b64('hello?/+/world')) === 'hello?/+/world');

echo "\n";
if ($FAIL > 0) { echo "SUITE SSO EMAIL TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "SUITE SSO EMAIL TESTS PASSED: all $PASS checks passed.\n";
