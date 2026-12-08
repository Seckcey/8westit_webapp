<?php
/** Closed service identities, check evidence and recipe contracts. No database or application config. */
declare(strict_types=1);
require_once __DIR__.'/../lib/repair_recipes.php';
require_once __DIR__.'/../lib/script_catalog_pins.php';

function wu_expect(bool $ok, string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

$catalog = array_column(mp_builtin_script_catalog(), null, 'key');
$bodies = [];
foreach (['wuauserv','BITS'] as $name) {
    foreach (['diag','fix','undo'] as $operation) {
        $key = $operation.'_update_service_'.strtolower($name);
        $entry = $catalog[$key] ?? null;
        wu_expect($entry !== null, "Missing $key");
        $bodies[$name][$operation] = $entry['body'];
        wu_expect(hash('sha256', $entry['body']) === (MP_SCRIPT_CATALOG_PINS[$key] ?? null), "Pin for $key");
        wu_expect($entry['category'] === ($operation === 'diag' ? 'diagnostics' : 'remediation')
            && $entry['risk_level'] === ($operation === 'diag' ? 'low' : 'medium'), "Classification for $key");
        $profile = $catalog['fix_restart_spooler']['self_heal'];
        $profile['triggers'] = [['rule_key'=>'svc_running:'.$name,'metric_key'=>'svc_running','instance'=>$name]];
        wu_expect(($entry['self_heal'] ?? null) === ($operation === 'fix' ? $profile : null), "Exact profile for $key");
    }
}
if (($argv[1] ?? '') === '--catalog') {
    echo json_encode($bodies, JSON_THROW_ON_ERROR);
    exit;
}
foreach (['wuauserv','BITS'] as $name) {
    $rule = 'svc_running:'.$name;
    $recipe = westy_repair_recipe($rule);
    wu_expect($recipe === ['catalog_key'=>'fix_update_service_'.strtolower($name),
        'title'=>$name === 'BITS' ? 'Background transfer service repair' : 'Windows Update service repair',
        'action_class'=>'C1','max_level'=>'auto','prestate_probe'=>'update_service_repair','rollback'=>'undo_update_service_'.strtolower($name),
        'service_code'=>'windows_update_repair','cause_code'=>'update_service_disabled','max_gap_seconds'=>120,'restart'=>false,
        'value_kind'=>'service_startable'], 'Exact recipe '.$rule);
    $values = ['name'=>$name,'status'=>'Stopped','start_type'=>'Disabled','workstation'=>true,'policy_managed'=>false];
    $json = json_encode($values, JSON_THROW_ON_ERROR);
    $pre = $values + ['action'=>'restore_start_type','reason'=>'disabled'];
    foreach (['check','prestate'] as $type) {
        $bytes = $type === 'check' ? $json : json_encode($pre, JSON_THROW_ON_ERROR);
        $marker = $type === 'check' ? 'MP-CHECK-V1 ' : 'MP-PRESTATE-V1 ';
        $parse = static fn($r,$s)=>$type === 'check' ? westy_case_check_parse('update_service',$r,$s)
            : westy_repair_prestate_parse($recipe,$r,$s);
        $result = $parse($rule,"\xEF\xBB\xBF\r\n".$marker.$bytes."\r\nPrivate detail");
        wu_expect($result === ['state'=>'captured','values'=>$type === 'check' ? $values : $pre,'json'=>$bytes,'sha256'=>hash('sha256',$bytes)], $type.' exact bytes');
        $digest=hash('sha256',$bodies[$name][$type==='check'?'diag':'fix']);
        wu_expect(westy_update_service_output($digest,$marker.$bytes."\nprivate endpoint data") === $marker.$bytes
            && westy_update_service_output($digest,"private endpoint data") === ''
            && westy_update_service_output($digest,$marker.'{"private":"detail"}') === $marker.'{}'
            && westy_update_service_output(hash('sha256',$bodies[$name]['undo']),'private endpoint data') === ''
            && westy_update_service_output(hash('sha256','other script'),'ordinary output') === null,'Typed output before persistence');
        foreach ([' '.$bytes, $bytes.' ', str_replace('Stopped','Odd state',$bytes), str_replace('Disabled','Other',$bytes),
            str_replace('true','1',$bytes), str_replace('"name":','"extra":1,"name":',$bytes),
            str_replace('"name":','"name":"bad","name":',$bytes), str_replace($name,$name === 'BITS'?'wuauserv':'BITS',$bytes)] as $bad) {
            wu_expect($parse($rule,$marker.$bad) === ['state'=>'invalid','values'=>null,'json'=>null,'sha256'=>null], 'Reject '.$type.' bytes');
        }
        wu_expect($parse('svc_running:bits',$marker.$bytes)['state'] === 'invalid'
            && $parse($rule,'noise'."\n".$marker.$bytes)['state'] === 'missing', 'Bound rule and first line');
    }
    $sentences=[
        'diag'=>['The service or workstation state could not be read.'],
        'fix'=>['The service or workstation state could not be read.','The service does not qualify for this repair. Nothing was changed.',
            'The service reached Running and its local interface answered.','The repair failed. The startup setting was restored to Disabled.',
            'The repair failed and restoring Disabled could not be confirmed.','The service stop could not be confirmed.'],
        'undo'=>['The startup setting was restored to Disabled.','The service rollback could not be confirmed.'],
    ];
    foreach ($sentences as $op=>$allowed) {
        $digest=hash('sha256',$bodies[$name][$op]);
        foreach ($allowed as $sentence) {
            wu_expect(westy_update_service_output($digest,"foreign line\n".$sentence."\n".$sentence.' ') === $sentence
                && westy_update_service_output($digest,'','foreign line'."\n".$sentence) === $sentence,
                'Keep only the exact '.$op.' sentence in either stream: '.$sentence);
        }
    }
    wu_expect(westy_update_service_output(hash('sha256',$bodies[$name]['fix']),'MP-PRESTATE-V1 '.json_encode($pre)."\nforeign line\n".$sentences['fix'][2])
        === 'MP-PRESTATE-V1 '.json_encode($pre)."\n".$sentences['fix'][2], 'Keep fixed sentence alongside the original proof');
    foreach (['action'=>'untrusted','reason'=>'untrusted'] as $field=>$bad) {
        wu_expect(westy_repair_prestate_parse($recipe,$rule,'MP-PRESTATE-V1 '.json_encode(array_replace($pre,[$field=>$bad])))['state']==='invalid','Closed fix '.$field);
    }
}
foreach ($bodies as $scripts) {
    foreach (['fix'=>'automation','undo'=>'rollback'] as $operation=>$owner) {
        $digest=hash('sha256',$scripts[$operation]);
        foreach (['operator','westy','automation','rollback','schedule'] as $kind) {
            wu_expect(mp_catalog_update_service_owner_allowed($digest,$kind,9)===($kind===$owner)
                && !mp_catalog_update_service_owner_allowed($digest,$kind,null),'case-only ownership of '.$operation);
        }
    }
    wu_expect(mp_catalog_update_service_owner_allowed(hash('sha256',$scripts['diag']),'westy',9)
        && mp_catalog_update_service_owner_allowed(hash('sha256','unrelated command'),'operator',null),'other script surfaces retain their authority');
}
require_once __DIR__.'/../lib/westy_case_verdict.php';
wu_expect(westy_case_verdict_sentence('gate_refused')==='The service check found a healthy state, but the case could not be closed. A technician must review the case.',
    'a refused closure does not misreport a healthy reading');
wu_expect(westy_case_verdict_sentence('check_too_old')==='The service was available when checked, but the result is over an hour old. A technician must review the current state.',
    'the stale healthy check has its own accurate handoff');
wu_expect(westy_case_verdict_checks() === [
    'svc_running:wuauserv'=>['check'=>'diag_update_service_wuauserv','kind'=>'update_service'],
    'svc_running:BITS'=>['check'=>'diag_update_service_bits','kind'=>'update_service'],
    'eventlog_error_count:System'=>['check'=>'diag_eventlog_system_services','kind'=>'eventlog_services'],
    'script_signal'=>['check'=>'diag_restart_signal_state','kind'=>'restart_signal'],
], 'Fixed read-only checks');
$restartCheck=array_column(mp_builtin_script_catalog(),'body','key')['diag_restart_signal_state'];
foreach (['operator','westy','automation','rollback','schedule'] as $owner) {
    foreach ([null,9] as $sessionId) {
        $allowed=($owner==='operator' && $sessionId===null) || ($owner==='westy' && $sessionId!==null);
        wu_expect(mp_catalog_update_service_owner_allowed(hash('sha256',$restartCheck),$owner,$sessionId)===$allowed,
            'restart signal ownership for '.$owner.' with session '.($sessionId??'none'));
    }
}
foreach (['wuauserv','BITS'] as $name) {
    $rule='svc_running:'.$name;
    foreach (['Running','Stopped','StartPending','StopPending','ContinuePending','PausePending','Paused'] as $status)
        foreach (['Automatic','Manual','Disabled','System','Boot'] as $start)
            foreach ([true,false] as $workstation) foreach ([true,false] as $managed) {
                $v=['name'=>$name,'status'=>$status,'start_type'=>$start,'workstation'=>$workstation,'policy_managed'=>$managed];
                $parsed=westy_case_check_parse('update_service',$rule,'MP-CHECK-V1 '.json_encode($v));
                [$verdict,$reason]=match(true) {
                    !$workstation=>['person','not_workstation'],
                    $start==='Disabled' && $managed=>['person','policy_managed'],
                    $start==='Disabled'=>['repair','disabled'],
                    in_array($start,['Automatic','Manual'],true) && in_array($status,['Running','Stopped'],true)=>['seen_no_action','healthy_idle'],
                    default=>['person','unreadable'],
                };
                wu_expect(westy_case_verdict($rule,$parsed)===compact('verdict','reason'),$rule.' '.json_encode($v));
                wu_expect(westy_case_verdict('svc_running:bits',$parsed)['verdict']==='person','Unknown rule');
            }
}
foreach ([[],['state'=>'invalid'],['state'=>'missing'],['state'=>'captured','values'=>[]]] as $bad)
    wu_expect(westy_case_verdict('svc_running:BITS',$bad)===['verdict'=>'person','reason'=>'unreadable'],'Missing or invalid check');
require_once __DIR__.'/../lib/westy_workflow_policy.php';
wu_expect(westy_workflow_escalation_valid('escalation:check_too_old'),'the stale check has a durable local escalation cause');
require_once __DIR__.'/../lib/self_healing.php';
$now=1700000000;
$at=static fn(int $offset)=>gmdate('Y-m-d H:i:s',$now+$offset);
foreach (['wuauserv','BITS'] as $name) {
    $rule='svc_running:'.$name;
    $recipe=westy_repair_recipe($rule);
    $pre=['name'=>$name,'status'=>'Stopped','start_type'=>'Disabled','workstation'=>true,'policy_managed'=>false,
        'action'=>'restore_start_type','reason'=>'disabled'];
    $capture=static function(array $pre): array {
        $json=json_encode($pre,JSON_THROW_ON_ERROR);
        return ['prestate_state'=>'captured','prestate_json'=>$json,'prestate_sha256'=>hash('sha256',$json)];
    };
    $r=['state'=>'dispatched','reason'=>'none','healthy_since'=>null,'last_evidence_at'=>null,'verified_at'=>null]+$capture($pre);
    $e=['lineage_valid'=>true,'rule_key'=>$rule,'metric_key'=>'svc_running','job_id'=>7,'tenant_id'=>1,'agent_id'=>5,
        'alert_id'=>6,'script_sha256'=>hash('sha256',$bodies[$name]['fix']),'started_at'=>$at(-70),'finished_at'=>$at(-20),
        'last_eval_at'=>$at(-5),'resolved_at'=>$at(-5),'job_status'=>'done','exit_code'=>0,'active_same_rule_count'=>0,
        'breach_level'=>'none','last_val'=>1,'alert_status'=>'resolved','outcome_state'=>'observing','verification_timeout_min'=>15,
        'samples'=>[['observed_at'=>$at(-5),'healthy'=>1]]];
    $verified=westy_update_service_recovery($r,$e,$now);
    wu_expect($verified['state']==='verified','first fresh recovery is enough');
    foreach ([['lineage_valid'=>false],['last_val'=>0],['exit_code'=>1],['resolved_at'=>$at(-21)],['samples'=>[]],
        ['metric_key'=>'cpu'],['active_same_rule_count'=>1],['alert_status'=>'open'],['last_eval_at'=>$at(1)]] as $bad)
        wu_expect(westy_update_service_recovery($r,array_replace($e,$bad),$now)['state']!=='verified','invalid recovery');
    foreach ([['action'=>'none'],['start_type'=>'Manual'],['policy_managed'=>true],['workstation'=>false],['reason'=>'healthy']] as $bad) {
        $attempt=array_replace($r,$capture(array_replace($pre,$bad)));
        wu_expect(westy_update_service_recovery($attempt,$e,$now)['state']==='failed'
            && westy_repair_rollback_decision($recipe,$rule,$attempt,false,true,0)['state']==='not_applicable','no bill or undo without eligible pre-state');
    }
    wu_expect(westy_update_service_recovery($verified+$r,array_replace($e,['last_val'=>0,'breach_level'=>'critical']),$now)['state']==='verified'
        && westy_update_service_recovery($r,array_replace($e,['alert_status'=>'open']),$now+2100)['state']==='failed','bounded proof and no later recurrence');
    wu_expect(westy_repair_rollback_decision($recipe,$rule,$r,false,true,1)===['state'=>'pending','reason'=>null],'unproved repair restores its original Disabled setting');
}
echo "Update service catalog, evidence, verdicts and verification passed.\n";
