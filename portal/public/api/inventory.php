<?php
/**
 * POST /api/inventory.php   (Authorization: Bearer <token>)
 * Agent uploads a full hardware/software inventory snapshot as JSON.
 * Normalized into a closed bounded contract (one current row per agent); rendered on the detail page.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../../lib/capabilities.php';
require_once __DIR__ . '/../../lib/inventory.php'; // bounded cross-platform inventory contract
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);

$agent = require_agent();
// The tenant derives from the AUTHENTICATED device — never from anything in the request body.
// Placed before any early return so every scoped read below this line is in scope.
$inventoryTenantId = tenant_of_agent($agent);
tenant_bind($inventoryTenantId);
$raw = file_get_contents('php://input', false, null, 0, MP_INVENTORY_MAX_ENCODED_BYTES + 1);
if (!is_string($raw)) json_err('Invalid JSON');
if (strlen($raw) > MP_INVENTORY_MAX_ENCODED_BYTES) json_err('Payload too large', 413);

try {
    $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new InvalidArgumentException('inventory root is not an object');
    $normalized = mp_inventory_normalize(
        $data,
        mp_agent_platform($agent),
        mp_agent_supports_capability($agent, 'linux_host_health'),
        mp_agent_supports_capability($agent, 'macos_host_health'),
        mp_agent_supports_capability($agent, 'native_telemetry_' . mp_agent_platform($agent))
    );
    // Store re-reads and re-authorizes the locked current agent row. The authenticated snapshot above
    // cannot race a later heartbeat capability clear/platform change into durable Linux health.
    mp_inventory_store(db(), $agent, $inventoryTenantId, $normalized);
} catch (JsonException|InvalidArgumentException|LengthException $e) {
    json_err('Invalid inventory', 400);
} catch (TenantLifecycleInvalid $e) {
    audit(null, (int)$agent['id'], 'agent_tenant_deny', 'endpoint=inventory reason=state_changed');
    json_err('Not accepted', 403);
} catch (Throwable $e) {
    json_err('Inventory unavailable', 503);
}

json_out(['ok' => true]);
