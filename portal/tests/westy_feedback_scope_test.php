<?php
/** Real issuer verification and existing tenancy helpers in an owned, disposable SQLite fixture. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) { fwrite(STDERR,"Feedback scope checks require SQLite.\n"); exit(2); }
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'mp-feedback-scope-'.bin2hex(random_bytes(8));
$files=['auth.php','bootstrap.php','tenancy.php','client_dashboard.php','suite_preferences.php','suite_revocation.php','westy_feedback.php','private_file_cache.php','trusted_jwks.php'];
if (!mkdir($root.'/lib',0700,true) || !mkdir($root.'/config',0700)) exit(2);
register_shutdown_function(static function() use ($root,$files): void {
    foreach ($files as $file) @unlink($root.'/lib/'.$file);
    @unlink($root.'/config/config.php'); @rmdir($root.'/lib'); @rmdir($root.'/config'); @rmdir($root);
});
foreach ($files as $file) if (!copy(dirname(__DIR__).'/lib/'.$file,$root.'/lib/'.$file)) exit(2);
$syntheticSecret=str_repeat('synthetic-only-key-',4);
file_put_contents($root.'/config/config.php','<?php return '.var_export([
    'tenancy'=>['mode'=>'pool'],
    'suite_sso'=>['enabled'=>true,'issuer'=>'https://id.8westit.com','sso_secret'=>$syntheticSecret,'token_algorithms'=>['HS256'],'mfa_policy_mode'=>'report'],
],true).';');
require_once $root.'/lib/auth.php';
require_once $root.'/lib/westy_feedback.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,status TEXT);
    INSERT INTO tenants VALUES(1,'8west','House','active'),(11,'example-provider','Example','active'),(22,'other-provider','Other','active');
    CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER,suite_subject TEXT UNIQUE,role TEXT,is_active INTEGER);
    INSERT INTO users VALUES(7,11,'t11u7','tech',1),(8,22,'t22u8','admin',1);
    CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INTEGER,suite_customer_id TEXT);
    INSERT INTO clients VALUES(1,11,'11111111-1111-4111-8111-111111111111'),(2,22,'22222222-2222-4222-8222-222222222222'),(3,11,NULL);");
$claims=['iss'=>'https://id.8westit.com','sub'=>'t11u7','email'=>'synthetic@example.invalid','exp'=>time()+3600,
    '8west:tenant'=>'example-provider','8west:role'=>'msp_tech','8west:products'=>['milepost','safeharbor'],'8west:session_version'=>'1.2'];
$encode=static fn(string $value): string=>rtrim(strtr(base64_encode($value),'+/','-_'),'=');
$sign=static function(array $body) use ($encode,$syntheticSecret): string {
    $input=$encode(json_encode(['alg'=>'HS256','typ'=>'JWT'],JSON_THROW_ON_ERROR)).'.'.$encode(json_encode($body,JSON_THROW_ON_ERROR));
    return $input.'.'.$encode(hash_hmac('sha256',$input,$syntheticSecret,true));
};
$feed=['status'=>'ok','snapshot'=>['mode'=>'versioned','revoked'=>[],'authorizations'=>['t11u7'=>'1.2']]];
$passed=0;
$check=static function(string $label,bool $valid) use (&$passed): void {
    if (!$valid) throw new RuntimeException('FAIL '.$label);
    $passed++; echo 'ok '.$label."\n";
};
$refused=static function(callable $operation): bool { try { $operation(); return false; } catch (MpFeedbackException) { return true; } };
$token=$sign($claims);
$before=$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$scope=mp_feedback_scope_reply($pdo,$token,$feed);
$check('real signed scope returns only the current tenant stable customer IDs',$scope['customer_ids']===['11111111-1111-4111-8111-111111111111'] && $scope['subject']==='t11u7');
$check('scope reads do not create sessions, users or profile changes',session_status()===PHP_SESSION_NONE && $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===$before && $pdo->query('SELECT role FROM users WHERE id=7')->fetchColumn()==='tech');
foreach ([
    ['sub'=>'t11u999'],['8west:tenant'=>'other-provider'],['8west:role'=>'client_owner'],['8west:role'=>'msp_admin'],
    ['8west:products'=>['safeharbor']],['8west:session_version'=>'1.3'],['aud'=>'another-app'],['iss'=>'https://other.invalid'],['exp'=>time()-10],
] as $delta) $check('real scope refuses incompatible or stale signed authority '.implode(',',array_keys($delta)),
    $refused(static fn()=>mp_feedback_scope_reply($pdo,$sign(array_replace($claims,$delta)),$feed)));
$check('real scope refuses a tampered issuer signature',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token.'tampered',$feed)));
$check('real scope refuses revoked current subject',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token,array_replace($feed,['snapshot'=>['mode'=>'versioned','revoked'=>['t11u7'=>1],'authorizations'=>[]]]))));
$check('real scope refuses an unavailable current authorization feed',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token,['status'=>'unavailable'])));
$pdo->exec('UPDATE users SET is_active=0 WHERE id=7');
$check('existing global subject resolver never admits an inactive row',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token,$feed)));
$pdo->exec('UPDATE users SET is_active=1 WHERE id=7');
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=11");
$check('real scope refuses a suspended provider',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token,$feed)));
$pdo->exec("UPDATE tenants SET status='active' WHERE id=11");
$CONFIG['suite_sso']['mfa_policy_mode']='enforce';
$check('real scope preserves configured MFA enforcement',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token,$feed)));
$CONFIG['suite_sso']['mfa_policy_mode']='report';
$CONFIG['suite_sso']['enabled']=false;
$check('real scope preserves disabled issuer configuration',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token,$feed)));
$CONFIG['suite_sso']['enabled']=true;
class FeedbackScopeStatement extends PDOStatement
{
    protected function __construct(private PDO $connection) {}
    public function execute(?array $params=null): bool
    {
        $result=parent::execute($params);
        if (str_starts_with($this->queryString,'SELECT DISTINCT suite_customer_id') && !empty($GLOBALS['feedbackFlipRole'])) {
            $GLOBALS['feedbackFlipRole']=false;
            $this->connection->exec("UPDATE users SET role='admin' WHERE id=7");
        }
        return $result;
    }
}
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[FeedbackScopeStatement::class,[$pdo]]);
$GLOBALS['feedbackFlipRole']=true;
$check('current row authority is checked again after the client read',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token,$feed)));
$pdo->exec("UPDATE users SET role='tech' WHERE id=7");
mp_feedback_scope_request('{"contract":"westy-feedback-scope-v1"}');
$check('scope body cannot assert another tenant', $refused(static fn()=>mp_feedback_scope_request('{"contract":"westy-feedback-scope-v1","tenant_slug":"other-provider"}')));
$pdo->beginTransaction();
$insert=$pdo->prepare('INSERT INTO clients VALUES(?,11,?)');
for($index=1;$index<=10001;$index++) $insert->execute([$index+10,sprintf('%08x-3333-4333-8333-333333333333',$index)]);
$pdo->commit();
$check('scope overflow is unavailable instead of a silently incomplete authority',$refused(static fn()=>mp_feedback_scope_reply($pdo,$token,$feed)));
echo "$passed scope checks passed\n";
