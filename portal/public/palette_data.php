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
 * Search's second version (audit D, D10) adds what lets a person go further in one step, still only as
 * links: the five computers this person last connected to (Home's own list, lib/home.php), the parts of
 * a computer's page and of a client's pages by the names their tabs carry, and whether this person is
 * staff (an administrator or technician), who alone are offered Connect, a computer's parts and
 * "Add computer for" a client. Every such link opens a page that already exists and makes its own check;
 * nothing here, and nothing the palette does with it, ever sends a change.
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
require_once __DIR__ . '/../lib/home.php';      // Home's recent computers, read the same way here
enforce_https();
$u = current_user();
if (!$u) json_err('Unauthorized', 401);

// The rail, by the rail's names. Then the few pages that are reached from a button instead. Both come
// from the one list of screens (lib/screens.php), each offered only to the people its link is for: a
// technician is not shown a link to an administrator's page that will refuse them.
$pages = mp_nav_pages($u);
foreach (mp_screens_search_only($u) as $screen) $pages[] = mp_screen_search_page($screen);

// Who is offered the links only administrators and technicians use: Connect (remote.php lets in staff
// only), a computer's parts, and "Add computer for" a client (the top bar's Add computer is theirs). As
// everywhere in search, this decides only whether a link is drawn.
$staff = in_array((string)($u['role'] ?? ''), ['admin', 'tech'], true);

// The parts of a computer's page, by the names its tabs carry (render_agent_workspace() in
// lib/agent_workspace.php). A Mac or Linux computer's page has the same five, and agent.php sends each
// key to the matching one. `tab` is agent.php's own key; `keys` are more words a person may type.
$computerTabs = $staff ? [
    ['label' => 'Overview', 'tab' => 'overview', 'keys' => 'summary'],
    ['label' => 'Updates and software', 'tab' => 'software', 'keys' => 'patches apps programs installed'],
    ['label' => 'Run', 'tab' => 'actions', 'keys' => 'scripts script console commands'],
    ['label' => 'Activity', 'tab' => 'timeline', 'keys' => 'history timeline jobs'],
    ['label' => 'Details', 'tab' => 'details', 'keys' => 'hardware performance inventory'],
] : [];

// The tabs of a client's pages for this person, exactly as every client page draws them
// (client_dashboard_tab_family()), with the client's id left as {id} for the palette to fill in.
$clientSlot = PHP_INT_MAX;
$clientTabs = [];
foreach (client_dashboard_tab_family($u, $clientSlot) as $tab) {
    $clientTabs[] = ['label' => (string)$tab[0], 'href' => str_replace((string)$clientSlot, '{id}', (string)$tab[1])];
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

// The computers this person last connected to, newest first: Home's "Recently connected" list, by id
// only. The palette shows one only when the list above holds it.
$recent = [];
try {
    $recent = array_map(static fn(array $r): int => (int)$r['id'],
        mp_home_recent_endpoints_read(db(), tenant_require(), (int)($u['id'] ?? 0)));
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e;   // a refusal must never read as "nothing recent"
} catch (Throwable $e) { $recent = []; }

json_out([
    'ok' => true,
    'pages' => $pages,
    'clients' => $clients,
    'devices' => $devices,
    'recent' => $recent,
    'staff' => $staff,
    'computer_tabs' => $computerTabs,
    'client_tabs' => $clientTabs,
    // Who this is, by MSP and person, so the palette keeps what each person opens through it apart from
    // anyone else who signs in on the same browser.
    'me' => ['tenant' => tenant_require(), 'user' => (int)($u['id'] ?? 0)],
    // Both lists are bounded; when a bound is reached the palette says so instead of silently missing rows.
    'clients_capped' => count($clients) >= 500,
    'devices_capped' => count($devices) >= 500,
]);
