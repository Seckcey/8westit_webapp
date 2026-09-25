<?php
/** Administrator-only, tenant-wide UniFi Site Manager discovery and client mapping. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/unifi_account_store.php';

enforce_https();
$user = require_admin();
header('Cache-Control: no-store, private');
$config = unifi_config(); $ready = unifi_ready($config);
$flash = $_SESSION['unifi_account_flash'] ?? null; unset($_SESSION['unifi_account_flash']);
$schemaReady = true;
try { $account = unifi_account_record(db()); }
catch (PDOException $e) {
    if (($e->errorInfo[0] ?? '') !== '42S02') throw $e;
    $schemaReady = false; $account = null;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    try {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if (!$schemaReady || (!$ready && $action !== 'unmap')) throw new DomainException('UniFi account setup is not enabled on this server.');
        if ($action === 'save') {
            unifi_account_save(db(), (int)$user['id'], unifi_api_key($_POST['api_key'] ?? null), $config);
            $message = 'Account key verified. Review discovered sites and map each one to its Milepost client.';
        } elseif ($action === 'refresh') {
            unifi_account_refresh(db(), $config);
            $message = 'Site Manager discovery refreshed.';
        } elseif ($action === 'map') {
            $clientId = filter_var($_POST['client_id'] ?? 0, FILTER_VALIDATE_INT) ?: 0;
            unifi_account_map(db(), (string)($_POST['site_id'] ?? ''), $clientId, (int)$user['id']);
            $message = 'Site mapped to the selected client. Detailed Network inventory remains a separate connection.';
        } elseif ($action === 'unmap') {
            unifi_account_unmap(db(), (string)($_POST['site_id'] ?? ''));
            $message = 'Site mapping removed. Saved Network connections were not changed.';
        } else throw new DomainException('Unknown action.');
        audit((int)$user['id'], null, 'unifi_account_' . $action, 'tenant#' . tenant_require());
        $_SESSION['unifi_account_flash'] = ['ok', $message];
    } catch (UnifiReadError $e) { $_SESSION['unifi_account_flash'] = ['err', $e->reason === 'access_denied'
        ? 'UniFi denied Site Manager access. Use an account key permitted to list the intended sites.' : unifi_error_message($e->reason)]; }
    catch (DomainException $e) { $_SESSION['unifi_account_flash'] = ['err', $e->getMessage()]; }
    catch (Throwable $e) { $_SESSION['unifi_account_flash'] = ['err', 'The UniFi account change could not be saved.']; }
    if (isset($_POST['api_key']) && is_string($_POST['api_key']) && function_exists('sodium_memzero')) sodium_memzero($_POST['api_key']);
    unset($_POST['api_key']);
    header('Location: unifi_account.php', true, 303); exit;
}
$maps = $schemaReady && $account !== null ? unifi_account_mappings(db()) : [];
$clients = $schemaReady ? unifi_account_clients(db()) : [];
require_once __DIR__ . '/../lib/unifi_account_view.php';
layout_header('UniFi account sites', $user, false);
render_unifi_account($account, $maps, $clients, $ready, $schemaReady, $flash, csrf_token());
layout_footer();
