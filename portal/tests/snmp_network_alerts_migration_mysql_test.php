<?php
/** MySQL 8 execution proof for the default-off SNMP network-device alert schema. Throwaway DB only. */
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
    fwrite(STDERR,"SNMP network-alert DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_snmp_network_alerts';
if (!preg_match('/^[a-zA-Z0-9_]+$/',$schema) || strlen($schema) > 64) {
    fwrite(STDERR,"derived test schema is unsafe\n");
    exit(2);
}
$quoted = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$fails = 0;
require_once __DIR__ . '/sql_file.php';

function snmp_alert_mig_db_t(string $name,bool $ok): void
{
    global $passes,$fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name\n"; }
}

function snmp_alert_mig_db_rejects(callable $operation): bool
{
    try { $operation(); return false; }
    catch (PDOException $e) { return true; }
}

$alertTables = ['network_alert_policies','network_alerts','network_alert_deliveries'];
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

    // The plain SQL that shipped before the alert schema, then the alert migration itself.
    foreach (['2026-08-13_phase7_3_snmp_foundation.sql','2026-08-14_phase7_3_snmp_health_monitoring.sql',
        '2026-08-14_phase7_3_snmp_network_alerts.sql'] as $file) {
        mp_test_execute_sql_file($pdo,mp_test_migration($file));
    }
    foreach ($alertTables as $table) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        snmp_alert_mig_db_t("$table starts empty",$count === 0);
        $nullable = $pdo->query('SELECT is_nullable FROM information_schema.columns WHERE table_schema='
            . $pdo->quote($schema) . ' AND table_name=' . $pdo->quote($table)
            . " AND column_name='tenant_id'")->fetchColumn();
        snmp_alert_mig_db_t("$table requires direct tenant_id",$nullable === 'NO');
    }
    $defaults = $pdo->query("SELECT COLUMN_NAME,COLUMN_DEFAULT FROM information_schema.COLUMNS"
        ." WHERE TABLE_SCHEMA=" . $pdo->quote($schema)
        ." AND TABLE_NAME='network_alert_policies'"
        ." AND COLUMN_NAME IN ('is_enabled','notifications_enabled') ORDER BY COLUMN_NAME")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    snmp_alert_mig_db_t('both persisted activation switches default off',
        $defaults === ['is_enabled'=>'0','notifications_enabled'=>'0']);
    $agentFks = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE"
        ." WHERE TABLE_SCHEMA=" . $pdo->quote($schema)
        ." AND TABLE_NAME IN ('network_alert_policies','network_alerts','network_alert_deliveries')"
        ." AND REFERENCED_TABLE_NAME='agents'")->fetchColumn();
    snmp_alert_mig_db_t('network alerts create no endpoint-agent ownership path',$agentFks === 0);
    $indexTypes = $pdo->query("SELECT DISTINCT INDEX_TYPE FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA=" . $pdo->quote($schema) . " AND TABLE_NAME IN
        ('network_alert_policies','network_alerts','network_alert_deliveries')
      ORDER BY INDEX_TYPE")->fetchAll(PDO::FETCH_COLUMN);
    snmp_alert_mig_db_t('exact InnoDB schema exposes only BTREE index metadata',
        $indexTypes === ['BTREE']);
    $matchOptions = $pdo->query("SELECT DISTINCT MATCH_OPTION
      FROM information_schema.REFERENTIAL_CONSTRAINTS
      WHERE CONSTRAINT_SCHEMA=" . $pdo->quote($schema) . " ORDER BY MATCH_OPTION")
        ->fetchAll(PDO::FETCH_COLUMN);
    snmp_alert_mig_db_t('exact MySQL 8 foreign keys expose the only supported MATCH NONE metadata',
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
             (1001,1,11,111,100,REPEAT('b',64),'engine_id'),
             (2000,2,21,211,200,REPEAT('c',64),'engine_id')");
    $pdo->exec("INSERT INTO network_poll_runs
      (id,tenant_id,profile_id,collector_agent_id,lease_generation)
      VALUES (5000,1,100,101,7),(5001,1,100,101,8),(6000,2,200,201,7)");

    $pdo->exec('INSERT INTO network_alert_policies(tenant_id,device_id) VALUES(1,1000)');
    $policy = $pdo->query('SELECT id,is_enabled,notifications_enabled FROM network_alert_policies'
        .' WHERE tenant_id=1 AND device_id=1000')->fetch();
    snmp_alert_mig_db_t('an explicitly created policy remains disabled and notification-silent',
        is_array($policy) && (int)$policy['is_enabled'] === 0
        && (int)$policy['notifications_enabled'] === 0);
    snmp_alert_mig_db_t('notifications cannot be enabled while incident detection is disabled',
        snmp_alert_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec('UPDATE network_alert_policies SET notifications_enabled=1 WHERE tenant_id=1 AND device_id=1000');
        }));
    snmp_alert_mig_db_t('one exact device cannot acquire duplicate policy rows',
        snmp_alert_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec('INSERT INTO network_alert_policies(tenant_id,device_id) VALUES(1,1000)');
        }));
    snmp_alert_mig_db_t('a policy cannot attach a foreign-tenant device',
        snmp_alert_mig_db_rejects(static function () use ($pdo): void {
            $pdo->exec('INSERT INTO network_alert_policies(tenant_id,device_id) VALUES(1,2000)');
        }));
    $pdo->exec('INSERT INTO network_alert_policies(tenant_id,device_id) VALUES(1,1001),(2,2000)');
    $pdo->exec('UPDATE network_alert_policies SET is_enabled=1,notifications_enabled=1'
        .' WHERE tenant_id=1 AND device_id=1000');
    $policyId = (int)$policy['id'];
    $policyTwo = (int)$pdo->query('SELECT id FROM network_alert_policies'
        .' WHERE tenant_id=1 AND device_id=1001')->fetchColumn();

    $insertAlert = "INSERT INTO network_alerts
      (tenant_id,policy_id,device_id,opened_poll_run_id,last_poll_run_id,last_failure_code,
       last_consecutive_failures,message,opened_at,last_observed_at)
      VALUES (1,$policyId,1000,5000,5000,'timeout',3,'unreachable','2026-08-14 12:00:00','2026-08-14 12:00:00')";
    $pdo->exec($insertAlert);
    $alertId = (int)$pdo->lastInsertId();
    snmp_alert_mig_db_t('generated active key records the one live availability incident',
        $pdo->query("SELECT active_rule_key FROM network_alerts WHERE id=$alertId")->fetchColumn()
            === 'availability');
    snmp_alert_mig_db_t('a second active availability incident for one device is rejected',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$insertAlert): void { $pdo->exec($insertAlert); }));
    snmp_alert_mig_db_t('incident policy must belong to the same exact device',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$policyTwo): void {
            $pdo->exec("INSERT INTO network_alerts
              (tenant_id,policy_id,device_id,opened_poll_run_id,last_poll_run_id,last_failure_code,
               last_consecutive_failures,opened_at,last_observed_at)
              VALUES (1,$policyTwo,1000,5000,5000,'timeout',3,'2026-08-14 12:00:00','2026-08-14 12:00:00')");
        }));
    snmp_alert_mig_db_t('unreachable incident evidence requires at least three failures',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$policyTwo): void {
            $pdo->exec("INSERT INTO network_alerts
              (tenant_id,policy_id,device_id,opened_poll_run_id,last_poll_run_id,last_failure_code,
               last_consecutive_failures,opened_at,last_observed_at)
              VALUES (1,$policyTwo,1001,5000,5000,'timeout',2,'2026-08-14 12:00:00','2026-08-14 12:00:00')");
        }));
    snmp_alert_mig_db_t('latest fenced run cannot precede the opening run',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$policyTwo): void {
            $pdo->exec("INSERT INTO network_alerts
              (tenant_id,policy_id,device_id,opened_poll_run_id,last_poll_run_id,last_failure_code,
               last_consecutive_failures,opened_at,last_observed_at)
              VALUES (1,$policyTwo,1001,5001,5000,'timeout',3,'2026-08-14 12:00:00','2026-08-14 12:00:00')");
        }));
    snmp_alert_mig_db_t('acknowledged status requires an acknowledgement time',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$alertId): void {
            $pdo->exec("UPDATE network_alerts SET status='acked',acked_by=1 WHERE id=$alertId");
        }));
    $pdo->exec("UPDATE network_alerts SET status='acked',acked_at='2026-08-14 12:10:00',acked_by=1"
        ." WHERE id=$alertId");
    $pdo->exec('DELETE FROM users WHERE id=1');
    snmp_alert_mig_db_t('deleting an actor preserves the valid acknowledged incident and timestamp',
        (string)$pdo->query("SELECT CONCAT(acked_by IS NULL,'|',status,'|',acked_at,'|',resolution_reason)"
            ." FROM network_alerts WHERE id=$alertId")->fetchColumn()
            === '1|acked|2026-08-14 12:10:00|');
    snmp_alert_mig_db_t('resolution cannot predate acknowledgement',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$alertId): void {
            $pdo->exec("UPDATE network_alerts SET status='resolved',last_poll_run_id=5001,
              last_observed_at='2026-08-14 12:05:00',resolved_at='2026-08-14 12:05:00',
              resolution_reason='recovered' WHERE id=$alertId");
        }));
    $pdo->exec("UPDATE network_alerts SET status='resolved',last_poll_run_id=5001,
      last_observed_at='2026-08-14 12:20:00',resolved_at='2026-08-14 12:20:00',
      resolution_reason='recovered' WHERE id=$alertId");
    snmp_alert_mig_db_t('resolved rows release the generated active uniqueness slot',
        (int)$pdo->query("SELECT active_rule_key IS NULL FROM network_alerts WHERE id=$alertId")->fetchColumn() === 1);

    $pdo->exec("INSERT INTO network_alerts
      (tenant_id,policy_id,device_id,opened_poll_run_id,last_poll_run_id,last_failure_code,
       last_consecutive_failures,message,opened_at,last_observed_at)
      VALUES (1,$policyId,1000,5001,5001,'transport_error',4,'unreachable again',
       '2026-08-14 13:00:00','2026-08-14 13:00:00')");
    $secondAlert = (int)$pdo->lastInsertId();
    snmp_alert_mig_db_t('a later outage can open after the prior incident resolves',$secondAlert > $alertId);

    $pdo->exec("INSERT INTO network_alert_deliveries
      (tenant_id,network_alert_id,event,channel,target,next_try_at)
      VALUES (1,$secondAlert,'open','email','noc@example.test','2026-08-14 13:00:00')");
    $deliveryId = (int)$pdo->lastInsertId();
    snmp_alert_mig_db_t('delivery replay for the same event/channel/target is rejected',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$secondAlert): void {
            $pdo->exec("INSERT INTO network_alert_deliveries
              (tenant_id,network_alert_id,event,channel,target)
              VALUES (1,$secondAlert,'open','email','noc@example.test')");
        }));
    snmp_alert_mig_db_t('delivery cannot attach a foreign-tenant incident',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$secondAlert): void {
            $pdo->exec("INSERT INTO network_alert_deliveries
              (tenant_id,network_alert_id,event,channel,target)
              VALUES (2,$secondAlert,'open','email','other@example.test')");
        }));
    snmp_alert_mig_db_t('sent delivery state requires sent_at',
        snmp_alert_mig_db_rejects(static function () use ($pdo,$deliveryId): void {
            $pdo->exec("UPDATE network_alert_deliveries SET status='sent' WHERE id=$deliveryId");
        }));
    $pdo->exec("UPDATE network_alert_deliveries SET status='sent',sent_at='2026-08-14 13:01:00',attempts=1"
        ." WHERE id=$deliveryId");
} catch (Throwable $e) {
    fwrite(STDERR,'SNMP network-alert migration DB test error: ' . $e->getMessage() . "\n");
    $fails++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quoted"); }
        catch (Throwable $e) { $fails++; }
    }
}
echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails === 0 ? 0 : 1);
