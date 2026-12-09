<?php
/** Authenticated release authority for native agents; independent from Windows MSI updates. */
declare(strict_types=1);
require_once __DIR__ . '/native_contract.php';
require_once __DIR__ . '/private_runtime_identity.php';

function mp_native_release_manifest(array $release, string $platform, string $arch, int $now): array
{
    if (!in_array($platform, ['linux', 'macos'], true) || !in_array($arch, ['amd64', 'arm64'], true)) throw new InvalidArgumentException('Unsupported release target.');
    foreach (['version' => '/^[0-9]+\.[0-9]+\.[0-9]+$/D', 'sha256' => '/^[a-f0-9]{64}$/D', 'source_commit' => '/^[a-f0-9]{40}$/D'] as $key => $pattern) {
        if (!is_string($release[$key] ?? null) || preg_match($pattern, $release[$key]) !== 1) throw new InvalidArgumentException('Release metadata is invalid.');
    }
    $size = mp_native_int($release['size_bytes'] ?? null, 1024, 104857600);
    $manifest = ['schema' => 'milepost.native_release.v1', 'platform' => $platform, 'architecture' => $arch, 'version' => $release['version']];
    if ($platform === 'linux') {
        $package = $release['package_version'] ?? null;
        if (!is_string($package) || preg_match('/^' . preg_quote($release['version'], '/') . '-[1-9][0-9]*$/D', $package) !== 1) throw new InvalidArgumentException('Package metadata is invalid.');
        $manifest['package_version'] = $package;
    }
    return $manifest + [
        'sha256' => $release['sha256'], 'size_bytes' => $size, 'source_commit' => $release['source_commit'],
        'issued_at' => $now, 'expires_at' => $now + 1800,
        'artifact_path' => '/api/native_update.php?artifact=1&arch=' . $arch . '&version=' . $release['version'],
    ];
}

/** Paths are server configuration only; no endpoint-supplied path can reach the filesystem. */
function mp_native_release_open(array $release, string $installerRoot): mixed
{
    $root = realpath($installerRoot);
    $path = $release['artifact_file'] ?? null;
    if ($root === false || !is_string($path) || is_link($path) || !is_file($path)) throw new RuntimeException('Release artifact unavailable.');
    $real = realpath($path);
    if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) throw new RuntimeException('Release artifact outside approved storage.');
    $handle = fopen($real, 'rb');
    if (!is_resource($handle)) throw new RuntimeException('Release artifact unavailable.');
    try {
        $stat = fstat($handle);
        if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000 || (int)$stat['size'] !== $release['size_bytes']) throw new RuntimeException('Release artifact size mismatch.');
        $hash = hash_init('sha256'); hash_update_stream($hash, $handle);
        if (!hash_equals($release['sha256'], hash_final($hash))) throw new RuntimeException('Release artifact digest mismatch.');
        rewind($handle);
        return $handle;
    } catch (Throwable $e) { fclose($handle); throw $e; }
}

/**
 * Read the Ed25519 authority through one verified descriptor.
 *
 * On Unix the key must be exactly 0600 and owned by an approved PHP identity. Runtime signing accepts
 * the current service identity. As root, the expected owner is only the Milepost pair selected by the
 * protected /etc/8west/php/runtime-identities.json record (legacy www-data 33/33 or the isolated
 * eightwest-milepost pair), never mere account presence: root staging requires exactly that owner, root
 * non-staging signing accepts root or that owner, and an absent, malformed or mixed record refuses every
 * owner. This proves the staged path remains readable by production PHP without accepting an arbitrary
 * local user's private file.
 */
function mp_native_release_key_bytes(string $path, string $portalRoot, bool $rootStaging = false): string
{
    $portal = realpath($portalRoot);
    $real = realpath($path);
    if ($portal === false || $real === false || $real !== $path || is_link($path)
        || str_starts_with($real, $portal . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Release authority storage refused.');
    }
    $before = @lstat($path);
    $handle = @fopen($path, 'rb');
    if (!is_array($before) || !is_resource($handle)) throw new RuntimeException('Release authority unavailable.');
    try {
        $stat = fstat($handle);
        if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000 || (int)$stat['nlink'] !== 1
            || (int)$stat['size'] < 1 || (int)$stat['size'] > 256
            || (int)$before['dev'] !== (int)$stat['dev'] || (int)$before['ino'] !== (int)$stat['ino']) {
            throw new RuntimeException('Release authority metadata refused.');
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            $euid = function_exists('posix_geteuid') ? posix_geteuid() : null;
            $egid = function_exists('posix_getegid') ? posix_getegid() : null;
            if (!is_int($euid) || !is_int($egid)) {
                $process = @stat('/proc/self');
                if (is_array($process) && isset($process['uid'], $process['gid'])) { $euid=(int)$process['uid']; $egid=(int)$process['gid']; }
            }
            $allowed = is_int($euid) && is_int($egid) ? [[$euid, $egid]] : [];
            if ($euid === 0) {
                $runtime = private_runtime_identity_selection()['apps']['milepost'] ?? null;
                if (is_array($runtime)) {
                    $runtimeOwner = [$runtime['uid'], $runtime['gid']];
                    $allowed = $rootStaging ? [$runtimeOwner] : array_merge($allowed, [$runtimeOwner]);
                } else {
                    $allowed = [];
                }
            }
            if (($stat['mode'] & 0777) !== 0600 || !in_array([(int)$stat['uid'], (int)$stat['gid']], $allowed, true)) {
                throw new RuntimeException('Release authority ownership or mode refused.');
            }
        }
        $bytes = stream_get_contents($handle, 257);
        if (!is_string($bytes) || strlen($bytes) !== (int)$stat['size'] || strlen($bytes) > 256) {
            throw new RuntimeException('Release authority read refused.');
        }
        return $bytes;
    } finally { fclose($handle); }
}

function mp_native_release_sign(array $manifest, array $config, string $portalRoot): array
{
    return MpNativeAuthority::release($manifest, $config, $portalRoot);
}

final class MpNativeAuthority
{
    public const TERMINAL_CONTEXT = 'milepost-linux-terminal-grant-v3|';
    public const TERMINAL_PAYLOAD = '/^v2(?:\.[1-9][0-9]{0,17}){3}\.system\.admin\.[A-Za-z0-9_-]{21}[AQgw]\.[1-9][0-9]{0,17}$/D';

    public static function release(array $manifest, array $config, string $portalRoot): array
    {
        $bytes = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return ['ok' => true, 'manifest_b64' => base64_encode($bytes),
            'signature_b64' => base64_encode(self::sign($bytes, $config, $portalRoot))];
    }

    /** Only the typed terminal record can enter this domain. Release signing always starts from JSON. */
    public static function linuxTerminal(string $payload, array $config, string $portalRoot): string
    {
        if (preg_match(self::TERMINAL_PAYLOAD, $payload) !== 1) {
            throw new InvalidArgumentException('Invalid Linux terminal grant.');
        }
        return bin2hex(self::sign(self::TERMINAL_CONTEXT . $payload, $config, $portalRoot));
    }

    private static function sign(string $bytes, array $config, string $portalRoot): string
    {
        if (!function_exists('sodium_crypto_sign_detached')) throw new RuntimeException('Release signing unavailable.');
        $path = $config['update_signing_key_file'] ?? null;
        if (!is_string($path) || $path === '' || str_contains($path, "\0")) throw new RuntimeException('Release authority unavailable.');
        $encodedSecret = trim(mp_native_release_key_bytes($path, $portalRoot));
        $secret = base64_decode($encodedSecret, true);
        $encodedPublic = is_string($config['update_public_key'] ?? null) ? trim($config['update_public_key']) : '';
        $public = base64_decode($encodedPublic, true);
        try {
            if (!is_string($secret) || !hash_equals(base64_encode($secret), $encodedSecret)
                || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES || !is_string($public)
                || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || base64_encode($public) !== $encodedPublic
                || !hash_equals($public, sodium_crypto_sign_publickey_from_secretkey($secret))) {
                throw new RuntimeException('Release authority does not match the installed trust key.');
            }
            $signature = sodium_crypto_sign_detached($bytes, $secret);
            if (!sodium_crypto_sign_verify_detached($signature, $bytes, $public)) throw new RuntimeException('Release signing unavailable.');
            return $signature;
        } finally {
            sodium_memzero($encodedSecret);
            if (is_string($secret)) sodium_memzero($secret);
        }
    }
}
