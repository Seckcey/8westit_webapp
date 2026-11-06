<?php
/** Interactive-user tools never enter the privileged agent job queue. */
declare(strict_types=1);
require_once __DIR__.'/desktop_contract.php';
require_once __DIR__.'/desktop_transient.php';
require_once __DIR__.'/customer_portal.php';
require_once __DIR__.'/customer_device_operations.php';
require_once __DIR__.'/desktop_execution_guard.php';
require_once __DIR__.'/capabilities.php';

// Westy Companion for Mac 0.1 is chat-only: it may pair, report presence and be bound/renewed by
// Safeharbor. A 0.2 pairing may also run westy-cua-v1 computer control, but only while its agent
// advertises macos_westy_control. Shell and terminal paths keep calling desktop_agent() strictly.
const MP_DESKTOP_MAC_COMPANION_VERSIONS = ['0.1.0','0.2.0'];
const MP_DESKTOP_MAC_COMPANION_CAPABILITY = 'macos_westy_companion';
const MP_DESKTOP_MAC_CONTROL_VERSIONS = ['0.2.0'];
const MP_DESKTOP_MAC_CONTROL_CAPABILITY = 'macos_westy_control';

// Keep the matcher in its existing service file during per-file deployments.
// The mutual require_once loads declarations once, including for cold callers.
require_once __DIR__.'/desktop_service.php';

function desktop_config(): array
{
    $config = cfg('desktop_companion',[]);
    if (!is_array($config) || !is_string($config['service_secret'] ?? null)
        || preg_match('/\A[a-f0-9]{64}\z/D',$config['service_secret']) !== 1
        || $config['service_secret'] === str_repeat('0',64)
        || ($config['native_origin']??null)!=='https://support.8westit.com'
        || desktop_origin($config['portal_origin'] ?? null) !== ($config['portal_origin'] ?? ''))
        throw new DesktopRefused('connection_unavailable',503);
    return $config;
}
function desktop_transaction(PDO $pdo, callable $run): mixed
{
    if ($pdo->inTransaction() || !$pdo->beginTransaction()) throw new DesktopRefused('service_unavailable',503);
    try { $result = $run(); $pdo->commit(); return $result; }
    catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}
function desktop_event(PDO $pdo,array $session,string $event,array $details=[],?string $action=null): void
{
    // Do not pass screen pixels, raw typed text, credentials or whole tool bodies here.
    $actor = json_decode((string)($session['actor_scope_json'] ?? 'null'),true);
    tenant_prepare($pdo,'INSERT INTO desktop_interactive_events
        (tenant_id,client_id,agent_id,session_id,task_id,conversation_id,origin_channel,subject,action_id,event,details_json,created_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())')->execute([$session['tenant_id'],$session['client_id'],$session['agent_id'],
        $session['session_id'],$session['task_id']??null,$session['conversation_id']??null,$session['origin_channel']??null,
        $actor['subject']??null,$action,$event,json_encode($details,JSON_THROW_ON_ERROR)]);
}
function desktop_policy(PDO $pdo,bool $control): void
{
    $path=__DIR__.'/westy_capability_policy.php';
    if (!is_file($path)) throw new DesktopRefused('policy_unavailable',503);
    require_once $path;
    $policy=westy_policy_read($pdo,true);
    if ($policy===null || ($policy['capabilities']['screen_read']??null)!==true
        || ($control && ($policy['capabilities']['computer_use']??null)!==true))
        throw new DesktopRefused('capability_disabled',403);
}
/**
 * Lock one current device. A Mac is admitted only as a Westy Companion: for presence, binding, state
 * and renewal ($allowMacCompanion), or for screen and control of exactly $macControlSession.
 */
function desktop_agent(PDO $pdo,int $tenant,int $agent,bool $lock=true,bool $allowMacCompanion=false,?array $macControlSession=null): array
{
    if(tenant_require()!==$tenant)throw new DesktopRefused('tenant_mismatch',403);
    $query=$pdo->prepare("SELECT a.*,t.status AS tenant_status FROM agents a JOIN tenants t ON t.id=a.tenant_id
        WHERE a.tenant_id=? AND a.id=?".($lock?' FOR UPDATE':''));
    $query->execute([$tenant,$agent]);$row=$query->fetch(PDO::FETCH_ASSOC);
    $platformAllowed=is_array($row)&&(stripos((string)($row['os_name']??''),'windows')!==false
        || ($allowMacCompanion&&desktop_agent_is_mac_companion($row))
        || ($macControlSession!==null&&desktop_mac_control($pdo,$row,$macControlSession)));
    if (!$row || $row['tenant_status']!=='active' || !empty($row['is_archived']) || !empty($row['isolated'])
        || (int)($row['client_id']??0)<1 || !$platformAllowed)
        throw new DesktopRefused('device_unavailable',403);
    return $row;
}
/** A stable Mac 0.6.0+ build that advertises the companion pairing broker. */
function desktop_agent_is_mac_companion(array $row): bool
{
    return mp_agent_platform($row)==='macos'&&mp_agent_supports_capability($row,MP_DESKTOP_MAC_COMPANION_CAPABILITY);
}
/** A stable Mac 0.7.0+ build that also advertises Westy computer control. */
function desktop_agent_is_mac_control(array $row): bool
{
    return desktop_agent_is_mac_companion($row)&&mp_agent_supports_capability($row,MP_DESKTOP_MAC_CONTROL_CAPABILITY);
}
/** The Westy Companion for Mac version recorded when this pairing was minted, if any. */
function desktop_mac_pairing_version(PDO $pdo,array $session): ?string
{
    $details=tenant_query($pdo,"SELECT details_json FROM desktop_interactive_events WHERE tenant_id=? AND session_id=? AND event='pairing_created' ORDER BY id LIMIT 1",
        [$session['tenant_id'],$session['session_id']])->fetchColumn();
    $version=is_string($details)?(json_decode($details,true)['companion_version']??null):null;
    return is_string($version)?$version:null;
}
/**
 * A control-capable Mac: this pairing came from Westy Companion for Mac 0.2 and its agent currently
 * advertises macos_westy_control. Every other Mac pairing, including 0.1, stays chat-only.
 */
function desktop_mac_control(PDO $pdo,array $agent,array $session): bool
{
    return desktop_agent_is_mac_control($agent)&&(int)$session['tenant_id']===(int)$agent['tenant_id']
        &&(int)$session['agent_id']===(int)$agent['id']
        &&in_array(desktop_mac_pairing_version($pdo,$session),MP_DESKTOP_MAC_CONTROL_VERSIONS,true);
}
/** A pairing's agent row, unlocked and unchecked, for platform decisions. Locked gates decide again. */
function desktop_session_agent(PDO $pdo,array $session): ?array
{
    if(tenant_require()!==(int)$session['tenant_id'])throw new DesktopRefused('tenant_mismatch',403);
    $query=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=?');
    $query->execute([(int)$session['tenant_id'],(int)$session['agent_id']]);$row=$query->fetch(PDO::FETCH_ASSOC);
    return is_array($row)?$row:null;
}
function desktop_session_platform(PDO $pdo,array $session): string
{ return mp_agent_platform(desktop_session_agent($pdo,$session)??[]); }
function desktop_scope(array $scope): array
{
    // Reuse the established exact customer identity schema and current revocation check.
    $checked=mp_cp_request(json_encode(['action'=>'devices','scope'=>$scope,'input'=>['after'=>0]],JSON_THROW_ON_ERROR));
    mp_cp_authorized($checked['scope']);return $checked['scope'];
}
function desktop_authority(PDO $pdo,array $session,bool $control=false,?bool $screen=true): array
{
    if (!$pdo->inTransaction() || strtotime($session['expires_at'].' UTC')<=time()) throw new DesktopRefused('session_expired',403);
    // Presence, binding, state and renewal (no control, screen=null) carry no execution authority,
    // so they admit every Mac companion. Screen and control (screen=true) admit only a control-capable
    // Mac pairing; shell and terminal diagnostics (screen=false) stay Windows-only.
    $agent=desktop_agent($pdo,(int)$session['tenant_id'],(int)$session['agent_id'],true,!$control&&$screen===null,$screen===true?$session:null);
    if ((int)$agent['client_id']!==(int)$session['client_id']) throw new DesktopRefused('device_reassigned',403);
    $scope=desktop_scope(json_decode((string)$session['actor_scope_json'],true,12,JSON_THROW_ON_ERROR));
    try { $binding=mp_cp_binding($pdo,mp_cp_config(cfg('customer_portal',[])),$scope,true); }
    finally { tenant_bind((int)$session['tenant_id']); }
    if ($binding['tenant_id']!==(int)$session['tenant_id'] || $binding['client_id']!==(int)$session['client_id']
        || !in_array($scope['role'],MP_CP_OPERATE_ROLES,true)) throw new DesktopRefused('actor_unavailable',403);
    mp_da_require($pdo,$binding,(int)$session['agent_id'],true);
    if($screen===true)desktop_policy($pdo,$control);
    elseif($screen===false) {
        require_once __DIR__.'/westy_capability_policy.php';
        if(!westy_policy_allows($pdo,'diagnostics'))throw new DesktopRefused('capability_disabled',403);
    }
    return $agent;
}
function desktop_session(PDO $pdo,string $id,int $tenant,int $client,bool $lock=true): array
{
    if(tenant_require()!==$tenant)throw new DesktopRefused('tenant_mismatch',403);
    if(!desktop_id($id))throw new DesktopRefused('invalid_session',400);
    $q=tenant_prepare($pdo,"SELECT s.*,COALESCE(NULLIF(a.display_name,''),a.hostname) AS device_name
        FROM desktop_interactive_sessions s JOIN agents a ON a.tenant_id=s.tenant_id AND a.id=s.agent_id
        WHERE s.session_id=? AND s.tenant_id=? AND a.tenant_id=? AND s.client_id=?".($lock?' FOR UPDATE':''));
    $q->execute([$id,$tenant,$tenant,$client]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new DesktopRefused('session_unavailable',404);return $row;
}
/** Separate negotiated native presence; ordinary legacy polls cannot renew. */
function desktop_connection_marker(array $session):string
{ return substr(hash('sha256','desktop-connection-renewal-v1:'.$session['tenant_id'].':'.$session['agent_id'].':'.$session['session_id']),0,32); }

function desktop_connection_presence(PDO $pdo,array $session):void
{
    if(!endpoint_terminal_installed($pdo))throw new DesktopRefused('desktop_upgrade_required');
    desktop_authority($pdo,$session,false,null);
    tenant_query($pdo,'INSERT INTO endpoint_shell_presence(session_id,tenant_id,agent_id,policy_version,last_seen_at) VALUES(?,?,?,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE policy_version=1,last_seen_at=UTC_TIMESTAMP()',
        [desktop_connection_marker($session),$session['tenant_id'],$session['agent_id']]);
    tenant_query($pdo,'UPDATE desktop_interactive_sessions SET last_native_at=UTC_TIMESTAMP() WHERE tenant_id=? AND session_id=?',[$session['tenant_id'],$session['session_id']]);
}

function desktop_connection_renew(PDO $pdo,array $session,array $input):array
{
    // Called only after the exact actor and current issuer/customer authority
    // have been checked under agent-before-session locks by the signed service.
    $now=time();
    if(!is_int($input['issued_at'])||!is_int($input['authority_expires_at'])
        ||$input['issued_at']<=0||$input['issued_at']>$now||$input['authority_expires_at']<=$now
        ||$input['authority_expires_at']-$input['issued_at']>28800
        ||!is_string($input['authority_key'])||!preg_match('/\A[a-f0-9]{64}\z/D',$input['authority_key'])
        ||in_array($session['state'],['pairing','revoked','expired'],true)||strtotime($session['expires_at'].' UTC')<=$now)
        throw new DesktopRefused('session_expired',403);
    if(!endpoint_terminal_installed($pdo))throw new DesktopRefused('desktop_upgrade_required');
    $present=tenant_query($pdo,'SELECT last_seen_at FROM endpoint_shell_presence WHERE tenant_id=? AND agent_id=? AND session_id=? AND policy_version=1 AND last_seen_at>UTC_TIMESTAMP()-INTERVAL 15 SECOND AND last_seen_at<=UTC_TIMESTAMP() FOR UPDATE',
        [$session['tenant_id'],$session['agent_id'],desktop_connection_marker($session)])->fetchColumn();
    if($present===false)throw new DesktopRefused('companion_offline');
    $authority=['issued_at'=>$input['issued_at'],'expires_at'=>$input['authority_expires_at'],'key'=>$input['authority_key']];
    $prior=tenant_query($pdo,"SELECT details_json FROM desktop_interactive_events WHERE tenant_id=? AND session_id=? AND event='connection_authorized' ORDER BY id LIMIT 1",
        [$session['tenant_id'],$session['session_id']])->fetchColumn();
    if($prior!==false){
        $stored=json_decode($prior,true,8,JSON_THROW_ON_ERROR);
        if(!is_array($stored)||!desktop_keys($stored,array_keys($authority)))throw new DesktopRefused('actor_unavailable',403);
        foreach($authority as $key=>$value)if($stored[$key]!==$value)throw new DesktopRefused('actor_unavailable',403);
    }
    else desktop_event($pdo,$session,'connection_authorized',$authority);
    // Recheck time after authority/presence work. Neither task nor action state,
    // epoch, deadline, approval, consumed input or execution journal is renewed.
    $now=time();if(strtotime($session['expires_at'].' UTC')<=$now||$input['authority_expires_at']<=$now)throw new DesktopRefused('session_expired',403);
    $expires=min($now+1800,$input['authority_expires_at']);
    tenant_query($pdo,'UPDATE desktop_interactive_sessions SET expires_at=? WHERE tenant_id=? AND session_id=?',
        [gmdate('Y-m-d H:i:s',$expires),$session['tenant_id'],$session['session_id']]);
    return ['version'=>1,'session_id'=>$session['session_id'],'expires_at'=>$expires,'authority_expires_at'=>$input['authority_expires_at'],'server_unix'=>$now];
}
/**
 * Validate one platform's exact pairing identity. The storage columns are named for the first
 * (Windows) companion; macOS values are namespaced (macos-uid-*, macos-session-*) so they can never
 * parse as a Windows SID, and the kernel-attested audit session takes the per-logon session slot.
 *
 * @return array{sid:string,logon:string,session:int}
 */
function desktop_pair_identity(array $authenticatedAgent,array $input): array
{
    if(mp_agent_platform($authenticatedAgent)==='macos'){
        if(!desktop_keys($input,['contract','macos_uid','macos_session','companion_version'])
            ||$input['contract']!==MP_DESKTOP_CONTRACT
            ||!is_int($input['macos_uid'])||$input['macos_uid']<501||$input['macos_uid']>2147483647
            ||!is_int($input['macos_session'])||$input['macos_session']<1||$input['macos_session']>2147483647
            ||!in_array($input['companion_version'],MP_DESKTOP_MAC_COMPANION_VERSIONS,true))throw new DesktopRefused('invalid_request',400);
        return ['sid'=>'macos-uid-'.$input['macos_uid'],
            'logon'=>'macos-session-'.$input['macos_session'].'-uid-'.$input['macos_uid'],'session'=>$input['macos_session']];
    }
    if(!desktop_keys($input,['contract','windows_sid','logon_sid','windows_session','companion_version'])
        ||$input['contract']!==MP_DESKTOP_CONTRACT || !is_string($input['windows_sid'])
        ||preg_match('/\AS-1-(?:[0-9]+-){1,15}[0-9]+\z/D',$input['windows_sid'])!==1
        ||!is_string($input['logon_sid'])||preg_match('/\AS-1-5-5-[0-9]+-[0-9]+\z/D',$input['logon_sid'])!==1
        ||!is_int($input['windows_session'])||$input['windows_session']<1||$input['windows_session']>65535
        ||!in_array($input['companion_version'],['0.1.0','0.1.1','0.1.2'],true))throw new DesktopRefused('invalid_request',400);
    return ['sid'=>$input['windows_sid'],'logon'=>$input['logon_sid'],'session'=>$input['windows_session']];
}
function desktop_pair(PDO $pdo,array $authenticatedAgent,array $input): array
{
    $identity=desktop_pair_identity($authenticatedAgent,$input);
    $config=desktop_config();$tenant=(int)$authenticatedAgent['tenant_id'];
    // A Mac pairing records its Westy Companion version: only a 0.2 pairing can ever hold control.
    $created=mp_agent_platform($authenticatedAgent)==='macos'?['companion_version'=>$input['companion_version']]:[];
    return desktop_transaction($pdo,static function()use($pdo,$authenticatedAgent,$identity,$config,$tenant,$created):array{
        tenant_bind($tenant);
        $agent=desktop_agent($pdo,$tenant,(int)$authenticatedAgent['id'],true,true);
        // The locked row decides again: the platform cannot change between validation and minting.
        if((mp_agent_platform($agent)==='macos')!==(mp_agent_platform($authenticatedAgent)==='macos'))
            throw new DesktopRefused('device_unavailable',403);
        $active=tenant_prepare($pdo,"SELECT COUNT(*) FROM desktop_interactive_sessions WHERE tenant_id=? AND agent_id=? AND created_at>UTC_TIMESTAMP()-INTERVAL 1 MINUTE");
        $active->execute([$tenant,$agent['id']]);if((int)$active->fetchColumn()>=12)throw new DesktopRefused('rate_limit',429);
        $prior=tenant_prepare($pdo,"SELECT * FROM desktop_interactive_sessions WHERE tenant_id=? AND agent_id=? AND windows_session=? AND logon_sid=? AND state NOT IN ('revoked','expired') FOR UPDATE");
        $prior->execute([$tenant,$agent['id'],$identity['session'],$identity['logon']]);
        foreach($prior->fetchAll(PDO::FETCH_ASSOC) as $old){
            desktop_stop($pdo,$old,'pairing_replaced');
            tenant_prepare($pdo,"UPDATE desktop_interactive_sessions SET state='revoked' WHERE tenant_id=? AND session_id=?")->execute([$tenant,$old['session_id']]);
        }
        $id=bin2hex(random_bytes(16));$capability=bin2hex(random_bytes(32));$expires=time()+1800;
        tenant_prepare($pdo,"INSERT INTO desktop_interactive_sessions(session_id,tenant_id,client_id,agent_id,native_capability_hash,
            windows_sid,logon_sid,windows_session,state,last_native_at,created_at,expires_at)
            VALUES(?,?,?,?,?,?,?,?,'pairing',UTC_TIMESTAMP(),UTC_TIMESTAMP(),?)")
            ->execute([$id,$tenant,$agent['client_id'],$agent['id'],hash('sha256',$capability),$identity['sid'],
                $identity['logon'],$identity['session'],gmdate('Y-m-d H:i:s',$expires)]);
        $row=desktop_session($pdo,$id,$tenant,(int)$agent['client_id']);desktop_event($pdo,$row,'pairing_created',$created);
        return ['ok'=>true,'contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$id,'native_capability'=>$capability,
            'native_url'=>$config['native_origin'].'/api/desktop_native.php',
            'portal_url'=>$config['portal_origin'].'/portal/desktop.php?pair='.$id,'expires_at'=>$expires];
    });
}
function desktop_stop(PDO $pdo,array $session,string $reason): void
{
    require_once __DIR__.'/endpoint_shell.php';
    if(endpoint_shell_installed($pdo)){
        $shells=tenant_query($pdo,"SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND session_id=? AND state IN ('queued','claimed','running') FOR UPDATE",[$session['tenant_id'],$session['session_id']]);
        foreach($shells->fetchAll(PDO::FETCH_ASSOC) as $shell){
            $state=$shell['state']==='running'?'unknown':'cancelled';
            endpoint_shell_terminate($pdo,$shell,$state,'shell_stopped',['reason'=>$reason]);
        }
    }
    $cleanupFailed=false;
    $observationMetadata=json_decode((string)($session['last_observation_json']??'null'),true);
    try{desktop_transient_forget($observationMetadata['review_payload']??null);}catch(Throwable){$cleanupFailed=true;}
    try{desktop_transient_forget($session['observation_payload']??null);}catch(Throwable){$cleanupFailed=true;}
    $pending=tenant_prepare($pdo,"SELECT action_payload FROM desktop_interactive_actions WHERE tenant_id=? AND session_id=? AND task_id=? AND state IN ('queued','claimed') FOR UPDATE");
    $pending->execute([$session['tenant_id'],$session['session_id'],$session['task_id']]);
    foreach($pending->fetchAll(PDO::FETCH_COLUMN) as $payload)
        try{desktop_transient_forget($payload);}catch(Throwable){$cleanupFailed=true;}
    // A pairing that has ended stays ended: its native capability must never resolve again.
    tenant_prepare($pdo,"UPDATE desktop_interactive_sessions SET state=IF(state IN ('revoked','expired'),state,'stopped'),observation_payload=NULL,
        observation_request_id=NULL,observation_expires_at=NULL,last_observation_json=NULL,
        intent='',display_name='',target_json=NULL,allowed_origins_json=NULL WHERE tenant_id=? AND session_id=?")
        ->execute([$session['tenant_id'],$session['session_id']]);
    tenant_prepare($pdo,"UPDATE desktop_interactive_actions SET state=CASE WHEN state='claimed' THEN 'unknown' ELSE 'cancelled' END,
        action_payload=NULL,finished_at=UTC_TIMESTAMP() WHERE tenant_id=? AND session_id=? AND task_id=? AND state IN ('queued','claimed')")
        ->execute([$session['tenant_id'],$session['session_id'],$session['task_id']]);
    if(!in_array($session['state'],['stopped','revoked','expired'],true))desktop_event($pdo,$session,'stopped',['reason'=>$reason]);
    if($cleanupFailed)desktop_event($pdo,$session,'transient_cleanup_required');
}
function desktop_service_auth(PDO $pdo,string $body,array $server,int $now): void
{
    $config=desktop_config();$ts=$server['HTTP_X_PORTAL_TIMESTAMP']??null;$nonce=$server['HTTP_X_PORTAL_NONCE']??null;
    $signature=$server['HTTP_X_PORTAL_SIGNATURE']??null;
    if(($server['REQUEST_METHOD']??'')!=='POST'||($server['REQUEST_URI']??'')!==MP_DESKTOP_SERVICE_PATH
        ||strlen($body)>131072||!is_string($ts)||preg_match('/\A[0-9]{10}\z/D',$ts)!==1||abs($now-(int)$ts)>60
        ||!desktop_id($nonce)||!is_string($signature)||preg_match('/\A[a-f0-9]{64}\z/D',$signature)!==1
        ||!hash_equals(hash_hmac('sha256',desktop_service_preimage($ts,$nonce,$body),$config['service_secret']),$signature))
        throw new DesktopRefused('service_authentication',401);
    try{$pdo->prepare('INSERT INTO service_nonces(nonce) VALUES(?)')->execute([$nonce]);}
    catch(PDOException $error){if($error->getCode()==='23000')throw new DesktopRefused('service_replay',401);throw $error;}
}
