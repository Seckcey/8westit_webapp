<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
$root=sys_get_temp_dir().'/mp-session-only-'.bin2hex(random_bytes(8));
mkdir($root,0700);
register_shutdown_function(static function()use($root):void{
    foreach(glob($root.'/*.php') as $file)unlink($file);
    rmdir($root);
});
foreach(['automation','automation_approval','tenancy','capabilities','alerts','repair_execution','westy_repair_continuation'] as $name)
    file_put_contents($root.'/'.$name.'.php','<?php');
copy(__DIR__.'/../lib/automation_dispatch.php',$root.'/automation_dispatch.php');
require __DIR__.'/../lib/script_catalog.php';
require $root.'/automation_dispatch.php';
foreach([
    ['fix_restart_audiosrv','svc_running:Audiosrv',true],['fix_restart_wsearch','svc_running:WSearch',true],
    ['maint_recycle_cleanup_d','disk_pct:D:',true],['maint_memory_helper_restart','mem',true],['maint_cpu_helper_restart','cpu',true],
    ['fix_restart_overdue','other',true],['other','custom_restart_overdue_days:Windows',true],
    ['maint_clear_print_queue','custom_print_jobs_stuck:Spooler',true],['maint_clear_print_queue','other',true],['other','custom_print_jobs_stuck:Spooler',true],
    ['fix_component_cleanup_low_disk','other',true],['other','custom_component_cleanup_due:C:',true],
    ['fix_restart_spooler','svc_running:Spooler',false],['fix_restart_overdue_extra','custom_restart_overdue_days:windows',false],
    ['other','custom_print_jobs_stuck:Other',false],['other','custom_component_cleanup_due:D:',false],
] as [$key,$rule,$expected]) {
    if(automation_westy_session_only(['catalog_key'=>$key],['rule_key'=>$rule])!==$expected)throw new RuntimeException($key.' / '.$rule);
}
echo "Westy-only automation families passed.\n";
