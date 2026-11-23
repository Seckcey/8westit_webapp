<?php
/**
 * All computers (computers.php): one list that searches, filters and sorts.
 *
 * Part 1 runs the real view model (lib/computer_list.php) and the real ignore rules (lib/alert_ignore.php)
 * against SQLite holding TWO workspaces, and proves each one counts only its own open alerts.
 * Part 2 runs the real page in a child process behind a synthetic signed-in session (stubbed layout,
 * tenancy, presence and update readers; SQLite in memory) and checks what each workspace is shown.
 * The page has no POST handler and this test adds none.
 */
declare(strict_types=1);
require_once __DIR__ . '/page_head_standin.php';   // the real page head, for the render stand-in
if (PHP_SAPI !== 'cli') exit(2);
$count = 0;
function list_check(bool $ok, string $why): void { global $count; if (!$ok) throw new RuntimeException($why); ++$count; }

const LIST_SCHEMA = "
CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT);
CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, is_archived INTEGER DEFAULT 0,
  hostname TEXT, display_name TEXT DEFAULT '', site TEXT DEFAULT '', last_user TEXT DEFAULT '', os_name TEXT DEFAULT '',
  os_version TEXT DEFAULT '', last_seen_at TEXT, heartbeat_secs INTEGER DEFAULT 60, isolated INTEGER DEFAULT 0,
  public_ip TEXT DEFAULT '', local_ip TEXT DEFAULT '', rustdesk_id TEXT DEFAULT '',
  test_online INTEGER DEFAULT 0, test_remote INTEGER DEFAULT 0);
CREATE TABLE alerts (id INTEGER PRIMARY KEY, agent_id INTEGER, rule_key TEXT, severity TEXT, status TEXT);
CREATE TABLE alert_ignores (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, scope TEXT, agent_id INTEGER,
  client_id INTEGER, alert_id INTEGER, rule_key TEXT, created_by INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
  restored_by INTEGER, restored_at TEXT);
";
// Workspace 1: Harbor Dental (client 1) and Tanner Engineering (client 3). Workspace 2: Bayside Realty (client 2).
// Every name is made up. Agent 21 is the trap: it belongs to workspace 2 but points at workspace 1's client.
const LIST_SEED = "
INSERT INTO clients VALUES (1,1,'Harbor Dental'),(3,1,'Tanner Engineering'),(2,2,'Bayside Realty');
INSERT INTO agents (id,tenant_id,client_id,is_archived,hostname,display_name,site,last_user,os_name,os_version,last_seen_at,isolated,public_ip,local_ip,rustdesk_id,test_online,test_remote) VALUES
 (10,1,1,0,'HD-FD-02','FRONTDESK-02','Main office','dana.w','Microsoft Windows 11 Pro','10.0.26100','2026-11-09 14:00:00',0,'203.0.113.10','10.0.4.21','412880113',1,1),
 (11,1,3,0,'TANNER-SRV-01','','','','Microsoft Windows Server 2022','','2026-11-09 09:12:00',0,'203.0.113.11','10.0.5.2','',0,0),
 (12,1,1,1,'HD-OLD-01','','','','Windows 10','','2026-01-01 00:00:00',0,'','','',0,0),
 (13,1,NULL,0,'LOOSE-LT-07','Loose <b>LT</b>','','omar.h','macOS','15.1',NULL,1,'','','',0,0),
 (14,1,3,0,'TANNER-WS-04','','','TANNER\luis.r','Microsoft Windows 11 Pro','','2026-11-09 13:58:00',0,'','','',1,0),
 (20,2,2,0,'BAYSIDE-LT-01','','','erin.k','Microsoft Windows 11 Pro','','2026-11-09 13:00:00',0,'198.51.100.7','','',1,1),
 (21,2,1,0,'BAYSIDE-LT-02','','','','Microsoft Windows 11 Pro','','2026-11-09 13:00:00',0,'','','',0,0);
INSERT INTO alerts VALUES
 (100,10,'disk_pct:C:','critical','open'),(101,10,'cpu_high','warning','acked'),(102,10,'mem_high','warning','resolved'),
 (103,11,'offline','warning','open'),(104,12,'disk_pct:C:','critical','open'),
 (200,20,'disk_pct:C:','critical','open'),(201,20,'cpu_high','warning','open'),(202,20,'mem_high','info','open'),(203,21,'disk_pct:C:','warning','open');
";

/* ── Part 1: the alert-count reader and the pure view model ───────────────────────────────────────── */
// Seam doubles. The real seam (lib/tenancy.php) needs a config file, so this DB-free suite supplies the
// two functions the code calls and records every statement; tests/repo/tenancy_predicates.test.js is
// what holds the inline SQL to its tenant predicates at build time.
$GLOBALS['seam_calls'] = [];
function tenant_prepare(PDO $pdo, string $sql, ?int $tenantId = null): PDOStatement
{
    $GLOBALS['seam_calls'][] = ['sql' => $sql, 'tenant' => $tenantId];
    return $pdo->prepare($sql);
}
function tenant_query(PDO $pdo, string $sql, array $params = [], ?int $tenantId = null): PDOStatement
{
    $st = tenant_prepare($pdo, $sql, $tenantId);
    $st->execute($params);
    return $st;
}
require_once __DIR__ . '/../lib/alert_ignore.php';
require_once __DIR__ . '/../lib/computer_list.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec(LIST_SCHEMA . LIST_SEED);

$one = mp_computer_list_alert_counts($pdo, 1);
$two = mp_computer_list_alert_counts($pdo, 2);
list_check($one === [11 => ['open' => 1, 'critical' => 0], 10 => ['open' => 2, 'critical' => 1]]
    || $one === [10 => ['open' => 2, 'critical' => 1], 11 => ['open' => 1, 'critical' => 0]], 'Workspace 1 counts only its own open and reviewed alerts: ' . json_encode($one));
list_check(!isset($one[20]) && !isset($one[21]), 'Workspace 1 never sees workspace 2 computers, even one pointing at its client');
list_check(!isset($one[12]), 'An archived computer is not counted');
list_check(($two[20] ?? null) === ['open' => 3, 'critical' => 1] && ($two[21] ?? null) === ['open' => 1, 'critical' => 0], 'Workspace 2 counts its own: ' . json_encode($two));
list_check(!isset($two[10]) && !isset($two[11]), 'Workspace 2 never sees workspace 1 computers');
list_check(mp_computer_list_alert_counts($pdo, 3) === [], 'A workspace with no computers gets no counts');
$threw = false;
try { mp_computer_list_alert_counts($pdo, 0); } catch (InvalidArgumentException $e) { $threw = true; }
list_check($threw, 'No workspace, no read');
$read = $GLOBALS['seam_calls'][0];
list_check($read['tenant'] === 1 && str_contains($read['sql'], 'ag.tenant_id = ?') && str_contains($read['sql'], 'c.tenant_id = ?'),
    'The read goes through the seam with the workspace named and both predicates in the SQL');
list_check(preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i', $read['sql']) === 0, 'The read is a SELECT only');

// The statement itself is scoped. mp_computer_list_alert_counts() also drops any row whose tenant differs, so
// the counts above would still look right if a predicate went missing. These checks run the recorded SQL with
// nothing behind it: every row it returns must already belong to the workspace that was bound.
$rawRows = static function (array $params) use ($pdo, $read): array {
    $st = $pdo->prepare($read['sql']);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$raw1 = $rawRows([1, 1]);
$raw2 = $rawRows([2, 2]);
$agentsOf = static fn(array $rows): array => array_values(array_unique(array_map(static fn(array $r): int => (int)$r['agent_id'], $rows)));
$ids1 = $agentsOf($raw1); sort($ids1);
$ids2 = $agentsOf($raw2); sort($ids2);
list_check($ids1 === [10, 11] && count($raw1) === 3, 'Bound to workspace 1 the SQL returns only its own computers: ' . json_encode($ids1));
list_check($ids2 === [20, 21] && count($raw2) === 4, 'Bound to workspace 2 the SQL returns only its own computers: ' . json_encode($ids2));
list_check(array_unique(array_column($raw1, 'tenant_id')) == [1] && array_unique(array_column($raw2, 'tenant_id')) == [2], 'Every returned row carries the bound workspace');
// Agent 21 belongs to workspace 2 but points at workspace 1's client: the client must come back empty for it.
$trap = array_values(array_filter($raw2, static fn(array $r): bool => (int)$r['agent_id'] === 21));
list_check(count($trap) === 1 && $trap[0]['client_id'] === null, "A computer pointing at another workspace's client gets no client from the join");
// And the proof has teeth: the same SQL with the agents predicate taken out does return foreign rows.
$unscoped = str_replace('AND ag.tenant_id = ?', 'AND ? = ?', $read['sql']);
list_check($unscoped !== $read['sql'], 'The agents predicate is in the statement');
$st = $pdo->prepare($unscoped);
$st->execute([1, 1]);
$leak = $agentsOf($st->fetchAll(PDO::FETCH_ASSOC));
list_check(in_array(20, $leak, true) && in_array(21, $leak, true), 'Without that predicate the statement would return workspace 2 computers, so these checks would fail');

// Ignore decisions made on Needs attention apply here too, and only inside their own workspace.
$pdo->exec("INSERT INTO alert_ignores (tenant_id,scope,agent_id,client_id,alert_id,rule_key,created_by) VALUES (1,'device',10,NULL,NULL,'cpu_high',1)");
$pdo->exec("INSERT INTO alert_ignores (tenant_id,scope,agent_id,client_id,alert_id,rule_key,created_by) VALUES (2,'client',NULL,1,NULL,'disk_pct:C:',9)");
$one = mp_computer_list_alert_counts($pdo, 1);
list_check(($one[10] ?? null) === ['open' => 1, 'critical' => 1], 'An ignored alert type on this computer is not counted');
list_check(($one[11]['open'] ?? 0) === 1, 'Another computer keeps its count');
$two = mp_computer_list_alert_counts($pdo, 2);
list_check(($two[20]['open'] ?? 0) === 3, "Workspace 2's rule names a client it does not own, so it hides nothing for its real client");
list_check(($two[21]['open'] ?? 0) === 1, 'Nor for its computer that merely points at that client id: a client counts only through the workspace-checked join');
$pdo->exec('DELETE FROM alert_ignores');

// Needs you: plain tags, never a healthy verdict from missing data.
list_check(mp_computer_list_needs(false, null, null) === [], 'Nothing known means no tag');
list_check(mp_computer_list_needs(false, ['open' => 0, 'critical' => 0], ['pending_count' => 0, 'critical_count' => 0, 'reboot_pending' => 0]) === [], 'Up to date and quiet means no tag');
$tags = mp_computer_list_needs(true, ['open' => 2, 'critical' => 1], ['pending_count' => 5, 'critical_count' => 2, 'reboot_pending' => 1]);
list_check(array_column($tags, 'label') === ['Isolated', '2 alerts', '2 critical updates'], 'Order: isolated, alerts, updates');
list_check(array_column($tags, 'tone') === ['urgent', 'urgent', 'urgent'] && array_column($tags, 'tab') === [null, 'timeline', 'software'], 'Tones and destinations');
$tags = mp_computer_list_needs(false, ['open' => 1, 'critical' => 0], ['pending_count' => 1, 'critical_count' => 0, 'reboot_pending' => 0]);
list_check(array_column($tags, 'label') === ['1 alert', '1 update'] && array_column($tags, 'tone') === ['caution', 'caution'], 'Singular wording; warnings are amber, not red');
$tags = mp_computer_list_needs(false, null, ['pending_count' => 0, 'critical_count' => 0, 'reboot_pending' => 1]);
list_check(array_column($tags, 'label') === ['Restart needed'], 'A waiting restart is named');
list_check(mp_computer_list_person('HARBOR\dana.w') === 'dana.w' && mp_computer_list_person('dana.w') === 'dana.w' && mp_computer_list_person('') === ''
    && mp_computer_list_person('ODD\\') === 'ODD\\', 'A sign-in name shows the person; an odd one is left as it is');
list_check(mp_computer_list_breakable('dana.whitfield') === 'dana.<wbr>whitfield' && mp_computer_list_breakable('svc_backup') === 'svc_<wbr>backup'
    && mp_computer_list_breakable('administrator') === 'administrator' && mp_computer_list_breakable('x@y.z') === 'x@<wbr>y.<wbr>z',
    'A sign-in name may wrap after a dot, underscore or @, and nowhere else');
list_check(mp_computer_list_breakable('<b>.x') === '&lt;b&gt;.<wbr>x' && mp_computer_list_breakable('a. b') === 'a. b' && mp_computer_list_breakable('end.') === 'end.',
    'The name is escaped before the break places go in; none goes before a space or at the end');

$row = mp_computer_list_row(['id' => 10, 'hostname' => 'HD-FD-02', 'display_name' => 'FRONTDESK-02', 'client_id' => 1, 'client_name' => 'Harbor Dental',
    'site' => 'Main office', 'last_user' => 'dana.w', 'os_name' => 'Microsoft Windows 11 Pro', 'os_version' => '10.0.26100',
    'last_seen_at' => '2026-11-09 14:00:00', 'public_ip' => '203.0.113.10', 'local_ip' => '10.0.4.21', 'rustdesk_id' => '412880113', '_online' => true],
    false, ['open' => 1, 'critical' => 0], null);
list_check($row['name'] === 'FRONTDESK-02' && $row['host'] === 'HD-FD-02' && $row['system'] === 'Windows 11 Pro', 'Display name first, host name kept, system shortened');
list_check($row['search'] === 'frontdesk-02 hd-fd-02 harbor dental main office windows 11 pro', 'Search text: ' . $row['search']);
list_check(!str_contains(json_encode($row), '203.0.113.10') && !str_contains(json_encode($row), '10.0.4.21') && !str_contains(json_encode($row), '412880113'),
    'No address or remote-access id reaches the row');
list_check($row['seen_ts'] === strtotime('2026-11-09 14:00:00 UTC') && $row['attention'] === true && $row['online'] === true, 'Sort keys');
$row = mp_computer_list_row(['id' => 13, 'hostname' => 'LOOSE-LT-07', 'client_name' => null, 'client_id' => null, 'last_seen_at' => null], false, null, null);
list_check($row['name'] === 'LOOSE-LT-07' && $row['host'] === '' && $row['client_id'] === 0 && $row['seen_ts'] === 0 && $row['attention'] === false, 'A bare computer');

/* ── Part 2: the real page, per workspace ─────────────────────────────────────────────────────────── */
$root = sys_get_temp_dir() . '/mp-computer-list-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
copy(__DIR__ . '/../public/computers.php', $root . '/public/computers.php');
copy(__DIR__ . '/../lib/computer_list.php', $root . '/lib/computer_list.php');
copy(__DIR__ . '/../lib/alert_ignore.php', $root . '/lib/alert_ignore.php');
$written = ['public/computers.php', 'lib/computer_list.php', 'lib/alert_ignore.php', 'lib/auth.php', 'lib/render.php', 'lib/tenancy.php',
    'lib/realtime.php', 'lib/patch.php', 'lib/onboarding.php', 'run.php'];
$written[] = install_page_help_fixture($root);
register_shutdown_function(static function () use ($root, $written): void {
    foreach ($written as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});
file_put_contents($root . '/lib/auth.php', <<<'PHP'
<?php
function csrf_token(): string {
    $GLOBALS['csrf_calls'] = ($GLOBALS['csrf_calls'] ?? 0) + 1;
    return 'synthetic-csrf';
}
PHP);
file_put_contents($root . '/lib/render.php', <<<'PHP'
<?php
const MP_ASSET_VER = 'synthetic';
require_once __DIR__ . '/alert_ignore.php';
function enforce_https(): void {}
function require_login(): array { return $GLOBALS['test_user']; }
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function db(): PDO {
    static $p;
    if ($p) return $p;
    $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec($GLOBALS['test_sql']);
    return $p;
}
function time_ago(?string $utc): string { return $utc ? 'recently' : 'never'; }
function mp_nav_icon(string $name): string { return '<svg class="nav-ico"></svg>'; }
function agent_is_online(array $a): bool { return !empty($a['test_online']); }
function mp_agent_platform(array $a): string { $os = strtolower((string)($a['os_name'] ?? '')); return str_contains($os, 'windows') ? 'windows' : (str_contains($os, 'mac') ? 'macos' : 'linux'); }
function agent_is_online_with_presence(array $a, array $presence): bool { return !empty($a['test_online']); }
function mp_remote_latest_receipts(PDO $p, int $tenantId, array $ids): array { $GLOBALS['receipt_tenant'] = $tenantId; return []; }
function mp_remote_access_decision(array $a, ?array $receipt, bool $online): array { return ['launch_allowed' => $online && !empty($a['test_remote'])]; }
function render_agent_patch_state(?array $patch, bool $patchActive, bool $compact = false, bool $showUnavailable = true): void {
    echo '<span class="tag test-patch">' . ($patch !== null ? 'available' : ($patchActive ? 'no scan' : 'not available')) . '</span>';
}
function render_agent_operator_action(array $a, bool $online): void {
    $id = (int)$a['id'];
    echo mp_remote_access_decision($a, $a['_remote_receipt'] ?? null, $online)['launch_allowed']
        ? '<a class="btn-sm btn-primary" href="remote.php?id=' . $id . '">Connect</a>'
        : '<a class="btn-sm btn-ghost" href="agent.php?id=' . $id . '">View&nbsp;details</a>';
}
function layout_header(string $title, ?array $user): void { echo '<title>' . e($title) . '</title>'; }
function layout_footer(): void {}
PHP . "\n" . page_head_source());   // the real page head (lib/render.php), as the page prints it
file_put_contents($root . '/lib/tenancy.php', <<<'PHP'
<?php
class TenantScopeMissing extends RuntimeException {}
class TenantNotScoped extends LogicException {}
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
function tenant_effective(): ?int { return tenant_require(); }
function tenant_prepare(PDO $p, string $sql, ?int $tenantId = null): PDOStatement { return $p->prepare($sql); }
function tenant_query(PDO $p, string $sql, array $args = [], ?int $tenantId = null): PDOStatement { $s = $p->prepare($sql); $s->execute($args); return $s; }
PHP);
file_put_contents($root . '/lib/realtime.php', "<?php\nfunction rt_enabled(): bool { return false; }\nfunction rt_presence(array \$ids, ?int \$tenantId = null): array { return []; }\n");
file_put_contents($root . '/lib/patch.php', "<?php\nfunction patch_fleet(): array { return \$GLOBALS['test_patch']; }\n");
file_put_contents($root . '/lib/onboarding.php', <<<'PHP'
<?php
function mp_onboarding_snapshot(PDO $p, int $tenantId): array { return ['eligible' => !empty($GLOBALS['test_onboarding']), 'complete' => false]; }
function mp_onboarding_tutorial_default_state(): array { return ['status' => 'active']; }
function mp_onboarding_presentation(PDO $p, int $tenantId, int $userId): array { return ['status' => 'paused']; }
PHP);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = $input['user'] + ['id' => 1, 'username' => 'synthetic'];
$GLOBALS['test_sql'] = $input['sql']; $GLOBALS['test_onboarding'] = $input['onboarding'];
$GLOBALS['test_patch'] = [];
foreach ($input['patch'] as $id => $row) $GLOBALS['test_patch'][(int)$id] = $row;
$_SERVER['REQUEST_METHOD'] = 'GET';
register_shutdown_function(static function (): void {
    echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200,
        'receipt_tenant' => $GLOBALS['receipt_tenant'] ?? null, 'csrf_calls' => $GLOBALS['csrf_calls'] ?? 0]);
});
require __DIR__ . '/public/computers.php';
PHP);
$run = static function (array $user, string $sql, array $patch = [], bool $onboarding = false) use ($root): array {
    $arg = base64_encode(json_encode(compact('user', 'sql', 'patch', 'onboarding'), JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $html = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    if ($err !== '' || !str_contains($html, '__TEST_STATE__')) throw new RuntimeException('Page failed: ' . $err . $html);
    [$html, $state] = explode('__TEST_STATE__', $html, 2);
    return ['html' => $html] + json_decode($state, true, 16, JSON_THROW_ON_ERROR);
};
/** The <tr> of one computer, found by its id. */
$rowOf = static function (string $html, int $id): string {
    return preg_match('/<tr class="cl-row[^>]*data-id="' . $id . '"[\s\S]*?<\/tr>/', $html, $m) === 1 ? $m[0] : '';
};
$sql = LIST_SCHEMA . LIST_SEED;
// Update reports: 10 has two critical and a restart, 14 has three ordinary updates, 20 has one. 11 and 13 have never reported.
$patch = [10 => ['pending_count' => 4, 'critical_count' => 2, 'reboot_pending' => 1], 14 => ['pending_count' => 3, 'critical_count' => 0, 'reboot_pending' => 0],
          20 => ['pending_count' => 1, 'critical_count' => 0, 'reboot_pending' => 0]];

// A technician in workspace 1.
$r = $run(['tenant_id' => 1, 'role' => 'tech'], $sql, $patch);
$h = $r['html'];
list_check($r['status'] === 200 && $r['receipt_tenant'] === 1, 'Workspace 1 technician opens the page; receipts are read for workspace 1');
list_check(str_contains($h, '<title>All computers</title>') && str_contains($h, '<h1>All computers</h1>'), 'Title says what the rail says');
list_check(str_contains($h, '<div class="page-head"><div class="page-head-copy"><h1>All computers</h1>') && str_contains($h, '<p class="cl-summary">4 computers.'),
    'The shared page head, with the list\'s count as its line');
list_check(str_contains($h, 'class="page-head-actions"') && str_contains($h, 'href="help.php#mp-find-computer"'),
    'A technician can open the guide from the page head');
$viewer = $run(['tenant_id' => 1, 'role' => 'viewer'], $sql);
list_check($viewer['status'] === 200 && str_contains($viewer['html'], '<h1>All computers</h1>')
    && !str_contains($viewer['html'], 'class="page-head-actions"'),
    'A viewer with no guide sees the list without an empty actions block');
list_check(str_contains($h, '<table class="grid agents-grid" id="cl-table" data-status-poll="page">'), 'One table, with the class the client page shares, marked as reading its own status');
list_check(substr_count($h, '<table') === 1 && substr_count($h, 'data-cl-row') === 4, 'Four computers, one table: no card per client');
foreach (['FRONTDESK-02', 'TANNER-SRV-01', 'TANNER-WS-04', 'Loose &lt;b&gt;LT&lt;/b&gt;'] as $name) list_check(str_contains($h, $name), "Shows $name");
list_check(!str_contains($h, 'BAYSIDE') && !str_contains($h, 'Bayside Realty') && !str_contains($h, 'erin.k'), "Nothing of workspace 2 is on workspace 1's page");
list_check(!str_contains($h, 'HD-OLD-01'), 'The archived computer is not listed');
list_check(!str_contains($h, '<b>LT</b>'), 'A computer name is escaped');
list_check(preg_match('/4 computers\.\s*<span data-cl-total="online">2<\/span> online,\s*<span data-cl-total="offline">2<\/span> offline,\s*<a href="alerts\.php">2 with open alerts<\/a>\./', $h) === 1, 'One summary sentence carries the counts');
foreach (['all' => 4, 'online' => 2, 'offline' => 2, 'attention' => 4] as $kind => $n) {
    list_check(preg_match('/data-cl-filter="' . $kind . '"[^>]*>[^<]*<small data-cl-count="' . $kind . '">' . $n . '<\/small>/', $h) === 1, "Segment $kind shows $n");
}
list_check(str_contains($h, 'placeholder="Filter by name, person, client or system"'), 'A filter field');
list_check(preg_match('/<div class="cl-toolbar" data-cl-toolbar hidden>/', $h) === 1, 'The toolbar waits for its script, so a page without script shows no dead controls');
list_check(preg_match('/<option value="1">Harbor Dental<\/option>\s*<option value="3">Tanner Engineering<\/option>\s*<option value="0">Not linked to a client yet<\/option>/', $h) === 1, 'Client choices: own clients in name order, then unlinked');
list_check(str_contains($h, 'id="cl-group" aria-pressed="false">Group by client</button>'), 'Grouping is a choice, off at first');
list_check(substr_count($h, 'data-cl-sort=') === 7 && str_contains($h, 'aria-sort="ascending"><button type="button" class="cl-sort" data-cl-sort="name">Computer</button>'), 'Seven sortable heads; sorted by computer at first');
list_check(strpos($h, 'data-id="10"') < strpos($h, 'data-id="13"') && strpos($h, 'data-id="13"') < strpos($h, 'data-id="11"') && strpos($h, 'data-id="11"') < strpos($h, 'data-id="14"'),
    'Rows arrive sorted by computer name');

$row = $rowOf($h, 10);
list_check(str_contains($row, 'class="cl-row is-online"') && str_contains($row, 'data-online="1"') && str_contains($row, '<span data-cl-status-text>Online</span>'), 'Status is written out, not only a coloured dot');
list_check(str_contains($row, '<a class="cl-name" href="agent.php?id=10">FRONTDESK-02</a><span class="cl-sub">HD-FD-02</span>'), 'Name links to the computer; a different host name is shown under it');
list_check(str_contains($row, '<a href="client.php?id=1">Harbor Dental</a><span class="cl-sub">Main office</span>'), 'Client and site');
list_check(str_contains($row, 'data-cl-user>dana.<wbr>w</td>') && str_contains($row, '>Windows 11 Pro</td>'), 'Signed-in person and system');
list_check(str_contains($row, '<a class="cl-tag is-urgent" href="agent.php?id=10&amp;tab=timeline" title="2 open alerts, 1 urgent">2 alerts</a>'), 'Alert tag leads to the alerts on that computer');
list_check(str_contains($row, '<a class="cl-tag is-urgent" href="agent.php?id=10&amp;tab=software"') && str_contains($row, '>2 critical updates</a>'), 'Update tag leads to its updates');
list_check(str_contains($row, 'data-attn="1"') && str_contains($row, 'data-remote="1"') && str_contains($row, 'href="remote.php?id=10">Connect</a>'), 'Connect stays one click away');
list_check(str_contains($row, 'data-search="frontdesk-02 hd-fd-02 harbor dental main office windows 11 pro"') && str_contains($row, 'data-user="dana.w"'), 'Filter text');
list_check(!str_contains($h, '203.0.113.') && !str_contains($h, '10.0.4.21') && !str_contains($h, '412880113'), 'No address or remote-access id is printed');

$row = $rowOf($h, 11);
list_check(str_contains($row, 'class="cl-row"') && str_contains($row, 'data-online="0"') && str_contains($row, '<span data-cl-status-text>Offline</span>'), 'Offline is said in words');
list_check(str_contains($row, '<a class="cl-tag is-caution" href="agent.php?id=11&amp;tab=timeline" title="1 open alert">1 alert</a>'), 'A warning alert is amber');
list_check(str_contains($row, '<span class="tag test-patch">no scan</span>'), 'No update report yet is said through the shared update-state renderer');
list_check(str_contains($row, 'href="agent.php?id=11">View&nbsp;details</a>') && str_contains($row, 'data-remote="0"'), 'No connection offered where none is allowed');
list_check(str_contains($row, 'data-cl-user>—</td>'), 'Nobody signed in shows a dash');

$row = $rowOf($h, 13);
list_check(str_contains($row, '<span class="cl-tag is-urgent" title="Network quarantined') && str_contains($row, '>Isolated</span>'), 'Isolated tag from the measured flag');
list_check(str_contains($row, '<span class="cl-quiet">Not linked to a client yet</span>') && str_contains($row, 'data-client="0"'), 'A computer without a client says so');
$row = $rowOf($h, 14);
list_check(str_contains($row, '<a class="cl-tag is-caution" href="agent.php?id=14&amp;tab=software" title="3 updates are waiting">3 updates</a>'), 'Ordinary updates are amber');
list_check(!str_contains($row, 'test-patch'), 'A computer that has reported gets no "no scan" tag');
list_check(str_contains($row, 'data-cl-user title="TANNER\luis.r">luis.<wbr>r</td>') && str_contains($row, 'data-user="TANNER\luis.r"'), 'A domain sign-in shows the person; the full name stays in the tooltip and the filter');
list_check(!str_contains($rowOf($h, 13), 'test-patch'), 'A Mac has no Windows update scan to wait for, so it gets no "no scan" tag');

list_check(preg_match('/<div class="cl-callout"[\s\S]*?1 computer needs critical updates\.[\s\S]*?href="patches\.php">Go to Updates<\/a>/', $h) === 1, 'Critical updates keep their one-click link to Updates');
list_check(!str_contains($h, 'href="deploy.php">Add computer</a>'), 'No Add computer button of its own beside the one in the top bar');
list_check(str_contains($h, 'assets/css/computers.css?v=synthetic') && str_contains($h, 'assets/js/computers.js?v=synthetic'), 'Page stylesheet and script, versioned');
list_check(stripos($h, '<form') === false, 'A read-only list: no form');
list_check($r['csrf_calls'] === 0 && !str_contains($h, 'data-sr-computers-choice'), 'A technician gets no script selection or CSRF token');
list_check(!str_contains($h, 'data-mp-onboarding-reminder'), 'A technician gets no setup reminder');
list_check(str_contains($h, '<span id="cl-fresh" hidden>Status updates every 20 seconds.</span>'), 'The freshness line waits for the script that keeps it true');
list_check(str_contains($h, '<span id="cl-stale" class="cl-stale" role="status" hidden>Status may be out of date.'), 'A line for when status cannot be read, hidden until it is needed');
list_check(preg_match('/<label class="cl-sortby">\s*<span>Sort by<\/span>\s*<select id="cl-sort">/', $h) === 1 && substr_count($h, '<option value="seen.desc">') === 1, 'A labelled sort select for screens without column heads');
list_check(str_contains($rowOf($h, 10), 'data-platform="windows"') && str_contains($rowOf($h, 13), 'data-platform="macos"'), 'Each row says its platform, so the script knows when to ask the server');

// An administrator in workspace 2 sees only workspace 2, including its own counts.
$r = $run(['tenant_id' => 2, 'role' => 'admin'], $sql, $patch, true);
$h = $r['html'];
list_check($r['status'] === 200 && $r['receipt_tenant'] === 2 && substr_count($h, 'data-cl-row') === 2, 'Workspace 2 sees its two computers');
foreach (['FRONTDESK', 'TANNER', 'Loose', 'Harbor Dental', 'Tanner Engineering', 'dana.w', 'luis.r'] as $foreign) {
    list_check(!str_contains($h, $foreign), "Workspace 2 is shown nothing of workspace 1 ($foreign)");
}
list_check(str_contains($rowOf($h, 20), 'title="3 open alerts, 1 urgent">3 alerts</a>') && str_contains($rowOf($h, 21), 'title="1 open alert">1 alert</a>'), "Workspace 2's own alert counts");
list_check(str_contains($rowOf($h, 21), 'Not linked to a client yet') && !str_contains($h, 'client.php?id=1"'), "A computer pointing at another workspace's client shows no client");
list_check(preg_match('/<option value="2">Bayside Realty<\/option>\s*<option value="0">/', $h) === 1 && !str_contains($h, '<option value="1">'), "Client choices are workspace 2's only");
list_check(str_contains($h, 'data-mp-onboarding-reminder') && str_contains($h, 'href="onboarding.php">Continue setup</a>'), 'An administrator who paused setup keeps the reminder');
list_check($r['csrf_calls'] === 1
    && preg_match('/<form\b[^>]*id="sr-computers-form"[^>]*method="post"[^>]*action="script_run_new\.php"/', $h) === 1
    && str_contains($h, '<input type="hidden" name="csrf" value="synthetic-csrf">'),
    'The administrator selection hands off to review with the token from the explicitly loaded auth library');
list_check(substr_count($h, 'data-sr-computers-choice') === 2
    && str_contains($rowOf($h, 20), 'form="sr-computers-form" name="computers[]" value="20"')
    && str_contains($rowOf($h, 21), 'form="sr-computers-form" name="computers[]" value="21"'),
    'Only this workspace\'s two computers can be selected for review');

// The alert read fails: the page still renders and says so. It never shows "none".
$r = $run(['tenant_id' => 1, 'role' => 'tech'], $sql . 'DROP TABLE alerts;', $patch);
$h = $r['html'];
list_check($r['status'] === 200 && substr_count($h, 'data-cl-row') === 4, 'The list still renders without alert counts');
list_check(str_contains($h, 'Alert counts could not load. <a href="alerts.php">View alerts</a>.') && !str_contains($h, 'none with') && !str_contains($h, 'tab=timeline'), 'A failed count is said; no alert tag is invented; Alerts is still one click away');

// A quiet workspace says "none" only because the read succeeded.
$r = $run(['tenant_id' => 1, 'role' => 'tech'], $sql . 'DELETE FROM alerts;', []);
list_check(str_contains($r['html'], 'none with <a href="alerts.php">open alerts</a>.') && !str_contains($r['html'], 'cl-callout'), 'No alerts and no critical updates: one plain sentence, no callout, and the link to Alerts stays');
list_check(!str_contains($r['html'], 'test-patch'), 'Update reporting off: no "no scan" tags');

// No computers yet: what will appear, and one button.
$r = $run(['tenant_id' => 3, 'role' => 'tech'], $sql, []);
$h = $r['html'];
list_check($r['status'] === 200 && str_contains($h, '<h3>No computers yet</h3>') && str_contains($h, 'Add the first computer for a client and it appears here within a minute.'), 'Empty state says what will appear');
list_check(substr_count($h, 'href="deploy.php">Add computer</a>') === 1 && !str_contains($h, 'cl-table') && !str_contains($h, 'data-cl-toolbar'), 'Empty state has one button and no empty table');
list_check(substr_count($h, 'href="alerts.php"') === 1, 'Even an empty workspace keeps its link to Alerts');

echo "Computer list: $count checks passed\n";
