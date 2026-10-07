<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/native_management.php';
require_once __DIR__ . '/../../lib/native_update.php';
enforce_https();
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') json_err('GET required', 405);
$agent = require_agent();
tenant_bind(tenant_of_agent($agent));
$config = mp_native_config();
$platform = mp_agent_platform($agent);
if (!mp_native_scope_allowed($agent, $config) || !mp_agent_supports_capability($agent, 'native_jobs_' . $platform)) json_err('Native release unavailable', 403);
$arch = (string)($_GET['arch'] ?? '');
if (!in_array($arch, ['amd64', 'arm64'], true)) json_err('Unsupported architecture', 400);
$release = $config['releases'][$platform][$arch] ?? null;
if (!is_array($release)) json_err('No native release published', 503);
try {
    $manifest = mp_native_release_manifest($release, $platform, $arch, time());
    if (!native_update_download_allowed(db(), $agent, $manifest)) json_err('Native update is paused or unavailable', 403);
    $handle = mp_native_release_open($release, dirname(__DIR__, 2) . '/installers');
    if (!native_update_download_allowed(db(), $agent, $manifest)) { fclose($handle); json_err('Native update is paused or unavailable', 403); }
    if (($_GET['artifact'] ?? '') === '1') {
        if (($_GET['version'] ?? '') !== $manifest['version']) { fclose($handle); json_err('Release changed; fetch a new manifest', 409); }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . $manifest['size_bytes']);
        header('X-Content-Type-Options: nosniff');
        fpassthru($handle); fclose($handle); exit;
    }
    fclose($handle);
    json_out(mp_native_release_sign($manifest, $config, dirname(__DIR__, 2)));
} catch (Throwable $e) { json_err('Native release verification unavailable', 503); }
