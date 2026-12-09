<?php
/**
 * Smarter Alerts custom metrics — hermetic, DB-free tests.
 *
 *   php portal/tests/script_metric_test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$GLOBALS['metric_alerts_on'] = true;
$GLOBALS['metric_evaluations'] = [];
function alerts_enabled(): bool { return (bool)$GLOBALS['metric_alerts_on']; }
function tenant_require(): int { return 1; }
function tenant_prepare(PDO $pdo,string $sql): PDOStatement { return $pdo->prepare($sql); }
function alerts_evaluate(PDO $pdo, int $agentId, array $samples, string $now): void
{
    $GLOBALS['metric_evaluations'][] = [$agentId, $samples, $now];
}

require_once dirname(__DIR__) . '/lib/script_metric.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

final class MetricStmt extends PDOStatement
{
    public array $rec;
    private MetricPdo $pdo;
    public function __construct(MetricPdo $pdo, string $sql)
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
        return array_shift($this->pdo->fetchQueue);
    }
}

final class MetricPdo extends PDO
{
    /** @var list<array{sql:string,params:?array}> */ public array $executed = [];
    /** @var list<mixed> */ public array $fetchQueue = [];
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new MetricStmt($this, $query);
    }
}

/* ── 1. Strict, bounded marker grammar. ─────────────────────────────────────────────────────── */
t('A: ordinary output contributes no samples', script_metric_eval("backup okay\n2 files") === []);
t('B: one complete marker yields one bare custom sample',
    script_metric_eval('MP-METRIC: custom_backup_age_hours=2') === [['custom_backup_age_hours', '', 2.0]]);
t('C: whitespace, decimals, negatives, and exponents are accepted',
    script_metric_eval("  MP-METRIC: custom_ratio = -1.25e2  \r\nMP-METRIC: custom_zero=0")
        === [['custom_ratio', '', -125.0], ['custom_zero', '', 0.0]]);
t('D: the entire line must match', script_metric_eval('echo MP-METRIC: custom_x=1') === []);
t('the print queue has its server-assigned instance', script_metric_eval(
    "MP-METRIC: custom_print_jobs_stuck=4\nMP-METRIC: custom_x=5\nMP-METRIC: custom_print_jobs_stuck:Other=1\nMP-METRIC: custom_x:Spooler=1")
    === [['custom_print_jobs_stuck','Spooler',4.0],['custom_x','',5.0]]);
t('a reported print count must be a bounded whole number', script_metric_eval(
    "MP-METRIC: custom_print_jobs_stuck=-1\nMP-METRIC: custom_print_jobs_stuck=0.5\nMP-METRIC: custom_print_jobs_stuck=10000")===[]);
t('E: only lowercase reserved custom keys are accepted',
    script_metric_eval("MP-METRIC: cpu=1\nMP-METRIC: Custom_x=2\nMP-METRIC: custom_=3") === []);
t('F: NaN, infinity syntax, and out-of-range values are ignored',
    script_metric_eval("MP-METRIC: custom_nan=NaN\nMP-METRIC: custom_inf=1e999\nMP-METRIC: custom_huge=1000000000001") === []);
t('G: the last valid duplicate wins',
    script_metric_eval("MP-METRIC: custom_x=1\nMP-METRIC: custom_x=2") === [['custom_x', '', 2.0]]);

$many = [];
for ($i = 0; $i < 20; $i++) $many[] = 'MP-METRIC: custom_k' . $i . '=' . $i;
$many[] = 'MP-METRIC: custom_k0=99';
$capped = script_metric_eval(implode("\n", $many));
t('H: one run is capped at sixteen unique keys', count($capped) === 16);
t('I: a duplicate may still update an accepted key after the cap', $capped[0] === ['custom_k0', '', 99.0]);

/* ── 2. Attribution, success gating, storage, and alert-engine reuse. ───────────────────────── */
$reset = static function (): MetricPdo {
    $GLOBALS['metric_alerts_on'] = true;
    $GLOBALS['metric_evaluations'] = [];
    return new MetricPdo();
};

$pdo = $reset();
script_metric_handle_completion($pdo, 0, 5, 'done', 'MP-METRIC: custom_x=1');
t('J: invalid ids do nothing', $pdo->executed === [] && $GLOBALS['metric_evaluations'] === []);

$pdo = $reset();
script_metric_handle_completion($pdo, 10, 5, 'error', 'MP-METRIC: custom_x=1');
t('K: an errored run is completely inert', $pdo->executed === [] && $GLOBALS['metric_evaluations'] === []);

$pdo = $reset();
script_metric_handle_completion($pdo, 10, 5, 'done', 'no markers here');
t('L: a successful run without markers avoids even the attribution read', $pdo->executed === []);

$pdo = $reset();
script_metric_handle_completion($pdo, 10, 5, 'done', 'MP-METRIC: custom_x=1');
t('M: an unattributed job performs one exact lookup and no storage/evaluation',
    count($pdo->executed) === 1
    && str_contains($pdo->executed[0]['sql'], 'WHERE job_id=? AND agent_id=?')
    && $pdo->executed[0]['params'] === [10, 5]
    && $GLOBALS['metric_evaluations'] === []);

$pdo = $reset();
$pdo->fetchQueue = [['schedule_id' => 7, 'script_id' => 13]];
script_metric_handle_completion($pdo, 10, 5, 'done', "MP-METRIC: custom_x=1\nMP-METRIC: custom_y=2.5");
$insert = $pdo->executed[1] ?? [];
$eval = $GLOBALS['metric_evaluations'][0] ?? [];
t('N: attributed samples use one atomic history insert with duplicate safety',
    count($pdo->executed) === 2
    && str_contains((string)($insert['sql'] ?? ''), 'INSERT INTO agent_metric_samples')
    && str_contains((string)($insert['sql'] ?? ''), 'ON DUPLICATE KEY UPDATE')
    && count((array)($insert['params'] ?? [])) === 10);
t('O: stored parameters carry only the authenticated agent, bare keys, values, and one timestamp',
    ($insert['params'][0] ?? null) === 5 && ($insert['params'][1] ?? null) === 'custom_x'
    && ($insert['params'][2] ?? null) === '' && ($insert['params'][3] ?? null) === 1.0
    && ($insert['params'][5] ?? null) === 5 && ($insert['params'][6] ?? null) === 'custom_y'
    && ($insert['params'][7] ?? null) === '' && ($insert['params'][8] ?? null) === 2.5
    && ($insert['params'][4] ?? null) === ($insert['params'][9] ?? null));
t('P: the existing alert engine receives the exact stored samples',
    ($eval[0] ?? null) === 5
    && ($eval[1] ?? null) === [['custom_x', '', 1.0], ['custom_y', '', 2.5]]
    && ($eval[2] ?? null) === ($insert['params'][4] ?? null));

require_once dirname(__DIR__).'/lib/script_catalog.php';
$checkBody=array_column(mp_builtin_script_catalog(),'body','key')['diag_print_jobs_stuck'];
foreach ([$checkBody,'different scheduled script'] as $payload) {
    $pdo=$reset();
    $pdo->fetchQueue=[['schedule_id'=>7,'script_id'=>13],['payload'=>$payload,'exit_code'=>0]];
    script_metric_handle_completion($pdo,10,5,'done',"MP-METRIC: custom_print_jobs_stuck=2\nMP-METRIC: custom_x=3");
    $expected=$payload===$checkBody ? [['custom_print_jobs_stuck','Spooler',2.0],['custom_x','',3.0]] : [['custom_x','',3.0]];
    t('print evidence binds to the finished job body while other custom samples remain independent',
        $pdo->executed[1]['params']===[1,10,5] && $GLOBALS['metric_evaluations'][0][1]===$expected);
}

$key='custom_restart_overdue_days';
$body=array_column(mp_builtin_script_catalog(),'body','key')['diag_restart_overdue'];
foreach (['0','14','9999','-1','10000','0.5','1e-600','9999.00000000000001','0:Windows'] as $literal) {
    $expected=in_array($literal,['0','14','9999'],true)?[[$key,'Windows',(float)$literal]]:[];
    t('restart metric whole-day literal '.$literal,script_metric_eval('MP-METRIC: '.$key.'='.$literal)===$expected);
}
t('device cannot supply a restart instance',script_metric_eval('MP-METRIC: '.$key.':Windows=8')===[]);
foreach ([[$body,true,0],[$checkBody,true,0],[$body.' ',true,0],[$body,false,0],[$body,true,1],[$body,true,null]] as [$payload,$scheduled,$exit]) {
    $pdo=$reset(); $pdo->fetchQueue=$scheduled?[['schedule_id'=>7,'script_id'=>13],['payload'=>$payload,'exit_code'=>$exit]]:[];
    script_metric_handle_completion($pdo,10,5,'done',"MP-METRIC: ".$key."=0\nMP-METRIC: custom_print_jobs_stuck=3\nMP-METRIC: custom_x=5");
    $expected=$payload===$body && $exit===0?[[$key,'Windows',0.0]]:($payload===$checkBody?[['custom_print_jobs_stuck','Spooler',3.0]]:[]);
    $expected[]=['custom_x','',5.0];
    t('each reviewed scheduled body credits only its own protected metric',($GLOBALS['metric_evaluations'][0][1]??[])===($scheduled?$expected:[]));
}
$cleanupKey='custom_component_cleanup_due';
$cleanupBody=array_column(mp_builtin_script_catalog(),'body','key')['diag_system_drive_cleanup_due'];
foreach (['0','1','2','-1','-0','+1','1.0','0.0','01','00','1e0','1e-600','0:C:'] as $literal) {
    $expected=in_array($literal,['0','1'],true)?[[$cleanupKey,'C:',(float)$literal]]:[];
    t('cleanup metric literal '.$literal,script_metric_eval('MP-METRIC: '.$cleanupKey.'='.$literal)===$expected);
}
t('a device cannot assign even the correct drive instance',script_metric_eval('MP-METRIC: '.$cleanupKey.':C:=1')===[]);
foreach ([0,1] as $flag) {
    foreach ([[$cleanupBody,true,0],[$cleanupBody.' ',true,0],[$body,true,0],[$checkBody,true,0],[$cleanupBody,false,0],
              [$cleanupBody,true,1],[$cleanupBody,true,null]] as [$payload,$scheduled,$exit]) {
        $pdo=$reset(); $pdo->fetchQueue=$scheduled?[['schedule_id'=>7,'script_id'=>13],['payload'=>$payload,'exit_code'=>$exit]]:[];
        script_metric_handle_completion($pdo,10,5,'done','MP-METRIC: '.$cleanupKey.'='.$flag);
        $expected=$scheduled && $payload===$cleanupBody && $exit===0?[[$cleanupKey,'C:',(float)$flag]]:[];
        t('only the exact successful scheduled check credits cleanup '.$flag,($GLOBALS['metric_evaluations'][0][1]??[])===$expected);
    }
}
$cleanupKey='custom_compact_os_due';
$cleanupBody=array_column(mp_builtin_script_catalog(),'body','key')['diag_compact_os_due'];
$finishedAt=gmdate('Y-m-d H:i:s',time()-1);
foreach (['0','1','2','3','-1','-0','+1','1.0','0.0','01','00','1e0','1e-600','0:C:'] as $literal) {
    $expected=in_array($literal,['0','1','2'],true)?[[$cleanupKey,'C:',(float)$literal]]:[];
    t('CompactOS metric literal '.$literal,script_metric_eval('MP-METRIC: '.$cleanupKey.'='.$literal)===$expected);
}
t('a device cannot assign even the correct drive instance',script_metric_eval('MP-METRIC: '.$cleanupKey.':C:=1')===[]);
foreach ([0,1,2] as $flag) {
    foreach ([[$cleanupBody,true,0],[$cleanupBody.' ',true,0],[$body,true,0],[$checkBody,true,0],[$cleanupBody,false,0],
              [$cleanupBody,true,1],[$cleanupBody,true,null]] as [$payload,$scheduled,$exit]) {
        $pdo=$reset(); $pdo->fetchQueue=$scheduled?[['schedule_id'=>7,'script_id'=>13],['payload'=>$payload,'exit_code'=>$exit,'finished_at'=>$finishedAt]]:[];
        script_metric_handle_completion($pdo,10,5,'done','MP-METRIC: '.$cleanupKey.'='.$flag);
        $expected=$scheduled && $payload===$cleanupBody && $exit===0?[[$cleanupKey,'C:',(float)$flag]]:[];
        t('only the exact successful scheduled check credits CompactOS '.$flag,($GLOBALS['metric_evaluations'][0][1]??[])===$expected
            && $pdo->executed[0]['params']===[1,5,10] && (!$expected || $GLOBALS['metric_evaluations'][0][2]===$finishedAt));
    }
}
$pdo = $reset();
$GLOBALS['metric_alerts_on'] = false;
$pdo->fetchQueue = [['schedule_id' => 7, 'script_id' => 13]];
script_metric_handle_completion($pdo, 10, 5, 'done', 'MP-METRIC: custom_x=1');
t('Q: alerting off still stores history but does not evaluate',
    count($pdo->executed) === 2 && $GLOBALS['metric_evaluations'] === []);

final class MetricBomPdo extends PDO
{
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        throw new RuntimeException('boom');
    }
}
script_metric_handle_completion(new MetricBomPdo(), 10, 5, 'done', 'MP-METRIC: custom_x=1');
t('R: an ordinary database failure is swallowed after the job result is durable', true);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL ? 1 : 0);
