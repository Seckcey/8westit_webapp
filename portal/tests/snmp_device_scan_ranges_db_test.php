<?php
/**
 * Executed MySQL 8 proof of Device scan for more VLANs: one scan profile per network, each network
 * admitted only by something that shows it is the client's (its computer's own network, the client's
 * own fresh UniFi site, another of its computers, or typed ROUTED near the computer), one typed
 * permission for the exact list, the 10-minute gap between scans, claim AND renewal failing closed
 * (stale or moved UniFi, another client's overlapping range), no overlap within a client, the
 * per-client caps, never cutting the permission short, audit rows with ids, counts and the rule,
 * turn off and quieting every range, and health devices untouched by a scan of a routed network.
 *
 * Shape: tenant 1. Client 11 has collector agent 10 on 192.168.0.5, a laptop (agent 15) on
 * 192.168.5.20, and three computers that must not count (archived, reclaimed, not seen for 8 days).
 * Its UniFi connection (site S1) lists 192.168.0.0/24, 192.168.4.0/24, a turned-off guest network and
 * 10.0.0.0/16; a second connection (site S2, where the computer is not) lists 172.16.10.0/24. Client
 * 12 has collector agent 20 on 192.168.9.5. Tenant 2's UniFi lists 192.168.3.0/24 and is never used.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){fwrite(STDERR,"Device scan ranges DB test requires explicit throwaway DB environment\n");exit(2);}
$schema=$base.'_snmp_device_ranges';if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64)exit(2);$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;function dr_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function dr_domain(callable$fn,string$needle=''):bool{try{$fn();return false;}catch(DomainException$e){return$needle===''||str_contains($e->getMessage(),$needle);}catch(Throwable$e){return false;}}
$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-device-ranges-';if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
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
 $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,reclaimed_at DATETIME NULL,hostname VARCHAR(128) NOT NULL DEFAULT '',display_name VARCHAR(128) NOT NULL DEFAULT '',os_name VARCHAR(128) NOT NULL DEFAULT '',agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,local_ip VARCHAR(45) NOT NULL DEFAULT '',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
 require_once __DIR__.'/sql_file.php';
 foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-13_phase7_3_snmp_client_secrets.sql','2026-08-14_phase7_3_snmp_health_monitoring.sql',
  '2026-11-15_snmp_discovery_consents.sql','2026-09-25_unifi_network.sql']as$file)mp_test_execute_sql_file($pdo,mp_test_migration($file));
 if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');$portal=dirname(__DIR__);
 foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_network_alerts.php',
  'snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_client_secrets.php','snmp_discovery_consent.php','snmp_device_scan.php','unifi_network.php']as$file)
  if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("copy failed: $file");
 $master=str_repeat('M',32);
 $settings=['discovery_enabled'=>true,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180,'credential_master_key_b64'=>base64_encode($master)];
 $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],'network_snmp'=>$settings];
 if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)throw new RuntimeException('fixture config failed');
 define('MP_SNMP_CLIENT_SECRETS_TEST_MODE',true);
 require_once $root.'/portal/lib/snmp_device_scan.php';

 /* A fixed mid-day UTC clock for every check, so "today", "the last hour" and "24 hours" are exact. */
 $clock=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->setTime(12,0,0);
 $at=static fn(int$sec):string=>$clock->modify(($sec>=0?'+':'').$sec.' seconds')->format('Y-m-d H:i:s');
 $when=static fn(int$sec):DateTimeImmutable=>$clock->modify(($sec>=0?'+':'').$sec.' seconds');
 $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");
 $pdo->exec("INSERT INTO users(id,tenant_id,username,role)VALUES(1,1,'admin-one','admin'),(3,1,'tech-one','tech'),(2,2,'admin-two','admin')");
 $pdo->exec("INSERT INTO clients(id,tenant_id,name)VALUES(11,1,'One'),(12,1,'Other'),(21,2,'Two')");
 $pdo->exec("INSERT INTO sites(id,client_id,name)VALUES(111,11,'One Site'),(121,12,'Other Site'),(211,21,'Two Site')");
 $agent=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,is_archived,reclaimed_at,hostname,os_name,agent_version,last_seen_at,capabilities_json,local_ip)VALUES(?,?,?,?,?,?,?,?,'1.26.24',?,'[\"snmp_collector\"]',?)");
 foreach([[10,1,11,111,0,null,'FRONT-DESK','Microsoft Windows 11',$at(0),'192.168.0.5'],[15,1,11,111,0,null,'LAPTOP','Microsoft Windows 11',$at(-86400),'192.168.5.20'],
  [16,1,11,111,1,null,'OLD-ARCHIVED','Microsoft Windows 11',$at(0),'192.168.6.20'],[17,1,11,111,0,$at(-3600),'RECLAIMED','Microsoft Windows 11',$at(0),'192.168.7.20'],
  [18,1,11,111,0,null,'AWAY','Microsoft Windows 11',$at(-8*86400),'192.168.8.20'],[20,1,12,121,0,null,'OTHER-PC','Microsoft Windows 11',$at(0),'192.168.9.5'],
  [30,2,21,211,0,null,'TENANT2-PC','Microsoft Windows 11',$at(0),'192.168.0.9']]as$a)$agent->execute($a);
 $seen=static fn(int$sec)=>$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id IN (10,20,30)')->execute([$at($sec)]);
 $credential=static function(int$tenant,int$client,string$label)use($pdo,$master):int{
  $pdo->prepare("INSERT INTO network_credentials(tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)VALUES(?,?,?,'v3','auth_priv','readonly','sha256','aes128',?,1,1)")
   ->execute([$tenant,$client,$label,snmp_secret_encrypt('{"auth_secret":"fixture-a1","privacy_secret":"fixture-p1"}',$master,$tenant,$client,'v3',1)]);
  return(int)$pdo->lastInsertId();};
 tenant_bind(1);
 $cred11=$credential(1,11,'core');$cred12=$credential(1,12,'other');
 $s1='5a000000-0000-4000-8000-000000000001';$s2='5a000000-0000-4000-8000-000000000002';$s3='5a000000-0000-4000-8000-000000000003';
 $block=static fn(string$site,string$observed,array$nets):string=>json_encode(['version'=>2,'devices'=>[],'clients'=>[],
  'uplinks'=>['status'=>'ok','observed_at'=>null,'refresh_failure'=>''],'networks'=>['status'=>'ok','observed_at'=>$observed,'refresh_failure'=>'','site_id'=>$site,
  'list'=>array_map(static fn(array$n):array=>['id'=>$n[0],'name'=>$n[1],'vlan_id'=>$n[2],'management'=>$n[3]===''?'UNMANAGED':'GATEWAY','enabled'=>$n[4],'cidr'=>$n[3]],$nets)]],JSON_UNESCAPED_SLASHES);
 $s1Nets=[['5b000000-0000-4000-8000-000000000001','Default',1,'192.168.0.0/24',true],['5b000000-0000-4000-8000-000000000002','Wi-Fi <b>',4,'192.168.4.0/24',true],
  ['5b000000-0000-4000-8000-000000000003','Guest',50,'192.168.50.0/24',false],['5b000000-0000-4000-8000-000000000004','Big',100,'10.0.0.0/16',true],
  ['5b000000-0000-4000-8000-000000000005','Cameras',20,'',true]];
 $conn=$pdo->prepare("INSERT INTO unifi_connections(tenant_id,client_id,public_ref,label,console_id,unifi_site_id,available_sites_json,key_enc,is_enabled,snapshot_json)
  VALUES(?,?,?,?,?,?,JSON_ARRAY(),'sealed',1,CAST(? AS JSON))");
 $conn->execute([1,11,str_repeat('a',32),'Main office','5c000000-0000-4000-8000-000000000001',$s1,$block($s1,$at(-3600),$s1Nets)]);$connA=(int)$pdo->lastInsertId();
 $conn->execute([1,11,str_repeat('b',32),'Branch','5c000000-0000-4000-8000-000000000002',$s2,$block($s2,$at(-60),[['5b000000-0000-4000-8000-000000000009','Remote',1,'172.16.10.0/24',true]])]);
 $conn->execute([2,21,str_repeat('c',32),'Tenant two','5c000000-0000-4000-8000-000000000003',$s3,$block($s3,$at(-60),[['5b000000-0000-4000-8000-00000000000a','Theirs',3,'192.168.3.0/24',true]])]);
 $setObserved=static fn(string$observed)=>$pdo->prepare("UPDATE unifi_connections SET snapshot_json=JSON_SET(snapshot_json,'$.networks.observed_at',?) WHERE id=?")->execute([$observed,$connA]);
 $scope=snmp_discovery_scope_consented([],[]);
 $claim=static fn(int$agentId,int$sec=0):array=>snmp_collector_claim($pdo,$agentId,$when($sec),$settings,$scope);
 $renew=static fn(int$agentId,array$lease,int$sec):array=>snmp_collector_renew($pdo,$agentId,(string)$lease['lease_token'],$when($sec),$settings,(int)$lease['generation'],$scope);
 $release=static function(int$agentId,array$claimed)use($pdo):void{if(($claimed['status']??'')==='assigned')snmp_collector_release($pdo,$agentId,(string)$claimed['lease']['lease_token'],(int)$claimed['lease']['generation']);};
 $run=$pdo->prepare("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at,finished_at)VALUES(1,?,?,'completed',?,?,?)");
 $ranRecently=static fn(int$profileId,int$agentId,int$sec)=>$run->execute([$profileId,$agentId,$at($sec),$at($sec),$at($sec+60)]);
 $check=static fn(int$client,int$agentId,int$profileId,int$sec=0):?string=>snmp_discovery_profile_ranges_check($pdo,1,$client,$agentId,$profileId,
  snmp_discovery_json_cidrs($pdo->query('SELECT cidrs_json FROM network_scan_profiles WHERE id='.$profileId)->fetchColumn()),
  snmp_discovery_collector_addresses($pdo,1,$client,$agentId),$when($sec))['reason'];
 $profileOf=static fn(string$cidr):int=>(int)$pdo->query("SELECT id FROM network_scan_profiles WHERE tenant_id=1 AND client_id=11 AND JSON_UNQUOTE(JSON_EXTRACT(cidrs_json,'$[0]'))='".$cidr."'")->fetchColumn();

 /* 1. The pure range helpers. */
 dr_t('ranges compare exactly: overlap, inside, holds an address, same /16, ROUTED after the exact range',
  snmp_discovery_cidrs_overlap('192.168.0.0/23','192.168.1.0/24')&&!snmp_discovery_cidrs_overlap('192.168.0.0/24','192.168.1.0/24')
  &&snmp_discovery_cidr_within('10.0.5.0/24','10.0.0.0/16')&&!snmp_discovery_cidr_within('10.0.0.0/16','10.0.5.0/24')
  &&snmp_discovery_cidr_holds_any('192.168.0.0/24',['8.8.8.8','192.168.0.5'])&&!snmp_discovery_cidr_holds_any('192.168.0.0/24',['192.168.1.5','not-an-ip'])
  &&snmp_discovery_cidr_near('192.168.3.0/24',['192.168.0.5'])&&!snmp_discovery_cidr_near('192.169.0.0/24',['192.168.0.5'])
  &&!snmp_discovery_cidr_near('10.20.0.0/24',['10.10.0.5'])&&snmp_discovery_cidr_bounds('192.168.0.1/24')===null
  &&snmp_discovery_confirm_marks_routed('SCAN 192.168.0.0/24 192.168.3.0/24 ROUTED','192.168.3.0/24')
  &&!snmp_discovery_confirm_marks_routed('SCAN 192.168.0.0/24 192.168.3.0/24 ROUTED','192.168.0.0/24')
  &&!snmp_discovery_confirm_marks_routed('SCAN 192.168.3.0/24 ROUTEDX','192.168.3.0/24')&&!snmp_discovery_confirm_marks_routed('SCAN 192.168.3.0/240 ROUTED','192.168.3.0/24'));

 /* 2. What shows a network is the client's, seen from agent 10. */
 $rules=[];
 foreach(['192.168.0.0/24','192.168.4.0/24','10.0.0.0/24','192.168.5.0/24','192.168.3.0/24','192.168.6.0/24','192.168.7.0/24','192.168.8.0/24','192.168.50.0/24','172.16.10.0/24','10.9.9.0/24']as$cidr)
  $rules[$cidr]=device_scan_plan($pdo,1,11,['agent_id'=>'10','range'=>$cidr],$clock)['ranges'][0]['rule']??null;
 dr_t('own network, the client\'s own fresh UniFi site (also part of a big network), another of its computers, or near the computer and typed',
  $rules['192.168.0.0/24']==='own'&&$rules['192.168.4.0/24']==='unifi'&&$rules['10.0.0.0/24']==='unifi'&&$rules['192.168.5.0/24']==='computer'
  &&$rules['192.168.3.0/24']==='typed');
 dr_t('archived, reclaimed and long-gone computers, a network turned off in UniFi, another tenant\'s UniFi and a UniFi site the computer is not on never count',
  $rules['192.168.6.0/24']==='typed'&&$rules['192.168.7.0/24']==='typed'&&$rules['192.168.8.0/24']==='typed'&&$rules['192.168.50.0/24']==='typed'
  &&$rules['172.16.10.0/24']===null&&$rules['10.9.9.0/24']===null);
 $far=device_scan_plan($pdo,1,11,['agent_id'=>'10','extra'=>"192.168.0.0/24\n172.16.10.0/24"],$clock);
 dr_t('a network nothing vouches for is refused in plain words, and no permission text is offered',
  $far['phrase']===null&&count($far['errors'])===1&&str_contains($far['errors'][0],'172.16.10.0/24: Milepost cannot tell this network is the client\'s')
  &&str_contains($far['errors'][0],'own address (192.168.0.5)'));
 $good=['agent_id'=>'10','ranges'=>['192.168.4.0/24'],'extra'=>"192.168.0.0/24\n 192.168.3.0/24, 192.168.5.0/24\n192.168.0.0/24",'credential_id'=>(string)$cred11];
 $plan=device_scan_plan($pdo,1,11,$good,$clock);
 $phrase='SCAN 192.168.0.0/24 192.168.3.0/24 ROUTED 192.168.4.0/24 192.168.5.0/24';
 dr_t('the plan lists each network once, in address order, and asks for ROUTED only after the typed one',
  $plan['errors']===[]&&array_column($plan['ranges'],'cidr')===['192.168.0.0/24','192.168.3.0/24','192.168.4.0/24','192.168.5.0/24']
  &&array_column($plan['ranges'],'rule')===['own','typed','unifi','computer']&&$plan['phrase']===$phrase);
 $limits=[
  'seven networks'=>device_scan_plan($pdo,1,11,['agent_id'=>'10','extra'=>implode("\n",array_map(static fn(int$i):string=>"192.168.$i.0/24",range(0,6)))],$clock)['errors'],
  'too many addresses'=>device_scan_plan($pdo,1,11,['agent_id'=>'10','extra'=>"192.168.0.0/22\n192.168.4.0/22\n192.168.8.0/22\n192.168.12.0/22\n192.168.16.0/22"],$clock)['errors'],
  'overlap in the list'=>device_scan_plan($pdo,1,11,['agent_id'=>'10','extra'=>"192.168.0.0/24\n192.168.0.0/23"],$clock)['errors'],
  'not a range'=>device_scan_plan($pdo,1,11,['agent_id'=>'10','extra'=>"192.168.0.0/24\n8.8.8.0/24\n<b>x</b>"],$clock)['errors'],
  'nothing chosen'=>device_scan_plan($pdo,1,11,['agent_id'=>'10'],$clock)['errors'],
 ];
 dr_t('the list limits are named in plain words: 6 networks, 4,096 addresses, no overlap, only private /22-or-smaller ranges, at least one',
  in_array('Choose at most 6 networks.',$limits['seven networks'],true)
  &&in_array('These networks have more than 4096 addresses together. Remove one.',$limits['too many addresses'],true)
  &&in_array('192.168.0.0/24 and 192.168.0.0/23 overlap. Keep one.',$limits['overlap in the list'],true)
  &&str_contains($limits['not a range'][0],'8.8.8.0/24, <b>x</b>')&&str_contains($limits['nothing chosen'][0],'at least one'));
 /* The permission is never cut short: four routed ranges fit in 128 characters, five do not. */
 $routed=static fn(int$n):array=>['agent_id'=>'10','extra'=>"192.168.0.0/24\n".implode("\n",array_map(static fn(int$i):string=>'192.168.'.(100+$i).'.0/24',range(1,$n)))];
 $four=device_scan_plan($pdo,1,11,$routed(4),$clock);$five=device_scan_plan($pdo,1,11,$routed(5),$clock);
 dr_t('a permission that would not fit is refused with plain words and never shortened; one that fits is offered whole',
  $four['errors']===[]&&strlen((string)$four['phrase'])===115&&substr_count((string)$four['phrase'],'ROUTED')===4
  &&$five['phrase']===null&&$five['errors']===['Too many networks for one permission. Remove one.']
  &&strlen(device_scan_confirm_phrase($five['ranges']))===139);

 /* 3. Turn on four networks with one typed permission. */
 $nothing=static fn():bool=>(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles')->fetchColumn()===0;
 $withoutRouted=dr_domain(fn()=>device_scan_turn_on($pdo,1,11,1,$good+['confirm'=>'SCAN 192.168.0.0/24 192.168.3.0/24 192.168.4.0/24 192.168.5.0/24'],$clock,[]),'type '.$phrase.' exactly');
 $techRefused=false;try{device_scan_turn_on($pdo,1,11,3,$good+['confirm'=>$phrase],$clock,[]);}catch(Throwable$e){$techRefused=true;}
 dr_t('a permission without ROUTED after the typed network, or from a technician, saves nothing',$withoutRouted&&$techRefused&&$nothing());
 $on=device_scan_turn_on($pdo,1,11,1,$good+['confirm'=>$phrase],$clock,[]);
 $rows=$pdo->query('SELECT id,name,cidrs_json,max_hosts,is_enabled,credential_id FROM network_scan_profiles WHERE tenant_id=1 AND client_id=11 ORDER BY id')->fetchAll();
 $consents=$pdo->query('SELECT profile_id,confirm_text,approved_by_user_id FROM network_scan_consents WHERE revoked_at IS NULL ORDER BY profile_id')->fetchAll();
 $collectors=$pdo->query('SELECT profile_id,agent_id,collector_role,is_enabled FROM network_collectors WHERE tenant_id=1 ORDER BY profile_id')->fetchAll();
 dr_t('turning on writes one profile per network, the computer as each one\'s only collector, and the same typed permission on each',
  count($on['profile_ids'])===4&&array_column($rows,'name')===['Device scan','Device scan 192.168.3.0/24','Device scan 192.168.4.0/24','Device scan 192.168.5.0/24']
  &&array_map(static fn(array$r):array=>json_decode($r['cidrs_json'],true),$rows)===[['192.168.0.0/24'],['192.168.3.0/24'],['192.168.4.0/24'],['192.168.5.0/24']]
  &&array_sum(array_map('intval',array_column($rows,'is_enabled')))===4&&array_unique(array_map('intval',array_column($rows,'max_hosts')))===[256]
  &&count($consents)===4&&array_unique(array_column($consents,'confirm_text'))===[$phrase]
  &&count($collectors)===4&&array_unique(array_map('intval',array_column($collectors,'agent_id')))===[10]
  &&array_unique(array_column($collectors,'collector_role'))===['primary']);
 $audits=$pdo->query("SELECT action,detail FROM audit_log WHERE action LIKE 'snmp_device_scan%' ORDER BY id")->fetchAll();
 $added=array_values(array_filter($audits,static fn(array$a):bool=>$a['action']==='snmp_device_scan_range_added'));
 $turnedOn=array_values(array_filter($audits,static fn(array$a):bool=>$a['action']==='snmp_device_scan_turned_on'));
 dr_t('each added network has an audit row with its rule, and the turn-on row counts the rules',
  count($added)===4&&str_contains($added[0]['detail'],'rule=own')&&str_contains($added[1]['detail'],'rule=typed')
  &&str_contains($added[2]['detail'],'rule=unifi')&&str_contains($added[3]['detail'],'rule=computer')&&count($turnedOn)===1
  &&str_contains($turnedOn[0]['detail'],'ranges=4 own=1 unifi=1 computers=1 typed=1 removed=0'));

 /* 4. The claim scans one network at a time, with the 10-minute gap and the hourly floor. */
 $own=$profileOf('192.168.0.0/24');$typedP=$profileOf('192.168.3.0/24');$wifi=$profileOf('192.168.4.0/24');$laptop=$profileOf('192.168.5.0/24');
 $first=$claim(10);$release(10,$first);$ranRecently((int)($first['lease']['profile_id']??0),10,0);
 $seen(60);$gap=$claim(10,60);$seen(660);$second=$claim(10,660);$release(10,$second);
 dr_t('the claim hands out one network per lease; after a scan the computer waits 10 minutes, then the next network is scanned',
  ($first['status']??'')==='assigned'&&$first['lease']['cidrs']===['192.168.0.0/24']&&(int)$first['lease']['profile_id']===$own
  &&($gap['status']??'')==='no_assignment'&&($second['status']??'')==='assigned'&&(int)$second['lease']['profile_id']===$typedP
  &&$second['lease']['cidrs']===['192.168.3.0/24']&&($second['lease']['limits']['max_hosts']??0)===256);
 $pdo->exec('DELETE FROM network_scan_runs');$seen(0);

 /* 5. ROUTED must be in the network's own consent. */
 snmp_discovery_consent_record($pdo,1,11,$typedP,1,'SCAN 192.168.3.0/24');$noRouted=$check(11,10,$typedP);
 snmp_discovery_consent_record($pdo,1,11,$typedP,1,$phrase);$withRouted=$check(11,10,$typedP);
 dr_t('a typed network is scanned only while its own consent says ROUTED after it',$noRouted==='not_shown'&&$withRouted===null);

 /* 6. UniFi: fresh within 24 hours, from an enabled connection of this client only; renewal fails closed. */
 $fresh=$check(11,10,$wifi);$setObserved($at(-86401));$stale=$check(11,10,$wifi);
 $staleStatus=device_scan_status($pdo,1,11,$settings,$clock);$setObserved($at(-3600));
 $pdo->exec("UPDATE unifi_connections SET is_enabled=0 WHERE id=$connA");$paused=$check(11,10,$wifi);$pdo->exec("UPDATE unifi_connections SET is_enabled=1 WHERE id=$connA");
 $pdo->exec("UPDATE unifi_connections SET client_id=12 WHERE id=$connA");$moved=$check(11,10,$wifi);
 $pdo->exec("UPDATE unifi_connections SET client_id=11 WHERE id=$connA");
 $pdo->exec("UPDATE unifi_connections SET snapshot_json=JSON_SET(snapshot_json,'$.networks.site_id','5a000000-0000-4000-8000-0000000000ff') WHERE id=$connA");$otherSite=$check(11,10,$wifi);
 $pdo->prepare("UPDATE unifi_connections SET snapshot_json=JSON_SET(snapshot_json,'$.networks.site_id',?) WHERE id=$connA")->execute([$s1]);
 $wifiStatus=null;foreach($staleStatus['ranges']as$r)if($r['cidr']==='192.168.4.0/24')$wifiStatus=$r;
 dr_t('a UniFi network counts only while its list is under 24 hours old, its connection is on, and it belongs to this client and site',
  $fresh===null&&$stale==='not_shown'&&$paused==='not_shown'&&$moved==='not_shown'&&$otherSite==='not_shown'&&$check(11,10,$wifi)===null
  &&$wifiStatus!==null&&count($wifiStatus['reasons'])===1&&str_contains($wifiStatus['reasons'][0],'has not been read in the last 24 hours'));
 /* A real lease on the Wi-Fi network: the other three were scanned 20 minutes ago (hourly floor, past the gap). */
 foreach([$own,$typedP,$laptop]as$pid)$ranRecently($pid,10,-1200);
 $wifiLease=$claim(10);$okRenew=($wifiLease['status']??'')==='assigned'?$renew(10,$wifiLease['lease'],30):[];
 $setObserved($at(-86401));$staleRenew=($wifiLease['status']??'')==='assigned'?$renew(10,$wifiLease['lease'],60):[];$setObserved($at(-3600));
 dr_t('a scan of a UniFi network renews while UniFi is fresh and stops at its next renewal once UniFi is over 24 hours old',
  ($wifiLease['status']??'')==='assigned'&&(int)$wifiLease['lease']['profile_id']===$wifi&&($okRenew['status']??'')==='renewed'
  &&($staleRenew['status']??'')==='superseded');
 $release(10,$wifiLease);$pdo->exec('DELETE FROM network_scan_runs');

 /* 6b. Every network's scan stops at its next renewal once what admitted it goes away, and the page says why. */
 $leaseOn=static function(int$target)use($pdo,$claim,$ranRecently,$own,$typedP,$wifi,$laptop):array{
  $pdo->exec('DELETE FROM network_scan_runs');
  foreach([$own,$typedP,$wifi,$laptop]as$pid)if($pid!==$target)$ranRecently($pid,10,-1200);
  $claimed=$claim(10);
  return($claimed['status']??'')==='assigned'&&(int)$claimed['lease']['profile_id']===$target?$claimed['lease']:[];
 };
 $whyHeld=static function(int$profileId)use($pdo,$settings,$clock):string{
  foreach(device_scan_status($pdo,1,11,$settings,$clock)['ranges']as$r)if($r['profile_id']===$profileId)return implode(' ',$r['reasons']);
  return'';
 };
 $holds=[];
 $cases=[
  'the computer moves off its own network'=>[$own,static fn()=>$pdo->exec("UPDATE agents SET local_ip='10.1.1.1' WHERE id=10"),
   static fn()=>$pdo->exec("UPDATE agents SET local_ip='192.168.0.5' WHERE id=10"),'(10.1.1.1)'],
  'the other computer is archived'=>[$laptop,static fn()=>$pdo->exec('UPDATE agents SET is_archived=1 WHERE id=15'),
   static fn()=>$pdo->exec('UPDATE agents SET is_archived=0 WHERE id=15'),'none of its other computers is on it'],
  'the other computer is reclaimed'=>[$laptop,static fn()=>$pdo->prepare('UPDATE agents SET reclaimed_at=? WHERE id=15')->execute([$at(-30)]),
   static fn()=>$pdo->exec('UPDATE agents SET reclaimed_at=NULL WHERE id=15'),'none of its other computers is on it'],
  'the UniFi connection is paused'=>[$wifi,static fn()=>$pdo->exec("UPDATE unifi_connections SET is_enabled=0 WHERE id=$connA"),
   static fn()=>$pdo->exec("UPDATE unifi_connections SET is_enabled=1 WHERE id=$connA"),'this client\'s UniFi does not list it'],
  'the UniFi connection moves to another client'=>[$wifi,static fn()=>$pdo->exec("UPDATE unifi_connections SET client_id=12 WHERE id=$connA"),
   static fn()=>$pdo->exec("UPDATE unifi_connections SET client_id=11 WHERE id=$connA"),'this client\'s UniFi does not list it'],
 ];
 foreach($cases as$name=>[$target,$break,$mend,$words]){
  $lease=$leaseOn($target);$before=$lease===[]?[]:$renew(10,$lease,30);
  $break();$after=$lease===[]?[]:$renew(10,$lease,60);$why=$whyHeld($target);$mend();
  if($lease!==[])snmp_collector_release($pdo,10,(string)$lease['lease_token'],(int)$lease['generation']);
  $holds[$name]=$lease!==[]&&($before['status']??'')==='renewed'&&($after['status']??'')==='superseded'
   &&str_contains($why,'is no longer shown to be this client\'s network')&&str_contains($why,$words);
 }
 $failed=array_keys(array_filter($holds,static fn(bool$ok):bool=>!$ok));
 dr_t('a held scan stops at its next renewal (superseded) and the page says why, when: '.implode('; ',array_keys($holds)),$failed===[]);
 if($failed!==[])echo'  failing: '.implode('; ',$failed)."\n";
 $pdo->exec('DELETE FROM network_scan_runs');

 /* 7. No overlap with another client's active range anywhere in the tenant (claim and renewal). */
 $otherPlan=device_scan_plan($pdo,1,12,['agent_id'=>'20','extra'=>"192.168.9.0/24\n192.168.4.0/24"],$clock);
 dr_t('another client cannot add a routed network that this client already scans',
  $otherPlan['phrase']===null&&in_array('192.168.4.0/24: Another client of yours already scans or health-checks part of this network.',$otherPlan['errors'],true));
 $pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled,created_by)
  VALUES(1,12,NULL,?,'Device scan',JSON_ARRAY('192.168.4.0/24'),'v3_only',360,256,1,1)")->execute([$cred12]);$forged=(int)$pdo->lastInsertId();
 $pdo->prepare("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,?,20,'primary',1,1)")->execute([$forged]);
 snmp_discovery_consent_record($pdo,1,12,$forged,1,'SCAN 192.168.4.0/24 ROUTED');
 $forgedReason=$check(12,20,$forged);$forgedClaim=$claim(20);$bothHeld=$check(11,10,$wifi);
 snmp_discovery_consent_revoke($pdo,1,12,$forged,1);$pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE id=$forged");
 dr_t('a consent written behind the page for an overlapping network beyond the computer is refused at the claim, and holds both copies until it is gone',
  $forgedReason==='overlap_other_client'&&($forgedClaim['status']??'')==='no_assignment'&&$bothHeld==='overlap_other_client'&&$check(11,10,$wifi)===null);
 /* Client 12's computer moves onto 192.168.3.x: its own network may overlap (clients reuse private LANs), but this client's routed 192.168.3.0/24 stops. */
 foreach([$own,$wifi,$laptop]as$pid)$ranRecently($pid,10,-1200);
 $typedLease=$claim(10);$typedRenewOk=($typedLease['status']??'')==='assigned'?$renew(10,$typedLease['lease'],30):[];
 $pdo->exec("UPDATE agents SET local_ip='192.168.3.77' WHERE id=20");
 $pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled,created_by)
  VALUES(1,12,NULL,?,'Device scan 192.168.3.0/24',JSON_ARRAY('192.168.3.0/24'),'v3_only',360,256,1,1)")->execute([$cred12]);$theirs=(int)$pdo->lastInsertId();
 $pdo->prepare("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,?,20,'primary',1,1)")->execute([$theirs]);
 snmp_discovery_consent_record($pdo,1,12,$theirs,1,'SCAN 192.168.3.0/24');
 $typedRenewHeld=($typedLease['status']??'')==='assigned'?$renew(10,$typedLease['lease'],60):[];
 dr_t('a client\'s own network may match another client\'s; then the other client\'s routed copy is refused at claim and stops at renewal',
  ($typedLease['status']??'')==='assigned'&&(int)$typedLease['lease']['profile_id']===$typedP&&($typedRenewOk['status']??'')==='renewed'
  &&$check(12,20,$theirs)===null&&$check(11,10,$typedP)==='overlap_other_client'&&($typedRenewHeld['status']??'')==='superseded');
 $release(10,$typedLease);snmp_discovery_consent_revoke($pdo,1,12,$theirs,1);$pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE id=$theirs");
 $pdo->exec("UPDATE agents SET local_ip='192.168.9.5' WHERE id=20");$pdo->exec('DELETE FROM network_scan_runs');
 /* Another client's health check inside an added network holds it, with no consent at all; this client's own network beside one is exempt. */
 $pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled)
  VALUES(1,12,NULL,?,'their switches',JSON_ARRAY('192.168.5.77/32','192.168.0.99/32'),'v3_only',10080,2,1)")->execute([$cred12]);$theirHealth=(int)$pdo->lastInsertId();
 $pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,targets_attempted,targets_reachable,scheduled_at,started_at,finished_at)
  VALUES(1,?,20,1,'completed',2,2,?,?,?)")->execute([$theirHealth,$at(-600),$at(-600),$at(-590)]);
 $heldByHealth=$check(11,10,$laptop);$ownBeside=$check(11,10,$own);
 $laptopPlan=device_scan_plan($pdo,1,11,['agent_id'=>'10','extra'=>"192.168.0.0/24\n192.168.5.0/24"],$clock);
 $stillHealth=$pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE id=$theirHealth")!==false?$check(11,10,$laptop):null;
 $pdo->prepare('DELETE FROM network_poll_runs WHERE tenant_id=1 AND profile_id=?')->execute([$theirHealth]);
 dr_t('a profile health has used still counts once it is turned off; only when health never used it does it stop counting',
  $stillHealth==='overlap_other_client'&&$check(11,10,$laptop)===null);
 dr_t('another client\'s enabled health check inside an added network holds it, with no consent needed; the computer\'s own network beside one is not held',
  $heldByHealth==='overlap_other_client'&&$ownBeside===null&&$check(11,10,$laptop)===null
  &&in_array('192.168.5.0/24: Another client of yours already scans or health-checks part of this network.',$laptopPlan['errors'],true)
  &&array_filter($laptopPlan['errors'],static fn(string$e):bool=>str_starts_with($e,'192.168.0.0/24'))===[]);
 /* Client 12's health-monitored switch (a /32 that health has polled, even with its profile turned off)
    inside this client's routed 192.168.3.0/24: refused at save, at the claim, and at the next renewal of
    a scan already running. So is a /32 the health admission names as a target before it is ever polled. */
 $typedLease=$leaseOn($typedP);$typedRenewOk=$typedLease===[]?[]:$renew(10,$typedLease,30);
 $pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled)
  VALUES(1,12,NULL,?,'their core switch',JSON_ARRAY('192.168.3.10/32'),'v3_only',10080,1,0)")->execute([$cred12]);$theirSwitch=(int)$pdo->lastInsertId();
 $pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,targets_attempted,targets_reachable,scheduled_at,started_at,finished_at)
  VALUES(1,?,20,1,'completed',1,1,?,?,?)")->execute([$theirSwitch,$at(-600),$at(-600),$at(-590)]);
 $switchRenew=$typedLease===[]?[]:$renew(10,$typedLease,60);
 if($typedLease!==[])snmp_collector_release($pdo,10,(string)$typedLease['lease_token'],(int)$typedLease['generation']);
 $switchClaim=$check(11,10,$typedP);$switchPlan=device_scan_plan($pdo,1,11,['agent_id'=>'10','extra'=>"192.168.0.0/24\n192.168.3.0/24"],$clock,[]);
 $pdo->prepare('DELETE FROM network_poll_runs WHERE tenant_id=1 AND profile_id=?')->execute([$theirSwitch]);
 $targetFree=$check(11,10,$typedP);
 $targetCheck=snmp_discovery_profile_ranges_check($pdo,1,11,10,$typedP,['192.168.3.0/24'],snmp_discovery_collector_addresses($pdo,1,11,10),$clock,[$theirSwitch])['reason'];
 $targetPlan=device_scan_plan($pdo,1,11,['agent_id'=>'10','extra'=>'192.168.3.0/24'],$clock,[$theirSwitch]);
 $pdo->exec('DELETE FROM network_scan_runs');foreach([$own,$wifi,$laptop]as$pid)$ranRecently($pid,10,-1200);
 $targetClaim=snmp_collector_claim($pdo,10,$clock,$settings,snmp_discovery_scope_consented([$theirSwitch],[]));$release(10,$targetClaim);
 $pdo->exec('DELETE FROM network_scan_runs');
 dr_t('another client\'s health-checked /32 inside a routed network is refused at save, at the claim and at renewal, and so is an admitted target',
  $typedLease!==[]&&($typedRenewOk['status']??'')==='renewed'&&($switchRenew['status']??'')==='superseded'&&$switchClaim==='overlap_other_client'
  &&in_array('192.168.3.0/24: Another client of yours already scans or health-checks part of this network.',$switchPlan['errors'],true)
  &&$targetFree===null&&$targetCheck==='overlap_other_client'&&$targetPlan['phrase']===null&&($targetClaim['status']??'')==='no_assignment');
 /* Two clients whose own networks are the same /24 (different places, the same private LAN) are both allowed. */
 $pdo->exec("UPDATE agents SET local_ip='192.168.0.77' WHERE id=20");
 $samePlan=device_scan_plan($pdo,1,12,['agent_id'=>'20','extra'=>'192.168.0.0/24'],$clock);
 $pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled,created_by)
  VALUES(1,12,NULL,?,'Device scan 192.168.0.0/24',JSON_ARRAY('192.168.0.0/24'),'v3_only',360,256,1,1)")->execute([$cred12]);$sameLan=(int)$pdo->lastInsertId();
 $pdo->prepare("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,?,20,'primary',1,1)")->execute([$sameLan]);
 snmp_discovery_consent_record($pdo,1,12,$sameLan,1,'SCAN 192.168.0.0/24');
 $theirsAllowed=$check(12,20,$sameLan);$mineAllowed=$check(11,10,$own);
 snmp_discovery_consent_revoke($pdo,1,12,$sameLan,1);$pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE id=$sameLan");
 $pdo->exec("UPDATE agents SET local_ip='192.168.9.5' WHERE id=20");
 dr_t('two clients whose own networks are the same /24 are both allowed, because each computer\'s own network is exempt',
  $samePlan['errors']===[]&&($samePlan['ranges'][0]['rule']??null)==='own'&&$theirsAllowed===null&&$mineAllowed===null);

 /* 8. Within a client only Device scan networks are compared: the older consent keeps scanning; past 6
       networks the newest are held. Its health checks (/32s inside a Device scan /24) and any other scan
       never block a Device scan network and are never blocked by one. */
 $extra=$pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled,created_by)
  VALUES(1,11,NULL,?,?,JSON_ARRAY(?),'v3_only',360,256,1,1)");
 $addScan=static function(string$name,string$cidr,string$confirm)use($pdo,$extra,$cred11):int{
  $extra->execute([$cred11,$name,$cidr]);$id=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(1,?,10,'primary',1,1)")->execute([$id]);
  snmp_discovery_consent_record($pdo,1,11,$id,1,$confirm);return$id;};
 foreach(['192.168.0.145/32','192.168.0.51/32']as$pilotIp){
  $pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled)
   VALUES(1,11,NULL,?,?,JSON_ARRAY(?),'v3_only',10080,1,1)")->execute([$cred11,'AP pilot '.$pilotIp,$pilotIp]);$pilot=(int)$pdo->lastInsertId();
  $pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,targets_attempted,targets_reachable,scheduled_at,started_at,finished_at)
   VALUES(1,?,10,1,'completed',1,1,?,?,?)")->execute([$pilot,$at(-600),$at(-600),$at(-590)]);
 }
 $legacy=$addScan('older scan copy','192.168.0.0/25','SCAN 192.168.0.0/25');
 dr_t('within a client, health-check /32s and another scan inside a Device scan /24 neither block it nor are blocked by it',
  $check(11,10,$own)===null&&$check(11,10,$legacy)===null&&snmp_discovery_client_device_scan_ranges($pdo,1,11)!==[]
  &&!in_array($legacy,array_column(snmp_discovery_client_device_scan_ranges($pdo,1,11),'profile_id'),true));
 snmp_discovery_consent_revoke($pdo,1,11,$legacy,1);$pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE id=$legacy");
 $pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=1 AND client_id=11 AND name LIKE 'AP pilot %'");
 $dup=$addScan('Device scan 192.168.0.0/25','192.168.0.0/25','SCAN 192.168.0.0/25');
 dr_t('an overlapping Device scan network of the same client with a newer consent is held; the older one keeps scanning',$check(11,10,$dup)==='overlap_client'&&$check(11,10,$own)===null);
 snmp_discovery_consent_revoke($pdo,1,11,$dup,1);$pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE id=$dup");
 $more=[$addScan('Device scan 192.168.20.0/24','192.168.20.0/24','SCAN 192.168.20.0/24 ROUTED'),$addScan('Device scan 192.168.21.0/24','192.168.21.0/24','SCAN 192.168.21.0/24 ROUTED'),
  $addScan('Device scan 192.168.22.0/24','192.168.22.0/24','SCAN 192.168.22.0/24 ROUTED')];
 dr_t('past this client\'s 6 networks the newest consent is held, older ones are not',$check(11,10,$more[1])===null&&$check(11,10,$more[2])==='too_many');
 foreach($more as$pid){snmp_discovery_consent_revoke($pdo,1,11,$pid,1);$pdo->exec("UPDATE network_scan_profiles SET is_enabled=0 WHERE id=$pid");}

 /* 9. Changing the list: networks that leave it are stopped, the rest get the new permission. */
 $leased=$claim(10);
 $two=['agent_id'=>'10','ranges'=>['192.168.4.0/24'],'extra'=>'192.168.0.0/24','credential_id'=>(string)$cred11];
 $changed=device_scan_turn_on($pdo,1,11,1,$two+['confirm'=>'SCAN 192.168.0.0/24 192.168.4.0/24'],$clock,[]);
 $active=$pdo->query('SELECT profile_id,confirm_text FROM network_scan_consents WHERE revoked_at IS NULL ORDER BY profile_id')->fetchAll();
 $removedRows=$pdo->query("SELECT detail FROM audit_log WHERE action='snmp_device_scan_range_removed' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
 dr_t('dropping two networks revokes and disables them (a running scan stops), keeps their rows, and re-asks permission for the rest',
  ($leased['status']??'')==='assigned'&&$changed['removed']===2&&$changed['profile_ids']===[$own,$wifi]
  &&array_map('intval',array_column($active,'profile_id'))===[$own,$wifi]&&array_unique(array_column($active,'confirm_text'))===['SCAN 192.168.0.0/24 192.168.4.0/24']
  &&(int)$pdo->query("SELECT COUNT(*) FROM network_scan_profiles WHERE id IN ($typedP,$laptop) AND is_enabled=0")->fetchColumn()===2
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE lease_owner_agent_id IS NOT NULL')->fetchColumn()===0
  &&count($removedRows)===2&&str_contains($removedRows[0],'rule=typed')&&str_contains($removedRows[1],'rule=computer'));
 $status=device_scan_status($pdo,1,11,$settings,$clock);
 dr_t('status lists each network with what admits it',$status['state']==='on'&&array_column($status['ranges'],'cidr')===['192.168.0.0/24','192.168.4.0/24']
  &&array_column($status['ranges'],'rule')===['own','unifi']&&$status['reasons']===[]&&$status['computer']==='FRONT-DESK');

 /* 10. Quieting every scan (Stop, disable-scanning) clears every network's lease; consents stay. */
 foreach([$own,$wifi]as$pid)$pdo->exec("UPDATE network_scan_profiles SET lease_owner_agent_id=10,lease_token_hash=REPEAT('q',64),lease_generation=lease_generation+1,
  lease_acquired_at=UTC_TIMESTAMP(),lease_renewed_at=UTC_TIMESTAMP(),lease_expires_at=UTC_TIMESTAMP()+INTERVAL 2 MINUTE WHERE id=$pid");
 $quiet=snmp_discovery_quiet_tenant_scans($pdo,1);
 dr_t('quieting every scan clears the lease of every network and keeps each consent',$quiet['leases_cleared']===2
  &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE lease_owner_agent_id IS NOT NULL')->fetchColumn()===0
  &&snmp_discovery_consent_valid($pdo,1,11,$own)&&snmp_discovery_consent_valid($pdo,1,11,$wifi));

 /* 11. A routed scan never rewrites a health device found in that network. */
 $pdo->exec('DELETE FROM network_scan_runs');
 device_scan_turn_on($pdo,1,11,1,['agent_id'=>'10','extra'=>'192.168.3.0/24','credential_id'=>(string)$cred11,'confirm'=>'SCAN 192.168.3.0/24 ROUTED'],$clock,[]);
 $pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled)
  VALUES(1,11,NULL,?,'exact-health',JSON_ARRAY('192.168.3.10/32'),'v3_only',10080,1,1)")->execute([$cred11]);$healthP=(int)$pdo->lastInsertId();
 $pdo->exec("INSERT INTO network_devices(id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,device_status)
  VALUES(1,1,11,NULL,$healthP,'".str_repeat('1',64)."','provisional_ip','health-switch','reachable')");
 $pdo->exec("INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary)VALUES(1,1,'192.168.3.10',32,1)");
 $pdo->prepare("INSERT INTO network_poll_runs(tenant_id,profile_id,collector_agent_id,lease_generation,run_status,targets_attempted,targets_reachable,scheduled_at,started_at,finished_at)
  VALUES(1,?,10,1,'completed',1,1,UTC_TIMESTAMP()-INTERVAL 10 MINUTE,UTC_TIMESTAMP()-INTERVAL 10 MINUTE,UTC_TIMESTAMP()-INTERVAL 9 MINUTE)")->execute([$healthP]);
 $live=new DateTimeImmutable('now',new DateTimeZone('UTC'));
 $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$live->format('Y-m-d H:i:s')]);
 $setObserved($live->modify('-3600 seconds')->format('Y-m-d H:i:s'));
 $routedP=$profileOf('192.168.3.0/24');
 $scan=snmp_collector_claim($pdo,10,$live,$settings,$scope);$bearer=str_repeat('B',43);$ingested=[];
 if(($scan['status']??'')==='assigned'&&(int)$scan['lease']['profile_id']===$routedP){
  $material=snmp_polling_materialize_assignment($pdo,10,$bearer,$scan['lease'],$settings,$scope);
  $ingested=snmp_polling_ingest_report($pdo,10,['run_id'=>(int)$material['run_id'],'profile_id'=>$routedP,'generation'=>(int)$scan['lease']['generation'],
   'lease_token'=>(string)$scan['lease']['lease_token'],'status'=>'completed','failure_code'=>'','hosts_attempted'=>254,'hosts_reachable'=>2,'devices_identified'=>2,
   'is_truncated'=>false,'devices'=>[['ip'=>'192.168.3.10','engine_id'=>'80001f8880aabbccdd0101','sys_name'=>'renamed-by-scan'],
    ['ip'=>'192.168.3.20','engine_id'=>'80001f8880aabbccdd0202','sys_name'=>'printer']]],$settings,$scope);
 }
 $healthRow=$pdo->query('SELECT discovery_profile_id,sys_name FROM network_devices WHERE id=1')->fetch();
 dr_t('a scan of a routed network records new devices and never rewrites the health device it finds there',
  ($scan['status']??'')==='assigned'&&(int)$scan['lease']['profile_id']===$routedP&&$ingested!==[]
  &&(int)$healthRow['discovery_profile_id']===$healthP&&$healthRow['sys_name']==='health-switch'
  &&(int)$pdo->query("SELECT COUNT(*) FROM network_devices WHERE discovery_profile_id=$routedP AND sys_name='printer'")->fetchColumn()===1);

 /* 12. Turn off: every network revoked and disabled, each with its own audit row; a health profile, and
        a hand-made profile that only borrows the name (another interval, or a range its name does not
        give), are never touched. One whose creator was deleted (created_by NULL) is still the client's. */
 $handMade=$pdo->prepare("INSERT INTO network_scan_profiles(tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,max_hosts,is_enabled)
  VALUES(1,11,NULL,?,?,JSON_ARRAY(?),'v3_only',?,256,1)");
 $handMade->execute([$cred11,'Device scan 192.168.77.0/24','192.168.77.0/24',1440]);$handA=(int)$pdo->lastInsertId();
 $handMade->execute([$cred11,'Device scan 192.168.78.0/24','192.168.79.0/24',360]);$handB=(int)$pdo->lastInsertId();
 $handMade->execute([$cred11,'Device scan 192.168.88.0/24','192.168.88.0/24',360]);$orphan=(int)$pdo->lastInsertId();
 $ours=array_map('intval',array_column(device_scan_profiles($pdo,1,11),'id'));
 $handNotOurs=!in_array($handA,$ours,true)&&!in_array($handB,$ours,true)&&in_array($orphan,$ours,true)
  &&!snmp_discovery_is_device_scan(['name'=>'Device scan 192.168.88.0/24','cidrs_json'=>'["192.168.88.0/24"]','discovery_interval_min'=>360,'created_by'=>0])
  &&!snmp_discovery_is_device_scan(['name'=>'Device scan 192.168.88.0/24','cidrs_json'=>'["192.168.88.0/24"]','discovery_interval_min'=>360])
  &&snmp_discovery_is_device_scan(['name'=>'Device scan','cidrs_json'=>'["192.168.88.0/24","10.9.0.0/24"]','discovery_interval_min'=>360,'created_by'=>null]);
 $off=device_scan_turn_off($pdo,1,11,1,[]);
 dr_t('turning off revokes every network (one whose creator was deleted too), disables the rows, leaves the health profile and hand-made look-alikes alone, and nothing is claimed',
  $off['changed']===true&&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_consents WHERE revoked_at IS NULL')->fetchColumn()===0
  &&array_filter(device_scan_profiles($pdo,1,11),static fn(array$p):bool=>(int)$p['is_enabled']===1)===[]&&$handNotOurs
  &&(int)$pdo->query("SELECT COUNT(*) FROM network_scan_profiles WHERE id IN ($handA,$handB) AND is_enabled=1")->fetchColumn()===2
  &&(int)$pdo->query("SELECT is_enabled FROM network_scan_profiles WHERE id=$orphan")->fetchColumn()===0
  &&(int)$pdo->query("SELECT is_enabled FROM network_scan_profiles WHERE id=$healthP")->fetchColumn()===1
  &&device_scan_status($pdo,1,11,$settings,$clock)['state']==='off'&&(snmp_collector_claim($pdo,10,$live,$settings,$scope)['status']??'')==='no_assignment');

 /* 13. Audit rows: ids, counts and the rule only. */
 $details=$pdo->query("SELECT action,detail FROM audit_log ORDER BY id")->fetchAll();
 $leaky=array_filter($details,static fn(array$r):bool=>preg_match('/\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}|readonly|SCAN |ROUTED|FRONT-DESK|Wi-Fi|core/',(string)$r['detail'])===1);
 $actions=array_count_values(array_column($details,'action'));
 dr_t('audit rows carry ids, counts and the rule only: no address, range, network name, login or computer name',
  $leaky===[]&&($actions['snmp_device_scan_range_added']??0)>=7&&($actions['snmp_device_scan_range_removed']??0)>=4&&($actions['snmp_device_scan_turned_off']??0)===1);
}catch(Throwable$e){$fails++;echo'FAIL fixture: '.get_class($e).': '.$e->getMessage().' @'.basename($e->getFile()).':'.$e->getLine()."\n";}
finally{if(isset($admin)&&isset($quoted)){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}}}
echo($fails===0?"ALL $passes CHECKS PASSED":"CHECKS FAILED")."; FAIL=$fails\n";exit($fails===0?0:1);
