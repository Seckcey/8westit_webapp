<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/westy_help_health.php';

enforce_https();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
$user = require_admin();
if (($_SERVER['REQUEST_METHOD'] ?? '')!=='GET') { header('Allow: GET'); http_response_code(405); exit; }
try {
    $tenantId = tenant_require();
    $csv = mp_help_health_csv(db(), $user, $tenantId);
    $fresh = require_admin();
    if ((int)$fresh['id']!==(int)$user['id'] || tenant_require()!==$tenantId) {
        http_response_code(403); exit('Your access changed.');
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="westy-help-health.csv"');
    echo $csv;
} catch (PDOException) { http_response_code(503); echo 'The marked rows could not be downloaded.'; }
