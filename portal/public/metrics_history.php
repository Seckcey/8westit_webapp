<?php
/** JSON: time-series metric history for one agent (session-authed; drawn by app.js as a graph).
 *
 * Returns two things:
 *   pct[]    — the selected usage, disk activity or network family (legacy name retained).
 *              Each series carries its unit and downsampled points to keep the payload small.
 *   latest[] — the most recent value of the non-percentage gauges (network throughput, SMART disk
 *              health, temperature) for a compact readout. These don't share the % axis, so they
 *              are surfaced as current values rather than charted (richer views come with the NOC
 *              dashboard step).
 *
 * Short ranges (1h/6h/24h/7d) downsample RAW samples on the fly. Long ranges (30d/90d) read the
 * pre-aggregated ROLLUP tables (hourly / daily average) — the first consumers of those previously
 * write-only aggregates, which is exactly why the rollup cron builds them. The range→source
 * decision is the shared pure resolver telemetry_source_for_range() (lib/telemetry.php).
 *
 * Portal session and device ownership use the same tenant seam as agent.php / agent_live.php.
 * Missing/archived ids return 404.
 *
 * GET  metrics_history.php?id=<agent>&range=<1h|6h|24h|7d|30d|90d>&metric=<usage|disk|network>
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/telemetry.php';
enforce_https();
if (!current_user()) json_err('Unauthorized', 401);

$id = (int)($_GET['id'] ?? 0);

// Ownership, not existence — through the seam via `clients`, so T-2 scopes it unedited.
$st = tenant_prepare(db(), 'SELECT a.id FROM agents a JOIN clients c ON c.id = a.client_id AND c.tenant_id = ? WHERE a.id=? AND a.is_archived=0');
$st->execute([tenant_require(), $id]);
if (!$st->fetch()) json_err('Not found', 404);
require_once __DIR__ . '/../lib/native_telemetry.php';
$device = db()->prepare('SELECT id,client_id,os_name FROM agents WHERE tenant_id=? AND id=?');
$device->execute([tenant_require(), $id]);
$device = $device->fetch(PDO::FETCH_ASSOC);
$native = is_array($device) && in_array(mp_agent_platform($device), ['linux','macos'], true);

// Whitelisted ranges + their storage source (shared pure resolver; unknown → default 24h).
$range = (string)($_GET['range'] ?? '24h');
$src = telemetry_source_for_range($range);
if ($src === null) { $range = '24h'; $src = telemetry_source_for_range('24h'); }
$windowSecs = $src['window_secs'];
$bucketSecs = $src['bucket_secs'];
$metric = (string)($_GET['metric'] ?? 'usage');
$families = ['usage'=>['cpu','mem','disk_pct'], 'network'=>['net_down_kbps','net_up_kbps'],
    'disk'=>['disk_read_bps','disk_write_bps']];
if (!isset($families[$metric])) $metric = 'usage';
$keys = $families[$metric];
$keyPlaceholders = implode(',', array_fill(0, count($keys), '?'));
$unit = ['usage'=>'%', 'network'=>'kbps', 'disk'=>'B/s'][$metric];

$fromTs  = time() - $windowSecs;
if ($native) {
    $since = mp_native_history_since(db(), $device);
    if ($since === null) json_out(['ok'=>true,'id'=>$id,'range'=>$range,'bucket_secs'=>$bucketSecs,'from'=>$fromTs,'pct'=>[],'latest'=>[]]);
    $fromTs = max($fromTs, strtotime($since . ' UTC'));
}
$fromUtc = gmdate('Y-m-d H:i:s', $fromTs);

// ── Percentage family for the chart: cpu, mem, and all disk volumes.
if ($src['source'] === 'rollup') {
    // Long ranges read the pre-aggregated rollup table: one row per (agent,key,instance,bucket_at),
    // so no on-the-fly GROUP BY — take the stored average directly. This is the first read of the
    // rollup tables the cron has been maintaining.
    $pctStmt = db()->prepare(
        'SELECT metric_key, instance,
                UNIX_TIMESTAMP(bucket_at) AS bucket_ts,
                ROUND(avg_v,1)            AS v
           FROM agent_metric_rollup
          WHERE agent_id = ? AND bucket = ? AND bucket_at >= ? AND avg_v IS NOT NULL
            AND metric_key IN (' . $keyPlaceholders . ')
       ORDER BY metric_key, instance, bucket_ts'
    );
    $pctStmt->execute(array_merge([$id, $src['rollup_bucket'], $fromUtc], $keys));
} else {
    // Short ranges downsample raw samples on the fly. FLOOR(UNIX_TIMESTAMP/b)*b is epoch math
    // (timezone-agnostic).
    $pctStmt = db()->prepare(
        'SELECT metric_key, instance,
                FLOOR(UNIX_TIMESTAMP(sampled_at)/?)*? AS bucket_ts,
                ROUND(AVG(value),1)                  AS v
           FROM agent_metric_samples
          WHERE agent_id = ? AND sampled_at >= ? AND value IS NOT NULL
            AND metric_key IN (' . $keyPlaceholders . ')
       GROUP BY metric_key, instance, bucket_ts
       ORDER BY metric_key, instance, bucket_ts'
    );
    $pctStmt->execute(array_merge([$bucketSecs, $bucketSecs, $id, $fromUtc], $keys));
}

$grouped = []; // "key|instance" => ['key','instance','points'=>[]]
foreach ($pctStmt->fetchAll() as $row) {
    $key  = $row['metric_key'];
    $inst = (string)$row['instance'];
    $gk   = $key . '|' . $inst;
    if (!isset($grouped[$gk])) $grouped[$gk] = ['key' => $key, 'instance' => $inst, 'points' => []];
    $grouped[$gk]['points'][] = [(int)$row['bucket_ts'], (float)$row['v']];
}

// Stable, sensible order: CPU, Memory, then disks by drive letter.
$order = ['cpu' => 0, 'mem' => 1, 'disk_pct' => 2];
uasort($grouped, static function ($a, $b) use ($order) {
    $ra = $order[$a['key']] ?? 9;
    $rb = $order[$b['key']] ?? 9;
    if ($ra !== $rb) return $ra <=> $rb;
    return strcmp($a['instance'], $b['instance']);
});

$labels = ['cpu' => 'CPU', 'mem' => 'Memory', 'net_down_kbps'=>'Download', 'net_up_kbps'=>'Upload',
    'disk_read_bps'=>'Disk read', 'disk_write_bps'=>'Disk write'];
$pct = [];
foreach ($grouped as $g) {
    $label = $g['key'] === 'disk_pct'
        ? 'Disk ' . ($g['instance'] !== '' ? $g['instance'] : '?')
        : ($labels[$g['key']] ?? $g['key']);
    $pct[] = ['key' => $g['key'], 'instance' => $g['instance'], 'label' => $label, 'unit'=>$unit, 'points' => $g['points']];
}

// ── Latest non-% gauges (network / SMART health / temperature): newest value per (key,instance)
//    within the range. Join the per-group MAX(sampled_at) back to the row (PK guarantees one row).
$latStmt = db()->prepare(
    'SELECT s.metric_key, s.instance, s.value, UNIX_TIMESTAMP(s.sampled_at) AS at
       FROM agent_metric_samples s
       JOIN (SELECT metric_key, instance, MAX(sampled_at) AS ms
               FROM agent_metric_samples
              WHERE agent_id = ? AND sampled_at >= ? AND metric_key IN (?,?,?,?,?)
           GROUP BY metric_key, instance) m
         ON m.metric_key = s.metric_key AND m.instance = s.instance AND m.ms = s.sampled_at
      WHERE s.agent_id = ?
   ORDER BY s.metric_key, s.instance'
);
$latStmt->execute([$id, $fromUtc, 'net_up_kbps', 'net_down_kbps', 'disk_health', 'temp_c', 'disk_free_gb', $id]);

$latest = [];
foreach ($latStmt->fetchAll() as $row) {
    $latest[] = [
        'key'      => $row['metric_key'],
        'instance' => (string)$row['instance'],
        'value'    => (float)$row['value'],
        'at'       => (int)$row['at'],
    ];
}

json_out([
    'ok'          => true,
    'id'          => $id,
    'range'       => $range,
    'metric'      => $metric,
    'unit'        => $unit,
    'server_time' => time(),
    'bucket_secs' => $bucketSecs,
    'from'        => $fromTs,
    'pct'         => $pct,
    'latest'      => $latest,
]);
