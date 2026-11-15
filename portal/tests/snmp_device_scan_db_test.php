<?php
/**
 * Executed MySQL 8 proof of the admin Device scan flow (lib/snmp_device_scan.php): which computers
 * can scan, the prefilled private /24, typed consent for the exact range, one-transaction turn on
 * and off, a new authPriv login through the encrypted store, the status reasons in plain words,
 * tenant and client scoping, and that the result is what the collector claim actually scans.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"SNMP Device scan DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_device_scan';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function ds_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function ds_domain(callable$fn,string$needle=''):bool{try{$fn();return false;}catch(DomainException$e){return$needle===''||str_contains($e->getMessage(),$needle);}catch(Throwable$e){return false;}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-device-scan-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;$rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);};register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
try{
 $opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
 $admin=new PDO($dsn,$user,$pass,$opts);$admin->exec("DROP DATABASE IF EXISTS $quoted");$admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
 $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$opts);$pdo->exec("SET time_zone = '+00:00'");
 $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,username VARCHAR(64) NOT NULL DEFAULT '',role ENUM('admin','tech') NOT NULL DEFAULT 'admin',is_active TINYINT(1) NOT NULL DEFAULT 1,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE audit_log(id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,tenant_id INT UNSIGNED NULL,user_id INT UNSIGNED NULL,agent_id INT UNSIGNED NULL,action VARCHAR(64) NOT NULL,detail VARCHAR(512) NOT NULL DEFAULT '',ip VARCHAR(45) NOT NULL DEFAULT '',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,name VARCHAR(128) NOT NULL DEFAULT '',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,name VARCHAR(128) NOT NULL DEFAULT '',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,hostname VARCHAR(128) NOT NULL DEFAULT '',display_name VARCHAR(128) NOT NULL DEFAULT '',os_name VARCHAR(128) NOT NULL DEFAULT '',agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,local_ip VARCHAR(45) NOT NULL DEFAULT '',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 require_once __DIR__.'/sql_file.php';
 foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-13_phase7_3_snmp_client_secrets.sql','2026-08-14_phase7_3_snmp_health_monitoring.sql','2026-11-15_snmp_discovery_consents.sql']as$file)
  mp_test_execute_sql_file($pdo,mp_test_migration($file));
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_network_alerts.php',
  'snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_client_secrets.php','snmp_discovery_consent.php','snmp_device_scan.php']as$file)
  if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);
 $settings=['discovery_enabled'=>true,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 define('MP_SNMP_CLIENT_SECRETS_TEST_MODE',true);
 require_once $root.'/portal/lib/snmp_device_scan.php';

 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");
 $pdo->exec("INSERT INTO users(id,tenant_id,username,role)VALUES(1,1,'admin-one','admin'),(3,1,'tech-one','tech'),(2,2,'admin-two','admin')");
 $pdo->exec("INSERT INTO clients(id,tenant_id,name)VALUES(11,1,'One'),(12,1,'Other'),(21,2,'Two')");
 $pdo->exec("INSERT INTO sites(id,client_id,name)VALUES(111,11,'One Site'),(121,12,'Other Site'),(211,21,'Two Site')");
 $ins=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,hostname,os_name,agent_version,last_seen_at,capabilities_json,local_ip)VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP()-INTERVAL ? SECOND,?,?)");
 $cap='["snmp_collector"]';
 foreach([[10,1,11,111,'FRONT-DESK','Microsoft Windows 11','1.26.24',10,$cap,'192.168.0.5'],
  [11,1,11,111,'OLD-PC','Microsoft Windows 10','1.21.0',10,$cap,'192.168.0.6'],
  [12,1,11,111,'ASLEEP','Microsoft Windows 11','1.26.24',3600,$cap,'192.168.0.7'],
  [13,1,11,111,'MAC-MINI','macOS 14','1.26.24',10,'[]','192.168.0.8'],
  [14,1,11,111,'PUBLIC-PC','Microsoft Windows 11','1.26.24',10,$cap,'8.8.4.4'],
  [20,1,12,121,'OTHER-PC','Microsoft Windows 11','1.26.24',10,$cap,'10.0.0.20'],
  [30,2,21,211,'TENANT2-PC','Microsoft Windows 11','1.26.24',10,$cap,'192.168.0.9']]as$a)$ins->execute($a);
 $credential=static function(int$tenant,int$client,string$label,string$level)use($pdo,$master):int{
  $pdo->prepare("INSERT INTO network_credentials(tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(?,?,?,'v3',?,'readonly','sha256',?,?,1,1)")
   ->execute([$tenant,$client,$label,$level,$level==='auth_priv'?'aes128':'none',snmp_secret_encrypt($level==='auth_priv'?'{"auth_secret":"fixture-a1","privacy_secret":"fixture-p1"}':'{"auth_secret":"fixture-a1"}',$master,$tenant,$client,'v3',1)]);
  return(int)$pdo->lastInsertId();};
 tenant_bind(1);
 $strong=$credential(1,11,'core','auth_priv');$weak=$credential(1,11,'weak','auth_no_priv');$otherClient=$credential(1,12,'other','auth_priv');$tenant2=$credential(2,21,'two','auth_priv');


 /* 1. Ranges and the prefilled /24. */
 ds_t('the prefill is the private /24 around the computer\'s address, and nothing for a public address',
  device_scan_suggest_range('192.168.0.5')==='192.168.0.0/24'&&device_scan_suggest_range('10.20.30.40')==='10.20.30.0/24'
  &&device_scan_suggest_range('172.16.5.1')==='172.16.5.0/24'&&device_scan_suggest_range('8.8.4.4')===null
  &&device_scan_suggest_range('169.254.1.1')===null&&device_scan_suggest_range('not-an-ip')===null);
 ds_t('a range is one private IPv4 range of /22 or smaller',
  device_scan_range_parse(' 192.168.0.0/24 ')==='192.168.0.0/24'&&device_scan_range_parse('192.168.0.0/22')==='192.168.0.0/22'
  &&device_scan_range_parse('192.168.0.0/21')===null&&device_scan_range_parse('8.8.8.0/24')===null
  &&device_scan_range_parse('192.168.0.0/24,10.0.0.0/24')===null&&device_scan_range_parse(['192.168.0.0/24'])===null);

 /* 2. Which computers can scan, in plain words. */
 $computers=[];foreach(device_scan_computers($pdo,1,11)as$c)$computers[$c['id']]=$c;
 ds_t('only this client\'s online, Windows, 1.26.24+ computers on a private network can scan, and each other one says why',
  array_keys($computers)===[12,10,13,11,14]&&$computers[10]['eligible']&&$computers[10]['suggested_range']==='192.168.0.0/24'
  &&!$computers[11]['eligible']&&str_contains($computers[11]['reason'],'1.26.24')
  &&!$computers[12]['eligible']&&$computers[12]['reason']==='This computer is offline.'
  &&!$computers[13]['eligible']&&$computers[13]['reason']==='Only Windows computers can scan.'
  &&!$computers[14]['eligible']&&$computers[14]['reason']==='This computer is not on a private network.');
 ds_t('only active authPriv logins of this client are offered',device_scan_credentials($pdo,1,11)===[['id'=>$strong,'label'=>'core']]);

 /* 3. Refusals change nothing. */
 $good=['agent_id'=>'10','range'=>'192.168.0.0/24','confirm'=>'SCAN 192.168.0.0/24','credential_id'=>(string)$strong];
 $nothing=static fn():bool=>(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles')->fetchColumn()===0
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_consents')->fetchColumn()===0;
 $refusals=[
  'confirm text'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['confirm'=>'SCAN 192.168.0.0/23'])),'type SCAN 192.168.0.0/24 exactly'),
  'confirm missing'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['confirm'=>'']))),
  'wide range'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['range'=>'192.168.0.0/21','confirm'=>'SCAN 192.168.0.0/21'])),'/22 or smaller'),
  'public range'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['range'=>'8.8.8.0/24','confirm'=>'SCAN 8.8.8.0/24']))),
  'off the computer\'s network'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['range'=>'10.9.9.0/24','confirm'=>'SCAN 10.9.9.0/24'])),'own address'),
  'old computer'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['agent_id'=>'11'])),'1.26.24'),
  'another client\'s computer'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['agent_id'=>'20'])),'this client'),
  'another tenant\'s computer'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['agent_id'=>'30'])),'this client'),
  'authNoPriv login'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['credential_id'=>(string)$weak])),'authPriv'),
  'another client\'s login'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['credential_id'=>(string)$otherClient])),'authPriv'),
  'another tenant\'s login'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['credential_id'=>(string)$tenant2])),'authPriv'),
  'no login chosen'=>ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['credential_id'=>'']))),
 ];
 $techRefused=false;try{device_scan_turn_on($pdo,1,11,3,$good);}catch(Throwable$e){$techRefused=true;}
 $refusals['a technician cannot give permission']=$techRefused;
 $bad=array_keys(array_filter($refusals,static fn(bool$ok):bool=>!$ok));
 ds_t('every refusal is named in plain words and changes nothing: '.implode(', ',array_keys($refusals)),$bad===[]&&$nothing());
 if($bad!==[])echo'  failing: '.implode(', ',$bad)."\n";

 /* 3b. An existing "Device scan" profile that health uses is refused and never overwritten: first as an
       admitted health target with no history yet, then with health history. */
 $pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,is_enabled)
  VALUES(1,12,NULL,?,'Device scan',JSON_ARRAY('10.0.0.5/32'),'v3_only',1)")->execute([$otherClient]);$healthNamed=(int)$pdo->lastInsertId();
 $otherGood=['agent_id'=>'20','range'=>'10.0.0.0/24','confirm'=>'SCAN 10.0.0.0/24','credential_id'=>(string)$otherClient];
 $targetRefused=ds_domain(fn()=>device_scan_turn_on($pdo,1,12,1,$otherGood,null,[$healthNamed]),'health checks');
 $pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,targets_attempted,targets_reachable,scheduled_at,started_at,finished_at)
  VALUES(1,?,20,1,'completed',1,1,UTC_TIMESTAMP()-INTERVAL 10 MINUTE,UTC_TIMESTAMP()-INTERVAL 10 MINUTE,UTC_TIMESTAMP()-INTERVAL 9 MINUTE)")->execute([$healthNamed]);
 $historyRefused=ds_domain(fn()=>device_scan_turn_on($pdo,1,12,1,$otherGood,null,[]),'health checks');
 $untouched=$pdo->query('SELECT cidrs_json,is_enabled FROM network_scan_profiles WHERE id='.$healthNamed)->fetch();
 ds_t('a Device scan profile that is an admitted health target, or has health history, is refused and left exactly as it was',
  $targetRefused&&$historyRefused&&json_decode((string)$untouched['cidrs_json'],true)===['10.0.0.5/32']&&(int)$untouched['is_enabled']===1
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_consents WHERE client_id=12')->fetchColumn()===0
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_collectors WHERE profile_id='.$healthNamed)->fetchColumn()===0);

 /* 3c. A computer name with markup is escaped in the form. */
 $pdo->exec("UPDATE agents SET display_name='<img src=x onerror=alert(1)>&\"' WHERE id=14");
 $marked=null;foreach(device_scan_computers($pdo,1,11)as$c)if($c['id']===14)$marked=$c;
 $option=$marked===null?'':device_scan_computer_option($marked,true);
 ds_t('a computer name with markup is escaped in its option, never raw HTML',
  $marked!==null&&$marked['name']==='<img src=x onerror=alert(1)>&"'&&!str_contains($option,'<img')
  &&str_contains($option,'&lt;img src=x onerror=alert(1)&gt;&amp;&quot;')&&str_starts_with($option,'<option value="14" selected disabled>'));
 $pdo->exec("UPDATE agents SET display_name='' WHERE id=14");

 /* 4. Turn on: profile, collector, consent and audit in one go; the claim then scans exactly this. */
 $on=device_scan_turn_on($pdo,1,11,1,$good);
 $profile=$pdo->query("SELECT id,name,cidrs_json,credential_id,protocol_policy,max_hosts,is_enabled,site_id FROM network_scan_profiles WHERE tenant_id=1 AND client_id=11")->fetch();
 $collectors=$pdo->query('SELECT agent_id,collector_role,is_enabled FROM network_collectors WHERE tenant_id=1 ORDER BY id')->fetchAll();
 $consent=$pdo->query('SELECT approved_by_user_id,confirm_text,JSON_UNQUOTE(JSON_EXTRACT(ranges_json,\'$[0]\')) r FROM network_scan_consents WHERE revoked_at IS NULL')->fetch();
 ds_t('turning on writes one Device scan profile for the exact range and login, the chosen computer as its collector, and the admin\'s typed consent',
  $on['profile_id']===(int)$profile['id']&&$profile['name']==='Device scan'&&json_decode($profile['cidrs_json'],true)===['192.168.0.0/24']
  &&(int)$profile['credential_id']===$strong&&$profile['protocol_policy']==='v3_only'&&(int)$profile['max_hosts']===256&&(int)$profile['is_enabled']===1
  &&$profile['site_id']===null&&$collectors==[['agent_id'=>10,'collector_role'=>'primary','is_enabled'=>1]]
  &&(int)$consent['approved_by_user_id']===1&&$consent['confirm_text']==='SCAN 192.168.0.0/24'&&$consent['r']==='192.168.0.0/24'
  &&snmp_discovery_consent_valid($pdo,1,11,(int)$profile['id'])&&$on['credential_created']===false);
 $claim=snmp_collector_claim($pdo,10,null,$settings,snmp_discovery_scope_consented([],[]));
 ds_t('the collector claim then scans exactly this range from this computer, with the gentle limits',
  ($claim['status']??'')==='assigned'&&(int)$claim['lease']['profile_id']===(int)$profile['id']&&$claim['lease']['cidrs']===['192.168.0.0/24']
  &&($claim['lease']['limits']['max_concurrency']??0)===8);
 snmp_collector_release($pdo,10,(string)$claim['lease']['lease_token'],(int)$claim['lease']['generation']);

 /* 5. Status in plain words. */
 $status=device_scan_status($pdo,1,11,$settings);
 ds_t('status shows on, the range, the computer, no scan yet and no devices',
  $status['state']==='on'&&$status['range']==='192.168.0.0/24'&&$status['computer']==='FRONT-DESK'&&$status['last_scan']===null
  &&$status['devices_found']===0&&$status['reasons']===[]);
 $offServer=device_scan_status($pdo,1,11,array_replace($settings,['discovery_enabled'=>false]));
 ds_t('with scanning off on the server the status says so',$offServer['state']==='on'&&count($offServer['reasons'])===1
  &&str_contains($offServer['reasons'][0],'turned off on this server'));
 $pdo->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE id=10');$offline=device_scan_status($pdo,1,11,$settings);
 $pdo->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id=10');
 $pdo->exec("UPDATE agents SET local_ip='10.1.1.1' WHERE id=10");$moved=device_scan_status($pdo,1,11,$settings);
 $pdo->exec("UPDATE agents SET local_ip='192.168.0.5' WHERE id=10");
 $pdo->prepare("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at,finished_at,hosts_attempted,hosts_reachable,devices_identified)
  VALUES(1,?,10,'completed',UTC_TIMESTAMP()-INTERVAL 5 MINUTE,UTC_TIMESTAMP()-INTERVAL 5 MINUTE,UTC_TIMESTAMP()-INTERVAL 4 MINUTE,254,3,3)")->execute([(int)$profile['id']]);
 $recent=device_scan_status($pdo,1,11,$settings);
 ds_t('status names an offline computer, a moved address and the hourly wait, and shows the last scan',
  in_array('This computer is offline.',$offline['reasons'],true)
  &&count(array_filter($moved['reasons'],static fn(string$r):bool=>str_contains($r,'is no longer shown to be this client\'s network')
   &&str_contains($r,'(10.1.1.1)')))===1
  &&$recent['last_scan']!==null&&$recent['last_scan']['status']==='completed'&&$recent['last_scan']['devices_identified']===3
  &&count(array_filter($recent['reasons'],static fn(string$r):bool=>str_contains($r,'less than an hour')))===1);
 $pdo->exec('DELETE FROM network_scan_runs');
 $pdo->exec("UPDATE users SET role='tech' WHERE id=1");$lapsed=device_scan_status($pdo,1,11,$settings);$pdo->exec("UPDATE users SET role='admin' WHERE id=1");
 ds_t('when the approving admin is no longer an admin, the scan pauses and asks for permission again',
  $lapsed['state']==='needs_consent'&&str_contains($lapsed['reasons'][0],'no longer an active admin'));
 $consentAgain=device_scan_turn_on($pdo,1,11,1,$good);
 ds_t('turning on again records a fresh consent that replaces the old one',$consentAgain['profile_id']===$on['profile_id']
  &&$consentAgain['consent_id']>$on['consent_id']&&device_scan_status($pdo,1,11,$settings)['state']==='on');

 $fixturePass='fixture-'.bin2hex(random_bytes(6));
 /* 6. A new authPriv login through the encrypted store, in the same transaction. */
 $newLogin=device_scan_turn_on($pdo,1,11,1,array_replace($good,['credential_id'=>'new','label'=>'switches','username'=>'scanuser',
  'auth_protocol'=>'sha256','password'=>$fixturePass,'password_confirm'=>$fixturePass]));
 $row=$pdo->query('SELECT security_level,privacy_protocol,secret_enc FROM network_credentials WHERE id='.(int)$newLogin['credential_id'])->fetch();
 ds_t('a new login is saved as authPriv, encrypted, and used by the scan',
  $newLogin['credential_created']===true&&$row['security_level']==='auth_priv'&&$row['privacy_protocol']==='aes128'
  &&!str_contains((string)$row['secret_enc'],$fixturePass)
  &&(int)$pdo->query('SELECT credential_id FROM network_scan_profiles WHERE id='.(int)$on['profile_id'])->fetchColumn()===$newLogin['credential_id']);
 $before=(int)$pdo->query('SELECT COUNT(*) FROM network_credentials')->fetchColumn();
 $mismatch=ds_domain(fn()=>device_scan_turn_on($pdo,1,11,1,array_replace($good,['credential_id'=>'new','label'=>'bad','username'=>'u',
  'password'=>$fixturePass,'password_confirm'=>strrev($fixturePass)])),'passwords');
 ds_t('a new login with mismatched passwords saves nothing at all',$mismatch&&(int)$pdo->query('SELECT COUNT(*) FROM network_credentials')->fetchColumn()===$before);

 /* 7. Turn off: consent revoked, scans stopped, rows disabled; turning off again is harmless. */
 $claim2=snmp_collector_claim($pdo,10,null,$settings,snmp_discovery_scope_consented([],[]));
 $off=device_scan_turn_off($pdo,1,11,1);$again=device_scan_turn_off($pdo,1,11,1);
 ds_t('turning off revokes the consent, clears the running scan\'s lease and disables the rows; a second time changes nothing',
  ($claim2['status']??'')==='assigned'&&$off['changed']===true&&$off['revoked']===1&&$again['changed']===false
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_consents WHERE revoked_at IS NULL')->fetchColumn()===0
  &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id='.(int)$on['profile_id'])->fetchColumn()===null
  &&(int)$pdo->query('SELECT is_enabled FROM network_scan_profiles WHERE id='.(int)$on['profile_id'])->fetchColumn()===0
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_collectors WHERE is_enabled=1')->fetchColumn()===0
  &&device_scan_status($pdo,1,11,$settings)['state']==='off'
  &&(snmp_collector_claim($pdo,10,null,$settings,snmp_discovery_scope_consented([],[]))['status']??'')==='no_assignment');

 /* 8. Tenant isolation: tenant 2 sees nothing of tenant 1, and cannot turn tenant 1's client on. */

 $t2Profile=device_scan_profile($pdo,2,11);$t2Computers=device_scan_computers($pdo,2,11);
 $t2Refused=ds_domain(fn()=>device_scan_turn_on($pdo,2,11,2,$good));
 ds_t('another tenant sees no profile or computers of this client and cannot turn it on',$t2Profile===null&&$t2Computers===[]&&$t2Refused);


 /* 9. Audit rows: ids and counts only. */
 $details=$pdo->query("SELECT action,detail FROM audit_log ORDER BY id")->fetchAll();
 $leaky=array_filter($details,static fn(array$r):bool=>preg_match('/\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}|'.preg_quote($fixturePass,'/').'|scanuser|readonly|SCAN |FRONT-DESK/',(string)$r['detail'])===1);
 $actions=array_column($details,'action');
 ds_t('audit rows carry ids and counts only: no address, range, username, password or computer name',
  $leaky===[]&&in_array('snmp_device_scan_turned_on',$actions,true)&&in_array('snmp_device_scan_turned_off',$actions,true));
}catch(Throwable$e){$fails++;echo'FAIL fixture: '.get_class($e).': '.$e->getMessage().' @'.basename($e->getFile()).':'.$e->getLine()."\n";}
finally{if(isset($admin)&&isset($quoted)){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}}}
echo($fails===0?"ALL $passes CHECKS PASSED":"CHECKS FAILED")."; FAIL=$fails\n";exit($fails===0?0:1);
