<?php
/**
 * Read-only link health: for each client of one provider, whether Milepost has done its part of
 * linking it end to end. That means the suite registry entry, the 8 West ID identity binding and
 * the delivery of both. It writes nothing and prints no email address, note or payload.
 * Safeharbor's half (its portal and sync bindings) is reported by Safeharbor's own check.
 */
declare(strict_types=1);
require_once __DIR__ . '/managed_customer.php';

/** @return list<array<string,mixed>> */
function mp_suite_link_health(PDO $pdo, int $tenantId): array
{
    $delivery = static function (PDO $pdo, string $table, int $tenantId, string $customerId, int $version): array {
        $q = match ($table) {
            'managed_customer_outbox' => tenant_prepare($pdo, 'SELECT status, delivered_at, dead_lettered_at
                FROM managed_customer_outbox WHERE tenant_id = ? AND suite_customer_id = ? AND source_version = ?', $tenantId),
            'managed_customer_identity_outbox' => tenant_prepare($pdo, 'SELECT status, delivered_at, dead_lettered_at
                FROM managed_customer_identity_outbox WHERE tenant_id = ? AND suite_customer_id = ? AND source_version = ?', $tenantId),
        };
        $q->execute([$tenantId, $customerId, $version]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return ['delivery' => 'missing', 'status' => null];
        return ['delivery' => $row['dead_lettered_at'] !== null ? 'dead_lettered'
            : ($row['delivered_at'] !== null ? 'delivered' : 'pending'), 'status' => (string)$row['status']];
    };
    $binding = tenant_prepare($pdo, 'SELECT identity_tenant_slug FROM managed_customer_identity_bindings
        WHERE tenant_id = ? AND suite_customer_id = ?', $tenantId);
    $clients = tenant_prepare($pdo, 'SELECT id, name, notes, suite_customer_id, suite_customer_version FROM clients
        WHERE tenant_id = ? ORDER BY id', $tenantId);
    $clients->execute([$tenantId]);
    $rows = [];
    foreach ($clients->fetchAll(PDO::FETCH_ASSOC) as $client) {
        $customerId = is_string($client['suite_customer_id'] ?? null) ? $client['suite_customer_id'] : null;
        $row = ['client_id' => (int)$client['id'], 'name' => (string)$client['name'], 'customer_id' => $customerId];
        if ($client['name'] === MP_HOUSE_RECLAIM_CLIENT_NAME && (string)($client['notes'] ?? '') === MP_HOUSE_RECLAIM_CLIENT_NOTE) {
            $rows[] = $row + ['state' => 'excluded_reclaim'];
            continue;
        }
        if ($customerId === null || !mp_managed_customer_uuidv4_valid($customerId)) {
            $rows[] = $row + ['state' => 'not_registered'];
            continue;
        }
        $version = (int)$client['suite_customer_version'];
        $directory = $delivery($pdo, 'managed_customer_outbox', $tenantId, $customerId, $version);
        $binding->execute([$tenantId, $customerId]);
        $slug = $binding->fetchColumn();
        $identity = is_string($slug)
            ? $delivery($pdo, 'managed_customer_identity_outbox', $tenantId, $customerId, $version)
            : ['delivery' => 'missing', 'status' => null];
        $linked = $directory['delivery'] === 'delivered' && is_string($slug) && $identity['delivery'] === 'delivered';
        $rows[] = $row + [
            'state' => $linked ? 'linked' : 'incomplete',
            'source_version' => $version,
            'customer_status' => $directory['status'],
            'directory_delivery' => $directory['delivery'],
            'identity_tenant_slug' => is_string($slug) ? $slug : null,
            'identity_delivery' => $identity['delivery'],
        ];
    }
    return $rows;
}
