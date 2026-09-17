<?php
/** Exact additive legacy job reconciliation receipt contract. Reuses frozen schema inspection helpers. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';

const MP_RRC_MIGRATION_ID = 'repair_reconciliation';
const MP_RRC_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-17_repair_reconciliation.sql';
const MP_RRC_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_RRC_MIGRATION_FULL_SHA256 = '51f434427989a12b8ce58a9102dfb0e76f9f6a9a8e19c5029da2aaa5215dcc0a';
const MP_RRC_MIGRATION_EXEC_SHA256 = '02eea8d33ec9eeb8ab6733b0bd6eb7ac8ed5f0efdf4bca9e927f86b1b035ae76';
const MP_RRC_MIGRATION_MODE = '100644';
const MP_RRC_MIGRATION_SIZE_BYTES = 1389;
const MP_RRC_MIGRATION_MAX_BYTES = 65536;
const MP_RRC_MIGRATION_LOCK = 'milepost:migration:repair_reconciliation';
const MP_RRC_APPLY_CONFIRMATION = 'APPLY MILEPOST REPAIR RECONCILIATION MIGRATION';
const MP_RRC_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST REPAIR RECONCILIATION TOOLS FOR ';

function rrc_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function rrc_exec_section(string $sql): string { return wd_exec_section($sql); }
function rrc_split_statements(string $sql): array { return wd_split_statements($sql); }

function rrc_payload_shape_ok(array $statements): bool
{
    if (count($statements)!==3 || $statements[0]!=='SET NAMES utf8mb4'
        || $statements[1]!=="SET time_zone = '+00:00'") return false;
    foreach (['repair_reconciliations'] as $i=>$table) {
        $body=wd_strip_comments($statements[$i+2]);
        if (!preg_match('/^CREATE TABLE IF NOT EXISTS '.$table.'\b/',$body)
            || preg_match('/\b(?:ALTER\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|TRIGGER|EVENT|PROCEDURE|GRANT|REVOKE)\b/i',$body)) return false;
    }
    return true;
}

function rrc_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source = $requireExactBytes ? $sql : rrc_normalize_sql($sql);
    $errors = [];
    if ($requireExactBytes && strlen($sql) !== MP_RRC_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_RRC_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_RRC_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_RRC_MIGRATION_EXEC_SHA256, hash('sha256', rrc_exec_section($source)))) $errors[] = 'executable payload hash mismatch';
    if (!rrc_payload_shape_ok(rrc_split_statements(rrc_exec_section($source)))) $errors[] = 'ordered session pins and one additive closeout table required';
    return $errors;
}

function rrc_expected_tables(string $schema): array
{
    $tables=['repair_reconciliations'=>[
      'columns'=>[
        'job_id'=>wd_column('int unsigned',false,null,'',''),
        'tenant_id'=>wd_column('int unsigned',false,null,'',''),
        'agent_id'=>wd_column('int unsigned',false,null,'',''),
        'client_id'=>wd_column('int unsigned',false,null,'',''),
        'customer_id'=>wd_column('char(36)',false,null,'','utf8mb4_0900_ai_ci'),
        'actor_id'=>wd_column('int unsigned',false,null,'',''),
        'evidence_job_id'=>wd_column('int unsigned',false,null,'',''),
        'review_fingerprint'=>wd_column('char(64)',false,null,'','utf8mb4_0900_ai_ci'),
        'job_sha256'=>wd_column('char(64)',false,null,'','utf8mb4_0900_ai_ci'),
        'evidence_sha256'=>wd_column('char(64)',false,null,'','utf8mb4_0900_ai_ci'),
        'job_picked_at'=>wd_column('datetime',false,null,'',''),
        'boot_at'=>wd_column('datetime',false,null,'',''),
        'observed_at'=>wd_column('datetime',false,null,'',''),
        'disposition'=>wd_column('varchar(32)',false,'ended_result_unknown','','utf8mb4_0900_ai_ci'),
        'created_at'=>wd_column('datetime',false,'current_timestamp','default_generated',''),
      ],
      'indexes'=>[
        'PRIMARY'=>wd_index(['job_id'],true),
        'idx_reconciliation_device'=>wd_index(['tenant_id','agent_id'],false),
        'fk_reconciliation_agent'=>wd_index(['agent_id'],false),
        'fk_reconciliation_actor'=>wd_index(['actor_id'],false),
        'fk_reconciliation_evidence'=>wd_index(['evidence_job_id'],false),
      ],
      'foreign_keys'=>[
        'fk_reconciliation_job'=>wd_foreign_key(['job_id'],$schema,'jobs',['id'],'RESTRICT'),
        'fk_reconciliation_tenant'=>wd_foreign_key(['tenant_id'],$schema,'tenants',['id'],'RESTRICT'),
        'fk_reconciliation_agent'=>wd_foreign_key(['agent_id'],$schema,'agents',['id'],'RESTRICT'),
        'fk_reconciliation_actor'=>wd_foreign_key(['actor_id'],$schema,'users',['id'],'RESTRICT'),
        'fk_reconciliation_evidence'=>wd_foreign_key(['evidence_job_id'],$schema,'jobs',['id'],'RESTRICT'),
      ],
    ]];
    ksort($tables['repair_reconciliations']['indexes']);
    ksort($tables['repair_reconciliations']['foreign_keys']);
    return $tables;
}
function rrc_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=[];
    foreach (['tenants','agents','jobs','users'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $mismatches=[]; $exists=0; $rows=0;
    foreach (rrc_expected_tables($schema) as $table=>$expected) {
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
function rrc_apply_statements(PDO $pdo,string $schema,array $statements): array
{
    if (!rrc_payload_shape_ok($statements) || $pdo->inTransaction()) throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]);
    $pre=rrc_migration_snapshot($pdo,$schema);
    if ($pre['recovery_state']==='S2') throw new UnexpectedValueException('existing final schema');
    if ($pre['recovery_state']!=='S0') throw new UnexpectedValueException('existing object drift');
    foreach (array_slice($statements,2) as $statement) $pdo->exec($statement);
    $post=rrc_migration_snapshot($pdo,$schema);
    if (!$post['schema_ok'] || $post['row_count']!==0) throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}

function rrc_migration_lock(PDO $pdo): bool
{
    $s=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $s->execute([MP_RRC_MIGRATION_LOCK]) && (int)$s->fetchColumn()===1;
}
function rrc_migration_unlock(PDO $pdo): void
{
    try { $s=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $s->execute([MP_RRC_MIGRATION_LOCK]); } catch (Throwable) { }
}

function rrc_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_RRC_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_RRC_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_RRC_MIGRATION_REPO_PATH),'fullSha256'=>MP_RRC_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_RRC_MIGRATION_EXEC_SHA256,'mode'=>MP_RRC_MIGRATION_MODE,'sizeBytes'=>MP_RRC_MIGRATION_SIZE_BYTES];
    return $manifest === $expected && is_string($manifest['targetSha'] ?? null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
