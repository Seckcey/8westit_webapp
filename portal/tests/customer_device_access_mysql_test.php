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
$employee = array_replace($owner, ['subject' => 't10u2', 'role' => 'client_staff']);
$peer = array_replace($owner, ['subject' => 't10u3', 'role' => 'client_staff']);
$viewer = array_replace($peer, ['role' => 'client_viewer']);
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
da_check($list($employee)['items'] === [], 'Unassigned employee saw computers');
da_refused(fn() => mp_co_agent($p, $bound($employee), $ref(1), $cfg['secret'], false), 'Direct device reference bypass');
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
da_check(count($list($employee)['items']) === 1 && $list($employee)['items'][0]['reference'] === $ref(1), 'List leaked unassigned computer');
da_check($list($peer)['items'] === [], 'Peer inherited assignment');
da_check($dispatch($employee, 'device_access_redeem', $redeem)['reference'] === $grant['reference'], 'Same-principal retry failed');
da_refused(fn() => $dispatch($peer, 'device_access_redeem', $redeem), 'One-use link transferred to peer');
da_check((int)mp_co_agent($p, $bound($employee), $ref(1), $cfg['secret'], false)['id'] === 1, 'Assigned direct device refused');
da_refused(fn() => mp_co_agent($p, $bound($employee), $ref(2), $cfg['secret'], false), 'Sibling device direct access');
$session = ['tenant_id' => 1, 'client_id' => 10, 'agent_id' => 1, 'actor_scope_json' => json_encode($employee), 'expires_at' => gmdate('Y-m-d H:i:s', $now + 600)];
$authority = static fn(array $s): array => tenant_scope(1, static fn(): array => desktop_transaction($p, static fn(): array => desktop_authority($p, $s, false, null)));
da_check((int)$authority($session)['id'] === 1, 'Assigned employee cannot use native authority');
da_refused(fn() => $authority(array_replace($session, ['actor_scope_json' => json_encode($peer)])), 'Peer used employee native session');
da_refused(fn() => $authority(array_replace($session, ['actor_scope_json' => json_encode($viewer)])), 'Viewer gained native write authority');
$rows = $dispatch($owner, 'device_access_list', ['device_reference' => $ref(1), 'after' => 0]);
da_check(count($rows['items']) === 1 && !isset($rows['items'][0]['token']), 'Owner list leaked token');
$secondLink = $dispatch($owner, 'device_access_create', ['device_reference' => $ref(1), 'request_key' => bin2hex(random_bytes(16))]);
$secondGrant = $dispatch($employee, 'device_access_redeem', ['token' => $secondLink['token'], 'display_name' => 'Employee']);
da_check($secondGrant['state'] === 'active', 'Separately issued link could not be accepted');
$dispatch($owner, 'device_access_revoke', ['reference' => $grant['reference']]);
da_check($list($employee)['items'] === [], 'Revocation did not remove computer');
$revokedRows = $dispatch($owner, 'device_access_list', ['device_reference' => $ref(1), 'after' => 0]);
da_check(array_column($revokedRows['items'], 'state') === ['revoked', 'revoked'], 'Another accepted link silently retained employee access');
da_refused(fn() => $dispatch($employee, 'device_access_redeem', ['token' => $secondLink['token'], 'display_name' => 'Employee']), 'Second accepted link restored revoked access');
da_refused(fn() => $authority($session), 'Revoked assignment retained native authority');
da_refused(fn() => mp_co_agent($p, $bound($employee), $ref(1), $cfg['secret'], false), 'Revoked direct access allowed');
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

// Exercise the protected successor with its exact existing operation schema in separate synthetic databases.
require_once __DIR__.'/../../tools/deploy/customer_device_access_migration_contract.php';
(static function()use($config,$base,$root):void{
    $db=$config['db'];
    $connect=static fn(string $schema,string $user='root',string $pass=''):PDO=>new PDO(
        'mysql:host='.$db['host'].';port='.$db['port'].';dbname='.$schema.';charset=utf8mb4',
        $user==='root'?$db['user']:$user,$user==='root'?$db['pass']:$pass,
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $refused=static function(callable $run):bool{try{$run();return false;}catch(Throwable){return true;}};
    foreach(['utf8mb4_0900_ai_ci','utf8mb4_unicode_ci'] as $collation){
        $schema=$base.'_cda_'.bin2hex(random_bytes(4));$admin=$connect($db['name']);
        $admin->exec('CREATE DATABASE `'.$schema.'` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
        $runtimeUser='cda_test_'.bin2hex(random_bytes(6));$runtimeCreated=false;
        try{
            $m=$connect($schema);
            foreach(['tenants','clients','agents'] as $table){$m->exec('CREATE TABLE '.$table.'(id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');$m->exec('INSERT INTO '.$table.' VALUES(1)');}
            $m->exec(file_get_contents(__DIR__.'/../db/migrations/2026-10-03_customer_device_operations.sql'));
            da_check($refused(fn()=>cda_plan($m)),'Protected employee plan admitted pre-workspace/pre-membership operations');
            $m->exec(file_get_contents(__DIR__.'/../db/migrations/2026-10-04_customer_workspace_recipes.sql'));
            [$subjectStatements]=csa_payload();
            foreach($subjectStatements as $sql)if(str_starts_with($sql,'ALTER TABLE customer_device_operations ')
                ||str_starts_with($sql,'CREATE TRIGGER cdo_customer_access_immutable '))$m->exec($sql);
            $m->exec('ALTER DATABASE `'.$schema.'` DEFAULT CHARACTER SET utf8mb4 COLLATE '.$collation);
            $m->exec("INSERT INTO customer_device_operations(tenant_id,client_id,agent_id,customer_id,identity_tenant_slug,issuer_subject,issuer_session_version,issuer_role,reference,request_hash,recipe,script_sha256,approval_fingerprint,state,created_at,expires_at) VALUES(1,1,1,'00000000-0000-4000-8000-000000000001','alpha','t1u1','1.1','client_owner',REPEAT('1',32),REPEAT('2',64),'health',REPEAT('3',64),REPEAT('4',64),'completed','2026-10-10 00:00:00','2026-10-10 00:05:00')");
            $history=$m->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll();
            $plan=cda_plan($m);
            da_check(!$plan['complete']&&$plan['completed_statements']===0&&$plan['target']['schema']===$schema,'Pristine plan target/state mismatch');
            da_check($refused(fn()=>cda_apply($m,str_repeat('0',64),static function(){})),'Wrong plan authorized DDL');
            $peer=$connect($schema);$q=$peer->prepare('SELECT GET_LOCK(?,0)');$q->execute([CDA_LOCK]);
            try{da_check($refused(fn()=>cda_apply($m,$plan['sha256'],static function(){})),'Competing migration lock was bypassed');}
            finally{$q=$peer->prepare('SELECT RELEASE_LOCK(?)');$q->execute([CDA_LOCK]);}
            $events=[];
            da_check($refused(fn()=>cda_apply($m,$plan['sha256'],static function(array $event)use(&$events):void{
                $events[]=$event;if(($event['completed_statements']??0)===1)throw new RuntimeException('Synthetic receipt interruption after CREATE');
            })),'Synthetic partial migration did not stop');
            $partial=cda_plan($m);
            da_check($partial['completed_statements']===1&&!$partial['complete']&&$partial['assignment_collation']==='utf8mb4_0900_ai_ci','Exact charset-selected collation prefix was not recognized: '.json_encode($partial));
            da_check($refused(fn()=>cda_apply($m,$plan['sha256'],static function(){})),'Stale pristine plan authorized resume');
            $m->exec('ALTER TABLE customer_device_access ADD unexpected INT NULL');
            da_check($refused(fn()=>cda_plan($m)),'Unexpected assignment schema accepted');
            $m->exec('ALTER TABLE customer_device_access DROP COLUMN unexpected');
            $m->exec("INSERT INTO customer_device_access(tenant_id,client_id,customer_id,agent_id,identity_tenant_slug,reference,request_hash,token_hash,creator_scope_json,created_at,expires_at) VALUES(1,1,'00000000-0000-4000-8000-000000000001',1,'alpha',REPEAT('a',32),REPEAT('b',64),REPEAT('c',64),'{}','2026-10-10 00:00:00','2026-10-12 00:00:00')");
            da_check($refused(fn()=>cda_plan($m)),'Populated partial assignment table accepted');
            $m->exec('DELETE FROM customer_device_access'); // synthetic pending row only, before any accepted grant
            $partial=cda_plan($m);
            $portal=$root.'/protected-'.bin2hex(random_bytes(4));mkdir($portal.'/config',0700,true);
            $fixtureConfig=['db'=>array_replace($db,['name'=>$schema])];
            file_put_contents($portal.'/config/config.php','<?php return '.var_export($fixtureConfig,true).';');
            $cli=static function(array $args)use($portal):array{
                $process=proc_open([PHP_BINARY,__DIR__.'/../../tools/deploy/apply_customer_device_access_migration.php','--portal-root='.$portal,...$args],
                    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
                return ['exit'=>proc_close($process),'out'=>json_decode($out,true),'error'=>$err];
            };
            $receipt=$portal.'/resume.jsonl';
            $result=$cli(['--mode=apply','--plan='.$partial['sha256'],'--receipt='.$receipt]);
            da_check($result['exit']===0&&$result['out']['result']['complete'],'Real protected CLI failed exact resume: '.$result['error']);
            da_check((fileperms($receipt)&0777)===0600&&str_contains(file_get_contents($receipt),'"event":"complete"'),'Missing private durable completion receipt');
            da_check($cli(['--mode=apply','--plan='.$partial['sha256'],'--receipt='.$receipt])['exit']!==0,'Existing receipt was overwritten');
            da_check($m->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll()===$history,'Protected migration changed legacy operation history');
            $m->exec("INSERT INTO customer_device_access(tenant_id,client_id,customer_id,agent_id,identity_tenant_slug,reference,request_hash,token_hash,creator_scope_json,recipient_subject,recipient_identity_tenant_slug,recipient_name,created_at,expires_at,accepted_at) VALUES(1,1,'00000000-0000-4000-8000-000000000001',1,'alpha',REPEAT('d',32),REPEAT('e',64),REPEAT('f',64),'{}','t1u2','alpha','Employee','2026-10-10 00:00:00','2026-10-12 00:00:00','2026-10-10 00:01:00')");
            $grants=$m->query('SELECT * FROM customer_device_access ORDER BY id')->fetchAll();$final=cda_plan($m);
            $replay=[];cda_apply($m,$final['sha256'],static function(array $event)use(&$replay):void{$replay[]=$event;});
            da_check(array_column($replay,'event')===['begin','complete']&&$m->query('SELECT * FROM customer_device_access ORDER BY id')->fetchAll()===$grants,'Final verification replay changed assignments or ran DDL');
            $admin->exec("CREATE USER '$runtimeUser'@'%' IDENTIFIED BY 'synthetic-only'");$runtimeCreated=true;
            $admin->exec("GRANT SELECT ON `$schema`.customer_device_access TO '$runtimeUser'@'%'");
            $runtime=$connect($schema,$runtimeUser,'synthetic-only');
            da_check($refused(fn()=>cda_runtime_readiness($runtime,$final)),'Read-only runtime falsely reported INSERT/UPDATE readiness');
            $admin->exec("GRANT INSERT,UPDATE(revoked_at) ON `$schema`.customer_device_access TO '$runtimeUser'@'%'");
            da_check($refused(fn()=>cda_runtime_readiness($runtime,$final)),'Revoke-only runtime falsely reported assignment acceptance readiness');
            $admin->exec("GRANT INSERT,UPDATE ON `$schema`.customer_device_access TO '$runtimeUser'@'%'");
            da_check(cda_runtime_readiness($runtime,$final)['ready'],'Restricted runtime privileges failed read-only readiness');
            da_check($m->query('SELECT * FROM customer_device_access ORDER BY id')->fetchAll()===$grants,'Readiness changed assignment rows');
            $runtimeConfig=$fixtureConfig;$runtimeConfig['db']['user']=$runtimeUser;$runtimeConfig['db']['pass']='synthetic-only';
            $runtimePortal=$portal.'/runtime';mkdir($runtimePortal.'/config',0700,true);file_put_contents($runtimePortal.'/config/config.php','<?php return '.var_export($runtimeConfig,true).';');
            da_check($cli(['--mode=verify','--runtime-portal-root='.$runtimePortal])['out']['runtime_readiness']['ready']??false,'CLI did not verify runtime readiness');
            $wrong=$final;$wrong['target']['schema']='another_test';
            da_check($refused(fn()=>cda_runtime_readiness($runtime,$wrong)),'Another database target accepted');
            $m->exec('DROP TRIGGER cdo_customer_access_immutable');
            da_check($refused(fn()=>cda_plan($m)),'Missing historical immutable receipt trigger accepted');
        }finally{
            if($runtimeCreated)$admin->exec("DROP USER '$runtimeUser'@'%'");
            $admin->exec('DROP DATABASE `'.$schema.'`');
        }
    }
})();
echo "PASS $checks total employee access and protected migration assertions\n";
