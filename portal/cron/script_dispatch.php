<?php
/**
 * Milepost — Phase 4 (Automation), increment 2: scheduled-script dispatcher (CLI-only, every 1 min).
 *
 * Fires each enabled, DUE script_schedule → enqueues one job per in-scope agent (via
 * script_run_on_agent, created_by NULL = system), then stamps last_run_at. Reuses the increment-1
 * script library + the existing agent job pipeline — no agent change.
 *
 * cPanel cron (every minute):
 *   * * * * * /usr/local/bin/php /home/<acct>/public_html/8westit/cron/script_dispatch.php >/dev/null 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: this maintenance script is CLI-only.\n");
}

require_once __DIR__ . '/../lib/scripts.php';
// Phase 4A.4 — version-bound approval library (defense-in-depth for autonomous dispatch). Loaded with an
// is_file() guard so the hermetic containment tests, which copy this dispatcher WITHOUT the approval
// library, do not fail at include time; when it is absent every due schedule fails closed below.
$mpApprovalLib = __DIR__ . '/../lib/automation_approval.php';
if (is_file($mpApprovalLib)) require_once $mpApprovalLib;

$line  = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };

// Phase 4A.2 MASTER GATE — scheduled dispatch is DEFAULT OFF and fails closed (missing/malformed/false all
// mean off). While it is off this dispatcher does NOTHING: it opens no database connection, queries no
// schedule, claims no row, stamps no last_run_at, and enqueues no job — even for a schedule marked On.
// Turning it on is a release requiring Mary + Frankie approval, not a Phase 4A sign-off.
if (!scheduled_scripts_enabled()) {
    $line('scheduled scripts are OFF (automation.scheduled_enabled) — no dispatch, no database access.');
    exit(0);
}

$pdo   = db();
$now   = gmdate('Y-m-d H:i:s');
$nowTs = strtotime($now . ' UTC');

$scheds = $pdo->query('SELECT * FROM script_schedules WHERE is_enabled=1')->fetchAll();
$line('enabled schedules: ' . count($scheds));

$blocked = [];   // safe aggregate: reason bucket => count (never names/bodies/fingerprints/SQL)

foreach ($scheds as $s) {
    try {
        if (!schedule_is_due($s, $nowTs)) continue;

        // Phase 4A.4 — VERSION-BOUND APPROVAL, reconfirmed INDEPENDENTLY and IMMEDIATELY BEFORE any job is
        // created. is_enabled and any prior UI check are NOT trusted: an enabled-but-unapproved schedule
        // (e.g. edited since approval → stale, rejected, or with an unapproved/AI-unreviewed script) is
        // skipped here. A skipped schedule is NOT claimed and its last_run_at is NOT stamped (it is simply
        // re-evaluated next tick), creates NO job, and increments NO run count. Fail closed when the approval
        // library or approval storage is unavailable.
        if (!function_exists('automation_approval_can_enable')) { $blocked['storage_unavailable'] = ($blocked['storage_unavailable'] ?? 0) + 1; continue; }
        $ap = automation_approval_can_enable('schedule', (int)$s['id']);
        if (empty($ap['ok'])) { $b = (string)($ap['reason'] ?? 'approval_blocked'); $blocked[$b] = ($blocked[$b] ?? 0) + 1; continue; }

        // Claim this schedule atomically BEFORE dispatching: stamp last_run_at only if it still holds
        // the value we read. A concurrent/overlapping cron tick that saw the same last_run_at loses the
        // race (rowCount 0) and skips, so the schedule dispatches exactly once per due window.
        $prev = $s['last_run_at'];
        if ($prev === null) {
            $claim = $pdo->prepare('UPDATE script_schedules SET last_run_at=? WHERE id=? AND last_run_at IS NULL');
            $claim->execute([$now, (int)$s['id']]);
        } else {
            $claim = $pdo->prepare('UPDATE script_schedules SET last_run_at=? WHERE id=? AND last_run_at=?');
            $claim->execute([$now, (int)$s['id'], $prev]);
        }
        if ($claim->rowCount() !== 1) { $line("schedule {$s['id']} already claimed by another tick — skip"); continue; }

        $agents = schedule_scope_agents((string)$s['scope_type'], $s['scope_id'] !== null ? (int)$s['scope_id'] : null);
        $n = 0;
        foreach ($agents as $aid) {
            if (script_run_on_agent((int)$s['script_id'], $aid, null) > 0) $n++;
        }
        $line("schedule {$s['id']} ({$s['recurrence']}) fired on $n agent(s)");
    } catch (Throwable $e) {
        // Safe, bounded output only — never a raw driver/PDO/SQL message or stack trace.
        $line("schedule {$s['id']} skipped (internal error).");
    }
}
if ($blocked) {
    $parts = [];
    foreach ($blocked as $reason => $count) $parts[] = $reason . '=' . (int)$count;
    $line('skipped, not production-approved: ' . implode(', ', $parts));
}
$line('done.');
