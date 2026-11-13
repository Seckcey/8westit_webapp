<?php
/**
 * POST network_map_edit.php: one administrator adjustment to a client's automatic network map.
 *
 * Signed-in administrators only, with the CSRF token, exactly like the network page that shows the
 * map. The client is resolved through the tenant-scoped lookup, so another workspace's client, a
 * missing one and a malformed id are all "Not found". The change itself is validated against the
 * saved map, stored in network_map_edits fenced on the map version the person saw, and audited with
 * the action name and a count only (never a name, note or key).
 *
 * A plain form post redirects back to the map with a message. The layout script sends format=json
 * and gets JSON back.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/network_map_edits_store.php';
require_once __DIR__ . '/../lib/network_map_presentation.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405); header('Allow: POST'); exit('POST required.');
}
$rawClient = $_POST['client_id'] ?? '';
$clientId = is_string($rawClient) && preg_match('/^[1-9][0-9]{0,9}$/D', $rawClient) === 1 ? (int)$rawClient : null;
$json = ($_POST['format'] ?? '') === 'json';
$user = require_admin($clientId === null ? null : network_integrations_return_path($clientId));
csrf_check();

$back = static fn(int $id): string => network_integrations_return_path($id) . '#network-diagram';
$refuse = static function (string $message, int $status) use ($json, $clientId, $back): never {
    if ($json) json_err($message, $status);
    if ($clientId === null || $status === 404) { http_response_code(404); exit('Not found.'); }
    $_SESSION['mp_flash'] = ['err', $message];
    header('Location: ' . $back($clientId)); exit;
};
if ($clientId === null || client_dashboard_find_client(db(), $clientId) === null) $refuse('Not found', 404);

$action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
try {
    $result = network_map_edit_handle(db(), tenant_require(), $clientId, (int)$user['id'], $action, $_POST, null,
        static fn(array $map): array => network_map_layout_positions($map, MP_TOPOLOGY_VIEW_WIDE));
} catch (NetworkMapEditRefused $e) {
    $refuse($e->getMessage(), $e->status);
}
audit((int)$user['id'], null, 'network_map.edit', 'client#' . $clientId . ' action=' . $result['action'] . ' edits=' . (int)$result['written']);
if ($json) json_out(['ok' => true, 'written' => (int)$result['written']]);
$_SESSION['mp_flash'] = ['ok', network_map_edit_done($result['action'])];
header('Location: ' . $back($clientId));
exit;
