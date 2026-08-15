<?php
/** Executed MySQL 8 proof for client credential lifecycle and discovery-independent /32 tests. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP client secrets DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_client_secrets';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function snmp_client_db_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function snmp_client_db_rejects(callable$call):bool{try{$call();return false;}catch(Throwable$e){return true;}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-client-db-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;$rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);};register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
try{
 $opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
 $admin=new PDO($dsn,$user,$pass,$opts);$admin->exec("DROP DATABASE IF EXISTS $quoted");$admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
 $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$opts);$pdo->exec("SET time_zone = '+00:00'");
 $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,username VARCHAR(64) NOT NULL DEFAULT '',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,name VARCHAR(128) NOT NULL DEFAULT '',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,name VARCHAR(128) NOT NULL DEFAULT '',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,hostname VARCHAR(128) NOT NULL DEFAULT '',display_name VARCHAR(128) NOT NULL DEFAULT '',os_name VARCHAR(128) NOT NULL DEFAULT '',agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 define('MP_SNMP_APPLIER_PURE_TESTS',true);require_once dirname(__DIR__,2).'/tools/deploy/apply_snmp_foundation_migration.php';
 foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-13_phase7_3_snmp_client_secrets.sql']as$file){$sql=file_get_contents(dirname(__DIR__).'/db/migrations/'.$file);if(!is_string($sql))throw new RuntimeException("migration missing: $file");$statements=mp_snmp_split_statements(mp_snmp_exec_section(str_replace(["\r\n","\r"],"\n",$sql)));foreach($statements as$statement)$pdo->exec($statement);}
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
  'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_client_secrets.php']as$file)
  if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);$settings=['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 define('MP_SNMP_CLIENT_SECRETS_TEST_MODE',true);
 require_once $root.'/portal/lib/snmp_client_secrets.php';
 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");$pdo->exec("INSERT INTO users(id,tenant_id,username)VALUES(1,1,'admin-one'),(2,2,'admin-two')");
 $pdo->exec("INSERT INTO clients(id,tenant_id,name)VALUES(11,1,'One'),(21,2,'Two')");$pdo->exec("INSERT INTO sites(id,client_id,name)VALUES(111,11,'One Site'),(211,21,'Two Site')");
 $pdo->exec("INSERT INTO agents(id,tenant_id,client_id,site_id,hostname,os_name,agent_version,last_seen_at,capabilities_json)VALUES
  (101,1,11,111,'ONE-DC','Microsoft Windows 11','1.17.1',NOW(),'[\"snmp_collector\"]'),
  (201,2,21,211,'TWO-DC','Microsoft Windows 11','1.17.1',NOW(),'[\"snmp_collector\"]')");

 $fixtureOne=implode('-',['test','password']);$fixtureTwo=implode('-',['other','password']);
 $credential=snmp_client_credential_create($pdo,1,11,1,['label'=>'One v3','security_level'=>'auth_priv','username'=>'milepost_ro','auth_protocol'=>'sha1','password'=>$fixtureOne,'password_confirm'=>$fixtureOne]);
 $other=snmp_client_credential_create($pdo,2,21,2,['label'=>'Two v3','security_level'=>'auth_priv','username'=>'milepost_ro','auth_protocol'=>'sha1','password'=>$fixtureTwo,'password_confirm'=>$fixtureTwo]);
 snmp_client_db_t('two tenants can store same username with separate encrypted credentials',$credential>0&&$other>0&&$credential!==$other);
 $stored=$pdo->query("SELECT secret_enc FROM network_credentials WHERE id=$credential")->fetchColumn();
 snmp_client_db_t('database never stores the submitted password as plaintext',is_string($stored)&&!str_contains($stored,$fixtureOne));
 $profile=snmp_client_profile_create($pdo,1,11,1,['name'=>'One scope','cidrs'=>'192.168.0.0/24','site_id'=>111,'credential_id'=>$credential,'agent_id'=>101]);
 $otherProfile=snmp_client_profile_create($pdo,2,21,2,['name'=>'Two scope','cidrs'=>'192.168.0.0/24','site_id'=>211,'credential_id'=>$other,'agent_id'=>201]);
 $disabled=$pdo->query("SELECT p.is_enabled,n.is_enabled FROM network_scan_profiles p JOIN network_collectors n ON n.profile_id=p.id WHERE p.id=$profile")->fetch();
 snmp_client_db_t('UI-created profile and collector persist disabled',is_array($disabled)&&(int)$disabled['is_enabled']===0);
 snmp_client_db_t('cross-tenant rotation is refused without changing ciphertext',snmp_client_db_rejects(static function()use($pdo,$credential):void{snmp_client_credential_rotate($pdo,2,21,$credential,2,'attacker-value','attacker-value');})
  &&$pdo->query("SELECT secret_enc FROM network_credentials WHERE id=$credential")->fetchColumn()===$stored);

 $testId=snmp_client_credential_test_queue($pdo,1,11,$profile,$credential,101,1,'192.168.0.145/32',false);
 snmp_client_db_t('queued /32 advertises only to its exact tenant/client agent',snmp_credential_test_pending_for_agent($pdo,101,1,false)&&!snmp_credential_test_pending_for_agent($pdo,201,2,false));
 snmp_client_db_t('one active test per agent is database-fenced',snmp_client_db_rejects(static function()use($pdo,$profile,$credential):void{snmp_client_credential_test_queue($pdo,1,11,$profile,$credential,101,1,'192.168.0.51/32',false);}));
 snmp_client_db_t('an active one-target test fences profile rebinding',snmp_client_db_rejects(static function()use($pdo,$profile):void{
  mp_active_tenant_write($pdo,1,static function(PDO$tx)use($profile):void{snmp_client_secret_assert_profile_no_active_test($tx,1,11,$profile);});
 }));
 $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$claim=snmp_credential_test_claim($pdo,101,$now,$settings,false);$lease=$claim['lease']??[];
 snmp_client_db_t('discovery-off runtime claims the explicit test only',($claim['status']??'')==='assigned'&&!$settings['discovery_enabled']&&($lease['cidrs']??[])===['192.168.0.145/32']&&!($lease['polling_enabled']??true));
 $bearer=str_repeat('B',43);$material=snmp_credential_test_materialize($pdo,101,$bearer,$lease,$settings,false);
 $opened=snmp_polling_envelope_open($material['credential']??[],$bearer,$profile,(int)$lease['generation']);$delivered=is_string($opened)?json_decode($opened,true):null;
 snmp_client_db_t('assignment delivers the right credential only inside the bearer-bound envelope',is_array($delivered)&&($delivered['auth_secret']??'')===$fixtureOne&&($delivered['privacy_secret']??'')===$fixtureOne);
 snmp_client_db_t('foreign tenant cannot materialize another client test',snmp_client_db_rejects(static function()use($pdo,$bearer,$lease,$settings):void{snmp_credential_test_materialize($pdo,201,$bearer,$lease,$settings,false);}));
 $renew=snmp_credential_test_renew($pdo,101,(string)$lease['lease_token'],(int)$lease['generation'],$now,$settings,false);
 snmp_client_db_t('same-second one-host renewal remains valid',!empty($renew['matched'])&&($renew['status']??'')==='renewed');
 $report=['run_id'=>$testId,'profile_id'=>$profile,'generation'=>(int)$lease['generation'],'lease_token'=>(string)$lease['lease_token'],
  'status'=>'completed','failure_code'=>'','hosts_attempted'=>1,'hosts_reachable'=>1,'devices_identified'=>1,'is_truncated'=>false,
  'devices'=>[['ip'=>'192.168.0.145','engine_id'=>'80001F8880AABBCCDDEE','chassis_id'=>'','base_mac'=>'001122334455','serial_number'=>'','sys_object_id'=>'1.3.6.1.4.1.41112','sys_name'=>'AP','sys_description'=>'UniFi','vendor'=>'','model'=>'']]];
 $accepted=snmp_credential_test_ingest_report($pdo,101,$report);$credRow=$pdo->query("SELECT last_test_status,last_test_code,last_tested_at FROM network_credentials WHERE id=$credential")->fetch();
 snmp_client_db_t('passed diagnostic updates the connected credential status',($accepted['status']??'')==='stored'&&is_array($credRow)&&$credRow['last_test_status']==='ok'&&$credRow['last_test_code']==='passed'&&$credRow['last_tested_at']!==null);
 snmp_client_db_t('diagnostic response stores no discovered inventory',(int)$pdo->query('SELECT COUNT(*) FROM network_devices')->fetchColumn()===0&&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_runs')->fetchColumn()===0);
 $retry=snmp_credential_test_ingest_report($pdo,101,$report);snmp_client_db_t('matching terminal report retry is idempotent',($retry['status']??'')==='already_reported');
 $release=snmp_credential_test_release($pdo,101,(string)$lease['lease_token'],(int)$lease['generation']);snmp_client_db_t('terminal diagnostic lease releases without changing its outcome',!empty($release['matched'])&&($release['status']??'')==='released');

 $second=snmp_client_credential_test_queue($pdo,1,11,$profile,$credential,101,1,'192.168.0.51/32',false);$claim2=snmp_credential_test_claim($pdo,101,null,$settings,false);$lease2=$claim2['lease']??[];
 snmp_credential_test_materialize($pdo,101,$bearer,$lease2,$settings,false);
 $failure=['run_id'=>$second,'profile_id'=>$profile,'generation'=>(int)$lease2['generation'],'lease_token'=>(string)$lease2['lease_token'],
  'status'=>'failed','failure_code'=>'auth_report_rejected','hosts_attempted'=>1,'hosts_reachable'=>0,'devices_identified'=>0,'is_truncated'=>false,'devices'=>[]];
 snmp_credential_test_ingest_report($pdo,101,$failure);$failed=$pdo->query("SELECT last_test_status,last_test_code FROM network_credentials WHERE id=$credential")->fetch();
 snmp_client_db_t('authentication rejection persists only its fixed safe category',is_array($failed)&&$failed['last_test_status']==='failed'&&$failed['last_test_code']==='auth_report_rejected');
 $receipts=$pdo->query("SELECT event_type,outcome_code,target_cidr FROM network_credential_receipts WHERE tenant_id=1 AND client_id=11 ORDER BY id")->fetchAll();
 snmp_client_db_t('lifecycle and terminal test receipts are direct-owned and fixed-shape',count($receipts)>=6&&array_reduce($receipts,static fn(bool$ok,array$r):bool=>$ok&&in_array($r['outcome_code'],['none','passed','auth_report_rejected'],true),true));

 $blockedQueue=snmp_client_db_rejects(static function()use($pdo,$profile,$credential):void{
  snmp_client_credential_test_queue($pdo,1,11,$profile,$credential,101,1,'192.168.0.145/32',true);
 });
 snmp_client_db_t('a stop or pilot fence refuses a new one-target test before insertion',$blockedQueue);
 $fencedOne=snmp_client_credential_test_queue($pdo,1,11,$profile,$credential,101,1,'192.168.0.145/32',false);
 $fencedTwo=snmp_client_credential_test_queue($pdo,2,21,$otherProfile,$other,201,2,'192.168.0.145/32',false);
 snmp_client_db_t('the runtime fence hides pending work and refuses a claim without changing another tenant',
  !snmp_credential_test_pending_for_agent($pdo,101,1,true)
  &&(snmp_credential_test_claim($pdo,101,$now,$settings,true)['status']??'')==='disabled'
  &&snmp_credential_test_pending_for_agent($pdo,201,2,false));
 $fencedClaim=snmp_credential_test_claim($pdo,101,$now,$settings,false);$fencedLease=$fencedClaim['lease']??[];
 $materialStopped=snmp_client_db_rejects(static function()use($pdo,$bearer,$fencedLease,$settings):void{
  snmp_credential_test_materialize($pdo,101,$bearer,$fencedLease,$settings,true);
 });
 $materialState=$pdo->query("SELECT request_status,lease_token_hash,lease_expires_at FROM network_credential_tests WHERE id=$fencedOne")->fetch();
 snmp_client_db_t('materialization fails closed and unconditionally releases its in-flight test',
  $materialStopped&&is_array($materialState)&&$materialState['request_status']==='cancelled'
  &&$materialState['lease_token_hash']===null&&$materialState['lease_expires_at']===null);
 $renewId=snmp_client_credential_test_queue($pdo,1,11,$profile,$credential,101,1,'192.168.0.51/32',false);
 $renewClaim=snmp_credential_test_claim($pdo,101,$now,$settings,false);$renewLease=$renewClaim['lease']??[];
 $renewStopped=snmp_credential_test_renew($pdo,101,(string)($renewLease['lease_token']??''),(int)($renewLease['generation']??0),$now,$settings,true);
 $renewState=$pdo->query("SELECT request_status,lease_token_hash,lease_expires_at FROM network_credential_tests WHERE id=$renewId")->fetch();
 snmp_client_db_t('renewal at the fence expires and releases only the matching diagnostic lease',
  !empty($renewStopped['matched'])&&($renewStopped['status']??'')==='expired'&&is_array($renewState)
  &&$renewState['request_status']==='cancelled'&&$renewState['lease_token_hash']===null&&$renewState['lease_expires_at']===null);
 $resumeId=snmp_client_credential_test_queue($pdo,1,11,$profile,$credential,101,1,'192.168.0.145/32',false);
 $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$pdo->beginTransaction();
 $cancelledOne=snmp_credential_tests_emergency_cancel_transaction($pdo,1);$pdo->commit();
 $resumeState=$pdo->query("SELECT request_status,lease_token_hash,lease_expires_at FROM network_credential_tests WHERE id=$resumeId")->fetch();
 snmp_client_db_t('emergency cleanup is tenant-safe and makes preexisting tests non-resumable after the fence clears',
  $cancelledOne===1&&is_array($resumeState)&&$resumeState['request_status']==='cancelled'
  &&$resumeState['lease_token_hash']===null&&$resumeState['lease_expires_at']===null
  &&!snmp_credential_test_pending_for_agent($pdo,101,1,false)
  &&(snmp_credential_test_claim($pdo,101,$now,$settings,false)['status']??'')==='no_assignment'
  &&(string)$pdo->query("SELECT request_status FROM network_credential_tests WHERE id=$fencedTwo")->fetchColumn()==='queued');
 $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$pdo->beginTransaction();
 $cancelledTwo=snmp_credential_tests_emergency_cancel_transaction($pdo,2);$pdo->commit();
 $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$pdo->beginTransaction();
 $cancelledAgain=snmp_credential_tests_emergency_cancel_transaction($pdo,1);$pdo->commit();
 snmp_client_db_t('emergency cancellation is idempotent and preserves the other tenant until explicitly visited',
  $cancelledTwo===1&&$cancelledAgain===0);

 $pdo->exec("INSERT INTO network_devices(tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,sys_description,device_status)VALUES
  (1,11,111,$profile,'".str_repeat('1',64)."','engine_id','OneAP','UniFi access point','reachable'),
  (2,21,211,$otherProfile,'".str_repeat('2',64)."','engine_id','TwoAP','Other tenant access point','reachable')");
 $oneDevice=(int)$pdo->query("SELECT id FROM network_devices WHERE tenant_id=1")->fetchColumn();$twoDevice=(int)$pdo->query("SELECT id FROM network_devices WHERE tenant_id=2")->fetchColumn();
 $pdo->exec("INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary)VALUES
  (1,$oneDevice,'192.168.0.145',32,1),(2,$twoDevice,'192.168.0.145',32,1)");
 $pdo->exec("UPDATE network_scan_profiles SET is_enabled=1 WHERE tenant_id=1 AND id=$profile");
 $pdo->exec("UPDATE network_collectors SET collector_role='standby',is_enabled=1
  WHERE tenant_id=1 AND profile_id=$profile AND agent_id=101");
 $dataOne=snmp_client_secret_page_data($pdo,1,11);$dataTwo=snmp_client_secret_page_data($pdo,2,21);
 snmp_client_db_t('client page models do not cross tenants with overlapping addresses',count($dataOne['credentials'])===1&&$dataOne['credentials'][0]['label']==='One v3'
  &&count($dataTwo['credentials'])===1&&$dataTwo['credentials'][0]['label']==='Two v3'
  &&count($dataOne['devices'])===1&&$dataOne['devices'][0]['sys_name']==='OneAP'&&$dataOne['devices'][0]['ip_address']==='192.168.0.145'
  &&count($dataTwo['devices'])===1&&$dataTwo['devices'][0]['sys_name']==='TwoAP');
 snmp_client_db_t('an enabled standby binding is presented as active monitoring',
  count($dataOne['profiles'])===1&&(int)$dataOne['profiles'][0]['is_enabled']===1
  &&(int)$dataOne['profiles'][0]['collector_enabled']===1
  &&(string)$dataOne['profiles'][0]['enabled_agent_names']==='ONE-DC');
 $pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=1 AND id=$profile");
 $pdo->exec("UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=1 AND profile_id=$profile AND agent_id=101");
 snmp_client_credential_disable($pdo,1,11,$credential,1);$state=$pdo->query("SELECT is_active FROM network_credentials WHERE id=$credential")->fetchColumn();
 snmp_client_db_t('explicit disable closes future test advertisement without enabling anything',(int)$state===0&&!snmp_credential_test_pending_for_agent($pdo,101,1,false)
  &&(int)$pdo->query('SELECT SUM(is_enabled) FROM network_scan_profiles')->fetchColumn()===0&&(int)$pdo->query('SELECT SUM(is_enabled) FROM network_collectors')->fetchColumn()===0);
}catch(Throwable$e){fwrite(STDERR,'SNMP client secrets DB test error: '.$e->getMessage()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
