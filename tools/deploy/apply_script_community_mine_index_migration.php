<?php
/** Protected CLI applier/verifier for the dark Script Community Mine publisher index. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/script_community_mine_index_migration_contract.php';

function scmi_applier_fail(string $reason): never
{
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}

function scmi_applier_emit(array $value): never
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function scmi_applier_arg(array $argv, string $name): ?string
{
    $index = array_search($name, $argv, true);
    return $index === false || !isset($argv[$index + 1]) ? null : (string)$argv[$index + 1];
}

/** @return array<string,mixed> */
function scmi_applier_db_config(string $portalRoot): array
{
    $path = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($path)) scmi_applier_fail('config.php not found under the portal root');
    try { $config = require $path; }
    catch (Throwable $e) { scmi_applier_fail('config.php could not be loaded'); }
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        scmi_applier_fail('config.php has no db section');
    }
    foreach (['host', 'name', 'user', 'pass'] as $key) {
        if (!array_key_exists($key, $config['db'])) scmi_applier_fail('config.php db section is incomplete');
    }
    return $config['db'];
}

function scmi_applier_connect(array $db): PDO
{
    $port = !empty($db['port']) ? ';port=' . (int)$db['port'] : '';
    $charset = $db['charset'] ?? 'utf8mb4';
    try {
        $pdo = new PDO(
            "mysql:host={$db['host']}{$port};dbname={$db['name']};charset={$charset}",
            (string)$db['user'],
            (string)$db['pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        $pdo->exec("SET time_zone = '+00:00'");
        scmi_bound_metadata_lock_wait($pdo);
        return $pdo;
    } catch (Throwable $e) {
        scmi_applier_fail('database connection failed');
    }
}

function scmi_applier_validate_manifest(string $path): string
{
    if (!is_file($path) || is_link($path)) scmi_applier_fail('--manifest is required');
    try {
        $manifest = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        scmi_applier_fail('manifest is not valid JSON');
    }
    if (!is_array($manifest) || scmi_manifest_errors($manifest) !== []) {
        scmi_applier_fail('manifest values mismatch');
    }
    return $manifest['targetSha'];
}

function scmi_applier_write_backup_config(array $db, string $out): string
{
    if ($out === '' || file_exists($out) || is_link($out)) {
        scmi_applier_fail('backup defaults arguments are invalid');
    }
    $quote = static fn(string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    $passwordKey = 'pass' . 'word=';
    $lines = ['[client]', 'host=' . $quote((string)$db['host'])];
    if (!empty($db['port'])) $lines[] = 'port=' . (int)$db['port'];
    $lines[] = 'user=' . $quote((string)$db['user']);
    $lines[] = $passwordKey . $quote((string)$db['pass']);
    $lines[] = '[mysqldump]';
    $lines[] = 'host=' . $quote((string)$db['host']);
    if (!empty($db['port'])) $lines[] = 'port=' . (int)$db['port'];
    $lines[] = 'user=' . $quote((string)$db['user']);
    $lines[] = $passwordKey . $quote((string)$db['pass']);
    $old = umask(0077);
    $ok = @file_put_contents($out, implode("\n", $lines) . "\n");
    umask($old);
    if ($ok === false) scmi_applier_fail('could not write backup options file');
    @chmod($out, 0600);
    return (string)$db['name'];
}

if (defined('MP_SCMI_APPLIER_LIBRARY_ONLY')) return;

$argv = $_SERVER['argv'] ?? [];
$sub = (string)($argv[1] ?? '');

if ($sub === 'validate-manifest') {
    $path = scmi_applier_arg($argv, '--manifest');
    if ($path === null) scmi_applier_fail('--manifest is required');
    echo scmi_applier_validate_manifest($path), "\n";
    exit(0);
}

if ($sub === 'introspect' || $sub === 'plan') {
    $portal = scmi_applier_arg($argv, '--portal-root');
    if ($portal === null || $portal === '') scmi_applier_fail('--portal-root is required');
    $db = scmi_applier_db_config($portal);
    $pdo = scmi_applier_connect($db);
    try {
        $snapshot = scmi_migration_snapshot($pdo, (string)$db['name']);
        $prerequisiteMismatches = ($snapshot['foundation_schema_ok'] ?? false) === true
            && ($snapshot['drift'] ?? true) === false
            ? []
            : (array)($snapshot['mismatches'] ?? []);
    } catch (Throwable $e) {
        scmi_applier_fail('database introspection failed');
    }
    scmi_applier_emit([
        'action' => $sub === 'plan' ? 'plan' : 'introspect',
        'prerequisites_ok' => $prerequisiteMismatches === [],
        'prerequisite_mismatches' => $prerequisiteMismatches,
    ] + $snapshot);
}

if ($sub === 'backup-defaults' || $sub === 'backup-config') {
    $portal = scmi_applier_arg($argv, '--portal-root');
    $out = scmi_applier_arg($argv, '--out');
    if ($portal === null || $portal === '' || $out === null) {
        scmi_applier_fail('backup defaults arguments are invalid');
    }
    $db = scmi_applier_db_config($portal);
    echo scmi_applier_write_backup_config($db, $out), "\n";
    exit(0);
}

if ($sub === 'apply') {
    $portal = scmi_applier_arg($argv, '--portal-root');
    $file = scmi_applier_arg($argv, '--migration-file');
    if ($portal === null || $portal === '' || $file === null || !is_file($file) || is_link($file)) {
        scmi_applier_fail('apply arguments are invalid');
    }
    $size = filesize($file);
    if (!is_int($size) || $size <= 0 || $size > MP_SCMI_MIGRATION_MAX_BYTES) {
        scmi_applier_fail('migration payload size is invalid: refused');
    }
    $sql = file_get_contents($file);
    if (!is_string($sql) || scmi_payload_errors($sql, true) !== []) {
        scmi_applier_fail('migration payload checksum or statement shape mismatch: refused');
    }
    $statements = scmi_split_statements(scmi_exec_section($sql));
    $db = scmi_applier_db_config($portal);
    $pdo = scmi_applier_connect($db);
    try { $locked = scmi_migration_lock($pdo); }
    catch (Throwable $e) { scmi_applier_fail('migration advisory lock could not be acquired'); }
    if (!$locked) scmi_applier_fail('migration advisory lock is already held: refused');

    try {
        $result = scmi_apply_statements($pdo, (string)$db['name'], $statements);
        scmi_migration_unlock($pdo);
        scmi_applier_emit([
            'action' => 'apply',
            'ok' => true,
            'resumed_from' => $result['resumed_from'],
        ] + $result['post']);
    } catch (Throwable $e) {
        scmi_migration_unlock($pdo);
        if ($e->getMessage() === 'existing final schema') {
            scmi_applier_fail('Mine publisher index is already exact; protected receipt verification is required');
        }
        if ($e->getMessage() === 'existing object drift') {
            scmi_applier_fail('Script Community foundation or Mine publisher index is drifted: refused');
        }
        if (str_contains($e->getMessage(), 'post-apply exact schema or row-preservation verification failed')) {
            scmi_applier_fail($e->getMessage());
        }
        scmi_applier_fail('migration execution failed');
    }
}

scmi_applier_fail('unknown subcommand');
