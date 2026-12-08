<?php
/**
 * Milepost — Phase 2.3 slice 2: baseline-anomaly ALERTING decisions (PURE, DEFAULT OFF).
 *
 * The approval-gated activation slice the baseline work reserved: turns the read-only anomaly
 * assessment (lib/baseline.php) into standard alerts — but only when `alerts.baseline` is
 * configured. ABSENT = OFF = byte-identical behaviour; this lib then decides nothing and the
 * dispatch cron never reads a rollup row for it.
 *
 * PURE on purpose — no db(), no cfg(), no bootstrap. The DB glue lives in cron/alerts_dispatch.php
 * (section 1c), which folds baseline_assess() output plus the currently-active baseline alerts
 * through mp_baseline_alert_decisions() and applies the result via the EXISTING engine primitives
 * (alert_insert / alert_enqueue / alert_resolve) and the existing outbox. No new schema, channel,
 * or sender.
 *
 * Decision honesty (mirrors the baseline lib's floors):
 *   - only status 'anomalous' opens (3σ AND ≥15pp off the device's own learned band, per
 *     lib/baseline.php) — 'elevated' opens nothing;
 *   - only status 'normal' resolves an open baseline alert — 'elevated' holds it open
 *     (hysteresis for free), and 'insufficient'/'no_data' resolve NOTHING: a missing signal is
 *     never presented as recovery;
 *   - one active alert per (agent, baseline:<metric>) — an anomaly that persists across sweeps
 *     re-opens nothing.
 */
declare(strict_types=1);

require_once __DIR__.'/alert_rule_keys.php';

/** The metrics baseline alerting may watch — must stay a subset of what baselines.php profiles. */
const MP_BASELINE_ALERT_METRICS = ['cpu', 'mem'];
const MP_BASELINE_RECENT_WINDOW_MIN = 180;

function mp_baseline_alert_metric(string $rule): ?string
{
    foreach (MP_BASELINE_ALERT_METRICS as $metric) {
        if ($rule===MP_BASELINE_ALERT_PREFIX.$metric) return $metric;
    }
    return null;
}

/**
 * Parse `alerts.baseline` fail-closed. Returns null (OFF) unless the shape is fully valid:
 *   'baseline' => ['severity' => 'warning'|'critical'|'info', 'metrics' => ['cpu','mem']]
 * Both fields optional (defaults: warning, both metrics); any INVALID value fails the whole
 * config closed to OFF — a half-understood alerting config must never half-run.
 */
function mp_baseline_alert_config(array $alertsCfg): ?array
{
    if (!isset($alertsCfg['baseline']) || !is_array($alertsCfg['baseline'])) return null;
    $b = $alertsCfg['baseline'];

    $sev = $b['severity'] ?? 'warning';
    if (!is_string($sev) || !in_array($sev, ['info', 'warning', 'critical'], true)) return null;

    $metrics = $b['metrics'] ?? MP_BASELINE_ALERT_METRICS;
    if (!is_array($metrics) || $metrics === []) return null;
    $clean = [];
    foreach ($metrics as $m) {
        if (!is_string($m) || !in_array($m, MP_BASELINE_ALERT_METRICS, true)) return null;
        $clean[$m] = true;
    }
    return ['severity' => $sev, 'metrics' => array_keys($clean)];
}

/**
 * Decide opens/resolves from one assessment pass.
 *
 * @param array $assess  baseline_assess() output: agent_id => ['status', 'metrics' => mk => [...]]
 * @param array $active  currently-active baseline alerts: agent_id => rule_key => alert_id
 *                       (rule_key 'baseline:<metric>', status open|acked)
 * @param array $cfg     mp_baseline_alert_config() output (non-null)
 * @return array ['open'    => list of ['agent_id','metric','current','expected','band_lo','band_hi','sigma'],
 *                'resolve' => list of ['alert_id','agent_id','current']]
 */
function mp_baseline_alert_decisions(array $assess, array $active, array $cfg): array
{
    $open = []; $resolve = [];
    $watch = array_flip($cfg['metrics']);

    foreach ($assess as $aid => $device) {
        $aid = (int)$aid;
        if ($aid <= 0 || !is_array($device['metrics'] ?? null)) continue;
        foreach ($device['metrics'] as $mk => $m) {
            if (!isset($watch[$mk]) || !is_array($m)) continue;
            $ruleKey  = MP_BASELINE_ALERT_PREFIX . $mk;
            $activeId = $active[$aid][$ruleKey] ?? null;
            $status   = (string)($m['status'] ?? '');

            if ($status === 'anomalous' && $activeId === null && is_numeric($m['current'] ?? null)) {
                $open[] = [
                    'agent_id' => $aid,
                    'metric'   => (string)$mk,
                    'current'  => (float)$m['current'],
                    'expected' => is_numeric($m['expected'] ?? null) ? (float)$m['expected'] : null,
                    'band_lo'  => is_numeric($m['band_lo'] ?? null) ? (float)$m['band_lo'] : null,
                    'band_hi'  => is_numeric($m['band_hi'] ?? null) ? (float)$m['band_hi'] : null,
                    'sigma'    => is_numeric($m['sigma'] ?? null) ? (float)$m['sigma'] : null,
                ];
            } elseif ($status === 'normal' && $activeId !== null) {
                $resolve[] = [
                    'alert_id' => (int)$activeId,
                    'agent_id' => $aid,
                    'current'  => is_numeric($m['current'] ?? null) ? (float)$m['current'] : null,
                ];
            }
            // 'elevated' holds an open alert open (hysteresis) and never opens one;
            // 'insufficient' / 'no_data' decide nothing — absence of signal is not recovery.
        }
    }
    return ['open' => $open, 'resolve' => $resolve];
}

/**
 * Human message for a baseline alert (≤255 chars; alert_insert truncates defensively too).
 * States the device's OWN expectation so the operator sees why this value is anomalous HERE.
 */
function mp_baseline_alert_message(string $mk, float $current, ?float $expected,
                                   ?float $bandLo, ?float $bandHi, ?float $sigma): string
{
    $label = ['cpu' => 'CPU', 'mem' => 'Memory'][$mk] ?? $mk;
    $msg = $label . ' ' . rtrim(rtrim(number_format($current, 1, '.', ''), '0'), '.')
         . '% is anomalous vs this device\'s learned baseline';
    if ($expected !== null) {
        $msg .= ' (expected ~' . rtrim(rtrim(number_format($expected, 1, '.', ''), '0'), '.') . '%';
        if ($bandLo !== null && $bandHi !== null) {
            $msg .= ', band ' . rtrim(rtrim(number_format($bandLo, 1, '.', ''), '0'), '.')
                  . '–' . rtrim(rtrim(number_format($bandHi, 1, '.', ''), '0'), '.') . '%';
        }
        if ($sigma !== null) $msg .= ', ' . rtrim(rtrim(number_format($sigma, 1, '.', ''), '0'), '.') . 'σ';
        $msg .= ')';
    }
    return mb_substr($msg, 0, 255);
}
