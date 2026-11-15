<?php
/**
 * Phase 1.4 — time-series telemetry resolvers: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/telemetry_test.php
 *
 * lib/telemetry.php is pure (gmdate only, no bootstrap/DB), so this requires the REAL file and
 * exercises the retention windows, the inversion (sanity) guard, the prune cutoffs, and the
 * range → storage-source mapping (incl. the 30d/90d rollup routing) directly. It also loads the
 * real RT URL helpers without their bootstrap and checks browser stream URLs with synthetic config.
 * No temp tree, database, session, service request, or socket is needed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/telemetry.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── A. Retention windows: defaults, config override, per-tier floors ────────────────────── */
$def = telemetry_retention(null);
t('A: defaults are 14 / 90 / 730', $def === ['raw_days' => 14, 'hour_days' => 90, 'day_days' => 730]);
t('A: empty config == defaults', telemetry_retention([]) === $def);
$ovr = telemetry_retention(['raw_days' => 7, 'hour_days' => 30, 'day_days' => 365]);
t('A: config overrides all three', $ovr === ['raw_days' => 7, 'hour_days' => 30, 'day_days' => 365]);
$flo = telemetry_retention(['raw_days' => 1, 'hour_days' => 3, 'day_days' => 10]);
t('A: per-tier floors clamp (2 / 7 / 30)', $flo === ['raw_days' => 2, 'hour_days' => 7, 'day_days' => 30]);
t('A: string config values are int-cast', telemetry_retention(['raw_days' => '20'])['raw_days'] === 20);

/* ── B. Inversion (sanity) guard — pruning is only safe when tiers strictly widen ─────────── */
t('B: defaults are sane', telemetry_retention_is_sane($def) === true);
t('B: raw >= hour is refused', telemetry_retention_is_sane(['raw_days' => 90, 'hour_days' => 90, 'day_days' => 730]) === false);
t('B: hour >= day is refused', telemetry_retention_is_sane(['raw_days' => 14, 'hour_days' => 730, 'day_days' => 730]) === false);
t('B: fully inverted is refused', telemetry_retention_is_sane(['raw_days' => 730, 'hour_days' => 90, 'day_days' => 14]) === false);
t('B: a widening custom config is sane', telemetry_retention_is_sane(telemetry_retention(['raw_days' => 7, 'hour_days' => 30, 'day_days' => 365])) === true);

/* ── C. Prune cutoffs: exact UTC strings for a fixed now ─────────────────────────────────── */
$now = gmmktime(0, 0, 0, 6, 15, 2026);   // 2026-06-15 00:00:00 UTC (fixed, deterministic)
$cuts = telemetry_prune_cutoffs($now, null);
t('C: raw cutoff = now - 14d', $cuts['raw']  === gmdate('Y-m-d H:i:s', $now - 14 * 86400));
t('C: hour cutoff = now - 90d', $cuts['hour'] === gmdate('Y-m-d H:i:s', $now - 90 * 86400));
t('C: day cutoff = now - 730d', $cuts['day']  === gmdate('Y-m-d H:i:s', $now - 730 * 86400));
t('C: cutoffs widen (raw newest, day oldest)', $cuts['raw'] > $cuts['hour'] && $cuts['hour'] > $cuts['day']);
$cuts7 = telemetry_prune_cutoffs($now, ['raw_days' => 7, 'hour_days' => 30, 'day_days' => 365]);
t('C: config raw cutoff honored (now - 7d)', $cuts7['raw'] === gmdate('Y-m-d H:i:s', $now - 7 * 86400));
t('C: known exact value', $cuts['raw'] === '2026-06-01 00:00:00');

/* ── D. Range → storage source (the rollup tables finally get consumers) ─────────────────── */
t('D: 1h reads minute buckets', telemetry_source_for_range('1h') === ['source'=>'raw', 'window_secs'=>3600, 'bucket_secs'=>60]);
t('D: 6h reads raw',  telemetry_source_for_range('6h')  === ['source' => 'raw', 'window_secs' => 21600,  'bucket_secs' => 300]);
t('D: 24h reads raw', telemetry_source_for_range('24h') === ['source' => 'raw', 'window_secs' => 86400,  'bucket_secs' => 900]);
t('D: 7d reads raw',  telemetry_source_for_range('7d')  === ['source' => 'raw', 'window_secs' => 604800, 'bucket_secs' => 7200]);
$r30 = telemetry_source_for_range('30d');
t('D: 30d reads the HOURLY rollup', $r30['source'] === 'rollup' && $r30['rollup_bucket'] === 'hour' && $r30['window_secs'] === 2592000);
$r90 = telemetry_source_for_range('90d');
t('D: 90d reads the DAILY rollup', $r90['source'] === 'rollup' && $r90['rollup_bucket'] === 'day' && $r90['window_secs'] === 7776000);
t('D: an unknown range returns null (caller falls back)', telemetry_source_for_range('all') === null);
t('D: empty range returns null', telemetry_source_for_range('') === null);

/* ── E. Range list ⇄ resolver lockstep + every raw range fits inside raw retention ───────── */
$ranges = telemetry_ranges();
t('E: ranges include the one-hour detail view then existing longer ranges', $ranges === ['1h', '6h', '24h', '7d', '30d', '90d']);
$allResolve = true; $rawFits = true;
foreach ($ranges as $rg) {
    $s = telemetry_source_for_range($rg);
    if ($s === null) { $allResolve = false; continue; }
    // Every RAW range's window must fit inside the default raw retention (14 days) so it never
    // asks for samples the cron has already pruned.
    if ($s['source'] === 'raw' && $s['window_secs'] > $def['raw_days'] * 86400) $rawFits = false;
}
t('E: every advertised range resolves to a source', $allResolve);
t('E: every RAW range fits inside raw retention (no query for pruned samples)', $rawFits);

/* ── F. Browser WSS URL: exercise the real PHP helper, including its regex compilation ──── */
$rtSource = file_get_contents(dirname(__DIR__) . '/lib/realtime.php');
$rtBootstrap = "require_once __DIR__ . '/bootstrap.php';";
if (!is_string($rtSource) || substr_count($rtSource, $rtBootstrap) !== 1) {
    throw new RuntimeException('Cannot isolate RT URL helpers from bootstrap');
}
function cfg(string $key, $default = null)
{
    global $RT_TEST_CONFIG;
    return $RT_TEST_CONFIG[$key] ?? $default;
}
// realtime.php also loads its pure wake-up rule; inside eval() __DIR__ is this folder, so load the
// real file here and drop that one require line too.
$rtWakeup = "require_once __DIR__ . '/rt_wakeup.php';   // which agents take realtime wake-ups (pure)";
if (substr_count($rtSource, $rtWakeup) !== 1) throw new RuntimeException('Cannot isolate RT URL helpers from the wake-up rule');
require_once dirname(__DIR__) . '/lib/rt_wakeup.php';
eval(substr(str_replace([$rtBootstrap, $rtWakeup], '', $rtSource), 5)); // Strip the PHP opening tag only.
set_error_handler(static function (int $severity, string $message): void {
    throw new RuntimeException($message); // A malformed regex must fail the fixture, not look like fallback.
});
try {
    foreach (['wss://rt.8westit.com/agent', 'wss://example.test:8443/socket', 'wss://example.test/'] as $url) {
        $RT_TEST_CONFIG = ['realtime' => ['enabled' => true, 'agent_ws_url' => $url]];
        t('F: configured WSS route advertises a browser stream: ' . $url,
            rt_metrics_ws_url() === $url . '?view=metrics');
    }
    foreach (['', 'ws://example.test/agent', 'https://example.test/agent',
              'wss://user:pass@example.test/agent', 'wss://example.test/agent?token=private',
              'wss://example.test/agent#fragment'] as $url) {
        $RT_TEST_CONFIG = ['realtime' => ['enabled' => true, 'agent_ws_url' => $url]];
        t('F: unsupported or credential-bearing URL is not advertised: ' . json_encode($url),
            rt_metrics_ws_url() === '');
    }
    $RT_TEST_CONFIG = ['realtime' => ['enabled' => false, 'agent_ws_url' => 'wss://example.test/agent']];
    t('F: disabled RT does not advertise a stream', rt_metrics_ws_url() === '');
    $RT_TEST_CONFIG = [];
    t('F: missing RT config does not advertise a stream', rt_metrics_ws_url() === '');
} catch (Throwable $e) {
    t('F: browser stream URL helper runs without PHP warnings', false);
} finally {
    restore_error_handler();
}

echo "\n";
if ($FAIL > 0) { echo "PHASE 1.4 TELEMETRY TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 1.4 TELEMETRY TESTS PASSED: all $PASS checks passed.\n";
exit(0);
