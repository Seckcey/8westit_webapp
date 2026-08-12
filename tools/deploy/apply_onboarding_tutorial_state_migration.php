<?php
/** Protected applier/verifier for the per-user onboarding tutorial presentation-state table. CLI only. */
declare(strict_types=1);

const MP_MIG_ID = 'onboarding_tutorial_state';
const MP_MIG_TABLE = 'onboarding_tutorial_state';
const MP_MIG_REPO_PATH = 'portal/db/migrations/2026-08-12_onboarding_tutorial_state.sql';
const MP_MIG_EXEC_SHA256 = '17c54177642a024989c0df8e781c9e8a6f958dbb949579a143bff12d395f0e2c';
const MP_MIG_FULL_SHA256 = 'bb8c1a2d2c3a7107977cda074ca371b1b94ad5f2921d5d7d15f6b066a23a326b';
const MP_MIG_MODE = '100644';
const MP_MIG_START_MARKER = 'SET NAMES utf8mb4;';
const MP_MIG_ADVISORY_LOCK = 'milepost:migration:onboarding_tutorial_state';
const MP_MIG_RECOVERY_ALTER = <<<'SQL'
ALTER TABLE onboarding_tutorial_state
  ADD CONSTRAINT fk_onboarding_tutorial_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  ADD CONSTRAINT fk_onboarding_tutorial_user
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
SQL;

function mp_fail(string $reason): void {
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}
function mp_emit(array $value): void {
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

/** @return array<string,mixed> */
function mp_expected_signature(bool $withForeignKeys = true): array {
    return [
        'engine' => 'InnoDB',
        'collation' => 'utf8mb4_bin',
        'columns' => [
            'tenant_id' => ['int unsigned', false, '', null, null],
            'user_id' => ['int unsigned', false, '', null, null],
            'tutorial_key' => ['varchar(64)', false, '', 'ascii_bin', 'first_endpoint'],
            'tutorial_version' => ['smallint unsigned', false, '', null, '1'],
            'status' => ["enum('active','paused','skipped','completed')", false, '', 'utf8mb4_bin', 'active'],
            'last_scene' => ["enum('welcome','add_client','create_deployment','connect_computer','complete')", false, '', 'utf8mb4_bin', 'welcome'],
            'created_at' => ['datetime', false, 'default_generated', null, 'current_timestamp'],
            'updated_at' => ['datetime', false, 'default_generated on update current_timestamp', null, 'current_timestamp'],
        ],
        'indexes' => [
            'PRIMARY' => [['tenant_id', 'user_id', 'tutorial_key'], true, 'BTREE', [null, null, null], 'YES'],
            'idx_onboarding_tutorial_user' => [['user_id'], false, 'BTREE', [null], 'YES'],
        ],
        'foreign_keys' => $withForeignKeys ? [
            'fk_onboarding_tutorial_tenant' => ['tenant_id', 'tenants', 'id', 'RESTRICT'],
            'fk_onboarding_tutorial_user' => ['user_id', 'users', 'id', 'CASCADE'],
        ] : [],
    ];
}

/** @return list<string> */
function mp_compare_signature(array $expected, array $actual): array {
    $m = [];
    if (strcasecmp((string)($actual['engine'] ?? ''), (string)$expected['engine']) !== 0) $m[] = 'engine mismatch';
    if (strcasecmp((string)($actual['collation'] ?? ''), (string)$expected['collation']) !== 0) $m[] = 'table collation mismatch';

    $actualColumns = $actual['columns'] ?? [];
    foreach ($expected['columns'] as $name => $spec) {
        if (!isset($actualColumns[$name])) { $m[] = "missing column $name"; continue; }
        $column = $actualColumns[$name];
        if (strcasecmp((string)($column['column_type'] ?? ''), $spec[0]) !== 0) $m[] = "column $name type mismatch";
        if ((bool)($column['nullable'] ?? true) !== $spec[1]) $m[] = "column $name nullability mismatch";
        if (strcasecmp(trim((string)($column['extra'] ?? '')), $spec[2]) !== 0) $m[] = "column $name extra mismatch";
        if ($spec[3] !== null && strcasecmp((string)($column['collation'] ?? ''), $spec[3]) !== 0) {
            $m[] = "column $name collation mismatch";
        }
        $actualDefault = $column['default'] ?? null;
        if ($spec[4] === null) {
            if ($actualDefault !== null) $m[] = "column $name default mismatch";
        } elseif (!is_scalar($actualDefault)
            || strcasecmp(trim((string)$actualDefault, '()'), $spec[4]) !== 0) {
            $m[] = "column $name default mismatch";
        }
    }
    foreach (array_keys($actualColumns) as $name) {
        if (!isset($expected['columns'][$name])) $m[] = "unexpected column $name";
    }
    if (array_keys($actualColumns) !== array_keys($expected['columns'])) $m[] = 'column order mismatch';

    $actualIndexes = $actual['indexes'] ?? [];
    foreach ($expected['indexes'] as $name => $spec) {
        if (!isset($actualIndexes[$name])) { $m[] = "missing index $name"; continue; }
        if (($actualIndexes[$name]['columns'] ?? null) !== $spec[0]) $m[] = "index $name columns mismatch";
        if ((bool)($actualIndexes[$name]['unique'] ?? false) !== $spec[1]) $m[] = "index $name uniqueness mismatch";
        if (strcasecmp((string)($actualIndexes[$name]['type'] ?? ''), $spec[2]) !== 0) $m[] = "index $name type mismatch";
        if (($actualIndexes[$name]['sub_parts'] ?? null) !== $spec[3]) $m[] = "index $name prefix mismatch";
        if (strcasecmp((string)($actualIndexes[$name]['visible'] ?? ''), $spec[4]) !== 0) $m[] = "index $name visibility mismatch";
    }
    foreach (array_keys($actualIndexes) as $name) {
        if (!isset($expected['indexes'][$name])) $m[] = "unexpected index $name";
    }

    $actualFks = $actual['foreign_keys'] ?? [];
    foreach ($expected['foreign_keys'] as $name => $spec) {
        if (!isset($actualFks[$name])) { $m[] = "missing foreign key $name"; continue; }
        $got = $actualFks[$name];
        if (($got[0] ?? '') !== $spec[0] || ($got[1] ?? '') !== $spec[1] || ($got[2] ?? '') !== $spec[2]
            || strcasecmp((string)($got[3] ?? ''), $spec[3]) !== 0) {
            $m[] = "foreign key $name mismatch";
        }
    }
    foreach (array_keys($actualFks) as $name) {
        if (!isset($expected['foreign_keys'][$name])) $m[] = "unexpected foreign key $name";
    }
    return $m;
}

function mp_exec_section(string $sql): string {
    $pos = strpos($sql, MP_MIG_START_MARKER);
    return $pos === false ? '' : substr($sql, $pos);
}
function mp_exec_section_sha(string $sql): string {
    $exec = mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql));
    return $exec === '' ? '' : hash('sha256', $exec);
}
/** @return list<string> */
function mp_split_statements(string $sql): array {
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}
/** @param list<string> $statements */
function mp_payload_shape_valid(array $statements): bool {
    return count($statements) === 2
        && $statements[0] === rtrim(MP_MIG_START_MARKER, ';')
        && str_contains($statements[1], 'CREATE TABLE IF NOT EXISTS onboarding_tutorial_state');
}

/** @return array<string,mixed> */
function mp_load_db_config(string $portalRoot): array {
    $path = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($path)) mp_fail('config.php not found under the portal root');
    $config = require $path;
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) mp_fail('config.php has no db section');
    foreach (['host', 'name', 'user', 'pass'] as $key) {
        if (!array_key_exists($key, $config['db'])) mp_fail('config.php db section is incomplete');
    }
    return $config['db'];
}
function mp_connect(array $db): PDO {
    $port = !empty($db['port']) ? ';port=' . (int)$db['port'] : '';
    $charset = $db['charset'] ?? 'utf8mb4';
    try {
        $pdo = new PDO("mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}", $db['user'], $db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    } catch (Throwable $e) {
        mp_fail('database connection failed');
    }
}
function mp_table_exists(PDO $pdo, string $schema, string $table): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema, $table]);
    return (int)$st->fetchColumn() > 0;
}
function mp_advisory_lock_acquire(PDO $pdo): bool {
    $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    return $st instanceof PDOStatement
        && $st->execute([MP_MIG_ADVISORY_LOCK]) === true
        && (int)$st->fetchColumn() === 1;
}
function mp_advisory_lock_release(PDO $pdo): void {
    try {
        $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        if ($st instanceof PDOStatement) $st->execute([MP_MIG_ADVISORY_LOCK]);
    } catch (Throwable $e) {
        // The connection closing also releases a MySQL advisory lock; never mask the schema verdict.
    }
}
/** @return array<string,mixed> */
function mp_actual_signature(PDO $pdo, string $schema, string $table): array {
    $sig = ['engine' => '', 'collation' => '', 'columns' => [], 'indexes' => [], 'foreign_keys' => []];
    $st = $pdo->prepare('SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema, $table]);
    if ($row = $st->fetch()) {
        $sig['engine'] = (string)$row['ENGINE'];
        $sig['collation'] = (string)$row['TABLE_COLLATION'];
    }

    $st = $pdo->prepare('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $row) {
        $sig['columns'][(string)$row['COLUMN_NAME']] = [
            'column_type' => strtolower((string)$row['COLUMN_TYPE']),
            'nullable' => strcasecmp((string)$row['IS_NULLABLE'], 'YES') === 0,
            'extra' => strtolower(trim((string)$row['EXTRA'])),
            'collation' => strtolower((string)($row['COLLATION_NAME'] ?? '')),
            'default' => $row['COLUMN_DEFAULT'],
        ];
    }

    $st = $pdo->prepare('SELECT INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX, NON_UNIQUE, SUB_PART, INDEX_TYPE, IS_VISIBLE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME, SEQ_IN_INDEX');
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['INDEX_NAME'];
        $sig['indexes'][$name]['columns'][] = (string)$row['COLUMN_NAME'];
        $sig['indexes'][$name]['sub_parts'][] = $row['SUB_PART'] === null ? null : (int)$row['SUB_PART'];
        $sig['indexes'][$name]['unique'] = (int)$row['NON_UNIQUE'] === 0;
        $sig['indexes'][$name]['type'] = strtoupper((string)$row['INDEX_TYPE']);
        $sig['indexes'][$name]['visible'] = strtoupper((string)$row['IS_VISIBLE']);
    }

    $st = $pdo->prepare('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.TABLE_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL');
    $st->execute([$schema, $table]);
    foreach ($st->fetchAll() as $row) {
        $sig['foreign_keys'][(string)$row['CONSTRAINT_NAME']] = [
            (string)$row['COLUMN_NAME'],
            (string)$row['REFERENCED_TABLE_NAME'],
            (string)$row['REFERENCED_COLUMN_NAME'],
            (string)$row['DELETE_RULE'],
        ];
    }
    return $sig;
}
/** @return array<string,mixed> */
function mp_snapshot(PDO $pdo, string $schema): array {
    if (!mp_table_exists($pdo, $schema, MP_MIG_TABLE)) {
        return [
            'table_exists' => false,
            'schema_ok' => false,
            'partial_create_ok' => false,
            'row_count' => null,
            'mismatches' => ['table absent'],
        ];
    }
    $actual = mp_actual_signature($pdo, $schema, MP_MIG_TABLE);
    $mismatches = mp_compare_signature(mp_expected_signature(true), $actual);
    $partialMismatches = mp_compare_signature(mp_expected_signature(false), $actual);
    $count = (int)$pdo->query('SELECT COUNT(*) FROM `' . MP_MIG_TABLE . '`')->fetchColumn();
    return [
        'table_exists' => true,
        'schema_ok' => $mismatches === [],
        'partial_create_ok' => $partialMismatches === [],
        'row_count' => $count,
        'mismatches' => $mismatches,
    ];
}
function mp_arg(array $argv, string $name): ?string {
    $index = array_search($name, $argv, true);
    return $index === false || !isset($argv[$index + 1]) ? null : (string)$argv[$index + 1];
}

if (defined('MP_ONBOARDING_TUTORIAL_APPLIER_PURE_TESTS')) return;
$argv = $_SERVER['argv'] ?? [];
$sub = $argv[1] ?? '';

if ($sub === 'introspect') {
    $portal = mp_arg($argv, '--portal-root');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    $db = mp_load_db_config($portal);
    $pdo = mp_connect($db);
    mp_emit(['action' => 'introspect'] + mp_snapshot($pdo, (string)$db['name']));
}
if ($sub === 'validate-manifest') {
    $path = mp_arg($argv, '--manifest');
    if ($path === null || !is_file($path)) mp_fail('--manifest is required');
    try {
        $manifest = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        mp_fail('manifest is not valid JSON');
    }
    if (!is_array($manifest)) mp_fail('manifest is not an object');
    foreach (['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'] as $key) {
        if (!array_key_exists($key, $manifest)) mp_fail("manifest missing key: $key");
    }
    if ($manifest['kind'] !== 'milepost-migration-package' || $manifest['schemaVersion'] !== '1.0.0') mp_fail('manifest identity mismatch');
    if ($manifest['migrationId'] !== MP_MIG_ID || $manifest['repoPath'] !== MP_MIG_REPO_PATH
        || $manifest['fileName'] !== basename(MP_MIG_REPO_PATH)) mp_fail('manifest migration identity mismatch');
    if (!preg_match('/^[0-9a-f]{40}$/', (string)$manifest['targetSha'])) mp_fail('manifest targetSha is invalid');
    if ($manifest['fullSha256'] !== MP_MIG_FULL_SHA256 || $manifest['execSha256'] !== MP_MIG_EXEC_SHA256
        || (string)$manifest['mode'] !== MP_MIG_MODE) mp_fail('manifest pin mismatch');
    if (!is_int($manifest['sizeBytes']) || $manifest['sizeBytes'] <= 0 || $manifest['sizeBytes'] > 65536) mp_fail('manifest sizeBytes is invalid');
    echo $manifest['targetSha'], "\n";
    exit(0);
}
if ($sub === 'backup-defaults') {
    $portal = mp_arg($argv, '--portal-root');
    $out = mp_arg($argv, '--out');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    if ($out === null || $out === '') mp_fail('--out is required');
    $db = mp_load_db_config($portal);
    $quote = static fn(string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    $lines = ['[client]', 'host=' . $quote((string)$db['host'])];
    if (!empty($db['port'])) $lines[] = 'port=' . (int)$db['port'];
    $lines[] = 'user=' . $quote((string)$db['user']);
    $lines[] = 'password=' . $quote((string)$db['pass']);
    $lines[] = '[mysqldump]';
    $lines[] = 'host=' . $quote((string)$db['host']);
    if (!empty($db['port'])) $lines[] = 'port=' . (int)$db['port'];
    $lines[] = 'user=' . $quote((string)$db['user']);
    $lines[] = 'password=' . $quote((string)$db['pass']);
    $old = umask(0077);
    $ok = @file_put_contents($out, implode("\n", $lines) . "\n");
    umask($old);
    if ($ok === false) mp_fail('could not write the backup options file');
    @chmod($out, 0600);
    echo (string)$db['name'], "\n";
    exit(0);
}
if ($sub === 'apply') {
    $portal = mp_arg($argv, '--portal-root');
    $file = mp_arg($argv, '--migration-file');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    if ($file === null || !is_file($file)) mp_fail('--migration-file is required');
    $sql = file_get_contents($file);
    if ($sql === false || mp_exec_section_sha($sql) !== MP_MIG_EXEC_SHA256) mp_fail('migration payload checksum mismatch: refused');
    $statements = mp_split_statements(mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql)));
    if (!mp_payload_shape_valid($statements)) {
        mp_fail('migration payload statement shape mismatch: refused');
    }
    $db = mp_load_db_config($portal);
    $pdo = mp_connect($db);
    $schema = (string)$db['name'];
    if (!mp_advisory_lock_acquire($pdo)) mp_fail('migration advisory lock is already held: refused');
    try {
        if (!mp_table_exists($pdo, $schema, 'tenants')) throw new RuntimeException('missing tenants prerequisite');
        if (!mp_table_exists($pdo, $schema, 'users')) throw new RuntimeException('missing users prerequisite');
        $before = mp_snapshot($pdo, $schema);
        if (!$before['table_exists']) {
            foreach ($statements as $statement) $pdo->exec($statement);
        } elseif ($before['partial_create_ok'] && (int)$before['row_count'] === 0) {
            $pdo->exec(MP_MIG_RECOVERY_ALTER);
        } elseif (!$before['schema_ok']) {
            throw new RuntimeException('existing table drift');
        }
    } catch (Throwable $e) {
        mp_advisory_lock_release($pdo);
        if ($e->getMessage() === 'missing tenants prerequisite') mp_fail('tenants table absent - apply phase7_t2_tenancy first');
        if ($e->getMessage() === 'missing users prerequisite') mp_fail('users table absent - the portal base schema must exist first');
        if ($e->getMessage() === 'existing table drift') {
            mp_fail('existing onboarding tutorial table is not an exact final or recoverable empty partial shape');
        }
        mp_fail('migration execution failed');
    }
    $snapshot = mp_snapshot($pdo, $schema);
    mp_advisory_lock_release($pdo);
    mp_emit(['action' => 'apply', 'ok' => $snapshot['schema_ok']] + $snapshot);
}
mp_fail('unknown subcommand');
