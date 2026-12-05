<?php
/** P2 contracts on disposable MySQL, including real Bearer claims, result posts and package downloads. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
ini_set('zend.exception_ignore_args', '1');
require_once __DIR__ . '/agent_update_core_fixture.php';
require_once __DIR__ . '/lan_install_mysql_fixture.php';

final class LiContractFailure extends RuntimeException {}
function li_check(bool $ok, string $fact): void
{
    if (!$ok) throw new LiContractFailure($fact);
}

// Diagnostics use static labels, HTTP status, byte counts and exception types. Response contents stay private.
function li_test_diagnostic(Throwable $e): string
{
    if ($e instanceof LiContractFailure) return $e->getMessage();
    if ($e instanceof LogicException && $e->getMessage() === 'not implemented') return 'not implemented';
    return $e instanceof PDOException ? 'MySQL ' . ($e->errorInfo[1] ?? $e->getCode()) : get_class($e);
}
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, 'FAIL install fixture (' . li_test_diagnostic($e) . ")\n");
    exit(1);
});

$host = (string)getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
$dbUser = (string)getenv('MILEPOST_TEST_DB_USER');
if (!$host || !$dbUser || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D', $base)) exit(2);
$schema = 'milepost_lan_install_test_' . bin2hex(random_bytes(6));
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$dbPass = (string)getenv('MILEPOST_TEST_DB_PASS');
$admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $dbUser, $dbPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
$server = null;
register_shutdown_function(static function () use ($admin, $schema, &$server): void {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $admin->exec("DROP DATABASE `$schema`");
});
$root = core_test_root();
mkdir("$root/lib", 0700);
mkdir("$root/public/api", 0700, true);
foreach (glob(__DIR__ . '/../lib/*.php') as $file) {
    li_check(copy($file, "$root/lib/" . basename($file)), 'copy portal library');
}
foreach (['jobs', 'lan_install_progress', 'lan_install_package'] as $api) {
    li_check(copy(__DIR__ . "/../public/api/$api.php", "$root/public/api/$api.php"), 'copy agent endpoint');
}
mkdir("$root/cron", 0700);
li_check(copy(__DIR__.'/../cron/script_run_reconcile.php', "$root/cron/script_run_reconcile.php"), 'copy minute cron');
$catalog = core_test_catalog($root);
$delivery = core_test_policy() + ['mode' => 'immutable', 'core_catalog_sha256' => core_test_pin($root, $catalog)];
$appSecret = bin2hex(random_bytes(32));
$config = ['db'=>['host'=>$host, 'port'=>$port, 'name'=>$schema, 'user'=>$dbUser, 'pass'=>$dbPass, 'charset'=>'utf8mb4'],
    'tenancy'=>['mode'=>'pool'], 'force_https'=>true, 'base_url'=>'https://fixture.invalid',
    'app_secret'=>$appSecret, 'installer_delivery'=>$delivery];
// Keep the server's PHP configuration immutable. A republished catalog changes only this data file.
core_test_put("$root/core-pin",$delivery['core_catalog_sha256']);
core_test_put("$root/config/config.php", '<?php $settings = '.var_export($config,true).';'
    .'$settings["installer_delivery"]["core_catalog_sha256"] = file_get_contents(__DIR__."/../core-pin"); return $settings;');
require_once "$root/lib/jobs.php";
require_once "$root/lib/lan_deploy.php";
require_once "$root/lib/lan_install.php";
$db = db();
li_test_schema($db);
foreach (['2026-07-01_phase2_alerting.sql', '2026-07-03_phase4_scripts_automations.sql',
    '2026-08-21_self_healing_v2.sql','2026-11-16_cron_heartbeats.sql'] as $migration) {
    mp_test_execute_sql_file($db, mp_test_migration($migration));
}
foreach (['users','clients','automations','audit_log'] as $table) {
    $db->exec("ALTER TABLE $table ADD tenant_id INT UNSIGNED DEFAULT 1");
}
$db->exec("ALTER TABLE agents ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1, ADD capabilities_json JSON,
    ADD site_id INT UNSIGNED, ADD group_id INT UNSIGNED, ADD isolated TINYINT DEFAULT 0");
$db->exec("ALTER TABLE jobs ADD queued_at DATETIME, ADD delivered_via VARCHAR(16) NOT NULL DEFAULT 'poll',
    ADD tool_action_id VARCHAR(64)");
$db->exec("INSERT INTO tenants(id,slug,name) VALUES(1,'8west','Fixture A'),(2,'other','Fixture B')");
$db->exec("INSERT INTO clients(id,tenant_id,name) VALUES(10,1,'One'),(11,1,'Two'),(20,2,'Three')");
$db->exec("INSERT INTO users(id,username,password_hash) VALUES(7,'fixture-admin','unused')");
$db->exec("INSERT INTO enrollment_keys(id,client_id,key_value,is_active,expires_at) VALUES
    (1,10,REPEAT('a',64),1,NULL),(2,10,REPEAT('b',64),0,NULL),
    (3,10,REPEAT('c',64),1,'2000-01-01'),(4,11,REPEAT('d',64),1,NULL),(5,20,REPEAT('e',64),1,NULL)");
$tokens = [];
$agentInsert = $db->prepare('INSERT INTO agents(id,tenant_id,client_id,agent_uid,auth_token_hash,
    os_name,agent_version,capabilities_json) VALUES(?,?,?,?,?,"Windows 11","1.30.0",?)');
foreach ([[1,1,10],[2,1,10],[3,1,11],[4,2,20],[5,1,null]] as [$agentId,$tenant,$client]) {
    $tokens[$agentId] = bin2hex(random_bytes(32));
    $agentInsert->execute([$agentId,$tenant,$client,sprintf('00000000-0000-4000-8000-%012d',$agentId),
        hash('sha256',$tokens[$agentId]),'["lan_agent_install","lan_agent_install_v2","powershell_jobs"]']);
}
$db->exec("INSERT INTO lan_nodes(id,client_id,agent_id,ip,mac,hostname) VALUES
    (31,10,1,'192.0.2.31','02:00:00:00:00:31','fixture-one')");
tenant_bind(1);
$account = ['username'=>'fixture-' . bin2hex(random_bytes(6)), 'password'=>bin2hex(random_bytes(16))];
$ref = ld_cred_add($db, 10, 'fixture deploy', $account['username'], $account['password'], 7);
$foreignRef = ld_cred_add($db, 11, 'fixture other', 'fixture-other', bin2hex(random_bytes(16)), 7);
$owner = li_test_row($db, 'SELECT * FROM agents WHERE id=1', []);
$pin = li_package_pin($root, $delivery);
li_check($pin !== null, 'verify synthetic core publication');
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false);
fclose($listener);
$sink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$server = proc_open([PHP_BINARY,'-d','display_errors=0','-d','zend.exception_ignore_args=1',
    '-d','opcache.enable_cli=0','-S',$address,'-t',"$root/public"],
    [0=>['pipe','r'],1=>['file',$sink,'a'],2=>['file',$sink,'a']], $pipes);
li_check(is_resource($server), 'start private HTTP fixture');
fclose($pipes[0]);
for ($attempt = 0; $attempt < 150; $attempt++) {
    $socket = @stream_socket_client("tcp://$address", $errno, $error, 0.1);
    if ($socket) { fclose($socket); break; }
    usleep(20000);
}
li_check($attempt < 150, 'private HTTP fixture became ready');

function li_http(string $path, string $method = 'GET', ?string $body = null, int $agent = 1, bool $https = true): array
{
    global $address, $tokens;
    $headers = "Content-Type: application/json\r\nConnection: close\r\n";
    if ($https) $headers .= "X-Forwarded-Proto: https\r\n";
    if (isset($tokens[$agent])) $headers .= 'Authorization: Bearer ' . $tokens[$agent] . "\r\n";
    $opts = ['method'=>$method,'header'=>$headers,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>8];
    if ($body !== null) $opts['content'] = $body;
    $wire = @file_get_contents("http://$address/api/$path", false, stream_context_create(['http'=>$opts]));
    $lines = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
    li_check(is_string($wire) && preg_match('~^HTTP/\S+ (\d{3})~', $lines[0] ?? '', $m) === 1, 'read HTTP response');
    $responseHeaders = [];
    foreach (array_slice($lines, 1) as $line) {
        [$name,$value] = explode(':', $line, 2);
        $responseHeaders[strtolower($name)] = trim($value);
    }
    return ['http'=>(int)$m[1], 'headers'=>$responseHeaders, 'wire'=>$wire, 'json'=>json_decode($wire,true)];
}

function li_job_row(int $id): array
{
    global $db;
    return li_test_row($db, 'SELECT * FROM jobs WHERE id=?', [$id]);
}
function li_target_row(int $id, string $ip = '192.0.2.31'): array
{
    global $db;
    return li_test_row($db, 'SELECT * FROM lan_install_targets WHERE job_id=? AND ip=?', [$id,$ip]);
}
function li_secret_row(int $id): ?array
{
    global $db;
    return li_test_row($db, 'SELECT * FROM lan_install_job_secrets WHERE job_id=?', [$id]);
}
function li_seed(string $payload, string $status = 'running'): int
{
    global $db;
    $id = li_test_job($db, 1, $payload, $status);
    $s = $db->prepare('INSERT INTO lan_install_targets(job_id,client_id,ip) VALUES(?,10,?)');
    foreach (li_test_targets() as $target) $s->execute([$id,$target['ip']]);
    return $id;
}
function li_leftover(int $id): void
{
    global $db;
    $db->prepare("INSERT INTO lan_install_job_secrets(job_id,username,secret_enc) VALUES(?,'fixture',X'00FF')")
        ->execute([$id]);
}
function li_counts(): array
{
    global $db;
    return array_map('intval', $db->query('SELECT (SELECT COUNT(*) FROM jobs), (SELECT COUNT(*) FROM lan_install_targets),
        (SELECT COUNT(*) FROM lan_install_job_secrets)')->fetch(PDO::FETCH_NUM));
}
function li_case(string $name, callable $check): void
{
    global $db, $failed;
    try {
        // Isolate each polling queue, including after a partially implemented case fails.
        $db->exec('DELETE FROM jobs');
        $db->exec('DELETE FROM audit_log');
        $db->exec('UPDATE lan_deploy_creds SET last_used_at=NULL,last_used_job_id=NULL');
        $check();
        echo "PASS $name\n";
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "FAIL $name (" . li_test_diagnostic($e) . ")\n");
    } finally {
        if ($db->inTransaction()) $db->rollBack();
    }
}
$failed = 0;

li_case('review subkey derives independently and signs the P1 review', static function () use ($appSecret,$pin): void {
    $key = li_review_subkey($appSecret);
    li_check(preg_match('/\A[0-9a-f]{64}\z/D', $key) === 1
        && $key === bin2hex(hash_hkdf('sha256',$appSecret,32,'milepost:lan-install-review:v1'))
        && $key === li_review_subkey($appSecret) && $key !== bin2hex(ld_key()), 'distinct deterministic HKDF');
    $facts = ['client_id'=>10,'s24'=>'192.0.2','node_ids'=>[31],'deployment_id'=>1,
        'account'=>['mode'=>'machine'],'package_sha256'=>$pin['sha256'],'user_id'=>7];
    $token = li_review_token($key,$facts,1000);
    li_check(li_review_verify($key,$token,$facts,1001)
        && !li_review_verify(li_review_subkey(str_repeat('x',32)),$token,$facts,1001), 'review verifies only with the same secret');
    foreach ([null,[],42,str_repeat('x',31)] as $bad) {
        try { li_review_subkey($bad); } catch (InvalidArgumentException) { continue; }
        throw new LiContractFailure('invalid subkey input accepted');
    }
});

foreach (['machine','stored','once'] as $mode) {
    li_case("poll claim wire and storage for $mode", static function () use ($db,$pin,$mode,$ref,$account,$appSecret): void {
        $payload = li_test_payload($pin,$mode,$mode === 'stored' ? $ref : null);
        $id = $mode === 'once'
            ? li_queue($db,1,7,10,$payload,li_test_targets(),$account)
            : li_seed($payload,'queued');
        if ($mode === 'machine') li_leftover($id);
        $reply = li_http('jobs.php');
        $job = $reply['json']['job'] ?? null;
        li_check($reply['http'] === 200 && ($reply['json']['ok'] ?? false) && ($job['id'] ?? null) === $id
            && $job['job_type'] === 'lan_install' && is_string($job['payload']), 'poll returned the expected job');
        $expected = json_decode($payload,true) + ['enroll_token'=>mp_et_make($appSecret,1)];
        if ($mode !== 'machine') $expected += ['cred_user'=>$account['username'],'cred_pass'=>$account['password']];
        $actual = json_decode($job['payload'],true);
        li_check(is_array($actual), 'claim payload is a JSON object');
        ksort($expected);
        ksort($actual);
        li_check($actual === $expected, 'exact top-level keys and values, including all stored payload facts');
        $stored = li_job_row($id);
        li_check($stored['payload'] === $payload && $stored['status'] === 'running' && $stored['output'] === null,
            'stored job contains only its original payload');
        li_check(li_secret_row($id) === null, 'no one-time row survives delivery');
        if ($mode === 'stored') {
            $usage = li_test_row($db,'SELECT last_used_at,last_used_job_id FROM lan_deploy_creds WHERE id=?',[$ref]);
            li_check($usage['last_used_at'] !== null && (int)$usage['last_used_job_id'] === $id, 'account use stamped');
            $audits = $db->query('SELECT tenant_id,agent_id,action,detail FROM audit_log')->fetchAll();
            li_check(count($audits) === 1 && (int)$audits[0]['tenant_id'] === 1 && (int)$audits[0]['agent_id'] === 1,
                'one tenant-attributed account-use audit');
            foreach ([$account['username'],$account['password'],$expected['enroll_token']] as $s) {
                li_check(!str_contains(json_encode($audits),$s), 'audit contains no account or enrollment value');
            }
        }
    });

    li_case("claim helper returns only delivery fields for $mode", static function () use ($db,$pin,$owner,$mode,$ref,$account,$appSecret): void {
        $payload = li_test_payload($pin,$mode,$mode === 'stored' ? $ref : null);
        if ($mode === 'once') {
            $id = li_queue($db,1,7,10,$payload,li_test_targets(),$account);
            $db->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$id]);
        } else { $id = li_seed($payload); }
        $job = li_job_row($id);
        $fields = li_claim_secrets($db,$job,$owner,$appSecret);
        $expected = ['enroll_token'=>mp_et_make($appSecret,1)];
        if ($mode !== 'machine') $expected += ['cred_user'=>$account['username'],'cred_pass'=>$account['password']];
        li_check(is_array($fields),'helper resolved the selected account');
        ksort($fields);
        ksort($expected);
        li_check($fields === $expected && li_job_row($id) === $job,'only delivery fields returned, job unchanged');
    });
}

foreach ([false,true] as $withRef) {
    li_case('legacy poll wire ' . ($withRef ? 'with reference' : 'without reference'),
        static function () use ($db,$withRef,$ref,$account): void {
            $payload = ld_build_payload(['192.0.2.31'],'https://fixture.invalid/api/installer_manifest.php',
                'unused-fixture-marker',$withRef ? $ref : null,false);
            $id = li_test_job($db,1,$payload,'queued','lan_deploy');
            $expected = $withRef ? json_encode(json_decode($payload,true) + ['creds'=>$account],JSON_UNESCAPED_SLASHES) : $payload;
            $reply = li_http('jobs.php');
            li_check($reply['http'] === 200 && $reply['json'] === ['ok'=>true,
                'job'=>['id'=>$id,'job_type'=>'lan_deploy','payload'=>$expected]], 'legacy poll response matches exactly');
            li_check(li_job_row($id)['payload'] === $payload, 'legacy stored bytes preserved');
        });
}

li_case('the ordinary poll wire matches main with an install behind it in the same queue',
    static function () use ($db,$pin,$account): void {
        $id = li_test_job($db,1,"ordinary / \"fixture\"\n",'queued','powershell');
        $install = li_queue($db,1,7,10,li_test_payload($pin,'once'),li_test_targets(),$account);
        $before = li_job_row($install);
        $secret = li_secret_row($install);
        $targets = $db->query('SELECT * FROM lan_install_targets ORDER BY id')->fetchAll();
        // Freeze main's ordinary GET response, including field order, slashes and JSON escapes.
        $wire = '{"ok":true,"job":{"id":'.$id.',"job_type":"powershell","payload":"ordinary / \"fixture\"\n"}}';
        $reply = li_http('jobs.php');
        li_check($reply['http'] === 200 && $reply['wire'] === $wire && li_job_row($id)['status'] === 'running',
            'ordinary result matches the reference bytes');
        li_check(li_job_row($install) === $before && $secret !== null && li_secret_row($install) === $secret
            && $db->query('SELECT * FROM lan_install_targets ORDER BY id')->fetchAll() === $targets,
            'waiting install and its account preserved');
    });

li_case('realtime by-ID refuses v2 and preserves legacy delivery', static function () use ($db,$pin,$ref): void {
    foreach (['lan_install','lan_deploy'] as $type) {
        $payload = $type === 'lan_install' ? li_test_payload($pin,'once') : json_encode(['cred_ref'=>$ref]);
        $id = li_test_job($db,1,$payload,'running',$type,'realtime');
        if ($type === 'lan_install') li_leftover($id);
        $before = li_job_row($id);
        $reply = li_http('jobs.php?job_id=' . $id);
        li_check($reply['http'] === 200, 'by-ID claim answered');
        if ($type === 'lan_install') {
            li_check($reply['json'] === ['ok'=>true,'job'=>null,'reason'=>'polling_required']
                && li_secret_row($id) !== null, 'by-ID cannot deliver v2 or consume its one-time row');
        } else {
            $deadline = strtotime($before['picked_at'] . ' UTC') + 300;
            li_check($reply['json'] === ['ok'=>true,'job'=>['id'=>$id,'job_type'=>$type,'payload'=>$payload,
                'not_after'=>$deadline],'reason'=>'ok'], 'by-ID legacy payload still delivered as stored');
        }
        li_check(li_job_row($id) === $before, 'by-ID left the job unchanged');
    }
});

li_case('a realtime wake-up leaves a queued install intact for the next ordinary poll',
    static function () use ($db,$pin,$account,$appSecret): void {
        $payload = li_test_payload($pin,'once');
        $id = li_queue($db,1,7,10,$payload,li_test_targets(),$account);
        $before = li_job_row($id);
        $secret = li_secret_row($id);
        $targets = $db->query('SELECT * FROM lan_install_targets ORDER BY id')->fetchAll();
        $rt = li_http('jobs.php?job_id='.$id);
        li_check($before['status'] === 'queued' && $rt['http'] === 200
            && $rt['json'] === ['ok'=>true,'job'=>null,'reason'=>'polling_required']
            && li_job_row($id) === $before && $secret !== null && li_secret_row($id) === $secret
            && $targets === $db->query('SELECT * FROM lan_install_targets ORDER BY id')->fetchAll()
            && (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0, 'wake-up was read-only');
        $poll = li_http('jobs.php');
        $job = $poll['json']['job'] ?? [];
        $fields = json_decode($job['payload'] ?? '',true);
        $expected = json_decode($payload,true) + ['enroll_token'=>mp_et_make($appSecret,1),
            'cred_user'=>$account['username'],'cred_pass'=>$account['password']];
        li_check(is_array($fields),'ordinary poll returned a payload');
        ksort($fields);
        ksort($expected);
        li_check($poll['http'] === 200 && ($job['id'] ?? null) === $id && $job['job_type'] === 'lan_install'
            && $fields === $expected
            && li_job_row($id)['status'] === 'running' && li_secret_row($id) === null, 'poll completed the same queued claim');
    });

li_case('claim rejects malformed payloads and invalid deployments without changing the job',
    static function () use ($db,$pin,$owner,$appSecret,$foreignRef): void {
        $valid = json_decode(li_test_payload($pin),true);
        $invalid = ['{','null','[]'];
        foreach ([
            ['deployment_id',0], ['deployment_id','1'], ['account',['mode'=>'unknown']],
            ['account',['mode'=>'stored','cred_ref'=>null]], ['account',['mode'=>'machine','cred_ref'=>1]],
            ['targets',[]], ['targets',[['ip'=>'192.0.2.031','name'=>null,'mac'=>null]]],
            ['package',[]], ['base_url','http://fixture.invalid'], ['unreviewed',true],
        ] as [$field,$value]) $invalid[] = json_encode(array_replace($valid,[$field=>$value]));
        foreach (array_keys($valid) as $field) {
            $missing = $valid;
            unset($missing[$field]);
            $invalid[] = json_encode($missing);
        }
        foreach ([2,3,4,5,9999] as $deployment) $invalid[] = li_test_payload($pin,'machine',null,$deployment);
        foreach ([$foreignRef,9999] as $badRef) $invalid[] = li_test_payload($pin,'stored',$badRef);
        $badCred = ld_cred_add($db,10,'damaged fixture','fixture',bin2hex(random_bytes(8)),7);
        $db->prepare("UPDATE lan_deploy_creds SET secret_enc=X'FF' WHERE id=?")->execute([$badCred]);
        $invalid[] = li_test_payload($pin,'stored',$badCred);
        $invalid[] = li_test_payload($pin,'once'); // No one-time row.
        foreach ($invalid as $payload) {
            $id = li_seed($payload);
            $before = li_job_row($id);
            li_check(li_claim_secrets($db,$before,$owner,$appSecret) === null, 'unusable input failed closed');
            li_check(li_job_row($id) === $before, 'library never changes a job on refusal');
        }
        $id = li_seed(li_test_payload($pin));
        $job = li_job_row($id);
        li_check(li_claim_secrets($db,$job,$owner,'short') === null, 'token mint failure');
        $noClient = li_test_row($db,'SELECT * FROM agents WHERE id=5',[]);
        $ownClientlessJob = li_test_job($db,5,li_test_payload($pin));
        li_check(li_claim_secrets($db,li_job_row($ownClientlessJob),$noClient,$appSecret) === null,
            'a client-less owner cannot claim');
        $sameClientPeer = li_test_row($db,'SELECT * FROM agents WHERE id=2',[]);
        li_check(li_claim_secrets($db,$job,$sameClientPeer,$appSecret) === null, 'a peer cannot claim the owner job');
        tenant_unbind();
        try {
            tenant_bind(2);
            li_check(li_claim_secrets($db,$job,$owner,$appSecret) === null, 'tenant binding independently scopes deployment');
        } finally { tenant_unbind(); tenant_bind(1); }
        li_check((int)$db->query('SELECT COUNT(*) FROM lan_deploy_creds WHERE last_used_at IS NOT NULL
            OR last_used_job_id IS NOT NULL')->fetchColumn() === 0, 'refusals never stamp stored accounts');
    });

li_case('failed polls close unfinished targets, erase the account and return one indistinguishable refusal',
    static function () use ($db,$pin): void {
        $outputs = [];
        foreach ([li_test_payload($pin,'machine',null,4),li_test_payload($pin,'once')] as $payload) {
            $id = li_seed($payload,'queued');
            li_leftover($id);
            $db->prepare("UPDATE lan_install_targets SET state='skipped',reason_code='budget',detail='finished',
                started_at='2020-02-01',finished_at='2020-02-02' WHERE job_id=? AND ip='192.0.2.32'")->execute([$id]);
            $terminal = li_target_row($id,'192.0.2.32');
            $before = li_job_row($id);
            $reply = li_http('jobs.php');
            li_check($reply['http'] === 200 && $reply['json'] === ['ok'=>true,'job'=>null], 'generic null poll response');
            $after = li_job_row($id);
            li_check($after['status'] === 'error' && $after['finished_at'] !== null && $after['payload'] === $before['payload'],
                'failed job closed with original payload');
            $outputs[] = $after['output'];
            $target = li_target_row($id);
            li_check($target['state'] === 'failed' && $target['reason_code'] === null && $target['detail'] === 'No result was reported.'
                && $target['started_at'] !== null && $target['finished_at'] !== null, 'missing target closed');
            li_check(li_target_row($id,'192.0.2.32') === $terminal && li_secret_row($id) === null, 'terminal retained and secret deleted');
            $s = $db->prepare("SELECT user_id,agent_id,tenant_id,detail FROM audit_log WHERE action='lan_install_claim_fail' AND detail=?");
            $s->execute(['job#'.$id]);
            $rows = $s->fetchAll();
            li_check(count($rows) === 1 && $rows[0]['user_id'] === null && (int)$rows[0]['agent_id'] === 1
                && (int)$rows[0]['tenant_id'] === 1, 'one attributable failure audit with only the job reference');
        }
        li_check($outputs[0] === $outputs[1] && preg_match('/\A[A-Za-z ][A-Za-z ]+\.\z/D',$outputs[0]) === 1,
            'different failures store the same plain sentence');
    });

li_case('moving the same sending computer to another client does not transfer a reviewed job',
    static function () use ($db,$pin,$ref,$appSecret): void {
        $id = li_seed(li_test_payload($pin,'stored',$ref));
        $before = li_job_row($id);
        $db->exec('UPDATE agents SET client_id=11 WHERE id=1');
        try {
            $moved = li_test_row($db,'SELECT * FROM agents WHERE id=1',[]);
            $report = ['job_id'=>$id,'ip'=>'192.0.2.31','state'=>'checking'];
            li_check(li_claim_secrets($db,$before,$moved,$appSecret) === null
                && li_package_authorize($db,1,$id,$pin)['http'] === 404 && li_progress_apply($db,1,$report)['http'] === 404
                && li_job_row($id) === $before && li_target_row($id)['state'] === 'queued','original client retains the job');
        } finally { $db->exec('UPDATE agents SET client_id=10 WHERE id=1'); }
    });

li_case('a stored password must be UTF-8 before the poll releases or stamps the account',
    static function () use ($db,$pin,$account,$ref,$appSecret): void {
        $bad = ld_cred_add($db,10,'fixture encoding','fixture-user',"\xC3\x28",7);
        $id = li_seed(li_test_payload($pin,'stored',$bad),'queued');
        $reply = li_http('jobs.php');
        $job = li_job_row($id);
        $usage = li_test_row($db,'SELECT last_used_at,last_used_job_id FROM lan_deploy_creds WHERE id=?',[$bad]);
        $audit = li_test_row($db,'SELECT action,detail FROM audit_log WHERE agent_id=1',[]);
        li_check($reply['http'] === 200 && $reply['json'] === ['ok'=>true,'job'=>null]
            && $job['status'] === 'error' && $job['output'] === 'The install could not start.'
            && li_target_row($id)['state'] === 'failed' && $usage === ['last_used_at'=>null,'last_used_job_id'=>null]
            && $audit === ['action'=>'lan_install_claim_fail','detail'=>'job#'.$id], 'ordinary stored-account refusal');
        $valid = li_seed(li_test_payload($pin,'stored',$ref),'queued');
        $reply = li_http('jobs.php');
        $fields = json_decode($reply['json']['job']['payload'] ?? '',true);
        li_check($reply['http'] === 200 && ($reply['json']['job']['id'] ?? null) === $valid
            && ($fields['cred_user'] ?? null) === $account['username'] && ($fields['cred_pass'] ?? null) === $account['password']
            && ($fields['enroll_token'] ?? null) === mp_et_make($appSecret,1), 'ordinary stored account delivered');
    });

li_case('a stored-account claim uses the current row after a concurrent rotation',
    static function () use ($db,$pin,$owner,$appSecret,$host,$port,$schema,$dbUser,$dbPass): void {
        $name = 'fixture-rotation';
        $ref = ld_cred_add($db,10,$name,$name,bin2hex(random_bytes(16)),7);
        $id = li_seed(li_test_payload($pin,'stored',$ref));
        $db->beginTransaction();
        try {
            $job = li_job_row($id); // Establish the caller's earlier InnoDB read view.
            $other = new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$dbUser,$dbPass,
                [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $fresh = bin2hex(random_bytes(16));
            $other->prepare('UPDATE lan_deploy_creds SET secret_enc=? WHERE id=?')->execute([ld_encrypt($fresh),$ref]);
            $fields = li_claim_secrets($db,$job,$owner,$appSecret);
            li_check(($fields['cred_pass'] ?? null) === $fresh,'the withdrawn value does not reappear from the older snapshot');
        } finally { if ($db->inTransaction()) $db->rollBack(); }
    });

li_case('a claim exception and a transient cleanup failure still record one complete failure',
    static function () use ($db,$pin,$ref): void {
        $id = li_seed(li_test_payload($pin,'stored',$ref),'queued');
        li_leftover($id);
        $db->exec("CREATE TRIGGER li_bad_use BEFORE UPDATE ON lan_deploy_creds FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture use failure'");
        try {
            // MySQL session variables survive rollback. Only the first cleanup on this HTTP request fails.
            $db->exec("CREATE TRIGGER li_bad_first_close BEFORE DELETE ON lan_install_job_secrets FOR EACH ROW
                BEGIN IF COALESCE(@li_bad_close,0)=0 THEN SET @li_bad_close=1;
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture cleanup failure'; END IF; END");
            try {
                $reply = li_http('jobs.php');
                $job = li_job_row($id);
                $s = $db->prepare("SELECT COUNT(*) FROM audit_log WHERE action='lan_install_claim_fail' AND detail=?");
                $s->execute(['job#'.$id]);
                li_check($reply['http'] === 200 && $reply['json'] === ['ok'=>true,'job'=>null]
                    && $job['status'] === 'error' && $job['output'] === 'The install could not start.'
                    && li_target_row($id)['state'] === 'failed' && li_target_row($id,'192.0.2.32')['finished_at'] !== null
                    && li_secret_row($id) === null && (int)$s->fetchColumn() === 1, 'atomic failure recorded exactly once');
            } finally { $db->exec('DROP TRIGGER li_bad_first_close'); }
        } finally { $db->exec('DROP TRIGGER li_bad_use'); }
    });

li_case('a deadlock thrown from secret resolution recovers the rolled-back pickup',
    static function () use ($db,$pin,$account,$address,$tokens): void {
        $id = li_queue($db,1,7,10,li_test_payload($pin,'once'),li_test_targets(),$account);
        $signal = 'li_pickup_'.bin2hex(random_bytes(8));
        $timeout = (int)$db->query('SELECT @@session.innodb_lock_wait_timeout')->fetchColumn();
        $socket = null;
        $db->exec('CREATE TABLE li_deadlock_weight (id INT PRIMARY KEY) ENGINE=InnoDB');
        try {
            $db->exec("CREATE TRIGGER li_pickup_locked AFTER UPDATE ON jobs FOR EACH ROW
                BEGIN IF NEW.id=$id AND OLD.status='queued' AND NEW.status='running' THEN
                    SET @li_locked=GET_LOCK('$signal',0); END IF; END");
            $db->exec('SET SESSION innodb_lock_wait_timeout=5');
            $db->beginTransaction();
            // Give this transaction more undo records than the single-row pickup so InnoDB rolls back the poll.
            $db->exec('INSERT INTO li_deadlock_weight VALUES ('.implode('),(',range(1,64)).')');
            $db->query("SELECT job_id FROM lan_install_job_secrets WHERE job_id=$id FOR UPDATE")->fetchColumn();
            $socket = stream_socket_client('tcp://'.$address,$errno,$error,5);
            li_check(is_resource($socket),'open parallel poll');
            stream_set_timeout($socket,8);
            fwrite($socket,"GET /api/jobs.php HTTP/1.1\r\nHost: $address\r\nX-Forwarded-Proto: https\r\n"
                .'Authorization: Bearer '.$tokens[1]."\r\nConnection: close\r\n\r\n");
            $deadline = microtime(true)+5;
            do {
                $picked = $db->query("SELECT IS_USED_LOCK('$signal')")->fetchColumn() !== null;
                if (!$picked) usleep(10000);
            } while (!$picked && microtime(true)<$deadline);
            li_check($picked,'parallel poll owns the pickup lock');
            // The poll needs our secret row. Asking for its job row completes the real wait cycle.
            $state = $db->query("SELECT status FROM jobs WHERE id=$id FOR UPDATE")->fetchColumn();
            li_check($state === 'queued','InnoDB undid the original pickup');
            $db->commit();
            $wire = stream_get_contents($socket);
            [$headers,$body] = array_pad(explode("\r\n\r\n",$wire,2),2,'');
            $job = li_job_row($id);
            $audits = $db->query('SELECT action,detail FROM audit_log ORDER BY id')->fetchAll();
            li_check(preg_match('~^HTTP/\S+ 200 ~',$headers) === 1 && $body === '{"ok":true,"job":null}'
                && $job['status'] === 'error' && $job['picked_at'] === null && $job['output'] === 'The install could not start.'
                && li_target_row($id)['state'] === 'failed' && li_target_row($id,'192.0.2.32')['state'] === 'failed'
                && li_secret_row($id) === null && $audits === [['action'=>'lan_install_claim_fail','detail'=>'job#'.$id]],
                'recovery reacquired ownership and committed one refusal');
        } finally {
            if ($db->inTransaction()) $db->rollBack();
            if (is_resource($socket)) fclose($socket);
            $db->exec('SET SESSION innodb_lock_wait_timeout='.$timeout);
            $db->exec('DROP TRIGGER IF EXISTS li_pickup_locked');
            $db->exec('DROP TABLE li_deadlock_weight');
        }
    });

li_case('unavailable failure storage never strands a running install', static function () use ($db,$pin): void {
    $id = li_seed(li_test_payload($pin,'once'),'queued');
    li_leftover($id);
    $before = li_job_row($id);
    $db->exec("CREATE TRIGGER li_unavailable_close BEFORE DELETE ON lan_install_job_secrets FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture storage unavailable'");
    try {
        li_check(li_http('jobs.php')['http'] === 503 && li_job_row($id) === $before
            && li_target_row($id)['state'] === 'queued' && li_secret_row($id) !== null
            && (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0,
            'the attempted pickup rolled back with its failed cleanup');
    } finally { $db->exec('DROP TRIGGER li_unavailable_close'); }
    li_check(li_http('jobs.php')['http'] === 200 && li_job_row($id)['status'] === 'error' && li_secret_row($id) === null,
        'the next poll closes the job after storage recovers');
});

foreach ([1=>'one failed refusal write is retried',2=>'two failed refusal writes roll back the pickup'] as $refusalErrors=>$case) {
    li_case($case, static function () use ($db,$pin,$account,$refusalErrors): void {
        $id = li_queue($db,1,7,10,li_test_payload($pin,'once',null,2),li_test_targets(),$account);
        $before = li_job_row($id);
        $secret = li_secret_row($id);
        $targets = $db->query('SELECT * FROM lan_install_targets ORDER BY id')->fetchAll();
        $db->exec("CREATE TRIGGER li_refusal_write BEFORE UPDATE ON jobs FOR EACH ROW
            BEGIN IF NEW.id=$id AND NEW.status='error' THEN
                SET @li_refusals=COALESCE(@li_refusals,0)+1;
                IF @li_refusals <= $refusalErrors THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture refusal write'; END IF;
            END IF; END");
        try { $reply = li_http('jobs.php'); }
        finally { $db->exec('DROP TRIGGER li_refusal_write'); }
        $job = li_job_row($id);
        $audits = $db->query('SELECT action,detail FROM audit_log ORDER BY id')->fetchAll();
        if ($refusalErrors === 1) {
            li_check($reply['http'] === 200 && $reply['json'] === ['ok'=>true,'job'=>null]
                && $job['status'] === 'error' && $job['output'] === 'The install could not start.'
                && li_secret_row($id) === null && li_target_row($id)['state'] === 'failed'
                && li_target_row($id,'192.0.2.32')['state'] === 'failed'
                && $audits === [['action'=>'lan_install_claim_fail','detail'=>'job#'.$id]], 'refusal committed exactly once');
        } else {
            li_check($reply['http'] === 503 && $job === $before && $job['status'] === 'queued'
                && $secret !== null && li_secret_row($id) === $secret && $audits === []
                && $db->query('SELECT * FROM lan_install_targets ORDER BY id')->fetchAll() === $targets,
                'two write failures rolled back the entire pickup');
        }
    });
}

li_case('one-time account commits once, fits the shipped column, and round-trips escape-heavy input',
    static function () use ($db,$pin,$appSecret,$owner): void {
        $payload = li_test_payload($pin,'once');
        // Each eight-byte group mixes a quote, a backslash, and two- and four-byte UTF-8 characters.
        $largest = ['username'=>str_repeat('界',128), 'password'=>str_repeat('"\\' . "\u{00E9}\u{1F680}",32)];
        li_check(strlen($largest['password']) === 256, 'fixture exercises the full password limit');
        $id = li_queue($db,1,7,10,$payload,li_test_targets(),$largest);
        $row = li_secret_row($id);
        li_check($row !== null && $row['username'] === $largest['username'] && strlen($row['secret_enc']) <= 512
            && !str_contains($row['secret_enc'],$largest['password']), 'largest account fits without truncation');
        $plain = ld_decrypt($row['secret_enc']);
        li_check(is_string($plain) && is_array(json_decode($plain,true)), 'house seal holds a JSON envelope');
        $db->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$id]);
        $job = li_job_row($id);
        $got = li_claim_secrets($db,$job,$owner,$appSecret);
        li_check(($got['cred_user'] ?? null) === $largest['username'] && ($got['cred_pass'] ?? null) === $largest['password'],
            'all maximum-length bytes survive authenticated delivery');
        li_check(!$db->inTransaction() && li_secret_row($id) === null && li_job_row($id) === $job, 'consume committed without a job write');
        li_check(li_claim_secrets($db,$job,$owner,$appSecret) === null, 'cannot receive twice');
    });

li_case('maximum printable one-time account fits the column and survives claim',
    static function () use ($db,$pin,$owner,$appSecret): void {
        $account = ['username'=>str_repeat('界',128), 'password'=>str_repeat('"\\',128)];
        $id = li_queue($db,1,7,10,li_test_payload($pin,'once'),li_test_targets(),$account);
        $sealed = li_secret_row($id);
        li_check(strlen($account['password']) === 256 && $sealed !== null && strlen($sealed['secret_enc']) <= 512,
            'maximum printable account fits the shipped column');
        $db->prepare("UPDATE jobs SET status='running' WHERE id=?")->execute([$id]);
        $got = li_claim_secrets($db,li_job_row($id),$owner,$appSecret);
        li_check(($got['cred_user'] ?? null) === $account['username'] && $got['cred_pass'] === $account['password']
            && li_secret_row($id) === null,'printable account round-tripped exactly once');
    });

li_case('the 256-byte cap fits a job-bound JSON envelope with the existing seal', static function (): void {
    // A reversible JSON-safe representation has a fixed worst case, even when every byte needs escaping.
    $password = str_repeat(chr(1),256);
    $json = json_encode(['job_id'=>4294967295, 'password_b64'=>base64_encode($password)], JSON_THROW_ON_ERROR);
    $sealed = ld_encrypt($json);
    $opened = json_decode(ld_decrypt($sealed),true,512,JSON_THROW_ON_ERROR);
    li_check(strlen($sealed) <= 512 && $opened['job_id'] === 4294967295
        && base64_decode($opened['password_b64'],true) === $password,'maximum account envelope fits and round-trips');
});

li_case('one-time selection and deletion share a transaction', static function () use ($db,$pin,$owner,$account,$appSecret): void {
    $id = li_queue($db,1,7,10,li_test_payload($pin,'once'),li_test_targets(),$account);
    $db->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$id]);
    $job = li_job_row($id);
    $row = li_secret_row($id);
    $db->exec("CREATE TRIGGER li_refuse_consume BEFORE DELETE ON lan_install_job_secrets FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture delete failure'");
    try {
        li_check(li_claim_secrets($db,$job,$owner,$appSecret) === null && !$db->inTransaction()
            && li_secret_row($id) === $row, 'failed deletion cannot release an account');
    } finally { $db->exec('DROP TRIGGER li_refuse_consume'); }
    li_check(li_claim_secrets($db,$job,$owner,$appSecret) !== null && li_secret_row($id) === null, 'retry consumes once');
});

li_case('two concurrent claims release the one-time account to exactly one connection',
    static function () use ($db,$pin,$account,$root,$sink): void {
        $id = li_queue($db,1,7,10,li_test_payload($pin,'once'),li_test_targets(),$account);
        $db->prepare("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=?")->execute([$id]);
        core_test_put("$root/contender.php", <<<'PHP'
<?php
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/lib/lan_deploy.php';
require_once __DIR__.'/lib/lan_install.php';
tenant_bind(1);
$db = db();
$db->exec('SET SESSION innodb_lock_wait_timeout=5');
$q = $db->prepare('SELECT * FROM jobs WHERE id=?');
$q->execute([(int)$argv[1]]);
$job = $q->fetch();
$owner = $db->query('SELECT * FROM agents WHERE id=1')->fetch();
echo "ready\n";
fflush(STDOUT);
if (trim((string)fgets(STDIN)) !== 'go') exit(2);
try {
    $result = li_claim_secrets($db,$job,$owner,cfg('app_secret'));
    echo $result === null ? 'empty' : (isset($result['cred_pass'],$result['enroll_token']) ? 'claimed' : 'invalid');
} catch (Throwable) { exit(2); }
PHP);
        $children = [];
        $db->beginTransaction();
        try {
            $q = $db->prepare('SELECT job_id FROM lan_install_job_secrets WHERE job_id=? FOR UPDATE');
            $q->execute([$id]);
            li_check((int)$q->fetchColumn() === $id,'lock the seeded one-time row');
            for ($i=0; $i<2; $i++) {
                $proc = proc_open([PHP_BINARY,'-d','display_errors=0',"$root/contender.php",(string)$id],
                    [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$sink,'a']],$pipes);
                li_check(is_resource($proc),'start claim contender');
                $children[] = [$proc,$pipes];
                stream_set_timeout($pipes[1],8);
                li_check(fgets($pipes[1]) === "ready\n",'contender has its own connected session');
            }
            foreach ($children as [$proc,$pipes]) { fwrite($pipes[0],"go\n"); fflush($pipes[0]); }
            $db->commit();
            $outcomes = [];
            foreach ($children as [$proc,$pipes]) $outcomes[] = stream_get_contents($pipes[1]);
            sort($outcomes);
            li_check($outcomes === ['claimed','empty'] && li_secret_row($id) === null,'one consumer and one refusal');
        } finally {
            if ($db->inTransaction()) $db->rollBack();
            foreach ($children as [$proc,$pipes]) {
                fclose($pipes[0]); fclose($pipes[1]); proc_terminate($proc); proc_close($proc);
            }
        }
    });

li_case('moved or damaged one-time ciphertext never opens for another job',
    static function () use ($db,$pin,$appSecret,$owner,$account): void {
        $payload = li_test_payload($pin,'once');
        $source = li_queue($db,1,7,10,$payload,li_test_targets(),$account);
        $dest = li_seed($payload);
        $db->prepare('UPDATE lan_install_job_secrets SET job_id=? WHERE job_id=?')->execute([$dest,$source]);
        li_check(li_claim_secrets($db,li_job_row($dest),$owner,$appSecret) === null, 'ciphertext is bound to the original job');
        $damaged = li_seed($payload);
        li_leftover($damaged);
        li_check(li_claim_secrets($db,li_job_row($damaged),$owner,$appSecret) === null, 'damaged ciphertext refused');
    });

li_case('queue writes the job and the exact reviewed targets', static function () use ($db,$pin): void {
    $payload = li_test_payload($pin);
    $id = li_queue($db,1,7,10,$payload,array_reverse(li_test_targets()),null);
    $job = li_job_row($id);
    li_check((int)$job['agent_id'] === 1 && (int)$job['created_by'] === 7 && $job['status'] === 'queued'
        && $job['job_type'] === 'lan_install' && $job['delivered_via'] === 'poll' && $job['payload'] === $payload,
        'durable poll job matches reviewed content');
    li_check(!$db->inTransaction() && li_counts() === [1,2,0], 'all queue writes committed');
    foreach (li_test_targets() as $t) {
        $row = li_target_row($id,$t['ip']);
        li_check((int)$row['client_id'] === 10 && ($row['node_id'] === null ? null : (int)$row['node_id']) === ($t['node_id'] ?? null)
            && $row['mac'] === $t['mac'] && $row['host_name'] === $t['name'] && $row['state'] === 'queued'
            && $row['started_at'] === null && $row['finished_at'] === null, 'target metadata follows the IP');
    }
});

li_case('invalid one-time accounts fail before the first write', static function () use ($db,$pin,$account): void {
    $db->exec('SET @li_job_writes=0');
    $db->exec('CREATE TRIGGER li_count_job_attempts BEFORE INSERT ON jobs FOR EACH ROW SET @li_job_writes=@li_job_writes+1');
    try {
        foreach ([['username'=>''], ['username'=>'    '], ['username'=>"\u{00A0} \u{3000}"], ['username'=>"\u{0085}"],
            ['username'=>str_repeat('界',129)], ['username'=>"u\0x"], ['username'=>[]],
            ['password'=>''], ['password'=>str_repeat('x',257)], ['password'=>str_repeat('界',86)],
            ['password'=>"a\0b"], ['password'=>42]] as $change) {
            try { li_queue($db,1,7,10,li_test_payload($pin,'once'),li_test_targets(),array_replace($account,$change)); }
            catch (InvalidArgumentException) { continue; }
            throw new LiContractFailure('invalid account was accepted');
        }
        foreach (['username','password'] as $field) {
            foreach (array_merge(array_map('chr',range(0,31)),["\x7f","\xff","\xc0\xaf","\xed\xa0\x80"]) as $invalid) {
                $bad = array_replace($account,[$field=>'prefix'.$invalid.'suffix']);
                try { li_queue($db,1,7,10,li_test_payload($pin,'once'),li_test_targets(),$bad); }
                catch (InvalidArgumentException) { continue; }
                throw new LiContractFailure('invalid UTF-8 or control in one-time account accepted');
            }
        }
        li_check((int)$db->query('SELECT @li_job_writes')->fetchColumn() === 0 && li_counts() === [0,0,0],
            'invalid input did not reach the job insert');
    } finally { $db->exec('DROP TRIGGER li_count_job_attempts'); }
});

li_case('queue rejects mismatched ownership, targets, payload and account mode', static function () use ($db,$pin,$account,$ref): void {
    $targets = li_test_targets();
    $payload = li_test_payload($pin);
    $extraKey = json_encode(json_decode($payload,true) + ['unreviewed'=>true]);
    foreach ([[1,11,$payload,$targets,null], [4,20,$payload,$targets,null],
        [1,10,$payload,[$targets[0]],null], [1,10,$payload,[...$targets,['ip'=>'192.0.2.75']],null],
        [1,10,'{}',$targets,null], [1,10,$extraKey,$targets,null], [1,10,li_test_payload($pin,'once'),$targets,null],
        [1,10,li_test_payload($pin,'stored',$ref),$targets,$account], [1,10,$payload,$targets,$account]] as [$sender,$client,$wire,$list,$once]) {
        $refused = false;
        try { li_queue($db,$sender,7,$client,$wire,$list,$once); }
        catch (InvalidArgumentException) { $refused = true; }
        catch (RuntimeException $e) { if ($e instanceof PDOException) throw $e; $refused = true; }
        li_check($refused && !$db->inTransaction() && li_counts() === [0,0,0], 'invalid queue left no partial writes');
    }
});

li_case('a database refusal after the job insert rolls back all queue writes', static function () use ($db,$pin,$account): void {
    $db->exec('SET @li_secret_attempt=0');
    $db->exec("CREATE TRIGGER li_refuse_secret BEFORE INSERT ON lan_install_job_secrets FOR EACH ROW
        BEGIN
          SET @li_secret_attempt=(SELECT COUNT(*) FROM jobs WHERE id=NEW.job_id);
          SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture insert failure';
        END");
    try {
        $refused = false;
        try { li_queue($db,1,7,10,li_test_payload($pin,'once'),li_test_targets(),$account); }
        catch (RuntimeException) { $refused = true; }
        li_check($refused && (int)$db->query('SELECT @li_secret_attempt')->fetchColumn() === 1
            && !$db->inTransaction() && li_counts() === [0,0,0], 'late SQL refusal rolled everything back');
    } finally { $db->exec('DROP TRIGGER li_refuse_secret'); }
});

li_case('progress distinguishes malformed, unknown, nonrunning and illegal requests',
    static function () use ($db,$pin): void {
        $id = li_seed(li_test_payload($pin));
        $post = ['job_id'=>$id,'ip'=>'192.0.2.31','state'=>'checking'];
        $wrongType = li_test_job($db,1,'{}','running','lan_deploy');
        $otherOwner = li_test_job($db,2,li_test_payload($pin));
        $queued = li_seed(li_test_payload($pin),'queued');
        $before = li_target_row($id);
        foreach ([[[],400],[['job_id'=>0],400],[['state'=>'unknown'],400],[['reason_code'=>'unknown'],400],
            [['reason_code'=>[]],400],[['ip'=>'192.0.2.031'],400],[['ip'=>'::1'],400],
            [['job_id'=>999999],404],[['job_id'=>$wrongType],404],[['job_id'=>$otherOwner],404],
            [['ip'=>'192.0.2.99'],404],[['job_id'=>$queued],409]] as [$change,$http]) {
            $in = $change === [] ? [] : array_replace($post,$change);
            $r = li_progress_apply($db,1,$in);
            li_check(($r['http'] ?? null) === $http && ($r['ok'] ?? null) === false,'progress refusal status');
        }
        li_check(li_target_row($id) === $before,'refusals leave the row unchanged');
        $r = li_progress_apply($db,1,$post + ['unknown'=>'ignored']);
        li_check($r['http'] === 200 && $r['ok'] === true,'apply valid progress');
        $advanced = li_target_row($id);
        li_check($advanced['started_at'] !== null && $advanced['finished_at'] === null,'first move starts the target');
        li_check(li_progress_apply($db,1,array_replace($post,['state'=>'queued']))['http'] === 409,'backward move refused');
    });

li_case('state transitions match P1 and idempotent repeats preserve the entire row', static function () use ($db,$pin): void {
    $id = li_seed(li_test_payload($pin));
    $ip = '192.0.2.31';
    $seed = $db->prepare("UPDATE lan_install_targets SET state=?,reason_code=NULL,detail='original',msi_exit=NULL,cleanup='none',
        started_at=?,finished_at=? WHERE job_id=? AND ip=?");
    foreach (LI_STATES as $from) {
        $started = $from === 'queued' ? null : '2020-01-01 01:00:00';
        $finished = in_array($from,['installed','failed','skipped'],true) ? '2020-01-02 01:00:00' : null;
        foreach (LI_STATES as $to) {
            $seed->execute([$from,$started,$finished,$id,$ip]);
            $before = li_target_row($id,$ip);
            $r = li_progress_apply($db,1,['job_id'=>$id,'ip'=>$ip,'state'=>$to,'reason_code'=>'msi_exit',
                'msi_exit'=>1603,'cleanup'=>'left','detail'=>'replacement']);
            $after = li_target_row($id,$ip);
            $forward = li_state_can_move($from,$to);
            $accepted = $from === $to || $forward;
            li_check($r['ok'] === $accepted && $r['http'] === ($accepted ? 200 : 409),"transition $from to $to");
            if (!$forward) {
                li_check($after === $before,'repeat or refused move is a complete no-op');
                continue;
            }
            li_check($after['state'] === $to && $after['started_at'] !== null
                && ($started === null || $after['started_at'] === $started), 'start timestamp recorded exactly once');
            li_check(($after['finished_at'] !== null) === in_array($to,['installed','failed','skipped'],true),
                'finish timestamp only for terminal targets');
        }
    }
});

li_case('progress and final use identical exit, cleanup and redaction rules', static function () use ($db,$pin,$appSecret): void {
    $sensitive = bin2hex(random_bytes(16));
    foreach ([
        ['msi_exit'=>65535,'cleanup'=>'done','detail'=>'before password='.$sensitive],
        ['msi_exit'=>-1,'cleanup'=>'unknown','detail'=>str_repeat('界',100)],
        ['msi_exit'=>65536,'cleanup'=>null,'detail'=>'before '.mp_et_make($appSecret,1)],
        ['msi_exit'=>'1603','cleanup'=>'left','detail'=>['invalid']],
    ] as $fields) {
        $id = li_seed(li_test_payload($pin));
        $target = ['ip'=>'192.0.2.31','state'=>'failed','reason_code'=>'msi_exit'] + $fields;
        $normalized = li_parse_final(json_encode(['targets'=>[$target]]))[$target['ip']];
        $r = li_progress_apply($db,1,['job_id'=>$id] + $target);
        $row = li_target_row($id);
        li_check($r['http'] === 200 && $row['reason_code'] === $normalized['reason_code']
            && ($row['msi_exit'] === null ? null : (int)$row['msi_exit']) === $normalized['msi_exit']
            && $row['cleanup'] === $normalized['cleanup'] && $row['detail'] === $normalized['detail'],
            'same validated target result for a progress post');
        li_check(strlen($row['detail']) <= 200 && !str_contains($row['detail'],$sensitive)
            && !str_contains($row['detail'],mp_et_make($appSecret,1)), 'bounded redacted detail');
    }
});

li_case('claim-field diagnostics never reach target history', static function () use ($db,$pin): void {
    $value = bin2hex(random_bytes(16));
    $target = ['ip'=>'192.0.2.31','state'=>'failed','detail'=>'credential field "cred_pass":"'.$value.'"'];
    $id = li_seed(li_test_payload($pin));
    li_check(li_progress_apply($db,1,['job_id'=>$id] + $target)['http'] === 200
        && !str_contains((string)li_target_row($id)['detail'],$value),'progress redacts the v2 claim field');
    $id = li_seed(li_test_payload($pin),'done');
    li_finish($db,$id,json_encode(['targets'=>[$target]]));
    li_check(li_target_row($id)['state'] === 'failed' && !str_contains((string)li_target_row($id)['detail'],$value),
        'final repair redacts the same field');
});

li_case('all delivery-field labels are redacted in progress, stored results and final reconciliation',
    static function () use ($db,$pin): void {
        foreach (['cred_user','cred_pass','enroll_token'] as $label) {
            $id = li_seed(li_test_payload($pin));
            $marker = bin2hex(random_bytes(12));
            $row = ['ip'=>'192.0.2.31','state'=>'checking','detail'=>'before "'.$label.'":"'.$marker.'"'];
            $progress = li_http('lan_install_progress.php','POST',json_encode(['job_id'=>$id]+$row));
            $detail = li_target_row($id)['detail'];
            li_check($progress['http'] === 200 && str_contains($detail,'before') && !str_contains($detail,$marker),
                'progress removed the labeled value');
            $row['state'] = 'failed';
            $receipt = li_http('jobs.php','POST',json_encode(['job_id'=>$id,'status'=>'error','exit_code'=>1,
                'output'=>json_encode(['targets'=>[$row]])]));
            $saved = li_target_row($id);
            li_check($receipt['http'] === 200 && $saved['state'] === 'failed' && $saved['detail'] === $detail
                && !str_contains(li_job_row($id)['output'],$marker),'the stored result and final target used the same redaction');
        }
    });

li_case('progress HTTP accepts only bounded objects from the owning agent', static function () use ($db,$pin): void {
    $id = li_seed(li_test_payload($pin));
    $path = 'lan_install_progress.php';
    $in = ['job_id'=>$id,'ip'=>'192.0.2.31','state'=>'checking','padding'=>''];
    $body = json_encode($in);
    $cleartext = li_http($path,'POST',$body,1,false);
    li_check($cleartext['http'] === 403 && !isset($cleartext['headers']['location'])
        && ($cleartext['json']['ok'] ?? null) === false,'cleartext progress receives a JSON refusal');
    li_check(li_http($path)['http'] === 405 && li_http($path,'POST',$body,0)['http'] === 401,'method and Bearer gate');
    foreach (['', '{', 'null','1','[]','[{}]','{}',json_encode(array_replace($in,['reason_code'=>'bad'])),
        json_encode(array_replace($in,['ip'=>'192.0.2.031']))] as $bad) {
        li_check(li_http($path,'POST',$bad)['http'] === 400,'invalid JSON or fields return 400');
    }
    $in['padding'] = str_repeat('p',8192 - strlen($body));
    $atLimit = json_encode($in);
    li_check(strlen($atLimit) === 8192 && li_http($path,'POST',$atLimit.' ')['http'] === 400,'8 KiB plus one refused');
    foreach ([2,3,4] as $other) {
        li_check(li_http($path,'POST',$atLimit,$other)['http'] === 404 && li_target_row($id)['state'] === 'queued','foreign agent refused');
    }
    li_check(li_http($path,'POST',$atLimit)['http'] === 200 && li_target_row($id)['state'] === 'checking','8 KiB with unknown field accepted');
    li_check(li_http($path,'POST',$body)['http'] === 200,'repeat accepted');
    li_check(li_http($path,'POST',json_encode(array_replace($in,['state'=>'queued','padding'=>''])))['http'] === 409,'illegal state returns 409');
});

li_case('finish repairs skipped progress posts and closes every unfinished target', static function () use ($db,$pin,$appSecret): void {
    $id = li_seed(li_test_payload($pin),'done');
    li_leftover($id);
    $db->prepare("UPDATE lan_install_targets SET state='checking',started_at='2020-01-01',reason_code='budget',
        detail='old detail' WHERE job_id=? AND ip='192.0.2.32'")->execute([$id]);
    $target = ['ip'=>'192.0.2.31','state'=>'installed','reason_code'=>null,'cleanup'=>'done','msi_exit'=>0,
        'detail'=>'Finished '.mp_et_make($appSecret,1)];
    $final = json_encode(['targets'=>[$target,['ip'=>'192.0.2.99','state'=>'installed']]]);
    $jobBefore = li_job_row($id);
    li_finish($db,$id,$final);
    $repaired = li_target_row($id);
    li_check($repaired['state'] === 'installed' && $repaired['started_at'] !== null && $repaired['finished_at'] !== null
        && $repaired['cleanup'] === 'done' && (int)$repaired['msi_exit'] === 0
        && $repaired['detail'] === li_parse_final($final)['192.0.2.31']['detail'], 'missed progress reconciled with P1 normalization');
    $closed = li_target_row($id,'192.0.2.32');
    li_check($closed['state'] === 'failed' && $closed['reason_code'] === null && $closed['detail'] === 'No result was reported.'
        && $closed['started_at'] === '2020-01-01 00:00:00' && $closed['finished_at'] !== null, 'unreported target closed');
    li_check(li_job_row($id) === $jobBefore && li_counts() === [1,2,0],'result and target membership preserved, secret removed');
    li_finish($db,$id,json_encode(['targets'=>[['ip'=>$target['ip'],'state'=>'failed']]]));
    li_check(li_target_row($id) === $repaired && li_target_row($id,'192.0.2.32') === $closed,'late finals preserve both terminal rows');
});

li_case('garbage final output never throws and still closes unfinished work', static function () use ($db,$pin): void {
    foreach (['', 'broken', 'null', '{"targets":42}', str_repeat('x',65537)] as $output) {
        $id = li_seed(li_test_payload($pin),'error');
        li_leftover($id);
        li_finish($db,$id,$output);
        $s = $db->prepare("SELECT COUNT(*) FROM lan_install_targets WHERE job_id=? AND state='failed'
            AND detail='No result was reported.' AND reason_code IS NULL AND started_at IS NOT NULL AND finished_at IS NOT NULL");
        $s->execute([$id]);
        li_check((int)$s->fetchColumn() === 2 && li_secret_row($id) === null,'garbage final closed its own job targets');
    }
});

li_case('a transient reconciliation lock failure preserves the receipt and retries the target changes',
    static function () use ($db,$pin): void {
        $id = li_seed(li_test_payload($pin),'done');
        $before = li_job_row($id);
        li_leftover($id);
        $db->exec('SET @li_finish_wait=0');
        $db->exec("CREATE TRIGGER li_finish_wait BEFORE UPDATE ON lan_install_targets FOR EACH ROW
            BEGIN IF @li_finish_wait=0 THEN SET @li_finish_wait=1;
                SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=1205, MESSAGE_TEXT='fixture lock timeout'; END IF; END");
        try {
            li_finish($db,$id,json_encode(['targets'=>[['ip'=>'192.0.2.31','state'=>'installed']]]));
            li_check(li_job_row($id) === $before && li_target_row($id)['state'] === 'installed'
                && li_target_row($id,'192.0.2.32')['state'] === 'failed' && li_secret_row($id) === null,
                'only the reconciliation transaction retried');
        } finally { $db->exec('DROP TRIGGER li_finish_wait'); }
    });

li_case('the minute sweep replays a durable result after both finish attempts time out',
    static function () use ($db,$pin): void {
        $receipt = json_encode(['targets'=>[['ip'=>'192.0.2.31','state'=>'installed','detail'=>'verified']]]);
        $jobs = [];
        foreach (['done','error'] as $status) {
            $id = li_seed(li_test_payload($pin),$status);
            $db->prepare('UPDATE jobs SET output=? WHERE id=?')->execute([$receipt,$id]);
            $jobs[$id] = li_job_row($id);
        }
        $active = li_seed(li_test_payload($pin));
        $legacy = li_test_job($db,1,'{}','done','lan_deploy');
        $db->prepare("INSERT INTO lan_install_targets(job_id,client_id,ip) VALUES(?,10,'192.0.2.31')")->execute([$legacy]);
        // Client 20 kept its target after the sender moved to client 10. Only a generic close is safe.
        $moved = li_test_job($db,2,li_test_payload($pin),'done');
        $db->prepare('UPDATE jobs SET output=? WHERE id=?')->execute([$receipt,$moved]);
        $db->prepare("INSERT INTO lan_install_targets(job_id,client_id,ip) VALUES(?,20,'192.0.2.31')")->execute([$moved]);
        $db->exec("CREATE TRIGGER li_finish_locked BEFORE UPDATE ON lan_install_targets FOR EACH ROW
            BEGIN SET @li_finish_tries=COALESCE(@li_finish_tries,0)+1;
                SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO=1205, MESSAGE_TEXT='fixture lock timeout'; END");
        try {
            foreach ($jobs as $id=>$job) {
                $db->exec('SET @li_finish_tries=0');
                li_finish($db,$id,$receipt);
                li_check((int)$db->query('SELECT @li_finish_tries')->fetchColumn() === 2
                    && li_job_row($id) === $job && li_target_row($id)['state'] === 'queued', 'two failed tries kept the receipt');
            }
        } finally { $db->exec('DROP TRIGGER li_finish_locked'); }
        tenant_unbind(); // The installed cron calls the sweep after its per-tenant loop.
        try { li_sweep($db,time()); } finally { tenant_bind(1); }
        foreach ($jobs as $id=>$job) {
            $reported = li_target_row($id);
            $missing = li_target_row($id,'192.0.2.32');
            li_check(li_job_row($id) === $job && $reported['state'] === 'installed' && $reported['detail'] === 'verified'
                && $missing['state'] === 'failed' && $missing['reason_code'] === null
                && $missing['detail'] === 'No result was reported.' && $missing['finished_at'] !== null,
                'replayed reported success and closed the missing target');
        }
        li_check(li_target_row($active)['state'] === 'queued' && li_target_row($legacy)['state'] === 'queued',
            'sweep leaves active installs and other job types alone');
        li_check(li_target_row($moved)['state'] === 'failed' && li_target_row($moved)['detail'] === 'No result was reported.',
            'the new owner cannot attribute success to the previous client');
    });

li_case('only an accepted owner result reconciles while preserving the result receipt', static function () use ($db,$pin,$appSecret): void {
    $id = li_seed(li_test_payload($pin));
    $secret = bin2hex(random_bytes(16));
    $token = mp_et_make($appSecret,1);
    $output = json_encode(['targets'=>[['ip'=>'192.0.2.31','state'=>'installed','detail'=>'cred_pass='.$secret]],
        'unrecognized'=>$token]);
    $result = json_encode(['job_id'=>$id,'status'=>'done','exit_code'=>0,'output'=>$output]);
    li_check(li_http('jobs.php','POST',$result,2)['http'] === 404 && li_target_row($id)['state'] === 'queued',
        'foreign result cannot reach finish');
    $reply = li_http('jobs.php','POST',$result);
    $job = li_job_row($id);
    li_check($reply['http'] === 200 && $reply['json'] === ['ok'=>true] && $job['status'] === 'done'
        && (int)$job['exit_code'] === 0 && $job['finished_at'] !== null,'original result receipt succeeds');
    li_check(li_target_row($id)['state'] === 'installed' && li_target_row($id,'192.0.2.32')['state'] === 'failed',
        'owner result reaches target reconciliation');
    li_check(!str_contains((string)$job['output'],$secret) && !str_contains((string)$job['output'],$token),
        'untrusted result contains no raw credential or enrollment value in job output');
    $legacy = li_test_job($db,1,'{}','running','lan_deploy');
    $db->prepare("INSERT INTO lan_install_targets(job_id,client_id,ip) VALUES(?,10,'192.0.2.31')")->execute([$legacy]);
    $old = json_encode(['job_id'=>$legacy,'status'=>'done','exit_code'=>0,'output'=>'ordinary legacy output']);
    li_check(li_http('jobs.php','POST',$old)['http'] === 200 && li_job_row($legacy)['output'] === 'ordinary legacy output'
        && li_target_row($legacy)['state'] === 'queued','legacy result bypasses finish');
});

li_case('package authorization checks the owner before status and all four pin fields', static function () use ($db,$pin): void {
    $id = li_seed(li_test_payload($pin));
    $wrong = li_test_job($db,1,'{}','running','lan_deploy');
    $other = li_test_job($db,2,li_test_payload($pin),'queued');
    $before = li_job_row($id);
    foreach ([999999,$wrong,$other] as $foreign) {
        li_check(li_package_authorize($db,1,$foreign,null)['http'] === 404,'missing, wrong type and foreign jobs return 404');
    }
    foreach (['queued','done','expired','error'] as $status) {
        $closed = li_seed(li_test_payload($pin),$status);
        li_check(li_package_authorize($db,1,$closed,null)['http'] === 403,'owned nonrunning job returns 403');
    }
    foreach (['catalog_sha256'=>str_repeat('0',64),'sha256'=>str_repeat('1',64),'bytes'=>$pin['bytes']+1,'version'=>'1.30.1'] as $key=>$value) {
        $drift = array_replace($pin,[$key=>$value]);
        li_check(li_package_authorize($db,1,$id,$drift)['http'] === 410,"package drift in $key");
    }
    li_check(li_package_authorize($db,1,$id,null)['http'] === 410,'absent publication');
    $malformed = li_seed('{}');
    li_check(li_package_authorize($db,1,$malformed,$pin)['http'] === 410,'no stored pin');
    $ok = li_package_authorize($db,1,$id,array_reverse($pin,true));
    li_check($ok['http'] === 200 && $ok['pin'] == $pin && li_job_row($id) === $before,'matching publication, read only');
});

li_case('package HTTP serves only the verified handle for a canonical owned job', static function () use ($db,$pin,$root,$catalog): void {
    $id = li_seed(li_test_payload($pin));
    $path = 'lan_install_package.php?job=';
    $before = li_job_row($id);
    $cleartext = li_http($path.$id,'GET',null,1,false);
    li_check($cleartext['http'] === 403 && !isset($cleartext['headers']['location'])
        && ($cleartext['json']['ok'] ?? null) === false,'cleartext package request receives a JSON refusal');
    li_check(li_http($path.$id,'POST','{}')['http'] === 405 && li_http($path.$id,'GET',null,0)['http'] === 401,'HTTP method and Bearer gates');
    foreach (['','0','0'.$id,'-1','%2B1','1.0','1e0','1%20',str_repeat('9',30)] as $bad) {
        li_check(li_http($path.$bad)['http'] === 400,'noncanonical job refused');
    }
    li_check(li_http('lan_install_package.php?job%5B%5D=1')['http'] === 400,'array job refused');
    $missing = li_http($path.'999999');
    $wrongType = li_test_job($db,1,'{}','running','lan_deploy');
    $wrong = li_http($path.$wrongType);
    foreach ([2,3,4] as $other) {
        $denied = li_http($path.$id,'GET',null,$other);
        li_check($denied['http'] === 404 && $missing['http'] === 404 && $wrong['http'] === 404
            && $denied['wire'] === $missing['wire'] && $denied['wire'] === $wrong['wire'],'indistinguishable HTTP 404s');
    }
    $queued = li_seed(li_test_payload($pin),'queued');
    li_check(li_http($path.$queued)['http'] === 403,'owned queued package refused');
    $reply = li_http($path.$id.'&path=ignored&catalog=ignored&version=ignored');
    $headers = $reply['headers'];
    li_check($reply['http'] === 200 && $reply['wire'] === "core\0MSI\xff" && hash('sha256',$reply['wire']) === $pin['sha256'],
        'canonical job selects only its verified MSI');
    li_check(($headers['content-type'] ?? '') === 'application/octet-stream'
        && ($headers['content-length'] ?? '') === (string)$pin['bytes'] && ($headers['cache-control'] ?? '') === 'no-store'
        && ($headers['x-content-type-options'] ?? '') === 'nosniff','binary response headers');
    $file = "$root/installers/packages/{$catalog['source_commit']}/core/agent-template-core.msi";
    $original = file_get_contents($file);
    try {
        core_test_put($file,$original.'changed');
        li_check(li_http($path.$id)['http'] === 410,'changed publication refused');
    } finally { core_test_put($file,$original); }
    li_check(li_job_row($id) === $before,'package reads never update the job');
});

li_case('package HTTP streams multiple chunks and treats a repinned malformed catalog as gone',
    static function () use ($root,$catalog,$delivery): void {
        $artifact = "$root/installers/packages/{$catalog['source_commit']}/core/agent-template-core.msi";
        $original = file_get_contents($artifact);
        $publish = static function (array $candidate) use ($root,$delivery): array {
            $digest = core_test_pin($root,$candidate);
            core_test_put("$root/core-pin",$digest);
            return array_replace($delivery,['core_catalog_sha256'=>$digest]);
        };
        try {
            $bytes = str_repeat("synthetic\0MSI\xff",15000);
            core_test_put($artifact,$bytes);
            $candidate = $catalog;
            $candidate['packages']['core']['bytes'] = strlen($bytes);
            $candidate['packages']['core']['sha256'] = hash('sha256',$bytes);
            $pin = li_package_pin($root,$publish($candidate));
            $size = strlen($bytes);
            li_check($size > 2*65536 && ($pin['bytes'] ?? null) === $size && $pin['sha256'] === hash('sha256',$bytes),
                'verify a multi-chunk test package');
            $id = li_seed(li_test_payload($pin));
            $reply = li_http('lan_install_package.php?job='.$id);
            li_check($reply['http'] === 200,'multi-chunk GET returned HTTP '.$reply['http']);
            li_check(($reply['headers']['content-length'] ?? null) === (string)$size,'multi-chunk Content-Length matches the pin');
            li_check($reply['wire'] === $bytes,'multi-chunk body mismatch, received '.strlen($reply['wire']).' of '.$size.' bytes');
            unset($candidate['versions']['agent']);
            $publish($candidate);
            $reply = li_http('lan_install_package.php?job='.$id);
            li_check($reply['http'] === 410 && $reply['wire'] === '{"ok":false}', 'malformed catalog gives only the JSON refusal');
        } finally {
            core_test_put($artifact,$original);
            $restored = $publish($catalog);
            li_check($restored === $delivery,'original synthetic publication restored');
        }
    });

li_case('sweep expires stale active and finished secrets only, and can be retried', static function () use ($db,$pin): void {
    $now = 1800000000;
    $keep = [];
    foreach ([['queued',7200,true],['running',0,true],['queued',7201,false],['running',7201,false],
        ['done',0,false],['error',0,false],['expired',0,false]] as [$status,$age,$retain]) {
        $id = li_seed(li_test_payload($pin,'once'),$status);
        li_leftover($id);
        $db->prepare('UPDATE lan_install_job_secrets SET created_at=? WHERE job_id=?')
            ->execute([gmdate('Y-m-d H:i:s',$now-$age),$id]);
        if ($retain) $keep[] = $id;
    }
    // An ordinary job deletion cascades. Seed one otherwise unreachable orphan in this scratch session.
    $db->exec('SET SESSION foreign_key_checks=0');
    try {
        $db->prepare("INSERT INTO lan_install_job_secrets(job_id,username,secret_enc,created_at) VALUES(4294967295,'fixture',X'00',?)")
            ->execute([gmdate('Y-m-d H:i:s',$now)]);
    } finally { $db->exec('SET SESSION foreign_key_checks=1'); }
    try {
        li_check(li_sweep($db,$now) === 6 && li_sweep($db,$now) === 0
            && li_secret_row(4294967295) === null,'sweep deletes the orphan and retries without changes');
    } finally {
        // A RED implementation can leave the synthetic orphan behind despite the FK being enabled again.
        $db->exec('DELETE FROM lan_install_job_secrets WHERE job_id=4294967295');
    }
    $ids = $db->query('SELECT job_id FROM lan_install_job_secrets ORDER BY job_id')->fetchAll(PDO::FETCH_COLUMN);
    li_check(array_map('intval',$ids) === $keep && li_counts() === [7,14,2],'only eligible secret rows removed');
});

foreach (['-08:00','+05:30'] as $zone) {
    li_case("queue, sweep and claim share UTC in session $zone", static function () use ($db,$pin,$owner,$account,$appSecret,$zone): void {
        $now = 1800000000;
        $prior = $db->query('SELECT @@session.time_zone')->fetchColumn();
        $setZone = $db->prepare('SET SESSION time_zone=?');
        $setZone->execute([$zone]);
        try {
            $db->exec('SET timestamp='.$now);
            $payload = li_test_payload($pin,'once');
            $run = $db->prepare("UPDATE jobs SET status='running' WHERE id=?");
            foreach ([0,7200,7201] as $age) {
                $id = li_queue($db,1,7,10,$payload,li_test_targets(),$account);
                li_check(li_secret_row($id)['created_at'] === gmdate('Y-m-d H:i:s',$now), 'queue wrote a UTC timestamp');
                $removed = li_sweep($db,$now+$age);
                $run->execute([$id]);
                $fields = li_claim_secrets($db,li_job_row($id),$owner,$appSecret);
                if ($age <= 7200) {
                    li_check($removed === 0 && ($fields['cred_user'] ?? null) === $account['username']
                        && ($fields['cred_pass'] ?? null) === $account['password'], 'fresh and exactly two-hour-old accounts can be claimed');
                } else { li_check($removed === 1 && $fields === null, 'one second past the boundary expires the account'); }
                li_check(li_secret_row($id) === null, 'account consumed or expired');
            }
        } finally { $db->exec('SET timestamp=DEFAULT'); $setZone->execute([$prior]); }
    });
}

li_case('the installed minute cron completes its own tick when the sweep fails and retries next tick',
    static function () use ($db,$pin,$root,$sink): void {
        $old = li_seed(li_test_payload($pin,'once'),'done');
        li_leftover($old);
        $tick = static function () use ($db,$root,$sink): void {
            $proc = proc_open([PHP_BINARY,'-d','display_errors=0',"$root/cron/script_run_reconcile.php"],
                [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$sink,'a']],$pipes);
            li_check(is_resource($proc),'start existing cron');
            fclose($pipes[0]); $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
            $code = proc_close($proc);
            $prefix = 'script_run_reconcile ';
            $counts = str_starts_with($out,$prefix) ? json_decode(substr($out,strlen($prefix)),true) : null;
            li_check($code === 0 && ($counts['internal_error'] ?? null) === 0,'the cron completed its own reconciliation');
            $heartbeats = $db->query('SELECT job_name,last_exit FROM cron_heartbeats')->fetchAll();
            li_check($heartbeats === [['job_name'=>'script_run_reconcile','last_exit'=>'ok']],'only the established heartbeat');
        };
        $db->exec("CREATE TRIGGER li_refuse_sweep BEFORE DELETE ON lan_install_job_secrets FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture sweep failure'");
        try {
            $tick();
            li_check(li_secret_row($old) !== null,'failed cleanup remains eligible for retry');
        } finally { $db->exec('DROP TRIGGER li_refuse_sweep'); }
        $tick();
        li_check(li_secret_row($old) === null,'the same cron removes the eligible secret on retry');
    });

exit($failed === 0 ? 0 : 1);
