<?php
/** Destructive MySQL 8 proof for the exact typed SNMP network-rule protected schema. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allow=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allow!=='YES'||preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)!==1){
    fwrite(STDERR,"SNMP network-rule migration DB test requires the explicit throwaway test DB environment\n");exit(2);
}
$schema=$base.'_snmp_nrules';if(preg_match('/^[a-zA-Z0-9_]+$/D',$schema)!==1||strlen($schema)>64)exit(2);
$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";$passes=0;$fails=0;
function snmp_nrule_db_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function snmp_nrule_db_throws(callable$fn):bool{try{$fn();}catch(Throwable$e){return true;}return false;}
define('MP_SNMP_NRULE_MIG_APPLIER_PURE_TESTS',true);
require_once __DIR__.'/../apply_snmp_network_rules_migration.php';

try{
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin=new PDO($dsn,$user,$pass,$options);$admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$options);$pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("CREATE TABLE tenants(id INT UNSIGNED NOT NULL,PRIMARY KEY(id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE network_devices(tenant_id INT UNSIGNED NOT NULL,id BIGINT UNSIGNED NOT NULL,
        UNIQUE KEY uq_netdev_tenant_id(tenant_id,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE network_interfaces(tenant_id INT UNSIGNED NOT NULL,device_id BIGINT UNSIGNED NOT NULL,
        if_index INT UNSIGNED NOT NULL,PRIMARY KEY(tenant_id,device_id,if_index))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('INSERT INTO tenants(id)VALUES(1),(2)');
    $pdo->exec('INSERT INTO users(id,tenant_id)VALUES(11,1),(21,2)');
    $pdo->exec('INSERT INTO network_devices(tenant_id,id)VALUES(1,1000),(2,2000)');
    $pdo->exec('INSERT INTO network_interfaces(tenant_id,device_id,if_index)VALUES(1,1000,1),(2,2000,1)');

    $migration=file_get_contents(__DIR__.'/../../../portal/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql');
    if(!is_string($migration))throw new RuntimeException('migration unavailable');
    $statements=mp_snmp_nrule_mig_split(mp_snmp_nrule_mig_exec_section(str_replace(["\r\n","\r"],"\n",$migration)));
    $absent=mp_snmp_nrule_mig_snapshot($pdo,$schema);
    snmp_nrule_db_t('true absence is an empty resumable prefix without drift',
        $absent['partial_create_ok']===true&&$absent['drift']===false&&$absent['present_tables']===[]);
    $pdo->exec($statements[0]);$pdo->exec($statements[1]);$pdo->exec($statements[2]);
    $prefix=mp_snmp_nrule_mig_snapshot($pdo,$schema);
    snmp_nrule_db_t('one exact empty table is a resumable ordered prefix',
        $prefix['partial_create_ok']===true&&$prefix['drift']===false
        &&$prefix['present_tables']===['network_rule_policies']);
    for($i=3;$i<count($statements);$i++)$pdo->exec($statements[$i]);
    $exact=mp_snmp_nrule_mig_snapshot($pdo,$schema);
    snmp_nrule_db_t('all four exact empty tables satisfy the protected contract',
        $exact['schema_ok']===true&&$exact['row_count']===0&&$exact['mismatches']===[]);

    $policy=$pdo->prepare("INSERT INTO network_rule_policies
        (tenant_id,device_id,if_index,rule_kind,direction,severity,threshold_value,clear_threshold_value,
         sustain_count,clear_count,is_enabled,notifications_enabled)
        VALUES(1,1000,1,'utilization','any','critical',80,70,2,2,1,1)");$policy->execute();
    $policyId=(int)$pdo->lastInsertId();
    snmp_nrule_db_t('one exact-interface policy persists with no implicit activation row',
        $policyId>0&&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_states')->fetchColumn()===0
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_rule_alerts')->fetchColumn()===0);
    snmp_nrule_db_t('policy tenant/interface lineage and notification gate are database enforced',
        snmp_nrule_db_throws(static fn()=>$pdo->exec("INSERT INTO network_rule_policies
          (tenant_id,device_id,if_index,rule_kind,direction,is_enabled) VALUES(1,2000,1,'link_down','any',1)"))
        &&snmp_nrule_db_throws(static fn()=>$pdo->exec("INSERT INTO network_rule_policies
          (tenant_id,device_id,if_index,rule_kind,direction,is_enabled,notifications_enabled)
          VALUES(1,1000,1,'link_down','any',0,1)")));
    snmp_nrule_db_t('rule kind, direction and hysteresis shape are database enforced',
        snmp_nrule_db_throws(static fn()=>$pdo->exec("INSERT INTO network_rule_policies
          (tenant_id,device_id,if_index,rule_kind,direction,threshold_value,clear_threshold_value)
          VALUES(1,1000,1,'link_down','in',1,0)"))
        &&snmp_nrule_db_throws(static fn()=>$pdo->exec("UPDATE network_rule_policies
          SET clear_threshold_value=threshold_value WHERE id=$policyId")));

    $pdo->exec("INSERT INTO network_rule_states
      (tenant_id,policy_id,device_id,if_index,last_interface_run_id,condition_state,breach_streak,
       clear_streak,observed_value,last_evaluated_at)
      VALUES(1,$policyId,1000,1,10,'breach',2,0,85,'2026-08-16 10:00:00')");
    snmp_nrule_db_t('state shape refuses impossible mixed streaks',
        snmp_nrule_db_throws(static fn()=>$pdo->exec("UPDATE network_rule_states SET clear_streak=1 WHERE policy_id=$policyId")));

    $pdo->exec("INSERT INTO network_rule_alerts
      (tenant_id,policy_id,device_id,if_index,rule_kind,direction,severity,status,
       notification_snapshot_enabled,opened_interface_run_id,last_interface_run_id,
       threshold_snapshot,clear_threshold_snapshot,opened_value,observed_value,message,opened_at,last_observed_at)
      VALUES(1,$policyId,1000,1,'utilization','any','critical','open',1,10,10,80,70,85,85,
       'uplink utilization','2026-08-16 10:00:00','2026-08-16 10:00:00')");
    $alertId=(int)$pdo->lastInsertId();
    snmp_nrule_db_t('generated active key refuses a second active episode for one policy',
        snmp_nrule_db_throws(static fn()=>$pdo->exec("INSERT INTO network_rule_alerts
          (tenant_id,policy_id,device_id,if_index,rule_kind,direction,severity,
           opened_interface_run_id,last_interface_run_id,threshold_snapshot,clear_threshold_snapshot,
           opened_value,observed_value,opened_at,last_observed_at)
          VALUES(1,$policyId,1000,1,'utilization','any','critical',11,11,80,70,90,90,
           '2026-08-16 10:01:00','2026-08-16 10:01:00')")));
    snmp_nrule_db_t('ack and resolution timestamp lifecycle is database enforced',
        snmp_nrule_db_throws(static fn()=>$pdo->exec("UPDATE network_rule_alerts SET status='acked' WHERE id=$alertId"))
        &&snmp_nrule_db_throws(static fn()=>$pdo->exec("UPDATE network_rule_alerts
          SET status='resolved',resolved_at='2026-08-16 09:59:00',last_observed_at='2026-08-16 09:59:00',
              resolution_reason='recovered' WHERE id=$alertId")));
    $pdo->exec("UPDATE network_rule_alerts SET status='acked',acked_at='2026-08-16 10:01:00',acked_by=11,
        last_observed_at='2026-08-16 10:01:00' WHERE id=$alertId");
    $pdo->exec("UPDATE network_rule_alerts SET status='resolved',last_interface_run_id=12,observed_value=65,
        last_observed_at='2026-08-16 10:02:00',resolved_at='2026-08-16 10:02:00',resolution_reason='recovered'
        WHERE id=$alertId");
    $pdo->exec("INSERT INTO network_rule_deliveries
      (tenant_id,network_rule_alert_id,event,channel,target) VALUES(1,$alertId,'resolve','email','noc@example.test')");
    snmp_nrule_db_t('delivery edge is idempotent and sent-state timestamps cannot diverge',
        snmp_nrule_db_throws(static fn()=>$pdo->exec("INSERT INTO network_rule_deliveries
          (tenant_id,network_rule_alert_id,event,channel,target) VALUES(1,$alertId,'resolve','email','noc@example.test')"))
        &&snmp_nrule_db_throws(static fn()=>$pdo->exec("UPDATE network_rule_deliveries SET status='sent' WHERE id=1")));

    $populated=mp_snmp_nrule_mig_snapshot($pdo,$schema);
    snmp_nrule_db_t('exact populated schema remains recognizable without treating rows as a resumable prefix',
        $populated['schema_ok']===true&&$populated['row_count']===4&&$populated['partial_create_ok']===false);

    $pdo->exec('ALTER TABLE network_rule_policies ALTER COLUMN sustain_count SET INVISIBLE');
    $invisible=mp_snmp_nrule_mig_snapshot($pdo,$schema);
    snmp_nrule_db_t('unexpected column visibility is detected as protected-schema drift',
        $invisible['drift']===true&&$invisible['schema_ok']===false);
    $pdo->exec('ALTER TABLE network_rule_policies ALTER COLUMN sustain_count SET VISIBLE');
    $original=mp_snmp_nrule_mig_expected_checks()['network_rule_alerts']['ck_netrulealert_times'];
    $weaker=str_replace(' AND (resolved_at IS NULL OR resolved_at = last_observed_at)','',$original);
    $pdo->exec('ALTER TABLE network_rule_alerts DROP CHECK ck_netrulealert_times');
    $pdo->exec('ALTER TABLE network_rule_alerts ADD CONSTRAINT ck_netrulealert_times CHECK ('.$weaker.')');
    $checkDrift=mp_snmp_nrule_mig_snapshot($pdo,$schema);
    snmp_nrule_db_t('a weakened same-name lifecycle CHECK is detected as drift',
        $checkDrift['drift']===true&&in_array(
            'network_rule_alerts check constraint ck_netrulealert_times mismatch',$checkDrift['mismatches'],true));
    $pdo->exec('ALTER TABLE network_rule_alerts DROP CHECK ck_netrulealert_times');
    $pdo->exec('ALTER TABLE network_rule_alerts ADD CONSTRAINT ck_netrulealert_times CHECK ('.$original.')');
    snmp_nrule_db_t('restored exact schema re-verifies after adversarial drift',
        mp_snmp_nrule_mig_snapshot($pdo,$schema)['schema_ok']===true);
}catch(Throwable$e){fwrite(STDERR,'SNMP network-rule migration DB test failed: '.$e->getMessage()."\n");$fails++;}
finally{try{if(isset($admin))$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
