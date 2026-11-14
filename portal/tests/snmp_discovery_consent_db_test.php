<?php
/**
 * Executed MySQL 8 proof for network scanning consent: who granted it, when, for exactly which
 * ranges; it lapses when the granting admin is removed, disabled, demoted or moved; revoking stops a
 * running scan at once; and no read or write crosses tenants.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP discovery consent DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_disc_consent';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function consent_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
$throws=static function(callable$fn):bool{try{$fn();return false;}catch(Throwable$e){return true;}};
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-disc-consent-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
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
 foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-14_phase7_3_snmp_health_monitoring.sql','2026-11-15_snmp_discovery_consents.sql']as$migration)
  mp_test_execute_sql_file($pdo,mp_test_migration($migration));
 consent_t('the consent migration is safe to apply twice',!$throws(fn()=>mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-15_snmp_discovery_consents.sql'))));
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_discovery_consent.php']as$file)if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);$settings=['discovery_enabled'=>true,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 require_once $root.'/portal/lib/snmp_polling.php';require_once $root.'/portal/lib/snmp_discovery_consent.php';

 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");
 $pdo->exec("INSERT INTO users(id,tenant_id,username,role,is_active)VALUES(1,1,'rpm-admin','admin',1),(3,1,'rpm-tech','tech',1),(2,2,'other-admin','admin',1)");
 $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(1,1),(9,1),(21,2)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(1,1),(211,21)');
 $pdo->exec("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json)VALUES(10,1,1,1,'Microsoft Windows 11','1.26.24',NOW(),'[\"snmp_collector\"]')");
 $cred=$pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(?,?,?,'v3','v3','auth_priv','poller','sha256','aes128',?,1,1)");
 $cred->execute([2,1,1,snmp_secret_encrypt('{"auth_secret":"auth1234","privacy_secret":"priv1234"}',$master,1,1,'v3',1)]);
 $cred->execute([20,2,21,snmp_secret_encrypt('{"auth_secret":"auth5678","privacy_secret":"priv5678"}',$master,2,21,'v3',1)]);
 $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled)VALUES(1,1,1,1,2,'router discovery',JSON_ARRAY('192.168.0.0/24'),1),(200,2,21,211,20,'other tenant',JSON_ARRAY('192.168.0.0/24'),1)");
 $pdo->exec("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,1,10,'primary',1,1)");
 $valid=static fn():bool=>snmp_discovery_consent_valid($pdo,1,1,1);

 consent_t('no consent recorded means not valid',!$valid());
 consent_t('only an active admin of the same tenant, for a profile of that client, can record consent',
  $throws(fn()=>snmp_discovery_consent_record($pdo,1,1,1,3,'ALLOW_NETWORK_SCAN'))
  &&$throws(fn()=>snmp_discovery_consent_record($pdo,1,1,1,2,'ALLOW_NETWORK_SCAN'))
  &&$throws(fn()=>snmp_discovery_consent_record($pdo,1,9,1,1,'ALLOW_NETWORK_SCAN'))
  &&$throws(fn()=>snmp_discovery_consent_record($pdo,2,21,1,2,'ALLOW_NETWORK_SCAN'))
  &&$throws(fn()=>snmp_discovery_consent_record($pdo,1,1,1,1,''))
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_consents')->fetchColumn()===0);
 $first=snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');
 $row=$pdo->query('SELECT * FROM network_scan_consents WHERE id='.(int)$first['id'])->fetch();
 consent_t('a recorded consent keeps who granted it, when, and the exact ranges',$valid()&&is_array($row)&&(int)$row['tenant_id']===1
  &&(int)$row['approved_by_user_id']===1&&$row['approved_by_username']==='rpm-admin'&&$row['created_at']!==null
  &&json_decode((string)$row['ranges_json'],true)===['192.168.0.0/24']&&$row['ranges_sha256']===hash('sha256','["192.168.0.0/24"]'));
 consent_t('another tenant can neither see nor use this consent',!snmp_discovery_consent_valid($pdo,2,1,1)&&!snmp_discovery_consent_valid($pdo,2,21,1)
  &&$throws(fn()=>snmp_discovery_consent_revoke($pdo,2,1,1,2))&&$valid());

 $pdo->exec("UPDATE network_scan_profiles SET cidrs_json=JSON_ARRAY('192.168.0.0/23') WHERE tenant_id=1 AND id=1");
 consent_t('changing the profile ranges lapses the consent',!$valid());
 $second=snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');
 consent_t('a new consent for the new ranges replaces the old one',$valid()&&$second['revoked']===1
  &&$pdo->query('SELECT revoked_by_username FROM network_scan_consents WHERE id='.(int)$first['id'])->fetchColumn()==='rpm-admin');
 $pdo->exec("UPDATE network_scan_profiles SET cidrs_json=JSON_ARRAY('192.168.0.0/24') WHERE tenant_id=1 AND id=1");
 snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');

 /* A lapse is permanent: once seen, restoring the admin or the ranges never brings the consent back. */
 $reason=static fn():?string=>($v=$pdo->query('SELECT revoked_reason FROM network_scan_consents WHERE tenant_id=1 AND profile_id=1 ORDER BY id DESC LIMIT 1')->fetchColumn())===false?null:$v;
 $scopeOnly1=['restricted'=>true,'profile_ids'=>[1],'health_profile_ids'=>[],'health_device_ids'=>[]];
 $pdo->exec("UPDATE users SET role='tech' WHERE id=1");
 $observed=snmp_collector_claim($pdo,10,new DateTimeImmutable('now',new DateTimeZone('UTC')),$settings,$scopeOnly1);
 $pdo->exec("UPDATE users SET role='admin' WHERE id=1");
 consent_t('a demoted admin\'s consent lapses for good once a claim sees it, even after the admin is restored',
  ($observed['status']??'')==='no_assignment'&&!$valid()&&$reason()==='admin_lost');
 $lapsedForGood=[];
 foreach(["is_active=0"=>"is_active=1","tenant_id=2"=>"tenant_id=1"]as$break=>$restore){
  snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');$pdo->exec("UPDATE users SET $break WHERE id=1");
  $lapsedForGood[$break]=snmp_discovery_consent_lapse($pdo,1,1,1);$pdo->exec("UPDATE users SET $restore WHERE id=1");
  $lapsedForGood[$break]=$lapsedForGood[$break]&&!$valid()&&$reason()==='admin_lost';}
 snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');
 $pdo->exec("UPDATE network_scan_profiles SET cidrs_json=JSON_ARRAY('192.168.0.0/23') WHERE tenant_id=1 AND id=1");
 $lapsedForGood['ranges']=snmp_discovery_consent_lapse($pdo,1,1,1);
 $pdo->exec("UPDATE network_scan_profiles SET cidrs_json=JSON_ARRAY('192.168.0.0/24') WHERE tenant_id=1 AND id=1");
 $lapsedForGood['ranges']=$lapsedForGood['ranges']&&!$valid()&&$reason()==='ranges_changed';
 consent_t('a disabled or moved admin, or changed ranges, lapse the consent for good with the reason kept',!in_array(false,$lapsedForGood,true));
 snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');
 consent_t('a fresh consent is valid again',$valid()&&!snmp_discovery_consent_lapse($pdo,1,1,1));

 /* A running scan beside health stops at once when consent is revoked. */
 $scope=['restricted'=>true,'profile_ids'=>[1],'health_profile_ids'=>[],'health_device_ids'=>[]];$clock=new DateTimeImmutable('now',new DateTimeZone('UTC'));
 $claim=snmp_collector_claim($pdo,10,$clock,$settings,$scope);$lease=$claim['lease']??[];
 $material=($claim['status']??'')==='assigned'?snmp_polling_materialize_assignment($pdo,10,str_repeat('B',43),$lease,$settings):[];
 $runId=(int)($material['run_id']??0);
 $revoked=snmp_discovery_consent_revoke($pdo,1,1,1,1);
 $runStatus=$pdo->query("SELECT run_status FROM network_scan_runs WHERE id=$runId")->fetchColumn();
 $leaseOwner=$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE tenant_id=1 AND id=1')->fetchColumn();
 consent_t('revoking cancels the running scan and clears its lease in one step',$runId>0&&$revoked['revoked']===1&&$revoked['runs_cancelled']===1
  &&$revoked['leases_cleared']===1&&$runStatus==='cancelled'&&$leaseOwner===null&&!$valid());
 $renew=snmp_collector_renew($pdo,10,(string)($lease['lease_token']??''),$clock->modify('+30 seconds'),$settings,(int)($lease['generation']??0),$scope);
 consent_t('the stopped scan cannot renew and no new scan is offered',($renew['status']??'')!=='renewed'
  &&(snmp_collector_claim($pdo,10,$clock->modify('+2 hours'),$settings,$scope)['status']??'')==='no_assignment');

 /* Two sessions: a revoke holds its row lock while a claim waits, then commits. The claim must see it. */
 snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');
 $raceClock=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+2 hours');
 $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$raceClock->format('Y-m-d H:i:s')]);
 $child=$root.'/revoker.php';
 file_put_contents($child,'<?php $p=new PDO($argv[1],$argv[2],$argv[3],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$p->beginTransaction();'.
  '$p->exec("UPDATE network_scan_consents SET revoked_at=GREATEST(created_at,UTC_TIMESTAMP()),revoked_by_username=\'system\',revoked_reason=\'revoked\' WHERE tenant_id=1 AND profile_id=1 AND revoked_at IS NULL");'.
  'echo "locked\n";fflush(STDOUT);sleep(3);$p->commit();echo "committed\n";');
 $proc=proc_open([PHP_BINARY,$child,$dsn.';dbname='.$schema,$user,$pass],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 $locked=is_resource($proc)?trim((string)fgets($pipes[1])):'';
 $pdo->exec('SET SESSION innodb_lock_wait_timeout=30');$waitStart=microtime(true);
 $raced=$locked==='locked'?snmp_collector_claim($pdo,10,$raceClock,$settings,$scopeOnly1):['status'=>'child_failed'];$waited=microtime(true)-$waitStart;
 $committed=is_resource($proc)?trim((string)stream_get_contents($pipes[1])):'';if(is_resource($proc))proc_close($proc);
 consent_t('a revoke committed by another session while the claim waits is seen, so no lease is minted after it',
  $locked==='locked'&&$committed==='committed'&&$waited>=1.0&&($raced['status']??'')==='no_assignment'
  &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE tenant_id=1 AND id=1')->fetchColumn()===null);
 $control=snmp_collector_claim($pdo,10,$raceClock,$settings,$scopeOnly1);
 snmp_discovery_consent_record($pdo,1,1,1,1,'ALLOW_NETWORK_SCAN');
 $controlAfter=snmp_collector_claim($pdo,10,$raceClock,$settings,$scopeOnly1);
 consent_t('control: without consent no scan, and with a fresh consent the same claim succeeds',
  ($control['status']??'')==='no_assignment'&&($controlAfter['status']??'')==='assigned');
 if(($controlAfter['status']??'')==='assigned'){$cl=$controlAfter['lease'];snmp_collector_release($pdo,10,(string)$cl['lease_token'],(int)$cl['generation']);}

 /* Revoke never touches health: a health profile (it has a health run) is refused, its lease untouched. */
 $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled,lease_owner_agent_id,lease_token_hash,lease_generation,lease_acquired_at,lease_renewed_at,lease_expires_at)
  VALUES(2,1,1,1,2,'health 145',JSON_ARRAY('192.168.0.145/32'),1,10,'".hash('sha256','health-token')."',4,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 3 MINUTE)");
 $pdo->exec("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status)VALUES(1,2,10,4,'queued')");
 $pdo->exec("INSERT INTO network_scan_consents(tenant_id,client_id,profile_id,ranges_json,ranges_sha256,approved_by_user_id,approved_by_username,confirm_text)
  VALUES(1,1,2,'[\"192.168.0.145/32\"]','".hash('sha256','["192.168.0.145/32"]')."',1,'rpm-admin','LEGACY')");
 $healthLease=static fn():array=>$pdo->query('SELECT lease_owner_agent_id,lease_token_hash,lease_generation,lease_expires_at FROM network_scan_profiles WHERE tenant_id=1 AND id=2')->fetch();
 $beforeHealth=$healthLease();
 consent_t('consent can never be recorded or revoked on a health profile, and its lease stays intact',
  $throws(fn()=>snmp_discovery_consent_record($pdo,1,1,2,1,'ALLOW_NETWORK_SCAN'))&&$throws(fn()=>snmp_discovery_consent_revoke($pdo,1,1,2,1))
  &&!snmp_discovery_consent_lapse($pdo,1,1,2)&&$healthLease()===$beforeHealth
  &&$pdo->query("SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=2")->fetchColumn()==='queued');

 $pdo->exec('DELETE FROM users WHERE id=1');
 $kept=$pdo->query('SELECT approved_by_user_id,approved_by_username FROM network_scan_consents WHERE tenant_id=1 AND revoked_at IS NULL')->fetch();
 consent_t('deleting the granting admin lapses the consent but keeps who granted it',!$valid()&&is_array($kept)&&$kept['approved_by_user_id']===null&&$kept['approved_by_username']==='rpm-admin'
  &&snmp_discovery_consent_lapse($pdo,1,1,1)&&$reason()==='admin_lost');

 $details=$pdo->query("SELECT tenant_id,action,detail FROM audit_log WHERE action LIKE 'snmp_discovery_consent_%'")->fetchAll();
 $clean=$details!==[];foreach($details as$d)if((int)$d['tenant_id']!==1||str_contains((string)$d['detail'],'192.168')||str_contains((string)$d['detail'],'rpm-admin')||str_contains((string)$d['detail'],'priv')||str_contains((string)$d['detail'],'auth'))$clean=false;
 consent_t('audit rows carry the tenant and ids and counts only',$clean&&count(array_filter($details,fn($d)=>$d['action']==='snmp_discovery_consent_revoked'))>=1);
}catch(Throwable$e){fwrite(STDERR,'SNMP discovery consent DB test error: '.$e->getMessage()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
