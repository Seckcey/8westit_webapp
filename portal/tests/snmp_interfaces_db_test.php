<?php
/** Executed MySQL 8 proof for fenced SNMP interface assignment, latest-state rates and lifecycle. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'
    ||preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)!==1){
    fwrite(STDERR,"SNMP interface DB test requires the explicit throwaway test DB environment\n");exit(2);
}
$schema=$base.'_snmp_interfaces';if(preg_match('/^[a-zA-Z0-9_]+$/',$schema)!==1||strlen($schema)>64)exit(2);
$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";$passes=0;$fails=0;
function snmp_if_db_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function snmp_if_db_throws(callable$fn):bool{try{$fn();}catch(Throwable$e){return true;}return false;}
function snmp_if_db_row(
    int$index,?string$in,?string$out,string$mac='001122aabbcc',?int$discontinuity=75000,
    ?int$inDiscards=1,?int$inErrors=2,?int$outDiscards=3,?int$outErrors=4
):array{return[
    'if_index'=>$index,'if_name'=>'Ethernet'.$index,'if_descr'=>'Interface '.$index,'if_alias'=>$index===1?'Uplink':'Access',
    'if_type'=>6,'admin_status'=>'up','oper_status'=>'up','high_speed_mbps'=>1000,
    'mac_address'=>$mac,'in_octets'=>$in,'out_octets'=>$out,
    'in_discards'=>$inDiscards,'in_errors'=>$inErrors,
    'out_discards'=>$outDiscards,'out_errors'=>$outErrors,
    'counter_discontinuity_ticks'=>$discontinuity,
];}
function snmp_if_db_report(array$material,array$lease,int$deviceId,int$uptime,array$interfaces):array{return[
    'kind'=>MP_SNMP_INTERFACE_REPORT_KIND,'run_id'=>(int)$material['run_id'],'profile_id'=>(int)$lease['profile_id'],
    'device_id'=>$deviceId,'generation'=>(int)$lease['generation'],'lease_token'=>(string)$lease['lease_token'],
    'status'=>'completed','failure_code'=>'none','sys_uptime_ticks'=>$uptime,'is_truncated'=>false,
    'interfaces'=>$interfaces,
];}

$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-interface-db-';if($tmpParent===false)exit(2);
$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{
    if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;
    $rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);
    if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as$item){$path=$item->getPathname();if(is_link($path)||$item->isFile())@unlink($path);elseif($item->isDir())@rmdir($path);}@rmdir($real);
};
register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});

try{
    $opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin=new PDO($dsn,$user,$pass,$opts);$admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$opts);$pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,
        site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,os_name VARCHAR(128) NOT NULL DEFAULT '',
        agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,PRIMARY KEY(id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    define('MP_SNMP_APPLIER_PURE_TESTS',true);
    require_once dirname(__DIR__,2).'/tools/deploy/apply_snmp_foundation_migration.php';
    $apply=static function(PDO$pdo,string$path):void{$sql=file_get_contents($path);if(!is_string($sql))throw new RuntimeException('migration missing');
        foreach(mp_snmp_split_statements(mp_snmp_exec_section(str_replace(["\r\n","\r"],"\n",$sql)))as$statement)$pdo->exec($statement);};
    $apply($pdo,dirname(__DIR__).'/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql');
    $apply($pdo,dirname(__DIR__).'/db/migrations/2026-08-13_phase7_3_snmp_client_secrets.sql');
    $apply($pdo,dirname(__DIR__).'/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql');

    if(!mkdir($root.'/portal/lib',0700,true)||!mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');
    $portal=dirname(__DIR__);
    foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php',
        'snmp_polling.php','snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php',
        'snmp_health_pilot.php','snmp_health_assignment.php','snmp_interface_history.php','snmp_network_rules.php','snmp_interfaces.php']as$file)
        if(!copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException('fixture copy failed');
    $master=str_repeat('M',32);$off=['discovery_enabled'=>false,'polling_enabled'=>false,'interfaces_enabled'=>false,
        'allow_v2c'=>false,'credential_master_key_b64'=>base64_encode($master),'collector_lease_sec'=>180,
        'collector_stale_after_sec'=>900,'max_profile_hosts'=>4096];
    $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],
        'alerts'=>['enabled'=>true,'email_to'=>['network-rules@example.test'],'webhooks'=>[]],
        'network_snmp'=>$off];
    file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n");
    require_once $root.'/portal/lib/snmp_interfaces.php';
    snmp_if_db_t('interface schema probe is a code-before-migration no-op',!snmp_interface_schema_available($pdo));
    $apply($pdo,dirname(__DIR__).'/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql');
    snmp_if_db_t('both additive interface tables make the exact schema probe ready',snmp_interface_schema_available($pdo));
    snmp_if_db_t('v2 interface runtime stays unavailable before both history tables exist',
        !snmp_interface_history_schema_available($pdo));
    $apply($pdo,dirname(__DIR__).'/db/migrations/2026-08-16_phase7_3_snmp_interface_history.sql');
    snmp_if_db_t('both additive history tables make the v2 report contract ready',
        snmp_interface_history_schema_available($pdo));
    snmp_if_db_t('network rule schema is absent without widening interface readiness',
        !snmp_network_rules_schema_available($pdo)&&snmp_interface_history_schema_available($pdo));
    $apply($pdo,dirname(__DIR__).'/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql');
    snmp_if_db_t('four additive default-off tables make network rules available',
        snmp_network_rules_schema_available($pdo)
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_policies')->fetchColumn()===0);

    $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");
    $pdo->exec('INSERT INTO users(id,tenant_id)VALUES(1,1),(2,2)');
    $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(11,1),(21,2)');
    $pdo->exec('INSERT INTO sites(id,client_id)VALUES(111,11),(211,21)');
    $clock=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+10 seconds');$seen=$clock->format('Y-m-d H:i:s');
    $agents=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json)
        VALUES(?,?,?,?,?,?,?,?)");
    $agents->execute([101,1,11,111,'Microsoft Windows 11','1.21.0',$seen,'["snmp_collector","snmp_interface_polling"]']);
    $agents->execute([201,2,21,211,'Microsoft Windows 11','1.21.0',$seen,'["snmp_collector","snmp_interface_polling"]']);
    $secret=snmp_secret_encrypt('{"auth_secret":"fixture-a","privacy_secret":"fixture-p"}',$master,1,11,'v3',1);
    $credential=$pdo->prepare("INSERT INTO network_credentials
        (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)
        VALUES(10,1,11,'interface-v3','v3','auth_priv','readonly','sha256','aes128',?,1,1)");$credential->execute([$secret]);
    $pdo->exec("INSERT INTO network_scan_profiles
        (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)
        VALUES(100,1,11,111,10,'exact-interface',JSON_ARRAY('192.168.0.51/32'),'v3_only',360,300,1,1)");
    $pdo->exec("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)
        VALUES(200,1,100,101,'primary',1,1)");
    $pdo->exec("INSERT INTO network_devices
        (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,device_status)
        VALUES(1000,1,11,111,100,'".str_repeat('a',64)."','provisional_ip','switch-one','discovered')");
    $pdo->exec("INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary)
        VALUES(1,1000,'192.168.0.51',32,1)");
    tenant_bind(1);
    $on=array_replace($off,['polling_enabled'=>true,'interfaces_enabled'=>true]);
    $rulesOn=array_replace($on,['rules_enabled'=>true]);
    $started=$clock->modify('-1 hour');$expires=$started->modify('+24 hours');
    $window=['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>11,'agent_id'=>101,
        'duration_hours'=>24,'started_at'=>$started->format('Y-m-d\TH:i:s\Z'),'expires_at'=>$expires->format('Y-m-d\TH:i:s\Z'),
        'targets'=>[['profile_id'=>100,'collector_id'=>200,'device_id'=>1000,'ip'=>'192.168.0.51','credential_id'=>10,
            'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha256','privacy_protocol'=>'aes128',
            'polling_interval_sec'=>300]]];
    $runtimeIds=snmp_interface_client_runtime_device_ids($pdo,1,11,$on,$window,$clock);
    $runtimeOff=snmp_interface_client_runtime_device_ids($pdo,1,11,$off,$window,$clock);
    $driftWindow=$window;$driftWindow['targets'][0]['ip']='192.168.0.52';
    $runtimeDrift=snmp_interface_client_runtime_device_ids($pdo,1,11,$on,$driftWindow,$clock);
    $pdo->exec("UPDATE agents SET capabilities_json=JSON_ARRAY('snmp_collector') WHERE id=101");
    $runtimeUnsupported=snmp_interface_client_runtime_device_ids($pdo,1,11,$on,$window,$clock);
    $pdo->exec("UPDATE agents SET capabilities_json=JSON_ARRAY('snmp_collector','snmp_interface_polling') WHERE id=101");
    snmp_if_db_t('client runtime scope names only the exact live capable saved-device contract',
        $runtimeIds===[1000]&&$runtimeOff===[]&&$runtimeDrift===[]&&$runtimeUnsupported===[]
        &&snmp_interface_client_runtime_device_ids($pdo,1,21,$on,$window,$clock)===[]);
    snmp_if_db_t('default-off gate refuses claim while exact gated runtime is ready only when enabled',
        snmp_interface_claim($pdo,101,$clock,$off,$window)['status']==='disabled'
        &&snmp_interface_runtime_ready($on,$pdo,$window,$clock));

    $pdo->exec("UPDATE tenants SET status='suspended' WHERE id=1");
    $suspendedClaimRefused=snmp_if_db_throws(static fn()=>snmp_interface_claim($pdo,101,$clock,$on,$window));
    $suspendedRuntime=snmp_interface_client_runtime_device_ids($pdo,1,11,$on,$window,$clock);
    $suspendedLeaseOwner=$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn();
    $pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
    snmp_if_db_t('claim locks and proves the active tenant before agent/profile work',
        $suspendedClaimRefused&&$suspendedRuntime===[]&&$suspendedLeaseOwner===null
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_interface_runs')->fetchColumn()===0);

    $suspensionClaim=snmp_interface_claim($pdo,101,$clock,$on,$window);$suspensionLease=$suspensionClaim['lease']??[];
    $pdo->exec("UPDATE tenants SET status='suspended' WHERE id=1");
    $suspendedMaterializeRefused=snmp_if_db_throws(static fn()=>snmp_interface_materialize_assignment(
        $pdo,101,str_repeat('B',43),$suspensionLease,$on,$window,$clock
    ));
    $inactiveRelease=snmp_interface_release(
        $pdo,101,(string)$suspensionLease['lease_token'],(int)$suspensionLease['generation']
    );
    $pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
    snmp_if_db_t('materialization refuses a newly suspended tenant while inactive cleanup releases its exact lease',
        $suspendedMaterializeRefused&&($inactiveRelease['status']??'')==='released'
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_interface_runs')->fetchColumn()===0
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null);

    $failedClaim=snmp_interface_claim($pdo,101,$clock,$on,$window);$failedLease=$failedClaim['lease']??[];
    $pdo->prepare('UPDATE network_credentials SET secret_enc=? WHERE id=10')->execute([random_bytes(29)]);
    $materialFailed=snmp_if_db_throws(static fn()=>snmp_interface_materialize_assignment(
        $pdo,101,str_repeat('B',43),$failedLease,$on,$window,$clock
    ));
    $failedRelease=snmp_interface_release(
        $pdo,101,(string)$failedLease['lease_token'],(int)$failedLease['generation']
    );
    $pdo->prepare('UPDATE network_credentials SET secret_enc=? WHERE id=10')->execute([$secret]);
    snmp_if_db_t('pre-run materialization failure clears only its exact claimed generation lease',
        $materialFailed&&($failedRelease['status']??'')==='released'
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_interface_runs')->fetchColumn()===0
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null);

    $bearer=str_repeat('B',43);
    $crashClaim=snmp_interface_claim($pdo,101,$clock,$on,$window);$crashLease=$crashClaim['lease']??[];
    $crashMaterial=snmp_interface_materialize_assignment($pdo,101,$bearer,$crashLease,$on,$window,$clock);
    $crossHealth=$pdo->prepare("INSERT INTO network_poll_runs
        (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
        VALUES(1,100,101,?,'running','2099-01-01 00:00:00','2099-01-01 00:01:00')");
    $crossHealth->execute([(int)$crashLease['generation']]);$crossHealthRun=(int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO network_scan_runs
        (tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at)
        VALUES(1,100,101,'running','2099-01-01 00:00:00','2099-01-01 00:01:00')");
    $crossDiscoveryRun=(int)$pdo->lastInsertId();
    $earlyRecoveryClock=$clock->modify('+181 seconds');
    $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$earlyRecoveryClock->format('Y-m-d H:i:s')]);
    $earlyRecovery=snmp_interface_claim($pdo,101,$earlyRecoveryClock,$on,$window);
    $crashRun=$pdo->query('SELECT run_status,started_at,finished_at FROM network_interface_runs WHERE id='.(int)$crashMaterial['run_id'])->fetch();
    $crossHealthState=$pdo->query('SELECT run_status,started_at,finished_at FROM network_poll_runs WHERE id='.$crossHealthRun)->fetch();
    $crossDiscoveryState=$pdo->query('SELECT run_status,failure_code,started_at,finished_at FROM network_scan_runs WHERE id='.$crossDiscoveryRun)->fetch();
    snmp_if_db_t('interface takeover terminalizes every stranded shared-profile family and retains normal cadence',
        ($earlyRecovery['status']??'')==='no_assignment'&&$crashRun['run_status']==='cancelled'
        &&$crashRun['finished_at']>=$crashRun['started_at']
        &&$crossHealthState['run_status']==='cancelled'&&$crossHealthState['finished_at']>=$crossHealthState['started_at']
        &&$crossDiscoveryState['run_status']==='cancelled'&&$crossDiscoveryState['failure_code']==='lease_released'
        &&$crossDiscoveryState['finished_at']>=$crossDiscoveryState['started_at']);
    $clock=$clock->modify('+1082 seconds');
    $pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock->format('Y-m-d H:i:s')]);
    $claim=snmp_interface_claim($pdo,101,$clock,$on,$window);$lease=$claim['lease']??[];
    snmp_if_db_t('exact capable collector claims one singular saved-device target',
        ($claim['status']??'')==='assigned'&&($lease['operation']??'')==='interface_poll'
        &&($lease['target']??null)===['device_id'=>1000,'ip'=>'192.168.0.51']);
    $material=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease,$on,$window,$clock);
    $opened=snmp_polling_envelope_open($material['credential']??[],$bearer,100,(int)$lease['generation']);
    $preflightSpec=['tenant_id'=>1,'client_id'=>11,'agent_id'=>101,'duration_hours'=>24,'targets'=>[
        ['profile_id'=>100,'collector_id'=>200,'device_id'=>1000,'ip'=>'192.168.0.51'],
    ]];
    $busyPreflight=snmp_health_pilot_db_preflight($pdo,$preflightSpec,$clock,$off);
    snmp_if_db_t('materialization creates one fenced running run and encrypted credential envelope',
        (int)($material['run_id']??0)>0&&is_string($opened)&&str_contains($opened,'fixture-a')
        &&snmp_health_pilot_active_ids($pdo,1,'interface_runs')===[(int)$material['run_id']]
        &&($busyPreflight['checks']['no_interface_work']??true)===false);
    $first=snmp_if_db_report($material,$lease,1000,100000,[
        snmp_if_db_row(1,'1000','2000'),snmp_if_db_row(2,'5000','6000','001122aabbdd'),
    ]);
    $foreignRefused=snmp_if_db_throws(
        static fn()=>snmp_interface_ingest_report($pdo,201,$first,$on,$clock->modify('+1 second'),$window)
    );
    snmp_if_db_t('foreign tenant agent cannot cross the bound tenant or mutate the running snapshot',
        $foreignRefused&&(int)$pdo->query('SELECT COUNT(*) FROM network_interfaces')->fetchColumn()===0
        &&$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$material['run_id'])->fetchColumn()==='running');
    $priorAt=$clock->modify('-10 seconds')->format('Y-m-d H:i:s');
    $seedPrior=$pdo->prepare("INSERT INTO network_interfaces
        (tenant_id,device_id,if_index,last_interface_run_id,if_name,if_descr,if_alias,if_type,
         admin_status,oper_status,high_speed_mbps,mac_address,in_octets,out_octets,
         counter_discontinuity_ticks,sys_uptime_ticks,counter_observed_at,rate_state,in_bps,out_bps,
         is_present,missing_since,last_seen_at,updated_at)
        VALUES(1,1000,1,?,'Ethernet1','Interface 1','Uplink',6,'up','up',1000,
          '001122aabbcc','500','1000',NULL,50000,?,'unavailable',NULL,NULL,1,NULL,?,?)");
    $seedPrior->execute([(int)$material['run_id'],$priorAt,$priorAt,$priorAt]);
    $stored=snmp_interface_ingest_report($pdo,101,$first,$on,$clock->modify('+1 second'),$window);
    $rows=$pdo->query('SELECT if_index,counter_discontinuity_ticks,rate_state,is_present,last_interface_run_id FROM network_interfaces ORDER BY if_index')->fetchAll();
    snmp_if_db_t('first valid discontinuity evidence learns over a missing prior sample and persists exact latest rows',
        $stored['status']==='stored'&&count($rows)===2&&$rows[0]['rate_state']==='learning'
        &&$rows[1]['rate_state']==='learning'&&(int)$rows[0]['counter_discontinuity_ticks']===75000
        &&(int)$rows[1]['counter_discontinuity_ticks']===75000
        &&(int)$rows[0]['last_interface_run_id']===(int)$material['run_id']
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_interface_metric_samples
            WHERE interface_run_id=".(int)$material['run_id']." AND reliability_state='learning'")->fetchColumn()===2);
    $policy=snmp_network_rule_policy_save($pdo,1,11,[
        'device_id'=>1000,'if_index'=>1,'rule_kind'=>'link_down','direction'=>'any','severity'=>'critical',
        'threshold_value'=>null,'clear_threshold_value'=>null,'sustain_count'=>2,'clear_count'=>2,
        'is_enabled'=>true,'notifications_enabled'=>true,
    ],1,$clock->modify('+1 second'));
    snmp_if_db_t('an exact current interface policy is stored but cannot reinterpret an earlier terminal report',
        ($policy['created']??false)===true
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_states')->fetchColumn()===0
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_alerts')->fetchColumn()===0);
    $currentWithoutRatesRefused=snmp_if_db_throws(static fn()=>$pdo->exec("UPDATE network_interface_metric_samples
        SET reliability_state='current' WHERE interface_run_id=".(int)$material['run_id']." AND if_index=1"));
    $counterOverflowRefused=snmp_if_db_throws(static fn()=>$pdo->exec("UPDATE network_interface_metric_samples
        SET in_errors=4294967296 WHERE interface_run_id=".(int)$material['run_id']." AND if_index=1"));
    snmp_if_db_t('history schema refuses fabricated current rates and Counter32 overflow',
        $currentWithoutRatesRefused&&$counterOverflowRefused
        &&$pdo->query("SELECT reliability_state FROM network_interface_metric_samples
            WHERE interface_run_id=".(int)$material['run_id']." AND if_index=1")->fetchColumn()==='learning');
    $replay=snmp_interface_ingest_report($pdo,101,$first,$on,$clock->modify('+2 seconds'),$window);
    $drift=$first;$drift['interfaces'][0]['counter_discontinuity_ticks']=75001;
    snmp_if_db_t('canonical terminal replay is idempotent while discontinuity-evidence drift is refused',
        $replay['status']==='already_reported'&&snmp_if_db_throws(
            static fn()=>snmp_interface_ingest_report($pdo,101,$drift,$on,$clock->modify('+2 seconds'),$window))
        &&(int)$pdo->query('SELECT counter_discontinuity_ticks FROM network_interfaces WHERE device_id=1000 AND if_index=1')->fetchColumn()===75000
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_interface_metric_samples')->fetchColumn()===2
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_states')->fetchColumn()===0);
    $released=snmp_interface_release($pdo,101,(string)$lease['lease_token'],(int)$lease['generation']);
    snmp_if_db_t('interface-specific release clears a terminal generation lease without invalidating its completed snapshot',
        ($released['status']??'')==='released'
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_interfaces WHERE device_id=1000 AND rate_state='learning'")->fetchColumn()===2);

    $clock2=$clock->modify('+902 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock2->format('Y-m-d H:i:s')]);
    $claim2=snmp_interface_claim($pdo,101,$clock2,$on,$window);$lease2=$claim2['lease']??[];
    $material2=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease2,$on,$window,$clock2);
    $staleRefused=snmp_if_db_throws(
        static fn()=>snmp_interface_ingest_report($pdo,101,$first,$on,$clock2->modify('+1 second'),$window)
    );
    snmp_if_db_t('superseded generation report is refused before latest rows change',
        $staleRefused&&$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$material2['run_id'])->fetchColumn()==='running');
    $secondRow=snmp_if_db_row(1,'10000','11000');$secondRow['oper_status']='down';
    $second=snmp_if_db_report($material2,$lease2,1000,190000,[$secondRow]);
    snmp_interface_ingest_report($pdo,101,$second,$rulesOn,$clock2->modify('+1 second'),$window);
    $present=$pdo->query('SELECT counter_discontinuity_ticks,rate_state,in_bps,out_bps,is_present FROM network_interfaces WHERE device_id=1000 AND if_index=1')->fetch();
    $presentMetric=$pdo->query("SELECT reliability_state,in_errors_per_sec,out_errors_per_sec
        FROM network_interface_metric_samples WHERE interface_run_id=".(int)$material2['run_id']." AND if_index=1")->fetch();
    $missing=$pdo->query('SELECT rate_state,is_present,missing_since,last_interface_run_id FROM network_interfaces WHERE device_id=1000 AND if_index=2')->fetch();
    snmp_if_db_t('second full snapshot computes current rates and marks omitted interface missing without rewriting its evidence FK',
        $present['rate_state']==='current'&&(int)$present['counter_discontinuity_ticks']===75000
        &&(string)$present['in_bps']==='80.0000'&&(string)$present['out_bps']==='80.0000'
        &&$presentMetric['reliability_state']==='current'
        &&(string)$presentMetric['in_errors_per_sec']==='0.000000'
        &&(string)$presentMetric['out_errors_per_sec']==='0.000000'
        &&(int)$missing['is_present']===0&&$missing['rate_state']==='unavailable'&&$missing['missing_since']!==null
        &&(int)$missing['last_interface_run_id']===(int)$material['run_id']);
    snmp_if_db_t('first consecutive down snapshot records one breach without opening early',
        (int)$pdo->query("SELECT COUNT(*) FROM network_rule_states
            WHERE condition_state='breach' AND breach_streak=1 AND last_interface_run_id=".(int)$material2['run_id'])->fetchColumn()===1
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_alerts')->fetchColumn()===0);
    $learningWithoutInRefused=snmp_if_db_throws(static fn()=>$pdo->exec("UPDATE network_interfaces
        SET rate_state='learning',in_bps=NULL,out_bps=NULL,in_octets=NULL
        WHERE tenant_id=1 AND device_id=1000 AND if_index=1"));
    $resetWithoutOutRefused=snmp_if_db_throws(static fn()=>$pdo->exec("UPDATE network_interfaces
        SET rate_state='reset',in_bps=NULL,out_bps=NULL,out_octets=NULL
        WHERE tenant_id=1 AND device_id=1000 AND if_index=1"));
    $currentWithoutDiscontinuityRefused=snmp_if_db_throws(static fn()=>$pdo->exec("UPDATE network_interfaces
        SET counter_discontinuity_ticks=NULL
        WHERE tenant_id=1 AND device_id=1000 AND if_index=1"));
    snmp_if_db_t('schema refuses current, learning or reset states without their required counter evidence',
        $learningWithoutInRefused&&$resetWithoutOutRefused&&$currentWithoutDiscontinuityRefused
        &&$pdo->query('SELECT rate_state FROM network_interfaces WHERE device_id=1000 AND if_index=1')->fetchColumn()==='current');
    snmp_interface_release($pdo,101,(string)$lease2['lease_token'],(int)$lease2['generation']);
    $afterCompletedRelease=$pdo->query('SELECT rate_state,in_bps,out_bps FROM network_interfaces WHERE device_id=1000 AND if_index=1')->fetch();
    snmp_if_db_t('release after a completed report preserves its still-current rate evidence',
        $afterCompletedRelease['rate_state']==='current'&&(string)$afterCompletedRelease['in_bps']==='80.0000'
        &&(string)$afterCompletedRelease['out_bps']==='80.0000');

    $clock3=$clock2->modify('+902 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock3->format('Y-m-d H:i:s')]);
    $claim3=snmp_interface_claim($pdo,101,$clock3,$on,$window);$lease3=$claim3['lease']??[];
    $material3=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease3,$on,$window,$clock3);
    $failed=snmp_if_db_report($material3,$lease3,1000,0,[]);$failed['status']='failed';$failed['failure_code']='timeout';$failed['sys_uptime_ticks']=null;
    snmp_interface_ingest_report($pdo,101,$failed,$rulesOn,$clock3->modify('+1 second'),$window);
    $afterFailure=$pdo->query('SELECT counter_discontinuity_ticks,rate_state,in_bps,out_bps FROM network_interfaces WHERE device_id=1000 AND if_index=1')->fetch();
    snmp_if_db_t('failed interface report preserves inventory and availability while making retained rates unavailable',
        (int)$pdo->query('SELECT COUNT(*) FROM network_interfaces')->fetchColumn()===2
        &&(int)$afterFailure['counter_discontinuity_ticks']===75000
        &&$afterFailure['rate_state']==='unavailable'&&$afterFailure['in_bps']===null&&$afterFailure['out_bps']===null
        &&$pdo->query('SELECT device_status FROM network_devices WHERE id=1000')->fetchColumn()==='discovered'
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_states
            WHERE condition_state='unknown' AND breach_streak=0 AND last_interface_run_id=".(int)$material3['run_id'])->fetchColumn()===1);
    $stalePolicyRefused=snmp_if_db_throws(static fn()=>snmp_network_rule_policy_save($pdo,1,11,[
        'device_id'=>1000,'if_index'=>1,'rule_kind'=>'link_down','direction'=>'any','severity'=>'critical',
        'threshold_value'=>null,'clear_threshold_value'=>null,'sustain_count'=>2,'clear_count'=>2,
        'is_enabled'=>true,'notifications_enabled'=>true,
    ],1,$clock3->modify('+2 seconds')));
    snmp_if_db_t('policy authoring refuses an older retained interface after a newer failed attempt',
        $stalePolicyRefused
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_policies WHERE tenant_id=1')->fetchColumn()===1);
    snmp_interface_release($pdo,101,(string)$lease3['lease_token'],(int)$lease3['generation']);

    $clock4=$clock3->modify('+902 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock4->format('Y-m-d H:i:s')]);
    $claim4=snmp_interface_claim($pdo,101,$clock4,$on,$window);$lease4=$claim4['lease']??[];
    $material4=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease4,$on,$window,$clock4);
    $resetRuleRow=snmp_if_db_row(1,'20000','21000','001122aabbcc',75001,10,20,30,40);
    $resetRuleRow['oper_status']='down';
    $resetReport=snmp_if_db_report($material4,$lease4,1000,280000,[$resetRuleRow]);
    snmp_interface_ingest_report($pdo,101,$resetReport,$rulesOn,$clock4->modify('+1 second'),$window);
    $resetRow=$pdo->query('SELECT counter_discontinuity_ticks,rate_state,in_bps,out_bps FROM network_interfaces WHERE device_id=1000 AND if_index=1')->fetch();
    snmp_if_db_t('changed discontinuity evidence resets despite rising uptime and counters without fabricating a rate',
        $resetRow['rate_state']==='reset'&&(int)$resetRow['counter_discontinuity_ticks']===75001
        &&$resetRow['in_bps']===null&&$resetRow['out_bps']===null
        &&$pdo->query("SELECT reliability_state FROM network_interface_metric_samples
            WHERE interface_run_id=".(int)$material4['run_id']." AND if_index=1")->fetchColumn()==='reset');
    snmp_if_db_t('valid evidence after a failed attempt restarts rather than carries the breach streak',
        (int)$pdo->query("SELECT COUNT(*) FROM network_rule_states
            WHERE condition_state='breach' AND breach_streak=1 AND last_interface_run_id=".(int)$material4['run_id'])->fetchColumn()===1);
    snmp_interface_release($pdo,101,(string)$lease4['lease_token'],(int)$lease4['generation']);

    $clock5=$clock4->modify('+902 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock5->format('Y-m-d H:i:s')]);
    $claim5=snmp_interface_claim($pdo,101,$clock5,$on,$window);$lease5=$claim5['lease']??[];
    $material5=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease5,$on,$window,$clock5);
    $downUnavailable=snmp_if_db_row(1,null,'22000','001122aabbcc',75001);
    $downUnavailable['oper_status']='down';
    $unavailableReport=snmp_if_db_report($material5,$lease5,1000,370000,[
        $downUnavailable,snmp_if_db_row(2,'7000','8000','001122aabbdd',null),
    ]);
    $ruleRowsBefore=$pdo->query('SELECT if_index,last_interface_run_id,rate_state FROM network_interfaces
        WHERE device_id=1000 ORDER BY if_index')->fetchAll();
    $ruleSamplesBefore=(int)$pdo->query('SELECT COUNT(*) FROM network_interface_metric_samples')->fetchColumn();
    $pdo->exec("CREATE TRIGGER fail_network_rule_delivery BEFORE INSERT ON network_rule_deliveries
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced network rule outbox failure'");
    $ruleRolledBack=snmp_if_db_throws(static fn()=>snmp_interface_ingest_report(
        $pdo,101,$unavailableReport,$rulesOn,$clock5->modify('+1 second'),$window
    ));
    $pdo->exec('DROP TRIGGER fail_network_rule_delivery');
    $ruleRowsAfter=$pdo->query('SELECT if_index,last_interface_run_id,rate_state FROM network_interfaces
        WHERE device_id=1000 ORDER BY if_index')->fetchAll();
    snmp_if_db_t('rule outbox failure rolls back the full interface snapshot, state, incident and run edge',
        $ruleRolledBack&&$ruleRowsAfter===$ruleRowsBefore
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_interface_metric_samples')->fetchColumn()===$ruleSamplesBefore
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_alerts')->fetchColumn()===0
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_states
            WHERE breach_streak=1 AND last_interface_run_id=".(int)$material4['run_id'])->fetchColumn()===1
        &&$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$material5['run_id'])->fetchColumn()==='running');
    snmp_interface_ingest_report($pdo,101,$unavailableReport,$rulesOn,$clock5->modify('+1 second'),$window);
    $unavailableRows=$pdo->query('SELECT if_index,counter_discontinuity_ticks,rate_state,in_bps,out_bps
        FROM network_interfaces WHERE device_id=1000 ORDER BY if_index')->fetchAll();
    $unavailableMetrics=$pdo->query("SELECT if_index,reliability_state,in_errors_per_sec
        FROM network_interface_metric_samples WHERE interface_run_id=".(int)$material5['run_id'].' ORDER BY if_index')->fetchAll();
    snmp_if_db_t('missing current HC or discontinuity evidence persists unavailable with no fabricated fallback',
        count($unavailableRows)===2&&$unavailableRows[0]['rate_state']==='unavailable'
        &&(int)$unavailableRows[0]['counter_discontinuity_ticks']===75001
        &&$unavailableRows[0]['in_bps']===null&&$unavailableRows[0]['out_bps']===null
        &&$unavailableRows[1]['rate_state']==='unavailable'
        &&$unavailableRows[1]['counter_discontinuity_ticks']===null
        &&$unavailableRows[1]['in_bps']===null&&$unavailableRows[1]['out_bps']===null
        &&$unavailableMetrics[0]['reliability_state']==='unavailable'
        &&$unavailableMetrics[0]['in_errors_per_sec']===null
        &&$unavailableMetrics[1]['reliability_state']==='unavailable');
    $ruleAlertId=(int)$pdo->query('SELECT id FROM network_rule_alerts WHERE tenant_id=1')->fetchColumn();
    $ruleReplay=snmp_interface_ingest_report($pdo,101,$unavailableReport,$rulesOn,$clock5->modify('+2 seconds'),$window);
    snmp_if_db_t('retry opens exactly one incident at the configured sustain edge and terminal replay is inert',
        $ruleAlertId>0&&$ruleReplay['status']==='already_reported'
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_alerts
            WHERE id=$ruleAlertId AND status='open' AND opened_interface_run_id=".(int)$material5['run_id'])->fetchColumn()===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_states
            WHERE breach_streak=2 AND last_interface_run_id=".(int)$material5['run_id'])->fetchColumn()===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_deliveries
            WHERE network_rule_alert_id=$ruleAlertId AND event='open' AND status='pending'")->fetchColumn()===1);
    $ruleForeignAck=snmp_network_rule_alert_ack($ruleAlertId,2,$clock5->modify('+2 seconds'));
    $ruleOwnAck=snmp_network_rule_alert_ack($ruleAlertId,1,$clock5->modify('+2 seconds'));
    snmp_if_db_t('interface incident acknowledgement is active-tenant and actor scoped',
        !$ruleForeignAck&&$ruleOwnAck
        &&$pdo->query("SELECT status FROM network_rule_alerts WHERE id=$ruleAlertId")->fetchColumn()==='acked');
    snmp_interface_release($pdo,101,(string)$lease5['lease_token'],(int)$lease5['generation']);

    $ruleEvidenceRun=static function(
        int$generation,string$operStatus,bool$allowOpen,DateTimeImmutable$at
    )use($pdo):array{
        $stamp=$at->format('Y-m-d H:i:s');
        if(!$pdo->beginTransaction())throw new RuntimeException('rule clear fixture transaction failed');
        try{
            $insert=$pdo->prepare("INSERT INTO network_interface_runs
                (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,scheduled_at,started_at)
                VALUES(1,100,1000,101,?,?,?)");
            $insert->execute([$generation,$stamp,$stamp]);$runId=(int)$pdo->lastInsertId();
            $up=$pdo->prepare("UPDATE network_interfaces SET last_interface_run_id=?,oper_status=?,
                    is_present=1,missing_since=NULL,counter_observed_at=?,last_seen_at=?,updated_at=?
                WHERE tenant_id=1 AND device_id=1000 AND if_index=1");
            $up->execute([$runId,$operStatus,$stamp,$stamp,$stamp]);
            $result=snmp_network_rules_evaluate_device($pdo,1,1000,$runId,$stamp,$allowOpen);
            $finish=$pdo->prepare("UPDATE network_interface_runs SET run_status='completed',interface_count=1,
                    sys_uptime_ticks=400000,report_hash=?,observed_at=?,finished_at=? WHERE id=?");
            $finish->execute([hash('sha256','clear-'.$generation),$stamp,$stamp,$runId]);
            if(!$pdo->commit())throw new RuntimeException('rule clear fixture commit failed');
            return['id'=>$runId,'result'=>$result];
        }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
    };
    $clearOne=$ruleEvidenceRun(7001,'up',true,$clock5->modify('+3 seconds'));
    $afterClearOne=$pdo->query("SELECT status,observed_value FROM network_rule_alerts WHERE id=$ruleAlertId")->fetch();
    $clearTwo=$ruleEvidenceRun(7002,'up',true,$clock5->modify('+4 seconds'));
    snmp_if_db_t('two consecutive valid up snapshots update then auto-resolve the acknowledged incident',
        ($clearOne['result']['updated']??0)===1&&$afterClearOne['status']==='acked'
        &&(string)$afterClearOne['observed_value']==='0.000000'
        &&($clearTwo['result']['resolved']??0)===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_alerts
            WHERE id=$ruleAlertId AND status='resolved' AND resolution_reason='recovered'
              AND resolved_at=last_observed_at AND resolved_at>=acked_at")->fetchColumn()===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_deliveries
            WHERE network_rule_alert_id=$ruleAlertId AND event='resolve' AND status='pending'")->fetchColumn()===1);

    $gateDownOne=$ruleEvidenceRun(7003,'down',true,$clock5->modify('+5 seconds'));
    $gateDownTwo=$ruleEvidenceRun(7004,'down',true,$clock5->modify('+6 seconds'));
    $gateAlertId=(int)$pdo->query("SELECT id FROM network_rule_alerts
        WHERE tenant_id=1 AND status='open' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $gateClearOne=$ruleEvidenceRun(7005,'up',false,$clock5->modify('+7 seconds'));
    $gateClearTwo=$ruleEvidenceRun(7006,'up',false,$clock5->modify('+8 seconds'));
    snmp_if_db_t('gate-off blocks new opens but valid clear evidence still resolves and suppresses stale delivery',
        ($gateDownOne['result']['opened']??0)===0
        &&($gateDownTwo['result']['opened']??0)===1&&$gateAlertId>$ruleAlertId
        &&($gateClearOne['result']['updated']??0)===1
        &&($gateClearTwo['result']['resolved']??0)===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_alerts
            WHERE id=$gateAlertId AND status='resolved' AND resolution_reason='recovered'")->fetchColumn()===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_deliveries
            WHERE network_rule_alert_id=$gateAlertId AND status='pending'")->fetchColumn()===0
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_deliveries
            WHERE network_rule_alert_id=$gateAlertId AND event='resolve' AND status='skipped'")->fetchColumn()===1);

    $clock6=$clock5->modify('+910 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock6->format('Y-m-d H:i:s')]);
    $claim6=snmp_interface_claim($pdo,101,$clock6,$on,$window);$lease6=$claim6['lease']??[];
    $material6=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease6,$on,$window,$clock6);
    $beforeRollback=$pdo->query('SELECT if_index,last_interface_run_id,counter_discontinuity_ticks
        FROM network_interfaces WHERE device_id=1000 ORDER BY if_index')->fetchAll();
    $samplesBeforeRollback=(int)$pdo->query('SELECT COUNT(*) FROM network_interface_metric_samples')->fetchColumn();
    $pdo->exec("CREATE TRIGGER fail_interface_two BEFORE UPDATE ON network_interfaces FOR EACH ROW
        BEGIN IF NEW.if_index=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced interface fixture failure'; END IF; END");
    $rollbackReport=snmp_if_db_report($material6,$lease6,1000,460000,[
        snmp_if_db_row(1,'30000','31000','001122aabbcc',76000),
        snmp_if_db_row(2,'8000','9000','001122aabbdd',75001),
    ]);
    $rolledBack=snmp_if_db_throws(
        static fn()=>snmp_interface_ingest_report($pdo,101,$rollbackReport,$on,$clock6->modify('+1 second'),$window)
    );
    $pdo->exec('DROP TRIGGER fail_interface_two');
    $afterRollback=$pdo->query('SELECT if_index,last_interface_run_id,counter_discontinuity_ticks
        FROM network_interfaces WHERE device_id=1000 ORDER BY if_index')->fetchAll();
    snmp_if_db_t('forced second-row failure rolls back the full snapshot and leaves run reportable',
        $rolledBack&&$afterRollback===$beforeRollback
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_interface_metric_samples')->fetchColumn()===$samplesBeforeRollback
        &&$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$material6['run_id'])->fetchColumn()==='running');
    $pdo->exec("UPDATE network_interfaces SET in_octets=40000,out_octets=41000,
        counter_discontinuity_ticks=75001,rate_state='current',in_bps=12.0000,out_bps=34.0000
        WHERE tenant_id=1 AND device_id=1000 AND if_index=1");
    $pdo->exec("UPDATE tenants SET status='suspended' WHERE id=1");
    $suspendedRenewRefused=snmp_if_db_throws(static fn()=>snmp_interface_renew(
        $pdo,101,(string)$lease6['lease_token'],(int)$lease6['generation'],$clock6->modify('+1 second'),$on,$window
    ));
    $genericRelease=snmp_collector_release($pdo,101,(string)$lease6['lease_token'],(int)$lease6['generation']);
    $pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
    snmp_if_db_t('suspension refuses renewal while inactive generic release cancels the run and clears its lease',
        $suspendedRenewRefused&&($genericRelease['status']??'')==='released'
        &&$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$material6['run_id'])->fetchColumn()==='cancelled'
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null
        &&$pdo->query("SELECT rate_state FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()==='unavailable'
        &&(int)$pdo->query("SELECT counter_discontinuity_ticks FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()===75001
        &&$pdo->query("SELECT in_bps FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()===null);

    $clock7=$clock6->modify('+902 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock7->format('Y-m-d H:i:s')]);
    $claim7=snmp_interface_claim($pdo,101,$clock7,$on,$window);$lease7=$claim7['lease']??[];
    $material7=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease7,$on,$window,$clock7);
    $pdo->exec("UPDATE network_interfaces SET in_octets=42000,out_octets=43000,
        counter_discontinuity_ticks=75001,rate_state='current',in_bps=56.0000,out_bps=78.0000
        WHERE tenant_id=1 AND device_id=1000 AND if_index=1");
    $renewOff=snmp_interface_renew($pdo,101,(string)$lease7['lease_token'],(int)$lease7['generation'],$clock7->modify('+1 second'),$off,$window);
    snmp_if_db_t('interface renew gate-off cancels the exact run before clearing its lease',
        ($renewOff['status']??'')==='expired'
        &&$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$material7['run_id'])->fetchColumn()==='cancelled'
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null
        &&$pdo->query("SELECT rate_state FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()==='unavailable'
        &&$pdo->query("SELECT out_bps FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()===null);

    $clock8=$clock7->modify('+902 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock8->format('Y-m-d H:i:s')]);
    $claim8=snmp_interface_claim($pdo,101,$clock8,$on,$window);$lease8=$claim8['lease']??[];
    $material8=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease8,$on,$window,$clock8);
    $pdo->beginTransaction();$cancelled=snmp_interface_cancel_device_runs(
        $pdo,1,1000,$clock->modify('-1 day')->format('Y-m-d H:i:s')
    );$pdo->commit();
    $cancelRow=$pdo->query('SELECT run_status,started_at,finished_at FROM network_interface_runs WHERE id='.(int)$material8['run_id'])->fetch();
    snmp_if_db_t('retirement helper cancels before clearing exact lease and clamps an injected backward clock',
        $cancelled===1&&$cancelRow['run_status']==='cancelled'&&$cancelRow['finished_at']>=$cancelRow['started_at']
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null);

    $clock9=$clock8->modify('+902 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock9->format('Y-m-d H:i:s')]);
    $claim9=snmp_interface_claim($pdo,101,$clock9,$on,$window);$lease9=$claim9['lease']??[];
    $material9=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease9,$on,$window,$clock9);
    $pdo->exec("UPDATE network_interfaces SET in_octets=44000,out_octets=45000,
        counter_discontinuity_ticks=75001,rate_state='current',in_bps=90.0000,out_bps=91.0000
        WHERE tenant_id=1 AND device_id=1000 AND if_index=1");
    $spec=['tenant_id'=>1,'client_id'=>11,'agent_id'=>101,'targets'=>[
        ['profile_id'=>100,'collector_id'=>200,'device_id'=>1000,'ip'=>'192.168.0.51'],
    ]];
    $stopped=snmp_health_pilot_db_stop($pdo,$spec,true);
    $stoppedRun=$pdo->query('SELECT run_status FROM network_interface_runs WHERE id='.(int)$material9['run_id'])->fetchColumn();
    snmp_if_db_t('shared pilot stop cancels interface work before disabling profile and clearing lease',
        ($stopped['interface_runs_cancelled']??0)===1&&$stoppedRun==='cancelled'
        &&(int)$pdo->query('SELECT is_enabled FROM network_scan_profiles WHERE id=100')->fetchColumn()===0
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null
        &&$pdo->query("SELECT rate_state FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()==='unavailable'
        &&(int)$pdo->query("SELECT counter_discontinuity_ticks FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()===75001
        &&$pdo->query("SELECT in_bps FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()===null);

    $pdo->exec('UPDATE network_scan_profiles SET is_enabled=1 WHERE id=100');
    $pdo->exec('UPDATE network_collectors SET is_enabled=1 WHERE id=200');
    $clock10=$clock9->modify('+902 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock10->format('Y-m-d H:i:s')]);
    $claim10=snmp_interface_claim($pdo,101,$clock10,$on,$window);$lease10=$claim10['lease']??[];
    $material10=snmp_interface_materialize_assignment($pdo,101,$bearer,$lease10,$on,$window,$clock10);
    $retired=snmp_network_device_retire($pdo,1,11,1000,$clock->modify('-2 days'));
    $retiredAgain=snmp_network_device_retire($pdo,1,11,1000,$clock->modify('-2 days'));
    $retiredReport=snmp_if_db_report($material10,$lease10,1000,270100,[snmp_if_db_row(1,'400','500')]);
    $retiredReplayRefused=snmp_if_db_throws(
        static fn()=>snmp_interface_ingest_report($pdo,101,$retiredReport,$on,$clock10->modify('+1 second'),$window)
    );
    $retiredRun=$pdo->query('SELECT run_status,started_at,finished_at FROM network_interface_runs WHERE id='.(int)$material10['run_id'])->fetch();
    $retainedRates=$pdo->query('SELECT COUNT(*) AS rows_retained,SUM(rate_state="unavailable") AS unavailable_rows FROM network_interfaces WHERE tenant_id=1 AND device_id=1000')->fetch();
    snmp_if_db_t('production device retirement cancels exact interface work, clears lease and retains inert history',
        ($retired['changed']??false)===true&&($retiredAgain['changed']??true)===false
        &&$pdo->query('SELECT device_status FROM network_devices WHERE id=1000')->fetchColumn()==='retired'
        &&$retiredRun['run_status']==='cancelled'&&$retiredRun['finished_at']>=$retiredRun['started_at']
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null
        &&(int)$pdo->query("SELECT counter_discontinuity_ticks FROM network_interfaces WHERE device_id=1000 AND if_index=1")->fetchColumn()===75001
        &&(int)$retainedRates['rows_retained']===2&&(int)$retainedRates['unavailable_rows']===2&&$retiredReplayRefused
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_policies
            WHERE tenant_id=1 AND device_id=1000 AND is_enabled=0 AND notifications_enabled=0")->fetchColumn()===1
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_rule_deliveries d
            JOIN network_rule_alerts a ON a.tenant_id=d.tenant_id AND a.id=d.network_rule_alert_id
            WHERE a.device_id=1000 AND d.status='pending'")->fetchColumn()===0);

    $pdo->exec("UPDATE network_interface_runs SET scheduled_at='2020-01-02 00:00:00',
        started_at='2020-01-02 00:00:00',observed_at='2020-01-02 00:00:01',finished_at='2020-01-02 00:00:01'
        WHERE id=".(int)$material5['run_id']);
    $pdo->exec("INSERT INTO network_interface_runs
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,failure_code,
         interface_count,sys_uptime_ticks,report_hash,scheduled_at,started_at,observed_at,finished_at)
        VALUES(1,100,1000,101,900,'failed','timeout',0,NULL,'".str_repeat('f',64)."',
          '2020-01-01 00:00:00','2020-01-01 00:00:00',NULL,'2020-01-01 00:00:01')");
    $pruned=snmp_interface_prune_runs($pdo,1,'2021-01-01 00:00:00');
    $retainedCounterSources=array_map('intval',$pdo->query(
        'SELECT DISTINCT last_interface_run_id FROM network_interfaces WHERE tenant_id=1 AND device_id=1000'
    )->fetchAll(PDO::FETCH_COLUMN));
    sort($retainedCounterSources);$expectedCounterSources=[(int)$material5['run_id'],(int)$gateClearTwo['id']];
    sort($expectedCounterSources);
    snmp_if_db_t('interface retention progresses with no health samples or rollup cursor and preserves counter sources/latest run',
        $pruned===1&&!snmp_interface_retention_backlog($pdo,1,'2021-01-01 00:00:00')
        &&$retainedCounterSources===$expectedCounterSources
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_interface_runs WHERE id IN ('.(int)$material5['run_id'].','.
            (int)$clearTwo['id'].','.(int)$material2['run_id'].','.(int)$material10['run_id'].')')->fetchColumn()===4);

    $snapshot=snmp_interface_client_snapshot($pdo,1,11);
    snmp_if_db_t('client snapshot remains tenant-scoped and does not label retained rates current after retirement',
        $snapshot['schema_available']===true&&$snapshot['history_schema_available']===true
        &&isset($snapshot['devices'][1000])
        &&count($snapshot['devices'][1000]['interfaces'])===2
        &&$snapshot['devices'][1000]['interfaces'][0]['counter_discontinuity_ticks']===75001
        &&$snapshot['devices'][1000]['interfaces'][1]['counter_discontinuity_ticks']===null
        &&$snapshot['devices'][1000]['interfaces'][0]['reliability_state']==='unavailable'
        &&$snapshot['devices'][1000]['interfaces'][0]['in_errors_per_sec']===null);

    /* A partial additive family is not equivalent to pre-migration absence. Retirement must roll
       back before changing a different saved device, even when network alerts are genuinely absent. */
    $pdo->exec("INSERT INTO network_devices
        (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,device_status)
        VALUES(1001,1,11,111,100,'".str_repeat('c',64)."','provisional_ip','switch-two','discovered')");
    $pdo->exec('DROP TABLE network_rule_deliveries');
    $pdo->exec('DROP TABLE network_rule_alerts');
    $pdo->exec('DROP TABLE network_rule_states');
    $pdo->exec('DROP TABLE network_rule_policies');
    $pdo->exec('DROP TABLE network_interfaces');
    $partialRetirementRefused=snmp_if_db_throws(static fn()=>snmp_network_device_retire(
        $pdo,1,11,1001,new DateTimeImmutable('2026-08-14 23:00:00',new DateTimeZone('UTC'))
    ));
    snmp_if_db_t('device retirement fails closed on a partial interface schema and preserves the device',
        $partialRetirementRefused
        &&$pdo->query('SELECT device_status FROM network_devices WHERE id=1001')->fetchColumn()==='discovered'
        &&!$pdo->inTransaction());
}catch(Throwable$e){fwrite(STDERR,'SNMP interface DB test setup failed: '.$e->getMessage()."\n");$fails++;}
finally{try{if(isset($admin))$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}$cleanup($root);}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
