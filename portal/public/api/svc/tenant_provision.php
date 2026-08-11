<?php
/**
 * POST /api/svc/tenant_provision.php
 * Dedicated, default-off 8 West ID -> Milepost MSP tenant provisioning channel.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../../lib/tenant_provisioning.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('method_not_allowed', 405);

try {
    $input = fopen('php://input', 'rb');
    $rawBody = mp_tenant_provision_read_body($input);
    if (is_resource($input)) fclose($input);
} catch (TenantProvisionInvalid $e) {
    if (isset($input) && is_resource($input)) fclose($input);
    json_err('invalid_request', 400);
}
$configured = cfg('tenant_provisioning', null);
$safeConfig = mp_tenant_provisioning_config($configured);
if ($safeConfig === null) json_err('unavailable', 503);

try {
    if (!mp_tenant_provision_authenticate(db(), $_SERVER, $rawBody, time(), $configured)) {
        json_err('unauthorized', 401);
    }
    if (tenant_mode() !== 'pool') json_err('unavailable', 503);

    $request = mp_tenant_provision_request($rawBody);
    $result = mp_tenant_provision(
        db(),
        $request['correlation_id'],
        $request['slug'],
        $request['name'],
        static function (int $tenantId, PDO $transactionPdo, string $correlation, string $slug, string $name): void {
            // audit() uses the same shared PDO returned by db(); tenant_scope stamps the new tenant.
            // The callback runs before mp_tenant_create_atomic() commits, so the registry row, durable
            // receipt, and permanent tenant_create rollback barrier are all one transaction.
            tenant_scope($tenantId, static function () use ($correlation, $slug): void {
                audit(null, null, 'tenant_create', 'source=provisioning correlation=' . $correlation . ' slug=' . $slug);
            });
        }
    );
} catch (TenantProvisionInvalid $e) {
    json_err('invalid_request', 400);
} catch (TenantProvisionConflict $e) {
    json_err('provision_conflict', 409);
} catch (Throwable $e) {
    json_err('unavailable', 503);
}

json_out([
    'ok' => true,
    'outcome' => $result['outcome'],
    'correlation_id' => $request['correlation_id'],
    'tenant' => [
        'slug' => $result['slug'],
        'name' => $result['name'],
        'status' => $result['status'],
    ],
], $result['outcome'] === 'created' ? 201 : 200);
