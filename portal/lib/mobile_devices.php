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

/**
 * The Phones & tablets heading, shared by its two views: Intune devices (mobile_devices.php, admins and
 * technicians) and Google Android (android_devices.php, admins only). Technicians have one view, so no switch.
 */
function mp_phones_tablets_head(string $view, bool $isAdmin): void
{
    $google = $view === 'google';
    ?>
    <div class="page-head" style="flex-wrap:wrap"><div><h2>Phones &amp; tablets</h2><p class="muted"><?= $google
        ? 'Android phones and tablets managed directly through Google&rsquo;s Android Management API. Administrators only.'
        : 'Android phones and tablets, iPhones, iPads and Macs reported by each customer&rsquo;s own Microsoft Intune. Read-only.' ?></p></div>
    <?php if ($isAdmin): ?>
      <nav class="seg" aria-label="Phones and tablets views" style="flex:none">
        <a class="seg-btn<?= $google ? '' : ' is-on' ?>" href="mobile_devices.php"<?= $google ? '' : ' aria-current="page"' ?>>Intune devices</a>
        <a class="seg-btn<?= $google ? ' is-on' : '' ?>" href="android_devices.php"<?= $google ? ' aria-current="page"' : '' ?>>Google Android</a>
      </nav>
    <?php endif ?>
    </div>
    <?php
}

function mp_mobile_tech_render(array $clients, ?array $selected, ?array $inventory): void
{
    $connected = array_values(array_filter($clients, static fn(array $c): bool => $c['binding'] !== null));
    $platformLabel = static fn(string $v): string => match ($v) { 'android'=>'Android', 'ios'=>'iPhone or iPad', 'macos'=>'Mac', default=>'Unknown' };
    $platformCount = static fn(string $v, int $n): string => match ($v) { 'android'=>'Android', 'ios'=>$n === 1 ? 'iPhone or iPad' : 'iPhones or iPads', default=>$n === 1 ? 'Mac' : 'Macs' };
    $ownershipLabel = static fn(string $v): string => match ($v) { 'company'=>'Company', 'personal'=>'Personal', default=>'Unknown' };
    $problem = static fn(string $state): string => match ($state) {
        'connection_unavailable'=>'The protected Intune connection for this customer could not be read. A service administrator needs to check its credential file.',
        'provider_access_required'=>'Microsoft refused access, or the app permission review is missing or revoked. Check the app consent in the customer\'s Microsoft tenant.',
        'provider_busy'=>'Microsoft is limiting requests right now. Try again in a few minutes.',
        'inventory_limit'=>'This customer has more Intune records than this view reads at once (1,000), so no partial list is shown.',
        'customer_changed'=>'This customer\'s connection changed while the list was loading. Reload the page.',
        default=>'Microsoft Intune did not answer in time. Try again shortly.',
    };
    ?>
    <section class="card" aria-labelledby="mobile-customers-title"><h3 id="mobile-customers-title">Connected customers</h3>
    <?php if ($connected === []): ?>
      <div class="mp-panel is-info" role="status"><div class="mp-panel-title">No customer is connected yet</div><p>A customer appears here after the steps under <strong>How to connect a customer</strong> are done and a service administrator records the reviewed connection. Until then Milepost does not contact Microsoft.</p></div>
    <?php else: ?>
      <div class="table-wrap"><table class="grid" data-phone="stack"><thead><tr><th>Customer</th><th></th></tr></thead><tbody>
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
    <?php else:
        $items = $inventory['items'];
        $attention = array_values(array_filter($items, static fn(array $d): bool => $d['compliance'] === 'attention'));
        $unknown = count(array_filter($items, static fn(array $d): bool => !in_array($d['compliance'], ['attention', 'compliant'], true)));
        $byPlatform = array_count_values(array_column($items, 'platform'));
        // Devices that need attention go first; otherwise the inventory order stands (usort is stable).
        usort($items, static fn(array $a, array $b): int => ($a['compliance'] !== 'attention') <=> ($b['compliance'] !== 'attention'));
        $named = array_map(static fn(array $d): string => '<strong>'.e($d['label']).'</strong>', array_slice($attention, 0, 5));
        $more = count($attention) - count($named);
    ?>
      <div class="stat-pills" role="group" aria-label="Device summary">
        <span class="pill"><b><?= count($items) ?></b> <?= count($items) === 1 ? 'device' : 'devices' ?></span>
        <?php foreach (['android', 'ios', 'macos'] as $p): if (($byPlatform[$p] ?? 0) > 0): ?><span class="pill"><b><?= (int)$byPlatform[$p] ?></b> <?= e($platformCount($p, (int)$byPlatform[$p])) ?></span><?php endif; endforeach ?>
        <span class="pill"><b><?= count($attention) ?></b> <?= count($attention) === 1 ? 'needs' : 'need' ?> attention</span>
        <?php if ($unknown > 0): ?><span class="pill"><b><?= $unknown ?></b> compliance unknown</span><?php endif ?>
      </div>
      <?php if ($attention !== []): ?>
      <div class="mp-panel is-warn" role="status"><div class="mp-panel-title"><?= count($attention) === 1 ? '1 device needs attention' : count($attention).' devices need attention' ?></div>
        <p>Intune reports <?= count($attention) === 1 ? 'this device' : 'these devices' ?> as not meeting the customer&rsquo;s compliance policy: <?= implode(', ', $named) ?><?= $more > 0 ? ' and '.$more.' more' : '' ?>. <?= count($attention) === 1 ? 'It is' : 'They are' ?> listed first below. Check the details in the customer&rsquo;s Intune admin center.</p></div>
      <?php endif ?>
      <p class="muted">“Last reported” is the device's last Intune sync. It is not an online/offline indicator. Macs listed here are Intune records; the Milepost Mac agent is listed with computers.</p>
      <div class="table-wrap"><table class="grid" data-phone="stack"><thead><tr><th>Device</th><th>Type</th><th>Ownership</th><th>Compliance</th><th>OS version</th><th>Last reported</th></tr></thead><tbody>
      <?php foreach ($items as $d): ?><tr>
        <td><strong><?= e($d['label']) ?></strong><?php if ($d['hardware'] !== '' && $d['hardware'] !== $d['label']): ?><br><span class="muted small"><?= e($d['hardware']) ?></span><?php endif ?></td>
        <td><?= e($platformLabel($d['platform'])) ?></td>
        <td><?= e($ownershipLabel($d['ownership'])) ?></td>
        <td><?php if ($d['compliance'] === 'attention'): ?><span class="tag tag-sev-warning">Needs attention</span><?php elseif ($d['compliance'] === 'compliant'): ?><span class="tag tag-st-resolved">Compliant</span><?php else: ?>Unknown<?php endif ?></td>
        <td><?= e($d['os_version'] !== '' ? $d['os_version'] : 'Unknown') ?></td>
        <td><?= e($d['last_reported_at'] !== null ? str_replace(['T', 'Z'], [' ', ' UTC'], $d['last_reported_at']) : 'Unknown') ?></td>
      </tr><?php endforeach ?>
      </tbody></table></div>
    <?php endif ?>
    </section>
    <?php endif ?>
    <section class="card" aria-labelledby="mobile-connect-title"><h3 id="mobile-connect-title">How to connect a customer</h3>
      <p class="muted">Each customer connects their own Microsoft Intune. These steps are done once, in the customer&rsquo;s Microsoft 365 tenant.</p>
      <ol>
        <li>Give the people whose devices will be managed an Intune license. Intune Plan 1 is included in Microsoft 365 Business Premium, E3 and E5.</li>
        <li>For Android, connect the customer&rsquo;s Intune to managed Google Play (Intune admin center &rarr; Devices &rarr; Android &rarr; Android enrollment &rarr; Managed Google Play). For iPhones, iPads and Macs, set up the Apple push certificate.</li>
        <li>Create enrollment profiles for the devices the customer has: a work profile for personal Android phones, fully managed for company Android devices, User Enrollment for personal iPhones and iPads, and Automated Device Enrollment for company Apple devices.</li>
        <li>Add a compliance policy (PIN, encryption, minimum OS version). Milepost uses it to show which devices need attention.</li>
        <li>The customer&rsquo;s administrator approves Milepost&rsquo;s read-only app. A service administrator then records the reviewed connection, and the customer appears under <strong>Connected customers</strong>.</li>
      </ol>
    </section>
    <?php
}
