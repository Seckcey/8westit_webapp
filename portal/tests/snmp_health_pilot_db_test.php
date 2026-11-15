<?php
/** Executed MySQL proof for the bounded SNMPv3 health-pilot activation and stop contract. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allow=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allow!=='YES'||preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)!==1){fwrite(STDERR,"SNMP pilot DB test requires the explicit throwaway test DB environment\n");exit(2);}
$schema=$base.'_snmp_health_pilot';if(preg_match('/^[a-zA-Z0-9_]+$/',$schema)!==1||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';
$server="mysql:host=$host;port=$port;charset=utf8mb4";$passCount=0;$failCount=0;
function snmp_pilot_db_t(string$name,bool$ok):void{global$passCount,$failCount;if($ok){$passCount++;echo"ok $name\n";}else{$failCount++;echo"FAIL $name\n";}}
function snmp_pilot_db_throws(callable$fn):bool{try{$fn();}catch(Throwable$e){return true;}return false;}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-pilot-db-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(8));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;$rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$item){$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());}@rmdir($real);};
register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
try{
 $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
 $admin=new PDO($server,$user,$pass,$options);$admin->exec("DROP DATABASE IF EXISTS $quoted");$admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
 $pdo=new PDO($server.';dbname='.$schema,$user,$pass,$options);$pdo->exec("SET time_zone = '+00:00'");
 $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec('CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
 $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
 $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
 $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,os_name VARCHAR(128) NOT NULL DEFAULT '',agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 require_once __DIR__.'/sql_file.php';
 foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-13_phase7_3_snmp_client_secrets.sql','2026-08-14_phase7_3_snmp_health_monitoring.sql','2026-08-14_phase7_3_snmp_interfaces.sql','2026-08-15_phase7_3_snmp_lldp_topology.sql']as$file)mp_test_execute_sql_file($pdo,mp_test_migration($file));
 if(!mkdir($root.'/portal/lib',0700,true)||!mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture unavailable');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_health_assignment.php','snmp_discovery_consent.php']as$file)copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file);
 $master=str_repeat('Q',32);$settings=['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n");require_once $root.'/portal/lib/snmp_health_assignment.php';
 $clock=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+5 seconds');$seen=snmp_collector_db_time($clock);
 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active')");$pdo->exec('INSERT INTO users(id,tenant_id)VALUES(1,1)');
 $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(11,1)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(111,11)');
 $agent=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,is_archived,os_name,agent_version,last_seen_at,capabilities_json)VALUES(101,1,11,111,0,'Microsoft Windows 11','1.21.0',?,'[\"snmp_collector\",\"snmp_interface_polling\",\"snmp_lldp_topology\"]')");$agent->execute([$seen]);
 $sealed=snmp_secret_encrypt((string)json_encode([
  'auth_secret'=>implode('-',['fixture','auth']),
  'privacy_secret'=>implode('-',['fixture','privacy']),
 ],JSON_THROW_ON_ERROR),$master,1,11,'v3',1);
 $cred=$pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(10,1,11,'pilot','v3','auth_priv','pilot_ro','sha1','aes128',?,1,1)");$cred->execute([$sealed]);
 $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)VALUES
  (100,1,11,111,10,'ap-51',JSON_ARRAY('192.168.0.51/32'),'v3_only',10080,300,1,0),
  (101,1,11,111,10,'ap-145',JSON_ARRAY('192.168.0.145/32'),'v3_only',10080,300,1,0)");
 $pdo->exec("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES
  (200,1,100,101,'primary',1,0),(201,1,101,101,'primary',1,0)");
 $pdo->exec("INSERT INTO network_devices(id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,device_status)VALUES
  (1000,1,11,111,100,REPEAT('a',64),'provisional_ip','ap-51','reachable'),
  (1001,1,11,111,101,REPEAT('b',64),'provisional_ip','ap-145','reachable')");
 $pdo->exec("INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary)VALUES
  (1,1000,'192.168.0.51',32,1),(1,1001,'192.168.0.145',32,1)");
 $spec=['tenant_id'=>1,'client_id'=>11,'agent_id'=>101,'duration_hours'=>24,'targets'=>[
  ['profile_id'=>100,'collector_id'=>200,'device_id'=>1000,'ip'=>'192.168.0.51'],
  ['profile_id'=>101,'collector_id'=>201,'device_id'=>1001,'ip'=>'192.168.0.145']]];
 $pre=snmp_health_pilot_db_preflight($pdo,$spec,$clock,$settings);snmp_pilot_db_t('exact disabled v3 scope passes all start checks',
  $pre['ok']&&count($pre['contract_targets'])===2&&$pre['contract_targets'][0]['credential_id']===10
  &&$pre['contract_targets'][0]['polling_interval_sec']===300);
 $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,max_hosts,is_enabled)VALUES(102,1,11,111,10,'unrelated',JSON_ARRAY('192.168.0.200/32'),'v3_only',1,1)");
 snmp_pilot_db_t('any other enabled profile closes the global gate',!snmp_health_pilot_db_preflight($pdo,$spec,$clock,$settings)['ok']);$pdo->exec('DELETE FROM network_scan_profiles WHERE id=102');
 $pdo->exec("INSERT INTO network_credential_tests(tenant_id,client_id,credential_id,profile_id,agent_id,target_cidr,request_status)VALUES(1,11,10,100,101,'192.168.0.51/32','queued')");
 snmp_pilot_db_t('queued diagnostic work closes the activation gate',!snmp_health_pilot_db_preflight($pdo,$spec,$clock,$settings)['ok']);$pdo->exec('DELETE FROM network_credential_tests');
 $pdo->exec("INSERT INTO network_interface_runs(tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,100,1000,101,90,'running',NOW(),NOW())");
 snmp_pilot_db_t('running interface work closes the activation gate',!snmp_health_pilot_db_preflight($pdo,$spec,$clock,$settings)['ok']);
 $pdo->exec('DELETE FROM network_interface_runs WHERE tenant_id=1 AND lease_generation=90');
 $pdo->exec("INSERT INTO network_lldp_runs(tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,100,1000,101,91,'running',NOW(),NOW())");
 snmp_pilot_db_t('running LLDP work closes the activation gate',!snmp_health_pilot_db_preflight($pdo,$spec,$clock,$settings)['ok']);
 $pdo->exec('DELETE FROM network_lldp_runs WHERE tenant_id=1 AND lease_generation=91');
 $pdo->exec("UPDATE agents SET agent_version='1.20.99' WHERE id=101");
 snmp_pilot_db_t('preflight refuses versions below the reviewed collector contract',!snmp_health_pilot_db_preflight($pdo,$spec,$clock,$settings)['ok']);
 $pdo->exec("UPDATE agents SET agent_version='1.26.24' WHERE id=101");
 snmp_pilot_db_t('preflight accepts the current signed collector version',snmp_health_pilot_db_preflight($pdo,$spec,$clock,$settings)['ok']);
 $started=snmp_health_pilot_db_start($pdo,$spec,$clock,$settings,$pre['contract_targets']);snmp_pilot_db_t('start transaction enables only two exact profiles and collectors',$started===['profiles_enabled'=>2,'collectors_enabled'=>2]
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE is_enabled=1')->fetchColumn()===2
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_collectors WHERE is_enabled=1')->fetchColumn()===2);
 $windowStart=$clock->modify('-23 hours -59 minutes');$deadline=$windowStart->modify('+24 hours');$state=['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>11,'agent_id'=>101,'duration_hours'=>24,'started_at'=>$windowStart->format('Y-m-d\TH:i:s\Z'),'expires_at'=>$deadline->format('Y-m-d\TH:i:s\Z'),'targets'=>$pre['contract_targets']];
 $polling=array_replace($settings,['polling_enabled'=>true]);$claim=snmp_health_claim($pdo,101,$clock,$polling,$state);$lease=$claim['lease']??[];
 snmp_pilot_db_t('claim is exact and lease cannot cross the persistent deadline',($claim['status']??'')==='assigned'&&($lease['expires_at']??'')===snmp_collector_db_time($deadline));
 $firstGeneration=(int)($lease['generation']??0);$firstRun=$pdo->prepare("INSERT INTO network_poll_runs
  (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,100,101,?,'running',NOW(),NOW())");$firstRun->execute([$firstGeneration]);$firstRunId=(int)$pdo->lastInsertId();
 $firstTarget=$pdo->prepare("INSERT INTO network_poll_run_targets
  (tenant_id,poll_run_id,device_id,target_ordinal,ip_address,target_status,assigned_at)
  VALUES(1,?,1000,1,'192.168.0.51','pending',NOW())");$firstTarget->execute([$firstRunId]);
 $renewed=snmp_health_pilot_renew($pdo,101,(string)$lease['lease_token'],(int)$lease['generation'],$clock,$polling,$state);
 snmp_pilot_db_t('same-second health renewal is idempotent and capped at the hard deadline',($renewed['status']??'')==='renewed'&&($renewed['expires_at']??'')===snmp_collector_db_time($deadline));
 $changedClock=$clock->modify('+30 seconds');
 $changedRenewal=snmp_health_pilot_renew($pdo,101,(string)$lease['lease_token'],(int)$lease['generation'],$changedClock,$polling,$state);
 $persistedRenewal=$pdo->query('SELECT lease_renewed_at FROM network_scan_profiles WHERE tenant_id=1 AND id=100')->fetchColumn();
 snmp_pilot_db_t('later health renewal persists the new fenced timestamp',($changedRenewal['status']??'')==='renewed'
  &&($changedRenewal['expires_at']??'')===snmp_collector_db_time($deadline)&&$persistedRenewal===snmp_collector_db_time($changedClock));
 $gateOff=snmp_health_pilot_renew($pdo,101,(string)$lease['lease_token'],(int)$lease['generation'],$clock->modify('+31 seconds'),$settings,$state);
 $firstRunStateSt=$pdo->prepare('SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100 AND lease_generation=?');
 $firstRunStateSt->execute([$firstGeneration]);$firstRunState=$firstRunStateSt->fetchColumn();
 snmp_pilot_db_t('polling emergency-off cancels the exact health run and clears its lease instead of falling through',
  ($gateOff['matched']??false)===true&&($gateOff['status']??'')==='expired'&&$firstRunState==='cancelled'
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE id=100 AND lease_owner_agent_id IS NOT NULL')->fetchColumn()===0);
 $discoveryToken=snmp_collector_token_issue();$discoveryHash=hash('sha256',$discoveryToken);$discoveryExpiry=snmp_collector_db_time($deadline);
 $discoveryLease=$pdo->prepare("UPDATE network_scan_profiles SET lease_owner_agent_id=101,lease_token_hash=?,lease_generation=1,
  lease_acquired_at=NOW(),lease_renewed_at=NOW(),lease_expires_at=? WHERE tenant_id=1 AND id=101");
 $discoveryLease->execute([$discoveryHash,$discoveryExpiry]);
 $notHealth=snmp_health_pilot_renew($pdo,101,$discoveryToken,1,$clock->modify('+31 seconds'),$settings,$state);
 snmp_pilot_db_t('a generation without an exact health run remains available to the discovery renewer',
  ($notHealth['matched']??true)===false&&($notHealth['status']??'')==='no_assignment'
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE id=101 AND lease_owner_agent_id=101')->fetchColumn()===1);
 $pdo->exec("UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,
  lease_renewed_at=NULL,lease_expires_at=NULL WHERE tenant_id=1 AND id=101");
 $nextClaim=snmp_health_claim($pdo,101,$clock->modify('+32 seconds'),$polling,$state);$nextLease=$nextClaim['lease']??[];
 $nextGeneration=(int)($nextLease['generation']??0);
 $runInsert=$pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,100,101,?,'running',NOW(),NOW())");$runInsert->execute([$nextGeneration]);$nextRunId=(int)$pdo->lastInsertId();
 $firstTarget->execute([$nextRunId]);
 $pdo->exec("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,101,101,99,'running',NOW(),NOW())");
 $pdo->exec('UPDATE network_credentials SET is_active=0 WHERE tenant_id=1 AND id=10');
 $contractExpired=snmp_health_pilot_renew($pdo,101,(string)$nextLease['lease_token'],(int)$nextLease['generation'],$clock->modify('+33 seconds'),$polling,$state);
 $contractReleased=snmp_collector_release($pdo,101,(string)$nextLease['lease_token'],(int)$nextLease['generation']);
 $contractRunSt=$pdo->prepare('SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100 AND lease_generation=?');
 $contractRunSt->execute([$nextGeneration]);$contractRun=$contractRunSt->fetchColumn();
 snmp_pilot_db_t('credential-binding drift cancels only the exact active generation before clearing its lease',
  ($contractExpired['status']??'')==='expired'&&($contractReleased['status']??'')==='invalid_lease'&&$contractRun==='cancelled');
 $pdo->exec('UPDATE network_credentials SET is_active=1 WHERE tenant_id=1 AND id=10');
 $mappingClaim=snmp_health_claim($pdo,101,$clock->modify('+34 seconds'),$polling,$state);$mappingLease=$mappingClaim['lease']??[];
 $mappingGeneration=(int)($mappingLease['generation']??0);
 $mappingInsert=$pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,100,101,?,'running',NOW(),NOW())");$mappingInsert->execute([$mappingGeneration]);$mappingRunId=(int)$pdo->lastInsertId();
 $firstTarget->execute([$mappingRunId]);
 $pdo->exec("INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary)
  VALUES(1,1000,'192.168.0.52',32,1)");
 $mappingExpired=snmp_health_pilot_renew($pdo,101,(string)$mappingLease['lease_token'],(int)$mappingLease['generation'],$clock->modify('+35 seconds'),$polling,$state);
 $mappingReleased=snmp_collector_release($pdo,101,(string)$mappingLease['lease_token'],(int)$mappingLease['generation']);
 $mappingRunSt=$pdo->prepare('SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100 AND lease_generation=?');
 $mappingRunSt->execute([$mappingGeneration]);$mappingRun=$mappingRunSt->fetchColumn();
 snmp_pilot_db_t('ambiguous primary-address drift cancels the exact health generation before renewal',
  ($mappingExpired['status']??'')==='expired'&&($mappingReleased['status']??'')==='invalid_lease'&&$mappingRun==='cancelled');
 $pdo->exec("DELETE FROM network_device_addresses WHERE tenant_id=1 AND device_id=1000 AND ip_address='192.168.0.52'");
 $expiryClaim=snmp_health_claim($pdo,101,$clock->modify('+36 seconds'),$polling,$state);$expiryLease=$expiryClaim['lease']??[];
 $expiryGeneration=(int)($expiryLease['generation']??0);
 $expiryInsert=$pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,100,101,?,'running',NOW(),NOW())");$expiryInsert->execute([$expiryGeneration]);$expiryRunId=(int)$pdo->lastInsertId();
 $firstTarget->execute([$expiryRunId]);
 $expired=snmp_health_pilot_renew($pdo,101,(string)$expiryLease['lease_token'],(int)$expiryLease['generation'],$deadline,$polling,$state);
 $released=snmp_collector_release($pdo,101,(string)$expiryLease['lease_token'],(int)$expiryLease['generation']);
 $expiredRunSt=$pdo->prepare('SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100 AND lease_generation=?');
 $expiredRunSt->execute([$expiryGeneration]);$expiredRun=$expiredRunSt->fetchColumn();
 $otherRun=$pdo->query("SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=101 AND lease_generation=99")->fetchColumn();
 snmp_pilot_db_t('renew at expiry clears the lease while release remains a safe allowed operation',($expiryClaim['status']??'')==='assigned'
 &&($expired['status']??'')==='expired'&&($released['status']??'')==='invalid_lease'
  &&$expiredRun==='cancelled'&&$otherRun==='running'
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE id=100 AND lease_owner_agent_id IS NOT NULL')->fetchColumn()===0);
 $racePdo=new PDO($server.';dbname='.$schema,$user,$pass,$options);$racePdo->exec("SET time_zone = '+00:00'");
 $racePdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
 $pdo->beginTransaction();$tenantLock=$pdo->prepare('SELECT status FROM tenants WHERE id=1 FOR UPDATE');$tenantLock->execute();$tenantLock->fetchColumn();
 $stopWaitedForProducer=false;
 try{snmp_health_pilot_db_stop($racePdo,$spec,true);}catch(PDOException$e){
  $stopWaitedForProducer=(int)($e->errorInfo[1]??0)===1205||str_contains(strtolower($e->getMessage()),'lock wait timeout');
 }finally{if($pdo->inTransaction())$pdo->rollBack();}
 snmp_pilot_db_t('pilot stop waits on the tenant-first producer fence before profile cancellation',
  $stopWaitedForProducer&&!$racePdo->inTransaction()
  &&$pdo->query("SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=101 AND lease_generation=99")->fetchColumn()==='running');
 $racePdo=null;
 $wrong=$spec;$wrong['targets'][0]['ip']='192.168.0.99';snmp_pilot_db_t('stop refuses a mismatched device-IP scope',snmp_pilot_db_throws(static fn()=>snmp_health_pilot_db_stop($GLOBALS['pdo'],$GLOBALS['wrong'])));
 $wrongOwner=$spec;$wrongOwner['agent_id']=102;snmp_pilot_db_t('trusted state cannot cross the exact collector owner fence',
 snmp_pilot_db_throws(static fn()=>snmp_health_pilot_db_stop($GLOBALS['pdo'],$GLOBALS['wrongOwner'],true)));
 $pdo->exec("UPDATE network_device_addresses SET ip_address='192.168.0.52' WHERE tenant_id=1 AND device_id=1000 AND is_primary=1");
 $pdo->exec("UPDATE network_poll_runs SET scheduled_at='2099-01-01 00:00:00',started_at='2099-01-01 00:01:00'
  WHERE tenant_id=1 AND profile_id=101 AND lease_generation=99");
 $pdo->exec("INSERT INTO network_interface_runs(tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,101,1001,101,98,'running','2099-01-01 00:00:00','2099-01-01 00:01:00')");
 $pdo->exec("INSERT INTO network_lldp_runs(tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
  VALUES(1,101,1001,101,98,'running','2099-01-01 00:00:00','2099-01-01 00:01:00')");
 $stopped=snmp_health_pilot_db_stop($pdo,$spec,true);$run=$pdo->query('SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=101 AND lease_generation=99')->fetchColumn();
 snmp_pilot_db_t('stop cancels only active health work with a clock-safe finish, disables rows, clears leases and preserves history',$stopped['runs_cancelled']===1&&$run==='cancelled'
  &&$stopped['interface_runs_cancelled']===1&&$stopped['lldp_runs_cancelled']===1
  &&(int)$pdo->query("SELECT COUNT(*) FROM network_interface_runs WHERE tenant_id=1 AND profile_id=101
    AND lease_generation=98 AND run_status='cancelled' AND finished_at>=started_at")->fetchColumn()===1
  &&(int)$pdo->query("SELECT COUNT(*) FROM network_lldp_runs WHERE tenant_id=1 AND profile_id=101
    AND lease_generation=98 AND run_status='cancelled' AND finished_at>=started_at")->fetchColumn()===1
  &&(int)$pdo->query("SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND profile_id=101
    AND lease_generation=99 AND finished_at>=started_at")->fetchColumn()===1
  &&$stopped['target_mapping_drift']===[['profile_id'=>100,'collector_id'=>200,'device_id'=>1000,'ip'=>'192.168.0.51']]
   &&(int)$pdo->query('SELECT COUNT(*) FROM network_poll_runs')->fetchColumn()===5
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE is_enabled=1 OR lease_owner_agent_id IS NOT NULL')->fetchColumn()===0
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_collectors WHERE is_enabled=1')->fetchColumn()===0);
 $again=snmp_health_pilot_db_stop($pdo,$spec,true);snmp_pilot_db_t('stop is idempotent without deleting history',$again['runs_cancelled']===0&&$again['interface_runs_cancelled']===0&&$again['lldp_runs_cancelled']===0&&(int)$pdo->query('SELECT COUNT(*) FROM network_poll_runs')->fetchColumn()===5);

 $pdo->exec("UPDATE network_device_addresses SET ip_address='192.168.0.51' WHERE tenant_id=1 AND device_id=1000 AND is_primary=1");
 $ongoingSpec=array_replace($spec,['duration_hours'=>null]);
 $ongoingPre=snmp_health_pilot_db_preflight($pdo,$ongoingSpec,$clock,$settings);
 $driftedContracts=$ongoingPre['contract_targets'];$driftedContracts[0]['credential_id']=11;
 snmp_pilot_db_t('ongoing activation rolls back on drift from its preflight contract',
  snmp_pilot_db_throws(static fn()=>snmp_health_pilot_db_start($pdo,$ongoingSpec,$clock,$settings,$driftedContracts,true))
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE is_enabled=1')->fetchColumn()===0
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_collectors WHERE is_enabled=1')->fetchColumn()===0);
 $activated=snmp_health_pilot_db_start($pdo,$ongoingSpec,$clock,$settings,$ongoingPre['contract_targets'],true);
 $ongoing=array_replace($state,['kind'=>MP_SNMP_HEALTH_MONITORING_KIND,'duration_hours'=>null,'expires_at'=>null,
  'started_at'=>$clock->modify('-7 days')->format('Y-m-d\TH:i:s\Z'),'admission_id'=>str_repeat('a',32)]);
 $retired=array_replace($ongoing,['status'=>'stopping']);
 $pdo->exec("INSERT INTO tenants(id,status) VALUES(2,'active'); INSERT INTO clients(id,tenant_id) VALUES(22,2)");
 $otherAgent=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,is_archived,os_name,agent_version,last_seen_at,capabilities_json)
  VALUES(202,2,22,0,'Microsoft Windows 11','1.26.24',?,'[\"snmp_collector\"]')");$otherAgent->execute([$seen]);
 snmp_pilot_db_t('ongoing admission refuses a foreign tenant and a retired admission',
  $activated===['profiles_enabled'=>2,'collectors_enabled'=>2]
  &&snmp_health_claim($pdo,202,$clock,$polling,$ongoing)===['status'=>'no_assignment']
  &&snmp_health_claim($pdo,101,$clock,$polling,$retired)===['status'=>'disabled']);
 tenant_bind(1);
 $bearer=str_repeat('a',64);$reports=[];$targetsPolled=[];$pollsOk=true;
 foreach([1000=>'192.168.0.51',1001=>'192.168.0.145']as$deviceId=>$ip){
  $claim=snmp_health_claim($pdo,101,$clock,$polling,$ongoing);$lease=$claim['lease'];
  $material=snmp_health_materialize_assignment($pdo,101,$bearer,$lease,$polling,$ongoing);
  $renewed=snmp_health_pilot_renew($pdo,101,$lease['lease_token'],$lease['generation'],$clock,$polling,$ongoing);
  $report=['kind'=>MP_SNMP_HEALTH_REPORT_KIND,'run_id'=>$material['run_id'],'profile_id'=>$lease['profile_id'],
   'generation'=>$lease['generation'],'lease_token'=>$lease['lease_token'],'status'=>'completed','targets_attempted'=>1,
   'targets_reachable'=>1,'is_truncated'=>false,'results'=>[['device_id'=>$deviceId,'ip'=>$ip,'status'=>'reachable',
   'failure_code'=>'none','sys_uptime_ticks'=>1000,'response_ms'=>10]]];
  $accepted=snmp_health_ingest_report($pdo,101,$report,$polling,$clock,$ongoing);
  $replayed=snmp_health_ingest_report($pdo,101,$report,$polling,$clock,$ongoing);
  $released=snmp_collector_release($pdo,101,$lease['lease_token'],$lease['generation']);
  $pollsOk=$pollsOk&&$lease['expires_at']===snmp_collector_db_time($clock->modify('+180 seconds'))
   &&$renewed['status']==='renewed'&&$renewed['expires_at']===$lease['expires_at']
   &&$accepted===['status'=>'stored','targets'=>1]&&$replayed===['status'=>'already_reported','targets'=>1]
   &&$released['status']==='released';
  $targetsPolled=array_merge($targetsPolled,$material['targets']);$reports[]=$report;
 }
 snmp_pilot_db_t('ongoing monitor claims, materializes, renews and records both exact targets after the old deadline',
  $pollsOk&&$targetsPolled===[['device_id'=>1000,'ip'=>'192.168.0.51'],['device_id'=>1001,'ip'=>'192.168.0.145']]
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples')->fetchColumn()===6);
 $nextPoll=$clock->modify('+300 seconds');
 snmp_pilot_db_t('completed work is skipped until its saved cadence',
  snmp_health_claim($pdo,101,$clock->modify('+1 second'),$polling,$ongoing)===['status'=>'no_assignment']
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_device_poll_state WHERE next_poll_at='.$pdo->quote(snmp_collector_db_time($nextPoll)))->fetchColumn()===2);
 $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([snmp_collector_db_time($nextPoll)]);
 $next=snmp_health_claim($pdo,101,$nextPoll,$polling,$ongoing);$nextLease=$next['lease'];
 $nextMaterial=snmp_health_materialize_assignment($pdo,101,$bearer,$nextLease,$polling,$ongoing);
 snmp_pilot_db_t('next cadence uses a new generation and refuses the prior completed report',
  $nextLease['generation']>$reports[0]['generation']&&$nextMaterial['run_id']!==$reports[0]['run_id']
  &&snmp_pilot_db_throws(static fn()=>snmp_health_ingest_report($pdo,101,$reports[0],$polling,$nextPoll,$ongoing)));
 $stopOngoing=snmp_health_pilot_db_stop($pdo,$ongoingSpec,true);
 snmp_pilot_db_t('scoped Stop cancels new work and preserves both historical samples and generations',
  $stopOngoing['runs_cancelled']===1&&(int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples')->fetchColumn()===6
  &&(int)$pdo->query("SELECT COUNT(*) FROM network_poll_runs WHERE run_status='completed'")->fetchColumn()===2
  &&snmp_health_claim($pdo,101,$nextPoll,$polling,$retired)===['status'=>'disabled']);
 $admin->exec("DROP DATABASE IF EXISTS $quoted");$cleanup($root);echo"ALL $passCount CHECKS PASSED; FAIL=$failCount\n";exit($failCount===0?0:1);
}catch(Throwable$e){fwrite(STDERR,"SNMP pilot DB test failed\n");try{if(isset($admin))$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}exit(1);}
