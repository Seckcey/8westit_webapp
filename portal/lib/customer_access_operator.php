<?php
/** Reviewable, exact-plan CLI grant/revoke operations. No identity or product mutation. */
declare(strict_types=1);
require_once __DIR__.'/customer_portal.php';

function mp_ca_plan(PDO $pdo,array $request,bool $lock=false): array
{
    if(!suite_revocation_exact_keys($request,['action','provider_slug','customer_id','subject','session_version','identity_tenant_slug','identity_role','customer_role','actor_user_id','reason'])
        || !in_array($request['action'],['grant','revoke'],true) || !mp_ca_identity_slug($request['provider_slug'])
        || !is_string($request['customer_id']) || preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}\z/D',$request['customer_id'])!==1
        || !in_array($request['customer_role'],MP_CP_ROLES,true) || !is_int($request['actor_user_id']) || $request['actor_user_id']<1
        || !is_string($request['reason']) || trim($request['reason'])!==$request['reason'] || mb_strlen($request['reason'])<1 || mb_strlen($request['reason'])>500
        || preg_match('/[\x00-\x1f\x7f]/',$request['reason']))throw new InvalidArgumentException('Invalid customer access plan');
    $actor=['subject'=>$request['subject'],'session_version'=>$request['session_version'],
        'identity_tenant_slug'=>$request['identity_tenant_slug'],'role'=>$request['identity_role']];
    mp_ca_actor($actor);
    if($request['action']==='grant')mp_cp_authorized($actor);
    $suffix=$lock?' FOR UPDATE':'';
    $q=$pdo->prepare("SELECT id,slug FROM tenants WHERE slug=? AND status='active'".$suffix);
    $q->execute([$request['provider_slug']]);$tenant=$q->fetch(PDO::FETCH_ASSOC);
    if(!$tenant)throw new RuntimeException('Active provider unavailable');
    $q=tenant_prepare($pdo,"SELECT id FROM users WHERE tenant_id=? AND id=? AND role='admin' AND is_active=1".$suffix,(int)$tenant['id']);
    $q->execute([$tenant['id'],$request['actor_user_id']]);
    if(!$q->fetchColumn())throw new RuntimeException('Active provider administrator required');
    $q=tenant_prepare($pdo,'SELECT c.*,b.identity_tenant_slug AS customer_identity_tenant_slug FROM clients c
        JOIN managed_customer_identity_bindings b ON b.tenant_id=? AND b.suite_customer_id=c.suite_customer_id
        WHERE c.tenant_id=? AND c.suite_customer_id=?'.$suffix,(int)$tenant['id']);
    $q->execute([$tenant['id'],$tenant['id'],$request['customer_id']]);$clients=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($clients)!==1 || mp_house_reclaim_client_row_reserved($clients[0]))throw new RuntimeException('Exact active customer binding required');
    $client=$clients[0];
    if($request['action']==='grant'){
        $bound=tenant_bound();
        try{tenant_unbind();mp_cp_binding($pdo,mp_cp_config(cfg('customer_portal',[])),
            ['provider_slug'=>$request['provider_slug'],'customer_id'=>$request['customer_id'],
                'identity_tenant_slug'=>$client['customer_identity_tenant_slug'],'role'=>$request['customer_role'],
                'subject'=>$request['subject'],'session_version'=>$request['session_version']],$lock);}
        finally{if($bound!==null)tenant_bind($bound);else tenant_unbind();}
    }
    $q=tenant_prepare($pdo,'SELECT * FROM customer_subject_access WHERE tenant_id=? AND customer_id=? AND issuer_subject=?'.$suffix,(int)$tenant['id']);
    $q->execute([$tenant['id'],$request['customer_id'],$request['subject']]);$before=$q->fetch(PDO::FETCH_ASSOC);
    if($request['action']==='revoke' && !$before)throw new RuntimeException('No customer access to revoke');
    if($before && (int)$before['client_id']!==(int)$client['id'])throw new RuntimeException('Customer access binding changed');
    $generation=$before?(int)$before['generation']+1:1;
    if($generation>2147483647)throw new RuntimeException('Customer access generation exhausted');
    $plan=['contract'=>'customer-subject-access-v1','request'=>$request,'tenant_id'=>(int)$tenant['id'],
        'client_id'=>(int)$client['id'],'client_name'=>$client['name'],'customer_identity_tenant_slug'=>$client['customer_identity_tenant_slug'],
        'reference'=>$before['reference']??substr(hash('sha256',json_encode(['customer-subject-access-v1',(int)$tenant['id'],$request['customer_id'],$request['subject']],JSON_THROW_ON_ERROR)),0,32),
        'previous_generation'=>$before?(int)$before['generation']:0,'previous_status'=>$before['status']??null,
        'previous_identity_tenant_slug'=>$before['identity_tenant_slug']??null,'previous_identity_role'=>$before['identity_role']??null,
        'previous_customer_role'=>$before['customer_role']??null,'generation'=>$generation,
        'status'=>$request['action']==='grant'?'active':'revoked'];
    return $plan+['sha256'=>hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR))];
}

function mp_ca_apply(PDO $pdo,array $request,string $expected): array
{
    if(preg_match('/\A[a-f0-9]{64}\z/D',$expected)!==1 || $pdo->inTransaction())throw new InvalidArgumentException('Exact reviewed plan hash required');
    $pdo->beginTransaction();
    try {
        $plan=mp_ca_plan($pdo,$request,true);
        if(!hash_equals($plan['sha256'],$expected))throw new RuntimeException('Customer access plan changed; review a fresh plan');
        if($plan['previous_generation']===0) {
            $q=tenant_prepare($pdo,'INSERT INTO customer_subject_access(reference,tenant_id,client_id,customer_id,issuer_subject,
                identity_tenant_slug,identity_role,customer_role,generation,status,changed_by_user_id,reason)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',$plan['tenant_id']);
            $q->execute([$plan['reference'],$plan['tenant_id'],$plan['client_id'],$request['customer_id'],$request['subject'],
                $request['identity_tenant_slug'],$request['identity_role'],$request['customer_role'],$plan['generation'],$plan['status'],$request['actor_user_id'],$request['reason']]);
        } else {
            $q=tenant_prepare($pdo,'UPDATE customer_subject_access SET identity_tenant_slug=?,identity_role=?,customer_role=?,generation=?,status=?,
                changed_by_user_id=?,reason=?,updated_at=UTC_TIMESTAMP() WHERE reference=? AND tenant_id=? AND generation=?',$plan['tenant_id']);
            $q->execute([$request['identity_tenant_slug'],$request['identity_role'],$request['customer_role'],$plan['generation'],$plan['status'],
                $request['actor_user_id'],$request['reason'],$plan['reference'],$plan['tenant_id'],$plan['previous_generation']]);
            if($q->rowCount()!==1)throw new RuntimeException('Customer access changed during update');
        }
        // The schema writes one immutable event as part of the same transaction.
        $q=tenant_prepare($pdo,'SELECT COUNT(*) FROM customer_subject_access_events WHERE reference=? AND tenant_id=? AND generation=?',$plan['tenant_id']);
        $q->execute([$plan['reference'],$plan['tenant_id'],$plan['generation']]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Customer access audit unavailable');
        $pdo->commit();return ['reference'=>$plan['reference'],'generation'=>$plan['generation'],'status'=>$plan['status'],'plan_sha256'=>$plan['sha256']];
    } catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
}
