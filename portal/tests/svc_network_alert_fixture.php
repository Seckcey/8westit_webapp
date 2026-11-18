<?php
/** Load the real delivery and admission code with an in-memory settings provider. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);

$networkTestLib = sys_get_temp_dir().'/mp-svc-network-'.bin2hex(random_bytes(8));
if (!mkdir($networkTestLib, 0700)) throw new RuntimeException('Test directory unavailable');
register_shutdown_function(static function () use ($networkTestLib): void {
    foreach (glob($networkTestLib.'/*.php') ?: [] as $file) unlink($file);
    rmdir($networkTestLib);
});
file_put_contents($networkTestLib.'/bootstrap.php', <<<'PHP'
<?php
function cfg(string $key, mixed $default = null): mixed {
    return $GLOBALS['networkTestSettings'][$key] ?? $default;
}
PHP);
foreach (['tenancy','alert_ignore','alert_workflow','svc_notify','snmp_network_alerts','snmp_network_rules',
    'snmp_health_pilot','snmp_health_pilot_stop','snmp_health_monitoring','snmp_polling','snmp_foundation',
    'snmp_collector_contract','capabilities'] as $library) {
    if (!copy(dirname(__DIR__).'/lib/'.$library.'.php', $networkTestLib.'/'.$library.'.php'))
        throw new RuntimeException('Missing fixture dependency '.$library);
}
$networkTestSettings = ['tenancy'=>['mode'=>'pool'], 'svc'=>['enabled'=>true]];
require_once $networkTestLib.'/svc_notify.php';
require_once $networkTestLib.'/snmp_network_rules.php';
require_once $networkTestLib.'/alert_workflow.php';
tenant_bind(1);

function network_ticket_check(bool $condition, string $name): void
{
    if (!$condition) throw new RuntimeException($name);
    echo "ok $name\n";
}
