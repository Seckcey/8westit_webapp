<?php
/** JSON: status + output for the most recent jobs of an agent (for live console updates).
 *  Session-authed; 404 for a missing/archived/other-tenant device (same contract as agent_jobs.php). */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
enforce_https();
if (!current_user()) json_err('Unauthorized', 401);

$agentId = (int)($_GET['agent'] ?? 0);
// Ownership, not existence (T-7, pre-flight finding #6): this endpoint returns the full stored
// output of a device's recent jobs, and `jobs` sits outside the closed world — it reaches its
// tenant through the device. Without this check the entitlement decision is "the device exists",
// and another tenant's command output is one id away. Same seam-routed check as agent_jobs.php.
$own = tenant_prepare(db(), 'SELECT a.id FROM agents a JOIN clients c ON c.id = a.client_id AND c.tenant_id = ? WHERE a.id=? AND a.is_archived=0');
$own->execute([tenant_require(), $agentId]);
if (!$own->fetch()) json_err('Not found', 404);

$stmt = db()->prepare('SELECT id, status, exit_code, output FROM jobs WHERE agent_id=? ORDER BY id DESC LIMIT 20');
$stmt->execute([$agentId]);
$jobs = [];
foreach ($stmt->fetchAll() as $j) {
    $jobs[] = [
        'id'        => (int)$j['id'],
        'status'    => $j['status'],
        'exit_code' => $j['exit_code'] === null ? null : (int)$j['exit_code'],
        'output'    => (string)($j['output'] ?? ''),
    ];
}
json_out(['ok' => true, 'jobs' => $jobs]);
