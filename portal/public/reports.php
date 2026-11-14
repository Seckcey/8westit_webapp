<?php
/** Staff-only directory for existing client reports (and, for administrators, compliance packs); no report generation or delivery writes. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
enforce_https();
$user = require_login();
$clients = tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ?', [tenant_require()])->fetchAll();
usort($clients, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
// Compliance packs are an administrator's (compliance_pack.php), and only while that feature is on, as on
// the Health board. Anyone else asking for that list gets the reports list.
$compliance = ($user['role'] ?? '') === 'admin' && !empty(cfg('compliance', [])['enabled']);
$view = $compliance && ($_GET['view'] ?? '') === 'compliance' ? 'compliance' : 'reports';
layout_header('Reports', $user);
?>
<div class="reports-heading">
  <span class="reports-mark" aria-hidden="true"><?= mp_nav_icon('reports') ?></span>
  <div><h1>Reports</h1><p class="page-sub">A clear picture of each client’s computers, updates, and recent issues.</p></div>
</div>
<?= mp_tabs('Reports', mp_tab_family('reports', $user, [], ['compliance' => $compliance]), $view === 'compliance' ? 'reports.php?view=compliance' : 'reports.php') ?>
<section class="panel reports-directory" aria-labelledby="reports-client-heading">
  <div class="reports-intro"><h2 id="reports-client-heading">Choose a client</h2><p class="muted"><?= $view === 'compliance'
      ? 'A compliance pack gathers what Milepost has seen for one client as evidence for whoever reviews it. It is not a pass or a fail, and opening one does not send it.'
      : 'Review a report before printing or sharing it. Opening a report does not send it.' ?></p></div>
  <?php if ($clients === []): ?>
    <div class="reports-empty"><h3>Your first report starts with a client</h3><p class="muted">Add a client and connect their computers. Their activity will appear here.</p><a class="btn-primary" href="clients.php">View clients</a></div>
  <?php else: ?>
    <label class="reports-search">Find a client<input type="search" id="report-search" placeholder="Search by client name" autocomplete="off" aria-controls="report-clients"></label>
    <ul class="report-clients" id="report-clients">
      <?php foreach ($clients as $client): ?>
      <li data-report-name="<?= e(mb_strtolower($client['name'])) ?>"><span class="report-client-initial" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($client['name'], 0, 1))) ?></span><strong><?= e($client['name']) ?></strong><?php if ($view === 'compliance'): ?><a class="btn-ghost" href="compliance_pack.php?id=<?= (int)$client['id'] ?>" aria-label="View compliance pack for <?= e($client['name']) ?>">View compliance pack</a><?php else: ?><a class="btn-ghost" href="client_report.php?id=<?= (int)$client['id'] ?>" aria-label="View report for <?= e($client['name']) ?>">View report</a><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
    <p id="reports-no-match" class="muted" role="status" hidden>No clients match that name.</p>
  <?php endif; ?>
</section>
<script>
(function () {
  var field = document.getElementById('report-search');
  if (!field) return;
  field.addEventListener('input', function () {
    var query = field.value.trim().toLocaleLowerCase();
    var found = 0;
    document.querySelectorAll('[data-report-name]').forEach(function (row) {
      row.hidden = !row.getAttribute('data-report-name').includes(query);
      if (!row.hidden) found++;
    });
    document.getElementById('reports-no-match').hidden = found !== 0;
  });
})();
</script>
<?php layout_footer(); ?>
