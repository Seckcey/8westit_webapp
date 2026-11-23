<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/auth.php';
require_once __DIR__.'/../lib/westy_help_health.php';

enforce_https();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
$user = require_admin();
if (($_SERVER['REQUEST_METHOD'] ?? '')!=='POST') { header('Allow: POST'); http_response_code(405); exit; }
csrf_check();
$kind = $_POST['kind'] ?? null;
$key = $_POST['key'] ?? null;
$state = $_POST['state'] ?? null;
if (!is_string($kind) || !isset(MP_HELP_HEALTH_KINDS[$kind]) || !is_string($key)
    || !preg_match('/\A[a-zA-Z0-9:-]{1,191}\z/D', $key) || !in_array($state, ['marked','dismissed'], true)) {
    http_response_code(400); exit('Invalid Help health action.');
}
try {
    [$days,$page] = mp_help_health_controls($_POST);
    $pdo = db();
    $tenantId = tenant_require();
    $guides = $kind === 'unhelpful_guide' ? mp_help_set($user) : [];
    $source = mp_help_health_row_source($kind, $key, $guides);
    $view = mp_help_health_view($pdo, $user, $tenantId, $days, $page, source: $source);
    $fresh = require_admin();
    if ((int)$fresh['id']!==(int)$user['id'] || tenant_require()!==$tenantId) {
        http_response_code(403); exit('Your access changed.');
    }
    if ($view['remote_available'] === false) {
        http_response_code(503); exit('Customer portal data is unavailable right now, try again');
    }
    $row = $view['rows'][$kind.'/'.$key] ?? null;
    if ($row === null) { http_response_code(404); exit('This item is no longer in the list.'); }
    if (!mp_help_health_save($pdo, $tenantId, (int)$fresh['id'], $row, $state)) {
        http_response_code(403); exit('Only administrators can change Help health.');
    }
    header('Location: '.mp_help_health_link($days, $page, $source === 'local'), true, 303);
} catch (InvalidArgumentException $error) { http_response_code(400); echo $error->getMessage(); }
catch (PDOException|TenantLifecycleInvalid) { http_response_code(503); echo 'The change could not be saved.'; }
