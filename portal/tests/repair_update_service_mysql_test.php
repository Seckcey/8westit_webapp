<?php
/** Paid service repair uses the normal guarded reservation, delivery, monitoring, undo and case-log writer. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('CI')!=='true' || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'
    || !in_array(getenv('MILEPOST_TEST_DB_HOST'),['localhost','127.0.0.1'],true)) exit(2);
if ($argc===1) {
    foreach (['wuauserv','BITS'] as $service) foreach (['verified','rollback','cleared_rollback','repeat'] as $mode) {
        $child=proc_open([PHP_BINARY,__FILE__,$service,$mode],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child)!==0) exit(1);
    }
    exit(0);
}
if ($argc!==3 || !in_array($argv[1],['BITS','wuauserv'],true) || !in_array($argv[2],['verified','rollback','cleared_rollback','repeat'],true)) exit(2);
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
$argv[]='--standing';
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';
require_once $root.'/lib/westy_case_verdict.php';
require_once $root.'/lib/westy_case_setup.php';
[$name,$mode]=array_slice($argv,1,2);
repair_test_queue_policy($p,$customer);
mp_test_execute_sql($p,"ALTER TABLE clients ADD name VARCHAR(160), ADD UNIQUE KEY fixture_client(tenant_id,id);
    ALTER TABLE agents ADD hostname VARCHAR(160),ADD display_name VARCHAR(160),ADD os_version VARCHAR(80),ADD last_user VARCHAR(160),ADD policy_etag CHAR(12),
        ADD agent_uid VARCHAR(64) DEFAULT 'fixture',ADD target_version VARCHAR(20),ADD update_held INT DEFAULT 0;
    ALTER TABLE scripts ADD created_by INT UNSIGNED NULL,ADD UNIQUE KEY fixture_key(tenant_id,catalog_key);
    ALTER TABLE policies ADD name VARCHAR(160),ADD description TEXT;
    ALTER TABLE automation_v2_policies DROP FOREIGN KEY fk_autov2policy_automation;
    ALTER TABLE automations MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT, ADD created_by INT UNSIGNED NULL;
    ALTER TABLE automation_v2_policies ADD CONSTRAINT fk_autov2policy_automation FOREIGN KEY (automation_id) REFERENCES automations(id);
    ALTER TABLE westy_diag_probes ADD seq INT,ADD hypothesis TEXT,ADD explanation TEXT,ADD class VARCHAR(20),
        ADD decided_at DATETIME,ADD result_excerpt TEXT;
    CREATE TABLE sites(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL);
    CREATE TABLE device_groups(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL);
    UPDATE clients SET name='Fixture' WHERE id=1 AND tenant_id=1;");
foreach (['2026-11-19_client_autonomy.sql','2026-11-19_westy_admin_actions.sql','2026-11-20_westy_case_log.sql','2026-11-21_recipe_prestate.sql'] as $file)
    mp_test_execute_sql_file($p,mp_test_migration($file));
$rule='svc_running:'.$name; $recipe=westy_repair_recipe($rule);
repair_test_selected_queue($p,$customer,1,$rule,'Service stopped');
$p->prepare("UPDATE alerts SET rule_key=?,instance=?,compare_op='lt',threshold=1 WHERE id=1 AND agent_id=1")->execute([$rule,$name]);
$p->prepare("UPDATE policies SET doc_json=JSON_SET(doc_json,'$.monitor_services',JSON_ARRAY(?)) WHERE tenant_id=1 AND id=1")->execute([$name]);
$session=static fn()=>westy_diag_session_get($p,1,1);
$w=westy_workflow_for_session($p,1);
$catalog=array_column(mp_builtin_script_catalog(),null,'key');
foreach (['fix','undo'] as $intent) {
    $body=$catalog[MP_UPDATE_SERVICES[$name][$intent]]['body'];
    check(denied(fn()=>mp_job_insert($p,1,1,'powershell',$body)), 'an operator cannot mint the case-only '.$intent.' body');
}
$check=$catalog[MP_UPDATE_SERVICES[$name]['check']]['body'];
$hash=hash('sha256',$check);
$values=['name'=>$name,'status'=>'Stopped','start_type'=>'Disabled','workstation'=>true,'policy_managed'=>false];
$json=json_encode($values);
$caseBefore=westy_case_check_record($p,$w,$rule);
check($caseBefore===null,'a new case has no reviewed verdict');
$checkJob=12345;
repair_test_seed_unknown_job($p,$checkJob,1,$check,1);
$p->prepare("UPDATE jobs SET status='done',exit_code=0,output=?,finished_at=UTC_TIMESTAMP() WHERE agent_id=1 AND id=?")
    ->execute(['MP-CHECK-V1 '.$json,$checkJob]);
$p->prepare("INSERT INTO westy_diag_probes(id,session_id,seq,script,script_sha256,decision,job_id,class,result_excerpt)
    VALUES(1,1,1,?,?,'auto',?,'read_only',?)")->execute([$check,$hash,$checkJob,'MP-CHECK-V1 '.$json]);
$p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,subject_id,session_id,script_sha256,expires_at,delivered_at)
    VALUES(1,1,1,?,?,?,'westy',1,1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$customer,$checkJob,hash('sha256','case check'),$hash]);
$p->prepare('UPDATE jobs j JOIN repair_executions ex ON ex.job_id=j.id AND ex.agent_id=j.agent_id SET j.finished_at=ex.delivered_at
    WHERE ex.tenant_id=? AND j.id=?')->execute([1,$checkJob]);
mp_audit_write($p,1,1,1,'westy_case_check','session=1 probe=1 check='.MP_UPDATE_SERVICES[$name]['check'],'',true);
$tick=static fn()=>westy_repair_step($p,$session());
check($tick() && $tick(),'Auto imports and creates the exact fix');
$fix=tenant_query($p,'SELECT a.* FROM automations a JOIN scripts s ON s.tenant_id=a.tenant_id AND s.id=a.script_id
    WHERE a.tenant_id=? AND s.catalog_key=?',[1,$recipe['catalog_key']])->fetch();
check($fix && (int)$fix['is_enabled']===0 && $fix['match_rule']===$rule && $tick(),'new automation saved Off before its separate audited toggle');
$id=(int)$fix['id'];
$preview=static fn($sid)=>automation_dispatch_candidate($id,['id'=>1,'agent_id'=>1],$sid,true);
check(!$preview(null)['ok'] && $preview(1)['ok'],'case-only preview with captured Disabled check');
foreach (['MP-CHECK-V1 '.json_encode(array_replace($values,['policy_managed'=>true])),'private'] as $unfit) {
    $p->beginTransaction();
    try {
        $p->prepare('UPDATE jobs SET output=? WHERE id=? AND agent_id=1')->execute([$unfit,$checkJob]);
        check(!$preview(1)['ok'],'changed check cannot authorize repair');
    } finally { $p->rollBack(); }
}
$p->beginTransaction();
try {
    $p->prepare('UPDATE repair_executions SET delivered_at=UTC_TIMESTAMP()+INTERVAL 1 MINUTE WHERE tenant_id=1 AND job_id=?')->execute([$checkJob]);
    check(!$preview(1)['ok'],'completion before delivery is not a check');
} finally { $p->rollBack(); }
$undoScript=tenant_query($p,'SELECT * FROM scripts WHERE tenant_id=? AND catalog_key=?',[1,$recipe['rollback']])->fetch();
check($undoScript && $undoScript['body']===$catalog[$recipe['rollback']]['body'],'Auto imported the reviewed undo with the fix');
if ($mode==='repeat') {
    $prior=westy_workflow_uuid();
    $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,resolved_at)
        VALUES(2,1,?,'svc_running',?,'critical','resolved',UTC_TIMESTAMP()-INTERVAL 2 DAY,UTC_TIMESTAMP()-INTERVAL 2 DAY)")->execute([$rule,$name]);
    $p->prepare("INSERT INTO westy_diag_sessions(id,tenant_id,agent_id,user_id,status,workflow_key) VALUES(2,1,1,1,'done',?)")->execute([$prior]);
    $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,ticket_id)
        VALUES(?,1,2,1,2,'8west',?,'resolved',11)")->execute([$prior,$customer]);
    repair_test_seed_unknown_job($p,10001,1,$catalog[$recipe['catalog_key']]['body'],172800);
    $p->prepare("UPDATE jobs SET status='done',exit_code=0 WHERE id=? AND agent_id=?")->execute([10001,1]);
    $p->prepare("INSERT INTO automation_runs(automation_id,alert_id,agent_id,job_id,created_at)
        VALUES(?,2,1,10001,UTC_TIMESTAMP()-INTERVAL 2 DAY)")->execute([$id]);
    $priorRun=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO westy_repair_attempts(tenant_id,workflow_id,automation_run_id,script_sha256,state,verified_at)
        VALUES(1,?,?,?,'verified',UTC_TIMESTAMP()-INTERVAL 2 DAY)")->execute([$prior,$priorRun,hash('sha256',$catalog[$recipe['catalog_key']]['body'])]);
    check(!$preview(1)['ok'] && !automation_dispatch_candidate($id,['id'=>1,'agent_id'=>1],1)['ok'],'a second paid repair is refused before reservation');
    diag_advance($p,1,1,$session(),diag_load_agent($p,1,1),null);
    $outbox=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true);
    check($session()['status']==='error' && $outbox['action']==='escalate' && $outbox['summary']===westy_case_verdict_sentence('repair_repeated')
        && !westy_repair_current_attempt($p,$w) && !(int)$p->query('SELECT COUNT(*) FROM automation_runs WHERE alert_id=1')->fetchColumn(),'repeat goes to a person without a new job');
    exit(0);
}
check($tick(),'normal repair dispatch');
$r=westy_repair_current_attempt($p,$w); $run=(int)$r['automation_run_id'];
$job=(int)tenant_query($p,'SELECT ar.job_id FROM automation_runs ar JOIN automations a ON a.id=ar.automation_id WHERE a.tenant_id=? AND ar.id=?',[1,$run])->fetchColumn();
$p->beginTransaction();check(repair_execution_claim($p,$job,1),'real receipt delivers the exact fix');$p->commit();
$lines=static fn()=>westy_case_log_rows($p,$w['id']);
$bills=static fn()=>array_values(array_filter($lines(),static fn($l)=>str_ends_with((string)$l['milepost_ref'],';service:windows_update_repair')));
$writeFix=static function(array $pre,int $exit=0)use($p,$job) {
    $p->prepare("UPDATE jobs SET status=?,picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),exit_code=?,output=? WHERE id=? AND agent_id=1")
        ->execute([$exit?'error':'done',$exit,'MP-PRESTATE-V1 '.json_encode($pre)."\n".($exit
            ?'The service does not qualify for this repair. Nothing was changed.':'The service reached Running and its local interface answered.')."\nPrivate endpoint output",$job]);
};
$acted=$values+['action'=>'restore_start_type','reason'=>'disabled'];
$p->beginTransaction();
try {
    $writeFix(array_replace($acted,['start_type'=>'Manual','action'=>'none','reason'=>'healthy']),1);
    $failed=westy_repair_reconcile($p,$w);
    check($failed['state']==='failed' && westy_case_log_sync($p,$w) && !$bills(),'between-check state change escalates without a charge');
    $notice=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true);
    check(westy_repair_step($p,$session()),'the driver revisits the settled attempt');
    $unchanged=westy_repair_current_attempt($p,$w);
    check($unchanged['rollback_state']==='not_applicable' && $unchanged['rollback_reason']==='startup_unchanged' && $unchanged['rollback_job_id']===null
        && (int)tenant_query($p,"SELECT COUNT(*) FROM repair_executions WHERE tenant_id=? AND owner_kind='rollback' AND subject_id=?",[1,$run])->fetchColumn()===0
        && !in_array('verify',array_column($lines(),'kind'),true) && !$bills() && $notice['action']==='escalate','no undo, verify or charge for an unperformed change');
} finally { $p->rollBack(); $GLOBALS['remote']='working'; }
$writeFix($acted);
$now=time();
$rollback=in_array($mode,['rollback','cleared_rollback'],true);
$finish=$now-($rollback?2100:10);
$at=static fn(int $offset):string=>gmdate('Y-m-d H:i:s',$finish+$offset);
$p->prepare('UPDATE alerts SET opened_at=? WHERE agent_id=1 AND id=1')->execute([$at(-180)]);
$p->prepare('UPDATE westy_diag_sessions SET created_at=? WHERE tenant_id=1 AND id=1')->execute([$at(-120)]);
$p->prepare('UPDATE westy_alert_workflows SET created_at=? WHERE tenant_id=1 AND id=?')->execute([$at(-120),$w['id']]);
$p->prepare('UPDATE westy_alert_queue_items SET started_at=? WHERE tenant_id=1 AND session_id=1')->execute([$at(-120)]);
$p->prepare('UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=? WHERE agent_id=1 AND id=?')
    ->execute([$at(-110),$at(-110),$at(-100),$at(-95),$checkJob]);
$p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE tenant_id=1 AND job_id=?')
    ->execute([$at(-110),$at(-100),$at(140),$checkJob]);
$p->prepare('UPDATE automation_runs SET created_at=? WHERE agent_id=1 AND id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE automation_run_outcomes SET created_at=? WHERE automation_run_id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE westy_repair_attempts SET created_at=? WHERE tenant_id=1 AND automation_run_id=?')->execute([$at(-60),$run]);
$p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE tenant_id=1 AND job_id=?')
    ->execute([$at(-60),$at(-30),$at(240),$job]);
$p->prepare('UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=? WHERE id=? AND agent_id=1')
    ->execute([$at(-60),$at(-60),$at(-30),$at(0),$job]);
if ($rollback) {
    if ($mode==='cleared_rollback') {
        $p->prepare("UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.status='resolved',a.resolved_at=?
            WHERE ag.tenant_id=? AND a.agent_id=? AND a.id=?")->execute([$at(5),1,1,1]);
        $p->prepare("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at)
            SELECT id,?,'none',1,? FROM agents WHERE tenant_id=? AND id=?")->execute([$rule,$at(10),1,1]);
        repair_observation_record($p,1,$rule,'none',1,$at(10));
        check(!westy_queue_session_can_dispatch($p,1) && westy_queue_session_can_dispatch($p,1,true,true),
            'the cleared alert permits only the existing undo allowance');
    }
    $settled=westy_repair_reconcile($p,$w);
    $pendingUndo=westy_repair_current_attempt($p,$w);
    check($settled['state']==='undoing' && $pendingUndo['state']==='undoing' && $pendingUndo['rollback_state']==='pending'
        && $pendingUndo['rollback_job_id']===null,'unverified change selects its original startup state');
    if ($mode==='cleared_rollback') {
        diag_poll_step($p,1,1,$session(),true);
        diag_poll_step($p,1,1,$session(),true);
    } else westy_repair_dispatch_rollback($p,$w,$run);
    $attempt=westy_repair_current_attempt($p,$w);
    $undo=(int)$attempt['rollback_job_id'];
    $receipt=tenant_query($p,'SELECT ex.*,j.payload FROM repair_executions ex JOIN jobs j ON j.id=ex.job_id AND j.agent_id=ex.agent_id
        WHERE ex.tenant_id=? AND ex.job_id=?',[1,$undo])->fetch();
    check($undo>0 && $receipt['owner_kind']==='rollback' && (int)$receipt['subject_id']===$run && $receipt['payload']===$undoScript['body']
        && (int)tenant_query($p,"SELECT COUNT(*) FROM repair_executions WHERE tenant_id=? AND agent_id=? AND session_id=? AND owner_kind='rollback' AND subject_id=?",
            [1,1,1,$run])->fetchColumn()===1,'one bound undo for this service');
    $p->beginTransaction();
    check(repair_execution_claim($p,$undo,1),'real rollback receipt delivers');
    $p->prepare("UPDATE jobs SET status='done',exit_code=0,picked_at=UTC_TIMESTAMP(),finished_at=UTC_TIMESTAMP(),output='The startup setting was restored to Disabled.' WHERE agent_id=1 AND id=?")->execute([$undo]);
    ai_staff_settle_job($p,$undo,1,'done');
    $p->commit();
    westy_repair_reconcile($p,$w);
    $attempt=westy_repair_current_attempt($p,$w);
    $notice=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true);
    check($attempt['state']==='failed' && $attempt['rollback_state']==='done' && $attempt['rollback_reason']==='startup_restored'
        && $session()['status']==='error' && $notice['action']==='escalate' && westy_case_log_sync($p,$w) && !$bills()
        && !in_array('verify',array_column($lines(),'kind'),true),'undo restores Disabled, hands to a person and adds no charge');
    check(str_contains(implode(' ',array_column($lines(),'summary')),'The startup setting was restored to Disabled.')
        && !str_contains(json_encode($lines()),'Private endpoint output'),'case history includes only the reviewed rollback sentence');
    if ($mode==='cleared_rollback') check(str_contains($notice['summary'],'The undo ran and restored the service startup setting to Disabled.')
        && westy_workflow_deliver($p,1)['remote_state']==='needs_human','the ticket receives the actual undo outcome after the alert cleared');
    exit(0);
}
$p->prepare("UPDATE alerts SET status='resolved',resolved_at=? WHERE id=1 AND agent_id=1")->execute([gmdate('Y-m-d H:i:s',$now-1)]);
$p->prepare("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES(1,?,'none',1,?)")
    ->execute([$rule,gmdate('Y-m-d H:i:s',$now)]);
repair_observation_record($p,1,$rule,'none',1,gmdate('Y-m-d H:i:s',$now));
for ($i=0;$i<3;$i++) self_healing_v2_outcome_reconcile_one($p,$run);
check(westy_case_log_sync($p,$w) && !$bills(),'v2 outcome alone cannot produce a charge');
$p->beginTransaction();
try {
    westy_workflow_enqueue($p,$w,'progress','A prior handoff is still pending.');
    $pending=westy_workflow_for_session($p,1)['pending_payload'];
    $deferred=westy_repair_reconcile($p,$w);
    check($deferred['state']!=='verified' && westy_repair_current_attempt($p,$w)['verified_at']===null && westy_case_log_sync($p,$w)
        && !in_array('verify',array_column($lines(),'kind'),true) && !$bills() && westy_workflow_for_session($p,1)['pending_payload']===$pending,
        'a competing outbox event prevents local verification and billing even with fresh recovery proof');
} finally { $p->rollBack(); }
$p->beginTransaction();
try {
    $reads=0;
    $clock=static function()use($now,&$reads):int{return ++$reads===1?$now:$now+301;};
    $deferred=westy_repair_reconcile($p,$w,$clock);
    check($reads===2 && $deferred['state']!=='verified' && westy_repair_current_attempt($p,$w)['verified_at']===null
        && westy_case_log_sync($p,$w) && !in_array('verify',array_column($lines(),'kind'),true) && !$bills()
        && westy_workflow_for_session($p,1)['pending_payload']===null,'proof expiring during the ownership check leaves both verification and resolve unwritten');
} finally { $p->rollBack(); }
check(westy_repair_reconcile($p,$w)['state']==='verified','first fresh recovery verifies without a sustained window');
check(westy_case_log_sync($p,$w) && westy_case_log_sync($p,$w) && count($bills())===1,'exactly one billable verification');
check(str_contains(implode(' ',array_column($lines(),'summary')),'The service reached Running and its local interface answered.')
    && !str_contains(json_encode($lines()),'Private endpoint output'),'case history includes only the reviewed repair sentence');
$attempt=westy_repair_current_attempt($p,$w);
$proof=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true);
check($proof['action']==='resolve' && $proof['verification_method']==='agent_job_and_alert_recovery'
    && $proof['job_id']===$job && $attempt['prestate_sha256']===hash('sha256',json_encode($acted))
    && $bills()[0]['evidence_sha256']===hash('sha256',westy_case_log_json([$run,$attempt['script_sha256'],$attempt['prestate_sha256'],
        $attempt['last_evidence_at'],$attempt['verified_at']])),'the billing evidence binds the original script, applied change and fresh monitoring');
// The same otherwise billable diagnostic and later idle stop exercise both ordinary paths.
foreach (array_merge(['Fixture_Control'],array_keys(MP_UPDATE_SERVICES)) as $service) {
    $p->beginTransaction();
    try {
        $testRule='svc_running:'.$service;
        $p->prepare('UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.rule_key=?,a.instance=?
            WHERE ag.tenant_id=? AND a.agent_id=? AND a.id=?')->execute([$testRule,$service,1,1,1]);
        $p->prepare('UPDATE alert_state st JOIN agents ag ON ag.id=st.agent_id SET st.rule_key=?
            WHERE ag.tenant_id=? AND st.agent_id=? AND st.rule_key=?')->execute([$testRule,1,1,$rule]);
        $p->prepare('UPDATE westy_repair_attempts SET verified_at=? WHERE tenant_id=? AND workflow_id=? AND automation_run_id=?')
            ->execute([gmdate('Y-m-d H:i:s',$now-1),1,$w['id'],$run]);
        $p->prepare('UPDATE repair_observations o JOIN repair_executions ex ON ex.generation=o.generation SET o.healthy=0
            WHERE ex.tenant_id=? AND ex.agent_id=? AND ex.job_id=? AND o.observed_at=?')->execute([1,1,$job,gmdate('Y-m-d H:i:s',$now)]);
        $generic=westy_workflow_evidence($p,$w);
        $recurring=array_column(westy_repair_recurrence_candidates($p),'id');
        if ($service==='Fixture_Control') {
            check(($generic['job_id']??0)===$checkJob && in_array($w['id'],$recurring,true),'ordinary service control reaches both paths');
        } else {
            check($generic===null && !in_array($w['id'],$recurring,true),"$testRule cannot use ordinary resolution or enter the recurrence sweep");
        }
    } finally { $p->rollBack(); }
}
$p->prepare("UPDATE alert_state SET breach_level='critical',last_val=0 WHERE agent_id=1 AND rule_key=?")->execute([$rule]);
check(westy_repair_reconcile($p,$w)['state']==='verified','later idle stop is not a recurrence');
check(westy_case_recent_repair($p,1,$rule) && westy_case_recent_repair($p,1,$rule,'another-workflow') && !westy_case_recent_repair($p,1,$rule,$w['id'])
    && !westy_case_recent_repair($p,1,'svc_running:'.($name==='BITS'?'wuauserv':'BITS'),'another-workflow'),'paid repeat is per case, device and exact service');
tenant_unbind();
tenant_bind(2);
try {
    check(!westy_case_recent_repair($p,1,$rule,'another-workflow') && westy_case_check_record($p,$w,$rule)===null,
        'tenant isolation for paid proof and prior repair');
} finally {
    tenant_unbind();
    tenant_bind(1);
}
echo "Paid update service proof passed for $name.\n";
