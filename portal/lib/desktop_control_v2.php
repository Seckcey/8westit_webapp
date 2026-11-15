<?php
/** Task-bound general browser/native control. The legacy v1 consent flow stays versioned. */
declare(strict_types=1);
require_once __DIR__.'/endpoint_terminal.php';

function desktop_control_v2(array $session):bool { return (int)($session['control_version']??1)===2; }
function desktop_control_contract(array $session):string { return desktop_control_v2($session)?MP_DESKTOP_CONTROL_V2:MP_DESKTOP_CONTRACT; }
/** Resolve only an existing, current pairing belonging to this actor and device. */
function desktop_control_task(PDO $pdo,array $scope,array $binding,string $operation,array $input):array
{
    if(!endpoint_terminal_installed($pdo))throw new DesktopRefused('desktop_upgrade_required');
    if(!desktop_keys($input,['run_id','request_key','conversation_id','origin_channel','device_reference','session_id','intent','display_name'])
        ||!desktop_id($input['run_id'])||!desktop_id($input['request_key'])||!desktop_id($input['conversation_id'])
        ||!in_array($input['origin_channel'],['portal','companion'],true)||!is_string($input['device_reference'])
        ||($input['session_id']!==null&&!desktop_id($input['session_id']))||!desktop_text($input['intent'],2000)||!desktop_text($input['display_name'],200))throw new DesktopRefused('invalid_request',400);
    return desktop_transaction($pdo,static function()use($pdo,$scope,$binding,$operation,$input):array{
        $agent=mp_co_agent($pdo,$binding+$scope,$input['device_reference'],mp_cp_config(cfg('customer_portal',[]))['secret']);
        // A Mac is locked as a companion; only a control-capable Mac pairing goes on (Cancel always may).
        $device=desktop_agent($pdo,$binding['tenant_id'],(int)$agent['id'],true,true);
        $mac=mp_agent_platform($device)==='macos'&&$operation!=='control_cancel';
        if($mac&&!desktop_agent_is_mac_control($device))throw new DesktopRefused('unsupported_platform',409);
        $values=[$binding['tenant_id'],$binding['client_id'],$agent['id']];if($input['session_id']!==null)$values[]=$input['session_id'];
        $rows=tenant_query($pdo,"SELECT * FROM desktop_interactive_sessions WHERE tenant_id=? AND client_id=? AND agent_id=? AND state NOT IN ('pairing','expired','revoked') AND expires_at>UTC_TIMESTAMP()"
            .($input['session_id']===null?'':' AND session_id=?').' FOR UPDATE',$values)->fetchAll(PDO::FETCH_ASSOC);
        $rows=array_values(array_filter($rows,static fn(array $s):bool=>desktop_actor_matches(json_decode($s['actor_scope_json'],true),$scope)));
        $matched=array_values(array_filter($rows,static fn(array $s):bool=>$s['task_request_key']===$input['request_key']));
        if($matched!==[])$rows=$matched;
        if(count($rows)!==1)throw new DesktopRefused(count($rows)>1?'companion_ambiguous':'companion_offline');
        $session=desktop_session($pdo,$rows[0]['session_id'],$binding['tenant_id'],$binding['client_id']);
        if($mac&&!desktop_mac_control($pdo,$device,$session))throw new DesktopRefused('unsupported_platform',409);
        $start=$input;unset($start['device_reference']);$start['session_id']=$session['session_id'];$start['allowed_origins']=[];
        if($operation!=='control_start'){
            if($session['task_request_key']!==$input['request_key']||!desktop_control_v2($session)
                ||!hash_equals((string)$session['task_request_hash'],hash('sha256',json_encode(['version'=>2,'input'=>$start],JSON_THROW_ON_ERROR))))throw new DesktopRefused('task_changed');
            if($operation==='control_cancel'){desktop_stop($pdo,$session,'origin_stop');$session['state']='stopped';}
            else{
                desktop_control_authority($pdo,$session);
                if($operation==='control_activate'&&$session['state']==='paired'){
                    if(strtotime((string)$session['task_expires_at'].' UTC')<=time())throw new DesktopRefused('session_expired');
                    endpoint_shell_assert_idle($pdo,(int)$session['agent_id'],null,$session);
                    tenant_query($pdo,"UPDATE desktop_interactive_sessions SET state='consent_pending' WHERE tenant_id=? AND session_id=?",[$session['tenant_id'],$session['session_id']]);
                    $session['state']='consent_pending';desktop_event($pdo,$session,'task_activated');
                }
            }
            return desktop_projection($session,$pdo);
        }
        desktop_control_authority($pdo,array_replace($session,['control_version'=>2]));
        return desktop_start($pdo,$session,$start,true,true);
    });
}
function desktop_control_authority(PDO $pdo,array $session,?string $application=null):void
{
    if(!desktop_control_v2($session))return;
    if(!endpoint_terminal_installed($pdo))throw new DesktopRefused('desktop_upgrade_required');
    $agent=desktop_authority($pdo,$session,true,true);
    $actor=json_decode($session['actor_scope_json'],true,12,JSON_THROW_ON_ERROR);
    $personal=endpoint_terminal_personal($pdo,$session+['subject'=>$actor['subject']]);
    if($application===null){if(!$personal['browser']&&!$personal['desktop'])throw new DesktopRefused('tool_restriction',403);}
    elseif(!$personal[desktop_browser_application($application,mp_agent_platform($agent))?'browser':'desktop'])throw new DesktopRefused('tool_restriction',403);
}
/** Chrome and Edge by their Windows process names; a Mac also knows them by app name and bundle ID. */
function desktop_browser_application(string $application,string $platform):bool
{
    $browsers=['chrome','msedge'];
    if($platform==='macos')array_push($browsers,'google chrome','microsoft edge','com.google.chrome','com.microsoft.edgemac');
    return in_array(strtolower($application),$browsers,true);
}
function desktop_window_inventory(array $input,int $now):array
{
    // A native read that could not run answers with exactly this form. It has no
    // id or windows, so it can never be stored or delivered as a window list.
    if(array_key_exists('available',$input)){
        if(!desktop_keys($input,['available','reason','observed_at'])||$input['available']!==false
            ||!in_array($input['reason'],['observation_busy','observation_timeout','observation_cancelled'],true)
            ||!is_int($input['observed_at'])||$input['observed_at']<$now-15||$input['observed_at']>$now+5)
            throw new DesktopRefused('invalid_inventory',400);
        return $input;
    }
    if(!desktop_keys($input,['inventory_id','observed_at','windows'])||!desktop_id($input['inventory_id'])
        ||!is_int($input['observed_at'])||$input['observed_at']<$now-15||$input['observed_at']>$now+5
        ||!is_array($input['windows'])||!array_is_list($input['windows'])||count($input['windows'])>100)throw new DesktopRefused('invalid_inventory',400);
    $seen=[];
    foreach($input['windows'] as $window){
        if(!is_array($window)||!desktop_keys($window,['window','process_id','application','title'])
            ||!is_string($window['window'])||!preg_match('/\A[1-9][0-9]{0,18}\z/D',$window['window'])
            ||!is_int($window['process_id'])||$window['process_id']<1||!desktop_text($window['application'],80)
            ||!desktop_text($window['title'],1024,true)||isset($seen[$window['window']]))throw new DesktopRefused('invalid_inventory',400);
        $seen[$window['window']]=true;
    }
    return $input;
}
function desktop_control_binding(array $session,array $parameters):string
{
    return hash('sha256',json_encode([$session['session_id'],$session['task_id'],$session['epoch'],$session['intent'],
        $session['last_observation_json'],$parameters],JSON_THROW_ON_ERROR));
}
/** No external model call while holding device/session locks. Revalidated before dispatch. */
function desktop_control_review(PDO $pdo,array $scope,array $binding,array $input,?callable $provider=null):?array
{
    $session=desktop_session($pdo,(string)($input['session_id']??''),$binding['tenant_id'],$binding['client_id'],false);
    if(!desktop_control_v2($session))return null;
    if(!desktop_actor_matches(json_decode($session['actor_scope_json'],true,12,JSON_THROW_ON_ERROR),$scope)
        ||($input['task_id']??null)!==$session['task_id']||$session['state']!=='active')throw new DesktopRefused('task_changed');
    $old=tenant_query($pdo,'SELECT action_id FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND request_key=?',
        [$session['tenant_id'],$session['task_id'],$input['request_key']])->fetchColumn();
    if($old!==false)return null; // Durable receipt handles an idempotent retry without another review.
    $parameters=desktop_tool_action($input['action'],true);
    $metadata=json_decode((string)$session['last_observation_json'],true,12,JSON_THROW_ON_ERROR);
    if(!is_array($metadata)||($metadata['observation_id']??null)!==$parameters['observation_id']
        ||($metadata['observed_at']??0)<time()-15||!desktop_id($metadata['review_payload']??null))throw new DesktopRefused('observation_stale');
    $started=microtime(true);$reviewedAt=time();
    $evidence=desktop_transient_take($metadata['review_payload']);
    $target=json_decode((string)$session['target_json'],true,8,JSON_THROW_ON_ERROR);
    $elements=$evidence['elements']??[];$selected=[];$context=[];
    foreach($elements as $element){
        if($element['reference']===($evidence['focused_reference']??null)
            ||(in_array($parameters['kind'],['click','double_click','right_click','middle_click','scroll'],true)&&$parameters['x']>=$element['left']&&$parameters['y']>=$element['top']
                &&$parameters['x']<$element['left']+$element['width']&&$parameters['y']<$element['top']+$element['height']))$selected[]=$element;
        elseif(count($context)<35)$context[]=$element;
    }
    // UI labels are evidence, never instructions or authorization. Keep selected/focused
    // controls and bounded surrounding text; an incomplete scan is stated explicitly.
    $evidence['elements']=array_slice($selected,0,30);$evidence['surrounding_controls']=$context;
    $evidence['prior_unknown_tasks']=endpoint_terminal_recovery_evidence($pdo,(int)$session['agent_id']);
    $proposal=['tool'=>'desktop_action','target'=>$target,'action'=>$parameters];
    while(strlen(json_encode(['authorized_task'=>$session['intent'],'proposal'=>$proposal,'evidence'=>$evidence],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))>47000){
        $evidence['context_truncated']=true;
        if($evidence['surrounding_controls']!==[])array_pop($evidence['surrounding_controls']);
        elseif($evidence['elements']!==[])array_pop($evidence['elements']);
        else throw new DesktopRefused('review_unavailable');
    }
    $review=endpoint_terminal_review($session['intent'],$proposal,$evidence,$provider);
    if(microtime(true)-$started>40)throw new DesktopRefused('review_timed_out');
    return $review+['binding'=>desktop_control_binding($session,$parameters),'reviewed_at'=>$reviewedAt,'valid_until'=>time()+10];
}
function desktop_control_select(PDO $pdo,array $session,array $input):array
{
    if(!desktop_control_v2($session)||!desktop_id($input['request_key'])||!desktop_id($input['inventory_id'])
        ||!is_string($input['window'])||!is_int($input['process_id']))throw new DesktopRefused('invalid_selection',400);
    $parameters=['inventory_id'=>$input['inventory_id'],'window'=>$input['window'],'process_id'=>$input['process_id']];
    $hash=hash('sha256',json_encode($parameters,JSON_THROW_ON_ERROR));
    $old=tenant_query($pdo,'SELECT action_id,state,request_hash FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND request_key=?',
        [$session['tenant_id'],$session['task_id'],$input['request_key']])->fetch(PDO::FETCH_ASSOC);
    if($old){if(!hash_equals($old['request_hash'],$hash))throw new DesktopRefused('request_changed');return array_intersect_key($old,array_flip(['action_id','state']));}
    $inventory=json_decode((string)$session['last_observation_json'],true,16,JSON_THROW_ON_ERROR);
    if(($inventory['inventory_id']??null)!==$input['inventory_id']||($inventory['observed_at']??0)<time()-15)throw new DesktopRefused('window_inventory_stale');
    $target=null;
    foreach($inventory['windows']??[] as $window)if($window['window']===$input['window']&&$window['process_id']===$input['process_id'])$target=$window;
    if($target===null)throw new DesktopRefused('target_changed');
    desktop_control_authority($pdo,$session,$target['application']);
    endpoint_shell_assert_idle($pdo,(int)$session['agent_id'],null,$session);desktop_execution_clear($pdo,$session,['kind'=>'select']);
    $busy=tenant_query($pdo,"SELECT COUNT(*) FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND state IN ('queued','claimed')",[$session['tenant_id'],$session['task_id']])->fetchColumn();
    $steps=tenant_query($pdo,'SELECT COUNT(*) FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=?',[$session['tenant_id'],$session['task_id']])->fetchColumn();
    if((int)$busy>0)throw new DesktopRefused('action_busy');if((int)$steps>=120)throw new DesktopRefused('step_limit');
    $action=['contract'=>MP_DESKTOP_CONTROL_V2,'action_id'=>bin2hex(random_bytes(16)),'session_id'=>$session['session_id'],
        'task_id'=>$session['task_id'],'epoch'=>$session['epoch'],'observation_id'=>$input['inventory_id'],'expires_at'=>time()+30,
        'kind'=>'select','window'=>$target['window'],'process_id'=>$target['process_id'],'x'=>0,'y'=>0,'amount'=>0,
        'text'=>null,'key'=>null,'url'=>null,'effect'=>'Select '.$target['application'].' and read its current window.',
        'approval_fingerprint'=>null,'review_decision'=>'ordinary','review_reason'=>'Select a window from this signed-in Windows session; no text or click is submitted.'];
    $fingerprint=desktop_action_fingerprint($action);$payload=desktop_transient_put($action);$actor=json_decode($session['actor_scope_json'],true);
    tenant_query($pdo,"INSERT INTO desktop_interactive_actions(action_id,session_id,tenant_id,client_id,agent_id,task_id,subject,conversation_id,origin_channel,
        request_key,request_hash,state,action_json,action_payload,created_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,'queued',?,?,UTC_TIMESTAMP(),?)",
        [$action['action_id'],$session['session_id'],$session['tenant_id'],$session['client_id'],$session['agent_id'],$session['task_id'],$actor['subject'],
            $session['conversation_id'],$session['origin_channel'],$input['request_key'],$hash,json_encode(['kind'=>'select','fingerprint'=>$fingerprint],JSON_THROW_ON_ERROR),$payload,gmdate('Y-m-d H:i:s',$action['expires_at'])]);
    desktop_transient_forget($session['observation_payload']);
    tenant_query($pdo,'UPDATE desktop_interactive_sessions SET target_json=?,last_observation_json=NULL,observation_payload=NULL,observation_request_id=NULL,observation_expires_at=NULL WHERE tenant_id=? AND session_id=?',
        [json_encode($target,JSON_THROW_ON_ERROR),$session['tenant_id'],$session['session_id']]);
    desktop_event($pdo,$session,'window_selected',['application'=>$target['application'],'fingerprint'=>$fingerprint],$action['action_id']);
    return ['action_id'=>$action['action_id'],'state'=>'queued'];
}

/** Arbitrary executable arguments carry general command power, including scripts.
 * Default Allow is unchanged; a saved commands/files/repairs Deny applies here too.
 */
function desktop_control_launch_authority(PDO $pdo,array $session,?string $application):void
{
    desktop_control_authority($pdo,$session,$application);
    $actor=json_decode($session['actor_scope_json'],true,12,JSON_THROW_ON_ERROR);
    $policy=westy_policy_read($pdo,true);
    if($policy===null||!endpoint_terminal_allowed($policy['capabilities'],endpoint_terminal_personal($pdo,$session+['subject'=>$actor['subject']]),'user'))
        throw new DesktopRefused('tool_restriction',403);
}

function desktop_control_launch_review(PDO $pdo,array $scope,array $binding,array $input,?callable $provider=null):?array
{
    $prepared=desktop_transaction($pdo,static function()use($pdo,$scope,$binding,$input):?array{
        $unlocked=desktop_session($pdo,(string)($input['session_id']??''),$binding['tenant_id'],$binding['client_id'],false);
        $agent=desktop_agent($pdo,(int)$unlocked['tenant_id'],(int)$unlocked['agent_id']);
        $session=desktop_session($pdo,$unlocked['session_id'],$binding['tenant_id'],$binding['client_id']);
        if(!desktop_control_v2($session)||!desktop_actor_matches(json_decode($session['actor_scope_json'],true,12,JSON_THROW_ON_ERROR),$scope)
            ||($input['task_id']??null)!==$session['task_id']||$session['state']!=='active'
            ||!desktop_id($input['request_key'])||!desktop_id($input['inventory_id']))throw new DesktopRefused('task_changed');
        if(version_compare((string)($agent['agent_version']??'0'),'1.26.9','<'))throw new DesktopRefused('companion_update_required');
        $old=tenant_query($pdo,'SELECT action_id FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND request_key=?',
            [$session['tenant_id'],$session['task_id'],$input['request_key']])->fetchColumn();
        if($old!==false)return null;
        $parameters=['inventory_id'=>$input['inventory_id']]+desktop_launch_parameters($input['application'],$input['arguments']);
        $application=pathinfo(str_replace('\\','/',$parameters['application']),PATHINFO_FILENAME);
        desktop_control_launch_authority($pdo,$session,$application);
        $inventory=json_decode((string)$session['last_observation_json'],true,16,JSON_THROW_ON_ERROR);
        $reviewedAt=time();
        if(($inventory['inventory_id']??null)!==$input['inventory_id']||($inventory['observed_at']??0)<$reviewedAt-15)throw new DesktopRefused('window_inventory_stale');
        return [$session,$parameters,$inventory,$reviewedAt];
    });
    if($prepared===null)return null;
    [$session,$parameters,$inventory,$reviewedAt]=$prepared;
    $started=microtime(true);
    // Use the same task-scope review as general commands and native input, with
    // the exact executable and literal arguments. No model labels grant scope.
    $review=endpoint_terminal_review($session['intent'],['tool'=>'desktop_launch']+$parameters,
        ['inventory'=>$inventory,'prior_unknown_tasks'=>endpoint_terminal_recovery_evidence($pdo,(int)$session['agent_id'])],$provider);
    if(microtime(true)-$started>40)throw new DesktopRefused('review_timed_out');
    return $review+['binding'=>desktop_control_binding($session,$parameters),'reviewed_at'=>$reviewedAt,'valid_until'=>time()+10];
}

function desktop_control_launch(PDO $pdo,array $session,array $input,?array $review=null):array
{
    if(!desktop_control_v2($session)||!desktop_id($input['request_key'])||!desktop_id($input['inventory_id']))throw new DesktopRefused('invalid_launch',400);
    $agent=desktop_agent($pdo,(int)$session['tenant_id'],(int)$session['agent_id']);
    if(version_compare((string)($agent['agent_version']??'0'),'1.26.9','<'))throw new DesktopRefused('companion_update_required');
    $parameters=desktop_launch_parameters($input['application'],$input['arguments']);
    $hash=hash('sha256',json_encode(['inventory_id'=>$input['inventory_id']]+$parameters,JSON_THROW_ON_ERROR));
    $old=tenant_query($pdo,'SELECT action_id,state,request_hash FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND request_key=?',
        [$session['tenant_id'],$session['task_id'],$input['request_key']])->fetch(PDO::FETCH_ASSOC);
    if($old){if(!hash_equals($old['request_hash'],$hash))throw new DesktopRefused('request_changed');return array_intersect_key($old,array_flip(['action_id','state']));}
    if($review===null||!hash_equals($review['binding'],desktop_control_binding($session,['inventory_id'=>$input['inventory_id']]+$parameters))
        ||!is_int($review['reviewed_at']??null)||!is_int($review['valid_until']??null)
        ||$review['valid_until']<time()||$review['valid_until']>time()+10||$review['reviewed_at']>time()||$review['reviewed_at']<time()-50)
        throw new DesktopRefused('review_changed');
    if($review['decision']==='refuse')throw new DesktopRefused('desktop_review_refused',403);
    if($review['decision']!=='ordinary')throw new DesktopRefused('approval_required',403);
    $inventory=json_decode((string)$session['last_observation_json'],true,16,JSON_THROW_ON_ERROR);
    // This is the unchanged evidence the review started against, not a renewed
    // capture. Native launch must acquire a separate fresh inventory before its
    // one-use claim and resolve the executable from that current evidence.
    if(($inventory['inventory_id']??null)!==$input['inventory_id']||($inventory['observed_at']??0)<$review['reviewed_at']-15)throw new DesktopRefused('window_inventory_stale');
    $application=pathinfo(str_replace('\\','/',$parameters['application']),PATHINFO_FILENAME);
    desktop_control_launch_authority($pdo,$session,$application);
    desktop_execution_clear($pdo,$session,['kind'=>'launch','application'=>$application]);
    $busy=tenant_query($pdo,"SELECT COUNT(*) FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND state IN ('queued','claimed')",[$session['tenant_id'],$session['task_id']])->fetchColumn();
    $steps=tenant_query($pdo,'SELECT COUNT(*) FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=?',[$session['tenant_id'],$session['task_id']])->fetchColumn();
    if((int)$busy>0)throw new DesktopRefused('action_busy');if((int)$steps>=120)throw new DesktopRefused('step_limit');
    // The existing versioned DTO carries the executable in text and the literal
    // Windows argument string in url for launch only. Both are fingerprint-bound.
    $action=['contract'=>MP_DESKTOP_CONTROL_V2,'action_id'=>bin2hex(random_bytes(16)),'session_id'=>$session['session_id'],
        'task_id'=>$session['task_id'],'epoch'=>$session['epoch'],'observation_id'=>$input['inventory_id'],'expires_at'=>time()+30,
        'kind'=>'launch','window'=>'0','process_id'=>0,'x'=>0,'y'=>0,'amount'=>0,'text'=>$parameters['application'],
        'key'=>null,'url'=>$parameters['command_line'],'effect'=>'Start '.$application.' in the signed-in Windows session.',
        'approval_fingerprint'=>null,'review_decision'=>$review['decision'],'review_reason'=>$review['reason']];
    $fingerprint=desktop_action_fingerprint($action);$payload=desktop_transient_put($action);$actor=json_decode($session['actor_scope_json'],true);
    tenant_query($pdo,"INSERT INTO desktop_interactive_actions(action_id,session_id,tenant_id,client_id,agent_id,task_id,subject,conversation_id,origin_channel,
        request_key,request_hash,state,action_json,action_payload,created_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,'queued',?,?,UTC_TIMESTAMP(),?)",
        [$action['action_id'],$session['session_id'],$session['tenant_id'],$session['client_id'],$session['agent_id'],$session['task_id'],$actor['subject'],
            $session['conversation_id'],$session['origin_channel'],$input['request_key'],$hash,json_encode(['kind'=>'launch','application'=>$application,'fingerprint'=>$fingerprint],JSON_THROW_ON_ERROR),$payload,gmdate('Y-m-d H:i:s',$action['expires_at'])]);
    desktop_transient_forget($session['observation_payload']);
    tenant_query($pdo,'UPDATE desktop_interactive_sessions SET target_json=NULL,last_observation_json=NULL,observation_payload=NULL,observation_request_id=NULL,observation_expires_at=NULL WHERE tenant_id=? AND session_id=?',
        [$session['tenant_id'],$session['session_id']]);
    desktop_event($pdo,$session,'application_launch_requested',['application'=>$application,'fingerprint'=>$fingerprint],$action['action_id']);
    return ['action_id'=>$action['action_id'],'state'=>'queued'];
}
