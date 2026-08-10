<?php
/**
 * First-run setup: creates the initial admin account.
 * Self-disables once any user exists. Safe to leave in place, but you may delete it.
 *
 * TENANCY (Phase 7 / T-3): this page runs before any user — and therefore any session — can exist,
 * so it binds the BOOTSTRAP tenant explicitly (MP_SINGLE_TENANT_ID, the 8 West house tenant) per
 * the T-1 binding design §5. The gate is deliberately a GLOBAL count: a fresh install has no users
 * in any tenant, and any user anywhere means setup's moment has passed.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
enforce_https();
security_headers();

$userCount = (int)tenant_query(db(), 'SELECT COUNT(*) FROM users WHERE tenant_id = ?', [MP_SINGLE_TENANT_ID], MP_SINGLE_TENANT_ID)->fetchColumn();
if ($userCount > 0) {
    http_response_code(403);
    exit('Setup is already complete. Delete setup.php if you like.');
}

$msg = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $fullname = trim((string)($_POST['full_name'] ?? ''));
    $pass     = (string)($_POST['password'] ?? '');
    if ($username === '' || strlen($pass) < 10) {
        $msg = 'Username required and password must be at least 10 characters.';
    } else {
        $hash = password_hash($pass, PASSWORD_DEFAULT);
        tenant_query(db(),
            'INSERT INTO users (tenant_id, username, password_hash, full_name, role) VALUES (?,?,?,?,"admin")',
            [MP_SINGLE_TENANT_ID, $username, $hash, $fullname],
            MP_SINGLE_TENANT_ID);
        header('Location: login.php'); exit;
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Setup · Milepost</title>
<link rel="icon" href="assets/img/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
<script>(function(){try{var t=localStorage.getItem('mp-theme')||'system';document.documentElement.setAttribute('data-theme',t);}catch(e){document.documentElement.setAttribute('data-theme','system');}})();</script>
<link rel="stylesheet" href="assets/css/app.css"></head>
<body class="login-body">
<div class="login-card">
  <div class="login-brand">
    <img src="assets/img/logo-stacked.png" alt="Milepost" class="login-logo">
    <span class="badge login-fallback-badge">8</span>
    <h1>Milepost</h1><p>First-run setup — create your admin account</p>
  </div>
  <?php if ($msg): ?><div class="alert"><?= e($msg) ?></div><?php endif; ?>
  <form method="post">
    <label>Full name<input name="full_name" placeholder="Frank Gonzalez"></label>
    <label>Username<input name="username" required autofocus></label>
    <label>Password <small>(10+ characters)</small><input type="password" name="password" required></label>
    <button class="btn-primary">Create account</button>
  </form>
</div>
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
