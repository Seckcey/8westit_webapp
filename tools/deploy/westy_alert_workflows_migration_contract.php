<?php
/** Exact additive workflow marker/table contract; frozen diagnostics helpers remain unchanged. */
declare(strict_types=1);
require_once __DIR__ . '/westy_diagnostics_migration_contract.php';

const MP_WAW_MIGRATION_ID = 'westy_alert_workflows';
const MP_WAW_MIGRATION_REPO_PATH = 'portal/db/migrations/2026-09-07_westy_alert_workflows.sql';
const MP_WAW_MIGRATION_START_MARKER = 'SET NAMES utf8mb4;';
const MP_WAW_MIGRATION_FULL_SHA256 = '1dda6b355e9d1ab46fa629e55f9298f50f9916b467999535c7f4d331de8f8f5d';
const MP_WAW_MIGRATION_EXEC_SHA256 = 'faa08c39637631c49ffe8cf42ef7233b5d60a74fa8be55c39228cd3a83ebeec5';
const MP_WAW_MIGRATION_MODE = '100644';
const MP_WAW_MIGRATION_SIZE_BYTES = 1477;
const MP_WAW_MIGRATION_MAX_BYTES = 65536;
const MP_WAW_MIGRATION_LOCK = 'milepost:migration:westy_alert_workflows';
const MP_WAW_APPLY_CONFIRMATION = 'APPLY MILEPOST WESTY ALERT WORKFLOWS MIGRATION';
const MP_WAW_TOOL_SYNC_CONFIRMATION_PREFIX = 'SYNCED MILEPOST WESTY ALERT WORKFLOWS TOOLS FOR ';

function waw_normalize_sql(string $sql): string { return wd_normalize_sql($sql); }
function waw_exec_section(string $sql): string { return wd_exec_section($sql); }
function waw_split_statements(string $sql): array { return wd_split_statements($sql); }

function waw_payload_shape_ok(array $statements): bool
{
    if (count($statements) !== 4 || $statements[0] !== 'SET NAMES utf8mb4'
        || $statements[1] !== "SET time_zone = '+00:00'"
        || wd_strip_comments($statements[2]) !== 'ALTER TABLE westy_diag_sessions ADD COLUMN workflow_key CHAR(36) NULL'
        || preg_match('/^CREATE TABLE IF NOT EXISTS westy_alert_workflows\b/', wd_strip_comments($statements[3])) !== 1) return false;
    return preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+[A-Za-z_]|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|DROP|RENAME|CHANGE|MODIFY|LOAD\s+DATA)\b/i', wd_strip_comments($statements[3])) !== 1;
}

function waw_payload_errors(string $sql, bool $requireExactBytes = false): array
{
    $source = $requireExactBytes ? $sql : waw_normalize_sql($sql);
    $errors = [];
    if ($requireExactBytes && strlen($sql) !== MP_WAW_MIGRATION_SIZE_BYTES) $errors[] = 'full payload size mismatch';
    if (strlen($source) > MP_WAW_MIGRATION_MAX_BYTES) $errors[] = 'full payload exceeds maximum size';
    if (!hash_equals(MP_WAW_MIGRATION_FULL_SHA256, hash('sha256', $source))) $errors[] = 'full payload hash mismatch';
    if (!hash_equals(MP_WAW_MIGRATION_EXEC_SHA256, hash('sha256', waw_exec_section($source)))) $errors[] = 'executable payload hash mismatch';
    if (!waw_payload_shape_ok(waw_split_statements(waw_exec_section($source)))) $errors[] = 'ordered session pins, marker ALTER and workflow CREATE required';
    return $errors;
}

function waw_expected_columns(): array
{
    $text = static fn(string $type, bool $nullable = false, mixed $default = null): array => wd_column($type, $nullable, $default, '', 'utf8mb4_0900_ai_ci');
    return [
        'id'=>$text('char(36)'), 'tenant_id'=>wd_column('int unsigned',false,null),
        'alert_id'=>wd_column('int unsigned',false,null), 'agent_id'=>wd_column('int unsigned',false,null),
        'session_id'=>wd_column('int unsigned',false,null), 'tenant_slug'=>$text('varchar(100)'),
        'customer_id'=>$text('char(36)'), 'remote_version'=>wd_column('int unsigned',false,'0'),
        'remote_state'=>$text('varchar(24)',false,'unclaimed'), 'ticket_id'=>wd_column('int unsigned',true,null),
        'ticket_url'=>$text('varchar(255)',true), 'pending_payload'=>$text('mediumtext',true),
        'attempts'=>wd_column('int unsigned',false,'0'), 'next_attempt_at'=>wd_column('datetime',true,null),
        'last_error'=>$text('varchar(100)',true),
        'created_at'=>wd_column('datetime',false,'current_timestamp','default_generated'),
        'updated_at'=>wd_column('datetime',false,'current_timestamp','default_generated'),
    ];
}

function waw_expected_indexes(): array
{
    return ['PRIMARY'=>wd_index(['id'],true), 'idx_westy_workflow_agent'=>wd_index(['agent_id'],false),
        'uq_westy_workflow_alert'=>wd_index(['tenant_id','alert_id'],true),
        'uq_westy_workflow_session'=>wd_index(['session_id'],true)];
}

function waw_expected_foreign_keys(string $schema): array
{
    return ['fk_westy_workflow_agent'=>wd_foreign_key(['agent_id'],$schema,'agents',['id'],'RESTRICT'),
        'fk_westy_workflow_session'=>wd_foreign_key(['session_id'],$schema,'westy_diag_sessions',['id'],'RESTRICT'),
        'fk_westy_workflow_tenant'=>wd_foreign_key(['tenant_id'],$schema,'tenants',['id'],'RESTRICT')];
}

function waw_marker_column(): array { return wd_column('char(36)',true,null,'','utf8mb4_0900_ai_ci'); }

/** Existing sessions/probes are preserved; row_count counts only new workflow objects/markers. */
function waw_migration_snapshot(PDO $pdo, string $schema): array
{
    $sessions = wd_table_signature($pdo,$schema,'westy_diag_sessions');
    $columns = wd_expected_sessions_columns();
    $marker = isset($sessions['columns']['workflow_key']);
    if ($marker) $columns['workflow_key'] = waw_marker_column();
    $prerequisites = wd_table_mismatches($sessions,$columns,wd_expected_sessions_indexes(),wd_expected_sessions_foreign_keys($schema));
    foreach (['agents','tenants'] as $table) array_push($prerequisites,...wd_prerequisite_table_mismatches($pdo,$schema,$table));
    $workflow = wd_table_signature($pdo,$schema,'westy_alert_workflows');
    $exists = ($workflow['exists'] ?? false) === true;
    $mismatches = $exists ? wd_table_mismatches($workflow,waw_expected_columns(),waw_expected_indexes(),waw_expected_foreign_keys($schema)) : [];
    $markerOk = $marker && ($sessions['columns']['workflow_key'] ?? null) === waw_marker_column();
    $marked = $marker ? (int)$pdo->query('SELECT COUNT(*) FROM westy_diag_sessions WHERE workflow_key IS NOT NULL')->fetchColumn() : 0;
    $rows = wd_table_count($pdo,'westy_alert_workflows',$exists);
    $state = 'DRIFT';
    if ($prerequisites === [] && !$marker && !$exists) $state = 'S0';
    elseif ($prerequisites === [] && $markerOk && !$exists && $marked === 0) $state = 'S1';
    elseif ($prerequisites === [] && $markerOk && $exists && $mismatches === []) $state = 'S2';
    return ['recovery_state'=>$state,'table_exists'=>$exists,'column_exists'=>$marker,'column_ok'=>$markerOk,
        'schema_ok'=>$state==='S2','partial_create_ok'=>$state==='S1','drift'=>$state==='DRIFT',
        'prerequisites_ok'=>$prerequisites===[], 'sessions_row_count'=>wd_table_count($pdo,'westy_diag_sessions',($sessions['exists']??false)===true),
        'marked_sessions'=>$marked,'workflows_row_count'=>$rows,'row_count'=>$marked+$rows,
        'row_count_is_westy_workflow_object_count'=>true,
        'mismatches'=>array_slice(array_merge($prerequisites,$mismatches),0,40)];
}

function waw_apply_statements(PDO $pdo, string $schema, array $statements): array
{
    if (!waw_payload_shape_ok($statements)) throw new InvalidArgumentException('payload shape mismatch');
    if ($pdo->inTransaction()) throw new RuntimeException('ambient transaction is not allowed');
    $pdo->exec($statements[0]); $pdo->exec($statements[1]);
    $pre = waw_migration_snapshot($pdo,$schema);
    $state = $pre['recovery_state'];
    if ($state === 'S2') throw new UnexpectedValueException('existing final schema');
    if ($state === 'DRIFT') throw new UnexpectedValueException('existing object drift');
    if ($state === 'S0') {
        $pdo->exec($statements[2]);
        $checkpoint = waw_migration_snapshot($pdo,$schema);
        if ($checkpoint['recovery_state'] !== 'S1' || $checkpoint['row_count'] !== 0
            || $checkpoint['sessions_row_count'] !== $pre['sessions_row_count']) throw new RuntimeException('marker checkpoint verification failed');
    }
    $pdo->exec($statements[3]);
    $post = waw_migration_snapshot($pdo,$schema);
    if ($post['recovery_state'] !== 'S2' || $post['row_count'] !== 0
        || $post['sessions_row_count'] !== $pre['sessions_row_count']) throw new RuntimeException('post-apply exact empty S2 verification failed');
    return ['pre'=>$pre,'post'=>$post,'resumed_from'=>$state];
}

function waw_migration_lock(PDO $pdo): bool
{
    $s=$pdo->prepare('SELECT GET_LOCK(?,0)');
    return $s->execute([MP_WAW_MIGRATION_LOCK]) && (int)$s->fetchColumn()===1;
}
function waw_migration_unlock(PDO $pdo): void
{
    try { $s=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $s->execute([MP_WAW_MIGRATION_LOCK]); } catch (Throwable) { }
}

function waw_manifest_errors(array $manifest): array
{
    $expected=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_WAW_MIGRATION_ID,
        'targetSha'=>$manifest['targetSha']??null,'repoPath'=>MP_WAW_MIGRATION_REPO_PATH,
        'fileName'=>basename(MP_WAW_MIGRATION_REPO_PATH),'fullSha256'=>MP_WAW_MIGRATION_FULL_SHA256,
        'execSha256'=>MP_WAW_MIGRATION_EXEC_SHA256,'mode'=>MP_WAW_MIGRATION_MODE,'sizeBytes'=>MP_WAW_MIGRATION_SIZE_BYTES];
    return $manifest === $expected && is_string($manifest['targetSha'] ?? null)
        && preg_match('/^[0-9a-f]{40}$/D',$manifest['targetSha'])===1 ? [] : ['manifest values or key order mismatch'];
}
