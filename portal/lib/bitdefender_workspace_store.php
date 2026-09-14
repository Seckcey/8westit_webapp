<?php
declare(strict_types=1);
require_once __DIR__ . '/bitdefender_workspace.php';
require_once __DIR__ . '/bitdefender_deploy_store.php';

/** Bounded device projection; never expose registry, credentials, or job payloads. */
function mp_bd_workspace_agents(PDO $pdo, int $clientId = 0): array
{
    $st = $pdo->prepare('SELECT id, tenant_id, client_id, hostname, display_name, os_name,
            agent_version, capabilities_json, last_seen_at, is_archived
        FROM agents WHERE tenant_id = :tenant AND is_archived = 0'
        . ($clientId > 0 ? ' AND client_id = :client' : '') . ' ORDER BY id LIMIT 1001');
    $params = ['tenant' => tenant_require()];
    if ($clientId > 0) $params['client'] = $clientId;
    $st->execute($params);
    return $st->fetchAll() ?: [];
}

function mp_bd_workspace_clients(PDO $pdo): array
{
    $st = tenant_prepare($pdo, 'SELECT id, name, suite_customer_id FROM clients
        WHERE tenant_id = :tenant ORDER BY name, id LIMIT 1001');
    $st->execute(['tenant' => tenant_require()]);
    return $st->fetchAll() ?: [];
}

function mp_bd_workspace_deployments(PDO $pdo, int $clientId): array
{
    $customerStorage = bd_customer_storage_ready($pdo);
    $clientColumn = $customerStorage ? 'COALESCE(c.client_id, a.client_id)' : 'a.client_id';
    $st = tenant_prepare($pdo, 'SELECT d.id, d.agent_id, d.package_name, d.state, d.state_reason,
            d.created_at, d.updated_at, d.endpoint_ref, a.hostname, a.display_name, ' . $clientColumn . ' AS client_id
        FROM bitdefender_deployments d
        LEFT JOIN agents a ON a.id = d.agent_id AND a.tenant_id = :agent_tenant'
        . ($customerStorage ? ' LEFT JOIN bitdefender_customer_deployments c ON c.deployment_id = d.id AND c.tenant_id = :customer_tenant' : '') . '
        WHERE d.tenant_id = :tenant AND ' . ($customerStorage ? '(a.id IS NOT NULL OR c.deployment_id IS NOT NULL)' : 'a.id IS NOT NULL')
        . ($clientId > 0 ? ($customerStorage ? ' AND (c.client_id = :client OR (c.deployment_id IS NULL AND a.client_id = :legacy_client))' : ' AND a.client_id = :client') : '') . '
        ORDER BY d.id DESC LIMIT 101');
    $params = ['tenant' => tenant_require(), 'agent_tenant' => tenant_require()];
    if ($customerStorage) $params['customer_tenant'] = tenant_require();
    if ($clientId > 0) $params['client'] = $clientId;
    if ($clientId > 0 && $customerStorage) $params['legacy_client'] = $clientId;
    $st->execute($params);
    return $st->fetchAll() ?: [];
}
