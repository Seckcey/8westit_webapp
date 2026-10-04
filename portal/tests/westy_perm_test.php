<?php
/**
 * Phase 6.3 — portal unit tests for lib/westy_perm.php (permission levels). CLI only. HERMETIC.
 *
 *   php portal/tests/westy_perm_test.php
 *
 * Fully isolated from the checkout: the ACTUAL bootstrap.php + tenancy.php + westy_perm.php are
 * copied into a private temp tree with a fixture config, and exercised against an in-memory
 * SQLite users/audit_log pair — the seam (tenant_prepare/tenant_require), the audit primitive
 * (mp_audit_write + its sqlite tenant-column probe), and the level logic all run byte-for-byte
 * real. No checkout config, no MySQL, no network.
 *
 * Covers the §3 contract this slice owns: fresh-read-every-call (mid-session flip honored on the
 * very next read), fail-closed 'ask' on missing/unknown/cross-tenant, the self-vs-admin write
 * rule, refusal semantics, tenant-attributed audit evidence, and caller-owned-transaction
 * tolerance. The level × probe-class run/prompt matrix is pinned by the loop driver's suite
 * (it consumes westy_permission_level; it is not this file's surface). Exit 0 = all pass.
 * NEVER deploy portal/tests/ to the web host (CLI harness only).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!extension_loaded('pdo_sqlite')) {
    fwrite(STDERR, "pdo_sqlite is required for this suite\n");
    exit(2);
}

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-westyperm-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
    if (strlen($realN) <= strlen($parentN) + 1) return;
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
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'westy_perm.php','westy_capability_policy.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
// No db block on purpose: tenant_mode() stays the config parser (single mode), db() is never called
// on this file's paths (mp_audit_write takes the injected PDO; client_ip() reads $_SERVER).
if (file_put_contents($root . '/portal/config/config.php', "<?php\nreturn [];\n") === false) {
    fwrite(STDERR, "could not write the fixture config\n"); exit(2);
}

if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
    function mb_substr($s, $start, $len = null, $enc = null) { return substr((string)$s, (int)$start, $len === null ? null : (int)$len); }
    function mb_strlen($s, $enc = null) { return strlen((string)$s); }
}

require_once $root . '/portal/lib/westy_perm.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── Fixture database ──────────────────────────────────────────────────────── */
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
]);
$pdo->exec('CREATE TABLE users ('
    . 'id INTEGER PRIMARY KEY AUTOINCREMENT,'
    . 'tenant_id INTEGER NOT NULL DEFAULT 1,'
    . "role TEXT NOT NULL DEFAULT 'tech',"
    . "westy_permission TEXT NOT NULL DEFAULT 'ask')");
$pdo->exec('CREATE TABLE audit_log ('
    . 'id INTEGER PRIMARY KEY AUTOINCREMENT,'
    . 'tenant_id INTEGER NULL,'
    . 'user_id INTEGER NULL,agent_id INTEGER NULL,action TEXT NOT NULL,'
    . "detail TEXT NOT NULL DEFAULT '',ip TEXT NOT NULL DEFAULT '')");

$addUser = static function (string $role, string $level, int $tenantId = 1) use ($pdo): int {
    $st = $pdo->prepare('INSERT INTO users (tenant_id, role, westy_permission) VALUES (?,?,?)');
    $st->execute([$tenantId, $role, $level]);
    return (int)$pdo->lastInsertId();
};
$storedLevel = static function (int $id) use ($pdo): string {
    $st = $pdo->prepare('SELECT westy_permission FROM users WHERE id=?');
    $st->execute([$id]);
    return (string)$st->fetchColumn();
};
$auditRows = static function () use ($pdo): array {
    return $pdo->query("SELECT tenant_id, user_id, action, detail FROM audit_log WHERE action='westy_permission_set' ORDER BY id")->fetchAll();
};
$expectThrow = static function (string $class, callable $fn): bool {
    try { $fn(); } catch (Throwable $e) { return $e instanceof $class; }
    return false;
};

$admin  = $addUser('admin', 'ask');
$tech   = $addUser('tech', 'ask');
$tech2  = $addUser('tech', 'ask');
$wild   = $addUser('tech', 'root');          // enum-less sqlite admits what MySQL's ENUM would reject
$otherT = $addUser('tech', 'yolo', 2);       // another tenant's user

tenant_bind(1);

echo "westy permission levels: read path (fail-closed, fresh)\n";

/* ── westy_permission_level ────────────────────────────────────────────────── */
t('fresh account defaults to ask', westy_permission_level($pdo, $tech) === 'ask');
t('missing user => ask', westy_permission_level($pdo, 99999) === 'ask');
t('zero id => ask', westy_permission_level($pdo, 0) === 'ask');
t('negative id => ask', westy_permission_level($pdo, -7) === 'ask');
t('unknown stored value => ask (fail closed)', westy_permission_level($pdo, $wild) === 'ask');
t('cross-tenant user reads as ask', westy_permission_level($pdo, $otherT) === 'ask');

// Fresh read every call (the §3 mid-session flip): a direct storage write is visible on the VERY
// NEXT read — no request cache, no static.
$pdo->exec("UPDATE users SET westy_permission='yolo' WHERE id=" . (int)$tech);
t('mid-session flip honored on next read', westy_permission_level($pdo, $tech) === 'yolo');
$pdo->exec("UPDATE users SET westy_permission='ask' WHERE id=" . (int)$tech);
t('flip back honored on next read', westy_permission_level($pdo, $tech) === 'ask');

// No tenant in scope => the seam refuses LOUDLY (never a quiet fallback to some default tenant).
tenant_unbind();
t('unbound scope => TenantScopeMissing', $expectThrow('TenantScopeMissing', static function () use ($pdo, $tech): void {
    westy_permission_level($pdo, $tech);
}));
tenant_bind(1);

echo "westy permission levels: write path (self/admin, audited)\n";

/* ── westy_permission_set: validation ──────────────────────────────────────── */
t('unknown level refused', $expectThrow('InvalidArgumentException', static function () use ($pdo, $tech): void {
    westy_permission_set($pdo, $tech, 'YOLO', $tech);
}));
t('empty level refused', $expectThrow('InvalidArgumentException', static function () use ($pdo, $tech): void {
    westy_permission_set($pdo, $tech, '', $tech);
}));
t('zero target id refused', $expectThrow('InvalidArgumentException', static function () use ($pdo, $tech): void {
    westy_permission_set($pdo, 0, 'auto', $tech);
}));
t('zero actor id refused', $expectThrow('InvalidArgumentException', static function () use ($pdo, $tech): void {
    westy_permission_set($pdo, $tech, 'auto', 0);
}));

/* ── westy_permission_set: the self/admin rule ─────────────────────────────── */
westy_permission_set($pdo, $tech, 'auto', $tech);
t('tech may set their own level', westy_permission_level($pdo, $tech) === 'auto');

t('tech may NOT set another user', $expectThrow('RuntimeException', static function () use ($pdo, $tech, $tech2): void {
    westy_permission_set($pdo, $tech2, 'yolo', $tech);
}));
t('refused change left the target untouched', $storedLevel($tech2) === 'ask');

westy_permission_set($pdo, $tech2, 'yolo', $admin);
t('admin may set another user', westy_permission_level($pdo, $tech2) === 'yolo');

t('admin in no tenant is refused (actor row must exist here)', $expectThrow('RuntimeException', static function () use ($pdo, $tech, $otherT): void {
    westy_permission_set($pdo, $tech, 'yolo', $otherT);   // actor exists only in tenant 2
}));
t('cross-tenant target is refused', $expectThrow('RuntimeException', static function () use ($pdo, $otherT, $admin): void {
    westy_permission_set($pdo, $otherT, 'ask', $admin);
}));
t('cross-tenant target row unchanged', $storedLevel($otherT) === 'yolo');
t('missing target refused', $expectThrow('RuntimeException', static function () use ($pdo, $admin): void {
    westy_permission_set($pdo, 99999, 'auto', $admin);
}));

/* ── Caller-owned transaction: no nested begin, no premature commit ────────── */
$pdo->beginTransaction();
westy_permission_set($pdo, $tech, 'yolo', $tech);
t('inside caller tx, still in transaction after set', $pdo->inTransaction());
$pdo->commit();
t('caller-tx change committed', $storedLevel($tech) === 'yolo');
westy_permission_set($pdo, $tech, 'ask', $tech);
t('mid-session flip via set() honored on next read', westy_permission_level($pdo, $tech) === 'ask');

/* ── Audit evidence ────────────────────────────────────────────────────────── */
$rows = $auditRows();
t('every accepted change was audited', count($rows) === 4);
$last = end($rows);
t('audit row is tenant-stamped', is_array($last) && (int)$last['tenant_id'] === 1);
t('audit row names the actor', is_array($last) && (int)$last['user_id'] === $tech);
t('audit detail carries the transition', is_array($last)
    && strpos($last['detail'], 'user_id=' . $tech) === 0
    && strpos($last['detail'], 'from=yolo to=ask') !== false);
$adminChange = $rows[1] ?? null;
t('admin change audit names admin as actor, target in detail', is_array($adminChange)
    && (int)$adminChange['user_id'] === $admin
    && strpos($adminChange['detail'], 'user_id=' . $tech2) !== false
    && strpos($adminChange['detail'], 'to=yolo') !== false);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
