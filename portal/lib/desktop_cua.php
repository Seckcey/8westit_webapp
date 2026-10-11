<?php
/** Direct MCP relay on the existing actor/device-bound desktop queue. No new schema. */
declare(strict_types=1);
const MP_CUA_CONTRACT = 'westy-cua-v1';

function desktop_cua_available(PDO $pdo,array $session):bool
{
    return tenant_query($pdo,"SELECT id FROM desktop_interactive_events WHERE tenant_id=? AND session_id=? AND event='cua_ready' LIMIT 1",
        [$session['tenant_id'],$session['session_id']])->fetchColumn()!==false;
}

/** Validate only the transport envelope; upstream owns tool shapes and references. */
function desktop_cua_parameters(mixed $method,mixed $wire):array
{
    if(!is_string($method)||!in_array($method,['tools/list','tools/call','resources/list','resources/read'],true)
        ||!is_string($wire)||strlen($wire)>60000)throw new DesktopRefused('invalid_cua_request',400);
    try{$object=json_decode($wire,false,32,JSON_THROW_ON_ERROR);}catch(JsonException){throw new DesktopRefused('invalid_cua_request',400);}
    if(!$object instanceof stdClass)throw new DesktopRefused('invalid_cua_request',400);
    $parameters=(array)$object;
    if($method==='tools/call'){
        if(!desktop_keys($parameters,['name','arguments'])||!is_string($parameters['name'])
            ||!preg_match('/\A[a-z][a-z0-9_]{0,99}\z/D',$parameters['name'])||!$parameters['arguments'] instanceof stdClass)
            throw new DesktopRefused('invalid_cua_request',400);
        foreach((array)$parameters['arguments'] as $key=>$value)if(str_starts_with((string)$key,'_'))throw new DesktopRefused('invalid_cua_request',400);
    }elseif($method==='resources/read'){
        if(!desktop_keys($parameters,['uri'])||!is_string($parameters['uri'])||!str_starts_with($parameters['uri'],'skill://cua-driver/')
            ||strlen($parameters['uri'])>200)throw new DesktopRefused('invalid_cua_request',400);
    }elseif(!desktop_keys($parameters,[])&&!desktop_keys($parameters,['cursor']))throw new DesktopRefused('invalid_cua_request',400);
    return $parameters;
}

function desktop_cua_queue(PDO $pdo,array $session,array $input):array
{
    if(!desktop_control_v2($session)||!desktop_cua_available($pdo,$session))throw new DesktopRefused('companion_update_required');
    if(!desktop_id($input['request_key']))throw new DesktopRefused('invalid_request',400);
    $parameters=desktop_cua_parameters($input['method'],$input['params_json']);
    $hash=hash('sha256',$input['method']."\n".$input['params_json']);
    $old=tenant_query($pdo,'SELECT action_id,state,request_hash FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND request_key=?',
        [$session['tenant_id'],$session['task_id'],$input['request_key']])->fetch(PDO::FETCH_ASSOC);
    if($old){if(!hash_equals($old['request_hash'],$hash))throw new DesktopRefused('request_changed');return array_intersect_key($old,array_flip(['action_id','state']));}
    $metadata=['kind'=>'cua','method'=>$input['method'],'tool'=>$parameters['name']??null,'fingerprint'=>$hash,'permissions'=>desktop_cua_permissions($pdo,$session)];
    desktop_cua_authority($pdo,$session,$metadata);
    desktop_execution_clear($pdo,$session,$metadata);
    $busy=tenant_query($pdo,"SELECT COUNT(*) FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND state IN ('queued','claimed')",[$session['tenant_id'],$session['task_id']])->fetchColumn();
    $steps=tenant_query($pdo,'SELECT COUNT(*) FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=?',[$session['tenant_id'],$session['task_id']])->fetchColumn();
    if((int)$busy>0)throw new DesktopRefused('action_busy');if((int)$steps>=120)throw new DesktopRefused('step_limit');
    $action=['contract'=>MP_CUA_CONTRACT,'action_id'=>bin2hex(random_bytes(16)),'session_id'=>$session['session_id'],
        'task_id'=>$session['task_id'],'epoch'=>$session['epoch'],'expires_at'=>min(time()+60,strtotime($session['task_expires_at'].' UTC')),
        'method'=>$input['method'],'params_json'=>$input['params_json'],'permissions'=>$metadata['permissions']];
    $actor=json_decode($session['actor_scope_json'],true,12,JSON_THROW_ON_ERROR);
    $payload=desktop_transient_put($action);
    tenant_query($pdo,"INSERT INTO desktop_interactive_actions(action_id,session_id,tenant_id,client_id,agent_id,task_id,subject,conversation_id,origin_channel,
        request_key,request_hash,state,action_json,action_payload,created_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,'queued',?,?,UTC_TIMESTAMP(),?)",
        [$action['action_id'],$session['session_id'],$session['tenant_id'],$session['client_id'],$session['agent_id'],$session['task_id'],$actor['subject'],
            $session['conversation_id'],$session['origin_channel'],$input['request_key'],$hash,json_encode($metadata,JSON_THROW_ON_ERROR),$payload,gmdate('Y-m-d H:i:s',$action['expires_at'])]);
    desktop_event($pdo,$session,'cua_queued',$metadata,$action['action_id']);
    return ['action_id'=>$action['action_id'],'state'=>'queued'];
}

function desktop_cua_permissions(PDO $pdo,array $session):array
{
    $actor=json_decode($session['actor_scope_json'],true,12,JSON_THROW_ON_ERROR);
    $personal=endpoint_terminal_personal($pdo,$session+['subject'=>$actor['subject']]);
    $policy=westy_policy_read($pdo,true);
    return ['browser'=>$personal['browser'],'desktop'=>$personal['desktop'],
        'launch'=>$policy!==null&&endpoint_terminal_allowed($policy['capabilities'],$personal,'user')];
}
function desktop_cua_authority(PDO $pdo,array $session,array $metadata):void
{
    if(($metadata['kind']??null)!=='cua')return;
    $permissions=desktop_cua_permissions($pdo,$session);$tool=$metadata['tool']??null;
    // A live reduction of the policy stops an already claimed call on its next
    // existing lease. New native calls receive the actual current preferences.
    foreach($metadata['permissions']??[] as $key=>$allowed)
        if($allowed&&!($permissions[$key]??false))throw new DesktopRefused('tool_restriction',403);
    if($tool!==null&&(str_starts_with($tool,'browser_')||$tool==='get_browser_state')&&!$permissions['browser'])throw new DesktopRefused('tool_restriction',403);
    if($tool==='launch_app'&&!$permissions['launch'])throw new DesktopRefused('tool_restriction',403);
}

function desktop_cua_result(PDO $pdo,array $session,array $data):array
{
    if(!desktop_keys($data,['contract','session_id','task_id','epoch','action_id','state','reason','finished_at','response'])
        ||$data['contract']!==MP_CUA_CONTRACT||$data['session_id']!==$session['session_id']||$data['task_id']!==$session['task_id']||$data['epoch']!==$session['epoch']
        ||!desktop_id($data['action_id'])||!in_array($data['state'],['returned','refused','unknown'],true)
        ||!is_int($data['finished_at'])||$data['finished_at']>time()+5||$data['finished_at']<time()-60
        ||($data['reason']!==null&&!desktop_text($data['reason'],80))
        ||($data['state']==='returned'?!is_array($data['response']):$data['response']!==null))throw new DesktopRefused('invalid_result',400);
    $action=tenant_query($pdo,'SELECT state,action_json FROM desktop_interactive_actions WHERE tenant_id=? AND session_id=? AND task_id=? AND action_id=? FOR UPDATE',
        [$session['tenant_id'],$session['session_id'],$session['task_id'],$data['action_id']])->fetch(PDO::FETCH_ASSOC);
    if(!$action||$action['state']!=='claimed'||(json_decode($action['action_json'],true)['kind']??null)!=='cua')throw new DesktopRefused('action_unavailable');
    // Screen, DOM and typed text remain in the existing private volatile store.
    // The durable receipt records that MCP returned, never an invented UI pass.
    $payload=$data['response']===null?null:desktop_transient_put($data['response']);
    $receipt=$data;unset($receipt['response']);$receipt['cua_payload']=$payload;
    $receipt['driver_error']=($data['response']['isError']??false)===true;
    $state=$data['state']==='returned'?($receipt['driver_error']?'refused':'executed'):$data['state'];
    tenant_query($pdo,'UPDATE desktop_interactive_actions SET state=?,result_json=?,finished_at=UTC_TIMESTAMP() WHERE tenant_id=? AND action_id=?',
        [$state,json_encode($receipt,JSON_THROW_ON_ERROR),$session['tenant_id'],$data['action_id']]);
    desktop_event($pdo,$session,'cua_result',['state'=>$data['state'],'driver_error'=>$receipt['driver_error'],'reason'=>$data['reason']],$data['action_id']);
    if($data['state']==='unknown')desktop_stop($pdo,$session,'result_unknown');
    return ['ok'=>true,'state'=>$data['state']==='unknown'?'stopped':'active'];
}

function desktop_cua_receipt(PDO $pdo,array $session,array $input):array
{
    $receipt=desktop_result_receipt($pdo,$session,$input);
    if(($receipt['result']['contract']??null)!==MP_CUA_CONTRACT)return $receipt;
    $payload=$receipt['result']['cua_payload']??null;unset($receipt['result']['cua_payload']);
    if($payload!==null){
        try{$receipt['response']=desktop_transient_take($payload);}
        catch(DesktopRefused $error){$receipt['response_unavailable']=$error->reason;}
    }
    // A second receipt read can recover state, never repeat the action or claim
    // stale screenshots/tokens are still current after their single delivery.
    return $receipt;
}
