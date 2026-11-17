<?php
/**
 * Milepost — Phase 3 increment 2b: patch ring-rollout driver (CLI-only, every 1 min).
 *
 * Drives each `running` patch_rollouts row through its ring order. Per current-ring device:
 *   pending -> (in window + online + has auto-approve KBs) create patch_install job -> installing
 *   installing -> (job done) installed | (job error) failed
 *   installed -> (auto-approve updates gone) [reboot if required + policy allows] -> verified
 *                | (still pending) failed
 * When the ring is complete + baked, advance to the next ring; if a ring's failure rate hits
 * max_failure_pct, HALT. Reuses the 2a patch_install job, maintenance windows, and the patch policy.
 * PORTAL-ONLY — no agent change. Gated by config.php patch.enabled.
 *
 * cPanel cron (every minute):
 *   * * * * * /usr/local/bin/php /home/<acct>/public_html/8westit/webapp/portal/cron/patch_rollout.php >/dev/null 2>&1
 */
declare(strict_types=1);
$mpHeartbeat = null;
if (PHP_SAPI === 'cli' && is_file(__DIR__ . '/../lib/cron_heartbeat.php')) {
    require_once __DIR__ . '/../lib/cron_heartbeat.php';
    $mpHeartbeat = cron_heartbeat_start('patch_rollout', 900);
}

require_once __DIR__ . '/../lib/feature_customer_scope.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: this maintenance script is CLI-only.\n");
}

require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/alerts.php';   // maintenance_active_for_agent() + mw_is_active_now()
require_once __DIR__ . '/../lib/jobs.php';     // mp_job_insert() — the canonical jobs-row mint
require_once __DIR__ . '/../lib/patch_health_gate.php';   // pure ring-promotion gate (DEFAULT OFF)

$line = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };
if (!patch_enabled()) { $line('patch disabled — nothing to do.'); $mpHeartbeat?->finish(0); exit(0); }

try {
    $pdo = db();
} catch (Throwable $e) {
    $line('tenant fan-out FAILED: internal_error=1');
    $mpHeartbeat?->finish(1); exit(1);
}
$now   = gmdate('Y-m-d H:i:s');
$nowTs = strtotime($now . ' UTC');

/* Phase 7 / Slice B: rollouts advance once per ACTIVE tenant, bound via tenant_scope(). The
   driving read is bounded to that tenant's rollouts and patch_ring_agents() resolves only that
   tenant's devices, so one tenant's ring can never enroll, patch, or reboot another tenant's
   machine. One active tenant = today's rows, byte-identical. */
try {
$tenantRun = mp_run_active_tenants($pdo, function () use ($pdo, $now, $nowTs, $line): void {
        $tenantFailures = 0;
        $tenantId = tenant_require();

        // Expand due recurring templates into ordinary rollout runs. Each schedule row is locked
        // under the active-tenant lifecycle lock; the slot is re-evaluated under lock and the
        // (schedule_id, scheduled_for) unique key makes overlapping cron ticks idempotent.
        $schedSt = tenant_prepare($pdo,
            'SELECT id FROM patch_rollout_schedules WHERE tenant_id=? AND is_enabled=1',
            $tenantId
        );
        $schedSt->execute([$tenantId]);
        foreach ($schedSt->fetchAll() as $candidateSchedule) {
            try {
                mp_active_tenant_write($pdo, $tenantId,
                    static function (PDO $transactionPdo) use ($candidateSchedule, $tenantId, $nowTs): void {
                        $lock = tenant_prepare($transactionPdo,
                            'SELECT * FROM patch_rollout_schedules WHERE id=? AND tenant_id=? AND is_enabled=1 FOR UPDATE',
                            $tenantId
                        );
                        $lock->execute([(int)$candidateSchedule['id'], $tenantId]);
                        $schedule = $lock->fetch();
                        if (!is_array($schedule)) return;
                        $slot = patch_schedule_due_slot($schedule, $nowTs);
                        if ($slot === null) return;

                        $name = mb_substr((string)$schedule['name'] . ' — ' . substr($slot, 0, 10), 0, 128);
                        $insert = tenant_prepare($transactionPdo,
                            "INSERT INTO patch_rollouts
                               (tenant_id,schedule_id,scheduled_for,name,scope_type,scope_id,window_id,ring_order,current_ring,status,advance_after_min,max_failure_pct,created_by)
                             VALUES (?,?,?,?,?,?,?,?,?,'running',?,?,?)",
                            $tenantId
                        );
                        $insert->execute([
                            $tenantId, (int)$schedule['id'], $slot, $name,
                            (string)$schedule['scope_type'], $schedule['scope_id'], $schedule['window_id'],
                            (string)$schedule['ring_order'], '', (int)$schedule['advance_after_min'],
                            (float)$schedule['max_failure_pct'], $schedule['created_by'],
                        ]);
                        $claim = tenant_prepare($transactionPdo,
                            'UPDATE patch_rollout_schedules SET last_run_at=? WHERE id=? AND tenant_id=?',
                            $tenantId
                        );
                        $claim->execute([$slot, (int)$schedule['id'], $tenantId]);
                        if ($claim->rowCount() !== 1) throw new RuntimeException('schedule claim failed');
                        audit(null, null, 'patch_schedule_run', 'schedule#' . (int)$schedule['id'] . ' rollout#' . (int)$transactionPdo->lastInsertId());
                    }
                );
            } catch (TenantLifecycleInvalid $e) { throw $e; }
            catch (Throwable $e) { if ($tenantFailures < 9999) $tenantFailures++; }
        }

        $rolloutsSt = tenant_prepare($pdo, "SELECT * FROM patch_rollouts WHERE status='running' AND tenant_id = ?");
        $rolloutsSt->execute([$tenantId]);
        $rollouts = $rolloutsSt->fetchAll();
        $line('running rollouts: ' . count($rollouts));
        foreach ($rollouts as $candidate) {
            try {
                // The initial list may be stale. Take the same active-tenant registry lock used by
                // suspend/close, then lock and re-read the exact running rollout before any target
                // mutation or job mint. Lifecycle-first refuses this tick; tick-first commits all
                // of its work before lifecycle expires the jobs, fails targets, and halts rollout.
                mp_active_tenant_write(
                    $pdo,
                    $tenantId,
                    static function (PDO $transactionPdo) use (
                        $candidate, $tenantId, $now, $nowTs, $line, &$tenantFailures
                    ): void {
                        $lock = tenant_prepare(
                            $transactionPdo,
                            "SELECT * FROM patch_rollouts
                              WHERE id=? AND tenant_id=? AND status='running'
                              FOR UPDATE",
                            $tenantId
                        );
                        $lock->execute([(int)$candidate['id'], $tenantId]);
                        $rollout = $lock->fetch();
                        if (!is_array($rollout)) return;
                        patch_rollout_tick(
                            $transactionPdo,
                            $rollout,
                            $now,
                            $nowTs,
                            $line,
                            $tenantFailures
                        );
                    }
                );
            }
            catch (TenantLifecycleInvalid $e) { throw $e; }
            catch (Throwable $e) { if ($tenantFailures < 9999) $tenantFailures++; }
        }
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
$line('done.');

/** Advance one locked, currently-running rollout by one tick. */
function patch_rollout_tick(PDO $pdo, array $ro, string $now, int $nowTs, callable $line, int &$tenantFailures): void
{
    if (!$pdo->inTransaction()) {
        throw new TenantLifecycleInvalid('patch rollout tick requires an active-tenant transaction');
    }
    $roId  = (int)$ro['id'];
    $rings = json_decode((string)$ro['ring_order'], true);
    if (!is_array($rings) || !$rings) { $line("rollout $roId: no ring_order"); return; }

    // Initialize the current ring on first run.
    $ring = (string)$ro['current_ring'];
    if ($ring === '' || !in_array($ring, $rings, true)) {
        $ring = (string)$rings[0];
        tenant_query($pdo, "UPDATE patch_rollouts SET current_ring=?, ring_started_at=? WHERE id=? AND tenant_id=? AND status='running'", [$ring, $now, $roId, tenant_require()]);
        $ro['ring_started_at'] = $now;
    }

    // 1) Enroll this ring's devices as targets (once).
    $existing = [];
    $st = $pdo->prepare('SELECT agent_id FROM patch_rollout_targets WHERE rollout_id=? FOR UPDATE');
    $st->execute([$roId]);
    foreach ($st as $r) $existing[(int)$r['agent_id']] = true;
    foreach (patch_ring_agents($ro, $ring) as $aid) {
        if (!isset($existing[$aid])) {
            $pdo->prepare("INSERT INTO patch_rollout_targets (rollout_id, agent_id, ring, state) VALUES (?,?,?,'pending')")
                ->execute([$roId, $aid, $ring]);
        }
    }

    // 2) Step every target in the current ring.
    $ts = $pdo->prepare('SELECT * FROM patch_rollout_targets WHERE rollout_id=? AND ring=? FOR UPDATE');
    $ts->execute([$roId, $ring]);
    foreach ($ts->fetchAll() as $t) {
        try { patch_target_step($pdo, $ro, $t, $nowTs); }
        catch (Throwable $e) { if ($tenantFailures < 9999) $tenantFailures++; }
    }

    // 3) Ring completion → auto-halt on failures, else advance after bake.
    $by = ['pending' => 0, 'installing' => 0, 'installed' => 0, 'verified' => 0, 'failed' => 0];
    $cs = $pdo->prepare('SELECT state, COUNT(*) c FROM patch_rollout_targets WHERE rollout_id=? AND ring=? GROUP BY state');
    $cs->execute([$roId, $ring]);
    foreach ($cs as $r) $by[$r['state']] = (int)$r['c'];
    $total   = array_sum($by);
    $done    = $by['verified'] + $by['failed'];
    $failPct = $total > 0 ? ($by['failed'] / $total * 100) : 0.0;

    if ($total > 0 && $failPct >= (float)$ro['max_failure_pct']) {
        tenant_query($pdo, "UPDATE patch_rollouts SET status='halted' WHERE id=? AND tenant_id=? AND status='running'", [$roId, tenant_require()]);
        $line("rollout $roId ring '$ring' HALTED: failures {$failPct}% >= {$ro['max_failure_pct']}%");
        return;
    }
    $baked    = !empty($ro['ring_started_at']) && ($nowTs - strtotime($ro['ring_started_at'] . ' UTC')) >= ((int)$ro['advance_after_min'] * 60);
    $complete = ($total === 0) || ($done === $total);
    if ($complete && ($total === 0 || $baked)) {
        $idx = array_search($ring, $rings, true);
        if ($idx !== false && $idx + 1 < count($rings)) {
            // Health gate (DEFAULT OFF — absent config leaves promotion decisions unchanged):
            // HOLD the promotion while this ring's devices carry active alerts. Re-checked every
            // tick; never changes rollout state — max_failure_pct auto-halt is unchanged.
            $gcfg = mp_ring_gate_config(cfg('patch', []));
            if ($gcfg !== null) {
                $patchSettings = cfg('patch', []);
                $gateClients = mp_feature_scoped_clients($pdo, mp_feature_config_scope($patchSettings['rollout_health_gate']), tenant_require());
                // A shared rollout cannot be held on behalf of one enrolled client.
                // Existing-client activation therefore applies to client-scoped rollouts.
                if ($gateClients !== null && (($ro['scope_type'] ?? '') !== 'client'
                    || !in_array((int)($ro['scope_id'] ?? 0), $gateClients, true))) $gcfg = null;
            }
            if ($gcfg !== null && $total > 0) {
                $sv = $pdo->prepare(
                    "SELECT al.severity
                       FROM alerts al
                       JOIN patch_rollout_targets t ON t.agent_id = al.agent_id
                      WHERE t.rollout_id = ? AND t.ring = ? AND al.status IN ('open','acked')"
                );
                $sv->execute([$roId, $ring]);
                $verdict = mp_ring_gate_verdict($gcfg, array_column($sv->fetchAll(), 'severity'));
                if ($verdict['blocked']) {
                    patch_rollout_health_observe($pdo, $ro, $ring, $verdict, gmdate('Y-m-d H:i:s'));
                    $line("rollout $roId: ring '$ring' complete but promotion HELD by health gate: {$verdict['reason']}");
                    return;
                }
            }
            // Record release only when the existing advance path is actually reached. This
            // includes disabled/out-of-scope gates and empty rings; no new eligibility choice.
            patch_rollout_health_observe($pdo, $ro, $ring, ['blocked' => false, 'reason' => ''], gmdate('Y-m-d H:i:s'));
            $next = (string)$rings[$idx + 1];
            tenant_query($pdo, "UPDATE patch_rollouts SET current_ring=?, ring_started_at=? WHERE id=? AND tenant_id=? AND status='running'", [$next, $now, $roId, tenant_require()]);
            $line("rollout $roId: ring '$ring' done ({$by['verified']} ok / {$by['failed']} failed) → advance to '$next'");
        } else {
            tenant_query($pdo, "UPDATE patch_rollouts SET status='completed' WHERE id=? AND tenant_id=? AND status='running'", [$roId, tenant_require()]);
            $line("rollout $roId COMPLETED (last ring '$ring')");
        }
    }
}

function patch_target_step(PDO $pdo, array $ro, array $t, int $nowTs): void
{
    $aid   = (int)$t['agent_id'];
    $tid   = (int)$t['id'];
    $state = (string)$t['state'];

    if ($state === 'pending') {
        // Only kick off when the device is ONLINE and inside the install window, so the queued job
        // runs (near-)immediately within the window rather than whenever the agent next polls.
        if (!rollout_online($pdo, $aid, $nowTs) || !rollout_in_window($pdo, $ro, $aid, $nowTs)) return;
        $kbs  = array_slice(patch_auto_approve_kbs($aid), 0, 100);   // WU track
        $apps = array_slice(winget_auto_upgrade_ids($aid), 0, 100);  // winget track (opt-in per policy)
        if (!$kbs && !$apps) {   // nothing auto-approvable pending → this device is already compliant
            $pdo->prepare("UPDATE patch_rollout_targets SET state='verified' WHERE id=? AND state='pending'")->execute([$tid]);
            return;
        }
        if ($kbs && !patch_agent_supports_action($pdo, $aid, 'action_patch_install')) {
            $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error=? WHERE id=? AND state='pending'")
                ->execute(['Agent has not advertised safe Windows patch installation; update the Milepost agent first.', $tid]);
            return;
        }
        if ($apps && !patch_agent_supports_action($pdo, $aid, 'action_winget_install')) {
            $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error=? WHERE id=? AND state='pending'")
                ->execute(['Agent has not advertised safe app patch installation; update the Milepost agent first.', $tid]);
            return;
        }
        $kbPayload  = implode(',', $kbs);
        $appPayload = implode(',', $apps);
        $installJob = null; $wingetJob = null;
        if ($kbs) {
            $installJob = mp_job_insert($pdo, $aid, null, 'patch_install', $kbPayload);
        }
        if ($apps) {
            $wingetJob = mp_job_insert($pdo, $aid, null, 'winget_install', $appPayload);
        }
        $pdo->prepare("UPDATE patch_rollout_targets SET state='installing', install_job_id=?, winget_job_id=?, kb_list=?, app_list=?, attempts=attempts+1 WHERE id=? AND state='pending'")
            ->execute([$installJob, $wingetJob, $kbPayload, $appPayload, $tid]);
        return;
    }

    if ($state === 'installing') {
        // Wait for BOTH tracks (whichever exist). Any error => failed; all present jobs done => installed.
        $err = null; $allDone = true;
        foreach (['install_job_id' => 'WU install', 'winget_job_id' => 'winget upgrade'] as $col => $label) {
            $jid = (int)$t[$col];
            if ($jid === 0) continue;
            $js = $pdo->prepare('SELECT status, output FROM jobs WHERE id=?'); $js->execute([$jid]);
            $job = $js->fetch();
            if (!$job) { $err = "$label job missing"; break; }
            if ($job['status'] === 'error') { $err = mb_substr($label . ': ' . (string)$job['output'], 0, 255); break; }
            if ($job['status'] === 'expired') { $err = mb_substr($label . ': job expired', 0, 255); break; }
            if ($job['status'] !== 'done') $allDone = false;
        }
        if ($err !== null) { $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error=? WHERE id=? AND state='installing'")->execute([$err, $tid]); return; }
        if ($allDone) $pdo->prepare("UPDATE patch_rollout_targets SET state='installed' WHERE id=? AND state='installing'")->execute([$tid]);
        return;   // queued/running → wait
    }

    if ($state === 'installed') {
        // The agent self-rescans after installing. Before concluding anything, make sure the scan we
        // read actually POST-DATES the install job — a stale pre-install scan would falsely report the
        // pushed KBs/apps as "still pending" and fail a target that actually succeeded. Per track: wait
        // until a fresh scan lands, then decide verified vs failed. If no fresh scan arrives within ~6h
        // of the install completing, fail honestly with a clear reason.
        $SIX_HOURS = 6 * 3600;
        $kbList  = patch_kb_sanitize((string)$t['kb_list']);
        $appList = winget_id_sanitize((string)$t['app_list']);
        $wu  = ($kbList  && (int)$t['install_job_id'] > 0) ? rollout_job_times($pdo, (int)$t['install_job_id']) : null;
        $app = ($appList && (int)$t['winget_job_id']  > 0) ? rollout_job_times($pdo, (int)$t['winget_job_id'])  : null;

        // --- WU (OS patch) track ---
        if ($kbList) {
            $ps     = patch_status($aid);
            $scanTs = ($ps && !empty($ps['last_scan_at'])) ? strtotime($ps['last_scan_at'] . ' UTC') : null;
            // Fresh = the rescan STARTED after the install began. The agent rescans + self-reports BEFORE
            // it posts the job result, so last_scan_at can land after picked_at but before finished_at —
            // so compare against job START (picked_at), not completion, or a real success would wait to 6h.
            $fresh = $scanTs !== null && $wu !== null && $wu['start'] !== null && $scanTs > $wu['start'];
            if (!$fresh) {
                if ($wu !== null && $wu['done'] !== null && ($nowTs - $wu['done']) >= $SIX_HOURS) {
                    $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error='no post-install scan received' WHERE id=? AND state='installed'")->execute([$tid]);
                }
                return;   // keep waiting (bounded by the 6h-after-completion check above)
            }
            if (array_intersect($kbList, patch_auto_approve_kbs($aid))) {
                $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error='updates still pending after install' WHERE id=? AND state='installed'")->execute([$tid]);
                return;
            }
        }

        // --- winget (third-party app) track ---
        if ($appList) {
            $ws     = winget_status($aid);
            $scanTs = ($ws && !empty($ws['last_scan_at'])) ? strtotime($ws['last_scan_at'] . ' UTC') : null;
            $fresh  = $scanTs !== null && $app !== null && $app['start'] !== null && $scanTs > $app['start'];
            if (!$fresh) {
                if ($app !== null && $app['done'] !== null && ($nowTs - $app['done']) >= $SIX_HOURS) {
                    $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error='no post-install scan received' WHERE id=? AND state='installed'")->execute([$tid]);
                }
                return;
            }
            if (array_intersect($appList, winget_auto_upgrade_ids($aid))) {
                $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error='updates still pending after install' WHERE id=? AND state='installed'")->execute([$tid]);
                return;
            }
        }

        // Both tracks verified by a fresh scan → reboot (WU, per policy) or verify.
        $ps       = patch_settings_for_agent($aid);
        $policy   = (string)($ps['reboot']['policy'] ?? 'if_required');
        $graceMin = max(0, (int)($ps['reboot']['grace_min'] ?? 60));
        $prompt   = !empty($ps['reboot']['prompt_user']);
        $status   = patch_status($aid);
        $needBoot = $status && (int)$status['reboot_pending'] === 1 && in_array($policy, ['if_required', 'force'], true);
        if ($needBoot && (int)$t['reboot_job_id'] === 0) {
            // Reboot inside the maintenance window, but only AFTER the grace period has elapsed since
            // the install finished (roadmap: if_required reboots in-window with grace).
            $installDone = max((int)($wu['done'] ?? 0), (int)($app['done'] ?? 0));   // completion time; 0 if neither
            $graceOk     = $installDone === 0 || ($nowTs >= $installDone + $graceMin * 60);
            $canBoot     = ($policy === 'force') || rollout_in_window($pdo, $ro, $aid, $nowTs);
            if ($graceOk && $canBoot && rollout_online($pdo, $aid, $nowTs)) {
                if (!patch_agent_supports_action($pdo, $aid, 'action_patch_reboot')) {
                    $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error=? WHERE id=? AND state='installed'")
                        ->execute(['Agent has not advertised controlled post-patch restart support; update the Milepost agent first.', $tid]);
                    return;
                }
                $warningSeconds = $prompt ? 300 : 30;
                $payload = json_encode([
                    'warning_seconds' => $warningSeconds,
                    'comment' => 'Milepost is restarting this computer to finish approved updates. Save your work now.',
                ], JSON_UNESCAPED_SLASHES);
                $rebootJob = mp_job_insert($pdo, $aid, null, 'restart', $payload);
                $pdo->prepare("UPDATE patch_rollout_targets SET reboot_job_id=? WHERE id=? AND state='installed' AND (reboot_job_id IS NULL OR reboot_job_id=0)")
                    ->execute([$rebootJob, $tid]);
            }
            return;   // wait for grace / window / reboot to clear reboot_pending
        }
        if ($needBoot && (int)$t['reboot_job_id'] !== 0) {
            $reboot = rollout_job_state($pdo, (int)$t['reboot_job_id']);
            if ($reboot === null) {
                $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error='restart job missing' WHERE id=? AND state='installed'")->execute([$tid]);
                return;
            }
            if (in_array($reboot['status'], ['error', 'expired'], true)) {
                $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error=? WHERE id=? AND state='installed'")
                    ->execute(['controlled restart ' . $reboot['status'], $tid]);
                return;
            }
            if ($reboot['status'] !== 'done' || $reboot['done'] === null) return;

            $warningSeconds = $prompt ? 300 : 30;
            $returnAfter = $reboot['done'] + $warningSeconds + 60;
            if ((int)($t['reboot_scan_job_id'] ?? 0) === 0) {
                if (!rollout_agent_seen_after($pdo, $aid, $returnAfter)) {
                    if ($nowTs >= $returnAfter + 30 * 60) {
                        $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error='computer did not return after controlled restart' WHERE id=? AND state='installed'")->execute([$tid]);
                    }
                    return;
                }
                $scanJob = mp_job_insert($pdo, $aid, null, 'patch_scan', '');
                $pdo->prepare("UPDATE patch_rollout_targets SET reboot_scan_job_id=? WHERE id=? AND state='installed' AND (reboot_scan_job_id IS NULL OR reboot_scan_job_id=0)")
                    ->execute([$scanJob, $tid]);
                return;
            }

            $scan = rollout_job_state($pdo, (int)$t['reboot_scan_job_id']);
            if ($scan === null || in_array($scan['status'], ['error', 'expired'], true)) {
                $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error='post-restart patch scan failed' WHERE id=? AND state='installed'")->execute([$tid]);
                return;
            }
            if ($scan['status'] !== 'done') return;
            $postStatus = patch_status($aid);
            if (!$postStatus || (int)$postStatus['reboot_pending'] === 1) {
                $pdo->prepare("UPDATE patch_rollout_targets SET state='failed', last_error='restart is still pending after controlled restart' WHERE id=? AND state='installed'")->execute([$tid]);
                return;
            }
            $pdo->prepare("UPDATE patch_rollout_targets SET state='verified' WHERE id=? AND state='installed'")->execute([$tid]);
            return;
        }
        $pdo->prepare("UPDATE patch_rollout_targets SET state='verified' WHERE id=? AND state='installed'")->execute([$tid]);
    }
}

/** Job timing (UTC epochs): start = picked_at (fallback finished_at), done = finished_at (fallback picked_at). */
function rollout_job_times(PDO $pdo, int $jobId): ?array
{
    $st = $pdo->prepare('SELECT picked_at, finished_at FROM jobs WHERE id=?');
    $st->execute([$jobId]);
    $r = $st->fetch();
    if (!$r) return null;
    $p = !empty($r['picked_at'])   ? strtotime($r['picked_at']   . ' UTC') : null;
    $f = !empty($r['finished_at']) ? strtotime($r['finished_at'] . ' UTC') : null;
    return ['start' => $p ?? $f, 'done' => $f ?? $p];
}

/** Current job status plus completion epoch for bounded restart handling. */
function rollout_job_state(PDO $pdo, int $jobId): ?array
{
    $st = $pdo->prepare('SELECT status, finished_at, picked_at FROM jobs WHERE id=?');
    $st->execute([$jobId]);
    $r = $st->fetch();
    if (!$r) return null;
    $done = !empty($r['finished_at']) ? strtotime($r['finished_at'] . ' UTC') : null;
    return ['status' => (string)$r['status'], 'done' => $done];
}

/** The endpoint has checked in after the restart's warning/deadline elapsed. */
function rollout_agent_seen_after(PDO $pdo, int $agentId, int $afterTs): bool
{
    $st = $pdo->prepare('SELECT last_seen_at FROM agents WHERE id=? AND tenant_id=? AND is_archived=0');
    $st->execute([$agentId, tenant_require()]);
    $seen = $st->fetchColumn();
    return $seen !== false && $seen !== null && strtotime((string)$seen . ' UTC') > $afterTs;
}

/** Online if seen within 2.5× its heartbeat interval (mirrors render.php agent_is_online). */
function rollout_online(PDO $pdo, int $agentId, int $nowTs): bool
{
    $st = $pdo->prepare('SELECT last_seen_at, heartbeat_secs FROM agents WHERE id=? AND is_archived=0');
    $st->execute([$agentId]);
    $a = $st->fetch();
    if (!$a || empty($a['last_seen_at'])) return false;
    $hb = max(30, (int)($a['heartbeat_secs'] ?: 60));
    return ($nowTs - strtotime($a['last_seen_at'] . ' UTC')) <= $hb * 2.5;
}

/** Install/reboot only inside the rollout's maintenance window (or any window if none is set). */
function rollout_in_window(PDO $pdo, array $ro, int $agentId, int $nowTs): bool
{
    $wid = $ro['window_id'] !== null ? (int)$ro['window_id'] : 0;
    if ($wid > 0) {
        $w = tenant_prepare($pdo, 'SELECT starts_at, ends_at, recurrence, is_enabled FROM maintenance_windows WHERE id=? AND tenant_id=?');
        $w->execute([$wid, tenant_require()]);
        $win = $w->fetch();
        return $win && (int)$win['is_enabled'] === 1 && mw_is_active_now($win, $nowTs);
    }
    return maintenance_active_for_agent($agentId, $nowTs);
}
