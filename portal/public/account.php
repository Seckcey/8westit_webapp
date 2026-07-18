<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
enforce_https();
$user = require_login();

$flash = ''; $err = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $cur  = (string)($_POST['current'] ?? '');
    $new  = (string)($_POST['new'] ?? '');
    $conf = (string)($_POST['confirm'] ?? '');

    if (!password_verify($cur, $user['password_hash'])) {
        $err = 'Your current password is incorrect.';
    } elseif (strlen($new) < 10) {
        $err = 'New password must be at least 10 characters.';
    } elseif ($new !== $conf) {
        $err = 'New password and confirmation do not match.';
    } elseif ($new === $cur) {
        $err = 'New password must be different from the current one.';
    } else {
        set_password((int)$user['id'], $new);
        audit((int)$user['id'], null, 'password_change', 'self');
        $flash = 'Password updated.';
    }
}
$csrf = csrf_token();
layout_header('My Account', $user);
?>
<div class="page-head"><h2>My Account</h2></div>
<p class="page-sub">Your sign-in details and how Milepost looks for you.</p>
<?php if ($flash): ?><div class="alert alert-ok"><?= e($flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert"><?= e($err) ?></div><?php endif; ?>

<section class="card" style="max-width:520px">
  <h3>Change password</h3>
  <dl class="kv">
    <dt>Signed in as</dt><dd><?= e($user['username']) ?> (<?= e($user['role']) ?>)</dd>
  </dl>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <label>Current password<input type="password" name="current" required></label>
    <label>New password<input type="password" name="new" required aria-describedby="new-password-hint"></label>
    <p class="muted small" id="new-password-hint">At least 10 characters.</p>
    <label>Confirm new password<input type="password" name="confirm" required></label>
    <button class="btn-primary">Update password</button>
  </form>
</section>

<section class="card" style="max-width:520px">
  <h3>Appearance</h3>
  <p class="muted small">Choose how Milepost looks. &ldquo;System&rdquo; follows your device&rsquo;s light or dark setting.</p>
  <div class="appearance-pick" role="group" aria-label="Appearance">
    <button type="button" data-theme-set="light"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/></svg> Light</button>
    <button type="button" data-theme-set="dark"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg> Dark</button>
    <button type="button" data-theme-set="system"><svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 1 0 18z" fill="currentColor" stroke="none"/></svg> System</button>
  </div>
</section>
<?php layout_footer();
