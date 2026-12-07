<?php
/** Exercise the real migration, tenant seam, CLI null-admin enqueue, auditing and signed worker routes in a scratch database. */
declare(strict_types=1);
require_once __DIR__ . '/sql_file.php';
require_once __DIR__ . '/agent_update_core_fixture.php';

$fixture = core_test_root();
core_test_put($fixture . '/bootstrap.php', <<<'PHP'
<?php
function cfg($k, $d = null) { return $GLOBALS["CONFIG"][$k] ?? $d; }
function mp_audit_write(PDO $pdo, ?int $tenantId, ?int $userId, ?int $agentId, string $action, string $detail = '', ?string $ip = null, bool $tenantColumnRequired = false): void
{
    $stmt = $pdo->prepare('INSERT INTO audit_log (tenant_id, user_id, agent_id, action, detail, ip) VALUES (?,?,?,?,?,?)');
    $stmt->execute([$tenantId, $userId, $agentId, $action, mb_substr($detail, 0, 512), mb_substr($ip ?? '', 0, 45)]);
}
PHP
);
foreach (['tenancy.php', 'managed_customer.php', 'security_gateway.php', 'bitdefender_customers.php',
    'bitdefender_customer_deployment.php', 'bitdefender_provisioning.php', 'bitdefender_auto_provision.php'] as $file) {
    if (!copy(__DIR__ . '/../lib/' . $file, $fixture . '/' . $file)) throw new RuntimeException('fixture copy');
}
require_once $fixture . '/managed_customer.php';
require_once $fixture . '/bitdefender_auto_provision.php';
function bdq_check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); }

$host = getenv('MILEPOST_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('MILEPOST_TEST_DB_PORT') ?: '3306';
$user = getenv('MILEPOST_TEST_DB_USER') ?: 'root';
$pass = getenv('MILEPOST_TEST_DB_PASS') ?: null;
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone='+00:00'"];
$dsn = "mysql:host=$host;port=$port;charset=utf8mb4";
$root = new PDO($dsn, $user, $pass, $opts);
$schema = 'milepost_bdq_test_' . bin2hex(random_bytes(6));
$root->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4");
try {
    $pdo = new PDO($dsn . ';dbname=' . $schema, $user, $pass, $opts);
    $pdo->exec('CREATE TABLE tenants (id INT UNSIGNED PRIMARY KEY, slug VARCHAR(64) UNIQUE, status VARCHAR(16)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE clients (id INT UNSIGNED PRIMARY KEY, tenant_id INT UNSIGNED, name VARCHAR(128), suite_customer_id CHAR(36)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED PRIMARY KEY, tenant_id INT UNSIGNED, role VARCHAR(16), is_active TINYINT) ENGINE=InnoDB');
    $pdo->exec("CREATE TABLE audit_log (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id INT UNSIGNED NULL, user_id INT UNSIGNED NULL, agent_id INT UNSIGNED NULL, action VARCHAR(64) NOT NULL, detail VARCHAR(512) NOT NULL DEFAULT '', ip VARCHAR(45) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    $migration = mp_test_migration('2026-12-07_bitdefender_provision_requests.sql');
    mp_test_execute_sql_file($pdo, $migration);
    mp_test_execute_sql_file($pdo, $migration);
    $keys = $pdo->query("SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bitdefender_provision_requests' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['tenant_id' => 'tenants', 'client_id' => 'clients', 'requested_by' => 'users'] as $col => $parent) {
        bdq_check(($keys['fk_bd_provision_requests_' . $col] ?? null) === $parent, 'parent FK ' . $col);
    }
    $pdo->exec("INSERT INTO tenants VALUES (1,'tenant-a','active'), (2,'tenant-b','active')");
    $pdo->exec("INSERT INTO users VALUES (7,1,'admin',1),(8,2,'admin',1),(9,1,'tech',1),(10,1,'admin',0)");
    $uuid = static fn(int $id): string => sprintf('01234567-89ab-4def-8123-%012d', $id);
    $cmp = static fn(int $id): string => 'cmp_' . sprintf('%032x', $id);
    $insert = $pdo->prepare('INSERT INTO clients VALUES (?,?,?,?)');
    foreach ([1 => 'Harbor', 2 => 'Foreign', 3 => 'No identity', 4 => 'Mapped empty', 5 => 'Unread packages',
        6 => 'Pending', 7 => str_repeat('é', 65), 8 => 'Held signup', 9 => 'Manual company',
        11 => 'Already set up'] as $id => $name) {
        $insert->execute([$id, $id === 2 ? 2 : 1, $name, $id === 3 ? null : $uuid($id)]);
    }
    $raw = ['enabled' => true, 'base_url' => 'https://gateway.example.test', 'tenant_slugs' => ['tenant-a','tenant-b'],
        'key_id' => 'synthetic-reader', 'hmac_secret' => str_repeat('r', 32), 'customer_companies_enabled' => true,
        'customer_tenant_slugs' => ['tenant-a','tenant-b'], 'customer_provisioning_enabled' => true,
        'customer_provisioning_key_id' => 'synthetic-writer', 'customer_provisioning_hmac_secret' => str_repeat('w', 32),
        'deploy_enabled' => true, 'deploy_key_id' => 'synthetic-deploy', 'deploy_hmac_secret' => str_repeat('d', 32),
        'customer_auto_provision_enabled' => true];
    $CONFIG['security_gateway'] = $raw;
    tenant_bind(1);
    $bound = [4 => 'Mapped empty', 5 => 'Unread packages', 11 => 'Already set up'];
    $extraCompanies = [9 => 'MANUAL COMPANY'];
    $calls = []; $timeouts = []; $ops = []; $afterRead = null; $onRoute = null; $outcomes = []; $loseReply = null; $conflictReadFails = false;
    $transport = static function ($url, $headers, $timeout, $max, $method, $body)
        use (&$calls, &$timeouts, &$ops, &$bound, &$extraCompanies, &$afterRead, &$onRoute, &$outcomes, &$loseReply, &$conflictReadFails, $uuid, $cmp): array {
        $path = parse_url($url, PHP_URL_PATH);
        $calls[] = [$method, $path];
        $timeouts[] = [$method, $path, $timeout];
        if ($onRoute !== null) {
            $custom = $onRoute($method, $path, $timeout, $body);
            if ($custom !== null) return $custom;
        }
        $ok = static fn(array $data): array => ['status' => 200, 'error' => '', 'body' => json_encode($data, JSON_THROW_ON_ERROR)];
        $at = gmdate('c');
        if ($method === 'GET' && $path === '/v1/tenants/tenant-a/customer-companies') {
            if ($conflictReadFails) { $conflictReadFails = false; return ['status' => 503, 'error' => '', 'body' => '']; }
            $companies = []; $bindings = [];
            foreach ($bound + $extraCompanies as $id => $name) {
                $companies[] = ['company_ref' => $cmp($id), 'display_name' => $name, 'verified_at' => $at, 'available' => true];
                if (isset($bound[$id])) $bindings[] = ['customer_id' => $uuid($id), 'company_ref' => $cmp($id), 'created_at' => $at, 'mapping_revision' => 1];
            }
            return $ok(['source_mode' => 'live', 'connection' => ['display_name' => 'Partner', 'verified_at' => $at],
                'companies' => $companies, 'bindings' => $bindings]);
        }
        if (!preg_match('~^/v1/tenants/tenant-a/customers/([^/]+)/(.*)$~D', $path, $m)) throw new RuntimeException('unexpected route');
        [, $customer, $route] = $m;
        $id = (int)substr($customer, -12);
        if ($method === 'GET' && $route === 'provisions') {
            if ($afterRead !== null) { $hook = $afterRead; $afterRead = null; $hook(); }
            return $ok(['operations' => array_values($ops[$id] ?? [])]);
        }
        if ($method === 'GET' && $route === 'packages') {
            if (!isset($bound[$id]) || $id === 5) return ['status' => 503, 'body' => 'PRIVATE-GATEWAY-DETAIL', 'error' => ''];
            $available = $id === 11 || ($ops[$id]['package']['state'] ?? '') === 'succeeded';
            $items = $available ? [['package_ref' => 'pkg_' . sprintf('%032x', $id), 'name' => 'Available for this client',
                'platform' => 'windows', 'modules' => array_fill_keys(['antimalware','advanced_threat_control','advanced_anti_exploit',
                    'network_attack_defense','firewall','content_control','device_control','edr_sensor'], 'unknown'),
                'removes_competitors' => 'unknown', 'warnings' => [], 'observed_at' => $at, 'facts_hash' => str_repeat('f', 64)]] : [];
            return $ok(['binding' => ['tenant' => 'tenant-a', 'customer_id' => $customer, 'company_ref' => $cmp($id), 'mapping_revision' => 1],
                'source_mode' => 'live', 'observed_at' => $at, 'items' => $items]);
        }
        $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if ($method !== 'POST' || $payload['actor'] !== ['type' => 'milepost_user','id' => '7','role' => 'admin']) throw new RuntimeException('incorrect actor or method');
        if (preg_match('~^provisions/(op_[a-f0-9]{32})/reconcile$~D', $route, $ref)) {
            foreach ($ops[$id] as $kind => $op) {
                if ($op['operation_ref'] !== $ref[1]) continue;
                $ops[$id][$kind]['state'] = 'succeeded';
                if ($kind === 'company') $bound[$id] = $op['name'];
                return $ok(['operation' => $ops[$id][$kind]]);
            }
            throw new RuntimeException('unknown receipt');
        }
        if (!in_array($route, ['company','packages'], true) || ($route === 'packages' && !isset($bound[$id]))) throw new RuntimeException('unscoped write');
        $kind = $route === 'company' ? 'company' : 'package';
        if ($id === 14 && $kind === 'company') {
            $extraCompanies[14] = 'Conflict during submit';
            $conflictReadFails = true;
            return ['status' => 409, 'error' => '', 'body' => ''];
        }
        $state = $outcomes[$id] ?? 'succeeded';
        $op = ['operation_ref' => 'op_' . bin2hex(random_bytes(16)), 'customer_id' => $customer, 'kind' => $kind,
            'name' => $payload['name'], 'state' => $state, 'created_at' => $at, 'updated_at' => $at];
        $ops[$id][$kind] = $op;
        if ($kind === 'company' && $state === 'succeeded') $bound[$id] = $payload['name'];
        if ($loseReply === $id) { $loseReply = null; return ['status' => 0, 'error' => 'transport_error', 'body' => '']; }
        return $ok(['operation' => $op]);
    };
    $off = array_replace($raw, ['customer_auto_provision_enabled' => false, 'customer_auto_provision_protection_model' => '']);
    $planned = mp_bd_auto_plan($pdo, 'tenant-a', $off, $transport);
    $actions = array_column($planned, 'action', 'id');
    bdq_check(!isset($actions[2]) && $actions[1] === 'create_company' && $actions[4] === 'create_package'
        && $actions[3] === 'blocked:missing_customer_id' && $actions[7] === 'blocked:company_name_too_long'
        && $actions[9] === 'blocked:company_name_exists' && $actions[5] === 'blocked:catalogue_unavailable'
        && $actions[11] === 'none', 'truthful plan while off');
    bdq_check(array_unique(array_column($calls, 0)) === ['GET'] && (int)$pdo->query('SELECT COUNT(*) FROM bitdefender_provision_requests')->fetchColumn() === 0, 'plan only reads');
    $output = json_encode($planned, JSON_THROW_ON_ERROR);
    foreach (['cmp_', 'op_', 'pkg_', $uuid(4), 'https://', 'synthetic-writer', str_repeat('r', 32), 'PRIVATE-'] as $private) {
        bdq_check(!str_contains($output, $private), 'plan output excludes private evidence');
    }
    $CONFIG['security_gateway'] = $off;
    bdq_check(!mp_bd_auto_enqueue($pdo, 1, 1, 'company', 7), 'off leaves the queue empty');
    $CONFIG['security_gateway'] = $raw;
    bdq_check(!mp_bd_auto_enqueue($pdo, 1, 2, 'company', 7) && !mp_bd_auto_enqueue($pdo, 2, 2, 'company', 8)
        && !mp_bd_auto_enqueue($pdo, 1, 1, 'company', 8), 'foreign client, tenant and actor refused');
    bdq_check(mp_bd_auto_enqueue($pdo, 1, 1, 'company', 7) && !mp_bd_auto_enqueue($pdo, 1, 1, 'company', 7), 'second enqueue is a no-op');
    // Unavailable queue storage returns normally to the client-add caller; operator-CLI null-admin enqueue lands in needs_admin.
    $brokenPdo = new class extends PDO {
        public function __construct() {}
        public function prepare(string $query, array $options = []): PDOStatement|false { throw new PDOException('queue unavailable'); }
    };
    bdq_check(!mp_bd_auto_enqueue($brokenPdo, 1, 8, 'company', null), 'unavailable enqueue returns normally to the client-add caller');
    bdq_check(mp_bd_auto_enqueue($pdo, 1, 8, 'company', null), 'operator-CLI null-admin enqueue');
    $row = static function (int $id, string $kind = 'company') use ($pdo): array {
        $q = $pdo->prepare('SELECT * FROM bitdefender_provision_requests WHERE tenant_id=1 AND client_id=? AND kind=?');
        $q->execute([$id,$kind]); return $q->fetch() ?: [];
    };
    bdq_check($row(8)['state'] === 'needs_admin' && $row(8)['requested_by'] === null, 'null-admin enqueue needs a real administrator');
    $calls = [];
    $pdo->beginTransaction();
    $refused = false;
    try { mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport); } catch (LogicException) { $refused = true; }
    $pdo->rollBack();
    bdq_check($refused && $calls === [], 'creation cannot escape an uncommitted client transaction');
    $counts = mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(1)['state'] === 'done' && $row(1,'package')['state'] === 'done'
        && array_filter($counts, 'is_int') === $counts, 'company binds and client package follows in the same run; counts only');
    $posts = array_column(array_filter($calls, static fn($call) => $call[0] === 'POST'), 1);
    bdq_check($posts === ['/v1/tenants/tenant-a/customers/' . $uuid(1) . '/company', '/v1/tenants/tenant-a/customers/' . $uuid(1) . '/packages'], 'exactly two client-specific writes');
    bdq_check(mp_bd_auto_enqueue($pdo, 1, 6, 'company', 7), 'pending fixture');
    $outcomes[6] = 'created';
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(6)['state'] === 'submitted', 'reference persisted for reconciliation');
    $pdo->exec("UPDATE bitdefender_provision_requests SET next_attempt_at=UTC_TIMESTAMP() WHERE client_id=6");
    $calls = [];
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(6)['state'] === 'done' && in_array(['POST','/v1/tenants/tenant-a/customers/' . $uuid(6) . '/provisions/' . $ops[6]['company']['operation_ref'] . '/reconcile'], $calls, true)
        && !in_array(['POST','/v1/tenants/tenant-a/customers/' . $uuid(6) . '/company'], $calls, true), 'created receipt reconciled without resubmission');
    foreach ([8,9,10] as $wrong) bdq_check(!mp_bd_auto_retry($pdo, 'tenant-a', $raw, 8, 'company', $wrong), 'only an active local admin can take over');
    bdq_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 8, 'company', 7), 'admin takes over null-admin hold');
    bdq_check($row(8)['state'] === 'queued' && $row(8)['reason_code'] === '', 'retry resets display reason on normal hold');
    $afterRead = static fn() => $pdo->exec("UPDATE users SET role='tech' WHERE id=7");
    $calls = [];
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(8)['reason_code'] === 'admin_required' && !in_array('POST', array_column($calls,0), true), 'demotion between preflight and write blocks transport');
    $pdo->exec("UPDATE users SET role='admin' WHERE id=7");
    $outcomes[8] = 'unknown';
    bdq_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 8, 'company', 7), 'admin resumes');
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(8)['reason_code'] === 'outcome_unknown', 'unknown quarantined');
    mp_bd_auto_retry($pdo, 'tenant-a', $raw, 8, 'company', 7);
    bdq_check($row(8)['state'] === 'queued' && $row(8)['reason_code'] === 'checking_receipt', 'retry clears stale unknown reason while keeping receipt guard');
    $calls = [];
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(8)['state'] === 'needs_admin' && !in_array('POST', array_column($calls,0), true), 'manual retry rechecks an unknown receipt without replay');
    $before = count($calls);
    mp_bd_auto_run_tenant($pdo, 'tenant-b', $raw, 40, $transport);
    bdq_check(count($calls) === $before, 'bound tenant cannot drive another allowlisted slug');
    foreach ([[$off,7],[$raw,8],[$raw,9],[$raw,10]] as [$settings,$actor]) {
        $refused = false;
        try { mp_bd_auto_apply($pdo, 'tenant-a', $settings, $actor, $transport); }
        catch (RuntimeException) { $refused = true; }
        bdq_check($refused && count($calls) === $before, 'apply refuses before transport with disabled settings or invalid admin');
    }
    // Held queues can outlive a manual connection. Apply should report their actual state.
    mp_bd_auto_enqueue($pdo, 1, 9, 'company', null);
    mp_bd_auto_enqueue($pdo, 1, 11, 'company', null);
    $applied = mp_bd_auto_apply($pdo, 'tenant-a', $raw, 7, $transport);
    bdq_check($row(4,'package')['state'] === 'done' && $row(5,'package') === []
        && $row(3)['reason_code'] === 'missing_customer_id' && $row(9)['reason_code'] === 'company_name_exists'
        && $row(11)['state'] === 'done' && $row(11,'package') === [],
        'apply fills verified empty catalogues and records actionable local blockers');
    bdq_check(array_column($applied['plan'], 'action', 'id')[8] === 'blocked:outcome_unknown', 'dry-run review exposes prior unknown');

    $insert->execute([12,1,'Lost reply',$uuid(12)]);
    mp_bd_auto_enqueue($pdo, 1, 12, 'company', 7);
    $second = new PDO($dsn . ';dbname=' . $schema, $user, $pass, $opts);
    $second->query("SELECT GET_LOCK('milepost:bd-provision:1', 0)")->fetchColumn();
    $calls = [];
    bdq_check(array_sum(mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport)) === 0 && $calls === [], 'another worker owns the tenant lock');
    $second->query("SELECT RELEASE_LOCK('milepost:bd-provision:1')")->fetchColumn();
    $loseReply = 12;
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(12)['state'] === 'submitted' && $row(12)['reason_code'] === 'gateway_unavailable'
        && $row(12)['operation_ref'] === null, 'lost reply retains the submitted intent');
    $due = $pdo->prepare("UPDATE bitdefender_provision_requests SET next_attempt_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND client_id=? AND kind='company'");
    $due->execute([12]);
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $companyWrites = static fn(int $id, array $traffic): array => array_filter($traffic,
        static fn($call) => $call === ['POST','/v1/tenants/tenant-a/customers/' . $uuid($id) . '/company']);
    bdq_check($row(12)['state'] === 'done' && $row(12,'package')['state'] === 'done'
        && count($companyWrites(12, $calls)) === 1, 'read-back recovers both steps without a second company create');
    $insert->execute([13,1,'Rejected',$uuid(13)]);
    mp_bd_auto_enqueue($pdo, 1, 13, 'company', 7);
    $outcomes[13] = 'failed'; $calls = [];
    for ($i = 0; $i < 3; ++$i) {
        $due->execute([13]);
        mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    }
    bdq_check($row(13)['reason_code'] === 'attempts_exhausted' && (int)$row(13)['attempts'] === 3
        && count($companyWrites(13, $calls)) === 3, 'only three rejected creates before an administrator must intervene');
    $insert->execute([14,1,'Conflict during submit',$uuid(14)]);
    mp_bd_auto_enqueue($pdo, 1, 14, 'company', 7); $calls = [];
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(14)['state'] === 'submitted' && $row(14)['next_attempt_at'] !== null, '409 followed by an unavailable catalogue must wait for a read');
    $due->execute([14]);
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(14)['reason_code'] === 'company_name_exists' && count($companyWrites(14, $calls)) === 1,
        'retry a failed conflict read without issuing another creation');
    $insert->execute([15,1,'Removed during preflight',$uuid(15)]);
    mp_bd_auto_enqueue($pdo, 1, 15, 'company', 7); $calls = [];
    $afterRead = static fn() => $pdo->exec('DELETE FROM clients WHERE tenant_id=1 AND id=15');
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(15) === [] && !in_array('POST', array_column($calls, 0), true), 'a removed client cannot trigger a write after its preflight read');

    // Finding 1: create POSTs always send with the full 90 s timeout even with 1 s of budget left; out-of-budget stops cleanly.
    $insert->execute([16,1,'Tight budget',$uuid(16)]);
    mp_bd_auto_enqueue($pdo, 1, 16, 'company', 7);
    $timeouts = []; $calls = [];
    $fixedNow = 500.0;
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 1, $transport, static fn(): float => $fixedNow);
    $postTimeouts = array_values(array_map(static fn($t) => $t[2], array_filter($timeouts, static fn($t) => $t[0] === 'POST')));
    bdq_check($row(16)['state'] === 'done' && $row(16, 'package')['state'] === 'done' && $postTimeouts === [90, 90],
        'create POSTs receive the full 90 s timeout when 1 s of budget is left');

    $insert->execute([17,1,'Budget expires on preflight',$uuid(17)]);
    mp_bd_auto_enqueue($pdo, 1, 17, 'company', 7);
    $pdo->exec("UPDATE bitdefender_provision_requests SET next_attempt_at='2026-01-01 00:00:00' WHERE tenant_id=1 AND client_id=17");
    $before17 = $row(17);
    $fakeNow = 1000.0;
    $clock = static function () use (&$fakeNow): float { return $fakeNow; };
    $calls = [];
    $onRoute = static function (string $m, string $p) use (&$fakeNow): ?array {
        if ($m === 'GET' && str_ends_with($p, '/provisions')) $fakeNow += 50.0;
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport, $clock);
    $onRoute = null;
    $after17 = $row(17);
    bdq_check($after17['state'] === $before17['state'] && $after17['reason_code'] === $before17['reason_code']
        && $after17['next_attempt_at'] === $before17['next_attempt_at'] && (int)$after17['attempts'] === 0
        && !in_array(['GET', '/v1/tenants/tenant-a/customer-companies'], $calls, true)
        && !in_array('POST', array_column($calls, 0), true),
        'budget expiring during preflight leaves row untouched without gateway_unavailable or intent');

    // Budget expiring right after catalogue read and before intent write writes no intent and leaves row untouched.
    $fakeNow = 2000.0;
    $calls = [];
    $onRoute = static function (string $m, string $p) use (&$fakeNow): ?array {
        if ($m === 'GET' && $p === '/v1/tenants/tenant-a/customer-companies') $fakeNow += 50.0;
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport, $clock);
    $onRoute = null;
    $after17b = $row(17);
    bdq_check($after17b['state'] === $before17['state'] && $after17b['reason_code'] === $before17['reason_code']
        && $after17b['next_attempt_at'] === $before17['next_attempt_at'] && (int)$after17b['attempts'] === 0
        && !in_array('POST', array_column($calls, 0), true),
        'budget expiring before intent write leaves row untouched and sends no POST');
    $pdo->exec('DELETE FROM bitdefender_provision_requests WHERE tenant_id=1 AND client_id=17');

    // Budget expiring after row 1 leaves row 2 completely untouched.
    $insert->execute([18,1,'Budget row one',$uuid(18)]);
    $insert->execute([19,1,'Budget row two',$uuid(19)]);
    mp_bd_auto_enqueue($pdo, 1, 18, 'company', 7);
    mp_bd_auto_enqueue($pdo, 1, 19, 'company', 7);
    $pdo->exec("UPDATE bitdefender_provision_requests SET next_attempt_at='2026-01-01 00:00:01' WHERE tenant_id=1 AND client_id=18");
    $pdo->exec("UPDATE bitdefender_provision_requests SET next_attempt_at='2026-01-01 00:00:02' WHERE tenant_id=1 AND client_id=19");
    $before19 = $row(19);
    $fakeNow = 3000.0;
    $onRoute = static function (string $m, string $p) use (&$fakeNow): ?array {
        if ($m === 'POST' && str_ends_with($p, '/company')) $fakeNow += 50.0;
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport, $clock);
    $onRoute = null;
    $after19 = $row(19);
    bdq_check($row(18)['state'] === 'done' && $after19['state'] === 'queued'
        && $after19['reason_code'] === $before19['reason_code'] && $after19['next_attempt_at'] === $before19['next_attempt_at'],
        'budget expiring after first row leaves second row untouched');
    $pdo->exec('DELETE FROM bitdefender_provision_requests WHERE tenant_id=1 AND client_id IN (18,19)');

    // Finding 2: Protection "Set up now" inserts a queued row or takes over an existing needs_admin row.
    $insert->execute([20,1,'Discovered client',$uuid(20)]);
    foreach ([8,9,10] as $wrong) bdq_check(!mp_bd_auto_setup($pdo, 'tenant-a', $raw, 20, 'company', $wrong), 'setup requires active tenant admin');
    bdq_check(!mp_bd_auto_setup($pdo, 'tenant-a', $raw, 2, 'company', 7), 'setup refuses foreign client');
    bdq_check(mp_bd_auto_setup($pdo, 'tenant-a', $raw, 20, 'company', 7), 'setup queues client with no row');
    bdq_check($row(20)['state'] === 'queued' && (int)$row(20)['requested_by'] === 7, 'setup sets queued state and acting admin');
    bdq_check(!mp_bd_auto_setup($pdo, 'tenant-a', $raw, 20, 'company', 7), 'setup refuses duplicate while already queued');
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='needs_admin', reason_code='admin_required', requested_by=NULL WHERE tenant_id=1 AND client_id=20");
    bdq_check(mp_bd_auto_setup($pdo, 'tenant-a', $raw, 20, 'company', 7), 'setup takes over an existing needs_admin row');
    bdq_check($row(20)['state'] === 'queued' && (int)$row(20)['requested_by'] === 7 && $row(20)['reason_code'] === '', 'setup takeover resets reason and claims admin');
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(20)['state'] === 'done' && $row(20, 'package')['state'] === 'done', 'setup row finishes end-to-end');

    // Finding 3: package 409 handling across packages read and package POST re-read cases.
    $pkgItem = static fn(int $id, string $name): array => [
        'package_ref' => 'pkg_' . sprintf('%032x', $id), 'name' => $name, 'platform' => 'windows',
        'modules' => array_fill_keys(['antimalware','advanced_threat_control','advanced_anti_exploit',
            'network_attack_defense','firewall','content_control','device_control','edr_sensor'], 'unknown'),
        'removes_competitors' => 'unknown', 'warnings' => [], 'observed_at' => gmdate('c'), 'facts_hash' => str_repeat('e', 64),
    ];
    $pkgEnvelope = static fn(int $id, array $items): array => [
        'status' => 200, 'error' => '', 'body' => json_encode([
            'binding' => ['tenant' => 'tenant-a', 'customer_id' => $uuid($id), 'company_ref' => $cmp($id), 'mapping_revision' => 1],
            'source_mode' => 'live', 'observed_at' => gmdate('c'), 'items' => $items,
        ], JSON_THROW_ON_ERROR),
    ];
    // 3a: 409 on GET /packages gives not_bound.
    $insert->execute([21,1,'Unbound pkg read',$uuid(21)]);
    mp_bd_auto_enqueue($pdo, 1, 21, 'package', 7);
    $calls = [];
    $onRoute = static fn(string $m, string $p): ?array => ($m === 'GET' && str_ends_with($p, '/packages')) ? ['status' => 409, 'error' => '', 'body' => ''] : null;
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(21, 'package')['state'] === 'needs_admin' && $row(21, 'package')['reason_code'] === 'not_bound'
        && !in_array('POST', array_column($calls, 0), true), '409 on packages read gives not_bound');

    // 3b: POST /packages 409 + re-read contains matching name -> package_name_exists.
    $insert->execute([22,1,'Pkg Exists',$uuid(22)]);
    $bound[22] = 'Pkg Exists';
    mp_bd_auto_enqueue($pdo, 1, 22, 'package', 7);
    $pkgReadCount = 0;
    $onRoute = static function (string $m, string $p) use (&$pkgReadCount, $pkgEnvelope, $pkgItem): ?array {
        if ($m === 'GET' && str_ends_with($p, '/packages')) {
            return ++$pkgReadCount === 1 ? $pkgEnvelope(22, []) : $pkgEnvelope(22, [$pkgItem(22, 'PKG EXISTS - WINDOWS')]);
        }
        if ($m === 'POST' && str_ends_with($p, '/packages')) return ['status' => 409, 'error' => '', 'body' => ''];
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(22, 'package')['state'] === 'needs_admin' && $row(22, 'package')['reason_code'] === 'package_name_exists',
        'package POST 409 with matching name in re-read gives package_name_exists');

    // 3c: POST /packages 409 + re-read contains only a different package name -> gateway_refused.
    $insert->execute([23,1,'Pkg Other Name',$uuid(23)]);
    $bound[23] = 'Pkg Other Name';
    mp_bd_auto_enqueue($pdo, 1, 23, 'package', 7);
    $pkgReadCount = 0;
    $onRoute = static function (string $m, string $p) use (&$pkgReadCount, $pkgEnvelope, $pkgItem): ?array {
        if ($m === 'GET' && str_ends_with($p, '/packages')) {
            return ++$pkgReadCount === 1 ? $pkgEnvelope(23, []) : $pkgEnvelope(23, [$pkgItem(23, 'Something Else - Windows')]);
        }
        if ($m === 'POST' && str_ends_with($p, '/packages')) return ['status' => 409, 'error' => '', 'body' => ''];
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(23, 'package')['state'] === 'needs_admin' && $row(23, 'package')['reason_code'] === 'gateway_refused',
        'package POST 409 without that name in re-read gives gateway_refused');

    // 3d: POST /packages 409 + re-read returns empty list -> gateway_refused.
    $insert->execute([24,1,'Pkg Empty Reread',$uuid(24)]);
    $bound[24] = 'Pkg Empty Reread';
    mp_bd_auto_enqueue($pdo, 1, 24, 'package', 7);
    $onRoute = static function (string $m, string $p) use ($pkgEnvelope): ?array {
        if ($m === 'GET' && str_ends_with($p, '/packages')) return $pkgEnvelope(24, []);
        if ($m === 'POST' && str_ends_with($p, '/packages')) return ['status' => 409, 'error' => '', 'body' => ''];
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(24, 'package')['state'] === 'needs_admin' && $row(24, 'package')['reason_code'] === 'gateway_refused',
        'package POST 409 with empty re-read gives gateway_refused');

    // 3e: POST /packages 409 + re-read returns 409 -> not_bound.
    $insert->execute([25,1,'Pkg Unbound Reread',$uuid(25)]);
    $bound[25] = 'Pkg Unbound Reread';
    mp_bd_auto_enqueue($pdo, 1, 25, 'package', 7);
    $pkgReadCount = 0;
    $onRoute = static function (string $m, string $p) use (&$pkgReadCount, $pkgEnvelope): ?array {
        if ($m === 'GET' && str_ends_with($p, '/packages')) {
            return ++$pkgReadCount === 1 ? $pkgEnvelope(25, []) : ['status' => 409, 'error' => '', 'body' => ''];
        }
        if ($m === 'POST' && str_ends_with($p, '/packages')) return ['status' => 409, 'error' => '', 'body' => ''];
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(25, 'package')['state'] === 'needs_admin' && $row(25, 'package')['reason_code'] === 'not_bound',
        'package POST 409 followed by 409 on re-read gives not_bound');

    // Finding 7: an op stuck in created for >24 h becomes needs_admin receipt_unavailable.
    $insert->execute([26,1,'Stuck created',$uuid(26)]);
    $stuckRef = 'op_' . str_repeat('6', 32);
    $stuckAt = gmdate('c', time() - 90000);
    $ops[26]['company'] = ['operation_ref' => $stuckRef, 'customer_id' => $uuid(26), 'kind' => 'company',
        'name' => 'Stuck created', 'state' => 'created', 'created_at' => $stuckAt, 'updated_at' => $stuckAt];
    mp_bd_auto_enqueue($pdo, 1, 26, 'company', 7);
    $onRoute = static function (string $m, string $p) use ($ops): ?array {
        if ($m === 'POST' && str_ends_with($p, '/reconcile')) {
            return ['status' => 200, 'error' => '', 'body' => json_encode(['operation' => $ops[26]['company']], JSON_THROW_ON_ERROR)];
        }
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(26)['state'] === 'needs_admin' && $row(26)['reason_code'] === 'receipt_unavailable'
        && $row(26)['next_attempt_at'] === null && $row(26)['operation_ref'] === $stuckRef,
        'op stuck in created past 24h stops reconciling and needs admin');

    // Finding 8: succeeded company receipt without binding in catalogue gives needs_admin not_bound (both POST and read-back).
    $insert->execute([27,1,'Unbound POST success',$uuid(27)]);
    mp_bd_auto_enqueue($pdo, 1, 27, 'company', 7);
    $onRoute = static function (string $m, string $p) use ($uuid): ?array {
        if ($m === 'POST' && str_ends_with($p, '/company')) {
            $at = gmdate('c');
            return ['status' => 200, 'error' => '', 'body' => json_encode(['operation' => [
                'operation_ref' => 'op_' . str_repeat('7', 32), 'customer_id' => $uuid(27), 'kind' => 'company',
                'name' => 'Unbound POST success', 'state' => 'succeeded', 'created_at' => $at, 'updated_at' => $at,
            ]], JSON_THROW_ON_ERROR)];
        }
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(27)['state'] === 'needs_admin' && $row(27)['reason_code'] === 'not_bound' && $row(27, 'package') === [],
        'succeeded company POST without binding needs admin not_bound');

    $insert->execute([28,1,'Unbound ledger success',$uuid(28)]);
    $at28 = gmdate('c');
    $ops[28]['company'] = ['operation_ref' => 'op_' . str_repeat('8', 32), 'customer_id' => $uuid(28), 'kind' => 'company',
        'name' => 'Unbound ledger success', 'state' => 'succeeded', 'created_at' => $at28, 'updated_at' => $at28];
    mp_bd_auto_enqueue($pdo, 1, 28, 'company', 7);
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(28)['state'] === 'needs_admin' && $row(28)['reason_code'] === 'not_bound' && $row(28, 'package') === [],
        'succeeded company receipt on read-back without binding needs admin not_bound');

    // Finding 9(a) & 9(b): retry clears stale display reason while preserving unknown/receipt guard across 503;
    // once manually bound, a needs_admin receipt_unavailable row with no gateway op closes as done.
    $insert->execute([29,1,'Stale receipt row',$uuid(29)]);
    $pdo->exec("INSERT INTO bitdefender_provision_requests (tenant_id,client_id,kind,state,reason_code,operation_ref,requested_by,attempts)
        VALUES (1,29,'company','needs_admin','receipt_unavailable',NULL,7,1)");
    bdq_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 29, 'company', 7), 'retry receipt_unavailable hold');
    bdq_check($row(29)['state'] === 'queued' && $row(29)['reason_code'] === 'checking_receipt',
        'retry replaces stale receipt_unavailable display reason with checking_receipt');
    $onRoute = static fn(string $m, string $p): ?array => ($m === 'GET' && str_ends_with($p, '/provisions')) ? ['status' => 503, 'error' => '', 'body' => ''] : null;
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(29)['state'] === 'queued' && $row(29)['reason_code'] === 'checking_receipt',
        'transient 503 preserves receipt-check guard on ref-less retry');
    $due->execute([29]);
    $calls = [];
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(29)['state'] === 'needs_admin' && $row(29)['reason_code'] === 'receipt_unavailable'
        && !in_array('POST', array_column($calls, 0), true),
        'without a binding, empty ledger still refuses replay');
    // Now admin manually connects the company; retry + worker closes the company row as done and queues its package.
    $bound[29] = 'Stale receipt row';
    bdq_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 29, 'company', 7), 'retry after manual connect');
    $calls = [];
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(29)['state'] === 'done' && $row(29)['reason_code'] === 'verified'
        && $row(29, 'package')['state'] === 'done'
        && !in_array(['POST', '/v1/tenants/tenant-a/customers/' . $uuid(29) . '/company'], $calls, true),
        'verified binding closes no-op receipt_unavailable company row as done without recreating company');

    // Round 3 Finding 1: manual connect helper closes company hold AND queues package row; next worker creates or sees existing package.
    $insert->execute([30,1,'Manual connect close',$uuid(30)]);
    $pdo->exec("INSERT INTO bitdefender_provision_requests (tenant_id,client_id,kind,state,reason_code,operation_ref,requested_by,attempts)
        VALUES (1,30,'company','needs_admin','receipt_unavailable',NULL,7,1)");
    $bound[30] = 'Manual connect close';
    bdq_check(mp_bd_auto_close_bound_company($pdo, 30, 7), 'manual connect helper closes receipt_unavailable company hold');
    bdq_check($row(30)['state'] === 'done' && $row(30)['reason_code'] === 'verified'
        && $row(30, 'package')['state'] === 'queued' && (int)$row(30, 'package')['requested_by'] === 7,
        'manual connect helper marks company done and queues package row');
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(30, 'package')['state'] === 'done' && $row(30, 'package')['reason_code'] === 'verified',
        'worker creates queued package after manual connect close');

    $insert->execute([33,1,'Manual connect existing pkg',$uuid(33)]);
    $pdo->exec("INSERT INTO bitdefender_provision_requests (tenant_id,client_id,kind,state,reason_code,operation_ref,requested_by,attempts)
        VALUES (1,33,'company','needs_admin','company_name_exists',NULL,7,0)");
    $bound[33] = 'Manual connect existing pkg';
    bdq_check(mp_bd_auto_close_bound_company($pdo, 33, 7), 'helper closes company_name_exists hold');
    bdq_check($row(33, 'package')['state'] === 'queued', 'helper queues package row before checking catalogue');
    $calls = [];
    $onRoute = static fn(string $m, string $p): ?array => ($m === 'GET' && str_ends_with($p, '/packages'))
        ? $pkgEnvelope(33, [$pkgItem(33, 'Existing Windows')]) : null;
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(33, 'package')['state'] === 'done' && $row(33, 'package')['reason_code'] === 'package_available'
        && !in_array('POST', array_column($calls, 0), true),
        'worker finishes queued package as package_available when catalogue is non-empty');

    // Round 3 Finding 2: company POST 409 without matching name in re-read catalogue gives gateway_refused (not company_name_exists).
    $insert->execute([35,1,'Company 409 refused',$uuid(35)]);
    mp_bd_auto_enqueue($pdo, 1, 35, 'company', 7);
    $onRoute = static fn(string $m, string $p): ?array => ($m === 'POST' && str_ends_with($p, '/company'))
        ? ['status' => 409, 'error' => '', 'body' => ''] : null;
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(35)['state'] === 'needs_admin' && $row(35)['reason_code'] === 'gateway_refused',
        'company POST 409 without name in re-read catalogue gives gateway_refused');

    // Round 3 Finding 3: a verified binding closes a company row whose op is stuck in created or creating without re-creating.
    $insert->execute([36,1,'Bound stuck created',$uuid(36)]);
    $ref36 = 'op_' . str_repeat('4', 32);
    $at36 = gmdate('c', time() - 90000);
    $ops[36]['company'] = ['operation_ref' => $ref36, 'customer_id' => $uuid(36), 'kind' => 'company',
        'name' => 'Bound stuck created', 'state' => 'created', 'created_at' => $at36, 'updated_at' => $at36];
    $pdo->exec("INSERT INTO bitdefender_provision_requests (tenant_id,client_id,kind,state,reason_code,operation_ref,requested_by,attempts)
        VALUES (1,36,'company','needs_admin','receipt_unavailable','$ref36',7,1)");
    $bound[36] = 'Bound stuck created';
    bdq_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 36, 'company', 7), 'retry bound stuck created company');
    $calls = [];
    $onRoute = static function (string $m, string $p) use ($ops): ?array {
        if ($m === 'POST' && str_ends_with($p, '/reconcile')) {
            return ['status' => 200, 'error' => '', 'body' => json_encode(['operation' => $ops[36]['company']], JSON_THROW_ON_ERROR)];
        }
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(36)['state'] === 'done' && $row(36)['reason_code'] === 'verified'
        && $row(36, 'package')['state'] === 'done'
        && !in_array(['POST', '/v1/tenants/tenant-a/customers/' . $uuid(36) . '/company'], $calls, true),
        'verified binding closes stuck created company op as done without re-creating');

    $insert->execute([37,1,'Bound stuck creating',$uuid(37)]);
    $ref37 = 'op_' . str_repeat('5', 32);
    $at37 = gmdate('c', time() - 600);
    $ops[37]['company'] = ['operation_ref' => $ref37, 'customer_id' => $uuid(37), 'kind' => 'company',
        'name' => 'Bound stuck creating', 'state' => 'creating', 'created_at' => $at37, 'updated_at' => $at37];
    $pdo->exec("INSERT INTO bitdefender_provision_requests (tenant_id,client_id,kind,state,reason_code,operation_ref,requested_by,attempts,next_attempt_at)
        VALUES (1,37,'company','submitted','checking_receipt','$ref37',7,1,UTC_TIMESTAMP())");
    $bound[37] = 'Bound stuck creating';
    $calls = [];
    $onRoute = static function (string $m, string $p) use ($ops): ?array {
        if ($m === 'POST' && str_ends_with($p, '/reconcile')) {
            return ['status' => 200, 'error' => '', 'body' => json_encode(['operation' => $ops[37]['company']], JSON_THROW_ON_ERROR)];
        }
        return null;
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(37)['state'] === 'done' && $row(37)['reason_code'] === 'verified'
        && $row(37, 'package')['state'] === 'done'
        && !in_array(['POST', '/v1/tenants/tenant-a/customers/' . $uuid(37) . '/company'], $calls, true),
        'verified binding closes creating company op as done without re-creating');

    // Round 3 Finding 4: a ref-less needs_admin receipt_unavailable package row with no op closes as package_available when non-empty.
    $insert->execute([38,1,'Stale pkg receipt',$uuid(38)]);
    $bound[38] = 'Stale pkg receipt';
    $pdo->exec("INSERT INTO bitdefender_provision_requests (tenant_id,client_id,kind,state,reason_code,operation_ref,requested_by,attempts)
        VALUES (1,38,'package','needs_admin','receipt_unavailable',NULL,7,1)");
    bdq_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 38, 'package', 7), 'retry ref-less receipt_unavailable package while empty');
    $calls = [];
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(38, 'package')['state'] === 'needs_admin' && $row(38, 'package')['reason_code'] === 'receipt_unavailable'
        && !in_array('POST', array_column($calls, 0), true),
        'ref-less receipt_unavailable package stays needs_admin when package list is empty');
    bdq_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 38, 'package', 7), 'retry ref-less receipt_unavailable package once package exists');
    $calls = [];
    $onRoute = static fn(string $m, string $p): ?array => ($m === 'GET' && str_ends_with($p, '/packages'))
        ? $pkgEnvelope(38, [$pkgItem(38, 'Manual Windows')]) : null;
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    $onRoute = null;
    bdq_check($row(38, 'package')['state'] === 'done' && $row(38, 'package')['reason_code'] === 'package_available'
        && !in_array('POST', array_column($calls, 0), true),
        'non-empty package list closes ref-less receipt_unavailable package row without re-creating');

    $insert->execute([31,1,'Backfill unknown ref',$uuid(31)]);
    $at31 = gmdate('c');
    $unknownRef31 = 'op_' . str_repeat('9', 32);
    $ops[31]['company'] = ['operation_ref' => $unknownRef31, 'customer_id' => $uuid(31), 'kind' => 'company',
        'name' => 'Backfill unknown ref', 'state' => 'unknown', 'created_at' => $at31, 'updated_at' => $at31];
    $insert->execute([32,1,'Backfill close receipt',$uuid(32)]);
    $pdo->exec("INSERT INTO bitdefender_provision_requests (tenant_id,client_id,kind,state,reason_code,operation_ref,requested_by,attempts)
        VALUES (1,32,'company','needs_admin','receipt_unavailable',NULL,7,1)");
    $bound[32] = 'Backfill close receipt';
    // Round 3 Finding 1 (apply gap): bound client with needs_admin company row and blocked:catalogue_unavailable package plan still gets package queued.
    $insert->execute([34,1,'Apply pkg unread',$uuid(34)]);
    $pdo->exec("INSERT INTO bitdefender_provision_requests (tenant_id,client_id,kind,state,reason_code,operation_ref,requested_by,attempts)
        VALUES (1,34,'company','needs_admin','admin_required',NULL,7,0)");
    $bound[34] = 'Apply pkg unread';
    $onRoute = static fn(string $m, string $p): ?array => ($m === 'GET' && str_contains($p, $uuid(34)) && str_ends_with($p, '/packages'))
        ? ['status' => 503, 'error' => '', 'body' => ''] : null;
    $applied2 = mp_bd_auto_apply($pdo, 'tenant-a', $raw, 7, $transport);
    $onRoute = null;
    bdq_check(!str_contains(json_encode($applied2['plan'], JSON_THROW_ON_ERROR), 'op_'), 'apply plan output never leaks operation_ref');
    bdq_check($row(31)['state'] === 'needs_admin' && $row(31)['reason_code'] === 'outcome_unknown'
        && $row(31)['operation_ref'] === $unknownRef31, 'backfill stores operation_ref on blocked:outcome_unknown');
    bdq_check($row(32)['state'] === 'done' && $row(32)['reason_code'] === 'verified',
        'backfill apply closes no-op receipt_unavailable company hold once bound');
    bdq_check($row(34)['state'] === 'done' && $row(34)['reason_code'] === 'verified'
        && $row(34, 'package')['state'] === 'queued' && $row(34, 'package')['reason_code'] === 'gateway_unavailable',
        'backfill apply queues package row when closing company hold despite blocked:catalogue_unavailable');
    $pdo->exec("UPDATE bitdefender_provision_requests SET next_attempt_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND client_id=34 AND kind='package'");
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    bdq_check($row(34, 'package')['state'] === 'done' && $row(34, 'package')['reason_code'] === 'verified',
        'queued package from blocked apply finishes once catalogue recovers');

    // Finding 4: audit trail covers setup, retry, backfill, submit and terminal results without refs, names or URLs.
    $auditRows = $pdo->query('SELECT tenant_id, user_id, agent_id, action, detail FROM audit_log ORDER BY id')->fetchAll();
    $auditActions = array_unique(array_column($auditRows, 'action'));
    foreach (['bitdefender_auto_setup', 'bitdefender_auto_retry', 'bitdefender_auto_backfill',
        'bitdefender_auto_submit', 'bitdefender_auto_result'] as $expectedAction) {
        bdq_check(in_array($expectedAction, $auditActions, true), 'audit recorded ' . $expectedAction);
    }
    foreach ($auditRows as $auditRow) {
        bdq_check((int)$auditRow['tenant_id'] === 1 && (int)$auditRow['user_id'] === 7 && $auditRow['agent_id'] === null,
            'audit row carries tenant and acting admin id');
        bdq_check(preg_match('/^client=[1-9][0-9]* kind=(?:company|package) state=(?:queued|submitted|done|needs_admin)(?: reason=[a-z_]+)?$/D', $auditRow['detail']) === 1,
            'audit detail contains only client id, kind, state and reason: ' . $auditRow['detail']);
        foreach (['op_', 'cmp_', 'pkg_', 'https://', 'Harbor', 'Discovered'] as $forbidden) {
            bdq_check(!str_contains($auditRow['detail'], $forbidden), 'audit detail excludes ' . $forbidden);
        }
    }
    tenant_unbind();
} finally {
    $root->exec("DROP DATABASE `$schema`");
}
echo "BITDEFENDER PROVISION REQUESTS MYSQL TESTS PASSED\n";
