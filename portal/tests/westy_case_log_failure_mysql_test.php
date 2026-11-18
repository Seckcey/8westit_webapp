<?php
/** All existing queue/can-work/repair contracts must pass with every S5 insert failing. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('CI')!=='true' || !in_array(getenv('MILEPOST_TEST_DB_HOST'),['127.0.0.1','localhost'],true)) exit(2);
define('WESTY_CASE_LOG_FAILURE_TEST',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
check((int)$p->query('SELECT @s5_insert_attempts')->fetchColumn()>0,'M11 the real queue suite reached the injected S5 insert failure');

// The queue completed this capacity repair and handed off the case while every insert failed.
$caseId = $capacityWorkflow['id'];
$probeId = (int)tenant_query($p, 'SELECT p.id FROM westy_diag_probes p JOIN westy_diag_sessions s ON s.id=p.session_id
    WHERE s.tenant_id=? AND s.workflow_key=? AND p.job_id=?', [tenant_require(), $caseId, $checkJob])->fetchColumn();
$runId = (int)(westy_repair_current_attempt($p, $capacityWorkflow)['automation_run_id'] ?? 0);
check($probeId > 0 && $runId > 0 && $capacityWorkflow['remote_state'] === 'needs_human'
    && $capacityWorkflow['log_sealed_seq'] === null && westy_case_log_rows($p, $caseId) === [],
    'M11 the terminal case retains its probe and repair evidence with an empty, unsealed log');

$p->exec('DROP TRIGGER s5_log_failure');
// The production recovery path calls sync once inside seal. It uses the evidence already on this case.
westy_case_log_received($p, $capacityWorkflow);
$rows = westy_case_log_rows($p, $caseId);
$expectedSteps = ['probe:'.$probeId, 'decision:repair:'.$approval['id'], 'repair_attempt:'.$runId, 'outcome:'.$runId];
check(array_diff($expectedSteps, array_column($rows, 'step_key')) === [],
    'M11 one recovery sync catches up the missed probe, approval, repair attempt and terminal outcome');
$sealed = westy_case_log_case($p, $caseId);
check($sealed['log_sealed_at'] !== null && (int)$sealed['log_sealed_seq'] === count($rows)
    && westy_case_log_verify($caseId, $rows, (int)$sealed['log_sealed_seq'], $sealed['log_sha256']),
    'M11 the stored seal verifies through the last recovered entry');
