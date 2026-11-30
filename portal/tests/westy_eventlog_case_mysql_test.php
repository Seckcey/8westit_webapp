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
$kind='eventlog_services';
$body=mp_catalog_eventlog_body();
foreach (['application','server','recovered','deferred','acked','down','other_agent','other_tenant','resolved',
    'unlisted','stale','invalid','failed','reported_server','changed','fourth','old_receiver','model'] as $scenario) {
    unset($GLOBALS['queue_handoff_receiver']);
    $resetS1();
    $log=in_array($scenario,['application','model'],true)?'Application':'System';
    $rule='eventlog_error_count:'.$log;
    $sql($p,"UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.rule_key=?,a.metric_key='eventlog_error_count',
        a.instance=?,a.opened_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE ag.tenant_id=? AND a.agent_id=? AND a.id=?",
        [$rule,$log,1,3,100]);
    $sql($p,'UPDATE agents SET os_name=? WHERE tenant_id=? AND id=?',[$scenario==='server'?'Windows Server 2022':'Windows 11',1,3]);
    $q=$startS1(); $sid=(int)queue_item($q)['session_id'];
    $session=static fn()=>westy_diag_session_get($p,1,$sid);
    $workflow=static fn()=>westy_workflow_for_session($p,$sid);
    $related=static function(int $id,int $agent,int $tenant,string $status='open')use($p,$sql):void {
        $sql($p,"INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,resolved_at)
            SELECT ?,id,'svc_running:Spooler','svc_running','Spooler','critical',?,UTC_TIMESTAMP(),IF(?='resolved',UTC_TIMESTAMP(),NULL)
            FROM agents WHERE tenant_id=? AND id=?",[$id,$status,$status,$tenant,$agent]);
    };
    $actions=[];
    $GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$actions,$scenario):?array {
        $r=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        $actions[]=$r['action'];
        if ($r['action']==='close_no_action' && $scenario==='old_receiver') return ['ok'=>false,'error'=>'close_no_action_refused'];
        return null;
    };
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
        $claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
        $id=$identity($claim);
        $system(3,'terminal_start',$id+['approved'=>false]);
        $stopped=in_array($scenario,['deferred','acked','down','other_agent','other_tenant','resolved'],true);
        $v=['log'=>'System','window_minutes'=>60,'errors'=>$scenario==='unlisted'?2:1,'listed'=>1,'workstation'=>$scenario!=='reported_server'];
        foreach (['Spooler','Audiosrv','WSearch'] as $name) {
            $v[$name.'_events']=(int)($name==='Spooler');
            $v[$name.'_status']=$stopped && $name==='Spooler'?'Stopped':'Running';
            $v[$name.'_start_type']='Automatic';
        }
        $out=$scenario==='invalid'?'MP-CHECK-V1 {}':'MP-CHECK-V1 '.json_encode($v,JSON_THROW_ON_ERROR);
        $system(3,'terminal_progress',$id+['progress'=>['state'=>'completed','sequence'=>1,'input_sequence'=>0,
            'exit_code'=>$scenario==='failed'?1:0,'stdout'=>$out."\nPrivate event path",'stderr'=>'Private event text',
            'duration_ms'=>10,'truncated'=>false]]);
        if (in_array($scenario,['deferred','acked','resolved','other_agent','other_tenant','changed'],true))
            $related(401,match($scenario){'other_agent'=>1,'other_tenant'=>2,default=>3},$scenario==='other_tenant'?2:1,
                match($scenario){'acked'=>'acked','resolved'=>'resolved',default=>'open'});
        if ($scenario==='stale') $sql($p,"UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.opened_at=UTC_TIMESTAMP()-INTERVAL 51 MINUTE
            WHERE ag.tenant_id=? AND a.id=? AND a.agent_id=?",[1,100,3]);
        if ($scenario==='fourth') {
            for ($n=1;$n<=3;$n++) {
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
    $close=in_array($scenario,['recovered','deferred','acked','old_receiver'],true);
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
echo "System event-log cases passed.\n";
