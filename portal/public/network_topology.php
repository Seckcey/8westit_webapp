<?php
/**
 * JSON: the read-only network diagram model for one client (GET network_topology.php?id=<client>).
 *
 * Session-authed administrators only, exactly like the network page that shows the same inventory
 * (network_integrations.php uses require_admin). The client is resolved through the tenant-scoped
 * client lookup, so another workspace's client, a missing one and a malformed id all answer 404. The
 * model comes from snmp_topology_client_model(): saved devices, resolved LLDP links only, unmanaged
 * neighbours. It never schedules a check or changes anything. Device-supplied strings are cleaned and
 * length-capped there, and remain untrusted text for every consumer.
 *
 * `map` is the client's automatic network map (network_map_store.php): the saved map, shown at once.
 * A client with no map yet gets one built now; a saved map older than 30 minutes is rebuilt after the
 * response has been sent (PHP-FPM) or by the cron job, and not at all while its rebuilds are backing
 * off. Any rebuild writes only the derived map tables, never an edit, a device or a job. If the map
 * cannot be read, `map` is {state: "error"}. `topology` is unchanged for existing consumers.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/snmp_network_topology.php';
require_once __DIR__ . '/../lib/network_map_store.php';
enforce_https();

$user = current_user();
if (!$user) json_err('Unauthorized', 401);
if (($user['role'] ?? '') !== 'admin') json_err('Forbidden', 403);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') json_err('GET required', 405);

$rawQuery = array_key_exists('QUERY_STRING', $_SERVER) ? (string)$_SERVER['QUERY_STRING'] : null;
$clientId = client_dashboard_requested_id($_GET, $rawQuery);
if ($clientId === null) json_err('Not found', 404);
$client = client_dashboard_find_client(db(), $clientId);
if ($client === null) json_err('Not found', 404);
// Release the session lock before the read so this view never blocks another tab.
session_write_close();

$model = snmp_topology_client_model(db(), tenant_require(), $clientId);
// The automatic map is additive: if it cannot be read or built (a lock wait, the size cap, a bad
// row), the answer still carries the diagram model. Tenancy refusals are never swallowed.
try {
    $map = network_map_current(db(), tenant_require(), $clientId, null, true);
} catch (TenantScopeMissing|TenantNotScoped $e) {
    throw $e;
} catch (Throwable $e) {
    error_log('[milepost] network map unavailable for the diagram data: ' . get_class($e));
    $map = ['state' => 'error'];
}
header('Cache-Control: no-store');
json_out([
    'ok' => true,
    'client' => ['id' => $clientId, 'name' => snmp_topology_text((string)($client['name'] ?? ''), 128)],
    'message' => snmp_topology_state_message((string)$model['state'], (bool)$model['link_mapping_on']),
    'topology' => $model,
    'map' => $map,
]);
