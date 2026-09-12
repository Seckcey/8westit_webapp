<?php
declare(strict_types=1);
/**
 * Milepost — Phase 2D deployment ledger persistence.
 *
 * PDO-injected plumbing over the pure contract in bitdefender_deploy.php, in the mp_job_insert
 * style: no cfg(), no session, no provider call. Authorization, CSRF, confirmation and the
 * kill switches all stay at the call sites; this file guarantees the row shape, the tenant
 * boundary, and the transitions.
 *
 * Two invariants live here rather than in a caller, because a caller can forget:
 *  - Every statement carries an explicit tenant predicate, so tenant_prepare() cannot refuse it
 *    and a missing scope can never widen a read.
 *  - The one-shot link exchange is an atomic UPDATE guarded on link_delivered_at IS NULL. A
 *    replayed ticket updates zero rows and gets nothing. There is no read-then-write window.
 */
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/jobs.php';
require_once __DIR__ . '/bitdefender_deploy.php';

/** Typed refusal when a deployment cannot be created for this endpoint right now. */
final class MpBitdefenderDeployRefused extends RuntimeException {}

/** The columns a caller may read. No ticket, no link, ever. */
const MP_BD_DEPLOY_COLUMNS =
    'id, tenant_id, agent_id, package_ref, package_name, removes_competitors, state, state_reason,
     job_id, correlation_id, requested_by, link_issued_at, link_delivered_at, installer_exit_code,
     endpoint_ref, match_confidence, created_at, updated_at';

/** SHA-256 of the one-shot ticket. The raw value lives only in the job payload. */
function bd_deploy_ticket_hash(string $ticket): string
{
    return hash('sha256', $ticket);
}

/** Mint a fresh one-shot ticket. 32 bytes of entropy, URL-safe, matching the agent's parser. */
function bd_deploy_new_ticket(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/** The most recent deployment for one endpoint, or null. Tenant-bound. */
function bd_deploy_latest_for_agent(PDO $pdo, int $agentId): ?array
{
    if ($agentId <= 0) return null;
    $st = tenant_prepare($pdo, 'SELECT ' . MP_BD_DEPLOY_COLUMNS . '
          FROM bitdefender_deployments
         WHERE tenant_id = :tenant AND agent_id = :agent
         ORDER BY id DESC LIMIT 1');
    $st->execute(['tenant' => tenant_require(), 'agent' => $agentId]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

/** One deployment by id, tenant-bound. */
function bd_deploy_by_id(PDO $pdo, int $deploymentId): ?array
{
    if ($deploymentId <= 0) return null;
    $st = tenant_prepare($pdo, 'SELECT ' . MP_BD_DEPLOY_COLUMNS . '
          FROM bitdefender_deployments
         WHERE tenant_id = :tenant AND id = :id');
    $st->execute(['tenant' => tenant_require(), 'id' => $deploymentId]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

/** Bounded transition history for the technician's audit view. */
function bd_deploy_history(PDO $pdo, int $deploymentId, int $limit = 50): array
{
    if ($deploymentId <= 0) return [];
    $limit = max(1, min(200, $limit));
    $st = tenant_prepare($pdo, 'SELECT from_state, to_state, reason_code, actor_user_id, source, occurred_at
          FROM bitdefender_deployment_events
         WHERE tenant_id = :tenant AND deployment_id = :deployment
         ORDER BY id DESC LIMIT ' . $limit);
    $st->execute(['tenant' => tenant_require(), 'deployment' => $deploymentId]);
    $rows = $st->fetchAll();
    return is_array($rows) ? $rows : [];
}

/**
 * Create one deployment and its job, atomically.
 *
 * Order matters: the deployment row is inserted first so the job payload can name it, then
 * mp_job_insert mints the job under the tenant and agent row locks (re-proving platform,
 * capability and version at that instant), then the job id is written back. One transaction, so
 * a failure anywhere leaves neither a job without a ledger row nor a ledger row without a job.
 *
 * The unique key on the generated active_agent_id column is what actually prevents a second
 * overlapping deployment: two concurrent requests cannot both win, whatever the application
 * checked a moment earlier.
 *
 * @param array{package_ref:string,name:string,removes_competitors:string} $package
 * @return array{deployment_id:int,job_id:int,ticket:string}
 */
function bd_deploy_create(
    PDO $pdo,
    int $agentId,
    array $package,
    int $userId,
    string $idempotencyKey,
    string $correlationId
): array {
    $packageRef = (string)($package['package_ref'] ?? '');
    $packageName = (string)($package['name'] ?? '');
    $removes = (string)($package['removes_competitors'] ?? 'unknown');
    if ($agentId <= 0 || $userId <= 0
        || !mp_security_gateway_reference_valid($packageRef, 'package')
        || $packageName === '' || mb_strlen($packageName) > 255
        || !in_array($removes, ['yes', 'no', 'unknown'], true)
        || !mp_security_gateway_intent_id_valid($idempotencyKey, 16)
        || !mp_security_gateway_intent_id_valid($correlationId, 8)) {
        throw new InvalidArgumentException('bd_deploy_create: invalid deployment request');
    }

    $ticket = bd_deploy_new_ticket();
    $tenantId = tenant_require();
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction && (!$pdo->beginTransaction() || !$pdo->inTransaction())) {
        throw new RuntimeException('bd_deploy_create: could not start transaction');
    }
    try {
        $insert = tenant_prepare($pdo, 'INSERT INTO bitdefender_deployments
            (tenant_id, agent_id, package_ref, package_name, removes_competitors, state, state_reason,
             correlation_id, idempotency_key, requested_by, ticket_hash, created_at, updated_at)
            VALUES (:tenant, :agent, :package_ref, :package_name, :removes, \'requested\', \'\',
                    :correlation, :idempotency, :user, :ticket_hash, NOW(), NOW())');
        $insert->execute([
            'tenant' => $tenantId,
            'agent' => $agentId,
            'package_ref' => $packageRef,
            'package_name' => $packageName,
            'removes' => $removes,
            'correlation' => $correlationId,
            'idempotency' => $idempotencyKey,
            'user' => $userId,
            'ticket_hash' => bd_deploy_ticket_hash($ticket),
        ]);
        $deploymentId = (int)$pdo->lastInsertId();
        if ($deploymentId <= 0) throw new RuntimeException('bd_deploy_create: no deployment id');

        // The payload carries no URL and no command — only what the agent needs to ask for one.
        $payload = json_encode([
            'deployment_id' => $deploymentId,
            'package_ref' => $packageRef,
            'ticket' => $ticket,
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) throw new RuntimeException('bd_deploy_create: payload encode failed');

        $jobId = mp_job_insert($pdo, $agentId, $userId, bd_deploy_job_type(), $payload);

        $link = tenant_prepare($pdo, 'UPDATE bitdefender_deployments
               SET job_id = :job, state = \'authorized\', updated_at = NOW()
             WHERE tenant_id = :tenant AND id = :id AND state = \'requested\'');
        $link->execute(['job' => $jobId, 'tenant' => $tenantId, 'id' => $deploymentId]);
        if ($link->rowCount() !== 1) {
            throw new RuntimeException('bd_deploy_create: deployment could not be authorized');
        }
        bd_deploy_record_event($pdo, $deploymentId, 'requested', 'authorized', '', $userId, 'portal');

        if ($ownTransaction && !$pdo->commit()) {
            throw new RuntimeException('bd_deploy_create: commit failed');
        }
        return ['deployment_id' => $deploymentId, 'job_id' => $jobId, 'ticket' => $ticket];
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        // A duplicate on the active-agent unique key is the containment rule firing, not a bug.
        if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
            throw new MpBitdefenderDeployRefused('deployment_in_flight');
        }
        throw $e;
    }
}

/** Append one transition to the history. Reason codes only; never agent or provider text. */
function bd_deploy_record_event(
    PDO $pdo,
    int $deploymentId,
    string $from,
    string $to,
    string $reason,
    ?int $userId,
    string $source
): void {
    $st = tenant_prepare($pdo, 'INSERT INTO bitdefender_deployment_events
        (tenant_id, deployment_id, from_state, to_state, reason_code, actor_user_id, source, occurred_at)
        VALUES (:tenant, :deployment, :from_state, :to_state, :reason, :user, :source, NOW())');
    $st->execute([
        'tenant' => tenant_require(),
        'deployment' => $deploymentId,
        'from_state' => $from,
        'to_state' => $to,
        'reason' => bd_deploy_outcome_code($reason) === 'unknown_error' && $reason !== 'unknown_error' ? '' : $reason,
        'user' => $userId,
        'source' => in_array($source, ['portal', 'agent', 'reconcile'], true) ? $source : 'portal',
    ]);
}

/**
 * Move one deployment to a new state, refusing any transition the pure contract forbids.
 *
 * The `state = :from` guard is load-bearing: it makes the transition a compare-and-swap, so two
 * concurrent reporters cannot both apply a move from the same starting state.
 */
function bd_deploy_transition(
    PDO $pdo,
    int $deploymentId,
    string $to,
    string $reason = '',
    ?int $userId = null,
    string $source = 'portal'
): bool {
    $row = bd_deploy_by_id($pdo, $deploymentId);
    if ($row === null) return false;
    $from = (string)$row['state'];
    if (!bd_deploy_transition_allowed($from, $to)) return false;

    $st = tenant_prepare($pdo, 'UPDATE bitdefender_deployments
           SET state = :to, state_reason = :reason, updated_at = NOW()
         WHERE tenant_id = :tenant AND id = :id AND state = :from');
    $st->execute([
        'to' => $to,
        'reason' => mb_substr($reason, 0, 80),
        'tenant' => tenant_require(),
        'id' => $deploymentId,
        'from' => $from,
    ]);
    if ($st->rowCount() !== 1) return false;
    bd_deploy_record_event($pdo, $deploymentId, $from, $to, $reason, $userId, $source);
    return true;
}

/**
 * Atomically consume the one-shot ticket for one deployment on behalf of one authenticated agent.
 *
 * Everything that makes this safe is in the WHERE clause. The ticket must hash to the stored
 * value, the deployment must belong to this tenant AND this agent, it must still be in the state
 * that expects a link, and link_delivered_at must still be NULL. A replay updates zero rows.
 *
 * The comparison is done in SQL against a hash rather than by reading the stored hash into PHP
 * and comparing there, so there is no window between the check and the consumption.
 */
function bd_deploy_consume_ticket(PDO $pdo, int $deploymentId, int $agentId, string $ticket): bool
{
    if ($deploymentId <= 0 || $agentId <= 0 || $ticket === '') return false;
    $st = tenant_prepare($pdo, 'UPDATE bitdefender_deployments
           SET link_delivered_at = NOW(), state = \'delivered\', updated_at = NOW()
         WHERE tenant_id = :tenant AND id = :id AND agent_id = :agent
           AND ticket_hash = :ticket_hash
           AND link_delivered_at IS NULL
           AND state IN (\'authorized\', \'link_acquired\')');
    $st->execute([
        'tenant' => tenant_require(),
        'id' => $deploymentId,
        'agent' => $agentId,
        'ticket_hash' => bd_deploy_ticket_hash($ticket),
    ]);
    return $st->rowCount() === 1;
}

/** Mark that the gateway issued a link, without storing it. */
function bd_deploy_mark_link_issued(PDO $pdo, int $deploymentId): void
{
    $st = tenant_prepare($pdo, 'UPDATE bitdefender_deployments
           SET link_issued_at = NOW(), state = \'link_acquired\', updated_at = NOW()
         WHERE tenant_id = :tenant AND id = :id AND state = \'authorized\'');
    $st->execute(['tenant' => tenant_require(), 'id' => $deploymentId]);
}

/** Record the installer's exit code alongside a terminal or waiting state. */
function bd_deploy_record_exit_code(PDO $pdo, int $deploymentId, ?int $exitCode): void
{
    if ($exitCode !== null && ($exitCode < -2147483648 || $exitCode > 2147483647)) return;
    $st = tenant_prepare($pdo, 'UPDATE bitdefender_deployments
           SET installer_exit_code = :code, updated_at = NOW()
         WHERE tenant_id = :tenant AND id = :id');
    $st->execute(['code' => $exitCode, 'tenant' => tenant_require(), 'id' => $deploymentId]);
}

/** Attach the reconciled provider endpoint and how confident the match was. */
function bd_deploy_record_match(PDO $pdo, int $deploymentId, array $match): void
{
    $confidence = (string)($match['confidence'] ?? 'none');
    $endpointRef = $match['endpoint_ref'] ?? null;
    if (!in_array($confidence, ['high', 'low', 'none'], true)) return;
    if ($endpointRef !== null && !mp_security_gateway_reference_valid($endpointRef, 'endpoint')) return;
    $st = tenant_prepare($pdo, 'UPDATE bitdefender_deployments
           SET endpoint_ref = :ref, match_confidence = :confidence, updated_at = NOW()
         WHERE tenant_id = :tenant AND id = :id');
    $st->execute([
        'ref' => $endpointRef,
        'confidence' => $confidence,
        'tenant' => tenant_require(),
        'id' => $deploymentId,
    ]);
}

/**
 * The gateway tenant slug for one Milepost tenant id, or null.
 *
 * `tenants` is the registry OF tenants, not tenant-owned data, so it is deliberately outside
 * tenant_scoped_tables() and this read uses a plain prepare. The id is never taken from a
 * request: callers pass the id from a row they already resolved under the tenant boundary.
 */
function bd_deploy_tenant_slug(PDO $pdo, int $tenantId): ?string
{
    if ($tenantId <= 0) return null;
    $st = $pdo->prepare('SELECT slug FROM tenants WHERE id = ? AND status = ?');
    if (!$st instanceof PDOStatement || $st->execute([$tenantId, 'active']) !== true) return null;
    $slug = $st->fetchColumn();
    return is_string($slug) && mp_security_gateway_tenant_valid($slug) ? $slug : null;
}

/** The deployment attached to one job, for one authenticated agent. Tenant- and agent-bound. */
function bd_deploy_for_job(PDO $pdo, int $agentId, int $jobId): ?array
{
    if ($agentId <= 0 || $jobId <= 0) return null;
    $st = tenant_prepare($pdo, 'SELECT ' . MP_BD_DEPLOY_COLUMNS . '
          FROM bitdefender_deployments
         WHERE tenant_id = :tenant AND agent_id = :agent AND job_id = :job
         LIMIT 1');
    $st->execute(['tenant' => tenant_require(), 'agent' => $agentId, 'job' => $jobId]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}
