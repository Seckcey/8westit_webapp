<?php
/** Executed MySQL proof for tenant-owned SNMP network incidents and their outbox. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$pass = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
if ($host === '' || $user === '' || (string)getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "SNMP network-alert DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_snmp_network_alerts';
if (preg_match('/^[a-zA-Z0-9_]+$/', $schema) !== 1 || strlen($schema) > 64) exit(2);
$quoted = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0; $fails = 0;
function snmp_network_db_t(string $name, bool $ok): void
{
    global $passes, $fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name\n"; }
}
function snmp_network_db_tx(PDO $pdo, int $tenantId, callable $work)
{
    tenant_bind($tenantId);
    try {
        if (!$pdo->beginTransaction()) throw new RuntimeException('transaction failed');
        mp_active_tenant_write($pdo, $tenantId, static function (PDO $_pdo): void {});
        $result = $work();
        if (!$pdo->commit()) throw new RuntimeException('commit failed');
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        tenant_unbind();
    }
}


function snmp_network_db_admission(int$tenantId,DateTimeImmutable$at):array
{
 $one=$tenantId===1;
 return ['kind'=>'milepost-snmp-health-pilot-v1','status'=>'active','tenant_id'=>$tenantId,
  'client_id'=>$one?101:201,'agent_id'=>$one?1101:2101,'duration_hours'=>24,
  'started_at'=>$at->modify('-1 hour')->format('Y-m-d\TH:i:s\Z'),
  'expires_at'=>$at->modify('+23 hours')->format('Y-m-d\TH:i:s\Z'),
  'targets'=>[['profile_id'=>$one?100:200,'collector_id'=>$one?100:200,'device_id'=>$one?10001:20001,
   'ip'=>$one?'192.168.1.10':'192.168.2.10','credential_id'=>1,'protocol_version'=>'v3','security_level'=>'auth_priv',
   'auth_protocol'=>'sha1','privacy_protocol'=>'aes128','polling_interval_sec'=>300]]];
}
function snmp_network_db_transition(...$args):string
{
 $at=new DateTimeImmutable($args[10],new DateTimeZone('UTC'));
 return snmp_network_alert_transition(...array_merge($args,[snmp_network_db_admission($args[1],$at),$at]));
}


function snmp_network_db_dispatch(...$args):?string
{
 $at=new DateTimeImmutable($args[3],new DateTimeZone('UTC'));
 return mp_network_alert_dispatch_candidate(...array_merge($args,[snmp_network_db_admission($args[1],$at)]));
}

/** Real connection with a narrow lifecycle metadata fault for retirement rollback proof. */
final class SnmpNetworkLifecycleProbeFailurePdo extends PDO
{
    public bool $failLifecycleMetadataQuery = false;

    public function query(
        string $query,
        ?int $fetchMode = null,
        mixed ...$fetchModeArgs
    ): PDOStatement|false {
        if ($this->failLifecycleMetadataQuery
            && stripos($query, 'information_schema.tables') !== false) {
            throw new RuntimeException('injected network retirement metadata failure');
        }
        return $fetchMode === null
            ? parent::query($query)
            : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

$tmp = sys_get_temp_dir() . '/mp-snmp-network-db-' . bin2hex(random_bytes(6));
register_shutdown_function(static function () use ($tmp): void {
    foreach (array_reverse(glob($tmp . '/portal/lib/*') ?: []) as $path) @unlink($path);
    @rmdir($tmp . '/portal/lib'); @rmdir($tmp . '/portal/config'); @rmdir($tmp . '/portal'); @rmdir($tmp);
});

try {
    $options = [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ];
    $admin = new PDO($serverDsn, $user, $pass, $options);
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $pass, $options);
    $pdo->exec("SET time_zone='+00:00'");
    $pdo->exec("CREATE TABLE tenants(
        id INT UNSIGNED NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
        PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE users(
        id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,full_name VARCHAR(128) NOT NULL DEFAULT '',
        PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE clients(
        id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,name VARCHAR(128) NOT NULL DEFAULT '',
        PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE sites(
        id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NOT NULL,name VARCHAR(128) NOT NULL DEFAULT '',
        PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec("CREATE TABLE agents(
        id INT UNSIGNED NOT NULL,tenant_id INT UNSIGNED NOT NULL,client_id INT UNSIGNED NULL,
        site_id INT UNSIGNED NULL,is_archived TINYINT(1) NOT NULL DEFAULT 0,
        PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    require_once __DIR__ . '/sql_file.php';
    foreach ([
        dirname(__DIR__) . '/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql',
        dirname(__DIR__) . '/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql',
        dirname(__DIR__) . '/db/migrations/2026-08-14_phase7_3_snmp_network_alerts.sql',
        dirname(__DIR__) . '/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql',
        dirname(__DIR__) . '/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql',
    ] as $path) {
        mp_test_execute_sql_file($pdo, $path);
    }

    if (!mkdir($tmp . '/portal/lib', 0700, true) || !mkdir($tmp . '/portal/config', 0700, true)) {
        throw new RuntimeException('fixture directory failed');
    }
    foreach (['bootstrap.php','tenancy.php','capabilities.php','snmp_foundation.php',
        'snmp_collector_contract.php','snmp_polling.php','snmp_health_monitoring.php',
        'snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_health_assignment.php',
        'snmp_interface_history.php','snmp_network_rules.php','snmp_interfaces.php','snmp_lldp_topology.php','snmp_network_alerts.php'] as $file) {
        if (!copy(dirname(__DIR__) . '/lib/' . $file, $tmp . '/portal/lib/' . $file)) {
            throw new RuntimeException('fixture copy failed');
        }
    }
    $config = [
        'db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],
        'alerts'=>[
            'enabled'=>true,
            'email_to'=>['noc@example.test'],
            'webhooks'=>[['type'=>'generic','url'=>'https://hooks.example.test/milepost']],
        ],
        'network_snmp'=>['alerts_enabled'=>true],
        'tenancy'=>['mode'=>'pool'],
    ];
    file_put_contents($tmp . '/portal/config/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    require_once $tmp . '/portal/lib/snmp_network_alerts.php';
    define('MP_ALERTS_DISPATCH_SEAM_ONLY', true);
    require_once dirname(__DIR__) . '/cron/alerts_dispatch.php';

    $pdo->exec("INSERT INTO tenants(id,status) VALUES(1,'active'),(2,'active')");
    $pdo->exec("INSERT INTO users(id,tenant_id,full_name) VALUES(11,1,'One Tech'),(21,2,'Two Tech')");
    $pdo->exec("INSERT INTO clients(id,tenant_id,name) VALUES(101,1,'Tenant One'),(201,2,'Tenant Two')");
    $pdo->exec("INSERT INTO sites(id,client_id,name) VALUES(1001,101,'One Site'),(2001,201,'Two Site')");
    $pdo->exec("INSERT INTO agents(id,tenant_id,client_id,site_id) VALUES(1101,1,101,1001),(2101,2,201,2001)");
    $pdo->exec("INSERT INTO network_scan_profiles
        (id,tenant_id,client_id,site_id,name,cidrs_json)
        VALUES(100,1,101,1001,'One Profile','[\"192.168.1.10/32\"]'),
              (200,2,201,2001,'Two Profile','[\"192.168.2.10/32\"]')");
    $pdo->exec("INSERT INTO network_devices
        (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,sys_name)
        VALUES(10001,1,101,1001,100,REPEAT('a',64),'engine_id','one-switch'),
              (20001,2,201,2001,200,REPEAT('b',64),'engine_id','two-switch')");
    $pdo->exec("INSERT INTO network_device_addresses
        (tenant_id,device_id,ip_address,prefix_length,is_primary)
        VALUES(1,10001,'192.168.1.10',32,1),(2,20001,'192.168.2.10',32,1)");

    $foreignPolicyRejected = false;
    try {
        $pdo->exec('INSERT INTO network_alert_policies(tenant_id,device_id) VALUES(1,20001)');
    } catch (PDOException $e) { $foreignPolicyRejected = true; }
    snmp_network_db_t('policy ownership cannot cross the direct tenant/device lineage', $foreignPolicyRejected);

    snmp_network_db_t('migration is empty and default-off',
        snmp_network_alerts_schema_available($pdo)
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_policies')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn() === 0);

    $absent = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 1, 'degraded', 'unreachable', 3, 'timeout',
        '2026-08-14 20:00:00', true
    ));
    $pdo->exec("INSERT INTO network_alert_policies(tenant_id,device_id) VALUES(1,10001)");
    $disabled = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 2, 'degraded', 'unreachable', 3, 'timeout',
        '2026-08-14 20:01:00', true
    ));
    snmp_network_db_t('absent and disabled device policies never open',
        $absent === 'disabled' && $disabled === 'disabled'
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn() === 0);

    $pdo->exec('UPDATE network_alert_policies SET is_enabled=1,notifications_enabled=1 WHERE tenant_id=1');
    $opened = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 3, 'degraded', 'unreachable', 3, 'timeout',
        '2026-08-14 20:02:00', true
    ));
    $alertId = (int)$pdo->query('SELECT id FROM network_alerts WHERE tenant_id=1')->fetchColumn();
    snmp_network_db_t('third miss opens one critical incident and two transport rows',
        $opened === 'opened' && $alertId > 0
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alerts
            WHERE tenant_id=1 AND status='open' AND last_consecutive_failures=3")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alert_deliveries
            WHERE tenant_id=1 AND event='open' AND status='pending'")->fetchColumn() === 2);

    $duplicateActiveRejected = false;
    try {
        $pdo->exec("INSERT INTO network_alerts
            (tenant_id,policy_id,device_id,opened_poll_run_id,last_poll_run_id,last_failure_code,
             last_consecutive_failures,message,opened_at,last_observed_at)
            SELECT tenant_id,policy_id,device_id,30,30,'timeout',3,'duplicate',
                   '2026-08-14 20:02:30','2026-08-14 20:02:30'
              FROM network_alerts WHERE id=$alertId");
    } catch (PDOException $e) { $duplicateActiveRejected = true; }
    snmp_network_db_t('generated active key refuses a second active device incident', $duplicateActiveRejected);

    $replayed = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 3, 'unreachable', 'unreachable', 3, 'timeout',
        '2026-08-14 20:02:00', true
    ));
    snmp_network_db_t('same evidence updates in place without duplicate incident or delivery',
        $replayed === 'updated'
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts WHERE tenant_id=1')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries WHERE tenant_id=1')->fetchColumn() === 2);

    tenant_bind(1);
    $ackClock = new DateTimeImmutable('2026-08-14 19:00:00', new DateTimeZone('UTC'));
    $foreignAck = snmp_network_alert_ack($alertId, 21, $ackClock);
    $ownAck = snmp_network_alert_ack($alertId, 11, $ackClock);
    $repeatAck = snmp_network_alert_ack($alertId, 11, $ackClock);
    tenant_unbind();
    snmp_network_db_t('acknowledgement is active-tenant and user scoped',
        !$foreignAck && $ownAck && !$repeatAck
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alerts
            WHERE id=$alertId AND status='acked' AND acked_at=opened_at")->fetchColumn() === 1);
    $pdo->exec('DELETE FROM users WHERE id=11');
    snmp_network_db_t('acknowledgement history survives actor deletion without corrupting lifecycle state',
        (int)$pdo->query("SELECT COUNT(*) FROM network_alerts
            WHERE id=$alertId AND status='acked' AND acked_at IS NOT NULL AND acked_by IS NULL")->fetchColumn() === 1);

    $updated = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 4, 'unreachable', 'unreachable', 4, 'transport_error',
        '2026-08-14 20:03:00', true
    ));
    $pdo->exec('UPDATE network_alert_policies SET is_enabled=0,notifications_enabled=0 WHERE tenant_id=1');
    $resolved = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 5, 'unreachable', 'reachable', 0, 'none',
        '2026-08-14 20:04:00', true
    ));
    $recoveryReplay = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 5, 'reachable', 'reachable', 0, 'none',
        '2026-08-14 20:04:00', true
    ));
    snmp_network_db_t('policy disable does not strand an acknowledged incident on recovery',
        $updated === 'updated' && $resolved === 'resolved' && $recoveryReplay === 'none'
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alerts
            WHERE id=$alertId AND status='resolved' AND resolution_reason='recovered'
              AND last_consecutive_failures=4 AND opened_poll_run_id=3 AND last_poll_run_id=5")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alert_deliveries
            WHERE tenant_id=1 AND event='resolve' AND status='pending'")->fetchColumn() === 2);

    $pdo->exec('UPDATE network_alert_policies SET is_enabled=1,notifications_enabled=1 WHERE tenant_id=1');
    $beforeRollback = (int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn();
    $pdo->exec("CREATE TRIGGER fail_network_alert_delivery BEFORE INSERT ON network_alert_deliveries
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced outbox failure'");
    $rolledBack = false;
    try {
        snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
            $GLOBALS['pdo'], 1, 100, 10001, 6, 'degraded', 'unreachable', 3, 'protocol_error',
            '2026-08-14 20:05:00', true
        ));
    } catch (Throwable $e) { $rolledBack = true; }
    $pdo->exec('DROP TRIGGER fail_network_alert_delivery');
    snmp_network_db_t('outbox failure rolls back the new incident atomically',
        $rolledBack && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn() === $beforeRollback);
    $retryOpened = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 6, 'degraded', 'unreachable', 3, 'protocol_error',
        '2026-08-14 20:05:00', true
    ));
    snmp_network_db_t('same evidence succeeds exactly once after the outbox fault is removed',
        $retryOpened === 'opened'
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alerts WHERE tenant_id=1 AND status='open'")->fetchColumn() === 1);

    $dispatchCandidate=$pdo->query("SELECT d.id,d.network_alert_id,d.event,d.channel,d.target,d.attempts,
            na.device_id,na.severity,na.message,na.opened_at,na.resolved_at,
            nd.sys_name,nd.vendor,nd.model,c.name AS client_name,s.name AS site_name,
            '192.168.1.10' AS ip_address
        FROM network_alert_deliveries d
        JOIN network_alerts na ON na.tenant_id=d.tenant_id AND na.id=d.network_alert_id
        JOIN network_devices nd ON nd.tenant_id=d.tenant_id AND nd.id=na.device_id
        JOIN clients c ON c.tenant_id=d.tenant_id AND c.id=nd.client_id
        LEFT JOIN sites s ON s.id=nd.site_id AND s.client_id=c.id
        WHERE d.tenant_id=1 AND d.channel='email' AND d.status='pending'
        ORDER BY d.id DESC LIMIT 1")->fetch();
    $dispatchNow=gmdate('Y-m-d H:i:s');
    tenant_bind(1);
    $dispatchRetry=snmp_network_db_dispatch(
        $pdo,1,$dispatchCandidate,$dispatchNow,3,'https://milepost.example',
        static function(string$_target,string$_subject,string$_body,?string&$err):bool{$err='not used';return false;},
        static function(array$_to,string$_subject,string$_body,?string&$err):bool{$err='temporary';return false;}
    );
    tenant_unbind();
    $dispatchId=(int)$dispatchCandidate['id'];
    $pdo->exec("UPDATE network_alert_deliveries SET next_try_at='$dispatchNow' WHERE id=$dispatchId");
    $dispatchCandidate['attempts']=1;
    tenant_bind(1);
    $dispatchSent=snmp_network_db_dispatch(
        $pdo,1,$dispatchCandidate,$dispatchNow,3,'https://milepost.example',
        static function(string$_target,string$_subject,string$_body,?string&$err):bool{return true;},
        static function(array$to,string$subject,string$body,?string&$err):bool{
            return$to===['noc@example.test']&&str_contains($subject,'Core')===false
                &&str_contains($subject,'one-switch')&&str_contains($body,'192.168.1.10');
        }
    );
    tenant_unbind();
    snmp_network_db_t('network outbox retries then sends through the existing injected transports',
        $dispatchRetry==='retry'&&$dispatchSent==='sent'
        &&(int)$pdo->query("SELECT COUNT(*) FROM network_alert_deliveries
            WHERE id=$dispatchId AND status='sent' AND attempts=2 AND sent_at IS NOT NULL")->fetchColumn()===1);

    $disabledUpdate = snmp_network_db_tx($pdo, 1, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 1, 100, 10001, 7, 'unreachable', 'unreachable', 4, 'timeout',
        '2026-08-14 20:06:00', false
    ));
    snmp_network_db_t('global kill switch updates evidence but terminalizes every unsent open notification',
        $disabledUpdate === 'updated'
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alert_deliveries d
            JOIN network_alerts na ON na.tenant_id=d.tenant_id AND na.id=d.network_alert_id
            WHERE na.id<>(SELECT MIN(id) FROM network_alerts WHERE tenant_id=1)
              AND d.tenant_id=1 AND d.status='pending'")->fetchColumn() === 0);

    $activeRetirementId = (int)$pdo->query("SELECT id FROM network_alerts
        WHERE tenant_id=1 AND device_id=10001 AND status='open'")->fetchColumn();
    $pdo->exec("INSERT INTO users(id,tenant_id,full_name) VALUES(12,1,'Retirement Tech')");
    tenant_bind(1);
    $retirementAcked = snmp_network_alert_ack(
        $activeRetirementId,
        12,
        new DateTimeImmutable('2026-08-14 20:06:30', new DateTimeZone('UTC'))
    );
    $pdo->exec("INSERT INTO network_lldp_runs
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,failure_code,
         neighbor_count,sys_uptime_ticks,remote_table_change_ticks,local_chassis_subtype,
         local_chassis_id_hex,report_hash,scheduled_at,started_at,observed_at,finished_at)
        VALUES(1,100,10001,1101,50,'completed','',1,1000,900,4,'001122aabbcc',REPEAT('c',64),
               '2026-08-14 20:05:00','2026-08-14 20:05:00','2026-08-14 20:05:01','2026-08-14 20:05:01')");
    $retainedLldpRun = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO network_lldp_neighbors
        (tenant_id,device_id,neighbor_key,last_lldp_run_id,local_port_num,local_port_id_subtype,
         local_port_id_hex,remote_chassis_id_subtype,remote_chassis_id_hex,
         remote_port_id_subtype,remote_port_id_hex,last_seen_at)
        VALUES(1,10001,REPEAT('d',64),$retainedLldpRun,7,5,'65746831',4,'aabbccddeeff',5,'65746832',
               '2026-08-14 20:05:01')");
    $pdo->exec("INSERT INTO network_lldp_runs
        (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
        VALUES(1,100,10001,1101,51,'running','2099-01-01 00:00:00','2099-01-01 00:01:00')");
    $runningLldpRun = (int)$pdo->lastInsertId();
    $retired = snmp_network_device_retire(
        $pdo,
        1,
        101,
        10001,
        new DateTimeImmutable('2026-08-14 19:00:00', new DateTimeZone('UTC'))
    );
    $retiredReplay = snmp_network_device_retire(
        $pdo,
        1,
        101,
        10001,
        new DateTimeImmutable('2026-08-14 20:08:00', new DateTimeZone('UTC'))
    );
    tenant_unbind();
    snmp_network_db_t('retirement terminalizes the active incident without sending a false recovery',
        $retirementAcked
        && $retired === [
            'changed'=>true,
            'alert_resolved'=>true,
            'deliveries_skipped'=>4,
            'policies_disabled'=>1,
        ]
        && $retiredReplay === [
            'changed'=>false,
            'alert_resolved'=>false,
            'deliveries_skipped'=>0,
            'policies_disabled'=>0,
        ]
        && $pdo->query("SELECT device_status FROM network_devices
            WHERE tenant_id=1 AND id=10001")->fetchColumn() === 'retired'
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alerts
            WHERE tenant_id=1 AND status='resolved' AND resolution_reason='retired'
              AND resolved_at=last_observed_at AND resolved_at>=acked_at")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alert_policies
            WHERE tenant_id=1 AND device_id=10001 AND is_enabled=0 AND notifications_enabled=0")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alert_deliveries d
            JOIN network_alerts na ON na.tenant_id=d.tenant_id AND na.id=d.network_alert_id
            WHERE na.tenant_id=1 AND na.device_id=10001 AND d.status='pending'")->fetchColumn() === 0
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alert_deliveries d
            JOIN network_alerts na ON na.tenant_id=d.tenant_id AND na.id=d.network_alert_id
            WHERE na.resolution_reason='retired' AND d.event='resolve' AND d.status='skipped'")->fetchColumn() === 2);
    snmp_network_db_t('retirement cancels active LLDP work clock-safely while preserving the last snapshot',
        (int)$pdo->query("SELECT COUNT(*) FROM network_lldp_runs
            WHERE tenant_id=1 AND id=$runningLldpRun AND run_status='cancelled' AND finished_at>=started_at")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM network_lldp_neighbors
            WHERE tenant_id=1 AND device_id=10001 AND last_lldp_run_id=$retainedLldpRun AND is_present=1")->fetchColumn() === 1);

    $pdo->exec('INSERT INTO network_alert_policies(tenant_id,device_id,is_enabled) VALUES(2,20001,1)');
    $crossPolicyRejected = false;
    try {
        $tenantOnePolicyId = (int)$pdo->query(
            'SELECT id FROM network_alert_policies WHERE tenant_id=1 AND device_id=10001'
        )->fetchColumn();
        $pdo->exec("INSERT INTO network_alerts
            (tenant_id,policy_id,device_id,opened_poll_run_id,last_poll_run_id,last_failure_code,
             last_consecutive_failures,message,opened_at,last_observed_at)
            VALUES(2,$tenantOnePolicyId,20001,19,19,'timeout',3,'mismatch',
                   '2026-08-14 20:05:30','2026-08-14 20:05:30')");
    } catch (PDOException $e) { $crossPolicyRejected = true; }
    snmp_network_db_t('incident policy ownership cannot cross tenant or device lineage', $crossPolicyRejected);
    $tenantTwo = snmp_network_db_tx($pdo, 2, static fn() => snmp_network_db_transition(
        $GLOBALS['pdo'], 2, 200, 20001, 20, 'degraded', 'unreachable', 3, 'timeout',
        '2026-08-14 20:08:00', true
    ));
    tenant_bind(1);
    $tenantOneRows = snmp_network_alerts_list('all');
    tenant_unbind();
    snmp_network_db_t('two tenants keep policy, incident, list, and delivery lineage isolated',
        $tenantTwo === 'opened'
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts WHERE tenant_id=2')->fetchColumn() === 1
        && count($tenantOneRows) === 2
        && count(array_filter($tenantOneRows, static fn(array $r): bool => (int)$r['device_id'] === 20001)) === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries WHERE tenant_id=2')->fetchColumn() === 0);

    $tenantTwoAlertId = (int)$pdo->query('SELECT id FROM network_alerts WHERE tenant_id=2')->fetchColumn();
    $pdo->exec("INSERT INTO network_alert_deliveries
        (tenant_id,network_alert_id,event,channel,target,status)
        VALUES(2,$tenantTwoAlertId,'open','email','tenant-two@example.test','pending')");
    tenant_bind(2);
    $killSwitchSkipped = mp_network_alert_dispatch_disabled_sweep($pdo, 2);
    tenant_unbind();
    snmp_network_db_t('dispatcher kill-switch sweep terminalizes only the bound tenant outbox',
        $killSwitchSkipped === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alert_deliveries
            WHERE tenant_id=2 AND status='skipped'")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM network_alert_deliveries
            WHERE tenant_id=1 AND status='pending'")->fetchColumn() === 0);

    $probePdo = new SnmpNetworkLifecycleProbeFailurePdo(
        $serverDsn . ';dbname=' . $schema,
        $user,
        $pass,
        $options
    );
    $probePdo->exec("SET time_zone='+00:00'");
    $probePdo->failLifecycleMetadataQuery = true;
    $metadataRetirementRefused = false;
    tenant_bind(2);
    try {
        snmp_network_device_retire(
            $probePdo,
            2,
            201,
            20001,
            new DateTimeImmutable('2026-08-14 20:10:00', new DateTimeZone('UTC'))
        );
    } catch (TenantLifecycleInvalid $e) {
        $metadataRetirementRefused = $e->getMessage() === 'tenant lifecycle schema probe failed'
            && ($e->getPrevious()?->getMessage() ?? '') === 'injected network retirement metadata failure';
    } finally {
        tenant_unbind();
    }
    snmp_network_db_t('retirement metadata failure rolls back without stranding a live incident on a retired device',
        $metadataRetirementRefused && !$probePdo->inTransaction()
        && $pdo->query("SELECT device_status FROM network_devices WHERE tenant_id=2 AND id=20001")->fetchColumn() === 'discovered'
        && $pdo->query("SELECT status FROM network_alerts WHERE tenant_id=2 AND id=$tenantTwoAlertId")->fetchColumn() === 'open'
        && (int)$pdo->query("SELECT is_enabled FROM network_alert_policies WHERE tenant_id=2 AND device_id=20001")->fetchColumn() === 1);
    $probePdo = null;

    /* Once any member exists, a partial protected family is drift, not code-before-schema absence. */
    $pdo->exec('DROP TABLE network_alert_deliveries');
    $partialRetirementRefused = false;
    tenant_bind(2);
    try {
        snmp_network_device_retire(
            $pdo,
            2,
            201,
            20001,
            new DateTimeImmutable('2026-08-14 20:11:00', new DateTimeZone('UTC'))
        );
    } catch (TenantLifecycleInvalid $e) {
        $partialRetirementRefused = $e->getMessage() === 'tenant lifecycle schema family is incomplete';
    } finally {
        tenant_unbind();
    }
    snmp_network_db_t('retirement fails closed on a partial network-alert schema family',
        $partialRetirementRefused && !$pdo->inTransaction()
        && $pdo->query("SELECT device_status FROM network_devices WHERE tenant_id=2 AND id=20001")->fetchColumn() === 'discovered'
        && $pdo->query("SELECT status FROM network_alerts WHERE tenant_id=2 AND id=$tenantTwoAlertId")->fetchColumn() === 'open'
        && (int)$pdo->query("SELECT is_enabled FROM network_alert_policies WHERE tenant_id=2 AND device_id=20001")->fetchColumn() === 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'SNMP network-alert DB test error: ' . $e->getMessage() . "\n");
    $fails++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quoted"); } catch (Throwable $e) { $fails++; }
    }
}
echo "SNMP network alerts DB: {$passes} passed, {$fails} failed\n";
exit($fails === 0 ? 0 : 1);
