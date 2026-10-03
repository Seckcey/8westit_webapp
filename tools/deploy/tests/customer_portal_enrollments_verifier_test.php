<?php
declare(strict_types=1);
require_once __DIR__.'/../customer_portal_enrollments_migration_contract.php';
$checks=0;
function enrollment_contract_check(bool $ok,string $label):void {
    global $checks; if(!$ok)throw new RuntimeException($label); $checks++;
}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_CPE_MIGRATION_REPO_PATH);
enrollment_contract_check(cpe_payload_errors($sql,true)===[],'exact bytes and hashes');
enrollment_contract_check(cpe_payload_errors($sql."\n",true)!==[],'extra bytes refused');
enrollment_contract_check(cpe_payload_errors(str_replace('14400','86400',$sql),true)!==[],'weakened lifetime refused');
$statements=cpe_split_statements(cpe_exec_section($sql));
enrollment_contract_check(cpe_payload_shape_ok($statements),'one additive table only');
enrollment_contract_check(!cpe_payload_shape_ok([...$statements,'DELETE FROM clients']),'extra mutation refused');
$tables=cpe_expected_tables('synthetic_test');
enrollment_contract_check(array_keys($tables)===['customer_portal_enrollments'],'exact table set');
enrollment_contract_check(count($tables['customer_portal_enrollments']['checks'])===2,'expiry and role expressions pinned');
$manifest=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CPE_MIGRATION_ID,
    'targetSha'=>str_repeat('a',40),'repoPath'=>MP_CPE_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CPE_MIGRATION_REPO_PATH),
    'fullSha256'=>MP_CPE_MIGRATION_FULL_SHA256,'execSha256'=>MP_CPE_MIGRATION_EXEC_SHA256,
    'mode'=>MP_CPE_MIGRATION_MODE,'sizeBytes'=>MP_CPE_MIGRATION_SIZE_BYTES];
enrollment_contract_check(cpe_manifest_errors($manifest)===[],'manifest exact source binding');
foreach(['migrationId'=>'westy_alert_queue','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value) {
    $bad=$manifest;$bad[$key]=$value;enrollment_contract_check(cpe_manifest_errors($bad)!==[],'changed '.$key.' refused');
}
$manifest['extra']='unexpected';enrollment_contract_check(cpe_manifest_errors($manifest)!==[],'extra authority refused');
echo "PASS customer enrollment migration contract: $checks checks\n";
