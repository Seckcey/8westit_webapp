<?php
declare(strict_types=1);
require_once __DIR__.'/../customer_device_operations_migration_contract.php';
$checks=0;
function operation_contract_check(bool $ok,string $label):void {
    global $checks; if(!$ok)throw new RuntimeException($label); $checks++;
}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_CDO_MIGRATION_REPO_PATH);
operation_contract_check(cdo_payload_errors($sql,true)===[],'exact bytes and hashes');
operation_contract_check(cdo_payload_errors($sql."\n",true)!==[],'extra bytes refused');
operation_contract_check(cdo_payload_errors(str_replace('600','86400',$sql),true)!==[],'weakened lifetime refused');
$statements=cdo_split_statements(cdo_exec_section($sql));
operation_contract_check(cdo_payload_shape_ok($statements),'one additive table only');
operation_contract_check(!cdo_payload_shape_ok([...$statements,'DELETE FROM clients']),'extra mutation refused');
$tables=cdo_expected_tables('synthetic_test');
operation_contract_check(array_keys($tables)===['customer_device_operations'],'exact table set');
operation_contract_check(count($tables['customer_device_operations']['checks'])===6,'expiry, role, recipe, state, step and basis expressions pinned');
$manifest=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CDO_MIGRATION_ID,
    'targetSha'=>str_repeat('a',40),'repoPath'=>MP_CDO_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CDO_MIGRATION_REPO_PATH),
    'fullSha256'=>MP_CDO_MIGRATION_FULL_SHA256,'execSha256'=>MP_CDO_MIGRATION_EXEC_SHA256,
    'mode'=>MP_CDO_MIGRATION_MODE,'sizeBytes'=>MP_CDO_MIGRATION_SIZE_BYTES];
operation_contract_check(cdo_manifest_errors($manifest)===[],'manifest exact source binding');
foreach(['migrationId'=>'westy_alert_queue','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value) {
    $bad=$manifest;$bad[$key]=$value;operation_contract_check(cdo_manifest_errors($bad)!==[],'changed '.$key.' refused');
}
$manifest['extra']='unexpected';operation_contract_check(cdo_manifest_errors($manifest)!==[],'extra authority refused');
echo "PASS customer device operation migration contract: $checks checks\n";
