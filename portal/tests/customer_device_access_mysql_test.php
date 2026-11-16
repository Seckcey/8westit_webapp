<?php
/** Actual service/list/native authority with disposable MySQL and synthetic identities. */
declare(strict_types=1);
$host = getenv('MILEPOST_TEST_DB_HOST'); $base = getenv('MILEPOST_TEST_DB_NAME');
if (!$host || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D', (string)$base)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
$schema = $base . '_employee_' . bin2hex(random_bytes(4));
$root = sys_get_temp_dir() . '/mp-employee-' . bin2hex(random_bytes(6));
mkdir($root . '/lib', 0700, true); mkdir($root . '/config', 0700, true);
foreach (glob(__DIR__ . '/../lib/*.php') as $file) copy($file, $root . '/lib/' . basename($file));
$config = ['db' => ['host' => $host, 'port' => (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306),
    'name' => $schema, 'user' => getenv('MILEPOST_TEST_DB_USER') ?: 'root', 'pass' => getenv('MILEPOST_TEST_DB_PASS') ?: '', 'charset' => 'utf8mb4'],
    'tenancy' => ['mode' => 'pool'], 'app_secret' => str_repeat('d', 64),
    'customer_portal' => ['enabled' => true, 'secret' => str_repeat('e', 64), 'provider_slugs' => ['8west', 'other']],
    'suite_sso' => ['issuer' => 'https://identity.invalid', 'authorization_feed_secret' => str_repeat('f', 64),
        'revocation_url' => 'https://identity.invalid/suite-revocations.php', 'revocation_cache_path' => $root . '/feed.json', 'session_version_mode' => 'strict']];
file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
$p = new PDO('mysql:host=' . $host . ';port=' . $config['db']['port'], $config['db']['user'], $config['db']['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$p->exec('CREATE DATABASE `' . $schema . '`'); $p->exec('USE `' . $schema . '`');
register_shutdown_function(static function () use ($p, $schema, $root): void {
    if ($p->inTransaction()) $p->rollBack();
    $p->exec('DROP DATABASE `' . $schema . '`');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
});
foreach ([
    'CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,slug VARCHAR(40),status VARCHAR(20))',
    'CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,name VARCHAR(128),notes TEXT,suite_customer_id CHAR(36))',
    'CREATE TABLE managed_customer_identity_bindings(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))',
    'CREATE TABLE agents(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,client_id INT UNSIGNED,hostname VARCHAR(128),display_name VARCHAR(128),os_name VARCHAR(128),is_archived INT DEFAULT 0,isolated INT DEFAULT 0,enrolled_at DATETIME,last_seen_at DATETIME,heartbeat_secs INT DEFAULT 60)',
    'CREATE TABLE inventory(agent_id INT PRIMARY KEY,updated_at DATETIME,data_json JSON)',
    'CREATE TABLE audit_log(id INT PRIMARY KEY AUTO_INCREMENT,tenant_id INT,user_id INT,agent_id INT,action VARCHAR(64),detail TEXT,ip VARCHAR(45),created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
] as $sql) $p->exec($sql . ' ENGINE=InnoDB');
$p->exec(file_get_contents(__DIR__ . '/../db/migrations/2026-10-03_customer_device_operations.sql'));
$migration = file_get_contents(__DIR__ . '/../db/migrations/2026-10-09_customer_device_access.sql');
$p->exec($migration); $p->exec($migration);
$uuid = static fn(int $id): string => sprintf('00000000-0000-4000-8000-%012d', $id);
$p->exec("INSERT INTO tenants VALUES(1,'8west','active'),(2,'other','active')");
foreach ([[10, 1, 'alpha'], [11, 1, 'beta'], [20, 2, 'gamma']] as [$id, $tenant, $slug]) {
    $p->prepare('INSERT INTO clients VALUES(?,?,?,?,?)')->execute([$id, $tenant, $slug, '', $uuid($id)]);
    $p->prepare('INSERT INTO managed_customer_identity_bindings VALUES(?,?,?)')->execute([$tenant, $uuid($id), $slug]);
}
foreach ([[1, 1, 10], [2, 1, 10], [3, 1, 11], [4, 2, 20]] as [$id, $tenant, $client]) {
    $p->prepare("INSERT INTO agents(id,tenant_id,client_id,hostname,display_name,os_name,enrolled_at,last_seen_at) VALUES(?,?,?,'Test computer','Test computer','Windows 11',UTC_TIMESTAMP(),UTC_TIMESTAMP())")->execute([$id, $tenant, $client]);
}
require $root . '/lib/tenancy.php';
require $root . '/lib/customer_device_operations.php';
require $root . '/lib/desktop_sessions.php';
$checks = 0;
function da_check(bool $condition, string $why): void { global $checks; if (!$condition) throw new RuntimeException($why); $checks++; }
function da_refused(callable $run, string $why): void {
    try { $run(); } catch (CustomerPortalRefused|DesktopRefused) { da_check(true, $why); return; }
    throw new RuntimeException($why);
}
function da_feed(array $subjects): void {
    global $root;
    $body = json_encode(['generated_at' => gmdate('Y-m-d\TH:i:s\Z'), 'count' => 0, 'revoked' => [],
        'authorization_count' => count($subjects), 'authorizations' => array_map(static fn(string $s): array => ['sub' => $s, 'session_version' => '1.1'], $subjects)], JSON_THROW_ON_ERROR);
    if (!suite_revocation_write_cache($root . '/feed.json', time(), $body, hash_hmac('sha256', $body, str_repeat('f', 64)))) throw new RuntimeException('Feed fixture');
}
da_feed(['t10u1', 't10u2', 't10u3', 't11u1', 't20u1']);
$owner = ['provider_slug' => '8west', 'customer_id' => $uuid(10), 'identity_tenant_slug' => 'alpha', 'subject' => 't10u1', 'session_version' => '1.1', 'role' => 'client_owner'];
// Every account of a company sees every computer of that company (Frank, 2026-11-15). Invites still
// work as an API, but they gate nothing; only owners and admins issue them, and viewers never act.
$employee = array_replace($owner, ['subject' => 't10u2', 'role' => 'client_viewer']);
$peer = array_replace($owner, ['subject' => 't10u3', 'role' => 'client_viewer']);
$viewer = $peer;
$staff = array_replace($owner, ['subject' => 't10u3', 'role' => 'client_staff']);
$otherClient = array_replace($employee, ['subject' => 't11u1', 'customer_id' => $uuid(11), 'identity_tenant_slug' => 'beta']);
$otherProvider = array_replace($employee, ['subject' => 't20u1', 'provider_slug' => 'other', 'customer_id' => $uuid(20), 'identity_tenant_slug' => 'gamma']);
$cfg = $config['customer_portal']; $now = time(); tenant_bind(1);
$bound = static fn(array $scope): array => mp_cp_binding($p, $cfg, $scope);
$ref = static fn(int $agent): string => $agent . ':' . hash_hmac('sha256', 'device:1:' . $uuid(10) . ':' . $agent, $cfg['secret']);
$dispatch = static function (array $scope, string $action, array $input, ?int $when = null) use ($p, $cfg, $now): array {
    $request = mp_cp_request(json_encode(['action' => $action, 'scope' => $scope, 'input' => $input], JSON_THROW_ON_ERROR));
    return mp_da_dispatch($p, $cfg, $request['scope'], $request['action'], $request['input'], $when ?? $now);
};
$list = static fn(array $scope): array => tenant_scope($bound($scope)['tenant_id'], static fn(): array => mp_cp_devices($p, $bound($scope), $cfg['secret'], 0, $now));
da_check(count($list($owner)['items']) === 2, 'Owner lost own-business computers');
da_check(count($list($staff)['items']) === 2, 'Staff without an invite did not see every own-business computer');
da_check((int)mp_co_agent($p, $bound($staff), $ref(2), $cfg['secret'], false)['id'] === 2, 'Staff without an invite could not use an own-business computer');
da_refused(fn() => mp_co_agent($p, $bound($staff), $ref(3), $cfg['secret'], false), 'Staff reached another business computer');
da_refused(fn() => $dispatch($staff, 'device_access_create', ['device_reference' => $ref(1), 'request_key' => bin2hex(random_bytes(16))]), 'Staff could issue device invites');
da_check(count($list($employee)['items']) === 2, 'A viewer without an invite did not see every own-business computer');
da_check((int)mp_co_agent($p, $bound($employee), $ref(1), $cfg['secret'], false)['id'] === 1, 'A viewer without an invite could not open an own-business computer');
da_refused(fn() => mp_co_agent($p, $bound($employee), $ref(3), $cfg['secret'], false), 'Viewer reached another business computer');
da_refused(fn() => mp_co_agent($p, $bound($otherClient), $ref(1), $cfg['secret'], false), 'Another company reached this business computer');
$input = ['device_reference' => $ref(1), 'request_key' => bin2hex(random_bytes(16))];
da_refused(fn() => $dispatch($employee, 'device_access_create', $input), 'Employee granted own access');
da_refused(fn() => $dispatch($owner, 'device_access_create', array_replace($input, ['device_reference' => $ref(3)])), 'Cross-client device grant');
$link = $dispatch($owner, 'device_access_create', $input);
da_check(is_string($link['token']) && strlen($link['token']) === 64, 'Link token missing');
$replay = $dispatch($owner, 'device_access_create', $input);
da_check($replay['reference'] === $link['reference'] && $replay['token'] === null, 'Link replay rotated credential');
da_refused(fn() => $dispatch($owner, 'device_access_create', array_replace($input, ['device_reference' => $ref(2)])), 'Request replay changed device');
$redeem = ['token' => $link['token'], 'display_name' => 'Employee'];
foreach ([$otherClient, $otherProvider] as $foreign) da_refused(fn() => $dispatch($foreign, 'device_access_redeem', $redeem), 'Foreign client/provider redeemed link');
da_refused(fn() => $dispatch($employee, 'device_access_redeem', $redeem + ['subject' => $owner['subject']]), 'Body-selected actor accepted');
$grant = $dispatch($employee, 'device_access_redeem', $redeem);
da_check($grant['state'] === 'active' && $grant['employee'] === 'Employee', 'Employee did not receive grant');
da_check(count($list($employee)['items']) === 2, 'An accepted invite narrowed the computer list');
da_check(count($list($peer)['items']) === 2, 'A coworker without the invite lost own-business computers');
da_check($dispatch($employee, 'device_access_redeem', $redeem)['reference'] === $grant['reference'], 'Same-principal retry failed');
da_refused(fn() => $dispatch($peer, 'device_access_redeem', $redeem), 'One-use link transferred to peer');
da_check((int)mp_co_agent($p, $bound($employee), $ref(1), $cfg['secret'], false)['id'] === 1, 'Assigned direct device refused');
da_check((int)mp_co_agent($p, $bound($employee), $ref(2), $cfg['secret'], false)['id'] === 2, 'A sibling own-business computer was hidden');
$session = ['tenant_id' => 1, 'client_id' => 10, 'agent_id' => 1, 'actor_scope_json' => json_encode($employee), 'expires_at' => gmdate('Y-m-d H:i:s', $now + 600)];
$authority = static fn(array $s): array => tenant_scope(1, static fn(): array => desktop_transaction($p, static fn(): array => desktop_authority($p, $s, false, null)));
da_check((int)$authority($session)['id'] === 1, 'Assigned employee cannot use native authority');
// Westy Companion no longer needs a per-device invite (Frank, 2026-11-15): any staff member may use
// it on any computer of their own company, and a viewer may sign in and chat but never act.
da_check((int)$authority(array_replace($session, ['actor_scope_json' => json_encode($staff)]))['id'] === 1, 'Staff without an invite cannot use Companion on an own-company computer');
da_check((int)$authority(array_replace($session, ['actor_scope_json' => json_encode($viewer)]))['id'] === 1, 'Viewer cannot keep a chat-only Companion connection');
$acting = static fn(array $s): array => tenant_scope(1, static fn(): array => desktop_transaction($p, static fn(): array => desktop_authority($p, $s, true, true)));
da_refused(fn() => $acting(array_replace($session, ['actor_scope_json' => json_encode($viewer)])), 'Viewer gained native write authority');
$rows = $dispatch($owner, 'device_access_list', ['device_reference' => $ref(1), 'after' => 0]);
da_check(count($rows['items']) === 1 && !isset($rows['items'][0]['token']), 'Owner list leaked token');
$secondLink = $dispatch($owner, 'device_access_create', ['device_reference' => $ref(1), 'request_key' => bin2hex(random_bytes(16))]);
$secondGrant = $dispatch($employee, 'device_access_redeem', ['token' => $secondLink['token'], 'display_name' => 'Employee']);
da_check($secondGrant['state'] === 'active', 'Separately issued link could not be accepted');
$dispatch($owner, 'device_access_revoke', ['reference' => $grant['reference']]);
da_check(count($list($employee)['items']) === 2, 'A revoked invite hid an own-business computer');
$revokedRows = $dispatch($owner, 'device_access_list', ['device_reference' => $ref(1), 'after' => 0]);
da_check(array_column($revokedRows['items'], 'state') === ['revoked', 'revoked'], 'Another accepted link silently retained employee access');
da_refused(fn() => $dispatch($employee, 'device_access_redeem', ['token' => $secondLink['token'], 'display_name' => 'Employee']), 'Second accepted link restored revoked access');
da_check((int)$authority($session)['id'] === 1, 'Revoking a device invite cut off Companion, which no longer depends on invites');
da_check((int)mp_co_agent($p, $bound($employee), $ref(1), $cfg['secret'], false)['id'] === 1, 'A revoked invite blocked an own-business computer');
da_refused(fn() => $dispatch($employee, 'device_access_redeem', $redeem), 'Redeem replay restored revoked grant');
foreach (['expired', 'creator_revoked', 'moved'] as $case) {
    $link = $dispatch($owner, 'device_access_create', ['device_reference' => $ref(1), 'request_key' => bin2hex(random_bytes(16))]);
    if ($case === 'expired') $p->prepare('UPDATE customer_device_access SET created_at=?,expires_at=? WHERE reference=?')
        ->execute([gmdate('Y-m-d H:i:s', $now - MP_DA_LINK_TTL), gmdate('Y-m-d H:i:s', $now), $link['reference']]);
    if ($case === 'creator_revoked') da_feed(['t10u2']);
    if ($case === 'moved') $p->exec('UPDATE agents SET client_id=11 WHERE id=1');
    da_refused(fn() => $dispatch($employee, 'device_access_redeem', ['token' => $link['token'], 'display_name' => 'Employee']), $case . ' link accepted');
    $p->exec('UPDATE agents SET client_id=10 WHERE id=1'); da_feed(['t10u1', 't10u2', 't10u3', 't11u1', 't20u1']);
}
da_check(MP_CP_WRITE_ROLES === ['client_owner', 'client_admin'], 'Enrollment/purchase role boundary changed');
$audit = implode('', $p->query('SELECT detail FROM audit_log')->fetchAll(PDO::FETCH_COLUMN));
da_check(!str_contains($audit, $link['token']), 'Audit leaked access credential');
echo "PASS $checks employee device assignment and native authority assertions\n";

// Apply the migration as plain SQL on its exact predecessor schema, under either database default collation.
require_once __DIR__.'/sql_file.php';
(static function()use($config,$base):void{
    $db=$config['db'];
    $connect=static fn(string $schema):PDO=>new PDO(
        'mysql:host='.$db['host'].';port='.$db['port'].';dbname='.$schema.';charset=utf8mb4',$db['user'],$db['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $subjectAccess=mp_test_sql_statements((string)file_get_contents(mp_test_migration('2026-10-06_customer_subject_access.sql')));
    foreach(['utf8mb4_0900_ai_ci','utf8mb4_unicode_ci'] as $collation){
        $schema=$base.'_cda_'.bin2hex(random_bytes(4));$admin=$connect($db['name']);
        $admin->exec('CREATE DATABASE `'.$schema.'` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
        try{
            $m=$connect($schema);
            foreach(['tenants','clients','agents'] as $table){$m->exec('CREATE TABLE '.$table.'(id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');$m->exec('INSERT INTO '.$table.' VALUES(1)');}
            mp_test_execute_sql_file($m,mp_test_migration('2026-10-03_customer_device_operations.sql'));
            mp_test_execute_sql_file($m,mp_test_migration('2026-10-04_customer_workspace_recipes.sql'));
            foreach($subjectAccess as $sql)if(str_starts_with($sql,'ALTER TABLE customer_device_operations ')
                ||str_starts_with($sql,'CREATE TRIGGER cdo_customer_access_immutable '))$m->exec($sql);
            $m->exec('ALTER DATABASE `'.$schema.'` DEFAULT CHARACTER SET utf8mb4 COLLATE '.$collation);
            $m->exec("INSERT INTO customer_device_operations(tenant_id,client_id,agent_id,customer_id,identity_tenant_slug,issuer_subject,issuer_session_version,issuer_role,reference,request_hash,recipe,script_sha256,approval_fingerprint,state,created_at,expires_at) VALUES(1,1,1,'00000000-0000-4000-8000-000000000001','alpha','t1u1','1.1','client_owner',REPEAT('1',32),REPEAT('2',64),'health',REPEAT('3',64),REPEAT('4',64),'completed','2026-10-10 00:00:00','2026-10-10 00:05:00')");
            $history=$m->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll();
            mp_test_execute_sql_file($m,mp_test_migration('2026-10-09_customer_device_access.sql'));
            $assignmentCollation=(string)$m->query("SELECT table_collation FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='customer_device_access'")->fetchColumn();
            da_check($assignmentCollation==='utf8mb4_0900_ai_ci','Assignment table followed the database default collation: '.$assignmentCollation);
            da_check((int)$m->query('SELECT COUNT(*) FROM customer_device_access')->fetchColumn()===0,'Migration created assignments');
            da_check($m->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll()===$history,'Migration changed legacy operation history');
            // MySQL shows quotes inside CHECK_CLAUSE as \'; drop the backslashes along with spacing and backticks.
            $role=preg_replace('/[\s`\\\\]+/','',strtolower((string)$m->query("SELECT check_clause FROM information_schema.check_constraints WHERE constraint_schema=DATABASE() AND constraint_name='ck_cdo_role'")->fetchColumn()));
            da_check(str_contains($role,"'client_staff'")&&str_contains($role,"'client_owner'")&&str_contains($role,"'client_admin'"),'Assigned employees cannot request diagnostics: '.$role);
            $m->exec("INSERT INTO customer_device_access(tenant_id,client_id,customer_id,agent_id,identity_tenant_slug,reference,request_hash,token_hash,creator_scope_json,recipient_subject,recipient_identity_tenant_slug,recipient_name,created_at,expires_at,accepted_at) VALUES(1,1,'00000000-0000-4000-8000-000000000001',1,'alpha',REPEAT('d',32),REPEAT('e',64),REPEAT('f',64),'{}','t1u2','alpha','Employee','2026-10-10 00:00:00','2026-10-12 00:00:00','2026-10-10 00:01:00')");
            da_check((int)$m->query('SELECT COUNT(*) FROM customer_device_access WHERE accepted_at IS NOT NULL')->fetchColumn()===1,'Accepted assignment was not stored');
        }finally{
            $admin->exec('DROP DATABASE `'.$schema.'`');
        }
    }
})();
echo "PASS $checks total employee access and migration assertions\n";
