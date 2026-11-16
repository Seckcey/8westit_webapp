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
 *   - the tour never starts by itself, and its "navigate" target exists at every point of the path;
 *   - Get set up ends on the new computer's own page, with Connect, its alerts and its updates beside it;
 *   - Home's one-time "Find your way around" card (D11): who sees it, where its rows go, and that "Got it"
 *     (public/find_your_way.php) puts it away for that one person only.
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
$real = ['public/index.php', 'public/onboarding.php', 'public/find_your_way.php', 'lib/onboarding.php', 'lib/home.php', 'lib/freshness.php', 'lib/suite_preferences.php',
    'resources/views/home_first_steps.php', 'resources/views/home_recent_endpoints.php', 'resources/views/home_find_your_way.php'];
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
function csrf_check(): void { if (($_POST['csrf'] ?? '') !== 'synthetic-csrf') { http_response_code(403); exit; } }
function time_ago(?string $utc): string { return $utc ? 'recently' : 'never'; }
function mp_nav_icon(string $name): string { return '<svg class="nav-ico"></svg>'; }
function layout_header(string $title, ?array $user): void { echo '<title>' . e($title) . '</title>'; }
function layout_footer(): void {}
function suite_issuer_base_url(): string { return 'https://id.example.test'; }
function suite_logout_url(): string { return 'https://id.example.test/logout.php'; }
function alerts_list(string $status, int $limit, bool $withAgents): array { return []; }
function alerts_enabled(): bool { return true; }
function agent_is_online_with_presence(array $a, array $presence): bool { return false; }
function agent_is_online(array $a): bool { return true; }
function mp_remote_latest_receipt(PDO $p, int $tenantId, int $agentId): ?array { return null; }
function mp_remote_access_decision(array $agent, ?array $receipt = null, ?bool $online = null, ?int $now = null): array {
    return $GLOBALS['test_remote'];
}
function mp_agent_platform(array $agent): string { return $GLOBALS['test_platform']; }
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
function mp_active_tenant_write(PDO $p, int $tenantId, callable $write): mixed { return $write($p); }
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
$GLOBALS['test_remote'] = $input['remote'] ?? ['state' => 'blocked'];
$GLOBALS['test_platform'] = $input['platform'] ?? 'windows';
$_GET = $input['get'];
$_SERVER['REQUEST_METHOD'] = $input['method'] ?? 'GET';
$_POST = $input['post'] ?? [];
$_SESSION = [];
register_shutdown_function(static function (): void {
    // what the page left in the per-person presentation table, for the page that writes it
    $rows = db()->query('SELECT tenant_id, user_id, tutorial_key, status FROM onboarding_tutorial_state ORDER BY tenant_id, user_id, tutorial_key')->fetchAll();
    echo "\n__TEST_STATE__" . json_encode(['status' => http_response_code() ?: 200, 'rows' => $rows]);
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
CREATE TABLE onboarding_tutorial_state (tenant_id INTEGER, user_id INTEGER, tutorial_key TEXT, tutorial_version INTEGER, status TEXT, last_scene TEXT,
    PRIMARY KEY (tenant_id, user_id, tutorial_key));
CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER);
INSERT INTO tenants VALUES (1, 'Example House', 'active'), (7, 'Example MSP', 'active');
INSERT INTO users VALUES (1, 1), (3, 7), (4, 7);
";
$newMsp = $schema . "INSERT INTO tenant_provision_requests VALUES (7);";
$client = static fn(int $id, string $name): string => "INSERT INTO clients VALUES ($id, 7, '$name', '2026-11-01 10:00:00');";
$tour = static fn(string $status): string => "INSERT INTO onboarding_tutorial_state VALUES (7, 3, 'first_endpoint', 1, '$status', 'welcome');";
$admin = ['id' => 3, 'tenant_id' => 7, 'role' => 'admin', 'username' => 'synthetic', 'full_name' => 'Avery Example'];
$tech = ['id' => 4, 'tenant_id' => 7, 'role' => 'tech', 'username' => 'synthetic-tech', 'full_name' => 'Jordan Example'];
$house = ['id' => 1, 'tenant_id' => 1, 'role' => 'admin', 'username' => 'synthetic-house', 'full_name' => 'Sam Example'];

$open = static function (string $page, array $user, string $sql, array $get = [], string $method = 'GET', array $post = [], string $expectLog = '', array $extra = []) use ($root): array {
    $arg = base64_encode(json_encode(compact('page', 'user', 'sql', 'get', 'method', 'post') + $extra, JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $root . '/run.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]); $html = stream_get_contents($pipes[1]); fclose($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    proc_close($proc);
    // a page may print nothing on stderr, except the one log line a check says it expects
    if (($expectLog === '' ? $err !== '' : !str_contains($err, $expectLog)) || !str_contains($html, '__TEST_STATE__')) throw new RuntimeException("$page failed: " . $err . $html);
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
    && str_contains($setup['html'], 'data-mp-tour="onboarding-computer" href="agent.php?id=900">Show me my computer</a>') && substr_count($setup['html'], 'btn-primary') === 1);
run_check('everything done: setup ends on the new computer\'s own page, with its alerts and its updates (its client\'s lists) beside it',
    str_contains($setup['html'], '<li><a href="alerts.php?client=51">Its alerts</a>:')
    && str_contains($setup['html'], '<li><a href="patches.php?client=51">Its updates</a>:') && !str_contains($setup['html'], 'href="computers.php"'));
// Connect: offered and worded exactly as the computer's own page offers its button (lib/computer_head.php),
// from the same decision for that computer; no button there, no pointer here.
$connectCase = static fn(array $remote, string $platform): string => $open('onboarding.php', $admin, $done, [], 'GET', [], '',
    ['remote' => $remote, 'platform' => $platform])['html'];
run_check('Connect: a session may start, so the pointer is Connect, to that computer\'s remote page',
    str_contains($connectCase(['state' => 'ready', 'launch_allowed' => true], 'windows'), '<li><a href="remote.php?id=900">Connect</a>: work on the computer from Milepost.</li>'));
run_check('Connect: a Windows computer that is not ready gets Set up remote access, as on its page',
    str_contains($connectCase(['state' => 'blocked', 'launch_allowed' => false], 'windows'), '<li><a href="remote.php?id=900">Set up remote access</a>: what it needs before you can connect to it from Milepost.</li>'));
run_check('Connect: a Mac whose person accepts gets Connect (attended)',
    str_contains($connectCase(['state' => 'attended', 'launch_allowed' => false, 'attended_launch_allowed' => true], 'macos'), '>Connect (attended)</a>: work on the computer from Milepost.'));
run_check('Connect: a Mac still being verified gets Remote setup',
    str_contains($connectCase(['state' => 'verification_required', 'launch_allowed' => false], 'macos'), '>Remote setup</a>: what it needs before you can connect to it from Milepost.'));
foreach (['linux' => ['state' => 'blocked', 'launch_allowed' => false], 'unknown' => ['state' => 'blocked'], 'macos' => ['state' => 'blocked', 'launch_allowed' => false]] as $platform => $remote) {
    $html = $connectCase($remote, $platform);
    run_check("Connect: a $platform computer whose page offers no remote button gets no pointer, and the rest stays",
        !str_contains($html, 'remote.php') && str_contains($html, '<li><a href="alerts.php?client=51">Its alerts</a>:'));
}
$moved = $waiting . "INSERT INTO agents VALUES (901, 1, 7, 51, 'EX-MOVED', '', '2026-11-10 09:00:00', 60, 0);";
run_check('a first computer held by the house during a suspension: setup still says done, and opens the computer list',
    str_contains(($movedSetup = $open('onboarding.php', $admin, $moved))['html'], 'data-mp-tour="onboarding-computer" href="computers.php">Show me my computer</a>')
    && !str_contains($movedSetup['html'], 'remote.php') && !str_contains($movedSetup['html'], 'EX-MOVED'));
$archived = $waiting . "INSERT INTO agents VALUES (902, 7, NULL, 51, 'EX-OLD', '', '2026-11-10 09:00:00', 60, 1), (903, 7, NULL, 0, 'EX-NEW', '', '2026-11-11 09:00:00', 60, 0);";
$archivedSetup = $open('onboarding.php', $admin, $archived, [], 'GET', [], '', ['remote' => ['state' => 'ready', 'launch_allowed' => true]]);
run_check('an archived computer is passed over, and a computer with no client opens the lists for every client',
    str_contains($archivedSetup['html'], 'href="agent.php?id=903">Show me my computer</a>')
    && str_contains($archivedSetup['html'], '<li><a href="alerts.php">Its alerts</a>:') && str_contains($archivedSetup['html'], '<li><a href="patches.php">Its updates</a>:'));
run_check('a computer with no client gets no Connect pointer, even when a session could start (remote.php opens a computer through its client)',
    !str_contains($archivedSetup['html'], 'remote.php'));
run_check('everything done: the tour\'s navigate target still exists, on the step that is left',
    str_contains($step($setup['html'], 3), 'data-mp-tour="onboarding-navigate">Invite a teammate</a>') && substr_count($setup['html'], 'data-mp-tour="onboarding-navigate"') === 1);
$home = $open('index.php', $admin, $done . $tour('active'));
run_check('everything done: Home opens even with a tour still marked active', $home['status'] === 200 && !str_contains($home['html'], 'data-mp-onboarding-reminder'));

// ── The house workspace is not on the guided path ──────────────────────────────────────────────────
$home = $open('index.php', $house, $schema);
run_check('house workspace: Home opens with the plain addresses',
    $home['status'] === 200 && str_contains($home['html'], 'href="clients.php?add=1"') && !str_contains($home['html'], 'onboarding=1'));
run_check('house workspace: Get set up sends its administrator to Home', $open('onboarding.php', $house, $schema)['status'] === 302);

// ── Home's one-time "Find your way around" card (D11) ────────────────────────────────────────────
$card = static function (string $html): string {
    $at = strpos($html, '<section class="home-panel home-find-way"');
    return $at === false ? '' : substr($html, $at, (int)strpos($html, '</section>', $at) - $at + 10);
};
$working = $done . "INSERT INTO agents VALUES (904, 7, NULL, 50, 'EX-RECEPTION', 'Reception', '2026-11-12 09:00:00', 60, 0);";
$techHome = $open('index.php', $tech, $working);
$found = $card($techHome['html']);
run_check('a technician gets the card on Home, right under the greeting',
    $found !== '' && strpos($techHome['html'], 'id="home-greeting"') < strpos($techHome['html'], 'data-home-find-way')
    && strpos($techHome['html'], 'data-home-find-way') < strpos($techHome['html'], 'class="home-number-tiles"'));
run_check('the card has four rows: Needs attention, a computer\'s page, Scripts and fixes, and Ctrl K',
    substr_count($found, '<article class="home-work-row">') === 4
    && strpos($found, '<h3>Needs attention</h3>') < strpos($found, '<h3>A computer\'s page</h3>')
    && strpos($found, '<h3>A computer\'s page</h3>') < strpos($found, '<h3>Scripts and fixes</h3>')
    && strpos($found, '<h3>Scripts and fixes</h3>') < strpos($found, '<kbd data-mp-palette-key>Ctrl K</kbd>'));
run_check('each row is one click: the list, the computer that checked in most recently, the scripts, and search',
    str_contains($found, 'href="work_queue.php">Open') && str_contains($found, 'href="agent.php?id=904">Open Reception</a>')
    && str_contains($found, 'href="automation.php">Open') && str_contains($found, '<button type="button" class="btn btn-ghost btn-sm home-review" data-mp-palette-open>Search</button>'));
run_check('"Got it" posts the page\'s CSRF token to find_your_way.php, and the card adds no filled button to Home',
    str_contains($found, '<form method="post" action="find_your_way.php"><input type="hidden" name="csrf" value="synthetic-csrf"><button type="submit" class="btn btn-ghost btn-sm">Got it</button></form>')
    && !str_contains($found, 'btn-primary'));
$connected = "INSERT INTO audit_log VALUES (1, 7, 4, 900, 'remote_open', '2026-11-12 10:00:00');";
run_check('a computer this person last connected to is the one the card opens, before one that checked in more recently',
    str_contains($card($open('index.php', $tech, $working . $connected)['html']), 'href="agent.php?id=900">Open Front desk</a>')
    && str_contains($card($open('index.php', $admin, $working . $connected)['html']), 'href="agent.php?id=904">Open Reception</a>'));
// It waits for the MSP's first computer: a new workspace has Get set up, and nothing to find its way around yet.
run_check('with no computer yet, nobody gets the card: not a technician, nor an administrator past guided setup',
    $card($open('index.php', $tech, $newMsp)['html']) === '' && $card($open('index.php', $tech, $waiting)['html']) === ''
    && $card($open('index.php', $house, $schema)['html']) === '');
run_check('archived computers and one the house holds during a suspension do not count: still no card',
    $card($open('index.php', $tech, $waiting . "INSERT INTO agents VALUES (905, 7, NULL, 51, 'EX-GONE', '', '2026-11-10 09:00:00', 60, 1);")['html']) === ''
    && $card($open('index.php', $tech, $moved)['html']) === '');
run_check('it appears once the first computer checks in, and opens that computer',
    str_contains($card($open('index.php', $tech, $done)['html']), 'href="agent.php?id=900">Open Front desk</a>'));
$putAway = "INSERT INTO onboarding_tutorial_state VALUES (7, 4, 'find_your_way', 1, 'completed', 'complete');";
run_check('a technician who put it away does not get it again', $card($open('index.php', $tech, $working . $putAway)['html']) === '');
run_check('putting it away is this one person\'s: an administrator still gets it, and the setup tour\'s own row does not hide it',
    $card($open('index.php', $admin, $working . $putAway)['html']) !== '' && $card($open('index.php', $tech, $working . "INSERT INTO onboarding_tutorial_state VALUES (7, 4, 'first_endpoint', 1, 'completed', 'complete');")['html']) !== '');
run_check('an administrator on the guided first-run setup does not get it (Get set up is their guide), and gets it once setup is done',
    $card($open('index.php', $admin, $newMsp)['html']) === '' && $card($open('index.php', $admin, $working)['html']) !== '');
run_check('a house administrator gets it, and a viewer does not',
    $card($open('index.php', $house, $schema . "INSERT INTO agents VALUES (906, 1, NULL, 0, 'EX-HOUSE', 'House desk', '2026-11-12 09:00:00', 60, 0);")['html']) !== ''
    && $card($open('index.php', ['role' => 'viewer'] + $tech, $working)['html']) === '');

// "Got it"
$gotIt = $open('find_your_way.php', $tech, $working, [], 'POST', ['csrf' => 'synthetic-csrf']);
run_check('"Got it" puts the card away for that person, under its own key, and goes back to Home',
    $gotIt['status'] === 303 && $gotIt['rows'] === [['tenant_id' => 7, 'user_id' => 4, 'tutorial_key' => 'find_your_way', 'status' => 'completed']]);
run_check('"Got it" twice is the same as once, and leaves the setup tour\'s row alone',
    ($twice = $open('find_your_way.php', $tech, $working . $putAway . $tour('active'), [], 'POST', ['csrf' => 'synthetic-csrf']))['status'] === 303
    && $twice['rows'] === [['tenant_id' => 7, 'user_id' => 3, 'tutorial_key' => 'first_endpoint', 'status' => 'active'], ['tenant_id' => 7, 'user_id' => 4, 'tutorial_key' => 'find_your_way', 'status' => 'completed']]);
run_check('without the form\'s token nothing is written', ($noToken = $open('find_your_way.php', $tech, $working, [], 'POST', ['csrf' => 'wrong']))['status'] === 403 && $noToken['rows'] === []);
run_check('a plain visit writes nothing and goes back to Home', ($visit = $open('find_your_way.php', $tech, $working))['status'] === 303 && $visit['rows'] === []);
run_check('a viewer, who never gets the card, writes nothing',
    ($viewerPost = $open('find_your_way.php', ['role' => 'viewer'] + $tech, $working, [], 'POST', ['csrf' => 'synthetic-csrf']))['status'] === 303 && $viewerPost['rows'] === []);
run_check('a person who is not of this MSP cannot put it away for it (the owner check)',
    ($stranger = $open('find_your_way.php', ['id' => 99] + $tech, $working, [], 'POST', ['csrf' => 'synthetic-csrf'], 'find_your_way: the card could not be put away (RuntimeException)'))['status'] === 303
    && $stranger['rows'] === []);

echo $failed === 0 ? "FIRST RUN PAGES TESTS: $passed passed, 0 failed\n" : "FIRST RUN PAGES TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
