<?php
/**
 * Milepost — Phase 8.2 slice: per-client executive report (READ-ONLY).
 *
 * Print-friendly period summary for ONE client — fleet/online, telemetry coverage, alert
 * statistics (incl. MTTR), patch compliance, and a per-device appendix. Reads existing tables
 * only (clients/agents, alerts, agent_patch_status via patch_fleet(), agent_metric_rollup);
 * writes nothing, triggers nothing, and exposes no raw internals — aggregates and device names
 * only. This is an OPERATOR page (staff session): it is NOT a customer portal, and it grants
 * Mission Control nothing.
 *
 * All numbers fold through the PURE mp_client_report() (lib/client_report.php), which the
 * hermetic suite proves — including the fail-closed cross-client row isolation.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/client_report.php';
require_once __DIR__ . '/../lib/westy_hub.php';
require_once __DIR__ . '/../lib/westy_opportunities_render.php';

/**
 * The report's canonical ranges, in the order the pills advertise them. ONE source of truth: the
 * parser whitelists against this and the pills are rendered from it, so a range can never be
 * offered as a link that the parser then rejects (the 2026-08-06 dead-link bug).
 */
const MP_CLIENT_REPORT_RANGES = [7, 30, 90];

enforce_https();
$user = require_login();

/** Neutral 404 — same posture as client.php: invalid, unknown, and archived are identical. */
function report_unavailable(array $user): void
{
    http_response_code(404);
    layout_header('Report unavailable', $user, false);
    echo '<div class="mp-panel is-info"><div class="mp-panel-title">This report is unavailable.</div>'
       . '<div class="mp-panel-sub muted">The client does not exist or cannot be shown.</div></div>';
    layout_footer();
    exit;
}

// The id AND the range are parsed by one canonical-route helper: the raw query string must equal
// `id=N` or `id=N&range=R` exactly, so encoded, duplicated, reordered or extra fields are rejected
// before PHP's query parsing can collapse them. (Until 2026-08-06 this used
// client_dashboard_requested_id(), which enforces the DASHBOARD contract of exactly ONE parameter —
// so every range link below returned null and rendered the neutral panel. See the helper's docblock.)
$rawQuery = array_key_exists('QUERY_STRING', $_SERVER) ? (string)$_SERVER['QUERY_STRING'] : null;
$request = mp_client_report_request($_GET, $rawQuery, MP_CLIENT_REPORT_RANGES, 30);
if ($request === null) report_unavailable($user);
[$clientId, $days] = $request;
$client = client_dashboard_find_client(db(), $clientId);
if ($client === null) report_unavailable($user);
$now = time();
$fromUtc = gmdate('Y-m-d H:i:s', $now - $days * 86400);

// --- Gather (every query fails soft to [] — the lib reports honest ambiguity, not fake zeros). ---
$agents = [];
try {
    $st = db()->prepare(
        'SELECT id, hostname, display_name, site, last_seen_at, heartbeat_secs, agent_version
           FROM agents WHERE client_id = ? AND is_archived = 0 ORDER BY hostname'
    );
    $st->execute([$clientId]);
    $agents = $st->fetchAll();
} catch (Throwable $e) { $agents = []; }

$ids = array_map(static fn ($r) => (int)$r['id'], $agents);
$live = rt_enabled() ? rt_presence($ids, tenant_effective()) : [];
foreach ($agents as $i => $r) $agents[$i]['_online'] = agent_is_online_with_presence($r, $live);

$alerts = [];
$covRows = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $st = db()->prepare(
            "SELECT agent_id, severity, status, rule_key, opened_at, resolved_at
               FROM alerts WHERE agent_id IN ($ph) AND opened_at >= ?"
        );
        $st->execute([...$ids, $fromUtc]);
        $alerts = $st->fetchAll();
    } catch (Throwable $e) { $alerts = []; }
    try {
        /* bucket MUST be the enum value 'hour' and the metric key 'cpu' — the canonical literals the
           telemetry resolver, noc_data.php and metrics_history.php use (guard-pinned). */
        $st = db()->prepare(
            "SELECT agent_id, COUNT(DISTINCT bucket_at) AS hours
               FROM agent_metric_rollup
              WHERE bucket = 'hour' AND metric_key = 'cpu' AND agent_id IN ($ph) AND bucket_at >= ?
           GROUP BY agent_id"
        );
        $st->execute([...$ids, $fromUtc]);
        $covRows = $st->fetchAll();
    } catch (Throwable $e) { $covRows = []; }
}

$patchFleet = patch_fleet($clientId);
$report = mp_client_report(
    ['id' => $clientId, 'name' => (string)$client['name']],
    $agents, $alerts, $patchFleet, $covRows,
    ['now' => $now, 'days' => $days, 'patch_on' => patch_enabled()]
);

$f  = $report['fleet'];
$al = $report['alerts'];
$pt = $report['patch'];
$cv = $report['coverage'];
$fmtN = static fn ($v, string $suffix = '') => $v === null ? '—' : number_format((float)$v, 1) . $suffix;
$recommendations=[];$recommendationsUnavailable=false;
if(in_array($user['role']??'', ['admin','tech'],true)){
    try{$recommendations=mp_westy_hub_opportunities(db(),tenant_require(),$user,0,$clientId);}
    catch(TenantScopeMissing|TenantNotScoped $error){throw $error;}
    catch(PDOException $error){$recommendationsUnavailable=true;}
}

/**
 * Plain name for an alert rule in a report a client reads. Display only: the stored rule key
 * ("disk_pct:C:") is unchanged. A key this list does not know is shown as words, never as a key.
 */
function cr_rule_name(string $key): string
{
    [$metric, $what] = array_pad(explode(':', $key, 2), 2, '');
    $what = trim($what);
    $on = $what !== '' ? ' ' . $what : '';
    static $names = [
        'cpu' => 'Processor use too high', 'cpu_pct' => 'Processor use too high',
        'mem' => 'Memory use too high', 'mem_pct' => 'Memory use too high',
        'disk_health' => 'Disk health problem', 'temp_c' => 'Temperature too high',
        'offline' => 'Computer offline',
        'patch_reboot' => 'Restart needed to finish updates', 'patch_critical' => 'Critical updates waiting',
        'eventlog_error_count' => 'Errors in the Windows event log',
        'av_rtp_enabled' => 'Antivirus real-time protection off', 'av_tamper_protected' => 'Antivirus tamper protection off',
        'av_signature_age_days' => 'Antivirus definitions out of date',
        'agent_update_stalled' => 'Milepost agent update stalled', 'usb_storage_present' => 'USB storage plugged in',
        'net_up_kbps' => 'Upload speed problem', 'net_down_kbps' => 'Download speed problem',
    ];
    if (isset($names[$metric])) return $names[$metric] . ($what !== '' ? ' (' . $what . ')' : '');
    if ($metric === 'disk_pct') return 'Disk' . $on . ' almost full';
    if ($metric === 'disk_free_gb') return 'Disk' . $on . ' low on free space';
    if ($metric === 'svc_running') return $what !== '' ? 'Service stopped: ' . $what : 'A watched service stopped';
    if ($metric === 'proc_running') return $what !== '' ? 'Program not running: ' . $what : 'A watched program is not running';
    if (preg_match('/^custom_(.+)$/', $metric, $m) === 1) return 'Custom check: ' . str_replace('_', ' ', $m[1]) . $on;
    // Anything else: the name the Alerts page already uses for this measure, when it has one.
    if (function_exists('alert_metric_label') && ($shared = alert_metric_label($metric, $what)) !== trim($metric . ' ' . $what)) return $shared;
    return ucfirst(str_replace('_', ' ', $metric)) . $on;
}

layout_header('Report · ' . (string)$client['name'], $user, false);
?>
<style media="print">
  .topbar, .foot, .no-print { display: none !important; }
  body { background: #fff; }
  .card { break-inside: avoid; }
</style>
<div class="page-head">
  <h2><?= e((string)$client['name']) ?> report</h2>
  <div class="row-actions no-print">
    <div class="seg" role="group" aria-label="Report period">
    <?php foreach (MP_CLIENT_REPORT_RANGES as $d): $label = $d . ' days'; ?>
      <a class="seg-btn<?= $d === $days ? ' is-on' : '' ?>" href="client_report.php?id=<?= (int)$clientId ?>&amp;range=<?= (int)$d ?>"<?= $d === $days ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
    </div>
    <button type="button" class="btn-sm btn-ghost" id="mp-print-btn">Print or save as PDF</button>
    <a class="btn-sm btn-ghost" href="client.php?id=<?= (int)$clientId ?>">Open client</a>
  </div>
</div>
<p class="page-sub">Last <?= (int)$days ?> days. Created <span data-utc="<?= e(gmdate('Y-m-d H:i', $report['generated_ts'])) ?>"><?= e(gmdate('j M Y, H:i', $report['generated_ts'])) ?> UTC</span>.</p>

<?php if ($f['devices'] === 0): ?>
  <div class="mp-panel is-info">
    <div class="mp-panel-title">No computers to report on.</div>
    <div class="mp-panel-sub muted">This client has no active computers, or their records could not be
      read just now. An empty report cannot tell those apart, and is never proof of health.</div>
  </div>
<?php else: ?>

<section class="card">
  <h3>Fleet</h3>
  <div class="stat-pills">
    <span class="pill"><b><?= (int)$f['devices'] ?></b> <?= (int)$f['devices'] === 1 ? 'computer' : 'computers' ?></span>
    <span class="pill"><b><?= (int)$f['online'] ?></b> online now</span>
    <span class="pill<?= $f['offline'] > 0 ? ' pill-off' : '' ?>"><b><?= (int)$f['offline'] ?></b> offline now</span>
    <span class="pill"><b><?= (int)$f['sites'] ?></b> site<?= $f['sites'] === 1 ? '' : 's' ?></span>
  </div>
  <p class="muted small">Agent versions:
    <?php $parts = []; foreach ($f['versions'] as $ver => $n) { $parts[] = e($ver) . ' × ' . (int)$n; } ?>
    <?= $parts !== [] ? implode(' · ', $parts) : '—' ?><?= $f['version_unknown'] > 0 ? ' · ' . (int)$f['version_unknown'] . ' not reported' : '' ?>
  </p>
</section>

<section class="card">
  <h3>Telemetry coverage</h3>
  <?php if (!$cv['available']): ?>
    <p class="muted small">Telemetry coverage is not available for this period — rollups may be off,
      the reporting job unavailable, or nothing reported yet. Absence of telemetry is not proof of
      downtime (and cannot tell those causes apart).</p>
  <?php else: ?>
    <div class="stat-pills">
      <span class="pill"><b><?= e($fmtN($cv['pct'], '%')) ?></b> of expected hourly telemetry present</span>
      <span class="pill"><b><?= (int)$cv['devices_full'] ?></b> full</span>
      <span class="pill"><b><?= (int)$cv['devices_partial'] ?></b> partial</span>
      <span class="pill<?= $cv['devices_none'] > 0 ? ' pill-off' : '' ?>"><b><?= (int)$cv['devices_none'] ?></b> none</span>
    </div>
    <p class="muted small">Coverage counts the hours in which a computer sent its readings, out of the
      <?= (int)$cv['expected_hours'] ?> hours in this period. It is not uptime: a computer added part-way through
      shows lower coverage without having been down.</p>
  <?php endif; ?>
</section>

<section class="card">
  <h3>Alerts (opened in period)</h3>
  <div class="stat-pills">
    <span class="pill"><b><?= (int)$al['opened'] ?></b> opened</span>
    <span class="pill<?= $al['critical'] > 0 ? ' pill-off' : '' ?>"><b><?= (int)$al['critical'] ?></b> critical</span>
    <span class="pill"><b><?= (int)$al['warning'] ?></b> warning</span>
    <span class="pill"><b><?= (int)$al['resolved'] ?></b> resolved</span>
    <span class="pill"><b><?= (int)$al['still_open'] ?></b> still open</span>
  </div>
  <p class="muted small">Mean time to resolve: <b><?= e($fmtN($al['mttr_minutes'], ' min')) ?></b>
    (resolved alerts with both timestamps only<?= $al['mttr_minutes'] === null ? '; none in this period' : '' ?>).</p>
  <?php if ($al['top_rules'] !== []): ?>
    <table class="grid mini">
      <thead><tr><th>Most frequent alerts</th><th>Count</th></tr></thead>
      <tbody>
      <?php foreach ($al['top_rules'] as $tr): ?>
        <tr><td><?= e(cr_rule_name((string)$tr['rule_key'])) ?></td><td class="muted small"><?= (int)$tr['count'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</section>

<section class="card">
  <h3>Patch compliance</h3>
  <?php if (empty($pt['enabled'])): ?>
    <p class="muted small">Patch reporting is not enabled — no compliance numbers are available
      (unavailable is not the same as compliant).</p>
  <?php elseif ($pt['reporting'] === 0): ?>
    <p class="muted small">No computer reported its update status in this period. Reporting may be off, or
      the computers have not scanned yet. This cannot tell those apart and is never proof of compliance.</p>
  <?php else: ?>
    <div class="stat-pills">
      <span class="pill"><b><?= (int)$pt['reporting'] ?></b> reporting</span>
      <span class="pill"><b><?= (int)$pt['compliant'] ?></b> fully patched</span>
      <span class="pill"><b><?= (int)$pt['devices_pending'] ?></b> with pending updates</span>
      <span class="pill<?= $pt['devices_critical'] > 0 ? ' pill-off' : '' ?>"><b><?= (int)$pt['devices_critical'] ?></b> with critical</span>
      <span class="pill"><b><?= (int)$pt['reboot_pending'] ?></b> awaiting reboot</span>
    </div>
    <p class="muted small">Average compliance across reporting computers: <b><?= e($fmtN($pt['avg_compliance'], '%')) ?></b>.</p>
  <?php endif; ?>
</section>

<?php if(in_array($user['role']??'', ['admin','tech'],true))mp_westy_opportunities_render($recommendations,$recommendationsUnavailable); ?>
<section class="card">
  <h3>Computers</h3>
  <table class="grid mini">
    <thead><tr><th>Computer</th><th>Site</th><th>Status</th><th>Agent version</th><th>Updates waiting</th></tr></thead>
    <tbody>
    <?php foreach ($agents as $a): $aid = (int)$a['id']; $p = $patchFleet[$aid] ?? null; ?>
      <tr>
        <td><a href="agent.php?id=<?= $aid ?>"><?= e((string)($a['display_name'] ?: $a['hostname'])) ?></a></td>
        <td class="muted small"><?= e(trim((string)($a['site'] ?? '')) !== '' ? (string)$a['site'] : '—') ?></td>
        <td><?php if (!empty($a['_online'])): ?><span class="tag tag-done">Online</span><?php else: ?><span class="tag">Offline</span><?php endif; ?></td>
        <td class="muted small"><?= e(trim((string)($a['agent_version'] ?? '')) !== '' ? (string)$a['agent_version'] : '—') ?></td>
        <td class="muted small"><?= $p !== null ? (int)($p['pending_count'] ?? 0) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<?php endif; ?>
<script>
  (function () {
    var b = document.getElementById('mp-print-btn');
    if (b) b.addEventListener('click', function () { window.print(); });
  })();
</script>
<?php layout_footer();
