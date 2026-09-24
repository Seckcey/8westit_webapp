<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/repair_recipes.php';
$settings=[]; $n=0;
function cfg($key,$default=[]){global $settings;return $settings[$key]??$default;}
function rr_check(bool $ok,string $message):void{global $n;if(!$ok)throw new RuntimeException($message);$n++;}
foreach(westy_repair_recipes() as $rule=>$recipe){
    rr_check(westy_repair_recipe($rule)===$recipe,'exact rule lookup');
    rr_check(westy_repair_recipe_enabled($recipe)===($recipe['catalog_key']==='fix_restart_spooler'),'new recipe is off by default');
    foreach([null,NAN,INF,-1] as $bad) rr_check(!westy_repair_sample_healthy($recipe,'none',$bad),'missing or impossible value refused');
    rr_check(!westy_repair_sample_healthy($recipe,'critical',1),'breaching value refused');
}
rr_check(westy_repair_recipe('disk_pct:D:')===null && westy_repair_recipe('svc_running:BITS')===null,'unsupported symptom cannot select recipe');
$disk=westy_repair_recipe('disk_pct:C:'); $free=westy_repair_recipe('disk_free_gb:C:'); $defender=westy_repair_recipe('av_signature_age_days:Microsoft Defender Antivirus');
rr_check(!westy_repair_sample_healthy($disk,'none',101),'invalid percentage refused');
rr_check(!westy_repair_sample_healthy($defender,'none',8),'relaxed Defender policy cannot certify old signatures');
rr_check(!westy_repair_original_threshold_clear($disk,96,'gt',95),'relaxed disk policy cannot erase original threshold');
rr_check(westy_repair_original_threshold_clear($free,6,'lt',5),'free-space recovery uses correct direction');
rr_check(!westy_repair_original_threshold_clear($free,4,'lt',5),'insufficient free space refused');
rr_check(!westy_repair_original_threshold_clear($free,6,null,null),'missing original evidence refused');
$settings=['westy_repairs'=>['recipes'=>['maint_clear_temp'=>'true']]];
rr_check(!westy_repair_recipe_enabled($disk),'string flag does not activate');
$settings['westy_repairs']['recipes']['maint_clear_temp']=true;
rr_check(westy_repair_recipe_enabled($disk),'literal explicit opt-in recognized');
echo "PASS repair recipe evidence: $n checks\n";
