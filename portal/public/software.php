<?php
/** Software inventory (fleet aggregate) + license tracking. Session-authed; license CRUD admin-only. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/software.php';
require_once __DIR__ . '/../lib/software_inventory_view.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/client_filter.php';
enforce_https();
$user    = require_login();
$csrf    = csrf_token();
$isAdmin = ($user['role'] ?? '') === 'admin';
$flash   = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);   // ['ok'|'err', msg] or null

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if (!$isAdmin) {
        $_SESSION['mp_flash'] = ['err', 'Only admins can manage licenses.'];
    } elseif ($action === 'license_save') {
        $product = mb_substr(trim((string)($_POST['product'] ?? '')), 0, 160);
        if ($product === '') {
            $_SESSION['mp_flash'] = ['err', 'Product name is required.'];
        } else {
            $lid    = (int)($_POST['id'] ?? 0);
            $vendor = mb_substr(trim((string)($_POST['vendor'] ?? '')), 0, 120);
            $match  = mb_substr(trim((string)($_POST['match_name'] ?? '')), 0, 160);
            $seats  = max(0, (int)($_POST['seats'] ?? 0));
            $key    = mb_substr(trim((string)($_POST['license_key'] ?? '')), 0, 255);
            $notes  = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500);
            $exp    = trim((string)($_POST['expires_at'] ?? ''));
            $exp    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp) ? $exp : null;
            if ($lid > 0) {
                tenant_prepare(db(), 'UPDATE software_licenses SET product=?,vendor=?,match_name=?,seats=?,license_key=?,expires_at=?,notes=? WHERE id=? AND tenant_id=?')
                    ->execute([$product, $vendor, $match, $seats, $key, $exp, $notes, $lid, tenant_require()]);
            } else {
                tenant_prepare(db(), 'INSERT INTO software_licenses (tenant_id,product,vendor,match_name,seats,license_key,expires_at,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?)')
                    ->execute([tenant_require(), $product, $vendor, $match, $seats, $key, $exp, $notes, (int)$user['id']]);
                $lid = (int)db()->lastInsertId();
            }
            audit((int)$user['id'], null, 'license_save', "license#$lid $product");
            $_SESSION['mp_flash'] = ['ok', 'License saved.'];
        }
    } elseif ($action === 'license_delete') {
        $lid = (int)($_POST['id'] ?? 0);
        if ($lid > 0) {
            tenant_prepare(db(), 'DELETE FROM software_licenses WHERE id=? AND tenant_id=?')->execute([$lid, tenant_require()]);
            audit((int)$user['id'], null, 'license_delete', "license#$lid");
            $_SESSION['mp_flash'] = ['ok', 'License deleted.'];
        }
    }
    // PRG — redirect to a clean GET. The ?q= search filter is intentionally NOT preserved.
    header('Location: software.php?tab=licences');
    exit;
}

$q        = trim((string)($_GET['q'] ?? ''));
// The client filter that stays across Alerts, Updates, Software and Network (audit D, D12). A client
// chosen on another list opens here too. Any other number in ?client= ("Unassigned" is 0) is this page's
// own choice, as before, and is never remembered; the inventory is the tenant's own either way.
$clientChoice = mp_client_filter();
$rawClient = is_string($_GET['client'] ?? null) && ctype_digit($_GET['client']) ? (int)$_GET['client'] : null;
$clientFilter = $clientChoice['client'] !== null ? $clientChoice['client']['id'] : $rawClient;
$app = is_string($_GET['app'] ?? null) ? trim($_GET['app']) : '';
$tab = ($_GET['tab'] ?? '') === 'licences' ? 'licences' : 'installed';
$view = software_inventory_view(software_inventory_computers(), $clientFilter, $app);
$software = $view['apps'];
if ($q !== '') $software = array_values(array_filter($software, static fn($row) => mb_stripos($row['name'], $q) !== false));
$software = array_slice($software, 0, 500);
$inventoryQuery = $clientFilter === null ? [] : ['client' => $clientFilter];
$licenses = licenses_list();

layout_header('Software', $user);
?>
<link rel="stylesheet" href="assets/css/fleet-screens.css?v=<?= e(MP_ASSET_VER) ?>-fleet5">
<link rel="stylesheet" href="assets/css/software.css?v=<?= e(MP_ASSET_VER) ?>-software1">
<div class="software-page">
<?php mp_page_head('Software', [
    'summary' => 'Every app installed on your computers, and the licenses you track.',
    // The client filter (audit D, D12) on the installed apps; the page's own picker is in the list's search bar.
    'note'    => static function () use ($tab, $clientChoice, $app, $q): void {
        if ($tab === 'installed') echo mp_client_filter_chip($clientChoice, 'software.php', ['app' => $app, 'q' => $q], false);
    },
]); ?>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<nav class="sw-tabs" aria-label="Software views">
  <a href="software.php<?= $inventoryQuery ? '?' . e(http_build_query($inventoryQuery)) : '' ?>" <?= $tab === 'installed' ? 'aria-current="page"' : '' ?>>Installed software</a>
  <a href="software.php?tab=licences" <?= $tab === 'licences' ? 'aria-current="page"' : '' ?>>Licenses</a>
</nav>

<section class="card" id="sw-licences" <?= $tab !== 'licences' ? 'hidden' : '' ?>>
  <div class="card-head"><h3>Licenses</h3></div>
  <p class="muted small">Track paid licenses. Seats used are counted for you from the apps installed on your computers.</p>
  <?php if (!$licenses): ?>
    <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true"><?= mp_nav_icon('software') ?></span><b>No licenses tracked yet</b><span><?= $isAdmin ? 'Choose Add license to count seats automatically from installed software.' : 'An administrator can add a license to count its seats from installed software.' ?></span></div>
  <?php else: ?>
    <table class="grid mini fleet-stack fs-lic">
      <thead><tr><th>Product</th><th>Vendor</th><th>Counts installs named</th><th>Seats</th><th>Expires</th><th>Notes</th><?php if ($isAdmin): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($licenses as $l):
        $seats = (int)$l['seats']; $used = (int)$l['seats_used'];
        $over  = $seats > 0 && $used > $seats;
        $near = $seats > 0 && !$over && $used / $seats >= .9;
        $exp   = $l['expires_at'];
        $expd  = $exp && strtotime($exp . ' 23:59:59 UTC') < time();
        $soon  = $exp && !$expd && strtotime($exp . ' 23:59:59 UTC') < time() + 30 * 86400;
        $licJson = ['id'=>(int)$l['id'],'product'=>$l['product'],'vendor'=>$l['vendor'],'match_name'=>$l['match_name'],'seats'=>$seats,'expires_at'=>$exp ?: '','license_key'=>$l['license_key'],'notes'=>$l['notes']];
      ?>
        <tr>
          <td><b><?= e($l['product']) ?></b></td>
          <td class="muted small"><?= e($l['vendor']) ?></td>
          <td class="muted small"><?= e($l['match_name']) ?></td>
          <td><span class="<?= $over ? 'tag tag-sev-critical' : ($near ? 'tag tag-sev-warning' : '') ?>"><?= $seats > 0 ? $used . ' of ' . $seats . ' used' : $used . ' used, no seat limit' ?></span><?php if ($seats > 0): ?><meter class="sw-seats <?= $over ? 'sw-over' : ($near ? 'sw-near' : '') ?>" min="0" max="<?= $seats ?>" value="<?= min($used, $seats) ?>" aria-label="<?= e($l['product']) ?> seats used"><?= $used ?> of <?= $seats ?></meter><?php endif; ?></td>
          <td><?php if ($exp): ?><span class="<?= $expd ? 'tag tag-sev-critical' : ($soon ? 'tag tag-sev-warning' : 'muted small') ?>"><?= e($exp) ?></span><?php else: ?><span class="muted small">—</span><?php endif; ?></td>
          <td class="muted small"><?= e($l['notes']) ?></td>
          <?php if ($isAdmin): ?>
          <td style="white-space:nowrap">
            <button type="button" class="btn-sm btn-ghost" data-lic-edit="<?= e(json_encode($licJson, JSON_UNESCAPED_SLASHES)) ?>">Edit</button>
            <form method="post" style="display:inline" data-confirm="Delete this license?" data-confirm-ok="Delete license" data-confirm-danger>
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="license_delete"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
              <button class="btn-sm btn-danger">Delete</button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
  <?php if ($isAdmin): ?>
  <details id="lic-editor" class="sw-editor"><summary class="btn-ghost">Add license</summary>
  <form method="post" class="rule-editor">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="license_save">
    <input type="hidden" name="id" id="lic-id" value="">
    <div class="rule-editor-row">
      <label>Product<input name="product" id="lic-product" placeholder="Adobe Acrobat Pro" required></label>
      <label>Vendor<input name="vendor" id="lic-vendor" placeholder="Adobe"></label>
      <label>Count installs whose name contains<input name="match_name" id="lic-match" placeholder="Acrobat"></label>
      <label>Seats<input type="number" name="seats" id="lic-seats" value="0" min="0" step="1" style="width:80px"></label>
    </div>
    <div class="rule-editor-row">
      <label>Expires<input type="date" name="expires_at" id="lic-exp"></label>
      <label>License key<input name="license_key" id="lic-key"></label>
      <label>Notes<input name="notes" id="lic-notes"></label>
    </div>
    <div class="rule-editor-actions">
      <button class="btn-sm btn-primary">Save license</button>
      <button type="button" class="btn-sm btn-ghost" data-lic-reset>Clear</button>
      <span class="muted small">Leave "Count installs whose name contains" blank to keep the seat count by hand.</span>
    </div>
  </form>
  </details>
  <?php endif; ?>
</section>

<section class="card" id="sw-installed" <?= $tab !== 'installed' ? 'hidden' : '' ?>>
  <div class="card-head"><h3><?= $app !== '' ? e($app) : 'Installed software' ?></h3></div>
  <?php if ($app !== ''): ?><p><a href="software.php<?= $inventoryQuery ? '?' . e(http_build_query($inventoryQuery)) : '' ?>">Back to installed software</a></p><?php endif; ?>
  <form method="get" class="sw-search" role="search">
    <?php if ($app !== ''): ?><input type="hidden" name="app" value="<?= e($app) ?>"><?php else: ?>
    <label class="sw-search-field">Search software<input type="search" name="q" value="<?= e($q) ?>" placeholder="Search installed apps" aria-label="Search software" data-sw-search></label>
    <?php endif; ?>
    <label>Client<select name="client" aria-label="Client"><option value="">All clients</option>
      <?php foreach ($view['clients'] as $cid => $name): ?><option value="<?= (int)$cid ?>" <?= $clientFilter === (int)$cid ? 'selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
    </select></label>
    <button class="btn-ghost">Search</button>
  </form>
  <?php if ($app !== ''): ?>
    <p class="muted"><?= count($view['computers']) ?> <?= count($view['computers']) === 1 ? 'computer has' : 'computers have' ?> this app.</p>
    <?php if (!$view['computers']): ?><div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true"><?= mp_nav_icon('computers') ?></span><b>No computers report this app for the selected client</b><span>Choose another client or go back to installed software.</span></div><?php else: ?>
    <table class="grid sw-computers" data-phone="stack"><thead><tr><th>Computer</th><th>Client</th><th>Version</th><th>Last seen</th></tr></thead><tbody>
    <?php foreach ($view['computers'] as $computer): ?><tr>
      <td><a href="agent.php?id=<?= $computer['id'] ?>"><?= e($computer['name']) ?></a></td>
      <td><?= e($computer['client']) ?></td><td><?= e(implode(', ', $computer['versions']) ?: 'Not reported') ?></td>
      <td><?= e(time_ago($computer['last_seen_at'])) ?></td>
    </tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
  <?php elseif (!$software):
    // Four different reasons for an empty list, each said as what it is. A filter that is on gets a link that
    // clears it and keeps the other one.
    $clientName = $clientFilter !== null ? (string)($view['clients'][$clientFilter] ?? 'this client') : '';
    if ($q !== '') {
        $emptyTitle = 'No apps match “' . $q . '”' . ($clientFilter !== null ? ' for ' . $clientName : '');
        $emptyLine = 'Try a shorter name, or clear the search.';
    } elseif ($clientFilter !== null) {
        $emptyTitle = 'No apps reported for ' . $clientName;
        $emptyLine = 'No computer of this client has reported what is installed.';
    } else {
        $emptyTitle = 'No apps listed yet';
        $emptyLine = 'They appear once a computer reports what is installed.';
    }
    $clearSearch = 'software.php' . ($clientFilter !== null ? '?' . http_build_query(['client' => $clientFilter]) : '');
    $allClients = 'software.php' . ($q !== '' ? '?' . http_build_query(['q' => $q]) : '');
  ?>
    <div class="mp-empty"><span class="mp-empty-ico" aria-hidden="true"><?= mp_nav_icon('software') ?></span><b><?= e($emptyTitle) ?></b><span><?= e($emptyLine) ?></span><?php if ($q !== ''): ?><a class="btn-ghost" href="<?= e($clearSearch) ?>">Clear the search</a><?php endif; ?><?php if ($clientFilter !== null): ?><a class="btn-ghost" href="<?= e($allClients) ?>">Show all clients</a><?php endif; ?></div>
  <?php else: ?>
    <p class="muted small">Up to 500 apps, most common first. Typing filters this list. Choose Search to find more apps or apply a client filter.</p>
    <p class="muted small" data-sw-status role="status" aria-live="polite"></p>
    <table class="grid mini fleet-stack fs-inv">
      <thead><tr><th>App</th><th>Publisher</th><th>Computers</th><th>Versions</th></tr></thead>
      <tbody>
      <?php foreach ($software as $s): $url = 'software.php?' . http_build_query($inventoryQuery + ['app' => $s['name']]); ?>
        <tr data-sw-name="<?= e($s['name']) ?>">
          <td><a href="<?= e($url) ?>"><?= e($s['name']) ?></a></td>
          <td class="muted small"><?= e($s['publisher']) ?></td>
          <td><a href="<?= e($url) ?>" aria-label="<?= e('Computers with ' . $s['name']) ?>"><?= (int)$s['devices'] ?></a></td>
          <td class="muted small"><?= e(implode(', ', array_slice($s['versions'], 0, 6))) . (count($s['versions']) > 6 ? ' …' : '') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p data-sw-empty hidden>No apps match in this list. Choose Search to check all installed software.</p>
  <?php endif; ?>
</section>
</div>

<script>
(function(){
  var search = document.querySelector('[data-sw-search]');
  if (search) search.addEventListener('input', function(){
    var query = search.value.trim().toLocaleLowerCase(); var count = 0;
    document.querySelectorAll('[data-sw-name]').forEach(function(row){
      row.hidden = !row.dataset.swName.toLocaleLowerCase().includes(query);
      if (!row.hidden) count++;
    });
    var status = document.querySelector('[data-sw-status]');
    if (status) status.textContent = count + (count === 1 ? ' app shown' : ' apps shown');
    var empty = document.querySelector('[data-sw-empty]');
    if (empty) empty.hidden = count !== 0;
  });
  function g(i){return document.getElementById(i);}
  function editLic(l){g('lic-editor').open=true;g('lic-editor').querySelector('summary').textContent='Edit license';g('lic-id').value=l.id;g('lic-product').value=l.product||'';g('lic-vendor').value=l.vendor||'';g('lic-match').value=l.match_name||'';g('lic-seats').value=l.seats||0;g('lic-exp').value=l.expires_at||'';g('lic-key').value=l.license_key||'';g('lic-notes').value=l.notes||'';g('lic-product').focus();}
  function resetLic(){g('lic-editor').querySelector('summary').textContent='Add license';['lic-id','lic-product','lic-vendor','lic-match','lic-key','lic-notes'].forEach(function(i){g(i).value='';});g('lic-seats').value=0;g('lic-exp').value='';}
  document.addEventListener('click',function(ev){
    var btn=ev.target.closest('[data-lic-edit]');
    if(btn){try{editLic(JSON.parse(btn.getAttribute('data-lic-edit')));}catch(e){}return;}
    if(ev.target.closest('[data-lic-reset]')){resetLic();}
  });
})();
</script>
<?php layout_footer();
