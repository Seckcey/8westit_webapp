<?php
/**
 * Milepost — Phase 4 (Automation), increment 3: event-driven automation engine (CLI-only, every 1 min).
 *
 * Evaluates OPEN alerts against enabled automations; a match fires the automation's saved script on the
 * alerting device (reuses the script library + agent job pipeline). Guardrails: fire once per
 * (automation, alert) [uq_autorun], a per-agent cooldown, and a per-automation daily cap. Gated by
 * config.php automation.enabled — self-healing runs scripts, so it stays OFF until an admin enables it.
 *
 * cPanel cron (every minute):
 *   * * * * * /usr/local/bin/php /home/<acct>/public_html/8westit/webapp/portal/cron/automation_run.php >/dev/null 2>&1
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
    $mpHeartbeat = cron_heartbeat_start('automation_run', 60);
}

require_once __DIR__ . '/../lib/automation.php';
require_once __DIR__ . '/../lib/automation_alert_age.php';
// Phase 7 / Slice B: the per-tenant loop (mp_active_tenants / tenant_scope / tenant_query) lives in
// tenancy.php, which this driver's require chain (automation.php → scripts.php → bootstrap.php) does
// NOT pull in — unlike alerts.php's chain. Tolerant for the hermetic containment fixture, which
// copies a lib subset and whose unreachable-DB config stops execution at the database connect, before any tenancy
// function is reached. Production always ships tenancy.php. (Slice B shipped without this line;
// caught within one cron tick by the deploy's execution verification — internal_error=1 — because
// the fixture's connect failure had masked the undefined function.)
$mpTenancyLib = __DIR__ . '/../lib/tenancy.php';
if (is_file($mpTenancyLib)) require_once $mpTenancyLib;
// Phase 4A.4 — version-bound approval library (defense-in-depth for autonomous dispatch). Loaded with an
// is_file() guard so any hermetic copy of this engine without the approval library does not fail at include
// time; when it is absent every enabled automation fails closed below.
$mpApprovalLib = __DIR__ . '/../lib/automation_approval.php';
if (is_file($mpApprovalLib)) require_once $mpApprovalLib;
$mpCapabilitiesLib = __DIR__ . '/../lib/capabilities.php';
if (is_file($mpCapabilitiesLib)) require_once $mpCapabilitiesLib;
$mpAlertsLib = __DIR__ . '/../lib/alerts.php';
if (is_file($mpAlertsLib)) require_once $mpAlertsLib;

require_once __DIR__.'/../lib/automation_dispatch.php';

$line = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };
if (!automation_enabled()) { $line('automation disabled — nothing to do.'); $mpHeartbeat?->finish(0); exit(0); }

// SAFE AGGREGATE OUTPUT ONLY (Phase 4A.4 C6): bounded reason counts — never a name, id, agent id, alert id,
// job id, rule key, fingerprint, note, payload, SQL/PDO error, or stack trace.
$counts = ['fired' => 0, 'approval_blocked' => 0, 'stale' => 0, 'missing_reference' => 0,
           'storage_unavailable' => 0, 'malformed' => 0, 'westy_only' => 0, 'offline' => 0, 'safety_blocked' => 0,
           'skipped' => 0, 'recipe_not_allowed' => 0, 'internal_error' => 0];
$bump = static function (string $r) use (&$counts): void { if (!array_key_exists($r, $counts)) $r = 'internal_error'; $counts[$r]++; };
$hadError = false;

try {
    $pdo = db();
    // Phase 7 / Slice B: the engine runs once per ACTIVE tenant, bound via tenant_scope(). BOTH
    // driving reads are bounded to that tenant — the automations list by its own tenant_id, the
    // alert candidates by the device owner (agents.tenant_id, ruling R3) — so a `global`-scope
    // automation matches all of ITS tenant's agents and can never see another tenant's alert (the
    // worse-than-recorded hazard the endgame plan names: a cross-tenant match here would mint a
    // real SYSTEM-privilege job on another tenant's device). One active tenant = today's rows.
    $tenantRun = mp_run_active_tenants($pdo, function () use ($pdo, $bump, &$hadError): void {
    $autos = tenant_query($pdo, 'SELECT * FROM automations WHERE is_enabled=1 AND tenant_id = ?', [tenant_require()])->fetchAll();
    // Slice 1 fail-closed seam: the engine may continue to run legacy rows only after it has proved the
    // additive v2 storage is readable. Missing/unmigrated storage aborts this tenant before any job mint.
    if (!function_exists('self_healing_v2_policy_attach_many')) {
        throw new RuntimeException('self-healing v2 runtime unavailable');
    }
    $autos = self_healing_v2_policy_attach_many($pdo, $autos);
    // Autonomous work only considers recent open alerts. Older alerts remain open for staff;
    // a recovered scheduler must not unleash a month of accumulated automatic fixes.
    $alertsSt = $pdo->prepare(
        "SELECT a.id, a.agent_id, a.rule_key, a.metric_key, a.instance, a.severity, a.opened_at
           FROM alerts a JOIN agents ag ON ag.id = a.agent_id
          WHERE a.status='open' AND ag.is_archived=0 AND ag.tenant_id = ? AND a.opened_at >= ?"
    );
    $alertsSt->execute([tenant_require(), automation_alert_age_cutoff()]);
    $alerts = $alertsSt->fetchAll();

    foreach ($autos as $listAuto) {
        $aid          = (int)$listAuto['id'];
        $capListRow   = (int)$listAuto['max_per_day'];   // for the local early-break only; the authoritative cap is re-read UNDER LOCK
        $firedForAuto = 0;
        foreach ($alerts as $al) {
            if ($capListRow > 0 && $firedForAuto >= $capListRow) break;   // local early-break (optimization)
            $isV2 = is_array($listAuto['v2_policy'] ?? null);
            $matches = $isV2
                ? self_healing_v2_trigger_matches($listAuto, $al, 'automation_matches')
                : automation_matches($listAuto, $al);
            if (!$matches) continue;                                      // cheap pre-filter on the list row
            if (!automation_alert_age_eligible($al)) { $bump('skipped'); continue; }
            if (!function_exists('automation_approval_guarded')) { $bump('storage_unavailable'); continue; }

            // Phase 4A.4 ATOMICITY — one transactionally-stable approval context per (automation, alert)
            // candidate, IMMEDIATELY before reservation + job creation. It re-fetches and LOCKS the CURRENT
            // automation + referenced script + decisions, confirms BOTH approved UNDER LOCK, re-evaluates
            // match/cap/duplicate/cooldown from the LOCKED row, and performs the reservation, exact-snapshot
            // job insert, run_count update, and automation_runs.job_id update INSIDE the same transaction. On
            // any refusal or failure the whole transaction rolls back — NO reservation, NO job, NO run_count.
            $res = automation_dispatch_candidate($aid, $al);
            if (!empty($res['ok'])) $firedForAuto++;
            $reason = !empty($res['ok']) ? 'fired' : (string)($res['reason'] ?? 'internal_error');
            $bump($reason);
            if (in_array($reason, ['storage_unavailable', 'internal_error'], true)) $hadError = true;
        }
    }
    });
    if ($tenantRun['exit_code'] !== 0) {
        $counts['internal_error'] += $tenantRun['failed'];
        $hadError = true;
    }
} catch (Throwable $e) {
    $bump('internal_error');   // safe aggregate only — no driver/PDO message or stack trace is ever printed
    $hadError = true;
}

$parts = [];
foreach ($counts as $k => $v) {
    if ($v > 0 || ($k === 'safety_blocked' && ($counts['westy_only'] > 0 || $counts['offline'] > 0))) {
        $parts[] = $k . '=' . $v;
    }
}
$line('done. ' . ($parts ? implode(', ', $parts) : 'nothing to do'));
$mpHeartbeat?->finish($hadError ? 1 : 0); exit($hadError ? 1 : 0);   // a top-level failure (e.g. DB unreachable) exits non-zero, without leaking details
