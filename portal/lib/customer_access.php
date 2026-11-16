<?php
/** Explicit customer permissions for an existing ID principal; never an ID role change. */
declare(strict_types=1);

const MP_CA_IDENTITY_ROLES = ['owner','admin','tech','readonly','custodian',
    'msp_owner','msp_admin','msp_tech','msp_viewer','client_owner','client_admin','client_staff','client_viewer'];

function mp_ca_identity_slug(mixed $value): bool
{ return is_string($value) && preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/D',$value)===1; }

function mp_ca_actor(array $actor): array
{
    if (!suite_revocation_exact_keys($actor,['subject','session_version','identity_tenant_slug','role'])
        || !suite_revocation_subject_valid($actor['subject']) || !suite_session_version_valid($actor['session_version'])
        || !mp_ca_identity_slug($actor['identity_tenant_slug']) || !in_array($actor['role'],MP_CA_IDENTITY_ROLES,true))
        throw new CustomerPortalRefused('invalid_request',400);
    return $actor;
}

/** Fixed ordering is used by the signed bridge and saved approval fingerprints. */
function mp_ca_access(mixed $value): array
{
    if (!is_array($value) || !suite_revocation_exact_keys($value,['reference','generation','identity_tenant_slug','identity_role'])
        || !mp_cp_reference($value['reference']) || !is_int($value['generation']) || $value['generation']<1
        || $value['generation']>2147483647 || !mp_ca_identity_slug($value['identity_tenant_slug'])
        || !in_array($value['identity_role'],MP_CA_IDENTITY_ROLES,true))
        throw new CustomerPortalRefused('customer_access_changed',403);
    return ['reference'=>$value['reference'],'generation'=>$value['generation'],
        'identity_tenant_slug'=>$value['identity_tenant_slug'],'identity_role'=>$value['identity_role']];
}

function mp_ca_json(array $scope): ?string
{ return array_key_exists('access',$scope) ? json_encode(mp_ca_access($scope['access']),JSON_THROW_ON_ERROR) : null; }

/** Older releases must refuse these receipts, including after a code rollback. */
function mp_ca_receipt_identity_for_scope(array $scope): string
{ return isset($scope['access']) ? '@access:'.mp_ca_access($scope['access'])['reference'] : $scope['identity_tenant_slug']; }

function mp_ca_receipt_json(array $scope): ?string
{
    return array_key_exists('access',$scope) ? json_encode(['access'=>mp_ca_access($scope['access']),
        'identity_tenant_slug'=>$scope['identity_tenant_slug']],JSON_THROW_ON_ERROR) : null;
}

function mp_ca_saved_access(array $row): ?array
{
    if (($row['customer_access_json']??null)===null) {
        if(str_starts_with($row['identity_tenant_slug']??'','@access:'))throw new CustomerPortalRefused('customer_access_changed',403);
        return null;
    }
    try { $saved=json_decode($row['customer_access_json'],true,8,JSON_THROW_ON_ERROR); }
    catch (Throwable) { throw new CustomerPortalRefused('customer_access_changed',403); }
    if(!is_array($saved) || !suite_revocation_exact_keys($saved,['access','identity_tenant_slug'])
        || !mp_ca_identity_slug($saved['identity_tenant_slug']))throw new CustomerPortalRefused('customer_access_changed',403);
    $access=mp_ca_access($saved['access']);
    if(($row['identity_tenant_slug']??'')!=='@access:'.$access['reference'])throw new CustomerPortalRefused('customer_access_changed',403);
    return ['access'=>$access,'identity_tenant_slug'=>$saved['identity_tenant_slug']];
}

function mp_ca_receipt_scope(array $row): array
{ $saved=mp_ca_saved_access($row);return $saved===null?[]:['access'=>$saved['access']]; }

function mp_ca_receipt_identity(array $row): string
{ return mp_ca_saved_access($row)['identity_tenant_slug']??$row['identity_tenant_slug']; }

function mp_ca_same_receipt(array $row,array $scope): bool
{ return mp_ca_json(mp_ca_receipt_scope($row))===mp_ca_json($scope) && mp_ca_receipt_identity($row)===$scope['identity_tenant_slug']; }

function mp_ca_provider_allowed(PDO $pdo,array $config,array $row): bool
{
    if (in_array($row['provider_slug'],$config['provider_slugs'],true)) return true;
    return ($config['managed_providers_enabled']??false)===true
        && !in_array($row['provider_slug'],['8west','internal'],true)
        && suite_managed_provider($pdo,$row['provider_slug'])!==null;
}

/*
 * Automatic provider-staff access (Frank, 2026-11-15). A person on an MSP's own staff (their ID
 * tenant is the provider's) may act for every linked client of that MSP, with a customer role
 * that follows their staff role. Nothing is stored: each use recomputes it from current facts
 * (provider active and allowed, client linked, staff role), so a client that goes away, a provider
 * that is switched off or a changed role stops it at once. An explicit grant row for the same
 * person and customer, whatever its status, always wins, and every use is audited.
 */
const MP_CA_AUTO_ROLES = [
    'owner'=>'client_admin','admin'=>'client_admin','msp_owner'=>'client_admin','msp_admin'=>'client_admin',
    'tech'=>'client_staff','msp_tech'=>'client_staff',
    'readonly'=>'client_viewer','custodian'=>'client_viewer','msp_viewer'=>'client_viewer',
];

/** The customer role an actor's own provider staff role gives, or null when it gives none. */
function mp_ca_auto_role(PDO $pdo,array $config,string $providerSlug,string $identityTenantSlug,string $identityRole): ?string
{
    // customer_portal.staff_auto_access turns it off without a rollback; absent means on. Anything
    // but true (false or a malformed value) switches off automatic access only, never the portal.
    if(($config['staff_auto_access']??true)!==true)return null;
    if($identityTenantSlug!==$providerSlug || !isset(MP_CA_AUTO_ROLES[$identityRole]))return null;
    return mp_ca_provider_allowed($pdo,$config,['provider_slug'=>$providerSlug]) ? MP_CA_AUTO_ROLES[$identityRole] : null;
}

/** A stable, content-addressed reference: a changed role or person is a different reference. */
function mp_ca_auto_reference(int $tenant,string $customerId,string $subject,string $identityTenantSlug,string $identityRole): string
{ return substr(hash('sha256',"milepost-auto-staff-access-v1\n$tenant\n$customerId\n$subject\n$identityTenantSlug\n$identityRole"),0,32); }

/** One audit row per person, client and role every ten minutes; failing to audit refuses the use. */
function mp_ca_auto_audit(PDO $pdo,int $tenant,int $client,array $scope): void
{
    $detail='subject='.$scope['subject'].' client='.$client.' role='.$scope['role'].' reference='.$scope['access']['reference'];
    if(mp_audit_has_tenant_column($pdo)){
        $q=$pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND action='customer_auto_access_used' AND detail=?
            AND created_at>UTC_TIMESTAMP()-INTERVAL 10 MINUTE");
        $q->execute([$tenant,$detail]);
        if((int)$q->fetchColumn()>0)return;
    }
    mp_audit_write($pdo,$tenant,null,null,'customer_auto_access_used',$detail,null,true);
}

/** Recompute an automatic access from current facts; never trusts the reference alone. */
function mp_ca_auto_recheck(PDO $pdo,array $config,array $scope,array $access,int $tenant,int $client,bool $lock,bool $audit=true): bool
{
    $q=$pdo->prepare("SELECT slug FROM tenants WHERE id=? AND status='active'");
    $q->execute([$tenant]);$providerSlug=$q->fetchColumn();
    if(!is_string($providerSlug) || $access['generation']!==1)return false;
    $role=mp_ca_auto_role($pdo,$config,$providerSlug,$access['identity_tenant_slug'],$access['identity_role']);
    if($role===null || $role!==$scope['role'] || !hash_equals(mp_ca_auto_reference($tenant,$scope['customer_id'],
        $scope['subject'],$access['identity_tenant_slug'],$access['identity_role']),$access['reference']))return false;
    $explicit=tenant_prepare($pdo,'SELECT COUNT(*) FROM customer_subject_access WHERE tenant_id=? AND customer_id=? AND issuer_subject=?'.($lock?' FOR UPDATE':''),$tenant);
    $explicit->execute([$tenant,$scope['customer_id'],$scope['subject']]);
    if((int)$explicit->fetchColumn()>0)return false;
    // A use is audited; a list or a session recheck is not, so browsing cannot hide real uses.
    if($audit)mp_ca_auto_audit($pdo,$tenant,$client,$scope);
    return true;
}

/** Called only after dedicated service authentication and fresh ID session authorization. */
function mp_ca_list(PDO $pdo,array $config,array $actor): array
{
    mp_ca_actor($actor); mp_cp_authorized($actor);
    // The global provider registry supplies candidates only. Every membership
    // read still uses one explicit tenant and the verified subject/original role.
    $providers=$pdo->query("SELECT id,slug AS provider_slug FROM tenants WHERE status='active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $bound=tenant_bound();
    try {
        tenant_unbind();
        $rows=[];
        foreach($providers as $provider){
            $tenant=(int)$provider['id'];
            $found=tenant_scope($tenant,static function()use($pdo,$config,$actor,$provider,$tenant):array{
                if(!mp_ca_provider_allowed($pdo,$config,$provider))return [];
                $explicit=tenant_query($pdo,"SELECT g.*,b.identity_tenant_slug AS customer_identity_tenant_slug
                    FROM customer_subject_access g
                    JOIN clients c ON c.tenant_id=? AND c.id=g.client_id AND c.suite_customer_id=g.customer_id
                    JOIN managed_customer_identity_bindings b ON b.tenant_id=? AND b.suite_customer_id=g.customer_id
                    WHERE g.tenant_id=? AND g.issuer_subject=? AND g.identity_tenant_slug=? AND g.identity_role=? AND g.status='active'
                    ORDER BY g.reference LIMIT 51",[$tenant,$tenant,$tenant,$actor['subject'],$actor['identity_tenant_slug'],$actor['role']],$tenant)->fetchAll(PDO::FETCH_ASSOC);
                $role=mp_ca_auto_role($pdo,$config,$provider['provider_slug'],$actor['identity_tenant_slug'],$actor['role']);
                if($role===null)return $explicit;
                // Every other linked client of this provider, unless an explicit grant (any status) exists.
                $automatic=tenant_query($pdo,"SELECT c.id AS client_id,c.suite_customer_id AS customer_id,b.identity_tenant_slug AS customer_identity_tenant_slug
                    FROM clients c JOIN managed_customer_identity_bindings b ON b.tenant_id=? AND b.suite_customer_id=c.suite_customer_id
                    WHERE c.tenant_id=? AND NOT (c.name=? AND c.notes<=>?) AND NOT EXISTS (SELECT 1 FROM customer_subject_access g
                        WHERE g.tenant_id=? AND g.customer_id=c.suite_customer_id AND g.issuer_subject=?)
                    ORDER BY c.id LIMIT 50",[$tenant,$tenant,MP_HOUSE_RECLAIM_CLIENT_NAME,MP_HOUSE_RECLAIM_CLIENT_NOTE,$tenant,$actor['subject']],$tenant)->fetchAll(PDO::FETCH_ASSOC);
                foreach($automatic as $index=>$row)$automatic[$index]+=['reference'=>mp_ca_auto_reference($tenant,(string)$row['customer_id'],
                    $actor['subject'],$actor['identity_tenant_slug'],$actor['role']),'generation'=>1,'customer_role'=>$role,'automatic'=>true];
                return array_merge($explicit,$automatic);
            });
            foreach($found as $row)$rows[]=$row+['provider_slug'=>$provider['provider_slug']];
            if(count(array_filter($rows,static fn(array $row):bool=>empty($row['automatic'])))>50)
                throw new CustomerPortalRefused('customer_access_unavailable',503);
        }
        // Explicit grants first; automatic ones fill the rest of Safeharbor's fifty-choice list.
        usort($rows,static fn(array $a,array $b):int=>[!empty($a['automatic']),$a['reference']]<=>[!empty($b['automatic']),$b['reference']]);
        $items=[];
        foreach($rows as $row) {
            $scope=['provider_slug'=>$row['provider_slug'],'customer_id'=>$row['customer_id'],
                'identity_tenant_slug'=>$row['customer_identity_tenant_slug'],'role'=>$row['customer_role'],
                'subject'=>$actor['subject'],'session_version'=>$actor['session_version'],
                'access'=>['reference'=>$row['reference'],'generation'=>(int)$row['generation'],
                    'identity_tenant_slug'=>$actor['identity_tenant_slug'],'identity_role'=>$actor['role']]];
            // Includes managed-provider/customer lifecycle and exact business binding checks.
            try { mp_cp_binding($pdo,$config,$scope,false,false); }
            catch(CustomerPortalRefused) { continue; }
            unset($scope['subject'],$scope['session_version']);
            $items[]=$scope;
            if(count($items)===50)break;
        }
        mp_cp_authorized($actor);
        return ['items'=>$items];
    } finally {if($bound!==null)tenant_bind($bound);else tenant_unbind();}
}

function mp_ca_recheck(PDO $pdo,array $scope,int $tenant,int $client,bool $lock=false,?array $config=null,bool $audit=true): void
{
    if(!array_key_exists('access',$scope))return;
    $access=mp_ca_access($scope['access']);
    $q=tenant_prepare($pdo,'SELECT * FROM customer_subject_access WHERE tenant_id=? AND client_id=? AND customer_id=? AND reference=?'.($lock?' FOR UPDATE':''),$tenant);
    $q->execute([$tenant,$client,$scope['customer_id'],$access['reference']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    // No row: only a still-valid automatic provider-staff access may stand in for one.
    if(!$row && $config!==null && mp_ca_auto_recheck($pdo,$config,$scope,$access,$tenant,$client,$lock,$audit))return;
    if(!$row || $row['status']!=='active' || (int)$row['generation']!==$access['generation']
        || $row['issuer_subject']!==$scope['subject'] || $row['customer_role']!==$scope['role']
        || $row['identity_tenant_slug']!==$access['identity_tenant_slug'] || $row['identity_role']!==$access['identity_role'])
        throw new CustomerPortalRefused('customer_access_changed',403);
}

/**
 * The actor's current access to one client of one provider, or null: an explicit grant for this
 * person and customer if one exists (it wins, and must still match their signed staff slug and role),
 * otherwise their automatic provider-staff access. Callers own the tenant scope.
 *
 * @return array{reference:string,generation:int,customer_role:string,automatic:bool}|null
 */
function mp_ca_client_choice(PDO $pdo,array $config,array $actor,int $tenant,string $providerSlug,string $customerId): ?array
{
    $explicit=tenant_prepare($pdo,'SELECT * FROM customer_subject_access WHERE tenant_id=? AND customer_id=? AND issuer_subject=?',$tenant);
    $explicit->execute([$tenant,$customerId,$actor['subject']]);$grant=$explicit->fetch(PDO::FETCH_ASSOC);
    if(is_array($grant)){
        if($grant['status']!=='active' || $grant['identity_tenant_slug']!==$actor['identity_tenant_slug']
            || $grant['identity_role']!==$actor['role'])return null;
        return ['reference'=>(string)$grant['reference'],'generation'=>(int)$grant['generation'],
            'customer_role'=>(string)$grant['customer_role'],'automatic'=>false];
    }
    $role=mp_ca_auto_role($pdo,$config,$providerSlug,$actor['identity_tenant_slug'],$actor['role']);
    return $role===null ? null : ['reference'=>mp_ca_auto_reference($tenant,$customerId,$actor['subject'],
        $actor['identity_tenant_slug'],$actor['role']),'generation'=>1,'customer_role'=>$role,'automatic'=>true];
}

/** The portal scope for one resolved choice. */
function mp_ca_choice_scope(array $actor,string $providerSlug,string $customerId,string $customerSlug,array $choice): array
{
    return ['provider_slug'=>$providerSlug,'customer_id'=>$customerId,'identity_tenant_slug'=>$customerSlug,
        'role'=>$choice['customer_role'],'subject'=>$actor['subject'],'session_version'=>$actor['session_version'],
        'access'=>['reference'=>$choice['reference'],'generation'=>$choice['generation'],
            'identity_tenant_slug'=>$actor['identity_tenant_slug'],'identity_role'=>$actor['role']]];
}

/**
 * Which company's access a provider staff member needs to connect one Westy Companion pairing.
 * Safeharbor asks this for a staff signer at the sign-in page, so the Companion acts for the
 * computer's own company with no picker and no fifty-choice list. The pairing must be unused and its
 * computer an active, non-isolated, non-archived computer of a linked client of the actor's own
 * provider. An explicit grant for that client wins. `automatic` tells Safeharbor which it was: a
 * Companion connected through automatic staff access keeps the 8 h web deadline. Called only after
 * dedicated service authentication and fresh ID session authorization; reads only, and is audited.
 */
function mp_ca_staff_pairing_scope(PDO $pdo,array $config,array $actor,string $sessionId): array
{
    mp_ca_actor($actor); mp_cp_authorized($actor);
    if(preg_match('/\A[a-f0-9]{32}\z/D',$sessionId)!==1)throw new CustomerPortalRefused('invalid_request',400);
    $q=$pdo->prepare("SELECT id,slug FROM tenants WHERE slug=? AND status='active'");
    $q->execute([$actor['identity_tenant_slug']]);$provider=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($provider))throw new CustomerPortalRefused('customer_access_unavailable',403);
    $tenant=(int)$provider['id'];$providerSlug=(string)$provider['slug'];
    $bound=tenant_bound();
    try {
        tenant_unbind();
        $target=tenant_scope($tenant,static function()use($pdo,$config,$actor,$tenant,$providerSlug,$sessionId):array{
            if(mp_ca_auto_role($pdo,$config,$providerSlug,$actor['identity_tenant_slug'],$actor['role'])===null)
                throw new CustomerPortalRefused('customer_access_unavailable',403);
            $q=tenant_prepare($pdo,"SELECT c.id AS client_id,c.suite_customer_id AS customer_id,b.identity_tenant_slug AS customer_identity_tenant_slug
                FROM desktop_interactive_sessions s
                JOIN agents a ON a.tenant_id=s.tenant_id AND a.id=s.agent_id
                JOIN clients c ON c.tenant_id=s.tenant_id AND c.id=s.client_id
                JOIN managed_customer_identity_bindings b ON b.tenant_id=c.tenant_id AND b.suite_customer_id=c.suite_customer_id
                WHERE s.tenant_id=? AND s.session_id=? AND s.state='pairing' AND s.expires_at>UTC_TIMESTAMP()
                  AND a.tenant_id=? AND a.client_id=s.client_id AND a.is_archived=0 AND a.isolated=0",$tenant);
            $q->execute([$tenant,$sessionId,$tenant]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row))throw new CustomerPortalRefused('session_unavailable',404);
            $choice=mp_ca_client_choice($pdo,$config,$actor,$tenant,$providerSlug,(string)$row['customer_id']);
            if($choice===null)throw new CustomerPortalRefused('customer_access_unavailable',403);
            return $row+['choice'=>$choice];
        });
        $scope=mp_ca_choice_scope($actor,$providerSlug,(string)$target['customer_id'],(string)$target['customer_identity_tenant_slug'],$target['choice']);
        // The full customer binding: lifecycle, business binding and the access recheck (audited as a use).
        $binding=mp_cp_binding($pdo,$config,$scope);
        mp_audit_write($pdo,$tenant,null,null,'customer_staff_pairing_scope','subject='.$actor['subject']
            .' client='.$binding['client_id'].' role='.$scope['role'].($target['choice']['automatic']?' automatic':' explicit')
            .' pairing='.substr(hash('sha256',$sessionId),0,16),null,true);
        mp_cp_authorized($actor);
        unset($scope['subject'],$scope['session_version']);
        return ['item'=>$scope,'automatic'=>$target['choice']['automatic']];
    } finally {if($bound!==null)tenant_bind($bound);else tenant_unbind();}
}

/**
 * The actor's current access to one customer, without a list: Safeharbor rechecks a selected
 * customer with this on each page, so access never depends on the fifty-choice list. A recheck is
 * not a use and is not audited; with $use (the person just chose this customer) automatic access is
 * audited once. Refused when the actor has no current access to that customer.
 */
function mp_ca_access_resolve(PDO $pdo,array $config,array $actor,string $providerSlug,string $customerId,bool $use=false): array
{
    mp_ca_actor($actor); mp_cp_authorized($actor);
    $q=$pdo->prepare("SELECT id,slug FROM tenants WHERE slug=? AND status='active'");
    $q->execute([$providerSlug]);$provider=$q->fetch(PDO::FETCH_ASSOC);
    if(!is_array($provider) || !mp_ca_provider_allowed($pdo,$config,['provider_slug'=>$providerSlug]))
        throw new CustomerPortalRefused('customer_access_unavailable',403);
    $tenant=(int)$provider['id'];
    $bound=tenant_bound();
    try {
        tenant_unbind();
        $target=tenant_scope($tenant,static function()use($pdo,$config,$actor,$tenant,$providerSlug,$customerId):array{
            $q=tenant_prepare($pdo,'SELECT b.identity_tenant_slug FROM clients c
                JOIN managed_customer_identity_bindings b ON b.tenant_id=c.tenant_id AND b.suite_customer_id=c.suite_customer_id
                WHERE c.tenant_id=? AND c.suite_customer_id=?',$tenant);
            $q->execute([$tenant,$customerId]);$slug=$q->fetchColumn();
            $choice=is_string($slug) ? mp_ca_client_choice($pdo,$config,$actor,$tenant,$providerSlug,$customerId) : null;
            if($choice===null)throw new CustomerPortalRefused('customer_access_unavailable',403);
            return ['slug'=>$slug,'choice'=>$choice];
        });
        $scope=mp_ca_choice_scope($actor,$providerSlug,$customerId,(string)$target['slug'],$target['choice']);
        // `use`: the person chose this customer (picker or Connect), so automatic access is audited once.
        mp_cp_binding($pdo,$config,$scope,false,$use);
        mp_cp_authorized($actor);
        unset($scope['subject'],$scope['session_version']);
        return ['item'=>$scope,'automatic'=>$target['choice']['automatic']];
    } finally {if($bound!==null)tenant_bind($bound);else tenant_unbind();}
}

/** Add the original principal/grant to a newly inserted receipt, within its transaction. */
function mp_ca_bind_receipt(PDO $pdo,string $table,int $id,array $scope): void
{
    if(!array_key_exists('access',$scope))return;
    if(!$pdo->inTransaction() || !in_array($table,['customer_device_operations','customer_portal_enrollments','customer_security_orders'],true))
        throw new LogicException('Customer access receipt requires its original transaction');
    $q=match($table){
        'customer_device_operations'=>tenant_prepare($pdo,'UPDATE customer_device_operations SET customer_access_json=? WHERE tenant_id=? AND id=? AND customer_access_json IS NULL',$scope['tenant_id']),
        'customer_portal_enrollments'=>tenant_prepare($pdo,'UPDATE customer_portal_enrollments SET customer_access_json=? WHERE tenant_id=? AND id=? AND customer_access_json IS NULL',$scope['tenant_id']),
        'customer_security_orders'=>tenant_prepare($pdo,'UPDATE customer_security_orders SET customer_access_json=? WHERE tenant_id=? AND id=? AND customer_access_json IS NULL',$scope['tenant_id']),
    };
    $q->execute([mp_ca_receipt_json($scope),$scope['tenant_id'],$id]);
    if($q->rowCount()!==1)throw new CustomerPortalRefused('customer_access_changed',403);
}
