<?php
/** JSON: command-palette data (session-authed; read-only).
 *
 * Phase 5.4 slice 1 — feeds the Ctrl/Cmd-K palette in app.js: the navigable pages (admin pages
 * only for admins — mirroring the nav's own server-side gating) and the non-archived device list
 * for jump-to-device. Names/labels only; no payloads, credentials, tokens, or job/script content
 * ever appear here. 401 for no session (standard session-JSON contract).
 *
 * GET  palette_data.php
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
enforce_https();
$u = current_user();
if (!$u) json_err('Unauthorized', 401);

$pages = [
    ['label' => 'Dashboard',        'href' => 'index.php'],
    ['label' => 'Work Queue',       'href' => 'work_queue.php'],
    ['label' => 'NOC',              'href' => 'noc.php'],
    ['label' => 'Baselines',        'href' => 'baselines.php'],
    ['label' => 'Alerts',           'href' => 'alerts.php'],
    ['label' => 'Updates',          'href' => 'patches.php'],
    ['label' => 'Software',         'href' => 'software.php'],
    ['label' => 'Clients',          'href' => 'clients.php'],
    ['label' => 'Add Computers',    'href' => 'deploy.php'],
    ['label' => 'Automatic Fixes',  'href' => 'automation.php'],
    ['label' => 'Assistant',        'href' => 'automation_assistant.php'],
    ['label' => 'Enrollment keys',  'href' => 'enroll-keys.php'],
    ['label' => 'My account',       'href' => 'account.php'],
];
if (($u['role'] ?? '') === 'admin') {
    $pages[] = ['label' => 'Script Library', 'href' => 'script_library.php'];
    $pages[] = ['label' => 'Users',    'href' => 'users.php'];
    $pages[] = ['label' => 'Policies', 'href' => 'policies.php'];
}

$devices = [];
try {
    $rows = tenant_query(db(),
        'SELECT a.id, a.hostname, a.display_name, c.name AS client_name
           FROM agents a LEFT JOIN clients c ON c.id = a.client_id AND c.tenant_id = ?
          WHERE a.is_archived = 0 AND a.tenant_id = ?
          ORDER BY a.hostname
          LIMIT 500',
        [tenant_require(), tenant_require()]
    )->fetchAll();
    foreach ($rows as $r) {
        $devices[] = [
            'id'     => (int)$r['id'],
            'label'  => (string)(($r['display_name'] ?? '') !== '' ? $r['display_name'] : $r['hostname']),
            'client' => (string)($r['client_name'] ?? ''),
        ];
    }
} catch (TenantScopeMissing|TenantNotScoped $e) { throw $e;   // a refusal must never read as "no devices"
} catch (Throwable $e) { $devices = []; }

json_out(['ok' => true, 'pages' => $pages, 'devices' => $devices]);
