<?php
/**
 * Milepost — self-service password reset (UX-sweep backlog #6; public-special endpoint).
 *
 * Deliberately UNAUTHENTICATED (the whole point is a user who cannot sign in), which makes it a
 * public-special endpoint on the closed control-plane list. Security model:
 *
 *   - STATELESS single-use tokens, hashed-at-rest by construction: the emailed token is
 *     "<uid>.<expiry>.<hmac>", where the HMAC (app_secret-keyed) covers uid|expiry|the account's
 *     CURRENT password_hash. Nothing is stored server-side; changing the password (by this flow or
 *     an admin) invalidates every outstanding token for the account instantly — single-use without
 *     a token table. Constant-time compare (hash_equals); 30-minute expiry.
 *   - NO ACCOUNT-EXISTENCE DISCLOSURE: the request path returns the identical response whether the
 *     email matched an account, matched nothing, or the feature is unavailable (pre-migration DB).
 *   - RATE-LIMITED: a coarse global cap (5 requests / 15 min, counted from the existing audit log)
 *     stops mail-bombing; when the cap is hit the response is STILL the generic one.
 *   - CSRF-protected POSTs (same session-backed token the login page uses); HTTPS enforced;
 *     audited (outcome only — never a token, password, or email body).
 *   - TENANCY (Phase 7 / T-3): both user lookups go through the registered resolvers in
 *     lib/tenancy.php (tenant_resolve_by — at most one row, pinned SQL), because a reset must read
 *     `users` before any tenant is known. The password write is tenant-scoped through the seam with
 *     the tenant read off the resolved row. Staff accounts only — there are no customer logins in
 *     Milepost.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/asset_version.php';
require_once __DIR__ . '/../lib/mailer.php';
enforce_https();

const MP_PWRESET_TTL_SECS   = 1800; // 30-minute token lifetime
const MP_PWRESET_MAX_PER_Q  = 5;    // global request cap per window (single-tenant scale)
const MP_PWRESET_WINDOW_MIN = 15;

/** HMAC over uid|expiry|current password hash — the hash binding is what makes tokens single-use. */
function mp_pwreset_sig(int $uid, int $exp, string $passwordHash): string
{
    return hash_hmac('sha256', "pwreset|{$uid}|{$exp}|{$passwordHash}", (string)cfg('app_secret'));
}

/** Parse "<uid>.<exp>.<sig>" strictly. Returns [uid, exp, sig] or null. */
function mp_pwreset_parse(string $t): ?array
{
    $p = explode('.', $t);
    if (count($p) !== 3) return null;
    [$uid, $exp, $sig] = $p;
    if (!ctype_digit($uid) || !ctype_digit($exp) || !preg_match('/^[0-9a-f]{64}$/', $sig)) return null;
    return [(int)$uid, (int)$exp, $sig];
}

/** Active user row for reset, or null. Tolerates a pre-migration DB => null (same generic notice). */
function mp_pwreset_user(int $uid): ?array
{
    try {
        // The registered 'user_id' resolver (is_active enforced in its pinned SQL).
        return tenant_resolve_by('user_id', $uid);
    } catch (Throwable $e) {
        return null;
    }
}

/** Full token validation (format, expiry, active user, constant-time HMAC). User row or null. */
function mp_pwreset_validate(string $t): ?array
{
    $p = mp_pwreset_parse($t);
    if (!$p) return null;
    [$uid, $exp, $sig] = $p;
    if ($exp < time()) return null;
    $u = mp_pwreset_user($uid);
    if (!$u) return null;
    return hash_equals(mp_pwreset_sig($uid, $exp, (string)$u['password_hash']), $sig) ? $u : null;
}

$notice = null;   // ['ok'|'err', message] rendered above whichever form shows
$mode   = 'request';
$token  = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'request') {
        $email = trim((string)($_POST['email'] ?? ''));
        // Everything below MUST converge on the same generic notice — no enumeration.
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $capped = false;
            try {
                $c = db()->prepare(
                    "SELECT COUNT(*) FROM audit_log
                      WHERE action = 'pw_reset_request' AND created_at > (UTC_TIMESTAMP() - INTERVAL ? MINUTE)"
                );
                $c->execute([MP_PWRESET_WINDOW_MIN]);
                $capped = ((int)$c->fetchColumn()) >= MP_PWRESET_MAX_PER_Q;
            } catch (Throwable $e) { /* count failure => proceed; the cap is best-effort hardening */ }

            $u = null;
            if (!$capped) {
                try {
                    // The registered 'login_email' resolver: at most ONE row — an ambiguous email
                    // is a hard error upstream, caught here into the same generic response rather
                    // than resetting whichever account sorts first.
                    $u = tenant_resolve_by('login_email', $email);
                } catch (Throwable $e) { $u = null; }   // pre-migration DB => inert, same response
            }

            if ($u) {
                $uid  = (int)$u['id'];
                $exp  = time() + MP_PWRESET_TTL_SECS;
                $link = rtrim((string)cfg('base_url', ''), '/') . '/password_reset.php?t='
                      . $uid . '.' . $exp . '.' . mp_pwreset_sig($uid, $exp, (string)$u['password_hash']);
                $body = "A password reset was requested for the Milepost account '" . (string)$u['username'] . "'.\n\n"
                      . "Set a new password here (link valid for 30 minutes, single use):\n{$link}\n\n"
                      . "If you did not request this, you can ignore this email — nothing has changed.";
                $err = null;
                $ok  = mailer_send([(string)$u['email']], 'Milepost password reset', $body, $err);
                // Outcome only — never the token or the email body.
                audit($uid, null, 'pw_reset_request', $ok ? 'sent' : ('send failed: ' . (string)$err));
            } else {
                audit(null, null, 'pw_reset_request', $capped ? 'rate-capped' : 'no-match');
            }
        }
        $notice = ['ok', 'If that email belongs to an active Milepost account, a reset link is on its way. It expires in 30 minutes — check spam if it doesn\'t arrive.'];
    } elseif ($action === 'perform') {
        $token = (string)($_POST['t'] ?? '');
        $u = mp_pwreset_validate($token);
        if (!$u) {
            $notice = ['err', 'This reset link is invalid or has expired. Request a new one below.'];
        } else {
            $p1 = (string)($_POST['password'] ?? '');
            $p2 = (string)($_POST['password2'] ?? '');
            if (strlen($p1) < 10) {
                $notice = ['err', 'The new password must be at least 10 characters.'];
                $mode = 'perform';
            } elseif ($p1 !== $p2) {
                $notice = ['err', 'The two passwords do not match.'];
                $mode = 'perform';
            } else {
                // Tenant comes off the RESOLVED row — the token proved control of this account,
                // so its tenant is the authenticated fact the seam scopes the write to.
                set_password((int)$u['id'], $p1, tenant_resolve($u, tenant_mode()));
                // ^ invalidates this and every other outstanding token for the account
                audit((int)$u['id'], null, 'pw_reset_complete', 'self-service');
                header('Location: login.php');      // fresh sign-in with the new password
                exit;
            }
        }
    }
} elseif (($_GET['t'] ?? '') !== '') {
    $token = (string)$_GET['t'];
    if (mp_pwreset_validate($token)) {
        $mode = 'perform';
    } else {
        $notice = ['err', 'This reset link is invalid or has expired. Request a new one below.'];
    }
}

$csrf = csrf_token();
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reset password · Milepost</title>
<link rel="icon" href="assets/img/favicon.ico" sizes="any">
<script>(function(){try{var t=localStorage.getItem('mp-theme')||'system';document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','system');}})();</script>
<link rel="stylesheet" href="assets/css/app.css?v=<?= e(MP_ASSET_VER) ?>">
</head>
<body class="login-body mp-entry-page">
<header class="login-hero">
  <div class="login-brand">
    <img src="assets/brand/milepost-logo-square-20260907.png" alt="Milepost — 8 West IT 365" class="login-logo" width="1254" height="1254">
    <span class="badge login-fallback-badge">8</span>
    <div class="mp-entry-wordmark">Milepost<small>by 8 West IT</small></div>
  </div>
  <div class="mp-entry-intro">
    <h2>Every computer you look after, in one place.</h2>
    <p>See what needs attention, connect in a click, and keep clients' machines healthy.</p>
  </div>
</header>
<main class="login-card">
  <h1>Reset your password</h1>
  <?php if ($notice): ?><div class="alert<?= $notice[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($notice[1]) ?></div><?php endif; ?>

  <?php if ($mode === 'perform'): ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="perform">
    <input type="hidden" name="t" value="<?= e($token) ?>">
    <label>New password <small>(10+ characters)</small><input type="password" name="password" minlength="10" required autofocus autocomplete="new-password"></label>
    <label>Repeat new password<input type="password" name="password2" minlength="10" required autocomplete="new-password"></label>
    <button class="btn-primary" type="submit">Set new password</button>
  </form>
  <?php else: ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="request">
    <label>Your account email<input type="email" name="email" required autofocus autocomplete="username" placeholder="you@example.com"></label>
    <button class="btn-primary" type="submit">Email me a reset link</button>
  </form>
  <p class="mp-entry-back"><a href="login.php">&larr; Back to sign in</a></p>
  <?php endif; ?>
</main>
<script>
(function () {
  var img = document.querySelector('.login-logo');
  if (!img) return;
  function swap() {
    img.style.display = 'none';
    var fb = img.nextElementSibling;
    if (fb) fb.style.display = 'inline-grid';
  }
  img.addEventListener('error', swap, true);
  if (img.complete && img.naturalWidth === 0) swap();
})();
</script>
</body>
</html>
