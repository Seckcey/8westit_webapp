<?php
/** Page navigation only. Each source retains its own reads, lists and action handlers. */
declare(strict_types=1);

function render_network_navigation(array $client, string $active, bool $isAdmin): void
{
    $id = (int)$client['id'];
    $links = [];
    if ($isAdmin && $id > 0) $links['monitored'] = ['Monitored devices', 'network_integrations.php?id=' . $id];
    $links['scan'] = ['Found by scan', 'network.php?client=' . $id];
    if ($isAdmin && $id > 0) {
        $links['device_scan'] = ['Device scan', 'network_device_scan.php?id=' . $id];
        $links['unifi'] = ['UniFi', 'unifi_network.php?id=' . $id];
        $links['setup'] = ['Setup', 'network_integrations.php?id=' . $id . '#network-how-title'];
    }
    ?>
    <link rel="stylesheet" href="assets/css/network-navigation.css?v=<?= e(defined('MP_ASSET_VER') ? MP_ASSET_VER : '') ?>-network1">
    <div class="page-head network-source-head"><h2>Network: <?= e($client['name']) ?></h2>
      <?php if ($id > 0): ?><a class="btn-ghost" href="client.php?id=<?= $id ?>">Back to client</a><?php else: ?><a class="btn-ghost" href="network.php">All clients</a><?php endif; ?>
    </div>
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
