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

require_once __DIR__ . '/../lib/automation.php';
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

$line = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };
if (!automation_enabled()) { $line('automation disabled — nothing to do.'); exit(0); }

// SAFE AGGREGATE OUTPUT ONLY (Phase 4A.4 C6): bounded reason counts — never a name, id, agent id, alert id,
// job id, rule key, fingerprint, note, payload, SQL/PDO error, or stack trace.
$counts = ['fired' => 0, 'approval_blocked' => 0, 'stale' => 0, 'missing_reference' => 0,
           'storage_unavailable' => 0, 'malformed' => 0, 'safety_blocked' => 0,
           'skipped' => 0, 'internal_error' => 0];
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
    // ALL currently-open alerts on NON-archived agents — no age window; uq_autorun prevents re-firing, and a
    // chronically-open alert must still trigger. Archived devices are excluded so a decommissioned endpoint
    // never gets a self-heal job. (Cheap candidate list; the automation is re-fetched and LOCKED per fire.)
    $alertsSt = $pdo->prepare(
        "SELECT a.id, a.agent_id, a.rule_key, a.metric_key, a.instance, a.severity
           FROM alerts a JOIN agents ag ON ag.id = a.agent_id
          WHERE a.status='open' AND ag.is_archived=0 AND ag.tenant_id = ?"
    );
    $alertsSt->execute([tenant_require()]);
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
            if (!function_exists('automation_approval_guarded')) { $bump('storage_unavailable'); continue; }

            // Phase 4A.4 ATOMICITY — one transactionally-stable approval context per (automation, alert)
            // candidate, IMMEDIATELY before reservation + job creation. It re-fetches and LOCKS the CURRENT
            // automation + referenced script + decisions, confirms BOTH approved UNDER LOCK, re-evaluates
            // match/cap/duplicate/cooldown from the LOCKED row, and performs the reservation, exact-snapshot
            // job insert, run_count update, and automation_runs.job_id update INSIDE the same transaction. On
            // any refusal or failure the whole transaction rolls back — NO reservation, NO job, NO run_count.
            $res = automation_approval_guarded('automation', $aid, static function (array $ctx) use ($al): array {
                $pdo = $ctx['pdo'];
                $a   = $ctx['subject'];                                       // locked current automation row
                $id  = (int)$a['id'];
                if (empty($a['is_enabled']))       return ['ok' => false, 'reason' => 'skipped'];             // no longer enabled
                if (!automation_enabled())         return ['ok' => false, 'reason' => 'safety_blocked'];      // master gate flipped off
                $contract = automation_v2_contract($a, $ctx['script']);
                if (empty($contract['ok']))        return ['ok' => false, 'reason' => 'malformed'];           // catalog/profile drift
                $isV2 = ($contract['mode'] ?? '') === 'v2';
                // Phase 4A.4 candidate hardening — re-read the candidate alert from CURRENT state before any
                // reservation or job, so a stale list entry cannot fire: require it to still exist, still be
                // open, and its agent still non-archived, then target the CURRENT row. The final v2 outcome
                // reservation performs the authoritative locking/open-lineage check immediately before commit.
                // Slice B: the re-read also re-asserts the device owner, so a device reassigned to another
                // tenant between list and fire can no longer be targeted.
                $alSt = $pdo->prepare("SELECT a.id, a.agent_id, a.rule_key, a.metric_key, a.instance, a.severity FROM alerts a JOIN agents ag ON ag.id = a.agent_id WHERE a.id=? AND a.status='open' AND ag.is_archived=0 AND ag.tenant_id=?");
                $alSt->execute([(int)$al['id'], tenant_require()]);
                $al = $alSt->fetch();
                if (!$al)                          return ['ok' => false, 'reason' => 'skipped'];             // closed/gone alert or archived agent

                $agent = null;
                if ($isV2) {
                    // Serialize all tenant-wide v2 safety reads and freeze current endpoint ownership/scope.
                    // Locking reads below see the latest committed state even under MySQL REPEATABLE READ.
                    $tenant = $pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
                    $tenant->execute([tenant_require()]);
                    if ($tenant->fetchColumn() !== 'active') return ['ok' => false, 'reason' => 'safety_blocked'];

                    $agentSt = tenant_prepare($pdo,
                        'SELECT ag.id, ag.client_id, ag.site_id, ag.group_id, ag.os_name,
                                ag.capabilities_json, ag.last_seen_at, ag.presence, ag.is_archived, ag.isolated
                           FROM automations a
                           JOIN agents ag ON ag.tenant_id = a.tenant_id
                          WHERE a.id=? AND a.tenant_id=? AND ag.id=? FOR UPDATE'
                    );
                    $agentSt->execute([$id, tenant_require(), (int)$al['agent_id']]);
                    $agent = $agentSt->fetch();
                    if (!is_array($agent)) return ['ok' => false, 'reason' => 'safety_blocked'];
                }

                // One decision clock, sampled inside the protected callback after the v2 ownership locks.
                $decisionTs = time();
                $matches = $isV2
                    ? self_healing_v2_trigger_matches(
                        $a,
                        $al,
                        static fn(array $automation, array $alert): bool =>
                            automation_matches_agent_snapshot($automation, $alert, $agent)
                    )
                    : automation_matches($a, $al);
                if (!$matches)                     return ['ok' => false, 'reason' => 'skipped'];             // no longer matches (edited/moved)
                $cap = (int)$a['max_per_day'];                               // authoritative cap, under lock
                if ($cap > 0) {
                    $c = $pdo->prepare('SELECT COUNT(*) FROM automation_runs WHERE automation_id=? AND created_at >= ?');
                    $c->execute([$id, gmdate('Y-m-d 00:00:00', $decisionTs)]);
                    if ((int)$c->fetchColumn() >= $cap) return ['ok' => false, 'reason' => 'skipped'];        // daily cap reached
                }
                $ex = $pdo->prepare('SELECT 1 FROM automation_runs WHERE automation_id=? AND alert_id=?');
                $ex->execute([$id, (int)$al['id']]);
                if ($ex->fetchColumn()) return ['ok' => false, 'reason' => 'skipped'];                         // already fired for this alert
                if ((int)$a['cooldown_min'] > 0) {
                    $lr = $pdo->prepare('SELECT MAX(created_at) FROM automation_runs WHERE automation_id=? AND agent_id=?');
                    $lr->execute([$id, (int)$al['agent_id']]);
                    $last = $lr->fetchColumn();
                    if ($last && ($decisionTs - strtotime($last . ' UTC')) < (int)$a['cooldown_min'] * 60) return ['ok' => false, 'reason' => 'skipped'];  // within cooldown
                }

                if ($isV2) {
                    $policy = $contract['policy'];
                    if (!is_array($policy)
                        || !function_exists('mp_agent_job_decision')
                        || !function_exists('policy_load_assignments')
                        || !function_exists('alert_lookup_rule')) {
                        return ['ok' => false, 'reason' => 'storage_unavailable'];
                    }

                    $maintenance = self_healing_v2_maintenance_active($pdo, $id, (int)$al['agent_id'], $decisionTs);
                    $eligible = self_healing_v2_endpoint_eligibility(
                        $agent,
                        $policy,
                        mp_agent_job_decision($agent, 'powershell'),
                        $maintenance,
                        $decisionTs
                    );
                    if (empty($eligible['ok'])) return ['ok' => false, 'reason' => 'safety_blocked'];

                    // The verifier must outlive the CURRENT alert clear window. Policy storage failures are
                    // not allowed to degrade to defaults for an autonomous repair.
                    $assignments = policy_load_assignments(true);
                    if (!is_array($assignments)) return ['ok' => false, 'reason' => 'storage_unavailable'];
                    $effective = policy_resolve(policy_scope_chain($agent), $assignments);
                    $thresholds = is_array($effective['thresholds'] ?? null) ? $effective['thresholds'] : [];
                    $alertRule = alert_lookup_rule($thresholds, (string)$al['metric_key'], (string)$al['instance']);
                    if (!is_array($alertRule)
                        || (function_exists('alert_human_resolve_only') && alert_human_resolve_only((string)$al['metric_key']))
                        || (int)$policy['verification_timeout_min'] <= (int)$alertRule['clear_min']) {
                        return ['ok' => false, 'reason' => 'safety_blocked'];
                    }

                    $hourly = self_healing_v2_tenant_hourly_decision(
                        self_healing_v2_tenant_hourly_count($pdo, gmdate('Y-m-d H:00:00', $decisionTs)),
                        $policy
                    );
                    if (empty($hourly['ok'])) return ['ok' => false, 'reason' => 'safety_blocked'];
                    $circuit = self_healing_v2_circuit_status($pdo, $id, $policy, $decisionTs);
                    if (!empty($circuit['open'])) return ['ok' => false, 'reason' => 'safety_blocked'];
                }

                // Reserve (uq_autorun) INSIDE the txn — rolled back with everything on any later failure.
                try { $pdo->prepare('INSERT INTO automation_runs (automation_id, alert_id, agent_id) VALUES (?,?,?)')->execute([$id, (int)$al['id'], (int)$al['agent_id']]); }
                catch (Throwable $e) { return ['ok' => false, 'reason' => 'skipped']; }   // uq_autorun: another tick claimed it
                $runId = (int)$pdo->lastInsertId();
                // Enqueue using the LOCKED script snapshot (no refetch), inside the same transaction. A failed
                // enqueue (non-runnable snapshot, no positive job id, or run-count miss) returns a failed
                // protected result, so the WHOLE transaction rolls back — the automation_runs reservation, the
                // job insert, and the run_count update. "fired" is never reported when no job exists.
                $enq = mp_enqueue_locked_script($ctx['pdo'], $ctx['script'], (int)$al['agent_id']);
                if (empty($enq['ok'])) return ['ok' => false, 'reason' => ((string)($enq['reason'] ?? '') === 'malformed' ? 'malformed' : 'internal_error')];
                // Bind the confirmed positive job id to the reservation, and CONFIRM the update landed before
                // reporting fired (only for a confirmed positive job id).
                $bind = $pdo->prepare('UPDATE automation_runs SET job_id=? WHERE id=?');
                $bind->execute([(int)$enq['job_id'], $runId]);
                if ($bind->rowCount() !== 1) return ['ok' => false, 'reason' => 'internal_error'];
                if ($isV2) {
                    $scriptFp = automation_approval_script_fingerprint($ctx['script']);
                    $approvalFp = automation_approval_automation_fingerprint($a, $scriptFp);
                    if (!preg_match('/^[0-9a-f]{64}$/D', $approvalFp)
                        || !self_healing_v2_outcome_reserve($pdo, $runId, ['approval_fingerprint' => $approvalFp])) {
                        return ['ok' => false, 'reason' => 'internal_error'];
                    }
                }
                return ['ok' => true, 'reason' => 'fired'];
            }, true);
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
foreach ($counts as $k => $v) { if ($v > 0) $parts[] = $k . '=' . $v; }
$line('done. ' . ($parts ? implode(', ', $parts) : 'nothing to do'));
exit($hadError ? 1 : 0);   // a top-level failure (e.g. DB unreachable) exits non-zero, without leaking details
