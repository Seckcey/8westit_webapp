<?php
/** Exact additive customer deployment receipt contract. Reuses frozen schema inspection helpers. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';

const MP_BCD_MIGRATION_ID = 'bitdefender_customer_deployments';
const MP_BCD_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-14_bitdefender_customer_deployments.sql';
const MP_BCD_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_BCD_MIGRATION_FULL_SHA256 = 'e871c6fabc05a4e89a17042b9cd9d49f9f6745ede1243ae1fe70826d6cfe43b0';
const MP_BCD_MIGRATION_EXEC_SHA256 = '4053881a871cfc3d39ad3ced45417b44fdc7cde27e6940970b245f1de3216794';
const MP_BCD_MIGRATION_MODE = '100644';
const MP_BCD_MIGRATION_SIZE_BYTES = 1410;
const MP_BCD_MIGRATION_MAX_BYTES = 65536;
const MP_BCD_MIGRATION_LOCK = 'milepost:migration:bitdefender_customer_deployments';
const MP_BCD_APPLY_CONFIRMATION = 'APPLY MILEPOST BITDEFENDER CUSTOMER DEPLOYMENTS MIGRATION';
const MP_BCD_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST BITDEFENDER CUSTOMER DEPLOYMENTS TOOLS FOR ';

function bcd_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function bcd_exec_section(string $sql): string { return wd_exec_section($sql); }
function bcd_split_statements(string $sql): array { return wd_split_statements($sql); }

function bcd_payload_shape_ok(array $statements): bool
{
    return count($statements) === 3 && $statements[0] === 'SET NAMES utf8mb4'
        && $statements[1] === "SET time_zone = '+00:00'"
        && preg_match('/^CREATE TABLE IF NOT EXISTS bitdefender_customer_deployments\b/', wd_strip_comments($statements[2])) === 1
        && preg_match('/\b(?:ALTER\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|TRIGGER|EVENT|PROCEDURE|GRANT|REVOKE)\b/i', wd_strip_comments($statements[2])) !== 1;
}

function bcd_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source = $requireExactBytes ? $sql : bcd_normalize_sql($sql);
    $errors = [];
    if ($requireExactBytes && strlen($sql) !== MP_BCD_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_BCD_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_BCD_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_BCD_MIGRATION_EXEC_SHA256, hash('sha256', bcd_exec_section($source)))) $errors[] = 'executable payload hash mismatch';
    if (!bcd_payload_shape_ok(bcd_split_statements(bcd_exec_section($source)))) $errors[] = 'ordered session pins and one additive customer receipt table required';
    return $errors;
}

function bcd_expected_columns(): array
{
    $text = static fn(string $type): array => wd_column($type,false,null,'','utf8mb4_0900_ai_ci');
    return ['deployment_id'=>wd_column('bigint unsigned',false,null),'tenant_id'=>wd_column('int unsigned',false,null),
        'client_id'=>wd_column('int unsigned',false,null),'job_id'=>wd_column('int unsigned',false,null),
        'tenant_slug'=>$text('varchar(64)'),'customer_id'=>$text('char(36)'),'company_ref'=>$text('varchar(36)'),
        'mapping_revision'=>wd_column('bigint unsigned',false,null),'package_facts'=>wd_column('json',false,null),
        'created_at'=>wd_column('datetime',false,'current_timestamp','default_generated')];
}
function bcd_expected_indexes(): array
{
    $indexes = ['PRIMARY'=>wd_index(['tenant_id','deployment_id'],true),
        'uq_bd_customer_deployment_job'=>wd_index(['tenant_id','job_id'],true),
        'fk_bd_customer_deployment_receipt'=>wd_index(['deployment_id'],false),
        'fk_bd_customer_deployment_client'=>wd_index(['client_id'],false),
        'fk_bd_customer_deployment_job'=>wd_index(['job_id'],false)];
    ksort($indexes); return $indexes;
}
function bcd_expected_foreign_keys(string $schema): array
{
    $keys = ['fk_bd_customer_deployment_receipt'=>wd_foreign_key(['deployment_id'],$schema,'bitdefender_deployments',['id'],'RESTRICT'),
        'fk_bd_customer_deployment_tenant'=>wd_foreign_key(['tenant_id'],$schema,'tenants',['id'],'RESTRICT'),
        'fk_bd_customer_deployment_client'=>wd_foreign_key(['client_id'],$schema,'clients',['id'],'RESTRICT'),
        'fk_bd_customer_deployment_job'=>wd_foreign_key(['job_id'],$schema,'jobs',['id'],'RESTRICT')];
    ksort($keys); return $keys;
}
function bcd_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=[];
    foreach (['tenants','clients','jobs'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $parent=wd_table_signature($pdo,$schema,'bitdefender_deployments');
    if (($parent['columns']['id']['type'] ?? '') !== 'bigint unsigned'
        || ($parent['columns']['tenant_id']['type'] ?? '') !== 'int unsigned') $prerequisites[]='deployment ledger prerequisite mismatch';
    $signature=wd_table_signature($pdo,$schema,'bitdefender_customer_deployments');
    $exists=($signature['exists']??false)===true;
    // The frozen helper owns the baseline comparison. This new table additionally requires
    // exactly one enforced CHECK, validated by name and clause below.
    $baseline=$signature; $baseline['checks']=[];
    $mismatches=$exists ? wd_table_mismatches($baseline,bcd_expected_columns(),bcd_expected_indexes(),bcd_expected_foreign_keys($schema)) : [];
    if ($exists) {
        if ($signature['checks'] !== ['ck_bd_customer_deployment_revision'=>['enforced'=>true]]) $mismatches[]='enforced revision constraint mismatch';
        $check=$pdo->prepare("SELECT cc.CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS cc JOIN information_schema.TABLE_CONSTRAINTS tc ON tc.CONSTRAINT_SCHEMA=cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME=cc.CONSTRAINT_NAME WHERE tc.TABLE_SCHEMA=? AND tc.TABLE_NAME='bitdefender_customer_deployments'");
        $check->execute([$schema]); $checks=$check->fetchAll(PDO::FETCH_COLUMN);
        if (count($checks)!==1 || preg_replace('/[`()\s]/','',strtolower($checks[0]))!=='mapping_revision=1') $mismatches[]='mapping revision check mismatch';
    }
    $ok=$prerequisites===[] && $mismatches===[];
    $state=$ok ? ($exists?'S2':'S0') : 'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],
        'row_count'=>wd_table_count($pdo,'bitdefender_customer_deployments',$exists),'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function bcd_apply_statements(PDO $pdo,string $schema,array $statements): array
{
    if (!bcd_payload_shape_ok($statements) || $pdo->inTransaction()) throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]);
    $pre=bcd_migration_snapshot($pdo,$schema);
    if ($pre['recovery_state']==='S2') throw new UnexpectedValueException('existing final schema');
    if ($pre['recovery_state']!=='S0') throw new UnexpectedValueException('existing object drift');
    $pdo->exec($statements[2]);
    $post=bcd_migration_snapshot($pdo,$schema);
    if (!$post['schema_ok'] || $post['row_count']!==0) throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}

function bcd_migration_lock(PDO $pdo): bool
{
    $s=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $s->execute([MP_BCD_MIGRATION_LOCK]) && (int)$s->fetchColumn()===1;
}
function bcd_migration_unlock(PDO $pdo): void
{
    try { $s=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $s->execute([MP_BCD_MIGRATION_LOCK]); } catch (Throwable) { }
}

function bcd_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_BCD_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_BCD_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_BCD_MIGRATION_REPO_PATH),'fullSha256'=>MP_BCD_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_BCD_MIGRATION_EXEC_SHA256,'mode'=>MP_BCD_MIGRATION_MODE,'sizeBytes'=>MP_BCD_MIGRATION_SIZE_BYTES];
    return $manifest === $expected && is_string($manifest['targetSha'] ?? null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
