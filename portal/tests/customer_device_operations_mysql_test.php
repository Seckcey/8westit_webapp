<?php
/** Actual durable jobs and agent polling, with customer authority separate from staff fixtures. */
declare(strict_types=1);
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
// The HTTP endpoint enforces the real pool-mode house anchor; helper-only fixtures use `test`.
$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
$p->exec("ALTER TABLE clients ADD name VARCHAR(128) DEFAULT 'Synthetic business',ADD notes TEXT");
$p->exec("ALTER TABLE agents ADD auth_token_hash CHAR(64),ADD hostname VARCHAR(128) DEFAULT 'Synthetic computer',ADD display_name VARCHAR(128) DEFAULT '',ADD heartbeat_secs INT DEFAULT 60");
$p->exec('CREATE TABLE managed_customer_identity_bindings (tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
$p->prepare('INSERT INTO managed_customer_identity_bindings VALUES(1,?,?)')->execute([$customer,'alpha']);
require_once __DIR__.'/sql_file.php';
$beforeMigration=[];
foreach(['tenants','clients','agents','jobs','repair_executions'] as $table) {
    $beforeMigration[$table]=$p->query('SELECT * FROM '.$table.' ORDER BY '.($table==='repair_executions'?'job_id':'id'))->fetchAll();
}
mp_test_execute_sql_file($p,mp_test_migration('2026-10-03_customer_device_operations.sql'));
check((int)$p->query('SELECT COUNT(*) FROM customer_device_operations')->fetchColumn()===0,'operation migration creates an empty table');
$operationChecks=[];
foreach($p->query("SELECT tc.constraint_name,cc.check_clause FROM information_schema.table_constraints tc JOIN information_schema.check_constraints cc ON cc.constraint_schema=tc.constraint_schema AND cc.constraint_name=tc.constraint_name WHERE tc.table_schema=DATABASE() AND tc.table_name='customer_device_operations' AND tc.constraint_type='CHECK'")->fetchAll(PDO::FETCH_NUM) as [$name,$clause])
    $operationChecks[$name]=preg_replace('/[\s`]+/','',strtolower((string)$clause));
ksort($operationChecks);
check(array_keys($operationChecks)===['ck_cdo_basis','ck_cdo_expiry','ck_cdo_recipe','ck_cdo_role','ck_cdo_state','ck_cdo_step'],'operation migration installs every CHECK guard');
check(str_contains($operationChecks['ck_cdo_expiry'],'timestampdiff(second,created_at,expires_at)<=600'),'operation approval lifetime is capped at ten minutes');
foreach($beforeMigration as $table=>$rows) {
    check($p->query('SELECT * FROM '.$table.' ORDER BY '.($table==='repair_executions'?'job_id':'id'))->fetchAll()===$rows,'operation migration preserves '.$table.' data');
}
$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-10-02_westy_alert_queue.sql'));
$signal=file_get_contents(__DIR__.'/../db/migrations/2026-07-29_phase6a_script_signal.sql');
if(!preg_match('/CREATE TABLE IF NOT EXISTS script_dispatch_links \([\s\S]*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',$signal,$definition))throw new RuntimeException('Actual signal table missing');
$p->exec($definition[0]);
$token=str_repeat('a',64);
$p->prepare("INSERT INTO agents (id,tenant_id,client_id,os_name,capabilities_json,agent_version,last_seen_at,presence,auth_token_hash) VALUES(3,1,1,'Windows 11','[\"powershell_jobs\"]','1.25.2',UTC_TIMESTAMP(),'online',?)")->execute([hash('sha256',$token)]);
if(!is_dir($root.'/resources'))mkdir($root.'/resources',0700,true);mkdir($root.'/public/api',0700,true);
copy(__DIR__.'/../resources/repair_reconciliation_20260917.json',$root.'/resources/repair_reconciliation_20260917.json');
copy(__DIR__.'/../public/api/jobs.php',$root.'/public/api/jobs.php');
$GLOBALS['CONFIG']['force_https']=false;
$GLOBALS['CONFIG']['customer_portal']=['enabled'=>true,'diagnostics_enabled'=>true,'secret'=>str_repeat('e',64),'provider_slugs'=>['8west']];
$GLOBALS['CONFIG']['suite_sso']=['issuer'=>'https://identity.invalid','authorization_feed_secret'=>str_repeat('f',64),
    'revocation_url'=>'https://identity.invalid/suite-revocations.php','revocation_cache_path'=>$root.'/feed.json','session_version_mode'=>'strict'];
$GLOBALS['CONFIG']['repair_execution']=['enabled'=>true,'scope'=>'internal_pilot'];
file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
require_once $root.'/lib/customer_device_operations.php';
function co_feed(bool $allow=true):void{
    global $root;
    $body=json_encode(['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],
        'authorization_count'=>$allow?1:0,'authorizations'=>$allow?[['sub'=>'t10u12','session_version'=>'1.1']]:[]]);
    if(!suite_revocation_write_cache($root.'/feed.json',time(),$body,hash_hmac('sha256',$body,str_repeat('f',64))))throw new RuntimeException('Feed fixture');
}
function co_poll(?string $credential=null,?string $runtime=null,?array $result=null):array{
    global $root,$token;
    $process=proc_open([PHP_BINARY,__DIR__.'/run_page.php',($runtime??$root).'/public/api/jobs.php',base64_encode(json_encode(['method'=>$result===null?'GET':'POST','auth'=>$credential??$token]))],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if($result!==null)fwrite($pipes[0],json_encode($result,JSON_THROW_ON_ERROR));
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
    if(proc_close($process)!==0||$err!=='')throw new RuntimeException('Agent poll error: '.substr($err,0,1500));
    return json_decode($out,true,16,JSON_THROW_ON_ERROR);
}
co_feed();$scope=['provider_slug'=>'8west','customer_id'=>$customer,'identity_tenant_slug'=>'alpha','subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner'];
$config=mp_cp_config(cfg('customer_portal'));$s=['tenant_id'=>1,'client_id'=>1]+$scope;
// Historical serialized-work scenarios exercise the user's explicit Deny choice.
// Missing/default Allow is exercised separately below with real job insertion.
$preferenceMigration=file_get_contents(__DIR__.'/../db/migrations/endpoint_shell_v1.sql');
$p->exec($preferenceMigration);$p->exec('ALTER TABLE endpoint_shell_preferences ADD tool_restrictions_json JSON NULL');
require_once $root.'/lib/endpoint_terminal_policy.php';
$p->prepare('INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,automatic_diagnostics,tool_restrictions_json,updated_at) VALUES(1,1,?,1,?,UTC_TIMESTAMP())')
    ->execute([$scope['subject'],json_encode(endpoint_terminal_restriction_defaults()+['execution_guard'=>'deny'])]);
$reference='3:'.hash_hmac('sha256','device:1:'.$customer.':3',$config['secret']);
$input=['device_reference'=>$reference,'request_key'=>bin2hex(random_bytes(16))];
if (defined('MW_PURPOSE_TEST_FIXTURE')) return;
tenant_bind(1);check(!repair_execution_required($p,3),'new off-pilot computer starts outside legacy scope');
$bad=$scope;$bad['role']='client_staff';check(denied(static fn()=>mp_co_start($p,$config,$bad,$input,'health',time())),'customer staff cannot dispatch');
$bad=$input;$bad['device_reference']='2:'.substr($reference,2);check(denied(static fn()=>mp_co_start($p,$config,$scope,$bad,'health',time())),'substituted computer reference refused');
$result=mp_co_start($p,$config,$scope,$input,'health',time());
check($result['state']==='queued','reviewed health request queues');
tenant_bind(1);$r=mp_co_get($p,$s,$result['reference']);
check((int)$p->query('SELECT COUNT(*) FROM repair_executions WHERE job_id='.(int)$r['job_id'])->fetchColumn()===1,'off-pilot customer job always reserves durable receipt');
check(repair_execution_required($p,3),'durable receipt keeps off-pilot fence');
check($p->query('SELECT created_by FROM jobs WHERE id='.(int)$r['job_id'])->fetchColumn()===null,'no staff sponsor is borrowed');
$again=mp_co_start($p,$config,$scope,$input,'health',time());check($again['reference']===$result['reference'],'duplicate click keeps canonical job');
$other=$input;$other['request_key']=bin2hex(random_bytes(16));check(denied(static fn()=>mp_co_start($p,$config,$scope,$other,'health',time())),'concurrent unresolved customer work is fenced');
$claimed=co_poll();check(($claimed['job']['id']??null)==$r['job_id'],'actual agent polling claims authorized off-pilot job');
check($claimed['job']['payload']===mp_co_recipe('health')['script'],'agent receives only exact reviewed recipe');
$probe=['version'=>1,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z'),'memory_used_percent'=>40.2,'system_disk_free_percent'=>50,'spooler'=>'stopped'];
check((co_poll(null,null,['job_id'=>$r['job_id'],'status'=>'done','exit_code'=>0,'output'=>json_encode($probe)])['ok']??false)===true,'actual endpoint records bounded health result');
tenant_bind(1);mp_co_reconcile_one($p,(int)$r['id'],time());$r=mp_co_get($p,$s,$r['reference']);
check($r['state']==='completed','fresh bounded health result converges');
$request=['device_reference'=>$reference,'request_key'=>bin2hex(random_bytes(16)),'health_reference'=>$r['reference']];
$proposal=mp_co_start($p,$config,$scope,$request,'spooler_restart',time());
check($proposal['state']==='awaiting_approval' && $proposal['approval_fingerprint']!==null,'repair proposal grants no dispatch authority');
tenant_bind(1);$repair=mp_co_get($p,$s,$proposal['reference']);check($repair['job_id']===null,'review screen does not queue a repair');
$approval=['reference'=>$proposal['reference'],'approval_fingerprint'=>$proposal['approval_fingerprint']];
$bad=$approval;$bad['approval_fingerprint']=str_repeat('0',64);check(denied(static fn()=>mp_co_approve($p,$config,$scope,$bad,time())),'changed exact approval refused');
$changedRole=$scope;$changedRole['role']='client_admin';
check(denied(static fn()=>mp_co_approve($p,$config,$changedRole,$approval,time())),'different eligible customer role cannot reuse the original approval');
$approved=mp_co_approve($p,$config,$scope,$approval,time());check($approved['state']==='queued','exact customer approval queues fixed repair');
co_feed(false);$refused=co_poll();check(($refused['job']??null)===null,'actual polling refuses revoked identity after approval');
tenant_bind(1);$repair=mp_co_get($p,$s,$proposal['reference']);$job=$p->query('SELECT * FROM jobs WHERE id='.(int)$repair['job_id'])->fetch();
check($job['status']==='expired','revoked authority cannot reach endpoint');
co_feed();
require __DIR__.'/customer_device_operations_scenarios.php';
require __DIR__.'/customer_device_operations_workflows.php';
require __DIR__.'/customer_device_operations_http.php';
// Default Allow reaches the shared jobs boundary without retiring prior work.
$p->prepare('DELETE FROM endpoint_shell_preferences WHERE tenant_id=1 AND client_id=1 AND subject=?')->execute([$scope['subject']]);
$allowDevice=co_device();$firstAllowed=co_start_health($allowDevice);tenant_bind(1);
$priorJob=$p->query('SELECT * FROM jobs WHERE id='.(int)$firstAllowed['job_id'])->fetch();
$nextAllowed=co_start_health($allowDevice);tenant_bind(1);
check($nextAllowed['state']==='queued'&&$nextAllowed['job_id']!==$firstAllowed['job_id'],'default Allow admits independent customer work through durable job insertion');
check($p->query('SELECT * FROM jobs WHERE id='.(int)$firstAllowed['job_id'])->fetch()===$priorJob,'allow-first admission preserves prior job evidence without retiring or replaying it');
require __DIR__.'/customer_employee_operations_scenarios.php';
// Actual polling delivery rechecks a device Stop committed after job creation.
mp_test_execute_sql_file($p,mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'));
$p->exec('ALTER TABLE agents ADD agent_uid CHAR(36) NULL');
$stoppedDevice=co_device();$p->prepare("UPDATE agents SET agent_uid='33333333-3333-4333-8333-333333333333' WHERE id=?")->execute([$stoppedDevice['id']]);
require_once $root.'/lib/script_catalog.php';$cleanupBody='';
foreach(mp_builtin_script_catalog() as $entry)if($entry['key']==='maint_component_cleanup')$cleanupBody=$entry['body'];
$cleanupWire=str_replace("\n","\r\n",str_replace(["\r\n","\r"],"\n",$cleanupBody));
$p->prepare("INSERT INTO jobs(agent_id,created_by,job_type,payload,status) VALUES(?,1,'powershell',?,'queued')")->execute([$stoppedDevice['id'],$cleanupWire]);
$stoppedJob=(int)$p->lastInsertId();
$p->prepare('INSERT INTO westy_device_cleanup_stops(tenant_id,agent_id,client_id,customer_id,agent_identity_sha256,stopped,revision,reason,authority_ref,updated_by,updated_at) VALUES(1,?,1,?,?,1,1,?,?,1,UTC_TIMESTAMP())')
    ->execute([$stoppedDevice['id'],$customer,hash('sha256','33333333-3333-4333-8333-333333333333'),'Synthetic owner stopped cleanup.','synthetic-human']);
check((co_poll($stoppedDevice['token'])['job']??null)===null,'actual polling never delivers known cleanup queued before explicit Stop');
$stopped=$p->query('SELECT status,output,payload FROM jobs WHERE id='.$stoppedJob)->fetch();
check($stopped['status']==='expired'&&str_contains($stopped['output'],'owner stopped known cleanup'),'queued cleanup retains an explicit refusal outcome');
check($stopped['payload']===$cleanupWire,'actual polling Stop preserves original UI CRLF payload bytes');
echo "PASS customer device operation scope, explicit approval, durable off-pilot delivery and revocation\n";
