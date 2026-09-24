<?php
/** Hermetic Android Management connector tests: fake Google transport + two-tenant SQLite. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$pass=0;$fail=0;
function android_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok   $name\n";}else{$fail++;echo"FAIL $name\n";}}
function android_throws(callable$fn,string$class):bool{try{$fn();}catch(Throwable$e){return$e instanceof$class;}return false;}

$repo=dirname(__DIR__,2);$parent=realpath(sys_get_temp_dir());$prefix='mp-android-test-';
if($parent===false)exit(2);$root=$parent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(8));
$cleanup=static function()use($root,$parent,$prefix):void{$real=realpath($root);if($real===false||is_link($root)||!str_starts_with(basename($real),$prefix))return;
 $rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$parent);if(!str_starts_with($rn,$pn.'/'))return;
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($it as$p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);};
register_shutdown_function($cleanup);
if(!mkdir($root.'/portal/lib',0700,true)||!mkdir($root.'/portal/config',0700,true)||!mkdir($root.'/protected',0700,true))exit(2);
foreach(['bootstrap.php','tenancy.php','android_management.php']as$f)if(!copy($repo.'/portal/lib/'.$f,$root.'/portal/lib/'.$f))exit(2);
$credential=$root.'-credential.json';
file_put_contents($credential,"test seam never reads this file\n");@chmod($credential,0600);
register_shutdown_function(static function()use($credential):void{if(is_file($credential)&&!is_link($credential))@unlink($credential);});
$config="<?php\nreturn ".var_export(['db'=>['host'=>'unused','name'=>'unused','user'=>'unused','pass'=>'','charset'=>'utf8mb4'],
 'android_management'=>[
   'connections'=>['default'=>['project_id'=>'milepost-test-project','credential_file'=>$credential]],
   'enterprise_bindings'=>[
     'canonical_pixel'=>['connection_ref'=>'default','enterprise_name'=>'enterprises/LC01','suite_customer_id'=>'01234567-89ab-4def-8abc-0123456789ab'],
     'other_tenant'=>['connection_ref'=>'default','enterprise_name'=>'enterprises/OTHER','suite_customer_id'=>'11234567-89ab-4def-8abc-0123456789ab'],
   ],
 ]],true).";\n";
file_put_contents($root.'/portal/config/config.php',$config);
require_once $root.'/portal/lib/android_management.php';
require_once $repo.'/portal/lib/android_management_view.php';
if(!function_exists('e')){function e(string$s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}}

android_t('enterprise resource name is exact and bounded',android_enterprise_name('enterprises/LC01')==='enterprises/LC01'
 &&android_enterprise_name('projects/p/enterprises/LC01')===null&&android_enterprise_name("enterprises/a\n")===null);
android_t('device projection rejects another enterprise',android_device_projection(['name'=>'enterprises/OTHER/devices/d1'],'enterprises/LC01')===null);
$projected=android_device_projection(['name'=>'enterprises/LC01/devices/d1','managementMode'=>'DEVICE_OWNER',
 'policyCompliant'=>true,'lastStatusReportTime'=>'2026-09-23T12:34:56Z','hardwareInfo'=>['manufacturer'=>'Google','model'=>'Pixel']], 'enterprises/LC01');
android_t('projection keeps report time and Android facts',is_array($projected)&&$projected['management_mode']==='DEVICE_OWNER'
 &&$projected['last_status_report_at']==='2026-09-23 12:34:56'&&$projected['manufacturer']==='Google'&&$projected['display_name']==='');
android_t('Google user resource is never presented as device display name',android_device_projection([
 'name'=>'enterprises/LC01/devices/d3','userName'=>'enterprises/LC01/users/u1'],'enterprises/LC01')['display_name']==='');
android_t('missing provider timestamp remains unknown',android_device_projection(['name'=>'enterprises/LC01/devices/d2'],'enterprises/LC01')['last_status_report_at']===null);
android_t('timestamp parser rejects human phrases and invalid calendar dates',android_api_time('tomorrow')===null&&android_api_time('2026-02-31T01:02:03Z')===null);
android_t('protected connection is ready without putting credentials in config',android_connection_config('default')!==null
 &&!str_contains($config,'private_key'));
$insideCredential=$root.'/portal/config/inside.json';file_put_contents($insideCredential,"never accepted\n");
android_t('credential path cannot resolve inside repository tree',android_connection_config('default',['connections'=>['default'=>[
 'project_id'=>'milepost-test-project','credential_file'=>$insideCredential]]])===null);

$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('CREATE TABLE tenants(id INTEGER PRIMARY KEY,status TEXT NOT NULL)');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER NOT NULL)');
$pdo->exec('CREATE TABLE clients(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,name TEXT NOT NULL,suite_customer_id TEXT,suite_customer_version INTEGER NOT NULL DEFAULT 0)');
$pdo->exec('CREATE TABLE android_enterprise_mappings(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,client_id INTEGER NOT NULL,suite_customer_id TEXT NOT NULL,binding_ref TEXT NOT NULL UNIQUE,enterprise_name TEXT NOT NULL UNIQUE,connection_ref TEXT NOT NULL,provider_verified_at TEXT,last_sync_status TEXT NOT NULL DEFAULT "never",last_sync_error TEXT NOT NULL DEFAULT "",last_sync_started_at TEXT,last_sync_finished_at TEXT,sync_revision INTEGER NOT NULL DEFAULT 0,created_by INTEGER,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec('CREATE TABLE android_devices(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,client_id INTEGER NOT NULL,mapping_id INTEGER NOT NULL,resource_name TEXT NOT NULL UNIQUE,device_id TEXT NOT NULL,display_name TEXT NOT NULL,manufacturer TEXT NOT NULL,model TEXT NOT NULL,serial_number TEXT NOT NULL,management_mode TEXT NOT NULL,desired_state TEXT NOT NULL,applied_state TEXT NOT NULL,policy_compliant INTEGER,api_level INTEGER,enrollment_time TEXT,last_status_report_at TEXT,last_policy_sync_at TEXT,inventory_state TEXT NOT NULL,first_seen_at TEXT DEFAULT CURRENT_TIMESTAMP,last_seen_in_sync_at TEXT NOT NULL,missing_since TEXT,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec("INSERT INTO tenants VALUES(1,'active'),(2,'active');INSERT INTO users VALUES(1,1),(2,2)");
$pdo->exec("INSERT INTO clients(tenant_id,name,suite_customer_id,suite_customer_version) VALUES
 (1,'Canonical Customer','01234567-89ab-4def-8abc-0123456789ab',1),(1,'Legacy Customer',NULL,0),
 (2,'Other Tenant','11234567-89ab-4def-8abc-0123456789ab',1)");

$customers=android_managed_customers($pdo,1);
android_t('mapping choices are canonical suite-managed customers only',count($customers)===1&&$customers[0]['name']==='Canonical Customer');
android_t('posted customer cannot cross tenant',android_throws(fn()=>android_mapping_create($pdo,1,3,'canonical_pixel',1),AndroidManagementInvalid::class));
android_t('legacy local client cannot be mapped',android_throws(fn()=>android_mapping_create($pdo,1,2,'canonical_pixel',1),AndroidManagementInvalid::class));
android_t('tenant sees only operator bindings for its canonical customer',count(android_available_bindings($pdo,1))===1&&android_available_bindings($pdo,1)[0]['binding_ref']==='canonical_pixel');
android_t('arbitrary enterprise input is not a mapping option',android_throws(fn()=>android_mapping_create($pdo,1,1,'enterprises/GUESSED',1),AndroidManagementInvalid::class));
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=1");
android_t('suspended tenant cannot create mapping',android_throws(fn()=>android_mapping_create($pdo,1,1,'canonical_pixel',1),Throwable::class));
$pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
$mappingId=android_mapping_create($pdo,1,1,'canonical_pixel',1);
android_t('mapping stores tenant plus canonical customer identity',$mappingId===1
 &&$pdo->query('SELECT tenant_id||":"||client_id||":"||suite_customer_id FROM android_enterprise_mappings')->fetchColumn()
   ==='1:1:01234567-89ab-4def-8abc-0123456789ab');
android_t('other tenant cannot resolve mapping',android_mapping_owned($pdo,2,$mappingId)===null);

$requests=[];
$transport=static function(string$method,string$url,array$headers,string$body,int$max)use(&$requests):array{
 $requests[]=[$method,$url,$headers,$body,$max];
 if($url==='https://oauth2.googleapis.com/token')return['status'=>200,'body'=>'{"access_token":"fake-access-token-abcdefghijklmnopqrstuvwxyz","token_type":"Bearer","expires_in":3600}'];
 if(str_contains($url,'pageToken=next'))return['status'=>200,'body'=>json_encode(['devices'=>[['name'=>'enterprises/LC01/devices/d2','managementMode'=>'PROFILE_OWNER','policyCompliant'=>false]]])];
 return['status'=>200,'body'=>json_encode(['devices'=>[['name'=>'enterprises/LC01/devices/d1','userName'=>'Frankie Pixel','managementMode'=>'DEVICE_OWNER','policyCompliant'=>true,'lastStatusReportTime'=>'2026-09-23T12:34:56Z','hardwareInfo'=>['manufacturer'=>'Google','model'=>'Pixel 10']]],'nextPageToken'=>'next'])];
};
$fakeToken=static fn(array$c,callable$t):string=>'fake-access-token-abcdefghijklmnopqrstuvwxyz';
$objectTransport=static fn(string$m,string$u,array$h,string$b,int$max):array=>['status'=>200,'body'=>'{"devices":{}}'];
android_t('provider refuses a JSON object where the devices list is required',android_throws(
 fn()=>android_provider_devices('enterprises/LC01',['credential_file'=>'unused','project_id'=>'milepost-test-project'],$objectTransport,$fakeToken),
 AndroidManagementUnavailable::class));
$result=android_sync($pdo,1,$mappingId,$transport,null,$fakeToken);
android_t('fake paginated transport syncs complete inventory',$result['devices']===2
 &&(int)$pdo->query('SELECT COUNT(*) FROM android_devices')->fetchColumn()===2);
android_t('only read-only provider device requests are made',count(array_filter($requests,fn($r)=>str_contains($r[1],'androidmanagement.googleapis.com')))===2
 &&count(array_filter($requests,fn($r)=>str_contains($r[1],'androidmanagement.googleapis.com')&&$r[0]!=='GET'))===0);
android_t('successful provider response verifies mapping',$pdo->query("SELECT last_sync_status||':'||(provider_verified_at IS NOT NULL) FROM android_enterprise_mappings")->fetchColumn()==='ok:1');
android_t('inventory has no desktop online classification',!array_key_exists('online',android_devices_for_tenant($pdo,1)[0]));

$failTransport=static function(string$method,string$url,array$headers,string$body,int$max):array{
 if($url==='https://oauth2.googleapis.com/token')return['status'=>200,'body'=>'{"access_token":"fake-access-token-abcdefghijklmnopqrstuvwxyz","token_type":"Bearer"}'];
 return['status'=>503,'body'=>'{}'];
};
android_t('provider failure is bounded and typed',android_throws(fn()=>android_sync($pdo,1,$mappingId,$failTransport,null,$fakeToken),AndroidManagementUnavailable::class));
android_t('failed partial sync does not mark devices missing',(int)$pdo->query("SELECT COUNT(*) FROM android_devices WHERE inventory_state='reported'")->fetchColumn()===2);

$oneTransport=static function(string$method,string$url,array$headers,string$body,int$max):array{
 if($url==='https://oauth2.googleapis.com/token')return['status'=>200,'body'=>'{"access_token":"fake-access-token-abcdefghijklmnopqrstuvwxyz","token_type":"Bearer"}'];
 return['status'=>200,'body'=>'{"devices":[{"name":"enterprises/LC01/devices/d1","managementMode":"DEVICE_OWNER"}]}'];
};
android_sync($pdo,1,$mappingId,$oneTransport,null,$fakeToken);
android_t('only a complete later sync marks an absent device missing',(int)$pdo->query("SELECT COUNT(*) FROM android_devices WHERE inventory_state='missing'")->fetchColumn()===1);

$mutationRejected=android_throws(function()use($pdo,$mappingId,$oneTransport,$fakeToken):void{
 android_sync($pdo,1,$mappingId,$oneTransport,static function(PDO$db):void{
  $db->exec("UPDATE android_enterprise_mappings SET connection_ref='changed' WHERE id=1");
 },$fakeToken);
},AndroidManagementUnavailable::class);
android_t('mapping mutation between fetch and store is rejected and recorded',$mutationRejected
 &&$pdo->query("SELECT last_sync_status||':'||last_sync_error FROM android_enterprise_mappings WHERE id=1")->fetchColumn()==='failed:stale_sync');
$pdo->exec("UPDATE android_enterprise_mappings SET connection_ref='default' WHERE id=1");

$CONFIG['android_management']['enterprise_bindings']=[];
android_t('removed operator approval prevents another provider read',android_throws(fn()=>android_sync($pdo,1,$mappingId,$oneTransport,null,$fakeToken),AndroidManagementUnavailable::class));
$revokedState=android_setup_state($pdo,1);
android_t('revoked binding returns the connection to setup required',$revokedState['state']==='setup_required'
 &&$revokedState['provider_verified']===false&&$revokedState['mappings'][0]['setup_ready']===false);
$CONFIG['android_management']['enterprise_bindings']['canonical_pixel']=['connection_ref'=>'default','enterprise_name'=>'enterprises/LC01','suite_customer_id'=>'01234567-89ab-4def-8abc-0123456789ab'];

$postFetchRevoked=android_throws(function()use($pdo,$mappingId,$oneTransport,$fakeToken,&$CONFIG):void{
 android_sync($pdo,1,$mappingId,$oneTransport,static function()use(&$CONFIG):void{
  $CONFIG['android_management']['enterprise_bindings']=[];
 },$fakeToken);
},AndroidManagementUnavailable::class);
android_t('approval revoked after provider read records a failed current revision',$postFetchRevoked
 &&$pdo->query("SELECT last_sync_status||':'||last_sync_error FROM android_enterprise_mappings WHERE id=1")->fetchColumn()==='failed:binding_not_approved');
$CONFIG['android_management']['enterprise_bindings']['canonical_pixel']=['connection_ref'=>'default','enterprise_name'=>'enterprises/LC01','suite_customer_id'=>'01234567-89ab-4def-8abc-0123456789ab'];

$pdo->exec("INSERT INTO android_devices(tenant_id,client_id,mapping_id,resource_name,device_id,display_name,manufacturer,model,serial_number,management_mode,desired_state,applied_state,policy_compliant,api_level,enrollment_time,last_status_report_at,last_policy_sync_at,inventory_state,last_seen_in_sync_at,missing_since)
 VALUES(2,3,999,'enterprises/LC01/devices/collision','collision','','','','','','','',NULL,NULL,NULL,NULL,NULL,'reported','2026-09-23 00:00:00',NULL)");
$collisionTransport=static function(string$method,string$url,array$headers,string$body,int$max):array{
 if($url==='https://oauth2.googleapis.com/token')return['status'=>200,'body'=>'{"access_token":"fake-access-token-abcdefghijklmnopqrstuvwxyz","token_type":"Bearer"}'];
 return['status'=>200,'body'=>'{"devices":[{"name":"enterprises/LC01/devices/collision"}]}'];
};
android_t('resource collision cannot overwrite another owner',android_throws(fn()=>android_sync($pdo,1,$mappingId,$collisionTransport,null,$fakeToken),AndroidManagementUnavailable::class)
 &&(int)$pdo->query("SELECT tenant_id FROM android_devices WHERE device_id='collision'")->fetchColumn()===2
 &&$pdo->query("SELECT last_sync_status||':'||last_sync_error FROM android_enterprise_mappings WHERE id=1")->fetchColumn()==='failed:resource_owner_collision');

ob_start();android_render_page(['state'=>'configured_unverified','schema_ready'=>true,
 'bindings'=>[['binding_ref'=>'canonical_pixel','client_name'=>'Customer <One>','enterprise_name'=>'enterprises/LC01']],
 'connections'=>['default'=>true],'mappings'=>[]],[['id'=>1,'name'=>'Customer <One>']],[],str_repeat('a',64));$html=(string)ob_get_clean();
android_t('pure view renders configured-unverified setup safely',str_contains($html,'Configured, waiting for provider verification')
 &&str_contains($html,'Customer &lt;One&gt;')&&!str_contains($html,'Customer <One>'));

echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
