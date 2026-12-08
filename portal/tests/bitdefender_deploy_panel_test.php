<?php
declare(strict_types=1);

define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
try {
    require_once __DIR__ . '/../lib/tenancy.php';
} catch (RuntimeException $e) {
    if ($e->getMessage() !== 'configuration unavailable') throw $e;
}
require_once __DIR__ . '/../lib/bitdefender_deploy_panel.php';
require_once __DIR__ . '/../lib/bitdefender_customer_install_view.php';

function panel_check(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException($name);
    echo "PASS  $name\n";
}

// The only table the gate needs is the active tenant registry. A connection to our
// gateway would be queued on this loopback socket, even if the caller swallowed an error.
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, status TEXT)');
$pdo->exec("INSERT INTO tenants VALUES (7, 'north', 'active'), (8, 'south', 'active'), (9, 'north-old', 'suspended')");
$listener = stream_socket_server('tcp://127.0.0.1:0');
if ($listener === false) throw new RuntimeException('Could not open the test gateway listener.');
$gateway = [
    'enabled' => true, 'base_url' => 'https://' . stream_socket_get_name($listener, false),
    'key_id' => 'reader-test', 'hmac_secret' => str_repeat('r', 32), 'tenant_slugs' => ['north', 'north-old'],
    'deploy_enabled' => true, 'deploy_key_id' => 'deploy-test', 'deploy_hmac_secret' => str_repeat('d', 32),
    'timeout_seconds' => 1,
];
$CONFIG = ['tenancy' => ['mode' => 'pool']];
$gate = static fn(int $id, ?array $raw = null): bool =>
    tenant_scope($id, static fn(): bool => bd_deploy_panel_gate_open($pdo, $raw));
panel_check(!$gate(7), 'missing config closes the gate');
$CONFIG['security_gateway'] = $gateway;
panel_check($gate(7), 'the configured active tenant can load the panel');
panel_check(!$gate(7, []), 'explicitly missing deploy config closes the gate');
panel_check(!$gate(8, $gateway), 'a different active tenant is outside the allowlist');
panel_check(!$gate(9, $gateway) && !$gate(10, $gateway), 'inactive and unknown tenant slugs close the gate');
$read = [$listener];
$write = $except = null;
panel_check(stream_select($read, $write, $except, 0) === 0, 'no gate check contacted the gateway');
fclose($listener);

$agent = ['id' => '17', 'client_id' => '23'];
$csrf = 'token<&"';
$packageName = 'Desk <img src=x> & "AV"';
$context = [
    'deployment' => null, 'history' => [], 'customer' => null, 'catalogue_error' => null,
    'eligibility' => ['ok' => true, 'reason' => ''], 'may_request' => true, 'may_review_client' => true,
    'match_choices' => [], 'may_confirm_match' => false,
    'packages' => [
        ['package_ref' => 'pkg_first', 'name' => $packageName, 'warnings' => ['removes_competing_software']],
        ['package_ref' => 'pkg_second', 'name' => 'Server AV', 'warnings' => ['edr_sensor_not_included']],
    ],
];
$render = static fn(array $overrides, ?int $clientId = 23): string =>
    bd_deploy_render_panel(array_replace($context, $overrides), $csrf, array_replace($agent, ['client_id' => $clientId]));
$noControls = static fn(string $html): bool => !str_contains($html, '<form')
    && !str_contains($html, 'pkg_first') && !str_contains($html, 'Server AV');
$formTarget = 'action="agent.php?id=17"';
$token = 'name="csrf" value="token&lt;&amp;&quot;"';

$html = bd_deploy_render_panel(null, $csrf, $agent);
panel_check(str_contains($html, 'Deployment is not available for this computer')
    && str_contains($html, 'href="bitdefender.php"') && $noControls($html), 'closed gate explains where to review the connection');
foreach (['already_protected', 'customer_evidence_unavailable', 'customer_company_not_linked', 'customer_gateway_unavailable', 'no_package_available'] as $reason) {
    $html = $render(['eligibility' => ['ok' => false, 'reason' => $reason]]);
    panel_check(str_contains($html, bd_deploy_reason_text($reason)) && $noControls($html), "$reason shows its reason without packages or a form");
}
$renderInstallation = static function (array $overrides, ?int $clientId = 23) use ($agent, $context): string {
    ob_start();
    try {
        bd_customer_install_render(['clientId' => $clientId, 'client' => ['name' => 'Example client'],
            'installationAgent' => array_replace($agent, ['client_id' => $clientId, 'hostname' => 'TEST-PC', 'display_name' => '', 'os_name' => 'Windows']),
            'installationContext' => array_replace($context, ['provider_endpoint' => null], $overrides)]);
        return (string)ob_get_contents();
    } finally {
        ob_end_clean();
    }
};
foreach ([
    'customer_company_not_linked' => ['This client is not linked to a Bitdefender company, or the link needs review. An admin links it in Protection.',
        'href="bitdefender.php?tab=computers&amp;client_id=23#client-connection"'],
    'no_package_available' => ['Bitdefender has no installation package for this client yet. Create one in GravityZone or in Protection, then refresh.',
        'href="bitdefender.php?tab=products&amp;client_id=23"'],
    'customer_gateway_unavailable' => ['Milepost could not reach Bitdefender for this client right now. Try again shortly.', null],
] as $reason => [$text, $link]) {
    $blocked = ['eligibility' => ['ok' => false, 'reason' => $reason], 'may_request' => false, 'packages' => []];
    foreach ([$render($blocked), $renderInstallation($blocked)] as $html) {
        panel_check(str_contains($html, $text) && !str_contains($html, 'An admin or technician must') && $noControls($html),
            "$reason explains the refusal on the computer and in Protection");
        if ($link !== null) panel_check(str_contains($html, $link), "$reason links to the selected client's fix");
    }
    if ($link !== null) {
        $noAccess = $blocked + ['may_review_client' => false];
        foreach ([$render($noAccess), $renderInstallation($noAccess), $render($blocked, null), $renderInstallation($blocked, null)] as $html) {
            panel_check(str_contains($html, $text) && !str_contains($html, 'href="bitdefender.php?tab='),
                "$reason gives the explanation alone when the client destination is unavailable");
        }
    }
}
foreach (['capability_missing', 'agent_version_unsupported'] as $reason) {
    panel_check(str_contains(bd_deploy_reason_text($reason), 'needs agent 1.25.2 or newer'), "$reason names the supported agent version");
}
panel_check(str_contains($renderInstallation(['may_request' => false]), 'An admin or technician must review an available package'),
    'Protection still explains the role needed for an otherwise available installation');
$html = $render(['catalogue_error' => 'unavailable']);
panel_check(str_contains($html, 'could not read the installation packages') && $noControls($html), 'catalogue failure explains the problem');
$html = $render(['may_request' => false]);
panel_check(str_contains($html, 'An admin or technician must confirm') && $noControls($html), 'a viewer cannot request installation');
$html = $render(['customer' => ['client_id' => 23]]);
panel_check(str_contains($html, 'href="bitdefender.php?tab=computers&amp;client_id=23&amp;agent_id=17#client-installation"')
    && $noControls($html), 'a customer installation links to the right computer in Protection');

$html = $render([]);
$currentPanel = $render(['customer' => ['client_id' => 23], 'current_package_name' => $packageName]);
panel_check(str_contains($currentPanel, 'Current package for this client') && str_contains($currentPanel, e($packageName))
    && !str_contains($currentPanel, $packageName) && !str_contains($currentPanel, 'name="package_ref"'), 'agent panel identifies the current client package beside its review link');
foreach ([$render(['package_preparing' => true]), $renderInstallation(['package_preparing' => true])] as $pending) {
    panel_check(str_contains($pending, 'A new package is being prepared. Until it is ready, the earlier package is still offered.'), 'both install views explain a pending choice');
}
panel_check(str_contains($html, $formTarget) && str_contains($html, $token)
    && str_contains($html, 'name="action" value="bitdefender_deploy"'), 'install posts to the computer with its CSRF token');
panel_check(str_contains($html, 'value="pkg_first"') && str_contains($html, 'value="pkg_second"')
    && str_contains($html, 'Desk &lt;img src=x&gt; &amp; &quot;AV&quot;') && !str_contains($html, $packageName)
    && str_contains($html, 'Server AV'), 'each offered package is present with its escaped name');
panel_check(str_contains($html, bd_deploy_warning_text('removes_competing_software'))
    && str_contains($html, bd_deploy_warning_text('edr_sensor_not_included')), 'the chosen packages retain their warnings');
panel_check(str_contains($html, 'data-cp-confirm="Install Bitdefender on this computer?"')
    && str_contains($html, 'name="confirm"') && str_contains($html, '<code>INSTALL BITDEFENDER</code>'), 'installation asks for both confirmations');

$match = [
    'deployment' => ['state' => 'awaiting_enrollment', 'package_name' => 'Windows AV', 'created_at' => '2026-12-04', 'state_reason' => ''],
    'eligibility' => ['ok' => false, 'reason' => 'deployment_in_flight'],
    'may_request' => false, 'may_confirm_match' => true,
    'match_choices' => [
        ['endpoint_ref' => 'ep_first', 'name' => 'Front desk', 'fqdn' => 'desk.example.test', 'basis' => 'fqdn'],
        ['endpoint_ref' => 'ep_second', 'name' => 'Back desk', 'fqdn' => '', 'basis' => 'name'],
    ],
    'history' => [['occurred_at' => '2026-12-04', 'from_state' => 'installing', 'to_state' => 'awaiting_enrollment',
        'reason_code' => 'ok', 'source' => '<b>reported</b>']],
];
$html = $render($match);
panel_check(substr_count($html, '<form') === 1 && str_contains($html, $formTarget) && str_contains($html, $token)
    && str_contains($html, 'name="action" value="bitdefender_confirm_match"')
    && str_contains($html, 'name="endpoint_ref" value="ep_first"') && str_contains($html, 'name="endpoint_ref" value="ep_second"')
    && str_contains($html, 'desk.example.test'), 'authorized matching presents both candidates and posts to this computer');
panel_check(str_contains($html, 'Deployment history') && str_contains($html, 'installing &rarr; awaiting_enrollment')
    && str_contains($html, '&lt;b&gt;reported&lt;/b&gt;') && !str_contains($html, '<b>reported</b>'), 'history is visible and its text is escaped');
$match['may_confirm_match'] = false;
$html = $render($match);
panel_check(str_contains($html, 'An admin or technician needs to pick') && $noControls($html), 'matching requires the existing role permission');

$placeholder = bd_deploy_render_panel_placeholder(['id' => '17" onclick="bad']);
$error = bd_deploy_render_panel_error();
foreach ([$placeholder, $error] as $card) {
    panel_check(str_contains($card, 'id="bitdefender-deploy"') && str_contains($card, '<h3>Bitdefender protection</h3>')
        && $noControls($card), 'status card keeps its heading and anchor without install controls');
}
panel_check(str_contains($placeholder, 'data-bd-panel-src="agent_bitdefender.php?id=17"') && !str_contains($placeholder, 'onclick')
    && str_contains($placeholder, 'aria-live="polite"') && str_contains($placeholder, 'Checking Bitdefender')
    && preg_match('~<noscript>.*?href="bitdefender\.php".*?</noscript>~s', $placeholder) === 1,
    'placeholder uses an integer id, announces progress and links to Protection without JavaScript');
panel_check(str_contains($error, 'could not check Bitdefender right now') && str_contains(strtolower($error), 'rest of the page is unaffected')
    && str_contains(strtolower($error), 'try again shortly') && !str_contains($error, 'data-bd-panel-src'), 'fragment error gives a safe next step');
echo "BITDEFENDER DEPLOY PANEL TESTS PASSED\n";
