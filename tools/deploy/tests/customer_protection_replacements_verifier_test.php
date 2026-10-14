<?php
declare(strict_types=1);
require_once __DIR__.'/../customer_protection_replacements_migration_contract.php';
$checks=0;
function replacement_migration_check(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException($name);$checks++;}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_CPRM_MIGRATION_REPO_PATH);
replacement_migration_check(cprm_payload_errors($sql,true)===[],'exact payload bytes');
replacement_migration_check(cprm_payload_errors($sql."\n",true)!==[],'extra bytes refused');
replacement_migration_check(cprm_payload_errors(str_replace('ON DELETE RESTRICT','ON DELETE CASCADE',$sql),true)!==[],'weakened retention refused');
replacement_migration_check(cprm_payload_errors(str_replace('UNIQUE KEY uq_cpr_original (tenant_id, original_intent_id),','KEY uq_cpr_original (tenant_id, original_intent_id),',$sql),true)!==[],
    'a second replacement of one original intent is refused');
replacement_migration_check(cprm_payload_errors(str_replace("MESSAGE_TEXT='Original-unit replacement relationships are immutable'","MESSAGE_TEXT='mutable'",$sql),true)!==[],'changed guard refused');
replacement_migration_check(MP_CPRM_MIGRATION_EXEC_SHA256===MP_CPRM_MIGRATION_FULL_SHA256 && str_starts_with($sql,MP_CPRM_MIGRATION_START_MARKER),
    'the payload starts at its marker, so it is its own executable section');
replacement_migration_check(!str_contains($sql,'-- ') && substr_count($sql,'/*')===2 && substr_count($sql,'*/')===2,'block comments only');
$s=cso_split_statements(cso_exec_section($sql));
replacement_migration_check(cprm_payload_shape_ok($s),'two tables and five guards');
replacement_migration_check(!cprm_payload_shape_ok([...$s,'DELETE FROM customer_benefit_protection_intents']),'additional mutation refused');
replacement_migration_check(!cprm_payload_shape_ok(array_slice($s,0,-1)),'a missing guard is refused');
$catalog=cprm_expected_catalog('synthetic_test');
replacement_migration_check(array_keys($catalog['tables'])===MP_CPRM_TABLES,'exact table set');
$names=MP_CPRM_TRIGGERS;sort($names,SORT_STRING);
replacement_migration_check(array_keys($catalog['triggers'])===$names,'every retention guard pinned in binary name order');
foreach($catalog['tables'] as $table=>$signature) replacement_migration_check(isset($signature['columns']['tenant_id']),'tenant-owned: '.$table);
$relationship=$catalog['tables']['customer_protection_replacements'];
replacement_migration_check($relationship['indexes']['uq_cpr_original']['columns']===['tenant_id','original_intent_id']
    && $relationship['indexes']['uq_cpr_new']['columns']===['tenant_id','new_intent_id']
    && $relationship['indexes']['uq_cpr_request_key']['columns']===['tenant_id','replacement_request_key'],
    'one relationship per original intent, per new intent and per replacement key pinned');
replacement_migration_check($relationship['foreign_keys']['fk_cpr_original']['referenced_table']==='customer_benefit_protection_intents'
    && $relationship['foreign_keys']['fk_cpr_new']['referenced_table']==='customer_benefit_protection_intents'
    && $relationship['foreign_keys']['fk_cpr_old_deployment']['referenced_table']==='bitdefender_deployments'
    && isset($relationship['checks']['ck_cpr_scope']),'both intents, the OLD job and the distinct-computer scope pinned');
// Every pinned guard body is exactly the payload's own trigger text: the catalog cannot pin a weaker guard.
foreach(array_slice($s,2+count(MP_CPRM_TABLES)) as $statement){
    replacement_migration_check(preg_match('/^CREATE TRIGGER ([a-z_]+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE) ON ([a-z_]+) FOR EACH ROW\s+(.*)$/s',$statement,$m)===1,'guard shape '.$statement);
    replacement_migration_check(($catalog['triggers'][$m[1]]??null)===['EVENT_MANIPULATION'=>$m[3],'EVENT_OBJECT_TABLE'=>$m[4],'ACTION_TIMING'=>$m[2],'ACTION_STATEMENT'=>trim($m[5])],
        'catalog guard equals payload: '.$m[1]);
    replacement_migration_check(in_array($m[1],$catalog['tables'][$m[4]]['triggers'],true),'guard listed on its table: '.$m[1]);
}
$m=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CPRM_MIGRATION_ID,'targetSha'=>str_repeat('a',40),
    'repoPath'=>MP_CPRM_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CPRM_MIGRATION_REPO_PATH),'fullSha256'=>MP_CPRM_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_CPRM_MIGRATION_EXEC_SHA256,'mode'=>MP_CPRM_MIGRATION_MODE,'sizeBytes'=>MP_CPRM_MIGRATION_SIZE_BYTES];
replacement_migration_check(cprm_manifest_errors($m)===[],'exact source-bound manifest');
foreach(['migrationId'=>'customer_benefit_protection','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value){
    $bad=$m;$bad[$key]=$value;replacement_migration_check(cprm_manifest_errors($bad)!==[],'changed '.$key.' refused');
}
echo "PASS customer protection replacements migration: $checks checks\n";
