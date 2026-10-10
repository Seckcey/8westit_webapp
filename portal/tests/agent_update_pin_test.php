<?php
/**
 * Agent self-update TRUST ANCHOR: portal unit tests. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/agent_update_pin_test.php
 *
 * Covers the config-pinned expected_sha256 control in lib/update.php: the portal must FAIL
 * CLOSED (advertise nothing) whenever auto-update is enabled without a valid release pin for
 * the active variant, or when the on-disk template's bytes do not match the pin — and must
 * advertise exactly the PINNED hash (never a self-computed one) when everything matches.
 *
 * DB-free, web-server-free, and fully ISOLATED FROM THE CHECKOUT. It builds a unique private
 * portal tree beneath the OS temporary directory, copies the ACTUAL current bootstrap.php and
 * update.php into it, writes a test-only config.php INSIDE that private tree (pointing at a
 * deliberately unreachable database — 127.0.0.1:1, obviously-fake name/user, empty password),
 * and drops a tiny dummy "template MSI" whose content hash the test controls. The whole tree
 * is torn down on shutdown (success or failure). Exit 0 = all pass.
 *
 * The pin-failure paths exercise agent_update_pin_audit() against the unreachable DB, which
 * also proves the audit wrapper can never break enroll/heartbeat on a logging hiccup.
 *
 * NEVER deploy portal/tests/ to the web host (CLI harness only).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* ── Build a unique, private, confined temporary portal tree (same safety model as the 4A.2 suite) ── */
$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-aupin-';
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
    || !@mkdir($root . '/portal/config', 0700, true)
    || !@mkdir($root . '/portal/installers', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}

echo "MP_TEMP_ROOT=$root\n";   // repo-guard convention: asserted gone after the process exits.

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'update.php', 'capabilities.php', 'windows_package.php', 'installer_delivery.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}

/* Dummy template whose bytes (and therefore hash) the test fully controls. */
$liteBytes = 'MP-TEST-TEMPLATE-LITE-not-a-real-msi';
$liteHash  = hash('sha256', $liteBytes);
if (file_put_contents($root . '/portal/installers/agent-template-lite.msi', $liteBytes) === false) {
    fwrite(STDERR, "could not write the dummy template\n"); exit(2);
}

/* Test-only config INSIDE the private tree. The db block is deliberately unreachable (never a
 * credential): any db() call fails at once — which is exactly what the pin-audit paths hit. */
$fixturePhp = "<?php\nreturn " . var_export([
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 1,
        'name'    => 'mp_aupin_unreachable',
        'user'    => 'mp_aupin_unreachable',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    'base_url'     => 'https://portal.example.test',
    'agent_update' => [],
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $fixturePhp) === false) {
    fwrite(STDERR, "could not write the fixture config\n"); exit(2);
}

// bootstrap.php calls mb_internal_encoding() at include time; shim only when the extension is absent.
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
}

require_once $root . '/portal/lib/update.php';   // the COPY, confined to the private temp tree

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/** Swap the agent_update config block between scenarios (cfg() reads the same global). */
$setAu = static function (array $au): void {
    global $CONFIG;
    $CONFIG['agent_update'] = $au;
};

function test_resolve_agent_update(array $row): ?array {
    return resolve_agent_update($row + ['os_name' => 'Windows 11', 'update_held' => 0]);
}

$agentOld = ['agent_version' => '1.0.0', 'target_version' => ''];   // below every target below

echo "agent_update trust anchor (config-pinned expected_sha256)\n";

/* ── 1. The pre-existing gates are untouched ─────────────────────────────────────────────── */
$setAu([]);
t('gate absent entirely => null', test_resolve_agent_update($agentOld) === null);
$setAu(['enabled' => false, 'target_version' => '2.0.0', 'fleet_wide' => true,
        'expected_sha256' => ['lite' => $liteHash, 'full' => '']]);
t('enabled=false => null even with a valid pin', test_resolve_agent_update($agentOld) === null);
$setAu(['enabled' => true, 'target_version' => '', 'fleet_wide' => true,
        'expected_sha256' => ['lite' => $liteHash, 'full' => '']]);
t('empty target_version => null even with a valid pin', test_resolve_agent_update($agentOld) === null);

/* ── 2. Fail-closed without a valid pin (these paths hit the unreachable-DB audit wrapper) ── */
$setAu(['enabled' => true, 'target_version' => '2.0.0', 'variant' => 'lite', 'fleet_wide' => true]);
t('pin key absent => null (fail closed)', test_resolve_agent_update($agentOld) === null);
$setAu(['enabled' => true, 'target_version' => '2.0.0', 'variant' => 'lite', 'fleet_wide' => true,
        'expected_sha256' => ['lite' => '', 'full' => '']]);
t('pin empty string => null (fail closed)', test_resolve_agent_update($agentOld) === null);
$setAu(['enabled' => true, 'target_version' => '2.0.0', 'variant' => 'lite', 'fleet_wide' => true,
        'expected_sha256' => ['lite' => 'not-a-hash', 'full' => '']]);
t('pin malformed => null (fail closed)', test_resolve_agent_update($agentOld) === null);
$setAu(['enabled' => true, 'target_version' => '2.0.0', 'variant' => 'lite', 'fleet_wide' => true,
        'expected_sha256' => ['lite' => hash('sha256', 'different-bytes'), 'full' => '']]);
t('pin mismatch vs on-disk bytes => null (tamper fails closed)', test_resolve_agent_update($agentOld) === null);

/* ── 3. Pin match => advertise the PIN (and only then) ───────────────────────────────────── */
$setAu(['enabled' => true, 'target_version' => '2.0.0', 'variant' => 'lite', 'fleet_wide' => true,
        'expected_sha256' => ['lite' => strtoupper($liteHash), 'full' => '']]);   // uppercase: must normalize
$d = test_resolve_agent_update($agentOld);
t('pin match (uppercase config) => directive returned', is_array($d));
t('directive advertises the pinned hash (lowercased), not a recomputed one',
    is_array($d) && ($d['sha256'] ?? '') === $liteHash);
t('directive target/url/variant are correct',
    is_array($d)
    && ($d['target_version'] ?? '') === '2.0.0'
    && ($d['url'] ?? '') === 'https://portal.example.test/api/agent_update.php'
    && ($d['variant'] ?? '') === 'lite');

/* ── 4. Existing safety rails still hold WITH a valid pin ────────────────────────────────── */
t('version-increase-only: equal version => null',
    test_resolve_agent_update(['agent_version' => '2.0.0', 'target_version' => '']) === null);
t('version-increase-only: newer agent => null',
    test_resolve_agent_update(['agent_version' => '9.9.9', 'target_version' => '']) === null);
$setAu(['enabled' => true, 'target_version' => '2.0.0', 'variant' => 'lite', 'fleet_wide' => false,
        'expected_sha256' => ['lite' => $liteHash, 'full' => '']]);
t('canary default: not opted in => null', test_resolve_agent_update($agentOld) === null);
t('canary: per-device opt-in => directive',
    is_array(test_resolve_agent_update(['agent_version' => '1.0.0', 'target_version' => '2.0.0'])));
t('canary: stale per-device target does not authorize a newer global release',
    test_resolve_agent_update(['agent_version' => '1.0.0', 'target_version' => '1.16.0']) === null);
$setAu(['enabled' => true, 'target_version' => '2.0.0', 'variant' => 'bogus', 'fleet_wide' => true,
        'expected_sha256' => ['lite' => $liteHash, 'full' => '']]);
$d = test_resolve_agent_update($agentOld);
t('unknown variant falls back to lite', is_array($d) && ($d['variant'] ?? '') === 'lite');
$setAu(['enabled' => true, 'target_version' => '2.0.0', 'variant' => 'full', 'fleet_wide' => true,
        'expected_sha256' => ['lite' => $liteHash, 'full' => hash('sha256', 'no-such-file')]]);
t('template missing on disk => null even with a pin', test_resolve_agent_update($agentOld) === null);

/* ── 5. The pin accessor itself ──────────────────────────────────────────────────────────── */
$setAu(['expected_sha256' => ['lite' => strtoupper($liteHash), 'full' => 'garbage']]);
t('agent_update_pin returns a normalized valid pin', agent_update_pin('lite') === $liteHash);
t('agent_update_pin rejects a malformed pin', agent_update_pin('full') === '');
$setAu([]);
t('agent_update_pin empty when config absent', agent_update_pin('lite') === '');

/* ── 6. Canary opt-in consumption (sticky-flag incident fix) ─────────────────────────────── */
t('reached flag => consumed', update_optin_consumed('1.7.0', '1.7.0') === true);
t('surpassed flag => consumed', update_optin_consumed('1.8.0', '1.6.0') === true);
t('below flag => still opted in', update_optin_consumed('1.6.1', '1.7.0') === false);
t('empty flag => nothing to consume', update_optin_consumed('1.8.0', '') === false);
t('null flag => nothing to consume', update_optin_consumed('1.8.0', null) === false);
t('empty reported version => not consumed', update_optin_consumed('', '1.7.0') === false);

/* The single-MSI bridge and modular updater consume one immutable release identity. */
$catalog=['schema'=>'milepost.windows-packages.v1','source_clean'=>true,'source_commit'=>str_repeat('a',40),
    'versions'=>['agent'=>'1.26.20','msi'=>'1.26.20.0','companion'=>'0.1.14','executor'=>'0.160.1'],
    'features'=>['included'=>['agent','westy','execution'],'agent_exe_sha256'=>str_repeat('a',64),'companion_exe_sha256'=>str_repeat('b',64),
        'executor_sha256'=>str_repeat('c',64),'source_inventory_sha256'=>str_repeat('d',64)],'packages'=>[]];
foreach(['embedded','modular'] as $layout)foreach(['lite','full'] as $variant){
    $bytes="fixture-$layout-$variant";
    $p=['filename'=>'agent-template-'.$variant.'.msi','bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'payloads'=>[],
        'signature'=>['status'=>'Valid','digestAlgorithm'=>'SHA256','timestamp'=>'synthetic','signerSubject'=>'CN=8 West Ventures, LLC','thumbprint'=>str_repeat('A',40)]];
    if($layout==='modular')foreach(($variant==='full'?['execution','remote']:['execution'])as$module)
        $p['payloads'][]=['module'=>$module,'filename'=>'milepost-'.$module.'.cab','bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
    $dir=$root.'/portal/installers/packages/'.$catalog['source_commit'].'/'.$layout.'/'.$variant;mkdir($dir,0700,true);
    foreach(array_merge([$p],$p['payloads'])as$a)file_put_contents($dir.'/'.$a['filename'],$bytes);
    $catalog['packages'][$layout][$variant]=$p;
}
$encoded=json_encode($catalog,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
file_put_contents($root.'/portal/installers/windows-package-catalog.json',$encoded);
$CONFIG['installer_delivery']=['package_catalog_sha256'=>hash('sha256',$encoded),'require_authenticode'=>true,
    'expected_publisher'=>'8 West Ventures, LLC','allowed_thumbprints'=>[str_repeat('A',40)]];
$setAu(['enabled'=>true,'target_version'=>'1.26.20','variant'=>'full','fleet_wide'=>false]);
$old=['agent_version'=>'1.26.18','target_version'=>'1.26.20'];
$capable=['agent_version'=>'1.26.19','target_version'=>'1.26.20'];
$bridge=test_resolve_agent_update($old);$modern=test_resolve_agent_update($capable);
t('old updater gets an embedded bridge with no cabinets',$bridge['package']['layout']==='embedded'&&$bridge['package']['payloads']===[]);
t('capable updater gets both Full module cabinets',$modern['package']['layout']==='modular'&&count($modern['package']['payloads'])===2);
t('both routes bind the same candidate catalog and versions',$bridge['package']['catalog_sha256']===$modern['package']['catalog_sha256']&&$bridge['target_version']==='1.26.20');
t('canary admission remains required with a catalog',test_resolve_agent_update(['agent_version'=>'1.26.19','target_version'=>''])===null);
t('explicit update hold still prevents module delivery',test_resolve_agent_update($capable+['update_held'=>1])===null);
$CONFIG['agent_update']['target_version']='1.26.21';$CONFIG['agent_update']['fleet_wide']=true;
t('a catalog cannot relabel old bytes as a newer version',test_resolve_agent_update($capable)===null);
$CONFIG['agent_update']['target_version']='1.26.20';
$CONFIG['installer_delivery']['package_catalog_sha256']=str_repeat('f',64);
t('a broken published catalog cannot fall back to legacy templates',test_resolve_agent_update($old)===null);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
