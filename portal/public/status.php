<?php
/** JSON: live status for the dashboard grid (session-authed, polled by app.js). */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/realtime.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
enforce_https();
if (!current_user()) json_err('Unauthorized', 401);

// T-7: the grid is tenant-bounded. `agents` carries its own tenant_id (ruling R3) but sits outside
// the closed world, so the predicate is explicit on a raw prepare — the same shape as index.php's
// read, which this endpoint's rows must mirror exactly (the poller repaints index.php's grid).
$st = db()->prepare(
    "SELECT id, tenant_id, os_name, agent_version, last_seen_at, heartbeat_secs, last_user, public_ip,
            capabilities_json, rustdesk_id, rustdesk_status_json,
            CASE WHEN rustdesk_pass IS NOT NULL AND rustdesk_pass <> '' THEN 1 ELSE 0 END
                AS rustdesk_credential_present
       FROM agents WHERE is_archived=0 AND tenant_id=?"
);
$st->execute([tenant_require()]);
$rows = $st->fetchAll();

// ONE batched presence call so the dashboard's online dots reflect the real-time connection
// state, not just the last_seen heuristic. Self-guards: rt_presence() returns [] when the
// real-time backend is disabled / unreachable / times out, and we fall back to agent_is_online.
// (Per-machine cpu/mem live on the agent detail page; the list intentionally stays lean.)
$allIds = array_map(static fn($r) => (int)$r['id'], $rows);
$live = rt_enabled() ? rt_presence($allIds, tenant_effective()) : [];
$remoteReceipts = mp_remote_latest_receipts(db(), tenant_require(), $allIds);

$out = [];
foreach ($rows as $r) {
    $id = (int)$r['id'];
    $p  = $live[$id] ?? null;
    // Online if RT-connected OR recently seen via polling. Real-time presence only ADDS
    // online-ness; it must not demote a polling-online agent (the backend reports
    // {online:false} for every agent that isn't holding a live WebSocket right now).
    $isOnline = ($p !== null && !empty($p['online'])) || agent_is_online($r);
    $r['rustdesk_credential_present'] = (int)($r['rustdesk_credential_present'] ?? 0) === 1;
    $remote = mp_remote_access_decision($r, $remoteReceipts[$id] ?? null, $isOnline);
    $out[] = [
        'id'        => $id,
        'online'    => $isOnline,
        'last_seen' => time_ago($r['last_seen_at']),
        'user'      => $r['last_user'] ?: '—',
        'public_ip' => $r['public_ip'] ?: '—',
        'can_remote'=> !empty($remote['launch_allowed']),
    ];
}
json_out(['ok' => true, 'agents' => $out]);
