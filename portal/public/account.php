<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
enforce_https();
$user = require_login();
require_once __DIR__ . '/../lib/settings_access.php';
$localPassword = mp_settings_local_password($user, $_SESSION);

// Phase 6.3 (spec docs/PHASE_6_3_WESTY_DIAGNOSTICS.md §3): the per-user Westy permission level
// lives in lib/westy_perm.php (permission slice) — load defensively so this page never fatals if
// slices deploy out of order; the save below refuses cleanly while it is absent.
$__wp = __DIR__ . '/../lib/westy_perm.php';
if (is_file($__wp)) { require_once $__wp; }
unset($__wp);

$flash = ''; $err = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (($_POST['section'] ?? '') === 'westy_permission') {
        // Only the user themselves reaches this form, so actor == target (admin edits of OTHER
        // users are a users.php concern). The setter is void + throwing, validates the actor's
        // right, and writes its own tenant-stamped 'westy_permission_set' audit row atomically
        // with the change — this page deliberately adds NO second audit row.
        $level = (string)($_POST['level'] ?? '');
        if (!in_array($level, ['ask', 'auto', 'yolo'], true)) {
            $err = 'Pick a valid Westy permission level.';
        } elseif (!function_exists('westy_permission_set')) {
            $err = 'The Westy permission service is not available on this install yet.';
        } else {
            try {
                westy_permission_set(db(), (int)$user['id'], $level, (int)$user['id']);
                $flash = 'Westy permission level updated.';
                $user['westy_permission'] = $level;
            } catch (Throwable $e) {
                $err = 'Could not save the permission level — try again in a minute.';
            }
        }
    } elseif (!$localPassword) {
        http_response_code(403);
        $err = 'Manage sign-in security in 8 West ID. Federated accounts use their identity provider for password recovery.';
    } else {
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
}
$csrf = csrf_token();
layout_header('My settings', $user);
?>
<div class="page-head"><h2>My settings</h2></div>
<p class="page-sub">Your Milepost sign-in details and suite-wide profile settings.</p>
<?php if ($flash): ?><div class="alert alert-ok"><?= e($flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert"><?= e($err) ?></div><?php endif; ?>

<section class="card" style="max-width:520px">
  <h3>Sign-in security</h3>
  <?php if ($localPassword): ?>
  <p>This is a local Milepost recovery session. This password belongs to Milepost and does not change your 8 West ID or identity-provider password.</p>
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
  <?php else: ?>
  <p>Your sign-in is managed by 8 West ID. For a Microsoft or other federated account, reset its password with that identity provider. Manage supported passkeys, MFA and recovery in 8 West ID.</p>
  <a class="btn-primary" href="https://id.8westit.com/settings.php">Open account security in My settings</a>
  <?php endif; ?>
</section>

<?php
// Phase 6.3 §3: Westy permission level. Display reflects the user's CURRENT level — the users row
// is SELECT *, so westy_permission rides it post-migration; unknown/absent fails closed to 'ask'.
$westyLevel = function_exists('westy_permission_level')?westy_permission_level(db(),(int)$user['id']):(string)($user['westy_permission'] ?? '');
if (!in_array($westyLevel, ['ask', 'auto', 'yolo'], true)) $westyLevel = 'ask';
$westyLevels = [
    'ask'  => ['Ask first', 'Westy asks before EVERY probe, even read-only ones.', false],
    'auto' => ['Auto', 'Read-only diagnostic probes run right away; anything that changes the device still asks for approval.', false],
    'yolo' => ['Legacy automatic mode', 'Reviewed read-only checks can run automatically. Changing or unknown commands require exact approval.', false],
];
?>
<section class="card" id="westy" style="max-width:520px">
  <h3>Personal Westy permission</h3>
  <?php if(($user['role']??'')==='admin'):?><p><a href="westy_settings.php">MSP Admin: Westy capabilities</a></p><?php endif;?>
  <p class="muted small">How much Westy may do during a remote diagnostics session you start
    (<a href="westy_diag.php">Westy Diagnostics</a>). The level is re-read at every probe, so a
    change applies from the very next one.</p>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="section" value="westy_permission">
    <?php foreach ($westyLevels as $value => [$label, $desc, $red]): ?>
      <label class="westy-perm-choice">
        <input type="radio" name="level" value="<?= $value ?>"<?= $westyLevel === $value ? ' checked' : '' ?>>
        <span class="<?= $red ? 'westy-perm-yolo' : '' ?>" style="font-weight:600"><?= e($label) ?></span>
        <span class="muted small"><?= e($desc) ?></span>
      </label>
    <?php endforeach; ?>
    <button class="btn-primary">Save Westy permission</button>
  </form>
</section>

<section class="card" style="max-width:520px">
  <h3>Profile and preferences</h3>
  <p class="muted small">Theme, density, contrast, motion, regional formats, notifications, avatar, default app, and Westy detail are managed once in 8 West ID.</p>
  <a class="btn-primary" href="https://id.8westit.com/settings.php">Open My settings in 8 West ID</a>
</section>
<?php layout_footer();
