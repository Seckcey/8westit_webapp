<?php
/** V2 reuses the existing device fence and action ledger, with separate typed dispatch. */
declare(strict_types=1);
require_once __DIR__.'/endpoint_shell.php';
require_once __DIR__.'/endpoint_terminal_policy.php';
require_once __DIR__.'/endpoint_terminal_recovery.php';
require_once __DIR__.'/endpoint_terminal_delivery.php';
require_once __DIR__.'/endpoint_terminal_fence.php';

function endpoint_terminal_installed(PDO $pdo):bool
{
    $present=0;
    foreach([
        static fn()=>tenant_query($pdo,'SELECT terminal_json,terminal_progress_json,terminal_control_json,terminal_dispatched_at FROM endpoint_shell_actions WHERE tenant_id=? LIMIT 0',[tenant_require()]),
        static fn()=>tenant_query($pdo,'SELECT tool_restrictions_json,tool_revision FROM endpoint_shell_preferences WHERE tenant_id=? LIMIT 0',[tenant_require()]),
        static fn()=>tenant_query($pdo,'SELECT control_version FROM desktop_interactive_sessions WHERE tenant_id=? LIMIT 0',[tenant_require()]),
        static fn()=>tenant_query($pdo,'SELECT p.terminal_review_json FROM westy_diag_probes p JOIN westy_diag_sessions s ON s.id=p.session_id WHERE s.tenant_id=? LIMIT 0',[tenant_require()]),
    ] as $probe){
        try{$probe();$present++;}catch(PDOException $e){
            if(!in_array($e->errorInfo[1]??0,[1054,1146],true)
                &&!($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'&&preg_match('/no such (?:table|column)/',$e->getMessage())))throw $e;
        }
    }
    if($present!==0&&$present!==4)throw new DesktopRefused('terminal_upgrade_incomplete',503);
    if($present!==4)return false;
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql')throw new DesktopRefused('terminal_schema_unverified',503);
    $constraints=$pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='endpoint_shell_actions' AND CONSTRAINT_TYPE='CHECK' AND CONSTRAINT_NAME IN ('endpoint_shell_staff_binding','endpoint_terminal_staff_binding')")->fetchAll(PDO::FETCH_COLUMN);
    if($constraints!==['endpoint_terminal_staff_binding'])throw new DesktopRefused('terminal_upgrade_incomplete',503);
    return true;
}
function endpoint_terminal_metadata(array $row):array
{
    $meta=json_decode((string)($row['terminal_json']??'null'),true,16,JSON_THROW_ON_ERROR);
    $optional=is_array($meta)?array_intersect_key($meta,array_flip(['content_expired','progress_sha256','filtered_progress_sha256','refusal_reason','recovery','lease_version','timeout_seconds','delivery','server_identity','start_ms','ownership'])):[];
    if(!is_array($meta)||!endpoint_terminal_keys(array_diff_key($meta,$optional),['version','runtime','execution_context','tty','fingerprint','review','authority_kind'])
        ||(array_key_exists('content_expired',$optional)&&!is_bool($optional['content_expired']))
        ||(array_key_exists('start_ms',$optional)&&(!is_int($optional['start_ms'])||$optional['start_ms']<0))
        ||(array_key_exists('ownership',$optional)&&(!endpoint_terminal_ownership_valid($optional['ownership'])
            ||($meta['authority_kind']??null)!=='staff'||($meta['execution_context']??null)!=='system'||empty($row['job_id'])))
        ||(array_key_exists('recovery',$optional)&&!endpoint_terminal_recovery_valid($optional['recovery']))
        ||(array_key_exists('delivery',$optional)&&(!endpoint_terminal_delivery_metadata_valid($optional['delivery'])
            ||($meta['execution_context']??null)!=='system'))
        ||(array_key_exists('lease_version',$optional)&&($optional['lease_version']!==1||!is_int($optional['timeout_seconds']??null)
            ||$optional['timeout_seconds']<0||$optional['timeout_seconds']>2147483))
        ||(array_key_exists('timeout_seconds',$optional)&&!array_key_exists('lease_version',$optional))
        ||(array_key_exists('server_identity',$optional)&&(($meta['authority_kind']??null)!=='customer'||!is_string($optional['server_identity'])
            ||!preg_match('/\A(?:check:[a-z0-9_]{1,64}|plan:[a-f0-9]{64})\z/D',$optional['server_identity'])))
        ||(array_key_exists('refusal_reason',$optional)&&$optional['refusal_reason']!=='connection_expiring')
        ||(array_key_exists('progress_sha256',$optional)&&(!is_string($optional['progress_sha256'])||!preg_match('/\A[a-f0-9]{64}\z/D',$optional['progress_sha256'])))
        ||(array_key_exists('filtered_progress_sha256',$optional)&&(($meta['authority_kind']??null)!=='staff'||!isset($optional['progress_sha256'])
            ||!is_string($optional['filtered_progress_sha256'])||!preg_match('/\A[a-f0-9]{64}\z/D',$optional['filtered_progress_sha256'])))
        ||$meta['version']!==2||$meta['runtime']!==ENDPOINT_TERMINAL_RUNTIME||!is_bool($meta['tty'])
        ||!in_array($meta['execution_context'],['user','system'],true)||!is_string($meta['fingerprint'])||!preg_match('/\A[a-f0-9]{64}\z/D',$meta['fingerprint'])
        ||!in_array($meta['authority_kind'],['customer','staff'],true)
        ||!endpoint_terminal_review_shape($meta['review'],$meta['authority_kind']==='staff',true)
        ||!in_array($meta['review']['phase']??null,['pending','reviewing','approval','ready','refused'],true)
        ||!is_bool($meta['review']['review_available'])||!is_string($meta['review']['reason'])||strlen($meta['review']['reason'])>1600
        ||($meta['review']['review_sha256']===null?!in_array($meta['review']['phase'],['pending','reviewing'],true):
            (!is_string($meta['review']['review_sha256'])||!preg_match('/\A[a-f0-9]{64}\z/D',$meta['review']['review_sha256']))))throw new DesktopRefused('terminal_contract_invalid');
    return $meta;
}
/** Capability markers cannot be used as native session identities or ordinary presence. */
function endpoint_terminal_tty_marker(int $tenant,int $agent,string $peer):string
{ return substr(hash('sha256','westy-terminal-v2:tty-capability:'.$tenant.':'.$agent.':'.$peer),0,32); }
const ENDPOINT_TERMINAL_SYSTEM_PRESENCE_SECONDS = 35;
const ENDPOINT_TERMINAL_PEER_PRESENCE_SECONDS = 15;

function endpoint_terminal_presence(int $tenant,int $agent,?string $session):string
{ return $session??substr(hash('sha256','terminal-service:'.$tenant.':'.$agent),0,32); }
function endpoint_terminal_presence_seconds(int $tenant,int $agent,string $peer):int
{
    return $peer===endpoint_terminal_presence($tenant,$agent,null)
        ?ENDPOINT_TERMINAL_SYSTEM_PRESENCE_SECONDS:ENDPOINT_TERMINAL_PEER_PRESENCE_SECONDS;
}
function endpoint_terminal_advertise(PDO $pdo,int $agent,string $peer,bool $ttySupported):void
{
    $tenant=tenant_require();$marker=endpoint_terminal_tty_marker($tenant,$agent,$peer);
    tenant_query($pdo,'INSERT INTO endpoint_shell_presence(session_id,tenant_id,agent_id,policy_version,last_seen_at) VALUES(?,?,?,2,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE policy_version=2,last_seen_at=UTC_TIMESTAMP()',[$peer,$tenant,$agent]);
    if($ttySupported)tenant_query($pdo,'INSERT INTO endpoint_shell_presence(session_id,tenant_id,agent_id,policy_version,last_seen_at) VALUES(?,?,?,2,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE policy_version=2,last_seen_at=UTC_TIMESTAMP()',[$marker,$tenant,$agent]);
    else tenant_query($pdo,'DELETE FROM endpoint_shell_presence WHERE tenant_id=? AND agent_id=? AND session_id=?',[$tenant,$agent,$marker]);
}
function endpoint_terminal_tty_observed(PDO $pdo,int $agent,string $peer):?int
{
    $tenant=tenant_require();$marker=endpoint_terminal_tty_marker($tenant,$agent,$peer);
    $seconds=endpoint_terminal_presence_seconds($tenant,$agent,$peer);
    $observed=tenant_query($pdo,"SELECT UNIX_TIMESTAMP(LEAST(p.last_seen_at,t.last_seen_at)) FROM endpoint_shell_presence p
        JOIN endpoint_shell_presence t ON t.tenant_id=p.tenant_id AND t.agent_id=p.agent_id
        WHERE p.tenant_id=? AND p.agent_id=? AND p.session_id=? AND t.session_id=? AND p.policy_version=2 AND t.policy_version=2
        AND p.last_seen_at>UTC_TIMESTAMP()-INTERVAL {$seconds} SECOND AND t.last_seen_at>UTC_TIMESTAMP()-INTERVAL {$seconds} SECOND
        AND p.last_seen_at<=UTC_TIMESTAMP() AND t.last_seen_at<=UTC_TIMESTAMP()".($pdo->inTransaction()?' FOR UPDATE':''),
        [$tenant,$agent,$peer,$marker])->fetchColumn();
    return $observed===false?null:(int)$observed;
}
/** Informational only; queue, current authority and native startup each enforce their own boundary. */
function endpoint_terminal_capabilities(PDO $pdo,array $scope,int $agent):array
{
    $empty=['tty_supported'=>false,'observed_at'=>null,'expires_at'=>null];$result=['user'=>$empty,'system'=>$empty];
    if(!in_array($scope['role'],MP_CP_OPERATE_ROLES,true))return $result;
    $sessions=tenant_query($pdo,"SELECT * FROM desktop_interactive_sessions WHERE tenant_id=? AND client_id=? AND agent_id=?
        AND state IN ('paired','stopped','active') AND expires_at>UTC_TIMESTAMP() AND last_native_at>UTC_TIMESTAMP()-INTERVAL 15 SECOND",
        [$scope['tenant_id'],$scope['client_id'],$agent])->fetchAll(PDO::FETCH_ASSOC);
    $sessions=array_values(array_filter($sessions,static fn(array $session):bool=>desktop_actor_matches(json_decode($session['actor_scope_json'],true),$scope)));
    if(count($sessions)!==1)return $result;
    foreach(['user'=>$sessions[0]['session_id'],'system'=>null] as $context=>$session){
        $peer=endpoint_terminal_presence($scope['tenant_id'],$agent,$session);
        $seconds=endpoint_terminal_presence_seconds($scope['tenant_id'],$agent,$peer);
        $observed=endpoint_terminal_tty_observed($pdo,$agent,$peer);
        if($observed!==null)$result[$context]=['tty_supported'=>true,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$observed),
            'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',min($observed+$seconds,strtotime($sessions[0]['expires_at'].' UTC')))];
    }
    return $result;
}
function endpoint_terminal_content_expired(array $row,array $meta):bool
{
    return ($meta['content_expired']??false)===true||($row['finished_at']!==null
        &&!in_array($row['state'],['queued','claimed','running'],true)&&strtotime($row['finished_at'].' UTC')<time()-86400);
}
function endpoint_terminal_saved_preferences(PDO $pdo,array $row):array
{
    $q=tenant_query($pdo,'SELECT tool_restrictions_json FROM endpoint_shell_preferences WHERE tenant_id=? AND client_id=? AND subject=?',[$row['tenant_id'],$row['client_id'],$row['subject']]);
    $json=$q->fetchColumn();
    return endpoint_execution_preferences_decode($json===false?null:$json);
}
function endpoint_terminal_personal(PDO $pdo,array $row):array
{
    if($row['origin_channel']==='alert')return endpoint_terminal_restriction_defaults();
    return endpoint_terminal_saved_preferences($pdo,$row)['restrictions'];
}
function endpoint_terminal_requires_approval(PDO $pdo,array $row,?array $review=null,bool $input=false):bool
{
    $meta=endpoint_terminal_metadata($row);
    $review??=$meta['review'];
    if(!westy_policy_allows($pdo,'automatic_diagnostics'))return true;
    if($meta['authority_kind']==='staff'){
        require_once __DIR__.'/endpoint_terminal_alert.php';
        try{
            [$receipt,$job]=endpoint_shell_alert_binding($pdo,$row);
            return !endpoint_terminal_alert_automatic($pdo,(int)$row['staff_session_id'],(int)$receipt['subject_id'],(string)$job['payload']);
        }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return true;}
    }
    // S0b: the reviewer's verdict and the saved YOLO choice never authorize a model-written command.
    // Only an exact server identity in the user's own context runs by itself; see endpoint_terminal_fence.php.
    return endpoint_terminal_fence_decision($meta,(string)$row['script_sha256'],true,
        endpoint_shell_preference($pdo,$row,json_decode($row['actor_scope_json'],true)),$review,$input)!=='run';
}
function endpoint_terminal_require_tty(PDO $pdo,array $row,array $meta):void
{
    if($meta['tty']&&$row['terminal_dispatched_at']===null&&endpoint_terminal_tty_observed($pdo,(int)$row['agent_id'],
        endpoint_terminal_presence((int)$row['tenant_id'],(int)$row['agent_id'],$meta['execution_context']==='system'?null:$row['session_id']))===null)
        throw new DesktopRefused('terminal_tty_unsupported',409);
}
function endpoint_terminal_authority(PDO $pdo,array $row,bool $start=false,bool $requireTtyPresence=true):void
{
    $meta=endpoint_terminal_metadata($row);
    $agent=desktop_agent($pdo,(int)$row['tenant_id'],(int)$row['agent_id']);
    if(($meta['lease_version']??null)===1&&version_compare((string)($agent['agent_version']??'0'),'1.26.9','<'))throw new DesktopRefused('companion_update_required');
    if((int)$agent['client_id']!==(int)$row['client_id'])throw new DesktopRefused('device_reassigned');
    $policy=westy_policy_read($pdo,true);
    if($policy===null||!endpoint_terminal_allowed($policy['capabilities'],endpoint_terminal_personal($pdo,$row),$meta['execution_context']))throw new DesktopRefused('tool_restriction',403);
    if($meta['review']['decision']==='refuse')throw new DesktopRefused('terminal_review_refused',403);
    // Capability is an admission check. This peer stops polling while it owns a
    // process, so expiring idle presence cannot revoke an already started TTY.
    // Its authenticated progress still rechecks every existing authority/lease.
    if($requireTtyPresence)endpoint_terminal_require_tty($pdo,$row,$meta);
    if($meta['authority_kind']==='staff'){
        if($row['origin_channel']!=='alert'||$meta['execution_context']!=='system')throw new DesktopRefused('terminal_actor_changed');
        // Agent HTTP polls start independently of the cron driver. Load its
        // authority helpers before the queue checks in repair_execution_authorized.
        require_once __DIR__.'/westy_diag_driver.php';
        require_once __DIR__.'/endpoint_shell_alert.php';endpoint_shell_alert_authority($pdo,$row);
    }else{
        if(!in_array($row['origin_channel'],['portal','companion'],true)||$row['job_id']!==null)throw new DesktopRefused('terminal_actor_changed');
        // S0b: no approval can send a model-written SYSTEM command from a customer session.
        if($meta['execution_context']!=='user'&&endpoint_terminal_fence_recorded($meta,(string)$row['script_sha256'])===null)
            throw new DesktopRefused('terminal_system_requires_server_identity',403);
        $session=desktop_session($pdo,$row['session_id'],(int)$row['tenant_id'],(int)$row['client_id']);
        if((int)$session['agent_id']!==(int)$row['agent_id']||$session['actor_scope_json']!==$row['actor_scope_json']
            ||in_array($session['state'],['pairing','revoked','expired'],true))throw new DesktopRefused('terminal_actor_changed');
        desktop_authority($pdo,$session,false,false);
    }
    if($start&&endpoint_terminal_requires_approval($pdo,$row)&&!hash_equals($meta['fingerprint'],(string)$row['approval_fingerprint']))throw new DesktopRefused('approval_required');
}
function endpoint_terminal_receipt(array $row):array
{
    $meta=endpoint_terminal_metadata($row);
    $phase=$meta['review']['phase']??'ready';$state=$row['state'];
    if($state==='queued'&&$phase!=='ready')$state=$phase==='approval'?'awaiting_approval':'review_pending';
    $expired=endpoint_terminal_content_expired($row,$meta);
    $progress=($row['terminal_progress_json']??null)===null?null:json_decode($row['terminal_progress_json'],true,16,JSON_THROW_ON_ERROR);
    if($expired&&$progress!==null){$progress['stdout']='';$progress['stderr']='';}
    $receipt=['contract'=>ENDPOINT_TERMINAL_CONTRACT,'action_id'=>$row['action_id'],'run_id'=>$row['run_id'],'request_key'=>$row['request_key'],
        'conversation_id'=>$row['conversation_id'],'origin_channel'=>$row['origin_channel'],
        'device_id'=>(int)$row['agent_id'],'session_id'=>$row['session_id'],'execution_generation'=>$row['execution_generation']===null?null:(int)$row['execution_generation'],
        'state'=>$state,'execution_context'=>$meta['execution_context'],'effect'=>$row['effect'],'fingerprint'=>$meta['fingerprint'],
        'approval_fingerprint'=>$state==='awaiting_approval'?$row['request_hash']:null,
        'review'=>$meta['review'],'progress'=>$progress,'content_expired'=>$expired,
        'finished_at'=>$row['finished_at'],'retry_allowed'=>false,
        'execution_state'=>$meta['recovery']['state']??($state==='completed'?'exited':(in_array($state,['review_pending','awaiting_approval','queued'],true)?'not_started':'unconfirmed')),
        'recovery'=>$meta['recovery']??null];
    if(isset($meta['refusal_reason']))$receipt['reason']=$meta['refusal_reason'];return $receipt;
}
/** The caller has the tenant/device/session locks and has already independently reviewed the task. */
function endpoint_terminal_insert(PDO $pdo,array $row,array $command,array $review,string $authority):array
{
    if(!$pdo->inTransaction()||!endpoint_terminal_installed($pdo))throw new DesktopRefused('terminal_unavailable');
    $agent=desktop_agent($pdo,(int)$row['tenant_id'],(int)$row['agent_id']);
    require_once __DIR__.'/westy_cleanup_stop.php';
    if(mp_cleanup_payload_stopped($pdo,(int)$row['agent_id'],$command['command']))throw new DesktopRefused('owner_stopped_cleanup');
    $renewable=($authority==='customer'||($authority==='staff'&&$command['timeout_seconds']>60))
        &&version_compare((string)($agent['agent_version']??'0'),'1.26.9','>=');
    if(!$renewable&&($command['timeout_seconds']===0||$command['timeout_seconds']>900))throw new DesktopRefused('companion_update_required');
    $payload=endpoint_terminal_payload($command,$row['action_id'],$row['run_id'],$row['session_id'],strtotime($row['expires_at'].' UTC'),$renewable);
    $fingerprint=endpoint_terminal_fingerprint($payload);
    $meta=['version'=>2,'runtime'=>ENDPOINT_TERMINAL_RUNTIME,'execution_context'=>$command['execution_context'],'tty'=>$command['tty'],
        'fingerprint'=>$fingerprint,'review'=>$review,'authority_kind'=>$authority]+($renewable?['lease_version'=>1,'timeout_seconds'=>$command['timeout_seconds']]:[]);
    // S0b: recorded from the exact bytes now, and rebuilt from the delivered bytes at claim.
    $identity=$authority==='customer'?endpoint_terminal_fence_identity($command['command']):null;
    if($identity!==null)$meta['server_identity']=$identity;
    $row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);
    $row['payload_id']=desktop_transient_put(['contract'=>ENDPOINT_TERMINAL_CONTRACT,'payload_json'=>$payload,'fingerprint'=>$fingerprint]);
    $columns=['action_id','tenant_id','client_id','agent_id','session_id','subject','actor_scope_json','conversation_id','run_id','origin_channel',
        'request_key','request_hash','script_sha256','mode','effect','state','payload_id','approval_fingerprint','job_id','execution_generation',
        'staff_session_id','staff_user_id','created_at','expires_at','terminal_json'];
    $values=[];foreach($columns as $column)$values[]=$row[$column]??null;
    require_once __DIR__.'/ai_staff.php';
    ai_staff_insert($pdo,'INSERT INTO endpoint_shell_actions(action_id,tenant_id,client_id,agent_id,session_id,subject,actor_scope_json,conversation_id,run_id,origin_channel,
        request_key,request_hash,script_sha256,mode,effect,state,payload_id,approval_fingerprint,job_id,execution_generation,staff_session_id,staff_user_id,created_at,expires_at,terminal_json)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',$values);
    $row+=['result_json'=>null,'result_hash'=>null,'terminal_progress_json'=>null,'terminal_control_json'=>null,'terminal_dispatched_at'=>null,'finished_at'=>null,'started_at'=>null];
    endpoint_shell_event($pdo,$row,'terminal_queued',['fingerprint'=>$fingerprint,'runtime'=>ENDPOINT_TERMINAL_RUNTIME,'execution_context'=>$command['execution_context'],'review'=>$review['decision']]);
    return $row;
}
/** Durable claim precedes response delivery. No redelivery after a lost HTTP response. */
function endpoint_terminal_runtime_fits(array $session,int $timeout,int $now,bool $renewable=false):bool
{ return $renewable?$timeout>=0&&$timeout<=2147483&&strtotime($session['expires_at'].' UTC')>$now
    :$timeout>0&&$timeout<=900&&strtotime($session['expires_at'].' UTC')>=$now+$timeout; }

/** Delivery expiry is separate from process lifetime. Each real progress frame
 * renews a short lease only after current account/device authority is rechecked. */
function endpoint_terminal_renew(PDO $pdo,array $row,array $meta):void
{
    if(($meta['lease_version']??null)!==1)return;
    $deadline=$meta['timeout_seconds']===0?PHP_INT_MAX:strtotime($row['started_at'].' UTC')+$meta['timeout_seconds'];
    // SYSTEM staff work has its own saved task and live native progress. It has
    // no customer pairing; endpoint_terminal_authority already rechecks that
    // staff task, device, Stop and permissions before every renewal.
    $authorityDeadline=$deadline;
    if($meta['authority_kind']==='customer'){
        $session=desktop_session($pdo,$row['session_id'],(int)$row['tenant_id'],(int)$row['client_id']);
        $authorityDeadline=min($authorityDeadline,strtotime($session['expires_at'].' UTC'));
    }
    $expires=min(time()+30,$authorityDeadline);
    tenant_query($pdo,'UPDATE endpoint_shell_actions SET expires_at=? WHERE tenant_id=? AND action_id=? AND state=\'running\'',
        [gmdate('Y-m-d H:i:s',$expires),$row['tenant_id'],$row['action_id']]);
}

function endpoint_terminal_connection_refusal(PDO $pdo,array $row):array
{
    $meta=endpoint_terminal_metadata($row);$meta['refusal_reason']='connection_expiring';
    $row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);
    tenant_query($pdo,'UPDATE endpoint_shell_actions SET terminal_json=? WHERE tenant_id=? AND action_id=?',[$row['terminal_json'],$row['tenant_id'],$row['action_id']]);
    return endpoint_shell_terminate($pdo,$row,'refused','connection_expiring');
}

function endpoint_terminal_claim(PDO $pdo,array $row):array
{
    require_once __DIR__.'/ai_staff.php';
    return ai_staff_defer_role_lock($pdo,static function()use($pdo,$row):array{
        $claim=static function()use($pdo,$row):array{
            $reply=endpoint_terminal_claim_scoped($pdo,$row);
            if(isset($reply['terminal'])&&!empty($row['job_id'])&&ai_staff_installed($pdo)){
                $receipt=tenant_query($pdo,'SELECT * FROM repair_executions WHERE tenant_id=? AND job_id=? AND agent_id=?',
                    [tenant_require(),$row['job_id'],$row['agent_id']])->fetch(PDO::FETCH_ASSOC);
                if(!$receipt||ai_staff_claim_check($pdo,$receipt)!==null)throw new DesktopRefused('staff_authority_changed');
            }
            return $reply;
        };
        return empty($row['job_id'])?$claim():ai_staff_receipt_scope($pdo,(int)$row['job_id'],(int)$row['agent_id'],$claim);
    });
}

function endpoint_terminal_claim_scoped(PDO $pdo,array $row):array
{
    $row=endpoint_shell_expire($pdo,$row);
    if($row['state']!=='queued')return ['ok'=>true,'state'=>'idle'];
    $meta=endpoint_terminal_metadata($row);
    if(!endpoint_terminal_ownership($pdo,$row,$meta))return ['ok'=>true,'state'=>'idle'];
    try{endpoint_terminal_authority($pdo,$row);}
    catch(DesktopRefused|CustomerPortalRefused){endpoint_shell_terminate($pdo,$row,'refused','terminal_authority_lost');return ['ok'=>true,'state'=>'idle'];}
    require_once __DIR__.'/westy_cleanup_stop.php';
    if(mp_cleanup_script_hash_stopped($pdo,(int)$row['agent_id'],$row['script_sha256'])){
        endpoint_shell_terminate($pdo,$row,'refused','owner_stopped_cleanup');return ['ok'=>true,'state'=>'idle'];
    }
    if(($meta['review']['phase']??'ready')!=='ready')return ['ok'=>true,'state'=>'idle'];
    // Service work waits for the existing staff/portal approval surface. It cannot prompt on Session 0.
    $needsApproval=endpoint_terminal_requires_approval($pdo,$row)&&!hash_equals($meta['fingerprint'],(string)$row['approval_fingerprint']);
    if($meta['execution_context']==='system'&&$needsApproval)return ['ok'=>true,'state'=>'awaiting_approval'];
    try{$payload=desktop_transient_take($row['payload_id']);}
    catch(Throwable){endpoint_shell_terminate($pdo,$row,'refused','terminal_payload_unavailable');return ['ok'=>true,'state'=>'idle'];}
    if(($payload['contract']??null)!==ENDPOINT_TERMINAL_CONTRACT||!is_string($payload['payload_json']??null)
        ||!hash_equals($meta['fingerprint'],endpoint_terminal_fingerprint($payload['payload_json']))){
        endpoint_shell_terminate($pdo,$row,'refused','terminal_payload_invalid');return ['ok'=>true,'state'=>'idle'];
    }
    $command=json_decode($payload['payload_json'],true,16,JSON_THROW_ON_ERROR);
    // Reuse the already decoded canonical native command for unusual mixed newline encodings.
    if(is_string($command['command']??null)&&mp_cleanup_payload_stopped($pdo,(int)$row['agent_id'],$command['command'])){
        endpoint_shell_terminate($pdo,$row,'refused','owner_stopped_cleanup');return ['ok'=>true,'state'=>'idle'];
    }
    if(!is_string($command['command']??null)||!endpoint_terminal_fence_bytes_hold($meta,$command['command'])){
        endpoint_shell_terminate($pdo,$row,'refused','terminal_identity_changed');return ['ok'=>true,'state'=>'idle'];
    }
    if($meta['authority_kind']==='customer'){
        $session=desktop_session($pdo,$row['session_id'],(int)$row['tenant_id'],(int)$row['client_id']);
        if(!is_int($command['timeout_seconds']??null)||!endpoint_terminal_runtime_fits($session,$command['timeout_seconds'],time(),($meta['lease_version']??null)===1)){
            endpoint_terminal_connection_refusal($pdo,$row);return ['ok'=>true,'state'=>'idle'];
        }
    }
    tenant_query($pdo,"UPDATE endpoint_shell_actions SET state='claimed',claimed_at=UTC_TIMESTAMP(),payload_id=NULL,terminal_json=? WHERE tenant_id=? AND action_id=?",[json_encode($meta,JSON_THROW_ON_ERROR),$row['tenant_id'],$row['action_id']]);
    endpoint_shell_event($pdo,$row,'terminal_claimed',['fingerprint'=>$meta['fingerprint']]);
    return ['ok'=>true,'state'=>'claimed','terminal'=>$payload+['approval_required'=>$needsApproval,'effect'=>$row['effect']],
        'server_unix_ms'=>(int)ceil(microtime(true)*1000)];
}
function endpoint_terminal_start(PDO $pdo,array $row,bool $approved,bool $ttySupported=false,?array &$retireAfterCommit=null,?callable $startMs=null):array
{
    require_once __DIR__.'/ai_staff.php';
    $reply=ai_staff_defer_role_lock($pdo,static function()use($pdo,$row,$approved,$ttySupported,&$retireAfterCommit,$startMs):array{
        $start=static function()use($pdo,$row,$approved,$ttySupported,&$retireAfterCommit,$startMs):array{
            return endpoint_terminal_start_scoped($pdo,$row,$approved,$ttySupported,$retireAfterCommit,$startMs);
        };
        return empty($row['job_id'])?$start():ai_staff_receipt_scope($pdo,(int)$row['job_id'],(int)$row['agent_id'],$start);
    });
    // The running write, lease, ledger and final staff checks may themselves have waited.
    if($startMs!==null&&$row['job_id']!==null&&$reply['state']==='running')$startMs();
    return $reply;
}

function endpoint_terminal_start_scoped(PDO $pdo,array $row,bool $approved,bool $ttySupported=false,?array &$retireAfterCommit=null,?callable $startMs=null):array
{
    $pending=$row;$row=endpoint_shell_expire($pdo,$row);
    // Returning lets the device transaction commit the settlement. Throwing would undo it.
    if($row['state']==='cancelled'&&endpoint_terminal_pending_start_expired($pending,time()))return ['ok'=>true,'state'=>'cancelled'];
    $meta=endpoint_terminal_metadata($row);
    if($row['state']!=='claimed'||$row['terminal_dispatched_at']!==null||($meta['review']['phase']??'ready')!=='ready')throw new DesktopRefused('terminal_already_dispatched');
    if(!endpoint_terminal_ownership($pdo,$row,$meta))throw new DesktopRefused('staff_authority_changed');
    if($startMs!==null&&$meta['authority_kind']==='staff')$startMs();
    if(isset($meta['delivery'])&&$retireAfterCommit===null)throw new LogicException('Retained delivery requires post-commit retirement');
    if($approved){$row['approval_fingerprint']=$meta['fingerprint'];endpoint_shell_event($pdo,$row,'terminal_human_approved',['fingerprint'=>$meta['fingerprint']]);}
    // Only the authenticated native start may replace an aged idle observation.
    // Validate the unchanged grant and current authority before recording it.
    endpoint_terminal_authority($pdo,$row,true,false);
    if($meta['tty']&&!$ttySupported)throw new DesktopRefused('terminal_tty_unsupported',409);
    endpoint_terminal_advertise($pdo,(int)$row['agent_id'],endpoint_terminal_presence((int)$row['tenant_id'],(int)$row['agent_id'],
        $meta['execution_context']==='system'?null:$row['session_id']),$ttySupported);
    endpoint_terminal_require_tty($pdo,$row,$meta);
    $independent=$meta['authority_kind']==='customer'?$row:null;
    if($meta['authority_kind']==='staff'&&$row['job_id']!==null){
        try{repair_execution_staff_session_idle($pdo,(int)$row['agent_id'],(int)$row['staff_session_id'],(int)$row['job_id'],$row['action_id']);}
        catch(RepairExecutionStaffRefused){throw new DesktopRefused('execution_unresolved');}
    }else{
        endpoint_shell_assert_idle($pdo,(int)$row['agent_id'],$row['action_id'],$independent);
        repair_execution_assert_idle($pdo,(int)$row['agent_id'],false,$row['action_id'],$row['job_id']===null?null:(int)$row['job_id'],$independent);
    }
    if($row['job_id']!==null){require_once __DIR__.'/endpoint_shell_alert.php';endpoint_shell_alert_start($pdo,$row);}
    $retained=isset($meta['delivery']);
    $terminalJson=json_encode($meta,JSON_THROW_ON_ERROR);
    if($startMs!==null&&$meta['authority_kind']==='staff'){
        $meta['start_ms']=$startMs();$terminalJson=json_encode($meta,JSON_THROW_ON_ERROR);
    }
    tenant_query($pdo,"UPDATE endpoint_shell_actions SET state='running',started_at=UTC_TIMESTAMP(),terminal_dispatched_at=UTC_TIMESTAMP(),approval_fingerprint=?,terminal_json=?"
        .($retained?',payload_id=NULL':'')." WHERE tenant_id=? AND action_id=?",[$row['approval_fingerprint'],$terminalJson,$row['tenant_id'],$row['action_id']]);
    if($retained&&$row['payload_id']!==null)$retireAfterCommit[]=$row['payload_id'];
    endpoint_terminal_renew($pdo,array_replace($row,['started_at'=>gmdate('Y-m-d H:i:s')]),$meta);
    endpoint_shell_event($pdo,$row,'terminal_started',['fingerprint'=>$meta['fingerprint'],'execution_context'=>$meta['execution_context']]);
    return ['ok'=>true,'state'=>'running'];
}

/** Bind the retained frame to the exact script and its original replay receipt. */
function endpoint_terminal_filtered_progress_hash(string $scriptHash,string $receiptHash,string $retainedJson):string
{
    return hash('sha256',$scriptHash."\n".$receiptHash."\n".$retainedJson);
}

function endpoint_terminal_exchange(PDO $pdo,array $row,mixed $input):array
{
    try{$progress=endpoint_terminal_progress($input);}catch(InvalidArgumentException){throw new DesktopRefused('invalid_result',400);}
    $meta=endpoint_terminal_metadata($row);
    if($progress['action_id']!==$row['action_id']||!hash_equals($meta['fingerprint'],$progress['fingerprint'])||$row['terminal_dispatched_at']===null)throw new DesktopRefused('terminal_result_owner');
    // A late first frame cannot acquire an expired lease or replace a committed no-start settlement.
    if(endpoint_terminal_no_start_frame($row)){
        $row=endpoint_shell_expire($pdo,$row);
        if($row['state']==='cancelled')return ['ok'=>true,'state'=>'cancelled'];
    }
    require_once __DIR__.'/westy_stop.php';
    $stopped=westy_stop_native_marked($pdo,$row);
    if($stopped){
        if(in_array($row['state'],['queued','claimed','running'],true))
            $row=endpoint_shell_terminate($pdo,$row,$row['state']==='running'?'unknown':'cancelled','shell_westy_stopped');
        if($progress['state']==='running')return ['ok'=>true,'state'=>$row['state']];
    }
    $progress['stdout']=endpoint_shell_scrub($progress['stdout']);$progress['stderr']=endpoint_shell_scrub($progress['stderr']);
    $wire=json_encode($progress,JSON_THROW_ON_ERROR);
    if($row['result_hash']!==null){
        if(!hash_equals($row['result_hash'],hash('sha256',$wire)))throw new DesktopRefused('result_already_recorded');
        return ['ok'=>true,'state'=>$row['state']];
    }
    $old=$row['terminal_progress_json']===null?null:endpoint_terminal_progress(json_decode($row['terminal_progress_json'],true,16,JSON_THROW_ON_ERROR));
    if($old!==null&&$progress['sequence']<$old['sequence'])throw new DesktopRefused('terminal_stale_progress');
    if($old!==null&&$progress['sequence']===$old['sequence']
        &&!hash_equals($meta['progress_sha256']??hash('sha256',json_encode($old,JSON_THROW_ON_ERROR)),hash('sha256',$wire)))throw new DesktopRefused('terminal_progress_changed');
    $control=$row['terminal_control_json']===null?null:json_decode($row['terminal_control_json'],true,16,JSON_THROW_ON_ERROR);
    if($progress['input_sequence']>($control['sequence']??0)||($old!==null&&$progress['input_sequence']<$old['input_sequence']))throw new DesktopRefused('terminal_input_owner');
    require_once __DIR__.'/repair_recipes.php';
    $typed=westy_update_service_output($row['script_sha256'],$progress['stdout']);
    if ($typed!==null) {
        $progress['stdout']=$typed;
        $progress['stderr']=westy_update_service_output($row['script_sha256'],'',$progress['stderr']);
    }
    $expired=endpoint_terminal_content_expired($row,$meta);$stored=$progress;
    $owned=$progress['state']!=='running'||$row['state']!=='running'||endpoint_terminal_ownership($pdo,$row,$meta);
    $meta['progress_sha256']=hash('sha256',$wire);
    unset($meta['filtered_progress_sha256']);
    if ($typed!==null && $meta['authority_kind']==='staff' && $progress['state']!=='completed') {
        $retained=json_encode($progress,JSON_THROW_ON_ERROR);
        if ($retained!==$wire) {
            $meta['filtered_progress_sha256']=endpoint_terminal_filtered_progress_hash($row['script_sha256'],$meta['progress_sha256'],$retained);
        }
    }
    if($expired){$meta['content_expired']=true;$stored['stdout']='';$stored['stderr']='';if($control!==null)$control['chars']='';}
    $row['terminal_progress_json']=json_encode($stored,JSON_THROW_ON_ERROR);$row['terminal_json']=json_encode($meta,JSON_THROW_ON_ERROR);
    tenant_query($pdo,'UPDATE endpoint_shell_actions SET terminal_progress_json=?,terminal_json=?,terminal_control_json=? WHERE tenant_id=? AND action_id=?',
        [$row['terminal_progress_json'],$row['terminal_json'],$control===null?null:json_encode($control,JSON_THROW_ON_ERROR),$row['tenant_id'],$row['action_id']]);
    if($progress['state']!=='running'){
        $result=array_intersect_key($progress,array_flip(['state','stdout','stderr','exit_code','duration_ms','truncated']));
        $state=$stopped?$row['state']:($row['state']==='cancelled'?'cancelled':$progress['state']);
        if(!$stopped&&$row['job_id']!==null){require_once __DIR__.'/endpoint_shell_alert.php';endpoint_shell_alert_settle($pdo,array_replace($row,['state'=>$state]),$result);}
        tenant_query($pdo,'UPDATE endpoint_shell_actions SET state=?,result_json=?,result_hash=?,finished_at=COALESCE(finished_at,UTC_TIMESTAMP()) WHERE tenant_id=? AND action_id=?',[$state,$expired?null:json_encode($result,JSON_THROW_ON_ERROR),hash('sha256',$wire),$row['tenant_id'],$row['action_id']]);
        endpoint_shell_event($pdo,$row,'terminal_result',['state'=>$state,'exit_code'=>$progress['exit_code'],'output_sha256'=>hash('sha256',$progress['stdout']."\n".$progress['stderr'])]);
        return ['ok'=>true,'state'=>$state];
    }
    $row=endpoint_shell_expire($pdo,$row);
    if($row['state']!=='running')return ['ok'=>true,'state'=>$row['state']];
    try{if(!$owned)throw new DesktopRefused('staff_authority_changed');endpoint_terminal_authority($pdo,$row,true);}
    catch(DesktopRefused|CustomerPortalRefused){endpoint_shell_terminate($pdo,$row,'unknown','terminal_authority_lost');return ['ok'=>true,'state'=>'unknown'];}
    endpoint_terminal_renew($pdo,$row,$meta);
    $next=$control!==null&&$control['sequence']===$progress['input_sequence']+1&&($control['released']??false)===true
        ?array_intersect_key($control,array_flip(['sequence','write_id','chars'])):null;
    return ['ok'=>true,'state'=>'running','input'=>$next];
}

/** Shared state machine, called only after the service token or paired native capability is authenticated. */
function endpoint_terminal_peer(PDO $pdo,array $agent,?array $session,string $operation,array $input,?array &$retireAfterCommit=null,?callable $startMs=null):array
{
    if(!$pdo->inTransaction())throw new LogicException('Terminal peer requires a device transaction');
    if(!endpoint_terminal_installed($pdo))return ['ok'=>true,'state'=>'unsupported'];
    $context=$session===null?'system':'user';
    if($operation==='terminal_delivery_capabilities'){
        if(!desktop_keys($input,['runtime'])||$input['runtime']!==ENDPOINT_TERMINAL_RUNTIME)
            throw new DesktopRefused('invalid_request',400);
        if($context==='system'&&endpoint_terminal_delivery_allocation_enabled($pdo,$agent))
            return ['ok'=>true,'state'=>'ready','delivery_version'=>1];
        return ['ok'=>true,'state'=>'unsupported'];
    }
    if(in_array($operation,['terminal_poll','terminal_reconcile'],true)){
        $delivery=endpoint_terminal_delivery_request($input,$session,$operation);
        $recovery=($input['recovery_version']??null)===1;
        $poll=$input;unset($poll['recovery_version']);
        if((array_key_exists('recovery_version',$input)&&!$recovery)||(!desktop_keys($poll,['runtime'])&&!desktop_keys($poll,['runtime','tty_supported']))||$input['runtime']!==ENDPOINT_TERMINAL_RUNTIME
            ||(array_key_exists('tty_supported',$input)&&!is_bool($input['tty_supported'])))throw new DesktopRefused('invalid_request',400);
        $ttySupported=$input['tty_supported']??false;
        // A viewer's chat-only Companion is answered idle after the sign-in checks, never advertised.
        if($session!==null&&desktop_session_chat_only($session)){desktop_authority($pdo,$session,false,null);return ['ok'=>true,'state'=>'idle'];}
        $presence=endpoint_terminal_presence((int)$agent['tenant_id'],(int)$agent['id'],$session['session_id']??null);
        if($session!==null)desktop_authority($pdo,$session,false,false);
        if($operation==='terminal_poll')endpoint_terminal_advertise($pdo,(int)$agent['id'],$presence,$ttySupported);
        if($operation==='terminal_reconcile'){
            $candidate=$recovery?endpoint_terminal_recovery_candidate($pdo,$agent,$session,$context):null;
            return $candidate===null?['ok'=>true,'state'=>'idle']:['ok'=>true,'state'=>'reconciling','recovery'=>$candidate];
        }
        if($delivery!==null)return endpoint_terminal_delivery_poll($pdo,$agent,$delivery,$recovery);
        $values=[$agent['tenant_id'],$agent['id'],$context];
        if($session!==null)$values[]=$session['session_id'];
        $rows=tenant_query($pdo,"SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND agent_id=? AND terminal_json IS NOT NULL
            AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.execution_context'))=? AND state IN ('queued','claimed','running')"
            .($session===null?'':' AND session_id=?').' ORDER BY created_at,action_id LIMIT 20 FOR UPDATE',$values)->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){
            $reply=endpoint_terminal_claim($pdo,$row);
            if($reply['state']!=='idle')return $reply;
        }
        if($recovery&&($candidate=endpoint_terminal_recovery_candidate($pdo,$agent,$session,$context))!==null)
            return ['ok'=>true,'state'=>'reconciling','recovery'=>$candidate];
        return ['ok'=>true,'state'=>'idle'];
    }
    $keys=['action_id','fingerprint'];
    if($operation==='terminal_start'){
        $keys[]='approved';
        if(array_key_exists('tty_supported',$input)){
            if(!is_bool($input['tty_supported']))throw new DesktopRefused('invalid_request',400);
            $keys[]='tty_supported';
        }
    }
    elseif($operation==='terminal_progress')$keys[]='progress';
    elseif($operation==='terminal_recovery')array_push($keys,'lease_released','method','progress');
    elseif($operation!=='terminal_stop')throw new DesktopRefused('unsupported_action',400);
    $deliveryId=null;
    if(array_key_exists('delivery_id',$input)){
        if($operation==='terminal_recovery'||!desktop_id($input['delivery_id']))throw new DesktopRefused('invalid_request',400);
        $keys[]='delivery_id';$deliveryId=$input['delivery_id'];
    }
    if(!desktop_keys($input,$keys)||!desktop_id($input['action_id'])||!is_string($input['fingerprint']))throw new DesktopRefused('invalid_request',400);
    $row=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND agent_id=? AND action_id=? FOR UPDATE',[$agent['tenant_id'],$agent['id'],$input['action_id']])->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['terminal_json']===null)throw new DesktopRefused('action_unavailable');
    $meta=endpoint_terminal_metadata($row);
    $recovering=$operation==='terminal_recovery'&&$row['job_id']===null
        &&($session===null?(int)$row['client_id']===(int)$agent['client_id']:
            endpoint_terminal_recovery_owner($row,json_decode($session['actor_scope_json'],true),$session));
    if($meta['execution_context']!==$context||!hash_equals($meta['fingerprint'],$input['fingerprint'])
        ||($session!==null&&!$recovering&&($row['session_id']!==$session['session_id']||$row['actor_scope_json']!==$session['actor_scope_json'])))throw new DesktopRefused('terminal_result_owner',403);
    if($operation==='terminal_recovery'){
        if(!$recovering)throw new DesktopRefused('terminal_result_owner',403);
        return endpoint_terminal_recovery_record($pdo,$row,$input);
    }
    endpoint_terminal_delivery_owner($agent,$row,$deliveryId);
    if($operation==='terminal_progress')
        return endpoint_terminal_delivery_reply(endpoint_terminal_exchange($pdo,$row,$input['progress']),$row,$deliveryId);
    if($operation==='terminal_stop'){
        if(endpoint_terminal_no_start_frame($row))$row=endpoint_shell_expire($pdo,$row);
        if($row['state']==='running'&&endpoint_terminal_no_start_frame($row))
            endpoint_shell_terminate($pdo,$row,'cancelled','terminal_start_unacknowledged',['outcome'=>'not started']);
        elseif(in_array($row['state'],['queued','claimed','running'],true))
            endpoint_shell_terminate($pdo,$row,$row['state']==='running'?'unknown':'cancelled','terminal_stopped');
        return endpoint_terminal_delivery_reply(['ok'=>true,'state'=>'stopped'],$row,$deliveryId);
    }
    if(!is_bool($input['approved'])||($session===null&&$input['approved']))throw new DesktopRefused('invalid_approval',403);
    return endpoint_terminal_delivery_reply(endpoint_terminal_start($pdo,$row,$input['approved'],$input['tty_supported']??false,$retireAfterCommit,$startMs),$row,$deliveryId);
}
/** Attach only a proof the full delivery authority will check again under the device lock. */
function endpoint_terminal_ownership(PDO $pdo,array $row,array &$meta):bool
{
    $scope=ai_tenant_context_memo_scope()['terminal_workflows']??null;
    if($scope===null||$meta['authority_kind']!=='staff')return true;
    require_once __DIR__.'/westy_workflow.php';
    $sid=(int)$row['staff_session_id'];
    if(!westy_workflow_can_work($pdo,$sid))return false;
    $key=$scope['sessions'][$sid]??null;
    if($key===null)return !isset($meta['ownership']);
    if(isset($meta['ownership'])&&$meta['ownership']['workflow_id']!==$key)return false;
    $meta['ownership']=$scope['proofs'][$key]['ownership'];
    return true;
}

/** A plain candidate read grants no work. The device transaction verifies the workflow version,
 * every local Stop and the action owner, including for a retained delivery. */
function endpoint_terminal_preflight(PDO $pdo,array $agent,string $op,array $data,?callable $clock=null):array
{
    $tid=tenant_require();$scope=['pdo'=>$pdo,'tenant'=>$tid,'sessions'=>[],'proofs'=>[],'running_progress'=>$op==='terminal_progress'];
    if(!in_array($op,['terminal_poll','terminal_start','terminal_progress'],true)||!endpoint_terminal_installed($pdo))return $scope;
    if($op==='terminal_progress'&&($data['progress']['state']??null)!=='running')return $scope;
    $agent=desktop_agent($pdo,(int)$agent['tenant_id'],(int)$agent['id'],false);
    $params=[$tid,$agent['id'],$agent['client_id']];
    if($op==='terminal_poll'){
        $poll=$data;$delivery=endpoint_terminal_delivery_request($poll,null,$op);
        if(array_key_exists('recovery_version',$poll)&&$poll['recovery_version']!==1)return $scope;
        unset($poll['recovery_version']);
        if((!desktop_keys($poll,['runtime'])&&!desktop_keys($poll,['runtime','tty_supported']))||($poll['runtime']??null)!==ENDPOINT_TERMINAL_RUNTIME
            ||(array_key_exists('tty_supported',$poll)&&!is_bool($poll['tty_supported'])))return $scope;
        $where="state='queued'";
        if($delivery!==null){
            $bound="state='claimed' AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.delivery.id_sha256'))=?";
            // A concurrent first poll may still have an uncommitted binding. Verify candidate
            // sessions here; phase two can return only its exact binding under the device lock.
            $where="($where OR ($bound))";
            $params[]=endpoint_terminal_delivery_hash($agent,$delivery['delivery_id']);
        }
    }else{
        if(!desktop_id($data['action_id']??null)||!is_string($data['fingerprint']??null))return $scope;
        if(array_key_exists('delivery_id',$data)&&!desktop_id($data['delivery_id']))return $scope;
        if($op==='terminal_start'&&($data['approved']??null)!==false)return $scope;
        $where='action_id=? AND state=?';array_push($params,$data['action_id'],$op==='terminal_start'?'claimed':'running');
    }
    $rows=tenant_query($pdo,"SELECT action_id,client_id,job_id,staff_session_id,terminal_json FROM endpoint_shell_actions WHERE tenant_id=? AND agent_id=? AND client_id=?
        AND job_id IS NOT NULL AND origin_channel='alert' AND terminal_json IS NOT NULL AND ($where)
        AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.authority_kind'))='staff' AND JSON_UNQUOTE(JSON_EXTRACT(terminal_json,'$.execution_context'))='system'
        ORDER BY (state='claimed') DESC,created_at,action_id LIMIT 20",$params)->fetchAll(PDO::FETCH_ASSOC);
    if(!$rows)return $scope;
    require_once __DIR__.'/westy_workflow.php';
    require_once __DIR__.'/westy_stop.php';
    $memo=ai_tenant_context_memo_scope();$memo['terminal_send_deadline']=hrtime(true)+1500000000;
    $sender=static function(string $body)use($pdo,$memo):array{
        if($pdo->inTransaction())throw new LogicException('Agent ownership send inside a transaction');
        if(hrtime(true)>=$memo['terminal_send_deadline'])return ['ok'=>false,'error'=>'handoff_http_0'];
        return westy_workflow_send($body);
    };
    foreach($rows as $row){
        $sid=(int)$row['staff_session_id'];if(array_key_exists($sid,$scope['sessions']))continue;
        $meta=endpoint_terminal_metadata($row);
        if($op!=='terminal_poll'){
            if(!hash_equals($meta['fingerprint'],$data['fingerprint']))continue;
            endpoint_terminal_delivery_owner($agent,$row,$data['delivery_id']??null);
        }
        $scope['sessions'][$sid]=false;
        try{
            $w=westy_workflow_for_session($pdo,$sid);
            if(!$w){if(!isset($meta['ownership']))$scope['sessions'][$sid]=null;continue;}
            $scope['sessions'][$sid]=$w['id'];$saved=$meta['ownership']??null;
            if($saved!==null&&$saved['workflow_id']!==$w['id'])continue;
            // A takeover between Claim and Start can exist only at Safeharbor. Start always
            // checks live. Running progress can use its recent proof for the same workflow.
            $proof=null;
            if(westy_workflow_verify_agent($pdo,$w,$sender,$proof,$scope['running_progress']?$saved:null,$clock)&&endpoint_terminal_ownership_valid($proof))
                $scope['proofs'][$w['id']]=['ownership'=>$proof,'remote_state'=>'working'];
        }catch(RuntimeException $error){if($error instanceof PDOException&&!westy_stop_retryable_database_error($error))throw $error;}
    }
    if($scope['proofs']||in_array(null,$scope['sessions'],true)){
        // Prefetch signed status for the base and configured roles. The approval decision rows
        // are read again under the transaction locks, including a concurrent rejection.
        require_once __DIR__.'/ai.php';
        ai_assistant_approval_state();
    }
    return $scope;
}

function endpoint_terminal_agent(PDO $pdo,array $authenticatedAgent,array $input,?float $requestAt=null,?callable $clock=null,?callable $ownershipClock=null):array
{
    if(!desktop_keys($input,['contract','operation','data'])||$input['contract']!==ENDPOINT_TERMINAL_CONTRACT
        ||!is_string($input['operation'])||!is_array($input['data']))throw new DesktopRefused('invalid_request',400);
    $startMs=null;
    if($input['operation']==='terminal_start'){
        $clock??=static fn():float=>microtime(true);
        // Only the HTTP entry point has the agent's request arrival. Internal callers still record duration.
        $startedAt=$requestAt??$clock();
        $startMs=static fn():int=>endpoint_terminal_start_ms($startedAt,$clock(),$requestAt!==null);
    }
    $retireAfterCommit=[];$oldWait=null;
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
        $oldWait=(int)$pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout')->fetchColumn();
        if($oldWait>2)$pdo->exec('SET SESSION innodb_lock_wait_timeout=2');
    }
    try{
        $reply=ai_tenant_context_memo_scope(static function()use($pdo,$authenticatedAgent,$input,&$retireAfterCommit,$startMs,$ownershipClock):array{
            $memo=ai_tenant_context_memo_scope();
            $memo['terminal_workflows']=endpoint_terminal_preflight($pdo,$authenticatedAgent,$input['operation'],$input['data'],$ownershipClock);
            return desktop_transaction($pdo,static function()use($pdo,$authenticatedAgent,$input,&$retireAfterCommit,$startMs):array{
                $agent=desktop_agent($pdo,(int)$authenticatedAgent['tenant_id'],(int)$authenticatedAgent['id']);
                return endpoint_terminal_peer($pdo,$agent,null,$input['operation'],$input['data'],$retireAfterCommit,$startMs);
            });
        });
    }finally{if($oldWait>2)$pdo->exec('SET SESSION innodb_lock_wait_timeout='.$oldWait);}
    // SQL already forbids redelivery. Failed cleanup cannot undo the committed
    // start or hide its acknowledgment; the unchanged volatile TTL prunes it.
    foreach($retireAfterCommit as $id)try{desktop_transient_forget($id);}catch(Throwable){}
    return $reply;
}
