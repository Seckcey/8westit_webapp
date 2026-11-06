<?php
/** Real signed cache + configured JWT + storage/HTTP; synthetic data in disposable Unix fixtures. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid')) { fwrite(STDERR,"Unix PHP CLI required\n"); exit(1); }
define('MP_AUTH_HERMETIC_TEST', true);
$root = sys_get_temp_dir() . '/mp-suite-settings-' . bin2hex(random_bytes(8));
mkdir($root, 0700); mkdir($root.'/lib',0700); mkdir($root.'/config',0700); mkdir($root.'/cache',0700); mkdir($root.'/public',0700);
$cleanup = static function(string $path) use (&$cleanup,$root):void {
    if ($path !== $root && !str_starts_with($path,$root.'/')) throw new RuntimeException('Cleanup escaped');
    foreach (new DirectoryIterator($path) as $entry) {
        if ($entry->isDot()) continue;
        if ($entry->isDir() && !$entry->isLink()) $cleanup($entry->getPathname()); else unlink($entry->getPathname());
    }
    rmdir($path);
};
register_shutdown_function(static fn()=>$cleanup($root));
foreach (glob(__DIR__.'/../lib/*.php') as $file) copy($file,$root.'/lib/'.basename($file));
copy(__DIR__.'/../public/suite_milepost_settings.php',$root.'/public/suite_milepost_settings.php');
$secret = str_repeat('synthetic-jwt-',4); $feedSecret = str_repeat('synthetic-feed-',4);
$configuration = ['tenancy'=>['mode'=>'pool'],'alerts'=>['email_to'=>['original@example.invalid']],
    'suite_sso'=>['enabled'=>true,'issuer'=>'https://issuer.example.invalid','sso_secret'=>$secret,'token_algorithms'=>['HS256'],
        'authorization_feed_secret'=>$feedSecret,'revocation_cache_path'=>$root.'/cache/feed.json','session_version_mode'=>'strict','mfa_policy_mode'=>'report']];
file_put_contents($root.'/config/config.php','<?php return '.var_export($configuration,true).';');
require $root.'/lib/suite_milepost_settings.php';
$GLOBALS['__MP_AUTH_TEST_REVOCATION_FETCH'] = static function():never {throw new RuntimeException('Unexpected network/feed refresh');};
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
$mysql=getenv('MP_SETTINGS_MYSQL')==='YES';
if ($mysql) {
    $host=(string)getenv('MILEPOST_TEST_DB_HOST');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
    $dbUser=(string)getenv('MILEPOST_TEST_DB_USER');$dbPassword=(string)getenv('MILEPOST_TEST_DB_PASS');
    $base=(string)getenv('MILEPOST_TEST_DB_NAME');
    if ($host==='' || $dbUser==='' || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'
        || preg_match('/\A[a-zA-Z0-9_]*test[a-zA-Z0-9_]*\z/i',$base)!==1 || strlen($base)>35) throw new RuntimeException('Explicit disposable test DB required');
    $schema=$base.'_settings_'.bin2hex(random_bytes(5));$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
    $options[PDO::ATTR_EMULATE_PREPARES]=false;$adminPdo=new PDO($dsn,$dbUser,$dbPassword,$options);
    $adminPdo->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    register_shutdown_function(static fn()=>$adminPdo->exec("DROP DATABASE `$schema`"));
    $pdo=new PDO($dsn.';dbname='.$schema,$dbUser,$dbPassword,$options);
    $configuration['db']=['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$dbUser,'pass'=>$dbPassword,'charset'=>'utf8mb4'];
    file_put_contents($root.'/config/config.php','<?php return '.var_export($configuration,true).';');
} else $pdo=new PDO('sqlite::memory:',null,null,$options);
$pdo->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY,slug VARCHAR(80),status VARCHAR(20));
CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER,suite_subject VARCHAR(128),role VARCHAR(20),is_active INTEGER);
CREATE TABLE tenant_settings(tenant_id INTEGER PRIMARY KEY,alert_email_to TEXT,brand_revision INTEGER DEFAULT 7);
CREATE TABLE audit_log(tenant_id INTEGER,user_id INTEGER,agent_id INTEGER,action VARCHAR(80),detail TEXT,ip VARCHAR(80));
INSERT INTO tenants VALUES(1,'8west','active'),(2,'other-msp','active');
INSERT INTO users VALUES(11,1,'t91u11','admin',1),(12,1,'t91u12','tech',1),(21,2,'t72u21','admin',1);
INSERT INTO tenant_settings(tenant_id,alert_email_to) VALUES(1,'[\"ignored@example.invalid\"]'),(2,'[\"other@example.invalid\"]');");
$passed=0;
function mps_check(string $name,bool $ok):void {global $passed;if(!$ok)throw new RuntimeException('FAIL '.$name);++$passed;}
function mps_refused(callable $call,string $reason, int $status):bool {
    try{$call();return false;}catch(MpSuiteSettingsException $error){return $error->reason===$reason&&$error->status===$status;}
}
$b64=static fn(string $value):string=>rtrim(strtr(base64_encode($value),'+/','-_'),'=');
$sign=static function(array $claims) use($secret,$b64):string {
    $input=$b64(json_encode(['alg'=>'HS256','typ'=>'JWT'])).'.'.$b64(json_encode($claims));
    return $input.'.'.$b64(hash_hmac('sha256',$input,$secret,true));
};
$claims=['iss'=>$configuration['suite_sso']['issuer'],'sub'=>'t91u11','email'=>'synthetic@example.invalid','exp'=>time()+3600,
    '8west:tenant'=>'8west','8west:role'=>'admin','8west:products'=>['milepost'],'8west:session_version'=>'1.2'];
$token=$sign($claims);
$feedPayload=['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],
    'authorization_count'=>3,'authorizations'=>[['sub'=>'t91u11','session_version'=>'1.2'],['sub'=>'t91u12','session_version'=>'1.2'],['sub'=>'t72u21','session_version'=>'1.2']]];
$writeFeed=static function(?array $value=null)use(&$feedPayload,$root,$feedSecret):void {
    $body=json_encode($value??$feedPayload,JSON_THROW_ON_ERROR);
    if(!suite_revocation_write_cache($root.'/cache/feed.json',time(),$body,hash_hmac('sha256',$body,$feedSecret)))throw new RuntimeException('Signed fixture cache write failed');
};
$writeFeed();
$request=['contract'=>MP_SUITE_SETTINGS_CONTRACT,'action'=>'discover','expected_subject'=>$claims['sub'],'request_nonce'=>mp_managed_customer_uuidv4()];
$call=static fn(array $r,?string $t=null):array=>mp_suite_settings_dispatch($pdo,$t??$token,json_encode($r,JSON_THROW_ON_ERROR));
$snapshot=static fn():string=>serialize([$pdo->query('SELECT * FROM tenant_settings ORDER BY tenant_id')->fetchAll(),$pdo->query('SELECT * FROM audit_log')->fetchAll()]);
$before=$snapshot();$discovery=$call($request);
mps_check('exact fixed admin discovery',$discovery['panels']===[['key'=>'alert_recipients','read'=>true,'write'=>true]]
    &&$discovery['actor_subject']==='t91u11'&&$discovery['request_nonce']===$request['request_nonce']&&is_int($discovery['read_at']));
$read=array_replace($request,['action'=>'read_alert_recipients']);$state=$call($read)['state'];
mps_check('house reader preserves ignored legacy array',$state['email_to']===['original@example.invalid']&&preg_match('/\A[a-f0-9]{64}\z/',$state['version'])===1);
mps_check('discovery/read do not write',$before===$snapshot()&&session_status()===PHP_SESSION_NONE&&tenant_bound()===null);
$save=array_replace($request,['action'=>'save_alert_recipients','expected_version'=>$state['version'],'recipients'=>'original@example.invalid','intent_id'=>mp_managed_customer_uuidv4()]);
$saved=$call($save);
mps_check('same effective value still explicitly opts house in',$saved['result']==='applied'&&$saved['intent_id']===$save['intent_id']
    &&$saved['state']['version']!==$state['version']&&json_decode($pdo->query('SELECT alert_email_to FROM tenant_settings WHERE tenant_id=1')->fetchColumn(),true)['contract']===MP_RECIPIENT_CONTRACT);
mps_check('captured committed state matches',$saved['state']===$call($read)['state']);
$before=$snapshot();mps_check('old rendered version is typed conflict',mps_refused(fn()=>$call($save),'stale_version',409)&&$before===$snapshot());
$save['expected_version']=$saved['state']['version'];$save['recipients']="alpha@example.invalid; beta@example.invalid\nalpha@example.invalid";
$saved=$call($save);mps_check('existing parser and count-only audit retained',$saved['state']['email_to']===['alpha@example.invalid','beta@example.invalid']
    &&json_decode($pdo->query("SELECT detail FROM audit_log WHERE action='msp_alert_recipients_changed'")->fetchAll(PDO::FETCH_COLUMN)[1],true)===['count'=>2]);
$save['expected_version']=$saved['state']['version'];$save['recipients']='';$saved=$call($save);
mps_check('explicit empty and unrelated column preserved',$saved['state']['email_to']===[]&&(int)$pdo->query('SELECT brand_revision FROM tenant_settings WHERE tenant_id=1')->fetchColumn()===7);
$other=array_replace($claims,['sub'=>'t72u21','8west:tenant'=>'other-msp','8west:role'=>'msp_admin']);
$otherRead=array_replace($read,['expected_subject'=>$other['sub']]);
mps_check('other MSP isolated',$call($otherRead,$sign($other))['state']['email_to']===['other@example.invalid']);
$tech=array_replace($claims,['sub'=>'t91u12','8west:role'=>'tech']);
mps_check('technician discovers no panel',$call(array_replace($request,['expected_subject'=>$tech['sub']]),$sign($tech))['panels']===[]);
mps_check('technician cannot read',mps_refused(fn()=>$call(array_replace($read,['expected_subject'=>$tech['sub']]),$sign($tech)),'not_permitted',403));
foreach (['owner','admin','msp_owner','msp_admin'] as $role) mps_check('existing admin role mapping '.$role,
    count($call($request,$sign(array_replace($claims,['8west:role'=>$role])))['panels'])===1);
foreach (['viewer','msp_viewer','client_owner','client_admin','client_staff','unknown'] as $role) mps_check('unadmitted role '.$role,
    mps_refused(fn()=>$call($request,$sign(array_replace($claims,['8west:role'=>$role]))),'not_permitted',403));
foreach ([['8west:tenant'=>'other-msp'],['8west:role'=>'tech'],['8west:products'=>['safeharbor']],['8west:session_version'=>null],['8west:session_version'=>'1.3']] as $delta)
    mps_check('original authority mismatch',mps_refused(fn()=>$call($request,$sign(array_replace($claims,$delta))),'not_permitted',403));
foreach ([['aud'=>'milepost'],['nonce'=>'oidc'],['azp'=>'milepost'],['iss'=>'https://foreign.invalid'],['exp'=>time()-1]] as $delta)
    mps_check('wrong token type/signature/time',mps_refused(fn()=>$call($request,$sign(array_replace($claims,$delta))),'sign_in',401));
mps_check('bad signature',mps_refused(fn()=>$call($request,$token.'x'),'sign_in',401));
$CONFIG['suite_sso']['sso_secret']='';
mps_check('missing configured verification key is unavailable',mps_refused(fn()=>$call($request),'authorization_unavailable',503));
$CONFIG['suite_sso']=$configuration['suite_sso'];
$missingVersion=$claims;unset($missingVersion['8west:session_version']);
mps_check('missing version refused',mps_refused(fn()=>$call($request,$sign($missingVersion)),'not_permitted',403));
// Exercise the configured RS256 path through an actual source-bound private JWKS cache.
$key=openssl_pkey_new(['private_key_bits'=>2048,'private_key_type'=>OPENSSL_KEYTYPE_RSA]);
if($key===false)throw new RuntimeException('Synthetic RSA key failed');
$details=openssl_pkey_get_details($key);
$jwks=['keys'=>[['kty'=>'RSA','kid'=>'synthetic-settings','alg'=>'RS256','use'=>'sig','n'=>$b64($details['rsa']['n']),'e'=>$b64($details['rsa']['e'])]]];
$url=$configuration['suite_sso']['issuer'].'/.well-known/jwks.json';$jwksPath=$root.'/cache/jwks.json';
if(\EightWest\Id\Security\TrustedJwks::load($url,$jwksPath,transport:static fn()=>['status'=>200,'body'=>json_encode($jwks)])===null)throw new RuntimeException('Synthetic JWKS cache failed');
$CONFIG['suite_sso']=array_replace($configuration['suite_sso'],['token_algorithms'=>['RS256'],'jwks_cache_path'=>$jwksPath]);
$unsigned=$b64(json_encode(['alg'=>'RS256','kid'=>'synthetic-settings'])).'.'.$b64(json_encode($claims));
if(!openssl_sign($unsigned,$signature,$key,OPENSSL_ALGO_SHA256))throw new RuntimeException('Synthetic signature failed');
$rsaToken=$unsigned.'.'.$b64($signature);
mps_check('configured RS256 admits only signed cached original actor',$call($request,$rsaToken)['actor_subject']===$claims['sub']);
mps_check('RS256-only config rejects HS256 downgrade',mps_refused(fn()=>$call($request),'sign_in',401));
$CONFIG['suite_sso']=$configuration['suite_sso'];
mps_check('comparison-only subject',mps_refused(fn()=>$call(array_replace($request,['expected_subject'=>'t91u12'])),'sign_in',401));
$CONFIG['suite_sso']['mfa_policy_mode']='enforce';
mps_check('MFA policy retained',mps_refused(fn()=>$call($request),'not_permitted',403));$CONFIG['suite_sso']['mfa_policy_mode']='report';
foreach (['extra'=>true,'tenant_id'=>2,'client_id'=>1,'workspace_binding'=>'invented'] as $key=>$value)
    mps_check('extra selector refused',mps_refused(fn()=>$call($request+[$key=>$value]),'invalid_request',400));
foreach (['{}','[]','null','{"contract":1,"contract":2}',str_replace('"action":','"action":"discover","\\u0061ction":',json_encode($request)),"{\"x\":\"\xff\"}"] as $raw)
    mps_check('strict JSON parser',mps_refused(fn()=>mp_suite_settings_request($raw),'invalid_request',400));
mps_check('body cap',mps_refused(fn()=>mp_suite_settings_request(str_repeat(' ',16385)),'invalid_request',413));
foreach (['not-an-email',implode(',',array_map(static fn($i)=>'e'.$i.'@example.invalid',range(1,41)))] as $bad) {
    $before=$snapshot();mps_check('recipient validation writes nothing',mps_refused(fn()=>$call(array_replace($save,['recipients'=>$bad])),'validation_failed',422)&&$before===$snapshot());
}
mps_check('recipient byte cap',mps_refused(fn()=>$call(array_replace($save,['recipients'=>str_repeat('a',8193)])),'validation_failed',422));
foreach ([['request_nonce'=>'ABCDEFAB-1234-4567-89ab-abcdefabcdef'],['request_nonce'=>1],['expected_subject'=>[]],['action'=>'receipt']] as $delta)
    mps_check('canonical request fields',mps_refused(fn()=>$call(array_replace($request,$delta)),'invalid_request',400));
foreach ([['expected_version'=>str_repeat('A',64)],['intent_id'=>'not-a-uuid'],['recipients'=>[]]] as $delta)
    mps_check('canonical save fields',mps_refused(fn()=>$call(array_replace($save,$delta)),'invalid_request',400));
$pdo->beginTransaction();
mps_check('provider refuses nested transaction without owning caller rollback',mps_refused(fn()=>$call($request),'settings_unavailable',503)&&$pdo->inTransaction());$pdo->rollBack();
$pdo->exec('UPDATE users SET is_active=0 WHERE id=11');
mps_check('preflight rejects inactive operator',mps_refused(fn()=>$call($request),'not_permitted',403));$pdo->exec('UPDATE users SET is_active=1 WHERE id=11');
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=2");
mps_check('preflight rejects suspended external MSP',mps_refused(fn()=>$call($otherRead,$sign($other)),'not_permitted',403));$pdo->exec("UPDATE tenants SET status='active' WHERE id=2");

// Bind as preflight would, change authority before entering the actual transaction.
$bound=mp_suite_settings_bind($pdo,$token,$claims['sub']);$save['expected_version']=$call($read)['state']['version'];$save['recipients']='race@example.invalid';
foreach (["UPDATE users SET role='tech' WHERE id=11","UPDATE users SET suite_subject='t91u99' WHERE id=11","UPDATE users SET tenant_id=2 WHERE id=11","UPDATE users SET is_active=0 WHERE id=11","UPDATE tenants SET slug='changed' WHERE id=1","UPDATE tenants SET status='suspended' WHERE id=1"] as $sql) {
    $pdo->exec($sql);$before=$snapshot();
    mps_check('locked actor exact recheck',mps_refused(fn()=>mp_suite_settings_run($pdo,$bound,$save),'not_permitted',403)&&$before===$snapshot()&&!$pdo->inTransaction());
    $pdo->exec("UPDATE users SET role='admin',suite_subject='t91u11',tenant_id=1,is_active=1 WHERE id=11; UPDATE tenants SET slug='8west',status='active' WHERE id=1");
}
$feedBad=$feedPayload;$feedBad['authorizations'][0]['session_version']='1.3';$writeFeed($feedBad);
mps_check('new published revocation rechecked inside transaction',mps_refused(fn()=>mp_suite_settings_run($pdo,$bound,$save),'not_permitted',403));$writeFeed();
// Wall-clock progress must not turn a future fixture into an allowed +60s snapshot.
foreach (['stale'=>time()-301,'future'=>time()+120,'older'=>$bound['generated_at']-1] as $case=>$generatedAt) {
    $bad=$feedPayload;$bad['generated_at']=gmdate('Y-m-d\TH:i:s\Z',$generatedAt);$writeFeed($bad);
    mps_check('freshness/future/monotonicity after admission: '.$case,mps_refused(fn()=>mp_suite_settings_run($pdo,$bound,$save),'authorization_unavailable',503));
}$writeFeed();
$cache=$root.'/cache/feed.json';$held=fopen($cache,'rb');if(!flock($held,LOCK_EX|LOCK_NB))throw new RuntimeException('fixture lock');
$started=microtime(true);$before=$snapshot();
mps_check('contended cache rolls back promptly',mps_refused(fn()=>mp_suite_settings_run($pdo,$bound,$save),'authorization_unavailable',503)
    &&microtime(true)-$started<1&&$snapshot()===$before&&!$pdo->inTransaction());flock($held,LOCK_UN);fclose($held);
unlink($cache);mps_check('missing cache refuses inside lock',mps_refused(fn()=>mp_suite_settings_run($pdo,$bound,$save),'authorization_unavailable',503));$writeFeed();
$envelope=json_decode(file_get_contents($cache),true);$envelope['signature']=str_repeat('0',64);
file_put_contents($cache,json_encode($envelope));
mps_check('tampered cache refuses inside lock',mps_refused(fn()=>mp_suite_settings_run($pdo,$bound,$save),'authorization_unavailable',503));$writeFeed();
$legacy=$feedPayload;unset($legacy['authorizations'],$legacy['authorization_count']);$writeFeed($legacy);
mps_check('legacy cache cannot authorize provider',mps_refused(fn()=>mp_suite_settings_run($pdo,$bound,$save),'authorization_unavailable',503));$writeFeed();
$CONFIG['alerts']['email_to']=['new-config@example.invalid'];
$pdo->exec("UPDATE tenant_settings SET alert_email_to='[]' WHERE tenant_id=1");
$old=tenant_scope(1,fn()=>mp_msp_recipient_state($pdo,1));$CONFIG['alerts']['email_to']=['changed-config@example.invalid'];
mps_check('fallback change invalidates original CAS',mps_refused(fn()=>$call(array_replace($save,['expected_version'=>$old['version']])),'stale_version',409));
$save['expected_version']=$call($read)['state']['version'];$before=$snapshot();
$pdo->exec($mysql ? "CREATE TRIGGER settings_audit_fail BEFORE INSERT ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic failure'"
    : "CREATE TRIGGER settings_audit_fail BEFORE INSERT ON audit_log BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
try{$call($save);throw new RuntimeException('Audit failure did not fail');}catch(PDOException){}
mps_check('audit failure rolls settings back',$before===$snapshot()&&!$pdo->inTransaction());$pdo->exec('DROP TRIGGER settings_audit_fail');
mps_check('scope cleaned and no local user/session provisioning',tenant_bound()===null&&session_status()===PHP_SESSION_NONE&&(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===3);
if ($mysql) require __DIR__.'/suite_milepost_settings_mysql.inc.php';
echo "Suite Milepost settings: $passed checks passed (".($mysql?'MySQL + HTTP':'SQLite').")\n";
