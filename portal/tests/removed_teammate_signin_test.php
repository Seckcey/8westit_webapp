<?php
/**
 * A removed teammate stays removed (Frankie, 2026-11-11). CLI only and HERMETIC.
 *
 *   php portal/tests/removed_teammate_signin_test.php
 *
 * Runs the REAL sign-in: lib/auth.php's suite_sso_attempt() and current_user(), the real tenancy seam
 * and the real removal helpers in lib/user_accounts.php. The only stand-in is the database: a copy of
 * portal/lib is made in a temporary folder with db() pointed at a SQLite file, and a throwaway config
 * beside it. Each step runs in its own PHP process, as each request does, and the file carries the
 * state from one step to the next. Nothing connects to MySQL, 8 West ID or the network; the signed
 * tokens and the authorization feed are made here with a key that exists only in this run. Mail is a
 * stand-in too: it is written to a file in the temporary folder instead of being sent.
 *
 * On Windows only, one more stand-in: the feed's private cache checks POSIX file ownership, which
 * Windows does not have, so there the copy's cache class is a plain file store. On Linux (CI) the
 * real cache class runs.
 *
 * What it proves:
 *   - 8 West ID sign-in makes an account for a person it has not seen (so the harness runs the whole
 *     path, and so does the hole this closes);
 *   - after Delete on the Team page that person's open session ends, their next 8 West ID sign-in is
 *     refused as user_removed before anything is written, and no new account is made for them;
 *   - removal is suite-wide: the same person is refused in every other workspace too;
 *   - a removed row is never tied to an identity that arrives with its address or username, so putting
 *     it back gives the account to nobody else;
 *   - an address that another account already holds (a removed one included, in any workspace) is a
 *     refusal at sign-in and at an address sync, never a database error;
 *   - a changed address does not get them back in, and neither does an account that was only ever
 *     known by its address;
 *   - password sign-in and password reset refuse them too, and an old reset link stops working;
 *   - they cannot be added again beside their removed row, whatever the letters' case of the address;
 *   - "Put back on the team" is the one way back, and it leaves them switched off until Enable;
 *   - an erased row (what Delete did before) lets the person straight back in, which is why the row
 *     is kept;
 *   - Enrollment keys refuses a technician exactly as another administrator-only page does, and the
 *     search list offers it to administrators only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}
function rm_tree(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        is_dir($path) && !is_link($path) ? rm_tree($path) : @unlink($path);
    }
    @rmdir($dir);
}
function copy_tree(string $from, string $to): void
{
    mkdir($to, 0700, true);
    foreach (scandir($from) ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        is_dir("$from/$item") ? copy_tree("$from/$item", "$to/$item") : copy("$from/$item", "$to/$item");
    }
}

$portal = dirname(__DIR__);
$root = sys_get_temp_dir() . '/mp-removed-teammate-' . bin2hex(random_bytes(8));
register_shutdown_function(static fn() => rm_tree($root));
copy_tree($portal . '/lib', $root . '/lib');
mkdir($root . '/config', 0700); mkdir($root . '/public', 0700); mkdir($root . '/sessions', 0700);
foreach (['enroll-keys.php', 'users.php', 'palette_data.php', 'password_reset.php'] as $page) copy("$portal/public/$page", "$root/public/$page");

// Mail leaves the building in production. Here every message is written to a file instead.
file_put_contents($root . '/lib/mailer.php', <<<'PHP'
<?php
declare(strict_types=1);
function mailer_send(array $to, string $subject, string $body, ?string &$err = null): bool
{
    file_put_contents(APP_ROOT . '/mail.log', json_encode(['to' => $to, 'subject' => $subject, 'body' => $body]) . "\n", FILE_APPEND);
    return true;
}
PHP);

// db() → the SQLite file. Everything else in bootstrap.php is the real code.
$bootstrap = (string)file_get_contents($root . '/lib/bootstrap.php');
if (preg_match('/function db\(\): PDO\s*\{/', $bootstrap) !== 1) { fwrite(STDERR, "lib/bootstrap.php no longer defines db() as expected\n"); exit(2); }
file_put_contents($root . '/lib/bootstrap.php', preg_replace('/function db\(\): PDO\s*\{/', "function mp_test_unused_mysql_db(): PDO\n{", $bootstrap, 1) . <<<'PHP'

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . APP_ROOT . '/test.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->sqliteCreateFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'));
    }
    return $pdo;
}
PHP);

if (!function_exists('posix_geteuid')) {
    // Windows cannot satisfy the cache's owner-only checks (lib/private_file_cache.php), so every 8 West ID
    // sign-in would stop at "feed invalid" before reaching what this test is about.
    file_put_contents($root . '/lib/private_file_cache.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace EightWest\Id\Security;
final class PrivateFileCache
{
    public static function directory(string $path): ?array { return is_dir(dirname($path)) ? ['path' => dirname($path)] : null; }
    public static function read(string $path, int $maximumBytes): ?string
    {
        $body = is_file($path) ? file_get_contents($path) : false;
        return is_string($body) && strlen($body) <= $maximumBytes ? $body : null;
    }
    public static function write(string $path, string $body, int $maximumBytes): bool
    {
        return strlen($body) <= $maximumBytes && file_put_contents($path, $body, LOCK_EX) === strlen($body);
    }
    public static function lock(string $path): mixed { $handle = fopen($path, 'c'); return is_resource($handle) ? $handle : null; }
}
PHP);
}

$secret = bin2hex(random_bytes(32));
$appSecret = bin2hex(random_bytes(32));
$localPassword = 'local-' . bin2hex(random_bytes(8));   // made for this run; it signs in nowhere else
$issuer = 'https://id.example.test';
// The feed's cache lives in a folder only this user can open, as the real one must.
mkdir($root . '/private', 0700);
file_put_contents($root . '/config/config.php', '<?php return ' . var_export([
    'db' => ['host' => '127.0.0.1', 'name' => 'unused', 'user' => 'unused', 'pass' => 'unused', 'charset' => 'utf8mb4'],   // never connected
    'base_url' => 'https://milepost.example.test', 'force_https' => false,
    'app_secret' => $appSecret, 'service_secret' => bin2hex(random_bytes(32)),
    'tenancy' => ['mode' => 'pool'],
    'suite_sso' => ['enabled' => true, 'cookie_name' => 'ewid_test', 'sso_secret' => $secret, 'authorization_feed_secret' => $secret,
        'issuer' => $issuer, 'mfa_policy_mode' => 'off', 'revocation_cache_path' => $root . '/private/revocations.json'],
], true) . ";\n");

$db = new PDO('sqlite:' . $root . '/test.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("
CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT NOT NULL, name TEXT NOT NULL, status TEXT NOT NULL);
CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, username TEXT NOT NULL, password_hash TEXT NOT NULL,
    full_name TEXT NOT NULL DEFAULT '', role TEXT NOT NULL, email TEXT COLLATE NOCASE, suite_subject TEXT, is_active INTEGER NOT NULL DEFAULT 1,
    last_login_at TEXT, removed_at TEXT, westy_permission TEXT);
-- Production's rules: an address is unique across every workspace, a username within one, and letters'
-- case does not matter (MySQL's utf8mb4 default collation; NOCASE stands for it here).
CREATE UNIQUE INDEX uniq_users_email ON users (email);
CREATE UNIQUE INDEX uq_users_tenant_username ON users (tenant_id, username COLLATE NOCASE);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, ip TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT);
CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, hostname TEXT, display_name TEXT, last_user TEXT, last_seen_at TEXT, heartbeat_secs INTEGER, is_archived INTEGER DEFAULT 0);
INSERT INTO tenants VALUES (1, '8west', 'Example House', 'active'), (2, 'example-msp', 'Example MSP', 'active'), (3, 'other-msp', 'Other MSP', 'active');
INSERT INTO users (id, tenant_id, username, password_hash, full_name, role, email, suite_subject) VALUES
    (1, 2, 'boss', 'x', 'Avery Example', 'admin', 'avery@example-msp.example.test', 't2u1'),
    (20, 1, 'house-admin', 'x', 'Sam Example', 'admin', 'sam@example.test', NULL),
    (21, 1, 'house-tech', 'x', 'Jordan Example', 'tech', 'jordan@example.test', NULL);
");
// A house technician who signs in with a password (only the house workspace can).
$db->prepare("INSERT INTO users (id, tenant_id, username, password_hash, full_name, role, email) VALUES (22, 1, 'casey', ?, 'Casey Example', 'tech', 'casey@example.test')")
   ->execute([password_hash($localPassword, PASSWORD_DEFAULT)]);

file_put_contents($root . '/step.php', <<<'PHP'
<?php
/** One request. Reads its instructions from argv, runs the real code, prints one JSON line. */
declare(strict_types=1);
ob_start();
define('MP_AUTH_HERMETIC_TEST', true);
$in = json_decode(base64_decode($argv[1]), true, 32, JSON_THROW_ON_ERROR);
ini_set('session.save_path', __DIR__ . '/sessions');
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/user_accounts.php';
$_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['REMOTE_ADDR'] = '198.51.100.7';

// The authorization feed 8 West ID publishes, signed with this run's key: it lists the person as allowed.
$GLOBALS['__MP_AUTH_TEST_REVOCATION_FETCH'] = static function (string $url) use ($in): array {
    $body = json_encode(['generated_at' => gmdate('c'), 'count' => 0, 'revoked' => [], 'authorization_count' => 1,
        'authorizations' => [['sub' => $in['claims']['sub'] ?? 'nobody', 'session_version' => '7.11']]], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return ['status' => 200, 'body' => $body, 'headers' => ['HTTP/1.1 200 OK', 'X-Suite-Signature: ' . hash_hmac('sha256', $body, $in['secret'])]];
};
@unlink(__DIR__ . '/private/revocations.json');
if (isset($in['claims'])) {
    $b64 = static fn(string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])); $body = $b64(json_encode($in['claims']));
    $_COOKIE['ewid_test'] = "$head.$body." . $b64(hash_hmac('sha256', "$head.$body", $in['secret'], true));
}
$out = ['step' => $in['step']];
$auditBefore = (int)db()->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
register_shutdown_function(static function () use (&$out, $auditBefore): void {
    $page = (string)ob_get_clean();
    $out['status'] = http_response_code() ?: 200;
    $out['page'] = $page;
    $out['audit'] = db()->query('SELECT action, detail FROM audit_log WHERE id > ' . $auditBefore . ' ORDER BY id')->fetchAll();
    $out['users'] = db()->query('SELECT id, tenant_id, username, email, suite_subject, is_active, removed_at, role, password_hash FROM users ORDER BY id')->fetchAll();
    $out['mail'] = is_file(__DIR__ . '/mail.log') ? count(file(__DIR__ . '/mail.log')) : 0;
    echo json_encode($out, JSON_THROW_ON_ERROR);
});

switch ($in['step']) {
    case 'signin':     // a person arrives from 8 West ID with a verified token
        $out['admitted'] = suite_sso_attempt();
        $out['uid'] = $_SESSION['uid'] ?? null;
        $out['session'] = $_SESSION ?? [];
        break;
    case 'request':    // a later request on the session that sign-in made
        session_start_secure();
        $_SESSION = $in['session'];
        $user = current_user();
        $out['signed_in_as'] = $user === null ? null : (int)$user['id'];
        break;
    case 'remove':     // what the Team page's Delete does
        $out['result'] = mp_user_remove(db(), (int)$in['tenant'], (int)$in['id'], gmdate('Y-m-d H:i:s'));
        break;
    case 'restore':    // what "Put back on the team" does
        $out['result'] = mp_user_restore(db(), (int)$in['tenant'], (int)$in['id']);
        break;
    case 'set_email':  // the Team page's email box for one person
        $out['result'] = mp_user_set_email(db(), (int)$in['tenant'], (int)$in['id'], $in['email']);
        break;
    case 'password':   // a person types their address and password on the sign-in page
        $out['signed_in'] = login_attempt((string)$in['email'], (string)$in['password']) !== null;
        break;
    case 'add':        // the Team page's backup "add a person" form
        $out['result'] = mp_user_removed_holds(db(), (int)$in['tenant'], $in['post']['email'] ?? null, (string)($in['post']['username'] ?? ''))
            ? ['ok' => false, 'error' => 'removed'] : mp_user_create(db(), (int)$in['tenant'], $in['post']);
        break;
    case 'public':     // a signed-out person opens a public page (password reset)
        session_start_secure();
        $_SESSION = ['csrf' => 'step-csrf'];
        $_GET = $in['get'] ?? []; $_POST = isset($in['post']) ? $in['post'] + ['csrf' => 'step-csrf'] : [];
        $_SERVER['REQUEST_METHOD'] = isset($in['post']) ? 'POST' : 'GET';
        require __DIR__ . '/public/' . $in['page'];
        break;
    case 'page':       // a signed-in person of the house workspace opens a page
        session_start_secure();
        $_SESSION = ['uid' => (int)$in['uid'], 'auth_origin' => 'local'];
        require __DIR__ . '/public/' . $in['page'];
        break;
}
PHP);

$step = static function (array $in) use ($root, $secret): array {
    $arg = base64_encode(json_encode($in + ['secret' => $secret], JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/step.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    $decoded = json_decode((string)$out, true);
    if (!is_array($decoded)) throw new RuntimeException("step {$in['step']} failed: $err $out");
    return $decoded;
};
$claims = static fn(string $subject, string $email, string $role = 'msp_tech'): array => [
    'iss' => $issuer, 'sub' => $subject, 'email' => $email, 'name' => 'Tess Example', 'exp' => time() + 900, 'iat' => time(), 'auth_time' => time(),
    'amr' => ['passkey'], '8west:products' => ['milepost'], '8west:tenant' => 'example-msp', '8west:role' => $role, '8west:session_version' => '7.11',
];
$userBy = static function (array $users, string $key, string $value): ?array {
    foreach ($users as $u) if ((string)($u[$key] ?? '') === $value) return $u;
    return null;
};
$denied = static fn(array $r, string $reason): bool => count(array_filter($r['audit'],
    static fn(array $a): bool => $a['action'] === 'sso_deny' && str_contains((string)$a['detail'], 'reason=' . $reason))) === 1;

// ── 1. A technician 8 West ID has, and Milepost has not seen: sign-in makes their account ───────────
$tess = $claims('t2u7', 'tess@example-msp.example.test');
$r = $step(['step' => 'signin', 'claims' => $tess]);
$row = $userBy($r['users'], 'suite_subject', 't2u7');
t('1a: a first 8 West ID sign-in is admitted and makes the account', $r['admitted'] === true && $row !== null
    && (int)$row['tenant_id'] === 2 && (int)$row['is_active'] === 1 && $row['role'] === 'tech' && $r['uid'] === (int)$row['id']);
$tessId = (int)$row['id'];
$tessSession = $r['session'];
$peopleBefore = count($r['users']);
$r = $step(['step' => 'request', 'claims' => $tess, 'session' => $tessSession]);
t('1b: their session is good on the next request', $r['signed_in_as'] === $tessId);

// ── 2. An administrator removes them on the Team page ──────────────────────────────────────────────
$r = $step(['step' => 'remove', 'tenant' => 2, 'id' => $tessId]);
$row = $userBy($r['users'], 'suite_subject', 't2u7');
t('2a: removal keeps the row, switched off and stamped', $r['result'] === ['ok' => true, 'changed' => true]
    && count($r['users']) === $peopleBefore && (int)$row['is_active'] === 0 && !empty($row['removed_at']));
$r = $step(['step' => 'request', 'claims' => $tess, 'session' => $tessSession]);
t('2b: their open session ends at their next request', $r['signed_in_as'] === null);

// ── 3. They sign in through 8 West ID again: refused, and no account is made ────────────────────────
$r = $step(['step' => 'signin', 'claims' => $tess]);
t('3a: a removed person\'s 8 West ID sign-in is refused', $r['admitted'] === false && $r['uid'] === null);
t('3b: the refusal is recorded as user_removed', $denied($r, 'user_removed'));
t('3c: no new account is made for them', count($r['users']) === $peopleBefore
    && count(array_filter($r['users'], static fn(array $u): bool => (int)$u['is_active'] === 1 && (int)$u['tenant_id'] === 2)) === 1);
$row = $userBy($r['users'], 'suite_subject', 't2u7');
t('3d: their row is still switched off and stamped', (int)$row['is_active'] === 0 && !empty($row['removed_at']));

$r = $step(['step' => 'signin', 'claims' => $claims('t2u7', 'tess.new-name@example-msp.example.test')]);
t('3e: a changed address in 8 West ID does not get them back in', $r['admitted'] === false && $denied($r, 'user_removed') && count($r['users']) === $peopleBefore);
$row = $userBy($r['users'], 'suite_subject', 't2u7');
t('3e2: and nothing is written to the removed row: not even the new address',
    $row['email'] === 'tess@example-msp.example.test' && (int)$row['is_active'] === 0 && !empty($row['removed_at']));
$r = $step(['step' => 'signin', 'claims' => $claims('t2u7', 'tess.new-name@example-msp.example.test', 'msp_owner')]);
t('3f: a higher role in 8 West ID does not get them back in, and is not applied', $r['admitted'] === false
    && $userBy($r['users'], 'suite_subject', 't2u7')['role'] === 'tech');
$r = $step(['step' => 'remove', 'tenant' => 2, 'id' => $tessId]);
t('3g: removing them again changes nothing', $r['result'] === ['ok' => true, 'changed' => false]);
$r = $step(['step' => 'remove', 'tenant' => 1, 'id' => 1]);
t('3h: a person cannot be removed through another workspace', $r['result']['changed'] === false && (int)$userBy($r['users'], 'username', 'boss')['is_active'] === 1);

// ── 3i. Removal is suite-wide: invited to another workspace, the same person is refused there too ───
$elsewhere = $claims('t2u7', 'tess.new-name@example-msp.example.test');
$elsewhere['8west:tenant'] = 'other-msp';
$r = $step(['step' => 'signin', 'claims' => $elsewhere]);
t('3i: the removed person, invited to another workspace in 8 West ID, is refused there as well, with no error and no account',
    $r['admitted'] === false && $r['uid'] === null && $denied($r, 'tenant_mismatch') && count($r['users']) === $peopleBefore
    && count(array_filter($r['users'], static fn(array $u): bool => (int)$u['tenant_id'] === 3)) === 0);
t('3j: their kept row is exactly as it was', (int)$userBy($r['users'], 'suite_subject', 't2u7')['tenant_id'] === 2 && !empty($userBy($r['users'], 'suite_subject', 't2u7')['removed_at']));

// ── 4. A person Milepost knew only by address (never signed in through 8 West ID), then removed ─────
$db->exec("INSERT INTO users (id, tenant_id, username, password_hash, full_name, role, email, suite_subject, is_active, removed_at)
           VALUES (40, 2, 'pat', 'x', 'Pat Example', 'tech', 'Pat@Example-MSP.example.test', NULL, 0, '2026-11-10 09:00:00')");
$peopleBefore++;
$r = $step(['step' => 'signin', 'claims' => $claims('t2u8', 'pat@example-msp.example.test')]);
$pat = $userBy($r['users'], 'username', 'pat');
t('4a: they are refused at their first 8 West ID sign-in (their address stored with capitals, sent without), and no second account is made',
    $r['admitted'] === false && $denied($r, 'user_removed') && count($r['users']) === $peopleBefore);
t('4b: and the arriving identity is NOT tied to the removed row: it is handed to nobody', $pat['suite_subject'] === null && (int)$pat['is_active'] === 0 && !empty($pat['removed_at']));
$r = $step(['step' => 'signin', 'claims' => $claims('t2u9', 'PAT@example-msp.example.test')]);
t('4c: a second, different identity with that address is refused the same way, and still nothing is tied', $r['admitted'] === false && $denied($r, 'user_removed')
    && $userBy($r['users'], 'username', 'pat')['suite_subject'] === null && count($r['users']) === $peopleBefore);
$r = $step(['step' => 'restore', 'tenant' => 2, 'id' => 40]);
t('4d: put back, the row has the identity it was removed with (none), not one that knocked while it was removed',
    $r['result']['changed'] === true && $userBy($r['users'], 'username', 'pat')['suite_subject'] === null && (int)$userBy($r['users'], 'username', 'pat')['is_active'] === 0);
$db->exec("UPDATE users SET removed_at = '2026-11-10 09:00:00' WHERE id = 40");   // removed again for the checks below

// ── 5. The one way back: put back on the team, then Enable ─────────────────────────────────────────
$r = $step(['step' => 'restore', 'tenant' => 1, 'id' => $tessId]);
t('5a: another workspace cannot put them back', $r['result']['changed'] === false && !empty($userBy($r['users'], 'suite_subject', 't2u7')['removed_at']));
$r = $step(['step' => 'restore', 'tenant' => 2, 'id' => $tessId]);
$row = $userBy($r['users'], 'suite_subject', 't2u7');
t('5b: Put back on the team clears the stamp and leaves the account switched off', $r['result'] === ['ok' => true, 'changed' => true]
    && (int)$row['is_active'] === 0 && empty($row['removed_at']));
t('5b2: they come back with the same 8 West ID identity they were removed with', $row['suite_subject'] === 't2u7' && (int)$row['id'] === $tessId);
$r = $step(['step' => 'signin', 'claims' => $claims('t2u7', 'tess.new-name@example-msp.example.test')]);
t('5c: so being put back does not by itself let them sign in', $r['admitted'] === false && $denied($r, 'user_inactive'));
$db->exec('UPDATE users SET is_active = 1 WHERE id = ' . $tessId . ' AND tenant_id = 2');   // what Enable on the Team page does
$r = $step(['step' => 'signin', 'claims' => $claims('t2u7', 'tess.new-name@example-msp.example.test')]);
t('5d: after Enable they sign in through 8 West ID again, as the same account', $r['admitted'] === true && $r['uid'] === $tessId && count($r['users']) === $peopleBefore);

// ── 6. Why the row is kept: an erased row lets the person straight back in ──────────────────────────
$db->exec('DELETE FROM users WHERE id = ' . $tessId);
$r = $step(['step' => 'signin', 'claims' => $tess]);
t('6: with the row erased (what Delete used to do) the next sign-in makes them a new account',
    $r['admitted'] === true && $r['uid'] !== null && $r['uid'] !== $tessId && $userBy($r['users'], 'suite_subject', 't2u7') !== null);

// ── 7. An ordinary disabled account is still refused as before, under its own reason ────────────────
$db->exec("UPDATE users SET is_active = 0 WHERE suite_subject = 't2u7'");
$r = $step(['step' => 'signin', 'claims' => $tess]);
t('7: a disabled (not removed) account is refused as user_inactive, unchanged', $r['admitted'] === false && $denied($r, 'user_inactive'));

// ── 11. An address somebody else holds is a refusal, never a database error ─────────────────────────
// (A step that ends in an error does not return at all: every check below also proves there was none.)
$db->exec("INSERT INTO users (id, tenant_id, username, password_hash, full_name, role, email, suite_subject, is_active, removed_at) VALUES
    (50, 2, 'reused-old', 'x', 'Removed With Identity', 'tech', 'reused@example-msp.example.test', 't2u50', 0, '2026-11-10 09:00:00'),
    (51, 2, 'robin', 'x', 'Removed Robin', 'tech', 'robin.old@example-msp.example.test', NULL, 0, '2026-11-10 09:00:00')");
$before = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$count = static fn(array $r): int => count($r['users']);

// a new hire was given a removed person's old address (the removed row has its own identity)
$r = $step(['step' => 'signin', 'claims' => $claims('t2u60', 'reused@example-msp.example.test')]);
t('11a: a different person arriving with a removed person\'s address is refused, with no error and no account',
    $r['admitted'] === false && $r['uid'] === null && $denied($r, 'account_conflict') && $count($r) === $before);
t('11b: the removed row is untouched and keeps its own identity', $userBy($r['users'], 'username', 'reused-old')['suite_subject'] === 't2u50'
    && !empty($userBy($r['users'], 'username', 'reused-old')['removed_at']));

// the same address arrives in ANOTHER workspace (the removed person, or anyone, invited there)
$other = $claims('t3u61', 'casey@example.test'); $other['8west:tenant'] = 'other-msp';
$r = $step(['step' => 'signin', 'claims' => $other]);
t('11c: a removed person\'s address arriving in another workspace is refused there, with no error and no account',
    $r['admitted'] === false && $denied($r, 'account_conflict') && $count($r) === $before
    && count(array_filter($r['users'], static fn(array $u): bool => (int)$u['tenant_id'] === 3)) === 0);
$r = $step(['step' => 'signin', 'claims' => $claims('t2u62', 'CASEY@Example.test')]);
t('11d: and in other letters\' case, in yet another workspace', $r['admitted'] === false && $denied($r, 'account_conflict') && $count($r) === $before);

// a sync: an active person's address in 8 West ID becomes one a removed row holds
$boss = $claims('t2u1', 'reused@example-msp.example.test', 'msp_owner');
$r = $step(['step' => 'signin', 'claims' => $boss]);
t('11e: an active person whose address changes to a removed person\'s is refused cleanly, and their own row keeps its address',
    $r['admitted'] === false && $denied($r, 'account_conflict') && $userBy($r['users'], 'username', 'boss')['email'] === 'avery@example-msp.example.test');
$r = $step(['step' => 'signin', 'claims' => $claims('t2u1', 'avery@example-msp.example.test', 'msp_owner')]);
t('11f: with their own address they sign in as before', $r['admitted'] === true && $r['uid'] === 1);

// matched only by a username: the removed row is not a candidate, and is handed to nobody
$r = $step(['step' => 'signin', 'claims' => $claims('t2u63', 'robin@example-msp.example.test')]);
$robinOld = $userBy($r['users'], 'username', 'robin');
t('11g: a removed row that only shares a username is not tied to the newcomer', $robinOld['suite_subject'] === null && !empty($robinOld['removed_at'])
    && $robinOld['email'] === 'robin.old@example-msp.example.test');
t('11h: the newcomer, a different address, gets an account of their own', $r['admitted'] === true && $r['uid'] !== 51
    && $userBy($r['users'], 'suite_subject', 't2u63') !== null && (int)$userBy($r['users'], 'suite_subject', 't2u63')['id'] !== 51);

// the same rule for two accounts where nobody was removed (this used to end in an error as well)
$clash = $claims('t3u64', 'sam@example.test'); $clash['8west:tenant'] = 'other-msp';
$r = $step(['step' => 'signin', 'claims' => $clash]);
t('11i: an address held by an ordinary account in another workspace is refused cleanly too', $r['admitted'] === false && $denied($r, 'account_conflict'));

// Known limit, stated: a person Milepost knew only by an address, removed, who then arrives with a
// different address and a different username, is a new person to Milepost.
$r = $step(['step' => 'signin', 'claims' => $claims('t2u8', 'somebody.new@example-msp.example.test')]);
t('11j: (limit) a removed row with no identity cannot recognise its person under a new address', $r['admitted'] === true
    && $userBy($r['users'], 'username', 'pat')['suite_subject'] === null && !empty($userBy($r['users'], 'username', 'pat')['removed_at']));

// ── 13. A removed person on an old account with no address and no identity is not made a new one ───
$db->exec("INSERT INTO users (id, tenant_id, username, password_hash, full_name, role, email, suite_subject, is_active, removed_at) VALUES
    (152, 2, 'sky', 'x', 'Removed Sky', 'admin', NULL, NULL, 0, '2026-11-10 09:00:00')");
$before = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$r = $step(['step' => 'signin', 'claims' => $claims('t2u70', 'sky@example-msp.example.test', 'msp_owner')]);
$sky = $userBy($r['users'], 'username', 'sky');
t('13a: they are refused as removed, known by nothing but the username', $r['admitted'] === false && $r['uid'] === null && $denied($r, 'user_removed'));
t('13b: no fresh account is made under the next free name, and none with the token\'s role', $count($r) === $before
    && $userBy($r['users'], 'username', 'sky2') === null && $userBy($r['users'], 'suite_subject', 't2u70') === null);
t('13c: their removed row is untouched', $sky['suite_subject'] === null && $sky['email'] === null && !empty($sky['removed_at']) && (int)$sky['is_active'] === 0);
$r = $step(['step' => 'signin', 'claims' => $claims('t2u70', 'SKY@Example-MSP.example.test')]);
t('13d: the same in other letters\' case', $r['admitted'] === false && $denied($r, 'user_removed') && $count($r) === $before);

// ── 14. A refused claim leaves the row exactly as it was ───────────────────────────────────────────
// "lee" is an old account nobody removed, with no 8 West ID identity yet. Someone arrives whose username
// matches it but whose address already belongs to an account in another workspace.
$db->exec("INSERT INTO users (id, tenant_id, username, password_hash, full_name, role, email, suite_subject, is_active) VALUES
    (1153, 2, 'lee', 'x', 'Old Lee', 'tech', 'lee.old@example-msp.example.test', NULL, 1),
    (1154, 1, 'lee-house', 'x', 'House Lee', 'tech', 'lee@example-msp.example.test', NULL, 1),
    (1155, 2, 'kim', 'x', 'Old Kim', 'tech', 'kim.old@example-msp.example.test', NULL, 1)");
$before = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
$r = $step(['step' => 'signin', 'claims' => $claims('t2u71', 'lee@example-msp.example.test')]);
$lee = $userBy($r['users'], 'username', 'lee');
t('14a: the sign-in is refused, with no error and no account', $r['admitted'] === false && $denied($r, 'account_conflict') && $count($r) === $before);
t('14b: and the identity is NOT tied to the row it tried to claim: nothing about that row changed',
    $lee['suite_subject'] === null && $lee['email'] === 'lee.old@example-msp.example.test' && (int)$lee['is_active'] === 1);
t('14c: the other account is untouched too', $userBy($r['users'], 'username', 'lee-house')['suite_subject'] === null
    && $userBy($r['users'], 'username', 'lee-house')['email'] === 'lee@example-msp.example.test');
$r = $step(['step' => 'signin', 'claims' => $claims('t2u72', 'lee.old@example-msp.example.test')]);
t('14d: so its real owner can still claim it', $r['admitted'] === true && $r['uid'] === 1153 && $userBy($r['users'], 'username', 'lee')['suite_subject'] === 't2u72');
// A claim that is NOT refused still ties the identity and brings the address in step, together.
$r = $step(['step' => 'signin', 'claims' => $claims('t2u73', 'kim@example-msp.example.test')]);
$kim = $userBy($r['users'], 'username', 'kim');
t('14e: a claim by username with a free address is admitted, and identity and address are both written',
    $r['admitted'] === true && $r['uid'] === 1155 && $kim['suite_subject'] === 't2u73' && $kim['email'] === 'kim@example-msp.example.test' && $count($r) === $before);

// The change to the sign-in code is deliberate and its pin moved with it.
$authSource = (string)file_get_contents($portal . '/lib/auth.php');
t('12: the sign-in function refuses a removed row before any write, and lib/suite_revocation.php is untouched',
    substr_count($authSource, "suite_sso_refuse('user_removed', \$subject)") === 3 && substr_count($authSource, "suite_sso_refuse('account_conflict', \$subject)") === 2
    && str_contains($authSource, "'UPDATE users SET suite_subject = ?, email = ? WHERE id = ? AND tenant_id = ?'")
    && !preg_match('/(WHERE|AND|SET)[^\'\n]*removed_at/', $authSource)
    && !str_contains((string)file_get_contents($portal . '/lib/suite_revocation.php'), 'removed_at'));

// ── 9. Password sign-in and password reset refuse a removed person ─────────────────────────────────
$reset = static function (array $r, string $needle): bool { return str_contains($r['page'], $needle); };
$casey = $userBy($step(['step' => 'request', 'session' => []])['users'], 'username', 'casey');
$r = $step(['step' => 'password', 'email' => 'casey@example.test', 'password' => $localPassword]);
t('9a: before removal their password signs them in', $r['signed_in'] === true);
$exp = time() + 1500;
$link = '22.' . $exp . '.' . hash_hmac('sha256', "pwreset|22|{$exp}|{$casey['password_hash']}", $appSecret);
$r = $step(['step' => 'public', 'page' => 'password_reset.php', 'get' => ['t' => $link]]);
t('9b: and a reset link made for them opens the new-password form', $reset($r, 'name="password2"') && !$reset($r, 'invalid or has expired'));
$r = $step(['step' => 'public', 'page' => 'password_reset.php', 'post' => ['action' => 'request', 'email' => 'casey@example.test']]);
$mailBefore = $r['mail'];
t('9c: and asking for a reset sends them a link', $mailBefore === 1 && count(array_filter($r['audit'], static fn(array $a): bool => $a['action'] === 'pw_reset_request' && $a['detail'] === 'sent')) === 1);

$r = $step(['step' => 'remove', 'tenant' => 1, 'id' => 22]);
t('9d: removed', $r['result']['changed'] === true);
foreach (['casey@example.test' => 'their address', 'Casey@Example.TEST' => 'their address in other letters\' case'] as $address => $how) {
    $r = $step(['step' => 'password', 'email' => $address, 'password' => $localPassword]);
    t("9e: the right password with $how no longer signs them in", $r['signed_in'] === false);
    $r = $step(['step' => 'public', 'page' => 'password_reset.php', 'post' => ['action' => 'request', 'email' => $address]]);
    t("9f: asking for a reset with $how sends nothing, and answers as it does for any unknown address",
        $r['mail'] === $mailBefore && count(array_filter($r['audit'], static fn(array $a): bool => $a['action'] === 'pw_reset_request' && $a['detail'] === 'no-match')) === 1
        && $reset($r, 'If that email belongs to an active Milepost account'));
}
$r = $step(['step' => 'public', 'page' => 'password_reset.php', 'get' => ['t' => $link]]);
t('9g: the reset link made before removal no longer opens the form', $reset($r, 'invalid or has expired') && !$reset($r, 'name="password2"'));
$newPassword = 'changed-' . bin2hex(random_bytes(8));
$r = $step(['step' => 'public', 'page' => 'password_reset.php', 'post' => ['action' => 'perform', 't' => $link, 'password' => $newPassword, 'password2' => $newPassword]]);
t('9h: and cannot set a new password', $reset($r, 'invalid or has expired') && $userBy($r['users'], 'username', 'casey')['password_hash'] === $casey['password_hash']
    && count(array_filter($r['audit'], static fn(array $a): bool => $a['action'] === 'pw_reset_complete')) === 0);

// ── 10. A removed person cannot be added again beside their removed row ─────────────────────────────
$people = count($r['users']);
foreach ([['username' => 'casey', 'email' => 'different@example.test'], ['username' => 'CASEY', 'email' => 'different@example.test'],
          ['username' => 'a-new-name', 'email' => 'casey@example.test'], ['username' => 'a-new-name', 'email' => 'CASEY@Example.Test']] as $again) {
    $r = $step(['step' => 'add', 'tenant' => 1, 'post' => $again + ['full_name' => 'Casey Again', 'role' => 'admin', 'password' => $newPassword]]);
    t('10a: adding them again as ' . $again['username'] . ' / ' . $again['email'] . ' is refused, and nobody is added',
        $r['result']['ok'] === false && count($r['users']) === $people);
}
// Even without the Team page's own check, the database's rule on addresses stops a second account.
$second = false;
try {
    $db->prepare("INSERT INTO users (tenant_id, username, password_hash, role, email) VALUES (1, 'casey-two', 'x', 'admin', ?)")->execute(['CASEY@example.test']);
    $second = true;
} catch (PDOException $e) { $second = false; }
t('10b: a second account with their address in other letters\' case is refused by the database itself', $second === false);
$r = $step(['step' => 'add', 'tenant' => 1, 'post' => ['username' => 'robin', 'email' => 'robin@example.test', 'full_name' => 'Robin Example', 'role' => 'tech', 'password' => $newPassword]]);
t('10c: somebody else can still be added', $r['result']['ok'] === true && count($r['users']) === $people + 1);
foreach (['casey@example.test', 'CASEY@Example.Test'] as $address) {
    $r = $step(['step' => 'set_email', 'tenant' => 1, 'id' => 21, 'email' => $address]);
    t("10d: giving another person the removed person's address ($address) on the Team page is refused with a plain message, not an error",
        $r['result'] === ['ok' => false, 'error' => 'That email is already used by another account.'] && $userBy($r['users'], 'username', 'house-tech')['email'] === 'jordan@example.test');
}

// ── 8. Enrollment keys is for administrators only ──────────────────────────────────────────────────
$keysAsTech = $step(['step' => 'page', 'uid' => 21, 'page' => 'enroll-keys.php']);
$teamAsTech = $step(['step' => 'page', 'uid' => 21, 'page' => 'users.php']);
t('8a: a technician is refused on Enrollment keys', $keysAsTech['status'] === 403 && !str_contains($keysAsTech['page'], 'Enrollment keys'));
t('8b: with the same refusal another administrator-only page gives',
    $keysAsTech['page'] === $teamAsTech['page'] && $keysAsTech['status'] === $teamAsTech['status'] && trim($keysAsTech['page']) === 'This page is for administrators only.');
$palette = static function (array $r): array {
    $data = json_decode($r['page'], true);
    return is_array($data) ? array_column($data['pages'] ?? [], 'href') : ['unreadable: ' . substr($r['page'], 0, 200)];
};
$forTech = $palette($step(['step' => 'page', 'uid' => 21, 'page' => 'palette_data.php']));
$forAdmin = $palette($step(['step' => 'page', 'uid' => 20, 'page' => 'palette_data.php']));
t('8c: the search list offers a technician no link to it', !in_array('enroll-keys.php', $forTech, true) && in_array('deploy.php', $forTech, true));
t('8d: an administrator is still offered it', in_array('enroll-keys.php', $forAdmin, true));

echo $FAIL === 0 ? "REMOVED TEAMMATE TESTS PASSED: all $PASS checks passed.\n" : "REMOVED TEAMMATE TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n";
exit($FAIL === 0 ? 0 : 1);
