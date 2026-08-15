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
$referenceSchema = substr($schema,0,48) . '_snmp_if_ref';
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

function snmp_if_mig_db_verifier_rejects(PDO $pdo,string $schema): bool
{
    $snapshot = mp_snmp_if_mig_snapshot($pdo,$schema);
    return empty($snapshot['schema_ok']) && !empty($snapshot['drift']);
}

function snmp_if_mig_db_verifier_accepts(PDO $pdo,string $schema): bool
{
    $snapshot = mp_snmp_if_mig_snapshot($pdo,$schema);
    return !empty($snapshot['schema_ok']) && empty($snapshot['drift']);
}

function snmp_if_mig_db_schema_diagnostics(PDO $pdo,string $schema): array
{
    $actualChecks = [];
    $expectedChecks = [];
    $actualFks = [];
    foreach (mp_snmp_if_mig_tables() as $table) {
        $actualChecks[$table] = mp_snmp_if_mig_checks($pdo,$schema,$table);
        foreach (mp_snmp_if_mig_expected_checks()[$table] as $name=>$clause) {
            $expectedChecks[$table][$name] = mp_snmp_if_mig_norm_expression($clause);
        }
        $actualFks[$table] = mp_snmp_if_mig_fks($pdo,$schema,$table);
    }
    return [
        'foreign_keys'=>['actual'=>$actualFks,'expected'=>mp_snmp_if_mig_expected_fks($schema)],
        'checks'=>['actual'=>$actualChecks,'expected'=>$expectedChecks],
    ];
}

/** @return list<string> */
function snmp_if_mig_db_split(string $sql,string $marker): array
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

$interfaceTables = ['network_interface_runs','network_interfaces'];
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
    $foundationStatements = snmp_if_mig_db_split($foundation,'SET NAMES utf8mb4;');
    if (count($foundationStatements) !== 8) throw new RuntimeException('unexpected SNMP foundation shape');
    foreach ($foundationStatements as $statement) $pdo->exec($statement);

    $health = file_get_contents(
        __DIR__ . '/../../../portal/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql');
    if (!is_string($health)) throw new RuntimeException('could not read SNMP health migration');
    $healthStatements = snmp_if_mig_db_split($health,'SET NAMES utf8mb4;');
    if (count($healthStatements) !== 7) throw new RuntimeException('unexpected SNMP health shape');
    foreach ($healthStatements as $statement) $pdo->exec($statement);

    define('MP_SNMP_IF_MIG_APPLIER_PURE_TESTS',true);
    require_once __DIR__ . '/../apply_snmp_interfaces_migration.php';
    $migration = file_get_contents(
        __DIR__ . '/../../../portal/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql');
    if (!is_string($migration)) throw new RuntimeException('could not read SNMP interfaces migration');
    snmp_if_mig_db_t('full migration payload matches the applier pin',
        hash('sha256',$migration) === MP_SNMP_IF_MIG_FULL_SHA256 && strlen($migration) === 8337);
    snmp_if_mig_db_t('executable migration payload matches the applier pin',
        mp_snmp_if_mig_exec_sha($migration) === MP_SNMP_IF_MIG_EXEC_SHA256);
    $statements = mp_snmp_if_mig_split(mp_snmp_if_mig_exec_section(
        str_replace(["\r\n","\r"],"\n",$migration)));
    snmp_if_mig_db_t('migration is exactly two session statements plus two CREATEs',
        mp_snmp_if_mig_payload_shape($statements));
    foreach ($statements as $statement) $pdo->exec($statement);

    $snapshot = mp_snmp_if_mig_snapshot($pdo,$schema);
    if (empty($snapshot['schema_ok'])) {
        echo 'protected verifier diagnostics: ',
            json_encode($snapshot['mismatches'] ?? [],JSON_UNESCAPED_SLASHES),"\n";
        echo 'protected verifier metadata: ',
            json_encode(snmp_if_mig_db_schema_diagnostics($pdo,$schema),JSON_UNESCAPED_SLASHES),"\n";
    }
    snmp_if_mig_db_t('protected verifier accepts the exact empty post-state',
        !empty($snapshot['schema_ok']) && empty($snapshot['drift']) && (int)$snapshot['row_count'] === 0);
    foreach ($interfaceTables as $table) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        snmp_if_mig_db_t("$table starts empty",$count === 0);
        $nullable = $pdo->query('SELECT is_nullable FROM information_schema.columns WHERE table_schema='
            . $pdo->quote($schema) . ' AND table_name=' . $pdo->quote($table)
            . " AND column_name='tenant_id'")->fetchColumn();
        snmp_if_mig_db_t("$table requires direct tenant_id",$nullable === 'NO');
    }

    $pdo->exec('DROP TABLE network_interfaces');
    $partial = mp_snmp_if_mig_snapshot($pdo,$schema);
    snmp_if_mig_db_t('verifier recognizes only an exact empty contiguous prefix as resumable',
        !empty($partial['partial_create_ok']) && empty($partial['drift'])
        && $partial['present_tables'] === ['network_interface_runs']);
    $pdo->exec($statements[3]);
    snmp_if_mig_db_t('executing only the absent suffix restores the exact schema',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_interface_runs DROP CHECK ck_netifrun_times,
      ADD CONSTRAINT ck_netifrun_times CHECK (
        started_at >= scheduled_at AND observed_at IS NULL OR observed_at >= started_at
        AND (finished_at IS NULL OR finished_at >= started_at)
        AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at)
      )");
    snmp_if_mig_db_t('verifier rejects same-token weakened timestamp grouping',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_interface_runs DROP CHECK ck_netifrun_times,
      ADD CONSTRAINT ck_netifrun_times CHECK (
        started_at >= scheduled_at
        AND (observed_at IS NULL OR observed_at >= started_at)
        AND (finished_at IS NULL OR finished_at >= started_at)
        AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at)
      )");
    snmp_if_mig_db_t('exact timestamp grouping restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_rate,
      ADD CONSTRAINT ck_netif_rate CHECK (
        ((rate_state = 'current' AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NOT NULL AND out_bps IS NOT NULL)
        OR (rate_state IN ('learning','reset') AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NULL AND out_bps IS NULL)
        OR rate_state = 'unavailable')
        AND in_bps IS NULL AND out_bps IS NULL
      )");
    snmp_if_mig_db_t('verifier rejects same-token regrouped rate-state logic',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_rate,
      ADD CONSTRAINT ck_netif_rate CHECK (
        (rate_state = 'current' AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NOT NULL AND out_bps IS NOT NULL)
        OR (rate_state IN ('learning','reset') AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NULL AND out_bps IS NULL)
        OR (rate_state = 'unavailable' AND in_bps IS NULL AND out_bps IS NULL)
      )");
    snmp_if_mig_db_t('exact rate-state grouping restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_counters,
      ADD CONSTRAINT ck_netif_counters CHECK (
        (in_octets IS NULL OR in_octets <= 18446744073709551615)
        AND (out_octets IS NULL OR out_octets <= 18446744073709551615)
        AND sys_uptime_ticks <= 4294967295
      )");
    snmp_if_mig_db_t('verifier rejects omission of the discontinuity TimeTicks bound',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_counters,
      ADD CONSTRAINT ck_netif_counters CHECK (
        (in_octets IS NULL OR in_octets <= 18446744073709551615)
        AND (out_octets IS NULL OR out_octets <= 18446744073709551615)
        AND (counter_discontinuity_ticks IS NULL OR counter_discontinuity_ticks <= 4294967295)
        AND sys_uptime_ticks <= 4294967295
      )");
    snmp_if_mig_db_t('exact discontinuity TimeTicks bound restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_rate,
      ADD CONSTRAINT ck_netif_rate CHECK (
        (rate_state = 'current' AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND in_bps IS NOT NULL AND out_bps IS NOT NULL)
        OR (rate_state IN ('learning','reset') AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NULL AND out_bps IS NULL)
        OR (rate_state = 'unavailable' AND in_bps IS NULL AND out_bps IS NULL)
      )");
    snmp_if_mig_db_t('verifier rejects current rates without discontinuity evidence',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_rate,
      ADD CONSTRAINT ck_netif_rate CHECK (
        (rate_state = 'current' AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NOT NULL AND out_bps IS NOT NULL)
        OR (rate_state IN ('learning','reset') AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NULL AND out_bps IS NULL)
        OR (rate_state = 'unavailable' AND in_bps IS NULL AND out_bps IS NULL)
      )");
    snmp_if_mig_db_t('exact current discontinuity requirement restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_rate,
      ADD CONSTRAINT ck_netif_rate CHECK (
        (rate_state = 'current' AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NOT NULL AND out_bps IS NOT NULL)
        OR (rate_state IN ('learning','reset') AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND in_bps IS NULL AND out_bps IS NULL)
        OR (rate_state = 'unavailable' AND in_bps IS NULL AND out_bps IS NULL)
      )");
    snmp_if_mig_db_t('verifier rejects learning/reset state without discontinuity evidence',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_rate,
      ADD CONSTRAINT ck_netif_rate CHECK (
        (rate_state = 'current' AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NOT NULL AND out_bps IS NOT NULL)
        OR (rate_state IN ('learning','reset') AND is_present = 1
          AND in_octets IS NOT NULL AND out_octets IS NOT NULL
          AND counter_discontinuity_ticks IS NOT NULL
          AND in_bps IS NULL AND out_bps IS NULL)
        OR (rate_state = 'unavailable' AND in_bps IS NULL AND out_bps IS NULL)
      )");
    snmp_if_mig_db_t('exact learning/reset discontinuity requirement restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_interfaces MODIFY COLUMN counter_discontinuity_ticks
      BIGINT UNSIGNED NULL AFTER sys_uptime_ticks');
    snmp_if_mig_db_t('verifier rejects reordered counter-discontinuity metadata',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interfaces MODIFY COLUMN counter_discontinuity_ticks
      BIGINT UNSIGNED NULL AFTER out_octets');
    snmp_if_mig_db_t('exact counter-discontinuity ordinal restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_interfaces MODIFY COLUMN counter_discontinuity_ticks
      BIGINT NULL AFTER out_octets');
    snmp_if_mig_db_t('verifier rejects signed counter-discontinuity metadata',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interfaces MODIFY COLUMN counter_discontinuity_ticks
      BIGINT UNSIGNED NULL AFTER out_octets');
    snmp_if_mig_db_t('exact unsigned counter-discontinuity type restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_interfaces MODIFY COLUMN counter_discontinuity_ticks
      BIGINT UNSIGNED NOT NULL AFTER out_octets');
    snmp_if_mig_db_t('verifier rejects required counter-discontinuity metadata',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interfaces MODIFY COLUMN counter_discontinuity_ticks
      BIGINT UNSIGNED NULL AFTER out_octets');
    snmp_if_mig_db_t('nullable counter-discontinuity type restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec("ALTER TABLE network_interface_runs MODIFY COLUMN failure_code
      ENUM('','TIMEOUT','auth_report_rejected','transport_error','protocol_error',
        'deadline','interface_limit','collector_error') NOT NULL DEFAULT ''");
    snmp_if_mig_db_t('verifier rejects uppercase enum literals under binary collation',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec("ALTER TABLE network_interface_runs MODIFY COLUMN failure_code
      ENUM('','timeout','auth_report_rejected','transport_error','protocol_error',
        'deadline','interface_limit','collector_error') NOT NULL DEFAULT ''");
    snmp_if_mig_db_t('exact enum literals restore verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $upperPatternStatus = "(run_status = 'running' AND failure_code = '' AND interface_count = 0
      AND sys_uptime_ticks IS NULL AND report_hash = '' AND observed_at IS NULL AND finished_at IS NULL)
      OR (run_status = 'completed' AND failure_code = '' AND interface_count BETWEEN 1 AND 256
        AND report_hash REGEXP '^[0-9A-F]{64}$'
        AND sys_uptime_ticks IS NOT NULL AND observed_at IS NOT NULL AND finished_at IS NOT NULL)
      OR (run_status = 'failed' AND failure_code <> '' AND report_hash REGEXP '^[0-9A-F]{64}$'
        AND interface_count = 0 AND sys_uptime_ticks IS NULL AND observed_at IS NULL
        AND finished_at IS NOT NULL)
      OR (run_status = 'cancelled' AND failure_code = '' AND report_hash = '' AND interface_count = 0
        AND sys_uptime_ticks IS NULL AND observed_at IS NULL AND finished_at IS NOT NULL)";
    $pdo->exec('ALTER TABLE network_interface_runs DROP CHECK ck_netifrun_status,'
        .' ADD CONSTRAINT ck_netifrun_status CHECK (' . $upperPatternStatus . ')');
    snmp_if_mig_db_t('verifier rejects uppercase REGEXP literal bytes',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $exactStatus = str_replace('[0-9A-F]','[0-9a-f]',$upperPatternStatus);
    $pdo->exec('ALTER TABLE network_interface_runs DROP CHECK ck_netifrun_status,'
        .' ADD CONSTRAINT ck_netifrun_status CHECK (' . $exactStatus . ')');
    snmp_if_mig_db_t('exact REGEXP literal bytes restore verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_interfaces ALTER COLUMN if_name SET INVISIBLE');
    snmp_if_mig_db_t('verifier rejects unexpected column INVISIBLE metadata',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interfaces ALTER COLUMN if_name SET VISIBLE');
    snmp_if_mig_db_t('visible ordinary column restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_interfaces ADD KEY adversarial_prefix (if_name(8))');
    $prefixPart = $pdo->query("SELECT SUB_PART FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA=" . $pdo->quote($schema) . " AND TABLE_NAME='network_interfaces'
      AND INDEX_NAME='adversarial_prefix' AND SEQ_IN_INDEX=1")->fetchColumn();
    snmp_if_mig_db_t('verifier rejects and observes an unexpected prefix index',
        (int)$prefixPart === 8 && snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interfaces DROP INDEX adversarial_prefix');
    snmp_if_mig_db_t('removing the prefix index restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_interface_runs DROP INDEX idx_netifrun_device_time,
      ADD KEY idx_netifrun_device_time (tenant_id,device_id,scheduled_at DESC,id)');
    snmp_if_mig_db_t('verifier rejects a same-name descending index part',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interface_runs DROP INDEX idx_netifrun_device_time,
      ADD KEY idx_netifrun_device_time (tenant_id,device_id,scheduled_at,id)');
    snmp_if_mig_db_t('ascending index order restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));

    $pdo->exec('ALTER TABLE network_interface_runs ALTER INDEX idx_netifrun_device_time INVISIBLE');
    snmp_if_mig_db_t('verifier rejects an invisible expected index',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interface_runs ALTER INDEX idx_netifrun_device_time VISIBLE');
    snmp_if_mig_db_t('visible expected index restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));
    $indexTypes = $pdo->query("SELECT DISTINCT INDEX_TYPE FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA=" . $pdo->quote($schema) . " AND TABLE_NAME IN
        ('network_interface_runs','network_interfaces') ORDER BY INDEX_TYPE")
        ->fetchAll(PDO::FETCH_COLUMN);
    snmp_if_mig_db_t('exact InnoDB schema exposes only BTREE index metadata',
        $indexTypes === ['BTREE']);

    $admin->exec("CREATE DATABASE $quotedReference CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $admin->exec("CREATE TABLE $quotedReference.`tenants` (
      id INT UNSIGNED NOT NULL, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('ALTER TABLE network_interface_runs DROP FOREIGN KEY fk_netifrun_tenant');
    $pdo->exec("ALTER TABLE network_interface_runs
      ADD CONSTRAINT fk_netifrun_tenant FOREIGN KEY (tenant_id)
        REFERENCES $quotedReference.`tenants`(id)
        ON DELETE RESTRICT");
    snmp_if_mig_db_t('verifier rejects a same-name cross-schema foreign key',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interface_runs DROP FOREIGN KEY fk_netifrun_tenant');
    $pdo->exec("ALTER TABLE network_interface_runs
      ADD CONSTRAINT fk_netifrun_tenant FOREIGN KEY (tenant_id)
        REFERENCES tenants(id) ON DELETE RESTRICT");
    snmp_if_mig_db_t('local referenced schema restores verifier acceptance',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));
    $admin->exec("DROP DATABASE $quotedReference");

    $pdo->exec('ALTER TABLE network_interface_runs DROP FOREIGN KEY fk_netifrun_tenant');
    $pdo->exec("ALTER TABLE network_interface_runs
      ADD CONSTRAINT fk_netifrun_tenant FOREIGN KEY (tenant_id)
        REFERENCES tenants(id) ON UPDATE CASCADE ON DELETE RESTRICT");
    snmp_if_mig_db_t('verifier rejects a same-name foreign key with update cascade',
        snmp_if_mig_db_verifier_rejects($pdo,$schema));
    $pdo->exec('ALTER TABLE network_interface_runs DROP FOREIGN KEY fk_netifrun_tenant');
    $pdo->exec("ALTER TABLE network_interface_runs
      ADD CONSTRAINT fk_netifrun_tenant FOREIGN KEY (tenant_id)
        REFERENCES tenants(id) ON DELETE RESTRICT");
    snmp_if_mig_db_t('omitted update rule restores exact NO ACTION metadata',
        snmp_if_mig_db_verifier_accepts($pdo,$schema));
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
    $final = mp_snmp_if_mig_snapshot($pdo,$schema);
    snmp_if_mig_db_t('protected verifier accepts populated exact schema',
        !empty($final['schema_ok']) && empty($final['drift']) && (int)$final['row_count'] === 2);

    $pdo->exec("ALTER TABLE network_interfaces DROP CHECK ck_netif_times,
      ADD CONSTRAINT ck_netif_times CHECK (counter_observed_at <= last_seen_at OR 1=1)");
    $drift = mp_snmp_if_mig_snapshot($pdo,$schema);
    snmp_if_mig_db_t('protected verifier refuses a same-name weakened populated check constraint',
        empty($drift['schema_ok']) && !empty($drift['drift']));
} catch (Throwable $e) {
    fwrite(STDERR,'SNMP interfaces migration DB test error: ' . $e->getMessage() . "\n");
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
