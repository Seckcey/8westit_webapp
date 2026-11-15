<?php
/**
 * Executed MySQL 8 proof of the limits on a network scan beside health: ranges stay on the
 * collector's own network and at most a /22, the agent gets gentle scan limits, a profile is
 * scanned at most hourly and a tenant at most 24 times a UTC day, and each scan writes a start and a
 * finish audit row holding ids and counts only.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP discovery limits DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_disc_limits';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function lim_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-disc-limits-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;$rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);};register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
try{
 $opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
 $admin=new PDO($dsn,$user,$pass,$opts);$admin->exec("DROP DATABASE IF EXISTS $quoted");$admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
 $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$opts);$pdo->exec("SET time_zone = '+00:00'");
 $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,username VARCHAR(64) NOT NULL DEFAULT '',role ENUM('admin','tech') NOT NULL DEFAULT 'admin',is_active TINYINT(1) NOT NULL DEFAULT 1,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE audit_log(id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,tenant_id INT UNSIGNED NULL,user_id INT UNSIGNED NULL,agent_id INT UNSIGNED NULL,action VARCHAR(64) NOT NULL,detail VARCHAR(512) NOT NULL DEFAULT '',ip VARCHAR(45) NOT NULL DEFAULT '',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
 $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
 $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,os_name VARCHAR(128) NOT NULL DEFAULT '',agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,local_ip VARCHAR(45) NOT NULL DEFAULT '',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE lan_nodes(id INT UNSIGNED NOT NULL AUTO_INCREMENT,client_id INT UNSIGNED NULL,agent_id INT UNSIGNED NOT NULL,ip VARCHAR(45) NOT NULL DEFAULT '',matched_agent_id INT UNSIGNED NULL,last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 require_once __DIR__.'/sql_file.php';
 foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-14_phase7_3_snmp_health_monitoring.sql','2026-11-15_snmp_discovery_consents.sql']as$migration)
  mp_test_execute_sql_file($pdo,mp_test_migration($migration));
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_discovery_consent.php']as$file)if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);$settings=['discovery_enabled'=>true,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>600,'collector_stale_after_sec'=>900,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 require_once $root.'/portal/lib/snmp_polling.php';require_once $root.'/portal/lib/snmp_discovery_consent.php';

 /* Real time: materialize and report compare the lease with the database's own NOW(). */
 $clock=new DateTimeImmutable('@'.time());
 $at=static fn(int$sec):string=>$clock->modify(sprintf('%+d seconds',$sec))->format('Y-m-d H:i:s');
 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active')");$pdo->exec("INSERT INTO users(id,tenant_id,username,role)VALUES(1,1,'rpm-admin','admin')");
 $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(1,1),(2,1)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(1,1)');
 $pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json,local_ip)VALUES(10,1,1,1,'Microsoft Windows 11','1.26.24',?,'[\"snmp_collector\"]','192.168.0.20')")->execute([$at(0)]);
 $pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(2,1,1,'v3','v3','auth_priv','poller','sha256','aes128',?,1,1)")
  ->execute([snmp_secret_encrypt('{"auth_secret":"auth1234","privacy_secret":"priv1234"}',$master,1,1,'v3',1)]);
 $profile=$pdo->prepare("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,discovery_interval_min,max_hosts,is_enabled)VALUES(?,1,1,1,2,?,JSON_ARRAY(?),?,?,1)");
 $collector=$pdo->prepare("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,?,10,'primary',1,1)");
 foreach([[1,'own lan','192.168.0.0/24',5,4096],[6,'too wide','192.168.0.0/21',360,4096],[7,'routed','10.20.0.0/24',360,4096]]as[$id,$name,$cidr,$interval,$max]){
  $profile->execute([$id,$name,$cidr,$interval,$max]);$collector->execute([$id]);snmp_discovery_consent_record($pdo,1,1,$id,1,'ALLOW_NETWORK_SCAN');}
 $only=static fn(int$id):array=>['restricted'=>true,'profile_ids'=>[$id],'health_profile_ids'=>[],'health_device_ids'=>[]];
 $claim=static fn(int$sec,array$s):array=>snmp_collector_claim($pdo,10,$clock->modify(sprintf('%+d seconds',$sec)),$settings,$s);

 lim_t('a range wider than a /22 is never scanned beside health',($claim(0,$only(6))['status']??'')==='no_assignment');
 lim_t('a range that does not contain the collector\'s own address is never scanned',($claim(0,$only(7))['status']??'')==='no_assignment');
 $pdo->exec("UPDATE agents SET local_ip='' WHERE id=10");
 lim_t('with no known collector address nothing is scanned',($claim(0,$only(1))['status']??'')==='no_assignment');
 $pdo->prepare("INSERT INTO lan_nodes(client_id,agent_id,ip,matched_agent_id,last_seen_at)VALUES(1,11,'192.168.0.20',10,?)")->execute([$at(-3600)]);
 /* Device scan for more VLANs: only the computer's current local_ip is its own address. A LAN-scan
    sighting (up to 7 days old) counts only for nearness, so a computer that moved stops scanning its
    old network as its own at once. */
 lim_t('a LAN-scan sighting alone is never the collector\'s own address',($claim(0,$only(1))['status']??'')==='no_assignment');
 $pdo->exec("UPDATE agents SET local_ip='192.168.0.20' WHERE id=10");
 $granted=$claim(0,$only(1));$lease=$granted['lease']??[];
 lim_t('the collector\'s current address makes its own network scannable',($granted['status']??'')==='assigned'&&($lease['profile_id']??0)===1);
 lim_t('the lease carries gentle scan limits for the agent',($lease['limits']??null)===['max_concurrency'=>8,'timeout_ms'=>1500,'retries'=>1,'deadline_sec'=>150,'max_hosts'=>1024]);
 /* What the collector API sends: the claim's limits win over the discovery-only defaults. */
 lim_t('the collector API sends the claim\'s gentle limits, not the discovery-only defaults',
  snmp_polling_discovery_api_limits($lease)===['max_hosts'=>1024,'max_concurrency'=>8,'timeout_ms'=>1500,'retries'=>1,'deadline_sec'=>150,'max_report_devices'=>MP_SNMP_MAX_REPORT_DEVICES]
  &&snmp_polling_discovery_api_limits(['profile_id'=>1])===['max_hosts'=>4096,'max_concurrency'=>32,'timeout_ms'=>1000,'retries'=>1,'deadline_sec'=>90,'max_report_devices'=>MP_SNMP_MAX_REPORT_DEVICES]);
 $legacy=snmp_collector_claim($pdo,10,$clock,$settings);
 lim_t('the discovery-only scope gets no limits block (unchanged)',($legacy['status']??'')!=='assigned'||!array_key_exists('limits',$legacy['lease']??[]));
 if(($legacy['status']??'')==='assigned')snmp_collector_release($pdo,10,(string)$legacy['lease']['lease_token'],(int)$legacy['lease']['generation']);

 /* Each scan writes a start and a finish audit row with ids and counts only. */
 $bearer=str_repeat('B',43);
 $material=snmp_polling_materialize_assignment($pdo,10,$bearer,$lease,$settings,$only(1));$runId=(int)($material['run_id']??0);
 $report=['run_id'=>$runId,'profile_id'=>1,'generation'=>(int)$lease['generation'],'lease_token'=>(string)$lease['lease_token'],'status'=>'completed','failure_code'=>'',
  'hosts_attempted'=>254,'hosts_reachable'=>1,'devices_identified'=>1,'is_truncated'=>false,
  'devices'=>[['ip'=>'192.168.0.1','engine_id'=>'80001F8880AA00000001','chassis_id'=>'','base_mac'=>'','serial_number'=>'','sys_object_id'=>'1.3.6.1.4.1.9','sys_name'=>'router','sys_description'=>'IOS','vendor'=>'','model'=>'']]];
 snmp_polling_ingest_report($pdo,10,$report,$settings,$only(1));
 snmp_collector_release($pdo,10,(string)$lease['lease_token'],(int)$lease['generation']);
 $rows=$pdo->query("SELECT tenant_id,agent_id,action,detail FROM audit_log WHERE action LIKE 'snmp_discovery_run_%' ORDER BY id")->fetchAll();
 $clean=count($rows)===2;foreach($rows as$row)foreach(['192.168','router','poller','auth','priv','IOS']as$secret)if(str_contains((string)$row['detail'],$secret))$clean=false;
 lim_t('one start and one finish audit row, tenant-stamped, with ids and counts only',$clean&&$rows[0]['action']==='snmp_discovery_run_started'
  &&$rows[1]['action']==='snmp_discovery_run_finished'&&(int)$rows[0]['tenant_id']===1&&(int)$rows[1]['agent_id']===10
  &&$rows[1]['detail']==="run=$runId profile=1 status=completed attempted=254 reachable=1 identified=1 truncated=0");

 /* Hourly floor: profile 1 asks for every 5 minutes, but beside health it waits an hour. */
 $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$at(61*60)]);
 lim_t('a profile is not scanned again within the hour, whatever its own interval',($claim(10*60,$only(1))['status']??'')==='no_assignment');

 /* Daily cap: 24 scans already started on the claim's UTC day (just before it, so never across midnight). */
 $claimDay=$clock->modify('+'.(61*60).' seconds');$midnight=$claimDay->setTime(0,0,0)->format('Y-m-d H:i:s');
 $count=$pdo->prepare('SELECT COUNT(*) FROM network_scan_runs WHERE tenant_id=1 AND queued_at>=?');$count->execute([$midnight]);
 /* The filler runs belong to no collector, so the 10-minute gap between one computer's scans plays no part here. */
 $run=$pdo->prepare("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at,finished_at,failure_code)VALUES(1,7,NULL,'cancelled',?,?,?,'lease_released')");
 for($i=(int)$count->fetchColumn();$i<MP_SNMP_DISCOVERY_DAILY_RUNS;$i++)$run->execute([$at(61*60-60),$at(61*60-60),$at(61*60-59)]);
 lim_t('a tenant gets no more scans once 24 started today',($claim(61*60,$only(1))['status']??'')==='no_assignment');
 $pdo->exec('DELETE FROM network_scan_runs WHERE tenant_id=1 AND profile_id=7');
 $again=$claim(61*60,$only(1));
 lim_t('after the hour, and under the daily cap, the profile is scanned again',($again['status']??'')==='assigned');
 $clearLeases=static function()use($pdo):void{$pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL WHERE tenant_id=1');};
 $clearLeases();
 $fresh=static function(int$sec)use($pdo,$at):void{$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id IN (10,11)')->execute([$at($sec)]);};

 /* A failed scan also waits the full hour (the failure backoff of 1/5/15 minutes does not apply beside health). */
 $profile->execute([9,'fails','192.168.0.0/24',360,4096]);$collector->execute([9]);snmp_discovery_consent_record($pdo,1,1,9,1,'ALLOW_NETWORK_SCAN');
 $pdo->prepare("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,failure_code,hosts_attempted,queued_at,started_at,finished_at)VALUES(1,9,10,'failed','timeout',1,?,?,?)")
  ->execute([$at(7200),$at(7200),$at(7260)]);
 $fresh(7260+70*60);
 $afterFail=$claim(7260+10*60,$only(9));$afterHour=$claim(7260+61*60,$only(9));
 lim_t('a failed scan waits a full hour before the next try',($afterFail['status']??'')==='no_assignment'&&($afterHour['status']??'')==='assigned');
 $clearLeases();

 /* Only the collector build that honours the limits may scan beside health. */
 $pdo->exec("UPDATE agents SET agent_version='1.21.0' WHERE id=10");
 $oldAgent=$claim(4*3600,$only(1));
 $pdo->exec("UPDATE agents SET agent_version='1.26.24' WHERE id=10");
 lim_t('a collector older than 1.26.24 is never given a scan beside health',($oldAgent['status']??'')==='unsupported');

 /* Daily cap across two collectors: a claimed scan counts before its run row exists. */
 $pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json,local_ip)VALUES(11,1,1,1,'Microsoft Windows 11','1.26.24',?,'[\"snmp_collector\"]','192.168.0.21')")->execute([$at(5*3600)]);
 $profile->execute([10,'second collector','192.168.0.0/24',360,4096]);
 $pdo->exec("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,10,11,'primary',1,1)");
 snmp_discovery_consent_record($pdo,1,1,10,1,'ALLOW_NETWORK_SCAN');
 $capAt=5*3600;$fresh($capAt);$capDay=$clock->modify("+$capAt seconds");$capMidnight=$capDay->setTime(0,0,0)->format('Y-m-d H:i:s');
 $count=$pdo->prepare('SELECT COUNT(*) FROM network_scan_runs WHERE tenant_id=1 AND queued_at>=?');$count->execute([$capMidnight]);
 $filler=$pdo->prepare("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at,finished_at,failure_code)VALUES(1,7,NULL,'cancelled',?,?,?,'lease_released')");
 for($i=(int)$count->fetchColumn();$i<MP_SNMP_DISCOVERY_DAILY_RUNS-1;$i++)$filler->execute([$at($capAt-60),$at($capAt-60),$at($capAt-59)]);
 $firstCollector=$claim($capAt,$only(1));
 $secondCollector=snmp_collector_claim($pdo,11,$clock->modify("+$capAt seconds"),$settings,$only(10));
 lim_t('with 23 scans today, one collector gets the 24th and a second collector is refused',
  ($firstCollector['status']??'')==='assigned'&&($secondCollector['status']??'')==='no_assignment');
 $clearLeases();$pdo->exec('DELETE FROM network_scan_runs WHERE tenant_id=1 AND profile_id=7');

 /* The UTC day boundary: 24 scans that started yesterday do not count today. */
 $dayAt=6*3600;$fresh($dayAt);$dayMidnight=$clock->modify("+$dayAt seconds")->setTime(0,0,0);
 $yesterday=$dayMidnight->modify('-60 seconds')->format('Y-m-d H:i:s');
 for($i=0;$i<MP_SNMP_DISCOVERY_DAILY_RUNS;$i++)$filler->execute([$yesterday,$yesterday,$yesterday]);
 $todayCount=$pdo->prepare('SELECT COUNT(*) FROM network_scan_runs WHERE tenant_id=1 AND queued_at>=?');$todayCount->execute([$dayMidnight->format('Y-m-d H:i:s')]);
 $dayClaim=$claim($dayAt,$only(1));
 lim_t('scans from before UTC midnight do not count against today',
  (int)$todayCount->fetchColumn()<MP_SNMP_DISCOVERY_DAILY_RUNS&&($dayClaim['status']??'')==='assigned');
 $clearLeases();

 /* Sightings: only a recent sighting for this client counts as the collector's own address. */
 $pdo->exec("UPDATE agents SET local_ip='' WHERE id=10");$pdo->exec('DELETE FROM lan_nodes');
 $sight=$pdo->prepare("INSERT INTO lan_nodes(client_id,agent_id,ip,matched_agent_id,last_seen_at)VALUES(?,11,'192.168.0.20',10,?)");
 $sight->execute([1,(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('-8 days')->format('Y-m-d H:i:s')]);
 $sight->execute([2,(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d H:i:s')]);
 $sightAt=8*3600;$fresh($sightAt);
 lim_t('a sighting older than 7 days, or one under another client, is never the collector\'s address',($claim($sightAt,$only(1))['status']??'')==='no_assignment');}catch(Throwable$e){fwrite(STDERR,'SNMP discovery limits DB test error: '.$e->getMessage()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
