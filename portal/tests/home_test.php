<?php
/** Home truthfulness and tenant-isolation regression tests; CLI-only, disposable SQLite. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/lib/home.php';
require_once dirname(__DIR__) . '/lib/suite_preferences.php';
require_once dirname(__DIR__) . '/lib/work_queue.php';
$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "SQLite and a temporary directory are required for tenant reader tests.\n"); exit(2);
}
$root = $tmpParent . DIRECTORY_SEPARATOR . 'mp-home-' . bin2hex(random_bytes(8));
if (!mkdir($root . '/lib', 0700, true) || !mkdir($root . '/config', 0700, true)) exit(2);
register_shutdown_function(static function () use ($root, $tmpParent): void {
    $real = realpath($root);
    if ($real === false || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $tmpParent) . '/')) return;
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    @rmdir($real);
});
foreach (['bootstrap.php', 'tenancy.php'] as $file) copy(dirname(__DIR__) . '/lib/' . $file, $root . '/lib/' . $file);
file_put_contents($root . '/config/config.php', "<?php return [];\n");
require_once $root . '/lib/tenancy.php';
$failed = 0; $passed = 0;
function home_check(string $label, bool $condition): void {
    global $failed, $passed;
    if ($condition) { $passed++; echo "ok $label\n"; }
    else { $failed++; fwrite(STDERR, "FAIL $label\n"); }
}
$clients = [
    ['id' => 11, 'tenant_id' => 1, 'name' => 'Example Dental', 'created_at' => '2026-09-01 00:00:00'],
    ['id' => 12, 'tenant_id' => 1, 'name' => 'Example Studio', 'created_at' => '2026-09-02 00:00:00'],
    ['id' => 13, 'tenant_id' => 1, 'name' => 'Example Co.', 'created_at' => '2026-09-03 00:00:00'],
    ['id' => 21, 'tenant_id' => 2, 'name' => 'Private other business'],
];
$agents = [
    ['id' => 101, 'tenant_id' => 1, 'client_id' => 11, 'last_seen_at' => '2026-09-05 00:00:00', '_online' => true],
    ['id' => 102, 'tenant_id' => 1, 'client_id' => 12, 'last_seen_at' => '2026-09-05 00:00:00', '_online' => true],
    ['id' => 103, 'tenant_id' => 1, 'client_id' => 13, 'last_seen_at' => null, '_online' => false],
    ['id' => 104, 'tenant_id' => 1, 'client_id' => 13, 'last_seen_at' => '2026-09-01 00:00:00', 'is_archived' => 1],
    ['id' => 201, 'tenant_id' => 2, 'client_id' => 21, 'last_seen_at' => '2026-09-05 00:00:00', '_online' => true],
];
$setups = [
    ['id' => 500, 'tenant_id' => 1, 'client_id' => 13],
    ['id' => 999, 'tenant_id' => 2, 'client_id' => 21],
];
$queue = ['items' => [
    ['agent_id' => 101, 'kind' => 'alert', 'title' => 'Low disk space', 'severity' => 'critical', 'href' => 'agent.php?id=101&tab=timeline'],
    ['agent_id' => 102, 'kind' => 'patch', 'title' => 'A restart is waiting', 'severity' => 'warning', 'href' => 'agent.php?id=102&tab=software'],
    ['agent_id' => 201, 'kind' => 'alert', 'title' => 'Private other tenant alert', 'severity' => 'critical'],
], 'history_items' => [['agent_id' => 101, 'kind' => 'job', 'title' => 'Old failure']]];
$snap = mp_home_snapshot(1, $clients, $agents, $setups, $queue);
home_check('foreign clients, computers, setups, and work never enter Home', count($snap['clients']) === 3 && $snap['computer_count'] === 3 && $snap['attention_count'] === 2 && !str_contains(json_encode($snap), 'Private'));
home_check('an active installer is ready while unseen and archived computers do not complete setup', $snap['setup']['id'] === 13 && $snap['setup']['enrollment_id'] === 500 && $snap['setup']['href'] === 'deploy.php?resume=500' && $snap['setup_count'] === 1);
home_check('Start here preserves the issue destination and excludes command history', $snap['top_items'][0]['href'] === 'agent.php?id=101&tab=timeline' && count($snap['top_items']) === 2);
home_check('active alert beats an online connection in a client status', $snap['clients'][0]['status'] === 'Needs attention');
home_check('restart-only work has an understandable client status', $snap['clients'][1]['status'] === 'Restart waiting');
$connectedAgents = $agents;
$connectedAgents[2]['last_seen_at'] = '2026-09-05 00:00:01';
$connectedAgents[2]['_online'] = true;
$connected = mp_home_snapshot(1, $clients, $connectedAgents, $setups, $queue);
home_check('a real first check-in completes the client setup', $connected['setup'] === null && $connected['setup_count'] === 0);
home_check('a connection fact never becomes a health claim', $connected['clients'][2]['status'] === 'Computers online');
$noKey = mp_home_snapshot(1, $clients, $agents, [], $queue);
home_check('client with no active installer resumes at client selection', $noKey['setup']['href'] === 'deploy.php?client_id=13' && $noKey['setup']['description'] === 'Ready for its first computer');
$unknown = mp_home_snapshot(1, $clients, [], [], [], ['agents' => false, 'setups' => false, 'alerts' => false]);
home_check('source errors cannot become zero healthy computers or completed setup', !$unknown['can_show_empty'] && $unknown['setup'] === null && $unknown['clients'][0]['status'] === 'Connection status unavailable');
$network = mp_home_snapshot(1, [], [], [], [], [], 3);
home_check('network alerts remain visible even without computer work', $network['attention_count'] === 3 && $network['network_alerts'] === 3);
$empty = mp_home_snapshot(1, [], [], [], []);
home_check('a real empty tenant has no invented client or progress', $empty['clients'] === [] && $empty['setup'] === null && $empty['computer_count'] === 0);
$reserved = ['id' => 99, 'tenant_id' => 1, 'name' => '8 West Reclaimed Devices'];
$withReserved = mp_home_snapshot(1, [...$clients, $reserved], $agents, [...$setups, ['id' => 900, 'tenant_id' => 1, 'client_id' => 99]], $queue);
home_check('reserved house client stays visible but never becomes a setup suggestion', count($withReserved['clients']) === 4 && $withReserved['setup']['id'] === 13 && $withReserved['setup_count'] === 1 && $withReserved['clients'][3]['status'] === 'No computers assigned');
$reservedOnly = mp_home_snapshot(1, [$reserved], [], [['id' => 900, 'tenant_id' => 1, 'client_id' => 99]], []);
home_check('reserved house client cannot offer a dead-end Continue setup link', $reservedOnly['setup'] === null && $reservedOnly['setup_count'] === 0 && !$reservedOnly['clients'][0]['setup_allowed']);
$normalOtherTenant = mp_home_snapshot(2, [['id' => 99, 'tenant_id' => 2, 'name' => '8 West Reclaimed Devices']], [], [], []);
home_check('reserved-name policy does not invent a restriction in another tenant', $normalOtherTenant['setup']['id'] === 99);
$thrown = false;
try { mp_home_snapshot(0, $clients, $agents, $setups, $queue); } catch (InvalidArgumentException $e) { $thrown = true; }
home_check('missing tenant fails closed', $thrown);
$utc = strtotime('2026-09-05 02:00:00 UTC');
home_check('greeting follows the preferred timezone', mp_home_greeting(['full_name' => 'Frankie Gonzalez'], 'America/Los_Angeles', $utc) === 'Good evening, Frankie.');
home_check('greeting does not guess a name from a login email', mp_home_greeting(['email' => 'private@example.com'], 'UTC', $utc) === 'Good morning.');
$morningUtc = strtotime('2026-11-15 16:00:00 UTC');
$_SESSION = [];
home_check('a local login gets a morning greeting on the suite default clock', mp_home_greeting(['full_name' => 'Frankie Gonzalez'], mp_display_time_zone(), $morningUtc) === 'Good morning, Frankie.');
$_SESSION['suite_preferences'] = ['time_zone' => 'Europe/London'];
home_check('a valid session preference still controls the greeting', mp_home_greeting([], mp_display_time_zone(), $morningUtc) === 'Good afternoon.');
$_SESSION['suite_preferences'] = ['time_zone' => 'Not/A_Zone'];
home_check('an invalid session zone gets the suite default morning greeting', mp_home_greeting([], mp_display_time_zone(), $morningUtc) === 'Good morning.');
$_SESSION = [];
home_check('Unicode client initials remain readable', mp_home_initials('École Montréal') === 'ÉM');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, name TEXT, created_at TEXT)');
$pdo->exec('CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY, client_id INTEGER, is_active INTEGER, expires_at TEXT, key_value TEXT)');
$pdo->exec("INSERT INTO clients VALUES (11,1,'House client','2026-09-01'),(21,2,'Other tenant','2026-09-01')");
$pdo->exec("INSERT INTO enrollment_keys VALUES
    (501,11,1,NULL,'must-never-leave'),(502,11,0,NULL,'must-never-leave'),
    (503,11,1,'2026-09-04 23:59:59','must-never-leave'),(504,11,1,'2026-09-05 00:00:00','must-never-leave'),
    (505,11,1,'2026-09-06 00:00:00','must-never-leave'),(601,21,1,NULL,'other-tenant-secret')");
$readClients = mp_home_clients_read($pdo, 1);
$readSetups = mp_home_setups_read($pdo, 1, '2026-09-05 00:00:00');
home_check('SQL clients reader is restricted to its explicit tenant', count($readClients) === 1 && (int)$readClients[0]['id'] === 11);
home_check('SQL setup reader rejects foreign, disabled, expired, and exactly-expiring keys', array_map(static fn(array $r): int => (int)$r['id'], $readSetups) === [505, 501]);
home_check('Home reader never returns enrollment credentials', !str_contains(json_encode($readSetups), 'secret') && !str_contains(json_encode($readSetups), 'must-never-leave') && !array_key_exists('key_value', $readSetups[0]));
$thrown = false;
try { mp_home_clients_read($pdo, 0); } catch (TenantScopeMissing $e) { $thrown = true; }
home_check('SQL reader refuses a missing tenant', $thrown);

$pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, hostname TEXT, display_name TEXT, last_seen_at TEXT, heartbeat_secs INTEGER, is_archived INTEGER)');
$pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, created_at TEXT, detail TEXT)');
for ($i = 1; $i <= 7; $i++) {
    $pdo->prepare('INSERT INTO agents VALUES (?,1,?, ?,NULL,NULL,60,?)')->execute([110 + $i, $i === 6 ? 21 : 11, 'Computer ' . $i, $i === 7 ? 1 : 0]);
    $pdo->prepare("INSERT INTO audit_log VALUES (?,1,7,?,'remote_open',?,'private audit detail')")->execute([$i, 110 + $i, '2026-09-0' . $i . ' 00:00:00']);
}
$pdo->exec("INSERT INTO agents VALUES (201,2,21,'Other tenant computer',NULL,NULL,60,0)");
$pdo->exec("INSERT INTO audit_log VALUES
    (8,1,7,111,'remote_open','2026-09-09 00:00:00','private detail'),
    (9,1,8,112,'remote_open','2026-09-10 00:00:00','other operator'),
    (10,2,7,201,'remote_open','2026-09-10 00:00:00','other tenant'),
    (11,1,7,201,'remote_open','2026-09-11 00:00:00','mismatched agent tenant'),
    (12,2,7,112,'remote_open','2026-09-11 00:00:00','mismatched audit tenant'),
    (13,1,7,999,'remote_open','2026-09-11 00:00:00','deleted agent'),
    (14,1,7,112,'remote_test_launch','2026-09-11 00:00:00','test only')");
$recent = mp_home_recent_endpoints_read($pdo, 1, 7);
$recentIds = static fn(array $rows): array => array_map(static fn(array $row): int => (int)$row['id'], $rows);
home_check('Recent computers: five unique computers in latest-access order', $recentIds($recent) === [111, 116, 115, 114, 113]);
home_check('repeated remote openings update the date without duplicating a computer', $recent[0]['last_opened_at'] === '2026-09-09 00:00:00');
home_check('another operator has only their own history', $recentIds(mp_home_recent_endpoints_read($pdo, 1, 8)) === [112]);
home_check('both audit and agent ownership are enforced across tenants', $recentIds(mp_home_recent_endpoints_read($pdo, 2, 7)) === [201]);
home_check('foreign client names and raw audit details never leave the reader', $recent[1]['client_name'] === null && !str_contains(json_encode($recent), 'private') && !array_key_exists('detail', $recent[0]));
home_check('an operator with no remote history has a true empty state', mp_home_recent_endpoints_read($pdo, 1, 99) === []);
$pdo->exec("INSERT INTO audit_log VALUES (15,1,7,112,'remote_open','2026-09-09 00:00:00','tie')");
home_check('equal timestamps have deterministic newest-audit ordering', $recentIds(mp_home_recent_endpoints_read($pdo, 1, 7)) === [112, 111, 116, 115, 114]);
foreach ([[0, 7], [1, 0]] as [$tenant, $operator]) {
    $thrown = false;
    try { mp_home_recent_endpoints_read($pdo, $tenant, $operator); }
    catch (TenantScopeMissing|InvalidArgumentException $e) { $thrown = true; }
    home_check('recent reader refuses missing tenant or operator ' . $tenant . '/' . $operator, $thrown);
}
// Home uses the destination's headline before its cap and its actual displayed update rows.
$manyAgents = [];
$manyPatches = [];
for ($id = 1; $id <= 310; $id++) {
    $manyAgents[] = ['id' => $id, 'tenant_id' => 1, 'client_id' => 11, '_online' => true, 'last_seen_at' => gmdate('Y-m-d H:i:s')];
    $manyPatches[$id] = ['pending_count' => $id % 2, 'reboot_pending' => 1, 'critical_count' => 0];
}
$destination = work_queue_snapshot([], $manyPatches, $manyAgents, [], true);
$tiles = mp_home_snapshot(1, $clients, $manyAgents, $setups, $destination);
home_check('attention tile equals Needs attention headline above the cap', $tiles['attention_count'] === $destination['total_before_cap'] && $tiles['attention_count'] === 310 && $tiles['attention_limited']);
home_check('updates tile counts the exact filtered rows, including restart-only computers', $tiles['updates_count'] === $destination['totals']['patches'] && $tiles['updates_count'] === count(array_filter($destination['items'], static fn(array $item): bool => $item['kind'] === 'patch')));
home_check('online tile uses the same scoped presence facts as Computers', $tiles['online_count'] === 310 && $tiles['computer_count'] === 310);
home_check('pending tile and complete list agree, including setup links for every row', $tiles['setup_count'] === count($tiles['pending_clients']) && array_column($tiles['pending_clients'], 'href') === ['deploy.php?resume=500', 'deploy.php?client_id=12']);
$foreignCount = $queue;
$foreignCount['total_before_cap'] = 900;
$defensive = mp_home_snapshot(1, $clients, $agents, $setups, $foreignCount);
home_check('a rejected foreign row also rejects its aggregate count', $defensive['attention_count'] === 2 && $defensive['online_count'] === 2 && $defensive['updates_count'] === 1);
$homePage = (string)file_get_contents(dirname(__DIR__) . '/public/index.php');
$queuePage = (string)file_get_contents(dirname(__DIR__) . '/public/work_queue.php');
home_check('Home and Needs attention use the same bounded alert reader', str_contains($homePage, "alerts_list('active', 200, true)") && str_contains($queuePage, "alerts_list('active', 200, true)"));
echo "HOME TESTS: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
