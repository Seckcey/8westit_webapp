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
layout_header('My Milepost preferences', $user);
?>
<div class="page-head"><h1>My Milepost preferences</h1></div>
<p class="page-sub">Personal settings for Milepost only. Your suite profile, appearance and security are managed in 8 West ID.</p>
<?php if ($flash): ?><div class="alert alert-ok" role="status"><?= e($flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert" role="alert"><?= e($err) ?></div><?php endif; ?>

<div class="settings-layout">
<section class="card settings-section">
  <h2>Sign-in security</h2>
  <?php if ($localPassword): ?>
  <p>This is a local Milepost recovery session. This password belongs to Milepost and does not change your 8 West ID or identity-provider password.</p>
  <dl class="kv">
    <dt>Signed in as</dt><dd><?= e($user['username']) ?> (<?= e(mp_settings_role_label((string)$user['role'])) ?>)</dd>
  </dl>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <label>Current password<input type="password" name="current" required></label>
    <label>New password<input type="password" name="new" required aria-describedby="new-password-hint"></label>
    <p class="muted small" id="new-password-hint">At least 10 characters.</p>
    <label>Confirm new password<input type="password" name="confirm" required></label>
    <div class="settings-actions"><button class="btn-primary" type="submit">Update password</button><button class="btn-ghost" type="reset">Cancel changes</button></div>
  </form>
  <?php else: ?>
  <p>Your sign-in is managed by 8 West ID. For a Microsoft or other federated account, reset its password with that identity provider. Manage supported passkeys, MFA and recovery in 8 West ID.</p>
  <a class="btn-primary" href="https://id.8westit.com/settings.php">Open account security in 8 West ID</a>
  <?php endif; ?>
</section>

<?php
// Phase 6.3 §3: Westy permission level. Display reflects the user's CURRENT level — the users row
// is SELECT *, so westy_permission rides it post-migration; unknown/absent fails closed to 'ask'.
$westyLevel = function_exists('westy_permission_level')?westy_permission_level(db(),(int)$user['id']):(string)($user['westy_permission'] ?? '');
if (!in_array($westyLevel, ['ask', 'auto', 'yolo'], true)) $westyLevel = 'ask';
$westyLevels = [
    'ask'  => ['Ask first', 'Ask before every diagnostic probe, including read-only checks. Your explicit choice stays in effect.', false],
    'auto' => ['Auto', 'Run reviewed checks and ordinary task actions allowed by your workspace. Dangerous, disruptive or unknown actions still need exact approval.', false],
    'yolo' => ['Legacy automatic mode', 'Uses the same current approval rules as Auto. Retained for existing preferences; it does not bypass approval.', false],
];
?>
<section class="card settings-section" id="westy">
  <h2>Personal Westy permission</h2>
  <p>How Westy handles checks in a remote diagnostics session you start. The level is re-read at every probe, so a saved change applies from the next one.</p>
  <p class="muted small">Current effective preference: <strong><?= e($westyLevels[$westyLevel][0]) ?></strong>. Workspace restrictions still apply. Deny rejects a proposed action; Stop ends the session. Neither is changed by saving this preference.</p>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="section" value="westy_permission">
    <fieldset class="settings-options"><legend>Choose your diagnostic preference</legend>
    <?php foreach ($westyLevels as $value => [$label, $desc, $red]): ?>
      <label class="westy-perm-choice">
        <input type="radio" name="level" value="<?= $value ?>" aria-describedby="westy-help-<?= $value ?>"<?= $westyLevel === $value ? ' checked' : '' ?>>
        <span class="settings-option-body"><strong><?= e($label) ?></strong><span class="settings-selected" aria-hidden="true">Selected</span><span class="muted small" id="westy-help-<?= $value ?>"><?= e($desc) ?></span></span>
      </label>
    <?php endforeach; ?>
    </fieldset>
    <div class="settings-actions"><button class="btn-primary" type="submit">Save Westy permission</button><button class="btn-ghost" type="reset">Cancel changes</button></div>
  </form>
  <nav class="settings-actions" aria-label="Related Westy settings"><a class="btn-ghost" href="westy_diag.php">Open Westy Diagnostics</a><?php if(($user['role']??'')==='admin'):?><a class="btn-ghost" href="westy_settings.php">MSP Admin: Westy capabilities</a><?php endif;?></nav>
</section>

<section class="card settings-section">
  <h2>Suite profile and preferences</h2>
  <p class="muted small">Theme, density, contrast, motion, regional formats, notifications, avatar, default app, and Westy detail are managed once in 8 West ID.</p>
  <a class="btn-primary" href="https://id.8westit.com/settings.php">Open My settings in 8 West ID</a>
</section>
</div>
<?php layout_footer();
