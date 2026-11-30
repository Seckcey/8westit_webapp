<?php
/** S12. Closed undo metadata, decision precedence, exact material and action classification. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
require_once __DIR__.'/../lib/repair_recipes.php';
require_once __DIR__.'/../lib/self_healing.php';
require_once __DIR__.'/../lib/ai_staff.php';

function undo_check(bool $ok,string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
$checks=0;
$registry=westy_repair_rollbacks();
$expected=['undo_start_spooler'=>['prestate_probe'=>'service_state','when'=>['status'=>['Running'],'start_type'=>['Automatic','Manual']]]];
foreach (['wuauserv','BITS'] as $name) $expected['undo_update_service_'.strtolower($name)]=['prestate_probe'=>'update_service_repair',
    'when'=>['name'=>[$name],'start_type'=>['Disabled'],'workstation'=>[true],'policy_managed'=>[false],'action'=>['restore_start_type'],'reason'=>['disabled']]];
undo_check($registry===$expected,'three exact reviewed undo conditions');
$reasons=westy_repair_rollback_reasons();
foreach (westy_repair_recipes() as $recipe) {
    if ($recipe['rollback']===null) {
        undo_check(isset($reasons[$recipe['rollback_reason']]),'reason for recipe without an undo');
    } else {
        undo_check(!array_key_exists('rollback_reason',$recipe) && $registry[$recipe['rollback']]['prestate_probe']===$recipe['prestate_probe'],
            'recipe declares one undo for its probe');
    }
}
$rule='svc_running:Spooler';
$spooler=westy_repair_recipe($rule);
$entry=westy_repair_rollback_catalog($spooler);
undo_check($entry['key']==='undo_start_spooler' && $entry['name']==='Undo — Start Print Spooler' && $entry['language']==='powershell'
    && $entry['category']==='remediation' && $entry['risk_level']==='low' && !isset($entry['self_heal']),'catalog metadata');
$capture=static function(string $status,string $type): array {
    $json=json_encode(['name'=>'Spooler','status'=>$status,'start_type'=>$type],JSON_THROW_ON_ERROR);
    return ['prestate_state'=>'captured','prestate_json'=>$json,'prestate_sha256'=>hash('sha256',$json)];
};
$good=$capture('Running','Automatic');
$checkDecision=static function(array $attempt,bool $verified,bool $lineage,mixed $after,string $state,?string $reason,
    ?array $recipe=null,string $key='svc_running:Spooler') use ($spooler): void {
    $result=westy_repair_rollback_decision($recipe??$spooler,$key,$attempt,$verified,$lineage,$after);
    undo_check($result===['state'=>$state,'reason'=>$reason],'decision '.$key.' '.$state.' / '.$reason);
};
$notRun=array_replace($good,['prestate_state'=>'not_run']);
$checkDecision($notRun,true,false,1,'not_needed','sustained_monitoring');
$checkDecision($notRun,false,false,1,'not_needed','fix_not_run');
foreach (['disk_pct:C:'=>'deleted_files_not_restorable','disk_free_gb:C:'=>'deleted_files_not_restorable',
    'custom_restart_overdue_days:Windows'=>'restart_not_reversible',
    'custom_component_cleanup_due:C:'=>'removed_components_not_restorable',
    'custom_print_jobs_stuck:Spooler'=>'deleted_print_jobs_not_restorable',
    'av_signature_age_days:Microsoft Defender Antivirus'=>'rollback_lowers_protection'] as $key=>$reason) {
    $checkDecision($good,false,false,1,'none_declared',$reason,westy_repair_recipe($key),$key);
    $checkDecision($notRun,false,false,null,'not_needed','fix_not_run',westy_repair_recipe($key),$key);
}
$checkDecision(array_replace($good,['prestate_state'=>'invalid']),false,false,1,'unavailable','lineage_changed');
foreach ([null,'missing','invalid'] as $state)
    $checkDecision(array_replace($good,['prestate_state'=>$state]),false,true,1,'unavailable','prestate_not_recorded');
foreach (['prestate_json'=>$capture('Stopped','Automatic')['prestate_json'],'prestate_sha256'=>str_repeat('0',64)] as $key=>$value)
    $checkDecision(array_replace($good,[$key=>$value]),false,true,1,'unavailable','prestate_not_recorded');
foreach ([$good['prestate_json']."\nignored",str_replace('Spooler','BITS',$good['prestate_json']),'{"status":"Running"}'] as $invalid)
    $checkDecision(array_replace($good,['prestate_json'=>$invalid,'prestate_sha256'=>hash('sha256',$invalid)]),false,true,null,'unavailable','prestate_not_recorded');
$checkDecision($good,false,true,1,'unavailable','prestate_not_recorded',array_replace($spooler,['prestate_probe'=>'defender_signatures']));
$fields=westy_repair_prestate_kinds()['service_state'];
foreach ($fields['status']['enum'] as $status) foreach ($fields['start_type']['enum'] as $type) {
    $r=$capture($status,$type);
    if ($status==='Running' && in_array($type,['Manual','Automatic'],true)) {
        foreach ([null,0,0.99,2,'unknown'] as $after) $checkDecision($r,false,true,$after,'pending',null);
        $checkDecision($r,false,true,'1.0000','not_needed','service_running_after');
    } else $checkDecision($r,false,true,1,'not_applicable','service_not_running_before');
}
$finish='2026-11-18 08:00:10'; $now=strtotime('2026-11-18 08:00:20 UTC');
foreach ([null,'2026-11-18 08:00:09',$finish,'2026-11-18 08:00:21','invalid'] as $at)
    undo_check(westy_repair_after_value(['finished_at'=>$finish,'last_eval_at'=>$at,'last_val'=>1],$now)===null,'sample is not after the fix');
undo_check(westy_repair_after_value(['finished_at'=>$finish,'last_eval_at'=>'2026-11-18 08:00:11','last_val'=>1],$now)===1,'actual later sample');

function tenant_require(): int { return 1; }
function tenant_query(PDO $p,string $sql,array $params): PDOStatement
{
    $q=$p->prepare($sql); $q->execute($params); return $q;
}
$p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$p->exec("CREATE TABLE westy_repair_attempts(tenant_id INTEGER,automation_run_id INTEGER);
    CREATE TABLE automation_run_outcomes(automation_run_id INTEGER,trigger_rule_key TEXT);
    CREATE TABLE jobs AS SELECT CAST(17 AS INTEGER) AS id,CAST(8 AS INTEGER) AS agent_id,CAST(NULL AS TEXT) AS payload;
    INSERT INTO westy_repair_attempts VALUES(1,9),(2,10);
    INSERT INTO automation_run_outcomes VALUES(9,'svc_running:Spooler'),(10,'svc_running:Spooler')");
$receipt=['owner_kind'=>'rollback','subject_id'=>9,'agent_id'=>8,'job_id'=>17];
foreach ([$entry['body']=>'C1',$entry['body'].' '=>'C4','Get-Date'=>'C4'] as $body=>$class) {
    $p->prepare('UPDATE jobs SET payload=?')->execute([$body]);
    undo_check(ai_staff_execution_recipe($p,$receipt,$body)===($class==='C1'?$spooler:null)
        && ai_staff_execution_class($p,$receipt)===$class,'exact undo classification '.$class);
}
undo_check(ai_staff_execution_recipe($p,array_replace($receipt,['subject_id'=>10]),$entry['body'])===null,'other tenant run cannot classify');
$p->exec("UPDATE automation_run_outcomes SET trigger_rule_key='disk_pct:C:'");
undo_check(ai_staff_execution_recipe($p,$receipt,$entry['body'])===null,'recipe without an undo cannot classify a borrowed body');
echo "PASS repair rollback decisions and classification ($checks checks)\n";
