<?php
/**
 * Portal session auth (for the human-facing dashboard) and
 * agent token auth (for the machine-facing API).
 */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/client_dashboard.php';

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
    if ($claims === null) return;
    $etag = $claims['sub'] . '|' . ($claims['8west:theme'] ?? '') . '|' . ($claims['8west:avatar'] ?? '') . '|' . ($claims['exp'] ?? '');
    if (($_SESSION['suite_claims_etag'] ?? '') === $etag) return;
    $_SESSION['suite_claims_etag'] = $etag;
    $_SESSION['suite_theme'] = in_array($claims['8west:theme'] ?? '', ['dark', 'light', 'system'], true)
        ? $claims['8west:theme'] : 'system';
    $_SESSION['suite_avatar'] = is_string($claims['8west:avatar'] ?? null) ? $claims['8west:avatar'] : null;
    $email = (string)($claims['email'] ?? '');
    $local = strstr($email, '@', true);
    $_SESSION['suite_avatar_username'] = $local === false ? '' : mb_strtolower($local);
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
 * the suite cookie is ignored entirely and nothing below runs.
 *
 * Users are matched by users.email first (the canonical, operator-set
 * mapping — lets an account keep a non-email username like 'seckcey' while
 * still resolving from the token), falling back to the suite convention of
 * username == email local-part. Unknown users are auto-provisioned from the
 * token's claims — 8 West ID is the master user list. Roles map:
 * owner/admin → admin; tech/readonly → tech. Agent token auth is untouched.
 */

/** SSO user mapping (pure): an explicit users.email match beats the local-part username row. */
function suite_sso_pick_user(?array $byEmail, ?array $byLocalPart): ?array
{
    return $byEmail ?? $byLocalPart;
}

function suite_sso_attempt(): bool
{
    $claims = suite_sso_claims();
    if ($claims === null) return false;
    if (!in_array('milepost', (array)($claims['8west:products'] ?? []), true)) return false;

    $email = mb_strtolower(trim((string)($claims['email'] ?? '')));
    $local = strstr($email, '@', true);
    if ($local === false || $local === '') return false;

    // Canonical first: users.email (never match the '' default of unmigrated rows).
    $byEmail = null;
    if ($email !== '') {
        $stmt = db()->prepare("SELECT * FROM users WHERE email <> '' AND email = ?");
        $stmt->execute([$email]);
        $byEmail = $stmt->fetch() ?: null;
    }
    // Fallback: username == email local-part (suite convention).
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([mb_substr($local, 0, 64)]);
    $byLocal = $stmt->fetch() ?: null;

    $user = suite_sso_pick_user($byEmail, $byLocal);

    if (!$user) {
        $role = in_array($claims['8west:role'] ?? '', ['owner', 'admin'], true) ? 'admin' : 'tech';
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
        $stmt = db()->prepare('INSERT INTO users (username, password_hash, full_name, role, email) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$candidate, password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), $name, $role, $email]);
        $user = ['id' => (int)db()->lastInsertId(), 'is_active' => 1];
    }

    if (!(int)$user['is_active']) return false;

    session_start_secure();
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$user['id'];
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

function login_attempt(string $username, string $password): ?array
{
    $stmt = db()->prepare('SELECT * FROM users WHERE username = ? AND is_active = 1');
    $stmt->execute([$username]);
    $u = $stmt->fetch();
    if ($u && password_verify($password, $u['password_hash'])) {
        session_start_secure();
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([$u['id']]);
        audit((int)$u['id'], null, 'login', 'success');
        return $u;
    }
    audit(null, null, 'login', 'failed user=' . mb_substr($username, 0, 64));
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
