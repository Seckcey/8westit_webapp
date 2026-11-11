<?php
/** Read-only technician view of customer phones, tablets and Macs reported by each customer's own Intune tenant. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/mobile_devices.php';

enforce_https();
$user = require_login('mobile_devices.php');
if (!in_array((string)($user['role'] ?? ''), ['admin', 'tech'], true)) {
    http_response_code(403);
    exit('Unavailable');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Method not allowed');
}
header('Cache-Control: no-store, private');
$tenantId = tenant_require();
$slugQuery = db()->prepare("SELECT slug FROM tenants WHERE id = ? AND status = 'active'");
$slugQuery->execute([$tenantId]);
$providerSlug = (string)$slugQuery->fetchColumn();
$root = cfg('intune_management', []);
$loadClients = static fn(): array => mp_mobile_tech_clients(tenant_query(db(),
    'SELECT id, name, suite_customer_id FROM clients WHERE tenant_id = ? ORDER BY name, id LIMIT 1001',
    [$tenantId])->fetchAll() ?: [], $providerSlug, $root);
$clients = $loadClients();

$selected = null;
$inventory = null;
if (array_key_exists('client', $_GET)) {
    $requested = $_GET['client'];
    if (is_string($requested) && preg_match('/^[1-9][0-9]{0,9}$/D', $requested) === 1) {
        foreach ($clients as $c) if ($c['id'] === (int)$requested) $selected = $c;
    }
    // Only this tenant's own clients resolve; anything else is indistinguishable from missing.
    if ($selected === null) {
        http_response_code(404);
        exit('Not found');
    }
}
if ($selected !== null && $selected['binding'] !== null) {
    // Release the session lock before the Microsoft call so a slow answer never blocks another tab.
    session_write_close();
    $inventory = mp_mobile_tech_inventory($selected['binding'], dirname(APP_ROOT));
    // Show the result only if the same customer still owns the same Intune binding after the call.
    $after = null;
    foreach ($loadClients() as $c) if ($c['id'] === $selected['id']) $after = $c;
    if ($after === null || $after['suite_customer_id'] !== $selected['suite_customer_id'] || $after['binding'] !== $selected['binding']) {
        $inventory = ['state' => 'customer_changed', 'items' => []];
    }
}

layout_header('Phones & tablets', $user, false);
echo '<link rel="stylesheet" href="assets/css/phones.css?v=' . e(MP_ASSET_VER) . '-ph1">';
mp_phones_tablets_head('intune', ($user['role'] ?? '') === 'admin');
mp_mobile_tech_render($clients, $selected, $inventory);
layout_footer();
