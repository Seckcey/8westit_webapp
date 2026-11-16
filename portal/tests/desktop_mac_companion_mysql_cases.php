<?php
/**
 * Included at the end of the connection-renewal fixture. Westy Companion for Mac 0.1 is chat-only:
 * it may pair, report presence, and be bound, read, renewed or stopped by Safeharbor. Every screen,
 * control, shell and terminal path must keep refusing a Mac. Synthetic rows only.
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
    ['companion_version'=>'0.1.1'],['companion_version'=>'0.2.0'],['companion_version'=>null],['contract'=>'westy-desktop-v2']] as $change){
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
dx_check(str_ends_with($macPair['portal_url'],'/portal/desktop.php?pair='.$macPair['pairing_id']),
    'the Mac Companion 0.1 still receives exactly ?pair=<id>, which is all it accepts');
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
