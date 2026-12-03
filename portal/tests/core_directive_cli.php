<?php
/** Test tool only. Point at a fixture installers directory; no database or application configuration is opened. */
declare(strict_types=1);
require __DIR__ . '/agent_update_core_fixture.php';
if (!in_array($argc, [4,7], true)) {
    fwrite(STDERR, "Usage: core_directive_cli.php INSTALLERS HTTPS_BASE REPORTED_VERSION [PUBLISHER THUMBPRINT CATALOG_SHA256]\n"); exit(2);
}
try {
    $dir = realpath($argv[1]);
    if ($dir === false || basename($dir) !== 'installers' || is_link($argv[1])) throw new RuntimeException('Expected a fixture installers directory');
    $path = $dir . '/windows-package-catalog-v2.json';
    if (!is_file($path) || is_link($path)) throw new RuntimeException('Fixture v2 catalog unavailable');
    $bytes = file_get_contents($path, false, null, 0, 131073);
    if ($bytes === false || strlen($bytes) > 131072) throw new RuntimeException('Invalid fixture catalog length');
    $catalog = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    $sig = $catalog['packages']['core']['signature'] ?? [];
    // Three-argument convenience for a test tree only. CI passes independent signer and catalog pins.
    $CONFIG = ['base_url' => $argv[2], 'agent_update' => ['enabled' => true, 'core_target_version' => $catalog['versions']['agent'] ?? ''],
        'installer_delivery' => ['core_catalog_sha256' => $argv[6] ?? hash('sha256', $bytes), 'require_authenticode' => true,
            'expected_publisher' => $argv[4] ?? ($sig['signerSubject'] ?? ''), 'allowed_thumbprints' => [$argv[5] ?? ($sig['thumbprint'] ?? '')]]];
    core_test_boot(core_test_root(), dirname($dir), dirname(__DIR__));
    $row = ['agent_version' => $argv[3]] + core_test_row();
    $directive = resolve_agent_update($row);
    if (($directive['variant'] ?? null) !== 'core') {
        $reason = agent_update_core_decision($row, $CONFIG['agent_update'])['reason'] ?? 'off_track';
        throw new RuntimeException('No core directive for reported ' . $argv[3] . ', observed ' . $reason);
    }
    echo json_encode($directive, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
