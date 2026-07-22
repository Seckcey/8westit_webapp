<?php
/**
 * Phase 2.3 — dynamic baselines: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/baseline_test.php
 *
 * lib/baseline.php is pure, so this feeds fixture rollup rows through baseline_stats() and
 * baseline_assess() — proving the statistics, the hour-of-day awareness and fallback, the
 * std-deviation floor (flat series must not scream), the absolute-deviation floor (statistical
 * without practical significance is noise), the insufficient-history refusal, and the honest
 * no_data posture.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/baseline.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/** Build $n hourly rows for one agent+metric cycling hod 0..23 at a constant value (plus overrides). */
function rows(int $aid, string $key, int $n, float $v, array $hodOverride = []): array
{
    $out = [];
    for ($i = 0; $i < $n; $i++) {
        $hod = $i % 24;
        $out[] = ['agent_id' => $aid, 'metric_key' => $key, 'hod' => $hod, 'v' => $hodOverride[$hod] ?? $v];
    }
    return $out;
}

/* ── A. Statistics fold. ────────────────────────────────────────────────────────────────────── */
$st = baseline_stats([
    ['agent_id' => 1, 'metric_key' => 'cpu', 'hod' => 0, 'v' => 10.0],
    ['agent_id' => 1, 'metric_key' => 'cpu', 'hod' => 0, 'v' => 20.0],
    ['agent_id' => 1, 'metric_key' => 'cpu', 'hod' => 1, 'v' => 30.0],
    ['agent_id' => 0, 'metric_key' => 'cpu', 'hod' => 0, 'v' => 99.0],   // invalid agent: dropped
    ['agent_id' => 1, 'metric_key' => 'cpu', 'hod' => 24, 'v' => 99.0], // invalid hod: dropped
    ['agent_id' => 1, 'metric_key' => 'cpu', 'hod' => 2, 'v' => 'x'],   // non-numeric: dropped
]);
t('A: overall n/mean', $st[1]['cpu']['n'] === 3 && $st[1]['cpu']['mean'] === 20.0);
t('A: sample std (n-1)', abs($st[1]['cpu']['std'] - 10.0) < 0.01);
t('A: per-hod stats', $st[1]['cpu']['hod'][0]['n'] === 2 && $st[1]['cpu']['hod'][0]['mean'] === 15.0);
t('A: invalid rows dropped', !isset($st[0]) && !isset($st[1]['cpu']['hod'][24]));

/* ── B–D. Classification tiers on a flat 20% baseline (std floors to 3.0). ──────────────────── */
$flat = baseline_stats(rows(1, 'cpu', 96, 20.0));
t('B: enough history', $flat[1]['cpu']['n'] === 96);

$as = baseline_assess($flat, [1 => ['cpu' => 21.0]], 5);
t('B: near-baseline => normal', $as[1]['status'] === 'normal' && $as[1]['metrics']['cpu']['status'] === 'normal');

$as = baseline_assess($flat, [1 => ['cpu' => 29.0]], 5);
t('C: +9 pts (3σ with floored std, but abs<10) => still normal — the absolute floor holds', $as[1]['metrics']['cpu']['status'] === 'normal');

$as = baseline_assess($flat, [1 => ['cpu' => 31.0]], 5);
t('C: +11 pts (≥2σ and ≥10 abs) => elevated', $as[1]['metrics']['cpu']['status'] === 'elevated');

$as = baseline_assess($flat, [1 => ['cpu' => 36.0]], 5);
t('C: +16 pts (≥3σ and ≥15 abs) => anomalous', $as[1]['metrics']['cpu']['status'] === 'anomalous' && $as[1]['status'] === 'anomalous');
t('C: band is reported and clamped to 0..100', $as[1]['metrics']['cpu']['band_lo'] >= 0 && $as[1]['metrics']['cpu']['band_hi'] <= 100);

/* ── E. Hour-of-day awareness: a nightly spike is normal AT NIGHT, anomalous at noon. ───────── */
$hod2High = [];
for ($h = 0; $h < 24; $h++) $hod2High[$h] = ($h === 2) ? 90.0 : 20.0;
$diurnal = baseline_stats(rows(1, 'cpu', 24 * 5, 20.0, $hod2High));   // 5 samples per hod
$at2  = baseline_assess($diurnal, [1 => ['cpu' => 88.0]], 2);
$at12 = baseline_assess($diurnal, [1 => ['cpu' => 88.0]], 12);
t('E: 88% at 02:00 (backup hour, learned 90%) => normal', $at2[1]['metrics']['cpu']['status'] === 'normal');
t('E: the same 88% at 12:00 (learned 20%) => anomalous', $at12[1]['metrics']['cpu']['status'] === 'anomalous');

/* ── F. Hour-of-day fallback: a sparse hod bucket falls back to overall stats. ──────────────── */
$sparse = rows(1, 'cpu', 96, 20.0);
$sparse[] = ['agent_id' => 1, 'metric_key' => 'cpu', 'hod' => 7, 'v' => 20.0]; // hod 7 has few points either way
$sp = baseline_stats($sparse);
$hodN = $sp[1]['cpu']['hod'][7]['n'];
$asF = baseline_assess($sp, [1 => ['cpu' => 36.0]], 7);
t('F: sparse-hod fallback still classifies against overall stats', $hodN < 72 && $asF[1]['metrics']['cpu']['status'] === 'anomalous');

/* ── G. Insufficient history refuses to classify. ───────────────────────────────────────────── */
$short = baseline_stats(rows(1, 'cpu', 24, 20.0));   // 1 day only
$asG = baseline_assess($short, [1 => ['cpu' => 99.0]], 5);
t('G: <72 points => insufficient, even at 99%', $asG[1]['status'] === 'insufficient' && $asG[1]['metrics']['cpu']['status'] === 'insufficient');

/* ── H. No recent data is honest, and worst-wins device status. ─────────────────────────────── */
$two = baseline_stats(array_merge(rows(1, 'cpu', 96, 20.0), rows(1, 'mem', 96, 40.0)));
$asH = baseline_assess($two, [1 => ['cpu' => 36.0]], 5);   // mem has no recent sample
t('H: missing recent metric => no_data for it', $asH[1]['metrics']['mem']['status'] === 'no_data');
t('H: device status is the WORST metric (anomalous beats no_data)', $asH[1]['status'] === 'anomalous');
$asH2 = baseline_assess($two, [], 5);
t('H: no recent data at all => device no_data (never "healthy")', $asH2[1]['status'] === 'no_data');

echo "\n";
if ($FAIL > 0) { echo "PHASE 2.3 BASELINE TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 2.3 BASELINE TESTS PASSED: all $PASS checks passed.\n";
exit(0);
