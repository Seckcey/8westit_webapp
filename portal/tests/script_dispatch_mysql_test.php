<?php
/** Run the actual scheduled-script cron against a disposable InnoDB schema. No agent runs jobs. */
declare(strict_types=1);
require_once __DIR__ . '/sql_file.php';

$host = getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI !== 'cli' || !$host || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D', $base)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);

$suffix = bin2hex(random_bytes(6));
$schema = $base . '_schedule_' . $suffix;
$root = sys_get_temp_dir() . '/mp-schedule-' . $suffix;
$config = [
    'db' => ['host' => $host, 'port' => (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306), 'name' => $schema,
        'user' => getenv('MILEPOST_TEST_DB_USER'), 'pass' => getenv('MILEPOST_TEST_DB_PASS') ?: '', 'charset' => 'utf8mb4'],
    'tenancy' => ['mode' => 'pool'],
    'automation' => ['scheduled_enabled' => true],
];
$admin = new PDO('mysql:host=' . $host . ';port=' . $config['db']['port'], $config['db']['user'], $config['db']['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
register_shutdown_function(static fn() => $admin->exec("DROP DATABASE `$schema`"));
if (!mkdir($root, 0700)) throw new RuntimeException('Fixture root creation failed');
register_shutdown_function(static function () use ($root): void {
    foreach (['lib', 'cron', 'config'] as $dir) {
        $path = $root . '/' . $dir;
        if (!is_dir($path)) continue;
        foreach (glob($path . '/*.php') as $file) unlink($file);
        rmdir($path);
    }
    rmdir($root);
});
foreach (['lib', 'cron', 'config'] as $dir) {
    if (!mkdir($root . '/' . $dir, 0700)) throw new RuntimeException('Fixture directory creation failed');
}
foreach (glob(__DIR__ . '/../lib/*.php') as $file) {
    if (!copy($file, $root . '/lib/' . basename($file))) throw new RuntimeException('Fixture library copy failed');
}
if (!copy(__DIR__ . '/../cron/script_dispatch.php', $root . '/cron/script_dispatch.php')
    || file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';') === false) {
    throw new RuntimeException('Dispatcher fixture setup failed');
}

require_once __DIR__.'/westy_s1_fixture.php';
require_once __DIR__.'/repair_recipe_allow_fixture.php';
s1_fixture_stage_auth($root);
require $root . '/lib/automation_approval.php';
require_once $root . '/lib/tenancy.php';
require_once $root . '/lib/jobs.php';
$pdo = db();
// The real cron now records operational receipts on its own independent connection.
mp_test_execute_sql_file($pdo, mp_test_migration('2026-11-16_cron_heartbeats.sql'));
foreach ([
    'users (id INT PRIMARY KEY, tenant_id INT, is_active INT, role VARCHAR(20))',
    'tenants (id INT UNSIGNED PRIMARY KEY, status VARCHAR(20))',
    'clients (id INT UNSIGNED PRIMARY KEY, tenant_id INT UNSIGNED, suite_customer_id CHAR(36))',
    'agents (id INT PRIMARY KEY, tenant_id INT, client_id INT, group_id INT, agent_uid VARCHAR(80),
        os_name VARCHAR(100), capabilities_json TEXT, agent_version VARCHAR(20), is_archived INT DEFAULT 0)',
    "jobs (id INT PRIMARY KEY AUTO_INCREMENT, agent_id INT, created_by INT NULL, job_type VARCHAR(40),
        payload TEXT, status VARCHAR(20) DEFAULT 'queued', exit_code INT NULL, picked_at DATETIME NULL, finished_at DATETIME NULL)",
    'scripts (id INT PRIMARY KEY AUTO_INCREMENT, tenant_id INT NULL, language VARCHAR(20), platform VARCHAR(20) NULL,
        body TEXT, catalog_key VARCHAR(64) NULL, run_count INT DEFAULT 0)',
    "script_schedules (id INT PRIMARY KEY AUTO_INCREMENT, tenant_id INT, script_id INT, name VARCHAR(80),
        scope_type VARCHAR(10), scope_id INT NULL, is_enabled INT, recurrence VARCHAR(10), at_time TIME,
        dow INT, last_run_at DATETIME DEFAULT '2001-01-01 00:00:00')",
    'automation_approval_decisions (id INT PRIMARY KEY AUTO_INCREMENT, tenant_id INT, subject_type VARCHAR(20),
        subject_id INT, fingerprint CHAR(64), decision VARCHAR(20), KEY (tenant_id, subject_type, subject_id))',
    'script_dispatch_links (job_id INT PRIMARY KEY, schedule_id INT, script_id INT, agent_id INT)',
    'audit_log (id INT PRIMARY KEY AUTO_INCREMENT, tenant_id INT, user_id INT, agent_id INT,
        actor_type VARCHAR(20), ai_staff_id INT, on_behalf_of_user_id INT, case_owner_user_id INT, action VARCHAR(64), detail TEXT, ip VARCHAR(45), created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'westy_device_cleanup_stops (tenant_id INT, agent_id INT, client_id INT, customer_id CHAR(36),
        agent_identity_sha256 CHAR(64), stopped INT, revision INT, PRIMARY KEY (tenant_id, agent_id))',
] as $definition) {
    $pdo->exec('CREATE TABLE ' . $definition . ' ENGINE=InnoDB');
}

mp_test_execute_sql_file($pdo,mp_test_migration('westy_2026-12-09_recipe_allow_audit_index.sql'));
$pdo->exec("INSERT INTO users VALUES(1,1,1,'admin')");
$pdo->exec("INSERT INTO tenants VALUES (1, 'active'), (2, 'active')");
$customer = '11111111-1111-4111-8111-111111111111';
$pdo->prepare('INSERT INTO clients VALUES (1, 1, ?), (2, 2, ?)')->execute([$customer, $customer]);
$windows = '["powershell_jobs"]';
$agent = $pdo->prepare('INSERT INTO agents VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
foreach ([
    [1, 1, 1, 80, 'device-1', 'Windows 11', $windows, '1.26.24', 0],
    [2, 1, 1, 80, 'device-2', 'Windows Server 2022', $windows, '1.26.24', 0],
    [3, 1, 1, 81, 'device-3', 'Ubuntu Linux', '["native_jobs_linux","powershell_jobs"]', '0.2.4', 0],
    [4, 1, 1, 81, 'device-4', 'macOS', '["native_jobs_macos","powershell_jobs"]', '0.6.0', 0],
    [5, 1, 1, 81, 'device-5', 'Windows 11', '[]', '1.26.24', 0],
    [6, 1, 1, 81, 'device-6', '', $windows, '1.26.24', 0],
    [7, 1, 1, 81, 'device-7', 'Windows 11', $windows, '1.26.24', 0],
    [8, 1, 1, 81, 'device-8', 'Windows 11', $windows, '1.26.24', 1],
    [9, 2, 2, 80, 'device-9', 'Windows 11', $windows, '1.26.24', 0],
] as $row) $agent->execute($row);
$pdo->prepare('INSERT INTO westy_device_cleanup_stops VALUES (1, 2, 1, ?, ?, 1, 1), (1, 7, 1, ?, ?, 1, 1)')
    ->execute([$customer, hash('sha256', 'device-2'), $customer, hash('sha256', 'former-device-7')]);
$historyId = tenant_scope(1, static fn(): int => mp_job_insert($pdo, 1, null, 'powershell', 'historical job'));
$history = $pdo->query('SELECT * FROM jobs WHERE id=' . $historyId)->fetch();

$schedule = static function (string $language, ?string $platform, string $body, string $scope = 'global', ?int $target = null,
    bool $keepEnabled = false) use ($pdo): int {
    if (!$keepEnabled) $pdo->exec('UPDATE script_schedules SET is_enabled=0');
    $pdo->prepare('INSERT INTO scripts (language, platform, body) VALUES (?,?,?)')->execute([$language, $platform, $body]);
    $scriptId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO script_schedules (tenant_id, script_id, name, scope_type, scope_id, is_enabled, recurrence, at_time, dow)
        VALUES (1, ?, 'Synthetic weekly', ?, ?, 1, 'weekly', '00:00:00', ?)")->execute([$scriptId, $scope, $target, (int)gmdate('w')]);
    $id = (int)$pdo->lastInsertId();
    $script = $pdo->query('SELECT * FROM scripts WHERE id=' . $scriptId)->fetch();
    $row = $pdo->query('SELECT * FROM script_schedules WHERE id=' . $id)->fetch();
    $fp = automation_approval_script_fingerprint($script);
    $pdo->prepare("INSERT INTO automation_approval_decisions (tenant_id, subject_type, subject_id, fingerprint, decision)
        VALUES (1, 'script', ?, ?, 'approved'), (1, 'schedule', ?, ?, 'approved')")
        ->execute([$scriptId, $fp, $id, automation_approval_schedule_fingerprint($row, $fp)]);
    return $id;
};

$dispatch = static function (string $expected) use ($root): void {
    $proc = proc_open([PHP_BINARY, $root . '/cron/script_dispatch.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('Could not start the test dispatcher');
    $out = trim(stream_get_contents($pipes[1]));
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    if ($rc !== 0 || $err !== '' || !str_ends_with($out, '] done. ' . $expected)) {
        throw new RuntimeException("Expected dispatcher $expected, got exit $rc / $out / $err");
    }
};

$jobsFor = static fn(int $id): array => $pdo->query('SELECT j.agent_id, j.job_type, j.payload, j.status, j.created_by
    FROM jobs j JOIN script_dispatch_links l ON j.id=l.job_id WHERE l.schedule_id=' . $id . ' ORDER BY j.agent_id')->fetchAll();
$progress = static fn(int $id): array => $pdo->query('SELECT sc.last_run_at, s.run_count
    FROM script_schedules sc JOIN scripts s ON s.id=sc.script_id WHERE sc.id=' . $id)->fetch();
$state = static fn(int $id): array => [$progress($id), $pdo->query('SELECT * FROM jobs ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM script_dispatch_links ORDER BY job_id')->fetchAll()];
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException($label);
    ++$checks;
};
$cleanup = array_column(mp_builtin_script_catalog(), 'body', 'key')['maint_clear_temp'];

$mixed = $schedule('powershell', null, $cleanup);
$due = $progress($mixed);
$dispatch('recipe_not_allowed=1');
$check($jobsFor($mixed) === [] && $progress($mixed) === $due,
    'Missing client allow leaves the global schedule due with no jobs or run count');
require_once $root.'/lib/client_autonomy.php';
tenant_bind(1);
try {
    repair_fixture_install_temp_policy($pdo,1);
    repair_fixture_temp_decision($pdo,1,1,true);
    $check(westy_recipe_allowed($pdo,1,'maint_clear_temp'),'Administrator granted the scheduled cleanup for client 1');
} finally { tenant_unbind(); }
$pdo->prepare('INSERT INTO clients VALUES (12,1,?)')->execute([$customer]);
$pdo->exec('UPDATE agents SET client_id=12 WHERE tenant_id=1 AND id=7');
$job = static fn(int $id, string $language, string $body): array => [
    'agent_id' => $id, 'job_type' => $language, 'payload' => $body, 'status' => 'queued', 'created_by' => null,
];
$dispatch('fired=1');
$check($jobsFor($mixed) === [$job(1, 'powershell', $cleanup)] && $progress($mixed)['last_run_at'] !== null
    && $progress($mixed)['run_count'] === 1, 'Mixed client permissions claim the schedule and mint only for the allowed device');
$partial = $state($mixed);
$dispatch('nothing due');
$check($state($mixed) === $partial, 'Mixed client schedule is claimed only once');
$pdo->exec('UPDATE agents SET client_id=1 WHERE tenant_id=1 AND id=7');
$mixed = $schedule('powershell', null, $cleanup);
$dispatch('fired=1');
$check($jobsFor($mixed) === [$job(1, 'powershell', $cleanup), $job(7, 'powershell', $cleanup)],
    'Global dispatch queues the exact approved script only for current eligible tenant devices');
$check($progress($mixed)['last_run_at'] >= gmdate('Y-m-d 00:00:00') && $progress($mixed)['run_count'] === 2,
    'The schedule claims the run and increments the count once per queued job');
$before = $state($mixed);
$dispatch('nothing due');
$check($state($mixed) === $before, 'A second tick does not queue duplicate jobs');

$cmd = $schedule('cmd', 'cmd', 'echo scheduled', 'device', 2);
$dispatch('fired=1');
$check($jobsFor($cmd) === [$job(2, 'cmd', 'echo scheduled')], 'A cleanup Stop allows an unrelated CMD schedule');

foreach ([[$cleanup, 2], ['Write-Output hello', 3], ['Write-Output hello', 9]] as [$body, $target]) {
    $empty = $schedule('powershell', 'powershell', $body, 'device', $target);
    $before = $state($empty);
    $dispatch('skipped=1');
    $check($state($empty) === $before, 'A stopped, incompatible or foreign sole target leaves the schedule due');
}
foreach ([['bash', 'bash', 'echo scheduled'], ['powershell', 'terraform', 'Write-Output hello']] as [$language, $platform, $body]) {
    $invalid = $schedule($language, $platform, $body);
    $before = $state($invalid);
    $dispatch('malformed=1');
    $check($state($invalid) === $before, 'An approved library-only language or platform cannot claim a schedule');
}

// A fixture trigger deterministically changes Stop after selection and after the first insert.
// The marker is intentionally nontransactional so it proves where a rolled-back run reached.
$pdo->exec('CREATE TABLE test_dispatch_trace (agent_id INT) ENGINE=MyISAM');
$pdo->exec('UPDATE westy_device_cleanup_stops SET stopped=0 WHERE agent_id=2');
$race = $schedule('powershell', 'powershell', $cleanup, 'group', 80);
$pdo->exec('CREATE TRIGGER test_dispatch_stop AFTER INSERT ON jobs FOR EACH ROW BEGIN
    IF NEW.agent_id=1 THEN
        UPDATE westy_device_cleanup_stops SET stopped=1, revision=revision+1 WHERE tenant_id=1 AND agent_id=2;
        INSERT INTO test_dispatch_trace SELECT agent_id FROM westy_device_cleanup_stops WHERE agent_id=2 AND stopped=1;
    END IF;
END');
$before = $state($race);
$dispatch('internal_error=1');
$check($pdo->query('SELECT agent_id FROM test_dispatch_trace')->fetchAll(PDO::FETCH_COLUMN) === [2],
    'The test Stop became applicable after the first insert');
$check($state($race) === $before, 'A Stop discovered at enqueue rolls back the entire batch');
$pdo->exec('DROP TRIGGER test_dispatch_stop');
$pdo->exec('TRUNCATE test_dispatch_trace');
$pdo->exec("CREATE TRIGGER test_dispatch_error BEFORE INSERT ON jobs FOR EACH ROW BEGIN
    INSERT INTO test_dispatch_trace VALUES (NEW.agent_id);
    IF NEW.agent_id=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic second job refusal'; END IF;
END");
$dispatch('internal_error=1');
$check($pdo->query('SELECT agent_id FROM test_dispatch_trace ORDER BY agent_id')->fetchAll(PDO::FETCH_COLUMN) === [1, 2],
    'An unexpected insert failure occurs after one successful insert');
$check($state($race) === $before, 'An unexpected insert failure rolls back the claim, jobs, attribution and counters');
$pdo->exec('DROP TRIGGER test_dispatch_error');
$pdo->exec("CREATE TRIGGER test_dispatch_link BEFORE INSERT ON script_dispatch_links FOR EACH ROW BEGIN
    IF NEW.agent_id=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic attribution refusal'; END IF;
END");
$dispatch('internal_error=1');
$check($state($race) === $before, 'An attribution write failure also rolls back the claim and the full batch');
$pdo->exec('DROP TRIGGER test_dispatch_link');
$dispatch('fired=1');
$check($jobsFor($race) === [$job(1, 'powershell', $cleanup), $job(2, 'powershell', $cleanup)]
    && $progress($race)['run_count'] === 2, 'The next tick can dispatch the full eligible batch after recovery');
$check($pdo->query('SELECT * FROM jobs WHERE id=' . $historyId)->fetch() === $history, 'The historical job stays intact');

$pdo->exec('RENAME TABLE script_dispatch_links TO test_archived_dispatch_links');
$legacy = $schedule('cmd', 'cmd', 'echo legacy', 'device', 1);
$dispatch('fired=1');
$check($pdo->query("SELECT COUNT(*) FROM jobs WHERE agent_id=1 AND job_type='cmd' AND payload='echo legacy'")->fetchColumn() === 1
    && $progress($legacy)['run_count'] === 1, 'An older schema without the advisory attribution table still dispatches');
$pdo->exec('RENAME TABLE test_archived_dispatch_links TO script_dispatch_links');

// Install the execution tables after the pre-migration cases. Seed old jobs through the normal mint
// before coordination exists, then retain their original status, timestamps and payloads.
$seed = [];
foreach (range(10, 20) as $id) {
    $agent->execute([$id, 1, 1, $id < 19 ? 90 : 92, 'device-' . $id, 'Windows 11', $windows, '1.26.24', 0]);
    if ($id <= 17) {
        $seed[$id] = tenant_scope(1, static fn(): int => mp_job_insert($pdo, $id, null, 'powershell', 'Synthetic historical job'));
    }
}
$pdo->prepare("UPDATE jobs SET status='running',picked_at='2001-01-01 00:00:00' WHERE id=?")->execute([$seed[11]]);
$pdo->prepare("UPDATE jobs SET status='expired',picked_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR,finished_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE id=?")->execute([$seed[12]]);
$pdo->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$seed[17]]);
foreach ([
    'repair_executions (generation BIGINT PRIMARY KEY AUTO_INCREMENT, tenant_id INT, agent_id INT, client_id INT,
        customer_id CHAR(36), job_id INT UNIQUE, owner_token CHAR(64), owner_kind VARCHAR(24), subject_id INT,
        session_id INT, script_sha256 CHAR(64), approval_fingerprint CHAR(64), expires_at DATETIME,
        delivered_at DATETIME NULL, refused_at DATETIME NULL)',
    'endpoint_shell_presence (tenant_id INT)',
    'endpoint_shell_actions (tenant_id INT, agent_id INT, state VARCHAR(20), mode VARCHAR(20), expires_at DATETIME)',
    'endpoint_shell_preferences (tenant_id INT, client_id INT, subject VARCHAR(40), tool_restrictions_json TEXT)',
    'maintenance_windows (id INT PRIMARY KEY, tenant_id INT, is_enabled INT)',
    'westy_alert_queues (id INT PRIMARY KEY, tenant_id INT, active_tenant INT)',
    'westy_alert_queue_items (id INT PRIMARY KEY, tenant_id INT, agent_id INT, session_id INT)',
    'westy_queue_approvals (id INT PRIMARY KEY)',
] as $definition) {
    $pdo->exec('CREATE TABLE ' . $definition . ' ENGINE=InnoDB');
}
$config['repair_execution'] = ['enabled' => true];
$GLOBALS['CONFIG'] = $config;
if (file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';') === false) {
    throw new RuntimeException('Could not enable the disposable coordination fixture');
}
$pdo->prepare("INSERT INTO repair_executions (tenant_id,agent_id,job_id,owner_kind,expires_at,delivered_at) VALUES
    (1,12,?,'westy','2001-01-01 00:05:00','2001-01-01 00:00:00'),
    (1,13,?,'operator',UTC_TIMESTAMP() + INTERVAL 1 HOUR,NULL),
    (2,14,?,'operator',UTC_TIMESTAMP() + INTERVAL 1 HOUR,NULL)")->execute([$seed[12], $seed[13], $seed[14]]);
$pdo->exec("INSERT INTO endpoint_shell_actions VALUES
    (1,10,'unknown','script','2001-01-01 00:00:00'),
    (1,15,'running','script',UTC_TIMESTAMP() + INTERVAL 1 HOUR),
    (2,16,'claimed','script',UTC_TIMESTAMP() + INTERVAL 1 HOUR),
    (1,20,'running','script','2001-01-01 00:00:00')");
$pdo->prepare("INSERT INTO endpoint_shell_preferences VALUES (1,1,'synthetic-person',?)")
    ->execute(['{"execution_guard":"deny"}']);
// Device 12 is historical-only in the batch below once its late exit code arrives.
// Until then, the identical device and receipt must be skipped by the actual cron.
$unsettled = $schedule('powershell', 'powershell', 'Write-Output waiting', 'device', 12);
$beforeResult = $progress($unsettled);
$dispatch('skipped=1, held_devices=1');
$check($progress($unsettled) === $beforeResult && $jobsFor($unsettled) === [], 'An expired picked-up job waits for its result without claiming the schedule');
$pdo->prepare("UPDATE jobs SET status='done',exit_code=0,finished_at=UTC_TIMESTAMP()
    WHERE agent_id=12 AND id=? AND status='expired' AND exit_code IS NULL")->execute([$seed[12]]);
$retained = static fn(): array => [
    $pdo->query('SELECT * FROM jobs WHERE id IN (' . implode(',', $seed) . ') ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM repair_executions WHERE job_id IN (' . implode(',', $seed) . ') ORDER BY job_id')->fetchAll(),
    $pdo->query('SELECT * FROM endpoint_shell_actions ORDER BY agent_id')->fetchAll(),
    $pdo->query('SELECT * FROM endpoint_shell_preferences')->fetchAll(),
];
$old = $retained();
$single = $schedule('powershell', 'powershell', 'Write-Output first', 'device', 10);
$batch = $schedule('powershell', 'powershell', 'Write-Output group', 'group', 90, true);
$busy = $schedule('powershell', 'powershell', 'Write-Output busy', 'device', 13, true);
$busyBefore = $progress($busy);
$dispatch('fired=2, skipped=1');
$check($jobsFor($single) === [$job(10, 'powershell', 'Write-Output first')],
    'An unknown historical native action does not block a newly approved schedule');
$check($jobsFor($batch) === [$job(11, 'powershell', 'Write-Output group'), $job(12, 'powershell', 'Write-Output group'),
    $job(18, 'powershell', 'Write-Output group')],
    'A batch admits historical-only and idle devices while honoring current same-tenant and foreign owners and a recent legacy pickup');
$check($progress($busy) === $busyBefore && $jobsFor($busy) === [], 'A solely busy schedule stays due');
$check($pdo->query("SELECT agent_id FROM repair_executions WHERE owner_kind='schedule' ORDER BY agent_id")
    ->fetchAll(PDO::FETCH_COLUMN) === [10, 11, 12, 18], 'Two due schedules share the device fence and produce only one current owner per device');
$check($retained() === $old, 'Scheduled default Allow preserves historical rows and explicit personal Deny');

$lateOwner = $schedule('cmd', 'cmd', 'echo late owner', 'group', 92);
$pdo->exec('TRUNCATE test_dispatch_trace');
$pdo->exec("CREATE TRIGGER test_dispatch_late_owner AFTER INSERT ON jobs FOR EACH ROW BEGIN
    IF NEW.agent_id=19 THEN
        UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE agent_id=20;
        INSERT INTO test_dispatch_trace VALUES (NEW.agent_id);
    END IF;
END");
$before = $state($lateOwner);
$receiptCount = $pdo->query('SELECT COUNT(*) FROM repair_executions')->fetchColumn();
$dispatch('internal_error=1');
$check($pdo->query('SELECT agent_id FROM test_dispatch_trace')->fetchAll(PDO::FETCH_COLUMN) === [19]
    && $state($lateOwner) === $before && $retained() === $old
    && $pdo->query('SELECT COUNT(*) FROM repair_executions')->fetchColumn() === $receiptCount,
    'A new owner at mint rolls back the claim, prior job, execution receipt, attribution and counters');
$pdo->exec('DROP TRIGGER test_dispatch_late_owner');
$pdo->exec('INSERT INTO westy_alert_queues VALUES (1,1,1)');
$dispatch('skipped=1');
$check($state($lateOwner) === $before, 'A staff-selected queue takes precedence without claiming the schedule');
$pdo->exec('DELETE FROM westy_alert_queues WHERE id=1');
$dispatch('fired=1');
$check($jobsFor($lateOwner) === [$job(19, 'cmd', 'echo late owner'), $job(20, 'cmd', 'echo late owner')],
    'A later ordinary tick can dispatch when there is no current owner or staff queue');

echo "PASS $checks scheduled-script MySQL checks\n";
