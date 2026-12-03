<?php
/** Private CLI fixtures shared by the S4 resolver, HTTP and frozen-client tests. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function core_test_root(): string
{
    $root = sys_get_temp_dir() . '/mp-core-' . bin2hex(random_bytes(8));
    if (!mkdir($root, 0700)) throw new RuntimeException('Could not create private core fixture');
    register_shutdown_function(static function () use ($root): void {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isLink() || !$entry->isDir()) unlink($entry->getPathname());
            else rmdir($entry->getPathname());
        }
        rmdir($root);
    });
    return $root;
}

/** Only the config accessor is substituted. All decisions and file verification use the selected source tree. */
function core_test_boot(string $private, string $appRoot, string $portalSource): void
{
    define('APP_ROOT', $appRoot);
    mkdir($private . '/lib', 0700);
    file_put_contents($private . '/lib/bootstrap.php', '<?php function cfg($key, $default=null) { return $GLOBALS["CONFIG"][$key] ?? $default; }');
    foreach (['update', 'capabilities', 'windows_package', 'installer_delivery', 'agent_modules'] as $lib) {
        if (!copy($portalSource . '/lib/' . $lib . '.php', $private . '/lib/' . $lib . '.php')) {
            throw new RuntimeException('Could not copy ' . $lib);
        }
    }
    require_once $private . '/lib/update.php';
}

function core_test_put(string $path, string $bytes): void
{
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
    if (file_put_contents($path, $bytes) !== strlen($bytes)) throw new RuntimeException('Fixture write failed');
}

function core_test_signature(): array
{
    return ['status' => 'Valid', 'signerSubject' => 'CN=Fixture Publisher', 'thumbprint' => str_repeat('A', 40),
        'digestAlgorithm' => 'SHA256', 'timestamp' => 'rfc3161'];
}

function core_test_policy(): array
{
    return ['require_authenticode' => true, 'expected_publisher' => 'Fixture Publisher',
        'allowed_thumbprints' => [str_repeat('A', 40)]];
}

function core_test_row(): array
{
    return ['os_name' => 'Windows 11', 'agent_version' => '1.28.0', 'update_held' => 0, 'target_version' => '',
        'capabilities_json' => '["modules_v1"]',
        'modules_json' => '[{"name":"execution","version":"3.2.1","state":"ready","error":"","pct":100}]'];
}

/** Both S5 entry points expose the same exception for an unavailable publication. */
function core_test_expect_unavailable(string $fact, callable $read): void
{
    try {
        $value = $read();
        if (is_resource($value['handle'] ?? null)) fclose($value['handle']);
        $observed = 'returned ' . get_debug_type($value);
    } catch (Throwable $e) {
        if (get_class($e) === RuntimeException::class && $e->getMessage() === 'Windows package verification unavailable.') return;
        $observed = get_class($e) . ' with message ' . $e->getMessage();
    }
    throw new RuntimeException("$fact expected RuntimeException('Windows package verification unavailable.'), observed $observed");
}

function core_test_publish_v1(string $root, string $version = '1.28.1'): string
{
    $c = ['schema' => 'milepost.windows-packages.v1', 'source_commit' => str_repeat('a', 40), 'source_clean' => true,
        'versions' => ['agent' => $version, 'msi' => $version . '.0', 'executor' => '1.0.0', 'companion' => '1.0.0'],
        'features' => ['included' => ['agent', 'westy', 'execution'], 'agent_exe_sha256' => str_repeat('1', 64),
            'companion_exe_sha256' => str_repeat('2', 64), 'executor_sha256' => str_repeat('3', 64),
            'source_inventory_sha256' => str_repeat('4', 64)], 'packages' => []];
    foreach (['embedded', 'modular'] as $layout) foreach (['lite', 'full'] as $variant) {
        $body = "v1-$layout-$variant";
        $p = ['filename' => "agent-template-$variant.msi", 'bytes' => strlen($body), 'sha256' => hash('sha256', $body),
            'payloads' => [], 'signature' => core_test_signature()];
        if ($layout === 'modular') foreach ($variant === 'full' ? ['execution', 'remote'] : ['execution'] as $name) {
            $p['payloads'][] = ['module' => $name, 'filename' => "milepost-$name.cab", 'bytes' => strlen($body),
                'sha256' => hash('sha256', $body)];
        }
        foreach (array_merge([$p], $p['payloads']) as $file) {
            core_test_put("$root/installers/packages/{$c['source_commit']}/$layout/$variant/{$file['filename']}", $body);
        }
        $c['packages'][$layout][$variant] = $p;
    }
    $json = json_encode($c, JSON_THROW_ON_ERROR);
    core_test_put($root . '/installers/windows-package-catalog.json', $json);
    return hash('sha256', $json);
}

function core_test_catalog(string $root): array
{
    $body = "core\0MSI\xff";
    $commit = str_repeat('b', 40);
    core_test_put("$root/installers/packages/$commit/core/agent-template-core.msi", $body);
    $modules = [];
    foreach (['execution' => 'codex.exe', 'computer_use' => 'cua-driver.exe'] as $name => $file) {
        $hash = hash('sha256', $name);
        core_test_put("$root/installers/modules/$name/$hash/$file", $name);
        // An unfamiliar numeric version permits small synthetic pins in the frozen reader.
        $modules[] = ['name' => $name, 'version' => '3.2.1', 'bytes' => strlen($name), 'sha256' => $hash];
    }
    return ['schema' => 'milepost.windows-packages.v2', 'source_commit' => $commit, 'source_clean' => true,
        'versions' => ['agent' => '1.30.0', 'msi' => '1.30.0.0', 'companion' => '0.1.22'],
        'features' => ['included' => ['agent','companion','remote'], 'agent_exe_sha256' => str_repeat('1', 64),
            'companion_exe_sha256' => str_repeat('2', 64), 'source_inventory_sha256' => str_repeat('3', 64)],
        'modules' => $modules, 'packages' => ['core' => ['filename' => 'agent-template-core.msi', 'bytes' => strlen($body),
            'sha256' => hash('sha256', $body), 'payloads' => [], 'signature' => core_test_signature()]]];
}

function core_test_pin(string $root, array $catalog): string
{
    $json = json_encode($catalog, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    core_test_put($root . '/installers/windows-package-catalog-v2.json', $json);
    return hash('sha256', $json);
}
