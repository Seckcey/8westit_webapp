<?php
/**
 * Milepost — Phase 6 build 6.0a: script-signal alerts.
 *
 * A scheduled script signals a finding by printing a line beginning "MP-ALERT:" (the rest of the
 * line is the alert message); a completed run with no marker line means healthy. The dispatcher
 * records which (schedule, script, agent) each dispatched job serves (script_dispatch_links, written
 * in the same transaction as the job), and BOTH job-result endpoints call
 * script_signal_handle_completion() after the result write, defensively — it can never break the
 * result write, whatever happens here.
 *
 * Choreography mirrors the threshold engine exactly (lib/alerts.php):
 *   open    = alert_insert + alert_enqueue('open')    + svc_notify_alert_event('opened')
 *   resolve = alert_resolve + alert_enqueue('resolve') + svc_notify_alert_event('resolved')
 * alert_insert / alert_resolve are the ONLY alert writers (Phase 2.3.2 guard); this library contains
 * no direct alert INSERT. Emission to Safeharbor (Phase 8.1) stays DEFAULT OFF and fires only at
 * genuine lifecycle transitions — a message refresh on an already-open alert sends nothing.
 * An errored run is neither a finding nor an all-clear: alert state is left untouched.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
// Loaded conditionally so hermetic suites may pre-define stubs; when the real libraries are absent
// the handler below fails closed (function_exists checks) instead of fatalling.
if (!function_exists('alert_insert')) {
    $__mpAlerts = __DIR__ . '/alerts.php';
    if (is_file($__mpAlerts)) require_once $__mpAlerts;
}
if (!function_exists('svc_notify_alert_event')) {
    $__mpSvc = __DIR__ . '/svc_notify.php';
    if (is_file($__mpSvc)) require_once $__mpSvc;
}
unset($__mpAlerts, $__mpSvc);

/**
 * Pure evaluator: the FIRST line beginning MP-ALERT: yields its message (trimmed, bounded at 500
 * chars; an empty message falls back to a fixed literal). Leading whitespace is tolerated; every
 * other line is ignored. No marker line => null (healthy).
 */
function script_signal_eval(string $output): ?string
{
    if ($output === '') return null;
    foreach (preg_split('/\r\n|\r|\n/', $output) as $line) {
        $t = ltrim((string)$line);
        if (strncmp($t, 'MP-ALERT:', 9) === 0) {
            $msg = trim(substr($t, 9));
            if ($msg === '') $msg = 'scheduled script reported a finding';
            return mb_substr($msg, 0, 500);
        }
    }
    return null;
}

/**
 * Completion hook (called from api/jobs.php POST and api/svc/job_result.php after the result write).
 * Never throws; never evaluates an unattributed job; never resolves on an errored run; never
 * duplicates an already-open (or acked) signal alert — it refreshes its message instead, which is
 * NOT a genuine lifecycle transition, so nothing is emailed or emitted for a refresh.
 */
function script_signal_handle_completion(PDO $pdo, int $jobId, int $agentId, string $status, string $output): void
{
    try {
        if ($jobId <= 0 || $agentId <= 0) return;
        if (!function_exists('alert_insert') || !function_exists('alert_resolve')) return;   // fail closed pre-lib
        $q = $pdo->prepare('SELECT schedule_id, script_id FROM script_dispatch_links WHERE job_id=?');
        $q->execute([$jobId]);
        $link = $q->fetch();
        if (!is_array($link)) return;                                  // not a scheduled-script dispatch
        if ($status === 'error') return;                               // neither finding nor all-clear
        $schedId = (int)$link['schedule_id'];
        $inst    = 'schedule#' . $schedId;
        $now     = gmdate('Y-m-d H:i:s');
        $finding = script_signal_eval($output);
        $tenantId = tenant_require();
        mp_active_tenant_write($pdo, $tenantId, static function (PDO $pdo) use ($tenantId, $agentId, $inst, $link, $now, $finding): void {
            // Read the current occurrence under the same lock as ignore and archive. An absent
            // computer refuses the completion; an owned computer with no incident yields NULL.
            $o = $pdo->prepare("SELECT a.id FROM agents g LEFT JOIN alerts a ON a.agent_id=g.id
                AND a.rule_key='script_signal' AND a.instance=? AND a.status IN ('open','acked')
                WHERE g.id=? AND g.tenant_id=? AND g.is_archived=0 ORDER BY a.id DESC LIMIT 1"
                . ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'));
            $o->execute([$inst, $agentId, $tenantId]);
            $id = $o->fetchColumn();
            if ($id === false) return;
            $openId = (int)$id;
            // A failed dependency read is advisory; a tenancy refusal is authoritative.
            $dep = null;
            try { $dep = function_exists('alert_dependency_reason') ? alert_dependency_reason($pdo, $agentId) : null; }
            catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
            catch (Throwable $e) { $dep = null; }
            if ($finding !== null) {
                if ($openId > 0) {
                    $pdo->prepare("UPDATE alerts SET message=?, last_val=? WHERE id=? AND status IN ('open','acked')")
                        ->execute([mb_substr($finding, 0, 255), 1.0, $openId]);
                    return;
                }
                $metricKey = 'script#' . (int)$link['script_id'];
                if (function_exists('alert_ignore_blocks_open') && alert_ignore_blocks_open($pdo, $agentId, 'script_signal', $metricKey)) return;
                $id = alert_insert($pdo, $agentId, 'script_signal', $metricKey, $inst,
                                   'warning', 'gte', 1.0, 1.0, mb_substr($finding, 0, 255), $now);
                if ($id > 0) {
                    alert_enqueue($pdo, $id, 'open', [], $dep);
                    if (function_exists('svc_notify_alert_event')) svc_notify_alert_event($pdo, $id, 'opened');
                }
                return;
            }
            if ($openId > 0) {
                alert_resolve($pdo, $openId, 0.0, $now);
                alert_enqueue($pdo, $openId, 'resolve', [], $dep);
                if (function_exists('svc_notify_alert_event')) svc_notify_alert_event($pdo, $openId, 'resolved');
            }
        });
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        // The ONE exception to never-throws (svc_notify precedent): a tenancy refusal means the
        // caller is mis-scoped, and a swallowed refusal here would silently drop alert writes.
        throw $e;
    } catch (Throwable $e) {
        // A broken signal path must never take the job-result write down with it (svc_notify precedent).
        error_log('script_signal_handle_completion failed (job ' . $jobId . '): ' . $e->getMessage());
    }
}
