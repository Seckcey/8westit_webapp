<?php
/** Exact additive alert ignore ledger. Reuses the protected schema inspection helpers. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';
require_once __DIR__ . '/westy_failure_outbox_migration_contract.php';

const MP_AI_MIGRATION_ID = 'alert_ignores';
const MP_AI_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-22_alert_ignores.sql';
const MP_AI_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_AI_MIGRATION_FULL_SHA256 = '8e6c83c6ff512c79c51de5daa913fd5a8695bd2d8203668f374cb4f4043e41d8';
const MP_AI_MIGRATION_EXEC_SHA256 = '424ee65df80373c011bfa0c4cfafa7708e958bd782fdf89343f084905a8db27f';
const MP_AI_MIGRATION_MODE = '100644';
const MP_AI_MIGRATION_SIZE_BYTES = 1132;
const MP_AI_MIGRATION_MAX_BYTES = 65536;
const MP_AI_MIGRATION_LOCK = 'milepost:migration:alert_ignores';
const MP_AI_APPLY_CONFIRMATION = 'APPLY MILEPOST ALERT IGNORES MIGRATION';
const MP_AI_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST ALERT IGNORES TOOLS FOR ';

function ai_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function ai_exec_section(string $sql): string { return wd_exec_section($sql); }
function ai_split_statements(string $sql): array { return wd_split_statements($sql); }

function ai_payload_shape_ok(array $statements): bool
{
    if (count($statements)!==3 || $statements[0]!=='SET NAMES utf8mb4'
        || $statements[1]!=="SET time_zone = '+00:00'") return false;
    foreach (['alert_ignores'] as $i=>$table) {
        $body=wd_strip_comments($statements[$i+2]);
        if (!preg_match('/^CREATE TABLE IF NOT EXISTS '.$table.'\b/',$body)
            || preg_match('/\b(?:ALTER\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|TRIGGER|EVENT|PROCEDURE|GRANT|REVOKE)\b/i',$body)) return false;
    }
    return true;
}

function ai_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source = $requireExactBytes ? $sql : ai_normalize_sql($sql);
    $errors = [];
    if ($requireExactBytes && strlen($sql) !== MP_AI_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_AI_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_AI_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_AI_MIGRATION_EXEC_SHA256, hash('sha256', ai_exec_section($source)))) $errors[] = 'executable payload hash mismatch';
    if (!ai_payload_shape_ok(ai_split_statements(ai_exec_section($source)))) $errors[] = 'ordered session pins and one additive closeout table required';
    return $errors;
}

function ai_expected_tables(string $schema): array
{
    $tables=['alert_ignores'=>[
      'columns'=>[
        'id'=>wd_column('bigint unsigned',false,null,'auto_increment',''),
        'tenant_id'=>wd_column('int unsigned',false,null,'',''),
        'scope'=>wd_column('varchar(12)',false,null,'','utf8mb4_0900_ai_ci'),
        'agent_id'=>wd_column('int unsigned',true,null,'',''),
        'client_id'=>wd_column('int unsigned',true,null,'',''),
        'alert_id'=>wd_column('int unsigned',true,null,'',''),
        'rule_key'=>wd_column('varchar(190)',false,null,'','utf8mb4_0900_ai_ci'),
        'created_by'=>wd_column('int unsigned',false,null,'',''),
        'created_at'=>wd_column('datetime',false,'current_timestamp','default_generated',''),
        'restored_by'=>wd_column('int unsigned',true,null,'',''),
        'restored_at'=>wd_column('datetime',true,null,'',''),
      ],
      'indexes'=>[
        'PRIMARY'=>wd_index(['id'],true),
        'idx_alert_ignore_tenant'=>wd_index(['tenant_id','restored_at'],false),
        'idx_alert_ignore_agent'=>wd_index(['tenant_id','agent_id','rule_key'],false),
        'idx_alert_ignore_client'=>wd_index(['tenant_id','client_id','rule_key'],false),
      ],
      'foreign_keys'=>[
      ],
    ]];
    ksort($tables['alert_ignores']['indexes']);
    ksort($tables['alert_ignores']['foreign_keys']);
    return $tables;
}
function ai_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=[];
    foreach (['tenants','agents','users'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $mismatches=[]; $exists=0; $rows=0;
    foreach (ai_expected_tables($schema) as $table=>$expected) {
        $actual=wd_table_signature($pdo,$schema,$table);
        if (!$actual['exists']) continue;
        $exists++; $rows+=wd_table_count($pdo,$table,true);
        $baseline=$actual; $baseline['checks']=[];
        foreach (wd_table_mismatches($baseline,$expected['columns'],$expected['indexes'],$expected['foreign_keys']) as $error) $mismatches[]=$table.': '.$error;
        if ($actual['checks']!==['ck_alert_ignore_scope'=>['enforced'=>true]]) $mismatches[]='enforced ignore scope constraint mismatch';
        $check=$pdo->prepare("SELECT cc.CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS cc JOIN information_schema.TABLE_CONSTRAINTS tc ON tc.CONSTRAINT_SCHEMA=cc.CONSTRAINT_SCHEMA AND tc.CONSTRAINT_NAME=cc.CONSTRAINT_NAME WHERE tc.TABLE_SCHEMA=? AND tc.TABLE_NAME='alert_ignores'");
        $check->execute([$schema]); $clauses=$check->fetchAll(PDO::FETCH_COLUMN);
        $want="(scope='once' AND agent_id IS NOT NULL AND alert_id IS NOT NULL AND client_id IS NULL) OR (scope='device' AND agent_id IS NOT NULL AND alert_id IS NULL AND client_id IS NULL) OR (scope='client' AND client_id IS NOT NULL AND agent_id IS NULL AND alert_id IS NULL)";
        if (count($clauses)!==1 || wfo_normalize_check($clauses[0])!==wfo_normalize_check($want)) $mismatches[]='ignore scope check mismatch';
    }
    if ($exists!==0 && $exists!==1) $mismatches[]='partial schema requires operator recovery';
    $state=$prerequisites===[] && $mismatches===[] ? ($exists===1?'S2':'S0') : 'DRIFT';
    return ['recovery_state'=>$state,'table_exists'=>$exists>0,'schema_ok'=>$state==='S2','partial_create_ok'=>false,
        'drift'=>$state==='DRIFT','prerequisites_ok'=>$prerequisites===[],
        'row_count'=>$rows,'mismatches'=>array_merge($prerequisites,$mismatches)];
}
function ai_apply_statements(PDO $pdo,string $schema,array $statements): array
{
    if (!ai_payload_shape_ok($statements) || $pdo->inTransaction()) throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]);
    $pre=ai_migration_snapshot($pdo,$schema);
    if ($pre['recovery_state']==='S2') throw new UnexpectedValueException('existing final schema');
    if ($pre['recovery_state']!=='S0') throw new UnexpectedValueException('existing object drift');
    foreach (array_slice($statements,2) as $statement) $pdo->exec($statement);
    $post=ai_migration_snapshot($pdo,$schema);
    if (!$post['schema_ok'] || $post['row_count']!==0) throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}

function ai_migration_lock(PDO $pdo): bool
{
    $s=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $s->execute([MP_AI_MIGRATION_LOCK]) && (int)$s->fetchColumn()===1;
}
function ai_migration_unlock(PDO $pdo): void
{
    try { $s=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $s->execute([MP_AI_MIGRATION_LOCK]); } catch (Throwable) { }
}

function ai_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_AI_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_AI_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_AI_MIGRATION_REPO_PATH),'fullSha256'=>MP_AI_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_AI_MIGRATION_EXEC_SHA256,'mode'=>MP_AI_MIGRATION_MODE,'sizeBytes'=>MP_AI_MIGRATION_SIZE_BYTES];
    return $manifest === $expected && is_string($manifest['targetSha'] ?? null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
