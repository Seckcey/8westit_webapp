<?php
/**
 * Executed MySQL 8 proof that a discovery report never writes a device that health monitoring owns.
 *
 * RPM-shaped fixture: tenant 1, client 1, site 1, collector agent 10, health profiles 2 and 3 holding
 * devices 3 (192.168.0.145) and 4 (192.168.0.51), and a discovery profile 1 over 192.168.0.0/24.
 * A second tenant holds its own health-owned device with the same identity and IP to prove the
 * ownership check never crosses tenants.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP discovery ownership DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_disc_own';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function own_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-disc-own-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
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
 require_once __DIR__.'/sql_file.php';
 mp_test_execute_sql_file($pdo,mp_test_migration('2026-08-13_phase7_3_snmp_foundation.sql'));
 mp_test_execute_sql_file($pdo,mp_test_migration('2026-08-14_phase7_3_snmp_health_monitoring.sql'));
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php']as$file)if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);$settings=['discovery_enabled'=>true,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 require_once $root.'/portal/lib/snmp_polling.php';

 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");$pdo->exec('INSERT INTO users(id,tenant_id)VALUES(1,1),(2,2)');
 $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(1,1),(21,2)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(1,1),(211,21)');
 $pdo->exec("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json)VALUES
  (10,1,1,1,'Microsoft Windows 11','1.26.24',NOW(),'[\"snmp_collector\"]'),
  (201,2,21,211,'Microsoft Windows 11','1.26.24',NOW(),'[\"snmp_collector\"]')");
 $cred=$pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(?,?,?,'v3','v3','auth_priv','poller','sha256','aes128',?,1,1)");
 $cred->execute([2,1,1,snmp_secret_encrypt('{"auth_secret":"auth1234","privacy_secret":"priv1234"}',$master,1,1,'v3',1)]);
 $cred->execute([20,2,21,snmp_secret_encrypt('{"auth_secret":"auth5678","privacy_secret":"priv5678"}',$master,2,21,'v3',1)]);
 $profile=$pdo->prepare("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled)VALUES(?,?,?,?,?,?,JSON_ARRAY(?),?)");
 $collector=$pdo->prepare("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(?,?,?,'primary',1,?)");
 $profile->execute([1,1,1,1,2,'router discovery','192.168.0.0/24',0]);$collector->execute([1,1,10,0]);
 $profile->execute([2,1,1,1,2,'health 145','192.168.0.145/32',1]);$collector->execute([1,2,10,1]);
 $profile->execute([3,1,1,1,2,'health 51','192.168.0.51/32',1]);$collector->execute([1,3,10,1]);
 $profile->execute([200,2,21,211,20,'other tenant health','192.168.0.77/32',1]);$collector->execute([2,200,201,1]);
 $pdo->exec('ALTER TABLE network_devices AUTO_INCREMENT=3');
 $bearer=str_repeat('B',43);$clock=new DateTimeImmutable('now',new DateTimeZone('UTC'));
 $node=static fn(string$ip,string$engine,string$name):array=>['ip'=>$ip,'engine_id'=>$engine,'chassis_id'=>'','base_mac'=>'','serial_number'=>'','sys_object_id'=>'1.3.6.1.4.1.9','sys_name'=>$name,'sys_description'=>'IOS','vendor'=>'','model'=>''];
 /* One full discovery cycle: claim, materialize, report, release. Returns the claimed profile id and ingest result. */
 $cycle=static function(int$agentId,int$minutes,array$nodes)use($pdo,$settings,$bearer,$clock):array{
  $claim=snmp_collector_claim($pdo,$agentId,$clock->modify("+$minutes minutes"),$settings);$lease=$claim['lease']??[];
  if(($claim['status']??'')!=='assigned')return['profile'=>0,'result'=>[]];
  $material=snmp_polling_materialize_assignment($pdo,$agentId,$bearer,$lease,$settings);
  $report=['run_id'=>(int)$material['run_id'],'profile_id'=>(int)$lease['profile_id'],'generation'=>(int)$lease['generation'],'lease_token'=>(string)$lease['lease_token'],
   'status'=>'completed','failure_code'=>'','hosts_attempted'=>max(1,count($nodes)),'hosts_reachable'=>count($nodes),'devices_identified'=>count($nodes),'is_truncated'=>false,'devices'=>$nodes];
  $result=snmp_polling_ingest_report($pdo,$agentId,$report,$settings);
  snmp_collector_release($pdo,$agentId,(string)$lease['lease_token'],(int)$lease['generation']);
  return['profile'=>(int)$lease['profile_id'],'result'=>$result];
 };

 /* Health targets are first saved by their own /32 profiles, before any health run exists. */
 $first=$cycle(10,0,[$node('192.168.0.145','80001F8880AA00000145','rpm-switch-145')]);
 $second=$cycle(10,1,[$node('192.168.0.51','80001F8880AA00000051','rpm-switch-51')]);
 $other=$cycle(201,0,[$node('192.168.0.77','80001F8880AA00000077','other-tenant-77')]);
 $ids=$pdo->query('SELECT discovery_profile_id,id FROM network_devices WHERE tenant_id=1 ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
 own_t('RPM fixture saves device 3 on profile 2 and device 4 on profile 3',$first['profile']===2&&$second['profile']===3&&$other['profile']===200
  &&(int)($ids[2]??0)===3&&(int)($ids[3]??0)===4);
 $otherId=(int)$pdo->query('SELECT id FROM network_devices WHERE tenant_id=2')->fetchColumn();

 /* Health takes ownership. Device 3 by a health run on its profile; device 4 and the other tenant's device by a latest-health row only. */
 $pdo->exec("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status)VALUES(1,2,10,99,'queued')");
 /* A 'never' latest-health row (admitted, not yet polled) needs no health run, so it proves the poll-state marker alone. */
 $pdo->exec("INSERT INTO network_device_poll_state(tenant_id,device_id,profile_id,current_status)VALUES(1,4,3,'never')");
 $st=$pdo->prepare("INSERT INTO network_device_poll_state(tenant_id,device_id,profile_id,current_status)VALUES(2,?,200,'never')");$st->execute([$otherId]);
 $pdo->exec("UPDATE network_devices SET device_status='unreachable',last_seen_at='2026-01-01 00:00:00',updated_at='2026-01-01 00:00:00' WHERE tenant_id=1 AND id IN(3,4)");
 $pdo->exec("UPDATE network_device_addresses SET last_seen_at='2026-01-01 00:00:00' WHERE tenant_id=1 AND device_id IN(3,4)");
 $snapDevices=static fn():array=>$pdo->query('SELECT * FROM network_devices WHERE id IN(3,4) ORDER BY id')->fetchAll();
 $snapAddresses=static fn():array=>$pdo->query('SELECT * FROM network_device_addresses WHERE device_id IN(3,4) ORDER BY device_id,ip_address')->fetchAll();
 $snapOther=static fn():array=>$pdo->query("SELECT d.*,a.ip_address,a.is_primary,a.last_seen_at AS addr_seen FROM network_devices d JOIN network_device_addresses a ON a.device_id=d.id WHERE d.tenant_id=2")->fetchAll();
 $beforeDevices=$snapDevices();$beforeAddresses=$snapAddresses();$beforeOther=$snapOther();

 /* Discovery over the whole /24 meets both health devices: device 3 by identity (with a changed
    name), device 4's primary IP with a different identity, plus one new switch whose identity and
    IP match the other tenant's health-owned device. */
 $pdo->exec('UPDATE network_scan_profiles SET is_enabled=1 WHERE tenant_id=1 AND id=1');$pdo->exec('UPDATE network_collectors SET is_enabled=1 WHERE tenant_id=1 AND profile_id=1');
 $scan=$cycle(10,2,[
  $node('192.168.0.145','80001F8880AA00000145','renamed-by-scan'),
  $node('192.168.0.51','80001F8880AA0000FFFF','imposter-at-51'),
  $node('192.168.0.77','80001F8880AA00000077','new-switch-77'),
 ]);
 own_t('discovery profile 1 claims and its report is stored',$scan['profile']===1&&($scan['result']['status']??'')==='stored');
 own_t('health-owned devices stay byte-identical: owner, status, identity, last seen',$snapDevices()===$beforeDevices);
 own_t('health-owned addresses stay byte-identical, primary IP unchanged',$snapAddresses()===$beforeAddresses);
 own_t('no second device is saved on a health-owned primary IP',(int)$pdo->query("SELECT COUNT(*) FROM network_device_addresses WHERE tenant_id=1 AND ip_address='192.168.0.51'")->fetchColumn()===1
  &&(int)$pdo->query("SELECT COUNT(*) FROM network_devices WHERE tenant_id=1 AND sys_name='imposter-at-51'")->fetchColumn()===0);
 $new=$pdo->query("SELECT discovery_profile_id,device_status FROM network_devices WHERE tenant_id=1 AND sys_name='new-switch-77'")->fetch();
 own_t('another tenant\'s health-owned device never blocks this tenant\'s new device',is_array($new)&&(int)$new['discovery_profile_id']===1);
 own_t('another tenant\'s health-owned device is untouched',$snapOther()===$beforeOther);
 own_t('the health run on profile 2 is not cancelled',$pdo->query("SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=2")->fetchColumn()==='queued');

 /* Control: without any health marker, the same match is still refreshed as before. */
 $pdo->exec("UPDATE network_devices SET sys_name='before-refresh',last_seen_at='2026-01-01 00:00:00' WHERE tenant_id=1 AND sys_name='new-switch-77'");
 $seen=$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10');$seen->execute([$clock->modify('+400 minutes')->format('Y-m-d H:i:s')]);
 $again=$cycle(10,400,[$node('192.168.0.77','80001F8880AA00000077','refreshed-77')]);
 own_t('a discovery-owned device is still refreshed by its own profile',$again['profile']===1
  &&$pdo->query("SELECT sys_name FROM network_devices WHERE tenant_id=1 AND discovery_profile_id=1")->fetchColumn()==='refreshed-77');
 own_t('health-owned rows are still byte-identical after a second scan',$snapDevices()===$beforeDevices&&$snapAddresses()===$beforeAddresses);
}catch(Throwable$e){fwrite(STDERR,'SNMP discovery ownership DB test error: '.$e->getMessage()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
