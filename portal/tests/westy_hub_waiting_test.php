<?php
/**
 * Westy home: the "an approval is waiting" reminder, and saved sessions in plain words. CLI only, HERMETIC.
 *
 *   php portal/tests/westy_hub_waiting_test.php
 *
 * Runs the REAL lib/westy_hub.php with the REAL lib/westy_alert_queue.php and lib/westy_queue_policy.php
 * (so "who may be told" is the queue's own owner rule, not a copy of it) over a small SQLite database
 * with two workspaces. Only the tenancy seam is a stand-in. Names and words are made up.
 *
 * It proves the reminder is told to the person who started the queue or to an administrator and to
 * nobody else, counts only approvals that are really waiting, never crosses a workspace, never reads
 * the proposed operation, writes nothing, and answers "no reminder" for every kind of failure. G does the
 * same for the Alert queue tab on Westy's pages: offered under the same owner rule, while a queue is open.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

final class TenantScopeMissing extends RuntimeException {}
final class TenantNotScoped extends LogicException {}
$GLOBALS['test_tenant'] = 7; $GLOBALS['test_reads'] = [];
function tenant_require(): int { return (int)$GLOBALS['test_tenant']; }
function tenant_query(PDO $pdo, string $sql, array $args = [], ?int $tenantId = null): PDOStatement
{
    $GLOBALS['test_reads'][] = $sql;
    if (($GLOBALS['test_refuse'] ?? false) === true) throw new TenantScopeMissing('no workspace in scope');
    $q = $pdo->prepare($sql); $q->execute($args); return $q;
}
function tenant_prepare(PDO $pdo, string $sql, ?int $tenantId = null): PDOStatement { return $pdo->prepare($sql); }

require_once dirname(__DIR__) . '/lib/westy_alert_queue.php';
require_once dirname(__DIR__) . '/lib/westy_hub.php';

$passed = 0; $failed = 0;
function hub_check(string $label, bool $ok): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$future = gmdate('Y-m-d H:i:s', time() + 600);
$past   = gmdate('Y-m-d H:i:s', time() - 600);
$OPERATION = 'made-up-operation';   // stands for the proposed operation's bytes
$schema = "
CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, role TEXT, is_active INTEGER);
CREATE TABLE westy_alert_queues (id TEXT PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, status TEXT, active_tenant INTEGER);
CREATE TABLE westy_alert_queue_items (id INTEGER PRIMARY KEY, tenant_id INTEGER, queue_id TEXT, position INTEGER, device_name TEXT, alert_message TEXT, status TEXT);
CREATE TABLE westy_queue_approvals (id INTEGER PRIMARY KEY, tenant_id INTEGER, item_id INTEGER, kind TEXT, script TEXT, status TEXT, expires_at TEXT);
INSERT INTO users VALUES (9, 7, 'tech', 1), (10, 7, 'tech', 1), (11, 7, 'admin', 1), (12, 7, 'tech', 0), (13, 7, 'viewer', 1), (20, 8, 'admin', 1), (21, 8, 'tech', 1);
";
$fresh = static function (string $more = '') use ($schema): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec($schema . $more);
    return $pdo;
};
$who = static fn(int $id, string $role): array => ['id' => $id, 'role' => $role];
// Workspace 7: technician 9 started the running queue. Its first active item has an approval waiting.
$queue = "
INSERT INTO westy_alert_queues VALUES ('queue-seven', 7, 9, 'running', 7), ('queue-eight', 8, 21, 'running', 8), ('queue-old', 7, 10, 'stopped', NULL);
INSERT INTO westy_alert_queue_items VALUES
    (1, 7, 'queue-seven', 1, 'FRONTDESK-02', 'Storage almost full', 'active'),
    (2, 7, 'queue-seven', 2, 'BACK-OFFICE-01', 'Print queue stuck', 'active'),
    (3, 7, 'queue-seven', 3, 'LAB-03', 'Service stopped', 'pending'),
    (4, 8, 'queue-eight', 1, 'THEIR-SERVER', 'Their private alert', 'active'),
    (5, 7, 'queue-old', 1, 'OLD-PC', 'An alert from a queue that ended', 'active');
INSERT INTO westy_queue_approvals VALUES
    (1, 7, 1, 'repair', '$OPERATION', 'pending', '$future'),
    (2, 7, 2, 'repair', '$OPERATION', 'pending', '$future'),
    (3, 7, 2, 'repair', '$OPERATION', 'approved', '$future'),
    (4, 7, 2, 'repair', '$OPERATION', 'pending', '$past'),
    (5, 7, 3, 'repair', '$OPERATION', 'pending', '$future'),
    (6, 8, 4, 'repair', '$OPERATION', 'pending', '$future'),
    (7, 7, 5, 'repair', '$OPERATION', 'pending', '$future');
";

/* ── A. Who is told, and what ───────────────────────────────────────────────────────────────── */
$pdo = $fresh($queue);
$own = mp_westy_hub_waiting($pdo, $who(9, 'tech'));
hub_check('A1: the person who started the queue is told', $own !== null && $own['queue_id'] === 'queue-seven' && $own['own'] === true);
hub_check('A2: only approvals that are really waiting are counted (pending, not expired, on an item being worked on)', $own !== null && $own['count'] === 2);
hub_check('A3: the first one is named by its alert and its computer', $own !== null && $own['alert_message'] === 'Storage almost full' && $own['device_name'] === 'FRONTDESK-02');
hub_check('A4: the answer has five fields and none of them is the operation', $own !== null
    && array_keys($own) === ['queue_id', 'count', 'own', 'alert_message', 'device_name'] && !str_contains(json_encode($own), 'made-up-operation'));
$admin = mp_westy_hub_waiting($pdo, $who(11, 'admin'));
hub_check('A5: an administrator is told too, and it is not called theirs', $admin !== null && $admin['count'] === 2 && $admin['own'] === false);
hub_check('A6: another technician is told nothing', mp_westy_hub_waiting($pdo, $who(10, 'tech')) === null);
hub_check('A7: a switched-off account is told nothing, even its own queue', (static function () use ($fresh, $queue, $who): bool {
    $p = $fresh($queue); $p->exec("UPDATE westy_alert_queues SET user_id = 12 WHERE id = 'queue-seven'");
    return mp_westy_hub_waiting($p, $who(12, 'tech')) === null;
})());
hub_check('A8: a role that is not staff is told nothing', mp_westy_hub_waiting($pdo, $who(13, 'viewer')) === null);
hub_check('A9: a session that claims administrator is checked against the account, not believed', mp_westy_hub_waiting($pdo, $who(10, 'admin')) === null);
hub_check('A10: nobody, or a number that is nobody, is told nothing', mp_westy_hub_waiting($pdo, []) === null && mp_westy_hub_waiting($pdo, $who(999, 'admin')) === null);

/* ── B. Workspaces never cross ──────────────────────────────────────────────────────────────── */
$GLOBALS['test_tenant'] = 8;
$theirs = mp_westy_hub_waiting($pdo, $who(21, 'tech'));
hub_check('B1: the other workspace sees its own queue only', $theirs !== null && $theirs['queue_id'] === 'queue-eight' && $theirs['count'] === 1
    && $theirs['alert_message'] === 'Their private alert' && $theirs['device_name'] === 'THEIR-SERVER');
hub_check('B2: our person, signed in over there, is told nothing', mp_westy_hub_waiting($pdo, $who(9, 'tech')) === null && mp_westy_hub_waiting($pdo, $who(11, 'admin')) === null);
$GLOBALS['test_tenant'] = 7;
hub_check('B3: and their person is told nothing here', mp_westy_hub_waiting($pdo, $who(21, 'tech')) === null && mp_westy_hub_waiting($pdo, $who(20, 'admin')) === null);
$again = mp_westy_hub_waiting($pdo, $who(9, 'tech'));
hub_check('B4: nothing of theirs is in our answer', $again !== null && !str_contains(json_encode($again), 'Their') && !str_contains(json_encode($again), 'THEIR'));

/* ── C. When there is nothing to say ────────────────────────────────────────────────────────── */
$none = static function (string $change, string $label) use ($fresh, $queue, $who): void {
    $p = $fresh($queue); $p->exec($change);
    hub_check($label, mp_westy_hub_waiting($p, $who(9, 'tech')) === null && mp_westy_hub_waiting($p, $who(11, 'admin')) === null);
};
$none("UPDATE westy_queue_approvals SET status = 'approved' WHERE tenant_id = 7", 'C1: every approval already answered: no reminder');
$none("UPDATE westy_queue_approvals SET expires_at = '$past' WHERE tenant_id = 7", 'C2: every approval expired: no reminder');
$none("UPDATE westy_alert_queue_items SET status = 'done' WHERE tenant_id = 7", 'C3: no item being worked on: no reminder');
$none("UPDATE westy_alert_queues SET active_tenant = NULL WHERE id = 'queue-seven'", 'C4: the queue has ended: no reminder (an ended queue\'s approvals are not waiting)');
$none("DELETE FROM westy_queue_approvals", 'C5: no approvals at all: no reminder');
$bare = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$bare->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, role TEXT, is_active INTEGER)');
hub_check('C6: an installation without the queue: no reminder, no error', mp_westy_hub_waiting($bare, $who(9, 'tech')) === null);
$half = $fresh(); $half->exec('DROP TABLE westy_queue_approvals');
hub_check('C7: storage that is only partly there: no reminder, no error', mp_westy_hub_waiting($half, $who(9, 'tech')) === null);
$broken = $fresh($queue); $broken->exec('DROP TABLE users');
hub_check('C8: the owner check cannot be made: no reminder (never "told anyway")', mp_westy_hub_waiting($broken, $who(9, 'tech')) === null);

/* ── D. A refusal by the tenancy seam is passed on, not swallowed ───────────────────────────── */
$GLOBALS['test_refuse'] = true; $refused = false;
try { mp_westy_hub_waiting($fresh($queue), $who(9, 'tech')); } catch (TenantScopeMissing) { $refused = true; }
$GLOBALS['test_refuse'] = false;
hub_check('D1: no workspace in scope is an error, not "nothing waiting"', $refused);

/* ── E. It only reads, and never reads the operation ────────────────────────────────────────── */
$pdo = $fresh($queue);
$before = [$pdo->query('SELECT COUNT(*), GROUP_CONCAT(status) FROM westy_queue_approvals')->fetch(PDO::FETCH_NUM),
    $pdo->query('SELECT COUNT(*), GROUP_CONCAT(status) FROM westy_alert_queue_items')->fetch(PDO::FETCH_NUM),
    $pdo->query('SELECT COUNT(*), GROUP_CONCAT(status) FROM westy_alert_queues')->fetch(PDO::FETCH_NUM)];
$GLOBALS['test_reads'] = [];
mp_westy_hub_waiting($pdo, $who(9, 'tech')); mp_westy_hub_waiting($pdo, $who(11, 'admin')); mp_westy_hub_waiting($pdo, $who(10, 'tech'));
$after = [$pdo->query('SELECT COUNT(*), GROUP_CONCAT(status) FROM westy_queue_approvals')->fetch(PDO::FETCH_NUM),
    $pdo->query('SELECT COUNT(*), GROUP_CONCAT(status) FROM westy_alert_queue_items')->fetch(PDO::FETCH_NUM),
    $pdo->query('SELECT COUNT(*), GROUP_CONCAT(status) FROM westy_alert_queues')->fetch(PDO::FETCH_NUM)];
hub_check('E1: asking changes nothing', $before === $after);
$reads = implode("\n", $GLOBALS['test_reads']);
hub_check('E2: every statement is a read', $GLOBALS['test_reads'] !== [] && preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP)\b/i', $reads) === 0);
$source = str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__) . '/lib/westy_hub.php'));
$helper = substr($source, (int)strpos($source, 'function mp_westy_hub_waiting('));
hub_check('E3: the reminder\'s own read names two columns, and the operation is not one of them',
    str_contains($helper, 'SELECT i.alert_message,i.device_name FROM westy_queue_approvals a') && preg_match('/\ba\.(script|script_sha256|reason|impact)\b/', $helper) === 0);
hub_check('E4: who may be told is the queue\'s own rule, called, not copied', str_contains($helper, "westy_queue_assert_owner(\$pdo, \$queue, (int)(\$user['id'] ?? 0), (string)(\$user['role'] ?? ''));")
    && strpos($helper, 'westy_queue_assert_owner(') < strpos($helper, 'SELECT i.alert_message'));

/* ── F. A saved session's state, in plain words ─────────────────────────────────────────────── */
$state = static fn(string $s): array => mp_westy_hub_session_state($s);
hub_check('F1: working and waiting are in progress', $state('active') === ['label' => 'Working on it', 'tone' => 'tag-running', 'open' => true]
    && $state('awaiting_approval') === ['label' => 'Needs approval', 'tone' => 'tag-queued', 'open' => true]);
hub_check('F2: done, stopped and failed are finished', $state('done') === ['label' => 'Report ready', 'tone' => 'tag-done', 'open' => false]
    && $state('aborted') === ['label' => 'Stopped', 'tone' => '', 'open' => false]
    && $state('error') === ['label' => "Couldn't finish", 'tone' => 'tag-error', 'open' => false]);
hub_check('F3: a state this page does not know is shown as stored, in progress, never hidden', $state('some_future_state') === ['label' => 'some_future_state', 'tone' => '', 'open' => true]
    && $state('')['label'] === 'Unknown');
hub_check('F4: a failure never reads as success', $state('error')['tone'] !== 'tag-done' && $state('aborted')['label'] !== 'Report ready');

/* ── G. The Alert queue tab on Westy's pages (westy_queue_open_for(), lib/westy_alert_queue.php) ── */
$open = static fn(PDO $p, array $user): ?string => westy_queue_open_for($p, $user);
$pdo = $fresh($queue);
hub_check('G1: the running queue is offered to the person who started it and to an administrator',
    $open($pdo, $who(9, 'tech')) === 'queue-seven' && $open($pdo, $who(11, 'admin')) === 'queue-seven');
hub_check('G2: and to nobody else: another technician, a switched-off account, a role that is not staff, a claimed administrator, nobody',
    $open($pdo, $who(10, 'tech')) === null && $open($pdo, $who(13, 'viewer')) === null && $open($pdo, $who(10, 'admin')) === null
    && $open($pdo, []) === null && $open($pdo, $who(999, 'admin')) === null
    && (static function () use ($fresh, $queue, $who, $open): bool {
        $p = $fresh($queue); $p->exec("UPDATE westy_alert_queues SET user_id = 12 WHERE id = 'queue-seven'");
        return $open($p, $who(12, 'tech')) === null;
    })());
$GLOBALS['test_tenant'] = 8;
$theirsOpen = $open($pdo, $who(21, 'tech')); $oursThere = $open($pdo, $who(9, 'tech'));
$GLOBALS['test_tenant'] = 7;
hub_check('G3: workspaces never cross', $theirsOpen === 'queue-eight' && $oursThere === null && $open($pdo, $who(21, 'tech')) === null);
$tabFor = static function (string $change) use ($fresh, $queue, $who, $open): ?string { $p = $fresh($queue); $p->exec($change); return $open($p, $who(9, 'tech')); };
hub_check('G4: an open queue is a tab whether or not an approval is waiting; an ended one is not',
    $tabFor("UPDATE westy_queue_approvals SET status = 'approved' WHERE tenant_id = 7") === 'queue-seven'
    && $tabFor('DELETE FROM westy_queue_approvals') === 'queue-seven'
    && $tabFor("UPDATE westy_alert_queues SET active_tenant = NULL WHERE id = 'queue-seven'") === null);
hub_check('G5: no storage, part of it, or an owner check that cannot be made is no tab and no error',
    $open($bare, $who(9, 'tech')) === null && $open($half, $who(9, 'tech')) === null && $open($broken, $who(9, 'tech')) === null);
$GLOBALS['test_refuse'] = true; $refused = false;
try { $open($fresh($queue), $who(9, 'tech')); } catch (TenantScopeMissing) { $refused = true; }
$GLOBALS['test_refuse'] = false;
hub_check('G6: no workspace in scope is an error, not "no queue"', $refused);
$pdo = $fresh($queue);
$before = $pdo->query('SELECT COUNT(*), GROUP_CONCAT(id), GROUP_CONCAT(status) FROM westy_alert_queues')->fetch(PDO::FETCH_NUM);
$GLOBALS['test_reads'] = [];
$open($pdo, $who(9, 'tech')); $open($pdo, $who(11, 'admin')); $open($pdo, $who(10, 'tech'));
hub_check('G7: asking only reads', $GLOBALS['test_reads'] !== [] && preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP)\b/i', implode("\n", $GLOBALS['test_reads'])) === 0
    && $pdo->query('SELECT COUNT(*), GROUP_CONCAT(id), GROUP_CONCAT(status) FROM westy_alert_queues')->fetch(PDO::FETCH_NUM) === $before);
hub_check('G8: Westy home asks through its own helper, which gives the queue\'s answer for everyone',
    mp_westy_hub_queue_open($pdo, $who(9, 'tech')) === 'queue-seven' && mp_westy_hub_queue_open($pdo, $who(11, 'admin')) === 'queue-seven'
    && mp_westy_hub_queue_open($pdo, $who(10, 'tech')) === null && mp_westy_hub_queue_open($bare, $who(9, 'tech')) === null);

echo $failed === 0 ? "WESTY HUB TESTS: $passed passed, 0 failed\n" : "WESTY HUB TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
