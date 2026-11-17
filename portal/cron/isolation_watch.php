<?php
/**
 * Milepost — Phase 6.1c: silent-isolated-device probe (CLI-only, every 5 min).
 *
 * The founder-ruled second half of D5 (2026-07-31): an isolated device that misses THREE
 * consecutive 5-minute reporting windows (~15 min of silence; heartbeats run ~60s, so ~15 missed
 * beats — far past the ordinary 2.5× "offline" judgment) is ACTIVELY contacted — an RT presence
 * probe over the management plane that isolation always leaves open — and a latched critical
 * alert ('isolated_device_silent') carries the probe result to the operator.
 *
 * The alert LATCHES (one active per device; a flap never pages twice) and auto-resolves when the
 * device heartbeats again OR isolation ends — either way the mystery is over. A device's planned
 * maintenance window suppresses the probe exactly like the offline sweep.
 *
 * Deliberate timing note (design §6.2/§7): this probe fires at the SAME 15-minute mark as the
 * agent's dead-man self-lift, so the operator alert and the agent's self-lift report corroborate
 * each other on one timeline instead of arriving an hour apart.
 *
 * Gated by config.php `alerts.enabled` (the alert engine's master gate — in-app alert truth and
 * notifications stay in lockstep with every other alert kind). Pre-migration (no agents.isolated
 * column, SQLSTATE 42S22): logs and exits quietly — a deploy-order slip never breaks the cron.
 *
 * cPanel cron (every 5 minutes) — the schedule line lives in the // comment below because a
 * `star-slash-5` step cannot appear inside a slash-star docblock (it closes the comment early):
 */
// */5 * * * * /usr/local/bin/php /home/<acct>/public_html/8westit/webapp/portal/cron/isolation_watch.php >/dev/null 2>&1
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: this maintenance script is CLI-only.\n");
}

$mpHeartbeat = null;
if (is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('isolation_watch', 300);
}

require_once __DIR__ . '/../lib/alerts.php';     // alert lifecycle + maintenance_active_for_agent()
require_once __DIR__ . '/../lib/realtime.php';   // rt_enabled() / rt_agent_online() — the probe
require_once __DIR__ . '/../lib/isolation.php';  // the pure silent predicate (6.1c)

$line = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };

if (!alerts_enabled()) { $line('alerts disabled — nothing to do.'); $mpHeartbeat?->finish(0); exit(0); }

try {
    $pdo = db();
} catch (Throwable $e) {
    $line('tenant fan-out FAILED: internal_error=1');
    $mpHeartbeat?->finish(1); exit(1);
}
$now   = gmdate('Y-m-d H:i:s');
$nowTs = strtotime($now . ' UTC');
$silentSecs = mp_isolation_silent_secs();

/* Phase 7 / Slice B: the probe runs once per ACTIVE tenant, bound via tenant_scope() — both reads
   are bounded to that tenant's devices, and a suspended tenant's isolated machines are probed by
   nobody (the pinned suspension semantics). One active tenant = today's run, byte-identical. */
try {
$tenantRun = mp_run_active_tenants($pdo, function () use ($pdo, $now, $nowTs, $silentSecs, $line): void {
$tenantFailures = 0;

// Currently-isolated devices (measured state). Pre-migration: column absent -> quiet exit.
try {
    $isoSt = $pdo->prepare(
        'SELECT id, hostname, display_name, last_seen_at FROM agents WHERE is_archived=0 AND isolated=1 AND tenant_id=?'
    );
    $isoSt->execute([tenant_require()]);
    $isolated = $isoSt->fetchAll();
} catch (PDOException $e) {
    if (($e->errorInfo[0] ?? ($e->getCode() ?: '')) === '42S22') { $line('pre-migration (no agents.isolated) — nothing to do.'); return; }
    throw $e;
}

// Active probe alerts, for latch + resolve decisions.
$activeByAgent = [];
$probeSt = $pdo->prepare("SELECT a.agent_id, a.id FROM alerts a JOIN agents ag ON ag.id = a.agent_id
                           WHERE a.rule_key='isolated_device_silent' AND a.status IN('open','acked') AND ag.tenant_id=?");
$probeSt->execute([tenant_require()]);
foreach ($probeSt as $r) {
    $activeByAgent[(int)$r['agent_id']] = (int)$r['id'];
}

$opened = 0; $resolved = 0; $probed = 0;

// Resolve probe alerts for devices no longer isolated (isolation ended — mystery over).
$stillIsolated = [];
foreach ($isolated as $r) $stillIsolated[(int)$r['id']] = true;
foreach ($activeByAgent as $aid => $alertId) {
    if (isset($stillIsolated[$aid])) continue;
    alert_resolve($pdo, $alertId, null, $now);
    alert_enqueue($pdo, $alertId, 'resolve');
    svc_notify_alert_event($pdo, $alertId, 'resolved');
    unset($activeByAgent[$aid]);
    $resolved++;
}

foreach ($isolated as $r) {
    $aid = (int)$r['id'];
    try {
        if (maintenance_active_for_agent($aid, $nowTs)) continue;   // planned work -> no probe, no alert
        $active = $activeByAgent[$aid] ?? null;
        if (!mp_isolation_silent($r['last_seen_at'] ?? null, $nowTs, $silentSecs)) {
            // Reporting normally: resolve any latched probe alert.
            if ($active) {
                alert_resolve($pdo, $active, null, $now);
                alert_enqueue($pdo, $active, 'resolve');
                svc_notify_alert_event($pdo, $active, 'resolved');
                $resolved++;
            }
            continue;
        }
        if ($active) continue;   // latched: already alerting, never page twice
        // Silent past the ruled window: ACTIVELY contact the device (RT presence probe over the
        // management plane isolation always leaves open) and open the latched alert with the result.
        $mins = !empty($r['last_seen_at']) ? (int)floor(($nowTs - strtotime($r['last_seen_at'] . ' UTC')) / 60) : 0;
        // The tenant is REQUIRED here, and it comes from the DEVICE's lineage, never the session —
        // this is cron, there is no session (the same T-5 routing discipline job_dispatch.php uses).
        // T-7 hardened the backend so a presence read is answered only when the caller's tenant and
        // the connection's portal-verified tenant AGREE: omitting it no longer means "no filter",
        // it means "no match", and every probe would come back unreachable. That would not lose the
        // alert — the critical isolated_device_silent alert still opens — but it would put "probe:
        // no answer (agent dark)" on a device that is alive and answering, which is a false
        // diagnostic on a containment alert at the exact moment an operator is trusting it.
        $reachable = rt_enabled() && rt_agent_online($aid, mp_agent_tenant_lineage($pdo, $aid));
        $probed++;
        $name = (string)($r['display_name'] ?: $r['hostname']);
        $msg = $r['last_seen_at']
            ? "Isolated device silent {$mins}m — probe " . ($reachable ? 'ANSWERED via real-time (agent alive, heartbeat impaired)' : 'no answer (agent dark or management plane down; dead-man self-lift fires at the same mark)')
            : 'Isolated device never checked in — probe ' . ($reachable ? 'ANSWERED via real-time' : 'no answer');
        $id = alert_insert($pdo, $aid, 'isolated_device_silent', 'host_isolation', '', 'critical',
                           'gt', (float)($silentSecs / 60), (float)$mins, $name . ': ' . $msg, $now);
        alert_enqueue($pdo, $id, 'open');
        svc_notify_alert_event($pdo, $id, 'opened');
        $activeByAgent[$aid] = $id;
        $opened++;
    } catch (Throwable $e) {
        if ($tenantFailures < 9999) $tenantFailures++;
    }
}

$line("isolation watch: isolated=" . count($isolated) . " probed=$probed opened=$opened resolved=$resolved");

if ($tenantFailures > 0) {
    throw new RuntimeException('tenant work failed');
}
});
} catch (Throwable $e) {
    $line('tenant fan-out FAILED: internal_error=1');
    $mpHeartbeat?->finish(1); exit(1);
}
if ($tenantRun['exit_code'] !== 0) {
    $line("tenant fan-out FAILED: attempted={$tenantRun['attempted']} failed={$tenantRun['failed']}");
    $mpHeartbeat?->finish($tenantRun['exit_code']); exit($tenantRun['exit_code']);
}
