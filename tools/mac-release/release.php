<?php
/** Closed manifest and production-config transition helper for macOS agent 0.6.0 (+ optional Westy Companion). */
declare(strict_types=1);

function fail_release(string $message): never
{
    fwrite(STDERR, "mac-release: {$message}\n");
    exit(1);
}

function exact_keys(array $value, array $expected, string $label): void
{
    $actual = array_keys($value);
    sort($actual);
    sort($expected);
    if ($actual !== $expected) fail_release("{$label} has an unexpected field set");
}

function regular_file(string $path, string $label): void
{
    if (is_link($path) || !is_file($path)) fail_release("{$label} is missing or is not a regular file");
}

function read_json(string $path, string $label): array
{
    regular_file($path, $label);
    $bytes = @file_get_contents($path);
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) > 65536) {
        fail_release("{$label} is empty, unreadable, or too large");
    }
    try {
        $decoded = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fail_release("{$label} is not valid JSON");
    }
    if (!is_array($decoded)) fail_release("{$label} must be a JSON object");
    return $decoded;
}

function load_manifest(string $bundleDir, string $expectedCommit): array
{
    if (preg_match('/^[0-9a-f]{40}$/D', $expectedCommit) !== 1) {
        fail_release('expected source commit must be one lowercase 40-hex SHA');
    }
    $manifest = read_json($bundleDir . '/mac-agent-release.json', 'release manifest');
    exact_keys($manifest, ['kind', 'schemaVersion', 'sourceCommit', 'agentVersion', 'artifacts'], 'release manifest');
    if (($manifest['kind'] ?? null) !== 'milepost-mac-agent-release'
        || ($manifest['schemaVersion'] ?? null) !== '1.0.0') {
        fail_release('release manifest kind or schema version is unsupported');
    }
    if (($manifest['sourceCommit'] ?? null) !== $expectedCommit) {
        fail_release('release manifest source commit does not match the combined release');
    }
    if (($manifest['agentVersion'] ?? null) !== '0.6.0') {
        fail_release('release manifest agent version must be 0.6.0');
    }
    if (!is_array($manifest['artifacts'] ?? null) || count($manifest['artifacts']) !== 2) {
        fail_release('release manifest must contain exactly two artifacts');
    }

    $cpuByArch = ['amd64' => 'x86_64', 'arm64' => 'arm64'];
    $byArch = [];
    foreach ($manifest['artifacts'] as $index => $artifact) {
        if (!is_array($artifact)) fail_release("artifact {$index} must be an object");
        exact_keys($artifact, ['architecture', 'file', 'format', 'cpu', 'sha256', 'bytes'], "artifact {$index}");
        $arch = $artifact['architecture'] ?? null;
        if (!is_string($arch) || !array_key_exists($arch, $cpuByArch) || isset($byArch[$arch])) {
            fail_release('release manifest architectures must be exactly amd64 and arm64');
        }
        if (($artifact['file'] ?? null) !== "milepost-agent-{$arch}"
            || ($artifact['format'] ?? null) !== 'mach-o-64'
            || ($artifact['cpu'] ?? null) !== $cpuByArch[$arch]) {
            fail_release("artifact {$arch} has inconsistent binary metadata");
        }
        if (!is_string($artifact['sha256'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/D', $artifact['sha256']) !== 1) {
            fail_release("artifact {$arch} has an invalid SHA-256");
        }
        if (!is_int($artifact['bytes'] ?? null) || $artifact['bytes'] < 1 || $artifact['bytes'] > 104857600) {
            fail_release("artifact {$arch} has an invalid byte size");
        }
        $byArch[$arch] = $artifact;
    }
    ksort($byArch);
    $manifest['artifacts'] = array_values($byArch);
    return $manifest;
}

/**
 * Optional Westy Companion manifest beside the agent manifest. Absent means an agent-only release that
 * leaves the configured companion pin untouched. Present, it must be the exact reviewed 0.1.0 release
 * built from the same combined source commit; validate-bundle.sh separately proves the zip bytes.
 */
function load_companion(string $dir, string $expectedCommit): ?array
{
    $path = $dir . '/westy-companion-release.json';
    if (!file_exists($path) && !is_link($path)) return null;
    $companion = read_json($path, 'companion manifest');
    exact_keys($companion, ['kind', 'schemaVersion', 'sourceCommit', 'companionVersion', 'bundleIdentifier',
        'teamIdentifier', 'file', 'sha256', 'bytes'], 'companion manifest');
    if (($companion['kind'] ?? null) !== 'westy-companion-mac-release'
        || ($companion['schemaVersion'] ?? null) !== '1.0.0') {
        fail_release('companion manifest kind or schema version is unsupported');
    }
    if (($companion['sourceCommit'] ?? null) !== $expectedCommit) {
        fail_release('companion manifest source commit does not match the combined release');
    }
    if (($companion['companionVersion'] ?? null) !== '0.1.0'
        || ($companion['bundleIdentifier'] ?? null) !== 'com.8westit.westy-companion'
        || ($companion['file'] ?? null) !== 'westy-companion.zip') {
        fail_release('companion manifest identity must be Westy Companion 0.1.0');
    }
    if (!is_string($companion['teamIdentifier'] ?? null)
        || preg_match('/^(?:[A-Z0-9]{10}|ad-hoc)$/D', $companion['teamIdentifier']) !== 1) {
        fail_release('companion manifest has an invalid Team ID');
    }
    if (!is_string($companion['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $companion['sha256']) !== 1) {
        fail_release('companion manifest has an invalid SHA-256');
    }
    if (!is_int($companion['bytes'] ?? null) || $companion['bytes'] < 1 || $companion['bytes'] > 209715200) {
        fail_release('companion manifest has an invalid byte size');
    }
    return $companion;
}

function load_config(string $path, string $label): array
{
    regular_file($path, $label);
    $level = ob_get_level();
    ob_start();
    try {
        $value = (static function (string $configPath): mixed { return include $configPath; })($path);
        $output = (string)ob_get_contents();
    } catch (Throwable $e) {
        while (ob_get_level() > $level) @ob_end_clean();
        fail_release("{$label} could not be loaded safely");
    }
    while (ob_get_level() > $level) @ob_end_clean();
    if ($output !== '' || !is_array($value)) fail_release("{$label} must return one array without output");
    return $value;
}

function pinned_config(array $base, array $manifest, ?array $companion = null): array
{
    if (!array_key_exists('mac_agent', $base) || !is_array($base['mac_agent'])) {
        fail_release('base config mac_agent must already be an array');
    }
    if (($base['mac_agent']['enabled'] ?? null) !== true) {
        fail_release('base config mac_agent.enabled must already be literal true');
    }
    $artifacts = [];
    foreach ($manifest['artifacts'] as $artifact) $artifacts[$artifact['architecture']] = $artifact;
    $result = $base;
    $result['mac_agent']['sha256_amd64'] = $artifacts['amd64']['sha256'];
    $result['mac_agent']['sha256_arm64'] = $artifacts['arm64']['sha256'];
    if ($companion !== null) $result['mac_agent']['companion_sha256'] = $companion['sha256'];
    return $result;
}

function write_config(string $path, array $config): void
{
    if (file_exists($path) || is_link($path)) fail_release('staged config output already exists');
    $parent = dirname($path);
    if (!is_dir($parent) || is_link($parent)) fail_release('staged config parent is unsafe');
    $content = "<?php\n/** Generated private release candidate; contains production configuration. */\nreturn "
        . var_export($config, true) . ";\n";
    $written = @file_put_contents($path, $content, LOCK_EX);
    if ($written !== strlen($content)) fail_release('could not write the complete staged config');
    if (!@chmod($path, 0600)) fail_release('could not make the staged config private');
}

function assert_config_transition(array $base, array $staged, array $manifest, ?array $companion): void
{
    if ($staged !== pinned_config($base, $manifest, $companion)) {
        fail_release('staged config changes values outside the reviewed mac_agent pins');
    }
}

function usage(): never
{
    fail_release('usage: release.php inspect-manifest|render-config|check-config ...');
}

$command = $argv[1] ?? '';
if ($command === 'inspect-manifest') {
    if (count($argv) !== 4) usage();
    $manifest = load_manifest(rtrim($argv[2], '/\\'), $argv[3]);
    fwrite(STDOUT, "sourceCommit\t{$manifest['sourceCommit']}\n");
    fwrite(STDOUT, "agentVersion\t{$manifest['agentVersion']}\n");
    foreach ($manifest['artifacts'] as $artifact) {
        fwrite(STDOUT, implode("\t", [
            'artifact', $artifact['architecture'], $artifact['file'], $artifact['sha256'],
            (string)$artifact['bytes'], $artifact['format'], $artifact['cpu'],
        ]) . "\n");
    }
    $companion = load_companion(rtrim($argv[2], '/\\'), $argv[3]);
    if ($companion !== null) {
        fwrite(STDOUT, implode("\t", [
            'companion', $companion['file'], $companion['sha256'], (string)$companion['bytes'], $companion['teamIdentifier'],
        ]) . "\n");
    }
    exit(0);
}
if ($command === 'render-config') {
    if (count($argv) !== 6) usage();
    $manifest = load_manifest(rtrim($argv[2], '/\\'), $argv[3]);
    $companion = load_companion(rtrim($argv[2], '/\\'), $argv[3]);
    $base = load_config($argv[4], 'base config');
    write_config($argv[5], pinned_config($base, $manifest, $companion));
    exit(0);
}
if ($command === 'check-config') {
    if (count($argv) !== 7) usage();
    $manifest = load_manifest(rtrim($argv[2], '/\\'), $argv[3]);
    $companion = load_companion(rtrim($argv[2], '/\\'), $argv[3]);
    $base = load_config($argv[4], 'base config');
    $staged = load_config($argv[5], 'staged config');
    assert_config_transition($base, $staged, $manifest, $companion);
    $baseHash = strtolower((string)hash_file('sha256', $argv[4]));
    $stagedHash = strtolower((string)hash_file('sha256', $argv[5]));
    if ($argv[6] !== '-' && $argv[6] !== $baseHash) fail_release('base config hash changed since staging');
    fwrite(STDOUT, "baseConfigSha256\t{$baseHash}\n");
    fwrite(STDOUT, "stagedConfigSha256\t{$stagedHash}\n");
    exit(0);
}
usage();
