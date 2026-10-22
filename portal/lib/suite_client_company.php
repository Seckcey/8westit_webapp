<?php
/** Original-principal client-admin context and canonical name-only changes. */
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/suite_customer_metadata.php';
require_once __DIR__ . '/customer_access.php';

const MP_CLIENT_COMPANY_CONTRACT = 'suite-client-company-v1';

function mp_client_company_decode(string $body): array
{ return mp_customer_metadata_decode($body); }

function mp_client_company_request(array $r): array
{
    $action = $r['action'] ?? null;
    $keys = ['contract','action','expected_subject'];
    if (!in_array($action, ['access_list','read','mutate','receipt'], true)) throw new MpCustomerMetadataException('invalid_request',400);
    if ($action !== 'access_list') $keys[] = 'target';
    $keys = array_merge($keys, in_array($action,['access_list','read'],true) ? ['read_nonce']
        : ['intent_id','expected_version','expected_name','expected_status','name']);
    if (!mp_customer_metadata_keys($r,$keys) || $r['contract'] !== MP_CLIENT_COMPANY_CONTRACT
        || !suite_revocation_subject_valid($r['expected_subject'])) throw new MpCustomerMetadataException('invalid_request',400);
    $nonce = $r['read_nonce'] ?? $r['intent_id'] ?? null;
    if (!is_string($nonce) || !mp_managed_customer_uuidv4_valid($nonce)) throw new MpCustomerMetadataException('invalid_request',400);
    if ($action !== 'access_list') {
        $t = $r['target'];
        if (!is_array($t) || !mp_customer_metadata_keys($t,['provider_slug','customer_id','access'])
            || !is_string($t['provider_slug']) || !mp_tenant_slug_valid($t['provider_slug'])
            || !is_string($t['customer_id']) || !mp_managed_customer_uuidv4_valid($t['customer_id'])) throw new MpCustomerMetadataException('invalid_request',400);
        $a = $t['access'];
        if ($a !== null && (!is_array($a) || !mp_customer_metadata_keys($a,['reference','generation'])
            || !is_string($a['reference']) || preg_match('/\A[a-f0-9]{32}\z/D',$a['reference']) !== 1
            || !is_int($a['generation']) || $a['generation'] < 1 || $a['generation'] > 2147483647)) throw new MpCustomerMetadataException('invalid_request',400);
    }
    if (in_array($action,['mutate','receipt'],true)
        && (!is_int($r['expected_version']) || $r['expected_version'] < 1 || $r['expected_version'] > 1023
            || !is_string($r['expected_name']) || !mp_managed_customer_display_name_valid($r['expected_name'])
            || !is_string($r['name']) || !mp_managed_customer_display_name_valid($r['name'])
            || $r['expected_status'] !== 'active')) throw new MpCustomerMetadataException('invalid_request',400);
    return $r;
}

/** No local operator lookup or auto-provisioning; raw role and home realm stay immutable. */
function mp_client_company_actor(string $token, ?array $testFeed = null): array
{
    $sso = cfg('suite_sso',[]);
    if (!is_array($sso) || empty($sso['enabled'])) throw new MpCustomerMetadataException('authorization_unavailable');
    [$claims] = suite_jwt_verify_configured($token,$sso);
    if (!is_array($claims) || !suite_revocation_subject_valid($claims['sub'] ?? null)
        || (array_key_exists('amr',$claims) && !suite_amr_valid($claims['amr']))) throw new MpCustomerMetadataException('sign_in',401);
    $version = suite_sso_session_version_claim($claims);
    if (!$version['present'] || !$version['valid'] || !mp_ca_identity_slug($claims['8west:tenant'] ?? null)
        || !in_array($claims['8west:role'] ?? null,MP_CA_IDENTITY_ROLES,true)
        || !is_array($claims['8west:products'] ?? null) || !in_array('safeharbor',$claims['8west:products'],true)) throw new MpCustomerMetadataException('not_permitted',403);
    if (suite_mfa_policy_mode($sso['mfa_policy_mode'] ?? 'report') === 'enforce'
        && !suite_mfa_policy_evaluate($claims,time(),(int)($sso['mfa_max_age'] ?? SUITE_MFA_POLICY_MAX_AGE))['compliant']) throw new MpCustomerMetadataException('not_permitted',403);
    $now = time(); $feed = $testFeed ?? suite_revocation_current($sso,null,$now);
    if (($feed['status'] ?? null) !== 'ok' || ($feed['snapshot']['mode'] ?? null) !== 'versioned' || !is_int($feed['snapshot']['generated_at'] ?? null)
        || $feed['snapshot']['generated_at'] < $now-300 || $feed['snapshot']['generated_at'] > $now+60) throw new MpCustomerMetadataException('authorization_unavailable');
    $decision = suite_revocation_decision($feed,$claims['sub'],$version['version']);
    if ($decision['action'] !== 'allow') throw new MpCustomerMetadataException('not_permitted',403);
    return ['subject'=>$claims['sub'],'issuer'=>(string)($sso['issuer'] ?? 'https://id.8westit.com'),
        'session_version'=>$version['version'],'home'=>$claims['8west:tenant'],'raw_role'=>$claims['8west:role']];
}

/** Called in one transaction with the provider tenant locked. Latest name delivery may be pending. */
function mp_client_company_context(PDO $pdo, array $actor, array $target, int $tenant): array
{
    $providerActor = ['tenant_id'=>$tenant,'tenant_slug'=>$target['provider_slug']];
    if ($target['provider_slug'] === '8west') {
        if ($tenant !== 1 || mp_customer_metadata_issuer_tenant($pdo,$providerActor) === null) throw new MpCustomerMetadataException('customer_unavailable',403);
    } elseif (suite_managed_provider($pdo,$target['provider_slug'],true) === null) throw new MpCustomerMetadataException('customer_unavailable',403);
    $providerSuiteId = mp_customer_metadata_issuer_tenant($pdo,$providerActor);
    if ($providerSuiteId === null) throw new MpCustomerMetadataException('customer_unavailable',403);
    $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $q = tenant_prepare($pdo,'SELECT * FROM clients WHERE tenant_id=? AND suite_customer_id=?'.$suffix,$tenant);
    $q->execute([$tenant,$target['customer_id']]); $clients = $q->fetchAll(PDO::FETCH_ASSOC);
    if (count($clients) !== 1 || mp_house_reclaim_client_row_reserved($clients[0])) throw new MpCustomerMetadataException('customer_unavailable',403);
    $client = $clients[0];
    $binding = mp_managed_customer_identity_binding_lock($pdo,$tenant,$target['customer_id']);
    if ($binding === null || !mp_ca_identity_slug($binding['identity_tenant_slug'] ?? null)) throw new MpCustomerMetadataException('customer_unavailable',403);
    $role = $actor['raw_role'];
    if ($target['access'] === null) {
        if ($actor['home'] !== $binding['identity_tenant_slug'] || !in_array($role,['client_owner','client_admin'],true)) throw new MpCustomerMetadataException('not_permitted',403);
    } else {
        $q = tenant_prepare($pdo,'SELECT * FROM customer_subject_access WHERE tenant_id=? AND client_id=? AND customer_id=? AND reference=?'.$suffix,$tenant);
        $q->execute([$tenant,(int)$client['id'],$target['customer_id'],$target['access']['reference']]); $grant = $q->fetch(PDO::FETCH_ASSOC);
        if (!$grant || $grant['status'] !== 'active' || (int)$grant['generation'] !== $target['access']['generation']
            || $grant['issuer_subject'] !== $actor['subject'] || $grant['identity_tenant_slug'] !== $actor['home']
            || $grant['identity_role'] !== $actor['raw_role'] || !in_array($grant['customer_role'],['client_owner','client_admin'],true)) throw new MpCustomerMetadataException('not_permitted',403);
        $role = $grant['customer_role'];
    }
    $projection = mp_customer_metadata_projection($pdo,$providerActor,$target['customer_id']);
    if (!$projection['client_exists'] || $projection['current']['status'] !== 'active') throw new MpCustomerMetadataException('customer_unavailable',403);
    // Original creation was actually acknowledged; only later display-name delivery can be pending.
    foreach (['managed_customer_outbox','managed_customer_identity_outbox'] as $table) {
        $q = $table === 'managed_customer_outbox'
            ? tenant_prepare($pdo,'SELECT delivered_at FROM managed_customer_outbox WHERE tenant_id=? AND suite_customer_id=? AND source_version=1',$tenant)
            : tenant_prepare($pdo,'SELECT delivered_at FROM managed_customer_identity_outbox WHERE tenant_id=? AND suite_customer_id=? AND source_version=1',$tenant);
        $q->execute([$tenant,$target['customer_id']]);
        if (!$q->fetchColumn()) throw new MpCustomerMetadataException('customer_unavailable',403);
    }
    try {
        mp_managed_customer_identity_assert_bound_event($pdo,$tenant,$binding,$projection['events'][0]);
        mp_managed_customer_identity_assert_bound_event($pdo,$tenant,$binding,$projection['current']);
    } catch (TenantLifecycleInvalid) { throw new MpCustomerMetadataException('projection_unavailable'); }
    return ['context'=>['provider_slug'=>$target['provider_slug'],'provider_suite_tenant_id'=>$providerSuiteId,'customer_id'=>$target['customer_id'],
        'identity_tenant_slug'=>$binding['identity_tenant_slug'],'role'=>$role,'access'=>$target['access']],
        'current'=>mp_client_company_value($projection['current']),'client_id'=>(int)$client['id'],
        'provider_actor'=>$providerActor];
}

function mp_client_company_value(array $event): array
{ return ['name'=>$event['display_name'],'status'=>$event['status'],'source_version'=>$event['source_version']]; }

function mp_client_company_event(array $actor, array $r): string
{
    $scope = [MP_CLIENT_COMPANY_CONTRACT,$actor['issuer'],$actor['subject'],$r['target']['provider_slug'],$r['target']['customer_id'],$r['intent_id']];
    $hex = substr(hash('sha256',json_encode($scope,JSON_THROW_ON_ERROR)),0,32);
    $hex[12]='4'; $hex[16]=dechex((hexdec($hex[16]) & 3) | 8);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function mp_client_company_receipt(PDO $pdo, array $actor, array $r, array $bound): ?array
{
    $tid=$bound['provider_actor']['tenant_id']; $slug=$r['target']['provider_slug'];
    $row=mp_managed_customer_event_row($pdo,$tid,mp_client_company_event($actor,$r));
    if ($row === null) return null;
    $event=mp_managed_customer_event_from_outbox_row($row,$tid,$slug);
    $previous=mp_managed_customer_event_for_sequence($pdo,$tid,$r['target']['customer_id'],$r['expected_version']);
    if ($previous === null) throw new MpCustomerMetadataException('intent_conflict',409);
    $before=mp_managed_customer_event_from_outbox_row($previous,$tid,$slug);
    if ($event['customer_id'] !== $r['target']['customer_id'] || $event['source_version'] !== $r['expected_version']+1
        || $event['display_name'] !== $r['name'] || $event['status'] !== 'active'
        || $before['display_name'] !== $r['expected_name'] || $before['status'] !== 'active') throw new MpCustomerMetadataException('intent_conflict',409);
    return ['event_id'=>$event['event_id']]+mp_client_company_value($event);
}

/** Existing active-tenant lock serializes lifecycle, CSA changes and the canonical CAS. */
function mp_client_company_target(PDO $pdo, string $token, array $actor, array $r, ?array $testFeed): array
{
    $q=$pdo->prepare("SELECT id FROM tenants WHERE slug=? AND status='active'");
    $q->execute([$r['target']['provider_slug']]); $tid=(int)$q->fetchColumn();
    if ($tid<1) throw new MpCustomerMetadataException('customer_unavailable',403);
    return tenant_scope($tid,static function()use($pdo,$token,$actor,$r,$testFeed,$tid):array {
        return mp_active_tenant_write($pdo,$tid,static function(PDO $write)use($token,$actor,$r,$testFeed,$tid):array {
            if (mp_client_company_actor($token,$testFeed)!==$actor) throw new MpCustomerMetadataException('scope_changed',409);
            $bound=mp_client_company_context($write,$actor,$r['target'],$tid);
            $receipt=null;
            if (in_array($r['action'],['mutate','receipt'],true)) $receipt=mp_client_company_receipt($write,$actor,$r,$bound);
            if ($r['action']==='mutate' && $receipt===null) {
                if ($bound['current']!==['name'=>$r['expected_name'],'status'=>'active','source_version'=>$r['expected_version']]) throw new MpCustomerMetadataException('state_changed',409);
                $eventId=mp_client_company_event($actor,$r);
                try {
                    $event=mp_managed_customer_identity_update_metadata($write,$tid,$bound['client_id'],$r['expected_version'],
                        $r['expected_name'],'active',$r['name'],'active',$eventId);
                } catch (TenantLifecycleInvalid) { throw new MpCustomerMetadataException('state_changed',409); }
                $detail=json_encode(['contract'=>MP_CLIENT_COMPANY_CONTRACT,'issuer'=>$actor['issuer'],'subject'=>$actor['subject'],
                    'customer_id'=>$r['target']['customer_id'],'intent_id'=>$r['intent_id'],'event_id'=>$eventId],JSON_THROW_ON_ERROR);
                if (mb_strlen($detail,'UTF-8')>512) throw new MpCustomerMetadataException('audit_unavailable');
                try { mp_audit_write($write,$tid,null,null,'client_company_changed',$detail,null,true); }
                catch(Throwable) { throw new MpCustomerMetadataException('audit_unavailable'); }
                $receipt=['event_id'=>$eventId]+mp_client_company_value($event);
                $bound=mp_client_company_context($write,$actor,$r['target'],$tid);
            }
            if (mp_client_company_actor($token,$testFeed)!==$actor) throw new MpCustomerMetadataException('scope_changed',409);
            $reply=['ok'=>true,'contract'=>MP_CLIENT_COMPANY_CONTRACT,'actor_subject'=>$actor['subject'],'read_at'=>time(),
                'context'=>$bound['context'],'current'=>$bound['current']];
            return $r['action']==='read' ? $reply+['read_nonce'=>$r['read_nonce']] : $reply+['intent_id'=>$r['intent_id'],'receipt'=>$receipt];
        });
    });
}

function mp_client_company_dispatch(PDO $pdo, string $token, array $request, ?array $testFeed = null): array
{
    $r=mp_client_company_request($request); $actor=mp_client_company_actor($token,$testFeed);
    if ($actor['subject']!==$r['expected_subject']) throw new MpCustomerMetadataException('sign_in',401);
    if ($pdo->inTransaction()) throw new MpCustomerMetadataException('projection_unavailable');
    tenant_mode($pdo);
    if ($r['action']!=='access_list') return mp_client_company_target($pdo,$token,$actor,$r,$testFeed);
    $items=[];
    // Global registry is candidate discovery only. Every customer/grant query remains explicitly tenant-scoped.
    $providers=$pdo->query("SELECT id,slug FROM tenants WHERE status='active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    foreach($providers as $provider) {
        $tid=(int)$provider['id'];
        $targets=tenant_scope($tid,static function()use($pdo,$actor,$provider,$tid):array {
            $targets=[];
            if(in_array($actor['raw_role'],['client_owner','client_admin'],true)) {
                $q=tenant_prepare($pdo,'SELECT suite_customer_id FROM managed_customer_identity_bindings WHERE tenant_id=? AND identity_tenant_slug=?',$tid);
                $q->execute([$tid,$actor['home']]);
                foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id) $targets[]=['provider_slug'=>$provider['slug'],'customer_id'=>$id,'access'=>null];
            }
            $q=tenant_prepare($pdo,"SELECT customer_id,reference,generation FROM customer_subject_access WHERE tenant_id=? AND issuer_subject=? AND identity_tenant_slug=? AND identity_role=? AND status='active' AND customer_role IN ('client_owner','client_admin') ORDER BY reference",$tid);
            $q->execute([$tid,$actor['subject'],$actor['home'],$actor['raw_role']]);
            while($g=$q->fetch(PDO::FETCH_ASSOC)) $targets[]=['provider_slug'=>$provider['slug'],'customer_id'=>$g['customer_id'],'access'=>['reference'=>$g['reference'],'generation'=>(int)$g['generation']]];
            return $targets;
        });
        foreach($targets as $target) {
            try { $reply=mp_client_company_target($pdo,$token,$actor,['action'=>'read','target'=>$target,'read_nonce'=>$r['read_nonce']],$testFeed); }
            catch(MpCustomerMetadataException $e) { if(in_array($e->reason,['customer_unavailable','not_permitted'],true)) continue; throw $e; }
            $items[]=$reply['context']+['name'=>$reply['current']['name'],'source_version'=>$reply['current']['source_version']];
            if(count($items)>50) throw new MpCustomerMetadataException('discovery_unavailable');
        }
    }
    if(mp_client_company_actor($token,$testFeed)!==$actor) throw new MpCustomerMetadataException('scope_changed',409);
    return ['ok'=>true,'contract'=>MP_CLIENT_COMPANY_CONTRACT,'actor_subject'=>$actor['subject'],'read_at'=>time(),'read_nonce'=>$r['read_nonce'],'items'=>$items];
}
