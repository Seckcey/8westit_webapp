<?php
/** Exact additive customer enrollment grant contract; existing data is never rewritten. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';

const MP_CPE_MIGRATION_ID = 'customer_portal_enrollments';
const MP_CPE_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-10-03_customer_portal_enrollments.sql';
const MP_CPE_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_CPE_MIGRATION_FULL_SHA256 = '5d9d806302aa1686fc939c378986e1ae5b90943170890c87d281dbbdcc74ad26';
const MP_CPE_MIGRATION_EXEC_SHA256 = 'c15a91893e0d2110c923c10ba4c5be1050f1b425cb1feb95330f74bc38fd122a';
const MP_CPE_MIGRATION_MODE = '100644';
const MP_CPE_MIGRATION_SIZE_BYTES = 1771;
const MP_CPE_MIGRATION_MAX_BYTES = 65536;
const MP_CPE_CATALOG_SHA256 = '7835e96dc861282da91fee55ca729937e08bb78e43258bc88ddcae979e5d359c';
const MP_CPE_MIGRATION_LOCK = 'milepost:migration:customer_portal_enrollments';
const MP_CPE_APPLY_CONFIRMATION = 'APPLY MILEPOST CUSTOMER PORTAL ENROLLMENTS MIGRATION';
const MP_CPE_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST CUSTOMER PORTAL ENROLLMENTS TOOLS FOR ';

function cpe_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function cpe_exec_section(string $sql): string { return wd_exec_section($sql); }
function cpe_split_statements(string $sql): array { return wd_split_statements($sql); }

function cpe_payload_shape_ok(array $statements): bool
{
    return count($statements)===3 && $statements[0]==='SET NAMES utf8mb4'
        && $statements[1]==="SET time_zone = '+00:00'"
        && preg_match('/^CREATE TABLE IF NOT EXISTS customer_portal_enrollments\b/',$statements[2])===1
        && preg_match('/\b(?:ALTER\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|TRIGGER|EVENT|PROCEDURE|GRANT|REVOKE)\b/i',$statements[2])!==1;
}

function cpe_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source=$requireExactBytes ? $sql : cpe_normalize_sql($sql); $errors=[];
    if ($requireExactBytes && strlen($sql)!==MP_CPE_MIGRATION_SIZE_BYTES) $errors[]='full payload size mismatch';
    if (strlen($source)>MP_CPE_MIGRATION_MAX_BYTES) $errors[]='full payload exceeds maximum size';
    if (!hash_equals(MP_CPE_MIGRATION_FULL_SHA256,hash('sha256',$source))) $errors[]='full payload hash mismatch';
    if (!hash_equals(MP_CPE_MIGRATION_EXEC_SHA256,hash('sha256',cpe_exec_section($source)))) $errors[]='executable payload hash mismatch';
    if (!cpe_payload_shape_ok(cpe_split_statements(cpe_exec_section($source)))) $errors[]='two session pins and one additive grant table required';
    return $errors;
}

function cpe_expected_tables(string $schema): array
{
    $json=file_get_contents(__DIR__.'/customer_portal_enrollments_migration_catalog.json');
    if (!is_string($json) || !hash_equals(MP_CPE_CATALOG_SHA256,hash('sha256',$json))) throw new RuntimeException('Enrollment schema catalog failed its integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}

/** Include CHECK expressions, not just their names: weakened expiry/role guards are drift. */
function cpe_table_signature(PDO $pdo,string $schema): array
{
    $s=wd_table_signature($pdo,$schema,'customer_portal_enrollments');
    if (!$s['exists']) return $s;
    $q=$pdo->prepare("SELECT tc.CONSTRAINT_NAME,cc.CHECK_CLAUSE,tc.ENFORCED FROM information_schema.TABLE_CONSTRAINTS tc
        JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA=tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME=tc.CONSTRAINT_NAME
        WHERE tc.TABLE_SCHEMA=? AND tc.TABLE_NAME='customer_portal_enrollments' AND tc.CONSTRAINT_TYPE='CHECK' ORDER BY tc.CONSTRAINT_NAME");
    $q->execute([$schema]); $s['checks']=[];
    foreach($q->fetchAll() as $row) $s['checks'][$row['CONSTRAINT_NAME']]=['enforced'=>$row['ENFORCED']==='YES','clause'=>$row['CHECK_CLAUSE']];
    return $s;
}

function cpe_migration_snapshot(PDO $pdo,string $schema): array
{
    $prerequisites=[];
    foreach(['tenants','clients','enrollment_keys'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $actual=cpe_table_signature($pdo,$schema); $mismatches=[]; $rows=0;
    if ($actual['exists']) {
        $expected=cpe_expected_tables($schema)['customer_portal_enrollments'];
        foreach(['meta','columns','indexes','foreign_keys','checks','triggers'] as $field) {
            if (($actual[$field]??null)!==($expected[$field]??null)) $mismatches[]=$field.' mismatch';
        }
        $rows=wd_table_count($pdo,'customer_portal_enrollments',true);
    }
    $state=$prerequisites===[] && $mismatches===[] ? ($actual['exists']?'S2':'S0') : 'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$actual['exists'],'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}

function cpe_apply_statements(PDO $pdo,string $schema,array $statements): array
{
    if (!cpe_payload_shape_ok($statements) || $pdo->inTransaction()) throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]); $pre=cpe_migration_snapshot($pdo,$schema);
    if ($pre['recovery_state']==='S2') throw new UnexpectedValueException('existing final schema');
    if ($pre['recovery_state']!=='S0') throw new UnexpectedValueException('existing object drift');
    $pdo->exec($statements[2]); $post=cpe_migration_snapshot($pdo,$schema);
    if (!$post['schema_ok'] || $post['row_count']!==0) throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}

function cpe_migration_lock(PDO $pdo): bool
{
    $q=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $q->execute([MP_CPE_MIGRATION_LOCK]) && (int)$q->fetchColumn()===1;
}
function cpe_migration_unlock(PDO $pdo): void
{
    try { $q=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([MP_CPE_MIGRATION_LOCK]); } catch (Throwable) { }
}

function cpe_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CPE_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_CPE_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_CPE_MIGRATION_REPO_PATH),'fullSha256'=>MP_CPE_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_CPE_MIGRATION_EXEC_SHA256,'mode'=>MP_CPE_MIGRATION_MODE,'sizeBytes'=>MP_CPE_MIGRATION_SIZE_BYTES];
    return $manifest===$expected && is_string($manifest['targetSha']??null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
