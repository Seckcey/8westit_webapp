<?php
/** Hermetic pure tests for SNMP network availability alert gates and transitions. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fixture = sys_get_temp_dir() . '/mp-snmp-network-alerts-' . bin2hex(random_bytes(5));
if (!mkdir($fixture . '/lib', 0700, true)) { fwrite(STDERR, "fixture create failed\n"); exit(2); }
register_shutdown_function(static function () use ($fixture): void {
    foreach (array_reverse(glob($fixture . '/lib/*') ?: []) as $path) @unlink($path);
    @rmdir($fixture . '/lib'); @rmdir($fixture);
});
file_put_contents(
    $fixture . '/lib/bootstrap.php',
    "<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n"
);
foreach (['tenancy.php','snmp_network_alerts.php'] as $file) {
    if (!copy(dirname(__DIR__) . '/lib/' . $file, $fixture . '/lib/' . $file)) {
        fwrite(STDERR, "fixture copy failed\n"); exit(2);
    }
}
require $fixture . '/lib/snmp_network_alerts.php';

$pass = 0; $fail = 0;
function snmp_network_alert_t(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; }
    else { $fail++; echo "FAIL $name\n"; }
}

snmp_network_alert_t(
    'network alert master gate requires two exact booleans',
    snmp_network_alerts_enabled(['alerts_enabled'=>true], ['enabled'=>true])
    && !snmp_network_alerts_enabled([], ['enabled'=>true])
    && !snmp_network_alerts_enabled(['alerts_enabled'=>true], [])
    && !snmp_network_alerts_enabled(['alerts_enabled'=>1], ['enabled'=>true])
    && !snmp_network_alerts_enabled(['alerts_enabled'=>true], ['enabled'=>'true'])
);
$alertSchema=new PDO('sqlite::memory:');
$alertSchema->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$alertAbsent=!snmp_network_alerts_lifecycle_schema_present($alertSchema);
$alertSchema->exec('CREATE TABLE network_alert_policies(id INTEGER PRIMARY KEY)');
$alertPartialRefused=false;
try{snmp_network_alerts_lifecycle_schema_present($alertSchema);}catch(TenantLifecycleInvalid $e){$alertPartialRefused=true;}
$alertSchema->exec('CREATE TABLE network_alerts(id INTEGER PRIMARY KEY)');
$alertSchema->exec('CREATE TABLE network_alert_deliveries(id INTEGER PRIMARY KEY)');
snmp_network_alert_t(
    'retirement schema probe accepts true absence and refuses partial alert families',
    $alertAbsent&&$alertPartialRefused&&snmp_network_alerts_lifecycle_schema_present($alertSchema)
);
snmp_network_alert_t(
    'third miss opens and later misses update one active incident',
    snmp_network_alert_decision('degraded', 'unreachable', false) === 'open'
    && snmp_network_alert_decision('unreachable', 'unreachable', true) === 'update'
    && snmp_network_alert_decision('unreachable', 'unreachable', false) === 'open'
);
snmp_network_alert_t(
    'only reachable evidence resolves an active incident',
    snmp_network_alert_decision('unreachable', 'reachable', true) === 'resolve'
    && snmp_network_alert_decision('degraded', 'reachable', false) === 'none'
    && snmp_network_alert_decision('unreachable', 'degraded', true) === 'none'
);
snmp_network_alert_t(
    'incident message is fixed vocabulary and bounded',
    snmp_network_alert_message(3, 'timeout')
        === 'SNMP device unreachable after 3 consecutive checks (timeout)'
    && !str_contains(snmp_network_alert_message(4, 'not-secret-payload'), 'not-secret-payload')
);
snmp_network_alert_t(
    'webhook targets accept reviewed channels and HTTPS only',
    snmp_network_alert_webhook_target_string(['type'=>'slack','url'=>'https://hooks.example/a'])
        === 'slack|https://hooks.example/a'
    && snmp_network_alert_webhook_target_string(['type'=>'unknown','url'=>'https://example.test/h'])
        === 'generic|https://example.test/h'
    && snmp_network_alert_webhook_target_string(['type'=>'generic','url'=>'http://example.test/h']) === ''
    && snmp_network_alert_webhook_target_string(['type'=>'telegram','token'=>'t','chat_id'=>'c'])
        === 'telegram|t|c'
);

echo "SNMP network alerts: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
