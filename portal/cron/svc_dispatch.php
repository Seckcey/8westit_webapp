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
 *  /srv/8west/apps/milepost/current/cron/svc_dispatch.php.)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: this maintenance script is CLI-only.\n");
}

require_once __DIR__ . '/../lib/svc_notify.php';

$line = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };

if (!svc_enabled()) { $line('svc emission disabled — nothing to do.'); exit(0); }

/* Phase 7 / Slice B: the drain runs once per ACTIVE tenant, bound via tenant_scope() — the due
   read inside svc_dispatch_due() is bounded to the bound tenant, so a suspended tenant's pending
   rows wait unread until reactivation. One active tenant = today's drain, byte-identical. */
try {
    $pdo = db();
    foreach (mp_active_tenants($pdo) as $mpTenantId) {
        tenant_scope($mpTenantId, function () use ($pdo, $line): void {
            $r = svc_dispatch_due($pdo, 10);
            if ($r['due'] > 0) {
                $line("svc dispatch: sent={$r['sent']} deferred={$r['failed']} dead={$r['dead']} of {$r['due']}");
            }
            if ($r['dead'] > 0) {
                $line("WARNING: {$r['dead']} svc event(s) dead-lettered (attempts exhausted) — inspect svc_outbox.last_error before re-queuing.");
            }
        });
    }
} catch (Throwable $e) {
    $line('svc dispatch FAILED: ' . $e->getMessage());
}

exit(0);
