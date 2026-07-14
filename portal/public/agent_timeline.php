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
enforce_https();

$u = current_user();
if (!$u) json_err('Unauthorized', 401);
if (!in_array($u['role'] ?? '', ['admin', 'tech'], true)) json_err('Forbidden', 403);   // internal only

$id = (int)($_GET['id'] ?? 0);
$st = db()->prepare('SELECT id FROM agents WHERE id=? AND is_archived=0');
$st->execute([$id]);
if (!$st->fetch()) json_err('Not found', 404);   // 404 (not 403) for missing/archived

$limit = (int)($_GET['limit'] ?? 30);
$limit = max(25, min(50, $limit));               // clamp 25..50 (default 30)

/* Fixed source ranks (tie-break within the same second). Literal map — the cursor validator only
   accepts a rank from this exact value set. */
const TL_RANK = ['jobs' => 40, 'alerts' => 30, 'automation' => 20, 'audit' => 10];

/* ── Opaque cursor helpers ─────────────────────────────────────────────────────────────────────── */
function tl_b64url_encode(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function tl_cursor_make(string $ts, int $rank, string $idNum): string { return tl_b64url_encode("$ts|$rank|$idNum"); }

/** Parse+validate a cursor token. Returns ['ts','rank','id'] or null (malformed — caller 400s, no echo). */
function tl_cursor_parse(string $token): ?array
{
    if ($token === '' || !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $token)) return null;
    $dec = base64_decode(strtr($token, '-_', '+/'), true);
    if ($dec === false) return null;
    $p = explode('|', $dec);
    if (count($p) !== 3) return null;
    [$ts, $rank, $idNum] = $p;
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $ts)) return null;   // strict UTC DATETIME
    if (!preg_match('/^-?\d{1,3}$/', $rank) || !in_array((int)$rank, array_values(TL_RANK), true)) return null;
    if (!preg_match('/^\d{1,20}$/', $idNum)) return null;                            // 64-bit-safe (alerts.id BIGINT)
    return ['ts' => $ts, 'rank' => (int)$rank, 'id' => $idNum];
}

$cursor = null;
if (isset($_GET['before']) && $_GET['before'] !== '') {
    $cursor = tl_cursor_parse((string)$_GET['before']);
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

/** Numeric-string compare (BIGINT-safe) — DESC sort of ids within one source. */
function tl_numcmp(string $a, string $b): int
{
    $a = ltrim($a, '0') ?: '0'; $b = ltrim($b, '0') ?: '0';
    if (strlen($a) !== strlen($b)) return strlen($a) <=> strlen($b);
    return strcmp($a, $b);
}

$fetch = $limit + 1;   // page+1 per source so has_more is exact
$events = [];

/* Friendly, safe labels for job_type (never expose payload). */
$JOB_LABEL = [
    'powershell' => 'PowerShell command', 'cmd' => 'CMD command', 'restart' => 'Restart computer',
    'message' => 'Message', 'rustdesk_refresh' => 'Repair remote-access credentials',
    'patch_scan' => 'Windows Update scan', 'patch_install' => 'Install updates',
    'patch_rollback' => 'Roll back updates', 'winget_scan' => 'App-update scan',
    'winget_install' => 'Upgrade apps', 'rustdesk_update' => 'RustDesk client update',
];
$JOB_SEV = ['error' => 'critical', 'expired' => 'critical', 'done' => 'ok', 'queued' => 'info', 'running' => 'info'];

/* ── Source 1: jobs (rank 40). Quick actions fold in via tool_actions.display_name. ── */
try {
    [$bw, $bp] = tl_boundary('j.created_at', 'j.id', $cursor, TL_RANK['jobs']);
    $q = db()->prepare(
        "SELECT j.id, j.job_type, j.status, j.exit_code, j.created_at, j.created_by,
                j.tool_action_id, t.display_name AS action_name, u.username AS au, u.full_name AS an
           FROM jobs j
           LEFT JOIN tool_actions t ON t.id = j.tool_action_id
           LEFT JOIN users u ON u.id = j.created_by
          WHERE j.agent_id = ?$bw
          ORDER BY j.created_at DESC, j.id DESC LIMIT $fetch"
    );
    $q->execute(array_merge([$id], $bp));
    foreach ($q->fetchAll() as $r) {
        $ts = (string)$r['created_at'];
        $exit = $r['exit_code'] !== null ? (int)$r['exit_code'] : null;
        $status = (string)$r['status'];
        $detail = ucfirst($status) . ($exit !== null ? ' · exit ' . $exit : '');
        $actor = $r['an'] !== null && $r['an'] !== '' ? (string)$r['an']
               : ($r['au'] !== null ? (string)$r['au'] : ($r['created_by'] === null ? 'System' : null));
        $isQa = $r['action_name'] !== null && $r['action_name'] !== '';
        $events[] = [
            'ts' => $ts, 'epoch' => strtotime($ts . ' UTC'), 'source' => 'jobs',
            'type' => $isQa ? 'quick_action' : 'command',
            'title' => $isQa ? (string)$r['action_name'] : ($JOB_LABEL[$r['job_type']] ?? (string)$r['job_type']),
            'detail' => $detail, 'severity' => $JOB_SEV[$status] ?? 'info', 'status' => $status,
            'actor' => $actor, 'icon' => $isQa ? 'action' : 'job',
            'job_id' => (int)$r['id'], 'alert_id' => null,
            'cursor' => tl_cursor_make($ts, TL_RANK['jobs'], (string)$r['id']),
            '_rank' => TL_RANK['jobs'], '_id' => (string)$r['id'],
        ];
    }
} catch (Throwable $e) { /* pre-migration tolerance — skip source */ }

/* ── Source 2: alerts (rank 30). alerts.message is server-built; never alert_deliveries. ── */
try {
    [$bw, $bp] = tl_boundary('opened_at', 'id', $cursor, TL_RANK['alerts']);
    $q = db()->prepare(
        "SELECT id, rule_key, severity, status, message, opened_at
           FROM alerts WHERE agent_id = ?$bw
          ORDER BY opened_at DESC, id DESC LIMIT $fetch"
    );
    $q->execute(array_merge([$id], $bp));
    foreach ($q->fetchAll() as $r) {
        $ts = (string)$r['opened_at'];
        $sev = (string)$r['severity']; if (!in_array($sev, ['info', 'warning', 'critical'], true)) $sev = 'warning';
        $events[] = [
            'ts' => $ts, 'epoch' => strtotime($ts . ' UTC'), 'source' => 'alerts', 'type' => 'alert',
            'title' => 'Alert: ' . (string)$r['rule_key'],
            'detail' => (string)$r['message'], 'severity' => $sev, 'status' => (string)$r['status'],
            'actor' => null, 'icon' => 'alert', 'job_id' => null, 'alert_id' => (string)$r['id'],
            'cursor' => tl_cursor_make($ts, TL_RANK['alerts'], (string)$r['id']),
            '_rank' => TL_RANK['alerts'], '_id' => (string)$r['id'],
        ];
    }
} catch (Throwable $e) { /* skip */ }

/* ── Source 3: automation_runs (rank 20) — self-healing. ── */
try {
    [$bw, $bp] = tl_boundary('ar.created_at', 'ar.id', $cursor, TL_RANK['automation']);
    $q = db()->prepare(
        "SELECT ar.id, ar.alert_id, ar.job_id, ar.created_at, am.name AS aname
           FROM automation_runs ar LEFT JOIN automations am ON am.id = ar.automation_id
          WHERE ar.agent_id = ?$bw
          ORDER BY ar.created_at DESC, ar.id DESC LIMIT $fetch"
    );
    $q->execute(array_merge([$id], $bp));
    foreach ($q->fetchAll() as $r) {
        $ts = (string)$r['created_at'];
        $name = ($r['aname'] !== null && $r['aname'] !== '') ? (string)$r['aname'] : 'automation';
        $events[] = [
            'ts' => $ts, 'epoch' => strtotime($ts . ' UTC'), 'source' => 'automation', 'type' => 'self_heal',
            'title' => 'Self-healing: ' . $name, 'detail' => 'Automated self-heal script ran on this device.',
            'severity' => 'info', 'status' => 'ran', 'actor' => 'System', 'icon' => 'automation',
            'job_id' => $r['job_id'] !== null ? (int)$r['job_id'] : null,
            'alert_id' => $r['alert_id'] !== null ? (string)$r['alert_id'] : null,
            'cursor' => tl_cursor_make($ts, TL_RANK['automation'], (string)$r['id']),
            '_rank' => TL_RANK['automation'], '_id' => (string)$r['id'],
        ];
    }
} catch (Throwable $e) { /* skip */ }

/* ── Source 4: audit_log KEEP-LIST (rank 10). Per-action safe formatting; NEVER raw detail/ip. ── */
try {
    $keep = ['update_agent_version', 'archive', 'remote_open', 'enroll', 'agent_update', 'tool_action_denied'];
    $in   = implode(',', array_fill(0, count($keep), '?'));
    [$bw, $bp] = tl_boundary('a.created_at', 'a.id', $cursor, TL_RANK['audit']);
    $q = db()->prepare(
        "SELECT a.id, a.action, a.detail, a.created_at, a.user_id, u.username AS au, u.full_name AS an
           FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
          WHERE a.agent_id = ? AND a.action IN ($in)$bw
          ORDER BY a.created_at DESC, a.id DESC LIMIT $fetch"
    );
    $q->execute(array_merge([$id], $keep, $bp));
    foreach ($q->fetchAll() as $r) {
        $ts = (string)$r['created_at'];
        $action = (string)$r['action'];
        $raw = (string)($r['detail'] ?? '');   // parsed for a token ONLY — never emitted verbatim
        $title = 'Activity'; $detail = ''; $sev = 'info'; $icon = 'audit';
        switch ($action) {
            case 'update_agent_version':
                $title = 'Agent update targeted'; $icon = 'update';
                if (preg_match('/target=([0-9A-Za-z.\-]{1,32})/', $raw, $m)) $detail = 'Target version ' . $m[1];
                break;
            case 'agent_update':
                $title = 'Agent self-update'; $icon = 'update';
                if (preg_match('/variant=([a-z]{1,16})/', $raw, $m)) $detail = 'Variant ' . $m[1];
                break;
            case 'enroll':
                $title = 'Device enrolled'; $icon = 'enroll';
                if (preg_match('/host=([A-Za-z0-9._\-]{1,64})/', $raw, $m)) $detail = 'Host ' . $m[1];
                break;
            case 'archive':
                $title = 'Device archived'; $icon = 'archive'; $sev = 'warning';
                break;
            case 'remote_open':
                $title = 'Remote session opened'; $icon = 'remote';   // RustDesk id intentionally masked
                break;
            case 'tool_action_denied':
                $title = 'Quick action blocked'; $icon = 'denied'; $sev = 'warning';
                if (preg_match('/reason=([a-z_]{1,32})/', $raw, $m)) $detail = 'Reason: ' . $m[1];
                break;
        }
        $actor = ($r['an'] !== null && $r['an'] !== '') ? (string)$r['an']
               : ($r['au'] !== null ? (string)$r['au'] : 'System');
        $events[] = [
            'ts' => $ts, 'epoch' => strtotime($ts . ' UTC'), 'source' => 'audit', 'type' => 'audit:' . $action,
            'title' => $title, 'detail' => $detail, 'severity' => $sev, 'status' => null,
            'actor' => $actor, 'icon' => $icon, 'job_id' => null, 'alert_id' => null,
            'cursor' => tl_cursor_make($ts, TL_RANK['audit'], (string)$r['id']),
            '_rank' => TL_RANK['audit'], '_id' => (string)$r['id'],
        ];
    }
} catch (Throwable $e) { /* skip */ }

/* ── Merge / sort DESC by (epoch, source_rank, id) / slice ── */
usort($events, static function ($a, $b) {
    if ($a['epoch'] !== $b['epoch']) return $b['epoch'] <=> $a['epoch'];
    if ($a['_rank'] !== $b['_rank']) return $b['_rank'] <=> $a['_rank'];
    return tl_numcmp($b['_id'], $a['_id']);
});

$hasMore = count($events) > $limit;
$page = array_slice($events, 0, $limit);
$nextBefore = ($hasMore && $page) ? end($page)['cursor'] : null;

/* Emit ONLY the safe, section-13 fields (drop the internal _rank/_id sort keys). */
$out = array_map(static function ($e) {
    return [
        'ts' => $e['ts'], 'epoch' => (int)$e['epoch'], 'source' => $e['source'], 'type' => $e['type'],
        'title' => $e['title'], 'detail' => $e['detail'], 'severity' => $e['severity'],
        'status' => $e['status'], 'actor' => $e['actor'], 'icon' => $e['icon'],
        'job_id' => $e['job_id'], 'alert_id' => $e['alert_id'], 'cursor' => $e['cursor'],
    ];
}, $page);

json_out(['ok' => true, 'id' => $id, 'events' => $out, 'next_before' => $nextBefore, 'has_more' => $hasMore]);
