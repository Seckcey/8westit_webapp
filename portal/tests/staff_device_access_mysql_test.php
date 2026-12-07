<?php
/** MP-PRE-006: staff device access through the production libraries in an isolated two-tenant schema. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/sql_file.php';

$host = (string)getenv('MILEPOST_TEST_DB_HOST');
$user = (string)getenv('MILEPOST_TEST_DB_USER');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
$allow = (string)getenv('MILEPOST_TEST_DB_ALLOW_DROP');
if ($host === '' && $user === '' && $base === '' && $allow === '') {
    echo "SKIP staff device access: no throwaway MySQL database configured (MILEPOST_TEST_DB_HOST).\n";
    exit(0);
}
$schema = $base . '_staff_' . bin2hex(random_bytes(5));
if ($host === '' || $user === '' || $allow !== 'YES' || strlen($schema) > 64
    || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D', $base)) {
    fwrite(STDERR, "Staff device access requires a throwaway milepost_*test* database and MILEPOST_TEST_DB_ALLOW_DROP=YES.\n");
    exit(2);
}

function staff_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException("FAIL $label");
}

function current_user(): ?array
{
    return $GLOBALS['staffToggleActor'] ?? null;
}

/** A schema error, bad payload or different gate must fail the test. */
function staff_refused(string $label, string $reason, callable $attempt): void
{
    try {
        $attempt();
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== $reason) throw new RuntimeException("FAIL $label: " . $e->getMessage(), 0, $e);
        return;
    }
    throw new RuntimeException("FAIL $label: operation was allowed");
}

$portal = dirname(__DIR__);
$root = sys_get_temp_dir() . '/mp-staff-access-' . bin2hex(random_bytes(8));
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$pass = (string)getenv('MILEPOST_TEST_DB_PASS');
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// CREATE must succeed before we acquire cleanup responsibility for this unique schema.
$server->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
try {
    mkdir($root . '/lib', 0700, true);
    mkdir($root . '/config', 0700);
    foreach (glob($portal . '/lib/*.php') as $lib) {
        if (!copy($lib, $root . '/lib/' . basename($lib))) throw new RuntimeException('Could not copy test library');
    }
    $config = [
        'db' => ['host' => $host, 'port' => $port, 'name' => $schema, 'user' => $user, 'pass' => $pass, 'charset' => 'utf8mb4'],
        'tenancy' => ['mode' => 'pool'], 'tools' => ['enabled' => true], 'realtime' => ['enabled' => false],
        'native_agent_management' => ['pilot_customers' => [['tenant_id' => 1, 'client_id' => 11], ['tenant_id' => 2, 'client_id' => 20]]],
    ];
    if (file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';') === false) {
        throw new RuntimeException('Could not configure isolated test libraries');
    }
    require_once $root . '/lib/tools.php';
    require_once $root . '/lib/native_management.php';
    require_once $root . '/lib/westy_diag.php';
    $pdo = db();
    mp_test_execute_sql_file($pdo, $portal . '/db/schema.sql');
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-06-30_phase1_realtime.sql'));
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-07-05_phase5_quickactions_seed.sql'));
    $pdo->exec('ALTER TABLE users ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1');
    $pdo->exec('ALTER TABLE clients ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1, ADD UNIQUE KEY uq_staff_client (tenant_id,id)');
    $pdo->exec('ALTER TABLE agents ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1, ADD COLUMN capabilities_json JSON NULL');
    $pdo->exec('ALTER TABLE audit_log ADD COLUMN tenant_id INT UNSIGNED NULL');
    $pdo->exec('ALTER TABLE tool_actions ADD COLUMN tenant_id INT UNSIGNED NULL');
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-09-24_native_agent_operations.sql'));
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-10-07_agent_update_policy.sql'));

    $pdo->exec("INSERT INTO tenants (id,slug,name) VALUES (1,'8west','Tenant A'),(2,'tenant-b','Tenant B')");
    $pdo->exec("INSERT INTO clients (id,tenant_id,name) VALUES (10,1,'A first'),(11,1,'A second'),(20,2,'B first')");
    $pdo->exec("INSERT INTO users (id,tenant_id,username,password_hash,role) VALUES
        (1,1,'fixture-admin','unused','admin'),(2,1,'fixture-tech','unused','tech'),(3,2,'fixture-b-admin','unused','admin')");
    $seed = $pdo->prepare('INSERT INTO agents (id,tenant_id,client_id,is_archived,agent_uid,auth_token_hash,os_name,agent_version,capabilities_json)
        VALUES (?,?,?,?,UUID(),REPEAT(\'0\',64),?,?,?)');
    $windows = ['Windows 11', '1.17.0', '["patch_scan","powershell_jobs"]'];
    $linux = ['Ubuntu Linux', '0.2.0', '["native_jobs_linux","native_command_linux"]'];
    foreach ([
        [101,1,10,0,...$windows], [102,1,11,0,...$windows], [103,1,11,0,...$linux],
        [104,1,10,0,...$windows], [105,1,11,1,...$windows], [106,1,11,1,...$linux],
        [201,2,20,0,...$windows], [202,2,20,0,...$linux],
    ] as $device) $seed->execute($device);

    $staffToggleActor = $pdo->query('SELECT id,tenant_id,role FROM users WHERE tenant_id=2 AND id=3 AND is_active=1')->fetch();
    staff_check(is_array($staffToggleActor) && tenant_require() === 2, 'tenant B administrator is in scope for the toggle');
    staff_check($pdo->exec("UPDATE tool_actions SET tenant_id=2 WHERE id='disk-space' AND tenant_id IS NULL AND is_enabled=1") === 1,
        'enabled disk-space tool belongs to tenant B');
    // The trigger counts matched rows even when MySQL reports zero changed rows.
    $pdo->exec('SET @staff_tool_updates = 0');
    $pdo->exec('CREATE TRIGGER staff_tool_update BEFORE UPDATE ON tool_actions FOR EACH ROW SET @staff_tool_updates = @staff_tool_updates + 1');
    $matchedTools = static fn(): int => (int)$pdo->query('SELECT @staff_tool_updates')->fetchColumn();
    staff_check($pdo->exec("UPDATE tool_actions SET is_enabled=1 WHERE tenant_id=2 AND id='disk-space'") === 0 && $matchedTools() === 1,
        'MySQL reports zero changed rows for a matched no-op');
    staff_check(tool_set_enabled('disk-space', true), 'tenant B administrator can leave an owned tool enabled');
    $beforeShared = $matchedTools();
    staff_check(!tool_set_enabled('last-boot', true), 'tenant B administrator cannot toggle an already-enabled shared tool');
    staff_check($matchedTools() === $beforeShared
        && (int)$pdo->query("SELECT COUNT(*) FROM tool_actions WHERE tenant_id IS NULL AND id='last-boot' AND is_enabled=1")->fetchColumn() === 1,
        'shared tool remains enabled without an update reaching the row');
    unset($staffToggleActor);

    tenant_bind(1);
    $admin = $pdo->query('SELECT id,tenant_id,username,role FROM users WHERE tenant_id=1 AND id=1')->fetch();
    $tech = $pdo->query('SELECT id,tenant_id,username,role FROM users WHERE tenant_id=1 AND id=2')->fetch();
    $ownerRefusal = 'mp_job_insert: agent is no longer owned by the active tenant';
    $diagnostic = ['schema' => 'milepost.native_job.v1', 'operation' => 'diagnostics', 'args' => []];
    $command = ['schema' => 'milepost.native_job.v1', 'operation' => 'command', 'args' => ['script' => 'true']];
    $jobCount = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();

    // Use eligible Windows and Linux targets so an unrelated platform check cannot satisfy a denial.
    foreach (['foreign tenant' => [201,202], 'archived' => [105,106]] as $label => [$winId, $linuxId]) {
        staff_refused("$label job", $ownerRefusal, fn() => mp_job_insert($pdo, $winId, 1, 'patch_scan', ''));
        staff_refused("$label native request", 'Device is unavailable.',
            fn() => mp_native_request($pdo, $linuxId, 1, bin2hex(random_bytes(16)), $diagnostic, ''));
        staff_refused("$label update policy", 'Device unavailable.', fn() => agent_update_change($pdo, $winId, 1, '0', 'hold'));
        $result = tool_invoke('last-boot', $winId, [], $admin, false);
        staff_check($result['ok'] === false && $result['code'] === 404 && $result['error'] === 'Device not found.', "$label quick action");
        staff_check($jobCount() === 0, "$label left no job");
    }
    staff_refused('tech update policy', 'Only an active administrator can change update policy.',
        fn() => agent_update_change($pdo, 101, 2, '0', 'hold'));
    $adminRequired = 'An administrator must authorize this operation.';
    staff_refused('tech native command', $adminRequired,
        fn() => mp_native_request($pdo, 103, 2, bin2hex(random_bytes(16)), $command, 'RUN 103'));
    staff_check($jobCount() === 0 && (int)$pdo->query('SELECT COUNT(*) FROM native_job_requests')->fetchColumn() === 0
        && (int)$pdo->query('SELECT COUNT(*) FROM tool_invocations')->fetchColumn() === 0, 'denied actions left no requests or jobs');
    staff_check((int)$pdo->query('SELECT COUNT(*) FROM agents WHERE update_held<>0 OR update_policy_revision<>0')->fetchColumn() === 0,
        'denied policy writes left all devices unchanged');

    $sid = westy_diag_session_create($pdo, 1, 2, 104, 'Fixture diagnostic', 'ask');
    $script = 'Get-Date';
    $probe = westy_diag_probe_add($pdo, $sid, 1, 'Check time', 'Read the clock', $script, 'read_only', 'pending');
    staff_check(westy_diag_probe_decide($pdo, $probe['id'], $sid, 'approved', $probe['script_sha256']), 'probe approved before move');
    $session = westy_diag_session_get($pdo, 1, $sid);
    staff_check($session !== null && $session['status'] === 'active', 'diagnostic session started before move');
    $moved = $pdo->exec('UPDATE agents SET tenant_id=2,client_id=20 WHERE tenant_id=1 AND id=104');
    staff_check($moved === 1, 'device moved to tenant B');
    $execution = ['kind' => 'westy', 'subject_id' => $probe['id'], 'probe_id' => $probe['id'], 'session_id' => $sid];
    staff_refused('dispatch after device move', $ownerRefusal, fn() => mp_job_dispatch_rt(
        $pdo, (int)$session['agent_id'], (int)$session['user_id'], 'powershell', $script, ['execution' => $execution],
        static fn() => true, static function () { throw new LogicException('Moved device reached realtime delivery'); }, static fn() => true
    ));
    staff_check($jobCount() === 0, 'moved device received no job');

    // mp_native_request inserts and mints in one transaction. Seed the exact pending receipt at
    // that boundary so the same guard can see two independently committed requester roles.
    $nativeAgent = $pdo->query('SELECT * FROM agents WHERE id=103 AND tenant_id=1')->fetch();
    $payload = json_encode(mp_native_payload_normalize($command, 'linux'), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $pdo->prepare("INSERT INTO native_job_requests (tenant_id,client_id,agent_id,requested_by,request_key,operation,payload_sha256,expires_at)
        VALUES (1,11,103,1,?,'command',?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))")->execute([bin2hex(random_bytes(16)), hash('sha256', $payload)]);
    $receipt = (int)$pdo->lastInsertId();
    $mintGuard = fn() => mp_native_mint_guard($pdo, $nativeAgent, 1, 'linux_operation', $payload, ['native_request_id' => $receipt]);
    $pdo->beginTransaction();
    $mintGuard();
    $pdo->commit();
    staff_check($pdo->exec("UPDATE users SET role='tech' WHERE id=1 AND tenant_id=1 AND role='admin'") === 1, 'requester demoted');
    $pdo->beginTransaction();
    staff_refused('demoted native requester at mint', $adminRequired, $mintGuard);
    $pdo->rollBack();
    staff_check($jobCount() === 0 && (int)$pdo->query('SELECT COUNT(*) FROM native_job_requests WHERE job_id IS NULL')->fetchColumn() === 1,
        'demotion left the receipt unminted');

    $job = $pdo->prepare('SELECT agent_id,created_by,job_type,status,tool_action_id FROM jobs WHERE id=?');
    $invocation = $pdo->prepare('SELECT job_id FROM tool_invocations WHERE id=? AND agent_id=? AND approved_by=2 AND status=\'dispatched\'');
    foreach ([101,102] as $deviceId) {
        $scanId = mp_job_insert($pdo, $deviceId, 2, 'patch_scan', '');
        $job->execute([$scanId]);
        $scan = $job->fetch();
        staff_check($scan && (int)$scan['agent_id'] === $deviceId && (int)$scan['created_by'] === 2
            && $scan['job_type'] === 'patch_scan' && $scan['status'] === 'queued', "tech queued patch scan on $deviceId");
        $result = tool_invoke('last-boot', $deviceId, [], $tech, false);
        staff_check($result['ok'] === true && $result['tier'] === 'read' && $result['via'] === 'poll', "tech queued read action on $deviceId");
        $job->execute([$result['job_id']]);
        $read = $job->fetch();
        $invocation->execute([$result['invocation_id'], $deviceId]);
        staff_check($read && (int)$read['agent_id'] === $deviceId && (int)$read['created_by'] === 2 && $read['status'] === 'queued'
            && $read['tool_action_id'] === 'last-boot' && (int)$invocation->fetchColumn() === $result['job_id'], "read action linked on $deviceId");
    }
    staff_check($jobCount() === 4, 'only the two allowed jobs for each client were written');
} finally {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    try {
        $server->exec("DROP DATABASE `$schema`");
    } finally {
        foreach (glob($root . '/lib/*.php') as $lib) unlink($lib);
        if (is_file($root . '/config/config.php')) unlink($root . '/config/config.php');
        if (is_dir($root . '/config')) rmdir($root . '/config');
        if (is_dir($root . '/lib')) rmdir($root . '/lib');
        if (is_dir($root)) rmdir($root);
    }
}
echo "STAFF DEVICE ACCESS MYSQL TESTS PASSED\n";
