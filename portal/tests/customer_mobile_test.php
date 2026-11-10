<?php
/** Executed customer/provider isolation on SQLite, optionally the same adversaries on real MySQL. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$root=sys_get_temp_dir().'/mp-mobile-'.bin2hex(random_bytes(6));
mkdir($root.'/portal/lib',0700,true); mkdir($root.'/portal/config',0700,true);
foreach(glob(__DIR__.'/../lib/*.php') as $file) copy($file,$root.'/portal/lib/'.basename($file));
$credential=$root.'-credential.json'; $androidCredential=$root.'-android.json';
$uuid=static fn(int $n): string=>sprintf('00000000-0000-4000-8000-%012d',$n);
$secrets=['tenant_id'=>$uuid(30),'client_id'=>$uuid(31),'client_secret'=>str_repeat('synthetic-',8)];
file_put_contents($credential,json_encode($secrets)); chmod($credential,0600);
file_put_contents($androidCredential,'synthetic credential seam'); chmod($androidCredential,0600);
$config=['db'=>['host'=>'unused','name'=>'unused','user'=>'unused','pass'=>'','charset'=>'utf8mb4'],
    'tenancy'=>['mode'=>'pool'],'app_secret'=>str_repeat('d',64),'customer_portal'=>['enabled'=>true,'secret'=>str_repeat('e',64),'provider_slugs'=>['8west','other']],
    'intune_management'=>['bindings'=>[['provider_slug'=>'8west','suite_customer_id'=>$uuid(10),'entra_tenant_id'=>$uuid(30),'credential_file'=>$credential,
        'permission_review'=>['status'=>'approved','tenant_id'=>$uuid(30),'client_id'=>$uuid(31),'application_permissions'=>['DeviceManagementManagedDevices.Read.All'],
            'evidence_reference'=>'synthetic-permission-review','checked_at'=>'2020-01-01T00:00:00Z','review_due_at'=>'2020-02-01T00:00:00Z']]]],
    'android_management'=>['connections'=>['test'=>['project_id'=>'milepost-test-project','credential_file'=>$androidCredential]],
        'enterprise_bindings'=>['alpha'=>['connection_ref'=>'test','enterprise_name'=>'enterprises/ALPHA','suite_customer_id'=>$uuid(10)]]],
    'suite_sso'=>['issuer'=>'https://identity.invalid','authorization_feed_secret'=>str_repeat('f',64),
        'revocation_url'=>'https://identity.invalid/feed','revocation_cache_path'=>$root.'/feed.json','session_version_mode'=>'strict']];
file_put_contents($root.'/portal/config/config.php','<?php return '.var_export($config,true).';');
$schema=null;
if (getenv('MILEPOST_TEST_DB_HOST')) {
    $base=getenv('MILEPOST_TEST_DB_NAME');
    if (!preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D',(string)$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES') exit(2);
    $schema=$base.'_mobile_'.bin2hex(random_bytes(3));
    $pdo=new PDO('mysql:host='.getenv('MILEPOST_TEST_DB_HOST').';port='.(getenv('MILEPOST_TEST_DB_PORT')?:3306),getenv('MILEPOST_TEST_DB_USER'),getenv('MILEPOST_TEST_DB_PASS')?:'',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec('CREATE DATABASE `'.$schema.'`'); $pdo->exec('USE `'.$schema.'`');
} else $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
register_shutdown_function(static function () use ($root,$credential,$androidCredential,$pdo,$schema): void {
    if ($schema!==null) $pdo->exec('DROP DATABASE `'.$schema.'`');
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $entry) $entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());
    rmdir($root); unlink($credential); unlink($androidCredential);
});
foreach ([
    'CREATE TABLE tenants(id INT PRIMARY KEY,slug VARCHAR(63),status VARCHAR(20))',
    'CREATE TABLE clients(id INT PRIMARY KEY,tenant_id INT,name VARCHAR(128),notes TEXT,suite_customer_id CHAR(36))',
    'CREATE TABLE managed_customer_identity_bindings(tenant_id INT,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))',
    'CREATE TABLE service_nonces(nonce CHAR(32) PRIMARY KEY)',
    'CREATE TABLE android_enterprise_mappings(id INT PRIMARY KEY,tenant_id INT,client_id INT,suite_customer_id CHAR(36),binding_ref VARCHAR(64),enterprise_name VARCHAR(128),connection_ref VARCHAR(64),last_sync_status VARCHAR(20))',
    'CREATE TABLE android_devices(id INT PRIMARY KEY,tenant_id INT,client_id INT,mapping_id INT,resource_name VARCHAR(256),display_name VARCHAR(128),manufacturer VARCHAR(128),model VARCHAR(128),management_mode VARCHAR(64),policy_compliant INT NULL,last_status_report_at DATETIME NULL,inventory_state VARCHAR(20))',
] as $sql) $pdo->exec($sql);
$pdo->exec("INSERT INTO tenants VALUES(1,'8west','active'),(2,'other','active')");
foreach ([[10,1,'alpha'],[11,1,'beta'],[20,2,'gamma']] as [$id,$tenant,$slug]) {
    $pdo->prepare('INSERT INTO clients VALUES(?,?,?,?,?)')->execute([$id,$tenant,$slug,'',$uuid($id)]);
    $pdo->prepare('INSERT INTO managed_customer_identity_bindings VALUES(?,?,?)')->execute([$tenant,$uuid($id),$slug]);
}
$pdo->prepare('INSERT INTO android_enterprise_mappings VALUES(1,1,10,?,?,?,?,?)')->execute([$uuid(10),'alpha','enterprises/ALPHA','test','ok']);
foreach ([[1,1,10,'ALPHA'],[2,1,11,'BETA'],[3,2,20,'GAMMA']] as [$id,$tenant,$client,$enterprise]) {
    $pdo->prepare('INSERT INTO android_devices VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$tenant,$client,1,'enterprises/'.$enterprise.'/devices/d'.$id,$enterprise.' phone','Google','Pixel','PROFILE_OWNER',1,'2026-10-02 12:00:00','reported']);
}
require $root.'/portal/lib/customer_mobile.php';
$checks=0;
function cm_check(bool $ok,string $name): void { global $checks; if(!$ok)throw new RuntimeException('FAIL '.$name); $checks++; }
function cm_denied(callable $fn): bool { try{$fn();return false;}catch(CustomerPortalRefused){return true;} }
function cm_feed(string $path,array $subjects=['t10u12'=>'1.1']): void {
    $body=json_encode(['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],'authorization_count'=>count($subjects),
        'authorizations'=>array_map(static fn($s,$v)=>['sub'=>$s,'session_version'=>$v],array_keys($subjects),array_values($subjects))]);
    if(!suite_revocation_write_cache($path,time(),$body,hash_hmac('sha256',$body,str_repeat('f',64))))throw new RuntimeException('feed setup');
}
cm_feed($root.'/feed.json');
$scope=['provider_slug'=>'8west','customer_id'=>$uuid(10),'identity_tenant_slug'=>'alpha','subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner'];
$request=['action'=>'devices','scope'=>$scope,'input'=>['offset'=>0]];
$cfg=mp_cp_config($config['customer_portal']); $body=json_encode($request);
cm_check(mp_mobile_request($body)===$request,'strict signed mobile request');
foreach (['wipe','sync','enrollment_create','lock','devices/../wipe'] as $action) {
    $bad=$request; $bad['action']=$action; cm_check(cm_denied(fn()=>mp_mobile_request(json_encode($bad))),'closed action '.$action);
}
foreach (['tenant_id'=>1,'client_id'=>10,'entra_tenant_id'=>$uuid(30)] as $key=>$v) {
    $bad=$request; $bad['scope'][$key]=$v; cm_check(cm_denied(fn()=>mp_mobile_request(json_encode($bad))),'browser identity selector '.$key);
}
$ts=(string)time();$nonce=bin2hex(random_bytes(16));
$server=['REQUEST_METHOD'=>'POST','REQUEST_URI'=>MP_MOBILE_PATH,'HTTP_X_PORTAL_TIMESTAMP'=>$ts,'HTTP_X_PORTAL_NONCE'=>$nonce,
    'HTTP_X_PORTAL_SIGNATURE'=>hash_hmac('sha256',mp_mobile_preimage($ts,$nonce,$body),$cfg['secret'])];
mp_mobile_auth($pdo,$cfg,$body,$server,time());
cm_check(cm_denied(fn()=>mp_mobile_auth($pdo,$cfg,$body,$server,time())),'nonce replay refused');
$bad=$server;$bad['HTTP_X_PORTAL_NONCE']=bin2hex(random_bytes(16));$bad['HTTP_X_PORTAL_SIGNATURE']=hash_hmac('sha256',mp_cp_preimage($ts,$bad['HTTP_X_PORTAL_NONCE'],$body),$cfg['secret']);
cm_check(cm_denied(fn()=>mp_mobile_auth($pdo,$cfg,$body,$bad,time())),'desktop signature cannot authorize mobile route');
$bad=$server;$bad['REQUEST_URI']=MP_MOBILE_PATH.'?anything=1';
cm_check(cm_denied(fn()=>mp_mobile_auth($pdo,$cfg,$body,$bad,time())),'alternate URI refused');
$opaque='synthetic-opaque-token-without-jwt-segments';
$calls=0;
$transport=static function($method,$url,$headers,$body,$timeout) use (&$calls,$opaque,$uuid): array {
    $calls++;
    return ['status'=>200,'body'=>json_encode($method==='POST'?['token_type'=>'Bearer','access_token'=>$opaque,'expires_in'=>3600]:['value'=>[
        ['id'=>$uuid(40),'operatingSystem'=>'iOS','deviceName'=>'Test iPhone','managedDeviceOwnerType'=>'personal','complianceState'=>'compliant','isSupervised'=>false],
        ['id'=>$uuid(41),'operatingSystem'=>'MacOS','deviceName'=>'Test Mac','managedDeviceOwnerType'=>'company','isSupervised'=>true],
        ['id'=>$uuid(42),'operatingSystem'=>'Android','deviceName'=>'','manufacturer'=>'Google','model'=>'Pixel 9','managedDeviceOwnerType'=>'personal',
            'complianceState'=>'noncompliant','lastSyncDateTime'=>'2026-10-18T09:30:00Z','userPrincipalName'=>'private@example.invalid'],
    ]])];
};
$result=mp_mobile_handle($pdo,$cfg,$request,$transport);
cm_check(count($result['items'])===4 && $result['providers']===['android'=>'connected','intune'=>'connected'],'owned Android and Apple inventory');
cm_check($result['providers']['intune']==='connected','review-due reminder does not expire customer inventory');
cm_check(!str_contains(json_encode($result),'BETA') && !str_contains(json_encode($result),'GAMMA'),'other customers and MSP omitted');
cm_check(!str_contains(json_encode($result),'enterprises/') && !str_contains(json_encode($result),$uuid(40)) && !str_contains(json_encode($result),$uuid(42)),'provider identities remain opaque');
cm_check($result['items'][0]['ownership']==='unknown','work profile is not proof of personal ownership');
$intuneAndroid=$result['items'][3];
cm_check($intuneAndroid['provider']==='intune'&&$intuneAndroid['platform']==='android'&&$intuneAndroid['label']==='Google Pixel 9'
    &&$intuneAndroid['ownership']==='personal'&&$intuneAndroid['management']==='managed'&&$intuneAndroid['compliance']==='attention'
    &&$intuneAndroid['last_reported_at']==='2026-10-18T09:30:00Z'&&str_starts_with($intuneAndroid['reference'],'intune:'),'Intune reports Android with its recorded ownership');
cm_check(array_keys($intuneAndroid)===array_keys($result['items'][1])&&array_keys($intuneAndroid)===array_keys($result['items'][0]),'Android from Intune keeps the closed customer item shape');
cm_check(!str_contains(json_encode($result),'example.invalid')&&!str_contains(json_encode($result),'hardware'),'Intune Android omits personal data and internal fields');
$support=['action'=>'support','scope'=>$scope,'input'=>['reference'=>$result['items'][1]['reference']]];
cm_check(mp_mobile_handle($pdo,$cfg,$support,$transport)['commands']===[],'support guidance creates no command');
$support['input']['reference']='intune:'.str_repeat('0',64);
cm_check(cm_denied(fn()=>mp_mobile_handle($pdo,$cfg,$support,$transport)),'forged device reference refused');
$bad=$request;$bad['scope']['customer_id']=$uuid(11);$before=$calls;
cm_check(cm_denied(fn()=>mp_mobile_handle($pdo,$cfg,$bad,$transport)) && $calls===$before,'foreign customer refused before provider access');
$bad=$request;$bad['scope']['provider_slug']='other';
cm_check(cm_denied(fn()=>mp_mobile_handle($pdo,$cfg,$bad,$transport)),'foreign MSP refused');
$bad=$request;$bad['scope']['session_version']='2.1';
cm_check(cm_denied(fn()=>mp_mobile_handle($pdo,$cfg,$bad,$transport)),'stale session refused');
$revoking=static function(...$args) use ($transport,$root): array { $r=$transport(...$args);cm_feed($root.'/feed.json',[]);return $r; };
cm_check(cm_denied(fn()=>mp_mobile_handle($pdo,$cfg,$request,$revoking)),'mid-request identity revocation suppresses result');
cm_feed($root.'/feed.json');
$moving=static function(...$args) use ($transport,$pdo,$uuid): array { $r=$transport(...$args);$pdo->prepare('UPDATE clients SET suite_customer_id=? WHERE id=10')->execute([$uuid(99)]);return $r; };
cm_check(cm_denied(fn()=>mp_mobile_handle($pdo,$cfg,$request,$moving)),'mid-request customer change suppresses result');
$pdo->prepare('UPDATE clients SET suite_customer_id=? WHERE id=10')->execute([$uuid(10)]);
$failure=static fn(...$args)=>['status'=>403,'body'=>'private provider message'];
$result=mp_mobile_handle($pdo,$cfg,$request,$failure);
cm_check($result['providers']['intune']==='provider_access_required' && count($result['items'])===1 && !str_contains(json_encode($result),'private provider'),'provider outage preserves Android and redacts errors');
$plan=['action'=>'enrollment_plan','scope'=>$scope,'input'=>['platform'=>'ios','ownership'=>'personal']];
cm_check(mp_mobile_handle($pdo,$cfg,$plan,$transport)['automatic_enrollment']===false,'guidance does not enroll a phone');
$CONFIG['intune_management']['bindings'][0]['enrollment_review']=['methods'=>['apple_account_driven_user'],'account_domain'=>'example.test',
    'checked_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-60),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600)];
cm_check(mp_mobile_handle($pdo,$cfg,$plan,$transport)['state']==='ready_for_device_consent','review plus current Graph grants device-consent guidance');
cm_check(mp_mobile_handle($pdo,$cfg,$plan,$failure)['state']==='administrator_setup_required','provider failure suppresses enrollment readiness');
$permissionReview=$CONFIG['intune_management']['bindings'][0]['permission_review'];
unset($CONFIG['intune_management']['bindings'][0]['permission_review']);$before=$calls;
cm_check(mp_mobile_handle($pdo,$cfg,$plan,$transport)['state']==='administrator_setup_required'&&$calls===$before,'enrollment review without permission evidence cannot claim readiness or call provider');
$withoutReview=mp_mobile_handle($pdo,$cfg,$request,$transport);
cm_check($withoutReview['providers']['intune']==='provider_access_required'&&count($withoutReview['items'])===1&&$calls===$before,'missing application review preserves Android and refuses Apple inventory');
$CONFIG['intune_management']['bindings'][0]['permission_review']=$permissionReview;
$CONFIG['intune_management']['bindings'][0]['permission_review']['status']='revoked';$before=$calls;
$revokedReview=mp_mobile_handle($pdo,$cfg,$request,$transport);
cm_check($revokedReview['providers']['intune']==='provider_access_required'&&$calls===$before,'explicitly revoked application evidence prevents provider access');
$CONFIG['intune_management']['bindings'][0]['permission_review']=$permissionReview;
$plan['input']=['platform'=>'macos','ownership'=>'personal'];
$CONFIG['intune_management']['bindings'][0]['enrollment_review']['methods']=['macos_company_portal'];
$personalMac=mp_mobile_handle($pdo,$cfg,$plan,$transport);
cm_check($personalMac['state']==='ready_for_device_consent'&&$personalMac['method']==='macos_company_portal'&&!$personalMac['may_require_erase'],'reviewed personal Mac enrollment stays available');
$plan['input']['ownership']='company';$before=$calls;
$companyMac=mp_mobile_handle($pdo,$cfg,$plan,$transport);
cm_check($companyMac['state']==='administrator_setup_required'&&$companyMac['method']==='macos_automated_device'&&$companyMac['may_require_erase']&&$calls===$before,'personal Mac review cannot mark company Mac ready');
$CONFIG['intune_management']['bindings'][0]['enrollment_review']['methods']=['macos_automated_device'];
cm_check(mp_mobile_handle($pdo,$cfg,$plan,$transport)['state']==='ready_for_device_consent','specific corporate Mac review plus Graph permits device approval guidance');
cm_check(mp_mobile_handle($pdo,$cfg,$plan,$failure)['state']==='administrator_setup_required','corporate Mac provider failure remains setup required');
$CONFIG['intune_management']['bindings'][0]['enrollment_review']['expires_at']=gmdate('Y-m-d\TH:i:s\Z',time()-1);$before=$calls;
cm_check(mp_mobile_handle($pdo,$cfg,$plan,$transport)['state']==='administrator_setup_required'&&$calls===$before,'expired corporate Mac review cannot call provider or claim readiness');
$changedDevice=static function(...$args)use($transport,$pdo):array{$r=$transport(...$args);$pdo->exec('UPDATE android_devices SET client_id=11 WHERE id=1');return $r;};
cm_check(cm_denied(fn()=>mp_mobile_handle($pdo,$cfg,$request,$changedDevice)),'Android reassigned during Intune call suppresses stale disclosure');
$pdo->exec('UPDATE android_devices SET client_id=10 WHERE id=1');
cm_check((int)$pdo->query('SELECT COUNT(*) FROM android_devices')->fetchColumn()===3,'no device/provider mutation');

// Android enrolls through the customer's Intune tenant, gated by the same method-specific review.
$CONFIG['intune_management']['bindings'][0]['enrollment_review']=['methods'=>['android_work_profile'],'account_domain'=>'example.test',
    'checked_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-60),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600)];
$androidPlan=['action'=>'enrollment_plan','scope'=>$scope,'input'=>['platform'=>'android','ownership'=>'personal']];
$androidPersonalPlan=mp_mobile_handle($pdo,$cfg,$androidPlan,$transport);
cm_check($androidPersonalPlan['state']==='ready_for_device_consent'&&$androidPersonalPlan['method']==='android_work_profile'
    &&$androidPersonalPlan['account_domain']==='example.test','reviewed Intune Android work profile is ready for device consent');
cm_check(mp_mobile_handle($pdo,$cfg,$androidPlan,$failure)['state']==='administrator_setup_required','Android provider failure remains setup required');
$androidPlan['input']['ownership']='company';$before=$calls;
$androidCompanyPlan=mp_mobile_handle($pdo,$cfg,$androidPlan,$transport);
cm_check($androidCompanyPlan['state']==='administrator_setup_required'&&$androidCompanyPlan['method']==='android_fully_managed'
    &&$androidCompanyPlan['may_require_erase']&&$calls===$before,'work-profile review cannot mark a company Android device ready');

// Technician view: same exact binding, live Intune list, escaped output, nothing partial on refusal.
require_once $root.'/portal/lib/mobile_devices.php';
$techClients=mp_mobile_tech_clients([['id'=>10,'name'=>'Alpha <Co>','suite_customer_id'=>$uuid(10)],['id'=>11,'name'=>'Beta','suite_customer_id'=>$uuid(11)],
    ['id'=>12,'name'=>'No identity','suite_customer_id'=>null]],'8west',$CONFIG['intune_management']);
cm_check($techClients[0]['binding']!==null&&$techClients[1]['binding']===null&&$techClients[2]['binding']===null,'technician view connects only the exactly bound customer');
cm_check(mp_mobile_tech_clients([['id'=>10,'name'=>'Alpha','suite_customer_id'=>$uuid(10)]],'other',$CONFIG['intune_management'])[0]['binding']===null,'another MSP cannot use the binding');
$techInventory=mp_mobile_tech_inventory($techClients[0]['binding'],dirname(APP_ROOT),$transport);
cm_check($techInventory['state']==='connected'&&array_column($techInventory['items'],'platform')===['android','ios','macos'],'technician inventory lists Android with Apple devices');
$techFailure=mp_mobile_tech_inventory($techClients[0]['binding'],dirname(APP_ROOT),$failure);
cm_check($techFailure===['state'=>'provider_access_required','items'=>[]],'technician view shows no partial list on refusal');
ob_start();mp_mobile_tech_render($techClients,$techClients[0],$techInventory);$html=(string)ob_get_clean();
cm_check(str_contains($html,'Alpha &lt;Co&gt;')&&!str_contains($html,'Alpha <Co>')&&str_contains($html,'Google Pixel 9')&&str_contains($html,'Needs attention')
    &&str_contains($html,'Personal')&&str_contains($html,'2026-10-18 09:30:00 UTC')&&str_contains($html,'mobile_devices.php?client=10'),'technician view renders escaped inventory');
cm_check(!str_contains($html,$uuid(42))&&!str_contains($html,$uuid(30))&&!str_contains($html,$credential)&&!str_contains($html,'synthetic-'),'technician view omits provider identities and secrets');
ob_start();mp_mobile_tech_render($techClients,$techClients[1],null);$html=(string)ob_get_clean();
cm_check(str_contains($html,'Not connected to Intune')&&str_contains($html,'2 other customers are not connected'),'unconnected customer explains setup without contacting Microsoft');
ob_start();mp_mobile_tech_render($techClients,$techClients[0],$techFailure);$html=(string)ob_get_clean();
cm_check(str_contains($html,'Device list unavailable')&&!str_contains($html,'Google Pixel 9'),'refused inventory shows a reason, not devices');

// Phones & tablets: counts by type and compliance, devices that need attention named and listed first,
// the connection checklist on every view, and the Google Android switch for administrators only.
ob_start();mp_mobile_tech_render($techClients,$techClients[0],$techInventory);$html=(string)ob_get_clean();
cm_check(str_contains($html,'<b>3</b> devices')&&str_contains($html,'<b>1</b> Android</span>')&&str_contains($html,'<b>1</b> iPhone or iPad</span>')
    &&str_contains($html,'<b>1</b> Mac</span>')&&str_contains($html,'<b>1</b> needs attention')&&str_contains($html,'<b>1</b> compliance unknown')
    &&str_contains($html,'1 device needs attention')&&str_contains($html,'How to connect a customer'),'technician view counts devices by type and compliance');
$techRow=static fn(string $label,string $compliance): array=>['id'=>$uuid(50),'label'=>$label,'hardware'=>'','platform'=>'macos','ownership'=>'company',
    'compliance'=>$compliance,'os_version'=>'','last_reported_at'=>null];
$techMany=['state'=>'connected','items'=>[$techRow('Fine Mac <ok>','compliant'),$techRow('Late Mac 1 <x>','attention')]];
for($i=2;$i<=7;$i++)$techMany['items'][]=$techRow('Late Mac '.$i,'attention');
ob_start();mp_mobile_tech_render($techClients,$techClients[0],$techMany);$html=(string)ob_get_clean();
$callout=(string)strstr((string)strstr($html,'mp-panel is-warn'),'</p>',true);$table=(string)strstr($html,'<table class="grid" data-phone="stack"><thead><tr><th>Device');
cm_check(str_contains($callout,'7 devices need attention')&&str_contains($callout,'Late Mac 1 &lt;x&gt;')&&!str_contains($callout,'<x>')
    &&str_contains($callout,'Late Mac 5</strong> and 2 more')&&!str_contains($callout,'Late Mac 6')&&str_contains($html,'<b>8</b> Macs</span>')
    &&strpos($table,'Late Mac 7')<strpos($table,'Fine Mac &lt;ok&gt;'),'devices that need attention are named (at most five) and listed first');
ob_start();mp_mobile_tech_render([],null,null);$html=(string)ob_get_clean();
cm_check(str_contains($html,'No customer is connected yet')&&str_contains($html,'Managed Google Play')&&!str_contains($html,'Devices for'),'no connected customer shows the connection checklist');
ob_start();mp_phones_tablets_head('intune',false);$head=(string)ob_get_clean();
cm_check(str_contains($head,'<h2>Phones &amp; tablets</h2>')&&!str_contains($head,'android_devices.php')&&!str_contains($head,'class="seg"'),'technicians get the Intune view without a view switch');
ob_start();mp_phones_tablets_head('intune',true);$head=(string)ob_get_clean();
cm_check(str_contains($head,'href="mobile_devices.php" aria-current="page">Intune devices')&&str_contains($head,'href="android_devices.php">Google Android'),'administrators can switch to the Google Android view');
ob_start();mp_phones_tablets_head('google',true);$head=(string)ob_get_clean();
cm_check(str_contains($head,'href="android_devices.php" aria-current="page">Google Android')&&str_contains($head,'href="mobile_devices.php">Intune devices')
    &&str_contains($head,'Administrators only'),'the Google Android view is the current part of Phones & tablets');

// Run the actual CLI against the disposable checkout. A draft domain can prepare
// discovery before a completed enrollment review; it cannot establish readiness.
mkdir($root.'/tools/intune',0700,true);
copy(__DIR__.'/../../tools/intune/enrollment_discovery.php',$root.'/tools/intune/enrollment_discovery.php');
$config['intune_management']['bindings'][0]['enrollment_review']=['account_domain'=>'example.test'];
file_put_contents($root.'/portal/config/config.php','<?php return '.var_export($config,true).';');
$artifact=static function(string $customer,string $domain)use($root):array{
    $process=proc_open([PHP_BINARY,$root.'/tools/intune/enrollment_discovery.php','--provider=8west','--customer='.$customer,'--domain='.$domain],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('CLI fixture unavailable');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    return ['exit'=>proc_close($process),'out'=>$out,'err'=>$err];
};
$printed=$artifact($uuid(10),'example.test');
cm_check($printed['exit']===0&&$printed['err']===''&&json_decode($printed['out'],true)===mp_intune_discovery($uuid(30)),'CLI prepares exact discovery before readiness review');
foreach([[$uuid(11),'example.test'],[$uuid(10),'foreign.test']]as[$customer,$domain]){
    $printed=$artifact($customer,$domain);cm_check($printed['exit']===1&&$printed['out']==='','CLI refuses substituted customer or domain');
}
unlink($root.'/portal/config/config.php');
$printed=$artifact($uuid(10),'example.test');
cm_check($printed['exit']===1&&$printed['out']===''&&!str_contains($printed['err'],$root),'CLI missing config refuses without path disclosure');
echo 'Customer mobile checks ('.$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)."): $checks passed\n";
