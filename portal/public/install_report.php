<?php
/** Per-tenant staff view of the Windows installer. */
declare(strict_types=1);
require_once __DIR__.'/../lib/render.php';
require_once __DIR__.'/../lib/installer_funnel.php';
require_once __DIR__.'/../lib/audit_trail.php';
require_once __DIR__.'/../lib/suite_preferences.php';
enforce_https();
$user = require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}
$days = mp_if_days($_GET['days'] ?? null);
$failed = ($_GET['show'] ?? null) === 'failed';
$tenant = tenant_require();
$preferences = is_array($_SESSION['suite_preferences'] ?? null) ? $_SESSION['suite_preferences'] : [];
$zone = mp_display_time_zone($preferences);
$clock24 = ($preferences['time_format'] ?? 'locale') === '24h'
    || (($preferences['time_format'] ?? 'locale') === 'locale' && ($preferences['locale'] ?? '') === 'en-GB');
$now = new DateTimeImmutable('now', new DateTimeZone($zone));
try { $report = mp_if_report(db(),$tenant,$days,$failed,$now->getTimezone()); }
catch (PDOException) { $report = null; http_response_code(503); }
layout_header('Install results',$user);
?>
<?= mp_crumbs([['Add a computer','deploy.php']]) ?>
<h1>Install results</h1>
<form method="get" action="install_report.php" class="card inline-form audit-filter">
  <label>Time period <select name="days"><?php foreach ([7,14,30,90] as $n): ?>
    <option value="<?= e((string)$n) ?>"<?= $n === $days ? ' selected' : '' ?>>Last <?= e((string)$n) ?> days</option>
  <?php endforeach; ?></select></label>
  <label class="check"><input type="checkbox" name="show" value="failed"<?= $failed ? ' checked' : '' ?>><span>Show failed attempts only</span></label>
  <button class="btn-primary" type="submit">Apply</button>
</form>
<?php if ($report === null): ?>
  <p>Install results are temporarily unavailable.</p>
<?php elseif (!$report['days']): ?>
  <p>Install results will appear after the next Windows installer download.</p>
<?php else: ?>
  <p><strong><?= (int)$report['downloads'] ?></strong> <?= $report['downloads'] === 1 ? 'download' : 'downloads' ?> ·
    <strong><?= (int)$report['started'] ?></strong> started · <strong><?= (int)$report['finished'] ?></strong> finished<?php if ($report['started']): ?>
    (<?= e(number_format(100 * $report['finished'] / $report['started'])) ?>% of started)<?php endif; ?></p>
  <section class="card"><h2>By day</h2>
    <table class="grid mini" aria-label="Install activity by day"><thead><tr>
      <?php $columns = ['downloads'=>'Downloads','started'=>'Started','instructions'=>'Got instructions','downloaded'=>'Installer downloaded',
          'installed'=>'Installed','failed'=>'Failed','windows'=>'New Windows computers']; ?>
      <th scope="col">Day</th><?php foreach ($columns as $label): ?><th scope="col"><?= e($label) ?></th><?php endforeach; ?>
    </tr></thead><tbody><?php foreach ($report['days'] as $day=>$counts): ?><tr>
      <th scope="row"><time datetime="<?= e($day) ?>"><?= e(mp_if_day_label($day, $now)) ?></time></th>
      <?php foreach ($columns as $key=>$label): ?><td><?= e((string)$counts[$key]) ?></td><?php endforeach; ?>
    </tr><?php endforeach; ?></tbody></table>
    <p class="muted small">“Installer downloaded” counts attempts where the computer confirmed it received every file.</p>
  </section>
  <section class="card"><h2>Attempts</h2>
  <?php if (!$report['attempts']): ?><p><?= $failed ? 'No failed attempts in this period.' : 'Install results will appear after the next Windows installer download.' ?></p>
  <?php else: ?>
    <table class="grid mini" data-phone="stack" aria-label="Latest 100 matching install attempts"><thead><tr>
      <?php foreach (['Downloaded at','Client','Result','Where it stopped','Exit code','Total time','Download speed','Security software','Windows build'] as $label): ?>
        <th scope="col"><?= e($label) ?></th><?php endforeach; ?>
    </tr></thead><tbody><?php foreach ($report['attempts'] as $a): ?>
      <?php $when = mp_audit_when($a['download'] ?? '',$zone,$now->getTimestamp(),$clock24); ?>
      <tr>
        <td data-label="Downloaded at"><?php if ($when['iso'] !== ''): ?><time datetime="<?= e($when['iso']) ?>" title="<?= e($when['utc']) ?> UTC"><?= e($when['label']) ?></time><?php else: ?><?= e($when['label']) ?><?php endif; ?></td>
        <td data-label="Client"><?= e($a['client']) ?></td><td data-label="Result"><?= e($a['result']) ?></td>
        <td data-label="Where it stopped"><span title="<?= e($a['stage']) ?>"><?= e(mp_if_where($a)) ?></span></td>
        <td data-label="Exit code"><?= e((string)($a['exit'] ?? '—')) ?></td>
        <td data-label="Total time"><?= e(mp_if_duration($a['ms'], $a['result'] === 'Stopped')) ?></td>
        <td data-label="Download speed"><?= e($a['speed'] === null ? '—' : number_format($a['speed'],2).' MB/s') ?></td>
        <td data-label="Security software"><?= e($a['av'] === '-' ? '—' : implode(', ',array_map(static fn($slug) => MP_IF_PRODUCTS[$slug] ?? 'Other',explode(',',$a['av'])))) ?></td>
        <td data-label="Windows build"><?= e(mp_if_windows_build($a['os'])) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?></section>
<?php endif; layout_footer(); ?>
