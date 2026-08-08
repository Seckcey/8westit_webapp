<?php
/**
 * Agent job queue endpoint   (Authorization: Bearer <token>)
 *
 *   GET  /api/jobs.php           -> claim the next queued job (marks it running)
 *                                   returns { ok, job: {id, job_type, payload} } or { ok, job:null }
 *   POST /api/jobs.php           -> report a result for a job
 *                                   body: { job_id, status:"done"|"error", exit_code, output }
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../../lib/tools.php';
require_once __DIR__ . '/../../lib/lan_deploy.php';   // lan_deploy claim-time cred injection (GET)
enforce_https();

$agent  = require_agent();
// The tenant derives from the AUTHENTICATED device — never from anything in the request body.
// Placed before any early return so every scoped read below this line is in scope.
tenant_bind(tenant_of_agent($agent));
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$pdo    = db();

if ($method === 'GET') {
    // Expire jobs that have been running too long without a result. Long-running installs
    // (patch_install / patch_rollback / winget_install / rustdesk_update / lan_deploy)
    // legitimately take much longer than a shell command — WUA download+install, a winget
    // upgrade, a hash-verified RustDesk reinstall, or an SMB push + remote MSI install can run
    // tens of minutes — so they get a 90-minute grace; everything else keeps the 15-minute
    // cutoff. A late but real result is still accepted by the POST branch below even after a
    // job is marked "expired".
    $pdo->prepare(
        'UPDATE jobs SET status="expired", finished_at=NOW()
         WHERE agent_id=? AND status="running"
           AND job_type IN ("patch_install","patch_rollback","winget_install","rustdesk_update","lan_deploy")
           AND picked_at < (NOW() - INTERVAL 90 MINUTE)'
    )->execute([$agent['id']]);
    $pdo->prepare(
        'UPDATE jobs SET status="expired", finished_at=NOW()
         WHERE agent_id=? AND status="running"
           AND job_type NOT IN ("patch_install","patch_rollback","winget_install","rustdesk_update","lan_deploy")
           AND picked_at < (NOW() - INTERVAL 15 MINUTE)'
    )->execute([$agent['id']]);

    // Close any governed-tool invocation whose linked job just expired (else it stays 'dispatched').
    tool_close_expired_invocations((int)$agent['id']);

    $stmt = $pdo->prepare(
        'SELECT id, job_type, payload FROM jobs
         WHERE agent_id=? AND status="queued" ORDER BY id ASC LIMIT 1'
    );
    $stmt->execute([$agent['id']]);
    $job = $stmt->fetch();

    if (!$job) json_out(['ok' => true, 'job' => null]);

    $upd = $pdo->prepare('UPDATE jobs SET status="running", picked_at=NOW() WHERE id=? AND status="queued"');
    $upd->execute([$job['id']]);
    if ($upd->rowCount() === 0) json_out(['ok' => true, 'job' => null]); // raced; try next poll

    // lan_deploy (PR 2): decrypt the referenced deploy credential INTO the claim response —
    // in-memory only; the jobs row persists just the cred_ref id, never a password. The cred's
    // client must match the claiming agent's client or decryption refuses. If the job names a
    // cred we cannot deliver, error it honestly (operator re-queues) rather than send the agent
    // out with silently weaker auth than intended.
    if ($job['job_type'] === 'lan_deploy') {
        $p = json_decode((string)$job['payload'], true);
        if (is_array($p) && !empty($p['cred_ref'])) {
            $cred = ld_cred_decrypt_for($pdo, (int)$p['cred_ref'],
                $agent['client_id'] !== null ? (int)$agent['client_id'] : null);
            if ($cred === null) {
                $pdo->prepare('UPDATE jobs SET status="error", finished_at=NOW(), output=? WHERE id=? AND status="running"')
                    ->execute(['lan_deploy aborted: stored credential unavailable (deleted, rotated key, or client mismatch). Re-queue with valid credentials.', $job['id']]);
                audit(null, (int)$agent['id'], 'lan_deploy_cred_fail', 'job#' . (int)$job['id']);
                json_out(['ok' => true, 'job' => null]);
            }
            $p['creds'] = $cred;
            $job['payload'] = json_encode($p, JSON_UNESCAPED_SLASHES);
        }
    }

    json_out(['ok' => true, 'job' => [
        'id'       => (int)$job['id'],
        'job_type' => $job['job_type'],
        'payload'  => $job['payload'],
    ]]);
}

if ($method === 'POST') {
    $in = read_json_body();
    $jobId  = (int)($in['job_id'] ?? 0);
    $status = ($in['status'] ?? '') === 'error' ? 'error' : 'done';
    $exit   = isset($in['exit_code']) ? (int)$in['exit_code'] : null;
    $output = (string)($in['output'] ?? '');
    if (strlen($output) > 1_000_000) $output = substr($output, 0, 1_000_000) . "\n...[truncated]";

    // Accept a result for a job that is still running OR was already expired (a long install that
    // overran the running-job cutoff can still post its real outcome — record it rather than lose it).
    $stmt = $pdo->prepare(
        'UPDATE jobs SET status=?, exit_code=?, output=?, finished_at=NOW()
         WHERE id=? AND agent_id=? AND status IN ("running","expired")'
    );
    $stmt->execute([$status, $exit, $output, $jobId, $agent['id']]);
    if ($stmt->rowCount() === 0) json_err('Job not found or not running', 404);

    audit(null, (int)$agent['id'], 'job_result', "job=$jobId status=$status exit=$exit");

    // Advance any governed-tool invocation linked to this job (poll result path; the realtime path does
    // the same in svc/job_result.php). Defensive + idempotent — must never break the job result write.
    try {
        $pdo->prepare(
            'UPDATE tool_invocations SET status=?, decided_at=COALESCE(decided_at, NOW())
              WHERE job_id=? AND status IN (\'dispatched\',\'approved\')'
        )->execute([$status === 'error' ? 'error' : 'done', $jobId]);
    } catch (Throwable $e) { /* tool tables optional / not migrated */ }

    // Phase 6.0a — script-signal alerts: a scheduled-script run's output may open/resolve an alert
    // (and via Phase 8.1, a Safeharbor ticket). Defensive + idempotent — must never break the write.
    try {
        $sigLib = __DIR__ . '/../../lib/script_signal.php';
        if (is_file($sigLib)) { require_once $sigLib; script_signal_handle_completion($pdo, $jobId, (int)$agent['id'], $status, $output); }
    } catch (Throwable $e) { /* signal evaluation must never break the job result write */ }

    json_out(['ok' => true]);
}

json_err('Method not allowed', 405);
