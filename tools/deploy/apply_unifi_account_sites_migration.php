<?php
/** Checksum-pinned protected applier for additive UniFi account discovery tables. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!defined('MP_UNIFI_MIGRATION_LIBRARY_ONLY')) define('MP_UNIFI_MIGRATION_LIBRARY_ONLY', true);
require_once __DIR__ . '/apply_unifi_network_migration.php';

const MP_UNIFI_ACCOUNT_MIGRATION_ID = 'unifi_account_sites';
const MP_UNIFI_ACCOUNT_MIGRATION_PATH = 'portal/db/migrations/2026-09-25_unifi_account_sites.sql';
const MP_UNIFI_ACCOUNT_MIGRATION_SHA256 = '22c3e7fe2f065c7774bef1e3ec3746c4e9596dc2aba0b02d585a69f3ff56d24e';
const MP_UNIFI_ACCOUNT_MIGRATION_EXEC_SHA256 = 'f0c5034f2e41207f60ac1a88db8f44720ecad1715e008a26d93383e1b5ac2761';
const MP_UNIFI_ACCOUNT_MIGRATION_SIZE = 1825;
const MP_UNIFI_ACCOUNT_MIGRATION_LOCK = 'milepost:migration:unifi_account_sites';

function unifi_account_mig_fail(string $message): never
{
    fwrite(STDERR, "UniFi account migration: $message\n"); exit(1);
}

function unifi_account_mig_tables(): array { return ['unifi_account_site_maps', 'unifi_accounts']; }

function unifi_account_mig_payload_errors(string $sql): array
{
    $errors = [];
    $executable = strstr(str_replace(["\r\n", "\r"], "\n", $sql), 'SET NAMES utf8mb4;');
    if (strlen($sql) !== MP_UNIFI_ACCOUNT_MIGRATION_SIZE || hash('sha256', $sql) !== MP_UNIFI_ACCOUNT_MIGRATION_SHA256) $errors[] = 'payload hash or size mismatch';
    if (!is_string($executable) || hash('sha256', $executable) !== MP_UNIFI_ACCOUNT_MIGRATION_EXEC_SHA256) $errors[] = 'executable hash mismatch';
    $statements = unifi_mig_statements($sql);
    if (count($statements) !== 4 || unifi_mig_strip($statements[0] ?? '') !== 'SET NAMES utf8mb4'
        || unifi_mig_strip($statements[1] ?? '') !== "SET time_zone = '+00:00'") $errors[] = 'statement shape mismatch';
    $created = [];
    foreach (array_slice($statements, 2) as $statement) {
        if (preg_match('/^CREATE TABLE IF NOT EXISTS ([a-z_]+)\b/i', unifi_mig_strip($statement), $match) === 1) $created[] = $match[1];
    }
    sort($created);
    if ($created !== unifi_account_mig_tables()) $errors[] = 'table shape mismatch';
    $clean = (string)preg_replace('/\/\*[\s\S]*?\*\//', ' ', $sql);
    if (preg_match('/\b(?:DROP\s+TABLE|TRUNCATE\s+TABLE|RENAME\s+TABLE|DELETE\s+FROM|UPDATE\s+[a-z_]+\s+SET|INSERT\s+INTO|REPLACE\s+INTO|GRANT\s+|CREATE\s+(?:TRIGGER|EVENT))\b/i', $clean)) $errors[] = 'non-additive SQL detected';
    return $errors;
}

function unifi_account_mig_existing(PDO $pdo, string $db): array
{
    $st = $pdo->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema=? AND table_name IN ('unifi_accounts','unifi_account_site_maps') ORDER BY table_name");
    $st->execute([$db]); return array_column($st->fetchAll(), 'table_name');
}

function unifi_account_mig_verify(PDO $pdo, string $db): array
{
    $columns = [
        'unifi_accounts' => ['tenant_id','public_ref','key_enc','sites_json','revision','last_attempt_at','last_success_at','failure_code','created_by','updated_at'],
        'unifi_account_site_maps' => ['tenant_id','site_id','client_id','created_by','created_at'],
    ];
    $indexes = [
        'unifi_accounts' => ['PRIMARY','uq_unifi_account_ref','fk_unifi_account_user'],
        'unifi_account_site_maps' => ['PRIMARY','idx_unifi_account_site_client','fk_unifi_account_site_client','fk_unifi_account_site_user'],
    ];
    $fks = [
        'unifi_accounts' => ['fk_unifi_account_tenant','fk_unifi_account_user'],
        'unifi_account_site_maps' => ['fk_unifi_account_site_client','fk_unifi_account_site_tenant','fk_unifi_account_site_user'],
    ];
    $errors = [];
    foreach ($columns as $table => $expected) {
        $st = $pdo->prepare('SELECT engine,table_collation FROM information_schema.tables WHERE table_schema=? AND table_name=?');
        $st->execute([$db, $table]); $meta = $st->fetch();
        if (!$meta || strtoupper($meta['engine']) !== 'INNODB' || strtolower($meta['table_collation']) !== 'utf8mb4_bin') { $errors[] = "$table engine/collation drift"; continue; }
        $st = $pdo->prepare('SELECT column_name,column_type,is_nullable FROM information_schema.columns WHERE table_schema=? AND table_name=? ORDER BY ordinal_position');
        $st->execute([$db, $table]); $actualColumns = $st->fetchAll();
        if (array_column($actualColumns, 'column_name') !== $expected) $errors[] = "$table columns drift";
        $types = array_column($actualColumns, 'column_type', 'column_name');
        if ($table === 'unifi_accounts' && (($types['tenant_id'] ?? '') !== 'int unsigned'
            || ($types['key_enc'] ?? '') !== 'varbinary(2080)' || ($types['sites_json'] ?? '') !== 'json')) $errors[] = 'account critical type drift';
        if ($table === 'unifi_account_site_maps' && (($types['tenant_id'] ?? '') !== 'int unsigned'
            || ($types['site_id'] ?? '') !== 'varchar(64)' || ($types['client_id'] ?? '') !== 'int unsigned')) $errors[] = 'map critical type drift';
        $st = $pdo->prepare('SELECT DISTINCT index_name FROM information_schema.statistics WHERE table_schema=? AND table_name=?');
        $st->execute([$db, $table]); $actual = array_column($st->fetchAll(), 'index_name'); $wanted = $indexes[$table]; sort($actual); sort($wanted);
        if ($actual !== $wanted) $errors[] = "$table indexes drift";
        $st = $pdo->prepare("SELECT constraint_name FROM information_schema.table_constraints WHERE table_schema=? AND table_name=? AND constraint_type='FOREIGN KEY' ORDER BY constraint_name");
        $st->execute([$db, $table]); $actual = array_column($st->fetchAll(), 'constraint_name'); $wanted = $fks[$table]; sort($actual); sort($wanted);
        if ($actual !== $wanted) $errors[] = "$table foreign keys drift";
    }
    return array_values(array_unique($errors));
}

function unifi_account_mig_snapshot(PDO $pdo, string $db): array
{
    $legacy = unifi_mig_snapshot($pdo, $db);
    $prerequisite = ($legacy['schema_ok'] ?? false) === true && ($legacy['recovery_state'] ?? '') === 'S2';
    $existing = unifi_account_mig_existing($pdo, $db);
    $errors = $prerequisite ? [] : ['existing UniFi Network schema prerequisite is not exact'];
    $schema = false; $state = 'DRIFT'; $drift = true;
    if ($existing === [] && $prerequisite) { $state = 'S0'; $drift = false; }
    elseif ($existing === unifi_account_mig_tables() && $prerequisite) {
        $errors = unifi_account_mig_verify($pdo, $db);
        $schema = $errors === [];
        if ($schema) { $state = 'S2'; $drift = false; }
    } else $errors[] = 'UniFi account tables are partial or unexpectedly present';
    $rows = [];
    foreach (unifi_account_mig_tables() as $table) $rows[$table] = in_array($table, $existing, true) ? (int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn() : 0;
    return ['prerequisites_ok' => $prerequisite, 'table_exists' => count($existing) === 2,
        'schema_ok' => $schema, 'row_count' => array_sum($rows), 'row_counts' => $rows,
        'partial_create_ok' => false, 'recovery_state' => $state, 'drift' => $drift,
        'tables' => $existing, 'mismatches' => $errors];
}

function unifi_account_mig_manifest(string $file): string
{
    if (!is_file($file) || is_link($file)) unifi_account_mig_fail('--manifest is required');
    try { $manifest = json_decode((string)file_get_contents($file), true, 32, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { unifi_account_mig_fail('manifest is not valid JSON'); }
    $keys = ['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'];
    if (!is_array($manifest) || array_keys($manifest) !== $keys
        || ($manifest['kind'] ?? null) !== 'milepost-migration-package' || ($manifest['schemaVersion'] ?? null) !== '1.0.0'
        || ($manifest['migrationId'] ?? null) !== MP_UNIFI_ACCOUNT_MIGRATION_ID || ($manifest['repoPath'] ?? null) !== MP_UNIFI_ACCOUNT_MIGRATION_PATH
        || ($manifest['fileName'] ?? null) !== basename(MP_UNIFI_ACCOUNT_MIGRATION_PATH)
        || ($manifest['fullSha256'] ?? null) !== MP_UNIFI_ACCOUNT_MIGRATION_SHA256
        || ($manifest['execSha256'] ?? null) !== MP_UNIFI_ACCOUNT_MIGRATION_EXEC_SHA256
        || ($manifest['mode'] ?? null) !== '100644' || ($manifest['sizeBytes'] ?? null) !== MP_UNIFI_ACCOUNT_MIGRATION_SIZE
        || !is_string($manifest['targetSha'] ?? null) || preg_match('/^[0-9a-f]{40}$/D', $manifest['targetSha']) !== 1) unifi_account_mig_fail('manifest values mismatch');
    return $manifest['targetSha'];
}

/** One lock, one pristine S0 transition. A second apply is refused even though SQL uses IF NOT EXISTS. */
function unifi_account_mig_apply(PDO $pdo, string $db, string $sql): array
{
    if (unifi_account_mig_payload_errors($sql) !== []) throw new DomainException('migration payload mismatch');
    $lock = $pdo->prepare('SELECT GET_LOCK(?,10)'); $lock->execute([MP_UNIFI_ACCOUNT_MIGRATION_LOCK]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('migration lock unavailable');
    try {
        $before = unifi_account_mig_snapshot($pdo, $db);
        if ($before['recovery_state'] !== 'S0' || $before['drift']) throw new RuntimeException('pristine S0 prerequisite failed');
        foreach (unifi_mig_statements($sql) as $statement) $pdo->exec($statement);
        $after = unifi_account_mig_snapshot($pdo, $db);
        if (!$after['schema_ok'] || $after['recovery_state'] !== 'S2' || $after['row_count'] !== 0) throw new RuntimeException('exact empty postflight failed');
        return $after;
    } finally {
        $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $unlock->execute([MP_UNIFI_ACCOUNT_MIGRATION_LOCK]);
    }
}

if (defined('MP_UNIFI_ACCOUNT_MIGRATION_LIBRARY_ONLY')) return;
$args = $_SERVER['argv'] ?? []; $command = (string)($args[1] ?? '');
if ($command === 'validate-manifest') {
    $file = unifi_mig_arg($args, '--manifest'); if ($file === null) unifi_account_mig_fail('--manifest is required');
    echo unifi_account_mig_manifest($file), "\n"; exit(0);
}
$root = unifi_mig_arg($args, '--portal-root'); if ($root === null || $root === '') unifi_account_mig_fail('--portal-root is required');
$config = unifi_mig_config($root);
if ($command === 'backup-defaults') {
    $out = unifi_mig_arg($args, '--out'); if ($out === null) unifi_account_mig_fail('--out is required');
    echo unifi_mig_backup($config, $out), "\n"; exit(0);
}
$pdo = unifi_mig_connect($config);
if ($command === 'introspect' || $command === 'plan') unifi_mig_emit(['action' => $command] + unifi_account_mig_snapshot($pdo, $config['name']));
if ($command === 'verify') {
    $snapshot = unifi_account_mig_snapshot($pdo, $config['name']);
    if (!$snapshot['schema_ok']) unifi_account_mig_fail('schema verification failed');
    unifi_mig_emit(['action' => 'verify', 'ok' => true] + $snapshot);
}
if ($command !== 'apply') unifi_account_mig_fail('unknown subcommand');
$file = unifi_mig_arg($args, '--migration-file');
if ($file === null || !is_file($file) || is_link($file)) unifi_account_mig_fail('exact migration file is required');
$sql = file_get_contents($file);
if (!is_string($sql)) unifi_account_mig_fail('migration payload mismatch');
try {
    $after = unifi_account_mig_apply($pdo, $config['name'], $sql);
    unifi_mig_emit(['action' => 'apply', 'ok' => true] + $after);
} catch (Throwable $e) {
    unifi_account_mig_fail('apply refused or postflight failed; retain verified backup and review manually');
}
