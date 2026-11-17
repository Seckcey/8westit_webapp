<?php
/**
 * Milepost -> 8 West ID managed-customer v2 receipt worker. CLI only, DEFAULT OFF.
 *
 * A future reviewed EC2 cron may invoke this file after both receipt migrations, secret
 * installation, exact-customer canary approval, and receiver acceptance:
 *   * * * * * www-data /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_identity_dispatch.php
 * Keep its bounded count/warning output visible to the canonical cron evidence collector.
 * Merely deploying this source performs no delivery.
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
    $mpHeartbeat = cron_heartbeat_start('managed_customer_identity_dispatch', 60);
}

require_once __DIR__ . '/../lib/managed_customer_identity_delivery.php';

$line = static function (string $message): void {
    fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $message\n");
};

if (!mp_managed_customer_identity_dispatch_enabled()) {
    $line('managed customer identity dispatch disabled — nothing to do.');
    $mpHeartbeat?->finish(0); exit(0);
}

try {
    // Refuse malformed transport or allowlists before opening the database or selecting a row.
    if (mp_managed_customer_identity_dispatch_transport() === null) {
        throw new UnexpectedValueException('invalid transport');
    }
    mp_managed_customer_identity_dispatch_allowlists_required();

    $pdo = mp_managed_customer_identity_dispatch_database();
    $total = ['sent' => 0, 'failed' => 0, 'dead' => 0, 'due' => 0];
    $tenantRun = mp_run_active_tenants($pdo, function () use ($pdo, $line, &$total): void {
        $result = mp_managed_customer_identity_dispatch_due($pdo, 10);
        foreach (array_keys($total) as $key) {
            if (!isset($result[$key]) || !is_int($result[$key]) || $result[$key] < 0) {
                throw new UnexpectedValueException('invalid dispatch result');
            }
        }
        if ($result['sent'] + $result['failed'] !== $result['due']
            || $result['dead'] > $result['failed']) {
            throw new UnexpectedValueException('non-conserving dispatch result');
        }
        foreach (array_keys($total) as $key) $total[$key] += $result[$key];
        if ($result['dead'] > 0) {
            $line("WARNING: {$result['dead']} identity event(s) dead-lettered — later versions remain blocked for operator review.");
        }
    });
    if ($tenantRun['exit_code'] !== 0) {
        $line("managed customer identity dispatch FAILED: attempted={$tenantRun['attempted']} failed={$tenantRun['failed']}");
        $mpHeartbeat?->finish($tenantRun['exit_code']); exit($tenantRun['exit_code']);
    }
    $line("managed customer identity dispatch: sent={$total['sent']} deferred={$total['failed']} dead={$total['dead']} of {$total['due']}");
} catch (Throwable $e) {
    // Never print exception text: it may contain a customer fact, endpoint detail, or SQL fragment.
    $line('managed customer identity dispatch FAILED: internal_error=1');
    $mpHeartbeat?->finish(1); exit(1);
}

$mpHeartbeat?->finish(0); exit(0);
