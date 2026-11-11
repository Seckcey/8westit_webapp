<?php
/** JSON: search-palette data (session-authed; read-only).
 *
 * Feeds the search palette in app.js (the field in the top bar, or Ctrl/Cmd-K): the pages this person
 * may open (the rail's own list, mp_nav_pages() in lib/render.php, so a page has one name everywhere;
 * admin pages only for admins, mirroring the nav's server-side gating), the clients, and the
 * non-archived computers with the facts a person searches by: display name, host name, client, who is
 * signed in, and whether it is online. Names/labels only; no payloads, credentials, tokens, or
 * job/script content ever appear here. 401 for no session (standard session-JSON contract).
 *
 * Every row is read through the tenant seam for the signed-in person's own MSP. A row only offers a
 * link; the page it opens keeps its own sign-in and role check.
 *
 * GET  palette_data.php
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/realtime.php';  // additive presence, exactly as the computer lists read it
enforce_https();
$u = current_user();
if (!$u) json_err('Unauthorized', 401);

// The rail, by the rail's names. Then the few pages that are reached from a button instead.
$pages = mp_nav_pages($u);
$pages[] = ['label' => 'Add computer', 'href' => 'deploy.php', 'keys' => 'add a computer install setup link deploy'];
if (($u['role'] ?? '') === 'admin') {
    // Administrator-only pages are offered to administrators only: a technician is not shown a link
    // to a page that will refuse them.
    $pages[] = ['label' => 'Enrollment keys', 'href' => 'enroll-keys.php', 'keys' => 'install keys agents'];
    $pages[] = ['label' => 'Script Library', 'href' => 'script_library.php'];
}

$clients = [];
try {
    $rows = tenant_query(db(),
        'SELECT c.id, c.name FROM clients c WHERE c.tenant_id = ? ORDER BY c.name LIMIT 500',
        [tenant_require()]
    )->fetchAll();
    foreach ($rows as $r) {
        $clients[] = ['id' => (int)$r['id'], 'label' => (string)$r['name']];
    }
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e;   // a refusal must never read as "no clients"
} catch (Throwable $e) { $clients = []; }

$devices = [];
try {
    $rows = tenant_query(db(),
        'SELECT a.id, a.hostname, a.display_name, a.last_user, a.last_seen_at, a.heartbeat_secs, c.name AS client_name
           FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
          WHERE a.is_archived = 0 AND a.tenant_id = ?
          ORDER BY a.hostname
          LIMIT 500',
        [tenant_require(), tenant_require()]
    )->fetchAll();
    // Online here must mean what it means on the lists: connected in real time, or seen within its
    // heartbeat window. One batched presence read for the rows above, never one per computer; when
    // real-time is off or unreachable it is empty and the check-in time decides alone.
    $presence = rt_enabled() ? rt_presence(array_column($rows, 'id'), tenant_effective()) : [];
    foreach ($rows as $r) {
        $host  = (string)($r['hostname'] ?? '');
        $label = (string)(($r['display_name'] ?? '') !== '' ? $r['display_name'] : $host);
        $devices[] = [
            'id'     => (int)$r['id'],
            'label'  => $label,
            // The host name is sent only when the computer was renamed, so a renamed computer is
            // still found by the name on its own screen.
            'host'   => $host !== $label ? $host : '',
            'client' => (string)($r['client_name'] ?? ''),
            'user'   => (string)($r['last_user'] ?? ''),
            'online' => agent_is_online_with_presence($r, $presence),
        ];
    }
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e;   // a refusal must never read as "no devices"
} catch (Throwable $e) { $devices = []; }

json_out([
    'ok' => true,
    'pages' => $pages,
    'clients' => $clients,
    'devices' => $devices,
    // Both lists are bounded; when a bound is reached the palette says so instead of silently missing rows.
    'clients_capped' => count($clients) >= 500,
    'devices_capped' => count($devices) >= 500,
]);
