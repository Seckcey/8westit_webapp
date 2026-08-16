<?php
/** MySQL 8 execution proof for the default-off SNMP LLDP topology schema. Throwaway DB only. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allowDrop=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$base===''||$allowDrop!=='YES'
    ||preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)!==1){
    fwrite(STDERR,"SNMP LLDP migration DB test requires the explicit throwaway test DB environment\n");exit(2);
}
$schema=$base.'_snmp_lldp_migration';if(preg_match('/^[a-zA-Z0-9_]+$/',$schema)!==1||strlen($schema)>64)exit(2);
$quoted='`'.$schema.'`';$dsn="mysql:host=$host;port=$port;charset=utf8mb4";$passes=0;$fails=0;
function snmp_lldp_mig_db_t(string$name,bool$ok):void{global$passes,$fails;if($ok){$passes++;echo"ok $name\n";}else{$fails++;echo"FAIL $name\n";}}
function snmp_lldp_mig_db_rejects(callable$fn):bool{try{$fn();}catch(Throwable$e){return true;}return false;}
function snmp_lldp_mig_db_verifier_accepts(PDO$pdo,string$schema):bool{$s=mp_snmp_lldp_mig_snapshot($pdo,$schema);return!empty($s['schema_ok'])&&empty($s['drift']);}
function snmp_lldp_mig_db_verifier_rejects(PDO$pdo,string$schema):bool{$s=mp_snmp_lldp_mig_snapshot($pdo,$schema);return empty($s['schema_ok'])&&!empty($s['drift']);}
function snmp_lldp_mig_db_split(string$sql,string$marker):array{
    $sql=str_replace(["\r\n","\r"],"\n",$sql);$pos=strpos($sql,$marker);if($pos===false)return[];$out=[];
    foreach(preg_split('/;\s*(?:\n|$)/',substr($sql,$pos))?:[]as$s){$s=trim($s);if($s!=='')$out[]=$s;}return$out;
}

try{
    $opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin=new PDO($dsn,$user,$pass,$opts);$admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$opts);$pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec('CREATE TABLE tenants(id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE users(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites(id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE agents(id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    foreach([
        ['2026-08-13_phase7_3_snmp_foundation.sql',8],
        ['2026-08-14_phase7_3_snmp_health_monitoring.sql',7],
    ]as[$file,$count]){
        $sql=file_get_contents(__DIR__.'/../../../portal/db/migrations/'.$file);if(!is_string($sql))throw new RuntimeException('migration missing');
        $parts=snmp_lldp_mig_db_split($sql,'SET NAMES utf8mb4;');if(count($parts)!==$count)throw new RuntimeException('unexpected prerequisite shape');
        foreach($parts as$statement)$pdo->exec($statement);
    }
    define('MP_SNMP_LLDP_MIG_APPLIER_PURE_TESTS',true);
    require_once __DIR__.'/../apply_snmp_lldp_topology_migration.php';
    $migration=file_get_contents(__DIR__.'/../../../portal/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql');
    if(!is_string($migration))throw new RuntimeException('LLDP migration missing');
    snmp_lldp_mig_db_t('full and executable payload match the protected pins',
        strlen($migration)===9358&&hash('sha256',$migration)===MP_SNMP_LLDP_MIG_FULL_SHA256
        &&mp_snmp_lldp_mig_exec_sha($migration)===MP_SNMP_LLDP_MIG_EXEC_SHA256);
    $statements=mp_snmp_lldp_mig_split(mp_snmp_lldp_mig_exec_section(str_replace(["\r\n","\r"],"\n",$migration)));
    snmp_lldp_mig_db_t('payload is exactly two session statements plus two CREATEs',mp_snmp_lldp_mig_payload_shape($statements));
    foreach($statements as$statement)$pdo->exec($statement);
    $snapshot=mp_snmp_lldp_mig_snapshot($pdo,$schema);
    if(empty($snapshot['schema_ok']))echo'LLDP verifier mismatches: ',json_encode($snapshot['mismatches']??[],JSON_UNESCAPED_SLASHES),"\n";
    snmp_lldp_mig_db_t('protected verifier accepts the exact empty post-state',
        !empty($snapshot['schema_ok'])&&empty($snapshot['drift'])&&(int)$snapshot['row_count']===0);
    foreach(mp_snmp_lldp_mig_tables()as$table){
        snmp_lldp_mig_db_t("$table starts empty",(int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()===0);
        $nullable=$pdo->query('SELECT is_nullable FROM information_schema.columns WHERE table_schema='.$pdo->quote($schema)
            .' AND table_name='.$pdo->quote($table)." AND column_name='tenant_id'")->fetchColumn();
        snmp_lldp_mig_db_t("$table requires direct tenant_id",$nullable==='NO');
    }

    $pdo->exec('DROP TABLE network_lldp_neighbors');$partial=mp_snmp_lldp_mig_snapshot($pdo,$schema);
    snmp_lldp_mig_db_t('verifier recognizes only the exact empty contiguous prefix as resumable',
        !empty($partial['partial_create_ok'])&&empty($partial['drift'])
        &&$partial['present_tables']===['network_lldp_runs']);
    $pdo->exec($statements[3]);
    snmp_lldp_mig_db_t('executing only the absent suffix restores the exact schema',snmp_lldp_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_lldp_runs DROP CHECK ck_netlldprun_times,
      ADD CONSTRAINT ck_netlldprun_times CHECK (
        started_at >= scheduled_at AND observed_at IS NULL OR observed_at >= started_at
        AND (finished_at IS NULL OR finished_at >= started_at)
        AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at))");
    snmp_lldp_mig_db_t('verifier rejects same-token weakened timestamp grouping',snmp_lldp_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_lldp_runs DROP CHECK ck_netlldprun_times,
      ADD CONSTRAINT ck_netlldprun_times CHECK (started_at >= scheduled_at
        AND (observed_at IS NULL OR observed_at >= started_at)
        AND (finished_at IS NULL OR finished_at >= started_at)
        AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at))");
    snmp_lldp_mig_db_t('exact timestamp grouping restores verifier acceptance',snmp_lldp_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_lldp_neighbors MODIFY local_port_num SMALLINT UNSIGNED NOT NULL INVISIBLE');
    snmp_lldp_mig_db_t('verifier rejects unexpected invisible column metadata',snmp_lldp_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_lldp_neighbors MODIFY local_port_num SMALLINT UNSIGNED NOT NULL VISIBLE');
    snmp_lldp_mig_db_t('restored visible column is accepted',snmp_lldp_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_lldp_neighbors DROP INDEX idx_netlldpneighbor_remote_chassis,
      ADD INDEX idx_netlldpneighbor_remote_chassis
        (tenant_id,remote_chassis_id_subtype,remote_chassis_id_hex(8),is_present)');
    snmp_lldp_mig_db_t('verifier rejects a prefix topology index',snmp_lldp_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_lldp_neighbors DROP INDEX idx_netlldpneighbor_remote_chassis,
      ADD INDEX idx_netlldpneighbor_remote_chassis
        (tenant_id,remote_chassis_id_subtype,remote_chassis_id_hex,is_present)');
    snmp_lldp_mig_db_t('restored full topology index is accepted',snmp_lldp_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_lldp_neighbors DROP FOREIGN KEY fk_netlldpneighbor_run');
    $pdo->exec('ALTER TABLE network_lldp_neighbors
      ADD CONSTRAINT fk_netlldpneighbor_run FOREIGN KEY(tenant_id,device_id,last_lldp_run_id)
      REFERENCES network_lldp_runs(tenant_id,device_id,id) ON UPDATE CASCADE ON DELETE RESTRICT');
    snmp_lldp_mig_db_t('verifier rejects UPDATE CASCADE foreign-key drift',snmp_lldp_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_lldp_neighbors DROP FOREIGN KEY fk_netlldpneighbor_run');
    $pdo->exec('ALTER TABLE network_lldp_neighbors
      ADD CONSTRAINT fk_netlldpneighbor_run FOREIGN KEY(tenant_id,device_id,last_lldp_run_id)
      REFERENCES network_lldp_runs(tenant_id,device_id,id) ON DELETE RESTRICT');
    snmp_lldp_mig_db_t('restored restricted foreign key is accepted',snmp_lldp_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('INSERT INTO tenants(id)VALUES(1)');
    $pdo->exec('INSERT INTO clients(id,tenant_id)VALUES(11,1)');
    $pdo->exec('INSERT INTO agents(id,tenant_id,client_id)VALUES(101,1,11)');
    $pdo->exec("INSERT INTO network_credentials
      (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc,key_version,is_active)
      VALUES(10,1,11,'fixture','v3','auth_priv','u','sha256','aes128',REPEAT(0x41,29),1,1)");
    $pdo->exec("INSERT INTO network_scan_profiles
      (id,tenant_id,client_id,credential_id,name,cidrs_json,protocol_policy,max_hosts,is_enabled)
      VALUES(100,1,11,10,'fixture',JSON_ARRAY('192.168.0.51/32'),'v3_only',1,1)");
    $pdo->exec("INSERT INTO network_devices
      (id,tenant_id,client_id,discovery_profile_id,durable_key,identity_source,device_status)
      VALUES(1000,1,11,100,'".str_repeat('a',64)."','provisional_ip','discovered')");
    $at='2026-08-15 12:00:00';$good=$pdo->prepare("INSERT INTO network_lldp_runs
      (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,neighbor_count,
       sys_uptime_ticks,remote_table_change_ticks,local_chassis_subtype,local_chassis_id_hex,report_hash,
       scheduled_at,started_at,observed_at,finished_at)
      VALUES(1,100,1000,101,1,'completed',0,1,1,4,'aabbccddeeff',?,?,?,?,?)");
    $good->execute([str_repeat('b',64),$at,$at,$at,$at]);
    snmp_lldp_mig_db_t('schema accepts a truthful completed zero-neighbor snapshot',(int)$pdo->lastInsertId()>0);
    snmp_lldp_mig_db_t('schema rejects a completed row missing its mandatory LLDP evidence',snmp_lldp_mig_db_rejects(
        static fn()=>$pdo->exec("INSERT INTO network_lldp_runs
          (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at,finished_at)
          VALUES(1,100,1000,101,2,'completed','$at','$at','$at')")));
}catch(Throwable$e){$fails++;fwrite(STDERR,'SNMP LLDP migration DB test error: '.$e->getMessage()."\n");}
finally{try{if(isset($admin))$admin->exec("DROP DATABASE IF EXISTS $quoted");}catch(Throwable$ignored){}}
echo"ALL $passes CHECKS PASSED; FAIL=$fails\n";exit($fails===0?0:1);
