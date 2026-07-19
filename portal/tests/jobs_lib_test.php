<?php
/**
 * Phase 1.6 slice 2 — canonical job-mint helper: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/jobs_lib_test.php
 *
 * lib/jobs.php is pure plumbing over an injected PDO, so this requires the REAL file and hands it a
 * capture-only PDO double (never a connection). Asserts: each of the four reviewed row shapes emits
 * EXACTLY its historical inline SQL semantics (columns present/absent, literals, param order — in
 * particular that the plain shape leaves queued_at NULL and uses no NOW(), preserving polling-era
 * rows byte-for-byte), the fail-closed rejections mint NOTHING, and the demotion keeps its
 * load-bearing `AND status='running'` no-double-run guard.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/jobs.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── The capture double: records every prepare()d SQL + execute()d params; no I/O. ─────────── */

final class CaptureStmt extends PDOStatement
{
    /** @var array{sql:string,params:?array} */
    public array $rec;
    private CapturePdo $pdo;
    public function __construct(CapturePdo $pdo, string $sql)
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
}

final class CapturePdo extends PDO
{
    /** @var list<array{sql:string,params:?array}> */
    public array $executed = [];
    public string $insertId = '77';
    public function __construct() {}   // never initialize a real connection
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new CaptureStmt($this, $query);
    }
    public function lastInsertId(?string $name = null): string|false
    {
        return $this->insertId;
    }
}

/** Collapse whitespace so multi-line SQL compares canonically. */
function sqlnorm(string $sql): string
{
    return trim(preg_replace('/\s+/', ' ', $sql));
}

/* ── A. Plain shape (classic polling enqueue): DB defaults do the work. ─────────────────────── */
$pdo = new CapturePdo();
$id  = mp_job_insert($pdo, 12, 5, 'powershell', 'Get-Date');
t('A: exactly one statement executed', count($pdo->executed) === 1);
t('A: plain SQL is the historical four-column INSERT',
    sqlnorm($pdo->executed[0]['sql']) === 'INSERT INTO jobs (agent_id, created_by, job_type, payload) VALUES (?,?,?,?)');
t('A: params in canonical order', $pdo->executed[0]['params'] === [12, 5, 'powershell', 'Get-Date']);
t('A: returns lastInsertId as int', $id === 77);
t('A: NO NOW() — queued_at must stay NULL on the polling path',
    strpos($pdo->executed[0]['sql'], 'NOW()') === false);
t('A: status column absent — the DB default (queued) governs',
    strpos($pdo->executed[0]['sql'], 'status') === false);

/* ── B. created_by NULL (system/cron mint) is preserved as a real NULL param. ───────────────── */
$pdo = new CapturePdo();
mp_job_insert($pdo, 3, null, 'patch_install', 'KB1,KB2');
t('B: created_by NULL passes through', $pdo->executed[0]['params'] === [3, null, 'patch_install', 'KB1,KB2']);

/* ── C. Pre-claimed RT mint (status=running). ───────────────────────────────────────────────── */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, 4, 'cmd', 'ipconfig', ['status' => 'running', 'delivered_via' => 'realtime']);
t('C: RT SQL mints born-claimed with both timestamps',
    sqlnorm($pdo->executed[0]['sql'])
    === "INSERT INTO jobs (agent_id, created_by, job_type, payload, status, queued_at, picked_at, delivered_via) VALUES (?,?,?,?,'running',NOW(),NOW(),'realtime')");
t('C: RT params carry no literal values', $pdo->executed[0]['params'] === [9, 4, 'cmd', 'ipconfig']);

/* ── D. svc queued-explicit mint (status=queued + via + tool link). ─────────────────────────── */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, null, 'powershell', 'x', ['status' => 'queued', 'delivered_via' => 'poll', 'tool_action_id' => 'clear_temp']);
t('D: queued-explicit SQL sets queued_at=NOW() and binds the tool link',
    sqlnorm($pdo->executed[0]['sql'])
    === "INSERT INTO jobs (agent_id, created_by, job_type, payload, status, queued_at, delivered_via, tool_action_id) VALUES (?,?,?,?,'queued',NOW(),'poll',?)");
t('D: tool_action_id is the trailing param', $pdo->executed[0]['params'] === [9, null, 'powershell', 'x', 'clear_temp']);
t('D: no picked_at on a queued mint', strpos($pdo->executed[0]['sql'], 'picked_at') === false);

/* ── E. Tools offline-poll mint (no status: DB default; via + tool link only). ──────────────── */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, 4, 'powershell', 'x', ['delivered_via' => 'poll', 'tool_action_id' => 'flush_dns']);
t('E: tools-poll SQL keeps status/queued_at absent (DB defaults) with via + tool link',
    sqlnorm($pdo->executed[0]['sql'])
    === "INSERT INTO jobs (agent_id, created_by, job_type, payload, delivered_via, tool_action_id) VALUES (?,?,?,?,'poll',?)");
t('E: params', $pdo->executed[0]['params'] === [9, 4, 'powershell', 'x', 'flush_dns']);

/* ── F. RT mint with tool link (tool_invoke online path). ───────────────────────────────────── */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, 4, 'powershell', 'x', ['status' => 'running', 'delivered_via' => 'realtime', 'tool_action_id' => 'flush_dns']);
t('F: RT+tool SQL appends tool_action_id after delivered_via',
    sqlnorm($pdo->executed[0]['sql'])
    === "INSERT INTO jobs (agent_id, created_by, job_type, payload, status, queued_at, picked_at, delivered_via, tool_action_id) VALUES (?,?,?,?,'running',NOW(),NOW(),'realtime',?)");

/* ── G. A null option means ABSENT — identical to not passing it at all. ────────────────────── */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, 4, 'cmd', '', ['status' => null, 'delivered_via' => null, 'tool_action_id' => null]);
t('G: all-null opts collapse to the plain shape',
    sqlnorm($pdo->executed[0]['sql']) === 'INSERT INTO jobs (agent_id, created_by, job_type, payload) VALUES (?,?,?,?)');

/* ── H. Fail-closed: every invalid input throws and mints NOTHING. ──────────────────────────── */
function throws(callable $f): bool
{
    try { $f(); return false; } catch (InvalidArgumentException $e) { return true; }
}
$pdo = new CapturePdo();
t('H: agent id 0 refused', throws(fn() => mp_job_insert($pdo, 0, 1, 'cmd', '')));
t('H: negative agent id refused', throws(fn() => mp_job_insert($pdo, -4, 1, 'cmd', '')));
t('H: unknown option key refused (no silent unreviewed shapes)',
    throws(fn() => mp_job_insert($pdo, 1, 1, 'cmd', '', ['finished_at' => 'NOW()'])));
t('H: status outside the vocabulary refused', throws(fn() => mp_job_insert($pdo, 1, 1, 'cmd', '', ['status' => 'done'])));
t('H: delivered_via outside the vocabulary refused', throws(fn() => mp_job_insert($pdo, 1, 1, 'cmd', '', ['delivered_via' => 'carrier_pigeon'])));
t('H: empty tool_action_id refused', throws(fn() => mp_job_insert($pdo, 1, 1, 'cmd', '', ['tool_action_id' => ''])));
t('H: nothing was minted by any rejected call', $pdo->executed === []);

/* ── I. Demotion: the guarded no-double-run requeue. ────────────────────────────────────────── */
$pdo = new CapturePdo();
mp_job_demote_to_poll($pdo, 42);
t('I: demotion SQL resets to the polling queue',
    sqlnorm($pdo->executed[0]['sql'])
    === "UPDATE jobs SET status='queued', picked_at=NULL, delivered_via='poll' WHERE id=? AND status='running'");
t('I: demotion binds only the job id', $pdo->executed[0]['params'] === [42]);
t('I: the AND status=running guard is present (a completed job is never reverted)',
    strpos($pdo->executed[0]['sql'], "AND status='running'") !== false);

echo "\n";
if ($FAIL > 0) { echo "PHASE 1.6.2 JOB-MINT TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 1.6.2 JOB-MINT TESTS PASSED: all $PASS checks passed.\n";
exit(0);
