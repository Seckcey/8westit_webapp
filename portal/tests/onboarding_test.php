<?php
/** Fact-derived automatic-MSP onboarding and per-user tutorial-state tests. CLI, hermetic. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $tmpParent . DIRECTORY_SEPARATOR . 'mp-onboarding-' . bin2hex(random_bytes(8));
if (!mkdir($root . '/portal/lib', 0700, true) || !mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "fixture create failed\n"); exit(2);
}
register_shutdown_function(static function () use ($root, $tmpParent): void {
    $real = realpath($root);
    if ($real === false || strpos(str_replace('\\', '/', $real), str_replace('\\', '/', $tmpParent) . '/') !== 0) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $p) { $p->isDir() ? @rmdir($p->getPathname()) : @unlink($p->getPathname()); }
    @rmdir($real);
});

$portal = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'onboarding.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $root . '/portal/lib/' . $file)) { fwrite(STDERR, "copy failed\n"); exit(2); }
}
file_put_contents($root . '/portal/config/config.php', "<?php return [];\n");
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($e = null) { return true; } }
require $root . '/portal/lib/tenancy.php';
require $root . '/portal/lib/onboarding.php';

$pass = 0; $fail = 0; $skip = 0;
function onboard_check(string $name, bool $ok): void { global $pass, $fail; if ($ok) { $pass++; echo "ok   $name\n"; } else { $fail++; echo "FAIL $name\n"; } }

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "skip sqlite driver unavailable\n"; $skip++;
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, status TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, is_active INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec('CREATE TABLE tenant_provision_requests (correlation_id TEXT PRIMARY KEY, tenant_id INTEGER NOT NULL UNIQUE)');
    $pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, name TEXT)');
    $pdo->exec('CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY, client_id INTEGER, is_active INTEGER NOT NULL DEFAULT 1, expires_at TEXT NULL)');
    $pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, origin_tenant_id INTEGER NULL, is_archived INTEGER NOT NULL DEFAULT 0, last_seen_at TEXT NULL)');
    $pdo->exec("INSERT INTO tenants VALUES (1,'active'),(2,'active'),(3,'active'),(4,'active'),(5,'suspended')");
    $pdo->exec('INSERT INTO users (id,tenant_id) VALUES (20,2),(21,2),(30,3),(40,4),(50,5)');
    $pdo->exec("INSERT INTO tenant_provision_requests VALUES ('auto-2',2),('auto-4',4),('auto-5',5)");

    $house = mp_onboarding_snapshot($pdo, 1);
    $manual = mp_onboarding_snapshot($pdo, 3);
    $fresh = mp_onboarding_snapshot($pdo, 2);
    onboard_check(
        'house/manual tenants stay out while an automatically provisioned tenant starts empty',
        !$house['eligible'] && !$manual['eligible'] && $fresh['eligible']
            && !$fresh['client_created'] && !$fresh['deployment_created'] && !$fresh['complete']
    );

    $pdo->exec("INSERT INTO clients VALUES (21,2,'Own client'),(31,3,'Foreign client')");
    $pdo->exec("INSERT INTO enrollment_keys VALUES
        (301,31,1,'2999-01-01 00:00:00'),
        (201,21,0,'2999-01-01 00:00:00'),
        (202,21,1,'2000-01-01 00:00:00')");
    $beforeActive = mp_onboarding_snapshot($pdo, 2);
    onboard_check(
        'foreign, inactive, and expired deployment keys cannot advance setup',
        $beforeActive['client_created'] && !$beforeActive['deployment_created']
    );

    $pdo->exec("INSERT INTO enrollment_keys VALUES (203,21,1,'2999-01-01 00:00:00')");
    onboard_check(
        'an active unexpired tenant-owned deployment advances only its step',
        mp_onboarding_snapshot($pdo, 2)['deployment_created'] && !mp_onboarding_snapshot($pdo, 2)['complete']
    );

    $pdo->exec("INSERT INTO agents VALUES
        (301,3,NULL,0,'2026-08-11 00:00:00'),
        (202,2,NULL,0,NULL),
        (302,1,3,0,'2026-08-11 00:00:30')");
    $foreignOnly = mp_onboarding_snapshot($pdo, 2);
    $pdo->exec("INSERT INTO agents VALUES (203,1,2,1,'2026-08-11 00:01:00')");
    $reclaimed = mp_onboarding_snapshot($pdo, 2);
    onboard_check(
        'foreign and unseen agents do not finish setup but an own reclaimed check-in remains proof',
        !$foreignOnly['complete'] && $reclaimed['agent_seen'] && $reclaimed['complete']
    );

    $missing = mp_onboarding_tutorial_state($pdo, 2, 20);
    $missingSave = mp_onboarding_tutorial_save($pdo, 2, 20, 1, 'paused', 'add_client');
    onboard_check(
        'missing presentation storage safely returns a fresh non-persisted tutorial on read or write',
        $missing === ['version' => 1, 'status' => 'active', 'last_scene' => 'welcome', 'persisted' => false]
            && $missingSave === $missing
    );

    $pdo->exec("CREATE TABLE onboarding_tutorial_state (
        tenant_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        tutorial_key TEXT NOT NULL DEFAULT 'first_endpoint',
        tutorial_version INTEGER NOT NULL DEFAULT 1,
        status TEXT NOT NULL CHECK(status IN ('active','paused','skipped','completed')),
        last_scene TEXT NOT NULL DEFAULT 'welcome',
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (tenant_id,user_id,tutorial_key),
        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $firstSave = mp_onboarding_tutorial_save($pdo, 2, 20, 1, 'active', 'add_client');
    $secondSave = mp_onboarding_tutorial_save($pdo, 2, 20, 1, 'paused', 'create_deployment');
    $readBack = mp_onboarding_tutorial_state($pdo, 2, 20);
    onboard_check(
        'valid presentation state inserts, updates, and reads back durably',
        $firstSave['persisted'] && $firstSave['last_scene'] === 'add_client'
            && $secondSave['status'] === 'paused' && $readBack === $secondSave
    );

    $otherUser = mp_onboarding_tutorial_state($pdo, 2, 21);
    $otherTenant = mp_onboarding_tutorial_state($pdo, 3, 20);
    $scopeRefused = false;
    try { mp_onboarding_tutorial_save($pdo, 2, 30, 1, 'active', 'welcome'); }
    catch (RuntimeException $error) { $scopeRefused = true; }
    $inactiveRefused = false;
    try { mp_onboarding_tutorial_save($pdo, 5, 50, 1, 'active', 'welcome'); }
    catch (TenantLifecycleInvalid $error) { $inactiveRefused = true; }
    onboard_check(
        'presentation reads and writes are exact tenant plus user scoped and active-tenant gated',
        !$otherUser['persisted'] && !$otherTenant['persisted'] && $scopeRefused && $inactiveRefused
    );

    $invalidVersion = $invalidStatus = $invalidScene = false;
    try { mp_onboarding_tutorial_save($pdo, 2, 20, 2, 'active', 'welcome'); }
    catch (InvalidArgumentException $error) { $invalidVersion = true; }
    try { mp_onboarding_tutorial_save($pdo, 2, 20, 1, 'dismissed', 'welcome'); }
    catch (InvalidArgumentException $error) { $invalidStatus = true; }
    try { mp_onboarding_tutorial_save($pdo, 2, 20, 1, 'active', 'unknown_scene'); }
    catch (InvalidArgumentException $error) { $invalidScene = true; }

    $presentationComplete = mp_onboarding_tutorial_save($pdo, 4, 40, 1, 'completed', 'complete');
    $factsIncomplete = mp_onboarding_snapshot($pdo, 4);
    $wire = mp_onboarding_tutorial_payload($factsIncomplete, $presentationComplete);
    onboard_check(
        'invalid states are refused and presentation completion cannot override product facts',
        $invalidVersion && $invalidStatus && $invalidScene
            && !mp_onboarding_tutorial_request_valid($factsIncomplete, 1, 'completed', 'complete')
            && mp_onboarding_tutorial_request_valid($reclaimed, 1, 'completed', 'complete')
            && $wire['status'] === 'completed' && !$wire['complete'] && !$wire['agent_seen']
    );

    $badPresentation = new PDO('sqlite::memory:');
    $badPresentation->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $badPresentation->exec('CREATE TABLE onboarding_tutorial_state (tenant_id INTEGER NOT NULL)');
    onboard_check(
        'a drifted optional presentation table cannot take an ordinary page offline',
        mp_onboarding_presentation($badPresentation, 2, 20) === mp_onboarding_tutorial_default_state()
    );
}

echo "\nPASS=$pass FAIL=$fail SKIP=$skip\n";
exit($fail === 0 ? 0 : 1);
