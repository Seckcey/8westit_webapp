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
require __DIR__.'/../../tools/deploy/customer_portal_enrollments_migration_contract.php';
cp_check(cpe_migration_snapshot($p,$schema)['recovery_state']==='S0','protected migration sees pristine prerequisites');
$applied=cpe_apply_statements($p,$schema,cpe_split_statements(cpe_exec_section($migration)));
cp_check($applied['post']['schema_ok'] && $applied['post']['row_count']===0,'protected apply verifies exact empty table including CHECK expressions');
try {cpe_apply_statements($p,$schema,cpe_split_statements(cpe_exec_section($migration))); $refused=false;}
catch(UnexpectedValueException $e){$refused=$e->getMessage()==='existing final schema';}
cp_check($refused,'protected reapply requires existing release receipt');
$p->exec('ALTER TABLE customer_portal_enrollments DROP CHECK ck_cpe_expiry, ADD CONSTRAINT ck_cpe_expiry CHECK (expires_at > created_at)');
cp_check(cpe_migration_snapshot($p,$schema)['drift'],'weakened expiry expression is detected as drift');
$p->exec('ALTER TABLE customer_portal_enrollments DROP CHECK ck_cpe_expiry, ADD CONSTRAINT ck_cpe_expiry CHECK (expires_at > created_at AND TIMESTAMPDIFF(SECOND, created_at, expires_at) <= 14400)');
$restored=cpe_migration_snapshot($p,$schema);
cp_check($restored['schema_ok'],'exact expiry restored: '.json_encode(['snapshot'=>$restored,'checks'=>cpe_table_signature($p,$schema)['checks']]));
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
