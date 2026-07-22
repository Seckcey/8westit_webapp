<?php
/**
 * LAN discovery (PR 1): portal unit tests for lib/lan.php. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/lan_discovery_test.php
 *
 * DB-free, web-server-free, and fully ISOLATED FROM THE CHECKOUT: builds a private portal tree
 * in the OS temp dir, copies the ACTUAL bootstrap.php + lan.php into it, and writes a test-only
 * config.php INSIDE that tree. The pure surface (gate helpers, MAC/subnet normalization, report
 * sanitization) is proven with injected config and no database; the DB-touching upsert is thin
 * PDO plumbing by design (mp_job_insert philosophy) and is covered by the sanitize contract here.
 * Exit 0 = all pass. NEVER deploy portal/tests/ to the web host (CLI harness only).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-landisc-';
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
foreach (['bootstrap.php', 'lan.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
if (file_put_contents($root . '/portal/config/config.php', "<?php\nreturn [];\n") === false) {
    fwrite(STDERR, "could not write the fixture config\n"); exit(2);
}

// bootstrap.php calls mb_internal_encoding() at include time; shim only when the extension is absent.
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
    function mb_substr($s, $start, $len = null, $enc = null) { return substr((string)$s, (int)$start, $len === null ? null : (int)$len); }
}

require_once $root . '/portal/lib/lan.php';   // the COPY, confined to the private temp tree

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}
$setCfg = static function ($lan) : void { global $CONFIG; $CONFIG['lan_discovery'] = $lan; };

echo "lan discovery: gates, normalization, sanitize\n";

/* ── Gate helpers (fail closed: missing/malformed = off) ───────────────────── */
$setCfg(null);                                  t('gate absent => off', lan_enabled() === false);
$setCfg('garbage');                             t('gate malformed => off', lan_enabled() === false);
$setCfg(['enabled' => false]);                  t('enabled=false => off', lan_enabled() === false);
$setCfg(['enabled' => true]);                   t('enabled=true => on', lan_enabled() === true);
$setCfg([]);                                    t('interval default 6', lan_scan_interval_hours() === 6);
$setCfg(['scan_interval_hours' => 0]);          t('interval clamps low to 1', lan_scan_interval_hours() === 1);
$setCfg(['scan_interval_hours' => 100]);        t('interval clamps high to 72', lan_scan_interval_hours() === 72);
$setCfg(['scan_interval_hours' => 12]);         t('interval honors value', lan_scan_interval_hours() === 12);

/* ── MAC + subnet normalization ────────────────────────────────────────────── */
t('mac colon ok', lan_normalize_mac('aa:bb:cc:dd:ee:ff') === 'AA:BB:CC:DD:EE:FF');
t('mac dash ok', lan_normalize_mac('aa-bb-cc-dd-ee-ff') === 'AA:BB:CC:DD:EE:FF');
t('mac bare ok', lan_normalize_mac('aabbccddeeff') === 'AA:BB:CC:DD:EE:FF');
t('mac short rejected', lan_normalize_mac('aabbcc') === '');
t('mac non-hex rejected', lan_normalize_mac('zz:bb:cc:dd:ee:ff') === '');
t('mac empty rejected', lan_normalize_mac('') === '');
t('subnet of ip', lan_subnet24('10.0.0.7') === '10.0.0');
t('subnet rejects ipv6', lan_subnet24('fe80::1') === '');
t('subnet rejects garbage', lan_subnet24('hello') === '');

/* ── Report sanitize (untrusted agent input) ───────────────────────────────── */
t('non-array => null', lan_sanitize_report('nope') === null);
t('missing nodes => null', lan_sanitize_report(['x' => 1]) === null);
t('nodes not array => null', lan_sanitize_report(['nodes' => 'x']) === null);
$empty = lan_sanitize_report(['nodes' => []]);
t('empty nodes ok', is_array($empty) && $empty['nodes'] === [] && $empty['truncated'] === false);

$good = lan_sanitize_report(['nodes' => [[
    'ip' => '10.0.0.25', 'mac' => 'aa-bb-cc-dd-ee-ff', 'hostname' => "PC-01\x07",
    'os_guess' => 'windows', 'open_ports' => [3389, 445, 445, 9999, '22'], 'is_gateway' => true,
]]]);
$gn = $good['nodes'][0] ?? null;
t('good node kept', $gn !== null);
t('mac normalized', $gn && $gn['mac'] === 'AA:BB:CC:DD:EE:FF');
t('hostname control chars stripped', $gn && $gn['hostname'] === 'PC-01');
t('ports filtered+deduped+sorted', $gn && $gn['open_ports'] === '22,445,3389');
t('gateway flag kept', $gn && $gn['is_gateway'] === 1);

$bad = lan_sanitize_report(['nodes' => [
    ['ip' => 'not-an-ip'], ['ip' => 'fe80::1'], ['mac' => 'aa:bb:cc:dd:ee:ff'],
    ['ip' => '10.0.0.9', 'os_guess' => 'plan9', 'unknown_key' => 'x'],
]]);
t('bad rows dropped, good kept', is_array($bad) && count($bad['nodes']) === 1);
t('unknown os => empty', $bad['nodes'][0]['os_guess'] === '');
t('missing mac => empty', $bad['nodes'][0]['mac'] === '');
t('missing ports => empty', $bad['nodes'][0]['open_ports'] === '');

$many = ['nodes' => []];
for ($i = 0; $i < 600; $i++) $many['nodes'][] = ['ip' => '10.0.0.' . (($i % 250) + 1)];
$cap = lan_sanitize_report($many);
t('512-node cap + truncated', is_array($cap) && count($cap['nodes']) === 512 && $cap['truncated'] === true);
$tr = lan_sanitize_report(['nodes' => [], 'truncated' => 1]);
t('truncated flag passthrough', $tr['truncated'] === true);

/* ── lan_agent_mac (managed-agent MAC from inventory) ──────────────────────── */
$inv = ['network' => [
    ['ipv4' => '10.0.0.50', 'mac' => 'aa-bb-cc-dd-ee-01'],
    ['ipv4' => '192.168.1.5', 'mac' => 'AABBCCDDEE02'],
]];
t('mac matching local_ip wins', lan_agent_mac(['local_ip' => '192.168.1.5'], $inv) === 'AA:BB:CC:DD:EE:02');
t('mac normalized from any form', lan_agent_mac(['local_ip' => '10.0.0.50'], $inv) === 'AA:BB:CC:DD:EE:01');
t('no ip match => first MAC fallback', lan_agent_mac(['local_ip' => '172.16.0.9'], $inv) === 'AA:BB:CC:DD:EE:01');
t('no inventory => empty', lan_agent_mac(['local_ip' => '10.0.0.50'], null) === '');
t('empty inventory nets => empty', lan_agent_mac(['local_ip' => 'x'], ['network' => 'garbage']) === '');
t('no usable MACs => empty', lan_agent_mac(['local_ip' => ''], ['network' => [['ipv4' => '1.2.3.4', 'mac' => '']]]) === '');
t('skips empty MAC, uses next NIC', lan_agent_mac(['local_ip' => ''],
    ['network' => [['ipv4' => '1.2.3.4', 'mac' => ''], ['ipv4' => '5.6.7.8', 'mac' => 'aabbccddee03']]]) === 'AA:BB:CC:DD:EE:03');

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
