<?php
/**
 * Phase 6 build 6.0a — script-signal alerts: hermetic portal tests. CLI only, SQLite for ignores.
 *
 *   php portal/tests/script_signal_test.php
 *
 * The evaluator is pure. The completion handler is plumbing over an injected PDO plus the four
 * alert-lifecycle functions, which this suite STUBS BEFORE loading the library (the library loads
 * the real alert/svc libraries only when the functions are absent). Asserts: the marker contract,
 * the fail-closed no-lib path, attribution gating, error-run inertness, open-once + refresh
 * semantics, and the exact threshold-engine choreography (insert→enqueue('open')→svc('opened');
 * resolve→enqueue('resolve')→svc('resolved')).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* ── Lifecycle stubs (captured, not executed). Defined BEFORE the library loads so it skips the
     real alert/svc libraries — this suite never touches config, database, email, or svc_outbox. ── */
$GLOBALS['calls'] = [];
function alert_insert(PDO $pdo, int $agentId, string $ruleKey, string $mk, string $inst, string $sev,
                      string $op, ?float $thr, ?float $val, string $msg, string $now): int {
    $GLOBALS['calls'][] = ['insert', $agentId, $ruleKey, $mk, $inst, $sev, $op, $thr, $val, $msg];
    return 555;
}
function alert_resolve(PDO $pdo, int $alertId, ?float $val, string $now): void {
    $GLOBALS['calls'][] = ['resolve', $alertId, $val];
}
function alert_enqueue(PDO $pdo, int $alertId, string $event, array $extraEmailTo = [], ?string $suppressReason = null): void {
    $GLOBALS['calls'][] = ['enqueue', $alertId, $event];
}
function svc_notify_alert_event(PDO $pdo, int $alertId, string $event): void {
    $GLOBALS['calls'][] = ['svc', $alertId, $event];
}
function tenant_require(): int { return 1; }
function mp_active_tenant_write(PDO $pdo, int $tenantId, callable $write): mixed { return $write($pdo); }
function tenant_prepare(PDO $pdo,string $sql,?int $tenantId=null): PDOStatement { return $pdo->prepare($sql); }

require_once dirname(__DIR__) . '/lib/alert_ignore.php';
require_once __DIR__.'/fixtures/alert_functions.php';
eval(alert_test_functions(['alert_human_resolve_only']));
require_once dirname(__DIR__) . '/lib/script_signal.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── Capture PDO double: records prepares/executes; serves scripted fetch/fetchColumn answers. ── */
final class SigStmt extends PDOStatement
{
    public array $rec;
    private SigPdo $pdo;
    public function __construct(SigPdo $pdo, string $sql)
    {
        $this->pdo = $pdo;
        $this->rec = ['sql' => $sql, 'params' => null];
    }
    public function execute(?array $params = null): bool
    {
        $this->rec['params'] = $params;
        $this->pdo->executed[] = $this->rec;
        return true;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return array_shift($this->pdo->fetchQueue);
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return array_shift($this->pdo->columnQueue);
    }
}
final class SigPdo extends PDO
{
    /** @var list<array{sql:string,params:?array}> */
    public array $executed = [];
    /** @var list<mixed> */ public array $fetchQueue = [];
    /** @var list<mixed> */ public array $columnQueue = [];
    public function __construct() {}   // never a real connection
    public function getAttribute(int $attribute): mixed { return $attribute === PDO::ATTR_DRIVER_NAME ? 'sqlite' : null; }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (!str_contains($query, 'sqlite_master')) throw new LogicException('Unexpected metadata query');
        return new SigStmt($this, $query); // empty column queue: the optional table is absent
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new SigStmt($this, $query);
    }
}

/* ── 1. The pure evaluator honours the marker contract. ──────────────────────────────────────── */
t('A: empty output is healthy', script_signal_eval('') === null);
t('B: plain output is healthy', script_signal_eval("all good\nnothing here") === null);
t('C: a marker line yields its message', script_signal_eval('MP-ALERT: disk full') === 'disk full');
t('D: the FIRST marker line wins', script_signal_eval("noise\nMP-ALERT: first\nMP-ALERT: second") === 'first');
t('E: CRLF and leading whitespace are tolerated', script_signal_eval("line one\r\n  MP-ALERT: reboot pending\r\ntail") === 'reboot pending');
t('F: an empty message falls back to the fixed literal', script_signal_eval('MP-ALERT:   ') === 'scheduled script reported a finding');
t('G: the message is bounded at 500 chars', strlen((string)script_signal_eval('MP-ALERT: ' . str_repeat('x', 900))) === 500);
t('H: a marker must start the (trimmed) line', script_signal_eval('echo MP-ALERT: not a marker') === null);

/* ── 2. The handler fails closed without attribution or on invalid input. ────────────────────── */
$reset = static function (): SigPdo { $GLOBALS['calls'] = []; return new SigPdo(); };

$pdo = $reset();
script_signal_handle_completion($pdo, 0, 5, 'done', 'MP-ALERT: x');
t('I: job_id 0 does nothing at all', $pdo->executed === [] && $GLOBALS['calls'] === []);

$pdo = $reset();   // fetchQueue empty => no link row
script_signal_handle_completion($pdo, 10, 5, 'done', 'MP-ALERT: disk full');
t('J: no attribution row => one lookup and NO alert work',
    count($pdo->executed) === 1 && str_contains($pdo->executed[0]['sql'], 'script_dispatch_links') && $GLOBALS['calls'] === []);

$pdo = $reset();
$pdo->fetchQueue = [['schedule_id' => 7, 'script_id' => 13]];
script_signal_handle_completion($pdo, 10, 5, 'error', 'MP-ALERT: disk full');
t('K: an errored run is inert (no state read, no writes, no lifecycle calls)',
    count($pdo->executed) === 1 && $GLOBALS['calls'] === []);

/* ── 3. A finding opens exactly once; a repeat refreshes without re-paging. ──────────────────── */
$pdo = $reset();
$pdo->fetchQueue = [['schedule_id' => 7, 'script_id' => 13]];
$pdo->columnQueue = [null];    // owned computer, no open alert
script_signal_handle_completion($pdo, 10, 5, 'done', "REBOOT PENDING. Reasons: CBS\nMP-ALERT: Reboot pending — CBS");
$c = $GLOBALS['calls'];
t('L: a new finding inserts the alert with the signal identity',
    ($c[0] ?? null) === ['insert', 5, 'script_signal', 'script#13', 'schedule#7', 'warning', 'gte', 1.0, 1.0, 'Reboot pending — CBS']);
t('M: open choreography = insert → enqueue(open) → svc(opened)',
    ($c[1] ?? null) === ['enqueue', 555, 'open'] && ($c[2] ?? null) === ['svc', 555, 'opened'] && count($c) === 3);

$GLOBALS['calls'] = [];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE script_dispatch_links(job_id INT,schedule_id INT,script_id INT);
    CREATE TABLE agents(id INT,tenant_id INT,client_id INT,is_archived INT);
    CREATE TABLE alerts(id INT,agent_id INT,rule_key TEXT,instance TEXT,status TEXT);
    CREATE TABLE alert_ignores(tenant_id INT,scope TEXT,agent_id INT,client_id INT,rule_key TEXT,restored_at TEXT);
    INSERT INTO script_dispatch_links VALUES(10,7,13);
    INSERT INTO agents VALUES(6,1,9,0);
    INSERT INTO alert_ignores VALUES(1,'device',6,NULL,'script_signal',NULL)");
script_signal_handle_completion($db, 10, 6, 'done', 'MP-ALERT: Reboot pending');
t('A finding covered by a device ignore neither opens nor notifies', $GLOBALS['calls'] === []);
$db->exec("UPDATE alert_ignores SET restored_at=CURRENT_TIMESTAMP");
script_signal_handle_completion($db, 10, 6, 'done', 'MP-ALERT: Reboot pending');
t('The next finding after restore uses the normal open path', array_column($GLOBALS['calls'],0) === ['insert','enqueue','svc']);

$pdo = $reset();
$pdo->fetchQueue = [['schedule_id' => 7, 'script_id' => 13]];
$pdo->columnQueue = [false];   // no active computer in the current tenant
script_signal_handle_completion($pdo, 10, 5, 'done', 'MP-ALERT: Reboot pending');
t('A late finding after removal cannot reopen an incident', $GLOBALS['calls'] === []);

$pdo = $reset();
$pdo->fetchQueue = [['schedule_id' => 7, 'script_id' => 13]];
$pdo->columnQueue = ['42'];    // already open
script_signal_handle_completion($pdo, 11, 5, 'done', 'MP-ALERT: Reboot pending — CBS; Windows Update');
$c = $GLOBALS['calls'];
$upd = end($pdo->executed);
t('N: a repeat finding only REFRESHES the open alert (no insert/enqueue/svc; no duplicate)',
    $GLOBALS['calls'] === [] && str_contains((string)$upd['sql'], "UPDATE alerts SET message=?, last_val=? WHERE id=? AND status IN ('open','acked')")
    && $upd['params'] === ['Reboot pending — CBS; Windows Update', 1.0, 42]);

/* ── 4. A clean run resolves an open alert with the full resolve choreography. ──────────────── */
$fileRenamesOnly = 'Pending file renames were found. They do not require a restart on their own.';
t('O1: file renames alone yield no finding', script_signal_eval($fileRenamesOnly) === null);
foreach (['clean' => 'No reboot pending.', 'file-renames-only' => $fileRenamesOnly] as $case => $output) {
    $pdo = $reset();
    $pdo->fetchQueue = [['schedule_id' => 7, 'script_id' => 13]];
    $pdo->columnQueue = ['42'];
    script_signal_handle_completion($pdo, 12, 5, 'done', $output);
    t("O: a $case run resolves with resolve → enqueue(resolve) → svc(resolved)", $GLOBALS['calls'] === [
        ['resolve', 42, 0.0], ['enqueue', 42, 'resolve'], ['svc', 42, 'resolved'],
    ]);
}

$pdo = $reset();
$pdo->fetchQueue = [['schedule_id' => 7, 'script_id' => 13]];
$pdo->columnQueue = [null];
script_signal_handle_completion($pdo, 13, 5, 'done', 'No reboot pending.');
t('P: a clean run with nothing open does nothing',
    count($pdo->executed) === 2 && $GLOBALS['calls'] === []);

/* ── 5. A database failure inside the handler never escapes (the result write must survive). ── */
final class BomPdo extends PDO
{
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        throw new RuntimeException('boom');
    }
}
$GLOBALS['calls'] = [];
script_signal_handle_completion(new BomPdo(), 10, 5, 'done', 'MP-ALERT: x');
t('Q: a throwing database layer is swallowed (never breaks the job-result write)', true);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL ? 1 : 0);
