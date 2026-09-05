<?php
/**
 * JSON: Westy Remote Diagnostics — THE LOOP DRIVER (Phase 6.3, spec docs/PHASE_6_3_WESTY_DIAGNOSTICS.md §4).
 * Session-authed, CSRF-checked, POST only. Actions: start / poll / approve / deny / abort.
 *
 * GATE ORDER IS LOAD-BEARING (same ordering as assistant_chat.php): session auth, POST+CSRF,
 * internal roles, ai_enabled(), then the Assistant's version-bound approval gate — ALL of it
 * BEFORE any device lookup, provider call, rate reservation, or audit row. An unapproved
 * assistant configuration never invokes a provider and never writes 'assistant_diag' evidence
 * (spec §0: if the old directives are reinstated, this endpoint fails closed through that gate).
 *
 * What lives where:
 *   - state + policy: portal/lib/westy_diag.php (sessions/probes persistence, the §3 permission
 *     matrix, schema/normalize, the 8 KB excerpt, the transcript fold);
 *   - script policy:  westy_probe_classify() (spec §2, parallel slice);
 *   - permissions:    westy_permission_level() re-read FRESH at every probe execution (spec §3,
 *     parallel slice) — the session's permission_snapshot is display/audit evidence, never a
 *     gate input;
 *   - execution:      mp_job_dispatch_rt(db(), agent, user, 'powershell', script) — a NORMAL
 *     powershell job (no new job_type, spec §9), RT-first with the poll fallback, re-validated
 *     against the platform/capability contract under the tenant lock by the jobs seam itself.
 *
 * Rate limiting (spec §7): PROVIDER TURNS count against the shared per-user assistant budget
 * exactly like chat turns, under the audit action 'assistant_diag'. Executions, approvals, and
 * aborts audit under their own actions and are NEVER rate-blocked — an approval or the kill
 * switch must work even when the provider budget is exhausted.
 *
 * Failure honesty: a provider/normalize failure closes the session 'error' with the detail in the
 * (bounded) audit row and a generic sentence to the browser — the provider-authored detail never
 * crosses to the browser, mirroring assistant_chat. Every session-scoped response is the uniform
 * snapshot the session UI renders (contract in portal/public/westy_diag.php's header); only
 * request-level failures (validation, gates, rate) use the plain {ok:false} shape.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';    // current_user()/csrf_check() live here (api/ is TWO levels below portal/)
require_once __DIR__ . '/../../lib/ai.php';
require_once __DIR__ . '/../../lib/tenancy.php';        // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../../lib/realtime.php';       // rt_agent_online — the §4 start-time online check
require_once __DIR__ . '/../../lib/job_dispatch.php';   // mp_job_dispatch_rt — the RT-first orchestration
require_once __DIR__ . '/../../lib/westy_failure.php';  // mp_westy_failure_scrub_detail — provider detail scrubbing
require_once __DIR__ . '/../../lib/westy_diag.php';
enforce_https();

$user = current_user();
if (!$user) json_err('Unauthorized', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
csrf_check();

$uid  = (int)$user['id'];
$role = (string)($user['role'] ?? '');

// Internal-only: deny anything that isn't a known internal role (mirrors assistant_chat.php).
if (!in_array($role, ['admin', 'tech'], true)) json_err('Your account cannot use Westy.', 403);
if (!ai_enabled()) json_err('Westy is not set up on this Milepost installation.', 503);

// The approval gate runs BEFORE validation/rate-limit/audit: an unapproved assistant must never
// invoke the provider, consume budget, or write an assistant_diag audit row.
$gate = ai_assistant_gate((string)(ai_assistant_approval_state()['state'] ?? ''));
if (empty($gate['ok'])) json_err((string)$gate['error'], 403);

// The §2 classifier and §3 permission store are parallel slices; without both, every gate input
// would be a guess, so the whole endpoint refuses closed.
if (!westy_diag_dependencies_ready()) {
    json_err('Westy diagnostics are not available on this install yet.', 503);
}

$pdo = db();
$tid = tenant_require();

/* ── Shared helpers ──────────────────────────────────────────────────────────────────────────── */

/**
 * The shared per-user assistant budget (spec §7: diag turns count the same as chat turns).
 * 'assistant_diag' rows are PROVIDER TURNS only — see the header for the action vocabulary.
 */
function diag_rate_ok(int $uid): bool
{
    $c      = ai_config();
    $limit  = (int)($c['rate_limit'] ?? 20);
    $window = max(1, (int)($c['rate_window_min'] ?? 60));
    if ($limit <= 0) return true;
    $cutoff = gmdate('Y-m-d H:i:s', time() - $window * 60);
    $st = db()->prepare(
        "SELECT COUNT(*) FROM audit_log
          WHERE user_id = ? AND action IN ('ai_generate','ai_analyze','assistant_chat','assistant_diag') AND created_at >= ?"
    );
    $st->execute([$uid, $cutoff]);
    return (int)$st->fetchColumn() < $limit;
}

/**
 * Tenant-scoped agent fetch. agents carries its own tenant_id and is deliberately OUTSIDE the
 * seam registry (it inherits tenancy, T-0 §3.1 — the same raw-with-explicit-predicate pattern as
 * assistant_chat.php's device inventory).
 */
function diag_load_agent(PDO $pdo, int $tid, int $agentId): ?array
{
    $st = $pdo->prepare(
        'SELECT id, hostname, display_name, os_name, os_version, agent_version, last_user, capabilities_json
           FROM agents WHERE id = ? AND tenant_id = ? AND is_archived = 0'
    );
    $st->execute([$agentId, $tid]);
    $row = $st->fetch();
    return is_array($row) ? $row : null;
}

/** Bounded recent-alert grounding. alerts inherits tenancy through the tenant-validated agent; a failure degrades to none, never to another tenant's rows. */
function diag_agent_alerts(PDO $pdo, int $agentId): array
{
    try {
        $st = $pdo->prepare(
            'SELECT severity, status, rule_key, message, opened_at
               FROM alerts WHERE agent_id = ? ORDER BY opened_at DESC LIMIT 10'
        );
        $st->execute([$agentId]);
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];   // grounding degrades to the problem statement alone — the model never invents device facts
    }
}

/** The session the caller may act on: tenant-scoped, then owner-or-admin. Exits with the refusal. */
function diag_owned_session(PDO $pdo, int $tid, int $sessionId, int $uid, string $role): array
{
    if ($sessionId <= 0) json_err('Pick a session.', 400);
    $s = westy_diag_session_get($pdo, $tid, $sessionId);
    if (!$s) json_err('Session not found.', 404);
    if ((int)$s['user_id'] !== $uid && $role !== 'admin') {
        json_err('That diagnostic session belongs to someone else.', 403);
    }
    return $s;
}

/** Honest device-validation messages for the §4 step-1 capability gate. */
function diag_device_reason(string $reason): string
{
    switch ($reason) {
        case 'platform_not_allowed':
        case 'unknown_platform':
            return 'Diagnostics need a Windows device (Linux and macOS agents are out of scope for this phase).';
        case 'capability_missing':
            return 'That device has not reported PowerShell job support yet — it cannot run probes.';
        case 'agent_version_unsupported':
            return 'The agent on that device is too old to run PowerShell probes.';
        default:
            return 'That device cannot run PowerShell probes.';
    }
}

/**
 * The uniform session snapshot (the session-UI contract): every action responds with it, so the
 * browser has ONE render path and a page refresh over ?session=NNN resumes cleanly. Ends the request.
 */
function diag_snapshot(PDO $pdo, int $tid, int $uid, int $sessionId, ?string $err): void
{
    $session = westy_diag_session_get($pdo, $tid, $sessionId);
    if (!$session) json_err('Session not found.', 404);
    $agentId = (int)$session['agent_id'];
    $name    = '';
    $agent   = diag_load_agent($pdo, $tid, $agentId);
    if ($agent) {
        $name = trim((string)$agent['display_name']);
        if ($name === '') $name = (string)$agent['hostname'];
    }
    $probes = [];
    foreach (westy_diag_probes_for($pdo, $sessionId) as $row) $probes[] = westy_diag_probe_public($row);
    $pending = westy_diag_probe_pending($pdo, $sessionId);
    $status  = (string)$session['status'];
    // The Q&A ledger rides EVERY snapshot so a refresh over ?session=NNN re-renders it; while the
    // follow-ups migration is absent the list stays empty and the composer stays hidden.
    $followups = [];
    if (westy_diag_followups_available($pdo)) {
        foreach (westy_diag_followups_for($pdo, $sessionId) as $row) $followups[] = westy_diag_followup_public($row);
    }
    json_out([
        'ok'         => true,
        'session_id' => $sessionId,
        'status'     => $status,
        // The FRESH level, so a mid-session flip repaints the banner/labels on the next response.
        'permission' => westy_diag_fresh_level($pdo, $uid),
        'agent'      => ['id' => $agentId, 'name' => $name],
        'probes'     => $probes,
        'pending'    => ($status === 'awaiting_approval' && $pending) ? westy_diag_pending_card($pending) : null,
        'report'     => $status === 'done' ? (string)($session['report'] ?? '') : null,
        'followups'      => $followups,
        'followups_left' => max(0, WESTY_DIAG_MAX_FOLLOWUPS - count($followups)),
        'error'      => $err,
    ]);
}

/**
 * ONE PROVIDER TURN and everything it implies (spec §4 steps 2-6): classify → fresh-level gate →
 * run (dispatch + job link) or pend (approval card) or finish (store report, close). The §4 hard
 * cap is enforced by construction: at 8 proposals the model gets ONE forced conclude-or-fail turn,
 * and a second non-done answer closes the session honestly rather than letting the loop spin.
 *
 * Every provider call writes exactly ONE rate-counted 'assistant_diag' audit row. Returns null on
 * a healthy continuation, or the browser-safe sentence when the session was closed 'error'.
 */
function diag_advance(PDO $pdo, int $tid, int $uid, array $session, array $agentRow, ?string $note): ?string
{
    $sid     = (int)$session['id'];
    $agentId = (int)$session['agent_id'];
    $turn    = westy_diag_user_turn(
        $session, westy_diag_probes_for($pdo, $sid),
        westy_diag_device_context($agentRow, diag_agent_alerts($pdo, $agentId)), $note
    );

    for ($attempt = 0; $attempt < 2; $attempt++) {
        // The budget check rides each attempt (the forced final turn is a real provider call too).
        // A refused check leaves the session OPEN and untouched — a later poll resumes it.
        if (!diag_rate_ok($uid)) {
            json_err('Westy needs a breather — the assistant rate limit is reached. Try again a little later.', 429);
        }

        $r = ai_provider_complete(westy_diag_system_prompt(), $turn, westy_diag_schema(), ai_resolve_selection([]));
        if (empty($r['ok'])) {
            // The provider-authored reason is operator evidence only (scrubbed, length-bounded);
            // the browser gets the same generic sentence chat uses.
            $why = mp_westy_failure_scrub_detail(trim((string)($r['error'] ?? '')) !== '' ? (string)$r['error'] : 'Provider call failed.');
            westy_diag_session_close($pdo, $tid, $sid, 'error', null);
            audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' error: ' . mb_substr($why, 0, 300));
            return 'Westy is unavailable right now — the session was closed. Start a new one in a minute.';
        }
        $norm = westy_diag_turn_normalize($r['data'] ?? null);
        if (empty($norm['ok'])) {
            westy_diag_session_close($pdo, $tid, $sid, 'error', null);
            audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' error: malformed turn (' . mb_substr((string)$norm['error'], 0, 200) . ')');
            return 'Westy returned something unusable — the session was closed rather than guess. Start a new one.';
        }
        $t = $norm['turn'];

        if (!empty($t['done'])) {
            westy_diag_session_close($pdo, $tid, $sid, 'done', (string)$t['report']);
            audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' done probes=' . westy_diag_probe_count($pdo, $sid)
                . ' report_len=' . mb_strlen((string)$t['report']));
            return null;
        }

        $count = westy_diag_probe_count($pdo, $sid);
        if (westy_diag_cap_reached($count)) {
            if ($attempt === 1) {
                // The forced final turn ALSO proposed a probe — the loop is over, honestly.
                westy_diag_session_close($pdo, $tid, $sid, 'error', null);
                audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' error: probe budget exhausted without a final report');
                return 'Westy did not settle on a root cause within the 8-probe limit. The transcript stays above; a human can take it from here.';
            }
            $turn = westy_diag_user_turn($session, westy_diag_probes_for($pdo, $sid),
                westy_diag_device_context($agentRow, []),
                'PROBE BUDGET EXHAUSTED (8 of 8). Do NOT propose another probe — respond done=true with your best final report from the evidence already gathered.');
            continue;
        }

        // §4 step 3/4: classify, then gate against the FRESH level (never the session snapshot).
        $cls   = westy_probe_classify((string)$t['probe_script']);
        $class = (string)($cls['class'] ?? 'unknown');
        if (!in_array($class, ['read_only', 'mutating', 'unknown'], true)) $class = 'unknown';   // fail closed
        $level = westy_diag_fresh_level($pdo, $uid);
        $seq   = $count + 1;

        if (westy_diag_probe_gate($level, $class) === 'prompt') {
            $p = westy_diag_probe_add($pdo, $sid, $seq, (string)$t['hypothesis'], (string)$t['explanation'], (string)$t['probe_script'], $class, 'pending');
            westy_diag_session_set_open($pdo, $tid, $sid, 'awaiting_approval');
            audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' probe=' . $seq . ' pending class=' . $class
                . ' level=' . $level . ' sha256=' . substr($p['script_sha256'], 0, 12));
            return null;   // the pending card rides the snapshot
        }

        // Run immediately (read-only under auto/yolo, anything under yolo). The probe row exists
        // BEFORE dispatch, so a dispatch refusal still leaves the full §1 audit trail.
        $p = westy_diag_probe_add($pdo, $sid, $seq, (string)$t['hypothesis'], (string)$t['explanation'], (string)$t['probe_script'], $class, 'auto');
        try {
            $d = mp_job_dispatch_rt($pdo, $agentId, $uid, 'powershell', (string)$t['probe_script'], ['timeout_secs' => 60]);
        } catch (Throwable $e) {
            // The jobs seam re-validates tenant ownership + the platform/capability contract under
            // lock and throws on refusal — that must never become a silent retry here.
            westy_diag_session_close($pdo, $tid, $sid, 'error', null);
            audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' error: probe dispatch failed/refused');
            return 'The device refused the probe (it may have gone offline or changed hands). The session was closed.';
        }
        westy_diag_probe_attach_job($pdo, $p['id'], (int)$d['job_id']);
        // §3: every execution is audit-logged WITH the level in force at this exact probe; the job
        // itself also appears in the device's normal job history with created_by = this user (§7).
        audit($uid, $agentId, 'assistant_diag_exec', 'session=' . $sid . ' probe=' . $seq . ' job=' . (int)$d['job_id']
            . ' class=' . $class . ' level=' . $level . ' via=' . (string)$d['path']
            . ' sha256=' . substr($p['script_sha256'], 0, 12));
        return null;
    }

    // Unreachable by construction (both attempts return); if the loop is ever edited to fall
    // through, the session still fails closed instead of hanging 'active' forever.
    westy_diag_session_close($pdo, $tid, $sid, 'error', null);
    return 'The session hit an internal error and was closed.';
}

/* ── Actions ─────────────────────────────────────────────────────────────────────────────────── */

$action = (string)($_POST['action'] ?? '');

switch ($action) {

case 'start':
    $agentId = (int)($_POST['agent_id'] ?? 0);
    $problem = trim((string)($_POST['problem'] ?? ''));
    if ($agentId <= 0) json_err('Pick a device.', 400);
    if ($problem === '') json_err('Describe the problem first.', 400);
    if (mb_strlen($problem) > 2000) json_err('Keep the problem under 2000 characters.', 400);

    // §4 step 1 device validation: tenant scope, Windows + the PowerShell capability (the jobs
    // contract's own check), and LIVE presence — the loop works a live device only.
    $agent = diag_load_agent($pdo, $tid, $agentId);
    if (!$agent) json_err('That device is not in your scope.', 404);
    $dec = mp_agent_job_decision($agent, 'powershell');
    if (empty($dec['ok'])) json_err(diag_device_reason((string)$dec['reason']), 422);
    if (!rt_agent_online($agentId, $tid)) {
        json_err('That device is offline — Westy can only work a live device.', 409);
    }

    // Budget check BEFORE the session row exists: a start always spends a provider turn, and a
    // 429 here leaves nothing behind — no orphaned 'active' session the UI never learned about.
    // diag_advance re-checks per attempt; checks never consume budget.
    if (!diag_rate_ok($uid)) {
        json_err('Westy needs a breather — the assistant rate limit is reached. Try again a little later.', 429);
    }

    $level = westy_diag_fresh_level($pdo, $uid);
    $sid   = westy_diag_session_create($pdo, $tid, $uid, $agentId, $problem, $level);
    // §3: every session start records the level in force (the yolo row is the mandatory one).
    audit($uid, $agentId, 'assistant_diag_start', 'session=' . $sid . ' level=' . $level);

    $err = diag_advance($pdo, $tid, $uid,
        westy_diag_session_get($pdo, $tid, $sid) ?: ['id' => $sid, 'agent_id' => $agentId, 'problem' => $problem],
        $agent, null);
    diag_snapshot($pdo, $tid, $uid, $sid, $err);
    break;

case 'poll':
    $session = diag_owned_session($pdo, $tid, (int)($_POST['session_id'] ?? 0), $uid, $role);
    $sid     = (int)$session['id'];
    $agentId = (int)$session['agent_id'];
    $status  = (string)$session['status'];

    if (in_array($status, ['done', 'aborted', 'error'], true) || $status === 'awaiting_approval') {
        diag_snapshot($pdo, $tid, $uid, $sid, null);   // terminal or waiting on the human
    }

    // status 'active': a probe is either executing (poll its job) or a prior turn was interrupted
    // between ingest and advance (resume from the transcript — it is the source of truth).
    $exec = westy_diag_probe_executing($pdo, $sid);
    if ($exec) {
        $job = westy_diag_job_for_probe($pdo, (int)$exec['job_id'], $agentId);
        if (!$job) {
            westy_diag_session_close($pdo, $tid, $sid, 'error', null);
            audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' error: probe job row missing');
            diag_snapshot($pdo, $tid, $uid, $sid, 'The probe\'s job row vanished — the session was closed. Start a new one.');
        }
        if (!westy_diag_terminal_status((string)$job['status'])) {
            diag_snapshot($pdo, $tid, $uid, $sid, null);   // still queued/running
        }
        // §4 step 6: terminal job → ingest the 8 KB excerpt. A non-'done' ending is prefixed into
        // the transcript so the model reasons over what ACTUALLY happened, never over assumed output.
        $body = (string)($job['output'] ?? '');
        if ((string)$job['status'] !== 'done') {
            $body = '[job status: ' . (string)$job['status']
                  . ($job['exit_code'] !== null ? ', exit code ' . (int)$job['exit_code'] : '') . "]\n" . $body;
        }
        westy_diag_probe_store_result($pdo, (int)$exec['id'], westy_diag_excerpt($body));
        $agent = diag_load_agent($pdo, $tid, $agentId) ?: ['id' => $agentId];
        $err   = diag_advance($pdo, $tid, $uid, $session, $agent, null);
        diag_snapshot($pdo, $tid, $uid, $sid, $err);
    }

    $probes = westy_diag_probes_for($pdo, $sid);
    $last   = $probes ? $probes[count($probes) - 1] : null;
    $resumable = ($last === null)   // start's first turn never completed
        || (in_array((string)$last['decision'], ['auto', 'approved'], true) && ($last['result_excerpt'] ?? null) !== null);
    if (!$resumable) {
        westy_diag_session_close($pdo, $tid, $sid, 'error', null);
        audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' error: inconsistent session state');
        diag_snapshot($pdo, $tid, $uid, $sid, 'The session state was inconsistent and was closed. Start a new session.');
    }
    $agent = diag_load_agent($pdo, $tid, $agentId) ?: ['id' => $agentId];
    $err   = diag_advance($pdo, $tid, $uid, $session, $agent,
        $last === null ? null : 'Continuing after an interrupted turn — the transcript above is complete; take the next step.');
    diag_snapshot($pdo, $tid, $uid, $sid, $err);
    break;

case 'approve':
    $session = diag_owned_session($pdo, $tid, (int)($_POST['session_id'] ?? 0), $uid, $role);
    $sid     = (int)$session['id'];
    $agentId = (int)$session['agent_id'];
    $probeId = (int)($_POST['probe_id'] ?? 0);
    $sha     = strtolower(trim((string)($_POST['script_sha256'] ?? '')));
    if ((string)$session['status'] !== 'awaiting_approval') {
        json_err('Nothing is waiting for approval in this session.', 409);
    }
    $probe = westy_diag_probe_pending($pdo, $sid);
    if (!$probe || (int)$probe['id'] !== $probeId) {
        json_err('That probe is no longer waiting for approval — reload the session.', 409);
    }
    // §4 step 4: the decision binds the EXACT script hash. The card's hash must match the stored
    // hash, and the stored hash must still be the hash of the stored body (tamper evidence) — a
    // mutated script matches nothing and cannot be approved.
    $stored = strtolower((string)$probe['script_sha256']);
    if (preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1 || !hash_equals($stored, $sha)) {
        json_err('The script changed since this card was shown — reload the session and review the current script before approving.', 409);
    }
    if (!hash_equals($stored, hash('sha256', (string)$probe['script']))) {
        audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' approve refused: stored script failed its hash check');
        json_err('The stored script failed its integrity check. Abort this session and start a new one.', 409);
    }
    if (!westy_diag_probe_decide($pdo, $probeId, $sid, 'approved', $stored)) {
        json_err('That probe was already decided — reload the session.', 409);
    }
    westy_diag_session_set_open($pdo, $tid, $sid, 'active');

    $level = westy_diag_fresh_level($pdo, $uid);   // §3: fresh at every probe execution
    try {
        $d = mp_job_dispatch_rt($pdo, $agentId, $uid, 'powershell', (string)$probe['script'], ['timeout_secs' => 60]);
    } catch (Throwable $e) {
        westy_diag_session_close($pdo, $tid, $sid, 'error', null);
        audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' error: approved probe dispatch failed/refused');
        diag_snapshot($pdo, $tid, $uid, $sid, 'The device refused the approved probe (offline or changed hands). The session was closed.');
    }
    westy_diag_probe_attach_job($pdo, $probeId, (int)$d['job_id']);
    audit($uid, $agentId, 'assistant_diag_exec', 'session=' . $sid . ' probe=' . (int)$probe['seq']
        . ' job=' . (int)$d['job_id'] . ' class=' . (string)$probe['class'] . ' level=' . $level
        . ' approved=1 via=' . (string)$d['path'] . ' sha256=' . substr($stored, 0, 12));
    diag_snapshot($pdo, $tid, $uid, $sid, null);
    break;

case 'deny':
    $session = diag_owned_session($pdo, $tid, (int)($_POST['session_id'] ?? 0), $uid, $role);
    $sid     = (int)$session['id'];
    $agentId = (int)$session['agent_id'];
    $probeId = (int)($_POST['probe_id'] ?? 0);
    if ((string)$session['status'] !== 'awaiting_approval') {
        json_err('Nothing is waiting for approval in this session.', 409);
    }
    $probe = westy_diag_probe_pending($pdo, $sid);
    if (!$probe || (int)$probe['id'] !== $probeId) {
        json_err('That probe is no longer waiting for approval — reload the session.', 409);
    }
    // Deny re-validates the same integrity as approve (§4 step 4: each decision re-validates the
    // hash) — a decision must never be recorded against a body that failed its own hash.
    $stored = strtolower((string)$probe['script_sha256']);
    if (!hash_equals($stored, hash('sha256', (string)$probe['script']))) {
        audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' deny refused: stored script failed its hash check');
        json_err('The stored script failed its integrity check. Abort this session and start a new one.', 409);
    }
    if (!westy_diag_probe_decide($pdo, $probeId, $sid, 'denied', $stored)) {
        json_err('That probe was already decided — reload the session.', 409);
    }
    westy_diag_session_set_open($pdo, $tid, $sid, 'active');
    // The probes table is the durable decision record (spec §1); the loop continues with the
    // denial narrated, so the model proposes something else or concludes. The provider turn is
    // the rate-counted row — deny itself never consumes budget before it.
    $agent = diag_load_agent($pdo, $tid, $agentId) ?: ['id' => $agentId];
    $err   = diag_advance($pdo, $tid, $uid, $session, $agent,
        'The technician DENIED that probe script — do not propose it again. Propose a different probe (read-only preferred), or finish with done=true and your report.');
    diag_snapshot($pdo, $tid, $uid, $sid, $err);
    break;

case 'abort':
    // §7: any participant can abort. It is the kill switch — never rate-limited, never gated on
    // the provider. Pending probes are cancelled; a running job finishes and is honestly ignored.
    $session = diag_owned_session($pdo, $tid, (int)($_POST['session_id'] ?? 0), $uid, $role);
    $sid     = (int)$session['id'];
    if (!in_array((string)$session['status'], ['active', 'awaiting_approval'], true)) {
        json_err('This session is already closed.', 409);
    }
    $inFlight  = westy_diag_probe_executing($pdo, $sid);
    $cancelled = westy_diag_probe_cancel_pending($pdo, $sid);
    westy_diag_session_close($pdo, $tid, $sid, 'aborted', null);
    audit($uid, (int)$session['agent_id'], 'assistant_diag_abort',
        'session=' . $sid . ' cancelled_pending=' . $cancelled . ' in_flight=' . ($inFlight ? 1 : 0));
    diag_snapshot($pdo, $tid, $uid, $sid,
        $inFlight ? 'Session aborted. A probe was already running on the device — it finished (or will finish) and its result is ignored.' : null);
    break;

case 'followup':
    // Follow-up Q&A on a CLOSED session (spec §10): an answer from the session's own evidence —
    // problem, probe transcript, report, prior Q&A — never a new probe (the follow-up schema has
    // no probe_script field). The session is never re-opened and a provider failure never scars
    // it: the error rides the snapshot and the session stays 'done'.
    $session = diag_owned_session($pdo, $tid, (int)($_POST['session_id'] ?? 0), $uid, $role);
    $sid     = (int)$session['id'];
    $agentId = (int)$session['agent_id'];
    if ((string)$session['status'] !== 'done') {
        json_err('Follow-ups open once the session finishes with its report.', 409);
    }
    if (!westy_diag_followups_available($pdo)) {
        json_err('Follow-ups are not enabled on this Milepost installation yet.', 503);
    }
    $question = trim((string)($_POST['question'] ?? ''));
    if ($question === '') json_err('Ask a question first.', 400);
    if (mb_strlen($question) > WESTY_DIAG_FOLLOWUP_QUESTION_CHARS) {
        json_err('Keep the question under ' . WESTY_DIAG_FOLLOWUP_QUESTION_CHARS . ' characters.', 400);
    }
    $prior = westy_diag_followups_for($pdo, $sid);
    if (count($prior) >= WESTY_DIAG_MAX_FOLLOWUPS) {
        json_err('This session has used its follow-up budget — start a new diagnostic session on the device instead.', 422);
    }
    // A follow-up is a PROVIDER TURN: it spends the shared per-user assistant budget exactly like
    // a chat or diag turn, and its rate-counted audit row is written only when the call happens.
    if (!diag_rate_ok($uid)) {
        json_err('Westy needs a breather — the assistant rate limit is reached. Try again a little later.', 429);
    }

    $agent = diag_load_agent($pdo, $tid, $agentId) ?: ['id' => $agentId];
    $turn  = westy_diag_followup_turn(
        $session, westy_diag_probes_for($pdo, $sid), $prior,
        westy_diag_device_context($agent, diag_agent_alerts($pdo, $agentId)), $question);
    $r = ai_provider_complete(westy_diag_followup_system_prompt(), $turn, westy_diag_followup_schema(), ai_resolve_selection([]));
    if (empty($r['ok'])) {
        $why = mp_westy_failure_scrub_detail(trim((string)($r['error'] ?? '')) !== '' ? (string)$r['error'] : 'Provider call failed.');
        audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' followup error: ' . mb_substr($why, 0, 300));
        diag_snapshot($pdo, $tid, $uid, $sid, 'Westy is unavailable right now — the session is untouched; ask again in a minute.');
    }
    $norm = westy_diag_followup_normalize($r['data'] ?? null);
    if (empty($norm['ok'])) {
        audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' followup error: malformed answer (' . mb_substr((string)$norm['error'], 0, 200) . ')');
        diag_snapshot($pdo, $tid, $uid, $sid, 'Westy returned something unusable — the session is untouched; ask again in a minute.');
    }

    // The ledger insert is the point of no return. seq = count+1 under the UNIQUE(session_id, seq)
    // key: a double-submit races into a loud 409 here, never a doubled provider charge.
    try {
        $fid = westy_diag_followup_add($pdo, $sid, count($prior) + 1, $question, (string)$norm['answer']);
    } catch (Throwable $e) {
        json_err('That follow-up was already recorded by a parallel ask — reload the session.', 409);
    }
    audit($uid, $agentId, 'assistant_diag', 'session=' . $sid . ' followup=' . (count($prior) + 1)
        . ' id=' . $fid . ' q_len=' . mb_strlen($question) . ' a_len=' . mb_strlen((string)$norm['answer']));
    diag_snapshot($pdo, $tid, $uid, $sid, null);
    break;

default:
    json_err('Unknown action.', 400);
}
