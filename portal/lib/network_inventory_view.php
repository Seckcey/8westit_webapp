<?php
/**
 * The "All devices" page's address and markup (Network phase 3). The page, public/network_inventory.php,
 * lets in only administrators and loads the list (network_inventory.php); this file reads its address and
 * draws it. Every string from a device or a source reaches the page only through e(). Read-only: no
 * form and no action, only links to each device's own record.
 */
declare(strict_types=1);
require_once __DIR__ . '/network_inventory_merge.php';
require_once __DIR__ . '/network_navigation.php';

/** Row types as the list names them (sentence case). */
const MP_NETWORK_INVENTORY_TYPE_LABELS = ['computer' => 'Milepost computer', 'router' => 'Router', 'switch' => 'Switch',
    'access_point' => 'Access point', 'network_device' => 'Network device', 'computer_guess' => 'Computer', 'unknown' => 'Unknown'];

/** The page's own address, with an optional "Seen by" filter. */
function network_inventory_path(int $clientId, string $seenBy = ''): string
{
    return 'network_inventory.php?id=' . $clientId . ($seenBy !== '' ? '&seen=' . rawurlencode($seenBy) : '');
}

/**
 * The page's address: exactly id=<client>, or id=<client>&seen=<one "Seen by" label>, in that order.
 * Like client_dashboard_requested_id(), an encoded, duplicate, extra or out-of-order field is no page.
 * @return array{id:int,seen:string}|null
 */
function network_inventory_request(array $query, ?string $rawQuery = null): ?array
{
    $seen = '';
    if (array_key_exists('seen', $query)) {
        if (!is_string($query['seen']) || !in_array($query['seen'], network_inventory_labels(), true)) return null;
        $seen = $query['seen'];
        unset($query['seen']);
    }
    if (count($query) !== 1 || !is_string($query['id'] ?? null) || preg_match('/^[1-9][0-9]{0,9}$/D', $query['id']) !== 1) return null;
    $id = (int)$query['id'];
    if ($rawQuery !== null && $rawQuery !== substr(network_inventory_path($id, $seen), strlen('network_inventory.php?'))) return null;
    return ['id' => $id, 'seen' => $seen];
}

/** A row's details as [label, words] pairs, in a fixed order. @return list<array{0:string,1:string}> */
function network_inventory_detail_rows(array $row): array
{
    $out = []; $d = is_array($row['details'] ?? null) ? $row['details'] : [];
    $ips = is_array($row['ips'] ?? null) ? $row['ips'] : []; $macs = is_array($row['macs'] ?? null) ? $row['macs'] : [];
    if (count($ips) > 1) $out[] = [count($ips) === 2 ? 'Other address' : 'Other addresses', implode(', ', array_slice($ips, 1))];
    if ($macs !== []) $out[] = [count($macs) === 1 ? 'MAC address' : 'MAC addresses', implode(', ', $macs)];
    $systems = ['windows' => 'Windows', 'windows?' => 'Probably Windows', 'linux/ssh' => 'Linux, or another system with SSH', 'other' => 'Other'];
    $links = ['WIRED' => 'Wired', 'WIRELESS' => 'Wi-Fi', 'VPN' => 'VPN', 'TELEPORT' => 'Teleport'];
    foreach (['os_guess' => 'System (from the scan)', 'open_ports' => 'Open ports', 'vendor' => 'Vendor', 'model' => 'Model',
        'firmware' => 'Firmware', 'update' => 'Updates', 'connection' => 'Connection'] as $key => $label) {
        if (!isset($d[$key]) || !is_string($d[$key]) || $d[$key] === '') continue;
        $value = match ($key) {
            'os_guess' => $systems[$d[$key]] ?? $d[$key],
            'open_ports' => str_replace(',', ', ', $d[$key]),
            'connection' => $links[strtoupper($d[$key])] ?? $d[$key],
            default => $d[$key],
        };
        $out[] = [$label, $value];
    }
    return $out;
}

/** Each "Seen by" source of a row with the address of its own record there ('' when it has none). @return list<array{0:string,1:string}> */
function network_inventory_source_links(array $row, int $clientId): array
{
    $refs = is_array($row['refs'] ?? null) ? $row['refs'] : []; $out = [];
    foreach (is_array($row['sources'] ?? null) ? $row['sources'] : [] as $label) {
        $computer = (int)($refs['computer'][0] ?? 0); $snmp = (int)($refs['snmp'][0] ?? 0);
        $href = match ($label) {
            'Milepost' => $computer > 0 ? 'agent.php?id=' . $computer : '',
            'SNMP' => $snmp > 0 ? 'network_integrations.php?id=' . $clientId . '#network-device-' . $snmp : '',
            'UniFi' => 'unifi_network.php?id=' . $clientId,
            'Scan' => 'network.php?client=' . $clientId,
            default => '',
        };
        $out[] = [(string)$label, $href];
    }
    return $out;
}

/** One device row. A Milepost computer's name opens the computer. */
function render_network_inventory_row(array $row, int $clientId): void
{
    $name = (string)($row['name'] ?? ''); $computer = (int)($row['refs']['computer'][0] ?? 0);
    $ips = is_array($row['ips'] ?? null) ? $row['ips'] : []; $details = network_inventory_detail_rows($row);
    $lastSeen = is_string($row['last_seen'] ?? null) ? substr($row['last_seen'], 0, 16) . ' UTC' : '';
    ?>
        <tr>
          <th scope="row"><?php if ($computer > 0): ?><a href="agent.php?id=<?= $computer ?>"><?= e($name) ?></a><?php elseif (!empty($row['named'])): ?><?= e($name) ?><?php else: ?><span class="muted"><?= e($name) ?></span><?php endif; ?></th>
          <td><span class="tag"><?= e(MP_NETWORK_INVENTORY_TYPE_LABELS[(string)($row['type'] ?? '')] ?? 'Unknown') ?></span></td>
          <td><?php if ($ips === []): ?><span class="muted">No address</span><?php else: ?><?= e((string)$ips[0]) ?><?php endif; ?></td>
          <td><?php if (!empty($row['online'])): ?><span class="tag tag-done">Online</span><?php else: ?><span class="tag">Offline</span>
            <span class="muted small network-inventory-when"><?= $lastSeen === '' ? 'Not seen yet' : 'Last seen ' . e($lastSeen) ?></span><?php endif; ?></td>
          <td><span class="network-inventory-seen"><?php foreach (network_inventory_source_links($row, $clientId) as [$label, $href]): ?><?php if ($href !== ''): ?><a class="tag" href="<?= e($href) ?>"><?= e($label) ?><span class="sr-only"> record of <?= e($name) ?></span></a><?php else: ?><span class="tag"><?= e($label) ?></span><?php endif; ?><?php endforeach; ?></span></td>
          <td><?php if ($details !== []): ?><details class="network-inventory-details"><summary>Show details<span class="sr-only"> of <?= e($name) ?></span></summary><dl class="kv">
            <?php foreach ($details as [$label, $value]): ?><dt><?= e($label) ?></dt><dd><?= e($value) ?></dd><?php endforeach; ?>
          </dl></details><?php endif; ?></td>
        </tr>
    <?php
}

/**
 * The page under the client's row and the Network row: a filter by source with counts, then the list
 * (at most MP_NETWORK_INVENTORY_MAX_ROWS rows, with a note when there are more), or the next step.
 * @param array{rows:list<array>,total:int,all:int,counts:array<string,int>} $list
 */
function render_network_inventory_page(array $client, array $list, string $seen, string $lead, bool $failed = false): void
{
    $id = (int)$client['id']; $rows = is_array($list['rows'] ?? null) ? $list['rows'] : [];
    $all = (int)($list['all'] ?? 0); $total = (int)($list['total'] ?? 0); $counts = is_array($list['counts'] ?? null) ? $list['counts'] : [];
    render_network_navigation($client, 'inventory', true, $lead);
    ?>
    <section class="card network-inventory" aria-labelledby="network-inventory-title">
      <h3 id="network-inventory-title">All devices</h3>
      <p class="muted">Every device Milepost knows on this client's networks: its computers, the LAN scan, SNMP and UniFi. A device that more than one of them sees is shown once. This list only reads; it changes nothing.</p>
      <?php if ($failed): ?>
        <div class="mp-panel is-info" role="status"><div class="mp-panel-title">Milepost could not read this client's devices right now. Try again in a minute.</div></div>
      <?php elseif ($all === 0): ?>
        <div class="mp-empty">Milepost has not seen a device on this client's networks yet. To find them, <a href="unifi_network.php?id=<?= $id ?>">connect UniFi</a>, <a href="network_device_scan.php?id=<?= $id ?>">turn on Device scan</a>, or run a LAN scan from <a href="network.php?client=<?= $id ?>">Found by scan</a>.</div>
      <?php else: ?>
        <nav class="network-inventory-filter" aria-label="Show the devices seen by">
          <a href="<?= e(network_inventory_path($id)) ?>"<?= $seen === '' ? ' aria-current="true"' : '' ?>>All <b><?= e(number_format($all)) ?></b></a>
          <?php foreach (network_inventory_labels() as $label): ?><a href="<?= e(network_inventory_path($id, $label)) ?>"<?= $seen === $label ? ' aria-current="true"' : '' ?>><?= e($label) ?> <b><?= e(number_format((int)($counts[$label] ?? 0))) ?></b></a>
          <?php endforeach; ?>
        </nav>
        <?php if ($rows === []): ?>
          <div class="mp-empty">No device of this client was seen by <?= e($seen) ?>. <a href="<?= e(network_inventory_path($id)) ?>">Show all devices</a></div>
        <?php else: ?>
          <?php if ($total > count($rows)): ?><p class="muted small" role="status">Showing the first <?= e(number_format(count($rows))) ?> of <?= e(number_format($total)) ?> devices.</p><?php endif; ?>
          <div class="network-inventory-scroll"><table class="grid" data-phone="stack">
            <caption class="sr-only">Devices on this client's networks</caption>
            <thead><tr><th scope="col">Name</th><th scope="col">Type</th><th scope="col">Address</th><th scope="col">Status</th><th scope="col">Seen by</th><th scope="col">Details</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $row) if (is_array($row)) render_network_inventory_row($row, $id); ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php
}
