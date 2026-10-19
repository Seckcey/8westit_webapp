<?php
/** MySQL 8 execution proof for the default-off SNMP interface schema. Throwaway DB only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$pass = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');
if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES'
    || !preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i',$base)) {
    fwrite(STDERR,"SNMP interfaces DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_snmp_interfaces';
if (!preg_match('/^[a-zA-Z0-9_]+$/',$schema) || strlen($schema) > 64) {
    fwrite(STDERR,"derived test schema is unsafe\n");
    exit(2);
}
$quoted = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$fails = 0;
require_once __DIR__ . '/sql_file.php';

function snmp_if_mig_db_t(string $name,bool $ok): void
{
    global $passes,$fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name\n"; }
}

function snmp_if_mig_db_rejects(callable $operation): bool
{
    try { $operation(); return false; }
    catch (PDOException $e) { return true; }
}

$interfaceTables = ['network_interface_runs','network_interfaces'];
try {
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin = new PDO($serverDsn,$user,$pass,$options);
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($serverDsn . ';dbname=' . $schema,$user,$pass,$options);
    $pdo->exec("SET time_zone = '+00:00'");

    $pdo->exec('CREATE TABLE tenants (id INT UNSIGNED NOT NULL, PRIMARY KEY(id))'
        .' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL,'
        .' PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL,'
        .' PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites (id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL,'
        .' PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE agents (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL,'
        .' client_id INT UNSIGNED NULL, PRIMARY KEY(id))'
        .' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');

    // The plain SQL that shipped before the interface schema, then the interface migration itself.
    foreach (['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-14_phase7_3_snmp_health_monitoring.sql',
        '2026-08-14_phase7_3_snmp_interfaces.sql'] as $file) {
        mp_test_execute_sql_file($pdo,mp_test_migration($file));
    }
    foreach ($interfaceTables as $table) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        snmp_if_mig_db_t("$table starts empty",$count === 0);
        $nullable = $pdo->query('SELECT is_nullable FROM information_schema.columns WHERE table_schema='
            . $pdo->quote($schema) . ' AND table_name=' . $pdo->quote($table)
            . " AND column_name='tenant_id'")->fetchColumn();
        snmp_if_mig_db_t("$table requires direct tenant_id",$nullable === 'NO');
    }
    $indexTypes = $pdo->query("SELECT DISTINCT INDEX_TYPE FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA=" . $pdo->quote($schema) . " AND TABLE_NAME IN
        ('network_interface_runs','network_interfaces') ORDER BY INDEX_TYPE")
        ->fetchAll(PDO::FETCH_COLUMN);
    snmp_if_mig_db_t('exact InnoDB schema exposes only BTREE index metadata',
        $indexTypes === ['BTREE']);
    $matchOptions = $pdo->query("SELECT DISTINCT MATCH_OPTION
      FROM information_schema.REFERENTIAL_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA=" . $pdo->quote($schema) . " ORDER BY MATCH_OPTION")
        ->fetchAll(PDO::FETCH_COLUMN);
    snmp_if_mig_db_t('exact MySQL 8 foreign keys expose the only supported MATCH NONE metadata',
        $matchOptions === ['NONE']);

    $pdo->exec('INSERT INTO tenants(id) VALUES(1),(2)');
    $pdo->exec('INSERT INTO users(id,tenant_id) VALUES(1,1),(2,2)');
    $pdo->exec('INSERT INTO clients(id,tenant_id) VALUES(11,1),(21,2)');
    $pdo->exec('INSERT INTO sites(id,client_id) VALUES(111,11),(211,21)');
    $pdo->exec('INSERT INTO agents(id,tenant_id,client_id) VALUES(101,1,11),(201,2,21)');
    $pdo->exec("INSERT INTO network_credentials
      (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc)
      VALUES (10,1,11,'tenant-one','v3','auth_priv','poller','sha256','aes128',REPEAT(0x41,29)),
             (20,2,21,'tenant-two','v3','auth_priv','poller','sha256','aes128',REPEAT(0x42,29))");
    $pdo->exec("INSERT INTO network_scan_profiles
      (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,polling_interval_sec)
      VALUES (100,1,11,111,10,'site-one',JSON_ARRAY('10.0.0.1/32'),300),
             (200,2,21,211,20,'site-two',JSON_ARRAY('10.1.0.1/32'),300)");
    $pdo->exec("INSERT INTO network_devices
      (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source)
      VALUES (1000,1,11,111,100,REPEAT('a',64),'engine_id'),
             (2000,2,21,211,200,REPEAT('b',64),'engine_id')");

    $pdo->exec("INSERT INTO network_interface_runs
      (id,tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,
       interface_count,sys_uptime_ticks,report_hash,scheduled_at,started_at,observed_at,finished_at)
      VALUES (9000,1,100,1000,101,9,'completed',1,12345,REPEAT('a',64),
        '2026-08-14 12:00:00','2026-08-14 12:00:00','2026-08-14 12:01:00','2026-08-14 12:01:00'),
       (9001,2,200,2000,201,9,'completed',1,22345,REPEAT('b',64),
        '2026-08-14 12:00:00','2026-08-14 12:00:00','2026-08-14 12:01:00','2026-08-14 12:01:00')");
    snmp_if_mig_db_t('an interface run cannot attach a foreign-tenant device',
        snmp_if_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec("INSERT INTO network_interface_runs
              (tenant_id,profile_id,device_id,collector_agent_id,lease_generation)
              VALUES (1,100,2000,101,10)");
        }));

    $pdo->exec("INSERT INTO network_interfaces
      (tenant_id,device_id,if_index,last_interface_run_id,if_name,if_descr,if_alias,if_type,
       admin_status,oper_status,high_speed_mbps,mac_address,in_octets,out_octets,
       counter_discontinuity_ticks,sys_uptime_ticks,counter_observed_at,rate_state,
       in_bps,out_bps,is_present,last_seen_at)
      VALUES (1,1000,1,9000,'eth0','uplink','wan',6,'up','up',1000,'001122aabbcc',
        100000,200000,111,12345,'2026-08-14 12:01:00','current',1000.0000,2000.0000,1,
        '2026-08-14 12:01:00'),
       (2,2000,1,9001,'eth0','uplink','wan',6,'up','up',1000,'001122aabbdd',
        300000,400000,222,22345,'2026-08-14 12:01:00','learning',NULL,NULL,1,
        '2026-08-14 12:01:00')");
    snmp_if_mig_db_t('current state cannot omit counter-discontinuity evidence',
        snmp_if_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec("INSERT INTO network_interfaces
              (tenant_id,device_id,if_index,last_interface_run_id,if_type,admin_status,oper_status,
               in_octets,out_octets,sys_uptime_ticks,counter_observed_at,rate_state,in_bps,out_bps,last_seen_at)
              VALUES (1,1000,2,9000,6,'up','up',1,2,12345,
                '2026-08-14 12:01:00','current',1.0000,2.0000,'2026-08-14 12:01:00')");
        }));
    snmp_if_mig_db_t('learning state cannot omit counter-discontinuity evidence',
        snmp_if_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec("INSERT INTO network_interfaces
              (tenant_id,device_id,if_index,last_interface_run_id,if_type,admin_status,oper_status,
               in_octets,out_octets,sys_uptime_ticks,counter_observed_at,rate_state,last_seen_at)
              VALUES (1,1000,3,9000,6,'up','up',1,2,12345,
                '2026-08-14 12:01:00','learning','2026-08-14 12:01:00')");
        }));
    snmp_if_mig_db_t('counter-discontinuity TimeTicks cannot exceed uint32',
        snmp_if_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec("INSERT INTO network_interfaces
              (tenant_id,device_id,if_index,last_interface_run_id,if_type,admin_status,oper_status,
               in_octets,out_octets,counter_discontinuity_ticks,sys_uptime_ticks,
               counter_observed_at,rate_state,last_seen_at)
              VALUES (1,1000,6,9000,6,'up','up',1,2,4294967296,12345,
                '2026-08-14 12:01:00','learning','2026-08-14 12:01:00')");
        }));
    snmp_if_mig_db_t('learning state cannot omit its current inbound Counter64',
        snmp_if_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec("INSERT INTO network_interfaces
              (tenant_id,device_id,if_index,last_interface_run_id,if_type,admin_status,oper_status,
               out_octets,counter_discontinuity_ticks,sys_uptime_ticks,
               counter_observed_at,rate_state,last_seen_at)
              VALUES (1,1000,7,9000,6,'up','up',2,444,12345,
                '2026-08-14 12:01:00','learning','2026-08-14 12:01:00')");
        }));
    snmp_if_mig_db_t('reset state cannot omit its current outbound Counter64',
        snmp_if_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec("INSERT INTO network_interfaces
              (tenant_id,device_id,if_index,last_interface_run_id,if_type,admin_status,oper_status,
               in_octets,counter_discontinuity_ticks,sys_uptime_ticks,
               counter_observed_at,rate_state,last_seen_at)
              VALUES (1,1000,8,9000,6,'up','up',1,555,12345,
                '2026-08-14 12:01:00','reset','2026-08-14 12:01:00')");
        }));
    $pdo->exec("INSERT INTO network_interfaces
      (tenant_id,device_id,if_index,last_interface_run_id,if_type,admin_status,oper_status,
       sys_uptime_ticks,counter_observed_at,rate_state,last_seen_at)
      VALUES (1,1000,4,9000,6,'up','up',12345,
        '2026-08-14 12:01:00','unavailable','2026-08-14 12:01:00')");
    $unavailableWithoutDiscontinuity = (int)$pdo->query("SELECT COUNT(*) FROM network_interfaces
      WHERE tenant_id=1 AND device_id=1000 AND if_index=4 AND rate_state='unavailable'
        AND counter_discontinuity_ticks IS NULL")->fetchColumn();
    snmp_if_mig_db_t('unavailable state permits absent counter-discontinuity evidence',
        $unavailableWithoutDiscontinuity === 1);
    snmp_if_mig_db_t('an interface cannot attach a foreign-tenant interface run',
        snmp_if_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec("INSERT INTO network_interfaces
              (tenant_id,device_id,if_index,last_interface_run_id,if_type,admin_status,oper_status,
               in_octets,out_octets,counter_discontinuity_ticks,sys_uptime_ticks,
               counter_observed_at,last_seen_at)
              VALUES (1,1000,5,9001,6,'up','up',1,2,333,12345,
                '2026-08-14 12:01:00','2026-08-14 12:01:00')");
        }));
} catch (Throwable $e) {
    fwrite(STDERR,'SNMP interfaces migration DB test error: ' . $e->getMessage() . "\n");
    $fails++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quoted"); }
        catch (Throwable $e) { $fails++; }
    }
}
echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails === 0 ? 0 : 1);
