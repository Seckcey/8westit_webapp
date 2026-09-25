<?php
/** Administrator-only, tenant-wide UniFi Site Manager discovery and client mapping. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/unifi_account_store.php';

enforce_https();
$user = require_admin();
header('Cache-Control: no-store, private');
$config = unifi_config(); $ready = unifi_ready($config);
$flash = $_SESSION['unifi_account_flash'] ?? null; unset($_SESSION['unifi_account_flash']);
$schemaReady = true;
try { $account = unifi_account_record(db()); }
catch (PDOException $e) {
    if (($e->errorInfo[0] ?? '') !== '42S02') throw $e;
    $schemaReady = false; $account = null;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    try {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if (!$schemaReady || (!$ready && $action !== 'unmap')) throw new DomainException('UniFi account setup is not enabled on this server.');
        if ($action === 'save') {
            unifi_account_save(db(), (int)$user['id'], unifi_api_key($_POST['api_key'] ?? null), $config);
            $message = 'Account key verified. Review discovered sites and map each one to its Milepost client.';
        } elseif ($action === 'refresh') {
            unifi_account_refresh(db(), $config);
            $message = 'Site Manager discovery refreshed.';
        } elseif ($action === 'map') {
            $clientId = filter_var($_POST['client_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            unifi_account_map(db(), (string)($_POST['site_id'] ?? ''), $clientId, (int)$user['id']);
            $message = 'Site mapped to the selected client. Detailed Network inventory remains a separate connection.';
        } elseif ($action === 'unmap') {
            unifi_account_unmap(db(), (string)($_POST['site_id'] ?? ''));
            $message = 'Site mapping removed. Saved Network connections were not changed.';
        } else throw new DomainException('Unknown action.');
        audit((int)$user['id'], null, 'unifi_account_' . $action, 'tenant#' . tenant_require());
        $_SESSION['unifi_account_flash'] = ['ok', $message];
    } catch (UnifiReadError $e) { $_SESSION['unifi_account_flash'] = ['err', $e->reason === 'access_denied'
        ? 'UniFi denied Site Manager access. Use an account key permitted to list the intended sites.' : unifi_error_message($e->reason)]; }
    catch (DomainException $e) { $_SESSION['unifi_account_flash'] = ['err', $e->getMessage()]; }
    catch (Throwable $e) { $_SESSION['unifi_account_flash'] = ['err', 'The UniFi account change could not be saved.']; }
    if (isset($_POST['api_key']) && is_string($_POST['api_key']) && function_exists('sodium_memzero')) sodium_memzero($_POST['api_key']);
    unset($_POST['api_key']);
    header('Location: unifi_account.php', true, 303); exit;
}
$maps = $schemaReady && $account !== null ? unifi_account_mappings(db()) : [];
$clients = $schemaReady ? unifi_account_clients(db()) : [];
$mapped = []; foreach ($maps as $map) $mapped[$map['site_id']] = (int)$map['client_id'];
$clientNames = []; foreach ($clients as $client) $clientNames[(int)$client['id']] = (string)$client['name'];
$sites = $account === null ? [] : (json_decode($account['sites_json'], true, 12) ?: []);
$known = array_fill_keys(array_column($sites, 'id'), true);
layout_header('UniFi account sites', $user, false);
?>
<style>
.unifi-account{display:grid;gap:18px;max-width:1100px}.unifi-account-card{padding:20px;border:1px solid var(--line);border-radius:12px;background:var(--surface)}
.unifi-account-card h3{margin:0 0 8px}.unifi-account-meta{color:var(--slate);font-size:.9rem}.unifi-account-form{display:flex;align-items:end;gap:10px;flex-wrap:wrap;margin:12px 0}.unifi-account-form label{display:grid;gap:6px;min-width:min(100%,230px);flex:1}.unifi-account-form input,.unifi-account-form select{box-sizing:border-box;width:100%;padding:10px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink)}
.unifi-account-list{display:grid;gap:12px}.unifi-account-site{padding:16px;border:1px solid var(--line);border-radius:9px}.unifi-account-site h4{margin:0 0 6px}.unifi-account-note{padding:14px;border-left:3px solid var(--mp-caution-ink);background:var(--mp-caution-bg);color:var(--mp-caution-ink)}
@media(max-width:600px){.unifi-account-form{align-items:stretch}.unifi-account-form label,.unifi-account-form button{width:100%}}
</style>
<div class="page-head"><div><h2>UniFi account sites</h2><p class="page-sub">Discover once, then assign each site to the right Milepost client.</p></div><a class="btn-ghost" href="clients.php">Back to clients</a></div>
<div class="unifi-account">
  <?php if ($flash): ?><p class="unifi-account-note" role="status"><?= e((string)$flash[1]) ?></p><?php endif; ?>
  <?php if (!$ready || !$schemaReady): ?><p class="unifi-account-note">Site Manager setup is waiting for server configuration and the additive database migration.</p><?php endif; ?>
  <section class="unifi-account-card"><h3>Account connection</h3>
    <p>Use a Site Manager API key with access to the intended UniFi sites. Discovery reads sites only. An account key cannot guarantee detailed Network access to every console.</p>
    <?php if ($account !== null): ?><p class="unifi-account-meta">Last successful discovery: <?= e((string)($account['last_success_at'] ?: 'Never')) ?> UTC · <?= count($sites) ?> sites saved<?php if ($account['failure_code'] !== ''): ?> · Latest check failed; saved results may be outdated<?php endif; ?></p><?php endif; ?>
    <?php if ($ready && $schemaReady): ?>
      <form method="post" class="unifi-account-form" autocomplete="off"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save">
        <label><?= $account === null ? 'API key' : 'Replacement API key' ?><input type="password" name="api_key" required minlength="16" maxlength="2048" autocomplete="new-password" spellcheck="false"></label>
        <button class="btn-primary" type="submit"><?= $account === null ? 'Verify and connect' : 'Verify replacement key' ?></button>
      </form>
      <?php if ($account !== null): ?><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="refresh"><button class="btn-ghost">Refresh discovered sites</button></form><?php endif; ?>
    <?php endif; ?>
    <p class="unifi-account-meta">Existing client Network connections and their API keys stay in place. Mapping a Site Manager site shows account-level counts; detailed device and client inventory requires that client's verified Network connection.</p>
  </section>
  <?php if ($account !== null): ?><section class="unifi-account-card"><h3>Discovered sites</h3>
    <p class="unifi-account-meta">Names and counts come from the saved Site Manager check above. Choose a client explicitly; a site can belong to only one client in this tenant.</p>
    <div class="unifi-account-list">
      <?php foreach ($sites as $site): $siteId = $site['id']; $clientId = $mapped[$siteId] ?? null; ?>
        <div class="unifi-account-site"><h4><?= e($site['name']) ?></h4>
          <p class="unifi-account-meta">Console ending <?= e(substr($site['host_id'], -8)) ?> · Saved site report: <?= $site['counts']['totalDevice'] === null ? 'device count unavailable' : (int)$site['counts']['totalDevice'] . ' devices' ?> · <?= $site['counts']['offlineDevice'] === null ? 'offline count unavailable' : (int)$site['counts']['offlineDevice'] . ' reported offline' ?> · <?= $site['counts']['pendingUpdateDevice'] === null ? 'update count unavailable' : (int)$site['counts']['pendingUpdateDevice'] . ' updates available' ?></p>
          <?php if ($clientId !== null): ?><p>Mapped to <a href="unifi_network.php?id=<?= $clientId ?>"><?= e($clientNames[$clientId] ?? 'Unavailable client') ?></a></p>
            <form method="post" onsubmit="return confirm('Remove this UniFi site mapping?');"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="unmap"><input type="hidden" name="site_id" value="<?= e($siteId) ?>"><button class="btn-ghost">Remove mapping</button></form>
          <?php elseif ($ready): ?><form method="post" class="unifi-account-form"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="map"><input type="hidden" name="site_id" value="<?= e($siteId) ?>">
            <label>Map to client<select name="client_id" required><option value="">Choose a client</option><?php foreach ($clients as $client): ?><option value="<?= (int)$client['id'] ?>"><?= e($client['name']) ?></option><?php endforeach; ?></select></label><button class="btn-primary">Save mapping</button>
          </form><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($sites === []): ?><p>No sites were returned. Check key permissions and refresh discovery.</p><?php endif; ?>
      <?php foreach ($maps as $map): if (isset($known[$map['site_id']])) continue; $clientId = (int)$map['client_id']; ?><div class="unifi-account-site"><h4>Previously mapped site unavailable</h4><p>Its site is missing from the latest discovery. The mapping is retained for review.</p><p>Mapped client: <?= e($clientNames[$clientId] ?? 'Unavailable client') ?></p><form method="post" onsubmit="return confirm('Remove this UniFi site mapping?');"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="unmap"><input type="hidden" name="site_id" value="<?= e($map['site_id']) ?>"><button class="btn-ghost">Remove mapping</button></form></div><?php endforeach; ?>
    </div>
  </section><?php endif; ?>
</div>
<?php layout_footer(); ?>
