<?php
/** Called by the CPU and memory suites, on the same disposable native queue fixture as recipe-first. */
declare(strict_types=1);
if (!in_array($helperRule??null,['cpu','mem'],true)) exit(2);
define('WESTY_S3_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
define('WESTY_CASE_LOG_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_s1_mysql_test.php';
$p->exec('ALTER TABLE clients ADD UNIQUE KEY fixture_client(tenant_id,id)');
foreach (['2026-11-19_client_autonomy.sql','2026-11-21_recipe_prestate.sql','2026-11-29_self_heal_device_wide_trigger.sql'] as $migration)
    mp_test_execute_sql_file($p,mp_test_migration($migration));
$sql=static function(string $query,array $params)use($p):PDOStatement {
    $q=$p->prepare($query); $q->execute($params); return $q;
};
$entry=array_column(mp_builtin_script_catalog(),null,'key')[westy_repair_recipe($helperRule)['catalog_key']];
$profile=$entry['self_heal'];
$sql('UPDATE scripts SET name=?,description=?,language=?,platform=?,body=?,risk_level=?,catalog_key=?,catalog_revision=?
    WHERE tenant_id=? AND id=?',[$entry['name'],$entry['description'],$entry['language'],$entry['language'],$entry['body'],
    $entry['risk_level'],$entry['key'],mp_catalog_revision($entry),1,1]);
$sql("UPDATE automations SET match_rule=?,scope_type='client',scope_id=1,cooldown_min=?,max_per_day=? WHERE tenant_id=? AND id=?",
    [$helperRule,$profile['cooldown_min'],$profile['max_per_day'],1,1]);
$policy=self_healing_v2_profile_bind(1,$entry,$helperRule,$p);
$p->beginTransaction(); check($policy['ok'] && self_healing_v2_policy_save($p,1,$policy['policy']),'save exact helper profile'); $p->commit();
approve('script',1); approve('automation',1);
$base=$helperRule==='cpu'
    ? ['logical_processors'=>4,'total_cpu_pct'=>74,'top_category'=>'listed_helper','helper'=>'WmiPrvSE','helper_cpu_pct'=>30]
    : ['total_bytes'=>4294967296,'top_category'=>'listed_helper','helper'=>'WmiPrvSE','helper_bytes'=>1000];
$reason=$helperRule==='cpu'?'not_main_cause':'below_threshold';
$sentence=$helperRule==='cpu'?'The reviewed fix checked the computer and changed nothing: the helper was not the main cause.'
    :'The reviewed fix checked the computer and changed nothing: the helper was below its threshold.';
$poll=static fn()=>$system(1,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]);
foreach (['automatic','card','stop','not_workstation','service_unavailable','measurement_failed','hash_mismatch','legacy'] as $case) {
    $resetS1(); $GLOBALS['CONFIG']['westy_repairs']['enabled']=true;
    $sql("UPDATE ai_staff_members SET status='active',stopped_by=NULL,stopped_at=NULL WHERE tenant_id=?",[1]);
    $sql('UPDATE client_autonomy_policies SET level_c1=?,stopped_at=NULL WHERE tenant_id=? AND client_id=?',
        [$case==='card'?'propose':'auto',1,1]);
    $sql("UPDATE users SET westy_permission='auto' WHERE tenant_id=? AND id=?",[1,1]);
    $sql("UPDATE agents SET agent_version='1.27.0' WHERE tenant_id=? AND id=?",[1,1]);
    $sql("UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.status=IF(a.id=?,'open','resolved'),
        a.opened_at=UTC_TIMESTAMP() WHERE ag.tenant_id=?",[1,1]);
    $sql("UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.rule_key=?,a.metric_key=?,a.instance='',
        a.compare_op='gt',a.threshold=97 WHERE ag.tenant_id=? AND a.agent_id=? AND a.id=?",[$helperRule,$helperRule,1,1,1]);
    $poll();
    if ($case==='card') { $q=westy_queue_start($p,1,[1],westy_workflow_uuid()); westy_queue_tick($p); }
    else $q=$startS1();
    $sid=(int)queue_item($q)['session_id']; $session=static fn()=>westy_diag_session_get($p,1,$sid);
    $workflow=static fn()=>westy_workflow_for_session($p,$sid);
    $GLOBALS['queue_provider_reply']=$ordinary(); westy_queue_tick($p);
    $update=['id'=>'12345678-1234-1234-1234-123456789abc','revision'=>2,'type'=>'Driver'];
    $facts=['schema'=>1,'stage'=>'assess','observed_at'=>gmdate('c'),'os'=>['name'=>'Windows 11 Pro','build'=>26200,'product_type'=>1],
        'hardware'=>['memory_bytes'=>17179869184,'system_disk_bytes'=>512000000000,'disks'=>[]],'reboot_pending'=>false,
        'update_scan'=>['state'=>'complete','installer_busy'=>false,'total'=>1,'remaining'=>0,'updates'=>[$update]]];
    $id=$identity($poll()['terminal']);
    $system(1,'terminal_start',$id+['approved'=>false]);
    $system(1,'terminal_progress',$id+['progress'=>['state'=>'completed','sequence'=>1,'input_sequence'=>0,'exit_code'=>0,
        'stdout'=>json_encode($facts,JSON_THROW_ON_ERROR),'stderr'=>'','duration_ms'=>10,'truncated'=>false]]);
    westy_queue_tick($p);
    if ($case==='card') {
        $card=$sql("SELECT id,script_sha256 FROM westy_queue_approvals WHERE tenant_id=? AND session_id=? AND kind='recipe' AND status='pending'",[1,$sid])->fetch();
        check($card && $card['script_sha256']===hash('sha256',$entry['body']),'staff sees the exact helper card');
        westy_queue_decide($p,$q['id'],1,'admin',(int)$card['id'],$card['script_sha256'],true); westy_queue_tick($p);
    }
    $w=$workflow(); $attempt=static fn()=>westy_repair_current_attempt($p,$w);
    $runs=static fn()=>(int)$sql('SELECT COUNT(*) FROM automation_runs ar JOIN agents ag ON ag.id=ar.agent_id
        WHERE ag.tenant_id=? AND ar.agent_id=? AND ar.alert_id=?',[1,1,1])->fetchColumn();
    check($attempt() && $runs()===1,'one real case-owned repair: '.$case);
    $run=(int)$attempt()['automation_run_id'];
    $job=(int)$sql('SELECT ar.job_id FROM automation_runs ar JOIN agents ag ON ag.id=ar.agent_id
        WHERE ag.tenant_id=? AND ar.id=? AND ar.agent_id=?',[1,$run,1])->fetchColumn();
    $p->beginTransaction(); check(repair_execution_claim($p,$job,1),'delivered approved helper'); $p->commit();
    $prestate=json_encode($base+['action'=>'none','reason'=>in_array($case,['not_workstation','service_unavailable'],true)?$case:$reason],JSON_THROW_ON_ERROR);
    $sql("UPDATE jobs j JOIN agents ag ON ag.id=j.agent_id SET j.status='done',j.exit_code=1,j.picked_at=UTC_TIMESTAMP(),
        j.finished_at=UTC_TIMESTAMP(),j.output=? WHERE ag.tenant_id=? AND j.agent_id=? AND j.id=?",
        [$case==='measurement_failed'?'The measurement failed.':'MP-PRESTATE-V1 '.$prestate,1,1,$job]);
    if ($case==='legacy') $sql("UPDATE agents SET agent_version='1.24.0' WHERE tenant_id=? AND id=?",[1,1]);
    if ($case==='hash_mismatch') {
        $p->beginTransaction();
        westy_repair_record_facts($p,$w,$attempt(),westy_repair_evidence($p,$w,$attempt()),'observing');
        $p->commit();
        check($attempt()['prestate_sha256']===hash('sha256',$prestate),'captured real pre-state before corruption');
        $sql('UPDATE westy_repair_attempts SET prestate_sha256=? WHERE tenant_id=? AND workflow_id=? AND automation_run_id=?',
            [str_repeat('0',64),1,$w['id'],$run]);
    }
    $GLOBALS['queue_provider_requests']=[];
    $result=westy_repair_reconcile($p,$w);
    $pending=json_decode($workflow()['pending_payload']??'null',true,32,JSON_THROW_ON_ERROR);
    check($result['state']==='failed' && $attempt()['rollback_state']==='none_declared' && $attempt()['rollback_job_id']===null,
        'accounted as a failed helper with no undo: '.$case);
    if (!in_array($case,['automatic','card','stop'],true)) {
        check($session()['status']==='error' && $pending['action']==='escalate' && empty($result['no_action'])
            && !$GLOBALS['queue_provider_requests'],'ordinary escalation: '.$case);
        continue;
    }
    check($session()['status']==='active' && $pending===null && $result['no_action']===$reason,'eligible no-op returns the live case');
    check(westy_case_log_sync($p,$w) && westy_case_log_sync($p,$w),'idempotent case history');
    $rows=static fn()=>westy_case_log_rows($p,$w['id']);
    $findings=array_values(array_filter($rows(),static fn($r)=>$r['kind']==='finding' && $r['cause_code']===$helperRule));
    check(count($findings)===1 && $findings[0]['summary']===$sentence && $findings[0]['evidence_sha256']===hash('sha256',$prestate),
        'one server finding with the stored hash');
    $failedAudits=static fn()=>(int)$sql("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=?
        AND action='westy_repair' AND detail=?",[1,1,westy_repair_event_detail($w,'failed','execution_not_successful')])->fetchColumn();
    check($failedAudits()===1,'the failure audit survives hand-back exactly once');
    $noBill=static fn()=>!array_filter($rows(),static fn($r)=>str_contains((string)$r['milepost_ref'],';service:')
        || ($r['kind']==='verify' && ($r['cause_code']===$helperRule || $r['step_key']==='outcome:'.$run)));
    check($noBill(),'no verify or service from the helper');
    $intentCount=static fn()=>(int)$sql("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_recipe_first' AND detail=?",
        [1,1,'session='.$sid.' workflow='.$w['id'].' automation=1 phase=intent'])->fetchColumn();
    check($intentCount()===1,'one intent for the selected helper');
    if ($case==='stop') {
        westy_queue_control($p,$q['id'],1,'admin','stop'); westy_queue_tick($p);
        check(!$GLOBALS['queue_provider_requests'] && westy_diag_probe_count($p,$sid)===1 && $runs()===1,'Stop holds the hand-back');
        continue;
    }
    $poll(); $propose(westy_workflow_checks()['storage']); westy_queue_tick($p);
    $history=westy_adaptive_history($p,$session());
    check(in_array($sentence,json_decode($GLOBALS['queue_provider_requests'][0]['user']??'{}',true,32,JSON_THROW_ON_ERROR)['instructions']??[],true)
        && westy_adaptive_saved_stage(end($history))['name']==='diagnose' && $intentCount()===1 && $runs()===1,
        'next real planner gets the server fact, including after card approval');
    $diagnostic=(int)end($history)['job_id'];
    $finish(1,$poll()['terminal']);
    $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'','explanation'=>'','probe_script'=>null,'done'=>true,
        'report'=>'The separate diagnostic completed.']];
    westy_queue_tick($p);
    $sql('UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE tenant_id=? AND id=?',[1,$sid]);
    $sql('UPDATE jobs j JOIN agents ag ON ag.id=j.agent_id SET j.finished_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE
        WHERE ag.tenant_id=? AND j.agent_id=? AND j.id=?',[1,1,$diagnostic]);
    $sql("UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.status='resolved',a.resolved_at=UTC_TIMESTAMP()-INTERVAL 20 SECOND
        WHERE ag.tenant_id=? AND a.agent_id=? AND a.id=?",[1,1,1]);
    $sql("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at)
        SELECT id,?,'none',25,UTC_TIMESTAMP()-INTERVAL 10 SECOND FROM agents WHERE tenant_id=? AND id=?
        ON DUPLICATE KEY UPDATE breach_level='none',last_val=25,last_eval_at=UTC_TIMESTAMP()-INTERVAL 10 SECOND",[$helperRule,1,1]);
    westy_queue_tick($p); westy_queue_tick($p);
    check(queue_item($q)['status']==='verified' && $attempt()['state']==='failed' && $attempt()['verified_at']===null
        && westy_case_log_sync($p,$workflow()) && $noBill() && $failedAudits()===1 && $intentCount()===1 && $runs()===1,
        'separate diagnostic and fresh monitoring resolve without promoting or billing the failed helper');
}
