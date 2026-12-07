<?php
/**
 * Milepost customer-directory outbox worker. CLI only and DEFAULT OFF.
 *
 * Suggested cadence after migration, receiver acceptance, dedicated-secret installation, and an
 * explicit canary decision:
 *   * * * * * php /srv/8west/apps/milepost/current/cron/managed_customer_dispatch.php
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
    $mpHeartbeat = cron_heartbeat_start('managed_customer_dispatch', 60);
}

require_once __DIR__ . '/../lib/managed_customer.php';

$line = static function (string $message): void {
    fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $message\n");
};

if (!mp_managed_customer_dispatch_enabled()) {
    $line('managed customer dispatch disabled — nothing to do.');
    $mpHeartbeat?->finish(0); exit(0);
}

try {
    $pdo = db();
    $total = ['sent' => 0, 'failed' => 0, 'dead' => 0, 'due' => 0];
    $held = ['stranded' => 0, 'never_delivered' => 0, 'dead' => 0];
    $tenantRun = mp_run_active_tenants($pdo, function () use ($pdo, $line, &$total, &$held): void {
        $result = mp_managed_customer_dispatch_due($pdo, 10);
        foreach (array_keys($total) as $key) {
            if (!isset($result[$key]) || !is_int($result[$key]) || $result[$key] < 0) {
                throw new UnexpectedValueException('Invalid managed customer dispatch result.');
            }
        }
        if ($result['sent'] + $result['failed'] !== $result['due'] || $result['dead'] > $result['failed']) {
            throw new UnexpectedValueException('Inconsistent managed customer dispatch result.');
        }
        foreach (array_keys($total) as $key) $total[$key] += $result[$key];
        if ($result['dead'] > 0) {
            $line("WARNING: {$result['dead']} managed customer event(s) dead-lettered — inspect with list-held before using requeue-dead-letter.");
        }
        $summary = mp_managed_customer_held_summary($pdo);
        if (count($summary) !== count($held)) throw new UnexpectedValueException('Invalid managed customer held summary.');
        foreach (array_keys($held) as $key) {
            if (!isset($summary[$key]) || !is_int($summary[$key]) || $summary[$key] < 0) {
                throw new UnexpectedValueException('Invalid managed customer held summary.');
            }
            $held[$key] += $summary[$key];
        }
    });
    if ($tenantRun['exit_code'] !== 0) {
        $line("managed customer dispatch FAILED: attempted={$tenantRun['attempted']} failed={$tenantRun['failed']}");
        $mpHeartbeat?->finish($tenantRun['exit_code']); exit($tenantRun['exit_code']);
    }
    if (array_sum($held) > 0) {
        $prefix = $held['stranded'] > 0 || $held['dead'] > 0 ? 'WARNING: ' : '';
        $line($prefix . "managed customer held: stranded={$held['stranded']} never_delivered={$held['never_delivered']} dead={$held['dead']} — run managed_customer_operator.php list-held");
    }
    $line("managed customer dispatch: sent={$total['sent']} deferred={$total['failed']} dead={$total['dead']} of {$total['due']}");
} catch (Throwable $e) {
    $line('managed customer dispatch FAILED: internal_error=1');
    $mpHeartbeat?->finish(1); exit(1);
}

$mpHeartbeat?->finish(0); exit(0);
