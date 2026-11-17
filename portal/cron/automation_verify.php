<?php
/**
 * Milepost Self-Healing v2 — passive outcome convergence (CLI-only, every minute).
 *
 * This process NEVER dispatches, retries, enables, approves, or disables anything. It continues to
 * reconcile already-recorded outcomes even while the event-automation master switch is off, so a kill
 * switch cannot strand honest recovery evidence.
 *
 * Future EC2 cron (install only at the separately authorized dark-deploy gate):
 *   * * * * * /usr/bin/php /srv/8west/apps/milepost/current/cron/automation_verify.php >/dev/null 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: this maintenance script is CLI-only.\n");
}

$mpHeartbeat = null;
if (is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('automation_verify', 60);
}

require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/tenancy.php';
$mpSelfHealingLib = __DIR__ . '/../lib/self_healing.php';
if (is_file($mpSelfHealingLib)) require_once $mpSelfHealingLib;

$line = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };
$totals = ['tenants' => 0, 'attempted' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];
$hadError = false;

try {
    if (!function_exists('self_healing_v2_outcomes_reconcile_tenant')) {
        throw new RuntimeException('self-healing verifier unavailable');
    }
    $pdo = db();
    $tenantRun = mp_run_active_tenants($pdo, static function () use ($pdo, &$totals): void {
        $totals['tenants']++;
        $result = self_healing_v2_outcomes_reconcile_tenant($pdo, 100);
        foreach (['attempted', 'updated', 'unchanged', 'failed'] as $key) {
            $totals[$key] += (int)($result[$key] ?? 0);
        }
    });
    if ((int)$tenantRun['exit_code'] !== 0) {
        $totals['failed'] += (int)$tenantRun['failed'];
        $hadError = true;
    }
} catch (Throwable $e) {
    $totals['failed']++;
    $hadError = true;
}

// Bounded aggregates only: never an automation, tenant, agent, alert, job, fingerprint, or raw error.
$parts = [];
foreach ($totals as $key => $value) $parts[] = $key . '=' . $value;
$line('self-healing verification: ' . implode(', ', $parts));
$mpHeartbeat?->finish($hadError || $totals['failed'] > 0 ? 1 : 0); exit($hadError || $totals['failed'] > 0 ? 1 : 0);
