<?php
/** Destructive MySQL 8 proof for the SNMP interface-history schema, loaded as plain SQL. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allow=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allow!=='YES'||preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)!==1){
    fwrite(STDERR,"SNMP interface-history migration DB test requires the explicit throwaway test DB environment\n");exit(2);
}
$schema=$base.'_snmp_ifhistory';if(preg_match('/^[a-zA-Z0-9_]+$/D',$schema)!==1||strlen($schema)>64)exit(2);
$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";$passes=0;$fails=0;
function snmp_ifh_db_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function snmp_ifh_db_throws(callable$fn):bool{try{$fn();}catch(Throwable$e){return true;}return false;}
require_once __DIR__.'/sql_file.php';

try{
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin=new PDO($dsn,$user,$pass,$options);$admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$options);$pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,PRIMARY KEY(id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE network_devices(tenant_id INT UNSIGNED NOT NULL,id BIGINT UNSIGNED NOT NULL,
        UNIQUE KEY uq_netdev_tenant_id(tenant_id,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE network_interface_runs(tenant_id INT UNSIGNED NOT NULL,device_id BIGINT UNSIGNED NOT NULL,
        id BIGINT UNSIGNED NOT NULL,UNIQUE KEY uq_netifrun_owner_id(tenant_id,device_id,id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('INSERT INTO tenants(id)VALUES(1),(2)');
    $pdo->exec('INSERT INTO network_devices(tenant_id,id)VALUES(1,1000),(2,2000)');
    $pdo->exec('INSERT INTO network_interface_runs(tenant_id,device_id,id)VALUES(1,1000,10),(2,2000,20)');

    mp_test_execute_sql_file($pdo,mp_test_migration('2026-08-16_phase7_3_snmp_interface_history.sql'));
    snmp_ifh_db_t('both history tables are created empty',
        (int)$pdo->query('SELECT (SELECT COUNT(*) FROM network_interface_metric_samples)+(SELECT COUNT(*) FROM network_interface_metric_rollups)')->fetchColumn()===0);

    $sample=$pdo->prepare("INSERT INTO network_interface_metric_samples
      (tenant_id,device_id,if_index,interface_run_id,observed_at,sys_uptime_ticks,
       counter_discontinuity_ticks,in_octets,out_octets,in_discards,in_errors,out_discards,out_errors,
       traffic_state,in_bps,out_bps,reliability_state,in_discards_per_sec,in_errors_per_sec,
       out_discards_per_sec,out_errors_per_sec)
      VALUES(1,1000,1,10,'2026-08-16 10:15:00',100000,500,1000,2000,1,2,3,4,
       'learning',NULL,NULL,'learning',NULL,NULL,NULL,NULL)");$sample->execute();
    snmp_ifh_db_t('one valid exact-interface learning sample persists without a fabricated rate',
        (int)$pdo->query('SELECT COUNT(*) FROM network_interface_metric_samples')->fetchColumn()===1);
    snmp_ifh_db_t('run/interface replay uniqueness and tenant lineage are database enforced',
        snmp_ifh_db_throws(static fn()=>$sample->execute())
        &&snmp_ifh_db_throws(static fn()=>$pdo->exec("UPDATE network_interface_metric_samples
          SET tenant_id=2 WHERE tenant_id=1 AND id=1")));
    snmp_ifh_db_t('Counter32 overflow and current-without-rate corruption are rejected',
        snmp_ifh_db_throws(static fn()=>$pdo->exec('UPDATE network_interface_metric_samples SET in_errors=4294967296 WHERE id=1'))
        &&snmp_ifh_db_throws(static fn()=>$pdo->exec("UPDATE network_interface_metric_samples SET reliability_state='current' WHERE id=1")));

    $pdo->exec("INSERT INTO network_interface_metric_rollups
      (tenant_id,device_id,if_index,bucket_kind,bucket_start,metric_key,sample_count,minimum_value,
       maximum_value,value_sum,average_value,first_observed_at,last_observed_at)
      VALUES(1,1000,1,'hour','2026-08-16 10:00:00','in_bps',2,10,20,30,15,
       '2026-08-16 10:15:00','2026-08-16 10:30:00')");
    snmp_ifh_db_t('one valid per-interface hourly aggregate persists',
        (int)$pdo->query('SELECT COUNT(*) FROM network_interface_metric_rollups')->fetchColumn()===1);
    snmp_ifh_db_t('misaligned buckets and impossible aggregate math are rejected',
        snmp_ifh_db_throws(static fn()=>$pdo->exec("UPDATE network_interface_metric_rollups SET bucket_start='2026-08-16 10:01:00'"))
        &&snmp_ifh_db_throws(static fn()=>$pdo->exec('UPDATE network_interface_metric_rollups SET average_value=21')));
}catch(Throwable$e){fwrite(STDERR,'SNMP interface-history migration DB test failed: '.$e->getMessage()."\n");$fails++;}
finally{if(isset($admin)&&$admin instanceof PDO)try{$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$e){$fails++;}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
