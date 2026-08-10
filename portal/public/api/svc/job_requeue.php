<?php
/**
 * POST /api/svc/job_requeue.php   (service-signed; spec §3.4)
 *
 * Drops an RT-claimed job back to the polling path when WS delivery failed (agent offline),
 * so the next 60s poll claims it. Only affects rows still status='running'.
 *
 * Request:  { agent_id, job_id, tenant_id? }
 * Response: { ok:true }
 *
 * Phase 7 / T-5 (blocker 3): tenant derived from the portal's own agents row; the channel's claim
 * must match or the requeue refuses, audited. A refused requeue leaves the job 'running' — the
 * backend does NOT retry (its outbox entry is already deleted before it posts here); the backstop
 * is the portal's poll-time expiry sweep in api/jobs.php, which fires when the agent next polls.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/svc_auth.php';
require_once __DIR__ . '/../../../lib/tenancy.php';
enforce_https();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
require_service();

$in      = read_json_body();
$agentId = (int)($in['agent_id'] ?? 0);
$jobId   = (int)($in['job_id'] ?? 0);
if ($agentId <= 0 || $jobId <= 0) json_err('agent_id and job_id required', 400);

// T-5: derive the tenant from OUR row for this agent, cross-check the channel's claim, bind.
$agSt = db()->prepare('SELECT a.id, a.tenant_id, t.status AS tenant_status FROM agents a LEFT JOIN tenants t ON t.id = a.tenant_id WHERE a.id = ?');
$agSt->execute([$agentId]);
$agRow = $agSt->fetch() ?: null;
$gate  = mp_svc_tenant_gate($agRow, $in['tenant_id'] ?? null, tenant_mode(), $agRow['tenant_status'] ?? null);
if (!$gate['ok']) {
    audit(null, $agentId, 'svc_tenant_deny', 'endpoint=job_requeue reason=' . $gate['reason'] . " job=$jobId");
    json_err('Not accepted', $gate['reason'] === 'agent_unknown' ? 404 : 403);
}
tenant_bind($gate['tenant_id']);

$stmt = db()->prepare(
    'UPDATE jobs SET status=\'queued\', picked_at=NULL, delivered_via=\'poll\'
      WHERE id=? AND agent_id=? AND status=\'running\''
);
$stmt->execute([$jobId, $agentId]);

if ($stmt->rowCount() > 0) {
    audit(null, $agentId, 'job_requeue', "job=$jobId");
}

json_out(['ok' => true]);
