<?php
/**
 * CLI-only, DB-free rendering fixture for network_deploy_confirmation_test.cjs.
 * Renders the actual deployment form and associated per-node submit button,
 * using the actual HTML encoder without loading application bootstrap/config.
 * Optional argv[1] selects a prior network.php for the negative control.
 * Never deploy portal/tests to the web host.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$portal = dirname(__DIR__);
$source = file_get_contents($argv[1] ?? $portal . '/public/network.php');
$bootstrap = file_get_contents($portal . '/lib/bootstrap.php');
if ($source === false || $bootstrap === false
    || !preg_match('/^function e\(string \$s\): string\R\{\R.*?^\}/ms', $bootstrap, $encoder)
    || !preg_match('/<form\b[^>]*class="inline-form lan-deploy-form".*?<\/form>/s', $source, $form)
    || !preg_match('/<button\b(?:(?!<\/button>).)*name="target_node".*?<\/button>/s', $source, $nodeButton)) {
    throw new RuntimeException('Could not find the production encoder/form/node button.');
}
eval($encoder[0]); // Trusted repository source; never the synthetic hostname.
$cases = [
    'ordinary' => 'OFFICE-PC',
    'apostrophe' => "O'Brien-PC",
    'double-quote' => 'PC-"Reception"',
    'backslash' => 'DOMAIN\\OFFICE-PC\\',
    'entities' => 'PC &quot; &#39; &amp; & < >',
    'unicode' => "東京–café–🖥️\u{2028}line\u{2029}end",
    'newlines' => "PC\nsecond line\tend",
    'js-expression' => "' + (window.__hostnameExecuted = true) + '",
    'html-breakout' => '"><img src=x onerror="window.__hostnameExecuted=true"><script>window.__hostnameExecuted=true</script>',
    'empty-fallback' => '',
    'zero-fallback' => '0',
];
$rendered = [];
foreach ($cases as $name => $hostname) {
    $sender = ['id' => 42, 'hostname' => $hostname];
    $formId = 'dep-7-192022';
    $csrf = 'synthetic-csrf-&-"-token';
    $nodeClient = 7;
    $selectedClient = 7;
    $s24 = '192.0.2';
    $depsByClient = [7 => [['id' => 17, 'label' => 'Fixture enrollment', 'site' => 'Test site', 'bundle_rustdesk' => 1]]];
    $credsByClient = [7 => [['id' => 23, 'label' => 'Fixture credential', 'username' => 'TEST\\fixture']]];
    $deployables = [['id' => 31], ['id' => 32]];
    $n = ['id' => 31, 'ip' => '192.0.2.31'];
    ob_start();
    eval('?>' . $form[0] . $nodeButton[0]);
    $rendered[] = ['name' => $name, 'sender' => $hostname ?: 'agent #42', 'html' => ob_get_clean()];
}
echo json_encode($rendered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
