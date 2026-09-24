<?php
/** CLI-only, in-memory setup scope tests. No config, credentials, or network. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/computer_setup.php';
require_once __DIR__ . '/../lib/enrollment_evidence.php';

function tenant_prepare(PDO $pdo, string $sql, ?int $tenantId = null): PDOStatement
{
    if ($tenantId === null || $tenantId < 1) throw new RuntimeException('Missing tenant');
    return $pdo->prepare($sql);
}
function mp_house_reclaim_client_row_reserved(array $row): bool
{
    return ($row['name'] ?? null) === 'Reserved';
}
$pass = 0;
$fail = 0;
function setup_check(bool $condition, string $name): void
{
    global $pass, $fail;
    if ($condition) { $pass++; echo "PASS $name\n"; }
    else { $fail++; echo "FAIL $name\n"; }
}

foreach ([1, '2', '123456'] as $id) setup_check(mp_computer_setup_id($id) === (int)$id, 'canonical positive id');
foreach ([null, 0, '0', '01', '-1', '+1', '1e2', ' 1', '1.0', [], '999999999999999999999999999'] as $id) {
    setup_check(mp_computer_setup_id($id) === null, 'ambiguous or nonpositive id refused');
}
setup_check(mp_computer_setup_system('mac', false, true) === 'windows', 'query cannot enable macOS');
setup_check(mp_computer_setup_system('linux', true, false) === 'windows', 'query cannot enable Linux');
setup_check(mp_computer_setup_system('mac', true, false) === 'mac', 'enabled macOS selected');
setup_check(mp_computer_setup_system('linux', false, true) === 'linux', 'enabled Linux selected');
setup_check(mp_computer_setup_system(['linux'], true, true) === 'windows', 'array system safely falls back');

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('UTC_TIMESTAMP', static fn(): string => '2026-09-05 12:00:00');
$pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, status TEXT);
    CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, notes TEXT);
    CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT, created_at TEXT,
        use_count INTEGER, expires_at TEXT, is_active INTEGER, key_value TEXT);
    CREATE TABLE agents (id INTEGER PRIMARY KEY, client_id INTEGER, tenant_id INTEGER, last_seen_at TEXT, is_archived INTEGER);
    INSERT INTO tenants VALUES (1,'active'),(2,'active'),(3,'suspended');
    INSERT INTO clients VALUES (10,1,'First Client',''),(11,1,'Reserved',''),(12,1,'Empty Client',''),(20,2,'Other Client',''),(30,3,'Suspended Client','');
    INSERT INTO enrollment_keys VALUES
        (101,10,'Office','2026-09-05 11:00:00',4,NULL,1,'fixture-credential'),
        (102,20,'Office','2026-09-05 11:00:00',0,NULL,1,'other-fixture'),
        (103,10,'Office','2026-09-05 11:00:00',0,'2026-09-05 12:00:00',1,'expired-fixture'),
        (104,10,'Office','2026-09-05 11:00:00',0,NULL,0,'disabled-fixture'),
        (105,NULL,'Office','2026-09-05 11:00:00',0,NULL,1,'orphan-fixture'),
        (106,30,'Office','2026-09-05 11:00:00',0,NULL,1,'suspended-fixture'),
        (107,11,'Office','2026-09-05 11:00:00',0,NULL,1,'reserved-fixture');
    INSERT INTO agents VALUES
        (1,10,1,'2026-09-05 11:30:00',0),
        (2,10,1,NULL,0),
        (3,10,1,'2026-09-05 11:30:00',1),
        (4,20,2,'2026-09-05 11:30:00',0),
        (5,10,2,'2026-09-05 11:30:00',0);");
$owned = mp_computer_setup_find($pdo, 1, 101);
setup_check(is_array($owned) && $owned['client_id'] === 10, 'owned active setup resumes');
setup_check(!array_key_exists('key_value', $owned ?? []), 'immutable resume reads no raw credential');
setup_check(mp_computer_setup_find($pdo, 1, 101, true)['key_value'] === 'fixture-credential', 'legacy lookup explicitly opts in to credential');
foreach ([102, 103, 104, 105, 107, 999] as $id) setup_check(mp_computer_setup_find($pdo, 1, $id) === null, 'foreign expired disabled orphan reserved or unknown setup refused');
setup_check(mp_computer_setup_find($pdo, 3, 106) === null, 'suspended organization cannot resume');
setup_check(mp_computer_setup_find($pdo, 0, 101) === null, 'no scope cannot resume');
$progress = mp_computer_setup_progress($pdo, 1, 10);
setup_check($progress === ['total' => 2, 'checked_in' => 1], 'check-ins exclude archived and mismatched tenant agents');
setup_check(mp_computer_setup_progress($pdo, 1, 20) === ['total' => 0, 'checked_in' => 0], 'foreign client reveals no check-ins');
setup_check(mp_computer_setup_progress($pdo, 1, 12) === ['total' => 0, 'checked_in' => 0], 'empty client remains waiting');
setup_check($owned['use_count'] === 4 && $progress['checked_in'] === 1, 'link enrollment uses never masquerade as checked-in computers');
$pdo->exec("ALTER TABLE agents ADD COLUMN display_name TEXT DEFAULT ''; ALTER TABLE agents ADD COLUMN hostname TEXT DEFAULT 'Test';
    ALTER TABLE agents ADD COLUMN site TEXT DEFAULT ''; ALTER TABLE agents ADD COLUMN os_name TEXT DEFAULT 'Windows 11';
    ALTER TABLE agents ADD COLUMN agent_version TEXT DEFAULT '1.24.0'; ALTER TABLE agents ADD COLUMN heartbeat_secs INTEGER DEFAULT 60;
    CREATE TABLE inventory (agent_id INTEGER PRIMARY KEY, updated_at TEXT);
    CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, created_at TEXT);
    INSERT INTO audit_log VALUES
        (1,1,1,'enrollment_receipt','v1 key=101 client=10','2026-09-05 11:00:00'),
        (2,2,4,'enrollment_receipt','v1 key=101 client=10','2026-09-05 11:00:00'),
        (3,1,3,'enrollment_receipt','v1 key=101 client=10','2026-09-05 11:00:00');");
setup_check(count(mp_enrollment_receipts($pdo, 1, 10, 101)) === 1, 'receipt query excludes foreign and archived computers');
setup_check(mp_enrollment_receipts($pdo, 1, 20, 102) === [], 'foreign customer cannot expose receipt');
$pdo->exec("INSERT INTO audit_log VALUES (4,1,1,'enroll_reattach','host=Test','2026-09-05 11:40:00')");
setup_check(mp_enrollment_receipts($pdo, 1, 10, 101) === [], 'later enrollment invalidates older setup generation');
$pdo->exec("INSERT INTO audit_log VALUES (5,1,1,'enrollment_receipt','v1 key=101 client=10','2026-09-05 11:40:00')");
setup_check(count(mp_enrollment_receipts($pdo, 1, 10, 101)) === 1, 'new generation replaces the old receipt');
$pdo->exec('UPDATE agents SET client_id=12 WHERE id=1');
setup_check(mp_enrollment_receipts($pdo, 1, 10, 101) === [], 'moved computer disappears from original customer receipt');
setup_check(mp_enrollment_customer_matches(null, 10) && mp_enrollment_customer_matches(['client_id'=>10],10), 'new and same-customer enrollment allowed');
setup_check(!mp_enrollment_customer_matches(['client_id'=>20],10), 'same-MSP different-customer re-enrollment refused');
setup_check(!mp_enrollment_customer_matches(['id'=>1,'tenant_id'=>1],10), 'missing customer ownership cannot authorize reenrollment');
$now = strtotime('2026-09-05 12:00:00 UTC');
$evidence = ['enrolled_at'=>'2026-09-05 11:59:00','last_seen_at'=>'2026-09-05 11:59:00','inventory_at'=>'2026-09-05 11:58:00','heartbeat_secs'=>60];
setup_check(mp_enrollment_connection_state($evidence,$now)['state'] === 'waiting', 'enrollment timestamp is not a heartbeat');
$evidence['last_seen_at']='2026-09-05 11:59:30';
setup_check(mp_enrollment_connection_state($evidence,$now)['state'] === 'inventory', 'old inventory cannot prove a reinstall ready');
$evidence['inventory_at']='2026-09-05 11:59:40';
setup_check(mp_enrollment_connection_state($evidence,$now)['state'] === 'reporting', 'fresh heartbeat and inventory establish reporting');
setup_check(mp_enrollment_connection_state($evidence,$now+3600)['state'] === 'stale', 'reporting transitions to stale without fresh contact');
$evidence['last_seen_at']='2026-09-05 12:05:00';
setup_check(mp_enrollment_connection_state($evidence,$now)['state'] === 'waiting', 'future heartbeat cannot prove reporting');
$evidence = ['os_name'=>'Microsoft Windows 11 Pro','enrolled_at'=>gmdate('Y-m-d H:i:s',$now-86400),
    'last_seen_at'=>gmdate('Y-m-d H:i:s',$now-30),'inventory_at'=>gmdate('Y-m-d H:i:s',$now-5*3600),'heartbeat_secs'=>60];
setup_check(mp_enrollment_connection_state($evidence,$now)['state'] === 'reporting', 'normal six-hour Windows inventory cadence is not stale at five hours');
$evidence['inventory_at']=gmdate('Y-m-d H:i:s',$now-7*3600);
setup_check(mp_enrollment_connection_state($evidence,$now)['state'] === 'reporting', 'Windows inventory includes one-hour upload grace');
$evidence['inventory_at']=gmdate('Y-m-d H:i:s',$now-7*3600-1);
setup_check(mp_enrollment_connection_state($evidence,$now)['state'] === 'inventory', 'overdue Windows inventory still becomes stale');
$evidence['os_name']='Linux'; $evidence['inventory_at']=gmdate('Y-m-d H:i:s',$now-3*3600);
setup_check(mp_enrollment_connection_state($evidence,$now)['state'] === 'inventory', 'native inventory retains its shorter freshness window');
echo "PASS=$pass FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
