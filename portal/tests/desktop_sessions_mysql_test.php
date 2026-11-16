<?php
/** Synthetic real-MySQL authority/one-use/Stop proof. Never point at an application DB. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$host=getenv('MILEPOST_TEST_DB_HOST');$base=getenv('MILEPOST_TEST_DB_NAME');
if(!$host||!preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D',(string)$base)||getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES')exit(2);
$schema=$base.'_desktop_'.bin2hex(random_bytes(3));$root=sys_get_temp_dir().'/mp-desktop-'.bin2hex(random_bytes(5));
mkdir($root.'/lib',0700,true);mkdir($root.'/config',0700,true);
foreach(glob(__DIR__.'/../lib/*.php') as $file)copy($file,$root.'/lib/'.basename($file));
$policy=getenv('WESTY_POLICY_SOURCE');
if(is_string($policy)&&is_file($policy))copy($policy,$root.'/lib/westy_capability_policy.php');
$tenancy=getenv('WESTY_TENANCY_SOURCE');
if(is_string($tenancy)&&is_file($tenancy))copy($tenancy,$root.'/lib/tenancy.php');
$ownership=getenv('WESTY_OWNERSHIP_SOURCE');
if(is_string($ownership)&&is_file($ownership))copy($ownership,$root.'/lib/customer_device_ownership.php');
if(!is_file($root.'/lib/westy_capability_policy.php'))throw new RuntimeException('Actual device-policy dependency required');
$config=['db'=>['host'=>$host,'port'=>3306,'name'=>$schema,'user'=>'root','pass'=>getenv('MILEPOST_TEST_DB_PASS')?:'','charset'=>'utf8mb4'],
 'tenancy'=>['mode'=>'pool'],'app_secret'=>str_repeat('d',64),
 'desktop_companion'=>['service_secret'=>str_repeat('a',64),'portal_origin'=>'https://safeharbor.8westit.com',
  'native_origin'=>'https://support.8westit.com','volatile_directory'=>'/run/8west-westy-test','poll_hold_ms'=>8000],
 'customer_portal'=>['enabled'=>true,'secret'=>str_repeat('e',64),'provider_slugs'=>['8west','other']],
 'suite_sso'=>['issuer'=>'https://identity.invalid','authorization_feed_secret'=>str_repeat('f',64),
  'revocation_url'=>'https://identity.invalid/suite-revocations.php','revocation_cache_path'=>$root.'/feed.json','session_version_mode'=>'strict']];
file_put_contents($root.'/config/config.php','<?php return '.var_export($config,true).';');
$p=new PDO('mysql:host='.$host,$config['db']['user'],$config['db']['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$p->exec('CREATE DATABASE `'.$schema.'`');$p->exec('USE `'.$schema.'`');
register_shutdown_function(static function()use($p,$schema,$root){
 if($p->inTransaction())$p->rollBack();$p->exec('DROP DATABASE IF EXISTS `'.$schema.'`');
 foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $item)
  $item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());rmdir($root);
});
foreach([
 'CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,slug VARCHAR(40),status VARCHAR(20))',
 'CREATE TABLE clients(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,name VARCHAR(128),notes TEXT,suite_customer_id CHAR(36))',
 'CREATE TABLE managed_customer_identity_bindings(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))',
 'CREATE TABLE agents(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,client_id INT UNSIGNED,hostname VARCHAR(128),display_name VARCHAR(128),os_name VARCHAR(128),is_archived INT DEFAULT 0,isolated INT DEFAULT 0)',
 'CREATE TABLE service_nonces(nonce CHAR(32) PRIMARY KEY)',
 'CREATE TABLE westy_tenant_policies(tenant_id INT UNSIGNED PRIMARY KEY,revision BIGINT UNSIGNED,capabilities_json JSON)',
 'CREATE TABLE westy_automatic_intake(tenant_id INT UNSIGNED,revision BIGINT UNSIGNED,after_alert_id BIGINT UNSIGNED,stopped INT)',
 'CREATE TABLE westy_automatic_queue_origins(tenant_id INT UNSIGNED,queue_id CHAR(36),policy_revision BIGINT UNSIGNED)',
 'CREATE TABLE jobs(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,agent_id INT UNSIGNED,job_type VARCHAR(24),status VARCHAR(24),exit_code INT NULL,picked_at DATETIME NULL,finished_at DATETIME NULL)',
 'CREATE TABLE repair_executions(tenant_id INT UNSIGNED,agent_id INT UNSIGNED,job_id INT UNSIGNED,generation INT,refused_at DATETIME NULL,delivered_at DATETIME NULL,expires_at DATETIME)',
 'CREATE TABLE westy_diag_sessions(id INT PRIMARY KEY,tenant_id INT UNSIGNED,agent_id INT UNSIGNED,status VARCHAR(24),closed_at DATETIME NULL,workflow_key CHAR(36) NULL)',
 'CREATE TABLE westy_alert_workflows(id CHAR(36) PRIMARY KEY,tenant_id INT UNSIGNED,agent_id INT UNSIGNED,session_id INT,remote_state VARCHAR(24),pending_payload JSON NULL,tenant_slug VARCHAR(63),customer_id CHAR(36),ticket_id INT,remote_version INT,alert_id INT)',
] as $sql)$p->exec($sql.' ENGINE=InnoDB');
$p->exec(file_get_contents(__DIR__.'/../db/migrations/desktop_interactive_sessions_v1.sql'));
$uuid=static fn(int $n)=>sprintf('00000000-0000-4000-8000-%012d',$n);
$p->exec("INSERT INTO tenants VALUES(1,'8west','active'),(2,'other','active')");
foreach([[10,1,'alpha'],[11,1,'beta'],[20,2,'gamma']] as [$id,$tenant,$slug]){
 $p->prepare('INSERT INTO clients VALUES(?,?,?,?,?)')->execute([$id,$tenant,$slug,'',$uuid($id)]);
 $p->prepare('INSERT INTO managed_customer_identity_bindings VALUES(?,?,?)')->execute([$tenant,$uuid($id),$slug]);
}
$p->exec("INSERT INTO agents VALUES(1,1,10,'Synthetic PC','','Windows 11',0,0)");
require $root.'/lib/tenancy.php';require $root.'/lib/desktop_service.php';require $root.'/lib/desktop_native.php';
$checks=0;
function dx_check(bool $ok,string $name):void{global $checks;if(!$ok)throw new RuntimeException('FAIL '.$name);$checks++;}
function dx_denied(callable $run):bool{try{$run();return false;}catch(DesktopRefused|CustomerPortalRefused){return true;}}
function dx_feed(array $subjects=['t10u12'=>'1.1','t10u13'=>'1.1']):void{
 global $root;$body=json_encode(['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],
 'authorization_count'=>count($subjects),'authorizations'=>array_map(static fn($s,$v)=>['sub'=>$s,'session_version'=>$v],array_keys($subjects),array_values($subjects))]);
 if(!suite_revocation_write_cache($root.'/feed.json',time(),$body,hash_hmac('sha256',$body,str_repeat('f',64))))throw new RuntimeException('feed');
}
dx_feed();tenant_bind(1);
$payload=desktop_transient_put(['private'=>'synthetic pixels']);
dx_check(desktop_transient_take($payload)['private']==='synthetic pixels','volatile one-use payload');
dx_check(dx_denied(fn()=>desktop_transient_take($payload)),'volatile replay denied');
$payload=desktop_transient_put(['private'=>'synthetic expired pixels']);
touch(desktop_transient_directory().'/'.$payload,time()-31);
dx_check(desktop_transient_prune()===1&&!is_file(desktop_transient_directory().'/'.$payload),'abandoned payload pruned');
$payloads=[];$full=false;
try{for($i=0;$i<8;$i++)$payloads[]=desktop_transient_put(['private'=>str_repeat('x',3500000)]);}
catch(DesktopRefused $error){$full=$error->reason==='transient_unavailable';}
dx_check($full,'bounded tmpfs capacity fails closed');
foreach($payloads as $payload)desktop_transient_forget($payload);
dx_check(count(glob(desktop_transient_directory().'/*'))===0,'failed partial payload and prior allocations cleaned');
$original=$GLOBALS['CONFIG']['desktop_companion']['volatile_directory'];
$GLOBALS['CONFIG']['desktop_companion']['volatile_directory']=$root;
dx_check(dx_denied(fn()=>desktop_transient_put(['private'=>'must not touch disk'])),'disk fallback forbidden');
$GLOBALS['CONFIG']['desktop_companion']['volatile_directory']=$original;
$scope=['provider_slug'=>'8west','customer_id'=>$uuid(10),'identity_tenant_slug'=>'alpha','subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner'];
$pairInput=['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001','logon_sid'=>'S-1-5-5-1-2','windows_session'=>1,'companion_version'=>'0.1.0'];
$priorPair=desktop_pair($p,['id'=>1,'tenant_id'=>1],$pairInput);
dx_check(is_string($priorPair['pairing_id'])&&strlen($priorPair['pairing_id'])===32,'existing companion 0.1.0 can still pair');
$p->prepare('DELETE FROM desktop_interactive_sessions WHERE session_id=?')->execute([$priorPair['pairing_id']]);
foreach(['0.1.3','0.2.0','0.1.1-preview','',null,1] as $unsupportedVersion){
    $before=(int)$p->query('SELECT COUNT(*) FROM desktop_interactive_sessions')->fetchColumn();
    dx_check(dx_denied(fn()=>desktop_pair($p,['id'=>1,'tenant_id'=>1],array_replace($pairInput,['companion_version'=>$unsupportedVersion])))
        &&(int)$p->query('SELECT COUNT(*) FROM desktop_interactive_sessions')->fetchColumn()===$before,
        'unknown or malformed companion version cannot create a pairing: '.json_encode($unsupportedVersion));
}
$pair=desktop_pair($p,['id'=>1,'tenant_id'=>1],array_replace($pairInput,['companion_version'=>'0.1.1']));
dx_check(is_string($pair['pairing_id'])&&strlen($pair['pairing_id'])===32,'reserved companion 0.1.1 pairs through unchanged identity authority');
$sid=$pair['pairing_id'];$cap=$pair['native_capability'];
tenant_unbind();
dx_check(desktop_native_session($p,$cap,$sid)['tenant_id']===1&&tenant_bound()===null,'credential resolver discovers one tenant without ambient binding');
dx_check(dx_denied(fn()=>desktop_native_session($p,$cap,str_repeat('0',32))),'valid capability cannot select a different pairing');
$p->prepare("UPDATE desktop_interactive_sessions SET state='revoked' WHERE session_id=?")->execute([$sid]);
dx_check(dx_denied(fn()=>desktop_native_session($p,$cap,$sid)),'revoked capability cannot resolve a tenant');
$p->prepare("UPDATE desktop_interactive_sessions SET state='pairing',expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE session_id=?")->execute([$sid]);
dx_check(dx_denied(fn()=>desktop_native_session($p,$cap,$sid)),'expired capability cannot resolve a tenant');
$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()+INTERVAL 30 MINUTE WHERE session_id=?')->execute([$sid]);
$scopeMissing=false;
try{desktop_agent($p,1,1);}catch(TenantScopeMissing){$scopeMissing=true;}
dx_check($scopeMissing,'ordinary desktop query refuses before native tenant binding');
// Simulate a damaged uniqueness constraint: discovery must never take the first
// credential match across tenants, even when the database constraint is absent.
$duplicate=$p->query('SELECT * FROM desktop_interactive_sessions')->fetch();$duplicate['session_id']=str_repeat('9',32);$duplicate['tenant_id']=2;
$p->exec('ALTER TABLE desktop_interactive_sessions DROP INDEX desktop_native_capability');
try{
    $p->prepare('INSERT INTO desktop_interactive_sessions (`'.implode('`,`',array_keys($duplicate)).'`) VALUES('.implode(',',array_fill(0,count($duplicate),'?')).')')->execute(array_values($duplicate));
    dx_check(dx_denied(fn()=>desktop_native_session($p,$cap,$sid)),'ambiguous cross-tenant capability refuses without choosing a row');
}finally{
    $p->prepare('DELETE FROM desktop_interactive_sessions WHERE session_id=?')->execute([$duplicate['session_id']]);
    $p->exec('ALTER TABLE desktop_interactive_sessions ADD UNIQUE KEY desktop_native_capability (native_capability_hash)');
}
tenant_bind(1);
dx_check(dx_denied(fn()=>desktop_session($p,$sid,2,10)),'bound tenant cannot select a foreign desktop scope');
$svc=static fn(string $action,array $input,array $actor=[])=>desktop_service_dispatch($p,['action'=>$action,'scope'=>$actor?:$scope,'input'=>$input]);
$native=static fn(string $op,array $data=[])=>desktop_native_dispatch($p,$cap,['contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$sid,'operation'=>$op,'data'=>$data]);
dx_check($native('poll')['state']==='pairing','no capture before binding');
$p->exec('UPDATE agents SET client_id=11 WHERE id=1');
dx_check(dx_denied(fn()=>$native('poll')),'native capability cannot survive device reassignment');
$p->exec('UPDATE agents SET client_id=10 WHERE id=1');
dx_check(dx_denied(fn()=>desktop_native_session($p,str_repeat('0',64),$sid)),'wrong native capability denied');
$body=json_encode(['action'=>'state','scope'=>$scope,'input'=>['session_id'=>$sid]],JSON_THROW_ON_ERROR);
$timestamp=(string)time();$nonce=bin2hex(random_bytes(16));
$server=['REQUEST_METHOD'=>'POST','REQUEST_URI'=>MP_DESKTOP_SERVICE_PATH,'HTTP_X_PORTAL_TIMESTAMP'=>$timestamp,'HTTP_X_PORTAL_NONCE'=>$nonce,
 'HTTP_X_PORTAL_SIGNATURE'=>hash_hmac('sha256',desktop_service_preimage($timestamp,$nonce,$body),str_repeat('a',64))];
desktop_service_auth($p,$body,$server,time());
dx_check(dx_denied(fn()=>desktop_service_auth($p,$body,$server,time())),'signed service replay denied');
$server['HTTP_X_PORTAL_NONCE']=bin2hex(random_bytes(16));
dx_check(dx_denied(fn()=>desktop_service_auth($p,$body,$server,time())),'changed nonce signature denied');
$wrong=$scope;$wrong['customer_id']=$uuid(11);$wrong['identity_tenant_slug']='beta';
dx_check(dx_denied(fn()=>$svc('bind',['session_id'=>$sid],$wrong)),'cross-client pairing denied');
dx_check($svc('bind',['session_id'=>$sid])['state']==='paired','bound verified actor');
$other=$scope;$other['subject']='t10u13';
dx_check(dx_denied(fn()=>$svc('state',['session_id'=>$sid],$other)),'private actor session denied');
$start=['session_id'=>$sid,'request_key'=>str_repeat('1',32),'conversation_id'=>str_repeat('2',32),'origin_channel'=>'portal',
 'intent'=>'Find the help page','display_name'=>'Synthetic User','allowed_origins'=>['https://example.com']];
$state=$svc('start',$start);$task=$state['task_id'];$grant=$native('poll')['grant'];$epoch=$grant['epoch'];
dx_check($grant['display_name']==='Synthetic User','exact user visible at consent');
dx_check($svc('start',$start)['task_id']===$task,'idempotent start');
dx_check(dx_denied(fn()=>$svc('start',array_replace($start,['intent'=>'different']))),'changed start key denied');
$identity=['session_id'=>$sid,'task_id'=>$task];$local=['task_id'=>$task,'epoch'=>$epoch];
dx_check(dx_denied(fn()=>$svc('observe',$identity+['request_key'=>str_repeat('3',32)])),'no observe before local consent');
$native('consent',$local+['window'=>'123','process_id'=>45,'application'=>'notepad']);
$lease=$native('lease');
dx_check($lease['state']==='active'&&$lease['task_id']===$local['task_id']&&$lease['epoch']===$local['epoch'],'lease bound to exact consented task and epoch');
dx_feed(['t10u12'=>'2.1','t10u13'=>'1.1']);
dx_check(dx_denied(fn()=>$native('poll')),'native input refuses stale actor session binding');
dx_feed();
$request=str_repeat('3',32);$svc('observe',$identity+['request_key'=>$request]);
dx_check($native('poll')['observe']===true,'observe delivered only after consent');
$observation=['observation_id'=>str_repeat('4',32),'observed_at'=>time(),'window'=>'123','process_id'=>45,'application'=>'notepad',
 'left'=>0,'top'=>0,'width'=>100,'height'=>100,'dpi'=>96,'browser_origin'=>null,'sensitive'=>false,'available'=>true,'reason'=>null,'elements'=>[], 'image_png'=>null];
$native('observation',$local+['request_id'=>$request,'observation'=>$observation]);
$observed=$svc('observation',$identity+['request_key'=>$request]);
dx_check($observed['observation']===$observation,'private observation delivered');
dx_check(dx_denied(fn()=>$svc('observation',$identity+['request_key'=>$request])),'observation one use');
$parameters=['kind'=>'type','observation_id'=>$observation['observation_id'],'x'=>null,'y'=>null,'amount'=>null,'text'=>'synthetic private typed text','key'=>null,'url'=>null,'effect'=>'Enter synthetic words'];
$p->exec("INSERT INTO jobs VALUES(1,1,1,'powershell','running',NULL,UTC_TIMESTAMP(),NULL)");
$p->exec("INSERT INTO repair_executions VALUES(1,1,1,1,NULL,UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 1 MINUTE)");
dx_check(!dx_denied(fn()=>desktop_transaction($p,static function()use($p,$parameters):void{
    $session=$p->query("SELECT * FROM desktop_interactive_sessions WHERE state='active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    desktop_execution_clear($p,$session,$parameters);
})),'missing optional guard permits new authorized desktop work despite unresolved history');
dx_check($native('lease')['state']==='active','unresolved SYSTEM work preserves observation lease');
$readAction=array_replace($parameters,['kind'=>'focus','text'=>null,'effect'=>'Read selected window']);
dx_check(!desktop_action_mutates($readAction)&&!desktop_action_mutates(['kind'=>'navigate'])&&!desktop_action_mutates(['kind'=>'scroll']),'read navigation remains eligible during conflict');
$p->exec("UPDATE jobs SET status='done',exit_code=0,finished_at=UTC_TIMESTAMP() WHERE id=1");
$key=str_repeat('5',32);$queued=$svc('action',$identity+['request_key'=>$key,'action'=>$parameters]);
dx_check($svc('action',$identity+['request_key'=>$key,'action'=>$parameters])['action_id']===$queued['action_id'],'action idempotency');
dx_check((int)$p->query('SELECT COUNT(*) FROM repair_executions')->fetchColumn()===1,'cleared execution preserves durable history while admitting action');
dx_check(!str_contains(json_encode($p->query('SELECT * FROM desktop_interactive_actions')->fetchAll()),'synthetic private typed text'),'raw typing absent from SQL');
$delivered=$native('poll')['action'];
dx_check($delivered['text']===$parameters['text'],'exact private action delivered');
dx_check(!isset($native('poll')['action']),'claimed action never redelivered');
dx_check(dx_denied(fn()=>$native('approval',$local+['action_id'=>$delivered['action_id'],'fingerprint'=>str_repeat('0',64)])),'altered approval denied');
$native('approval',$local+['action_id'=>$delivered['action_id'],'fingerprint'=>desktop_action_fingerprint($delivered)]);
$result=['contract'=>MP_DESKTOP_CONTRACT,'session_id'=>$sid,'task_id'=>$task,'epoch'=>$epoch,'action_id'=>$delivered['action_id'],
 'state'=>'executed','reason'=>null,'finished_at'=>time(),'observation'=>null];
$native('result',$result);
dx_check($svc('result',$identity+['action_id'=>$delivered['action_id']])['state']==='executed','canonical result receipt');
dx_check(dx_denied(fn()=>$native('result',$result)),'result cannot replay');
$conflictKey=str_repeat('c',32);$blocked=$svc('action',$identity+['request_key'=>$conflictKey,'action'=>$parameters]);
$p->exec("UPDATE jobs SET status='running',exit_code=NULL,finished_at=NULL WHERE id=1");
$p->exec("INSERT INTO westy_diag_sessions VALUES(8,1,1,'active',NULL,NULL)");
$blockedPayload=$p->query("SELECT action_payload FROM desktop_interactive_actions WHERE state='queued'")->fetchColumn();
$GLOBALS['CONFIG']['desktop_companion']['volatile_directory']=$root;
try{
    dx_check(dx_denied(fn()=>desktop_transient_forget($blockedPayload)),'invalid volatile directory really prevents cleanup');
    dx_check(!isset($native('poll')['action']),'conflict appearing after queue prevents native claim even when cleanup fails');
}finally{$GLOBALS['CONFIG']['desktop_companion']['volatile_directory']=$original;}
dx_check($svc('result',$identity+['action_id'=>$blocked['action_id']])['state']==='refused','queued conflict has a terminal refusal receipt');
dx_check((int)$p->query("SELECT COUNT(*) FROM desktop_interactive_events WHERE event='transient_cleanup_required'")->fetchColumn()===1,'cleanup failure records content-free recovery evidence');
$p->exec("UPDATE jobs SET status='done',exit_code=0,finished_at=UTC_TIMESTAMP() WHERE id=1");
$p->exec('DELETE FROM westy_diag_sessions WHERE id=8');
dx_check($svc('action',$identity+['request_key'=>$conflictKey,'action'=>$parameters])['state']==='refused','cleared conflict cannot replay refused request');
dx_check(!isset($native('poll')['action']),'recovered storage and cleared conflict never dispatch the original request');
touch(desktop_transient_directory().'/'.$blockedPayload,time()-31);
dx_check(desktop_transient_prune()===1,'recovered volatile cleanup removes the abandoned payload');
$p->exec("INSERT INTO westy_diag_sessions VALUES(7,1,1,'active',NULL,NULL)");
dx_check(dx_denied(fn()=>$svc('action',$identity+['request_key'=>str_repeat('d',32),'action'=>$parameters])),'active same-device support session prevents mutation');
$read=$svc('action',$identity+['request_key'=>str_repeat('f',32),'action'=>$readAction]);
dx_check($native('poll')['action']['kind']==='focus','read navigation remains dispatchable during active support');
$native('result',array_replace($result,['action_id'=>$read['action_id']]));
$p->exec("UPDATE westy_diag_sessions SET status='done',closed_at=UTC_TIMESTAMP() WHERE id=7");
// Real DB history and actual ownership response validator. Only transport is
// synthetic here; the device-owner suite separately exercises signed HTTP.
$workflow=$uuid(70);$p->prepare('UPDATE westy_diag_sessions SET workflow_key=? WHERE id=7')->execute([$workflow]);
$p->prepare("INSERT INTO westy_alert_workflows VALUES(?,1,1,7,'resolved',NULL,'8west',?,42,1,5)")->execute([$workflow,$uuid(10)]);
$freshState='resolved';$freshTicket='resolved';$freshVersion=1;
$sender=static function(string $body)use(&$freshState,&$freshTicket,&$freshVersion):array{
    $request=json_decode($body,true);$states=[];
    foreach($request['workflows'] as $w)$states[]=['workflow_key'=>$w['workflow_key'],'customer_id'=>$w['customer_id'],
        'alert_key'=>$w['alert_key'],'ticket_id'=>$w['ticket_id'],'version'=>$freshVersion,'state'=>$freshState,'ticket_status'=>$freshTicket];
    return ['ok'=>true,'contract'=>'westy-device-ownership-v1','request_key'=>$request['request_key'],'states'=>$states];
};
$guard=static function(?callable $transport=null)use($p,$sid,$parameters,$sender):void{
    desktop_transaction($p,static function()use($p,$sid,$parameters,$sender,$transport):void{
        desktop_agent($p,1,1);$s=desktop_session($p,$sid,1,10);desktop_execution_clear($p,$s,$parameters,$transport??$sender);
    });
};
$guard();dx_check(true,'resolved support history passes fresh authoritative response');
$freshState='human_owned';$freshTicket='in_progress';$freshVersion=2;
dx_check(dx_denied(fn()=>$guard()),'reopened human takeover holds native mutation despite stored resolved state');
dx_check(dx_denied(fn()=>$guard(static fn(string $body):array=>['ok'=>false])),'support status failure cannot clear known takeover');
$freshState='resolved';$freshTicket='resolved';$freshVersion=3;$guard();
dx_check((int)$p->query('SELECT COUNT(*) FROM westy_alert_workflows')->fetchColumn()===1,'authoritative cleared takeover releases hold while preserving history');
// Keep later dispatch checks offline; retain the history fixture under a different
// synthetic device rather than exercising the real production transport.
$p->exec('UPDATE westy_alert_workflows SET agent_id=2');
$queued=$svc('action',$identity+['request_key'=>str_repeat('6',32),'action'=>$parameters]);
$native('poll');
$p->exec("UPDATE jobs SET status='running',exit_code=NULL,finished_at=NULL WHERE id=1");
dx_check($native('lease')['state']==='active','default Allow does not stop an authorized task because unresolved history appears');
$p->exec("UPDATE jobs SET status='done',exit_code=0,finished_at=UTC_TIMESTAMP() WHERE id=1");
$svc('stop',$identity);
dx_check($native('lease')['state']==='stopped','portal Stop closes native lease');
dx_check($svc('result',$identity+['action_id'=>$queued['action_id']])['state']==='unknown','in-flight Stop preserves uncertainty');
dx_check(!isset($native('poll')['action']),'Stop cannot replay');
$policy=westy_policy_defaults();$policy['computer_use']=false;
$p->prepare('INSERT INTO westy_tenant_policies VALUES(1,1,?)')->execute([json_encode($policy)]);
dx_check(dx_denied(fn()=>$svc('start',array_replace($start,['request_key'=>str_repeat('7',32)]))),'disabled control denies new task');
$wrong=$scope;$wrong['session_version']='2.1';dx_check(dx_denied(fn()=>$svc('state',['session_id'=>$sid],$wrong)),'session-version invalidation');
dx_check(!str_contains(json_encode($p->query('SELECT * FROM desktop_interactive_events')->fetchAll()),'synthetic private typed text'),'audit excludes typing');
require $root.'/lib/desktop_cleanup.php';
$stopped=$p->query('SELECT intent,display_name,target_json,last_observation_json FROM desktop_interactive_sessions')->fetch();
dx_check($stopped['intent']===''&&$stopped['display_name']===''&&$stopped['target_json']===null&&$stopped['last_observation_json']===null,'Stop immediately erases copied prompt and window content');
$p->prepare('UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE session_id=?')->execute([$sid]);
dx_check(desktop_prune_tenant($p,1)['deleted']===1,'expired pairing authority erased');
dx_check(dx_denied(fn()=>$native('poll')),'erased native capability cannot replay');
dx_check(dx_denied(fn()=>$svc('bind',['session_id'=>$sid])),'expired pairing cannot rebind');
dx_check((int)$p->query('SELECT COUNT(*) FROM desktop_interactive_actions')->fetchColumn()>0,'content-free action receipts survive authority expiry');
$p->exec('DELETE FROM westy_tenant_policies');
$pair=desktop_pair($p,['id'=>1,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001','logon_sid'=>'S-1-5-5-1-2','windows_session'=>1,'companion_version'=>'0.1.0']);
$sid=$pair['pairing_id'];$svc('bind',['session_id'=>$sid]);$svc('start',array_replace($start,['session_id'=>$sid,'request_key'=>str_repeat('8',32)]));
$p->prepare('UPDATE desktop_interactive_sessions SET task_expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE session_id=?')->execute([$sid]);
dx_check(desktop_prune_tenant($p,1)['stopped']===1,'abandoned consent expires without native polling');
$expired=$p->query('SELECT state,intent,display_name FROM desktop_interactive_sessions')->fetch();
dx_check($expired['state']==='stopped'&&$expired['intent']===''&&$expired['display_name']==='','task expiry erases duplicate prompt');
$p->prepare("UPDATE desktop_interactive_sessions SET state='revoked' WHERE session_id=?")->execute([$sid]);
dx_check(dx_denied(fn()=>desktop_prune_tenant($p,2)),'cleanup refuses a mismatched bound tenant');
tenant_unbind();
dx_check(tenant_scope(2,fn()=>desktop_prune_tenant($p,2))['deleted']===0,'tenant cleanup cannot erase another tenant authority');
tenant_bind(1);
dx_check(desktop_prune_tenant($p,1)['deleted']===1,'revoked authority erased before natural expiry');
dx_check(desktop_prune_tenant($p,1)===['stopped'=>0,'deleted'=>0],'repeated cleanup is inert');
$p->exec('UPDATE desktop_interactive_actions SET created_at=UTC_TIMESTAMP()-INTERVAL 90 DAY,finished_at=UTC_TIMESTAMP()-INTERVAL 90 DAY');
$p->exec('UPDATE desktop_interactive_events SET created_at=UTC_TIMESTAMP()-INTERVAL 90 DAY');
$held=desktop_pair($p,['id'=>1,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001','logon_sid'=>'S-1-5-5-1-2','windows_session'=>1,'companion_version'=>'0.1.0']);
$p->prepare('UPDATE desktop_interactive_events SET created_at=UTC_TIMESTAMP()-INTERVAL 91 DAY WHERE session_id=?')->execute([$held['pairing_id']]);
desktop_event($p,['tenant_id'=>1,'client_id'=>10,'agent_id'=>1,'session_id'=>$sid],'test_recent');
$purged=desktop_prune_metadata($p,1,1);
dx_check($purged['actions']===1&&$purged['events']===1,'metadata purge is bounded to requested batch');
$purged=desktop_prune_metadata($p,1);
dx_check($purged['actions']>0&&$purged['events']>0,'90-day terminal metadata removed');
$events=$p->query('SELECT session_id,event FROM desktop_interactive_events')->fetchAll();
dx_check(count($events)===2,'recent metadata and still-authorized session events preserved');
dx_check((int)$p->query('SELECT COUNT(*) FROM desktop_interactive_actions')->fetchColumn()===0,'expired terminal actions removed after authority erasure');
dx_check(dx_denied(fn()=>$native('poll')),'metadata purge cannot recreate native authority');
echo "PASS $checks MySQL desktop authority and one-use assertions\n";
