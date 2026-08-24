<?php
/** Real-MySQL proof for the dark, additive script-community schema foundation. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$password = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');

if (
    $host === ''
    || $user === ''
    || $base === ''
    || $allowDrop !== 'YES'
    || preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/iD', $base) !== 1
) {
    fwrite(STDERR, "script community foundation DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}

$schema = $base . '_community_foundation';
if (preg_match('/^[a-zA-Z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived test schema is unsafe\n");
    exit(2);
}

$quotedSchema = chr(96) . $schema . chr(96);
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$fails = 0;
$admin = null;

function scf_check(string $name, bool $ok, ?string $detail = null): void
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
function scf_expect_rejection(
    string $name,
    callable $operation,
    array $allowedErrnos,
    ?string $messageNeedle = null
): void {
    try {
        $operation();
        scf_check($name, false, 'database accepted the invalid state');
    } catch (PDOException $e) {
        $errno = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        $messageOk = $messageNeedle === null || str_contains($e->getMessage(), $messageNeedle);
        scf_check(
            $name,
            in_array($errno, $allowedErrnos, true) && $messageOk,
            'unexpected database error ' . $errno . ': ' . $e->getMessage()
        );
    } catch (Throwable $e) {
        scf_check($name, false, get_class($e) . ': ' . $e->getMessage());
    }
}

/** @return list<string> */
function scf_sql_statements(string $sql): array
{
    $withoutComments = preg_replace('/\/\*.*?\*\//s', '', $sql);
    if (!is_string($withoutComments)) {
        throw new RuntimeException('could not strip migration comments');
    }
    $statements = [];
    foreach (explode(';', $withoutComments) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate !== '') {
            $statements[] = $candidate;
        }
    }
    return $statements;
}

/**
 * @return array<string,array{
 *   type:string,nullable:string,default:mixed,charset:?string,collation:?string,extra:string
 * }>
 */
function scf_columns(PDO $pdo, string $schema, string $table): array
{
    $statement = $pdo->prepare(
        'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT,
                CHARACTER_SET_NAME, COLLATION_NAME, EXTRA
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
          ORDER BY ORDINAL_POSITION'
    );
    $statement->execute([$schema, $table]);
    $result = [];
    foreach ($statement->fetchAll() as $row) {
        $result[(string)$row['COLUMN_NAME']] = [
            'type' => strtolower((string)$row['COLUMN_TYPE']),
            'nullable' => (string)$row['IS_NULLABLE'],
            'default' => $row['COLUMN_DEFAULT'],
            'charset' => $row['CHARACTER_SET_NAME'] === null ? null : strtolower((string)$row['CHARACTER_SET_NAME']),
            'collation' => $row['COLLATION_NAME'] === null ? null : strtolower((string)$row['COLLATION_NAME']),
            'extra' => strtolower((string)$row['EXTRA']),
        ];
    }
    return $result;
}

/** @return array<string,array{unique:bool,columns:list<string>}> */
function scf_indexes(PDO $pdo, string $schema, string $table): array
{
    $statement = $pdo->prepare(
        'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME
           FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
          ORDER BY INDEX_NAME, SEQ_IN_INDEX'
    );
    $statement->execute([$schema, $table]);
    $result = [];
    foreach ($statement->fetchAll() as $row) {
        $name = (string)$row['INDEX_NAME'];
        if (!isset($result[$name])) {
            $result[$name] = ['unique' => (int)$row['NON_UNIQUE'] === 0, 'columns' => []];
        }
        $result[$name]['columns'][] = (string)$row['COLUMN_NAME'];
    }
    return $result;
}

/**
 * @return array<string,array{
 *   columns:list<string>,referenced_table:string,referenced_columns:list<string>,
 *   update_rule:string,delete_rule:string
 * }>
 */
function scf_foreign_keys(PDO $pdo, string $schema, string $table): array
{
    $statement = $pdo->prepare(
        'SELECT k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME,
                k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
           FROM information_schema.KEY_COLUMN_USAGE k
           JOIN information_schema.REFERENTIAL_CONSTRAINTS r
             ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
            AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            AND r.TABLE_NAME = k.TABLE_NAME
          WHERE k.TABLE_SCHEMA = ? AND k.TABLE_NAME = ?
            AND k.REFERENCED_TABLE_NAME IS NOT NULL
          ORDER BY k.CONSTRAINT_NAME, k.ORDINAL_POSITION'
    );
    $statement->execute([$schema, $table]);
    $result = [];
    foreach ($statement->fetchAll() as $row) {
        $name = (string)$row['CONSTRAINT_NAME'];
        if (!isset($result[$name])) {
            $result[$name] = [
                'columns' => [],
                'referenced_table' => (string)$row['REFERENCED_TABLE_NAME'],
                'referenced_columns' => [],
                'update_rule' => (string)$row['UPDATE_RULE'],
                'delete_rule' => (string)$row['DELETE_RULE'],
            ];
        }
        $result[$name]['columns'][] = (string)$row['COLUMN_NAME'];
        $result[$name]['referenced_columns'][] = (string)$row['REFERENCED_COLUMN_NAME'];
    }
    return $result;
}

/** @return array<string,string> */
function scf_checks(PDO $pdo, string $schema, string $table): array
{
    $statement = $pdo->prepare(
        'SELECT tc.CONSTRAINT_NAME, tc.ENFORCED
           FROM information_schema.TABLE_CONSTRAINTS tc
          WHERE tc.CONSTRAINT_SCHEMA = ? AND tc.TABLE_NAME = ?
            AND tc.CONSTRAINT_TYPE = \'CHECK\'
          ORDER BY tc.CONSTRAINT_NAME'
    );
    $statement->execute([$schema, $table]);
    $result = [];
    foreach ($statement->fetchAll() as $row) {
        $result[(string)$row['CONSTRAINT_NAME']] = (string)$row['ENFORCED'];
    }
    return $result;
}

/** @param array<string,mixed> $overrides */
function scf_insert_publication(PDO $pdo, array $overrides = []): int
{
    $row = array_merge([
        'catalog_key' => 'community_2eae4a2c9c69bc46e848d0de4d803948',
        'catalog_revision' => 'd94caee87e748e3d43f9b3af480830d79dd2be7fd9af264ef4e23302e3111401',
        'publisher_tenant_id' => 1,
        'source_script_id' => 101,
        'source_script_version' => 7,
        'name' => 'Publisher repair',
        'description' => 'Source before publication',
        'language' => 'powershell',
        'platform' => 'powershell',
        'risk_level' => 'medium',
        'review_required' => 1,
        'body' => "Write-Output 'published snapshot'\n",
        'published_by' => 11,
        'published_at' => '2026-08-21 12:30:00',
    ], $overrides);
    $statement = $pdo->prepare(
        'INSERT INTO script_community_publications (
            catalog_key, catalog_revision, publisher_tenant_id, source_script_id,
            source_script_version, name, description, language, platform, risk_level,
            review_required, body, published_by, published_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([
        $row['catalog_key'], $row['catalog_revision'], $row['publisher_tenant_id'],
        $row['source_script_id'], $row['source_script_version'], $row['name'],
        $row['description'], $row['language'], $row['platform'], $row['risk_level'],
        $row['review_required'], $row['body'], $row['published_by'], $row['published_at'],
    ]);
    return (int)$pdo->lastInsertId();
}

/** @param array<string,mixed> $overrides */
function scf_insert_script(PDO $pdo, array $overrides = []): int
{
    $row = array_merge([
        'tenant_id' => 2,
        'name' => 'Community copy fixture',
        'catalog_key' => null,
        'catalog_revision' => null,
        'catalog_imported_at' => null,
        'community_publication_id' => null,
        'community_publisher_tenant_id' => null,
    ], $overrides);
    $statement = $pdo->prepare(
        'INSERT INTO scripts (
            tenant_id, name, description, language, platform, risk_level,
            generated_by_ai, ai_review_status, review_required, body, version,
            run_count, created_by, created_at, updated_at, catalog_key,
            catalog_revision, catalog_imported_at, community_publication_id,
            community_publisher_tenant_id
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([
        $row['tenant_id'], $row['name'], 'Tenant-local copy fixture', 'powershell',
        'powershell', 'medium', 0, 'none', 1, "Write-Output 'published snapshot'\n",
        1, 0, 22, '2026-08-21 13:00:00', '2026-08-21 13:00:00',
        $row['catalog_key'], $row['catalog_revision'], $row['catalog_imported_at'],
        $row['community_publication_id'], $row['community_publisher_tenant_id'],
    ]);
    return (int)$pdo->lastInsertId();
}

try {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $admin = new PDO($serverDsn, $user, $password, $options);
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");

    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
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
        catalog_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
        catalog_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
        catalog_imported_at DATETIME NULL DEFAULT NULL,
        body MEDIUMTEXT NOT NULL,
        version INT UNSIGNED NOT NULL DEFAULT 1,
        run_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_scripts_tenant_name (tenant_id, name),
        UNIQUE KEY uq_scripts_tenant_catalog_key (tenant_id, catalog_key),
        CONSTRAINT ck_scripts_catalog_provenance CHECK (
          CASE
            WHEN catalog_key IS NULL
             AND catalog_revision IS NULL
             AND catalog_imported_at IS NULL
              THEN 1
            WHEN tenant_id IS NOT NULL
             AND catalog_key IS NOT NULL
             AND catalog_revision IS NOT NULL
             AND catalog_imported_at IS NOT NULL
             AND CHAR_LENGTH(catalog_key) BETWEEN 3 AND 64
             AND catalog_key NOT REGEXP '[^a-z0-9_]'
             AND CHAR_LENGTH(catalog_revision) = 64
             AND catalog_revision NOT REGEXP '[^0-9a-f]'
              THEN 1
            ELSE 0
          END = 1
        ),
        CONSTRAINT fk_scripts_user FOREIGN KEY (created_by)
          REFERENCES users(id) ON DELETE SET NULL ON UPDATE RESTRICT,
        CONSTRAINT fk_scripts_tenant FOREIGN KEY (tenant_id)
          REFERENCES tenants(id) ON DELETE RESTRICT ON UPDATE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    $pdo->exec('INSERT INTO tenants(id) VALUES (1), (2), (3)');
    $pdo->exec('INSERT INTO users(id) VALUES (11), (22)');
    $seed = $pdo->prepare(
        'INSERT INTO scripts (
            id, tenant_id, name, description, language, platform, risk_level,
            generated_by_ai, ai_review_status, review_required, catalog_key,
            catalog_revision, catalog_imported_at, body, version, run_count,
            created_by, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ([
        [101, 1, 'Publisher repair', 'Source before publication', 'powershell', 'powershell', 'medium',
            0, 'none', 1, null, null, null, "Write-Output 'published snapshot'\n", 7, 3, 11,
            '2026-08-20 01:02:03', '2026-08-21 02:03:04'],
        [102, 2, 'Built-in copy', 'Existing provenance', 'powershell', 'powershell', 'low',
            0, 'none', 0, 'repair_spooler', str_repeat('1', 64), '2026-08-21 03:04:05',
            "Write-Output 'built in'\n", 2, 1, 22, '2026-08-20 03:04:05', '2026-08-21 04:05:06'],
        [103, null, 'Product script', 'Global legacy row', 'cmd', 'cmd', null,
            0, 'none', 0, null, null, null, "echo product\r\n", 4, 9, null,
            '2026-08-20 05:06:07', '2026-08-21 06:07:08'],
    ] as $row) {
        $seed->execute($row);
    }

    $legacyProjection = 'id, tenant_id, name, description, language, platform, risk_level,
        generated_by_ai, ai_review_status, review_required, catalog_key, catalog_revision,
        catalog_imported_at, body, version, run_count, created_by, created_at, updated_at';
    $beforeRows = $pdo->query("SELECT $legacyProjection FROM scripts ORDER BY id")->fetchAll();

    $migrationPath = dirname(__DIR__, 3)
        . '/portal/db/migrations/2026-08-21_script_community_foundation.sql';
    $sql = file_get_contents($migrationPath);
    if (!is_string($sql)) {
        throw new RuntimeException('could not read the script community foundation migration');
    }
    $statements = scf_sql_statements($sql);
    $verbs = array_map(
        static fn(string $statement): string => strtoupper((string)strtok(ltrim($statement), " \r\n\t")),
        $statements
    );
    scf_check(
        'migration is the exact dark schema shape with no data-DML statement',
        $verbs === ['SET', 'SET', 'CREATE', 'CREATE', 'ALTER'],
        json_encode($verbs, JSON_UNESCAPED_SLASHES)
    );
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    $afterRows = $pdo->query("SELECT $legacyProjection FROM scripts ORDER BY id")->fetchAll();
    $nullCommunityCount = (int)$pdo->query(
        'SELECT COUNT(*) FROM scripts
          WHERE community_publication_id IS NULL
            AND community_publisher_tenant_id IS NULL'
    )->fetchColumn();
    scf_check(
        'migration preserves every existing script value and performs no backfill',
        $afterRows === $beforeRows && count($afterRows) === 3 && $nullCommunityCount === 3
    );
    scf_check(
        'both dark community tables start empty',
        (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM script_community_withdrawals')->fetchColumn() === 0
    );

    $publicationColumns = scf_columns($pdo, $schema, 'script_community_publications');
    $withdrawalColumns = scf_columns($pdo, $schema, 'script_community_withdrawals');
    $scriptColumns = scf_columns($pdo, $schema, 'scripts');
    scf_check(
        'publication snapshot has the exact ordered immutable field set',
        array_keys($publicationColumns) === [
            'id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id',
            'source_script_id', 'source_script_version', 'name', 'description',
            'language', 'platform', 'risk_level', 'review_required', 'body',
            'published_by', 'published_at',
        ]
        && $publicationColumns['id']['type'] === 'bigint unsigned'
        && $publicationColumns['id']['extra'] === 'auto_increment'
        && $publicationColumns['catalog_key']['type'] === 'varchar(64)'
        && $publicationColumns['catalog_key']['collation'] === 'ascii_bin'
        && $publicationColumns['catalog_revision']['type'] === 'char(64)'
        && $publicationColumns['catalog_revision']['collation'] === 'ascii_bin'
        && $publicationColumns['language']['type'] === "enum('powershell','cmd')"
        && $publicationColumns['risk_level']['type'] === "enum('low','medium','high')"
        && $publicationColumns['body']['type'] === 'mediumtext'
        && !isset($publicationColumns['updated_at'])
    );
    scf_check(
        'withdrawal has one immutable identity plus reason actor and time',
        array_keys($withdrawalColumns) === [
            'publication_id', 'catalog_key', 'catalog_revision',
            'publisher_tenant_id', 'reason', 'withdrawn_by', 'withdrawn_at',
        ]
        && $withdrawalColumns['publication_id']['type'] === 'bigint unsigned'
        && $withdrawalColumns['catalog_key']['collation'] === 'ascii_bin'
        && $withdrawalColumns['catalog_revision']['collation'] === 'ascii_bin'
        && !isset($withdrawalColumns['updated_at'])
    );
    scf_check(
        'scripts receives exactly the two nullable non-backfilled community references',
        $scriptColumns['community_publication_id']['type'] === 'bigint unsigned'
        && $scriptColumns['community_publication_id']['nullable'] === 'YES'
        && $scriptColumns['community_publication_id']['default'] === null
        && $scriptColumns['community_publisher_tenant_id']['type'] === 'int unsigned'
        && $scriptColumns['community_publisher_tenant_id']['nullable'] === 'YES'
        && $scriptColumns['community_publisher_tenant_id']['default'] === null
    );

    $publicationIndexes = scf_indexes($pdo, $schema, 'script_community_publications');
    $withdrawalIndexes = scf_indexes($pdo, $schema, 'script_community_withdrawals');
    $scriptIndexes = scf_indexes($pdo, $schema, 'scripts');
    scf_check(
        'publication uniqueness fixes source-version key-revision and exact identity',
        count($publicationIndexes) === 4
        && $publicationIndexes['PRIMARY'] === ['unique' => true, 'columns' => ['id']]
        && $publicationIndexes['uq_scriptcommunitypub_source_version'] === [
            'unique' => true,
            'columns' => ['publisher_tenant_id', 'source_script_id', 'source_script_version'],
        ]
        && $publicationIndexes['uq_scriptcommunitypub_key_revision'] === [
            'unique' => true,
            'columns' => ['catalog_key', 'catalog_revision'],
        ]
        && $publicationIndexes['uq_scriptcommunitypub_identity'] === [
            'unique' => true,
            'columns' => ['id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
        ]
    );
    scf_check(
        'withdrawal and tenant-copy composite foreign keys have explicit supporting indexes',
        $withdrawalIndexes['idx_scriptcommunitywithdrawal_publication']['columns'] === [
            'publication_id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id',
        ]
        && $scriptIndexes['idx_scripts_community_publication']['columns'] === [
            'community_publication_id', 'catalog_key', 'catalog_revision',
            'community_publisher_tenant_id',
        ]
        && $scriptIndexes['idx_scripts_community_publisher_tenant']['columns']
            === ['community_publisher_tenant_id']
    );

    $publicationFks = scf_foreign_keys($pdo, $schema, 'script_community_publications');
    $withdrawalFks = scf_foreign_keys($pdo, $schema, 'script_community_withdrawals');
    $scriptFks = scf_foreign_keys($pdo, $schema, 'scripts');
    scf_check(
        'publisher tenancy is retained by explicit RESTRICT foreign keys',
        $publicationFks['fk_scriptcommunitypub_publisher'] === [
            'columns' => ['publisher_tenant_id'],
            'referenced_table' => 'tenants',
            'referenced_columns' => ['id'],
            'update_rule' => 'RESTRICT',
            'delete_rule' => 'RESTRICT',
        ]
        && $scriptFks['fk_scripts_community_publisher_tenant'] === [
            'columns' => ['community_publisher_tenant_id'],
            'referenced_table' => 'tenants',
            'referenced_columns' => ['id'],
            'update_rule' => 'RESTRICT',
            'delete_rule' => 'RESTRICT',
        ]
    );
    $exactPublicationFk = [
        'columns' => [
            'community_publication_id', 'catalog_key', 'catalog_revision',
            'community_publisher_tenant_id',
        ],
        'referenced_table' => 'script_community_publications',
        'referenced_columns' => ['id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
        'update_rule' => 'RESTRICT',
        'delete_rule' => 'RESTRICT',
    ];
    $exactWithdrawalFk = [
        'columns' => ['publication_id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
        'referenced_table' => 'script_community_publications',
        'referenced_columns' => ['id', 'catalog_key', 'catalog_revision', 'publisher_tenant_id'],
        'update_rule' => 'RESTRICT',
        'delete_rule' => 'RESTRICT',
    ];
    scf_check(
        'copies and withdrawals bind the complete immutable publication identity',
        $scriptFks['fk_scripts_community_publication'] === $exactPublicationFk
        && $withdrawalFks['fk_scriptcommunitywithdrawal_publication'] === $exactWithdrawalFk
    );
    scf_check(
        'historical source and actor scalars deliberately carry no live foreign keys',
        count($publicationFks) === 1 && count($withdrawalFks) === 1
    );
    scf_check(
        'all publication withdrawal and scripts provenance checks are enforced',
        scf_checks($pdo, $schema, 'script_community_publications') === [
            'ck_scriptcommunitypub_catalog_key' => 'YES',
            'ck_scriptcommunitypub_catalog_revision' => 'YES',
            'ck_scriptcommunitypub_snapshot' => 'YES',
            'ck_scriptcommunitypub_source' => 'YES',
        ]
        && scf_checks($pdo, $schema, 'script_community_withdrawals') === [
            'ck_scriptcommunitywithdrawal_evidence' => 'YES',
        ]
        && (scf_checks($pdo, $schema, 'scripts')['ck_scripts_catalog_provenance'] ?? null) === 'YES'
    );

    foreach ([
        ['uppercase catalog key', ['catalog_key' => 'community_' . str_repeat('A', 32)]],
        ['short catalog key', ['catalog_key' => 'community_' . str_repeat('a', 31)]],
        ['catalog key with trailing newline', [
            'catalog_key' => 'community_' . str_repeat('a', 31) . "\n",
        ]],
        ['uppercase revision', ['catalog_revision' => str_repeat('B', 64)]],
        ['short revision', ['catalog_revision' => str_repeat('b', 63)]],
        ['zero source id', ['source_script_id' => 0]],
        ['zero source version', ['source_script_version' => 0]],
        ['blank snapshot name', ['name' => '']],
        ['blank snapshot body', ['body' => '']],
        ['platform differs from runnable language', ['platform' => 'cmd']],
        ['body exceeds the 262144-byte publication cap', ['body' => str_repeat('x', 262145)]],
        ['low risk marked review-required', ['risk_level' => 'low', 'review_required' => 1]],
        ['high risk missing review requirement', ['risk_level' => 'high', 'review_required' => 0]],
        ['non-boolean review flag', ['review_required' => 2]],
    ] as [$label, $overrides]) {
        scf_expect_rejection(
            'publication CHECK rejects malformed snapshot: ' . $label,
            static fn() => scf_insert_publication($pdo, $overrides),
            [3819]
        );
    }
    scf_expect_rejection(
        'publication FK rejects an unknown publisher tenant',
        static fn() => scf_insert_publication($pdo, [
            'publisher_tenant_id' => 99,
            'source_script_id' => 901,
        ]),
        [1452],
        'fk_scriptcommunitypub_publisher'
    );

    $publicationId = scf_insert_publication($pdo);
    scf_check(
        'a valid immutable publication snapshot is accepted',
        $publicationId > 0
        && (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications')->fetchColumn() === 1
    );
    scf_expect_rejection(
        'source tenant script version can be published only once',
        static fn() => scf_insert_publication($pdo, [
            'catalog_key' => 'community_' . str_repeat('c', 32),
            'catalog_revision' => str_repeat('d', 64),
        ]),
        [1062],
        'uq_scriptcommunitypub_source_version'
    );
    scf_expect_rejection(
        'catalog key and revision identify only one publication',
        static fn() => scf_insert_publication($pdo, [
            'source_script_version' => 8,
        ]),
        [1062],
        'uq_scriptcommunitypub_key_revision'
    );

    $communityKey = 'community_2eae4a2c9c69bc46e848d0de4d803948';
    $communityRevision = 'd94caee87e748e3d43f9b3af480830d79dd2be7fd9af264ef4e23302e3111401';
    $importedAt = '2026-08-21 13:00:00';
    foreach ([
        ['publication id without provenance tuple', [
            'community_publication_id' => $publicationId,
        ]],
        ['community namespace without community references', [
            'catalog_key' => $communityKey,
            'catalog_revision' => $communityRevision,
            'catalog_imported_at' => $importedAt,
        ]],
        ['built-in key mixed with community references', [
            'catalog_key' => 'repair_mixed',
            'catalog_revision' => $communityRevision,
            'catalog_imported_at' => $importedAt,
            'community_publication_id' => $publicationId,
            'community_publisher_tenant_id' => 1,
        ]],
        ['community tuple missing publisher', [
            'catalog_key' => $communityKey,
            'catalog_revision' => $communityRevision,
            'catalog_imported_at' => $importedAt,
            'community_publication_id' => $publicationId,
        ]],
        ['global product row with community tuple', [
            'tenant_id' => null,
            'catalog_key' => $communityKey,
            'catalog_revision' => $communityRevision,
            'catalog_imported_at' => $importedAt,
            'community_publication_id' => $publicationId,
            'community_publisher_tenant_id' => 1,
        ]],
        ['same-tenant forged community import', [
            'tenant_id' => 1,
            'catalog_key' => $communityKey,
            'catalog_revision' => $communityRevision,
            'catalog_imported_at' => $importedAt,
            'community_publication_id' => $publicationId,
            'community_publisher_tenant_id' => 1,
        ]],
    ] as [$label, $overrides]) {
        scf_expect_rejection(
            'scripts CHECK rejects mixed provenance: ' . $label,
            static fn() => scf_insert_script($pdo, $overrides),
            [3819]
        );
    }
    scf_expect_rejection(
        'exact publication FK rejects a mismatched catalog revision',
        static fn() => scf_insert_script($pdo, [
            'catalog_key' => $communityKey,
            'catalog_revision' => str_repeat('c', 64),
            'catalog_imported_at' => $importedAt,
            'community_publication_id' => $publicationId,
            'community_publisher_tenant_id' => 1,
        ]),
        [1452],
        'fk_scripts_community_publication'
    );
    scf_expect_rejection(
        'exact publication FK rejects a mismatched publisher tenant',
        static fn() => scf_insert_script($pdo, [
            'catalog_key' => $communityKey,
            'catalog_revision' => $communityRevision,
            'catalog_imported_at' => $importedAt,
            'community_publication_id' => $publicationId,
            'community_publisher_tenant_id' => 3,
        ]),
        [1452],
        'fk_scripts_community_publication'
    );

    $copyId = scf_insert_script($pdo, [
        'name' => 'Tenant two imported community repair',
        'catalog_key' => $communityKey,
        'catalog_revision' => $communityRevision,
        'catalog_imported_at' => $importedAt,
        'community_publication_id' => $publicationId,
        'community_publisher_tenant_id' => 1,
    ]);
    scf_check(
        'a different tenant may retain its own exact local community copy',
        $copyId > 0
        && (int)$pdo->query(
            "SELECT COUNT(*) FROM scripts
              WHERE id = $copyId AND tenant_id = 2 AND community_publisher_tenant_id = 1"
        )->fetchColumn() === 1
    );
    $builtInId = scf_insert_script($pdo, [
        'tenant_id' => 1,
        'name' => 'Additional built-in copy',
        'catalog_key' => 'repair_print_queue',
        'catalog_revision' => str_repeat('e', 64),
        'catalog_imported_at' => $importedAt,
    ]);
    scf_check('reserved-prefix split preserves valid built-in provenance', $builtInId > 0);

    $publicationBeforeSourceChange = $pdo->query(
        "SELECT * FROM script_community_publications WHERE id = $publicationId"
    )->fetch();
    $pdo->exec(
        "UPDATE scripts
            SET name = 'Publisher source changed',
                description = 'Changed after publication',
                body = 'Write-Output changed',
                version = version + 1
          WHERE id = 101 AND tenant_id = 1"
    );
    $publicationAfterSourceChange = $pdo->query(
        "SELECT * FROM script_community_publications WHERE id = $publicationId"
    )->fetch();
    $deletedSourceRows = $pdo->exec('DELETE FROM scripts WHERE id = 101 AND tenant_id = 1');
    $publicationAfterSourceDelete = $pdo->query(
        "SELECT * FROM script_community_publications WHERE id = $publicationId"
    )->fetch();
    scf_check(
        'publication snapshot is frozen across source mutation and deletion',
        is_array($publicationBeforeSourceChange)
        && $publicationAfterSourceChange === $publicationBeforeSourceChange
        && $publicationAfterSourceDelete === $publicationBeforeSourceChange
        && $deletedSourceRows === 1
    );

    $copyBeforeWithdrawal = $pdo->query(
        "SELECT * FROM scripts WHERE id = $copyId AND tenant_id = 2"
    )->fetch();
    scf_expect_rejection(
        'withdrawal exact FK rejects a mismatched publication revision',
        static function () use ($pdo, $publicationId, $communityKey): void {
            $statement = $pdo->prepare(
                'INSERT INTO script_community_withdrawals (
                    publication_id, catalog_key, catalog_revision, publisher_tenant_id,
                    reason, withdrawn_by, withdrawn_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $publicationId, $communityKey, str_repeat('f', 64), 1,
                'mismatched withdrawal', 11, '2026-08-21 14:00:00',
            ]);
        },
        [1452],
        'fk_scriptcommunitywithdrawal_publication'
    );
    scf_expect_rejection(
        'withdrawal CHECK rejects blank evidence',
        static function () use ($pdo, $publicationId, $communityKey, $communityRevision): void {
            $statement = $pdo->prepare(
                'INSERT INTO script_community_withdrawals (
                    publication_id, catalog_key, catalog_revision, publisher_tenant_id,
                    reason, withdrawn_by, withdrawn_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $publicationId, $communityKey, $communityRevision, 1,
                '   ', 11, '2026-08-21 14:00:00',
            ]);
        },
        [3819]
    );
    $withdraw = $pdo->prepare(
        'INSERT INTO script_community_withdrawals (
            publication_id, catalog_key, catalog_revision, publisher_tenant_id,
            reason, withdrawn_by, withdrawn_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $withdraw->execute([
        $publicationId, $communityKey, $communityRevision, 1,
        'Publisher withdrew this revision', 11, '2026-08-21 14:00:00',
    ]);
    $copyAfterWithdrawal = $pdo->query(
        "SELECT * FROM scripts WHERE id = $copyId AND tenant_id = 2"
    )->fetch();
    scf_check(
        'withdrawal evidence does not mutate or delete an existing tenant copy',
        $copyAfterWithdrawal === $copyBeforeWithdrawal
        && (int)$pdo->query(
            "SELECT COUNT(*) FROM script_community_withdrawals
              WHERE publication_id = $publicationId"
        )->fetchColumn() === 1
    );
    scf_expect_rejection(
        'one-row-per-publication key rejects a second withdrawal',
        static function () use (
            $withdraw,
            $publicationId,
            $communityKey,
            $communityRevision
        ): void {
            $withdraw->execute([
                $publicationId, $communityKey, $communityRevision, 1,
                'duplicate withdrawal', 11, '2026-08-21 14:01:00',
            ]);
        },
        [1062],
        'PRIMARY'
    );

    $secondPublicationId = scf_insert_publication($pdo, [
        'catalog_key' => 'community_a722a66799cb9955d5ebb688373170cd',
        'catalog_revision' => '85068f45fe77357ced2349a458a4539bddfd62fbf754828990a11c6362f98688',
        'source_script_id' => 999,
        'source_script_version' => 1,
        'name' => 'Withdraw-only publication',
    ]);
    $withdraw->execute([
        $secondPublicationId, 'community_a722a66799cb9955d5ebb688373170cd',
        '85068f45fe77357ced2349a458a4539bddfd62fbf754828990a11c6362f98688', 1,
        'Security withdrawal', 11, '2026-08-21 14:02:00',
    ]);
    scf_expect_rejection(
        'withdrawal RESTRICT FK blocks deletion without help from a tenant-copy FK',
        static fn() => $pdo->exec(
            "DELETE FROM script_community_publications WHERE id = $secondPublicationId"
        ),
        [1451],
        'fk_scriptcommunitywithdrawal_publication'
    );
    scf_check(
        'blocked publication delete leaves publication and withdrawal present',
        (int)$pdo->query(
            "SELECT COUNT(*) FROM script_community_publications WHERE id = $secondPublicationId"
        )->fetchColumn() === 1
        && (int)$pdo->query(
            "SELECT COUNT(*) FROM script_community_withdrawals WHERE publication_id = $secondPublicationId"
        )->fetchColumn() === 1
    );
} catch (Throwable $e) {
    $fails++;
    fwrite(STDERR, 'FATAL ' . get_class($e) . ': ' . $e->getMessage() . "\n");
} finally {
    if ($admin instanceof PDO) {
        try {
            $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
        } catch (Throwable $cleanupError) {
            $fails++;
            fwrite(STDERR, 'FATAL cleanup: ' . $cleanupError->getMessage() . "\n");
        }
    }
}

echo "$passes passed, $fails failed\n";
exit($fails === 0 ? 0 : 1);
