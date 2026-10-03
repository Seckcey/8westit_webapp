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
require_once __DIR__.'/../../tools/deploy/customer_security_orders_migration_contract.php';
$statements=cso_split_statements(cso_exec_section($sql));
if(getenv('MILEPOST_TEST_EXPORT_ORDER_CATALOG')==='YES') {
    foreach($statements as $statement)$p->exec($statement);
    $catalog=['tables'=>[],'triggers'=>cso_trigger_signature($p,$schema)];
    foreach(MP_CSO_TABLES as $table)$catalog['tables'][$table]=cso_table_signature($p,$schema,$table);
    file_put_contents('/tmp/customer_security_orders_migration_catalog.json',str_replace($schema,'@schema@',json_encode($catalog,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))."\n");
    exit(0);
}
check(cso_payload_errors($sql,true)===[],'protected SQL exact bytes and shape');
check(cso_migration_snapshot($p,$schema)['recovery_state']==='S0','pristine order schema admitted');
$p->exec($statements[2]);
check(cso_migration_snapshot($p,$schema)['recovery_state']==='DRIFT' && denied(fn()=>cso_apply_statements($p,$schema,$statements)),
    'partial order DDL refuses automatic resume');
$p->exec('DROP TABLE customer_security_orders');
check(cso_migration_lock($p) && !cso_migration_lock($other),'protected order migration advisory lock serializes appliers');
cso_migration_unlock($p);
$applied=cso_apply_statements($p,$schema,$statements);
check($applied['post']['schema_ok'] && $applied['post']['row_count']===0,'actual protected applier installs all exact empty objects');
check(denied(fn()=>cso_apply_statements($p,$schema,$statements)),'unreceipted S2 cannot silently replay');
$p->exec('DROP TRIGGER cso_guard_customer_job_update');
$weakened=str_replace("SET NEW.output='Customer installation result is recorded in its protected receipt.';",'SET NEW.output=NEW.output;',$statements[11]);
$p->exec($weakened);
check(cso_migration_snapshot($p,$schema)['recovery_state']==='DRIFT','same-name weakened output trigger detected');
$p->exec('DROP TRIGGER cso_guard_customer_job_update');$p->exec($statements[11]);
check(cso_migration_snapshot($p,$schema)['schema_ok'],'exact trigger restored in disposable fixture');
$GLOBALS['CONFIG']['customer_portal']=['enabled'=>true,'secret'=>str_repeat('e',64),'provider_slugs'=>['8west']];
$GLOBALS['CONFIG']['customer_security_orders']=['enabled'=>true,'tenant_key'=>'8west',
    'gateway'=>['origin'=>'https://gateway.example.test','key_id'=>'orders','secret'=>str_repeat('g',64)],
    'coastmark'=>['origin'=>'https://billing.example.test','secret'=>str_repeat('b',64)]];
$GLOBALS['CONFIG']['suite_sso']=['issuer'=>'https://identity.invalid','authorization_feed_secret'=>str_repeat('f',64),
    'revocation_url'=>'https://identity.invalid/suite-revocations.php','revocation_cache_path'=>$root.'/feed.json','session_version_mode'=>'strict'];
require $root.'/lib/customer_security_installations.php';
function order_feed(bool $allow=true,string $session='1.1',string $subject='t10u12'):void {
    global $root;
    $body=json_encode(['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],
        'authorization_count'=>$allow?1:0,'authorizations'=>$allow?[['sub'=>$subject,'session_version'=>$session]]:[]]);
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
$remote=(object)['calls'=>[],'quotes'=>[],'receipts'=>[],'stages'=>[],'after'=>null,'billing'=>true,'endpoints'=>[],'mdr'=>'unknown','service'=>'active'];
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
            'observed_at'=>$now,'expires_at'=>$remote->expires??gmdate('Y-m-d\TH:i:s\Z',time()+600),'hash'=>str_repeat('f',64)]];
    } elseif ($service==='coastmark' && $action==='quote') {
        if (!$remote->billing) $out=['ok'=>true,'state'=>'billing_setup_required','fulfillment_authorized'=>false];
        else {
            $key=$r['input']['request_key'];
            if(!isset($remote->quotes[$key])) {
                $q=['version'=>1,'reference'=>bin2hex(random_bytes(16)),'scope'=>$scope,'offer'=>$fixture['quote']['offer'],
                    'fulfillment_spec_sha256'=>$r['input']['fulfillment_spec_sha256'],'created_at'=>$now,'expires_at'=>$remote->expires??gmdate('Y-m-d\TH:i:s\Z',time()+600)];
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
    } elseif ($service==='gateway' && in_array($action,['validate-installation','status','installation-evidence'],true)) {
        $ref=$r['receipt']['reference'];
        $out=['operation'=>['reference'=>$ref,'stage'=>$remote->stages[$ref]??'unknown','company_ref'=>'cmp_'.str_repeat('a',32),
            'package_ref'=>'pkg_'.str_repeat('b',32),'package_facts_hash'=>str_repeat('c',64),'created_at'=>$now,'updated_at'=>$now]];
        if($action==='installation-evidence') {
            $out['endpoints']=['binding'=>['tenant'=>'8west','customer_id'=>$scope['customer_id'],'company_ref'=>'cmp_'.str_repeat('a',32),'mapping_revision'=>1],
                'source_mode'=>'live','observed_at'=>$now,'items'=>$remote->endpoints];
            foreach($out['endpoints']['items'] as &$item)$item['observed_at']=$now;unset($item);
            $out['license']=['source_mode'=>'live','observed_at'=>$now,'secure_plus'=>true,'edr_available'=>true,'mdr_service_state'=>$remote->service,'mdr_enrollment_state'=>$remote->mdr];
        }
    } elseif ($service==='gateway' && $action==='installation-link') {
        $out=['installation_url'=>'https://download.invalid/customer-private-never-persist'];
    } else throw new RuntimeException('Unexpected synthetic service route');
    if (is_callable($remote->after)) { $hook=$remote->after;$remote->after=null;$hook($service,$action); }
    return ['status'=>200,'body'=>json_encode($out,JSON_THROW_ON_ERROR),'error'=>''];
};
order_feed();tenant_bind(1);$device=order_device();
$otherProvider=$s;$otherProvider['provider_slug']='another';
check(denied(fn()=>mp_cso_dispatch($p,$otherProvider,'security_orders',['device_reference'=>$device['reference']],$transport))
    && $remote->calls===[],'generic provider portal eligibility cannot enable commercial ordering');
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
$remote->billing=true;
$installed=mp_csi_install($p,$s,$approval,$transport);
check($installed['installation']['state']==='queued' && !$installed['can_install'],'separate explicit install mints one queued receipt');
$job=$p->query('SELECT * FROM jobs WHERE agent_id='.$device['id'])->fetch(PDO::FETCH_ASSOC);
$payload=json_decode($job['payload'],true);
check($job['created_by']===null && $job['job_type']==='bitdefender_install' && $job['delivered_via']==='poll'
    && array_keys($payload)===['deployment_id','package_ref','ticket'],'typed native payload has real customer provenance and no URL');
$calls=count($remote->calls);mp_csi_install($p,$s,$approval,$transport);
check($p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()==1 && count($remote->calls)===$calls,'repeat install returns its one job without external request');
check(denied(fn()=>mp_job_insert($p,$device['id'],null,'bitdefender_install',$job['payload'])),'generic mint cannot omit customer provenance');
check(denied(fn()=>$p->prepare("INSERT INTO jobs(agent_id,created_by,job_type,payload)VALUES(?,1,'powershell','competing script')")->execute([$device['id']])),
    'database fences old runtime script insertion while installation is unresolved');
check(denied(fn()=>$p->prepare("INSERT INTO bitdefender_deployments(tenant_id,agent_id,package_ref,package_name,correlation_id,idempotency_key,requested_by,ticket_hash)
    VALUES(1,?,'pkg_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa','Legacy package','synthetic-correlation','synthetic-idempotency',1,?)")
    ->execute([$device['id'],str_repeat('a',64)])),'actual legacy staff INSERT cannot bypass customer reservation');
$i=mp_csi_for_job($p,$device['id'],(int)$job['id']);
check(denied(fn()=>mp_csi_link($p,$i,['job_id'=>(int)$job['id'],'action'=>'link','ticket'=>$payload['ticket']],$transport)),'unclaimed job cannot fetch link');
$claimed=mp_active_tenant_write($p,1,static function()use($p,$i,$job,$transport):bool {
    $ok=mp_csi_claim($p,$i,$job,$transport);
    if($ok)$p->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=? AND status='queued'")->execute([$job['id']]);
    return $ok;
});
check($claimed && count(array_filter($remote->calls,fn($v)=>$v==='gateway:installation-link'))===0,'claim validates current license/package without reading a URL');
$i=mp_csi_for_job($p,$device['id'],(int)$job['id']);
$stage=mp_csi_report($p,$i,['job_id'=>(int)$job['id'],'action'=>'progress','outcome'=>'ok','stage'=>'downloading']);
check($stage['state']==='claimed','early agent progress cannot consume ticket or skip delivery');
$response=mp_csi_link($p,$i,['job_id'=>(int)$job['id'],'action'=>'link','ticket'=>$payload['ticket']],$transport);
check($response['installation_link']==='https://download.invalid/customer-private-never-persist','private URL returned only to claimed exact ticket');
$calls=count($remote->calls);
check(denied(fn()=>mp_csi_link($p,$i,['job_id'=>(int)$job['id'],'action'=>'link','ticket'=>$payload['ticket']],$transport)) && count($remote->calls)===$calls,'used ticket replay cannot reach provider');
$i=mp_csi_for_job($p,$device['id'],(int)$job['id']);
$result=mp_csi_report($p,$i,['job_id'=>(int)$job['id'],'action'=>'progress','outcome'=>'ok','exit_code'=>0,'reboot_pending'=>false]);
check($result['state']==='awaiting_verification','installer exit zero is not provider protection evidence');
mp_csi_job_result($p,$i,['status'=>'done','exit_code'=>0],'outcome=ok https://download.invalid/customer-private-never-persist');
$stored=$p->query('SELECT output FROM jobs WHERE id='.(int)$job['id'])->fetchColumn();
check(!str_contains($stored,'download.invalid') && !str_contains($stored,'outcome='),'poll result output never stores raw native text or URL');
$p->prepare('UPDATE jobs SET output=? WHERE id=?')->execute(['https://download.invalid/customer-private-never-persist',$job['id']]);
check(!str_contains($p->query('SELECT output FROM jobs WHERE id='.(int)$job['id'])->fetchColumn(),'download.invalid'),'database also sanitizes rollback-runtime job output');
check(denied(fn()=>$p->prepare("UPDATE jobs SET payload='changed' WHERE id=?")->execute([$job['id']])),'database pins customer job payload');
check(denied(fn()=>$p->prepare('UPDATE customer_security_installations SET ticket_hash=? WHERE id=?')->execute([str_repeat('a',64),$i['id']])),'database pins one-shot installation evidence');
$p->prepare('UPDATE agents SET client_id=NULL WHERE id=?')->execute([$device['id']]);
$changed=mp_csi_report($p,$i,['job_id'=>(int)$job['id'],'action'=>'progress','outcome'=>'ok','exit_code'=>0]);
check($changed['state']==='unknown','late result after customer move retains unresolved installation fence');
$p->prepare('UPDATE agents SET client_id=1 WHERE id=?')->execute([$device['id']]);
$changed=mp_csi_report($p,$i,['job_id'=>(int)$job['id'],'action'=>'progress','outcome'=>'ok','exit_code'=>0]);
check($changed['state']==='unknown','restored ownership cannot clear an uncertain install with a repeated report');
$listing=mp_cso_list($p,$s,$device['reference']);$json=json_encode($listing);
check(count($listing['items'])===1 && $listing['items'][0]['device_reference']===$device['reference'],'receipt history is scoped to the selected device before its limit');
check(denied(fn()=>mp_cso_list($p,$s,$device['id'].':'.str_repeat('0',64))),'forged selected-device history refused');
check(!str_contains($json,'ticket') && !str_contains($json,'pkg_') && !str_contains($json,'download.invalid'),'customer order listing is a closed non-secret projection');
$remote->endpoints=[['tenant_id'=>'8west','provider'=>'bitdefender','endpoint_ref'=>'ep_'.str_repeat('1',32),'milepost_linked'=>false,
    'name'=>'Synthetic computer','machine_type'=>'computer','protection_state'=>'agent_current','product_outdated'=>false,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z'),
    'detail_state'=>'complete','online_state'=>'online','policy'=>['state'=>'applied'],'security_agent'=>['signatures_outdated'=>'no'],
    'modules'=>array_fill_keys(['antimalware','advanced_threat_control','advanced_anti_exploit','network_attack_defense','firewall','content_control','device_control','edr_sensor'],'enabled'),
    'license_state'=>'active','malware'=>['detected_last_24h'=>'no','infected'=>'no']]];
$evidence=mp_csi_reconcile($p,$s,$review['reference'],$transport);
check($evidence['installation']['state']==='unknown' && $evidence['installation']['protection']==='unknown','duplicate computer names cannot borrow provider evidence');
$p->prepare("UPDATE agents SET hostname='Unique synthetic computer' WHERE id=?")->execute([$device['id']]);
$remote->endpoints[0]['name']='Unique synthetic computer';
$evidence=mp_csi_reconcile($p,$s,$review['reference'],$transport);
check($evidence['installation']['state']==='installed' && $evidence['installation']['protection']==='current' && $evidence['installation']['mdr']==='unknown',
    'unique complete provider evidence resolves installation without inventing MDR enrollment');
$remote->mdr='active';$remote->endpoints[0]['modules']['edr_sensor']='disabled';
$evidence=mp_csi_reconcile($p,$s,$review['reference'],$transport);
check($evidence['installation']['protection']==='attention' && $evidence['installation']['mdr']==='active','changed protection and separately active MDR remain distinct');
$remote->service='inactive';$evidence=mp_csi_reconcile($p,$s,$review['reference'],$transport);
check($evidence['installation']['mdr']==='unknown','inactive service cannot appear as active MDR');
$remote->endpoints[0]['tenant_id']='another';
check(denied(fn()=>mp_csi_reconcile($p,$s,$review['reference'],$transport)),'other customer provider evidence refused before persistence');
check(count(array_filter($remote->calls,fn($v)=>$v==='gateway:installation-link'))===1,'all provider reconciliation is read-only with no second link');
require __DIR__.'/customer_security_order_race_scenarios.php';
require __DIR__.'/customer_security_order_api_scenarios.php';
require __DIR__.'/customer_security_order_recovery_scenarios.php';
echo "PASS customer security order MySQL authority and commercial progression: $pass assertions\n";
