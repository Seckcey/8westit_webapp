<?php
/** Closed customer-order service contracts. No staff actor or provider credential. */
declare(strict_types=1);
require_once __DIR__.'/customer_portal.php';
require_once __DIR__.'/security_gateway.php';

const MP_CSO_OFFER = 'secure-plus-v1';
const MP_CSO_CM_PATH = '/api/integrations/milepost/customer-orders';
const MP_CSO_STAGES = ['approved','company_creating','company_created','company_ready','package_creating',
    'package_created','ready','unknown','rejected','needs_review'];
// Coastmark's closed 24-field H10 claim assertion, in its fixed order (ASSERTION_FIELDS).
const MP_CSO_ASSERTION_FIELDS = ['version','issuer','audience','purpose','key_id','tenant_key','customer_id','identity_tenant_slug',
    'allocation_id','allocation_request_key','allocation_revision','claim_state','protection_resource_id','resource_evidence_revision',
    'agent_id','device_identity_sha256','benefit_source','order_reference','order_request_key','receipt_sha256','issued_at','expires_at',
    'nonce','signature'];
// Coastmark's closed 12-field association (ASSOCIATION_FIELDS), in its fixed order.
const MP_CSO_ASSOCIATION_FIELDS = ['association_reference','association_request_key','order_reference','order_request_key','receipt_sha256',
    'allocation_id','allocation_request_key','allocation_revision','protection_resource_id','resource_evidence_revision',
    'claim_assertion_sha256','created_at'];

function mp_cso_hex(mixed $value, int $length=64): bool
{ return is_string($value) && strlen($value)===$length && preg_match('/^[a-f0-9]+$/D',$value)===1; }

function mp_cso_time(mixed $value): ?int
{
    if (!is_string($value) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D',$value)!==1) return null;
    $at=strtotime($value);
    return $at!==false && gmdate('Y-m-d\TH:i:s\Z',$at)===$value ? $at : null;
}

function mp_cso_digest(array $value): string
{ return hash('sha256',json_encode($value,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)); }

function mp_cso_same_scope(mixed $value,array $scope): bool
{
    if (!is_array($value) || !suite_revocation_exact_keys($value,array_keys($scope))) return false;
    foreach ($scope as $key=>$expected) if ($value[$key]!==$expected) return false;
    return true;
}

/** Go execution receipts retain subsecond observations; commercial times are seconds. */
function mp_cso_observation(mixed $value): ?int
{
    if (!is_string($value) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,9})?Z$/D',$value)!==1) return null;
    return mp_cso_time(substr($value,0,19).'Z');
}

function mp_cso_fail(string $reason='order_evidence_unavailable',int $status=409): never
{ throw new CustomerPortalRefused($reason,$status); }

function mp_cso_config(?array $raw=null): array
{
    $raw ??= (array)cfg('customer_security_orders',[]);
    if (($raw['enabled']??false)!==true || ($raw['tenant_key']??'')!=='8west') mp_cso_fail('orders_unavailable',503);
    $gateway=$raw['gateway']??null; $coastmark=$raw['coastmark']??null;
    if (!is_array($gateway) || !is_array($coastmark)) mp_cso_fail('orders_unavailable',503);
    foreach ([$gateway,$coastmark] as $service) {
        $origin=$service['origin']??null; $secret=$service['secret']??null;
        $parts=is_string($origin)?parse_url($origin):false;
        if (!is_array($parts) || preg_match('/[\x00-\x20\x7f]/',$origin) || ($parts['scheme']??'')!=='https' || empty($parts['host'])
            || !filter_var($parts['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
            || isset($parts['user'],$parts['pass']) || array_intersect(['user','pass','query','fragment'],array_keys($parts))!==[]
            || ($parts['path']??'')!=='' || isset($parts['port'])
            || !is_string($secret) || strlen($secret)<32 || strlen($secret)>256 || preg_match('/[\x00-\x20\x7f]/',$secret)) {
            mp_cso_fail('orders_unavailable',503);
        }
    }
    if (!is_string($gateway['key_id']??null) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/D',$gateway['key_id'])!==1
        || hash_equals($gateway['secret'],$coastmark['secret'])) mp_cso_fail('orders_unavailable',503);
    // The new two channels cannot inherit an existing reader, staff mutation or
    // customer-portal secret merely because their feature gate is enabled.
    $existing=(array)cfg('security_gateway',[]);
    $prior=[cfg('customer_portal',[])['secret']??''];
    foreach ($existing as $key=>$value) if (str_contains((string)$key,'secret') && is_string($value)) $prior[]=$value;
    foreach ($prior as $secret) foreach ([$gateway['secret'],$coastmark['secret']] as $new) {
        if ($secret!=='' && hash_equals($secret,$new)) mp_cso_fail('orders_unavailable',503);
    }
    return ['enabled'=>true,'tenant_key'=>'8west','gateway'=>$gateway,'coastmark'=>$coastmark];
}

const MP_CSO_PHYSICAL_CONTRACT = 'milepost-commercial-physical-sidecar-v1';

/** The separately authenticated physical sidecar channel. OFF (null) unless explicitly enabled;
 * its key must differ from the commercial Gateway, Coastmark, portal and staff secrets, and from the
 * benefit bridge, benefit Gateway and member-selector keys as the actual bytes each channel uses. */
function mp_cso_physical_config(array $config,?array $raw=null): ?array
{
    $raw ??= (array)(cfg('customer_security_orders',[])['physical_binding']??[]);
    if (($raw['enabled']??false)!==true) return null;
    $keyId=$raw['key_id']??null; $secret=$raw['secret']??null;
    if (!is_string($keyId) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/D',$keyId)!==1 || $keyId===$config['gateway']['key_id']
        || !is_string($secret) || strlen($secret)<32 || strlen($secret)>256 || preg_match('/[\x00-\x20\x7f]/',$secret)
        || hash_equals($config['gateway']['secret'],$secret) || hash_equals($config['coastmark']['secret'],$secret)) mp_cso_fail('orders_unavailable',503);
    $prior=[cfg('customer_portal',[])['secret']??''];
    foreach ((array)cfg('security_gateway',[]) as $key=>$value) if (str_contains((string)$key,'secret') && is_string($value)) $prior[]=$value;
    foreach ($prior as $old) if ($old!=='' && hash_equals($old,$secret)) mp_cso_fail('orders_unavailable',503);
    // This raw key against the configured benefit and selector material: the benefit Gateway keys with its raw
    // literal; the bridge and the selector key with their hex decoding, so their literals and decoded bytes count.
    $protection=(array)cfg('customer_protection',[]);
    $benefit=[(string)(((array)($protection['gateway']??[]))['secret']??'')];
    foreach ([(string)($protection['bridge_key']??''),(string)(((array)cfg('customer_member_selection',[]))['hmac_secret']??'')] as $hex) {
        $benefit[]=$hex;
        if (preg_match('/^[a-f0-9]{64}$/D',$hex)===1) $benefit[]=(string)hex2bin($hex);
    }
    foreach ($benefit as $old) if ($old!=='' && hash_equals($old,$secret)) mp_cso_fail('orders_unavailable',503);
    return ['origin'=>$config['gateway']['origin'],'key_id'=>$keyId,'secret'=>$secret];
}

/** Scope is derived from the authenticated customer binding and current agent. */
function mp_cso_scope(array $scope,array $agent): array
{
    if (($scope['provider_slug']??'')!=='8west' || !in_array($scope['role']??'',MP_CP_WRITE_ROLES,true)
        || !suite_revocation_subject_valid($scope['subject']??null) || !suite_session_version_valid($scope['session_version']??null)
        || !mp_security_gateway_reference_valid($scope['customer_id']??null,'customer')
        || !is_string($scope['identity_tenant_slug']??null) || preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$scope['identity_tenant_slug'])!==1
        || (int)($scope['tenant_id']??0)<1 || (int)($scope['client_id']??0)<1
        || (int)($agent['tenant_id']??0)!==(int)$scope['tenant_id'] || (int)($agent['client_id']??0)!==(int)$scope['client_id']
        || (int)($agent['id']??0)<1 || !is_string($agent['agent_uid']??null)
        || preg_match('/^[a-f0-9-]{36}$/Di',$agent['agent_uid'])!==1) mp_cso_fail('order_authorization_changed');
    return ['tenant_key'=>'8west','customer_id'=>$scope['customer_id'],'identity_tenant_slug'=>$scope['identity_tenant_slug'],
        'subject'=>$scope['subject'],'session_version'=>$scope['session_version'],'role'=>$scope['role'],
        'agent_id'=>(int)$agent['id'],'device_identity_sha256'=>hash('sha256',strtolower($agent['agent_uid']))];
}

/** One request only. Unknown transport outcomes are returned for reconciliation;
 * callers must not generate a new intent or retry a provider write here. */
function mp_cso_request(array $config,string $service,string $action,array $scope,array $input,?callable $transport=null): array
{
    if (($scope['tenant_key']??'')!=='8west' || !mp_security_gateway_reference_valid($scope['customer_id']??null,'customer')) mp_cso_fail();
    $stamp=(string)time(); $nonce=bin2hex(random_bytes(16));
    if ($service==='coastmark' && in_array($action,['quote','accept','status','resolve','associate'],true)) {
        $keys=match($action) {'quote'=>['request_key','offer_code','fulfillment_spec_sha256'],'accept'=>['request_key','reference','quote_hash'],'status'=>['reference'],'resolve'=>['request_key'],
            'associate'=>['association_request_key','order_reference','order_request_key','receipt_sha256','claim_assertion']};
        if (!suite_revocation_exact_keys($input,$keys)) mp_cso_fail('invalid_request',400);
        $path=MP_CSO_CM_PATH;
        // Only the association is version 2 (exact ENVELOPE/INPUT); every existing action keeps version 1.
        $body=json_encode(['version'=>$action==='associate'?2:1,'action'=>$action,'scope'=>$scope,'input'=>$input],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $preimage="milepost-customer-orders-v1\nPOST\n".$path."\n".$stamp."\n".$nonce."\n".hash('sha256',$body);
        $headers=['X-Order-Timestamp: '.$stamp,'X-Order-Nonce: '.$nonce,
            'X-Order-Signature: '.hash_hmac('sha256',$preimage,$config[$service]['secret'])];
        $limit=4096;
    } elseif ($service==='gateway' && in_array($action,['plan','fulfill','status','validate-installation','installation-evidence','installation-link','replan','authorize-existing','activation-status','association-assertion'],true)) {
        if (!suite_revocation_exact_keys($input,$action==='plan'?[]:['plan_reference','receipt'])) mp_cso_fail('invalid_request',400);
        $path='/v1/tenants/8west/customers/'.$scope['customer_id'].'/security-orders/'.$action;
        $body=json_encode(['scope'=>$scope]+$input,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $headers=['X-8West-Key-Id: '.$config[$service]['key_id'],'X-8West-Timestamp: '.$stamp,'X-8West-Nonce: '.$nonce,
            'X-8West-Signature: '.mp_security_gateway_sign($config[$service]['secret'],'POST',$path,$stamp,$nonce,$body)];
        $limit=16384;
    } else mp_cso_fail('invalid_request',400);
    if (strlen($body)>$limit) mp_cso_fail('invalid_request',400);
    $headers[]='Content-Type: application/json'; $headers[]='Accept: application/json';
    $timeout=$service==='gateway' && in_array($action,['plan','fulfill','installation-evidence','installation-link','replan','authorize-existing'],true)?65:15;
    $maxBytes=$action==='installation-evidence'?1048576:32768;
    try { $r=($transport??'mp_security_gateway_transport')($config[$service]['origin'].$path,$headers,$timeout,$maxBytes,'POST',$body); }
    catch (Throwable) { mp_cso_fail('order_service_unavailable',503); }
    if (!is_array($r) || ($r['error']??null)!=='' || ($r['status']??null)!==200
        || !is_string($r['body']??null) || strlen($r['body'])>$maxBytes) mp_cso_fail('order_service_unavailable',503);
    try { $data=json_decode($r['body'],true,16,JSON_THROW_ON_ERROR); }
    catch (JsonException) { mp_cso_fail(); }
    if (!is_array($data) || array_is_list($data)) mp_cso_fail();
    return $data;
}

function mp_cso_plan(array $r,array $scope,int $now,?array $recovery=null): array
{
    $p=$r['plan']??null;
    if (!suite_revocation_exact_keys($r,['plan']) || !is_array($p)
        || !suite_revocation_exact_keys($p,array_merge(['version','reference','scope','profile','company_name','company_ref','mapping_revision',
            'create_company','package','package_ref','package_facts_hash','create_package','provider_fingerprint','observed_at','expires_at','hash'],$recovery===null?[]:['recovery']))
        || $p['version']!==1 || !mp_cso_hex($p['reference'],32) || $p['scope']!==$scope || $p['profile']!=='secure-plus-windows-v1'
        || $p['company_name']!=='8 West '.$scope['customer_id'] || !mp_cso_hex($p['hash']) || !mp_cso_hex($p['provider_fingerprint'])
        || !is_bool($p['create_company']) || !is_bool($p['create_package'])
        || ($observed=mp_cso_time($p['observed_at']))===null || ($expires=mp_cso_time($p['expires_at']))===null
        || $observed>$now || $expires<=$now || $expires-$observed>600 || $expires<=$observed) mp_cso_fail();
    if ($recovery!==null) {
        $lineage=$p['recovery'];
        if (!is_array($lineage) || !suite_revocation_exact_keys($lineage,['version','order_reference','receipt_sha256','original_plan_reference','previous_plan_reference'])
            || $lineage['version']!==1 || !mp_cso_hex($lineage['previous_plan_reference'],32)
            || $lineage['order_reference']!==$recovery['commercial_reference'] || $lineage['receipt_sha256']!==$recovery['commercial_receipt_hash']
            || $lineage['original_plan_reference']!==$recovery['plan_reference']) mp_cso_fail();
    }
    if ($p['create_company'] ? ($p['company_ref']!=='' || $p['mapping_revision']!==0 || !$p['create_package'])
        : (!mp_security_gateway_reference_valid($p['company_ref'],'company') || $p['mapping_revision']!==1)) mp_cso_fail();
    if ($p['create_package'] ? ($p['package_ref']!=='' || $p['package_facts_hash']!=='')
        : (!mp_security_gateway_reference_valid($p['package_ref'],'package') || !mp_cso_hex($p['package_facts_hash']))) mp_cso_fail();
    $package=$p['package'];
    if (!is_array($package) || !suite_revocation_exact_keys($package,['name','description','modules','remove_competitors','scan_before_install'])
        || $package['name']!=='8 West Secure Plus '.$scope['customer_id']
        || $package['description']!=='Customer-approved Secure Plus for managed Windows computers'
        || $package['remove_competitors']!==false || $package['scan_before_install']!==true || !is_array($package['modules'])) mp_cso_fail();
    $modules=['antimalware','advancedThreatControl','advancedAntiExploit','networkAttackDefense','firewall','contentControl','deviceControl','edrSensor'];
    if (!suite_revocation_exact_keys($package['modules'],$modules)) mp_cso_fail();
    foreach ($modules as $name) if ($package['modules'][$name]!==($name!=='deviceControl')) mp_cso_fail();
    return $p;
}

/** Restore canonical key order after MySQL JSON storage, then verify its digest. */
function mp_cso_quote(array $q,array $scope,string $planHash,int $planObserved,int $planExpiry): array
{
    if (!suite_revocation_exact_keys($q,['version','reference','scope','offer','fulfillment_spec_sha256','created_at','expires_at','quote_hash'])
        || $q['version']!==1 || !mp_cso_hex($q['reference'],32) || !mp_cso_same_scope($q['scope'],$scope)
        || !mp_cso_hex($q['quote_hash']) || !hash_equals($planHash,(string)$q['fulfillment_spec_sha256'])
        || ($created=mp_cso_time($q['created_at']))===null || ($expires=mp_cso_time($q['expires_at']))===null
        || $created<$planObserved || $expires<=$created || $expires-$created>600 || $created>=$planExpiry) mp_cso_fail();
    $offer=$q['offer'];
    if (!is_array($offer) || !suite_revocation_exact_keys($offer,['code','name','unit_price_cents','currency','billing_interval','quantity','terms_version','terms','terms_sha256'])
        || $offer['code']!==MP_CSO_OFFER || $offer['name']!=='Secure Plus' || $offer['unit_price_cents']!==1500 || $offer['currency']!=='USD'
        || $offer['billing_interval']!=='month' || $offer['quantity']!==1 || $offer['terms_version']!=='2026-10-03-v1'
        || !is_string($offer['terms']) || strlen($offer['terms'])<1 || strlen($offer['terms'])>2048 || preg_match('/[\x00-\x1f\x7f]/',$offer['terms'])
        || !mp_cso_hex($offer['terms_sha256']) || !hash_equals(hash('sha256',$offer['terms']),$offer['terms_sha256'])) mp_cso_fail();
    $orderedOffer=[];
    foreach (['code','name','unit_price_cents','currency','billing_interval','quantity','terms_version','terms','terms_sha256'] as $key) $orderedOffer[$key]=$offer[$key];
    $canonical=['version'=>1,'reference'=>$q['reference'],'scope'=>$scope,'offer'=>$orderedOffer,
        'fulfillment_spec_sha256'=>$planHash,'created_at'=>$q['created_at'],'expires_at'=>$q['expires_at']];
    if (!hash_equals(mp_cso_digest($canonical),$q['quote_hash'])) mp_cso_fail();
    return $canonical+['quote_hash'=>$q['quote_hash']];
}

/** The signature is forwarded in memory to Gateway; never persist this array. */
function mp_cso_receipt(array $response,array $quote,?string $orderRef=null): array
{
    $r=$response['order']??null;
    if (!suite_revocation_exact_keys($response,['ok','state','order','fulfillment_authorized']) || $response['ok']!==true
        || $response['state']!=='accepted' || !is_bool($response['fulfillment_authorized']) || !is_array($r)
        || !suite_revocation_exact_keys($r,['version','reference','state','accepted_at','quote','receipt_sha256','signature'])
        || $r['version']!==1 || $r['state']!=='accepted' || !mp_cso_hex($r['reference'],32) || ($orderRef!==null && $r['reference']!==$orderRef)
        || !is_array($r['quote']) || $r['quote']!=$quote || !mp_cso_hex($r['receipt_sha256']) || !mp_cso_hex($r['signature'])
        || ($accepted=mp_cso_time($r['accepted_at']))===null || $accepted<mp_cso_time($quote['created_at']) || $accepted>=mp_cso_time($quote['expires_at'])) mp_cso_fail();
    $canonical=['version'=>1,'reference'=>$r['reference'],'state'=>'accepted','accepted_at'=>$r['accepted_at'],'quote'=>$quote];
    if (!hash_equals(mp_cso_digest($canonical),$r['receipt_sha256'])) mp_cso_fail();
    return $canonical+['receipt_sha256'=>$r['receipt_sha256'],'signature'=>$r['signature']];
}

function mp_cso_operation(array $r,string $orderRef): array
{
    $o=$r['operation']??null;
    if (!suite_revocation_exact_keys($r,['operation']) || !is_array($o)
        || !mp_security_gateway_keys_exact($o,['reference','stage','created_at','updated_at'],['company_ref','package_ref','package_facts_hash','error_code'])
        || $o['reference']!==$orderRef || !in_array($o['stage'],MP_CSO_STAGES,true)
        || mp_cso_observation($o['created_at'])===null || mp_cso_observation($o['updated_at'])===null) mp_cso_fail();
    foreach (['company_ref'=>'company','package_ref'=>'package'] as $key=>$type) if (isset($o[$key]) && !mp_security_gateway_reference_valid($o[$key],$type)) mp_cso_fail();
    if (isset($o['package_facts_hash']) && !mp_cso_hex($o['package_facts_hash'])) mp_cso_fail();
    if (isset($o['error_code']) && !in_array($o['error_code'],['creation_outcome_unknown','provider_rejected_creation','company_name_exists','package_name_exists'],true)) mp_cso_fail();
    if ($o['stage']==='ready' && (!isset($o['company_ref'],$o['package_ref'],$o['package_facts_hash']))) mp_cso_fail();
    return $o;
}

/** A canonical positive decimal string no larger than $max: no sign, leading zero, fraction or overflow. */
function mp_cso_canonical_decimal(mixed $value,string $max): bool
{
    return is_string($value) && preg_match('/^[1-9][0-9]*$/D',$value)===1
        && (strlen($value)<strlen($max) || (strlen($value)===strlen($max) && strcmp($value,$max)<=0));
}

/**
 * Coastmark's associate answer for ONE original association key: the exact six-key response,
 * the exact 12-field association with decimal-string revisions and an int64 UNIX-second
 * created_at, and the ORIGINAL signed order. The order is validated by the same receipt helper
 * as status and must then equal, byte for byte, the receipt status returned in this call: an
 * unchanged receipt hash alone is not the original order. claim_assertion_sha256 is
 * Coastmark's FIRST accepted assertion; it is only shape-checked here, and the finalizer
 * resolves it to the retained original. A refusal leaves the caller's association pending.
 */
function mp_cso_association_answer(array $answer,array $receipt,array $quote,array $expected): array
{
    $d=$answer['association']??null;
    if (!suite_revocation_exact_keys($answer,['ok','version','state','association','order','fulfillment_authorized']) || $answer['ok']!==true
        || $answer['version']!==2 || $answer['state']!=='associated' || $answer['fulfillment_authorized']!==false
        || !is_array($answer['order']) || !is_array($d) || array_keys($d)!==MP_CSO_ASSOCIATION_FIELDS) mp_cso_fail();
    $order=mp_cso_receipt(['ok'=>true,'state'=>'accepted','order'=>$answer['order'],'fulfillment_authorized'=>false],$quote,$receipt['reference']);
    if ($order!==$receipt || $answer['order']!==$receipt) mp_cso_fail();
    foreach (['association_reference','association_request_key','order_reference','order_request_key','allocation_id',
        'allocation_request_key','protection_resource_id'] as $field) if (!mp_cso_hex($d[$field],32)) mp_cso_fail();
    if (!mp_cso_hex($d['receipt_sha256']) || !mp_cso_hex($d['claim_assertion_sha256'])
        || !mp_cso_canonical_decimal($d['allocation_revision'],'18446744073709551615')
        || !mp_cso_canonical_decimal($d['resource_evidence_revision'],'18446744073709551615')
        || !mp_cso_canonical_decimal($d['created_at'],(string)PHP_INT_MAX)) mp_cso_fail();
    foreach ($expected as $field=>$value) if ($d[$field]!==$value) mp_cso_fail();
    return $d;
}
