<?php
/** Exact additive Westy alert queue contract. Reuses frozen schema inspection helpers. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';

const MP_WAQ_MIGRATION_ID = 'westy_alert_queue';
const MP_WAQ_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-10-02_westy_alert_queue.sql';
const MP_WAQ_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_WAQ_MIGRATION_FULL_SHA256 = '3bc76814ec6204e2918e5b42465ccf517596c07ba3fa6f77f17f32c3abc429ac';
const MP_WAQ_MIGRATION_EXEC_SHA256 = '9b0688d7fe0f19f1219cf8853ad9dea1007e731737da635073b3402bb6b17715';
const MP_WAQ_MIGRATION_MODE = '100644';
const MP_WAQ_MIGRATION_SIZE_BYTES = 4036;
const MP_WAQ_MIGRATION_MAX_BYTES = 65536;
const MP_WAQ_CATALOG_SHA256 = '58f4758ba61b22b370efb806ee0ee7a0f60deb6dafcb0bc2a19aadb3d1f63fa3';
const MP_WAQ_MIGRATION_LOCK = 'milepost:migration:westy_alert_queue';
const MP_WAQ_APPLY_CONFIRMATION = 'APPLY MILEPOST WESTY ALERT QUEUE MIGRATION';
const MP_WAQ_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST WESTY ALERT QUEUE TOOLS FOR ';

function waq_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function waq_exec_section(string $sql): string { return wd_exec_section($sql); }
function waq_split_statements(string $sql): array { return wd_split_statements($sql); }

function waq_payload_shape_ok(array $statements): bool
{
    if (count($statements)!==5 || $statements[0]!=='SET NAMES utf8mb4'
        || $statements[1]!=="SET time_zone = '+00:00'") return false;
    foreach (['westy_alert_queues','westy_alert_queue_items','westy_queue_approvals'] as $i=>$table) {
        $body=wd_strip_comments($statements[$i+2]);
        if (!preg_match('/^CREATE TABLE IF NOT EXISTS '.$table.'\b/',$body)
            || preg_match('/\b(?:ALTER\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|TRIGGER|EVENT|PROCEDURE|GRANT|REVOKE)\b/i',$body)) return false;
    }
    return true;
}

function waq_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source = $requireExactBytes ? $sql : waq_normalize_sql($sql);
    $errors = [];
    if ($requireExactBytes && strlen($sql) !== MP_WAQ_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_WAQ_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_WAQ_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_WAQ_MIGRATION_EXEC_SHA256, hash('sha256', waq_exec_section($source)))) $errors[] = 'executable payload hash mismatch';
    if (!waq_payload_shape_ok(waq_split_statements(waq_exec_section($source)))) $errors[] = 'ordered session pins and three additive queue tables required';
    return $errors;
}

function waq_expected_tables(string $schema): array
{
    $json=file_get_contents(__DIR__.'/westy_alert_queue_migration_catalog.json');
    if (!is_string($json) || !hash_equals(MP_WAQ_CATALOG_SHA256,hash('sha256',$json))) throw new RuntimeException('Queue schema catalog failed its integrity check');
    return json_decode(str_replace('@schema@',$schema,$json),true,64,JSON_THROW_ON_ERROR);
}
function waq_migration_snapshot(PDO $pdo, string $schema): array
{
    $prerequisites=[];
    foreach (['tenants','agents','jobs','users','westy_diag_sessions'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $parent=wd_table_signature($pdo,$schema,'westy_alert_workflows');
    if (($parent['columns']['id']['type']??'')!=='char(36)' || ($parent['columns']['id']['collation']??'')!=='utf8mb4_0900_ai_ci') $prerequisites[]='workflow prerequisite mismatch';
    $mismatches=[]; $exists=0; $rows=0;
    foreach (waq_expected_tables($schema) as $table=>$expected) {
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
function waq_apply_statements(PDO $pdo,string $schema,array $statements): array
{
    if (!waq_payload_shape_ok($statements) || $pdo->inTransaction()) throw new InvalidArgumentException('invalid migration context');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]);
    $pre=waq_migration_snapshot($pdo,$schema);
    if ($pre['recovery_state']==='S2') throw new UnexpectedValueException('existing final schema');
    if ($pre['recovery_state']!=='S0') throw new UnexpectedValueException('existing object drift');
    foreach (array_slice($statements,2) as $statement) $pdo->exec($statement);
    $post=waq_migration_snapshot($pdo,$schema);
    if (!$post['schema_ok'] || $post['row_count']!==0) throw new RuntimeException('post-apply schema verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>'S0'];
}

function waq_migration_lock(PDO $pdo): bool
{
    $s=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $s->execute([MP_WAQ_MIGRATION_LOCK]) && (int)$s->fetchColumn()===1;
}
function waq_migration_unlock(PDO $pdo): void
{
    try { $s=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $s->execute([MP_WAQ_MIGRATION_LOCK]); } catch (Throwable) { }
}

function waq_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_WAQ_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_WAQ_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_WAQ_MIGRATION_REPO_PATH),'fullSha256'=>MP_WAQ_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_WAQ_MIGRATION_EXEC_SHA256,'mode'=>MP_WAQ_MIGRATION_MODE,'sizeBytes'=>MP_WAQ_MIGRATION_SIZE_BYTES];
    return $manifest === $expected && is_string($manifest['targetSha'] ?? null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
