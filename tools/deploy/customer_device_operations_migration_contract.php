<?php
/** Exact additive customer device operation contract; existing data is never rewritten. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';

const MP_CDO_MIGRATION_ID = 'customer_device_operations';
const MP_CDO_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-10-03_customer_device_operations.sql';
const MP_CDO_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_CDO_MIGRATION_FULL_SHA256 = 'febe63b9ad1b183fcf56b7c6cacb7b4133454e4d6ba935f7d5af06aa3ef8a77f';
const MP_CDO_MIGRATION_EXEC_SHA256 = '58259f5237b75929a28639a2686140a1b22af7bfd5c12bd313d1d01fa0b6778b';
const MP_CDO_MIGRATION_MODE = '100644';
const MP_CDO_MIGRATION_SIZE_BYTES = 2969;
const MP_CDO_MIGRATION_MAX_BYTES = 65536;
const MP_CDO_CATALOG_SHA256 = '42772caaaed0a56ff7ae5c6a35caca253ebeb34dcefe5a3831c231e42adfdb61';
const MP_CDO_MIGRATION_LOCK = 'milepost:migration:customer_device_operations';
const MP_CDO_APPLY_CONFIRMATION = 'APPLY MILEPOST CUSTOMER DEVICE OPERATIONS MIGRATION';
const MP_CDO_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST CUSTOMER DEVICE OPERATIONS TOOLS FOR ';

function cdo_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function cdo_exec_section(string $sql): string { return wd_exec_section($sql); }
function cdo_split_statements(string $sql): array { return wd_split_statements($sql); }

function cdo_payload_shape_ok(array $statements): bool
{
    return count($statements)===3 && $statements[0]==='SET NAMES utf8mb4'
        && $statements[1]==="SET time_zone = '+00:00'"
        && preg_match('/^CREATE TABLE IF NOT EXISTS customer_device_operations\b/',$statements[2])===1
        && preg_match('/\b(?:ALTER\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|TRIGGER|EVENT|PROCEDURE|GRANT|REVOKE)\b/i',$statements[2])!==1;
}

function cdo_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source=$requireExactBytes ? $sql : cdo_normalize_sql($sql); $errors=[];
    if ($requireExactBytes && strlen($sql)!==MP_CDO_MIGRATION_SIZE_BYTES) $errors[]='full payload size mismatch';
    if (strlen($source)>MP_CDO_MIGRATION_MAX_BYTES) $errors[]='full payload exceeds maximum size';
    if (!hash_equals(MP_CDO_MIGRATION_FULL_SHA256,hash('sha256',$source))) $errors[]='full payload hash mismatch';
    if (!hash_equals(MP_CDO_MIGRATION_EXEC_SHA256,hash('sha256',cdo_exec_section($source)))) $errors[]='executable payload hash mismatch';
    if (!cdo_payload_shape_ok(cdo_split_statements(cdo_exec_section($source)))) $errors[]='two session pins and one additive operation table required';
    return $errors;
}

function cdo_expected_tables(string $schema): array
{
    $json=file_get_contents(__DIR__.'/customer_device_operations_migration_catalog.json');
    if (!is_string($json) || !hash_equals(MP_CDO_CATALOG_SHA256,hash('sha256',$json))) throw new RuntimeException('Device operation schema catalog failed its integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}

/** Include CHECK expressions, not just their names: weakened expiry/role guards are drift. */
function cdo_table_signature(PDO $pdo,string $schema): array
{
    $s=wd_table_signature($pdo,$schema,'customer_device_operations');
    if (!$s['exists']) return $s;
    $q=$pdo->prepare("SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE,tc.ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc
        JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
        WHERE tc.TABLE_SCHEMA=? AND tc.TABLE_NAME='customer_device_operations' AND tc.CONSTRAINT_TYPE='CHECK' ORDER BY tc.CONSTRAINT_NAME");
    $q->execute([$schema]); $s['checks']=[];
    foreach($q->fetchAll() as $row) $s['checks'][$row['CONSTRAINT_NAME']]=['enforced'=>$row['ENFORCED']==='YES','clause'=>$row['CHECK_CLAUSE']];
    return $s;
}

function cdo_migration_snapshot(PDO $pdo,string $schema): array
{
    $prerequisites=[];
    foreach(['tenants','clients','agents'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $actual=cdo_table_signature($pdo,$schema); $mismatches=[]; $rows=0;
    if ($actual['exists']) {
        $expected=cdo_expected_tables($schema)['customer_device_operations'];
        foreach(['meta','columns','indexes','foreign_keys','checks','triggers'] as $field) {
            if (($actual[$field]??null)!==($expected[$field]??null)) $mismatches[]=$field.' mismatch';
        }
        $rows=wd_table_count($pdo,'customer_device_operations',true);
    }
    $state=$prerequisites===[] && $mismatches===[] ? ($actual['exists']?'S2':'S0') : 'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$actual['exists'],'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}

function cdo_apply_statements(PDO $pdo,string $schema,array $statements): array
{
    if (!cdo_payload_shape_ok($statements) || $pdo->inTransaction()) throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]); $pre=cdo_migration_snapshot($pdo,$schema);
    if ($pre['recovery_state']==='S2') throw new UnexpectedValueException('existing final schema');
    if ($pre['recovery_state']!=='S0') throw new UnexpectedValueException('existing object drift');
    $pdo->exec($statements[2]); $post=cdo_migration_snapshot($pdo,$schema);
    if (!$post['schema_ok'] || $post['row_count']!==0) throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}

function cdo_migration_lock(PDO $pdo): bool
{
    $q=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $q->execute([MP_CDO_MIGRATION_LOCK]) && (int)$q->fetchColumn()===1;
}
function cdo_migration_unlock(PDO $pdo): void
{
    try { $q=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([MP_CDO_MIGRATION_LOCK]); } catch (Throwable) { }
}

function cdo_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CDO_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_CDO_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_CDO_MIGRATION_REPO_PATH),'fullSha256'=>MP_CDO_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_CDO_MIGRATION_EXEC_SHA256,'mode'=>MP_CDO_MIGRATION_MODE,'sizeBytes'=>MP_CDO_MIGRATION_SIZE_BYTES];
    return $manifest===$expected && is_string($manifest['targetSha']??null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
