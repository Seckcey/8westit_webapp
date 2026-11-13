<?php
/**
 * The page's background map rebuild (network_map_background_rebuild): the session is released before
 * the response is finished, the rebuild runs with the tenant bound explicitly and only then, a failure
 * never escapes, and a stale map is queued at most once per request. Hermetic: the rebuild and
 * fastcgi_finish_request() are stand-ins.
 *
 *   php portal/tests/network_map_background_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fixture = sys_get_temp_dir() . '/mp-network-map-bg-' . bin2hex(random_bytes(6));
if (!mkdir($fixture . '/lib', 0700, true) || !mkdir($fixture . '/sessions', 0700)) { fwrite(STDERR, "fixture mkdir failed\n"); exit(2); }
register_shutdown_function(static function () use ($fixture): void {
    foreach (array_merge(glob($fixture . '/lib/*') ?: [], glob($fixture . '/sessions/*') ?: []) as $file) @unlink($file);
    @rmdir($fixture . '/lib'); @rmdir($fixture . '/sessions'); @rmdir($fixture);
});
file_put_contents($fixture . '/lib/bootstrap.php', "<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
$portal = dirname(__DIR__);
foreach (['snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php',
    'snmp_health_assignment.php','snmp_interface_history.php','snmp_network_rules.php','snmp_interfaces.php',
    'snmp_lldp_topology.php','snmp_client_secrets.php','snmp_network_topology.php','lan.php','network_map_types.php',
    'network_map_build.php','network_map_sources.php','network_map_store.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $fixture . '/lib/' . $file)) { fwrite(STDERR, "fixture copy failed: $file\n"); exit(2); }
}
require $fixture . '/lib/network_map_store.php';

$pass = 0; $fail = 0;
function nmbg_t(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}

$pdo = new PDO('sqlite::memory:');
ini_set('session.use_cookies', '0');
session_save_path($fixture . '/sessions');
session_start();
$_SESSION['probe'] = 1;
$events = [];
$finish = static function () use (&$events): void { $events[] = ['finish', session_status()]; };
$rebuild = static function (PDO $p, int $tenant, int $client) use (&$events): ?array {
    $events[] = ['rebuild', tenant_bound(), $tenant, $client, session_status()];
    return null;
};
network_map_background_rebuild($pdo, 7, 30, $finish, $rebuild);
nmbg_t('the session is released before the response is finished, so other tabs are not held',
    ($events[0] ?? null) === ['finish', PHP_SESSION_NONE]);
nmbg_t('the rebuild runs after the response, with exactly that tenant bound and the session closed',
    ($events[1] ?? null) === ['rebuild', 7, 7, 30, PHP_SESSION_NONE] && count($events) === 2);
nmbg_t('the tenant is unbound again afterwards', tenant_bound() === null);

$events = [];
$logged = ini_get('error_log');
ini_set('error_log', $fixture . '/sessions/error.log');
$threw = false;
try {
    network_map_background_rebuild($pdo, 7, 30, $finish, static function () use (&$events): array { $events[] = ['rebuild', tenant_bound()]; throw new RuntimeException('secret detail 12345'); });
} catch (Throwable $e) { $threw = true; }
ini_set('error_log', (string)$logged);
$log = (string)@file_get_contents($fixture . '/sessions/error.log');
nmbg_t('a failing background rebuild never escapes, is logged by class only, and leaves no tenant bound',
    !$threw && str_contains($log, 'background rebuild failed: RuntimeException') && !str_contains($log, 'secret detail') && tenant_bound() === null
    && ($events[1] ?? null) === ['rebuild', 7]);

nmbg_t('without PHP-FPM nothing is queued (the cron job refreshes the map)',
    function_exists('fastcgi_finish_request') || network_map_rebuild_after_response($pdo, 7, 30) === false);

echo "\nnetwork map background rebuild: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
