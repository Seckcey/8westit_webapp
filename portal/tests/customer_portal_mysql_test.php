<?php
/** Real MySQL enrollment grants, canonical enrollment endpoint and signed service boundary. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$host = getenv('MILEPOST_TEST_DB_HOST'); $base = getenv('MILEPOST_TEST_DB_NAME');
if (!$host || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D', (string)$base)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
$schema = $base . '_cp_' . bin2hex(random_bytes(3));
$root = sys_get_temp_dir() . '/mp-customer-portal-' . bin2hex(random_bytes(6));
foreach (['lib','config','public/api/svc'] as $dir) mkdir($root . '/' . $dir, 0700, true);
foreach (glob(__DIR__ . '/../lib/*.php') as $file) copy($file, $root . '/lib/' . basename($file));
copy(__DIR__ . '/../public/api/enroll.php', $root . '/public/api/enroll.php');
copy(__DIR__ . '/../public/api/svc/customer_portal.php', $root . '/public/api/svc/customer_portal.php');
$config = ['db'=>['host'=>$host,'port'=>(int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306),
    'name'=>$schema,'user'=>getenv('MILEPOST_TEST_DB_USER'),'pass'=>getenv('MILEPOST_TEST_DB_PASS') ?: '', 'charset'=>'utf8mb4'],
    'tenancy'=>['mode'=>'pool'], 'force_https'=>false, 'base_url'=>'https://support.8westit.com', 'app_secret'=>str_repeat('d',64),
    'installer_delivery'=>['mode'=>'immutable','require_authenticode'=>true],
    'customer_portal'=>['enabled'=>true,'secret'=>str_repeat('e',64),'provider_slugs'=>['8west','other']],
    'suite_sso'=>['issuer'=>'https://identity.invalid','authorization_feed_secret'=>str_repeat('f',64),
        'revocation_url'=>'https://identity.invalid/suite-revocations.php','revocation_cache_path'=>$root.'/feed.json','session_version_mode'=>'strict']];
file_put_contents($root.'/config/config.php', '<?php return '.var_export($config,true).';');
$p = new PDO('mysql:host='.$host.';port='.$config['db']['port'], $config['db']['user'], $config['db']['pass'],
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$p->exec('CREATE DATABASE `'.$schema.'`'); $p->exec('USE `'.$schema.'`');
register_shutdown_function(static function () use ($p,$schema,$root): void {
    if ($p->inTransaction()) $p->rollBack();
    $p->exec('DROP DATABASE IF EXISTS `'.$schema.'`');
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($root);
});
foreach ([
    'CREATE TABLE tenants (id INT UNSIGNED PRIMARY KEY,slug VARCHAR(40),status VARCHAR(20))',
    'CREATE TABLE clients (id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,name VARCHAR(128),notes TEXT,suite_customer_id CHAR(36))',
    'CREATE TABLE managed_customer_identity_bindings (tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))',
    'CREATE TABLE enrollment_keys (id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,client_id INT UNSIGNED,label VARCHAR(128) DEFAULT "",key_value CHAR(64) UNIQUE,is_active INT DEFAULT 1,
        expires_at DATETIME NULL,site VARCHAR(128) DEFAULT "",tags VARCHAR(255) DEFAULT "",name_prefix VARCHAR(32) DEFAULT "",use_count INT DEFAULT 0,bundle_rustdesk INT DEFAULT 1)',
    'CREATE TABLE agents (id INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,tenant_id INT UNSIGNED,client_id INT UNSIGNED NULL,agent_uid CHAR(36) UNIQUE,
        auth_token_hash CHAR(64),hostname VARCHAR(128),display_name VARCHAR(128) DEFAULT "",site VARCHAR(128) DEFAULT "",tags VARCHAR(255) DEFAULT "",
        os_name VARCHAR(128),os_version VARCHAR(64),agent_version VARCHAR(32),target_version VARCHAR(32) NULL,enrolled_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        capabilities_json JSON NULL,rustdesk_status_json JSON NULL,is_archived INT DEFAULT 0,last_seen_at DATETIME,heartbeat_secs INT DEFAULT 60)',
    'CREATE TABLE audit_log (id INT PRIMARY KEY AUTO_INCREMENT,tenant_id INT NULL,user_id INT NULL,agent_id INT NULL,
        action VARCHAR(64),detail TEXT,ip VARCHAR(45),created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE inventory (agent_id INT PRIMARY KEY,updated_at DATETIME,data_json JSON)',
    'CREATE TABLE service_nonces (nonce CHAR(32) PRIMARY KEY)',
] as $sql) $p->exec($sql.' ENGINE=InnoDB');
$uuid = static fn(int $n): string => sprintf('00000000-0000-4000-8000-%012d',$n);
$p->exec("INSERT INTO tenants VALUES(1,'8west','active'),(2,'other','active')");
foreach ([[10,1,'alpha'],[11,1,'beta'],[20,2,'gamma']] as [$id,$tenant,$slug]) {
    $p->prepare('INSERT INTO clients VALUES(?,?,?,?,?)')->execute([$id,$tenant,$slug,'',$uuid($id)]);
    $p->prepare('INSERT INTO managed_customer_identity_bindings VALUES(?,?,?)')->execute([$tenant,$uuid($id),$slug]);
}
require $root.'/lib/tenancy.php'; require $root.'/lib/customer_portal.php';
$checks = 0;
function cp_check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException('FAIL '.$name); $checks++; }
function cp_denied(callable $fn): bool { try { $fn(); return false; } catch (CustomerPortalRefused) { return true; } }
function cp_feed(string $root, array $subjects = ['t10u12'=>'1.1']): void {
    $body = json_encode(['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],
        'authorization_count'=>count($subjects),'authorizations'=>array_map(static fn($s,$v)=>['sub'=>$s,'session_version'=>$v],array_keys($subjects),array_values($subjects))],JSON_THROW_ON_ERROR);
    if (!suite_revocation_write_cache($root.'/feed.json',time(),$body,hash_hmac('sha256',$body,str_repeat('f',64)))) throw new RuntimeException('fixture feed');
}
function cp_enroll(string $root, string $key, string $uid): array {
    $proc=proc_open([PHP_BINARY,__DIR__.'/run_page.php',$root.'/public/api/enroll.php',base64_encode('{"method":"POST"}')],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fwrite($pipes[0],json_encode(['enrollment_key'=>$key,'agent_uid'=>$uid,'hostname'=>'Synthetic computer','os_name'=>'Windows 11','os_version'=>'test','agent_version'=>'1.25.2']));
    fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($proc)!==0 || $err!=='') throw new RuntimeException('fixture endpoint error: '.substr($err,0,1000));
    return json_decode($out,true,32,JSON_THROW_ON_ERROR);
}
$now=time(); cp_feed($root);
$scope=['provider_slug'=>'8west','customer_id'=>$uuid(10),'identity_tenant_slug'=>'alpha','subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner'];
$cfg=mp_cp_config($config['customer_portal']);
cp_check(cp_denied(static fn()=>mp_cp_config(['enabled'=>true])),'missing service secret refuses');
cp_check(mp_cp_binding($p,$cfg,$scope)['client_id']===10,'stable mapping resolves exact local customer');
$bad=$scope; $bad['customer_id']=$uuid(11);
cp_check(cp_denied(static fn()=>mp_cp_binding($p,$cfg,$bad)),'same-provider substituted customer refuses');
$bad=$scope; $bad['provider_slug']='other';
cp_check(cp_denied(static fn()=>mp_cp_binding($p,$cfg,$bad)),'foreign-provider substituted scope refuses');
$feed=suite_revocation_current($config['suite_sso']);
mp_cp_authorized($scope,$feed,$now);
$stale=$feed; $stale['snapshot']['generated_at']=$now-301;
cp_check(cp_denied(static fn()=>mp_cp_authorized($scope,$stale,$now)),'stale authorization fails closed');
$legacy=$feed; $legacy['snapshot']['mode']='legacy';
cp_check(cp_denied(static fn()=>mp_cp_authorized($scope,$legacy,$now)),'legacy revocation absence cannot grant customer power');
$bad=$scope; $bad['session_version']='2.1';
cp_check(cp_denied(static fn()=>mp_cp_authorized($bad,$feed,$now)),'changed session version refuses');
$body=json_encode(['action'=>'devices','scope'=>$scope,'input'=>['after'=>0]],JSON_THROW_ON_ERROR);
$server=['REQUEST_METHOD'=>'POST','REQUEST_URI'=>MP_CP_PATH,'HTTP_X_PORTAL_TIMESTAMP'=>(string)$now,'HTTP_X_PORTAL_NONCE'=>str_repeat('a',32)];
$server['HTTP_X_PORTAL_SIGNATURE']=hash_hmac('sha256',mp_cp_preimage((string)$now,$server['HTTP_X_PORTAL_NONCE'],$body),$cfg['secret']);
mp_cp_auth($p,$cfg,$body,$server,$now);
cp_check(cp_denied(static fn()=>mp_cp_auth($p,$cfg,$body,$server,$now)),'service replay refuses');
cp_check(cp_denied(static fn()=>mp_cp_auth($p,$cfg,$body.' ',$server,$now)),'body tampering refuses');
cp_check(cp_denied(static fn()=>mp_cp_auth($p,$cfg,$body,$server,$now+61)),'expired service signature refuses');
cp_check(mp_cp_request($body)['scope']===$scope,'exact contract validates');
cp_check(cp_denied(static fn()=>mp_cp_request(str_replace('"after":0','"after":0,"client_id":11',$body))),'browser scope injection is refused');
cp_check(!mp_cp_storage_ready($p),'new storage initially absent');
$migration=file_get_contents(__DIR__.'/../db/migrations/2026-10-03_customer_portal_enrollments.sql');
require_once __DIR__.'/sql_file.php';
mp_test_execute_sql_file($p,mp_test_migration('2026-10-03_customer_portal_enrollments.sql'));
cp_check((int)$p->query('SELECT COUNT(*) FROM customer_portal_enrollments')->fetchColumn()===0,'migration creates an empty enrollment table');
$expiry=preg_replace('/[\s`]+/','',strtolower((string)$p->query("SELECT check_clause FROM information_schema.check_constraints WHERE constraint_schema=DATABASE() AND constraint_name='ck_cpe_expiry'")->fetchColumn()));
cp_check(str_contains($expiry,'timestampdiff(second,created_at,expires_at)<=14400'),'enrollment links expire within four hours');
$p->exec($migration);
cp_check(mp_cp_storage_ready($p),'actual migration and replay succeed');
foreach(['enrollment_download','enrollment_revoke'] as $action) {
    cp_check(cp_denied(static fn()=>mp_cp_request(json_encode(['action'=>$action,'scope'=>$scope,'input'=>['reference'=>null]]))),'null reference refused as invalid input');
}

if(defined('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP'))return;

// Exercise the real signed HTTP service route and PHP request parsing, not a substitute dispatcher.
$listener=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);
if($listener===false)throw new RuntimeException('fixture listen');
$address=stream_socket_get_name($listener,false);fclose($listener);
$serverProcess=proc_open([PHP_BINARY,'-S',$address,'-t',$root.'/public'],[0=>['pipe','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$serverPipes);
if(!is_resource($serverProcess))throw new RuntimeException('fixture HTTP server');fclose($serverPipes[0]);
try {
    $ready=false;for($attempt=0;$attempt<50;$attempt++){ $socket=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);if($socket){fclose($socket);$ready=true;break;}usleep(20000); }
    if(!$ready)throw new RuntimeException('fixture HTTP startup');
    $call=static function(string $action,array $input,array $s,?string $nonce=null)use($address,$cfg):array{
        $body=json_encode(['action'=>$action,'scope'=>$s,'input'=>$input]);$ts=(string)time();$nonce??=bin2hex(random_bytes(16));
        $headers="Content-Type: application/json\r\nX-Portal-Timestamp: $ts\r\nX-Portal-Nonce: $nonce\r\nX-Portal-Signature: ".hash_hmac('sha256',mp_cp_preimage($ts,$nonce,$body),$cfg['secret']);
        $context=stream_context_create(['http'=>['method'=>'POST','header'=>$headers,'content'=>$body,'ignore_errors'=>true,'timeout'=>5]]);
        $reply=file_get_contents('http://'.$address.MP_CP_PATH,false,$context);
        preg_match('~HTTP/\S+ ([0-9]+)~',$http_response_header[0]??'',$match);
        return [(int)($match[1]??0),json_decode($reply,true,32,JSON_THROW_ON_ERROR)];
    };
    $nonce=bin2hex(random_bytes(16));[$status,$reply]=$call('devices',['after'=>0],$scope,$nonce);
    cp_check($status===200 && $reply['result']===['items'=>[],'next_after'=>null],'real HTTP service returns exact tenant-bound empty projection');
    cp_check($call('devices',['after'=>0],$scope,$nonce)[0]===401,'real HTTP nonce replay refuses');
    $bad=$scope;$bad['customer_id']=$uuid(11);
    cp_check($call('devices',['after'=>0],$bad)[0]===403,'real HTTP substituted customer refuses');
    $viewer=$scope;$viewer['role']='client_viewer';
    cp_check($call('enrollment_create',['request_key'=>str_repeat('9',32),'platform'=>'windows'],$viewer)[0]===403,'real HTTP read-only role cannot mint grant');
    // P6 M1 (A58): the closed protection_request action on the R12.5.1 tables, taken from the
    // migration's own bytes. Its intents table needs bitdefender_deployments, which this
    // fixture lacks, so only its name is created: mp_cbp_storage_ready probes that name, and this
    // action never reads or writes the table.
    $cbpMigration=file_get_contents(__DIR__.'/../db/migrations/2026-10-15_customer_benefit_protection.sql');
    foreach(['customer_benefit_owner_requests','customer_physical_bindings','customer_physical_binding_aliases'] as $table){
        cp_check(preg_match('/^CREATE TABLE IF NOT EXISTS '.$table.' [(].*?^[)] ENGINE=InnoDB[^;]*;$/ms',$cbpMigration,$m)===1,'benefit migration defines '.$table);
        $p->exec($m[0]);
    }
    foreach(['cbor_supersede_only','cbor_retained'] as $trigger){
        cp_check(preg_match('/^CREATE TRIGGER '.$trigger.' .*?[$][$]$/ms',$cbpMigration,$m)===1,'benefit migration defines '.$trigger);
        $p->exec(substr($m[0],0,-2));
    }
    $p->exec('CREATE TABLE customer_benefit_protection_intents (intent_id CHAR(32) PRIMARY KEY) ENGINE=InnoDB');
    require_once $root.'/lib/customer_device_operations.php'; require_once $root.'/lib/customer_benefit_protection.php';
    $p->prepare('INSERT INTO clients VALUES(?,?,?,?,?)')->execute([12,1,'delta','',$uuid(12)]);
    $p->prepare('INSERT INTO managed_customer_identity_bindings VALUES(?,?,?)')->execute([1,$uuid(12),'delta']);
    $delta=['provider_slug'=>'8west','customer_id'=>$uuid(12),'identity_tenant_slug'=>'delta','subject'=>'t12u5','session_version'=>'1.1','role'=>'client_owner'];
    $gamma=['provider_slug'=>'other','customer_id'=>$uuid(20),'identity_tenant_slug'=>'gamma','subject'=>'t20u7','session_version'=>'1.1','role'=>'client_owner'];
    // 201 the computer asked about; 202 an earlier record of it (archived below); 203 delta's bound computer,
    // later reassigned to alpha (another customer's stale same-client reference); 204 a tenant-2 computer;
    // 205 an alpha computer that was never bound.
    $prIds=[];
    $prInsert=$p->prepare("INSERT INTO agents (tenant_id,client_id,agent_uid,hostname,os_name,os_version,agent_version,last_seen_at) VALUES (?,?,?,?,'Windows 11','test','1.25.2',UTC_TIMESTAMP())");
    foreach([201=>[1,10],202=>[1,10],203=>[1,12],204=>[2,20],205=>[1,10]] as $n=>[$tenant,$client]){
        $prInsert->execute([$tenant,$client,$uuid($n),'Synthetic computer '.$n]);$prIds[$n]=(int)$p->lastInsertId();
    }
    $prRef=[];foreach($prIds as $n=>$id)$prRef[$n]=mp_cp_device_reference($id,mp_cp_binding($p,$cfg,$scope),$cfg['secret']);
    $prB=mp_cbp_owner_request($p,$cfg,$scope,['device_reference'=>$prRef[202],'request_key'=>str_repeat('b',32),'computer'=>'new_computer','same_as_device_reference'=>null],$now);
    $prC=mp_cbp_owner_request($p,$cfg,$delta,['device_reference'=>mp_cp_device_reference($prIds[203],mp_cp_binding($p,$cfg,$delta),$cfg['secret']),
        'request_key'=>str_repeat('c',32),'computer'=>'new_computer','same_as_device_reference'=>null],$now);
    cp_check($prB['state']==='recorded' && $prC['state']==='recorded','each owner records a statement for its own computer');
    // What the staff install (mp_cbp_bind_physical, not runnable in this fixture) records for those two requests.
    foreach([[str_repeat('1',32),202,10,$uuid(10),$prB],[str_repeat('2',32),203,12,$uuid(12),$prC]] as [$bindingId,$n,$client,$customer,$request]){
        $requestId=(int)$p->query("SELECT id FROM customer_benefit_owner_requests WHERE reference='".$request['reference']."'")->fetchColumn();
        $p->prepare("INSERT INTO customer_physical_bindings (binding_id,tenant_id,client_id,customer_id,binding_sha256,evidence_kind,owner_request_id,created_by_user_id,created_by_role,created_at)
            VALUES (?,1,?,?,?,'owner_declared_new_computer',?,1,'admin',UTC_TIMESTAMP())")->execute([$bindingId,$client,$customer,mp_cbp_binding_sha256($bindingId),$requestId]);
        $p->prepare("INSERT INTO customer_physical_binding_aliases (tenant_id,binding_id,agent_id,agent_uid_sha256,evidence_kind,owner_request_id,attested_by_user_id,attested_by_role,created_at)
            VALUES (1,?,?,?,'owner_declared_new_computer',?,1,'admin',UTC_TIMESTAMP())")->execute([$bindingId,$prIds[$n],hash('sha256',strtolower($uuid($n))),$requestId]);
    }
    $p->exec('UPDATE agents SET is_archived=1 WHERE id='.$prIds[202]);
    $p->exec('UPDATE agents SET client_id=10 WHERE id='.$prIds[203]);
    $prWrites='SELECT (SELECT COUNT(*) FROM customer_benefit_owner_requests),(SELECT COUNT(*) FROM customer_benefit_owner_requests WHERE superseded_at IS NULL),
        (SELECT COUNT(*) FROM customer_physical_bindings),(SELECT COUNT(*) FROM customer_physical_binding_aliases),(SELECT COUNT(*) FROM audit_log)';

    // The request itself: one closed action, exactly four inputs, a signed single-use body.
    $prNew=['device_reference'=>$prRef[201],'request_key'=>str_repeat('d',32),'computer'=>'new_computer','same_as_device_reference'=>null];
    $prBody=json_encode(['action'=>'protection_request','scope'=>$scope,'input'=>$prNew],JSON_THROW_ON_ERROR);
    cp_check(mp_cp_request($prBody)['input']===$prNew,'protection request validates exactly four inputs');
    cp_check(cp_denied(static fn()=>mp_cp_request(str_replace('"protection_request"','"protection_requests"',$prBody))),'protection action list stays closed');
    foreach([
        'a missing input'=>array_diff_key($prNew,['same_as_device_reference'=>true]),
        'a fifth input'=>$prNew+['customer_id'=>$uuid(11)],
        'an unknown statement'=>['computer'=>'replacement']+$prNew,
        'same computer without the earlier record'=>['computer'=>'same_computer']+$prNew,
        'new computer naming an earlier record'=>['same_as_device_reference'=>$prRef[202]]+$prNew,
        'a malformed earlier record'=>['computer'=>'same_computer','same_as_device_reference'=>'202:'.str_repeat('a',63)]+$prNew,
        'a non-string request key'=>['request_key'=>1]+$prNew,
    ] as $name=>$bad) cp_check(cp_denied(static fn()=>mp_cp_request(json_encode(['action'=>'protection_request','scope'=>$scope,'input'=>$bad],JSON_THROW_ON_ERROR))),'protection request refuses '.$name);
    $prServer=['REQUEST_METHOD'=>'POST','REQUEST_URI'=>MP_CP_PATH,'HTTP_X_PORTAL_TIMESTAMP'=>(string)$now,'HTTP_X_PORTAL_NONCE'=>str_repeat('b',32)];
    $prServer['HTTP_X_PORTAL_SIGNATURE']=hash_hmac('sha256',mp_cp_preimage((string)$now,$prServer['HTTP_X_PORTAL_NONCE'],$prBody),$cfg['secret']);
    cp_check(cp_denied(static fn()=>mp_cp_auth($p,$cfg,str_replace('new_computer','same_computer',$prBody),$prServer,$now)),'a changed statement breaks the request signature');
    cp_check(cp_denied(static fn()=>mp_cp_auth($p,$cfg,$prBody,$prServer,$now+61)),'an expired protection request signature refuses');
    mp_cp_auth($p,$cfg,$prBody,$prServer,$now);
    cp_check(cp_denied(static fn()=>mp_cp_auth($p,$cfg,$prBody,$prServer,$now)),'a protection request nonce is single use');

    // The requester: the actual signed-in principal and role, rechecked by the real endpoint; no delegation.
    $prNonce=bin2hex(random_bytes(16));[$prStatus,$prReply]=$call('protection_request',$prNew,$scope,$prNonce);
    $prRow=$p->query("SELECT * FROM customer_benefit_owner_requests WHERE reference='".($prReply['result']['reference']??'')."'")->fetch(PDO::FETCH_ASSOC);
    cp_check($prStatus===200 && $prReply['result']['computer']==='new_computer' && $prReply['result']['state']==='recorded' && is_array($prRow)
        && $prRow['member_subject']==='t10u12' && $prRow['member_session_version']==='1.1' && $prRow['member_role']==='client_owner'
        && $prRow['identity_tenant']==='alpha' && $prRow['customer_id']===$uuid(10) && (int)$prRow['client_id']===10
        && (int)$prRow['agent_id']===$prIds[201] && $prRow['same_as_binding_id']===null && $prRow['superseded_at']===null,
        'real HTTP records the verified owner as the member for this computer');
    $prAfter=$p->query($prWrites)->fetch(PDO::FETCH_NUM);
    cp_check($call('protection_request',$prNew,$scope,$prNonce)[0]===401 && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$prAfter,'real HTTP protection nonce replay writes nothing');
    foreach(['client_staff','client_viewer'] as $role){
        $restricted=$scope;$restricted['role']=$role;
        [$prStatus,$prReply]=$call('protection_request',['request_key'=>str_repeat('e',32)]+$prNew,$restricted);
        cp_check($prStatus===403 && $prReply['reason']==='owner_request_refused' && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$prAfter,
            'real HTTP '.$role.' cannot record a protection request');
    }
    $delegated=$scope+['access'=>['reference'=>str_repeat('f',32),'generation'=>1,'identity_tenant_slug'=>'alpha','identity_role'=>'client_owner']];
    cp_check(cp_denied(static fn()=>mp_cbp_owner_request($p,$cfg,$delegated,['request_key'=>str_repeat('e',32)]+$prNew,$now))
        && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$prAfter,'delegated access cannot record a protection request');
    foreach(['revoked owner'=>['t10u13'=>'1.1'],'changed session generation'=>['t10u12'=>'2.1']] as $name=>$subjects){
        cp_feed($root,$subjects);
        [$prStatus,$prReply]=$call('protection_request',['request_key'=>str_repeat('e',32)]+$prNew,$scope);
        cp_check($prStatus===403 && $prReply['reason']==='identity_unavailable' && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$prAfter,
            'real HTTP '.$name.' records nothing');
    }
    cp_feed($root,['t10u12'=>'1.1','t10u13'=>'1.1']);
    $admin=$scope;$admin['subject']='t10u13';$admin['role']='client_admin';
    [$prStatus,$prReply]=$call('protection_request',['request_key'=>str_repeat('e',32)]+$prNew,$admin);
    $prAdmin=$p->query("SELECT * FROM customer_benefit_owner_requests WHERE reference='".($prReply['result']['reference']??'')."'")->fetch(PDO::FETCH_ASSOC);
    cp_check($prStatus===200 && is_array($prAdmin) && $prAdmin['member_subject']==='t10u13' && $prAdmin['member_role']==='client_admin'
        && $p->query('SELECT superseded_at FROM customer_benefit_owner_requests WHERE id='.(int)$prRow['id'])->fetchColumn()!==null,
        'a current administrator records a newer request; the earlier one is retained as superseded');

    // SAME-AS and isolation (A58): only this tenant's and this verified customer's binding; zero refusal writes.
    $prBefore=$p->query($prWrites)->fetch(PDO::FETCH_NUM);
    [$prStatus,$prReply]=$call('protection_request',['request_key'=>str_repeat('5',32),'computer'=>'same_computer','same_as_device_reference'=>$prRef[203]]+$prNew,$scope);
    cp_check($prStatus===404 && $prReply['reason']==='device_unavailable' && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$prBefore,
        'real HTTP refuses a computer reassigned from another customer as the earlier record');
    cp_feed($root);
    $prSame=['request_key'=>str_repeat('6',32),'computer'=>'same_computer','same_as_device_reference'=>$prRef[202]]+$prNew;
    $prOwned=mp_cbp_owner_request($p,$cfg,$scope,$prSame,$now);
    cp_check($prOwned['state']==='recorded'
        && $p->query("SELECT same_as_binding_id FROM customer_benefit_owner_requests WHERE reference='".$prOwned['reference']."'")->fetchColumn()===str_repeat('1',32),
        'an archived earlier record of this customer names its own binding');
    $prBefore=$p->query($prWrites)->fetch(PDO::FETCH_NUM);
    foreach([
        'another customer binding through a reassigned computer'=>$prRef[203],
        'the computer itself'=>$prRef[201],
        'a computer that was never bound'=>$prRef[205],
        'a reference signed for another customer'=>mp_cp_device_reference($prIds[203],mp_cp_binding($p,$cfg,$delta),$cfg['secret']),
        'a computer of another tenant'=>$prRef[204],
    ] as $name=>$sameAs) cp_check(cp_denied(static fn()=>mp_cbp_owner_request($p,$cfg,$scope,['request_key'=>str_repeat('7',32),'same_as_device_reference'=>$sameAs]+$prSame,$now))
        && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$prBefore,'same-as refuses '.$name.' with zero writes');
    $prRows=(int)$p->query('SELECT COUNT(*) FROM customer_benefit_owner_requests')->fetchColumn();
    cp_check(mp_cbp_owner_request($p,$cfg,$scope,$prSame,$now)===$prOwned && (int)$p->query('SELECT COUNT(*) FROM customer_benefit_owner_requests')->fetchColumn()===$prRows,
        'the same key and statement replay the original request');
    $prBefore=$p->query($prWrites)->fetch(PDO::FETCH_NUM);
    foreach([
        'a changed statement'=>['computer'=>'new_computer','same_as_device_reference'=>null]+$prSame,
        'another computer'=>['device_reference'=>$prRef[205]]+$prSame,
    ] as $name=>$changed) cp_check(cp_denied(static fn()=>mp_cbp_owner_request($p,$cfg,$scope,$changed,$now))
        && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$prBefore,'a replayed key with '.$name.' is refused with zero writes');
    $prGamma=mp_cp_binding($p,$cfg,$gamma);
    foreach([
        'another provider tenant cannot record a request'=>[$gamma,mp_cp_device_reference($prIds[204],$prGamma,$cfg['secret'])],
        'a tenant-1 computer is unavailable to a tenant-2 scope'=>[$gamma,mp_cp_device_reference($prIds[201],$prGamma,$cfg['secret'])],
        'a tenant-2 computer is unavailable to a tenant-1 scope'=>[$scope,$prRef[204]],
    ] as $name=>[$sc,$device]) cp_check(cp_denied(static fn()=>mp_cbp_owner_request($p,$cfg,$sc,['device_reference'=>$device,'request_key'=>str_repeat('8',32)]+$prNew,$now))
        && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$prBefore,$name.', with zero writes');

    // Staff notice: once per NEW request, after its commit; never for a replay or a refusal, and a notice
    // that throws never fails or undoes the request.
    $prNotices=[];
    $prNotify=static function(PDO $pdo,int $tenant,string $reference,string $kind)use(&$prNotices):void{
        $prNotices[]=[$tenant,$reference,$kind,$pdo->inTransaction()];
    };
    $prNotice=['device_reference'=>$prRef[205],'request_key'=>str_repeat('9',32),'computer'=>'new_computer','same_as_device_reference'=>null];
    $prFirst=mp_cbp_owner_request($p,$cfg,$scope,$prNotice,$now,$prNotify);
    cp_check($prFirst['state']==='recorded' && $prNotices===[[1,$prFirst['reference'],'owner',false]],
        'a new protection request notifies staff once, after its commit, naming only its tenant and reference');
    cp_check(mp_cbp_owner_request($p,$cfg,$scope,$prNotice,$now,$prNotify)===$prFirst && count($prNotices)===1,'a replayed request does not notify again');
    $restricted=$scope;$restricted['role']='client_staff';
    cp_check(cp_denied(static fn()=>mp_cbp_owner_request($p,$cfg,$restricted,['request_key'=>str_repeat('a9',16)]+$prNotice,$now,$prNotify))
        && cp_denied(static fn()=>mp_cbp_owner_request($p,$cfg,$scope,['device_reference'=>$prRef[204],'request_key'=>str_repeat('b9',16)]+$prNotice,$now,$prNotify))
        && count($prNotices)===1,'a refused request does not notify');
    $prThrow=static function():void{throw new RuntimeException('synthetic mail outage');};
    $prLater=mp_cbp_owner_request($p,$cfg,$admin,['request_key'=>str_repeat('c9',16)]+$prNotice,$now,$prThrow);
    cp_check($prLater['state']==='recorded'
        && $p->query("SELECT superseded_at FROM customer_benefit_owner_requests WHERE reference='".$prLater['reference']."'")->fetchColumn()===null,
        'a notice that throws never fails or undoes the committed request');

    // SBE (joint v2): the three closed employee actions through the real signed dispatcher. The ID reader is
    // off in this fixture, so this exercises the actor, storage and reader gates and the readback; the locked
    // flows run in customer_benefit_employee_attribution_mysql_test.php.
    $emFive=['device_reference'=>$prRef[201],'request_key'=>str_repeat('a',32),'computer'=>'new_computer','same_as_device_reference'=>null,
        'employee_reference'=>'eyJ'.str_repeat('a',3000).'.'.str_repeat('b',30).'.'.str_repeat('c',36)];
    $emChoices=['device_reference'=>$prRef[201],'cursor'=>null];
    cp_check(mp_cp_request(json_encode(['action'=>'employee_protection_request','scope'=>$scope,'input'=>$emFive]))['input']===$emFive
        && mp_cp_request(json_encode(['action'=>'employee_protection_status','scope'=>$scope,'input'=>$emFive]))['input']===$emFive
        && mp_cp_request(json_encode(['action'=>'employee_protection_choices','scope'=>$scope,'input'=>$emChoices]))['input']===$emChoices,
        'the three employee actions validate exactly their closed inputs');
    cp_check(cp_denied(static fn()=>mp_cp_request(json_encode(['action'=>'protection_request','scope'=>$scope,'input'=>$emFive]))),
        'the Family protection_request still refuses a fifth input');
    $emBefore=$p->query($prWrites)->fetch(PDO::FETCH_NUM);
    foreach(['client_staff','client_viewer'] as $role){
        $restricted=$scope;$restricted['role']=$role;
        foreach(['employee_protection_choices'=>$emChoices,'employee_protection_request'=>$emFive,'employee_protection_status'=>$emFive] as $action=>$input){
            [$emStatus,$emReply]=$call($action,$input,$restricted);
            cp_check($emStatus===403 && $emReply['reason']==='owner_request_refused' && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$emBefore,
                'real HTTP '.$role.' cannot use '.$action);
        }
    }
    [$emStatus,$emReply]=$call('employee_protection_request',$emFive,$scope);
    cp_check($emStatus===503 && $emReply['reason']==='protection_unavailable' && $p->query($prWrites)->fetch(PDO::FETCH_NUM)===$emBefore,
        'real HTTP: without the attribution table an employee request records nothing');
    $emMigration=file_get_contents(__DIR__.'/../db/migrations/2026-10-20_customer_benefit_employee_attributions.sql');
    cp_check(preg_match('/^CREATE TABLE IF NOT EXISTS customer_benefit_employee_attributions [(].*?^[)] ENGINE=InnoDB[^;]*;$/ms',$emMigration,$m)===1,
        'the attribution migration defines its table');
    $p->exec($m[0]);
    foreach(['cbea_owner_request_equal','cbea_immutable','cbea_retained'] as $trigger){
        cp_check(preg_match('/^CREATE TRIGGER '.$trigger.' .*?[$][$]$/ms',$emMigration,$m)===1,'the attribution migration defines '.$trigger);
        $p->exec(substr($m[0],0,-2));
    }
    $emWrites='SELECT (SELECT COUNT(*) FROM customer_benefit_owner_requests),(SELECT COUNT(*) FROM customer_benefit_employee_attributions),(SELECT COUNT(*) FROM audit_log)';
    $emBefore=$p->query($emWrites)->fetch(PDO::FETCH_NUM);
    foreach(['employee_protection_choices'=>$emChoices,'employee_protection_request'=>$emFive] as $action=>$input){
        [$emStatus,$emReply]=$call($action,$input,$scope);
        cp_check($emStatus===503 && $emReply['reason']==='employee_selection_unavailable' && $p->query($emWrites)->fetch(PDO::FETCH_NUM)===$emBefore,
            'real HTTP: the default-off ID reader makes '.$action.' unavailable with zero writes');
    }
    [$emStatus,$emReply]=$call('employee_protection_status',$emFive,$scope);
    cp_check($emStatus===200 && $emReply['result']===['reference'=>null,'computer'=>'new_computer','state'=>'absent']
        && $p->query($emWrites)->fetch(PDO::FETCH_NUM)===$emBefore,
        'real HTTP status readback answers authoritative absence while the reader is off, and writes nothing');
    [$emStatus,$emReply]=$call('employee_protection_status',['device_reference'=>$prRef[204]]+$emFive,$scope);
    cp_check($emStatus===404 && $emReply['reason']==='device_unavailable','real HTTP status readback refuses another tenant\'s computer');
    $emDelegated=$scope+['access'=>['reference'=>str_repeat('f',32),'generation'=>1,'identity_tenant_slug'=>'alpha','identity_role'=>'client_owner']];
    cp_check(cp_denied(static fn()=>mp_cbea_status($p,$cfg,$emDelegated,$emFive)) && cp_denied(static fn()=>mp_cbea_request($p,$cfg,$emDelegated,$emFive,$now))
        && $p->query($emWrites)->fetch(PDO::FETCH_NUM)===$emBefore,'delegated access cannot request or read back an employee attribution');
    $p->exec('DELETE FROM agents WHERE id IN ('.implode(',',$prIds).')');
} finally {proc_terminate($serverProcess);proc_close($serverProcess);}
foreach(['client_staff','client_viewer'] as $role) {
    $restricted=$scope; $restricted['role']=$role;
    cp_check(cp_denied(static fn()=>mp_cp_enrollment_create($p,$cfg,$restricted,['request_key'=>str_repeat('1',32),'platform'=>'windows'],$now)),$role.' cannot enroll');
}
$input=['request_key'=>str_repeat('1',32),'platform'=>'windows'];
$grant=mp_cp_enrollment_create($p,$cfg,$scope,$input,$now);
cp_check($grant['state']==='ready' && strtotime($grant['expires_at'])-$now===14400,'grant has exact four-hour lifetime');
cp_check(mp_cp_enrollment_create($p,$cfg,$scope,$input,$now)===$grant,'same request returns same grant');
$key=$p->query('SELECT * FROM enrollment_keys')->fetch();
cp_check(!str_contains(json_encode($grant),$key['key_value']),'issuance projection excludes credential');
cp_check(mp_cp_enrollment_guard($p,$key,$now,$feed),'new grant passes installer gate');
cp_check(!mp_cp_enrollment_guard($p,$key,$now,$feed,'mac') && !mp_cp_enrollment_guard($p,$key,$now,$feed,'linux'),'Windows grant cannot cross native installer routes');
$badFeed=$feed; $badFeed['snapshot']['authorizations']=[];
cp_check(!mp_cp_enrollment_guard($p,$key,$now,$badFeed),'revoked issuer prevents installer use');
$GLOBALS['CONFIG']['installer_delivery']['mode']='legacy';
cp_check(!mp_cp_enrollment_guard($p,$key,$now,$feed),'customer grant cannot downgrade to unsigned delivery');
$GLOBALS['CONFIG']['installer_delivery']['mode']='immutable';
$download=mp_cp_enrollment_action($p,$cfg,$scope,'enrollment_download',$grant['reference'],$now);
cp_check(str_starts_with($download['download_url'],'https://support.8westit.com/download.php?t=') && !str_contains($download['download_url'],$key['key_value']),'download contains signed share reference only');
$other=$scope; $other['customer_id']=$uuid(11); $other['identity_tenant_slug']='beta';
cp_check(mp_cp_enrollments($p,mp_cp_binding($p,$cfg,$other),$now)===[],'same-provider other customer cannot list grants');
cp_check(cp_denied(static fn()=>mp_cp_enrollment_action($p,$cfg,$other,'enrollment_revoke',$grant['reference'],$now)),'same-provider other customer cannot revoke grant');
$result=cp_enroll($root,$key['key_value'],$uuid(101));
cp_check(($result['ok']??false)===true,'canonical endpoint enrolls the scoped computer');
$key=$p->query('SELECT * FROM enrollment_keys')->fetch();
cp_check((int)$key['is_active']===0 && (int)$key['use_count']===1,'successful enrollment consumes exactly one key');
cp_check(mp_cp_enrollment_create($p,$cfg,$scope,$input,$now)['state']==='enrolled','issuance retry does not mint after consumption');
cp_check((cp_enroll($root,$key['key_value'],$uuid(102))['ok']??true)===false,'consumed grant cannot enroll a second computer');
cp_check((int)$p->query('SELECT COUNT(*) FROM agents')->fetchColumn()===1,'rejected replay leaves fleet unchanged');
$g2=mp_cp_enrollment_create($p,$cfg,$scope,['request_key'=>str_repeat('2',32),'platform'=>'windows'],$now);
$k2=$p->query('SELECT * FROM enrollment_keys ORDER BY id DESC LIMIT 1')->fetch();
mp_cp_enrollment_action($p,$cfg,$scope,'enrollment_revoke',$g2['reference'],$now);
cp_check(!mp_cp_enrollment_guard($p,$k2,$now,$feed),'explicit revocation stops an already downloaded ticket');
cp_check((cp_enroll($root,$k2['key_value'],$uuid(102))['ok']??true)===false,'revoked grant cannot enroll');
$g3=mp_cp_enrollment_create($p,$cfg,$scope,['request_key'=>str_repeat('3',32),'platform'=>'windows'],$now);
$k3=$p->query('SELECT * FROM enrollment_keys ORDER BY id DESC LIMIT 1')->fetch();
cp_check(!mp_cp_enrollment_guard($p,$k3,$now+14400,$feed),'expiry is closed at the exact boundary');
$p->exec('UPDATE enrollment_keys SET client_id=11 WHERE id='.(int)$k3['id']);
$moved=$p->query('SELECT * FROM enrollment_keys WHERE id='.(int)$k3['id'])->fetch();
cp_check(!mp_cp_enrollment_guard($p,$moved,$now,$feed),'client reassignment invalidates grant');
$p->exec('UPDATE enrollment_keys SET client_id=10 WHERE id='.(int)$k3['id']);
$p->exec("CREATE TRIGGER cp_receipt_fail BEFORE INSERT ON audit_log FOR EACH ROW BEGIN IF NEW.action='enrollment_receipt' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'; END IF; END");
cp_check((cp_enroll($root,$k3['key_value'],$uuid(103))['ok']??true)===false,'receipt failure refuses enrollment');
cp_check((int)$p->query('SELECT is_active FROM enrollment_keys WHERE id='.(int)$k3['id'])->fetchColumn()===1
    && (int)$p->query('SELECT COUNT(*) FROM agents')->fetchColumn()===1,'receipt failure rolls back key and device');
$p->exec('DROP TRIGGER cp_receipt_fail');
$p->prepare('INSERT INTO enrollment_keys(client_id,label,key_value) VALUES(?,?,?)')->execute([10,'Existing technician link',str_repeat('9',64)]);
$staff=$p->query('SELECT * FROM enrollment_keys ORDER BY id DESC LIMIT 1')->fetch();
cp_check(mp_cp_enrollment_guard($p,$staff,$now,$badFeed,'mac'),'existing staff link does not inherit customer-only gates');
cp_check((cp_enroll($root,$staff['key_value'],$uuid(104))['ok']??false)===true,'existing staff enrollment works after new schema is installed');
cp_check((int)$p->query('SELECT is_active FROM enrollment_keys WHERE id='.(int)$staff['id'])->fetchColumn()===1,'existing reusable staff link is not consumed');
$p->exec('DELETE FROM agents WHERE agent_uid="'.$uuid(104).'"');
// Two independent workers contend on the real tenant row; only one grant/key is minted.
$runner=$root.'/create.php';
file_put_contents($runner,'<?php require __DIR__."/lib/tenancy.php"; require __DIR__."/lib/customer_portal.php"; '
    .'$s=json_decode(base64_decode($argv[1]),true); $i=["request_key"=>str_repeat("4",32),"platform"=>"windows"]; '
    .'echo json_encode(mp_cp_enrollment_create(db(),mp_cp_config(cfg("customer_portal")),$s,$i,time()));');
$workers=[];
for($i=0;$i<2;$i++) {
    $proc=proc_open([PHP_BINARY,$runner,base64_encode(json_encode($scope))],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    fclose($pipes[0]); $workers[]=[$proc,$pipes];
}
$results=[];
foreach($workers as [$proc,$pipes]) {
    $out=stream_get_contents($pipes[1]); fclose($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
    if(proc_close($proc)!==0 || $err!=='') throw new RuntimeException('parallel fixture failed: '.substr($err,0,300));
    $results[]=json_decode($out,true,32,JSON_THROW_ON_ERROR);
}
cp_check($results[0]['reference']===$results[1]['reference'],'concurrent issuance returns one durable grant');
cp_check((int)$p->query('SELECT COUNT(*) FROM customer_portal_enrollments')->fetchColumn()===4,'concurrent issuance inserts only one grant');
$s=mp_cp_binding($p,$cfg,$scope); $devices=mp_cp_devices($p,$s,$cfg['secret'],0,$now);
cp_check(tenant_bound()===null&&!isset($devices['items'][0]['terminal_capabilities']),'legacy projection succeeds without ambient binding and leaves it absent');
tenant_bind((int)$s['tenant_id']);
cp_check(mp_cp_devices($p,$s,$cfg['secret'],0,$now)===$devices&&tenant_bound()===(int)$s['tenant_id'],'optional capability projection preserves the same verified caller binding');
tenant_unbind();tenant_bind(2);
try{mp_cp_devices($p,$s,$cfg['secret'],0,$now);cp_check(false,'projection forced another ambient tenant');}
catch(TenantBindInvalid){cp_check(tenant_bound()===2,'different existing tenant refuses and remains unchanged');}
tenant_unbind();
$p->exec('CREATE TABLE endpoint_shell_preferences(tenant_id INT UNSIGNED,tool_restrictions_json JSON,tool_revision INT) ENGINE=InnoDB');
foreach([null,(int)$s['tenant_id']] as $ambient){
    if($ambient!==null)tenant_bind($ambient);
    try{mp_cp_devices($p,$s,$cfg['secret'],0,$now);cp_check(false,'partial terminal schema was accepted');}
    catch(DesktopRefused $error){cp_check($error->reason==='terminal_upgrade_incomplete'&&tenant_bound()===$ambient,'capability probe exception preserves absent or matching ambient scope');}
    tenant_unbind();
}
$p->exec('DROP TABLE endpoint_shell_preferences');
cp_check(count($devices['items'])===1 && $devices['items'][0]['connection']==='waiting','enrollment is not mistaken for a later heartbeat');
cp_check(!str_contains(json_encode($devices),'auth_token') && !str_contains(json_encode($devices),'public_ip'),'device projection excludes private internals');
$deviceId=(int)explode(':',$devices['items'][0]['reference'])[0];
$inventoryAt=gmdate('Y-m-d H:i:s',$now-3600);
$p->prepare('INSERT INTO inventory(agent_id,updated_at,data_json) VALUES(?,?,?)')->execute([$deviceId,$inventoryAt,json_encode(['system'=>['ram_gb'=>15.8],'private'=>'not projected'])]);
$facts=mp_cp_devices($p,$s,$cfg['secret'],0,$now);
cp_check($facts['items'][0]['hardware']===['ram_gb'=>15.8,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-3600),'source'=>'agent_inventory'],'recorded RAM has its actual capture time and provenance');
cp_check(!str_contains(json_encode($facts),'not projected'),'hardware projection never returns unrelated inventory fields');
$p->prepare('UPDATE inventory SET updated_at=? WHERE agent_id=?')->execute([gmdate('Y-m-d H:i:s',$now+3600),$deviceId]);
cp_check(mp_cp_devices($p,$s,$cfg['secret'],0,$now)['items'][0]['hardware']===null,'future inventory is not presented as a known hardware fact');
$beta=$scope;$beta['customer_id']=$uuid(11);$beta['identity_tenant_slug']='beta';
$betaGrant=mp_cp_enrollment_create($p,$cfg,$beta,['request_key'=>str_repeat('5',32),'platform'=>'windows'],$now);
$betaKey=$p->query('SELECT * FROM enrollment_keys WHERE client_id=11')->fetch();
$p->beginTransaction();
$p->exec('DELETE FROM enrollment_keys WHERE client_id IN (SELECT id FROM clients WHERE id=11 AND tenant_id=1)');
cp_check((int)$p->query('SELECT COUNT(*) FROM customer_portal_enrollments WHERE client_id=11')->fetchColumn()===0,'customer secret cleanup also removes unusable grants');
$p->rollBack();
cp_check(mp_cp_enrollment_guard($p,$betaKey,$now,$feed),'rolled back customer deletion restores key and grant together');
$auditCount=(int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
$p->beginTransaction();
$p->exec('DELETE FROM enrollment_keys WHERE client_id IN (SELECT id FROM clients WHERE id=11 AND tenant_id=1)');
$p->exec('DELETE FROM clients WHERE id=11 AND tenant_id=1');$p->commit();
cp_check(!mp_cp_enrollment_guard($p,$betaKey,$now,$feed),'deleted customer can no longer use captured link');
cp_check((int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===$auditCount,'customer cleanup retains nonsecret audit events');
$audit=implode('', $p->query('SELECT detail FROM audit_log')->fetchAll(PDO::FETCH_COLUMN));
cp_check(!str_contains($audit,$k3['key_value']) && !str_contains($audit,$download['download_url']),'audit excludes credentials and links');
echo 'PASS customer portal MySQL: '.$checks." checks\n";
