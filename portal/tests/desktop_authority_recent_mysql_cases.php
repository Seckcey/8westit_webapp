<?php
/** Runs after desktop_cua_mysql_cases.php in the same real-MySQL fixture. The steps of a running
 * computer task rest on one full proof for a few seconds. These cases pin what that covers, what
 * still applies at once, and what never uses it. No endpoint, driver or network call. */
$beginTask=static function()use($controlInput,$shellSvc,$shellNative,$pair):array{
    $i=$controlInput();$shellSvc('control_start',$i);$shellSvc('control_activate',$i);
    $grant=$shellNative('poll',['clock_version'=>1])['grant'];$local=['task_id'=>$grant['task_id'],'epoch'=>$grant['epoch']];
    $shellNative('activate',$local);
    return [['session_id'=>$pair['pairing_id'],'task_id'=>$grant['task_id']],$local];
};
// Statements this connection sent while $run ran (the second SHOW itself is the one subtracted).
$questions=static fn():int=>(int)$p->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch()['Value'];
$count=static function(callable $run)use($questions):int{$before=$questions();$run();return $questions()-$before-1;};
$age=static function()use($p):void{
    $p->exec('UPDATE endpoint_shell_presence SET last_seen_at=last_seen_at-INTERVAL 10 SECOND WHERE policy_version='.MP_DESKTOP_AUTHORITY_MARKER);
};
$markers=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM endpoint_shell_presence WHERE policy_version='.MP_DESKTOP_AUTHORITY_MARKER
    .' AND last_seen_at>UTC_TIMESTAMP()-INTERVAL '.MP_DESKTOP_AUTHORITY_RECENT_SECONDS.' SECOND')->fetchColumn();
$lease=static fn():array=>$shellNative('lease');
$active=static fn():bool=>$lease()['state']==='active';
$revoke=static function():void{dx_feed(['t10u12'=>'2.1','t10u13'=>'1.1']);};
$setPolicy=static function(array $capabilities)use($p):void{
    $p->prepare('UPDATE westy_tenant_policies SET capabilities_json=? WHERE tenant_id=1')->execute([json_encode($capabilities)]);
};
$sessionRow=static fn():array=>$p->query("SELECT * FROM desktop_interactive_sessions WHERE session_id='".$pair['pairing_id']."'")->fetch();
// One authority check in its own transaction, as a request makes it.
$prove=static function(bool $control,?bool $screen,bool $recent)use($p,$sessionRow):bool{
    tenant_bind(1);
    try{desktop_transaction($p,static function()use($p,$sessionRow,$control,$screen,$recent):void{desktop_authority($p,$sessionRow(),$control,$screen,$recent);});return true;}
    catch(DesktopRefused|CustomerPortalRefused){return false;}
};

dx_check(desktop_authority_level(false,null)===1&&desktop_authority_level(false,true)===2&&desktop_authority_level(true,true)===3
    &&desktop_authority_level(false,false)===null&&desktop_authority_level(true,false)===null&&desktop_authority_level(true,null)===null,
    'only presence, screen and control proofs can stand for a while; diagnostics never can');

// 1. Starting a task proves in full and leaves nothing to rest on. The first step then proves
// in full once, and the steps after it are cheap.
$age();
[$identity,$local]=$beginTask();
dx_check($markers()===0,'starting and accepting a task always prove in full and write no marker');
$full=$count($lease);
dx_check($markers()>=1,'the first step of a running task proves in full and records it');
$cheap=$count($lease);
dx_check($active()&&$cheap<=12&&$full-$cheap>=8,'a step that rests on the recent proof sends far fewer statements ('.$cheap.' against '.$full.')');
$age();$fullPoll=$count(fn()=>$shellNative('poll',['clock_version'=>1]));$cheapPoll=$count(fn()=>$shellNative('poll',['clock_version'=>1]));
dx_check($cheapPoll<$fullPoll,'the poll of a running task rests on the recent proof too ('.$cheapPoll.' against '.$fullPoll.')');

// 2. What still applies on the very next step, recent proof or not.
dx_check($active()&&$markers()>=1,'a recent proof is in place for the next cases');
foreach(["UPDATE agents SET isolated=1 WHERE id=1"=>"UPDATE agents SET isolated=0 WHERE id=1",
    "UPDATE agents SET is_archived=1 WHERE id=1"=>"UPDATE agents SET is_archived=0 WHERE id=1",
    "UPDATE agents SET client_id=11 WHERE id=1"=>"UPDATE agents SET client_id=10 WHERE id=1",
    "UPDATE tenants SET status='suspended' WHERE id=1"=>"UPDATE tenants SET status='active' WHERE id=1"] as $change=>$restore){
    $p->exec($change);
    dx_check(dx_denied($lease),'an isolated, archived or reassigned computer, or a suspended provider, stops the next step: '.$change);
    $p->exec($restore);
    dx_check($active(),'and the task goes on once it is put back');
}
$expiry=$sessionRow()['expires_at'];
$p->exec("UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE session_id='".$pair['pairing_id']."'");
dx_check(dx_denied($lease)&&!$prove(true,true,true),'an expired pairing stops the next step');
$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=? WHERE session_id=?')->execute([$expiry,$pair['pairing_id']]);
// The person's own Browser and Desktop choices are read on every step.
$prefs=$shellSvc('terminal_preferences',[]);$none=$prefs['restrictions'];$none['browser']=false;$none['desktop']=false;
$shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>$none,'execution_guard'=>'allow']);
dx_check($markers()>=1&&dx_denied($lease),'a tool the person turns off stops the next step');
$prefs=$shellSvc('terminal_preferences',[]);
$shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>endpoint_terminal_restriction_defaults(),'execution_guard'=>'allow']);
dx_check($active(),'and comes back when they turn it on again');

// 3. What applies within the window: the sign-in, and the provider's policy.
$age();dx_check($active()&&$markers()>=1,'a fresh full proof');
$revoke();
dx_check($active(),'an ended sign-in does not stop a step inside the window');
$read='{"name":"get_window_state","arguments":{"pid":123}}';
dx_check(dx_denied(fn()=>$shellSvc('cua',$identity+['request_key'=>bin2hex(random_bytes(16)),'method'=>'tools/call','params_json'=>$read])),
    'Safeharbor requests read the sign-in themselves on every request, so no new call is queued');
$age();
dx_check(dx_denied($lease),'once the window has passed, the ended sign-in stops the next step');
dx_feed();dx_check($active(),'a restored sign-in is accepted by the next full proof');
$off=$policy;$off['computer_use']=false;$setPolicy($off);
dx_check($active(),'a policy the provider turns off does not stop a step inside the window');
$age();
dx_check(dx_denied($lease),'once the window has passed, the policy stops the next step');
$setPolicy($policy);dx_check($active(),'and the task goes on when the policy is back');

// 4. A weaker proof never stands in for a stronger one, and some checks never rest on a proof.
$age();
dx_check($prove(false,true,true)&&$markers()===1,'a screen proof is recorded as a screen proof');
$setPolicy($off);
dx_check(!$prove(true,true,true),'a screen proof does not cover control: the control step proves in full and is refused');
dx_check($prove(false,true,true),'the screen step still rests on its own proof');
$setPolicy($policy);
dx_check($prove(true,true,true),'a control proof is recorded');
$revoke();
dx_check($prove(true,true,true)&&$prove(false,true,true)&&$prove(false,null,true),'a control proof covers screen and presence steps');
dx_check(!$prove(false,null,false)&&!$prove(false,true,false)&&!$prove(true,true,false),
    'pairing, renewal, state and starting a task never rest on a proof: they are refused at once');
dx_check(!$prove(false,false,true)&&!$prove(true,null,true),'diagnostics and any other check prove in full even when asked to rest');
dx_feed();
// A request that passes the proof and then fails leaves no marker behind.
$age();
try{
    tenant_bind(1);
    desktop_transaction($p,static function()use($p,$sessionRow):void{desktop_authority($p,$sessionRow(),true,true,true);throw new DesktopRefused('later_refusal');});
}catch(DesktopRefused){}
dx_check($markers()===0,'a request that fails after its proof leaves no marker');

// 5. Queueing a call and reading its result rest on the proof; delivering a new task does not.
$age();dx_check($active(),'a fresh full proof from the computer side');
$queued=$shellSvc('cua',$identity+['request_key'=>bin2hex(random_bytes(16)),'method'=>'tools/call','params_json'=>$read]);
$cheapRead=$count(fn()=>$shellSvc('cua_result',$identity+['action_id'=>$queued['action_id']]));
$age();
$fullRead=$count(fn()=>$shellSvc('cua_result',$identity+['action_id'=>$queued['action_id']]));
dx_check($cheapRead<$fullRead,'a receipt read inside the window rests on the proof ('.$cheapRead.' against '.$fullRead.')');
$shellSvc('stop',$identity);
dx_check($lease()['state']==='stopped'&&$markers()>=1,'Stop ends the task on the next step, whatever proof is in place');
$i=$controlInput();$shellSvc('control_start',$i);$shellSvc('control_activate',$i);
dx_check($prove(true,true,true)&&$markers()>=1,'a control proof is fresh while the next task waits to be delivered');
$revoke();
dx_check(dx_denied(fn()=>$shellNative('poll',['clock_version'=>1])),'delivering a new task proves in full: an ended sign-in gets no task');
dx_feed();
$grant=$shellNative('poll',['clock_version'=>1])['grant'];$local=['task_id'=>$grant['task_id'],'epoch'=>$grant['epoch']];
$revoke();
dx_check(dx_denied(fn()=>$shellNative('activate',$local)),'accepting a task proves in full too');
dx_feed();
dx_check($shellNative('activate',$local)['state']==='active','with the sign-in in place the task starts');
$shellSvc('stop',['session_id'=>$pair['pairing_id'],'task_id'=>$grant['task_id']]);
echo "PASS $checks desktop, Cua and recent-proof database assertions (a step: $cheap statements resting on a proof, $full proving in full)\n";
