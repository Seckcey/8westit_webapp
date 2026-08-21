<?php
/** Protected CLI applier/verifier for the additive, no-backfill script-catalog provenance ALTER. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/script_catalog_provenance_migration_contract.php';

function scp_applier_fail(string $reason): never
{
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}

function scp_applier_emit(array $value): never
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function scp_applier_arg(array $argv, string $name): ?string
{
    $index = array_search($name, $argv, true);
    return $index === false || !isset($argv[$index + 1]) ? null : (string)$argv[$index + 1];
}

/** @return array<string,mixed> */
function scp_applier_db_config(string $portalRoot): array
{
    $path = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($path)) scp_applier_fail('config.php not found under the portal root');
    try { $config = require $path; }
    catch (Throwable $e) { scp_applier_fail('config.php could not be loaded'); }
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        scp_applier_fail('config.php has no db section');
    }
    foreach (['host', 'name', 'user', 'pass'] as $key) {
        if (!array_key_exists($key, $config['db'])) scp_applier_fail('config.php db section is incomplete');
    }
    return $config['db'];
}

function scp_applier_connect(array $db): PDO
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
        return $pdo;
    } catch (Throwable $e) {
        scp_applier_fail('database connection failed');
    }
}

function scp_applier_validate_manifest(string $path): string
{
    if (!is_file($path) || is_link($path)) scp_applier_fail('--manifest is required');
    try {
        $manifest = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        scp_applier_fail('manifest is not valid JSON');
    }
    $keys = ['kind', 'schemaVersion', 'migrationId', 'targetSha', 'repoPath', 'fileName',
        'fullSha256', 'execSha256', 'mode', 'sizeBytes'];
    if (!is_array($manifest) || array_keys($manifest) !== $keys) {
        scp_applier_fail('manifest key set or order mismatch');
    }
    if ($manifest['kind'] !== 'milepost-migration-package'
        || $manifest['schemaVersion'] !== '1.0.0'
        || $manifest['migrationId'] !== MP_SCP_MIGRATION_ID
        || $manifest['repoPath'] !== MP_SCP_MIGRATION_REPO_PATH
        || $manifest['fileName'] !== basename(MP_SCP_MIGRATION_REPO_PATH)
        || $manifest['fullSha256'] !== MP_SCP_MIGRATION_FULL_SHA256
        || $manifest['execSha256'] !== MP_SCP_MIGRATION_EXEC_SHA256
        || $manifest['mode'] !== MP_SCP_MIGRATION_MODE
        || $manifest['sizeBytes'] !== MP_SCP_MIGRATION_SIZE_BYTES
        || !is_string($manifest['targetSha'])
        || preg_match('/^[0-9a-f]{40}$/D', $manifest['targetSha']) !== 1) {
        scp_applier_fail('manifest values mismatch');
    }
    return $manifest['targetSha'];
}

function scp_applier_write_backup_config(array $db, string $out): string
{
    if ($out === '' || file_exists($out) || is_link($out)) {
        scp_applier_fail('backup defaults arguments are invalid');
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
    if ($ok === false) scp_applier_fail('could not write backup options file');
    @chmod($out, 0600);
    return (string)$db['name'];
}

if (defined('MP_SCP_APPLIER_LIBRARY_ONLY')) return;

$argv = $_SERVER['argv'] ?? [];
$sub = (string)($argv[1] ?? '');

if ($sub === 'validate-manifest') {
    $path = scp_applier_arg($argv, '--manifest');
    if ($path === null) scp_applier_fail('--manifest is required');
    echo scp_applier_validate_manifest($path), "\n";
    exit(0);
}

if ($sub === 'introspect' || $sub === 'plan') {
    $portal = scp_applier_arg($argv, '--portal-root');
    if ($portal === null || $portal === '') scp_applier_fail('--portal-root is required');
    $db = scp_applier_db_config($portal);
    $pdo = scp_applier_connect($db);
    try {
        $prerequisiteMismatches = scp_prerequisite_mismatches($pdo, (string)$db['name']);
        $snapshot = scp_migration_snapshot($pdo, (string)$db['name']);
    } catch (Throwable $e) {
        scp_applier_fail('database introspection failed');
    }
    scp_applier_emit([
        'action' => $sub === 'plan' ? 'plan' : 'introspect',
        'prerequisites_ok' => $prerequisiteMismatches === [],
        'prerequisite_mismatches' => $prerequisiteMismatches,
    ] + $snapshot);
}

if ($sub === 'backup-defaults' || $sub === 'backup-config') {
    $portal = scp_applier_arg($argv, '--portal-root');
    $out = scp_applier_arg($argv, '--out');
    if ($portal === null || $portal === '' || $out === null) {
        scp_applier_fail('backup defaults arguments are invalid');
    }
    $db = scp_applier_db_config($portal);
    echo scp_applier_write_backup_config($db, $out), "\n";
    exit(0);
}

if ($sub === 'apply') {
    $portal = scp_applier_arg($argv, '--portal-root');
    $file = scp_applier_arg($argv, '--migration-file');
    if ($portal === null || $portal === '' || $file === null || !is_file($file) || is_link($file)) {
        scp_applier_fail('apply arguments are invalid');
    }
    $size = filesize($file);
    if (!is_int($size) || $size <= 0 || $size > MP_SCP_MIGRATION_MAX_BYTES) {
        scp_applier_fail('migration payload size is invalid: refused');
    }
    $sql = file_get_contents($file);
    if (!is_string($sql) || scp_payload_errors($sql, true) !== []) {
        scp_applier_fail('migration payload checksum or statement shape mismatch: refused');
    }
    $statements = scp_split_statements(scp_exec_section($sql));
    $db = scp_applier_db_config($portal);
    $pdo = scp_applier_connect($db);
    try { $locked = scp_migration_lock($pdo); }
    catch (Throwable $e) { scp_applier_fail('migration advisory lock could not be acquired'); }
    if (!$locked) scp_applier_fail('migration advisory lock is already held: refused');

    try {
        $result = scp_apply_statements($pdo, (string)$db['name'], $statements);
        scp_migration_unlock($pdo);
        scp_applier_emit(['action' => 'apply', 'ok' => true] + $result['post']);
    } catch (Throwable $e) {
        scp_migration_unlock($pdo);
        if (str_starts_with($e->getMessage(), 'incompatible prerequisite ')) {
            scp_applier_fail($e->getMessage() . ' - repair the scripts tenancy foundation first');
        }
        if ($e->getMessage() === 'existing final schema') {
            scp_applier_fail('provenance schema is already exact; protected receipt verification is required');
        }
        if ($e->getMessage() === 'existing object drift' || $e->getMessage() === 'existing partial objects') {
            scp_applier_fail('existing script catalog provenance objects are partial or drifted: refused');
        }
        if ($e->getMessage() === 'post-apply exact empty schema verification failed') {
            scp_applier_fail('post-apply exact empty schema verification failed');
        }
        scp_applier_fail('migration execution failed');
    }
}

scp_applier_fail('unknown subcommand');
