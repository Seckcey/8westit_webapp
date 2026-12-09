<?php
/** Disposable real queue, workflow outbox and monitoring tables. Only the Safeharbor exchange is synthetic. */
declare(strict_types=1);
define('WESTY_S3_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
define('WESTY_CASE_LOG_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_s1_mysql_test.php';
$selfRecoveryStartPass=$pass;

$newCase=static function(string $rule='mem') use ($p,$resetS1,$startS1): array {
    unset($GLOBALS['queue_handoff_receiver'],$GLOBALS['CONFIG']['westy_workflow']['self_recovered']);
    $resetS1();
    // Each case reuses alert 100 and agent 3 in this disposable database.
    $p->exec("DELETE FROM audit_log WHERE tenant_id=1 AND ((action='alert_resolve' AND detail='alert#100') OR detail='sr fixture')");
    $p->exec('DELETE FROM desktop_interactive_events WHERE agent_id=3');
    $p->exec('DELETE FROM desktop_interactive_actions WHERE agent_id=3');
    $p->exec('DELETE FROM desktop_interactive_sessions WHERE agent_id=3');
    $p->exec('DELETE FROM alerts WHERE id=103');
    [$metric,$instance]=array_pad(explode(':',str_replace('baseline:','',$rule),2),2,'');
    $p->prepare("UPDATE alerts SET rule_key=?,metric_key=?,instance=?,threshold=?,compare_op='gt' WHERE agent_id=3 AND id=100")
        ->execute([$rule,$metric,$instance,str_starts_with($rule,'baseline:')?null:90]);
    $q=$startS1();
    $sid=(int)queue_item($q)['session_id'];
    $p->prepare('UPDATE westy_alert_workflows SET created_at=UTC_TIMESTAMP()-INTERVAL 90 MINUTE WHERE tenant_id=1 AND session_id=?')->execute([$sid]);
    $p->prepare('UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 90 MINUTE WHERE tenant_id=1 AND id=?')->execute([$sid]);
    $p->exec('UPDATE alerts SET opened_at=UTC_TIMESTAMP()-INTERVAL 91 MINUTE WHERE agent_id=3 AND id=100');
    $w=westy_workflow_deliver($p,$sid);
    check($w['remote_state']==='working' && $w['pending_payload']===null,'fixture starts with an acknowledged claim');
    return [$q,$sid,$w];
};
$resolve=static function(int $minutes) use ($p):void {
    $p->prepare("UPDATE alerts SET status='resolved',resolved_at=TIMESTAMPADD(MINUTE,?,UTC_TIMESTAMP()) WHERE agent_id=3 AND id=100")->execute([-$minutes]);
};
// The lead can also run this file with --baseline against the unmodified source. This test uses
// only original entry points. With S2c installed the disabled policy exercises the same path.
[$q,$sid]=$newCase();
$GLOBALS['CONFIG']['westy_workflow']['self_recovered']=['enabled'=>false];
$resolve(1);
for ($n=0;$n<3;$n++) westy_queue_tick($p);
check(westy_diag_session_get($p,1,$sid)['status']==='active' && queue_item($q)['status']==='active',
    'baseline: a resolved memory alert alone leaves its selected diagnostic active across three ticks');
if (in_array('--baseline',$argv,true)) return;

require_once $root.'/lib/westy_self_recovery.php';
mp_test_execute_sql_file($p,mp_test_migration('2026-09-22_alert_ignores.sql'));
$p->exec("ALTER TABLE agents ADD rustdesk_id VARCHAR(32) NOT NULL DEFAULT '', ADD rustdesk_version VARCHAR(32) NOT NULL DEFAULT '', ADD rustdesk_status_json TEXT");
mp_test_execute_sql_file($p,mp_test_migration('2026-11-21_recipe_prestate.sql'));
mp_test_execute_sql_file($p,mp_test_migration('2026-11-29_self_heal_device_wide_trigger.sql'));
$telemetry=file_get_contents(mp_test_migration('2026-07-01_phase2_telemetry.sql'));
foreach (['agent_metric_samples','agent_metric_rollup'] as $table) {
    if (!preg_match('/CREATE TABLE IF NOT EXISTS '.$table.' \([\s\S]*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',$telemetry,$ddl))
        throw new RuntimeException('Missing telemetry definition for '.$table);
    $p->exec($ddl[0]);
}
$monitor=static function(string $rule,int $minutes,float $value=45) use ($p,$resolve):void {
    $metric=str_replace('baseline:','',$rule);
    $resolve($minutes);
    $p->exec('DELETE FROM agent_metric_samples');
    $p->exec('DELETE FROM agent_metric_rollup');
    $p->prepare('UPDATE agents SET last_seen_at=UTC_TIMESTAMP(),rustdesk_status_json=? WHERE tenant_id=1 AND id=3')
        ->execute([json_encode(['installed'=>false,'service'=>'not-installed','id_present'=>false,'credential_present_current_heartbeat'=>false,
            'status_received_at'=>gmdate('Y-m-d\TH:i:s\Z')],JSON_THROW_ON_ERROR)]);
    $insert=$p->prepare('INSERT INTO agent_metric_samples(agent_id,metric_key,value,sampled_at) VALUES(3,?,?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP()))');
    foreach ([-120,-60,0] as $delta) $insert->execute([$metric,$value,$delta]);
    if (str_starts_with($rule,'baseline:')) {
        $insert=$p->prepare("INSERT INTO agent_metric_rollup(agent_id,metric_key,bucket,bucket_at,avg_v,samples)
            VALUES(3,?,'hour',TIMESTAMPADD(HOUR,?,UTC_DATE()),45,10)");
        for ($hour=1;$hour<=96;$hour++) $insert->execute([$metric,-$hour]);
    } else {
        $p->prepare("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES(3,?,'none',?,UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE breach_level='none',breach_since=NULL,clear_since=NULL,last_val=?,last_eval_at=UTC_TIMESTAMP()")
            ->execute([$rule,$value,$value]);
    }
};
$requests=[];
$receive=static function(?string $error=null) use (&$requests):void {
    $requests=[];
    $GLOBALS['queue_handoff_receiver']=static function(string $body) use (&$requests,$error):?array {
        $r=json_decode($body,true,32,JSON_THROW_ON_ERROR); $requests[]=$r;
        if ($r['action']!=='close_self_recovered') return null;
        if ($error!==null) return ['ok'=>false,'error'=>$error];
        return ['ok'=>true]+array_intersect_key($r,array_flip(['event_key','tenant_slug','customer_id','alert_key','workflow_key','action']))
            +['receipt_id'=>$r['event_key'],'version'=>$r['expected_version']+1,'state'=>'closed_self_recovered','ticket_id'=>10,
                'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=10'];
    };
};
$actions=static function(string $action) use (&$requests):array {
    return array_values(array_filter($requests,static fn(array $r):bool=>$r['action']===$action));
};
$audit=static function(array $w,string $event) use ($p):int {
    $q=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_self_recovery' AND detail LIKE ?");
    $q->execute([1,$w['agent_id'],'workflow='.$w['id'].' % event='.$event.'%']);
    return (int)$q->fetchColumn();
};
// Only seed retained history in the checked disposable database. No fixture job is dispatched.
function sr_history_job(PDO $pdo,string $type,int $age,string $payload='synthetic observation',string $status='done'):int
{
    $id=1+(int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM jobs')->fetchColumn();
    repair_test_seed_unknown_job($pdo,$id,3,$payload,$age);
    $pdo->prepare("UPDATE jobs SET job_type=?,status=?,exit_code=IF(?='running',NULL,0),
        finished_at=IF(?='running',NULL,picked_at) WHERE id=? AND agent_id=3")->execute([$type,$status,$status,$status,$id]);
    return $id;
}
$completedProbe=static function(int $sid,int $minutes,bool $saveFinding=false) use ($p,$ordinary):int {
    $review=null;
    if ($saveFinding) {
        $stage=westy_adaptive_stage('diagnose',60,'Read current usage');
        $review=endpoint_terminal_alert_review($p,westy_diag_session_get($p,1,$sid),'synthetic observation','Read current usage',[],$ordinary,$stage);
    }
    $probe=westy_diag_probe_add($p,$sid,1,'Read memory','Read current usage','synthetic observation','read_only','auto',$review);
    $job=sr_history_job($p,'powershell',$minutes*60);
    $p->prepare('UPDATE westy_diag_probes SET job_id=?,result_excerpt=? WHERE session_id=? AND id=?')->execute([$job,'Observed',$sid,$probe['id']]);
    if ($saveFinding) $p->prepare('UPDATE jobs SET output=? WHERE agent_id=3 AND id=?')->execute(['Memory use was 45 percent.',$job]);
    return $job;
};
$closed=static function(string $rule='mem') use ($newCase,$completedProbe,$p):array {
    [$q,$sid,$w]=$newCase($rule);
    $completedProbe($sid,55);
    check(westy_diag_session_close($p,1,$sid,'done','Read-only observation.'),'close diagnostic fixture');
    $p->prepare('UPDATE westy_diag_sessions SET closed_at=UTC_TIMESTAMP()-INTERVAL 50 MINUTE WHERE tenant_id=1 AND id=?')->execute([$sid]);
    return [$q,$sid,$w];
};
if (defined('WESTY_HANDOFF_RECOVERY_TEST_BOOTSTRAP')) return;
foreach (['mem','baseline:cpu'] as $rule) {
    [$q,$sid,$w]=$closed($rule);
    $monitor($rule,31); $receive();
    westy_queue_tick($p); westy_queue_tick($p);
    $finding=tenant_query($p,"SELECT evidence_sha256 FROM westy_case_log_entries WHERE tenant_id=? AND case_id=? AND kind='finding' AND step_key='close:self_recovered'",[1,$w['id']])->fetchAll(PDO::FETCH_COLUMN);
    check(count($actions('close_self_recovered'))===1 && $finding===[$actions('close_self_recovered')[0]['evidence_sha256']]
        && westy_workflow_for_session($p,$sid)['remote_state']==='closed_self_recovered'
        && queue_item($q)['status']==='seen' && queue_item($q)['reason']==='self_recovered' && $audit($w,'queued')===1,'accepted '.$rule);
}
// Use the actual catalog bytes, pre-state parser and delivered lineage for both helper outcomes.
foreach ([false,true] as $acted) {
    [$q,$sid,$w]=$newCase();
    $body=array_column(mp_builtin_script_catalog(),null,'key')[westy_repair_recipe('mem')['catalog_key']]['body'];
    $hash=hash('sha256',$body);
    $job=sr_history_job($p,'powershell',45*60,$body,$acted?'done':'error');
    $measured=['total_bytes'=>4294967296,'top_category'=>'listed_helper','helper'=>'WmiPrvSE',
        'helper_bytes'=>$acted?1073741824:1000,'action'=>$acted?'end_process':'none','reason'=>$acted?'acted':'below_threshold'];
    $output='MP-PRESTATE-V1 '.json_encode($measured,JSON_THROW_ON_ERROR);
    $pre=westy_repair_prestate_parse(westy_repair_recipe('mem'),'mem',$output);
    check($pre['state']==='captured','captured helper pre-state');
    $p->prepare('UPDATE jobs SET exit_code=?,output=? WHERE id=? AND agent_id=3')->execute([$acted?0:1,$output,$job]);
    $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,subject_id,
        session_id,script_sha256,expires_at,delivered_at) VALUES(1,3,1,?,?,?,'automation',1,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 46 MINUTE)")
        ->execute([$w['customer_id'],$job,hash('sha256',$w['id']),$sid,$hash]);
    $p->prepare('INSERT INTO automation_runs(automation_id,alert_id,agent_id,job_id) VALUES(1,100,3,?)')->execute([$job]);
    $run=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO automation_run_outcomes(automation_run_id,approval_fingerprint,trigger_rule_key,trigger_metric_key,
        trigger_instance,verification_timeout_min,outcome_state,reason_code,created_at,job_terminal_at,verification_due_at,evidence_observed_at,terminal_at)
        VALUES(?,?,'mem','mem','',15,?,?,UTC_TIMESTAMP()-INTERVAL 50 MINUTE,UTC_TIMESTAMP()-INTERVAL 45 MINUTE,?, ?,UTC_TIMESTAMP()-INTERVAL 30 MINUTE)")
        ->execute([$run,$hash,$acted?'not_healed':'failed',$acted?'alert_still_open':'job_error',
            $acted?gmdate('Y-m-d H:i:s',time()-1800):null,$acted?gmdate('Y-m-d H:i:s',time()-1900):null]);
    $p->prepare("INSERT INTO westy_repair_attempts(workflow_id,tenant_id,automation_run_id,script_sha256,state,reason,
        prestate_state,prestate_json,prestate_sha256,rollback_state) VALUES(?,1,?,?,'failed','execution_not_successful','captured',?,?,'none_declared')")
        ->execute([$w['id'],$run,$hash,$pre['json'],$pre['sha256']]);
    westy_diag_session_close($p,1,$sid,'done','Memory helper checked.');
    $monitor('mem',31);
    check(westy_repair_no_action($p,$w)===($acted?null:'below_threshold'),'retained helper result matches its actual action');
    $facts=westy_self_recovery_facts($p,$w,time());
    check(westy_self_recovery_decide($facts,westy_self_recovery_policy(),time())['decision']===($acted?'none':'close'),'only a proved no-action helper qualifies');
    if ($acted) {
        $receive(); westy_queue_tick($p);
        check(($actions('escalate')[0]['summary']??null)==='The repair did not produce verified sustained recovery. Frankie must review the saved attempt. Nothing was undone: the Windows helper starts again by itself.'
            && !$actions('close_self_recovered') && $audit($w,'queued')===0,'acted helper retains its original escalation');
    } else {
        $p->beginTransaction();
        try {
            $other=sr_history_job($p,'powershell',40*60);
            ai_staff_action($p,ai_staff_member($p,'l1_tech'),'delivered','execution',['action_class'=>'C1','agent_id'=>3,'session_id'=>$sid,'job_id'=>$other]);
            $f=westy_self_recovery_facts($p,$w,time());
            check(!$f['can_clear'],'one no-action helper cannot excuse a different delivered change');
        } finally { $p->rollBack(); }
        $receive(); westy_queue_tick($p);
        check(count($actions('close_self_recovered'))===1 && queue_item($q)['reason']==='self_recovered','proved no-action helper closes without a repair charge');
    }
}
[$q,$sid,$w]=$closed('baseline:cpu'); $monitor('baseline:cpu',31,57); $receive();
westy_queue_tick($p);
check(!$actions('close_self_recovered') && !$actions('escalate'),'elevated baseline waits');
$resolve(61); westy_queue_tick($p);
check(str_starts_with($actions('escalate')[0]['summary'],WESTY_WORKFLOW_CLEARED_SUMMARY) && $audit($w,'handoff_cleared')===1,'unhealthy baseline times out');
[$q,$sid,$w]=$closed(); $monitor('mem',10); $receive();
for ($n=0;$n<3;$n++) westy_queue_tick($p);
check(!$actions('escalate') && !$actions('resolve') && !$actions('close_self_recovered'),'wait suppresses both legacy terminals');
$resolve(30); westy_queue_tick($p);
check(count($actions('close_self_recovered'))===1,'closes at the window boundary');
[$q,$sid,$w]=$closed(); $monitor('mem',10); $receive(); westy_queue_tick($p);
$p->exec("UPDATE alerts SET status='open',resolved_at=NULL WHERE id=100 AND agent_id=3");
westy_queue_tick($p);
check(!$actions('close_self_recovered') && count($actions('escalate'))===1,'reopened case takes ordinary handoff');
[$q,$sid,$w]=$closed(); $monitor('mem',10); $receive();
$p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,status,opened_at)
    VALUES(401,3,'baseline:mem','mem','open',UTC_TIMESTAMP()-INTERVAL 4 MINUTE)");
westy_queue_tick($p); $resolve(31); westy_queue_tick($p);
check(!$actions('close_self_recovered') && !$actions('escalate'),'a newer alert on the same metric holds the window');
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE agent_id=3 AND id=401");
$resolve(61); westy_queue_tick($p);
check(!$actions('close_self_recovered') && $audit($w,'handoff_cleared')===1,'even a resolved newer episode rules out a continuous clear window');

// An established diagnostic can still qualify for the original job-backed resolve with the switch off.
[$q,$sid,$w]=$closed(); $monitor('mem',10); $receive();
$GLOBALS['CONFIG']['westy_workflow']['self_recovered']=['enabled'=>false];
$p->prepare("UPDATE jobs j JOIN westy_diag_probes p ON p.job_id=j.id SET j.finished_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE
    WHERE j.agent_id=3 AND p.session_id=?")->execute([$sid]);
westy_queue_tick($p);
check(($actions('resolve')[0]['summary']??null)==='Westy completed troubleshooting. A successful agent job and fresh monitoring confirm the original alert recovered.'
    && $actions('resolve')[0]['verification_method']==='agent_job_and_alert_recovery' && !$actions('close_self_recovered')
    && queue_item($q)['status']==='verified' && $audit($w,'queued')===0,'disabled policy retains the original resolve');

$verifiedSummary='Westy completed troubleshooting. A successful agent job and fresh monitoring confirm the original alert recovered.';
$timeoutSummary='Westy finished its report, but fresh monitoring did not verify recovery within 30 minutes. A technician must review the session.';
foreach ([['mem','done'],['mem','error'],['cpu','done'],['cpu','error']] as [$rule,$state]) {
    [$q,$sid,$w]=$newCase($rule);
    $job=$completedProbe($sid,11);
    check(westy_diag_session_close($p,1,$sid,$state,'Read-only observation.'),'ordinary '.$rule.' '.$state.' session closed');
    $monitor($rule,10); $receive();
    $p->exec("UPDATE agents SET rustdesk_id='12345678' WHERE tenant_id=1 AND id=3");
    try {
        westy_queue_tick($p);
        if ($state==='done') {
            $proof=westy_workflow_evidence($p,$w);
            $sent=$actions('resolve')[0]??[];
            check(count($actions('resolve'))===1 && ($sent['summary']??null)===$verifiedSummary
                && $proof!==null && $sent['job_id']===$job && $sent['verification_method']==='agent_job_and_alert_recovery'
                && $sent['job_completed_at']===$proof['job_completed_at'] && $sent['alert_resolved_at']===$proof['alert_resolved_at']
                && $sent['evidence_sha256']===$proof['evidence_sha256']
                && !$actions('escalate') && queue_item($q)['status']==='verified','RustDesk preserves the ordinary job-backed resolve for '.$rule);
        } else {
            check(count($actions('escalate'))===1 && $actions('escalate')[0]['summary']===WESTY_WORKFLOW_CLEARED_SUMMARY
                && !$actions('resolve') && queue_item($q)['status']==='needs_human','RustDesk preserves the ordinary error summary for '.$rule);
        }
        check(!$actions('close_self_recovered') && $audit($w,'queued')===0,'RustDesk vetoes the self-recovered close for ordinary '.$rule.' '.$state);
    } finally { $p->exec("UPDATE agents SET rustdesk_id='' WHERE tenant_id=1 AND id=3"); }
}

// An ordinary session can lose its proof after enqueue but before the sender sees the event.
[$q,$sid,$w]=$closed(); $monitor('mem',31); $receive();
check(westy_self_recovery_step($p,westy_diag_session_get($p,1,$sid),$w)==='queued','freeze an unsent close for the ordinary session');
$p->exec("UPDATE agents SET rustdesk_version='1.4' WHERE tenant_id=1 AND id=3");
try {
    $unsentPayload=westy_workflow_for_session($p,$sid)['pending_payload'];
    $p->beginTransaction();
    try {
        $unsentWorkflow=westy_workflow_deliver($p,$sid);
        check($unsentWorkflow['pending_payload']===null && $audit($w,'discarded')===1,'the discard clears and audits the same pending close');
    } finally { $p->rollBack(); }
    check(westy_workflow_for_session($p,$sid)['pending_payload']===$unsentPayload && $audit($w,'discarded')===0,
        'rolling back the discard restores its frozen bytes and removes its audit row');
    westy_queue_tick($p);
    check(!$actions('close_self_recovered') && !$actions('resolve') && count($actions('escalate'))===1
        && $actions('escalate')[0]['summary']===$timeoutSummary && queue_item($q)['status']==='needs_human',
        'an unsent close with lost proof resumes the ordinary 30-minute handoff on the same tick');
    check($audit($w,'queued')===1 && $audit($w,'discarded')===1,'one queued close has one unsent discard');
} finally { $p->exec("UPDATE agents SET rustdesk_version='' WHERE tenant_id=1 AND id=3"); }

[$q,$sid,$w]=$closed('cpu'); $monitor('cpu',31); $receive();
$unsentCpuSession=westy_diag_session_get($p,1,$sid);
check(westy_self_recovery_step($p,$unsentCpuSession,$w)==='queued','freeze an ordinary close before the audit becomes unavailable');
$p->exec('RENAME TABLE audit_log TO sr_missing_ledger');
try {
    $unsentCpuWorkflow=westy_workflow_reconcile($p,$unsentCpuSession);
    check($unsentCpuWorkflow['remote_state']==='needs_human' && count($actions('escalate'))===1 && $actions('escalate')[0]['summary']===$timeoutSummary
        && !$actions('resolve') && !$actions('close_self_recovered'),'a missing discard audit preserves the ordinary CPU handoff');
} finally { $p->exec('RENAME TABLE sr_missing_ledger TO audit_log'); }

foreach (['working','closed_self_recovered'] as $ticketState) {
    [$q,$sid,$w]=$closed(); $monitor('mem',31); $receive('handoff_http_500');
    westy_queue_tick($p);
    check(count($actions('close_self_recovered'))===1 && (int)westy_workflow_for_session($p,$sid)['attempts']===1,
        'ordinary close awaiting its receipt');
    $p->exec("UPDATE agents SET rustdesk_id='12345678' WHERE tenant_id=1 AND id=3");
    try {
        $p->prepare('UPDATE westy_alert_workflows SET next_attempt_at=NULL WHERE tenant_id=1 AND id=?')->execute([$w['id']]);
        $remote=$ticketState; $receive();
        westy_queue_tick($p); westy_queue_tick($p);
        check(($requests[0]['action']??null)==='status' && !$actions('close_self_recovered') && !$actions('resolve'),
            'lost proof checks ownership before any ordinary disposition: '.$ticketState);
        check($audit($w,'discarded')===0,'a previously sent close is never recorded as unsent: '.$ticketState);
        if ($ticketState==='working') {
            check(count($actions('escalate'))===1 && $actions('escalate')[0]['summary']===$timeoutSummary
                && queue_item($q)['status']==='needs_human','an unaccepted close resumes the ordinary handoff');
        } else {
            check(!$actions('escalate') && queue_item($q)['reason']==='self_recovered','an already accepted close stays closed');
        }
    } finally { $p->exec("UPDATE agents SET rustdesk_id='' WHERE tenant_id=1 AND id=3"); }
}

// A changed fact between preview and the locked close must leave all three ledgers untouched.
[$q,$sid,$w]=$closed(); $monitor('mem',31);
$s=westy_diag_session_get($p,1,$sid);
$preview=westy_self_recovery_facts($p,$w,time());
$hash=westy_self_recovery_proof($preview,30)['evidence_sha256'];
$blocked=[
    'outside delivery'=>[null,[]],
    'other automation'=>['INSERT INTO automation_runs(automation_id,alert_id,agent_id) VALUES(1,100,3)',[]],
    'denied probe'=>["UPDATE westy_diag_probes SET decision='denied' WHERE session_id=?",[$sid]],
    'picked mutating probe without a C0 receipt'=>["UPDATE westy_diag_probes SET class='mutating' WHERE session_id=?",[$sid]],
    'UNKNOWN'=>["INSERT INTO audit_log(tenant_id,agent_id,action,detail) VALUES(1,3,'westy_session_closed',?)",['session='.$sid.' cause=escalation:execution_unknown']],
    'Stop'=>["INSERT INTO audit_log(tenant_id,agent_id,action,detail) VALUES(1,3,'assistant_diag_abort',?)",['session='.$sid.' cancelled_pending=1']],
    'manual resolve'=>["INSERT INTO audit_log(tenant_id,user_id,agent_id,action,detail) VALUES(1,1,NULL,'alert_resolve','alert#100')",[]],
    'acknowledged'=>['UPDATE alerts SET acked_by=1 WHERE id=100 AND agent_id=3',[]],
    'rule changed'=>["UPDATE westy_alert_queue_items SET rule_sha256=? WHERE tenant_id=1 AND session_id=?",[str_repeat('a',64),$sid]],
    'missing rule snapshot'=>['UPDATE westy_alert_queue_items SET rule_sha256=NULL WHERE tenant_id=1 AND session_id=?',[$sid]],
    'new sample'=>['UPDATE agent_metric_samples SET sampled_at=sampled_at-INTERVAL 1 SECOND WHERE agent_id=3',[]],
];
foreach ($blocked as $name=>[$sql,$params]) {
    $p->beginTransaction();
    try {
        if ($name==='outside delivery') sr_history_job($p,'powershell',45*60);
        else $p->prepare($sql)->execute($params);
        check(!westy_self_recovery_close($p,$s,$w,$hash) && $audit($w,'queued')===0
            && westy_workflow_for_session($p,$sid)['pending_payload']===null
            && !in_array('close:self_recovered',array_column(westy_case_log_rows($p,$w['id']),'step_key'),true),'locked proof rejects '.$name);
    } finally { $p->rollBack(); }
}
$p->beginTransaction();
try {
    foreach (['message','rustdesk_refresh','patch_scan'] as $type) sr_history_job($p,$type,45*60);
    $p->exec("INSERT INTO audit_log(tenant_id,agent_id,action,detail) VALUES(2,NULL,'alert_resolve','alert#100')");
    check(westy_self_recovery_close($p,$s,$w,$hash),'passive jobs and another tenant’s audit cannot block proof');
} finally { $p->rollBack(); }
tenant_unbind(); tenant_bind(2);
try {
    check(westy_self_recovery_facts($p,$w,time())===null && !westy_self_recovery_close($p,$s,$w,$hash),'foreign tenant cannot read or close a case');
    check(westy_self_recovery_facts($p,array_replace($w,['tenant_id'=>2]),time())===null,'spoofing the workflow tenant cannot bind its session or alert');
} finally { tenant_unbind(); tenant_bind(1); }
$p->beginTransaction();
try {
    $foreignId=westy_workflow_uuid();
    $foreignCustomer=westy_workflow_uuid();
    $p->prepare('INSERT INTO clients(id,tenant_id,suite_customer_id) VALUES(700,2,?)')->execute([$foreignCustomer]);
    $p->exec('UPDATE agents SET client_id=700 WHERE id=2 AND tenant_id=2');
    $p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,status,opened_at,resolved_at)
        VALUES(500,2,'mem','mem','resolved',UTC_TIMESTAMP()-INTERVAL 90 MINUTE,UTC_TIMESTAMP()-INTERVAL 31 MINUTE)");
    $p->prepare("INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,status,workflow_key,closed_at)
        VALUES(2,3,2,'done',?,UTC_TIMESTAMP())")->execute([$foreignId]);
    $foreignSid=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state)
        VALUES(?,2,500,2,?,'other',?,'working')")->execute([$foreignId,$foreignSid,$foreignCustomer]);
    $foreignW=array_replace($w,['tenant_id'=>2,'id'=>$foreignId,'session_id'=>$foreignSid,'alert_id'=>500,'agent_id'=>2,'customer_id'=>$foreignCustomer]);
    check(westy_self_recovery_facts($p,$foreignW,time())===null && !westy_self_recovery_close($p,$s,$foreignW,$hash),'another tenant’s actual workflow cannot be used');
    foreach (['id','session_id','alert_id','agent_id'] as $field)
        check(westy_self_recovery_facts($p,array_replace($w,[$field=>$foreignW[$field]]),time())===null,'cross-tenant '.$field.' cannot complete local facts');
    $p->exec('UPDATE agent_metric_samples SET agent_id=2 WHERE agent_id=3');
    $f=westy_self_recovery_facts($p,$w,time());
    check((int)$f['sample_count']===0 && !westy_self_recovery_close($p,$s,$w,$hash),'another tenant’s samples cannot prove recovery');
} finally { $p->rollBack(); }
check($audit($w,'queued')===0,'foreign calls write no audit rows');
$p->exec("CREATE TRIGGER sr_fail_close_audit BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
    IF NEW.action='westy_self_recovery' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit outage'; END IF; END");
try {
    check(denied(static fn()=>westy_self_recovery_close($p,$s,$w,$hash)),'audit failure aborts close');
    check($audit($w,'queued')===0 && westy_workflow_for_session($p,$sid)['pending_payload']===null
        && !in_array('close:self_recovered',array_column(westy_case_log_rows($p,$w['id']),'step_key'),true),'audit failure rolls back finding and frozen event');
} finally { $p->exec('DROP TRIGGER sr_fail_close_audit'); }
$p->beginTransaction();
try {
    $prior=westy_diag_session_create($p,1,1,3,'Earlier diagnostic in this continuing case','auto');
    $p->prepare('UPDATE westy_diag_sessions SET workflow_key=? WHERE tenant_id=1 AND id=?')->execute([$w['id'],$prior]);
    check(!westy_self_recovery_close($p,$s,$w,$hash),'an additional active session prevents a close');
    westy_diag_session_close($p,1,$prior,'error',null,'escalation:ai_hold');
    check(!westy_self_recovery_close($p,$s,$w,$hash),'an earlier session ended by policy prevents a close');
} finally { $p->rollBack(); }

[$q,$sid,$w]=$closed(); $monitor('mem',31); $receive('close_self_recovered_refused');
westy_queue_tick($p);
$pending=json_decode(westy_workflow_for_session($p,$sid)['pending_payload'],true,32,JSON_THROW_ON_ERROR);
check($pending['action']==='escalate' && $pending['summary']===WESTY_WORKFLOW_CLEARED_SUMMARY."\nRead-only observation.",'mapped refusal atomically replaces the close');
westy_queue_tick($p); westy_queue_tick($p);
check(queue_item($q)['status']==='needs_human' && count($actions('close_self_recovered'))===1 && count($actions('escalate'))===1
    && $audit($w,'refused')===1,'one refused close and one technician handoff');
// The HTTP suite exercises the exact 409 version conflict that triggers these ownership reads.
[$q,$sid,$w]=$closed(); $monitor('mem',31); $receive('close_self_recovered_stale');
westy_queue_tick($p);
check($audit($w,'stale')===1 && westy_workflow_for_session($p,$sid)['pending_payload']===null && !$actions('escalate'),'stale clears only the frozen event');
$remote='human_owned'; $requests=[]; westy_queue_tick($p);
check(array_column($requests,'action')===['status'] && queue_item($q)['status']==='needs_human','next tick observes takeover');
[$q,$sid,$w]=$closed(); $monitor('mem',31); $receive('close_self_recovered_stale');
for ($n=0;$n<3;$n++) westy_queue_tick($p);
check(count($actions('close_self_recovered'))===2 && $audit($w,'queued')===2 && $audit($w,'handoff_cleared')===1
    && count($actions('escalate'))===1,'two version conflicts hand off once on the third decision');
foreach (['handoff_http_0','handoff_http_200','handoff_http_408','handoff_http_429','handoff_http_500'] as $outage) {
    [$q,$sid,$w]=$closed(); $monitor('mem',31); $receive($outage);
    westy_queue_tick($p); $first=westy_workflow_for_session($p,$sid)['pending_payload'];
    $p->prepare('UPDATE westy_alert_workflows SET next_attempt_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND id=?')->execute([$w['id']]);
    westy_queue_tick($p);
    $events=$actions('close_self_recovered');
    check(count($events)===2 && $events[0]===$events[1] && $first===westy_workflow_for_session($p,$sid)['pending_payload']
        && !$actions('escalate') && $audit($w,'queued')===1,'retries frozen bytes for '.$outage);
}

[$q,$sid,$w]=$closed(); $monitor('mem',50);
// Historical findings count only for the same rule and device, inside this week.
for ($n=1;$n<=3;$n++) {
    $id=400+$n;
    $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,status,opened_at)
        VALUES(?,3,'mem','mem','open',UTC_TIMESTAMP()-INTERVAL 3 DAY)")->execute([$id]);
    $oldSid=westy_diag_session_create($p,1,1,3,'Previous memory alert','auto');
    $prior=westy_workflow_attach($p,$oldSid,westy_workflow_alert($p,$id));
    $p->prepare("UPDATE westy_alert_workflows SET remote_state='closed_self_recovered',remote_version=2,pending_payload=NULL WHERE tenant_id=1 AND id=?")->execute([$prior['id']]);
    $p->prepare("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 2 DAY WHERE agent_id=3 AND id=?")->execute([$id]);
    westy_diag_session_close($p,1,$oldSid,'done','Historical observation.');
    check(westy_case_log_step($p,$prior['id'],'close:self_recovered','finding','Cleared on its own.',
        ['system'=>true,'evidence_sha256'=>hash('sha256','prior '.$id)])!==null,'seed verified historical finding');
}
$receive(); westy_queue_tick($p);
check(count($actions('escalate'))===1 && str_starts_with($actions('escalate')[0]['summary'],WESTY_WORKFLOW_RECURRING_SUMMARY)
    && in_array('escalation:self_recovered_repeated',array_column(westy_case_log_rows($p,$w['id']),'cause_code'),true)
    && $audit($w,'handoff_recurring')===1,'repeat limit gives one distinct weekly handoff');
// Keep the fourth case's job and handoff. Open the fifth alert after the fourth alert cleared.
$previousAlert=westy_workflow_alert($p,(int)$w['alert_id']);
$p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,threshold,status,opened_at)
    VALUES(500,3,'mem','mem',90,'open',TIMESTAMPADD(MINUTE,5,?))")->execute([$previousAlert['resolved_at']]);
$nextAlert=westy_workflow_alert($p,500);
$nextSid=westy_diag_session_create($p,1,1,3,'Next memory alert','auto');
$next=westy_workflow_attach($p,$nextSid,$nextAlert);
$p->prepare('UPDATE westy_diag_sessions SET created_at=? WHERE tenant_id=1 AND id=?')->execute([$nextAlert['opened_at'],$nextSid]);
$p->prepare("UPDATE westy_alert_workflows SET remote_state='working',remote_version=1,pending_payload=NULL,created_at=? WHERE id=? AND tenant_id=1")
    ->execute([$nextAlert['opened_at'],$next['id']]);
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 31 MINUTE WHERE id=500 AND agent_id=3");
westy_diag_session_close($p,1,$nextSid,'done','Next observation.');
$p->beginTransaction();
try {
    $p->exec('UPDATE alerts SET opened_at=UTC_TIMESTAMP()-INTERVAL 70 MINUTE WHERE id=500 AND agent_id=3');
    $overlap=westy_self_recovery_facts($p,$next,time());
    check(($overlap['foreign_job']??false) && westy_self_recovery_decide($overlap,westy_self_recovery_policy(),time())['decision']==='none',
        'the prior case probe blocks the close when the alert windows overlap');
} finally { $p->rollBack(); }
$facts=westy_self_recovery_facts($p,$next,time());
check(($facts['foreign_job']??null)===false && (int)($facts['previous_closes']??0)===3 && (int)($facts['recurring_handoff']??0)===1,
    'the independent fifth case sees three accepted closes and one weekly handoff');
$receive(); $remote='working'; $settled=westy_workflow_reconcile($p,westy_diag_session_get($p,1,$nextSid));
check(count($actions('close_self_recovered'))===1 && !$actions('escalate'),'a weekly recurring handoff already exists');
check($settled['remote_state']==='closed_self_recovered' && $settled['pending_payload']===null && $audit($next,'queued')===1,
    'the fifth case records the accepted close receipt');

[$q,$sid,$w]=$newCase(); $monitor('mem',10); $receive();
westy_queue_tick($p);
$s=westy_diag_session_get($p,1,$sid);
check($s['status']==='done' && $s['report']==='The alert cleared while Westy was checking this computer.'
    && !$actions('close_self_recovered') && !$actions('escalate'),'release on the next tick without queuing a ticket close');
$stmt=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=1 AND agent_id=3 AND action='westy_session_closed' AND detail=?");
$stmt->execute(['session='.$sid.' cause=closed:alert_cleared']);
check((int)$stmt->fetchColumn()===1,'one release audit');
westy_queue_tick($p); check(!$actions('close_self_recovered'),'released case waits for monitoring');
$resolve(30); westy_queue_tick($p);
check(queue_item($q)['reason']==='self_recovered' && ($actions('close_self_recovered')[0]['summary']??null)===
    'The alert cleared on its own. Westy changed nothing. Monitoring has stayed clear for 30 minutes.',
    'released case without a finished probe closes on monitoring alone');
[$q,$sid,$w]=$newCase(); $monitor('mem',31); $receive();
$job=sr_history_job($p,'powershell',45*60);
mp_active_tenant_write($p,1,static fn()=>ai_staff_action($p,ai_staff_member($p,'l1_tech'),'delivered','execution',
    ['action_class'=>'C1','agent_id'=>3,'session_id'=>$sid,'job_id'=>$job]));
westy_queue_tick($p);
check(westy_diag_session_get($p,1,$sid)['status']==='done' && !$actions('escalate'),'release settles the diagnostic even after a delivered change');
westy_queue_tick($p);
check(!$actions('resolve') && !$actions('close_self_recovered') && $audit($w,'queued')===0
    && count($actions('escalate'))===1 && queue_item($q)['status']==='needs_human',
    'released session with a delivered change hands off immediately');

foreach (['manual resolve','acknowledged','foreign job','Stop','pause','switch off','RustDesk','release audit missing'] as $intervention) {
    [$q,$sid,$w]=$newCase();
    $job=$completedProbe($sid,11,$intervention==='manual resolve');
    $monitor('mem',10); $receive();
    if ($intervention==='manual resolve') $p->exec("INSERT INTO audit_log(tenant_id,user_id,agent_id,action,detail) VALUES(1,1,NULL,'alert_resolve','alert#100')");
    if ($intervention==='acknowledged' || $intervention==='release audit missing') $p->exec('UPDATE alerts SET acked_by=1 WHERE id=100 AND agent_id=3');
    if ($intervention==='foreign job') sr_history_job($p,'powershell',12*60);
    if ($intervention==='RustDesk') $p->exec("UPDATE agents SET rustdesk_id='12345678' WHERE tenant_id=1 AND id=3");
    westy_queue_tick($p);
    $stmt->execute(['session='.$sid.' cause=closed:alert_cleared']);
    check((int)$stmt->fetchColumn()===1 && westy_workflow_evidence($p,$w)!==null,
        'release with a zero-exit probe and otherwise billable evidence: '.$intervention);
    if ($intervention==='Stop' || $intervention==='pause') westy_queue_control($p,$q['id'],1,'admin',strtolower($intervention));
    if ($intervention==='switch off') $GLOBALS['CONFIG']['westy_workflow']['self_recovered']=['enabled'=>false];
    if ($intervention==='release audit missing') $p->prepare("DELETE FROM audit_log WHERE tenant_id=1 AND agent_id=3 AND action='westy_session_closed' AND detail=?")
        ->execute(['session='.$sid.' cause=closed:alert_cleared']);
    westy_queue_tick($p); westy_queue_tick($p);
    check(queue_item($q)['status']==='needs_human' && westy_workflow_for_session($p,$sid)['remote_state']==='needs_human'
        && count($actions('escalate'))===1 && !$actions('resolve') && !$actions('close_self_recovered') && $audit($w,'queued')===0,
        'released diagnostic hands off without either close request: '.$intervention);
    if ($intervention==='manual resolve') {
        check($actions('escalate')[0]['summary']===WESTY_SELF_RECOVERY_REVIEW_SUMMARY
            ."\nThe alert cleared while Westy was checking this computer.\nStage diagnose, job ".$job.": done; exit 0. Memory use was 45 percent.",
            'released review includes the saved report and the completed probe finding');
    }
    if ($intervention==='RustDesk') $p->exec("UPDATE agents SET rustdesk_id='' WHERE tenant_id=1 AND id=3");
}

// A release can already have an outbox row when the worker starts. Exercise both
// a legacy resolve from an earlier worker and a proved close whose first reply was lost.
foreach (['legacy resolve','Stop during retry'] as $pendingCase) {
    [$q,$sid,$w]=$newCase(); $job=$completedProbe($sid,11,$pendingCase==='legacy resolve'); $monitor('mem',10); $receive();
    westy_queue_tick($p);
    if ($pendingCase==='legacy resolve') {
        $w=westy_workflow_for_session($p,$sid);
        check(westy_workflow_enqueue($p,$w,'resolve','Previous worker',westy_workflow_evidence($p,$w)),'seed pending legacy resolve');
    } else {
        $resolve(31); $receive('handoff_http_500'); westy_queue_tick($p);
        check(count($actions('close_self_recovered'))===1 && (int)westy_workflow_for_session($p,$sid)['attempts']===1,'freeze the first close attempt');
        westy_queue_control($p,$q['id'],1,'admin','stop');
        $p->prepare('UPDATE westy_alert_workflows SET next_attempt_at=NULL WHERE tenant_id=1 AND id=?')->execute([$w['id']]);
    }
    $receive();
    $frozen=westy_workflow_for_session($p,$sid);
    $pollSends=[];
    $pollProof=null;
    $poll=static function(string $body) use (&$pollSends):array { $pollSends[]=$body; return ['ok'=>false,'error'=>'handoff_http_0']; };
    check(!westy_workflow_verify_agent($p,$frozen,$poll,$pollProof) && $pollProof===null && !$pollSends
        && westy_workflow_for_session($p,$sid)['pending_payload']===$frozen['pending_payload'],
        'an opportunistic endpoint poll leaves the close for locked reconciliation: '.$pendingCase);
    for ($tick=0;$tick<4;$tick++) westy_queue_tick($p);
    check(queue_item($q)['status']==='needs_human' && count($actions('escalate'))===1
        && !$actions('resolve') && !$actions('close_self_recovered'),'pending event respects release disposition: '.$pendingCase);
    if ($pendingCase==='legacy resolve') {
        check($actions('escalate')[0]['summary']===WESTY_SELF_RECOVERY_REVIEW_SUMMARY
            ."\nThe alert cleared while Westy was checking this computer.\nStage diagnose, job ".$job.": done; exit 0. Memory use was 45 percent.",
            'review that replaces a pending resolve includes the same saved report and finding');
    }
}

[$q,$sid,$w]=$newCase(); $monitor('mem',10);
$s=westy_diag_session_get($p,1,$sid);
$p->exec("CREATE TRIGGER sr_fail_release_audit BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
    IF NEW.action='westy_session_closed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic release audit outage'; END IF; END");
try {
    check(denied(static fn()=>westy_self_recovery_release($p,$s,$w)),'release requires its strict close audit');
    check(westy_diag_session_get($p,1,$sid)['status']==='active' && !westy_self_recovery_was_released($p,$w),
        'failed release rolls back the session and its case-log decision together');
} finally { $p->exec('DROP TRIGGER sr_fail_release_audit'); }

// Each insert is an independent receipt. It must suffice even when none of the other
// remote-work ledgers has a matching row (for example, after pairing cleanup).
$remoteReceipt=static function(string $source,int $tenant=1,int $agent=3,int $age=40) use ($p):void {
    $at=gmdate('Y-m-d H:i:s',time()-$age*60);
    $id=bin2hex(random_bytes(16));
    if (in_array($source,['portal shell','Companion shell','portal terminal','Companion terminal'],true)) {
        $p->prepare("INSERT INTO endpoint_shell_actions
            (action_id,tenant_id,client_id,agent_id,session_id,subject,actor_scope_json,conversation_id,run_id,origin_channel,
             request_key,request_hash,script_sha256,mode,effect,state,terminal_json,created_at,expires_at,finished_at)
            VALUES(?,?,1,?,?,'test',JSON_OBJECT(),?,?,?, ?,REPEAT('a',64),REPEAT('b',64),'inspect','test','completed',?,?,?,?)")
            ->execute([$id,$tenant,$agent,$id,$id,$id,str_starts_with($source,'portal')?'portal':'companion',$id,
                str_ends_with($source,'terminal')?'{}':null,$at,$at,$at]);
    } elseif ($source==='paired desktop') {
        $p->prepare("INSERT INTO desktop_interactive_sessions
            (session_id,tenant_id,client_id,agent_id,native_capability_hash,windows_sid,logon_sid,windows_session,state,
             actor_scope_json,last_native_at,created_at,expires_at)
            VALUES(?,?,1,?,?,'test','test',1,'paired',JSON_OBJECT(),?,?,UTC_TIMESTAMP())")
            ->execute([$id,$tenant,$agent,hash('sha256',$id),$at,$at]);
    } elseif ($source==='desktop session') {
        $p->prepare("INSERT INTO desktop_interactive_sessions
            (session_id,tenant_id,client_id,agent_id,native_capability_hash,windows_sid,logon_sid,windows_session,state,task_id,
             origin_channel,last_native_at,created_at,task_expires_at,expires_at)
            VALUES(?,?,1,?,?,'test','test',1,'active',?,'portal',?, ?,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
            ->execute([$id,$tenant,$agent,hash('sha256',$id),$id,$at,$at]);
    } elseif ($source==='desktop action') {
        $p->prepare("INSERT INTO desktop_interactive_actions
            (action_id,session_id,tenant_id,client_id,agent_id,task_id,subject,conversation_id,origin_channel,request_key,
             request_hash,state,action_json,created_at,expires_at,finished_at)
            VALUES(?,?,?,1,?,?,'test',?,'companion',?,REPEAT('a',64),'executed',JSON_OBJECT(),?,?,?)")
            ->execute([$id,$id,$tenant,$agent,$id,$id,$id,$at,$at,$at]);
    } elseif (in_array($source,['paired','connection_authorized'],true)) {
        $p->prepare("INSERT INTO desktop_interactive_events
            (tenant_id,client_id,agent_id,session_id,event,details_json,created_at)
            VALUES(?,1,?,?,?,JSON_OBJECT('expires_at',CAST(? AS UNSIGNED)),?)")
            ->execute([$tenant,$agent,$id,$source,time()-45*60,$at]);
    } elseif (in_array($source,['action_result','terminal_input_queued','authorized_task_started'],true)) {
        $p->prepare("INSERT INTO desktop_interactive_events
            (tenant_id,client_id,agent_id,session_id,task_id,origin_channel,event,details_json,created_at)
            VALUES(?,1,?,?,?,'companion',?,JSON_OBJECT(),?)")->execute([$tenant,$agent,$id,$id,$source,$at]);
    } else {
        $p->prepare("INSERT INTO audit_log(tenant_id,user_id,agent_id,action,detail,created_at) VALUES(?,1,?,?,'sr fixture',?)")
            ->execute([$tenant,$agent,$source,$at]);
    }
};
foreach (['portal shell','Companion shell','portal terminal','Companion terminal','desktop session','paired desktop','desktop action',
    'paired','connection_authorized','action_result','terminal_input_queued','authorized_task_started','terminal_run','terminal_open','terminal_opened',
    'terminal_close','terminal_close_unconfirmed','remote_open','remote_test_launch','remote_verification_receipt','direct RustDesk','no RustDesk report'] as $source) {
    [$q,$sid,$w]=$closed(); $monitor('mem',31); $receive();
    if ($source==='direct RustDesk') $p->exec("UPDATE agents SET rustdesk_id='12345678' WHERE tenant_id=1 AND id=3");
    elseif ($source==='no RustDesk report') $p->exec('UPDATE agents SET rustdesk_status_json=NULL WHERE tenant_id=1 AND id=3');
    else $remoteReceipt($source,1,3,match ($source) {
        'desktop session','paired desktop','terminal_open','remote_open'=>100, 'paired'=>110,
        'connection_authorized'=>200, 'authorized_task_started'=>95, default=>40,
    });
    $f=westy_self_recovery_facts($p,$w,time());
    check(westy_self_recovery_decide($f,westy_self_recovery_policy(),time())['decision']==='none','remote evidence excludes '.$source);
    westy_queue_tick($p);
    check(count($actions('escalate'))===1 && $actions('escalate')[0]['summary']===$timeoutSummary && !$actions('resolve') && !$actions('close_self_recovered')
        && $audit($w,'queued')===0 && queue_item($q)['status']==='needs_human','no close queued or sent for '.$source);
    if ($source==='direct RustDesk') $p->exec("UPDATE agents SET rustdesk_id='' WHERE tenant_id=1 AND id=3");
}
[$q,$sid,$w]=$closed(); $monitor('mem',31); $receive();
$remoteReceipt('portal shell',2,3);
$remoteReceipt('desktop session',1,1);
$remoteReceipt('desktop action',1,3,120);
$remoteReceipt('terminal_open',1,3,300);
$remoteReceipt('remote_open',1,3,10);
westy_queue_tick($p);
check(count($actions('close_self_recovered'))===1 && !$actions('escalate'),'other tenants, computers and nonoverlapping activity do not veto proof');

foreach (['case probe','case terminal input','case input receipt','other session','orphan terminal event'] as $origin) {
    [$q,$sid,$w]=$closed(); $monitor('mem',31); $receive();
    $probe=tenant_query($p,'SELECT p.job_id FROM westy_diag_probes p JOIN westy_diag_sessions s ON s.id=p.session_id
        WHERE s.tenant_id=? AND s.id=?',[1,$sid])->fetchColumn();
    $id=bin2hex(random_bytes(16));
    if ($origin!=='orphan terminal event') {
        $p->prepare("INSERT INTO endpoint_shell_actions
            (action_id,tenant_id,client_id,agent_id,session_id,subject,actor_scope_json,conversation_id,run_id,origin_channel,
             request_key,request_hash,script_sha256,mode,effect,state,created_at,expires_at,finished_at,
             job_id,execution_generation,staff_session_id,staff_user_id)
            VALUES(?,1,1,3,?,'test',JSON_OBJECT(),?,?,'alert',?,REPEAT('a',64),REPEAT('b',64),'inspect','test','completed',
                UTC_TIMESTAMP()-INTERVAL 55 MINUTE,UTC_TIMESTAMP()-INTERVAL 50 MINUTE,UTC_TIMESTAMP()-INTERVAL 55 MINUTE,?,1,?,1)")
            ->execute([$id,$id,$id,$id,$id,$probe,$origin==='other session'?$sid+1:$sid]);
        if ($origin==='case terminal input')
            $p->prepare("UPDATE endpoint_shell_actions SET terminal_control_json=JSON_OBJECT('sequence',1) WHERE tenant_id=1 AND action_id=?")->execute([$id]);
    }
    $p->prepare("INSERT INTO desktop_interactive_events
        (tenant_id,client_id,agent_id,session_id,action_id,origin_channel,event,details_json,created_at)
        VALUES(1,1,3,?,?,'alert',?,JSON_OBJECT(),UTC_TIMESTAMP()-INTERVAL 55 MINUTE)")
        ->execute([$id,$id,$origin==='case input receipt'?'terminal_input_queued':'terminal_result']);
    westy_queue_tick($p);
    check(count($actions('close_self_recovered'))===($origin==='case probe'?1:0)
        && count($actions('escalate'))===($origin==='case probe'?0:1) && !$actions('resolve'),
        'only the exact case-owned native probe is exempt: '.$origin);
}

foreach (['endpoint_shell_actions','desktop_interactive_sessions','desktop_interactive_actions','desktop_interactive_events','audit_log','jobs','automation_runs',
    'agent_metric_samples','agent_metric_rollup'] as $missing) {
    $rule=$missing==='agent_metric_rollup'?'baseline:cpu':'mem';
    [$q,$sid,$w]=$newCase($rule); $completedProbe($sid,11,$missing==='jobs'); $monitor($rule,10); $receive();
    westy_queue_tick($p);
    check(westy_self_recovery_was_released($p,$w),'released before removing '.$missing);
    $p->exec('RENAME TABLE '.$missing.' TO sr_missing_ledger');
    try {
        $f=westy_self_recovery_facts($p,$w,time());
        check(westy_self_recovery_decide($f,westy_self_recovery_policy(),time())['decision']==='none','missing evidence: '.$missing);
        westy_workflow_reconcile($p,westy_diag_session_get($p,1,$sid));
        check(westy_workflow_for_session($p,$sid)['remote_state']==='needs_human' && !$actions('resolve')
            && !$actions('close_self_recovered') && count($actions('escalate'))===1
            && str_starts_with($actions('escalate')[0]['summary'],WESTY_SELF_RECOVERY_REVIEW_SUMMARY),'missing '.$missing.' hands off the released diagnostic');
        if ($missing==='jobs') check($actions('escalate')[0]['summary']===WESTY_SELF_RECOVERY_REVIEW_SUMMARY
            ."\nThe alert cleared while Westy was checking this computer.",'review keeps the saved report when the stage result is unavailable');
    } finally { $p->exec('RENAME TABLE sr_missing_ledger TO '.$missing); }
    check($audit($w,'queued')===0,'no close was queued with missing '.$missing);
}
foreach (['mem','cpu'] as $rule) {
    foreach (['desktop_interactive_actions','audit_log','agent_metric_samples'] as $missing) {
        [$q,$sid,$w]=$newCase($rule); $completedProbe($sid,11); $monitor($rule,10); $receive();
        // Ordinary narrative can use the same words as a release. Only the system decision identifies it.
        check(westy_diag_session_close($p,1,$sid,'done','The alert cleared while Westy was checking this computer.'),'ordinary '.$rule.' close before removing '.$missing);
        $p->exec('RENAME TABLE '.$missing.' TO sr_missing_ledger');
        try {
            $result=westy_workflow_reconcile($p,westy_diag_session_get($p,1,$sid));
            check($result['remote_state']==='resolved' && count($actions('resolve'))===1 && $actions('resolve')[0]['summary']===$verifiedSummary
                && !$actions('escalate') && !$actions('close_self_recovered'),'missing '.$missing.' preserves ordinary verified recovery for '.$rule);
        } finally { $p->exec('RENAME TABLE sr_missing_ledger TO '.$missing); }
        check($audit($w,'queued')===0,'no self-recovered close was queued for the ordinary '.$rule.' session missing '.$missing);
    }
}
// An earlier worker recorded the release in the audit log only.
[$q,$sid,$w]=$newCase(); $completedProbe($sid,11); $monitor('mem',10); $receive();
check(westy_diag_session_close($p,1,$sid,'done',WESTY_SELF_RECOVERY_RELEASE_REPORT,'closed:alert_cleared'),'seed an audit-only release');
$p->exec('RENAME TABLE audit_log TO sr_missing_ledger');
try {
    $result=westy_workflow_reconcile($p,westy_diag_session_get($p,1,$sid));
    check($result['remote_state']==='needs_human' && count($actions('escalate'))===1 && !$actions('resolve') && !$actions('close_self_recovered'),
        'an audit-only release cannot become a verified repair during an audit outage');
} finally { $p->exec('RENAME TABLE sr_missing_ledger TO audit_log'); }
foreach (['approval','pending_probe','running','observing','other_rule','disabled'] as $blocker) {
    $rule=$blocker==='other_rule'?'disk_pct:C:':'mem';
    [$q,$sid,$w]=$newCase($rule);
    if ($blocker==='approval') {
        queue_probe($q,'synthetic candidate');
        $p->prepare("UPDATE westy_diag_probes SET decision='denied' WHERE session_id=?")->execute([$sid]);
        westy_diag_session_set_open($p,1,$sid,'active');
    }
    if ($blocker==='pending_probe') westy_diag_probe_add($p,$sid,1,'Reading','Reading','synthetic probe','read_only','pending');
    if ($blocker==='running') {
        $probe=westy_diag_probe_add($p,$sid,1,'Reading','Reading','synthetic probe','read_only','auto');
        $job=sr_history_job($p,'powershell',60,'synthetic probe','running');
        $p->prepare('UPDATE westy_diag_probes SET job_id=? WHERE session_id=? AND id=?')->execute([$job,$sid,$probe['id']]);
    }
    if ($blocker==='observing') {
        $p->exec('INSERT INTO automation_runs(automation_id,alert_id,agent_id) VALUES(1,100,3)');
        $p->prepare("INSERT INTO westy_repair_attempts(workflow_id,tenant_id,automation_run_id,script_sha256,state)
            VALUES(?,1,?,?,'observing')")->execute([$w['id'],(int)$p->lastInsertId(),str_repeat('b',64)]);
    }
    if ($blocker==='disabled') $GLOBALS['CONFIG']['westy_workflow']['self_recovered']=['enabled'=>false];
    $resolve(10); $s=westy_diag_session_get($p,1,$sid);
    check(!westy_self_recovery_release($p,$s,$w) && westy_diag_session_get($p,1,$sid)['status']===$s['status'],'release blocked by '.$blocker);
}
// Follow a released case through the real queue and outbox with RustDesk installed.
require_once $root.'/lib/remote_readiness.php';
foreach (['clear watch', 'session', 'old agent without advertisement', 'portal receipt'] as $scenario) {
    [$q,$sid,$w]=$newCase(); $monitor('mem',31); $receive();
    $agent=westy_queue_alert($p,(int)$w['alert_id'])['agent'];
    $caps=array_values(array_diff(mp_capabilities_from_stored($agent['capabilities_json']),['rustdesk_inbound_watch_v1']));
    $version=$agent['agent_version'];
    if ($scenario!=='old agent without advertisement') {
        $caps[]='rustdesk_inbound_watch_v1';
        $version=MP_RUSTDESK_INBOUND_WATCH_MIN_VERSION;
    }
    $intervals=$scenario==='session'?[['kind'=>'session','start_age_secs'=>2700,'end_age_secs'=>2400]]:[];
    $status=mp_remote_status_sanitize(['installed'=>true,'service'=>'running','inbound'=>[
        'contract'=>'inbound_watch_v1','watch_age_secs'=>7200,'truncated'=>false,'intervals'=>$intervals]],
        '',time(),false,mp_agent_platform($agent));
    $p->prepare('UPDATE agents SET agent_version=?,capabilities_json=?,rustdesk_status_json=? WHERE tenant_id=? AND id=?')
        ->execute([$version,json_encode($caps,JSON_THROW_ON_ERROR),$status,$w['tenant_id'],$w['agent_id']]);
    if ($scenario==='portal receipt') $remoteReceipt('remote_open',(int)$w['tenant_id'],(int)$w['agent_id']);
    westy_queue_tick($p);
    check(westy_self_recovery_was_released($p,$w),'diagnostic released for '.$scenario);
    westy_queue_tick($p);
    $clear=$scenario==='clear watch';
    $item=queue_item($q);
    check(count($actions('close_self_recovered'))===($clear?1:0) && count($actions('escalate'))===($clear?0:1)
        && !$actions('resolve') && ($clear?($item['status']==='seen' && $item['reason']==='self_recovered'):$item['status']==='needs_human')
        && westy_workflow_for_session($p,$sid)['remote_state']===($clear?'closed_self_recovered':'needs_human'),
        'released diagnostic disposition with '.$scenario);
}
printf("Westy self-recovery MySQL: %d checks passed.\n",$pass-$selfRecoveryStartPass);
