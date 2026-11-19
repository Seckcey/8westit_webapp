<?php
/** Reviews sealed cases every 15 minutes and sends the daily staff report. */
declare(strict_types=1);
$mpHeartbeat=null;
if (PHP_SAPI !== 'cli') { http_response_code(403); $mpHeartbeat?->finish(1); exit(1); }
if(array_diff(array_slice($argv,1),['--dry-run'])){
    fwrite(STDERR,"Usage: ai_supervisor.php [--dry-run]\n");
    $mpHeartbeat?->finish(2); exit(2);
}
$dry=in_array('--dry-run',$argv,true);
if (!$dry) {
    require_once __DIR__.'/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('ai_supervisor', 900);
}
require_once __DIR__.'/../lib/ai_supervisor.php';
require_once __DIR__.'/../lib/westy_diag_lock.php';
try {
    $pdo=db();
    $result=mp_run_active_tenants($pdo,static function()use($pdo,$dry):void{
        $lock=diag_lock($pdo,'supervisor');
        if($lock===null){
            if($dry)echo json_encode(['tenant_id'=>tenant_require(),'dry_run'=>true,'state'=>'already_running'],JSON_THROW_ON_ERROR).PHP_EOL;
            return;
        }
        try{
            $run=ai_supervisor_run($pdo,$dry);
            if($dry)echo json_encode(['tenant_id'=>tenant_require(),'dry_run'=>true]+$run,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE).PHP_EOL;
            else printf("Tenant %d: %d reviews, %d review errors, %d receipts, %d policy triggers. Digest %s.\n",
                tenant_require(),count($run['reviews']),$run['errors'],count($run['receipts']),count($run['actions']),$run['digest']);
        }finally{diag_unlock($pdo,$lock);}
    });
    $status=(int)$result['exit_code'];
    if($status!==0)fwrite(STDERR,"Supervisor could not finish for every tenant.\n");
    $mpHeartbeat?->finish($status); exit($status);
}catch(Throwable){
    fwrite(STDERR,"Supervisor could not finish this run.\n");
    $mpHeartbeat?->finish(1); exit(1);
}
