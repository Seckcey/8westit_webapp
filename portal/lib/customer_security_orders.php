<?php
/** Customer commercial intent and provider progression; installation has its own ledger. */
declare(strict_types=1);
require_once __DIR__.'/customer_security_order_contract.php';
require_once __DIR__.'/customer_device_operations.php';
require_once __DIR__.'/bitdefender_deploy.php';

function mp_cso_customer_scope(array $row): array
{
    return ['provider_slug'=>'8west','customer_id'=>$row['customer_id'],'identity_tenant_slug'=>mp_ca_receipt_identity($row),
        'subject'=>$row['issuer_subject'],'session_version'=>$row['issuer_session_version'],'role'=>$row['issuer_role']]+mp_ca_receipt_scope($row);
}

function mp_cso_order_scope(array $row): array
{
    return ['tenant_key'=>'8west','customer_id'=>$row['customer_id'],'identity_tenant_slug'=>mp_ca_receipt_identity($row),
        'subject'=>$row['issuer_subject'],'session_version'=>$row['issuer_session_version'],'role'=>$row['issuer_role'],
        'agent_id'=>(int)$row['agent_id'],'device_identity_sha256'=>$row['device_identity_sha256']];
}

function mp_cso_get(PDO $pdo,array $scope,string $reference,bool $lock=false): array
{
    if (!mp_cso_hex($reference,32)) mp_cso_fail('invalid_request',400);
    $row=tenant_query($pdo,'SELECT * FROM customer_security_orders WHERE tenant_id=? AND client_id=? AND customer_id=? AND reference=?'.($lock?' FOR UPDATE':''),
        [$scope['tenant_id'],$scope['client_id'],$scope['customer_id'],$reference])->fetch(PDO::FETCH_ASSOC);
    if (!$row) mp_cso_fail('order_unavailable',404);
    return $row;
}

function mp_cso_same_actor(array $row,array $scope): bool
{
    return ($scope['provider_slug']??'')==='8west' && $row['customer_id']===$scope['customer_id']
        && mp_ca_receipt_identity($row)===$scope['identity_tenant_slug'] && $row['issuer_subject']===$scope['subject']
        && $row['issuer_session_version']===$scope['session_version'] && $row['issuer_role']===$scope['role'] && mp_ca_same_receipt($row,$scope);
}

/** Tenant and device locks are held. No provider mutation occurs in this transaction. */
function mp_cso_authority(PDO $pdo,array $row,array $agent,int $now,bool $requireUnexpired=true,bool $requireOnline=true): void
{
    mp_cso_config();
    if (!$pdo->inTransaction() || !in_array($row['issuer_role'],MP_CP_WRITE_ROLES,true)
        || !empty($row['superseded_by_id'])
        || ($requireUnexpired && $row['expires_at']<=gmdate('Y-m-d H:i:s',$now))
        || (int)$row['tenant_id']!==(int)$agent['tenant_id'] || (int)$row['agent_id']!==(int)$agent['id']
        || (int)$row['client_id']!==(int)$agent['client_id'] || !empty($agent['is_archived']) || !empty($agent['isolated'])
        || !hash_equals($row['device_identity_sha256'],hash('sha256',strtolower((string)$agent['agent_uid'])))
        || !mp_agent_job_decision($agent,'bitdefender_install')['ok']) mp_cso_fail('order_authorization_changed');
    if ($requireOnline && (strtotime((string)$agent['last_seen_at'].' UTC')<$now-300 || strtotime((string)$agent['last_seen_at'].' UTC')>$now+60)) {
        mp_cso_fail('device_offline');
    }
    $scope=mp_cso_customer_scope($row); mp_cp_authorized($scope,null,$now);
    try { $bound=mp_cp_binding($pdo,mp_cp_config(cfg('customer_portal',[])),$scope,true); }
    finally { tenant_bind((int)$row['tenant_id']); }
    if ($bound['tenant_id']!==(int)$row['tenant_id'] || $bound['client_id']!==(int)$row['client_id']) mp_cso_fail('customer_unavailable');
    require_once __DIR__.'/self_healing.php';
    $windows=tenant_query($pdo,'SELECT * FROM maintenance_windows WHERE tenant_id=? AND is_enabled=1 FOR UPDATE',[tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
    $matching=array_values(array_filter($windows,static fn(array $w):bool=>self_healing_v2_scope_matches($w,$agent)));
    try { $maintenance=self_healing_v2_matching_windows_active($matching,$now); }
    catch (UnexpectedValueException) { mp_cso_fail('maintenance_unavailable'); }
    if ($maintenance) mp_cso_fail('maintenance_active');
    if (westy_queue_active($pdo)) mp_cso_fail('support_busy');
    if (tenant_query($pdo,"SELECT id FROM westy_diag_sessions WHERE tenant_id=? AND agent_id=? AND status IN ('active','awaiting_approval') LIMIT 1 FOR UPDATE",
        [tenant_require(),$agent['id']])->fetchColumn()!==false) mp_cso_fail('support_busy');
    $work=tenant_query($pdo,"SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND agent_id=?
        AND (remote_state IN ('unclaimed','working','human_owned','needs_human') OR pending_payload IS NOT NULL) FOR UPDATE",[tenant_require(),$agent['id']]);
    foreach($work->fetchAll(PDO::FETCH_ASSOC) as $workflow) if (!mp_co_workflow_retired($pdo,$workflow)) mp_cso_fail('support_busy');
}

function mp_cso_current(PDO $pdo,array $scope,string $reference,bool $unexpired=true,bool $online=true): array
{
    return mp_active_tenant_write($pdo,(int)$scope['tenant_id'],static function()use($pdo,$scope,$reference,$unexpired,$online):array {
        $row=mp_cso_get($pdo,$scope,$reference,true);
        if (!mp_cso_same_actor($row,$scope)) mp_cso_fail('order_authorization_changed');
        $q=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? FOR UPDATE'); $q->execute([$scope['tenant_id'],$row['agent_id']]);
        $agent=$q->fetch(PDO::FETCH_ASSOC); if (!$agent) mp_cso_fail('device_unavailable');
        mp_cso_authority($pdo,$row,$agent,time(),$unexpired,$online);
        return $row;
    });
}

function mp_cso_stored_quote(array $row): array
{
    $plan=json_decode((string)$row['plan_json'],true,16,JSON_THROW_ON_ERROR);
    $quote=json_decode((string)$row['quote_json'],true,16,JSON_THROW_ON_ERROR);
    if (!is_array($plan) || !is_array($quote) || !mp_cso_hex($row['plan_hash'])) mp_cso_fail();
    if (!empty($row['commercial_root_id'])) {
        $scope=mp_cso_order_scope($row);
        foreach (['subject','session_version','role'] as $key) $scope[$key]=$quote['scope'][$key]??null;
        return mp_cso_quote($quote,$scope,$quote['fulfillment_spec_sha256']??'',mp_cso_time($quote['created_at']),mp_cso_time($quote['expires_at']));
    }
    return mp_cso_quote($quote,mp_cso_order_scope($row),$row['plan_hash'],mp_cso_time($plan['observed_at']),mp_cso_time($plan['expires_at']));
}

function mp_cso_approval(array $row,array $quote): string
{
    $approval=['context'=>'customer-security-order-approval-v1','reference'=>$row['reference'],
        'scope'=>mp_cso_order_scope($row),'quote_hash'=>$quote['quote_hash'],'plan_hash'=>$row['plan_hash'],'expires_at'=>$row['expires_at']];
    if(mp_ca_saved_access($row)!==null)$approval['customer_access']=mp_ca_saved_access($row);
    return mp_cso_digest($approval);
}

function mp_cso_projection(array $row,array $scope,int $now): array
{
    $quote=$row['quote_json']===null?null:mp_cso_stored_quote($row);
    $expired=$row['expires_at']<=gmdate('Y-m-d H:i:s',$now);
    $current=empty($row['superseded_by_id']);
    $canApprove=$current && $row['state']==='review' && !$expired && mp_cso_same_actor($row,$scope);
    $canInstall=$current && $row['state']==='accepted' && $row['gateway_stage']==='ready' && !$expired && mp_cso_same_actor($row,$scope);
    return ['reference'=>$row['reference'],'state'=>$row['state'],'expired'=>$expired,
        'device_reference'=>$row['agent_id'].':'.hash_hmac('sha256','device:'.$row['tenant_id'].':'.$row['customer_id'].':'.$row['agent_id'],mp_cp_config(cfg('customer_portal',[]))['secret']),
        'offer'=>$quote['offer']??null,'gateway_stage'=>$row['gateway_stage'],
        'created_at'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($row['created_at'].' UTC')),
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($row['expires_at'].' UTC')),
        'can_approve'=>$canApprove,'can_install'=>$canInstall,'approval_fingerprint'=>($canApprove||$canInstall)?$row['approval_fingerprint']:null,
        'can_continue'=>$current && (!$expired || $row['state']==='accepting') && mp_cso_same_actor($row,$scope) && in_array($row['state'],['accepting','accepted'],true)
            && !in_array($row['gateway_stage'],['ready','unknown','rejected','needs_review'],true),
        'can_refresh'=>$current && $row['state']==='accepted' && mp_cso_same_actor($row,$scope),
        'existing_order'=>!empty($row['commercial_root_id']), 'superseded'=>!$current,
        'can_review_setup'=>false,
        'error_code'=>$row['error_code']];
}

function mp_cso_order_view(PDO $pdo,array $row,array $scope,int $now): array
{
    $view=mp_cso_projection($row,$scope,$now);
    $installation=tenant_query($pdo,'SELECT state,outcome,reboot_pending,created_at,updated_at,result_at,link_delivered_at,
        provider_observed_at,protection_state,mdr_state FROM customer_security_installations WHERE tenant_id=? AND order_id=?',
        [$scope['tenant_id'],$row['id']])->fetch(PDO::FETCH_ASSOC);
    $view['installation']=null;
    if ($installation) {
        $view['can_install']=false;$view['approval_fingerprint']=null;
        $view['installation']=['state'=>$installation['state'],'outcome'=>$installation['outcome'],'reboot_pending'=>(bool)$installation['reboot_pending'],
            'updated_at'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($installation['updated_at'].' UTC')),
            'protection'=>$installation['protection_state'],'mdr'=>$installation['mdr_state'],
            'observed_at'=>$installation['provider_observed_at']===null?null:gmdate('Y-m-d\TH:i:s\Z',strtotime($installation['provider_observed_at'].' UTC'))];
        if ($installation['provider_observed_at']===null || strtotime($installation['provider_observed_at'].' UTC')<$now-900) {
            $view['installation']['protection']='unknown';$view['installation']['mdr']='unknown';
        }
    }
    $view['can_review_setup']=empty($row['superseded_by_id']) && in_array($scope['role'],MP_CP_WRITE_ROLES,true)
        && in_array($row['state'],['accepted','accepting','needs_review'],true)
        && ($row['state']!=='needs_review' || !empty($row['commercial_root_id']))
        && !in_array($row['gateway_stage'],['unknown','needs_review','company_creating','package_creating'],true)
        && ($view['expired'] || !mp_cso_same_actor($row,$scope) || $row['state']==='needs_review' || ($installation['state']??null)==='refused')
        && (!$installation || ($installation['link_delivered_at']===null && $installation['result_at']===null && in_array($installation['state'],['queued','claimed','refused'],true)));
    if (!empty($row['predecessor_id']) && $row['state']==='review') {
        $successor=tenant_query($pdo,'SELECT superseded_by_id FROM customer_security_orders WHERE tenant_id=? AND id=?',[$scope['tenant_id'],$row['predecessor_id']])->fetch(PDO::FETCH_ASSOC);
        if (!$successor || $successor['superseded_by_id']!==null) {$view['can_approve']=false;$view['approval_fingerprint']=null;}
    }
    return $view;
}

/** Historical customer-visible receipt. No remote request or new execution. */
function mp_cso_list(PDO $pdo,array $scope,string $reference): array
{
    mp_cso_config();
    $agent=mp_co_agent($pdo,$scope,$reference,mp_cp_config(cfg('customer_portal',[]))['secret'],false);
    $rows=tenant_query($pdo,'SELECT o.* FROM customer_security_orders o JOIN agents a ON a.id=o.agent_id AND a.tenant_id=o.tenant_id
        AND a.client_id=o.client_id AND a.is_archived=0 WHERE o.tenant_id=? AND o.client_id=? AND o.customer_id=?
        AND o.agent_id=? AND o.device_identity_sha256=SHA2(LOWER(a.agent_uid),256) ORDER BY o.id DESC LIMIT 50',
        [$scope['tenant_id'],$scope['client_id'],$scope['customer_id'],$agent['id']])->fetchAll(PDO::FETCH_ASSOC);
    return ['items'=>array_map(static fn(array $row):array=>mp_cso_order_view($pdo,$row,$scope,time()),$rows)];
}

function mp_cso_continue(PDO $pdo,array $scope,string $reference,?callable $transport=null): array
{
    $row=mp_cso_current($pdo,$scope,$reference,false,false);
    if ($row['state']==='accepting') return mp_cso_accept($pdo,$scope,['reference'=>$reference,'approval_fingerprint'=>$row['approval_fingerprint']],$transport);
    return mp_cso_fulfill($pdo,$scope,$reference,$transport);
}

function mp_cso_review(PDO $pdo,array $scope,array $input,?callable $transport=null): array
{
    $config=mp_cso_config();
    if (!suite_revocation_exact_keys($input,['request_key','device_reference']) || !mp_cso_hex($input['request_key'],32)
        || !is_string($input['device_reference'])) mp_cso_fail('invalid_request',400);
    $existing=mp_cso_recovery_review($pdo,$scope,$input,$transport);
    if ($existing!==null) return $existing;
    $row=mp_active_tenant_write($pdo,(int)$scope['tenant_id'],static function()use($pdo,$scope,$input):array {
        $agent=mp_co_agent($pdo,$scope,$input['device_reference'],mp_cp_config(cfg('customer_portal',[]))['secret']);
        $remoteScope=mp_cso_scope($scope,$agent); $now=time();
        $row=['tenant_id'=>$scope['tenant_id'],'client_id'=>$scope['client_id'],'agent_id'=>$agent['id'],'customer_id'=>$scope['customer_id'],
            'identity_tenant_slug'=>mp_ca_receipt_identity_for_scope($scope),'issuer_subject'=>$scope['subject'],'issuer_session_version'=>$scope['session_version'],
            'issuer_role'=>$scope['role'],'device_identity_sha256'=>$remoteScope['device_identity_sha256'],'reference'=>bin2hex(random_bytes(16)),
            'request_hash'=>hash('sha256',$scope['subject'].':'.$input['request_key']),
            'created_at'=>gmdate('Y-m-d H:i:s',$now),'expires_at'=>gmdate('Y-m-d H:i:s',$now+600)];
        $row['customer_access_json']=mp_ca_receipt_json($scope);
        mp_cso_authority($pdo,$row,$agent,$now);
        $prior=tenant_query($pdo,'SELECT * FROM customer_security_orders WHERE tenant_id=? AND client_id=? AND request_hash=? FOR UPDATE',
            [$scope['tenant_id'],$scope['client_id'],$row['request_hash']])->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            if (!mp_cso_same_actor($prior,$scope) || (int)$prior['agent_id']!==(int)$agent['id'] || $prior['device_identity_sha256']!==$remoteScope['device_identity_sha256']) mp_cso_fail('order_authorization_changed');
            return $prior;
        }
        if ((int)tenant_query($pdo,'SELECT COUNT(*) FROM customer_security_orders WHERE tenant_id=? AND client_id=? AND created_at>=?',
            [$scope['tenant_id'],$scope['client_id'],gmdate('Y-m-d H:i:s',$now-3600)])->fetchColumn()>=20) mp_cso_fail('rate_limited',429);
        $values=$row;unset($values['customer_access_json']);
        tenant_query($pdo,"INSERT INTO customer_security_orders (tenant_id,client_id,agent_id,customer_id,identity_tenant_slug,issuer_subject,issuer_session_version,issuer_role,
            device_identity_sha256,reference,request_hash,created_at,expires_at,state) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'planning')",array_values($values));
        mp_ca_bind_receipt($pdo,'customer_security_orders',(int)$pdo->lastInsertId(),$scope);
        return mp_cso_get($pdo,$scope,$row['reference'],true);
    });
    if ($row['state']!=='planning') return mp_cso_projection($row,$scope,time());
    $row=mp_cso_current($pdo,$scope,$row['reference']); $remoteScope=mp_cso_order_scope($row);
    if ($row['plan_reference']===null) {
        $plan=mp_cso_plan(mp_cso_request($config,'gateway','plan',$remoteScope,[],$transport),$remoteScope,time());
        mp_cso_current($pdo,$scope,$row['reference']);
        // A concurrent reader may have saved its plan first. Both callers then
        // use that same frozen plan and Coastmark idempotency key.
        tenant_query($pdo,"UPDATE customer_security_orders SET plan_reference=?,plan_hash=?,plan_json=? WHERE tenant_id=? AND id=? AND plan_reference IS NULL AND state='planning'",
            [$plan['reference'],$plan['hash'],json_encode($plan,JSON_THROW_ON_ERROR),$scope['tenant_id'],$row['id']]);
        $row=mp_cso_current($pdo,$scope,$row['reference']);
    }
    $response=mp_cso_request($config,'coastmark','quote',$remoteScope,['request_key'=>$row['reference'],'offer_code'=>MP_CSO_OFFER,'fulfillment_spec_sha256'=>$row['plan_hash']],$transport);
    if (($response['ok']??false)===true && in_array($response['state']??'',['billing_setup_required','order_already_exists'],true)) {
        tenant_query($pdo,"UPDATE customer_security_orders SET state='needs_review',error_code=? WHERE tenant_id=? AND id=? AND state='planning'",[$response['state'],$scope['tenant_id'],$row['id']]);
        return mp_cso_projection(mp_cso_get($pdo,$scope,$row['reference']),$scope,time());
    }
    if (!suite_revocation_exact_keys($response,['ok','state','quote','fulfillment_authorized']) || $response['ok']!==true
        || $response['state']!=='review_required' || $response['fulfillment_authorized']!==false || !is_array($response['quote'])) mp_cso_fail();
    $plan=json_decode($row['plan_json'],true,16,JSON_THROW_ON_ERROR);
    $quote=mp_cso_quote($response['quote'],$remoteScope,$row['plan_hash'],mp_cso_time($plan['observed_at']),mp_cso_time($plan['expires_at']));
    return mp_active_tenant_write($pdo,(int)$scope['tenant_id'],static function()use($pdo,$scope,$row,$quote,$plan):array {
        $current=mp_cso_current($pdo,$scope,$row['reference']);
        $expires=min(strtotime($current['expires_at'].' UTC'),mp_cso_time($quote['expires_at']),mp_cso_time($plan['expires_at']));
        if ($expires<=time()) mp_cso_fail('approval_expired');
        $current['expires_at']=gmdate('Y-m-d H:i:s',$expires);
        $fingerprint=mp_cso_approval($current,$quote);
        tenant_query($pdo,"UPDATE customer_security_orders SET state='review',quote_json=?,approval_fingerprint=?,expires_at=? WHERE tenant_id=? AND id=? AND state='planning'",
            [json_encode($quote,JSON_THROW_ON_ERROR),$fingerprint,$current['expires_at'],$scope['tenant_id'],$row['id']]);
        return mp_cso_projection(mp_cso_get($pdo,$scope,$row['reference']),$scope,time());
    });
}

/** Recovering an uncertain acceptance reuses its original exact key and quote. */
function mp_cso_accept(PDO $pdo,array $scope,array $input,?callable $transport=null): array
{
    if (!suite_revocation_exact_keys($input,['reference','approval_fingerprint']) || !mp_cso_hex($input['reference'],32)
        || !mp_cso_hex($input['approval_fingerprint'])) mp_cso_fail('invalid_request',400);
    $candidate=mp_cso_get($pdo,$scope,$input['reference']);
    if (!empty($candidate['commercial_root_id'])) return mp_cso_recovery_accept($pdo,$scope,$input,$transport);
    $config=mp_cso_config();
    $row=mp_active_tenant_write($pdo,(int)$scope['tenant_id'],static function()use($pdo,$scope,$input):array {
        $r=mp_cso_current($pdo,$scope,$input['reference'],false,false); $q=mp_cso_stored_quote($r);
        if (!is_string($r['approval_fingerprint']) || !hash_equals($r['approval_fingerprint'],$input['approval_fingerprint'])
            || !hash_equals($r['approval_fingerprint'],mp_cso_approval($r,$q))) mp_cso_fail('approval_changed');
        if (!in_array($r['state'],['review','accepting','accepted'],true)) mp_cso_fail('order_unavailable');
        if ($r['state']==='review') {
            $r=mp_cso_current($pdo,$scope,$input['reference']);
            tenant_query($pdo,"UPDATE customer_security_orders SET state='accepting' WHERE tenant_id=? AND id=? AND state='review'",[$scope['tenant_id'],$r['id']]);
            mp_cp_audit($pdo,$scope,'security_order_approved',$r['reference']);
            $r['state']='accepting';
        }
        return $r;
    });
    if ($row['state']==='accepted') return mp_cso_projection($row,$scope,time());
    $quote=mp_cso_stored_quote($row);
    $response=mp_cso_request($config,'coastmark','accept',mp_cso_order_scope($row),
        ['request_key'=>$row['reference'],'reference'=>$quote['reference'],'quote_hash'=>$quote['quote_hash']],$transport);
    $receipt=mp_cso_receipt($response,$quote);
    // Persist the authoritative commercial response before another authority
    // read can refuse a disconnected/revoked caller. This grants no execution.
    tenant_query($pdo,"UPDATE customer_security_orders SET state='accepted',commercial_reference=?,commercial_receipt_hash=?,accepted_at=?
        WHERE tenant_id=? AND id=? AND state='accepting' AND commercial_reference IS NULL",
        [$receipt['reference'],$receipt['receipt_sha256'],gmdate('Y-m-d H:i:s',mp_cso_time($receipt['accepted_at'])),$scope['tenant_id'],$row['id']]);
    $current=mp_cso_current($pdo,$scope,$row['reference'],false,false);
    if ($current['commercial_reference']!==$receipt['reference'] || $current['commercial_receipt_hash']!==$receipt['receipt_sha256']) mp_cso_fail();
    return mp_cso_projection($current,$scope,time());
}

function mp_cso_commercial_receipt(array $config,array $row,?callable $transport=null): array
{
    if ($row['state']!=='accepted' || !mp_cso_hex($row['commercial_reference'],32)) mp_cso_fail('order_unavailable');
    $response=mp_cso_request($config,'coastmark','status',mp_cso_order_scope($row),['reference'=>$row['commercial_reference']],$transport);
    $receipt=mp_cso_receipt($response,mp_cso_stored_quote($row),$row['commercial_reference']);
    if (($response['fulfillment_authorized']!==true && empty($row['commercial_root_id'])) || !hash_equals($row['commercial_receipt_hash'],$receipt['receipt_sha256'])) mp_cso_fail('approval_expired');
    return $receipt;
}

function mp_cso_gateway_clock(string $value): string
{
    if (mp_cso_observation($value)===null) mp_cso_fail();
    $fraction=strlen($value)>20?substr($value,20,-1):'';
    return substr($value,0,19).'.'.str_pad($fraction,9,'0').'Z';
}

function mp_cso_fulfill(PDO $pdo,array $scope,string $reference,?callable $transport=null): array
{
    $config=mp_cso_config(); $row=mp_cso_current($pdo,$scope,$reference);
    if (in_array($row['gateway_stage'],['ready','unknown','rejected','needs_review'],true)) return mp_cso_projection($row,$scope,time());
    $receipt=mp_cso_commercial_receipt($config,$row,$transport);
    $row=mp_cso_current($pdo,$scope,$reference);
    $operation=mp_cso_operation(mp_cso_request($config,'gateway','fulfill',mp_cso_order_scope($row),
        ['plan_reference'=>$row['plan_reference'],'receipt'=>$receipt],$transport),$row['commercial_reference']);
    $clock=mp_cso_gateway_clock($operation['updated_at']);
    // A late earlier response cannot replace a later durable Gateway stage.
    tenant_query($pdo,'UPDATE customer_security_orders SET gateway_stage=?,gateway_json=?,gateway_clock=?
        WHERE tenant_id=? AND id=? AND (gateway_clock IS NULL OR gateway_clock<?)',
        [$operation['stage'],json_encode($operation,JSON_THROW_ON_ERROR),$clock,$scope['tenant_id'],$row['id'],$clock]);
    return mp_cso_projection(mp_cso_current($pdo,$scope,$reference),$scope,time());
}

/** Reconcile an uncertain/expired provider response with status only. This never
 * calls fulfill and never extends the reviewed ten-minute authority. */
function mp_cso_refresh(PDO $pdo,array $scope,string $reference,?callable $transport=null): array
{
    $config=mp_cso_config();$row=mp_cso_current($pdo,$scope,$reference,false,false);
    if ($row['state']!=='accepted') mp_cso_fail('order_unavailable');
    $response=mp_cso_request($config,'coastmark','status',mp_cso_order_scope($row),['reference'=>$row['commercial_reference']],$transport);
    $receipt=mp_cso_receipt($response,mp_cso_stored_quote($row),$row['commercial_reference']);
    if (!hash_equals($row['commercial_receipt_hash'],$receipt['receipt_sha256'])) mp_cso_fail();
    mp_cso_current($pdo,$scope,$reference,false,false);
    $operation=mp_cso_operation(mp_cso_request($config,'gateway','status',mp_cso_order_scope($row),
        ['plan_reference'=>$row['plan_reference'],'receipt'=>$receipt],$transport),$row['commercial_reference']);
    $clock=mp_cso_gateway_clock($operation['updated_at']);
    tenant_query($pdo,'UPDATE customer_security_orders SET gateway_stage=?,gateway_json=?,gateway_clock=?
        WHERE tenant_id=? AND id=? AND (gateway_clock IS NULL OR gateway_clock<?)',
        [$operation['stage'],json_encode($operation,JSON_THROW_ON_ERROR),$clock,$scope['tenant_id'],$row['id'],$clock]);
    return mp_cso_order_view($pdo,mp_cso_current($pdo,$scope,$reference,false,false),$scope,time());
}
