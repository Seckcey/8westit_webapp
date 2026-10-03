<?php
/** The real ledger/agent APIs with synthetic commercial and Gateway boundaries. */
$GLOBALS['CONFIG']['customer_security_orders']['enabled']=true;
file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
$originalTransport=$transport;$remote->activePlans=[];$remote->recoveryPlans=[];
$transport=static function(string $url,array $headers,int $timeout,int $max,string $method,string $body)use($originalTransport,$remote):array {
    $r=json_decode($body,true,16,JSON_THROW_ON_ERROR);$gateway=str_contains($url,'gateway.');
    $action=$gateway?basename($url):$r['action'];$now=gmdate('Y-m-d\TH:i:s\Z');
    if (!$gateway && $action==='resolve') {
        $remote->calls[]='coastmark:resolve';$receipt=$remote->receipts[$r['input']['request_key']]??null;
        $out=$receipt===null?['ok'=>true,'state'=>'not_accepted','fulfillment_authorized'=>false]
            :['ok'=>true,'state'=>'accepted','order'=>$receipt,'fulfillment_authorized'=>false];
    } elseif ($gateway && $action==='replan') {
        $response=$originalTransport(dirname($url).'/plan',$headers,$timeout,$max,$method,json_encode(['scope'=>$r['scope']]));
        $plan=json_decode($response['body'],true)['plan'];$ref=$r['receipt']['reference'];
        if(in_array($remote->stages[$ref]??'', ['unknown','company_creating','package_creating','needs_review'],true)) {
            return ['status'=>409,'body'=>'{}','error'=>''];
        }
        $plan['recovery']=['version'=>1,'order_reference'=>$ref,'receipt_sha256'=>$r['receipt']['receipt_sha256'],
            'original_plan_reference'=>$r['plan_reference'],'previous_plan_reference'=>$remote->activePlans[$ref]??$r['plan_reference']];
        $plan['hash']=mp_cso_digest($plan);$remote->recoveryPlans[$plan['reference']]=$plan;
        $remote->calls[]='gateway:replan';$out=['plan'=>$plan];
    } elseif ($gateway && in_array($action,['authorize-existing','activation-status'],true)) {
        $remote->calls[]='gateway:'.$action;$plan=$remote->recoveryPlans[$r['plan_reference']];$ref=$r['receipt']['reference'];
        $active=$remote->activePlans[$ref]??$plan['recovery']['original_plan_reference'];
        if ($action==='authorize-existing') {
            if ($plan['expires_at']<=$now || !in_array($active,[$plan['reference'],$plan['recovery']['previous_plan_reference']],true)) {
                return ['status'=>409,'body'=>'{}','error'=>''];
            }
            $remote->activePlans[$ref]=$active=$plan['reference'];
        }
        $stage=$remote->stages[$ref]??'approved';
        $operation=['reference'=>$ref,'stage'=>$stage,'created_at'=>$now,'updated_at'=>$now];
        if(in_array($stage,['company_ready','ready'],true))$operation['company_ref']='cmp_'.str_repeat('a',32);
        if($stage==='ready')$operation+=['package_ref'=>'pkg_'.str_repeat('b',32),'package_facts_hash'=>str_repeat('c',64)];
        $out=$action==='authorize-existing'?['operation'=>$operation]:[
            'state'=>$active===$plan['reference']?'active':($active===$plan['recovery']['previous_plan_reference']?'not_activated':'superseded'),
            'operation'=>$active===$plan['reference']?$operation:null];
    } else {
        $response=$originalTransport($url,$headers,$timeout,$max,$method,$body);
        if (!$gateway && $action==='status') {
            $out=json_decode($response['body'],true);$q=$out['order']['quote'];
            $out['fulfillment_authorized']=$q['expires_at']>$now && $q['scope']===$r['scope'];
            $response['body']=json_encode($out);
        }
        return $response;
    }
    return ['status'=>200,'body'=>json_encode($out,JSON_THROW_ON_ERROR),'error'=>''];
};
function recovery_review(array $device,?callable $useTransport=null):array {
    global $p,$s,$transport;
    return mp_cso_review($p,$s,['request_key'=>bin2hex(random_bytes(16)),'device_reference'=>$device['reference']],$useTransport??$transport);
}
function recovery_approve(array $review,?callable $useTransport=null):array {
    global $p,$s,$transport;
    return mp_cso_accept($p,$s,['reference'=>$review['reference'],'approval_fingerprint'=>$review['approval_fingerprint']],$useTransport??$transport);
}
function recovery_calls(string $name):int { global $remote;return count(array_filter($remote->calls,fn($v)=>$v===$name)); }

// The prior suite naturally expired this original approval and refused its
// offline queued job through the actual authenticated polling endpoint.
$original=mp_cso_get($p,$s,$expiredApproval['reference']);$immutable=$original;
$commercialCalls=recovery_calls('coastmark:accept');$commercialCount=count($remote->receipts);
$s['session_version']='1.2';order_feed(true,'1.2');
check(denied(fn()=>mp_cso_continue($p,$s,$original['reference'],$transport)), 'new session never inherits expired execution consent');
$recovery=recovery_review($expiredDevice);
check($recovery['existing_order'] && $recovery['can_approve'] && $recovery['offer']===mp_cso_stored_quote($original)['offer'],
    'new session reviews fresh setup with the original commercial terms');
check(recovery_calls('coastmark:accept')===$commercialCalls && count($remote->receipts)===$commercialCount,
    'reviewing existing setup creates no second commercial acceptance');
$before=recovery_calls('gateway:fulfill');
check(denied(fn()=>mp_cso_fulfill($p,$s,$recovery['reference'],$transport)) && recovery_calls('gateway:fulfill')===$before,
    'unconfirmed recovery review grants no execution');
$renewed=recovery_approve($recovery);
check($renewed['state']==='accepted' && $renewed['can_install'],'fresh explicit setup consent resumes the same ready provider order');
$old=mp_cso_get($p,$s,$original['reference']);$new=mp_cso_get($p,$s,$recovery['reference']);
foreach(['commercial_reference','commercial_receipt_hash','accepted_at','quote_json','plan_json','expires_at','issuer_session_version'] as $key) {
    check($old[$key]===$immutable[$key],'original '.$key.' remains immutable through renewal');
}
check((int)$old['superseded_by_id']===(int)$new['id'] && (int)$new['commercial_root_id']===(int)$old['id']
    && $new['commercial_reference']===$old['commercial_reference'] && $new['quote_json']===$old['quote_json'],
    'one commercial receipt has an explicit predecessor and successor');
check(denied(fn()=>$p->prepare('UPDATE customer_security_orders SET superseded_by_id=NULL WHERE id=?')->execute([$old['id']]))
    && denied(fn()=>$p->prepare('UPDATE customer_security_orders SET predecessor_id=NULL WHERE id=?')->execute([$new['id']])),
    'database prevents clearing supersession or changing recovery lineage');
$oldPayload=json_decode($expiredJob['payload'],true);
$result=order_api('bd_install.php',order_agent_token($expiredDevice['id']),['job_id'=>(int)$expiredJob['id'],'action'=>'link','ticket'=>$oldPayload['ticket']]);
check(($result['ok']??null)===false && !isset($result['installation_link']),'actual old installer ticket stays fenced after fresh consent');
$installation=mp_csi_install($p,$s,['reference'=>$recovery['reference'],'approval_fingerprint'=>$recovery['approval_fingerprint']],$transport);
check($installation['installation']['state']==='queued' && (int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id='.$expiredDevice['id'])->fetchColumn()===2,
    'fresh separate installation click mints one successor job after safe refusal');
check(recovery_calls('coastmark:accept')===$commercialCalls && count($remote->receipts)===$commercialCount,
    'renewal and successor installer preserve exactly one commercial order');

// Two independent reviewed plans must compete for the same predecessor. Only
// the confirmed winner may change Gateway authority or mint an installer.
$left=recovery_review($apiDevice);$right=recovery_review($apiDevice);
$results=order_race($apiDevice,['reference'=>$left['reference'],'approval_fingerprint'=>$left['approval_fingerprint']],'renew',
    ['reference'=>$right['reference'],'approval_fingerprint'=>$right['approval_fingerprint']]);
check(count(array_filter($results,fn($r)=>$r['ok']&&$r['state']==='accepted'))===1
    && count(array_filter($results,fn($r)=>!$r['ok']&&$r['reason']==='approval_changed'))===1,
    'two real PHP contenders confirm exactly one successor to the same predecessor');

// A private-link response can cross a consent change in flight. Supersede the
// claimed request after its remote read, before the final locked delivery.
$s['session_version']='1.1';order_feed();[$linkDevice,$linkApproval]=order_ready_fixture();
mp_csi_install($p,$s,$linkApproval,$transport);
$linkJob=$p->query('SELECT * FROM jobs WHERE agent_id='.$linkDevice['id'])->fetch(PDO::FETCH_ASSOC);
$linkInstall=mp_csi_for_job($p,$linkDevice['id'],(int)$linkJob['id']);
mp_active_tenant_write($p,1,static function()use($p,$linkInstall,$linkJob,$transport):void {
    if(!mp_csi_claim($p,$linkInstall,$linkJob,$transport))throw new RuntimeException('Recovery link claim');
    $p->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$linkJob['id']]);
});
$linkPayload=json_decode($linkJob['payload'],true);
$crossing=static function(...$args)use($transport,$linkDevice):array {
    $response=$transport(...$args);
    if(str_ends_with($args[0],'/installation-link')) {
        $GLOBALS['s']['session_version']='1.2';order_feed(true,'1.2');recovery_approve(recovery_review($linkDevice));
    }
    return $response;
};
check(denied(fn()=>mp_csi_link($p,$linkInstall,['job_id'=>(int)$linkJob['id'],'action'=>'link','ticket'=>$linkPayload['ticket']],$crossing)),
    'fresh consent during the private provider read blocks old URL delivery');
$linkInstall=mp_csi_for_job($p,$linkDevice['id'],(int)$linkJob['id']);
$linkJob=$p->query('SELECT * FROM jobs WHERE agent_id='.$linkDevice['id'])->fetch(PDO::FETCH_ASSOC);
check($linkInstall['state']==='refused' && $linkInstall['link_delivered_at']===null && $linkJob['status']==='error' && (int)$linkJob['exit_code']===1,
    'safe supersession terminalizes claimed work without deleting its ticket or history');
check(denied(fn()=>recovery_review($raceDevice)), 'consumed link and uncertain installer cannot be renewed');

// Simulate activation committing at Gateway while its response is lost. A
// current owner reads activation-status; no authorization or creation is replayed.
$lost=recovery_review($revokedDevice);
$lostTransport=static function(...$args)use($transport):array {
    $response=$transport(...$args);
    return str_ends_with($args[0],'/authorize-existing')?['status'=>0,'body'=>'','error'=>'timeout']:$response;
};
check(denied(fn()=>recovery_approve($lost,$lostTransport)), 'lost activation response remains unresolved locally');
$before=recovery_calls('gateway:authorize-existing');
$reconciled=mp_cso_recovery_resolve($p,$s,mp_cso_get($p,$s,$lost['reference']),$transport);
check($reconciled['state']==='accepted' && recovery_calls('gateway:authorize-existing')===$before,
    'lost committed activation is resolved read-only without repeating authorization');

// Lost request before Gateway received it is distinguishable only after the
// exact consent expires. Preserve that generation and permit another fresh one.
$remote->expires=gmdate('Y-m-d\TH:i:s\Z',time()+3);$pending=recovery_review($linkDevice);unset($remote->expires);
$notSent=static function(...$args)use($transport):array {
    return str_ends_with($args[0],'/authorize-existing')?['status'=>0,'body'=>'','error'=>'timeout']:$transport(...$args);
};
check(denied(fn()=>recovery_approve($pending,$notSent)), 'unconfirmed Gateway activation retains accepting generation');
$wait=max(0,strtotime($pending['expires_at'])-time()+1);sleep($wait);
$pendingRow=mp_cso_recovery_resolve($p,$s,mp_cso_get($p,$s,$pending['reference']),$transport);
check($pendingRow['state']==='needs_review' && $pendingRow['error_code']==='execution_consent_expired',
    'expired unactivated generation is resolved definitively without stale activation');
$next=recovery_review($linkDevice);recovery_approve($next);
check(mp_cso_get($p,$s,$next['reference'])['commercial_reference']===$pendingRow['commercial_reference'],
    'next explicit consent after expired pending activation still uses one original order');

// A lost original commercial response is read by original quote request key
// under the actual current actor. No commercial accept retry is needed.
order_feed(true,'1.2');$newDevice=order_device();$originalReview=recovery_review($newDevice);
$lostCommercial=static function(...$args)use($transport):array {
    $response=$transport(...$args);$request=json_decode($args[5],true);
    return ($request['action']??null)==='accept'?['status'=>0,'body'=>'','error'=>'timeout']:$response;
};
check(denied(fn()=>recovery_approve($originalReview,$lostCommercial)), 'lost original commercial response retains accepting intent');
$commercialCalls=recovery_calls('coastmark:accept');$s['subject']='t10u13';$s['role']='client_admin';order_feed(true,'1.2','t10u13');
$resolved=recovery_review($newDevice);recovery_approve($resolved);
check(recovery_calls('coastmark:resolve')===1 && recovery_calls('coastmark:accept')===$commercialCalls,
    'fresh actual administrator resolves original receipt read-only and approves setup without repurchase');
order_feed(false);$before=count($remote->calls);
check(denied(fn()=>recovery_review($newDevice)) && count($remote->calls)===$before,
    'revoked current owner cannot read remote recovery evidence');
order_feed(true,'1.2','t10u13');
