<?php
/**
 * Portal session auth (for the human-facing dashboard) and
 * agent token auth (for the machine-facing API).
 */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';   // mp_login_identity() / mp_resolve_login_row()
require_once __DIR__ . '/client_dashboard.php';

/** Suite-wide MFA event contract shared by every 8 West IT 365 consumer. */
const SUITE_MFA_POLICY_VERSION = 'suite-mfa-v1';
const SUITE_MFA_METHODS = ['otp', 'recovery', 'mfa_trusted_device'];
const SUITE_MFA_POLICY_MAX_AGE = 2592000;

function suite_mfa_policy_mode(mixed $value): string
{
    $mode = is_string($value) ? strtolower(trim($value)) : '';
    return in_array($mode, ['off', 'report', 'enforce'], true) ? $mode : 'report';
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
    if (! is_array($methods) || array_intersect($methods, SUITE_MFA_METHODS) === []) {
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

/* ── 8 West ID suite SSO: minimal HS256 JWT verify (inlined so the portal has
   no new lib file; the Phase 5.1 hermetic fixture copies lib files by name). ── */
function suite_jwt_b64url_decode(string $data): string
{
    return base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
}

/** Returns the payload array, or null on any failure (bad sig, expired, wrong issuer). */
function suite_jwt_verify(string $token, string $secret, string $issuer): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$header, $body, $sig] = $parts;

    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$body", $secret, true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $sig)) return null;

    $payload = json_decode(suite_jwt_b64url_decode($body), true);
    if (!is_array($payload)) return null;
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

    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$body", $secret, true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $sig)) return [null, 'bad_signature'];

    $payload = json_decode(suite_jwt_b64url_decode($body), true);
    if (!is_array($payload)) return [null, 'bad_payload'];
    if (($payload['iss'] ?? '') !== $issuer) return [null, 'wrong_issuer'];
    if (($payload['exp'] ?? 0) < time()) return [null, 'expired_token'];
    if (empty($payload['sub']) || empty($payload['email'])) return [null, 'missing_claims'];

    return [$payload, null];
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
    audit(null, null, 'sso_deny', 'reason=' . $reason . ($subject !== null ? ' sub=' . $subject : ''));
    return false;
}

/**
 * True (once per request) when users.suite_subject exists. All SSO code
 * TOLERATES the column being absent — pre-migration DBs fall back to the
 * previous email/local-part behavior (same tolerance pattern as the
 * 2026-07-22 users.email migration). The fallback exists to survive the
 * deploy window, NOT to run in: while it is active, the email-change
 * split-account protection is off, and every SSO login is logged as
 * 'sso_degraded' until the migration lands (it must land with the deploy).
 */
function suite_sso_has_subject_column(): bool
{
    static $has = null;
    if ($has === null) {
        try {
            db()->query('SELECT suite_subject FROM users LIMIT 0');
            $has = true;
        } catch (PDOException) {
            $has = false;
        }
    }
    return $has;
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

function current_user(): ?array
{
    session_start_secure();
    if (empty($_SESSION['uid'])) return null;
    static $user = null;
    if ($user === null) {
        $stmt = db()->prepare('SELECT * FROM users WHERE id = ? AND is_active = 1');
        $stmt->execute([$_SESSION['uid']]);
        $user = $stmt->fetch() ?: null;
    }
    if ($user) suite_sso_refresh_claims();
    return $user;
}

/**
 * Verify the 8 West ID suite cookie and return its claims (or null).
 * Shared by suite_sso_attempt() and suite_sso_refresh_claims().
 */
function suite_sso_claims(): ?array
{
    $sso = cfg('suite_sso', []);
    if (!is_array($sso) || empty($sso['enabled'])) return null;
    $token = (string)($_COOKIE[(string)($sso['cookie_name'] ?? 'ewid_token')] ?? '');
    if ($token === '') return null;
    return suite_jwt_verify(
        $token,
        (string)($sso['sso_secret'] ?? ''),
        (string)($sso['issuer'] ?? 'https://id.8westit.com')
    );
}

/**
 * Suite-wide settings sync: when the 8 West ID token changes (theme/avatar
 * updated at id.8westit.com), refresh the session copies. Render uses them
 * to apply the theme and show the central avatar. Cheap: one HMAC per request.
 */
function suite_sso_refresh_claims(): void
{
    $claims = suite_sso_claims();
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
    $etag = $claims['sub'] . '|' . ($claims['8west:theme'] ?? '') . '|' . ($claims['8west:avatar'] ?? '')
        . '|' . (string)$productsSig . '|' . ($claims['exp'] ?? '');
    if (($_SESSION['suite_claims_etag'] ?? '') === $etag) return;
    $_SESSION['suite_claims_etag'] = $etag;
    // Stored verbatim from the VERIFIED token; suite_apps.php filters it closed-world at render.
    // Its presence is also how the drawer knows this is a suite session at all (a local Milepost
    // login never sets it), so it is written on every refresh — including as [] — never left stale.
    $_SESSION['suite_products'] = is_array($claims['8west:products'] ?? null) ? $claims['8west:products'] : [];
    $_SESSION['suite_theme'] = in_array($claims['8west:theme'] ?? '', ['dark', 'light', 'system'], true)
        ? $claims['8west:theme'] : 'system';
    $_SESSION['suite_avatar'] = is_string($claims['8west:avatar'] ?? null) ? $claims['8west:avatar'] : null;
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
    if (!$u && suite_sso_attempt()) {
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
 * Audience (contract §4.3): Milepost is internal/operator-facing — staff
 * roles only, and only the ones this app can honour. Customer roles are
 * denied outright (role_not_admitted); so is the staff `readonly` role,
 * because Milepost has no viewer role — its ENUM is (admin, tech) — and
 * mapping readonly → tech would be a silent privilege grant (founder
 * decision 2026-08-02: refuse until a viewer role exists).
 *
 * Every refusal is audit-logged with a fixed reason code (suite_sso_refuse).
 * Roles map: owner/admin → admin; tech → tech. Agent token auth is
 * untouched.
 */

/** SSO user mapping (pure): an explicit users.email match beats the local-part username row. */
function suite_sso_pick_user(?array $byEmail, ?array $byLocalPart): ?array
{
    return $byEmail ?? $byLocalPart;
}

function suite_sso_attempt(): bool
{
    $sso = cfg('suite_sso', []);
    if (!is_array($sso) || empty($sso['enabled'])) return false; // kill-switch: intentional, not a deny

    $token = (string)($_COOKIE[(string)($sso['cookie_name'] ?? 'ewid_token')] ?? '');
    if ($token === '') return suite_sso_refuse('no_cookie');

    [$claims, $reason] = suite_jwt_verify_reason(
        $token,
        (string)($sso['sso_secret'] ?? ''),
        (string)($sso['issuer'] ?? 'https://id.8westit.com')
    );
    if ($claims === null) return suite_sso_refuse($reason ?? 'token_rejected');

    $subject = trim((string)$claims['sub']);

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
    if ($policyMode === 'report' && ! $policy['compliant']) {
        audit(null, null, 'sso_mfa_report', 'reason=' . $policy['reason'] . ' sub=' . $subject);
    }

    if (!in_array('milepost', (array)($claims['8west:products'] ?? []), true)) {
        return suite_sso_refuse('product_not_entitled', $subject);
    }

    // Staff roles only (contract §4.3), and only the ones Milepost can honour.
    // `readonly` is deliberately NOT admitted: the app's role ENUM is
    // (admin, tech) with no viewer role, so mapping readonly → tech would
    // silently grant write access (parity review, finding 1; founder
    // decision 2026-08-02: refuse until a viewer role exists). Customer
    // roles and unknown role strings fail closed the same way.
    $suiteRole = (string)($claims['8west:role'] ?? '');
    if (!in_array($suiteRole, ['owner', 'admin', 'tech'], true)) {
        return suite_sso_refuse('role_not_admitted', $subject);
    }

    $email = mb_strtolower(trim((string)($claims['email'] ?? '')));
    $local = strstr($email, '@', true);
    if ($local === false || $local === '') return suite_sso_refuse('missing_claims', $subject);

    $hasSubject = suite_sso_has_subject_column();

    // Map by the immutable subject first: it never changes, so an email
    // change cannot strand or split the account.
    $user = null;
    if ($hasSubject) {
        $stmt = db()->prepare('SELECT * FROM users WHERE suite_subject = ?');
        $stmt->execute([$subject]);
        $user = $stmt->fetch() ?: null;
    }

    if (!$user) {
        // One-time claim for accounts that predate suite entry: the existing
        // email / local-part mapping, restricted to rows with no subject yet,
        // then backfilled so every later sign-in goes through the subject.
        $byEmail = null;
        if ($email !== '') {
            // Canonical first: users.email (never match the '' default of unmigrated rows).
            $sql = "SELECT * FROM users WHERE email <> '' AND email = ?";
            if ($hasSubject) $sql .= ' AND suite_subject IS NULL';
            $stmt = db()->prepare($sql);
            $stmt->execute([$email]);
            $byEmail = $stmt->fetch() ?: null;
        }
        // Fallback: username == email local-part (suite convention).
        $sql = 'SELECT * FROM users WHERE username = ?';
        if ($hasSubject) $sql .= ' AND suite_subject IS NULL';
        $stmt = db()->prepare($sql);
        $stmt->execute([mb_substr($local, 0, 64)]);
        $byLocal = $stmt->fetch() ?: null;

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

        if ($user && $hasSubject) {
            db()->prepare('UPDATE users SET suite_subject = ? WHERE id = ?')
                ->execute([$subject, (int)$user['id']]);
        }
    }

    if ($user) {
        // Existing account: keep the address in step with 8 West ID, the
        // master user list. Matching happens on the subject, so a changed
        // email updates this record rather than minting a second account.
        if ($email !== '' && mb_strtolower((string)($user['email'] ?? '')) !== $email) {
            db()->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$email, (int)$user['id']]);
        }
    } else {
        // Auto-provision from the master user list at id.8westit.com.
        $role = in_array($suiteRole, ['owner', 'admin'], true) ? 'admin' : 'tech';
        $name = trim((string)($claims['name'] ?? $local));
        $username = mb_substr($local, 0, 64);
        // Keep the derived username unique if it collides with an unrelated account.
        $suffix = 2;
        $candidate = $username;
        while (true) {
            $chk = db()->prepare('SELECT 1 FROM users WHERE username = ?');
            $chk->execute([$candidate]);
            if (!$chk->fetch()) break;
            $candidate = mb_substr($username, 0, 60) . $suffix;
            $suffix++;
        }
        // The subject is written here, at creation — not left for the next
        // sign-in to backfill. If the address changed in between, an
        // email-only match would miss and mint a second account: the exact
        // split this change exists to prevent.
        if ($hasSubject) {
            $stmt = db()->prepare('INSERT INTO users (username, password_hash, full_name, role, email, suite_subject) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$candidate, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $name, $role, $email, $subject]);
        } else {
            $stmt = db()->prepare('INSERT INTO users (username, password_hash, full_name, role, email) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$candidate, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $name, $role, $email]);
        }
        $user = ['id' => (int)db()->lastInsertId(), 'is_active' => 1];
    }

    if (!(int)$user['is_active']) return suite_sso_refuse('user_inactive', $subject);

    if (!$hasSubject) {
        // Degraded mode (migration not yet applied): SSO works via
        // email/local-part, but the split-account protection is OFF. One
        // audit row per degraded login keeps the state visible until the
        // migration lands — it must land with the deploy, not someday.
        audit((int)$user['id'], null, 'sso_degraded', 'suite_subject column missing; email/local-part mapping in use');
    }

    session_start_secure();
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$user['id'];
    $_SESSION['suite_mfa_policy'] = $policy['compliant'] ? 'compliant' : $policy['reason'];
    db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int)$user['id']]);
    audit((int)$user['id'], null, 'login', 'sso');
    return true;
}

/** Require an authenticated admin; 403 for techs. */
function require_admin(): array
{
    $u = require_login();
    if (($u['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('This page is for administrators only.');
    }
    return $u;
}

/** Hash and store a new password for a user. */
function set_password(int $userId, string $plain): void
{
    $hash = password_hash($plain, PASSWORD_DEFAULT);
    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $userId]);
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
    $email = mp_login_identity($username);
    if ($email === null) {
        audit(null, null, 'login', 'failed (not an email address)');
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM users WHERE email = ? AND is_active = 1');
    $stmt->execute([$email]);
    $u = mp_resolve_login_row($stmt->fetchAll());
    if ($u && password_verify($password, $u['password_hash'])) {
        session_start_secure();
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$u['id']]);
        audit((int)$u['id'], null, 'login', 'success');
        return $u;
    }
    audit(null, null, 'login', 'failed user=' . mb_substr($email, 0, 64));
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
 * Central 8 West ID sign-out endpoint for browser logout handoff.
 *
 * The issuer is server configuration, never request input. Still, refuse
 * malformed or non-HTTPS values so a bad config cannot turn logout into an
 * open redirect. The production default matches the token issuer.
 */
function suite_logout_url(): string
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

    return rtrim($issuer, '/') . '/logout.php';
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
    if (!hash_equals($_SESSION['csrf'] ?? '', $sent)) {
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
