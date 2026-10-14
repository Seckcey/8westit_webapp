<?php
declare(strict_types=1);
require_once __DIR__.'/../customer_benefit_employee_attributions_migration_contract.php';
$checks=0;
function attribution_migration_check(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException($name);$checks++;}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_CBEAM_MIGRATION_REPO_PATH);
attribution_migration_check(cbeam_payload_errors($sql,true)===[],'exact payload bytes');
attribution_migration_check(cbeam_payload_errors($sql."\n",true)!==[],'extra bytes refused');
attribution_migration_check(cbeam_payload_errors(str_replace('ON DELETE RESTRICT','ON DELETE CASCADE',$sql),true)!==[],'weakened retention refused');
attribution_migration_check(cbeam_payload_errors(str_replace('UNIQUE KEY uq_cbea_owner_request (tenant_id, owner_request_id),','KEY uq_cbea_owner_request (tenant_id, owner_request_id),',$sql),true)!==[],
    'a second attribution of one owner request is refused');
attribution_migration_check(cbeam_payload_errors(str_replace('AND r.superseded_at IS NULL) THEN','AND 1=1) THEN',$sql),true)!==[],'a weakened parent-equality guard is refused');
attribution_migration_check(cbeam_payload_errors(str_replace("MESSAGE_TEXT='Employee attributions are immutable'","MESSAGE_TEXT='mutable'",$sql),true)!==[],'changed guard refused');
attribution_migration_check(MP_CBEAM_MIGRATION_EXEC_SHA256===MP_CBEAM_MIGRATION_FULL_SHA256 && str_starts_with($sql,MP_CBEAM_MIGRATION_START_MARKER),
    'the payload starts at its marker, so it is its own executable section');
attribution_migration_check(!str_contains($sql,'-- ') && substr_count($sql,'/*')===2 && substr_count($sql,'*/')===2,'block comments only');
attribution_migration_check(!str_contains($sql,'ALTER TABLE') && !str_contains($sql,'customer_benefit_owner_requests (')
    && substr_count($sql,'CREATE TABLE')===1,'the owner request table, payload, role and keys are not altered');
$s=cso_split_statements(cso_exec_section($sql));
attribution_migration_check(cbeam_payload_shape_ok($s),'one table and three guards');
attribution_migration_check(!cbeam_payload_shape_ok([...$s,'DELETE FROM customer_benefit_owner_requests']),'additional mutation refused');
attribution_migration_check(!cbeam_payload_shape_ok(array_slice($s,0,-1)),'a missing guard is refused');
$catalog=cbeam_expected_catalog('synthetic_test');
attribution_migration_check(array_keys($catalog['tables'])===MP_CBEAM_TABLES,'exact table set');
$names=MP_CBEAM_TRIGGERS;sort($names,SORT_STRING);
attribution_migration_check(array_keys($catalog['triggers'])===$names,'every guard pinned in binary name order');
$attribution=$catalog['tables']['customer_benefit_employee_attributions'];
attribution_migration_check(isset($attribution['columns']['tenant_id'],$attribution['columns']['actor_subject'],$attribution['columns']['beneficiary_subject'])
    && !isset($attribution['columns']['beneficiary_role']) && !isset($attribution['columns']['role']),
    'tenant-owned, with separate actor and beneficiary snapshots and no role DTO');
attribution_migration_check($attribution['indexes']['uq_cbea_owner_request']['columns']===['tenant_id','owner_request_id']
    && $attribution['indexes']['uq_cbea_request']['columns']===['tenant_id','client_id','request_hash'],
    'one attribution per owner request and per employee request key pinned');
attribution_migration_check($attribution['foreign_keys']['fk_cbea_owner_request']['referenced_table']==='customer_benefit_owner_requests'
    && $attribution['foreign_keys']['fk_cbea_owner_request']['delete_rule']==='RESTRICT'
    && isset($attribution['checks']['ck_cbea_scope'],$attribution['checks']['ck_cbea_versions']),'the actual parent, retention and the scope/version checks pinned');
// Every pinned guard body is exactly the payload's own trigger text: the catalog cannot pin a weaker guard.
foreach(array_slice($s,2+count(MP_CBEAM_TABLES)) as $statement){
    attribution_migration_check(preg_match('/^CREATE TRIGGER ([a-z_]+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE) ON ([a-z_]+) FOR EACH ROW\s+(.*)$/s',$statement,$m)===1,'guard shape '.$statement);
    attribution_migration_check(($catalog['triggers'][$m[1]]??null)===['EVENT_MANIPULATION'=>$m[3],'EVENT_OBJECT_TABLE'=>$m[4],'ACTION_TIMING'=>$m[2],'ACTION_STATEMENT'=>trim($m[5])],
        'catalog guard equals payload: '.$m[1]);
    attribution_migration_check(in_array($m[1],$catalog['tables'][$m[4]]['triggers'],true),'guard listed on its table: '.$m[1]);
}
$m=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CBEAM_MIGRATION_ID,'targetSha'=>str_repeat('a',40),
    'repoPath'=>MP_CBEAM_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CBEAM_MIGRATION_REPO_PATH),'fullSha256'=>MP_CBEAM_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_CBEAM_MIGRATION_EXEC_SHA256,'mode'=>MP_CBEAM_MIGRATION_MODE,'sizeBytes'=>MP_CBEAM_MIGRATION_SIZE_BYTES];
attribution_migration_check(cbeam_manifest_errors($m)===[],'exact source-bound manifest');
foreach(['migrationId'=>'customer_benefit_protection','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value){
    $bad=$m;$bad[$key]=$value;attribution_migration_check(cbeam_manifest_errors($bad)!==[],'changed '.$key.' refused');
}
echo "PASS customer benefit employee attributions migration: $checks checks\n";
