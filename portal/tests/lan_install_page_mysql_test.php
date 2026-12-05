<?php
/** P3 portal contracts on disposable MySQL. The fixture never starts a sender or claims a job. */
declare(strict_types=1);
require_once __DIR__ . '/lan_install_page_test_support.php';
require_once __DIR__ . '/agent_update_core_fixture.php';
require_once __DIR__ . '/lan_install_mysql_fixture.php';
require_once __DIR__ . '/lan_install_page_http_fixture.php';

function p3_boot(string $root): void
{
    global $CONFIG;
    require_once "$root/lib/render.php"; // supplies the same online check used by network.php
    require_once "$root/lib/lan.php";
    require_once "$root/lib/lan_deploy.php";
    require_once "$root/lib/jobs.php";
    require_once "$root/lib/lan_install_page.php";
    tenant_bind(1);
}

if (($argv[1] ?? '') === '--confirm-worker') {
    p3_boot($argv[2]);
    $input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    echo (int)db()->query('SELECT CONNECTION_ID()')->fetchColumn(), "\n";
    fflush(STDOUT);
    $result = lan_install_confirm($input, ['id' => 7, 'role' => 'admin']);
    echo ($result['flash'][0] ?? 'unexpected'), "\n"; // no request, token, message or result dump
    exit;
}

$host = (string)getenv('MILEPOST_TEST_DB_HOST');
$dbUser = (string)getenv('MILEPOST_TEST_DB_USER');
if ($host === '' || $dbUser === '' || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D', (string)getenv('MILEPOST_TEST_DB_NAME'))) exit(2);
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$dbPass = (string)getenv('MILEPOST_TEST_DB_PASS');
$schema = 'milepost_lan_page_test_' . bin2hex(random_bytes(6));
$control = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$control->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
register_shutdown_function(static function () use ($control, $schema): void {
    $control->exec("DROP DATABASE `$schema`");
});
$root = core_test_root();
mkdir("$root/lib", 0700);
foreach (glob(__DIR__ . '/../lib/*.php') as $file) p3_check(copy($file, "$root/lib/" . basename($file)), 'copy portal library');
$catalog = core_test_catalog($root);
$delivery = core_test_policy() + ['mode' => 'immutable', 'core_catalog_sha256' => core_test_pin($root, $catalog)];
$config = ['db' => ['host' => $host, 'port' => $port, 'name' => $schema, 'user' => $dbUser, 'pass' => $dbPass, 'charset' => 'utf8mb4'],
    'tenancy' => ['mode' => 'pool'], 'base_url' => 'https://fixture.invalid///', 'app_secret' => bin2hex(random_bytes(32)),
    'lan_deploy' => ['enabled' => true, 'method' => 'auto'], 'installer_delivery' => $delivery];
core_test_put("$root/config/config.php", '<?php return ' . var_export($config, true) . ';');
p3_boot($root);
$pdo = db();
li_test_schema($pdo);
foreach (['clients', 'users', 'audit_log'] as $table) $pdo->exec("ALTER TABLE $table ADD tenant_id INT UNSIGNED DEFAULT 1");
$pdo->exec('ALTER TABLE agents ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1, ADD capabilities_json JSON');
$pdo->exec("ALTER TABLE jobs ADD queued_at DATETIME, ADD delivered_via VARCHAR(16) NOT NULL DEFAULT 'poll'");
$pdo->exec("INSERT INTO tenants(id,slug,name) VALUES (1,'8west','Fixture A'),(2,'other','Fixture B')");
$pdo->exec("INSERT INTO clients(id,tenant_id,name) VALUES (10,1,'Office'),(11,1,'Workshop'),(20,2,'Remote Office')");
$pdo->exec("INSERT INTO users(id,username,password_hash) VALUES (7,'fixture-a','unused'),(8,'fixture-b','unused')");
$pdo->exec("INSERT INTO users(id,username,password_hash,role) VALUES (9,'fixture-tech','unused','tech')");
$pdo->exec("INSERT INTO enrollment_keys(id,client_id,label,site,key_value,is_active,expires_at) VALUES
    (1,10,'Office setup','West',REPEAT('a',64),1,NULL),(2,10,'Other setup','East',REPEAT('b',64),1,NULL),
    (3,11,'Workshop','',REPEAT('c',64),1,NULL),(4,20,'Remote','',REPEAT('d',64),1,NULL),
    (5,10,'Inactive','',REPEAT('e',64),0,NULL),(6,10,'Expired','',REPEAT('f',64),1,'2000-01-01')");
$agent = $pdo->prepare("INSERT INTO agents(id,tenant_id,client_id,agent_uid,auth_token_hash,hostname,os_name,
    agent_version,capabilities_json,local_ip,last_seen_at) VALUES (?,?,?,?,?,?,'Windows 11','1.30.0',?,?,UTC_TIMESTAMP())");
foreach ([[1,1,10,'192.0.2.1',true], [2,1,10,'192.0.2.2',false], [3,1,11,'192.0.2.1',true],
    [4,2,20,'192.0.2.1',true], [5,1,10,'198.51.100.1',false], [6,1,10,'198.51.100.2',true]] as [$id,$tenant,$client,$ip,$new]) {
    $agent->execute([$id,$tenant,$client,sprintf('00000000-0000-4000-8000-%012d',$id),hash('sha256',"fixture-$id"),
        "Office sender $id",json_encode(['lan_scan',$new ? 'lan_agent_install_v2' : 'lan_agent_install']),$ip]);
}
$pdo->exec('UPDATE agents SET last_seen_at=NULL WHERE id=6');
$insertNode = $pdo->prepare('INSERT INTO lan_nodes(id,client_id,agent_id,ip,mac,hostname,os_guess,is_online,matched_agent_id)
    VALUES (?,?,?,?,?,?,?,?,?)');
foreach (range(31,63) as $id) $insertNode->execute([$id,10,1,"192.0.2.$id","02:00:00:00:00:$id","Office PC $id",'windows',1,null]);
foreach ([[101,11,3,'192.0.2.31','windows',1,null], [102,20,4,'192.0.2.31','windows',1,null],
    [103,10,1,'192.0.2.103','windows',0,null], [104,10,1,'192.0.2.104','linux',1,null],
    [105,10,1,'192.0.2.105','windows',1,1], [106,10,5,'198.51.100.31','windows',1,null],
    [107,10,1,'203.0.113.31','windows',1,null]] as [$id,$client,$reporter,$ip,$os,$online,$matched]) {
    $insertNode->execute([$id,$client,$reporter,$ip,'',"Other PC $id",$os,$online,$matched]);
}
$stored = ld_cred_add($pdo, 10, 'Office support', 'FIXTURE\office', bin2hex(random_bytes(20)), 7);
$alternateAccount = ld_cred_add($pdo, 10, 'Weekend support', 'FIXTURE\weekend', bin2hex(random_bytes(20)), 7);
$otherAccount = ld_cred_add($pdo, 11, 'Workshop support', 'FIXTURE\workshop', bin2hex(random_bytes(20)), 7);
tenant_unbind();
tenant_bind(2);
$foreignAccount = ld_cred_add($pdo, 20, 'Remote support', 'FIXTURE\remote', bin2hex(random_bytes(20)), 7);
tenant_unbind();
tenant_bind(1);
$actor = ['id' => 7, 'role' => 'admin'];
$post = ['client' => '10', 'client_id' => '10', 's24' => '192.0.2', 'node_ids' => ['31','32'],
    'deployment_id' => '1', 'account' => 'machine'];
$private = ['once_username' => 'fixture-user-' . bin2hex(random_bytes(6)), 'once_password' => 'fixture-' . bin2hex(random_bytes(24))];
$pin = li_package_pin($root, $delivery);
p3_check($pin !== null, 'synthetic package is ready');

function p3_history(): array
{
    $rows = [];
    foreach (['jobs'=>'id', 'lan_install_targets'=>'id', 'lan_install_job_secrets'=>'job_id', 'audit_log'=>'id'] as $table => $key) {
        $rows[$table] = db()->query("SELECT * FROM $table ORDER BY $key")->fetchAll();
    }
    return $rows;
}

function p3_clean_history(): void
{
    db()->exec('DELETE FROM jobs'); // target and secret FKs cascade in this scratch schema
    db()->exec('DELETE FROM audit_log');
}

function p3_public(mixed $value): void
{
    global $private;
    $wire = serialize($value);
    foreach ($private as $marker) p3_check(!str_contains($wire, $marker), 'private account absent from public result');
    p3_check(!str_contains($wire,str_repeat('a',64)), 'enrollment key absent from public result');
}

function p3_error(array $result): string
{
    p3_public($result);
    p3_check(array_keys($result) === ['flash'] && ($result['flash'][0] ?? null) === 'err'
        && is_string($result['flash'][1] ?? null) && trim($result['flash'][1]) !== ''
        && !str_contains($result['flash'][1], "\n"), 'one error flash, no review');
    return $result['flash'][1];
}

function p3_view(array $result, bool $notice = false): array
{
    p3_public($result);
    p3_check(array_keys($result) === ['view'] && !empty($result['view']['token']), 'one review view with a token');
    $view = $result['view'];
    p3_check($notice === (trim((string)($view['notice'] ?? '')) !== ''), 'review notice matches the outcome');
    p3_public(lan_install_review_html($view, 'fixture-csrf'));
    return $view;
}

function p3_review(array $fields, ?array $user = null): array
{
    global $actor;
    $before = p3_history();
    $view = p3_view(lan_install_review($fields, $user ?? $actor));
    p3_check(p3_history() === $before, 'review writes nothing');
    return $view;
}

function p3_facts(array $fields, array $user, array $pin): array
{
    $parts = explode(':', $fields['account'], 2);
    return ['client_id' => $fields['client_id'], 's24' => $fields['s24'], 'node_ids' => $fields['node_ids'],
        'deployment_id' => $fields['deployment_id'], 'user_id' => $user['id'], 'package_sha256' => $pin['sha256'],
        'account' => ['mode' => $parts[0], 'cred_ref' => isset($parts[1]) ? (int)$parts[1] : null]];
}

p3_case('admin check precedes tenant lookup', static function () use ($post): void {
    tenant_unbind();
    try {
        foreach (['lan_install_review','lan_install_confirm'] as $action) p3_error($action($post, ['id'=>7,'role'=>'tech']));
    } finally { tenant_bind(1); }
});

p3_case('valid selection resolves current identities and signs exactly the reviewed facts', static function () use ($actor,$post,$pin): void {
    $fields = ['node_ids' => ['32','31','32'], 'targets'=>['203.0.113.200'], 'agent_id'=>'4',
        'payload'=>'unreviewed bytes', 'package_sha256'=>str_repeat('0',64)] + $post;
    $view = p3_review($fields);
    $ids = array_map('intval', array_column($view['nodes'], 'id'));
    sort($ids);
    p3_check($ids === [31,32] && (int)$view['sender']['id'] === 1 && $view['sender']['hostname'] === 'Office sender 1'
        && $view['deployment']['label'] === 'Office setup' && $view['deployment']['site'] === 'West'
        && $view['version'] === $pin['version'], 'reviewed selection, sending computer, setup and package');
    foreach ($view['nodes'] as $row) {
        $id = (int)$row['id'];
        p3_check($row['hostname'] === "Office PC $id" && $row['ip'] === "192.0.2.$id" && $row['mac'] === "02:00:00:00:00:$id",
            'current name, IP and MAC from the owning client');
    }
    p3_check(li_review_verify(li_review_subkey(cfg('app_secret')), $view['token'], p3_facts($fields,$actor,$pin), time()),
        'review token uses exactly the P1 facts and the live package');
    p3_check(count(p3_review(['node_ids' => range(31,62)] + $post)['nodes']) === 32, '32 distinct targets are accepted');
});

p3_case('last-seen name and MAC stay inside the client and tenant', static function () use ($pdo): void {
    $details = lan_install_node_details($pdo,1,10,[31,101,102]);
    p3_check(count($details) === 1 && $details[31]['hostname'] === 'Office PC 31' && $details[31]['mac'] === '02:00:00:00:00:31'
        && lan_install_node_details($pdo,1,20,[102]) === [], 'the identity read cannot add foreign computer details to a valid selection');
});

$invalid = [
    'no client' => ['client_id'=>'0'], 'foreign client' => ['client_id'=>'20'], 'missing client' => ['client_id'=>'9999'],
    'bad subnet syntax' => ['s24'=>'192.0.2.0/24'], 'invalid octet' => ['s24'=>'192.0.256'],
    'empty selection' => ['node_ids'=>[]], 'scalar selection' => ['node_ids'=>'31'], 'zero ID' => ['node_ids'=>['0']],
    'signed ID' => ['node_ids'=>['+31']], 'leading zero ID' => ['node_ids'=>['031']], 'nested ID' => ['node_ids'=>[[31]]],
    'unknown ID' => ['node_ids'=>['31','9999']], 'other client node' => ['node_ids'=>['31','101']],
    'other tenant node' => ['node_ids'=>['31','102']], 'offline node' => ['node_ids'=>['31','103']],
    'non-Windows node' => ['node_ids'=>['31','104']], 'managed node' => ['node_ids'=>['31','105']],
    'out-of-subnet node' => ['node_ids'=>['31','106']], '33 distinct IDs' => ['node_ids'=>range(31,63)],
    'other client deployment' => ['deployment_id'=>'3'], 'other tenant deployment' => ['deployment_id'=>'4'],
    'inactive deployment' => ['deployment_id'=>'5'], 'expired deployment' => ['deployment_id'=>'6'],
    'unknown account' => ['account'=>'anything'], 'noncanonical account ID' => ['account'=>'stored:01'],
    'other client account' => ['account'=>"stored:$otherAccount"], 'other tenant account' => ['account'=>"stored:$foreignAccount"],
    'no v2 sender' => ['s24'=>'203.0.113','node_ids'=>['107']],
];
foreach ($invalid as $name => $change) {
    p3_case("review and confirm refuse / $name", static function () use ($name,$change,$post,$actor,$private): void {
        $before = p3_history();
        $fields = $change + $post;
        $message = p3_error(lan_install_review($fields, $actor));
        if (in_array($name, ['unknown ID','other client node','other tenant node','offline node','non-Windows node','managed node','out-of-subnet node'],true)) {
            p3_check($message === p3_error(lan_install_review(['node_ids'=>['9999']] + $post,$actor)),
                'one indistinguishable selection error');
        }
        p3_check($message === p3_error(lan_install_confirm($private + ['token'=>'untrusted'] + $fields,$actor)),
            'confirm validates again before testing the token');
        p3_check(p3_history() === $before, 'invalid requests write nothing');
    });
}

p3_case('review chooses the first invalid part of a request in the documented order', static function () use ($post,$actor,$pdo): void {
    global $CONFIG;
    $before = p3_history();
    $saved = $CONFIG['installer_delivery'];
    $bad = ['client_id'=>'20','s24'=>'broken','node_ids'=>['9999'],'deployment_id'=>'4','account'=>'unknown'];
    try {
        $CONFIG['installer_delivery'] = [];
        foreach ($bad as $key=>$value) {
            $message = p3_error(lan_install_review($bad + $post,$actor));
            p3_check($message === p3_error(lan_install_review([$key=>$value] + $post,$actor)), 'earlier invalid field wins');
            unset($bad[$key]);
        }
        $pdo->exec("UPDATE agents SET last_seen_at=NULL WHERE id=1");
        $message = p3_error(lan_install_review($post,$actor));
        p3_check($message === li_not_ready(null,cfg('app_secret'),'https://fixture.invalid'), 'package readiness precedes sender lookup');
    } finally {
        $CONFIG['installer_delivery'] = $saved;
        $pdo->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id=1');
    }
    p3_check(p3_history() === $before, 'validation produces no writes');
});

p3_case('unavailable package, signing key or base address refuses review and confirm', static function () use ($post,$actor): void {
    global $CONFIG;
    $before = p3_history();
    foreach (['installer_delivery'=>[], 'base_url'=>'http://fixture.invalid', 'app_secret'=>''] as $key=>$bad) {
        $saved = $CONFIG[$key];
        $token = p3_review($post)['token'];
        try {
            $CONFIG[$key] = $bad;
            p3_error(lan_install_review($post,$actor));
            p3_error(lan_install_confirm(['token'=>$token] + $post,$actor));
        } finally { $CONFIG[$key] = $saved; }
    }
    p3_check(p3_history() === $before, 'unavailable delivery writes nothing');
});

p3_case('losing eligibility after a valid review refuses the entire confirm', static function () use ($pdo,$actor,$post,$private): void {
    $token = p3_review($post)['token'];
    $before = p3_history();
    $pdo->exec('UPDATE lan_nodes SET is_online=0 WHERE id=32');
    try { p3_error(lan_install_confirm($private + ['token'=>$token] + $post,$actor)); }
    finally { $pdo->exec('UPDATE lan_nodes SET is_online=1 WHERE id=32'); }
    p3_check(p3_history() === $before, 'no partial job');
});

foreach (['machine','stored','once'] as $mode) {
    p3_case("confirmed $mode account", static function () use ($mode,$post,$actor,$private,$stored,$pin): void {
        p3_clean_history();
        $choice = $mode === 'stored' ? "stored:$stored" : $mode;
        $fields = ['account'=>$choice, 'node_ids'=>['32','31','32']] + $post;
        $view = p3_review($fields);
        $reply = lan_install_confirm(['token'=>$view['token']] + $fields + $private, $actor);
        p3_public($reply);
        p3_check(($reply['flash'][0] ?? '') === 'ok' && str_contains($reply['flash'][1], 'Office sender 1'), 'flash names the sender');
        $all = p3_history();
        p3_check(count($all['jobs']) === 1 && count($all['lan_install_targets']) === 2 && count($all['audit_log']) === 1
            && count($all['lan_install_job_secrets']) === (int)($mode === 'once'), 'exactly one complete queue operation');
        $job = $all['jobs'][0];
        $id = (int)$job['id'];
        p3_check((int)$job['agent_id'] === 1 && (int)$job['created_by'] === 7 && $job['status'] === 'queued'
            && $job['job_type'] === 'lan_install', 'the reviewed sender and user own the job');
        $data = li_decode_payload($job['payload']);
        p3_check($data !== null && $data['package'] === $pin && $data['deployment_id'] === 1
            && $data['base_url'] === 'https://fixture.invalid' && $data['account'] === p3_facts($fields,$actor,$pin)['account'],
            'job contains the approved P1 payload, trimmed configured URL and account reference only');
        $wire = array_column($data['targets'], null, 'ip');
        $ids = [];
        foreach ($all['lan_install_targets'] as $row) {
            $node = (int)$row['node_id'];
            $ids[] = $node;
            p3_check((int)$row['job_id'] === $id && (int)$row['client_id'] === 10 && $row['ip'] === "192.0.2.$node"
                && $row['state'] === 'queued' && $wire[$row['ip']] === ['ip'=>$row['ip'],'mac'=>"02:00:00:00:00:$node",'name'=>"Office PC $node"],
                'each selected ID and its current identity are attached to this job');
        }
        sort($ids);
        p3_check($ids === [31,32], 'no duplicate or substituted targets');
        $audit = $all['audit_log'][0];
        $label = ['machine'=>'computer account','stored'=>'Office support','once'=>'one-time'][$mode];
        p3_check((int)$audit['tenant_id'] === 1 && (int)$audit['agent_id'] === 1 && (int)$audit['user_id'] === 7
            && $audit['action'] === 'lan_install' && $audit['detail'] === "targets=2 nodes=31,32 dep=1 account=$label job#$id",
            'exact audit detail and attribution');
        p3_public([$view, $reply, $job, $audit, $all['lan_install_targets'], $_SESSION ?? []]);
        if ($mode === 'once') {
            $secret = $all['lan_install_job_secrets'][0];
            $opened = json_decode((string)ld_decrypt($secret['secret_enc']), true);
            p3_check((int)$secret['job_id'] === $id && $secret['username'] === $private['once_username']
                && !str_contains($secret['secret_enc'], $private['once_password'])
                && ($opened['job_id'] ?? null) === $id && ($opened['password_b64'] ?? '') === base64_encode($private['once_password']),
                'only the job-bound sealed account round-trips');
        }
        $jobView = lan_install_job_targets(db(),1,$id);
        $accounts = lan_install_accounts(db(),1);
        $fragments = [lan_install_review_html($view,'fixture'), lan_install_progress_html($jobView,time()),
            lan_install_accounts_html([['id'=>10,'name'=>'Office']],$accounts,'fixture',10),
            lan_install_pick_html(['path'=>'v2','sender'=>$view['sender']],'pick',10,'192.0.2',[$view['deployment']],$accounts[10],'fixture',10,true)];
        foreach ($view['nodes'] as $node) $fragments[] = lan_install_checkbox_html('pick',$node);
        foreach ($jobView['targets'] as $row) $fragments[] = lan_install_chip_html(lan_install_target_status($row,null,time()));
        p3_public($fragments);
    });
}

foreach (['selection','deployment','account','stored account ID','package','user','expired','tampered'] as $change) {
    p3_case("fresh review after $change", static function () use ($change,$post,$actor,$private,$pin,$root,$delivery,$catalog,$stored,$alternateAccount): void {
        global $CONFIG;
        p3_clean_history();
        $fields = ['account'=>$change === 'stored account ID' ? "stored:$stored" : 'once'] + $post;
        $now = 1800000000;
        $result = lan_install_page_request(db(), $fields, $actor, false, $now);
        $old = p3_view($result)['token'];
        $user = $actor;
        $currentPin = $pin;
        $token = $old;
        $now += 1;
        try {
            switch ($change) {
                case 'selection': $fields['node_ids'] = ['32']; break;
                case 'deployment': $fields['deployment_id'] = '2'; break;
                case 'account': $fields['account'] = 'machine'; break;
                case 'stored account ID': $fields['account'] = "stored:$alternateAccount"; break;
                case 'user': $user['id'] = 8; break;
                case 'expired': $now += 599; break;
                case 'tampered': $token = substr($old, 0, -1) . (str_ends_with($old, 'a') ? 'b' : 'a'); break;
                case 'package':
                    $next = $catalog;
                    $bytes = 'second synthetic core';
                    $core = &$next['packages']['core'];
                    $core['bytes'] = strlen($bytes);
                    $core['sha256'] = hash('sha256', $bytes);
                    core_test_put("$root/installers/packages/{$next['source_commit']}/core/{$core['filename']}", $bytes);
                    $CONFIG['installer_delivery']['core_catalog_sha256'] = core_test_pin($root, $next);
                    $currentPin = li_package_pin($root, $CONFIG['installer_delivery']);
                    p3_check($currentPin !== null && $currentPin['sha256'] !== $pin['sha256'], 'second publication is valid');
                    break;
            }
            $before = p3_history();
            $view = p3_view(lan_install_page_request(db(), $private + ['token'=>$token] + $fields,$user,true,$now), true);
            p3_check($view['token'] !== $token && li_review_verify(li_review_subkey(cfg('app_secret')), $view['token'],
                p3_facts($fields,$user,$currentPin), $now), 'fresh token authenticates only the current choices');
            p3_check(p3_history() === $before, 're-review writes nothing');
        } finally {
            if ($change === 'package') {
                core_test_pin($root, core_test_catalog($root));
                $CONFIG['installer_delivery'] = $delivery;
            }
        }
    });
}

p3_case('one-time sign-in validation and queue failure leave no secret or partial work', static function () use ($post,$private,$actor,$pdo): void {
    p3_clean_history();
    $fields = ['account'=>'once'] + $post;
    $fields['token'] = p3_review($fields)['token'];
    $before = p3_history();
    foreach ([['once_username'=>'   '], ['once_password'=>''], ['once_password'=>$private['once_password'] . "\n"]] as $bad) {
        p3_view(lan_install_confirm($bad + $private + $fields,$actor), true);
        p3_check(p3_history() === $before, 'invalid sign-in writes nothing');
    }
    $pdo->exec("CREATE TRIGGER p3_refuse_secret BEFORE INSERT ON lan_install_job_secrets FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic storage failure'");
    try {
        $message = p3_error(lan_install_confirm($private + $fields,$actor));
        p3_check(!str_contains($message, 'synthetic storage failure') && !str_contains($message, 'SQLSTATE')
            && p3_history() === $before, 'queue error is plain and the entire operation rolls back');
    } finally { $pdo->exec('DROP TRIGGER p3_refuse_secret'); }
    $pdo->exec("CREATE TRIGGER p3_refuse_audit BEFORE INSERT ON audit_log FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'");
    try {
        $message = p3_error(lan_install_confirm($private + $fields,$actor));
        p3_check(!str_contains($message,'synthetic audit failure') && p3_history() === $before,
            'an audit failure also rolls back the job, its targets and its sealed account');
    } finally { $pdo->exec('DROP TRIGGER p3_refuse_audit'); }
});

p3_case('same token twice and overlapping active installs', static function () use ($post,$actor,$private,$pdo): void {
    p3_clean_history();
    $fields = ['account'=>'once'] + $post;
    $fields['token'] = p3_review($fields)['token'];
    p3_check(lan_install_confirm($private + $fields,$actor)['flash'][0] === 'ok', 'first confirm queued');
    $id = (int)$pdo->query('SELECT id FROM jobs')->fetchColumn();
    foreach (['queued','running'] as $status) {
        $pdo->prepare('UPDATE jobs SET status=? WHERE id=?')->execute([$status,$id]);
        $before = p3_history();
        p3_error(lan_install_confirm($private + $fields,$actor));
        $overlap = ['node_ids'=>['32','33']] + $post;
        $overlap['token'] = p3_review($overlap)['token'];
        p3_error(lan_install_confirm($overlap,$actor));
        p3_check(p3_history() === $before && count($before['jobs']) === 1, 'neither replay nor overlap adds a job, target or secret');
    }
    $pdo->exec("UPDATE jobs SET status='done'");
    $retry = ['node_ids'=>['32']] + $post;
    $retry['token'] = p3_review($retry)['token'];
    p3_check(lan_install_confirm($retry,$actor)['flash'][0] === 'ok' && count(p3_history()['jobs']) === 2,
        'non-terminal target under a finished job permits a fresh install');
});

p3_case('a used token and a fresh review after completion are different requests', static function () use ($pdo,$post,$actor): void {
    p3_clean_history();
    $now = time();
    $first = p3_view(lan_install_page_request($pdo,$post,$actor,false,$now));
    $fields = ['token'=>$first['token']] + $post;
    p3_check(lan_install_page_request($pdo,$fields,$actor,true,$now)['flash'][0] === 'ok', 'original confirmation queued');
    $pdo->prepare("UPDATE jobs SET status='done', created_at=FROM_UNIXTIME(?)")->execute([$now]);
    $before = p3_history();
    // Creation in the issue second spends the token even when the job finishes in that same second.
    $fresh = p3_view(lan_install_page_request($pdo,$fields,$actor,true,$now), true);
    p3_check($before === p3_history() && count($before['jobs']) === 1, 'a used token still identifies one job');
    $freshAt = (int)explode('.', $fresh['token'])[1];
    p3_check($fresh['token'] !== $first['token'] && $freshAt === $now + 1,
        'the returned review starts after the job that spent the original token');
    $reply = lan_install_page_request($pdo,['token'=>$fresh['token']] + $post,$actor,true,$freshAt);
    p3_check($reply['flash'][0] === 'ok' && count(p3_history()['jobs']) === 2, 'a fresh review can retry the finished job');
    $ordinary = p3_view(lan_install_page_request($pdo,$post,$actor,false,$now+3));
    p3_check($ordinary['token'] !== $first['token'], 'a later review of the same selection issues a fresh token');
});

p3_case('a later install touching any selected IP spends an unused review for that client only', static function () use ($pdo,$post,$actor): void {
    p3_clean_history();
    $now = time();
    $fields = ['token'=>p3_view(lan_install_page_request($pdo,$post,$actor,false,$now))['token']] + $post;
    p3_history_job(3,11,[[101,'192.0.2.31','failed']],'done');
    p3_history_job(4,20,[[102,'192.0.2.31','failed']],'done',tenantId: 2);
    p3_history_job(1,10,[[33,'192.0.2.33','failed']],'done');
    p3_history_job(1,10,[[32,'192.0.2.32','failed']],'done','lan_scan');
    $pdo->prepare('UPDATE jobs SET created_at=FROM_UNIXTIME(?)')->execute([$now]);
    $overlap = p3_history_job(1,10,[[32,'192.0.2.32','failed']],'done');
    $pdo->prepare('UPDATE jobs SET created_at=FROM_UNIXTIME(?) WHERE id=?')->execute([$now+1,$overlap]);
    $before = p3_history();
    p3_view(lan_install_page_request($pdo,$fields,$actor,true,$now+2),true);
    p3_check(p3_history() === $before,'a later job touching just one reviewed IP spends the token without a write');
    $pdo->prepare('UPDATE jobs SET created_at=FROM_UNIXTIME(?) WHERE id=?')->execute([$now-1,$overlap]);
    p3_check(lan_install_page_request($pdo,$fields,$actor,true,$now+2)['flash'][0] === 'ok',
        'older, unrelated, foreign and other job types do not spend this review');
});

p3_case('two simultaneous confirms create exactly one job', static function () use ($pdo,$control,$root,$post,$private): void {
    p3_clean_history();
    $fields = ['account'=>'once'] + $post;
    $fields = ['token'=>p3_review($fields)['token']] + $fields + $private;
    $workers = [];
    $ids = [];
    $pdo->beginTransaction();
    try {
        // Both independent connections must reach a real InnoDB lock wait before either can finish.
        $pdo->query('SELECT id FROM agents WHERE id=1 FOR UPDATE')->fetchColumn();
        for ($i=0; $i<2; $i++) {
            $process = proc_open([PHP_BINARY,'-d','display_errors=0',__FILE__,'--confirm-worker',$root],
                [0=>['pipe','r'], 1=>['pipe','w'], 2=>['file',PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null','a']], $pipes);
            p3_check(is_resource($process), 'start independent confirmer');
            $workers[] = [$process,$pipes[1]];
            stream_set_timeout($pipes[1], 10);
            fwrite($pipes[0], json_encode($fields, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            $id = (int)fgets($pipes[1]);
            p3_check($id > 0, 'confirmer reached its own connection');
            $ids[] = $id;
        }
        // A worker blocked on its first locking read may have no innodb_trx row yet.
        // Both connection IDs must be executing a known locking read for at least a second together.
        $wait = $control->prepare("SELECT p.ID AS worker_id, p.TIME AS elapsed, CASE
            WHEN LOWER(TRIM(p.INFO)) LIKE 'select a.id from agents a join clients c %for update' THEN 'sender lock'
            WHEN LOWER(TRIM(p.INFO)) LIKE 'select status from tenants %for update' THEN 'tenant lock'
            WHEN p.COMMAND='Sleep' THEN 'idle'
            WHEN p.INFO IS NULL THEN 'no statement'
            ELSE 'other statement' END AS operation
            FROM information_schema.PROCESSLIST p WHERE p.ID IN (?,?)");
        $until = microtime(true) + 10;
        do {
            $wait->execute($ids);
            $waiting = 0;
            $observed = array_fill_keys($ids, 'not visible');
            foreach ($wait->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $seconds = (int)$row['elapsed'];
                $observed[(int)$row['worker_id']] = $row['operation'] . ' (' . $seconds . 's)';
                if ($seconds >= 1 && in_array($row['operation'], ['tenant lock','sender lock'], true)) $waiting++;
            }
            if ($waiting === 2) break;
            usleep(50000);
        } while (microtime(true) < $until);
        p3_check($waiting === 2, 'both confirmations overlap at the database: connection ' . $ids[0] . ' ' . $observed[$ids[0]]
            . ', connection ' . $ids[1] . ' ' . $observed[$ids[1]]);
        $pdo->commit();
        $outcomes = [];
        foreach ($workers as [$process,$out]) $outcomes[] = trim((string)fgets($out));
        sort($outcomes);
        $rows = p3_history();
        p3_check($outcomes === ['err','ok'] && count($rows['jobs']) === 1 && count($rows['lan_install_targets']) === 2
            && count($rows['audit_log']) === 1 && count($rows['lan_install_job_secrets']) === 1, 'one winner and one in-progress refusal');
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        foreach ($workers as [$process,$out]) { fclose($out); proc_terminate($process); proc_close($process); }
    }
});

p3_case('any active target blocks only its own client and IP', static function () use ($actor,$post,$pdo): void {
    p3_clean_history();
    $active = p3_history_job(1,10,[[31,'192.0.2.31','installing']]);
    p3_history_job(1,10,[[31,'192.0.2.31','failed']],'done');
    p3_history_job(3,11,[[101,'192.0.2.31','checking']]);
    p3_history_job(4,20,[[102,'192.0.2.31','queued']],tenantId: 2);
    $fields = ['token'=>p3_review($post)['token']] + $post;
    $before = p3_history();
    p3_error(lan_install_confirm($fields,$actor));
    p3_check(p3_history() === $before, 'an older active target still blocks when the latest target finished');
    $pdo->prepare("UPDATE lan_install_targets SET state='skipped' WHERE job_id=?")->execute([$active]);
    p3_check(lan_install_confirm($fields,$actor)['flash'][0] === 'ok',
        'a terminal target and other clients using the same address do not block');
});

p3_case('path selection and POST gating follow the particular client and network', static function () use ($post,$actor,$pdo): void {
    global $CONFIG;
    p3_clean_history();
    $before = p3_history();
    try {
        foreach ([['auto','192.0.2','31','v2',1], ['v2','192.0.2','31','v2',1],
            ['auto','198.51.100','106','legacy',5], ['v2','198.51.100','106','none',null],
            ['auto','203.0.113','107','none',null], ['v2','203.0.113','107','none',null]] as [$method,$s24,$node,$path,$sender]) {
            $CONFIG['lan_deploy']['method'] = $method;
            $route = lan_install_network_route($pdo,1,10,"$s24.31",$method);
            p3_check($route['path'] === $path && ($sender === null ? $route['sender'] === null : (int)$route['sender']['id'] === $sender),
                'path uses only eligible senders on this network');
            $fields = ['s24'=>$s24,'node_ids'=>[$node]] + $post;
            $refusal = lan_install_legacy_refusal($pdo, $fields, $method);
            p3_check($path === 'legacy' ? $refusal === null : ($refusal[0] ?? '') === 'err', 'legacy deploy only on its own path');
            if ($path !== 'v2') {
                p3_error(lan_install_review($fields,$actor));
                p3_error(lan_install_confirm($fields,$actor));
            }
        }
        $CONFIG['lan_deploy']['method'] = 'auto';
        $spoof = ['s24'=>'198.51.100','target_node'=>'31'] + $post;
        p3_check((lan_install_legacy_refusal($pdo,$spoof,'auto')[0] ?? '') === 'err', 'legacy button cannot nominate a v2 network under a fallback prefix');
        $CONFIG['lan_deploy']['method'] = 'legacy';
        p3_error(lan_install_review($post,$actor));
        p3_error(lan_install_confirm($post,$actor));
        $CONFIG['lan_deploy'] = ['enabled'=>false,'method'=>'v2'];
        p3_error(lan_install_review($post,$actor));
        p3_error(lan_install_confirm($post,$actor));
    } finally { $CONFIG['lan_deploy'] = ['enabled'=>true,'method'=>'auto']; }
    p3_check(p3_history() === $before, 'reading paths and rejecting actions leave no history');
});

/** Create only historical status rows in the disposable schema, without exercising today's page writer. */
function p3_history_job(int $agent, int $client, array $targets, string $status = 'running', string $type = 'lan_install',
    int $tenantId = 1): int
{
    $db = db();
    $previous = tenant_bound();
    tenant_unbind();
    try {
        return tenant_scope($tenantId, static function () use ($db,$agent,$client,$targets,$status,$type): int {
            $id = li_test_job($db,$agent,'',$status,$type);
            $insert = $db->prepare('INSERT INTO lan_install_targets(job_id,client_id,node_id,ip,host_name,state,finished_at)
                VALUES (?,?,?,?,?,?,?)');
            foreach ($targets as [$node,$ip,$state]) {
                $insert->execute([$id,$client,$node,$ip,"History $node",$state,$state === 'installed' ? '2026-01-01 00:00:00' : null]);
            }
            return $id;
        });
    } finally { if ($previous !== null) tenant_bind($previous); }
}

p3_case('latest target and job reads respect client, tenant, job type and matched-agent enrollment', static function () use ($pdo): void {
    p3_clean_history();
    $historical = p3_history_job(1,10,[], 'error');
    $first = p3_history_job(1,10,[[31,'192.0.2.31','failed'],[32,'192.0.2.32','queued']]);
    $new = p3_history_job(1,10,[[31,'192.0.2.31','installed']], 'done');
    $other = p3_history_job(3,11,[[101,'192.0.2.31','copying'],[null,'192.0.2.88','queued']]);
    $foreign = p3_history_job(4,20,[[102,'192.0.2.31','queued']],tenantId: 2);
    $otherNet = p3_history_job(6,10,[[106,'198.51.100.31','queued']]);
    $wrongType = p3_history_job(1,10,[], 'running','lan_scan');
    $pdo->prepare("INSERT INTO lan_install_targets(job_id,client_id,node_id,ip,state) VALUES (?,10,31,'192.0.2.31','failed')")
        ->execute([$historical]);
    $pdo->exec("UPDATE lan_nodes SET matched_agent_id=1 WHERE id=31");
    try {
        $latest = lan_install_latest_targets($pdo,1,10);
        $workshop = lan_install_latest_targets($pdo,1,11);
        p3_check((int)$latest[10]['192.0.2.31']['job_id'] === $historical && $latest[10]['192.0.2.31']['job_status'] === 'error'
            && (int)$latest[10]['192.0.2.32']['job_id'] === $first && (int)$latest[10]['198.51.100.31']['job_id'] === $otherNet
            && (int)$workshop[11]['192.0.2.31']['job_id'] === $other && (int)$workshop[11]['192.0.2.88']['job_id'] === $other,
            'latest target id per client and IP, joined to the right job');
        p3_check(array_keys($latest) === [10] && array_keys($workshop) === [11] && lan_install_latest_targets($pdo,1,20) === [],
            'only the selected client in this tenant contributes targets');
        $old = ['192.0.2.31'=>['status'=>'running'], '192.0.2.99'=>['status'=>'done']];
        [$newChips,$legacyChips] = lan_install_verdict_sources($pdo,1,11,$old);
        p3_check((int)$newChips['192.0.2.31']['job_id'] === $other && !isset($newChips['192.0.2.32'])
            && $legacyChips === ['192.0.2.99'=>['status'=>'done']], 'only a target of this client replaces its old chip');
        $job = lan_install_job_targets($pdo,1,$first);
        $ips = array_column($job['targets'],'ip'); sort($ips);
        p3_check((int)$job['id'] === $first && $job['status'] === 'running' && $ips === ['192.0.2.31','192.0.2.32'],
            'a job read retains its own full target list after a newer job');
        $net = lan_install_network_job($pdo,1,10,'192.0.2');
        p3_check((int)$net['id'] === $new && (int)lan_install_network_job($pdo,1,10,'198.51.100')['id'] === $otherNet
            && lan_install_network_job($pdo,1,10,'203.0.113') === null && lan_install_network_job($pdo,1,20,'192.0.2') === null,
            'each panel uses the newest job touching its own network');
        foreach ([$foreign,$wrongType,999999] as $missing) p3_check(lan_install_job_targets($pdo,1,$missing) === null, 'unavailable job is indistinguishable');
        $reply = lan_install_status_response((string)$new,['id'=>7,'role'=>'admin'],true,'auto',$pdo,time());
        $expected = lan_install_target_status($net['targets'][0], time(), time());
        p3_check($reply['body']['targets'][0]['label'] === $expected['label'] && $reply['body']['done'], 'refresh sees the current matched agent check-in');
    } finally { $pdo->exec('UPDATE lan_nodes SET matched_agent_id=NULL WHERE id=31'); }
});

p3_case('empty jobs and historical targets without a node reference remain readable', static function () use ($pdo): void {
    p3_clean_history();
    $empty = p3_history_job(1,10,[],'done');
    p3_check(lan_install_job_targets($pdo,1,$empty) === ['id'=>$empty,'status'=>'done','targets'=>[]],
        'a tenant-owned empty job has an empty target list');
    $id = p3_history_job(1,10,[[null,'192.0.2.31','installed']],'done');
    $pdo->exec('UPDATE lan_nodes SET matched_agent_id=1 WHERE id=31');
    try {
        $row = lan_install_job_targets($pdo,1,$id)['targets'][0];
        p3_check($row['node_id'] === null && $row['enrolled_at'] !== null && $row['ip'] === '192.0.2.31'
            && (lan_install_enrollment_times($pdo,1,10)[1] ?? null) === strtotime($row['enrolled_at'] . ' UTC'),
            'a target without an ID can use a current match on its own client and address');
        $pdo->exec('UPDATE lan_nodes SET matched_agent_id=4 WHERE id=31');
        p3_check(lan_install_job_targets($pdo,1,$id)['targets'][0]['enrolled_at'] === null
            && !isset(lan_install_enrollment_times($pdo,1,10)[4]),
            'a foreign matched agent cannot supply an enrollment time');
    } finally { $pdo->exec('UPDATE lan_nodes SET matched_agent_id=NULL WHERE id=31'); }
});

p3_case('account usage is scoped metadata only', static function () use ($pdo,$stored,$foreignAccount): void {
    $pdo->prepare('UPDATE lan_deploy_creds SET last_used_at=? WHERE id=?')->execute(['2026-12-01 09:30:00',$stored]);
    $rows = lan_install_accounts($pdo,1);
    $byId = array_column($rows[10],null,'id');
    p3_check(count($byId) === 2 && $byId[$stored]['last_used_at'] === '2026-12-01 09:30:00'
        && $rows[11][0]['last_used_at'] === null && !isset($rows[20]), 'last use or never, bounded by client and tenant');
    foreach ($rows as $clientRows) foreach ($clientRows as $row) {
        p3_check((int)$row['id'] !== $foreignAccount && !array_key_exists('secret_enc',$row), 'read returns display metadata only');
    }
    p3_check(!array_key_exists('last_used_at',ld_creds_all($pdo)[10][0]), 'legacy read keeps its original shape');
});

p3_case('target chips, panel and JSON share terminal, reason and cleanup rules', static function () use ($pdo,$actor): void {
    p3_clean_history();
    $now = 1800000000;
    $finished = gmdate('Y-m-d H:i:s',$now-60);
    $base = ['ip'=>'192.0.2.31','host_name'=>'Office PC','finished_at'=>$finished,'cleanup'=>'none','job_status'=>'running'];
    foreach ([
        ['queued',null,$now,false,'tag-queued','queued'], ['checking',null,$now,false,'tag-running','checking'],
        ['copying',null,$now,false,'tag-running','copying'], ['starting',null,$now,false,'tag-running','starting'],
        ['installing',null,$now,false,'tag-running','installing'], ['failed',null,$now,true,'tag-error','fail'],
        ['skipped',null,$now,true,'tag-error','skip'], ['installed',$now,$now,true,'tag-done','check|enroll'],
        ['installed',$now-61,$now,true,'tag-running','wait'], ['installed',null,$now+3601,true,'tag-error','never'],
    ] as [$state,$enrolled,$clock,$done,$class,$word]) {
        $row = ['state'=>$state,'reason_code'=>'msi_exit','msi_exit'=>1603] + $base;
        $display = lan_install_target_status($row,$enrolled,$clock);
        p3_check($display['done'] === $done && str_contains($display['cls'],$class)
            && preg_match("/$word/i",$display['label']), 'verdict, stage and finish flag');
        if ($state === 'failed') p3_check(str_contains($display['text'],li_reason_text('msi_exit',1603)), 'plain failure includes the installer code');
    }
    $id = p3_history_job(1,10,[[31,'192.0.2.31','copying'],[32,'192.0.2.32','failed']]);
    $pdo->exec("UPDATE lan_install_targets SET cleanup='left', reason_code='msi_exit', msi_exit=1603 WHERE node_id=32");
    foreach (['running','done','expired','error'] as $jobStatus) {
        $pdo->prepare('UPDATE jobs SET status=? WHERE id=?')->execute([$jobStatus,$id]);
        $before = p3_history();
        $job = lan_install_job_targets($pdo,1,$id);
        $reply = lan_install_status_response((string)$id,$actor,true,'v2',$pdo,$now);
        $body = $reply['body'];
        p3_check($reply['status'] === 200 && id_keys_exact($body,['done','targets']) && $body['done'] === ($jobStatus !== 'running')
            && array_is_list($body['targets']) && count($body['targets']) === 2, 'exact status envelope');
        $wire = array_column($body['targets'],null,'ip');
        $panel = lan_install_progress_html($job,$now);
        foreach ($job['targets'] as $row) {
            $display = lan_install_target_status($row,null,$now);
            $target = $wire[$row['ip']];
            p3_check(id_keys_exact($target,['ip','label','cls','text']), 'only public target fields');
            foreach (['ip','label','cls','text'] as $key) p3_check($display[$key] === $target[$key], 'JSON and rendered verdict agree');
            $chip = lan_install_chip_html($display);
            foreach ([$target['label'],$target['text']] as $words) {
                p3_check(str_contains($chip,e($words)) && str_contains($panel,e($words)), 'panel and chip use the same label and explanation');
            }
            if ($row['state'] === 'copying' && $jobStatus !== 'running') {
                p3_check($display['done'] && str_contains($target['cls'],'tag-error') && $target['text'] === 'No result was reported.',
                    'closed job with missing result is a finished failure');
            }
            if ($row['cleanup'] === 'left') p3_check(stripos($target['text'],'installer folder left on the computer') !== false,
                'cleanup left is displayed with the failure');
        }
        p3_check(p3_history() === $before, 'status reads and stale display never write');
    }
});

p3_case('status endpoint refusals share one empty JSON object', static function () use ($pdo,$actor): void {
    p3_clean_history();
    $id = p3_history_job(1,10,[[31,'192.0.2.31','queued']]);
    $foreign = p3_history_job(4,20,[[102,'192.0.2.31','queued']],tenantId: 2);
    $otherType = p3_history_job(1,10,[], 'running','lan_scan');
    $before = p3_history();
    $cases = [[(string)$id,null,true,'auto'],[(string)$id,['id'=>7,'role'=>'tech'],true,'v2'],
        [(string)$id,['role'=>'admin'],true,'v2'], [(string)$id,['id'=>7,'role'=>'admin','tenant_id'=>2],true,'auto'],
        [(string)$id,$actor,false,'auto'],[(string)$id,$actor,true,'legacy']];
    foreach (['','0','-1','+1','01','1.0',' 1','1e2',[],str_repeat('9',32),'999999',(string)$foreign,(string)$otherType] as $bad) {
        $cases[] = [$bad,$actor,true,'v2'];
    }
    foreach ($cases as [$input,$user,$enabled,$method]) {
        $response = lan_install_status_response($input,$user,$enabled,$method,$pdo,time());
        p3_check($response['status'] === 404 && json_encode($response['body']) === '{}', 'uniform 404 JSON object');
    }
    p3_check(p3_history() === $before, 'denied reads write nothing');
});

p3_with_page($root, static function (callable $request, array $sessions) use ($post,$private): void {
    $session = $sessions['admin'];
    p3_case('legacy ignores the new POST actions before consuming a flash', static function () use ($request,$session,$post): void {
        $saved = file_get_contents($session);
        $before = p3_history();
        foreach (['lan_install_review','lan_install_confirm'] as $action) {
            [$status,$headers,$body] = $request('legacy','',['action'=>$action,'csrf'=>'fixture-csrf'] + $post);
            p3_check($status === 404 && $body === '' && !isset($headers['location']), 'legacy refuses before consuming flash');
            [$status,$headers,$body] = $request('legacy','',['action'=>$action] + $post,'guest');
            p3_check($status === 404 && $body === '' && !isset($headers['location']) && !isset($headers['set-cookie']),
                'legacy ignores new actions before opening a session');
        }
        p3_check(file_get_contents($session) === $saved && p3_history() === $before,'legacy POST preserves existing state');
    });
    p3_case('status uses page sign-in and returns JSON before layout', static function () use ($request): void {
        p3_clean_history();
        $id = p3_history_job(1,10,[[31,'192.0.2.31','checking']]);
        $foreign = p3_history_job(4,20,[[102,'192.0.2.31','checking']],tenantId: 2);
        $before = p3_history();
        [$login,$loginHeaders] = $request('auto','',null,'guest');
        p3_check($login === 302 && isset($loginHeaders['location']), 'ordinary Network sign-in redirects a guest');
        foreach (['auto','legacy'] as $method) {
            [$status,$headers] = $request($method,"?li_status=$id",null,'guest');
            p3_check($status === $login && ($headers['location'] ?? '') === $loginHeaders['location']
                && !isset($headers['x-test-layout']), 'signed-out status uses the ordinary login redirect');
        }
        foreach ([
            ['v2',$id,'admin',true,200], ['auto',$id,'admin',true,200], ['v2',$id,'tech',true,404],
            ['v2',$foreign,'admin',true,404], ['legacy',$id,'admin',true,404], ['auto',$id,'admin',false,404],
            ['v2','0'.$id,'admin',true,404], ['v2',999999,'admin',true,404],
        ] as [$method,$job,$role,$enabled,$expected]) {
            [$status,$headers,$body] = $request($method,"?li_status=$job",null,$role,$enabled);
            p3_check($status === $expected && !isset($headers['location']) && !isset($headers['x-test-layout'])
                && ($headers['cache-control'] ?? '') === 'no-store' && ($headers['x-content-type-options'] ?? '') === 'nosniff'
                && str_starts_with($headers['content-type'] ?? '', 'application/json'), 'signed-in status sends only uncached JSON');
            if ($expected === 404) {
                p3_check($body === '{}', 'indistinguishable empty JSON object for every refusal');
            } else {
                $json = json_decode($body,true,16,JSON_THROW_ON_ERROR);
                p3_check(id_keys_exact($json,['done','targets']) && $json['done'] === false
                    && array_column($json['targets'],'ip') === ['192.0.2.31'], 'admin receives this job and its targets');
            }
        }
        p3_check(p3_history() === $before,'status GETs leave jobs, targets, secrets and audit rows unchanged');
    });
    p3_case('actual POST dispatch, focused review, flash, redirect and progress GET', static function () use ($request,$session,$sessions,$post,$private): void {
        p3_clean_history();
        $before = p3_history();
        foreach (['lan_install_review','lan_install_confirm'] as $action) {
            [$status] = $request('auto','',['action'=>$action] + $post);
            p3_check($status === 403, 'CSRF gate precedes page actions');
            [$status,$headers] = $request('auto','',['action'=>$action,'csrf'=>'fixture-csrf'] + $post,'tech');
            p3_check($status === 302 && $headers['location'] === 'network.php?client=10' && str_contains(file_get_contents($sessions['tech']),'err'),
                'non-admin receives the normal refusal redirect');
        }
        [$status] = $request('auto','',['action'=>'deploy','csrf'=>'fixture-csrf','target_node'=>'31'] + $post);
        p3_check($status === 302 && str_contains(file_get_contents($session),'err') && p3_history() === $before,'legacy deploy cannot enter the new path');
        $fields = ['account'=>'once','csrf'=>'fixture-csrf'] + $post;
        [$status,$headers,$html] = $request('v2','',['action'=>'lan_install_review'] + $fields);
        p3_check($status === 200 && !isset($headers['location']) && ($headers['x-test-layout'] ?? '') === 'page', 'review is the immediate response');
        $dom = new DOMDocument();
        $dom->loadHTML($html,LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $token = (new DOMXPath($dom))->evaluate('string(//input[@name="token"]/@value)');
        p3_check($token !== '' && !str_contains(file_get_contents($session),$token) && p3_history() === $before, 'review is stateless');
        [$status,$headers,$html] = $request('v2','',['action'=>'lan_install_confirm','token'=>'changed'] + $fields + $private);
        p3_check($status === 200 && !isset($headers['location']) && str_contains($html,'lan_install_confirm') && p3_history() === $before,
            'a mismatched token goes straight to another review');
        [$status,$headers] = $request('v2','',['action'=>'lan_install_confirm','token'=>$token] + $fields + $private);
        $saved = file_get_contents($session);
        p3_public($saved);
        $history = p3_history();
        p3_check($status === 302 && $headers['location'] === 'network.php?client=10' && str_contains($saved,'Office sender 1')
            && !str_contains($saved,$token) && count($history['jobs']) === 1, 'confirm uses the existing client redirect and a public flash');
        $query = '?li_status=' . $history['jobs'][0]['id'];
        [$status,$headers,$body] = $request('v2',$query);
        $json = json_decode($body,true,16,JSON_THROW_ON_ERROR);
        p3_check($status === 200 && ($headers['cache-control'] ?? '') === 'no-store' && ($headers['x-content-type-options'] ?? '') === 'nosniff'
            && !isset($headers['x-test-layout']) && $json['done'] === false && count($json['targets']) === 2
            && p3_history() === $history, 'the queued install has two unfinished targets and reading it changes no rows');
    });
});

exit(empty($GLOBALS['p3_failed']) ? 0 : 1);
