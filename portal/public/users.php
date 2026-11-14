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

// Removing a teammate keeps their row, switched off and stamped (migration
// 2026-11-11_users_removed_at.sql adds the column). This page never erases a person, and it fails
// closed: 'no' means the column is not there yet, so nobody can have been removed and Delete says it
// cannot remove anybody; 'unknown' means the check itself failed, and then nobody is changed at all.
$removal = mp_user_removal_support(db(), tenant_require());   // 'yes' | 'no' | 'unknown'
const MP_TEAM_CHECK_FAILED = 'Milepost could not check who has been removed from the team, so nothing was changed. Try again in a moment.';
/**
 * May this person's account be changed by Enable, Reset password or the email box? Only a person who
 * is on the team. A removed person is changed only by "Put back on the team", and a check that could
 * not be made stops the change. Returns true when the change must NOT go ahead (and says why).
 */
$refuseRemoved = static function (int $id) use ($removal): bool {
    if ($removal === 'no') return false;   // the column is not there: nobody can have been removed
    $state = $removal === 'yes' ? mp_user_removal_state(db(), tenant_require(), $id) : 'unknown';
    if ($state === 'present') return false;
    $_SESSION['mp_flash'] = ['err', match ($state) {
        'removed' => 'That person was removed from the team. Use "Put back on the team" under Removed people first.',
        'absent' => 'That person is not on this team.',
        default => MP_TEAM_CHECK_FAILED,
    }];
    return true;
};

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
            // A person who was removed is not added again beside their removed row.
            $added = $removal === 'yes' && mp_user_removed_holds(db(), tenant_require(),
                    is_string($_POST['email'] ?? null) ? trim($_POST['email']) : null, trim((string)($_POST['username'] ?? '')))
                ? ['ok' => false, 'error' => 'That person was removed from the team. Use "Put back on the team" under Removed people instead of adding them again.']
                : mp_user_create(db(), tenant_require(), $_POST);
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
        elseif ($refuseRemoved($id)) { /* a removed person is not re-enabled by this switch */ }
        else {
            // Absolute target value (idempotent) rather than a flip, so a refresh/Back can't re-toggle.
            $to = ((int)($_POST['is_active'] ?? 0) === 1) ? 1 : 0;
            tenant_prepare(db(), 'UPDATE users SET is_active=? WHERE id=? AND tenant_id=?')->execute([$to, $id, tenant_require()]);
            $_SESSION['mp_flash'] = ['ok', $to === 1 ? 'Access turned back on. They can open Milepost again.' : 'Access turned off. They can no longer open Milepost.'];
        }
    } elseif ($action === 'reset') {
        $id = (int)($_POST['id'] ?? 0);
        $pass = (string)($_POST['password'] ?? '');
        // Not on your own account: a slip here would replace the password you sign in with. Your own
        // password is changed in My preferences, which asks for the current one first.
        if ($id === (int)$user['id']) { $_SESSION['mp_flash'] = ['err', "You can't set your own backup password on this page. If you sign in with a Milepost password, change it in My preferences."]; }
        elseif (strlen($pass) < 10) { $_SESSION['mp_flash'] = ['err', 'New password must be at least 10 characters.']; }
        elseif ($refuseRemoved($id)) { /* no new password for a removed person */ }
        else {
            set_password($id, $pass);
            audit((int)$user['id'], null, 'password_reset', "user_id=$id");
            $_SESSION['mp_flash'] = ['ok', 'Password reset.'];
        }
    } elseif ($action === 'set_email') {
        // The user's sign-in email, also used for self-service reset. Empty clears it (stored as NULL),
        // which ends that user's password sign-in.
        $id = (int)($_POST['id'] ?? 0);
        // Not on your own account: changing or clearing the address you sign in with could lock you out.
        if ($id === (int)$user['id']) { $_SESSION['mp_flash'] = ['err', "You can't change your own sign-in email on this page, because it is what you sign in with. Another administrator can change it for you."]; }
        elseif (!$hasEmail) { $_SESSION['mp_flash'] = ['err', 'Email support needs the 2026-07-22 user-email migration first.']; }
        elseif ($refuseRemoved($id)) { /* the address is part of what keeps a removed person out */ }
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
        elseif ($removal !== 'yes') {
            // Never erase. Without the column a person cannot be removed, and a failed check is not a
            // reason to do something else to them instead.
            $_SESSION['mp_flash'] = ['err', $removal === 'no'
                ? 'Removing a person needs a database update that has not been applied yet, so nobody was removed. You can turn off their access in the meantime.'
                : MP_TEAM_CHECK_FAILED];
        } else {
            // The row is kept, switched off and stamped. A kept, switched-off row is what ends the
            // person's sessions and makes 8 West ID sign-in refuse them instead of making them a new
            // account; the stamp is what stops the row being switched back on (lib/user_accounts.php).
            $removed = ['ok' => false, 'changed' => false];
            try {
                $removed = mp_user_remove(db(), tenant_require(), $id, gmdate('Y-m-d H:i:s'));
            } catch (TenantScopeMissing|TenantNotScoped $e) {
                throw $e;
            } catch (Throwable $e) {
                $removed = ['ok' => false, 'changed' => false];
            }
            if ($removed['changed']) {
                // Logged and confirmed only when somebody really was removed.
                audit((int)$user['id'], null, 'user_delete', "user_id=$id removed");
                $_SESSION['mp_flash'] = ['ok', 'Removed. They are signed out and can no longer sign in to Milepost, including through 8 West ID.'];
            } else {
                $_SESSION['mp_flash'] = ['err', $removed['ok']
                    ? 'Nobody was removed: that person is not on this team, or was removed already.'
                    : 'That person could not be removed, and nothing was changed. Try again in a moment.'];
            }
        }
    } elseif ($action === 'restore') {
        $id = (int)($_POST['id'] ?? 0);
        if ($removal !== 'yes') {
            $_SESSION['mp_flash'] = ['err', $removal === 'no' ? 'Nobody has been removed from this team.' : MP_TEAM_CHECK_FAILED];
        } else {
            $restored = ['ok' => false, 'changed' => false];
            try {
                $restored = mp_user_restore(db(), tenant_require(), $id);
            } catch (TenantScopeMissing|TenantNotScoped $e) {
                throw $e;
            } catch (Throwable $e) {
                $restored = ['ok' => false, 'changed' => false];
            }
            if ($restored['changed']) {
                audit((int)$user['id'], null, 'user_restore', "user_id=$id");
                $_SESSION['mp_flash'] = ['ok', 'They are back on the team list, still switched off. Choose Manage, then Turn access back on, when they should be able to sign in again.'];
            } else {
                $_SESSION['mp_flash'] = ['err', $restored['ok'] ? 'That person is not on the removed list.' : MP_TEAM_CHECK_FAILED];
            }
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
// Removed people are not on the team list; they are listed apart, with the one thing that can be done.
$removedUsers = array_values(array_filter($users, static fn(array $u): bool => !empty($u['removed_at'])));
$users = array_values(array_filter($users, static fn(array $u): bool => empty($u['removed_at'])));
$csrf = csrf_token();
layout_header('Team', $user);
?>
<?php mp_page_head('Team', [
    'summary' => "Who on your team can sign in, and what they're allowed to do.",
    'actions' => function () use ($inviteUrl): void { ?>
  <a class="btn-primary" href="<?= e($inviteUrl) ?>" rel="noopener" data-users-invite>Invite a teammate</a>
<?php }]); ?>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>
<div class="mp-callout"><div><strong>People are added once, in 8 West ID.</strong>
  <p>Invite someone there and choose which apps they can open. They appear on this list after they sign in to Milepost.</p></div></div>

<section class="card">
  <table class="grid users-grid" data-phone="stack">
    <thead><tr><th>Person</th><th>Role</th><th>Last signed in</th><th><span class="mp-visually-hidden">Manage</span></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): $self = (int)$u['id'] === (int)$user['id']; $isAdminRole = $u['role'] === 'admin';
        $personName = (string)($u['full_name'] ?: $u['username']); $personEmail = $hasEmail ? (string)($u['email'] ?? '') : ''; ?>
      <tr>
        <td class="users-person"><div class="users-person-in">
          <span class="users-avatar" aria-hidden="true"><?= e(mp_name_initials($personName)) ?></span>
          <div class="users-who"><strong><?= e($personName) ?></strong><?= $self ? ' <span class="tag">you</span>' : '' ?><?= $u['is_active'] ? '' : ' <span class="tag">Access off</span>' ?>
          <?php if ($personEmail !== ''): ?><div class="small muted users-quiet"><?= e($personEmail) ?></div>
          <?php elseif ($hasEmail): ?><div class="small muted users-quiet">No sign-in email</div><?php endif; ?>
          <?php /* the username is shown under the name unless it is the sign-in email, which the line above shows */
          if ((string)$u['full_name'] !== '' && !($hasEmail && strcasecmp((string)$u['username'], (string)($u['email'] ?? '')) === 0)): ?><div class="small muted users-quiet"><?= e($u['username']) ?></div><?php endif; ?></div></div></td>
        <td>
          <?= $isAdminRole ? 'Administrator' : 'Technician' ?>
          <div class="small muted users-quiet"><?= $isAdminRole ? 'Can manage users, keys, and settings' : 'Can view all clients and run approved actions' ?></div>
        </td>
        <td><?= e($u['last_login_at'] ? time_ago($u['last_login_at']) : 'Not yet') ?></td>
        <td>
          <div class="row-actions users-actions">
            <?php /* One menu a row. Every item is the form or the button the page already had: nothing
                     is decided here, and what each one may do is still decided by the handlers above.
                     Your own row has no menu: the handlers refuse every one of these on your own account
                     (you cannot switch yourself off, remove yourself, or change what you sign in with
                     here), so the page offers the place where your own account is changed instead. */ ?>
            <?php if ($self): ?><a class="btn-sm btn-ghost" href="account.php" data-users-own>My preferences</a><?php else: ?>
            <details class="users-manage" data-users-manage>
              <summary class="btn-sm btn-ghost" aria-label="Manage <?= e($personName) ?>">Manage</summary>
              <div class="users-manage-menu">
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="toggle">
                  <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                  <input type="hidden" name="is_active" value="<?= $u['is_active'] ? 0 : 1 ?>">
                  <button class="btn-sm btn-ghost"><?= $u['is_active'] ? 'Turn off access' : 'Turn access back on' ?></button>
                </form>
                <?php if ($hasEmail): ?><button type="button" class="btn-sm btn-ghost" data-email-toggle="<?= (int)$u['id'] ?>">Change sign-in email</button><?php endif; ?>
                <button type="button" class="btn-sm btn-ghost" data-reset-toggle="<?= (int)$u['id'] ?>">Set backup password</button>
                <form method="post">
                  <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                  <button class="btn-sm btn-danger" data-confirm-delete>Remove from the team</button>
                  <p class="small muted users-quiet">They are signed out and cannot sign in to Milepost again, by password or through 8 West ID, until someone puts them back.</p>
                </form>
              </div>
            </details>
            <?php endif; ?>
          </div>
        </td>
      </tr>
      <?php if ($self) continue;   // no email row and no password row for your own account ?>
      <?php if ($hasEmail): ?>
      <tr class="email-row" id="email-row-<?= (int)$u['id'] ?>" hidden>
        <td colspan="4">
          <form method="post" class="inline-form" autocomplete="off" data-email-form>
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="set_email">
            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <span class="users-row-for">Sign-in email for <?= e($personName) ?></span>
            <label class="users-email"><span class="mp-visually-hidden">Sign-in email</span><input type="email" name="email" value="<?= e((string)($u['email'] ?? '')) ?>" data-saved="<?= e((string)($u['email'] ?? '')) ?>" placeholder="none — cannot sign in with a password"></label>
            <button class="btn-sm btn-ghost">Save</button>
            <button type="button" class="btn-sm btn-ghost" data-email-cancel>Cancel</button>
          </form>
        </td>
      </tr>
      <?php endif; ?>
      <tr class="reset-row" id="reset-row-<?= (int)$u['id'] ?>" hidden>
        <td colspan="4">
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
  <p class="muted small users-how">Roles are set in 8 West ID. To stop someone opening Milepost for now, choose Manage, then Turn off access; turn it back on the same way.
    To take someone off this team, choose Manage, then Remove from the team. To remove them from every 8 West app, remove them in 8 West ID.</p>
</section>

<?php if ($removedUsers): ?>
<details class="card mp-adv users-removed" data-users-removed>
  <summary>Removed people <span class="muted small"><?= count($removedUsers) ?></span></summary>
  <p class="muted small">Removed from this team. They cannot sign in to Milepost, by password or through 8 West ID, and they stay removed until someone puts them back. Someone put back is still switched off: choose Manage, then Turn access back on, when they should sign in again. Their 8 West ID account is not changed here.</p>
  <table class="grid" data-phone="stack">
    <thead><tr><th>Person</th><th>Role they had</th><th>Removed</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($removedUsers as $u): ?>
      <tr>
        <td><strong><?= e($u['full_name'] ?: $u['username']) ?></strong>
          <div class="small muted users-quiet"><?= e((string)($u['email'] ?? '') !== '' ? (string)$u['email'] : (string)$u['username']) ?></div></td>
        <td><?= $u['role'] === 'admin' ? 'Administrator' : 'Technician' ?></td>
        <td><?= e(time_ago((string)$u['removed_at'])) ?></td>
        <td>
          <form method="post">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="restore">
            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <button class="btn-sm btn-ghost">Put back on the team</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</details>
<?php endif; ?>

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
  // One Manage menu is open at a time, and a click anywhere else closes it.
  var inMenu = ev.target.closest('[data-users-manage]');
  document.querySelectorAll('[data-users-manage][open]').forEach(function (menu) { if (menu !== inMenu) menu.open = false; });
  // "Set backup password" and "Change sign-in email" each open that person's own row under theirs, one
  // row at a time, close the menu and put the cursor in the box. Asking for the open row again closes it.
  var t = ev.target.closest('[data-reset-toggle],[data-email-toggle]');
  if (t) {
    var email = t.hasAttribute('data-email-toggle');
    var row = document.getElementById((email ? 'email-row-' : 'reset-row-') + t.getAttribute(email ? 'data-email-toggle' : 'data-reset-toggle'));
    if (!row) return;
    var wasHidden = row.hidden;
    document.querySelectorAll('.reset-row,.email-row').forEach(function (r) { r.hidden = true; });
    row.hidden = !wasHidden;
    var menu = t.closest('[data-users-manage]');
    if (menu) menu.open = false;
    if (!row.hidden) {
      var inp = row.querySelector(email ? 'input[type="email"]' : 'input[type="password"]');
      if (inp) inp.focus();
    } else if (menu) {
      var again = menu.querySelector('summary');
      if (again) again.focus();
    }
    return;
  }
  var c = ev.target.closest('[data-reset-cancel],[data-email-cancel]');
  if (c) {
    var crow = c.closest('.reset-row,.email-row');
    if (crow) {
      var cinp = crow.querySelector('input[type="password"]');
      if (cinp) cinp.value = '';
      // an address that was typed and not saved goes back to the saved one
      var einp = crow.querySelector('input[type="email"]');
      if (einp) einp.value = einp.getAttribute('data-saved') || '';
      crow.hidden = true;
      // back to where the person came from: that row's Manage button
      var owner = crow.previousElementSibling;
      while (owner && !owner.querySelector('[data-users-manage] > summary')) owner = owner.previousElementSibling;
      var back = owner && owner.querySelector('[data-users-manage] > summary');
      if (back) back.focus();
    }
    return;
  }
  var d = ev.target.closest('[data-confirm-delete]');
  // Any click that is not on an armed button DISARMS every armed delete (change of mind is honored,
  // and an abandoned armed button can never fire later from a stray click).
  document.querySelectorAll('[data-confirm-delete][data-armed="1"]').forEach(function (b) {
    if (b !== d) { b.removeAttribute('data-armed'); b.removeAttribute('data-armed-at'); b.textContent = 'Remove from the team'; }
  });
  if (!d) return;
  if (d.getAttribute('data-armed') !== '1') {
    // Two-step speed bump instead of a native confirm() dialog; a deliberate second click submits.
    ev.preventDefault();
    d.setAttribute('data-armed', '1');
    d.setAttribute('data-armed-at', String(Date.now()));
    d.textContent = 'Confirm: remove from the team';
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
// Escape closes an open Manage menu and puts focus back on its button.
document.addEventListener('keydown', function (ev) {
  if (ev.key !== 'Escape') return;
  var open = document.querySelector('[data-users-manage][open]');
  if (!open) return;
  open.open = false;
  var summary = open.querySelector('summary');
  if (summary) summary.focus();
});
// Typing in the field again takes back a pending clear.
document.addEventListener('input', function (ev) {
  var form = ev.target.closest('[data-email-form]');
  var btn = form && form.querySelector('button[data-armed="1"]');
  if (btn) { btn.removeAttribute('data-armed'); btn.removeAttribute('data-armed-at'); btn.textContent = 'Save'; }
});
</script>
<?php layout_footer();
