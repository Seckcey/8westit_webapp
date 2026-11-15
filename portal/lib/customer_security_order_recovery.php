<?php
/** Fresh execution consent for one immutable commercial order. */
declare(strict_types=1);
require_once __DIR__ . '/script_runs.php';

function mp_cso_recovery_observe(PDO $pdo,array $scope,array $row): array
{
    return mp_active_tenant_write($pdo,(int)$scope['tenant_id'],static function()use($pdo,$scope,$row):array {
        $current=mp_cso_get($pdo,$scope,$row['reference'],true);
        $q=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');
        $q->execute([$scope['tenant_id'],$current['agent_id']]);$agent=$q->fetch(PDO::FETCH_ASSOC);
        if (!$agent || mp_ca_receipt_identity($current)!==$scope['identity_tenant_slug']) mp_cso_fail('order_authorization_changed');
        // Historical observation uses the actual current actor. It grants no old
        // actor/session or expired plan permission to execute.
        $authority=$current;$authority['issuer_subject']=$scope['subject'];$authority['issuer_session_version']=$scope['session_version'];
        $authority['issuer_role']=$scope['role'];$authority['superseded_by_id']=null;
        $authority['identity_tenant_slug']=mp_ca_receipt_identity_for_scope($scope);
        $authority['customer_access_json']=mp_ca_receipt_json($scope);
        mp_cso_authority($pdo,$authority,$agent,time(),false,false);
        return $current;
    });
}

function mp_cso_recovery_root(PDO $pdo,array $scope,array $row): array
{
    if (empty($row['commercial_root_id'])) return $row;
    $root=tenant_query($pdo,'SELECT * FROM customer_security_orders WHERE tenant_id=? AND client_id=? AND customer_id=? AND id=?',
        [$scope['tenant_id'],$scope['client_id'],$scope['customer_id'],$row['commercial_root_id']])->fetch(PDO::FETCH_ASSOC);
    if (!$root || $root['commercial_root_id']!==null || $root['state']!=='accepted'
        || (int)$root['agent_id']!==(int)$row['agent_id'] || $root['device_identity_sha256']!==$row['device_identity_sha256']
        || $root['commercial_reference']!==$row['commercial_reference'] || $root['commercial_receipt_hash']!==$row['commercial_receipt_hash']) mp_cso_fail();
    return $root;
}

function mp_cso_recovery_receipt(PDO $pdo,array $scope,array $row,?callable $transport): array
{
    $root=mp_cso_recovery_root($pdo,$scope,$row);
    mp_cso_recovery_observe($pdo,$scope,$root);
    $remoteScope=mp_cso_order_scope($root);
    foreach(['subject','session_version','role'] as $key)$remoteScope[$key]=$scope[$key];
    $response=mp_cso_request(mp_cso_config(),'coastmark','status',$remoteScope,['reference'=>$root['commercial_reference']],$transport);
    $receipt=mp_cso_receipt($response,mp_cso_stored_quote($root),$root['commercial_reference']);
    if (!hash_equals($root['commercial_receipt_hash'],$receipt['receipt_sha256'])) mp_cso_fail();
    mp_cso_recovery_observe($pdo,$scope,$root);
    return $receipt;
}

/** Lock and inspect the exact prior installer; no timeout or delivered link is recoverable here. */
function mp_cso_recovery_safe(PDO $pdo,array $row,bool $supersede=false): void
{
    // The installation lock helper INSERTs a lock row. Refuse linked work before that write.
    if (script_runs_job_column($pdo)) {
        $prior = tenant_query($pdo, 'SELECT job_id FROM customer_security_installations WHERE tenant_id=? AND order_id=?',
            [$row['tenant_id'], $row['id']])->fetchColumn();
        if ($prior !== false && $prior !== null) script_runs_assert_legacy_job($pdo, (int)$prior, (int)$row['agent_id']);
    }
    mp_csi_agent_lock($pdo,(int)$row['agent_id']);
    $i=tenant_query($pdo,'SELECT * FROM customer_security_installations WHERE tenant_id=? AND order_id=? FOR UPDATE',
        [$row['tenant_id'],$row['id']])->fetch(PDO::FETCH_ASSOC);
    if (!$i) return;
    if ($i['job_id'] !== null) script_runs_assert_legacy_job($pdo, (int)$i['job_id'], (int)$row['agent_id']);
    if ($i['link_delivered_at']!==null || $i['result_at']!==null || !in_array($i['state'],['queued','claimed','refused'],true)) mp_cso_fail('installation_busy');
    if (!$supersede || $i['state']==='refused') return;
    tenant_query($pdo,"UPDATE customer_security_installations SET state='refused',updated_at=UTC_TIMESTAMP() WHERE tenant_id=? AND id=? AND link_delivered_at IS NULL AND state IN ('queued','claimed')",
        [$row['tenant_id'],$i['id']]);
    if ($i['job_id']!==null) {
        $pdo->prepare(script_runs_legacy_sql($pdo, "UPDATE jobs SET status='error',finished_at=UTC_TIMESTAMP(),exit_code=1,output='Customer installation superseded before delivery.' WHERE id=? AND agent_id=? AND status IN ('queued','running')/*script_run_legacy*/"))
            ->execute([$i['job_id'],$row['agent_id']]);
    }
}

/** Resolve a lost Gateway activation response without repeating provider work. */
function mp_cso_recovery_resolve(PDO $pdo,array $scope,array $row,?callable $transport): array
{
    $row=mp_cso_recovery_observe($pdo,$scope,$row);
    if ($row['state']!=='accepting' || empty($row['commercial_root_id'])) return $row;
    $receipt=mp_cso_recovery_receipt($pdo,$scope,$row,$transport);
    $response=mp_cso_request(mp_cso_config(),'gateway','activation-status',mp_cso_order_scope($row),
        ['plan_reference'=>$row['plan_reference'],'receipt'=>$receipt],$transport);
    if (!suite_revocation_exact_keys($response,['state','operation']) || !in_array($response['state'],['active','not_activated','superseded'],true)) mp_cso_fail();
    mp_cso_recovery_observe($pdo,$scope,$row);
    if ($response['state']==='active') {
        $op=mp_cso_operation(['operation'=>$response['operation']],$row['commercial_reference']);
        tenant_query($pdo,"UPDATE customer_security_orders SET state='accepted',gateway_stage=?,gateway_json=?,gateway_clock=? WHERE tenant_id=? AND id=? AND state='accepting' AND superseded_by_id IS NULL",
            [$op['stage'],json_encode($op,JSON_THROW_ON_ERROR),mp_cso_gateway_clock($op['updated_at']),$scope['tenant_id'],$row['id']]);
    } elseif ($response['operation']!==null) mp_cso_fail();
    elseif ($response['state']==='superseded' || $row['expires_at']<=gmdate('Y-m-d H:i:s')) {
        tenant_query($pdo,"UPDATE customer_security_orders SET state='needs_review',error_code='execution_consent_expired' WHERE tenant_id=? AND id=? AND state='accepting' AND superseded_by_id IS NULL",
            [$scope['tenant_id'],$row['id']]);
    }
    return mp_cso_get($pdo,$scope,$row['reference']);
}

function mp_cso_recovery_review(PDO $pdo,array $scope,array $input,?callable $transport): ?array
{
    $agent=mp_co_agent($pdo,$scope,$input['device_reference'],mp_cp_config(cfg('customer_portal',[]))['secret'],false);
    $root=tenant_query($pdo,"SELECT * FROM customer_security_orders WHERE tenant_id=? AND client_id=? AND customer_id=? AND agent_id=?
        AND device_identity_sha256=? AND commercial_root_id IS NULL AND state IN ('accepted','accepting') ORDER BY id DESC LIMIT 1",
        [$scope['tenant_id'],$scope['client_id'],$scope['customer_id'],$agent['id'],hash('sha256',strtolower($agent['agent_uid']))])->fetch(PDO::FETCH_ASSOC);
    if (!$root) return null;
    if ($root['state']==='accepting') {
        mp_cso_recovery_observe($pdo,$scope,$root);
        $remoteScope=mp_cso_order_scope($root);
        foreach(['subject','session_version','role'] as $key)$remoteScope[$key]=$scope[$key];
        $result=mp_cso_request(mp_cso_config(),'coastmark','resolve',$remoteScope,['request_key'=>$root['reference']],$transport);
        mp_cso_recovery_observe($pdo,$scope,$root);
        if (($result['state']??null)==='accepted') {
            $receipt=mp_cso_receipt($result,mp_cso_stored_quote($root));
            tenant_query($pdo,"UPDATE customer_security_orders SET state='accepted',commercial_reference=?,commercial_receipt_hash=?,accepted_at=? WHERE tenant_id=? AND id=? AND state='accepting' AND commercial_reference IS NULL",
                [$receipt['reference'],$receipt['receipt_sha256'],gmdate('Y-m-d H:i:s',mp_cso_time($receipt['accepted_at'])),$scope['tenant_id'],$root['id']]);
            $root=mp_cso_get($pdo,$scope,$root['reference']);
        } elseif (suite_revocation_exact_keys($result,['ok','state','fulfillment_authorized']) && $result['ok']===true && $result['state']==='not_accepted' && $result['fulfillment_authorized']===false) {
            if ($root['expires_at']>gmdate('Y-m-d H:i:s')) mp_cso_fail('execution_consent_pending');
            tenant_query($pdo,"UPDATE customer_security_orders SET state='needs_review',error_code='execution_consent_expired' WHERE tenant_id=? AND id=? AND state='accepting' AND commercial_reference IS NULL",[$scope['tenant_id'],$root['id']]);
            return null;
        } else mp_cso_fail();
    }
    // Follow only the committed supersession chain; unconfirmed competing reviews
    // do not become the current generation merely because their IDs are newer.
    $leaf=$root;
    for($depth=0;$leaf['superseded_by_id']!==null && $depth<100;$depth++) {
        $next=tenant_query($pdo,'SELECT * FROM customer_security_orders WHERE tenant_id=? AND client_id=? AND id=? AND predecessor_id=?',
            [$scope['tenant_id'],$scope['client_id'],$leaf['superseded_by_id'],$leaf['id']])->fetch(PDO::FETCH_ASSOC);
        if (!$next) mp_cso_fail();$leaf=$next;
    }
    if ($leaf['superseded_by_id']!==null) mp_cso_fail();
    if ($leaf['state']==='accepting') {
        $leaf=mp_cso_recovery_resolve($pdo,$scope,$leaf,$transport);
        if ($leaf['state']==='accepting') mp_cso_fail('execution_consent_pending');
    }
    $row=mp_active_tenant_write($pdo,(int)$scope['tenant_id'],static function()use($pdo,$scope,$input,$root,$leaf):array {
        $current=mp_cso_get($pdo,$scope,$leaf['reference'],true);
        mp_cso_recovery_observe($pdo,$scope,$current);
        if ($current['superseded_by_id']!==null) mp_cso_fail('approval_changed');
        mp_cso_recovery_safe($pdo,$current);
        $requestHash=hash('sha256',$scope['subject'].':'.$input['request_key']);
        $prior=tenant_query($pdo,'SELECT * FROM customer_security_orders WHERE tenant_id=? AND client_id=? AND request_hash=? FOR UPDATE',
            [$scope['tenant_id'],$scope['client_id'],$requestHash])->fetch(PDO::FETCH_ASSOC);
        if($prior) {
            if (!mp_cso_same_actor($prior,$scope) || (int)$prior['agent_id']!==(int)$root['agent_id']) mp_cso_fail('order_authorization_changed');
            return $prior;
        }
        if ((int)tenant_query($pdo,'SELECT COUNT(*) FROM customer_security_orders WHERE tenant_id=? AND client_id=? AND created_at>=?',
            [$scope['tenant_id'],$scope['client_id'],gmdate('Y-m-d H:i:s',time()-3600)])->fetchColumn()>=20) mp_cso_fail('rate_limited',429);
        $reference=bin2hex(random_bytes(16));$now=time();
        tenant_query($pdo,"INSERT INTO customer_security_orders (tenant_id,client_id,agent_id,customer_id,identity_tenant_slug,issuer_subject,issuer_session_version,issuer_role,
            device_identity_sha256,reference,request_hash,commercial_root_id,predecessor_id,commercial_reference,commercial_receipt_hash,accepted_at,created_at,expires_at,state)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'planning')",
            [$scope['tenant_id'],$scope['client_id'],$root['agent_id'],$scope['customer_id'],mp_ca_receipt_identity_for_scope($scope),$scope['subject'],$scope['session_version'],$scope['role'],
                $root['device_identity_sha256'],$reference,$requestHash,$root['id'],$current['id'],$root['commercial_reference'],$root['commercial_receipt_hash'],$root['accepted_at'],
                gmdate('Y-m-d H:i:s',$now),gmdate('Y-m-d H:i:s',$now+600)]);
        mp_ca_bind_receipt($pdo,'customer_security_orders',(int)$pdo->lastInsertId(),$scope);
        return mp_cso_get($pdo,$scope,$reference,true);
    });
    if ($row['state']!=='planning') return mp_cso_projection($row,$scope,time());
    $row=mp_cso_current($pdo,$scope,$row['reference']);
    $receipt=mp_cso_recovery_receipt($pdo,$scope,$row,$transport);
    mp_cso_current($pdo,$scope,$row['reference']);
    if ($row['plan_reference']===null) {
        $plan=mp_cso_plan(mp_cso_request(mp_cso_config(),'gateway','replan',mp_cso_order_scope($row),
            ['plan_reference'=>$root['plan_reference'],'receipt'=>$receipt],$transport),mp_cso_order_scope($row),time(),$root);
        mp_cso_current($pdo,$scope,$row['reference']);
        tenant_query($pdo,"UPDATE customer_security_orders SET plan_reference=?,plan_hash=?,plan_json=? WHERE tenant_id=? AND id=? AND plan_reference IS NULL AND state='planning'",
            [$plan['reference'],$plan['hash'],json_encode($plan,JSON_THROW_ON_ERROR),$scope['tenant_id'],$row['id']]);
    }
    return mp_active_tenant_write($pdo,(int)$scope['tenant_id'],static function()use($pdo,$scope,$row,$root):array {
        $current=mp_cso_current($pdo,$scope,$row['reference']);
        $plan=json_decode($current['plan_json'],true,16,JSON_THROW_ON_ERROR);
        $current['expires_at']=gmdate('Y-m-d H:i:s',min(strtotime($current['expires_at'].' UTC'),mp_cso_time($plan['expires_at'])));
        if ($current['expires_at']<=gmdate('Y-m-d H:i:s')) mp_cso_fail('approval_expired');
        $quote=mp_cso_stored_quote($root);$fingerprint=mp_cso_approval($current,$quote);
        tenant_query($pdo,"UPDATE customer_security_orders SET state='review',quote_json=?,approval_fingerprint=?,expires_at=? WHERE tenant_id=? AND id=? AND state='planning'",
            [json_encode($quote,JSON_THROW_ON_ERROR),$fingerprint,$current['expires_at'],$scope['tenant_id'],$current['id']]);
        return mp_cso_projection(mp_cso_get($pdo,$scope,$row['reference']),$scope,time());
    });
}

function mp_cso_recovery_accept(PDO $pdo,array $scope,array $input,?callable $transport): array
{
    $row=mp_active_tenant_write($pdo,(int)$scope['tenant_id'],static function()use($pdo,$scope,$input):array {
        $row=mp_cso_current($pdo,$scope,$input['reference'],false,false);
        if (!in_array($row['state'],['review','accepting','accepted'],true) || empty($row['commercial_root_id'])
            || !hash_equals((string)$row['approval_fingerprint'],$input['approval_fingerprint'])
            || !hash_equals(mp_cso_approval($row,mp_cso_stored_quote($row)),$input['approval_fingerprint'])) mp_cso_fail('approval_changed');
        if ($row['state']!=='review') return $row;
        mp_cso_current($pdo,$scope,$row['reference']);
        $root=mp_cso_recovery_root($pdo,$scope,$row);
        if (mp_cso_stored_quote($root)!==mp_cso_stored_quote($row)) mp_cso_fail();
        $prior=tenant_query($pdo,'SELECT * FROM customer_security_orders WHERE tenant_id=? AND id=? FOR UPDATE',[$scope['tenant_id'],$row['predecessor_id']])->fetch(PDO::FETCH_ASSOC);
        if (!$prior || $prior['superseded_by_id']!==null || $prior['agent_id']!==$row['agent_id']) mp_cso_fail('approval_changed');
        mp_cso_recovery_safe($pdo,$prior,true);
        tenant_query($pdo,'UPDATE customer_security_orders SET superseded_by_id=? WHERE tenant_id=? AND id=? AND superseded_by_id IS NULL',[$row['id'],$scope['tenant_id'],$prior['id']]);
        tenant_query($pdo,"UPDATE customer_security_orders SET state='accepting' WHERE tenant_id=? AND id=? AND state='review'",[$scope['tenant_id'],$row['id']]);
        mp_cp_audit($pdo,$scope,'security_setup_approved',$row['reference']);
        $row['state']='accepting';return $row;
    });
    if ($row['state']==='accepted') return mp_cso_projection($row,$scope,time());
    $row=mp_cso_recovery_resolve($pdo,$scope,$row,$transport);
    if ($row['state']!=='accepting') return mp_cso_projection($row,$scope,time());
    $receipt=mp_cso_recovery_receipt($pdo,$scope,$row,$transport);
    mp_cso_current($pdo,$scope,$row['reference']);
    mp_cso_physical_send($pdo,mp_cso_config(),(int)$scope['tenant_id'],static fn():array=>mp_cso_current($pdo,$scope,$row['reference']),$transport);
    $row=mp_cso_current($pdo,$scope,$row['reference']);
    $op=mp_cso_operation(mp_cso_request(mp_cso_config(),'gateway','authorize-existing',mp_cso_order_scope($row),
        ['plan_reference'=>$row['plan_reference'],'receipt'=>$receipt],$transport),$row['commercial_reference']);
    // Retain the committed authorization even if the customer disconnects during
    // its response. The next current-owner review can reconcile this exact intent.
    tenant_query($pdo,"UPDATE customer_security_orders SET state='accepted',gateway_stage=?,gateway_json=?,gateway_clock=? WHERE tenant_id=? AND id=? AND state='accepting' AND superseded_by_id IS NULL",
        [$op['stage'],json_encode($op,JSON_THROW_ON_ERROR),mp_cso_gateway_clock($op['updated_at']),$scope['tenant_id'],$row['id']]);
    return mp_cso_projection(mp_cso_current($pdo,$scope,$row['reference'],false,false),$scope,time());
}
