<?php
/** Real-MySQL proof for the protected Script Community foundation state machine. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/script_community_foundation_migration_contract.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$dbSecret = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');

if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES'
    || preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/iD', $base) !== 1) {
    fwrite(STDERR, "protected script community DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}

$schema = substr($base, 0, 40) . '_scfm_protected';
if (preg_match('/^[a-zA-Z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived test schema is unsafe\n");
    exit(2);
}
$quotedSchema = chr(96) . $schema . chr(96);
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_CASE => PDO::CASE_NATURAL,
    PDO::ATTR_EMULATE_PREPARES => false,
];
$pass = 0;
$fail = 0;
$admin = null;
$limitedUserSpec = null;
$limitedRoleSpec = null;
$quotedCaseVariant = null;

function scfmp_check(string $name, bool $ok, ?string $detail = null): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; }
    else {
        $fail++;
        echo "FAIL $name" . ($detail === null ? '' : ': ' . $detail) . "\n";
    }
}

function scfmp_throws(callable $operation, ?string $message = null): bool
{
    try { $operation(); }
    catch (Throwable $e) { return $message === null || $e->getMessage() === $message; }
    return false;
}

function scfmp_connect(string $serverDsn, string $schema, string $user, string $dbSecret, array $options): PDO
{
    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $dbSecret, $options);
    $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
        . "NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function scfmp_case_variant_schema(string $schema): string
{
    for ($index = 0; $index < strlen($schema); $index++) {
        $character = $schema[$index];
        if ($character >= 'a' && $character <= 'z') {
            return substr($schema, 0, $index) . strtoupper($character) . substr($schema, $index + 1);
        }
        if ($character >= 'A' && $character <= 'Z') {
            return substr($schema, 0, $index) . strtolower($character) . substr($schema, $index + 1);
        }
    }
    throw new RuntimeException('test schema cannot form a case-only variant');
}

/** @param list<string> $catalogStatements */
function scfmp_reset_fixture(
    PDO $admin,
    string $quotedSchema,
    string $serverDsn,
    string $schema,
    string $user,
    string $dbSecret,
    array $options,
    array $catalogStatements
): PDO {
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = scfmp_connect($serverDsn, $schema, $user, $dbSecret, $options);
    $pdo->exec("CREATE TABLE tenants (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        slug VARCHAR(64) NOT NULL,
        name VARCHAR(128) NOT NULL,
        status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_tenants_slug (slug)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec('CREATE TABLE users (
        id INT UNSIGNED NOT NULL,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec("CREATE TABLE scripts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        tenant_id INT UNSIGNED NULL DEFAULT 1,
        name VARCHAR(160) NOT NULL,
        description VARCHAR(500) NOT NULL DEFAULT '',
        language ENUM('powershell','cmd') NOT NULL DEFAULT 'powershell',
        platform VARCHAR(40) NOT NULL DEFAULT 'powershell',
        risk_level ENUM('low','medium','high') NULL,
        generated_by_ai TINYINT(1) NOT NULL DEFAULT 0,
        ai_review_status ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none',
        review_required TINYINT(1) NOT NULL DEFAULT 0,
        body MEDIUMTEXT NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        run_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_scripts_tenant_name (tenant_id, name),
        CONSTRAINT fk_scripts_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_scripts_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO tenants(id,slug,name) VALUES
        (1,'publisher','Publisher tenant'),(2,'importer','Importer tenant')");
    $pdo->exec('INSERT INTO users(id) VALUES (11),(22)');
    scp_apply_statements($pdo, $schema, $catalogStatements);
    return $pdo;
}

try {
    $admin = new PDO($serverDsn, $user, $dbSecret, $options);

    $catalogPath = scp_repo_root() . '/' . MP_SCP_MIGRATION_REPO_PATH;
    $catalogSql = file_get_contents($catalogPath);
    if (!is_string($catalogSql) || scp_payload_errors($catalogSql) !== []) {
        throw new RuntimeException('could not load the protected catalog prerequisite payload');
    }
    $catalogStatements = scp_split_statements(scp_exec_section($catalogSql));

    $communityPath = scfm_repo_root() . '/' . MP_SCFM_MIGRATION_REPO_PATH;
    $communitySql = file_get_contents($communityPath);
    if (!is_string($communitySql)) throw new RuntimeException('could not load community payload');
    $payloadErrors = scfm_payload_errors($communitySql);
    $communityStatements = scfm_split_statements(scfm_exec_section($communitySql));
    scfmp_check('protected contract accepts the exact merged community payload',
        $payloadErrors === [] && scfm_payload_shape_ok($communityStatements),
        $payloadErrors === [] ? null : implode('; ', $payloadErrors)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $s0 = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('real MySQL clean prerequisite classifies as S0',
        $s0['recovery_state'] === 'S0'
        && $s0['table_exists'] === false
        && $s0['row_count'] === 0
        && $s0['reserved_prefix_row_count'] === 0
    );
    $accountSuffix = substr(hash('sha256', $schema), 0, 8);
    $limitedUserName = 'scfm_limited_' . $accountSuffix;
    $limitedRoleName = 'scfm_trg_role_' . $accountSuffix;
    $limitedUserSpec = $admin->quote($limitedUserName) . '@' . $admin->quote('%');
    $limitedRoleSpec = $admin->quote($limitedRoleName) . '@' . $admin->quote('%');
    $limitedSecret = bin2hex(random_bytes(18));
    $admin->exec("DROP USER IF EXISTS $limitedUserSpec");
    $admin->exec("DROP ROLE IF EXISTS $limitedRoleSpec");
    $admin->exec("CREATE USER $limitedUserSpec IDENTIFIED BY " . $admin->quote($limitedSecret));
    $admin->exec("GRANT SELECT ON $quotedSchema.* TO $limitedUserSpec");
    $limitedPdo = scfmp_connect(
        $serverDsn, $schema, $limitedUserName, $limitedSecret, $options
    );
    $noTriggerIntrospectionRefused = scfmp_throws(
        static fn() => scfm_migration_snapshot($limitedPdo, $schema),
        'effective schema TRIGGER privilege is not proven'
    );
    $noTriggerApplyRefused = scfmp_throws(
        static fn() => scfm_apply_statements($limitedPdo, $schema, $communityStatements),
        'effective schema TRIGGER privilege is not proven'
    );
    scfmp_check('principal without schema TRIGGER proof refuses introspection and apply before DDL',
        $noTriggerIntrospectionRefused
        && $noTriggerApplyRefused
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );
    $limitedPdo = null;
    $admin->exec("CREATE ROLE $limitedRoleSpec");
    $admin->exec("GRANT TRIGGER ON $quotedSchema.* TO $limitedRoleSpec");
    $admin->exec("GRANT $limitedRoleSpec TO $limitedUserSpec");
    $admin->exec("SET DEFAULT ROLE $limitedRoleSpec TO $limitedUserSpec");
    $rolePdo = scfmp_connect(
        $serverDsn, $schema, $limitedUserName, $limitedSecret, $options
    );
    $roleSnapshot = scfm_migration_snapshot($rolePdo, $schema);
    scfmp_check('active-role schema TRIGGER grant makes trigger enumeration trustworthy',
        $roleSnapshot['recovery_state'] === 'S0'
        && $roleSnapshot['drift'] === false
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );
    $rolePdo = null;
    $admin->exec("DROP USER $limitedUserSpec");
    $limitedUserSpec = null;
    $admin->exec("DROP ROLE $limitedRoleSpec");
    $limitedRoleSpec = null;
    $secondConnection = scfmp_connect($serverDsn, $schema, $user, $dbSecret, $options);
    $firstOwnsLock = scfm_migration_lock($pdo);
    $secondAcquiredDuringContention = scfm_migration_lock($secondConnection);
    if ($secondAcquiredDuringContention) scfm_migration_unlock($secondConnection);
    $secondRefused = !$secondAcquiredDuringContention;
    scfm_migration_unlock($pdo);
    $secondAcquiredAfterRelease = scfm_migration_lock($secondConnection);
    scfm_migration_unlock($secondConnection);
    scfmp_check('advisory lock contention refuses a second migration connection',
        $firstOwnsLock && $secondRefused && $secondAcquiredAfterRelease
    );
    $fromS0 = scfm_apply_statements($pdo, $schema, $communityStatements);
    scfmp_check('S0 applies through exact empty checkpoints to S3',
        $fromS0['resumed_from'] === 'S0'
        && $fromS0['post']['recovery_state'] === 'S3'
        && $fromS0['post']['schema_ok'] === true
        && $fromS0['post']['row_count'] === 0,
        implode('; ', $fromS0['post']['mismatches'])
    );
    scfmp_check('exact S3 never reruns the scripts ALTER',
        scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing final schema'
        )
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    foreach (array_slice($communityStatements, 0, 3) as $statement) $pdo->exec($statement);
    $s1 = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('real MySQL publications-only crash checkpoint is exact empty S1',
        $s1['recovery_state'] === 'S1'
        && $s1['table_exists'] === true
        && $s1['partial_create_ok'] === true
        && $s1['row_count'] === 0,
        implode('; ', $s1['mismatches'])
    );
    $fromS1 = scfm_apply_statements($pdo, $schema, $communityStatements);
    scfmp_check('S1 resumes without recreating publications and reaches S3',
        $fromS1['resumed_from'] === 'S1'
        && $fromS1['post']['recovery_state'] === 'S3'
        && $fromS1['post']['row_count'] === 0,
        implode('; ', $fromS1['post']['mismatches'])
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    foreach (array_slice($communityStatements, 0, 3) as $statement) $pdo->exec($statement);
    $nonemptyPublication = $pdo->prepare('INSERT INTO script_community_publications (
        catalog_key,catalog_revision,publisher_tenant_id,source_script_id,source_script_version,
        name,description,language,platform,risk_level,review_required,body,published_by,published_at
    ) VALUES (?,?,1,501,1,\'Nonempty checkpoint\',\'fixture\',\'powershell\',\'powershell\',
        \'medium\',1,\'Write-Output nonempty\',11,\'2026-08-21 12:00:00\')');
    $nonemptyPublication->execute([
        'community_' . str_repeat('8', 32),
        str_repeat('9', 64),
    ]);
    $nonemptyS1 = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('nonempty exact publications checkpoint refuses before withdrawals CREATE',
        $nonemptyS1['recovery_state'] === 'DRIFT'
        && $nonemptyS1['publication_row_count'] === 1
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_WITHDRAWALS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    foreach (array_slice($communityStatements, 0, 3) as $statement) $pdo->exec($statement);
    $pdo->exec('CREATE TRIGGER trg_scriptcommunitypub_rogue
        BEFORE INSERT ON script_community_publications
        FOR EACH ROW SET NEW.description = NEW.description');
    $triggeredS1 = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('rogue publication trigger makes exact empty S1 drift before withdrawals CREATE',
        $triggeredS1['recovery_state'] === 'DRIFT'
        && $triggeredS1['partial_create_ok'] === false
        && str_contains(implode('; ', $triggeredS1['mismatches']), 'triggers mismatch')
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_WITHDRAWALS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    foreach (array_slice($communityStatements, 0, 4) as $statement) $pdo->exec($statement);
    $s2 = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('real MySQL two-table crash checkpoint is exact empty S2',
        $s2['recovery_state'] === 'S2'
        && $s2['table_exists'] === true
        && $s2['partial_create_ok'] === true
        && $s2['row_count'] === 0,
        implode('; ', $s2['mismatches'])
    );
    $fromS2 = scfm_apply_statements($pdo, $schema, $communityStatements);
    scfmp_check('S2 resumes with only the pinned scripts ALTER and reaches S3',
        $fromS2['resumed_from'] === 'S2'
        && $fromS2['post']['recovery_state'] === 'S3'
        && $fromS2['post']['row_count'] === 0,
        implode('; ', $fromS2['post']['mismatches'])
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $reservedKey = 'community_' . str_repeat('a', 32);
    $reservedRevision = str_repeat('b', 64);
    $insertReserved = $pdo->prepare("INSERT INTO scripts (
        tenant_id,name,description,language,platform,risk_level,generated_by_ai,ai_review_status,
        review_required,catalog_key,catalog_revision,catalog_imported_at,body,version,run_count,
        created_by,created_at,updated_at
    ) VALUES (1,'Reserved collision','preflight fixture','powershell','powershell','low',0,'none',0,
        ?,?,'2026-08-21 12:00:00','Write-Output collision',1,0,11,
        '2026-08-21 12:00:00','2026-08-21 12:00:00')");
    $insertReserved->execute([$reservedKey, $reservedRevision]);
    $collision = scfm_migration_snapshot($pdo, $schema);
    $collisionRefused = scfmp_throws(
        static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
        'existing object drift'
    );
    scfmp_check('reserved prefix collision is bounded drift and is refused before first CREATE',
        $collision['recovery_state'] === 'DRIFT'
        && $collision['reserved_prefix_row_count'] === 1
        && $collision['row_count'] === 0
        && $collisionRefused
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec('ALTER TABLE scripts DROP FOREIGN KEY fk_scripts_tenant');
    $pdo->exec('ALTER TABLE tenants MODIFY id INT UNSIGNED NOT NULL');
    $tenantDrift = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('tenant id anchor drift is refused before first CREATE',
        $tenantDrift['recovery_state'] === 'DRIFT'
        && str_contains(implode('; ', $tenantDrift['mismatches']), 'tenants column id extra mismatch')
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'incompatible prerequisite tenants column id extra mismatch'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec('ALTER TABLE scripts DROP FOREIGN KEY fk_scripts_user');
    $pdo->exec('ALTER TABLE scripts
        ADD CONSTRAINT fk_scripts_user FOREIGN KEY (created_by)
            REFERENCES users(id) ON DELETE CASCADE ON UPDATE NO ACTION');
    $userForeignKeyDrift = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('legacy scripts user FK drift is refused before publications CREATE',
        $userForeignKeyDrift['recovery_state'] === 'DRIFT'
        && str_contains(
            implode('; ', $userForeignKeyDrift['mismatches']),
            'scripts foreign key fk_scripts_user mismatch'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $caseVariantSchema = scfmp_case_variant_schema($schema);
    $quotedCaseVariant = chr(96) . $caseVariantSchema . chr(96);
    $admin->exec("DROP DATABASE IF EXISTS $quotedCaseVariant");
    $admin->exec("CREATE DATABASE $quotedCaseVariant CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $admin->exec("CREATE TABLE $quotedCaseVariant.users (
        id INT UNSIGNED NOT NULL,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB");
    $pdo->exec('ALTER TABLE scripts DROP FOREIGN KEY fk_scripts_user');
    $pdo->exec("ALTER TABLE scripts
        ADD CONSTRAINT fk_scripts_user FOREIGN KEY (created_by)
            REFERENCES $quotedCaseVariant.users(id) ON DELETE SET NULL ON UPDATE NO ACTION");
    $caseVariantForeignKeyDrift = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('case-variant cross-schema FK is refused before publications CREATE',
        $caseVariantForeignKeyDrift['recovery_state'] === 'DRIFT'
        && str_contains(
            implode('; ', $caseVariantForeignKeyDrift['mismatches']),
            'scripts foreign key fk_scripts_user mismatch'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );
    $pdo->exec('ALTER TABLE scripts DROP FOREIGN KEY fk_scripts_user');
    $admin->exec("DROP DATABASE IF EXISTS $quotedCaseVariant");
    $quotedCaseVariant = null;

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec('ALTER TABLE scripts
        ADD COLUMN COMMUNITY_Shadow_Tenant_ID INT UNSIGNED NULL,
        ADD UNIQUE KEY UQ_COMMUNITY_BODY (COMMUNITY_Shadow_Tenant_ID),
        ADD CONSTRAINT FK_SCRIPTS_COMMUNITY_SHADOW FOREIGN KEY (COMMUNITY_Shadow_Tenant_ID)
            REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE RESTRICT');
    $preObjectDrift = scfm_migration_snapshot($pdo, $schema);
    $preObjectText = implode('; ', $preObjectDrift['mismatches']);
    scfmp_check('unexpected community column index and FK make S0 drift before publications CREATE',
        $preObjectDrift['recovery_state'] === 'DRIFT'
        && str_contains(strtolower($preObjectText), 'unexpected community column community_shadow_tenant_id')
        && str_contains(strtolower($preObjectText), 'extra unique index uq_community_body is not allowed')
        && str_contains(strtolower($preObjectText), 'unexpected community index uq_community_body')
        && str_contains(strtolower($preObjectText), 'extra foreign key fk_scripts_community_shadow is not allowed')
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec('CREATE TABLE script_catalog_gate (
        catalog_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        PRIMARY KEY (catalog_key)
    ) ENGINE=InnoDB');
    $pdo->exec('ALTER TABLE scripts
        ADD UNIQUE KEY uq_scripts_global_catalog_key (catalog_key),
        ADD CONSTRAINT fk_scripts_catalog_gate FOREIGN KEY (catalog_key)
            REFERENCES script_catalog_gate(catalog_key) ON DELETE RESTRICT ON UPDATE RESTRICT');
    $preSemanticDrift = scfm_migration_snapshot($pdo, $schema);
    $preSemanticText = implode('; ', $preSemanticDrift['mismatches']);
    scfmp_check('generic UNIQUE and FK make S0 drift before publications CREATE',
        $preSemanticDrift['recovery_state'] === 'DRIFT'
        && str_contains($preSemanticText, 'extra unique index uq_scripts_global_catalog_key is not allowed')
        && str_contains($preSemanticText, 'extra foreign key fk_scripts_catalog_gate is not allowed')
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec('ALTER TABLE scripts
        ADD COLUMN body_probe VARCHAR(64)
            GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(body, \'$.x\'))) STORED,
        ADD KEY idx_scripts_body_probe
            ((CAST(JSON_UNQUOTE(JSON_EXTRACT(body, \'$.x\')) AS CHAR(32))))');
    $preComputedDrift = scfm_migration_snapshot($pdo, $schema);
    $preComputedText = implode('; ', $preComputedDrift['mismatches']);
    scfmp_check('computed body objects make S0 drift before publications CREATE',
        $preComputedDrift['recovery_state'] === 'DRIFT'
        && str_contains($preComputedText, 'generated column body_probe is not allowed')
        && str_contains($preComputedText, 'functional index idx_scripts_body_probe is not allowed')
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec('ALTER TABLE scripts ADD COLUMN required_marker INT NOT NULL');
    $requiredColumnDrift = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('required additive column makes S0 drift before publications CREATE',
        $requiredColumnDrift['recovery_state'] === 'DRIFT'
        && str_contains(
            implode('; ', $requiredColumnDrift['mismatches']),
            'additive column required_marker requires an omitted value'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec("ALTER TABLE scripts
        ADD CONSTRAINT ck_scripts_key_prefix CHECK (
            LEFT(catalog_key, 1) <> 'c'
        )");
    $preExtraCheckDrift = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('generic catalog-prefix CHECK makes S0 drift before publications CREATE',
        $preExtraCheckDrift['recovery_state'] === 'DRIFT'
        && str_contains(
            implode('; ', $preExtraCheckDrift['mismatches']),
            'extra check constraint ck_scripts_key_prefix is not allowed'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec("CREATE TRIGGER trg_scripts_body_rewrite
        BEFORE INSERT ON scripts FOR EACH ROW
        SET NEW.body = CONCAT(NEW.body, ' rewrite')");
    $preTriggerDrift = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('generic scripts trigger makes S0 drift before publications CREATE',
        $preTriggerDrift['recovery_state'] === 'DRIFT'
        && str_contains(
            implode('; ', $preTriggerDrift['mismatches']),
            'scripts trigger trg_scripts_body_rewrite is not allowed'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    $pdo->exec('ALTER TABLE scripts
        DROP CHECK ck_scripts_catalog_provenance,
        ADD CONSTRAINT ck_scripts_catalog_provenance CHECK (
            catalog_key IS NULL OR catalog_key IS NOT NULL
        )');
    $preCheckDrift = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('pre-community catalog provenance CHECK drift refuses before publications CREATE',
        $preCheckDrift['recovery_state'] === 'DRIFT'
        && str_contains(
            implode('; ', $preCheckDrift['mismatches']),
            'scripts check constraint ck_scripts_catalog_provenance mismatch'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_PUBLICATIONS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    foreach (array_slice($communityStatements, 0, 3) as $statement) $pdo->exec($statement);
    $pdo->exec('ALTER TABLE script_community_publications ADD COLUMN rogue INT NULL');
    $malformed = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('malformed same-name S1 is drift and never resumes',
        $malformed['recovery_state'] === 'DRIFT'
        && $malformed['partial_create_ok'] === false
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
        && !scp_table_exists($pdo, $schema, MP_SCFM_WITHDRAWALS_TABLE)
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    scfm_apply_statements($pdo, $schema, $communityStatements);
    $pdo->exec("ALTER TABLE scripts
        ADD CONSTRAINT ck_scripts_key_prefix CHECK (
            LEFT(catalog_key, 1) <> 'c'
        )");
    $extraCommunityCheck = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('generic catalog-prefix scripts CHECK makes S3 drift and refuses rerun',
        $extraCommunityCheck['recovery_state'] === 'DRIFT'
        && str_contains(
            implode('; ', $extraCommunityCheck['mismatches']),
            'extra check constraint ck_scripts_key_prefix is not allowed'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    scfm_apply_statements($pdo, $schema, $communityStatements);
    $pdo->exec("CREATE TRIGGER trg_scripts_body_rewrite
        BEFORE INSERT ON scripts FOR EACH ROW
        SET NEW.body = CONCAT(NEW.body, ' rewrite')");
    $genericTriggerState = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('generic scripts trigger makes S3 drift and refuses rerun',
        $genericTriggerState['recovery_state'] === 'DRIFT'
        && str_contains(
            implode('; ', $genericTriggerState['mismatches']),
            'scripts trigger trg_scripts_body_rewrite is not allowed'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    scfm_apply_statements($pdo, $schema, $communityStatements);
    $pdo->exec('CREATE TABLE script_catalog_gate (
        catalog_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        PRIMARY KEY (catalog_key)
    ) ENGINE=InnoDB');
    $pdo->exec('ALTER TABLE scripts
        ADD UNIQUE KEY uq_scripts_global_catalog_key (catalog_key),
        ADD CONSTRAINT fk_scripts_catalog_gate FOREIGN KEY (catalog_key)
            REFERENCES script_catalog_gate(catalog_key) ON DELETE RESTRICT ON UPDATE RESTRICT');
    $finalSemanticDrift = scfm_migration_snapshot($pdo, $schema);
    $finalSemanticText = implode('; ', $finalSemanticDrift['mismatches']);
    scfmp_check('generic UNIQUE and FK make S3 drift and refuse rerun',
        $finalSemanticDrift['recovery_state'] === 'DRIFT'
        && str_contains($finalSemanticText, 'extra unique index uq_scripts_global_catalog_key is not allowed')
        && str_contains($finalSemanticText, 'extra foreign key fk_scripts_catalog_gate is not allowed')
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    scfm_apply_statements($pdo, $schema, $communityStatements);
    $pdo->exec('ALTER TABLE scripts
        ADD COLUMN body_probe VARCHAR(64)
            GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(body, \'$.x\'))) STORED,
        ADD KEY idx_scripts_body_probe
            ((CAST(JSON_UNQUOTE(JSON_EXTRACT(body, \'$.x\')) AS CHAR(32))))');
    $finalComputedDrift = scfm_migration_snapshot($pdo, $schema);
    $finalComputedText = implode('; ', $finalComputedDrift['mismatches']);
    scfmp_check('computed body objects make S3 drift and refuse rerun',
        $finalComputedDrift['recovery_state'] === 'DRIFT'
        && str_contains(
            $finalComputedText,
            'generated column body_probe is not allowed'
        )
        && str_contains(
            $finalComputedText,
            'functional index idx_scripts_body_probe is not allowed'
        )
        && scfmp_throws(
            static fn() => scfm_apply_statements($pdo, $schema, $communityStatements),
            'existing object drift'
        )
    );

    $pdo = scfmp_reset_fixture(
        $admin, $quotedSchema, $serverDsn, $schema, $user, $dbSecret, $options, $catalogStatements
    );
    scfm_apply_statements($pdo, $schema, $communityStatements);
    $key = 'community_' . str_repeat('c', 32);
    $revision = str_repeat('d', 64);
    $publish = $pdo->prepare('INSERT INTO script_community_publications (
        catalog_key,catalog_revision,publisher_tenant_id,source_script_id,source_script_version,
        name,description,language,platform,risk_level,review_required,body,published_by,published_at
    ) VALUES (?,?,1,101,1,\'Bounded evidence\',\'fixture\',\'powershell\',\'powershell\',
        \'medium\',1,\'Write-Output bounded\',11,\'2026-08-21 12:00:00\')');
    $publish->execute([$key, $revision]);
    $publicationId = (string)$pdo->lastInsertId();
    $copy = $pdo->prepare("INSERT INTO scripts (
        tenant_id,name,description,language,platform,risk_level,generated_by_ai,ai_review_status,
        review_required,catalog_key,catalog_revision,catalog_imported_at,
        community_publication_id,community_publisher_tenant_id,body,version,run_count,
        created_by,created_at,updated_at
    ) VALUES (2,'Imported copy','fixture','powershell','powershell','medium',0,'none',1,?,?,
        '2026-08-21 13:00:00',?,1,'Write-Output bounded',1,0,22,
        '2026-08-21 13:00:00','2026-08-21 13:00:00')");
    $copy->execute([$key, $revision, $publicationId]);
    $withdraw = $pdo->prepare('INSERT INTO script_community_withdrawals (
        publication_id,catalog_key,catalog_revision,publisher_tenant_id,reason,withdrawn_by,withdrawn_at
    ) VALUES (?,?,?,1,\'fixture withdrawal\',11,\'2026-08-21 14:00:00\')');
    $withdraw->execute([$publicationId, $key, $revision]);
    $populated = scfm_migration_snapshot($pdo, $schema);
    scfmp_check('real populated S3 exposes only three bounded surface-presence bits',
        $populated['recovery_state'] === 'S3'
        && $populated['row_count'] === 3
        && $populated['publication_row_count'] === 1
        && $populated['withdrawal_row_count'] === 1
        && $populated['community_script_row_count'] === 1
        && $populated['reserved_prefix_row_count'] === 1
    );
} catch (Throwable $e) {
    scfmp_check('protected migration DB test completed without unexpected exception', false,
        get_class($e) . ': ' . $e->getMessage());
} finally {
    if ($admin instanceof PDO) {
        if (is_string($limitedUserSpec)) {
            try { $admin->exec("DROP USER IF EXISTS $limitedUserSpec"); }
            catch (Throwable $e) { }
        }
        if (is_string($limitedRoleSpec)) {
            try { $admin->exec("DROP ROLE IF EXISTS $limitedRoleSpec"); }
            catch (Throwable $e) { }
        }
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); }
        catch (Throwable $e) { }
        if (is_string($quotedCaseVariant)) {
            try { $admin->exec("DROP DATABASE IF EXISTS $quotedCaseVariant"); }
            catch (Throwable $e) { }
        }
    }
}

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
