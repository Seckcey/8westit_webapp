<?php
/** JSON: FLEET-average time-series for the NOC dashboard (session-authed; read-only).
 *
 * Same response shape as metrics_history.php — {ok, range, from, bucket_secs, pct[], latest[]} —
 * so app.js draws it with the exact same dependency-free SVG chart (the card sets
 * data-metric-history-src to point here). Series are the fleet-wide averages of CPU and Memory
 * per time bucket, plus the busiest single device's CPU average per bucket (avg-of-averages for
 * the fleet line; MAX of per-device bucket averages for the "busiest" line — an honest spread
 * indicator, not a percentile engine).
 *
 * Short ranges aggregate RAW samples; long ranges (30d/90d) read the hourly/daily ROLLUP tables —
 * the same shared pure resolver (telemetry_source_for_range) decides, exactly like the per-device
 * endpoint. No per-device fan-out: one GROUP BY query per family.
 *
 * Tenant-bounded (T-7, pre-flight finding #8 class): "the fleet" is the ACTING TENANT's fleet.
 * A fleet average folding in another tenant's devices is a real disclosure even though no row is
 * rendered. The metric tables inherit their tenant through the device, so the predicate rides the
 * `agents` join (`agents` carries its own tenant_id — ruling R3 — but sits outside the closed
 * world, hence the explicit predicate on a raw prepare, same shape as index.php's read).
 *
 * GET  noc_data.php?range=<6h|24h|7d|30d|90d>
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/telemetry.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
enforce_https();
if (!current_user()) json_err('Unauthorized', 401);

$range = (string)($_GET['range'] ?? '24h');
$src = telemetry_source_for_range($range);
if ($src === null) { $range = '24h'; $src = telemetry_source_for_range('24h'); }
$bucketSecs = $src['bucket_secs'];

$fromTs  = time() - $src['window_secs'];
$fromUtc = gmdate('Y-m-d H:i:s', $fromTs);

// Fleet average + busiest-device value per bucket. The inner per-(agent,bucket) average keeps a
// chatty agent from dominating the fleet mean; MAX over those is the busiest device that bucket.
if ($src['source'] === 'rollup') {
    $stmt = db()->prepare(
        'SELECT r.metric_key,
                UNIX_TIMESTAMP(r.bucket_at)  AS bucket_ts,
                ROUND(AVG(r.avg_v),1)        AS fleet_avg,
                ROUND(MAX(r.avg_v),1)        AS busiest
           FROM agent_metric_rollup r
           JOIN agents a ON a.id = r.agent_id AND a.is_archived = 0 AND a.tenant_id = ?
          WHERE r.bucket = ? AND r.bucket_at >= ? AND r.avg_v IS NOT NULL
            AND r.metric_key IN (?,?)
       GROUP BY r.metric_key, bucket_ts
       ORDER BY r.metric_key, bucket_ts'
    );
    $stmt->execute([tenant_require(), $src['rollup_bucket'], $fromUtc, 'cpu', 'mem']);
} else {
    $stmt = db()->prepare(
        'SELECT metric_key, bucket_ts, ROUND(AVG(av),1) AS fleet_avg, ROUND(MAX(av),1) AS busiest
           FROM (SELECT s.metric_key, s.agent_id,
                        FLOOR(UNIX_TIMESTAMP(s.sampled_at)/?)*? AS bucket_ts,
                        AVG(s.value)                            AS av
                   FROM agent_metric_samples s
                   JOIN agents a ON a.id = s.agent_id AND a.is_archived = 0 AND a.tenant_id = ?
                  WHERE s.sampled_at >= ? AND s.value IS NOT NULL AND s.metric_key IN (?,?)
               GROUP BY s.metric_key, s.agent_id, bucket_ts) per_agent
       GROUP BY metric_key, bucket_ts
       ORDER BY metric_key, bucket_ts'
    );
    $stmt->execute([$bucketSecs, $bucketSecs, tenant_require(), $fromUtc, 'cpu', 'mem']);
}

$series = [
    'cpu'     => ['key' => 'cpu',     'instance' => '', 'label' => 'Fleet CPU (avg)',    'points' => []],
    'mem'     => ['key' => 'mem',     'instance' => '', 'label' => 'Fleet Memory (avg)', 'points' => []],
    'busiest' => ['key' => 'busiest', 'instance' => '', 'label' => 'Busiest computer CPU', 'points' => []],
];
foreach ($stmt->fetchAll() as $row) {
    $k  = (string)$row['metric_key'];
    $ts = (int)$row['bucket_ts'];
    if ($k === 'cpu') {
        $series['cpu']['points'][]     = [$ts, (float)$row['fleet_avg']];
        $series['busiest']['points'][] = [$ts, (float)$row['busiest']];
    } elseif ($k === 'mem') {
        $series['mem']['points'][]     = [$ts, (float)$row['fleet_avg']];
    }
}

json_out([
    'ok'          => true,
    'range'       => $range,
    'bucket_secs' => $bucketSecs,
    'from'        => $fromTs,
    'pct'         => array_values(array_filter($series, static fn ($s) => $s['points'] !== [])),
    'latest'      => [],
]);
