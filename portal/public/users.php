<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/user_accounts.php';   // email is the sign-in identity (MP-18)
enforce_https();
$user = require_admin();

// Email support exists only once the 2026-07-22_user_email migration has been applied; the page
// tolerates a pre-migration DB by hiding the email UI entirely (self-service reset stays inert too).
$hasEmail = true;
try { tenant_query(db(), 'SELECT email FROM users WHERE tenant_id = ? LIMIT 1', [tenant_require()]); } catch (Throwable $e) { $hasEmail = false; }

$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);   // ['ok'|'err', msg] or null
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        if (!$hasEmail) {
            // Pre-email DBs are also pre-T-2 DBs, so there is no honest way to stamp the row's
            // tenant there — refuse, exactly as set_email already does for that schema.
            $_SESSION['mp_flash'] = ['err', 'Creating users needs the 2026-07-22 user-email migration first.', 'add'];
        } else {
            // The sign-in email is required: an account saved without one could never sign in.
            $added = mp_user_create(db(), tenant_require(), $_POST);
            if ($added['ok']) {
                audit((int)$user['id'], null, 'user_add', "username={$added['username']} role={$added['role']}");
                $_SESSION['mp_flash'] = ['ok', "User '{$added['username']}' created. They sign in with {$added['email']}."];
            } else {
                $_SESSION['mp_flash'] = ['err', $added['error'], 'add'];
            }
        }
    } elseif ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id === (int)$user['id']) { $_SESSION['mp_flash'] = ['err', "You can't deactivate your own account."]; }
        else {
            // Absolute target value (idempotent) rather than a flip, so a refresh/Back can't re-toggle.
            $to = ((int)($_POST['is_active'] ?? 0) === 1) ? 1 : 0;
            tenant_prepare(db(), 'UPDATE users SET is_active=? WHERE id=? AND tenant_id=?')->execute([$to, $id, tenant_require()]);
            $_SESSION['mp_flash'] = ['ok', $to === 1 ? 'User enabled.' : 'User disabled.'];
        }
    } elseif ($action === 'reset') {
        $id = (int)($_POST['id'] ?? 0);
        $pass = (string)($_POST['password'] ?? '');
        if (strlen($pass) < 10) { $_SESSION['mp_flash'] = ['err', 'New password must be at least 10 characters.']; }
        else {
            set_password($id, $pass);
            audit((int)$user['id'], null, 'password_reset', "user_id=$id");
            $_SESSION['mp_flash'] = ['ok', 'Password reset.'];
        }
    } elseif ($action === 'set_email') {
        // The user's sign-in email, also used for self-service reset. Empty clears it (stored as NULL),
        // which ends that user's password sign-in.
        $id = (int)($_POST['id'] ?? 0);
        if (!$hasEmail) { $_SESSION['mp_flash'] = ['err', 'Email support needs the 2026-07-22 user-email migration first.']; }
        else {
            $saved = mp_user_set_email(db(), tenant_require(), $id, $_POST['email'] ?? '');
            if ($saved['ok']) {
                audit((int)$user['id'], null, 'user_set_email', "user_id=$id " . ($saved['email'] === null ? 'cleared' : 'set'));
                $_SESSION['mp_flash'] = ['ok', $saved['email'] === null
                    ? 'Email cleared. That user can no longer sign in with a password or reset it.'
                    : 'Email saved. They sign in with it.'];
            } else {
                $_SESSION['mp_flash'] = ['err', $saved['error']];
            }
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id === (int)$user['id']) { $_SESSION['mp_flash'] = ['err', "You can't delete your own account."]; }
        else {
            tenant_prepare(db(), 'DELETE FROM users WHERE id = ? AND tenant_id = ?')->execute([$id, tenant_require()]);
            audit((int)$user['id'], null, 'user_delete', "user_id=$id");
            $_SESSION['mp_flash'] = ['ok', 'User deleted.'];
        }
    }
    // PRG — redirect to a clean GET so a refresh or Back can't repeat the action.
    header('Location: users.php');
    exit;
}

// Local passwords only sign in for the house workspace (local_password_tenant_decision()), so only the
// house workspace is offered the backup form. Display only: the POST handler above is unchanged.
$localSignInWorks = tenant_require() === MP_SINGLE_TENANT_ID;
$addFailed = is_array($flash) && ($flash[0] ?? '') === 'err' && ($flash[2] ?? '') === 'add';
$inviteUrl = suite_issuer_base_url() . '/users.php';
$users = tenant_query(db(), 'SELECT * FROM users WHERE tenant_id = ? ORDER BY role, username', [tenant_require()])->fetchAll();
$csrf = csrf_token();
layout_header('Team', $user);
?>
<div class="page-head"><h2>Team</h2>
  <a class="btn-primary" href="<?= e($inviteUrl) ?>" rel="noopener" data-users-invite>Invite a teammate</a></div>
<p class="page-sub">Who on your team can sign in, and what they're allowed to do.</p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>
<div class="mp-callout"><div><strong>People are added once, in 8 West ID.</strong>
  <p>Invite someone there and choose which apps they can open. They appear on this list after they sign in to Milepost.</p></div></div>

<section class="card">
  <table class="grid users-grid" data-phone="stack">
    <thead><tr><th>Person</th><?php if ($hasEmail): ?><th>Sign-in email</th><?php endif; ?><th>Role</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): $self = (int)$u['id'] === (int)$user['id']; $isAdminRole = $u['role'] === 'admin'; ?>
      <tr>
        <td class="users-person"><strong><?= e($u['full_name'] ?: $u['username']) ?></strong><?= $self ? ' <span class="tag">you</span>' : '' ?>
          <?php /* the username is shown under the name unless it is the sign-in email, which the next column shows */
          if ((string)$u['full_name'] !== '' && !($hasEmail && strcasecmp((string)$u['username'], (string)($u['email'] ?? '')) === 0)): ?><div class="small muted users-quiet"><?= e($u['username']) ?></div><?php endif; ?></td>
        <?php if ($hasEmail): ?>
        <td>
          <form method="post" class="inline-form" autocomplete="off" data-email-form>
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="set_email">
            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <label class="users-email"><span class="mp-visually-hidden">Sign-in email</span><input type="email" name="email" value="<?= e((string)($u['email'] ?? '')) ?>" data-saved="<?= e((string)($u['email'] ?? '')) ?>" placeholder="none — cannot sign in with a password"></label>
            <button class="btn-sm btn-ghost">Save</button>
          </form>
        </td>
        <?php endif; ?>
        <td>
          <?= $isAdminRole ? 'Administrator' : 'Technician' ?>
          <div class="small muted users-quiet"><?= $isAdminRole ? 'Can manage users, keys, and settings' : 'Can view all clients and run approved actions' ?></div>
        </td>
        <td><?= $u['is_active'] ? '<span class="tag tag-done">Active</span>' : '<span class="tag">Disabled</span>' ?>
          <div class="small muted users-quiet"><?= e($u['last_login_at'] ? 'Last sign-in ' . time_ago($u['last_login_at']) : 'Never signed in') ?></div></td>
        <td>
          <div class="row-actions users-actions">
            <?php if (!$self): ?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                <input type="hidden" name="is_active" value="<?= $u['is_active'] ? 0 : 1 ?>">
                <button class="btn-sm btn-ghost"><?= $u['is_active'] ? 'Disable' : 'Enable' ?></button>
              </form>
            <?php endif; ?>
            <button type="button" class="btn-sm btn-ghost" data-reset-toggle="<?= (int)$u['id'] ?>">Reset password</button>
            <?php if (!$self): ?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                <button class="btn-sm btn-danger" data-confirm-delete>Delete</button>
              </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
      <tr class="reset-row" id="reset-row-<?= (int)$u['id'] ?>" hidden>
        <td colspan="<?= $hasEmail ? 5 : 4 ?>">
          <form method="post" class="inline-form" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="reset">
            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <label>New password for <?= e($u['username']) ?> <small>(10+ characters)</small>
              <input type="password" name="password" minlength="10" required autocomplete="new-password">
            </label>
            <button class="btn-sm btn-primary">Save</button>
            <button type="button" class="btn-sm btn-ghost" data-reset-cancel>Cancel</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<?php if ($localSignInWorks): ?>
<details class="card mp-adv users-backup"<?= $addFailed ? ' open' : '' ?> data-users-backup>
  <summary>Local Milepost sign-in (backup)</summary>
  <p class="muted small">A username and password that still work if 8 West ID is unreachable.</p>
  <form method="post" class="inline-form" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="add">
    <?php if ($hasEmail): ?><label>Sign-in email <small>(used to sign in and to reset the password)</small><input type="email" name="email" required placeholder="jsmith@8westit.com"></label><?php endif; ?>
    <label>Username <small>(usually their email prefix)</small><input name="username" required placeholder="jsmith"></label>
    <label>Full name<input name="full_name" placeholder="Jane Smith"></label>
    <label>Role
      <select name="role">
        <option value="tech">Technician</option>
        <option value="admin">Administrator</option>
      </select>
    </label>
    <label>Password <small>(10+ characters)</small><input type="password" name="password" required></label>
    <button class="btn-ghost">Create</button>
  </form>
  <p class="muted small">Administrators can manage users, keys, and settings. Technicians can view clients and their computers, phones, tablets and network devices, run approved actions, and connect to computers.</p>
</details>
<?php else: ?>
<p class="muted" data-users-no-local>Your team signs in with 8 West ID, so there is no local password to set up here.</p>
<?php endif; ?>

<script>
document.addEventListener('click', function (ev) {
  // A click anywhere but an armed email Save takes back the pending clear (as Delete does below).
  var clicked = ev.target.closest('button');
  document.querySelectorAll('[data-email-form] button[data-armed="1"]').forEach(function (b) {
    if (b !== clicked) { b.removeAttribute('data-armed'); b.removeAttribute('data-armed-at'); b.textContent = 'Save'; }
  });
  var t = ev.target.closest('[data-reset-toggle]');
  if (t) {
    var row = document.getElementById('reset-row-' + t.getAttribute('data-reset-toggle'));
    if (!row) return;
    var wasHidden = row.hidden;
    document.querySelectorAll('.reset-row').forEach(function (r) { r.hidden = true; });
    row.hidden = !wasHidden;
    if (!row.hidden) {
      var inp = row.querySelector('input[type="password"]');
      if (inp) inp.focus();
    }
    return;
  }
  var c = ev.target.closest('[data-reset-cancel]');
  if (c) {
    var crow = c.closest('.reset-row');
    if (crow) {
      var cinp = crow.querySelector('input[type="password"]');
      if (cinp) cinp.value = '';
      crow.hidden = true;
    }
    return;
  }
  var d = ev.target.closest('[data-confirm-delete]');
  // Any click that is not on an armed button DISARMS every armed delete (change of mind is honored,
  // and an abandoned armed button can never fire later from a stray click).
  document.querySelectorAll('[data-confirm-delete][data-armed="1"]').forEach(function (b) {
    if (b !== d) { b.removeAttribute('data-armed'); b.removeAttribute('data-armed-at'); b.textContent = 'Delete'; }
  });
  if (!d) return;
  if (d.getAttribute('data-armed') !== '1') {
    // Two-step speed bump instead of a native confirm() dialog; a deliberate second click submits.
    ev.preventDefault();
    d.setAttribute('data-armed', '1');
    d.setAttribute('data-armed-at', String(Date.now()));
    d.textContent = 'Confirm delete';
    return;
  }
  // Double-click guard: the confirming click must be a separate, deliberate click — ignore anything
  // landing within 500 ms of arming (the second half of a double-click would otherwise delete).
  if (Date.now() - Number(d.getAttribute('data-armed-at') || 0) < 500) { ev.preventDefault(); return; }
});
// Clearing a saved sign-in email ends that user's password sign-in, so it takes the same two-step
// speed bump as Delete. Watching submit (not click) also catches Enter in the field.
document.addEventListener('submit', function (ev) {
  var form = ev.target.closest('[data-email-form]');
  if (!form) return;
  var input = form.querySelector('input[name="email"]');
  var btn = form.querySelector('button');
  if (!input || !btn || input.value.trim() !== '' || input.getAttribute('data-saved') === '') return;
  if (btn.getAttribute('data-armed') !== '1') {
    ev.preventDefault();
    btn.setAttribute('data-armed', '1');
    btn.setAttribute('data-armed-at', String(Date.now()));
    btn.textContent = 'Confirm clear';
    return;
  }
  if (Date.now() - Number(btn.getAttribute('data-armed-at') || 0) < 500) ev.preventDefault();
});
// Typing in the field again takes back a pending clear.
document.addEventListener('input', function (ev) {
  var form = ev.target.closest('[data-email-form]');
  var btn = form && form.querySelector('button[data-armed="1"]');
  if (btn) { btn.removeAttribute('data-armed'); btn.removeAttribute('data-armed-at'); btn.textContent = 'Save'; }
});
</script>
<?php layout_footer();
