<?php
/**
 * Calls the real public/network_map_edit.php (with the real lib/client_dashboard.php) in a child PHP
 * process. CLI only and HERMETIC: sign-in, CSRF, the database, the edit store and audit are stand-ins
 * that record what reached them.
 *
 *   php portal/tests/network_map_edit_endpoint_test.php
 *
 * Proves: GET is 405; no session, a technician and a bad CSRF token are refused before anything is
 * read; a malformed id, a missing client and another workspace's client are the same 404; a good
 * request hands the edit store exactly the session tenant, the resolved client and the signed-in
 * user; the audit line holds the action and a count only; refusals keep their status for the
 * script and become a message for a form.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passed = 0; $failed = 0;
function nmee_check(string $label, bool $ok): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$root = sys_get_temp_dir() . '/mp-network-map-edit-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700);
$real = ['public/network_map_edit.php', 'lib/client_dashboard.php'];
foreach ($real as $file) copy(dirname(__DIR__) . '/' . $file, $root . '/' . $file);
$standIns = ['lib/render.php', 'lib/network_map_edits_store.php', 'lib/network_map_presentation.php', 'run.php'];
register_shutdown_function(static function () use ($root, $real, $standIns): void {
    foreach (array_merge($real, $standIns) as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});

file_put_contents($root . '/lib/render.php', <<<'PHP'
<?php
$_SESSION = [];
function enforce_https(): void {}
function current_user(): ?array { return $GLOBALS['test_user']; }
function require_admin(?string $returnTo = null): array {
    $u = $GLOBALS['test_user'];
    if (!$u) { $GLOBALS['test_events'][] = 'login-redirect'; http_response_code(302); exit; }
    if (($u['role'] ?? '') !== 'admin') { http_response_code(403); exit('This page is for administrators only.'); }
    return $u;
}
function csrf_check(): void {
    if (!hash_equals('good-token', (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('Invalid CSRF token.'); }
}
function json_out($data, int $code = 200): void { http_response_code($code); echo json_encode($data); exit; }
function json_err(string $msg, int $code = 400): void { json_out(['ok' => false, 'error' => $msg], $code); }
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
function tenant_prepare(PDO $p, string $sql, ?int $tenantId = null): PDOStatement { return $p->prepare($sql); }
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function audit(?int $userId, ?int $agentId, string $action, string $detail = ''): void { $GLOBALS['test_events'][] = ['audit', $userId, $action, $detail]; }
function db(): PDO {
    static $p;
    if ($p) return $p;
    $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec("CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT);
        INSERT INTO clients VALUES (30, 7, 'Larkspur Studio'), (31, 8, 'Their Client');");
    return $p;
}
PHP);
file_put_contents($root . '/lib/network_map_edits_store.php', <<<'PHP'
<?php
final class NetworkMapEditRefused extends RuntimeException {
    public function __construct(string $message, public readonly int $status = 422) { parent::__construct($message); }
}
function network_map_edit_handle(PDO $pdo, int $tenantId, int $clientId, int $userId, string $action, array $input, ?int $now = null, ?callable $layout = null): array {
    $GLOBALS['test_events'][] = ['handle', $tenantId, $clientId, $userId, $action, $input['label'] ?? null, is_callable($layout)];
    if (($input['map_version'] ?? '') === 'stale') throw new NetworkMapEditRefused('The map changed while you were looking at it. Reload and try again.', 409);
    if (($input['label'] ?? '') === 'too-long') throw new NetworkMapEditRefused('A name can be at most 64 characters.');
    if (($input['map_version'] ?? '') === 'gone') throw new NetworkMapEditRefused('This map is not available.', 404);
    return ['action' => $action, 'written' => 2];
}
PHP);
file_put_contents($root . '/lib/network_map_presentation.php', <<<'PHP'
<?php
const MP_TOPOLOGY_VIEW_WIDE = ['columns' => 4];
function network_map_layout_positions(array $map, array $view): array { return []; }
function network_map_edit_done(string $action): string { return 'Done: ' . $action; }
PHP);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = $input['user'];
$GLOBALS['test_events'] = [];
$_POST = $input['post'];
$_GET = [];
$_SERVER['REQUEST_METHOD'] = $input['method'];
register_shutdown_function(static function (): void {
    echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200, 'events' => $GLOBALS['test_events'], 'flash' => $_SESSION['mp_flash'] ?? null]);
});
require __DIR__ . '/public/network_map_edit.php';
PHP);

function nmee_call(string $root, ?array $user, array $post, string $method = 'POST'): array
{
    $payload = base64_encode(json_encode(['user' => $user, 'post' => $post, 'method' => $method]));
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($root . '/run.php') . ' ' . escapeshellarg($payload));
    $at = strrpos($out, "\n__TEST_STATE__");
    $state = $at === false ? [] : (array)json_decode(substr($out, $at + strlen("\n__TEST_STATE__")), true);
    $body = $at === false ? $out : substr($out, 0, $at);
    $handled = array_values(array_filter($state['events'] ?? [], static fn($e): bool => is_array($e) && $e[0] === 'handle'));
    $audits = array_values(array_filter($state['events'] ?? [], static fn($e): bool => is_array($e) && $e[0] === 'audit'));
    return ['status' => (int)($state['status'] ?? 0), 'body' => $body, 'json' => json_decode($body, true), 'handled' => $handled, 'audits' => $audits,
        'flash' => $state['flash'] ?? null, 'events' => $state['events'] ?? []];
}

$admin = ['id' => 3, 'tenant_id' => 7, 'role' => 'admin'];
$good = ['csrf' => 'good-token', 'client_id' => '30', 'map_version' => '4', 'action' => 'rename', 'node' => 'agent:7', 'label' => 'SECRET-LABEL-TEXT'];

$get = nmee_call($root, $admin, $good, 'GET');
nmee_check('GET is refused and nothing is read', $get['status'] === 405 && $get['handled'] === []);
$anon = nmee_call($root, null, $good);
nmee_check('no session is sent to sign in and nothing is read', in_array('login-redirect', $anon['events'], true) && $anon['handled'] === []);
foreach (['tech', 'client', 'customer', '', 'Admin'] as $role) {
    $denied = nmee_call($root, ['id' => 5, 'tenant_id' => 7, 'role' => $role], $good);
    nmee_check("role '$role' is 403 and nothing is read", $denied['status'] === 403 && $denied['handled'] === [] && $denied['audits'] === []);
}
foreach (['' , 'wrong', null] as $token) {
    $post = $good; if ($token === null) unset($post['csrf']); else $post['csrf'] = $token;
    $bad = nmee_call($root, $admin, $post);
    nmee_check('a missing or wrong CSRF token is 403 and nothing is read', $bad['status'] === 403 && $bad['handled'] === []);
}
foreach (['0', 'abc', '30x', '030', '-30', '', null] as $id) {
    $post = $good; if ($id === null) unset($post['client_id']); else $post['client_id'] = $id;
    $r = nmee_call($root, $admin, $post);
    nmee_check('malformed client ' . var_export($id, true) . ' is 404 and nothing is read', $r['status'] === 404 && $r['handled'] === []);
}
$missing = nmee_call($root, $admin, array_replace($good, ['client_id' => '99']));
$foreign = nmee_call($root, $admin, array_replace($good, ['client_id' => '31']));
nmee_check('a missing client and another workspace\'s client are the same 404 and nothing is read',
    $missing['status'] === 404 && $foreign['status'] === 404 && $missing['body'] === $foreign['body'] && $foreign['handled'] === []
    && !str_contains($foreign['body'], 'Their Client'));

$ok = nmee_call($root, $admin, $good);
nmee_check('a good edit reaches the store with exactly the session tenant, the resolved client and the user',
    count($ok['handled']) === 1 && array_slice($ok['handled'][0], 1, 5) === [7, 30, 3, 'rename', 'SECRET-LABEL-TEXT'] && $ok['handled'][0][6] === true);
nmee_check('the audit line holds the action and a count, never the name typed',
    $ok['audits'] === [['audit', 3, 'network_map.edit', 'client#30 action=rename edits=2']] && !str_contains(json_encode($ok['audits']), 'SECRET'));
nmee_check('a form post comes back to the map with a message', $ok['flash'] === ['ok', 'Done: rename']);
$json = nmee_call($root, $admin, array_replace($good, ['format' => 'json', 'action' => 'save_positions']));
nmee_check('the layout script gets JSON back', $json['json'] === ['ok' => true, 'written' => 2] && $json['status'] === 200);
$stale = nmee_call($root, $admin, array_replace($good, ['format' => 'json', 'map_version' => 'stale']));
nmee_check('a stale map version is 409 for the script, and nothing is audited',
    $stale['status'] === 409 && ($stale['json']['ok'] ?? null) === false && str_contains((string)$stale['json']['error'], 'Reload') && $stale['audits'] === []);
$refusedForm = nmee_call($root, $admin, array_replace($good, ['label' => 'too-long']));
nmee_check('a refused form post returns to the map with the reason and audits nothing',
    $refusedForm['flash'] === ['err', 'A name can be at most 64 characters.'] && $refusedForm['audits'] === []);
$gone = nmee_call($root, $admin, array_replace($good, ['map_version' => 'gone']));
nmee_check('a map that is not there is a plain 404 for a form', $gone['status'] === 404 && $gone['audits'] === []);

// The order of the gates is read from the source: role, then CSRF, then the client, then the change.
$src = (string)file_get_contents(dirname(__DIR__) . '/public/network_map_edit.php');
$at = static fn(string $needle): int => (int)strpos($src, $needle);
nmee_check('the endpoint checks the role, then CSRF, then the client, before any change',
    $at('require_admin(') < $at('csrf_check()') && $at('csrf_check()') < $at('client_dashboard_find_client(') && $at('client_dashboard_find_client(') < $at('network_map_edit_handle('));
nmee_check('the audit detail is built only from the validated action and the count',
    preg_match("/audit\\(\\(int\\)\\\$user\\['id'\\], null, 'network_map\\.edit', 'client#' \\. \\\$clientId \\. ' action=' \\. \\\$result\\['action'\\] \\. ' edits=' \\. \\(int\\)\\\$result\\['written'\\]\\);/", $src) === 1);

echo "ALL $passed CHECKS PASSED; FAIL=$failed\n";
exit($failed === 0 ? 0 : 1);
