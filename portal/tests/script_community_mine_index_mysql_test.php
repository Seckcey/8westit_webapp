<?php
/** Real-MySQL proof for the additive Script Community Mine publisher-history index. */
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

$configured = $host !== '' || $user !== '' || $base !== '' || $allowDrop !== '';
if (!$configured) {
    echo "SKIP Script Community Mine index DB test requires the throwaway MySQL environment\n";
    exit(0);
}
if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES'
    || preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/iD', $base) !== 1) {
    fwrite(STDERR, "Script Community Mine index DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}

$schema = $base . '_community_mine_index';
if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived Script Community Mine index test schema is unsafe\n");
    exit(2);
}

$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
require_once __DIR__ . '/sql_file.php';
$passes = 0;
$fails = 0;
$admin = null;
$blocker = null;

function scmi_check(string $name, bool $ok, string $detail = ''): void
{
    global $passes, $fails;
    if ($ok) {
        $passes++;
        echo "ok $name\n";
        return;
    }
    $fails++;
    echo "FAIL $name" . ($detail === '' ? '' : ': ' . $detail) . "\n";
}

/** @return list<string> */
function scmi_index_names(PDO $pdo, string $schema): array
{
    $statement = $pdo->prepare(
        'SELECT DISTINCT INDEX_NAME
           FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA=? AND TABLE_NAME=\'script_community_publications\'
          ORDER BY INDEX_NAME'
    );
    $statement->execute([$schema]);
    return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/** @return list<array<string,mixed>> */
function scmi_candidate_index_metadata(PDO $pdo, string $schema): array
{
    $statement = $pdo->prepare(
        'SELECT TABLE_SCHEMA, TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX,
                COLUMN_NAME, COLLATION, SUB_PART, PACKED, NULLABLE, INDEX_TYPE,
                COMMENT, INDEX_COMMENT, IS_VISIBLE, EXPRESSION
           FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA=? AND TABLE_NAME=\'script_community_publications\'
            AND INDEX_NAME=\'idx_scriptcommunitypub_publisher_id\'
          ORDER BY SEQ_IN_INDEX'
    );
    $statement->execute([$schema]);
    $rows = [];
    foreach ($statement->fetchAll() as $row) {
        $rows[] = [
            'table_schema' => (string)$row['TABLE_SCHEMA'],
            'table_name' => (string)$row['TABLE_NAME'],
            'index_name' => (string)$row['INDEX_NAME'],
            'non_unique' => (int)$row['NON_UNIQUE'],
            'seq_in_index' => (int)$row['SEQ_IN_INDEX'],
            'column_name' => (string)$row['COLUMN_NAME'],
            'collation' => $row['COLLATION'] === null ? null : (string)$row['COLLATION'],
            'sub_part' => $row['SUB_PART'] === null ? null : (int)$row['SUB_PART'],
            'packed' => $row['PACKED'] === null ? null : (string)$row['PACKED'],
            'nullable' => (string)$row['NULLABLE'],
            'index_type' => (string)$row['INDEX_TYPE'],
            'comment' => (string)$row['COMMENT'],
            'index_comment' => (string)$row['INDEX_COMMENT'],
            'is_visible' => (string)$row['IS_VISIBLE'],
            'expression' => $row['EXPRESSION'] === null ? null : (string)$row['EXPRESSION'],
        ];
    }
    return $rows;
}

/** @return list<array<string,mixed>> */
function scmi_publication_bytes(PDO $pdo): array
{
    return $pdo->query(
        "SELECT CAST(id AS CHAR) AS id,
                HEX(catalog_key) AS catalog_key_hex,
                HEX(catalog_revision) AS catalog_revision_hex,
                CAST(publisher_tenant_id AS CHAR) AS publisher_tenant_id,
                CAST(source_script_id AS CHAR) AS source_script_id,
                CAST(source_script_version AS CHAR) AS source_script_version,
                HEX(name) AS name_hex,
                HEX(description) AS description_hex,
                HEX(language) AS language_hex,
                HEX(platform) AS platform_hex,
                HEX(risk_level) AS risk_level_hex,
                CAST(review_required AS CHAR) AS review_required,
                HEX(body) AS body_hex,
                CAST(published_by AS CHAR) AS published_by,
                DATE_FORMAT(published_at, '%Y-%m-%d %H:%i:%s') AS published_at
           FROM script_community_publications
          ORDER BY id"
    )->fetchAll();
}

/** @return list<array<string,mixed>> */
function scmi_withdrawal_bytes(PDO $pdo): array
{
    return $pdo->query(
        "SELECT CAST(publication_id AS CHAR) AS publication_id,
                HEX(catalog_key) AS catalog_key_hex,
                HEX(catalog_revision) AS catalog_revision_hex,
                CAST(publisher_tenant_id AS CHAR) AS publisher_tenant_id,
                HEX(reason) AS reason_hex,
                CAST(withdrawn_by AS CHAR) AS withdrawn_by,
                DATE_FORMAT(withdrawn_at, '%Y-%m-%d %H:%i:%s') AS withdrawn_at
           FROM script_community_withdrawals
          ORDER BY publication_id"
    )->fetchAll();
}

function scmi_auto_increment(PDO $pdo, string $schema): ?string
{
    // MySQL 8.0 INFORMATION_SCHEMA.TABLES.AUTO_INCREMENT truncates values above INT64_MAX after cached
    // table statistics are refreshed (for example by this ADD INDEX). SHOW CREATE TABLE retains the exact
    // BIGINT UNSIGNED table option, so use it for the full-width before/after preservation proof.
    if (preg_match('/^[A-Za-z0-9_]+$/D', $schema) !== 1) return null;
    $row = $pdo->query(
        'SHOW CREATE TABLE `' . $schema . '`.`script_community_publications`'
    )->fetch(PDO::FETCH_NUM);
    if (!is_array($row) || !isset($row[1]) || !is_string($row[1])) return null;
    return preg_match(
        '/(?:^|[[:space:]])AUTO_INCREMENT=([1-9][0-9]*)(?=[[:space:]]|$)/D',
        $row[1],
        $match
    ) === 1
        ? $match[1]
        : null;
}

/** @return list<string> */
function scmi_ids(PDOStatement $statement, array $parameters): array
{
    $statement->execute($parameters);
    return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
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
    $pdo->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
    $pdo->exec("SET time_zone='+00:00'");

    /* Production-shaped pre-provenance tables; the exact prerequisite migrations are applied below. */
    $pdo->exec('CREATE TABLE tenants (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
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
        CONSTRAINT fk_scripts_user FOREIGN KEY (created_by)
          REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_scripts_tenant FOREIGN KEY (tenant_id)
          REFERENCES tenants(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('INSERT INTO tenants(id) VALUES (1), (2)');
    $pdo->exec('INSERT INTO users(id) VALUES (11), (21)');

    // The plain SQL that shipped before the Mine index, in order.
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-08-21_script_catalog_provenance.sql'));
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-08-21_script_community_foundation.sql'));
    scmi_check(
        'community foundation starts with no publications',
        (int)$pdo->query('SELECT COUNT(*) FROM script_community_publications')->fetchColumn() === 0
    );

    $foundationIndexes = scmi_index_names($pdo, $schema);
    scmi_check(
        'exact community foundation has only its four publication indexes before the Mine index',
        $foundationIndexes === [
            'PRIMARY',
            'uq_scriptcommunitypub_identity',
            'uq_scriptcommunitypub_key_revision',
            'uq_scriptcommunitypub_source_version',
        ] && scmi_candidate_index_metadata($pdo, $schema) === [],
        json_encode($foundationIndexes, JSON_UNESCAPED_SLASHES) ?: 'unavailable index names'
    );

    $insertPublication = $pdo->prepare(
        'INSERT INTO script_community_publications (
            id, catalog_key, catalog_revision, publisher_tenant_id, source_script_id,
            source_script_version, name, description, language, platform, risk_level,
            review_required, body, published_by, published_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $publicationRows = [
        ['1', 'community_' . str_repeat('1', 32), str_repeat('a', 64), 1, 101, 1,
            'First publisher repair', 'active oldest', 'powershell', 'powershell', 'low', 0,
            "Write-Output 'first'\r\n", 11, '2026-08-21 10:00:00'],
        ['2', 'community_' . str_repeat('2', 32), str_repeat('b', 64), 1, 102, 1,
            'Withdrawn publisher repair', 'withdrawn history', 'powershell', 'powershell', 'medium', 1,
            "Write-Output 'withdrawn — frozen'\n", 11, '2026-08-21 10:01:00'],
        ['7', 'community_' . str_repeat('3', 32), str_repeat('c', 64), 1, 103, 1,
            'Recent publisher repair', 'active recent', 'cmd', 'cmd', 'high', 1,
            "echo recent\r\n", 11, '2026-08-21 10:02:00'],
        ['9', 'community_' . str_repeat('4', 32), str_repeat('d', 64), 2, 201, 1,
            'Other tenant history', 'must not enter tenant one Mine', 'powershell', 'powershell', 'low', 0,
            "Write-Output 'other tenant'\n", 21, '2026-08-21 10:03:00'],
        ['9223372036854775808', 'community_' . str_repeat('5', 32), str_repeat('e', 64), 1, 104, 1,
            'Unsigned publisher repair', 'above signed BIGINT maximum', 'powershell', 'powershell', 'medium', 1,
            "Write-Output 'unsigned bigint'\n", 11, '2026-08-21 10:04:00'],
    ];
    foreach ($publicationRows as $row) $insertPublication->execute($row);

    $insertWithdrawal = $pdo->prepare(
        'INSERT INTO script_community_withdrawals (
            publication_id, catalog_key, catalog_revision, publisher_tenant_id,
            reason, withdrawn_by, withdrawn_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insertWithdrawal->execute([
        '2', 'community_' . str_repeat('2', 32), str_repeat('b', 64), 1,
        'Superseded by publisher', 11, '2026-08-21 11:00:00',
    ]);
    $insertWithdrawal->execute([
        '9', 'community_' . str_repeat('4', 32), str_repeat('d', 64), 2,
        'Other tenant withdrawal', 21, '2026-08-21 11:01:00',
    ]);

    $beforePublications = scmi_publication_bytes($pdo);
    $beforeWithdrawals = scmi_withdrawal_bytes($pdo);
    $beforeAutoIncrement = scmi_auto_increment($pdo, $schema);
    scmi_check(
        'populated active and withdrawn history plus an unsigned BIGINT identity exist before the Mine index',
        count($beforePublications) === 5
            && count($beforeWithdrawals) === 2
            && ($beforePublications[4]['id'] ?? null) === '9223372036854775808'
            && $beforeAutoIncrement === '9223372036854775809'
            && scmi_candidate_index_metadata($pdo, $schema) === []
    );

    $mineSql = file_get_contents(mp_test_migration('2026-08-21_script_community_mine_index.sql'));
    if (!is_string($mineSql)) throw new RuntimeException('could not read Mine index payload');
    // The plain SQL bounds its own metadata-lock wait for the session that applies it.
    $lockWaitSeconds = preg_match('/SET SESSION lock_wait_timeout = ([0-9]+);/', $mineSql, $lockWaitMatch) === 1
        ? (int)$lockWaitMatch[1]
        : 0;
    scmi_check('Mine index SQL bounds its metadata-lock wait', $lockWaitSeconds > 0);

    /* Hold a metadata-read lock from a second connection. The plain SQL must bound the incompatible
       ALTER request, fail without changing the table, and leave the same connection usable for the retry. */
    $blocker = new PDO($serverDsn . ';dbname=' . $schema, $user, $password, $options);
    $blocker->exec("SET time_zone='+00:00'");
    $blocker->beginTransaction();
    $heldRows = (int)$blocker->query('SELECT COUNT(*) FROM script_community_publications')->fetchColumn();
    $timeoutError = null;
    $timeoutStarted = microtime(true);
    try {
        mp_test_execute_sql($pdo, $mineSql);
    } catch (Throwable $e) {
        $timeoutError = $e;
    }
    $timeoutElapsed = microtime(true) - $timeoutStarted;
    $timeoutDriverCode = $timeoutError instanceof PDOException && is_array($timeoutError->errorInfo ?? null)
        ? (int)($timeoutError->errorInfo[1] ?? 0)
        : 0;
    $sessionLockWait = (string)$pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
    $blockedRows = scmi_publication_bytes($pdo);
    scmi_check(
        'held metadata lock refuses within the SQL session bound and leaves the populated table unchanged',
        $heldRows === 5
            && $timeoutDriverCode === 1205
            && $sessionLockWait === (string)$lockWaitSeconds
            && $timeoutElapsed < $lockWaitSeconds + 10
            && $blockedRows === $beforePublications
            && scmi_candidate_index_metadata($pdo, $schema) === [],
        'driver=' . $timeoutDriverCode . ' lock_wait=' . $sessionLockWait
            . ' elapsed=' . number_format($timeoutElapsed, 3, '.', '')
    );
    $blocker->rollBack();
    $blocker = null;

    // Once the lock is gone, the same plain SQL applies on the same connection.
    mp_test_execute_sql($pdo, $mineSql);

    $afterPublications = scmi_publication_bytes($pdo);
    $afterWithdrawals = scmi_withdrawal_bytes($pdo);
    $afterAutoIncrement = scmi_auto_increment($pdo, $schema);
    scmi_check(
        'online index apply preserves publication and withdrawal bytes plus AUTO_INCREMENT exactly',
        $afterPublications === $beforePublications
            && $afterWithdrawals === $beforeWithdrawals
            && $afterAutoIncrement === $beforeAutoIncrement
            && $afterAutoIncrement === '9223372036854775809',
        'publications=' . ($afterPublications === $beforePublications ? 'same' : 'changed')
            . ' withdrawals=' . ($afterWithdrawals === $beforeWithdrawals ? 'same' : 'changed')
            . ' auto_before=' . ($beforeAutoIncrement ?? 'missing')
            . ' auto_after=' . ($afterAutoIncrement ?? 'missing')
    );

    $expectedIndexRows = [];
    foreach ([[1, 'publisher_tenant_id'], [2, 'id']] as [$sequence, $column]) {
        $expectedIndexRows[] = [
            'table_schema' => $schema,
            'table_name' => 'script_community_publications',
            'index_name' => 'idx_scriptcommunitypub_publisher_id',
            'non_unique' => 1,
            'seq_in_index' => $sequence,
            'column_name' => $column,
            'collation' => 'A',
            'sub_part' => null,
            'packed' => null,
            'nullable' => '',
            'index_type' => 'BTREE',
            'comment' => '',
            'index_comment' => '',
            'is_visible' => 'YES',
            'expression' => null,
        ];
    }
    $candidateMetadata = scmi_candidate_index_metadata($pdo, $schema);
    $postIndexNames = scmi_index_names($pdo, $schema);
    scmi_check(
        'the Mine index adds exactly one visible nonunique ascending full-column BTREE',
        $candidateMetadata === $expectedIndexRows
            && $postIndexNames === [
                'idx_scriptcommunitypub_publisher_id',
                'PRIMARY',
                'uq_scriptcommunitypub_identity',
                'uq_scriptcommunitypub_key_revision',
                'uq_scriptcommunitypub_source_version',
            ],
        json_encode($candidateMetadata, JSON_UNESCAPED_SLASHES) ?: 'unavailable candidate metadata'
    );

    $firstPage = $pdo->prepare(
        'SELECT CAST(id AS CHAR)
           FROM script_community_publications
          WHERE publisher_tenant_id=?
          ORDER BY id DESC LIMIT 2'
    );
    $nextPage = $pdo->prepare(
        'SELECT CAST(id AS CHAR)
           FROM script_community_publications
          WHERE publisher_tenant_id=? AND id<?
          ORDER BY id DESC LIMIT 2'
    );
    $pageOneIds = scmi_ids($firstPage, [1]);
    $pageTwoIds = scmi_ids($nextPage, [1, $pageOneIds[1] ?? '0']);
    $maxCursorIds = scmi_ids($nextPage, [1, '18446744073709551615']);
    scmi_check(
        'Mine keyset pagination keeps exact tenant scope and unsigned descending order',
        $pageOneIds === ['9223372036854775808', '7']
            && $pageTwoIds === ['2', '1']
            && $maxCursorIds === ['9223372036854775808', '7']
    );

    $explain = $pdo->query(
        'EXPLAIN SELECT id, catalog_key, catalog_revision, publisher_tenant_id, source_script_id,
                        source_script_version, name, description, language, platform, risk_level,
                        review_required, body, published_by, published_at
           FROM script_community_publications
          FORCE INDEX (idx_scriptcommunitypub_publisher_id)
          WHERE publisher_tenant_id=1 AND id<18446744073709551615
          ORDER BY id DESC LIMIT 2'
    )->fetchAll();
    $plan = count($explain) === 1 && is_array($explain[0]) ? $explain[0] : [];
    $extra = (string)($plan['Extra'] ?? '');
    scmi_check(
        'EXPLAIN FORCE INDEX uses the Mine key without filesort',
        ($plan['table'] ?? null) === 'script_community_publications'
            && ($plan['key'] ?? null) === 'idx_scriptcommunitypub_publisher_id'
            && in_array((string)($plan['type'] ?? ''), ['range', 'ref'], true)
            && stripos($extra, 'filesort') === false,
        json_encode($plan, JSON_UNESCAPED_SLASHES) ?: 'unavailable EXPLAIN plan'
    );
} catch (Throwable $e) {
    $fails++;
    fwrite(STDERR, 'FATAL ' . get_class($e) . ': ' . $e->getMessage() . "\n");
} finally {
    if ($blocker instanceof PDO && $blocker->inTransaction()) {
        try {
            $blocker->rollBack();
        } catch (Throwable $cleanupError) {
            $fails++;
            fwrite(STDERR, 'FATAL blocker cleanup: ' . $cleanupError->getMessage() . "\n");
        }
    }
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
