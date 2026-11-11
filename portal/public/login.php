<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/asset_version.php';
require_once __DIR__ . '/../lib/signin_notice.php';
enforce_https();
security_headers();

$returnCandidate = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    ? ($_POST['return'] ?? null)
    : ($_GET['return'] ?? null);
$returnTo = safe_login_return_path($returnCandidate);

// The same short-circuit as before (an existing session never triggers an SSO attempt), kept as two
// steps so the page knows whether a presented 8 West ID cookie was refused.
$signedIn = current_user() !== null;
$ssoAdmitted = !$signedIn && suite_sso_attempt();
if ($signedIn || $ssoAdmitted) { header('Location: ' . ($returnTo ?? 'index.php')); exit; }
// One fixed sentence on a GET; the refusal reason stays in the audit log only.
$ssoRefused = ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    && mp_signin_sso_refused($signedIn, cfg('suite_sso', []), $_COOKIE, $ssoAdmitted);

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $u = login_attempt(trim((string)($_POST['username'] ?? '')), (string)($_POST['password'] ?? ''));
    if ($u) { header('Location: ' . ($returnTo ?? 'index.php')); exit; }
    $error = 'Invalid email or password.';
}
// setup.php sends its new admin here. A fixed sentence, so a hand-typed ?setup=done shows nothing worse.
$notice = $error === '' && ($_GET['setup'] ?? '') === 'done'
    ? 'Admin account created. Sign in with your email and password.' : '';
$csrf = csrf_token();
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · Milepost</title>
<link rel="icon" href="assets/img/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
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
  <h1>Sign in to Milepost</h1>
  <?php if ($error): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
  <?php if ($notice): ?><div class="alert alert-ok"><?= e($notice) ?></div><?php endif; ?>
  <?php if ($ssoRefused): ?>
  <div class="mp-callout mp-callout-caution" role="status" data-signin-sso-refused>
    <div><strong>8 West ID couldn't sign you in to Milepost.</strong>
      <p>Sign in to 8 West ID again, then retry. If it keeps happening, ask your administrator to check your Milepost access.</p>
      <a href="<?= e(suite_issuer_base_url()) ?>" rel="noopener">Open 8 West ID</a></div>
  </div>
  <?php endif; ?>
  <a class="btn-primary btn-lg login-sso" href="<?= e(suite_login_handoff_url($returnTo)) ?>" rel="noopener">Continue with 8 West ID</a>
  <div class="login-or">or use a Milepost password</div>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <?php if ($returnTo !== null): ?><input type="hidden" name="return" value="<?= e($returnTo) ?>"><?php endif; ?>
    <label>Email<input name="username" type="email" required autofocus autocomplete="username"></label>
    <label>Password<input name="password" type="password" required autocomplete="current-password"></label>
    <div class="mp-entry-actions">
      <button class="btn-ghost" type="submit">Sign in</button>
      <a href="password_reset.php">Forgot password?</a>
    </div>
  </form>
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
