<?php
/** DB-free checksum, payload, schema-shape, manifest, and applier contract tests. */
declare(strict_types=1);

require_once __DIR__ . '/../westy_diagnostics_migration_contract.php';

$passes=0;
$failures=0;
function wd_verify_check(bool $condition,string $name): void
{
    global $passes,$failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$root=dirname(__DIR__,3);
$path=$root . '/' . MP_WD_MIGRATION_REPO_PATH;
$sql=(string)file_get_contents($path);
wd_verify_check(strlen($sql)===MP_WD_MIGRATION_SIZE_BYTES
    && hash_equals(MP_WD_MIGRATION_FULL_SHA256,hash('sha256',$sql))
    && hash_equals(MP_WD_MIGRATION_EXEC_SHA256,hash('sha256',wd_exec_section($sql)))
    && wd_payload_errors($sql,true)===[],
    'migration size, full hash, executable hash, and statement shape are pinned');
$statements=wd_split_statements(wd_exec_section($sql));
wd_verify_check(count($statements)===5 && wd_payload_shape_ok($statements),
    'payload contains only two session pins, the users permission ALTER, and the ordered CREATEs');
$mutated=str_replace('westy_diag_sessions','svc_sessions',$sql);
wd_verify_check(wd_payload_errors($mutated,true)!==[],
    'renamed or repurposed table payload is refused');
$dml=$sql . "\nUPDATE tenants SET status='active';\n";
wd_verify_check(wd_payload_errors($dml,true)!==[],
    'appended data mutation is refused by both hashes and shape');
wd_verify_check(wd_payload_errors(str_replace('AFTER suite_subject','AFTER created_at',$sql),true)!==[],
    'repositioned permission column is refused by the full payload hash');

wd_verify_check(array_keys(wd_expected_sessions_columns()) === [
    'id','tenant_id','user_id','agent_id','problem','status','permission_snapshot','report',
    'created_at','closed_at',
] && array_keys(wd_expected_probes_columns()) === [
    'id','session_id','seq','hypothesis','explanation','script','script_sha256','class','decision',
    'job_id','result_excerpt','created_at','decided_at',
], 'protected schema contract pins every ordered column in both new tables');
wd_verify_check(wd_expected_permission_column() === wd_column("enum('ask','auto','yolo')",false,'ask','','utf8mb4_0900_ai_ci'),
    'the fail-closed ask/auto/yolo permission column is pinned exactly');
wd_verify_check(wd_expected_sessions_indexes() === [
    'PRIMARY'=>wd_index(['id'],true),
    'idx_westy_sessions_agent'=>wd_index(['agent_id'],false),
    'idx_westy_sessions_tenant'=>wd_index(['tenant_id'],false),
    'idx_westy_sessions_user'=>wd_index(['user_id'],false),
] && wd_expected_probes_indexes() === [
    'PRIMARY'=>wd_index(['id'],true),
    'idx_westy_probes_job'=>wd_index(['job_id'],false),
    'uq_westy_probes_session_seq'=>wd_index(['session_id','seq'],true),
], 'session tenancy/history indexes and the probe (session,seq) identity are exact');
wd_verify_check(array_keys(wd_expected_sessions_foreign_keys('synthetic')) === [
    'fk_westy_sessions_agent','fk_westy_sessions_tenant','fk_westy_sessions_user',
] && array_keys(wd_expected_probes_foreign_keys('synthetic')) === [
    'fk_westy_probes_job','fk_westy_probes_session',
] && wd_expected_sessions_foreign_keys('synthetic')['fk_westy_sessions_tenant']['delete_rule']==='RESTRICT'
    && wd_expected_sessions_foreign_keys('synthetic')['fk_westy_sessions_user']['delete_rule']==='SET NULL'
    && wd_expected_sessions_foreign_keys('synthetic')['fk_westy_sessions_agent']['delete_rule']==='CASCADE'
    && wd_expected_probes_foreign_keys('synthetic')['fk_westy_probes_session']['delete_rule']==='CASCADE'
    && wd_expected_probes_foreign_keys('synthetic')['fk_westy_probes_job']['delete_rule']==='SET NULL',
    'every foreign key and its deliberate ON DELETE rule is pinned');
$catalogSessions=[
    'exists'=>true,'meta'=>['engine'=>'innodb','collation'=>'utf8mb4_0900_ai_ci'],
    'columns'=>wd_expected_sessions_columns(),'indexes'=>wd_expected_sessions_indexes(),
    'foreign_keys'=>wd_expected_sessions_foreign_keys('synthetic'),'checks'=>[],'triggers'=>[],
];
wd_verify_check(wd_table_mismatches(
    $catalogSessions,wd_expected_sessions_columns(),wd_expected_sessions_indexes(),
    wd_expected_sessions_foreign_keys('synthetic')
)===[], 'an exact sessions table closes with no mismatch');
$checked=$catalogSessions;
$checked['checks']=['chk_unexpected'=>['enforced'=>true]];
wd_verify_check(wd_table_mismatches(
    $checked,wd_expected_sessions_columns(),wd_expected_sessions_indexes(),
    wd_expected_sessions_foreign_keys('synthetic')
)===['checks must be absent'], 'an unexpected CHECK or trigger is drift for this additive schema');

$manifest=[
    'kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_WD_MIGRATION_ID,
    'targetSha'=>str_repeat('a',40),'repoPath'=>MP_WD_MIGRATION_REPO_PATH,
    'fileName'=>basename(MP_WD_MIGRATION_REPO_PATH),'fullSha256'=>MP_WD_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_WD_MIGRATION_EXEC_SHA256,'mode'=>MP_WD_MIGRATION_MODE,
    'sizeBytes'=>MP_WD_MIGRATION_SIZE_BYTES,
];
wd_verify_check(wd_manifest_errors($manifest)===[], 'exact closed migration manifest is accepted');
$manifest['migrationId']='westy_failure_outbox';
wd_verify_check(wd_manifest_errors($manifest)!==[], 'a different migration identity cannot reuse the manifest');

$contract=(string)file_get_contents($root . '/tools/deploy/westy_diagnostics_migration_contract.php');
$applier=(string)file_get_contents($root . '/tools/deploy/apply_westy_diagnostics_migration.php');
wd_verify_check(str_contains($contract,"\$state==='S0'")
    && str_contains($contract,"\$state==='S1'") && str_contains($contract,"\$state==='S2'")
    && str_contains($contract,"\$state==='S3'")
    && str_contains($contract,'post-permission S1 checkpoint verification failed')
    && str_contains($contract,'post-sessions S2 checkpoint verification failed')
    && str_contains($contract,'post-apply exact empty S3 verification failed')
    && str_contains($contract,'GET_LOCK(?,0)'),
    'contract closes pristine, both ordered partial checkpoints, final, drift, and advisory-lock states');
wd_verify_check(str_contains($applier,'wd_payload_errors($sql,true)')
    && str_contains($applier,'wd_migration_lock($pdo)')
    && !preg_match('/(?:echo|fwrite)[^\n]*(?:pass|dsn)/i',$applier),
    'applier requires exact bytes, a dedicated lock, and never prints credentials');

echo "\n$passes passed, $failures failed\n";
exit($failures===0?0:1);
