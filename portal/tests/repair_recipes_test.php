<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/repair_recipes.php';
$settings=[]; $n=0;
function cfg($key,$default=[]){global $settings;return $settings[$key]??$default;}
function rr_check(bool $ok,string $message):void{global $n;if(!$ok)throw new RuntimeException($message);$n++;}
rr_check(westy_repair_recipe_enabled(westy_repair_recipe('mem'),new PDO('sqlite::memory:'))===false,
    'loading only repair_recipes refuses memory recovery without its migration');
require_once __DIR__.'/../lib/self_healing.php'; // The remaining tests also bind v2 profiles directly.
foreach(westy_repair_recipes() as $rule=>$recipe){
    rr_check(westy_repair_recipe($rule)===$recipe,'exact rule lookup');
    rr_check(is_string($recipe['service_code']??null) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D',$recipe['service_code'])===1,
        'valid case log service code for '.$rule);
    rr_check(westy_repair_recipe_enabled($recipe)===($recipe['catalog_key']==='fix_restart_spooler'),'new recipe is off by default');
    foreach([null,NAN,INF,-1] as $bad) rr_check(!westy_repair_sample_healthy($recipe,'none',$bad),'missing or impossible value refused');
    rr_check(!westy_repair_sample_healthy($recipe,'critical',1),'breaching value refused');
}
rr_check(westy_repair_recipe('disk_pct:I:')===null && westy_repair_recipe('svc_running:bits')===null,'unsupported symptom cannot select recipe');
$disk=westy_repair_recipe('disk_pct:C:'); $free=westy_repair_recipe('disk_free_gb:C:'); $defender=westy_repair_recipe('av_signature_age_days:Microsoft Defender Antivirus');
foreach (['mem','cpu'] as $metric) {
    $baseline=westy_repair_recipe('baseline:'.$metric);
    $original=westy_repair_recipe($metric);
    rr_check($baseline['prestate_probe']===$original['prestate_probe'] && $baseline['value_kind']==='baseline_band'
        && $baseline['max_gap_seconds']===1200 && $baseline['service_code']===$original['service_code']
        && $baseline['action_class']==='C1' && $baseline['rollback']===null && $baseline['restart']===false,
        'baseline helper contract '.$metric);
    rr_check(westy_repair_sample_healthy($baseline,'none',100) && !westy_repair_sample_healthy($baseline,'none',101)
        && westy_repair_original_threshold_clear($baseline,100,null,null),'baseline has no numeric alert threshold');
}
$memory=westy_repair_recipe('mem');
rr_check($memory['action_class']==='C1' && $memory['value_kind']==='mem_pct'
    && $memory['service_code']==='memory_helper_restart' && $memory['rollback']===null, 'whole-computer memory recipe');
rr_check(westy_repair_sample_healthy($memory,'none',100) && !westy_repair_sample_healthy($memory,'none',101)
    && !westy_repair_original_threshold_clear($memory,98,'gt',97), 'valid memory percentage below the original incident threshold');
$settings['westy_repairs']['recipes']['maint_memory_helper_restart']=true;
rr_check(!westy_repair_recipe_enabled($memory), 'legacy settings cannot grant a memory repair');
$cpu=westy_repair_recipe('cpu');
rr_check($cpu!==null && $cpu['value_kind']==='cpu_pct' && $cpu['service_code']==='cpu_helper_restart','whole-computer CPU recipe');
rr_check(westy_repair_sample_healthy($cpu,'none',0) && westy_repair_sample_healthy($cpu,'none',100)
    && !westy_repair_sample_healthy($cpu,'none',-1) && !westy_repair_sample_healthy($cpu,'none',101)
    && !westy_repair_sample_healthy($cpu,'warning',91), 'only physically valid clear CPU readings verify');
rr_check(westy_repair_original_threshold_clear($cpu,97,'gt',97) && !westy_repair_original_threshold_clear($cpu,97.1,'gt',97)
    && !westy_repair_original_threshold_clear($cpu,97,'gte',97),'CPU verification honors the incident comparison at equality');
$settings['westy_repairs']['recipes']['maint_cpu_helper_restart']=true;
rr_check(!westy_repair_recipe_enabled($cpu) && !westy_repair_recipe_enabled($cpu,new PDO('sqlite::memory:')),
    'neither legacy settings nor missing whole-computer storage grant a CPU repair');
rr_check(!westy_repair_sample_healthy($disk,'none',101),'invalid percentage refused');
rr_check(!westy_repair_sample_healthy($defender,'none',8),'relaxed Defender policy cannot certify old signatures');
rr_check(!westy_repair_original_threshold_clear($disk,96,'gt',95),'relaxed disk policy cannot erase original threshold');
rr_check(westy_repair_original_threshold_clear($free,6,'lt',5),'free-space recovery uses correct direction');
$cleanup = westy_repair_recipe('custom_component_cleanup_due:C:');
rr_check($cleanup === ['catalog_key'=>'fix_component_cleanup_low_disk','title'=>'Component store cleanup','action_class'=>'C2','max_level'=>'auto',
    'prestate_probe'=>'component_cleanup','rollback'=>null,'rollback_reason'=>'removed_components_not_restorable','service_code'=>'component_cleanup',
    'cause_code'=>'system_drive_low','max_gap_seconds'=>4500,'restart'=>false,'value_kind'=>'component_cleanup_due'],'exact component cleanup contract');
foreach (['custom_component_cleanup_due','custom_component_cleanup_due:C','custom_component_cleanup_due:D:'] as $other)
    rr_check(westy_repair_recipe($other)===null,'no cleanup recipe for '.$other);
foreach ([0,0.0,'0','0.0000'] as $zero) rr_check(westy_repair_sample_healthy($cleanup,'none',$zero),'database zero is healthy');
foreach ([1,2,null,NAN,INF,-INF,-1,'01','-0','1e-600','0e0','0 ','00'] as $bad)
    rr_check(!westy_repair_sample_healthy($cleanup,'none',$bad),'only a clear stored zero is healthy');
rr_check(!westy_repair_sample_healthy($cleanup,'critical',0),'a breach cannot be healthy');
$settings['westy_repairs']['recipes']['fix_component_cleanup_low_disk']=true;
rr_check(!westy_repair_recipe_enabled($cleanup),'legacy config cannot enable component cleanup');
$restart = westy_repair_recipe('custom_restart_overdue_days:Windows');
rr_check($restart === ['catalog_key'=>'fix_restart_overdue','title'=>'Overdue computer restart','action_class'=>'C2','max_level'=>'auto',
    'prestate_probe'=>'restart_pending','rollback'=>null,'rollback_reason'=>'restart_not_reversible','service_code'=>'pending_restart',
    'cause_code'=>'restart_overdue','max_gap_seconds'=>4500,'restart'=>false,'value_kind'=>'restart_overdue_days'],'exact computer restart contract');
rr_check(westy_repair_recipe('custom_restart_overdue_days:Other')===null && westy_repair_recipe('custom_restart_overdue_days')===null,'no other restart identity');
rr_check(westy_repair_sample_healthy($restart,'none',0) && westy_repair_sample_healthy($restart,'none','0.0000')
    && !westy_repair_sample_healthy($restart,'warning',0) && !westy_repair_sample_healthy($restart,'none',1)
    && !westy_repair_sample_healthy($restart,'none','1e-600'),'only a clear exact zero can sustain restart recovery');
$settings['westy_repairs']['recipes']['fix_restart_overdue']=true;
rr_check(!westy_repair_recipe_enabled($restart),'legacy config alone cannot grant computer restart');
$queue = westy_repair_recipe('custom_print_jobs_stuck:Spooler');
rr_check($queue['catalog_key']==='maint_clear_print_queue' && $queue['title']==='Print queue clear' && $queue['action_class']==='C2'
    && $queue['max_level']==='auto' && $queue['service_code']==='print_queue_clear' && $queue['value_kind']==='stuck_jobs'
    && $queue['max_gap_seconds']===1200 && $queue['restart']===true,'destructive print recipe and verification metadata');
foreach ([0,'0','0.0000'] as $value) rr_check(westy_repair_sample_healthy($queue,'none',$value),'zero stuck jobs is healthy');
foreach ([1,4,9999,'9999.0000',0.5,'10000',-1,'many',NAN,INF] as $value) rr_check(!westy_repair_sample_healthy($queue,'none',$value),'nonzero or invalid print count is unhealthy');
rr_check(!westy_repair_sample_healthy($queue,'warning',0),'a zero with a breaching level is unhealthy');
rr_check(westy_repair_original_threshold_clear($queue,4,'gte',5) && !westy_repair_sample_healthy($queue,'none',4),
    'four jobs below a raised alert threshold cannot establish recovery');
rr_check(westy_repair_original_threshold_clear($queue,0,'gte',1) && !westy_repair_original_threshold_clear($queue,1,'gte',1),
    'zero clears the original default threshold, even when the current alert is relaxed');
rr_check(westy_repair_recipe('custom_print_jobs_stuck:Other')===null && westy_repair_recipe('custom_print_jobs_stuck')===null,'exact print rule only');
rr_check(!westy_repair_original_threshold_clear($free,4,'lt',5),'insufficient free space refused');
rr_check(!westy_repair_original_threshold_clear($free,6,null,null),'missing original evidence refused');
$settings=['westy_repairs'=>['recipes'=>['maint_clear_temp'=>'true']]];
rr_check(!westy_repair_recipe_enabled($disk),'string flag does not activate');
$settings['westy_repairs']['recipes']['maint_clear_temp']=true;
rr_check(westy_repair_recipe_enabled($disk),'literal explicit opt-in recognized');
foreach (MP_RESTART_SERVICES as $name=>$entry) {
    $serviceRecipe=westy_repair_recipe('svc_running:'.$name);
    $settings['westy_repairs']['recipes'][$entry['catalog_key']]='true';
    rr_check(!westy_repair_recipe_enabled($serviceRecipe),'legacy string cannot opt in '.$name);
    $settings['westy_repairs']['recipes'][$entry['catalog_key']]=true;
    rr_check(westy_repair_recipe_enabled($serviceRecipe),'legacy exact-key boolean opt-in '.$name);
    unset($settings['westy_repairs']['recipes'][$entry['catalog_key']]);
}
foreach(mp_builtin_script_catalog() as $entry)if($entry['key']==='maint_clear_temp')$temp=$entry;
$script=$temp+['tenant_id'=>1,'catalog_key'=>$temp['key'],'catalog_revision'=>mp_catalog_revision($temp),
    'catalog_imported_at'=>'2026-11-03 12:00:00','platform'=>$temp['language'],'generated_by_ai'=>0,
    'ai_review_status'=>'none','review_required'=>1];
foreach(['disk_pct:C:','disk_free_gb:C:'] as $rule){
    $profile=mp_catalog_self_heal_profile('maint_clear_temp');
    $a=['id'=>10,'tenant_id'=>1,'match_rule'=>$rule,'cooldown_min'=>$profile['cooldown_min'],
        'max_per_day'=>$profile['max_per_day'],'v2_policy'=>self_healing_v2_profile_bind(10,$profile,$rule)['policy']];
    rr_check(westy_repair_cleanup_material($a,$script),'exact current cleanup material/profile accepted for '.$rule);
    foreach(['body'=>$script['body']."\nGet-ChildItem C:\\Users -Recurse",'catalog_revision'=>'f66a39c2b5399f0800aaf34e48ec19a3cbef869e480b0575f23576e3a4788e8f',
        'generated_by_ai'=>1,'community_publication_id'=>1,'catalog_key'=>'customer_system_temp'] as $key=>$value){
        rr_check(!westy_repair_cleanup_material($a,array_replace($script,[$key=>$value])),'changed or older cleanup material refused: '.$key);
    }
    rr_check(!westy_repair_cleanup_material(array_replace($a,['v2_policy'=>null]),$script),'legacy policy cannot gain cleanup authority');
    rr_check(!westy_repair_cleanup_material(array_replace($a,['tenant_id'=>2]),$script),'other tenant cannot borrow cleanup profile');
    $wrong=$a;$wrong['v2_policy']['match_rule_key']='disk_pct:D:';
    rr_check(!westy_repair_cleanup_material($wrong,$script),'changed cleanup profile refused');
}

function westy_policy_read(PDO $pdo):array{return ['capabilities'=>$GLOBALS['testCaps']];}
function westy_policy_allows(PDO $pdo,string $capability):bool{return $GLOBALS['testCaps'][$capability];}
$policyDb=new PDO('sqlite::memory:');
foreach ([false,true] as $allow) {
    $GLOBALS['testCaps']=['component_cleanup'=>$allow,'temporary_cleanup'=>!$allow,'computer_restart'=>!$allow];
    rr_check(westy_repair_recipe_enabled($cleanup,$policyDb)===$allow,'component cleanup requires its own capability');
    $GLOBALS['testCaps']=['computer_restart'=>$allow,'print_repair'=>!$allow,'low_risk_actions'=>!$allow];
    rr_check(westy_repair_recipe_enabled($restart,$policyDb)===$allow,'only the dedicated restart capability enables the recipe');
}
foreach ([false,true] as $lowRisk) foreach ([false,true] as $print) {
    $GLOBALS['testCaps']=['low_risk_actions'=>$lowRisk,'print_repair'=>$print];
    foreach (MP_RESTART_SERVICES as $name=>$entry)
        rr_check(westy_repair_recipe_enabled(westy_repair_recipe('svc_running:'.$name),$policyDb)===$lowRisk,'independent low-risk gate '.$name);
    rr_check(westy_repair_recipe_enabled(westy_repair_recipe('svc_running:Spooler'),$policyDb)===$print,'independent print gate');
}
echo "PASS repair recipe evidence: $n checks\n";
