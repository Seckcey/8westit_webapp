<?php
/** Stable authenticated operator deep link for one Milepost client. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/patch.php';
require_once __DIR__ . '/../lib/client_dashboard.php';
require_once __DIR__ . '/../lib/managed_customer_web_onboarding.php';
enforce_https();

$rawQuery = array_key_exists('QUERY_STRING', $_SERVER) ? (string)$_SERVER['QUERY_STRING'] : null;
$clientId = client_dashboard_requested_id($_GET, $rawQuery);
// Shared-client links from other suite apps carry only provider + customer UUID, never a local id.
$customer = $clientId === null ? client_dashboard_requested_customer($_GET, $rawQuery) : null;
$returnTo = $clientId !== null
    ? client_dashboard_return_path($clientId)
    : ($customer === null ? null : client_dashboard_customer_return_path($customer['provider'], $customer['customer_id']));

// Authentication happens before any client lookup or neutral not-found response.
$user = require_login($returnTo);

/** Every invalid, missing, unknown, or deleted client receives the same response. */
function render_client_unavailable(array $user): void
{
    http_response_code(404);
    layout_header('Client unavailable', $user, false);
    render_client_dashboard_unavailable_content();
    layout_footer();
    exit;
}

if ($customer !== null) {
    $clientId = client_dashboard_find_client_id_by_customer(db(), $customer['provider'], $customer['customer_id']);
}
if ($clientId === null) render_client_unavailable($user);

$client = client_dashboard_find_client(db(), $clientId);
if ($client === null) render_client_unavailable($user);

$groups = client_dashboard_group_agents(client_dashboard_find_agents(db(), $clientId), $clientId);
$agentIds = client_dashboard_agent_ids($groups);
$live = rt_enabled() ? rt_presence($agentIds, tenant_effective()) : [];
$remoteReceipts = mp_remote_latest_receipts(db(), tenant_require(), $agentIds);
$patchFleet = patch_fleet($clientId);
$patchActive = !empty($patchFleet);

$total = 0;
$online = 0;
foreach ($groups as &$agents) {
    foreach ($agents as &$agent) {
        $agent['_online'] = agent_is_online_with_presence($agent, $live);
        $agent['_patch'] = $patchFleet[(int)$agent['id']] ?? null;
        $agent['rustdesk_credential_present'] = (int)($agent['rustdesk_credential_present'] ?? 0) === 1;
        $agent['_remote_receipt'] = $remoteReceipts[(int)$agent['id']] ?? null;
        $total++;
        if ($agent['_online']) $online++;
    }
    unset($agent);
}
unset($agents);
layout_header((string)$client['name'], $user, false);
// The client's people are an administrator's. The rule is here, exactly as it was; the page body draws
// the link beside the client's other actions. Its other pages are its tabs, each for the readers its
// link was for (mp_tab_family('client')).
$adminLinks = [];
if (($user['role'] ?? '') === 'admin') $adminLinks['script_run'] = 'script_run_new.php?client=' . $clientId;
if (($user['role'] ?? '') === 'admin') {
    $ownerStatusUrl = mp_managed_customer_web_owner_status_url(db(), tenant_require(), $clientId);
    if ($ownerStatusUrl !== null) $adminLinks['people'] = $ownerStatusUrl;
}
render_client_dashboard_content($client, $groups, $online, $total, $patchActive, client_dashboard_tab_family($user, $clientId), $adminLinks);
if ($total === 0) {
    // A client with a setup link and no computer yet: the same "It didn't show up?" help as the setup
    // page, with the way back to that link. Only the link's row number is read, never the link itself.
    // (The lookup lives in lib/client_dashboard.php, which this page already loads: nothing else is required.)
    $waitingLink = 0;
    try {
        $waitingLink = client_dashboard_waiting_setup_link(db(), $clientId);
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        $waitingLink = 0;   // the help is extra; the client page itself must still open
    }
    if ($waitingLink > 0) {
        $notShowingSystem = 'windows';
        $notShowingHost = (string)(parse_url(rtrim((string)cfg('base_url', ''), '/'), PHP_URL_HOST) ?: 'this Milepost address');
        // Only an administrator may reopen a setup link; a technician gets Add a computer for this client.
        $waitingAction = client_dashboard_waiting_setup_action($clientId, $waitingLink, ($user['role'] ?? '') === 'admin');
        $notShowingFresh = $waitingAction['href'];
        $notShowingWhere = 'Add a computer';   // the installer is on another page: name it
        echo '<link rel="stylesheet" href="assets/css/setup.css?v=' . e(MP_ASSET_VER) . '">';
        echo '<section class="card"><div class="card-head"><h3>Waiting for the first computer</h3>'
            . '<a class="btn-sm btn-ghost" href="' . e($notShowingFresh) . '">' . e($waitingAction['label']) . '</a></div>'
            . '<p class="muted">A setup link is ready for this client and no computer has checked in yet.</p>'
            . '<details class="setup-details setup-not-showing"><summary>It didn’t show up?</summary><div class="setup-details-content">';
        require __DIR__ . '/../resources/views/setup_not_showing.php';
        echo '</div></details></section>';
    }
}
layout_footer();
