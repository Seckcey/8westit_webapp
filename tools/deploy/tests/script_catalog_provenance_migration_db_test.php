<?php
/** MySQL 8.0.46 integration proof for the additive script-catalog provenance migration. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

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
    || !preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base)
) {
    fwrite(STDERR, "script catalog provenance migration DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}

$schema = $base . '_catalog_provenance';
if (!preg_match('/^[a-zA-Z0-9_]+$/', $schema) || strlen($schema) > 64) {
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

/** @return list<string> */
function catalog_provenance_migration_statements(string $sql): array
{
    $withoutComments = preg_replace('~/\*.*?\*/~s', '', str_replace(["\r\n", "\r"], "\n", $sql));
    if (!is_string($withoutComments)) {
        throw new RuntimeException('could not strip migration comments');
    }

    $statements = preg_split('/;\s*(?:\n|$)/', trim($withoutComments));
    if (!is_array($statements)) {
        throw new RuntimeException('could not split migration statements');
    }

    return array_values(array_filter(array_map('trim', $statements), static fn(string $sql): bool => $sql !== ''));
}

/** @param array<string,mixed> $values */
function catalog_provenance_insert(PDO $pdo, array $values): void
{
    $defaults = [
        'tenant_id' => 1,
        'name' => 'Rejected provenance fixture',
        'catalog_key' => null,
        'catalog_revision' => null,
        'catalog_imported_at' => null,
    ];
    $row = array_merge($defaults, $values);
    $statement = $pdo->prepare(
        'INSERT INTO scripts (
            tenant_id, name, description, language, platform, body, risk_level,
            generated_by_ai, ai_review_status, review_required, version, run_count,
            created_by, created_at, updated_at, catalog_key, catalog_revision, catalog_imported_at
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
        )'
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
    $admin = new PDO($serverDsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");

    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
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

    $migrationPath = __DIR__ . '/../../../portal/db/migrations/2026-08-21_script_catalog_provenance.sql';
    $migration = file_get_contents($migrationPath);
    if (!is_string($migration)) {
        throw new RuntimeException('could not read the script catalog provenance migration');
    }
    $statements = catalog_provenance_migration_statements($migration);
    $payload = implode(";\n", $statements);
    catalog_provenance_check(
        'migration is the exact additive three-statement shape',
        count($statements) === 3
            && preg_match('/^SET NAMES utf8mb4$/i', $statements[0]) === 1
            && preg_match("/^SET time_zone = '\\+00:00'$/i", $statements[1]) === 1
            && preg_match('/^ALTER TABLE scripts\b/i', $statements[2]) === 1
    );
    catalog_provenance_check(
        'migration contains no data mutation or backfill statement',
        preg_match('/\b(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE)\b/i', $payload) !== 1
    );
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    $afterRows = $pdo->query("SELECT $legacyProjection FROM scripts ORDER BY id")->fetchAll();
    $nullProvenanceCount = (int)$pdo->query(
        'SELECT COUNT(*) FROM scripts
         WHERE catalog_key IS NULL
           AND catalog_revision IS NULL
           AND catalog_imported_at IS NULL'
    )->fetchColumn();
    catalog_provenance_check(
        'migration preserves every legacy value and leaves all existing provenance NULL',
        $afterRows === $beforeRows && count($afterRows) === 3 && $nullProvenanceCount === 3,
        json_encode(['before' => $beforeRows, 'after' => $afterRows, 'null_count' => $nullProvenanceCount], JSON_UNESCAPED_SLASHES)
    );

    $columnStatement = $pdo->prepare(
        'SELECT COLUMN_NAME, ORDINAL_POSITION, COLUMN_DEFAULT, IS_NULLABLE, DATA_TYPE,
                COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME,
                DATETIME_PRECISION, EXTRA
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ?
            AND TABLE_NAME = ?
            AND COLUMN_NAME IN (?, ?, ?)
          ORDER BY ORDINAL_POSITION'
    );
    $columnStatement->execute([$schema, 'scripts', 'catalog_key', 'catalog_revision', 'catalog_imported_at']);
    $columns = $columnStatement->fetchAll();
    $columnMetadataMatches = count($columns) === 3
        && $columns[0]['COLUMN_NAME'] === 'catalog_key'
        && (int)$columns[0]['ORDINAL_POSITION'] === 11
        && $columns[0]['COLUMN_DEFAULT'] === null
        && $columns[0]['IS_NULLABLE'] === 'YES'
        && $columns[0]['DATA_TYPE'] === 'varchar'
        && $columns[0]['COLUMN_TYPE'] === 'varchar(64)'
        && (int)$columns[0]['CHARACTER_MAXIMUM_LENGTH'] === 64
        && $columns[0]['CHARACTER_SET_NAME'] === 'ascii'
        && $columns[0]['COLLATION_NAME'] === 'ascii_bin'
        && $columns[0]['DATETIME_PRECISION'] === null
        && $columns[0]['EXTRA'] === ''
        && $columns[1]['COLUMN_NAME'] === 'catalog_revision'
        && (int)$columns[1]['ORDINAL_POSITION'] === 12
        && $columns[1]['COLUMN_DEFAULT'] === null
        && $columns[1]['IS_NULLABLE'] === 'YES'
        && $columns[1]['DATA_TYPE'] === 'char'
        && $columns[1]['COLUMN_TYPE'] === 'char(64)'
        && (int)$columns[1]['CHARACTER_MAXIMUM_LENGTH'] === 64
        && $columns[1]['CHARACTER_SET_NAME'] === 'ascii'
        && $columns[1]['COLLATION_NAME'] === 'ascii_bin'
        && $columns[1]['DATETIME_PRECISION'] === null
        && $columns[1]['EXTRA'] === ''
        && $columns[2]['COLUMN_NAME'] === 'catalog_imported_at'
        && (int)$columns[2]['ORDINAL_POSITION'] === 13
        && $columns[2]['COLUMN_DEFAULT'] === null
        && $columns[2]['IS_NULLABLE'] === 'YES'
        && $columns[2]['DATA_TYPE'] === 'datetime'
        && $columns[2]['COLUMN_TYPE'] === 'datetime'
        && $columns[2]['CHARACTER_MAXIMUM_LENGTH'] === null
        && $columns[2]['CHARACTER_SET_NAME'] === null
        && $columns[2]['COLLATION_NAME'] === null
        && (int)$columns[2]['DATETIME_PRECISION'] === 0
        && $columns[2]['EXTRA'] === '';
    catalog_provenance_check(
        'information_schema pins the exact nullable ASCII/BIN provenance columns',
        $columnMetadataMatches,
        json_encode($columns, JSON_UNESCAPED_SLASHES)
    );

    $indexStatement = $pdo->prepare(
        'SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, COLLATION,
                SUB_PART, INDEX_TYPE, IS_VISIBLE, EXPRESSION
           FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = ?
            AND TABLE_NAME = ?
            AND INDEX_NAME = ?
          ORDER BY SEQ_IN_INDEX'
    );
    $indexStatement->execute([$schema, 'scripts', 'uq_scripts_tenant_catalog_key']);
    $indexRows = $indexStatement->fetchAll();
    $indexMatches = count($indexRows) === 2
        && $indexRows[0]['INDEX_NAME'] === 'uq_scripts_tenant_catalog_key'
        && (int)$indexRows[0]['NON_UNIQUE'] === 0
        && (int)$indexRows[0]['SEQ_IN_INDEX'] === 1
        && $indexRows[0]['COLUMN_NAME'] === 'tenant_id'
        && $indexRows[0]['COLLATION'] === 'A'
        && $indexRows[0]['SUB_PART'] === null
        && $indexRows[0]['INDEX_TYPE'] === 'BTREE'
        && $indexRows[0]['IS_VISIBLE'] === 'YES'
        && $indexRows[0]['EXPRESSION'] === null
        && $indexRows[1]['INDEX_NAME'] === 'uq_scripts_tenant_catalog_key'
        && (int)$indexRows[1]['NON_UNIQUE'] === 0
        && (int)$indexRows[1]['SEQ_IN_INDEX'] === 2
        && $indexRows[1]['COLUMN_NAME'] === 'catalog_key'
        && $indexRows[1]['COLLATION'] === 'A'
        && $indexRows[1]['SUB_PART'] === null
        && $indexRows[1]['INDEX_TYPE'] === 'BTREE'
        && $indexRows[1]['IS_VISIBLE'] === 'YES'
        && $indexRows[1]['EXPRESSION'] === null;
    catalog_provenance_check(
        'information_schema pins the exact unique tenant/catalog-key index',
        $indexMatches,
        json_encode($indexRows, JSON_UNESCAPED_SLASHES)
    );

    $checkStatement = $pdo->prepare(
        'SELECT tc.CONSTRAINT_NAME, tc.CONSTRAINT_TYPE, tc.ENFORCED, cc.CHECK_CLAUSE
           FROM information_schema.TABLE_CONSTRAINTS tc
           JOIN information_schema.CHECK_CONSTRAINTS cc
             ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA
            AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME
          WHERE tc.TABLE_SCHEMA = ?
            AND tc.TABLE_NAME = ?
            AND tc.CONSTRAINT_TYPE = ?'
    );
    $checkStatement->execute([$schema, 'scripts', 'CHECK']);
    $checks = $checkStatement->fetchAll();
    $clause = count($checks) === 1 ? (string)$checks[0]['CHECK_CLAUSE'] : '';
    // MySQL may expose string-literal quotes either directly or backslash-escaped
    // through INFORMATION_SCHEMA, so normalize presentation-only escaping here.
    $flatClause = strtolower((string)preg_replace('/[\s`()\\\\]+/', '', $clause));
    $orderedClauseTokens = [
        'casewhen',
        'catalog_keyisnull',
        'catalog_revisionisnull',
        'catalog_imported_atisnull',
        'then1when',
        'tenant_idisnotnull',
        'catalog_keyisnotnull',
        'catalog_revisionisnotnull',
        'catalog_imported_atisnotnull',
        'char_lengthcatalog_keybetween3and64',
        "notregexp_likecatalog_key,_utf8mb4'[^a-z0-9_]'",
        'char_lengthcatalog_revision=64',
        "notregexp_likecatalog_revision,_utf8mb4'[^0-9a-f]'",
        'then1else0end=1',
    ];
    $cursor = 0;
    $tokensInOrder = true;
    foreach ($orderedClauseTokens as $token) {
        $position = strpos($flatClause, $token, $cursor);
        if ($position === false) {
            $tokensInOrder = false;
            break;
        }
        $cursor = $position + strlen($token);
    }
    $checkMetadataMatches = count($checks) === 1
        && $checks[0]['CONSTRAINT_NAME'] === 'ck_scripts_catalog_provenance'
        && $checks[0]['CONSTRAINT_TYPE'] === 'CHECK'
        && $checks[0]['ENFORCED'] === 'YES'
        && $tokensInOrder;
    catalog_provenance_check(
        'information_schema pins one enforced CASE provenance CHECK',
        $checkMetadataMatches,
        json_encode($checks, JSON_UNESCAPED_SLASHES)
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
            static function () use ($pdo, $partial): void {
                catalog_provenance_insert($pdo, $partial);
            },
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
            static function () use ($pdo, $catalogKey, $catalogRevision, $importedAt): void {
                catalog_provenance_insert($pdo, [
                    'catalog_key' => $catalogKey,
                    'catalog_revision' => $catalogRevision,
                    'catalog_imported_at' => $importedAt,
                ]);
            },
            [3819]
        );
    }

    catalog_provenance_expect_rejection(
        'column shape rejects a catalog key longer than 64 characters',
        static function () use ($pdo, $revision, $importedAt): void {
            catalog_provenance_insert($pdo, [
                'catalog_key' => str_repeat('a', 65),
                'catalog_revision' => $revision,
                'catalog_imported_at' => $importedAt,
            ]);
        },
        [1406]
    );
    catalog_provenance_expect_rejection(
        'column shape rejects a catalog revision longer than 64 characters',
        static function () use ($pdo, $importedAt): void {
            catalog_provenance_insert($pdo, [
                'catalog_key' => 'repair_spooler',
                'catalog_revision' => str_repeat('a', 65),
                'catalog_imported_at' => $importedAt,
            ]);
        },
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
    $sharedKeyCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM scripts WHERE catalog_key = 'repair_spooler'"
    )->fetchColumn();
    catalog_provenance_check(
        'the same catalog key is allowed once in each tenant',
        $sharedKeyCount === 2
    );

    catalog_provenance_expect_rejection(
        'the unique index rejects a duplicate catalog key inside one tenant',
        static function () use ($pdo, $revision, $importedAt): void {
            catalog_provenance_insert($pdo, [
                'tenant_id' => 1,
                'name' => 'Tenant one duplicate import',
                'catalog_key' => 'repair_spooler',
                'catalog_revision' => $revision,
                'catalog_imported_at' => $importedAt,
            ]);
        },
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
