<?php
/**
 * Milepost — Phase 5 (Tier B): read-only activity Timeline for one device (the Workspace Timeline tab).
 *
 *   GET agent_timeline.php?id=<agent>[&limit=30][&before=<cursor>]
 *
 * Merges four IMMUTABLE event sources for the agent — jobs, alerts, automation_runs, and a KEEP-LIST of
 * audit_log actions — newest-first. Quick-action jobs fold into their `jobs` row via jobs.tool_action_id
 * (no duplicate line). Read-only: no mutation, no CSRF (GET). Session-authed, internal roles only.
 *
 * Phase 1.6: the row→event mapping, merge/sort, and cursor/rank helpers now live in the shared, pure,
 * unit-tested lib/activity_events.php (the "one event model"). This endpoint owns only auth, the
 * leak-safe SQL (explicit SELECT column lists), and pagination — output is byte-identical to before.
 *
 * LEAK POLICY (load-bearing): explicit SELECT column lists only — NEVER jobs.payload/output,
 * tool_actions.payload_tmpl, tool_invocations.params_json/reason, alert_deliveries.target, audit_log.ip,
 * raw audit_log.detail, auth_token_hash, rustdesk_pass, or any secret. Titles/details are built ONLY
 * from safe, server-derived fields; audit rows are formatted per-action (never the raw detail string).
 *
 * PAGINATION: a composite OPAQUE cursor (ts | source_rank | id) — base64url of "ts|rank|id" — so a
 * same-second collision across sources neither drops nor duplicates an event. Ordered by
 * (ts DESC, source_rank DESC, id DESC). Each source fetches page+1 with a rank-aware boundary; results
 * merge/sort in PHP and slice to the page. alerts.id is BIGINT, so ids are handled as strings.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/activity_events.php';
require_once __DIR__ . '/../lib/native_management.php';
enforce_https();

$u = current_user();
if (!$u) json_err('Unauthorized', 401);
if (!in_array($u['role'] ?? '', ['admin', 'tech'], true)) json_err('Forbidden', 403);   // internal only

$id = (int)($_GET['id'] ?? 0);
// Ownership, not existence — see agent_jobs.php. Through the seam via `clients`, so T-2 scopes it.
$st = tenant_prepare(db(), 'SELECT a.id FROM agents a JOIN clients c ON c.id = a.client_id AND c.tenant_id = ? WHERE a.id=? AND a.is_archived=0');
$st->execute([tenant_require(), $id]);
if (!$st->fetch()) json_err('Not found', 404);   // 404 (not 403) for missing/archived

$limit = (int)($_GET['limit'] ?? 30);
$limit = max(25, min(50, $limit));               // clamp 25..50 (default 30)

$cursor = null;
if (isset($_GET['before']) && $_GET['before'] !== '') {
    $cursor = mp_event_cursor_parse((string)$_GET['before']);
    if ($cursor === null) json_err('Invalid cursor', 400);   // generic — never reflects the token
}

/** Rank-aware keyset boundary for one source (ts/id column names are hard-coded, never user input). */
function tl_boundary(string $tsCol, string $idCol, ?array $cur, int $rank): array
{
    if ($cur === null) return ['', []];
    if ($rank > $cur['rank'])  return [" AND $tsCol < ?", [$cur['ts']]];
    if ($rank === $cur['rank']) return [" AND ($tsCol < ? OR ($tsCol = ? AND $idCol < ?))", [$cur['ts'], $cur['ts'], $cur['id']]];
    return [" AND $tsCol <= ?", [$cur['ts']]];   // rank < cursor rank
}

$fetch = $limit + 1;   // page+1 per source so has_more is exact
$events = [];

/* ── Source 1: jobs (rank 40). Quick actions fold in via tool_actions.display_name. ── */
try {
    [$bw, $bp] = tl_boundary('j.created_at', 'j.id', $cursor, MP_EVENT_RANK['jobs']);
    $nativeVisibility = mp_native_job_visibility_sql('j');
    $runHistory = script_runs_history_filter(db(), 'j');
    $runVisibility = $runHistory['sql'];
    $q = tenant_prepare(db(), "SELECT j.id, j.job_type, j.status, j.exit_code, j.created_at, j.created_by,
                j.tool_action_id, t.display_name AS action_name, u.username AS au, u.full_name AS an
           FROM jobs j
           LEFT JOIN tool_actions t ON t.id = j.tool_action_id AND (t.tenant_id IS NULL OR t.tenant_id = ?)
           LEFT JOIN users u ON u.id = j.created_by AND u.tenant_id = ?
          WHERE j.agent_id = ? AND $nativeVisibility AND $runVisibility$bw
          ORDER BY j.created_at DESC, j.id DESC LIMIT $fetch"
    );
    $q->execute(array_merge([tenant_require(), tenant_require(), $id], $runHistory['params'], $bp));
    foreach ($q->fetchAll() as $r) $events[] = mp_event_from_job($r);
} catch (Throwable $e) { /* pre-migration tolerance — skip source */ }

/* ── Source 2: alerts (rank 30). alerts.message is server-built; never alert_deliveries. ── */
try {
    [$bw, $bp] = tl_boundary('opened_at', 'id', $cursor, MP_EVENT_RANK['alerts']);
    $q = db()->prepare(
        "SELECT id, rule_key, severity, status, message, opened_at
           FROM alerts WHERE agent_id = ?$bw
          ORDER BY opened_at DESC, id DESC LIMIT $fetch"
    );
    $q->execute(array_merge([$id], $bp));
    foreach ($q->fetchAll() as $r) $events[] = mp_event_from_alert($r);
} catch (Throwable $e) { /* skip */ }

/* ── Source 3: automation_runs (rank 20) — self-healing. ── */
try {
    [$bw, $bp] = tl_boundary('ar.created_at', 'ar.id', $cursor, MP_EVENT_RANK['automation']);
    $q = tenant_prepare(db(), "SELECT ar.id, ar.alert_id, ar.job_id, ar.created_at, am.name AS aname
           FROM automation_runs ar LEFT JOIN automations am ON am.id = ar.automation_id AND am.tenant_id = ?
          WHERE ar.agent_id = ?$bw
          ORDER BY ar.created_at DESC, ar.id DESC LIMIT $fetch"
    );
    $q->execute(array_merge([tenant_require(), $id], $bp));
    foreach ($q->fetchAll() as $r) $events[] = mp_event_from_automation_run($r);
} catch (Throwable $e) { /* skip */ }

/* ── Source 4: audit_log KEEP-LIST (rank 10). Per-action safe formatting; NEVER raw detail/ip. ── */
try {
    $keep = MP_EVENT_AUDIT_KEEP;
    $in   = implode(',', array_fill(0, count($keep), '?'));
    [$bw, $bp] = tl_boundary('a.created_at', 'a.id', $cursor, MP_EVENT_RANK['audit']);
    $q = tenant_prepare(db(), "SELECT a.id, a.action, a.detail, a.created_at, a.user_id, u.username AS au, u.full_name AS an
           FROM audit_log a LEFT JOIN users u ON u.id = a.user_id AND u.tenant_id = ?
          WHERE a.agent_id = ? AND a.action IN ($in)$bw
          ORDER BY a.created_at DESC, a.id DESC LIMIT $fetch"
    );
    $q->execute(array_merge([tenant_require(), $id], $keep, $bp));
    foreach ($q->fetchAll() as $r) $events[] = mp_event_from_audit($r);
} catch (Throwable $e) { /* skip */ }

/* ── Merge / sort DESC by (epoch, source_rank, id) / slice ── */
$events = mp_events_merge($events);

$hasMore = count($events) > $limit;
$page = array_slice($events, 0, $limit);
$nextBefore = ($hasMore && $page) ? end($page)['cursor'] : null;

/* Emit ONLY the safe, section-13 fields (drop the internal _rank/_id sort keys). */
$out = array_map('mp_event_public', $page);

json_out(['ok' => true, 'id' => $id, 'events' => $out, 'next_before' => $nextBefore, 'has_more' => $hasMore]);
