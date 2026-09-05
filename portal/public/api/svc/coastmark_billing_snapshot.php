<?php
/** Dedicated read-only current device-count evidence for Coastmark; disabled until configured. */
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/bootstrap.php';
require_once __DIR__ . '/../../../lib/tenancy.php';
require_once __DIR__ . '/../../../lib/coastmark_billing_export.php';
enforce_https();
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('method_not_allowed', 405);
$configured = cfg('coastmark_billing_export', null);
$safe = mp_coastmark_billing_config($configured);
if ($safe === null) json_err('unavailable', 503);
try {
    $stream = fopen('php://input', 'rb');
    $body = mp_coastmark_billing_read_body($stream);
    if (is_resource($stream)) fclose($stream);
} catch (CoastmarkBillingInvalid $e) {
    if (isset($stream) && is_resource($stream)) fclose($stream);
    json_err('invalid_request', 400);
}
try {
    if (!mp_coastmark_billing_authenticate(db(), $_SERVER, $body, time(), $configured)) {
        json_err('unauthorized', 401);
    }
    if (tenant_mode() !== 'pool') json_err('unavailable', 503);
    $request = mp_coastmark_billing_request($body);
    $snapshot = mp_coastmark_billing_fetch(db(), $safe['tenant_id'], $request['customer_id']);
    $response = mp_coastmark_billing_response($snapshot, $safe['suite_tenant_id']);
    tenant_scope($safe['tenant_id'], static function () use ($response): void {
        audit(null, null, 'coastmark_billing_snapshot',
            'customer=' . $response['customer_id'] . ' devices=' . $response['device_count']
            . ' observed_at=' . $response['observed_at']);
    });
} catch (CoastmarkBillingInvalid $e) {
    json_err('invalid_request', 400);
} catch (CoastmarkBillingNotFound $e) {
    json_err('not_found', 404);
} catch (Throwable $e) {
    json_err('unavailable', 503);
}
json_out($response);
