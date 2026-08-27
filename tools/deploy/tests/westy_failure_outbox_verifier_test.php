<?php
/** DB-free checksum, payload, schema-shape, manifest, and applier contract tests. */
declare(strict_types=1);

require_once __DIR__ . '/../westy_failure_outbox_migration_contract.php';

$passes=0;
$failures=0;
function wfo_verify_check(bool $condition,string $name): void
{
    global $passes,$failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$root=dirname(__DIR__,3);
$path=$root . '/' . MP_WFO_MIGRATION_REPO_PATH;
$sql=(string)file_get_contents($path);
wfo_verify_check(strlen($sql)===MP_WFO_MIGRATION_SIZE_BYTES
    && hash_equals(MP_WFO_MIGRATION_FULL_SHA256,hash('sha256',$sql))
    && hash_equals(MP_WFO_MIGRATION_EXEC_SHA256,hash('sha256',wfo_exec_section($sql)))
    && wfo_payload_errors($sql,true)===[],
    'migration size, full hash, executable hash, and statement shape are pinned');
$statements=wfo_split_statements(wfo_exec_section($sql));
wfo_verify_check(count($statements)===4 && wfo_payload_shape_ok($statements),
    'payload contains only two session pins and the ordered health/outbox CREATEs');
$mutated=str_replace('westy_failure_outbox','svc_outbox',$sql);
wfo_verify_check(wfo_payload_errors($mutated,true)!==[],
    'renamed or repurposed table payload is refused');
$dml=$sql . "\nUPDATE tenants SET status='active';\n";
wfo_verify_check(wfo_payload_errors($dml,true)!==[],
    'appended data mutation is refused by both hashes and shape');

wfo_verify_check(array_keys(wfo_expected_health_columns()) === [
    'tenant_id','provider','model','surface','health_state','consecutive_failures','first_failure_at',
    'last_failure_at','last_success_at','last_occurred_at','last_failure_event_id','updated_at',
] && array_keys(wfo_expected_outbox_columns()) === [
    'id','tenant_id','event_id','payload_json','payload_sha256','attempts','max_attempts','last_error',
    'last_http_status','next_attempt_at','delivered_at','dead_lettered_at','created_at',
], 'protected schema contract pins every ordered column in both tables');
wfo_verify_check(wfo_expected_health_indexes() === [
    'PRIMARY'=>wfo_index(['tenant_id','provider','model','surface'],true),
] && wfo_expected_outbox_indexes() === [
    'PRIMARY'=>wfo_index(['id'],true),
    'ix_westy_failure_due'=>wfo_index(['tenant_id','delivered_at','dead_lettered_at','next_attempt_at','id'],false),
    'uq_westy_failure_event'=>wfo_index(['event_id'],true),
], 'provider identity, deterministic event id, and tenant due-order indexes are exact');
wfo_verify_check(array_keys(wfo_expected_health_checks()) === [
    'chk_westy_provider_surface','chk_westy_provider_failure_shape',
] && array_keys(wfo_expected_outbox_checks()) === [
    'chk_westy_failure_attempts','chk_westy_failure_payload_hash',
], 'health invariants, attempt bounds, and frozen payload hash are enforced');
$mysqlHealth="(((`health_state` = _utf8mb4'healthy') and (`consecutive_failures` = 0) "
    . "and (`first_failure_at` is null)) or ((`health_state` = _utf8mb4'failing') "
    . "and (`consecutive_failures` > 0) and (`first_failure_at` is not null) "
    . "and (`last_failure_at` is not null) and (`last_occurred_at` is not null) "
    . "and (`last_failure_event_id` is not null)))";
$expectedHealth=wfo_expected_health_checks()['chk_westy_provider_failure_shape'];
$mysqlRegexp="regexp_like(`payload_sha256`,_utf8mb4'^[0-9a-f]{64}$')";
$expectedRegexp=wfo_expected_outbox_checks()['chk_westy_failure_payload_hash'];
wfo_verify_check(wfo_normalize_check($mysqlHealth)===$expectedHealth
    && wfo_normalize_check($mysqlRegexp)===$expectedRegexp
    && wfo_normalize_check("payload_sha256 REGEXP '^[0-9A-F]{64}$'")!==$expectedRegexp,
    'CHECK canonicalizer accepts MySQL grouping and REGEXP_LIKE but rejects semantic pattern drift');
$healthChecks=[];
foreach (array_reverse(wfo_expected_health_checks(),true) as $name=>$clause) {
    $healthChecks[$name]=['clause'=>$clause,'enforced'=>true];
}
$catalogHealth=[
    'exists'=>true,'meta'=>['engine'=>'innodb','collation'=>'utf8mb4_bin'],
    'columns'=>wfo_expected_health_columns(),'indexes'=>wfo_expected_health_indexes(),
    'foreign_keys'=>wfo_expected_foreign_key('fk_westy_provider_health_tenant','synthetic'),
    'checks'=>$healthChecks,'triggers'=>[],
];
wfo_verify_check(wfo_table_mismatches(
    $catalogHealth,wfo_expected_health_columns(),wfo_expected_health_indexes(),
    wfo_expected_foreign_key('fk_westy_provider_health_tenant','synthetic'),wfo_expected_health_checks()
)===[], 'named CHECK comparison is exact but independent of catalog row order');

$manifest=[
    'kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_WFO_MIGRATION_ID,
    'targetSha'=>str_repeat('a',40),'repoPath'=>MP_WFO_MIGRATION_REPO_PATH,
    'fileName'=>basename(MP_WFO_MIGRATION_REPO_PATH),'fullSha256'=>MP_WFO_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_WFO_MIGRATION_EXEC_SHA256,'mode'=>MP_WFO_MIGRATION_MODE,
    'sizeBytes'=>MP_WFO_MIGRATION_SIZE_BYTES,
];
wfo_verify_check(wfo_manifest_errors($manifest)===[], 'exact closed migration manifest is accepted');
$manifest['migrationId']='managed_customer_outbox';
wfo_verify_check(wfo_manifest_errors($manifest)!==[], 'different outbox identity cannot reuse the manifest');

$contract=(string)file_get_contents($root . '/tools/deploy/westy_failure_outbox_migration_contract.php');
$applier=(string)file_get_contents($root . '/tools/deploy/apply_westy_failure_outbox_migration.php');
wfo_verify_check(str_contains($contract,"\$state==='S0'")
    && str_contains($contract,"\$state==='S1'") && str_contains($contract,"\$state==='S2'")
    && str_contains($contract,'post-health S1 checkpoint verification failed')
    && str_contains($contract,'post-apply exact empty S2 verification failed')
    && str_contains($contract,'GET_LOCK(?,0)'),
    'contract closes pristine, health-first partial, final, drift, checkpoint, and advisory-lock states');
wfo_verify_check(str_contains($applier,'wfo_payload_errors($sql,true)')
    && str_contains($applier,'wfo_migration_lock($pdo)')
    && !preg_match('/(?:echo|fwrite)[^\n]*(?:pass|dsn)/i',$applier),
    'applier requires exact bytes, a dedicated lock, and never prints credentials');

echo "\n$passes passed, $failures failed\n";
exit($failures===0?0:1);
