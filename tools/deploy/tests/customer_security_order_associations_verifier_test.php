<?php
declare(strict_types=1);
require_once __DIR__.'/../customer_security_order_associations_migration_contract.php';
$checks=0;
function association_migration_check(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException($name);$checks++;}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_CSOA_MIGRATION_REPO_PATH);
association_migration_check(csoa_payload_errors($sql,true)===[],'exact payload bytes');
association_migration_check(csoa_payload_errors($sql."\n",true)!==[],'extra bytes refused');
association_migration_check(csoa_payload_errors(str_replace('UNIQUE KEY uq_csoa_order (tenant_id,commercial_reference)','UNIQUE KEY uq_csoa_order (tenant_id,commercial_reference,allocation_id)',$sql),true)!==[],
    'a second key per original order is refused');
association_migration_check(MP_CSOA_MIGRATION_EXEC_SHA256===MP_CSOA_MIGRATION_FULL_SHA256 && str_starts_with($sql,MP_CSOA_MIGRATION_START_MARKER),
    'the payload starts at its marker, so it is its own executable section');
association_migration_check(!str_contains($sql,'-- ') && substr_count($sql,'/*')===2 && substr_count($sql,'*/')===2,'block comments only');
$s=csoa_split_statements(cso_exec_section($sql));
association_migration_check(csoa_payload_shape_ok($s),'two pinned tables');
association_migration_check(!csoa_payload_shape_ok([...$s,'DELETE FROM customer_security_orders']),'additional mutation refused');
association_migration_check(!csoa_payload_shape_ok(array_slice($s,0,-1)),'a missing table is refused');
$catalog=csoa_expected_catalog('synthetic_test');
association_migration_check(array_keys($catalog['tables'])===MP_CSOA_TABLES && $catalog['triggers']===[],'exact table set and no guard');
association_migration_check($catalog['tables']['customer_security_order_associations']['indexes']['uq_csoa_order']['columns']===['tenant_id','commercial_reference']
    && $catalog['tables']['customer_security_order_association_assertions']['indexes']['uq_csoaa_assertion']['columns']===['tenant_id','assertion_sha256'],
    'one key per original order and one retained row per assertion hash pinned');
association_migration_check(isset($catalog['tables']['customer_security_order_associations']['checks']['ck_csoa_state'])
    && $catalog['tables']['customer_security_order_associations']['foreign_keys']['fk_csoa_root']['referenced_table']==='customer_security_orders',
    'pending/associated state and original root order pinned');
$m=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CSOA_MIGRATION_ID,'targetSha'=>str_repeat('a',40),
    'repoPath'=>MP_CSOA_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CSOA_MIGRATION_REPO_PATH),'fullSha256'=>MP_CSOA_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_CSOA_MIGRATION_EXEC_SHA256,'mode'=>MP_CSOA_MIGRATION_MODE,'sizeBytes'=>MP_CSOA_MIGRATION_SIZE_BYTES];
association_migration_check(csoa_manifest_errors($m)===[],'exact source-bound manifest');
foreach(['migrationId'=>'customer_security_orders','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value){
    $bad=$m;$bad[$key]=$value;association_migration_check(csoa_manifest_errors($bad)!==[],'changed '.$key.' refused');
}
echo "PASS customer security order association migration: $checks checks\n";
