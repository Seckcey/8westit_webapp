<?php
/** Independent immutable package/manifest checks; real schema cases live in the MySQL suite. */
declare(strict_types=1);
require_once __DIR__.'/../westy_alert_queue_migration_contract.php';
$checks=0;
function queue_contract_check(bool $ok,string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    $checks++; echo "PASS $label\n";
}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_WAQ_MIGRATION_REPO_PATH);
queue_contract_check(waq_payload_errors($sql,true)===[],'exact bytes, size and two independent hashes match');
queue_contract_check(waq_payload_errors($sql."\n",true)!==[],'trailing payload mutation refuses');
queue_contract_check(waq_payload_errors(str_replace('ON DELETE RESTRICT','ON DELETE CASCADE',$sql),true)!==[],'referential behavior mutation refuses');
$statements=waq_split_statements(waq_exec_section($sql));
queue_contract_check(waq_payload_shape_ok($statements),'only session pins and three ordered additive tables');
queue_contract_check(!waq_payload_shape_ok([...$statements,'DELETE FROM jobs']),'extra application mutation refuses');
$swapped=$statements;[$swapped[2],$swapped[3]]=[$swapped[3],$swapped[2]];
queue_contract_check(!waq_payload_shape_ok($swapped),'wrong dependency order refuses');
$tables=waq_expected_tables('synthetic_test');
queue_contract_check(array_keys($tables)===['westy_alert_queues','westy_alert_queue_items','westy_queue_approvals'],'catalog integrity and exact table set');
$manifest=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_WAQ_MIGRATION_ID,
    'targetSha'=>str_repeat('a',40),'repoPath'=>MP_WAQ_MIGRATION_REPO_PATH,'fileName'=>basename(MP_WAQ_MIGRATION_REPO_PATH),
    'fullSha256'=>MP_WAQ_MIGRATION_FULL_SHA256,'execSha256'=>MP_WAQ_MIGRATION_EXEC_SHA256,
    'mode'=>MP_WAQ_MIGRATION_MODE,'sizeBytes'=>MP_WAQ_MIGRATION_SIZE_BYTES];
queue_contract_check(waq_manifest_errors($manifest)===[],'fixed manifest binds exact source commit and migration');
foreach(['migrationId'=>'repair_execution','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value) {
    $bad=$manifest;$bad[$key]=$value;
    queue_contract_check(waq_manifest_errors($bad)!==[],'manifest refuses changed '.$key);
}
$manifest['extra']='unexpected';
queue_contract_check(waq_manifest_errors($manifest)!==[],'manifest refuses unrecognized authority');
echo "$checks queue migration contract checks passed\n";
