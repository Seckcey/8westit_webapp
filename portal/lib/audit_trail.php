<?php
/**
 * Milepost — Phase 6.3 slice: audit-trail review (READ-ONLY, PURE).
 *
 * Pure helpers for the fleet-wide audit-trail page/export: strict filter sanitation and row
 * normalization (label joins). PURE on purpose — no db(), no cfg(), no bootstrap — so the hermetic
 * suite proves the whitelisting and the labeling without a database.
 *
 * FAIL-CLOSED FILTERS: a filter value that does not match its strict shape is DROPPED (null), never
 * passed through — a crafted `action` can never reach SQL text (values are bound anyway; this keeps
 * even the bound value shape-sane) and an out-of-whitelist window falls back to the default.
 *
 * HONESTY: an unknown user/agent id is labeled `user #N` / `agent #N` — never blanked (the event
 * happened; the actor row may be gone) and never guessed. A NULL user is the system itself.
 * This slice REVIEWS the existing audit_log and changes nothing: it must never gain a write,
 * a retention action, or a redaction surface without its own reviewed slice.
 */
declare(strict_types=1);

const MP_AUDIT_DAYS_ALLOWED = [1, 7, 30, 90];
const MP_AUDIT_PAGE_LIMIT   = 500;
const MP_AUDIT_EXPORT_LIMIT = 10000;

/**
 * Sanitize the GET filters. Returns ['days'=>int, 'action'=>?string, 'user_id'=>?int, 'agent_id'=>?int].
 */
function mp_audit_filters(array $q): array
{
    $days = 7;
    if (isset($q['days']) && in_array((int)$q['days'], MP_AUDIT_DAYS_ALLOWED, true)) {
        $days = (int)$q['days'];
    }

    $action = null;
    if (isset($q['action']) && is_string($q['action'])) {
        $a = trim($q['action']);
        if ($a !== '' && preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $a) === 1) $action = $a;
    }

    $userId = null;
    if (isset($q['user_id']) && (string)(int)$q['user_id'] === (string)$q['user_id'] && (int)$q['user_id'] > 0) {
        $userId = (int)$q['user_id'];
    }

    $agentId = null;
    if (isset($q['agent_id']) && (string)(int)$q['agent_id'] === (string)$q['agent_id'] && (int)$q['agent_id'] > 0) {
        $agentId = (int)$q['agent_id'];
    }

    return ['days' => $days, 'action' => $action, 'user_id' => $userId, 'agent_id' => $agentId];
}

/**
 * Normalize audit rows for rendering/CSV: join labels, keep order, tolerate malformed rows.
 *
 * @param array $rows       audit_log rows: id, user_id, agent_id, action, detail, ip, created_at
 * @param array $usersById  user_id => username (string)
 * @param array $agentsById agent_id => label (display_name or hostname)
 * @return array rows of ['ts','user','agent','action','detail','ip']
 */
function mp_audit_normalize(array $rows, array $usersById, array $agentsById): array
{
    $out = [];
    foreach ($rows as $r) {
        if (!is_array($r)) continue;

        $uid = isset($r['user_id']) && $r['user_id'] !== null ? (int)$r['user_id'] : null;
        if ($uid === null || $uid === 0) {
            $user = 'system';
        } elseif (isset($usersById[$uid]) && trim((string)$usersById[$uid]) !== '') {
            $user = (string)$usersById[$uid];
        } else {
            $user = 'user #' . $uid;   // actor row gone — the event still happened; never blank it
        }

        $aid = isset($r['agent_id']) && $r['agent_id'] !== null ? (int)$r['agent_id'] : null;
        if ($aid === null || $aid === 0) {
            $agent = '';
        } elseif (isset($agentsById[$aid]) && trim((string)$agentsById[$aid]) !== '') {
            $agent = (string)$agentsById[$aid];
        } else {
            $agent = 'agent #' . $aid;
        }

        $out[] = [
            'ts'     => (string)($r['created_at'] ?? ''),
            'user'   => $user,
            'agent'  => $agent,
            'action' => (string)($r['action'] ?? ''),
            'detail' => (string)($r['detail'] ?? ''),
            'ip'     => (string)($r['ip'] ?? ''),
        ];
    }
    return $out;
}

/**
 * Computer names for the audit pages: the viewer's own workspace only (Frankie, 2026-11-11).
 *
 * The audit rows are already limited to the viewer's workspace, but a row can point at a computer
 * that belongs to another one (a computer that moved, or a stale id). Reading every computer's name
 * to label those rows put another workspace's computer names on this page. With this read such a row
 * shows as "agent #N": the event is still listed, the other workspace's name never is. Archived
 * computers of this workspace are still named, because audit history refers to them.
 *
 * `agents` carries its own tenant_id and is not one of the seam's scoped tables, so the predicate is
 * written here and bound.
 *
 * @return array<int, string> agent id => display name or host name
 */
function mp_audit_agent_labels(PDO $pdo, int $tenantId): array
{
    if ($tenantId <= 0) return [];
    $st = $pdo->prepare('SELECT id, hostname, display_name FROM agents WHERE tenant_id = ?');
    $st->execute([$tenantId]);
    $labels = [];
    foreach ($st->fetchAll() as $r) {
        $labels[(int)$r['id']] = (string)($r['display_name'] ?: $r['hostname']);
    }
    return $labels;
}
