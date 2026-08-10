<?php
/**
 * Milepost — Phase 5.2: Live Terminal command endpoint (fetch POST; mirrors tools_action.php).
 *
 * Accepts ONE terminal command for ONE device and mints it as a standard job through the existing
 * transport (mp_terminal_enqueue: real-time-first, poll fallback). No streaming, no session daemon, no
 * second engine — results are read back via the existing agent_jobs.php.
 *
 * Gate order (the established fetch-endpoint contract):
 *   enforce_https → current_user (401) → admin (403; raw commands are admin-only, same as queue_job)
 *   → POST (405) → csrf_check → terminal.enabled kill-switch (503, DEFAULT OFF)
 *   → agent exists + not archived (404) → validate type/payload (400) → enqueue → audit (safe detail only).
 *
 * LEAK POLICY: the command text lives ONLY in jobs.payload (the transport's canonical column). It is never
 * echoed back, never audited (mp_terminal_audit_detail cannot receive it), and never logged — this file and
 * lib/terminal_panel.php contain no error_log()/file_put_contents() call at all.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/job_dispatch.php';   // the shared RT-first orchestration the enqueue delegates to
require_once __DIR__ . '/../lib/terminal_panel.php';

enforce_https();
$user = current_user();
if (!$user) json_err('Unauthorized', 401);
if (($user['role'] ?? '') !== 'admin') json_err('Forbidden — the live terminal is admin-only.', 403);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
csrf_check();
if (!terminal_enabled()) json_err('The live terminal is turned off for this Milepost installation.', 503);

// Device boundary: the job is minted only for a real, non-archived agent — 404 (not 403) otherwise.
$agentId = (int)($_POST['agent_id'] ?? 0);
// Ownership, not existence — this mints a live-terminal job on the named device. Through the seam
// via `clients`, so T-2's tenant predicate lands here unedited.
$st = tenant_prepare(db(), 'SELECT a.id FROM agents a JOIN clients c ON c.id = a.client_id AND c.tenant_id = ? WHERE a.id=? AND a.is_archived=0');
$st->execute([tenant_require(), $agentId]);
if (!$st->fetch()) json_err('Not found', 404);

$type    = (string)($_POST['job_type'] ?? '');
$payload = (string)($_POST['payload'] ?? '');
$v = mp_terminal_validate($type, $payload);
if (!$v['ok']) json_err((string)$v['error'], 400);

$r = mp_terminal_enqueue($agentId, (int)$user['id'], $type, $payload);
if (($r['job_id'] ?? 0) <= 0) json_err('Could not queue the command.', 500);

// Audit who/where/route/job — NEVER the command body or output (the helper cannot receive them).
audit((int)$user['id'], $agentId, 'terminal_run', mp_terminal_audit_detail($type, (string)$r['via'], (int)$r['job_id']));

json_out(['ok' => true, 'job_id' => (int)$r['job_id'], 'via' => (string)$r['via']]);
