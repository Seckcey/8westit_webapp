<?php
/** Drive the same native case/queue/outbox as the update-service suite. Only endpoint and provider replies are synthetic. */
declare(strict_types=1);
define('WESTY_S3_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
define('WESTY_CASE_LOG_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_s1_mysql_test.php';
require_once $root.'/lib/westy_case_verdict.php';
mp_test_execute_sql_file($p,mp_test_migration('2026-11-21_recipe_prestate.sql'));
$sql=static function(PDO $pdo,string $query,array $params):PDOStatement {
    $stmt=$pdo->prepare($query);
    $stmt->execute($params);
    return $stmt;
};
$expectLockRetry=static function(array $q,string $reason)use($p,$other,$sql):void {
    $item=queue_item($q);
    $sid=(int)$item['session_id'];
    $session=westy_diag_session_get($p,1,$sid);
    $workflow=westy_workflow_for_session($p,$sid);
    check($item['status']==='active' && $session['status']==='active' && $workflow['remote_state']==='working'
        && $workflow['pending_payload']===null,'case is ready to hand off: '.$reason);
    $other->beginTransaction();
    try {
        check($sql($other,'SELECT id FROM westy_alert_workflows WHERE tenant_id=? AND id=? FOR UPDATE',
            [1,$workflow['id']])->fetchColumn()===$workflow['id'],'competing delivery holds the workflow row');
        westy_case_escalate_check($p,$session,$workflow,$reason);
    } finally { $other->rollBack(); }
    check(queue_item($q)===$item && westy_diag_session_get($p,1,$sid)===$session && westy_workflow_for_session($p,$sid)===$workflow,
        'contended handoff leaves session, queue and outbox untouched: '.$reason);
};
$kind='eventlog_services';
$body=mp_catalog_eventlog_body();
foreach (['application','server','recovered','deferred','acked','down','other_agent','other_tenant','resolved',
    'unlisted','boundary','stale','invalid','failed','reported_server','changed','third','fourth','old_receiver','model',
    'caption_removed','became_server','manual'] as $scenario) {
    unset($GLOBALS['queue_handoff_receiver']);
    // resetS1 polls this agent. Restore the scenario's caption before that first native request.
    $sql($p,'UPDATE agents SET os_name=? WHERE tenant_id=? AND id=?',[$scenario==='server'?'Windows Server 2022':'Windows 11',1,3]);
    $resetS1();
    $log=in_array($scenario,['application','model'],true)?'Application':'System';
    $rule='eventlog_error_count:'.$log;
    $sql($p,"UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.rule_key=?,a.metric_key='eventlog_error_count',
        a.instance=?,a.opened_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE ag.tenant_id=? AND a.agent_id=? AND a.id=?",
        [$rule,$log,1,3,100]);
    $stopped=in_array($scenario,['deferred','acked','down','other_agent','other_tenant','resolved'],true);
    $v=['log'=>'System','window_minutes'=>60,'errors'=>$scenario==='unlisted'?2:1,'listed'=>1,'workstation'=>$scenario!=='reported_server'];
    foreach (['Spooler','Audiosrv','WSearch'] as $name) {
        $v[$name.'_events']=(int)($name==='Spooler');
        $v[$name.'_status']=$stopped && $name==='Spooler'?'Stopped':'Running';
        $v[$name.'_start_type']='Automatic';
    }
    $out=$scenario==='invalid'?'MP-CHECK-V1 {}':'MP-CHECK-V1 '.json_encode($v,JSON_THROW_ON_ERROR);
    if ($scenario==='manual') {
        // Run the saved script through the same entry point as the device's Run script form.
        $sql($p,"UPDATE scripts SET body=?,name=?,language='powershell',platform='powershell' WHERE tenant_id=? AND id=?",
            [$body,'Diagnostics — Check System service errors',1,1]);
        $manual=script_run_on_agent(1,3,1);
        check($manual>0 && $claimClassic($manual),'authorized manual run queues and delivers');
        $sql($p,"UPDATE jobs j JOIN agents a ON a.id=j.agent_id SET j.status='done',j.exit_code=0,j.finished_at=UTC_TIMESTAMP(),
            j.output=? WHERE a.tenant_id=? AND j.agent_id=? AND j.id=?",[$out,1,3,$manual]);
    }
    $q=$startS1(); $sid=(int)queue_item($q)['session_id'];
    $session=static fn()=>westy_diag_session_get($p,1,$sid);
    $workflow=static fn()=>westy_workflow_for_session($p,$sid);
    $related=static function(int $id,int $agent,int $tenant,string $status='open')use($p,$sql):void {
        $insert=$sql($p,"INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,resolved_at)
            SELECT ?,id,'svc_running:Spooler','svc_running','Spooler','critical',?,UTC_TIMESTAMP(),IF(?='resolved',UTC_TIMESTAMP(),NULL)
            FROM agents WHERE tenant_id=? AND id=?",[$id,$status,$status,$tenant,$agent]);
        check($insert->rowCount()===1,'service alert exists on the specified tenant and agent');
    };
    $actions=[];
    $GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$actions,$scenario):?array {
        $r=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        $actions[]=$r['action'];
        if ($r['action']==='close_no_action' && $scenario==='old_receiver') return ['ok'=>false,'error'=>'close_no_action_refused'];
        return null;
    };
    if ($scenario==='manual') check(westy_case_check_record($p,$workflow(),$rule)===null,'manual job supplies no case evidence');
    $GLOBALS['queue_provider_reply']=$ordinary();
    westy_queue_tick($p);
    $probes=westy_diag_probes_for($p,$sid);
    check(count($probes)===1,'one first command '.$scenario);
    $skip=in_array($scenario,['server','application','model'],true);
    if ($skip) {
        check($probes[0]['script']===westy_adaptive_assessment_script(),'ordinary adaptive assessment '.$scenario);
    } else {
        $probe=$probes[0];
        check($probe['script']===$body && westy_case_check_record($p,$workflow(),$rule)['owned'],'pinned and audited first probe');
        if ($scenario==='manual') {
            $record=westy_case_check_record($p,$workflow(),$rule);
            check((int)$probe['job_id']!==$manual && $record['pending'] && $record['parsed']['state']==='missing'
                && $record['evidence']['job_id']===(int)$probe['job_id'],'completed manual job cannot supply evidence for the pending case probe');
            $p->beginTransaction();
            try {
                $sql($p,'UPDATE westy_diag_probes p JOIN westy_diag_sessions s ON s.id=p.session_id SET p.seq=2
                    WHERE s.tenant_id=? AND s.agent_id=? AND s.id=? AND p.id=?',[1,3,$sid,$probe['id']]);
                check(westy_case_check_record($p,$workflow(),$rule)['owned']===false,'a stamped check outside sequence one is ineligible');
            } finally { $p->rollBack(); }
        }
        if (in_array($scenario,['caption_removed','became_server'],true))
            $sql($p,'UPDATE agents SET os_name=? WHERE tenant_id=? AND id=?',[$scenario==='caption_removed'?'':'Windows Server 2022',1,3]);
        set_error_handler(static function(int $level,string $message):never { throw new ErrorException($message,0,$level); },E_WARNING);
        try {
            if (in_array($scenario,['caption_removed','became_server'],true)) {
                $receipt=$sql($p,'SELECT * FROM repair_executions WHERE tenant_id=? AND agent_id=? AND job_id=?',[1,3,$probe['job_id']])->fetch(PDO::FETCH_ASSOC);
                $job=$sql($p,'SELECT j.* FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND a.id=? AND j.id=?',
                    [1,3,$probe['job_id']])->fetch(PDO::FETCH_ASSOC);
                $p->beginTransaction();
                try {
                    check(!repair_execution_authorized($p,$receipt,$job,['id'=>3,'client_id'=>1]),
                        'the claim projection without os_name rechecks the stored caption: '.$scenario);
                } finally { $p->rollBack(); }
                if ($scenario==='caption_removed') {
                    $reason=null;
                    try { $system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]); }
                    catch (DesktopRefused $e) { $reason=$e->reason; }
                    check($reason==='device_unavailable','the native peer refuses an absent Windows caption');
                } else {
                    $poll=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]);
                    check($poll['state']==='idle' && !isset($poll['terminal']),'server receives no check bytes');
                }
                check($sql($p,'SELECT delivered_at FROM repair_executions WHERE tenant_id=? AND agent_id=? AND job_id=?',
                    [1,3,$probe['job_id']])->fetchColumn()===null,'no delivered receipt after workstation caption changed: '.$scenario);
                continue;
            }
            $poll=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]);
            $id=$identity($poll['terminal']);
            $system(3,'terminal_start',$id+['approved'=>false]);
        } finally { restore_error_handler(); }
        $system(3,'terminal_progress',$id+['progress'=>$id+['state'=>'completed','sequence'=>1,'input_sequence'=>0,
            'exit_code'=>$scenario==='failed'?1:0,'stdout'=>$out."\nPrivate event path",'stderr'=>'Private event text',
            'duration_ms'=>10,'truncated'=>false]]);
        if (in_array($scenario,['deferred','acked','resolved','other_agent','other_tenant','changed'],true))
            $related(401,match($scenario){'other_agent'=>1,'other_tenant'=>2,default=>3},$scenario==='other_tenant'?2:1,
                match($scenario){'acked'=>'acked','resolved'=>'resolved',default=>'open'});
        if (in_array($scenario,['boundary','stale'],true))
            $sql($p,'UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id JOIN jobs j ON j.agent_id=ag.id AND j.id=?
                SET a.opened_at=TIMESTAMPADD(SECOND,?,j.finished_at) WHERE ag.tenant_id=? AND a.id=? AND a.agent_id=?',
                [$probe['job_id'],$scenario==='boundary'?-3000:-3001,1,100,3]);
        if (in_array($scenario,['third','fourth'],true)) {
            $previous=$scenario==='third'?2:3;
            for ($n=1;$n<=$previous;$n++) {
                $sql($p,"INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at)
                    SELECT ?,id,?,'eventlog_error_count','System','critical','open',UTC_TIMESTAMP() FROM agents WHERE tenant_id=? AND id=?",[410+$n,$rule,1,3]);
                $old=westy_diag_session_create($p,1,1,3,'Prior System check','auto');
                $prior=westy_workflow_attach($p,$old,westy_workflow_alert($p,410+$n));
                $sql($p,"UPDATE westy_alert_workflows SET remote_state='closed_no_action',pending_payload=NULL,remote_version=2 WHERE tenant_id=? AND id=?",[1,$prior['id']]);
                check(westy_diag_session_close($p,1,$old,'done','Prior recovered service.','closed:seen_no_action'),'historical session');
                check(westy_case_log_step($p,$prior['id'],'close:seen_no_action','finding','Prior recovered service.',
                    ['system'=>true,'evidence_sha256'=>hash('sha256','historical '.$n)])!==null,'historical finding');
            }
        }
        if ($scenario==='down') $expectLockRetry($q,'service_down');
        if ($scenario==='changed') {
            $w=$workflow(); $record=westy_case_check_record($p,$w,$rule);
            check(westy_case_verdict($rule,$record['parsed'],$record['context'])['reason']==='deferred','initial eligible verdict');
            // Replace the alert with another of the same rule. Even the verdict reason stays identical.
            $sql($p,"UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.status='resolved',a.resolved_at=UTC_TIMESTAMP()
                WHERE ag.tenant_id=? AND a.id=? AND a.agent_id=?",[1,401,3]);
            $related(402,3,1);
            westy_case_finish_seen($p,$session(),$w,'deferred',$record['evidence']);
        } else westy_queue_tick($p);
    }
    $w=$workflow(); $s=$session(); $item=queue_item($q);
    $pending=json_decode($w['pending_payload']??'null',true,32,JSON_THROW_ON_ERROR);
    $close=in_array($scenario,['recovered','deferred','acked','old_receiver','third','boundary','manual'],true);
    $person=in_array($scenario,['down','other_agent','other_tenant','resolved','changed','fourth'],true);
    $rows=westy_case_log_rows($p,$w['id']);
    $closed=$sql($p,"SELECT detail FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_session_closed' AND detail LIKE ?",
        [1,3,'session='.$sid.' cause=%'])->fetchAll(PDO::FETCH_COLUMN);
    if ($close) {
        $reason=in_array($scenario,['deferred','acked'],true)?'deferred':'recovered';
        $sentence=westy_case_verdict_sentence($reason,$kind);
        $findings=array_values(array_filter($rows,static fn($r)=>$r['step_key']==='close:seen_no_action'));
        check($s['status']==='done' && $item['status']==='seen' && $closed===['session='.$sid.' cause=closed:seen_no_action']
            && $pending['action']==='close_no_action' && $pending['summary']===$sentence
            && count($findings)===1 && $findings[0]['kind']==='finding' && $findings[0]['summary']===$sentence,'atomic no-charge close '.$scenario);
        if ($scenario==='old_receiver') {
            westy_workflow_seen_outbox($p); westy_workflow_seen_outbox($p);
            check($workflow()['remote_state']==='needs_human' && $workflow()['pending_payload']===null
                && count(array_keys($actions,'escalate',true))===1,'one fallback handoff');
        }
    } elseif ($person) {
        $reason=match($scenario){'changed'=>'gate_refused','fourth'=>'seen_repeated',default=>'service_down'};
        check($s['status']==='error' && $closed===['session='.$sid.' cause=escalation:'.$reason]
            && $item['status']==='active' && $pending['action']==='escalate' && $pending['summary']===westy_case_verdict_sentence($reason,$kind)
            && !in_array('close:seen_no_action',array_column($rows,'step_key'),true),'one pending technician handoff '.$scenario);
        westy_queue_tick($p); westy_queue_tick($p);
        check(queue_item($q)['status']==='needs_human' && count(array_keys($actions,'escalate',true))===1,'one delivered handoff '.$scenario);
    } else {
        $probes=westy_diag_probes_for($p,$sid);
        check($s['status']==='active' && !$closed && $item['status']==='active' && $pending===null
            && count($probes)===($skip?1:2) && end($probes)['script']===westy_adaptive_assessment_script()
            && !in_array('close:seen_no_action',array_column($rows,'step_key'),true),'ordinary first assessment and no check disposition '.$scenario);
        if (!$skip) check($probes[0]['result_excerpt']!==null && $probes[0]['script']===$body,'settled check stays in case history');
        if ($scenario==='model') {
            $finish(3,$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal']);
            $GLOBALS['queue_provider_requests']=[];
            $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'Another check','explanation'=>'Inspect the alerts',
                'probe_script'=>$body,'done'=>false,'report'=>null]];
            westy_queue_tick($p);
            check($GLOBALS['queue_provider_requests'] && $session()['status']==='error' && westy_diag_probe_count($p,$sid)===1
                && !westy_case_eventlog_probe_owned($p,3,$sid,(int)$probes[0]['id'])
                && $sql($p,"SELECT 1 FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_session_closed' AND detail=?",
                    [1,3,'session='.$sid.' cause=escalation:gate_refused'])->fetchColumn()!==false,'copied check refused before a device reservation');
            $handoff=json_decode($workflow()['pending_payload']??'null',true,32,JSON_THROW_ON_ERROR);
            check($handoff['action']==='escalate' && $handoff['summary']==='The proposed command was refused. A technician must review the task.',
                'the refusal and fixed handoff are recorded in the same turn');
            westy_queue_tick($p); westy_queue_tick($p);
            check(count(array_keys($actions,'escalate',true))===1 && queue_item($q)['status']==='needs_human','one copied-proposal handoff');
        }
    }
    check(westy_case_log_sync($p,$workflow()),'case history sync');
    $rows=westy_case_log_rows($p,$w['id']);
    check(!westy_repair_current_attempt($p,$w) && !in_array('verify',array_column($rows,'kind'),true)
        && !str_contains(json_encode($rows),'service:') && !str_contains(json_encode($rows),'Private event')
        && !(int)$sql($p,'SELECT COUNT(*) FROM automation_runs ar JOIN agents ag ON ag.id=ar.agent_id
            WHERE ag.tenant_id=? AND ar.agent_id=? AND ar.alert_id=?',[1,3,100])->fetchColumn(),'no charge, repair or raw event '.$scenario);
}
unset($GLOBALS['queue_handoff_receiver']);
// Exercise the shipped update-service handoff under the same lock, then retry through its normal queue tick.
$sql($p,'UPDATE agents SET os_name=? WHERE tenant_id=? AND id=?',['Windows Server 2022',1,3]);
$resetS1();
$sql($p,"UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.rule_key='svc_running:BITS',a.metric_key='svc_running',a.instance='BITS'
    WHERE ag.tenant_id=? AND a.agent_id=? AND a.id=?",[1,3,100]);
$q=$startS1();
$sid=(int)queue_item($q)['session_id'];
$start=westy_workflow_for_session($p,$sid);
check(queue_item($q)['rule_key']==='svc_running:BITS' && $start['remote_state']==='unclaimed'
    && json_decode($start['pending_payload'],true,32,JSON_THROW_ON_ERROR)['action']==='claim',
    'BITS intake queued the initial ticket claim');
westy_workflow_deliver($p,$sid);
$sql($p,'DELETE FROM endpoint_shell_presence WHERE tenant_id=? AND agent_id=?',[1,3]);
$expectLockRetry($q,'not_workstation');
$handoffs=[];
$GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$handoffs):?array {
    $request=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    if ($request['action']==='escalate') $handoffs[]=$request['summary'];
    return null;
};
westy_queue_tick($p);
$pending=json_decode(westy_workflow_for_session($p,$sid)['pending_payload'],true,32,JSON_THROW_ON_ERROR);
check(westy_diag_session_get($p,1,$sid)['status']==='error' && westy_diag_probe_count($p,$sid)===0
    && $pending['action']==='escalate' && $pending['summary']===westy_case_verdict_sentence('not_workstation'),
    'the next BITS tick queues the workstation handoff without issuing a probe');
westy_workflow_reconcile($p,westy_diag_session_get($p,1,$sid));
westy_queue_tick($p);
check($handoffs===[westy_case_verdict_sentence('not_workstation')] && westy_workflow_for_session($p,$sid)['remote_state']==='needs_human',
    'update-service retry delivers its original technician sentence exactly once');
check(queue_item($q)['status']==='needs_human','the queue finishes the BITS handoff');
unset($GLOBALS['queue_handoff_receiver']);
echo "System event-log cases passed.\n";
