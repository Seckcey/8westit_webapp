<?php
declare(strict_types=1);
require_once __DIR__ . '/unifi_view.php';

/** Receives tenant-scoped projections only; never reads credentials or performs mutations. */
function render_unifi_account(?array $account, array $maps, array $clients, bool $ready, bool $schemaReady, ?array $flash, string $csrf): void
{
    $mapped = []; foreach ($maps as $map) $mapped[$map['site_id']] = (int)$map['client_id'];
    $clientNames = []; foreach ($clients as $client) $clientNames[(int)$client['id']] = (string)$client['name'];
    $sites = $account === null ? [] : (json_decode($account['sites_json'], true, 12) ?: []);
    $known = array_fill_keys(array_column($sites, 'id'), true);
    $mappedCount = count(array_intersect_key($known, $mapped));
    $missingCount = count(array_diff_key($mapped, $known));
    $recent = $account !== null && unifi_view_recent($account['last_success_at'], $account['failure_code']);
?>
<link rel="stylesheet" href="assets/css/provider-views.css?v=1">
<script src="assets/js/provider-views.js?v=1" defer></script>
<style>
.unifi-account{display:grid;gap:18px;max-width:1100px}.unifi-account-card{padding:20px;border:1px solid var(--line);border-radius:12px;background:var(--surface)}
.unifi-account-card h3{margin:0 0 8px}.unifi-account-meta{color:var(--slate);font-size:.9rem}.unifi-account-form{display:flex;align-items:end;gap:10px;flex-wrap:wrap;margin:12px 0}.unifi-account-form label{display:grid;gap:6px;min-width:min(100%,230px);flex:1}.unifi-account-form input,.unifi-account-form select{box-sizing:border-box;width:100%;padding:10px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink)}
.unifi-account-list{display:grid;gap:12px}.unifi-account-site{padding:16px;border:1px solid var(--line);border-radius:9px}.unifi-account-site h4{margin:0 0 6px}.unifi-account-note{padding:14px;border-left:3px solid var(--mp-caution-ink);background:var(--mp-caution-bg);color:var(--mp-caution-ink)}
@media(max-width:600px){.unifi-account-form{align-items:stretch}.unifi-account-form label,.unifi-account-form button{width:100%}}
</style>
<div class="page-head"><div><h2>UniFi account sites</h2><p class="page-sub">Discover once, then assign each site to the right Milepost client.</p></div><a class="btn-ghost" href="clients.php">Back to clients</a></div>
<div class="unifi-account" data-provider-forms>
  <?php if ($flash): ?><p class="unifi-account-note" role="status"><?= e((string)$flash[1]) ?></p><?php endif; ?>
  <?php if (!$ready || !$schemaReady): ?><p class="unifi-account-note">Site Manager setup is waiting for server configuration and the additive database migration.</p><?php endif; ?>
  <section class="unifi-account-card"><div class="provider-heading"><h3>Account connection</h3><span class="provider-status"><?= $account === null ? 'Not connected' : ($recent ? 'Recent saved discovery' : 'Discovery needs review') ?></span></div>
    <p>Use a Site Manager API key with access to the intended UniFi sites. Discovery reads sites only. An account key cannot guarantee detailed Network access to every console.</p>
    <?php if ($account !== null): ?><p class="unifi-account-meta">Last successful discovery: <?= e($account['last_success_at'] ? $account['last_success_at'] . ' UTC' : 'Never verified') ?>. Refresh discovery before using saved counts to assess the network.</p>
      <?php if ($account['failure_code'] !== ''): ?><p class="unifi-account-note" role="status"><strong>Latest discovery failed.</strong> <?= e(unifi_error_message($account['failure_code'])) ?> Saved sites and mappings remain available for review.</p><?php endif; ?>
      <div class="provider-metrics" aria-label="Site mapping summary"><div><strong><?= count($sites) ?></strong><span>Discovered sites</span></div><div><strong><?= $mappedCount ?></strong><span>Mapped to clients</span></div><div><strong><?= count($sites) - $mappedCount ?></strong><span>Need a client</span></div><div><strong><?= $missingCount ?></strong><span>Mapped sites missing</span></div></div>
    <?php else: ?><p class="unifi-account-meta">Connect an account to discover sites. Then review and map each site to its client. No sites are assigned automatically.</p><?php endif; ?>
    <?php if ($ready && $schemaReady): ?>
      <?php if ($account !== null): ?><form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="refresh"><button class="btn-ghost">Refresh discovered sites</button></form><details class="provider-settings"><summary>Replace account key</summary><p class="unifi-account-meta">Verify the replacement key has access to the intended sites. The saved key cannot be displayed.</p><?php endif; ?>
      <form method="post" class="unifi-account-form" autocomplete="off"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="save">
        <label><?= $account === null ? 'API key' : 'Replacement API key' ?><input type="password" name="api_key" required minlength="16" maxlength="2048" autocomplete="new-password" spellcheck="false"></label>
        <button class="btn-primary" type="submit"><?= $account === null ? 'Verify and connect' : 'Verify replacement key' ?></button>
      </form>
      <?php if ($account !== null): ?></details><?php endif; ?>
    <?php endif; ?>
    <p class="unifi-account-meta">Existing client Network connections and their API keys stay in place. Mapping a Site Manager site shows account-level counts; detailed device and client inventory requires that client's verified Network connection.</p>
  </section>
  <?php if ($account !== null): ?><section class="unifi-account-card" data-provider-directory><h3>Review site mappings</h3>
    <p class="unifi-account-meta">Names and counts come from the saved Site Manager check above. Choose a client explicitly; a site can belong to only one client in this tenant.</p>
    <?php if ($sites !== [] || $maps !== []): ?><div class="unifi-account-form" data-provider-filters hidden><label>Search sites or mapped clients<input type="search" data-provider-search autocomplete="off"></label><label>Show<select data-provider-filter><option value="all">All sites</option><option value="unmapped">Need a client</option><option value="mapped">Mapped to a client</option><option value="missing">Missing from discovery</option></select></label><button class="btn-ghost" type="button" data-provider-reset>Clear filters</button></div><p class="unifi-account-meta" data-provider-count role="status"></p><?php endif; ?>
    <div class="unifi-account-list">
      <?php foreach ($sites as $site): $siteId = $site['id']; $clientId = $mapped[$siteId] ?? null; ?>
        <div class="unifi-account-site" data-provider-row data-provider-state="<?= $clientId === null ? 'unmapped' : 'mapped' ?>" data-provider-search-text="<?= e($site['name'] . ' ' . ($clientNames[$clientId ?? 0] ?? '')) ?>"><div class="provider-heading"><h4><?= e($site['name']) ?></h4><span class="provider-status"><?= $clientId === null ? 'Needs a client' : 'Mapped' ?></span></div>
          <p class="unifi-account-meta">Console ending <?= e(substr($site['host_id'], -8)) ?> · Saved site report: <?= $site['counts']['totalDevice'] === null ? 'device count unavailable' : (int)$site['counts']['totalDevice'] . ' devices' ?> · <?= $site['counts']['offlineDevice'] === null ? 'offline count unavailable' : (int)$site['counts']['offlineDevice'] . ' reported offline' ?> · <?= $site['counts']['pendingUpdateDevice'] === null ? 'update count unavailable' : (int)$site['counts']['pendingUpdateDevice'] . ' updates available' ?></p>
          <?php if ($clientId !== null): ?><p>Mapped to <a href="unifi_network.php?id=<?= $clientId ?>"><?= e($clientNames[$clientId] ?? 'Unavailable client') ?></a></p>
            <form method="post" onsubmit="return confirm('Remove this UniFi site mapping?');"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="unmap"><input type="hidden" name="site_id" value="<?= e($siteId) ?>"><button class="btn-ghost">Remove mapping</button></form>
          <?php elseif ($ready && $clients !== []): ?><form method="post" class="unifi-account-form"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="map"><input type="hidden" name="site_id" value="<?= e($siteId) ?>">
            <label>Client for <?= e($site['name']) ?><select name="client_id" required><option value="">Choose a client</option><?php foreach ($clients as $client): ?><option value="<?= (int)$client['id'] ?>"><?= e($client['name']) ?></option><?php endforeach; ?></select></label><button class="btn-primary">Save mapping</button>
          </form><?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if ($sites !== [] && $clients === []): ?><p class="unifi-account-note">No Milepost clients are available to map. <a href="clients.php">Review clients</a>, then return to assign sites.</p><?php endif; ?>
      <?php if ($sites === []): ?><p>No sites were returned. Check key permissions and refresh discovery.</p><?php endif; ?>
      <?php foreach ($maps as $map): if (isset($known[$map['site_id']])) continue; $clientId = (int)$map['client_id']; ?><div class="unifi-account-site" data-provider-row data-provider-state="missing" data-provider-search-text="<?= e($clientNames[$clientId] ?? 'Unavailable client') ?>"><div class="provider-heading"><h4>Previously mapped site unavailable</h4><span class="provider-status">Missing from discovery</span></div><p>Its site is missing from the latest discovery. The mapping is retained for review.</p><p>Mapped client: <?= e($clientNames[$clientId] ?? 'Unavailable client') ?></p><form method="post" onsubmit="return confirm('Remove this UniFi site mapping?');"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="unmap"><input type="hidden" name="site_id" value="<?= e($map['site_id']) ?>"><button class="btn-ghost">Remove mapping</button></form></div><?php endforeach; ?>
    </div>
    <p class="unifi-account-note" data-provider-empty hidden>No sites match these filters. Clear the filters to review all saved sites.</p>
  </section><?php endif; ?>
</div>
<?php
}
