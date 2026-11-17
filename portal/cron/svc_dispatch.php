<?php
/**
 * Milepost — svc alert emission dispatch (Phase 8.1, Path B).
 *
 * The ONLY place signed POSTs to Safeharbor happen. Detection paths merely
 * ENQUEUE into svc_outbox (lib/svc_notify.php); this drains due rows with
 * the 1/5/15-minute backoff and dead-letters after max_attempts (surfaced
 * as a WARNING line so operators see it in the cron output/log).
 *
 * CLI-ONLY (refuses any web request) — takes no auth and must never be
 * reachable over HTTP. Gated by config.php `svc.enabled`: a no-op while
 * emission is off.
 *
 * cPanel cron (every minute, same cadence as alerts_dispatch):
 *    * * * * * /usr/local/bin/php /home/<acct>/public_html/8westit/webapp/portal/cron/svc_dispatch.php >/dev/null 2>&1
 * (On the EC2 production tree the equivalent absolute path is
 *  /srv/8west/apps/milepost/current/cron/svc_dispatch.php, with stdout/stderr
 *  retained in /srv/8west/logs/applications/svc-dispatch.log.)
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
    $mpHeartbeat = cron_heartbeat_start('svc_dispatch', 60);
}

require_once __DIR__ . '/../lib/svc_notify.php';

$line = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };

if (!svc_enabled()) { $line('svc emission disabled — nothing to do.'); $mpHeartbeat?->finish(0); exit(0); }

/* Phase 7 / Slice B: the drain runs once per ACTIVE tenant, bound via tenant_scope() — the due
   read inside svc_dispatch_due() is bounded to the bound tenant, so a suspended tenant's pending
   rows wait unread until reactivation. The final aggregate is a bounded completion receipt even
   when every active tenant has zero due rows. */
try {
    $pdo = db();
    $total = ['sent' => 0, 'failed' => 0, 'dead' => 0, 'due' => 0];
    $tenantRun = mp_run_active_tenants($pdo, function () use ($pdo, $line, &$total): void {
            $r = svc_dispatch_due($pdo, 10);
            foreach (array_keys($total) as $key) {
                if (!isset($r[$key]) || !is_int($r[$key]) || $r[$key] < 0) {
                    throw new UnexpectedValueException('Invalid svc dispatch result.');
                }
            }
            if ($r['sent'] + $r['failed'] !== $r['due'] || $r['dead'] > $r['failed']) {
                throw new UnexpectedValueException('Inconsistent svc dispatch result.');
            }
            foreach (array_keys($total) as $key) {
                $total[$key] += $r[$key];
            }
            if ($r['dead'] > 0) {
                $line("WARNING: {$r['dead']} svc event(s) dead-lettered (attempts exhausted) — inspect svc_outbox.last_error before re-queuing.");
            }
    });
    if ($tenantRun['exit_code'] !== 0) {
        $line("svc dispatch FAILED: attempted={$tenantRun['attempted']} failed={$tenantRun['failed']}");
        $mpHeartbeat?->finish($tenantRun['exit_code']); exit($tenantRun['exit_code']);
    }
    $line("svc dispatch: sent={$total['sent']} deferred={$total['failed']} dead={$total['dead']} of {$total['due']}");
} catch (Throwable $e) {
    $line('svc dispatch FAILED: internal_error=1');
    $mpHeartbeat?->finish(1); exit(1);
}

$mpHeartbeat?->finish(0); exit(0);
