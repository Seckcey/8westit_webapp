<?php
/**
 * Milepost — the search palette's data endpoint, EXECUTED. CLI only. SQLite in memory; no MySQL.
 *
 *   php portal/tests/palette_data_test.php
 *
 * Runs the real portal/public/palette_data.php in a child process behind a synthetic signed-in
 * boundary: the real mp_nav_pages() and agent_is_online() lifted from lib/render.php, the real
 * lib/settings_access.php, and a small tenant seam over SQLite holding two MSPs. It proves what the
 * search field hands the browser:
 *
 *   - 401 with no session;
 *   - pages by the rail's names, admin pages only for an administrator;
 *   - clients and computers of the signed-in person's MSP only, archived computers left out;
 *   - a computer carries its client, who is signed in, whether it is online, and its host name only
 *     when it was renamed;
 *   - names and status only: no address, key, credential or job content.
 *
 * `php -l` cannot catch a JSON endpoint that fatals at run time, so this calls it.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

function lift_function(string $src, string $name): string
{
    $at = strpos($src, "function $name(");
    if ($at === false) { throw new RuntimeException("render.php no longer defines $name"); }
    $open = strpos($src, '{', $at);
    $depth = 0;
    for ($i = $open, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') { $depth++; }
        elseif ($src[$i] === '}') { $depth--; if ($depth === 0) { break; } }
    }
    return substr($src, $at, $i - $at + 1);
}

$root = sys_get_temp_dir() . '/mp-palette-data-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
register_shutdown_function(static function () use ($root): void {
    foreach (['public/palette_data.php', 'lib/render.php', 'lib/tenancy.php', 'lib/settings_access.php', 'run.php'] as $file) { @unlink($root . '/' . $file); }
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});
copy(__DIR__ . '/../public/palette_data.php', $root . '/public/palette_data.php');
copy(__DIR__ . '/../lib/settings_access.php', $root . '/lib/settings_access.php');

$render = (string)file_get_contents(__DIR__ . '/../lib/render.php');
$stub = <<<'PHP'
<?php
declare(strict_types=1);
const MP_SINGLE_TENANT_ID = 1;
require_once __DIR__ . '/settings_access.php';
class TenantScopeMissing extends RuntimeException {}
class TenantNotScoped extends RuntimeException {}
function enforce_https(): void {}
function current_user(): ?array { return $GLOBALS['test_user']; }
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
function json_out($data, int $code = 200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_SLASHES); exit; }
function json_err(string $msg, int $code = 400): void { json_out(['ok' => false, 'error' => $msg], $code); }
function tenant_query(PDO $pdo, string $sql, array $params = []): PDOStatement { $st = $pdo->prepare($sql); $st->execute($params); return $st; }
function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) { return $pdo; }
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT)');
    $pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, hostname TEXT, display_name TEXT,
        last_user TEXT, last_seen_at TEXT, heartbeat_secs INTEGER, is_archived INTEGER, local_ip TEXT, rustdesk_secret TEXT)');
    $now = gmdate('Y-m-d H:i:s'); $old = gmdate('Y-m-d H:i:s', time() - 86400);
    $pdo->exec("INSERT INTO clients VALUES (10, 2, 'Pelican Dental'), (11, 2, 'Juniper Bakery'), (20, 3, 'Other MSP Client')");
    $rows = [
        [100, 2, 10, 'PELICAN-SRV-01', '', 'r.okafor', $now, 60, 0],
        [101, 2, 10, 'PELICAN-FD-02', 'Front desk 2', 'dana.w', $old, 60, 0],
        [102, 2, 11, 'OFFICE-PC', null, null, null, 0, 0],
        [103, 2, 11, 'RETIRED-PC', '', 'gone', $now, 60, 1],
        [200, 3, 20, 'OTHER-MSP-PC', '', 'someone.else', $now, 60, 0],
    ];
    $ins = $pdo->prepare("INSERT INTO agents VALUES (?,?,?,?,?,?,?,?,?, '10.0.0.9', 'do-not-send')");
    foreach ($rows as $row) { $ins->execute($row); }
    return $pdo;
}
PHP;
file_put_contents($root . '/lib/render.php', $stub . "\n" . lift_function($render, 'agent_is_online') . "\n" . lift_function($render, 'mp_nav_pages') . "\n");
file_put_contents($root . '/lib/tenancy.php', "<?php\n");
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$GLOBALS['test_user'] = json_decode(base64_decode($argv[1]), true);
register_shutdown_function(static function (): void { echo "\n__STATUS__" . (http_response_code() ?: 200); });
require __DIR__ . '/public/palette_data.php';
PHP);

$run = static function (?array $user) use ($root): array {
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', base64_encode(json_encode($user))], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) { throw new RuntimeException('Child process unavailable'); }
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    if ($err !== '' || !str_contains($out, '__STATUS__')) { throw new RuntimeException('palette_data.php failed: ' . $err . $out); }
    [$json, $status] = explode("\n__STATUS__", $out, 2);
    return ['status' => (int)$status, 'raw' => $json, 'data' => json_decode($json, true)];
};

/* ── 1. No session. ──────────────────────────────────────────────────────────────────────────── */
$anon = $run(null);
t('A: no session is refused with 401 and no rows', $anon['status'] === 401 && ($anon['data']['ok'] ?? null) === false && !isset($anon['data']['devices']));

/* ── 2. A technician of MSP 2. ───────────────────────────────────────────────────────────────── */
$tech = $run(['id' => 7, 'tenant_id' => 2, 'role' => 'tech']);
$d = $tech['data'];
t('B: a technician gets a 200 with pages, clients and computers', $tech['status'] === 200 && ($d['ok'] ?? false) === true && isset($d['pages'], $d['clients'], $d['devices']));
$pageNames = array_column($d['pages'], 'label', 'href');
t('B: pages carry the rail names',
    ($pageNames['index.php'] ?? '') === 'Home' && ($pageNames['work_queue.php'] ?? '') === 'Needs attention'
    && ($pageNames['clients.php'] ?? '') === 'Clients & computers' && ($pageNames['computers.php'] ?? '') === 'All computers'
    && ($pageNames['noc.php'] ?? '') === 'Health board' && ($pageNames['account.php'] ?? '') === 'My Milepost preferences'
    && ($pageNames['bitdefender.php'] ?? '') === 'Protection' && ($pageNames['automation.php'] ?? '') === 'Scripts and fixes'
    && ($pageNames['deploy.php'] ?? '') === 'Add computer');
t('B: a technician is offered no admin page', !isset($pageNames['users.php']) && !isset($pageNames['msp_settings.php']) && !isset($pageNames['script_library.php']) && !isset($pageNames['tenants.php']));
t('B: tool pages name their rail group', array_column($d['pages'], 'group', 'href')['alerts.php'] === 'Technician tools');
t('B: clients are this MSP\'s only, by name', $d['clients'] === [['id' => 11, 'label' => 'Juniper Bakery'], ['id' => 10, 'label' => 'Pelican Dental']]);
$byId = array_column($d['devices'], null, 'id');
t('B: computers are this MSP\'s only and archived ones are left out', array_keys($byId) === [102, 101, 100] || (count($byId) === 3 && isset($byId[100], $byId[101], $byId[102])));
t('B: a computer that kept its host name sends no second name',
    ($byId[100] ?? null) === ['id' => 100, 'label' => 'PELICAN-SRV-01', 'host' => '', 'client' => 'Pelican Dental', 'user' => 'r.okafor', 'online' => true]);
t('B: a renamed computer sends its host name too, so either name finds it',
    ($byId[101] ?? null) === ['id' => 101, 'label' => 'Front desk 2', 'host' => 'PELICAN-FD-02', 'client' => 'Pelican Dental', 'user' => 'dana.w', 'online' => false]);
t('B: a computer that never checked in is offline with no signed-in person',
    ($byId[102] ?? null) === ['id' => 102, 'label' => 'OFFICE-PC', 'host' => '', 'client' => 'Juniper Bakery', 'user' => '', 'online' => false]);
t('B: the list says it was not cut', ($d['devices_capped'] ?? null) === false);
t('B: nothing of another MSP, no address and no secret reaches the browser',
    !str_contains($tech['raw'], 'OTHER-MSP') && !str_contains($tech['raw'], 'Other MSP') && !str_contains($tech['raw'], 'someone.else')
    && !str_contains($tech['raw'], '10.0.0.9') && !str_contains($tech['raw'], 'do-not-send') && !str_contains($tech['raw'], 'RETIRED-PC'));

/* ── 3. Administrators. ──────────────────────────────────────────────────────────────────────── */
$admin = array_column($run(['id' => 8, 'tenant_id' => 2, 'role' => 'admin'])['data']['pages'], 'label', 'href');
t('C: an administrator also gets MSP Admin pages and the script library',
    ($admin['users.php'] ?? '') === 'Team' && ($admin['msp_settings.php'] ?? '') === 'Overview' && ($admin['script_library.php'] ?? '') === 'Script Library' && !isset($admin['tenants.php']));
$houseRun = $run(['id' => 1, 'tenant_id' => 1, 'role' => 'admin']);
$house = array_column($houseRun['data']['pages'], 'label', 'href');
t('C: only a house administrator gets Platform operations', ($house['tenants.php'] ?? '') === 'Platform operations');
t('C: an MSP with no clients or computers gets empty lists, not an error',
    $houseRun['status'] === 200 && $houseRun['data']['clients'] === [] && $houseRun['data']['devices'] === []);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
