<?php
/**
 * Executed MySQL 8 proof of network scanning for every client: each client's consent row is its
 * scan admission, the runtime scope is always consent-restricted, health goes first on whichever
 * collector the admission names, per-client and per-tenant daily caps hold, Stop/disable-scanning
 * quiet every client's scans without touching health, ongoing monitoring can start beside other
 * clients' admissions, and the server-wide enable-scanning / disable-scanning steps change only
 * the `discovery_enabled` literal.
 *
 * Shape: tenant 1 has RPM (client 1, collector agent 10 on 192.168.0.0/24, health profiles 2 and 3
 * for devices 1 and 2, scan profile 1) and a second client (client 2, collector agent 20 on
 * 10.0.0.0/24, scan profile 4 on an authPriv credential, scan profile 5 on an authNoPriv one).
 * Tenant 2 has client 3 (collector agent 30, scan profile 6). Scopes are passed explicitly, exactly
 * as snmp_discovery_scope_runtime() builds them from the admission.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP all-clients scanning DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_all_clients';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function ac_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-all-clients-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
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
 require_once __DIR__.'/sql_file.php';
 foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-14_phase7_3_snmp_health_monitoring.sql','2026-11-15_snmp_discovery_consents.sql']as$migration)
  mp_test_execute_sql_file($pdo,mp_test_migration($migration));
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_network_alerts.php',
  'snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_discovery_consent.php','snmp_discovery_controller.php']as$file)
  if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>['discovery_enabled'=>false]];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 require_once $root.'/portal/lib/snmp_discovery_controller.php';

 /* A fixed mid-day UTC clock, so "today" and "the last hour" never straddle midnight. */
 $clock=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->setTime(12,0,0);
 $at=static fn(int$sec):string=>$clock->modify(($sec>=0?'+':'').$sec.' seconds')->format('Y-m-d H:i:s');
 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");
 $pdo->exec("INSERT INTO users(id,tenant_id,username,role)VALUES(1,1,'rpm-admin','admin'),(3,1,'rpm-tech','tech'),(2,2,'other-admin','admin')");
 $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(1,1),(2,1),(3,2)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(1,1),(2,2),(3,3)');
 $agent=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json,local_ip)VALUES(?,?,?,?,'Microsoft Windows 11','1.26.24',?,'[\"snmp_collector\"]',?)");
 foreach([[10,1,1,1,'192.168.0.20'],[11,1,1,1,'192.168.0.21'],[20,1,2,2,'10.0.0.20'],[30,2,3,3,'10.1.0.30']]as[$id,$t,$c,$s,$ip])$agent->execute([$id,$t,$c,$s,$at(0),$ip]);
 $cred=$pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(?,?,?,?,'v3',?,'readonly','sha1',?,?,1,1)");
 foreach([[7,1,1,'auth_priv','aes128'],[8,1,2,'auth_priv','aes128'],[9,1,2,'auth_no_priv','none'],[10,2,3,'auth_priv','aes128']]as[$id,$t,$c,$level,$priv])
  $cred->execute([$id,$t,$c,"cred-$id",$level,$priv,snmp_secret_encrypt('{"auth_secret":"fixture-a","privacy_secret":"fixture-p"}',$master,$t,$c,'v3',1)]);
 $profile=$pdo->prepare("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled)VALUES(?,?,?,NULL,?,?,JSON_ARRAY(?),'v3_only',60,256,1)");
 $collector=$pdo->prepare("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(?,?,?,?,'primary',1,1)");
 foreach([[1,1,1,7,'rpm scan','192.168.0.0/24',9,10],[2,1,1,7,'exact-1','192.168.0.145/32',3,10],[3,1,1,7,'exact-2','192.168.0.51/32',4,10],
  [4,1,2,8,'client 2 scan','10.0.0.0/24',11,20],[5,1,2,9,'client 2 weak','10.0.0.0/24',12,20],[6,2,3,10,'tenant 2 scan','10.1.0.0/24',13,30],[7,1,1,7,'rpm second collector','192.168.0.0/24',14,11]]as[$pid,$t,$c,$cr,$name,$cidr,$cid,$aid]){
  $profile->execute([$pid,$t,$c,$cr,$name,$cidr]);$collector->execute([$cid,$t,$pid,$aid]);
 }
 foreach([[1,2,'192.168.0.145'],[2,3,'192.168.0.51']]as[$did,$pid,$ip]){
  $pdo->exec("INSERT INTO network_devices(id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,device_status)VALUES($did,1,1,1,$pid,'".str_repeat((string)$did,64)."','provisional_ip','reachable')");
  $pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,targets_attempted,targets_reachable,scheduled_at,started_at,finished_at)
   VALUES(1,?,10,1,'completed',1,1,?,?,?)")->execute([$pid,$at(-900),$at(-900),$at(-890)]);$pollRun=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO network_device_poll_state(tenant_id,device_id,profile_id,last_poll_run_id,current_status,last_attempt_at,last_success_at,next_poll_at,sys_uptime_ticks,response_ms)
   VALUES(1,?,?,?,'reachable',?,?,?,1000,5)")->execute([$did,$pid,$pollRun,$at(-890),$at(-890),$at(600)]);
 }
 $settings=['discovery_enabled'=>true,'polling_enabled'=>true,'allow_v2c'=>false,'collector_lease_sec'=>180,'collector_stale_after_sec'=>900,'max_profile_hosts'=>4096];
 /* Exactly the runtime scopes the RPM admission produces: agent 10 is its collector, agent 20 is not, tenant 2 has none. */
 $scopeFor=['10'=>snmp_discovery_scope_consented([2,3],[1,2]),'11'=>snmp_discovery_scope_consented([2,3],[1,2],[10]),'20'=>snmp_discovery_scope_consented([2,3],[]),'30'=>snmp_discovery_scope_consented([],[])];
 $claim=static fn(int$agentId,?DateTimeImmutable$when=null):array=>snmp_collector_claim($pdo,$agentId,$when??$clock,$settings,$scopeFor[(string)$agentId]);
 $releaseBy=static function(int$agentId,array$claimed)use($pdo):void{
  if(($claimed['status']??'')==='assigned')snmp_collector_release($pdo,$agentId,(string)$claimed['lease']['lease_token'],(int)$claimed['lease']['generation']);};
 $healthLeases=static fn():array=>$pdo->query('SELECT id,lease_owner_agent_id,lease_generation FROM network_scan_profiles WHERE id IN (2,3) ORDER BY id')->fetchAll();
 $healthBefore=$healthLeases();

 /* 1. The scope shape: a consent scope never names profiles and is always restricted. */
 ac_t('a consent scope sanitizes to itself; naming profiles or unrestricting it fails closed to nothing',
  snmp_discovery_scope_sanitize($scopeFor['10'])===$scopeFor['10']&&snmp_discovery_scope_sanitize($scopeFor['20'])===$scopeFor['20']
  &&snmp_discovery_scope_sanitize(array_replace($scopeFor['20'],['profile_ids'=>[4]]))===null
  &&snmp_discovery_scope_sanitize(array_replace($scopeFor['30'],['restricted'=>false]))===null
  &&snmp_discovery_scope_sanitize(array_replace($scopeFor['30'],['any_consented'=>'yes']))===null
  &&snmp_discovery_scope_none()['any_consented']===false&&snmp_discovery_scope_none()['restricted']===true);

 /* 2. No consent, no scan: every enabled profile is refused, for every client. */
 ac_t('without a consent admission no client is scanned, whatever profiles and collectors are enabled',
  ($claim(10)['status']??'')==='no_assignment'&&($claim(20)['status']??'')==='no_assignment'&&($claim(30)['status']??'')==='no_assignment');

 /* 3. authNoPriv is never scanned, even with consent. */
 snmp_discovery_consent_record($pdo,1,2,5,1,'SCAN 10.0.0.0/24');
 ac_t('an authNoPriv credential is never scanned even with a recorded consent',($claim(20)['status']??'')==='no_assignment');
 snmp_discovery_consent_revoke($pdo,1,2,5,1);

 /* 4. The second client scans while RPM's health is admitted, without any health admission of its own. */
 $c4=snmp_discovery_consent_record($pdo,1,2,4,1,'SCAN 10.0.0.0/24');
 $scan4=$claim(20);
 ac_t('client 2 is scanned on its own collector with only its consent, using the gentle limits',
  ($scan4['status']??'')==='assigned'&&(int)$scan4['lease']['profile_id']===4&&(int)$scan4['lease']['client_id']===2
  &&($scan4['lease']['limits']['max_concurrency']??0)===8&&($scan4['lease']['limits']['max_hosts']??0)===256
  &&$scan4['lease']['cidrs']===['10.0.0.0/24']&&$healthLeases()===$healthBefore);
 /* The same collector holding a scan gets no second one; renewal holds while consent holds. */
 $renew4=snmp_collector_renew($pdo,20,(string)$scan4['lease']['lease_token'],$clock->modify('+30 seconds'),$settings,(int)$scan4['lease']['generation'],$scopeFor['20']);
 ac_t('a busy collector gets no second scan, and the held scan renews',($claim(20)['status']??'')==='no_assignment'&&($renew4['status']??'')==='renewed');
 $releaseBy(20,$scan4);

 /* 5. Health first on the shared collector: RPM's consented scan waits while a health poll is due,
       and the second client's scan on its own collector is not held up by it. */
 snmp_discovery_consent_record($pdo,1,1,1,1,'SCAN 192.168.0.0/24');
 $pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=? WHERE tenant_id=1')->execute([$at(60)]);
 $dueRpm=$claim(10);$pdo->exec('DELETE FROM network_scan_runs');$otherWhileDue=$claim(20);
 ac_t('a due health poll holds the scan on its own collector only; another client scans meanwhile and health leases are untouched',
  ($dueRpm['status']??'')==='no_assignment'&&($otherWhileDue['status']??'')==='assigned'&&(int)$otherWhileDue['lease']['profile_id']===4
  &&$healthLeases()===$healthBefore);
 $releaseBy(20,$otherWhileDue);
 /* A live health lease on the shared collector also holds the scan; with health clear it runs. */
 $pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=? WHERE tenant_id=1')->execute([$at(600)]);
 $pdo->prepare("UPDATE network_scan_profiles SET lease_owner_agent_id=10,lease_generation=GREATEST(lease_generation,1),lease_token_hash=REPEAT('h',64),lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=? WHERE id=2")
  ->execute([$at(-10),$at(-10),$at(120)]);
 $busyRpm=$claim(10);
 $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL WHERE id=2');
 $clearRpm=$claim(10);
 ac_t('a live health lease holds the shared collector; once clear, RPM\'s consented scan runs and never takes a health profile',
  ($busyRpm['status']??'')==='no_assignment'&&($clearRpm['status']??'')==='assigned'&&(int)$clearRpm['lease']['profile_id']===1);
 $releaseBy(10,$clearRpm);

 /* 5c. A second collector of the admitted client (agent 11, on RPM's network) gets the same health
       clearance and waits while the admission's collector (agent 10) holds a lease. Its profile has
       the same range as profile 1, and a client's scans never overlap (the older consent would keep
       scanning), so profile 1's consent is revoked first. */
 snmp_discovery_consent_revoke($pdo,1,1,1,1);
 snmp_discovery_consent_record($pdo,1,1,7,1,'SCAN 192.168.0.0/24');$pdo->exec('DELETE FROM network_scan_runs');
 $pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=? WHERE tenant_id=1')->execute([$at(60)]);
 $dueSecond=$claim(11);
 $pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=? WHERE tenant_id=1')->execute([$at(600)]);
 $pdo->prepare("UPDATE network_scan_profiles SET lease_owner_agent_id=10,lease_generation=GREATEST(lease_generation,1),lease_token_hash=REPEAT('h',64),lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=? WHERE id=2")
  ->execute([$at(-10),$at(-10),$at(120)]);
 $busySecond=$claim(11);
 $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL WHERE id=2');
 $clearSecond=$claim(11);
 ac_t('a second collector of the admitted client waits for due health polls and for the admission collector\'s lease, then scans',
  ($dueSecond['status']??'')==='no_assignment'&&($busySecond['status']??'')==='no_assignment'
  &&($clearSecond['status']??'')==='assigned'&&(int)$clearSecond['lease']['profile_id']===7
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE id IN (2,3) AND lease_owner_agent_id IS NOT NULL')->fetchColumn()===0);
 $releaseBy(11,$clearSecond);snmp_discovery_consent_revoke($pdo,1,1,7,1);
 $pdo->exec('UPDATE network_scan_profiles SET is_enabled=0 WHERE id=7');$pdo->exec('UPDATE network_collectors SET is_enabled=0 WHERE id=14');

 /* 6. A profile health has used is never scanned, even with a consent row written behind the library's back. */
 $hash=snmp_discovery_consent_ranges(['192.168.0.145/32'])['sha256'];
 $pdo->prepare("INSERT INTO network_scan_consents(tenant_id,client_id,profile_id,ranges_json,ranges_sha256,approved_by_user_id,approved_by_username,confirm_text)
  VALUES(1,1,2,JSON_ARRAY('192.168.0.145/32'),?,1,'rpm-admin','forged')")->execute([$hash]);
 $pdo->exec('DELETE FROM network_scan_runs');snmp_discovery_consent_revoke($pdo,1,1,1,1);
 $noAdmissionScope=snmp_collector_claim($pdo,10,$clock,$settings,snmp_discovery_scope_consented([],[]));
 ac_t('a health-used profile is never scanned, even with a consent row and no admission naming it',
  ($noAdmissionScope['status']??'')==='no_assignment'&&!in_array(2,snmp_discovery_admitted_profile_ids($pdo,1),true));
 $pdo->exec('DELETE FROM network_scan_consents WHERE profile_id=2');

 /* 7. Tenant isolation: tenant 2 scans its own client with its own consent, and no tenant can consent for another. */
 $foreign=false;try{snmp_discovery_consent_record($pdo,1,3,6,1,'SCAN 10.1.0.0/24');}catch(Throwable$e){$foreign=true;}
 $foreignAdmin=false;try{snmp_discovery_consent_record($pdo,2,3,6,1,'SCAN 10.1.0.0/24');}catch(Throwable$e){$foreignAdmin=true;}
 snmp_discovery_consent_record($pdo,2,3,6,2,'SCAN 10.1.0.0/24');$scan6=$claim(30);
 ac_t('tenant 2 scans only with its own admin\'s consent; another tenant\'s profile or admin is refused',
  $foreign&&$foreignAdmin&&($scan6['status']??'')==='assigned'&&(int)$scan6['lease']['profile_id']===6
  &&snmp_discovery_admitted_profile_ids($pdo,1)===[4]&&snmp_discovery_admitted_profile_ids($pdo,2)===[6]);
 $releaseBy(30,$scan6);

 /* 8. Daily caps: 24 per client, 96 per tenant, hourly floor per profile unchanged. */
 $pdo->exec('DELETE FROM network_scan_runs');
 $run=$pdo->prepare("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at,finished_at)VALUES(?,?,?,'completed',?,?,?)");
 for($i=0;$i<MP_SNMP_DISCOVERY_DAILY_RUNS;$i++)$run->execute([1,4,20,$at(-10800),$at(-10800),$at(-10790)]);
 $clientCapped=$claim(20);
 ac_t('client 2 at 24 scans today is held while the tenant is under 96',
  MP_SNMP_DISCOVERY_DAILY_RUNS===24&&MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS===96
  &&snmp_discovery_runs_today($pdo,1,$clock,2)===24&&snmp_discovery_runs_today($pdo,1,$clock,1)===0&&snmp_discovery_runs_today($pdo,1,$clock)===24
  &&($clientCapped['status']??'')==='no_assignment');
 $pdo->exec('DELETE FROM network_scan_runs');
 for($i=0;$i<MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS;$i++)$run->execute([1,1,10,$at(-10800),$at(-10800),$at(-10790)]);
 $tenantCapped=$claim(20);$otherTenant=$claim(30);
 ac_t('a tenant at 96 scans today holds every client of that tenant, never another tenant',
  snmp_discovery_runs_today($pdo,1,$clock,2)===0&&($tenantCapped['status']??'')==='no_assignment'
  &&($otherTenant['status']??'')==='assigned'&&(int)$otherTenant['lease']['profile_id']===6);
 $releaseBy(30,$otherTenant);
 $pdo->exec('DELETE FROM network_scan_runs');
 $run->execute([1,4,20,$at(-1800),$at(-1800),$at(-1790)]);$hourly=$claim(20);
 $pdo->exec('DELETE FROM network_scan_runs');$free=$claim(20);
 ac_t('the hourly floor per profile still holds, and with room the client scans again',
  ($hourly['status']??'')==='no_assignment'&&($free['status']??'')==='assigned');

 /* 9. Quieting every client's scans (Stop, disable-scanning): scan runs and leases only. */
 $pdo->prepare("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at)VALUES(1,4,20,'running',?,?)")->execute([$at(0),$at(0)]);
 $pdo->exec("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status)VALUES(1,2,10,2,'queued')");
 $pdo->prepare("UPDATE network_scan_profiles SET lease_owner_agent_id=10,lease_generation=GREATEST(lease_generation,1),lease_token_hash=REPEAT('h',64),lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=? WHERE id=2")
  ->execute([$at(-10),$at(-10),$at(120)]);
 $consentsBefore=$pdo->query('SELECT id,revoked_at FROM network_scan_consents ORDER BY id')->fetchAll();
 $quieted=snmp_discovery_quiet_all_scans($pdo,snmp_health_pilot_tenant_ids($pdo));
 $p4=$pdo->query('SELECT lease_owner_agent_id,is_enabled FROM network_scan_profiles WHERE id=4')->fetch();
 ac_t('quieting every scan cancels scan runs and clears scan leases, and never touches health work, consents or rows',
  $quieted['tenants']===2&&$quieted['runs_cancelled']===1&&$quieted['leases_cleared']===1
  &&$p4['lease_owner_agent_id']===null&&(int)$p4['is_enabled']===1
  &&$pdo->query("SELECT COUNT(*) FROM network_scan_runs WHERE run_status IN ('queued','running')")->fetchColumn()==0
  &&$pdo->query("SELECT COUNT(*) FROM network_poll_runs WHERE run_status='queued'")->fetchColumn()==1
  &&(int)$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=2')->fetchColumn()===10
  &&$pdo->query('SELECT id,revoked_at FROM network_scan_consents ORDER BY id')->fetchAll()===$consentsBefore);
 $pdo->exec("DELETE FROM network_poll_runs WHERE run_status='queued'");
 $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL WHERE id=2');

 /* 10. Ongoing monitoring starts beside other clients' scan admissions (rows only), a finite pilot does not. */
 $pdo->exec('UPDATE network_scan_profiles SET is_enabled=0 WHERE id IN (1,2,3,5,7)');$pdo->exec('UPDATE network_collectors SET is_enabled=0 WHERE profile_id IN (1,2,3,5,7)');
 $ongoingQuiet=snmp_health_pilot_global_quiet($pdo,'profiles',true,[2,3])&&snmp_health_pilot_global_quiet($pdo,'collectors',true,[2,3]);
 $finiteQuiet=snmp_health_pilot_global_quiet($pdo,'profiles')||snmp_health_pilot_global_quiet($pdo,'collectors');
 $pdo->exec('UPDATE network_scan_profiles SET is_enabled=1 WHERE id=5');$unconsented=snmp_health_pilot_global_quiet($pdo,'profiles',true,[2,3]);
 $pdo->exec('UPDATE network_scan_profiles SET is_enabled=0 WHERE id=5');
 /* Only VALID consents count: a lapsed-but-unrevoked one (its admin demoted) does not exclude its rows. */
 $pdo->exec("UPDATE users SET role='tech' WHERE id=1");$lapsedQuiet=snmp_health_pilot_global_quiet($pdo,'profiles',true,[2,3]);
 $lapsedIds=snmp_discovery_admitted_profile_ids($pdo,1);$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
 $leaseHeld=$pdo->prepare("UPDATE network_scan_profiles SET lease_owner_agent_id=20,lease_generation=GREATEST(lease_generation,1),lease_token_hash=REPEAT('s',64),lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=? WHERE id=4");
 $leaseHeld->execute([$at(-10),$at(-10),$at(120)]);$leasesQuiet=snmp_health_pilot_global_quiet($pdo,'leases');
 $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL WHERE id=4');
 ac_t('ongoing monitoring may start beside rows with a valid consent; a finite pilot, an unconsented or lapsed profile, or a live scan lease still block',
  $ongoingQuiet&&!$finiteQuiet&&!$unconsented&&!$leasesQuiet&&snmp_health_pilot_global_quiet($pdo,'leases')
  &&!$lapsedQuiet&&$lapsedIds===[]&&snmp_discovery_admitted_profile_ids($pdo,1)===[4]);
 $pdo->exec('UPDATE network_scan_profiles SET is_enabled=1 WHERE id IN (1,2,3)');$pdo->exec('UPDATE network_collectors SET is_enabled=1 WHERE profile_id IN (1,2,3)');

 /* 11. enable-scanning / disable-scanning: only the literal changes, beside the admitted health. */
 $contract=static fn(int$p,int$c,int$d,string$ip):array=>['profile_id'=>$p,'collector_id'=>$c,'device_id'=>$d,'ip'=>$ip,
  'credential_id'=>7,'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha1','privacy_protocol'=>'aes128','polling_interval_sec'=>300];
 $adm=snmp_health_pilot_window_sanitize(['kind'=>MP_SNMP_HEALTH_MONITORING_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>1,'agent_id'=>10,
  'duration_hours'=>null,'started_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-86400),'expires_at'=>null,
  'targets'=>[$contract(2,3,1,'192.168.0.145'),$contract(3,4,2,'192.168.0.51')],'admission_id'=>str_repeat('a',32)]);
 if($adm===null)throw new RuntimeException('fixture admission refused');$admBefore=$adm;
 $spec=['tenant_id'=>1,'client_id'=>1,'agent_id'=>10,'targets'=>[
  ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145'],['profile_id'=>3,'collector_id'=>4,'device_id'=>2,'ip'=>'192.168.0.51']]];
 $rawBase=['discovery_enabled'=>false,'polling_enabled'=>true,'allow_v2c'=>false,'interfaces_enabled'=>false,'lldp_topology_enabled'=>false,
  'rules_enabled'=>false,'alerts_enabled'=>false,'credential_master_key_b64'=>base64_encode($master)];
 $cfgBase="<?php\nreturn [\n 'network_snmp'=>[\n  'discovery_enabled'=>false,\n  'polling_enabled'=>true,\n  'interfaces_enabled' => false,\n  'lldp_topology_enabled' => false,\n  'allow_v2c'=>false,\n ],\n];\n";
 $cfgOn=str_replace("'discovery_enabled'=>false","'discovery_enabled'=>true",$cfgBase);
 $cfg=$cfgBase;$fail='';$casLog=[];
 $io=['permitted'=>static fn():bool=>true,
  'write_config'=>static function(bool$from,bool$to,bool$cas)use(&$cfg,&$fail,&$casLog):void{
   $casLog[]=[$from,$to,$cas];if($fail==='write_config'&&$to)throw new RuntimeException('injected');
   $next=snmp_health_pilot_config_discovery_transition($cfg,$from,$to);if($next===null)throw new RuntimeException('config gate refused');$cfg=$next;},
  'read_config'=>static function()use(&$cfg,&$fail):string{return$fail==='verify'?$cfg.' ':$cfg;},
  'read_admission'=>static function()use(&$adm):?array{return$adm;}];
 $rawNow=static function()use(&$cfg,$rawBase):array{$l=snmp_health_pilot_config_literals($cfg);$raw=$rawBase;$raw['discovery_enabled']=$l['discovery_enabled']['value'];return$raw;};
 $check=snmp_scanning_enable($pdo,$spec,$adm,$rawNow(),$cfg,$io,true);
 ac_t('enable-scanning --check passes, counts the consent admissions on the server, and changes nothing',
  $check['ok']===true&&$check['changed']===false&&!in_array(false,$check['checks'],true)&&$check['consented_profiles']===2
  &&$cfg===$cfgBase&&$casLog===[]);
 $noAdmission=snmp_scanning_enable($pdo,$spec,null,$rawNow(),$cfg,$io,true);
 $v2c=snmp_scanning_enable($pdo,$spec,$adm,array_replace($rawNow(),['allow_v2c'=>true]),$cfg,$io,true);
 $foreignScope=snmp_scanning_enable($pdo,array_replace($spec,['client_id'=>2]),$adm,$rawNow(),$cfg,$io,true);
 ac_t('enable-scanning refuses without the admitted health, with v2c on, or for a scope that is not the admission',
  $noAdmission['ok']===false&&$noAdmission['checks']['health_admitted_now']===false
  &&$v2c['ok']===false&&$v2c['checks']['v2c_off']===false&&$foreignScope['ok']===false&&$foreignScope['checks']['admission_scope']===false
  &&$cfg===$cfgBase);
 $compensated=[];
 foreach(['write_config','verify']as$point){
  $fail=$point;$threw=null;
  try{snmp_scanning_enable($pdo,$spec,$adm,$rawNow(),$cfg,$io);}catch(SnmpDiscoveryStepFailed$e){$threw=$e->compensation;}
  $fail='';$compensated[$point]=$threw!==null&&($threw['complete']??'')==='yes'&&$cfg===$cfgBase;
 }
 ac_t('a failed enable-scanning puts the literal back',!in_array(false,$compensated,true));
 $casLog=[];$on=snmp_scanning_enable($pdo,$spec,$adm,$rawNow(),$cfg,$io);
 $raw=$rawNow();
 ac_t('enable-scanning turns only the literal on; the admission is unchanged and health stays admitted',
  $on['ok']===true&&$on['changed']===true&&$cfg===$cfgOn&&$casLog===[[false,true,true]]&&$adm===$admBefore
  &&snmp_health_pilot_runtime_preflight($raw,true,true,$adm)['ok']
  &&!snmp_health_monitoring_gate_status($raw,$adm,false)['blocked']);
 $again=snmp_scanning_enable($pdo,$spec,$adm,$rawNow(),$cfg,$io,true);
 ac_t('enable-scanning refuses when scanning is already on',$again['ok']===false&&$again['checks']['not_already_on']===false);
 $leaseHeld->execute([$at(-10),$at(-10),$at(120)]);
 $pdo->prepare("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at)VALUES(1,4,20,'running',?,?)")->execute([$at(0),$at(0)]);
 $off=snmp_scanning_disable($pdo,$spec,$cfg,$io);$offAgain=snmp_scanning_disable($pdo,$spec,$cfg,$io);
 ac_t('disable-scanning turns the literal off, quiets every client\'s scans, keeps consents, and is idempotent',
  $off['ok']===true&&$off['checks']['config_was_on']===true&&$cfg===$cfgBase&&$off['stopped']['runs_cancelled']===1&&$off['stopped']['leases_cleared']===1
  &&$offAgain['ok']===true&&$offAgain['checks']['config_was_on']===false&&$cfg===$cfgBase
  &&snmp_discovery_admitted_profile_ids($pdo,1)===[4]&&$adm===$admBefore);

 /* 12. Audit rows: ids and counts only. */
 $details=$pdo->query("SELECT action,detail FROM audit_log WHERE action LIKE 'snmp_%' ORDER BY id")->fetchAll();
 $leaky=array_filter($details,static fn(array$r):bool=>preg_match('/\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}|fixture|readonly|SCAN /',(string)$r['detail'])===1);
 $actions=array_values(array_unique(array_column($details,'action')));
 ac_t('audit rows carry ids and counts only: no address, range, username or secret',
  $leaky===[]&&in_array('snmp_scanning_enabled',$actions,true)&&in_array('snmp_scanning_disabled',$actions,true)
  &&in_array('snmp_discovery_consent_recorded',$actions,true));
}catch(Throwable$e){$fails++;echo'FAIL fixture: '.get_class($e).': '.$e->getMessage()."\n";}
finally{if(isset($admin)&&isset($quoted)){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}}}
echo($fails===0?"ALL $passes CHECKS PASSED":"CHECKS FAILED")."; FAIL=$fails\n";exit($fails===0?0:1);
