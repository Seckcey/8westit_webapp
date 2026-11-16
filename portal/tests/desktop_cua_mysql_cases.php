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
echo "PASS $checks desktop and Cua database assertions\n";
require __DIR__.'/desktop_cua_wait_mysql_cases.php';
