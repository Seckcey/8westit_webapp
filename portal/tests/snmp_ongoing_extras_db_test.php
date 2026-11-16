<?php
/**
 * Executed MySQL 8 proof that read-only extras run beside ONGOING health monitoring through the
 * real gate: config is read from a config.php through cfg(), and the admission and STOP marker are
 * read from root-owned files exactly as production does. No explicit settings array or pilot state
 * is passed to any producer, so snmp_foundation_settings() evaluates its fromConfig interlock.
 *
 * Must run as root (the admission/STOP contract is root:eightwest-milepost) against a throwaway DB:
 *   sudo groupadd -f eightwest-milepost
 *   getent passwd mpdeploy >/dev/null || sudo useradd --system --user-group --no-create-home mpdeploy
 *   sudo --preserve-env=MILEPOST_TEST_DB_HOST,MILEPOST_TEST_DB_PORT,MILEPOST_TEST_DB_USER,\
 *     MILEPOST_TEST_DB_PASS,MILEPOST_TEST_DB_NAME,MILEPOST_TEST_DB_ALLOW_DROP \
 *     php portal/tests/snmp_ongoing_extras_db_test.php
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'
    ||preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)!==1){
    fwrite(STDERR,"ongoing extras DB test requires the explicit throwaway test DB environment\n");exit(2);
}
if(!function_exists('posix_geteuid')||posix_geteuid()!==0||!is_array(posix_getgrnam('eightwest-milepost'))
    ||!is_array(posix_getpwnam('mpdeploy'))||!is_array(posix_getgrnam('mpdeploy'))){
    fwrite(STDERR,"ongoing extras DB test must run as root with the eightwest-milepost group and the mpdeploy user and group present\n");exit(2);
}
$gid=(int)posix_getgrnam('eightwest-milepost')['gid'];
$schema=$base.'_snmp_ongoing_extras';if(preg_match('/^[a-zA-Z0-9_]+$/',$schema)!==1||strlen($schema)>64)exit(2);
$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";$passes=0;$fails=0;
function ox_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function ox_throws(callable$fn):bool{try{$fn();}catch(Throwable$e){return true;}return false;}

$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-ongoing-extras-';if($tmpParent===false)exit(2);
$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{
    if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;
    if(strpos($real,$tmpParent.'/')!==0||strncmp(basename($real),$prefix,strlen($prefix))!==0)return;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as$item){$path=$item->getPathname();if(is_link($path)||$item->isFile())@unlink($path);elseif($item->isDir())@rmdir($path);}@rmdir($real);
};
register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});

/* The fixed production contract, relocated: root:eightwest-milepost 0755 parent, 0640 state. */
$stateDir=$root.'/state';
define('MP_SNMP_HEALTH_PILOT_STATE_PATH',$stateDir.'/snmp-health-pilot-window.json');
define('MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH',$stateDir.'/snmp-health-pilot-stop-requested');
/* The operation lock's own contract, relocated: mpdeploy:mpdeploy 0750 deploy-state. Stop holds it. */
$deployStateDir=$root.'/deploy-state';
define('MP_SNMP_HEALTH_PILOT_OPERATION_LOCK_PATH',$deployStateDir.'/.snmp-health-pilot-operation.lock');

try{
    if(!mkdir($root.'/portal/lib',0700,true)||!mkdir($root.'/portal/config',0700,true)||!mkdir($stateDir,0755)||!mkdir($deployStateDir,0750))
        throw new RuntimeException('fixture mkdir failed');
    if(!chmod($root,0755)||!chown($stateDir,0)||!chgrp($stateDir,$gid)||!chmod($stateDir,0755))
        throw new RuntimeException('fixture state parent failed');
    if(!chown($deployStateDir,(int)posix_getpwnam('mpdeploy')['uid'])||!chgrp($deployStateDir,(int)posix_getgrnam('mpdeploy')['gid'])
        ||!chmod($deployStateDir,0750))throw new RuntimeException('fixture deploy-state parent failed');
    $writeState=static function(array$state)use($stateDir,$gid):void{
        $tmp=$stateDir.'/.state.'.bin2hex(random_bytes(4));
        if(file_put_contents($tmp,json_encode($state,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))===false
            ||!chown($tmp,0)||!chgrp($tmp,$gid)||!chmod($tmp,0640)||!rename($tmp,MP_SNMP_HEALTH_PILOT_STATE_PATH))
            throw new RuntimeException('fixture state write failed');
        clearstatcache(true,MP_SNMP_HEALTH_PILOT_STATE_PATH);
    };

    $opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin=new PDO($dsn,$user,$pass,$opts);$admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$opts);$pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,username VARCHAR(64) NOT NULL DEFAULT '',role ENUM('admin','tech') NOT NULL DEFAULT 'admin',is_active TINYINT(1) NOT NULL DEFAULT 1,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE audit_log(id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,tenant_id INT UNSIGNED NULL,user_id INT UNSIGNED NULL,agent_id INT UNSIGNED NULL,action VARCHAR(64) NOT NULL,detail VARCHAR(512) NOT NULL DEFAULT '',ip VARCHAR(45) NOT NULL DEFAULT '',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,
        site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,os_name VARCHAR(128) NOT NULL DEFAULT '',
        agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,local_ip VARCHAR(45) NOT NULL DEFAULT '192.168.0.20',PRIMARY KEY(id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    require_once __DIR__.'/sql_file.php';
    $migrations=dirname(__DIR__).'/db/migrations/';
    foreach(['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-13_phase7_3_snmp_client_secrets.sql',
        '2026-08-14_phase7_3_snmp_health_monitoring.sql','2026-08-14_phase7_3_snmp_network_alerts.sql',
        '2026-08-14_phase7_3_snmp_interfaces.sql',
        '2026-08-15_phase7_3_snmp_lldp_topology.sql',
        '2026-08-16_phase7_3_snmp_interface_history.sql','2026-08-16_phase7_3_snmp_network_rules.sql',
        '2026-11-15_snmp_discovery_consents.sql']as$file)
        mp_test_execute_sql_file($pdo,$migrations.$file);

    $portal=dirname(__DIR__);
    foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php',
        'snmp_polling.php','snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php',
        'snmp_health_pilot.php','snmp_health_assignment.php','snmp_interface_history.php','snmp_network_rules.php',
        'snmp_interfaces.php','snmp_lldp_topology.php','snmp_monitoring_gate_notice.php','snmp_discovery_consent.php',
        'snmp_client_secrets.php','snmp_discovery_controller.php']as$file)
        if(!copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException('fixture copy failed');
    $master=str_repeat('M',32);
    $health=['discovery_enabled'=>false,'polling_enabled'=>true,'interfaces_enabled'=>false,'lldp_topology_enabled'=>false,
        'allow_v2c'=>false,'alerts_enabled'=>false,'rules_enabled'=>false,'credential_master_key_b64'=>base64_encode($master),
        'collector_lease_sec'=>180,'collector_stale_after_sec'=>900,'max_profile_hosts'=>4096];
    $configPath=$root.'/portal/config/config.php';
    $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],
        'alerts'=>['enabled'=>false,'email_to'=>[],'webhooks'=>[]],'network_snmp'=>$health];
    /* Every gate change goes through the config file and the same global the request path reads. */
    $setSnmp=static function(array$snmp)use(&$config,$configPath):void{
        $config['network_snmp']=$snmp;
        if(file_put_contents($configPath,"<?php\nreturn ".var_export($config,true).";\n")===false)
            throw new RuntimeException('fixture config write failed');
        $GLOBALS['CONFIG']=require $configPath;
    };
    $setSnmp($health);
    require_once $root.'/portal/lib/snmp_lldp_topology.php';
    require_once $root.'/portal/lib/snmp_monitoring_gate_notice.php';
    require_once $root.'/portal/lib/snmp_discovery_controller.php';

    $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active')");
    $pdo->exec("INSERT INTO users(id,tenant_id,username,role)VALUES(1,1,'rpm-admin','admin')");
    $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(11,1)');
    $pdo->exec('INSERT INTO sites(id,client_id)VALUES(111,11)');
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json)
        VALUES(10,1,11,111,'Microsoft Windows 11','1.26.24',?,?)")
        ->execute([$now->modify('+60 seconds')->format('Y-m-d H:i:s'),'["snmp_collector","snmp_interface_polling","snmp_lldp_topology"]']);
    $secret=snmp_secret_encrypt('{"auth_secret":"fixture-a","privacy_secret":"fixture-p"}',$master,1,11,'v3',1);
    $pdo->prepare("INSERT INTO network_credentials
        (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)
        VALUES(7,1,11,'rpm-v3','v3','auth_priv','readonly','sha1','aes128',?,1,1)")->execute([$secret]);
    /* Two exact saved devices, each with its own profile and collector, already started (enabled). */
    foreach([[2,3,1,'192.168.0.145'],[3,4,2,'192.168.0.51']]as[$profileId,$collectorId,$deviceId,$ip]){
        $pdo->exec("INSERT INTO network_scan_profiles
            (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)
            VALUES($profileId,1,11,111,7,'exact-$deviceId',JSON_ARRAY('$ip/32'),'v3_only',10080,300,1,1)");
        $pdo->exec("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)
            VALUES($collectorId,1,$profileId,10,'primary',1,1)");
        $pdo->exec("INSERT INTO network_devices
            (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,device_status)
            VALUES($deviceId,1,11,111,$profileId,'".str_repeat((string)$deviceId,64)."','provisional_ip','switch-$deviceId','discovered')");
        $pdo->exec("INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary)
            VALUES(1,$deviceId,'$ip',32,1)");
    }
    tenant_bind(1);
    $contract=static fn(int$p,int$c,int$d,string$ip):array=>['profile_id'=>$p,'collector_id'=>$c,'device_id'=>$d,'ip'=>$ip,
        'credential_id'=>7,'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha1',
        'privacy_protocol'=>'aes128','polling_interval_sec'=>300];
    $admission=['kind'=>MP_SNMP_HEALTH_MONITORING_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>11,'agent_id'=>10,
        'duration_hours'=>null,'started_at'=>$now->modify('-1 day')->format('Y-m-d\TH:i:s\Z'),'expires_at'=>null,
        'targets'=>[$contract(2,3,1,'192.168.0.145'),$contract(3,4,2,'192.168.0.51')],'admission_id'=>str_repeat('a',32)];
    $writeState($admission);
    $spec=['tenant_id'=>1,'client_id'=>11,'agent_id'=>10,'targets'=>[
        ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145'],
        ['profile_id'=>3,'collector_id'=>4,'device_id'=>2,'ip'=>'192.168.0.51']]];
    $bearer=str_repeat('B',43);
    $healthReport=static fn(array$lease,array$material,int$uptime=1000):array=>[
        'kind'=>MP_SNMP_HEALTH_REPORT_KIND,'run_id'=>(int)$material['run_id'],'profile_id'=>(int)$lease['profile_id'],
        'generation'=>(int)$lease['generation'],'lease_token'=>(string)$lease['lease_token'],'status'=>'completed',
        'targets_attempted'=>count($lease['targets']),'targets_reachable'=>count($lease['targets']),'is_truncated'=>false,
        'results'=>array_map(static fn(array$t):array=>['device_id'=>$t['device_id'],'ip'=>$t['ip'],'status'=>'reachable',
            'failure_code'=>'none','sys_uptime_ticks'=>$uptime,'response_ms'=>12],$lease['targets'])];
    $interfaceReport=static fn(array$lease,array$material):array=>[
        'kind'=>MP_SNMP_INTERFACE_REPORT_KIND,'run_id'=>(int)$material['run_id'],'profile_id'=>(int)$lease['profile_id'],
        'device_id'=>(int)$lease['target']['device_id'],'generation'=>(int)$lease['generation'],
        'lease_token'=>(string)$lease['lease_token'],'status'=>'completed','failure_code'=>'none','sys_uptime_ticks'=>5000,
        'is_truncated'=>false,'interfaces'=>[[
            'if_index'=>1,'if_name'=>'Ethernet1','if_descr'=>'Uplink','if_alias'=>'Uplink','if_type'=>6,
            'admin_status'=>'up','oper_status'=>'up','high_speed_mbps'=>1000,'mac_address'=>'001122aabbcc',
            'in_octets'=>'1000','out_octets'=>'2000','in_discards'=>0,'in_errors'=>0,'out_discards'=>0,'out_errors'=>0,
            'counter_discontinuity_ticks'=>0]]];
    $leaseOf=static fn(PDO$pdo,int$profileId):array=>$pdo->query('SELECT lease_owner_agent_id,lease_generation,lease_acquired_at,lease_expires_at
        FROM network_scan_profiles WHERE id='.$profileId)->fetch();

    /* 1. The outage, reproduced through the real gate, and its fix. */
    ox_t('the real config path admits ongoing health with every extra off',
        snmp_foundation_settings()['polling_enabled']===true&&!snmp_interfaces_enabled()
        &&!snmp_health_monitoring_gate_status_current()['blocked']);
    $setSnmp(array_replace($health,['interfaces_enabled'=>true]));
    $dropped=snmp_foundation_settings();$droppedStatus=snmp_health_monitoring_gate_status_current();
    ox_t('interfaces on without an admission opt-in still turns every health check off, and says so',
        $dropped['polling_enabled']===false&&snmp_health_claim($pdo,10)['status']==='disabled'
        &&$droppedStatus['blocked']&&array_column($droppedStatus['blocking'],'switch')===['interfaces_enabled']
        &&$droppedStatus['blocking'][0]['state']==='on_without_opt_in'&&$droppedStatus['tenant_id']===1);
    $setSnmp($health);
    /* A present but refused admission (here a forged opt-in naming a device outside it) stops health
       and must say so, through the same real file path. */
    $writeState(array_replace($admission,['interfaces_device_ids'=>[9]]));
    $refused=snmp_health_monitoring_gate_status_current();
    ox_t('a refused admission file stops health and is reported, not read as no admission',
        snmp_foundation_settings()['polling_enabled']===false&&snmp_health_claim($pdo,10)['status']==='disabled'
        &&$refused['blocked']&&$refused['admission_unreadable']&&$refused['tenant_id']===1&&$refused['client_id']===11
        &&array_column($refused['blocking'],'switch')===['admission_unreadable']
        &&snmp_monitoring_gate_notice(['role'=>'admin'],1,11)!==null
        &&snmp_monitoring_gate_notice(['role'=>'admin'],2)===null);
    $writeState($admission);

    /* 2. Health is in flight when the opt-in and the switch arrive; it keeps its generation. */
    $h1=snmp_health_claim($pdo,10);$h1Lease=$h1['lease']??[];
    $h1Material=snmp_health_materialize_assignment($pdo,10,$bearer,$h1Lease);
    $writeState(snmp_health_admission_with_opt_in($admission,'interfaces_enabled',[1,2]));
    $setSnmp(array_replace($health,['interfaces_enabled'=>true]));
    ox_t('with the opt-in the same switch keeps the health gate open and opens interfaces',
        ($h1['status']??'')==='assigned'&&(int)$h1Lease['profile_id']===2
        &&snmp_foundation_settings()['polling_enabled']===true&&snmp_interfaces_enabled()
        &&snmp_interface_runtime_ready(null,$pdo)&&!snmp_health_monitoring_gate_status_current()['blocked']);
    ox_t('health renewal keeps working across the admission rewrite and the switch change',
        (snmp_health_pilot_renew($pdo,10,(string)$h1Lease['lease_token'],(int)$h1Lease['generation'])['status']??'')==='renewed');

    /* 3. Interface work slots in between health on the shared, generation-fenced profile lease. */
    $i1=snmp_interface_claim($pdo,10);$i1Lease=$i1['lease']??[];
    $busy=snmp_health_claim($pdo,10);
    ox_t('an interface claim takes only the profile that health is not holding',
        ($i1['status']??'')==='assigned'&&(int)$i1Lease['profile_id']===3&&(int)$i1Lease['target']['device_id']===2
        &&($busy['status']??'')==='no_assignment'&&(int)$leaseOf($pdo,2)['lease_generation']===(int)$h1Lease['generation']);
    $h1Stored=snmp_health_ingest_report($pdo,10,$healthReport($h1Lease,$h1Material));
    $h1Released=snmp_collector_release($pdo,10,(string)$h1Lease['lease_token'],(int)$h1Lease['generation']);
    $i2=snmp_interface_claim($pdo,10);$i2Lease=$i2['lease']??[];
    ox_t('after health reports and releases, interfaces may take that profile with the next generation',
        ($h1Stored['status']??'')==='stored'&&($h1Released['status']??'')==='released'
        &&($i2['status']??'')==='assigned'&&(int)$i2Lease['profile_id']===2
        &&(int)$i2Lease['generation']===(int)$h1Lease['generation']+1);
    $staleHealthRenew=snmp_health_pilot_renew($pdo,10,(string)$h1Lease['lease_token'],(int)$h1Lease['generation']);
    $crossRenew=snmp_interface_renew($pdo,10,(string)$h1Lease['lease_token'],(int)$i2Lease['generation']);
    $i1Material=snmp_interface_materialize_assignment($pdo,10,$bearer,$i1Lease);
    $staleInterface=$interfaceReport($i1Lease,$i1Material);$staleInterface['generation']=(int)$i1Lease['generation']-1;
    ox_t('generation fencing holds across health and interface work',
        ($staleHealthRenew['status']??'')!=='renewed'&&empty($crossRenew['matched'])
        &&ox_throws(static fn()=>snmp_interface_ingest_report($pdo,10,$staleInterface))
        &&ox_throws(static fn()=>snmp_health_ingest_report($pdo,10,array_replace($healthReport($h1Lease,$h1Material),
            ['generation'=>(int)$i2Lease['generation'],'lease_token'=>(string)$i2Lease['lease_token']]))));
    $i1Stored=snmp_interface_ingest_report($pdo,10,$interfaceReport($i1Lease,$i1Material));
    $i1Released=snmp_interface_release($pdo,10,(string)$i1Lease['lease_token'],(int)$i1Lease['generation']);
    $h2=snmp_health_claim($pdo,10);
    ox_t('health keeps polling: the next due device is claimed as soon as interfaces release it',
        ($i1Stored['status']??'')==='stored'&&($i1Released['status']??'')==='released'
        &&($h2['status']??'')==='assigned'&&(int)$h2['lease']['profile_id']===3
        &&snmp_interface_client_runtime_device_ids($pdo,1,11)===[1,2]);
    $h2Material=snmp_health_materialize_assignment($pdo,10,$bearer,$h2['lease']);
    snmp_health_ingest_report($pdo,10,$healthReport($h2['lease'],$h2Material));
    snmp_collector_release($pdo,10,(string)$h2['lease']['lease_token'],(int)$h2['lease']['generation']);

    /* 4. The interface lease has a server-side total cap from its claim. */
    $i2Material=snmp_interface_materialize_assignment($pdo,10,$bearer,$i2Lease);
    $acquired=new DateTimeImmutable((string)$leaseOf($pdo,2)['lease_acquired_at'],new DateTimeZone('UTC'));
    $renew=static fn(int$after):array=>snmp_interface_renew($pdo,10,(string)$i2Lease['lease_token'],
        (int)$i2Lease['generation'],$acquired->modify('+'.$after.' seconds'));
    $r100=$renew(100);$r250=$renew(250);$r299=$renew(299);$r301=$renew(301);
    $cap=$acquired->modify('+'.MP_SNMP_INTERFACE_MAX_LEASE_SEC.' seconds')->format('Y-m-d H:i:s');
    $cappedRun=$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$i2Material['run_id'])->fetchColumn();
    ox_t('renewal can never stretch an interface lease past its total cap',
        ($r100['status']??'')==='renewed'&&($r250['status']??'')==='renewed'&&($r250['expires_at']??'')===$cap
        &&($r299['status']??'')==='renewed'&&($r299['expires_at']??'')===$cap
        &&($r301['status']??'')==='expired'&&$cappedRun==='cancelled'&&$leaseOf($pdo,2)['lease_owner_agent_id']===null);

    /* 5. Turning interfaces off is clean and leaves health untouched. */
    $later=$now->modify('+1000 seconds');
    $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$later->format('Y-m-d H:i:s')]);
    $i3=snmp_interface_claim($pdo,10,$later);$i3Lease=$i3['lease']??[];
    $i3Material=snmp_interface_materialize_assignment($pdo,10,$bearer,$i3Lease,null,null,$later);
    $healthRunsBefore=(int)$pdo->query("SELECT COUNT(*) FROM network_poll_runs WHERE run_status='completed'")->fetchColumn();
    $setSnmp($health);
    $disabled=snmp_health_extra_db_disable($pdo,$spec,'interfaces_enabled');
    $writeState($admission);
    $i3Run=$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$i3Material['run_id'])->fetchColumn();
    $h3=snmp_health_claim($pdo,10,$later);
    ox_t('turning interfaces off cancels only interface work and health still claims',
        ($i3['status']??'')==='assigned'&&$disabled===['runs_cancelled'=>1,'leases_cleared'=>1]&&$i3Run==='cancelled'
        &&$leaseOf($pdo,(int)$i3Lease['profile_id'])['lease_owner_agent_id']===null
        &&!snmp_interfaces_enabled()&&snmp_interface_claim($pdo,10,$later)['status']==='disabled'
        &&(snmp_interface_renew($pdo,10,(string)$i3Lease['lease_token'],(int)$i3Lease['generation'],$later)['status']??'')!=='renewed'
        &&snmp_foundation_settings()['polling_enabled']===true&&($h3['status']??'')==='assigned'
        &&$healthRunsBefore===2&&snmp_interface_client_runtime_device_ids($pdo,1,11)===[]);
    $h3Material=snmp_health_materialize_assignment($pdo,10,$bearer,$h3['lease']);
    snmp_health_ingest_report($pdo,10,$healthReport($h3['lease'],$h3Material));
    snmp_collector_release($pdo,10,(string)$h3['lease']['lease_token'],(int)$h3['lease']['generation']);
    $opted=snmp_health_admission_with_opt_in($admission,'interfaces_enabled',[2]);
    $writeState($opted);$setSnmp(array_replace($health,['interfaces_enabled'=>true]));
    ox_t('an opt-in names devices: only opted-in devices are admitted for interfaces',
        snmp_interface_client_runtime_device_ids($pdo,1,11)===[2]
        &&snmp_interface_window_admits($opted,2)&&!snmp_interface_window_admits($opted,1));

    /* 6. Link mapping beside health, with port listing OFF: LLDP never depends on interfaces. */
    $lClock=$now->modify('+1500 seconds');
    $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$lClock->format('Y-m-d H:i:s')]);
    $writeState(snmp_health_admission_with_opt_in($admission,'lldp_topology_enabled',[1,2]));
    $setSnmp(array_replace($health,['lldp_topology_enabled'=>true]));
    ox_t('LLDP with its own opt-in keeps the health gate open while port listing stays off',
        snmp_foundation_settings()['polling_enabled']===true&&snmp_lldp_enabled()&&!snmp_interfaces_enabled()
        &&snmp_lldp_runtime_ready(null,$pdo)&&!snmp_interface_runtime_ready(null,$pdo)
        &&!snmp_health_monitoring_gate_status_current()['blocked']
        &&snmp_interface_claim($pdo,10,$lClock)['status']==='disabled'
        &&snmp_lldp_client_runtime_device_ids($pdo,1,11)===[1,2]);
    $lldpReport=static fn(array$lease,array$material):array=>[
        'kind'=>MP_SNMP_LLDP_REPORT_KIND,'run_id'=>(int)$material['run_id'],'profile_id'=>(int)$lease['profile_id'],
        'device_id'=>(int)$lease['target']['device_id'],'generation'=>(int)$lease['generation'],
        'lease_token'=>(string)$lease['lease_token'],'status'=>'completed','failure_code'=>'none','sys_uptime_ticks'=>100000,
        'remote_table_change_ticks'=>90000,'local_chassis_id_subtype'=>4,'local_chassis_id_hex'=>'aabbccddeeff',
        'is_truncated'=>false,'neighbors'=>[[
            'local_port_num'=>7,'local_port_id_subtype'=>5,'local_port_id_hex'=>'65746831','local_port_desc'=>'Uplink',
            'remote_chassis_id_subtype'=>4,'remote_chassis_id_hex'=>'112233445566',
            'remote_port_id_subtype'=>5,'remote_port_id_hex'=>'65746830','remote_port_desc'=>'eth0',
            'remote_system_name'=>'neighbor-one','remote_system_desc'=>'bounded fixture',
            'remote_capabilities_supported'=>'14','remote_capabilities_enabled'=>'14']]];
    $completeHealth=static function(array$claim)use($pdo,$bearer,$healthReport):bool{
        $material=snmp_health_materialize_assignment($pdo,10,$bearer,$claim['lease']);
        $stored=snmp_health_ingest_report($pdo,10,$healthReport($claim['lease'],$material));
        $released=snmp_collector_release($pdo,10,(string)$claim['lease']['lease_token'],(int)$claim['lease']['generation']);
        return($stored['status']??'')==='stored'&&($released['status']??'')==='released';
    };
    $h4=snmp_health_claim($pdo,10,$lClock);
    $l1=snmp_lldp_claim($pdo,10,$lClock);$l1Lease=$l1['lease']??[];
    ox_t('an LLDP claim slots in beside health on the profile health is not holding',
        ($h4['status']??'')==='assigned'&&(int)$h4['lease']['profile_id']===2
        &&($l1['status']??'')==='assigned'&&(int)$l1Lease['profile_id']===3&&(int)$l1Lease['target']['device_id']===2
        &&snmp_health_claim($pdo,10,$lClock)['status']==='no_assignment');
    $h4Done=$completeHealth($h4);
    $l1Material=snmp_lldp_materialize_assignment($pdo,10,$bearer,$l1Lease,null,null,$lClock);
    $staleLldp=$lldpReport($l1Lease,$l1Material);$staleLldp['generation']=(int)$l1Lease['generation']-1;
    $crossLldpRenew=snmp_lldp_renew($pdo,10,(string)$h4['lease']['lease_token'],(int)$l1Lease['generation'],$lClock);
    ox_t('generation fencing holds across health and LLDP work',
        $h4Done&&empty($crossLldpRenew['matched'])
        &&ox_throws(static fn()=>snmp_lldp_ingest_report($pdo,10,$staleLldp,null,$lClock))
        &&(snmp_health_pilot_renew($pdo,10,(string)$l1Lease['lease_token'],(int)$l1Lease['generation'])['status']??'')!=='renewed');
    $l1Stored=snmp_lldp_ingest_report($pdo,10,$lldpReport($l1Lease,$l1Material),null,$lClock);
    $l1Released=snmp_lldp_release($pdo,10,(string)$l1Lease['lease_token'],(int)$l1Lease['generation']);
    $h5=snmp_health_claim($pdo,10,$lClock);
    ox_t('health keeps claiming due devices between LLDP generations',
        ($l1Stored['status']??'')==='stored'&&($l1Released['status']??'')==='released'
        &&($h5['status']??'')==='assigned'&&$completeHealth($h5));
    $l2=snmp_lldp_claim($pdo,10,$lClock);$l2Lease=$l2['lease']??[];
    $l2Material=snmp_lldp_materialize_assignment($pdo,10,$bearer,$l2Lease,null,null,$lClock);
    $lAcquired=new DateTimeImmutable((string)$leaseOf($pdo,(int)$l2Lease['profile_id'])['lease_acquired_at'],new DateTimeZone('UTC'));
    $lRenew=static fn(int$after):array=>snmp_lldp_renew($pdo,10,(string)$l2Lease['lease_token'],(int)$l2Lease['generation'],
        $lAcquired->modify('+'.$after.' seconds'));
    $lr100=$lRenew(100);$lr250=$lRenew(250);$lr301=$lRenew(301);
    $lCap=$lAcquired->modify('+'.MP_SNMP_LLDP_MAX_LEASE_SEC.' seconds')->format('Y-m-d H:i:s');
    ox_t('renewal can never stretch an LLDP lease past its total cap',
        ($l2['status']??'')==='assigned'&&(int)$l2Lease['target']['device_id']===1
        &&($lr100['status']??'')==='renewed'&&($lr250['status']??'')==='renewed'&&($lr250['expires_at']??'')===$lCap
        &&($lr301['status']??'')==='expired'
        &&$pdo->query('SELECT run_status FROM network_lldp_runs WHERE id='.(int)$l2Material['run_id'])->fetchColumn()==='cancelled');
    $lOff=$now->modify('+6000 seconds');
    $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$lOff->format('Y-m-d H:i:s')]);
    $l3=snmp_lldp_claim($pdo,10,$lOff);$l3Lease=$l3['lease']??[];
    $l3Material=snmp_lldp_materialize_assignment($pdo,10,$bearer,$l3Lease,null,null,$lOff);
    $setSnmp($health);
    $lldpDisabled=snmp_health_extra_db_disable($pdo,$spec,'lldp_topology_enabled');
    $writeState($admission);
    $h6=snmp_health_claim($pdo,10,$lOff);
    ox_t('turning LLDP off cancels only LLDP work and health still claims',
        ($l3['status']??'')==='assigned'&&$lldpDisabled===['runs_cancelled'=>1,'leases_cleared'=>1]
        &&$pdo->query('SELECT run_status FROM network_lldp_runs WHERE id='.(int)$l3Material['run_id'])->fetchColumn()==='cancelled'
        &&!snmp_lldp_enabled()&&snmp_lldp_claim($pdo,10,$lOff)['status']==='disabled'
        &&snmp_foundation_settings()['polling_enabled']===true&&($h6['status']??'')==='assigned'&&$completeHealth($h6)
        &&snmp_lldp_client_runtime_device_ids($pdo,1,11)===[]);

    /* 6b. Network scanning scope read from the real root-owned admission file. */
    $scanClock=$now->modify('+8000 seconds');$scanAt=static fn(int$sec):string=>$scanClock->modify("+$sec seconds")->format('Y-m-d H:i:s');
    $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$scanAt(0)]);
    $pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=? WHERE tenant_id=1 AND device_id IN (1,2)')->execute([$scanAt(600)]);
    $pdo->exec("INSERT INTO network_scan_profiles
        (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)
        VALUES(5,1,11,111,7,'scan-lan',JSON_ARRAY('192.168.0.0/24'),'v3_only',360,300,256,1)");
    $pdo->exec("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(9,1,5,10,'primary',1,1)");
    $scanSettings=array_replace($health,['discovery_enabled'=>true,'polling_enabled'=>false]);
    $noOptIn=snmp_discovery_scope_runtime(1,11,10);
    $noOptInClaim=snmp_collector_claim($pdo,10,$scanClock,$scanSettings,$noOptIn);
    $writeState(array_replace($admission,['discovery_profile_ids'=>[5]]));
    $legacyScope=snmp_discovery_scope_runtime(1,11,10);
    $writeState($admission);
    ox_t('the runtime scope reads the trusted admission: consent-restricted beside health devices 1 and 2, legacy opt-in or not',
        $noOptIn===snmp_discovery_scope_consented([2,3],[1,2])&&$legacyScope===$noOptIn&&$noOptIn['restricted']===true
        &&($noOptInClaim['status']??'')==='no_assignment');
    ox_t('another tenant or client gets no health clearance; another collector of the admitted client gets the same clearance plus the admission collector\'s busy check',
        snmp_discovery_scope_runtime(2,11,10)===snmp_discovery_scope_consented([],[])
        &&snmp_discovery_scope_runtime(1,12,10)===snmp_discovery_scope_consented([2,3],[])
        &&snmp_discovery_scope_runtime(1,11,11)===snmp_discovery_scope_consented([2,3],[1,2],[10]));
    /* The production path end to end: config file through the request path's global, root-owned
       admission WITHOUT any opt-in, no explicit settings or scope anywhere. */
    $setSnmp(array_replace($health,['discovery_enabled'=>true]));
    $healthBeside=snmp_health_runtime_ready(null,$pdo);
    $noConsent=snmp_collector_claim($pdo,10,$scanClock);
    require_once $root.'/portal/lib/snmp_discovery_consent.php';snmp_discovery_consent_record($pdo,1,11,5,1,'ALLOW_NETWORK_SCAN');
    $scanClaim=snmp_collector_claim($pdo,10,$scanClock);
    ox_t('through the config file and the real admission without an opt-in, scanning runs beside health: consent first, then profile 5 only',
        $healthBeside&&!snmp_health_monitoring_gate_status_current()['blocked']&&($noConsent['status']??'')==='no_assignment'
        &&($scanClaim['status']??'')==='assigned'&&(int)($scanClaim['lease']['profile_id']??0)===5
        &&($scanClaim['lease']['limits']['max_concurrency']??0)===8);
    /* A full health cycle while the scan lease on profile 5 is held, all through the production path:
       claim, materialize and report. Samples are written, next_poll_at advances, the scan lease is untouched. */
    $scanLease=static fn():array|false=>$pdo->query('SELECT lease_owner_agent_id,lease_token_hash,lease_generation,lease_acquired_at,lease_expires_at
        FROM network_scan_profiles WHERE tenant_id=1 AND id=5')->fetch();
    $scanBefore=$scanLease();
    $pdo->exec("UPDATE network_device_poll_state SET last_attempt_at=UTC_TIMESTAMP()-INTERVAL 10 MINUTE,
        last_success_at=IF(last_success_at IS NULL,NULL,UTC_TIMESTAMP()-INTERVAL 10 MINUTE),
        last_failure_at=IF(last_failure_at IS NULL,NULL,UTC_TIMESTAMP()-INTERVAL 11 MINUTE),
        next_poll_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE tenant_id=1 AND device_id IN (1,2)");
    $samplesBefore=(int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id=1')->fetchColumn();
    $hc=snmp_health_claim($pdo,10);$hcLease=$hc['lease']??[];
    $hm=($hc['status']??'')==='assigned'?snmp_health_materialize_assignment($pdo,10,$bearer,$hcLease):[];
    /* The agent renews mid-run, exactly as /api/snmp_collector.php calls it: no explicit settings.
       Production 2026-11-15: this renewal read the switch through the hermetic path, saw discovery
       on without a scope, and cancelled its own run with 0 targets every minute. */
    $hr=$hm===[]?[]:snmp_health_pilot_renew($pdo,10,(string)$hcLease['lease_token'],(int)$hcLease['generation']);
    $runAfterRenew=$hm===[]?'':(string)$pdo->query('SELECT run_status FROM network_poll_runs WHERE id='.(int)$hm['run_id'])->fetchColumn();
    ox_t('with scanning on, a mid-run health renewal through the production path renews and keeps the run running',
        ($hr['status']??'')==='renewed'&&$runAfterRenew==='running');
    $hs=$hm!==[]?snmp_health_ingest_report($pdo,10,$healthReport($hcLease,$hm)):[];
    $polled=array_map(static fn(array$t):int=>(int)$t['device_id'],$hcLease['targets']??[]);
    $nextAfter=$polled===[]?[]:$pdo->query('SELECT next_poll_at FROM network_device_poll_state WHERE tenant_id=1 AND device_id IN ('
        .implode(',',$polled).')')->fetchAll(PDO::FETCH_COLUMN);
    $nowDb=(string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
    ox_t('a full health cycle runs while a scan lease is held: samples written, next poll advanced, scan lease untouched',
        ($hc['status']??'')==='assigned'&&$polled!==[]&&$hs!==[]
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id=1')->fetchColumn()>$samplesBefore
        &&$nextAfter!==[]&&min($nextAfter)>$nowDb&&$scanLease()===$scanBefore&&$scanBefore['lease_owner_agent_id']!==null);
    if(($hcLease['lease_token']??'')!=='')snmp_collector_release($pdo,10,(string)$hcLease['lease_token'],(int)$hcLease['generation']);
    if(($scanClaim['status']??'')==='assigned')snmp_collector_release($pdo,10,(string)$scanClaim['lease']['lease_token'],(int)$scanClaim['lease']['generation']);
    /* Revoke the consent while the literal stays on: scanning stops, health stays admitted and the gate open. */
    snmp_discovery_consent_revoke($pdo,1,11,5,1);
    $closed=snmp_collector_claim($pdo,10,$scanClock);$healthOpen=snmp_health_runtime_ready(null,$pdo);
    $openGate=snmp_health_monitoring_gate_status_current();
    ox_t('revoking the consent with the literal on stops the scan, while health stays admitted and the gate open',
        ($closed['status']??'')==='no_assignment'&&$healthOpen===true&&$openGate['blocked']===false);
    $setSnmp($health);
    $pdo->exec('UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=1 AND id=9');
    $pdo->exec('UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=1 AND id=5');

    /* 6c. Another client scans while RPM's health, port listing and link mapping all keep running on
       agent 10, through the real config file and admission. Client 12 has its own collector (agent
       20 on 10.0.0.0/24), its own authPriv credential and its own consent; it needs no health admission. */
    $c6=$now->modify('+8500 seconds');
    $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(12,1)');$pdo->exec('INSERT INTO sites(id,client_id)VALUES(112,12)');
    $pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json,local_ip)
        VALUES(20,1,12,112,'Microsoft Windows 11','1.26.24',UTC_TIMESTAMP(),'[\"snmp_collector\"]','10.0.0.20')")->execute();
    $pdo->prepare("INSERT INTO network_credentials
        (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)
        VALUES(8,1,12,'client12-v3','v3','auth_priv','readonly','sha1','aes128',?,1,1)")
        ->execute([snmp_secret_encrypt('{"auth_secret":"fixture-a","privacy_secret":"fixture-p"}',$master,1,12,'v3',1)]);
    $pdo->exec("INSERT INTO network_scan_profiles
        (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)
        VALUES(6,1,12,112,8,'client12-lan',JSON_ARRAY('10.0.0.0/24'),'v3_only',360,300,256,1)");
    $pdo->exec("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(10,1,6,20,'primary',1,1)");
    /* Client 12 scans three networks (Device scan for more VLANs): its own and two routed ones near
       it, each its own profile and lease, all under one typed permission. */
    foreach([[13,11,'10.0.1.0/24'],[14,12,'10.0.2.0/24']]as[$pid,$cid,$cidr]){
        $pdo->prepare("INSERT INTO network_scan_profiles
            (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled,created_by)
            VALUES(?,1,12,NULL,8,?,JSON_ARRAY(?),'v3_only',360,300,256,1,1)")->execute([$pid,'Device scan '.$cidr,$cidr]);
        $pdo->prepare("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(?,1,?,20,'primary',1,1)")->execute([$cid,$pid]);
    }
    $multi='SCAN 10.0.0.0/24 10.0.1.0/24 ROUTED 10.0.2.0/24 ROUTED';
    foreach([6,13,14]as$pid)snmp_discovery_consent_record($pdo,1,12,$pid,1,$multi);
    $writeState(snmp_health_admission_with_opt_in(snmp_health_admission_with_opt_in($admission,'interfaces_enabled',[1]),
        'lldp_topology_enabled',[2]));
    $setSnmp(array_replace($health,['discovery_enabled'=>true,'interfaces_enabled'=>true,'lldp_topology_enabled'=>true]));
    $otherScan=snmp_collector_claim($pdo,20);
    $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$c6->format('Y-m-d H:i:s')]);
    $pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=? WHERE tenant_id=1 AND device_id IN (1,2)')
        ->execute([$c6->modify('-60 seconds')->format('Y-m-d H:i:s')]);
    $h7=snmp_health_claim($pdo,10,$c6);$h7Done=($h7['status']??'')==='assigned'&&$completeHealth($h7);
    /* Port listing and link mapping also renew mid-run through the production path, with scanning on. */
    $i7=snmp_interface_claim($pdo,10,$c6);$i7Renew=[];
    if(($i7['status']??'')==='assigned'){
        snmp_interface_materialize_assignment($pdo,10,$bearer,$i7['lease'],null,null,$c6);
        $i7Renew=snmp_interface_renew($pdo,10,(string)$i7['lease']['lease_token'],(int)$i7['lease']['generation'],$c6->modify('+30 seconds'));
        snmp_interface_release($pdo,10,(string)$i7['lease']['lease_token'],(int)$i7['lease']['generation']);
    }
    $l7=snmp_lldp_claim($pdo,10,$c6);$l7Renew=[];
    if(($l7['status']??'')==='assigned'){
        snmp_lldp_materialize_assignment($pdo,10,$bearer,$l7['lease'],null,null,$c6);
        $l7Renew=snmp_lldp_renew($pdo,10,(string)$l7['lease']['lease_token'],(int)$l7['lease']['generation'],$c6->modify('+30 seconds'));
        snmp_lldp_release($pdo,10,(string)$l7['lease']['lease_token'],(int)$l7['lease']['generation']);
    }
    ox_t('with scanning on, port listing and link mapping renew mid-run through the production path',
        ($i7Renew['status']??'')==='renewed'&&($l7Renew['status']??'')==='renewed');
    $gate7=snmp_health_monitoring_gate_status_current();
    ox_t('while another client scans, RPM health polls, port listing and link mapping all keep running on agent 10',
        ($otherScan['status']??'')==='assigned'&&(int)($otherScan['lease']['profile_id']??0)===6
        &&(int)($otherScan['lease']['client_id']??0)===12&&$h7Done
        &&($i7['status']??'')==='assigned'&&(int)$i7['lease']['target']['device_id']===1
        &&($l7['status']??'')==='assigned'&&(int)$l7['lease']['target']['device_id']===2
        &&$gate7['blocked']===false);
    $renew7=snmp_collector_renew($pdo,20,(string)($otherScan['lease']['lease_token']??''),null,null,(int)($otherScan['lease']['generation']??0));
    snmp_discovery_consent_revoke($pdo,1,12,6,1);
    $renewRevoked=snmp_collector_renew($pdo,20,(string)($otherScan['lease']['lease_token']??''),null,null,(int)($otherScan['lease']['generation']??0));
    ox_t('the other client\'s scan renews while its consent holds and stops once revoked, with health untouched',
        ($renew7['status']??'')==='renewed'&&($renewRevoked['status']??'')==='invalid_lease'
        &&snmp_health_runtime_ready(null,$pdo)===true);
    /* Its routed networks (ROUTED in the typed permission) are scanned too, one per lease, and renew
       through the production path. */
    $routedScan=snmp_collector_claim($pdo,20);
    $routedRenew=($routedScan['status']??'')==='assigned'
        ?snmp_collector_renew($pdo,20,(string)$routedScan['lease']['lease_token'],null,null,(int)$routedScan['lease']['generation']):[];
    ox_t('the other client\'s routed network is scanned on its own lease and renews through the production path, with health untouched',
        ($routedScan['status']??'')==='assigned'&&(int)$routedScan['lease']['profile_id']===13&&$routedScan['lease']['cidrs']===['10.0.1.0/24']
        &&($routedRenew['status']??'')==='renewed'&&snmp_health_runtime_ready(null,$pdo)===true
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE id IN (2,3) AND lease_owner_agent_id=20')->fetchColumn()===0);
    if(($routedScan['status']??'')==='assigned')snmp_collector_release($pdo,20,(string)$routedScan['lease']['lease_token'],(int)$routedScan['lease']['generation']);
    foreach([13,14]as$pid)snmp_discovery_consent_revoke($pdo,1,12,$pid,1);
    $writeState($admission);$setSnmp($health);
    $pdo->exec('UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=1 AND id IN (10,11,12)');
    $pdo->exec('UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=1 AND id IN (6,13,14)');

    /* 6d. RPM's health is unchanged by scan networks on its own collector. Through the real config
       file and admission, with scanning on: no consent, then one, then six consented networks on
       agent 10 (its own network and five routed ones). Each time a full health cycle runs (claim,
       materialize, a mid-run renewal, report) while any scan lease is held, a scan never starts
       while health is due, one network at a time is scanned and renews, and no health lease is a scan's. */
    $setSnmp(array_replace($health,['discovery_enabled'=>true]));
    $nets=['192.168.0.0/24','192.168.1.0/24','192.168.2.0/24','192.168.3.0/24','192.168.4.0/24','192.168.5.0/24'];
    foreach($nets as$i=>$cidr){
        $pdo->prepare("INSERT INTO network_scan_profiles
            (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled,created_by)
            VALUES(?,1,11,NULL,7,?,JSON_ARRAY(?),'v3_only',360,300,256,1,1)")->execute([15+$i,$i===0?'Device scan':'Device scan '.$cidr,$cidr]);
        $pdo->prepare("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(?,1,?,10,'primary',1,1)")
            ->execute([15+$i,15+$i]);
    }
    $dueHealth=static fn():int=>(int)$pdo->query('SELECT COUNT(*) FROM network_device_poll_state WHERE tenant_id=1 AND device_id IN (1,2) AND next_poll_at<=UTC_TIMESTAMP()')->fetchColumn();
    $healthCycle=static function()use($pdo,$bearer,$healthReport,$dueHealth):bool{
        $pdo->exec("UPDATE network_device_poll_state SET last_attempt_at=UTC_TIMESTAMP()-INTERVAL 10 MINUTE,
            last_success_at=IF(last_success_at IS NULL,NULL,UTC_TIMESTAMP()-INTERVAL 10 MINUTE),
            last_failure_at=IF(last_failure_at IS NULL,NULL,UTC_TIMESTAMP()-INTERVAL 11 MINUTE),
            next_poll_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE tenant_id=1 AND device_id IN (1,2)");
        $ok=true;$rounds=0;
        while($dueHealth()>0&&$rounds<2){
            $rounds++;$claim=snmp_health_claim($pdo,10);if(($claim['status']??'')!=='assigned')return false;
            $material=snmp_health_materialize_assignment($pdo,10,$bearer,$claim['lease']);
            $renewed=snmp_health_pilot_renew($pdo,10,(string)$claim['lease']['lease_token'],(int)$claim['lease']['generation']);
            $running=(string)$pdo->query('SELECT run_status FROM network_poll_runs WHERE id='.(int)$material['run_id'])->fetchColumn();
            $stored=snmp_health_ingest_report($pdo,10,$healthReport($claim['lease'],$material));
            snmp_collector_release($pdo,10,(string)$claim['lease']['lease_token'],(int)$claim['lease']['generation']);
            $ok=$ok&&($renewed['status']??'')==='renewed'&&$running==='running'&&$stored!==[];
        }
        return$ok&&$rounds>0&&$dueHealth()===0;
    };
    $scanWhen=static function(int$nextPollSec)use($pdo):array{
        $pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=UTC_TIMESTAMP()+INTERVAL ? SECOND WHERE tenant_id=1 AND device_id IN (1,2)')->execute([$nextPollSec]);
        return snmp_collector_claim($pdo,10);
    };
    $pdo->prepare('UPDATE agents SET last_seen_at=UTC_TIMESTAMP()+INTERVAL 60 SECOND WHERE id=10')->execute();
    $cases=[];
    foreach(['none'=>[],'one'=>[15],'six'=>[15,16,17,18,19,20]]as$case=>$consented){
        foreach($consented as$pid)snmp_discovery_consent_record($pdo,1,11,$pid,1,$pid===15?'SCAN 192.168.0.0/24':'SCAN '.$nets[$pid-15].' ROUTED');
        $pdo->exec('DELETE FROM network_scan_runs WHERE tenant_id=1 AND collector_agent_id=10');
        $whileDue=$scanWhen(60);$scan=$scanWhen(600);$cycle=$healthCycle();
        $scanRenew=($scan['status']??'')==='assigned'
            ?snmp_collector_renew($pdo,10,(string)$scan['lease']['lease_token'],null,null,(int)$scan['lease']['generation']):[];
        if(($scan['status']??'')==='assigned')snmp_collector_release($pdo,10,(string)$scan['lease']['lease_token'],(int)$scan['lease']['generation']);
        $cases[$case]=['due'=>$whileDue['status']??'','scan'=>$scan['status']??'','profile'=>(int)($scan['lease']['profile_id']??0),
            'cidrs'=>$scan['lease']['cidrs']??[],'renew'=>$scanRenew['status']??'','cycle'=>$cycle,
            'health_leases'=>(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE id IN (2,3) AND lease_owner_agent_id IS NOT NULL')->fetchColumn(),
            'gate_open'=>snmp_health_monitoring_gate_status_current()['blocked']===false&&snmp_health_runtime_ready(null,$pdo)===true];
    }
    ox_t('with scanning on and no consent, a full health cycle with its mid-run renewal runs as before and nothing is scanned',
        $cases['none']['due']==='no_assignment'&&$cases['none']['scan']==='no_assignment'&&$cases['none']['cycle']
        &&$cases['none']['health_leases']===0&&$cases['none']['gate_open']);
    /* The production shape: RPM's health /32s (profiles 2 and 3) sit inside its Device scan /24 (profile 15). */
    ox_t('with one consented network on agent 10 holding its health /32s, health runs exactly the same while the scan lease is held, and the scan waits while health is due',
        $cases['one']['due']==='no_assignment'&&$cases['one']['scan']==='assigned'&&$cases['one']['profile']===15&&$cases['one']['cidrs']===['192.168.0.0/24']
        &&$cases['one']['renew']==='renewed'&&$cases['one']['cycle']&&$cases['one']['health_leases']===0&&$cases['one']['gate_open']);
    ox_t('with six consented networks on agent 10 (its own and five routed), health runs exactly the same and one network is scanned at a time',
        $cases['six']['due']==='no_assignment'&&$cases['six']['scan']==='assigned'&&$cases['six']['profile']===15&&$cases['six']['cidrs']===['192.168.0.0/24']
        &&$cases['six']['renew']==='renewed'&&$cases['six']['cycle']&&$cases['six']['health_leases']===0&&$cases['six']['gate_open']
        &&($scanWhen(600)['status']??'')==='assigned');
    $pdo->exec('UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
        WHERE tenant_id=1 AND id BETWEEN 15 AND 20');
    foreach(range(15,20)as$pid)snmp_discovery_consent_revoke($pdo,1,11,$pid,1);
    $pdo->exec('UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=1 AND id BETWEEN 15 AND 20');
    $pdo->exec('UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=1 AND id BETWEEN 15 AND 20');
    $setSnmp($health);


    /* 6e. The actual extra controller and production gates: notifications beside health. */
    define('MP_SNMP_HEALTH_PILOT_CLI_PURE_TESTS',true);
    if(!mkdir($root.'/portal/cron',0700)||!copy($portal.'/cron/snmp_health_pilot.php',$root.'/portal/cron/snmp_health_pilot.php'))
        throw new RuntimeException('fixture controller copy failed');
    require_once $root.'/portal/cron/snmp_health_pilot.php';
    $writeState($admission);$config['alerts']['enabled']=true;$setSnmp($health);
    $events=[];$failPublish=false;
    $io=['load'=>static fn():?array=>snmp_health_pilot_window_load(),
        'snapshot'=>static fn():array=>['source'=>file_get_contents($configPath)],
        'permitted'=>static fn():bool=>true,
        'state'=>static function(array$state)use($writeState,&$events):void{$events[]='state';$writeState($state);},
        'config'=>static function(string$switch,bool$expected,bool$desired,?array$snapshot)use($configPath,&$config,&$events,&$failPublish):void{
            $source=file_get_contents($configPath);
            if($snapshot!==null&&$source!==$snapshot['source'])throw new RuntimeException('fixture config changed');
            $next=snmp_health_pilot_config_extra_transition($source,$switch,$expected,$desired);
            if($next===null)throw new RuntimeException('fixture transition refused');
            file_put_contents($configPath,$next);$config=require $configPath;$GLOBALS['CONFIG']=$config;
            $events[]=$desired?'on':'off';
            if($desired&&$failPublish){$failPublish=false;throw new RuntimeException('injected publish failure');}
        }];
    $step=static function(string$mode,?array$scope=null)use($pdo,$spec,&$config,$io):array{
        return snmp_health_extra_apply($pdo,$scope??$spec,MP_SNMP_HEALTH_EXTRA_MODES[$mode],$config['network_snmp'],$io);
    };
    $one=$spec;$one['targets']=[$spec['targets'][0]];
    $two=$spec;$two['targets']=[$spec['targets'][1]];
    ox_t('rules cannot enable before the same devices have interface opt-ins',ox_throws(static fn()=>$step('enable-rules'))
        &&snmp_health_pilot_window_load()===$admission&&!$config['network_snmp']['rules_enabled']);
    $step('enable-interfaces');
    $before=snmp_health_pilot_window_load();$beforeConfig=file_get_contents($configPath);
    $pdo->exec('RENAME TABLE network_alert_deliveries TO held_alert_deliveries');
    try{$missing=ox_throws(static fn()=>$step('enable-alerts'));}
    finally{$pdo->exec('RENAME TABLE held_alert_deliveries TO network_alert_deliveries');}
    ox_t('missing alert schema refuses enable without touching config or admission',
        $missing&&snmp_health_pilot_window_load()===$before&&file_get_contents($configPath)===$beforeConfig);
    $pdo->exec('RENAME TABLE network_interface_metric_rollups TO held_interface_rollups');
    try{$missing=ox_throws(static fn()=>$step('enable-rules'));}
    finally{$pdo->exec('RENAME TABLE held_interface_rollups TO network_interface_metric_rollups');}
    ox_t('missing interface history refuses rules before mutation',
        $missing&&snmp_health_pilot_window_load()===$before&&file_get_contents($configPath)===$beforeConfig);
    $events=[];$failPublish=true;
    $failed=ox_throws(static fn()=>$step('enable-alerts',$one));
    ox_t('notification enable compensates config then admission after publication failure',
        $failed&&$events===['state','on','off','state']&&snmp_health_pilot_window_load()===$before
        &&file_get_contents($configPath)===$beforeConfig);
    $events=[];$aOn=$step('enable-alerts',$one);$rOn=$step('enable-rules',$two);
    $notificationAdmission=snmp_health_pilot_window_load();
    ox_t('enable alerts and rules records separate device opt-ins before each switch opens',
        $aOn['ok']&&$rOn['ok']&&$events===['state','on','state','on']
        &&$notificationAdmission['alerts_device_ids']===[1]&&$notificationAdmission['rules_device_ids']===[2]
        &&isset($notificationAdmission['alerts_started_at'],$notificationAdmission['rules_started_at'])
        &&snmp_health_admission_core($notificationAdmission)===snmp_health_admission_core($admission)
        &&snmp_foundation_settings()['polling_enabled']&&!snmp_health_monitoring_gate_status_current()['blocked']);
    ox_t('disabling interfaces under rules is refused before any mutation',
        ox_throws(static fn()=>$step('disable-interfaces'))&&$config['network_snmp']['interfaces_enabled']);
    ox_t('another client cannot change the opt-ins',
        ox_throws(static fn()=>$step('disable-alerts',array_replace($spec,['client_id'=>12]))));
    $pdo->exec('INSERT INTO network_alert_policies(tenant_id,device_id,is_enabled) VALUES(1,1,1),(1,2,1)');
    $pdo->exec("UPDATE network_device_poll_state SET current_status='unreachable',consecutive_failures=100,
        last_failure_code='timeout',last_attempt_at=UTC_TIMESTAMP(),last_failure_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND device_id IN(1,2)");
    $alertCounts=[];$notificationClock=$now->modify('+10000 seconds');
    for($round=0;$round<3;$round++){
        $at=$notificationClock->modify('+'.($round*60).' seconds');
        $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$at->format('Y-m-d H:i:s')]);
        $pdo->prepare('UPDATE network_device_poll_state SET next_poll_at=? WHERE tenant_id=1 AND device_id IN(1,2)')
            ->execute([$at->modify('-1 second')->format('Y-m-d H:i:s')]);
        $seen=[];
        for($device=0;$device<2;$device++){
            $claim=snmp_health_claim($pdo,10,$at);$lease=$claim['lease'];
            $material=snmp_health_materialize_assignment($pdo,10,$bearer,$lease);
            // Materialization uses DB NOW(); advance only this synthetic run to the test clock.
            $pdo->prepare('UPDATE network_poll_runs SET scheduled_at=?,started_at=? WHERE tenant_id=1 AND id=?')
                ->execute([$at->format('Y-m-d H:i:s'),$at->format('Y-m-d H:i:s'),$material['run_id']]);
            $renew=snmp_health_pilot_renew($pdo,10,$lease['lease_token'],$lease['generation'],$at);
            $report=$healthReport($lease,$material);$report['status']='failed';$report['targets_reachable']=0;
            foreach($report['results']as&$result){$result['status']='failed';$result['failure_code']='timeout';
                $result['sys_uptime_ticks']=null;$result['response_ms']=null;$seen[]=$result['device_id'];}unset($result);
            $stored=snmp_health_ingest_report($pdo,10,$report,null,$at);
            ox_t('health claim/materialize/renew/report continues with both notifications on, round '.$round.' target '.$device,
                $renew['status']==='renewed'&&$stored['status']==='stored');
            snmp_collector_release($pdo,10,$lease['lease_token'],$lease['generation']);
        }
        sort($seen);ox_t('both admitted health devices still poll, round '.$round,$seen===[1,2]);
        $alertCounts[]=(int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn();
    }
    ox_t('old failures cause no opt-in burst: only three new failures open, only for the alerts-opted device',
        $alertCounts===[0,0,1]&&(int)$pdo->query('SELECT device_id FROM network_alerts')->fetchColumn()===1);
    /* Policies already have exact interfaces from earlier real reports. Only device 2 opts in. */
    $pdo->exec("INSERT INTO network_rule_policies(tenant_id,device_id,if_index,rule_kind,direction,severity,sustain_count,clear_count,is_enabled)
        VALUES(1,1,1,'link_down','any','warning',2,2,1),(1,2,1,'link_down','any','warning',2,2,1)");
    $pdo->exec("INSERT INTO network_devices(id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name)
        VALUES(9001,1,12,112,6,REPEAT('9',64),'provisional_ip','other-client-switch')");
    $pdo->beginTransaction();
    $otherClientAlert=snmp_network_alert_transition($pdo,1,6,9001,999,'degraded','unreachable',100,'timeout',
        $notificationClock->format('Y-m-d H:i:s'),true);
    $otherClientRule=snmp_network_rules_evaluate_device($pdo,1,9001,999,$notificationClock->format('Y-m-d H:i:s'),true);
    $oldRun=(int)$pdo->query('SELECT MIN(id) FROM network_poll_runs WHERE tenant_id=1 AND profile_id=2')->fetchColumn();
    $oldAlert=snmp_network_alert_transition($pdo,1,2,1,$oldRun,'degraded','unreachable',100,'timeout',
        $notificationClock->format('Y-m-d H:i:s'),true);
    $excludedUnknown=snmp_network_rules_mark_device_unknown($pdo,1,1,999,$notificationClock->format('Y-m-d H:i:s'));
    $excludedAlert=snmp_network_alert_transition($pdo,1,3,2,999,'degraded','unreachable',100,'timeout',
        $notificationClock->format('Y-m-d H:i:s'),true);
    $excludedRule=snmp_network_rules_evaluate_device($pdo,1,1,999,$notificationClock->format('Y-m-d H:i:s'),true);
    $pdo->commit();
    tenant_unbind();tenant_bind(2);$pdo->beginTransaction();
    $foreignAlert=snmp_network_alert_transition($pdo,2,2,1,999,'degraded','unreachable',100,'timeout',
        $notificationClock->format('Y-m-d H:i:s'),true);
    $foreignRule=snmp_network_rules_evaluate_device($pdo,2,2,999,$notificationClock->format('Y-m-d H:i:s'),true);
    $pdo->rollBack();tenant_unbind();tenant_bind(1);
    ox_t('non-opted devices and another tenant are never evaluated or given rule state',
        $excludedAlert==='disabled'&&$foreignAlert==='disabled'&&$excludedRule['evaluated']===0&&$foreignRule['evaluated']===0
        &&$otherClientAlert==='disabled'&&$otherClientRule['evaluated']===0&&$oldAlert==='disabled'&&$excludedUnknown===0
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_states')->fetchColumn()===0);
    /* Current link evidence after the cutoff warms its own streak, ignoring an earlier rule state. */
    $rulePolicy=(int)$pdo->query('SELECT id FROM network_rule_policies WHERE device_id=2')->fetchColumn();
    $previousRun=(int)$pdo->query('SELECT MAX(id) FROM network_interface_runs WHERE device_id=2')->fetchColumn();
    $pdo->prepare("INSERT INTO network_rule_states(tenant_id,policy_id,device_id,if_index,last_interface_run_id,
        condition_state,breach_streak,clear_streak,observed_value,last_evaluated_at)
        VALUES(1,?,2,1,?,'breach',12,0,1,?)")->execute([$rulePolicy,$previousRun,$now->modify('-1 hour')->format('Y-m-d H:i:s')]);
    $ruleOpens=[];
    for($round=0;$round<2;$round++){
        $at=$notificationClock->modify('+'.(200+$round).' seconds');$stamp=$at->format('Y-m-d H:i:s');
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO network_interface_runs(tenant_id,profile_id,device_id,collector_agent_id,lease_generation,scheduled_at,started_at)
            VALUES(1,3,2,10,?,?,?)")->execute([9000+$round,$stamp,$stamp]);$run=(int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE network_interfaces SET last_interface_run_id=?,admin_status='up',oper_status='down',is_present=1
            WHERE tenant_id=1 AND device_id=2 AND if_index=1")->execute([$run]);
        $evaluated=snmp_network_rules_evaluate_device($pdo,1,2,$run,$stamp,true,null,$at);$ruleOpens[]=$evaluated['opened'];
        $pdo->prepare("UPDATE network_interface_runs SET run_status='completed',interface_count=1,sys_uptime_ticks=5000,
            report_hash=?,observed_at=?,finished_at=? WHERE id=?")->execute([hash('sha256','rule-'.$round),$stamp,$stamp,$run]);
        $pdo->commit();
    }
    ox_t('rule streak starts fresh after opt-in despite an old breach streak',
        $ruleOpens===[0,1]&&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_alerts WHERE device_id=2')->fetchColumn()===1);
    $alertId=(int)$pdo->query('SELECT id FROM network_alerts WHERE device_id=1')->fetchColumn();
    $pdo->exec("INSERT INTO network_alert_deliveries(tenant_id,network_alert_id,event,channel,target,status)
        VALUES(1,$alertId,'open','email','nobody@example.test','pending')");
    ox_t('current admitted delivery is eligible before disable',
        snmp_network_delivery_admitted($pdo,1,$alertId,'open',false,null,$notificationClock->modify('+300 seconds')));
    $events=[];$offRules=$step('disable-rules');$offAlerts=$step('disable-alerts');
    ox_t('disable closes each switch before removing its opt-in, skips pending mail, and leaves health on',
        $offRules['ok']&&$offAlerts['ok']&&$events===['off','state','off','state']
        &&!isset(snmp_health_pilot_window_load()['alerts_device_ids'])&&!isset(snmp_health_pilot_window_load()['rules_device_ids'])
        &&$pdo->query('SELECT status FROM network_alert_deliveries')->fetchColumn()==='skipped'
        &&snmp_foundation_settings()['polling_enabled']
        &&!snmp_network_delivery_admitted($pdo,1,$alertId,'open',false));
    $step('disable-interfaces');$config['alerts']['enabled']=false;$setSnmp($health);$writeState($admission);

    /* 7. Stop cancels interface and LLDP runs on the ongoing kind. */
    /* Past 6c's interface (15 min) and link-mapping (1 h) runs, so both are due again here. */
    $stopClock=$now->modify('+12500 seconds');
    $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=10')->execute([$stopClock->format('Y-m-d H:i:s')]);
    $writeState(snmp_health_admission_with_opt_in(snmp_health_admission_with_opt_in($admission,'interfaces_enabled',[1]),
        'lldp_topology_enabled',[2]));
    $setSnmp(array_replace($health,['interfaces_enabled'=>true,'lldp_topology_enabled'=>true]));
    $i4=snmp_interface_claim($pdo,10,$stopClock);$i4Lease=$i4['lease']??[];
    $i4Material=snmp_interface_materialize_assignment($pdo,10,$bearer,$i4Lease,null,null,$stopClock);
    $l4=snmp_lldp_claim($pdo,10,$stopClock);$l4Lease=$l4['lease']??[];
    $l4Material=snmp_lldp_materialize_assignment($pdo,10,$bearer,$l4Lease,null,null,$stopClock);
    /* Another client is mid-scan when Stop runs: client 12's profile 6 holds a live scan lease and a running run. */
    $pdo->exec('UPDATE network_scan_profiles SET is_enabled=1 WHERE tenant_id=1 AND id=6');
    $pdo->exec('UPDATE network_collectors SET is_enabled=1 WHERE tenant_id=1 AND id=10');
    snmp_discovery_consent_record($pdo,1,12,6,1,'SCAN 10.0.0.0/24');
    $pdo->exec("UPDATE network_scan_profiles SET lease_owner_agent_id=20,lease_token_hash=REPEAT('s',64),lease_generation=lease_generation+1,
        lease_acquired_at=UTC_TIMESTAMP(),lease_renewed_at=UTC_TIMESTAMP(),lease_expires_at=UTC_TIMESTAMP()+INTERVAL 2 MINUTE WHERE tenant_id=1 AND id=6");
    $pdo->exec("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at)VALUES(1,6,20,'running',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    $otherRun=(int)$pdo->lastInsertId();
    /* Stop's database part through the same library call the cron Stop path makes, with a real
       Stop marker and the operation lock held, as the cron script holds them. */
    $stopToken=snmp_health_pilot_stop_marker_create();$opToken=snmp_health_pilot_operation_lock_acquire(0);
    $stopped=null;
    try{snmp_health_pilot_stop_database($pdo,$spec,snmp_health_admission_with_opt_in(snmp_health_admission_with_opt_in($admission,
        'interfaces_enabled',[1]),'lldp_topology_enabled',[2]),true,$stopToken,$opToken,$stopped);}
    finally{snmp_health_pilot_operation_lock_release($opToken);snmp_health_pilot_stop_marker_remove($stopToken);}
    ox_t('Stop cancels running interface and LLDP work on an ongoing admission and clears every health lease',
        ($i4['status']??'')==='assigned'&&(int)$i4Lease['target']['device_id']===1
        &&($l4['status']??'')==='assigned'&&(int)$l4Lease['target']['device_id']===2
        &&$stopped['interface_runs_cancelled']===1&&$stopped['lldp_runs_cancelled']===1
        &&$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$i4Material['run_id'])->fetchColumn()==='cancelled'
        &&$pdo->query('SELECT run_status FROM network_lldp_runs WHERE id='.(int)$l4Material['run_id'])->fetchColumn()==='cancelled'
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_scan_profiles WHERE id<>6 AND (is_enabled<>0 OR lease_owner_agent_id IS NOT NULL)')->fetchColumn()===0);
    ox_t('Stop through the real path also stops every other client\'s scan, after the credential-test cancel, and keeps its consent and rows',
        ($stopped['credential_test_tenants_visited']??0)===1&&($stopped['scans']['runs_cancelled']??0)===1&&($stopped['scans']['leases_cleared']??0)===1
        &&$pdo->query('SELECT run_status FROM network_scan_runs WHERE id='.$otherRun)->fetchColumn()==='cancelled'
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=6')->fetchColumn()===null
        &&(int)$pdo->query('SELECT is_enabled FROM network_scan_profiles WHERE id=6')->fetchColumn()===1
        &&snmp_discovery_consent_valid($pdo,1,12,6)&&array_keys($stopped)===array_values(array_unique(array_keys($stopped)))
        &&array_search('scans',array_keys($stopped),true)>array_search('credential_tests_cancelled',array_keys($stopped),true));
}catch(Throwable$e){
    fwrite(STDERR,get_class($e).': '.$e->getMessage().' @'.basename($e->getFile()).':'.$e->getLine()."\n");$fails++;
}finally{
    if(isset($admin)){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}}
}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
