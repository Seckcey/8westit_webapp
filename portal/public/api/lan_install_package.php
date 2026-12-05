<?php
/** Serve the verified core package pinned to the authenticated sending computer's running job. */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/tenancy.php';
require_once __DIR__ . '/../../lib/lan_install.php';
// A Bearer API must answer a cleartext request without redirecting the credential.
if (cfg('force_https') && (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off')
    && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') json_out(['ok'=>false], 403);
enforce_https();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') json_err('Method not allowed', 405);
$agent = require_agent();
tenant_bind(tenant_of_agent($agent));
$jobId = li_positive_id($_GET['job'] ?? null);
if ($jobId === null) json_out(['ok'=>false], 400);

$cfg = cfg('installer_delivery', []);
$delivery = is_array($cfg) ? $cfg : [];
try {
    $result = li_package_authorize(db(), (int)$agent['id'], $jobId, li_package_pin(APP_ROOT, $delivery));
} catch (Throwable) { json_out(['ok'=>false], 503); }
if ($result['http'] !== 200) json_out(['ok'=>false], $result['http']);

$handle = null;
try {
    $pin = $result['pin'];
    $catalog = mp_wp2_load(APP_ROOT, $delivery);
    if (($catalog['catalog_sha256'] ?? null) !== $pin['catalog_sha256']
        || ($catalog['versions']['agent'] ?? null) !== $pin['version']) json_out(['ok'=>false], 410);
    $core = mp_wp2_open_core(APP_ROOT, $catalog);
    $handle = $core['handle'];
    $stat = fstat($handle);
    if (($stat['size'] ?? null) !== $pin['bytes'] || $core['sha256'] !== $pin['sha256']) {
        fclose($handle);
        json_out(['ok'=>false], 410);
    }
} catch (Throwable) {
    if (is_resource($handle)) fclose($handle);
    json_out(['ok'=>false], 410);
}
try {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    set_time_limit(0);
    ignore_user_abort(false);
    ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0 && ob_end_clean()) {}
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . $pin['bytes']);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $remaining = $pin['bytes'];
    while ($remaining > 0 && !connection_aborted()) {
        $chunk = fread($handle, min($remaining, 65536));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        flush();
        $remaining -= strlen($chunk);
    }
} finally { fclose($handle); }
