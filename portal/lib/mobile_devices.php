<?php
/** Technician read-only view of the phones, tablets and Macs each customer's own Intune tenant reports. No device actions. */
declare(strict_types=1);
require_once __DIR__.'/intune_management.php';

/** The tenant's clients, each marked connected only when exactly one protected Intune binding owns its suite identity. */
function mp_mobile_tech_clients(array $clients, string $providerSlug, mixed $root): array
{
    $out = [];
    foreach ($clients as $c) {
        $customer = is_string($c['suite_customer_id'] ?? null) ? $c['suite_customer_id'] : '';
        $binding = $customer === '' || $providerSlug === '' ? null
            : mp_intune_binding(['provider_slug'=>$providerSlug, 'customer_id'=>$customer], $root);
        $out[] = ['id'=>(int)$c['id'], 'name'=>(string)$c['name'], 'suite_customer_id'=>$customer, 'binding'=>$binding];
    }
    return $out;
}

/** A complete Intune list or an explicit reason. A failed or partial read never shows a partial list. */
function mp_mobile_tech_inventory(array $binding, string $sourceRoot, ?callable $transport = null): array
{
    try { $items = mp_intune_devices($binding, $sourceRoot, $transport); }
    catch (IntuneUnavailable $e) { return ['state'=>$e->reason, 'items'=>[]]; }
    usort($items, static fn(array $a, array $b): int => [$a['platform'], mb_strtolower($a['label'])] <=> [$b['platform'], mb_strtolower($b['label'])]);
    return ['state'=>'connected', 'items'=>$items];
}

function mp_mobile_tech_render(array $clients, ?array $selected, ?array $inventory): void
{
    $connected = array_values(array_filter($clients, static fn(array $c): bool => $c['binding'] !== null));
    $platformLabel = static fn(string $v): string => match ($v) { 'android'=>'Android', 'ios'=>'iPhone or iPad', 'macos'=>'Mac', default=>'Unknown' };
    $ownershipLabel = static fn(string $v): string => match ($v) { 'company'=>'Company', 'personal'=>'Personal', default=>'Unknown' };
    $complianceLabel = static fn(string $v): string => match ($v) { 'compliant'=>'Compliant', 'attention'=>'Needs attention', default=>'Unknown' };
    $problem = static fn(string $state): string => match ($state) {
        'connection_unavailable'=>'The protected Intune connection for this customer could not be read. A service administrator needs to check its credential file.',
        'provider_access_required'=>'Microsoft refused access, or the app permission review is missing or revoked. Check the app consent in the customer\'s Microsoft tenant.',
        'provider_busy'=>'Microsoft is limiting requests right now. Try again in a few minutes.',
        'inventory_limit'=>'This customer has more Intune records than this view reads at once (1,000), so no partial list is shown.',
        'customer_changed'=>'This customer\'s connection changed while the list was loading. Reload the page.',
        default=>'Microsoft Intune did not answer in time. Try again shortly.',
    };
    ?>
    <div class="page-head"><div><h2>Phones &amp; tablets</h2><p class="muted">Android phones and tablets, iPhones, iPads and Macs reported by each customer's own Microsoft Intune. Read-only.</p></div></div>
    <section class="card" aria-labelledby="mobile-customers-title"><h3 id="mobile-customers-title">Connected customers</h3>
    <?php if ($connected === []): ?>
      <div class="mp-panel is-info" role="status"><div class="mp-panel-title">No customer is connected yet</div><p>A service administrator connects a customer by setting up Intune in that customer's Microsoft 365 tenant, giving Milepost read-only access, and recording the reviewed connection.</p></div>
    <?php else: ?>
      <div class="table-wrap"><table class="grid"><thead><tr><th>Customer</th><th></th></tr></thead><tbody>
      <?php foreach ($connected as $c): ?><tr><td><?= e($c['name']) ?></td><td><a class="btn-sm" href="mobile_devices.php?client=<?= (int)$c['id'] ?>">View devices</a></td></tr><?php endforeach ?>
      </tbody></table></div>
    <?php endif ?>
    <?php $others = count($clients) - count($connected); if ($others > 0): ?><p class="muted small"><?= $others === 1 ? '1 other customer is' : (int)$others.' other customers are' ?> not connected to Intune.</p><?php endif ?>
    </section>
    <?php if ($selected !== null): ?>
    <section class="card" aria-labelledby="mobile-devices-title"><h3 id="mobile-devices-title">Devices for <?= e($selected['name']) ?></h3>
    <?php if ($selected['binding'] === null): ?>
      <div class="mp-panel is-info" role="status"><div class="mp-panel-title">Not connected to Intune</div><p>This customer has no reviewed Intune connection, so Milepost does not contact Microsoft for it.</p></div>
    <?php elseif (($inventory['state'] ?? '') !== 'connected'): ?>
      <div class="mp-panel is-info" role="status"><div class="mp-panel-title">Device list unavailable</div><p><?= e($problem((string)($inventory['state'] ?? ''))) ?></p></div>
    <?php elseif ($inventory['items'] === []): ?>
      <p>Intune reports no phones, tablets or Macs for this customer yet.</p>
    <?php else: ?>
      <p class="muted">“Last reported” is the device's last Intune sync. It is not an online/offline indicator. Macs listed here are Intune records; the Milepost Mac agent is listed with computers.</p>
      <div class="table-wrap"><table class="grid"><thead><tr><th>Device</th><th>Type</th><th>Ownership</th><th>Compliance</th><th>OS version</th><th>Last reported</th></tr></thead><tbody>
      <?php foreach ($inventory['items'] as $d): ?><tr>
        <td><strong><?= e($d['label']) ?></strong><?php if ($d['hardware'] !== '' && $d['hardware'] !== $d['label']): ?><br><span class="muted small"><?= e($d['hardware']) ?></span><?php endif ?></td>
        <td><?= e($platformLabel($d['platform'])) ?></td>
        <td><?= e($ownershipLabel($d['ownership'])) ?></td>
        <td><?= e($complianceLabel($d['compliance'])) ?></td>
        <td><?= e($d['os_version'] !== '' ? $d['os_version'] : 'Unknown') ?></td>
        <td><?= e($d['last_reported_at'] !== null ? str_replace(['T', 'Z'], [' ', ' UTC'], $d['last_reported_at']) : 'Unknown') ?></td>
      </tr><?php endforeach ?>
      </tbody></table></div>
    <?php endif ?>
    </section>
    <?php endif;
}
