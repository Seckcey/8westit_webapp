<?php
/**
 * The first-run path, through the real pages: public/index.php (Home) and public/onboarding.php (Get set
 * up), with the real lib/onboarding.php, lib/home.php and the real route view, against a small SQLite
 * database. Only the shell, sign-in and the unrelated readers are stand-ins.
 *
 * What it proves:
 *   - a brand-new MSP's administrator can open Home (it is not a redirect to Get set up), and Home's
 *     first steps stay on the guided path;
 *   - Home redirects only while a tour the person started is still running (a saved, active position);
 *   - Home and Get set up name step 1 the same way and send step 2 to the same address;
 *   - the tour never starts by itself, and its "navigate" target exists at every point of the path.
 */
declare(strict_types=1);
require_once __DIR__ . '/page_head_standin.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$failed = 0; $passed = 0;
function run_check(string $label, bool $ok): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $label\n"; } else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}

$root = sys_get_temp_dir() . '/mp-first-run-' . bin2hex(random_bytes(8));
mkdir($root . '/public', 0700, true); mkdir($root . '/lib', 0700); mkdir($root . '/resources/views', 0700, true);
$real = ['public/index.php', 'public/onboarding.php', 'lib/onboarding.php', 'lib/home.php', 'lib/freshness.php',
    'resources/views/home_first_steps.php', 'resources/views/home_recent_endpoints.php'];
foreach ($real as $file) copy(dirname(__DIR__) . '/' . $file, $root . '/' . $file);
$standIns = ['lib/render.php', 'lib/tenancy.php', 'lib/realtime.php', 'lib/patch.php', 'lib/work_queue.php', 'lib/ai.php', 'run.php'];
register_shutdown_function(static function () use ($root, $real, $standIns): void {
    foreach (array_merge($real, $standIns) as $file) @unlink($root . '/' . $file);
    foreach (['resources/views', 'resources', 'public', 'lib', ''] as $dir) @rmdir(rtrim($root . '/' . $dir, '/'));
});

file_put_contents($root . '/lib/render.php', <<<'PHP'
<?php
const MP_ASSET_VER = 'synthetic';
function enforce_https(): void {}
function require_login(): array { return $GLOBALS['test_user']; }
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function db(): PDO {
    static $p;
    if ($p) return $p;
    $p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec($GLOBALS['test_sql']);
    return $p;
}
function csrf_token(): string { return 'synthetic-csrf'; }
function time_ago(?string $utc): string { return $utc ? 'recently' : 'never'; }
function mp_nav_icon(string $name): string { return '<svg class="nav-ico"></svg>'; }
function layout_header(string $title, ?array $user): void { echo '<title>' . e($title) . '</title>'; }
function layout_footer(): void {}
function suite_issuer_base_url(): string { return 'https://id.example.test'; }
function suite_logout_url(): string { return 'https://id.example.test/logout.php'; }
function alerts_list(string $status, int $limit, bool $withAgents): array { return []; }
function alerts_enabled(): bool { return true; }
function agent_is_online_with_presence(array $a, array $presence): bool { return false; }
PHP . "
" . page_head_source());
file_put_contents($root . '/lib/tenancy.php', <<<'PHP'
<?php
const MP_SINGLE_TENANT_ID = 1;
class TenantScopeMissing extends RuntimeException {}
class TenantNotScoped extends LogicException {}
function tenant_require(): int { return (int)$GLOBALS['test_user']['tenant_id']; }
function tenant_effective(): ?int { return tenant_require(); }
function tenant_prepare(PDO $p, string $sql, ?int $tenantId = null): PDOStatement { return $p->prepare($sql); }
function tenant_query(PDO $p, string $sql, array $args = [], ?int $tenantId = null): PDOStatement { $s = $p->prepare($sql); $s->execute($args); return $s; }
function mp_house_reclaim_client_row_reserved(array $row): bool { return false; }
PHP);
file_put_contents($root . '/lib/realtime.php', "<?php\nfunction rt_enabled(): bool { return false; }\nfunction rt_presence(array \$ids, ?int \$tenantId = null): array { return []; }\n");
file_put_contents($root . '/lib/patch.php', "<?php\nfunction patch_enabled(): bool { return false; }\nfunction patch_fleet(): array { return []; }\n");
file_put_contents($root . '/lib/work_queue.php', "<?php\nfunction work_queue_recent_failed_jobs(int \$n): array { return []; }\nfunction work_queue_snapshot(array \$alerts, array \$patch, array \$agents, array \$jobs, bool \$patchOn): array { return ['items' => [], 'truncated' => false]; }\n");
file_put_contents($root . '/lib/ai.php', "<?php\nfunction ai_enabled(): bool { return false; }\n");
file_put_contents($root . '/run.php', <<<'PHP'
<?php
$input = json_decode(base64_decode($argv[1]), true, 16, JSON_THROW_ON_ERROR);
$GLOBALS['test_user'] = $input['user'];
$GLOBALS['test_sql'] = $input['sql'];
$_GET = $input['get'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SESSION = [];
register_shutdown_function(static function (): void {
    echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200]);
});
require __DIR__ . '/public/' . $input['page'];
PHP);

$schema = "
CREATE TABLE tenants (id INTEGER PRIMARY KEY, name TEXT, status TEXT);
CREATE TABLE tenant_provision_requests (tenant_id INTEGER);
CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, created_at TEXT);
CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY, client_id INTEGER, is_active INTEGER, expires_at TEXT);
CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, origin_tenant_id INTEGER, client_id INTEGER, hostname TEXT,
    display_name TEXT, last_seen_at TEXT, heartbeat_secs INTEGER, is_archived INTEGER DEFAULT 0);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, created_at TEXT);
CREATE TABLE onboarding_tutorial_state (tenant_id INTEGER, user_id INTEGER, tutorial_key TEXT, tutorial_version INTEGER, status TEXT, last_scene TEXT);
INSERT INTO tenants VALUES (1, 'Example House', 'active'), (7, 'Example MSP', 'active');
";
$newMsp = $schema . "INSERT INTO tenant_provision_requests VALUES (7);";
$client = static fn(int $id, string $name): string => "INSERT INTO clients VALUES ($id, 7, '$name', '2026-11-01 10:00:00');";
$tour = static fn(string $status): string => "INSERT INTO onboarding_tutorial_state VALUES (7, 3, 'first_endpoint', 1, '$status', 'welcome');";
$admin = ['id' => 3, 'tenant_id' => 7, 'role' => 'admin', 'username' => 'synthetic', 'full_name' => 'Avery Example'];
$tech = ['id' => 4, 'tenant_id' => 7, 'role' => 'tech', 'username' => 'synthetic-tech', 'full_name' => 'Jordan Example'];
$house = ['id' => 1, 'tenant_id' => 1, 'role' => 'admin', 'username' => 'synthetic-house', 'full_name' => 'Sam Example'];

$open = static function (string $page, array $user, string $sql, array $get = []) use ($root): array {
    $arg = base64_encode(json_encode(compact('page', 'user', 'sql', 'get'), JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $html = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    if ($err !== '' || !str_contains($html, '__TEST_STATE__')) throw new RuntimeException("$page failed: " . $err . $html);
    [$html, $state] = explode('__TEST_STATE__', $html, 2);
    return ['html' => trim($html)] + json_decode($state, true, 16, JSON_THROW_ON_ERROR);
};
/** The route's <li> for step $n (1-based). */
$step = static function (string $html, int $n): string {
    $route = substr($html, (int)strpos($html, '<ol class="mp-route"'));
    preg_match_all('#<li\b.*?</li>#s', $route, $m);
    return $m[0][$n - 1] ?? '';
};
/** A step's words and its button's address, with the list's own details left out. */
$says = static function (string $li): string {
    preg_match('#<div class="mp-route-copy">(.*?)</div>#s', $li, $copy);
    preg_match('#<a class="[^"]*" href="([^"]*)"#', $li, $link);
    return trim((string)preg_replace('/\s+/', ' ', strip_tags($copy[1] ?? ''))) . ' -> ' . ($link[1] ?? 'no button');
};

// ── A brand-new MSP: nothing set up, and the tour was never started ─────────────────────────────────
$home = $open('index.php', $admin, $newMsp);
run_check('brand-new MSP: Home opens (it is not a redirect to Get set up)', $home['status'] === 200 && str_contains($home['html'], '<title>Home</title>'));
run_check('brand-new MSP: Home shows the first steps, with step 1 current',
    str_contains($home['html'], 'data-home-first-steps') && str_contains($step($home['html'], 1), 'class="is-now"'));
run_check('brand-new MSP: Home\'s "Add client" buttons both stay on the guided path',
    substr_count($home['html'], 'href="clients.php?onboarding=1"') === 2 && !str_contains($home['html'], 'clients.php?add=1'));
run_check('brand-new MSP: no reminder to continue a tour nobody started', !str_contains($home['html'], 'data-mp-onboarding-reminder'));
run_check('brand-new MSP: Home has one filled button', substr_count($home['html'], 'btn-primary') === 1);

$setup = $open('onboarding.php', $admin, $newMsp);
run_check('brand-new MSP: Get set up opens', $setup['status'] === 200 && str_contains($setup['html'], '<title>Get set up</title>')
    && str_contains($setup['html'], '<h1>Get set up</h1>') && str_contains($setup['html'], 'Three steps and Example MSP is looking after its first computer.'));
run_check('brand-new MSP: the two pages say the same thing at every step',
    $says($step($home['html'], 1)) === $says($step($setup['html'], 1)) && $says($step($home['html'], 2)) === $says($step($setup['html'], 2))
    && $says($step($home['html'], 3)) === $says($step($setup['html'], 3)) && $says($step($setup['html'], 1)) !== ' -> no button');
run_check('brand-new MSP: the tour does not start by itself', str_contains($setup['html'], 'data-autostart="0"'));
run_check('brand-new MSP: the tour starts when asked', str_contains($open('onboarding.php', $admin, $newMsp, ['tour' => '1'])['html'], 'data-autostart="1"'));
run_check('brand-new MSP: the tour\'s target is step 1\'s button',
    str_contains($step($setup['html'], 1), 'data-mp-tour="onboarding-navigate">Add client</a>') && substr_count($setup['html'], 'data-mp-tour="onboarding-navigate"') === 1);

// ── Home never redirects: a tour that is still running gets a reminder that continues it ────────────
// "Finished the intro, then opened Home": the tour ended normally before any computer checked in, which
// is saved as "active". Home must open, every time.
$running = $open('index.php', $admin, $newMsp . $tour('active'));
run_check('finished the intro, then opened Home: Home opens, it is not a redirect to Get set up',
    $running['status'] === 200 && str_contains($running['html'], '<title>Home</title>') && str_contains($running['html'], 'Let’s connect your first computer.'));
run_check('a tour still running: Home offers to continue it, once, and offers nothing else in its place',
    str_contains($running['html'], 'data-mp-onboarding-reminder') && substr_count($running['html'], 'href="onboarding.php?tour=1">Continue the tour</a>') === 1
    && !str_contains($running['html'], '>Continue setup</a>'));
run_check('a tour still running: Home still has one filled button', substr_count($running['html'], 'btn-primary') === 1);
run_check('a tour still running: opened again, Home opens again', $open('index.php', $admin, $newMsp . $tour('active'))['status'] === 200);
run_check('a tour still running, with a client added: Home opens and names the next step',
    ($withClient = $open('index.php', $admin, $newMsp . $client(50, 'Example Dental') . $tour('active')))['status'] === 200 && str_contains($withClient['html'], 'Next: connect its first computer.')
    && str_contains($withClient['html'], 'href="onboarding.php?tour=1">Continue the tour</a>'));
run_check('no tour started: Home has no reminder at all', !str_contains($home['html'], 'data-mp-onboarding-reminder') && !str_contains($home['html'], 'Continue the tour'));
run_check('a technician never gets the reminder, whatever is saved',
    !str_contains($open('index.php', $tech, $newMsp . $tour('active'))['html'], 'data-mp-onboarding-reminder'));
foreach (['paused', 'skipped'] as $status) {
    $aside = $open('index.php', $admin, $newMsp . $tour($status));
    run_check("tour $status: Home opens, with the reminder that opens the route and not the tour",
        $aside['status'] === 200 && str_contains($aside['html'], 'data-mp-onboarding-reminder')
        && str_contains($aside['html'], 'href="onboarding.php">Continue setup</a>') && !str_contains($aside['html'], 'tour=1'));
    run_check("tour $status: Home still has one filled button", substr_count($aside['html'], 'btn-primary') === 1);
}
run_check('a technician of the new MSP: Home opens, and nothing offers Add client',
    ($t = $open('index.php', $tech, $newMsp))['status'] === 200 && !str_contains($t['html'], 'clients.php?'));
run_check('a technician of the new MSP: Get set up sends them to Home', $open('onboarding.php', $tech, $newMsp)['status'] === 302);

// ── One client: both pages name it and open Add a computer for it ───────────────────────────────────
$one = $newMsp . $client(50, 'Example Dental');
$home = $open('index.php', $admin, $one); $setup = $open('onboarding.php', $admin, $one);
run_check('one client: both pages show its name under the done step',
    str_contains($step($home['html'], 1), '<p>Example Dental</p>') && $says($step($home['html'], 1)) === $says($step($setup['html'], 1)));
run_check('one client: both pages open Add a computer for it, on the path',
    str_contains($step($setup['html'], 2), 'href="deploy.php?onboarding=1&amp;client_id=50"') && $says($step($home['html'], 2)) === $says($step($setup['html'], 2)));
run_check('one client: the tour\'s target is step 2\'s button', str_contains($step($setup['html'], 2), 'data-mp-tour="onboarding-navigate">Add computer</a>'));

// ── Several clients: both pages count them, and neither picks one ──────────────────────────────────
$two = $one . $client(51, 'Example Bakery');
$home = $open('index.php', $admin, $two); $setup = $open('onboarding.php', $admin, $two);
run_check('several clients: both pages say "2 clients"',
    str_contains($step($home['html'], 1), '<p>2 clients</p>') && str_contains($step($setup['html'], 1), '<p>2 clients</p>'));
run_check('several clients: both pages ask which client, at the same address',
    str_contains($step($setup['html'], 2), 'href="deploy.php?onboarding=1"') && $says($step($home['html'], 2)) === $says($step($setup['html'], 2)));

// ── A setup link is waiting: both pages continue it ────────────────────────────────────────────────
$waiting = $two . "INSERT INTO enrollment_keys VALUES (60, 51, 1, NULL);";
$home = $open('index.php', $admin, $waiting); $setup = $open('onboarding.php', $admin, $waiting);
run_check('a waiting link: both pages say so and continue that link',
    str_contains($step($setup['html'], 2), 'Waiting for the first computer to check in.')
    && str_contains($step($setup['html'], 2), 'href="deploy.php?onboarding=1&amp;resume=60"') && str_contains($step($setup['html'], 2), '>Continue setup</a>')
    && $says($step($home['html'], 2)) === $says($step($setup['html'], 2)));
run_check('a waiting link: Get set up shows the waiting card with the tour\'s targets',
    str_contains($setup['html'], 'data-mp-tour="onboarding-wait"') && str_contains($setup['html'], 'data-mp-tour="onboarding-poll"'));
run_check('an expired or switched-off link is not waiting',
    !str_contains($open('onboarding.php', $admin, $two . "INSERT INTO enrollment_keys VALUES (61, 51, 0, NULL), (62, 51, 1, '2020-01-01 00:00:00');")['html'], 'Continue setup'));

// ── The first computer has checked in: everything is done ──────────────────────────────────────────
$done = $waiting . "INSERT INTO agents VALUES (900, 7, NULL, 51, 'EX-FRONT', 'Front desk', '2026-11-10 09:00:00', 60, 0);";
$setup = $open('onboarding.php', $admin, $done);
run_check('everything done: steps 1 and 2 are green and the success card has the one filled button',
    str_contains($step($setup['html'], 1), 'class="is-done"') && str_contains($step($setup['html'], 2), 'class="is-done"')
    && str_contains($setup['html'], 'data-mp-tour="onboarding-dashboard" href="computers.php">Show me my computer</a>') && substr_count($setup['html'], 'btn-primary') === 1);
run_check('everything done: the tour\'s navigate target still exists, on the step that is left',
    str_contains($step($setup['html'], 3), 'data-mp-tour="onboarding-navigate">Invite a teammate</a>') && substr_count($setup['html'], 'data-mp-tour="onboarding-navigate"') === 1);
$home = $open('index.php', $admin, $done . $tour('active'));
run_check('everything done: Home opens even with a tour still marked active', $home['status'] === 200 && !str_contains($home['html'], 'data-mp-onboarding-reminder'));

// ── The house workspace is not on the guided path ──────────────────────────────────────────────────
$home = $open('index.php', $house, $schema);
run_check('house workspace: Home opens with the plain addresses',
    $home['status'] === 200 && str_contains($home['html'], 'href="clients.php?add=1"') && !str_contains($home['html'], 'onboarding=1'));
run_check('house workspace: Get set up sends its administrator to Home', $open('onboarding.php', $house, $schema)['status'] === 302);

echo $failed === 0 ? "FIRST RUN PAGES TESTS: $passed passed, 0 failed\n" : "FIRST RUN PAGES TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
