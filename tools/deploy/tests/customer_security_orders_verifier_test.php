<?php
declare(strict_types=1);
require_once __DIR__.'/../customer_security_orders_migration_contract.php';
$checks=0;
function order_contract_check(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException($name);$checks++;}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_CSO_MIGRATION_REPO_PATH);
order_contract_check(cso_payload_errors($sql,true)===[],'exact payload bytes');
order_contract_check(cso_payload_errors($sql."\n",true)!==[],'extra bytes refused');
order_contract_check(cso_payload_errors(str_replace('600','86400',$sql),true)!==[],'extended authority refused');
$s=cso_split_statements(cso_exec_section($sql));
order_contract_check(cso_payload_shape_ok($s),'three tables and seven guards');
order_contract_check(!cso_payload_shape_ok([...$s,'DELETE FROM clients']),'additional mutation refused');
$catalog=cso_expected_catalog('synthetic_test');
order_contract_check(array_keys($catalog['tables'])===MP_CSO_TABLES,'exact table set');
order_contract_check(count($catalog['triggers'])===7,'all rollback guards pinned');
order_contract_check(isset($catalog['tables']['customer_security_installations']['generated']['active_agent_id']),'unknown fence expression pinned');
$m=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CSO_MIGRATION_ID,'targetSha'=>str_repeat('a',40),
    'repoPath'=>MP_CSO_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CSO_MIGRATION_REPO_PATH),'fullSha256'=>MP_CSO_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_CSO_MIGRATION_EXEC_SHA256,'mode'=>MP_CSO_MIGRATION_MODE,'sizeBytes'=>MP_CSO_MIGRATION_SIZE_BYTES];
order_contract_check(cso_manifest_errors($m)===[],'exact source-bound manifest');
foreach(['migrationId'=>'customer_device_operations','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value){
    $bad=$m;$bad[$key]=$value;order_contract_check(cso_manifest_errors($bad)!==[],'changed '.$key.' refused');
}
echo "PASS customer security order migration: $checks checks\n";
