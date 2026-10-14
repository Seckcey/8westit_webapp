<?php
declare(strict_types=1);
require_once __DIR__.'/../customer_benefit_protection_migration_contract.php';
$checks=0;
function benefit_migration_check(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException($name);$checks++;}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_CBPM_MIGRATION_REPO_PATH);
benefit_migration_check(cbpm_payload_errors($sql,true)===[],'exact payload bytes');
benefit_migration_check(cbpm_payload_errors($sql."\n",true)!==[],'extra bytes refused');
benefit_migration_check(cbpm_payload_errors(str_replace('ON DELETE RESTRICT','ON DELETE CASCADE',$sql),true)!==[],'weakened retention refused');
benefit_migration_check(cbpm_payload_errors(str_replace("MESSAGE_TEXT='Physical bindings are permanent'","MESSAGE_TEXT='Physical bindings are mutable'",$sql),true)!==[],'changed guard refused');
benefit_migration_check(MP_CBPM_MIGRATION_EXEC_SHA256===MP_CBPM_MIGRATION_FULL_SHA256 && str_starts_with($sql,MP_CBPM_MIGRATION_START_MARKER),
    'the payload starts at its marker, so it is its own executable section');
$s=cso_split_statements(cso_exec_section($sql));
benefit_migration_check(cbpm_payload_shape_ok($s),'six tables and fourteen guards');
benefit_migration_check(!cbpm_payload_shape_ok([...$s,'DELETE FROM clients']),'additional mutation refused');
benefit_migration_check(!cbpm_payload_shape_ok(array_slice($s,0,-1)),'a missing guard is refused');
$catalog=cbpm_expected_catalog('synthetic_test');
benefit_migration_check(array_keys($catalog['tables'])===MP_CBPM_TABLES,'exact table set');
$names=MP_CBPM_TRIGGERS;sort($names,SORT_STRING);
benefit_migration_check(array_keys($catalog['triggers'])===$names,'every retention guard pinned in binary name order');
foreach($catalog['tables'] as $table=>$signature) benefit_migration_check(isset($signature['columns']['tenant_id']),'tenant-owned: '.$table);
benefit_migration_check(isset($catalog['tables']['customer_physical_bindings']['checks']['ck_cpb_namespace'])
    && isset($catalog['tables']['customer_physical_binding_aliases']['generated']['current_binding_id'])
    && isset($catalog['tables']['customer_benefit_owner_requests']['generated']['current_agent_id']),
    'namespaced identity, one current alias and one current owner request pinned');
// Every pinned guard body is exactly the payload's own trigger text: the catalog cannot pin a weaker guard.
foreach(array_slice($s,2+count(MP_CBPM_TABLES)) as $statement){
    benefit_migration_check(preg_match('/^CREATE TRIGGER ([a-z_]+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE) ON ([a-z_]+) FOR EACH ROW\s+(.*)$/s',$statement,$m)===1,'guard shape '.$statement);
    benefit_migration_check(($catalog['triggers'][$m[1]]??null)===['EVENT_MANIPULATION'=>$m[3],'EVENT_OBJECT_TABLE'=>$m[4],'ACTION_TIMING'=>$m[2],'ACTION_STATEMENT'=>trim($m[5])],
        'catalog guard equals payload: '.$m[1]);
    benefit_migration_check(in_array($m[1],$catalog['tables'][$m[4]]['triggers'],true),'guard listed on its table: '.$m[1]);
}
$m=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CBPM_MIGRATION_ID,'targetSha'=>str_repeat('a',40),
    'repoPath'=>MP_CBPM_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CBPM_MIGRATION_REPO_PATH),'fullSha256'=>MP_CBPM_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_CBPM_MIGRATION_EXEC_SHA256,'mode'=>MP_CBPM_MIGRATION_MODE,'sizeBytes'=>MP_CBPM_MIGRATION_SIZE_BYTES];
benefit_migration_check(cbpm_manifest_errors($m)===[],'exact source-bound manifest');
foreach(['migrationId'=>'customer_security_orders','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value){
    $bad=$m;$bad[$key]=$value;benefit_migration_check(cbpm_manifest_errors($bad)!==[],'changed '.$key.' refused');
}
echo "PASS customer benefit protection migration: $checks checks\n";
