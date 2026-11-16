<?php
/** Actual connection renewal/runtime admission over the existing synthetic MySQL harness. */
declare(strict_types=1);
require __DIR__.'/endpoint_terminal_mysql_test.php';
// The libraries deliberately use mutual require_once. Exercise cold, reversed
// and late service inclusion in fresh processes, independently of this harness.
foreach([
    ['desktop_service.php'],['desktop_native.php'],['customer_portal.php','endpoint_terminal.php'],
    ['desktop_sessions.php','desktop_service.php'],['desktop_service.php','desktop_sessions.php'],
    ['endpoint_shell_alert.php'],['desktop_native.php','desktop_service.php'],
] as $entries){
    $cold='require '.var_export($root.'/lib/tenancy.php',true).';';
    foreach($entries as $entry)$cold.='require_once '.var_export($root.'/lib/'.$entry,true).';';
    $cold.='require_once '.var_export($root.'/lib/endpoint_terminal.php',true).';'
        .'$scope='.var_export($shellScope,true).';'
        .'$row=["tenant_id"=>1,"client_id"=>10,"subject"=>$scope["subject"],"job_id"=>null,"origin_channel"=>"companion","actor_scope_json"=>json_encode($scope)];'
        .'if(!endpoint_terminal_recovery_owner($row,$scope,["tenant_id"=>1,"client_id"=>10]))exit(2);'
        .'$other=$scope;$other["subject"]="another-actor";if(endpoint_terminal_recovery_owner($row,$other,["tenant_id"=>1,"client_id"=>10]))exit(3);echo "cold-actor-ok";';
    $child=proc_open([PHP_BINARY,'-r',$cold],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($child))throw new RuntimeException('Cold entrypoint process unavailable');
    $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    dx_check(proc_close($child)===0&&$out==='cold-actor-ok'&&$err==='', implode(' then ',$entries).' loads one exact matcher and preserves actor isolation');
}
$sid=$pair['pairing_id'];$now=time();
$deviceReference=mp_cp_device_projection(['id'=>1,'display_name'=>'Synthetic PC','hostname'=>'Synthetic PC','os_name'=>'Windows 11'],
    ['tenant_id'=>1,'customer_id'=>$uuid(10)],$config['customer_portal']['secret'],$now)['reference'];
$newLocalPair=desktop_pair($p,['id'=>1,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,
    'windows_sid'=>'S-1-5-21-1-2-3-1001','logon_sid'=>'S-1-5-5-2-3','windows_session'=>2,'companion_version'=>'0.1.0']);
dx_check(($shellSvc('bind',['session_id'=>$newLocalPair['pairing_id']])['device_reference']??null)===$deviceReference,
    'first authenticated bind identifies the actual agent without another control grant');
$p->prepare("UPDATE desktop_interactive_sessions SET state='revoked' WHERE session_id=?")->execute([$newLocalPair['pairing_id']]);
$localState=$shellSvc('state',['session_id'=>$sid]);
dx_check(($localState['device_reference']??null)===$deviceReference && $localState['session_id']===$sid,
    'authorized local state uses the same device reference as the customer picker');
dx_check(($shellSvc('bind',['session_id'=>$sid])['device_reference']??null)===$deviceReference,
    'already-bound Companion retains the exact authorized device reference');
dx_check(mp_cp_device_reference(1,['tenant_id'=>1,'customer_id'=>$uuid(11)],$config['customer_portal']['secret'])!==$deviceReference,
    'local device reference cannot match a different customer picker');
dx_feed(['t10u13'=>'1.1']);
dx_check(dx_denied(fn()=>$shellSvc('state',['session_id'=>$sid])),
    'revoked current actor cannot receive a local computer selection hint');
dx_feed();
// A Companion sign-in approved now runs for 30 days, far past the 8 h web sign-in it came from.
$renew=['session_id'=>$sid,'issued_at'=>$now-60,'authority_expires_at'=>$now+29*86400,'authority_key'=>str_repeat('a',64)];
dx_check(dx_denied(fn()=>$shellSvc('renew',$renew)),'legacy native poll cannot opt in to renewal');
$connection=$shellNative('connection',['version'=>1]);
dx_check($connection['connection']['pairing_id']===$sid&&$connection['connection']['version']===1,'native renewal negotiation binds exact authenticated pair');
dx_check(dx_denied(fn()=>$shellNative('connection',['version'=>2])),'unknown connection negotiation refused');
$row=static function()use($p,$sid):array{$q=$p->prepare('SELECT * FROM desktop_interactive_sessions WHERE session_id=?');$q->execute([$sid]);return $q->fetch();};
$before=$row();$actions=$p->query('SELECT * FROM desktop_interactive_actions ORDER BY action_id')->fetchAll();
$p->prepare('UPDATE desktop_interactive_sessions SET last_native_at=UTC_TIMESTAMP()-INTERVAL 30 SECOND WHERE session_id=?')->execute([$sid]);
$offlineState=$shellSvc('state',['session_id'=>$sid]);
dx_check(($offlineState['device_reference']??null)===$deviceReference && $offlineState['connected']===false,
    'local identity remains exact while stale native presence is reported disconnected');
$p->prepare('UPDATE desktop_interactive_sessions SET last_native_at=? WHERE session_id=?')->execute([$before['last_native_at'],$sid]);
dx_check(!array_key_exists('device_reference',desktop_projection($row()+['device_name'=>'Synthetic PC'])),
    'a projection without a freshly verified binding supplies no local selection hint');
$shells=$p->query('SELECT * FROM endpoint_shell_actions ORDER BY action_id')->fetchAll();
$result=$shellSvc('renew',$renew);$after=$row();
dx_check($result['expires_at']<=time()+1800&&$result['authority_expires_at']===$renew['authority_expires_at'],'renewal is a bounded connection lease within original issuer deadline');
dx_check($result['expires_at']>time()+1700,'a sign-in well past 8 h still gets a full 30-minute lease');
dx_check(dx_denied(fn()=>$shellSvc('renew',array_replace($renew,['authority_expires_at'=>$renew['issued_at']+MP_DESKTOP_AUTHORITY_MAX_SECONDS+1]))),
    'a sign-in longer than the web sign-in plus 30 days cannot renew');
dx_check(MP_DESKTOP_AUTHORITY_MAX_SECONDS===28800+30*86400,'the Companion cap is the 8 h web sign-in plus exactly 30 days');
unset($before['expires_at'],$after['expires_at']);
dx_check($before===$after,'renewal changes no task epoch state deadline approval prompt or observation');
dx_check($actions===$p->query('SELECT * FROM desktop_interactive_actions ORDER BY action_id')->fetchAll()
    &&$shells===$p->query('SELECT * FROM endpoint_shell_actions ORDER BY action_id')->fetchAll(),'renewal leaves action and execution journals byte-for-byte unchanged');
dx_check(dx_denied(fn()=>$shellSvc('renew',array_replace($renew,['authority_expires_at'=>$renew['authority_expires_at']+1]))),'later login cannot replace original hard deadline');
dx_check(dx_denied(fn()=>$shellSvc('renew',array_replace($renew,['authority_key'=>str_repeat('b',64)]))),'another PHP session provenance cannot replace original approval');
$wrong=$shellScope;$wrong['subject']='t10u13';dx_check(dx_denied(fn()=>$shellSvc('renew',$renew,$wrong)),'another actor cannot renew this pairing');
$wrong=$shellScope;$wrong['session_version']='2.1';dx_check(dx_denied(fn()=>$shellSvc('renew',$renew,$wrong)),'changed issuer session version cannot renew');
$p->prepare('UPDATE endpoint_shell_presence SET last_seen_at=UTC_TIMESTAMP()-INTERVAL 16 SECOND WHERE session_id=?')->execute([desktop_connection_marker($row())]);
dx_check(dx_denied(fn()=>$shellSvc('renew',$renew)),'stale opt-in presence cannot borrow ordinary polling');
$shellNative('connection',['version'=>1]);
dx_feed(['t10u12'=>'2.1','t10u13'=>'1.1']);
dx_check(dx_denied(fn()=>$shellNative('connection',['version'=>1]))&&dx_denied(fn()=>$shellSvc('renew',$renew)),'revocation blocks native and service renewal while idle');
dx_feed();tenant_bind(1);
$p->exec('UPDATE agents SET client_id=11 WHERE id=1');
dx_check(dx_denied(fn()=>$shellNative('connection',['version'=>1]))&&dx_denied(fn()=>$shellSvc('renew',$renew)),'device reassignment blocks both halves');
dx_check(dx_denied(fn()=>$shellSvc('state',['session_id'=>$sid])),
    'reassigned computer cannot supply the previous customer local default');
$p->exec('UPDATE agents SET client_id=10 WHERE id=1');
$p->prepare("UPDATE desktop_interactive_sessions SET state='active',task_id=?,epoch=?,task_expires_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND WHERE session_id=?")
    ->execute([str_repeat('d',32),str_repeat('e',32),$sid]);
$shellNative('stop',['task_id'=>str_repeat('d',32),'epoch'=>str_repeat('e',32),'reason'=>'user_took_over']);
dx_check($shellSvc('state',['session_id'=>$sid])['stop_reason']==='user_took_over','stopped reason comes from this task durable event');
dx_check(!array_key_exists('device_reference',$shellSvc('stop',['session_id'=>$sid,'task_id'=>str_repeat('d',32)])),
    'Stop keeps its original projection without a device selection hint');
$shellNative('connection',['version'=>1]);$shellSvc('renew',$renew);
dx_check($row()['state']==='stopped'&&!isset($shellNative('poll')['grant']),'renewal after Stop cannot restart a task');
$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()+INTERVAL 39 SECOND WHERE session_id=?')->execute([$sid]);
$short=$terminalInput();$short['command']['timeout_seconds']=60;
$prepared=$shellSvc('terminal_queue',$short);$refused=$review($short);
dx_check($refused['state']==='refused'&&$refused['reason']==='connection_expiring','60-second request with 39 seconds remaining is refused after review');
dx_check(!isset($shellNative('terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal']),'refused request never reaches native dispatch');
$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()+INTERVAL 300 SECOND WHERE session_id=?')->execute([$sid]);
$short=$terminalInput();$short['command']['timeout_seconds']=60;$prepared=$shellSvc('terminal_queue',$short);$review($short);
$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()+INTERVAL 39 SECOND WHERE session_id=?')->execute([$sid]);
dx_check(!isset($shellNative('terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal']),'runtime admission rechecks immediately before payload release');
dx_check(endpoint_terminal_receipt($readTerminal($prepared['action_id']))['reason']==='connection_expiring','late pre-dispatch refusal retains its truthful receipt');
$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE session_id=?')->execute([$sid]);
dx_check(dx_denied(fn()=>$shellSvc('renew',$renew))&&dx_denied(fn()=>$shellNative('connection',['version'=>1])),'expired pairing cannot be revived or resolved through the capability registry');
dx_check(dx_denied(fn()=>$shellSvc('state',['session_id'=>$sid])),
    'expired pairing cannot supply a local computer default');
// Signing out of a Companion window ends that computer's connection now, not when the lease runs out.
$leaving=desktop_pair($p,['id'=>1,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001','logon_sid'=>'S-1-5-5-7-7','windows_session'=>7,'companion_version'=>'0.1.0']);
$leavingSid=$leaving['pairing_id'];
$leavingNative=static fn(string $op,array $data=[]):array=>desktop_native_dispatch($p,$leaving['native_capability'],['contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$leavingSid,'operation'=>$op,'data'=>$data]);
$leavingState=static function()use($p,$leavingSid):string{$q=$p->prepare('SELECT state FROM desktop_interactive_sessions WHERE session_id=?');$q->execute([$leavingSid]);return $q->fetchColumn();};
$leavingEvents=static function()use($p,$leavingSid):array{$q=$p->prepare("SELECT event,details_json FROM desktop_interactive_events WHERE session_id=? AND event IN ('stopped','signed_out') ORDER BY id");$q->execute([$leavingSid]);return $q->fetchAll();};
dx_check(dx_denied(fn()=>$shellSvc('sign_out',['session_id'=>$leavingSid]))&&$leavingState()==='pairing','a pairing nobody signed in to has nobody to sign out');
$shellSvc('bind',['session_id'=>$leavingSid]);
$wrong=$shellScope;$wrong['subject']='t10u13';
dx_check(dx_denied(fn()=>$shellSvc('sign_out',['session_id'=>$leavingSid],$wrong))&&$leavingState()==='paired','another person cannot sign this pairing out');
dx_check(dx_denied(fn()=>$shellSvc('sign_out',['session_id'=>$leavingSid,'task_id'=>null]))&&$leavingState()==='paired','sign-out takes exactly the pairing id');
$leavingRefusal=static function(callable $run):?string{try{$run();return null;}catch(DesktopRefused|CustomerPortalRefused $error){return $error->reason;}};
$leavingNative('connection',['version'=>1]);
$leavingRenew=array_replace($renew,['session_id'=>$leavingSid]);
dx_check(($shellSvc('renew',$leavingRenew)['session_id']??null)===$leavingSid,'until then the pairing can renew');
$leavingNative('shell_poll',['policy_version'=>1]);
$waiting=$shellSvc('shell_queue',array_replace($newInput(),['session_id'=>$leavingSid]));
$underWay=$shellSvc('shell_queue',array_replace($newInput(),['session_id'=>$leavingSid]));
$p->prepare("UPDATE endpoint_shell_actions SET state='running',started_at=UTC_TIMESTAMP() WHERE action_id=?")->execute([$underWay['action_id']]);
$p->prepare("UPDATE desktop_interactive_sessions SET state='active',task_id=?,epoch=?,task_expires_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND WHERE session_id=?")
    ->execute([str_repeat('7',32),str_repeat('8',32),$leavingSid]);
$signedOut=$shellSvc('sign_out',['session_id'=>$leavingSid]);
dx_check($signedOut['session_id']===$leavingSid&&$signedOut['state']==='revoked'&&$leavingState()==='revoked','sign-out revokes the pairing, even in the middle of a task');
dx_check(!array_key_exists('device_reference',$signedOut),'sign-out supplies no local device selection hint');
$q=$p->prepare('SELECT state FROM endpoint_shell_actions WHERE action_id=?');$q->execute([$waiting['action_id']]);
dx_check($q->fetchColumn()==='cancelled','a command still waiting never runs after sign-out');
$q->execute([$underWay['action_id']]);
dx_check($q->fetchColumn()==='unknown','a command already running is closed as unknown, never left running');
foreach([['poll',['clock_version'=>1]],['lease',[]],['connection',['version'=>1]],['shell_poll',['policy_version'=>1]]] as [$op,$data])
    dx_check($leavingRefusal(fn()=>$leavingNative($op,$data))==='unauthorized','native '.$op.' finds no pairing after sign-out');
dx_check($leavingRefusal(fn()=>$shellSvc('renew',$leavingRenew))==='session_expired','a signed-out pairing cannot be renewed');
dx_check($leavingRefusal(fn()=>$shellSvc('shell_queue',array_replace($newInput(),['session_id'=>$leavingSid])))==='companion_offline','no new command can be queued on a signed-out pairing');
dx_check($shellSvc('state',['session_id'=>$leavingSid])['state']==='revoked','the person can still see that the pairing ended');
$events=$leavingEvents();
dx_check(count($events)===2&&$events[0]['event']==='stopped'&&json_decode($events[0]['details_json'],true)['reason']==='signed_out'&&$events[1]['event']==='signed_out','sign-out is recorded with its reason');
dx_check($shellSvc('sign_out',['session_id'=>$leavingSid])['state']==='revoked'&&$leavingEvents()===$events,'signing out twice changes nothing more');
// The chat turn still streaming when the person signed out, or their browser, can send Stop afterwards.
dx_check($shellSvc('stop',['session_id'=>$leavingSid,'task_id'=>str_repeat('7',32)])['state']==='revoked'&&$leavingState()==='revoked'
    &&$leavingEvents()===$events,'a Stop after sign-out cannot bring the pairing back');
dx_check($leavingRefusal(fn()=>$leavingNative('connection',['version'=>1]))==='unauthorized','the native capability stays dead after that Stop');
// A viewer's Companion signs in and chats only: its native shell and terminal polls answer idle after
// the sign-in checks, it is never advertised as able to run anything, and every run is refused.
$p->exec('UPDATE desktop_interactive_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE');
$viewerPair=desktop_pair($p,['id'=>1,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001',
    'logon_sid'=>'S-1-5-5-9-77','windows_session'=>77,'companion_version'=>'0.1.0']);
$viewerSid=$viewerPair['pairing_id'];$viewerScope=array_replace($shellScope,['subject'=>'t10u13','role'=>'client_viewer']);
$viewerNative=static fn(string $op,array $data=[]):array=>desktop_native_dispatch($p,$viewerPair['native_capability'],['contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$viewerSid,'operation'=>$op,'data'=>$data]);
dx_check(str_ends_with($viewerPair['portal_url'],'/portal/desktop.php?pair='.$viewerSid.'#companion='.desktop_companion_proof($viewerSid,desktop_config())),
    'the Windows Companion alone receives its handoff proof, in a fragment');
dx_check($shellSvc('bind',['session_id'=>$viewerSid],$viewerScope)['state']==='paired','a viewer signs in on the computer');
$viewerPresence=static fn():int=>(int)$p->query("SELECT COUNT(*) FROM endpoint_shell_presence WHERE session_id='".$viewerSid."'")->fetchColumn();
dx_check($viewerNative('shell_poll',['policy_version'=>ENDPOINT_SHELL_POLICY])===['ok'=>true,'state'=>'idle']
    &&$viewerNative('terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])===['ok'=>true,'state'=>'idle'],
    'a viewer\'s shell and terminal polls answer idle instead of a refusal on every poll');
dx_check($viewerPresence()===0,'a viewer\'s Companion is never advertised as able to run commands');
$viewerWhy=static function(callable $run):?string{try{$run();return null;}catch(DesktopRefused|CustomerPortalRefused $error){return $error->reason;}};
foreach(['shell_queue','shell_cancel','shell_preferences','terminal_queue','terminal_review','terminal_input','terminal_cancel','terminal_preferences'] as $viewerAction){
    $viewerInput=$viewerAction==='shell_preferences'?['automatic_diagnostics'=>true]:($viewerAction==='terminal_preferences'?['revision'=>1,'restrictions'=>[],'execution_guard'=>'allow','yolo'=>true]:['session_id'=>$viewerSid]);
    dx_check($viewerWhy(fn()=>$shellSvc($viewerAction,$viewerInput,$viewerScope))!==null,'a viewer cannot change or run anything: '.$viewerAction);
}
dx_check($shellSvc('stop',['session_id'=>$viewerSid,'task_id'=>null],$viewerScope)['state']==='stopped','a viewer can stop their own idle pairing');
dx_feed(['t10u12'=>'1.1','t10u13'=>'2.1']);
dx_check($viewerWhy(fn()=>$viewerNative('shell_poll',['policy_version'=>ENDPOINT_SHELL_POLICY]))!==null,'a revoked viewer\'s idle poll is still refused');
dx_feed();
require __DIR__.'/desktop_mac_companion_mysql_cases.php';
echo "PASS $checks connection renewal and runtime-admission database assertions\n";
