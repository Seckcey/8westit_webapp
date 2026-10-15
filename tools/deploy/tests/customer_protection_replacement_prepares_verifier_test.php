<?php
declare(strict_types=1);
require_once __DIR__.'/../customer_protection_replacement_prepares_migration_contract.php';
$checks=0;
function prepares_migration_check(bool $ok,string $name):void {global $checks;if(!$ok)throw new RuntimeException($name);$checks++;}
$sql=(string)file_get_contents(dirname(__DIR__,3).'/'.MP_CPRPM_MIGRATION_REPO_PATH);
prepares_migration_check(cprpm_payload_errors($sql,true)===[],'exact payload bytes');
prepares_migration_check(cprpm_payload_errors($sql."\n",true)!==[],'extra bytes refused');
prepares_migration_check(cprpm_payload_errors(str_replace('ON DELETE RESTRICT','ON DELETE CASCADE',$sql),true)!==[],'weakened retention refused');
prepares_migration_check(cprpm_payload_errors(str_replace('UNIQUE KEY uq_cprs_new (tenant_id, new_intent_id),','KEY uq_cprs_new (tenant_id, new_intent_id),',$sql),true)!==[],
    'a second step for one NEW intent is refused');
prepares_migration_check(cprpm_payload_errors(str_replace('UNIQUE KEY uq_cprh_revision','KEY uq_cprh_revision',$sql),true)!==[],
    'a second head at one revision (a lost compare-and-set) is refused');
prepares_migration_check(cprpm_payload_errors(str_replace('expires_at <= observed_at + 30','expires_at <= observed_at + 300',$sql),true)!==[],
    'a longer grant window is refused');
prepares_migration_check(cprpm_payload_errors(str_replace("MESSAGE_TEXT='Replacement steps are immutable'","MESSAGE_TEXT='mutable'",$sql),true)!==[],'changed guard refused');
// MySQL accepts a CHECK that is UNKNOWN: every nullable proof term carries its own NOT NULL guard, so a missing proof is FALSE.
$nullGuards=['AND old_evidence_revision IS NOT NULL '=>'','AND old_evidence_sha256 IS NOT NULL '=>'','AND current_allocation_revision IS NOT NULL '=>'',
    'AND expires_at IS NOT NULL '=>'','(allocation_id IS NOT NULL AND '=>'(','AND allocation_revision IS NOT NULL '=>'','AND commit_sha256 IS NOT NULL '=>''];
foreach($nullGuards as $guard=>$without){
    prepares_migration_check(substr_count($sql,$guard)===1 && cprpm_payload_errors(str_replace($guard,$without,$sql),true)!==[],'a removed NULL guard is refused: '.$guard);
}
prepares_migration_check(MP_CPRPM_MIGRATION_EXEC_SHA256===MP_CPRPM_MIGRATION_FULL_SHA256 && str_starts_with($sql,MP_CPRPM_MIGRATION_START_MARKER),
    'the payload starts at its marker, so it is its own executable section');
prepares_migration_check(!str_contains($sql,'-- ') && substr_count($sql,'/*')===2 && substr_count($sql,'*/')===2,'block comments only');
prepares_migration_check(!preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+[a-z_]+\s+SET|DELETE\s+FROM|DROP|ALTER|TRUNCATE|RENAME)\b/i',$sql),
    'no data or existing-object mutation');
$s=cso_split_statements(cso_exec_section($sql));
prepares_migration_check(cprpm_payload_shape_ok($s),'three tables and six guards');
prepares_migration_check(!cprpm_payload_shape_ok([...$s,'DELETE FROM customer_benefit_protection_intents']),'additional mutation refused');
prepares_migration_check(!cprpm_payload_shape_ok(array_slice($s,0,-1)),'a missing guard is refused');
$catalog=cprpm_expected_catalog('synthetic_test');
prepares_migration_check(array_keys($catalog['tables'])===MP_CPRPM_TABLES,'exact table set');
$names=MP_CPRPM_TRIGGERS;sort($names,SORT_STRING);
prepares_migration_check(array_keys($catalog['triggers'])===$names,'every retention guard pinned in binary name order');
foreach($catalog['tables'] as $table=>$signature) prepares_migration_check(isset($signature['columns']['tenant_id']),'tenant-owned: '.$table);
$steps=$catalog['tables']['customer_protection_replacement_steps'];
prepares_migration_check($steps['indexes']['uq_cprs_new']['columns']===['tenant_id','new_intent_id']
    && $steps['indexes']['uq_cprs_request_key']['columns']===['tenant_id','step_request_key']
    && $steps['indexes']['uq_cprs_step']['columns']===['step_id'],'one step per NEW intent and per step request key pinned');
prepares_migration_check($steps['foreign_keys']['fk_cprs_root']['referenced_table']==='customer_benefit_protection_intents'
    && $steps['foreign_keys']['fk_cprs_from']['referenced_table']==='customer_benefit_protection_intents'
    && $steps['foreign_keys']['fk_cprs_new']['referenced_table']==='customer_benefit_protection_intents'
    && $steps['foreign_keys']['fk_cprs_predecessor']['referenced_table']==='customer_protection_replacement_steps'
    && isset($steps['checks']['ck_cprs_scope']),'the root, current leaf, NEW intent, predecessor and distinct-computer scope pinned');
$heads=$catalog['tables']['customer_protection_replacement_heads'];
prepares_migration_check($heads['indexes']['uq_cprh_revision']['columns']===['tenant_id','protection_resource_id','head_revision']
    && $heads['columns']['pending_step_id']['nullable'] && $heads['columns']['completed_step_id']['nullable'],
    'one head per unit revision with at most a pending or a completed step pinned');
$events=$catalog['tables']['customer_protection_replacement_step_events'];
prepares_migration_check(str_starts_with($events['columns']['event_kind']['type'],"enum('proposed','prepared','job_created','link_prepared','completed','withdrawn')")
    && isset($events['checks']['ck_cprse_grant'],$events['checks']['ck_cprse_job'],$events['checks']['ck_cprse_completion'])
    && str_contains($events['checks']['ck_cprse_grant']['clause'],'(`observed_at` + 30)'),
    'the closed event vocabulary and the 30 s consumed-grant window pinned');
foreach(['ck_cprse_grant'=>['grant_sha256','old_evidence_revision','old_evidence_sha256','current_allocation_revision','observed_at','expires_at'],
    'ck_cprse_completion'=>['allocation_id','allocation_revision','commit_sha256']] as $check=>$columns){
    foreach($columns as $column)prepares_migration_check(str_contains($events['checks'][$check]['clause'],'(`'.$column.'` is not null)'),
        'the NULL-total proof guard is pinned: '.$check.' '.$column);
}
// Every pinned guard body is exactly the payload's own trigger text: the catalog cannot pin a weaker guard.
foreach(array_slice($s,2+count(MP_CPRPM_TABLES)) as $statement){
    prepares_migration_check(preg_match('/^CREATE TRIGGER ([a-z_]+) (BEFORE|AFTER) (INSERT|UPDATE|DELETE) ON ([a-z_]+) FOR EACH ROW\s+(.*)$/s',$statement,$m)===1,'guard shape '.$statement);
    prepares_migration_check(($catalog['triggers'][$m[1]]??null)===['EVENT_MANIPULATION'=>$m[3],'EVENT_OBJECT_TABLE'=>$m[4],'ACTION_TIMING'=>$m[2],'ACTION_STATEMENT'=>trim($m[5])],
        'catalog guard equals payload: '.$m[1]);
    prepares_migration_check(in_array($m[1],$catalog['tables'][$m[4]]['triggers'],true),'guard listed on its table: '.$m[1]);
}
$m=['kind'=>'milepost-migration-package','schemaVersion'=>'1.0.0','migrationId'=>MP_CPRPM_MIGRATION_ID,'targetSha'=>str_repeat('a',40),
    'repoPath'=>MP_CPRPM_MIGRATION_REPO_PATH,'fileName'=>basename(MP_CPRPM_MIGRATION_REPO_PATH),'fullSha256'=>MP_CPRPM_MIGRATION_FULL_SHA256,
    'execSha256'=>MP_CPRPM_MIGRATION_EXEC_SHA256,'mode'=>MP_CPRPM_MIGRATION_MODE,'sizeBytes'=>MP_CPRPM_MIGRATION_SIZE_BYTES];
prepares_migration_check(cprpm_manifest_errors($m)===[],'exact source-bound manifest');
foreach(['migrationId'=>'customer_protection_replacements','targetSha'=>'main','repoPath'=>'../outside.sql','mode'=>'100755','sizeBytes'=>1,'fullSha256'=>str_repeat('0',64)] as $key=>$value){
    $bad=$m;$bad[$key]=$value;prepares_migration_check(cprpm_manifest_errors($bad)!==[],'changed '.$key.' refused');
}
echo "PASS customer protection replacement prepares migration: $checks checks\n";
