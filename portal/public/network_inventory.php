<?php
/**
 * Administrator-only "All devices" list for one client (Network phase 3): one row per real device,
 * merged from the client's Milepost computers, LAN scan, SNMP devices and saved UniFi inventory.
 * Read-only: a GET page with no form and no action (network_inventory.php reads, the view draws).
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/network_inventory.php';
require_once __DIR__ . '/../lib/network_inventory_view.php';
enforce_https();

$rawQuery = array_key_exists('QUERY_STRING', $_SERVER) ? (string)$_SERVER['QUERY_STRING'] : null;
$request = network_inventory_request($_GET, $rawQuery);
$user = require_admin($request === null ? null : network_inventory_path($request['id'], $request['seen']));

if ($request === null || ($client = client_dashboard_find_client(db(), $request['id'])) === null) {
    http_response_code(404); layout_header('All devices unavailable', $user, false);
    echo '<div class="page-head"><h2>All devices unavailable</h2><a class="btn-ghost" href="clients.php">Back to clients</a></div>';
    echo '<div class="mp-panel is-info" role="status"><div class="mp-panel-title">This client is not available.</div></div>';
    layout_footer(); exit;
}

$clientId = (int)$client['id']; $failed = false;
try {
    $list = network_inventory_for_client(db(), tenant_require(), $clientId, null, $request['seen']);
} catch (Throwable $e) {
    error_log('[milepost] network_inventory read failed for client ' . $clientId . ': ' . get_class($e));
    $list = ['rows' => [], 'total' => 0, 'all' => 0, 'counts' => array_fill_keys(network_inventory_labels(), 0)]; $failed = true;
}
layout_header('All devices - ' . (string)$client['name'], $user, false);
render_network_inventory_page($client, $list, $request['seen'], client_dashboard_lead($user, $client, 'network_integrations.php?id=' . $clientId), $failed);
layout_footer();
