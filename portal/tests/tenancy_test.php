<?php
/**
 * Phase 7 / T-1 — tenancy seam: portal unit tests for lib/tenancy.php. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/tenancy_test.php
 *
 * DB-free and ISOLATED FROM THE CHECKOUT, mirroring lan_discovery_test.php: a private portal tree in
 * the OS temp dir, the ACTUAL bootstrap.php + tenancy.php copied into it, and a test-only config.php
 * written INSIDE that tree.
 *
 * What these tests protect: a missing tenant predicate is a cross-tenant disclosure that FAILS
 * SILENTLY — the page renders, the query succeeds, the rows are just wrong. So the seam is tested for
 * what it does when things are MISSING, not only when they are present. Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-tenancy-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '' || is_link($dir)) return;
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
foreach (['bootstrap.php', 'tenancy.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
if (file_put_contents($root . '/portal/config/config.php', "<?php\nreturn [];\n") === false) {
    fwrite(STDERR, "could not write the fixture config\n"); exit(2);
}
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
    function mb_substr($s, $start, $len = null, $enc = null) { return substr((string)$s, (int)$start, $len === null ? null : (int)$len); }
}

require_once $root . '/portal/lib/tenancy.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}
$setCfg = static function ($k, $v): void { global $CONFIG; $CONFIG[$k] = $v; };

echo "tenancy seam: scoped-table world, resolution, fail-closed\n";

/* ── The closed world of tenant-scoped tables ──────────────────────────────── */
$scoped = tenant_scoped_tables();
t('scoped table list is non-empty', is_array($scoped) && count($scoped) > 0);
t('scoped list has no duplicates', count($scoped) === count(array_unique($scoped)));
t('scoped list is sorted (stable diffs)', $scoped === (function ($a) { sort($a); return $a; })($scoped));
foreach (['clients','users','policies','policy_assignments','script_schedules','automations',
          'automation_approval_decisions','maintenance_windows','patch_rollouts','software_licenses',
          'alert_deliveries','svc_outbox','scripts','tool_actions'] as $must) {
    t("scoped world contains $must", in_array($must, $scoped, true));
}
// service_nonces is genuinely global (random anti-replay tokens describe nobody) — T-0 §3.3.
t('service_nonces is NOT tenant-scoped', !in_array('service_nonces', $scoped, true));
// Tables that inherit tenancy through agent_id/client_id must not be listed — a redundant scope
// would create a second source of truth that can disagree with the parent (T-0 §3.1).
foreach (['agents','jobs','alerts','inventory','audit_log','agent_metric_samples'] as $inherits) {
    t("$inherits inherits tenancy and is not listed", !in_array($inherits, $scoped, true));
}

/* ── Which scoped tables a statement touches (PURE) ────────────────────────── */
t('FROM is detected', tenant_sql_scoped_tables('SELECT * FROM clients') === ['clients']);
t('backticks are detected', tenant_sql_scoped_tables('SELECT * FROM `clients`') === ['clients']);
t('case is ignored', tenant_sql_scoped_tables('select * from CLIENTS') === ['clients']);
t('JOIN is detected', tenant_sql_scoped_tables('SELECT * FROM agents a JOIN clients c ON c.id=a.client_id') === ['clients']);
t('LEFT JOIN is detected', tenant_sql_scoped_tables('SELECT * FROM agents LEFT JOIN users u ON u.id=1') === ['users']);
t('INSERT INTO is detected', tenant_sql_scoped_tables('INSERT INTO scripts (name) VALUES (?)') === ['scripts']);
t('UPDATE is detected', tenant_sql_scoped_tables('UPDATE policies SET name=? WHERE id=?') === ['policies']);
t('DELETE FROM is detected', tenant_sql_scoped_tables('DELETE FROM svc_outbox WHERE id=?') === ['svc_outbox']);
t('several tables are all reported', tenant_sql_scoped_tables('SELECT * FROM scripts s JOIN users u ON u.id=s.created_by') === ['scripts','users']);
t('duplicates collapse', tenant_sql_scoped_tables('SELECT * FROM clients UNION SELECT * FROM clients') === ['clients']);
t('unscoped tables are ignored', tenant_sql_scoped_tables('SELECT * FROM agents JOIN jobs ON 1=1') === []);
t('global service_nonces is ignored', tenant_sql_scoped_tables('DELETE FROM service_nonces WHERE ts < ?') === []);

// The substring trap: `scripts` must not match `script_schedules` or `script_dispatch_links`, and
// a scoped name inside a longer identifier is a DIFFERENT table.
t('script_schedules is itself, not scripts', tenant_sql_scoped_tables('SELECT * FROM script_schedules') === ['script_schedules']);
t('script_dispatch_links is neither', tenant_sql_scoped_tables('SELECT * FROM script_dispatch_links') === []);
t('a longer identifier never matches', tenant_sql_scoped_tables('SELECT * FROM clients_archive') === []);
t('a scoped name as a COLUMN does not match', tenant_sql_scoped_tables('SELECT users FROM agents') === []);
// The literal must contain a KEYWORD as well as a table name, or the test proves nothing: without
// a preceding FROM/JOIN/INTO/UPDATE the scanner ignores the word anyway, and stripping literals is
// never what makes it pass. (Found by mutation — the first version of this test was vacuous.)
t('a keyword+table inside a string literal does not match',
    tenant_sql_scoped_tables("SELECT * FROM agents WHERE note = 'update clients tomorrow'") === []);
t('a FROM+table inside a string literal does not match',
    tenant_sql_scoped_tables("SELECT * FROM agents WHERE note = 'copied from clients sheet'") === []);
t('real SQL is still found alongside a decoy literal',
    tenant_sql_scoped_tables("SELECT * FROM policies WHERE note = 'update clients tomorrow'") === ['policies']);
t('empty sql touches nothing', tenant_sql_scoped_tables('') === []);

/* ── Resolution (PURE) — single-tenant mode vs pool mode ───────────────────── */
t('no user resolves to nothing', tenant_resolve(null, 'single') === null);
t('logged-in user resolves to the single tenant', tenant_resolve(['id' => 3], 'single') === MP_SINGLE_TENANT_ID);
t('an explicit tenant_id wins even in single mode', tenant_resolve(['id' => 3, 'tenant_id' => 7], 'single') === 7);

// Pool mode is what exists after T-2. The single-tenant FALLBACK must not survive into it: a user
// with no tenant is then a bug, and answering "tenant 1" would silently hand them 8 West's data.
t('pool mode refuses a user with no tenant', tenant_resolve(['id' => 3], 'pool') === null);
t('pool mode honours a real tenant_id', tenant_resolve(['id' => 3, 'tenant_id' => 7], 'pool') === 7);
t('a zero tenant_id is refused', tenant_resolve(['id' => 3, 'tenant_id' => 0], 'pool') === null);
t('a negative tenant_id is refused', tenant_resolve(['id' => 3, 'tenant_id' => -1], 'pool') === null);
t('a non-numeric tenant_id is refused', tenant_resolve(['id' => 3, 'tenant_id' => 'all'], 'pool') === null);
t('an unknown mode refuses everything (fail closed)', tenant_resolve(['id' => 3, 'tenant_id' => 7], 'nonsense') === null);

/* ── The mode gate itself ──────────────────────────────────────────────────── */
$setCfg('tenancy', null);                    t('absent config => single mode', tenant_mode() === 'single');
$setCfg('tenancy', 'garbage');               t('malformed config => single mode', tenant_mode() === 'single');
$setCfg('tenancy', ['mode' => 'pool']);      t('pool mode is honoured', tenant_mode() === 'pool');
$setCfg('tenancy', ['mode' => 'sideways']);  t('an unknown mode falls back to single', tenant_mode() === 'single');
$setCfg('tenancy', null);

/* ── Fail closed: the seam refuses without a tenant ────────────────────────── */
/* A PDO that explodes if touched at all — proving the refusal happens BEFORE any query is run. */
class TenancyExplodingPdo extends PDO
{
    public function __construct() {}
    public function prepare($query, $options = []): PDOStatement|false { throw new LogicException('the seam reached the database without a tenant'); }
    public function query(string $query, ?int $fetchMode = null, ...$fetchArgs): PDOStatement|false { throw new LogicException('the seam reached the database without a tenant'); }
}
$boom = new TenancyExplodingPdo();

$threw = false;
try { tenant_query($boom, 'SELECT * FROM clients', [], null); }
catch (TenantScopeMissing $e) { $threw = true; }
catch (LogicException $e) { $threw = false; }
t('no tenant => refuses before touching the database', $threw === true);

$threw2 = false;
try { tenant_query($boom, 'UPDATE clients SET name=?', ['x'], null); }
catch (TenantScopeMissing $e) { $threw2 = true; }
catch (LogicException $e) { $threw2 = false; }
t('no tenant => a WRITE is refused too', $threw2 === true);

// An unscoped statement must ALSO be refused by this seam: routing an unscoped query through it
// would make the guard's "went through the seam" evidence meaningless.
$threw3 = false;
try { tenant_query($boom, 'SELECT * FROM agents', [], 1); }
catch (TenantNotScoped $e) { $threw3 = true; }
catch (LogicException $e) { $threw3 = false; }
t('the seam refuses a statement that touches no scoped table', $threw3 === true);

/* ── With a tenant, the seam runs the statement ────────────────────────────── */
class TenancyStubStatement extends PDOStatement
{
    public $bound = [];
    public function __construct() {}
    public function execute($params = null): bool { $this->bound = $params; return true; }
}
class TenancyStubPdo extends PDO
{
    public $lastSql = null;
    public $stmt;
    public function __construct() { $this->stmt = new TenancyStubStatement(); }
    public function prepare($query, $options = []): PDOStatement|false { $this->lastSql = $query; return $this->stmt; }
}
$stub = new TenancyStubPdo();
$st = tenant_query($stub, 'SELECT * FROM clients WHERE id = ?', [5], 1);
t('with a tenant, the statement is prepared', $stub->lastSql === 'SELECT * FROM clients WHERE id = ?');
t('with a tenant, the params are passed through', $st instanceof TenancyStubStatement && $st->bound === [5]);

/* ── tenant_prepare: the same gate, without executing ──────────────────────────
 * Most call sites are `$st = db()->prepare($sql); $st->execute($p);` — two statements, often far
 * apart, sometimes with the execute inside a loop. Rewriting those into tenant_query() by hand is
 * where a migration of 146 call sites would introduce its bugs. tenant_prepare() makes each one a
 * single-token change that cannot alter control flow. */
$threw4 = false;
try { tenant_prepare($boom, 'SELECT * FROM clients', null); }
catch (TenantScopeMissing $e) { $threw4 = true; }
catch (LogicException $e) { $threw4 = false; }
t('prepare: no tenant => refuses before touching the database', $threw4 === true);

$threw5 = false;
try { tenant_prepare($boom, 'SELECT * FROM agents', 1); }
catch (TenantNotScoped $e) { $threw5 = true; }
catch (LogicException $e) { $threw5 = false; }
t('prepare: refuses a statement touching no scoped table', $threw5 === true);

$stub2 = new TenancyStubPdo();
$ps = tenant_prepare($stub2, 'UPDATE users SET is_active=? WHERE id=?', 1);
t('prepare: with a tenant, the statement is prepared', $stub2->lastSql === 'UPDATE users SET is_active=? WHERE id=?');
t('prepare: returns the statement UNEXECUTED (the caller still owns execute)',
    $ps instanceof TenancyStubStatement && $ps->bound === []);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
