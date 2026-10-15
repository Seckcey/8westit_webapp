<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/bitdefender_workspace.php';
require_once __DIR__ . '/../lib/bitdefender_workspace_view.php';
$passed = 0;
function bd_workspace_check(bool $condition, string $message): void
{
    global $passed;
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
    $passed++;
}
$refA = 'ep_' . str_repeat('a', 32);
$refB = 'ep_' . str_repeat('b', 32);
$endpoints = [
    ['endpoint_ref' => $refA, 'milepost_linked' => false, 'milepost_agent_id' => null, 'name' => 'same-hostname'],
    ['endpoint_ref' => $refB, 'milepost_linked' => false, 'milepost_agent_id' => null, 'name' => 'same-hostname'],
];
$agents = [
    ['id' => 11, 'tenant_id' => 7, 'client_id' => 21, 'is_archived' => 0],
    ['id' => 12, 'tenant_id' => 7, 'client_id' => 22, 'is_archived' => 0],
    ['id' => 13, 'tenant_id' => 8, 'client_id' => 21, 'is_archived' => 0],
    ['id' => 14, 'tenant_id' => 7, 'client_id' => 21, 'is_archived' => 1],
];
$links = [['agent_id' => 11, 'endpoint_ref' => $refA], ['agent_id' => 12, 'endpoint_ref' => $refB]];
$projection = mp_bd_workspace_links($endpoints, $links, $agents, 7);
bd_workspace_check($projection[0]['milepost_linked'] && $projection[0]['milepost_agent_id'] === 11, 'deployment receipt links the right agent');
bd_workspace_check($projection[1]['client_id'] === 22, 'the other customer remains distinct');
bd_workspace_check(count(mp_bd_workspace_client_endpoints($projection, 21)) === 1, 'selected client excludes the other client');
bd_workspace_check(mp_bd_workspace_client_endpoints($projection, 99) === [], 'unknown client never receives another client evidence');
bd_workspace_check(count(mp_bd_workspace_client_endpoints($projection, 0)) === 2, 'all-clients view preserves both reports');
foreach ([13, 14, 999] as $notOwned) {
    $result = mp_bd_workspace_links($endpoints, [['agent_id' => $notOwned, 'endpoint_ref' => $refA]], $agents, 7);
    bd_workspace_check(!$result[0]['milepost_linked'], 'foreign, archived and nonexistent agents cannot be linked: ' . $notOwned);
}
$conflicting = $links;
$conflicting[] = ['agent_id' => 12, 'endpoint_ref' => $refA];
$result = mp_bd_workspace_links($endpoints, $conflicting, $agents, 7);
bd_workspace_check(!$result[0]['milepost_linked'] && $result[0]['mapping_state'] === 'needs_review', 'two agent owners cannot claim one endpoint');
bd_workspace_check(!$result[1]['milepost_linked'], 'one agent cannot claim two provider endpoints');
$partial = mp_bd_workspace_links($endpoints, $conflicting, [$agents[0]], 7);
bd_workspace_check(!$partial[0]['milepost_linked'], 'a filtered agent list cannot hide a conflicting other-client owner');
$providerConflict = $endpoints;
$providerConflict[0]['milepost_linked'] = true;
$providerConflict[0]['milepost_agent_id'] = 12;
$result = mp_bd_workspace_links($providerConflict, $links, $agents, 7);
bd_workspace_check(!$result[0]['milepost_linked'], 'provider and local disagreements remain unresolved');
$same = mp_bd_workspace_links($endpoints, [...$links, ...$links], $agents, 7);
bd_workspace_check($same[0]['milepost_linked'], 'repeated identical receipts do not create a false conflict');
$noGuess = mp_bd_workspace_links($endpoints, [], $agents, 7);
bd_workspace_check(!$noGuess[0]['milepost_linked'] && !$noGuess[1]['milepost_linked'], 'matching names alone never create a link');

bd_workspace_check(mp_bd_workspace_query([]) === ['tab' => 'products', 'client_id' => 0], 'default route');
bd_workspace_check(mp_bd_workspace_query(['tab' => 'billing', 'client_id' => '21'])['client_id'] === 21, 'canonical client selection');
foreach ([['tenant_id' => '8'], ['client_id' => ['21']], ['client_id' => '-1'], ['client_id' => '01'], ['tab' => ['billing']], ['tab' => 'https://bad.example']] as $invalid) {
    bd_workspace_check(mp_bd_workspace_query($invalid) === null, 'invalid or tenant-supplied route rejected');
}
bd_workspace_check(mp_bd_workspace_license(null) === 'Unavailable', 'no device license is inferred');
bd_workspace_check(mp_bd_workspace_license(['detail_state' => 'complete', 'license_state' => 'active']) === 'Active', 'current active device license is displayed');
bd_workspace_check(str_starts_with(mp_bd_workspace_license(['detail_state' => 'stale', 'license_state' => 'active']), 'Stale'), 'stale active license never displays as current');
bd_workspace_check(mp_bd_workspace_license(['detail_state' => 'unavailable', 'license_state' => 'active']) === 'Unavailable', 'unavailable evidence cannot preserve a current active claim');
bd_workspace_check(mp_bd_workspace_protection_text(['detail_state' => 'complete', 'protection_state' => 'agent_current']) === 'Security software current', 'complete protection evidence retains its provider label');
bd_workspace_check(mp_bd_workspace_protection_text(['detail_state' => 'stale', 'protection_state' => 'agent_current']) === 'Report is out of date', 'stale detail cannot advertise current security software');
bd_workspace_check(mp_bd_workspace_protection_text(['detail_state' => 'unavailable', 'protection_state' => 'agent_current']) === 'Protection evidence unavailable', 'unavailable detail cannot advertise current security software');
bd_workspace_check(mp_bd_workspace_protection_text(['detail_state' => 'complete', 'protection_state' => 'unknown']) === 'Status unknown', 'complete detail does not turn an unknown protection state into health');

$now = 1800000000;
$summary = ['usage_status' => ['state' => 'complete'], 'last_source_mode' => 'live', 'usage_month' => '2027-01',
    'sync_health' => ['last_success_at' => gmdate('c', $now - 60), 'stale_after_seconds' => 600],
    'usage_by_product' => ['gravityzone_endpoint_total' => 9, 'gravityzone_msp_secure_plus' => 9, 'unknown_future_product' => 2]];
$usage = mp_bd_workspace_usage($summary, $now);
bd_workspace_check($usage['available'] && count($usage['rows']) === 3, 'complete fresh usage retains every product');
bd_workspace_check($usage['rows'][0]['control_total'], 'aggregate endpoints are explicitly distinguished from chargeable product lines');
bd_workspace_check($usage['rows'][1]['label'] === 'Secure Plus', 'real gateway product code is translated');
bd_workspace_check(str_starts_with($usage['rows'][2]['label'], 'Unmapped'), 'unknown product quantities stay visible');
$mock = $summary; $mock['last_source_mode'] = 'mock';
bd_workspace_check(!mp_bd_workspace_usage($mock, $now)['available'], 'mock evidence cannot become production usage');
$stale = $summary; $stale['usage_status']['state'] = 'stale';
$retained = mp_bd_workspace_usage($stale, $now);
bd_workspace_check(!$retained['available'] && $retained['rows'][1]['quantity'] === 9, 'stale quantities remain reviewable without becoming zero');
bd_workspace_check(!mp_bd_workspace_usage($summary, $now + 1000)['available'], 'elapsed freshness is enforced even if the component still says complete');
$future = $summary; $future['sync_health']['last_success_at'] = gmdate('c', $now + 1000);
bd_workspace_check(!mp_bd_workspace_usage($future, $now)['available'], 'future observations cannot establish current usage');
bd_workspace_check(!mp_bd_workspace_usage(null, $now)['available'], 'missing usage remains unavailable');
bd_workspace_check(mp_bd_workspace_connection(null) === 'Connection unavailable', 'failed transport never claims a connection');
bd_workspace_check(mp_bd_workspace_connection(['configured' => false]) === 'Provider setup incomplete', 'reachable gateway does not imply configured provider');
bd_workspace_check(mp_bd_workspace_connection(['configured' => true, 'enabled' => false]) === 'Provider connection disabled', 'disabled provider remains explicit');
bd_workspace_check(mp_bd_workspace_connection(['configured' => true, 'enabled' => true, 'last_source_mode' => 'mock']) === 'Test connection', 'mock connection cannot claim production');

// Exercise the real view with hostile labels and a selected client: account totals must not be
// rendered as that client's usage, and no checkbox/GET request can create a provider mutation.
if (!function_exists('e')) { function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); } }
$model = ['query' => ['tab' => 'billing'], 'clientId' => 21, 'client' => ['name' => '<script>bad</script>'],
    'clients' => [['id' => 21, 'name' => '<script>bad</script>']], 'clientNames' => [], 'summary' => $summary,
    'connected' => true, 'visibleAgents' => [], 'visibleEndpoints' => [], 'ledgerAvailable' => true,
    'agentLimitReached' => false, 'deployEnabled' => false, 'packages' => null, 'deployments' => null];
ob_start(); mp_bd_workspace_render($model); $html = (string)ob_get_clean();
bd_workspace_check(str_contains($html, '&lt;script&gt;bad&lt;/script&gt;') && !str_contains($html, '<script>bad</script>'), 'client labels cannot inject markup');
bd_workspace_check(str_contains($html, 'Client-level license usage is not connected yet.') && !str_contains($html, 'Reported license slots used'), 'selected client never inherits account license counts');
bd_workspace_check(!str_contains($html, 'method="post"'), 'the initial workspace has no commercial or deployment mutation');
$overviewModel = $model;
$overviewModel['customerInventory'] = true;
$overviewModel['visibleAgents'] = [['id' => 11]];
$overviewModel['client']['id'] = 21;
$overviewModel['visibleEndpoints'] = [
    ['detail_state' => 'complete', 'license_state' => 'active', 'mapping_state' => 'linked', 'protection_state' => 'agent_current'],
    ['detail_state' => 'stale', 'license_state' => 'active', 'mapping_state' => 'needs_review', 'protection_state' => 'unknown'],
];
$overview = mp_bd_workspace_client_overview($overviewModel);
bd_workspace_check($overview['reported'] === 2 && $overview['active_licenses'] === 1 && $overview['needs_review'] === 1, 'client overview counts only complete active license evidence');
bd_workspace_check($overview['without_report'] === 1, 'provider totals alone do not cover a managed computer');
$overviewModel['visibleEndpoints'][0]['milepost_linked'] = true;
$overviewModel['visibleEndpoints'][0]['milepost_agent_id'] = 11;
bd_workspace_check(mp_bd_workspace_client_overview($overviewModel)['without_report'] === 0, 'an explicit link covers the matching managed computer');
$overviewModel['visibleEndpoints'][0]['milepost_agent_id'] = 12;
bd_workspace_check(mp_bd_workspace_client_overview($overviewModel)['without_report'] === 1, 'a link to another computer does not cover this one');
$overviewModel['visibleEndpoints'] = [];
bd_workspace_check(mp_bd_workspace_client_overview($overviewModel)['without_report'] === 1, 'empty provider inventory exposes missing evidence instead of reassuring zero');
ob_start(); mp_bd_workspace_render($overviewModel); $html = (string)ob_get_clean();
bd_workspace_check(str_contains($html, '1 managed computer has no linked provider report. Protection is unknown;'), 'missing provider evidence has an actionable warning in the actual client overview');
bd_workspace_check(!str_contains($html, '>Map clients to Bitdefender<'), 'selected client does not offer a primary action that silently returns to all clients');
$overviewModel['visibleEndpoints'] = null;
bd_workspace_check(mp_bd_workspace_client_overview($overviewModel)['without_report'] === null, 'unavailable provider inventory does not invent a link count');
$overviewModel['summary']['last_source_mode'] = 'mock';
bd_workspace_check(mp_bd_workspace_client_overview($overviewModel)['reported'] === null, 'mock provider data cannot become client protection evidence');
$overviewModel['summary']['last_source_mode'] = 'live';
$overviewModel['customerInventory'] = false;
bd_workspace_check(mp_bd_workspace_client_overview($overviewModel)['reported'] === null, 'account catalogue cannot become selected client evidence');
$directoryModel = $model;
$directoryModel['query'] = ['tab' => 'computers']; $directoryModel['clientId'] = 0;
$directoryModel['client'] = null; $directoryModel['customerVisible'] = true;
$directoryModel['visibleAgents'] = [['id' => 11, 'client_id' => 21, 'display_name' => '',
    'hostname' => 'Customer computer', 'os_name' => 'Windows 11', 'agent_version' => '1.25.2']];
ob_start(); mp_bd_workspace_render($directoryModel); $html = (string)ob_get_clean();
bd_workspace_check(str_contains($html, 'Client report not loaded') && !str_contains($html, 'Not linked'), 'absence from account inventory cannot claim a customer computer is unlinked');
bd_workspace_check(str_contains($html, 'client_id=21&amp;agent_id=11#client-installation') && str_contains($html, 'Open client report'), 'all-clients computer routes to its own customer evidence before installation');
$directoryModel['visibleEndpoints'] = [['milepost_linked' => true, 'milepost_agent_id' => 11,
    'endpoint_ref' => $refA, 'protection_state' => 'agent_current', 'detail_state' => 'stale']];
ob_start(); mp_bd_workspace_render($directoryModel); $html = (string)ob_get_clean();
bd_workspace_check(str_contains($html, 'Report is out of date') && !str_contains($html, 'Security software current'), 'computer table cannot relabel stale details as current protection');

// The actual replacement section: three named POST forms only, a blank OLD choice, no form while off.
if (!function_exists('csrf_token')) { function csrf_token(): string { return str_repeat('a', 64); } }
$replacementContext = ['may_request' => true, 'packages' => [['package_ref' => 'pkg_' . str_repeat('c', 32), 'name' => '<b>AV</b>']]];
$replacementModel = ['installationReview' => str_repeat('b', 48), 'installationReplacement' => ['enabled' => true, 'step' => null,
    'candidates' => [['agent_id' => 11, 'name' => '<script>old</script>']]]];
$render = static function (array $model, array $context): string { ob_start(); bd_customer_replacement_render($model, $context); return (string)ob_get_clean(); };
$html = $render($replacementModel, $replacementContext);
bd_workspace_check(substr_count($html, 'method="post"') === 1 && str_contains($html, 'name="action" value="replacement_propose"')
    && str_contains($html, '<option value="" selected>Choose the computer this one replaces</option>') && str_contains($html, 'name="replaces_agent_id" required')
    && str_contains($html, '&lt;script&gt;old&lt;/script&gt;') && !str_contains($html, '<script>old</script>'),
    'the proposal form starts with a blank OLD choice and escapes computer names');
foreach (['proposed' => 'replacement_install', 'prepared' => 'replacement_install', 'job_created' => 'replacement_finalize'] as $state => $action) {
    $model = $replacementModel; $model['installationReplacement']['step'] = ['step_ref' => str_repeat('6', 32), 'state' => $state, 'from_agent_id' => 11];
    $html = $render($model, $replacementContext);
    bd_workspace_check(substr_count($html, 'method="post"') === 1 && str_contains($html, 'name="action" value="' . $action . '"')
        && str_contains($html, 'name="step_ref" value="' . str_repeat('6', 32) . '"') && !str_contains($html, 'replacement_propose'),
        'a ' . $state . ' step offers exactly its next named action');
}
foreach (['completed', 'withdrawn'] as $state) {
    $model = $replacementModel; $model['installationReplacement']['step'] = ['step_ref' => str_repeat('6', 32), 'state' => $state, 'from_agent_id' => 11];
    bd_workspace_check(!str_contains($render($model, $replacementContext), 'method="post"'), 'a ' . $state . ' step offers no action');
}
$model = $replacementModel; $model['installationReplacement']['enabled'] = false; $model['installationReplacement']['step'] = ['step_ref' => str_repeat('6', 32),
    'state' => 'proposed', 'from_agent_id' => 11];
bd_workspace_check(!str_contains($render($model, $replacementContext), 'replacement_install'), 'replacement admission off: no INSTALL form for a recorded step');
$model['installationReplacement']['step'] = null;
bd_workspace_check($render($model, $replacementContext) === '', 'replacement admission off and no step: no section at all');
echo "BITDEFENDER WORKSPACE TESTS PASSED ($passed checks)\n";
