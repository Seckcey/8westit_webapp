<?php
/**
 * Executed MySQL 8 proof of the network scanning controller steps beside ongoing health, RPM shape:
 * tenant 1, client 1, collector agent 10, health profiles 2 and 3 (devices 1 and 2), discovery
 * profile 1 over 192.168.0.0/24. The cron script's fixed files are replaced by an in-memory config
 * source and admission passed through the same callables, so every step and compensation runs.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP discovery controller DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_disc_ctl';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function ctl_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-disc-ctl-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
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

 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");
 $pdo->exec("INSERT INTO users(id,tenant_id,username,role)VALUES(1,1,'rpm-admin','admin'),(3,1,'rpm-tech','tech'),(2,2,'other-admin','admin')");
 $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(1,1)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(1,1)');
 $pdo->exec("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json,local_ip)VALUES(10,1,1,1,'Microsoft Windows 11','1.26.24',UTC_TIMESTAMP(),'[\"snmp_collector\"]','192.168.0.20')");
 $pdo->prepare("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(7,1,1,'rpm-v3','v3','auth_priv','readonly','sha1','aes128',?,1,1)")
  ->execute([snmp_secret_encrypt('{"auth_secret":"fixture-a","privacy_secret":"fixture-p"}',$master,1,1,'v3',1)]);
 $profile=$pdo->prepare("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,is_enabled)VALUES(?,1,1,1,7,?,JSON_ARRAY(?),'v3_only',?)");
 $collector=$pdo->prepare("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(?,1,?,10,'primary',1,?)");
 $profile->execute([1,'router discovery','192.168.0.0/24',0]);$collector->execute([9,1,0]);
 foreach([[2,3,1,'192.168.0.145'],[3,4,2,'192.168.0.51']]as[$pid,$cid,$did,$ip]){
  $profile->execute([$pid,"exact-$did","$ip/32",1]);$collector->execute([$cid,$pid,1]);
  $pdo->exec("INSERT INTO network_devices(id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,device_status)VALUES($did,1,1,1,$pid,'".str_repeat((string)$did,64)."','provisional_ip','reachable')");
  $pdo->exec("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status)VALUES(1,$pid,10,1,'queued')");
 }
 $contract=static fn(int$p,int$c,int$d,string$ip):array=>['profile_id'=>$p,'collector_id'=>$c,'device_id'=>$d,'ip'=>$ip,
  'credential_id'=>7,'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha1','privacy_protocol'=>'aes128','polling_interval_sec'=>300];
 $admissionBase=snmp_health_pilot_window_sanitize(['kind'=>MP_SNMP_HEALTH_MONITORING_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>1,'agent_id'=>10,
  'duration_hours'=>null,'started_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-86400),'expires_at'=>null,
  'targets'=>[$contract(2,3,1,'192.168.0.145'),$contract(3,4,2,'192.168.0.51')],'admission_id'=>str_repeat('a',32)]);
 if($admissionBase===null)throw new RuntimeException('fixture admission refused');
 $spec=['tenant_id'=>1,'client_id'=>1,'agent_id'=>10,'targets'=>[
  ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145'],['profile_id'=>3,'collector_id'=>4,'device_id'=>2,'ip'=>'192.168.0.51']]];
 $rawBase=['discovery_enabled'=>false,'polling_enabled'=>true,'allow_v2c'=>false,'interfaces_enabled'=>false,'lldp_topology_enabled'=>false,
  'rules_enabled'=>false,'alerts_enabled'=>false,'credential_master_key_b64'=>base64_encode($master)];
 $cfgBase="<?php\nreturn [\n 'network_snmp'=>[\n  'discovery_enabled'=>false,\n  'polling_enabled'=>true,\n  'interfaces_enabled' => false,\n  'lldp_topology_enabled' => false,\n  'allow_v2c'=>false,\n ],\n];\n";
 /* The cron script's fixed files, in memory, behind the same callables; $fail injects one failure. */
 $cfg=$cfgBase;$adm=$admissionBase;$fail='';$permits=0;$failRevert=false;$casLog=[];
 $io=['permitted'=>static function()use(&$fail,&$permits):bool{$permits++;return$fail!=="permit$permits";},
  'write_admission'=>static function(array$state)use(&$adm,&$fail):void{if($fail==='write_admission')throw new RuntimeException('injected');$adm=$state;},
  'write_config'=>static function(bool$from,bool$to,bool$cas)use(&$cfg,&$fail,&$failRevert,&$casLog):void{
   $casLog[]=[$from,$to,$cas];
   if($fail==='write_config'&&$to)throw new RuntimeException('injected');
   if($failRevert&&!$to)throw new RuntimeException('injected revert failure');
   $next=snmp_health_pilot_config_discovery_transition($cfg,$from,$to);if($next===null)throw new RuntimeException('config gate refused');$cfg=$next;},
  'read_config'=>static function()use(&$cfg,&$fail):string{return$fail==='verify'?$cfg.' ':$cfg;},
  'read_admission'=>static function()use(&$adm):?array{return$adm;}];
 $rawNow=static function()use(&$cfg,$rawBase):array{$l=snmp_health_pilot_config_literals($cfg);$raw=$rawBase;$raw['discovery_enabled']=$l['discovery_enabled']['value'];return$raw;};
 $enable=static function(int$profileId=1,int$approver=1,array$ranges=['192.168.0.0/24'],bool$check=false)use($pdo,$spec,&$adm,&$cfg,&$io,$rawNow):array{
  return snmp_discovery_enable($pdo,$spec,$adm,$rawNow(),$cfg,$profileId,$approver,$ranges,$io,$check);};
 $rows=static fn():array=>$pdo->query('SELECT (SELECT is_enabled FROM network_scan_profiles WHERE id=1) p,(SELECT is_enabled FROM network_collectors WHERE id=9) c')->fetch();
 $validConsent=static fn():bool=>snmp_discovery_consent_valid($pdo,1,1,1);
 $quiet=static fn():bool=>$cfg===$cfgBase&&$adm===$admissionBase&&$rows()==['p'=>0,'c'=>0]&&!$validConsent();

 /* --check: every precondition, what would change, and nothing changed. */
 $check=$enable(1,1,['192.168.0.0/24'],true);
 ctl_t('--check passes every precondition, lists what would change, and changes nothing',
  $check['ok']===true&&$check['check_only']===true&&$check['changed']===false&&!in_array(false,$check['checks'],true)
  &&isset($check['would_change']['config'],$check['would_change']['admission'],$check['would_change']['consent'],$check['would_change']['rows'])
  &&$quiet()&&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_consents')->fetchColumn()===0);

 /* Refusals: each names the failing precondition and changes nothing. */
 $refused=static function(string$key,callable$run)use($quiet):bool{$r=$run();return($r['ok']??true)===false&&($r['changed']??true)===false&&($r['checks'][$key]??true)===false&&$quiet();};
 $refusals=[
  'approver_active_admin (tech)'=>$refused('approver_active_admin',fn()=>$enable(1,3)),
  'approver_active_admin (other tenant)'=>$refused('approver_active_admin',fn()=>$enable(1,2)),
  'ranges_match_profile'=>$refused('ranges_match_profile',fn()=>$enable(1,1,['192.168.0.0/23'])),
  'profile_not_health'=>$refused('profile_not_health',fn()=>$enable(2,1,['192.168.0.145/32'])),
  'profile_in_scope'=>$refused('profile_in_scope',fn()=>$enable(99)),
 ];
 $pdo->exec("UPDATE agents SET agent_version='1.21.0' WHERE id=10");$refusals['collector_build_1_26_24']=$refused('collector_build_1_26_24',fn()=>$enable());
 $pdo->exec("UPDATE agents SET agent_version='1.26.24',local_ip='10.9.9.9' WHERE id=10");$refusals['ranges_on_collector_network']=$refused('ranges_on_collector_network',fn()=>$enable());
 $pdo->exec("UPDATE agents SET local_ip='192.168.0.20' WHERE id=10");
 $pdo->exec("UPDATE network_scan_profiles SET protocol_policy='v3_preferred' WHERE id=1");$refusals['credential_v3_authpriv_v3_only']=$refused('credential_v3_authpriv_v3_only',fn()=>$enable());
 $pdo->exec("UPDATE network_scan_profiles SET protocol_policy='v3_only' WHERE id=1");
 $v2c=snmp_discovery_enable($pdo,$spec,$adm,array_replace($rawNow(),['allow_v2c'=>true]),$cfg,1,1,['192.168.0.0/24'],$io,true);
 $refusals['v2c_off']=$v2c['ok']===false&&$v2c['checks']['v2c_off']===false&&$quiet();
 $noAdmission=snmp_discovery_enable($pdo,$spec,null,$rawNow(),$cfg,1,1,['192.168.0.0/24'],$io,true);
 $refusals['admission_scope']=$noAdmission['ok']===false&&$noAdmission['checks']['admission_scope']===false&&$noAdmission['checks']['health_admitted_now']===false;
 $bad=array_filter($refusals,fn($ok)=>$ok!==true);
 ctl_t('each failed precondition is named and nothing changes: '.implode(',',array_keys($refusals)),$bad===[]);
 if($bad!==[])echo'  failing: '.implode(',',array_keys($bad))."\n";

 /* Compensation: a failure at every step after the first write puts every step back. */
 $compensated=[];
 foreach(['permit2','write_admission','permit3','write_config','verify']as$point){
  $fail=$point;$permits=0;$threw=false;
  try{$enable();}catch(Throwable$e){$threw=true;}
  $fail='';$compensated[$point]=$threw&&$quiet();
 }
 ctl_t('a failure at any step puts config, admission, rows and consent back',!in_array(false,$compensated,true));
 if(in_array(false,$compensated,true))echo'  not compensated: '.implode(',',array_keys(array_filter($compensated,fn($ok)=>!$ok)))."\n";

 /* Double failure: verification fails after the literal went on, and the revert fails too. The
    opt-in must stay (literal on without it would stop health); consent and rows still stop scans. */
 $fail='verify';$failRevert=true;$permits=0;$double=null;
 try{$enable();}catch(SnmpDiscoveryStepFailed$e){$double=$e->compensation;}
 $fail='';$failRevert=false;
 ctl_t('a failed revert keeps the opt-in so health keeps running, stops scans, and is reported',
  $double===['config'=>'NOT_REVERTED','consent'=>'revoked','rows'=>'disabled','admission'=>'KEPT_WITH_OPT_IN_RUN_DISABLE_DISCOVERY','complete'=>'no']
  &&($adm[MP_SNMP_DISCOVERY_OPT_IN]??null)===[1]&&snmp_health_pilot_config_literals($cfg)['discovery_enabled']['value']===true
  &&snmp_health_pilot_runtime_preflight($rawNow(),true,true,$adm)['ok']&&!$validConsent()&&$rows()==['p'=>0,'c'=>0]);
 $recovered=snmp_discovery_disable($pdo,$spec,$adm,$cfg,[],$io);
 ctl_t('disable-discovery then recovers to the clean state',$recovered['ok']===true&&$quiet());

 /* Happy path; the step's own config write compares against the locked snapshot, undoing does not. */
 $permits=0;$casLog=[];$on=$enable();
 ctl_t('the forward config write asks for the locked-snapshot check',$casLog===[[false,true,true]]);
 ctl_t('enable-discovery records consent, opts profile 1 in, enables its rows and turns only the literal on',
  $on['ok']===true&&$on['changed']===true&&$validConsent()&&($adm[MP_SNMP_DISCOVERY_OPT_IN]??null)===[1]
  &&snmp_health_admission_core($adm)===snmp_health_admission_core($admissionBase)
  &&$cfg===str_replace("'discovery_enabled'=>false","'discovery_enabled'=>true",$cfgBase)&&$rows()==['p'=>1,'c'=>1]
  &&snmp_health_pilot_runtime_preflight($rawNow(),true,true,$adm)['ok']
  &&(int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE tenant_id=1 AND action='snmp_discovery_enabled'")->fetchColumn()===1);
 $again=$enable(1,1,['192.168.0.0/24'],true);
 ctl_t('enable refuses while discovery is already on',$again['ok']===false&&$again['checks']['not_already_on']===false&&$again['checks']['config_editable']===false);

 /* Stop: the discovery literal goes off (Stop's config step) and the profile is quieted; consent stays. */
 $pdo->exec("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at)VALUES(1,1,10,'running',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
 $stopCfg=snmp_health_pilot_config_discovery_transition(str_replace("'polling_enabled'=>true","'polling_enabled'=>false",$cfg),true,false);
 $stopped=snmp_discovery_stop_cleanup($pdo,1,1,$adm[MP_SNMP_DISCOVERY_OPT_IN],$adm);
 ctl_t('Stop leaves discovery off and the consent intact: rows quieted and the running scan cancelled',
  is_string($stopCfg)&&snmp_health_pilot_config_literals($stopCfg)['discovery_enabled']['value']===false
  &&$stopped['profiles']===1&&$stopped['runs_cancelled']===1&&$rows()==['p'=>0,'c'=>0]&&$validConsent()
  &&$pdo->query('SELECT revoked_at FROM network_scan_consents WHERE tenant_id=1 AND profile_id=1 ORDER BY id DESC LIMIT 1')->fetchColumn()===null
  &&$pdo->query("SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=2")->fetchColumn()==='queued');
 $pdo->exec('UPDATE network_scan_profiles SET is_enabled=1 WHERE id=1');$pdo->exec('UPDATE network_collectors SET is_enabled=1 WHERE id=9');

 /* disable-discovery: off, consent revoked, rows quieted, opt-in removed; twice and in any state. */
 $casLog=[];$off=snmp_discovery_disable($pdo,$spec,$adm,$cfg,[],$io);
 ctl_t('disable\'s own config write asks for the locked-snapshot check',$casLog===[[true,false,true]]);
 $first=$off['ok']===true&&$off['checks']['config_was_on']===true&&$off['checks']['opt_in_removed']===true&&$off['stopped']['revoked']===1
  &&$cfg===$cfgBase&&$adm===$admissionBase&&$rows()==['p'=>0,'c'=>0]&&!$validConsent();
 $off2=snmp_discovery_disable($pdo,$spec,$adm,$cfg,[],$io);
 $off3=snmp_discovery_disable($pdo,$spec,null,$cfg,[1],$io);
 ctl_t('disable-discovery closes everything, and is safe to run twice and without an admission',
  $first&&$off2['ok']===true&&$off2['checks']['config_was_on']===false&&$off2['stopped']['revoked']===0
  &&$off3['ok']===true&&$off3['profile_ids']===[1]&&$cfg===$cfgBase&&$adm===$admissionBase&&$rows()==['p'=>0,'c'=>0]);
 $healthNamed=snmp_discovery_disable($pdo,$spec,$adm,$cfg,[2],$io);
 ctl_t('disable never touches a health profile, even when named',$healthNamed['stopped']['skipped_health_profiles']===[2]
  &&$pdo->query('SELECT is_enabled FROM network_scan_profiles WHERE id=2')->fetchColumn()==1
  &&$pdo->query("SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND profile_id=2")->fetchColumn()==='queued');
 $audit=$pdo->query("SELECT detail FROM audit_log WHERE action LIKE 'snmp_discovery_%'")->fetchAll(PDO::FETCH_COLUMN);
 $clean=$audit!==[];foreach($audit as$d)foreach(['192.168','rpm-admin','readonly','fixture']as$secret)if(str_contains((string)$d,$secret))$clean=false;
 ctl_t('controller audit rows hold ids and counts only',$clean);
}catch(Throwable$e){fwrite(STDERR,'SNMP discovery controller DB test error: '.get_class($e).': '.$e->getMessage().' @'.basename($e->getFile()).':'.$e->getLine()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
