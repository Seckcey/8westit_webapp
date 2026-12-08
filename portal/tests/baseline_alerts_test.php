<?php
/**
 * Phase 2.3 slice 2 — baseline-anomaly alerting decisions: portal unit tests. CLI only.
 * HERMETIC and DB-FREE.
 *
 *   php portal/tests/baseline_alerts_test.php
 *
 * lib/baseline_alerts.php is pure, so this proves: the config parse fails CLOSED to OFF on every
 * invalid shape; only 'anomalous' opens; only 'normal' resolves; 'elevated' holds (hysteresis);
 * 'insufficient'/'no_data' decide NOTHING (absence of signal is never recovery); the metrics
 * filter is respected; one-active-alert dedup; and the message is honest and bounded.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/baseline_alerts.php';
if (MP_BASELINE_RECENT_WINDOW_MIN !== 180) throw new RuntimeException('Expected a three-hour baseline sweep window');

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── A. Config parsing fails CLOSED to off. ─────────────────────────────────────────────────── */
t('A: absent => OFF', mp_baseline_alert_config([]) === null);
t('A: not an array => OFF', mp_baseline_alert_config(['baseline' => true]) === null);
t('A: unrelated alerts config alone => OFF', mp_baseline_alert_config(['enabled' => true, 'email_to' => ['a@b']]) === null);
t('A: invalid severity => OFF (never half-runs)', mp_baseline_alert_config(['baseline' => ['severity' => 'page-everyone']]) === null);
t('A: non-string severity => OFF', mp_baseline_alert_config(['baseline' => ['severity' => 3]]) === null);
t('A: empty metrics list => OFF', mp_baseline_alert_config(['baseline' => ['metrics' => []]]) === null);
t('A: unknown metric => OFF (no partial acceptance)', mp_baseline_alert_config(['baseline' => ['metrics' => ['cpu', 'disk_pct']]]) === null);
t('A: non-list metrics => OFF', mp_baseline_alert_config(['baseline' => ['metrics' => 'cpu']]) === null);

/* ── B. Valid config normalizes with narrow defaults. ───────────────────────────────────────── */
$c = mp_baseline_alert_config(['baseline' => []]);
t('B: empty block => defaults (warning, cpu+mem)', $c === ['severity' => 'warning', 'metrics' => ['cpu', 'mem']]);
$c2 = mp_baseline_alert_config(['baseline' => ['severity' => 'critical', 'metrics' => ['cpu']]]);
t('B: explicit severity + metric subset accepted', $c2 === ['severity' => 'critical', 'metrics' => ['cpu']]);
$c3 = mp_baseline_alert_config(['baseline' => ['metrics' => ['mem', 'mem', 'cpu']]]);
t('B: duplicate metrics dedup, order preserved', $c3['metrics'] === ['mem', 'cpu']);
t('B: info severity accepted', mp_baseline_alert_config(['baseline' => ['severity' => 'info']])['severity'] === 'info');

/* ── C. Decisions: open only on anomalous, resolve only on normal. ──────────────────────────── */
$mk = static fn (string $st, ?float $cur = 50.0) => [
    'status' => $st, 'current' => $cur, 'expected' => 30.0, 'band_lo' => 15.0, 'band_hi' => 45.0, 'sigma' => 3.5,
];
$cfg = mp_baseline_alert_config(['baseline' => []]);

$d = mp_baseline_alert_decisions([7 => ['status' => 'anomalous', 'metrics' => ['cpu' => $mk('anomalous', 88.0)]]], [], $cfg);
t('C: anomalous with no active alert => one open', count($d['open']) === 1 && $d['resolve'] === []);
t('C: open carries agent, metric, and evidence',
    $d['open'][0]['agent_id'] === 7 && $d['open'][0]['metric'] === 'cpu'
    && $d['open'][0]['current'] === 88.0 && $d['open'][0]['sigma'] === 3.5);

$d = mp_baseline_alert_decisions([7 => ['status' => 'anomalous', 'metrics' => ['cpu' => $mk('anomalous', 88.0)]]],
    [7 => ['baseline:cpu' => 41]], $cfg);
t('C: anomalous with an ACTIVE alert => nothing re-opens (dedup)', $d['open'] === [] && $d['resolve'] === []);

$d = mp_baseline_alert_decisions([7 => ['status' => 'normal', 'metrics' => ['cpu' => $mk('normal', 31.0)]]],
    [7 => ['baseline:cpu' => 41]], $cfg);
t('C: normal with an active alert => one resolve', $d['resolve'] === [['alert_id' => 41, 'agent_id' => 7, 'current' => 31.0]] && $d['open'] === []);

$d = mp_baseline_alert_decisions([7 => ['status' => 'normal', 'metrics' => ['cpu' => $mk('normal', 31.0)]]], [], $cfg);
t('C: normal with no active alert => nothing', $d['open'] === [] && $d['resolve'] === []);

/* ── D. Hysteresis + honest non-decisions. ──────────────────────────────────────────────────── */
$d = mp_baseline_alert_decisions([7 => ['status' => 'elevated', 'metrics' => ['cpu' => $mk('elevated', 55.0)]]],
    [7 => ['baseline:cpu' => 41]], $cfg);
t('D: elevated HOLDS an open alert (no resolve)', $d['open'] === [] && $d['resolve'] === []);
$d = mp_baseline_alert_decisions([7 => ['status' => 'elevated', 'metrics' => ['cpu' => $mk('elevated', 55.0)]]], [], $cfg);
t('D: elevated never opens', $d['open'] === []);
foreach (['insufficient', 'no_data'] as $st) {
    $d = mp_baseline_alert_decisions([7 => ['status' => $st, 'metrics' => ['cpu' => $mk($st, null)]]],
        [7 => ['baseline:cpu' => 41]], $cfg);
    t("D: $st resolves NOTHING (missing signal is not recovery)", $d['open'] === [] && $d['resolve'] === []);
}

/* ── E. Metrics filter + hostile shapes. ────────────────────────────────────────────────────── */
$cpuOnly = mp_baseline_alert_config(['baseline' => ['metrics' => ['cpu']]]);
$d = mp_baseline_alert_decisions([7 => ['status' => 'anomalous',
    'metrics' => ['cpu' => $mk('anomalous', 88.0), 'mem' => $mk('anomalous', 92.0)]]], [], $cpuOnly);
t('E: unwatched metric decides nothing', count($d['open']) === 1 && $d['open'][0]['metric'] === 'cpu');
$d = mp_baseline_alert_decisions([0 => ['status' => 'anomalous', 'metrics' => ['cpu' => $mk('anomalous')]],
    -3 => ['status' => 'anomalous', 'metrics' => ['cpu' => $mk('anomalous')]]], [], $cfg);
t('E: non-positive agent ids are ignored', $d['open'] === [] && $d['resolve'] === []);
$d = mp_baseline_alert_decisions([7 => ['status' => 'anomalous', 'metrics' => 'garbage'],
    8 => ['status' => 'anomalous']], [], $cfg);
t('E: malformed device rows are ignored', $d['open'] === [] && $d['resolve'] === []);
$d = mp_baseline_alert_decisions([7 => ['status' => 'anomalous',
    'metrics' => ['cpu' => ['status' => 'anomalous', 'current' => 'NaNish']]]], [], $cfg);
t('E: an anomalous row without a numeric current NEVER opens', $d['open'] === []);

/* ── F. Message honesty + bounds. ───────────────────────────────────────────────────────────── */
$m = mp_baseline_alert_message('cpu', 88.0, 30.0, 15.0, 45.0, 3.5);
t('F: message names the metric, value, expectation, band, and sigma',
    strpos($m, 'CPU 88%') === 0 && str_contains($m, 'learned baseline')
    && str_contains($m, '~30%') && str_contains($m, 'band 15–45%') && str_contains($m, '3.5σ'));
$m2 = mp_baseline_alert_message('mem', 12.5, null, null, null, null);
t('F: missing evidence is omitted, never invented', $m2 === "Memory 12.5% is anomalous vs this device's learned baseline");
t('F: bounded to 255 chars', strlen(mp_baseline_alert_message('cpu', 1e300, 1e300, 1e300, 1e300, 1e300)) <= 255);

echo "\n";
if ($FAIL > 0) { echo "PHASE 2.3.2 BASELINE-ALERT TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 2.3.2 BASELINE-ALERT TESTS PASSED: all $PASS checks passed.\n";
exit(0);
