<?php
/** Session 94 is the original intake fixture, with two additional historical probes on the fleet. */
declare(strict_types=1);
define('WESTY_SETTLEMENT_TEST_FIXTURE',true);
require __DIR__.'/westy_intake_fence_mysql_test.php';
require_once $root.'/lib/repair_settlement.php';
$p->exec('CREATE TABLE agent_metrics_latest(agent_id INT PRIMARY KEY,uptime_secs BIGINT,sampled_at DATETIME)');
$p->exec('INSERT INTO agent_metrics_latest VALUES(13,15,UTC_TIMESTAMP()),(3,15,UTC_TIMESTAMP())');
$p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id IN (3,13)');
// Keep the native install receipt intact. Use the existing unknown-job mint for two ordinary probes.
foreach([87=>30087,93=>30093] as $sid=>$job){
    $script='Synthetic historical probe '.$sid;$sha=hash('sha256',$script);
    repair_test_seed_unknown_job($p,$job,3,$script,7200);
    $p->prepare("INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id,status,closed_at) VALUES(?,1,1,3,'error',UTC_TIMESTAMP())")->execute([$sid]);
    $p->prepare("INSERT INTO westy_diag_probes(session_id,seq,explanation,decision,job_id,script,script_sha256) VALUES(?,1,'Synthetic history','approved',?,?,?)")->execute([$sid,$job,$script,$sha]);
    $probe=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,subject_id,session_id,script_sha256,expires_at,delivered_at)
        VALUES(1,3,1,?,?,?,'westy',?,?,?,UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()-INTERVAL 2 HOUR)")
        ->execute([$customer,$job,'synthetic-'.$sid,$probe,$sid,$sha]);
}
check(intake_refused_reason($p)==='device_busy','unknown ordinary probes hold intake before settlement');
$p->exec("ALTER TABLE users ADD COLUMN suite_subject VARCHAR(64) NULL");
$p->exec("UPDATE users SET suite_subject='settlement-test' WHERE tenant_id=1 AND id=1");
$p->prepare("INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,tool_restrictions_json,updated_at) VALUES(1,6,'settlement-test',?,UTC_TIMESTAMP())")
    ->execute([json_encode(['execution_guard'=>'deny'])]);
$nativeScript="UPDATE endpoint_shell_actions SET mode='script',terminal_json=JSON_OBJECT('version',2) WHERE tenant_id=1 AND job_id=30964";
$guardBlocks=static function()use($p):bool{
    try{repair_execution_staff_assert_idle($p,13,1);return false;}
    catch(RepairExecutionStaffRefused $e){return $e->getMessage()==='Execution guard Deny requires reconciliation';}
};
$p->beginTransaction();
try{
    $p->exec($nativeScript);
    check($guardBlocks(),'Deny fences the native unknown before proof');
}finally{$p->rollBack();}
$GLOBALS['CONFIG']['repair_execution']['auto_settle']=false;
check(repair_settlement_tick($p)['settled']===0,'kill switch holds all three');
$GLOBALS['CONFIG']['repair_execution']['auto_settle']=true;
$p->exec('UPDATE agents SET tenant_id=2 WHERE id=13');
$ordinary=repair_settlement_tick($p);
check($ordinary['settled']===2 && $ordinary['unattributed']===2 && !repair_settlement_recorded($p,13,30964),'moved device is excluded while both unattributed owned probes settle');
$p->exec('UPDATE agents SET tenant_id=1 WHERE id=13');
check(repair_settlement_tick($p)['settled']===1 && repair_settlement_tick($p)['settled']===0,'reboot settles native install once');
check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE tenant_id=1 AND action='repair_auto_settled'")->fetchColumn()===3
    && (int)$p->query('SELECT COUNT(*) FROM jobs WHERE id IN (30087,30093,30964) AND exit_code IS NULL')->fetchColumn()===3,
    'one append-only settlement per job and no manufactured result');
westy_queue_assert_no_sessions($p);
mp_active_tenant_write($p,1,static function()use($p):void{repair_execution_staff_assert_idle($p,3,1);repair_execution_staff_assert_idle($p,13,1);});
$p->beginTransaction();
try{
    $p->exec($nativeScript);
    repair_execution_staff_assert_idle($p,13,1);
    $p->exec("UPDATE endpoint_shell_actions SET execution_generation=execution_generation+1 WHERE tenant_id=1 AND job_id=30964");
    check($guardBlocks(),'Deny still fences an unmatched native generation');
}finally{$p->rollBack();}
endpoint_shell_background_result($p,3,30087,static function()use($p):void{
    $p->prepare("UPDATE jobs SET status='done',exit_code=0,finished_at=UTC_TIMESTAMP() WHERE agent_id=3 AND id=? AND status IN ('running','expired')")->execute([30087]);
});
check((int)$p->query("SELECT COUNT(*) FROM jobs WHERE id=30087 AND status='done' AND exit_code=0")->fetchColumn()===1
    && repair_settlement_recorded($p,3,30087),'late real result and earlier settlement are both retained');
echo "Repair settlement MySQL cases passed.\n";
