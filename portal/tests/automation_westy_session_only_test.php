<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
$root=sys_get_temp_dir().'/mp-session-only-'.bin2hex(random_bytes(8));
mkdir($root,0700);
register_shutdown_function(static function()use($root):void{
    foreach(glob($root.'/*.php') as $file)unlink($file);
    rmdir($root);
});
foreach(['automation','bootstrap','tenancy','capabilities','alerts','repair_execution','westy_repair_continuation','westy_repair','westy_autonomy','patch'] as $name)
    file_put_contents($root.'/'.$name.'.php','<?php');
foreach(['automation_dispatch','repair_recipes','westy_case_check_parser','script_catalog',
    'baseline_alerts','alert_rule_keys','script_catalog_pins','westy_recipe_allow','automation_approval'] as $name)
    copy(__DIR__.'/../lib/'.$name.'.php',$root.'/'.$name.'.php');
require $root.'/script_catalog.php';
require $root.'/automation_dispatch.php';
$bodies=array_column(mp_builtin_script_catalog(),'body','key');
foreach([
    ['fix_restart_audiosrv','svc_running:Audiosrv',true],['fix_restart_wsearch','svc_running:WSearch',true],
    ['maint_recycle_cleanup_d','disk_pct:D:',true],['maint_memory_helper_restart','mem',true],['maint_cpu_helper_restart','cpu',true],
    ['fix_restart_overdue','custom_restart_overdue_days:Windows',true],['fix_restart_overdue','other',false],['other','custom_restart_overdue_days:Windows',false],
    ['maint_clear_print_queue','custom_print_jobs_stuck:Spooler',true],['maint_clear_print_queue','other',false],['other','custom_print_jobs_stuck:Spooler',false],
    ['fix_component_cleanup_low_disk','custom_component_cleanup_due:C:',true],['fix_component_cleanup_low_disk','other',false],['other','custom_component_cleanup_due:C:',false],
    ['fix_restart_audiosrv','svc_running:WSearch',false],['maint_recycle_cleanup_d','disk_pct:E:',false],['maint_memory_helper_restart','cpu',false],
    ['fix_restart_spooler','svc_running:Spooler',false],['fix_restart_overdue_extra','custom_restart_overdue_days:windows',false],
    ['other','custom_print_jobs_stuck:Other',false],['other','custom_component_cleanup_due:D:',false],
] as [$key,$rule,$expected]) {
    $script=['catalog_key'=>$key,'body'=>$bodies[$key]??''];$alert=['rule_key'=>$rule];
    if(automation_westy_session_only($script,$alert,true)!==$expected || automation_westy_session_only($script,$alert,false)
        || automation_westy_session_only(array_replace($script,['body'=>'unreviewed']),$alert,true))throw new RuntimeException($key.' / '.$rule);
}
echo "Westy-only automation families passed.\n";
