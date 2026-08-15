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
$referenceSchema = substr($schema,0,49) . '_snmp_alert_ref';
if (!preg_match('/^[a-zA-Z0-9_]+$/',$referenceSchema) || strlen($referenceSchema) > 64
    || $referenceSchema === $schema) {
    fwrite(STDERR,"derived reference test schema is unsafe\n");
    exit(2);
}
$quoted = '`' . $schema . '`';
$quotedReference = '`' . $referenceSchema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$fails = 0;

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

function snmp_alert_mig_db_verifier_rejects(PDO $pdo,string $schema): bool
{
    $snapshot = mp_snmp_alert_mig_snapshot($pdo,$schema);
    return empty($snapshot['schema_ok']) && !empty($snapshot['drift']);
}

function snmp_alert_mig_db_verifier_accepts(PDO $pdo,string $schema): bool
{
    $snapshot = mp_snmp_alert_mig_snapshot($pdo,$schema);
    return !empty($snapshot['schema_ok']) && empty($snapshot['drift']);
}

function snmp_alert_mig_db_schema_diagnostics(PDO $pdo,string $schema): array
{
    $columns = mp_snmp_alert_mig_columns($pdo,$schema,'network_alerts');
    $expectedColumns = mp_snmp_alert_mig_expected_columns()['network_alerts'];
    $actualChecks = [];
    $expectedChecks = [];
    foreach (mp_snmp_alert_mig_tables() as $table) {
        $actualChecks[$table] = mp_snmp_alert_mig_checks($pdo,$schema,$table);
        foreach (mp_snmp_alert_mig_expected_checks()[$table] as $name=>$clause) {
            $expectedChecks[$table][$name] = mp_snmp_alert_mig_norm_expression($clause);
        }
    }
    $actualFks = [];
    foreach (mp_snmp_alert_mig_tables() as $table) {
        $actualFks[$table] = mp_snmp_alert_mig_fks($pdo,$schema,$table);
    }
    return [
        'active_rule_key'=>[
            'actual'=>$columns['active_rule_key'] ?? null,
            'expected'=>$expectedColumns['active_rule_key'],
        ],
        'foreign_keys'=>['actual'=>$actualFks,'expected'=>mp_snmp_alert_mig_expected_fks($schema)],
        'checks'=>['actual'=>$actualChecks,'expected'=>$expectedChecks],
    ];
}

/** @return list<string> */
function snmp_alert_mig_db_split(string $sql,string $marker): array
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

$alertTables = ['network_alert_policies','network_alerts','network_alert_deliveries'];
try {
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER,PDO::ATTR_EMULATE_PREPARES=>false];
    $admin = new PDO($serverDsn,$user,$pass,$options);
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("DROP DATABASE IF EXISTS $quotedReference");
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

    $foundation = file_get_contents(
        __DIR__ . '/../../../portal/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql');
    if (!is_string($foundation)) throw new RuntimeException('could not read SNMP foundation migration');
    $foundationStatements = snmp_alert_mig_db_split($foundation,'SET NAMES utf8mb4;');
    if (count($foundationStatements) !== 8) throw new RuntimeException('unexpected SNMP foundation shape');
    foreach ($foundationStatements as $statement) $pdo->exec($statement);

    $health = file_get_contents(
        __DIR__ . '/../../../portal/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql');
    if (!is_string($health)) throw new RuntimeException('could not read SNMP health migration');
    $healthStatements = snmp_alert_mig_db_split($health,'SET NAMES utf8mb4;');
    if (count($healthStatements) !== 7) throw new RuntimeException('unexpected SNMP health shape');
    foreach ($healthStatements as $statement) $pdo->exec($statement);

    define('MP_SNMP_ALERT_MIG_APPLIER_PURE_TESTS',true);
    require_once __DIR__ . '/../apply_snmp_network_alerts_migration.php';
    $migration = file_get_contents(
        __DIR__ . '/../../../portal/db/migrations/2026-08-14_phase7_3_snmp_network_alerts.sql');
    if (!is_string($migration)) throw new RuntimeException('could not read SNMP network-alert migration');
    $normalizedMigration = str_replace(["\r\n","\r"],"\n",$migration);
    snmp_alert_mig_db_t('full migration payload matches the applier pin',
        hash('sha256',$normalizedMigration) === MP_SNMP_ALERT_MIG_FULL_SHA256);
    snmp_alert_mig_db_t('executable migration payload matches the applier pin',
        mp_snmp_alert_mig_exec_sha($migration) === MP_SNMP_ALERT_MIG_EXEC_SHA256);
    $statements = mp_snmp_alert_mig_split(
        mp_snmp_alert_mig_exec_section($normalizedMigration));
    snmp_alert_mig_db_t('migration is exactly two session statements plus three CREATEs',
        mp_snmp_alert_mig_payload_shape($statements));
    foreach ($statements as $statement) $pdo->exec($statement);

    $snapshot = mp_snmp_alert_mig_snapshot($pdo,$schema);
    if (empty($snapshot['schema_ok'])) {
        echo 'protected verifier diagnostics: ',
            json_encode($snapshot['mismatches'] ?? [],JSON_UNESCAPED_SLASHES),"\n";
        echo 'protected verifier metadata: ',
            json_encode(snmp_alert_mig_db_schema_diagnostics($pdo,$schema),JSON_UNESCAPED_SLASHES),"\n";
    }
    snmp_alert_mig_db_t('protected verifier accepts the exact empty post-state',
        !empty($snapshot['schema_ok']) && empty($snapshot['drift']) && (int)$snapshot['row_count'] === 0);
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

    $pdo->exec('DROP TABLE network_alert_deliveries');
    $pdo->exec('DROP TABLE network_alerts');
    $partial = mp_snmp_alert_mig_snapshot($pdo,$schema);
    snmp_alert_mig_db_t('verifier recognizes only an exact empty contiguous prefix as resumable',
        !empty($partial['partial_create_ok']) && empty($partial['drift'])
        && $partial['present_tables'] === ['network_alert_policies']);
    $pdo->exec($statements[3]);
    $pdo->exec($statements[4]);
    snmp_alert_mig_db_t('executing only the absent suffix restores the exact schema',
        !empty(mp_snmp_alert_mig_snapshot($pdo,$schema)['schema_ok']));

    $pdo->exec("ALTER TABLE network_alerts DROP CHECK ck_netalert_lifecycle,
      ADD CONSTRAINT ck_netalert_lifecycle CHECK (
        ((status = 'open' AND acked_at IS NULL
          AND resolved_at IS NULL AND resolution_reason = '')
          OR (status = 'acked' AND acked_at IS NOT NULL
            AND resolved_at IS NULL AND resolution_reason = '')
          OR status = 'resolved')
        AND resolved_at IS NOT NULL AND resolution_reason <> ''
      )");
    snmp_alert_mig_db_t('verifier rejects same-token weakened lifecycle grouping',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_alerts DROP CHECK ck_netalert_lifecycle,
      ADD CONSTRAINT ck_netalert_lifecycle CHECK (
        (status = 'open' AND acked_at IS NULL
          AND resolved_at IS NULL AND resolution_reason = '')
        OR (status = 'acked' AND acked_at IS NOT NULL
          AND resolved_at IS NULL AND resolution_reason = '')
        OR (status = 'resolved' AND resolved_at IS NOT NULL AND resolution_reason <> '')
      )");
    snmp_alert_mig_db_t('exact lifecycle grouping restores verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_alerts DROP CHECK ck_netalert_times,
      ADD CONSTRAINT ck_netalert_times CHECK (
        last_observed_at >= opened_at
        AND acked_at IS NULL OR acked_at >= opened_at
        AND (resolved_at IS NULL OR resolved_at >= opened_at)
        AND (resolved_at IS NULL OR acked_at IS NULL OR resolved_at >= acked_at)
        AND (resolved_at IS NULL OR resolved_at = last_observed_at)
      )");
    snmp_alert_mig_db_t('verifier rejects same-token weakened timestamp grouping',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_alerts DROP CHECK ck_netalert_times,
      ADD CONSTRAINT ck_netalert_times CHECK (
        last_observed_at >= opened_at
        AND (acked_at IS NULL OR acked_at >= opened_at)
        AND (resolved_at IS NULL OR resolved_at >= opened_at)
        AND (resolved_at IS NULL OR acked_at IS NULL OR resolved_at >= acked_at)
        AND (resolved_at IS NULL OR resolved_at = last_observed_at)
      )");
    snmp_alert_mig_db_t('exact timestamp grouping restores verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_alerts MODIFY COLUMN last_failure_code
      ENUM('TIMEOUT','auth_report_rejected','transport_error','protocol_error') NOT NULL");
    snmp_alert_mig_db_t('verifier rejects uppercase enum literals under binary collation',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_alerts MODIFY COLUMN last_failure_code
      ENUM('timeout','auth_report_rejected','transport_error','protocol_error') NOT NULL");
    snmp_alert_mig_db_t('exact enum literals restore verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_alerts MODIFY COLUMN severity
      ENUM('CRITICAL') NOT NULL DEFAULT 'CRITICAL'");
    snmp_alert_mig_db_t('verifier rejects an uppercase enum default literal under binary collation',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_alerts MODIFY COLUMN severity
      ENUM('critical') NOT NULL DEFAULT 'critical'");
    snmp_alert_mig_db_t('exact enum and default literals restore verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_alerts MODIFY COLUMN active_rule_key VARCHAR(32)
      GENERATED ALWAYS AS
        (CASE WHEN status IN ('OPEN','ACKED') THEN rule_key ELSE NULL END) STORED");
    snmp_alert_mig_db_t('verifier rejects uppercase generated-expression literals',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_alerts MODIFY COLUMN active_rule_key VARCHAR(32)
      GENERATED ALWAYS AS
        (CASE WHEN status IN ('open','acked') THEN rule_key ELSE NULL END) STORED");
    snmp_alert_mig_db_t('exact generated-expression literals restore verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_alerts ALTER COLUMN message SET INVISIBLE');
    snmp_alert_mig_db_t('verifier rejects unexpected column INVISIBLE metadata',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_alerts ALTER COLUMN message SET VISIBLE');
    snmp_alert_mig_db_t('visible ordinary column restores verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_alert_deliveries
      DROP INDEX uq_netalertdelivery_event_target,
      ADD UNIQUE KEY uq_netalertdelivery_event_target
        (tenant_id,network_alert_id,event,channel,target(191))');
    snmp_alert_mig_db_t('verifier rejects a same-name prefix index',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_alert_deliveries
      DROP INDEX uq_netalertdelivery_event_target,
      ADD UNIQUE KEY uq_netalertdelivery_event_target
        (tenant_id,network_alert_id,event,channel,target)');
    snmp_alert_mig_db_t('full-width index key restores verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_alerts DROP INDEX idx_netalert_status_time,
      ADD KEY idx_netalert_status_time (tenant_id,status,opened_at DESC,id)');
    snmp_alert_mig_db_t('verifier rejects a same-name descending index part',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_alerts DROP INDEX idx_netalert_status_time,
      ADD KEY idx_netalert_status_time (tenant_id,status,opened_at,id)');
    snmp_alert_mig_db_t('ascending index order restores verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_alerts ALTER INDEX idx_netalert_status_time INVISIBLE');
    snmp_alert_mig_db_t('verifier rejects an invisible expected index',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_alerts ALTER INDEX idx_netalert_status_time VISIBLE');
    snmp_alert_mig_db_t('visible expected index restores verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));
    /* InnoDB persists every ordinary index in this schema as BTREE; it cannot retain
       a distinct HASH index type to use as an isolated adversarial mutation. */
    $indexTypes = $pdo->query("SELECT DISTINCT INDEX_TYPE FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA=" . $pdo->quote($schema) . " AND TABLE_NAME IN
        ('network_alert_policies','network_alerts','network_alert_deliveries')
      ORDER BY INDEX_TYPE")->fetchAll(PDO::FETCH_COLUMN);
    snmp_alert_mig_db_t('exact InnoDB schema exposes only BTREE index metadata',
        $indexTypes === ['BTREE']);

    $admin->exec("CREATE DATABASE $quotedReference CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $admin->exec("CREATE TABLE $quotedReference.`tenants` (
      id INT UNSIGNED NOT NULL, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('ALTER TABLE network_alert_policies DROP FOREIGN KEY fk_netalertpolicy_tenant');
    $pdo->exec("ALTER TABLE network_alert_policies
      ADD CONSTRAINT fk_netalertpolicy_tenant FOREIGN KEY (tenant_id)
        REFERENCES $quotedReference.`tenants`(id)
        ON UPDATE RESTRICT ON DELETE RESTRICT");
    snmp_alert_mig_db_t('verifier rejects a same-name cross-schema foreign key',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_alert_policies DROP FOREIGN KEY fk_netalertpolicy_tenant');
    $pdo->exec("ALTER TABLE network_alert_policies
      ADD CONSTRAINT fk_netalertpolicy_tenant FOREIGN KEY (tenant_id)
        REFERENCES tenants(id) ON UPDATE RESTRICT ON DELETE RESTRICT");
    snmp_alert_mig_db_t('local referenced schema restores verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));
    $admin->exec("DROP DATABASE $quotedReference");

    $pdo->exec('ALTER TABLE network_alert_policies DROP FOREIGN KEY fk_netalertpolicy_tenant');
    $pdo->exec("ALTER TABLE network_alert_policies
      ADD CONSTRAINT fk_netalertpolicy_tenant FOREIGN KEY (tenant_id)
        REFERENCES tenants(id) ON UPDATE CASCADE ON DELETE RESTRICT");
    snmp_alert_mig_db_t('verifier rejects a same-name foreign key with update cascade',
        snmp_alert_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_alert_policies DROP FOREIGN KEY fk_netalertpolicy_tenant');
    $pdo->exec("ALTER TABLE network_alert_policies
      ADD CONSTRAINT fk_netalertpolicy_tenant FOREIGN KEY (tenant_id)
        REFERENCES tenants(id) ON UPDATE RESTRICT ON DELETE RESTRICT");
    snmp_alert_mig_db_t('restrict update rule restores verifier acceptance',
        snmp_alert_mig_db_verifier_accepts($pdo,$schema));
    /* MySQL 8 exposes NONE as the only MATCH_OPTION value, so unlike schema and
       update-rule drift there is no distinct persisted MATCH value to mutate to. */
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

    $final = mp_snmp_alert_mig_snapshot($pdo,$schema);
    snmp_alert_mig_db_t('protected verifier accepts populated exact schema',
        !empty($final['schema_ok']) && empty($final['drift']) && (int)$final['row_count'] === 3);
    $pdo->exec('ALTER TABLE network_alerts DROP CHECK ck_netalert_failures,
      ADD CONSTRAINT ck_netalert_failures CHECK (
        (notification_snapshot_enabled IN (0,1)
         AND last_consecutive_failures BETWEEN 3 AND 65535
         AND opened_poll_run_id >= 1 AND last_poll_run_id >= opened_poll_run_id) OR 1=1)');
    $drift = mp_snmp_alert_mig_snapshot($pdo,$schema);
    snmp_alert_mig_db_t('protected verifier refuses a same-name weakened check constraint',
        empty($drift['schema_ok']) && !empty($drift['drift']));
} catch (Throwable $e) {
    fwrite(STDERR,'SNMP network-alert migration DB test error: ' . $e->getMessage() . "\n");
    $fails++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quoted"); }
        catch (Throwable $e) { $fails++; }
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedReference"); }
        catch (Throwable $e) { $fails++; }
    }
}
echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails === 0 ? 0 : 1);
