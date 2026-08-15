<?php
/** Executed MySQL 8 proof for credential materialization and tenant-fenced result ingestion. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP polling DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_polling';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function snmp_poll_db_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-poll-db-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;$rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);};register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
try{
 $opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
 $admin=new PDO($dsn,$user,$pass,$opts);$admin->exec("DROP DATABASE IF EXISTS $quoted");$admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
 $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$opts);$pdo->exec("SET time_zone = '+00:00'");
 $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec('CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
 $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
 $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
 $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,os_name VARCHAR(128) NOT NULL DEFAULT '',agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 define('MP_SNMP_APPLIER_PURE_TESTS',true);require_once dirname(__DIR__,2).'/tools/deploy/apply_snmp_foundation_migration.php';
 $sql=file_get_contents(dirname(__DIR__).'/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql');if(!is_string($sql))throw new RuntimeException('migration missing');
 $statements=mp_snmp_split_statements(mp_snmp_exec_section(str_replace(["\r\n","\r"],"\n",$sql)));foreach($statements as$statement)$pdo->exec($statement);
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php']as$file)if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);$settings=['discovery_enabled'=>true,'polling_enabled'=>true,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 require_once $root.'/portal/lib/snmp_polling.php';
 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");$pdo->exec('INSERT INTO users(id,tenant_id)VALUES(1,1),(2,2)');
 $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(11,1),(21,2)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(111,11),(211,21)');
 $pdo->exec("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json)VALUES
  (101,1,11,111,'Microsoft Windows 11','1.17.0',NOW(),'[\"snmp_collector\"]'),
  (201,2,21,211,'Microsoft Windows 11','1.17.0',NOW(),'[\"snmp_collector\"]')");
 $encryptedFixture=snmp_secret_encrypt('{"auth_secret":"auth1234","privacy_secret":"priv1234"}',$master,1,11,'v3',1);
 $insert=$pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(10,1,11,'v3','v3','auth_priv','poller','sha256','aes128',?,1,1)");$insert->execute([$encryptedFixture]);
 $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled)VALUES(100,1,11,111,10,'poll',JSON_ARRAY('10.0.0.0/24'),1)");
 $pdo->exec("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,100,101,'primary',1,1)");
 $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$claim=snmp_collector_claim($pdo,101,$now,$settings);
 snmp_poll_db_t('eligible current agent claims the enabled profile',($claim['status']??'')==='assigned');$lease=$claim['lease']??[];$bearer=str_repeat('B',43);
 $material=snmp_polling_materialize_assignment($pdo,101,$bearer,$lease,$settings);$runId=(int)($material['run_id']??0);
 $opened=snmp_polling_envelope_open($material['credential']??[],$bearer,100,(int)$lease['generation']);$delivered=is_string($opened)?json_decode($opened,true):null;
 snmp_poll_db_t('materialization creates one running scan and lease-bound credential envelope',$runId>0&&is_array($delivered)&&($delivered['auth_secret']??'')==='auth1234'&&($delivered['privacy_secret']??'')==='priv1234');
 snmp_poll_db_t('stored database still contains only ciphertext and token hash',(string)$pdo->query('SELECT secret_enc FROM network_credentials WHERE id=10')->fetchColumn()!==$opened&&(string)$pdo->query('SELECT lease_token_hash FROM network_scan_profiles WHERE id=100')->fetchColumn()===hash('sha256',(string)$lease['lease_token']));
 $report=['run_id'=>$runId,'profile_id'=>100,'generation'=>(int)$lease['generation'],'lease_token'=>(string)$lease['lease_token'],'status'=>'completed','failure_code'=>'','hosts_attempted'=>2,'hosts_reachable'=>1,'devices_identified'=>1,'is_truncated'=>false,'devices'=>[['ip'=>'10.0.0.5','engine_id'=>'80001F8880AABBCCDDEE','chassis_id'=>'','base_mac'=>'001122334455','serial_number'=>'','sys_object_id'=>'1.3.6.1.4.1.9','sys_name'=>'switch-1','sys_description'=>'IOS','vendor'=>'','model'=>'']]];
 try{snmp_polling_ingest_report($pdo,201,$report,$settings);$cross=false;}catch(Throwable$e){$cross=true;}
 snmp_poll_db_t('foreign tenant cannot use another tenant lease or run',$cross&&(int)$pdo->query('SELECT COUNT(*) FROM network_devices')->fetchColumn()===0);
 $outside=$report;$outside['devices'][0]['ip']='10.1.0.5';try{snmp_polling_ingest_report($pdo,101,$outside,$settings);$outsideRefused=false;}catch(InvalidArgumentException$e){$outsideRefused=true;}
 snmp_poll_db_t('out-of-profile report rolls back without device writes',$outsideRefused&&(int)$pdo->query('SELECT COUNT(*) FROM network_devices')->fetchColumn()===0);
 $stored=snmp_polling_ingest_report($pdo,101,$report,$settings);$device=$pdo->query('SELECT tenant_id,client_id,site_id,discovery_profile_id,identity_source,sys_name FROM network_devices')->fetch();$address=$pdo->query('SELECT tenant_id,ip_address,prefix_length FROM network_device_addresses')->fetch();$run=$pdo->query("SELECT run_status,hosts_attempted,hosts_reachable,devices_identified FROM network_scan_runs WHERE id=$runId")->fetch();
 snmp_poll_db_t('valid report stores directly owned device and address identity',($stored['status']??'')==='stored'&&is_array($device)&&(int)$device['tenant_id']===1&&(int)$device['client_id']===11&&(int)$device['site_id']===111&&(int)$device['discovery_profile_id']===100&&$device['identity_source']==='engine_id'&&$device['sys_name']==='switch-1'&&is_array($address)&&(int)$address['tenant_id']===1&&$address['ip_address']==='10.0.0.5'&&(int)$address['prefix_length']===24);
 snmp_poll_db_t('run counters finish honestly',is_array($run)&&$run['run_status']==='completed'&&(int)$run['hosts_attempted']===2&&(int)$run['hosts_reachable']===1&&(int)$run['devices_identified']===1);
 $again=snmp_polling_ingest_report($pdo,101,$report,$settings);snmp_poll_db_t('matching terminal report retry is idempotent',($again['status']??'')==='already_reported'&&(int)$pdo->query('SELECT COUNT(*) FROM network_devices')->fetchColumn()===1);
 $changed=$report;$changed['hosts_attempted']=3;try{snmp_polling_ingest_report($pdo,101,$changed,$settings);$changedAccepted=true;}catch(RuntimeException$e){$changedAccepted=false;}
 snmp_poll_db_t('different terminal summary is not accepted as an idempotent retry',!$changedAccepted);
 $notDue=snmp_collector_profile_due($pdo,1,100,360,$now->modify('+1 minute'));snmp_poll_db_t('completed profile is not immediately due again',!$notDue);
 snmp_collector_release($pdo,101,(string)$lease['lease_token'],(int)$lease['generation']);
 $pdo->exec("UPDATE network_devices SET device_status='retired' WHERE tenant_id=1 AND client_id=11");
 $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled)VALUES(103,1,11,111,10,'rediscovery',JSON_ARRAY('10.0.0.5/32'),1)");
 $pdo->exec("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,103,101,'primary',1,1)");
 $rediscoveryClaim=snmp_collector_claim($pdo,101,$now->modify('+2 minutes'),$settings);$rediscoveryLease=$rediscoveryClaim['lease']??[];
 $rediscoveryMaterial=snmp_polling_materialize_assignment($pdo,101,$bearer,$rediscoveryLease,$settings);$rediscoveryRun=(int)($rediscoveryMaterial['run_id']??0);
 $rediscoveryReport=$report;$rediscoveryReport['run_id']=$rediscoveryRun;$rediscoveryReport['profile_id']=103;
 $rediscoveryReport['generation']=(int)($rediscoveryLease['generation']??0);$rediscoveryReport['lease_token']=(string)($rediscoveryLease['lease_token']??'');
 $rediscoveryStored=snmp_polling_ingest_report($pdo,101,$rediscoveryReport,$settings);
 snmp_poll_db_t('rediscovery refreshes inventory without resurrecting a retired device',
  ($rediscoveryClaim['status']??'')==='assigned'&&($rediscoveryLease['profile_id']??0)===103
  &&($rediscoveryStored['status']??'')==='stored'
  &&$pdo->query("SELECT device_status FROM network_devices WHERE tenant_id=1 AND client_id=11")->fetchColumn()==='retired');
 snmp_collector_release($pdo,101,(string)$rediscoveryLease['lease_token'],(int)$rediscoveryLease['generation']);
 $pdo->exec('UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=1 AND profile_id=103 AND agent_id=101');
 $pdo->exec('UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=1 AND id=103');
 $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled)VALUES(102,1,11,111,10,'diagnostic',JSON_ARRAY('10.0.2.9/32'),1)");
 $pdo->exec("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,102,101,'primary',1,1)");
 $diagnosticClaim=snmp_collector_claim($pdo,101,$now->modify('+2 minutes'),$settings);$diagnosticLease=$diagnosticClaim['lease']??[];
 $diagnosticMaterial=snmp_polling_materialize_assignment($pdo,101,$bearer,$diagnosticLease,$settings);$diagnosticRun=(int)($diagnosticMaterial['run_id']??0);
 $diagnosticReport=['run_id'=>$diagnosticRun,'profile_id'=>102,'generation'=>(int)($diagnosticLease['generation']??0),
  'lease_token'=>(string)($diagnosticLease['lease_token']??''),'status'=>'failed','failure_code'=>'auth_report_rejected',
  'hosts_attempted'=>1,'hosts_reachable'=>0,'devices_identified'=>0,'is_truncated'=>false,'devices'=>[]];
 $diagnosticStored=snmp_polling_ingest_report($pdo,101,$diagnosticReport,$settings);
 $diagnosticRow=$pdo->query("SELECT run_status,failure_code,hosts_attempted,hosts_reachable,devices_identified FROM network_scan_runs WHERE id=$diagnosticRun")->fetch();
 $diagnosticSuccess=$pdo->query("SELECT last_success_at FROM network_collectors WHERE tenant_id=1 AND profile_id=102 AND agent_id=101")->fetch();
 snmp_poll_db_t('safe diagnostic category is stored without inventing reachability or collector success',
  ($diagnosticStored['status']??'')==='stored'&&is_array($diagnosticRow)&&$diagnosticRow['run_status']==='failed'
  &&$diagnosticRow['failure_code']==='auth_report_rejected'&&(int)$diagnosticRow['hosts_attempted']===1
  &&(int)$diagnosticRow['hosts_reachable']===0&&(int)$diagnosticRow['devices_identified']===0
  &&is_array($diagnosticSuccess)&&$diagnosticSuccess['last_success_at']===null
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_devices')->fetchColumn()===1);
 snmp_collector_release($pdo,101,(string)$diagnosticLease['lease_token'],(int)$diagnosticLease['generation']);
 $pdo->exec("UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=1 AND profile_id=102 AND agent_id=101");
 $pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=1 AND id=102");
 $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled)VALUES(101,1,11,111,10,'cancel',JSON_ARRAY('10.0.1.0/24'),1)");
 $pdo->exec("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,101,101,'primary',1,1)");
 $cancelClaim=snmp_collector_claim($pdo,101,$now->modify('+2 minutes'),$settings);$cancelLease=$cancelClaim['lease']??[];
 $cancelMaterial=snmp_polling_materialize_assignment($pdo,101,$bearer,$cancelLease,$settings);$cancelRun=(int)($cancelMaterial['run_id']??0);
 snmp_poll_db_t('second due profile materializes an in-flight run',($cancelClaim['status']??'')==='assigned'&&$cancelRun>0);
 $released=snmp_collector_release($pdo,101,(string)$cancelLease['lease_token'],(int)$cancelLease['generation']);
 $cancelStatus=(string)$pdo->query("SELECT run_status FROM network_scan_runs WHERE id=$cancelRun")->fetchColumn();
 snmp_poll_db_t('lease release atomically cancels its in-flight run',($released['status']??'')==='released'&&$cancelStatus==='cancelled');
}catch(Throwable$e){fwrite(STDERR,'SNMP polling DB test error: '.$e->getMessage()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
