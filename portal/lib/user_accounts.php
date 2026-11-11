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
 * removed person now keeps their row, switched off and stamped. NOTHING HERE ERASES A ROW.
 *
 * What keeps a removed person out:
 *   - open sessions end at the next request, because the session lookup only finds active rows;
 *   - password sign-in and password reset refuse, for the same reason;
 *   - 8 West ID sign-in (suite_sso_attempt() in lib/auth.php) refuses a removed row as user_removed
 *     the moment it finds one, by the person's 8 West ID identity or by their address, before it
 *     writes anything. It never ties an arriving identity to a removed row, so the row is handed to
 *     nobody, and it never makes a second account: an address that another account holds, in any
 *     workspace, is a refusal (account_conflict). Removal is therefore suite-wide.
 * removed_at is also what makes it last on this page: the Team page will not re-enable, re-password
 * or re-address a stamped row, and will not add the same person again beside it.
 *
 * Everything here fails closed. A check that cannot be made is "unknown", never "not removed", and
 * the Team page changes nothing on "unknown". The column comes from migration
 * 2026-11-11_users_removed_at.sql; until it is applied nobody can be removed, and Delete says so
 * instead of erasing.
 */

/** Is this database error "that column is not there"? (MySQL 42S22 / 1054; SQLite "no such column") */
function mp_user_column_missing(Throwable $error): bool
{
    if (!$error instanceof PDOException) return false;
    if ((string)$error->getCode() === '42S22') return true;
    $info = $error->errorInfo;
    if (is_array($info) && ((string)($info[0] ?? '') === '42S22' || (int)($info[1] ?? 0) === 1054)) return true;
    return stripos($error->getMessage(), 'no such column') !== false
        || stripos($error->getMessage(), 'Unknown column') !== false;
}

/**
 * Can a person be removed in this database?
 *   'yes'      the removed_at column is there;
 *   'no'       it is not there yet (the migration has not been applied): nobody can have been removed;
 *   'unknown'  the check itself failed for any other reason. Treat as "do not change anybody".
 *
 * @return 'yes'|'no'|'unknown'
 */
function mp_user_removal_support(PDO $pdo, int $tenantId): string
{
    try {
        tenant_query($pdo, 'SELECT removed_at FROM users WHERE tenant_id = ? LIMIT 1', [$tenantId], $tenantId);
        return 'yes';
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        return mp_user_column_missing($e) ? 'no' : 'unknown';
    }
}

/**
 * Where does this person stand in this workspace?
 *   'present'  on the team (active or disabled), not removed;
 *   'removed'  removed from the team;
 *   'absent'   no such person in this workspace;
 *   'unknown'  the read failed. A failed read is never "not removed".
 *
 * @return 'present'|'removed'|'absent'|'unknown'
 */
function mp_user_removal_state(PDO $pdo, int $tenantId, int $userId): string
{
    try {
        $row = tenant_query($pdo, 'SELECT removed_at FROM users WHERE id = ? AND tenant_id = ?', [$userId, $tenantId], $tenantId)->fetch();
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        return 'unknown';
    }
    if (!is_array($row)) return 'absent';
    return empty($row['removed_at']) ? 'present' : 'removed';
}

/**
 * Remove one person from the workspace: switch the account off and stamp it. Their open sessions end
 * at their next request and no sign-in, by password or through 8 West ID, lets them back in.
 * `changed` is false when there was nobody to remove: an unknown id, another workspace's person, or
 * someone removed already. The caller must not report a removal then.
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
 * Put a removed person back on the team list: clear the stamp, and nothing else. The account stays
 * SWITCHED OFF. Removal switches every account off, so afterwards there is no telling whether the
 * person had been disabled before; coming back disabled is the safe answer for both, and Enable is
 * then a separate, deliberate step. Their role and 8 West ID link are not touched.
 *
 * @return array{ok: bool, changed: bool}
 */
function mp_user_restore(PDO $pdo, int $tenantId, int $userId): array
{
    $st = tenant_query($pdo,
        'UPDATE users SET removed_at = NULL WHERE id = ? AND tenant_id = ? AND removed_at IS NOT NULL',
        [$userId, $tenantId], $tenantId);
    return ['ok' => true, 'changed' => $st->rowCount() > 0];
}

/**
 * Does a removed person of this workspace hold this address or this username? Used so that adding
 * them again is answered with "put them back" instead of a second account or a bare "already in use".
 * A failed read answers true: the caller then adds nobody.
 */
function mp_user_removed_holds(PDO $pdo, int $tenantId, ?string $email, string $username): bool
{
    try {
        $row = tenant_query($pdo,
            "SELECT 1 FROM users WHERE tenant_id = ? AND removed_at IS NOT NULL
                AND ((email IS NOT NULL AND email <> '' AND LOWER(email) = LOWER(?)) OR LOWER(username) = LOWER(?)) LIMIT 1",
            [$tenantId, (string)$email, $username], $tenantId)->fetch();
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        return true;
    }
    return is_array($row);
}
