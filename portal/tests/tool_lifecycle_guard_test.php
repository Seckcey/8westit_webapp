<?php
/** Lifecycle-safe governed-tool status transitions. CLI only; hermetic SQLite. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('MP_TOOLS_LIFECYCLE_SEAM_ONLY', true);
require_once dirname(__DIR__) . '/lib/tools.php';

$pass = 0; $fail = 0;
function tlg_check(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec(
    'CREATE TABLE tool_invocations (
        id INTEGER PRIMARY KEY,
        status TEXT NOT NULL,
        job_id INTEGER NULL,
        reason TEXT NULL,
        decided_at TEXT NULL
    )'
);
$pdo->exec(
    'CREATE TABLE jobs (
        id INTEGER PRIMARY KEY,
        status TEXT NOT NULL
    )'
);
$pdo->exec("INSERT INTO tool_invocations (id,status,reason) VALUES
    (1,'approved',NULL),
    (2,'expired','Expired by tenant lifecycle transition'),
    (3,'approved',NULL),
    (4,'expired','Expired by tenant lifecycle transition'),
    (5,'done',NULL),
    (6,'approved',NULL),
    (7,'approved',NULL),
    (8,'approved',NULL),
    (9,'approved',NULL)");
$pdo->exec("INSERT INTO tool_invocations (id,status,job_id,reason) VALUES
    (10,'dispatched',98,NULL)");
$pdo->exec("INSERT INTO jobs (id,status) VALUES
    (91,'running'),
    (92,'running'),
    (93,'running'),
    (94,'expired'),
    (95,'done'),
    (96,'error')");

tlg_check('dispatch failure advances an approved row',
    tool_invocation_mark_dispatch_failed($pdo, 1));
$one = $pdo->query('SELECT status,reason FROM tool_invocations WHERE id=1')->fetch(PDO::FETCH_ASSOC);
tlg_check('dispatch failure records the terminal error reason',
    $one === ['status' => 'error', 'reason' => 'dispatch_failed']);

tlg_check('dispatch failure cannot overwrite lifecycle expiry',
    !tool_invocation_mark_dispatch_failed($pdo, 2));
$two = $pdo->query('SELECT status,reason FROM tool_invocations WHERE id=2')->fetch(PDO::FETCH_ASSOC);
tlg_check('lifecycle expiry and reason survive a stale failure path',
    $two === ['status' => 'expired', 'reason' => 'Expired by tenant lifecycle transition']);

tlg_check('successful dispatch links an approved invocation',
    tool_invocation_link_dispatched($pdo, 3, 91));
$three = $pdo->query('SELECT status,job_id,reason FROM tool_invocations WHERE id=3')->fetch(PDO::FETCH_ASSOC);
tlg_check('approved invocation becomes dispatched with its job link',
    $three === ['status' => 'dispatched', 'job_id' => 91, 'reason' => null]);

tlg_check('stale dispatch can retain its link on an expired invocation',
    tool_invocation_link_dispatched($pdo, 4, 92));
$four = $pdo->query('SELECT status,job_id,reason FROM tool_invocations WHERE id=4')->fetch(PDO::FETCH_ASSOC);
tlg_check('linking never revives or rewrites lifecycle expiry',
    $four === [
        'status' => 'expired',
        'job_id' => 92,
        'reason' => 'Expired by tenant lifecycle transition',
    ]);

tlg_check('an unrelated terminal state cannot be linked or changed',
    !tool_invocation_link_dispatched($pdo, 5, 93));
$five = $pdo->query('SELECT status,job_id FROM tool_invocations WHERE id=5')->fetch(PDO::FETCH_ASSOC);
tlg_check('unrelated terminal state remains byte-for-byte intact',
    $five === ['status' => 'done', 'job_id' => null]);

tlg_check('a contract refusal that beats the link is still linked',
    tool_invocation_link_dispatched($pdo, 6, 94));
$six = $pdo->query('SELECT status,job_id,reason FROM tool_invocations WHERE id=6')->fetch(PDO::FETCH_ASSOC);
tlg_check('a fast expired job terminalizes the late-linked invocation',
    $six === ['status' => 'expired', 'job_id' => 94, 'reason' => 'job expired']);

tlg_check('a successful result that beats the link is still linked',
    tool_invocation_link_dispatched($pdo, 7, 95));
$seven = $pdo->query('SELECT status,job_id,reason FROM tool_invocations WHERE id=7')->fetch(PDO::FETCH_ASSOC);
tlg_check('a fast successful job terminalizes the late-linked invocation',
    $seven === ['status' => 'done', 'job_id' => 95, 'reason' => null]);

tlg_check('an error result that beats the link is still linked',
    tool_invocation_link_dispatched($pdo, 8, 96));
$eight = $pdo->query('SELECT status,job_id,reason FROM tool_invocations WHERE id=8')->fetch(PDO::FETCH_ASSOC);
tlg_check('a fast failed job terminalizes the late-linked invocation',
    $eight === ['status' => 'error', 'job_id' => 96, 'reason' => null]);

tlg_check('a missing job cannot be linked',
    !tool_invocation_link_dispatched($pdo, 9, 97));
$nine = $pdo->query('SELECT status,job_id,reason FROM tool_invocations WHERE id=9')->fetch(PDO::FETCH_ASSOC);
tlg_check('a failed late link leaves the approved invocation unchanged',
    $nine === ['status' => 'approved', 'job_id' => null, 'reason' => null]);

tlg_check('the exact post-commit expiry closes one linked invocation',
    tool_invocation_expire_for_job($pdo, 98) === 1);
$ten = $pdo->query('SELECT status,job_id,reason FROM tool_invocations WHERE id=10')->fetch(PDO::FETCH_ASSOC);
tlg_check('exact expiry records the terminal state without consulting or locking jobs',
    $ten === ['status' => 'expired', 'job_id' => 98, 'reason' => 'job expired']);
tlg_check('an exact expiry before the late link is an idempotent no-op',
    tool_invocation_expire_for_job($pdo, 99) === 0);

if ($fail > 0) {
    fwrite(STDERR, "TOOL LIFECYCLE GUARD TESTS: FAIL ($fail failed, $pass passed)\n");
    exit(1);
}
echo "TOOL LIFECYCLE GUARD TESTS: PASS ($pass assertions)\n";
