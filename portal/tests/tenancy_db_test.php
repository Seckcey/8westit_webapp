<?php
/**
 * Phase 7 / T-7 — TWO-TENANT EXECUTED ISOLATION SUITE. CLI only. Requires a REAL throwaway
 * MySQL/MariaDB — this is the suite that finally runs tenancy SQL against a database with TWO
 * tenants present, which no guard in this repository had ever done (T-SR pre-flight §5: five of
 * the six tenancy guards are text scanners; the sixth is deliberately DB-free).
 *
 *   php portal/tests/tenancy_db_test.php
 *
 * Connection comes from env (all optional): MILEPOST_TEST_DB_HOST (127.0.0.1),
 * MILEPOST_TEST_DB_PORT (3306), MILEPOST_TEST_DB_USER (root), MILEPOST_TEST_DB_PASS (''),
 * MILEPOST_TEST_DB_NAME (milepost_t7_test), and the mandatory destructive-test opt-in
 * MILEPOST_TEST_DB_ALLOW_DROP=YES. CI provides a digest-pinned mysql:8.0.46 service; locally, point
 * it only at a scratch server. The suite requires both the exact opt-in and a strict
 * `milepost_*test*` identifier before it DROPS AND RECREATES that database.
 *
 * AN UNREACHABLE DATABASE IS A FAILURE (exit 2), never a skip: a suite that silently doesn't run
 * protects nothing — the orphan-suite lesson this repository has now paid for three times.
 *
 * WHAT IS PROVEN HERE, per the §4 failure modes in docs/PHASE_7_TSR_PREFLIGHT_FINDINGS.md:
 * OR-precedence (including an EXECUTED demonstration that the naive unparenthesised append
 * leaks another tenant's rows with a clean 200-shaped result — the reason T-7 rejected central
 * rewriting), aliases, multiple scoped tables per statement, UNION branches, subqueries, clause
 * placement (GROUP BY / HAVING / ORDER BY / LIMIT / FOR UPDATE), positional-parameter sentinels,
 * UPDATE…JOIN, DELETE…FROM with a join, INSERT…SELECT, INSERT read-back of the tenant stamp, the
 * NOT NULL DEFAULT 1 fail-open write trap, cross-tenant write refusal, the runtime predicate
 * backstop executing before the driver, and the tenancy.php DB-backed helpers with two live
 * tenants. Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$dbHost = getenv('MILEPOST_TEST_DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('MILEPOST_TEST_DB_PORT') ?: '3306';
$dbUser = getenv('MILEPOST_TEST_DB_USER') ?: 'root';
$dbPass = getenv('MILEPOST_TEST_DB_PASS');
$dbPass = $dbPass === false ? '' : $dbPass;
$dbName = getenv('MILEPOST_TEST_DB_NAME') ?: 'milepost_t7_test';
$dropOptIn = getenv('MILEPOST_TEST_DB_ALLOW_DROP');

if (preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/', $dbName) !== 1 || $dropOptIn !== 'YES') {
    fwrite(STDERR, "REFUSING: destructive DB suite requires a safe milepost_*test* name and MILEPOST_TEST_DB_ALLOW_DROP=YES.\n");
    exit(2);
}

/* ── Private fixture tree (mirrors tenancy_test.php): the ACTUAL bootstrap.php + tenancy.php,
      with a test-only config.php pointing at the scratch database. The real portal/config is
      never touched. ─────────────────────────────────────────────────────────────────────────── */
$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-tenancy-db-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '' || is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true) || !@mkdir($root . '/portal/lib', 0700, true) || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'tenancy_readiness.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
$cfg = "<?php\nreturn ['db' => ['host' => " . var_export($dbHost, true) . ", 'port' => " . var_export($dbPort, true)
     . ", 'name' => " . var_export($dbName, true) . ", 'user' => " . var_export($dbUser, true)
     . ", 'pass' => " . var_export($dbPass, true) . ", 'charset' => 'utf8mb4']];\n";
if (file_put_contents($root . '/portal/config/config.php', $cfg) === false) {
    fwrite(STDERR, "could not write the fixture config\n"); exit(2);
}
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
    function mb_substr($s, $start, $len = null, $enc = null) { return substr((string)$s, (int)$start, $len === null ? null : (int)$len); }
}

/* ── Create the scratch database BEFORE loading the app (db() needs it to exist). ─────────────── */
try {
    $admin = new PDO("mysql:host=$dbHost;port=$dbPort;charset=utf8mb4", $dbUser, $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4");
    $admin = null;
} catch (Throwable $e) {
    fwrite(STDERR, "FAIL: no test database server reachable at $dbHost:$dbPort ({$e->getMessage()})\n"
        . "This suite REQUIRES a throwaway MySQL/MariaDB (see the header). An unreachable database is a\n"
        . "test FAILURE, never a skip.\n");
    exit(2);
}

require_once $root . '/portal/lib/tenancy_readiness.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$pdo = db();
$comSelect = static function (PDO $connection): int {
    $row = $connection->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM);
    if (!is_array($row) || !array_key_exists(1, $row)) throw new RuntimeException('Com_select unavailable');
    return (int)$row[1];
};

/* ── Runtime mode/schema invariant before T-2 exists. ──────────────────────────────────────────── */
t('mode/schema gate: legacy single is accepted before the tenant registry exists', tenant_mode($pdo) === 'single');
$CONFIG['tenancy'] = ['mode' => 'pool'];
$poolWithoutRegistryRefused = false;
try { tenant_mode($pdo); } catch (TenantModeSchemaMismatch $e) { $poolWithoutRegistryRefused = true; }
t('mode/schema gate: pool refuses before the tenant registry exists', $poolWithoutRegistryRefused);
$CONFIG['tenancy'] = ['mode' => 'single'];

/* ── Scratch schema: the scoped tables the shapes exercise + the inheriting parents. Minimal
      columns; tenant_id is NOT NULL DEFAULT 1 exactly like production (T-2 §10.2) so the
      fail-open INSERT trap can be demonstrated for real. ────────────────────────────────────── */
$ddl = [
    "CREATE TABLE tenants (id INT AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(64) NOT NULL UNIQUE,
        name VARCHAR(128) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'active') ENGINE=InnoDB",
    "CREATE TABLE clients (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        name VARCHAR(128) NOT NULL, archived TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB",
    "CREATE TABLE users (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        username VARCHAR(64) NOT NULL, email VARCHAR(190) NULL, is_active TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB",
    "CREATE TABLE scripts (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NULL,
        name VARCHAR(160) NOT NULL, language VARCHAR(20) NOT NULL DEFAULT 'powershell',
        body TEXT NULL, run_count INT NOT NULL DEFAULT 0, created_by INT NULL) ENGINE=InnoDB",
    "CREATE TABLE script_schedules (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        script_id INT NOT NULL, name VARCHAR(160) NOT NULL, is_enabled TINYINT NOT NULL DEFAULT 0,
        last_run_at DATETIME NULL) ENGINE=InnoDB",
    "CREATE TABLE automations (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        name VARCHAR(160) NOT NULL, script_id INT NOT NULL, is_enabled TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB",
    "CREATE TABLE automation_approval_decisions (id INT AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT NOT NULL DEFAULT 1) ENGINE=InnoDB",
    "CREATE TABLE maintenance_windows (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        name VARCHAR(128) NOT NULL, is_enabled TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB",
    "CREATE TABLE policies (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        name VARCHAR(128) NOT NULL, doc_json TEXT NULL) ENGINE=InnoDB",
    "CREATE TABLE policy_assignments (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        policy_id INT NOT NULL, scope_type VARCHAR(16) NOT NULL, scope_id INT NULL,
        is_enabled TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB",
    "CREATE TABLE alert_deliveries (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        alert_id INT NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'pending') ENGINE=InnoDB",
    "CREATE TABLE svc_outbox (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        alert_id INT NOT NULL, payload_json TEXT NULL, delivered_at DATETIME NULL) ENGINE=InnoDB",
    "CREATE TABLE tool_actions (id VARCHAR(64) PRIMARY KEY, tenant_id INT NULL,
        display_name VARCHAR(128) NOT NULL, is_enabled TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB",
    "CREATE TABLE software_licenses (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        product VARCHAR(128) NOT NULL) ENGINE=InnoDB",
    "CREATE TABLE patch_rollouts (id INT AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT NOT NULL DEFAULT 1) ENGINE=InnoDB",
    "CREATE TABLE audit_log (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NULL,
        action VARCHAR(64) NOT NULL DEFAULT '') ENGINE=InnoDB",
    "CREATE TABLE tenant_settings (tenant_id INT PRIMARY KEY, alert_email_to TEXT NULL) ENGINE=InnoDB",
    "CREATE TABLE agents (id INT AUTO_INCREMENT PRIMARY KEY, tenant_id INT NOT NULL DEFAULT 1,
        origin_tenant_id INT UNSIGNED NULL, origin_client_id INT UNSIGNED NULL,
        origin_client_name VARCHAR(128) NOT NULL DEFAULT '', reclaimed_at DATETIME NULL,
        client_id INT NULL, hostname VARCHAR(128) NOT NULL, display_name VARCHAR(128) NULL,
        site_id INT NULL, group_id INT NULL, policy_etag VARCHAR(64) NULL,
        is_archived TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB",
    "CREATE TABLE alerts (id INT AUTO_INCREMENT PRIMARY KEY, agent_id INT NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'open',
        acked_at DATETIME NULL, acked_by INT NULL, resolved_at DATETIME NULL) ENGINE=InnoDB",
    "CREATE TABLE enrollment_keys (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT NULL,
        label VARCHAR(128) NOT NULL DEFAULT '', key_value VARCHAR(64) NOT NULL,
        is_active TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB",
    "CREATE TABLE device_groups (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT NOT NULL,
        name VARCHAR(128) NOT NULL) ENGINE=InnoDB",
    "CREATE TABLE agent_patch_status (agent_id INT PRIMARY KEY, pending_count INT NOT NULL DEFAULT 0,
        critical_count INT NOT NULL DEFAULT 0) ENGINE=InnoDB",
    "CREATE TABLE inventory (agent_id INT PRIMARY KEY, data_json TEXT NULL) ENGINE=InnoDB",
    "CREATE TABLE lan_nodes (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT NULL,
        ip VARCHAR(15) NOT NULL, mac VARCHAR(17) NULL, is_online TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB",
    "CREATE TABLE lan_deploy_creds (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT NOT NULL,
        label VARCHAR(64) NOT NULL, username VARCHAR(64) NOT NULL) ENGINE=InnoDB",
    "CREATE TABLE sites (id INT AUTO_INCREMENT PRIMARY KEY, client_id INT NOT NULL,
        name VARCHAR(128) NOT NULL) ENGINE=InnoDB",
];
foreach ($ddl as $stmt) $pdo->exec($stmt);

/* ── Seed: tenant 1 (house) and tenant 2 (drill), with DISTINGUISHABLE sentinel rows. ─────────── */
$pdo->exec("INSERT INTO tenants (id, slug, name, status) VALUES (1,'8west','8 West','active')");
$houseSnapshot = mp_pool_preflight_snapshot($pdo);
t('pool preflight SQL: an empty house-only schema is GO before activation',
    mp_pool_preflight_decide($houseSnapshot, 'single')['ok'] === true);
$CONFIG['tenancy'] = ['mode' => 'definitely-invalid'];
$malformedModeRefused = false;
try { tenant_mode($pdo); } catch (TenantModeInvalid $e) { $malformedModeRefused = true; }
t('rollback recovery: normal runtime resolution refuses a malformed explicit mode', $malformedModeRefused);
$rollbackSnapshot = mp_pool_house_snapshot($pdo);
$rollbackDecision = mp_pool_house_decide($rollbackSnapshot);
t('rollback recovery: mode-independent house proof is safe GO and closes its transaction',
    $rollbackDecision['ok'] === true
    && !array_key_exists('runtime_mode', $rollbackSnapshot)
    && $rollbackSnapshot['safety_recheck_stable'] === true
    && !$pdo->inTransaction());
$CONFIG['tenancy'] = ['mode' => 'single'];
$pdo->exec("INSERT INTO agents (id, tenant_id, client_id, hostname, origin_tenant_id, origin_client_id, origin_client_name, reclaimed_at, is_archived)
    VALUES (99, 1, NULL, 'RECLAIMED-HISTORY', 2, 21, 'Former tenant client', NOW(), 1)");
$reclaimedSnapshot = mp_pool_house_snapshot($pdo);
$reclaimedDecision = mp_pool_house_decide($reclaimedSnapshot);
t('rollback recovery: a house-stamped device with non-house reclaim history is NO-GO',
    $reclaimedDecision['ok'] === false
    && $reclaimedSnapshot['reclaimed_nonhouse_agents'] === 1
    && array_keys(array_filter($reclaimedDecision['checks'], static fn($ok): bool => $ok === false))
        === ['no_reclaimed_tenant_history']
    && !$pdo->inTransaction());
$pdo->exec('DELETE FROM agents WHERE id=99');
$pdo->exec("INSERT INTO audit_log (id, tenant_id, action) VALUES (99, 1, 'tenant_create')");
$admissionSnapshot = mp_pool_house_snapshot($pdo);
$admissionDecision = mp_pool_house_decide($admissionSnapshot);
t('rollback recovery: historical tenant admission remains NO-GO after current rows are house-only',
    $admissionDecision['ok'] === false
    && $admissionSnapshot['tenant_count'] === 1
    && $admissionSnapshot['foreign_owner_rows'] === 0
    && $admissionSnapshot['tenant_admission_events'] === 1
    && array_keys(array_filter($admissionDecision['checks'], static fn($ok): bool => $ok === false))
        === ['no_prior_tenant_admission']
    && !$pdo->inTransaction());
$pdo->exec("DELETE FROM audit_log WHERE id=99 AND tenant_id=1 AND action='tenant_create'");
$pdo->exec("INSERT INTO tenants (id, slug, name, status) VALUES (2,'drill','Drill MSP','active')");
$pdo->exec("INSERT INTO clients (id, tenant_id, name, archived) VALUES
    (11, 1, 'Zed Corp T1', 0), (12, 1, 'alpha T1', 1),
    (21, 2, 'Bravo T2', 0),   (22, 2, 'atlas T2', 1)");
$pdo->exec("INSERT INTO users (id, tenant_id, username) VALUES (1,1,'frank'), (2,2,'mallory')");
$pdo->exec("INSERT INTO scripts (id, tenant_id, name, created_by) VALUES
    (1, NULL, 'builtin-audit', NULL), (2, 1, 'one-fix', 1), (3, 2, 'two-fix', 2)");
$pdo->exec("INSERT INTO script_schedules (id, tenant_id, script_id, name, is_enabled) VALUES
    (1, 1, 2, 'sched-one', 1), (2, 2, 3, 'sched-two', 1), (3, 2, 1, 'sched-two-builtin', 1)");
$pdo->exec("INSERT INTO agents (id, tenant_id, client_id, hostname, site_id, group_id) VALUES
    (101, 1, 11, 'PC-ONE', 1, 1), (201, 2, 21, 'PC-TWO', 2, 2)");
$pdo->exec("INSERT INTO alerts (id, agent_id, status) VALUES (1, 101, 'open'), (2, 201, 'open'), (3, 201, 'open')");
$pdo->exec("INSERT INTO enrollment_keys (id, client_id, label, key_value, is_active) VALUES
    (1, 11, 'key-one', REPEAT('1',64), 1), (2, 21, 'key-two', REPEAT('2',64), 1),
    (3, NULL, 'orphan', REPEAT('9',64), 1)");
$pdo->exec("INSERT INTO device_groups (id, client_id, name) VALUES (1, 11, 'grp-one'), (2, 21, 'grp-two')");
$pdo->exec("INSERT INTO agent_patch_status (agent_id, pending_count, critical_count) VALUES (101, 3, 1), (201, 99, 9)");
$pdo->exec("INSERT INTO inventory (agent_id, data_json) VALUES (101, '{\"software\":[{\"name\":\"T1-App\"}]}'), (201, '{\"software\":[{\"name\":\"T2-App\"}]}')");
$pdo->exec("INSERT INTO lan_nodes (id, client_id, ip, mac, is_online) VALUES
    (1, 11, '10.0.1.5', '00:11:22:33:44:55', 1),
    (2, 21, '10.0.2.5', '00:11:22:33:44:66', 1)");
$pdo->exec("INSERT INTO lan_deploy_creds (id, client_id, label, username) VALUES (1, 11, 'cred-one', 'admin1'), (2, 21, 'cred-two', 'admin2')");
$pdo->exec("INSERT INTO sites (id, client_id, name) VALUES (1, 11, 'site-one'), (2, 21, 'site-two')");
$pdo->exec("INSERT INTO svc_outbox (id, tenant_id, alert_id) VALUES (1, 1, 1), (2, 2, 2)");
$pdo->exec("INSERT INTO tenant_settings (tenant_id, alert_email_to) VALUES (2, '[\"drill@t2.example\"]')");

/* ── Runtime mode/schema invariant after two tenants exist. ────────────────────────────────────── */
$singleWithTwoRefused = false;
try { tenant_mode($pdo); } catch (TenantModeSchemaMismatch $e) { $singleWithTwoRefused = true; }
t('mode/schema gate: single refuses once a second tenant exists (unsafe rollback is blocked)', $singleWithTwoRefused);
$CONFIG['tenancy'] = ['mode' => 'pool'];
t('mode/schema gate: pool accepts the valid two-tenant registry', tenant_mode($pdo) === 'pool');
$cachedBefore = $comSelect($pdo);
tenant_mode();
tenant_mode();
$cachedAfter = $comSelect($pdo);
t('mode/schema gate: repeated normal resolution performs one registry assertion per request',
    $cachedAfter - $cachedBefore === 1);
$explicitBefore = $comSelect($pdo);
tenant_mode($pdo);
tenant_mode($pdo);
$explicitAfter = $comSelect($pdo);
t('mode/schema gate: explicit-PDO preflight/test calls deliberately bypass the request cache',
    $explicitAfter - $explicitBefore === 2);
$twoTenantSnapshot = mp_pool_preflight_snapshot($pdo);
t('pool preflight SQL: a populated two-tenant schema is NO-GO for the house-only stage',
    mp_pool_preflight_decide($twoTenantSnapshot, 'pool')['ok'] === false
    && $twoTenantSnapshot['tenant_count'] === 2
    && $twoTenantSnapshot['foreign_owner_rows'] > 0);
$pdo->exec('DELETE FROM tenants WHERE id = 2');
$CONFIG['tenancy'] = ['mode' => 'single'];
t('mode/schema gate: single accepts exactly the active 8 West house row', tenant_mode($pdo) === 'single');
$pdo->exec("INSERT INTO tenants (id, slug, name, status) VALUES (2,'drill','Drill MSP','active')");
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=1");
$houseInactiveRefused = false;
try { tenant_mode($pdo); } catch (TenantModeSchemaMismatch $e) { $houseInactiveRefused = true; }
t('mode/schema gate: an inactive house anchor refuses even in single mode', $houseInactiveRefused);
$pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
$CONFIG['tenancy'] = ['mode' => 'pool'];

echo "tenancy T-7: executed two-tenant isolation against " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";

/* ── 1) OR precedence — the single most important case (§4). ──────────────────────────────────── */
$good = tenant_prepare($pdo, "SELECT name FROM clients WHERE (archived=0 OR name LIKE 'a%') AND tenant_id = ?", 1);
$good->execute([1]);
$names = array_column($good->fetchAll(), 'name');
sort($names);
t('OR precedence, parenthesised: tenant 1 sees exactly its two rows', $names === ['Zed Corp T1', 'alpha T1']);

$good2 = tenant_prepare($pdo, "SELECT name FROM clients WHERE (archived=0 OR name LIKE 'a%') AND tenant_id = ?", 2);
$good2->execute([2]);
$names2 = array_column($good2->fetchAll(), 'name');
sort($names2);
t('OR precedence, parenthesised: tenant 2 sees exactly its two rows', $names2 === ['Bravo T2', 'atlas T2']);

// THE TRAP, EXECUTED: the naive append carries a tenant_id token (so no textual checker can refuse
// it) yet AND binds tighter than OR — the first branch escapes the scope and returns another
// tenant's row with a perfectly normal result. This is the measured reason T-7 rejected central
// rewriting: a rewriter wrong about THIS fails open, silently.
$naive = tenant_prepare($pdo, "SELECT name FROM clients WHERE archived=0 OR name LIKE 'a%' AND tenant_id = ?", 1);
$naive->execute([1]);
$leak = array_column($naive->fetchAll(), 'name');
t('OR precedence, naive append: EXECUTED PROOF it leaks the other tenant\'s row',
    in_array('Bravo T2', $leak, true) && count($leak) > 2);

/* ── 2) Aliases. ──────────────────────────────────────────────────────────────────────────────── */
$al = tenant_prepare($pdo, 'SELECT c.name FROM clients c WHERE c.tenant_id = ? ORDER BY c.id', 2);
$al->execute([2]);
t('alias-qualified predicate scopes correctly', array_column($al->fetchAll(), 'name') === ['Bravo T2', 'atlas T2']);

/* ── 3) Several scoped tables in one JOIN — every one scoped. ─────────────────────────────────── */
$mj = tenant_prepare($pdo,
    'SELECT ss.name FROM script_schedules ss JOIN scripts s ON s.id = ss.script_id AND (s.tenant_id IS NULL OR s.tenant_id = ?)
      WHERE ss.tenant_id = ? ORDER BY ss.id', 2);
$mj->execute([2, 2]);
t('multi-table join: tenant 2 sees only its schedules (own + builtin scripts)',
    array_column($mj->fetchAll(), 'name') === ['sched-two', 'sched-two-builtin']);

/* ── 4) UNION — each branch predicated; a one-token version is REFUSED before the driver. ─────── */
$un = tenant_prepare($pdo,
    'SELECT name FROM clients c WHERE c.tenant_id = ? AND archived = 0
     UNION SELECT name FROM clients c WHERE c.tenant_id = ? AND archived = 1', 1);
$un->execute([1, 1]);
$unNames = array_column($un->fetchAll(), 'name');
sort($unNames);
t('UNION with a predicate per branch stays scoped', $unNames === ['Zed Corp T1', 'alpha T1']);

$refused = false;
try {
    tenant_prepare($pdo, "SELECT name FROM clients c WHERE c.tenant_id = ? UNION SELECT name FROM clients c WHERE archived = 0", 1);
} catch (TenantPredicateMissing $e) { $refused = true; }
t('UNION with one token for two branches is refused BEFORE the driver', $refused === true);

/* ── 5) Subquery re-opening a scoped table. ───────────────────────────────────────────────────── */
$sq = tenant_prepare($pdo,
    'SELECT u.username FROM users u WHERE u.tenant_id = ? AND u.id IN (SELECT s.created_by FROM scripts s WHERE s.tenant_id = ?)', 2);
$sq->execute([2, 2]);
t('subquery: tenant 2 resolves only its own author', array_column($sq->fetchAll(), 'username') === ['mallory']);

/* ── 6) Clause placement: GROUP BY / HAVING / ORDER BY / LIMIT, and FOR UPDATE in a txn. ──────── */
$gp = tenant_prepare($pdo,
    'SELECT archived, COUNT(*) AS n FROM clients WHERE tenant_id = ? GROUP BY archived HAVING COUNT(*) >= 1 ORDER BY archived LIMIT 10', 1);
$gp->execute([1]);
$agg = $gp->fetchAll();
t('GROUP BY / HAVING / ORDER BY / LIMIT survive with the predicate in place',
    count($agg) === 2 && (int)$agg[0]['n'] === 1 && (int)$agg[1]['n'] === 1);

$pdo->beginTransaction();
$fu = tenant_prepare($pdo, 'SELECT id FROM scripts WHERE id = ? AND (tenant_id IS NULL OR tenant_id = ?) FOR UPDATE', 1);
$fu->execute([2, 1]);
t('FOR UPDATE lock read works with the catalogue predicate', (int)$fu->fetchColumn() === 2);
$pdo->rollBack();

/* ── 7) Positional sentinels: every value lands in the slot intended. ─────────────────────────── */
$ps = tenant_prepare($pdo, 'SELECT name FROM clients WHERE name = ? AND tenant_id = ? LIMIT ?', 1);
$ps->execute(['Zed Corp T1', 1, 1]);
t('sentinels: (name, tenant, limit) each land in their own slot', $ps->fetchColumn() === 'Zed Corp T1');

// JOIN-ON tenant parameter binds BEFORE the WHERE parameter (SQL text order), never after.
$po = tenant_prepare($pdo,
    'SELECT k.label FROM enrollment_keys k JOIN clients c ON c.id = k.client_id AND c.tenant_id = ? WHERE k.id = ?', 2);
$po->execute([2, 2]);
t('sentinels: a JOIN-ON tenant param precedes the WHERE param', $po->fetchColumn() === 'key-two');
$po->execute([1, 2]);   // swap the tenant: same key id now resolves to nothing
t('sentinels: swapping the tenant value alone empties the result', $po->fetch() === false);

/* ── 8) UPDATE … JOIN (the deploy.php toggle shape). ──────────────────────────────────────────── */
$up = tenant_prepare($pdo, 'UPDATE enrollment_keys k JOIN clients c ON c.id = k.client_id AND c.tenant_id = ? SET k.is_active = 0 WHERE k.id = ?', 1);
$up->execute([1, 2]);   // tenant 1 attempts to deactivate tenant 2's key
t('UPDATE…JOIN: tenant 1 cannot touch tenant 2\'s key', $up->rowCount() === 0
    && (int)$pdo->query('SELECT is_active FROM enrollment_keys WHERE id = 2')->fetchColumn() === 1);
$up->execute([2, 2]);   // its owner can
t('UPDATE…JOIN: the owning tenant\'s same statement lands', (int)$pdo->query('SELECT is_active FROM enrollment_keys WHERE id = 2')->fetchColumn() === 0);

/* ── 9) DELETE … FROM with a join (the policies.php group-delete shape). ──────────────────────── */
$dg = tenant_prepare($pdo, 'DELETE g FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? WHERE g.id = ?', 1);
$dg->execute([1, 2]);   // tenant 1 attempts tenant 2's group
t('DELETE…FROM: tenant 1 cannot delete tenant 2\'s group',
    (int)$pdo->query('SELECT COUNT(*) FROM device_groups WHERE id = 2')->fetchColumn() === 1);
$dg->execute([1, 1]);
t('DELETE…FROM: the owner\'s delete lands', (int)$pdo->query('SELECT COUNT(*) FROM device_groups WHERE id = 1')->fetchColumn() === 0);

/* ── 10) INSERT … SELECT with the stamp carried from the source rows. ─────────────────────────── */
tenant_query($pdo,
    'INSERT INTO alert_deliveries (alert_id, tenant_id) SELECT o.alert_id, o.tenant_id FROM svc_outbox o WHERE o.tenant_id = ?',
    [2], 2);
$ins = $pdo->query('SELECT alert_id, tenant_id FROM alert_deliveries')->fetchAll();
t('INSERT…SELECT: only the bound tenant\'s outbox rows copied, stamp preserved',
    count($ins) === 1 && (int)$ins[0]['tenant_id'] === 2 && (int)$ins[0]['alert_id'] === 2);

/* ── 11) INSERT read-back + the DEFAULT-1 fail-open trap, demonstrated for real. ──────────────── */
tenant_query($pdo, 'INSERT INTO clients (tenant_id, name) VALUES (?, ?)', [2, 'Readback T2'], 2);
$rb = $pdo->query("SELECT tenant_id FROM clients WHERE name = 'Readback T2'")->fetchColumn();
t('INSERT read-back: the stamped row records the bound tenant', (int)$rb === 2);

$pdo->exec("INSERT INTO clients (name) VALUES ('Unstamped Row')");   // raw, omitting tenant_id
$trap = $pdo->query("SELECT tenant_id FROM clients WHERE name = 'Unstamped Row'")->fetchColumn();
t('the DEFAULT trap is real: an unstamped INSERT lands in tenant 1 with no error', (int)$trap === 1);
$refusedIns = false;
try { tenant_prepare($pdo, 'INSERT INTO clients (name) VALUES (?)', 2); }
catch (TenantPredicateMissing $e) { $refusedIns = true; }
t('…which is why the seam refuses an INSERT that does not name tenant_id', $refusedIns === true);

/* ── 12) Fail-closed shape: the wrong tenant gets an EMPTY result, never an error, never rows. ── */
$fc = tenant_prepare($pdo, 'SELECT id FROM software_licenses WHERE tenant_id = ?', 2);
$fc->execute([2]);
t('a tenant with no rows reads an empty set, not an error', $fc->fetchAll() === []);

/* ── 13) Catalogue reads: NULL means "ships with the product", visible to every tenant. ───────── */
$cat = tenant_prepare($pdo, 'SELECT name FROM scripts WHERE tenant_id IS NULL OR tenant_id = ? ORDER BY id', 2);
$cat->execute([2]);
t('catalogue: tenant 2 sees the built-in plus its own, never tenant 1\'s',
    array_column($cat->fetchAll(), 'name') === ['builtin-audit', 'two-fix']);

/* ── 14) Cross-tenant write refusal on the plain UPDATE shape. ────────────────────────────────── */
$xw = tenant_prepare($pdo, 'UPDATE users SET username = ? WHERE id = ? AND tenant_id = ?', 2);
$xw->execute(['stolen', 1, 2]);   // tenant 2 attempts tenant 1's user row
t('cross-tenant UPDATE matches nothing', $xw->rowCount() === 0
    && $pdo->query('SELECT username FROM users WHERE id = 1')->fetchColumn() === 'frank');

/* ── 15) The runtime backstop executes here too: unpredicated SQL never reaches MySQL. ────────── */
$refusedSel = false;
try { tenant_query($pdo, 'SELECT * FROM policies WHERE id = ?', [1], 1); }
catch (TenantPredicateMissing $e) { $refusedSel = true; }
t('an unpredicated scoped statement is refused before the driver, on a real connection', $refusedSel === true);

/* ── 16) The tenancy.php DB-backed helpers, with two live tenants. ────────────────────────────── */
t('mp_active_tenants sees both active tenants', mp_active_tenants($pdo) === [1, 2]);
$pdo->exec("UPDATE tenants SET status = 'suspended' WHERE id = 2");
t('a suspended tenant leaves the cron fan-out list', mp_active_tenants($pdo) === [1]);
$pdo->exec("UPDATE tenants SET status = 'active' WHERE id = 2");

$reg = tenant_registry_lookup('drill', $pdo);
t('tenant_registry_lookup resolves the slug to its row', is_array($reg) && (int)$reg['id'] === 2);

$rcp = mp_alert_recipients($pdo, 2);
t('mp_alert_recipients: tenant 2 reads only its own stored address', $rcp['email_to'] === ['drill@t2.example'] && $rcp['webhooks'] === []);

$GLOBALS['CONFIG']['tenancy'] = ['mode' => 'pool'];
t('mp_agent_tenant_lineage (pool): a device resolves to its own tenant', mp_agent_tenant_lineage($pdo, 201) === 2);
t('mp_agent_tenant_lineage (pool): an unknown device resolves to null', mp_agent_tenant_lineage($pdo, 999) === null);
$GLOBALS['CONFIG']['tenancy'] = null;

/* ── 17) tenant_scope drives the ambient tenant end-to-end against the database. ──────────────── */
$scoped = tenant_scope(2, static function () use ($pdo): array {
    $st = tenant_query($pdo, 'SELECT name FROM clients WHERE tenant_id = ? AND archived = 0 ORDER BY id', [tenant_require()]);
    return array_column($st->fetchAll(), 'name');
});
t('tenant_scope + tenant_require read only the bound tenant\'s rows', $scoped === ['Bravo T2', 'Readback T2']);

/* ── 18) T-SR: inheriting-table read surfaces must not leak across tenants. ─────────────────────── */
// The exact SQL shapes from the T-SR fixes. patch/software touch ONLY inheriting tables
// (agent_patch_status, inventory, agents) — none is in tenant_scoped_tables() — so they scope with an
// explicit join predicate on a RAW db()->prepare(), exactly as the production code does. Routing an
// inheriting-only statement through the seam is refused (TenantNotScoped) by design, which is why these
// three cases use db()->prepare() while the clients-joined reads below use tenant_prepare().

$patchNull = db()->prepare(
    'SELECT aps.agent_id, aps.pending_count FROM agent_patch_status aps
     JOIN agents a ON a.id = aps.agent_id AND a.tenant_id = ?');
$patchNull->execute([1]);
t('T-SR patch_fleet(null): tenant 1 sees only its own patch rows',
    array_column($patchNull->fetchAll(), 'pending_count') === [3]);

$patchClient = db()->prepare(
    'SELECT aps.agent_id, aps.pending_count FROM agent_patch_status aps
     JOIN agents a ON a.id = aps.agent_id
     WHERE a.client_id = ? AND a.tenant_id = ? AND a.is_archived = 0');
$patchClient->execute([21, 1]);   // tenant 1 asks for tenant 2's client
$patchClient2 = db()->prepare(
    'SELECT aps.agent_id, aps.pending_count FROM agent_patch_status aps
     JOIN agents a ON a.id = aps.agent_id
     WHERE a.client_id = ? AND a.tenant_id = ? AND a.is_archived = 0');
$patchClient2->execute([21, 2]);  // tenant 2 asks for its own client
t('T-SR patch_fleet(clientId): wrong tenant returns nothing, owner sees its row',
    $patchClient->fetchAll() === [] && array_column($patchClient2->fetchAll(), 'pending_count') === [99]);

$sw = db()->prepare(
    'SELECT i.agent_id, i.data_json FROM inventory i
     JOIN agents a ON a.id = i.agent_id AND a.tenant_id = ? AND a.is_archived = 0');
$sw->execute([2]);
$swRows = $sw->fetchAll();
t('T-SR software_device_lists(): tenant 2 reads only its own inventory',
    count($swRows) === 1 && strpos((string)$swRows[0]['data_json'], 'T2-App') !== false);

$lnSingle = tenant_prepare($pdo,
    'SELECT n.ip FROM lan_nodes n
     JOIN clients c ON c.id = n.client_id AND c.tenant_id = ?
     WHERE n.id = ?', 1);   // acting tenant 1 satisfies the seam scope gate; the ? binds the same value
$lnSingle->execute([1, 2]);   // tenant 1 asks for tenant 2's node
t('T-SR lan_nodes single-node read: foreign node is invisible',
    $lnSingle->fetchAll() === []);

$lnMulti = tenant_prepare($pdo,
    'SELECT n.ip FROM lan_nodes n
     JOIN clients c ON c.id = n.client_id AND c.tenant_id = ?
     WHERE n.client_id <=> ? AND n.ip LIKE ? AND n.is_online = 1', 1);
$lnMulti->execute([1, 11, '10.0.%.%']);   // tenant 1 targeting its own client 11 (mirrors the deploy read)
t('T-SR lan_nodes multi-node read: only this tenant\'s nodes (tenant 2\'s node excluded despite matching ip)',
    array_column($lnMulti->fetchAll(), 'ip') === ['10.0.1.5']);

$lcr = tenant_prepare($pdo,
    'SELECT cr.id, cr.label FROM lan_deploy_creds cr
     JOIN clients c ON c.id = cr.client_id AND c.tenant_id = ?
     ORDER BY cr.label', 2);
$lcr->execute([2]);
t('T-SR ld_creds_all(): tenant 2 sees only its own deploy credential metadata',
    array_column($lcr->fetchAll(), 'label') === ['cred-two']);

$siteExist = tenant_prepare($pdo,
    'SELECT s.name AS n FROM sites s JOIN clients c ON c.id = s.client_id AND c.tenant_id = ? WHERE s.id = ?', 1);
$siteExist->execute([1, 2]);   // tenant 1 asks for tenant 2's site
t('T-SR Westy site scope: foreign site resolves as absent',
    $siteExist->fetchColumn() === false);

$grpExist = tenant_prepare($pdo,
    'SELECT g.name AS n FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? WHERE g.id = ?', 2);
$grpExist->execute([2, 1]);   // tenant 2 asks for tenant 1's group
t('T-SR Westy group scope: foreign group resolves as absent',
    $grpExist->fetchColumn() === false);

$devExist = db()->prepare('SELECT display_name, hostname FROM agents WHERE id = ? AND is_archived = 0 AND tenant_id = ?');
$devExist->execute([101, 2]);   // tenant 2 asks for tenant 1's device
t('T-SR Westy device scope: foreign device resolves as absent',
    $devExist->fetchAll() === []);

/* ── 19) T-SR remediation: the two EXECUTED drill leaks (2026-08-10 NO-GO), pinned red-green. ──── */
// Leak #1 (cross-tenant MUTATION): alert ack/resolve carried no lineage predicate. The fixed shapes
// are the EXACT production SQL from lib/alerts.php alert_ack()/alert_manual_resolve(): the UPDATE
// proves alert → agents.tenant_id ownership in an EXISTS. `alerts` is inheriting-only, so these are
// raw db()->prepare() — the seam cannot see them, which is exactly how the leak shipped.
$ack = db()->prepare("UPDATE alerts SET status='acked', acked_at=?, acked_by=? WHERE id=? AND status='open'
                        AND EXISTS (SELECT 1 FROM agents g WHERE g.id = alerts.agent_id AND g.tenant_id = ?)");
$ack->execute([gmdate('Y-m-d H:i:s'), 2, 1, 2]);   // tenant 2's admin acks tenant 1's alert 1
t('T-SR remediation: cross-tenant alert ack transitions ZERO rows',
    $ack->rowCount() === 0
    && $pdo->query('SELECT status FROM alerts WHERE id = 1')->fetchColumn() === 'open');

// Non-vacuous: the PRE-remediation shape (no lineage predicate) DID ack the foreign alert — the
// drill's executed proof, reproduced so this suite fails if the predicate is ever dropped.
$ackNaive = db()->prepare("UPDATE alerts SET status='acked', acked_at=?, acked_by=? WHERE id=? AND status='open'");
$ackNaive->execute([gmdate('Y-m-d H:i:s'), 2, 1]);
t('T-SR remediation: EXECUTED PROOF the pre-fix ack shape leaked (the predicate is load-bearing)',
    $ackNaive->rowCount() === 1);
$pdo->exec("UPDATE alerts SET status='open', acked_at=NULL, acked_by=NULL WHERE id=1");   // restore

$ack->execute([gmdate('Y-m-d H:i:s'), 1, 1, 1]);   // the owner's ack still lands
t('T-SR remediation: the owning tenant\'s ack lands unchanged', $ack->rowCount() === 1);
$pdo->exec("UPDATE alerts SET status='open', acked_at=NULL, acked_by=NULL WHERE id=1");

$res = db()->prepare("UPDATE alerts SET status='resolved', resolved_at=? WHERE id=? AND status IN('open','acked')
                        AND EXISTS (SELECT 1 FROM agents g WHERE g.id = alerts.agent_id AND g.tenant_id = ?)");
$res->execute([gmdate('Y-m-d H:i:s'), 1, 2]);   // tenant 2 resolves tenant 1's alert
t('T-SR remediation: cross-tenant alert resolve transitions ZERO rows',
    $res->rowCount() === 0 && $pdo->query('SELECT status FROM alerts WHERE id = 1')->fetchColumn() === 'open');
$res->execute([gmdate('Y-m-d H:i:s'), 1, 1]);
t('T-SR remediation: the owning tenant\'s resolve lands unchanged',
    $res->rowCount() === 1 && $pdo->query('SELECT status FROM alerts WHERE id = 1')->fetchColumn() === 'resolved');
$pdo->exec("UPDATE alerts SET status='open', resolved_at=NULL WHERE id=1");

// Leak #2 (cross-tenant READ): the automation.php scope-picker tree disclosed every tenant's
// sites/groups/agents. The fixed shapes are the exact production SQL. Case 9 deliberately deleted
// tenant 1's group to exercise DELETE...JOIN; restore it before this proof so ALL THREE selector
// branches have a foreign row that an omitted predicate would reveal.
$pdo->exec("INSERT INTO device_groups (id, client_id, name) VALUES (1, 11, 'grp-one-restored')");
$treeSites = tenant_prepare($pdo, 'SELECT s.id, s.name FROM sites s JOIN clients c ON c.id = s.client_id AND c.tenant_id = ? ORDER BY s.name', 2);
$treeSites->execute([2]);
$treeGroups = tenant_prepare($pdo, 'SELECT g.id, g.name FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? ORDER BY g.name', 2);
$treeGroups->execute([2]);
$treeAgents = db()->prepare("SELECT id, COALESCE(NULLIF(display_name,''), hostname) AS name FROM agents WHERE is_archived=0 AND tenant_id=? ORDER BY name");
$treeAgents->execute([2]);
t('T-SR remediation: the scope-picker tree is tenant-bounded (sites/groups/agents)',
    array_column($treeSites->fetchAll(), 'name') === ['site-two']
    && array_column($treeGroups->fetchAll(), 'name') === ['grp-two']
    && array_column($treeAgents->fetchAll(), 'name') === ['PC-TWO']);

// Non-vacuous: every pre-fix raw branch disclosed both tenants in one page body.
$treeNaiveSites = array_column($pdo->query('SELECT name FROM sites ORDER BY name')->fetchAll(), 'name');
$treeNaiveGroups = array_column($pdo->query('SELECT name FROM device_groups ORDER BY name')->fetchAll(), 'name');
$treeNaiveAgents = array_column($pdo->query("SELECT COALESCE(NULLIF(display_name,''), hostname) AS name FROM agents WHERE is_archived=0 ORDER BY name")->fetchAll(), 'name');
t('T-SR remediation: EXECUTED PROOF the pre-fix picker read leaked every tenant\'s sites/groups/agents',
    $treeNaiveSites === ['site-one', 'site-two']
    && $treeNaiveGroups === ['grp-one-restored', 'grp-two']
    && $treeNaiveAgents === ['PC-ONE', 'PC-TWO']);

// §10.4 leads, same class: the mw_save scope-existence checks and the member_set group read now
// answer OWNERSHIP — a foreign id reads as absent, killing the existence oracle.
$mwSite = tenant_prepare($pdo, 'SELECT s.id FROM sites s JOIN clients c ON c.id = s.client_id AND c.tenant_id = ? WHERE s.id = ?', 2);
$mwSite->execute([2, 1]);   // tenant 2 names tenant 1's site as a maintenance-window scope
$mwDev = db()->prepare('SELECT id FROM agents WHERE id=? AND tenant_id=?');
$mwDev->execute([101, 2]);  // tenant 2 names tenant 1's device
t('T-SR remediation: mw_save scope checks read foreign site/device ids as absent',
    $mwSite->fetch() === false && $mwDev->fetch() === false);

/* ── 20) T-SR remediation ROUND 2: the seven defects the post-fix adversarial sweep found. ────── */
// A five-lens sweep of the portal (25 candidates, each adversarially verified by an independent
// agent instructed to refute it) found seven MORE reachable cross-tenant defects on inheriting
// tables that round 1 did not touch. These pin the fixed SQL shapes.

// 20a — THE WORST ONE. policy_agents_for_scope('global') fanned out over EVERY tenant's devices,
// and its ids fed refresh_agent_policy_etag()'s equally unpredicated UPDATE. So one tenant
// assigning an ordinary "Everyone (global)" policy REWROTE agents.policy_etag across every other
// tenant's fleet — the RT "policy changed, refetch" signal. A routine action, no id guessing.
$globalScoped = db()->prepare('SELECT id FROM agents WHERE is_archived = 0 AND tenant_id = ?');
$globalScoped->execute([2]);
t('T-SR r2: the global policy fan-out returns ONLY the acting tenant\'s devices',
    array_map('intval', array_column($globalScoped->fetchAll(), 'id')) === [201]);

$globalNaive = $pdo->query('SELECT id FROM agents WHERE is_archived = 0')->fetchAll();
t('T-SR r2: EXECUTED PROOF the pre-fix global fan-out reached every tenant\'s devices',
    array_map('intval', array_column($globalNaive, 'id')) === [101, 201]);

foreach ([
    'client' => ['client_id', 21, 11],
    'site'   => ['site_id', 2, 1],
    'group'  => ['group_id', 2, 1],
    'device' => ['id', 201, 101],
] as $scope => [$column, $ownScopeId, $foreignScopeId]) {
    $ownScope = db()->prepare("SELECT id FROM agents WHERE is_archived = 0 AND $column = ? AND tenant_id = ?");
    $ownScope->execute([$ownScopeId, 2]);
    $foreignScope = db()->prepare("SELECT id FROM agents WHERE is_archived = 0 AND $column = ? AND tenant_id = ?");
    $foreignScope->execute([$foreignScopeId, 2]);
    $naiveScope = db()->prepare("SELECT id FROM agents WHERE is_archived = 0 AND $column = ?");
    $naiveScope->execute([$foreignScopeId]);
    t("T-SR r2 F1: the $scope fan-out keeps own scope working and rejects a real foreign scope",
        array_map('intval', array_column($ownScope->fetchAll(), 'id')) === [201]
        && $foreignScope->fetchAll() === []
        && array_map('intval', array_column($naiveScope->fetchAll(), 'id')) === [101]);
}

// The write it feeds must also refuse a foreign device, even if a bad id reaches it.
$etagW = db()->prepare('UPDATE agents SET policy_etag = ? WHERE id = ? AND tenant_id = ?');
$etagW->execute(['tenant2-etag', 101, 2]);   // tenant 2 tries to stamp tenant 1's device
t('T-SR r2: the policy_etag write cannot touch another tenant\'s device',
    $etagW->rowCount() === 0
    && $pdo->query('SELECT policy_etag FROM agents WHERE id = 101')->fetchColumn() === null);
$etagW->execute(['own-etag', 201, 2]);
t('T-SR r2: the owning tenant\'s policy_etag write lands (feature intact)', $etagW->rowCount() === 1);

// 20b — historical F2: group_delete. A foreign group must yield no members and neither delete nor
// etag-refresh anything; a disposable owned group still deletes (feature-intact control).
$groupNaive = $pdo->query('SELECT id FROM agents WHERE group_id = 1 AND is_archived = 0')->fetchAll();
t('T-SR r2 F2: EXECUTED PROOF the pre-fix foreign group lookup reached tenant 1 agent 101',
    array_map('intval', array_column($groupNaive, 'id')) === [101]);
$foreignMembers = db()->prepare('SELECT id FROM agents WHERE group_id = ? AND is_archived = 0 AND tenant_id = ?');
$foreignMembers->execute([1, 2]);
$foreignGroupDelete = tenant_prepare($pdo,
    'DELETE g FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? WHERE g.id = ?', 2);
$foreignGroupDelete->execute([2, 1]);
t('T-SR r2 F2: foreign group resolves no members and survives tenant 2 deletion',
    $foreignMembers->fetchAll() === [] && $foreignGroupDelete->rowCount() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM device_groups WHERE id=1')->fetchColumn() === 1);
$pdo->exec("INSERT INTO device_groups (id, client_id, name) VALUES (3, 21, 'disposable-two')");
$ownGroupDelete = tenant_prepare($pdo,
    'DELETE g FROM device_groups g JOIN clients c ON c.id = g.client_id AND c.tenant_id = ? WHERE g.id = ?', 2);
$ownGroupDelete->execute([2, 3]);
t('T-SR r2 F2: an owned disposable group still deletes (feature intact)', $ownGroupDelete->rowCount() === 1);

// 20c — historical F3: alert_rule_save() scope ownership, all four non-global shapes.
$scopeChecks = [
    'client' => ['SELECT id FROM clients WHERE id=? AND tenant_id=?', [11, 2], [21, 2]],
    'site'   => ['SELECT s.id FROM sites s JOIN clients c ON c.id=s.client_id AND c.tenant_id=? WHERE s.id=?', [2, 1], [2, 2]],
    'group'  => ['SELECT g.id FROM device_groups g JOIN clients c ON c.id=g.client_id AND c.tenant_id=? WHERE g.id=?', [2, 1], [2, 2]],
    'device' => ['SELECT id FROM agents WHERE id=? AND tenant_id=?', [101, 2], [201, 2]],
];
$allForeignAbsent = true; $allOwnPresent = true;
foreach ($scopeChecks as $shape => [$sql, $foreignParams, $ownParams]) {
    $foreign = $pdo->prepare($sql); $foreign->execute($foreignParams);
    $own = $pdo->prepare($sql); $own->execute($ownParams);
    $allForeignAbsent = $allForeignAbsent && $foreign->fetch() === false;
    $allOwnPresent = $allOwnPresent && $own->fetch() !== false;
}
t('T-SR r2 F3: every foreign client/site/group/device scope is absent', $allForeignAbsent);
t('T-SR r2 F3: every owned client/site/group/device scope still resolves', $allOwnPresent);
$naiveScopeHits = 0;
foreach ([['clients', 11], ['sites', 1], ['device_groups', 1], ['agents', 101]] as [$table, $id]) {
    $st = $pdo->prepare("SELECT id FROM $table WHERE id=?"); $st->execute([$id]);
    if ($st->fetch()) $naiveScopeHits++;
}
t('T-SR r2 F3: EXECUTED PROOF all four pre-fix existence-only lookups reveal foreign ids', $naiveScopeHits === 4);

// 20d — historical F4: ld_cred_add(). The posted client_id was never proven owned, so a tenant could plant a
// deploy credential under another tenant's client, where the owner would see it as their own.
$credOwn = tenant_prepare($pdo, 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?', 2);
$credOwn->execute([11, 2]);                                  // tenant 2 targets tenant 1's client
$credOwn2 = tenant_prepare($pdo, 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?', 2);
$credOwn2->execute([21, 2]);                                 // its own client
t('T-SR r2 F4: a deploy credential cannot be created under another tenant\'s client',
    $credOwn->fetch() === false && (int)$credOwn2->fetchColumn() === 21);
$pdo->exec("INSERT INTO lan_deploy_creds (client_id,label,username) VALUES (11,'pre-fix-plant','evil')");
t('T-SR r2 F4: EXECUTED PROOF the pre-fix raw INSERT plants under a foreign client',
    (int)$pdo->query("SELECT COUNT(*) FROM lan_deploy_creds WHERE client_id=11 AND label='pre-fix-plant'")->fetchColumn() === 1);
$pdo->exec("DELETE FROM lan_deploy_creds WHERE label='pre-fix-plant'");
$pdo->exec("INSERT INTO lan_deploy_creds (client_id,label,username) VALUES (21,'owned-add','admin2')");
t('T-SR r2 F4: an owned client still accepts a deploy credential (feature intact)',
    (int)$pdo->query("SELECT COUNT(*) FROM lan_deploy_creds WHERE client_id=21 AND label='owned-add'")->fetchColumn() === 1);

// 20e — historical F5: lan_deploy_queue() must reject the posted foreign client at the root,
// before it can feed the node, enrollment-key, credential, or sender reads.
$deployForeign = tenant_prepare($pdo, 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?', 2);
$deployForeign->execute([11, 2]);
$deployOwn = tenant_prepare($pdo, 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?', 2);
$deployOwn->execute([21, 2]);
$deployNaive = $pdo->prepare('SELECT id FROM clients WHERE id = ?');
$deployNaive->execute([11]);
t('T-SR r2 F5: a foreign posted client refuses while the own client advances',
    $deployForeign->fetch() === false && (int)$deployOwn->fetchColumn() === 21);
t('T-SR r2 F5: EXECUTED PROOF the pre-fix id-only client lookup accepts the foreign client',
    (int)$deployNaive->fetchColumn() === 11);

// 20f — historical F6: agent.php update_agent. A raw reassignment to a FOREIGN client leaves
// agents.tenant_id and agents.client_id disagreeing (the two-sources-of-truth split).
$reassignNaive = db()->prepare('UPDATE agents SET client_id=? WHERE id=? AND tenant_id=?');
$reassignNaive->execute([11, 201, 2]);
t('T-SR r2 F6: EXECUTED PROOF the old tenant-predicated write still creates split lineage',
    (int)$pdo->query('SELECT COUNT(*) FROM agents a JOIN clients c ON c.id=a.client_id WHERE a.tenant_id<>c.tenant_id')->fetchColumn() === 1);
$pdo->exec("UPDATE agents SET client_id=21 WHERE id=201");
$clientGuard = tenant_prepare($pdo, 'SELECT id FROM clients WHERE id = ? AND tenant_id = ?', 2);
$clientGuard->execute([11, 2]);
if ($clientGuard->fetch()) {
    db()->prepare('UPDATE agents SET client_id=? WHERE id=? AND tenant_id=?')->execute([11, 201, 2]);
}
t('T-SR r2 F6: the guarded foreign reassignment leaves client lineage intact',
    (int)$pdo->query('SELECT client_id FROM agents WHERE id=201')->fetchColumn() === 21
    && (int)$pdo->query('SELECT COUNT(*) FROM agents a JOIN clients c ON c.id=a.client_id WHERE a.tenant_id<>c.tenant_id')->fetchColumn() === 0);
$ownEdit = db()->prepare('UPDATE agents SET display_name=?, client_id=? WHERE id=? AND tenant_id=?');
$ownEdit->execute(['own-edit', 21, 201, 2]);
t('T-SR r2 F6: an owned same-client edit still succeeds',
    $ownEdit->rowCount() === 1 && $pdo->query('SELECT display_name FROM agents WHERE id=201')->fetchColumn() === 'own-edit');
$pdo->exec("UPDATE agents SET display_name=NULL, client_id=21, policy_etag=NULL WHERE id=201");

$foreignDev = db()->prepare('UPDATE agents SET display_name=? WHERE id=? AND tenant_id=?');
$foreignDev->execute(['pwned', 101, 2]);     // tenant 2 renames tenant 1's device
t('T-SR r2: a device write cannot rename another tenant\'s device',
    $foreignDev->rowCount() === 0
    && $pdo->query('SELECT display_name FROM agents WHERE id = 101')->fetchColumn() === null);

// 20g — historical F7: enrollment-key ORPHAN visibility is house-tenant-only. `SELECT k.*` carries key_value,
// so showing every tenant every client-less key disclosed an enrollment secret. Key 3 is the orphan.
$orphT2 = tenant_prepare($pdo,
    'SELECT k.id, k.key_value FROM enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id
      WHERE (c.tenant_id = ? OR (k.client_id IS NULL AND ? = ?)) ORDER BY k.id', 2);
$orphT2->execute([2, 2, MP_SINGLE_TENANT_ID]);
$orphT2Rows = $orphT2->fetchAll();
t('T-SR r2 F7: a non-house tenant sees its OWN key only — never the orphan secret',
    array_map('intval', array_column($orphT2Rows, 'id')) === [2]
    && !in_array(str_repeat('9', 64), array_column($orphT2Rows, 'key_value'), true));

$orphT1 = tenant_prepare($pdo,
    'SELECT k.id, k.key_value FROM enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id
      WHERE (c.tenant_id = ? OR (k.client_id IS NULL AND ? = ?)) ORDER BY k.id', 1);
$orphT1->execute([1, 1, MP_SINGLE_TENANT_ID]);
$orphT1Rows = $orphT1->fetchAll();
t('T-SR r2 F7: the HOUSE tenant still sees the orphan secret for containment',
    array_map('intval', array_column($orphT1Rows, 'id')) === [1, 3]
    && in_array(str_repeat('9', 64), array_column($orphT1Rows, 'key_value'), true));

$orphanDeactivate = tenant_prepare($pdo,
    'UPDATE enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id
        SET k.is_active = 0 WHERE k.id = ? AND (c.tenant_id = ? OR k.client_id IS NULL)', 1);
$orphanDeactivate->execute([3, 1]);
t('T-SR r2 F7: the HOUSE tenant can deactivate the orphan for containment',
    $orphanDeactivate->rowCount() === 1
    && (int)$pdo->query('SELECT is_active FROM enrollment_keys WHERE id=3')->fetchColumn() === 0);
$pdo->exec('UPDATE enrollment_keys SET is_active=1 WHERE id=3');

$orphNaive = $pdo->query('SELECT k.id FROM enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id
      WHERE (c.tenant_id = 2 OR k.client_id IS NULL) ORDER BY k.id')->fetchAll();
t('T-SR r2: EXECUTED PROOF the pre-fix disjunct showed a non-house tenant the orphan key',
    array_map('intval', array_column($orphNaive, 'id')) === [2, 3]);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
