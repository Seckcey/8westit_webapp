<?php
/**
 * The audit pages name only the viewer's own workspace (Frankie, 2026-11-11). CLI only and HERMETIC.
 *
 *   php portal/tests/audit_trail_scope_test.php
 *
 * Runs the real public/audit_trail.php and public/audit_export.php, with the real lib/audit_trail.php
 * and lib/csv_export.php, against a small SQLite database that holds two workspaces. Only the shell
 * and sign-in are stand-ins.
 *
 * The rows of the trail were already limited to the viewer's workspace. The names used to label those
 * rows were not: every computer's name was read, so an entry that points at another workspace's
 * computer (one that moved, say) showed that computer's name. This proves it no longer does, on the
 * page and in the CSV, and that nothing else from the other workspace shows either.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$failed = 0; $passed = 0;
function scope_check(string $label, bool $ok): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$root = sys_get_temp_dir() . '/mp-audit-scope-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
$real = ['public/audit_trail.php', 'public/audit_export.php', 'lib/audit_trail.php', 'lib/csv_export.php'];
foreach ($real as $file) copy(dirname(__DIR__) . '/' . $file, $root . '/' . $file);
$standIns = ['lib/render.php', 'lib/tenancy.php', 'run.php'];
register_shutdown_function(static function () use ($root, $real, $standIns): void {
    foreach (array_merge($real, $standIns) as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});

file_put_contents($root . '/lib/render.php', <<<'PHP'
<?php
const MP_ASSET_VER = 'synthetic';
function enforce_https(): void {}
function require_admin(): array { return $GLOBALS['test_user']; }
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function db(): PDO {
    static $p;
    if ($p) return $p;
    $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec($GLOBALS['test_sql']);
    return $p;
}
function layout_header(string $title, ?array $user): void { echo '<title>' . e($title) . '</title>'; }
function layout_footer(): void {}
PHP);
file_put_contents($root . '/lib/tenancy.php', <<<'PHP'
<?php
class TenantScopeMissing extends RuntimeException {}
class TenantNotScoped extends LogicException {}
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
function tenant_query(PDO $p, string $sql, array $args = [], ?int $tenantId = null): PDOStatement { $s = $p->prepare($sql); $s->execute($args); return $s; }
PHP);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = $input['user'];
$GLOBALS['test_sql'] = $input['sql'];
$_GET = $input['get'];
$_SERVER['REQUEST_METHOD'] = 'GET';
register_shutdown_function(static function (): void { echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200]); });
require __DIR__ . '/public/' . $input['page'];
PHP);

$when = gmdate('Y-m-d H:i:s', time() - 3600);
// Workspace 7 is the viewer's. Workspace 8 is somebody else's.
$sql = "
CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, username TEXT);
CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, hostname TEXT, display_name TEXT, is_archived INTEGER DEFAULT 0);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, ip TEXT, created_at TEXT);
INSERT INTO users VALUES (3, 7, 'our-admin'), (9, 8, 'their-admin');
INSERT INTO agents VALUES (100, 7, 'OUR-FRONT-DESK', 'Our front desk', 0), (101, 7, 'OUR-OLD-LAPTOP', '', 1),
                          (200, 8, 'THEIR-PAYROLL-SERVER', 'Their payroll server', 0), (201, 8, 'THEIR-RECEPTION', '', 0);
INSERT INTO audit_log VALUES
    (1, 7, 3, 100, 'remote_open', 'our ordinary entry', '198.51.100.7', '$when'),
    (2, 7, 3, 101, 'job_create', 'about our archived computer', '198.51.100.7', '$when'),
    (3, 7, 3, 200, 'enroll_reattach', 'our entry that points at a computer now in workspace 8', '198.51.100.7', '$when'),
    (4, 7, 9, 201, 'job_create', 'our entry that points at their person and their computer', '198.51.100.7', '$when'),
    (5, 8, 9, 200, 'their_private_action', 'their own entry, never ours to read', '203.0.113.9', '$when'),
    (6, 8, 9, 100, 'their_other_action', 'their entry that points at OUR computer', '203.0.113.9', '$when');
";
$ours = ['id' => 3, 'tenant_id' => 7, 'role' => 'admin', 'username' => 'our-admin'];
$theirs = ['id' => 9, 'tenant_id' => 8, 'role' => 'admin', 'username' => 'their-admin'];

$open = static function (string $page, array $user, array $get = []) use ($root, $sql): array {
    $arg = base64_encode(json_encode(compact('page', 'user', 'sql', 'get'), JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $body = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    if ($err !== '' || !str_contains($body, '__TEST_STATE__')) throw new RuntimeException("$page failed: " . $err . $body);
    [$body, $state] = explode('__TEST_STATE__', $body, 2);
    return ['body' => $body] + json_decode($state, true, 16, JSON_THROW_ON_ERROR);
};
$theirWords = ['Their payroll server', 'THEIR-PAYROLL-SERVER', 'THEIR-RECEPTION', 'their-admin', 'their_private_action', 'their own entry', 'their_other_action', '203.0.113.9'];
$ourWords = ['Our front desk', 'OUR-OLD-LAPTOP', 'our-admin', 'our ordinary entry', 'about our archived computer'];
$none = static fn(string $body, array $words): bool => array_filter($words, static fn(string $w): bool => str_contains($body, $w)) === [];
$all = static fn(string $body, array $words): bool => array_filter($words, static fn(string $w): bool => !str_contains($body, $w)) === [];

foreach (['audit_trail.php' => 'the page', 'audit_export.php' => 'the CSV'] as $page => $what) {
    $r = $open($page, $ours);
    scope_check("$what opens for our administrator", $r['status'] === 200 && $all($r['body'], $ourWords));
    scope_check("$what names our own computers, archived ones too", str_contains($r['body'], 'Our front desk') && str_contains($r['body'], 'OUR-OLD-LAPTOP'));
    scope_check("$what never shows another workspace's computer name, even for an entry of ours that points at it",
        str_contains($r['body'], 'our entry that points at a computer now in workspace 8') && $none($r['body'], ['Their payroll server', 'THEIR-PAYROLL-SERVER', 'THEIR-RECEPTION']));
    scope_check("$what labels that computer by its number instead", str_contains($r['body'], 'agent #200') && str_contains($r['body'], 'agent #201'));
    scope_check("$what never shows another workspace's person either", str_contains($r['body'], 'user #9') && !str_contains($r['body'], 'their-admin'));
    scope_check("$what shows nothing at all from the other workspace", $none($r['body'], $theirWords));

    $r = $open($page, $ours, ['agent_id' => '200']);
    scope_check("$what, filtered to that computer: our one entry, still without its name",
        str_contains($r['body'], 'our entry that points at a computer now in workspace 8') && str_contains($r['body'], 'agent #200')
        && $none($r['body'], $theirWords) && !str_contains($r['body'], 'our ordinary entry'));

    // The same rule from the other side: their administrator never sees our names.
    $r = $open($page, $theirs);
    scope_check("$what for the other workspace: their names, and none of ours",
        str_contains($r['body'], 'Their payroll server') && str_contains($r['body'], 'their own entry')
        && str_contains($r['body'], 'their entry that points at OUR computer') && str_contains($r['body'], 'agent #100') && $none($r['body'], $ourWords));
}

// The read itself: one workspace, bound, and nothing for a workspace that is not known.
require_once dirname(__DIR__) . '/lib/audit_trail.php';
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec($sql);
scope_check('mp_audit_agent_labels() returns one workspace\'s computers', mp_audit_agent_labels($pdo, 7) === [100 => 'Our front desk', 101 => 'OUR-OLD-LAPTOP']
    && mp_audit_agent_labels($pdo, 8) === [200 => 'Their payroll server', 201 => 'THEIR-RECEPTION']);
scope_check('and nothing for no workspace', mp_audit_agent_labels($pdo, 0) === [] && mp_audit_agent_labels($pdo, -1) === [] && mp_audit_agent_labels($pdo, 99) === []);
foreach (['audit_trail.php', 'audit_export.php'] as $page) {
    $source = (string)file_get_contents(dirname(__DIR__) . '/public/' . $page);
    scope_check("$page reads computer names through that function only",
        str_contains($source, '$agentsById = mp_audit_agent_labels(db(), tenant_require());') && preg_match('/FROM\s+agents/i', $source) === 0);
}

echo $failed === 0 ? "AUDIT TRAIL SCOPE TESTS: $passed passed, 0 failed\n" : "AUDIT TRAIL SCOPE TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
