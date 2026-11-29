<?php
/** Versioned SYSTEM delivery. Existing bindings remain readable with allocation off. */
declare(strict_types=1);

function endpoint_terminal_delivery_metadata_valid(mixed $value):bool
{
    return is_array($value)&&desktop_keys($value,['version','id_sha256','expires_at'])
        &&$value['version']===1&&is_string($value['id_sha256'])
        &&preg_match('/\A[a-f0-9]{64}\z/D',$value['id_sha256'])===1
        &&is_int($value['expires_at'])&&$value['expires_at']>0;
}

/** Release activation only. The authenticated caller has locked and validated the current device. */
function endpoint_terminal_delivery_allocation_enabled(PDO $pdo,array $agent):bool
{
    $rollout=cfg('endpoint_terminal_delivery',[]);
    if(!is_array($rollout)||($rollout['enabled']??false)!==true)return false;
    $tenantId=(int)$agent['tenant_id'];
    $devices=$rollout['devices']??[];
    foreach(is_array($devices)?$devices:[] as $device){
        if(is_array($device)&&desktop_keys($device,['tenant_id','agent_id'])
            &&is_int($device['tenant_id'])&&$device['tenant_id']>0&&is_int($device['agent_id'])&&$device['agent_id']>0
            &&$device['tenant_id']===$tenantId&&$device['agent_id']===(int)$agent['id'])return true;
    }

    $scopes=$rollout['enrollment_scopes']??[];
    $clientId=(int)($agent['client_id']??0);
    if($tenantId<1||$clientId<1||!is_array($scopes)||!array_is_list($scopes))return false;
    foreach($scopes as $scope){
        if(!is_array($scope)||($scope['tenant_id']??null)!==$tenantId)continue;
        if(!desktop_keys($scope,['tenant_id'])
            &&(!desktop_keys($scope,['tenant_id','client_id'])||$scope['client_id']!==$clientId))continue;
        // agents.client_id alone does not enforce that the client belongs to this tenant.
        return tenant_query($pdo,'SELECT id FROM clients WHERE tenant_id=? AND id=? LOCK IN SHARE MODE',
            [$tenantId,$clientId])->fetchColumn()!==false;
    }
    return false;
}

function endpoint_terminal_delivery_hash(array $agent,string $id):string
{
    if(!desktop_id($id))throw new DesktopRefused('invalid_request',400);
    return hash('sha256',"westy-terminal-delivery-v1\n".$agent['tenant_id']."\n".$agent['client_id']."\n".$agent['id']."\nsystem\n".$id);
}

function endpoint_terminal_delivery_request(array &$input,?array $session,string $operation):?array
{
    $keys=['delivery_version','delivery_id','delivery_attempt'];
    if(!array_intersect($keys,array_keys($input)))return null;
    if($session!==null||$operation!=='terminal_poll'||($input['delivery_version']??null)!==1
        ||!desktop_id($input['delivery_id']??null)||!in_array($input['delivery_attempt']??null,[1,2],true))
        throw new DesktopRefused('invalid_request',400);
    $request=array_intersect_key($input,array_flip($keys));
    foreach($keys as $key)unset($input[$key]);
    return $request;
}

function endpoint_terminal_delivery_owner(array $agent,array $row,?string $id):void
{
    $meta=endpoint_terminal_metadata($row);
    if(!isset($meta['delivery'])){
        if($id!==null)throw new DesktopRefused('terminal_delivery_owner',403);
        return;
    }
    if($id===null||$meta['execution_context']!=='system'||(int)$row['client_id']!==(int)$agent['client_id']
        ||!hash_equals($meta['delivery']['id_sha256'],endpoint_terminal_delivery_hash($agent,$id)))
        throw new DesktopRefused('terminal_delivery_owner',403);
}

function endpoint_terminal_delivery_reply(array $reply,array $row,?string $id):array
{
    if($id===null)return $reply;
    $meta=endpoint_terminal_metadata($row);
    return $reply+['delivery'=>['version'=>1,'delivery_id'=>$id,'action_id'=>$row['action_id'],'fingerprint'=>$meta['fingerprint']]];
}

/** Called under the existing authenticated device transaction. Phase 2 never
 * allocates; existing bindings remain independent of the allocation setting. */
function endpoint_terminal_delivery_poll(PDO $pdo,array $agent,array $request,bool $recovery=false):array
{
    require_once __DIR__.'/ai_staff.php';
    return ai_staff_defer_role_lock($pdo,static function()use($pdo,$agent,$request,$recovery):array{
        $reply=endpoint_terminal_delivery_poll_scoped($pdo,$agent,$request,$recovery);
        if(isset($reply['terminal'],$reply['delivery']['action_id'])&&ai_staff_installed($pdo)){
            $row=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND action_id=? AND agent_id=?',
                [tenant_require(),$reply['delivery']['action_id'],$agent['id']])->fetch(PDO::FETCH_ASSOC);
            if($row&&!empty($row['job_id'])){
                $receipt=tenant_query($pdo,'SELECT * FROM repair_executions WHERE tenant_id=? AND job_id=? AND agent_id=?',
                    [tenant_require(),$row['job_id'],$agent['id']])->fetch(PDO::FETCH_ASSOC);
                if(!$receipt||ai_staff_claim_check($pdo,$receipt)!==null)throw new DesktopRefused('staff_authority_changed');
            }
        }
        return $reply;
    });
}

function endpoint_terminal_delivery_poll_scoped(PDO $pdo,array $agent,array $request,bool $recovery=false):array
{
    if(!$pdo->inTransaction())throw new LogicException('Terminal delivery requires a device transaction');
    $hash=endpoint_terminal_delivery_hash($agent,$request['delivery_id']);
    // Search the exact binding across retained history, not the first 20 active
    // rows. LIMIT 2 detects a conflicting binding rather than truncating history.
    $rows=tenant_query($pdo,"SELECT * FROM endpoint_shell_actions
        WHERE tenant_id=? AND agent_id=? AND client_id=? AND terminal_json IS NOT NULL
        AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.execution_context'))='system'
        AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.delivery.id_sha256'))=?
        LIMIT 2 FOR UPDATE",[$agent['tenant_id'],$agent['id'],$agent['client_id'],$hash])->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)>1)throw new DesktopRefused('terminal_delivery_conflict',409);
    if(!$rows){
        if($request['delivery_attempt']===2)return ['ok'=>true,'state'=>'idle'];
        if(!endpoint_terminal_delivery_allocation_enabled($pdo,$agent))return ['ok'=>true,'state'=>'unsupported'];
        return endpoint_terminal_delivery_allocate($pdo,$agent,$request['delivery_id'],$recovery);
    }
    endpoint_terminal_delivery_owner($agent,$rows[0],$request['delivery_id']);
    return endpoint_terminal_delivery_retained($pdo,$rows[0],$request['delivery_id']);
}

function endpoint_terminal_delivery_payload(array $row,array $meta):array
{
    $envelope=desktop_transient_read_envelope($row['payload_id']);$payload=$envelope['value'];
    if((isset($meta['delivery'])&&$meta['delivery']['expires_at']>$envelope['expires'])
        ||!desktop_keys($payload,['contract','payload_json','fingerprint'])
        ||$payload['contract']!==ENDPOINT_TERMINAL_CONTRACT||!is_string($payload['payload_json'])||!is_string($payload['fingerprint'])
        ||!hash_equals($meta['fingerprint'],$payload['fingerprint'])
        ||!hash_equals($meta['fingerprint'],endpoint_terminal_fingerprint($payload['payload_json'])))
        throw new DesktopRefused('terminal_payload_invalid');
    $command=json_decode($payload['payload_json'],true,16,JSON_THROW_ON_ERROR);
    if(!is_array($command)||!is_string($command['command']??null))throw new DesktopRefused('terminal_payload_invalid');
    // S0b: a recorded server identity must still rebuild from the exact bytes being delivered.
    if(!endpoint_terminal_fence_bytes_hold($meta,$command['command']))throw new DesktopRefused('terminal_identity_changed');
    return [$envelope,$payload,$command];
}

/** Only a fresh phase-one request reaches this writer, under the device lock.
 * Previously claimed legacy rows and already-bound rows are never enrolled. */
function endpoint_terminal_delivery_allocate(PDO $pdo,array $agent,string $id,bool $recovery):array
{
    $rows=tenant_query($pdo,"SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND agent_id=? AND client_id=?
        AND terminal_json IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.execution_context'))='system'
        AND state='queued' ORDER BY created_at,action_id LIMIT 20 FOR UPDATE",[$agent['tenant_id'],$agent['id'],$agent['client_id']])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $row){
        $row=endpoint_shell_expire($pdo,$row);$meta=endpoint_terminal_metadata($row);
        if($row['state']!=='queued'||isset($meta['delivery']))continue;
        if(!endpoint_terminal_ownership($pdo,$row,$meta))continue;
        try{endpoint_terminal_authority($pdo,$row);}
        catch(DesktopRefused|CustomerPortalRefused){endpoint_shell_terminate($pdo,$row,'refused','terminal_authority_lost');continue;}
        require_once __DIR__.'/westy_cleanup_stop.php';
        if(mp_cleanup_script_hash_stopped($pdo,(int)$row['agent_id'],$row['script_sha256'])){
            endpoint_shell_terminate($pdo,$row,'refused','owner_stopped_cleanup');continue;
        }
        if(($meta['review']['phase']??'ready')!=='ready')continue;
        if(endpoint_terminal_requires_approval($pdo,$row)&&!hash_equals($meta['fingerprint'],(string)$row['approval_fingerprint']))
            return ['ok'=>true,'state'=>'awaiting_approval'];
        try{[$envelope,$payload,$command]=endpoint_terminal_delivery_payload($row,$meta);}
        catch(Throwable){endpoint_shell_terminate($pdo,$row,'refused','terminal_payload_unavailable');continue;}
        if(mp_cleanup_payload_stopped($pdo,(int)$row['agent_id'],$command['command'])){
            endpoint_shell_terminate($pdo,$row,'refused','owner_stopped_cleanup');continue;
        }
        if($meta['authority_kind']==='customer'){
            $session=desktop_session($pdo,$row['session_id'],(int)$row['tenant_id'],(int)$row['client_id']);
            if(!is_int($command['timeout_seconds']??null)
                ||!endpoint_terminal_runtime_fits($session,$command['timeout_seconds'],time(),($meta['lease_version']??null)===1)){
                endpoint_terminal_connection_refusal($pdo,$row);continue;
            }
        }
        $meta['delivery']=['version'=>1,'id_sha256'=>endpoint_terminal_delivery_hash($agent,$id),
            'expires_at'=>min($envelope['expires'],strtotime($row['expires_at'].' UTC'))];
        $row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);
        tenant_query($pdo,"UPDATE endpoint_shell_actions SET state='claimed',claimed_at=UTC_TIMESTAMP(),terminal_json=?
            WHERE tenant_id=? AND action_id=?",[$row['terminal_json'],$row['tenant_id'],$row['action_id']]);
        endpoint_shell_event($pdo,$row,'terminal_claimed',['fingerprint'=>$meta['fingerprint']]);
        return endpoint_terminal_delivery_reply(['ok'=>true,'state'=>'claimed',
            'terminal'=>$payload+['approval_required'=>false,'effect'=>$row['effect']],
            'server_unix_ms'=>(int)ceil(microtime(true)*1000)],$row,$id);
    }
    if($recovery&&($candidate=endpoint_terminal_recovery_candidate($pdo,$agent,null,'system'))!==null)
        return ['ok'=>true,'state'=>'reconciling','recovery'=>$candidate];
    return ['ok'=>true,'state'=>'idle'];
}

function endpoint_terminal_delivery_retained(PDO $pdo,array $row,string $id):array
{
    $row=endpoint_shell_expire($pdo,$row);$meta=endpoint_terminal_metadata($row);
    $reply=static fn(array $value):array=>endpoint_terminal_delivery_reply($value,$row,$id);
    if($row['state']!=='claimed'||$row['terminal_dispatched_at']!==null)
        return $reply(['ok'=>true,'state'=>$row['state']]);
    if(!endpoint_terminal_ownership($pdo,$row,$meta))return $reply(['ok'=>true,'state'=>'idle']);
    try{endpoint_terminal_authority($pdo,$row);}
    catch(DesktopRefused|CustomerPortalRefused){
        endpoint_shell_terminate($pdo,$row,'refused','terminal_authority_lost');
        return $reply(['ok'=>true,'state'=>'refused']);
    }
    require_once __DIR__.'/westy_cleanup_stop.php';
    if(mp_cleanup_script_hash_stopped($pdo,(int)$row['agent_id'],$row['script_sha256'])){
        endpoint_shell_terminate($pdo,$row,'refused','owner_stopped_cleanup');
        return $reply(['ok'=>true,'state'=>'refused']);
    }
    if(($meta['review']['phase']??'ready')!=='ready')return $reply(['ok'=>true,'state'=>'idle']);
    if(endpoint_terminal_requires_approval($pdo,$row)
        &&!hash_equals($meta['fingerprint'],(string)$row['approval_fingerprint']))
        return $reply(['ok'=>true,'state'=>'awaiting_approval']);
    // A grant may already be in flight. Loss/expiry of its retained copy does
    // not cancel it, shorten its original authority, or authorize reconstruction.
    if($meta['delivery']['expires_at']<=time()||$row['payload_id']===null)
        return $reply(['ok'=>true,'state'=>'idle','reason'=>'terminal_delivery_unavailable']);
    try{
        [$envelope,$payload,$command]=endpoint_terminal_delivery_payload($row,$meta);
    }catch(Throwable){
        return $reply(['ok'=>true,'state'=>'idle','reason'=>'terminal_delivery_unavailable']);
    }
    if(mp_cleanup_payload_stopped($pdo,(int)$row['agent_id'],$command['command'])){
        endpoint_shell_terminate($pdo,$row,'refused','owner_stopped_cleanup');
        return $reply(['ok'=>true,'state'=>'refused']);
    }
    if($meta['authority_kind']==='customer'){
        $session=desktop_session($pdo,$row['session_id'],(int)$row['tenant_id'],(int)$row['client_id']);
        if(!is_int($command['timeout_seconds']??null)
            ||!endpoint_terminal_runtime_fits($session,$command['timeout_seconds'],time(),($meta['lease_version']??null)===1)){
            endpoint_terminal_connection_refusal($pdo,$row);return $reply(['ok'=>true,'state'=>'refused']);
        }
    }
    return $reply(['ok'=>true,'state'=>'claimed','terminal'=>$payload+['approval_required'=>false,'effect'=>$row['effect']],
        'server_unix_ms'=>(int)ceil(microtime(true)*1000)]);
}
