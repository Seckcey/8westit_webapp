<?php
declare(strict_types=1);
require_once __DIR__.'/desktop_sessions.php';

function desktop_actor_matches(array $stored,array $current): bool
{
    foreach(['provider_slug','customer_id','identity_tenant_slug','subject','session_version','role'] as $field)
        if(($stored[$field]??null)!==($current[$field]??null))return false;
    return mp_ca_json($stored)===mp_ca_json($current);
}
function desktop_projection(array $row): array
{
    return ['session_id'=>$row['session_id'],'device_name'=>$row['device_name'],'task_id'=>$row['task_id'],'conversation_id'=>$row['conversation_id'],
        'origin_channel'=>$row['origin_channel'],'state'=>$row['state'],
        'connected'=>strtotime($row['last_native_at'].' UTC')>time()-15,
        'expires_at'=>strtotime($row['expires_at'].' UTC')];
}
function desktop_service_dispatch(PDO $pdo,array $request): array
{
    if(!desktop_keys($request,['action','scope','input'])||!is_string($request['action'])||!is_array($request['scope'])
        ||!is_array($request['input']))throw new DesktopRefused('invalid_request',400);
    $scope=desktop_scope($request['scope']);$config=mp_cp_config(cfg('customer_portal',[]));
    $binding=mp_cp_binding($pdo,$config,$scope);tenant_bind($binding['tenant_id']);
    $action=$request['action'];$input=$request['input'];
    if(str_starts_with($action,'shell_')){
        require_once __DIR__.'/endpoint_shell.php';
        return endpoint_shell_service($pdo,$scope,$binding,$action,$input);
    }
    $keys=match($action){
        'bind','state'=>['session_id'],
        'start'=>['session_id','request_key','conversation_id','origin_channel','intent','display_name','allowed_origins'],
        'observe'=>['session_id','task_id','request_key'],
        'action'=>['session_id','task_id','request_key','action'],
        'result'=>['session_id','task_id','action_id'],
        'observation'=>['session_id','task_id','request_key'],
        'stop'=>['session_id','task_id'],
        default=>throw new DesktopRefused('unsupported_action',400),
    };
    if(!desktop_keys($input,$keys))throw new DesktopRefused('invalid_request',400);
    return desktop_transaction($pdo,static function()use($pdo,$scope,$binding,$action,$input,$config):array{
        // Always lock the agent before its session, including the native side.
        $unlocked=desktop_session($pdo,(string)$input['session_id'],$binding['tenant_id'],$binding['client_id'],false);
        desktop_agent($pdo,$binding['tenant_id'],(int)$unlocked['agent_id']);
        $session=desktop_session($pdo,$unlocked['session_id'],$binding['tenant_id'],$binding['client_id']);
        if($action==='bind'){
            // Pairing also checks the current actor, customer assignment and policy
            // inside the transaction before attaching identity to native authority.
            desktop_authority($pdo,array_replace($session,['actor_scope_json'=>json_encode($scope,JSON_THROW_ON_ERROR)]),false,null);
            if(!in_array($scope['role'],MP_CP_WRITE_ROLES,true))throw new DesktopRefused('read_only',403);
            if(strtotime($session['expires_at'].' UTC')<=time())throw new DesktopRefused('session_expired',403);
            if($session['state']!=='pairing'){
                $old=json_decode((string)$session['actor_scope_json'],true);
                if(!is_array($old)||!desktop_actor_matches($old,$scope))throw new DesktopRefused('pairing_already_used',403);
                return desktop_projection($session);
            }
            tenant_prepare($pdo,"UPDATE desktop_interactive_sessions SET actor_scope_json=?,state='paired' WHERE tenant_id=? AND session_id=? AND state='pairing'")
                ->execute([json_encode($scope,JSON_THROW_ON_ERROR),$binding['tenant_id'],$session['session_id']]);
            $session['actor_scope_json']=json_encode($scope,JSON_THROW_ON_ERROR);$session['state']='paired';
            desktop_event($pdo,$session,'paired');return desktop_projection($session);
        }
        $stored=json_decode((string)$session['actor_scope_json'],true);
        if(!is_array($stored)||!desktop_actor_matches($stored,$scope))throw new DesktopRefused('actor_unavailable',403);
        if($action==='stop'){
            if($input['task_id']!==$session['task_id'])throw new DesktopRefused('task_changed');
            desktop_stop($pdo,$session,'origin_stop');$session['state']='stopped';return desktop_projection($session);
        }
        desktop_authority($pdo,$session,in_array($action,['action','start'],true),$action==='state'?null:true);
        if($action==='state')return desktop_projection($session);
        if($action==='start')return desktop_start($pdo,$session,$input);
        if($input['task_id']!==$session['task_id'])throw new DesktopRefused('task_changed');
        if($action==='result')return desktop_result_receipt($pdo,$session,$input);
        if($session['state']!=='active'
            ||strtotime((string)$session['task_expires_at'].' UTC')<=time()
            ||strtotime($session['last_native_at'].' UTC')<time()-15)throw new DesktopRefused('desktop_unavailable');
        if($action==='observe'){
            require_once __DIR__.'/endpoint_shell.php';
            endpoint_shell_assert_idle($pdo,(int)$session['agent_id']);
            if(!desktop_id($input['request_key']))throw new DesktopRefused('invalid_request',400);
            if($session['observation_request_id']!==null && strtotime((string)$session['observation_expires_at'].' UTC')<=time()){
                desktop_transient_forget($session['observation_payload']);$session['observation_request_id']=null;
            }
            if($session['observation_request_id']!==null && $session['observation_request_id']!==$input['request_key'])
                throw new DesktopRefused('observation_busy');
            if($session['observation_request_id']===null){
                tenant_prepare($pdo,'UPDATE desktop_interactive_sessions SET observation_request_id=?,observation_payload=NULL,observation_expires_at=? WHERE tenant_id=? AND session_id=?')
                    ->execute([$input['request_key'],gmdate('Y-m-d H:i:s',time()+30),$session['tenant_id'],$session['session_id']]);
                desktop_event($pdo,$session,'observation_requested',['request_key'=>$input['request_key']]);
            }
            return ['request_key'=>$input['request_key'],'state'=>'pending'];
        }
        if($action==='observation'){
            if(!desktop_id($input['request_key'])||$input['request_key']!==$session['observation_request_id'])throw new DesktopRefused('observation_unavailable');
            if($session['observation_payload']===null)return ['state'=>'pending'];
            if(strtotime((string)$session['observation_expires_at'].' UTC')<=time())throw new DesktopRefused('observation_expired');
            $observation=desktop_transient_take($session['observation_payload']);
            // One delivery only. Pixels are erased immediately after the provider-side
            // consumer claims them; audit never contains them.
            tenant_prepare($pdo,'UPDATE desktop_interactive_sessions SET observation_payload=NULL,observation_request_id=NULL,observation_expires_at=NULL WHERE tenant_id=? AND session_id=?')
                ->execute([$session['tenant_id'],$session['session_id']]);
            return ['state'=>'completed','observation'=>$observation];
        }
        if($action==='action')return desktop_queue_action($pdo,$session,$input);
        throw new DesktopRefused('unsupported_action',400);
    });
}
function desktop_result_receipt(PDO $pdo,array $session,array $input): array
{
        if(!desktop_id($input['action_id']))throw new DesktopRefused('invalid_request',400);
        $query=tenant_prepare($pdo,'SELECT action_id,state,result_json FROM desktop_interactive_actions WHERE tenant_id=? AND session_id=? AND task_id=? AND action_id=?');
        $query->execute([$session['tenant_id'],$session['session_id'],$session['task_id'],$input['action_id']]);$row=$query->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new DesktopRefused('action_unavailable',404);
        return ['action_id'=>$row['action_id'],'state'=>$row['state'],'result'=>$row['result_json']===null?null:json_decode($row['result_json'],true,32,JSON_THROW_ON_ERROR)];
}
function desktop_start(PDO $pdo,array $session,array $input): array
{
    require_once __DIR__.'/endpoint_shell.php';
    endpoint_shell_assert_idle($pdo,(int)$session['agent_id']);
    if(!desktop_id($input['request_key'])||!desktop_id($input['conversation_id'])
        ||!in_array($input['origin_channel'],['portal','companion'],true)||!desktop_text($input['intent'],2000)
        ||!desktop_text($input['display_name'],200))throw new DesktopRefused('invalid_request',400);
    $origins=desktop_origins($input['allowed_origins']);$requestHash=hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
    if($session['task_request_key']===$input['request_key']){
        if(!hash_equals((string)$session['task_request_hash'],$requestHash))throw new DesktopRefused('request_changed');
        return desktop_projection($session); // Never restart stopped/unknown work on retry.
    }
    if(!in_array($session['state'],['paired','stopped'],true))throw new DesktopRefused('session_busy');
    if(strtotime($session['last_native_at'].' UTC')<time()-15)throw new DesktopRefused('desktop_offline');
    $task=bin2hex(random_bytes(16));$epoch=bin2hex(random_bytes(16));
    $expires=min(time()+900,strtotime($session['expires_at'].' UTC'));
    tenant_prepare($pdo,"UPDATE desktop_interactive_sessions SET state='consent_pending',task_id=?,task_request_key=?,task_request_hash=?,
        conversation_id=?,origin_channel=?,epoch=?,intent=?,display_name=?,allowed_origins_json=?,target_json=NULL,task_expires_at=?,
        consented_at=NULL,observation_payload=NULL,last_observation_json=NULL,observation_request_id=NULL,observation_expires_at=NULL WHERE tenant_id=? AND session_id=?")
        ->execute([$task,$input['request_key'],$requestHash,$input['conversation_id'],$input['origin_channel'],$epoch,
            $input['intent'],$input['display_name'],json_encode($origins,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s',$expires),$session['tenant_id'],$session['session_id']]);
    $session=array_replace($session,['task_id'=>$task,'conversation_id'=>$input['conversation_id'],'origin_channel'=>$input['origin_channel'],
        'epoch'=>$epoch,'state'=>'consent_pending']);
    desktop_event($pdo,$session,'task_requested',['request_key'=>$input['request_key']]);return desktop_projection($session);
}
function desktop_queue_action(PDO $pdo,array $session,array $input): array
{
    require_once __DIR__.'/endpoint_shell.php';
    endpoint_shell_assert_idle($pdo,(int)$session['agent_id']);
    if(!desktop_id($input['request_key'])||!is_array($input['action']))throw new DesktopRefused('invalid_request',400);
    $parameters=desktop_tool_action($input['action']);$hash=hash('sha256',json_encode($parameters,JSON_THROW_ON_ERROR));
    $old=tenant_prepare($pdo,'SELECT action_id,state,request_hash FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND request_key=?');
    $old->execute([$session['tenant_id'],$session['task_id'],$input['request_key']]);$existing=$old->fetch(PDO::FETCH_ASSOC);
    if($existing){if(!hash_equals($existing['request_hash'],$hash))throw new DesktopRefused('request_changed');return ['action_id'=>$existing['action_id'],'state'=>$existing['state']];}
    desktop_execution_clear($pdo,$session,$parameters);
    $observed=json_decode((string)$session['last_observation_json'],true);
    if(!is_array($observed)||($observed['observation_id']??null)!==$parameters['observation_id']||($observed['available']??false)!==true
        ||($observed['observed_at']??0)<time()-15||($observed['observed_at']??0)>time())throw new DesktopRefused('observation_stale');
    if(in_array($parameters['kind'],['click','double_click','scroll'],true)
        &&($parameters['x']>=$observed['width']||$parameters['y']>=$observed['height']))throw new DesktopRefused('outside_target');
    $query=tenant_prepare($pdo,"SELECT COUNT(*) FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=? AND state IN ('queued','claimed')");
    $query->execute([$session['tenant_id'],$session['task_id']]);if((int)$query->fetchColumn()>0)throw new DesktopRefused('action_busy');
    $query=tenant_prepare($pdo,'SELECT COUNT(*) FROM desktop_interactive_actions WHERE tenant_id=? AND task_id=?');
    $query->execute([$session['tenant_id'],$session['task_id']]);if((int)$query->fetchColumn()>=120)throw new DesktopRefused('step_limit');
    $target=json_decode((string)$session['target_json'],true,8,JSON_THROW_ON_ERROR);
    $action=['contract'=>MP_DESKTOP_CONTRACT,'action_id'=>bin2hex(random_bytes(16)),'session_id'=>$session['session_id'],
        'task_id'=>$session['task_id'],'epoch'=>$session['epoch'],'expires_at'=>time()+30,
        'window'=>$target['window'],'process_id'=>$target['process_id']]+$parameters+['approval_fingerprint'=>null];
    if($action['kind']==='navigate'&&!in_array(desktop_origin($action['url']),json_decode($session['allowed_origins_json'],true),true))
        throw new DesktopRefused('navigation_not_allowed',403);
    $actor=json_decode($session['actor_scope_json'],true);
    $payload=desktop_transient_put($action);
    $redacted=['kind'=>$action['kind'],'fingerprint'=>desktop_action_fingerprint($action)];
    tenant_prepare($pdo,"INSERT INTO desktop_interactive_actions(action_id,session_id,tenant_id,client_id,agent_id,task_id,subject,
        conversation_id,origin_channel,request_key,request_hash,state,action_json,action_payload,created_at,expires_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,'queued',?,?,UTC_TIMESTAMP(),?)")
        ->execute([$action['action_id'],$session['session_id'],$session['tenant_id'],$session['client_id'],$session['agent_id'],
            $session['task_id'],$actor['subject'],$session['conversation_id'],$session['origin_channel'],$input['request_key'],$hash,
            json_encode($redacted,JSON_THROW_ON_ERROR),$payload,gmdate('Y-m-d H:i:s',$action['expires_at'])]);
    desktop_event($pdo,$session,'action_queued',['kind'=>$action['kind'],'fingerprint'=>desktop_action_fingerprint($action)],$action['action_id']);
    return ['action_id'=>$action['action_id'],'state'=>'queued'];
}
