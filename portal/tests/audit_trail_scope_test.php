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
require_once __DIR__ . '/page_head_standin.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$failed = 0; $passed = 0;
function scope_check(string $label, bool $ok): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$root = sys_get_temp_dir() . '/mp-audit-scope-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
$real = ['public/audit_trail.php', 'public/audit_export.php', 'lib/audit_trail.php', 'lib/csv_export.php', 'lib/suite_preferences.php'];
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
PHP . "
" . page_head_source());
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
$older = gmdate('Y-m-d H:i:s', time() - 7200);
// Workspace 7 is the viewer's. Workspace 8 is somebody else's.
$sql = "
CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, username TEXT, full_name TEXT);
CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, hostname TEXT, display_name TEXT, is_archived INTEGER DEFAULT 0);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, ip TEXT, created_at TEXT);
CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT);
INSERT INTO clients VALUES (50, 7, 'Harbor Dental'), (60, 8, 'Their Secret Client');
INSERT INTO users VALUES (3, 7, 'our-admin', ''), (4, 7, 'mreyes', 'Maya Reyes'), (9, 8, 'their-admin', 'Their Administrator');
INSERT INTO agents VALUES (100, 7, 'OUR-FRONT-DESK', 'Our front desk', 0), (101, 7, 'OUR-OLD-LAPTOP', '', 1),
                          (200, 8, 'THEIR-PAYROLL-SERVER', 'Their payroll server', 0), (201, 8, 'THEIR-RECEPTION', '', 0);
INSERT INTO audit_log VALUES
    (1, 7, 3, 100, 'remote_open', 'our ordinary entry', '198.51.100.7', '$when'),
    (2, 7, 3, 101, 'job_create', 'about our archived computer', '198.51.100.7', '$when'),
    (3, 7, 3, 200, 'enroll_reattach', 'our entry that points at a computer now in workspace 8', '198.51.100.7', '$when'),
    (4, 7, 9, 201, 'job_create', 'our entry that points at their person and their computer', '198.51.100.7', '$when'),
    (5, 8, 9, 200, 'their_private_action', 'their own entry, never ours to read', '203.0.113.9', '$when'),
    (6, 8, 9, 100, 'their_other_action', 'their entry that points at OUR computer', '203.0.113.9', '$when'),
    (7, 7, 4, NULL, 'deploy_create', 'made by a person who has a name', '198.51.100.8', '$when'),
    (8, 7, NULL, NULL, 'enroll', 'rejected bad key host=NOT-OURS-YET', '198.51.100.9', '$when'),
    (9, 7, NULL, 100, 'enroll', 'host=OUR-FRONT-DESK', '', '$when'),
    (10, 7, NULL, 100, 'job_result', 'job=5 status=done exit=0', '', '$when'),
    (11, 7, NULL, 100, 'westy_repair', 'workflow=1 alert=2 event=started reason=none', '', '$when'),
    (12, 7, 4, NULL, 'deploy_create', 'client=50 site= bundle=1', '198.51.100.8', '$when'),
    (13, 7, 4, NULL, 'unifi_create', 'client#60 connection#1', '198.51.100.8', '$when'),
    (14, 7, 3, NULL, 'user_set_email', 'user_id=9 set', '198.51.100.7', '$when'),
    (15, 7, 3, NULL, 'policy_save', 'name=Foo client=50 id=3', '198.51.100.7', '$when'),
    (16, 7, 3, NULL, 'agent_download', 'client=50 variant=x64', '198.51.100.7', '$when');
-- 620 older entries of ours, so the trail has a second page (500 to a page)
INSERT INTO audit_log
    SELECT 1000 + n, 7, 3, NULL, 'bulk_fill', 'filler ' || n, '198.51.100.7', '$older'
      FROM (WITH RECURSIVE c(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM c WHERE n < 620) SELECT n FROM c);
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
$theirWords = ['Their Secret Client', 'Their payroll server', 'THEIR-PAYROLL-SERVER', 'THEIR-RECEPTION', 'their-admin', 'Their Administrator', 'their_private_action', 'their own entry', 'their_other_action', '203.0.113.9'];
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

// The page in plain words. Everything below is the page only: the CSV does not change.
$count = static fn(string $body, string $needle): int => substr_count($body, $needle);
$r = $open('audit_trail.php', $ours);
$body = $r['body'];
scope_check('a person is shown by their name, and by their sign-in name when they have none',
    str_contains($body, '<td>Maya Reyes</td>') && !str_contains($body, 'mreyes') && str_contains($body, '<td>our-admin</td>'));
scope_check('an entry no person made is Milepost\'s own', $count($body, '<td>Milepost</td>') === 2 && !str_contains($body, '<td>system</td>'));
scope_check('an entry about one of our clients names that client under what was done',
    preg_match('~<div>Created a setup link</div>\s*<div class="audit-about muted small">Harbor Dental</div>~', $body) === 1);
scope_check('an entry of ours that points at another workspace\'s client or person names neither',
    str_contains($body, 'client#60 connection#1') && str_contains($body, 'user_id=9 set')
    && !str_contains($body, 'Their Secret Client') && !str_contains($body, 'Their Administrator')
    && $count($body, 'class="audit-about') === 1);
scope_check('typed text that looks like our client\'s number names nobody, and neither does a detail that holds a client\'s name',
    str_contains($body, 'name=Foo client=50 id=3') && str_contains($body, 'client=50 variant=x64')
    && $count($body, 'Harbor Dental') === 1 && $count($body, 'class="audit-about') === 1);
scope_check('what a computer reported about itself is by the computer, and Westy\'s own record is by Westy',
    $count($body, '<td>The computer</td>') === 1 && $count($body, '<td>Westy</td>') === 1
    && str_contains($body, '<div>Reported a command&#039;s result</div>') && str_contains($body, '<div>Recorded a step of a repair</div>'));
scope_check('each entry reads as a sentence', str_contains($body, '<div>Opened a remote session</div>') && str_contains($body, '<div>Created a setup link</div>')
    && str_contains($body, '<div>Set up a computer</div>'));
scope_check('a refused setup does not read as a computer being set up', $count($body, '<div>Refused a computer setup</div>') === 1 && $count($body, '<div>Set up a computer</div>') === 1);
scope_check('a code with no words is shown as the code', str_contains($body, '<div>job_create</div>') && str_contains($body, '<div>bulk_fill</div>'));
scope_check('nothing is hidden: the stored code, detail, UTC time and IP address are in each row\'s details',
    str_contains($body, '<dd><code>remote_open</code></dd>') && str_contains($body, '<dd>our ordinary entry</dd>')
    && str_contains($body, '<dt>Time (UTC)</dt><dd>' . $when . '</dd>') && str_contains($body, '<dt>IP address</dt><dd>198.51.100.7</dd>')
    && $count($body, '<details class="audit-more">') === 500 && $count($body, '<summary>Details</summary>') === 500);
scope_check('an entry with no IP address or detail says None, never a blank', str_contains($body, '<dt>IP address</dt><dd>None</dd>'));
$iso = str_replace(' ', 'T', $when) . 'Z';
scope_check('the time keeps its UTC metadata and names the default display zone',
    str_contains($body, '<time datetime="' . $iso . '" title="' . $when . ' UTC">') && str_contains($body, 'Times are in America/Los Angeles time;'));
scope_check('our own computer is a link to its page', $count($body, '<a href="agent.php?id=100">Our front desk</a>') === 4);
scope_check('an archived computer of ours is named but is not a link (its page no longer opens)',
    str_contains($body, 'OUR-OLD-LAPTOP') && !str_contains($body, 'agent.php?id=101'));
scope_check('a computer of another workspace is never a link', !str_contains($body, 'agent.php?id=200') && !str_contains($body, 'agent.php?id=201'));
scope_check('the Person list holds our people only', str_contains($body, '<option value="3">our-admin</option>') && str_contains($body, '<option value="4">Maya Reyes</option>')
    && !str_contains($body, '<option value="9"'));
scope_check('the Computer list holds our computers only, archived ones too', str_contains($body, '<option value="100">Our front desk</option>')
    && str_contains($body, '<option value="101">OUR-OLD-LAPTOP</option>') && !str_contains($body, '<option value="200"') && !str_contains($body, '<option value="201"'));
scope_check('the What list holds what our workspace recorded, in words, and nothing of theirs',
    str_contains($body, '<option value="remote_open">Opened a remote session</option>') && str_contains($body, '<option value="job_create">job_create</option>')
    && !str_contains($body, 'their_private_action') && !str_contains($body, 'their_other_action'));
scope_check('the filter sends the same three fields, as lists', str_contains($body, '<select name="user_id">') && str_contains($body, '<select name="agent_id">')
    && str_contains($body, '<select name="action">') && !str_contains($body, 'type="number"'));
scope_check('page 1 of 2: the newest 500, counted honestly, with Older and no Newer',
    str_contains($body, 'Showing 1 to 500 of 634 matching events.') && str_contains($body, 'href="audit_trail.php?days=7&amp;page=2">Older</a>')
    && !str_contains($body, '>Newer</a>') && $count($body, '<tr>') === 501);

$r = $open('audit_trail.php', $ours, ['page' => '2']);
scope_check('page 2 of 2: the rest, with Newer and no Older', str_contains($r['body'], 'Showing 501 to 634 of 634 matching events.')
    && str_contains($r['body'], 'href="audit_trail.php?days=7">Newer</a>') && !str_contains($r['body'], '>Older</a>')
    && $count($r['body'], '<tr>') === 135 && !str_contains($r['body'], 'our ordinary entry') && $none($r['body'], $theirWords));
$last = $r['body'];
foreach (['3', '999999', '2 OR 1=1', '-1', '2;'] as $asked) {
    $r = $open('audit_trail.php', $ours, ['page' => $asked]);
    $want = in_array($asked, ['3', '999999'], true) ? $last : $body;   // past the end is the last page; anything else is page 1
    scope_check('page=' . json_encode($asked) . ' is ' . ($want === $last ? 'the last page, never an empty list' : 'page 1'), $r['status'] === 200 && $r['body'] === $want);
}
$r = $open('audit_trail.php', $ours, ['action' => 'remote_open', 'page' => '2']);
scope_check('a filter with one match has no pages and keeps its choice', str_contains($r['body'], 'Showing 1 of 1 matching event.')
    && !str_contains($r['body'], '>Older</a>') && !str_contains($r['body'], '>Newer</a>')
    && str_contains($r['body'], '<option value="remote_open" selected>Opened a remote session</option>'));
$r = $open('audit_trail.php', $ours, ['action' => 'bulk_fill']);
scope_check('Older and the CSV carry the filter', str_contains($r['body'], 'href="audit_trail.php?days=7&amp;action=bulk_fill&amp;page=2">Older</a>')
    && str_contains($r['body'], 'href="audit_export.php?days=7&amp;action=bulk_fill">Export CSV</a>'));
$r = $open('audit_trail.php', $ours, ['user_id' => '9']);
scope_check('filtered to another workspace\'s person: the number stays visible, the name never shows',
    str_contains($r['body'], '<option value="9" selected>user #9</option>') && str_contains($r['body'], 'Showing 1 of 1 matching event.') && $none($r['body'], $theirWords));
$r = $open('audit_trail.php', $ours, ['agent_id' => '200']);
scope_check('filtered to another workspace\'s computer: the number stays visible, the name never shows',
    str_contains($r['body'], '<option value="200" selected>agent #200</option>') && $none($r['body'], $theirWords));
$r = $open('audit_trail.php', $ours, ['action' => 'their_private_action']);
scope_check('filtered to something only they recorded: nothing, said honestly',
    str_contains($r['body'], 'No events match.') && str_contains($r['body'], 'cannot tell those apart') && !str_contains($r['body'], 'their own entry')
    && !str_contains($r['body'], '203.0.113.9') && !str_contains($r['body'], '<table'));

$r = $open('audit_trail.php', $theirs);
scope_check('the other workspace sees its own names, lists and links, and none of ours',
    str_contains($r['body'], '<td>Their Administrator</td>') && str_contains($r['body'], '<a href="agent.php?id=200">Their payroll server</a>')
    && str_contains($r['body'], '<option value="9">Their Administrator</option>') && str_contains($r['body'], '<option value="their_private_action">')
    && !str_contains($r['body'], 'agent.php?id=100') && !str_contains($r['body'], '<option value="3"') && !str_contains($r['body'], '<option value="100"')
    && !str_contains($r['body'], 'Maya Reyes') && !str_contains($r['body'], 'bulk_fill') && str_contains($r['body'], 'Showing 2 of 2 matching events.'));

$r = $open('audit_export.php', $ours);
scope_check('the CSV is unchanged: sign-in names, stored codes, UTC times, every row',
    str_contains($r['body'], 'when_utc,user,computer,action,detail,ip') && str_contains($r['body'], '"' . $when . '",mreyes,,deploy_create,')
    && !str_contains($r['body'], 'Maya Reyes') && !str_contains($r['body'], 'Created a setup link') && !str_contains($r['body'], 'Milepost')
    && str_contains($r['body'], '"' . $when . '",system,,enroll,') && $count($r['body'], ',bulk_fill,') === 620
    && str_contains($r['body'], '"' . $when . '",system,"Our front desk",job_result,') && str_contains($r['body'], '"' . $when . '",system,"Our front desk",westy_repair,')
    && !str_contains($r['body'], 'The computer') && !str_contains($r['body'], 'Westy'));
$r = $open('audit_export.php', $ours, ['page' => '2']);
scope_check('the CSV has no pages', $count($r['body'], ',bulk_fill,') === 620 && str_contains($r['body'], 'our ordinary entry'));

// The read itself: one workspace, bound, and nothing for a workspace that is not known.
require_once dirname(__DIR__) . '/lib/audit_trail.php';
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec($sql);
scope_check('mp_audit_agent_labels() returns one workspace\'s computers', mp_audit_agent_labels($pdo, 7) === [100 => 'Our front desk', 101 => 'OUR-OLD-LAPTOP']
    && mp_audit_agent_labels($pdo, 8) === [200 => 'Their payroll server', 201 => 'THEIR-RECEPTION']);
scope_check('and nothing for no workspace', mp_audit_agent_labels($pdo, 0) === [] && mp_audit_agent_labels($pdo, -1) === [] && mp_audit_agent_labels($pdo, 99) === []);
scope_check('mp_audit_agent_pages() returns one workspace\'s computers that still have a page', mp_audit_agent_pages($pdo, 7) === [100 => true]
    && mp_audit_agent_pages($pdo, 8) === [200 => true, 201 => true]);
scope_check('and nothing for no workspace', mp_audit_agent_pages($pdo, 0) === [] && mp_audit_agent_pages($pdo, -1) === [] && mp_audit_agent_pages($pdo, 99) === []);
foreach (['audit_trail.php', 'audit_export.php'] as $page) {
    $source = (string)file_get_contents(dirname(__DIR__) . '/public/' . $page);
    scope_check("$page reads computer names through that function only",
        str_contains($source, '$agentsById = mp_audit_agent_labels(db(), tenant_require());') && preg_match('/FROM\s+agents/i', $source) === 0);
}

echo $failed === 0 ? "AUDIT TRAIL SCOPE TESTS: $passed passed, 0 failed\n" : "AUDIT TRAIL SCOPE TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
