<?php
/** Read-only Westy entry point over the existing operator device/session services. */
declare(strict_types=1);

function mp_westy_hub_devices(PDO $pdo, int $tenantId, string $search): array
{
    $q = tenant_prepare($pdo, 'SELECT a.id,a.hostname,a.display_name,a.os_name,a.capabilities_json,
            a.last_seen_at,a.heartbeat_secs,c.name AS client_name
        FROM agents a LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.tenant_id=? AND a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)
          AND (a.hostname LIKE ? OR a.display_name LIKE ? OR c.name LIKE ?)
        ORDER BY c.name,a.hostname LIMIT 101', $tenantId);
    $term = '%' . $search . '%';
    $q->execute([$tenantId,$tenantId,$term,$term,$term]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Direct ids are resolved again, independently of the search results. */
function mp_westy_hub_device(PDO $pdo, int $tenantId, int $id): ?array
{
    $q = tenant_prepare($pdo, 'SELECT a.id,a.hostname,a.display_name,a.os_name,a.capabilities_json,
            a.last_seen_at,a.heartbeat_secs,c.name AS client_name
        FROM agents a LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)', $tenantId);
    $q->execute([$tenantId,$tenantId,$id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** Recheck current computer/client visibility over the existing bounded alert result. */
function mp_westy_hub_alerts(PDO $pdo, int $tenantId, array $alerts, int $agentId): array
{
    $alerts = array_slice($alerts,0,200);
    $ids = array_values(array_unique(array_map(static fn(array $a): int => (int)$a['agent_id'],$alerts)));
    if (!$ids) return [];
    $placeholders = implode(',',array_fill(0,count($ids),'?'));
    $q = tenant_prepare($pdo, 'SELECT a.id FROM agents a
        LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.tenant_id=? AND a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)
          AND a.id IN (' . $placeholders . ')', $tenantId);
    $q->execute(array_merge([$tenantId,$tenantId],$ids));
    $permitted = array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
    return array_values(array_filter($alerts,static fn(array $a): bool =>
        isset($permitted[(int)$a['agent_id']]) && (!$agentId || (int)$a['agent_id'] === $agentId)));
}

/** Match assistant_diag's existing owner-or-admin authority, including on history. */
function mp_westy_hub_sessions(PDO $pdo, int $tenantId, array $user, int $agentId): array
{
    $owner = ($user['role'] ?? '') === 'admin' ? '' : ' AND s.user_id=?';
    $device = $agentId > 0 ? ' AND a.id=?' : '';
    $q = tenant_prepare($pdo, 'SELECT s.id,s.agent_id,s.problem,s.status,s.created_at,s.closed_at,
            a.hostname,a.display_name
        FROM westy_diag_sessions s JOIN agents a ON a.id=s.agent_id AND a.tenant_id=?
        LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE s.tenant_id=? AND a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)
        ' . $owner . $device . ' ORDER BY s.id DESC LIMIT 20', $tenantId);
    $params = [$tenantId,$tenantId,$tenantId];
    if ($owner !== '') $params[] = (int)$user['id'];
    if ($agentId > 0) $params[] = $agentId;
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Native history keeps its existing customer-binding visibility predicate. No outputs/payloads. */
function mp_westy_hub_jobs(PDO $pdo, int $tenantId, int $agentId): array
{
    $visibility = mp_native_job_visibility_sql();
    $device = $agentId > 0 ? ' AND a.id=?' : '';
    $q = tenant_prepare($pdo, 'SELECT j.id,j.agent_id,j.job_type,j.status,j.exit_code,j.created_at,
            a.hostname,a.display_name
        FROM jobs j JOIN agents a ON a.id=j.agent_id AND a.tenant_id=?
        LEFT JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        WHERE a.is_archived=0 AND (a.client_id IS NULL OR c.id IS NOT NULL)
          ' . $device . ' AND ' . $visibility . '
        ORDER BY j.id DESC LIMIT 20', $tenantId);
    $params = [$tenantId,$tenantId];
    if ($agentId > 0) $params[] = $agentId;
    $q->execute($params);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
