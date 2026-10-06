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
                return tenant_query($pdo,"SELECT g.*,b.identity_tenant_slug AS customer_identity_tenant_slug
                    FROM customer_subject_access g
                    JOIN clients c ON c.tenant_id=? AND c.id=g.client_id AND c.suite_customer_id=g.customer_id
                    JOIN managed_customer_identity_bindings b ON b.tenant_id=? AND b.suite_customer_id=g.customer_id
                    WHERE g.tenant_id=? AND g.issuer_subject=? AND g.identity_tenant_slug=? AND g.identity_role=? AND g.status='active'
                    ORDER BY g.reference LIMIT 51",[$tenant,$tenant,$tenant,$actor['subject'],$actor['identity_tenant_slug'],$actor['role']],$tenant)->fetchAll(PDO::FETCH_ASSOC);
            });
            foreach($found as $row)$rows[]=$row+['provider_slug'=>$provider['provider_slug']];
            if(count($rows)>50)throw new CustomerPortalRefused('customer_access_unavailable',503);
        }
        usort($rows,static fn(array $a,array $b):int=>strcmp($a['reference'],$b['reference']));
        $items=[];
        foreach($rows as $row) {
            $scope=['provider_slug'=>$row['provider_slug'],'customer_id'=>$row['customer_id'],
                'identity_tenant_slug'=>$row['customer_identity_tenant_slug'],'role'=>$row['customer_role'],
                'subject'=>$actor['subject'],'session_version'=>$actor['session_version'],
                'access'=>['reference'=>$row['reference'],'generation'=>(int)$row['generation'],
                    'identity_tenant_slug'=>$actor['identity_tenant_slug'],'identity_role'=>$actor['role']]];
            // Includes managed-provider/customer lifecycle and exact business binding checks.
            try { mp_cp_binding($pdo,$config,$scope); }
            catch(CustomerPortalRefused) { continue; }
            unset($scope['subject'],$scope['session_version']);
            $items[]=$scope;
        }
        mp_cp_authorized($actor);
        return ['items'=>$items];
    } finally {if($bound!==null)tenant_bind($bound);else tenant_unbind();}
}

function mp_ca_recheck(PDO $pdo,array $scope,int $tenant,int $client,bool $lock=false): void
{
    if(!array_key_exists('access',$scope))return;
    $access=mp_ca_access($scope['access']);
    $q=tenant_prepare($pdo,'SELECT * FROM customer_subject_access WHERE tenant_id=? AND client_id=? AND customer_id=? AND reference=?'.($lock?' FOR UPDATE':''),$tenant);
    $q->execute([$tenant,$client,$scope['customer_id'],$access['reference']]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row || $row['status']!=='active' || (int)$row['generation']!==$access['generation']
        || $row['issuer_subject']!==$scope['subject'] || $row['customer_role']!==$scope['role']
        || $row['identity_tenant_slug']!==$access['identity_tenant_slug'] || $row['identity_role']!==$access['identity_role'])
        throw new CustomerPortalRefused('customer_access_changed',403);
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
