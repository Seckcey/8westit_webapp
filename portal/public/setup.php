<?php
/**
 * First-run setup: creates the initial admin account.
 * Self-disables once any user exists. Safe to leave in place, but you may delete it.
 *
 * TENANCY (Phase 7 / T-3): this page runs before any user — and therefore any session — can exist,
 * so it binds the BOOTSTRAP tenant explicitly (MP_SINGLE_TENANT_ID, the 8 West house tenant) per
 * the T-1 binding design §5. The gate is deliberately GLOBAL: a fresh install has no users in any
 * tenant, and any user anywhere means setup's moment has passed. It asks mp_setup_any_user_exists()
 * in lib/tenancy.php, because a house-tenant count (all the seam allows here) would reopen this
 * public page whenever the house tenant had no users but other MSPs did.
 *
 * SIGN-IN (MP-01): password sign-in finds an account only by its email, so the admin is created with
 * the email they will sign in with and the username the suite derives from it — the old form saved a
 * username and no email, which left a new install's admin unable to sign in.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/asset_version.php';
require_once __DIR__ . '/../lib/user_accounts.php';
enforce_https();
security_headers();

if (mp_setup_any_user_exists(db())) {
    http_response_code(403);
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Setup is finished · Milepost</title>
<link rel="icon" href="assets/img/favicon.ico" sizes="any">
<script>(function(){try{var t=localStorage.getItem('mp-theme')||'system';document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','system');}})();</script>
<link rel="stylesheet" href="assets/css/app.css?v=<?= e(MP_ASSET_VER) ?>"></head>
<body class="login-body mp-entry-page mp-entry-finished">
<main class="login-card">
  <h1>Setup is finished.</h1>
  <a class="btn-primary" href="login.php">Go to sign in.</a>
</main>
</body></html><?php
    exit;
}

$msg = '';
$typedName = '';
$typedEmail = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Kept for the form if it comes back with a problem; the passwords never are.
    $typedName  = trim((string)($_POST['full_name'] ?? ''));
    $typedEmail = trim((string)($_POST['email'] ?? ''));
    $msg = mp_setup_create_admin(db(), MP_SINGLE_TENANT_ID, $_POST) ?? '';
    if ($msg === '') { header('Location: login.php?setup=done'); exit; }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Setup · Milepost</title>
<link rel="icon" href="assets/img/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
<script>(function(){try{var t=localStorage.getItem('mp-theme')||'system';document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','system');}})();</script>
<link rel="stylesheet" href="assets/css/app.css?v=<?= e(MP_ASSET_VER) ?>"></head>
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
  <h1>Create the first administrator</h1>
  <?php if ($msg): ?><div class="alert"><?= e($msg) ?></div><?php endif; ?>
  <form method="post">
    <label>Full name<input name="full_name" placeholder="Avery Quinn" autocomplete="name" value="<?= e($typedName) ?>"></label>
    <label>Email <small>(you sign in with this)</small><input type="email" name="email" required autofocus autocomplete="username" value="<?= e($typedEmail) ?>"></label>
    <label>Password <small>(10+ characters)</small><input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <label>Confirm password<input type="password" name="password_confirm" required minlength="10" autocomplete="new-password"></label>
    <button class="btn-primary">Create account</button>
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
</body></html>
