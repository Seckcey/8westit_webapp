<?php
/**
 * Linux inventory write-fence integration test. DESTRUCTIVE TEST DATABASE ONLY.
 *
 * This runs after tenancy_db_test.php in CI against its digest-pinned, loopback-only MySQL service.
 * It refuses to run unless the database name is a strict milepost_*test* identifier and the existing
 * explicit destructive opt-in is YES. It never creates, drops, or contacts a production database.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$dbHost = getenv('MILEPOST_TEST_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('MILEPOST_TEST_DB_PORT') ?: '3306';
$dbUser = getenv('MILEPOST_TEST_DB_USER') ?: 'root';
$dbPass = getenv('MILEPOST_TEST_DB_PASS');
$dbPass = $dbPass === false ? '' : $dbPass;
$dbName = getenv('MILEPOST_TEST_DB_NAME') ?: 'milepost_t7_test';
if (preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D', $dbName) !== 1
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') {
    fwrite(STDERR, "REFUSING: Linux inventory DB tests require a safe milepost_*test* name and MILEPOST_TEST_DB_ALLOW_DROP=YES.\n");
    exit(2);
}

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$prefix = 'mp-linux-inventory-db-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(9));
$cleanupTree = static function () use (&$root, $tmpParent, $prefix): void {
    if ($root === '' || is_link($root)) return;
    $real = realpath($root);
    if ($real === false) return;
    $normalized = str_replace('\\', '/', $real);
    $parent = str_replace('\\', '/', $tmpParent);
    if (!str_starts_with($normalized, $parent . '/') || !str_starts_with(basename($normalized), $prefix)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        $path = $entry->getPathname();
        if (is_link($path) || $entry->isFile()) @unlink($path);
        elseif ($entry->isDir()) @rmdir($path);
    }
    @rmdir($real);
};
register_shutdown_function($cleanupTree);

if (!@mkdir($root . '/portal/lib', 0700, true) || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create private fixture tree\n"); exit(2);
}
$portal = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'capabilities.php', 'inventory.php', 'macos_health.php', 'native_contract.php', 'native_telemetry.php', 'computer_clock.php'] as $file) {
    if (!@copy($portal . '/lib/' . $file, $root . '/portal/lib/' . $file)) {
        fwrite(STDERR, "fixture copy failed\n"); exit(2);
    }
}
$config = "<?php\nreturn ['db' => ['host' => " . var_export($dbHost, true)
    . ", 'port' => " . var_export($dbPort, true) . ", 'name' => " . var_export($dbName, true)
    . ", 'user' => " . var_export($dbUser, true) . ", 'pass' => " . var_export($dbPass, true)
    . ", 'charset' => 'utf8mb4']];\n";
if (file_put_contents($root . '/portal/config/config.php', $config) === false) {
    fwrite(STDERR, "fixture config failed\n"); exit(2);
}

require_once $root . '/portal/lib/tenancy.php';
require_once $root . '/portal/lib/inventory.php';

$pass = 0; $fail = 0;
function lidb_check(bool $condition, string $name): void
{
    global $pass, $fail;
    if ($condition) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}
function lidb_refused(callable $call): bool
{
    try { $call(); } catch (TenantLifecycleInvalid $e) { return true; }
    return false;
}

try {
    $pdo = db();
    foreach (['tenants', 'agents', 'inventory'] as $table) {
        $quoted = $pdo->quote($table);
        $present = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=$quoted")
            ->fetchColumn();
        if ($present !== 1) throw new RuntimeException("required throwaway fixture table is missing: $table");
    }

    // tenancy_db_test's deliberately minimal schema predates these production columns. Add only to the
    // already-approved throwaway DB so the real inventory helper can execute its current MySQL SQL. MySQL
    // 8.0 does not accept MariaDB's conditional ADD COLUMN grammar, so inspect metadata first and then
    // execute one of these fixed, non-request-derived statements.
    $columnExists = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema=DATABASE() AND table_name=? AND column_name=?'
    );
    $columnExists->execute(['agents', 'auth_token_hash']);
    if ((int)$columnExists->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE agents ADD COLUMN auth_token_hash CHAR(64) NOT NULL DEFAULT ''");
    }
    $columnExists->execute(['agents', 'agent_version']);
    if ((int)$columnExists->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE agents ADD COLUMN agent_version VARCHAR(32) NOT NULL DEFAULT ''");
    }
    $columnExists->execute(['agents', 'os_name']);
    if ((int)$columnExists->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE agents ADD COLUMN os_name VARCHAR(256) NOT NULL DEFAULT ''");
    }
    $columnExists->execute(['agents', 'capabilities_json']);
    if ((int)$columnExists->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE agents ADD COLUMN capabilities_json TEXT NULL');
    }
    $columnExists->execute(['inventory', 'updated_at']);
    if ((int)$columnExists->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE inventory ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    }

    $tenantId = 20001;
    $otherTenantId = 20002;
    $agentId = 20001;
    $pdo->exec("DELETE FROM inventory WHERE agent_id=$agentId");
    $pdo->exec("DELETE FROM agents WHERE id=$agentId");
    $pdo->exec("DELETE FROM tenants WHERE id IN ($tenantId,$otherTenantId)");
    $pdo->exec("INSERT INTO tenants (id,slug,name,status) VALUES
        ($tenantId,'linux-inventory-test','Linux Inventory Test','active'),
        ($otherTenantId,'linux-inventory-other','Linux Inventory Other','active')");
    $tokenA = str_repeat('a', 64);
    $tokenB = str_repeat('b', 64);
    $insert = $pdo->prepare(
        'INSERT INTO agents (id,tenant_id,hostname,is_archived,auth_token_hash,os_name,capabilities_json)
         VALUES (?,?,?,?,?,?,?)'
    );
    $insert->execute([
        $agentId, $tenantId, 'linux-inventory-fixture', 0, $tokenA, 'Ubuntu 24.04 LTS',
        '["heartbeat_presence","inventory","linux_host_health"]',
    ]);
    $agent = [
        'id' => $agentId, 'tenant_id' => $tenantId, 'is_archived' => 0, 'auth_token_hash' => $tokenA,
        'os_name' => 'Ubuntu 24.04 LTS',
        'capabilities_json' => '["heartbeat_presence","inventory","linux_host_health"]',
    ];

    $firstInventory = ['system' => ['os' => 'Linux']];
    $first = json_encode($firstInventory, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    mp_inventory_store($pdo, $agent, $tenantId, $firstInventory);
    lidb_check($pdo->query("SELECT data_json FROM inventory WHERE agent_id=$agentId")->fetchColumn() === $first
        && !$pdo->inTransaction(),
        'A1 real MySQL active-tenant/agent/token transaction commits');

    $pdo->prepare('UPDATE agents SET auth_token_hash=? WHERE id=?')->execute([$tokenB, $agentId]);
    lidb_check(lidb_refused(fn() => mp_inventory_store($pdo, $agent, $tenantId, []))
        && $pdo->query("SELECT data_json FROM inventory WHERE agent_id=$agentId")->fetchColumn() === $first
        && !$pdo->inTransaction(),
        'A2 stale bearer snapshot loses a concurrent token reset without changing inventory');

    $agent['auth_token_hash'] = $tokenB;
    $linuxHealth = ['linux_health' => [
        'schema' => 'milepost.linux_health.v1', 'systemd_state' => 'running',
        'failed_unit_count' => 0, 'failed_units' => [], 'updates_available' => null,
        'reboot_required' => null, 'package_backend' => 'unknown', 'logged_in_users' => [],
        'logged_in_session_count' => 0, 'collection_status' => [],
    ]];
    $pdo->prepare('UPDATE agents SET capabilities_json=? WHERE id=?')->execute(['[]', $agentId]);
    lidb_check(lidb_refused(fn() => mp_inventory_store($pdo, $agent, $tenantId, $linuxHealth))
        && $pdo->query("SELECT data_json FROM inventory WHERE agent_id=$agentId")->fetchColumn() === $first
        && !$pdo->inTransaction(),
        'A3 locked-row capability clear beats the stale authenticated snapshot');
    $pdo->prepare('UPDATE agents SET capabilities_json=? WHERE id=?')->execute(['["linux_host_health"]', $agentId]);

    lidb_check(lidb_refused(fn() => mp_inventory_store($pdo, $agent, $otherTenantId, []))
        && !$pdo->inTransaction(),
        'A4 tenant/agent ownership mismatch rolls back');

    $pdo->exec("UPDATE tenants SET status='suspended' WHERE id=$tenantId");
    lidb_check(lidb_refused(fn() => mp_inventory_store($pdo, $agent, $tenantId, []))
        && !$pdo->inTransaction(),
        'A5 inactive tenant is refused before the agent write');

    $pdo->exec("UPDATE tenants SET status='active' WHERE id=$tenantId");
    $pdo->exec("UPDATE agents SET is_archived=1 WHERE id=$agentId");
    lidb_check(lidb_refused(fn() => mp_inventory_store($pdo, $agent, $tenantId, []))
        && !$pdo->inTransaction(),
        'A6 archived agent is refused under the active tenant lock');

    $pdo->exec("DELETE FROM inventory WHERE agent_id=$agentId");
    $pdo->exec("DELETE FROM agents WHERE id=$agentId");
    $pdo->exec("DELETE FROM tenants WHERE id IN ($tenantId,$otherTenantId)");
} catch (Throwable $e) {
    fwrite(STDERR, "Linux inventory DB fixture failed: {$e->getMessage()}\n");
    exit(2);
}

echo "\n" . ($fail === 0 ? 'LINUX INVENTORY DB TESTS PASSED' : 'LINUX INVENTORY DB TESTS FAILED')
    . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
