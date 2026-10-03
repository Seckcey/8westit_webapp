<?php
/** Separate signed customer mobile channel. No desktop impersonation or device commands. */
declare(strict_types=1);
require_once __DIR__.'/customer_portal.php';
require_once __DIR__.'/android_management_workflows.php';
require_once __DIR__.'/intune_management.php';
require_once __DIR__.'/mobile_capabilities.php';

const MP_MOBILE_PATH = '/api/svc/customer_mobile.php';
const MP_MOBILE_CONTEXT = 'safeharbor-customer-mobile-v1';

function mp_mobile_preimage(string $timestamp, string $nonce, string $body): string
{ return MP_MOBILE_CONTEXT."\nPOST\n".MP_MOBILE_PATH."\n".$timestamp."\n".$nonce."\n".hash('sha256', $body); }

function mp_mobile_auth(PDO $pdo, array $config, string $body, array $server, int $now): void
{
    $ts = $server['HTTP_X_PORTAL_TIMESTAMP'] ?? null; $nonce = $server['HTTP_X_PORTAL_NONCE'] ?? null;
    $sig = $server['HTTP_X_PORTAL_SIGNATURE'] ?? null;
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST' || ($server['REQUEST_URI'] ?? '') !== MP_MOBILE_PATH
        || strlen($body) > 4096 || !is_string($ts) || preg_match('/^[0-9]{10}$/D', $ts) !== 1 || abs($now-(int)$ts) > 60
        || !is_string($nonce) || preg_match('/^[a-f0-9]{32}$/D', $nonce) !== 1
        || !is_string($sig) || preg_match('/^[a-f0-9]{64}$/D', $sig) !== 1
        || !hash_equals(hash_hmac('sha256', mp_mobile_preimage($ts, $nonce, $body), $config['secret']), $sig)) {
        throw new CustomerPortalRefused('service_authentication', 401);
    }
    try { $pdo->prepare('INSERT INTO service_nonces (nonce) VALUES (?)')->execute([$nonce]); }
    catch (PDOException $e) {
        if ($e->getCode() === '23000') throw new CustomerPortalRefused('service_replay', 401);
        throw $e;
    }
}

function mp_mobile_request(string $body): array
{
    try { $r = json_decode($body, true, 12, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new CustomerPortalRefused('invalid_request', 400); }
    if (!is_array($r) || !suite_revocation_exact_keys($r, ['action','scope','input']) || !is_array($r['input'])
        || !in_array($r['action'], ['devices','enrollment_plan','support'], true)) throw new CustomerPortalRefused('invalid_request', 400);
    // Reuse the canonical immutable customer/subject/session/role validator without widening its action enum.
    $validated = mp_cp_request(json_encode(['action'=>'devices','scope'=>$r['scope'],'input'=>['after'=>0]], JSON_THROW_ON_ERROR));
    $keys = match ($r['action']) { 'enrollment_plan'=>['platform','ownership'], 'support'=>['reference'], default=>['offset'] };
    if (!suite_revocation_exact_keys($r['input'], $keys)) throw new CustomerPortalRefused('invalid_request', 400);
    if ($r['action'] === 'devices' && (!is_int($r['input']['offset']) || $r['input']['offset'] < 0 || $r['input']['offset'] > 1500)) {
        throw new CustomerPortalRefused('invalid_request', 400);
    }
    if ($r['action'] === 'enrollment_plan' && (!in_array($r['input']['platform'], ['android','ios','macos'], true)
        || !in_array($r['input']['ownership'], ['personal','company'], true))) throw new CustomerPortalRefused('invalid_request', 400);
    if ($r['action'] === 'support' && (!is_string($r['input']['reference'])
        || preg_match('/^(android|intune):[a-f0-9]{64}$/D', $r['input']['reference']) !== 1)) throw new CustomerPortalRefused('invalid_request', 400);
    return ['action'=>$r['action'], 'scope'=>$validated['scope'], 'input'=>$r['input']];
}

function mp_mobile_reference(array $scope, string $provider, string $binding, string $device, string $secret): string
{
    return $provider.':'.hash_hmac('sha256', json_encode([MP_MOBILE_CONTEXT, $scope['tenant_id'], $scope['client_id'],
        $scope['customer_id'], $provider, $binding, $device], JSON_THROW_ON_ERROR), $secret);
}

function mp_mobile_android(PDO $pdo, array $scope, string $secret): array
{
    if (!android_schema_available($pdo, $scope['tenant_id'])) return ['state'=>'setup_required','items'=>[]];
    $mappings = tenant_query($pdo, 'SELECT m.* FROM android_enterprise_mappings m
        JOIN clients c ON c.tenant_id=m.tenant_id AND c.id=m.client_id AND c.suite_customer_id=m.suite_customer_id
        WHERE m.tenant_id=? AND m.client_id=? AND m.suite_customer_id=? ORDER BY m.id LIMIT 2',
        [$scope['tenant_id'], $scope['client_id'], $scope['customer_id']], $scope['tenant_id'])->fetchAll(PDO::FETCH_ASSOC);
    if (count($mappings) !== 1 || !android_binding_matches_mapping(android_enterprise_binding($mappings[0]['binding_ref']), $mappings[0])) {
        return ['state'=>'setup_required','items'=>[]];
    }
    $mapping = $mappings[0];
    $rows = tenant_query($pdo, 'SELECT d.* FROM android_devices d
        WHERE d.tenant_id=? AND d.client_id=? AND d.mapping_id=? ORDER BY d.id LIMIT 501',
        [$scope['tenant_id'], $scope['client_id'], $mapping['id']], $scope['tenant_id'])->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > 500) return ['state'=>'inventory_limit','items'=>[]];
    $items = [];
    foreach ($rows as $r) {
        if (android_resource_name($r['resource_name'], $mapping['enterprise_name']) === null) throw new CustomerPortalRefused('service_unavailable', 503);
        $label = android_text($r['display_name'], 128) ?: trim(android_text($r['manufacturer'], 64).' '.android_text($r['model'], 64));
        $items[] = ['reference'=>mp_mobile_reference($scope, 'android', $mapping['enterprise_name'], $r['resource_name'], $secret),
            'label'=>$label ?: 'Android device', 'platform'=>'android', 'provider'=>'android', 'os_version'=>'',
            // PROFILE_OWNER alone does not prove BYOD: company-owned work profiles also exist.
            'ownership'=>'unknown', 'management'=>$r['management_mode'] === 'DEVICE_OWNER' ? 'fully_managed' : ($r['management_mode'] === 'PROFILE_OWNER' ? 'work_profile' : 'unknown'),
            'compliance'=>$r['policy_compliant'] === null ? 'unknown' : ((int)$r['policy_compliant'] === 1 ? 'compliant' : 'attention'),
            'last_reported_at'=>$r['last_status_report_at'] === null ? null : mp_intune_time(str_replace(' ', 'T', $r['last_status_report_at']).'Z'),
            'status'=>$r['inventory_state'] === 'missing' ? 'not_in_latest_report' : 'reported',
            'support'=>'guided', 'commands'=>[]];
    }
    return ['state'=>$mapping['last_sync_status'] === 'ok' ? 'connected' : 'report_unavailable', 'items'=>$items];
}

function mp_mobile_inventory(PDO $pdo, array $scope, string $secret, ?callable $transport = null): array
{
    $android = mp_mobile_android($pdo, $scope, $secret); $items = $android['items'];
    $binding = mp_intune_binding($scope, cfg('intune_management', [])); $intuneState = 'setup_required';
    if ($binding !== null) {
        try {
            foreach (mp_intune_devices($binding, dirname(APP_ROOT), $transport) as $r) {
                $items[] = ['reference'=>mp_mobile_reference($scope, 'intune', $binding['entra_tenant_id'], $r['id'], $secret),
                    'label'=>$r['label'], 'platform'=>$r['platform'], 'provider'=>'intune', 'os_version'=>$r['os_version'],
                    'ownership'=>$r['ownership'], 'management'=>$r['supervised'] ? 'supervised' : 'managed',
                    'compliance'=>$r['compliance'], 'last_reported_at'=>$r['last_reported_at'], 'status'=>'reported', 'support'=>'guided', 'commands'=>[]];
            }
            $intuneState = 'connected';
        } catch (IntuneUnavailable $e) { $intuneState = $e->reason; }
    }
    return ['providers'=>['android'=>$android['state'], 'intune'=>$intuneState], 'items'=>$items];
}

function mp_mobile_handle(PDO $pdo, array $config, array $request, ?callable $transport = null): array
{
    mp_cp_authorized($request['scope']); $scope = mp_cp_binding($pdo, $config, $request['scope']);
    $result = tenant_scope($scope['tenant_id'], static function () use ($pdo, $scope, $config, $request, $transport): array {
        if ($request['action'] === 'enrollment_plan') {
            $plan = mp_mobile_plan($request['input']['platform'], $request['input']['ownership']);
            $plan['state'] = 'administrator_setup_required';
            $plan['account_domain'] = null;
            if ($plan['platform'] !== 'android') {
                $binding=mp_intune_binding($scope,cfg('intune_management',[]));
                $review=$binding===null?null:mp_intune_enrollment_review($binding,$plan['method'],time());
                if($review!==null){
                    try{
                        mp_intune_devices($binding,dirname(APP_ROOT),$transport);
                        $plan['state']='ready_for_device_consent';$plan['account_domain']=$review['account_domain'];
                    }catch(IntuneUnavailable){/* Prerequisite evidence alone does not prove current provider access. */}
                }
            }
            // Readiness requires separately reviewed license/APNs/profile/domain evidence and live Graph access.
            // The device must still enroll through Intune; no inventory row is fabricated here.
            return $plan;
        }
        $inventory = mp_mobile_inventory($pdo, $scope, $config['secret'], $transport);
        if ($request['action'] === 'devices') {
            $offset = $request['input']['offset']; $total = count($inventory['items']);
            return ['providers'=>$inventory['providers'], 'items'=>array_slice($inventory['items'], $offset, 50),
                'next_offset'=>$offset + 50 < $total ? $offset + 50 : null];
        }
        foreach ($inventory['items'] as $item) {
            if (!hash_equals($item['reference'], $request['input']['reference'])) continue;
            return ['device'=>$item, 'steps'=>['Check that the device has an internet connection.',
                'Open the management app or work-profile settings and check for a sign-in or sync message.',
                'Share the reported status with support. Do not remove profiles, reset, or erase the device to troubleshoot.'],
                'commands'=>[], 'approval_required'=>true];
        }
        throw new CustomerPortalRefused('device_unavailable', 404);
    });
    if (mp_cp_binding($pdo, $config, $request['scope']) !== $scope) throw new CustomerPortalRefused('customer_unavailable');
    if($request['action']!=='enrollment_plan'){
        $returned=$request['action']==='devices'?$result['items']:[$result['device']];
        $androidReferences=array_column(array_filter($returned,static fn(array $r):bool=>$r['provider']==='android'),'reference');
        if($androidReferences!==[]){
            $fresh=tenant_scope($scope['tenant_id'],static fn():array=>mp_mobile_android($pdo,$scope,$config['secret']));
            if(array_diff($androidReferences,array_column($fresh['items'],'reference'))!==[])throw new CustomerPortalRefused('device_unavailable',404);
        }
    }
    mp_cp_authorized($request['scope']);
    return $result;
}
