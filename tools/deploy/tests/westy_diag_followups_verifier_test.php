<?php
/** DB-free checksum, payload, schema-shape, manifest, and applier contract tests. */
declare(strict_types=1);

require_once __DIR__ . '/../westy_diag_followups_migration_contract.php';

$passes=0;
$failures=0;
function wdf_verify_check(bool $condition,string $name): void
{
    global $passes,$failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$root=dirname(__DIR__,3);
$path=$root . '/' . MP_WDF_MIGRATION_REPO_PATH;
$sql=(string)file_get_contents($path);
wdf_verify_check(strlen($sql)===MP_WDF_MIGRATION_SIZE_BYTES
    && hash_equals(MP_WDF_MIGRATION_FULL_SHA256,hash('sha256',$sql))
    && hash_equals(MP_WDF_MIGRATION_EXEC_SHA256,hash('sha256',wdf_exec_section($sql)))
    && wdf_payload_errors($sql,true)===[],
    'migration size, full hash, executable hash, and statement shape are pinned');
$statements=wdf_split_statements(wdf_exec_section($sql));
wdf_verify_check(count($statements)===3 && wdf_payload_shape_ok($statements),
    'payload contains only two session pins and the single ordered CREATE');
$mutated=str_replace('westy_diag_followups','svc_followups',$sql);
wdf_verify_check(wdf_payload_errors($mutated,true)!==[],
    'renamed or repurposed table payload is refused');
$dml=$sql . "\nUPDATE westy_diag_sessions SET status='done';\n";
wdf_verify_check(wdf_payload_errors($dml,true)!==[],
    'appended data mutation is refused by both hashes and shape');
wdf_verify_check(wdf_payload_errors(str_replace('ON DELETE CASCADE','ON DELETE RESTRICT',$sql),true)!==[],
    'a relaxed delete rule is refused by the full payload hash');

wdf_verify_check(array_keys(wdf_expected_followups_columns()) === [
    'id','session_id','seq','question','answer','created_at',
], 'protected schema contract pins every ordered column in the follow-up ledger');
wdf_verify_check(wdf_expected_followups_columns()['answer'] === wdf_column('mediumtext',false,null,'','utf8mb4_0900_ai_ci')
    && wdf_expected_followups_columns()['created_at'] === wdf_column('datetime',false,'current_timestamp','default_generated'),
    'the insert-only answer evidence and UTC creation pin are exact');
wdf_verify_check(wdf_expected_followups_indexes() === [
    'PRIMARY'=>wdf_index(['id'],true),
    'uq_westy_followups_session_seq'=>wdf_index(['session_id','seq'],true),
], 'the (session,seq) follow-up identity is exact');
wdf_verify_check(array_keys(wdf_expected_followups_foreign_keys('synthetic')) === [
    'fk_westy_followups_session',
] && wdf_expected_followups_foreign_keys('synthetic')['fk_westy_followups_session']['delete_rule']==='CASCADE'
    && wdf_expected_followups_foreign_keys('synthetic')['fk_westy_followups_session']['referenced_table']==='westy_diag_sessions',
    'every foreign key and its deliberate ON DELETE rule is pinned');
$catalogFollowups=[
    'exists'=>true,'meta'=>['engine'=>'innodb','collation'=>'utf8mb4_0900_ai_ci'],
    'columns'=>wdf_expected_followups_columns(),'indexes'=>wdf_expected_followups_indexes(),
    'foreign_keys'=>wdf_expected_followups_foreign_keys('synthetic'),'checks'=>[],'triggers'=>[],
];
wdf_verify_check(wdf_table_mismatches(
    $catalogFollowups,wdf_expected_followups_columns(),wdf_expected_followups_indexes(),
    wdf_expected_followups_foreign_keys('synthetic')
)===[], 'an exact follow-ups table closes with no mismatch');
$checked=$catalogFollowups;
$checked['checks']=['chk_unexpected'=>['enforced'=>true]];
wdf_verify_check(wdf_table_mismatches(
    $checked,wdf_expected_followups_columns(),wdf_expected_followups_indexes(),
    wdf_expected_followups_foreign_keys('synthetic')
)===['checks must be absent'], 'an unexpected CHECK or trigger is drift for this additive schema');

$manifest=[
    'kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_WDF_MIGRATION_ID,
    'targetSha'=>str_repeat('a',40),'repoPath'=>MP_WDF_MIGRATION_REPO_PATH,
    'fileName'=>basename(MP_WDF_MIGRATION_REPO_PATH),'fullSha256'=>MP_WDF_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_WDF_MIGRATION_EXEC_SHA256,'mode'=>MP_WDF_MIGRATION_MODE,
    'sizeBytes'=>MP_WDF_MIGRATION_SIZE_BYTES,
];
wdf_verify_check(wdf_manifest_errors($manifest)===[], 'exact closed migration manifest is accepted');
$manifest['migrationId']='westy_diagnostics';
wdf_verify_check(wdf_manifest_errors($manifest)!==[], 'a different migration identity cannot reuse the manifest');

$contract=(string)file_get_contents($root . '/tools/deploy/westy_diag_followups_migration_contract.php');
$applier=(string)file_get_contents($root . '/tools/deploy/apply_westy_diag_followups_migration.php');
wdf_verify_check(str_contains($contract,"\$state==='S0'")
    && str_contains($contract,"\$state==='S1'")
    && str_contains($contract,'post-apply exact empty S1 verification failed')
    && str_contains($contract,'GET_LOCK(?,0)'),
    'contract closes pristine, final, drift, and advisory-lock states');
wdf_verify_check(str_contains($applier,'wdf_payload_errors($sql,true)')
    && str_contains($applier,'wdf_migration_lock($pdo)')
    && !preg_match('/(?:echo|fwrite)[^\n]*(?:pass|dsn)/i',$applier),
    'applier requires exact bytes, a dedicated lock, and never prints credentials');

echo "\n$passes passed, $failures failed\n";
exit($failures===0?0:1);
