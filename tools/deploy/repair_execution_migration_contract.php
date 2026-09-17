<?php
/** Exact additive repair execution ledger contract. Reuses frozen schema inspection helpers. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';

const MP_REX_MIGRATION_ID = 'repair_execution';
const MP_REX_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-17_repair_execution.sql';
const MP_REX_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_REX_MIGRATION_FULL_SHA256 = 'b457a7ff83b16b1f309bc3f284daa87501f02c328e5a4d16dddc7375e028b47e';
const MP_REX_MIGRATION_EXEC_SHA256 = '3cd9ee64d1638bd61b749667e4fb6e114a2f445f21956e3ab89db10c6732aa7d';
const MP_REX_MIGRATION_MODE = '100644';
const MP_REX_MIGRATION_SIZE_BYTES = 2513;
const MP_REX_MIGRATION_MAX_BYTES = 65536;
const MP_REX_MIGRATION_LOCK = 'milepost:migration:repair_execution';
const MP_REX_APPLY_CONFIRMATION = 'APPLY MILEPOST REPAIR EXECUTION MIGRATION';
const MP_REX_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST REPAIR EXECUTION TOOLS FOR ';

function rex_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function rex_exec_section(string $sql): string { return wd_exec_section($sql); }
function rex_split_statements(string $sql): array { return wd_split_statements($sql); }

function rex_payload_shape_ok(array $statements): bool
{
    if (count($statements)!==5 || $statements[0]!=='SET NAMES utf8mb4'
        || $statements[1]!=="SET time_zone = '+00:00'") return false;
    foreach (['repair_executions','repair_observations','westy_repair_attempts'] as $i=>$table) {
        $body=wd_strip_comments($statements[$i+2]);
        if (!preg_match('/^CREATE TABLE IF NOT EXISTS '.$table.'\b/',$body)
            || preg_match('/\b(?:ALTER\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|TRIGGER|EVENT|PROCEDURE|GRANT|REVOKE)\b/i',$body)) return false;
    }
    return true;
}

function rex_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source = $requireExactBytes ? $sql : rex_normalize_sql($sql);
    $errors = [];
    if ($requireExactBytes && strlen($sql) !== MP_REX_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_REX_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_REX_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_REX_MIGRATION_EXEC_SHA256, hash('sha256', rex_exec_section($source)))) $errors[] = 'executable payload hash mismatch';
    if (!rex_payload_shape_ok(rex_split_statements(rex_exec_section($source)))) $errors[] = 'ordered session pins and three additive repair tables required';
    return $errors;
}

function rex_expected_tables(string $schema): array
{
    return [
    'repair_executions'=>[
      'columns'=>[
        'generation'=>wd_column('bigint unsigned',false,null,'auto_increment',''),
        'tenant_id'=>wd_column('int unsigned',false,null,'',''),
        'agent_id'=>wd_column('int unsigned',false,null,'',''),
        'client_id'=>wd_column('int unsigned',true,null,'',''),
        'customer_id'=>wd_column('char(36)',true,null,'','utf8mb4_0900_ai_ci'),
        'job_id'=>wd_column('int unsigned',false,null,'',''),
        'owner_token'=>wd_column('char(64)',false,null,'','utf8mb4_0900_ai_ci'),
        'owner_kind'=>wd_column('varchar(24)',false,null,'','utf8mb4_0900_ai_ci'),
        'subject_id'=>wd_column('int unsigned',true,null,'',''),
        'session_id'=>wd_column('int unsigned',true,null,'',''),
        'script_sha256'=>wd_column('char(64)',false,null,'','utf8mb4_0900_ai_ci'),
        'approval_fingerprint'=>wd_column('char(64)',true,null,'','utf8mb4_0900_ai_ci'),
        'expires_at'=>wd_column('datetime',false,null,'',''),
        'delivered_at'=>wd_column('datetime',true,null,'',''),
        'refused_at'=>wd_column('datetime',true,null,'',''),
        'created_at'=>wd_column('datetime',false,'current_timestamp','default_generated',''),
      ],
      'indexes'=>[
        'PRIMARY'=>wd_index(['generation'],true),
        'fk_repair_agent'=>wd_index(['agent_id'],false),
        'idx_repair_device'=>wd_index(['tenant_id','agent_id','generation'],false),
        'uq_repair_job'=>wd_index(['job_id'],true),
        'uq_repair_owner'=>wd_index(['owner_token'],true),
      ],
      'foreign_keys'=>[
        'fk_repair_agent'=>wd_foreign_key(['agent_id'],$schema,'agents',['id'],'RESTRICT'),
        'fk_repair_job'=>wd_foreign_key(['job_id'],$schema,'jobs',['id'],'RESTRICT'),
        'fk_repair_tenant'=>wd_foreign_key(['tenant_id'],$schema,'tenants',['id'],'RESTRICT'),
      ],
    ],
    'repair_observations'=>[
      'columns'=>[
        'generation'=>wd_column('bigint unsigned',false,null,'',''),
        'observed_at'=>wd_column('datetime',false,null,'',''),
        'healthy'=>wd_column('tinyint unsigned',false,null,'',''),
      ],
      'indexes'=>[
        'PRIMARY'=>wd_index(['generation','observed_at'],true),
      ],
      'foreign_keys'=>[
        'fk_repair_observation_execution'=>wd_foreign_key(['generation'],$schema,'repair_executions',['generation'],'RESTRICT'),
      ],
    ],
    'westy_repair_attempts'=>[
      'columns'=>[
        'workflow_id'=>wd_column('char(36)',false,null,'','utf8mb4_0900_ai_ci'),
        'tenant_id'=>wd_column('int unsigned',false,null,'',''),
        'automation_run_id'=>wd_column('int unsigned',false,null,'',''),
        'script_sha256'=>wd_column('char(64)',false,null,'','utf8mb4_0900_ai_ci'),
        'state'=>wd_column('varchar(24)',false,'dispatched','','utf8mb4_0900_ai_ci'),
        'reason'=>wd_column('varchar(64)',false,'none','','utf8mb4_0900_ai_ci'),
        'healthy_since'=>wd_column('datetime',true,null,'',''),
        'last_evidence_at'=>wd_column('datetime',true,null,'',''),
        'verified_at'=>wd_column('datetime',true,null,'',''),
        'created_at'=>wd_column('datetime',false,'current_timestamp','default_generated',''),
      ],
      'indexes'=>[
        'PRIMARY'=>wd_index(['workflow_id'],true),
        'fk_westy_repair_tenant'=>wd_index(['tenant_id'],false),
        'uq_westy_repair_run'=>wd_index(['automation_run_id'],true),
      ],
      'foreign_keys'=>[
        'fk_westy_repair_run'=>wd_foreign_key(['automation_run_id'],$schema,'automation_runs',['id'],'RESTRICT'),
        'fk_westy_repair_tenant'=>wd_foreign_key(['tenant_id'],$schema,'tenants',['id'],'RESTRICT'),
        'fk_westy_repair_workflow'=>wd_foreign_key(['workflow_id'],$schema,'westy_alert_workflows',['id'],'RESTRICT'),
      ],
    ],
    ];
}
function rex_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=[];
    foreach (['tenants','agents','jobs','automation_runs'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $parent=wd_table_signature($pdo,$schema,'westy_alert_workflows');
    if (($parent['columns']['id']['type']??'')!=='char(36)' || ($parent['columns']['id']['collation']??'')!=='utf8mb4_0900_ai_ci') $prerequisites[]='workflow prerequisite mismatch';
    $mismatches=[]; $exists=0; $rows=0;
    foreach (rex_expected_tables($schema) as $table=>$expected) {
        $actual=wd_table_signature($pdo,$schema,$table);
        if (!$actual['exists']) continue;
        $exists++; $rows+=wd_table_count($pdo,$table,true);
        foreach (wd_table_mismatches($actual,$expected['columns'],$expected['indexes'],$expected['foreign_keys']) as $error) $mismatches[]=$table.': '.$error;
    }
    if ($exists!==0 && $exists!==3) $mismatches[]='partial schema requires operator recovery';
    $state=$prerequisites===[] && $mismatches===[] ? ($exists===3?'S2':'S0') : 'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists>0,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],
        'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function rex_apply_statements(PDO $pdo,string $schema,array $statements): array
{
    if (!rex_payload_shape_ok($statements) || $pdo->inTransaction()) throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]);
    $pre=rex_migration_snapshot($pdo,$schema);
    if ($pre['recovery_state']==='S2') throw new UnexpectedValueException('existing final schema');
    if ($pre['recovery_state']!=='S0') throw new UnexpectedValueException('existing object drift');
    foreach (array_slice($statements,2) as $statement) $pdo->exec($statement);
    $post=rex_migration_snapshot($pdo,$schema);
    if (!$post['schema_ok'] || $post['row_count']!==0) throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}

function rex_migration_lock(PDO $pdo): bool
{
    $s=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $s->execute([MP_REX_MIGRATION_LOCK]) && (int)$s->fetchColumn()===1;
}
function rex_migration_unlock(PDO $pdo): void
{
    try { $s=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $s->execute([MP_REX_MIGRATION_LOCK]); } catch (Throwable) { }
}

function rex_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_REX_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_REX_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_REX_MIGRATION_REPO_PATH),'fullSha256'=>MP_REX_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_REX_MIGRATION_EXEC_SHA256,'mode'=>MP_REX_MIGRATION_MODE,'sizeBytes'=>MP_REX_MIGRATION_SIZE_BYTES];
    return $manifest === $expected && is_string($manifest['targetSha'] ?? null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
