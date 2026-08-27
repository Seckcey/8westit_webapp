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

require_once __DIR__ . '/../lib/managed_customer.php';

$line = static function (string $message): void {
    fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $message\n");
};

if (!mp_managed_customer_dispatch_enabled()) {
    $line('managed customer dispatch disabled — nothing to do.');
    exit(0);
}

try {
    $pdo = db();
    $total = ['sent' => 0, 'failed' => 0, 'dead' => 0, 'due' => 0];
    $tenantRun = mp_run_active_tenants($pdo, function () use ($pdo, $line, &$total): void {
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
            $line("WARNING: {$result['dead']} managed customer event(s) dead-lettered — inspect bounded outbox diagnostics before re-queuing.");
        }
    });
    if ($tenantRun['exit_code'] !== 0) {
        $line("managed customer dispatch FAILED: attempted={$tenantRun['attempted']} failed={$tenantRun['failed']}");
        exit($tenantRun['exit_code']);
    }
    $line("managed customer dispatch: sent={$total['sent']} deferred={$total['failed']} dead={$total['dead']} of {$total['due']}");
} catch (Throwable $e) {
    $line('managed customer dispatch FAILED: internal_error=1');
    exit(1);
}

exit(0);
