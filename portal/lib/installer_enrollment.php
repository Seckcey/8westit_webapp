<?php
/** Read-only customer installer ownership checks; never reset or move an endpoint. */
declare(strict_types=1);
require_once __DIR__.'/customer_portal.php';

const MP_IE_CONTEXT='customer-installer-ownership-v1';

function mp_ie_proof(array $value,string $secret):string
{
    $body=id_b64url_encode(json_encode($value,JSON_THROW_ON_ERROR));
    return $body.'.'.hash_hmac('sha256',MP_IE_CONTEXT."\n".$body,$secret);
}

function mp_ie_read_proof(string $proof,int $keyId,string $secret,int $now):array
{
    if(!preg_match('/^([A-Za-z0-9_-]{1,1024})\.([a-f0-9]{64})$/D',$proof,$parts)
        || !hash_equals(hash_hmac('sha256',MP_IE_CONTEXT."\n".$parts[1],$secret),$parts[2]))throw new CustomerPortalRefused('unavailable',401);
    try{$value=json_decode((string)id_b64url_decode($parts[1]),true,8,JSON_THROW_ON_ERROR);}catch(Throwable){throw new CustomerPortalRefused('unavailable',401);}
    if(!is_array($value)||!suite_revocation_exact_keys($value,['key_binding','started_at','agent_binding','last_seen','nonce'])
        ||!is_string($value['key_binding'])||!hash_equals(hash_hmac('sha256','key:'.$keyId,$secret),$value['key_binding'])
        ||!is_int($value['started_at'])||$value['started_at']>$now||$value['started_at']<$now-3600
        ||!is_int($value['last_seen'])||!is_string($value['agent_binding'])
        ||($value['agent_binding']!==''&&!preg_match('/^[a-f0-9]{64}$/D',$value['agent_binding']))
        ||!is_string($value['nonce'])||!preg_match('/^[a-f0-9]{32}$/D',$value['nonce']))throw new CustomerPortalRefused('unavailable',401);
    return $value;
}

function mp_ie_request(string $body):array
{
    if(strlen($body)>4096)throw new CustomerPortalRefused('unavailable',400);
    try{$r=json_decode($body,true,8,JSON_THROW_ON_ERROR);}catch(Throwable){throw new CustomerPortalRefused('unavailable',400);}
    if(!is_array($r)||!suite_revocation_exact_keys($r,['phase','agent_uid','auth_token','proof'])
        ||!in_array($r['phase'],['preflight','verify'],true)||!is_string($r['agent_uid'])||!is_string($r['auth_token'])||!is_string($r['proof'])
        ||($r['agent_uid']!==''&&!preg_match('/^[0-9a-fA-F-]{36}$/D',$r['agent_uid']))
        ||($r['auth_token']!==''&&!preg_match('/^[a-f0-9]{64}$/D',$r['auth_token']))
        ||strlen($r['proof'])>1100||($r['phase']==='preflight'&&$r['proof']!==''))throw new CustomerPortalRefused('unavailable',400);
    return $r;
}

/** All reads share the current tenant/key/identity locks. Only the expected customer is queried. */
function mp_ie_check(PDO $pdo,int $keyId,array $request,int $now):array
{
    $config=mp_cp_config(cfg('customer_portal',[]));
    $delivery=id_delivery_config(cfg('installer_delivery'));
    if($delivery['mode']!=='immutable'||$delivery['require_authenticode']!==true)throw new CustomerPortalRefused('unavailable',401);
    $candidate=tenant_resolve_by('enrollment_key_id',$keyId,$pdo);
    $gate=mp_enroll_tenant_gate($candidate);
    if(!$gate['ok'])throw new CustomerPortalRefused('unavailable',401);
    $tenant=(int)$gate['tenant_id'];
    return tenant_scope($tenant,static fn()=>mp_active_tenant_write($pdo,$tenant,static function()use($pdo,$keyId,$request,$now,$config,$tenant):array{
        $q=tenant_query($pdo,'SELECT g.*,k.is_active,k.use_count,k.expires_at AS key_expires,t.slug AS provider_slug
            FROM customer_portal_enrollments g JOIN enrollment_keys k ON k.id=g.enrollment_key_id AND k.client_id=g.client_id
            JOIN tenants t ON t.id=g.tenant_id WHERE g.tenant_id=? AND g.enrollment_key_id=? FOR UPDATE',[$tenant,$keyId]);
        $g=$q->fetch(PDO::FETCH_ASSOC);
        if(!$g||$g['revoked_at']!==null||strtotime($g['expires_at'].' UTC')<=$now
            ||($g['key_expires']!==null&&strtotime($g['key_expires'].' UTC')<=$now)
            ||!in_array($g['issuer_role'],MP_CP_WRITE_ROLES,true))throw new CustomerPortalRefused('unavailable',401);
        $consumed=$g['consumed_at']!==null;
        if(($consumed&&($request['phase']!=='verify'||(int)$g['is_active']!==0||(int)$g['use_count']!==1))
            ||(!$consumed&&((int)$g['is_active']!==1||(int)$g['use_count']!==0)))throw new CustomerPortalRefused('unavailable',401);
        $scope=['provider_slug'=>$g['provider_slug'],'customer_id'=>$g['customer_id'],'identity_tenant_slug'=>$g['identity_tenant_slug'],
            'subject'=>$g['issuer_subject'],'session_version'=>$g['issuer_session_version'],'role'=>$g['issuer_role']];
        mp_cp_authorized($scope,null,$now);
        try{$bound=mp_cp_binding($pdo,$config,$scope,true);}finally{tenant_bind($tenant);}
        if($bound['tenant_id']!==$tenant||$bound['client_id']!==(int)$g['client_id'])throw new CustomerPortalRefused('unavailable',401);
        $proof=$request['phase']==='verify'?mp_ie_read_proof($request['proof'],$keyId,$config['secret'],$now):null;
        $empty=$request['agent_uid']===''&&$request['auth_token']==='';
        $agent=null;
        if(!$empty){
            // Agents use explicit authenticated ownership predicates, outside the scoped-table seam.
            $q=$pdo->prepare('SELECT id,agent_uid,last_seen_at FROM agents WHERE tenant_id=? AND client_id=? AND agent_uid=? AND auth_token_hash=? AND is_archived=0 FOR UPDATE');
            $q->execute([$tenant,$g['client_id'],$request['agent_uid'],hash('sha256',$request['auth_token'])]);$agent=$q->fetch(PDO::FETCH_ASSOC);
            if(!$agent||$request['agent_uid']===''||$request['auth_token']==='')throw new CustomerPortalRefused('existing_identity',409);
        }
        if($request['phase']==='preflight'){
            return ['contract'=>MP_IE_CONTEXT,'state'=>$empty?'fresh':'existing','proof'=>mp_ie_proof([
                'key_binding'=>hash_hmac('sha256','key:'.$keyId,$config['secret']),'started_at'=>$now,
                'agent_binding'=>$agent?hash_hmac('sha256','agent:'.$agent['agent_uid'],$config['secret']):'',
                'last_seen'=>$agent?(int)strtotime((string)$agent['last_seen_at'].' UTC'):0,'nonce'=>bin2hex(random_bytes(16))],$config['secret'])];
        }
        if($empty)return ['contract'=>MP_IE_CONTEXT,'state'=>'pending'];
        if($proof['agent_binding']!==''&&!hash_equals($proof['agent_binding'],hash_hmac('sha256','agent:'.$agent['agent_uid'],$config['secret'])))throw new CustomerPortalRefused('existing_identity',409);
        $seen=(int)strtotime((string)$agent['last_seen_at'].' UTC');
        $fresh=$seen>=$proof['started_at']&&$seen>$proof['last_seen']&&$seen<=$now&&$seen>=$now-150;
        $receipt=null;
        foreach(mp_enrollment_receipts($pdo,$tenant,(int)$g['client_id'],$keyId) as $row){if((int)$row['agent_id']===(int)$agent['id']){$receipt=$row;break;}}
        if($proof['agent_binding']===''){
            $enrolled=$receipt?(int)strtotime($receipt['enrolled_at'].' UTC'):0;
            $connected=$consumed&&$receipt&&$enrolled>=$proof['started_at']&&$fresh&&$seen>$enrolled;
            return ['contract'=>MP_IE_CONTEXT,'state'=>$connected?'connected_new':'pending'];
        }
        // A retained same-customer token may correctly skip Enroll. Do not invent a new grant receipt.
        if($consumed&&!$receipt)throw new CustomerPortalRefused('unavailable',401);
        return ['contract'=>MP_IE_CONTEXT,'state'=>$fresh?'connected_existing':'pending'];
    }));
}
