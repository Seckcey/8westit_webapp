<?php
/**
 * Phase 1.6 slice 2 - canonical job-mint helper portal tests. CLI only and hermetic.
 *
 *   php portal/tests/jobs_lib_test.php
 *
 * The capture PDO proves both the historical INSERT shapes and the new lifecycle boundary:
 * tenant row lock, then owned-agent row lock, then INSERT, all in one transaction.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$MP_JOB_TEST_TENANT_ID = 7;
function tenant_require(): int
{
    global $MP_JOB_TEST_TENANT_ID;
    return $MP_JOB_TEST_TENANT_ID;
}

// Historical no-migration fixture; installed-schema behavior has real MySQL coverage.
function tenant_query(PDO $pdo, string $sql, array $params = []): PDOStatement
{
    $e = new PDOException('Repair schema absent in legacy fixture');
    $e->errorInfo = ['42S02', 1146, 'table absent'];
    throw $e;
}
require_once dirname(__DIR__) . '/lib/jobs.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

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
        if ($this->pdo->failInsert && stripos($this->rec['sql'], 'INSERT INTO jobs') !== false) {
            return false;
        }
        if (stripos($this->rec['sql'], 'INSERT INTO jobs') !== false
            && ($params[2] ?? null) === 'rustdesk_refresh') {
            $this->pdo->activeRepairJobId = (int)$this->pdo->insertId;
        }
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if (stripos($this->rec['sql'], 'SELECT status FROM tenants') !== false) {
            return $this->pdo->tenantStatus;
        }
        if (stripos($this->rec['sql'], "job_type = 'rustdesk_refresh'") !== false) {
            return $this->pdo->activeRepairJobId;
        }
        return false;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (stripos($this->rec['sql'], 'FROM agents') !== false && $this->pdo->agentFound) {
            $row = [
                'id' => $this->rec['params'][0] ?? 1,
                'os_name' => $this->pdo->agentOsName,
                'capabilities_json' => $this->pdo->agentCapabilities,
                'agent_version' => $this->pdo->agentVersion,
            ];
            // Model real projection semantics: only a complete snapshot includes the optional column.
            return preg_match('/SELECT\s+\*/i', $this->rec['sql']) === 1
                ? $row + $this->pdo->agentPlatformFields : $row;
        }
        return false;
    }
}

final class CapturePdo extends PDO
{
    /** @var list<array{sql:string,params:?array}> */
    public array $executed = [];
    public string|false $tenantStatus = 'active';
    public bool $agentFound = true;
    public string $agentOsName = 'Microsoft Windows 11 Pro';
    public string $agentCapabilities = '["powershell_jobs","action_patch_install"]';
    public string $agentVersion = '1.21.3';
    public array $agentPlatformFields = [];
    public int|false $activeRepairJobId = false;
    public bool $failInsert = false;
    public bool $failCommit = false;
    public string $insertId = '77';
    public int $begins = 0;
    public int $commits = 0;
    public int $rollbacks = 0;
    private bool $transaction = false;

    public function __construct() {} // Never initialize a real connection.

    public function getAttribute(int $attribute): mixed { return $attribute===PDO::ATTR_DRIVER_NAME?'mysql':null; }
    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($query === 'SELECT script_run_id FROM jobs LIMIT 0') {
            $e = new PDOException('Legacy fixture has no script-run column');
            $e->errorInfo = ['42S22', 1054, 'column absent']; throw $e;
        }
        // This capture fixture deliberately has no installed cleanup-stop migration.
        if(str_contains($query,'information_schema.tables'))return new CaptureStmt($this,$query);
        throw new RuntimeException('Unexpected capture query');
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new CaptureStmt($this, $query);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $this->insertId;
    }

    public function beginTransaction(): bool
    {
        $this->begins++;
        if ($this->transaction) return false;
        $this->transaction = true;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->transaction;
    }

    public function commit(): bool
    {
        $this->commits++;
        if ($this->failCommit) return false;
        $this->transaction = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->rollbacks++;
        $this->transaction = false;
        return true;
    }
}

function sqlnorm(string $sql): string
{
    return trim((string)preg_replace('/\s+/', ' ', $sql));
}

/** @return array{sql:string,params:?array}|null */
function first_record(CapturePdo $pdo, string $needle): ?array
{
    foreach ($pdo->executed as $rec) {
        if (stripos($rec['sql'], $needle) !== false) return $rec;
    }
    return null;
}

function runtime_throws(callable $f): bool
{
    try { $f(); return false; } catch (RuntimeException $e) { return true; }
}

function rustdesk_repair_refused(callable $f): bool
{
    try { $f(); return false; } catch (MpRustDeskRepairRefused $e) { return true; }
}

function invalid_throws(callable $f): bool
{
    try { $f(); return false; } catch (InvalidArgumentException $e) { return true; }
}

/* A. Plain shape plus the lock/transaction contract. */
$pdo = new CapturePdo();
$id = mp_job_insert($pdo, 12, 5, 'powershell', 'Get-Date');
$insert = first_record($pdo, 'INSERT INTO jobs');
t('A: tenant lock, agent lock, then INSERT are the only statements', count($pdo->executed) === 3);
t('A: tenant is locked first', sqlnorm($pdo->executed[0]['sql']) === 'SELECT status FROM tenants WHERE id = ? FOR UPDATE'
    && $pdo->executed[0]['params'] === [7]);
t('A: current non-archived ownership is locked second',
    sqlnorm($pdo->executed[1]['sql']) === 'SELECT * FROM agents WHERE id = ? AND tenant_id = ? AND is_archived = 0 FOR UPDATE'
    && $pdo->executed[1]['params'] === [12, 7]);
t('A: plain SQL is the historical four-column INSERT', $insert !== null
    && sqlnorm($insert['sql']) === 'INSERT INTO jobs (agent_id, created_by, job_type, payload) VALUES (?,?,?,?)');
t('A: params in canonical order', $insert !== null && $insert['params'] === [12, 5, 'powershell', 'Get-Date']);
t('A: returns lastInsertId as int', $id === 77);
t('A: owned transaction commits exactly once', $pdo->begins === 1 && $pdo->commits === 1
    && $pdo->rollbacks === 0 && !$pdo->inTransaction());
t('A: NO NOW() - queued_at stays NULL on the plain polling path', $insert !== null
    && strpos($insert['sql'], 'NOW()') === false);
t('A: status column absent - the DB default governs', $insert !== null
    && strpos($insert['sql'], 'status') === false);

/* B. created_by NULL is preserved as a real NULL parameter. */
$pdo = new CapturePdo();
mp_job_insert($pdo, 3, null, 'patch_install', 'KB1,KB2');
$insert = first_record($pdo, 'INSERT INTO jobs');
t('B: created_by NULL passes through', $insert !== null
    && $insert['params'] === [3, null, 'patch_install', 'KB1,KB2']);

/* C. Pre-claimed RT mint. */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, 4, 'cmd', 'ipconfig', ['status' => 'running', 'delivered_via' => 'realtime']);
$insert = first_record($pdo, 'INSERT INTO jobs');
t('C: RT SQL mints born-claimed with both timestamps', $insert !== null
    && sqlnorm($insert['sql']) === "INSERT INTO jobs (agent_id, created_by, job_type, payload, status, queued_at, picked_at, delivered_via) VALUES (?,?,?,?,'running',NOW(),NOW(),'realtime')");
t('C: RT params carry no literal values', $insert !== null
    && $insert['params'] === [9, 4, 'cmd', 'ipconfig']);

/* D. Explicit queued svc shape. */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, null, 'powershell', 'x', ['status' => 'queued', 'delivered_via' => 'poll', 'tool_action_id' => 'clear_temp']);
$insert = first_record($pdo, 'INSERT INTO jobs');
t('D: queued-explicit SQL sets queued_at and binds the tool link', $insert !== null
    && sqlnorm($insert['sql']) === "INSERT INTO jobs (agent_id, created_by, job_type, payload, status, queued_at, delivered_via, tool_action_id) VALUES (?,?,?,?,'queued',NOW(),'poll',?)");
t('D: tool_action_id is the trailing param', $insert !== null
    && $insert['params'] === [9, null, 'powershell', 'x', 'clear_temp']);
t('D: no picked_at on a queued mint', $insert !== null && strpos($insert['sql'], 'picked_at') === false);

/* E. Tools offline-poll shape. */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, 4, 'powershell', 'x', ['delivered_via' => 'poll', 'tool_action_id' => 'flush_dns']);
$insert = first_record($pdo, 'INSERT INTO jobs');
t('E: tools-poll SQL keeps status/queued_at absent with via + link', $insert !== null
    && sqlnorm($insert['sql']) === "INSERT INTO jobs (agent_id, created_by, job_type, payload, delivered_via, tool_action_id) VALUES (?,?,?,?,'poll',?)");
t('E: params', $insert !== null && $insert['params'] === [9, 4, 'powershell', 'x', 'flush_dns']);

/* F. RT mint with tool link. */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, 4, 'powershell', 'x', ['status' => 'running', 'delivered_via' => 'realtime', 'tool_action_id' => 'flush_dns']);
$insert = first_record($pdo, 'INSERT INTO jobs');
t('F: RT+tool SQL appends tool_action_id after delivered_via', $insert !== null
    && sqlnorm($insert['sql']) === "INSERT INTO jobs (agent_id, created_by, job_type, payload, status, queued_at, picked_at, delivered_via, tool_action_id) VALUES (?,?,?,?,'running',NOW(),NOW(),'realtime',?)");

/* G. Null options mean absent. */
$pdo = new CapturePdo();
mp_job_insert($pdo, 9, 4, 'cmd', '', ['status' => null, 'delivered_via' => null, 'tool_action_id' => null]);
$insert = first_record($pdo, 'INSERT INTO jobs');
t('G: all-null opts collapse to the plain shape', $insert !== null
    && sqlnorm($insert['sql']) === 'INSERT INTO jobs (agent_id, created_by, job_type, payload) VALUES (?,?,?,?)');

/* H. Invalid options fail before a transaction or ownership query. */
$pdo = new CapturePdo();
t('H: agent id 0 refused', invalid_throws(fn() => mp_job_insert($pdo, 0, 1, 'cmd', '')));
t('H: negative agent id refused', invalid_throws(fn() => mp_job_insert($pdo, -4, 1, 'cmd', '')));
t('H: unknown option key refused', invalid_throws(fn() => mp_job_insert($pdo, 1, 1, 'cmd', '', ['finished_at' => 'NOW()'])));
t('H: status outside vocabulary refused', invalid_throws(fn() => mp_job_insert($pdo, 1, 1, 'cmd', '', ['status' => 'done'])));
t('H: delivered_via outside vocabulary refused', invalid_throws(fn() => mp_job_insert($pdo, 1, 1, 'cmd', '', ['delivered_via' => 'carrier_pigeon'])));
t('H: empty tool_action_id refused', invalid_throws(fn() => mp_job_insert($pdo, 1, 1, 'cmd', '', ['tool_action_id' => ''])));
t('H: unknown job type refused', invalid_throws(fn() => mp_job_insert($pdo, 1, 1, 'future_job', '')));
t('H: rejected calls performed no DB or transaction work', $pdo->executed === []
    && $pdo->begins === 0 && $pdo->commits === 0 && $pdo->rollbacks === 0);

/* I. Lifecycle refusal occurs before agent lookup and INSERT, and disposes owned work. */
$pdo = new CapturePdo();
$pdo->tenantStatus = 'suspended';
t('I: suspended tenant is refused', runtime_throws(fn() => mp_job_insert($pdo, 12, 5, 'cmd', 'whoami')));
t('I: only the authoritative tenant lock ran', count($pdo->executed) === 1
    && stripos($pdo->executed[0]['sql'], 'SELECT status FROM tenants') !== false);
t('I: owned transaction rolled back', $pdo->begins === 1 && $pdo->commits === 0
    && $pdo->rollbacks === 1 && !$pdo->inTransaction());

/* J. A moved/archived target is refused before INSERT. */
$pdo = new CapturePdo();
$pdo->agentFound = false;
t('J: moved or archived agent is refused', runtime_throws(fn() => mp_job_insert($pdo, 12, 5, 'cmd', 'whoami')));
t('J: tenant and agent locks ran, but no INSERT did', count($pdo->executed) === 2
    && first_record($pdo, 'INSERT INTO jobs') === null);
t('J: owned transaction rolled back', $pdo->rollbacks === 1 && !$pdo->inTransaction());

/* J2. Platform and capability refusals happen under the ownership lock but before INSERT. */
$pdo = new CapturePdo();
$pdo->agentOsName = 'Ubuntu 24.04 LTS';
$pdo->agentCapabilities = '["powershell_jobs"]';
t('J2: Linux cannot inherit a forged Windows execution capability',
    runtime_throws(fn() => mp_job_insert($pdo, 12, 5, 'powershell', 'whoami')));
t('J2: Linux refusal happens before INSERT and rolls back', first_record($pdo, 'INSERT INTO jobs') === null
    && $pdo->rollbacks === 1 && !$pdo->inTransaction());

$pdo = new CapturePdo();
$pdo->agentCapabilities = '[]';
t('J2: Windows without the required capability is refused',
    runtime_throws(fn() => mp_job_insert($pdo, 12, 5, 'powershell', 'whoami')));
t('J2: missing-capability refusal happens before INSERT', first_record($pdo, 'INSERT INTO jobs') === null);

/* J2a. The canonical mint keeps optional stored-platform semantics and typed refusals. */
foreach (['powershell', 'cmd'] as $type) {
    foreach ([
        ['legacy Windows', [], 'Windows 11', true],
        ['legacy unknown', [], 'Managed endpoint', false],
        ['stored Windows', ['platform'=>'windows'], 'Managed endpoint', true],
        ['stored NULL', ['platform'=>null], 'Windows 11', false],
        ['stored unknown', ['platform'=>'unknown'], 'Windows 11', false],
        ['stored invalid', ['platform'=>'not-a-platform'], 'Windows 11', false],
        ['stored Linux', ['platform'=>'linux'], 'Linux', false],
        ['stored Windows conflicts with OS', ['platform'=>'windows'], 'Linux', false],
        ['stored Linux conflicts with OS', ['platform'=>'linux'], 'Windows 11', false],
    ] as [$label, $fields, $os, $allowed]) {
        $pdo = new CapturePdo();
        $pdo->agentPlatformFields = $fields;
        $pdo->agentOsName = $os;
        $refused = false;
        try { mp_job_insert($pdo, 12, 5, $type, 'synthetic script'); }
        catch (MpJobContractRefused $error) { $refused = true; }
        t('J2a: '.$type.' '.$label.' agrees with the contract', $refused === !$allowed
            && (first_record($pdo, 'INSERT INTO jobs') !== null) === $allowed);
        t('J2a: '.$type.' '.$label.' closes only its owned transaction', !$pdo->inTransaction()
            && $pdo->commits === ($allowed ? 1 : 0) && $pdo->rollbacks === ($allowed ? 0 : 1));
    }
}
$pdo = new CapturePdo();
$pdo->agentOsName = 'Managed endpoint';
$pdo->agentPlatformFields = ['platform'=>'windows'];
$pdo->agentCapabilities = '[]';
$pdo->beginTransaction();$refused = false;
try { mp_job_insert($pdo, 12, 5, 'powershell', 'synthetic script'); }
catch (MpJobContractRefused $error) { $refused = true; }
t('J2a: missing capability is typed and leaves the caller transaction for savepoint rollback',
    $refused && $pdo->inTransaction() && $pdo->commits === 0 && $pdo->rollbacks === 0
    && first_record($pdo, 'INSERT INTO jobs') === null);
$pdo->rollBack();

/* J3. RustDesk repair rechecks the locked version and serializes active-job deduplication. */
$pdo = new CapturePdo();
$pdo->agentCapabilities = '["rustdesk_remote_in"]';
$pdo->agentVersion = '1.21.2';
t('J3: a post-render downgrade is refused from the locked current version',
    rustdesk_repair_refused(fn() => mp_job_insert($pdo, 12, 5, 'rustdesk_refresh', '')));
t('J3: downgrade refusal runs only tenant + current-agent locks and never reaches job lookup or INSERT',
    count($pdo->executed) === 2 && first_record($pdo, 'FROM jobs') === null
    && first_record($pdo, 'INSERT INTO jobs') === null && $pdo->rollbacks === 1);

$pdo = new CapturePdo();
$pdo->agentCapabilities = '[]';
$pdo->agentVersion = '1.21.3';
t('J3: a post-render capability loss is a typed repair refusal, not an uncaught generic failure',
    rustdesk_repair_refused(fn() => mp_job_insert($pdo, 12, 5, 'rustdesk_refresh', '')));
t('J3: missing-capability repair refusal also stops before job lookup or INSERT',
    count($pdo->executed) === 2 && first_record($pdo, 'FROM jobs') === null
    && first_record($pdo, 'INSERT INTO jobs') === null && $pdo->rollbacks === 1);

$pdo = new CapturePdo();
$pdo->agentCapabilities = '["rustdesk_remote_in"]';
$firstRepairId = mp_job_insert($pdo, 12, 5, 'rustdesk_refresh', '');
$secondRepairId = mp_job_insert($pdo, 12, 5, 'rustdesk_refresh', '');
$repairInserts = array_values(array_filter(
    $pdo->executed,
    static fn(array $rec): bool => stripos($rec['sql'], 'INSERT INTO jobs') !== false
        && (($rec['params'][2] ?? null) === 'rustdesk_refresh')
));
$repairChecks = array_values(array_filter(
    $pdo->executed,
    static fn(array $rec): bool => stripos($rec['sql'], "job_type = 'rustdesk_refresh'") !== false
));
t('J3: repeated repair returns the same canonical active job id and inserts only once',
    $firstRepairId === 77 && $secondRepairId === 77
    && count($repairInserts) === 1 && count($repairChecks) === 2);
t('J3: active dedupe covers queued and running jobs under FOR UPDATE',
    str_contains(sqlnorm($repairChecks[0]['sql']), "status IN ('queued','running')")
    && str_contains(sqlnorm($repairChecks[0]['sql']), 'LIMIT 1 FOR UPDATE'));
t('J3: the agent row lock precedes each dedupe lookup, serializing concurrent repair mints',
    stripos($pdo->executed[1]['sql'], 'FROM agents') !== false
    && stripos($pdo->executed[2]['sql'], "job_type = 'rustdesk_refresh'") !== false
    && stripos($pdo->executed[5]['sql'], 'FROM agents') !== false
    && stripos($pdo->executed[6]['sql'], "job_type = 'rustdesk_refresh'") !== false);

/* K. Caller-owned transactions remain caller-owned on success and failure. */
$pdo = new CapturePdo();
$pdo->beginTransaction();
mp_job_insert($pdo, 12, 5, 'cmd', 'whoami');
t('K: successful nested use neither commits nor rolls back caller transaction', $pdo->begins === 1
    && $pdo->commits === 0 && $pdo->rollbacks === 0 && $pdo->inTransaction());
$pdo->agentFound = false;
t('K: nested refusal throws', runtime_throws(fn() => mp_job_insert($pdo, 13, 5, 'cmd', 'whoami')));
t('K: failed nested use also leaves caller transaction open', $pdo->commits === 0
    && $pdo->rollbacks === 0 && $pdo->inTransaction());
$pdo->rollBack();

/* L. Insert/commit failures do not leak an owned transaction. */
$pdo = new CapturePdo();
$pdo->failInsert = true;
t('L: insert failure throws', runtime_throws(fn() => mp_job_insert($pdo, 12, 5, 'cmd', 'whoami')));
t('L: insert failure rolls back', $pdo->rollbacks === 1 && !$pdo->inTransaction());

$pdo = new CapturePdo();
$pdo->failCommit = true;
t('L: commit failure throws', runtime_throws(fn() => mp_job_insert($pdo, 12, 5, 'cmd', 'whoami')));
t('L: commit failure rolls back the still-open transaction', $pdo->commits === 1
    && $pdo->rollbacks === 1 && !$pdo->inTransaction());

/* M. Demotion keeps its no-double-run guard. */
$pdo = new CapturePdo();
mp_job_demote_to_poll($pdo, 42);
t('M: demotion SQL resets to the polling queue',
    sqlnorm($pdo->executed[0]['sql']) === "UPDATE jobs SET status='queued', picked_at=NULL, delivered_via='poll' WHERE id=? AND status='running'");
t('M: demotion binds only the job id', $pdo->executed[0]['params'] === [42]);
t('M: completed job guard remains', strpos($pdo->executed[0]['sql'], "AND status='running'") !== false);

/* N. Result normalization is closed-world and never invents done/0 from malformed JSON. */
t('N: canonical done result is accepted',
    mp_job_result_normalize(['status' => 'done', 'exit_code' => 0]) === ['status' => 'done', 'exit_code' => 0]);
t('N: canonical error result with omitted exit code is accepted',
    mp_job_result_normalize(['status' => 'error']) === ['status' => 'error', 'exit_code' => null]);
t('N: unknown status is refused', mp_job_result_normalize(['status' => 'garbage', 'exit_code' => 0]) === null);
t('N: string exit code is refused rather than coerced',
    mp_job_result_normalize(['status' => 'done', 'exit_code' => '0']) === null);
t('N: nonnumeric exit code is refused rather than becoming zero',
    mp_job_result_normalize(['status' => 'done', 'exit_code' => 'garbage']) === null);
t('N: out-of-range database integer is refused',
    mp_job_result_normalize(['status' => 'error', 'exit_code' => 2147483648]) === null);

echo "\n";
if ($FAIL > 0) { echo "PHASE 1.6.2 JOB-MINT TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 1.6.2 JOB-MINT TESTS PASSED: all $PASS checks passed.\n";
exit(0);
