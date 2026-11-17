<?php
/** Included after the real v2 database fixture; no provider or endpoint calls. */
// S0b: distinct catalog checks, so ordinary-reviewed user commands still run by themselves.
$i=$terminalInput();$i['command']['command']=westy_workflow_checks()['memory'];
$prepared=$shellSvc('terminal_queue',$i);$review($i);
$claim=$shellNative('terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME]);
$command=['action_id'=>$prepared['action_id'],'fingerprint'=>$claim['terminal']['fingerprint']];
$shellNative('terminal_start',$command+['approved'=>false]);
$shellSvc('terminal_cancel',$terminalIdentity($i));
$next=$terminalInput();$next['command']['command']=westy_workflow_checks()['processes'];
dx_check(dx_denied(fn()=>$shellSvc('terminal_queue',$next)),'explicit Deny guards new work with an unresolved action');
$prefs=$shellSvc('terminal_preferences',[]);
$saved=$shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>$prefs['restrictions']]);
dx_check($saved['execution_guard']==='deny','older settings save preserves an explicit Deny');
$shellSvc('shell_preferences',['automatic_diagnostics'=>true]);
dx_check($shellSvc('terminal_preferences',[])['execution_guard']==='deny','unrelated diagnostic preference cannot erase Deny');
$allow=$shellSvc('terminal_preferences',['revision'=>$saved['revision'],'restrictions'=>$saved['restrictions'],'execution_guard'=>'allow']);
dx_check($shellSvc('terminal_preferences',[])['execution_guard']==='allow','explicit Allow persists across reads');
$allowed=$terminalInput();$new=$shellSvc('terminal_queue',$allowed);
dx_check($new['state']==='review_pending'&&$readTerminal($prepared['action_id'])['state']==='unknown','Allow admits new authorized work before reconciliation without rewriting history');
$shellSvc('terminal_cancel',$terminalIdentity($allowed));
$shellSvc('terminal_preferences',['revision'=>$allow['revision'],'restrictions'=>$allow['restrictions'],'execution_guard'=>'deny']);
$tasks=$shellSvc('terminal_tasks',['device_reference'=>$i['device_reference']]);
dx_check(in_array($prepared['action_id'],array_column($tasks['tasks'],'action_id'),true),'current actor discovers prior command identity across runs');
$other=$shellScope;$other['subject']='t10u13';
dx_check($shellSvc('terminal_tasks',['device_reference'=>$i['device_reference']],$other)['tasks']===[],'another actor cannot discover prior commands');
dx_check(dx_denied(fn()=>$shellSvc('terminal_task_result',['device_reference'=>$i['device_reference'],'action_id'=>$prepared['action_id']],$other)),'guessed prior action id cannot disclose output');
$reconcile=$shellNative('terminal_reconcile',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'recovery_version'=>1]);
dx_check($reconcile['state']==='reconciling'&&$reconcile['recovery']['action_id']===$prepared['action_id']&&!isset($reconcile['terminal']),'evidence-only polling cannot dispatch a command');
$proof=$command+['lease_released'=>false,'method'=>'no_local_evidence','progress'=>null];
$shellNative('terminal_recovery',$proof);
dx_check(dx_denied(fn()=>$shellSvc('terminal_queue',$next)),'missing local evidence never changes a saved Deny');
dx_check(dx_denied(fn()=>$system('terminal_recovery',$proof)),'SYSTEM cannot reconcile another context');
$proof['lease_released']=true;$proof['method']='released_runtime_lease';
dx_check(dx_denied(fn()=>$shellNative('terminal_recovery',array_replace($proof,['fingerprint'=>str_repeat('0',64)]))),'quiescence evidence binds the exact original command fingerprint');
$shellNative('terminal_recovery',$proof);
$unknown=$shellSvc('terminal_task_result',['device_reference'=>$i['device_reference'],'action_id'=>$prepared['action_id']]);
dx_check($unknown['state']==='unknown'&&$unknown['execution_state']==='lease_released'&&!$unknown['retry_allowed'],'reconciliation preserves unknown outcome and forbids replay while proving runtime quiescence');
$replay=$terminalInput();$replay['command']=$i['command'];
dx_check(dx_denied(fn()=>$shellSvc('terminal_queue',$replay)),'reconciliation does not silently reset the user Deny choice');
$prefs=$shellSvc('terminal_preferences',[]);
$shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>$prefs['restrictions'],'execution_guard'=>'allow']);
$independent=$shellSvc('terminal_queue',$next);
$evidenceSeen=false;
$review($next,static function($system,$wire,$schema)use(&$evidenceSeen,$i):array{
    // S0b: customer evidence travels as capped untrusted text; the unresolved original command hash must be in it.
    $data=json_decode($wire,true);$evidenceSeen=str_contains($data['untrusted_data']['fields']['evidence_prior_unknown_tasks']??'',hash('sha256',$i['command']['command']));
    return ['ok'=>true,'data'=>['decision'=>'ordinary','reason'=>'Fresh independent observation, not a replay.']];
});
dx_check($evidenceSeen,'independent action review receives unresolved outcomes rather than hiding history');
$claim2=$shellNative('terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME]);
$command2=['action_id'=>$independent['action_id'],'fingerprint'=>$claim2['terminal']['fingerprint']];
dx_check($shellNative('terminal_start',$command2+['approved'=>false])['state']==='running','a distinct authorized session starts with saved Allow');
$result=$command2+['state'=>'completed','sequence'=>1,'input_sequence'=>0,'exit_code'=>0,'stdout'=>'fresh evidence','stderr'=>'','duration_ms'=>10,'truncated'=>false];
$shellNative('terminal_progress',$command2+['progress'=>$result]);
$original=$readTerminal($prepared['action_id']);
dx_check($original['state']==='unknown'&&$original['result_hash']===null,'independent work never rewrites the original unknown receipt');
$strict=false;
try{desktop_transaction($p,static fn()=>repair_execution_assert_idle($p,1,false));}catch(DesktopRefused){$strict=true;}
dx_check($strict,'legacy and staff callers keep the original unresolved fence');
// A durable final result recovered after connection loss has actual output/exit evidence.
$final=$command+['state'=>'completed','sequence'=>1,'input_sequence'=>0,'exit_code'=>7,'stdout'=>'late durable output','stderr'=>'','duration_ms'=>25,'truncated'=>false];
$shellNative('terminal_recovery',$command+['lease_released'=>true,'method'=>'final_receipt','progress'=>$final]);
$recovered=$shellSvc('terminal_task_result',['device_reference'=>$i['device_reference'],'action_id'=>$prepared['action_id']]);
dx_check($recovered['state']==='completed'&&$recovered['progress']['stdout']==='late durable output'&&$recovered['progress']['exit_code']===7,'durable nonzero exit and output reconcile the original action without execution');
