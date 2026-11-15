<?php
/**
 * Portal session auth (for the human-facing dashboard) and
 * agent token auth (for the machine-facing API).
 */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';   // the seam + the T-3 resolvers (tenant_resolve_by)
require_once __DIR__ . '/client_dashboard.php';
require_once __DIR__ . '/suite_preferences.php';
require_once __DIR__ . '/suite_revocation.php';
require_once __DIR__ . '/trusted_jwks.php';

/** Suite-wide MFA event contract shared by every 8 West IT 365 consumer. */
const SUITE_MFA_POLICY_VERSION = 'suite-mfa-v1';
const SUITE_MFA_METHODS = ['otp', 'recovery', 'mfa_trusted_device', 'passkey'];
const SUITE_KNOWN_AMR = ['pwd', ...SUITE_MFA_METHODS];
const SUITE_MFA_POLICY_MAX_AGE = 2592000;
const MILEPOST_SUITE_ROLE_CONTRACT = 'milepost_operator_v1';
const MILEPOST_SUITE_ROLE_MAP = [
    'owner' => 'admin',
    'admin' => 'admin',
    'tech' => 'tech',
    'msp_owner' => 'admin',
    'msp_admin' => 'admin',
    'msp_tech' => 'tech',
];

function suite_mfa_policy_mode(mixed $value): string
{
    $mode = is_string($value) ? strtolower(trim($value)) : '';
    return in_array($mode, ['off', 'report', 'enforce'], true) ? $mode : 'report';
}

function suite_amr_valid(mixed $methods): bool
{
    if (!is_array($methods) || !array_is_list($methods) || count($methods) > 10) return false;
    $seen = [];
    foreach ($methods as $method) {
        if (!is_string($method)
            || !in_array($method, SUITE_KNOWN_AMR, true)
            || in_array($method, $seen, true)) {
            return false;
        }
        $seen[] = $method;
    }
    return true;
}

function suite_products_valid(mixed $products): bool
{
    if (!is_array($products) || !array_is_list($products) || count($products) > 64) return false;
    $seen = [];
    foreach ($products as $product) {
        if (!is_string($product)
            || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $product) !== 1
            || in_array($product, $seen, true)) {
            return false;
        }
        $seen[] = $product;
    }
    return true;
}

/** @return array{compliant: bool, reason: string} */
function suite_mfa_policy_evaluate(array $claims, int $now, int $maxAge, int $clockSkew = 120): array
{
    if ($maxAge <= 0 || $maxAge > SUITE_MFA_POLICY_MAX_AGE) {
        return ['compliant' => false, 'reason' => 'mfa_max_age_invalid'];
    }
    if (($claims['8west:auth_policy'] ?? null) !== SUITE_MFA_POLICY_VERSION) {
        return ['compliant' => false, 'reason' => 'contract_missing'];
    }
    if (($claims['8west:mfa_authenticated'] ?? null) !== true) {
        return ['compliant' => false, 'reason' => 'mfa_not_authenticated'];
    }

    $authTime = $claims['auth_time'] ?? null;
    if (! is_int($authTime) || $authTime <= 0 || $authTime > $now + $clockSkew) {
        return ['compliant' => false, 'reason' => 'auth_time_invalid'];
    }

    $methods = $claims['amr'] ?? null;
    if (!suite_amr_valid($methods)) {
        return ['compliant' => false, 'reason' => 'amr_invalid'];
    }
    if (array_intersect($methods, SUITE_MFA_METHODS) === []) {
        return ['compliant' => false, 'reason' => 'mfa_method_missing'];
    }

    $mfaTime = $claims['8west:mfa_time'] ?? null;
    if (! is_int($mfaTime) || $mfaTime <= 0 || $mfaTime > $now + $clockSkew) {
        return ['compliant' => false, 'reason' => 'mfa_time_invalid'];
    }
    if ($now - $mfaTime > $maxAge) {
        return ['compliant' => false, 'reason' => 'mfa_too_old'];
    }

    return ['compliant' => true, 'reason' => 'ok'];
}

/* ── 8 West ID suite SSO: strict HS256/RS256 JWT verify (inlined so the portal has
   no new lib file; the Phase 5.1 hermetic fixture copies lib files by name). ── */
function suite_jwt_b64url_decode(string $data): string
{
    return base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
}

/** @return array{0: array<string,mixed>|null, 1: string|null} */
function suite_jwt_decode_header_reason(string $encodedHeader, string $expectedAlgorithm): array
{
    $raw = suite_jwt_b64url_decode($encodedHeader);
    $shape = json_decode($raw, false);
    $header = json_decode($raw, true);
    if (!$shape instanceof stdClass
        || !is_array($header)
        || ($header['alg'] ?? null) !== $expectedAlgorithm
        || (property_exists($shape, 'crit')
            && (!is_array($shape->crit) || ($header['crit'] ?? null) !== []))) {
        return [null, 'unexpected_algorithm'];
    }
    return [$header, null];
}

/** @return array{0: array<string,mixed>|null, 1: string|null} */
function suite_jwt_decode_claims_reason(string $encodedBody): array
{
    $raw = suite_jwt_b64url_decode($encodedBody);
    $shape = json_decode($raw, false);
    $payload = json_decode($raw, true);
    if (!$shape instanceof stdClass || !is_array($payload) || array_is_list($payload)) {
        return [null, 'bad_payload'];
    }
    if (array_key_exists('aud', $payload)
        || array_key_exists('nonce', $payload)
        || array_key_exists('azp', $payload)) {
        return [null, 'token_type_invalid'];
    }
    if ((property_exists($shape, 'amr') && !is_array($shape->amr))
        || (array_key_exists('amr', $payload) && !suite_amr_valid($payload['amr']))) {
        return [null, 'amr_invalid'];
    }
    if ((property_exists($shape, '8west:products') && !is_array($shape->{'8west:products'}))
        || (array_key_exists('8west:products', $payload)
            && !suite_products_valid($payload['8west:products']))) {
        return [null, 'products_invalid'];
    }
    return [$payload, null];
}

/** Returns the payload array, or null on any failure (bad sig, expired, wrong issuer). */
function suite_jwt_verify(string $token, string $secret, string $issuer): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$header, $body, $sig] = $parts;

    [$decodedHeader] = suite_jwt_decode_header_reason($header, 'HS256');
    if ($decodedHeader === null) return null;

    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$body", $secret, true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $sig)) return null;

    [$payload] = suite_jwt_decode_claims_reason($body);
    if ($payload === null) return null;
    if (($payload['iss'] ?? '') !== $issuer) return null;
    if (($payload['exp'] ?? 0) < time()) return null;
    if (empty($payload['sub']) || empty($payload['email'])) return null;

    return $payload;
}

/**
 * Same verification as suite_jwt_verify(), but says WHY it refused.
 *
 * CLAIMS_CONTRACT_V1 §4.2 requires every deny to be audited, and a bare null
 * cannot be audited usefully — "sign-in failed" reads identically whether the
 * cookie was absent, forged, or simply stale. Returns [payload, null] on
 * success, [null, reason] on failure. Reasons are fixed strings, safe to
 * log: they name the check, never the claim values. suite_jwt_verify() keeps
 * its existing contract for suite_sso_claims() and any other caller.
 *
 * @return array{0: array<string, mixed>|null, 1: string|null}
 */
function suite_jwt_verify_reason(string $token, string $secret, string $issuer): array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return [null, 'malformed_token'];
    [$header, $body, $sig] = $parts;

    [$decodedHeader, $headerReason] = suite_jwt_decode_header_reason($header, 'HS256');
    if ($decodedHeader === null) return [null, $headerReason];

    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$body", $secret, true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $sig)) return [null, 'bad_signature'];

    [$payload, $payloadReason] = suite_jwt_decode_claims_reason($body);
    if ($payload === null) return [null, $payloadReason];
    if (($payload['iss'] ?? '') !== $issuer) return [null, 'wrong_issuer'];
    if (($payload['exp'] ?? 0) < time()) return [null, 'expired_token'];
    if (empty($payload['sub']) || empty($payload['email'])) return [null, 'missing_claims'];

    return [$payload, null];
}

function suite_jwt_asn1_length(int $length): string
{
    if ($length < 128) return chr($length);
    $bytes = ltrim(pack('N', $length), "\0");
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function suite_jwt_asn1_integer(string $bytes): string
{
    $bytes = ltrim($bytes, "\0") ?: "\0";
    if ((ord($bytes[0]) & 0x80) !== 0) $bytes = "\0" . $bytes;
    return "\x02" . suite_jwt_asn1_length(strlen($bytes)) . $bytes;
}

function suite_jwt_jwk_public_key(array $jwk): ?string
{
    if (($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) return null;
    $modulus = suite_jwt_b64url_decode((string)$jwk['n']);
    $exponent = suite_jwt_b64url_decode((string)$jwk['e']);
    if ($modulus === '' || $exponent === '') return null;
    $rsa = suite_jwt_asn1_integer($modulus) . suite_jwt_asn1_integer($exponent);
    $rsa = "\x30" . suite_jwt_asn1_length(strlen($rsa)) . $rsa;
    $algorithm = hex2bin('300d06092a864886f70d0101010500');
    $bitString = "\x03" . suite_jwt_asn1_length(strlen($rsa) + 1) . "\0" . $rsa;
    $spki = $algorithm . $bitString;
    $spki = "\x30" . suite_jwt_asn1_length(strlen($spki)) . $spki;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** @return array{0: array<string,mixed>|null,1:string|null} */
function suite_jwt_verify_rs256_reason(string $token, array $jwks, string $issuer): array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return [null, 'malformed_token'];
    [$header, $body, $sig] = $parts;
    [$decodedHeader, $headerReason] = suite_jwt_decode_header_reason($header, 'RS256');
    if ($decodedHeader === null) return [null, $headerReason];
    $kid = (string)($decodedHeader['kid'] ?? '');
    if ($kid === '') return [null, 'missing_kid'];
    $match = null;
    foreach ((array)($jwks['keys'] ?? []) as $jwk) {
        if (is_array($jwk) && hash_equals((string)($jwk['kid'] ?? ''), $kid)) { $match = $jwk; break; }
    }
    if ($match === null || ($match['alg'] ?? 'RS256') !== 'RS256') return [null, 'unknown_kid'];
    $publicKey = suite_jwt_jwk_public_key($match);
    if ($publicKey === null) return [null, 'bad_jwk'];
    if (openssl_verify($header . '.' . $body, suite_jwt_b64url_decode($sig), $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
        return [null, 'bad_signature'];
    }
    [$payload, $payloadReason] = suite_jwt_decode_claims_reason($body);
    if ($payload === null) return [null, $payloadReason];
    if (($payload['iss'] ?? '') !== $issuer) return [null, 'wrong_issuer'];
    if (($payload['exp'] ?? 0) < time()) return [null, 'expired_token'];
    if (empty($payload['sub']) || empty($payload['email'])) return [null, 'missing_claims'];
    return [$payload, null];
}

function suite_jwt_load_jwks(string $url, string $cachePath, int $ttl = 3600, bool $force = false): ?array
{
    return \EightWest\Id\Security\TrustedJwks::load($url, $cachePath, $ttl, $force);
}

/** @return array{0: array<string,mixed>|null,1:string|null} */
function suite_jwt_verify_configured(string $token, array $sso): array
{
    $parts = explode('.', $token);
    $header = count($parts) === 3 ? json_decode(suite_jwt_b64url_decode($parts[0]), true) : null;
    if (!is_array($header)) return [null, 'malformed_token'];
    $alg = (string)($header['alg'] ?? '');
    $allowed = (array)($sso['token_algorithms'] ?? ['HS256']);
    $issuer = (string)($sso['issuer'] ?? 'https://id.8westit.com');
    if (!in_array($alg, $allowed, true)) return [null, 'unexpected_algorithm'];
    if ($alg === 'HS256') return suite_jwt_verify_reason($token, (string)($sso['sso_secret'] ?? ''), $issuer);
    if ($alg !== 'RS256') return [null, 'unexpected_algorithm'];
    $url = (string)($sso['jwks_url'] ?? rtrim($issuer, '/') . '/.well-known/jwks.json');
    if (!\EightWest\Id\Security\TrustedJwks::sameOrigin($url, $issuer)) return [null, 'jwks_unavailable'];
    $cache = (string)($sso['jwks_cache_path'] ?? '/var/cache/8west/milepost/jwks.json');
    $jwks = suite_jwt_load_jwks($url, $cache);
    if ($jwks === null) return [null, 'jwks_unavailable'];
    $result = suite_jwt_verify_rs256_reason($token, $jwks, $issuer);
    if ($result[0] === null && $result[1] === 'unknown_kid') {
        $fresh = suite_jwt_load_jwks($url, $cache, 3600, true);
        if ($fresh !== null) $result = suite_jwt_verify_rs256_reason($token, $fresh, $issuer);
    }
    return $result;
}

/**
 * Audit a refused suite sign-in and fail closed (CLAIMS_CONTRACT_V1 §4.2:
 * fail closed on every error shape, every deny audit-logged app-side).
 *
 * The visitor is told nothing specific — they land on the same login page as
 * before — while the audit log names the check that failed: the reason code
 * plus, once the signature has verified, the subject. Never claim payloads
 * (tenant slugs, roles, addresses): an audit row should not become a place
 * where claim data accumulates in plaintext. House style matches the
 * existing 'login' / 'failed user=…' rows, IP recorded by audit().
 */
function suite_sso_refuse(string $reason, ?string $subject = null): bool
{
    [, $testAuditSink] = auth_hermetic_test_dependencies();
    $detail = 'reason=' . $reason . ($subject !== null ? ' sub=' . $subject : '');
    if ($testAuditSink !== null) {
        $testAuditSink(null, null, 'sso_deny', $detail);
    } else {
        audit(null, null, 'sso_deny', $detail);
    }
    return false;
}

function session_start_secure(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = cfg('force_https') ? true : false;
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('EIGHTWEST_RMM');
    session_start();
}

/** @return array{0: PDO|null, 1: callable|null} */
function auth_hermetic_test_dependencies(): array
{
    if (PHP_SAPI !== 'cli' || !defined('MP_AUTH_HERMETIC_TEST') || MP_AUTH_HERMETIC_TEST !== true) {
        return [null, null];
    }
    $pdo = $GLOBALS['__MP_AUTH_TEST_PDO'] ?? null;
    $auditSink = $GLOBALS['__MP_AUTH_TEST_AUDIT'] ?? null;
    return [$pdo instanceof PDO ? $pdo : null, is_callable($auditSink) ? $auditSink : null];
}

/**
 * The authentication source carried by a local PHP session.
 *
 * New sessions always carry an explicit marker. A pre-release session that has
 * a suite subject but no marker is treated as SSO-origin (the fail-closed
 * direction); it will be required to re-establish the complete binding below.
 */
function auth_session_origin(array $session): ?string
{
    $origin = $session['auth_origin'] ?? null;
    if ($origin === 'local' || $origin === 'sso') return $origin;
    if ($origin !== null) return null;

    $legacySubject = $session['suite_subject'] ?? null;
    return is_string($legacySubject) && $legacySubject !== '' ? 'sso' : 'local';
}

/** The live tenant row used at every human authentication boundary. */
function auth_tenant_row(int $tenantId, ?PDO $pdo = null): ?array
{
    if ($tenantId <= 0) return null;
    $stmt = ($pdo ?? db())->prepare('SELECT id, slug, status FROM tenants WHERE id = ?');
    $stmt->execute([$tenantId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/** @return array{ok: bool, reason: string} */
function auth_tenant_access_decision(int $tenantId, ?array $tenantRow): array
{
    if ($tenantRow === null) return ['ok' => false, 'reason' => 'tenant_unknown'];
    if ((int)($tenantRow['id'] ?? 0) !== $tenantId) {
        return ['ok' => false, 'reason' => 'tenant_mismatch'];
    }
    if ((string)($tenantRow['status'] ?? '') !== 'active') {
        return ['ok' => false, 'reason' => 'tenant_not_active'];
    }
    return ['ok' => true, 'reason' => 'ok'];
}

/** @return array{ok: bool, reason: string} */
function local_password_tenant_decision(int $tenantId, ?array $tenantRow): array
{
    $tenant = auth_tenant_access_decision($tenantId, $tenantRow);
    if (!$tenant['ok']) return $tenant;
    if ($tenantId !== MP_SINGLE_TENANT_ID) {
        return ['ok' => false, 'reason' => 'local_auth_not_house'];
    }
    return ['ok' => true, 'reason' => 'ok'];
}

/** Map an admitted issuer role to Milepost's deliberately smaller local role set. */
function suite_sso_local_role(mixed $suiteRole): ?string
{
    if (!is_string($suiteRole)) return null;
    // Milepost has no read-only local role. msp_viewer, readonly, custodian,
    // every client_* role, and every unknown value fail closed.
    return MILEPOST_SUITE_ROLE_MAP[$suiteRole] ?? null;
}

/** @return array{present:bool,valid:bool,version:?string} */
function suite_sso_session_version_claim(array $claims): array
{
    if (!array_key_exists('8west:session_version', $claims)) {
        return ['present' => false, 'valid' => true, 'version' => null];
    }
    $version = $claims['8west:session_version'];
    return [
        'present' => true,
        'valid' => suite_session_version_valid($version),
        'version' => is_string($version) ? $version : null,
    ];
}

/** Pin only at full suite admission; ordinary claim refresh must never upgrade this value. */
function suite_sso_pin_session_version(array $claims): void
{
    $claim = suite_sso_session_version_claim($claims);
    if ($claim['present'] && $claim['valid']) {
        $_SESSION['suite_session_version'] = $claim['version'];
        return;
    }

    // Consumer-first compatibility: an old cookie may establish a session
    // while the signed feed is still legacy. The first v2 feed retires it.
    unset($_SESSION['suite_session_version']);
}

/**
 * Re-authorize an existing SSO-origin session against the current signed claim.
 *
 * The session pins the exact issuer subject, tenant slug and issuer role that
 * established it. A changed authority logs out and must pass the fresh SSO path
 * before a differently privileged session can exist.
 *
 * @return array{ok: bool, reason: string}
 */
function suite_sso_session_decision(array $user, ?array $tenantRow, array $claims, array $session): array
{
    $tenantId = (int)($user['tenant_id'] ?? 0);
    $tenant = auth_tenant_access_decision($tenantId, $tenantRow);
    if (!$tenant['ok']) return $tenant;

    $pinnedSubject = $session['suite_subject'] ?? null;
    $pinnedTenant = $session['suite_tenant_slug'] ?? null;
    $pinnedRole = $session['suite_role'] ?? null;
    if (!is_string($pinnedSubject) || $pinnedSubject === ''
        || !is_string($pinnedTenant) || $pinnedTenant === ''
        || !is_string($pinnedRole) || $pinnedRole === '') {
        return ['ok' => false, 'reason' => 'session_binding_missing'];
    }

    $subject = $claims['sub'] ?? null;
    $userSubject = $user['suite_subject'] ?? null;
    if (!is_string($subject) || trim($subject) === ''
        || !is_string($userSubject) || $userSubject === ''
        || !hash_equals($pinnedSubject, trim($subject))
        || !hash_equals($userSubject, trim($subject))) {
        return ['ok' => false, 'reason' => 'subject_mismatch'];
    }

    $versionClaim = suite_sso_session_version_claim($claims);
    if (!$versionClaim['valid']) {
        return ['ok' => false, 'reason' => 'session_version_invalid'];
    }
    $hasPinnedVersion = array_key_exists('suite_session_version', $session);
    $pinnedVersion = $session['suite_session_version'] ?? null;
    if ($hasPinnedVersion && !suite_session_version_valid($pinnedVersion)) {
        return ['ok' => false, 'reason' => 'session_version_binding_invalid'];
    }
    if ($hasPinnedVersion
        && (!$versionClaim['present']
            || !hash_equals((string)$pinnedVersion, (string)$versionClaim['version']))) {
        // A replacement same-subject cookie is not allowed to upgrade an
        // already-established local session. It must re-run full SSO admission.
        return ['ok' => false, 'reason' => 'session_version_cookie_mismatch'];
    }

    $slug = $claims['8west:tenant'] ?? null;
    $liveSlug = $tenantRow['slug'] ?? null;
    if (!is_string($slug) || !mp_tenant_slug_valid($slug)
        || !is_string($liveSlug)
        || !hash_equals($pinnedTenant, $slug)
        || !hash_equals($liveSlug, $slug)) {
        return ['ok' => false, 'reason' => 'tenant_mismatch'];
    }

    $products = $claims['8west:products'] ?? null;
    if (!is_array($products) || !in_array('milepost', $products, true)) {
        return ['ok' => false, 'reason' => 'product_not_entitled'];
    }

    $suiteRole = $claims['8west:role'] ?? null;
    $localRole = suite_sso_local_role($suiteRole);
    if ($localRole === null) return ['ok' => false, 'reason' => 'role_not_admitted'];
    if (!hash_equals($pinnedRole, (string)$suiteRole)
        || !hash_equals($localRole, (string)($user['role'] ?? ''))) {
        return ['ok' => false, 'reason' => 'role_mismatch'];
    }

    return ['ok' => true, 'reason' => 'ok'];
}

/** Prevent require_login() from silently re-authenticating a session refused earlier in this request. */
function auth_request_session_refused(?bool $set = null): bool
{
    static $refused = false;
    if ($set !== null) $refused = $set;
    return $refused;
}

/** Destroy authenticated state before writing the fixed, payload-free refusal audit. */
function auth_session_refuse(string $reason, ?callable $auditSink = null): ?array
{
    $origin = auth_session_origin($_SESSION);
    $subject = $_SESSION['suite_subject'] ?? null;
    $subject = is_string($subject) && $subject !== '' ? $subject : null;
    logout();
    auth_request_session_refused(true);

    if ($auditSink !== null) {
        $action = $origin === 'sso' ? 'sso_deny' : 'login';
        $detail = $origin === 'sso'
            ? 'reason=' . $reason . ($subject !== null ? ' sub=' . $subject : '')
            : 'session_refused reason=' . $reason;
        $auditSink(null, null, $action, $detail);
    } elseif ($origin === 'sso') {
        suite_sso_refuse($reason, $subject);
    } else {
        audit(null, null, 'login', 'session_refused reason=' . $reason);
    }
    return null;
}

function current_user(): ?array
{
    [$testPdo, $testAuditSink] = auth_hermetic_test_dependencies();
    session_start_secure();
    if (empty($_SESSION['uid'])) return null;

    // An existing cookie is not authority to run under a malformed mode or an incompatible live
    // registry. Destroy the authenticated state before surfacing the fixed refusal so even an error
    // handler or a second auth check in this request cannot keep treating the uid as signed in.
    try {
        if ($testPdo === null) {
            $runtimeMode = tenant_mode();
        } else {
            $runtimeMode = tenant_mode($testPdo);
        }
    } catch (TenantModeInvalid $e) {
        logout();
        throw $e;
    }

    static $user = null;
    if ($user === null) {
        // Session rehydrate is a RESOLVER (T-3): the row it returns carries tenant_id, which is
        // where tenant_current() learns the acting tenant — the session itself stores only the uid,
        // so the tenant can never go stale in a cookie. It must NOT go through tenant_query():
        // tenant_prepare() resolves the tenant via this very function, and the loop would never end.
        $user = tenant_resolve_by('user_id', (int)$_SESSION['uid'], $testPdo);
    }
    if (!$user) return auth_session_refuse('user_inactive', $testAuditSink);

    $tenantId = tenant_resolve($user, $runtimeMode);
    if ($tenantId === null) return auth_session_refuse('tenant_unresolved', $testAuditSink);
    try {
        $tenantRow = auth_tenant_row($tenantId, $testPdo);
    } catch (Throwable $e) {
        // Database/schema uncertainty is not authority. Clear the session before surfacing the
        // infrastructure failure so no error handler can continue with the cached user row.
        logout();
        auth_request_session_refused(true);
        throw $e;
    }

    $origin = auth_session_origin($_SESSION);
    if ($origin === null) return auth_session_refuse('session_origin_invalid', $testAuditSink);

    if ($origin === 'local') {
        $local = local_password_tenant_decision($tenantId, $tenantRow);
        if (!$local['ok']) return auth_session_refuse($local['reason'], $testAuditSink);
        return $user;
    }

    [$claims, $claimReason] = suite_sso_current_claims_reason();
    if ($claims === null) return auth_session_refuse($claimReason ?? 'token_rejected', $testAuditSink);
    if (array_key_exists('amr', $claims) && !suite_amr_valid($claims['amr'])) {
        return auth_session_refuse('amr_invalid', $testAuditSink);
    }

    $session = suite_sso_session_decision($user, $tenantRow, $claims, $_SESSION);
    if (!$session['ok']) return auth_session_refuse($session['reason'], $testAuditSink);

    $sso = cfg('suite_sso', []);
    try {
        $authorization = suite_revocation_decision(
            suite_revocation_current(is_array($sso) ? $sso : []),
            (string)$_SESSION['suite_subject'],
            $_SESSION['suite_session_version'] ?? null,
        );
    } catch (Throwable) {
        return auth_session_refuse('suite_authorization_feed_error', $testAuditSink);
    }
    if ($authorization['action'] !== 'allow') {
        // Explicit revocation and version mismatch both end only this local
        // session. 8 West ID remains authoritative and may later restore it.
        return auth_session_refuse('suite_' . $authorization['reason'], $testAuditSink);
    }
    $policyMode = suite_mfa_policy_mode(is_array($sso) ? ($sso['mfa_policy_mode'] ?? 'report') : 'report');
    if ($policyMode === 'enforce') {
        $policy = suite_mfa_policy_evaluate(
            $claims,
            time(),
            (int)(is_array($sso) ? ($sso['mfa_max_age'] ?? SUITE_MFA_POLICY_MAX_AGE) : SUITE_MFA_POLICY_MAX_AGE),
        );
        if (!$policy['compliant']) return auth_session_refuse('mfa_policy_' . $policy['reason'], $testAuditSink);
    }

    suite_sso_refresh_claims($claims);
    return $user;
}

/**
 * Verify the 8 West ID suite cookie and return its claims (or null).
 * Shared by suite_sso_attempt() and suite_sso_refresh_claims().
 */
function suite_sso_claims(): ?array
{
    [$claims] = suite_sso_current_claims_reason();
    return $claims;
}

/**
 * Verify the current issuer cookie while retaining the fixed refusal reason.
 *
 * @return array{0: array<string, mixed>|null, 1: string|null}
 */
function suite_sso_current_claims_reason(): array
{
    $sso = cfg('suite_sso', []);
    if (!is_array($sso) || empty($sso['enabled'])) return [null, 'sso_disabled'];
    $token = (string)($_COOKIE[(string)($sso['cookie_name'] ?? 'ewid_token')] ?? '');
    if ($token === '') return [null, 'no_cookie'];
    return suite_jwt_verify_configured($token, $sso);
}

/**
 * Suite-wide settings sync: when the 8 West ID token changes (theme/avatar
 * updated at id.8westit.com), refresh the session copies. Render uses them
 * to apply the theme and show the central avatar. Cheap: one HMAC per request.
 */
function suite_sso_refresh_claims(?array $verifiedClaims = null): void
{
    $claims = $verifiedClaims ?? suite_sso_claims();
    if ($claims === null) {
        // No valid suite token on THIS request: the suite session is over (expired, signed out at
        // id.8westit.com, or this was always a local Milepost login). Entitlements must not linger
        // — a stale list would keep offering app tiles to someone whose suite access has ended.
        // Deliberately narrower than the theme/avatar keys above, which are harmless presentation
        // and are left alone so this stays a drawer change, not an unrelated behaviour change.
        unset($_SESSION['suite_products']);
        return;
    }
    // The entitlement list rides the etag too: a product granted or revoked at id.8westit.com must
    // change the app drawer on the next token, not linger until the theme happens to change.
    $productsSig = json_encode($claims['8west:products'] ?? null);
    $preferencesSig = json_encode($claims['8west:preferences'] ?? null);
    $etag = $claims['sub'] . '|' . ($claims['8west:theme'] ?? '') . '|' . ($claims['8west:avatar'] ?? '')
        . '|' . ($claims['name'] ?? '') . '|' . ($claims['email'] ?? '')
        . '|' . (string)$productsSig . '|' . (string)$preferencesSig . '|' . ($claims['exp'] ?? '');
    if (($_SESSION['suite_claims_etag'] ?? '') === $etag) return;
    $_SESSION['suite_claims_etag'] = $etag;
    // Stored verbatim from the VERIFIED token; suite_apps.php filters it closed-world at render.
    // Its presence is also how the drawer knows this is a suite session at all (a local Milepost
    // login never sets it), so it is written on every refresh — including as [] — never left stale.
    $_SESSION['suite_products'] = is_array($claims['8west:products'] ?? null) ? $claims['8west:products'] : [];
    $_SESSION['suite_preferences'] = suite_preferences_from_claim($claims);
    $_SESSION['suite_theme'] = $_SESSION['suite_preferences']['theme'];
    $_SESSION['suite_avatar'] = is_string($claims['8west:avatar'] ?? null) ? $claims['8west:avatar'] : null;
    // The 8 West ID identity as the person sees it in every suite app (w365 identity rule): the
    // token's `name` and `email`, shown in the account menu instead of the Milepost account name.
    $_SESSION['suite_name'] = trim((string)($claims['name'] ?? ''));
    $_SESSION['suite_email'] = trim((string)($claims['email'] ?? ''));
    // WHOSE avatar this is, keyed on the IMMUTABLE suite subject (`sub`, e.g. "t1u1") — the same
    // value users.suite_subject stores and that SSO already maps identities on.
    //
    // This replaced an email-local-part check (`suite_avatar_username`) compared against the Milepost
    // USERNAME. That only matched when a person's Milepost username happened to equal their 8 West ID
    // email prefix — for the founder, "seckcey" vs "frank" — so the avatar silently fell back to a
    // letter. The intent was right (never show one person's photo to another); the key was wrong.
    // `sub` is the identifier both sides already agree on, and it does not drift when an email changes.
    $_SESSION['suite_subject'] = is_string($claims['sub'] ?? null) ? $claims['sub'] : null;
    // Retired, but cleared rather than left behind: a stale value would otherwise sit in live sessions
    // long after the code stopped writing it.
    unset($_SESSION['suite_avatar_username']);
}

/** Redirect to login if not authenticated. Returns the user row otherwise. */
function require_login(?string $returnTo = null): array
{
    $u = current_user();
    if (!$u && !auth_request_session_refused() && suite_sso_attempt()) {
        $u = current_user();
    }
    if (!$u) {
        header('Location: ' . client_dashboard_login_location($returnTo));
        exit;
    }
    return $u;
}

/**
 * 8 West ID suite SSO (Phase 1: signed suite cookie from id.8westit.com).
 *
 * HARD-GATED on the DEFAULT-OFF 'suite_sso.enabled' kill-switch. When off,
 * the suite cookie is ignored entirely and nothing below runs (intentional
 * state, not a deny — nothing is logged).
 *
 * Identity: users are mapped by the IMMUTABLE 8 West ID subject (sub =
 * t{tenant}u{user}, CLAIMS_CONTRACT_V1 rev 2 §4.4), never by email. Accounts
 * that predate suite entry are claimed once — users.email first (the
 * canonical, operator-set mapping), then the local-part username fallback,
 * restricted to rows with no subject yet — and backfilled, so every later
 * sign-in goes through the subject. New users are auto-provisioned from the
 * token's claims with the subject written at creation (8 West ID is the
 * master user list). A changed address syncs onto the matched account
 * instead of splitting one human into two.
 *
 * Tenant (Phase 7 / T-3): the token's `8west:tenant` claim — the tenant
 * SLUG, the ratified join key (CLAIMS_CONTRACT_V1 §2) — is resolved against
 * Milepost's `tenants` registry BEFORE any user is looked up. An unknown
 * slug, a non-active tenant, and a user row belonging to a different tenant
 * each refuse with their own audited reason. Ids are never matched: Milepost
 * and 8 West ID number their tenants independently, and the slug is the
 * contract. The rev-2 claim is mandatory: a token carrying no tenant claim
 * is refused in every tenancy mode because no continuous session binding can be pinned.
 * Provisioned users are stamped with the resolved tenant at creation, and
 * the account-claim lookups are scoped to that tenant, so a claim can never
 * bind the subject to another MSP's account.
 *
 * Audience (contract §4.3 + MSP addendum): Milepost is operator-facing and
 * admits only issuer roles this app can enforce. House owner/admin and MSP
 * owner/admin map to local admin; house tech and msp_tech map to local tech.
 * Customer roles, `readonly`, and `msp_viewer` are denied outright
 * (role_not_admitted), because Milepost has no viewer role — its ENUM is
 * (admin, tech) — and mapping a viewer to tech would silently grant writes.
 *
 * Every refusal is audit-logged with a fixed reason code (suite_sso_refuse).
 * Roles map: owner/admin/msp_owner/msp_admin → admin; tech/msp_tech → tech.
 * Agent token auth is untouched.
 */

/** SSO user mapping (pure): an explicit users.email match beats the local-part username row. */
function suite_sso_pick_user(?array $byEmail, ?array $byLocalPart): ?array
{
    return $byEmail ?? $byLocalPart;
}

function suite_sso_attempt(): bool
{
    [$testPdo] = auth_hermetic_test_dependencies();
    if (auth_request_session_refused()) return false;
    $sso = cfg('suite_sso', []);
    if (!is_array($sso) || empty($sso['enabled'])) return false; // kill-switch: intentional, not a deny

    [$claims, $reason] = suite_sso_current_claims_reason();
    if ($claims === null) return suite_sso_refuse($reason ?? 'token_rejected');

    $subjectClaim = $claims['sub'] ?? null;
    if (!is_string($subjectClaim) || trim($subjectClaim) === '') {
        return suite_sso_refuse('missing_claims');
    }
    $subject = trim($subjectClaim);
    $sessionVersionClaim = suite_sso_session_version_claim($claims);
    if (!$sessionVersionClaim['valid']) {
        return suite_sso_refuse('session_version_invalid', $subject);
    }
    if (array_key_exists('amr', $claims) && !suite_amr_valid($claims['amr'])) {
        return suite_sso_refuse('amr_invalid', $subject);
    }

    // Validate the configured mode against the live registry before this path can provision a user
    // or mutate an authenticated session. Reuse the result below; ordinary mode validation is cached
    // for the rest of this request, but keeping the value explicit makes the admission decision clear.
    $runtimeMode = tenant_mode($testPdo);

    $policyMode = suite_mfa_policy_mode($sso['mfa_policy_mode'] ?? 'report');
    $policy = $policyMode === 'off'
        ? ['compliant' => true, 'reason' => 'off']
        : suite_mfa_policy_evaluate(
            $claims,
            time(),
            (int)($sso['mfa_max_age'] ?? SUITE_MFA_POLICY_MAX_AGE),
        );
    if ($policyMode === 'enforce' && ! $policy['compliant']) {
        return suite_sso_refuse('mfa_policy_' . $policy['reason'], $subject);
    }
    $products = $claims['8west:products'] ?? null;
    if (!is_array($products) || !in_array('milepost', $products, true)) {
        return suite_sso_refuse('product_not_entitled', $subject);
    }

    // House and MSP operator roles only (contract §4.3 + MSP addendum), and
    // only the ones Milepost can honour. `readonly` and `msp_viewer` are not
    // admitted: the app's role ENUM is (admin, tech) with no viewer role, so
    // mapping either viewer role to tech would silently grant write access.
    // Customer roles and unknown role strings fail closed the same way.
    $suiteRoleClaim = $claims['8west:role'] ?? null;
    $localRole = suite_sso_local_role($suiteRoleClaim);
    if ($localRole === null) {
        return suite_sso_refuse('role_not_admitted', $subject);
    }
    $suiteRole = (string)$suiteRoleClaim;

    $email = mb_strtolower(trim((string)($claims['email'] ?? '')));
    $local = strstr($email, '@', true);
    if ($local === false || $local === '') return suite_sso_refuse('missing_claims', $subject);

    // ── Tenant resolution (Phase 7 / T-3) — BEFORE any user is looked up. ──
    // The claim is the tenant SLUG, verbatim (CLAIMS_CONTRACT_V1 §2); ids are
    // never matched. Every refusal below is fail-closed: nobody is ever
    // admitted to tenant 1 because their claim did not resolve.
    $slugClaim = $claims['8west:tenant'] ?? null;
    if ($slugClaim !== null && (!is_string($slugClaim) || !mp_tenant_slug_valid($slugClaim))) {
        return suite_sso_refuse('tenant_claim_invalid', $subject);
    }
    // Registry presence doubles as the T-2 schema marker: the tenants table
    // and the users.tenant_id columns were applied together (2026-08-09).
    $t2 = mp_tenant_registry_exists();
    if (!$t2) {
        // Pre-T-2 database (development only — production has the schema).
        // Single mode keeps working as the one tenant; pool mode without the
        // registry would have to guess, so it refuses.
        if ($runtimeMode !== 'single') return suite_sso_refuse('tenant_registry_missing', $subject);
        $tenantId = MP_SINGLE_TENANT_ID;
    } elseif ($slugClaim === null) {
        // A continuously tenant-bound session cannot pin an absent join key. The rev-2 claims
        // contract requires this value, so missing means refusal in every runtime mode.
        return suite_sso_refuse('tenant_claim_missing', $subject);
    } else {
        $tenantRow = tenant_registry_lookup($slugClaim);
        if ($tenantRow === null) return suite_sso_refuse('tenant_unknown', $subject);
        if ((string)($tenantRow['status'] ?? '') !== 'active') {
            // Suspended/closed tenants keep their data; their technicians do
            // not keep their sessions. Lifecycle workflow is T-6 — this is
            // only the fail-closed door.
            return suite_sso_refuse('tenant_not_active', $subject);
        }
        $tenantId = (int)$tenantRow['id'];
    }

    // The signed feed is checked before subject mapping, provisioning, role
    // sync, email sync, last-login writes, or authenticated session mutation.
    // A legacy feed permits a legacy cookie; v2 requires the exact version.
    try {
        $authorization = suite_revocation_decision(
            suite_revocation_current($sso),
            $subject,
            $sessionVersionClaim['version'],
        );
    } catch (Throwable) {
        return suite_sso_refuse('suite_authorization_feed_error', $subject);
    }
    if ($authorization['action'] !== 'allow') {
        return suite_sso_refuse('suite_' . $authorization['reason'], $subject);
    }
    if ($policyMode === 'report' && ! $policy['compliant']) {
        audit(null, null, 'sso_mfa_report', 'reason=' . $policy['reason'] . ' sub=' . $subject);
    }

    // Map by the immutable subject first: it never changes, so an email
    // change cannot strand or split the account. A RESOLVER — the subject is
    // globally unique, and the row it finds carries the tenant to check.
    $user = tenant_resolve_by('suite_subject', $subject);
    if ($user !== null && array_key_exists('tenant_id', $user) && (int)$user['tenant_id'] !== $tenantId) {
        // The token says one MSP, the account belongs to another. Refusing
        // here — before the backfill/sync writes below — is what keeps a
        // mis-issued token from operating another tenant's account.
        return suite_sso_refuse('tenant_mismatch', $subject);
    }
    // A person an administrator removed stays removed, in every workspace (Frankie, 2026-11-11).
    // Their row is kept for exactly this: found by their own 8 West ID identity, they are refused
    // here, before an address is synced, a role is applied or anything else is written.
    if ($user !== null && !empty($user['removed_at'])) {
        return suite_sso_refuse('user_removed', $subject);
    }

    if (!$user) {
        // One-time claim for accounts that predate suite entry: the existing
        // email / local-part mapping, restricted to rows with no subject yet,
        // then backfilled so every later sign-in goes through the subject.
        // Both lookups are scoped to the RESOLVED tenant — an email match in
        // another MSP must stay invisible here, or the claim would bind this
        // subject to a foreign account.
        $byEmail = null;
        if ($email !== '') {
            // Canonical first: users.email (never match the '' default of unmigrated rows).
            // The tenant predicate is UNCONDITIONAL since T-7 (the SQL must be inline and static
            // for the predicate guard to read it): a pre-T-2 database now errors here rather than
            // matching unscoped, which is the fail-closed direction — T-7 requires the T-2 schema.
            $stmt = tenant_prepare(db(),
                "SELECT * FROM users WHERE email <> '' AND email = ? AND suite_subject IS NULL AND tenant_id = ?",
                $tenantId);
            $stmt->execute([$email, $tenantId]);
            $byEmail = $stmt->fetch() ?: null;
        }
        // Fallback: username == email local-part (suite convention).
        $stmt = tenant_prepare(db(),
            'SELECT * FROM users WHERE username = ? AND suite_subject IS NULL AND tenant_id = ?',
            $tenantId);
        $stmt->execute([mb_substr($local, 0, 64), $tenantId]);
        $byLocal = $stmt->fetch() ?: null;

        // A removed person's row is never claimed. Matched by its address, the sign-in is refused
        // and the row keeps the identity it had: binding this subject to it would hand the row to
        // whoever holds that address now.
        if ($byEmail !== null && !empty($byEmail['removed_at'])) {
            return suite_sso_refuse('user_removed', $subject);
        }
        if ($byLocal !== null && !empty($byLocal['removed_at'])) {
            // Matched only by a username. A removed row with no address of its own is known by
            // nothing but that username, so with no address match either this is taken to be the
            // removed person and refused: otherwise they would be made a fresh account under the
            // next free name. A removed row that has an address belongs to that address, and is
            // simply not a candidate here.
            if ($byEmail === null && trim((string)($byLocal['email'] ?? '')) === '') {
                return suite_sso_refuse('user_removed', $subject);
            }
            $byLocal = null;
        }

        $user = suite_sso_pick_user($byEmail, $byLocal);

        // Ambiguity worth a log line: email and local-part matched DIFFERENT
        // rows. The canonical email row wins (documented mapping), but the
        // subject is about to be bound permanently — a silent wrong claim is
        // irreversible in practice, so make it diagnosable. Local row ids
        // only, no claim payloads.
        if ($user && $byEmail && $byLocal && (int)$byEmail['id'] !== (int)$byLocal['id']) {
            audit(null, null, 'sso_claim_ambiguous',
                'sub=' . $subject . ' email_row=' . (int)$byEmail['id']
                . ' localpart_row=' . (int)$byLocal['id'] . ' claimed=email_row');
        }

        // The claim is written below, together with the address, so that a refusal there leaves
        // this row exactly as it was.
        $claimed = $user !== null;
    }

    if ($user) {
        // Existing account: keep the address in step with 8 West ID, the
        // master user list. Matching happens on the subject, so a changed
        // email updates this record rather than minting a second account.
        $syncEmail = $email !== '' && mb_strtolower((string)($user['email'] ?? '')) !== $email;
        // The new address may already belong to another account, in any workspace, a removed one
        // included. That is a refusal, never a database error on the person's screen. A row that is
        // being claimed gets its identity and its address in ONE statement: if the address is
        // refused, the identity is not tied to the row either, and its real owner can still claim it.
        try {
            if (!empty($claimed) && $syncEmail) {
                tenant_query(db(), 'UPDATE users SET suite_subject = ?, email = ? WHERE id = ? AND tenant_id = ?',
                    [$subject, $email, (int)$user['id'], $tenantId], $tenantId);
            } elseif (!empty($claimed)) {
                tenant_query(db(), 'UPDATE users SET suite_subject = ? WHERE id = ? AND tenant_id = ?',
                    [$subject, (int)$user['id'], $tenantId], $tenantId);
            } elseif ($syncEmail) {
                tenant_query(db(), 'UPDATE users SET email = ? WHERE id = ? AND tenant_id = ?',
                    [$email, (int)$user['id'], $tenantId], $tenantId);
            }
        } catch (PDOException $collision) {
            if ((string)$collision->getCode() !== '23000') throw $collision;
            return suite_sso_refuse('account_conflict', $subject);
        }
    } else {
        // Auto-provision from the master user list at id.8westit.com. The row
        // is stamped with the RESOLVED tenant — this INSERT decides which MSP
        // the new technician belongs to, and leaving it to the column DEFAULT
        // would file every future MSP's first technician under 8 West.
        if (!$t2) {
            // Pre-T-2 database: there is no tenant_id column to stamp, and an
            // unstampable provision would be exactly the fail-open write the
            // R2 guard exists to prevent. Existing users can still sign in.
            return suite_sso_refuse('tenant_schema_missing', $subject);
        }
        $role = $localRole;
        $name = trim((string)($claims['name'] ?? $local));
        $username = mb_substr($local, 0, 64);
        // Keep the derived username unique WITHIN THE TENANT if it collides
        // with an unrelated account (uq_users_tenant_username is per-tenant
        // since T-2 — two MSPs may both have a "jsmith").
        $suffix = 2;
        $candidate = $username;
        while (true) {
            $chk = tenant_prepare(db(), 'SELECT 1 FROM users WHERE username = ? AND tenant_id = ?', $tenantId);
            $chk->execute([$candidate, $tenantId]);
            if (!$chk->fetch()) break;
            $candidate = mb_substr($username, 0, 60) . $suffix;
            $suffix++;
        }
        // The subject is written here, at creation — not left for the next
        // sign-in to backfill. If the address changed in between, an
        // email-only match would miss and mint a second account: the exact
        // split this change exists to prevent.
        // The address is unique across every workspace. If an account already holds it (a removed
        // person's kept row, or anyone's in another workspace), no account is made and the sign-in
        // is refused, instead of the database's error reaching the person.
        try {
            tenant_query(db(),
                'INSERT INTO users (tenant_id, username, password_hash, full_name, role, email, suite_subject) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$tenantId, $candidate, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $name, $role, $email, $subject],
                $tenantId);
        } catch (PDOException $collision) {
            if ((string)$collision->getCode() !== '23000') throw $collision;
            return suite_sso_refuse('account_conflict', $subject);
        }
        $user = [
            'id' => (int)db()->lastInsertId(),
            'is_active' => 1,
            'tenant_id' => $tenantId,
            'role' => $localRole,
            'suite_subject' => $subject,
        ];
    }

    if (!(int)$user['is_active']) return suite_sso_refuse('user_inactive', $subject);

    // 8 West ID owns authorization. Apply a changed role only on this fresh, fully verified SSO
    // path; an existing session with a different pinned role is logged out before it gets here.
    if ((string)($user['role'] ?? '') !== $localRole) {
        tenant_query(db(), 'UPDATE users SET role = ? WHERE id = ? AND tenant_id = ?',
            [$localRole, (int)$user['id'], $tenantId], $tenantId);
        $user['role'] = $localRole;
    }

    session_start_secure();
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$user['id'];
    $_SESSION['auth_origin'] = 'sso';
    $_SESSION['suite_subject'] = $subject;
    $_SESSION['suite_tenant_slug'] = (string)$slugClaim;
    $_SESSION['suite_role'] = $suiteRole;
    $_SESSION['suite_mfa_policy'] = $policy['compliant'] ? 'compliant' : $policy['reason'];
    suite_sso_pin_session_version($claims);
    unset($_SESSION['suite_claims_etag']);
    tenant_query(db(), 'UPDATE users SET last_login_at = NOW() WHERE id = ? AND tenant_id = ?',
        [(int)$user['id'], $tenantId], $tenantId);
    audit((int)$user['id'], null, 'login', 'sso');
    return true;
}

/** Require an authenticated admin; 403 for techs. */
function require_admin(?string $returnTo = null): array
{
    $u = require_login($returnTo);
    if (($u['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('This page is for administrators only.');
    }
    return $u;
}

/**
 * Hash and store a new password for a user.
 *
 * $tenantId is for sessionless callers (password_reset.php passes the tenant
 * read off the resolved user row); session callers (users.php) pass nothing
 * and the seam resolves the admin's own tenant.
 */
function set_password(int $userId, string $plain, ?int $tenantId = null): void
{
    $hash = password_hash($plain, PASSWORD_DEFAULT);
    $tid = $tenantId ?? tenant_require();
    tenant_query(db(), 'UPDATE users SET password_hash = ? WHERE id = ? AND tenant_id = ?',
        [$hash, $userId, $tid], $tid);
}

/**
 * Password login by EMAIL (founder ruling, 2026-08-08).
 *
 * Email is the login identity because it is already unique across every MSP, 8 West ID already
 * authenticates by it, and usernames cannot stay unique once a second MSP exists — two MSPs will
 * both have an "admin". Usernames survive as display names only.
 *
 * This lookup is a RESOLVER: it finds who you are before any tenant is known, so it is the one read
 * that cannot be tenant-scoped. It therefore must match at most ONE row — mp_resolve_login_row()
 * treats two matches as a hard error rather than taking the first, because taking the first is how
 * one MSP's technician would sign in as another's.
 *
 * The parameter keeps its name for every existing caller; what changes is what it means.
 */
function login_attempt(string $username, string $password): ?array
{
    [$testPdo, $testAuditSink] = auth_hermetic_test_dependencies();
    $writeAudit = static function (?int $userId, ?int $agentId, string $action, string $detail = '') use ($testAuditSink): void {
        if ($testAuditSink !== null) {
            $testAuditSink($userId, $agentId, $action, $detail);
            return;
        }
        audit($userId, $agentId, $action, $detail);
    };

    $email = mp_login_identity($username);
    if ($email === null) {
        $writeAudit(null, null, 'login', 'failed (not an email address)');
        return null;
    }
    // The registered 'login_email' resolver (T-3): one pinned statement, at
    // most one row, matched globally because the tenant is what this lookup
    // DISCOVERS — it rides back on the row's tenant_id.
    $u = tenant_resolve_by('login_email', $email, $testPdo);
    if ($u && password_verify($password, $u['password_hash'])) {
        // Resolve and validate before the session id or uid changes. A bad config/schema therefore
        // leaves this request unauthenticated instead of creating a half-admitted local session.
        if ($testPdo === null) {
            $runtimeMode = tenant_mode();
        } else {
            $runtimeMode = tenant_mode($testPdo);
        }
        $tid = tenant_resolve($u, $runtimeMode);
        if ($tid === null) throw new TenantScopeMissing('authenticated user has no tenant');

        $local = local_password_tenant_decision($tid, auth_tenant_row($tid, $testPdo));
        if (!$local['ok']) {
            // The outward response remains the same invalid-credentials message. In pool mode every
            // non-house user is issuer-only, including an account that obtained a reset-backed hash.
            $writeAudit(null, null, 'login', 'failed reason=' . $local['reason']);
            return null;
        }

        session_start_secure();
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['auth_origin'] = 'local';
        unset(
            $_SESSION['suite_subject'],
            $_SESSION['suite_tenant_slug'],
            $_SESSION['suite_role'],
            $_SESSION['suite_products'],
            $_SESSION['suite_claims_etag'],
            $_SESSION['suite_mfa_policy'],
            $_SESSION['suite_session_version'],
            $_SESSION['suite_theme'],
            $_SESSION['suite_avatar'],
            $_SESSION['suite_avatar_username'],
            $_SESSION['suite_name'],
            $_SESSION['suite_email'],
        );
        tenant_query($testPdo ?? db(), 'UPDATE users SET last_login_at = NOW() WHERE id = ? AND tenant_id = ?',
            [(int)$u['id'], $tid], $tid);
        $writeAudit((int)$u['id'], null, 'login', 'success');
        return $u;
    }
    $writeAudit(null, null, 'login', 'failed user=' . mb_substr($email, 0, 64));
    return null;
}

function logout(): void
{
    session_start_secure();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/**
 * Validated 8 West ID base for browser launch and logout handoffs.
 *
 * The issuer is server configuration, never request input. Still, refuse
 * malformed or non-HTTPS values so a bad config cannot create an open
 * redirect. The production default matches the token issuer.
 */
function suite_issuer_base_url(): string
{
    $default = 'https://id.8westit.com';
    $sso = cfg('suite_sso', []);
    $issuer = is_array($sso) ? trim((string)($sso['issuer'] ?? $default)) : $default;
    $parts = parse_url($issuer);

    if (filter_var($issuer, FILTER_VALIDATE_URL) === false
        || !is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        $issuer = $default;
    }

    return rtrim($issuer, '/');
}

/** Return through ID to this exact app, retaining only Milepost's local allow-list. */
function suite_login_handoff_url(mixed $returnTo = null): string
{
    $query = ['product' => 'milepost'];
    $safeReturn = safe_login_return_path($returnTo);
    if ($safeReturn !== null) {
        $query['return'] = $safeReturn;
    }

    return suite_issuer_base_url() . '/launch.php?'
        . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function suite_logout_url(): string
{
    return suite_issuer_base_url() . '/logout.php';
}

/** CSRF token for forms. */
function csrf_token(): string
{
    session_start_secure();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): void
{
    session_start_secure();
    $sent = $_POST['csrf'] ?? '';
    $expected = $_SESSION['csrf'] ?? '';
    // A token that is not one string (csrf[]=x) is refused like a wrong one: a 403, never a 500 from hash_equals().
    // So is every request into a session that was never issued a token: '' equals '', so an empty or missing
    // field would otherwise pass there (a forged sign-in in a fresh session, for one). Every form carries the
    // token csrf_token() issued into this session, so no real request arrives without one.
    if (!is_string($sent) || !is_string($expected) || $expected === '' || !hash_equals($expected, $sent)) {
        http_response_code(403);
        exit('Invalid CSRF token. Go back and try again.');
    }
}

/* ------------------------------------------------------------------ */
/* Agent (machine) auth                                                */
/* ------------------------------------------------------------------ */

/** Pull the Bearer token from the Authorization header. */
function bearer_token(): ?string
{
    $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/Bearer\s+(\S+)/i', $hdr, $m)) return $m[1];
    return null;
}

/** Authenticate an agent by its bearer token. Returns the agent row or null. */
function authenticate_agent(): ?array
{
    $token = bearer_token();
    if (!$token) return null;
    $hash = hash('sha256', $token);
    $stmt = db()->prepare('SELECT * FROM agents WHERE auth_token_hash = ? AND is_archived = 0');
    $stmt->execute([$hash]);
    return $stmt->fetch() ?: null;
}

function require_agent(): array
{
    $a = authenticate_agent();
    if (!$a) json_err('Unauthorized', 401);
    return $a;
}
