<?php
/** MySQL 8.0.46 proof for the protected, additive script-catalog provenance migration. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('MP_SCP_VERIFIER_LIBRARY_ONLY', true);
require_once __DIR__ . '/script_catalog_provenance_verifier_test.php';

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$pass = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');

if (
    $host === ''
    || $user === ''
    || $base === ''
    || $allowDrop !== 'YES'
    || preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base) !== 1
) {
    fwrite(STDERR, "script catalog provenance migration DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}

$schema = $base . '_catalog_provenance';
if (preg_match('/^[a-zA-Z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived test schema is unsafe\n");
    exit(2);
}

$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$fails = 0;

function catalog_provenance_check(string $name, bool $ok, ?string $detail = null): void
{
    global $passes, $fails;
    if ($ok) {
        $passes++;
        echo "ok $name\n";
        return;
    }

    $fails++;
    echo "FAIL $name" . ($detail === null ? '' : ': ' . $detail) . "\n";
}

function catalog_provenance_throws(callable $operation, ?string $message = null): bool
{
    try {
        $operation();
    } catch (Throwable $e) {
        return $message === null || $e->getMessage() === $message;
    }
    return false;
}

/** @param list<int> $allowedErrnos */
function catalog_provenance_expect_rejection(
    string $name,
    callable $operation,
    array $allowedErrnos,
    ?string $messageNeedle = null
): void {
    try {
        $operation();
        catalog_provenance_check($name, false, 'database accepted the invalid state');
    } catch (PDOException $e) {
        $errno = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        $messageMatches = $messageNeedle === null || str_contains($e->getMessage(), $messageNeedle);
        catalog_provenance_check(
            $name,
            in_array($errno, $allowedErrnos, true) && $messageMatches,
            'unexpected database error ' . $errno . ': ' . $e->getMessage()
        );
    }
}

/** @param array<string,mixed> $values */
function catalog_provenance_insert(PDO $pdo, array $values): void
{
    $row = array_merge([
        'tenant_id' => 1,
        'name' => 'Rejected provenance fixture',
        'catalog_key' => null,
        'catalog_revision' => null,
        'catalog_imported_at' => null,
    ], $values);
    $statement = $pdo->prepare(
        'INSERT INTO scripts (
            tenant_id, name, description, language, platform, body, risk_level,
            generated_by_ai, ai_review_status, review_required, version, run_count,
            created_by, created_at, updated_at, catalog_key, catalog_revision, catalog_imported_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([
        $row['tenant_id'],
        $row['name'],
        'migration behavior fixture',
        'powershell',
        'powershell',
        'Write-Output "catalog provenance"',
        'low',
        0,
        'none',
        0,
        1,
        0,
        11,
        '2026-08-21 12:00:00',
        '2026-08-21 12:00:00',
        $row['catalog_key'],
        $row['catalog_revision'],
        $row['catalog_imported_at'],
    ]);
}

try {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $admin = new PDO($serverDsn, $user, $pass, $options);
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");

    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $pass, $options);
    $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec("SET time_zone = '+00:00'");

    $pdo->exec('CREATE TABLE tenants (
        id INT UNSIGNED NOT NULL,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE users (
        id INT UNSIGNED NOT NULL,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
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

    $pdo->exec('INSERT INTO tenants(id) VALUES (1), (2)');
    $pdo->exec('INSERT INTO users(id) VALUES (11), (22)');
    $seed = $pdo->prepare(
        'INSERT INTO scripts (
            id, tenant_id, name, description, language, platform, risk_level,
            generated_by_ai, ai_review_status, review_required, body, version,
            run_count, created_by, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ([
        [101, null, 'Product diagnostic', 'global fixture', 'cmd', 'cmd', null, 0, 'none', 0, "echo product\r\nexit /b 0", 3, 8, null, '2026-07-03 01:02:03', '2026-08-01 02:03:04'],
        [102, 1, 'Repair print spooler', 'tenant one fixture', 'powershell', 'powershell', 'medium', 0, 'approved', 1, "Restart-Service -Name Spooler\n", 7, 12, 11, '2026-07-04 03:04:05', '2026-08-02 04:05:06'],
        [103, 2, 'Clear update cache', 'tenant two fixture', 'powershell', 'powershell', 'high', 1, 'pending', 1, "Write-Output 'tenant two — untouched'", 2, 0, 22, '2026-07-05 05:06:07', '2026-08-03 06:07:08'],
    ] as $row) {
        $seed->execute($row);
    }

    $legacyProjection = 'id, tenant_id, name, description, language, platform, risk_level,
        generated_by_ai, ai_review_status, review_required, body, version, run_count,
        created_by, created_at, updated_at';
    $beforeRows = $pdo->query("SELECT $legacyProjection FROM scripts ORDER BY id")->fetchAll();

    $migrationPath = scp_repo_root() . '/' . MP_SCP_MIGRATION_REPO_PATH;
    $migration = file_get_contents($migrationPath);
    if (!is_string($migration)) {
        throw new RuntimeException('could not read the script catalog provenance migration');
    }
    $payloadErrors = scp_payload_errors($migration);
    $statements = scp_split_statements(scp_exec_section($migration));
    catalog_provenance_check(
        'production payload contract accepts the pinned additive migration',
        $payloadErrors === [] && scp_payload_shape_ok($statements),
        implode('; ', $payloadErrors)
    );
    catalog_provenance_check(
        'production payload contract carries no data mutation or backfill',
        preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE)\b/i', implode("\n", $statements)) !== 1
    );

    $cleanAudit = scp_prerequisite_mismatches($pdo, $schema);
    catalog_provenance_check(
        'production prerequisite audit accepts the production-shaped scripts foundation',
        $cleanAudit === [],
        implode('; ', $cleanAudit)
    );

    $pdo->exec('ALTER TABLE scripts DROP FOREIGN KEY fk_scripts_tenant');
    $badAudit = scp_prerequisite_mismatches($pdo, $schema);
    $badState = scp_migration_snapshot($pdo, $schema);
    catalog_provenance_check(
        'production prerequisite audit refuses incompatible tenancy before the ALTER',
        in_array('scripts foreign key fk_scripts_tenant mismatch', $badAudit, true)
            && $badState['present_objects'] === []
            && catalog_provenance_throws(
                static fn() => scp_apply_statements($pdo, $schema, $statements),
                'incompatible prerequisite scripts foreign key fk_scripts_tenant mismatch'
            )
    );
    $pdo->exec('ALTER TABLE scripts ADD CONSTRAINT fk_scripts_tenant
        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT');
    catalog_provenance_check(
        'restored production prerequisite audit is exact',
        scp_prerequisite_mismatches($pdo, $schema) === []
    );

    $pre = scp_migration_snapshot($pdo, $schema);
    catalog_provenance_check(
        'fresh production-shaped state is absent, empty, and not a resumable prefix or drift',
        $pre['table_exists'] === true
            && $pre['schema_ok'] === false
            && $pre['row_count'] === 0
            && $pre['partial_create_ok'] === false
            && $pre['present_objects'] === []
            && $pre['drift'] === false,
        json_encode($pre, JSON_UNESCAPED_SLASHES)
    );

    $apply = scp_apply_statements($pdo, $schema, $statements);
    $afterRows = $pdo->query("SELECT $legacyProjection FROM scripts ORDER BY id")->fetchAll();
    $nullProvenanceCount = (int)$pdo->query(
        'SELECT COUNT(*) FROM scripts
         WHERE catalog_key IS NULL
           AND catalog_revision IS NULL
           AND catalog_imported_at IS NULL'
    )->fetchColumn();
    catalog_provenance_check(
        'protected apply preserves every legacy value and performs no provenance backfill',
        $apply['pre'] === $pre
            && $apply['post']['schema_ok'] === true
            && $apply['post']['row_count'] === 0
            && $afterRows === $beforeRows
            && count($afterRows) === 3
            && $nullProvenanceCount === 3,
        json_encode(['before' => $beforeRows, 'after' => $afterRows, 'post' => $apply['post']], JSON_UNESCAPED_SLASHES)
    );

    $exactMismatches = scp_signature_mismatches(scp_db_signature($pdo, $schema), $schema);
    catalog_provenance_check(
        'real MySQL metadata matches the production-owned exact schema signature',
        $exactMismatches === [],
        implode('; ', $exactMismatches)
    );

    $beforeRetry = scp_migration_snapshot($pdo, $schema);
    $retryRefused = catalog_provenance_throws(
        static fn() => scp_apply_statements($pdo, $schema, $statements),
        'existing final schema'
    );
    $afterRetry = scp_migration_snapshot($pdo, $schema);
    catalog_provenance_check(
        'exact-final recheck is idempotent and the protected applier never repeats the ALTER',
        $retryRefused && $beforeRetry === $afterRetry && $afterRetry['schema_ok'] === true
    );

    $other = new PDO($serverDsn . ';dbname=' . $schema, $user, $pass, $options);
    $lockHeld = scp_migration_lock($pdo);
    $concurrentRefused = $lockHeld && !scp_migration_lock($other);
    scp_migration_unlock($pdo);
    $availableAfterRelease = scp_migration_lock($other);
    scp_migration_unlock($other);
    catalog_provenance_check(
        'migration advisory lock refuses a concurrent connection and releases cleanly',
        $concurrentRefused && $availableAfterRelease
    );

    $revision = str_repeat('a', 64);
    $importedAt = '2026-08-21 13:14:15';
    foreach ([
        ['only catalog key', ['catalog_key' => 'repair_spooler']],
        ['only catalog revision', ['catalog_revision' => $revision]],
        ['only import timestamp', ['catalog_imported_at' => $importedAt]],
        ['catalog key and revision without timestamp', ['catalog_key' => 'repair_spooler', 'catalog_revision' => $revision]],
        ['catalog key and timestamp without revision', ['catalog_key' => 'repair_spooler', 'catalog_imported_at' => $importedAt]],
        ['catalog revision and timestamp without key', ['catalog_revision' => $revision, 'catalog_imported_at' => $importedAt]],
    ] as [$label, $partial]) {
        catalog_provenance_expect_rejection(
            'CHECK rejects partial provenance: ' . $label,
            static fn() => catalog_provenance_insert($pdo, $partial),
            [3819]
        );
    }

    catalog_provenance_expect_rejection(
        'CHECK rejects provenance on a global product row',
        static function () use ($pdo, $revision, $importedAt): void {
            $statement = $pdo->prepare(
                'UPDATE scripts
                    SET catalog_key = ?, catalog_revision = ?, catalog_imported_at = ?
                  WHERE id = 101 AND tenant_id IS NULL'
            );
            $statement->execute(['product_diagnostic', $revision, $importedAt]);
        },
        [3819]
    );

    foreach ([
        ['uppercase catalog key', 'Repair_spooler', $revision],
        ['too-short catalog key', 'ab', $revision],
        ['hyphenated catalog key', 'repair-spooler', $revision],
        ["catalog key with trailing newline", "repair_spooler\n", $revision],
        ['uppercase catalog revision', 'repair_spooler', str_repeat('A', 64)],
        ['non-hex catalog revision', 'repair_spooler', str_repeat('g', 64)],
        ['short catalog revision', 'repair_spooler', str_repeat('a', 63)],
    ] as [$label, $catalogKey, $catalogRevision]) {
        catalog_provenance_expect_rejection(
            'CHECK rejects invalid provenance shape: ' . $label,
            static fn() => catalog_provenance_insert($pdo, [
                'catalog_key' => $catalogKey,
                'catalog_revision' => $catalogRevision,
                'catalog_imported_at' => $importedAt,
            ]),
            [3819]
        );
    }

    catalog_provenance_expect_rejection(
        'column shape rejects a catalog key longer than 64 characters',
        static fn() => catalog_provenance_insert($pdo, [
            'catalog_key' => str_repeat('a', 65),
            'catalog_revision' => $revision,
            'catalog_imported_at' => $importedAt,
        ]),
        [1406]
    );
    catalog_provenance_expect_rejection(
        'column shape rejects a catalog revision longer than 64 characters',
        static fn() => catalog_provenance_insert($pdo, [
            'catalog_key' => 'repair_spooler',
            'catalog_revision' => str_repeat('a', 65),
            'catalog_imported_at' => $importedAt,
        ]),
        [1406]
    );

    catalog_provenance_insert($pdo, [
        'tenant_id' => 1,
        'name' => 'Tenant one imported repair',
        'catalog_key' => 'repair_spooler',
        'catalog_revision' => $revision,
        'catalog_imported_at' => $importedAt,
    ]);
    catalog_provenance_insert($pdo, [
        'tenant_id' => 2,
        'name' => 'Tenant two imported repair',
        'catalog_key' => 'repair_spooler',
        'catalog_revision' => $revision,
        'catalog_imported_at' => $importedAt,
    ]);
    catalog_provenance_check(
        'the same catalog key is allowed once in each tenant',
        (int)$pdo->query("SELECT COUNT(*) FROM scripts WHERE catalog_key = 'repair_spooler'")->fetchColumn() === 2
    );

    catalog_provenance_expect_rejection(
        'the unique index rejects a duplicate catalog key inside one tenant',
        static fn() => catalog_provenance_insert($pdo, [
            'tenant_id' => 1,
            'name' => 'Tenant one duplicate import',
            'catalog_key' => 'repair_spooler',
            'catalog_revision' => $revision,
            'catalog_imported_at' => $importedAt,
        ]),
        [1062],
        'uq_scripts_tenant_catalog_key'
    );

    catalog_provenance_insert($pdo, [
        'tenant_id' => 1,
        'name' => 'Maximum key shape',
        'catalog_key' => str_repeat('z', 64),
        'catalog_revision' => str_repeat('0', 64),
        'catalog_imported_at' => $importedAt,
    ]);
    catalog_provenance_check(
        'the exact 64-character key and lowercase-hex revision boundary is accepted',
        (int)$pdo->query("SELECT COUNT(*) FROM scripts WHERE name = 'Maximum key shape'")->fetchColumn() === 1
    );

    $globalProvenance = $pdo->query(
        'SELECT catalog_key, catalog_revision, catalog_imported_at FROM scripts WHERE id = 101'
    )->fetch();
    catalog_provenance_check(
        'rejected global update leaves the product row provenance-free',
        is_array($globalProvenance)
            && $globalProvenance['catalog_key'] === null
            && $globalProvenance['catalog_revision'] === null
            && $globalProvenance['catalog_imported_at'] === null
    );

    $populated = scp_migration_snapshot($pdo, $schema);
    $rowsBeforePopulatedRetry = (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn();
    catalog_provenance_check(
        'production snapshot counts only rows carrying any provenance and preserves exact schema',
        $populated['schema_ok'] === true
            && $populated['row_count'] === 3
            && $populated['drift'] === false
            && scp_signature_mismatches(scp_db_signature($pdo, $schema), $schema) === []
    );
    catalog_provenance_check(
        'populated exact-final state is recheck-only and a second ALTER is refused without changing rows',
        catalog_provenance_throws(
            static fn() => scp_apply_statements($pdo, $schema, $statements),
            'existing final schema'
        )
            && (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn() === $rowsBeforePopulatedRetry
    );

    $pdo->exec('ALTER TABLE scripts DROP CHECK ck_scripts_catalog_provenance,
        ADD CONSTRAINT ck_scripts_catalog_provenance CHECK (catalog_key IS NULL OR tenant_id IS NOT NULL)');
    $checkDrift = scp_migration_snapshot($pdo, $schema);
    $checkMismatches = scp_signature_mismatches(scp_db_signature($pdo, $schema), $schema);
    catalog_provenance_check(
        'real same-name weakened CHECK drift fails closed before any ALTER retry',
        $checkDrift['schema_ok'] === false
            && $checkDrift['drift'] === true
            && in_array('scripts check constraint ck_scripts_catalog_provenance mismatch', $checkMismatches, true)
            && catalog_provenance_throws(
                static fn() => scp_apply_statements($pdo, $schema, $statements),
                'existing object drift'
            )
    );

    $pdo->exec('ALTER TABLE scripts DROP CHECK ck_scripts_catalog_provenance,
        ADD CONSTRAINT ck_scripts_catalog_provenance CHECK (' . scp_expected_check_clause() . ')');
    catalog_provenance_check(
        'restoring the production-owned CHECK clause returns the schema to exact',
        scp_signature_mismatches(scp_db_signature($pdo, $schema), $schema) === []
    );

    $pdo->exec('ALTER TABLE scripts DROP INDEX uq_scripts_tenant_catalog_key');
    $indexDrift = scp_migration_snapshot($pdo, $schema);
    catalog_provenance_check(
        'real protected-index drift is non-resumable and the applier fails closed',
        $indexDrift['schema_ok'] === false
            && $indexDrift['partial_create_ok'] === false
            && $indexDrift['drift'] === true
            && catalog_provenance_throws(
                static fn() => scp_apply_statements($pdo, $schema, $statements),
                'existing object drift'
            )
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'script catalog provenance migration DB test error: ' . $e->getMessage() . "\n");
    $fails++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try {
            $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
        } catch (Throwable $e) {
            fwrite(STDERR, 'could not drop the throwaway script catalog provenance schema: ' . $e->getMessage() . "\n");
            $fails++;
        }
    }
}

echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails === 0 ? 0 : 1);
