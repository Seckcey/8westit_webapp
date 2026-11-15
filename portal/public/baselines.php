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
// Display words only: the stored status values (anomalous, elevated, …) are unchanged.
$stLabel = ['anomalous' => 'Unusual', 'elevated' => 'Higher than normal', 'normal' => 'Normal',
            'insufficient' => 'Still learning', 'no_data' => 'No recent data'];
$mLabel = ['cpu' => 'processor', 'mem' => 'memory'];

layout_header('Baselines', $user);
?>
<?php mp_page_head('Baselines', [
    'crumbs' => [['Health board', 'noc.php']],
    'summary' => 'Each computer compared with its own usual behaviour at this time of day, learned from the last 14 days.',
    'actions' => static function () use ($counts): void { ?>
  <div class="stat-pills">
    <span class="pill pill-off" title="Behaving unlike this computer's own history"><b><?= (int)$counts['anomalous'] ?></b> unusual</span>
    <span class="pill" title="Noticeably above this computer's usual range"><b><?= (int)$counts['elevated'] ?></b> higher than normal</span>
    <span class="pill" title="Within this computer's usual range"><b><?= (int)$counts['normal'] ?></b> normal</span>
    <span class="pill" title="Not enough history yet (about 3 days are needed)"><b><?= (int)$counts['insufficient'] ?></b> still learning</span>
  </div>
<?php },
]); ?>
<?= mp_tabs('Health board', mp_tab_family('health', $user), 'baselines.php') ?>
<p class="muted small">
  This page only shows information. It raises no alert and changes nothing.
  <?php if ($bacfg === null): ?>
    Baseline <b>alerting</b> is <b>off</b>: unusual readings appear here and nowhere else.
  <?php else: ?>
    Baseline <b>alerting</b> is <b>on</b>: a <b><?= e($bacfg['severity']) ?></b> alert opens while <?= e(implode(' or ', array_map(static fn ($m) => $mLabel[$m] ?? (string)$m, $bacfg['metrics']))) ?> use stays unusual, and closes by itself when it returns to normal.
  <?php endif; ?>
  "No recent data" can mean the computer is off or that its readings did not arrive. It is never counted as healthy.
</p>
<?php if ($bacfg === null && ($user['role'] ?? '') === 'admin'): ?>
<details class="mp-adv">
  <summary>Technical details: server setting names</summary>
  <p class="muted small">Baseline alerting is off: no <code>alerts.baseline</code> configured, or alerts as a whole are switched off (<code>alerts.enabled</code>).</p>
</details>
<?php endif; ?>


<?php if ($rows === []): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">Nothing to compare yet.</div>
    <div class="mp-panel-sub muted">Milepost needs about 3 days of readings from a computer before it knows what is usual for it. Either no computer has that much yet, readings are turned off, or they could not be read just now. An empty list cannot tell those apart.</div>
  </div>
<?php else: ?>
  <section class="card">
    <table class="grid mini">
      <thead><tr><th>Status</th><th>Computer</th><th>Client</th><th>Processor (now and usual)</th><th>Memory (now and usual)</th></tr></thead>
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
              now, usually <?= e(number_format((float)$m['expected'], 0)) ?>%
              <span class="muted"<?= $m['sigma'] !== null ? ' title="' . e(number_format((float)$m['sigma'], 1)) . ' standard deviations from usual"' : '' ?>>(usual range <?= e(number_format((float)$m['band_lo'], 0)) ?>–<?= e(number_format((float)$m['band_hi'], 0)) ?>%)</span>
              <?php if ($m['status'] !== 'normal'): ?>
                <span class="tag <?= e($m['status'] === 'anomalous' ? 'tag-sev-critical' : 'tag-sev-warning') ?>"><?= e($stLabel[$m['status']] ?? $m['status']) ?></span>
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
