<?php
/** Hourly client lesson maintenance. Only application counts go to the scheduler's log. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
if (array_diff(array_slice($argv, 1), ['--dry-run'])) {
    fwrite(STDERR, "Usage: westy_lessons.php [--dry-run]\n");
    exit(2);
}
$dry = in_array('--dry-run', $argv, true);
$mpHeartbeat = null;
if (!$dry) {
    require_once __DIR__.'/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('westy_lessons', 3600);
}
require_once __DIR__.'/../lib/westy_runbooks.php';
require_once __DIR__.'/../lib/westy_diag_lock.php';
try {
    $pdo = db();
    $result = mp_run_active_tenants($pdo, static function () use ($pdo, $dry): void {
        $tenantId = tenant_require();
        $lock = diag_lock($pdo, 'lessons');
        if ($lock === null) {
            echo json_encode(['tenant_id' => $tenantId, 'dry_run' => $dry, 'state' => 'already_running'], JSON_THROW_ON_ERROR).PHP_EOL;
            return;
        }
        try {
            if ($dry) {
                $counts = westy_lessons_preview($pdo, $tenantId) + westy_runbooks_preview($pdo, $tenantId);
            } else {
                $counts = [
                    'passed_case_marks' => westy_lessons_build($pdo, $tenantId),
                    'failed_notes' => westy_lessons_fail_notes($pdo, $tenantId),
                    'expired_lessons' => westy_lessons_retention($pdo, $tenantId),
                ];
                $counts['runbooks'] = westy_runbooks_draft($pdo, $tenantId);
                $counts['runbook_reviews'] = westy_runbooks_review($pdo, $tenantId);
                $counts['recipe_request_groups'] = westy_runbooks_recipe_requests($pdo, $tenantId);
            }
            echo json_encode(['tenant_id' => $tenantId, 'dry_run' => $dry] + $counts, JSON_THROW_ON_ERROR).PHP_EOL;
        } finally {
            diag_unlock($pdo, $lock);
        }
    });
    $status = (int)$result['exit_code'];
    if ($status !== 0) fwrite(STDERR, "Lesson maintenance could not finish for every tenant.\n");
} catch (Throwable) {
    fwrite(STDERR, "Lesson maintenance could not finish this run.\n");
    $status = 1;
}
$mpHeartbeat?->finish($status); exit($status);
