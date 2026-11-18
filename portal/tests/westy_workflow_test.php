<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../lib/westy_workflow_policy.php';
/* Execute actual storage and tenant seam in an isolated tree, never loading checkout config. */
$tmp = sys_get_temp_dir() . '/mp-westymsp-' . bin2hex(random_bytes(8));
mkdir($tmp.'/lib',0700,true); mkdir($tmp.'/config',0700,true);
foreach (['bootstrap.php','tenancy.php','westy_workflow.php','westy_workflow_continuation.php','westy_repair_continuation.php','endpoint_shell_policy.php','westy_workflow_policy.php','westy_workflow_learning.php','westy_queue_policy.php','westy_alert_queue.php','westy_capability_policy.php','ai_staff.php','westy_stop.php'] as $f) copy(__DIR__.'/../lib/'.$f,$tmp.'/lib/'.$f);
$customer = westy_workflow_uuid();
$config = ['tenancy'=>['mode'=>'pool'], 'westy_workflow'=>['enabled'=>true,'tenant_slugs'=>['fixture'],'customer_ids'=>[$customer],'agent_ids'=>[4]]];
file_put_contents($tmp.'/config/config.php','<?php return '.var_export($config,true).';');
register_shutdown_function(static function () use ($tmp): void {
    $resolved=realpath($tmp); $base=realpath(sys_get_temp_dir());
    if (!$resolved || !$base || !str_starts_with($resolved,$base.DIRECTORY_SEPARATOR) || !str_starts_with(basename($resolved),'mp-westymsp-')) return;
    foreach (['bootstrap.php','tenancy.php','westy_workflow.php','westy_workflow_continuation.php','westy_repair_continuation.php','endpoint_shell_policy.php','westy_workflow_policy.php','westy_workflow_learning.php','westy_queue_policy.php','westy_alert_queue.php','westy_capability_policy.php','ai_staff.php','westy_stop.php'] as $f) @unlink($tmp.'/lib/'.$f);
    @unlink($tmp.'/config/config.php'); @rmdir($tmp.'/config'); @rmdir($tmp.'/lib'); @rmdir($tmp);
});
/* The pure policy was loaded above; copy has identical declarations and is marked included. */
unlink($tmp.'/lib/westy_workflow_policy.php'); file_put_contents($tmp.'/lib/westy_workflow_policy.php','<?php');
file_put_contents($tmp.'/lib/endpoint_shell_policy.php','<?php'); // Already loaded with the pure policy above.
require $tmp.'/lib/westy_workflow.php';
// The compatibility entry point uses the same resolver as delivery. These are attended checks.
function westy_diag_fresh_level(PDO $pdo,int $uid):string{return $GLOBALS['wf_level'];}
$wfPdo=new PDO('sqlite::memory:');$wfSession=['user_id'=>1,'agent_id'=>1];
// The gate reads the computer's client. There is deliberately no client_autonomy_policies table:
// this is the code-before-migration state, which must decide exactly as before.
$wfPdo->exec('CREATE TABLE agents(id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER);INSERT INTO agents VALUES(1,1,5);
    CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INTEGER);INSERT INTO clients VALUES(5,1)');
$wfPdo->exec('CREATE TABLE westy_tenant_policies(tenant_id INTEGER,revision INTEGER,capabilities_json TEXT);
    CREATE TABLE westy_automatic_intake(tenant_id INTEGER,revision INTEGER,after_alert_id INTEGER,stopped INTEGER);
    CREATE TABLE westy_automatic_queue_origins(tenant_id INTEGER,queue_id TEXT,policy_revision INTEGER)');
function wf_gate(string $level,string $script):string{global $wfPdo,$wfSession;$GLOBALS['wf_level']=$level;return tenant_scope(1,static fn()=>westy_workflow_probe_gate($wfPdo,$wfSession,$script));}
$passed = 0;
function wf_check(bool $ok, string $name): void {
    global $passed;
    if (!$ok) { fwrite(STDERR, "FAIL: $name\n"); exit(1); }
    $passed++;
}
$checks = westy_workflow_checks();
foreach ($checks as $script) {
    wf_check(wf_gate('ask', $script) === 'prompt', 'ask requires each check');
    wf_check(wf_gate('auto', $script) === 'run', 'reviewed check can run');
    wf_check(wf_gate('yolo', $script . '; Remove-Item C:\\data') === 'prompt', 'modified reviewed check cannot bypass approval');
}
foreach (['Get-Item .; . .\\hidden.ps1', 'Get-Process; [IO.File]::Delete("x")', 'Restart-Service Spooler', 'Get-Process', '', 'garbage'] as $script) {
    foreach (['ask','auto','yolo','unknown'] as $level) wf_check(wf_gate($level, $script) === 'prompt', 'generated command always asks');
}
for ($i = 0; $i < 10; $i++) wf_check(westy_workflow_uuid_valid(westy_workflow_uuid()), 'request UUID is v4');
$now = strtotime('2026-09-07 12:10:00 UTC');
$e = ['lineage_valid' => true,'job_id' => 7,'job_status' => 'done','exit_code' => 0,
    'finished_at' => '2026-09-07 12:01:00','resolved_at' => '2026-09-07 12:08:00','last_eval_at' => '2026-09-07 12:09:00',
    'started_at' => '2026-09-07 12:00:00','alert_status' => 'resolved','breach_level' => 'none','active_same_rule_count' => 0,
    'metric_key' => 'disk_pct','tenant_id' => 1,'agent_id' => 4,'alert_id' => 6,'script_sha256' => str_repeat('a',64)];
wf_check(westy_workflow_recovery($e,$now) !== null, 'completed job plus fresh original recovery accepted');
foreach (['lineage_valid'=>false,'job_status'=>'error','exit_code'=>1,'alert_status'=>'open','breach_level'=>'warning',
    'active_same_rule_count'=>1,'last_eval_at'=>null,'resolved_at'=>'2026-09-07 12:00:59',
    'finished_at'=>null,'metric_key'=>'security_incident','started_at'=>'2026-09-07 12:02:00'] as $key=>$value) {
    wf_check(westy_workflow_recovery(array_replace($e,[$key=>$value]),$now) === null, 'refuse incomplete recovery: '.$key);
}
wf_check(westy_workflow_recovery($e,$now+301) === null, 'stale monitoring cannot close');
wf_check(westy_workflow_recovery(array_replace($e,['last_eval_at'=>'2026-09-07 12:24:00']),strtotime('2026-09-07 12:24:00 UTC')) === null, 'old alert resolution cannot mint a receiver-rejected proof even with fresh monitoring');
wf_check(westy_workflow_recovery(array_replace($e,['last_eval_at'=>'2026-09-07 12:20:00']),$now) === null, 'future telemetry cannot close');

$retiredBody=json_encode(['action'=>'claim','expected_version'=>0,'workflow_key'=>'fixture','tenant_slug'=>'fixture','customer_id'=>$customer,'alert_key'=>'alert:6']);
$retired=['id'=>'fixture','tenant_slug'=>'fixture','customer_id'=>$customer,'alert_id'=>6,'pending_payload'=>$retiredBody,
    'attempts'=>10,'remote_state'=>'unclaimed','remote_version'=>0,'ticket_id'=>null,'ticket_url'=>null,'last_error'=>'operator_retired:'.hash('sha256',$retiredBody)];
wf_check(westy_workflow_start_blocker($retired,['status'=>'aborted','closed_at'=>'2026-10-03 02:49:49'])==='historical_retired_handoff','start refuses retired history without reviving its frozen claim');
wf_check(westy_workflow_start_blocker([],['status'=>'done','closed_at'=>'2026-10-03 02:49:49'])==='historical_closed_handoff','closed history is not a fresh start');
wf_check(westy_workflow_start_blocker([],['status'=>'active','closed_at'=>null])===null,'existing live workflow remains idempotent');
wf_check(westy_workflow_start_blocker(array_replace($retired,['last_error'=>'other']),['status'=>'active','closed_at'=>null])===null,'unverified retirement text cannot invent retirement');
$pdo = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY,slug TEXT,status TEXT); INSERT INTO tenants VALUES(1,'fixture','active'),(2,'other','active');
CREATE TABLE agents(id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,is_archived INTEGER,last_seen_at TEXT);
CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INTEGER,suite_customer_id TEXT);
CREATE TABLE alerts(id INTEGER PRIMARY KEY,agent_id INTEGER,status TEXT,rule_key TEXT);
CREATE TABLE westy_diag_sessions(id INTEGER PRIMARY KEY,tenant_id INTEGER,workflow_key TEXT,agent_id INTEGER);
CREATE TABLE westy_alert_workflows(id TEXT PRIMARY KEY,tenant_id INTEGER,alert_id INTEGER,agent_id INTEGER,session_id INTEGER,tenant_slug TEXT,customer_id TEXT,remote_version INTEGER DEFAULT 0,remote_state TEXT DEFAULT 'unclaimed',ticket_id INTEGER,ticket_url TEXT,pending_payload TEXT,attempts INTEGER DEFAULT 0,next_attempt_at TEXT,last_error TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,updated_at TEXT DEFAULT CURRENT_TIMESTAMP,UNIQUE(tenant_id,alert_id),UNIQUE(session_id));
INSERT INTO agents VALUES(4,1,3,0,'2026-09-07 12:00:00'),(5,2,4,0,'2026-09-07 12:00:00');");
$pdo->exec('INSERT INTO westy_diag_sessions VALUES(10,1,NULL,4)');
$pdo->prepare('INSERT INTO clients VALUES(3,1,?),(4,2,?)')->execute([$customer,westy_workflow_uuid()]);
$pdo->exec("INSERT INTO alerts VALUES(6,4,'open','disk'),(7,5,'open','disk')");
tenant_scope(1,static function () use ($pdo,$customer): void {
    wf_check(westy_workflow_available($pdo), 'schema available');
    $alert=westy_workflow_alert($pdo,6);
    wf_check($alert!==null && westy_workflow_allowed($alert), 'permanent scoped customer binding');
    wf_check(!westy_workflow_allowed(array_replace($alert,['agent_id'=>7])), 'same customer does not authorize another computer');
    wf_check(westy_workflow_alert($pdo,7)===null, 'other tenant alert invisible');
    $pdo->prepare('INSERT INTO clients VALUES(5,1,?)')->execute([westy_workflow_uuid()]);
    $pdo->exec("INSERT INTO agents VALUES(6,1,5,0,'2026-09-09 12:00:00')");
    for ($n=100;$n<160;$n++) $pdo->exec("INSERT INTO alerts VALUES($n,6,'open','disk')");
    $pdo->exec("INSERT INTO agents VALUES(7,1,3,0,'2026-09-10 12:00:00')");
    for ($n=200;$n<260;$n++) $pdo->exec("INSERT INTO alerts VALUES($n,7,'open','disk')");
    $candidates=westy_workflow_auto_candidates($pdo,['disk']);
    wf_check(count($candidates)===1 && (int)$candidates[0]['id']===6,'customer and computer authority are filtered before candidate limit so other work cannot starve the pilot');
    wf_check(westy_workflow_auto_candidates($pdo,['unknown'])===[],'automatic starts respect exact rule scope');
    global $CONFIG;
    $CONFIG['westy_workflow']['agent_ids']=[4,7];
    $policy=['customer_ids'=>[$customer],'agent_ids'=>[4]];
    wf_check(array_column(westy_workflow_auto_candidates($pdo,['disk'],$policy),'id')===[6], 'broad manual scope cannot widen the separate automatic-start policy');
    foreach ([[],['customer_ids'=>[$customer]],['customer_ids'=>[$customer],'agent_ids'=>['4']],['customer_ids'=>[westy_workflow_uuid()],'agent_ids'=>[4]]] as $badPolicy) {
        wf_check(westy_workflow_auto_candidates($pdo,['disk'],$badPolicy)===[], 'missing malformed or mismatched automatic scope grants no unattended starts');
    }
    $CONFIG['westy_workflow']['agent_ids']=[4];
    $w=westy_workflow_attach($pdo,10,$alert);
    $w=westy_workflow_for_session($pdo,10);
    wf_check($w['pending_payload']!==null,'claim durably queued');
    $request=json_decode($w['pending_payload'],true);
    $receipt=['ok'=>true,'action'=>'claim','event_key'=>$request['event_key'],'receipt_id'=>$request['event_key'],'workflow_key'=>$w['id'],'tenant_slug'=>'fixture','customer_id'=>$customer,'alert_key'=>'alert:6','version'=>1,'state'=>'working','ticket_id'=>30,'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=30'];
    wf_check(westy_workflow_receipt_valid($request,$receipt),'scoped exact receipt accepted');
    foreach (['tenant_slug'=>'other','customer_id'=>westy_workflow_uuid(),'event_key'=>westy_workflow_uuid(),'alert_key'=>'alert:7','version'=>2,'ticket_url'=>'https://example.com/ticket.php?id=30'] as $key=>$value) {
        wf_check(!westy_workflow_receipt_valid($request,array_replace($receipt,[$key=>$value])),'wrong receipt rejected: '.$key);
    }
    $bodies=[];
    $fail=static function(string $body) use (&$bodies): array {$bodies[]=$body;return ['ok'=>false];};
    westy_workflow_deliver($pdo,10,$fail);
    $pdo->exec('UPDATE westy_alert_workflows SET next_attempt_at=NULL');
    westy_workflow_deliver($pdo,10,$fail);
    wf_check(count($bodies)===2 && $bodies[0]===$bodies[1],'lost receipt retry keeps exact UUID/body/version');
    $pdo->exec('UPDATE westy_alert_workflows SET next_attempt_at=NULL');
    $w=westy_workflow_deliver($pdo,10,static fn(string $body):array=>$receipt);
    wf_check($w['pending_payload']===null && $w['remote_state']==='working' && (int)$w['remote_version']===1,'verified receipt completes claim');
    global $CONFIG;
    foreach ([[],['4'],[0],null] as $ids) {
        $CONFIG['westy_workflow']['agent_ids']=$ids;
        wf_check(!westy_workflow_allowed($alert) && westy_workflow_auto_candidates($pdo,['disk'])===[], 'invalid or removed computer scope grants no work');
        $sent=false; $refused=false;
        try {westy_workflow_deliver($pdo,10,static function()use(&$sent):array{$sent=true;return [];});} catch(RuntimeException $e) {$refused=true;}
        wf_check($refused && !$sent,'computer revocation stops an existing workflow before transport');
    }
    $CONFIG['westy_workflow']['agent_ids']=[4];
    $CONFIG['westy_workflow']['escalation_assignees']=['fixture'=>22,'other'=>'9'];
    wf_check(westy_workflow_payload($w,'escalate','Needs technician')['assignee_id']===22,'escalation uses the configured tenant technician');
    wf_check(westy_workflow_payload($w,'status','Status')['assignee_id']===null,'staff assignment only rides escalation');
    wf_check(westy_workflow_escalation_assignee('other')===null && westy_workflow_escalation_assignee('missing')===null,'invalid or absent staff mappings are not inferred');
    $pdo->exec('UPDATE westy_diag_sessions SET agent_id=5 WHERE id=10');
    $refused=false;
    try {westy_workflow_for_session($pdo,10);} catch(RuntimeException $e) {$refused=true;}
    wf_check($refused,'changed session computer cannot reuse a workflow authority');
    $pdo->exec('UPDATE westy_diag_sessions SET agent_id=4 WHERE id=10');
    westy_workflow_hold($pdo,10);
    $held=westy_workflow_for_session($pdo,10);
    wf_check((int)$held['attempts']===10 && $held['last_error']==='workflow_needs_operator','poisoned workflow is held durably outside the worker queue');
    wf_check(!westy_workflow_can_work($pdo,10) && westy_workflow_reconcile($pdo,['id'=>10,'status'=>'active'])['id']===$held['id'],'held workflow renders safely and cannot dispatch or deliver');
    $pdo->exec('UPDATE westy_alert_workflows SET attempts=0,last_error=NULL');
    $CONFIG['westy_workflow']['enabled']=false;
    wf_check(westy_workflow_for_session($pdo,10)!==null,'disabled workflow retains identity');
    wf_check(!westy_workflow_can_work($pdo,10),'kill switch cannot fall through to YOLO');
    wf_check(westy_workflow_reconcile($pdo,['id'=>10,'status'=>'aborted'])['remote_state']==='working','disabled integration allows abort snapshot without delivering or degrading identity');
    $CONFIG['westy_workflow']['enabled']=true;
});
tenant_scope(2,static function () use($pdo):void {wf_check(westy_workflow_for_session($pdo,10)===null,'session cannot cross tenant');});
tenant_scope(1,static function () use($pdo):void {
    global $CONFIG;
    $CONFIG['westy_workflow']['enabled']=false;
    $pdo->exec('DROP TABLE westy_alert_workflows');
    $refused=false;
    try {westy_workflow_can_work($pdo,10);} catch(RuntimeException $e) {$refused=true;}
    wf_check($refused,'missing ledger plus kill switch retains workflow command refusal');
});
$dynamic = ['enabled'=>true,'managed_providers_enabled'=>true,'tenant_slugs'=>['msp'],'customer_ids'=>[$customer],'agent_ids'=>[7]];
$dynamicAlert = ['tenant_slug'=>'msp','suite_customer_id'=>$customer,'agent_id'=>7];
wf_check(westy_workflow_readiness($dynamicAlert,$dynamic,true,true)===[],'current managed-provider authority grants readiness without per-device scope');
wf_check(westy_workflow_readiness($dynamicAlert,$dynamic,true,false)===['managed_access_unavailable'],'failed dynamic authority cannot fall back to old allowlist readiness');
wf_check(in_array('storage_unavailable',westy_workflow_readiness($dynamicAlert,$dynamic,false,true),true),'managed scope never bypasses missing storage');
/* Hub queries use the same real tenant seam, with separate synthetic storage. */
require_once __DIR__ . '/../lib/westy_hub.php';
$hub = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$hub->exec("CREATE TABLE agents(id INTEGER PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,is_archived INTEGER,
    hostname TEXT,display_name TEXT,os_name TEXT,capabilities_json TEXT,last_seen_at TEXT,heartbeat_secs INTEGER);
CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT);
CREATE TABLE westy_diag_sessions(id INTEGER PRIMARY KEY,tenant_id INTEGER,user_id INTEGER,agent_id INTEGER,
    problem TEXT,status TEXT,created_at TEXT,closed_at TEXT);
INSERT INTO clients VALUES(3,1,'Demo client'),(4,2,'Other client');
INSERT INTO agents VALUES
    (4,1,3,0,'DESK','Front desk','Windows','{}',NULL,60),
    (5,2,4,0,'OTHER','Other computer','Windows','{}',NULL,60),
    (6,1,3,1,'RETIRED','Retired computer','Windows','{}',NULL,60),
    (7,1,4,0,'BROKEN','Broken customer binding','Windows','{}',NULL,60);
INSERT INTO westy_diag_sessions VALUES
    (10,1,9,4,'Own question','aborted','2026-10-10 12:00:00',NULL),
    (11,1,8,4,'Other operator question','error','2026-10-10 12:00:00',NULL),
    (12,2,9,5,'Other tenant question','done','2026-10-10 12:00:00',NULL),
    (13,1,9,6,'Retired question','done','2026-10-10 12:00:00',NULL),
    (14,1,9,7,'Broken binding question','done','2026-10-10 12:00:00',NULL);");
tenant_scope(1,static function () use ($hub): void {
    wf_check(array_column(mp_westy_hub_devices($hub,1,''),'id')===[4],'hub list excludes other tenants, retired devices and broken client bindings');
    wf_check(count(mp_westy_hub_devices($hub,1,'Demo client'))===1,'hub search uses the existing customer label');
    wf_check(mp_westy_hub_devices($hub,1,"' OR 1=1 --")===[],'hub search is a bound value');
    wf_check(mp_westy_hub_device($hub,1,4)['id']===4,'direct selection resolves current permitted computer');
    foreach ([5,6,7,999] as $id) wf_check(mp_westy_hub_device($hub,1,$id)===null,'direct selection excludes unavailable computer '.$id);
    $alerts=array_map(static fn(int $id): array=>['agent_id'=>$id],[4,5,6,7]);
    wf_check(array_column(mp_westy_hub_alerts($hub,1,$alerts,0),'agent_id')===[4],'existing alerts recheck the same current computer/client boundaries');
    wf_check(mp_westy_hub_alerts($hub,1,$alerts,5)===[],'direct selection cannot expose another tenant alert');
    $tech=['id'=>9,'role'=>'tech']; $admin=['id'=>9,'role'=>'admin'];
    wf_check(array_column(mp_westy_hub_sessions($hub,1,$tech,0),'id')===[10],'technician sees only own permitted sessions');
    wf_check(array_column(mp_westy_hub_sessions($hub,1,$admin,0),'id')===[11,10],'administrator sees permitted tenant sessions');
    wf_check(mp_westy_hub_sessions($hub,1,$admin,5)===[],'selected other-tenant computer cannot expose history');
    wf_check(mp_westy_hub_sessions($hub,1,$tech,4)[0]['status']==='aborted','stopped diagnostic state remains stored evidence');
});
$cw=['id'=>westy_workflow_uuid(),'tenant_slug'=>'fixture','customer_id'=>westy_workflow_uuid(),'alert_id'=>3096,'ticket_id'=>88];
$grant=['grant_key'=>westy_workflow_uuid(),'assignee_id'=>7,'expected_version'=>4,'created_at'=>'2026-11-03T18:00:00Z'];
$request=westy_continuation_request($cw,$grant,westy_workflow_uuid());$body=json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
$resume=['schema_version'=>2,'ok'=>true]+array_intersect_key($request,array_flip(['action','event_key','workflow_key','tenant_slug','customer_id','alert_key','grant_key','continuation_key']))
    +['ticket_id'=>88,'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=88','version'=>5,'state'=>'working',
        'receipt_id'=>$request['event_key'],'replayed'=>false,'accepted_at'=>'2026-11-03T18:00:01Z','request_sha256'=>hash('sha256',$body)];
wf_check(count($request)===12&&westy_continuation_request_valid($request),'exact twelve-field v2 resume envelope');
$requestClock=strtotime($request['occurred_at']);
foreach([[-30,true],[-31,false],[86400,true],[86401,false]] as [$age,$valid])
    wf_check(westy_continuation_request_current($body,$requestClock+$age)===$valid,'existing receiver request age boundary '.$age);
wf_check(westy_continuation_receipt_valid($request,$resume,$body,88),'exact original resume receipt');
wf_check(westy_continuation_receipt_valid($request,array_replace($resume,['replayed'=>true]),$body,88),'exact resume replay is accepted evidence');
foreach(array_keys($resume) as $key){$bad=$resume;unset($bad[$key]);wf_check(!westy_continuation_receipt_valid($request,$bad,$body,88),'resume requires field '.$key);}
foreach(['schema_version'=>1,'version'=>6,'ticket_id'=>'88','replayed'=>1,'request_sha256'=>str_repeat('0',64),
    'grant_key'=>westy_workflow_uuid(),'continuation_key'=>westy_workflow_uuid(),'accepted_at'=>'2026-02-30T00:00:00Z','state'=>'human_owned','extra'=>true] as $key=>$value)
    wf_check(!westy_continuation_receipt_valid($request,array_replace($resume,[$key=>$value]),$body,88),'bad resume receipt refused: '.$key);
$statusRequest=westy_continuation_request($cw);
$status=['schema_version'=>2,'ok'=>true]+array_intersect_key($statusRequest,array_flip(['action','event_key','workflow_key','tenant_slug','customer_id','alert_key']))
    +['ticket_id'=>88,'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=88','version'=>5,'state'=>'working','receipt_id'=>null,'replayed'=>false,
        'binding'=>['client_id'=>91,'status'=>'active'],'ticket'=>['client_id'=>91,'status'=>'in_progress','assignee_id'=>null,'merged_into_id'=>null,'resolved_at'=>null],
        'pending_grant'=>null,'accepted_continuation'=>['grant_key'=>$request['grant_key'],'continuation_key'=>$request['continuation_key'],
            'event_key'=>$request['event_key'],'version'=>5,'accepted_at'=>$resume['accepted_at'],'request_sha256'=>$resume['request_sha256'],'original_receipt'=>$resume]];
$intent=['body'=>$body,'workflow'=>$cw,'remote_client_id'=>91];
wf_check(westy_continuation_request_valid($statusRequest)&&$statusRequest['expected_version']===0&&$statusRequest['summary']===''
    &&$statusRequest['grant_key']===null&&$statusRequest['continuation_key']===null,'status request has exact null/read-only shape');
wf_check(westy_continuation_status_valid($statusRequest,$status,88)&&westy_continuation_owned($intent,$status),'fresh v2 ownership with exact accepted association');
$bad=$status;$bad['ticket']['client_id']=92;
wf_check(!westy_continuation_status_valid($statusRequest,$bad,88),'different remote binding and ticket client IDs cannot borrow authority');
$bad=$status;$bad['customer_id']=westy_workflow_uuid();
wf_check(!westy_continuation_status_valid($statusRequest,$bad,88),'different permanent customer UUID cannot borrow remote case authority');
$bad=$status;$bad['binding']['client_id']=92;$bad['ticket']['client_id']=92;
wf_check(westy_continuation_status_valid($statusRequest,$bad,88)&&!westy_continuation_owned($intent,$bad),'changed internally matching remote binding cannot override the accepted association');
foreach(array_keys($status) as $key){$bad=$status;unset($bad[$key]);wf_check(!westy_continuation_status_valid($statusRequest,$bad,88),'status requires field '.$key);}
foreach(['working','needs_human','human_owned','resolved'] as $state){
    $later=$status;$later['version']=6;$later['state']=$state;
    if($state!=='working')$later['ticket']['assignee_id']=7;
    wf_check(westy_continuation_status_valid($statusRequest,$later,88),'original receipt survives later state '.$state);
    wf_check(westy_continuation_owned($intent,$later)===($state==='working'),'historical acceptance cannot override current '.$state);
}
foreach(['merged_into_id'=>9,'resolved_at'=>'2026-11-03T18:01:00Z','assignee_id'=>7,'status'=>'resolved'] as $key=>$value){
    $bad=$status;$bad['ticket'][$key]=$value;wf_check(!westy_continuation_owned($intent,$bad),'current ticket '.$key.' prevents authority');
}
foreach(['open','waiting','resolved','In Progress','Open','Waiting','Resolved','closed','Closed'] as $ticketStatus){
    $bad=$status;$bad['ticket']['status']=$ticketStatus;
    wf_check(!westy_continuation_owned($intent,$bad),'only canonical in_progress grants current ownership, not '.$ticketStatus);
}
foreach(['original_receipt'=>null,'request_sha256'=>str_repeat('1',64),'grant_key'=>westy_workflow_uuid(),'version'=>6] as $key=>$value){
    $bad=$status;$bad['accepted_continuation'][$key]=$value;wf_check(!westy_continuation_status_valid($statusRequest,$bad,88),'accepted association mismatch refused: '.$key);
}
$raw=json_encode($status,JSON_THROW_ON_ERROR);
wf_check(westy_continuation_json($raw)===$status,'strict nested status JSON round trip');
foreach([substr($raw,0,-1).',"ok":true}',str_replace('"client_id":91','"client_id":91,"client_id":91',$raw),
    substr($raw,0,-1).',"\\u006fk":true}'] as $bad)wf_check(westy_continuation_json($bad)===null,'duplicate or escaped duplicate JSON keys refused');
$grantStatus=$status;$grantStatus['state']='needs_human';$grantStatus['version']=4;$grantStatus['accepted_continuation']=null;
$grantStatus['ticket']['status']='open';$grantStatus['ticket']['assignee_id']=7;$grantStatus['pending_grant']=$grant;
wf_check(westy_continuation_status_valid($statusRequest,$grantStatus,88),'exact current assignee grant discoverable');
$grantStatus['ticket']['assignee_id']=8;
wf_check(!westy_continuation_status_valid($statusRequest,$grantStatus,88),'stale assignee grant cannot be discovered');
echo "Westy workflow: $passed passed.\n";
