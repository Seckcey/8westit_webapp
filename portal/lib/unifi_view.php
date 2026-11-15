<?php
declare(strict_types=1);
require_once __DIR__ . '/unifi_network.php';
require_once __DIR__ . '/network_navigation.php';

/** Only a bounded, past observation can be described as recent. */
function unifi_view_recent(?string $checked, string $failure = '', ?int $now = null): bool
{
    $at = $checked ? strtotime($checked . ' UTC') : false;
    $age = ($now ?? time()) - ($at === false ? 0 : $at);
    return $at !== false && $failure === '' && $age >= 0 && $age <= 900;
}

function unifi_view_status(array $row, ?int $now = null): string
{
    if (!(int)$row['is_enabled']) return $row['last_success_at'] ? 'Paused · saved inventory' : 'Ready to set up';
    if (!$row['last_success_at']) return $row['failure_code'] !== '' ? 'Connection needs attention' : 'Waiting for first refresh';
    if (!unifi_view_recent($row['last_success_at'], $row['failure_code'], $now)) return 'Stale · last saved inventory';
    return 'Connected';
}

function render_unifi_hidden(string $csrf, int $id, string $action): void
{
    ?><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="connection_id" value="<?= $id ?>"><input type="hidden" name="action" value="<?= e($action) ?>"><?php
}

/** $lead is the client's crumb and row of tabs (client_dashboard_lead()), drawn above the network head. */
function render_unifi_page(array $client, array $rows, array $sites, array $matches, string $csrf, bool $ready, ?array $flash, array $mappedSites = [], string $lead = ''): void
{
    $clientId = (int)$client['id'];
    ?>
    <link rel="stylesheet" href="assets/css/provider-views.css?v=1">
    <script src="assets/js/provider-views.js?v=1" defer></script>
    <style>
      .unifi-stack{display:grid;grid-template-columns:minmax(0,1fr);min-width:0;gap:20px}.unifi-card{min-width:0;padding:24px;border:1px solid var(--line);border-radius:12px;background:var(--surface)}
      .unifi-head,.unifi-actions{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.unifi-actions{justify-content:flex-start}
      .unifi-meta{color:var(--slate);font-size:.9rem}.unifi-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr));gap:16px;align-items:end;margin:18px 0}
      .unifi-form label{display:grid;gap:7px}.unifi-form input,.unifi-form select{width:100%;padding:10px;box-sizing:border-box}
      .unifi-table{overflow:auto;margin-top:16px}.unifi-table table{width:100%;border-collapse:collapse}.unifi-table th,.unifi-table td{padding:12px;text-align:left;border-bottom:1px solid var(--line)}
      .unifi-status{border-radius:999px;padding:7px 12px;background:var(--surface-2);color:var(--ink);font-size:.85rem}.unifi-note{padding:14px;border-left:3px solid var(--mp-caution-ink);background:var(--mp-caution-bg);color:var(--mp-caution-ink)}
      .unifi-card summary{cursor:pointer;font-weight:600;padding:14px 0}.unifi-card h3{margin:0}.unifi-counts{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin:18px 0}
      .unifi-counts strong{font-size:1.6rem;display:block}.unifi-counts span{font-size:.9rem}.unifi-card code{overflow-wrap:anywhere}.unifi-key{font-family:inherit}
      .unifi-counts span{padding:14px;border:1px solid var(--line);border-radius:9px;background:var(--surface-2)}.unifi-section-title{font-size:1.15rem;margin:6px 0 0}.unifi-attention{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:13px 15px;border-left:3px solid var(--mp-caution-ink);background:var(--mp-caution-bg);color:var(--mp-caution-ink);margin:16px 0}.unifi-attention strong{font-size:1rem}.unifi-subhead{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:20px 0 4px}.unifi-subhead h4{margin:0}.unifi-site-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:12px;margin:16px 0}.unifi-site{padding:16px;border:1px solid var(--line);border-radius:9px}.unifi-site h4{margin:0 0 6px}.unifi-site p{margin:7px 0}.unifi-secondary{margin-top:16px;padding-top:16px;border-top:1px solid var(--line)}.unifi-table td{vertical-align:top}.unifi-table td:first-child{font-weight:600}.unifi-table td:first-child .unifi-meta{font-weight:400}
      @media(max-width:600px){.unifi-card{padding:16px}.unifi-table th,.unifi-table td{padding:10px}.unifi-actions>*{max-width:100%}}
    </style>
    <?php render_network_navigation($client, 'unifi', true, $lead); ?>
    <p><a class="btn-ghost" href="unifi_account.php">Map account sites</a></p>
    <div class="unifi-stack" data-provider-forms>
    <?php if ($flash): ?><p class="unifi-note" role="status"><?= e((string)$flash[1]) ?></p><?php endif; ?>
    <?php if (!$ready): ?><p class="unifi-note">UniFi setup is awaiting server configuration. Saved inventory can still be reviewed.</p><?php endif; ?>
    <?php if ($mappedSites !== []): ?><section class="unifi-card" aria-label="Mapped Site Manager sites"><div class="unifi-subhead"><h3 class="unifi-section-title">Account sites mapped to this client</h3><a href="unifi_account.php">Manage mappings</a></div>
      <p class="unifi-meta">Site Manager counts are from the saved account discovery. Detailed Network devices below come from separate client connections.</p>
      <div class="unifi-site-list"><?php foreach ($mappedSites as $mapped): $site = $mapped['site']; $checked = $mapped['last_success_at']; $fresh = unifi_view_recent($checked, $mapped['failure_code']); ?>
        <div class="unifi-site"><h4><?= e($site['name'] ?? 'Previously mapped site unavailable') ?></h4><p class="unifi-meta"><?= $fresh && $site ? 'Recent account report' : 'Saved report · refresh needed' ?> · <?= e($checked ? $checked . ' UTC' : 'Never checked') ?></p>
          <?php if ($site): ?><p><?= $site['counts']['totalDevice'] === null ? 'Device count unavailable' : (int)$site['counts']['totalDevice'] . ' devices reported' ?> · <?= $site['counts']['offlineDevice'] === null ? 'Offline count unavailable' : (int)$site['counts']['offlineDevice'] . ' reported offline' ?></p><?php else: ?><p>This site is missing from the latest account discovery. Review its mapping.</p><?php endif; ?>
        </div><?php endforeach; ?></div></section><?php endif; ?>
    <?php if ($rows === []): ?><section class="unifi-card"><h3>Detailed Network inventory</h3><p>No client Network connection has been set up. Account site mapping can show saved site counts, while gateways, switches, access points and connected clients require a verified Network connection for this client.</p></section><?php endif; ?>
    <?php foreach ($rows as $row):
        $id = (int)$row['id']; $available = json_decode($row['available_sites_json'], true) ?: [];
        $snapshot = json_decode($row['snapshot_json'] ?? 'null', true) ?: [];
        $devices = $snapshot['devices'] ?? []; $clients = $snapshot['clients'] ?? [];
        $status = unifi_view_status($row); $siteName = '';
        foreach ($available as $site) if ($site['id'] === $row['unifi_site_id']) $siteName = $site['name'];
        $online = count(array_filter($devices, static fn(array $d): bool => $d['state'] === 'ONLINE'));
        $offline = count(array_filter($devices, static fn(array $d): bool => $d['state'] !== 'ONLINE'));
        $updates = count(array_filter($devices, static fn(array $d): bool => $d['update_available']));
    ?>
      <section class="unifi-card" id="unifi-<?= $id ?>">
        <div class="unifi-head"><div><h3><?= e($row['label']) ?></h3><p class="unifi-meta"><?= e($siteName ?: 'No UniFi site selected') ?></p></div><span class="unifi-status"><?= e($status === 'Connected' ? 'Recent saved inventory' : $status) ?></span></div>
        <p class="unifi-meta">Last successful inventory: <?= e($row['last_success_at'] ? $row['last_success_at'] . ' UTC' : 'Not yet verified') ?> · Checks approximately every 5 minutes while monitoring is active.</p>
        <?php if ($row['failure_code'] !== ''): ?><p class="unifi-note"><?= e(unifi_error_message($row['failure_code'])) ?></p><?php endif; ?>
        <?php if ($snapshot && ($offline > 0 || $updates > 0)): ?><div class="unifi-attention"><strong>Review network inventory</strong><span><?= $offline ?> device<?= $offline === 1 ? '' : 's' ?> not reported online · <?= $updates ?> firmware update<?= $updates === 1 ? '' : 's' ?> available<?= $status !== 'Connected' ? ' in the saved inventory' : '' ?></span></div><?php endif; ?>
        <div class="unifi-actions">
          <a class="btn-ghost" href="https://unifi.ui.com/consoles/<?= e(rawurlencode($row['console_id'])) ?>/network" target="_blank" rel="noopener noreferrer">Open in UniFi</a>
          <?php if ((int)$row['is_enabled']): ?>
            <?php if ($ready): ?><form method="post"><?php render_unifi_hidden($csrf, $id, 'refresh'); ?><button class="btn-ghost">Refresh inventory</button></form><?php endif; ?>
          <?php endif; ?>
        </div>
        <?php if (!$snapshot): ?><p class="unifi-note"><strong>No saved inventory yet.</strong> <?= (int)$row['is_enabled'] ? 'A successful refresh is needed before device counts or connectivity can be shown.' : 'Review connection settings, choose the verified site, and start monitoring to collect inventory.' ?></p><?php endif; ?>
        <?php if ($snapshot): ?>
          <div class="unifi-counts"><span><strong><?= count($devices) ?></strong>Network devices</span><span><strong><?= $online ?></strong>Reported online</span><span><strong><?= count($clients) ?></strong>Connected clients</span><span><strong><?= $updates ?></strong>Firmware updates available</span></div>
          <p class="unifi-meta">These are saved counts from the last successful refresh, including when the connection is paused or stale. Gateway connectivity is reported by UniFi; this is not an independent internet test.</p>
          <div class="unifi-subhead"><h4>Network devices</h4><span class="unifi-meta">Open UniFi for changes</span></div>
          <div class="unifi-table unifi-device-table"><table><caption class="sr-only">Network devices</caption><thead><tr><th scope="col">Device</th><th scope="col">Status</th><th scope="col">Address</th><th scope="col">Firmware</th><th scope="col">Saved history</th></tr></thead><tbody>
          <?php foreach ($devices as $device): $snmpId = $matches[$id][$device['mac']] ?? null; ?>
            <tr><td><?= e($device['name'] ?: $device['model']) ?><br><span class="unifi-meta"><?= e($device['model']) ?></span></td>
              <?php $deviceState = strtolower(str_replace('_', ' ', (string)$device['state'])); ?>
              <td data-label="Reported status"><span class="tag <?= $deviceState === 'online' ? 'tag-done' : ($deviceState === 'offline' ? 'tag-error' : '') ?>"><?= e(ucfirst($deviceState)) ?></span></td><td data-label="Address"><?= e($device['ip'] ?: 'Unavailable') ?><br><span class="unifi-meta"><?= e($device['mac']) ?></span></td>
              <td data-label="Firmware"><?= e($device['firmware'] ?: 'Unavailable') ?><?= $device['update_available'] ? '<br><span class="unifi-meta">Update available</span>' : '' ?></td>
              <td data-label="Saved history"><?php if ($snmpId): ?><a href="network_integrations.php?id=<?= $clientId ?>#network-device-<?= (int)$snmpId ?>">SNMP record</a><?php else: ?>No linked SNMP record<?php endif; ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$devices): ?><tr><td colspan="5">UniFi returned no adopted network devices for this site.</td></tr><?php endif; ?>
          </tbody></table></div>
          <details class="unifi-secondary"><summary>Connected clients (<?= count($clients) ?>) · saved inventory</summary><div class="unifi-table unifi-device-table"><table><caption class="sr-only">Connected clients in saved inventory</caption><thead><tr><th scope="col">Name</th><th scope="col">Connection</th><th scope="col">IP address</th><th scope="col">MAC address</th></tr></thead><tbody>
            <?php foreach ($clients as $connected): ?><tr><td><?= e($connected['name']) ?></td><td data-label="Connection"><?= e($connected['type']) ?></td><td data-label="IP address"><?= e($connected['ip'] ?: 'Not reported') ?></td><td data-label="MAC address"><?= e($connected['mac'] ?: 'Not reported') ?></td></tr><?php endforeach; ?>
            <?php if (!$clients): ?><tr><td colspan="4">No connected clients were returned.</td></tr><?php endif; ?>
          </tbody></table></div></details>
          <?php $networks = unifi_networks_block($snapshot['networks'] ?? null, (string)$row['unifi_site_id']);
            $networkProblem = $networks === null ? '' : ($networks['status'] !== 'ok' ? $networks['status'] : $networks['refresh_failure']); ?>
          <details class="unifi-secondary"><summary>Networks (<?= $networks === null ? 0 : count($networks['list']) ?>) · read every hour</summary>
            <?php if ($networks === null): ?><p class="unifi-meta">This site's networks have not been read yet. They are read with the next refresh.</p>
            <?php else: ?>
              <p class="unifi-meta">Last complete read: <?= e($networks['observed_at'] !== null ? $networks['observed_at'] . ' UTC' : 'not yet') ?>. Only private networks are kept.</p>
              <?php if ($networkProblem !== ''): ?><p class="unifi-note"><?= e(unifi_networks_message($networkProblem)) ?></p><?php endif; ?>
              <?php if ($networks['observed_at'] !== null): ?>
              <div class="unifi-table unifi-device-table"><table><caption class="sr-only">Networks in saved inventory</caption><thead><tr><th scope="col">Network</th><th scope="col">VLAN</th><th scope="col">Range</th><th scope="col">State</th></tr></thead><tbody>
                <?php foreach ($networks['list'] as $network): ?><tr><td><?= e($network['name'] !== '' ? $network['name'] : 'Unnamed network') ?></td><td data-label="VLAN"><?= $network['vlan_id'] === null ? 'Not reported' : (int)$network['vlan_id'] ?></td><td data-label="Range"><?= e($network['cidr'] !== '' ? $network['cidr'] : 'No address range in UniFi') ?></td><td data-label="State"><?= $network['enabled'] ? 'On' : 'Turned off in UniFi' ?></td></tr><?php endforeach; ?>
                <?php if ($networks['list'] === []): ?><tr><td colspan="4">UniFi returned no private networks for this site.</td></tr><?php endif; ?>
              </tbody></table></div>
              <?php endif; ?>
            <?php endif; ?>
          </details>
        <?php endif; ?>
          <details class="unifi-secondary"<?= !(int)$row['is_enabled'] ? ' open' : '' ?>><summary>Connection settings for <?= e($row['label']) ?></summary>
        <?php if ($ready): ?>
            <p class="unifi-meta">Console: <code><?= e($row['console_id']) ?></code>. Confirm the selected site belongs to <?= e((string)$client['name']) ?>.</p>
            <form method="post" class="unifi-form"><?php render_unifi_hidden($csrf, $id, 'enable'); ?><input type="hidden" name="revision" value="<?= (int)$row['revision'] ?>">
              <label>UniFi site<select name="unifi_site_id" required><option value="">Choose a verified site</option><?php foreach ($available as $site): ?><option value="<?= e($site['id']) ?>"<?= $site['id'] === $row['unifi_site_id'] ? ' selected' : '' ?>><?= e($site['name'] . ' · ' . $site['reference']) ?></option><?php endforeach; ?></select></label>
              <label>Customer location<select name="local_site_id"><option value="">Customer-wide</option><?php foreach ($sites as $site): ?><option value="<?= (int)$site['id'] ?>"<?= (int)$site['id'] === (int)$row['local_site_id'] ? ' selected' : '' ?>><?= e($site['name']) ?></option><?php endforeach; ?></select></label>
              <button class="btn-primary">Save and start monitoring</button>
            </form>
            <form method="post" class="unifi-form" autocomplete="off"><?php render_unifi_hidden($csrf, $id, 'rotate'); ?>
              <label>Replacement API key<input class="unifi-key" type="password" name="api_key" required minlength="16" maxlength="2048" autocomplete="new-password" spellcheck="false"></label><button class="btn-ghost">Verify replacement key</button>
            </form>
            <p class="unifi-meta">The saved key cannot be displayed. Replacing it pauses monitoring until you confirm the site again.</p>
        <?php endif; ?>
            <div class="unifi-secondary"><h4>Monitoring controls</h4><p class="unifi-meta">Pausing keeps saved inventory. Removing this connection deletes its saved key and inventory; existing SNMP history remains.</p><div class="unifi-actions">
              <?php if ((int)$row['is_enabled']): ?><form method="post"><?php render_unifi_hidden($csrf, $id, 'disable'); ?><button class="btn-ghost">Pause monitoring</button></form><?php endif; ?>
              <form method="post" data-confirm="Remove this UniFi connection?" data-confirm-body="Its saved key and cached UniFi inventory are removed. Existing SNMP history will remain." data-confirm-ok="Remove connection" data-confirm-danger><?php render_unifi_hidden($csrf, $id, 'remove'); ?><button class="btn-ghost">Remove connection</button></form>
            </div></div>
          </details>
      </section>
    <?php endforeach; ?>
    <?php if ($ready): ?>
      <details class="unifi-card"<?= $rows === [] ? ' open' : '' ?>><summary>Add a UniFi connection</summary>
        <p>In <a href="https://unifi.ui.com/settings/api-keys" target="_blank" rel="noopener noreferrer">UniFi API settings</a>, create a key for Network and the customer’s site. Paste it here. Your UniFi account must own the console, or use an organization key with access to it.</p>
        <p class="unifi-meta">Use UniFi OS 5.0.3 or newer and a Network version with the Integration API. Expiring keys need replacement before they expire.</p>
        <form method="post" class="unifi-form" autocomplete="off"><?php render_unifi_hidden($csrf, 0, 'create'); ?>
          <label>Connection name<input name="label" required maxlength="120" placeholder="Main office"></label>
          <label>UniFi console link or ID<input name="console" required maxlength="512" placeholder="https://unifi.ui.com/consoles/…" spellcheck="false"></label>
          <label>API key<input class="unifi-key" type="password" name="api_key" required minlength="16" maxlength="2048" autocomplete="new-password" spellcheck="false"></label>
          <button class="btn-primary">Verify and save key</button>
        </form>
        <p class="unifi-meta">This integration reads inventory only. Network changes remain in UniFi. Camera viewing will be added separately.</p>
      </details>
    <?php endif; ?>
    </div>
    <?php
}
