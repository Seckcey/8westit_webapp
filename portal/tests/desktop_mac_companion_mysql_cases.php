<?php
/**
 * Included at the end of the connection-renewal fixture. Westy Companion for Mac 0.1 is chat-only:
 * it may pair, report presence, and be bound, read, renewed or stopped by Safeharbor. A 0.2 pairing
 * on an agent that advertises macos_westy_control may also run westy-cua-v1 computer control. Every
 * legacy, shell and terminal path keeps refusing every Mac. Synthetic rows only.
 */
$p->exec('ALTER TABLE agents ADD COLUMN capabilities_json TEXT NULL, ADD COLUMN agent_version VARCHAR(32) NULL');
$macCaps=json_encode(['macos_westy_companion']);
foreach([[3,'0.6.0',$macCaps],[4,'0.5.9',$macCaps],[5,'0.6.0',json_encode(['macos_rustdesk_attended'])],[6,'0.6.0-beta.1',$macCaps]] as [$id,$version,$caps])
    $p->prepare("INSERT INTO agents(id,tenant_id,client_id,hostname,display_name,os_name,is_archived,isolated,capabilities_json,agent_version)
        VALUES(?,1,10,?,'','macOS 26.1',0,0,?,?)")->execute([$id,'Synthetic Mac '.$id,$caps,$version]);
$macRow=static function(int $id)use($p):array{$q=$p->prepare('SELECT * FROM agents WHERE id=?');$q->execute([$id]);return $q->fetch();};
$macRefusal=static function(callable $run):?string{try{$run();return null;}catch(DesktopRefused|CustomerPortalRefused $error){return $error->reason;}};
$macSessions=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM desktop_interactive_sessions')->fetchColumn();
$macInput=['contract'=>MP_DESKTOP_CONTRACT,'macos_uid'=>501,'macos_session'=>100017,'companion_version'=>'0.1.0'];
$windowsInput=['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001','logon_sid'=>'S-1-5-5-9-9','windows_session'=>3,'companion_version'=>'0.1.0'];
dx_feed();tenant_bind(1);

// Pairing identity is exact per platform and never crosses over.
$before=$macSessions();
dx_check($macRefusal(fn()=>desktop_pair($p,$macRow(3),$windowsInput))==='invalid_request'&&$macSessions()===$before,
    'a Mac agent cannot pair with a Windows-shaped identity');
dx_check($macRefusal(fn()=>desktop_pair($p,['id'=>1,'tenant_id'=>1],$macInput))==='invalid_request'&&$macSessions()===$before,
    'a Windows agent cannot pair with a Mac-shaped identity');
foreach([['macos_uid'=>500],['macos_uid'=>0],['macos_uid'=>-1],['macos_uid'=>'501'],['macos_uid'=>2147483648],['macos_uid'=>501.0],
    ['macos_session'=>0],['macos_session'=>'100017'],['macos_session'=>2147483648],
    ['companion_version'=>'0.1.1'],['companion_version'=>'0.2.1'],['companion_version'=>'0.3.0'],['companion_version'=>null],['contract'=>'westy-desktop-v2']] as $change){
    dx_check($macRefusal(fn()=>desktop_pair($p,$macRow(3),array_replace($macInput,$change)))==='invalid_request'&&$macSessions()===$before,
        'malformed Mac pairing identity refused: '.json_encode($change));
}
$extra=$macInput;$extra['windows_sid']='S-1-5-21-1-2-3-1001';
dx_check($macRefusal(fn()=>desktop_pair($p,$macRow(3),$extra))==='invalid_request','Mac identity with extra keys refused');
$missing=$macInput;unset($missing['macos_session']);
dx_check($macRefusal(fn()=>desktop_pair($p,$macRow(3),$missing))==='invalid_request','Mac identity with missing keys refused');
foreach([4=>'version below the 0.6.0 floor',5=>'missing companion capability',6=>'prerelease build'] as $id=>$why)
    dx_check($macRefusal(fn()=>desktop_pair($p,$macRow($id),$macInput))==='device_unavailable'&&$macSessions()===$before,
        'Mac agent cannot pair: '.$why);
// The locked row decides again, so a stale or forged platform snapshot cannot mint a pairing.
dx_check($macRefusal(fn()=>desktop_pair($p,['id'=>1,'tenant_id'=>1,'os_name'=>'macOS 26.1','capabilities_json'=>$macCaps,'agent_version'=>'0.6.0'],$macInput))==='device_unavailable'
    &&$macSessions()===$before,'a Mac-looking snapshot of a Windows row cannot pair');
dx_check($macRefusal(fn()=>desktop_pair($p,['id'=>3,'tenant_id'=>1],$windowsInput))==='device_unavailable'&&$macSessions()===$before,
    'a Windows-looking snapshot of a Mac row cannot pair');

$macPair=desktop_pair($p,$macRow(3),$macInput);
dx_check(strlen($macPair['pairing_id'])===32&&preg_match('/\A[a-f0-9]{64}\z/D',$macPair['native_capability'])===1
    &&$macPair['contract']===MP_DESKTOP_CONTRACT,'eligible Mac 0.6.0 companion receives an exact pairing');
$q=$p->prepare('SELECT windows_sid,logon_sid,windows_session,state,agent_id FROM desktop_interactive_sessions WHERE session_id=?');
$q->execute([$macPair['pairing_id']]);$stored=$q->fetch();
dx_check($stored===['windows_sid'=>'macos-uid-501','logon_sid'=>'macos-session-100017-uid-501','windows_session'=>100017,'state'=>'pairing','agent_id'=>3],
    'Mac identity is stored namespaced and can never parse as a Windows SID');
dx_check(preg_match('/\AS-1-/',$stored['windows_sid'])!==1&&preg_match('/\AS-1-5-5-/',$stored['logon_sid'])!==1,'stored Mac identity is not SID-shaped');
$replacement=desktop_pair($p,$macRow(3),$macInput);
$q->execute([$macPair['pairing_id']]);
dx_check($q->fetch()['state']==='revoked'&&$replacement['pairing_id']!==$macPair['pairing_id'],'re-pairing the same Mac login replaces the earlier pairing');
$otherLogin=desktop_pair($p,$macRow(3),array_replace($macInput,['macos_session'=>100018]));
$q->execute([$replacement['pairing_id']]);
dx_check($q->fetch()['state']==='pairing','a different Mac login session does not revoke the current pairing');
$p->prepare("UPDATE desktop_interactive_sessions SET state='revoked' WHERE session_id=?")->execute([$otherLogin['pairing_id']]);
$macPair=$replacement;$macSid=$macPair['pairing_id'];

// Native side: presence is the only operation a Mac pairing may perform.
$macNative=static fn(string $op,array $data=[]):array=>desktop_native_dispatch($p,$macPair['native_capability'],
    ['contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$macSid,'operation'=>$op,'data'=>$data]);
$presence=$macNative('connection',['version'=>1]);
dx_check($presence['state']==='pairing'&&$presence['connection']['pairing_id']===$macSid,'unbound Mac pairing negotiates presence');
foreach([['poll',[]],['lease',[]],['cua_ready',['version'=>MP_CUA_CONTRACT]],['shell_poll',['policy_version'=>1]],
    ['terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]],
    ['stop',['task_id'=>null,'epoch'=>null,'reason'=>'native_stop']],['observation',[]],['windows',[]],['consent',[]]] as [$op,$data])
    dx_check($macRefusal(fn()=>$macNative($op,$data))==='unsupported_platform','Mac native '.$op.' refused before any work');

// Service side: Safeharbor may bind, read, renew and stop; it can never start work on a Mac.
$macBound=$shellSvc('bind',['session_id'=>$macSid]);
$macReference=mp_cp_device_reference(3,$binding,$config['customer_portal']['secret']);
dx_check($macBound['state']==='paired'&&$macBound['device_reference']===$macReference&&$macBound['device_name']==='Synthetic Mac 3',
    'Safeharbor binds the Mac pairing to the current customer device');
dx_check($macNative('connection',['version'=>1])['state']==='paired','bound Mac companion reports presence');
dx_check($shellSvc('state',['session_id'=>$macSid])['connected']===true,'Mac presence is visible to Safeharbor');
$macRenew=['session_id'=>$macSid,'issued_at'=>time()-60,'authority_expires_at'=>time()+7200,'authority_key'=>str_repeat('a',64)];
dx_check(($shellSvc('renew',$macRenew)['session_id']??null)===$macSid,'Mac connection lease renews from negotiated presence');
foreach([
    ['start',['session_id'=>$macSid,'request_key'=>str_repeat('5',32),'conversation_id'=>str_repeat('6',32),'origin_channel'=>'portal',
        'intent'=>'Synthetic request','display_name'=>'Synthetic User','allowed_origins'=>[]]],
    ['start_auto',['session_id'=>$macSid,'request_key'=>str_repeat('5',32),'conversation_id'=>str_repeat('6',32),'origin_channel'=>'portal',
        'intent'=>'Synthetic request','display_name'=>'Synthetic User','allowed_origins'=>[]]],
    ['observe',['session_id'=>$macSid,'task_id'=>str_repeat('7',32),'request_key'=>str_repeat('8',32)]],
    ['windows',['session_id'=>$macSid,'task_id'=>str_repeat('7',32),'request_key'=>str_repeat('8',32)]],
    ['cua',['session_id'=>$macSid,'task_id'=>str_repeat('7',32),'request_key'=>str_repeat('8',32),'method'=>'click','params_json'=>'{}']],
] as [$action,$input])
    dx_check($macRefusal(fn()=>$shellSvc($action,$input))==='unsupported_platform','Safeharbor '.$action.' refused for a Mac pairing');
$macShell=array_replace($newInput(),['device_reference'=>$macReference]);
dx_check($macRefusal(fn()=>$shellSvc('shell_queue',$macShell))!==null,'shell work cannot be queued for a Mac');
$macTerminal=array_replace($terminalInput(),['device_reference'=>$macReference]);
dx_check($macRefusal(fn()=>$shellSvc('terminal_queue',$macTerminal))!==null,'terminal work cannot be queued for a Mac');
$macControl=['run_id'=>str_repeat('a',32),'request_key'=>str_repeat('b',32),'conversation_id'=>str_repeat('c',32),'origin_channel'=>'portal',
    'device_reference'=>$macReference,'session_id'=>$macSid,'intent'=>'Synthetic control','display_name'=>'Synthetic User'];
dx_check($macRefusal(fn()=>$shellSvc('control_start',$macControl))!==null,'computer control cannot start on a Mac');
$q=$p->prepare('SELECT state,task_id FROM desktop_interactive_sessions WHERE session_id=?');$q->execute([$macSid]);
dx_check($q->fetch()===['state'=>'paired','task_id'=>null],'refused Mac requests leave the pairing idle with no task');
dx_check((int)$p->query('SELECT COUNT(*) FROM endpoint_shell_actions WHERE agent_id=3')->fetchColumn()===0
    &&(int)$p->query('SELECT COUNT(*) FROM desktop_interactive_actions WHERE session_id='.$p->quote($macSid))->fetchColumn()===0,
    'no shell, terminal or desktop action row exists for the Mac');

// Authority still follows the device: losing eligibility closes presence too.
$p->exec("UPDATE agents SET agent_version='0.5.9' WHERE id=3");
dx_check($macRefusal(fn()=>$macNative('connection',['version'=>1]))==='device_unavailable'
    &&$macRefusal(fn()=>$shellSvc('state',['session_id'=>$macSid]))==='device_unavailable','a downgraded Mac loses companion presence and state');
$p->exec("UPDATE agents SET agent_version='0.6.0',client_id=11 WHERE id=3");
dx_check($macRefusal(fn()=>$macNative('connection',['version'=>1]))!==null&&$macRefusal(fn()=>$shellSvc('state',['session_id'=>$macSid]))!==null,
    'a reassigned Mac cannot keep its previous customer pairing');
$p->exec('UPDATE agents SET client_id=10 WHERE id=3');
dx_check($shellSvc('stop',['session_id'=>$macSid,'task_id'=>null])['state']==='stopped','Safeharbor can always stop a Mac pairing');
dx_check($shellSvc('state',['session_id'=>$macSid])['state']==='stopped','stopped Mac pairing stays stopped');
// Signing out of the Mac chat window ends its pairing too; the companion then has to start over.
$macLeaving=desktop_pair($p,$macRow(3),array_replace($macInput,['macos_session'=>100019]));
$shellSvc('bind',['session_id'=>$macLeaving['pairing_id']]);
dx_check($shellSvc('sign_out',['session_id'=>$macLeaving['pairing_id']])['state']==='revoked','Safeharbor can sign a Mac pairing out');
dx_check($macRefusal(fn()=>desktop_native_dispatch($p,$macLeaving['native_capability'],['contract'=>MP_DESKTOP_CONTRACT,
    'pairing_id'=>$macLeaving['pairing_id'],'operation'=>'connection','data'=>['version'=>1]]))==='unauthorized','a signed-out Mac companion has no pairing left to report presence on');
echo "PASS Westy Companion for Mac chat-only pairing database assertions\n";

// Computer control: the tenant now allows screen reading and computer use, so every chat-only
// refusal below holds even with the policy on.
$controlPolicy=westy_policy_defaults();$controlPolicy['screen_read']=true;$controlPolicy['computer_use']=true;
$p->prepare('UPDATE westy_tenant_policies SET capabilities_json=?,revision=revision+1 WHERE tenant_id=1')->execute([json_encode($controlPolicy)]);
$prefs=$shellSvc('terminal_preferences',[]);
$shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>endpoint_terminal_restriction_defaults(),'execution_guard'=>'allow']);
$controlCaps=json_encode(['macos_westy_companion','macos_westy_control']);
$p->prepare("INSERT INTO agents(id,tenant_id,client_id,hostname,display_name,os_name,is_archived,isolated,capabilities_json,agent_version)
    VALUES(7,1,10,'Synthetic Mac 7','','macOS 26.1',0,0,?,'0.7.0')")->execute([$controlCaps]);
$macPairing=static function(int $agent,string $version,int $login)use($p,$macRow,$macInput,$shellSvc):array{
    $paired=desktop_pair($p,$macRow($agent),array_replace($macInput,['macos_session'=>$login,'companion_version'=>$version]));
    $shellSvc('bind',['session_id'=>$paired['pairing_id']]);return $paired;
};
$nativeFor=static fn(array $paired):Closure=>static fn(string $op,array $data=[]):array=>desktop_native_dispatch($p,$paired['native_capability'],
    ['contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$paired['pairing_id'],'operation'=>$op,'data'=>$data]);
$controlFor=static fn(array $paired,int $agent):array=>['run_id'=>bin2hex(random_bytes(16)),'request_key'=>bin2hex(random_bytes(16)),
    'conversation_id'=>bin2hex(random_bytes(16)),'origin_channel'=>'portal','device_reference'=>mp_cp_device_reference($agent,$binding,$config['customer_portal']['secret']),
    'session_id'=>$paired['pairing_id'],'intent'=>'Read the synthetic Mac browser.','display_name'=>'Synthetic User'];
$sessionState=static function(string $sid)use($p):array{
    $q=$p->prepare('SELECT state,task_id FROM desktop_interactive_sessions WHERE session_id=?');$q->execute([$sid]);return $q->fetch();
};
$chatOnly=static function(array $paired,int $agent,string $why)use($nativeFor,$controlFor,$shellSvc,$macRefusal,$sessionState):void{
    $native=$nativeFor($paired);$sid=$paired['pairing_id'];
    dx_check($native('connection',['version'=>1])['state']==='paired','chat-only Mac keeps presence: '.$why);
    foreach([['poll',[]],['lease',[]],['cua_ready',['version'=>MP_CUA_CONTRACT]],['activate',['task_id'=>null,'epoch'=>null]],
        ['cua_result',[]],['stop',['task_id'=>null,'epoch'=>null,'reason'=>'native_stop']]] as [$op,$data])
        dx_check($macRefusal(fn()=>$native($op,$data))==='unsupported_platform','chat-only Mac native '.$op.' refused: '.$why);
    $state=$shellSvc('state',['session_id'=>$sid]);
    dx_check(!isset($state['desktop_engine'])&&!isset($state['control_version']),'chat-only Mac state offers no engine: '.$why);
    $task=['session_id'=>$sid,'task_id'=>str_repeat('7',32)];
    dx_check($macRefusal(fn()=>$shellSvc('control_start',$controlFor($paired,$agent)))==='unsupported_platform'
        &&$macRefusal(fn()=>$shellSvc('cua',$task+['request_key'=>str_repeat('8',32),'method'=>'tools/list','params_json'=>'{}']))==='unsupported_platform'
        &&$macRefusal(fn()=>$shellSvc('cua_result',$task+['action_id'=>str_repeat('9',32)]))==='unsupported_platform',
        'chat-only Mac cannot start or relay computer control: '.$why);
    dx_check($sessionState($sid)===['state'=>'paired','task_id'=>null],'refused chat-only Mac requests leave no task: '.$why);
};
$chatPair=$macPairing(7,'0.1.0',100030);
$chatOnly($chatPair,7,'Companion 0.1 on an agent that advertises control');
$chatOnly($macPairing(3,'0.2.0',100031),3,'Companion 0.2 on an agent without macos_westy_control');
$p->prepare('UPDATE agents SET capabilities_json=? WHERE id=3')->execute([$controlCaps]);
$chatOnly($macPairing(3,'0.2.0',100032),3,'Companion 0.2 on a 0.6.0 agent that advertises control');
$p->prepare('UPDATE agents SET capabilities_json=? WHERE id=3')->execute([$macCaps]);

// A 0.2 pairing on a control-capable agent runs the Windows task flow, without terminal presence.
$ctlPair=$macPairing(7,'0.2.0',100030);$ctlSid=$ctlPair['pairing_id'];$ctlNative=$nativeFor($ctlPair);
dx_check($sessionState($chatPair['pairing_id'])['state']==='revoked','Companion 0.2 on the same Mac login replaces its 0.1 pairing');
dx_check($ctlNative('connection',['version'=>1])['state']==='paired'&&$ctlNative('poll')['state']==='paired','an idle Mac control pairing keeps presence');
$ctl=$controlFor($ctlPair,7);$prepared=$shellSvc('control_start',$ctl);
dx_check($prepared['state']==='paired'&&$prepared['control_version']===2,'control prepares a v2 task for a control-capable Mac pairing');
dx_check($shellSvc('control_activate',$ctl)['state']==='consent_pending','activation releases exactly one Mac task grant');
$grant=$ctlNative('poll',['clock_version'=>1])['grant'];$ctlLocal=['task_id'=>$grant['task_id'],'epoch'=>$grant['epoch']];
dx_check($grant['contract']===MP_DESKTOP_CONTROL_V2&&$grant['session_id']===$ctlSid&&$grant['device_name']==='Synthetic Mac 7',
    'the Mac grant binds the exact current pairing');
dx_check($ctlNative('activate',$ctlLocal)['state']==='active','the Mac Companion starts the authorized task');
dx_check(!isset($shellSvc('state',['session_id'=>$ctlSid])['desktop_engine']),'no engine is offered before the Mac Companion reports one');
$ctlNative('cua_ready',['version'=>MP_CUA_CONTRACT]);$ctlNative('cua_ready',['version'=>MP_CUA_CONTRACT]);
$ctlState=$shellSvc('state',['session_id'=>$ctlSid]);
dx_check($ctlState['desktop_engine']===MP_CUA_CONTRACT&&$ctlState['control_version']===2&&$ctlState['state']==='active',
    'after cua_ready the Mac state reports westy-cua-v1 and control version 2');
$ctlIdentity=['session_id'=>$ctlSid,'task_id'=>$grant['task_id']];
$queued=$shellSvc('cua',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16)),'method'=>'tools/call','params_json'=>'{"name":"get_window_state","arguments":{"pid":321}}']);
$command=$ctlNative('poll')['cua'];
dx_check($command['contract']===MP_CUA_CONTRACT&&$command['action_id']===$queued['action_id']&&$command['task_id']===$grant['task_id']
    &&$command['permissions']===['browser'=>true,'desktop'=>true,'launch'=>true],'the Mac Companion claims the exact queued Cua call');
dx_check(!isset($ctlNative('poll')['cua']),'a claimed Mac Cua call is never delivered again');
$ctlNative('cua_result',['contract'=>MP_CUA_CONTRACT,'session_id'=>$ctlSid]+$ctlLocal+['action_id'=>$queued['action_id'],
    'state'=>'returned','reason'=>null,'finished_at'=>time(),'response'=>['content'=>[['type'=>'text','text'=>'synthetic Mac window']]]]);
$receipt=$shellSvc('cua_result',$ctlIdentity+['action_id'=>$queued['action_id']]);
dx_check($receipt['state']==='executed'&&$receipt['response']['content'][0]['text']==='synthetic Mac window','the Mac Cua result returns once to Safeharbor');
dx_check((int)$p->query('SELECT COUNT(*) FROM endpoint_shell_presence WHERE agent_id=7 AND policy_version=2')->fetchColumn()===0,
    'Mac control never borrows or writes terminal presence');

// Legacy, shell and terminal paths stay Windows-only, even for a control-capable Mac with an active task.
foreach([['consent',$ctlLocal+['window'=>'1','process_id'=>1,'application'=>'Finder']],['windows',$ctlLocal],['observation',$ctlLocal],
    ['approval',$ctlLocal],['result',$ctlLocal],['shell_poll',['policy_version'=>1]],['shell_pause',[]],
    ['terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]]] as [$op,$data])
    dx_check($macRefusal(fn()=>$ctlNative($op,$data))==='unsupported_platform','control-capable Mac native '.$op.' stays Windows-only');
$legacyStart=['session_id'=>$ctlSid,'request_key'=>bin2hex(random_bytes(16)),'conversation_id'=>bin2hex(random_bytes(16)),'origin_channel'=>'portal',
    'intent'=>'Synthetic request','display_name'=>'Synthetic User','allowed_origins'=>[]];
foreach([['start',$legacyStart],['start_auto',$legacyStart],
    ['action',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16)),'action'=>['observation_id'=>str_repeat('4',32),'kind'=>'click','x'=>1,'y'=>1,
        'amount'=>null,'text'=>null,'key'=>null,'url'=>null,'effect'=>'Synthetic click']]],
    ['observe',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16))]],['windows',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16))]],
    ['select',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16)),'inventory_id'=>bin2hex(random_bytes(16)),'window'=>'1','process_id'=>1]],
    ['launch',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16)),'inventory_id'=>bin2hex(random_bytes(16)),'application'=>'notepad.exe','arguments'=>[]]],
    ['observation',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16))]],['result',$ctlIdentity+['action_id'=>$queued['action_id']]]] as [$action,$input])
    dx_check($macRefusal(fn()=>$shellSvc($action,$input))==='unsupported_platform','Safeharbor '.$action.' stays Windows-only on a control-capable Mac');
$ctlReference=mp_cp_device_reference(7,$binding,$config['customer_portal']['secret']);
dx_check($macRefusal(fn()=>$shellSvc('shell_queue',array_replace($newInput(),['device_reference'=>$ctlReference])))==='device_unavailable'
    &&$macRefusal(fn()=>$shellSvc('terminal_queue',array_replace($terminalInput(),['device_reference'=>$ctlReference])))==='device_unavailable'
    &&(int)$p->query('SELECT COUNT(*) FROM endpoint_shell_actions WHERE agent_id=7')->fetchColumn()===0,
    'the shell and terminal services keep refusing a control-capable Mac at their strict device check');
dx_check($sessionState($ctlSid)===['state'=>'active','task_id'=>$grant['task_id']],'refused legacy requests leave the Mac task untouched');
dx_check($ctlNative('stop',$ctlLocal+['reason'=>'user_took_over'])['state']==='stopped'
    &&$shellSvc('state',['session_id'=>$ctlSid])['stop_reason']==='user_took_over','the Mac Companion can always stop its task');

// Withdrawing the control advertisement ends Mac control at once; Cancel still stops the task.
$ctlNative('connection',['version'=>1]);
$ctl=$controlFor($ctlPair,7);$shellSvc('control_start',$ctl);$shellSvc('control_activate',$ctl);
$grant=$ctlNative('poll',['clock_version'=>1])['grant'];$ctlLocal=['task_id'=>$grant['task_id'],'epoch'=>$grant['epoch']];$ctlNative('activate',$ctlLocal);
$ctlIdentity=['session_id'=>$ctlSid,'task_id'=>$grant['task_id']];
$pending=$shellSvc('cua',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16)),'method'=>'tools/list','params_json'=>'{}']);
$p->prepare('UPDATE agents SET capabilities_json=? WHERE id=7')->execute([$macCaps]);
$withdrawn=$shellSvc('state',['session_id'=>$ctlSid]);
dx_check($withdrawn['state']==='active'&&!isset($withdrawn['desktop_engine']),'a Mac that stops advertising control is no longer offered the engine');
dx_check($macRefusal(fn()=>$ctlNative('poll'))==='unsupported_platform'&&$macRefusal(fn()=>$ctlNative('lease'))==='unsupported_platform'
    &&$macRefusal(fn()=>$shellSvc('cua',$ctlIdentity+['request_key'=>bin2hex(random_bytes(16)),'method'=>'tools/list','params_json'=>'{}']))==='unsupported_platform',
    'a Mac that stops advertising control can neither take nor queue Cua work');
dx_check($shellSvc('control_cancel',$ctl)['state']==='stopped','Cancel still stops the Mac task after control is withdrawn');
$q=$p->prepare('SELECT state FROM desktop_interactive_actions WHERE action_id=?');$q->execute([$pending['action_id']]);
dx_check($q->fetchColumn()==='cancelled','the undelivered Mac Cua call is cancelled, never dispatched');
echo "PASS Westy computer control on Mac database assertions\n";
