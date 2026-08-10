<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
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
        $username = mb_substr(trim((string)($_POST['username'] ?? '')), 0, 64);
        $fullname = mb_substr(trim((string)($_POST['full_name'] ?? '')), 0, 128);
        $role     = ($_POST['role'] ?? 'tech') === 'admin' ? 'admin' : 'tech';
        $pass     = (string)($_POST['password'] ?? '');
        if ($username === '' || !preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
            $_SESSION['mp_flash'] = ['err', 'Username must be 3–64 chars (letters, numbers, . _ -).'];
        } elseif (strlen($pass) < 10) {
            $_SESSION['mp_flash'] = ['err', 'Password must be at least 10 characters.'];
        } else {
            $email = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 190);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $_SESSION['mp_flash'] = ['err', 'That email address does not look valid.'];
                header('Location: users.php');
                exit;
            }
            if (!$hasEmail) {
                // Pre-email DBs are also pre-T-2 DBs, so there is no honest way to stamp the row's
                // tenant there — refuse, exactly as set_email already does for that schema.
                $_SESSION['mp_flash'] = ['err', 'Creating users needs the 2026-07-22 user-email migration first.'];
                header('Location: users.php');
                exit;
            }
            try {
                $hash = password_hash($pass, PASSWORD_DEFAULT);
                // Stamped (R2): the new technician belongs to the CREATING admin's MSP — this INSERT
                // is what decides which tenant a person is staff of (founder ruling T-0 §2.1).
                tenant_prepare(db(), 'INSERT INTO users (tenant_id, username, password_hash, full_name, email, role) VALUES (?,?,?,?,?,?)')
                    ->execute([tenant_require(), $username, $hash, $fullname, $email, $role]);
                audit((int)$user['id'], null, 'user_add', "username=$username role=$role");
                $_SESSION['mp_flash'] = ['ok', "User '$username' created."];
            } catch (PDOException $e) {
                // 1062 can be uq_users_tenant_username OR uniq_users_email — name both, not just one
                // (the old message blamed the username even when the duplicate was the email).
                $_SESSION['mp_flash'] = ['err', 'That username or email is already in use.'];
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
        // Per-user recovery email for self-service password reset (empty = disable self-service).
        $id = (int)($_POST['id'] ?? 0);
        $email = mb_substr(trim((string)($_POST['email'] ?? '')), 0, 190);
        if (!$hasEmail) { $_SESSION['mp_flash'] = ['err', 'Email support needs the 2026-07-22 user-email migration first.']; }
        elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $_SESSION['mp_flash'] = ['err', 'That email address does not look valid.']; }
        else {
            tenant_prepare(db(), 'UPDATE users SET email=? WHERE id=? AND tenant_id=?')->execute([$email, $id, tenant_require()]);
            audit((int)$user['id'], null, 'user_set_email', "user_id=$id " . ($email === '' ? 'cleared' : 'set'));
            $_SESSION['mp_flash'] = ['ok', $email === '' ? 'Email cleared — self-service reset disabled for that user.' : 'Email saved.'];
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

$users = tenant_query(db(), 'SELECT * FROM users WHERE tenant_id = ? ORDER BY role, username', [tenant_require()])->fetchAll();
$csrf = csrf_token();
layout_header('Users', $user);
?>
<div class="page-head"><h2>Users &amp; Techs</h2></div>
<p class="page-sub">Who on your team can sign in, and what they're allowed to do.</p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<section class="card">
  <h3>Add a user</h3>
  <form method="post" class="inline-form" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="add">
    <label>Username<input name="username" required placeholder="jsmith"></label>
    <label>Full name<input name="full_name" placeholder="Jane Smith"></label>
    <?php if ($hasEmail): ?><label>Email <small>(for password reset; optional)</small><input type="email" name="email" placeholder="jsmith@8westit.com"></label><?php endif; ?>
    <label>Role
      <select name="role">
        <option value="tech">Technician</option>
        <option value="admin">Administrator</option>
      </select>
    </label>
    <label>Password <small>(10+ characters)</small><input type="password" name="password" required></label>
    <button class="btn-primary">Create</button>
  </form>
  <p class="muted small">Administrators can manage users, keys, and settings. Technicians can use the dashboard, run approved actions, and connect to devices.</p>
</section>

<section class="card">
  <table class="grid">
    <thead><tr><th>Username</th><th>Name</th><?php if ($hasEmail): ?><th>Email</th><?php endif; ?><th>Role</th><th>Status</th><th>Last login</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): $self = (int)$u['id'] === (int)$user['id']; $isAdminRole = $u['role'] === 'admin'; ?>
      <tr>
        <td><?= e($u['username']) ?><?= $self ? ' <span class="tag">you</span>' : '' ?></td>
        <td><?= e($u['full_name'] ?: '—') ?></td>
        <?php if ($hasEmail): ?>
        <td>
          <form method="post" class="inline-form" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="set_email">
            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <label style="min-width:180px">Email<input type="email" name="email" value="<?= e((string)($u['email'] ?? '')) ?>" placeholder="none — reset disabled"></label>
            <button class="btn-sm btn-ghost">Save</button>
          </form>
        </td>
        <?php endif; ?>
        <td>
          <?= $isAdminRole ? 'Administrator' : 'Technician' ?>
          <div class="small muted"><?= $isAdminRole ? 'Can manage users, keys, and settings' : 'Can view devices and run approved actions' ?></div>
        </td>
        <td><?= $u['is_active'] ? '<span class="tag tag-done">Active</span>' : '<span class="tag">Disabled</span>' ?></td>
        <td class="muted"><?= e($u['last_login_at'] ? time_ago($u['last_login_at']) : 'never') ?></td>
        <td>
          <div class="row-actions">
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
        <td colspan="<?= $hasEmail ? 7 : 6 ?>">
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

<script>
document.addEventListener('click', function (ev) {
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
</script>
<?php layout_footer();
