<?php
/**
 * Westy provider-failure outbox worker. CLI only and DEFAULT OFF.
 *
 * Suggested cadence only after the migration, dedicated Safeharbor identity, matching secret, and
 * explicit 8 West canary allowlists are installed:
 *   * * * * * php /srv/8west/apps/milepost/current/cron/westy_failure_dispatch.php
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
    $mpHeartbeat = cron_heartbeat_start('westy_failure_dispatch', 60);
}

require_once __DIR__ . '/../lib/westy_failure.php';

$line = static function (string $message): void {
    fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $message\n");
};

if (!mp_westy_failure_dispatch_enabled()) {
    $line('Westy failure dispatch disabled — nothing to do.');
    $mpHeartbeat?->finish(0); exit(0);
}

try {
    $pdo = db();
    $total = ['sent' => 0, 'failed' => 0, 'dead' => 0, 'due' => 0];
    $tenantRun = mp_run_active_tenants($pdo, function () use ($pdo, $line, &$total): void {
        $result = mp_westy_failure_dispatch_due($pdo, 10);
        foreach (array_keys($total) as $key) {
            if (!isset($result[$key]) || !is_int($result[$key]) || $result[$key] < 0) {
                throw new UnexpectedValueException('Invalid Westy failure dispatch result.');
            }
        }
        if ($result['sent'] + $result['failed'] !== $result['due'] || $result['dead'] > $result['failed']) {
            throw new UnexpectedValueException('Inconsistent Westy failure dispatch result.');
        }
        foreach (array_keys($total) as $key) $total[$key] += $result[$key];
        if ($result['dead'] > 0) {
            $line("WARNING: {$result['dead']} Westy failure event(s) dead-lettered — inspect bounded outbox codes before an explicit retry.");
        }
    });
    if ($tenantRun['exit_code'] !== 0) {
        $line("Westy failure dispatch FAILED: attempted={$tenantRun['attempted']} failed={$tenantRun['failed']}");
        $mpHeartbeat?->finish($tenantRun['exit_code']); exit($tenantRun['exit_code']);
    }
    $line("Westy failure dispatch: sent={$total['sent']} deferred={$total['failed']} dead={$total['dead']} of {$total['due']}");
} catch (Throwable $e) {
    $line('Westy failure dispatch FAILED: internal_error=1');
    $mpHeartbeat?->finish(1); exit(1);
}

$mpHeartbeat?->finish(0); exit(0);
