<?php
/** Pure tests for default-off, exact-device, bounded LLDP topology snapshots. */
declare(strict_types=1);

$fixture = sys_get_temp_dir() . '/mp-snmp-lldp-' . bin2hex(random_bytes(6));
if (!mkdir($fixture . '/lib', 0700, true)) { fwrite(STDERR, "fixture mkdir failed\n"); exit(2); }
file_put_contents($fixture . '/lib/bootstrap.php', "<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
$portal = dirname(__DIR__);
foreach (['snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php',
    'snmp_health_assignment.php','snmp_interface_history.php','snmp_network_rules.php','snmp_interfaces.php','snmp_lldp_topology.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $fixture . '/lib/' . $file)) {
        fwrite(STDERR, "fixture copy failed\n"); exit(2);
    }
}
require $fixture . '/lib/snmp_lldp_topology.php';

$pass = 0; $fail = 0;
function snmp_lldp_t(string $name, bool $ok): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok $name\n"; }
    else { $fail++; echo "FAIL $name\n"; }
}
function snmp_lldp_report(array $replace = []): array
{
    $base = [
        'kind' => MP_SNMP_LLDP_REPORT_KIND,
        'run_id' => 41,
        'profile_id' => 7,
        'device_id' => 11,
        'generation' => 3,
        'lease_token' => str_repeat('a', 43),
        'status' => 'completed',
        'failure_code' => 'none',
        'sys_uptime_ticks' => 190000,
        'remote_table_change_ticks' => 180000,
        'local_chassis_id_subtype' => 4,
        'local_chassis_id_hex' => '001122aabbcc',
        'is_truncated' => false,
        'neighbors' => [[
            'local_port_num' => 17,
            'local_port_id_subtype' => 5,
            'local_port_id_hex' => '65746830',
            'local_port_desc' => 'Uplink',
            'remote_chassis_id_subtype' => 4,
            'remote_chassis_id_hex' => 'aabbccddeeff',
            'remote_port_id_subtype' => 5,
            'remote_port_id_hex' => '706f727431',
            'remote_port_desc' => 'Port 1',
            'remote_system_name' => 'Core Switch',
            'remote_system_desc' => 'Managed switch',
            'remote_capabilities_supported' => '14',
            'remote_capabilities_enabled' => '14',
        ]],
    ];
    return array_replace($base, $replace);
}

$key = base64_encode(str_repeat('L', 32));
$clock = new DateTimeImmutable('2026-08-15T12:00:00Z');
$window = [
    'kind' => MP_SNMP_HEALTH_PILOT_KIND,
    'status' => 'active',
    'tenant_id' => 1,
    'client_id' => 2,
    'agent_id' => 3,
    'duration_hours' => 24,
    'started_at' => '2026-08-15T11:00:00Z',
    'expires_at' => '2026-08-16T11:00:00Z',
    'targets' => [[
        'profile_id' => 7,
        'collector_id' => 8,
        'device_id' => 11,
        'ip' => '192.168.0.51',
        'credential_id' => 9,
        'protocol_version' => 'v3',
        'security_level' => 'auth_priv',
        'auth_protocol' => 'sha256',
        'privacy_protocol' => 'aes128',
        'polling_interval_sec' => 300,
    ]],
];
$on = [
    'polling_enabled' => true,
    'interfaces_enabled' => false,
    'lldp_topology_enabled' => true,
    'discovery_enabled' => false,
    'allow_v2c' => false,
    'credential_master_key_b64' => $key,
];
snmp_lldp_t('LLDP runtime requires the exact default-off gate, recurring v3 posture, key and live pilot',
    snmp_lldp_runtime_ready($on, null, $window, $clock)
    && !snmp_lldp_runtime_ready(array_replace($on, ['lldp_topology_enabled' => 1]), null, $window, $clock)
    && !snmp_lldp_runtime_ready(array_replace($on, ['lldp_topology_enabled' => 'true']), null, $window, $clock)
    && !snmp_lldp_runtime_ready(array_replace($on, ['discovery_enabled' => true]), null, $window, $clock)
    && !snmp_lldp_runtime_ready(array_replace($on, ['allow_v2c' => true]), null, $window, $clock)
    && !snmp_lldp_runtime_ready(array_replace($on, ['credential_master_key_b64' => '']), null, $window, $clock)
    && !snmp_lldp_runtime_ready($on, null, $window, new DateTimeImmutable('2026-08-16T11:00:00Z')));

$schema = new PDO('sqlite::memory:');
$schema->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$absent = !snmp_lldp_lifecycle_schema_present($schema) && !snmp_lldp_schema_available($schema);
$schema->exec('CREATE TABLE network_lldp_runs(id INTEGER PRIMARY KEY)');
$partialRefused = false;
try { snmp_lldp_lifecycle_schema_present($schema); } catch (TenantLifecycleInvalid $e) { $partialRefused = true; }
$schema->exec('CREATE TABLE network_lldp_neighbors(id INTEGER PRIMARY KEY)');
snmp_lldp_t('lifecycle probe accepts true absence, refuses partial LLDP schema, and recognizes both tables',
    $absent && $partialRefused && snmp_lldp_lifecycle_schema_present($schema)
    && snmp_lldp_schema_available($schema));

snmp_lldp_t('assignment target is exactly one saved private-address device',
    snmp_lldp_target_sanitize(['device_id' => 11, 'ip' => '192.168.0.51'])
        === ['device_id' => 11, 'ip' => '192.168.0.51']
    && snmp_lldp_target_sanitize(['device_id' => 11, 'ip' => '8.8.8.8']) === null
    && snmp_lldp_target_sanitize(['device_id' => 11, 'ip' => '192.168.0.51', 'oid' => '1.3.6']) === null);

$agent = [
    'is_archived' => 0,
    'os_name' => 'Microsoft Windows 11',
    'agent_version' => '1.21.0',
    'last_seen_at' => '2026-08-15 12:00:00',
    'capabilities_json' => '["snmp_collector","snmp_lldp_topology"]',
];
snmp_lldp_t('current Windows collector needs the base and dedicated LLDP capabilities',
    snmp_lldp_agent_supported($agent)
    && snmp_lldp_agent_supported(array_replace($agent, ['agent_version' => '1.26.24']))
    && !snmp_lldp_agent_supported(array_replace($agent, ['agent_version' => '1.20.0']))
    && !snmp_lldp_agent_supported(array_replace($agent, ['capabilities_json' => '["snmp_collector"]']))
    && !snmp_lldp_agent_supported(array_replace($agent, ['capabilities_json' => '["snmp_lldp_topology"]'])));

$valid = snmp_lldp_report_sanitize(snmp_lldp_report());
snmp_lldp_t('completed report accepts one exact bounded neighbor and computes a stable server key',
    is_array($valid) && count($valid['neighbors']) === 1
    && preg_match('/^[0-9a-f]{64}$/D', $valid['neighbors'][0]['neighbor_key']) === 1
    && $valid['neighbors'][0]['local_port_num'] === 17);

$empty = snmp_lldp_report_sanitize(snmp_lldp_report(['neighbors' => []]));
snmp_lldp_t('a complete zero-neighbor snapshot is truthful and valid',
    is_array($empty) && $empty['status'] === 'completed' && $empty['neighbors'] === []);

$failed = snmp_lldp_report_sanitize(snmp_lldp_report([
    'status' => 'failed',
    'failure_code' => 'unsupported',
    'sys_uptime_ticks' => null,
    'remote_table_change_ticks' => null,
    'local_chassis_id_subtype' => null,
    'local_chassis_id_hex' => '',
    'neighbors' => [],
]));
snmp_lldp_t('unsupported MIB is terminal evidence without a partial topology snapshot', is_array($failed));

$bad = snmp_lldp_report(); $bad['neighbors'][0]['local_port_num'] = '17';
$extra = snmp_lldp_report(); $extra['neighbors'][0]['if_index'] = 17;
$upper = snmp_lldp_report(); $upper['neighbors'][0]['remote_chassis_id_hex'] = 'AABBCCDDEEFF';
$truncated = snmp_lldp_report(['is_truncated' => true]);
$overflow = snmp_lldp_report(['remote_table_change_ticks' => 4294967296]);
$wrongCaps = snmp_lldp_report(); $wrongCaps['neighbors'][0]['remote_capabilities_enabled'] = '0014';
snmp_lldp_t('report refuses raw types, extra fields, uppercase hex, truncation, overflow and wide capability masks',
    snmp_lldp_report_sanitize($bad) === null
    && snmp_lldp_report_sanitize($extra) === null
    && snmp_lldp_report_sanitize($upper) === null
    && snmp_lldp_report_sanitize($truncated) === null
    && snmp_lldp_report_sanitize($overflow) === null
    && snmp_lldp_report_sanitize($wrongCaps) === null);

$duplicate = snmp_lldp_report(); $duplicate['neighbors'][] = $duplicate['neighbors'][0];
snmp_lldp_t('duplicate stable neighbor identities are refused rather than silently collapsed',
    snmp_lldp_report_sanitize($duplicate) === null);

$sameToken = snmp_lldp_report_sanitize(array_replace(snmp_lldp_report(), ['lease_token' => str_repeat('b', 43)]));
$changed = snmp_lldp_report(); $changed['neighbors'][0]['remote_port_id_hex'] = '706f727432';
$changed = snmp_lldp_report_sanitize($changed);
snmp_lldp_t('canonical replay hash omits the lease token but detects topology drift',
    snmp_lldp_report_fingerprint($valid) === snmp_lldp_report_fingerprint($sameToken)
    && snmp_lldp_report_fingerprint($valid) !== snmp_lldp_report_fingerprint($changed));

snmp_lldp_t('identifier decoding is exact UTF-8 text and rejects controls',
    snmp_lldp_identifier_text('65746830') === 'eth0'
    && snmp_lldp_identifier_text('6574680030') === null
    && snmp_lldp_identifier_text('ff') === null);

$migration = file_get_contents($portal . '/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql');
snmp_lldp_t('migration is exactly two additive zero-row tables with bounded snapshot invariants',
    is_string($migration) && preg_match_all('/^CREATE TABLE IF NOT EXISTS /m', $migration) === 2
    && preg_match('/^\s*(?:INSERT|UPDATE|DELETE|ALTER|DROP)\b/im', preg_replace('~/\*.*?\*/~s', '', $migration)) !== 1
    && str_contains($migration, 'neighbor_count BETWEEN 0 AND 256')
    && str_contains($migration, 'local_port_num BETWEEN 1 AND 4096')
    && str_contains($migration, 'fk_netlldpneighbor_run'));

$claimApi = file_get_contents($portal . '/public/api/snmp_collector.php');
$reportApi = file_get_contents($portal . '/public/api/snmp_report.php');
$pilotLib = file_get_contents($portal . '/lib/snmp_health_pilot.php');
$rollup = file_get_contents($portal . '/cron/snmp_health_rollup.php');
$contract = file_get_contents($portal . '/lib/snmp_collector_contract.php');
snmp_lldp_t('collector priority is credential test then health then interface then LLDP then discovery',
    is_string($claimApi)
    && strpos($claimApi, 'snmp_credential_test_claim') < strpos($claimApi, 'snmp_health_claim')
    && strpos($claimApi, 'snmp_health_claim') < strpos($claimApi, 'snmp_interface_claim')
    && strpos($claimApi, 'snmp_interface_claim') < strpos($claimApi, 'snmp_lldp_claim')
    && strpos($claimApi, 'snmp_lldp_claim') < strpos($claimApi, 'snmp_collector_claim'));
snmp_lldp_t('report, generic release/reclaim, pilot stop and retention are LLDP-aware',
    is_string($reportApi) && str_contains($reportApi, 'MP_SNMP_LLDP_REPORT_KIND')
    && is_string($contract) && substr_count($contract, 'snmp_collector_lldp_runs_available') >= 3
    && is_string($pilotLib) && str_contains($pilotLib, "'no_lldp_work'")
    && str_contains($pilotLib, "'lldp_runs_cancelled'")
    && is_string($rollup) && str_contains($rollup, 'snmp_lldp_close_stale_runs')
    && str_contains($rollup, 'snmp_lldp_prune_runs'));


/* The server-side LLDP renewal cap must not silently disappear (the DB test is not the only guard). */
$capWindow = ['kind' => MP_SNMP_HEALTH_MONITORING_KIND, 'status' => 'active', 'tenant_id' => 1, 'client_id' => 1,
    'agent_id' => 10, 'duration_hours' => null, 'started_at' => '2026-08-14T11:00:00Z', 'expires_at' => null,
    'targets' => [['profile_id' => 2, 'collector_id' => 3, 'device_id' => 1, 'ip' => '192.168.0.145', 'credential_id' => 7,
        'protocol_version' => 'v3', 'security_level' => 'auth_priv', 'auth_protocol' => 'sha1',
        'privacy_protocol' => 'aes128', 'polling_interval_sec' => 300]],
    'admission_id' => str_repeat('a', 32), 'lldp_device_ids' => [1]];
$capAcq = new DateTimeImmutable('2026-08-20T00:00:00Z');
$capExpiry = static fn(int $after, int $step): ?string => snmp_lldp_lease_expiry(
    $capWindow, $capAcq->modify('+' . $after . ' seconds'), $capAcq, $step)?->format('H:i:s');
snmp_lldp_t('an LLDP lease never outlives 300 seconds from its claim, whatever the lease step',
    MP_SNMP_LLDP_MAX_LEASE_SEC === 300 && snmp_health_pilot_window_sanitize($capWindow) !== null
    && $capExpiry(10, 180) === '00:03:10' && $capExpiry(250, 180) === '00:05:00' && $capExpiry(299, 600) === '00:05:00'
    && $capExpiry(300, 180) === null && $capExpiry(900, 600) === null
    && snmp_lldp_window_admits($capWindow, 1) && !snmp_lldp_window_admits($capWindow, 2)
    && !snmp_interface_window_admits($capWindow, 1));
$lldpLib = file_get_contents($portal . '/lib/snmp_lldp_topology.php');
$lldpRenew = substr($lldpLib, strpos($lldpLib, 'function snmp_lldp_renew('),
    strpos($lldpLib, 'function snmp_lldp_release(') - strpos($lldpLib, 'function snmp_lldp_renew('));
snmp_lldp_t('LLDP renewal derives its expiry only from the capped helper and the claim time',
    str_contains($lldpRenew, 'lease_acquired_at') && str_contains($lldpRenew, 'snmp_lldp_lease_expiry(')
    && !str_contains($lldpRenew, "\$clock->modify('+' . \$settings['collector_lease_sec']"));

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST) as $item) {
    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
}
rmdir($fixture);
echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
