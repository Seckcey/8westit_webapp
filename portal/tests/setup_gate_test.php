<?php
/**
 * First-run setup stays closed once ANY tenant has an account. CLI only and HERMETIC.
 *
 *   php portal/tests/setup_gate_test.php
 *
 * setup.php is public and makes an admin in the house tenant. Its gate was meant to be global but
 * counted only the house tenant's users, so in pool mode a house tenant with no user rows would have
 * reopened the page while other MSPs still had users (found 2026-10-31, following up MP-01). The gate
 * is now mp_setup_any_user_exists() in lib/tenancy.php, pinned by tests/repo/tenancy_seam.test.js.
 *
 * This runs the real setup.php, lib/tenancy.php and lib/user_accounts.php in a child PHP process, as
 * settings_access_test.php does, against a throwaway SQLite `users` table with production's keys.
 * Only the request plumbing is stubbed: lib/bootstrap.php (no config, no HTTPS redirect or headers,
 * SQLite in place of MySQL) and lib/auth.php, which setup.php needs only for bootstrap and the seam.
 * Nothing connects to MySQL.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$PASS = 0; $FAIL = 0;
/** One check. A failing page check also prints what the page actually did. */
function t(string $name, bool $cond, ?array $r = null): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; return; }
    $FAIL++;
    echo "FAIL  $name\n";
    if ($r !== null) {
        echo '      status ' . var_export($r['status'], true) . ($r['clean'] ? ', clean' : ', NOT clean')
            . ($r['stderr'] !== '' ? ': ' . trim((string)strtok($r['stderr'], "\n")) : '') . "\n";
    }
}

$root = sys_get_temp_dir() . '/mp-setup-gate-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true);
mkdir($root . '/lib', 0700);
register_shutdown_function(static function () use ($root): void {
    foreach (["$root/public", "$root/lib", $root] as $dir) {
        foreach (glob("$dir/*") ?: [] as $file) if (is_file($file)) @unlink($file);
        @rmdir($dir);
    }
});
foreach (['public/setup.php', 'lib/tenancy.php', 'lib/user_accounts.php', 'lib/asset_version.php'] as $file) {
    if (!copy(__DIR__ . '/../' . $file, "$root/$file")) throw new RuntimeException("Could not copy $file.");
}
file_put_contents("$root/lib/bootstrap.php", <<<'PHP'
<?php
declare(strict_types=1);
// Stands in for lib/bootstrap.php: no config file, no HTTPS redirect, no headers, and the parent's
// SQLite database in place of MySQL. e() matches the real one.
function db(): PDO
{
    static $pdo = null;
    return $pdo ??= new PDO('sqlite:' . $GLOBALS['setup_test_db'], null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
function enforce_https(): void {}
function security_headers(): void {}
function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
PHP);
file_put_contents("$root/lib/auth.php", <<<'PHP'
<?php
declare(strict_types=1);
// Stands in for lib/auth.php: setup.php uses it only for bootstrap's helpers and the seam.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';
PHP);
file_put_contents("$root/run.php", <<<'PHP'
<?php
declare(strict_types=1);
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['setup_test_db'] = $input['db'];
$_SERVER['REQUEST_METHOD'] = $input['method'];
$_POST = $input['post'];
register_shutdown_function(static function (): void {
    echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200]);
});
require __DIR__ . '/public/setup.php';
PHP);

/**
 * A throwaway SQLite database with production's users keys, holding these accounts, each
 * [tenant_id, email, is_active]. Without the users table it stands in for a database that fails.
 */
function gate_db(string $root, string $name, array $accounts, bool $usersTable = true): string
{
    $path = "$root/$name.sqlite";
    $db = new PDO('sqlite:' . $path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if (!$usersTable) {
        $db->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
        return $path;
    }
    $db->exec("CREATE TABLE users (
        id            INTEGER PRIMARY KEY,
        tenant_id     INTEGER NOT NULL DEFAULT 1,
        username      TEXT NOT NULL,
        password_hash TEXT NOT NULL,
        full_name     TEXT NOT NULL DEFAULT '',
        email         TEXT NULL DEFAULT NULL,
        role          TEXT NOT NULL DEFAULT 'admin' CHECK (role IN ('admin', 'tech')),
        is_active     INTEGER NOT NULL DEFAULT 1,
        CONSTRAINT uq_users_tenant_username UNIQUE (tenant_id, username),
        CONSTRAINT uniq_users_email UNIQUE (email)
    )");
    $add = $db->prepare("INSERT INTO users (tenant_id, username, password_hash, email, role, is_active)
        VALUES (?, ?, 'unusable', ?, 'tech', ?)");
    foreach ($accounts as [$tenantId, $email, $active]) {
        $add->execute([$tenantId, strstr($email, '@', true), $email, $active ? 1 : 0]);
    }
    return $path;
}

/** Every account, as tenant:email:role, in the order they were saved. */
function gate_accounts(string $path): array
{
    $db = new PDO('sqlite:' . $path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $db->query("SELECT tenant_id || ':' || email || ':' || role FROM users ORDER BY id")
        ->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Request setup.php once in a child PHP process. 'clean' means it exited 0 with nothing on stderr,
 * where every PHP warning and error goes.
 */
function setup_request(string $root, string $db, string $method, array $post = []): array
{
    $arg = base64_encode(json_encode(['db' => $db, 'method' => $method, 'post' => $post], JSON_THROW_ON_ERROR));
    $cmd = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', "$root/run.php", $arg];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('No child PHP process.');
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    [$html, $state] = array_pad(explode("\n__TEST_STATE__", $out, 2), 2, 'null');
    return ['clean' => $exit === 0 && $err === '', 'status' => json_decode($state, true)['status'] ?? null,
            'html' => $html, 'stderr' => $err];
}

$pw = 'Setup-pw-2026';   // 13 characters: setup wants 10 or more
$form = ['full_name' => 'Pat Admin', 'email' => 'Pat.Admin@Example.com', 'password' => $pw, 'password_confirm' => $pw];

/* ── A. A fresh install: no account in any tenant, so setup is open. ─────────────────────────── */
$fresh = gate_db($root, 'fresh', []);
$r = setup_request($root, $fresh, 'GET');
t('A1: with no account in any tenant, setup shows its form',
    $r['clean'] && $r['status'] === 200 && str_contains($r['html'], 'name="password_confirm"'), $r);
$r = setup_request($root, $fresh, 'POST', $form);
t('A2: a complete form makes the one house admin and sends them to sign in',
    $r['clean'] && $r['status'] === 302 && gate_accounts($fresh) === ['1:pat.admin@example.com:admin'], $r);
$r = setup_request($root, $fresh, 'GET');
t('A3: once that admin exists, setup refuses with 403',
    $r['clean'] && $r['status'] === 403 && str_contains($r['html'], 'Setup is already complete'), $r);

/* ── B. The house tenant has no account but another MSP does: setup stays closed. ───────────── */
$otherMsp = gate_db($root, 'other_msp', [[2, 'tech@drill.example', true]]);
$r = setup_request($root, $otherMsp, 'GET');
t('B1: an account in another MSP alone keeps setup closed: 403 and no form',
    $r['clean'] && $r['status'] === 403 && str_contains($r['html'], 'Setup is already complete')
    && !str_contains($r['html'], '<form'), $r);
$r = setup_request($root, $otherMsp, 'POST', $form);
t('B2: a complete form posted anyway is refused and makes no house admin',
    $r['clean'] && $r['status'] === 403 && gate_accounts($otherMsp) === ['2:tech@drill.example:tech'], $r);

/* ── C. A deactivated account still counts. ─────────────────────────────────────────────────── */
$inactive = gate_db($root, 'inactive', [[3, 'gone@closed.example', false]]);
$r = setup_request($root, $inactive, 'GET');
t('C1: a deactivated account in any tenant still keeps setup closed',
    $r['clean'] && $r['status'] === 403 && !str_contains($r['html'], '<form'), $r);

/* ── D. A database that cannot answer closes setup too. ─────────────────────────────────────── */
$broken = gate_db($root, 'broken', [], false);
$r = setup_request($root, $broken, 'GET');
t('D1: when the users table cannot be read, setup fails with an error and never shows its form',
    !$r['clean'] && !str_contains($r['html'], '<form'), $r);

echo "\n";
if ($FAIL > 0) { echo "SETUP GATE TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "SETUP GATE TESTS PASSED: all $PASS checks passed.\n";
