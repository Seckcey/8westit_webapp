<?php
/** Run every minute through the deployment-owned app-user cleanup service.
 * Fixed target: /srv/8west/apps/milepost/current/cron/desktop_transient_prune.php
 * See docs/WESTY_DESKTOP_CLEANUP_OPERATIONS.md; direct cron invocation alone
 * does not produce the required readiness receipt. No payload backups.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$mpHeartbeat = null;
if (is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('desktop_transient_prune', 60);
}

require_once __DIR__.'/../lib/bootstrap.php';
require_once __DIR__.'/../lib/desktop_cleanup.php';
$failed=false;
try{desktop_transient_prune();}catch(Throwable){$failed=true;}
// Expiry applies to inactive tenants too. Only the registry enumeration is
// global; every content/authority mutation below carries its tenant predicate.
try{
    $pdo=db();$tenants=$pdo->query('SELECT id FROM tenants ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    foreach($tenants as $tenant){
        try{tenant_scope((int)$tenant,static function()use($pdo,$tenant,&$failed):void{
            $authority=desktop_prune_tenant($pdo,(int)$tenant);
            $metadata=desktop_prune_metadata($pdo,(int)$tenant);
            // A full bounded batch may leave a backlog. Surface it for the
            // operator instead of claiming the retention sweep is complete.
            if(array_sum($authority)>=100||max($metadata)>=100)$failed=true;
        });}
        catch(Throwable){$failed=true;}
    }
}catch(Throwable){$failed=true;}
if($failed){fwrite(STDERR,"desktop expiry cleanup incomplete\n");$mpHeartbeat?->finish(1); exit(1);}
