<?php
/**
 * Executed MySQL 8 proof for exact-device SNMP health assignment, leases and ingestion.
 *
 * The test creates and drops only an explicitly named throwaway schema. It opens no network
 * socket and uses fixed fixture credentials which never leave the process.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$pass = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');
if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES'
    || preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base) !== 1) {
    fwrite(STDERR, "SNMP health DB test requires the explicit throwaway test DB environment\n");
    exit(2);
}

$schema = $base . '_snmp_health_runtime';
if (preg_match('/^[a-zA-Z0-9_]+$/', $schema) !== 1 || strlen($schema) > 64) {
    fwrite(STDERR, "derived SNMP health test schema is unsafe\n");
    exit(2);
}
$quotedSchema = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0;
$fails = 0;

function snmp_health_db_t(string $name, bool $ok): void
{
    global $passes, $fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name\n"; }
}

function snmp_health_db_throws(callable $operation): bool
{
    try { $operation(); }
    catch (Throwable $e) { return true; }
    return false;
}

/** @param list<array<string,mixed>> $results */
function snmp_health_db_report(array $material, array $lease, array $results): array
{
    $reachable = count(array_filter(
        $results,
        static fn(array $result): bool => ($result['status'] ?? '') === 'reachable'
    ));
    $attempted = count($results);
    $status = $reachable === $attempted ? 'completed' : ($reachable > 0 ? 'partial' : 'failed');
    return [
        'kind' => MP_SNMP_HEALTH_REPORT_KIND,
        'run_id' => (int)$material['run_id'],
        'profile_id' => (int)$lease['profile_id'],
        'generation' => (int)$lease['generation'],
        'lease_token' => (string)$lease['lease_token'],
        'status' => $status,
        'targets_attempted' => $attempted,
        'targets_reachable' => $reachable,
        'is_truncated' => false,
        'results' => $results,
    ];
}

/** @param list<array{device_id:int,ip:string}> $targets */
function snmp_health_db_success_results(array $targets, int $uptimeBase = 1000): array
{
    $results = [];
    foreach ($targets as $index => $target) {
        $results[] = [
            'device_id' => $target['device_id'],
            'ip' => $target['ip'],
            'status' => 'reachable',
            'failure_code' => 'none',
            'sys_uptime_ticks' => $uptimeBase + $index,
            'response_ms' => 10 + $index,
        ];
    }
    return $results;
}

/** @param list<array{device_id:int,ip:string}> $targets */
function snmp_health_db_failure_results(array $targets, string $failure = 'timeout'): array
{
    $results = [];
    foreach ($targets as $target) {
        $results[] = [
            'device_id' => $target['device_id'],
            'ip' => $target['ip'],
            'status' => 'failed',
            'failure_code' => $failure,
            'sys_uptime_ticks' => null,
            'response_ms' => null,
        ];
    }
    return $results;
}

$tmpParent = realpath(sys_get_temp_dir());
$tmpPrefix = 'mp-snmp-health-db-';
if ($tmpParent === false) { fwrite(STDERR, "no temporary directory\n"); exit(2); }
$fixtureRoot = $tmpParent . DIRECTORY_SEPARATOR . $tmpPrefix . bin2hex(random_bytes(9));
$cleanup = static function (string $dir) use ($tmpParent, $tmpPrefix): void {
    if ($dir === '' || is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0
        || strncmp(basename($realN), $tmpPrefix, strlen($tmpPrefix)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $path = $item->getPathname();
        if (is_link($path) || $item->isFile()) @unlink($path);
        elseif ($item->isDir()) @rmdir($path);
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($cleanup, $fixtureRoot): void {
    $cleanup($fixtureRoot);
});

try {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_CASE => PDO::CASE_LOWER,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $admin = new PDO($serverDsn, $user, $pass, $options);
    $admin->exec("DROP DATABASE IF EXISTS $quotedSchema");
    $admin->exec("CREATE DATABASE $quotedSchema CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $pass, $options);
    $pdo->exec("SET time_zone = '+00:00'");

    $pdo->exec("CREATE TABLE tenants(
        id INT UNSIGNED NOT NULL,
        status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active',
        PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    $pdo->exec('CREATE TABLE users(
        id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients(
        id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites(
        id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec("CREATE TABLE agents(
        id INT UNSIGNED NOT NULL,
        tenant_id INT UNSIGNED NOT NULL,
        client_id INT UNSIGNED NULL,
        site_id INT UNSIGNED NULL,
        is_archived TINYINT(1) NOT NULL DEFAULT 0,
        os_name VARCHAR(128) NOT NULL DEFAULT '',
        agent_version VARCHAR(32) NOT NULL DEFAULT '',
        last_seen_at DATETIME NULL,
        capabilities_json TEXT NULL,
        PRIMARY KEY(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

    define('MP_SNMP_APPLIER_PURE_TESTS', true);
    require_once dirname(__DIR__, 2) . '/tools/deploy/apply_snmp_foundation_migration.php';
    foreach ([
        dirname(__DIR__) . '/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql',
        dirname(__DIR__) . '/db/migrations/2026-08-14_phase7_3_snmp_health_monitoring.sql',
        dirname(__DIR__) . '/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql',
        dirname(__DIR__) . '/db/migrations/2026-08-14_phase7_3_snmp_network_alerts.sql',
        dirname(__DIR__) . '/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql',
    ] as $migrationPath) {
        $sql = file_get_contents($migrationPath);
        if (!is_string($sql)) throw new RuntimeException('SNMP migration fixture is unreadable');
        $normalized = str_replace(["\r\n", "\r"], "\n", $sql);
        $statements = mp_snmp_split_statements(mp_snmp_exec_section($normalized));
        foreach ($statements as $statement) $pdo->exec($statement);
    }

    if (!@mkdir($fixtureRoot . '/portal/lib', 0700, true)
        || !@mkdir($fixtureRoot . '/portal/config', 0700, true)) {
        throw new RuntimeException('SNMP health fixture directory creation failed');
    }
    $portal = dirname(__DIR__);
    foreach ([
        'bootstrap.php', 'snmp_foundation.php', 'tenancy.php', 'capabilities.php',
        'snmp_collector_contract.php', 'snmp_polling.php', 'snmp_network_alerts.php',
        'snmp_health_monitoring.php',
        'snmp_health_pilot_stop.php', 'snmp_health_pilot.php', 'snmp_health_assignment.php',
        'snmp_interface_history.php', 'snmp_network_rules.php', 'snmp_interfaces.php', 'snmp_lldp_topology.php',
    ] as $file) {
        if (!@copy($portal . '/lib/' . $file, $fixtureRoot . '/portal/lib/' . $file)) {
            throw new RuntimeException("SNMP health fixture copy failed: $file");
        }
    }

    $master = str_repeat('H', 32);
    $baseSettings = [
        'allow_v2c' => false,
        'max_profile_hosts' => 4096,
        'collector_lease_sec' => 600,
        'collector_stale_after_sec' => 900,
        'credential_master_key_b64' => base64_encode($master),
    ];
    $pollOnly = $baseSettings + ['discovery_enabled'=>false, 'polling_enabled'=>true];
    $pollAlertsOn = array_replace($pollOnly, ['alerts_enabled'=>true]);
    $discoveryOnly = $baseSettings + ['discovery_enabled'=>true, 'polling_enabled'=>false];
    $bothOff = $baseSettings + ['discovery_enabled'=>false, 'polling_enabled'=>false];
    $bothOn = $baseSettings + ['discovery_enabled'=>true, 'polling_enabled'=>true];
    $v2cDrift = array_replace($pollOnly, ['allow_v2c'=>true]);
    $alertEngineOn = ['enabled'=>true];
    $alertEngineOff = ['enabled'=>false];
    $config = [
        'db' => ['host'=>$host, 'port'=>$port, 'name'=>$schema, 'user'=>$user, 'pass'=>$pass, 'charset'=>'utf8mb4'],
        'network_snmp' => $bothOff,
        'alerts' => [
            'enabled'=>true,
            'email_to'=>['snmp-alert-test@example.invalid'],
            'webhooks'=>[],
        ],
    ];
    if (file_put_contents(
        $fixtureRoot . '/portal/config/config.php',
        "<?php\nreturn " . var_export($config, true) . ";\n"
    ) === false) throw new RuntimeException('SNMP health fixture config failed');
    require_once $fixtureRoot . '/portal/lib/snmp_health_assignment.php';
    $clock = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+10 seconds');
    $pilotStarted=$clock->modify('-1 hour');$pilotExpires=$pilotStarted->modify('+24 hours');
    $pilotState=['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>11,'agent_id'=>102,
        'duration_hours'=>24,'started_at'=>$pilotStarted->format('Y-m-d\TH:i:s\Z'),
        'expires_at'=>$pilotExpires->format('Y-m-d\TH:i:s\Z'),'targets'=>[
            ['profile_id'=>100,'collector_id'=>2,'device_id'=>1001,'ip'=>'192.168.0.51','credential_id'=>10,
                'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha256','privacy_protocol'=>'aes128',
                'polling_interval_sec'=>30],
            ['profile_id'=>101,'collector_id'=>4,'device_id'=>1002,'ip'=>'192.168.0.145','credential_id'=>10,
                'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha256','privacy_protocol'=>'aes128',
                'polling_interval_sec'=>30],
        ]];
    snmp_health_db_t('full schema plus the polling gate and key make health runtime ready',
        snmp_health_runtime_ready($pollOnly,$pdo,$pilotState,$clock)
        &&!snmp_health_runtime_ready(array_replace($pollOnly,['credential_master_key_b64'=>'']),$pdo,$pilotState,$clock)
        &&!snmp_health_runtime_ready($discoveryOnly,$pdo,$pilotState,$clock)
        &&!snmp_health_runtime_ready($bothOn,$pdo,$pilotState,$clock)
        &&!snmp_health_runtime_ready($v2cDrift,$pdo,$pilotState,$clock));

    $pdo->exec("INSERT INTO tenants(id,status) VALUES(1,'active'),(2,'active')");
    $pdo->exec('INSERT INTO users(id,tenant_id) VALUES(1,1),(2,2)');
    $pdo->exec('INSERT INTO clients(id,tenant_id) VALUES(11,1),(21,2)');
    $pdo->exec('INSERT INTO sites(id,client_id) VALUES(111,11),(211,21)');

    $seenAt = snmp_collector_db_time($clock);
    $agents = $pdo->prepare("INSERT INTO agents
        (id,tenant_id,client_id,site_id,is_archived,os_name,agent_version,last_seen_at,capabilities_json)
        VALUES(?,?,?,?,0,'Microsoft Windows 11',?,?,?)");
    $agents->execute([101,1,11,111,'1.17.1',$seenAt,'["snmp_collector"]']);
    $agents->execute([102,1,11,111,'1.21.0',$seenAt,'["snmp_collector"]']);
    $agents->execute([201,2,21,211,'1.21.0',$seenAt,'["snmp_collector"]']);

    $sealed1 = snmp_secret_encrypt(
        json_encode([
            'auth_secret' => implode('-', ['fixture', 'auth', 'one']),
            'privacy_secret' => implode('-', ['fixture', 'privacy', 'one']),
        ], JSON_THROW_ON_ERROR),
        $master, 1, 11, 'v3', 1
    );
    $sealed2 = snmp_secret_encrypt(
        json_encode([
            'auth_secret' => implode('-', ['fixture', 'auth', 'two']),
            'privacy_secret' => implode('-', ['fixture', 'privacy', 'two']),
        ], JSON_THROW_ON_ERROR),
        $master, 2, 21, 'v3', 1
    );
    $credential = $pdo->prepare("INSERT INTO network_credentials
        (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,
         privacy_protocol,secret_enc,key_version,is_active)
        VALUES(?,?,?,?,'v3','auth_priv','health_ro','sha256','aes128',?,1,1)");
    $credential->execute([10,1,11,'tenant-one-health',$sealed1]);
    $credential->execute([20,2,21,'tenant-two-health',$sealed2]);
    $pdo->exec("INSERT INTO network_scan_profiles
        (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,
         discovery_interval_min,polling_interval_sec,max_hosts,is_enabled)
        VALUES
        (100,1,11,111,10,'tenant-one-profile',JSON_ARRAY('192.168.0.51/32'),'v3_only',360,30,1,1),
        (101,1,11,111,10,'tenant-one-profile-two',JSON_ARRAY('192.168.0.145/32'),'v3_only',360,30,1,1),
        (102,1,11,111,10,'tenant-one-noise',JSON_ARRAY('192.168.0.0/24'),'v3_only',360,30,256,1),
        (200,2,21,211,20,'tenant-two-profile',JSON_ARRAY('192.168.0.0/24'),'v3_only',360,30,256,1)");
    $pdo->exec("INSERT INTO network_collectors
        (tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled) VALUES
        (1,100,101,'primary',1,0),
        (1,100,102,'standby',2,1),
        (1,101,101,'primary',1,0),
        (1,101,102,'standby',2,1),
        (2,200,201,'primary',1,1)");

    $device = $pdo->prepare("INSERT INTO network_devices
        (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,
         sys_name,device_status)
        VALUES(?,?,?,?,?,?,'provisional_ip',?,?)");
    $device->execute([1001,1,11,111,100,str_repeat('1',64),'ap-one','discovered']);
    $device->execute([1002,1,11,111,101,str_repeat('2',64),'ap-two','discovered']);
    $device->execute([1003,1,11,111,102,str_repeat('3',64),'public-fixture','discovered']);
    $device->execute([1004,1,11,111,100,str_repeat('4',64),'retired-fixture','retired']);
    $device->execute([2001,2,21,211,200,str_repeat('5',64),'foreign-ap','discovered']);
    $device->execute([1005,1,11,111,102,str_repeat('6',64),'duplicate-ip-a','discovered']);
    $device->execute([1006,1,11,111,102,str_repeat('7',64),'duplicate-ip-b','discovered']);
    $address = $pdo->prepare("INSERT INTO network_device_addresses
        (tenant_id,device_id,ip_address,prefix_length,is_primary) VALUES(?,?,?,?,?)");
    $address->execute([1,1001,'192.168.0.51',32,1]);
    $address->execute([1,1001,'192.168.0.52',32,0]);
    $address->execute([1,1002,'192.168.0.145',32,1]);
    $address->execute([1,1003,'8.8.8.8',32,1]);
    $address->execute([1,1004,'192.168.0.200',32,1]);
    $address->execute([2,2001,'192.168.0.145',32,1]);
    $address->execute([1,1005,'192.168.0.199',32,1]);
    $address->execute([1,1006,'192.168.0.199',32,1]);
    $pdo->exec("UPDATE network_devices SET last_seen_at='2026-08-01 12:00:00'
        WHERE tenant_id=1 AND id IN (1001,1002)");

    snmp_health_db_t('discovery claim stays disabled when only health polling is enabled',
        snmp_collector_claim($pdo, 102, $clock, $pollOnly)['status'] === 'disabled');
    snmp_health_db_t('health claim stays disabled when only discovery is enabled',
        snmp_health_claim($pdo, 102, $clock, $discoveryOnly,$pilotState)['status'] === 'disabled');
    snmp_health_db_t('health claim fails closed when discovery or SNMPv2c drifts on',
        snmp_health_claim($pdo, 102, $clock, $bothOn,$pilotState)['status'] === 'disabled'
        && snmp_health_claim($pdo, 102, $clock, $v2cDrift,$pilotState)['status'] === 'disabled');
    snmp_health_db_t('the old discovery primary is not accepted as a health collector',
        snmp_health_claim($pdo, 101, $clock, $pollOnly,$pilotState)['status'] === 'unsupported');

    $tenantTwoTargets = snmp_health_due_targets($pdo, 2, 21, 200, $clock);
    snmp_health_db_t('due-device lookup stays inside its explicit tenant',
        $tenantTwoTargets === [['device_id'=>2001,'ip'=>'192.168.0.145']]);
    snmp_health_db_t('public and ambiguous duplicate addresses are skipped without blocking exact pilot devices',
        snmp_health_due_targets($pdo,1,11,100,$clock) === [['device_id'=>1001,'ip'=>'192.168.0.51']]
        && snmp_health_due_targets($pdo,1,11,101,$clock) === [['device_id'=>1002,'ip'=>'192.168.0.145']]
        && snmp_health_due_targets($pdo,1,11,102,$clock) === []);

    $singlePilotState=array_replace($pilotState,['targets'=>[$pilotState['targets'][0]]]);
    $pdo->exec('UPDATE network_scan_profiles SET polling_interval_sec=31 WHERE tenant_id=1 AND id=100');
    $intervalDriftClaim=snmp_health_claim($pdo,102,$clock,$pollOnly,$singlePilotState);
    $pdo->exec('UPDATE network_scan_profiles SET polling_interval_sec=30 WHERE tenant_id=1 AND id=100');
    $pdo->exec("UPDATE network_credentials SET auth_protocol='sha1' WHERE tenant_id=1 AND id=10");
    $securityDriftClaim=snmp_health_claim($pdo,102,$clock,$pollOnly,$pilotState);
    $pdo->exec("UPDATE network_credentials SET auth_protocol='sha256' WHERE tenant_id=1 AND id=10");
    snmp_health_db_t('claim refuses polling cadence or credential-security drift from the persistent contract',
        ($intervalDriftClaim['status']??'')==='no_assignment'&&($securityDriftClaim['status']??'')==='no_assignment');

    $staleScheduled=snmp_collector_db_time($clock->modify('-5 minutes'));
    $staleStarted=snmp_collector_db_time($clock->modify('-4 minutes'));
    $staleObserved=snmp_collector_db_time($clock->modify('-3 minutes'));
    $staleFinished=snmp_collector_db_time($clock->modify('-2 minutes'));
    $seedStrandedProfileWork=static function(
        int$tenantId,int$profileId,int$deviceId,int$agentId,string$reportHash,string$macAddress
    )use($pdo,$staleScheduled,$staleStarted,$staleObserved,$staleFinished):array{
        $discovery=$pdo->prepare("INSERT INTO network_scan_runs
            (tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at)
            VALUES(?,?,?,'running',?,?)");
        $discovery->execute([$tenantId,$profileId,$agentId,$staleScheduled,$staleStarted]);
        $discoveryRunId=(int)$pdo->lastInsertId();
        $health=$pdo->prepare("INSERT INTO network_poll_runs
            (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
            VALUES(?,?,?,7,'running',?,?)");
        $health->execute([$tenantId,$profileId,$agentId,$staleScheduled,$staleStarted]);
        $healthRunId=(int)$pdo->lastInsertId();
        $completed=$pdo->prepare("INSERT INTO network_interface_runs
            (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,
             interface_count,sys_uptime_ticks,report_hash,scheduled_at,started_at,observed_at,finished_at)
            VALUES(?,?,?,?,6,'completed',1,1000,?,?,?,?,?)");
        $completed->execute([$tenantId,$profileId,$deviceId,$agentId,$reportHash,
            $staleScheduled,$staleStarted,$staleObserved,$staleFinished]);
        $completedRunId=(int)$pdo->lastInsertId();
        $running=$pdo->prepare("INSERT INTO network_interface_runs
            (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
            VALUES(?,?,?,?,7,'running',?,?)");
        $running->execute([$tenantId,$profileId,$deviceId,$agentId,$staleScheduled,$staleStarted]);
        $interfaceRunId=(int)$pdo->lastInsertId();
        $lldp=$pdo->prepare("INSERT INTO network_lldp_runs
            (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
            VALUES(?,?,?,?,7,'running',?,?)");
        $lldp->execute([$tenantId,$profileId,$deviceId,$agentId,$staleScheduled,$staleStarted]);
        $lldpRunId=(int)$pdo->lastInsertId();
        $interface=$pdo->prepare("INSERT INTO network_interfaces
            (tenant_id,device_id,if_index,last_interface_run_id,if_name,if_descr,if_alias,if_type,
             admin_status,oper_status,high_speed_mbps,mac_address,in_octets,out_octets,
             counter_discontinuity_ticks,sys_uptime_ticks,
             counter_observed_at,rate_state,in_bps,out_bps,is_present,last_seen_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,'up','up',?,?,?,?,?,?,?,'current',?,?,1,?,?)");
        $interface->execute([$tenantId,$deviceId,1,$completedRunId,'Ethernet 1','fixture interface','uplink',6,
            1000,$macAddress,1000000,2000000,500,1000,$staleObserved,8000,16000,$staleObserved,$staleFinished]);
        return['discovery'=>$discoveryRunId,'health'=>$healthRunId,'interface'=>$interfaceRunId,'lldp'=>$lldpRunId];
    };
    $tenantOneStranded=$seedStrandedProfileWork(1,100,1001,101,str_repeat('c',64),'001122334455');
    $tenantTwoStranded=$seedStrandedProfileWork(2,200,2001,201,str_repeat('d',64),'00aabbccddee');
    $expiredLease=$pdo->prepare("UPDATE network_scan_profiles
        SET lease_owner_agent_id=101,lease_token_hash=?,lease_generation=7,
            lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=?
        WHERE tenant_id=1 AND id=100");
    $expiredLease->execute([str_repeat('e',64),snmp_collector_db_time($clock->modify('-10 minutes')),
        $staleFinished,snmp_collector_db_time($clock->modify('-1 second'))]);

    $firstClaim = snmp_health_claim($pdo, 102, $clock, $pollOnly,$pilotState);
    $firstLease = $firstClaim['lease'] ?? [];
    $expectedTargets = [['device_id'=>1001,'ip'=>'192.168.0.51']];
    snmp_health_db_t('the exact enabled pilot collector receives the assignment',
        ($firstClaim['status'] ?? '') === 'assigned'
        && ($firstLease['collector_role'] ?? '') === 'standby'
        && ($firstLease['operation'] ?? '') === 'health_poll'
        && (int)($firstLease['generation'] ?? 0) === 8);
    snmp_health_db_t('assignment contains only saved private primary addresses, never the profile CIDR',
        ($firstLease['targets'] ?? null) === $expectedTargets
        && !in_array('192.168.0.0/24', array_column($firstLease['targets'] ?? [], 'ip'), true));
    $tenantOneInterfaceRun=$pdo->query("SELECT run_status,failure_code,interface_count,sys_uptime_ticks,
            report_hash,observed_at,started_at,finished_at
        FROM network_interface_runs WHERE tenant_id=1 AND id=".(int)$tenantOneStranded['interface'])->fetch();
    $tenantOneInterface=$pdo->query("SELECT rate_state,in_bps,out_bps
        FROM network_interfaces WHERE tenant_id=1 AND device_id=1001 AND if_index=1")->fetch();
    $tenantOneDiscovery=$pdo->query("SELECT run_status,failure_code,hosts_attempted,hosts_reachable,
            devices_identified,is_truncated,started_at,finished_at
        FROM network_scan_runs WHERE tenant_id=1 AND id=".(int)$tenantOneStranded['discovery'])->fetch();
    $tenantOneHealth=$pdo->query("SELECT run_status,failure_code,targets_attempted,targets_reachable,
            targets_failed,is_truncated,started_at,finished_at
        FROM network_poll_runs WHERE tenant_id=1 AND id=".(int)$tenantOneStranded['health'])->fetch();
    $tenantOneLldp=$pdo->query("SELECT run_status,failure_code,neighbor_count,sys_uptime_ticks,
            remote_table_change_ticks,local_chassis_subtype,local_chassis_id_hex,report_hash,
            observed_at,started_at,finished_at
        FROM network_lldp_runs WHERE tenant_id=1 AND id=".(int)$tenantOneStranded['lldp'])->fetch();
    snmp_health_db_t('health takeover atomically cancels stranded shared-profile work and quiets retained rates',
        is_array($tenantOneInterfaceRun)&&$tenantOneInterfaceRun['run_status']==='cancelled'
        &&$tenantOneInterfaceRun['failure_code']===''&&(int)$tenantOneInterfaceRun['interface_count']===0
        &&$tenantOneInterfaceRun['sys_uptime_ticks']===null&&$tenantOneInterfaceRun['report_hash']===''
        &&$tenantOneInterfaceRun['observed_at']===null
        &&(string)$tenantOneInterfaceRun['finished_at']>=(string)$tenantOneInterfaceRun['started_at']
        &&$tenantOneInterface===['rate_state'=>'unavailable','in_bps'=>null,'out_bps'=>null]
        &&is_array($tenantOneDiscovery)&&$tenantOneDiscovery['run_status']==='cancelled'
        &&$tenantOneDiscovery['failure_code']==='lease_released'&&(int)$tenantOneDiscovery['hosts_attempted']===0
        &&(int)$tenantOneDiscovery['hosts_reachable']===0&&(int)$tenantOneDiscovery['devices_identified']===0
        &&(int)$tenantOneDiscovery['is_truncated']===0
        &&(string)$tenantOneDiscovery['finished_at']>=(string)$tenantOneDiscovery['started_at']
        &&is_array($tenantOneHealth)&&$tenantOneHealth['run_status']==='cancelled'
        &&$tenantOneHealth['failure_code']===''&&(int)$tenantOneHealth['targets_attempted']===0
        &&(int)$tenantOneHealth['targets_reachable']===0&&(int)$tenantOneHealth['targets_failed']===0
        &&(int)$tenantOneHealth['is_truncated']===0
        &&(string)$tenantOneHealth['finished_at']>=(string)$tenantOneHealth['started_at']
        &&is_array($tenantOneLldp)&&$tenantOneLldp['run_status']==='cancelled'
        &&$tenantOneLldp['failure_code']===''&&(int)$tenantOneLldp['neighbor_count']===0
        &&$tenantOneLldp['sys_uptime_ticks']===null&&$tenantOneLldp['remote_table_change_ticks']===null
        &&$tenantOneLldp['local_chassis_subtype']===null&&$tenantOneLldp['local_chassis_id_hex']===''
        &&$tenantOneLldp['report_hash']===''&&$tenantOneLldp['observed_at']===null
        &&(string)$tenantOneLldp['finished_at']>=(string)$tenantOneLldp['started_at']);
    $tenantTwoStatuses=[
        $pdo->query("SELECT run_status FROM network_scan_runs WHERE tenant_id=2 AND id=".
            (int)$tenantTwoStranded['discovery'])->fetchColumn(),
        $pdo->query("SELECT run_status FROM network_poll_runs WHERE tenant_id=2 AND id=".
            (int)$tenantTwoStranded['health'])->fetchColumn(),
        $pdo->query("SELECT run_status FROM network_interface_runs WHERE tenant_id=2 AND id=".
            (int)$tenantTwoStranded['interface'])->fetchColumn(),
        $pdo->query("SELECT run_status FROM network_lldp_runs WHERE tenant_id=2 AND id=".
            (int)$tenantTwoStranded['lldp'])->fetchColumn(),
        $pdo->query("SELECT rate_state FROM network_interfaces
            WHERE tenant_id=2 AND device_id=2001 AND if_index=1")->fetchColumn(),
    ];
    snmp_health_db_t('cross-operation reclaim remains directly tenant scoped',
        $tenantTwoStatuses===['running','running','running','running','current']);
    $pdo->exec('DELETE FROM network_interfaces WHERE tenant_id=2 AND device_id=2001');
    $pdo->exec('DELETE FROM network_interface_runs WHERE tenant_id=2 AND profile_id=200');
    $pdo->exec('DELETE FROM network_lldp_runs WHERE tenant_id=2 AND profile_id=200');
    $pdo->exec('DELETE FROM network_poll_runs WHERE tenant_id=2 AND profile_id=200');
    $pdo->exec('DELETE FROM network_scan_runs WHERE tenant_id=2 AND profile_id=200');
    $pdo->exec('DELETE FROM network_interfaces WHERE tenant_id=1 AND device_id=1001');
    $pdo->exec('DELETE FROM network_interface_runs WHERE tenant_id=1 AND profile_id=100');
    $pdo->exec('DELETE FROM network_lldp_runs WHERE tenant_id=1 AND profile_id=100');
    $pdo->exec('DELETE FROM network_poll_runs WHERE tenant_id=1 AND id='.(int)$tenantOneStranded['health']);
    $pdo->exec('DELETE FROM network_scan_runs WHERE tenant_id=1 AND id='.(int)$tenantOneStranded['discovery']);

    $bearer = str_repeat('B', 43);
    $pdo->exec("UPDATE agents SET agent_version='1.19.1' WHERE tenant_id=1 AND id=102");
    snmp_health_db_t('materialization requires the exact pilot canary version',
        snmp_health_db_throws(static fn() => snmp_health_materialize_assignment(
            $GLOBALS['pdo'], 102, str_repeat('B',43), $GLOBALS['firstLease'], $GLOBALS['pollOnly'],$GLOBALS['pilotState']
        ))
        && (int)$pdo->query('SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100')->fetchColumn() === 0);
    $pdo->exec("UPDATE agents SET agent_version='1.21.0' WHERE tenant_id=1 AND id=102");
    snmp_health_db_t('materialization refuses SNMPv2c gate drift before decrypting a credential',
        snmp_health_db_throws(static fn() => snmp_health_materialize_assignment(
            $GLOBALS['pdo'], 102, str_repeat('B',43), $GLOBALS['firstLease'], $GLOBALS['v2cDrift'],$GLOBALS['pilotState']
        ))
        && (int)$pdo->query('SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100')->fetchColumn() === 0);
    $pdo->exec("UPDATE network_collectors SET is_enabled=0
        WHERE tenant_id=1 AND profile_id=100 AND agent_id=102");
    snmp_health_db_t('a collector disabled after claim cannot receive the credential or create a run',
        snmp_health_db_throws(static fn() => snmp_health_materialize_assignment(
            $GLOBALS['pdo'], 102, str_repeat('B',43), $GLOBALS['firstLease'], $GLOBALS['pollOnly'],$GLOBALS['pilotState']
        ))
        && (int)$pdo->query('SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100')->fetchColumn() === 0);
    $pdo->exec("UPDATE network_collectors SET is_enabled=1
        WHERE tenant_id=1 AND profile_id=100 AND agent_id=102");
    $firstMaterial = snmp_health_materialize_assignment($pdo, 102, $bearer, $firstLease, $pollOnly,$pilotState);
    $firstRetry = snmp_health_materialize_assignment($pdo, 102, $bearer, $firstLease, $pollOnly,$pilotState);
    snmp_health_db_t('materialization retry reuses the exact generation and run',
        (int)$firstMaterial['run_id'] > 0
        && (int)$firstRetry['run_id'] === (int)$firstMaterial['run_id']
        && (int)$pdo->query('SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM network_poll_run_targets WHERE tenant_id=1')->fetchColumn() === 1);
    $opened = snmp_polling_envelope_open(
        $firstMaterial['credential'] ?? [], $bearer, 100, (int)$firstLease['generation']
    );
    snmp_health_db_t('materialization returns a lease-bound credential without persisting plaintext',
        is_string($opened)
        && str_contains($opened, 'fixture-auth-one')
        && (string)$pdo->query('SELECT secret_enc FROM network_credentials WHERE tenant_id=1 AND id=10')->fetchColumn() !== $opened);

    $changedLease = $firstLease;
    $changedLease['targets'][0]['ip'] = '192.168.0.99';
    snmp_health_db_t('materialization rejects a caller-mutated exact target without adding a run',
        snmp_health_db_throws(static fn() => snmp_health_materialize_assignment(
            $GLOBALS['pdo'], 102, str_repeat('B',43), $GLOBALS['changedLease'], $GLOBALS['pollOnly'],$GLOBALS['pilotState']
        ))
        && (int)$pdo->query('SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id=1 AND profile_id=100')->fetchColumn() === 1);

    $healthStopped = snmp_collector_renew(
        $pdo, 102, (string)$firstLease['lease_token'], $clock->modify('+5 seconds'),
        $discoveryOnly, (int)$firstLease['generation']
    );
    $healthRenewed = snmp_collector_renew(
        $pdo, 102, (string)$firstLease['lease_token'], $clock->modify('+6 seconds'),
        $pollOnly, (int)$firstLease['generation']
    );
    snmp_health_db_t('health renewal obeys the polling emergency stop, not the discovery flag',
        ($healthStopped['status'] ?? '') === 'disabled'
        && ($healthRenewed['status'] ?? '') === 'renewed');
    snmp_health_db_t('both disabled gates refuse renewal before touching a live lease',
        snmp_collector_renew(
            $pdo, 102, (string)$firstLease['lease_token'], $clock->modify('+7 seconds'),
            $bothOff, (int)$firstLease['generation']
        )['status'] === 'disabled');

    $foreignGeneration = 99;
    $pdo->exec("INSERT INTO network_poll_runs
        (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
        VALUES(1,100,102,$foreignGeneration,'running',NOW(),NOW())");
    $wrongRelease = snmp_collector_release(
        $pdo, 102, (string)$firstLease['lease_token'], (int)$firstLease['generation'] + 1
    );
    $stillOwned = (int)$pdo->query(
        'SELECT lease_owner_agent_id FROM network_scan_profiles WHERE tenant_id=1 AND id=100'
    )->fetchColumn();
    $firstRelease = snmp_collector_release(
        $pdo, 102, (string)$firstLease['lease_token'], (int)$firstLease['generation']
    );
    $releaseRows = $pdo->query("SELECT lease_generation,run_status FROM network_poll_runs
        WHERE tenant_id=1 AND profile_id=100 ORDER BY lease_generation")->fetchAll();
    $releaseStates = [];
    foreach ($releaseRows as $releaseRow) {
        $releaseStates[(int)$releaseRow['lease_generation']] = (string)$releaseRow['run_status'];
    }
    snmp_health_db_t('wrong-generation release is fenced without clearing ownership',
        ($wrongRelease['status'] ?? '') === 'superseded' && $stillOwned === 102);
    snmp_health_db_t('release cancels only its exact health generation when health tables exist',
        ($firstRelease['status'] ?? '') === 'released'
        && $releaseStates === [
            (int)$firstLease['generation'] => 'cancelled',
            $foreignGeneration => 'running',
        ]);

    $reportClock = $clock->modify('+20 seconds');
    $claim = snmp_health_claim($pdo, 102, $reportClock, $pollOnly,$pilotState);
    $lease = $claim['lease'] ?? [];
    $material = snmp_health_materialize_assignment($pdo, 102, $bearer, $lease, $pollOnly,$pilotState);
    $successResults = snmp_health_db_success_results($material['targets'] ?? []);
    $successReport = snmp_health_db_report($material, $lease, $successResults);
    tenant_bind(1);

    $disabledIngest = snmp_health_ingest_report($pdo, 102, $successReport, $discoveryOnly, $reportClock,$pilotState);
    $driftedDiscoveryIngest = snmp_health_ingest_report($pdo, 102, $successReport, $bothOn, $reportClock,$pilotState);
    $driftedV2cIngest = snmp_health_ingest_report($pdo, 102, $successReport, $v2cDrift, $reportClock,$pilotState);
    snmp_health_db_t('health ingestion is inert unless every pilot gate is exact',
        $disabledIngest === ['status'=>'disabled','targets'=>0]
        && $driftedDiscoveryIngest === ['status'=>'disabled','targets'=>0]
        && $driftedV2cIngest === ['status'=>'disabled','targets'=>0]
        && (int)$pdo->query("SELECT COUNT(*) FROM network_poll_run_targets
            WHERE tenant_id=1 AND target_status<>'pending'")->fetchColumn() === 0);
    $closedPilot=array_replace($pilotState,['status'=>'closed']);
    snmp_health_db_t('health ingestion requires the live exact pilot window',
        snmp_health_db_throws(static fn() => snmp_health_ingest_report(
            $GLOBALS['pdo'],102,$GLOBALS['successReport'],$GLOBALS['pollOnly'],$GLOBALS['reportClock'],$GLOBALS['closedPilot']
        ))
        &&(int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples')->fetchColumn()===0);
    snmp_health_db_t('foreign tenant agent cannot submit another tenant health lease',
        snmp_health_db_throws(static fn() => snmp_health_ingest_report(
            $GLOBALS['pdo'], 201, $GLOBALS['successReport'], $GLOBALS['pollOnly'], $GLOBALS['reportClock'],$GLOBALS['pilotState']
        ))
        && (int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples')->fetchColumn() === 0);

    $forgedTarget = $successReport;
    $forgedTarget['results'][0]['device_id'] = 2001;
    snmp_health_db_t('foreign device id is rejected even when its address text matches',
        snmp_health_db_throws(static fn() => snmp_health_ingest_report(
            $GLOBALS['pdo'], 102, $GLOBALS['forgedTarget'], $GLOBALS['pollOnly'], $GLOBALS['reportClock'],$GLOBALS['pilotState']
        ))
        && (int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples')->fetchColumn() === 0);
    $forgedIp = $successReport;
    $forgedIp['results'][0]['ip'] = '192.168.0.99';
    snmp_health_db_t('unassigned private address is rejected with the run still untouched',
        snmp_health_db_throws(static fn() => snmp_health_ingest_report(
            $GLOBALS['pdo'], 102, $GLOBALS['forgedIp'], $GLOBALS['pollOnly'], $GLOBALS['reportClock'],$GLOBALS['pilotState']
        ))
        && (int)$pdo->query("SELECT COUNT(*) FROM network_poll_run_targets
            WHERE tenant_id=1 AND target_status<>'pending'")->fetchColumn() === 0);

    $pdo->exec("UPDATE agents SET agent_version='1.19.1' WHERE tenant_id=1 AND id=102");
    snmp_health_db_t('report ingestion requires the exact pilot canary version',
        snmp_health_db_throws(static fn() => snmp_health_ingest_report(
            $GLOBALS['pdo'], 102, $GLOBALS['successReport'], $GLOBALS['pollOnly'], $GLOBALS['reportClock'],$GLOBALS['pilotState']
        ))
        && $pdo->query('SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND id='.(int)$material['run_id'])->fetchColumn()==='running'
        && (int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples')->fetchColumn()===0);
    $pdo->exec("UPDATE agents SET agent_version='1.21.0' WHERE tenant_id=1 AND id=102");
    $stored = snmp_health_ingest_report($pdo, 102, $successReport, $pollOnly, $reportClock,$pilotState);
    $states = $pdo->query("SELECT device_id,current_status,consecutive_failures,last_failure_code,
            sys_uptime_ticks,response_ms FROM network_device_poll_state
        WHERE tenant_id=1 ORDER BY device_id")->fetchAll();
    $run = $pdo->query('SELECT run_status,targets_attempted,targets_reachable,targets_failed
        FROM network_poll_runs WHERE tenant_id=1 AND id=' . (int)$material['run_id'])->fetch();
    snmp_health_db_t('successful report stores exact run counters and reachable latest state',
        $stored === ['status'=>'stored','targets'=>1]
        && $run === ['run_status'=>'completed','targets_attempted'=>1,'targets_reachable'=>1,'targets_failed'=>0]
        && count($states) === 1
        && $states[0]['current_status'] === 'reachable'
        && (int)$states[0]['consecutive_failures'] === 0);
    snmp_health_db_t('health success does not rewrite the separate discovery timestamp',
        (int)$pdo->query("SELECT COUNT(*) FROM network_devices
            WHERE tenant_id=1 AND id=1001 AND last_seen_at='2026-08-01 12:00:00'")->fetchColumn() === 1);
    $metricKeys = $pdo->query("SELECT DISTINCT metric_key FROM network_device_metric_samples
        WHERE tenant_id=1")->fetchAll(PDO::FETCH_COLUMN);
    sort($metricKeys);
    snmp_health_db_t('successful report emits only the three closed metrics per assigned device',
        (int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id=1')->fetchColumn() === 3
        && $metricKeys === ['reachability','response_ms','sys_uptime_ticks']);
    $replayed = snmp_health_ingest_report($pdo, 102, $successReport, $pollOnly, $reportClock,$pilotState);
    snmp_health_db_t('exact terminal replay is idempotent and creates no duplicate samples',
        $replayed === ['status'=>'already_reported','targets'=>1]
        && (int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id=1')->fetchColumn() === 3);
    $changedReplay = $successReport;
    $changedReplay['results'][0]['response_ms']++;
    snmp_health_db_t('changed terminal replay is rejected',
        snmp_health_db_throws(static fn() => snmp_health_ingest_report(
            $GLOBALS['pdo'], 102, $GLOBALS['changedReplay'], $GLOBALS['pollOnly'], $GLOBALS['reportClock'],$GLOBALS['pilotState']
        )));
    snmp_collector_release($pdo, 102, (string)$lease['lease_token'], (int)$lease['generation']);

    $failureClock = $reportClock;
    for ($miss = 1; $miss <= 3; $miss++) {
        $delay = $miss === 1 ? 31 : ($miss === 2 ? 61 : 121);
        $failureClock = $failureClock->modify("+$delay seconds");
        $failureClaim = snmp_health_claim($pdo, 102, $failureClock, $pollOnly,$pilotState);
        $failureLease = $failureClaim['lease'] ?? [];
        $failureMaterial = snmp_health_materialize_assignment($pdo, 102, $bearer, $failureLease, $pollOnly,$pilotState);
        $failureReport = snmp_health_db_report(
            $failureMaterial,
            $failureLease,
            snmp_health_db_failure_results($failureMaterial['targets'] ?? [], 'timeout')
        );
        $failureStored = snmp_health_ingest_report($pdo, 102, $failureReport, $pollOnly, $failureClock,$pilotState);
        $failureState = $pdo->query("SELECT current_status,consecutive_failures,last_failure_code
            FROM network_device_poll_state WHERE tenant_id=1 AND device_id=1001")->fetch();
        $expectedStatus = $miss < 3 ? 'degraded' : 'unreachable';
        snmp_health_db_t("safe timeout miss $miss advances the bounded device state",
            $failureStored === ['status'=>'stored','targets'=>1]
            && $failureState === [
                'current_status'=>$expectedStatus,
                'consecutive_failures'=>$miss,
                'last_failure_code'=>'timeout',
            ]);
        snmp_collector_release(
            $pdo, 102, (string)$failureLease['lease_token'], (int)$failureLease['generation']
        );
    }
    snmp_health_db_t('three misses mark devices unreachable without inventing failed metrics',
        (int)$pdo->query("SELECT COUNT(*) FROM network_devices
            WHERE tenant_id=1 AND id=1001 AND device_status='unreachable'")->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM network_device_metric_samples
            WHERE tenant_id=1 AND metric_key IN ('sys_uptime_ticks','response_ms')")->fetchColumn() === 2);
    snmp_health_db_t('schema presence alone creates no network incident or delivery',
        (int)$pdo->query('SELECT COUNT(*) FROM network_alert_policies')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries')->fetchColumn() === 0);

    $pdo->exec("INSERT INTO network_alert_policies
        (tenant_id,device_id,is_enabled,notifications_enabled) VALUES(1,1001,1,1)");
    $alertResetClock = $failureClock->modify('+121 seconds');
    $alertResetClaim = snmp_health_claim($pdo, 102, $alertResetClock, $pollAlertsOn,$pilotState);
    $alertResetLease = $alertResetClaim['lease'] ?? [];
    $alertResetMaterial = snmp_health_materialize_assignment(
        $pdo, 102, $bearer, $alertResetLease, $pollAlertsOn,$pilotState
    );
    $alertResetReport = snmp_health_db_report(
        $alertResetMaterial,
        $alertResetLease,
        snmp_health_db_success_results($alertResetMaterial['targets'] ?? [], 7000)
    );
    $alertResetStored = snmp_health_ingest_report(
        $pdo, 102, $alertResetReport, $pollAlertsOn, $alertResetClock, $pilotState, $alertEngineOn
    );
    snmp_health_db_t('an enabled policy starts from a recovered device without inventing an incident',
        $alertResetStored === ['status'=>'stored','targets'=>1]
        && $pdo->query("SELECT current_status FROM network_device_poll_state
            WHERE tenant_id=1 AND device_id=1001")->fetchColumn() === 'reachable'
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn() === 0);
    snmp_collector_release(
        $pdo, 102, (string)$alertResetLease['lease_token'], (int)$alertResetLease['generation']
    );

    $alertFailureClock = $alertResetClock;
    for ($alertMiss = 1; $alertMiss <= 2; $alertMiss++) {
        $alertDelay = $alertMiss === 1 ? 31 : 61;
        $alertFailureClock = $alertFailureClock->modify("+$alertDelay seconds");
        $alertFailureClaim = snmp_health_claim($pdo, 102, $alertFailureClock, $pollAlertsOn,$pilotState);
        $alertFailureLease = $alertFailureClaim['lease'] ?? [];
        $alertFailureMaterial = snmp_health_materialize_assignment(
            $pdo, 102, $bearer, $alertFailureLease, $pollAlertsOn,$pilotState
        );
        $alertFailureReport = snmp_health_db_report(
            $alertFailureMaterial,
            $alertFailureLease,
            snmp_health_db_failure_results($alertFailureMaterial['targets'] ?? [], 'timeout')
        );
        $alertFailureStored = snmp_health_ingest_report(
            $pdo, 102, $alertFailureReport, $pollAlertsOn, $alertFailureClock, $pilotState, $alertEngineOn
        );
        $alertFailureState = $pdo->query("SELECT current_status,consecutive_failures
            FROM network_device_poll_state WHERE tenant_id=1 AND device_id=1001")->fetch();
        snmp_health_db_t("enabled network-alert policy remains quiet through miss $alertMiss",
            $alertFailureStored === ['status'=>'stored','targets'=>1]
            && $alertFailureState === [
                'current_status'=>'degraded',
                'consecutive_failures'=>$alertMiss,
            ]
            && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn() === 0
            && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries')->fetchColumn() === 0);
        snmp_collector_release(
            $pdo, 102, (string)$alertFailureLease['lease_token'], (int)$alertFailureLease['generation']
        );
    }

    $alertFailureClock = $alertFailureClock->modify('+121 seconds');
    $thirdAlertClaim = snmp_health_claim($pdo, 102, $alertFailureClock, $pollAlertsOn,$pilotState);
    $thirdAlertLease = $thirdAlertClaim['lease'] ?? [];
    $thirdAlertMaterial = snmp_health_materialize_assignment(
        $pdo, 102, $bearer, $thirdAlertLease, $pollAlertsOn,$pilotState
    );
    $thirdAlertReport = snmp_health_db_report(
        $thirdAlertMaterial,
        $thirdAlertLease,
        snmp_health_db_failure_results($thirdAlertMaterial['targets'] ?? [], 'timeout')
    );
    $metricsBeforeAlertRollback = (int)$pdo->query(
        'SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id=1'
    )->fetchColumn();
    $stateBeforeAlertRollback = $pdo->query("SELECT last_poll_run_id,current_status,consecutive_failures
        FROM network_device_poll_state WHERE tenant_id=1 AND device_id=1001")->fetch();
    $pdo->exec("CREATE TRIGGER mp_snmp_alert_delivery_fail
        BEFORE INSERT ON network_alert_deliveries FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='forced network alert delivery rollback'");
    $alertRollbackObserved = snmp_health_db_throws(static fn() => snmp_health_ingest_report(
        $GLOBALS['pdo'], 102, $GLOBALS['thirdAlertReport'], $GLOBALS['pollAlertsOn'],
        $GLOBALS['alertFailureClock'], $GLOBALS['pilotState'], $GLOBALS['alertEngineOn']
    ));
    $pdo->exec('DROP TRIGGER IF EXISTS mp_snmp_alert_delivery_fail');
    $thirdRunAfterRollback = $pdo->query('SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND id=' .
        (int)$thirdAlertMaterial['run_id'])->fetchColumn();
    $thirdTargetAfterRollback = $pdo->query('SELECT target_status FROM network_poll_run_targets
        WHERE tenant_id=1 AND poll_run_id=' . (int)$thirdAlertMaterial['run_id'])->fetchColumn();
    $stateAfterAlertRollback = $pdo->query("SELECT last_poll_run_id,current_status,consecutive_failures
        FROM network_device_poll_state WHERE tenant_id=1 AND device_id=1001")->fetch();
    snmp_health_db_t('delivery failure rolls the third miss, incident, samples, target, and run back together',
        $alertRollbackObserved
        && $thirdRunAfterRollback === 'running'
        && $thirdTargetAfterRollback === 'pending'
        && $stateAfterAlertRollback === $stateBeforeAlertRollback
        && $pdo->query("SELECT device_status FROM network_devices
            WHERE tenant_id=1 AND id=1001")->fetchColumn() === 'reachable'
        && (int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id=1')->fetchColumn()
            === $metricsBeforeAlertRollback
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries')->fetchColumn() === 0);

    $thirdAlertStored = snmp_health_ingest_report(
        $pdo, 102, $thirdAlertReport, $pollAlertsOn, $alertFailureClock, $pilotState, $alertEngineOn
    );
    $openedNetworkAlert = $pdo->query("SELECT id,status,severity,opened_poll_run_id,last_poll_run_id,
            last_failure_code,last_consecutive_failures,notification_snapshot_enabled
        FROM network_alerts WHERE tenant_id=1 AND device_id=1001")->fetch();
    $thirdAlertState = $pdo->query("SELECT current_status,consecutive_failures
        FROM network_device_poll_state WHERE tenant_id=1 AND device_id=1001")->fetch();
    $openedDelivery = $pdo->query("SELECT event,channel,status,target
        FROM network_alert_deliveries WHERE tenant_id=1 ORDER BY id")->fetch();
    snmp_health_db_t('retrying the rolled-back third miss atomically opens one critical incident and delivery',
        $thirdAlertStored === ['status'=>'stored','targets'=>1]
        && is_array($openedNetworkAlert)
        && $openedNetworkAlert['status'] === 'open'
        && $openedNetworkAlert['severity'] === 'critical'
        && (int)$openedNetworkAlert['opened_poll_run_id'] === (int)$thirdAlertMaterial['run_id']
        && (int)$openedNetworkAlert['last_poll_run_id'] === (int)$thirdAlertMaterial['run_id']
        && $openedNetworkAlert['last_failure_code'] === 'timeout'
        && (int)$openedNetworkAlert['last_consecutive_failures'] === 3
        && (int)$openedNetworkAlert['notification_snapshot_enabled'] === 1
        && $thirdAlertState === ['current_status'=>'unreachable','consecutive_failures'=>3]
        && $openedDelivery === [
            'event'=>'open',
            'channel'=>'email',
            'status'=>'pending',
            'target'=>'snmp-alert-test@example.invalid',
        ]);
    $alertReplay = snmp_health_ingest_report(
        $pdo, 102, $thirdAlertReport, $pollAlertsOn, $alertFailureClock, $pilotState, $alertEngineOn
    );
    snmp_health_db_t('exact third-miss replay cannot duplicate the incident or its open delivery',
        $alertReplay === ['status'=>'already_reported','targets'=>1]
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts WHERE tenant_id=1')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries WHERE tenant_id=1')->fetchColumn() === 1);
    snmp_collector_release(
        $pdo, 102, (string)$thirdAlertLease['lease_token'], (int)$thirdAlertLease['generation']
    );

    $pdo->exec('UPDATE network_alert_policies SET is_enabled=0,notifications_enabled=0
        WHERE tenant_id=1 AND device_id=1001');
    $disabledRecoveryClock = $alertFailureClock->modify('+121 seconds');
    $disabledRecoveryClaim = snmp_health_claim($pdo, 102, $disabledRecoveryClock, $pollOnly,$pilotState);
    $disabledRecoveryLease = $disabledRecoveryClaim['lease'] ?? [];
    $disabledRecoveryMaterial = snmp_health_materialize_assignment(
        $pdo, 102, $bearer, $disabledRecoveryLease, $pollOnly,$pilotState
    );
    $disabledRecoveryReport = snmp_health_db_report(
        $disabledRecoveryMaterial,
        $disabledRecoveryLease,
        snmp_health_db_success_results($disabledRecoveryMaterial['targets'] ?? [], 8000)
    );
    $disabledRecoveryStored = snmp_health_ingest_report(
        $pdo, 102, $disabledRecoveryReport, $pollOnly, $disabledRecoveryClock, $pilotState, $alertEngineOff
    );
    $resolvedNetworkAlert = $pdo->query("SELECT status,resolution_reason,last_poll_run_id,
            last_consecutive_failures,resolved_at,last_observed_at
        FROM network_alerts WHERE tenant_id=1 AND device_id=1001")->fetch();
    $deliveryStates = $pdo->query("SELECT event,status,last_error FROM network_alert_deliveries
        WHERE tenant_id=1 ORDER BY id")->fetchAll();
    snmp_health_db_t('a recovered device resolves its incident after both policy and global alert gates turn off',
        $disabledRecoveryStored === ['status'=>'stored','targets'=>1]
        && is_array($resolvedNetworkAlert)
        && $resolvedNetworkAlert['status'] === 'resolved'
        && $resolvedNetworkAlert['resolution_reason'] === 'recovered'
        && (int)$resolvedNetworkAlert['last_poll_run_id'] === (int)$disabledRecoveryMaterial['run_id']
        && (int)$resolvedNetworkAlert['last_consecutive_failures'] === 3
        && $resolvedNetworkAlert['resolved_at'] === $resolvedNetworkAlert['last_observed_at']
        && count($deliveryStates) === 2
        && $deliveryStates[0]['event'] === 'open'
        && $deliveryStates[0]['status'] === 'skipped'
        && $deliveryStates[0]['last_error'] !== ''
        && $deliveryStates[1]['event'] === 'resolve'
        && $deliveryStates[1]['status'] === 'skipped'
        && $deliveryStates[1]['last_error'] !== '');
    $disabledRecoveryReplay = snmp_health_ingest_report(
        $pdo, 102, $disabledRecoveryReport, $pollOnly, $disabledRecoveryClock, $pilotState, $alertEngineOff
    );
    snmp_health_db_t('exact disabled-gate recovery replay cannot duplicate the resolution delivery',
        $disabledRecoveryReplay === ['status'=>'already_reported','targets'=>1]
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts WHERE tenant_id=1')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries WHERE tenant_id=1')->fetchColumn() === 2);
    snmp_collector_release(
        $pdo, 102, (string)$disabledRecoveryLease['lease_token'], (int)$disabledRecoveryLease['generation']
    );

    // Re-establish the original three-miss precondition for the existing retirement-race proof.
    $refreshCollector = $pdo->prepare(
        'UPDATE agents SET last_seen_at=? WHERE tenant_id=1 AND id=102'
    );
    $refreshCollector->execute([snmp_collector_db_time($disabledRecoveryClock)]);
    $restoredOutageClaims = [];
    $failureClock = $disabledRecoveryClock;
    for ($resetMiss = 1; $resetMiss <= 3; $resetMiss++) {
        $resetDelay = $resetMiss === 1 ? 31 : ($resetMiss === 2 ? 61 : 121);
        $failureClock = $failureClock->modify("+$resetDelay seconds");
        $resetClaim = snmp_health_claim($pdo, 102, $failureClock, $pollOnly,$pilotState);
        $restoredOutageClaims[] = (string)($resetClaim['status'] ?? '');
        $resetLease = $resetClaim['lease'] ?? [];
        $resetMaterial = snmp_health_materialize_assignment($pdo, 102, $bearer, $resetLease, $pollOnly,$pilotState);
        $resetReport = snmp_health_db_report(
            $resetMaterial,
            $resetLease,
            snmp_health_db_failure_results($resetMaterial['targets'] ?? [], 'timeout')
        );
        snmp_health_ingest_report(
            $pdo, 102, $resetReport, $pollOnly, $failureClock, $pilotState, $alertEngineOff
        );
        snmp_collector_release($pdo, 102, (string)$resetLease['lease_token'], (int)$resetLease['generation']);
    }
    snmp_health_db_t('disabled alert gates do not reopen while restoring the retirement-race outage state',
        $refreshCollector->rowCount() === 1
        && $restoredOutageClaims === ['assigned','assigned','assigned']
        && $pdo->query("SELECT current_status FROM network_device_poll_state
            WHERE tenant_id=1 AND device_id=1001")->fetchColumn() === 'unreachable'
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts WHERE tenant_id=1')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries WHERE tenant_id=1')->fetchColumn() === 2);

    $raceClock = $failureClock->modify('+121 seconds');
    $raceClaim = snmp_health_claim($pdo, 102, $raceClock, $pollOnly,$pilotState);
    $raceLease = $raceClaim['lease'] ?? [];
    $raceMaterial = snmp_health_materialize_assignment($pdo, 102, $bearer, $raceLease, $pollOnly,$pilotState);
    $pdo->exec("UPDATE network_devices SET device_status='retired' WHERE tenant_id=1 AND id=1001");
    $raceReport = snmp_health_db_report(
        $raceMaterial, $raceLease, snmp_health_db_success_results($raceMaterial['targets'] ?? [], 9000)
    );
    $raceRejected=snmp_health_db_throws(static fn()=>snmp_health_ingest_report(
        $GLOBALS['pdo'],102,$GLOBALS['raceReport'],$GLOBALS['pollOnly'],$GLOBALS['raceClock'],$GLOBALS['pilotState']
    ));
    $raceDevice = $pdo->query("SELECT device_status FROM network_devices
        WHERE tenant_id=1 AND id=1001")->fetchColumn();
    $raceState = $pdo->query("SELECT current_status,consecutive_failures FROM network_device_poll_state
        WHERE tenant_id=1 AND device_id=1001")->fetch();
    $raceRun=$pdo->query('SELECT run_status FROM network_poll_runs WHERE tenant_id=1 AND id='.(int)$raceMaterial['run_id'])->fetchColumn();
    snmp_health_db_t('report rejects a device mapping retired after assignment without changing stored health',
        $raceRejected&&$raceDevice==='retired'&&$raceRun==='running'
        &&$raceState===['current_status'=>'unreachable','consecutive_failures'=>3]);
    snmp_collector_release(
        $pdo, 102, (string)$raceLease['lease_token'], (int)$raceLease['generation']
    );

    $pdo->exec('UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=1 AND profile_id=100');
    $pdo->exec("UPDATE network_collectors SET is_enabled=1 WHERE tenant_id=1 AND profile_id=100 AND agent_id=101");
    $discoveryClock = $raceClock->modify('+10 seconds');
    $refreshDiscoveryCollector = $pdo->prepare(
        'UPDATE agents SET last_seen_at=? WHERE tenant_id=1 AND id=101'
    );
    $refreshDiscoveryCollector->execute([snmp_collector_db_time($discoveryClock)]);
    $discoveryClaim = snmp_collector_claim($pdo, 101, $discoveryClock, $discoveryOnly);
    snmp_health_db_t('fresh exact discovery collector receives the post-health assignment',
        $refreshDiscoveryCollector->rowCount() === 1
        && ($discoveryClaim['status'] ?? '') === 'assigned'
        && (int)($discoveryClaim['lease']['tenant_id'] ?? 0) === 1
        && (int)($discoveryClaim['lease']['profile_id'] ?? 0) === 100);
    $discoveryLease = $discoveryClaim['lease'] ?? [];
    $discoveryMaterial = snmp_polling_materialize_assignment(
        $pdo, 101, $bearer, $discoveryLease, $discoveryOnly
    );
    $discoveryStopped = snmp_collector_renew(
        $pdo, 101, (string)$discoveryLease['lease_token'], $discoveryClock->modify('+1 second'),
        $pollOnly, (int)$discoveryLease['generation']
    );
    $discoveryRenewed = snmp_collector_renew(
        $pdo, 101, (string)$discoveryLease['lease_token'], $discoveryClock->modify('+2 seconds'),
        $discoveryOnly, (int)$discoveryLease['generation']
    );
    snmp_health_db_t('discovery renewal obeys the discovery emergency stop, not the polling flag',
        ($discoveryStopped['status'] ?? '') === 'disabled'
        && ($discoveryRenewed['status'] ?? '') === 'renewed');
    $discoveryReport = [
        'run_id'=>(int)$discoveryMaterial['run_id'], 'profile_id'=>100,
        'generation'=>(int)$discoveryLease['generation'],
        'lease_token'=>(string)$discoveryLease['lease_token'], 'status'=>'failed',
        'failure_code'=>'timeout', 'hosts_attempted'=>1, 'hosts_reachable'=>0,
        'devices_identified'=>0, 'is_truncated'=>false, 'devices'=>[],
    ];
    $discoveryDisabled = snmp_polling_ingest_report($pdo, 101, $discoveryReport, $pollOnly);
    snmp_health_db_t('discovery ingestion stays independently inert while discovery is disabled',
        $discoveryDisabled === ['status'=>'disabled','devices'=>0]
        && $pdo->query('SELECT run_status FROM network_scan_runs WHERE id=' . (int)$discoveryMaterial['run_id'])->fetchColumn() === 'running');
    snmp_collector_release(
        $pdo, 101, (string)$discoveryLease['lease_token'], (int)$discoveryLease['generation']
    );

    snmp_health_db_t('all persisted health evidence remains directly tenant-owned',
        (int)$pdo->query('SELECT COUNT(*) FROM network_poll_runs WHERE tenant_id<>1')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_poll_run_targets WHERE tenant_id<>1')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_device_poll_state WHERE tenant_id<>1')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_device_metric_samples WHERE tenant_id<>1')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_policies WHERE tenant_id<>1')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alerts WHERE tenant_id<>1')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM network_alert_deliveries WHERE tenant_id<>1')->fetchColumn() === 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'SNMP health DB test error: ' . $e->getMessage() . "\n");
    $fails++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quotedSchema"); }
        catch (Throwable $e) { $fails++; }
    }
}

echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails === 0 ? 0 : 1);
