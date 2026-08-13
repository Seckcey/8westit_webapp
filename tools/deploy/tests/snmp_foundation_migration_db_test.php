<?php
/** MySQL 8 execution proof for the Phase 7.3 SNMP foundation migration. Throwaway DB only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$host = (string)(getenv('MILEPOST_TEST_DB_HOST') ?: '');
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('MILEPOST_TEST_DB_USER') ?: '');
$pass = (string)(getenv('MILEPOST_TEST_DB_PASS') ?: '');
$base = (string)(getenv('MILEPOST_TEST_DB_NAME') ?: '');
$allowDrop = (string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP') ?: '');
if ($host === '' || $user === '' || $base === '' || $allowDrop !== 'YES'
    || !preg_match('/^[a-zA-Z0-9_]*test[a-zA-Z0-9_]*$/i', $base)) {
    fwrite(STDERR, "SNMP foundation DB test requires the explicit throwaway test DB environment\n"); exit(2);
}
$schema = $base . '_snmp_foundation';
if (!preg_match('/^[a-zA-Z0-9_]+$/', $schema) || strlen($schema) > 64) {
    fwrite(STDERR, "derived test schema is unsafe\n"); exit(2);
}
$quoted = '`' . $schema . '`';
$serverDsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$passes = 0; $fails = 0;
function snmp_db_t(string $name, bool $ok): void {
    global $passes, $fails;
    if ($ok) { $passes++; echo "ok $name\n"; }
    else { $fails++; echo "FAIL $name\n"; }
}
function snmp_db_rejects(callable $operation): bool {
    try { $operation(); return false; } catch (PDOException $e) { return true; }
}

$tables = ['network_credentials','network_scan_profiles','network_collectors','network_scan_runs','network_devices','network_device_addresses'];
try {
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_CASE=>PDO::CASE_LOWER, PDO::ATTR_EMULATE_PREPARES=>false];
    $admin = new PDO($serverDsn, $user, $pass, $options);
    $admin->exec("DROP DATABASE IF EXISTS $quoted");
    $admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $pdo = new PDO($serverDsn . ';dbname=' . $schema, $user, $pass, $options);
    $pdo->exec("SET time_zone = '+00:00'");

    /* Minimal production-shaped parents. The migration itself must create only its six tables. */
    $pdo->exec('CREATE TABLE tenants (id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE clients (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE sites (id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NOT NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    $pdo->exec('CREATE TABLE agents (id INT UNSIGNED NOT NULL, tenant_id INT UNSIGNED NOT NULL, client_id INT UNSIGNED NULL, PRIMARY KEY(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');

    define('MP_SNMP_APPLIER_PURE_TESTS', true);
    require_once __DIR__ . '/../apply_snmp_foundation_migration.php';
    $migration = file_get_contents(__DIR__ . '/../../../portal/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql');
    if (!is_string($migration)) throw new RuntimeException('could not read real SNMP migration');
    $statements = mp_snmp_split_statements(mp_snmp_exec_section(str_replace(["\r\n","\r"], "\n", $migration)));
    snmp_db_t('migration is exactly the protected two-session plus six-CREATE shape', mp_snmp_payload_shape_valid($statements));
    foreach ($statements as $statement) $pdo->exec($statement);
    $protected = mp_snmp_snapshot($pdo, $schema);
    if (empty($protected['schema_ok'])) {
        echo 'protected verifier diagnostics: ', json_encode($protected['mismatches'] ?? [], JSON_UNESCAPED_SLASHES), "\n";
    }
    snmp_db_t('protected verifier accepts the exact empty post-state', !empty($protected['schema_ok'])
        && empty($protected['drift']) && (int)$protected['row_count'] === 0);

    $found = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema=" . $pdo->quote($schema)
        . " AND table_name LIKE 'network_%' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $expected = $tables; sort($expected);
    snmp_db_t('all and only six network tables exist', $found === $expected);
    foreach ($tables as $table) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        snmp_db_t("$table starts empty", $count === 0);
        $column = $pdo->query("SELECT is_nullable FROM information_schema.columns WHERE table_schema=" . $pdo->quote($schema)
            . " AND table_name=" . $pdo->quote($table) . " AND column_name='tenant_id'")->fetchColumn();
        snmp_db_t("$table requires direct tenant_id", $column === 'NO');
    }
    $enabledDefaults = $pdo->query("SELECT table_name,column_name,column_default FROM information_schema.columns WHERE table_schema="
        . $pdo->quote($schema) . " AND ((table_name='network_credentials' AND column_name='is_active') OR "
        . "(table_name IN ('network_scan_profiles','network_collectors') AND column_name='is_enabled')) ORDER BY table_name")->fetchAll();
    snmp_db_t('all three persisted activation defaults are zero', count($enabledDefaults) === 3
        && array_reduce($enabledDefaults, static fn(bool $ok, array $r): bool => $ok && (string)$r['column_default'] === '0', true));

    $pdo->exec('INSERT INTO tenants(id) VALUES(1),(2)');
    $pdo->exec('INSERT INTO users(id,tenant_id) VALUES(1,1)');
    $pdo->exec('INSERT INTO clients(id,tenant_id) VALUES(11,1),(21,2)');
    $pdo->exec('INSERT INTO sites(id,client_id) VALUES(111,11),(211,21)');
    $pdo->exec('INSERT INTO agents(id,tenant_id,client_id) VALUES(101,1,11),(102,1,11),(201,2,21)');

    $pdo->exec("INSERT INTO network_credentials
        (id,tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc)
        VALUES (10,1,11,'primary-v3','v3','auth_priv','poller','sha256','aes128',REPEAT(0x41,29)),
               (20,2,21,'other-v3','v3','auth_priv','poller','sha256','aes128',REPEAT(0x42,29))");
    snmp_db_t('short encrypted envelope is rejected', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_credentials
          (tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc)
          VALUES (1,11,'short','v3','auth_priv','poller','sha256','aes128',REPEAT(0x41,28))");
    }));
    snmp_db_t('incoherent v2c metadata is rejected', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_credentials
          (tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,secret_enc)
          VALUES (1,11,'bad-v2c','v2c','auth_priv','poller','sha256','aes128',REPEAT(0x41,29))");
    }));

    $pdo->exec("INSERT INTO network_scan_profiles
      (id,tenant_id,client_id,site_id,credential_id,name,cidrs_json)
      VALUES (100,1,11,111,10,'site-a',JSON_ARRAY('10.0.0.0/24'))");
    snmp_db_t('partial lease state is rejected', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("UPDATE network_scan_profiles SET lease_owner_agent_id=101 WHERE id=100");
    }));
    snmp_db_t('enabled profile without a credential is rejected', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_scan_profiles
          (tenant_id,client_id,name,cidrs_json,credential_id,is_enabled)
          VALUES (1,11,'no-credential',JSON_ARRAY('10.1.0.0/24'),NULL,1)");
    }));
    snmp_db_t('foreign-client credential reference is rejected', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_scan_profiles
          (tenant_id,client_id,name,cidrs_json,credential_id)
          VALUES (1,11,'wrong-credential',JSON_ARRAY('10.2.0.0/24'),20)");
    }));

    $pdo->exec("INSERT INTO network_collectors (tenant_id,profile_id,agent_id,collector_role,is_enabled)
      VALUES (1,100,101,'primary',1)");
    snmp_db_t('a second active primary is rejected', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_collectors (tenant_id,profile_id,agent_id,collector_role,is_enabled)
          VALUES (1,100,102,'primary',1)");
    }));
    snmp_db_t('foreign-tenant profile assignment is rejected', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_collectors (tenant_id,profile_id,agent_id,collector_role,is_enabled)
          VALUES (2,100,201,'standby',0)");
    }));
    snmp_db_t('dishonest scan counters are rejected', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_scan_runs
          (tenant_id,profile_id,hosts_attempted,hosts_reachable,devices_identified)
          VALUES (1,100,1,2,2)");
    }));

    $pdo->exec("INSERT INTO network_devices
      (id,tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source)
      VALUES (1000,1,11,111,100,REPEAT('a',64),'engine_id')");
    snmp_db_t('device cannot attach to another owner profile', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_devices
          (tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source)
          VALUES (2,21,211,100,REPEAT('b',64),'engine_id')");
    }));
    snmp_db_t('address cannot claim a device from another tenant', snmp_db_rejects(static function () use ($pdo): void {
        $pdo->exec("INSERT INTO network_device_addresses (tenant_id,device_id,ip_address,prefix_length)
          VALUES (2,1000,'10.0.0.10',24)");
    }));
    $pdo->exec("INSERT INTO network_device_addresses (tenant_id,device_id,ip_address,prefix_length)
      VALUES (1,1000,'10.0.0.10',24)");
    snmp_db_t('valid owner-consistent foundation graph inserts', true);
} catch (Throwable $e) {
    fwrite(STDERR, 'SNMP foundation migration DB test error: ' . $e->getMessage() . "\n"); $fails++;
} finally {
    if (isset($admin) && $admin instanceof PDO) {
        try { $admin->exec("DROP DATABASE IF EXISTS $quoted"); } catch (Throwable $e) { $fails++; }
    }
}
echo "ALL $passes CHECKS PASSED; FAIL=$fails\n";
exit($fails === 0 ? 0 : 1);
