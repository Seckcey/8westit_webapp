<?php
/** Execute actual page handlers behind a synthetic admitted-session boundary; never send mail. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/settings_access.php';
require_once __DIR__.'/page_head_standin.php';
define('MP_SINGLE_TENANT_ID', 1);
$auth = (string)file_get_contents(__DIR__.'/../lib/auth.php');
if (!preg_match('/^function auth_session_origin\(.*?^}/ms', $auth, $origin)) throw new RuntimeException('Auth fixture unavailable.');
eval($origin[0]);
$count=0;
function access_check(bool $ok,string $why):void { global $count; if (!$ok) throw new RuntimeException($why); ++$count; }
$user=['id'=>1,'tenant_id'=>1,'role'=>'admin','suite_subject'=>'t1u1'];
access_check(mp_settings_local_password($user,['auth_origin'=>'local']),'House-local recovery retained');
access_check(!mp_settings_local_password($user,['auth_origin'=>'sso']),'Issuer session cannot set a local password');
access_check(!mp_settings_local_password($user,['suite_subject'=>'t1u1']),'Legacy issuer session cannot set a local password');
access_check(!mp_settings_local_password(array_replace($user,['tenant_id'=>2]),['auth_origin'=>'local']),'External MSP has no local-password editor');
access_check(!mp_settings_platform(array_replace($user,['tenant_id'=>2])),'External admin is not platform operator');
access_check(!mp_settings_platform(array_replace($user,['role'=>'tech'])),'House technician is not platform operator');

$root=sys_get_temp_dir().'/mp-settings-handler-'.bin2hex(random_bytes(8));
mkdir($root.'/public',0700,true); mkdir($root.'/lib',0700);
$copies=['public/account.php','public/msp_settings.php','public/email_test.php','lib/settings_access.php','lib/msp_settings.php'];
foreach ($copies as $file) copy(__DIR__.'/../'.$file,$root.'/'.$file);
register_shutdown_function(static function()use($root,$copies):void {
    foreach (array_merge($copies,['lib/render.php','lib/mailer.php','lib/westy_perm.php','lib/user_accounts.php','lib/westy_capability_policy.php','run.php']) as $file) @unlink($root.'/'.$file);
    rmdir($root.'/public');rmdir($root.'/lib');rmdir($root);
});
$stub= <<<'PHP'
<?php
const MP_SINGLE_TENANT_ID=1;
function enforce_https():void {}
function require_login():array {return $GLOBALS['test_user'];}
function require_admin():array { $u=require_login();if($u['role']!=='admin'){http_response_code(403);exit('Denied');}return $u;}
function csrf_check():void {if(($_POST['csrf']??'')!=='synthetic-csrf'){http_response_code(403);exit('CSRF');}}
function csrf_token():string {return 'synthetic-csrf';}
function tenant_require():int {return (int)$GLOBALS['test_user']['tenant_id'];}
function e(mixed $v):string {return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function db():PDO {static $p;return $p??=new PDO('sqlite::memory:');}
function set_password(int $id,string $password):void {$GLOBALS['password_writes']++;}
function audit(...$args):void {}
function layout_header(...$args):void {}
function mp_nav_icon(string $name):string {return '<svg data-icon="'.$name.'"></svg>';}
function layout_footer(...$args):void {}
function mailer_send(...$args):bool {throw new RuntimeException('Mail must never be invoked.');}
PHP;
file_put_contents($root.'/lib/render.php',$stub."\n".page_head_source()."\n".$origin[0]);
file_put_contents($root.'/lib/mailer.php',"<?php\n");
// MSP settings asks Team's helper whether "removed" exists yet. This handler test has no users table,
// so the stand-in gives the answer the real helper gives when it cannot tell.
file_put_contents($root.'/lib/user_accounts.php',"<?php\nfunction mp_user_removal_support(PDO \$p,int \$tenantId):string {return 'unknown';}\n");
// MSP settings counts Westy's switches. This handler test has no Westy tables, so the stand-in answers
// the way the real reader does when Westy's storage is not installed: no policy, and no number shown.
file_put_contents($root.'/lib/westy_capability_policy.php',"<?php\nfunction westy_policy_read(PDO \$p,bool \$lock=false):?array {return null;}\n");
file_put_contents($root.'/lib/westy_perm.php', <<<'PHP'
<?php
function westy_permission_set(PDO $p,int $id,string $level,int $actor):void {$GLOBALS['westy_writes'][]=$level;}
function westy_permission_level(PDO $p,int $id):string {return 'ask';}
PHP);
file_put_contents($root.'/run.php', <<<'PHP'
<?php
$input=json_decode(base64_decode($argv[1]),true,16,JSON_THROW_ON_ERROR);
$GLOBALS['test_user']=$input['user']+['id'=>1,'username'=>'synthetic','password_hash'=>password_hash('old-password-123',PASSWORD_DEFAULT)];
$GLOBALS['password_writes']=0;$GLOBALS['westy_writes']=[];
$_SESSION=$input['session'];$_POST=$input['post'];$_SERVER['REQUEST_METHOD']=$input['method'];
register_shutdown_function(static function():void {echo "\n__TEST_STATE__".json_encode(['status'=>http_response_code()?:200,'password_writes'=>$GLOBALS['password_writes'],'westy_writes'=>$GLOBALS['westy_writes']]);});
require __DIR__.'/public/'.$input['page'];
PHP);
$run=static function(string $page,array $user,array $session,array $post=[],string $method='POST')use($root):array {
    $arg=base64_encode(json_encode(compact('page','user','session','post','method'),JSON_THROW_ON_ERROR));
    $pipes=[];$proc=proc_open([PHP_BINARY,$root.'/run.php',$arg],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($proc))throw new RuntimeException('Child process unavailable');
    fclose($pipes[0]);$html=stream_get_contents($pipes[1]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);
    if(proc_close($proc)!==0 || $error!=='')throw new RuntimeException('Handler failed: '.$error);
    [$html,$state]=explode('__TEST_STATE__',$html,2);return ['html'=>$html]+json_decode($state,true,16,JSON_THROW_ON_ERROR);
};
$password=['csrf'=>'synthetic-csrf','current'=>'old-password-123','new'=>'new-password-123','confirm'=>'new-password-123'];
foreach ([1,2] as $tenant) {
    foreach (['admin','tech','viewer'] as $role) {
        foreach ([['auth_origin'=>'local'],['auth_origin'=>'sso'],['suite_subject'=>'t1u1']] as $session) {
            $actor=['tenant_id'=>$tenant,'role'=>$role];
            $localRecovery=mp_settings_local_password($actor,$session);
            $r=$run('account.php',$actor,$session,[],'GET');
            access_check($r['status']===200 && $r['password_writes']===0 && $r['westy_writes']===[], 'Opening preferences remains read-only for every admitted role/session');
            access_check(substr_count($r['html'],'href="https://id.8westit.com/settings.php"')===1, 'One page-content entry to suite settings for local and suite sessions');
            access_check(str_contains($r['html'],'name="current"')===$localRecovery, 'Only house-local recovery renders its existing password form');
            access_check(str_contains($r['html'],'Manage supported passkeys, MFA and recovery in 8 West ID.')===!$localRecovery, 'Suite sessions retain sign-in recovery guidance');
            access_check(str_contains($r['html'],'Theme, density, contrast, motion, regional formats, notifications, avatar, default app, and Westy detail'), 'All sessions retain suite-preferences guidance');
            access_check(str_contains($r['html'],'name="section" value="westy_permission"') && str_contains($r['html'],'id="westy"'), 'Personal Westy form and direct fragment remain available');
        }
    }
}
foreach ([1,2] as $tenant) {
    $r=$run('account.php',['tenant_id'=>$tenant,'role'=>'admin'],['auth_origin'=>'sso'],$password);
    access_check($r['status']===403 && $r['password_writes']===0,'Direct issuer password POST refused');
    access_check(!str_contains($r['html'],'name="current"') && str_contains($r['html'],'identity provider'),'Issuer security guidance and no misleading form');
}
$r=$run('account.php',['tenant_id'=>1,'role'=>'tech'],['auth_origin'=>'local'],$password);
access_check($r['password_writes']===1 && str_contains($r['html'],'name="current"'),'Local technician password change remains supported');
$r=$run('account.php',['tenant_id'=>1,'role'=>'admin'],['auth_origin'=>'local'],array_replace($password,['csrf'=>'forged']));
access_check($r['status']===403 && $r['password_writes']===0,'Forged CSRF cannot set password');
$r=$run('account.php',['tenant_id'=>2,'role'=>'tech'],['auth_origin'=>'sso'],['csrf'=>'synthetic-csrf','section'=>'westy_permission','level'=>'ask']);
access_check($r['westy_writes']===['ask'] && $r['password_writes']===0,'Personal Ask survives issuer account ownership');
access_check(str_contains($r['html'],'role="status"') && str_contains($r['html'],'type="reset"'),'Successful save is announced and edits can be cancelled');
access_check(str_contains($r['html'],'My preferences') && str_contains($r['html'],'https://id.8westit.com/settings.php'),'Local and suite settings have distinct destinations');
foreach (['auto','yolo'] as $level) {
    $r=$run('account.php',['tenant_id'=>2,'role'=>'tech'],['auth_origin'=>'sso'],['csrf'=>'synthetic-csrf','section'=>'westy_permission','level'=>$level]);
    access_check($r['westy_writes']===[$level],'Automatic choices retain their exact existing saved value');
}
$r=$run('account.php',['tenant_id'=>2,'role'=>'tech'],['auth_origin'=>'sso'],['csrf'=>'synthetic-csrf','section'=>'westy_permission','level'=>'invalid']);
access_check($r['westy_writes']===[] && str_contains($r['html'],'role="alert"'),'Invalid choice has visible error and never writes');
$r=$run('msp_settings.php',['tenant_id'=>2,'role'=>'tech'],[],['csrf'=>'synthetic-csrf','recipients'=>'bad@example.invalid','version'=>'x']);
access_check($r['status']===403,'Direct technician recipient POST refused');
$r=$run('msp_settings.php',['tenant_id'=>2,'role'=>'admin'],[],['csrf'=>'synthetic-csrf','version'=>'x']);
access_check($r['status']===422,'Missing recipient field cannot implicitly clear a list');
access_check(str_contains($r['html'],'Reload current settings') && str_contains($r['html'],'role="alert"'),'Recipient failure provides an accessible reload path');
foreach (['GET','POST'] as $method) {
    $r=$run('email_test.php',['tenant_id'=>2,'role'=>'admin'],[],['csrf'=>'synthetic-csrf','to'=>'outside@example.invalid'],$method);
    access_check($r['status']===403,'External MSP cannot read global mail config or send a test');
}
echo "Settings access: $count checks passed\n";
