<?php
/**
 * Closed Gateway → Milepost customer protection bridge: resolve | read | start one retained intent
 * by its ORIGINAL allocation key, replacement-read its one legacy original-unit relationship, or
 * replacement-prepare-read | replacement-read-v2 one replacement step of the unit whose ROOT key it
 * is, under one dedicated HMAC key. No browser, customer login, agent, staff session or arbitrary
 * action. Never returns a ticket, private link, supplier ID or key. Every read stays available while
 * new admission is off; start does not.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/bootstrap.php';
require_once __DIR__ . '/../../../lib/tenancy.php';
require_once __DIR__ . '/../../../lib/bitdefender_deploy_store.php';
require_once __DIR__ . '/../../../lib/customer_benefit_protection.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
try {
    enforce_https();
    // The bridge key authenticates resolve/read of already recorded requests whether or not new
    // admission is on; only 'start' needs admission. No key, or no tables: unavailable.
    $config = mp_cbp_config();
    if ($config['bridge_key'] === null || !mp_cbp_storage_ready(db())) throw new MpCbpRefused('protection_unavailable', 503);
    $body = file_get_contents('php://input', false, null, 0, 4097);
    if (!is_string($body)) throw new MpCbpRefused('invalid_request', 400);
    $request = mp_cbp_bridge_auth(db(), $config, $body, $_SERVER, time());
    // The bridge serves exactly the 8west provider tenant; nothing in the body selects a tenant.
    $tenant = db()->prepare("SELECT id FROM tenants WHERE slug = '8west' AND status = 'active'");
    $tenant->execute();
    $tenantId = (int)$tenant->fetchColumn();
    if ($tenantId < 1) throw new MpCbpRefused('protection_unavailable', 503);
    $result = tenant_scope($tenantId, static fn(): array => mp_cbp_bridge_dispatch(db(), $request, time(), $config['admission']));
    echo json_encode(['contract' => MP_CBP_CONTEXT, 'ok' => true, 'result' => $result], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (MpCbpRefused $e) {
    http_response_code($e->status);
    echo json_encode(['contract' => MP_CBP_CONTEXT, 'ok' => false, 'reason' => $e->reason], JSON_THROW_ON_ERROR);
} catch (Throwable) {
    http_response_code(503);
    echo '{"contract":"milepost-customer-protection-v1","ok":false,"reason":"service_unavailable"}';
}
