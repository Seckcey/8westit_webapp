<?php
/** Every minute: reconcile customer-authorized work and its two fixed verification probes.
 * * * * * * www-data /usr/bin/php /srv/8west/apps/milepost/current/cron/customer_device_operations.php
 */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(403); exit('Forbidden'); }
$mpHeartbeat = null;
if (is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('customer_device_operations', 60);
}

require_once __DIR__.'/../lib/bootstrap.php';
require_once __DIR__.'/../lib/tenancy.php';
require_once __DIR__.'/../lib/customer_device_operations.php';
$failed=0;
try {
    $p=db();
    $run=mp_run_active_tenants($p,static function()use($p,&$failed):void{
        $ids=tenant_query($p,"SELECT id FROM customer_device_operations WHERE tenant_id=? AND parent_id IS NULL AND state IN ('queued','verifying','cancel_requested') ORDER BY id LIMIT 50",[tenant_require()])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            try { mp_co_reconcile_one($p,(int)$id,time()); } catch (Throwable) { $failed++; }
        }
    });
    $failed+=(int)$run['failed'];
} catch (Throwable) { $failed++; }
fwrite(STDOUT,'Customer operation reconciliation failures='.$failed.PHP_EOL);
$mpHeartbeat?->finish($failed>0?1:0); exit($failed>0?1:0);
