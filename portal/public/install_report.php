<?php
/** Per-tenant staff view of the Windows installer. */
declare(strict_types=1);
require_once __DIR__.'/../lib/render.php';
require_once __DIR__.'/../lib/installer_funnel.php';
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
try { $report = mp_if_report(db(),$tenant,$days,$failed); }
catch (PDOException) { $report = null; http_response_code(503); }
layout_header('Install results',$user);
?>
<?= mp_crumbs([['Add a computer','deploy.php']]) ?>
<h1>Install results</h1>
<form method="get" action="install_report.php" class="card inline-form">
  <label>Time period <select name="days"><?php foreach ([7,14,30,90] as $n): ?>
    <option value="<?= e((string)$n) ?>"<?= $n === $days ? ' selected' : '' ?>>Last <?= e((string)$n) ?> days</option>
  <?php endforeach; ?></select></label>
  <label><input type="checkbox" name="show" value="failed"<?= $failed ? ' checked' : '' ?>> Show failed attempts only</label>
  <button class="btn" type="submit">Apply</button>
</form>
<?php if ($report === null): ?>
  <p>Install results are temporarily unavailable.</p>
<?php elseif (!$report['downloads'] && !$report['started'] && !array_sum(array_column($report['days'],'windows'))): ?>
  <p>Install results will appear after the next Windows installer download.</p>
<?php else: ?>
  <p><strong><?= e((string)$report['downloads']) ?></strong> downloads · <strong><?= e((string)$report['started']) ?></strong> started ·
    <strong><?= e((string)$report['finished']) ?></strong> finished ·
    <strong><?= $report['started'] ? e(number_format(100*$report['finished']/$report['started'],1)).'%' : '—' ?></strong> finished out of started</p>
  <section class="card"><h2>By day (UTC)</h2>
    <table class="grid" aria-label="Install activity by UTC day"><thead><tr>
      <?php $columns = ['downloads'=>'Downloads','started'=>'Started','instructions'=>'Got instructions','downloaded'=>'Installer downloaded',
          'installed'=>'Installed','failed'=>'Failed','windows'=>'New Windows computers']; ?>
      <th scope="col">Day</th><?php foreach ($columns as $label): ?><th scope="col"><?= e($label) ?></th><?php endforeach; ?>
    </tr></thead><tbody><?php foreach ($report['days'] as $day=>$counts): ?><tr><th scope="row"><?= e($day) ?></th>
      <?php foreach ($columns as $key=>$label): ?><td><?= e((string)$counts[$key]) ?></td><?php endforeach; ?>
    </tr><?php endforeach; ?></tbody></table>
    <p class="muted small">Installer downloaded counts attempts where the computer reported receiving every file. Server stream counts measure bytes PHP handed to its output layer. Only the computer can confirm receipt.</p>
  </section>
  <section class="card"><h2>Attempts</h2>
  <?php if (!$report['attempts']): ?><p><?= $failed ? 'No failed attempts in this period.' : 'Install results will appear after the next Windows installer download.' ?></p>
  <?php else: ?>
    <table class="grid" aria-label="Latest 100 matching install attempts"><thead><tr>
      <?php foreach (['Downloaded at (UTC)','Client','Result','Where it stopped','Exit code','Total time','Download speed','Security software','Windows build'] as $label): ?>
        <th scope="col"><?= e($label) ?></th><?php endforeach; ?>
    </tr></thead><tbody><?php foreach ($report['attempts'] as $a): ?>
      <tr><td><?= e($a['download'] ?? '—') ?></td><td><?= e($a['client']) ?></td><td><?= e($a['result']) ?></td>
        <td><span title="<?= e($a['stage']) ?>"><?= e($a['stream'] ?? MP_IF_STAGES[$a['stage']] ?? MP_IF_SERVER_STEPS[$a['stage']] ?? '—') ?></span>
          <?php if (isset(MP_IF_CACHE_STEPS[$a['detail']])): ?> (<?= e(MP_IF_CACHE_STEPS[$a['detail']]) ?>)<?php endif; ?>
          <?php if ($a['http']): ?> (HTTP <?= e((string)$a['http']) ?>)<?php endif; ?></td>
        <td><?= e((string)($a['exit'] ?? '—')) ?></td>
        <td><?= e($a['ms'] === null ? '—' : ($a['result'] === 'Stopped' ? '≥ ' : '').number_format($a['ms']/1000,1).' s') ?></td>
        <td><?= e($a['speed'] === null ? '—' : number_format($a['speed'],2).' MB/s') ?></td>
        <td><?= e($a['av'] === '-' ? '—' : implode(', ',array_map(static fn($slug) => MP_IF_PRODUCTS[$slug] ?? 'Other',explode(',',$a['av'])))) ?></td>
        <td><?= e((string)($a['os'] ?? '—')) ?></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endif; ?></section>
<?php endif; layout_footer(); ?>
