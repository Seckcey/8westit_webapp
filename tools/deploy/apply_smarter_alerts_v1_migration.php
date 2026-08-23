<?php
/** Protected applier/verifier for the Smarter Alerts v1 workflow table. CLI only. */
declare(strict_types=1);

const MP_MIG_ID = 'smarter_alerts_v1';
const MP_MIG_TABLE = 'alert_workflows';
const MP_MIG_PARENT_TABLE = 'tenants';
const MP_MIG_REPO_PATH = 'portal/db/migrations/2026-08-22_smarter_alerts_v1.sql';
const MP_MIG_EXEC_SHA256 = '942d8c30ab3086ff895130ec0b4d07f1fb8b99f75c59391ee5082e741eb6e9f4';
const MP_MIG_FULL_SHA256 = '12d734acbf2f21ff89d2bbd6e90076c07b35ea435207ff56167b46e2142f0e44';
const MP_MIG_MODE = '100644';
const MP_MIG_MAX_BYTES = 65536;
const MP_MIG_START_MARKER = 'SET NAMES utf8mb4;';

function mp_fail(string $reason): never {
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}
function mp_emit(array $value): never {
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function mp_expected_signature(): array {
    return [
        'engine' => 'InnoDB',
        'collation' => 'utf8mb4_bin',
        'columns' => [
            'tenant_id'        => ['int unsigned', false, '', null],
            'source_type'      => ["enum('endpoint','network','network_rule')", false, '', null],
            'source_id'        => ['bigint unsigned', false, '', null],
            'assigned_user_id' => ['int unsigned', true, '', null],
            'muted_until'      => ['datetime', true, '', null],
            'muted_by'         => ['int unsigned', true, '', null],
            'updated_by'       => ['int unsigned', true, '', null],
            'created_at'       => ['datetime', false, 'default_generated', 'current_timestamp'],
            'updated_at'       => ['datetime', false, 'on update current_timestamp', 'current_timestamp'],
        ],
        'indexes' => [
            'PRIMARY' => [['tenant_id','source_type','source_id'], true],
            'idx_alertworkflow_assignee' => [['assigned_user_id','tenant_id','updated_at'], false],
            'idx_alertworkflow_muted' => [['tenant_id','muted_until'], false],
            'idx_alertworkflow_mutedby' => [['muted_by'], false],
            'idx_alertworkflow_updatedby' => [['updated_by'], false],
        ],
        'foreign_keys' => [
            'fk_alertworkflow_tenant' => ['tenant_id','tenants','id','RESTRICT'],
            'fk_alertworkflow_assignee' => ['assigned_user_id','users','id','SET NULL'],
            'fk_alertworkflow_mutedby' => ['muted_by','users','id','SET NULL'],
            'fk_alertworkflow_updatedby' => ['updated_by','users','id','SET NULL'],
        ],
    ];
}

function mp_compare_signature(array $expected, array $actual): array {
    $m = [];
    if (strcasecmp((string)($actual['engine'] ?? ''), $expected['engine']) !== 0) $m[] = 'engine mismatch';
    if (strcasecmp((string)($actual['collation'] ?? ''), $expected['collation']) !== 0) $m[] = 'table collation mismatch';
    $columns = $actual['columns'] ?? [];
    foreach ($expected['columns'] as $name => $spec) {
        if (!isset($columns[$name])) { $m[] = "missing column $name"; continue; }
        $column = $columns[$name];
        if (strcasecmp((string)($column['column_type'] ?? ''), $spec[0]) !== 0) $m[] = "column $name type mismatch";
        if ((bool)($column['nullable'] ?? true) !== $spec[1]) $m[] = "column $name nullability mismatch";
        $extra = strtolower(trim((string)($column['extra'] ?? '')));
        if (($spec[2] === '' && $extra !== '') || ($spec[2] !== '' && !str_contains($extra, $spec[2]))) {
            $m[] = "column $name extra mismatch";
        }
        $default = $column['default'] ?? null;
        if ($spec[3] === null) {
            if ($default !== null) $m[] = "column $name default mismatch";
        } elseif (!is_string($default) || strcasecmp(trim($default, '()'), $spec[3]) !== 0) {
            $m[] = "column $name default mismatch";
        }
    }
    foreach (array_keys($columns) as $name) if (!isset($expected['columns'][$name])) $m[] = "unexpected column $name";
    $indexes = $actual['indexes'] ?? [];
    foreach ($expected['indexes'] as $name => $spec) {
        if (!isset($indexes[$name])) { $m[] = "missing index $name"; continue; }
        if (($indexes[$name]['columns'] ?? null) !== $spec[0]) $m[] = "index $name columns mismatch";
        if ((bool)($indexes[$name]['unique'] ?? false) !== $spec[1]) $m[] = "index $name uniqueness mismatch";
    }
    foreach (array_keys($indexes) as $name) if (!isset($expected['indexes'][$name])) $m[] = "unexpected index $name";
    $foreignKeys = $actual['foreign_keys'] ?? [];
    foreach ($expected['foreign_keys'] as $name => $spec) {
        if (!isset($foreignKeys[$name])) { $m[] = "missing foreign key $name"; continue; }
        $got = $foreignKeys[$name];
        if (($got[0] ?? '') !== $spec[0] || ($got[1] ?? '') !== $spec[1] || ($got[2] ?? '') !== $spec[2]
            || strcasecmp((string)($got[3] ?? ''), $spec[3]) !== 0) $m[] = "foreign key $name mismatch";
    }
    foreach (array_keys($foreignKeys) as $name) if (!isset($expected['foreign_keys'][$name])) $m[] = "unexpected foreign key $name";
    return $m;
}

function mp_exec_section(string $sql): string {
    $position = strpos($sql, MP_MIG_START_MARKER);
    return $position === false ? '' : substr($sql, $position);
}
function mp_exec_section_sha(string $sql): string {
    $exec = mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql));
    return $exec === '' ? '' : hash('sha256', $exec);
}
function mp_full_sha(string $sql): string {
    return hash('sha256', str_replace(["\r\n", "\r"], "\n", $sql));
}
function mp_split_statements(string $sql): array {
    $out = [];
    foreach (preg_split('/;\s*(?:\n|$)/', $sql) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $out[] = $statement;
    }
    return $out;
}

function mp_load_db_config(string $portalRoot): array {
    $path = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($path)) mp_fail('config.php not found under the portal root');
    try { $config = require $path; }
    catch (Throwable $e) { mp_fail('config.php could not be loaded'); }
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) mp_fail('config.php has no db section');
    foreach (['host','name','user','pass'] as $key) if (!array_key_exists($key, $config['db'])) mp_fail('config.php db section is incomplete');
    return $config['db'];
}
function mp_connect(array $db): PDO {
    $port = !empty($db['port']) ? ';port=' . (int)$db['port'] : '';
    $charset = $db['charset'] ?? 'utf8mb4';
    try {
        $pdo = new PDO("mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}", (string)$db['user'], (string)$db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    } catch (Throwable $e) { mp_fail('database connection failed'); }
}
function mp_table_exists(PDO $pdo, string $schema, string $table): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    return (int)$st->fetchColumn() > 0;
}
function mp_actual_signature(PDO $pdo, string $schema, string $table): array {
    $signature = ['engine'=>'','collation'=>'','columns'=>[],'indexes'=>[],'foreign_keys'=>[]];
    $st = $pdo->prepare('SELECT ENGINE,TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    $st->execute([$schema,$table]);
    if ($row = $st->fetch()) { $signature['engine'] = (string)$row['ENGINE']; $signature['collation'] = (string)$row['TABLE_COLLATION']; }
    $st = $pdo->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $st->execute([$schema,$table]);
    foreach ($st->fetchAll() as $row) $signature['columns'][(string)$row['COLUMN_NAME']] = [
        'column_type'=>strtolower((string)$row['COLUMN_TYPE']),
        'nullable'=>strcasecmp((string)$row['IS_NULLABLE'],'YES') === 0,
        'default'=>$row['COLUMN_DEFAULT'],
        'extra'=>strtolower((string)$row['EXTRA']),
    ];
    $st = $pdo->prepare('SELECT INDEX_NAME,COLUMN_NAME,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? ORDER BY INDEX_NAME,SEQ_IN_INDEX');
    $st->execute([$schema,$table]);
    foreach ($st->fetchAll() as $row) {
        $name = (string)$row['INDEX_NAME'];
        $signature['indexes'][$name]['columns'][] = (string)$row['COLUMN_NAME'];
        $signature['indexes'][$name]['unique'] = (int)$row['NON_UNIQUE'] === 0;
    }
    $st = $pdo->prepare('SELECT k.CONSTRAINT_NAME,k.COLUMN_NAME,k.REFERENCED_TABLE_NAME,k.REFERENCED_COLUMN_NAME,r.DELETE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA=k.TABLE_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME WHERE k.TABLE_SCHEMA=? AND k.TABLE_NAME=? AND k.REFERENCED_TABLE_NAME IS NOT NULL');
    $st->execute([$schema,$table]);
    foreach ($st->fetchAll() as $row) $signature['foreign_keys'][(string)$row['CONSTRAINT_NAME']] = [
        (string)$row['COLUMN_NAME'],(string)$row['REFERENCED_TABLE_NAME'],(string)$row['REFERENCED_COLUMN_NAME'],(string)$row['DELETE_RULE'],
    ];
    return $signature;
}
function mp_snapshot(PDO $pdo, string $schema): array {
    if (!mp_table_exists($pdo, $schema, MP_MIG_TABLE)) return ['table_exists'=>false,'schema_ok'=>false,'row_count'=>null,'mismatches'=>['table absent']];
    $mismatches = mp_compare_signature(mp_expected_signature(), mp_actual_signature($pdo, $schema, MP_MIG_TABLE));
    $count = (int)$pdo->query('SELECT COUNT(*) FROM `' . MP_MIG_TABLE . '`')->fetchColumn();
    return ['table_exists'=>true,'schema_ok'=>$mismatches === [],'row_count'=>$count,'mismatches'=>$mismatches];
}
function mp_arg(array $argv, string $name): ?string {
    $index = array_search($name, $argv, true);
    return $index === false || !isset($argv[$index + 1]) ? null : (string)$argv[$index + 1];
}

if (defined('MP_SMARTER_ALERTS_APPLIER_PURE_TESTS')) return;
$argv = $_SERVER['argv'] ?? [];
$sub = (string)($argv[1] ?? '');

if ($sub === 'introspect') {
    $portal = mp_arg($argv, '--portal-root');
    if ($portal === null || $portal === '') mp_fail('--portal-root is required');
    $db = mp_load_db_config($portal); $pdo = mp_connect($db);
    mp_emit(['action'=>'introspect'] + mp_snapshot($pdo, (string)$db['name']));
}
if ($sub === 'validate-manifest') {
    $path = mp_arg($argv, '--manifest');
    if ($path === null || !is_file($path) || is_link($path)) mp_fail('--manifest is required');
    try { $manifest = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { mp_fail('manifest is not valid JSON'); }
    if (!is_array($manifest)) mp_fail('manifest is not an object');
    foreach (['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'] as $key) {
        if (!array_key_exists($key, $manifest)) mp_fail("manifest missing key: $key");
    }
    if ($manifest['kind'] !== 'milepost-migration-package' || $manifest['schemaVersion'] !== '1.0.0') mp_fail('manifest identity mismatch');
    if ($manifest['migrationId'] !== MP_MIG_ID || $manifest['repoPath'] !== MP_MIG_REPO_PATH || $manifest['fileName'] !== basename(MP_MIG_REPO_PATH)) mp_fail('manifest migration identity mismatch');
    if (!preg_match('/^[0-9a-f]{40}$/D', (string)$manifest['targetSha'])) mp_fail('manifest targetSha is invalid');
    if ($manifest['fullSha256'] !== MP_MIG_FULL_SHA256 || $manifest['execSha256'] !== MP_MIG_EXEC_SHA256 || (string)$manifest['mode'] !== MP_MIG_MODE) mp_fail('manifest pin mismatch');
    if (!is_int($manifest['sizeBytes']) || $manifest['sizeBytes'] <= 0 || $manifest['sizeBytes'] > MP_MIG_MAX_BYTES) mp_fail('manifest sizeBytes is invalid');
    echo (string)$manifest['targetSha'], "\n"; exit(0);
}
if ($sub === 'backup-defaults') {
    $portal = mp_arg($argv, '--portal-root'); $out = mp_arg($argv, '--out');
    if ($portal === null || $portal === '' || $out === null || $out === '' || file_exists($out) || is_link($out)) mp_fail('backup defaults arguments are invalid');
    $db = mp_load_db_config($portal);
    $quote = static fn(string $value): string => '"' . str_replace(['\\','"'], ['\\\\','\\"'], $value) . '"';
    $lines = ['[client]','host=' . $quote((string)$db['host'])];
    if (!empty($db['port'])) $lines[] = 'port=' . (int)$db['port'];
    $lines[] = 'user=' . $quote((string)$db['user']); $lines[] = 'password=' . $quote((string)$db['pass']);
    $lines[] = '[mysqldump]'; $lines[] = 'host=' . $quote((string)$db['host']);
    if (!empty($db['port'])) $lines[] = 'port=' . (int)$db['port'];
    $lines[] = 'user=' . $quote((string)$db['user']); $lines[] = 'password=' . $quote((string)$db['pass']);
    $old = umask(0077); $ok = @file_put_contents($out, implode("\n", $lines) . "\n"); umask($old);
    if ($ok === false) mp_fail('could not write backup options file');
    @chmod($out, 0600); echo (string)$db['name'], "\n"; exit(0);
}
if ($sub === 'apply') {
    $portal = mp_arg($argv, '--portal-root'); $file = mp_arg($argv, '--migration-file');
    if ($portal === null || $portal === '' || $file === null || !is_file($file) || is_link($file)) mp_fail('apply arguments are invalid');
    $size = filesize($file);
    if (!is_int($size) || $size <= 0 || $size > MP_MIG_MAX_BYTES) mp_fail('migration payload size is invalid');
    $sql = file_get_contents($file);
    if (!is_string($sql) || mp_full_sha($sql) !== MP_MIG_FULL_SHA256 || mp_exec_section_sha($sql) !== MP_MIG_EXEC_SHA256) mp_fail('migration payload checksum mismatch: refused');
    $statements = mp_split_statements(mp_exec_section(str_replace(["\r\n", "\r"], "\n", $sql)));
    if (count($statements) !== 3) mp_fail('migration payload statement shape mismatch: refused');
    $db = mp_load_db_config($portal); $pdo = mp_connect($db); $schema = (string)$db['name'];
    if (!mp_table_exists($pdo, $schema, MP_MIG_PARENT_TABLE) || !mp_table_exists($pdo, $schema, 'users')) mp_fail('tenants/users prerequisites are absent');
    try { foreach ($statements as $statement) $pdo->exec($statement); }
    catch (Throwable $e) { mp_fail('migration execution failed'); }
    $snapshot = mp_snapshot($pdo, $schema);
    mp_emit(['action'=>'apply','ok'=>$snapshot['schema_ok']] + $snapshot);
}
mp_fail('unknown subcommand');
