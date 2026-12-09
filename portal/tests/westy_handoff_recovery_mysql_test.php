<?php
/** Real case, queue, monitoring and tenant tables. Only the ticket system is simulated. */
declare(strict_types=1);
define('WESTY_HANDOFF_RECOVERY_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_self_recovery_mysql_test.php';
$begin=$pass;

$handedOff=static function(string $rule='mem',string $reason='needs_human',string $summary='Technician review requested.',?array $closedCase=null)
    use ($p,$closed):array {
    [$queue,$sid,$working]=$closedCase??$closed($rule);
    mp_active_tenant_write($p,1,static fn()=>westy_workflow_enqueue($p,$working,'escalate',$summary));
    $w=westy_workflow_deliver($p,$sid);
    check($w['remote_state']==='needs_human' && (int)$w['remote_version']===(int)$working['remote_version']+1,'escalation receipted');
    westy_queue_finish_item($p,queue_item($queue),'needs_human',$reason);
    $p->prepare('UPDATE westy_alert_queue_items SET finished_at=UTC_TIMESTAMP()-INTERVAL 45 MINUTE WHERE tenant_id=1 AND session_id=?')
        ->execute([$sid]);
    westy_queue_tick($p);
    return [$queue,$sid,$w];
};

// These checks use only base-branch operations and can run independently with --preflight.
[$q,$sid,$w]=$handedOff();
$sealed=(int)$w['log_sealed_seq'];
check($sealed>0 && westy_case_log_verify($w['id'],westy_case_log_rows($p,$w['id']),$sealed,$w['log_sha256']),'original handoff is sealed');
$finding=westy_case_log_step($p,$w['id'],'test:handoff:finding','finding','Synthetic monitoring observation.',['system'=>true]);
check(($finding['kind']??null)==='finding' && westy_case_log_seal($p,$w)===true,'append and reseal a handed-off case');
$fresh=westy_workflow_for_session($p,$sid);
check((int)$fresh['log_sealed_seq']>$sealed && westy_case_log_verify($w['id'],westy_case_log_rows($p,$w['id']),
    (int)$fresh['log_sealed_seq'],$fresh['log_sha256']),'new checkpoint covers the appended finding');
$finished=queue_item($q)['finished_at'];
$changed=tenant_query($p,"UPDATE westy_alert_queue_items SET status='seen',reason='self_recovered_handoff'
    WHERE tenant_id=? AND session_id=? AND agent_id=? AND status='needs_human'",[1,$sid,$w['agent_id']]);
check($changed->rowCount()===1 && queue_item($q)['finished_at']===$finished,'finished handoff accepts seen and retains its timestamp');
if (in_array('--preflight',$argv,true)) return;

$status=static function(array $w,array $changes=[],?array $request=null):array {
    $request??=westy_continuation_request($w);
    $identity=array_intersect_key($request,array_flip(['schema_version','action','event_key','workflow_key','tenant_slug','customer_id','alert_key']));
    return array_replace_recursive($identity+['ok'=>true,'state'=>'needs_human','version'=>(int)$w['remote_version'],'replayed'=>false,
        'receipt_id'=>null,'ticket_id'=>(int)$w['ticket_id'],'ticket_url'=>$w['ticket_url'],'binding'=>['client_id'=>1,'status'=>'active'],
        'ticket'=>['status'=>'open','client_id'=>1,'assignee_id'=>1,'merged_into_id'=>null,'resolved_at'=>null],
        'pending_grant'=>null,'accepted_continuation'=>null],$changes);
};
$events=static function(array $w) use ($p):array {
    $q=$p->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_handoff_recovery'
        AND detail LIKE ? ORDER BY id");
    $q->execute([$w['tenant_id'],$w['agent_id'],'workflow='.$w['id'].' %']);
    return array_map(static fn($detail)=>explode(' event=',$detail,2)[1],$q->fetchAll(PDO::FETCH_COLUMN));
};
$visit=static function(array $w,array $changes=[],bool $allowTakeback=false) use ($p,$status):array {
    $sender=static function(string $body) use ($w,$changes,$status):array {
        $request=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        check($request['action']==='status' && $request['schema_version']===2,'continuation sends only fresh v2 status');
        return $status($w,$changes,$request);
    };
    return westy_continuation_step($p,$w['id'],$sender,$allowTakeback);
};
$pending=static fn(int $sid):?array=>json_decode(westy_workflow_for_session($p,$sid)['pending_payload']??'null',true,32,JSON_THROW_ON_ERROR);
$due=static fn(int $sid)=>tenant_query($p,'UPDATE westy_alert_workflows SET next_attempt_at=NULL WHERE tenant_id=? AND session_id=?',[1,$sid]);
$accept=static function(array $w,string $action='close_self_recovered'): Closure {
    return static function(string $body) use ($w,$action):array {
        $r=json_decode($body,true,32,JSON_THROW_ON_ERROR);
        check($r['action']===$action && $r['schema_version']===1,'deliver the expected v1 event');
        return array_intersect_key($r,array_flip(['event_key','action','workflow_key','tenant_slug','customer_id','alert_key']))
            +['ok'=>true,'state'=>'closed_self_recovered','version'=>(int)$w['remote_version']+1,'replayed'=>false,
                'receipt_id'=>$action==='status'?null:$r['event_key'],'ticket_id'=>(int)$w['ticket_id'],'ticket_url'=>$w['ticket_url']];
    };
};
foreach (['mem','baseline:cpu'] as $rule) {
    [$q,$sid,$w]=$handedOff($rule,$rule==='mem'?'needs_human':'time_limit');
    $finished=queue_item($q)['finished_at'];
    $monitor($rule,31);
    check($visit($w)===['state'=>'handoff_recovery','result'=>'queued'],'queue even without take-back budget '.$rule);
    $request=$pending($sid);
    check(count($request)===16 && $request['action']==='close_self_recovered' && $request['verification_method']==='alert_self_recovery_after_handoff'
        && $request['expected_version']===(int)$w['remote_version'] && $request['job_id']===null && $request['job_completed_at']===null
        && $request['assignee_id']===null,'frozen facts '.$rule);
    $applied=westy_workflow_reconcile($p,westy_diag_session_get($p,1,$sid),$accept($w));
    $item=queue_item($q);
    check($applied['remote_state']==='closed_self_recovered' && $applied['pending_payload']===null && $item['status']==='seen'
        && $item['reason']==='self_recovered_handoff' && $item['finished_at']===$finished,'accepted close settles only this item');
    $found=array_values(array_filter(westy_case_log_rows($p,$w['id']),static fn($row)=>$row['step_key']==='close:self_recovered_handoff'));
    check(count($found)===1 && $found[0]['evidence_sha256']===$request['evidence_sha256'],'one finding binds the ticket evidence');
    mp_active_tenant_write($p,1,static fn()=>westy_handoff_recovery_settle($p,$w));
    $basis=$rule==='mem'?'threshold':'baseline';
    check($events($w)===['queued basis='.$basis.' window_min=30','closed'],'atomic and idempotent settlement');
}
[$q,$sid,$w]=$handedOff();
$monitor('mem',10);
for ($i=0;$i<3;$i++) check(($visit($w,[],true)['result']??null)==='waiting','wait through a short window');
check($pending($sid)===null && !$events($w),'waiting writes no event or audit');
$p->prepare("UPDATE alerts SET status='open',resolved_at=NULL WHERE id=? AND agent_id=?")->execute([$w['alert_id'],$w['agent_id']]);
check($visit($w,[],true)['state']==='waiting' && !$events($w) && $pending($sid)===null,'reopened alert returns to take-back backoff');
[$q,$sid,$w]=$handedOff('baseline:cpu');
$monitor('baseline:cpu',31,56);
check(($visit($w)['result']??null)==='waiting' && $pending($sid)===null && !$events($w),'elevated baseline waits');

foreach (['execution_unknown','permission_changed','approval_denied'] as $reason) {
    [$q,$sid,$w]=$handedOff('mem',$reason); $monitor('mem',31);
    $visit($w); $visit($w);
    check($events($w)===['final reason=case_changed'] && $pending($sid)===null,'ineligible finished item '.$reason);
}
foreach ([WESTY_WORKFLOW_CLEARED_SUMMARY,WESTY_WORKFLOW_RECURRING_SUMMARY,WESTY_SELF_RECOVERY_REVIEW_SUMMARY] as $summary) {
    [$q,$sid,$w]=$handedOff('mem','needs_human',$summary);
    if ($summary===WESTY_SELF_RECOVERY_REVIEW_SUMMARY)
        mp_audit_write($p,1,null,(int)$w['agent_id'],'westy_session_closed','session='.$sid.' cause=closed:alert_cleared','',true);
    $monitor('mem',31);
    $visit($w);
    check($events($w)===['final reason=cleared_before_handoff'] && $pending($sid)===null,
        'an intentional review stays with the technician even if monitoring records a later resolution');
}
foreach (['cleared_before_handoff','server','archived','stop','stopped_queue','foreign_job','terminal_open','remote_open','acked','manual','rule'] as $block) {
    [$q,$sid,$w]=$handedOff(); $monitor('mem',$block==='cleared_before_handoff'?46:31);
    switch ($block) {
        case 'server': $p->exec("UPDATE agents SET os_name='Windows Server' WHERE tenant_id=1 AND id=3"); break;
        case 'archived': $p->exec('UPDATE agents SET is_archived=1 WHERE tenant_id=1 AND id=3'); break;
        case 'stop': $GLOBALS['CONFIG']['ai_staff']=['enabled'=>false]; break;
        case 'stopped_queue': tenant_query($p,"UPDATE westy_alert_queues SET status='stopped' WHERE tenant_id=? AND id=?",[1,$q['id']]); break;
        case 'foreign_job': sr_history_job($p,'powershell',40*60); break;
        case 'terminal_open': case 'remote_open':
            $p->prepare("INSERT INTO audit_log(tenant_id,agent_id,action,detail,created_at)
                VALUES(?,?,?,'sr fixture',UTC_TIMESTAMP()-INTERVAL 40 MINUTE)")->execute([1,$w['agent_id'],$block]); break;
        case 'acked': $p->exec('UPDATE alerts SET acked_by=1 WHERE id=100 AND agent_id=3'); break;
        case 'manual': mp_audit_write($p,1,1,3,'alert_resolve','alert#'.$w['alert_id'],'',true); break;
        case 'rule': $p->exec("UPDATE alerts SET rule_key='disk_pct' WHERE id=100 AND agent_id=3"); break;
    }
    try {
        westy_handoff_recovery_step($p,$w,$status($w));
        $reason=match ($block) {
            'server','archived','stop','stopped_queue'=>'device_unavailable','foreign_job'=>'change_or_intervention',
            'acked','manual'=>'not_monitoring_resolution','terminal_open','remote_open'=>'remote_work_unproven',default=>$block,
        };
        check($pending($sid)===null && $events($w)===($block==='rule'?[]:['final reason='.$reason]),'block '.$block);
    } finally {
        if ($block==='stop') unset($GLOBALS['CONFIG']['ai_staff']);
        if ($block==='server') $p->exec("UPDATE agents SET os_name='Windows 11' WHERE tenant_id=1 AND id=3");
        if ($block==='archived') $p->exec('UPDATE agents SET is_archived=0 WHERE tenant_id=1 AND id=3');
    }
}

// A standing ignore closes an alert without an alert_resolve audit entry. Compare against its historical interval.
require_once $root.'/lib/alert_ignore.php';
foreach (['working','needs_human'] as $entry) {
    foreach ([
        ['device',1,-1,null,true],['client',1,0,null,true],['device',1,-2,0,true],['client',1,-2,1,true],
        ['device',1,1,null,false],['client',1,1,null,false],['client',1,-2,-1,false],
        ['device',2,-1,null,false],['client',2,-1,null,false],['once',1,-1,null,false],
    ] as [$scope,$tenant,$created,$restored,$blocks]) {
        [$q,$sid,$w]=$entry==='working'?$closed():$handedOff();
        $monitor('mem',31);
        $item=queue_item($q); $resolved=westy_workflow_alert($p,(int)$w['alert_id'])['resolved_at'];
        $at=static fn(int $delta):string=>gmdate('Y-m-d H:i:s',westy_workflow_utc($resolved)+$delta);
        $p->prepare('INSERT INTO alert_ignores(tenant_id,scope,agent_id,client_id,alert_id,rule_key,created_by,created_at)
            VALUES(?,?,?,?,?,?,1,?)')->execute([$tenant,$scope,$scope==='client'?null:$w['agent_id'],
                $scope==='client'?$item['client_id']:null,$scope==='once'?$w['alert_id']:null,'mem',$at($created)]);
        $ignore=(int)$p->lastInsertId();
        try {
            if ($blocks) {
                $p->prepare("UPDATE alerts SET status='open',resolved_at=NULL WHERE id=? AND agent_id=?")->execute([$w['alert_id'],$w['agent_id']]);
                check(mp_active_tenant_write($other,1,static fn()=>alert_ignore_resolve_matching($other,1,$resolved,$ignore))===1,
                    'standing decision quietly resolved the fixture alert');
            }
            if ($restored!==null) $p->prepare('UPDATE alert_ignores SET restored_at=? WHERE tenant_id=? AND id=?')->execute([$at($restored),$tenant,$ignore]);
            $f=westy_self_recovery_facts($p,$w,time(),$entry);
            $decision=$entry==='working'?westy_self_recovery_decide($f,westy_self_recovery_policy(),time())
                :westy_handoff_recovery_decide($f,true,westy_self_recovery_policy(),time());
            check($blocks?$decision===['decision'=>$entry==='working'?'none':'final','reason'=>'not_monitoring_resolution']:$decision['decision']==='close',
                $entry.' historical '.$scope.' ignore '.json_encode([$tenant,$created,$restored]));
            if ($entry==='working') westy_self_recovery_step($p,westy_diag_session_get($p,1,$sid),$w);
            else westy_handoff_recovery_step($p,$w,$status($w));
            $outbox=$pending($sid);
            check($blocks?$outbox===null:($outbox['verification_method']??null)===($entry==='working'?'alert_self_recovery':WESTY_HANDOFF_RECOVERY_METHOD),
                'ignore interval controls the actual '.$entry.' outbox');
        } finally { $p->prepare('DELETE FROM alert_ignores WHERE tenant_id=? AND id=?')->execute([$tenant,$ignore]); }
    }
}

foreach (['human_owned','version','in_progress','assignee_grant'] as $kind) {
    [$q,$sid,$w]=$handedOff(); $monitor('mem',31);
    $touch=match ($kind) {
        'human_owned'=>['state'=>'human_owned'],'version'=>['version'=>(int)$w['remote_version']+1],
        'in_progress'=>['ticket'=>['status'=>'in_progress']],
        'assignee_grant'=>['pending_grant'=>['grant_key'=>westy_workflow_uuid(),'assignee_id'=>1,
            'expected_version'=>(int)$w['remote_version'],'created_at'=>gmdate('Y-m-d\TH:i:s\Z')]],
    };
    westy_handoff_recovery_step($p,$w,$status($w,$touch));
    westy_handoff_recovery_step($p,$w,$status($w));
    check($events($w)===['final reason=ticket_touched'] && $pending($sid)===null,'fresh status prevents closure at this version');
}
foreach (['ticket_touched','binding_changed','not_needs_human','recovered_before_handoff','other'] as $code) {
    [$q,$sid,$w]=$handedOff(); $monitor('mem',31); $visit($w);
    $after=westy_workflow_deliver($p,$sid,static fn()=>['ok'=>false,'error'=>'close_self_recovered_refused','code'=>$code]);
    $visit($w,[],true);
    check($events($w)===['queued basis=threshold window_min=30','refused code='.$code] && $pending($sid)===null
        && (int)$after['attempts']===0 && $after['last_error']===null && $after['remote_state']==='needs_human'
        && queue_item($q)['status']==='needs_human','definite refusal stays with technician '.$code);
}
[$q,$sid,$w]=$handedOff(); $monitor('mem',31); $visit($w);
westy_workflow_deliver($p,$sid,static fn()=>['ok'=>false,'error'=>'close_after_handoff_unsupported']);
check(($visit($w)['result']??null)==='held' && $pending($sid)===null
    && $events($w)===['queued basis=threshold window_min=30','unsupported'],'422 holds this handoff');
[$q,$sid,$next]=$handedOff(); $monitor('mem',31);
check(($visit($next)['result']??null)==='held' && !$events($next),'422 also holds another case in the tenant');
$p->prepare("UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 6 HOUR WHERE tenant_id=1 AND action='westy_handoff_recovery' AND detail LIKE ?")
    ->execute(['workflow='.$w['id'].' % event=unsupported']);
check(($visit($next)['result']??null)==='queued','one new event after the six-hour hold');
$heldBody=westy_workflow_for_session($p,$sid)['pending_payload'];
mp_audit_write($p,1,null,(int)$w['agent_id'],'westy_handoff_recovery',westy_handoff_recovery_prefix($w).'unsupported','',true);
$held=westy_workflow_deliver($p,$sid,static fn()=>throw new RuntimeException('Sent another queued close during tenant hold'));
check($held['pending_payload']===$heldBody && (int)$held['attempts']===0 && $held['next_attempt_at']>gmdate('Y-m-d H:i:s'),
    'a second already-queued close keeps its bytes and retry budget until the tenant hold expires');
$p->prepare("UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 6 HOUR WHERE tenant_id=1 AND action='westy_handoff_recovery' AND detail LIKE ?")
    ->execute(['workflow='.$w['id'].' % event=unsupported']);
$due($sid);
check(westy_workflow_deliver($p,$sid,$accept($next))['remote_state']==='closed_self_recovered','queued event resumes after tenant hold');

$takebackHandoff=static function(bool $withProbe) use ($p,$newCase,$issueS1,$claimClassic,$handedOff):array {
    [$queue,$sid,$working]=$newCase();
    // The successor queue checks its sponsor's personal Auto permission.
    $sponsor=(int)$queue['user_id'];
    westy_permission_set($p,$sponsor,'auto',$sponsor);
    if ($withProbe) {
        [$job]=$issueS1($queue,false);
        tenant_query($p,'UPDATE repair_executions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND
            WHERE tenant_id=? AND session_id=? AND agent_id=? AND job_id=?',[1,$sid,$working['agent_id'],$job]);
        check(!$claimClassic($job),'expired read-only probe is refused before pickup');
    }
    check(westy_diag_session_close($p,1,$sid,'done','No command was delivered.'),
        $withProbe?'close diagnostic with an expired probe':'close a diagnostic without a probe');
    $p->prepare('UPDATE westy_diag_sessions SET closed_at=UTC_TIMESTAMP()-INTERVAL 50 MINUTE WHERE tenant_id=1 AND id=?')->execute([$sid]);
    return $handedOff(closedCase:[$queue,$sid,$working]);
};
$takeBackReopened=static function(array $w,?array &$grant=null) use ($p,$status):array {
    $p->prepare("UPDATE alerts SET status='open',resolved_at=NULL WHERE agent_id=? AND id=?")->execute([$w['agent_id'],$w['alert_id']]);
    $GLOBALS['CONFIG']['westy_queue']['retry']['backoff_minutes']=[0,0];
    $grant=null;
    return westy_continuation_step($p,$w['id'],static function(string $body) use ($w,$status,&$grant):array {
        $r=westy_continuation_json($body);
        if ($r['action']==='takeback') {
            $grant=['issuer'=>'system','grant_key'=>$r['grant_key'],'assignee_id'=>1,'expected_version'=>$r['expected_version'],'created_at'=>$r['occurred_at']];
        } else {
            check($r['action']==='status','take-back checks current ticket status');
        }
        return $status($w,['pending_grant'=>$grant],$r);
    },true);
};
[,,$empty]=$takebackHandoff(false); $monitor('mem',31);
check(!$events($empty) && $takeBackReopened($empty)===['state'=>'not_ready','reason'=>'continuation_uncovered_execution'],
    'an empty execution history refuses take-back before any close attempt');

[,$sid,$control]=$takebackHandoff(true); $monitor('mem',31);
check(!$events($control) && $pending($sid)===null,'control handoff has never queued a recovery close');
$controlTakeback=$takeBackReopened($control);
check($controlTakeback===['state'=>'takeback','result'=>'granted'],
    'reopened control handoff takes back the case ('.json_encode($controlTakeback,JSON_THROW_ON_ERROR).')');

[,$sid,$w]=$takebackHandoff(true); $monitor('mem',31);
$readHistory=static fn(array $w):array=>mp_active_tenant_write($p,1,static fn()=>westy_continuation_history($p,$w));
$beforeCloseAttempts=$readHistory($w);
check(count($beforeCloseAttempts['executions'])===1 && count($beforeCloseAttempts['probes'])===1
    && (int)$beforeCloseAttempts['executions'][0]['job_id']===(int)$beforeCloseAttempts['probes'][0]['job_id']
    && $beforeCloseAttempts['executions'][0]['refused_at']!==null && $beforeCloseAttempts['executions'][0]['delivered_at']===null,
    'take-back covers one undelivered probe before any close attempt');
$stale=static fn()=>['ok'=>false,'error'=>'close_self_recovered_stale'];
$keys=[];
for ($i=1;$i<=3;$i++) {
    check(($visit($w)['result']??null)==='queued','fresh status authorizes event '.$i);
    $keys[]=$pending($sid)['event_key'];
    $after=westy_workflow_deliver($p,$sid,$stale);
    check($after['pending_payload']===null && (int)$after['attempts']===0,'stale event released without escalation');
}
$visit($w);
$steps=array_column(westy_case_log_rows($p,$w['id']),'step_key');
check(count(array_unique($keys))===3 && in_array('close:self_recovered_handoff:retry2',$steps,true)
    && in_array('close:self_recovered_handoff:retry3',$steps,true) && in_array('final reason=close_limit',$events($w),true)
    && $pending($sid)===null,'three distinct events at one escalation version');
check($readHistory($w)===$beforeCloseAttempts,'three stale close events preserve the original continuation history');
// The actual take-back and resume driver starts a new session after the original alert reopens.
$grant=null;
$takeback=$takeBackReopened($w,$grant);
check($takeback===['state'=>'takeback','result'=>'granted'],
    'reopened alert takes back the case ('.json_encode($takeback,JSON_THROW_ON_ERROR).')');
check($takeback===$controlTakeback,'take-back is identical with or without exhausted close attempts');
$accepted=null;
$exchange=static function(string $body) use ($w,$status,$grant,&$accepted):array {
    $r=westy_continuation_json($body);
    if ($r['action']==='resume') {
        check($r['grant_key']===$grant['grant_key'] && $r['expected_version']===(int)$w['remote_version'],'resume uses the granted handoff version');
        $receipt=array_intersect_key($r,array_flip(['schema_version','action','event_key','workflow_key','tenant_slug','customer_id','alert_key','grant_key','continuation_key']))
            +['ok'=>true,'ticket_id'=>(int)$w['ticket_id'],'ticket_url'=>$w['ticket_url'],'version'=>$r['expected_version']+1,'state'=>'working',
                'receipt_id'=>$r['event_key'],'replayed'=>false,'accepted_at'=>$r['occurred_at'],'request_sha256'=>hash('sha256',$body)];
        $accepted=array_intersect_key($receipt,array_flip(['grant_key','continuation_key','event_key','version','accepted_at','request_sha256']))+['original_receipt'=>$receipt];
        return $receipt;
    }
    return $status($w,$accepted===null?['pending_grant'=>$grant]:['version'=>$accepted['version'],'state'=>'working','pending_grant'=>null,
        'ticket'=>['assignee_id'=>null,'status'=>'in_progress'],'accepted_continuation'=>$accepted],$r);
};
$active=westy_continuation_step($p,$w['id'],$exchange,true);
check($active['state']==='active' && $active['session_id']!==$sid,'accepted take-back creates a fresh session');
$newSid=$active['session_id'];
$working=westy_workflow_for_session($p,$newSid);
check(westy_diag_session_close($p,1,$newSid,'done','No repair was needed.'),'new session finishes without changing the computer');
westy_workflow_enqueue($p,$working,'escalate','A later technician handoff.');
$again=westy_workflow_deliver($p,$newSid);
westy_queue_finish_item($p,westy_queue_item_for_session($p,$newSid),'needs_human','needs_human');
$p->prepare('UPDATE westy_alert_queue_items SET finished_at=UTC_TIMESTAMP()-INTERVAL 45 MINUTE WHERE tenant_id=1 AND session_id=?')->execute([$newSid]);
$monitor('mem',31);
check(($visit($again)['result']??null)==='queued' && $pending($newSid)['expected_version']===(int)$again['remote_version'],
    'new handoff can record a separate finding despite the earlier version limit');
$after=westy_workflow_deliver($p,$newSid,$accept($again));
check($after['remote_state']==='closed_self_recovered' && westy_queue_item_for_session($p,$sid)['status']==='needs_human'
    && westy_queue_item_for_session($p,$newSid)['reason']==='self_recovered_handoff','only the new session handoff settles');
[$q,$sid,$w]=$handedOff(); $monitor('mem',31); $visit($w);
westy_workflow_deliver($p,$sid,$stale);
$visit($w,['state'=>'human_owned','version'=>(int)$w['remote_version']+1]);
check($events($w)===['queued basis=threshold window_min=30','stale','final reason=ticket_touched'],'fresh status after version conflict');

foreach ([0,500,503] as $http) {
    [$q,$sid,$w]=$handedOff(); $monitor('mem',31); $visit($w);
    $sent=[];
    $retry=static function(string $body) use (&$sent,$http):array {
        $sent[]=$body;
        return ['ok'=>false,'error'=>'handoff_http_'.$http];
    };
    for ($n=1;$n<=5;$n++) {
        $due($sid); $after=westy_workflow_deliver($p,$sid,$retry);
        check((int)$after['attempts']===($n===5?0:$n) && $after['last_error']===($n===5?null:'handoff_retry_pending')
            && $after['pending_payload']===($n===5?null:$sent[0]),'bounded delivery failure '.$n);
    }
    check(count($sent)===5 && count(array_unique($sent))===1 && $events($w)===['queued basis=threshold window_min=30','abandoned']
        && queue_item($q)['status']==='needs_human','same bytes retried without operator hold for '.$http);
}
[$q,$sid,$w]=$handedOff(); $monitor('mem',31); $visit($w);
$first=westy_workflow_for_session($p,$sid)['pending_payload'];
westy_workflow_deliver($p,$sid,static fn()=>['ok'=>false,'error'=>'handoff_http_503']);
$p->exec('UPDATE agent_metric_samples SET sampled_at=sampled_at-INTERVAL 8 MINUTE WHERE agent_id=3'); $due($sid);
$waiting=westy_workflow_deliver($p,$sid,static fn()=>throw new RuntimeException('Sent without fresh monitoring'));
check($waiting['pending_payload']===$first && (int)$waiting['attempts']===1 && $waiting['next_attempt_at']>gmdate('Y-m-d H:i:s'),
    'a temporary gap in monitoring preserves the event already tried on a 503');
$p->exec('UPDATE agent_metric_samples SET sampled_at=sampled_at+INTERVAL 8 MINUTE WHERE agent_id=3'); $due($sid);
$accepted=$accept($w);
$after=westy_workflow_deliver($p,$sid,static function(string $body) use ($first,$accepted):array {
    check($body===$first,'fresh samples retry exactly the original event bytes');
    return $accepted($body);
});
check($after['remote_state']==='closed_self_recovered' && $events($w)===['queued basis=threshold window_min=30','closed'],
    'waiting for samples uses one distinct event and one settlement');
[$q,$sid,$w]=$handedOff(); $monitor('mem',31); $visit($w);
westy_workflow_deliver($p,$sid,static fn()=>['ok'=>false,'error'=>'handoff_http_0']);
$p->exec("UPDATE alerts SET status='open',resolved_at=NULL WHERE id=100 AND agent_id=3"); $due($sid);
$after=westy_workflow_deliver($p,$sid,static fn()=>throw new RuntimeException('Reopened proof was sent'));
check($after['pending_payload']===null && (int)$after['attempts']===0,'uncertain event discarded when proof changes');
$observed=['state'=>'closed_self_recovered','version'=>(int)$w['remote_version']+1,'ticket'=>['status'=>'resolved','resolved_at'=>gmdate('Y-m-d\TH:i:s\Z')]];
check(($visit($w,$observed)['result']??null)==='reconciling' && $pending($sid)['action']==='status','closed remote receipt reconciles even after reopening');
$after=westy_workflow_deliver($p,$sid,$accept($w,'status'));
check($events($w)===['queued basis=threshold window_min=30','discarded','reconcile','closed']
    && $after['remote_state']==='closed_self_recovered' && queue_item($q)['reason']==='self_recovered_handoff','v1 status settles lost acceptance');

foreach ([['after_handoff'=>false],['enabled'=>false]] as $switch) {
    [$q,$sid,$w]=$handedOff(); $monitor('mem',31);
    $GLOBALS['CONFIG']['westy_workflow']['self_recovered']=$switch;
    $visit($w);
    check($pending($sid)===null && !$events($w),'disabled hook keeps the handoff');
    unset($GLOBALS['CONFIG']['westy_workflow']['self_recovered']); $visit($w);
    $GLOBALS['CONFIG']['westy_workflow']['self_recovered']=$switch;
    westy_workflow_deliver($p,$sid,static fn()=>throw new RuntimeException('Disabled method was sent'));
    check($pending($sid)===null && $events($w)===['queued basis=threshold window_min=30','discarded'],'switch also stops a pending close');
    [$q,$sid,$working]=$closed(); $monitor('mem',31);
    $GLOBALS['CONFIG']['westy_workflow']['self_recovered']=$switch;
    $receive(); westy_queue_tick($p);
    check(count($actions('close_self_recovered'))===(isset($switch['enabled'])?0:1),'independent working-state switch');
}

[$q,$sid,$w]=$handedOff(); $monitor('mem',31);
$grant=['issuer'=>'system','grant_key'=>westy_workflow_uuid(),'assignee_id'=>1,'expected_version'=>(int)$w['remote_version'],
    'created_at'=>gmdate('Y-m-d\TH:i:s\Z')];
try { $visit($w,['pending_grant'=>$grant]); $unbound=false; }
catch (WestyTakebackUnbound) { $unbound=true; }
check($unbound && !$events($w) && $pending($sid)===null,'system grant goes through the existing grant handler ahead of recovery');

$f=westy_self_recovery_facts($p,$w,time(),'needs_human');
$sha=westy_handoff_recovery_proof($f,30)['evidence_sha256'];
$p->beginTransaction();
try {
    $p->exec('UPDATE agent_metric_samples SET sampled_at=sampled_at-INTERVAL 1 SECOND WHERE agent_id=3');
    check(!westy_handoff_recovery_close($p,$w,$status($w),$sha) && !$events($w) && $pending($sid)===null,'locked preview digest must still match');
} finally { $p->rollBack(); }
$p->beginTransaction();
try {
    $otherId=westy_workflow_uuid(); $otherCustomer=westy_workflow_uuid();
    $p->prepare('INSERT INTO clients(id,tenant_id,suite_customer_id) VALUES(700,2,?)')->execute([$otherCustomer]);
    $p->exec('UPDATE agents SET client_id=700 WHERE tenant_id=2 AND id=2');
    $p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,status,opened_at,resolved_at)
        VALUES(500,2,'mem','mem','resolved',UTC_TIMESTAMP()-INTERVAL 90 MINUTE,UTC_TIMESTAMP()-INTERVAL 31 MINUTE)");
    $p->prepare("INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,status,workflow_key,closed_at)
        VALUES(2,3,2,'done',?,UTC_TIMESTAMP()-INTERVAL 45 MINUTE)")->execute([$otherId]);
    $otherSid=(int)$p->lastInsertId();
    $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,session_id,agent_id,alert_id,tenant_slug,customer_id,remote_state,remote_version)
        VALUES(?,2,?,2,500,'other',?,'needs_human',2)")->execute([$otherId,$otherSid,$otherCustomer]);
    $otherW=array_replace($w,['tenant_id'=>2,'tenant_slug'=>'other','customer_id'=>$otherCustomer,'id'=>$otherId,
        'session_id'=>$otherSid,'agent_id'=>2,'alert_id'=>500]);
    check(westy_self_recovery_facts($p,$otherW,time(),'needs_human')===null && !westy_handoff_recovery_close($p,$otherW,$status($otherW),$sha),
        'tenant A cannot queue from tenant B workflow');
    foreach (['id','session_id','agent_id','alert_id'] as $field) {
        check(westy_self_recovery_facts($p,array_replace($w,[$field=>$otherW[$field]]),time(),'needs_human')===null,'foreign '.$field.' cannot bind');
    }
    $p->exec('SAVEPOINT before_foreign_samples');
    $p->exec('UPDATE agent_metric_samples SET agent_id=2 WHERE agent_id=3');
    check(!westy_handoff_recovery_close($p,$w,$status($w),$sha),'foreign samples cannot complete this case');
    $p->exec('ROLLBACK TO SAVEPOINT before_foreign_samples');
    $p->prepare('UPDATE westy_alert_queue_items SET tenant_id=2 WHERE tenant_id=1 AND session_id=?')->execute([$sid]);
    check(!westy_handoff_recovery_close($p,$w,$status($w),$sha) && !$events($w) && !$events($otherW) && $pending($sid)===null,
        'foreign queue item supplies no proof or write');
} finally { $p->rollBack(); }

// At a configured limit of two, one prior close of each kind keeps the third case with its technician.
foreach (['close:self_recovered','close:self_recovered_handoff'] as $i=>$step) {
    $alert=400+$i;
    $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,status,opened_at)
        VALUES(?,3,'mem','mem','open',UTC_TIMESTAMP()-INTERVAL 3 DAY)")->execute([$alert]);
    $oldSid=westy_diag_session_create($p,1,1,3,'Prior synthetic alert','auto');
    $prior=westy_workflow_attach($p,$oldSid,westy_workflow_alert($p,$alert));
    tenant_query($p,"UPDATE westy_alert_workflows SET remote_state='closed_self_recovered',remote_version=3,pending_payload=NULL WHERE tenant_id=? AND id=?",[1,$prior['id']]);
    $p->prepare("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 2 DAY WHERE agent_id=3 AND id=?")->execute([$alert]);
    westy_diag_session_close($p,1,$oldSid,'done','Prior observation.');
    $opts=['system'=>true];
    if ($i===0) $opts['occurred_at']=gmdate('Y-m-d\TH:i:s\Z',time()-8*86400);
    check(westy_case_log_step($p,$prior['id'],$step,'finding','Monitoring clear.',$opts)!==null,'prior close finding '.$step);
    if ($i===0) check(westy_case_log_step($p,$prior['id'],$step.':retry','finding','Monitoring still clear.',['system'=>true])!==null,
        'working retry falls inside the weekly window');
}
$GLOBALS['CONFIG']['westy_workflow']['self_recovered']=['repeat_limit'=>2];
$visit($w); $visit($w);
check($events($w)===['final reason=repeated'] && $pending($sid)===null,'both accepted kinds count once toward the weekly limit');

[$q,$sid,$w]=$handedOff(); $monitor('mem',31); $visit($w);
$frozen=$pending($sid);
$frozen['customer_id']=westy_workflow_uuid();
tenant_query($p,'UPDATE westy_alert_workflows SET pending_payload=? WHERE tenant_id=? AND id=?',[json_encode($frozen),1,$w['id']]);
$after=westy_workflow_deliver($p,$sid,static fn()=>throw new RuntimeException('Sent a close with another customer binding'));
check($after['pending_payload']===null && $events($w)===['queued basis=threshold window_min=30','discarded'],'rebind frozen identity before sending');

// Prepare actual client Stop and hardware tables used by the production readers in this disposable fixture.
$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
mp_test_execute_sql_file($p,mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'));
[$q,$sid,$w]=$handedOff(); $monitor('mem',31);
$p->prepare('UPDATE client_autonomy_policies SET stopped_at=UTC_TIMESTAMP() WHERE tenant_id=? AND client_id=?')->execute([1,queue_item($q)['client_id']]);
check(westy_queue_client_paused($p,(int)queue_item($q)['client_id']),'fixture paused the case client');
$visit($w);
check($events($w)===['final reason=device_unavailable'] && $pending($sid)===null,'paused client keeps the ticket');
$p->exec('UPDATE client_autonomy_policies SET stopped_at=NULL WHERE tenant_id=1');
[$q,$sid,$w]=$handedOff(); $monitor('mem',31);
$issue=westy_workflow_uuid();
$p->prepare("INSERT INTO westy_hardware_issues(issue_key,tenant_id,workflow_id,constraint_code,decision_revision,decision_code,
    decision_basis,decision_reason,decision_sha256,created_at,updated_at)
    VALUES(?,1,?,'memory_capacity',1,'component_upgrade','technician_assessment','Synthetic assessment.',REPEAT('a',64),UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$issue,$w['id']]);
$addFinding=static function() use ($p,$w,$issue):void {
    $p->prepare("INSERT INTO westy_hardware_findings(finding_key,tenant_id,workflow_id,issue_key,decision_revision,device_binding_key,
        evidence_sha256,source_job_id,evidence_json,pending_payload,delivery_state,created_at)
        VALUES(?,1,?,?,1,REPEAT('a',64),REPEAT('b',64),1,'{}','{}','needs_operator',UTC_TIMESTAMP())")
        ->execute([westy_workflow_uuid(),$w['id'],$issue]);
};
$p->beginTransaction();
try {
    $addFinding();
    $f=westy_self_recovery_facts($p,$w,time(),'needs_human');
    check($f['hardware_outcome']===true && westy_handoff_recovery_decide($f,true,westy_self_recovery_policy(),time())['decision']==='final',
        'hardware outcome excludes a new close');
} finally { $p->rollBack(); }
$visit($w); $addFinding();
$after=westy_workflow_reconcile($p,westy_diag_session_get($p,1,$sid),static fn()=>throw new RuntimeException('Hardware case sent a close'));
check($after['pending_payload']===null && $events($w)===['queued basis=threshold window_min=30','discarded'],'later hardware finding discards a frozen close');
printf("After-handoff recovery MySQL: %d checks passed.\n",$pass-$begin);
