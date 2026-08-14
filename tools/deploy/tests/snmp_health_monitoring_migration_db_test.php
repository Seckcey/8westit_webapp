<?php
/** MySQL 8 execution proof for the inert Phase 7.3 SNMP health-monitoring schema. Throwaway DB only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$pass = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');
if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES'
    || !preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base)) {
    fwrite(STDERR, "SNMP health DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}
$schema = $base . '_snmp_health';
if (!preg_match('/^[a-zA-Z0-9_]+$/', $schema) || strlen($schema) > 64) {
    fwrite(STDERR, "derived test schema is unsafe\n");
    exit(2);
}
$quoted = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$fails = 0;

function snmp_health_db_t(string $name,bool $ok): void
{
    global $passes,$fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name\n"; }
}

function snmp_health_db_rejects(callable $operation): bool
{
    try { $operation(); return false; }
    catch (PDOException $e) { return true; }
}

/** @return list<string> */
function snmp_health_db_split(string $sql,string $marker): array
{
    $sql = str_replace(["\r\n","\r"],"\n",$sql);
    $position = strpos($sql,$marker);
    if ($position === false) return [];
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/',substr($sql,$position)) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

$healthTables = ['network_poll_runs','network_poll_run_targets','network_device_poll_state',
    'network_device_metric_samples','network_device_metric_rollups'];
try {
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin = new PDO($serverDsn,$user,$pass,$options);
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($serverDsn . ';dbname=' . $schema,$user,$pass,$options);
    $pdo->exec("SET time_zone = '+00:00'");

    $pdo->exec('CREATE TABLE tenants (id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites (id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE agents (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');

    $foundationPath = __DIR__ . '/../../../portal/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql';
    $foundation = file_get_contents($foundationPath);
    if (!is_string($foundation)) throw new RuntimeException('could not read SNMP foundation migration');
    $foundationStatements = snmp_health_db_split($foundation,'SET NAMES utf8mb4;');
    if (count($foundationStatements) !== 8) throw new RuntimeException('unexpected SNMP foundation shape');
    foreach ($foundationStatements as $statement) $pdo->exec($statement);

    define('MP_SNMP_HEALTH_APPLIER_PURE_TESTS',true);
    require_once __DIR__ . '/../apply_snmp_health_monitoring_migration.php';
    $migration = file_get_contents(__DIR__ . '/../../../portal/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql');
    if (!is_string($migration)) throw new RuntimeException('could not read SNMP health migration');
    $normalizedMigration = str_replace(["\r\n","\r"],"\n",$migration);
    snmp_health_db_t('full migration payload matches the applier pin',
        hash('sha256',$normalizedMigration) === MP_MIG_FULL_SHA256);
    snmp_health_db_t('executable migration payload matches the applier pin',
        mp_snmp_health_exec_section_sha($migration) === MP_MIG_EXEC_SHA256);
    $statements = mp_snmp_health_split_statements(mp_snmp_health_exec_section(str_replace(["\r\n","\r"],"\n",$migration)));
    snmp_health_db_t('migration is exactly the protected two-session plus five-CREATE shape',
        mp_snmp_health_payload_shape_valid($statements));
    foreach ($statements as $statement) $pdo->exec($statement);

    $snapshot = mp_snmp_health_snapshot($pdo,$schema);
    if (empty($snapshot['schema_ok'])) {
        echo 'protected verifier diagnostics: ',json_encode($snapshot['mismatches'] ?? [],JSON_UNESCAPED_SLASHES),"\n";
    }
    snmp_health_db_t('protected verifier accepts the exact empty post-state',
        !empty($snapshot['schema_ok']) && empty($snapshot['drift']) && (int)$snapshot['row_count'] === 0);
    foreach ($healthTables as $table) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        snmp_health_db_t("$table starts empty",$count === 0);
        $nullable = $pdo->query("SELECT is_nullable FROM information_schema.columns WHERE table_schema=" . $pdo->quote($schema)
            . " AND table_name=" . $pdo->quote($table) . " AND column_name='tenant_id'")->fetchColumn();
        snmp_health_db_t("$table requires direct tenant_id",$nullable === 'NO');
    }
    $activationColumns = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema="
        . $pdo->quote($schema) . " AND table_name IN ('" . implode("','",$healthTables)
        . "') AND column_name IN ('is_enabled','is_active','enabled')")->fetchColumn();
    snmp_health_db_t('health schema creates no persisted activation switch',$activationColumns === 0);

    for ($index = count($healthTables) - 1; $index >= 1; $index--) {
        $pdo->exec('DROP TABLE `' . $healthTables[$index] . '`');
    }
    $partial = mp_snmp_health_snapshot($pdo,$schema);
    snmp_health_db_t('verifier recognizes an exact empty resumable prefix',
        !empty($partial['partial_create_ok']) && empty($partial['drift'])
        && $partial['present_tables'] === ['network_poll_runs']);
    foreach ($healthTables as $index=>$table) {
        if ($index === 0) continue;
        $pdo->exec($statements[$index + 2]);
    }
    snmp_health_db_t('executing only the absent suffix restores the exact schema',
        !empty(mp_snmp_health_snapshot($pdo,$schema)['schema_ok']));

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
      VALUES (5000,1,100,101,7)");
    snmp_health_db_t('duplicate profile lease generation is rejected',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_poll_runs (tenant_id,profile_id,collector_agent_id,lease_generation)
          VALUES (1,100,101,7)");
    }));
    snmp_health_db_t('foreign-tenant profile run is rejected',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_poll_runs (tenant_id,profile_id,collector_agent_id,lease_generation)
          VALUES (2,100,201,8)");
    }));
    snmp_health_db_t('dishonest target counts are rejected',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_poll_runs SET run_status='running',started_at=scheduled_at,
          targets_attempted=2,targets_reachable=2,targets_failed=1 WHERE id=5000");
    }));

    $pdo->exec("INSERT INTO network_poll_run_targets
      (tenant_id,poll_run_id,device_id,target_ordinal,ip_address)
      VALUES (1,5000,1000,1,'10.0.0.1'),(1,5000,1001,2,'10.0.0.2')");
    snmp_health_db_t('target ordinal above the 128-device cap is rejected',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_poll_run_targets SET target_ordinal=129
          WHERE tenant_id=1 AND poll_run_id=5000 AND device_id=1000");
    }));
    snmp_health_db_t('target cannot attach another tenant device',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_poll_run_targets
          (tenant_id,poll_run_id,device_id,target_ordinal,ip_address)
          VALUES (1,5000,2000,3,'10.0.0.3')");
    }));
    snmp_health_db_t('target cannot skip directly to an incoherent reachable state',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_poll_run_targets SET target_status='reachable',sampled_at=NOW()
          WHERE tenant_id=1 AND poll_run_id=5000 AND device_id=1000");
    }));

    $pdo->exec("UPDATE network_poll_run_targets SET target_status='reachable',sys_uptime_ticks=9000,
      response_ms=12,sampled_at=assigned_at WHERE tenant_id=1 AND poll_run_id=5000 AND device_id=1000");
    $pdo->exec("UPDATE network_poll_run_targets SET target_status='failed',failure_code='timeout',
      sampled_at=assigned_at WHERE tenant_id=1 AND poll_run_id=5000 AND device_id=1001");
    snmp_health_db_t('failed target cannot retain a response metric',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_poll_run_targets SET response_ms=10
          WHERE tenant_id=1 AND poll_run_id=5000 AND device_id=1001");
    }));
    snmp_health_db_t('completed run cannot conceal a failed target count',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_poll_runs SET run_status='completed',started_at=scheduled_at,finished_at=scheduled_at,
          targets_attempted=2,targets_reachable=1,targets_failed=1 WHERE id=5000");
    }));
    $pdo->exec("UPDATE network_poll_runs SET run_status='partial',started_at=scheduled_at,finished_at=scheduled_at,
      targets_attempted=2,targets_reachable=1,targets_failed=1 WHERE id=5000");

    $pdo->exec("INSERT INTO network_device_poll_state
      (tenant_id,device_id,profile_id,last_poll_run_id,current_status,last_failure_code,
       consecutive_failures,last_attempt_at,last_success_at,next_poll_at,sys_uptime_ticks,response_ms)
      VALUES (1,1000,100,5000,'reachable','none',0,NOW(),NOW(),DATE_ADD(NOW(),INTERVAL 5 MINUTE),9000,12)");
    $pdo->exec("INSERT INTO network_device_poll_state
      (tenant_id,device_id,profile_id,last_poll_run_id,current_status,last_failure_code,
       consecutive_failures,last_attempt_at,last_failure_at,next_poll_at)
      VALUES (1,1001,100,5000,'degraded','timeout',1,NOW(),NOW(),DATE_ADD(NOW(),INTERVAL 1 MINUTE))");
    snmp_health_db_t('degraded state cannot cross the three-failure threshold',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_device_poll_state SET consecutive_failures=3
          WHERE tenant_id=1 AND device_id=1001");
    }));
    snmp_health_db_t('unreachable state requires at least three failures',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_device_poll_state SET current_status='unreachable',consecutive_failures=2
          WHERE tenant_id=1 AND device_id=1001");
    }));
    snmp_health_db_t('reachable state requires both latest metrics',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_device_poll_state SET response_ms=NULL
          WHERE tenant_id=1 AND device_id=1000");
    }));
    snmp_health_db_t('incoherent latest health state is rejected',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_device_poll_state SET current_status='unreachable',last_failure_code='none'
          WHERE tenant_id=1 AND device_id=1001");
    }));
    snmp_health_db_t('an attempted device state must carry its next due time',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_device_poll_state SET next_poll_at=NULL
          WHERE tenant_id=1 AND device_id=1001");
    }));
    snmp_health_db_t('a never-polled device cannot carry a fabricated next due time',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_device_poll_state
          (tenant_id,device_id,profile_id,current_status,next_poll_at)
          VALUES (2,2000,200,'never',NOW())");
    }));
    snmp_health_db_t('latest state cannot cite a foreign-tenant run',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_device_poll_state
          (tenant_id,device_id,profile_id,last_poll_run_id,current_status,last_attempt_at,last_success_at)
          VALUES (2,2000,200,5000,'reachable',NOW(),NOW())");
    }));

    $pdo->exec("INSERT INTO network_device_metric_samples
      (tenant_id,poll_run_id,device_id,metric_key,metric_value,observed_at)
      VALUES (1,5000,1000,'reachability',1,NOW()),
             (1,5000,1000,'sys_uptime_ticks',9000,NOW()),
             (1,5000,1000,'response_ms',12,NOW()),
             (1,5000,1001,'reachability',0,NOW())");
    snmp_health_db_t('sample replay is idempotently rejected',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_device_metric_samples
          (tenant_id,poll_run_id,device_id,metric_key,metric_value,observed_at)
          VALUES (1,5000,1000,'response_ms',12,NOW())");
    }));
    snmp_health_db_t('sample for an unassigned run-device pair is rejected',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_device_metric_samples
          (tenant_id,poll_run_id,device_id,metric_key,metric_value,observed_at)
          VALUES (1,5000,2000,'reachability',0,NOW())");
    }));
    snmp_health_db_t('out-of-range response sample is rejected',snmp_health_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_device_metric_samples
          (tenant_id,poll_run_id,device_id,metric_key,metric_value,observed_at)
          VALUES (1,5000,1001,'response_ms',60001,NOW())");
    }));

    $hour = gmdate('Y-m-d H:00:00');
    $pdo->prepare("INSERT INTO network_device_metric_rollups
      (tenant_id,device_id,bucket_kind,bucket_start,metric_key,sample_count,minimum_value,maximum_value,
       value_sum,average_value,first_observed_at,last_observed_at)
      VALUES (1,1000,'hour',?,'response_ms',2,10,12,22,11.0000,?,DATE_ADD(?,INTERVAL 30 MINUTE))")
        ->execute([$hour,$hour,$hour]);
    snmp_health_db_t('misaligned hourly rollup bucket is rejected',snmp_health_db_rejects(static function () use ($pdo,$hour): void {
        $pdo->prepare("INSERT INTO network_device_metric_rollups
          (tenant_id,device_id,bucket_kind,bucket_start,metric_key,sample_count,minimum_value,maximum_value,
           value_sum,average_value,first_observed_at,last_observed_at)
          VALUES (1,1001,'hour',DATE_ADD(?,INTERVAL 1 MINUTE),'reachability',1,0,0,0,0,?,?)")
            ->execute([$hour,$hour,$hour]);
    }));
    snmp_health_db_t('rollup cannot attach another tenant device',snmp_health_db_rejects(static function () use ($pdo,$hour): void {
        $pdo->prepare("INSERT INTO network_device_metric_rollups
          (tenant_id,device_id,bucket_kind,bucket_start,metric_key,sample_count,minimum_value,maximum_value,
           value_sum,average_value,first_observed_at,last_observed_at)
          VALUES (1,2000,'hour',?,'reachability',1,0,0,0,0,?,?)")->execute([$hour,$hour,$hour]);
    }));

    $final = mp_snmp_health_snapshot($pdo,$schema);
    snmp_health_db_t('protected verifier accepts populated exact schema',
        !empty($final['schema_ok']) && empty($final['drift']) && (int)$final['row_count'] > 0);
    $pdo->exec('ALTER TABLE network_poll_runs DROP CHECK ck_netpollrun_generation,
      ADD CONSTRAINT ck_netpollrun_generation CHECK (lease_generation >= 1 OR 1 = 1)');
    $drift = mp_snmp_health_snapshot($pdo,$schema);
    snmp_health_db_t('protected verifier refuses a same-name weakened check constraint',
        empty($drift['schema_ok']) && !empty($drift['drift']));
    $pdo->exec('ALTER TABLE network_poll_runs DROP CHECK ck_netpollrun_generation,
      ADD CONSTRAINT ck_netpollrun_generation CHECK (lease_generation >= 1)');
    $pdo->exec('DELETE FROM network_device_metric_samples');
    $pdo->exec("ALTER TABLE network_device_metric_samples DROP CHECK ck_netmetricsample_value,
      ADD CONSTRAINT ck_netmetricsample_value CHECK (
        (metric_key = 'reachability' AND metric_value <= 1)
        OR (metric_key = 'sys_uptime_tickz' AND metric_value <= 4294967295)
        OR (metric_key = 'response_mx' AND metric_value <= 60000))");
    $suffixDrift=mp_snmp_health_snapshot($pdo,$schema);
    snmp_health_db_t('protected verifier preserves and rejects changed underscore-suffixed literals',
        empty($suffixDrift['schema_ok'])&&!empty($suffixDrift['drift']));
} catch (Throwable $e) {
    fwrite(STDERR,'SNMP health migration DB test error: ' . $e->getMessage() . "\n");
    $fails++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quoted"); }
        catch (Throwable $e) { $fails++; }
    }
}
echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails === 0 ? 0 : 1);
