<?php
/**
 * schedule_scope_agents() (lib/scripts.php): the computers a scheduled task or an alert-triggered fix reaches
 * are the computers of ONE workspace.
 *
 * The real function is taken from the library file as it stands and run against a small database that holds
 * two workspaces. Each has computers under a client, a site and a group; the ids of the two workspaces'
 * clients, sites and groups are different, and one computer in each workspace is archived.
 *
 * What is proven:
 *   - "All computers" (global) is every live computer of the caller's workspace and none of the other's;
 *   - a client, site, group or computer id that belongs to the other workspace reaches nothing;
 *   - an explicit workspace (what the dispatcher passes: the locked schedule row's own) wins over the
 *     request's, and gets the same bound;
 *   - the same queries without the workspace bound DO return the other workspace's computers, so the
 *     checks above could fail.
 * No MySQL, no network. Every name here is made up.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$count = 0;
function scope_check(bool $ok, string $why): void { global $count; if (!$ok) throw new RuntimeException($why); ++$count; }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, client_id INTEGER, site_id INTEGER, group_id INTEGER, hostname TEXT, is_archived INTEGER NOT NULL DEFAULT 0)');
$add = $pdo->prepare('INSERT INTO agents (id, tenant_id, client_id, site_id, group_id, hostname, is_archived) VALUES (?,?,?,?,?,?,?)');
foreach ([
    // workspace 1: client 11, site 21, group 31
    [101, 1, 11, 21, 31, 'ONE-FRONT-DESK', 0], [102, 1, 11, 21, null, 'ONE-BACK-OFFICE', 0], [103, 1, 11, null, 31, 'ONE-SERVER', 0], [104, 1, 11, 21, 31, 'ONE-RETIRED', 1],
    // workspace 2: client 12, site 22, group 32
    [201, 2, 12, 22, 32, 'TWO-FRONT-DESK', 0], [202, 2, 12, 22, 32, 'TWO-LAPTOP', 0], [203, 2, 12, 22, 32, 'TWO-RETIRED', 1],
] as $row) $add->execute($row);

$GLOBALS['scope_pdo'] = $pdo;
$GLOBALS['scope_tenant'] = 1;
function db(): PDO { return $GLOBALS['scope_pdo']; }
function tenant_require(): int { return (int)$GLOBALS['scope_tenant']; }

// The function exactly as the library has it.
$lib = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../lib/scripts.php'));
scope_check(preg_match('/^function schedule_scope_agents\(string \$type, \?int \$id, \?int \$tenantId = null\): array\n\{\n.*?\n\}\n/ms', $lib, $m) === 1, 'lib/scripts.php defines schedule_scope_agents($type, $id, $tenantId = null)');
scope_check(substr_count($lib, 'function schedule_scope_agents(') === 1, 'and defines it once');
eval($m[0]);
$fn = $m[0];
scope_check(substr_count($fn, 'FROM agents') === 2 && substr_count($fn, 'tenant_id = ?') === 2, 'Both of its queries on agents carry the workspace bound');
scope_check(!str_contains($fn, '->query('), 'Neither is a query with no bound value');

$ids = static function (string $type, ?int $id, ?int $tenant = null): array {
    $out = $tenant === null ? schedule_scope_agents($type, $id) : schedule_scope_agents($type, $id, $tenant);
    sort($out);
    return $out;
};

/* ── The request's own workspace ─────────────────────────────────────────────────────────────── */
scope_check($ids('global', null) === [101, 102, 103], 'Workspace 1: "All computers" is its three live computers, none of workspace 2\'s');
scope_check($ids('client', 11) === [101, 102, 103] && $ids('site', 21) === [101, 102] && $ids('group', 31) === [101, 103] && $ids('device', 102) === [102], 'Workspace 1 reaches its own client, site, group and computer');
scope_check($ids('client', 12) === [] && $ids('site', 22) === [] && $ids('group', 32) === [] && $ids('device', 201) === [], 'Workspace 1 reaches nothing through workspace 2\'s client, site, group or computer');
scope_check($ids('device', 104) === [] && !in_array(104, $ids('global', null), true), 'An archived computer is never reached');
scope_check($ids('client', null) === [] && $ids('nonsense', 11) === [] && $ids('device', 999) === [], 'A scope with no id, an unknown kind of scope and an unknown id reach nothing');

$GLOBALS['scope_tenant'] = 2;
scope_check($ids('global', null) === [201, 202], 'Workspace 2: "All computers" is its two live computers');
scope_check($ids('client', 11) === [] && $ids('site', 21) === [] && $ids('group', 31) === [] && $ids('device', 101) === [], 'Workspace 2 reaches nothing through workspace 1\'s ids');
scope_check($ids('client', 12) === [201, 202] && $ids('device', 202) === [202], 'and reaches its own');

/* ── The workspace the dispatcher passes ─────────────────────────────────────────────────────── */
scope_check($ids('global', null, 1) === [101, 102, 103] && $ids('client', 11, 1) === [101, 102, 103] && $ids('client', 12, 1) === [], 'A workspace that is passed in is the one used, with the same bound');
$GLOBALS['scope_tenant'] = 1;
scope_check($ids('global', null, 2) === [201, 202] && $ids('device', 101, 2) === [], 'whatever the request\'s workspace is');
$dispatch = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../cron/script_dispatch.php'));
scope_check(str_contains($dispatch, "schedule_scope_agents((string)\$s['scope_type'], \$s['scope_id'] !== null ? (int)\$s['scope_id'] : null, (int)\$s['tenant_id']);"), 'The dispatcher passes the locked schedule row\'s own workspace');
scope_check(substr_count($dispatch, 'schedule_scope_agents(') === 1, 'and has no other call');

/* ── What the page counts ────────────────────────────────────────────────────────────────────── */
// Scripts and fixes shows "Cannot run: it applies to no computer" from this count. A scheduled task that is
// aimed at another workspace's computer must count 0, and "All computers" must count this workspace only.
scope_check(count(schedule_scope_agents('global', null)) === 3 && count(schedule_scope_agents('device', 201)) === 0, 'The page\'s count ignores the other workspace\'s computers');
$page = str_replace("\r\n", "\n", (string)file_get_contents(__DIR__ . '/../public/automation.php'));
scope_check(substr_count($page, 'schedule_scope_agents(') === 2 && preg_match('/schedule_scope_agents\([^;]*,\s*\(int\)/', $page) === 0, 'The page calls it for tasks and for fixes, in the request\'s own workspace');

/* ── Not vacuous: without the bound the same queries cross the line ──────────────────────────── */
$naiveAll = array_map('intval', array_column($pdo->query('SELECT id FROM agents WHERE is_archived=0 ORDER BY id')->fetchAll(), 'id'));
$naive = $pdo->prepare('SELECT id FROM agents WHERE is_archived=0 AND id = ?');
$naive->execute([201]);
scope_check($naiveAll === [101, 102, 103, 201, 202] && array_column($naive->fetchAll(), 'id') == [201], 'Without the workspace bound, "All computers" and a foreign computer id both reach workspace 2');

echo "Schedule scope, two workspaces: $count checks passed\n";
