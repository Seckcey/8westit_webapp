<?php
/**
 * Setup links are administrators' to list, reopen and switch on or off (Frankie, 2026-11-11: "only
 * admin"). CLI only and HERMETIC.
 *
 *   php portal/tests/setup_links_admin_only_test.php
 *
 * Runs the real public/deploy.php (Add a computer) with the real lib/computer_setup.php,
 * lib/enrollment_evidence.php, lib/installer_delivery.php and lib/linux_installer.php, against a small
 * SQLite database. Sign-in, the page shell and the tenancy seam are stand-ins. Each request is its own
 * PHP process and the session is carried from one to the next, as a browser's cookie would.
 *
 * A technician, on every path:
 *   - sees no list of setup links and no Continue setup or Turn off/Turn on;
 *   - cannot reopen a link by its number in the address (deploy.php?resume=N), their own workspace's
 *     or anyone's: step 3, the download address and the link itself are not shown;
 *   - cannot switch a link off or back on by a hand-made request;
 *   - can still make a link for a computer and use it on the screen where it was made, including that
 *     screen's own reloads, in the same session, for four hours, and no other link.
 * An administrator can still do all of it.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/page_head_standin.php';

$failed = 0; $passed = 0;
function links_check(string $label, bool $ok): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$root = sys_get_temp_dir() . '/mp-setup-links-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700); mkdir($root . '/resources/views', 0700, true);
// resources/views/setup_not_showing.php is the "It didn't show up?" help that step 3 of the real page includes.
$real = ['public/deploy.php', 'lib/computer_setup.php', 'lib/enrollment_evidence.php', 'lib/installer_delivery.php', 'lib/linux_installer.php',
    'resources/views/setup_not_showing.php'];
foreach ($real as $file) copy(dirname(__DIR__) . '/' . $file, $root . '/' . $file);
$standIns = ['lib/render.php', 'lib/tenancy.php', 'lib/managed_customer.php', 'lib/onboarding.php', 'run.php', 'test.sqlite'];
$standIns[] = install_page_help_fixture($root);
register_shutdown_function(static function () use ($root, $real, $standIns): void {
    foreach (array_merge($real, $standIns) as $file) @unlink($root . '/' . $file);
    @rmdir($root . '/public'); @rmdir($root . '/lib'); @rmdir($root . '/resources/views'); @rmdir($root . '/resources'); @rmdir($root);
});

file_put_contents($root . '/lib/render.php', <<<'PHP'
<?php
const MP_ASSET_VER = 'synthetic';
function enforce_https(): void {}
function require_login(): array { return $GLOBALS['test_user']; }
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function cfg(string $key, mixed $default = null): mixed {
    // legacy delivery: the link carries the key itself, so a leak of either would show in the page
    $config = ['base_url' => 'https://milepost.example.test', 'app_secret' => str_repeat('s', 64)];
    return $config[$key] ?? $default;
}
function db(): PDO {
    static $p;
    if ($p) return $p;
    $p = new PDO('sqlite:' . dirname(__DIR__) . '/test.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->sqliteCreateFunction('UTC_TIMESTAMP', static fn(): string => gmdate('Y-m-d H:i:s'));
    return $p;
}
function csrf_check(): void { if (($_POST['csrf'] ?? '') !== 'synthetic-csrf') { http_response_code(403); exit('CSRF'); } }
function csrf_token(): string { return 'synthetic-csrf'; }
function audit(...$args): void { $GLOBALS['audits'][] = $args[2] . ' ' . ($args[3] ?? ''); }
function layout_header(string $title, ?array $user, ...$rest): void { echo '<title>' . e($title) . '</title>'; }
function layout_footer(...$rest): void {}
PHP . "\n" . page_head_source());
file_put_contents($root . '/lib/tenancy.php', <<<'PHP'
<?php
const MP_SINGLE_TENANT_ID = 1;
class TenantLifecycleInvalid extends RuntimeException {}
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
/**
 * Two things SQLite cannot read as MySQL writes them. Row locks: the words are dropped. And the
 * administrator's "switch off", which MySQL writes as an UPDATE with a JOIN: the same rule is written
 * the SQLite way (this workspace's link, or a link with no client). Nothing else is changed.
 */
function tenant_sql(string $sql): string {
    if (str_starts_with(ltrim($sql), 'UPDATE enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id SET k.is_active = 0')) {
        return 'UPDATE enrollment_keys SET is_active = 0 WHERE id = ? AND (client_id IN (SELECT id FROM clients WHERE tenant_id = ?) OR client_id IS NULL)';
    }
    return preg_replace('/\s+FOR UPDATE\b/i', '', $sql);
}
function tenant_prepare(PDO $p, string $sql, ?int $tenantId = null): PDOStatement { return $p->prepare(tenant_sql($sql)); }
function tenant_query(PDO $p, string $sql, array $args = [], ?int $tenantId = null): PDOStatement { $s = $p->prepare(tenant_sql($sql)); $s->execute($args); return $s; }
function mp_house_reclaim_client_row_reserved(array $row): bool { return false; }
function mp_active_tenant_write(PDO $p, int $tenantId, callable $write): mixed { return $write($p); }
function mp_enrollment_key_activate_atomic(PDO $p, int $tenantId, int $keyId): void {
    $s = $p->prepare('UPDATE enrollment_keys SET is_active = 1 WHERE id = ? AND client_id IN (SELECT id FROM clients WHERE tenant_id = ?)');
    $s->execute([$keyId, $tenantId]);
}
PHP);
file_put_contents($root . '/lib/managed_customer.php', "<?php\n");
file_put_contents($root . '/lib/onboarding.php', <<<'PHP'
<?php
function mp_onboarding_snapshot(PDO $p, int $tenantId): array { return ['eligible' => false, 'client_created' => false, 'deployment_created' => false, 'agent_seen' => false, 'complete' => false]; }
function mp_onboarding_tutorial_default_state(): array { return ['status' => 'active', 'last_scene' => 'welcome', 'persisted' => false]; }
function mp_onboarding_presentation(PDO $p, int $tenantId, int $userId): array { return mp_onboarding_tutorial_default_state(); }
PHP);
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = $input['user'];
$GLOBALS['audits'] = [];
$_SESSION = $input['session']; $_GET = $input['get']; $_POST = $input['post'];
$_SERVER['REQUEST_METHOD'] = $input['post'] === [] ? 'GET' : 'POST';
ob_start();
register_shutdown_function(static function (): void {
    $page = (string)ob_get_clean();
    $location = null;
    foreach (function_exists('xdebug_get_headers') ? xdebug_get_headers() : [] as $h) if (stripos($h, 'Location:') === 0) $location = trim(substr($h, 9));
    echo json_encode(['status' => http_response_code() ?: 200, 'page' => $page, 'session' => $_SESSION, 'audits' => $GLOBALS['audits'],
        'keys' => db()->query('SELECT id, client_id, is_active, site, key_value FROM enrollment_keys ORDER BY id')->fetchAll()], JSON_THROW_ON_ERROR);
});
require __DIR__ . '/public/deploy.php';
PHP);

// Workspace 7 is the one under test; workspace 8 is somebody else's.
$pdo = new PDO('sqlite:' . $root . '/test.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("
CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, name TEXT, status TEXT);
CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, notes TEXT);
CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, label TEXT, site TEXT, name_prefix TEXT, tags TEXT,
    bundle_rustdesk INTEGER, expires_at TEXT, use_count INTEGER DEFAULT 0, key_value TEXT, is_active INTEGER DEFAULT 1, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, display_name TEXT, hostname TEXT, site TEXT, os_name TEXT, agent_version TEXT,
    last_seen_at TEXT, heartbeat_secs INTEGER, is_archived INTEGER DEFAULT 0);
CREATE TABLE inventory (agent_id INTEGER, updated_at TEXT);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, created_at TEXT);
INSERT INTO tenants VALUES (7, 'example-msp', 'Example MSP', 'active'), (8, 'other-msp', 'Other MSP', 'active');
INSERT INTO clients VALUES (70, 7, 'Example Dental', ''), (80, 8, 'Their Client', '');
INSERT INTO enrollment_keys (id, client_id, label, site, key_value, is_active) VALUES
    (301, 70, 'Front office', 'Front-office-site', 'made-up-key-three-zero-one', 1),
    (302, 70, 'Old link', 'Switched-off-site', 'made-up-key-three-zero-two', 0),
    (801, 80, 'Theirs', 'Their-site', 'made-up-key-eight-zero-one', 1);
");
$keyState = static function (array $r, int $id): ?int { foreach ($r['keys'] as $k) if ((int)$k['id'] === $id) return (int)$k['is_active']; return null; };

$tech = ['id' => 5, 'tenant_id' => 7, 'role' => 'tech', 'username' => 'tess'];
$otherTech = ['id' => 6, 'tenant_id' => 7, 'role' => 'tech', 'username' => 'omar'];
$admin = ['id' => 3, 'tenant_id' => 7, 'role' => 'admin', 'username' => 'avery'];
$open = static function (array $user, array $get = [], array $post = [], array $session = []) use ($root): array {
    $arg = base64_encode(json_encode(compact('user', 'get', 'post', 'session'), JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    $decoded = json_decode((string)$out, true);
    if ($err !== '' || !is_array($decoded)) throw new RuntimeException('deploy.php failed: ' . $err . $out);
    return $decoded;
};
/** Step 3 is the screen that shows a link: the download address, the copy box and the link itself. */
$showsALink = static fn(array $r): bool => str_contains($r['page'], 'download.php?') || str_contains($r['page'], 'data-setup-download')
    || str_contains($r['page'], 'id="dl-url"') || str_contains($r['page'], 'made-up-key');
$post = static fn(array $fields): array => ['csrf' => 'synthetic-csrf'] + $fields;

// ── A technician: no list ──────────────────────────────────────────────────────────────────────────
$r = $open($tech);
links_check('technician: Add a computer opens', $r['status'] === 200 && str_contains($r['page'], '<title>Add a computer</title>') && str_contains($r['page'], 'Who is this computer for?'));
links_check('technician: no list of setup links', !str_contains($r['page'], '<summary>Setup links <span') && !str_contains($r['page'], 'setup-existing'));
links_check('technician: none of the links is named', !str_contains($r['page'], 'Front-office-site') && !str_contains($r['page'], 'Switched-off-site'));
links_check('technician: no Continue setup, no Turn off or Turn on', !str_contains($r['page'], 'Continue setup') && !str_contains($r['page'], 'name="action" value="toggle"')
    && !str_contains($r['page'], '>Turn off<') && !str_contains($r['page'], '>Turn on<'));
links_check('technician: no link, key or download address anywhere on the page', !$showsALink($r));

// ── A technician: cannot reopen a link by its number ───────────────────────────────────────────────
foreach ([301 => 'a live link of their own workspace', 302 => 'a switched-off link', 801 => 'another workspace\'s link', 999 => 'a number that is no link'] as $id => $which) {
    $r = $open($tech, ['resume' => (string)$id]);
    links_check("technician: resume=$id ($which) does not open step 3", $r['status'] === 200 && !$showsALink($r) && !str_contains($r['page'], 'Connect Example Dental'));
    links_check("technician: resume=$id is answered the same way, whatever the link is",
        str_contains($r['page'], 'Setup links are reopened by an administrator.') && str_contains($r['page'], 'Who is this computer for?'));
    $r = $open($tech, ['resume' => (string)$id, 'system' => 'windows', 'onboarding' => '1']);
    links_check("technician: resume=$id with other things in the address is refused too", !$showsALink($r));
}

// ── A technician: cannot switch a link off or on ───────────────────────────────────────────────────
$r = $open($tech, [], $post(['action' => 'toggle', 'id' => '302', 'is_active' => '1']));
links_check('technician: cannot re-enable a switched-off link', $keyState($r, 302) === 0 && ($r['session']['mp_flash'][0] ?? '') === 'err'
    && str_contains((string)$r['session']['mp_flash'][1], 'Only an administrator'));
$r = $open($tech, [], $post(['action' => 'toggle', 'id' => '301', 'is_active' => '0']));
links_check('technician: cannot switch a live link off either', $keyState($r, 301) === 1 && ($r['session']['mp_flash'][0] ?? '') === 'err');
$r = $open($tech, [], $post(['action' => 'toggle', 'id' => '801', 'is_active' => '0']));
links_check('technician: cannot touch another workspace\'s link', $keyState($r, 801) === 1);

// ── A technician: can still make a link, and use it on the screen where it was made ────────────────
$r = $open($tech, ['client_id' => '70']);
links_check('technician: step 2 for a client opens', str_contains($r['page'], 'Which system does the computer use?') && str_contains($r['page'], 'Create setup link'));
$made = $open($tech, [], $post(['action' => 'create', 'client_id' => '70', 'system' => 'windows', 'site' => 'Reception']));
$newId = (int)($made['session']['mp_deploy_newkey'] ?? 0);
links_check('technician: Create setup link makes a link', $newId > 0 && $keyState($made, $newId) === 1 && count($made['keys']) === 4
    && ($made['session']['mp_flash'][0] ?? '') === 'ok' && in_array('deploy_create client=70 site=Reception bundle=0', $made['audits'], true));
$session = $made['session'];
$r = $open($tech, ['resume' => (string)$newId, 'system' => 'windows'], [], $session);
links_check('technician: the link they just made opens on step 3', $showsALink($r) && str_contains($r['page'], 'Example Dental') && str_contains($r['page'], 'data-setup-download'));
links_check('technician: still no list, Continue setup or Turn off on that screen', !str_contains($r['page'], '<summary>Setup links <span') && !str_contains($r['page'], 'name="action" value="toggle"'));
$session = $r['session'];
$r = $open($tech, ['resume' => (string)$newId, 'system' => 'windows'], [], $session);
links_check('technician: that screen\'s own reload (Refresh status) still works', $showsALink($r));
$r = $open($tech, ['resume' => '301'], [], $session);
links_check('technician: having made a link opens no other link', !$showsALink($r) && str_contains($r['page'], 'Setup links are reopened by an administrator.'));

// Only that person, in that session, and not for ever.
links_check('technician: the same link in a session that did not make it is refused', !$showsALink($open($tech, ['resume' => (string)$newId])));
links_check('another technician with the first one\'s session note is refused', !$showsALink($open($otherTech, ['resume' => (string)$newId], [], $session)));
$stale = $session; $stale['mp_deploy_own']['at'] = time() - 14401;
links_check('technician: after four hours the link no longer opens for them', !$showsALink($open($tech, ['resume' => (string)$newId], [], $stale)));
$future = $session; $future['mp_deploy_own']['at'] = time() + 3600;
links_check('technician: a note dated in the future opens nothing', !$showsALink($open($tech, ['resume' => (string)$newId], [], $future)));
foreach ([['id' => 301] + $session['mp_deploy_own'], ['id' => $newId, 'at' => (string)time(), 'uid' => 5, 'tenant' => 7], 'yes', ['id' => $newId]] as $forged) {
    $bad = $session; $bad['mp_deploy_own'] = $forged;
    $r = $open($tech, ['resume' => (string)$newId], [], $bad);
    links_check('technician: a session note of the wrong shape opens nothing (' . json_encode($forged) . ')',
        !$showsALink($r));
}
$elsewhere = $session; $elsewhere['mp_deploy_own']['tenant'] = 8;
links_check('technician: a note from another workspace opens nothing', !$showsALink($open($tech, ['resume' => (string)$newId], [], $elsewhere)));
$r = $open($tech, [], $post(['action' => 'toggle', 'id' => (string)$newId, 'is_active' => '0']), $session);
links_check('technician: cannot switch off even the link they made', $keyState($r, $newId) === 1);

// ── An administrator can still do all of it ────────────────────────────────────────────────────────
$r = $open($admin);
links_check('administrator: the list is there, with every link of this workspace and none of another',
    str_contains($r['page'], '<summary>Setup links <span') && str_contains($r['page'], 'Front-office-site') && str_contains($r['page'], 'Switched-off-site')
    && str_contains($r['page'], 'Reception') && !str_contains($r['page'], 'Their-site'));
links_check('administrator: Continue setup and Turn off/Turn on are offered', str_contains($r['page'], 'href="deploy.php?resume=301"')
    && str_contains($r['page'], 'name="action" value="toggle"') && str_contains($r['page'], '>Turn off<') && str_contains($r['page'], '>Turn on<'));
$r = $open($admin, ['resume' => '301']);
links_check('administrator: a link reopens on step 3', $showsALink($r) && str_contains($r['page'], 'Example Dental'));
$r = $open($admin, ['resume' => (string)$newId]);
links_check('administrator: the technician\'s link reopens too', $showsALink($r));
links_check('administrator: another workspace\'s link is unavailable, as before', !$showsALink($open($admin, ['resume' => '801'])));
$r = $open($admin, [], $post(['action' => 'toggle', 'id' => '301', 'is_active' => '0']));
links_check('administrator: can switch a link off', $keyState($r, 301) === 0 && ($r['session']['mp_flash'][0] ?? '') === 'ok');
$r = $open($admin, [], $post(['action' => 'toggle', 'id' => '301', 'is_active' => '1']));
links_check('administrator: and back on', $keyState($r, 301) === 1);
$r = $open($admin, [], $post(['action' => 'toggle', 'id' => '801', 'is_active' => '0']));
links_check('administrator: still cannot touch another workspace\'s link', $keyState($r, 801) === 1);

// ── The source: the three administrator-only parts are decided on the server ───────────────────────
$source = (string)file_get_contents(dirname(__DIR__) . '/public/deploy.php');
links_check('the refusal sits before the link is looked up', strpos($source, 'if (!$canAddClient && $newKeyId > 0 && $newKeyId !== $ownLinkId) {') < strpos($source, 'mp_computer_setup_find(db()'));
links_check('the toggle is refused before either direction is tried', strpos($source, "} elseif (\$action === 'toggle' && !\$canAddClient) {") < strpos($source, 'mp_enrollment_key_activate_atomic(db()'));
links_check('the list is not read for a technician', str_contains($source, "\$keys = [];\nif (\$canAddClient) \$keys = tenant_query(db(), 'SELECT k.id, k.client_id")
    || str_contains($source, "\$keys = [];\r\nif (\$canAddClient) \$keys = tenant_query(db(), 'SELECT k.id, k.client_id"));

echo $failed === 0 ? "SETUP LINKS ADMIN ONLY TESTS: $passed passed, 0 failed\n" : "SETUP LINKS ADMIN ONLY TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
