<?php
/** Exercise the real toggle endpoint, writer and tenant predicates against an in-memory catalogue. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/mp-tool-toggle-' . bin2hex(random_bytes(8));
mkdir($root . '/lib', 0700, true);
mkdir($root . '/public', 0700);
$real = ['public/tools_action.php', 'lib/tools.php', 'lib/tenancy.php', 'lib/settings_access.php', 'lib/westy_recipe_allow.php', 'lib/script_catalog_pins.php', 'lib/automation_approval.php'];
$stubs = ['auth', 'bootstrap', 'script_runs', 'realtime', 'jobs', 'job_dispatch', 'capabilities', 'isolation'];
register_shutdown_function(static function () use ($root, $real, $stubs): void {
    foreach ($real as $file) @unlink($root . '/' . $file);
    foreach ($stubs as $name) @unlink($root . '/lib/' . $name . '.php');
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root);
});
foreach ($real as $file) {
    if (!copy(dirname(__DIR__) . '/' . $file, $root . '/' . $file)) throw new RuntimeException($file);
}
foreach ($stubs as $name) file_put_contents($root . '/lib/' . $name . '.php', "<?php\n");

function db(): PDO { return $GLOBALS['pdo']; }
function cfg(string $key, mixed $default = null): mixed {
    return ['tenancy' => ['mode' => 'pool'], 'tools' => ['enabled' => true]][$key] ?? $default;
}
function current_user(): array { return $GLOBALS['actor']; }
function enforce_https(): void {}
function csrf_check(): void {}
function audit(?int $uid, ?int $agent, string $action, string $detail): void {
    $GLOBALS['audits'][] = [$uid, $agent, $action, $detail];
}
// The production JSON helpers end the request. Capture its response without ending the test.
final class ToggleResponse extends RuntimeException {}
function json_out(array $data, int $code = 200): never { throw new ToggleResponse(json_encode($data, JSON_THROW_ON_ERROR), $code); }
function json_err(string $msg, int $code = 400): never { json_out(['error' => $msg], $code); }
function check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); }

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE tool_actions (id TEXT PRIMARY KEY, tenant_id INTEGER, is_enabled INTEGER NOT NULL);
    INSERT INTO tool_actions VALUES ('shared',NULL,0), ('two',2,0), ('seven',7,0)");
require_once $root . '/lib/tools.php';
function states(): array { return db()->query('SELECT id,is_enabled FROM tool_actions ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR); }
function toggle(array $user, string $id, bool $on, int $expectedStatus, ?string $expectedAudit): void {
    global $root, $actor, $audits;
    $actor = $user;
    $audits = [];
    $expected = states();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['action' => 'toggle', 'id' => $id, 'on' => (int)$on];
    try {
        (static function () use ($root): void { require $root . '/public/tools_action.php'; })();
        throw new RuntimeException('Missing JSON response');
    } catch (ToggleResponse $r) {
        check($r->getCode() === $expectedStatus, "$id expected HTTP $expectedStatus, got " . $r->getCode());
        if ($expectedStatus === 200) {
            check(json_decode($r->getMessage(), true) === ['ok' => true, 'id' => $id, 'enabled' => $on], "$id toggle response");
            $expected[$id] = (int)$on;
        }
    }
    check(states() === $expected, "$id catalogue state");
    check(array_column($audits, 2) === ($expectedAudit === null ? [] : [$expectedAudit]), "$id audit actions");
    if ($expectedAudit !== null) check($audits[0][0] === $user['id'] && $audits[0][1] === null, "$id audit actor");
}

$admin = ['id' => 12, 'tenant_id' => 2, 'role' => 'admin'];
$house = ['id' => 11, 'tenant_id' => 1, 'role' => 'admin'];
$tech = ['id' => 13, 'tenant_id' => 1, 'role' => 'tech'];
toggle($admin, 'shared', true, 403, 'tool_action_denied');
check(str_contains($audits[0][3], 'reason=shared_catalogue'), 'shared catalogue denial reason');
foreach (['shared', 'two', 'seven'] as $id) toggle($tech, $id, true, 403, 'tool_action_denied');
toggle($admin, 'seven', true, 404, null);
toggle($house, 'seven', true, 404, null);
toggle($admin, 'missing', true, 404, null);

// A caller going straight to the writer must get the same protection.
$before = states();
$actor = $admin;
check(!tool_set_enabled('shared', true), 'writer refuses a tenant admin on a shared tool');
check(!tool_set_enabled('shared', false), 'an already-disabled shared tool still requires a house admin');
check(!tool_set_enabled('seven', true), 'writer refuses a different tenant');
$actor = $tech;
check(!tool_set_enabled('shared', true), 'writer refuses a house technician');
check(states() === $before, 'refused direct writes left all switches unchanged');
check(tool_toggle_allowed($admin, ['tenant_id' => 7]) !== true, 'decision refuses another workspace');

toggle($house, 'shared', true, 200, 'tool_action_toggle');
toggle($admin, 'two', true, 200, 'tool_action_toggle');
toggle($admin, 'two', true, 200, 'tool_action_toggle');
toggle($admin, 'shared', false, 403, 'tool_action_denied');
toggle($house, 'shared', false, 200, 'tool_action_toggle');
$pdo->exec("CREATE TRIGGER failed_switch BEFORE UPDATE ON tool_actions BEGIN SELECT RAISE(ABORT,'write failed'); END");
toggle($admin, 'two', false, 409, 'tool_action_toggle_failed');
check($audits[0][3] === 'action=two reason=toggle_failed on=0', 'the failed write records the action, reason and requested state');
echo "TOOL TOGGLE SCOPE TESTS PASSED\n";
