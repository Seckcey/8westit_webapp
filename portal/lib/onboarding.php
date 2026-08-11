<?php
/** Computed first-run checklist for automatically provisioned MSP tenants. */
declare(strict_types=1);

/**
 * Read the durable facts that define onboarding progress.
 *
 * No progress flag is stored: refresh, logout, and retry all derive the same answer from the
 * tenant-owned rows that the real product uses.
 *
 * @return array{eligible:bool,client_created:bool,deployment_created:bool,agent_seen:bool,complete:bool}
 */
function mp_onboarding_snapshot(PDO $pdo, int $tenantId): array
{
    $empty = [
        'eligible' => false,
        'client_created' => false,
        'deployment_created' => false,
        'agent_seen' => false,
        'complete' => false,
    ];
    if ($tenantId <= 0 || $tenantId === MP_SINGLE_TENANT_ID) return $empty;

    $receipt = $pdo->prepare('SELECT 1 FROM tenant_provision_requests WHERE tenant_id = ? LIMIT 1');
    if (!$receipt instanceof PDOStatement || $receipt->execute([$tenantId]) !== true || !$receipt->fetchColumn()) {
        return $empty;
    }

    $clients = tenant_query(
        $pdo,
        'SELECT COUNT(*) FROM clients c WHERE c.tenant_id = ?',
        [$tenantId],
        $tenantId
    );
    $clientCreated = (int)$clients->fetchColumn() > 0;

    $deployments = tenant_query(
        $pdo,
        'SELECT COUNT(*) FROM enrollment_keys k
           JOIN clients c ON c.id = k.client_id AND c.tenant_id = ?
          WHERE c.tenant_id = ?',
        [$tenantId, $tenantId],
        $tenantId
    );
    $deploymentCreated = (int)$deployments->fetchColumn() > 0;

    // `agents` carries a direct tenant stamp but is intentionally outside tenant_scoped_tables().
    // A lifecycle reclaim moves a suspended MSP's computer to the house tenant while preserving its
    // original owner. Count that exact house-held provenance so a completed checklist stays complete
    // after suspension/reactivation, without allowing another external tenant's agent to advance it.
    $agents = $pdo->prepare(
        'SELECT COUNT(*) FROM agents a
          WHERE (a.tenant_id = ? OR (a.tenant_id = ? AND a.origin_tenant_id = ?))
            AND a.last_seen_at IS NOT NULL'
    );
    if (!$agents instanceof PDOStatement
        || $agents->execute([$tenantId, MP_SINGLE_TENANT_ID, $tenantId]) !== true) {
        throw new RuntimeException('onboarding agent check failed');
    }
    $agentSeen = (int)$agents->fetchColumn() > 0;

    return [
        'eligible' => true,
        'client_created' => $clientCreated,
        'deployment_created' => $deploymentCreated,
        'agent_seen' => $agentSeen,
        'complete' => $agentSeen,
    ];
}

/** The already-trusted ID issuer is also the owner/team-management destination. */
function mp_onboarding_team_url(): string
{
    $logout = suite_logout_url();
    return substr($logout, 0, -strlen('/logout.php')) . '/users.php';
}
