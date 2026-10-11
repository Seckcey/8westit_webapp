<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/suite_managed_provider.php';
require_once __DIR__ . '/../lib/tenant_branding.php';
enforce_https();
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { http_response_code(405); header('Allow: GET'); exit; }
try {
    // No browser provider/tenant/revision selector. Auth is rechecked for each media read.
    if ($_GET !== [] || current_user() === null || mp_brand_current_provider(db()) === null) throw new RuntimeException('Default logo.');
    $logo = mp_brand_read(db(), tenant_require())['logo'];
    if ($logo === null) throw new RuntimeException('Default logo.');
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Content-Type: ' . $logo['mime']);
    header('Content-Length: ' . $logo['bytes']);
    echo base64_decode($logo['data_base64'], true);
} catch (Throwable $error) {
    header('Location: ' . MP_BRAND_DEFAULT, true, 302);
}
