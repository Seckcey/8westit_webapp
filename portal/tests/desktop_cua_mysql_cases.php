<?php
/** Runs inside the existing real-MySQL desktop fixture; no endpoint/driver calls. */
$prefs=$shellSvc('terminal_preferences',[]);
$shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>endpoint_terminal_restriction_defaults(),'execution_guard'=>'allow']);
$i=$controlInput();$prepared=$shellSvc('control_start',$i);$shellSvc('control_activate',$i);
$grant=$shellNative('poll',['clock_version'=>1])['grant'];$local=['task_id'=>$grant['task_id'],'epoch'=>$grant['epoch']];
$shellNative('activate',$local);$identity=['session_id'=>$pair['pairing_id'],'task_id'=>$grant['task_id']];
dx_check(!isset($shellSvc('state',['session_id'=>$pair['pairing_id']])['desktop_engine']),'legacy native peer is not silently upgraded');
$shellNative('cua_ready',['version'=>MP_CUA_CONTRACT]);$shellNative('cua_ready',['version'=>MP_CUA_CONTRACT]);
dx_check($shellSvc('state',['session_id'=>$pair['pairing_id']])['desktop_engine']===MP_CUA_CONTRACT,'native engine advertisement reaches the authenticated model boundary');
$cuaInput=static fn(string $method,string $params):array=>$identity+['request_key'=>bin2hex(random_bytes(16)),'method'=>$method,'params_json'=>$params];
foreach([['initialize','{}'],['tools/call','[]'],['tools/call','{"name":"click","arguments":{"_grant":true}}'],
    ['resources/read','{"uri":"file:///private"}']] as [$method,$params])
    dx_check(dx_denied(fn()=>$shellSvc('cua',$cuaInput($method,$params))),'invalid MCP envelope cannot reach the driver');
$input=$cuaInput('tools/call','{"name":"get_window_state","arguments":{"pid":123}}');
$queued=$shellSvc('cua',$input);
dx_check($shellSvc('cua',$input)===$queued,'same request key returns its receipt without a second dispatch');
$changed=$input;$changed['params_json']='{"name":"click","arguments":{"pid":123}}';
dx_check(dx_denied(fn()=>$shellSvc('cua',$changed)),'same request key cannot acquire a different effect');
$foreign=$shellScope;$foreign['subject']='t10u13';
dx_check(dx_denied(fn()=>$shellSvc('cua_result',$identity+['action_id'=>$queued['action_id']],$foreign)),'another actor cannot read the private Cua result');
$command=$shellNative('poll',['clock_version'=>1])['cua'];
dx_check($command['contract']===MP_CUA_CONTRACT&&$command['params_json']===$input['params_json']
    &&$command['task_id']===$grant['task_id']&&$command['epoch']===$grant['epoch']&&$command['permissions']===['browser'=>true,'desktop'=>true,'launch'=>true],
    'exact opaque MCP arguments and authoritative task/category permissions reach the native peer');
dx_check(!isset($shellNative('poll')['cua']),'claimed Cua action is never delivered again');
$response=['isError'=>true,'structuredContent'=>['code'=>'background_unavailable','target_class'=>'PRIVATE_WINDOW',
    'actual_text'=>'PRIVATE café 漢字','actual_url'=>'https://example.invalid/PRIVATE_PATH'],
    'content'=>[['type'=>'image','mimeType'=>'image/png','data'=>base64_encode('PRIVATE_PIXELS')]]];
$result=['contract'=>MP_CUA_CONTRACT,'session_id'=>$pair['pairing_id']]+$local+['action_id'=>$queued['action_id'],
    'state'=>'returned','reason'=>null,'finished_at'=>time(),'response'=>$response];
$wrong=$result;$wrong['epoch']=bin2hex(random_bytes(16));
dx_check(dx_denied(fn()=>$shellNative('cua_result',$wrong)),'stale task generation cannot supply a result');
$shellNative('cua_result',$result);
$receipt=$shellSvc('cua_result',$identity+['action_id'=>$queued['action_id']]);
dx_check($receipt['state']==='refused'&&$receipt['result']['state']==='returned'&&$receipt['result']['driver_error']
    &&$receipt['response']===$response,'driver error, real text and pixels survive the one-time relay without a success rewrite');
$again=$shellSvc('cua_result',$identity+['action_id'=>$queued['action_id']]);
dx_check(isset($again['response_unavailable'])&&!isset($again['response']),'a repeated receipt preserves outcome without replaying pixels or tokens');
dx_check(!str_contains(json_encode($p->query('SELECT action_json,result_json FROM desktop_interactive_actions')->fetchAll()),'PRIVATE_')
    &&!str_contains(json_encode($p->query('SELECT details_json FROM desktop_interactive_events')->fetchAll()),'PRIVATE_'),'raw Cua data never enters durable SQL history');
dx_check(dx_denied(fn()=>$shellNative('cua_result',$result)),'a duplicate driver result cannot refill transient output');
dx_check(!desktop_action_mutates(['kind'=>'cua','method'=>'resources/read'])
    &&!desktop_action_mutates(['kind'=>'cua','method'=>'tools/call','tool'=>'get_window_state'])
    &&!desktop_action_mutates(['kind'=>'cua','method'=>'tools/call','tool'=>'get_browser_state'])
    &&desktop_action_mutates(['kind'=>'cua','method'=>'tools/call','tool'=>'click']),'read evidence remains available under the existing optional execution guard');
$queued=$shellSvc('cua',$cuaInput('tools/call','{"name":"get_browser_state","arguments":{}}'));
$prefs=$shellSvc('terminal_preferences',[]);$restrictions=$prefs['restrictions'];$restrictions['browser']=false;
$shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>$restrictions,'execution_guard'=>'allow']);
dx_check(!isset($shellNative('poll')['cua'])&&$shellSvc('cua_result',$identity+['action_id'=>$queued['action_id']])['state']==='refused',
    'an explicit browser Deny changed after queueing prevents dispatch');
dx_check(dx_denied(fn()=>$shellSvc('cua',$cuaInput('tools/call','{"name":"get_browser_state","arguments":{}}'))),
    'an explicit browser Deny also rejects a newly queued browser observation');
$prefs=$shellSvc('terminal_preferences',[]);
$shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>endpoint_terminal_restriction_defaults(),'execution_guard'=>'allow']);
$queued=$shellSvc('cua',$cuaInput('tools/call','{"name":"type_text","arguments":{"pid":123,"text":"PRIVATE_PENDING"}}'));
$shellNative('poll');$shellSvc('stop',$identity);
dx_check(!isset($shellNative('poll')['cua'])&&$shellSvc('cua_result',$identity+['action_id'=>$queued['action_id']])['state']==='unknown',
    'Stop after claim retains uncertainty and never redelivers the action');

// Browser identity: Windows keeps its process names; a Mac also knows Chrome and Edge by app name and bundle ID.
foreach(['chrome','msedge','MSEdge'] as $name)
    dx_check(desktop_browser_application($name,'windows')&&desktop_browser_application($name,'macos'),'Windows browser process names are unchanged: '.$name);
foreach(['Google Chrome','Microsoft Edge','com.google.Chrome','com.microsoft.edgemac','GOOGLE CHROME'] as $name)
    dx_check(desktop_browser_application($name,'macos')&&!desktop_browser_application($name,'windows'),'a Mac browser is known by app name or bundle ID: '.$name);
foreach(['Safari','com.apple.Safari','Calculator','Google Chrome Helper','notepad'] as $name)
    dx_check(!desktop_browser_application($name,'macos'),'any other Mac app is a desktop app: '.$name);
// launch_app on a Mac follows Cua Driver 0.34.0's closed macOS schema and refuses Windows app identities.
$macLaunch=static function(array $arguments):?string{try{return desktop_cua_mac_launch((object)$arguments);}catch(DesktopRefused){return null;}};
$label=static fn(array $arguments):string=>substr(json_encode($arguments,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE),0,100);
foreach([
    [['bundle_id'=>'com.apple.calculator'],'com.apple.calculator'],[['name'=>'Calculator'],'Calculator'],
    [['name'=>'Google Chrome.app'],'Google Chrome'],[['name'=>'/Applications/Google Chrome.app'],'Google Chrome'],
    [['name'=>'/System/Applications/Calculator.app'],'Calculator'],[['name'=>'/System/Applications/Utilities/Terminal.app'],'Terminal'],
    [['name'=>'com.microsoft.edgemac'],'com.microsoft.edgemac'],[['name'=>'微信'],'微信'],[['name'=>str_repeat('a',128)],str_repeat('a',128)],
    [['bundle_id'=>'com.apple.TextEdit','name'=>'Google Chrome'],'com.apple.TextEdit'],
    [['bundle_id'=>'com.apple.finder','urls'=>['/Users/Shared'],'webkit_inspector_port'=>9222,'creates_new_application_instance'=>true,
        'additional_arguments'=>['--synthetic'],'session'=>'model-label'],'com.apple.finder'],
] as [$arguments,$application])
    dx_check($macLaunch($arguments)===$application,'a Mac launch accepts '.$label($arguments));
foreach([[],['urls'=>['https://example.invalid/']],['aumid'=>'Microsoft.WindowsNotepad_8wekyb3d8bbwe!App'],
    ['bundle_id'=>'Microsoft.WindowsNotepad_8wekyb3d8bbwe!App'],['name'=>'Microsoft.WindowsCalculator_8wekyb3d8bbwe!App'],
    ['path'=>'C:\\Windows\\System32\\notepad.exe'],['launch_path'=>'/Applications/Safari.app'],['name'=>'notepad.exe'],['name'=>'Notepad.EXE'],
    ['bundle_id'=>'notepad.exe'],['name'=>'C:\\Windows\\notepad.exe'],['name'=>'/Applications/Utilities/Terminal.app'],
    ['name'=>'/Users/Shared/Synthetic.app'],['name'=>'/Applications/../private/tmp/Synthetic.app'],['name'=>'../Synthetic'],
    ['name'=>'/Applications/Safari.app/Contents/MacOS/Safari'],['name'=>'Safari','start_minimized'=>true],
    ['bundle_id'=>'com.google.Chrome','cdp_debugging_port'=>9222],['name'=>''],['name'=>'   '],['name'=>"Safari\n"],
    ['name'=>str_repeat('a',129)],['bundle_id'=>'chrome'],['bundle_id'=>'com..google'],['bundle_id'=>123],['name'=>['Safari']],
    ['bundle_id'=>null,'name'=>null]] as $arguments)
    dx_check($macLaunch($arguments)===null,'a Mac launch refuses '.$label($arguments));

// A control-capable Westy Companion for Mac 0.2 pairing: the same checks through the real queue.
$refusal=static function(callable $run):?string{try{$run();return null;}catch(DesktopRefused|CustomerPortalRefused $error){return $error->reason;}};
$p->exec('ALTER TABLE agents ADD COLUMN capabilities_json TEXT NULL');
$p->prepare("INSERT INTO agents(id,tenant_id,client_id,hostname,display_name,os_name,agent_version,capabilities_json) VALUES(7,1,10,'Synthetic Mac','','macOS 26.1','0.7.0',?)")
    ->execute([json_encode(['macos_westy_companion','macos_westy_control'])]);
$macPair=desktop_pair($p,$p->query('SELECT * FROM agents WHERE id=7')->fetch(),
    ['contract'=>MP_DESKTOP_CONTRACT,'macos_uid'=>501,'macos_session'=>100040,'companion_version'=>'0.2.0']);
$macSid=$macPair['pairing_id'];
$macNative=static fn(string $op,array $data=[]):array=>desktop_native_dispatch($p,$macPair['native_capability'],
    ['contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$macSid,'operation'=>$op,'data'=>$data]);
$shellSvc('bind',['session_id'=>$macSid]);$macNative('connection',['version'=>1]);
$macControl=['run_id'=>bin2hex(random_bytes(16)),'request_key'=>bin2hex(random_bytes(16)),'conversation_id'=>bin2hex(random_bytes(16)),
    'origin_channel'=>'portal','device_reference'=>mp_cp_device_reference(7,$binding,$config['customer_portal']['secret']),'session_id'=>$macSid,
    'intent'=>'Open the synthetic Mac apps.','display_name'=>'Synthetic User'];
$shellSvc('control_start',$macControl);$shellSvc('control_activate',$macControl);
$macGrant=$macNative('poll',['clock_version'=>1])['grant'];$macLocal=['task_id'=>$macGrant['task_id'],'epoch'=>$macGrant['epoch']];
$macNative('activate',$macLocal);$macNative('cua_ready',['version'=>MP_CUA_CONTRACT]);
dx_check($shellSvc('state',['session_id'=>$macSid])['desktop_engine']===MP_CUA_CONTRACT,'the control-capable Mac pairing offers westy-cua-v1');
$macIdentity=['session_id'=>$macSid,'task_id'=>$macGrant['task_id']];
$macLaunchCall=static fn(array $arguments):array=>$macIdentity+['request_key'=>bin2hex(random_bytes(16)),'method'=>'tools/call',
    'params_json'=>json_encode(['name'=>'launch_app','arguments'=>(object)$arguments],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)];
$macActions=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM desktop_interactive_actions WHERE agent_id=7')->fetchColumn();
$recordedApplication=static function(string $action)use($p):?string{
    $q=$p->prepare('SELECT action_json FROM desktop_interactive_actions WHERE action_id=?');$q->execute([$action]);
    return json_decode((string)$q->fetchColumn(),true)['application']??null;
};
$macSettle=static function(array $queued)use($macNative,$macSid,$macLocal):array{
    $reply=$macNative('poll');
    dx_check(($reply['cua']['action_id']??null)===$queued['action_id'],'an accepted Mac launch reaches the native peer once');
    $macNative('cua_result',['contract'=>MP_CUA_CONTRACT,'session_id'=>$macSid]+$macLocal+['action_id'=>$queued['action_id'],
        'state'=>'returned','reason'=>null,'finished_at'=>time(),'response'=>['content'=>[]]]);
    return $reply['cua'];
};
$setMacRestrictions=static function(array $changes)use($shellSvc):void{
    $prefs=$shellSvc('terminal_preferences',[]);
    $shellSvc('terminal_preferences',['revision'=>$prefs['revision'],'restrictions'=>array_replace(endpoint_terminal_restriction_defaults(),$changes),'execution_guard'=>'allow']);
};
$launch=$macLaunchCall(['name'=>'/Applications/Google Chrome.app','urls'=>['https://example.invalid/']]);
$queued=$shellSvc('cua',$launch);
dx_check($recordedApplication($queued['action_id'])==='Google Chrome','a Mac launch records the app that decides its category');
dx_check($macSettle($queued)['params_json']===$launch['params_json'],'the exact Mac launch arguments reach the native peer unchanged');
$before=$macActions();
foreach([['aumid'=>'Microsoft.WindowsNotepad_8wekyb3d8bbwe!App'],['bundle_id'=>'Microsoft.WindowsNotepad_8wekyb3d8bbwe!App'],
    ['path'=>'C:\\Windows\\System32\\notepad.exe'],['name'=>'notepad.exe'],['name'=>'/Users/Shared/Synthetic.app']] as $arguments)
    dx_check($refusal(fn()=>$shellSvc('cua',$macLaunchCall($arguments)))==='invalid_cua_request','the queue refuses a Mac launch of '.$label($arguments));
dx_check($macActions()===$before,'a refused Mac launch never reaches the queue');
$setMacRestrictions(['browser'=>false]);
foreach([['name'=>'Google Chrome'],['bundle_id'=>'com.microsoft.edgemac'],['name'=>'/Applications/Microsoft Edge.app'],
    ['bundle_id'=>'com.google.Chrome','name'=>'Calculator']] as $arguments)
    dx_check($refusal(fn()=>$shellSvc('cua',$macLaunchCall($arguments)))==='tool_restriction','a browser Deny refuses a Mac browser launch: '.$label($arguments));
$queued=$shellSvc('cua',$macLaunchCall(['bundle_id'=>'com.apple.calculator']));
dx_check($recordedApplication($queued['action_id'])==='com.apple.calculator','a browser Deny still queues a Mac desktop app launch');
$macSettle($queued);
$setMacRestrictions(['desktop'=>false]);
foreach([['name'=>'Calculator'],['bundle_id'=>'com.apple.Safari'],['name'=>'/System/Applications/Utilities/Terminal.app']] as $arguments)
    dx_check($refusal(fn()=>$shellSvc('cua',$macLaunchCall($arguments)))==='tool_restriction','a desktop Deny refuses a Mac desktop app launch: '.$label($arguments));
$queued=$shellSvc('cua',$macLaunchCall(['bundle_id'=>'com.google.Chrome']));
$setMacRestrictions(['browser'=>false]);
dx_check(!isset($macNative('poll')['cua'])&&$shellSvc('cua_result',$macIdentity+['action_id'=>$queued['action_id']])['state']==='refused',
    'a browser Deny saved after queueing stops a Mac browser launch before dispatch');
$setMacRestrictions([]);
$shellSvc('stop',$macIdentity);
// Windows keeps its existing launch_app checks on the device; the portal adds no Mac rule there.
$shellNative('terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME]);$shellNative('poll');
$windowsControl=$controlInput();$shellSvc('control_start',$windowsControl);$shellSvc('control_activate',$windowsControl);
$windowsGrant=$shellNative('poll',['clock_version'=>1])['grant'];$shellNative('activate',['task_id'=>$windowsGrant['task_id'],'epoch'=>$windowsGrant['epoch']]);
$windowsIdentity=['session_id'=>$pair['pairing_id'],'task_id'=>$windowsGrant['task_id']];
$windowsLaunch=$shellSvc('cua',$windowsIdentity+['request_key'=>bin2hex(random_bytes(16)),'method'=>'tools/call',
    'params_json'=>'{"name":"launch_app","arguments":{"path":"C:\\\\Windows\\\\notepad.exe"}}']);
dx_check($windowsLaunch['state']==='queued'&&$recordedApplication($windowsLaunch['action_id'])===null,
    'a Windows launch_app keeps its device-side checks and records no Mac app');
$shellSvc('stop',$windowsIdentity);
echo "PASS $checks desktop and Cua database assertions\n";
