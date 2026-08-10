<?php
/**
 * Milepost — Phase 2.3 slice: dynamic-baseline anomaly review (READ-ONLY).
 *
 * Shows, per device, how the last few hours compare with that device's OWN learned baseline
 * (14 days of hourly telemetry rollups, hour-of-day aware). This page DETECTS AND REPORTS ONLY:
 * it raises no alert, writes nothing, suppresses nothing, and triggers nothing. Baseline-driven
 * alert OPENING is the separate Phase 2.3 slice 2 (DEFAULT-OFF `alerts.baseline`, applied by the
 * dispatch cron, docs/PHASE_2_3_2_BASELINE_ALERTING.md) — this page states that feature's
 * configured state truthfully, from the same fail-closed parse the cron uses.
 *
 * Gathers with two aggregate queries (profile + recent) and folds through the PURE
 * baseline_stats()/baseline_assess() (lib/baseline.php), which the hermetic suite proves.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/baseline.php';
require_once __DIR__ . '/../lib/baseline_alerts.php';   // pure parse — for the truthful alerting-status line

enforce_https();
$user = require_login();

$alertsCfg = cfg('alerts', []);
$bacfg = (is_array($alertsCfg) && !empty($alertsCfg['enabled']))
    ? mp_baseline_alert_config($alertsCfg) : null;   // master alerts gate off => baseline alerting off too

$METRICS = ['cpu', 'mem'];
$PROFILE_DAYS = 14;
$RECENT_HOURS = 3;

// --- Gather: the fleet (names), the 14-day hourly profile, and the recent averages. ---
$agents = [];
try {
    $agents = tenant_query(db(),
        'SELECT a.id, a.hostname, a.display_name, a.client_id, c.name AS client_name
           FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
          WHERE a.is_archived = 0 AND a.tenant_id = ?
          ORDER BY c.name IS NULL, c.name, a.hostname',
        [tenant_require(), tenant_require()]
    )->fetchAll();
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }   // a refusal must never read as "no devices"
catch (Throwable $e) { $agents = []; }
$agentsById = [];
foreach ($agents as $a) $agentsById[(int)$a['id']] = $a;

$profileRows = [];
try {
    $st = db()->prepare(
        'SELECT r.agent_id, r.metric_key, HOUR(r.bucket_at) AS hod, r.avg_v AS v
           FROM agent_metric_rollup r
           JOIN agents a ON a.id = r.agent_id AND a.is_archived = 0
          WHERE r.bucket = ? AND r.bucket_at >= ? AND r.avg_v IS NOT NULL
            AND r.metric_key IN (?,?)'
    );
    /* bucket MUST be the enum value 'hour' (agent_metric_rollup.bucket ENUM('hour','day')) — the page
       shipped passing an invalid plural form, which matches ZERO rows in MySQL with no error and
       silently reported "learning" forever. Pinned in tests/repo/phase2_3_baselines.test.js. */
    $st->execute(['hour', gmdate('Y-m-d H:i:s', time() - $PROFILE_DAYS * 86400), $METRICS[0], $METRICS[1]]);
    $profileRows = $st->fetchAll();
} catch (Throwable $e) { $profileRows = []; }

$recent = [];
try {
    $st = db()->prepare(
        'SELECT s.agent_id, s.metric_key, AVG(s.value) AS av
           FROM agent_metric_samples s
           JOIN agents a ON a.id = s.agent_id AND a.is_archived = 0
          WHERE s.sampled_at >= ? AND s.value IS NOT NULL AND s.metric_key IN (?,?)
       GROUP BY s.agent_id, s.metric_key'
    );
    $st->execute([gmdate('Y-m-d H:i:s', time() - $RECENT_HOURS * 3600), $METRICS[0], $METRICS[1]]);
    foreach ($st->fetchAll() as $r) {
        $recent[(int)$r['agent_id']][(string)$r['metric_key']] = (float)$r['av'];
    }
} catch (Throwable $e) { $recent = []; }

$stats  = baseline_stats($profileRows);
$assess = baseline_assess($stats, $recent, (int)gmdate('G'));

// Order: anomalous → elevated → normal → insufficient → no_data; stable by device name.
$rank = ['anomalous' => 0, 'elevated' => 1, 'normal' => 2, 'insufficient' => 3, 'no_data' => 4];
$rows = [];
foreach ($assess as $aid => $r) {
    if (!isset($agentsById[$aid])) continue;
    $a = $agentsById[$aid];
    $rows[] = [
        'id' => $aid,
        'device' => (string)($a['display_name'] ?: $a['hostname']),
        'client' => (string)($a['client_name'] ?? ''),
        'status' => $r['status'],
        'metrics' => $r['metrics'],
    ];
}
usort($rows, static fn ($a, $b) => ($rank[$a['status']] <=> $rank[$b['status']]) ?: strcasecmp($a['device'], $b['device']));

$counts = ['anomalous' => 0, 'elevated' => 0, 'normal' => 0, 'insufficient' => 0, 'no_data' => 0];
foreach ($rows as $r) $counts[$r['status']]++;

$stTag = ['anomalous' => 'tag-sev-critical', 'elevated' => 'tag-sev-warning', 'normal' => 'tag-done',
          'insufficient' => 'tag', 'no_data' => 'tag'];
$stLabel = ['anomalous' => 'Anomalous', 'elevated' => 'Elevated', 'normal' => 'Normal',
            'insufficient' => 'Learning', 'no_data' => 'No recent data'];
$mLabel = ['cpu' => 'CPU', 'mem' => 'Memory'];

layout_header('Baselines', $user);
?>
<div class="page-head">
  <h2>Baselines</h2>
  <div class="stat-pills">
    <span class="pill pill-off" title="Behaving unlike this device's own history"><b><?= (int)$counts['anomalous'] ?></b> anomalous</span>
    <span class="pill" title="Noticeably above the learned band"><b><?= (int)$counts['elevated'] ?></b> elevated</span>
    <span class="pill" title="Within the learned band"><b><?= (int)$counts['normal'] ?></b> normal</span>
    <span class="pill" title="Not enough history yet (needs ~3 days)"><b><?= (int)$counts['insufficient'] ?></b> learning</span>
  </div>
</div>
<p class="page-sub">Each computer compared with its <em>own</em> learned behaviour — hour-of-day aware, from 14 days of telemetry.</p>
<p class="muted small">
  This page detects and reports only — it raises no alert and changes nothing.
  <?php if ($bacfg === null): ?>
    Baseline <b>alerting</b> is <b>off</b> (no <code>alerts.baseline</code> configured) — anomalies appear here and nowhere else.
  <?php else: ?>
    Baseline <b>alerting</b> is <b>on</b>: the dispatch cron opens a <b><?= e($bacfg['severity']) ?></b> alert while <?= e(strtoupper(implode(' / ', $bacfg['metrics']))) ?> stays anomalous, and auto-resolves it on return to normal.
  <?php endif; ?>
  A "No recent data" row cannot tell an offline device from unavailable telemetry apart, and is never presented as healthy.
</p>

<?php if ($rows === []): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">No baselines yet.</div>
    <div class="mp-panel-sub muted">Baselines need hourly telemetry rollups (about 3 days of history per device). Either no device has enough history yet, telemetry is off, or the rollup reader was temporarily unavailable — an empty list cannot tell those apart.</div>
  </div>
<?php else: ?>
  <section class="card">
    <table class="grid mini">
      <thead><tr><th>Status</th><th>Computer</th><th>Client</th><th>CPU (now vs expected)</th><th>Memory (now vs expected)</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><span class="tag <?= e($stTag[$r['status']] ?? 'tag') ?>"><?= e($stLabel[$r['status']] ?? $r['status']) ?></span></td>
          <td><a href="agent.php?id=<?= (int)$r['id'] ?>"><?= e($r['device']) ?></a></td>
          <td class="muted small"><?= e($r['client'] !== '' ? $r['client'] : '—') ?></td>
          <?php foreach (['cpu', 'mem'] as $mk): $m = $r['metrics'][$mk] ?? null; ?>
          <td class="muted small">
            <?php if ($m === null || $m['status'] === 'insufficient'): ?>
              still learning
            <?php elseif ($m['status'] === 'no_data'): ?>
              no recent samples
            <?php else: ?>
              <b><?= e(number_format((float)$m['current'], 0)) ?>%</b>
              vs <?= e(number_format((float)$m['expected'], 0)) ?>%
              <span class="muted">(band <?= e(number_format((float)$m['band_lo'], 0)) ?>–<?= e(number_format((float)$m['band_hi'], 0)) ?>%<?= $m['sigma'] !== null ? ', ' . e(number_format((float)$m['sigma'], 1)) . 'σ' : '' ?>)</span>
              <?php if ($m['status'] !== 'normal'): ?>
                <span class="tag <?= e($m['status'] === 'anomalous' ? 'tag-sev-critical' : 'tag-sev-warning') ?>"><?= e($m['status']) ?></span>
              <?php endif; ?>
            <?php endif; ?>
          </td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
<?php endif; ?>
<?php layout_footer();
