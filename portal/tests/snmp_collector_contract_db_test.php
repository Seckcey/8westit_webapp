<?php
/** MySQL 8 proof for tenant-safe collector election, lease fencing, renewal and release. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }

$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:''); $port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:''); $pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:''); $allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'||!preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)){
    fwrite(STDERR,"SNMP collector DB test requires the explicit throwaway test DB environment\n"); exit(2);
}
$schema=$base.'_snmp_collector';
if(!preg_match('/^[a-zA-Z0-9_]+$/',$schema)||strlen($schema)>64){fwrite(STDERR,"derived test schema is unsafe\n");exit(2);}
$quoted='`'.$schema.'`'; $serverDsn="mysql:host=$host;port=$port;charset=utf8mb4";
$passes=0;$fails=0;
function snmp_contract_db_t(string $name,bool $ok):void{global $passes,$fails;if($ok){$passes++;echo "ok $name\n";}else{$fails++;echo "FAIL $name\n";}}

$tmpParent=realpath(sys_get_temp_dir()); $prefix='mp-snmp-contract-db-';
if($tmpParent===false){fwrite(STDERR,"no temp directory\n");exit(2);} $root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string $dir)use($tmpParent,$prefix):void{
    if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;
    $realN=str_replace('\\','/',$real);$parentN=str_replace('\\','/',$tmpParent);
    if(strpos($realN,$parentN.'/')!==0||strncmp(basename($realN),$prefix,strlen($prefix))!==0)return;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);
};
register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});

try{
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin=new PDO($serverDsn,$user,$pass,$options);$admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($serverDsn.';dbname='.$schema,$user,$pass,$options);$pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec("CREATE TABLE agents(
        id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,site_id INT UNSIGNED NULL,
        is_archived TINYINT(1) NOT NULL DEFAULT 0,os_name VARCHAR(128) NOT NULL DEFAULT '',last_seen_at DATETIME NULL,
        agent_version VARCHAR(32) NOT NULL DEFAULT '',capabilities_json TEXT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    define('MP_SNMP_APPLIER_PURE_TESTS',true);
    require_once dirname(__DIR__,2).'/tools/deploy/apply_snmp_foundation_migration.php';
    $migration=file_get_contents(dirname(__DIR__).'/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql');
    if(!is_string($migration))throw new RuntimeException('migration unreadable');
    $statements=mp_snmp_split_statements(mp_snmp_exec_section(str_replace(["\r\n","\r"],"\n",$migration)));
    snmp_contract_db_t('protected payload parser admits exactly the pinned eight-statement shape',mp_snmp_payload_shape_valid($statements));
    foreach($statements as $statement)$pdo->exec($statement);
    $snapshot=mp_snmp_snapshot($pdo,$schema);
    snmp_contract_db_t('protected verifier accepts the exact six-table post-state',!empty($snapshot['schema_ok'])&&empty($snapshot['drift'])&&(int)$snapshot['row_count']===0);

    if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))throw new RuntimeException('fixture mkdir failed');
    $portal=dirname(__DIR__);
    foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php',
        'snmp_polling.php','snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php',
        'snmp_health_pilot.php','snmp_health_assignment.php']as$file)
        if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))throw new RuntimeException("fixture copy failed: $file");
    $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],
        'network_snmp'=>['discovery_enabled'=>true,'polling_enabled'=>false,'allow_v2c'=>false,'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180]];
    $configText="<?php\nreturn ".var_export($config,true).";\n";
    if(file_put_contents($root.'/portal/config/config.php',$configText)===false)throw new RuntimeException('fixture config failed');
    require_once $root.'/portal/lib/snmp_collector_contract.php';
    require_once $root.'/portal/lib/snmp_health_assignment.php';
    $healthSettings=['polling_enabled'=>true,'credential_master_key_b64'=>base64_encode(str_repeat('K',32))];
    $healthClock=new DateTimeImmutable('2026-08-13T12:00:00Z');
    $healthWindow=['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>11,'agent_id'=>101,
        'duration_hours'=>24,'started_at'=>'2026-08-13T11:00:00Z','expires_at'=>'2026-08-14T11:00:00Z',
        'targets'=>[['profile_id'=>100,'collector_id'=>1,'device_id'=>1,'ip'=>'10.0.0.1','credential_id'=>10,
            'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha256','privacy_protocol'=>'aes128',
            'polling_interval_sec'=>300]]];
    snmp_contract_db_t('mixed deploy detects that recurring-health tables are not installed',
        !snmp_collector_health_runs_available($pdo)&&!snmp_collector_health_schema_available($pdo)
        &&!snmp_health_runtime_ready($healthSettings,$pdo,$healthWindow,$healthClock));
    $pdo->exec('CREATE TABLE network_poll_runs(id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    snmp_contract_db_t('a partial migration prefix cannot advertise recurring health work',
        snmp_collector_health_runs_available($pdo)&&!snmp_collector_health_schema_available($pdo)
        &&!snmp_health_runtime_ready($healthSettings,$pdo,$healthWindow,$healthClock));
    $pdo->exec('DROP TABLE network_poll_runs');

    $pdo->exec("INSERT INTO tenants(id,status) VALUES(1,'active'),(2,'active')");
    $pdo->exec('INSERT INTO users(id,tenant_id) VALUES(1,1),(2,2)');
    $pdo->exec('INSERT INTO clients(id,tenant_id) VALUES(11,1),(21,2)');
    $pdo->exec('INSERT INTO sites(id,client_id) VALUES(111,11),(211,21)');
    $pdo->exec("INSERT INTO agents(id,tenant_id,client_id,site_id,is_archived,os_name,last_seen_at,agent_version,capabilities_json) VALUES
        (101,1,11,111,0,'Microsoft Windows Server 2022','2026-08-13 11:59:50','1.17.0','[\"snmp_collector\"]'),
        (102,1,11,111,0,'Microsoft Windows 11','2026-08-13 11:59:50','1.17.0','[\"snmp_collector\"]'),
        (201,2,21,211,0,'Microsoft Windows Server 2022','2026-08-13 11:59:50','1.17.0','[\"snmp_collector\"]')");
    $pdo->exec("INSERT INTO network_credentials(id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,is_active) VALUES
        (10,1,11,'t1-v3','v3','auth_priv','poller','sha256','aes128',REPEAT(0x41,29),1),
        (20,2,21,'t2-v3','v3','auth_priv','poller','sha256','aes128',REPEAT(0x42,29),1)");
    $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled) VALUES
        (100,1,11,111,10,'overlap-a',JSON_ARRAY('10.0.0.0/24'),1),
        (200,2,21,211,20,'overlap-b',JSON_ARRAY('10.0.0.0/24'),1)");
    $pdo->exec("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled) VALUES
        (1,100,101,'primary',100,1),(1,100,102,'standby',1,1),(2,200,201,'primary',100,1)");

    $at=new DateTimeImmutable('2026-08-13 12:00:00',new DateTimeZone('UTC'));
    /* This fixture exercises discovery explicitly. Passing the reviewed settings array keeps the
       test hermetic: real-config reads intentionally fail closed when the fixed production stop-
       marker parent is unavailable on an ephemeral CI host. */
    $discoverySettings=['discovery_enabled'=>true,'polling_enabled'=>false,'allow_v2c'=>false,
        'max_profile_hosts'=>4096,'collector_lease_sec'=>180,'collector_stale_after_sec'=>180];
    $disabled=snmp_collector_claim($pdo,101,$at,['discovery_enabled'=>false]);
    $disabledRow=$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=100')->fetch();
    snmp_contract_db_t('default-off discovery gate refuses before any lease write',($disabled['status']??'')==='disabled'&&is_array($disabledRow)&&$disabledRow['lease_owner_agent_id']===null);
    $claim1=snmp_collector_claim($pdo,101,$at,$discoverySettings);
    snmp_contract_db_t('tenant-one primary receives its exact assignment',($claim1['status']??'')==='assigned'&&($claim1['lease']['profile_id']??0)===100&&($claim1['lease']['tenant_id']??0)===1);
    $token1=(string)($claim1['lease']['lease_token']??'');
    snmp_contract_db_t('assignment returns only a credential reference, never the encrypted or plaintext secret',isset($claim1['lease']['credential_id'])&&!isset($claim1['lease']['secret_enc'])&&!str_contains(json_encode($claim1),'AAAAAAAA'));
    $stored=$pdo->query('SELECT lease_token_hash,lease_generation FROM network_scan_profiles WHERE id=100')->fetch();
    snmp_contract_db_t('database stores only the token hash and first fencing generation',is_array($stored)&&$stored['lease_token_hash']===hash('sha256',$token1)&&$stored['lease_token_hash']!==$token1&&(int)$stored['lease_generation']===1);
    $sameSecond=snmp_collector_renew($pdo,101,$token1,$at,$discoverySettings);
    snmp_contract_db_t('same-second renewal is idempotent when MySQL reports zero changed rows',($sameSecond['status']??'')==='renewed'&&($sameSecond['generation']??0)===1&&($sameSecond['expires_at']??'')==='2026-08-13 12:03:00');
    $selfRetry=snmp_collector_claim($pdo,101,$at->modify('+1 second'),$discoverySettings);
    $selfRetryGeneration=(int)$pdo->query('SELECT lease_generation FROM network_scan_profiles WHERE id=100')->fetchColumn();
    snmp_contract_db_t('a retried claim cannot replace its own live lease or mint another generation',($selfRetry['status']??'')==='no_assignment'&&$selfRetryGeneration===1);

    $standby=snmp_collector_claim($pdo,102,$at->modify('+5 seconds'),$discoverySettings);
    snmp_contract_db_t('standby cannot overlap an active primary lease',($standby['status']??'')==='no_assignment');
    $claim2=snmp_collector_claim($pdo,201,$at,$discoverySettings);
    snmp_contract_db_t('overlapping CIDR in tenant two resolves only to tenant two',($claim2['status']??'')==='assigned'&&($claim2['lease']['profile_id']??0)===200&&($claim2['lease']['tenant_id']??0)===2);
    $token2=(string)($claim2['lease']['lease_token']??'');
    $crossTenant=snmp_collector_renew($pdo,101,$token2,$at->modify('+20 seconds'),$discoverySettings);
    snmp_contract_db_t('a valid foreign-tenant token is indistinguishable from an invalid lease',($crossTenant['status']??'')==='invalid_lease');

    $forged=snmp_collector_renew($pdo,101,str_repeat('A',43),$at->modify('+20 seconds'),$discoverySettings);
    snmp_contract_db_t('forged lease token is refused',($forged['status']??'')==='invalid_lease');
    $renewed=snmp_collector_renew($pdo,101,$token1,$at->modify('+30 seconds'),$discoverySettings);
    snmp_contract_db_t('owner renews without changing fencing generation',($renewed['status']??'')==='renewed'&&($renewed['generation']??0)===1&&($renewed['expires_at']??'')==='2026-08-13 12:03:30');

    $pdo->exec("UPDATE agents SET last_seen_at='2026-08-13 11:00:00' WHERE id=101");
    $blocked=snmp_collector_claim($pdo,102,$at->modify('+60 seconds'),$discoverySettings);
    snmp_contract_db_t('fresh standby still waits for the old lease to expire',($blocked['status']??'')==='no_assignment');
    $pdo->exec("UPDATE agents SET last_seen_at='2026-08-13 12:03:30' WHERE id=102");
    $takeover=snmp_collector_claim($pdo,102,$at->modify('+211 seconds'),$discoverySettings);
    $tokenStandby=(string)($takeover['lease']['lease_token']??'');
    snmp_contract_db_t('standby takes over only after expiry with a higher fencing generation',($takeover['status']??'')==='assigned'&&($takeover['lease']['profile_id']??0)===100&&($takeover['lease']['generation']??0)===2);
    $oldRenew=snmp_collector_renew($pdo,101,$token1,$at->modify('+212 seconds'),$discoverySettings);
    snmp_contract_db_t('superseded token cannot renew the replacement lease',($oldRenew['status']??'')==='invalid_lease');
    $release=snmp_collector_release($pdo,102,$tokenStandby);
    $released=$pdo->query('SELECT lease_owner_agent_id,lease_token_hash,lease_generation FROM network_scan_profiles WHERE id=100')->fetch();
    snmp_contract_db_t('release clears bearer state but retains monotonic fencing generation',($release['status']??'')==='released'&&is_array($released)&&$released['lease_owner_agent_id']===null&&$released['lease_token_hash']===null&&(int)$released['lease_generation']===2);

    /* A second process races the primary and standby against one empty profile. Row locking plus the
       deterministic election must produce exactly one live owner and no cross-tenant assignment. */
    $pdo->exec("UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=1 AND profile_id=100");
    $pdo->exec("INSERT INTO network_scan_profiles(id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,is_enabled) VALUES
        (101,1,11,111,10,'race',JSON_ARRAY('10.1.0.0/24'),1)");
    $pdo->exec("INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled) VALUES
        (1,101,101,'primary',100,1),(1,101,102,'standby',1,1)");
    $pdo->exec("UPDATE agents SET last_seen_at='2026-08-13 12:09:55' WHERE id IN(101,102)");
    $child=$root.'/claim.php';
    $childCode="<?php declare(strict_types=1); require ".var_export($root.'/portal/lib/snmp_collector_contract.php',true)."; ".
        '$settings='.var_export($discoverySettings,true).'; '.
        '$r=snmp_collector_claim(db(),(int)$argv[1],new DateTimeImmutable($argv[2],new DateTimeZone("UTC")),$settings); echo json_encode($r);';
    if(file_put_contents($child,$childCode)===false)throw new RuntimeException('child fixture failed');
    $procs=[];
    foreach([101,102]as$aid){$pipes=[];$proc=proc_open([PHP_BINARY,$child,(string)$aid,'2026-08-13 12:10:00'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,$root);if(!is_resource($proc))throw new RuntimeException('could not start race child');fclose($pipes[0]);$procs[]=[$proc,$pipes];}
    $race=[];
    foreach($procs as[$proc,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);if($code!==0)throw new RuntimeException('race child failed');$race[]=json_decode((string)$out,true);}
    $statuses=array_map(static fn($r)=>(string)($r['status']??''),$race);sort($statuses);
    $owner=(int)$pdo->query('SELECT lease_owner_agent_id FROM network_scan_profiles WHERE id=101')->fetchColumn();
    snmp_contract_db_t('concurrent primary/standby claims create exactly one primary-owned lease',$statuses===['assigned','no_assignment']&&$owner===101);

    /* Terminal cadence is profile-local and independent of lease state. Success keeps the configured
       discovery interval; failed/cancelled attempts receive a bounded retry schedule. */
    $pdo->exec("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,finished_at)
        VALUES(1,100,101,'completed','2026-08-13 12:00:00','2026-08-13 12:00:00')");
    snmp_contract_db_t('completed discovery honors the full configured interval',
        !snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-13 17:59:59',new DateTimeZone('UTC')))
        && snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-13 18:00:00',new DateTimeZone('UTC'))));
    $pdo->exec("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,failure_code,queued_at,finished_at)
        VALUES(1,100,101,'failed','timeout','2026-08-13 18:00:00','2026-08-13 18:00:00')");
    snmp_contract_db_t('first failed attempt cannot hot-loop and becomes due after one minute',
        !snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-13 18:00:59',new DateTimeZone('UTC')))
        && snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-13 18:01:00',new DateTimeZone('UTC'))));
    $pdo->exec("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,failure_code,queued_at,finished_at)
        VALUES(1,100,101,'cancelled','lease_released','2026-08-13 18:01:00','2026-08-13 18:01:00')");
    snmp_contract_db_t('second failed or cancelled attempt waits five minutes',
        !snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-13 18:05:59',new DateTimeZone('UTC')))
        && snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-13 18:06:00',new DateTimeZone('UTC'))));
    $pdo->exec("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,failure_code,queued_at,finished_at)
        VALUES(1,100,101,'failed','transport_error','2026-08-13 18:06:00','2026-08-13 18:06:00'),
              (1,100,101,'failed','transport_error','2026-08-13 18:21:00','2026-08-13 18:21:00')");
    snmp_contract_db_t('third and later terminal failures cap at fifteen minutes',
        !snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-13 18:35:59',new DateTimeZone('UTC')))
        && snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-13 18:36:00',new DateTimeZone('UTC'))));
    $pdo->exec("INSERT INTO network_scan_runs(tenant_id,profile_id,collector_agent_id,run_status,queued_at,finished_at)
        VALUES(1,100,101,'partial','2026-08-13 18:36:00','2026-08-13 18:36:00')");
    snmp_contract_db_t('partial success resets retry backoff and restores discovery cadence',
        !snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-14 00:35:59',new DateTimeZone('UTC')))
        && snmp_collector_profile_due($pdo,1,100,360,new DateTimeImmutable('2026-08-14 00:36:00',new DateTimeZone('UTC'))));

    $afterRows=mp_snmp_snapshot($pdo,$schema);
    snmp_contract_db_t('protected verifier accepts exact schema after legitimate runtime rows exist',!empty($afterRows['schema_ok'])&&empty($afterRows['drift']));
}catch(Throwable$e){fwrite(STDERR,'SNMP collector DB test error: '.$e->getMessage()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO){try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}}
echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
