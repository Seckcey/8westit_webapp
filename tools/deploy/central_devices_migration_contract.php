<?php
/** Exact additive Central account binding migration contract. Reuses frozen schema inspection helpers. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';

const MP_CDV_MIGRATION_ID = 'central_devices';
const MP_CDV_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-22_central_device_accounts.sql';
const MP_CDV_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_CDV_MIGRATION_FULL_SHA256 = 'cf883ab275af02bf2b03889eb87aac9ff54e11df939c26dd323761b8eca11677';
const MP_CDV_MIGRATION_EXEC_SHA256 = 'a9b20fd5a5ba801b82044b13d19912784cef8c5375b77e21326c0a062f34a4a4';
const MP_CDV_MIGRATION_MODE = '100644';
const MP_CDV_MIGRATION_SIZE_BYTES = 965;
const MP_CDV_MIGRATION_MAX_BYTES = 65536;
const MP_CDV_MIGRATION_LOCK = 'milepost:migration:central_devices';
const MP_CDV_APPLY_CONFIRMATION = 'APPLY MILEPOST CENTRAL DEVICES MIGRATION';
const MP_CDV_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST CENTRAL DEVICES TOOLS FOR ';

function cdv_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function cdv_exec_section(string $sql): string { return wd_exec_section($sql); }
function cdv_split_statements(string $sql): array { return wd_split_statements($sql); }

function cdv_payload_shape_ok(array $statements): bool
{
    if (count($statements)!==3 || $statements[0]!=='SET NAMES utf8mb4'
        || $statements[1]!=="SET time_zone = '+00:00'") return false;
    foreach (['central_device_accounts'] as $i=>$table) {
        $body=wd_strip_comments($statements[$i+2]);
        if (!preg_match('/^CREATE TABLE IF NOT EXISTS '.$table.'\b/',$body)
            || preg_match('/\b(?:ALTER\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|TRIGGER|EVENT|PROCEDURE|GRANT|REVOKE)\b/i',$body)) return false;
    }
    return true;
}

function cdv_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source = $requireExactBytes ? $sql : cdv_normalize_sql($sql);
    $errors = [];
    if ($requireExactBytes && strlen($sql) !== MP_CDV_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_CDV_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_CDV_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_CDV_MIGRATION_EXEC_SHA256, hash('sha256', cdv_exec_section($source)))) $errors[] = 'executable payload hash mismatch';
    if (!cdv_payload_shape_ok(cdv_split_statements(cdv_exec_section($source)))) $errors[] = 'ordered session pins and one additive account binding table required';
    return $errors;
}

function cdv_expected_tables(string $schema): array
{
    $tables=['central_device_accounts'=>[
      'columns'=>[
        'account_ref'=>wd_column('char(36)',false,null,'','ascii_bin'),
        'tenant_id'=>wd_column('bigint unsigned',false,null,'',''),
        'client_id'=>wd_column('int unsigned',false,null,'',''),
        'customer_id'=>wd_column('char(36)',false,null,'','ascii_bin'),
        'owner_sub'=>wd_column('varchar(64)',false,null,'','ascii_bin'),
        'id_tenant_id'=>wd_column('varchar(19)',false,null,'','ascii_bin'),
        'binding_version'=>wd_column('int unsigned',false,'1','',''),
        'enabled'=>wd_column('tinyint(1)',false,'0','',''),
      ],
      'indexes'=>[
        'PRIMARY'=>wd_index(['account_ref'],true),
        'uq_central_owner'=>wd_index(['owner_sub','id_tenant_id'],true),
        'uq_central_customer'=>wd_index(['tenant_id','customer_id'],true),
        'idx_central_client'=>wd_index(['tenant_id','client_id'],false),
      ],
      'foreign_keys'=>[],
    ]];
    ksort($tables['central_device_accounts']['indexes']);
    return $tables;
}
function cdv_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=[];
    foreach (['tenants','clients'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $mismatches=[]; $exists=0; $rows=0;
    foreach (cdv_expected_tables($schema) as $table=>$expected) {
        $actual=wd_table_signature($pdo,$schema,$table);
        if (!$actual['exists']) continue;
        $exists++; $rows+=wd_table_count($pdo,$table,true);
        foreach (wd_table_mismatches($actual,$expected['columns'],$expected['indexes'],$expected['foreign_keys']) as $error) $mismatches[]=$table.': '.$error;
    }
    if ($exists!==0 && $exists!==1) $mismatches[]='partial schema requires operator recovery';
    $state=$prerequisites===[] && $mismatches===[] ? ($exists===1?'S2':'S0') : 'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists>0,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],
        'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function cdv_apply_statements(PDO $pdo,string $schema,array $statements): array
{
    if (!cdv_payload_shape_ok($statements) || $pdo->inTransaction()) throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]);
    $pre=cdv_migration_snapshot($pdo,$schema);
    if ($pre['recovery_state']==='S2') throw new UnexpectedValueException('existing final schema');
    if ($pre['recovery_state']!=='S0') throw new UnexpectedValueException('existing object drift');
    foreach (array_slice($statements,2) as $statement) $pdo->exec($statement);
    $post=cdv_migration_snapshot($pdo,$schema);
    if (!$post['schema_ok'] || $post['row_count']!==0) throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}

function cdv_migration_lock(PDO $pdo): bool
{
    $s=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $s->execute([MP_CDV_MIGRATION_LOCK]) && (int)$s->fetchColumn()===1;
}
function cdv_migration_unlock(PDO $pdo): void
{
    try { $s=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $s->execute([MP_CDV_MIGRATION_LOCK]); } catch (Throwable) { }
}

function cdv_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CDV_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_CDV_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_CDV_MIGRATION_REPO_PATH),'fullSha256'=>MP_CDV_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_CDV_MIGRATION_EXEC_SHA256,'mode'=>MP_CDV_MIGRATION_MODE,'sizeBytes'=>MP_CDV_MIGRATION_SIZE_BYTES];
    return $manifest === $expected && is_string($manifest['targetSha'] ?? null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
