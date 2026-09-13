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
    $st = tenant_prepare($pdo, 'SELECT d.id, d.agent_id, d.package_name, d.state, d.state_reason,
            d.created_at, d.updated_at, d.endpoint_ref, a.hostname, a.display_name, a.client_id
        FROM bitdefender_deployments d
        JOIN agents a ON a.id = d.agent_id AND a.tenant_id = :agent_tenant
        WHERE d.tenant_id = :tenant' . ($clientId > 0 ? ' AND a.client_id = :client' : '') . '
        ORDER BY d.id DESC LIMIT 101');
    $params = ['tenant' => tenant_require(), 'agent_tenant' => tenant_require()];
    if ($clientId > 0) $params['client'] = $clientId;
    $st->execute($params);
    return $st->fetchAll() ?: [];
}
