<?php
/** Fact-derived automatic-MSP onboarding tests. CLI, hermetic. */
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
    $pdo->exec('CREATE TABLE tenant_provision_requests (correlation_id TEXT PRIMARY KEY, tenant_id INTEGER NOT NULL UNIQUE)');
    $pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, name TEXT)');
    $pdo->exec('CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY, client_id INTEGER)');
    $pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, origin_tenant_id INTEGER NULL, is_archived INTEGER NOT NULL DEFAULT 0, last_seen_at TEXT NULL)');
    $pdo->exec("INSERT INTO tenant_provision_requests VALUES ('auto-2',2)");

    onboard_check('house tenant is never sent through automatic onboarding', !mp_onboarding_snapshot($pdo, 1)['eligible']);
    onboard_check('manual tenant is untouched', !mp_onboarding_snapshot($pdo, 3)['eligible']);
    $s = mp_onboarding_snapshot($pdo, 2);
    onboard_check('automatic tenant begins at the first step', $s['eligible'] && !$s['client_created'] && !$s['complete']);

    $pdo->exec("INSERT INTO clients VALUES (21,2,'Own client'),(31,3,'Foreign client')");
    $s = mp_onboarding_snapshot($pdo, 2);
    onboard_check('own client advances only the client step', $s['client_created'] && !$s['deployment_created']);
    $pdo->exec('INSERT INTO enrollment_keys VALUES (301,31)');
    onboard_check('foreign deployment cannot advance the tenant', !mp_onboarding_snapshot($pdo, 2)['deployment_created']);
    $pdo->exec('INSERT INTO enrollment_keys VALUES (201,21)');
    onboard_check('own deployment advances the deployment step', mp_onboarding_snapshot($pdo, 2)['deployment_created']);

    $pdo->exec("INSERT INTO agents VALUES (301,3,NULL,0,'2026-08-11 00:00:00'),(202,2,NULL,0,NULL),(302,1,3,0,'2026-08-11 00:00:30')");
    onboard_check('foreign and never-seen agents cannot finish setup', !mp_onboarding_snapshot($pdo, 2)['complete']);
    $pdo->exec("INSERT INTO agents VALUES (203,1,2,1,'2026-08-11 00:01:00')");
    $s = mp_onboarding_snapshot($pdo, 2);
    onboard_check('an archived reclaimed computer still proves the MSP completed its first check-in', $s['agent_seen'] && $s['complete']);
}

echo "\nPASS=$pass FAIL=$fail SKIP=$skip\n";
exit($fail === 0 ? 0 : 1);
