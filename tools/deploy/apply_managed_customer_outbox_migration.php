<?php
/** Protected applier/verifier for the managed-customer clients extension and durable outbox. CLI only. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/managed_customer_outbox_migration_contract.php';

function mco_applier_fail(string $reason): never
{
    fwrite(STDERR, "migration applier: $reason\n");
    exit(1);
}

function mco_applier_emit(array $value): never
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

function mco_applier_arg(array $argv, string $name): ?string
{
    $index = array_search($name, $argv, true);
    return $index === false || !isset($argv[$index + 1]) ? null : (string)$argv[$index + 1];
}

/** @return array<string,mixed> */
function mco_applier_db_config(string $portalRoot): array
{
    $path = rtrim($portalRoot, '/\\') . '/config/config.php';
    if (!is_file($path)) mco_applier_fail('config.php not found under the portal root');
    try { $config = require $path; }
    catch (Throwable $e) { mco_applier_fail('config.php could not be loaded'); }
    if (!is_array($config) || !isset($config['db']) || !is_array($config['db'])) {
        mco_applier_fail('config.php has no db section');
    }
    foreach (['host', 'name', 'user', 'pass'] as $key) {
        if (!array_key_exists($key, $config['db'])) mco_applier_fail('config.php db section is incomplete');
    }
    if (!is_string($config['db']['name']) || preg_match('/^[A-Za-z0-9_]{1,64}$/D', $config['db']['name']) !== 1) {
        mco_applier_fail('config.php database name is invalid');
    }
    return $config['db'];
}

function mco_applier_connect(array $db): PDO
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
        mco_applier_fail('database connection failed');
    }
}

function mco_applier_validate_manifest(string $path): string
{
    if (!is_file($path) || is_link($path)) mco_applier_fail('--manifest is required');
    try {
        $manifest = json_decode((string)file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        mco_applier_fail('manifest is not valid JSON');
    }
    $keys = ['kind', 'schemaVersion', 'migrationId', 'targetSha', 'repoPath', 'fileName',
        'fullSha256', 'execSha256', 'mode', 'sizeBytes'];
    if (!is_array($manifest) || array_keys($manifest) !== $keys) {
        mco_applier_fail('manifest key set or order mismatch');
    }
    if ($manifest['kind'] !== 'milepost-migration-package'
        || $manifest['schemaVersion'] !== '1.0.0'
        || $manifest['migrationId'] !== MP_MCO_MIGRATION_ID
        || $manifest['repoPath'] !== MP_MCO_MIGRATION_REPO_PATH
        || $manifest['fileName'] !== basename(MP_MCO_MIGRATION_REPO_PATH)
        || $manifest['fullSha256'] !== MP_MCO_MIGRATION_FULL_SHA256
        || $manifest['execSha256'] !== MP_MCO_MIGRATION_EXEC_SHA256
        || $manifest['mode'] !== MP_MCO_MIGRATION_MODE
        || $manifest['sizeBytes'] !== MP_MCO_MIGRATION_SIZE_BYTES
        || !is_string($manifest['targetSha'])
        || preg_match('/^[0-9a-f]{40}$/D', $manifest['targetSha']) !== 1) {
        mco_applier_fail('manifest values mismatch');
    }
    return $manifest['targetSha'];
}

function mco_applier_write_backup_config(array $db, string $out): string
{
    if ($out === '' || file_exists($out) || is_link($out)) {
        mco_applier_fail('backup defaults arguments are invalid');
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
    if ($ok === false) mco_applier_fail('could not write backup options file');
    @chmod($out, 0600);
    return (string)$db['name'];
}

if (defined('MP_MCO_APPLIER_LIBRARY_ONLY')) return;

$argv = $_SERVER['argv'] ?? [];
$sub = (string)($argv[1] ?? '');

if ($sub === 'validate-manifest') {
    $path = mco_applier_arg($argv, '--manifest');
    if ($path === null) mco_applier_fail('--manifest is required');
    echo mco_applier_validate_manifest($path), "\n";
    exit(0);
}

if ($sub === 'introspect' || $sub === 'plan') {
    $portal = mco_applier_arg($argv, '--portal-root');
    if ($portal === null || $portal === '') mco_applier_fail('--portal-root is required');
    $db = mco_applier_db_config($portal);
    $pdo = mco_applier_connect($db);
    try { $snapshot = mco_migration_snapshot($pdo, (string)$db['name']); }
    catch (Throwable $e) { mco_applier_fail('database introspection failed'); }
    mco_applier_emit(['action' => $sub === 'plan' ? 'plan' : 'introspect'] + $snapshot);
}

if ($sub === 'backup-defaults' || $sub === 'backup-config') {
    $portal = mco_applier_arg($argv, '--portal-root');
    $out = mco_applier_arg($argv, '--out');
    if ($portal === null || $portal === '' || $out === null) {
        mco_applier_fail('backup defaults arguments are invalid');
    }
    $db = mco_applier_db_config($portal);
    echo mco_applier_write_backup_config($db, $out), "\n";
    exit(0);
}

if ($sub === 'apply') {
    $portal = mco_applier_arg($argv, '--portal-root');
    $file = mco_applier_arg($argv, '--migration-file');
    if ($portal === null || $portal === '' || $file === null || !is_file($file) || is_link($file)) {
        mco_applier_fail('apply arguments are invalid');
    }
    $sql = file_get_contents($file);
    if (!is_string($sql) || mco_payload_errors($sql, true) !== []) {
        mco_applier_fail('migration payload checksum, size, or statement shape mismatch: refused');
    }
    $statements = mco_split_statements(mco_exec_section($sql));
    $db = mco_applier_db_config($portal);
    $pdo = mco_applier_connect($db);
    try { $locked = mco_migration_lock($pdo); }
    catch (Throwable $e) { mco_applier_fail('migration advisory lock could not be acquired'); }
    if (!$locked) mco_applier_fail('migration advisory lock is already held: refused');
    try {
        $result = mco_apply_statements($pdo, (string)$db['name'], $statements);
        mco_migration_unlock($pdo);
        mco_applier_emit(['action' => 'apply', 'ok' => true] + $result['post']);
    } catch (Throwable $e) {
        mco_migration_unlock($pdo);
        if ($e->getMessage() === 'existing final schema') {
            mco_applier_fail('managed-customer S2 is already exact; protected receipt verification is required');
        }
        if ($e->getMessage() === 'existing object drift' || $e->getMessage() === 'invalid pre-state') {
            mco_applier_fail('managed-customer objects are not the exact S0 or empty resumable S1 state');
        }
        if ($e->getMessage() === 'post-alter S1 checkpoint verification failed') {
            mco_applier_fail('post-alter S1 checkpoint verification failed; original backup must be retained');
        }
        if ($e->getMessage() === 'post-apply exact empty S2 verification failed') {
            mco_applier_fail('post-apply exact empty S2 verification failed; original backup must be retained');
        }
        mco_applier_fail('migration execution failed');
    }
}

mco_applier_fail('unknown subcommand');
