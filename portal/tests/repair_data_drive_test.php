<?php
/** The data-drive Recycle Bin recipe: catalog identity, recipe rows and the pre-state contract. No database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/repair_recipes.php';
require_once __DIR__.'/../lib/script_catalog.php';
require_once __DIR__.'/../lib/script_catalog_pins.php';
require_once __DIR__.'/../lib/self_healing.php';
$settings=[]; $n=0;
function cfg($key,$default=[]){global $settings;return $settings[$key]??$default;}
function dd_check(bool $ok,string $message):void{global $n;if(!$ok)throw new RuntimeException($message);$n++;}
function dd_throws(callable $f):bool{try{$f();}catch(InvalidArgumentException){return true;}return false;}

dd_check(MP_DATA_DRIVE_LETTERS===['D','E','F','G','H'],'exact drive letters');
$catalog=array_column(mp_builtin_script_catalog(),null,'key');
$profiles=mp_catalog_self_heal_profiles();
$marker="'MP-PRESTATE-V1 {0}' -f (\$prestate | ConvertTo-Json -Compress -ErrorAction Stop)";
$bodies=[];
foreach(MP_DATA_DRIVE_LETTERS as $letter){
    $key='maint_recycle_cleanup_'.strtolower($letter);
    $body=mp_catalog_data_drive_cleanup_body($letter);
    $bodies[$letter]=$body;
    dd_check(mp_catalog_data_drive_letter($key)===$letter,"key maps to drive $letter");
    dd_check(!str_contains($body,"\r") && !str_contains($body,'__DRIVE__') && str_contains($body,$letter.':\\$RECYCLE.BIN'),"rendered body $letter");
    dd_check(substr_count($body,"\n".$marker."\n")===1,"one pre-state marker line $letter");
    dd_check(preg_match('/-Recurse\b|Clear-RecycleBin|\$args\b|\bparam\s*\(/i',$body)===0,"no recursive cmdlet delete, no parameters $letter");
    foreach(array_diff(MP_DATA_DRIVE_LETTERS,[$letter]) as $other) dd_check(!str_contains($body,$other.':\\') && !str_contains($body,"'$other:'"),"body $letter names no other drive");
    $entry=$catalog[$key]??null;
    dd_check(is_array($entry) && $entry['category']==='maintenance' && $entry['language']==='powershell' && $entry['risk_level']==='medium'
        && $entry['name']==="Maintenance — Clear old Recycle Bin items on drive $letter:" && $entry['body']===$body,"catalog entry $letter");
    dd_check(strlen($entry['description'])<=500 && str_contains($entry['description'],'30 days') && str_contains($entry['description'],'1 GB'),"description states the limits $letter");
    dd_check(($entry['self_heal']??null)===[
        'triggers'=>[['rule_key'=>"disk_pct:$letter:",'metric_key'=>'disk_pct','instance'=>"$letter:"],
            ['rule_key'=>"disk_free_gb:$letter:",'metric_key'=>'disk_free_gb','instance'=>"$letter:"]],
        'cooldown_min'=>1440,'max_per_day'=>1,'verification_timeout_min'=>15,
        'circuit_failure_limit'=>2,'circuit_window_min'=>1440,'tenant_hourly_cap'=>10,'eligible_seen_within_min'=>5],"self-heal profile $letter");
    dd_check(isset($profiles[$key]),"valid profile $letter");
    dd_check(hash_equals(MP_SCRIPT_CATALOG_PINS[$key]??'',hash('sha256',$body)),"reviewed pin $letter");
    foreach(['disk_pct','disk_free_gb'] as $metric){
        $rule="$metric:$letter:";
        dd_check(westy_repair_recipe($rule)===['catalog_key'=>$key,'title'=>"Old Recycle Bin cleanup on drive $letter:",
            'action_class'=>'C1','max_level'=>'auto','prestate_probe'=>'data_drive_recycle','rollback'=>null,
            'rollback_reason'=>'recycled_items_not_restorable','service_code'=>'data_drive_recycle_cleanup','cause_code'=>'data_drive_low_space',
            'max_gap_seconds'=>120,'restart'=>false,'value_kind'=>$metric],"recipe row $rule");
        dd_check(westy_repair_recipe_enabled(westy_repair_recipe($rule))===false,"off without a policy $rule");
    }
}
dd_check(count(array_unique($bodies))===5,'five distinct bodies');
foreach(['maint_recycle_cleanup_c','maint_recycle_cleanup_i','maint_recycle_cleanup_D','maint_recycle_cleanup_','maint_clear_temp','maint_empty_recycle_bin'] as $key)
    dd_check(mp_catalog_data_drive_letter($key)===null,"no drive for $key");
foreach(['C','I','d','DD','','D:'] as $bad) dd_check(dd_throws(static fn()=>mp_catalog_data_drive_cleanup_body($bad)),"unlisted letter refused: '$bad'");
foreach(['disk_pct:I:','disk_free_gb:Z:','disk_pct:d:','disk_pct:D','disk_free_pct:D:'] as $rule) dd_check(westy_repair_recipe($rule)===null,"no recipe for $rule");
dd_check(westy_repair_recipe('disk_pct:C:')['catalog_key']==='maint_clear_temp' && westy_repair_recipe('disk_free_gb:C:')['catalog_key']==='maint_clear_temp','system drive recipe unchanged');

$recipe=westy_repair_recipe('disk_pct:D:');
$line=static fn(array $v):string=>'MP-PRESTATE-V1 '.json_encode($v);
$good=['drive'=>'D:','free_bytes'=>10,'size_bytes'=>1000,'candidate_items'=>3,'candidate_bytes'=>2147483648,'workstation'=>true];
$parsed=westy_repair_prestate_parse($recipe,'disk_pct:D:',$line($good)."\nOld Recycle Bin items removed from drive D:.\n");
dd_check($parsed['state']==='captured' && $parsed['values']===$good && $parsed['sha256']===hash('sha256',json_encode($good)),'valid pre-state captured');
dd_check(westy_repair_prestate_parse($recipe,'disk_free_gb:D:',$line($good))['state']==='captured','same drive, other metric');
$invalid=[
    'other drive'=>['drive'=>'E:']+$good, 'unlisted drive'=>['drive'=>'I:']+$good, 'lower-case drive'=>['drive'=>'d:']+$good,
    'free above size'=>['free_bytes'=>1001]+$good, 'negative items'=>['candidate_items'=>-1]+$good,
    'text flag'=>['workstation'=>'true']+$good, 'number flag'=>['workstation'=>1]+$good, 'extra key'=>$good+['path'=>'x'],
];
foreach($invalid as $label=>$values){
    // Keep the kind's key order, so only the one changed value can make the line invalid.
    $ordered=array_merge(array_fill_keys(array_keys($good),null),$values);
    dd_check(westy_repair_prestate_parse($recipe,'disk_pct:D:',$line($ordered))['state']==='invalid',"invalid pre-state: $label");
}
dd_check(westy_repair_prestate_parse($recipe,'disk_pct:E:',$line($good))['state']==='invalid','pre-state for another rule drive refused');
dd_check(westy_repair_prestate_parse($recipe,'disk_pct:D:',"Old Recycle Bin items removed from drive D:.\n".$line($good))['state']==='missing','marker must be the first line');
dd_check(westy_repair_rollback_reasons()['recycled_items_not_restorable']==='Nothing was undone: Recycle Bin items that were removed cannot be restored.','fixed undo sentence');
$attempt=['prestate_state'=>'captured','prestate_json'=>json_encode($good),'prestate_sha256'=>hash('sha256',json_encode($good))];
dd_check(westy_repair_rollback_decision($recipe,'disk_pct:D:',$attempt,false,true,null)===['state'=>'none_declared','reason'=>'recycled_items_not_restorable'],'no undo is declared');
dd_check(westy_repair_sample_healthy($recipe,'none',50) && !westy_repair_sample_healthy($recipe,'none',101)
    && westy_repair_sample_healthy(westy_repair_recipe('disk_free_gb:D:'),'none',40),'existing disk health rules apply');
echo "PASS data-drive Recycle Bin recipe: $n checks\n";
