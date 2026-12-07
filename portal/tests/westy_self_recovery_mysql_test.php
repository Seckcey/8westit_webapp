<?php
/** Disposable real queue, workflow outbox and monitoring tables. Only the Safeharbor exchange is synthetic. */
declare(strict_types=1);
define('WESTY_S3_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
define('WESTY_CASE_LOG_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_s1_mysql_test.php';

$newCase=static function(string $rule='mem') use ($p,$resetS1,$startS1): array {
    unset($GLOBALS['queue_handoff_receiver'],$GLOBALS['CONFIG']['westy_workflow']['self_recovered']);
    $resetS1();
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
    $p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND id=3');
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
$closed=static function(string $rule='mem') use ($newCase,$p):array {
    [$q,$sid,$w]=$newCase($rule);
    $probe=westy_diag_probe_add($p,$sid,1,'Read memory','Read current usage','synthetic observation','read_only','auto');
    $job=sr_history_job($p,'powershell',55*60);
    $p->prepare('UPDATE westy_diag_probes SET job_id=?,result_excerpt=? WHERE session_id=? AND id=?')->execute([$job,'Observed',$sid,$probe['id']]);
    check(westy_diag_session_close($p,1,$sid,'done','Read-only observation.'),'close diagnostic fixture');
    $p->prepare('UPDATE westy_diag_sessions SET closed_at=UTC_TIMESTAMP()-INTERVAL 50 MINUTE WHERE tenant_id=1 AND id=?')->execute([$sid]);
    return [$q,$sid,$w];
};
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

foreach (['invalid_action','ticket_touched'] as $refusal) {
    [$q,$sid,$w]=$closed(); $monitor('mem',31); $receive('close_self_recovered_refused');
    westy_queue_tick($p);
    $pending=json_decode(westy_workflow_for_session($p,$sid)['pending_payload'],true,32,JSON_THROW_ON_ERROR);
    check($pending['action']==='escalate' && $pending['summary']===WESTY_WORKFLOW_CLEARED_SUMMARY."\nRead-only observation.",'atomic replacement '.$refusal);
    westy_queue_tick($p); westy_queue_tick($p);
    check(queue_item($q)['status']==='needs_human' && count($actions('close_self_recovered'))===1 && count($actions('escalate'))===1
        && $audit($w,'refused')===1,'one refused close and one technician handoff '.$refusal);
}
[$q,$sid,$w]=$closed(); $monitor('mem',31); $receive('close_self_recovered_stale');
westy_queue_tick($p);
check($audit($w,'stale')===1 && westy_workflow_for_session($p,$sid)['pending_payload']===null && !$actions('escalate'),'stale clears only the frozen event');
$remote='human_owned'; $requests=[]; westy_queue_tick($p);
check(array_column($requests,'action')===['status'] && queue_item($q)['status']==='needs_human','next tick observes takeover');
[$q,$sid,$w]=$closed(); $monitor('mem',31); $receive('close_self_recovered_stale');
for ($n=0;$n<3;$n++) westy_queue_tick($p);
check(count($actions('close_self_recovered'))===2 && $audit($w,'queued')===2 && $audit($w,'handoff_cleared')===1
    && count($actions('escalate'))===1,'two version conflicts hand off once on the third decision');
foreach (['handoff_http_0','handoff_http_500'] as $outage) {
    [$q,$sid,$w]=$closed(); $monitor('mem',31); $receive($outage);
    westy_queue_tick($p); $first=westy_workflow_for_session($p,$sid)['pending_payload'];
    $p->prepare('UPDATE westy_alert_workflows SET next_attempt_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND id=?')->execute([$w['id']]);
    westy_queue_tick($p);
    $events=$actions('close_self_recovered');
    check(count($events)===2 && $events[0]===$events[1] && $first===westy_workflow_for_session($p,$sid)['pending_payload']
        && !$actions('escalate') && $audit($w,'queued')===1,'retries frozen bytes for '.$outage);
}

[$q,$sid,$w]=$closed(); $monitor('mem',31);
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
// Keep those cases. A fresh case on the same agent may now close normally.
$p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,threshold,status,opened_at)
    VALUES(500,3,'mem','mem',90,'open',UTC_TIMESTAMP()-INTERVAL 70 MINUTE)");
$nextSid=westy_diag_session_create($p,1,1,3,'Next memory alert','auto');
$next=westy_workflow_attach($p,$nextSid,westy_workflow_alert($p,500));
$p->prepare("UPDATE westy_alert_workflows SET remote_state='working',remote_version=1,pending_payload=NULL,created_at=UTC_TIMESTAMP()-INTERVAL 60 MINUTE WHERE id=? AND tenant_id=1")->execute([$next['id']]);
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 31 MINUTE WHERE id=500 AND agent_id=3");
westy_diag_session_close($p,1,$nextSid,'done','Next observation.');
$receive(); $remote='working'; westy_workflow_reconcile($p,westy_diag_session_get($p,1,$nextSid));
check(count($actions('close_self_recovered'))===1 && !$actions('escalate'),'a weekly recurring handoff already exists');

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
check(queue_item($q)['reason']==='self_recovered','released case finishes on the monitoring window');
[$q,$sid,$w]=$newCase(); $monitor('mem',31); $receive();
$job=sr_history_job($p,'powershell',45*60);
mp_active_tenant_write($p,1,static fn()=>ai_staff_action($p,ai_staff_member($p,'l1_tech'),'delivered','execution',
    ['action_class'=>'C1','agent_id'=>3,'session_id'=>$sid,'job_id'=>$job]));
westy_queue_tick($p);
check(westy_diag_session_get($p,1,$sid)['status']==='done' && !$actions('escalate'),'release settles the diagnostic even after a delivered change');
$p->prepare('UPDATE westy_diag_sessions SET closed_at=UTC_TIMESTAMP()-INTERVAL 31 MINUTE WHERE tenant_id=1 AND id=?')->execute([$sid]);
westy_queue_tick($p);
check(!$actions('close_self_recovered') && $audit($w,'queued')===0
    && ($actions('escalate')[0]['summary']??null)==='Westy finished its report, but fresh monitoring did not verify recovery within 30 minutes. A technician must review the session.',
    'released session with a delivered change follows the original done path');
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
