<?php
/** Administrator-only customer-owned UniFi Network setup and inventory. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/unifi_store.php';
require_once __DIR__ . '/../lib/unifi_view.php';
require_once __DIR__ . '/../lib/unifi_account_store.php';
enforce_https();
$clientId = client_dashboard_requested_id($_GET, array_key_exists('QUERY_STRING', $_SERVER) ? (string)$_SERVER['QUERY_STRING'] : null);
$user = require_admin($clientId === null ? null : 'unifi_network.php?id=' . $clientId);
$client = $clientId === null ? null : client_dashboard_find_client(db(), $clientId);
if ($client === null) {
    http_response_code(404); layout_header('UniFi unavailable', $user, false);
    echo '<p>This customer is unavailable.</p>'; layout_footer(); exit;
}
header('Cache-Control: no-store, private');
$config = unifi_config(); $ready = unifi_ready($config);
$flash = $_SESSION['unifi_flash'] ?? null; unset($_SESSION['unifi_flash']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    try {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if (!$ready && !in_array($action, ['disable', 'remove'], true)) throw new DomainException('UniFi setup is not enabled on this server.');
        $id = filter_var($_POST['connection_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
        if ($action === 'create') {
            $id = unifi_create(db(), $clientId, (int)$user['id'], $_POST, $config);
            $message = 'Key verified and saved. Choose the UniFi site for this customer to start monitoring.';
        } elseif ($action === 'rotate') {
            unifi_rotate(db(), $clientId, $id, unifi_api_key($_POST['api_key'] ?? null), $config);
            $message = 'Replacement key verified and saved. Review the site and start monitoring again.';
        } elseif ($action === 'enable') {
            $localSite = ($_POST['local_site_id'] ?? '') === '' ? null : (filter_var($_POST['local_site_id'], FILTER_VALIDATE_INT) ?: 0);
            unifi_enable(db(), $clientId, $id, is_string($_POST['unifi_site_id'] ?? null) ? $_POST['unifi_site_id'] : '',
                $localSite, filter_var($_POST['revision'] ?? 0, FILTER_VALIDATE_INT) ?: 0);
            $message = 'Read-only monitoring enabled for this customer and UniFi site. The first refresh is queued.';
        } elseif ($action === 'disable') {
            unifi_disable(db(), $clientId, $id); $message = 'Monitoring paused. The last saved inventory is retained.';
        } elseif ($action === 'remove') {
            unifi_remove(db(), $clientId, $id); $message = 'UniFi connection and cached inventory removed. The API key can be revoked in UniFi.';
        } elseif ($action === 'refresh') {
            unifi_queue(db(), $clientId, $id); $message = 'Refresh queued. Reload this page in about a minute.';
        } else throw new DomainException('Unknown action.');
        audit((int)$user['id'], null, 'unifi_' . $action, 'client#' . $clientId . ' connection#' . $id);
        $_SESSION['unifi_flash'] = ['ok', $message];
    } catch (UnifiReadError $e) { $_SESSION['unifi_flash'] = ['err', unifi_error_message($e->reason)]; }
    catch (DomainException $e) { $_SESSION['unifi_flash'] = ['err', $e->getMessage()]; }
    catch (PDOException $e) {
        $_SESSION['unifi_flash'] = ['err', ($e->errorInfo[1] ?? 0) === 1062
            ? 'That UniFi site is already assigned to a customer. Review and remove its existing connection before assigning it to another customer.'
            : 'UniFi setup could not be saved. Contact your administrator.'];
    } catch (Throwable $e) { $_SESSION['unifi_flash'] = ['err', 'UniFi setup could not be saved.']; }
    if (isset($_POST['api_key']) && is_string($_POST['api_key']) && function_exists('sodium_memzero')) sodium_memzero($_POST['api_key']);
    unset($_POST['api_key']);
    header('Location: unifi_network.php?id=' . $clientId); exit;
}
$rows = []; $sites = []; $matches = []; $mappedSites = []; $schemaReady = true;
try {
    $rows = unifi_connections(db(), $clientId); $sites = unifi_local_sites(db(), $clientId);
    foreach ($rows as $row) $matches[(int)$row['id']] = unifi_snmp_matches(db(), $clientId, $row['local_site_id'] === null ? null : (int)$row['local_site_id']);
} catch (PDOException $e) {
    if (($e->errorInfo[0] ?? '') === '42S02') $schemaReady = false;
    else throw $e;
}
try { $mappedSites = unifi_account_client_sites(db(), $clientId); }
catch (PDOException $e) { if (($e->errorInfo[0] ?? '') !== '42S02') throw $e; }
layout_header('UniFi Network - ' . (string)$client['name'], $user, false);
render_unifi_page($client, $rows, $sites, $matches, csrf_token(), $ready && $schemaReady, $flash, $mappedSites,
    client_dashboard_lead($user, $client, 'network_integrations.php?id=' . $clientId));   // the client's row, with Network marked
layout_footer();
