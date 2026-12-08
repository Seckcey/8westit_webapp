<?php
/**
 * Milepost — Smarter Alerts: custom metrics from successful scheduled scripts.
 *
 * A scheduled script may print one or more complete lines shaped like:
 *
 *   MP-METRIC: custom_backup_age_hours=2
 *
 * Only attributed scheduled jobs with status `done` are accepted. Keys live in the reserved
 * `custom_` namespace, values are finite and bounded, and one run may contribute at most sixteen
 * unique keys. Samples reuse agent_metric_samples and the existing threshold-alert engine; there is
 * no parallel state machine and no new database table.
 *
 * The completion hook runs after the durable job-result write and is best-effort. A broken metric
 * line or storage/evaluation failure can never turn a real job result into an HTTP error.
 */
declare(strict_types=1);

// Entry points have already loaded bootstrap. Alerts is conditional so the hermetic suite can
// define alert stubs before this file is loaded and remain config/DB-free.
if (!function_exists('alerts_evaluate')) {
    $__mpAlerts = __DIR__ . '/alerts.php';
    if (is_file($__mpAlerts)) require_once $__mpAlerts;
}
unset($__mpAlerts);

const MP_SCRIPT_METRIC_MAX_SAMPLES = 16;
const MP_SCRIPT_METRIC_ABS_MAX = 1000000000000.0;
const MP_SCRIPT_METRIC_INSTANCES = ['custom_print_jobs_stuck' => 'Spooler', 'custom_restart_overdue_days' => 'Windows', 'custom_component_cleanup_due' => 'C:', 'custom_compact_os_due' => 'C:'];
const MP_SCRIPT_METRIC_CHECKS = ['custom_print_jobs_stuck' => 'diag_print_jobs_stuck', 'custom_restart_overdue_days' => 'diag_restart_overdue', 'custom_component_cleanup_due' => 'diag_system_drive_cleanup_due', 'custom_compact_os_due' => 'diag_compact_os_due'];

/**
 * Pure evaluator. Returns a list of [metric_key, instance, value] samples.
 *
 * The whole trimmed line must match. Duplicate keys are deterministic (last valid value wins),
 * malformed/out-of-range lines are ignored, and new keys beyond the sixteen-key ceiling are
 * ignored. Only the server can assign an instance to a scheduled-script metric.
 */
function script_metric_eval(string $output): array
{
    if ($output === '') return [];
    $values = [];
    foreach (preg_split('/\r\n|\r|\n/', $output) as $line) {
        $line = trim((string)$line);
        if (!preg_match(
            '/^MP-METRIC:\s*(custom_[a-z0-9][a-z0-9_]{0,32})\s*=\s*(-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)$/',
            $line,
            $m
        )) continue;
        $key = (string)$m[1];
        $value = (float)$m[2];
        if (!is_finite($value) || abs($value) > MP_SCRIPT_METRIC_ABS_MAX) continue;
        if ($key === 'custom_print_jobs_stuck' && ($value < 0 || $value > 9999 || $value !== floor($value))) continue;
        if ($key === 'custom_restart_overdue_days' && !preg_match('/\A(?:0|[1-9][0-9]{0,3})\z/', $m[2])) continue;
        if ($key === 'custom_compact_os_due' && !in_array($m[2], ['0','1','2'], true)) continue;
        if ($key === 'custom_component_cleanup_due' && !in_array($m[2], ['0','1'], true)) continue;
        if (!array_key_exists($key, $values) && count($values) >= MP_SCRIPT_METRIC_MAX_SAMPLES) continue;
        $values[$key] = $value;
    }

    $samples = [];
    foreach ($values as $key => $value) $samples[] = [$key, MP_SCRIPT_METRIC_INSTANCES[$key] ?? '', $value];
    return $samples;
}

/**
 * Store and evaluate custom samples from one completed scheduled job. Never throws ordinary
 * failures; tenancy refusals remain loud so a caller cannot mistake a mis-scoped write for success.
 */
function script_metric_handle_completion(PDO $pdo, int $jobId, int $agentId, string $status, string $output): void
{
    try {
        if ($jobId <= 0 || $agentId <= 0 || $status !== 'done') return;
        $samples = script_metric_eval($output);
        if (!$samples) return;

        // Both job id and agent id must match the dispatch attribution. An ordinary ad-hoc/tool job
        // cannot inject monitoring history merely by printing the marker.
        if (in_array('custom_compact_os_due',array_column($samples,0),true)) {
            $q=tenant_prepare($pdo,'SELECT l.schedule_id,l.script_id FROM script_dispatch_links l
                JOIN agents ag ON ag.id=l.agent_id
                JOIN script_schedules ss ON ss.id=l.schedule_id AND ss.tenant_id=ag.tenant_id
                JOIN scripts sc ON sc.id=l.script_id AND sc.tenant_id=ag.tenant_id
                WHERE ag.tenant_id=? AND ag.id=? AND l.job_id=?');
            $q->execute([tenant_require(),$agentId,$jobId]);
        } else {
            $q = $pdo->prepare('SELECT schedule_id, script_id FROM script_dispatch_links WHERE job_id=? AND agent_id=?');
            $q->execute([$jobId, $agentId]);
        }
        if (!is_array($q->fetch())) return;

        $sampledAt = gmdate('Y-m-d H:i:s');
        // This key can trigger an irreversible repair. Credit only a completion of the reviewed
        // check body saved in the job at dispatch. Other custom lines keep their original contract.
        if (array_intersect(array_keys(MP_SCRIPT_METRIC_CHECKS), array_column($samples, 0))) {
            require_once __DIR__.'/script_catalog.php';
            $q = $pdo->prepare("SELECT j.payload,j.exit_code,j.finished_at FROM jobs j JOIN agents ag ON ag.id=j.agent_id
                WHERE ag.tenant_id=? AND j.id=? AND j.agent_id=? AND j.job_type='powershell' AND j.status='done'");
            $q->execute([tenant_require(),$jobId,$agentId]);
            $job = $q->fetch(PDO::FETCH_ASSOC);
            $body = $job['payload'] ?? null;
            $succeeded = (string)($job['exit_code'] ?? '') === '0';
            $checks = array_column(mp_builtin_script_catalog(), 'body', 'key');
            $samples = array_values(array_filter($samples, static function (array $sample) use ($checks, $body, $succeeded): bool {
                if (!$succeeded && in_array($sample[0], ['custom_restart_overdue_days','custom_component_cleanup_due','custom_compact_os_due'], true)) return false;
                $check = MP_SCRIPT_METRIC_CHECKS[$sample[0]] ?? null;
                return $check === null || (is_string($body) && hash_equals($checks[$check], $body));
            }));
            if (!$samples) return;
            if (in_array('custom_compact_os_due',array_column($samples,0),true)) {
                // A duplicate completion reuses the same observation. Recovery joins it to this completed job.
                if (!mp_catalog_compact_check_pinned($body) || empty($job['finished_at']) || $job['finished_at'] > $sampledAt) return;
                $sampledAt=$job['finished_at'];
            }
        }

        $ph = implode(',', array_fill(0, count($samples), '(?,?,?,?,?)'));
        $ins = $pdo->prepare(
            'INSERT INTO agent_metric_samples (agent_id, metric_key, instance, value, sampled_at) VALUES ' . $ph .
            ' ON DUPLICATE KEY UPDATE value=VALUES(value)'
        );
        $args = [];
        foreach ($samples as [$key, $instance, $value]) {
            $args[] = $agentId;
            $args[] = $key;
            $args[] = $instance;
            $args[] = $value;
            $args[] = $sampledAt;
        }
        $ins->execute($args);

        // Reuse the existing sustained-duration, hysteresis, dedupe, notification, and tenant-aware
        // policy path. Storage remains useful even while the master alert gate is off.
        if (function_exists('alerts_enabled') && function_exists('alerts_evaluate') && alerts_enabled()) {
            alerts_evaluate($pdo, $agentId, $samples, $sampledAt);
        }
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('script_metric_handle_completion failed (job ' . $jobId . '): ' . $e->getMessage());
    }
}
