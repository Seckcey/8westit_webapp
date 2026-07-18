<?php
/**
 * Phase 1F.1 — Policy inheritance core: portal unit tests. CLI only. FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/policy_test.php
 *
 * Builds a unique private tree under the OS temp dir, copies the ACTUAL current bootstrap.php and
 * policy.php into it, writes a test-only config.php (unreachable DB) INSIDE that tree, requires the
 * COPIES, and exercises ONLY the pure resolver functions — the database is never touched. The tree
 * is torn down on shutdown.
 *
 * Covers the Phase 1F.1 required scenarios: defaults-only; client inheritance; site>client;
 * group>site; device>group; device without a group; nested partial overrides; missing/invalid
 * ancestors; explicit-null semantics; stable fingerprinting (and its server-only exclusions);
 * cross-client isolation; deny-union fail-closed behavior; priority-within-scope; and
 * unchanged-defaults behavior when no hierarchy data exists (canonical etag frozen).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p1f1-';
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

if (!@mkdir($root, 0700, true)
    || !@mkdir($root . '/portal/lib', 0700, true)
    || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'policy.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p1f1_unreachable', 'user' => 'mp_p1f1_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
    'force_https' => false,
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "config write failed\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/bootstrap.php';
require_once $root . '/portal/lib/policy.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* Chain fixtures: one device fully linked, one with no group, one with nothing but itself. */
$FULL  = ['id' => 42, 'client_id' => 7, 'site_id' => 3, 'group_id' => 9];
$NOGRP = ['id' => 42, 'client_id' => 7, 'site_id' => 3, 'group_id' => null];
$BARE  = ['id' => 42, 'client_id' => null, 'site_id' => null, 'group_id' => null];
$asn = static fn(array $doc, int $prio = 100): array => ['priority' => $prio, 'doc' => $doc];

/* ── A. Scope chain construction (hierarchy + missing-ancestor rule) ─────────────────────── */
t('A: full chain = global,client,site,group,device in order',
    policy_scope_chain($FULL) === [['global', null], ['client', 7], ['site', 3], ['group', 9], ['device', 42]]);
t('A: device without a group skips the group rung',
    policy_scope_chain($NOGRP) === [['global', null], ['client', 7], ['site', 3], ['device', 42]]);
t('A: bare device = global,device only (missing ancestors contribute nothing)',
    policy_scope_chain($BARE) === [['global', null], ['device', 42]]);

/* ── B. Defaults-only (no hierarchy data => unchanged existing behavior) ─────────────────── */
$effDefaults = policy_resolve(policy_scope_chain($FULL), []);
t('B: no assignments => exactly the platform defaults', $effDefaults === policy_defaults());
t('B: defaults carry no server-only keys',
    !array_key_exists('thresholds', $effDefaults) && !array_key_exists('patch_settings', $effDefaults));
/* Frozen canonical fingerprint of the pure defaults: locks BOTH the default values and the etag
 * canonicalization. If this ever changes, every stored agents.policy_etag would rotate and the
 * whole fleet would refetch — that is a deliberate, reviewed event, never an accident. */
t('B: canonical defaults etag is frozen (fleet-wide refetch guard)',
    policy_etag($effDefaults) === 'p-88a19cd435');

/* ── C. Straight inheritance down the chain ──────────────────────────────────────────────── */
$eff = policy_resolve(policy_scope_chain($FULL), ['client:7' => [$asn(['metrics_interval_s' => 120])]]);
t('C: client value inherited by the device', $eff['metrics_interval_s'] === 120);
$eff = policy_resolve(policy_scope_chain($FULL), [
    'client:7' => [$asn(['metrics_interval_s' => 120])],
    'site:3'   => [$asn(['metrics_interval_s' => 300])],
]);
t('C: site overrides client', $eff['metrics_interval_s'] === 300);
$eff = policy_resolve(policy_scope_chain($FULL), [
    'site:3'  => [$asn(['metrics_interval_s' => 300])],
    'group:9' => [$asn(['metrics_interval_s' => 600])],
]);
t('C: group overrides site', $eff['metrics_interval_s'] === 600);
$eff = policy_resolve(policy_scope_chain($FULL), [
    'group:9'   => [$asn(['metrics_interval_s' => 600])],
    'device:42' => [$asn(['metrics_interval_s' => 15])],
]);
t('C: device overrides group', $eff['metrics_interval_s'] === 15);
$eff = policy_resolve(policy_scope_chain($NOGRP), [
    'site:3'  => [$asn(['metrics_interval_s' => 300])],
    'group:9' => [$asn(['metrics_interval_s' => 600])],
]);
t('C: device without a group ignores group assignments; site wins', $eff['metrics_interval_s'] === 300);

/* ── D. Nested partial overrides (assoc deep-merge) ──────────────────────────────────────── */
$eff = policy_resolve(policy_scope_chain($FULL), [
    'client:7'  => [$asn(['thresholds' => ['cpu' => ['warn' => 90, 'mins' => 10], 'disk' => ['warn' => 85]]])],
    'device:42' => [$asn(['thresholds' => ['cpu' => ['warn' => 75]]])],
]);
t('D: nested override replaces only the overridden leaf', $eff['thresholds']['cpu']['warn'] === 75);
t('D: sibling leaf inside the overridden object survives', $eff['thresholds']['cpu']['mins'] === 10);
t('D: untouched sibling object survives', $eff['thresholds']['disk']['warn'] === 85);

/* ── E. Explicit null vs missing key ─────────────────────────────────────────────────────── */
$eff = policy_resolve(policy_scope_chain($FULL), [
    'client:7'  => [$asn(['allow_remote' => false, 'metrics_interval_s' => 120])],
    'device:42' => [$asn(['allow_remote' => null])],
]);
t('E: explicit null OVERRIDES (null is a value, not "inherit")',
    array_key_exists('allow_remote', $eff) && $eff['allow_remote'] === null);
t('E: missing key INHERITS (device did not mention metrics_interval_s)', $eff['metrics_interval_s'] === 120);

/* ── F. deny is a fail-closed union ──────────────────────────────────────────────────────── */
$eff = policy_resolve(policy_scope_chain($FULL), [
    'client:7'  => [$asn(['deny' => ['powershell']])],
    'group:9'   => [$asn(['deny' => ['cmd']])],
    'device:42' => [$asn(['deny' => []])],
]);
t('F: deny unions across scopes', $eff['deny'] === ['powershell', 'cmd']);
t('F: a descendant cannot remove an inherited deny', in_array('powershell', $eff['deny'], true));

/* ── G. Priority within one scope (higher number wins), input order irrelevant ───────────── */
$eff = policy_resolve(policy_scope_chain($FULL), [
    'client:7' => [$asn(['metrics_interval_s' => 999], 200), $asn(['metrics_interval_s' => 111], 100)],
]);
t('G: higher priority wins within a scope', $eff['metrics_interval_s'] === 999);

/* ── H. Isolation: scopes outside the device chain are never consulted ───────────────────── */
$eff = policy_resolve(policy_scope_chain($FULL), [
    'client:999' => [$asn(['metrics_interval_s' => 1])],   // another client
    'device:41'  => [$asn(['allow_remote' => false])],     // another device
    'site:12'    => [$asn(['metrics_interval_s' => 2])],   // a site not in this chain
]);
t('H: foreign client/site/device assignments have no effect', $eff === policy_defaults());
t('H: resolver invents no keys beyond defaults + supplied docs',
    array_keys(policy_resolve(policy_scope_chain($BARE), [])) === array_keys(policy_defaults()));

/* ── I. Fingerprint: stability + server-only exclusion ───────────────────────────────────── */
$mk = static fn(array $extra): array => policy_resolve(policy_scope_chain($FULL), $extra);
$a = $mk(['client:7' => [$asn(['metrics_interval_s' => 120])]]);
$b = $mk(['client:7' => [$asn(['metrics_interval_s' => 120])]]);
t('I: identical inputs => identical etag', policy_etag($a) === policy_etag($b));
t('I: etag format is p- + 10 hex', preg_match('/^p-[0-9a-f]{10}$/', policy_etag($a)) === 1);
$noSrv   = $mk(['client:7' => [$asn(['metrics_interval_s' => 120])]]);
$withSrv = $mk(['client:7' => [$asn(['metrics_interval_s' => 120, 'thresholds' => ['cpu' => ['warn' => 50]], 'patch_settings' => ['ring' => 'fast']])]]);
$strip = static fn(array $e): array => array_diff_key($e, ['thresholds' => 1, 'patch_settings' => 1]);
t('I: server-only keys do not change the agent-facing etag',
    policy_etag($strip($withSrv)) === policy_etag($strip($noSrv)));
t('I: a real (agent-visible) change DOES change the etag',
    policy_etag($strip($mk(['client:7' => [$asn(['metrics_interval_s' => 61])]]))) !== policy_etag($strip($noSrv)));

/* ── J. Provenance (preview correctness; must equal the plain resolver) ──────────────────── */
$asnMap = [
    'client:7'  => [$asn(['metrics_interval_s' => 120, 'allowed_tools' => ['disk_cleanup']])],
    'site:3'    => [$asn(['metrics_interval_s' => 300])],
    'device:42' => [$asn(['allow_remote' => false])],
];
$pr = policy_resolve_with_provenance(policy_scope_chain($FULL), $asnMap);
t('J: provenance effective === plain resolver effective',
    $pr['effective'] === policy_resolve(policy_scope_chain($FULL), $asnMap));
t('J: site is recorded as the decider of the interval (overrode client)',
    $pr['sources']['metrics_interval_s']['scope'] === 'site' && $pr['sources']['metrics_interval_s']['overridden'] === true);
t('J: device override of a default is marked overridden by device',
    $pr['sources']['allow_remote']['scope'] === 'device' && $pr['sources']['allow_remote']['overridden'] === true);
t('J: untouched default is attributed to the platform default, not overridden',
    $pr['sources']['max_blast_radius']['scope'] === 'default' && $pr['sources']['max_blast_radius']['overridden'] === false);
$prDeny = policy_resolve_with_provenance(policy_scope_chain($FULL), [
    'client:7' => [$asn(['deny' => ['powershell']])],
    'group:9'  => [$asn(['deny' => ['cmd']])],
]);
t('J: deny provenance lists every contributing scope',
    ($prDeny['sources']['deny']['contributors'] ?? null) !== null
    && in_array('client', $prDeny['sources']['deny']['contributors'], true)
    && in_array('group', $prDeny['sources']['deny']['contributors'], true));

echo "\n";
if ($FAIL > 0) { echo "PHASE 1F.1 POLICY TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 1F.1 POLICY TESTS PASSED: all $PASS checks passed.\n";
exit(0);
