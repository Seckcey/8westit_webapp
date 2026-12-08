<?php
/** Real MySQL transactions, the production worker/backfill and a synthetic two-generation gateway ledger. */
declare(strict_types=1);
require_once __DIR__ . '/sql_file.php';
require_once __DIR__ . '/agent_update_core_fixture.php';

function choice_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$fixture = core_test_root();
core_test_put($fixture . '/bootstrap.php', <<<'PHP'
<?php
function cfg($key, $default = null) { return $GLOBALS['CONFIG'][$key] ?? $default; }
function mp_audit_write(PDO $pdo, $tenant, $user, $agent, $action, $detail = '', $ip = null, $required = false): void {
    $pdo->prepare('INSERT INTO audit_log (tenant_id,user_id,action,detail) VALUES (?,?,?,?)')->execute([$tenant,$user,$action,$detail]);
}
PHP
);
foreach (['tenancy', 'managed_customer', 'security_gateway', 'bitdefender_customers', 'bitdefender_customer_deployment',
    'bitdefender_provisioning', 'bitdefender_auto_provision', 'bitdefender_edr_choice'] as $lib) {
    choice_check(copy(__DIR__ . '/../lib/' . $lib . '.php', $fixture . '/' . $lib . '.php'), 'fixture ' . $lib);
}
require_once $fixture . '/managed_customer.php';
require_once $fixture . '/bitdefender_auto_provision.php';

$dsn = 'mysql:host=' . (getenv('MILEPOST_TEST_DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('MILEPOST_TEST_DB_PORT') ?: '3306') . ';charset=utf8mb4';
$user = getenv('MILEPOST_TEST_DB_USER') ?: 'root';
$pass = getenv('MILEPOST_TEST_DB_PASS') ?: null;
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone='+00:00'"];
$root = new PDO($dsn, $user, $pass, $options);
$dbName = 'milepost_edr_choice_' . bin2hex(random_bytes(6));
$root->exec("CREATE DATABASE $dbName CHARACTER SET utf8mb4");
try {
    $pdo = new PDO($dsn . ';dbname=' . $dbName, $user, $pass, $options);
    $pdo->exec('CREATE TABLE tenants (id INT UNSIGNED PRIMARY KEY, slug VARCHAR(64), status VARCHAR(16)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE clients (id INT UNSIGNED PRIMARY KEY, tenant_id INT UNSIGNED, name VARCHAR(255), suite_customer_id CHAR(36)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE users (id INT UNSIGNED PRIMARY KEY, tenant_id INT UNSIGNED, role VARCHAR(16), is_active TINYINT) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE audit_log (id INT PRIMARY KEY AUTO_INCREMENT, tenant_id INT, user_id INT, action VARCHAR(64), detail VARCHAR(512),
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    mp_test_execute_sql_file($pdo, mp_test_migration('2026-12-07_bitdefender_provision_requests.sql'));
    $migration = mp_test_migration('2026-12-08_bitdefender_client_protection.sql');
    mp_test_execute_sql_file($pdo, $migration);
    mp_test_execute_sql_file($pdo, $migration);
    $keys = $pdo->query("SELECT CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='bitdefender_client_protection' ORDER BY CONSTRAINT_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
    choice_check($keys === ['fk_bitdefender_client_protection_client_id' => 'CASCADE', 'fk_bitdefender_client_protection_tenant_id' => 'CASCADE',
        'fk_bitdefender_client_protection_updated_by' => 'SET NULL'], 'unique named foreign keys and delete rules after two applications');
    $pdo->exec("INSERT INTO tenants VALUES (1,'tenant-a','active'),(2,'tenant-b','active')");
    $pdo->exec("INSERT INTO users VALUES (7,1,'admin',1),(8,1,'tech',1),(9,1,'admin',0),(10,2,'admin',1)");
    $customer = '01234567-89ab-4def-8123-456789abcdef';
    $pdo->exec("INSERT INTO clients VALUES (1,1,'Harbor','$customer'),(2,2,'Foreign',NULL),(3,1,'Unbound',NULL)");
    $raw = ['enabled' => true, 'base_url' => 'https://gateway.example.test', 'tenant_slugs' => ['tenant-a'],
        'key_id' => 'reader', 'hmac_secret' => str_repeat('r', 32), 'customer_companies_enabled' => true, 'customer_tenant_slugs' => ['tenant-a'],
        'customer_provisioning_enabled' => true, 'customer_provisioning_key_id' => 'writer', 'customer_provisioning_hmac_secret' => str_repeat('w', 32),
        'deploy_enabled' => true, 'deploy_key_id' => 'deploy', 'deploy_hmac_secret' => str_repeat('d', 32), 'customer_auto_provision_enabled' => true];
    $CONFIG['security_gateway'] = $raw;
    tenant_bind(1);
    $old = 'Harbor - Windows';
    $off = 'Harbor - Windows - EDR off (2)';
    $on = 'Harbor - Windows - EDR on (3)';
    $binding = ['tenant' => 'tenant-a', 'customer_id' => $customer, 'company_ref' => 'cmp_' . str_repeat('a', 32), 'mapping_revision' => 1];
    $view = static fn(string $model): array => ['binding' => $binding, 'source_mode' => 'live',
        'subscription' => ['protection_model' => $model, 'expired' => false, 'observed_at' => gmdate('c')], 'changeable_to' => []];
    $save = static fn(string $mode, ?array $subscription, int $actor = 7, int $id = 1): array =>
        mp_bd_edr_choice_save($pdo, 'tenant-a', $raw, $id, $mode, $actor, $subscription);
    $settings = static fn() => mp_bd_edr_settings($pdo, 1);
    $queue = static fn() => $pdo->query("SELECT * FROM bitdefender_provision_requests WHERE tenant_id=1 AND client_id=1 AND kind='package'")->fetch();
    $audit = static fn(string $action) => $pdo->query("SELECT detail FROM audit_log WHERE tenant_id=1 AND user_id=7 AND action='$action' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $success = static fn(string $code): array => ['ok' => true, 'code' => $code];
    $plus = $view('mspSecurePlus');
    $essentials = $view('mspSecureEssentials');
    $unknown = ['binding' => $binding, 'subscription' => null];
    $op = static fn(string $name, string $ref, string $state): array => ['kind' => 'package', 'name' => $name, 'state' => $state,
        'customer_id' => $customer, 'operation_ref' => $ref, 'created_at' => gmdate('c'), 'updated_at' => gmdate('c')];
    $oldRef = 'op_' . str_repeat('a', 32);
    $ops = [$old => $op($old, $oldRef, 'succeeded')];
    $catalogue = [$old, 'Manual AV'];
    $posts = []; $planReads = 0; $model = null; $replyState = 'succeeded';
    $transport = static function ($url, $headers, $timeout, $limit, $method, $body)
        use ($customer, $binding, &$catalogue, &$ops, &$posts, &$planReads, &$model, &$replyState, $op, $view): array {
        $path = parse_url($url, PHP_URL_PATH);
        $base = '/v1/tenants/tenant-a/customers/' . $customer . '/';
        $ok = static fn(array $v) => ['status' => 200, 'body' => json_encode($v, JSON_THROW_ON_ERROR), 'error' => ''];
        $now = gmdate('c');
        if ($method === 'GET' && $path === '/v1/tenants/tenant-a/customer-companies') {
            return $ok(['connection' => ['display_name' => 'Partner', 'verified_at' => $now], 'source_mode' => 'live',
                'companies' => [['company_ref' => $binding['company_ref'], 'display_name' => 'Harbor', 'verified_at' => $now, 'available' => false]],
                'bindings' => [['company_ref' => $binding['company_ref'], 'customer_id' => $customer, 'mapping_revision' => 1, 'created_at' => $now]]]);
        }
        if ($method === 'GET' && $path === $base . 'provisions') return $ok(['operations' => array_values($ops)]);
        if ($method === 'GET' && $path === $base . 'subscription') {
            ++$planReads;
            return $model === null ? ['status' => 404, 'body' => '', 'error' => ''] : $ok($view($model));
        }
        if ($method === 'GET' && $path === $base . 'packages') {
            $items = [];
            foreach ($catalogue as $i => $name) $items[] = ['name' => $name, 'package_ref' => 'pkg_' . sprintf('%032x', $i + 1),
                'platform' => 'windows', 'warnings' => [], 'removes_competitors' => 'no', 'observed_at' => $now, 'facts_hash' => str_repeat('f', 64),
                'modules' => array_fill_keys(['antimalware','advanced_threat_control','advanced_anti_exploit','network_attack_defense',
                    'firewall','content_control','device_control','edr_sensor'], 'unknown')];
            return $ok(['binding' => $binding, 'source_mode' => 'live', 'observed_at' => $now, 'items' => $items]);
        }
        if ($method === 'POST' && $path === $base . 'packages') {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            $posts[] = $payload;
            $receipt = $op($payload['name'], 'op_' . sprintf('%032x', count($posts)), $replyState);
            if ($replyState === 'failed') $receipt['rejection_code'] = 'provider_rejected_parameters';
            $ops[$payload['name']] = $receipt;
            return $ok(['operation' => $receipt]);
        }
        throw new LogicException('Unexpected gateway route ' . $method . ' ' . $path);
    };
    $run = static fn() => mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $transport);
    choice_check($settings() === null && mp_bd_auto_insert($pdo, 1, 'package', 7, 'done', 'verified', $oldRef), 'legacy done client has no settings');
    $baseRow = $queue();
    foreach ([8,9,10] as $actor) choice_check(!$save('off', $plus, $actor)['ok'], 'refuse unauthorized actor ' . $actor);
    choice_check(!$save('off', null, 7, 2)['ok'], 'foreign client');
    choice_check($save('on', $essentials) === ['ok' => false, 'code' => 'edr_needs_plan'], 'confirmed Essentials blocks on');
    foreach (['queued','submitted'] as $state) {
        $pdo->exec("UPDATE bitdefender_provision_requests SET state='$state' WHERE client_id=1");
        $before = $queue();
        choice_check($save('off', $unknown) === ['ok' => false, 'code' => 'setup_in_progress'] && $queue() === $before,
            'in-flight operation is immutable in ' . $state);
    }
    choice_check($settings() === null && $audit('bitdefender_edr_choice') === [], 'refused saves write nothing');
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='done' WHERE client_id=1");
    $pdo->exec("CREATE TRIGGER reject_choice BEFORE INSERT ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture audit failure'");
    try { $save('off', $unknown); throw new RuntimeException('missing audit accepted'); } catch (PDOException $e) {
        choice_check((string)$e->getCode() === '45000', 'audit failure reached');
    }
    $pdo->exec('DROP TRIGGER reject_choice');
    choice_check($settings() === null && $queue()['operation_ref'] === $oldRef && $queue()['state'] === 'done', 'audit failure rolls back choice and queue reset');
    choice_check($save('off', $unknown) === $success('saved_new_package'), 'a bound client can change choice without a plan');
    $row = $queue(); $s = $settings();
    choice_check((int)$s['package_generation'] === 1 && $s['current_package_name'] === null && $s['retired_package_names'] === [$old]
        && $row['id'] === $baseRow['id'] && $row['state'] === 'queued' && (int)$row['attempts'] === 0 && $row['operation_ref'] === null
        && $row['reason_code'] === '' && (int)$row['requested_by'] === 7 && strtotime($row['next_attempt_at'] . ' UTC') <= time()
        && $audit('bitdefender_edr_choice') === ['client=1 edr=off previous=default generation=1 package=new'], 'one atomic reset and audit');
    // The apply uses its own joined client selection. A catalogue containing only old + manual must still require this generation.
    $applied = mp_bd_auto_apply($pdo, 'tenant-a', $raw, 7, $transport);
    choice_check(array_column($applied['plan'], 'action', 'id')[1] === 'create_package' && count($posts) === 1
        && $posts[0]['name'] === $off && $posts[0]['modules']['edrSensor'] === false && $planReads === 0, 'backfill and ordinary worker submit the new off subject once');
    choice_check($queue()['state'] === 'done' && !str_contains($queue()['reason_code'], 'edr_on') && $settings()['current_package_name'] === $off
        && in_array('client=1 kind=package state=submitted reason=edr_off_admin', $audit('bitdefender_auto_submit'), true)
        && mp_bd_auto_client_requests($pdo, 1)[0]['template_reason'] === 'edr_off_admin', 'current name, audit and visible off reason');
    choice_check((int)$pdo->query("SELECT IS_FREE_LOCK('milepost:bd-provision:1')")->fetchColumn() === 1, 'setting the current package releases the tenant worker lock');
    $before = $queue();
    choice_check($save('off', $plus) === $success('saved') && $queue() === $before, 'saving the same mode preserves the completed queue');
    $run();
    choice_check(count($posts) === 1, 'no create on unchanged choice');
    $catalogue[] = $off;
    choice_check($save('on', $plus) === $success('saved_new_package') && $settings()['retired_package_names'] === [$old, $off], 'two retired subjects, third unique generation');
    foreach (['budget_exceeded', 'admin_required', 'client_changed'] as $stop) {
        $interruptedRead = static function ($url, ...$args) use ($stop, $transport): array {
            if (str_ends_with($url, '/subscription')) return ['status' => 0, 'body' => '', 'error' => $stop];
            return $transport($url, ...$args);
        };
        mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $interruptedRead);
        $row = $queue();
        choice_check((int)$row['attempts'] === 0 && count($posts) === 1, 'a local worker stop during the plan read cannot reserve or submit: ' . $stop);
        if ($stop === 'budget_exceeded') {
            choice_check($row['state'] === 'queued', 'budget leaves the request due');
        } else {
            choice_check($row['state'] === 'needs_admin' && $row['reason_code'] === $stop
                && mp_bd_auto_retry($pdo, 'tenant-a', $raw, 1, 'package', 7, true, $transport), 'admin resumes after a local stop: ' . $stop);
        }
    }
    $model = 'mspSecureEssentials';
    $run();
    choice_check($queue()['state'] === 'needs_admin' && $queue()['reason_code'] === 'edr_needs_plan' && count($posts) === 1 && $planReads === 1,
        'worker rereads plan and blocks explicit on before POST');
    $model = null; $replyState = 'failed';
    choice_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 1, 'package', 7, true, $transport), 'retry after plan hold');
    $run(); $run();
    choice_check(count($posts) === 2 && $posts[1]['name'] === $on && $posts[1]['modules']['edrSensor'] && $planReads === 2
        && $queue()['state'] === 'needs_admin' && mp_bd_auto_unpack_request($queue())['reason_code'] === 'edr_not_licensed'
        && in_array('client=1 kind=package state=needs_admin reason=edr_not_licensed', $audit('bitdefender_auto_result'), true),
        'old gateway permits on, definite rejection holds immediately without a fallback');
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='submitted', operation_ref=NULL, reason_code='', next_attempt_at=UTC_TIMESTAMP() WHERE client_id=1");
    $run();
    choice_check(count($posts) === 2 && $queue()['state'] === 'needs_admin' && $queue()['reason_code'] === 'edr_not_licensed'
        && $queue()['operation_ref'] === $ops[$on]['operation_ref'], 'recover a definite explicit-on rejection from the ledger without a second POST');
    $replyState = 'succeeded'; $model = 'mspSecurePlus';
    choice_check(mp_bd_auto_retry($pdo, 'tenant-a', $raw, 1, 'package', 7, true, $transport), 'operator can retry after a license correction');
    $run();
    choice_check(count($posts) === 3 && $posts[2]['name'] === $on && $posts[2]['modules']['edrSensor'] && $settings()['current_package_name'] === $on,
        'authorized retry uses the same on subject');

    // Recreate the pre-POST durable intent at generation one, with only the original receipt left in the gateway.
    $pdo->exec('DELETE FROM bitdefender_client_protection WHERE client_id=1');
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='done', reason_code='verified', attempts=1, operation_ref='$oldRef' WHERE client_id=1");
    $catalogue = [$old]; $ops = [$old => $op($old, $oldRef, 'succeeded')];
    choice_check($save('off', $unknown) === $success('saved_new_package'), 'interrupted generation fixture');
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='submitted', attempts=1 WHERE client_id=1");
    $count = count($posts);
    $pdo->exec("CREATE TRIGGER reject_current BEFORE UPDATE ON bitdefender_client_protection FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture confirmation failure'");
    try { $run(); throw new RuntimeException('confirmed queue without its current name'); } catch (PDOException $e) {
        choice_check((string)$e->getCode() === '45000', 'confirmation failure reached');
    }
    $pdo->exec('DROP TRIGGER reject_current');
    choice_check($queue()['state'] === 'submitted' && $settings()['current_package_name'] === null && count($posts) === $count + 1
        && (int)$queue()['attempts'] === 1 && end($posts)['name'] === $off, 'retired receipt permits a single resumed POST; failed confirmation rolls back done');
    $pdo->exec('UPDATE bitdefender_provision_requests SET next_attempt_at=UTC_TIMESTAMP() WHERE client_id=1');
    $run();
    choice_check(count($posts) === $count + 1 && $queue()['state'] === 'done' && $settings()['current_package_name'] === $off, 'recover the confirmation atomically without a second POST');

    // Ambiguous history recovery has its own catalogue shortcut and must also demand the exact wanted name.
    unset($ops[$off]);
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='submitted', reason_code='checking_receipt', operation_ref=NULL, next_attempt_at=UTC_TIMESTAMP() WHERE client_id=1");
    $run();
    choice_check($queue()['state'] === 'needs_admin' && $queue()['reason_code'] === 'receipt_unavailable' && count($posts) === $count + 1,
        'ambiguous receipt plus only old package cannot complete the newer generation');
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='submitted', reason_code='checking_receipt', next_attempt_at=UTC_TIMESTAMP() WHERE client_id=1");
    $catalogue[] = $off; $run();
    choice_check($queue()['state'] === 'done' && $queue()['reason_code'] === 'package_available', 'ambiguous receipt plus exact current package can close');
    // Both held-row entry points must join settings, match the wanted receipt and confirm the exact current catalogue.
    foreach (['retry', 'worker'] as $entry) {
        $ref = 'op_' . str_repeat('c', 32); $ops[$off] = $op($off, $ref, 'unknown'); $catalogue = [$old];
        $pdo->exec("UPDATE bitdefender_provision_requests SET state='needs_admin', reason_code='outcome_unknown', operation_ref='$ref' WHERE client_id=1");
        $pdo->exec('UPDATE bitdefender_client_protection SET current_package_name=NULL WHERE client_id=1');
        $held = static fn() => $entry === 'retry' ? mp_bd_auto_retry($pdo, 'tenant-a', $raw, 1, 'package', 7, true, $transport) : $run();
        $held();
        choice_check($queue()['state'] === 'needs_admin' && $settings()['current_package_name'] === null, $entry . ' cannot close on the retired package');
        $catalogue[] = $off; $held();
        choice_check($queue()['state'] === 'done' && $settings()['current_package_name'] === $off && count($posts) === $count + 1,
            $entry . ' closes the verified held package without posting');
    }
    // Outgoing unconfirmed subjects are never reused and the earlier good package remains in the retirement history.
    $save('on', $plus);
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='needs_admin', reason_code='outcome_unknown', attempts=1 WHERE client_id=1");
    $save('off', $unknown);
    choice_check((int)$settings()['package_generation'] === 3 && $settings()['retired_package_names'] === [$old, $off, $on]
        && $queue()['operation_ref'] === null, 'retire the attempted unknown generation as well');
    $catalogue[] = 'Harbor - Windows - EDR off (4)';
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='needs_admin', reason_code='admin_required', next_attempt_at=NULL WHERE client_id=1");
    $applied = mp_bd_auto_apply($pdo, 'tenant-a', $raw, 7, $transport);
    choice_check(array_column($applied['plan'], 'action', 'id')[1] === 'none' && $queue()['state'] === 'done'
        && $settings()['current_package_name'] === end($catalogue) && count($posts) === $count + 1,
        'backfill confirms an available current generation when closing an unsubmitted hold');
    choice_check($save('off', null, 7, 3) === $success('saved') && (int)mp_bd_edr_settings($pdo, 3)['package_generation'] === 0,
        'store the first choice before a company exists without queuing a package');
    $pdo->exec('DELETE FROM clients WHERE id=3');
    choice_check((int)$pdo->query('SELECT COUNT(*) FROM bitdefender_client_protection WHERE client_id=3')->fetchColumn() === 0, 'client delete cascades');
    $pdo->exec('DELETE FROM bitdefender_client_protection WHERE client_id=1');
    $pdo->exec('DELETE FROM bitdefender_provision_requests WHERE client_id=1');
    $catalogue = []; $ops = []; $model = 'mspSecureEssentials'; $replyState = 'succeeded';
    $beforePosts = count($posts); $beforeReads = $planReads;
    mp_bd_auto_insert($pdo, 1, 'package', 7, 'queued', '');
    $run();
    choice_check(count($posts) === $beforePosts + 1 && $planReads === $beforeReads + 1 && end($posts)['name'] === $old && !end($posts)['modules']['edrSensor']
        && mp_bd_auto_client_requests($pdo, 1)[0]['template_reason'] === 'edr_off_essentials', 'live plan also controls a legacy default for an existing company');
    $before = $queue();
    choice_check($save('off', $essentials) === $success('saved') && $queue() === $before && $settings()['current_package_name'] === $old,
        'adopting the legacy Essentials template creates no new package');
    $pdo->exec('DELETE FROM bitdefender_client_protection WHERE client_id=1');
    $pdo->exec("UPDATE bitdefender_provision_requests SET reason_code='verified|fallback_created' WHERE client_id=1");
    $before = $queue();
    choice_check($save('off', $unknown) === $success('saved') && $queue() === $before && $settings()['package_generation'] === 0,
        'adopting the confirmed fallback does not queue another POST');
    $pdo->exec('DELETE FROM bitdefender_client_protection WHERE client_id=1');
    $pdo->exec("UPDATE bitdefender_provision_requests SET reason_code='package_available', attempts=0, operation_ref=NULL WHERE client_id=1");
    choice_check($save('off', $unknown) === $success('saved_new_package') && $settings()['retired_package_names'] === [],
        'a legacy catalogue-only completion cannot retire an administrator-created package, even if it has the automatic name');
    $catalogue = [$old]; $ops = []; $replyState = 'created';
    $beforeReads = $planReads; $beforePosts = count($posts);
    $run();
    choice_check($queue()['state'] === 'submitted' && $queue()['reason_code'] === 'checking_receipt'
        && count($posts) === $beforePosts + 1 && !end($posts)['modules']['edrSensor'] && $planReads === $beforeReads,
        'an explicitly off request awaiting confirmation has no EDR-on marker');
    $ops = []; $catalogue = [$old];
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='queued', reason_code='', operation_ref=NULL, attempts=0, next_attempt_at=UTC_TIMESTAMP() WHERE client_id=1");
    $conflictingNames = [];
    $conflictTransport = static function ($url, $headers, $timeout, $limit, $method, $body) use ($transport, &$conflictingNames): array {
        if ($method === 'POST' && str_ends_with(parse_url($url, PHP_URL_PATH), '/packages')) {
            $conflictingNames[] = json_decode($body, true, 32, JSON_THROW_ON_ERROR)['name'];
            return ['status' => 409, 'error' => '', 'body' => ''];
        }
        return $transport($url, $headers, $timeout, $limit, $method, $body);
    };
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $conflictTransport);
    choice_check($conflictingNames === [$off] && $queue()['state'] === 'needs_admin' && $queue()['reason_code'] === 'gateway_refused',
        'a create conflict followed by a catalogue containing only the old name cannot be attributed to the new package');
    $pdo->exec("UPDATE bitdefender_provision_requests SET state='submitted', reason_code='catalogue_unavailable', next_attempt_at=UTC_TIMESTAMP() WHERE client_id=1");
    $catalogue[] = strtolower($off);
    mp_bd_auto_run_tenant($pdo, 'tenant-a', $raw, 40, $conflictTransport);
    choice_check($conflictingNames === [$off] && $queue()['state'] === 'needs_admin' && $queue()['reason_code'] === 'package_name_exists',
        'a deferred conflict check finds the case-folded current name without resubmitting it');

    // Each first choice starts with a bound client and no settings or package row.
    $pdo->exec('DELETE FROM bitdefender_client_protection WHERE tenant_id=1 AND client_id=1');
    $pdo->exec("DELETE FROM bitdefender_provision_requests WHERE tenant_id=1 AND client_id=1 AND kind='package'");
    choice_check($save('on', $plus) === $success('saved'), 'choosing the default on a bound client saves without a replacement');
    $s = $settings();
    choice_check($s['edr_mode'] === 'on' && $s['package_generation'] === 0 && $s['retired_package_names'] === [] && $queue() === false
        && array_slice($audit('bitdefender_edr_choice'), -1) === ['client=1 edr=on previous=default generation=0 package=unchanged'],
        'the first on choice leaves generation zero and the package queue empty');
    $pdo->exec('DELETE FROM bitdefender_client_protection WHERE tenant_id=1 AND client_id=1');
    choice_check($save('off', $plus) === $success('saved_new_package'), 'a first off choice changes the default even without a previous package row');
    $s = $settings();
    choice_check($s['edr_mode'] === 'off' && $s['package_generation'] === 1 && $s['retired_package_names'] === [] && $queue()['state'] === 'queued'
        && array_slice($audit('bitdefender_edr_choice'), -1) === ['client=1 edr=off previous=default generation=1 package=new'],
        'the first off choice queues the next generation without retiring a package');
    tenant_unbind();
} finally {
    $root->exec("DROP DATABASE $dbName");
}
echo "BITDEFENDER CLIENT PROTECTION MYSQL TESTS PASSED\n";
