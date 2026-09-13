<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/bitdefender_workspace_store.php';
require_once __DIR__ . '/../lib/bitdefender_workspace_view.php';

enforce_https();
$user = require_login();
if (!in_array((string)($user['role'] ?? ''), ['admin', 'tech'], true)) {
    http_response_code(403);
    exit('Unavailable');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed');
}
header('Cache-Control: no-store, private');
$query = mp_bd_workspace_query($_GET);
if ($query === null) {
    http_response_code(404);
    exit('Unavailable');
}
$tenantId = tenant_require();
$clientId = $query['client_id'];
$clients = mp_bd_workspace_clients(db());
$client = null;
foreach ($clients as $candidate) {
    if ((int)$candidate['id'] === $clientId) $client = $candidate;
}
if ($clientId > 0 && $client === null) {
    http_response_code(404);
    exit('Unavailable');
}
$agents = mp_bd_workspace_agents(db(), $clientId);
$agentLimitReached = count($agents) > 1000;
$agents = array_slice($agents, 0, 1000);
$clientNames = [];
foreach ($clients as $item) $clientNames[(int)$item['id']] = (string)$item['name'];
$rawConfig = cfg('security_gateway', []);
$rawConfig = is_array($rawConfig) ? $rawConfig : [];
$config = mp_security_gateway_config($rawConfig);
$slug = bd_deploy_tenant_slug(db(), $tenantId);
$connected = $config !== null && $slug !== null && mp_security_gateway_tenant_allowed($slug, $config);
$summaryResult = $connected ? mp_security_gateway_read_summary($slug, $rawConfig) : ['ok' => false];
$summary = $summaryResult['ok'] ? $summaryResult['data'] : null;
$endpointResult = $summary !== null ? mp_security_gateway_read_endpoints($slug, $rawConfig) : ['ok' => false];
$endpoints = $endpointResult['ok'] ? $endpointResult['data'] : null;
$ledgerAvailable = true;
$links = [];
try {
    $links = bd_deploy_ledger_links(db());
} catch (TenantScopeMissing|TenantNotScoped $e) {
    throw $e;
} catch (Throwable $e) {
    $ledgerAvailable = false;
}
if ($endpoints !== null) $endpoints = mp_bd_workspace_links($endpoints, $links, $agents, $tenantId);
$visibleAgents = array_values(array_filter($agents, static fn(array $agent): bool =>
    $clientId === 0 || (int)$agent['client_id'] === $clientId));
$visibleEndpoints = $endpoints === null ? null : mp_bd_workspace_client_endpoints($endpoints, $clientId);
$packages = null;
$deploymentConfig = mp_security_gateway_deploy_config($rawConfig);
$deployEnabled = $deploymentConfig !== null && $slug !== null
    && mp_security_gateway_tenant_allowed($slug, $deploymentConfig);
// The legacy account catalogue has no client-company binding. Never present it as a selected
// client's catalogue. This limitation stays explicit until the customer contract is available.
if ($query['tab'] === 'products' && $deployEnabled && $clientId === 0) {
    $result = mp_security_gateway_read_packages($slug, $rawConfig);
    $packages = $result['ok'] ? $result['data'] : null;
}
$deployments = null;
if ($query['tab'] === 'deployments') {
    try {
        $deployments = mp_bd_workspace_deployments(db(), $clientId);
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        $ledgerAvailable = false;
    }
}
$model = compact('query', 'clientId', 'client', 'clients', 'clientNames', 'visibleAgents',
    'visibleEndpoints', 'summary', 'connected', 'packages', 'deployEnabled', 'deployments',
    'ledgerAvailable', 'agentLimitReached');
layout_header('Bitdefender', $user, false);
mp_bd_workspace_render($model);
layout_footer();
