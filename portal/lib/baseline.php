<?php
/**
 * Milepost — Phase 2.3 slice: dynamic baselines + anomaly assessment (READ-ONLY, PURE).
 *
 * Computes a per-device, per-metric DYNAMIC baseline from the hourly telemetry rollups (mean and
 * standard deviation, overall and per hour-of-day, so a nightly-backup CPU spike at 02:00 is
 * "normal at 02:00" instead of an anomaly), then assesses recent behaviour against it.
 *
 * PURE on purpose — no db(), no cfg(), no bootstrap — every statistic and classification is proven
 * by the hermetic suite. This lib DETECTS AND REPORTS ONLY: it raises no alert, writes nothing,
 * suppresses nothing, and triggers nothing. Wiring baselines into alerting is a separate,
 * approval-gated future slice (it changes what pages operators get paged for).
 *
 * Honesty rules baked in:
 *   - a metric with fewer than MIN_POINTS hourly buckets is 'insufficient' — never classified;
 *   - a device with no recent samples is 'no_data' — indistinguishable from "telemetry off /
 *     reader unavailable", and never presented as healthy;
 *   - the standard deviation is floored (STD_FLOOR) so a flat-lined series cannot turn ordinary
 *     jitter into a 10-sigma "anomaly";
 *   - a deviation must also clear an ABSOLUTE floor (percentage points) before it can be called
 *     elevated/anomalous — statistical significance without practical significance is noise.
 */
declare(strict_types=1);

const MP_BASELINE_MIN_POINTS   = 72;   // ≥ 3 days of hourly buckets before we claim a baseline
const MP_BASELINE_MIN_HOD      = 4;    // per hour-of-day bucket: fall back to overall stats below this
const MP_BASELINE_STD_FLOOR    = 3.0;  // percentage points; flat series must not scream
const MP_BASELINE_ELEV_SIGMA   = 2.0;
const MP_BASELINE_ANOM_SIGMA   = 3.0;
const MP_BASELINE_ELEV_ABS     = 10.0; // must ALSO deviate by ≥ this many percentage points
const MP_BASELINE_ANOM_ABS     = 15.0;

/**
 * Fold hourly-rollup rows into per-(agent,metric) baseline statistics.
 *
 * @param array $rows each: ['agent_id'=>int, 'metric_key'=>string, 'hod'=>0..23, 'v'=>float]
 * @return array agent_id => metric_key => ['n', 'mean', 'std', 'hod' => [hod => ['n','mean','std']]]
 */
function baseline_stats(array $rows): array
{
    $acc = [];
    foreach ($rows as $r) {
        $aid = (int)($r['agent_id'] ?? 0);
        $key = (string)($r['metric_key'] ?? '');
        $hod = (int)($r['hod'] ?? -1);
        if ($aid <= 0 || $key === '' || $hod < 0 || $hod > 23 || !isset($r['v']) || !is_numeric($r['v'])) continue;
        $v = (float)$r['v'];
        $acc[$aid][$key]['all'][] = $v;
        $acc[$aid][$key]['hod'][$hod][] = $v;
    }

    $stats = static function (array $vals): array {
        $n = count($vals);
        $mean = array_sum($vals) / $n;
        $var = 0.0;
        foreach ($vals as $v) { $var += ($v - $mean) * ($v - $mean); }
        $std = $n > 1 ? sqrt($var / ($n - 1)) : 0.0;
        return ['n' => $n, 'mean' => round($mean, 2), 'std' => round($std, 2)];
    };

    $out = [];
    foreach ($acc as $aid => $metrics) {
        foreach ($metrics as $key => $data) {
            $s = $stats($data['all']);
            $s['hod'] = [];
            foreach ($data['hod'] as $hod => $vals) $s['hod'][$hod] = $stats($vals);
            $out[$aid][$key] = $s;
        }
    }
    return $out;
}

/**
 * Assess recent behaviour against the baseline.
 *
 * @param array $stats  baseline_stats() output
 * @param array $recent agent_id => metric_key => recent average (e.g. last 3 h of samples)
 * @param int   $hod    the current UTC hour-of-day (0..23) — picks the diurnal expectation
 * @return array agent_id => ['status' => anomalous|elevated|normal|insufficient|no_data,
 *                            'metrics' => metric_key => ['status','current','expected','band_lo','band_hi','sigma']]
 *               Devices present in $stats but absent from $recent report status 'no_data'.
 */
function baseline_assess(array $stats, array $recent, int $hod): array
{
    $rank = ['anomalous' => 0, 'elevated' => 1, 'normal' => 2, 'insufficient' => 3, 'no_data' => 4];
    $out = [];

    foreach ($stats as $aid => $metrics) {
        $aid = (int)$aid;
        $worst = 'no_data';
        $per = [];
        foreach ($metrics as $key => $s) {
            if (($s['n'] ?? 0) < MP_BASELINE_MIN_POINTS) {
                $per[$key] = ['status' => 'insufficient', 'current' => null, 'expected' => null,
                              'band_lo' => null, 'band_hi' => null, 'sigma' => null];
                if ($rank['insufficient'] < $rank[$worst]) $worst = 'insufficient';
                continue;
            }
            // Diurnal expectation when that hour has enough history; overall otherwise.
            $h = $s['hod'][$hod] ?? null;
            $exp = ($h !== null && $h['n'] >= MP_BASELINE_MIN_HOD) ? $h : $s;
            $std = max(MP_BASELINE_STD_FLOOR, (float)$exp['std']);
            $mean = (float)$exp['mean'];

            if (!isset($recent[$aid][$key])) {
                $per[$key] = ['status' => 'no_data', 'current' => null, 'expected' => $mean,
                              'band_lo' => round(max(0, $mean - MP_BASELINE_ANOM_SIGMA * $std), 1),
                              'band_hi' => round(min(100, $mean + MP_BASELINE_ANOM_SIGMA * $std), 1),
                              'sigma' => null];
                if ($rank['no_data'] < $rank[$worst]) $worst = 'no_data';
                continue;
            }
            $cur = (float)$recent[$aid][$key];
            $dev = abs($cur - $mean);
            $sig = $dev / $std;
            if ($sig >= MP_BASELINE_ANOM_SIGMA && $dev >= MP_BASELINE_ANOM_ABS)      $st = 'anomalous';
            elseif ($sig >= MP_BASELINE_ELEV_SIGMA && $dev >= MP_BASELINE_ELEV_ABS)  $st = 'elevated';
            else                                                                     $st = 'normal';

            $per[$key] = [
                'status'   => $st,
                'current'  => round($cur, 1),
                'expected' => round($mean, 1),
                'band_lo'  => round(max(0, $mean - MP_BASELINE_ANOM_SIGMA * $std), 1),
                'band_hi'  => round(min(100, $mean + MP_BASELINE_ANOM_SIGMA * $std), 1),
                'sigma'    => round($sig, 1),
            ];
            if ($rank[$st] < $rank[$worst]) $worst = $st;
        }
        $out[$aid] = ['status' => $worst, 'metrics' => $per];
    }
    return $out;
}
