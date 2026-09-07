<?php
/** DB-free checksum, closed payload, exact schema and manifest checks. */
declare(strict_types=1);
require_once __DIR__ . '/../westy_alert_workflows_migration_contract.php';
$passes=0; $failures=0;
function waw_check(bool $ok,string $name): void {
    global $passes,$failures;
    if ($ok) { $passes++; echo "PASS $name\n"; } else { $failures++; echo "FAIL $name\n"; }
}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_WAW_MIGRATION_REPO_PATH);
waw_check(waw_payload_errors($sql,true)===[], 'full and executable hashes, size and ordered payload are pinned');
$statements=waw_split_statements(waw_exec_section($sql));
waw_check(count($statements)===4 && waw_payload_shape_ok($statements), 'only session pins, nullable marker ALTER and CREATE are admitted');
waw_check(waw_payload_errors($sql."\nUPDATE westy_diag_sessions SET status='done';\n",true)!==[], 'appended data mutation is refused');
waw_check(waw_payload_errors(str_replace('ON DELETE RESTRICT','ON DELETE CASCADE',$sql),true)!==[], 'changed ownership delete rules are refused');
$reordered=$statements; [$reordered[2],$reordered[3]]=[$reordered[3],$reordered[2]];
waw_check(!waw_payload_shape_ok($reordered), 'CREATE before marker ALTER is refused');
waw_check(waw_marker_column()===wd_column('char(36)',true,null,'','utf8mb4_0900_ai_ci'), 'old sessions receive only a nullable marker with no invented workflow');
waw_check(array_keys(waw_expected_columns())===['id','tenant_id','alert_id','agent_id','session_id','tenant_slug','customer_id','remote_version','remote_state','ticket_id','ticket_url','pending_payload','attempts','next_attempt_at','last_error','created_at','updated_at'], 'all workflow columns and their order are closed');
waw_check(waw_expected_indexes()['uq_westy_workflow_alert']===wd_index(['tenant_id','alert_id'],true)
    && waw_expected_indexes()['uq_westy_workflow_session']===wd_index(['session_id'],true), 'alert and session identities are unique');
$catalog=['exists'=>true,'meta'=>['engine'=>'innodb','collation'=>'utf8mb4_0900_ai_ci'],
    'columns'=>waw_expected_columns(),'indexes'=>waw_expected_indexes(),
    'foreign_keys'=>waw_expected_foreign_keys('synthetic'),'checks'=>[],'triggers'=>[]];
waw_check(wd_table_mismatches($catalog,waw_expected_columns(),waw_expected_indexes(),waw_expected_foreign_keys('synthetic'))===[], 'exact catalog has no drift');
$catalog['triggers']=['unexpected'=>[]];
waw_check(wd_table_mismatches($catalog,waw_expected_columns(),waw_expected_indexes(),waw_expected_foreign_keys('synthetic'))!==[], 'unexpected trigger is drift');
$manifest=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_WAW_MIGRATION_ID,
    'targetSha'=>str_repeat('a',40),'repoPath'=>MP_WAW_MIGRATION_REPO_PATH,'fileName'=>basename(MP_WAW_MIGRATION_REPO_PATH),
    'fullSha256'=>MP_WAW_MIGRATION_FULL_SHA256,'execSha256'=>MP_WAW_MIGRATION_EXEC_SHA256,
    'mode'=>MP_WAW_MIGRATION_MODE,'sizeBytes'=>MP_WAW_MIGRATION_SIZE_BYTES];
waw_check(waw_manifest_errors($manifest)===[], 'exact closed manifest is accepted');
$manifest['untrusted']='ignored?';
waw_check(waw_manifest_errors($manifest)!==[], 'unknown manifest fields are refused');
unset($manifest['untrusted']); $manifest['targetSha']='main';
waw_check(waw_manifest_errors($manifest)!==[], 'mutable refs are refused');
echo "\n$passes passed, $failures failed\n";
exit($failures===0?0:1);
