<?php
/** Real alert queue -> immutable job -> companion -> receipt -> fresh recovery. Hosted noswap tmpfs only. */
declare(strict_types=1);
define('WESTY_POLICY_TEST_BOOTSTRAP',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
require $root.'/lib/desktop_service.php';require $root.'/lib/desktop_native.php';require $root.'/lib/endpoint_shell_alert.php';
copy(__DIR__.'/../resources/endpoint-shell-policy.json',$root.'/resources/endpoint-shell-policy.json');
$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-10-04_westy_tenant_policies.sql'));
$p->exec(file_get_contents(__DIR__.'/../db/migrations/desktop_interactive_sessions_v1.sql'));
$p->exec(file_get_contents(__DIR__.'/../db/migrations/endpoint_shell_v1.sql'));
$p->exec('ALTER TABLE clients ADD notes TEXT NULL');
$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
$p->exec('CREATE TABLE managed_customer_identity_bindings(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
$p->prepare('INSERT INTO managed_customer_identity_bindings VALUES(1,?,?)')->execute([$customer,'client-one']);
$p->exec('ALTER TABLE clients ADD suite_customer_version INT UNSIGNED NOT NULL DEFAULT 1');
foreach(['managed_customer_outbox','managed_customer_identity_outbox'] as $table){
 $p->exec('CREATE TABLE '.$table.'(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),source_version INT UNSIGNED,status VARCHAR(16),delivered_at DATETIME)');
 $p->prepare('INSERT INTO '.$table." VALUES(1,?,1,'active',UTC_TIMESTAMP())")->execute([$customer]);
}
$GLOBALS['CONFIG']['app_secret']=str_repeat('d',64);
$GLOBALS['CONFIG']['desktop_companion']=['service_secret'=>str_repeat('a',64),'portal_origin'=>'https://safeharbor.8westit.com','native_origin'=>'https://support.8westit.com','volatile_directory'=>'/run/8west-westy-test'];
$GLOBALS['CONFIG']['customer_portal']=['enabled'=>true,'secret'=>str_repeat('e',64),'provider_slugs'=>['8west']];
$GLOBALS['CONFIG']['suite_sso']=['issuer'=>'https://identity.invalid','authorization_feed_secret'=>str_repeat('f',64),'revocation_url'=>'https://identity.invalid/suite-revocations.php','revocation_cache_path'=>$root.'/feed.json','session_version_mode'=>'strict'];
function alert_feed(string $version='1.1'):void{
 global $root;$body=json_encode(['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],
  'authorization_count'=>1,'authorizations'=>[['sub'=>'t10u12','session_version'=>$version]]]);
 if(!suite_revocation_write_cache($root.'/feed.json',time(),$body,hash_hmac('sha256',$body,str_repeat('f',64))))throw new RuntimeException('fixture feed failed');
}
alert_feed();queue_reset();
$nativeScope=['provider_slug'=>'8west','customer_id'=>$customer,'identity_tenant_slug'=>'client-one','subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner'];
$pair=desktop_pair($p,['id'=>3,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001','logon_sid'=>'S-1-5-5-1-2','windows_session'=>1,'companion_version'=>'0.1.0']);
desktop_service_dispatch($p,['action'=>'bind','scope'=>$nativeScope,'input'=>['session_id'=>$pair['pairing_id']]]);
$native=static fn(string $op,array $data=[]):array=>desktop_native_dispatch($p,$pair['native_capability'],['contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$pair['pairing_id'],'operation'=>$op,'data'=>$data]);
$plan=[['command'=>'Get-Volume','parameters'=>[['name'=>'DriveLetter','values'=>['E']]]]];
$issue=static function()use($p,$native,$plan):array{
 $q=queue_start_one();
 $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'Inspect current drive evidence','explanation'=>'Read-only synthetic drive check','probe_script'=>json_encode($plan),'done'=>false,'report'=>null]];
 westy_queue_tick($p);$job=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
 check($job>0,'model-selected compiled diagnostic creates one staff job');
 return [$q,$job,endpoint_shell_alert_for_job($p,3,$job)];
};
$reset=static function()use($p,$native):void{
 foreach($p->query('SELECT payload_id FROM endpoint_shell_actions')->fetchAll(PDO::FETCH_COLUMN) as $id)try{desktop_transient_forget($id);}catch(Throwable){}
 $p->exec('DELETE FROM endpoint_shell_actions');$p->exec('DELETE FROM endpoint_shell_preferences');queue_reset();alert_feed();
 $native('shell_poll',['policy_version'=>1]);
};
$reset();[$q,$job,$action]=$issue();check($action!==null,'eligible companion chosen before job commit');
$r=$p->query('SELECT * FROM repair_executions WHERE job_id='.$job)->fetch();
check(str_starts_with($r['owner_token'],'native:')&&(int)$r['generation']===(int)$action['execution_generation'],'core fence retains immutable route and generation');
$p->beginTransaction();check(!repair_execution_claim($p,$job,3),'background cannot claim companion-bound job');$p->commit();
check($p->query('SELECT refused_at FROM repair_executions WHERE job_id='.$job)->fetchColumn()===null,'competing service poll does not retire native route');
$written=false;
check(denied(function()use($p,$job,&$written){endpoint_shell_background_result($p,3,$job,function()use(&$written){$written=true;});})&&!$written,'both generic result paths cannot overwrite native-bound job');
$command=$native('shell_poll',['policy_version'=>1])['shell'];$request=['action_id'=>$command['action_id'],'fingerprint'=>$command['fingerprint']];
check(!isset($native('shell_poll',['policy_version'=>1])['shell']),'lost delivery never redelivers payload');
$p->exec('UPDATE endpoint_shell_actions SET execution_generation=execution_generation+1');
check(denied(fn()=>$native('shell_start',$request+['approved'=>false])),'stale repair generation prevents native start');
$p->exec('UPDATE endpoint_shell_actions SET execution_generation=execution_generation-1');
alert_feed('2.1');check(denied(fn()=>$native('shell_start',$request+['approved'=>false])),'revoked native participant prevents start');alert_feed();
$p->exec("UPDATE users SET westy_permission='ask' WHERE id=1");
check(denied(fn()=>$native('shell_start',$request+['approved'=>false])),'downgraded staff issuer prevents start');$p->exec("UPDATE users SET westy_permission='auto' WHERE id=1");
check($native('shell_start',$request+['approved'=>false])['state']==='running','current dual authority claims same staff job once');
check(denied(fn()=>$native('shell_start',$request+['approved'=>false])),'lost start acknowledgement cannot execute twice');
$result=['state'=>'completed','stdout'=>'{"DriveLetter":"E","SizeRemaining":10000000000}','stderr'=>'','exit_code'=>0,'duration_ms'=>30,'truncated'=>false];
$native('shell_finish',$request+['result'=>$result]);$native('shell_finish',$request+['result'=>$result]);
$actual=$p->query('SELECT * FROM jobs WHERE id='.$job)->fetch();
check($actual['status']==='done'&&(int)$actual['exit_code']===0&&str_contains($actual['output'],'SizeRemaining'),'actual native receipt updates original job with exact output');
check(denied(fn()=>$native('shell_finish',$request+['result'=>array_replace($result,['exit_code'=>9])])),'conflicting duplicate cannot rewrite staff result');
$GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'','explanation'=>'','probe_script'=>null,'done'=>true,'report'=>'Observed drive evidence; monitoring must confirm recovery.']];
westy_queue_tick($p);check(queue_item($q)['status']==='active','successful command and model report do not close alert');
$sid=(int)queue_item($q)['session_id'];
$p->exec("UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE id=$sid");
$p->exec("UPDATE jobs SET finished_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=$job");
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 20 SECOND WHERE id=100");
$p->exec("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES(3,'disk_free_gb:E:','none',10,UTC_TIMESTAMP()-INTERVAL 1 HOUR)");
westy_queue_tick($p);check(queue_item($q)['status']==='active','stale monitoring cannot claim recovery');
$p->exec("UPDATE alert_state SET last_eval_at=UTC_TIMESTAMP()-INTERVAL 10 SECOND WHERE rule_key='disk_free_gb:E:'");
westy_queue_tick($p);check(queue_item($q)['status']==='verified','fresh same-drive monitoring verifies original native job');

$reset();$p->exec("UPDATE endpoint_shell_presence SET last_seen_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE");
[$q,$job,$action]=$issue();check($action===null,'offline companion chooses existing background route before dispatch');
$p->beginTransaction();check(repair_execution_claim($p,$job,3),'existing background claim remains usable');$p->rollBack();

$reset();[$q,$job,$action]=$issue();$command=$native('shell_poll',['policy_version'=>1])['shell'];$request=['action_id'=>$command['action_id'],'fingerprint'=>$command['fingerprint']];
$native('shell_start',$request+['approved'=>false]);$native('shell_stop',$request);
check($p->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn()==='expired'&&$p->query('SELECT exit_code FROM jobs WHERE id='.$job)->fetchColumn()===null,'Stop preserves ambiguous staff execution without success');
$p->beginTransaction();check(!repair_execution_claim($p,$job,3),'stopped delivered job cannot fall back to service');$p->commit();
check(denied(fn()=>mp_job_insert($p,3,1,'powershell',"'another command'")),'unknown staff job retains device fence');
$native('shell_finish',$request+['result'=>$result]);
check($p->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn()==='done','late actual result reconciles original job without reroute');

$reset();[$q,$job,$action]=$issue();
foreach(['endpoint_shell_presence','endpoint_shell_actions','endpoint_shell_preferences'] as $table)$p->exec('RENAME TABLE '.$table.' TO hidden_'.$table);
check(denied(fn()=>endpoint_shell_background_result($p,3,$job,static fn()=>true)),'missing entire optional ledger cannot reopen result route');
$p->beginTransaction();check(!repair_execution_claim($p,$job,3),'missing optional ledger cannot reopen delivery');$p->commit();
foreach(['endpoint_shell_presence','endpoint_shell_actions','endpoint_shell_preferences'] as $table)$p->exec('RENAME TABLE hidden_'.$table.' TO '.$table);
$p->exec("UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND");
$native('shell_poll',['policy_version'=>1]);
check($p->query('SELECT refused_at FROM repair_executions WHERE job_id='.$job)->fetchColumn()!==null,'unstarted native expiry retires original undelivered reservation');

$reset();$p->prepare('INSERT INTO endpoint_shell_preferences VALUES(1,1,?,0,UTC_TIMESTAMP())')->execute(['t10u12']);
[$q,$job,$action]=$issue();$command=$native('shell_poll',['policy_version'=>1])['shell'];$request=['action_id'=>$command['action_id'],'fingerprint'=>$command['fingerprint']];
check($command['approval_required']&&denied(fn()=>$native('shell_start',$request+['approved'=>false])),'personal ask mode applies to native staff diagnostics');
check($native('shell_start',$request+['approved'=>true])['state']==='running','concrete local approval permits exact staff check');
westy_queue_control($p,$q['id'],1,'admin','pause');
check($native('shell_lease',$request)['state']==='unknown','staff pause revokes live native lease and preserves uncertainty');
echo "PASS $pass alert companion route assertions\n";
