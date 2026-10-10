<?php
/** Shared Windows package contract. Publication is an operator-pinned catalog, never a directory scan. */
declare(strict_types=1);
require_once __DIR__ . '/installer_delivery.php';

const MP_WP_SCHEMA = 'milepost.windows-packages.v1';
const MP_WP_CLIENT_VERSION = '1.26.19';

function mp_wp_require(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Windows package verification unavailable.');
}

function mp_wp_digest($value): bool
{
    return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
}

/** Included Milepost modules are not a new billing entitlement. Full adds the existing remote media. */
function mp_wp_modules(string $variant): array
{
    mp_wp_require(in_array($variant, ['lite', 'full'], true));
    return $variant === 'full' ? ['execution', 'remote'] : ['execution'];
}

function mp_wp_validate(array $catalog, array $policy): void
{
    mp_wp_require(($catalog['schema'] ?? null) === MP_WP_SCHEMA && ($catalog['source_clean'] ?? null) === true
        && is_string($catalog['source_commit'] ?? null)
        && preg_match('/^[a-f0-9]{40}$/D', $catalog['source_commit']) === 1);
    $versions = $catalog['versions'] ?? [];
    foreach (['agent', 'companion', 'executor'] as $name) {
        mp_wp_require(is_string($versions[$name] ?? null) && preg_match('/^\d+\.\d+\.\d+$/D', $versions[$name]) === 1);
    }
    mp_wp_require(($versions['msi'] ?? null) === $versions['agent'] . '.0'
        && version_compare($versions['agent'], MP_WP_CLIENT_VERSION, '>='));
    $features = $catalog['features'] ?? [];
    mp_wp_require(is_array($features) && ($features['included'] ?? null) === ['agent', 'westy', 'execution']
        && mp_wp_digest($features['agent_exe_sha256'] ?? null)
        && mp_wp_digest($features['companion_exe_sha256'] ?? null)
        && mp_wp_digest($features['executor_sha256'] ?? null)
        && mp_wp_digest($features['source_inventory_sha256'] ?? null));
    $cfg = id_delivery_config($policy);
    mp_wp_require($cfg['require_authenticode'] && $cfg['allowed_thumbprints'] !== [] && trim($cfg['expected_publisher']) !== '');
    foreach (['embedded', 'modular'] as $layout) {
        foreach (['lite', 'full'] as $variant) {
            $p = $catalog['packages'][$layout][$variant] ?? null;
            mp_wp_require(is_array($p) && id_keys_exact($p, ['filename', 'bytes', 'sha256', 'payloads', 'signature'])
                && ($p['filename'] ?? null) === id_installer_filename($variant)
                && is_int($p['bytes'] ?? null) && $p['bytes'] > 0 && $p['bytes'] <= 536870912
                && mp_wp_digest($p['sha256'] ?? null) && is_array($p['payloads'] ?? null));
            $s = $p['signature'] ?? [];
            mp_wp_require(($s['status'] ?? null) === 'Valid' && ($s['digestAlgorithm'] ?? null) === 'SHA256'
                && is_string($s['timestamp'] ?? null) && $s['timestamp'] !== ''
                && is_string($s['signerSubject'] ?? null) && stripos($s['signerSubject'], $cfg['expected_publisher']) !== false
                && is_string($s['thumbprint'] ?? null) && in_array(strtoupper($s['thumbprint']), $cfg['allowed_thumbprints'], true));
            $names = $layout === 'modular' ? mp_wp_modules($variant) : [];
            mp_wp_require(array_is_list($p['payloads']) && count($p['payloads']) === count($names));
            if ($layout === 'modular') mp_wp_require($p['bytes'] < 25000000);
            foreach ($names as $i => $name) {
                $f = $p['payloads'][$i];
                mp_wp_require(is_array($f) && id_keys_exact($f, ['module', 'filename', 'bytes', 'sha256'])
                    && $f['module'] === $name && $f['filename'] === 'milepost-' . $name . '.cab'
                    && is_int($f['bytes']) && $f['bytes'] > 0 && $f['bytes'] <= 536870912 && mp_wp_digest($f['sha256']));
            }
        }
    }
}

/** Hash and stream the same descriptor. Never follow artifact or ancestor symlinks. */
function mp_wp_open(string $root, string $relative, array $expected)
{
    mp_wp_require(preg_match('~^(?:[a-f0-9]{40}/(?:embedded|modular)/(?:lite|full)/)?[a-z0-9.-]+$~D', $relative) === 1);
    $base = realpath($root);
    mp_wp_require($base !== false && is_dir($base) && !is_link($root));
    $path = $base;
    foreach (explode('/', $relative) as $part) {
        mp_wp_require($part !== '.' && $part !== '..');
        $path .= DIRECTORY_SEPARATOR . $part;
        mp_wp_require(!is_link($path));
    }
    $h = @fopen($path, 'rb');
    mp_wp_require(is_resource($h));
    try {
        $stat = fstat($h);
        mp_wp_require(is_array($stat) && ($stat['mode'] & 0170000) === 0100000
            && $stat['size'] === $expected['bytes']);
        $hash = hash_init('sha256'); hash_update_stream($hash, $h);
        mp_wp_require(hash_equals($expected['sha256'], hash_final($hash)));
        rewind($h);
        return $h;
    } catch (Throwable $e) { fclose($h); throw $e; }
}

/** Absent publication preserves the established route; a configured but broken publication never falls back. */
function mp_wp_load(string $appRoot, array $raw): ?array
{
    if (!array_key_exists('package_catalog_sha256', $raw)) return null;
    $pin = $raw['package_catalog_sha256'];
    mp_wp_require(mp_wp_digest($pin));
    $path = $appRoot . '/installers/windows-package-catalog.json';
    mp_wp_require(is_file($path) && !is_link($path));
    $bytes = @file_get_contents($path, false, null, 0, 131073);
    mp_wp_require(is_string($bytes) && strlen($bytes) <= 131072 && hash_equals($pin, hash('sha256', $bytes)));
    $catalog = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    mp_wp_require(is_array($catalog));
    mp_wp_validate($catalog, $raw);
    $catalog['catalog_sha256'] = $pin;
    return $catalog;
}

function mp_wp_package(array $catalog, string $layout, string $variant): array
{
    mp_wp_require(in_array($layout, ['embedded', 'modular'], true));
    mp_wp_modules($variant);
    $p = $catalog['packages'][$layout][$variant];
    return array_merge($p, ['source_commit' => $catalog['source_commit'], 'catalog_sha256' => $catalog['catalog_sha256'],
        'versions' => $catalog['versions'], 'features' => $catalog['features'], 'layout' => $layout, 'variant' => $variant]);
}

function mp_wp_artifact(array $package, string $module): array
{
    if ($module === 'core') return ['filename' => $package['filename'], 'bytes' => $package['bytes'], 'sha256' => $package['sha256']];
    foreach ($package['payloads'] as $p) if ($p['module'] === $module) return $p;
    throw new RuntimeException('Windows package verification unavailable.');
}

function mp_wp_relative(array $p, array $artifact): string
{
    return $p['source_commit'] . '/' . $p['layout'] . '/' . $p['variant'] . '/' . $artifact['filename'];
}

/** Preflight every required module before advertising a candidate. */
function mp_wp_verify_files(string $appRoot, array $p): void
{
    foreach (array_merge([mp_wp_artifact($p, 'core')], $p['payloads']) as $a) {
        $h = mp_wp_open($appRoot . '/installers/packages', mp_wp_relative($p, $a), $a); fclose($h);
    }
}

function mp_wp_url(string $base, string $endpoint, array $p, string $module): string
{
    mp_wp_require(id_is_https_url($base));
    return rtrim($base, '/') . $endpoint . '?catalog=' . $p['catalog_sha256'] . '&layout=' . $p['layout']
        . '&variant=' . $p['variant'] . '&module=' . $module;
}

function mp_wp_wire(array $p, string $base, string $endpoint): array
{
    $payloads = [];
    foreach ($p['payloads'] as $a) $payloads[] = $a + ['url' => mp_wp_url($base, $endpoint, $p, $a['module'])];
    return ['schema' => MP_WP_SCHEMA, 'catalog_sha256' => $p['catalog_sha256'], 'source_commit' => $p['source_commit'],
        'layout' => $p['layout'], 'variant' => $p['variant'], 'versions' => $p['versions'], 'features' => $p['features'],
        'bytes' => $p['bytes'], 'payloads' => $payloads];
}

/** Request fields can select only the already-authorized exact package; they cannot provide a path. */
function mp_wp_request_matches(array $query, array $p): bool
{
    return id_keys_exact($query, ['catalog', 'layout', 'variant', 'module'])
        && ($query['catalog'] ?? null) === $p['catalog_sha256'] && ($query['layout'] ?? null) === $p['layout']
        && ($query['variant'] ?? null) === $p['variant'] && is_string($query['module'] ?? null)
        && in_array($query['module'], array_merge(['core'], array_column($p['payloads'], 'module')), true);
}

/** Read-only drift reporting shares the serving validators; it never blesses observed bytes. */
function mp_wp_drift_findings(string $appRoot, array $raw, array $updates): array
{
    try {
        $catalog = mp_wp_load($appRoot, $raw);
        mp_wp_require($catalog !== null);
    } catch (Throwable $e) {
        return [['kind' => 'package_catalog', 'variant' => 'all', 'detail' => 'Pinned package catalog or required signing policy is unavailable.']];
    }
    $findings = [];
    if (!empty($updates['enabled']) && trim((string)($updates['target_version'] ?? '')) !== $catalog['versions']['agent']) {
        $findings[] = ['kind' => 'package_target', 'variant' => 'all', 'detail' => 'Enabled update target differs from the published package version.'];
    }
    foreach (['embedded', 'modular'] as $layout) foreach (['lite', 'full'] as $variant) {
        try { mp_wp_verify_files($appRoot, mp_wp_package($catalog, $layout, $variant)); }
        catch (Throwable $e) {
            $findings[] = ['kind' => 'package_media', 'variant' => $layout . '/' . $variant,
                'detail' => 'Required package media is missing or differs from its pinned size or digest.'];
        }
    }
    return $findings;
}
