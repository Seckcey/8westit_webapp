<?php
/** Page navigation only. Each source retains its own reads, lists and action handlers. */
declare(strict_types=1);

/**
 * The network pages' shared head and their row of network sources. $lead is the client's own crumb and
 * row of tabs (client_dashboard_lead(), with Network marked), for the client's network pages: it leads
 * the page, above this head and this row, and its crumb is the way back to the client, so the head has no
 * Back button of its own. Without a lead the head keeps its Back button.
 *
 * The head is the one page head, mp_page_head() (lib/render.php, which every caller has loaded): the
 * page's one h1, "Network: <client>", with no crumbs of its own (the lead's crumb is the way up).
 */
function render_network_navigation(array $client, string $active, bool $isAdmin, string $lead = ''): void
{
    $id = (int)$client['id'];
    $links = [];
    if ($isAdmin && $id > 0) {
        $links['inventory'] = ['All devices', 'network_inventory.php?id=' . $id];
        $links['monitored'] = ['Monitored devices', 'network_integrations.php?id=' . $id];
    }
    $links['scan'] = ['Found by scan', 'network.php?client=' . $id];
    if ($isAdmin && $id > 0) {
        $links['device_scan'] = ['Device scan', 'network_device_scan.php?id=' . $id];
        $links['unifi'] = ['UniFi', 'unifi_network.php?id=' . $id];
        $links['setup'] = ['Setup', 'network_integrations.php?id=' . $id . '#network-how-title'];
    }
    ?>
    <link rel="stylesheet" href="assets/css/network-navigation.css?v=<?= e(defined('MP_ASSET_VER') ? MP_ASSET_VER : '') ?>-network2">
    <?= $lead ?>
    <?php
    mp_page_head('Network: ' . (string)$client['name'], ['class' => 'network-source-head',
        'actions' => $lead !== '' ? null : static function () use ($id): void {
            if ($id > 0) echo '<a class="btn-ghost" href="client.php?id=', $id, '">Back to client</a>';
            else echo '<a class="btn-ghost" href="network.php">All clients</a>';
        }]);
    ?>
    <nav class="network-source-tabs" aria-label="Network sources">
      <?php foreach ($links as $key => [$label, $href]): ?><a href="<?= e($href) ?>" <?= $key === $active ? 'aria-current="page"' : '' ?>><?= e($label) ?></a><?php endforeach; ?>
    </nav>
    <?php
}

/** Filter the existing scan tree for display without changing any workspace query. */
function network_scan_tree_for_client(array $tree, int $clientId): array
{
    $filtered = [];
    foreach ($tree as $name => $nets) foreach ($nets as $subnet => $nodes) {
        $matches = array_values(array_filter($nodes, static fn($node) => (int)($node['client_id'] ?? 0) === $clientId));
        if ($matches) $filtered[$name][$subnet] = $matches;
    }
    return $filtered;
}
