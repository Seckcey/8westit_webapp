<?php
/**
 * Reconcile existing linked installation receipts using read-only provider evidence.
 * Runtime opt-in: security_gateway.reconcile_enabled === true and existing reader allowlist.
 * Suggested cadence (a portal release does not install cron):
 * * * * * www-data php /srv/8west/apps/milepost/current/cron/bitdefender_reconcile.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$mpHeartbeat = null;
if (is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('bitdefender_reconcile', 300);
}

require_once __DIR__ . '/../lib/bitdefender_reconcile_worker.php';
$raw = cfg('security_gateway', []);
if (!is_array($raw) || ($raw['reconcile_enabled'] ?? false) !== true) {
    fwrite(STDOUT, "Bitdefender receipt checks disabled.\n"); $mpHeartbeat?->finish(0); exit(0);
}
$config = mp_security_gateway_config($raw);
if ($config === null) { fwrite(STDERR, "Bitdefender reader configuration unavailable.\n"); $mpHeartbeat?->finish(1); exit(1); }
try {
    $pdo = db();
    $totals = ['checked' => 0, 'advanced' => 0, 'unavailable' => 0, 'backlog' => 0];
    $run = mp_run_active_tenants($pdo, static function () use ($pdo, $raw, $config, &$totals): void {
        $tenant = tenant_require();
        $slug = bd_deploy_tenant_slug($pdo, $tenant);
        if ($slug === null || !mp_security_gateway_tenant_allowed($slug, $config)) return;
        // Connection-scoped MySQL advisory lock: no two workers reconcile the same tenant.
        // PHP process termination releases it even when a job is interrupted.
        $lockName = 'milepost:bd-reconcile:' . $tenant;
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) return;
        try {
            $result = bd_worker_run_tenant($pdo, $slug,
                static fn(string $scope, string $ref): array => mp_security_gateway_read_endpoint($scope, $ref, $raw));
            foreach ($totals as $key => $value) $totals[$key] += (int)$result[$key];
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    });
    // Counts only: no customer names, endpoint identifiers, URLs, or provider error strings.
    fwrite(STDOUT, 'Bitdefender receipts: checked=' . $totals['checked'] . ' advanced=' . $totals['advanced']
        . ' unavailable=' . $totals['unavailable'] . ' backlog=' . $totals['backlog'] . ' failed_tenants=' . $run['failed'] . PHP_EOL);
    $mpHeartbeat?->finish($run['exit_code'] !== 0 || $totals['unavailable'] > 0 || $totals['backlog'] > 0 ? 1 : 0); exit($run['exit_code'] !== 0 || $totals['unavailable'] > 0 || $totals['backlog'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Bitdefender receipt checks failed; operator review required.\n"); $mpHeartbeat?->finish(1); exit(1);
}
