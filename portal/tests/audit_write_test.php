<?php
/**
 * Explicit-PDO audit seam — hermetic SQLite contract tests. CLI only.
 *
 *   php portal/tests/audit_write_test.php
 *
 * The actual bootstrap.php is copied into a private tree with only db() replaced by a counting
 * injectable stub. That keeps audit()/mp_audit_write()/the schema probe byte-for-byte real while
 * proving the explicit primitive does not consult the global connection. No checkout config or
 * database is read.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "pdo_sqlite is required for this suite\n");
    exit(2);
}

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') {
    fwrite(STDERR, "no usable temp dir\n");
    exit(2);
}
$fixturePrefix = 'mp-audit-write-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $fixturePrefix . bin2hex(random_bytes(9));

$removeFixture = static function (string $dir) use ($tmpParent, $fixturePrefix): void {
    if ($dir === '' || is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0
        || strlen($realN) <= strlen($parentN) + 1
        || strncmp(basename($realN), $fixturePrefix, strlen($fixturePrefix)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $path) {
        if (is_link($path->getPathname()) || $path->isFile()) @unlink($path->getPathname());
        elseif ($path->isDir()) @rmdir($path->getPathname());
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($removeFixture, $root): void { $removeFixture($root); });

if (!@mkdir($root . '/portal/lib', 0700, true)
    || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n");
    exit(2);
}

$sourcePath = dirname(__DIR__) . '/lib/bootstrap.php';
$source = file_get_contents($sourcePath);
if (!is_string($source)) { fwrite(STDERR, "could not read bootstrap.php\n"); exit(2); }
$dbStart = strpos($source, '/** Open a shared PDO connection. */');
$dbEnd = $dbStart === false ? false : strpos($source, "\nfunction cfg(", $dbStart);
if ($dbStart === false || $dbEnd === false || $dbEnd <= $dbStart) {
    fwrite(STDERR, "could not isolate bootstrap db()\n");
    exit(2);
}
$dbStub = <<<'PHP'
/** Test-only injectable global connection; all audit code below remains the real bootstrap source. */
function db(): PDO
{
    $GLOBALS['MP_AUDIT_TEST_DB_CALLS'] = (int)($GLOBALS['MP_AUDIT_TEST_DB_CALLS'] ?? 0) + 1;
    $pdo = $GLOBALS['MP_AUDIT_TEST_DB'] ?? null;
    if (!$pdo instanceof PDO) throw new RuntimeException('test global database unavailable');
    return $pdo;
}
PHP;
$fixtureBootstrap = substr($source, 0, $dbStart) . $dbStub . substr($source, $dbEnd);
if (file_put_contents($root . '/portal/lib/bootstrap.php', $fixtureBootstrap) === false
    || file_put_contents($root . '/portal/config/config.php', "<?php\nreturn [];\n") === false) {
    fwrite(STDERR, "could not write the private fixture\n");
    exit(2);
}

// audit() deliberately resolves this ambient value; mp_audit_write() deliberately does not.
function tenant_effective(): ?int
{
    $value = $GLOBALS['MP_AUDIT_TEST_TENANT'] ?? null;
    return is_int($value) ? $value : null;
}

$GLOBALS['MP_AUDIT_TEST_DB'] = null;
$GLOBALS['MP_AUDIT_TEST_DB_CALLS'] = 0;
$GLOBALS['MP_AUDIT_TEST_TENANT'] = null;
foreach(['ai_staff.php','westy_stop.php'] as $file)copy(__DIR__.'/../lib/'.$file,$root.'/portal/lib/'.$file);
require_once $root . '/portal/lib/bootstrap.php';

$pass = 0; $fail = 0;
function audit_test(string $name, bool $condition): void
{
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}

$newAuditPdo = static function (bool $tenantColumn): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $tenantSql = $tenantColumn ? 'tenant_id INTEGER NULL,' : '';
    $pdo->exec('CREATE TABLE audit_log ('
        . 'id INTEGER PRIMARY KEY AUTOINCREMENT,' . $tenantSql
        . 'user_id INTEGER NULL,agent_id INTEGER NULL,action TEXT NOT NULL,'
        . "detail TEXT NOT NULL DEFAULT '',ip TEXT NOT NULL DEFAULT '')");
    return $pdo;
};

echo "explicit-PDO audit seam\n";

// The direct writer must use this transaction's PDO, not db(). The inserted row is visible inside
// the transaction and disappears on rollback, proving state + evidence can share one commit boundary.
$tenantPdo = $newAuditPdo(true);
$GLOBALS['MP_AUDIT_TEST_DB'] = null;
$GLOBALS['MP_AUDIT_TEST_DB_CALLS'] = 0;
$tenantPdo->beginTransaction();
mp_audit_write(
    $tenantPdo,
    17,
    23,
    31,
    'script_community_import',
    str_repeat('é', 600),
    str_repeat('x', 80),
    true
);
$inside = $tenantPdo->query('SELECT tenant_id,user_id,agent_id,action,detail,ip FROM audit_log')->fetch();
audit_test('explicit writer stamps tenant and actor identifiers', is_array($inside)
    && (int)$inside['tenant_id'] === 17 && (int)$inside['user_id'] === 23
    && (int)$inside['agent_id'] === 31 && $inside['action'] === 'script_community_import');
audit_test('detail and IP inputs are bounded to their schema widths', is_array($inside)
    && mb_strlen((string)$inside['detail']) === 512 && mb_strlen((string)$inside['ip']) === 45);
audit_test('explicit writer never calls global db()', $GLOBALS['MP_AUDIT_TEST_DB_CALLS'] === 0);
$tenantPdo->rollBack();
audit_test('explicit audit participates in and rolls back with the caller transaction',
    (int)$tenantPdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0);

// A second PDO with a different schema must get its own probe result. A process-global boolean would
// incorrectly reuse the first connection's true result and try to insert a nonexistent tenant_id.
$legacyPdo = $newAuditPdo(false);
audit_test('tenant-column probe is true for the tenant-aware PDO', mp_audit_has_tenant_column($tenantPdo));
audit_test('tenant-column probe is independently false for a legacy PDO', !mp_audit_has_tenant_column($legacyPdo));
mp_audit_write($legacyPdo, 17, null, null, 'legacy_direct', 'legacy', '127.0.0.1', false);
audit_test('non-required explicit write preserves the pre-T-2 fallback',
    (int)$legacyPdo->query("SELECT COUNT(*) FROM audit_log WHERE action='legacy_direct'")->fetchColumn() === 1);

$beforeRequired = (int)$legacyPdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
$requiredRefused = false;
try {
    mp_audit_write($legacyPdo, 17, 23, null, 'community_required', '', '127.0.0.1', true);
} catch (RuntimeException $e) {
    $requiredRefused = $e->getMessage() === 'tenant-aware audit storage unavailable';
}
audit_test('required tenant-column mode refuses the legacy schema with a fixed error', $requiredRefused);
audit_test('required-column refusal writes no unattributed fallback row',
    (int)$legacyPdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === $beforeRequired);

$beforeMissingTenant = (int)$tenantPdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
$missingTenantRefused = false;
try {
    mp_audit_write($tenantPdo, null, 23, null, 'community_required', '', '127.0.0.1', true);
} catch (RuntimeException $e) {
    $missingTenantRefused = $e->getMessage() === 'tenant-aware audit storage unavailable';
}
audit_test('required tenant mode also refuses a missing tenant identity', $missingTenantRefused);
audit_test('missing-tenant refusal writes no unattributed tenant-aware row',
    (int)$tenantPdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === $beforeMissingTenant);

$invalidIdentity = false;
try { mp_audit_write($legacyPdo, 0, null, null, 'bad_identity'); }
catch (InvalidArgumentException $e) { $invalidIdentity = $e->getMessage() === 'invalid audit identity'; }
audit_test('non-null audit identifiers must be positive unsigned-INT values', $invalidIdentity);
$invalidAction = false;
try { mp_audit_write($legacyPdo, null, null, null, str_repeat('a', 65)); }
catch (InvalidArgumentException $e) { $invalidAction = $e->getMessage() === 'invalid audit action'; }
audit_test('audit actions outside the 64-character schema bound are refused', $invalidAction);

// Backward-compatible wrapper: the original four arguments still resolve ambient tenant/IP, obtain
// db() once, and delegate. Exercise both the legacy fallback and the tenant-aware insert.
$legacyWrapperPdo = $newAuditPdo(false);
$GLOBALS['MP_AUDIT_TEST_DB'] = $legacyWrapperPdo;
$GLOBALS['MP_AUDIT_TEST_DB_CALLS'] = 0;
$GLOBALS['MP_AUDIT_TEST_TENANT'] = 41;
$_SERVER['REMOTE_ADDR'] = '192.0.2.41';
audit(7, null, 'legacy_wrapper', str_repeat('z', 520));
$legacyWrapper = $legacyWrapperPdo->query('SELECT user_id,action,detail,ip FROM audit_log')->fetch();
audit_test('legacy audit() still falls back when tenant_id is absent', is_array($legacyWrapper)
    && (int)$legacyWrapper['user_id'] === 7 && $legacyWrapper['action'] === 'legacy_wrapper'
    && mb_strlen((string)$legacyWrapper['detail']) === 512 && $legacyWrapper['ip'] === '192.0.2.41');
audit_test('legacy audit() captures the shared PDO once before delegating',
    $GLOBALS['MP_AUDIT_TEST_DB_CALLS'] === 1);

$tenantWrapperPdo = $newAuditPdo(true);
$GLOBALS['MP_AUDIT_TEST_DB'] = $tenantWrapperPdo;
$GLOBALS['MP_AUDIT_TEST_DB_CALLS'] = 0;
$GLOBALS['MP_AUDIT_TEST_TENANT'] = 42;
audit(8, null, 'tenant_wrapper', 'delegated');
$tenantWrapper = $tenantWrapperPdo->query('SELECT tenant_id,user_id,action FROM audit_log')->fetch();
audit_test('legacy audit() delegates tenant stamping to the explicit primitive', is_array($tenantWrapper)
    && (int)$tenantWrapper['tenant_id'] === 42 && (int)$tenantWrapper['user_id'] === 8
    && $tenantWrapper['action'] === 'tenant_wrapper');
audit_test('tenant-aware audit() also obtains global db() exactly once',
    $GLOBALS['MP_AUDIT_TEST_DB_CALLS'] === 1);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
