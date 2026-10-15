<?php
/**
 * Bitdefender deployment — agent channel   (Authorization: Bearer <token>)
 *
 *   POST /api/bd_install.php  {"job_id":N,"action":"link","ticket":"…"}
 *        -> { ok, installation_link }   EXACTLY ONCE per deployment
 *
 *   POST /api/bd_install.php  {"job_id":N,"action":"progress","outcome":"…",
 *                              "exit_code":N|null,"reboot_pending":bool}
 *        -> { ok, state }
 *
 * This is the only place a private GravityZone installation link crosses into an agent, and it
 * is deliberately the smallest surface that can do that job.
 *
 * What keeps it safe, in order:
 *  - the agent's own bearer token, and a tenant derived from the AUTHENTICATED device, never
 *    from anything in the request body;
 *  - the job must exist, belong to this agent, be of type bitdefender_install, and be running —
 *    so a link cannot be pulled for a job the agent never claimed;
 *  - the one-shot ticket is consumed by an atomic UPDATE, so a replay updates zero rows;
 *  - the link is fetched, returned, and dropped. It is never written to the jobs row, the
 *    deployment row, the audit trail, or any log line. Nothing in this file logs a response.
 *
 * Agent-reported outcomes are collapsed to a closed vocabulary before they touch storage,
 * because agent output is untrusted text that can contain the installer URL.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/tenancy.php';
require_once __DIR__ . '/../../lib/security_gateway.php';
require_once __DIR__ . '/../../lib/bitdefender_deploy.php';
require_once __DIR__ . '/../../lib/bitdefender_deploy_store.php';
enforce_https();

$agent = require_agent();
// The tenant derives from the AUTHENTICATED device — never from the request body.
tenant_bind(tenant_of_agent($agent));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_err('Method not allowed', 405);
}

$in = read_json_body();
if (!is_array($in)) json_err('Bad request', 400);

$jobId = $in['job_id'] ?? null;
$action = $in['action'] ?? null;
if (!is_int($jobId) || $jobId <= 0 || !is_string($action) || !in_array($action, ['link', 'progress'], true)) {
    json_err('Bad request', 400);
}

$pdo = db();
$agentId = (int)$agent['id'];
header('Cache-Control: no-store, private');

// The job must be one this agent actually holds. A deployment whose job is not running is not
// entitled to a link: the agent either has not claimed it or has already finished with it.
$jobStmt = $pdo->prepare(
    "SELECT id, status FROM jobs
      WHERE id = ? AND agent_id = ? AND job_type = 'bitdefender_install' LIMIT 1"
);
$jobStmt->execute([$jobId, $agentId]);
$job = $jobStmt->fetch();
if (!is_array($job)) json_err('Not found', 404);

require_once __DIR__ . '/../../lib/customer_security_installations.php';
try {
    $customerInstall = mp_csi_for_job($pdo, $agentId, $jobId);
    if ($customerInstall !== null) {
        json_out($action==='link' ? mp_csi_link($pdo,$customerInstall,$in) : mp_csi_report($pdo,$customerInstall,$in));
    }
} catch (CustomerPortalRefused $e) { json_err('Customer installation unavailable', $e->status); }
catch (Throwable) { json_err('Customer installation unavailable', 503); }

$deployment = bd_deploy_for_job($pdo, $agentId, $jobId);
if ($deployment === null) json_err('Not found', 404);
$deploymentId = (int)$deployment['id'];

if ($action === 'link') {
    if ((string)$job['status'] !== 'running') json_err('Not found', 404);

    $ticket = $in['ticket'] ?? null;
    if (!is_string($ticket) || strlen($ticket) < 24 || strlen($ticket) > 128) {
        json_err('Bad request', 400);
    }

    // Both gates are re-checked at the moment of delivery, not at the moment of request: an
    // operator turning deployment off must stop links being handed out immediately, including
    // for work already queued.
    $rawConfig = cfg('security_gateway', []);
    $rawConfig = is_array($rawConfig) ? $rawConfig : [];
    if (mp_security_gateway_deploy_config($rawConfig) === null) {
        bd_deploy_transition($pdo, $deploymentId, 'failed', 'link_unavailable', null, 'agent');
        json_err('Deployment is unavailable', 503);
    }

    $tenantSlug = bd_deploy_tenant_slug($pdo, (int)$deployment['tenant_id']);
    if ($tenantSlug === null || !mp_security_gateway_tenant_allowed($tenantSlug, mp_security_gateway_deploy_config($rawConfig))) {
        bd_deploy_transition($pdo, $deploymentId, 'failed', 'link_unavailable', null, 'agent');
        json_err('Deployment is unavailable', 503);
    }

    // The requesting operator is replayed as the actor so the gateway's audit names the human who
    // authorized this deployment, not the machine collecting the link.
    $requestedBy = (int)$deployment['requested_by'];
    $validation = bd_customer_validate_job($pdo, $deployment, $rawConfig);
    if (!$validation['ok']) {
        if (($validation['retryable'] ?? false) !== true) bd_deploy_transition($pdo, $deploymentId, 'failed', $validation['error'], null, 'agent');
        json_err('Deployment authorization unavailable', 409);
    }
    // Verify the ticket before any provider issuance, including exact retries.
    $ticketCheck = tenant_prepare($pdo, 'SELECT id FROM bitdefender_deployments WHERE tenant_id = :tenant AND id = :id
        AND agent_id = :agent AND ticket_hash = :ticket AND link_delivered_at IS NULL AND state IN (\'authorized\',\'link_acquired\')');
    $ticketCheck->execute(['tenant' => tenant_require(), 'id' => $deploymentId, 'agent' => $agentId, 'ticket' => bd_deploy_ticket_hash($ticket)]);
    if (!$ticketCheck->fetchColumn()) json_err('Not found', 404);
    // A replacement job's first link needs a fresh Gateway grant for the same step, read after the
    // agent's wait and outside every lock: the old computer must still show no installed or licensed
    // protection. A refusal or unknown outcome delivers nothing and leaves the job retryable.
    $replacementLink = null;
    try {
        $replacementStep = mp_cprp_link_step($pdo, $deployment);
        if ($replacementStep !== null) $replacementLink = mp_cprp_link_prepare($pdo, $replacementStep);
    } catch (Throwable) { json_err('Deployment authorization unavailable', 409); }
    $result =$validation['receipt'] !== null ? bd_customer_installation_link($deployment, $validation['receipt'], $rawConfig, $validation['actor']) : mp_security_gateway_installation_link(
        $tenantSlug,
        (string)$deployment['package_ref'],
        $validation['actor'],
        bd_deploy_gateway_idempotency($deploymentId),
        (string)$deployment['correlation_id'],
        bd_deploy_confirmation(),
        $rawConfig
    );
    if (!$result['ok']) {
        bd_deploy_transition($pdo, $deploymentId, 'failed', 'link_unavailable', null, 'agent');
        json_err('Deployment is unavailable', 502);
    }
    // Fence moves, archival and concurrent ticket requests through the final handoff transaction.
    $pdo->beginTransaction();
    try {
        $tenantLock = $pdo->prepare('SELECT status FROM tenants WHERE id = ? FOR UPDATE'); $tenantLock->execute([tenant_require()]);
        $owner = $validation['receipt'] === null ? null : bd_customer_agent_owner($pdo, $agentId, true);
        if (bd_deploy_current_actor($pdo, $requestedBy, true) !== $validation['actor']) throw new RuntimeException('Authorization changed');
        if ($tenantLock->fetchColumn() !== 'active' || ($validation['receipt'] !== null
            && ($owner === null || !bd_customer_owner_matches($owner, $validation['receipt'], $tenantSlug)))) throw new RuntimeException('Ownership changed');
        // The benefit intent and physical alias are rechecked after the provider wait, under these locks.
        if (($validation['benefit'] ?? null) !== null && mp_cbp_job_binding($pdo, $deployment, true) !== $validation['benefit']) throw new RuntimeException('Benefit binding changed');
        // The same step, its same job and an unexpired grant, rechecked under these locks.
        if ($replacementLink !== null) mp_cprp_link_recheck($pdo, $replacementLink);
        bd_deploy_mark_link_issued($pdo, $deploymentId);
        if (!bd_deploy_consume_ticket($pdo, $deploymentId, $agentId, $ticket)) throw new RuntimeException('Ticket unavailable');
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); json_err('Not found', 404); }

    // The link is in this response and nowhere else. Do not log, audit, or store it.
    json_out(['ok' => true, 'installation_link' => $result['data']['installation_link']]);
}

// ---- progress -------------------------------------------------------------------------------
$outcome = bd_deploy_outcome_code($in['outcome'] ?? null);
$exitCode = $in['exit_code'] ?? null;
if ($exitCode !== null && !is_int($exitCode)) json_err('Bad request', 400);
$stage = $in['stage'] ?? null;

// An agent may report an intermediate stage on its way through the install, or a final outcome.
// Either way the state it lands on comes from the pure contract, never from the request.
$target = is_string($stage) && in_array($stage, ['downloading', 'verified', 'installing'], true)
    ? $stage
    : bd_deploy_state_for_outcome($outcome);

$progressReceipt = bd_customer_receipt($pdo, $deployment);
if ($progressReceipt !== null) {
    $pdo->beginTransaction();
    $tenantLock = $pdo->prepare('SELECT status FROM tenants WHERE id = ? FOR UPDATE'); $tenantLock->execute([tenant_require()]);
    $owner = bd_customer_agent_owner($pdo, $agentId, true);
    if ($tenantLock->fetchColumn() !== 'active' || $owner === null
        || !bd_customer_owner_matches($owner, $progressReceipt, bd_deploy_tenant_slug($pdo, tenant_require()) ?? '')) {
        bd_deploy_transition($pdo, $deploymentId, 'failed', 'customer_ownership_changed', null, 'agent');
        $pdo->commit(); json_err('Deployment ownership changed', 409);
    }
}
if ($exitCode !== null) bd_deploy_record_exit_code($pdo, $deploymentId, $exitCode);
// The agent reports in its own order and timing: from `delivered` onward a report walks every
// step it implies; a report that arrives before the link was delivered is still refused, because
// moving the row early would break the one-shot link exchange that is about to happen.
$moved = bd_deploy_walk($pdo, $deploymentId, $target, $outcome === 'ok' ? '' : $outcome, 'agent');
if ($progressReceipt !== null) $pdo->commit();

$current = bd_deploy_by_id($pdo, $deploymentId);
json_out([
    'ok' => true,
    'accepted' => $moved,
    'state' => is_array($current) ? (string)$current['state'] : 'unknown',
]);
