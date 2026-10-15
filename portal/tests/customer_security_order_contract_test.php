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
// P6 (R15.4): the commercial physical sidecar channel is OFF unless enabled, and keeps its own key.
$physical=['enabled'=>true,'key_id'=>'milepost-customer-physical-sidecar','secret'=>str_repeat('p',64)];
check(mp_cso_physical_config($valid,[])===null && mp_cso_physical_config($valid,['enabled'=>'true']+$physical)===null,'physical sidecar channel default off');
check(mp_cso_physical_config($valid,$physical)===['origin'=>$valid['gateway']['origin'],'key_id'=>$physical['key_id'],'secret'=>$physical['secret']],
    'dedicated physical sidecar key accepted');
$config['security_gateway']=['secret'=>str_repeat('s',64)];
foreach([
    'gateway key id'=>['key_id'=>$valid['gateway']['key_id']],
    'gateway secret'=>['secret'=>$valid['gateway']['secret']],
    'Coastmark secret'=>['secret'=>$valid['coastmark']['secret']],
    'portal secret'=>['secret'=>$config['customer_portal']['secret']],
    'staff secret'=>['secret'=>$config['security_gateway']['secret']],
    'short secret'=>['secret'=>str_repeat('p',31)],
    'malformed key id'=>['key_id'=>'bad key'],
] as $name=>$change) refused(fn()=>mp_cso_physical_config($valid,$change+$physical),'physical sidecar refuses the '.$name);
unset($config['security_gateway']);
// A175 reverse comparison: the raw physical key against the configured benefit and selector material, as the actual
// bytes each channel keys with. PUBLIC fixture: a bridge or selector '67' x 32 keys with the same 32 g bytes as a raw g key.
$physicalG=['secret'=>str_repeat('g',32)]+$physical;
foreach([
    'benefit bridge key'=>['customer_protection'=>['bridge_key'=>str_repeat('67',32)]],
    'benefit Gateway secret'=>['customer_protection'=>['gateway'=>['secret'=>str_repeat('g',32)]]],
    'member selector key'=>['customer_member_selection'=>['enabled'=>true,'hmac_secret'=>str_repeat('67',32)]],
] as $name=>$change){
    $config=array_replace($config,$change);
    refused(fn()=>mp_cso_physical_config($valid,$physicalG),'physical sidecar refuses the equal actual key bytes of the '.$name);
    check(mp_cso_physical_config($valid,['enabled'=>false]+$physicalG)===null && mp_cso_physical_config($valid,[])===null,'physical sidecar OFF or absent stays null beside the '.$name);
    foreach(['h'=>str_repeat('h',32),'G'=>str_repeat('G',32)] as $letter=>$secret) {
        check(mp_cso_physical_config($valid,['secret'=>$secret]+$physical)===['origin'=>$valid['gateway']['origin'],'key_id'=>$physical['key_id'],'secret'=>$secret],
            'a DISTINCT raw '.$letter.' physical key is accepted beside the '.$name);
    }
    unset($config[array_key_first($change)]);
}
check(mp_cso_physical_config($valid,$physicalG)===['origin'=>$valid['gateway']['origin'],'key_id'=>$physical['key_id'],'secret'=>str_repeat('g',32)],
    'without configured benefit or selector material the same raw g physical key is accepted');
// P6 M4 (R18.4/R22): the closed Coastmark association answer, the version-2 associate body, old actions unchanged.
$association=['association_reference'=>str_repeat('9',32),'association_request_key'=>str_repeat('e',32),'order_reference'=>$receipt['reference'],
    'order_request_key'=>str_repeat('f',32),'receipt_sha256'=>$receipt['receipt_sha256'],'allocation_id'=>str_repeat('1',32),
    'allocation_request_key'=>$receipt['reference'],'allocation_revision'=>'1','protection_resource_id'=>str_repeat('3',32),
    'resource_evidence_revision'=>'1','claim_assertion_sha256'=>str_repeat('4',64),'created_at'=>'1791900000'];
$expected=['association_request_key'=>str_repeat('e',32),'order_reference'=>$receipt['reference'],'order_request_key'=>str_repeat('f',32),
    'receipt_sha256'=>$receipt['receipt_sha256'],'allocation_id'=>str_repeat('1',32)];
$answer=['ok'=>true,'version'=>2,'state'=>'associated','association'=>$association,'order'=>$receipt,'fulfillment_authorized'=>false];
check(mp_cso_association_answer($answer,$receipt,$quote,$expected)===$association,'complete original association and order replay accepted');
$boundary=$answer;$boundary['association']['created_at']=(string)PHP_INT_MAX;
check(mp_cso_association_answer($boundary,$receipt,$quote,$expected)['created_at']==='9223372036854775807','created_at int64 boundary accepted');
foreach([
    'a top-level extra key'=>static function(array &$a):void { $a['extra']=true; },
    'version 1'=>static function(array &$a):void { $a['version']=1; },
    'authorized fulfilment'=>static function(array &$a):void { $a['fulfillment_authorized']=true; },
    'an extra nested field'=>static function(array &$a):void { $a['association']['extra']='x'; },
    'a missing nested field'=>static function(array &$a):void { unset($a['association']['created_at']); },
    'reordered nested fields'=>static function(array &$a):void { $a['association']=array_reverse($a['association'],true); },
    'a numeric created_at'=>static function(array &$a):void { $a['association']['created_at']=1791900000; },
    'a zero created_at'=>static function(array &$a):void { $a['association']['created_at']='0'; },
    'a leading-zero created_at'=>static function(array &$a):void { $a['association']['created_at']='01791900000'; },
    'a fractional created_at'=>static function(array &$a):void { $a['association']['created_at']='1791900000.5'; },
    'a created_at above int64'=>static function(array &$a):void { $a['association']['created_at']='9223372036854775808'; },
    'a zero revision'=>static function(array &$a):void { $a['association']['allocation_revision']='0'; },
    'a non-hex reference'=>static function(array &$a):void { $a['association']['association_reference']=str_repeat('Z',32); },
    'another association key'=>static function(array &$a):void { $a['association']['association_request_key']=str_repeat('0',32); },
    'another order request key'=>static function(array &$a):void { $a['association']['order_request_key']=str_repeat('0',32); },
    'another claim'=>static function(array &$a):void { $a['association']['allocation_id']=str_repeat('0',32); },
    'a changed quote with the same receipt hash'=>static function(array &$a):void { $a['order']['quote']['offer']['unit_price_cents']=1; },
    'a changed scope with the same receipt hash'=>static function(array &$a):void { $a['order']['quote']['scope']['subject']='t9u9'; },
    'another order with the same receipt hash'=>static function(array &$a):void { $a['order']['reference']=str_repeat('b',32); },
    'a changed signature with the same receipt hash'=>static function(array &$a):void { $a['order']['signature']=str_repeat('e',64); },
    'an extra order field'=>static function(array &$a):void { $a['order']['extra']=1; },
    'a missing order signature'=>static function(array &$a):void { unset($a['order']['signature']); },
] as $name=>$change){ $bad=$answer;$change($bad);refused(fn()=>mp_cso_association_answer($bad,$receipt,$quote,$expected),'association answer refuses '.$name); }
$sent=[];
$capture=static function(string $url,array $headers,int $timeout,int $maxBytes,string $method,string $body)use(&$sent):array {
    $sent[]=['url'=>$url,'timeout'=>$timeout,'body'=>$body];return ['status'=>200,'body'=>'{"ok":true}','error'=>''];
};
$associate=['association_request_key'=>str_repeat('e',32),'order_reference'=>$receipt['reference'],'order_request_key'=>str_repeat('f',32),
    'receipt_sha256'=>$receipt['receipt_sha256'],'claim_assertion'=>array_fill_keys(MP_CSO_ASSERTION_FIELDS,'x')];
mp_cso_request($valid,'coastmark','associate',$scope,$associate,$capture);
mp_cso_request($valid,'coastmark','status',$scope,['reference'=>$receipt['reference']],$capture);
mp_cso_request($valid,'gateway','association-assertion',$scope,['plan_reference'=>str_repeat('a',32),'receipt'=>$receipt],$capture);
mp_cso_request($valid,'gateway','fulfill',$scope,['plan_reference'=>str_repeat('a',32),'receipt'=>$receipt],$capture);
check($sent[0]['body']===json_encode(['version'=>2,'action'=>'associate','scope'=>$scope,'input'=>$associate],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)
    && $sent[0]['url']==='https://billing.example.test'.MP_CSO_CM_PATH && $sent[0]['timeout']===15,'associate is the only version-2 Coastmark body');
check($sent[1]['body']===json_encode(['version'=>1,'action'=>'status','scope'=>$scope,'input'=>['reference'=>$receipt['reference']]],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
    'existing Coastmark actions keep version 1');
check($sent[2]['body']===$sent[3]['body'] && $sent[2]['url']==='https://gateway.example.test/v1/tenants/8west/customers/'.$scope['customer_id'].'/security-orders/association-assertion'
    && $sent[2]['timeout']===15 && $sent[3]['timeout']===65,'association assertion carries the fulfil body with the short read timeout');
foreach(['missing'=>array_diff_key($associate,['claim_assertion'=>true]),'extra'=>$associate+['force'=>true]] as $name=>$bad)
    refused(fn()=>mp_cso_request($valid,'coastmark','associate',$scope,$bad,$capture),'associate refuses a '.$name.' input');
check(count($sent)===4,'refused associate inputs never reach transport');
echo $count." customer order contract assertions passed.\n";
