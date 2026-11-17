<?php
/** MySQL execution proof for incremental SNMP health rollup, retention, and stale-run maintenance. */
declare(strict_types=1);
require_once __DIR__.'/sql_file.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');
$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');
$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');
$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'
    ||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){
    fwrite(STDERR,"SNMP rollup DB test requires the explicit throwaway test DB environment\n");exit(2);
}
$schema=$base.'_snmp_rollup';
if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64){
    fwrite(STDERR,"derived test schema is unsafe\n");exit(2);
}
$quoted='`'.$schema.'`';$serverDsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;$tempRoot='';

function snmp_rollup_db_t(string$name,bool$ok):void{
    global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}
}
/** @return list<string> */
function snmp_rollup_db_split(string$sql,string$marker):array{
    $sql=str_replace(["\r\n","\r"],"\n",$sql);$position=strpos($sql,$marker);if($position===false)return[];
    $out=[];foreach(preg_split('/;\s*(?:\n|$)/',substr($sql,$position))?:[]as$statement){
        $statement=trim($statement);if($statement!=='')$out[]=$statement;}
    return$out;
}
function snmp_rollup_db_scalar(PDO$pdo,string$sql,array$params=[]):string{
    $st=$pdo->prepare($sql);$st->execute($params);return(string)$st->fetchColumn();
}
function snmp_rollup_db_remove_tree(string$root):void{
    if($root===''||!is_dir($root)||!str_starts_with(basename($root),'mp-snmp-rollup-'))return;
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach($items as$item){$path=$item->getPathname();$item->isDir()?@rmdir($path):@unlink($path);}@rmdir($root);
}
/** @return array{exit:int,out:string} */
function snmp_rollup_db_run_cron(string$cron):array{
    $pipes=[];$process=proc_open([PHP_BINARY,$cron,'--apply'],[
        0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,dirname($cron));
    if(!is_resource($process))return['exit'=>127,'out'=>''];
    fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);
    return['exit'=>$exit,'out'=>(string)$stdout.(string)$stderr];
}

try{
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin=new PDO($serverDsn,$user,$pass,$options);$admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($serverDsn.';dbname='.$schema,$user,$pass,$options);$pdo->exec("SET time_zone = '+00:00'");

    $pdo->exec("CREATE TABLE tenants (id INT UNSIGNED NOT NULL,slug VARCHAR(64) NOT NULL,name VARCHAR(128) NOT NULL,
      status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id),UNIQUE KEY uq_tenant_slug(slug))
      ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients (id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites (id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE agents (id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    foreach([
        __DIR__.'/../db/migrations/2026-08-13_phase7_3_snmp_foundation.sql',
        __DIR__.'/../db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql',
        __DIR__.'/../db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql',
        __DIR__.'/../db/migrations/2026-08-16_phase7_3_snmp_interface_history.sql',
        __DIR__.'/../db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql',
    ]as$path){$sql=file_get_contents($path);if(!is_string($sql))throw new RuntimeException('migration unavailable');
        foreach(snmp_rollup_db_split($sql,'SET NAMES utf8mb4;')as$statement)$pdo->exec($statement);}

    $pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES(1,'8west','House','active'),(2,'tenant-two','Tenant Two','active')");
    $pdo->exec("INSERT INTO users(id,tenant_id) VALUES(1,1),(2,2)");
    $pdo->exec("INSERT INTO clients(id,tenant_id) VALUES(11,1),(21,2)");
    $pdo->exec("INSERT INTO sites(id,client_id) VALUES(111,11),(211,21)");
    $pdo->exec("INSERT INTO agents(id,tenant_id,client_id) VALUES(101,1,11),(201,2,21)");
    $pdo->exec("INSERT INTO network_credentials
      (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc)
      VALUES(10,1,11,'one','v3','auth_priv','poller','sha256','aes128',REPEAT(0x41,29)),
            (20,2,21,'two','v3','auth_priv','poller','sha256','aes128',REPEAT(0x42,29))");
    $now=time();$nowAt=gmdate('Y-m-d H:i:s',$now);$future=gmdate('Y-m-d H:i:s',$now+3600);
    $past=gmdate('Y-m-d H:i:s',$now-60);
    $profile=$pdo->prepare("INSERT INTO network_scan_profiles
      (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,polling_interval_sec,
       lease_owner_agent_id,lease_token_hash,lease_generation,lease_acquired_at,lease_renewed_at,lease_expires_at)
      VALUES(100,1,11,111,10,'one',JSON_ARRAY('10.0.0.1/32'),300,101,REPEAT('a',64),9000,?,?,?),
            (200,2,21,211,20,'two',JSON_ARRAY('10.1.0.1/32'),300,NULL,NULL,0,NULL,NULL,NULL)");
    $profile->execute([$past,$nowAt,$future]);
    $pdo->exec("INSERT INTO network_devices
      (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source)
      VALUES(1000,1,11,111,100,REPEAT('a',64),'engine_id'),
            (1001,1,11,111,100,REPEAT('b',64),'engine_id'),
            (2000,2,21,211,200,REPEAT('c',64),'engine_id')");

    $currentHour=(int)(floor($now/3600)*3600);$currentDay=strtotime(gmdate('Y-m-d 00:00:00',$now).' UTC');
    $hourA=$currentDay-3*86400+10*3600;$hourB=$currentDay-2*86400+14*3600;
    $oldDay=$currentDay-40*86400;$oldDayNext=$oldDay+86400;$oldTerminal=$currentDay-10*86400;

    /* Terminal history is inserted first so the 1,000-row retention batch has deterministic IDs. */
    $run=$pdo->prepare("INSERT INTO network_poll_runs
      (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,failure_code,
       targets_attempted,targets_reachable,targets_failed,is_truncated,scheduled_at,started_at,finished_at)
      VALUES(1,100,101,6000,'completed','',1,1,0,0,?,?,?)");
    $oldTerminalAt=gmdate('Y-m-d H:i:s',$oldTerminal);$run->execute([$oldTerminalAt,$oldTerminalAt,$oldTerminalAt]);
    $protectedRun=(int)$pdo->lastInsertId();
    $terminal=$pdo->prepare("INSERT INTO network_poll_runs
      (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,failure_code,
       targets_attempted,targets_reachable,targets_failed,is_truncated,scheduled_at,started_at,finished_at)
      VALUES(1,100,101,?,'completed','',1,1,0,0,?,?,?)");
    $terminalIds=[];for($i=0;$i<1001;$i++){$terminal->execute([6001+$i,$oldTerminalAt,$oldTerminalAt,$oldTerminalAt]);
        $terminalIds[]=(int)$pdo->lastInsertId();}
    $state=$pdo->prepare("INSERT INTO network_device_poll_state
      (tenant_id,device_id,profile_id,last_poll_run_id,current_status,last_failure_code,consecutive_failures,
       last_attempt_at,last_success_at,next_poll_at,sys_uptime_ticks,response_ms)
      VALUES(1,1001,100,?,'reachable','none',0,?,?,?,?,1)");
    $state->execute([$protectedRun,$oldTerminalAt,$oldTerminalAt,$future,100]);

    /* Current and stale generations share a profile; only the exact stale generation may close. */
    $running=$pdo->prepare("INSERT INTO network_poll_runs
      (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
      VALUES(1,100,101,?,'running',?,?)");
    $running->execute([8999,'2099-01-01 00:00:00','2099-01-01 00:01:00']);$staleRun=(int)$pdo->lastInsertId();
    $running->execute([9000,$past,$past]);$currentRun=(int)$pdo->lastInsertId();

    /* A stranded interface generation uses a future started_at to prove both captured-batch rate
       invalidation and clock-safe terminalization through the real maintenance entrypoint. */
    $completedInterface=$pdo->prepare("INSERT INTO network_interface_runs
      (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,failure_code,
       interface_count,sys_uptime_ticks,report_hash,scheduled_at,started_at,observed_at,finished_at)
      VALUES(1,100,1000,101,8998,'completed','',1,9000,REPEAT('c',64),?,?,?,?)");
    $completedInterface->execute([$past,$past,$past,$past]);$completedInterfaceId=(int)$pdo->lastInsertId();
    $interfaceRow=$pdo->prepare("INSERT INTO network_interfaces
      (tenant_id,device_id,if_index,last_interface_run_id,if_name,if_descr,if_alias,if_type,
       admin_status,oper_status,high_speed_mbps,mac_address,in_octets,out_octets,
       counter_discontinuity_ticks,sys_uptime_ticks,
       counter_observed_at,rate_state,in_bps,out_bps,is_present,missing_since,last_seen_at,updated_at)
      VALUES(1,1000,1,?,'Ethernet1','Uplink','WAN',6,'up','up',1000,'001122aabbcc',
       1000,2000,500,9000,?,'current',12.0000,34.0000,1,NULL,?,?)");
    $interfaceRow->execute([$completedInterfaceId,$past,$past,$past]);
    $interfaceGeneration=9500;
    $addInterfaceSample=static function(
        int$tenantId,int$profileId,int$agentId,int$deviceId,int$observed,int$value
    )use($pdo,&$interfaceGeneration):int{
        $at=gmdate('Y-m-d H:i:s',$observed);$interfaceGeneration++;
        $run=$pdo->prepare("INSERT INTO network_interface_runs
          (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,failure_code,
           interface_count,sys_uptime_ticks,report_hash,scheduled_at,started_at,observed_at,finished_at)
          VALUES(?,?,?,?,?,'completed','',1,100000,REPEAT('d',64),?,?,?,?)");
        $run->execute([$tenantId,$profileId,$deviceId,$agentId,$interfaceGeneration,$at,$at,$at,$at]);
        $runId=(int)$pdo->lastInsertId();
        $sample=$pdo->prepare("INSERT INTO network_interface_metric_samples
          (tenant_id,device_id,if_index,interface_run_id,observed_at,sys_uptime_ticks,
           counter_discontinuity_ticks,in_octets,out_octets,in_discards,in_errors,out_discards,out_errors,
           traffic_state,in_bps,out_bps,reliability_state,in_discards_per_sec,in_errors_per_sec,
           out_discards_per_sec,out_errors_per_sec)
          VALUES(?,?,1,?,?,100000,500,1000,2000,1,2,3,4,'current',?,?,'current',?,?,?,?)");
        $sample->execute([$tenantId,$deviceId,$runId,$at,$value,$value,$value,$value,$value,$value]);
        return$runId;
    };
    $addInterfaceSample(1,100,101,1000,$hourA+600,10);
    $addInterfaceSample(1,100,101,1000,$hourA+1200,20);
    $addInterfaceSample(1,100,101,1000,$hourB+600,30);
    $addInterfaceSample(1,100,101,1000,$currentHour,999);
    $addInterfaceSample(2,200,201,2000,$hourA+600,100);
    $futureInterfaceScheduled='2099-01-01 00:00:00';$futureInterfaceStarted='2099-01-01 00:01:00';
    $staleInterface=$pdo->prepare("INSERT INTO network_interface_runs
      (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
      VALUES(1,100,1000,101,8999,'running',?,?)");
    $staleInterface->execute([$futureInterfaceScheduled,$futureInterfaceStarted]);$staleInterfaceRun=(int)$pdo->lastInsertId();

    /* The same real maintenance entrypoint must close a stale LLDP generation with the identical
       future-clock clamp; retained topology rows are left untouched by cancellation. */
    $staleLldp=$pdo->prepare("INSERT INTO network_lldp_runs
      (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
      VALUES(1,100,1000,101,8999,'running',?,?)");
    $staleLldp->execute([$futureInterfaceScheduled,$futureInterfaceStarted]);$staleLldpRun=(int)$pdo->lastInsertId();

    $generation=7200;
    $addSample=static function(int$tenantId,int$profileId,int$agentId,int$deviceId,int$observed,int$value)
        use($pdo,&$generation):int{
        $at=gmdate('Y-m-d H:i:s',$observed);$generation++;
        $st=$pdo->prepare("INSERT INTO network_poll_runs
          (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,failure_code,
           targets_attempted,targets_reachable,targets_failed,is_truncated,scheduled_at,started_at,finished_at)
          VALUES(?,?,?,?,'completed','',1,1,0,0,?,?,?)");
        $st->execute([$tenantId,$profileId,$agentId,$generation,$at,$at,$at]);$runId=(int)$pdo->lastInsertId();
        $target=$pdo->prepare("INSERT INTO network_poll_run_targets
          (tenant_id,poll_run_id,device_id,target_ordinal,ip_address,target_status,failure_code,
           sys_uptime_ticks,response_ms,assigned_at,sampled_at)
          VALUES(?,?,?,1,?,'reachable','',100,10,?,?)");
        $target->execute([$tenantId,$runId,$deviceId,$tenantId===1?'10.0.0.1':'10.1.0.1',$at,$at]);
        $sample=$pdo->prepare("INSERT INTO network_device_metric_samples
          (tenant_id,poll_run_id,device_id,metric_key,metric_value,observed_at)
          VALUES(?,?,?,'response_ms',?,?)");$sample->execute([$tenantId,$runId,$deviceId,$value,$at]);return$runId;
    };
    $addSample(1,100,101,1000,$hourA+600,10);$addSample(1,100,101,1000,$hourA+1200,20);
    $addSample(1,100,101,1000,$hourB+600,30);$addSample(1,100,101,1000,$currentHour,999);
    $addSample(2,200,201,2000,$hourA+600,100);$addSample(2,200,201,2000,$currentHour,888);

    $rollup=$pdo->prepare("INSERT INTO network_device_metric_rollups
      (tenant_id,device_id,bucket_kind,bucket_start,metric_key,sample_count,minimum_value,maximum_value,
       value_sum,average_value,first_observed_at,last_observed_at)
      VALUES(1,1000,'hour',?,'response_ms',1,5,5,5,5,?,?)");
    foreach([$oldDay+10*3600,$oldDayNext+10*3600]as$bucket){
        $rollup->execute([gmdate('Y-m-d H:i:s',$bucket),gmdate('Y-m-d H:i:s',$bucket+600),gmdate('Y-m-d H:i:s',$bucket+1200)]);}

    /* Execute the real cron from an isolated temporary portal copy with a protected test config. */
    $tempRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'mp-snmp-rollup-'.bin2hex(random_bytes(8));
    foreach(['config','lib','cron']as$dir)if(!mkdir($tempRoot.DIRECTORY_SEPARATOR.$dir,0700,true)&&!is_dir($tempRoot.DIRECTORY_SEPARATOR.$dir))
        throw new RuntimeException('temporary portal directory failed');
    foreach(glob(__DIR__.'/../lib/*.php')?:[]as$source)copy($source,$tempRoot.DIRECTORY_SEPARATOR.'lib'.DIRECTORY_SEPARATOR.basename($source));
    $cron=$tempRoot.DIRECTORY_SEPARATOR.'cron'.DIRECTORY_SEPARATOR.'snmp_health_rollup.php';
    copy(__DIR__.'/../cron/snmp_health_rollup.php',$cron);
    $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],
        'tenancy'=>['mode'=>'pool'],'network_snmp'=>['health_raw_days'=>2,'health_hour_days'=>31,'health_day_days'=>181,
            'interface_history_raw_days'=>2,'interface_history_hour_days'=>31,'interface_history_day_days'=>181],
        'force_https'=>false];
    $configPath=$tempRoot.DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'config.php';
    file_put_contents($configPath,"<?php\nreturn ".var_export($config,true).";\n");@chmod($configPath,0600);

    mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-16_cron_heartbeats.sql'));
    $invoke1=snmp_rollup_db_run_cron($cron);snmp_rollup_db_t('first real cron invocation succeeds',$invoke1['exit']===0);
    $aBucket=gmdate('Y-m-d H:00:00',$hourA);$bBucket=gmdate('Y-m-d H:00:00',$hourB);
    $currentHourAt=gmdate('Y-m-d H:00:00',$currentHour);$currentDayAt=gmdate('Y-m-d 00:00:00',$currentDay);
    $a1=$pdo->prepare("SELECT sample_count,value_sum,average_value FROM network_device_metric_rollups
      WHERE tenant_id=1 AND device_id=1000 AND bucket_kind='hour' AND bucket_start=? AND metric_key='response_ms'");
    $a1->execute([$aBucket]);$tenantOneA=$a1->fetch();
    $a2=$pdo->prepare("SELECT sample_count,value_sum,average_value FROM network_device_metric_rollups
      WHERE tenant_id=2 AND device_id=2000 AND bucket_kind='hour' AND bucket_start=? AND metric_key='response_ms'");
    $a2->execute([$aBucket]);$tenantTwoA=$a2->fetch();
    snmp_rollup_db_t('first invocation rolls exactly the earliest complete raw hour for each tenant',
        is_array($tenantOneA)&&(int)$tenantOneA['sample_count']===2&&(int)$tenantOneA['value_sum']===30
        &&is_array($tenantTwoA)&&(int)$tenantTwoA['sample_count']===1&&(int)$tenantTwoA['value_sum']===100
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE tenant_id=1 AND bucket_kind='hour' AND bucket_start=?",[$bBucket])==='0');
    snmp_rollup_db_t('tenant aggregates remain isolated',
        (float)$tenantOneA['average_value']===15.0&&(float)$tenantTwoA['average_value']===100.0);
    $ifA1=$pdo->prepare("SELECT sample_count,value_sum,average_value FROM network_interface_metric_rollups
      WHERE tenant_id=1 AND device_id=1000 AND if_index=1 AND bucket_kind='hour'
        AND bucket_start=? AND metric_key='in_bps'");
    $ifA1->execute([$aBucket]);$tenantOneInterfaceA=$ifA1->fetch();
    $ifA2=$pdo->prepare("SELECT sample_count,value_sum,average_value FROM network_interface_metric_rollups
      WHERE tenant_id=2 AND device_id=2000 AND if_index=1 AND bucket_kind='hour'
        AND bucket_start=? AND metric_key='in_bps'");
    $ifA2->execute([$aBucket]);$tenantTwoInterfaceA=$ifA2->fetch();
    snmp_rollup_db_t('interface history rolls every fixed metric for one exact interface without cross-tenant aggregation',
        is_array($tenantOneInterfaceA)&&(int)$tenantOneInterfaceA['sample_count']===2
        &&(float)$tenantOneInterfaceA['value_sum']===30.0&&(float)$tenantOneInterfaceA['average_value']===15.0
        &&is_array($tenantTwoInterfaceA)&&(int)$tenantTwoInterfaceA['sample_count']===1
        &&(float)$tenantTwoInterfaceA['average_value']===100.0
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
          WHERE tenant_id=1 AND device_id=1000 AND if_index=1 AND bucket_kind='hour' AND bucket_start=?",[$aBucket])==='6');
    snmp_rollup_db_t('current UTC hour and day are never materialized',
        snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE bucket_kind='hour' AND bucket_start=?",[$currentHourAt])==='0'
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE bucket_kind='day' AND bucket_start=?",[$currentDayAt])==='0');
    $oldDayAt=gmdate('Y-m-d 00:00:00',$oldDay);$oldDayNextAt=gmdate('Y-m-d 00:00:00',$oldDayNext);
    snmp_rollup_db_t('raw pruning waits for its hourly aggregate',
        snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id=1 AND observed_at>=? AND observed_at<?",[$aBucket,gmdate('Y-m-d H:i:s',$hourA+3600)])==='0'
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE tenant_id=1 AND bucket_kind='hour' AND bucket_start=?",[$aBucket])==='1');
    snmp_rollup_db_t('interface raw pruning waits for all six exact hourly metrics',
        snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_interface_metric_samples
          WHERE tenant_id=1 AND observed_at>=? AND observed_at<?",[$aBucket,gmdate('Y-m-d H:i:s',$hourA+3600)])==='0'
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
          WHERE tenant_id=1 AND device_id=1000 AND if_index=1 AND bucket_kind='day'
            AND bucket_start=?",[gmdate('Y-m-d 00:00:00',$hourA)])==='6');
    snmp_rollup_db_t('hourly pruning waits for its daily aggregate',
        snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE tenant_id=1 AND bucket_kind='hour' AND bucket_start>=? AND bucket_start<?",[$oldDayAt,$oldDayNextAt])==='0'
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE tenant_id=1 AND bucket_kind='day' AND bucket_start=?",[$oldDayAt])==='1');
    $marks=implode(',',array_fill(0,count($terminalIds),'?'));
    $remaining=$pdo->prepare("SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND id IN ($marks)");
    $remaining->execute($terminalIds);
    snmp_rollup_db_t('terminal retention is batch bounded and preserves the referenced last run',
        (int)$remaining->fetchColumn()===1
        &&snmp_rollup_db_scalar($pdo,'SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND id=?',[$protectedRun])==='1');
    snmp_rollup_db_t('stale cancellation closes only the obsolete generation',
        snmp_rollup_db_scalar($pdo,'SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND id=?',[$staleRun])==='cancelled'
        &&snmp_rollup_db_scalar($pdo,'SELECT finished_at>=started_at FROM network_poll_runs WHERE tenant_id=1 AND id=?',[$staleRun])==='1'
        &&snmp_rollup_db_scalar($pdo,'SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND id=?',[$currentRun])==='running');
    $staleInterfaceState=$pdo->prepare('SELECT run_status,started_at,finished_at FROM network_interface_runs WHERE tenant_id=1 AND id=?');
    $staleInterfaceState->execute([$staleInterfaceRun]);$staleInterfaceResult=$staleInterfaceState->fetch();
    $quietInterface=$pdo->query("SELECT rate_state,in_bps,out_bps FROM network_interfaces
      WHERE tenant_id=1 AND device_id=1000 AND if_index=1")->fetch();
    snmp_rollup_db_t('real cron atomically closes the captured stale interface batch and invalidates retained rates',
        str_contains($invoke1['out'],'interface_stale_closed=1')
        &&$staleInterfaceResult['run_status']==='cancelled'
        &&$staleInterfaceResult['finished_at']>=$staleInterfaceResult['started_at']
        &&$quietInterface['rate_state']==='unavailable'
        &&$quietInterface['in_bps']===null&&$quietInterface['out_bps']===null);
    $staleLldpState=$pdo->prepare('SELECT run_status,started_at,finished_at FROM network_lldp_runs WHERE tenant_id=1 AND id=?');
    $staleLldpState->execute([$staleLldpRun]);$staleLldpResult=$staleLldpState->fetch();
    snmp_rollup_db_t('real cron atomically closes the captured stale LLDP batch with a clock-safe finish',
        str_contains($invoke1['out'],'lldp_stale_closed=1')
        &&$staleLldpResult['run_status']==='cancelled'
        &&$staleLldpResult['finished_at']>=$staleLldpResult['started_at']);

    $invoke2=snmp_rollup_db_run_cron($cron);snmp_rollup_db_t('second real cron invocation succeeds',$invoke2['exit']===0);
    snmp_rollup_db_t('an empty-hour gap does not stall the next complete raw hour',
        snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE tenant_id=1 AND bucket_kind='hour' AND bucket_start=?",[$bBucket])==='1');
    snmp_rollup_db_t('interface rollup independently advances its next complete per-interface hour',
        snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
          WHERE tenant_id=1 AND device_id=1000 AND if_index=1 AND bucket_kind='hour' AND bucket_start=?",[$bBucket])==='6');
    snmp_rollup_db_t('only one complete day advances per invocation',
        snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE tenant_id=1 AND bucket_kind='day' AND bucket_start=?",[$oldDayNextAt])==='1'
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE tenant_id=1 AND bucket_kind='day' AND bucket_start=?",[gmdate('Y-m-d 00:00:00',$hourA)])==='0');
    $remaining->execute($terminalIds);
    snmp_rollup_db_t('a later invocation continues the bounded terminal batch',
        (int)$remaining->fetchColumn()===0
        &&snmp_rollup_db_scalar($pdo,'SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND id=?',[$protectedRun])==='1');

    $invoke3=snmp_rollup_db_run_cron($cron);snmp_rollup_db_t('third real cron invocation succeeds',$invoke3['exit']===0);
    $dayA=gmdate('Y-m-d 00:00:00',$hourA);
    snmp_rollup_db_t('the next complete day advances after its hourly cursor is ready',
        snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_device_metric_rollups WHERE tenant_id=1 AND bucket_kind='day' AND bucket_start=?",[$dayA])==='1');
    $snapshot=$pdo->query("SELECT tenant_id,device_id,bucket_kind,bucket_start,metric_key,sample_count,
      minimum_value,maximum_value,value_sum,average_value,first_observed_at,last_observed_at
      FROM network_device_metric_rollups ORDER BY tenant_id,device_id,bucket_kind,bucket_start,metric_key")->fetchAll();
    $interfaceSnapshot=$pdo->query("SELECT tenant_id,device_id,if_index,bucket_kind,bucket_start,metric_key,
      sample_count,minimum_value,maximum_value,value_sum,average_value,first_observed_at,last_observed_at
      FROM network_interface_metric_rollups ORDER BY tenant_id,device_id,if_index,bucket_kind,bucket_start,metric_key")->fetchAll();
    $invoke4=snmp_rollup_db_run_cron($cron);snmp_rollup_db_t('no-work rerun succeeds',$invoke4['exit']===0);
    $after=$pdo->query("SELECT tenant_id,device_id,bucket_kind,bucket_start,metric_key,sample_count,
      minimum_value,maximum_value,value_sum,average_value,first_observed_at,last_observed_at
      FROM network_device_metric_rollups ORDER BY tenant_id,device_id,bucket_kind,bucket_start,metric_key")->fetchAll();
    $interfaceAfter=$pdo->query("SELECT tenant_id,device_id,if_index,bucket_kind,bucket_start,metric_key,
      sample_count,minimum_value,maximum_value,value_sum,average_value,first_observed_at,last_observed_at
      FROM network_interface_metric_rollups ORDER BY tenant_id,device_id,if_index,bucket_kind,bucket_start,metric_key")->fetchAll();
    snmp_rollup_db_t('no-work rerun is idempotent',$after===$snapshot&&$interfaceAfter===$interfaceSnapshot);
    snmp_rollup_db_t('current raw samples remain untouched for both tenants',
        snmp_rollup_db_scalar($pdo,'SELECT COUNT(*) FROM network_device_metric_samples WHERE observed_at>=?',[$currentHourAt])==='2');
    snmp_rollup_db_t('current interface sample remains raw and is never materialized into the open hour',
        snmp_rollup_db_scalar($pdo,'SELECT COUNT(*) FROM network_interface_metric_samples WHERE observed_at>=?',[$currentHourAt])==='1'
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
          WHERE bucket_kind='hour' AND bucket_start=?",[$currentHourAt])==='0');

    /* Crash-recovery shape: an old day with two sample-bearing hours must not publish a partial day or
       release its first hourly aggregate after only one bounded maintenance invocation. */
    $partialDay=$currentDay-60*86400;$partialHourA=$partialDay+8*3600;$partialHourB=$partialDay+9*3600;
    $addInterfaceSample(1,100,101,1000,$partialHourA+600,7);
    $addInterfaceSample(1,100,101,1000,$partialHourB+600,11);
    $partialDayAt=gmdate('Y-m-d 00:00:00',$partialDay);
    $partialHourAAt=gmdate('Y-m-d H:00:00',$partialHourA);
    $partialHourBAt=gmdate('Y-m-d H:00:00',$partialHourB);
    $invoke5=snmp_rollup_db_run_cron($cron);
    snmp_rollup_db_t('partial old day first pass succeeds without publishing or pruning incomplete day evidence',
        $invoke5['exit']===0
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
          WHERE tenant_id=1 AND device_id=1000 AND if_index=1 AND bucket_kind='hour'
            AND bucket_start=?",[$partialHourAAt])==='6'
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
          WHERE tenant_id=1 AND device_id=1000 AND if_index=1 AND bucket_kind='day'
            AND bucket_start=?",[$partialDayAt])==='0');
    $invoke6=snmp_rollup_db_run_cron($cron);
    $completePartialDay=$pdo->prepare("SELECT sample_count,value_sum FROM network_interface_metric_rollups
      WHERE tenant_id=1 AND device_id=1000 AND if_index=1 AND bucket_kind='day'
        AND bucket_start=? AND metric_key='in_bps'");
    $completePartialDay->execute([$partialDayAt]);$partialDayRow=$completePartialDay->fetch();
    snmp_rollup_db_t('second pass publishes the complete day before releasing both old hourly rows',
        $invoke6['exit']===0&&is_array($partialDayRow)&&(int)$partialDayRow['sample_count']===2
        &&(float)$partialDayRow['value_sum']===18.0
        &&snmp_rollup_db_scalar($pdo,"SELECT COUNT(*) FROM network_interface_metric_rollups
          WHERE tenant_id=1 AND device_id=1000 AND if_index=1 AND bucket_kind='hour'
            AND bucket_start IN (?,?)",[$partialHourAAt,$partialHourBAt])==='0');
}catch(Throwable$e){fwrite(STDERR,'SNMP health rollup DB test error: '.$e->getMessage()."\n");$fails++;}
finally{
    if($tempRoot!=='')snmp_rollup_db_remove_tree($tempRoot);
    if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}
}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
