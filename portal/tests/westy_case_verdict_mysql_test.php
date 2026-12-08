<?php
/** Real queue, SYSTEM probe, reviewer, case log and workflow outbox. Synthetic endpoint replies only. */
declare(strict_types=1);
define('WESTY_S3_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
// The native bootstrap delivers real workflow events on this same PDO.
define('WESTY_CASE_LOG_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_s1_mysql_test.php';
require_once $root.'/lib/westy_case_verdict.php';
mp_test_execute_sql_file($p,mp_test_migration('2026-11-21_recipe_prestate.sql'));
check(westy_case_log_available($p),'the queue connection can write the required case finding');
foreach (['wuauserv','BITS'] as $name) foreach (['healthy','refusal','repeat_three','repeat_four','cleared','stale','managed','invalid','server','reported_server','failed','expired','unknown','final_unknown','repair','review_refused'] as $scenario) {
    unset($GLOBALS['queue_handoff_receiver']);
    $resetS1();
    $rule='svc_running:'.$name;
    $p->prepare("UPDATE alerts SET rule_key=?,metric_key='svc_running',instance=? WHERE id=100 AND agent_id=3")->execute([$rule,$name]);
    $p->prepare("UPDATE agents SET os_name=? WHERE id=3 AND tenant_id=1")->execute([$scenario==='server'?'Windows Server 2022':'Windows 11']);
    $q=$startS1(); $sid=(int)queue_item($q)['session_id'];
    if ($scenario==='server') tenant_query($p,'DELETE FROM endpoint_shell_presence WHERE tenant_id=? AND agent_id=?',[1,3]);
    $session=static fn()=>westy_diag_session_get($p,1,$sid);
    $workflow=static fn()=>westy_workflow_for_session($p,$sid);
    $priorRetry=in_array($scenario,['healthy','managed'],true);
    if ($priorRetry) {
        $GLOBALS['CONFIG']['westy_repairs']['enabled']=true;
        $outcome=null;
        check(!westy_repair_step($p,$session(),['automation_id'=>1],true,$outcome) && $outcome==='refused:safety_blocked',
            'a preselected recipe cannot preview, propose or dispatch before the service check');
    }
    $events=[]; $handoffs=[];
    $GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$events,&$handoffs,$scenario):?array{
        $r=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        $events[]=$r['action'];
        if ($r['action']==='escalate') $handoffs[]=$r['summary'];
        if ($r['action']==='close_no_action') {
            if ($scenario==='refusal') return ['ok'=>false,'error'=>'close_no_action_refused'];
            return ['ok'=>true]+array_intersect_key($r,array_flip(['event_key','tenant_slug','customer_id','alert_key','workflow_key','action']))
                +['receipt_id'=>$r['event_key'],'version'=>$r['expected_version']+1,'state'=>'closed_no_action','ticket_id'=>10,
                    'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=10'];
        }
        return null;
    };
    $GLOBALS['queue_provider_requests']=[];
    $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['decision'=>$scenario==='review_refused'?'refuse':'ordinary','reason'=>'Synthetic review']];
    westy_queue_tick($p);
    $probes=westy_diag_probes_for($p,$sid);
    if ($scenario==='server' || $scenario==='review_refused') {
        check(!$probes && $session()['status']==='error' && count($GLOBALS['queue_provider_requests'])===($scenario==='server'?0:1),'no device work '.$scenario);
        westy_workflow_reconcile($p,$session());
        check($workflow()['remote_state']==='needs_human' && count(array_keys($events,'escalate',true))===1,'one person handoff for '.$scenario);
        continue;
    }
    check(count($probes)===1 && count($GLOBALS['queue_provider_requests'])===1,'one independent review and one fixed probe before planning');
    $probe=$probes[0];
    check(hash_equals(hash('sha256',mp_catalog_update_service_body($name,'check')),$probe['script_sha256']),'the selected check is bound to the alert');
    $claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
    $id=['action_id'=>json_decode($claim['payload_json'],true)['action_id'],'fingerprint'=>$claim['fingerprint']];
    $system(3,'terminal_start',$id+['approved'=>false]);
    $values=['name'=>$name,'status'=>'Stopped','start_type'=>in_array($scenario,['managed','repair'],true)?'Disabled':'Manual',
        'workstation'=>$scenario!=='reported_server','policy_managed'=>$scenario==='managed'];
    $bytes=json_encode($values,JSON_THROW_ON_ERROR);
    $output=$scenario==='invalid'?'Private endpoint output':'MP-CHECK-V1 '.$bytes."\nPrivate endpoint output";
    $frame=$id+['state'=>'completed','sequence'=>1,'input_sequence'=>0,'exit_code'=>$scenario==='failed'?1:0,
        'stdout'=>$output,'stderr'=>$scenario==='failed'?"The service or workstation state could not be read.\nPrivate endpoint output":'','duration_ms'=>10,'truncated'=>false];
    if ($scenario==='cleared') {
        $p->prepare("UPDATE alerts a JOIN agents ag ON ag.id=a.agent_id SET a.status='resolved',a.resolved_at=UTC_TIMESTAMP()
            WHERE ag.tenant_id=? AND a.agent_id=? AND a.id=?")->execute([1,3,100]);
        $p->prepare("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at)
            SELECT ag.id,?,'none',1,UTC_TIMESTAMP() FROM agents ag WHERE ag.tenant_id=? AND ag.id=?
            ON DUPLICATE KEY UPDATE breach_level='none',last_val=1,last_eval_at=UTC_TIMESTAMP()")->execute([$rule,1,3]);
    }
    $unknown=in_array($scenario,['unknown','final_unknown'],true);
    if ($scenario==='expired' || $unknown) {
        if ($unknown) {
            $progress=array_replace($frame,['state'=>$scenario==='unknown'?'running':'unknown','exit_code'=>null]);
            $system(3,'terminal_progress',$id+['progress'=>$progress]);
        }
        $p->beginTransaction();
        desktop_agent($p,1,3);
        tenant_query($p,'UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE tenant_id=? AND action_id=?',[1,$id['action_id']]);
        $expired=endpoint_shell_expire($p,endpoint_shell_alert_for_job($p,3,(int)$probe['job_id'],true));
        $p->commit();
        check($expired['state']===($unknown?'unknown':'cancelled'),'real expiry preserves the distinction between a missing start and unknown completion');
    } else $system(3,'terminal_progress',$id+['progress'=>$frame]);
    if ($scenario==='stale') {
        // The check really finished within this case and after delivery, over an hour before this tick.
        tenant_query($p,"UPDATE westy_alert_workflows w
            JOIN westy_diag_sessions s ON s.tenant_id=w.tenant_id AND s.id=w.session_id AND s.workflow_key=w.id AND s.agent_id=w.agent_id
            JOIN repair_executions ex ON ex.tenant_id=w.tenant_id AND ex.session_id=s.id AND ex.agent_id=s.agent_id
            JOIN jobs j ON j.id=ex.job_id AND j.agent_id=s.agent_id JOIN alerts a ON a.id=w.alert_id AND a.agent_id=w.agent_id
            SET a.opened_at=UTC_TIMESTAMP()-INTERVAL 65 MINUTE,w.created_at=UTC_TIMESTAMP()-INTERVAL 64 MINUTE,
                s.created_at=UTC_TIMESTAMP()-INTERVAL 64 MINUTE,ex.created_at=UTC_TIMESTAMP()-INTERVAL 63 MINUTE,
                ex.delivered_at=UTC_TIMESTAMP()-INTERVAL 62 MINUTE,ex.expires_at=UTC_TIMESTAMP()-INTERVAL 57 MINUTE,
                j.created_at=UTC_TIMESTAMP()-INTERVAL 63 MINUTE,j.queued_at=UTC_TIMESTAMP()-INTERVAL 63 MINUTE,
                j.picked_at=UTC_TIMESTAMP()-INTERVAL 62 MINUTE,j.finished_at=UTC_TIMESTAMP()-INTERVAL 61 MINUTE
            WHERE w.tenant_id=? AND w.session_id=? AND w.agent_id=? AND j.id=?",[1,$sid,3,$probe['job_id']]);
    }
    $nativeResult=tenant_query($p,'SELECT terminal_progress_json,result_json FROM endpoint_shell_actions WHERE tenant_id=? AND agent_id=? AND job_id=?',
        [1,3,$probe['job_id']])->fetch();
    $stored=$p->prepare('SELECT j.output FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE a.tenant_id=? AND a.id=? AND j.id=?');
    $stored->execute([1,3,$probe['job_id']]);
    $jobOutput=$stored->fetchColumn();
    $expectClose=in_array($scenario,['healthy','repeat_three','refusal'],true);
    if (!$unknown && !in_array($scenario,['failed','expired','invalid'],true)) {
        $w=$workflow(); $record=westy_case_check_record($p,$w,$rule);
        check($record && !$record['pending'] && $record['parsed']['state']==='captured' && $record['parsed']['json']===$bytes
            && $record['evidence']['job_id']===(int)$probe['job_id'] && $jobOutput==='MP-CHECK-V1 '.$bytes."\n",
            "$name/$scenario captured the exact closed line from this case's completed job");
        if ($expectClose || $scenario==='stale') {
            check($w['remote_state']==='working' && $w['pending_payload']===null && $session()['status']==='active' && queue_item($q)['status']==='active'
                && westy_case_verdict($rule,$record['parsed'])===['verdict'=>'seen_no_action','reason'=>'healthy_idle'],
                "$name/$scenario has a settled healthy check, an active case and an empty outbox before the verdict");
        }
    }
    check($nativeResult && !str_contains(json_encode($nativeResult),'Private endpoint output') && !str_contains((string)$jobOutput,'Private endpoint output'),
        'only closed output survives native ingestion');
    if ($unknown) {
        $native=endpoint_shell_alert_for_job($p,3,(int)$probe['job_id']);
        $saved=endpoint_terminal_progress(json_decode($native['terminal_progress_json'],true,16,JSON_THROW_ON_ERROR));
        $receiptHash=hash('sha256',json_encode(endpoint_terminal_progress($progress),JSON_THROW_ON_ERROR));
        $meta=endpoint_terminal_metadata($native);
        check($saved['stdout']==='MP-CHECK-V1 '.$bytes && $meta['progress_sha256']===$receiptHash
            && $native['result_hash']===($scenario==='final_unknown'?$receiptHash:null)
            && westy_queue_unknown_evidence($native),'the retained UNKNOWN frame and the original receipt both verify');
        $changed=array_replace($native,['terminal_progress_json'=>json_encode(array_replace($saved,['duration_ms'=>11]))]);
        $meta['progress_sha256']=str_repeat('a',64);
        check(!westy_queue_unknown_evidence($changed) && !westy_queue_unknown_evidence(array_replace($native,['terminal_json'=>json_encode($meta)]))
            && !westy_queue_unknown_evidence(array_replace($native,['script_sha256'=>MP_SCRIPT_CATALOG_PINS[MP_UPDATE_SERVICES[$name]['fix']]]))
            && !westy_queue_unknown_evidence(array_replace($native,['script_sha256'=>null])),
            'changing the saved frame, its original receipt or the pinned script invalidates UNKNOWN evidence');
        westy_queue_tick($p);
        check($session()['status']==='active' && queue_item($q)['status']==='active' && $handoffs===[],
            'an expired native action still holds its case while the separate execution lease is live');
        check(tenant_query($p,'UPDATE repair_executions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND
            WHERE tenant_id=? AND session_id=? AND agent_id=? AND job_id=? AND expires_at>UTC_TIMESTAMP() AND delivered_at IS NOT NULL AND refused_at IS NULL',
            [1,$sid,3,$probe['job_id']])->rowCount()===1,'the original delivered execution lease now expires');
    }
    if ($scenario==='failed') {
        foreach (['terminal_progress_json','result_json'] as $column) {
            $native=json_decode($nativeResult[$column],true,32,JSON_THROW_ON_ERROR);
            check($native['stderr']==='The service or workstation state could not be read.' && $native['stdout']==='MP-CHECK-V1 '.$bytes,
                'native receipt preserves exact fixed stderr separately from typed stdout');
        }
        $system(3,'terminal_progress',$id+['progress'=>$frame]);
        $changed=array_replace($frame,['stderr'=>$frame['stderr']."\nDifferent foreign content"]);
        try { $system(3,'terminal_progress',$id+['progress'=>$changed]); $error=null; }
        catch (DesktopRefused $e) { $error=$e->reason; }
        check($error==='result_already_recorded','retry comparison covers original bytes even when different foreign lines are discarded');
    }
    if (in_array($scenario,['repeat_three','repeat_four'],true)) {
        $priorCount=$scenario==='repeat_three'?3:4;
        for ($n=1;$n<=$priorCount;$n++) {
            $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at)
                VALUES(?,3,?,'svc_running',?,'critical','open',UTC_TIMESTAMP())")->execute([400+$n,$rule,$name]);
            $priorSid=westy_diag_session_create($p,1,1,3,'Historical service check','auto');
            $prior=westy_workflow_attach($p,$priorSid,westy_workflow_alert($p,400+$n));
            $p->prepare("UPDATE westy_alert_workflows SET remote_state='closed_no_action',pending_payload=NULL,remote_version=2
                WHERE tenant_id=1 AND id=?")->execute([$prior['id']]);
            check(westy_diag_session_close($p,1,$priorSid,'done',westy_case_verdict_sentence('healthy_idle'),'closed:seen_no_action'),'previous checked session');
            check(westy_case_log_step($p,$prior['id'],'close:seen_no_action','finding',westy_case_verdict_sentence('healthy_idle'),
                ['system'=>true,'evidence_sha256'=>hash('sha256','previous check '.$n)])!==null,'previous no-charge finding');
        }
    }
    if ($scenario==='repair') {
        $record=westy_case_check_record($p,$workflow(),$rule);
        check(westy_case_verdict($rule,$record['parsed'])===['verdict'=>'repair','reason'=>'disabled'],'paid path starts only with a captured repair verdict');
        $w=$workflow();
        tenant_unbind();
        tenant_bind(2);
        try {
            check(westy_case_check_record($p,$w,$rule)===null,'other tenant cannot see check or produce a close');
        } finally {
            tenant_unbind();
            tenant_bind(1);
        }
        continue;
    }
    if ($scenario==='healthy') {
        $w=$workflow(); $s=$session(); $record=westy_case_check_record($p,$w,$rule);
        $sameOpenCase=static fn():bool=>$session()===$s && $workflow()===$w && queue_item($q)['status']==='active';
        $p->beginTransaction();
        try {
            $accepted=westy_case_close_no_action($p,$s,$w,'healthy_idle',$record['evidence']);
            $payload=$workflow()['pending_payload'];
            check($accepted && $session()['status']==='done' && queue_item($q)['status']==='seen'
                && is_string($payload) && json_decode($payload,true,32,JSON_THROW_ON_ERROR)['action']==='close_no_action',
                'the original evidence closes this case before any negative control');
        } finally { $p->rollBack(); }
        check($sameOpenCase(),'rollback restores the same open case for each refusal');
        foreach (['job_id'=>2147483647,'check_sha256'=>str_repeat('a',64),'job_finished_at'=>'2000-01-01 00:00:00'] as $key=>$forged)
            check(!westy_case_close_no_action($p,$s,$w,'healthy_idle',array_replace($record['evidence'],[$key=>$forged])) && $sameOpenCase(),
                'no caller-supplied '.$key.' can close the case');
        tenant_unbind();
        tenant_bind(2);
        try {
            check(!westy_case_close_no_action($p,$s,$w,'healthy_idle',$record['evidence']),'another tenant cannot close the case');
        } finally {
            tenant_unbind();
            tenant_bind(1);
        }
        check($sameOpenCase(),'the other tenant refusal preserves the original open case');
        $p->beginTransaction();
        try {
            $delete=$p->prepare("DELETE FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_case_check' AND detail=?");
            $delete->execute([1,3,'session='.$sid.' probe='.$probe['id'].' check='.MP_UPDATE_SERVICES[$name]['check']]);
            check($delete->rowCount()===1,'only the audit marker for the passing check was removed');
            check(!westy_case_close_no_action($p,$s,$w,'healthy_idle',$record['evidence']) && $sameOpenCase(),
                'even an identical model-proposed script cannot close the ticket');
        } finally { $p->rollBack(); }
    }
    if (in_array($scenario,['healthy','managed','failed','expired'],true)) {
        tenant_query($p,'DELETE FROM endpoint_shell_presence WHERE tenant_id=? AND agent_id=?',[1,3]);
        check(!endpoint_terminal_alert_presence($p,3),'the native terminal disconnected after its last receipt');
    }
    if ($priorRetry) {
        mp_audit_write($p,1,1,3,'westy_infra_retry','session='.$sid.' kind=provider n=1','',true);
        check(westy_diag_infra_retry_at($p,$sid,3)!==null,'a fresh retry from an earlier planner turn is present');
    }
    westy_queue_tick($p);
    if ($expectClose) {
        $w=$workflow(); $item=queue_item($q); $s=$session();
        check(is_string($w['pending_payload']) && !in_array('close_no_action',$events,true),
            "$name/$scenario must enqueue the close before delivery (session {$s['status']}, item {$item['status']}/{$item['reason']}, remote {$w['remote_state']})");
        $pending=json_decode($w['pending_payload'],true,32,JSON_THROW_ON_ERROR);
        check($s['status']==='done' && $item['status']==='seen' && $pending['action']==='close_no_action'
            && $pending['job_id']===(int)$probe['job_id'] && $pending['alert_resolved_at']===null
            && $pending['evidence_sha256']===hash('sha256',json_encode([$w['id'],1,3,$rule,'MP-CHECK-V1 '.$bytes,
                westy_case_check_record($p,$w,$rule)['evidence']],JSON_THROW_ON_ERROR))
            && (int)$p->query("SELECT COUNT(*) FROM alerts WHERE id=100 AND status='open'")->fetchColumn()===1,'seen close is atomic and preserves alert');
        $findings=array_column(westy_case_log_rows($p,$w['id']),null,'step_key');
        check(($findings['close:seen_no_action']['kind']??null)==='finding' && $findings['close:seen_no_action']['evidence_sha256']===$pending['evidence_sha256'],
            'the committed finding and the frozen ticket event bind the same evidence');
        $p->prepare('UPDATE westy_diag_sessions SET closed_at=UTC_TIMESTAMP()-INTERVAL 31 MINUTE WHERE tenant_id=1 AND id=?')->execute([$sid]);
        westy_workflow_seen_outbox($p);
        westy_workflow_seen_outbox($p);
        check($workflow()['pending_payload']===null,'cron drains finished queue items, including the older receiver fallback');
    }
    for ($i=0;$i<3;$i++) westy_workflow_reconcile($p,$session());
    $closed=in_array($scenario,['healthy','repeat_three'],true);
    check($workflow()['pending_payload']===null && $workflow()['remote_state']===($closed?'closed_no_action':'needs_human')
        && count(array_keys($events,'escalate',true))===($closed?0:1)
        && count(array_keys($events,'close_no_action',true))===(in_array($scenario,['healthy','repeat_three','refusal'],true)?1:0),'terminal handoff, no retry loop '.$scenario);
    if (in_array($scenario,['repeat_four','cleared','stale'],true)) {
        $cause=match($scenario){'repeat_four'=>'seen_repeated','cleared'=>'cleared_unverified','stale'=>'check_too_old'};
        $expected=$scenario==='cleared'?WESTY_WORKFLOW_CLEARED_SUMMARY:westy_case_verdict_sentence($cause);
        $audit=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_session_closed' AND detail=?");
        $audit->execute([1,3,'session='.$sid.' cause=escalation:'.$cause]);
        check($handoffs===[$expected] && (int)$audit->fetchColumn()===1,
            'one exact handoff and one matching audited disposition for '.$scenario);
    }
    $rows=westy_case_log_rows($p,$workflow()['id']);
    if ($unknown) check(queue_item($q)['reason']==='execution_unknown' && count($handoffs)===1 && str_contains($handoffs[0],'UNKNOWN'),
        'the expired execution goes to a person exactly once with its original UNKNOWN outcome');
    if ($scenario==='failed') check(str_contains(implode(' ',array_column($rows,'summary')),'The service or workstation state could not be read.'),
        'the failed read keeps the script sentence in case history');
    diag_poll_step($p,1,1,$session(),true);
    $activity=$p->prepare("SELECT action,COUNT(*) FROM audit_log WHERE tenant_id=? AND agent_id=?
        AND detail LIKE ? AND action IN ('westy_recipe_first','westy_infra_retry') GROUP BY action");
    $activity->execute([1,3,'session='.$sid.' %']);
    $actions=$activity->fetchAll(PDO::FETCH_KEY_PAIR);
    check(!isset($actions['westy_recipe_first']) && (int)($actions['westy_infra_retry']??0)===($priorRetry?1:0)
        && count($GLOBALS['queue_provider_requests'])===1 && westy_diag_probe_count($p,$sid)===1,
        'the verdict finishes without a recipe-first intent, planner turn, second probe or new retry');
    check(!in_array('verify',array_column($rows,'kind'),true) && !str_contains(json_encode($rows),'service:')
        && !str_contains(json_encode($rows),'Private endpoint output') && !westy_repair_current_attempt($p,$workflow())
        && !(int)$p->query('SELECT COUNT(*) FROM automation_runs WHERE alert_id=100')->fetchColumn(),'typed evidence and no charge or fix usage');
    if ($closed) check(westy_case_qa_enqueue($p,$workflow(),'passed','verified')!==true,'seen close has no repair QA');
}
unset($GLOBALS['queue_handoff_receiver']);
// Drive the same SYSTEM transport as service checks. Only the producer of the original signal changes.
$catalog=array_column(mp_builtin_script_catalog(),null,'key');
$source=$catalog['diag_pending_reboot']; $key='diag_restart_signal_state';
$p->prepare("INSERT INTO scripts(id,tenant_id,name,description,language,platform,body,risk_level,review_required,catalog_key,catalog_revision,catalog_imported_at)
    VALUES(9001,1,?,?,?,?,?,?,0,?,?,UTC_TIMESTAMP())")->execute([$source['name'],$source['description'],$source['language'],$source['language'],
        $source['body'],$source['risk_level'],$source['key'],mp_catalog_revision($source)]);
$related=static function(int $id,int $agent,int $tenant)use($p):void {
    $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at)
        SELECT ?,ag.id,'custom_restart_overdue_days:Windows','custom_restart_overdue_days','Windows','warning','open',UTC_TIMESTAMP()
        FROM agents ag WHERE ag.tenant_id=? AND ag.id=?")->execute([$id,$tenant,$agent]);
};
$signalCloses=[];
$GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$signalCloses):?array{
    $event=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    if ($event['action']!=='close_no_action') return null;
    $signalCloses[]=$event;
    return ['ok'=>true]+array_intersect_key($event,array_flip(['event_key','tenant_slug','customer_id','alert_key','workflow_key','action']))
        +['receipt_id'=>$event['event_key'],'version'=>$event['expected_version']+1,'state'=>'closed_no_action','ticket_id'=>10,
          'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=10'];
};
foreach (['deferred','watched','third','missing','fresh_restart','stale_restart','rename','changed','foreign','server','became_server','unstamped','custom'] as $scenario) {
    $resetS1();
    $signalCloses=[];
    $p->prepare('UPDATE agents SET os_name=? WHERE tenant_id=1 AND id=3')->execute([$scenario==='server'?'Windows Server 2022':'Windows 11']);
    $p->prepare("UPDATE alerts SET rule_key='script_signal',metric_key=?,instance='schedule#1',message='Reboot pending' WHERE agent_id=3 AND id=100")
        ->execute([$scenario==='custom'?'script#1':'script#9001']);
    $q=$startS1(); $sid=(int)queue_item($q)['session_id'];
    $session=static fn()=>westy_diag_session_get($p,1,$sid);
    $workflow=static fn()=>westy_workflow_for_session($p,$sid);
    check((westy_autonomy_effective($p,$session(),'C2')['limits']['route']??null)==='propose','diagnose-only route still caps changes');
    $GLOBALS['queue_provider_reply']=$ordinary();
    if ($scenario==='unstamped') {
        $probe=westy_diag_probe_add($p,$sid,1,'Restart signal','Read restart indicators',$catalog[$key]['body'],'read_only','auto');
        $refusal=null;
        try {
            mp_job_insert($p,3,null,'powershell',$catalog[$key]['body'],['execution'=>['kind'=>'westy','subject_id'=>(int)$probe['id'],'session_id'=>$sid]]);
        } catch (RuntimeException $e) { $refusal=$e->getMessage(); }
        check($refusal==='The restart signal check requires its server-selected case probe.'
            && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'the unstamped first probe cannot mint the catalog job');
        continue;
    }
    if ($scenario==='server') tenant_query($p,'DELETE FROM endpoint_shell_presence WHERE tenant_id=? AND agent_id=?',[1,3]);
    westy_queue_tick($p);
    $probes=westy_diag_probes_for($p,$sid);
    if ($scenario==='server') {
        check(westy_case_check_rule($p,$workflow())===null && !$probes && $session()['status']==='error',
            'the inventoried server goes to a person without a device check');
        westy_workflow_reconcile($p,$session());
        check($workflow()['remote_state']==='needs_human' && !$signalCloses && !(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn(),
            'no restart check or repair on the server');
        continue;
    }
    check(count($probes)===1,'only one first probe for '.$scenario);
    $probe=$probes[0];
    if ($scenario==='custom') {
        check($probe['script']===westy_adaptive_assessment_script() && westy_case_check_rule($p,$workflow())===null,
            'same message from an unrelated source follows the ordinary diagnostic path');
        continue;
    }
    check($probe['script']===$catalog[$key]['body'] && westy_case_check_record($p,$workflow(),'script_signal')['owned'],'exact stamped first check');
    if ($scenario==='became_server') {
        $p->exec("UPDATE agents SET os_name='Windows Server 2022' WHERE tenant_id=1 AND id=3");
        $poll=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]);
        $receipt=tenant_query($p,'SELECT delivered_at FROM repair_executions WHERE tenant_id=? AND agent_id=? AND job_id=?',
            [1,3,$probe['job_id']])->fetch(PDO::FETCH_ASSOC);
        check($poll['state']==='idle' && !isset($poll['terminal']) && $receipt && $receipt['delivered_at']===null,
            'updated server inventory prevents delivery of an already reserved first check');
        continue;
    }
    $claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
    $owner=$identity($claim);
    $system(3,'terminal_start',$owner+['approved'=>false]);
    $facts=['workstation'=>true,'cbs_pending'=>$scenario!=='rename','wu_pending'=>false,'file_renames'=>$scenario==='rename',
        'rename_pending'=>false,'uptime_days'=>7];
    $system(3,'terminal_progress',$owner+['progress'=>$owner+['state'=>'completed','sequence'=>1,'input_sequence'=>0,'exit_code'=>0,
        'stdout'=>'MP-CHECK-V1 '.json_encode($facts,JSON_THROW_ON_ERROR),'stderr'=>'','duration_ms'=>10,'truncated'=>false]]);
    if (in_array($scenario,['deferred','changed'],true)) $related(401,3,1);
    if ($scenario==='foreign') $related(401,2,2);
    if (in_array($scenario,['watched','third','fresh_restart','stale_restart'],true)) {
        $p->prepare("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_eval_at)
            VALUES(3,'custom_restart_overdue_days:Windows','none',DATE_SUB(UTC_TIMESTAMP(),INTERVAL ? MINUTE))")
            ->execute([match ($scenario) {'fresh_restart'=>179,'stale_restart'=>181,default=>60}]);
    }
    if ($scenario==='third') {
        for ($n=1;$n<=2;++$n) {
            $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at)
                VALUES(?,3,'script_signal','script#9001','schedule#1','critical','open',UTC_TIMESTAMP())")->execute([410+$n]);
            $old=westy_diag_session_create($p,1,1,3,'Historical restart signal check','auto');
            $prior=westy_workflow_attach($p,$old,westy_workflow_alert($p,410+$n));
            $p->prepare("UPDATE westy_alert_workflows SET remote_state='closed_no_action',pending_payload=NULL,remote_version=2 WHERE tenant_id=1 AND id=?")->execute([$prior['id']]);
            check(westy_diag_session_close($p,1,$old,'done','Prior verified restart check.','closed:seen_no_action'),'prior seen session');
            check(westy_case_log_step($p,$prior['id'],'close:seen_no_action','finding','Prior verified restart check.',
                ['system'=>true,'evidence_sha256'=>hash('sha256','previous signal '.$n)])!==null,'prior finding');
        }
    }
    if ($scenario==='changed') {
        $w=$workflow(); $record=westy_case_check_record($p,$w,'script_signal');
        $p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE agent_id=3 AND id=401");
        $related(402,3,1);
        check(!westy_case_close_no_action($p,$session(),$w,'deferred',$record['evidence'])
            && $workflow()['pending_payload']===null,'replacing the open restart alert invalidates the previous close evidence');
        $p->beginTransaction();
        try {
            $p->exec('UPDATE agents SET tenant_id=2,client_id=NULL WHERE id=3');
            check(westy_case_verdict_context($p,$w,'script_signal')===[] && westy_case_check_record($p,$w,'script_signal')===null,
                'original tenant loses its signal and related restart alerts on a moved device');
        } finally { $p->rollBack(); }
        continue;
    }
    $reason=match($scenario){'third'=>'seen_repeated','fresh_restart'=>'watched','missing','foreign','stale_restart'=>'restart_check_missing','rename'=>'other_restart_reason',default=>$scenario};
    $closed=in_array($reason,['deferred','watched'],true);
    westy_queue_tick($p);
    $w=$workflow(); $payload=json_decode($w['pending_payload'],true,32,JSON_THROW_ON_ERROR);
    check($payload['summary']===westy_case_verdict_sentence($reason,'restart_signal') &&
        $payload['action']===($closed?'close_no_action':'escalate'),'one fixed disposition for '.$scenario);
    if ($closed) {
        check(queue_item($q)['status']==='seen' && (int)$payload['job_id']===(int)$probe['job_id']
            && $payload['verification_method']==='agent_read_only_check','seen ticket and the read-only proof');
        westy_workflow_reconcile($p,$session());
        westy_workflow_seen_outbox($p);
        check($workflow()['remote_state']==='closed_no_action' && $workflow()['pending_payload']===null && count($signalCloses)===1
            && $signalCloses[0]['evidence_sha256']===$payload['evidence_sha256'] && queue_item($q)['status']==='seen',
            'one accepted seen close carries the proof from the read-only job');
    } else {
        $entries=array_column(westy_case_log_rows($p,$w['id']),null,'step_key');
        $handoff=$entries['event:'.$payload['event_key']]??null;
        check(($handoff['cause_code']??null)==='escalation:'.$reason && westy_case_log_wire_cause($handoff)==='unknown',
            'the local handoff records the exact cause and keeps it private for '.$scenario);
        westy_queue_tick($p); westy_queue_tick($p);
        check(queue_item($q)['status']==='needs_human','ordinary handoff for '.$scenario);
    }
    check((int)$p->query("SELECT COUNT(*) FROM alerts WHERE agent_id=3 AND id=100 AND status='open'")->fetchColumn()===1
        && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1 && westy_repair_current_attempt($p,$w)===null,
        'signal stays open and only the diagnostic job exists');
}
unset($GLOBALS['queue_handoff_receiver']);
echo "Reviewed service and restart signal verdicts and handoffs passed.\n";
