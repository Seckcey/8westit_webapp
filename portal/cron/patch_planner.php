<?php
/** Check standard schedules daily and draft monthly plans during the first seven UTC days. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__.'/../lib/cron_heartbeat.php';
$mpHeartbeat = cron_heartbeat_start('patch_planner', 86400);
require_once __DIR__.'/../lib/patch_planner.php';
require_once __DIR__.'/../lib/westy_diag_lock.php';
try {
    $pdo = db();
    $now = time();
    $result = mp_run_active_tenants($pdo, static function () use ($pdo, $now): void {
        $lock = diag_lock($pdo, 'patch_planner');
        if ($lock === null) return;
        try {
            $scheduleFailure = null;
            try {
                $created = patch_default_schedules_ensure($pdo, $now);
                printf("Tenant %d: %d standard update schedules created.\n", tenant_require(), $created);
            } catch (Throwable $e) {
                $scheduleFailure = $e;
                fprintf(STDERR, "Standard update schedules could not be checked for tenant %d.\n", tenant_require());
            }
            $drafts = patch_planner_run($pdo, $now);
            printf("Tenant %d: %d update plans drafted.\n", tenant_require(), $drafts);
            if ($scheduleFailure !== null) throw $scheduleFailure;
        } finally { diag_unlock($pdo, $lock); }
    });
    $status = (int)$result['exit_code'];
    if ($status !== 0) fwrite(STDERR, "Update Planner could not finish for every tenant.\n");
} catch (Throwable) {
    fwrite(STDERR, "Update Planner could not finish this run.\n");
    $status = 1;
}
$mpHeartbeat?->finish($status); exit($status);
