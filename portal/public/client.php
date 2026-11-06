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
if (($user['role'] ?? '') === 'admin') echo '<p><a class="btn-ghost" href="customer_monitoring.php?id=' . $clientId . '">Customer monitoring setup</a></p>';
if (($user['role'] ?? '') === 'admin') {
    $ownerStatusUrl = mp_managed_customer_web_owner_status_url(db(), tenant_require(), $clientId);
    if ($ownerStatusUrl !== null) {
        echo '<p><a class="btn-ghost" href="' . e($ownerStatusUrl) . '">Review owner invitation in 8 West ID</a>'
            . '<span class="muted small">8 West ID checks your current access to this client. Saving owner intent does not confirm delivery or acceptance.</span></p>';
    }
}
render_client_dashboard_content($client, $groups, $online, $total, $patchActive, ($user['role'] ?? '') === 'admin');
layout_footer();
