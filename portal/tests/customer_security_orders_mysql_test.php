<?php
/** Real scoped database and authorization feed; only remote order services are synthetic. */
declare(strict_types=1);
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
$p->exec("ALTER TABLE clients ADD name VARCHAR(128) DEFAULT 'Synthetic business',ADD notes TEXT");
$p->exec('ALTER TABLE agents ADD agent_uid CHAR(36),ADD hostname VARCHAR(128) DEFAULT "Synthetic computer",ADD display_name VARCHAR(128) DEFAULT ""');
$p->exec('CREATE TABLE managed_customer_identity_bindings (tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
$p->prepare('INSERT INTO managed_customer_identity_bindings VALUES(1,?,?)')->execute([$customer,'alpha']);
$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-10-02_westy_alert_queue.sql'));
$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-09-11_bitdefender_deployments.sql'));
$sql=file_get_contents(__DIR__.'/../db/migrations/2026-10-03_customer_security_orders.sql');
[$tables,$triggers]=explode('DELIMITER $$',$sql,2);
$triggers=str_replace('DELIMITER ;','',$triggers);
$p->exec($tables);
foreach(explode('$$',$triggers) as $statement) if(trim($statement)!=='') $p->exec($statement);
$p->exec($tables);
foreach(explode('$$',$triggers) as $statement) if(trim($statement)!=='') $p->exec($statement);
check(true,'new order tables and legacy fences replay on MySQL');
$GLOBALS['CONFIG']['customer_portal']=['enabled'=>true,'secret'=>str_repeat('e',64),'provider_slugs'=>['8west']];
$GLOBALS['CONFIG']['customer_security_orders']=['enabled'=>true,'tenant_key'=>'8west',
    'gateway'=>['origin'=>'https://gateway.example.test','key_id'=>'orders','secret'=>str_repeat('g',64)],
    'coastmark'=>['origin'=>'https://billing.example.test','secret'=>str_repeat('b',64)]];
$GLOBALS['CONFIG']['suite_sso']=['issuer'=>'https://identity.invalid','authorization_feed_secret'=>str_repeat('f',64),
    'revocation_url'=>'https://identity.invalid/suite-revocations.php','revocation_cache_path'=>$root.'/feed.json','session_version_mode'=>'strict'];
require $root.'/lib/customer_security_orders.php';
function order_feed(bool $allow=true):void {
    global $root;
    $body=json_encode(['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],
        'authorization_count'=>$allow?1:0,'authorizations'=>$allow?[['sub'=>'t10u12','session_version'=>'1.1']]:[]]);
    if(!suite_revocation_write_cache($root.'/feed.json',time(),$body,hash_hmac('sha256',$body,str_repeat('f',64))))throw new RuntimeException('Feed fixture');
}
function order_device():array {
    global $p,$customer;
    static $next=3;$id=$next++;
    $p->prepare("INSERT INTO agents (id,tenant_id,client_id,agent_uid,os_name,capabilities_json,agent_version,last_seen_at,presence)
        VALUES(?,1,1,?,'Windows 11','[\"bitdefender_install\"]','1.25.2',UTC_TIMESTAMP(),'online')")
        ->execute([$id,sprintf('11111111-1111-4111-8111-%012d',$id)]);
    return ['id'=>$id,'reference'=>$id.':'.hash_hmac('sha256','device:1:'.$customer.':'.$id,str_repeat('e',64))];
}
$s=['tenant_id'=>1,'client_id'=>1,'provider_slug'=>'8west','customer_id'=>$customer,'identity_tenant_slug'=>'alpha',
    'subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner'];
$remote=(object)['calls'=>[],'quotes'=>[],'receipts'=>[],'stages'=>[],'after'=>null,'billing'=>true];
$fixture=json_decode(file_get_contents(__DIR__.'/fixtures/customer_orders/coastmark_secure_plus_v1.json'),true,16,JSON_THROW_ON_ERROR);
$transport=static function(string $url,array $headers,int $timeout,int $max,string $method,string $body)use($remote,$fixture):array {
    $r=json_decode($body,true,16,JSON_THROW_ON_ERROR);$scope=$r['scope'];$now=gmdate('Y-m-d\TH:i:s\Z');
    $service=str_contains($url,'gateway.')?'gateway':'coastmark'; $action=$service==='gateway'?basename($url):$r['action'];
    $remote->calls[]=$service.':'.$action;
    if ($service==='gateway' && $action==='plan') {
        $modules=[];foreach(['antimalware','advancedThreatControl','advancedAntiExploit','networkAttackDefense','firewall','contentControl','deviceControl','edrSensor'] as $name) $modules[$name]=$name!=='deviceControl';
        $out=['plan'=>['version'=>1,'reference'=>bin2hex(random_bytes(16)),'scope'=>$scope,'profile'=>'secure-plus-windows-v1',
            'company_name'=>'8 West '.$scope['customer_id'],'company_ref'=>'','mapping_revision'=>0,'create_company'=>true,
            'package'=>['name'=>'8 West Secure Plus '.$scope['customer_id'],'description'=>'Customer-approved Secure Plus for managed Windows computers',
                'modules'=>$modules,'remove_competitors'=>false,'scan_before_install'=>true],
            'package_ref'=>'','package_facts_hash'=>'','create_package'=>true,'provider_fingerprint'=>str_repeat('a',64),
            'observed_at'=>$now,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+600),'hash'=>str_repeat('f',64)]];
    } elseif ($service==='coastmark' && $action==='quote') {
        if (!$remote->billing) $out=['ok'=>true,'state'=>'billing_setup_required','fulfillment_authorized'=>false];
        else {
            $key=$r['input']['request_key'];
            if(!isset($remote->quotes[$key])) {
                $q=['version'=>1,'reference'=>bin2hex(random_bytes(16)),'scope'=>$scope,'offer'=>$fixture['quote']['offer'],
                    'fulfillment_spec_sha256'=>$r['input']['fulfillment_spec_sha256'],'created_at'=>$now,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+600)];
                $q['quote_hash']=mp_cso_digest($q);$remote->quotes[$key]=$q;
            }
            $out=['ok'=>true,'state'=>'review_required','quote'=>$remote->quotes[$key],'fulfillment_authorized'=>false];
        }
    } elseif ($service==='coastmark' && $action==='accept') {
        $key=$r['input']['request_key'];$q=$remote->quotes[$key];
        if (!isset($remote->receipts[$key])) {
            $o=['version'=>1,'reference'=>bin2hex(random_bytes(16)),'state'=>'accepted','accepted_at'=>$now,'quote'=>$q];
            $o['receipt_sha256']=mp_cso_digest($o);$o['signature']=str_repeat('d',64);$remote->receipts[$key]=$o;
        }
        $out=['ok'=>true,'state'=>'accepted','order'=>$remote->receipts[$key],'fulfillment_authorized'=>true];
    } elseif ($service==='coastmark' && $action==='status') {
        $found=null;foreach($remote->receipts as $receipt)if($receipt['reference']===$r['input']['reference'])$found=$receipt;
        if ($found===null)throw new RuntimeException('Synthetic receipt missing');
        $out=['ok'=>true,'state'=>'accepted','order'=>$found,'fulfillment_authorized'=>true];
    } elseif ($service==='gateway' && $action==='fulfill') {
        $ref=$r['receipt']['reference'];$stage=($remote->stages[$ref]??'')==='company_ready'?'ready':'company_ready';$remote->stages[$ref]=$stage;
        $out=['operation'=>['reference'=>$ref,'stage'=>$stage,'company_ref'=>'cmp_'.str_repeat('a',32),
            'created_at'=>$now,'updated_at'=>substr($now,0,19).sprintf('.%09dZ',count($remote->calls))]];
        if ($stage==='ready')$out['operation']+=['package_ref'=>'pkg_'.str_repeat('b',32),'package_facts_hash'=>str_repeat('c',64)];
    } else throw new RuntimeException('Unexpected synthetic service route');
    if (is_callable($remote->after)) { $hook=$remote->after;$remote->after=null;$hook($service,$action); }
    return ['status'=>200,'body'=>json_encode($out,JSON_THROW_ON_ERROR),'error'=>''];
};
order_feed();tenant_bind(1);$device=order_device();
$input=['request_key'=>bin2hex(random_bytes(16)),'device_reference'=>$device['reference']];
$review=mp_cso_review($p,$s,$input,$transport);
check($review['state']==='review' && $review['can_approve'],'current real customer gets exact review');
check($review['offer']['unit_price_cents']===1500 && $p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()==0,'review creates no command');
$again=mp_cso_review($p,$s,$input,$transport);
check($again['reference']===$review['reference'] && count($remote->calls)===2,'repeat review preserves exact service requests');
$bad=$s;$bad['role']='client_admin';check(denied(fn()=>mp_cso_accept($p,$bad,['reference'=>$review['reference'],'approval_fingerprint'=>$review['approval_fingerprint']],$transport)),'changed eligible role cannot approve');
$bad=$input;$bad['device_reference']=order_device()['reference'];check(denied(fn()=>mp_cso_review($p,$s,$bad,$transport)),'same request key cannot substitute device');
$approval=['reference'=>$review['reference'],'approval_fingerprint'=>$review['approval_fingerprint']];
$accepted=mp_cso_accept($p,$s,$approval,$transport);
check($accepted['state']==='accepted' && count($remote->receipts)===1,'exact commercial acceptance recorded');
check($p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()==0,'acceptance itself cannot install');
mp_cso_accept($p,$s,$approval,$transport);
check(count(array_filter($remote->calls,fn($v)=>$v==='coastmark:accept'))===1,'accepted local replay never repeats commercial call');
$first=mp_cso_fulfill($p,$s,$review['reference'],$transport);$second=mp_cso_fulfill($p,$s,$review['reference'],$transport);
check($first['gateway_stage']==='company_ready' && $second['gateway_stage']==='ready','each fresh submission advances one provider stage');
$calls=count($remote->calls);mp_cso_fulfill($p,$s,$review['reference'],$transport);
check(count($remote->calls)===$calls,'ready replay never repeats provider progression');
check(denied(fn()=>$p->exec("UPDATE customer_security_orders SET issuer_role='client_admin' WHERE id=1")),'database pins actual customer actor');
check(denied(fn()=>$p->exec("UPDATE customer_security_orders SET expires_at=expires_at+INTERVAL 1 MINUTE WHERE id=1")),'database forbids extending approval');
$device2=order_device();$review2=mp_cso_review($p,$s,['request_key'=>bin2hex(random_bytes(16)),'device_reference'=>$device2['reference']],$transport);
mp_cso_accept($p,$s,['reference'=>$review2['reference'],'approval_fingerprint'=>$review2['approval_fingerprint']],$transport);
$before=count(array_filter($remote->calls,fn($v)=>$v==='gateway:fulfill'));
$remote->after=static function()use($p,$device2):void { $p->prepare('UPDATE agents SET client_id=NULL WHERE id=?')->execute([$device2['id']]); };
check(denied(fn()=>mp_cso_fulfill($p,$s,$review2['reference'],$transport)),'ownership change during commercial lookup refuses fulfillment');
check(count(array_filter($remote->calls,fn($v)=>$v==='gateway:fulfill'))===$before,'reassigned device never reaches provider mutation');
order_feed(false);check(denied(fn()=>mp_cso_fulfill($p,$s,$review['reference'],$transport)),'current issuer revocation fences accepted order');order_feed();
$remote->billing=false;$device3=order_device();$blocked=mp_cso_review($p,$s,['request_key'=>bin2hex(random_bytes(16)),'device_reference'=>$device3['reference']],$transport);
check($blocked['state']==='needs_review' && $blocked['error_code']==='billing_setup_required' && !$blocked['can_approve'],'missing billing mapping creates no authority');
check($p->query('SELECT COUNT(*) FROM customer_security_installations')->fetchColumn()==0,'commercial service cannot create installer ledger');
echo "PASS customer security order MySQL authority and commercial progression: $pass assertions\n";
