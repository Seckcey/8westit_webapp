<?php
/** No DB. --dump-matrix [portal-source-directory] also runs against the unmodified base. */
declare(strict_types=1);
require __DIR__ . '/agent_update_core_fixture.php';
$dump = ($argv[1] ?? '') === '--dump-matrix';
$root = core_test_root();
core_test_boot($root, $root, $dump ? ($argv[2] ?? dirname(__DIR__)) : dirname(__DIR__));
$v1 = core_test_publish_v1($root);
$CONFIG = ['base_url' => 'https://portal.example.test', 'agent_update' => ['enabled' => true, 'target_version' => '1.28.1'],
    'installer_delivery' => core_test_policy() + ['package_catalog_sha256' => $v1]];
$row = core_test_row();
$matrix = ['embedded' => ['agent_version' => '1.26.18'], 'modular' => ['agent_version' => '1.26.19'],
    'older' => ['agent_version' => '1.27.9'], 'no_capability' => ['capabilities_json' => '[]'], 'predecessor' => [],
    'held' => ['update_held' => 1], 'missing_policy' => ['update_held' => null], 'equal' => ['agent_version' => '1.28.1'],
    'newer' => ['agent_version' => '1.29.0'], 'linux' => ['os_name' => 'Linux']];
$before = [];
$matrixRow = $row;
$matrixRow['modules_json'] = '[]'; // Keep the original ten v1 comparison inputs.
foreach ($matrix as $label => $overrides) $before[$label] = resolve_agent_update($overrides + $matrixRow);
if ($dump) { echo json_encode($before, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n"; exit; }

function same_core(mixed $expected, mixed $actual, string $label): void
{
    if ($actual !== $expected) throw new RuntimeException($label . ': expected ' . json_encode($expected) . ', observed ' . json_encode($actual));
}
$catalog = core_test_catalog($root);
$pin = core_test_pin($root, $catalog);
$au = &$CONFIG['agent_update'];
$policy = &$CONFIG['installer_delivery'];
foreach ([true, 1290, ['invalid']] as $badTarget) {
    $au['core_target_version'] = $badTarget;
    same_core(null, resolve_agent_update($row), 'malformed configured target cannot fall back to v1');
}
$au['core_target_version'] = '1.30.0';
$loadCore = static function () use ($root, &$policy): ?array { return mp_wp2_load($root, $policy); };
same_core(null, $loadCore(), 'S5 absent core pin');
$policy['core_catalog_sha256'] = $pin;
$loaded = $loadCore();
same_core($catalog + ['catalog_sha256' => $pin], $loaded, 'S5 validated catalog with its pin');
$openCore = static fn() => mp_wp2_open_core($root, $loaded);
$opened = $openCore();
$handle = $opened['handle'] ?? null;
same_core('resource (stream)', get_debug_type($handle), 'S5 verified core handle type');
try {
    unset($opened['handle']);
    same_core(['bytes' => $catalog['packages']['core']['bytes'], 'sha256' => $catalog['packages']['core']['sha256'],
        'filename' => 'agent-template-core.msi'], $opened, 'S5 descriptor metadata');
    same_core(0, ftell($handle), 'S5 verified descriptor position before streaming');
    $body = stream_get_contents($handle);
    same_core(bin2hex("core\0MSI\xff"), is_string($body) ? bin2hex($body) : $body, 'S5 pinned bytes read from the returned handle (hex)');
} finally { fclose($handle); }
$decision = static fn(array $r) => agent_update_core_decision($r, $GLOBALS['CONFIG']['agent_update']);
$assertGate = static function (string $reason, array $r) use ($decision): void {
    same_core(['directive' => null, 'reason' => $reason], $decision($r), $reason);
    same_core(null, resolve_agent_update($r), $reason . ' must not fall back to available v1');
};
$wire = resolve_agent_update($row);
$expected = ['target_version' => '1.30.0',
    'url' => $CONFIG['base_url'] . '/api/agent_update.php?catalog=' . $pin . '&layout=core&variant=core&module=core',
    'sha256' => $catalog['packages']['core']['sha256'], 'variant' => 'core',
    'package' => ['schema' => $catalog['schema'], 'catalog_sha256' => $pin, 'source_commit' => $catalog['source_commit'],
        'layout' => 'core', 'variant' => 'core', 'versions' => $catalog['versions'], 'features' => $catalog['features'],
        'bytes' => $catalog['packages']['core']['bytes'], 'modules' => $catalog['modules'], 'payloads' => []],
    'authenticode' => ['required' => true, 'expected_publisher' => 'Fixture Publisher', 'allowed_thumbprints' => [str_repeat('A', 40)]]];
same_core($expected, $wire, 'B2 exact directive and PHP field types');
$json = json_encode($wire, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$decoded = json_decode($json);
same_core(true, is_object($decoded->package->versions) && is_object($decoded->package->features)
    && is_int($decoded->package->bytes) && is_int($decoded->package->modules[0]->bytes)
    && $decoded->package->payloads === [] && str_contains($json, $expected['url']), 'JSON wire types and literal URL');
same_core('offer', $decision($row)['reason'], 'eligible row');
unset($au['target_version']);
same_core($expected, resolve_agent_update($row), 'core publication is independent of the v1 target');
$au['target_version'] = '1.28.1';
$au['core_target_version'] = '';
same_core($before['predecessor'], resolve_agent_update($row), 'removing core target stops offers with the pin still present');
$au['core_target_version'] = '1.30.0';
foreach (['1.28.9', '2147483648.0.0'] as $invalidVersion) {
    $candidate = $catalog; $candidate['versions']['agent'] = $invalidVersion; $candidate['versions']['msi'] = $invalidVersion . '.0';
    $policy['core_catalog_sha256'] = core_test_pin($root, $candidate);
    try { mp_wp_core_load($root, $policy); }
    catch (Throwable $e) { continue; }
    throw new RuntimeException('catalog accepted ineligible or unparseable agent version ' . $invalidVersion);
}
$policy['core_catalog_sha256'] = core_test_pin($root, $catalog);
foreach (['older', 'no_capability', 'embedded', 'modular'] as $label) {
    $r = $matrix[$label] + $row;
    same_core(null, $decision($r), "B4 $label uses v1");
    same_core($before[$label], resolve_agent_update($r), "B1 $label v1 directive unchanged");
    same_core('lite', $before[$label]['variant'], "$label v1 publication genuinely offers");
}
$au['fleet_wide'] = false;
$assertGate('not_selected', ['target_version' => '1.28.1'] + $row);
same_core($expected, resolve_agent_update(['target_version' => '1.30.0'] + $row), 'selected exact core canary');
$au['fleet_wide'] = true;
foreach (['1.30.0','1.31.0'] as $version) $assertGate('no_newer', ['agent_version' => $version] + $row);
foreach ([null, '', '{', '{}', '{"0":{}}', 'null', 'false', '["bad row"]'] as $bad) $assertGate('modules_unreported', ['modules_json' => $bad] + $row);
$empty = ['modules_json' => '[]'] + $row;
same_core(['directive' => null, 'reason' => 'modules_unreported'], $decision($empty), 'empty module list on an eligible core device');
same_core(null, resolve_agent_update($empty), 'empty module list with a valid v1 publication');
$assertGate('modules_blocked', ['modules_json' => '[{"state":"ready"},{"state":"blocked"}]'] + $row);
same_core($expected, resolve_agent_update(['modules_json' => '[{"state":"failed"}]'] + $row), 'failed is reported but allowed');
foreach ([null, '', strtoupper($pin), str_repeat('0', 64)] as $bad) {
    $policy['core_catalog_sha256'] = $bad;
    core_test_expect_unavailable('S5 present invalid core pin ' . json_encode($bad), $loadCore);
    $assertGate('package_unavailable', $row);
    same_core($before['older'], resolve_agent_update($matrix['older'] + $row), 'broken core leaves v1 available');
}
unset($policy['core_catalog_sha256']);
$assertGate('package_unavailable', $row);
$policy['core_catalog_sha256'] = $pin;
$catalogPath = $root . '/installers/windows-package-catalog-v2.json';
unlink($catalogPath); $assertGate('package_unavailable', $row);
core_test_expect_unavailable('S5 missing pinned catalog file', $loadCore);
foreach (['{', str_repeat(' ', 131073)] as $bytes) {
    core_test_put($catalogPath, $bytes); $policy['core_catalog_sha256'] = hash('sha256', $bytes);
    core_test_expect_unavailable('S5 invalid pinned catalog of ' . strlen($bytes) . ' bytes', $loadCore);
    $assertGate('package_unavailable', $row);
}
$policy['core_catalog_sha256'] = core_test_pin($root, $catalog);
$au['core_target_version'] = '1.31.0';
$assertGate('package_unavailable', $row);
$au['core_target_version'] = '1.30.0';
foreach (['http://portal.test', 'https://user@portal.test','https://portal.test?query=1','https://portal.test/#frag'] as $base) {
    $originalBase = $CONFIG['base_url']; $CONFIG['base_url'] = $base;
    $assertGate('package_unavailable', $row);
    $CONFIG['base_url'] = $originalBase;
}
foreach (['require_authenticode' => false, 'expected_publisher' => '', 'allowed_thumbprints' => []] as $k => $v) {
    $saved = $policy[$k]; $policy[$k] = $v;
    $assertGate('package_unavailable', $row);
    $policy[$k] = $saved;
}

// Each mutation changes one catalog rule; re-pin the changed bytes so rejection occurs inside validation.
$mutations = [
    ['schema', 'v1'], ['source_clean', 1], ['source_commit', str_repeat('A', 40)], ['versions.agent', '1.28.9'],
    ['versions.agent', '2147483648.0.0'], ['versions.msi', '1.30.0'], ['versions.companion', 'bad'],
    ['features.included', ['companion','agent','remote']], ['features.included', (object)['agent','companion','remote']],
    ['features.agent_exe_sha256',''], ['features.companion_exe_sha256',str_repeat('F',64)], ['features.source_inventory_sha256',false],
    ['modules', (object)$catalog['modules']], ['modules', array_reverse($catalog['modules'])], ['modules', [$catalog['modules'][0]]],
    ['modules.0.name','remote'], ['modules.1.name','execution'], ['modules.0.version',''], ['modules.0.version',str_repeat('1', 33)],
    ['modules.0.version','opaque'], ['modules.0.version','0.160.1'], ['modules.0.bytes',0], ['modules.0.bytes',2.0],
    ['modules.0.bytes','9'], ['modules.0.bytes',536870913], ['modules.1.sha256','bad'],
    ['packages.core.filename','other.msi'], ['packages.core.bytes',0], ['packages.core.bytes','99'],
    ['packages.core.bytes',60000000], ['packages.core.sha256','bad'], ['packages.core.payloads',(object)[]],
    ['packages.core.payloads',['external.cab']], ['packages.core.signature.status','Unknown'],
    ['packages.core.signature.digestAlgorithm','SHA1'], ['packages.core.signature.timestamp',null], ['packages.core.signature.timestamp',''],
    ['packages.core.signature.signerSubject','unrelated'], ['packages.core.signature.thumbprint',str_repeat('B',40)],
];
foreach (['', 'versions.', 'features.', 'modules.0.', 'packages.', 'packages.core.'] as $prefix) $mutations[] = [$prefix . 'extra', 1];
// Removing an expected key with no replacement is independently refused at every exact-object boundary.
foreach ([['schema'], ['versions','msi'], ['features','included'], ['modules',1,'bytes'], ['packages','core'],
    ['packages','core','signature']] as $parts) {
    $bad = $catalog; $node = &$bad; $last = array_pop($parts);
    foreach ($parts as $key) $node = &$node[$key];
    unset($node[$last], $node);
    $policy['core_catalog_sha256'] = core_test_pin($root, $bad);
    $assertGate('package_unavailable', $row);
}
foreach ($mutations as [$path, $value]) {
    $bad = $catalog; $node = &$bad;
    foreach (explode('.', $path) as $key) $node = &$node[$key];
    $node = $value; unset($node);
    $policy['core_catalog_sha256'] = core_test_pin($root, $bad);
    try { mp_wp_core_load($root, $policy); }
    catch (Throwable $e) { continue; }
    throw new RuntimeException("catalog accepted invalid $path = " . json_encode($value));
}
$policy['core_catalog_sha256'] = core_test_pin($root, $catalog);
$msi = "$root/installers/packages/{$catalog['source_commit']}/core/agent-template-core.msi";
$module = "$root/installers/modules/execution/{$catalog['modules'][0]['sha256']}/codex.exe";
$pristine = file_get_contents($msi);
foreach ([$msi, $module] as $path) {
    $original = file_get_contents($path);
    unlink($path); $assertGate('package_unavailable', $row);
    if ($path === $msi) core_test_expect_unavailable('S5 missing core MSI', $openCore);
    core_test_put($path, $original . 'x'); $assertGate('package_unavailable', $row);
    if ($path === $msi) core_test_expect_unavailable('S5 core MSI with an extra byte', $openCore);
    core_test_put($path, $original);
}
core_test_put($msi, str_repeat('x', strlen($pristine))); $assertGate('package_unavailable', $row);
core_test_expect_unavailable('S5 core MSI of the pinned size with different content', $openCore);
core_test_put($msi, $pristine);
core_test_put($module, str_repeat('x', strlen('execution')));
same_core($expected, resolve_agent_update($row), 'heartbeat checks module length only');
same_core('core_module', mp_wp_core_drift_findings($root, $policy, $au)[0]['kind'], 'drift hashes catalog module');
core_test_put($module, 'execution');
// Boundary probes use real sparse files; no max-size accepted case relies on a mock or a stale hash.
foreach ([29999999, 30000000, 59999999, 60000000] as $size) {
    $h = fopen($msi, 'wb'); ftruncate($h, $size); fclose($h);
    $c = $catalog; $c['packages']['core']['bytes'] = $size; $c['packages']['core']['sha256'] = hash_file('sha256', $msi);
    $policy['core_catalog_sha256'] = core_test_pin($root, $c);
    foreach (['1.28.0' => 30000000, '1.29.0' => 60000000] as $reported => $limit) {
        $r = ['agent_version' => $reported] + $row;
        $want = $size >= 60000000 ? 'package_unavailable' : ($size >= $limit ? 'too_large' : 'offer');
        same_core($want, $decision($r)['reason'], "B6 $reported, $size bytes");
        same_core($want === 'offer' ? $size : null, resolve_agent_update($r)['package']['bytes'] ?? null, 'B6 resolver');
    }
    if ($size === 30000000) same_core(['core_size'], array_column(mp_wp_core_drift_findings($root, $policy, $au), 'kind'), 'B9 predecessor cap');
}
echo "Core catalog, resolver, byte limits and v1 matrix passed.\n";
