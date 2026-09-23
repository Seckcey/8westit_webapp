<?php
declare(strict_types=1);
require_once __DIR__ . '/tenancy.php';

function mp_feature_config_scope(array $feature): mixed
{
    return array_key_exists('scope', $feature) ? ($feature['scope'] ?? false) : null;
}

/** Absent scope retains existing global behavior. A present malformed scope admits nobody. */
function mp_feature_scope_matches(mixed $scope, array $tenant, ?string $customer): bool
{
    if ($scope === null) return true;
    if (!is_array($scope) || ($tenant['status'] ?? '') !== 'active') return false;
    $customers = $scope['customer_ids'] ?? [];
    if (!is_array($customers) || !array_is_list($customers)) return false;
    foreach ($customers as $id) {
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D', $id)) return false;
    }
    $tenants = $scope['tenant_ids'] ?? [];
    if (!is_array($tenants) || !array_is_list($tenants)) return false;
    foreach ($tenants as $id) if (!is_int($id) || $id < 1) return false;
    if ($customer !== null && in_array((int)($tenant['id'] ?? 0), $tenants, true) && in_array($customer, $customers, true)) return true;
    $cutoff = $scope['new_tenants_after'] ?? null;
    return is_string($cutoff) && preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/D', $cutoff)
        && !in_array($tenant['slug'] ?? '', ['8west','internal'], true)
        && is_string($tenant['created_at'] ?? null) && $tenant['created_at'] >= $cutoff;
}

/** Null means the whole tenant; [] means none. Never resolves clients across tenant boundaries. */
function mp_feature_scoped_clients(PDO $pdo, mixed $scope, int $tenantId): ?array
{
    if ($scope === null) return null;
    $q=$pdo->prepare('SELECT id,slug,status,created_at FROM tenants WHERE id=?'); $q->execute([$tenantId]);
    $tenant=$q->fetch(PDO::FETCH_ASSOC);
    if (!$tenant) return [];
    if (mp_feature_scope_matches($scope,$tenant,null)) return null;
    $q=tenant_query($pdo,'SELECT id,suite_customer_id FROM clients WHERE tenant_id=?',[$tenantId],$tenantId);
    $ids=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $client) {
        if(mp_feature_scope_matches($scope,$tenant,$client['suite_customer_id'])) $ids[]=(int)$client['id'];
    }
    return $ids;
}
