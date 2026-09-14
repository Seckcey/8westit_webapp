<?php
declare(strict_types=1);
require_once __DIR__ . '/bitdefender_workspace_store.php';

/** Legacy linked receipts plus customer receipts with an immutable company boundary. No new jobs. */
function bd_worker_candidates(PDO $pdo, int $afterId = 0): array
{
    $st = tenant_prepare($pdo, 'SELECT d.id, d.agent_id FROM bitdefender_deployments d
        LEFT JOIN agents a ON a.id = d.agent_id AND a.tenant_id = :agent_tenant
        WHERE d.tenant_id = :tenant AND d.id > :after_id
          AND ((a.is_archived = 0 AND d.endpoint_ref IS NOT NULL
            AND d.state IN (\'reboot_required\',\'awaiting_enrollment\',\'policy_applied\',\'edr_active\'))
            OR (d.idempotency_key LIKE \'bdc-%\' AND d.state IN
              (\'authorized\',\'link_acquired\',\'delivered\',\'downloading\',\'verified\',\'installing\',\'reboot_required\',\'awaiting_enrollment\',\'policy_applied\',\'modules_active\')))
        ORDER BY d.id LIMIT 51');
    $st->execute(['tenant' => tenant_require(), 'agent_tenant' => tenant_require(), 'after_id' => $afterId]);
    return $st->fetchAll() ?: [];
}

/** Bounded pass with injectable provider reads; all writes use the existing state machine. */
function bd_worker_run_tenant(PDO $pdo, string $slug, callable $readEndpoint, int $budgetSeconds = 40, ?callable $readCustomer = null): array
{
    $result = ['checked' => 0, 'advanced' => 0, 'unavailable' => 0, 'backlog' => false];
    $deadline = microtime(true) + max(1, min(45, $budgetSeconds));
    $after = 0;
    $tenant = tenant_require();
    do {
        $page = bd_worker_candidates($pdo, $after);
        foreach (array_slice($page, 0, 50) as $candidate) {
            if (microtime(true) >= $deadline || $result['checked'] >= 200) {
                $result['backlog'] = true;
                return $result;
            }
            $after = (int)$candidate['id'];
            // Re-read ownership immediately before reconciliation; an archived/moved device
            // or a receipt that changed state after candidate selection is not eligible.
            $st = $pdo->prepare('SELECT id, tenant_id, client_id, hostname, os_name, is_archived
                FROM agents WHERE id = :agent AND tenant_id = :tenant AND is_archived = 0');
            $st->execute(['agent' => (int)$candidate['agent_id'], 'tenant' => $tenant]);
            $agent = $st->fetch();
            $deployment = bd_deploy_by_id($pdo, $after);
            if (is_array($deployment) && str_starts_with((string)($deployment['idempotency_key'] ?? ''), 'bdc-')) {
                $deployment = bd_deploy_recover_from_job($pdo, $deployment);
                $reconciled = bd_customer_reconcile($pdo, is_array($agent) ? $agent : [], $deployment, $slug, $readCustomer);
                $result['checked']++; $result['advanced'] += count($reconciled['advanced']);
                if (!$reconciled['provider_available']) $result['unavailable']++;
                continue;
            }
            if (!is_array($agent) || !is_array($deployment)
                || (int)$deployment['agent_id'] !== (int)$agent['id']
                || !in_array($deployment['state'], bd_deploy_reconcile_states(), true)
                || !mp_security_gateway_reference_valid((string)($deployment['endpoint_ref'] ?? ''), 'endpoint')) continue;
            $providerAvailable = false;
            $read = static function (string $scope, string $ref) use ($readEndpoint, &$providerAvailable): array {
                $response = $readEndpoint($scope, $ref);
                if (($response['ok'] ?? false) === true
                    && ($response['data']['endpoint_ref'] ?? '') !== $ref) return ['ok' => false];
                $providerAvailable = ($response['ok'] ?? false) === true
                    && ($response['data']['detail_state'] ?? '') === 'complete';
                return $response;
            };
            // No inventory discovery: unresolved links remain an explicit operator action.
            $reconciled = bd_deploy_reconcile($pdo, $agent, $deployment, $slug,
                static fn(string $scope): array => ['ok' => false], $read);
            $result['checked']++;
            $result['advanced'] += count($reconciled['advanced']);
            if (!$providerAvailable) $result['unavailable']++;
        }
    } while (count($page) > 50);
    return $result;
}
