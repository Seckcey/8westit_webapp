<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
$config=[];
$contractRoot=sys_get_temp_dir().'/mp-order-contract-'.bin2hex(random_bytes(6));
mkdir($contractRoot.'/lib',0700,true);mkdir($contractRoot.'/config',0700,true);
foreach(glob(__DIR__.'/../lib/*.php') as $file)copy($file,$contractRoot.'/lib/'.basename($file));
file_put_contents($contractRoot.'/config/config.php','<?php return [];');
register_shutdown_function(static function()use($contractRoot):void {
    foreach(['lib','config'] as $folder){foreach(glob($contractRoot.'/'.$folder.'/*') as $file)unlink($file);rmdir($contractRoot.'/'.$folder);}
    rmdir($contractRoot);
});
// Exercise the actual managed-provider/tenancy/bootstrap include graph without
// loading a workstation configuration or replacing the production cfg helper.
require_once $contractRoot.'/lib/customer_security_order_contract.php';
$GLOBALS['CONFIG']=&$config;
$count=0;
function check(bool $ok,string $message): void {
    $GLOBALS['count']++;
    if (!$ok) throw new RuntimeException($message);
}
function refused(callable $fn,string $message): void {
    try { $fn(); } catch (CustomerPortalRefused) { check(true,$message); return; }
    check(false,$message);
}
$receipt=json_decode(file_get_contents(__DIR__.'/fixtures/customer_orders/coastmark_secure_plus_v1.json'),true,16,JSON_THROW_ON_ERROR);
$scope=$receipt['quote']['scope']; $quote=$receipt['quote'];
$created=mp_cso_time($quote['created_at']); $expiry=mp_cso_time($quote['expires_at']);
check(mp_cso_quote($quote,$scope,$quote['fulfillment_spec_sha256'],$created,$expiry)===$quote,'real Coastmark quote contract');
$response=['ok'=>true,'state'=>'accepted','order'=>$receipt,'fulfillment_authorized'=>true];
check(mp_cso_receipt($response,$quote)===$receipt,'actual synthetic PHP/Go receipt unchanged');
$shuffled=$quote; $shuffled['scope']=array_reverse($scope,true); $shuffled['offer']=array_reverse($quote['offer'],true);
check(mp_cso_quote($shuffled,$scope,$quote['fulfillment_spec_sha256'],$created,$expiry)===$quote,'MySQL JSON ordering is canonicalized');
foreach (['price','device','role','terms','hash','extra','type'] as $change) {
    $bad=$quote;
    match($change) {
        'price'=>$bad['offer']['unit_price_cents']=1,
        'device'=>$bad['scope']['agent_id']++,
        'role'=>$bad['scope']['role']='admin',
        'terms'=>$bad['offer']['terms'].=' changed',
        'hash'=>$bad['quote_hash']=str_repeat('0',64),
        'extra'=>$bad['command']='anything',
        'type'=>$bad['scope']['agent_id']=(string)$bad['scope']['agent_id'],
    };
    refused(fn()=>mp_cso_quote($bad,$scope,$quote['fulfillment_spec_sha256'],$created,$expiry),'changed '.$change.' refused');
}
$bad=$response; $bad['order']['reference']=str_repeat('b',32);
refused(fn()=>mp_cso_receipt($bad,$quote),'receipt digest binds order reference');
$bad=$response; $bad['order']['signature']='private-url';
refused(fn()=>mp_cso_receipt($bad,$quote),'signature shape closed');
refused(fn()=>mp_cso_receipt($response,$quote,str_repeat('b',32)),'order substitution refused');
check(mp_cso_time('2026-02-30T00:00:00Z')===null,'invalid calendar time refused');
$op=['reference'=>$receipt['reference'],'stage'=>'ready','company_ref'=>'cmp_'.str_repeat('a',32),
    'package_ref'=>'pkg_'.str_repeat('b',32),'package_facts_hash'=>str_repeat('c',64),
    'created_at'=>$quote['created_at'],'updated_at'=>substr($quote['created_at'],0,19).'.123456789Z'];
check(mp_cso_operation(['operation'=>$op],$receipt['reference'])===$op,'Go nanosecond observation retained');
$bad=$op; $bad['installation_url']='https://private.invalid';
refused(fn()=>mp_cso_operation(['operation'=>$bad],$receipt['reference']),'listing cannot carry installer URL');
$bad=$op; unset($bad['package_ref']);
refused(fn()=>mp_cso_operation(['operation'=>$bad],$receipt['reference']),'ready requires verified package');
$config['customer_portal']=['secret'=>str_repeat('c',64)];
$valid=['enabled'=>true,'tenant_key'=>'8west','gateway'=>['origin'=>'https://gateway.example.test','key_id'=>'customer-orders','secret'=>str_repeat('g',64)],
    'coastmark'=>['origin'=>'https://billing.example.test','secret'=>str_repeat('b',64)]];
check(mp_cso_config($valid)===$valid,'dedicated config accepted');
refused(fn()=>mp_cso_config([]),'default off');
foreach (['tenant','gate','url','key','reuse','prior'] as $change) {
    $bad=$valid;
    match($change) {
        'tenant'=>$bad['tenant_key']='another',
        'gate'=>$bad['enabled']='true',
        'url'=>$bad['gateway']['origin']='https://user:password@gateway.example.test/path',
        'key'=>$bad['gateway']['key_id']='bad key',
        'reuse'=>$bad['gateway']['secret']=$bad['coastmark']['secret'],
        'prior'=>$bad['gateway']['secret']=$config['customer_portal']['secret'],
    };
    refused(fn()=>mp_cso_config($bad),'config '.$change.' refused');
}
$calls=0;
$transport=static function(string $url,array $headers,int $timeout,int $maxBytes,string $method,string $body) use (&$calls,$valid,$scope): array {
    $calls++; $h=[]; foreach($headers as $header) { [$key,$value]=explode(': ',$header,2); $h[$key]=$value; }
    check($method==='POST' && $timeout===(str_contains($url,'gateway.')&&!str_ends_with($url,'activation-status')?65:15) && $maxBytes===32768,'bounded one-attempt transport');
    $data=json_decode($body,true,16,JSON_THROW_ON_ERROR); check($data['scope']===$scope,'actual customer scope sent');
    $path=parse_url($url,PHP_URL_PATH);
    if (str_contains($url,'gateway.')) {
        check(hash_equals(mp_security_gateway_sign($valid['gateway']['secret'],'POST',$path,$h['X-8West-Timestamp'],$h['X-8West-Nonce'],$body),$h['X-8West-Signature']),'gateway HMAC');
    } else {
        $pre="milepost-customer-orders-v1\nPOST\n".$path."\n".$h['X-Order-Timestamp']."\n".$h['X-Order-Nonce']."\n".hash('sha256',$body);
        check(hash_equals(hash_hmac('sha256',$pre,$valid['coastmark']['secret']),$h['X-Order-Signature']),'Coastmark HMAC');
    }
    return ['status'=>200,'body'=>'{"ok":true}','error'=>''];
};
mp_cso_request($valid,'gateway','plan',$scope,[],$transport);
mp_cso_request($valid,'coastmark','status',$scope,['reference'=>$receipt['reference']],$transport);
mp_cso_request($valid,'coastmark','resolve',$scope,['request_key'=>str_repeat('a',32)],$transport);
foreach(['replan','authorize-existing','activation-status'] as $action) {
    mp_cso_request($valid,'gateway',$action,$scope,['plan_reference'=>str_repeat('a',32),'receipt'=>$receipt],$transport);
    refused(fn()=>mp_cso_request($valid,'gateway',$action,$scope,['plan_reference'=>str_repeat('a',32),'receipt'=>$receipt,'force'=>true],$transport),'recovery action refuses authority override');
}
refused(fn()=>mp_cso_request($valid,'gateway','delete-company',$scope,[],$transport),'closed route');
refused(fn()=>mp_cso_request($valid,'gateway','plan',$scope,['command'=>'x'],$transport),'closed request keys');
check($calls===6,'refused requests never reached transport');
$failures=(object)['count'=>0];
refused(fn()=>mp_cso_request($valid,'gateway','plan',$scope,[],static function()use($failures):array {
    $failures->count++; return ['status'=>0,'body'=>'','error'=>'timeout'];
}),'unknown outcome refused');
check($failures->count===1,'unknown transport never retried');
$portalScope=['provider_slug'=>'8west','customer_id'=>$scope['customer_id'],'identity_tenant_slug'=>$scope['identity_tenant_slug'],
    'subject'=>$scope['subject'],'session_version'=>$scope['session_version'],'role'=>$scope['role']];
foreach([
    'security_orders'=>['device_reference'=>'1:'.str_repeat('a',64)],
    'security_review'=>['request_key'=>str_repeat('b',32),'device_reference'=>'1:'.str_repeat('a',64)],
    'security_accept'=>['reference'=>str_repeat('c',32),'approval_fingerprint'=>str_repeat('d',64)],
    'security_continue'=>['reference'=>str_repeat('c',32)],
    'security_install'=>['reference'=>str_repeat('c',32),'approval_fingerprint'=>str_repeat('d',64)],
    'security_refresh'=>['reference'=>str_repeat('c',32)],
] as $action=>$input) {
    $request=['action'=>$action,'scope'=>$portalScope,'input'=>$input];
    check(mp_cp_request(json_encode($request))===$request,'closed portal action '.$action);
    $request['input']['customer_id']=$scope['customer_id'];
    refused(fn()=>mp_cp_request(json_encode($request)),'browser scope field refused for '.$action);
}
echo $count." customer order contract assertions passed.\n";
