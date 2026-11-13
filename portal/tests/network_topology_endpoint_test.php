<?php
/**
 * Calls the real public/network_topology.php (with the real lib/client_dashboard.php) in a child PHP
 * process. CLI only and HERMETIC: sign-in, the database and the topology model are stand-ins.
 *
 *   php portal/tests/network_topology_endpoint_test.php
 *
 * Proves: no session is 401; every role but admin (technician, client, customer, blank) is 403, like
 * the admin-only network page that shows the same inventory; POST is 405; a malformed
 * id, a missing client and another workspace's client are all the same 404; and a good request asks
 * the model for exactly the signed-in tenant and the resolved client, and returns it uncached.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passed = 0; $failed = 0;
function endpoint_check(string $label, bool $ok): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$root = sys_get_temp_dir() . '/mp-net-topology-endpoint-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
$real = ['public/network_topology.php', 'lib/client_dashboard.php'];
foreach ($real as $file) copy(dirname(__DIR__) . '/' . $file, $root . '/' . $file);
$standIns = ['lib/render.php', 'lib/snmp_network_topology.php', 'lib/network_map_store.php', 'run.php'];
register_shutdown_function(static function () use ($root, $real, $standIns): void {
    foreach (array_merge($real, $standIns) as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});

file_put_contents($root . '/lib/render.php', <<<'PHP'
<?php
function enforce_https(): void {}
function current_user(): ?array { return $GLOBALS['test_user']; }
function json_out($data, int $code = 200): void { http_response_code($code); echo json_encode($data); exit; }
function json_err(string $msg, int $code = 400): void { json_out(['ok' => false, 'error' => $msg], $code); }
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
function tenant_prepare(PDO $p, string $sql, ?int $tenantId = null): PDOStatement { return $p->prepare($sql); }
function db(): PDO {
    static $p;
    if ($p) return $p;
    $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec("CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT);
        INSERT INTO clients VALUES (30, 7, 'Larkspur Studio'), (31, 8, 'Their Client');");
    return $p;
}
PHP);
file_put_contents($root . '/lib/snmp_network_topology.php', <<<'PHP'
<?php
function snmp_topology_text($raw, int $max): string { return is_string($raw) ? mb_substr($raw, 0, $max) : ''; }
function snmp_topology_state_message(string $state, bool $on): array { return ['title' => 'T:' . $state, 'body' => $on ? 'on' : 'off']; }
function snmp_topology_client_model(PDO $pdo, int $tenantId, int $clientId): array {
    return ['state' => 'no_links', 'link_mapping_on' => true, 'asked' => ['tenant' => $tenantId, 'client' => $clientId], 'nodes' => [], 'edges' => []];
}
PHP);
file_put_contents($root . '/lib/network_map_store.php', <<<'PHP'
<?php
function network_map_current(PDO $pdo, int $tenantId, int $clientId): array {
    $GLOBALS['map_calls'][] = [$tenantId, $clientId];
    if (($GLOBALS['test_user']['map_fails'] ?? false) === true) throw new RuntimeException('Lock wait timeout exceeded');
    return ['state' => 'ready', 'map' => ['nodes' => [], 'links' => []], 'map_version' => 3, 'asked' => ['tenant' => $tenantId, 'client' => $clientId]];
}
PHP);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = $input['user'];
$_GET = $input['get'];
$_SERVER['QUERY_STRING'] = $input['query'];
$_SERVER['REQUEST_METHOD'] = $input['method'];
register_shutdown_function(static function (): void {
    echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200]);
});
require __DIR__ . '/public/network_topology.php';
PHP);

function call_endpoint(string $root, ?array $user, string $query, string $method = 'GET'): array
{
    parse_str($query, $get);
    $payload = base64_encode(json_encode(['user' => $user, 'get' => $get, 'query' => $query, 'method' => $method]));
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($root . '/run.php') . ' ' . escapeshellarg($payload));
    $out = (string)$out;
    $at = strrpos($out, "\n__TEST_STATE__");
    $state = $at === false ? [] : (array)json_decode(substr($out, $at + strlen("\n__TEST_STATE__")), true);
    $body = $at === false ? $out : substr($out, 0, $at);
    return ['status' => (int)($state['status'] ?? 0), 'json' => json_decode($body, true)];
}

$admin = ['id' => 3, 'tenant_id' => 7, 'role' => 'admin'];
$tech = ['id' => 4, 'tenant_id' => 7, 'role' => 'tech'];

endpoint_check('no session is 401', call_endpoint($root, null, 'id=30')['status'] === 401);
foreach (['tech', 'client', 'customer', '', 'Admin'] as $role) {
    $denied = call_endpoint($root, ['id' => 5, 'tenant_id' => 7, 'role' => $role], 'id=30');
    endpoint_check("role '$role' is 403 and reads nothing",
        $denied['status'] === 403 && !isset($denied['json']['topology']) && !str_contains((string)json_encode($denied['json']), 'Larkspur'));
}
endpoint_check('a user with no role at all is 403', call_endpoint($root, ['id' => 6, 'tenant_id' => 7], 'id=30')['status'] === 403);
endpoint_check('POST is refused', call_endpoint($root, $admin, 'id=30', 'POST')['status'] === 405);
foreach (['id=0', 'id=abc', 'id=30&x=1', 'client=30', ''] as $bad) {
    endpoint_check("malformed request '$bad' is 404", call_endpoint($root, $admin, $bad)['status'] === 404);
}
endpoint_check('a missing client is 404', call_endpoint($root, $admin, 'id=99')['status'] === 404);
$foreign = call_endpoint($root, $admin, 'id=31');
endpoint_check('another workspace\'s client is the same 404 and names nothing',
    $foreign['status'] === 404 && !str_contains((string)json_encode($foreign['json']), 'Their Client'));
$ok = call_endpoint($root, $admin, 'id=30');
endpoint_check('an administrator gets the model for exactly their tenant and the resolved client',
    $ok['status'] === 200 && ($ok['json']['ok'] ?? false) === true
    && ($ok['json']['topology']['asked'] ?? null) === ['tenant' => 7, 'client' => 30]
    && ($ok['json']['client'] ?? null) === ['id' => 30, 'name' => 'Larkspur Studio']
    && ($ok['json']['message']['title'] ?? '') === 'T:no_links');
endpoint_check('the automatic map is read for exactly the same tenant and client',
    ($ok['json']['map']['asked'] ?? null) === ['tenant' => 7, 'client' => 30] && ($ok['json']['map']['map_version'] ?? null) === 3);
$broken = call_endpoint($root, $admin + ['map_fails' => true], 'id=30');
endpoint_check('a map that cannot be read or built degrades to state "error" and the diagram model still answers',
    $broken['status'] === 200 && ($broken['json']['map'] ?? null) === ['state' => 'error']
    && ($broken['json']['topology']['asked'] ?? null) === ['tenant' => 7, 'client' => 30] && !str_contains((string)json_encode($broken['json']), 'Lock wait'));
foreach (['id=31', 'id=99'] as $notMine) {
    endpoint_check("no map is read for '$notMine'", !isset(call_endpoint($root, $admin, $notMine)['json']['map']));
}
endpoint_check('a technician never reaches the map read', !isset(call_endpoint($root, $tech, 'id=30')['json']['map']));
// The CLI keeps no response headers, so this one is read from the source.
endpoint_check('the answer is sent uncached', preg_match("/header\\('Cache-Control: no-store'\\);\\s*json_out\\(/",
    (string)file_get_contents(dirname(__DIR__) . '/public/network_topology.php')) === 1);
$techCall = call_endpoint($root, $tech, 'id=30');
endpoint_check('a technician cannot read it (admin-only, like the network page)',
    $techCall['status'] === 403 && ($techCall['json']['error'] ?? '') === 'Forbidden');

echo "ALL $passed CHECKS PASSED; FAIL=$failed\n";
exit($failed === 0 ? 0 : 1);
