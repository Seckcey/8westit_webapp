<?php
/**
 * Executed MySQL 8 proof that a discovery claim beside ongoing health takes only opted-in profiles,
 * fails closed, and never delays or cancels a due health poll on the shared collector.
 *
 * RPM-shaped fixture: tenant 1, client 1, site 1, collector agent 10, health profiles 2 and 3 with
 * devices 3 (192.168.0.145) and 4 (192.168.0.51), discovery profile 1 (192.168.0.0/24, opted in) and
 * discovery profile 5 (192.168.1.0/24, not opted in). Tenant 2 proves scope never crosses tenants.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP discovery claim scope DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_disc_scope';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function scope_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-disc-scope-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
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
 $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,os_name VARCHAR(128) NOT NULL DEFAULT '',agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,local_ip VARCHAR(45) NOT NULL DEFAULT '192.168.0.20',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 require_once __DIR__.'/sql_file.php';
 mp_test_execute_sql_file($pdo,mp_test_migration('2026-08-13_phase7_3_snmp_foundation.sql'));
 mp_test_execute_sql_file($pdo,mp_test_migration('2026-08-14_phase7_3_snmp_health_monitoring.sql'));
 mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-15_snmp_discovery_consents.sql'));
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_discovery_consent.php']as$file)if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);$settings=['discovery_enabled'=>true,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>600,'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 require_once $root.'/portal/lib/snmp_polling.php';require_once $root.'/portal/lib/snmp_discovery_consent.php';

 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");$pdo->exec("INSERT INTO users(id,tenant_id,username,role)VALUES(1,1,'rpm-admin','admin'),(2,2,'other-admin','admin')");
 $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(1,1),(21,2)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(1,1),(211,21)');
 $clock=new DateTimeImmutable('2026-11-14 12:00:00',new DateTimeZone('UTC'));$at=static fn(int$sec):string=>$clock->modify(sprintf('%+d seconds',$sec))->format('Y-m-d H:i:s');
 $agent=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json)VALUES(?,?,?,?,'Microsoft Windows 11','1.26.24',?,'[\"snmp_collector\"]')");
 $agent->execute([10,1,1,1,$at(0)]);$agent->execute([201,2,21,211,$at(0)]);
 $cred=$pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(?,?,?,'v3','v3','auth_priv','poller','sha256','aes128',?,1,1)");
 $cred->execute([2,1,1,snmp_secret_encrypt('{"auth_secret":"auth1234","privacy_secret":"priv1234"}',$master,1,1,'v3',1)]);
 $cred->execute([20,2,21,snmp_secret_encrypt('{"auth_secret":"auth5678","privacy_secret":"priv5678"}',$master,2,21,'v3',1)]);
 $profile=$pdo->prepare("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled)VALUES(?,?,?,?,?,?,JSON_ARRAY(?),1)");
 $collector=$pdo->prepare("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(?,?,?,'primary',1,1)");
 foreach([[1,'router discovery','192.168.0.0/24'],[2,'health 145','192.168.0.145/32'],[3,'health 51','192.168.0.51/32'],[5,'not opted in','192.168.1.0/24']]as[$id,$name,$cidr]){
  $profile->execute([$id,1,1,1,2,$name,$cidr]);$collector->execute([1,$id,10]);}
 $profile->execute([200,2,21,211,20,'other tenant','192.168.0.0/24']);$collector->execute([2,200,201]);
 $device=$pdo->prepare("INSERT INTO network_devices(id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,device_status)VALUES(?,1,1,1,?,?,'engine_id','reachable')");
 $device->execute([3,2,str_repeat('a',64)]);$device->execute([4,3,str_repeat('b',64)]);
 /* Each health device was last polled at 11:59 by a completed health run. */
 $run=$pdo->prepare("INSERT INTO network_poll_runs(id,tenant_id,profile_id,collector_agent_id,lease_generation,run_status,targets_attempted,targets_reachable,scheduled_at,started_at,finished_at)VALUES(?,1,?,10,1,'completed',1,1,?,?,?)");
 $run->execute([7,2,$at(-60),$at(-60),$at(-59)]);$run->execute([8,3,$at(-60),$at(-60),$at(-59)]);
 $state=$pdo->prepare("INSERT INTO network_device_poll_state(tenant_id,device_id,profile_id,last_poll_run_id,current_status,last_attempt_at,last_success_at,next_poll_at,sys_uptime_ticks,response_ms)VALUES(1,?,?,?,'reachable',?,?,?,1000,5)");
 $state->execute([3,2,7,$at(-60),$at(-60),$at(240)]);$state->execute([4,3,8,$at(-60),$at(-60),$at(240)]);
 /* Consent for the two scanned profiles, by each tenant's own admin. */
 snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');snmp_discovery_consent_record($pdo,2,21,200,2,'ALLOW_NETWORK_SCAN');
 $setNext=static function(int$sec)use($pdo,$at):void{$st=$pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=? WHERE tenant_id=1 AND device_id IN (3,4)');$st->execute([$at($sec)]);};
 $leases=static fn():array=>$pdo->query('SELECT id,lease_owner_agent_id,lease_generation,lease_expires_at FROM network_scan_profiles ORDER BY id')->fetchAll();
 $healthRuns=static fn():array=>$pdo->query('SELECT id,run_status,finished_at FROM network_poll_runs ORDER BY id')->fetchAll();
 $scope=['restricted'=>true,'profile_ids'=>[1],'health_profile_ids'=>[2,3],'health_device_ids'=>[3,4]];
 $claim=static fn(int$sec,?array$s,int$agentId=10):array=>snmp_collector_claim($pdo,$agentId,$clock->modify(sprintf('%+d seconds',$sec)),$settings,$s);
 $beforeLeases=$leases();$beforeRuns=$healthRuns();

 /* Fail closed: health due inside the clearance window, a missing opt-in, an overlapping or malformed scope. */
 $setNext(120);
 $dueSoon=$claim(0,$scope);
 $empty=$claim(0,['restricted'=>true,'profile_ids'=>[],'health_profile_ids'=>[2,3],'health_device_ids'=>[3,4]]);
 $overlap=$claim(0,['restricted'=>true,'profile_ids'=>[1,2],'health_profile_ids'=>[2,3],'health_device_ids'=>[3,4]]);
 $malformed=$claim(0,['restricted'=>true,'profile_ids'=>['1'],'health_profile_ids'=>[2,3],'health_device_ids'=>[3,4]]);
 scope_t('health due within the clearance window refuses the scan',($dueSoon['status']??'')==='no_assignment');
 scope_t('no opt-in, an overlapping opt-in or a malformed scope gives no scan',($empty['status']??'')==='no_assignment'
  &&($overlap['status']??'')==='no_assignment'&&($malformed['status']??'')==='no_assignment');
 scope_t('refused claims write no lease and leave health runs alone',$leases()===$beforeLeases&&$healthRuns()===$beforeRuns);

 $setNext(240);
 $pdo->exec('DELETE FROM network_device_poll_state WHERE tenant_id=1 AND profile_id=3');
 scope_t('an admitted health profile with no health state yet refuses the scan',($claim(0,$scope)['status']??'')==='no_assignment');
 $state->execute([4,3,8,$at(-60),$at(-60),$at(240)]);
 $pdo->exec("UPDATE network_device_poll_state SET current_status='never',last_poll_run_id=NULL,last_attempt_at=NULL,last_success_at=NULL,next_poll_at=NULL,sys_uptime_ticks=NULL,response_ms=NULL WHERE tenant_id=1 AND device_id=4");
 scope_t('a never-polled health device refuses the scan',($claim(0,$scope)['status']??'')==='no_assignment');
 $pdo->exec('DELETE FROM network_device_poll_state WHERE tenant_id=1 AND device_id=4');$state->execute([4,3,8,$at(-60),$at(-60),$at(240)]);
 /* A second, non-admitted device on health profile 2 has state; admitted device 3 has none. */
 $device->execute([6,2,str_repeat('c',64)]);$state->execute([6,2,7,$at(-60),$at(-60),$at(240)]);
 $pdo->exec('DELETE FROM network_device_poll_state WHERE tenant_id=1 AND device_id=3');
 scope_t('an admitted device with no health state refuses the scan even when its profile has other state rows',($claim(0,$scope)['status']??'')==='no_assignment');
 $state->execute([3,2,7,$at(-60),$at(-60),$at(240)]);
 /* Device 6 is no longer admitted and its leftover state is long past due: it must not block scans. */
 $pdo->exec("UPDATE network_device_poll_state SET last_attempt_at='".$at(-1200)."',last_success_at='".$at(-1200)."',next_poll_at='".$at(-600)."' WHERE tenant_id=1 AND device_id=6");

 $busyHash=hash('sha256','busy-token');
 $st=$pdo->prepare('UPDATE network_scan_profiles SET lease_owner_agent_id=10,lease_token_hash=?,lease_generation=lease_generation+1,lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=? WHERE tenant_id=1 AND id=2');
 $st->execute([$busyHash,$at(0),$at(0),$at(60)]);
 scope_t('a collector holding a live health lease is never offered a scan',($claim(0,$scope)['status']??'')==='no_assignment');
 $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL WHERE tenant_id=1 AND id=2');
 $beforeLeases=$leases();

 /* Clear collector: only the opted-in profile is claimed, never a health or other profile. */
 $setNext(240);
 $granted=$claim(0,$scope);$lease=$granted['lease']??[];
 scope_t('with health clear the scan takes only opted-in profile 1',($granted['status']??'')==='assigned'&&($lease['profile_id']??0)===1);
 scope_t('a dropped device\'s past-due leftover state does not block the scan',($granted['status']??'')==='assigned');
 scope_t('the scan lease ends before the next health poll is due, though the configured lease is 600 s',($lease['expires_at']??'')!==''&&$lease['expires_at']<=$at(MP_SNMP_DISCOVERY_MAX_LEASE_SEC)&&$lease['expires_at']<$at(240));
 $after=$leases();$healthProfilesSame=true;foreach([1,2]as$i)if($after[$i]!==$beforeLeases[$i])$healthProfilesSame=false;
 scope_t('health profiles 2 and 3 keep their leases and their runs stay completed',$healthProfilesSame&&$healthRuns()===$beforeRuns);
 scope_t('the collector is busy now, so no second scan is offered',($claim(1,['restricted'=>true,'profile_ids'=>[1,5],'health_profile_ids'=>[2,3],'health_device_ids'=>[3,4]])['status']??'')==='no_assignment');

 /* Renewal: never past the total cap, and a withdrawn opt-in stops the scan at its next renewal. */
 $token=(string)$lease['lease_token'];$generation=(int)$lease['generation'];
 $renew=static fn(int$sec,array$s):array=>snmp_collector_renew($pdo,10,$token,$clock->modify(sprintf('%+d seconds',$sec)),$settings,$generation,$s);
 $ok=$renew(60,$scope);
 scope_t('renewal inside the cap never extends past it',($ok['status']??'')==='renewed'&&($ok['expires_at']??'')<=$at(MP_SNMP_DISCOVERY_MAX_LEASE_SEC));
 scope_t('a withdrawn opt-in supersedes the running scan',($renew(90,['restricted'=>true,'profile_ids'=>[5],'health_profile_ids'=>[2,3],'health_device_ids'=>[3,4]])['status']??'')==='superseded');
 /* Keep the lease itself alive and the collector fresh, so only the total cap can refuse this renewal. */
 $pdo->exec("UPDATE network_scan_profiles SET lease_expires_at='".$at(400)."' WHERE tenant_id=1 AND id=1");
 $pdo->exec("UPDATE agents SET last_seen_at='".$at(MP_SNMP_DISCOVERY_MAX_LEASE_SEC)."' WHERE id=10");
 scope_t('renewal at or past the total cap is refused',($renew(MP_SNMP_DISCOVERY_MAX_LEASE_SEC,$scope)['status']??'')==='expired');
 snmp_collector_release($pdo,10,$token,$generation);

 /* Concurrency: another session holds and then commits a port-listing lease on profile 3 while this
    scan claim waits. The claim must see the committed lease and refuse, never a stale snapshot. */
 $pdo->exec("UPDATE agents SET last_seen_at='".$at(300)."' WHERE id=10");$setNext(540);
 $child=$root.'/lease_holder.php';
 file_put_contents($child,'<?php $o=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION];$p=new PDO($argv[1],$argv[2],$argv[3],$o);$p->exec("SET time_zone = \'+00:00\'");'.
  '$p->beginTransaction();$st=$p->prepare("UPDATE network_scan_profiles SET lease_owner_agent_id=10,lease_token_hash=?,lease_generation=lease_generation+1,lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=? WHERE tenant_id=1 AND id=3");'.
  '$st->execute([hash("sha256","walk-token"),$argv[4],$argv[4],$argv[5]]);echo "locked
";fflush(STDOUT);sleep(3);$p->commit();echo "committed
";');
 $proc=proc_open([PHP_BINARY,$child,$dsn.';dbname='.$schema,$user,$pass,$at(300),$at(480)],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 $locked=is_resource($proc)?trim((string)fgets($pipes[1])):'';
 $pdo->exec('SET SESSION innodb_lock_wait_timeout=30');$waitStart=microtime(true);
 $raced=$locked==='locked'?$claim(300,$scope):['status'=>'child_failed'];$waited=microtime(true)-$waitStart;
 $committed=is_resource($proc)?trim((string)stream_get_contents($pipes[1])):'';if(is_resource($proc))proc_close($proc);
 scope_t('a lease committed by another session while the claim waits is seen, so no scan runs beside the walk',
  $locked==='locked'&&$committed==='committed'&&$waited>=1.0&&($raced['status']??'')==='no_assignment');
 $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL WHERE tenant_id=1 AND id=3');

 /* Defence in depth: with the lease-state CHECK removed, a lease with no claim time cannot renew past the cap. */
 $pdo->exec('ALTER TABLE network_scan_profiles DROP CHECK ck_netprof_lease_state');
 $nullTok=str_repeat('N',43);$nl=$pdo->prepare('UPDATE network_scan_profiles SET lease_owner_agent_id=10,lease_token_hash=?,lease_generation=lease_generation+1,lease_acquired_at=NULL,lease_renewed_at=?,lease_expires_at=? WHERE tenant_id=1 AND id=1');
 $nl->execute([hash('sha256',$nullTok),$at(300),$at(400)]);$nullGen=(int)$pdo->query('SELECT lease_generation FROM network_scan_profiles WHERE tenant_id=1 AND id=1')->fetchColumn();
 $nullRenew=snmp_collector_renew($pdo,10,$nullTok,$clock->modify('+300 seconds'),$settings,$nullGen,$scope);
 scope_t('a scan lease with no claim time is refused at renewal (fails closed)',($nullRenew['status']??'')==='expired');
 $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL WHERE tenant_id=1 AND id=1');

 /* Tenant fence: tenant 2's collector gets nothing from tenant 1's opt-in, and claims only its own profile. */
 $foreign=$claim(0,['restricted'=>true,'profile_ids'=>[1],'health_profile_ids'=>[2,3],'health_device_ids'=>[3,4]],201);
 $own=$claim(0,['restricted'=>true,'profile_ids'=>[200],'health_profile_ids'=>[],'health_device_ids'=>[]],201);
 scope_t('another tenant cannot use this tenant\'s opt-in and claims only its own profile',($foreign['status']??'')==='no_assignment'
  &&($own['status']??'')==='assigned'&&(($own['lease']['profile_id']??0)===200));

 /* Discovery-only scope (no admission) is unchanged: the lowest due enabled profile, any purpose. */
 $legacy=$claim(MP_SNMP_DISCOVERY_MAX_LEASE_SEC,null);
 scope_t('the unrestricted discovery-only scope keeps its existing behaviour',($legacy['status']??'')==='assigned');
}catch(Throwable$e){fwrite(STDERR,'SNMP discovery claim scope DB test error: '.$e->getMessage()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
