<?php
/**
 * Milepost — creating accounts and setting their sign-in email (first-run setup and the Users page).
 *
 * Email is the sign-in identity (founder ruling, 2026-08-08): password sign-in finds an account only
 * by its email (login_attempt() in auth.php), so an account saved without one can never sign in with
 * a password. That is how first-run setup locked out its own admin, and how the Users page could
 * create technicians who could not sign in (UI/UX sweep 2026-10-31, MP-01 and MP-18). Every address
 * is normalised here exactly as sign-in normalises what is typed (mp_login_identity()), so the
 * account that is saved is the account sign-in finds.
 *
 * Writes go through the tenancy seam with the tenant the caller passes: setup.php binds the bootstrap
 * tenant explicitly (no session exists yet), users.php the admin's own tenant.
 */
declare(strict_types=1);
require_once __DIR__ . '/tenancy.php';

/**
 * The username an account derives from its sign-in email: the local part, cut to users.username.
 *
 * The suite convention: 8 West ID provisioning derives a new user's username the same way, and the
 * first "Continue with 8 West ID" claims a pre-suite account whose username equals the local part.
 * Takes an address already normalised by mp_login_identity().
 */
function mp_username_from_email(string $email): string
{
    $local = strstr($email, '@', true);
    return mb_substr($local === false ? $email : $local, 0, 64);
}

/**
 * A sign-in email as typed into a form. PURE.
 *
 * Blank means "no email" and comes back as null, never '': uniq_users_email admits any number of
 * NULLs but only one ''. Anything else must be an address sign-in can use. A value that is not even
 * text (email[]=…) is refused rather than read as blank, which would clear the email.
 *
 * @return array{ok: bool, email: ?string}
 */
function mp_user_email_input(mixed $typed): array
{
    if (!is_string($typed)) return ['ok' => false, 'email' => null];
    if (trim($typed) === '') return ['ok' => true, 'email' => null];
    $email = mp_login_identity($typed);
    return ['ok' => $email !== null, 'email' => $email];
}

/**
 * Whether a users write hit an integrity constraint (SQLSTATE 23000), which for these writes means a
 * UNIQUE key: the email, unique across every MSP, or the username, unique within one. Any other
 * failure is a real error and must surface rather than be reported as a taken address.
 */
function mp_user_key_taken(PDOException $e): bool
{
    return (string)$e->getCode() === '23000';
}

/**
 * First-run setup: create the first admin. Returns the problem to show, or null once the account
 * exists. The admin gets the email they sign in with and the username the suite derives from it.
 */
function mp_setup_create_admin(PDO $pdo, int $tenantId, array $post): ?string
{
    $email    = mp_user_email_input($post['email'] ?? '')['email'];
    $fullName = mb_substr(trim((string)($post['full_name'] ?? '')), 0, 128);
    $password = is_string($post['password'] ?? null) ? $post['password'] : '';
    if ($email === null) return 'Enter a valid email address. You will sign in with it.';
    if (strlen($password) < 10) return 'Password must be at least 10 characters.';
    if ($password !== ($post['password_confirm'] ?? null)) return 'The two passwords do not match.';
    try {
        tenant_query($pdo,
            'INSERT INTO users (tenant_id, username, email, password_hash, full_name, role) VALUES (?,?,?,?,?,?)',
            [$tenantId, mp_username_from_email($email), $email, password_hash($password, PASSWORD_DEFAULT), $fullName, 'admin'],
            $tenantId);
    } catch (PDOException $e) {
        // The setup gate ran first, so a taken email here means another account was saved meanwhile.
        if (!mp_user_key_taken($e)) throw $e;
        return 'That email is already used by another account. Use a different address.';
    }
    return null;
}

/**
 * Users page, Add a user: validate the form and create the account in the admin's tenant.
 *
 * @return array{ok: true, username: string, email: string, role: string}|array{ok: false, error: string}
 */
function mp_user_create(PDO $pdo, int $tenantId, array $post): array
{
    $email    = mp_user_email_input($post['email'] ?? '')['email'];
    $username = mb_substr(trim((string)($post['username'] ?? '')), 0, 64);
    $fullName = mb_substr(trim((string)($post['full_name'] ?? '')), 0, 128);
    $role     = ($post['role'] ?? 'tech') === 'admin' ? 'admin' : 'tech';
    $password = is_string($post['password'] ?? null) ? $post['password'] : '';
    if ($email === null) {
        return ['ok' => false, 'error' => 'Enter a valid sign-in email address. It is how this person signs in.'];
    }
    if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
        return ['ok' => false, 'error' => 'Username must be 3–64 chars (letters, numbers, . _ -).'];
    }
    if (strlen($password) < 10) {
        return ['ok' => false, 'error' => 'Password must be at least 10 characters.'];
    }
    try {
        // Stamped (R2): the new technician belongs to the CREATING admin's MSP — this INSERT is what
        // decides which tenant a person is staff of (founder ruling T-0 §2.1).
        tenant_query($pdo,
            'INSERT INTO users (tenant_id, username, password_hash, full_name, email, role) VALUES (?,?,?,?,?,?)',
            [$tenantId, $username, password_hash($password, PASSWORD_DEFAULT), $fullName, $email, $role],
            $tenantId);
    } catch (PDOException $e) {
        if (!mp_user_key_taken($e)) throw $e;
        // The key can be uq_users_tenant_username OR uniq_users_email, so name both.
        return ['ok' => false, 'error' => 'That username or email is already in use.'];
    }
    return ['ok' => true, 'username' => $username, 'email' => $email, 'role' => $role];
}

/**
 * Users page, sign-in email column: set or clear one user's email in the admin's tenant. Clearing it
 * ends that user's password sign-in and self-service reset.
 *
 * @return array{ok: true, email: ?string}|array{ok: false, error: string}
 */
function mp_user_set_email(PDO $pdo, int $tenantId, int $userId, mixed $typed): array
{
    $input = mp_user_email_input($typed);
    if (!$input['ok']) return ['ok' => false, 'error' => 'That email address does not look valid.'];
    try {
        tenant_query($pdo, 'UPDATE users SET email = ? WHERE id = ? AND tenant_id = ?',
            [$input['email'], $userId, $tenantId], $tenantId);
    } catch (PDOException $e) {
        if (!mp_user_key_taken($e)) throw $e;
        return ['ok' => false, 'error' => 'That email is already used by another account.'];
    }
    return ['ok' => true, 'email' => $input['email']];
}

/* ══ Removing a teammate (Frankie, 2026-11-11) ═══════════════════════════════════════════════════
 *
 * "Delete" used to erase the row. 8 West ID is the master list of people, so the next 8 West ID
 * sign-in found no row for that person and made them a fresh account with their old access. A
 * removed person now keeps their row, switched off and stamped.
 *
 * The sign-in code itself is not changed, and need not be (lib/auth.php is a reviewed file whose
 * exact bytes a test pins). Everything it already does to a switched-off account applies:
 *   - open sessions end at the next request, because the session lookup only finds active rows;
 *   - password sign-in and password reset refuse, for the same reason;
 *   - 8 West ID sign-in finds the kept row by the person's 8 West ID identity (or claims it by its
 *     address and ties that identity to it), refuses it as user_inactive, and so never reaches the
 *     step that makes a new account.
 * removed_at is what makes that last: the Team page will not re-enable, re-password or re-address a
 * stamped row. Only "Let back in" clears the stamp.
 *
 * The column comes from migration 2026-11-11_users_removed_at.sql. Until it is applied these helpers
 * report "not supported" and the Team page erases the row as it always did.
 */

/** Has the removed_at column been added? */
function mp_user_removal_supported(PDO $pdo, int $tenantId): bool
{
    try {
        tenant_query($pdo, 'SELECT removed_at FROM users WHERE tenant_id = ? LIMIT 1', [$tenantId], $tenantId);
        return true;
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        return false;
    }
}

/** Was this person removed from the workspace? (false for an unknown id, and before the migration) */
function mp_user_is_removed(PDO $pdo, int $tenantId, int $userId): bool
{
    try {
        $row = tenant_query($pdo, 'SELECT removed_at FROM users WHERE id = ? AND tenant_id = ?', [$userId, $tenantId], $tenantId)->fetch();
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        return false;
    }
    return is_array($row) && !empty($row['removed_at']);
}

/**
 * Remove one person from the workspace: switch the account off and stamp it. Their open sessions end
 * at their next request and no sign-in, by password or through 8 West ID, lets them back in.
 * Idempotent; an administrator cannot remove themself here (the page refuses that first).
 *
 * @return array{ok: bool, changed: bool}
 */
function mp_user_remove(PDO $pdo, int $tenantId, int $userId, string $nowUtc): array
{
    $st = tenant_query($pdo,
        'UPDATE users SET is_active = 0, removed_at = ? WHERE id = ? AND tenant_id = ? AND removed_at IS NULL',
        [$nowUtc, $userId, $tenantId], $tenantId);
    return ['ok' => true, 'changed' => $st->rowCount() > 0];
}

/**
 * Let a removed person back in: clear the stamp and switch the account on. They sign in again the
 * way they did before; nothing about their role or 8 West ID link is changed here.
 *
 * @return array{ok: bool, changed: bool}
 */
function mp_user_restore(PDO $pdo, int $tenantId, int $userId): array
{
    $st = tenant_query($pdo,
        'UPDATE users SET is_active = 1, removed_at = NULL WHERE id = ? AND tenant_id = ? AND removed_at IS NOT NULL',
        [$userId, $tenantId], $tenantId);
    return ['ok' => true, 'changed' => $st->rowCount() > 0];
}
