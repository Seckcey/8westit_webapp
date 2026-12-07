<?php
/** Exercise the real migration, tenant seam, signup-shaped enqueue and signed worker routes in a scratch database. */
declare(strict_types=1);
require_once __DIR__ . '/sql_file.php';
require_once __DIR__ . '/agent_update_core_fixture.php';

$fixture = core_test_root();
core_test_put($fixture . '/bootstrap.php', '<?php function cfg($k,$d=null){return $GLOBALS["CONFIG"][$k] ?? $d;}');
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
    $calls = []; $ops = []; $afterRead = null; $outcomes = []; $loseReply = null; $conflictReadFails = false;
    $transport = static function ($url, $headers, $timeout, $max, $method, $body)
        use (&$calls, &$ops, &$bound, &$afterRead, &$outcomes, &$loseReply, &$conflictReadFails, $uuid, $cmp): array {
        $path = parse_url($url, PHP_URL_PATH);
        $calls[] = [$method, $path];
        $ok = static fn(array $data): array => ['status' => 200, 'error' => '', 'body' => json_encode($data, JSON_THROW_ON_ERROR)];
        $at = gmdate('c');
        if ($method === 'GET' && $path === '/v1/tenants/tenant-a/customer-companies') {
            if ($conflictReadFails) { $conflictReadFails = false; return ['status' => 503, 'error' => '', 'body' => '']; }
            $companies = []; $bindings = [];
            foreach ($bound + [9 => 'MANUAL COMPANY'] as $id => $name) {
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
    // Match the signup account's queue grant: it cannot supply requested_by or change a queued record.
    $signupUser = 'bdq_signup_' . bin2hex(random_bytes(6));
    $signupPass = bin2hex(random_bytes(20));
    $account = $root->quote($signupUser) . "@'%'";
    $root->exec("CREATE USER $account IDENTIFIED BY " . $root->quote($signupPass));
    try {
        $root->exec("GRANT SELECT ON `$schema`.tenants TO $account");
        $root->exec("GRANT SELECT ON `$schema`.clients TO $account");
        $signup = new PDO($dsn . ';dbname=' . $schema, $signupUser, $signupPass, $opts);
        bdq_check(!mp_bd_auto_enqueue($signup, 1, 8, 'company', null), 'unavailable enqueue returns normally to the client-add caller');
        $root->exec("GRANT INSERT(tenant_id,client_id,kind,state,reason_code,next_attempt_at)
            ON `$schema`.bitdefender_provision_requests TO $account");
        bdq_check(mp_bd_auto_enqueue($signup, 1, 8, 'company', null), 'restricted signup enqueue');
        $denied = false;
        try {
            $signup->exec("INSERT INTO bitdefender_provision_requests(tenant_id,client_id,kind,state,requested_by)
                VALUES(1,8,'package','queued',7)");
        } catch (PDOException $e) { $denied = in_array((int)($e->errorInfo[1] ?? 0), [1142,1143], true); }
        bdq_check($denied, 'signup account cannot assert an admin identity');
        $signup = null;
    } finally {
        $root->exec("DROP USER $account");
    }
    $row = static function (int $id, string $kind = 'company') use ($pdo): array {
        $q = $pdo->prepare('SELECT * FROM bitdefender_provision_requests WHERE tenant_id=1 AND client_id=? AND kind=?');
        $q->execute([$id,$kind]); return $q->fetch() ?: [];
    };
    bdq_check($row(8)['state'] === 'needs_admin' && $row(8)['requested_by'] === null, 'signup needs a real administrator');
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
    bdq_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 8, 'company', 7), 'admin takes over signup');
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
    // Signup queues can outlive a manual connection. Apply should report their actual state.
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
    tenant_unbind();
} finally {
    $root->exec("DROP DATABASE `$schema`");
}
echo "BITDEFENDER PROVISION REQUESTS MYSQL TESTS PASSED\n";
