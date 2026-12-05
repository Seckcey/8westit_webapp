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
try { $jobId = li_review_id($_GET['job'] ?? null); }
catch (InvalidArgumentException) { json_out(['ok'=>false], 400); }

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
    if ($catalog === null || $catalog['catalog_sha256'] !== $pin['catalog_sha256']
        || $catalog['versions']['agent'] !== $pin['version']) json_out(['ok'=>false], 410);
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
header('Content-Type: application/octet-stream');
header('Content-Length: ' . $pin['bytes']);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try { fpassthru($handle); } finally { fclose($handle); }
