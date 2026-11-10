<?php
/**
 * MP-01 / MP-18 — every account Milepost creates can sign in. CLI only and HERMETIC.
 *
 *   php portal/tests/user_signin_email_test.php
 *
 * Password sign-in finds an account only by its email (founder ruling 2026-08-08; login_attempt()
 * in lib/auth.php). First-run setup used to create the admin with a username and no email, and the
 * Users page called the email optional, so both could save accounts that can never sign in
 * (UI/UX sweep 2026-10-31, MP-01 and MP-18).
 *
 * The account helpers in lib/user_accounts.php run here against an in-memory SQLite `users` table
 * with production's UNIQUE rules (uniq_users_email admits many NULLs but only one ''), and the
 * accounts they create then sign in through the real login_attempt(). The last section checks that
 * setup.php, login.php and users.php are wired to those helpers.
 *
 * lib/auth.php requires bootstrap.php, which requires config/config.php, so the test writes a
 * THROWAWAY config at that path (backing up any real one and restoring it on shutdown), as
 * suite_sso_email_test.php does. Nothing connects to MySQL.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();   // login_attempt() starts a session: keep headers unsent until the end
define('MP_AUTH_HERMETIC_TEST', true);

$cfgPath = __DIR__ . '/../config/config.php';
$backup  = null;
if (file_exists($cfgPath)) { $backup = $cfgPath . '.signintest-bak-' . getmypid(); rename($cfgPath, $backup); }
register_shutdown_function(static function () use ($cfgPath, $backup): void {
    if (is_file($cfgPath)) @unlink($cfgPath);
    if ($backup !== null && is_file($backup)) rename($backup, $cfgPath);
});

$TESTCONFIG = [
    'db'      => ['host' => '127.0.0.1', 'name' => 'unused', 'user' => 'unused', 'pass' => 'unused'],  // never connected
    'tenancy' => ['mode' => 'pool'],   // production's mode: local password sign-in is house-tenant only
];
file_put_contents($cfgPath, '<?php return ' . var_export($TESTCONFIG, true) . ';' . "\n");

require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/user_accounts.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/**
 * The house tenant, one other MSP, and a users table with production's keys. Without the email
 * column it stands in for any database failure that is not a duplicate.
 */
function signin_db(bool $withEmail = true): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'));
    $db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT NOT NULL, status TEXT NOT NULL)');
    $db->exec("INSERT INTO tenants (id, slug, status) VALUES (1, '8west', 'active'), (2, 'drill', 'active')");
    $emailColumn = $withEmail ? 'email TEXT NULL DEFAULT NULL,' : '';
    $emailKey    = $withEmail ? ', CONSTRAINT uniq_users_email UNIQUE (email)' : '';
    $db->exec("CREATE TABLE users (
        id            INTEGER PRIMARY KEY,
        tenant_id     INTEGER NOT NULL DEFAULT 1,
        username      TEXT NOT NULL,
        password_hash TEXT NOT NULL,
        full_name     TEXT NOT NULL DEFAULT '',
        $emailColumn
        role          TEXT NOT NULL DEFAULT 'admin' CHECK (role IN ('admin', 'tech')),
        is_active     INTEGER NOT NULL DEFAULT 1,
        last_login_at TEXT NULL,
        suite_subject TEXT NULL,
        CONSTRAINT uq_users_tenant_username UNIQUE (tenant_id, username)$emailKey
    )");
    return $db;
}

function add_user(PDO $db, int $tenantId, string $username, ?string $email, string $password = 'unusable'): int
{
    $db->prepare('INSERT INTO users (tenant_id, username, password_hash, email, role) VALUES (?, ?, ?, ?, ?)')
        ->execute([$tenantId, $username, password_hash($password, PASSWORD_DEFAULT), $email, 'tech']);
    return (int)$db->lastInsertId();
}

function user_count(PDO $db, int $tenantId): int
{
    $st = $db->prepare('SELECT COUNT(*) FROM users WHERE tenant_id = ?');
    $st->execute([$tenantId]);
    return (int)$st->fetchColumn();
}

function stored_email(PDO $db, int $id): ?string
{
    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$id]);
    $email = $st->fetchColumn();
    return $email === false ? 'NO SUCH ROW' : $email;
}

/** Start each sign-in from no session, so a uid left by an earlier sign-in cannot satisfy a check. */
function fresh_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }
    session_id('');
    session_start_secure();
    $_SESSION = [];
    auth_request_session_refused(false);
}

/** Sign in through the real login_attempt(); the uid it leaves in the session, or null. */
function signs_in_as(PDO $db, string $typedEmail, string $password): ?int
{
    $GLOBALS['__MP_AUTH_TEST_PDO'] = $db;
    fresh_session();
    $user = login_attempt($typedEmail, $password);
    return is_array($user) ? ($_SESSION['uid'] ?? null) : null;
}

/** Whether calling $write threw a PDOException instead of returning a friendly message. */
function throws_pdo(callable $write): bool
{
    try { $write(); } catch (PDOException) { return true; }
    return false;
}

$GLOBALS['__MP_AUTH_TEST_AUDIT'] = static function (): void {};   // login audits go nowhere

$adminPw = 'Admin-pw-2026';
$techPw  = 'Tech-pw-2026';
$shortPw = 'Short-pw1';   // 9 characters

/* ── A. The suite username convention. ──────────────────────────────────────────────────────── */
t('A1: the username is the part of the email before the @',
    mp_username_from_email('pat.admin@example.com') === 'pat.admin');
t('A2: a local part longer than users.username is cut to its 64 characters',
    mp_username_from_email(str_repeat('a', 70) . '@example.com') === str_repeat('a', 64));

/* ── B. First-run setup creates an admin who can sign in (MP-01). ───────────────────────────── */
$db = signin_db();
$typed = '  Pat.Admin@Example.COM ';
$error = mp_setup_create_admin($db, MP_SINGLE_TENANT_ID,
    ['full_name' => 'Pat Admin', 'email' => $typed, 'password' => $adminPw, 'password_confirm' => $adminPw]);
$rows = $db->query('SELECT * FROM users')->fetchAll();
$admin = $rows[0] ?? [];
t('B1: setup accepts a complete form', $error === null);
t('B2: setup stores one admin in the house tenant, with the email it signs in with',
    count($rows) === 1
    && ($admin['email'] ?? null) === 'pat.admin@example.com'
    && (int)($admin['tenant_id'] ?? 0) === 1
    && ($admin['role'] ?? null) === 'admin'
    && ($admin['full_name'] ?? null) === 'Pat Admin');
t('B3: the admin\'s username follows the suite convention', ($admin['username'] ?? null) === 'pat.admin');
t('B4: the new admin signs in with the email exactly as typed at setup',
    isset($admin['id']) && signs_in_as($db, $typed, $adminPw) === (int)$admin['id']);

/* ── C. Setup refuses a form that would make a broken account, and creates nothing. ─────────── */
$refusals = [
    'C1: a blank email'                  => [['email' => '', 'password' => $adminPw, 'password_confirm' => $adminPw], 'email'],
    'C2: an email that is not an address' => [['email' => 'pat.admin', 'password' => $adminPw, 'password_confirm' => $adminPw], 'email'],
    'C3: a password under 10 characters' => [['email' => 'pat@example.com', 'password' => $shortPw, 'password_confirm' => $shortPw], '10'],
    'C4: passwords that do not match'    => [['email' => 'pat@example.com', 'password' => $adminPw, 'password_confirm' => $adminPw . '!'], 'match'],
];
foreach ($refusals as $name => [$post, $topic]) {
    $db = signin_db();
    $error = mp_setup_create_admin($db, MP_SINGLE_TENANT_ID, $post + ['full_name' => 'Pat Admin']);
    t("$name is refused with a message about it, and no account is created",
        is_string($error) && stripos($error, $topic) !== false && user_count($db, 1) === 0);
}

/* ── D. A taken email is a message, not a crash; other database failures still surface. ─────── */
$db = signin_db();
add_user($db, 2, 'drill-admin', 'taken@example.com');
$error = null;
$threw = throws_pdo(static function () use ($db, $adminPw, &$error): void {
    $error = mp_setup_create_admin($db, MP_SINGLE_TENANT_ID,
        ['email' => 'Taken@Example.com', 'password' => $adminPw, 'password_confirm' => $adminPw]);
});
t('D1: setup with an email another MSP already uses says so instead of failing',
    !$threw && is_string($error) && stripos($error, 'already') !== false && user_count($db, 1) === 0);
$broken = signin_db(false);
t('D2: a setup write that fails for another reason is not passed off as a taken email',
    throws_pdo(static fn() => mp_setup_create_admin($broken, MP_SINGLE_TENANT_ID,
        ['email' => 'pat@example.com', 'password' => $adminPw, 'password_confirm' => $adminPw])));

/* ── E. Users page, Add a user: a valid sign-in email is required (MP-18). ──────────────────── */
$db = signin_db();
$form = ['username' => 'jsmith', 'full_name' => 'Jane Smith', 'role' => 'tech', 'password' => $techPw];
$result = mp_user_create($db, 1, $form + ['email' => '']);
t('E1: Add refuses a user with no email, who could never sign in',
    $result['ok'] === false && stripos($result['error'] ?? '', 'email') !== false && user_count($db, 1) === 0);
$result = mp_user_create($db, 1, $form + ['email' => 'jsmith']);
t('E2: Add refuses an email that is not an address',
    $result['ok'] === false && stripos($result['error'] ?? '', 'email') !== false && user_count($db, 1) === 0);
$result = mp_user_create($db, 1, ['username' => 'j smith'] + $form + ['email' => 'jsmith@example.com']);
t('E3: Add still refuses a username outside letters, numbers, . _ -',
    $result['ok'] === false && stripos($result['error'] ?? '', 'username') !== false && user_count($db, 1) === 0);
$result = mp_user_create($db, 1, ['password' => $shortPw] + $form + ['email' => 'jsmith@example.com']);
t('E4: Add still refuses a password under 10 characters',
    $result['ok'] === false && stripos($result['error'] ?? '', '10') !== false && user_count($db, 1) === 0);

$result = mp_user_create($db, 1, $form + ['email' => ' Jane.Smith@Example.COM ']);
$jane = $db->query("SELECT * FROM users WHERE username = 'jsmith'")->fetch() ?: [];
t('E5: Add stores the user in the admin\'s tenant with the email normalised, and says which email it is',
    $result['ok'] === true
    && ($result['email'] ?? null) === 'jane.smith@example.com'
    && ($jane['email'] ?? null) === 'jane.smith@example.com'
    && (int)($jane['tenant_id'] ?? 0) === 1
    && ($jane['role'] ?? null) === 'tech'
    && ($jane['full_name'] ?? null) === 'Jane Smith');
t('E6: the added user signs in with that email',
    isset($jane['id']) && signs_in_as($db, 'Jane.Smith@example.com', $techPw) === (int)$jane['id']);

add_user($db, 2, 'drill-tech', 'drill.tech@example.com');
$threw = throws_pdo(static function () use ($db, $form, &$result): void {
    $result = mp_user_create($db, 1, ['username' => 'dtech'] + $form + ['email' => 'Drill.Tech@example.com']);
});
t('E7: Add refuses an email already in use (here by another MSP) with a message, not a crash',
    !$threw && $result['ok'] === false && stripos($result['error'] ?? '', 'in use') !== false && user_count($db, 1) === 1);
$broken = signin_db(false);
t('E8: an Add that fails for another reason is not passed off as "already in use"',
    throws_pdo(static fn() => mp_user_create($broken, 1, $form + ['email' => 'jsmith@example.com'])));

/* ── F. Users page, sign-in email column: blank is NULL, duplicates are a message (MP-18). ──── */
$db = signin_db();
$a = add_user($db, 1, 'alex', 'alex@example.com', $techPw);
$b = add_user($db, 1, 'blair', 'blair@example.com');
$c = add_user($db, 1, 'casey', 'casey@example.com');
$clearA = mp_user_set_email($db, 1, $a, '');
$clearB = mp_user_set_email($db, 1, $b, '   ');
t('F1: clearing two users\' emails stores NULL for both, which the unique index allows',
    $clearA['ok'] === true && $clearB['ok'] === true
    && stored_email($db, $a) === null && stored_email($db, $b) === null);
$threw = throws_pdo(static function () use ($db, $b, &$result): void {
    $result = mp_user_set_email($db, 1, $b, 'Casey@Example.com');
});
t('F2: an email another account uses is refused with a message, and nothing changes',
    !$threw && $result['ok'] === false && stripos($result['error'] ?? '', 'already') !== false
    && stored_email($db, $b) === null && stored_email($db, $c) === 'casey@example.com');
$result = mp_user_set_email($db, 1, $a, ' Alex.New@Example.COM ');
t('F3: a saved email is normalised, and the user signs in with it',
    $result['ok'] === true && stored_email($db, $a) === 'alex.new@example.com'
    && signs_in_as($db, 'Alex.New@Example.COM', $techPw) === $a);
$result = mp_user_set_email($db, 1, $c, 'not-an-address');
t('F4: an invalid email is refused and the saved one stays',
    $result['ok'] === false && stripos($result['error'] ?? '', 'valid') !== false
    && stored_email($db, $c) === 'casey@example.com');
$result = mp_user_set_email($db, 1, $c, ['casey2@example.com']);
t('F5: a non-text submission (email[]=…) is refused, not read as "clear the email"',
    $result['ok'] === false && stripos($result['error'] ?? '', 'valid') !== false
    && stored_email($db, $c) === 'casey@example.com');
$broken = signin_db(false);
t('F6: an email save that fails for another reason is not passed off as "already used"',
    throws_pdo(static fn() => mp_user_set_email($broken, 1, 1, 'alex@example.com')));

/* ── G. The pages are wired to the helpers and show the fields they need. ───────────────────── */
/** Every <input> named $name in a page's source, as attribute maps (PHP blocks blanked first). */
function inputs_named(string $source, string $name): array
{
    $html = preg_replace('/<\?(?:php|=)?.*?\?>/s', 'PHP', $source) ?? '';
    preg_match_all('/<input\b[^>]*>/i', $html, $tags);
    $found = [];
    foreach ($tags[0] as $tag) {
        preg_match_all('/([a-z][a-z0-9-]*)(?:="([^"]*)")?/i', substr($tag, 6), $pairs, PREG_SET_ORDER);
        $attrs = [];
        foreach ($pairs as $pair) $attrs[strtolower($pair[1])] = $pair[2] ?? '';
        if (($attrs['name'] ?? null) === $name) $found[] = $attrs;
    }
    return $found;
}

$setup = file_get_contents(__DIR__ . '/../public/setup.php') ?: '';
$login = file_get_contents(__DIR__ . '/../public/login.php') ?: '';
$users = file_get_contents(__DIR__ . '/../public/users.php') ?: '';

$setupEmail = inputs_named($setup, 'email');
$setupConfirm = inputs_named($setup, 'password_confirm');
t('G1: setup creates the admin through mp_setup_create_admin() in the house tenant',
    str_contains($setup, 'mp_setup_create_admin(db(), MP_SINGLE_TENANT_ID, $_POST)'));
t('G2: setup asks for a required email address and a required password confirmation',
    count($setupEmail) === 1 && ($setupEmail[0]['type'] ?? '') === 'email' && isset($setupEmail[0]['required'])
    && count($setupConfirm) === 1 && ($setupConfirm[0]['type'] ?? '') === 'password' && isset($setupConfirm[0]['required']));
t('G3: setup sends the admin to sign-in with the notice login.php shows',
    str_contains($setup, "header('Location: login.php?setup=done')")
    && str_contains($login, "(\$_GET['setup'] ?? '') === 'done'"));

// The Add form's own inputs: it sits below the user list, whose per-row email forms come first on the page.
$usersAddForm = substr($users, (int)strpos($users, 'name="action" value="add"'));
$usersAddForm = substr($usersAddForm, 0, (int)strpos($usersAddForm, '</form>'));
$usersEmail = inputs_named($usersAddForm, 'email');
t('G4: the Users page adds through mp_user_create() and saves emails through mp_user_set_email()',
    str_contains($users, 'mp_user_create(db(), tenant_require(), $_POST)')
    && str_contains($users, 'mp_user_set_email(db(), tenant_require(), $id, $_POST[\'email\'] ?? \'\')'));
t('G5: the Add a user form requires a sign-in email',
    $usersEmail !== [] && ($usersEmail[0]['type'] ?? '') === 'email' && isset($usersEmail[0]['required']));

unset($GLOBALS['__MP_AUTH_TEST_PDO'], $GLOBALS['__MP_AUTH_TEST_AUDIT']);

echo "\n";
if ($FAIL > 0) { echo "USER SIGN-IN EMAIL TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "USER SIGN-IN EMAIL TESTS PASSED: all $PASS checks passed.\n";
