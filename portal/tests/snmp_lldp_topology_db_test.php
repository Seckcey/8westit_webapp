<?php
/** Executed MySQL 8 proof for fenced LLDP assignment, complete latest snapshots and lifecycle. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'
    ||preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)!==1){
    fwrite(STDERR,"SNMP LLDP DB test requires the explicit throwaway test DB environment\n");exit(2);
}
$schema=$base.'_snmp_lldp';if(preg_match('/^[a-zA-Z0-9_]+$/',$schema)!==1||strlen($schema)>64)exit(2);
$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";$passes=0;$fails=0;
function snmp_lldp_db_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function snmp_lldp_db_throws(callable$fn):bool{try{$fn();}catch(Throwable$e){return true;}return false;}
function snmp_lldp_db_neighbor(string$remoteChassis='112233445566',string$remotePort='65746830'):array{return[
    'local_port_num'=>7,'local_port_id_subtype'=>5,'local_port_id_hex'=>'65746831','local_port_desc'=>'Uplink',
    'remote_chassis_id_subtype'=>4,'remote_chassis_id_hex'=>$remoteChassis,
    'remote_port_id_subtype'=>5,'remote_port_id_hex'=>$remotePort,'remote_port_desc'=>'eth0',
    'remote_system_name'=>'neighbor-one','remote_system_desc'=>'bounded fixture',
    'remote_capabilities_supported'=>'14','remote_capabilities_enabled'=>'14',
];}
function snmp_lldp_db_report(array$material,array$lease,int$deviceId,array$neighbors):array{return[
    'kind'=>MP_SNMP_LLDP_REPORT_KIND,'run_id'=>(int)$material['run_id'],'profile_id'=>(int)$lease['profile_id'],
    'device_id'=>$deviceId,'generation'=>(int)$lease['generation'],'lease_token'=>(string)$lease['lease_token'],
    'status'=>'completed','failure_code'=>'none','sys_uptime_ticks'=>100000,
    'remote_table_change_ticks'=>90000,'local_chassis_id_subtype'=>4,
    'local_chassis_id_hex'=>'aabbccddeeff','is_truncated'=>false,'neighbors'=>$neighbors,
];}

$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-lldp-db-';if($tmpParent===false)exit(2);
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
    $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,name VARCHAR(64) NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec("CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,
        site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,os_name VARCHAR(128) NOT NULL DEFAULT '',
        agent_version VARCHAR(32) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,capabilities_json TEXT NULL,PRIMARY KEY(id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    require_once __DIR__.'/sql_file.php';
    $apply=static function(PDO$pdo,string$path):void{mp_test_execute_sql_file($pdo,$path);};
    $portal=dirname(__DIR__);
    $apply($pdo,$portal.'/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql');
    $apply($pdo,$portal.'/db/migrations/2026-08-13_phase7_3_snmp_client_secrets.sql');
    $apply($pdo,$portal.'/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql');
    $apply($pdo,$portal.'/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql');

    if(!mkdir($root.'/portal/lib',0700,true)||!mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');
    foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php',
        'snmp_polling.php','snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php',
        'snmp_health_pilot.php','snmp_health_assignment.php','snmp_interface_history.php','snmp_network_rules.php','snmp_interfaces.php','snmp_lldp_topology.php',
        'snmp_client_secrets.php','snmp_network_topology.php']as$file)
        if(!copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException('fixture copy failed');
    $master=str_repeat('L',32);$off=['discovery_enabled'=>false,'polling_enabled'=>false,'interfaces_enabled'=>false,
        'lldp_topology_enabled'=>false,'allow_v2c'=>false,'credential_master_key_b64'=>base64_encode($master),
        'collector_lease_sec'=>180,'collector_stale_after_sec'=>900,'max_profile_hosts'=>4096];
    $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],
        'network_snmp'=>$off];
    file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n");
    require_once $root.'/portal/lib/snmp_lldp_topology.php';
    snmp_lldp_db_t('LLDP schema probe is a code-before-migration no-op',!snmp_lldp_schema_available($pdo));
    $apply($pdo,$portal.'/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql');
    snmp_lldp_db_t('both additive LLDP tables make the exact schema probe ready',snmp_lldp_schema_available($pdo));

    $pdo->exec("INSERT INTO tenants(id,status)VALUES(1,'active'),(2,'active')");
    $pdo->exec('INSERT INTO users(id,tenant_id)VALUES(1,1),(2,2)');
    $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(11,1),(21,2)');
    $pdo->exec('INSERT INTO sites(id,client_id)VALUES(111,11),(211,21)');
    $clock=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+10 seconds');$seen=$clock->format('Y-m-d H:i:s');
    $agent=$pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,site_id,os_name,agent_version,last_seen_at,capabilities_json)
        VALUES(?,?,?,?,?,?,?,?)");
    $agent->execute([101,1,11,111,'Microsoft Windows 11','1.21.0',$seen,'["snmp_collector","snmp_interface_polling","snmp_lldp_topology"]']);
    $agent->execute([201,2,21,211,'Microsoft Windows 11','1.21.0',$seen,'["snmp_collector","snmp_lldp_topology"]']);
    $plain=['auth_secret'=>'fixture-a','privacy_secret'=>'fixture-p'];
    $secret=snmp_secret_encrypt((string)json_encode($plain,JSON_UNESCAPED_SLASHES),$master,1,11,'v3',1);
    $credential=$pdo->prepare("INSERT INTO network_credentials
        (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)
        VALUES(10,1,11,'lldp-v3','v3','auth_priv','readonly','sha256','aes128',?,1,1)");$credential->execute([$secret]);
    $pdo->exec("INSERT INTO network_scan_profiles
        (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)
        VALUES(100,1,11,111,10,'exact-lldp',JSON_ARRAY('192.168.0.51/32'),'v3_only',360,300,1,1)");
    $pdo->exec("INSERT INTO network_collectors(id,tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)
        VALUES(200,1,100,101,'primary',1,1)");
    $pdo->exec("INSERT INTO network_devices
        (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,device_status)
        VALUES(1000,1,11,111,100,'".str_repeat('a',64)."','provisional_ip','switch-one','discovered')");
    $pdo->exec("INSERT INTO network_device_addresses(tenant_id,device_id,ip_address,prefix_length,is_primary)
        VALUES(1,1000,'192.168.0.51',32,1)");
    tenant_bind(1);
    $on=array_replace($off,['polling_enabled'=>true,'lldp_topology_enabled'=>true]);
    $started=$clock->modify('-1 hour');$expires=$started->modify('+48 hours');
    $window=['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>11,'agent_id'=>101,
        'duration_hours'=>48,'started_at'=>$started->format('Y-m-d\TH:i:s\Z'),'expires_at'=>$expires->format('Y-m-d\TH:i:s\Z'),
        'targets'=>[['profile_id'=>100,'collector_id'=>200,'device_id'=>1000,'ip'=>'192.168.0.51','credential_id'=>10,
            'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha256','privacy_protocol'=>'aes128',
            'polling_interval_sec'=>300]]];
    snmp_lldp_db_t('runtime scope names only the exact live capable contract',
        snmp_lldp_client_runtime_device_ids($pdo,1,11,$on,$window,$clock)===[1000]
        &&snmp_lldp_client_runtime_device_ids($pdo,1,11,$off,$window,$clock)===[]
        &&snmp_lldp_client_runtime_device_ids($pdo,2,21,$on,$window,$clock)===[]);
    snmp_lldp_db_t('default-off gate refuses claim',snmp_lldp_claim($pdo,101,$clock,$off,$window)['status']==='disabled');

    $claim=snmp_lldp_claim($pdo,101,$clock,$on,$window);$lease=$claim['lease']??[];
    snmp_lldp_db_t('exact 1.20 collector claims one singular saved-device LLDP target',
        ($claim['status']??'')==='assigned'&&($lease['operation']??'')==='lldp_poll'
        &&($lease['target']??null)===['device_id'=>1000,'ip'=>'192.168.0.51']);
    $bearer=str_repeat('B',43);
    $material=snmp_lldp_materialize_assignment($pdo,101,$bearer,$lease,$on,$window,$clock);
    $opened=snmp_polling_envelope_open($material['credential']??[],$bearer,100,(int)$lease['generation']);
    snmp_lldp_db_t('materialization creates one fenced running run and encrypted v3 envelope',
        (int)($material['run_id']??0)>0&&is_string($opened)&&str_contains($opened,'fixture-a'));
    $report=snmp_lldp_db_report($material,$lease,1000,[snmp_lldp_db_neighbor()]);
    $foreignRefused=snmp_lldp_db_throws(static fn()=>snmp_lldp_ingest_report($pdo,201,$report,$on,$clock->modify('+1 second'),$window));
    snmp_lldp_db_t('foreign tenant agent cannot mutate the fenced LLDP run',$foreignRefused
        &&$pdo->query('SELECT run_status FROM network_lldp_runs WHERE id='.(int)$material['run_id'])->fetchColumn()==='running');
    $stored=snmp_lldp_ingest_report($pdo,101,$report,$on,$clock->modify('+1 second'),$window);
    $neighbor=$pdo->query('SELECT * FROM network_lldp_neighbors WHERE tenant_id=1 AND device_id=1000')->fetch();
    snmp_lldp_db_t('complete report atomically stores one current neighbor and terminal evidence',
        $stored===['status'=>'stored','neighbors'=>1]&&is_array($neighbor)&&(int)$neighbor['is_present']===1
        &&$pdo->query('SELECT run_status FROM network_lldp_runs WHERE id='.(int)$material['run_id'])->fetchColumn()==='completed');
    $replay=snmp_lldp_ingest_report($pdo,101,$report,$on,$clock->modify('+2 seconds'),$window);
    $drift=$report;$drift['neighbors'][0]['remote_system_name']='drift';
    snmp_lldp_db_t('exact terminal replay is idempotent while changed payload is refused',
        ($replay['status']??'')==='already_reported'&&snmp_lldp_db_throws(
            static fn()=>snmp_lldp_ingest_report($pdo,101,$drift,$on,$clock->modify('+2 seconds'),$window)));
    snmp_lldp_release($pdo,101,(string)$lease['lease_token'],(int)$lease['generation']);

    $finished=$clock->modify('+1 second')->format('Y-m-d H:i:s');
    $pdo->exec("INSERT INTO network_scan_profiles
        (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)
        VALUES(101,1,11,111,10,'remote-lldp',JSON_ARRAY('192.168.0.52/32'),'v3_only',360,300,1,0)");
    $pdo->exec("INSERT INTO network_devices
        (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,device_status)
        VALUES(1001,1,11,111,101,'".str_repeat('b',64)."','provisional_ip','switch-two','discovered')");
    $remoteRun=$pdo->prepare("INSERT INTO network_lldp_runs
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,neighbor_count,
         sys_uptime_ticks,remote_table_change_ticks,local_chassis_subtype,local_chassis_id_hex,report_hash,
         scheduled_at,started_at,observed_at,finished_at)
        VALUES(1,101,1001,101,999,'completed',0,100000,90000,4,'112233445566',?, ?,?,?,?)");
    $remoteRun->execute([str_repeat('c',64),$finished,$finished,$finished,$finished]);
    $interfaceRun=$pdo->prepare("INSERT INTO network_interface_runs
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,interface_count,
         sys_uptime_ticks,report_hash,scheduled_at,started_at,observed_at,finished_at)
        VALUES(1,100,1000,101,998,'completed',1,100000,?, ?,?,?,?)");
    $interfaceRun->execute([str_repeat('d',64),$finished,$finished,$finished,$finished]);$interfaceRunId=(int)$pdo->lastInsertId();
    $ifSt=$pdo->prepare("INSERT INTO network_interfaces
        (tenant_id,device_id,if_index,last_interface_run_id,if_name,if_descr,if_alias,if_type,admin_status,oper_status,
         high_speed_mbps,mac_address,in_octets,out_octets,counter_discontinuity_ticks,sys_uptime_ticks,
         counter_observed_at,rate_state,in_bps,out_bps,is_present,missing_since,last_seen_at,updated_at)
        VALUES(1,1000,7,?,'eth1','Uplink','',6,'up','up',1000,'aabbccddeeff','1','1',1,100000,
          ?,'learning',NULL,NULL,1,NULL,?,?)");
    $ifSt->execute([$interfaceRunId,$finished,$finished,$finished]);
    $snapshot=snmp_lldp_client_snapshot($pdo,1,11);$snapNeighbor=$snapshot['devices'][1000]['neighbors'][0]??[];
    snmp_lldp_db_t('snapshot resolves only exact same-client chassis and subtype-aware interface evidence',
        ($snapNeighbor['resolved_device_id']??null)===1001&&($snapNeighbor['resolved_if_index']??null)===7);

    // The read-only diagram model is built on the same snapshot and keeps to one tenant and one client.
    require_once $root.'/portal/lib/snmp_network_topology.php';
    $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(12,1)');
    $pdo->exec("INSERT INTO network_scan_profiles
        (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)
        VALUES(120,1,12,NULL,NULL,'other-client',JSON_ARRAY('192.168.1.0/24'),'v3_only',360,300,1,0),
              (210,2,21,211,NULL,'other-tenant',JSON_ARRAY('192.168.2.0/24'),'v3_only',360,300,1,0)");
    $pdo->exec("INSERT INTO network_devices
        (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name,device_status)
        VALUES(1200,1,12,NULL,120,'".str_repeat('e',64)."','provisional_ip','other-client-switch','discovered'),
              (2100,2,21,211,210,'".str_repeat('f',64)."','provisional_ip','other-tenant-switch','discovered')");
    $topology=snmp_topology_client_model($pdo,1,11,$clock);
    $topologyNames=array_column($topology['nodes'],'name');
    $topologyEdge=$topology['edges'][0]??[];
    snmp_lldp_db_t('diagram model draws the one resolved link between this client\'s saved devices',
        $topology['state']==='links'&&count($topology['edges'])===1
        &&($topologyEdge['from']??'')==='d1000'&&($topologyEdge['to']??'')==='d1001'
        &&($topologyEdge['from_port']['if_index']??null)===7&&($topologyEdge['from_port']['label']??'')==='eth1');
    snmp_lldp_db_t('diagram model names no other client\'s or tenant\'s device',
        in_array('switch-one',$topologyNames,true)&&in_array('switch-two',$topologyNames,true)
        &&!in_array('other-client-switch',$topologyNames,true)&&!in_array('other-tenant-switch',$topologyNames,true));
    $otherClient=snmp_topology_client_model($pdo,1,12,$clock);
    snmp_lldp_db_t('another client of the same tenant sees only its own device and no links',
        array_column($otherClient['nodes'],'name')===['other-client-switch']&&$otherClient['edges']===[]);
    snmp_lldp_db_t('a tenant that is not the bound one is refused before any read',
        snmp_lldp_db_throws(static fn()=>snmp_topology_client_model($pdo,2,21,$clock)));

    // Cross-client chassis: this client's switch hears a neighbour whose chassis is exactly the latest
    // local chassis of ANOTHER client's saved device. It must stay unmanaged; the other client's device
    // must never be resolved, linked or named.
    $pdo->prepare("INSERT INTO network_lldp_runs
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,neighbor_count,
         sys_uptime_ticks,remote_table_change_ticks,local_chassis_subtype,local_chassis_id_hex,report_hash,
         scheduled_at,started_at,observed_at,finished_at)
        VALUES(1,120,1200,101,996,'completed',0,100000,90000,4,'cc00cc00cc12',?,?,?,?,?)")
        ->execute([str_repeat('9',64),$finished,$finished,$finished,$finished]);
    $pdo->prepare("INSERT INTO network_lldp_neighbors
        (tenant_id,device_id,neighbor_key,last_lldp_run_id,local_port_num,local_port_id_subtype,local_port_id_hex,local_port_desc,
         remote_chassis_id_subtype,remote_chassis_id_hex,remote_port_id_subtype,remote_port_id_hex,remote_port_desc,
         remote_system_name,remote_system_desc,remote_capabilities_supported,remote_capabilities_enabled,is_present,missing_since,last_seen_at)
        VALUES(1,1000,?,?,8,5,'65746832','Uplink 2',4,'cc00cc00cc12',5,'65746839','eth9',
          'heard-across-clients','bounded fixture','14','14',1,NULL,?)")
        ->execute([str_repeat('c',64),(int)$material['run_id'],$finished]);
    $crossSnapshot=snmp_lldp_client_snapshot($pdo,1,11);
    $crossNeighbor=null;
    foreach($crossSnapshot['devices'][1000]['neighbors']??[]as$row)if(($row['remote_chassis_id_hex']??'')==='cc00cc00cc12')$crossNeighbor=$row;
    snmp_lldp_db_t('a neighbour matching another client\'s chassis has no resolution in the snapshot',
        is_array($crossNeighbor)&&$crossNeighbor['resolved_device_id']===null);
    $cross=snmp_topology_client_model($pdo,1,11,$clock);
    $crossUnmanaged=array_values(array_filter($cross['nodes'],static fn(array $n):bool=>$n['kind']==='unmanaged'));
    $crossManaged=array_values(array_filter($cross['nodes'],static fn(array $n):bool=>$n['kind']==='managed'));
    snmp_lldp_db_t('that neighbour is drawn unmanaged, unlinked, under its own reported name only',
        count($crossUnmanaged)===1&&$crossUnmanaged[0]['device_id']===null&&$crossUnmanaged[0]['name']==='heard-across-clients'
        &&$crossUnmanaged[0]['chassis']==='CC:00:CC:00:CC:12'&&count($cross['edges'])===1
        &&($cross['edges'][0]['to']??'')==='d1001'
        &&array_column($crossManaged,'name')===['switch-one','switch-two']
        &&!str_contains((string)json_encode($cross),'other-client-switch')&&!str_contains((string)json_encode($cross),'d1200'));
    $crossOther=snmp_topology_client_model($pdo,1,12,$clock);
    snmp_lldp_db_t('the other client sees none of this client\'s neighbours or devices',
        array_column($crossOther['nodes'],'name')===['other-client-switch']&&$crossOther['edges']===[]
        &&!str_contains((string)json_encode($crossOther),'heard-across-clients')&&!str_contains((string)json_encode($crossOther),'switch-one'));
    $pdo->exec("DELETE FROM network_lldp_neighbors WHERE tenant_id=1 AND device_id=1000 AND remote_chassis_id_hex='cc00cc00cc12'");
    $pdo->exec('DELETE FROM network_lldp_runs WHERE tenant_id=1 AND device_id=1200');
    $pdo->exec('DELETE FROM network_devices WHERE id IN (1200,2100)');
    $pdo->exec('DELETE FROM network_scan_profiles WHERE id IN (120,210)');
    $pdo->exec('DELETE FROM clients WHERE id=12');

    $pdo->exec("INSERT INTO network_scan_runs
        (tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at)
        VALUES(1,100,101,'running','2099-01-01 00:00:00','2099-01-01 00:01:00')");
    $strandedDiscovery=(int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO network_poll_runs
        (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
        VALUES(1,100,101,997,'running','2099-01-01 00:00:00','2099-01-01 00:01:00')");
    $strandedHealth=(int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO network_interface_runs
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
        VALUES(1,100,1000,101,997,'running','2099-01-01 00:00:00','2099-01-01 00:01:00')");
    $strandedInterface=(int)$pdo->lastInsertId();
    $clock2=$clock->modify('+3602 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock2->format('Y-m-d H:i:s')]);
    $claim2=snmp_lldp_claim($pdo,101,$clock2,$on,$window);$lease2=$claim2['lease']??[];
    snmp_lldp_db_t('LLDP takeover atomically cancels every stranded shared-profile run family',
        ($claim2['status']??'')==='assigned'
        &&$pdo->query("SELECT run_status FROM network_scan_runs WHERE id=$strandedDiscovery")->fetchColumn()==='cancelled'
        &&$pdo->query("SELECT run_status FROM network_poll_runs WHERE id=$strandedHealth")->fetchColumn()==='cancelled'
        &&$pdo->query("SELECT run_status FROM network_interface_runs WHERE id=$strandedInterface")->fetchColumn()==='cancelled'
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_interfaces WHERE tenant_id=1 AND device_id=1000
            AND rate_state='unavailable' AND in_bps IS NULL AND out_bps IS NULL")->fetchColumn()===1);
    $material2=snmp_lldp_materialize_assignment($pdo,101,$bearer,$lease2,$on,$window,$clock2);
    $empty=snmp_lldp_db_report($material2,$lease2,1000,[]);
    snmp_lldp_ingest_report($pdo,101,$empty,$on,$clock2->modify('+1 second'),$window);
    $missing=$pdo->query('SELECT is_present,missing_since,last_lldp_run_id FROM network_lldp_neighbors WHERE tenant_id=1 AND device_id=1000')->fetch();
    snmp_lldp_db_t('truthful completed zero-neighbor snapshot marks prior rows missing without changing evidence run',
        (int)$missing['is_present']===0&&$missing['missing_since']!==null
        &&(int)$missing['last_lldp_run_id']===(int)$material['run_id']);
    snmp_lldp_release($pdo,101,(string)$lease2['lease_token'],(int)$lease2['generation']);

    $clock3=$clock2->modify('+3602 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock3->format('Y-m-d H:i:s')]);
    $claim3=snmp_lldp_claim($pdo,101,$clock3,$on,$window);$lease3=$claim3['lease']??[];
    $material3=snmp_lldp_materialize_assignment($pdo,101,$bearer,$lease3,$on,$window,$clock3);
    $failed=snmp_lldp_db_report($material3,$lease3,1000,[]);$failed['status']='failed';$failed['failure_code']='unsupported';
    $failed['sys_uptime_ticks']=null;$failed['remote_table_change_ticks']=null;$failed['local_chassis_id_subtype']=null;$failed['local_chassis_id_hex']='';
    snmp_lldp_ingest_report($pdo,101,$failed,$on,$clock3->modify('+1 second'),$window);
    snmp_lldp_db_t('failed report preserves the retained neighbor snapshot',
        (int)$pdo->query('SELECT COUNT(*) FROM network_lldp_neighbors WHERE tenant_id=1 AND device_id=1000')->fetchColumn()===1
        &&$pdo->query('SELECT run_status FROM network_lldp_runs WHERE id='.(int)$material3['run_id'])->fetchColumn()==='failed');
    snmp_lldp_release($pdo,101,(string)$lease3['lease_token'],(int)$lease3['generation']);

    $clock4=$clock3->modify('+3602 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock4->format('Y-m-d H:i:s')]);
    $claim4=snmp_lldp_claim($pdo,101,$clock4,$on,$window);$lease4=$claim4['lease']??[];
    $material4=snmp_lldp_materialize_assignment($pdo,101,$bearer,$lease4,$on,$window,$clock4);
    $pdo->exec("CREATE TRIGGER fail_lldp_neighbor BEFORE INSERT ON network_lldp_neighbors FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced LLDP fixture failure'");
    $rollback=snmp_lldp_db_report($material4,$lease4,1000,[snmp_lldp_db_neighbor('223344556677','65746832')]);
    $rolledBack=snmp_lldp_db_throws(static fn()=>snmp_lldp_ingest_report($pdo,101,$rollback,$on,$clock4->modify('+1 second'),$window));
    $pdo->exec('DROP TRIGGER fail_lldp_neighbor');
    snmp_lldp_db_t('forced neighbor write failure rolls back the full report and leaves the run reportable',
        $rolledBack&&$pdo->query('SELECT run_status FROM network_lldp_runs WHERE id='.(int)$material4['run_id'])->fetchColumn()==='running'
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_lldp_neighbors WHERE tenant_id=1 AND device_id=1000')->fetchColumn()===1);
    $released=snmp_collector_release($pdo,101,(string)$lease4['lease_token'],(int)$lease4['generation']);
    snmp_lldp_db_t('gate-independent generic release cancels the exact LLDP run and clears its lease',
        ($released['status']??'')==='released'
        &&$pdo->query('SELECT run_status FROM network_lldp_runs WHERE id='.(int)$material4['run_id'])->fetchColumn()==='cancelled'
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null);

    $clock5=$clock4->modify('+3602 seconds');$pdo->prepare('UPDATE agents SET last_seen_at=? WHERE id=101')->execute([$clock5->format('Y-m-d H:i:s')]);
    $claim5=snmp_lldp_claim($pdo,101,$clock5,$on,$window);$lease5=$claim5['lease']??[];
    $material5=snmp_lldp_materialize_assignment($pdo,101,$bearer,$lease5,$on,$window,$clock5);
    $pdo->beginTransaction();$cancelled=snmp_lldp_cancel_device_runs($pdo,1,1000,$clock->modify('-1 day')->format('Y-m-d H:i:s'));$pdo->commit();
    $cancelRow=$pdo->query('SELECT run_status,started_at,finished_at FROM network_lldp_runs WHERE id='.(int)$material5['run_id'])->fetch();
    snmp_lldp_db_t('retirement helper cancels exact-device work and clamps a backward clock',
        $cancelled===1&&$cancelRow['run_status']==='cancelled'&&$cancelRow['finished_at']>=$cancelRow['started_at']
        &&$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetchColumn()===null);

    $badCompleted=$pdo->prepare("INSERT INTO network_lldp_runs
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at,finished_at)
        VALUES(1,100,1000,101,10001,'completed',?,?,?)");
    snmp_lldp_db_t('schema rejects terminal rows without complete truthful evidence',snmp_lldp_db_throws(
        static fn()=>$badCompleted->execute([$finished,$finished,$finished])));
}catch(Throwable$e){$fails++;fwrite(STDERR,'SNMP LLDP DB test error: '.$e->getMessage()."\n");}
finally{try{if(isset($admin))$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}$cleanup($root);}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
