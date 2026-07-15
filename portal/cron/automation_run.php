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
 *   * * * * * /usr/local/bin/php /home/<acct>/public_html/8westit/cron/automation_run.php >/dev/null 2>&1
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit("Forbidden: this maintenance script is CLI-only.\n");
}

require_once __DIR__ . '/../lib/automation.php';
// Phase 4A.4 — version-bound approval library (defense-in-depth for autonomous dispatch). Loaded with an
// is_file() guard so any hermetic copy of this engine without the approval library does not fail at include
// time; when it is absent every enabled automation fails closed below.
$mpApprovalLib = __DIR__ . '/../lib/automation_approval.php';
if (is_file($mpApprovalLib)) require_once $mpApprovalLib;

$line = static function (string $s): void { fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . "Z] $s\n"); };
if (!automation_enabled()) { $line('automation disabled — nothing to do.'); exit(0); }

$pdo   = db();
$now   = gmdate('Y-m-d H:i:s');
$nowTs = strtotime($now . ' UTC');

$autos = $pdo->query('SELECT * FROM automations WHERE is_enabled=1')->fetchAll();
if (!$autos) { $line('no enabled automations.'); exit(0); }

// ALL currently-open alerts on NON-archived agents — NO age window. `status='open'` is naturally
// bounded (alerts resolve), and uq_autorun prevents re-firing on the same alert. A chronically-open
// alert (e.g. a disk that has been full for days — the prime self-heal case) MUST still be able to
// trigger, so it is intentionally not limited to recently-opened alerts. Archived devices are excluded
// so a decommissioned endpoint never has a self-heal job enqueued for it.
$alerts = $pdo->query(
    "SELECT a.id, a.agent_id, a.rule_key, a.severity
       FROM alerts a JOIN agents ag ON ag.id = a.agent_id
      WHERE a.status='open' AND ag.is_archived=0"
)->fetchAll();
$line('enabled automations: ' . count($autos) . ', open alerts: ' . count($alerts));

$blocked = [];   // safe aggregate: reason bucket => count (never names/bodies/fingerprints/SQL)

foreach ($autos as $a) {
    $aid = (int)$a['id'];

    // Phase 4A.4 — VERSION-BOUND APPROVAL reconfirmed INDEPENDENTLY, BEFORE this automation reserves any
    // (automation, alert) slot or creates any job. is_enabled is not trusted. A blocked automation is skipped
    // entirely (no slot reserved, no job, no run count), leaving its alerts free to fire once it is approved.
    // Fail closed when the approval library or approval storage is unavailable.
    if (!function_exists('automation_approval_can_enable')) { $blocked['storage_unavailable'] = ($blocked['storage_unavailable'] ?? 0) + 1; continue; }
    $ap = automation_approval_can_enable('automation', $aid);
    if (empty($ap['ok'])) { $b = (string)($ap['reason'] ?? 'approval_blocked'); $blocked[$b] = ($blocked[$b] ?? 0) + 1; continue; }

    $cap = (int)$a['max_per_day'];
    $today = 0;
    if ($cap > 0) {
        $c = $pdo->prepare('SELECT COUNT(*) FROM automation_runs WHERE automation_id=? AND created_at >= ?');
        $c->execute([$aid, gmdate('Y-m-d 00:00:00', $nowTs)]);
        $today = (int)$c->fetchColumn();
    }
    foreach ($alerts as $al) {
        if ($cap > 0 && $today >= $cap) break;
        if (!automation_matches($a, $al)) continue;

        $ex = $pdo->prepare('SELECT 1 FROM automation_runs WHERE automation_id=? AND alert_id=?');
        $ex->execute([$aid, (int)$al['id']]);
        if ($ex->fetchColumn()) continue;                      // already fired for this alert

        if ((int)$a['cooldown_min'] > 0) {
            $lr = $pdo->prepare('SELECT MAX(created_at) FROM automation_runs WHERE automation_id=? AND agent_id=?');
            $lr->execute([$aid, (int)$al['agent_id']]);
            $last = $lr->fetchColumn();
            if ($last && ($nowTs - strtotime($last . ' UTC')) < (int)$a['cooldown_min'] * 60) continue;
        }

        // RESERVE the (automation, alert) slot FIRST — uq_autorun blocks a concurrent/overlapping tick
        // here, BEFORE we enqueue any job, so two ticks can't orphan a duplicate self-heal run.
        try {
            $pdo->prepare('INSERT INTO automation_runs (automation_id, alert_id, agent_id) VALUES (?,?,?)')
                ->execute([$aid, (int)$al['id'], (int)$al['agent_id']]);
        } catch (Throwable $e) { continue; }   // uq_autorun: another tick already claimed this alert
        $runId = (int)$pdo->lastInsertId();
        $jobId = script_run_on_agent((int)$a['script_id'], (int)$al['agent_id'], null);
        if ($jobId > 0) $pdo->prepare('UPDATE automation_runs SET job_id=? WHERE id=?')->execute([$jobId, $runId]);
        $today++;
        $line("automation $aid fired on agent {$al['agent_id']} for alert {$al['id']} ({$al['rule_key']}) -> job $jobId");
    }
}
if ($blocked) {
    $parts = [];
    foreach ($blocked as $reason => $count) $parts[] = $reason . '=' . (int)$count;
    $line('skipped, not production-approved: ' . implode(', ', $parts));
}
$line('done.');
