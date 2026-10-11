<?php
/**
 * Phase 1.4 — time-series telemetry: pure, reusable resolvers (no DB, no I/O; testable hermetically).
 *
 * The retention window math and the chart-range → storage-source mapping live here as pure
 * functions so they can be unit-tested and shared. The rollup cron (cron/metrics_rollup.php) and
 * the history endpoint (public/metrics_history.php) both route through them — one definition of
 * "how long we keep each tier" and "which table a range reads from", instead of two inlined copies.
 *
 * SEMANTICS (reconciled with the existing cron/endpoint behavior — unchanged in 1.4):
 *   retention   raw < hour < day, in days, with defaults 14 / 90 / 730 and per-tier floors
 *               (2 / 7 / 30). Pruning is only safe when the tiers strictly widen; the cron
 *               refuses to run otherwise (telemetry_retention_is_sane()).
 *   ranges      6h / 24h / 7d read RAW samples (downsampled on the fly); 30d / 90d read the
 *               pre-aggregated ROLLUP tables (hourly / daily avg) — the first consumers of those
 *               previously write-only tables. Every short range fits inside raw retention; the
 *               long ranges are exactly why the rollups exist.
 */
declare(strict_types=1);

/** Retention windows (days) from the optional 'telemetry' config block, with defaults + floors. Pure. */
function telemetry_retention(?array $cfg = null): array
{
    $t = is_array($cfg) ? $cfg : [];
    return [
        'raw_days'  => max(2,  (int)($t['raw_days']  ?? 14)),
        'hour_days' => max(7,  (int)($t['hour_days'] ?? 90)),
        'day_days'  => max(30, (int)($t['day_days']  ?? 730)),
    ];
}

/**
 * True only when the tiers strictly widen (raw < hour < day). Pruning deletes each tier
 * independently, so an inverted config would delete an aggregate before the tier feeding it —
 * silent, permanent loss of trend data. The cron refuses to run when this is false.
 */
function telemetry_retention_is_sane(array $r): bool
{
    return isset($r['raw_days'], $r['hour_days'], $r['day_days'])
        && $r['raw_days'] < $r['hour_days']
        && $r['hour_days'] < $r['day_days'];
}

/**
 * The three prune cutoffs as UTC 'Y-m-d H:i:s' strings for a given now (unix seconds). Anything
 * strictly older than a cutoff in its tier is prunable. Pure (gmdate only).
 */
function telemetry_prune_cutoffs(int $nowTs, ?array $cfg = null): array
{
    $r = telemetry_retention($cfg);
    return [
        'raw'  => gmdate('Y-m-d H:i:s', $nowTs - $r['raw_days']  * 86400),
        'hour' => gmdate('Y-m-d H:i:s', $nowTs - $r['hour_days'] * 86400),
        'day'  => gmdate('Y-m-d H:i:s', $nowTs - $r['day_days']  * 86400),
    ];
}

/** The ordered chart ranges the UI offers (short → long). */
function telemetry_ranges(): array
{
    return ['1h', '6h', '24h', '7d', '30d', '90d'];
}

/**
 * Where a chart range reads from. Returns:
 *   ['source'=>'raw',    'window_secs'=>int, 'bucket_secs'=>int]                        (6h/24h/7d)
 *   ['source'=>'rollup', 'window_secs'=>int, 'bucket_secs'=>int, 'rollup_bucket'=>str] (30d/90d)
 * or null for an unknown range (caller falls back to the default). Pure.
 */
function telemetry_source_for_range(string $range): ?array
{
    switch ($range) {
        case '1h':  return ['source' => 'raw',    'window_secs' => 3600,       'bucket_secs' => 60];
        case '6h':  return ['source' => 'raw',    'window_secs' => 6 * 3600,   'bucket_secs' => 300];
        case '24h': return ['source' => 'raw',    'window_secs' => 24 * 3600,  'bucket_secs' => 900];
        case '7d':  return ['source' => 'raw',    'window_secs' => 7 * 86400,  'bucket_secs' => 7200];
        case '30d': return ['source' => 'rollup', 'window_secs' => 30 * 86400, 'bucket_secs' => 3600,  'rollup_bucket' => 'hour'];
        case '90d': return ['source' => 'rollup', 'window_secs' => 90 * 86400, 'bucket_secs' => 86400, 'rollup_bucket' => 'day'];
        default:    return null;
    }
}
