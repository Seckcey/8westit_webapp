<?php
/** Real producer/resolver with synthetic SQLite or explicitly opted-in disposable MySQL. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
$tmp=sys_get_temp_dir().'/mp-hardware-'.bin2hex(random_bytes(8));mkdir($tmp.'/lib',0700,true);mkdir($tmp.'/config',0700,true);mkdir($tmp.'/resources',0700,true);
foreach(glob(__DIR__.'/../lib/*.php') as $f)copy($f,$tmp.'/lib/'.basename($f));
// Only remote transport is synthetic; tick selection, status validation and writes stay real.
$transport=file_get_contents($tmp.'/lib/westy_workflow.php');
$start=strpos($transport,'function westy_workflow_send(string $body): array');
$end=strpos($transport,'function westy_workflow_receipt_valid',$start);
if($start===false||$end===false)throw new RuntimeException('Hardware transport fixture seam changed.');
$transport=substr($transport,0,$start)."function westy_workflow_send(string \$body): array { return (\$GLOBALS['hw_tick_sender'])(\$body); }\n\n".substr($transport,$end);
file_put_contents($tmp.'/lib/westy_workflow.php',$transport);
foreach(glob(__DIR__.'/../resources/*.json') as $f)copy($f,$tmp.'/resources/'.basename($f));
file_put_contents($tmp.'/config/config.php','<?php return '.var_export(['tenancy'=>['mode'=>'pool'],'westy_workflow'=>['enabled'=>true,'hmac_secret'=>str_repeat('synthetic-hardware-',3)]],true).';');
register_shutdown_function(static function()use($tmp):void{foreach(['lib','config','resources'] as $dir){foreach(glob($tmp.'/'.$dir.'/*') as $f)unlink($f);rmdir($tmp.'/'.$dir);}rmdir($tmp);});
require $tmp.'/lib/westy_hardware.php';require $tmp.'/lib/westy_cleanup_stop.php';
$passes=0;
function hw_check(bool $ok,string $name): void{global $passes;if(!$ok)throw new RuntimeException('FAIL '.$name);$passes++;}
function hw_refuse(callable $fn,string $name): void{try{$fn();}catch(Throwable){hw_check(true,$name);return;}hw_check(false,$name);}
if($path=getenv('MP_HW_VERIFY_RECEIPT')){
    $v=json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);$original=json_decode($v['raw'],true,16,JSON_THROW_ON_ERROR);
    hw_check(mp_hw_receipt_valid($original,$v['receipt'],3096),'actual Safeharbor receipt validates in actual Milepost consumer');
    hw_check(hash_equals(hash('sha256',$v['raw']),$v['receipt']['request_sha256']),'actual receiver receipt binds exact producer bytes');
    hw_check(mp_hw_status_valid($v['status_request'],$v['status'],$original,3096),'actual Safeharbor current status and immutable original validate');
    echo "PASS actual cross-app receipt/status interoperability\n";exit;
}
if ($path = getenv('MP_HW_VERIFY_STAFF_CONTRACT')) {
    $contract = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    $examples = $contract['examples'];
    foreach (['not_tracked', 'queued', 'provider_accepted'] as $example) {
        hw_check(mp_hw_staff_status_valid($examples['request'], $examples[$example], 51, 8), 'Safeharbor staff wire '.$example);
    }
    echo "PASS frozen Safeharbor staff wire examples\n";
    exit;
}
$mysql=getenv('MP_HARDWARE_MYSQL')==='YES';$admin=null;$schema=null;
if($mysql){
    if(getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'||!preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/D',(string)getenv('MILEPOST_TEST_DB_NAME')))throw new RuntimeException('Disposable DB opt-in required');
    $schema=getenv('MILEPOST_TEST_DB_NAME').'_hardware';$dsn='mysql:host='.getenv('MILEPOST_TEST_DB_HOST').';port='.(getenv('MILEPOST_TEST_DB_PORT')?:3306).';charset=utf8mb4';
    $options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC];
    $admin=new PDO($dsn,getenv('MILEPOST_TEST_DB_USER'),getenv('MILEPOST_TEST_DB_PASS'),$options);
    $admin->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4');
    register_shutdown_function(static function()use($admin,$schema):void{$admin->exec('DROP DATABASE IF EXISTS `'.$schema.'`');});
    $pdo=new PDO($dsn.';dbname='.$schema,getenv('MILEPOST_TEST_DB_USER'),getenv('MILEPOST_TEST_DB_PASS'),$options);
}else $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$int=$mysql?'INT UNSIGNED':'INTEGER';
$pdo->exec("CREATE TABLE tenants(id $int PRIMARY KEY,slug VARCHAR(100),status VARCHAR(20),name VARCHAR(100));
CREATE TABLE users(id $int PRIMARY KEY,tenant_id $int,role VARCHAR(20),is_active INTEGER);
CREATE TABLE agents(id $int PRIMARY KEY,tenant_id $int,client_id $int,agent_uid VARCHAR(36),is_archived INTEGER,os_name VARCHAR(100),capabilities_json TEXT,agent_version VARCHAR(32),target_version VARCHAR(32) DEFAULT NULL,update_held INTEGER DEFAULT 0);
CREATE TABLE clients(id $int PRIMARY KEY,tenant_id $int,suite_customer_id VARCHAR(36),suite_customer_version INTEGER);
CREATE TABLE managed_customer_outbox(tenant_id $int,suite_customer_id VARCHAR(36),source_version INTEGER,status VARCHAR(20));
CREATE TABLE alerts(id $int PRIMARY KEY,agent_id $int);
CREATE TABLE westy_diag_sessions(id $int PRIMARY KEY,tenant_id $int,agent_id $int,workflow_key VARCHAR(36));
CREATE TABLE westy_diag_probes(id $int PRIMARY KEY,session_id $int,job_id $int,decision VARCHAR(20),seq INTEGER);
CREATE TABLE jobs(id $int PRIMARY KEY,agent_id $int,status VARCHAR(20),exit_code INTEGER,finished_at DATETIME,payload TEXT,output TEXT,job_type VARCHAR(20));
CREATE TABLE scripts(id $int PRIMARY KEY,tenant_id $int,catalog_key VARCHAR(100),body TEXT);
CREATE TABLE repair_executions(generation $int PRIMARY KEY,tenant_id $int,agent_id $int,client_id $int,customer_id VARCHAR(36),job_id $int,script_sha256 VARCHAR(64),delivered_at DATETIME,refused_at DATETIME);
CREATE TABLE westy_alert_workflows(id VARCHAR(36) PRIMARY KEY,tenant_id $int,agent_id $int,alert_id $int,session_id $int,tenant_slug VARCHAR(100),customer_id VARCHAR(36),ticket_id $int,ticket_url VARCHAR(255),remote_version INTEGER,remote_state VARCHAR(24),pending_payload TEXT,updated_at DATETIME);");
if($mysql){require __DIR__.'/sql_file.php';mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'));}
else $pdo->exec("CREATE TABLE westy_device_contacts(tenant_id INTEGER,agent_id INTEGER,client_id INTEGER,customer_id TEXT,agent_identity_sha256 TEXT,reference TEXT,revision INTEGER,email TEXT,updated_by INTEGER,updated_at TEXT,PRIMARY KEY(tenant_id,agent_id));
CREATE TABLE westy_device_cleanup_stops(tenant_id INTEGER,agent_id INTEGER,client_id INTEGER,customer_id TEXT,agent_identity_sha256 TEXT,stopped INTEGER,revision INTEGER,reason TEXT,authority_ref TEXT,updated_by INTEGER,updated_at TEXT,PRIMARY KEY(tenant_id,agent_id));
CREATE TABLE westy_hardware_issues(issue_key TEXT PRIMARY KEY,tenant_id INTEGER,workflow_id TEXT,constraint_code TEXT,decision_revision INTEGER,decision_code TEXT,decision_basis TEXT,decision_reason TEXT,decision_sha256 TEXT,decided_by INTEGER,created_at TEXT,updated_at TEXT,UNIQUE(tenant_id,workflow_id,constraint_code));
CREATE TABLE westy_hardware_findings(id INTEGER PRIMARY KEY AUTOINCREMENT,finding_key TEXT UNIQUE,tenant_id INTEGER,workflow_id TEXT,issue_key TEXT,decision_revision INTEGER,device_binding_key TEXT,evidence_sha256 TEXT,source_job_id INTEGER,evidence_json TEXT,pending_payload TEXT,receipt_json TEXT,delivery_state TEXT DEFAULT 'prepared',attempts INTEGER DEFAULT 0,next_attempt_at TEXT,last_error TEXT,status_pending INTEGER DEFAULT 0,status_attempts INTEGER DEFAULT 0,next_status_at TEXT,last_status_at TEXT,current_status_json TEXT,created_at TEXT,UNIQUE(tenant_id,issue_key,decision_revision,evidence_sha256));
CREATE TABLE westy_hardware_deliveries(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,finding_key TEXT,sequence_number INTEGER,event_key TEXT UNIQUE,payload TEXT,request_sha256 TEXT,state TEXT DEFAULT 'pending',response_json TEXT,last_error TEXT,attempts INTEGER DEFAULT 0,created_at TEXT,finished_at TEXT,UNIQUE(tenant_id,finding_key,sequence_number));");
$customer='11111111-1111-4111-8111-111111111111';$workflow='22222222-2222-4222-8222-222222222222';
$pdo->exec("INSERT INTO tenants VALUES(1,'8west','active','Fixture'),(2,'other','active','Other');INSERT INTO users VALUES(10,1,'tech',1),(11,2,'tech',1);INSERT INTO agents(id,tenant_id,client_id,agent_uid,is_archived,os_name,capabilities_json,agent_version) VALUES(23,1,4,'33333333-3333-4333-8333-333333333333',0,'Windows 11','{}','1.0'),(24,2,5,'44444444-4444-4444-8444-444444444444',0,'Windows 11','{}','1.0');
INSERT INTO clients VALUES(4,1,'$customer',1),(5,2,'55555555-5555-4555-8555-555555555555',1);INSERT INTO managed_customer_outbox VALUES(1,'$customer',1,'active'),(2,'55555555-5555-4555-8555-555555555555',1,'active');INSERT INTO alerts VALUES(3176,23);
INSERT INTO westy_diag_sessions VALUES(33,1,23,'$workflow');INSERT INTO westy_alert_workflows VALUES('$workflow',1,23,3176,33,'8west','$customer',3096,'https://safeharbor.8westit.com/ticket.php?id=3096',6,'needs_human',NULL,CURRENT_TIMESTAMP);");
$source=westy_workflow_checks()['storage'];$at=gmdate('Y-m-d H:i:s',time()-60);
$insert=$pdo->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?,?,?)');
$insert->execute([11512,23,'done',0,$at,$source,json_encode(['DeviceID'=>'C:','Size'=>100000000000,'FreeSpace'=>1000000000]),'powershell']);
$insert->execute([11513,24,'done',0,$at,$source,'{}','powershell']);
$pdo->exec("INSERT INTO westy_diag_probes VALUES(1,33,11512,'auto',1)");
$receiptInsert=$pdo->prepare('INSERT INTO repair_executions VALUES(?,?,?,?,?,?,?,?,?)');
$receiptInsert->execute([1,1,23,4,$customer,11512,hash('sha256',$source),$at,null]);
$accepted=[];$remote=['version'=>7,'state'=>'human_owned'];
$sender=static function(string $body)use(&$accepted,&$remote):array{
    $q=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    if($q['schema_version']===1)return ['ok'=>true,'action'=>'status','event_key'=>$q['event_key'],'receipt_id'=>null,'workflow_key'=>$q['workflow_key'],'tenant_slug'=>$q['tenant_slug'],'customer_id'=>$q['customer_id'],'alert_key'=>$q['alert_key']]+$remote+['ticket_id'=>3096,'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=3096'];
    if($q['action']==='hardware_status'){
        if(!isset($accepted[$q['finding_key']]))return ['ok'=>false,'error'=>'hardware_finding_not_found'];
        $original=$accepted[$q['finding_key']];
        return array_intersect_key($q,array_flip(['schema_version','action','event_key','workflow_key','tenant_slug','customer_id','alert_key','finding_key']))
            +['ok'=>true,'ticket_id'=>3096,'outcome'=>'needs_hardware_upgrade']+$remote
            +['ticket'=>['status'=>'open','assignee_id'=>10,'client_id'=>4],'notice'=>['id'=>$original['notice_id'],'state'=>'no_device_contact','detail_code'=>'no_device_contact','mail_queue_id'=>null],'original_receipt'=>$original];
    }
    if($q['expected_version']!==$remote['version'])return ['ok'=>false,'error'=>'version_conflict'];
    if($remote['state']!=='human_owned')$remote=['version'=>$remote['version']+1,'state'=>'needs_human'];
    $receipt=['schema_version'=>3,'ok'=>true,'action'=>'hardware_outcome','event_key'=>$q['event_key'],'workflow_key'=>$q['workflow_key'],'tenant_slug'=>$q['tenant_slug'],'customer_id'=>$q['customer_id'],'alert_key'=>$q['alert_key'],'ticket_id'=>3096,'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id=3096']+$remote+['receipt_id'=>$q['event_key'],'finding_key'=>$q['finding_key'],'issue_key'=>$q['issue_key'],'decision_revision'=>$q['decision_revision'],'outcome'=>'needs_hardware_upgrade','notice_id'=>19,'deduplicated'=>false,'request_sha256'=>hash('sha256',$body),'replayed'=>false];
    $accepted[$q['finding_key']]=$receipt;return $receipt;
};
$belowFloorSummary = false;
tenant_scope(1,static function()use($pdo,$workflow,$source,$sender,$mysql,$schema,$tmp,&$remote,&$belowFloorSummary):void{
    hw_check(mp_hw_available($pdo),'additive storage available');
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>33]),'disk-full with no decision produces no hardware finding');
    hw_refuse(fn()=>mp_hw_record($pdo,$workflow,11513,'storage_capacity','component_upgrade','owner_preserve_data','Retain required data.',10),'cross-device/cross-tenant job refused');
    hw_refuse(fn()=>mp_hw_record($pdo,$workflow,11512,'storage_capacity','component_upgrade','owner_preserve_data','Retain required data.',11),'cross-tenant actor refused');
    hw_refuse(fn()=>mp_hw_record($pdo,$workflow,11512,'storage_capacity','component_upgrade','owner_preserve_data','Retain required data.',0),'model cannot invent an owner decision');
    $pdo->exec("UPDATE repair_executions SET customer_id='99999999-9999-4999-8999-999999999999' WHERE generation=1");
    hw_refuse(fn()=>mp_hw_record($pdo,$workflow,11512,'storage_capacity','component_upgrade','owner_preserve_data','Retain required data.',10),'historical foreign-customer job refused after device reassignment');
    $pdo->exec("UPDATE repair_executions SET customer_id='11111111-1111-4111-8111-111111111111' WHERE generation=1");
    $f=mp_hw_record($pdo,$workflow,11512,'storage_capacity','component_upgrade','owner_preserve_data','Owner chose a storage upgrade and retention of required data.',10);
    hw_check($f['delivery_state']==='prepared','offline-safe evidence saved before receiver call');
    $again=mp_hw_record($pdo,$workflow,11512,'storage_capacity','component_upgrade','owner_preserve_data','Owner chose a storage upgrade and retention of required data.',10);
    hw_check($again['finding_key']===$f['finding_key'],'same evidence and decision retains stable finding');
    hw_check($pdo->query('SELECT pending_payload FROM westy_alert_workflows')->fetchColumn()===null,'hardware never replaces v1 pending operation');
    hw_check($pdo->query('SELECT remote_state FROM westy_alert_workflows')->fetchColumn()==='needs_human','recording hardware cannot acquire remote ownership');
    hw_check(!mp_cleanup_stopped($pdo,23),'hardware finding never silently creates cleanup Stop');
    $f=mp_hw_deliver($pdo,$f['finding_key'],$sender);$payload=json_decode($f['pending_payload'],true);
    hw_check($f['delivery_state']==='accepted'&&$payload['expected_version']===7,'fresh original-ticket version committed before delivery');
    hw_check(str_contains($payload['summary'],'GB free of')&&!str_contains($payload['summary'],'total_bytes'),'ticket/client summary explains measured capacity without internal JSON field names');
    hw_check(!str_contains($payload['summary'],'11512')&&(int)$f['source_job_id']===11512&&json_decode($f['evidence_json'],true)['measurement']['source_job_id']===11512,'client summary omits internal job identifiers while structured source evidence retains them');
    hw_check(mp_hw_receipt_valid($payload,json_decode($f['receipt_json'],true),3096),'exact immutable acceptance validated');
    hw_check($pdo->query('SELECT remote_state FROM westy_alert_workflows')->fetchColumn()==='human_owned'&&(int)$f['status_pending']===0,'fresh hardware status updates current ownership after normal acceptance');
    $r=['schema_version'=>1,'tenant_slug'=>'8west','customer_id'=>$payload['customer_id'],'workflow_key'=>$workflow,'alert_key'=>'alert:3176','ticket_id'=>3096,'device_id'=>23,'device_binding_key'=>$payload['device_binding_key'],'finding_key'=>$f['finding_key'],'issue_key'=>$f['issue_key'],'decision_revision'=>1,'request_key'=>str_repeat('a',32)];
    hw_check(mp_hw_resolve_contact($pdo,$r,time())['contact_state']==='absent','authoritative no device relation is absent');
    mp_hw_save_contact($pdo,23,10,'Person@Example.Test',0);$contact=mp_hw_contact($pdo,23);
    $resolved=mp_hw_resolve_contact($pdo,$r,time());
    hw_check($resolved['contact_state']==='present'&&$resolved['email']==='person@example.test','explicit current device contact resolves');
    hw_check($resolved['contact_reference']===$contact['reference']&&$resolved['contact_revision']===1,'explicit contact identity and revision are stable');
    hw_check(strtotime($resolved['expires_at'])-strtotime($resolved['resolved_at'])===30,'resolver response expires after thirty seconds');
    hw_refuse(fn()=>mp_hw_save_contact($pdo,23,10,'new@example.test',0),'stale contact update cannot overwrite newer mapping');
    mp_hw_save_contact($pdo,23,10,'new@example.test',1);
    hw_check(mp_hw_resolve_contact($pdo,$r,time())['contact_revision']===2,'delayed notice sees changed current email revision');
    mp_hw_save_contact($pdo,23,10,'',2);
    hw_check(mp_hw_resolve_contact($pdo,$r,time())['contact_state']==='absent','explicit removal is authoritative absence');
    hw_check(mp_hw_resolve_contact($pdo,array_replace($r,['device_id'=>24]),time())['contact_state']==='stale','forged device cannot receive contact');
    hw_check(mp_hw_resolve_contact($pdo,array_replace($r,['customer_id'=>westy_workflow_uuid()]),time())['contact_state']==='stale','forged customer cannot receive contact');
    $pdo->exec("UPDATE managed_customer_outbox SET status='inactive' WHERE tenant_id=1");hw_check(mp_hw_resolve_contact($pdo,$r,time())['contact_state']==='stale','inactive current canonical customer cannot select contact');
    $pdo->exec("UPDATE managed_customer_outbox SET status='active' WHERE tenant_id=1");
    $pdo->exec("UPDATE agents SET agent_uid='66666666-6666-4666-8666-666666666666' WHERE id=23");
    hw_check(mp_hw_resolve_contact($pdo,$r,time())['contact_state']==='stale','device rebind invalidates old finding contact');
    $pdo->exec("UPDATE agents SET agent_uid='33333333-3333-4333-8333-333333333333' WHERE id=23");
    $new=mp_hw_record($pdo,$workflow,11512,'storage_capacity','component_upgrade','owner_preserve_data','Same plan with revised explanatory prose.',10);
    hw_check($new['finding_key']!==$f['finding_key']&&(int)$new['decision_revision']===1,'changed prose is evidence history, not new notice decision');
    $change=mp_hw_record($pdo,$workflow,11512,'storage_capacity','replace_computer','owner_preserve_data','Owner now prefers a replacement computer.',10);
    hw_check((int)$change['decision_revision']===2&&$change['issue_key']===$f['issue_key'],'actual preferred option change advances stable issue revision');
    hw_check(mp_hw_resolve_contact($pdo,$r,time())['contact_state']==='stale','old revision cannot select a recipient after a changed upgrade decision');
    $fail=static function(string $body)use($sender):array{$q=json_decode($body,true);return $q['schema_version']===1?$sender($body):['ok'=>false];};
    $pending=mp_hw_deliver($pdo,$new['finding_key'],$fail);$frozen=$pending['pending_payload'];
    $pdo->exec('UPDATE westy_hardware_findings SET next_attempt_at=NULL');$pending=mp_hw_deliver($pdo,$new['finding_key'],$fail);
    hw_check($pending['pending_payload']===$frozen&&(int)$pending['attempts']===2,'lost receipt retry preserves exact frozen event bytes');
    $race=true;
    $raced=mp_hw_deliver($pdo,$change['finding_key'],static function(string $body)use($sender,&$remote,&$race):array{
        $q=json_decode($body,true);
        if($q['action']==='hardware_outcome'&&$race){$race=false;$remote['version']++;}
        return $sender($body);
    });
    $first=$pdo->query("SELECT * FROM westy_hardware_deliveries WHERE finding_key='".$change['finding_key']."' ORDER BY sequence_number")->fetchAll();
    hw_check(count($first)===2&&$first[0]['state']==='refused'&&$first[1]['state']==='pending','confirmed version conflict and same-scope absence append a fresh delivery event');
    $beforeFacts=json_decode($first[0]['payload'],true);$afterFacts=json_decode($first[1]['payload'],true);
    hw_check($beforeFacts['event_key']!==$afterFacts['event_key']&&$afterFacts['expected_version']===$remote['version'],'replacement event uses fresh UUID and current ticket version');
    foreach(['event_key','expected_version','occurred_at'] as $key){unset($beforeFacts[$key],$afterFacts[$key]);}
    hw_check($beforeFacts===$afterFacts&&$raced['pending_payload']===$first[0]['payload'],'all finding facts and the original frozen request remain unchanged after recovery');
    $raced=mp_hw_deliver($pdo,$change['finding_key'],$sender);
    hw_check($raced['delivery_state']==='accepted'&&json_decode($raced['receipt_json'],true)['event_key']===json_decode($first[1]['payload'],true)['event_key'],'new event acceptance retains the refused attempt and its receipt');
    $historicalReceipt=$raced['receipt_json'];$remote=['version'=>$remote['version']+1,'state'=>'needs_human'];
    $pdo->exec("UPDATE westy_hardware_findings SET next_status_at=NULL WHERE finding_key='".$change['finding_key']."'");
    $raced=mp_hw_refresh_status($pdo,$change['finding_key'],$sender);
    hw_check($raced['receipt_json']===$historicalReceipt&&$pdo->query('SELECT remote_state FROM westy_alert_workflows')->fetchColumn()==='needs_human','current ownership refresh never rewrites historical human-owned acceptance');
    $lost=mp_hw_record($pdo,$workflow,11512,'storage_capacity','replace_computer','owner_preserve_data','Same replacement plan with a lost accepted response.',10);
    $lost=mp_hw_deliver($pdo,$lost['finding_key'],static function(string $body)use($sender):array{
        $r=$sender($body);if(json_decode($body,true)['action']==='hardware_outcome')throw new RuntimeException('Synthetic lost response');return $r;
    });
    hw_check($lost['delivery_state']==='accepted'&&(int)$lost['attempts']===1&&(int)$lost['status_pending']===0,'lost accepted response reconciles by actual finding status without a second event');
    $pdo->exec('UPDATE westy_hardware_findings SET next_attempt_at=NULL');
    $thrown=mp_hw_deliver($pdo,$new['finding_key'],static function():array{throw new RuntimeException('Synthetic transport exception');});
    hw_check((int)$thrown['attempts']===3&&$thrown['pending_payload']===$frozen&&mp_hw_delivery($pdo,$new['finding_key'])['state']==='pending','sender exception commits bounded attempt accounting and preserves uncertain original event');
    $statusFail=mp_hw_record($pdo,$workflow,11512,'storage_capacity','replace_computer','owner_preserve_data','Same replacement plan with temporarily unavailable current status.',10);
    $statusFail=mp_hw_deliver($pdo,$statusFail['finding_key'],static function(string $body)use($sender):array{
        if(json_decode($body,true)['action']==='hardware_status')throw new RuntimeException('Synthetic status outage');return $sender($body);
    });
    hw_check($statusFail['delivery_state']==='accepted'&&(int)$statusFail['status_pending']===1&&$statusFail['receipt_json']!==null,'failed current-status read retains accepted delivery and separately pending status');
    $acceptedReceipt=$statusFail['receipt_json'];$remote=['version'=>$remote['version']+1,'state'=>'human_owned'];
    $pdo->exec("UPDATE westy_hardware_findings SET next_status_at=NULL WHERE finding_key='".$statusFail['finding_key']."'");
    $statusFail=mp_hw_deliver($pdo,$statusFail['finding_key'],$sender);
    hw_check($statusFail['receipt_json']===$acceptedReceipt&&(int)$statusFail['attempts']===1&&(int)$statusFail['status_pending']===0&&$pdo->query('SELECT remote_state FROM westy_alert_workflows')->fetchColumn()==='human_owned','status retry refreshes cache without resubmitting an accepted event');
    $statusCalls=0;$lostReceipt=$lost['receipt_json'];
    $unavailable=static function()use(&$statusCalls):array{$statusCalls++;throw new RuntimeException('Synthetic prolonged status outage');};
    for($n=0;$n<11;$n++){
        $pdo->exec("UPDATE westy_hardware_findings SET next_status_at=NULL WHERE finding_key='".$lost['finding_key']."'");
        $lost=mp_hw_refresh_status($pdo,$lost['finding_key'],$unavailable);
    }
    hw_check($statusCalls===10&&$lost['delivery_state']==='accepted'&&$lost['receipt_json']===$lostReceipt&&(int)$lost['status_pending']===0&&$lost['last_error']==='hardware_status_needs_operator','status transport exceptions stop after ten attempts without revoking immutable acceptance');
    // The first status is valid but mail processing has not finished yet. No UI refresh follows.
    $pdo->exec("UPDATE westy_hardware_findings SET next_attempt_at='2099-01-01 00:00:00',next_status_at='2099-01-01 00:00:00'");
    $async=mp_hw_record($pdo,$workflow,11512,'storage_capacity','replace_computer','owner_preserve_data','Synthetic asynchronous notice on the same original case.',10);
    $noticeState='pending';$asyncActions=[];$asyncStatusIds=[];
    $asyncSender=static function(string $body)use($sender,&$noticeState,&$asyncActions,&$asyncStatusIds):array{
        $q=json_decode($body,true);
        if($q['action']==='hardware_staff_status')return ['ok'=>false,'error'=>'handoff_http_422'];
        $asyncActions[]=$q['action'];$r=$sender($body);
        if($q['action']==='hardware_status'&&($r['ok']??false)){
            $asyncStatusIds[]=$q['finding_key'];
            $r['notice']['state']=$noticeState;
            $r['notice']['detail_code']=$noticeState==='pending'?'recipient_verification_pending':$noticeState;
        }
        return $r;
    };
    $async=mp_hw_deliver($pdo,$async['finding_key'],$asyncSender);
    hw_check($async['delivery_state']==='accepted'&&json_decode($async['current_status_json'],true)['notice']['state']==='pending','accepted human-owned finding initially caches the actual pending notice');
    $asyncPending=$async['current_status_json'];
    $asyncReceipt=$async['receipt_json'];$asyncBody=$async['pending_payload'];$asyncDelivery=mp_hw_delivery($pdo,$async['finding_key']);
    $pdo->prepare("UPDATE westy_hardware_findings SET next_status_at='2000-01-01 00:00:00' WHERE finding_key=?")->execute([$async['finding_key']]);
    $noticeState='no_device_contact';$GLOBALS['hw_tick_sender']=$asyncSender;
    try{mp_hw_tick($pdo);}finally{unset($GLOBALS['hw_tick_sender']);}
    $async=mp_hw_finding($pdo,$async['finding_key']);
    hw_check(json_decode($async['current_status_json'],true)['notice']['state']==='no_device_contact','normal hardware tick follows pending to no_device_contact after accepted human_owned without a UI refresh');
    hw_check($async['receipt_json']===$asyncReceipt&&$async['pending_payload']===$asyncBody&&mp_hw_delivery($pdo,$async['finding_key'])===$asyncDelivery
        &&(int)$async['attempts']===1&&count(array_filter($asyncActions,static fn($a)=>$a==='hardware_outcome'))===1,'asynchronous status follow-up preserves original receipt, frozen event and submission attempts');
    $tick=static function(?callable $transport=null)use($pdo,$asyncSender):void{
        $GLOBALS['hw_tick_sender']=$transport??$asyncSender;
        try{mp_hw_tick($pdo);}finally{unset($GLOBALS['hw_tick_sender']);}
    };
    hw_check((int)$async['status_pending']===0&&$async['next_status_at']===null,'terminal no-contact status removes its asynchronous schedule');
    $calls=count($asyncActions);$tick();
    hw_check(count($asyncActions)===$calls,'a terminal notice causes no scheduled status or outcome call');
    // Match the pre-fix production shape: accepted + flag zero + a due status timestamp.
    $pdo->prepare("UPDATE westy_hardware_findings SET current_status_json=?,status_pending=0,next_status_at='2000-01-01 00:00:00' WHERE finding_key=?")
        ->execute([$asyncPending,$async['finding_key']]);
    $tick();$async=mp_hw_finding($pdo,$async['finding_key']);
    hw_check(count($asyncActions)===$calls+1&&end($asyncActions)==='hardware_status'&&json_decode($async['current_status_json'],true)['notice']['state']==='no_device_contact',
        'normal tick recovers an already accepted legacy flag-zero schedule without resubmission or a manual repair');
    $pdo->prepare("UPDATE westy_hardware_findings SET status_pending=1,next_status_at='2099-01-01 00:00:00' WHERE finding_key=?")->execute([$async['finding_key']]);
    $calls=count($asyncActions);$tick();
    hw_check(count($asyncActions)===$calls,'future-due accepted status is not read early');
    foreach(['pending','verifying','verification_failed','queued','sending','failed'] as $noticeState){
        $pdo->prepare("UPDATE westy_hardware_findings SET next_status_at='2000-01-01 00:00:00' WHERE finding_key=?")->execute([$async['finding_key']]);
        $tick();$async=mp_hw_finding($pdo,$async['finding_key']);
        hw_check((int)$async['status_pending']===1&&$async['next_status_at']>gmdate('Y-m-d H:i:s')&&(int)$async['status_attempts']===0,
            $noticeState.' remains scheduled while the existing receiver notice can advance');
    }
    foreach(['no_device_contact','provider_accepted','uncertain','superseded','suppressed'] as $noticeState){
        $pdo->prepare("UPDATE westy_hardware_findings SET status_pending=1,next_status_at='2000-01-01 00:00:00' WHERE finding_key=?")->execute([$async['finding_key']]);
        $tick();$async=mp_hw_finding($pdo,$async['finding_key']);$calls=count($asyncActions);$tick();
        hw_check((int)$async['status_pending']===0&&$async['next_status_at']===null&&count($asyncActions)===$calls,
            $noticeState.' ends scheduled follow-up without changing the provider outcome');
    }
    $failedStatusActions=[];$statusUnavailable=static function(string $body)use(&$failedStatusActions):array{
        $failedStatusActions[]=json_decode($body,true)['action'];throw new RuntimeException('Synthetic async status outage');
    };
    for($attempt=1;$attempt<=10;$attempt++){
        $pdo->prepare("UPDATE westy_hardware_findings SET status_pending=1,next_status_at='2000-01-01 00:00:00' WHERE finding_key=?")->execute([$async['finding_key']]);
        $tick($statusUnavailable);$async=mp_hw_finding($pdo,$async['finding_key']);
        hw_check((int)$async['status_attempts']===$attempt&&$async['receipt_json']===$asyncReceipt&&$async['delivery_state']==='accepted'
            &&strtotime($async['next_status_at'].' UTC')>=time()+min(900,60*$attempt)-2,'async status outage retains accepted history and backoff attempt '.$attempt);
    }
    $pdo->prepare("UPDATE westy_hardware_findings SET next_status_at='2000-01-01 00:00:00' WHERE finding_key=?")->execute([$async['finding_key']]);
    $tick($statusUnavailable);
    hw_check(count($failedStatusActions)===10&&count(array_unique($failedStatusActions))===1&&$failedStatusActions[0]==='hardware_status'
        &&(int)$async['status_pending']===0&&$async['last_error']==='hardware_status_needs_operator','legacy due timestamp cannot restart an exhausted accepted status reconciliation');
    $noticeState='pending';$fair=[];$fairHistory=[];
    for($i=0;$i<6;$i++){
        $row=mp_hw_record($pdo,$workflow,11512,'storage_capacity','replace_computer','owner_preserve_data','Synthetic asynchronous fairness finding '.$i,10);
        $row=mp_hw_deliver($pdo,$row['finding_key'],$asyncSender);$fair[]=$row['finding_key'];
        $fairHistory[$row['finding_key']]=[$row['receipt_json'],$row['pending_payload'],$row['attempts'],mp_hw_delivery($pdo,$row['finding_key'])];
        $pdo->prepare("UPDATE westy_hardware_findings SET next_status_at='2000-01-01 00:00:00' WHERE finding_key=?")->execute([$row['finding_key']]);
    }
    $asyncStatusIds=[];$tick();
    hw_check(count($asyncStatusIds)===5&&!in_array($fair[5],$asyncStatusIds,true),'one hardware tick retains its five-finding work bound');
    foreach($asyncStatusIds as $id)$pdo->prepare("UPDATE westy_hardware_findings SET next_status_at='2001-01-01 00:00:00' WHERE finding_key=?")->execute([$id]);
    $asyncStatusIds=[];$tick();
    hw_check(count($asyncStatusIds)===5&&$asyncStatusIds[0]===$fair[5],'oldest due accepted finding progresses ahead of earlier IDs that are due again');
    $noticeState='no_device_contact';
    foreach($fair as $id)$pdo->prepare("UPDATE westy_hardware_findings SET next_status_at='2000-01-01 00:00:00' WHERE finding_key=?")->execute([$id]);
    $tick();$tick();$calls=count($asyncActions);$tick();
    foreach($fair as $id){$row=mp_hw_finding($pdo,$id);
        hw_check([$row['receipt_json'],$row['pending_payload'],$row['attempts'],mp_hw_delivery($pdo,$id)]===$fairHistory[$id]&&$row['next_status_at']===null,
            'fair status scheduling retains immutable acceptance and stops after terminal finding '.$id);
    }
    hw_check(count($asyncActions)===$calls,'completed asynchronous findings leave no recurring scheduled device-status calls');
    // A historical terminal device notice is eligible for a separate staff receipt read.
    $pdo->exec("UPDATE westy_hardware_findings SET next_status_at='2099-01-01 00:00:00'");
    $legacyId=$fair[0];$legacy=mp_hw_finding($pdo,$legacyId);
    $deviceStatus=json_decode($legacy['current_status_json'],true);
    unset($deviceStatus['staff_status']);
    $pdo->prepare('UPDATE westy_hardware_findings SET current_status_json=?,next_status_at=NULL WHERE finding_key=?')
        ->execute([json_encode($deviceStatus,JSON_THROW_ON_ERROR),$legacyId]);
    $legacyBefore = mp_hw_finding($pdo, $legacyId);
    $legacyDelivery = mp_hw_delivery($pdo, $legacyId);
    $staffCalls = [];
    $staffBodies = [];
    $staffReply = null;
    $staffNotice=['id'=>16,'recipient_user_id'=>19,'recipient_role'=>'owner','mail_queue_id'=>101,
        'state'=>'queued','detail_code'=>'submission_claimed','attempt'=>['number'=>1,'outcome'=>null,'transport'=>null,
            'provider_http'=>null,'attempted_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-2),'completed_at'=>null]];
    $staffReceiver=static function(string $body)use(&$staffCalls,&$staffBodies,&$staffNotice,&$staffReply,$deviceStatus):array{
        $q = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        $staffCalls[] = $q;
        $staffBodies[] = $body;
        $response = array_intersect_key($q,array_flip(['schema_version','action','event_key','workflow_key','tenant_slug','customer_id','alert_key','finding_key']))
            +['ok'=>true,'ticket_id'=>$deviceStatus['ticket_id'],'notice_id'=>$deviceStatus['notice']['id'],
                'recommendation_message_id'=>72,'no_device_contact_message_id'=>73,'staff_notice'=>$staffNotice];
        return $staffReply === null ? $response : $staffReply($response);
    };
    $tick($staffReceiver);
    $staffCached=json_decode(mp_hw_finding($pdo,$legacyId)['current_status_json'],true)['staff_status']??null;
    hw_check(count($staffCalls)===1&&$staffCalls[0]['action']==='hardware_staff_status'&&$staffCalls[0]['finding_key']===$legacyId
        &&($staffCached['response']['staff_notice']['state']??null)==='queued',
        'normal tick reads and caches a separate queued staff receipt for an already terminal device notice');
    $scopeKeys = ['schema_version', 'action', 'event_key', 'workflow_key', 'tenant_slug', 'customer_id', 'alert_key', 'occurred_at', 'finding_key'];
    $ts = time();
    $signature = hash_hmac('sha256', "safeharbor-westy-workflow-v1\n".$ts."\n".$staffBodies[0], str_repeat('synthetic-hardware-', 3));
    hw_check(mp_hw_keys($staffCalls[0], $scopeKeys) && in_array('X-8W-Signature: '.$signature, westy_workflow_headers($staffBodies[0], $ts), true),
        'the exact nine-field request uses the existing signed workflow channel');
    hw_check($staffCached['check_state'] === 'verified' && $staffCached['response']['staff_notice']['attempt']['outcome'] === null
        && mp_hw_stamp($staffCached['observed_at']) !== null && $staffCached['next_check_at'] > gmdate('Y-m-d H:i:s'),
        'queued is a verified in-flight receipt with a future staff check');
    $unclaimed = $staffCached['response'];
    foreach (['recipient_user_id', 'recipient_role', 'mail_queue_id', 'attempt'] as $key) $unclaimed['staff_notice'][$key] = null;
    hw_check(!mp_hw_staff_status_valid($staffCalls[0], $unclaimed, 3096, $deviceStatus['notice']['id']),
        'a queued claim without recipient, queue and attempt identities is impossible');
    $otherNotice = $deviceStatus;
    $otherNotice['notice']['id'] = $deviceStatus['notice']['id'] + 1;
    $otherNotice['original_receipt']['notice_id'] = $otherNotice['notice']['id'];
    $original = json_decode($legacyDelivery['payload'], true);
    $deviceRead = array_replace(mp_hw_status_request($original), ['event_key'=>$otherNotice['event_key']]);
    hw_check(mp_hw_status_valid($deviceRead, $otherNotice, $original, 3096)
        && mp_hw_staff_lookup_request($pdo, $legacyBefore, $otherNotice) === null,
        'a self-consistent cached device reply cannot rebind the immutable receipt notice');
    $tick($staffReceiver);
    hw_check(count($staffCalls) === 1, 'a future staff check is not read early');

    $readStaff = static function(string $id) use ($pdo): array {
        return json_decode(mp_hw_finding($pdo, $id)['current_status_json'], true)['staff_status'];
    };
    $staffDue = static function(string $id) use ($pdo): void {
        $snapshot = json_decode(mp_hw_finding($pdo, $id)['current_status_json'], true);
        $snapshot['staff_status']['next_check_at'] = '2000-01-01 00:00:00';
        $pdo->prepare('UPDATE westy_hardware_findings SET current_status_json=? WHERE finding_key=?')
            ->execute([json_encode($snapshot, JSON_THROW_ON_ERROR), $id]);
    };
    foreach (['event_key'=>'different', 'workflow_key'=>'different', 'tenant_slug'=>'other', 'customer_id'=>'different',
        'alert_key'=>'alert:777', 'finding_key'=>'different', 'ticket_id'=>3097, 'notice_id'=>20,
        'recommendation_message_id'=>'72', 'no_device_contact_message_id'=>0, 'extra'=>'unexpected'] as $key=>$value) {
        $staffReply = static fn(array $r): array => array_replace($r, [$key=>$value]);
        $staffDue($legacyId);
        $tick($staffReceiver);
        $checked = $readStaff($legacyId);
        hw_check($checked['check_state'] === 'unavailable' && $checked['response'] === $staffCached['response'],
            'an unbound or malformed '.$key.' cannot replace the verified staff observation');
    }
    foreach (['recommendation_message_id'=>74, 'no_device_contact_message_id'=>75] as $key=>$value) {
        $staffReply = static fn(array $r): array => array_replace($r, [$key=>$value]);
        $staffDue($legacyId);
        $tick($staffReceiver);
        $checked = $readStaff($legacyId);
        hw_check($checked['check_state'] === 'unavailable' && $checked['response'] === $staffCached['response'],
            'a changed '.$key.' cannot replace the original message binding');
    }
    $staffReply = static function(array $r): array {
        $r['staff_notice']['recipient_email'] = 'synthetic-staff@example.test';
        return $r;
    };
    $staffDue($legacyId);
    $tick($staffReceiver);
    hw_check($readStaff($legacyId)['check_state'] === 'unavailable'
        && !str_contains(mp_hw_finding($pdo, $legacyId)['current_status_json'], 'example.test'), 'unexpected recipient data is never cached');
    $staffReply = null;
    $staffNotice['state'] = 'provider_accepted';
    $staffNotice['detail_code'] = 'provider_accepted';
    $staffNotice['attempt'] = array_replace($staffNotice['attempt'], ['outcome'=>'provider_accepted', 'transport'=>'graph',
        'provider_http'=>202, 'completed_at'=>gmdate('Y-m-d\TH:i:s\Z')]);
    $staffDue($legacyId);
    $tick($staffReceiver);
    $acceptedStaff = $readStaff($legacyId);
    hw_check($acceptedStaff['check_state'] === 'verified' && $acceptedStaff['response']['staff_notice'] === $staffNotice
        && $acceptedStaff['next_check_at'] === null, 'provider acceptance settles the separate staff attempt and schedule');
    $calls = count($staffCalls);
    $tick($staffReceiver);
    hw_check(count($staffCalls) === $calls, 'settled staff receipt stops automatic polling');

    $stale = $staffCached['response']['staff_notice'];
    foreach (['legacy receiver'=>['unsupported', static fn():array => ['ok'=>false,'error'=>'handoff_http_422']],
        'migration unavailable'=>['unavailable', static fn():array => ['ok'=>false,'error'=>'handoff_http_503']],
        'stale queued receipt'=>['unavailable', static fn(array $r):array => array_replace($r, ['staff_notice'=>$stale])],
        'missing prior receipt'=>['unavailable', static fn(array $r):array => array_replace($r, ['staff_notice'=>null])]] as $case=>[$expected,$reply]) {
        $staffReply = $reply;
        $staffDue($legacyId);
        $tick($staffReceiver);
        $checked = $readStaff($legacyId);
        hw_check($checked['check_state'] === $expected && $checked['response'] === $acceptedStaff['response']
            && $checked['observed_at'] === $acceptedStaff['observed_at'] && $checked['next_check_at'] > gmdate('Y-m-d H:i:s'),
            $case.' leaves current staff status unknown while retaining earlier acceptance evidence');
    }
    $staffReply = null;
    $staffDue($legacyId);
    $calls = count($staffCalls);
    hw_refuse(static fn() => tenant_scope(2, static fn() => mp_hw_refresh_staff_status($pdo, $legacyId, $staffReceiver)),
        'another tenant cannot look up this accepted finding');
    $pdo->exec("UPDATE agents SET agent_uid='77777777-7777-4777-8777-777777777777' WHERE id=23");
    $tick($staffReceiver);
    hw_check(count($staffCalls) === $calls && $readStaff($legacyId)['check_state'] === 'unavailable',
        'a current device rebind excludes a fresh staff read and current receipt claim');
    $pdo->exec("UPDATE agents SET agent_uid='33333333-3333-4333-8333-333333333333' WHERE id=23");
    $afterStaff = mp_hw_finding($pdo, $legacyId);
    $deviceOnly = json_decode($afterStaff['current_status_json'], true);
    unset($deviceOnly['staff_status'], $afterStaff['current_status_json'], $legacyBefore['current_status_json']);
    hw_check($deviceOnly === $deviceStatus && $afterStaff === $legacyBefore && mp_hw_delivery($pdo, $legacyId) === $legacyDelivery,
        'staff checks preserve original device status, accepted delivery bytes and every device scheduler field');
    $saved = $readStaff($legacyId);
    $refreshed = json_decode(mp_hw_refresh_status($pdo, $legacyId, $asyncSender)['current_status_json'], true);
    $original = json_decode($legacyDelivery['payload'], true);
    $originalRead = array_replace(mp_hw_status_request($original), ['event_key'=>$refreshed['event_key']]);
    hw_check($refreshed['staff_status'] === $saved && !mp_hw_status_valid($originalRead, $refreshed, $original, 3096),
        'ordinary status refresh preserves local staff evidence and wire validation still rejects an extra field');
    unset($refreshed['staff_status']);
    hw_check(mp_hw_status_valid($originalRead, $refreshed, $original, 3096) && $refreshed['notice'] === $deviceStatus['notice'],
        'stripping only the local envelope restores the exact original device-status contract');

    $emptyId = $fair[1];
    $empty = json_decode(mp_hw_finding($pdo, $emptyId)['current_status_json'], true);
    unset($empty['staff_status']);
    $pdo->prepare('UPDATE westy_hardware_findings SET current_status_json=?,next_status_at=NULL WHERE finding_key=?')
        ->execute([json_encode($empty, JSON_THROW_ON_ERROR), $emptyId]);
    $staffReply = static fn():array => ['ok'=>false, 'error'=>'handoff_http_422'];
    $tick($staffReceiver);
    $unknown = $readStaff($emptyId);
    hw_check($unknown['check_state'] === 'unsupported' && $unknown['response'] === null && $unknown['observed_at'] === null,
        'a legacy receiver creates no staff receipt or delivery evidence');
    $staffNotice = null;
    $staffReply = static fn(array $r): array => array_replace($r, ['no_device_contact_message_id'=>null]);
    $staffDue($emptyId);
    $tick($staffReceiver);
    $emptyCheck = $readStaff($emptyId);
    hw_check($emptyCheck['check_state'] === 'verified' && $emptyCheck['response']['staff_notice'] === null
        && $emptyCheck['next_check_at'] > gmdate('Y-m-d H:i:s'), 'a supported null reply records no tracked receipt and schedules a later read');
    hw_check(array_unique(array_column($staffCalls, 'action')) === ['hardware_staff_status'],
        'the staff follow-up used only the read action across every response');
    if($mysql){
        hw_refuse(fn()=>$pdo->exec("UPDATE westy_hardware_findings SET evidence_json='{}' WHERE finding_key='".$new['finding_key']."'"),'database rejects mutation of immutable source evidence');
        hw_refuse(fn()=>$pdo->exec("UPDATE westy_hardware_findings SET pending_payload='{}' WHERE finding_key='".$new['finding_key']."'"),'database rejects rewriting a frozen external event');
        hw_refuse(fn()=>$pdo->exec("DELETE FROM westy_hardware_findings WHERE finding_key='".$new['finding_key']."'"),'database retains immutable finding history');
        hw_refuse(fn()=>$pdo->exec("UPDATE westy_hardware_deliveries SET payload='{}' WHERE event_key='".$first[0]['event_key']."'"),'database retains refused immutable delivery bytes');
        hw_refuse(fn()=>$pdo->exec("DELETE FROM westy_hardware_deliveries WHERE event_key='".$first[0]['event_key']."'"),'database retains append-only refused delivery history');
    }
    $signed=json_encode($r,JSON_THROW_ON_ERROR);$ts=(string)time();$secret=westy_workflow_config()['hmac_secret'];
    $server=['REQUEST_METHOD'=>'POST','REQUEST_URI'=>MP_HW_CONTACT_PATH,'HTTP_X_8W_SERVICE'=>'safeharbor-workflow','HTTP_X_8W_TIMESTAMP'=>$ts,'HTTP_X_8W_SIGNATURE'=>mp_hw_contact_signature($signed,$ts,$secret)];
    mp_hw_contact_auth($signed,$server,$secret,time());hw_check(true,'actual resolver signature accepted');
    foreach(['REQUEST_URI'=>'/wrong','REQUEST_METHOD'=>'GET','HTTP_X_8W_SERVICE'=>'milepost-workflow','HTTP_X_8W_TIMESTAMP'=>(string)(time()-31)] as $key=>$value)hw_refuse(fn()=>mp_hw_contact_auth($signed,array_replace($server,[$key=>$value]),$secret,time()),'signed resolver refuses '.$key);
    hw_refuse(fn()=>mp_hw_json('{"schema_version":1,"schema_\u0076ersion":1}'),'escaped duplicate request keys rejected');
    hw_refuse(fn()=>mp_hw_contact_request($r+['email'=>'guessed@example.test']),'caller cannot supply recipient');
    require_once APP_ROOT.'/lib/script_catalog.php';$cleanup=null;foreach(mp_builtin_script_catalog() as $s)if($s['key']==='maint_component_cleanup')$cleanup=$s;
    $canonicalCleanup=str_replace(["\r\n","\r"],"\n",$cleanup['body']);
    hw_check(!mp_cleanup_payload_stopped($pdo,23,$cleanup['body']),'absent Stop allows normal known cleanup');
    $historicalBody="Write-Output 'synthetic historical cleanup'\nWrite-Output 'retained catalog version'\n";
    $historicalWire=str_replace("\n","\r\n",$historicalBody);
    $pdo->prepare('INSERT INTO scripts VALUES(?,?,?,?)')->execute([91,1,'maint_component_cleanup',$historicalBody]);
    if($mysql){
        // This source job genuinely precedes the following Stop in the synthetic history.
        $q=$pdo->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?,?,?)');$q->execute([11514,23,'running',null,null,$historicalWire,null,'powershell']);
    }
    mp_cleanup_save_stop($pdo,23,10,true,0,'Owner stopped further deletion and cleanup.','synthetic-human-message');
    hw_check(mp_cleanup_stopped($pdo,23)&&mp_cleanup_payload_stopped($pdo,23,$cleanup['body']),'Stop prevents known component cleanup at delivery boundary');
    hw_check(mp_cleanup_payload_stopped($pdo,23,str_replace("\n","\r\n",$canonicalCleanup))&&mp_cleanup_payload_stopped($pdo,23,str_replace("\n","\r",$canonicalCleanup)),'normal UI CRLF and lone-CR known cleanup remain stopped');
    hw_check(mp_cleanup_payload_stopped($pdo,23,$historicalWire),'historical LF catalog body also recognizes unchanged UI CRLF wire bytes');
    $preDisk=str_replace(["\r\n","\r"],"\n",file_get_contents(__DIR__.'/fixtures/maint_clear_temp_pre_disk.ps1'));
    hw_check(hash('sha256',$preDisk)===MP_CLEANUP_PRE_DISK_TEMP_HASHES['lf'],'outgoing catalog bytes are frozen');
    $withoutProgress=str_replace("\$ProgressPreference = 'SilentlyContinue'\n",'',$preDisk);
    $oldTemp=preg_replace("~^\\\$disk = Get-CimInstance.*?^'MP-PRESTATE-V1 [^\\n]*\\n~ms",'',$withoutProgress,1,$blocks);
    hw_check($blocks===1&&hash('sha256',$oldTemp)===MP_CLEANUP_PRE_S12_TEMP_HASHES['lf'],'recognizes the actual replaced temp script');
    foreach(['lf'=>"\n",'crlf'=>"\r\n",'cr'=>"\r"] as $kind=>$ending){
        $previous=str_replace("\n",$ending,$preDisk);
        hw_check(hash('sha256',$previous)===MP_CLEANUP_PRE_DISK_TEMP_HASHES[$kind]
            && mp_cleanup_payload_stopped($pdo,23,$previous) && mp_cleanup_script_hash_stopped($pdo,23,hash('sha256',$previous)),
            'Stop covers the frozen outgoing cleanup '.$kind);
        $wire=str_replace("\n",$ending,$oldTemp);
        hw_check(mp_cleanup_payload_stopped($pdo,23,$wire)&&mp_cleanup_script_hash_stopped($pdo,23,hash('sha256',$wire)),
            'Stop covers pre-S12 jobs even after the previous imported row was replaced');
    }
    hw_check(mp_cleanup_script_hash_stopped($pdo,23,hash('sha256',str_replace("\n","\r\n",$canonicalCleanup)))&&mp_cleanup_script_hash_stopped($pdo,23,hash('sha256',$historicalWire)),'native original-command identity recognizes current and historical CRLF cleanup without parsing transport JSON');
    hw_check(!mp_cleanup_script_hash_stopped($pdo,23,hash('sha256','Get-Date')),'native Stop leaves unrelated command identities allowed');
    hw_check(mp_cleanup_catalog_stopped($pdo,23,['catalog_key'=>'maint_clear_temp']),'future ticket or automation uses same durable device Stop');
    hw_check(!mp_cleanup_payload_stopped($pdo,23,'Get-Date')&&!mp_cleanup_catalog_stopped($pdo,23,['catalog_key'=>'fix_restart_spooler']),'unrelated authorized diagnostics and repairs remain allowed');
    hw_check(!mp_cleanup_stopped($pdo,24),'Stop does not cross tenant boundary');
    hw_refuse(fn()=>mp_cleanup_save_stop($pdo,23,10,false,0,'Clear old instruction.','synthetic'),'stale Stop clear revision refused');
    $pdo->exec("UPDATE agents SET agent_uid='77777777-7777-4777-8777-777777777777' WHERE id=23");hw_check(!mp_cleanup_stopped($pdo,23),'Stop cannot follow a different enrollment identity');
    $pdo->exec("UPDATE agents SET agent_uid='33333333-3333-4333-8333-333333333333',client_id=5 WHERE id=23");hw_check(!mp_cleanup_stopped($pdo,23),'old customer Stop does not affect moved device');
    $pdo->exec('UPDATE agents SET client_id=4 WHERE id=23');hw_check(mp_cleanup_stopped($pdo,23),'original exact binding retains its Stop');
    if($mysql){
        require_once APP_ROOT.'/lib/jobs.php';
        $before=(int)$pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
        try{mp_job_insert($pdo,23,10,'powershell',str_replace("\n","\r\n",$canonicalCleanup));hw_check(false,'known cleanup admission must refuse');}
        catch(RuntimeException $e){hw_check($e->getMessage()==='Known cleanup is stopped for this computer.','real job admission refuses UI CRLF known cleanup');}
        hw_check((int)$pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$before,'stopped CRLF admission creates no job');
        $called=false;
        hw_refuse(function()use($pdo,&$called):void{mp_job_active_tenant_effect($pdo,23,11514,static function()use(&$called):void{$called=true;});},'known cleanup queued before Stop cannot reach external RT delivery');
        hw_check(!$called,'delivery callback never runs under current Stop');
        hw_check($pdo->query('SELECT payload FROM jobs WHERE id=11514')->fetchColumn()===$historicalWire,'RT Stop classification preserves exact historical CRLF payload bytes');
    }
    mp_cleanup_save_stop($pdo,23,10,false,1,'Owner explicitly allows cleanup again.','synthetic-human-clear');hw_check(!mp_cleanup_stopped($pdo,23),'current explicit Allow clears only this Stop');
    $q=$pdo->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?,?,?)');
    $q->execute([11515,23,'done',0,gmdate('Y-m-d H:i:s',time()-30),westy_workflow_checks()['disk_hardware'],json_encode(['Model'=>'Synthetic disk','Status'=>'Pred Fail']),'powershell']);
    $q=$pdo->prepare('INSERT INTO repair_executions VALUES(?,?,?,?,?,?,?,?,?)');$q->execute([2,1,23,4,'11111111-1111-4111-8111-111111111111',11515,hash('sha256',westy_workflow_checks()['disk_hardware']),gmdate('Y-m-d H:i:s',time()-30),null]);
    $pdo->exec("INSERT INTO westy_diag_probes VALUES(2,33,11515,'auto',2)");
    hw_check(mp_hw_session_conclusion($pdo,['id'=>33]),'actual diagnostic conclusion automatically records predictive hardware failure');
    hw_check((int)$pdo->query("SELECT COUNT(*) FROM westy_hardware_issues WHERE constraint_code='hardware_failure'")->fetchColumn()===1,'automatic handoff creates exactly one hardware issue without staff confirmation');
    $before=(int)$pdo->query('SELECT COUNT(*) FROM westy_hardware_findings')->fetchColumn();mp_hw_session_conclusion($pdo,['id'=>33]);
    hw_check((int)$pdo->query('SELECT COUNT(*) FROM westy_hardware_findings')->fetchColumn()===$before,'automatic diagnostic conclusion is stable on repeat');
    hw_check(mp_hw_measurement(['id'=>1,'status'=>'done','exit_code'=>0,'finished_at'=>gmdate('Y-m-d H:i:s'),'payload'=>'','output'=>'{"Status":"Error"}'],'hardware_failure')===null,'generic disk error is not predictive failure or upgrade proof');
    hw_check(mp_hw_source_kind('Write-Output "{Status: Pred Fail}"')===null,'fabricated model output is not a measured diagnostic source');
    $addMeasured=static function(int $id,int $generation,string $script,array $output)use($pdo):void{
        $at=gmdate('Y-m-d H:i:s',time()-20);
        $pdo->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?,?,?)')->execute([$id,23,'done',0,$at,$script,json_encode($output),'powershell']);
        $pdo->prepare('INSERT INTO repair_executions VALUES(?,?,?,?,?,?,?,?,?)')->execute([$generation,1,23,4,'11111111-1111-4111-8111-111111111111',$id,hash('sha256',$script),$at,null]);
        $pdo->prepare('INSERT INTO westy_diag_probes VALUES(?,?,?,?,?)')->execute([$generation,33,$id,'auto',$generation]);
    };
    $addMeasured(11516,3,$source,['DeviceID'=>'C:','Size'=>100000000000,'FreeSpace'=>2000000000]);
    $capacity=mp_hw_record($pdo,$workflow,11516,'storage_capacity','component_upgrade','predictive_failure','Unused automatic default.',0);
    $capacityPayload=json_decode($capacity['pending_payload'],true);
    hw_check((int)$capacity['decision_revision']===2&&str_contains($capacityPayload['summary'],'recorded owner/technician decision')&&!str_contains($capacityPayload['summary'],'predictive'),'fresh automatic capacity evidence preserves the actual saved decision without inventing a disk failure');
    $cpu=westy_workflow_checks()['cpu_hardware'];$addMeasured(11517,4,$cpu,['DataWidth'=>32,'AddressWidth'=>32]);
    hw_refuse(fn()=>mp_hw_record($pdo,$workflow,11517,'unsupported_hardware','replace_computer','native_x64_requirement','Unused automatic reason.',0),'32-bit CPU without a selected required capability is not an upgrade decision');
    $GLOBALS['CONFIG']['agent_update']=['enabled'=>true,'target_version'=>'1.26.6','fleet_wide'=>false];
    $pdo->exec("UPDATE agents SET target_version='1.26.6' WHERE id=23");
    hw_check(mp_hw_session_conclusion($pdo,['id'=>33]),'normal diagnostic conclusion automatically classifies a measured CPU limit against an existing selected native requirement');
    $unsupported=$pdo->query("SELECT f.* FROM westy_hardware_findings f JOIN westy_hardware_issues i ON i.issue_key=f.issue_key WHERE i.constraint_code='unsupported_hardware'")->fetch();
    $evidence=json_decode($unsupported['evidence_json'],true);$unsupportedPayload=json_decode($unsupported['pending_payload'],true);
    hw_check($evidence['measurement']['required_capability']['target_version']==='1.26.6'&&$evidence['measurement']['facts'][0]['processor_data_width']===32&&$evidence['decided_by']===null,'automatic fixed-limit evidence binds the measured hardware and selected workload without a manual decision');
    hw_check(str_contains($unsupportedPayload['summary'],'selected 64-bit Milepost release')&&str_contains($unsupportedPayload['upgrade_options'],'replacement computer'),'automatic fixed-limit summary gives practical conditional replacement guidance');
    $cpuJob=['id'=>11517,'status'=>'done','exit_code'=>0,'finished_at'=>gmdate('Y-m-d H:i:s'),'payload'=>$cpu];
    hw_check(mp_hw_measurement($cpuJob+['output'=>'{"DataWidth":64,"AddressWidth":32}'],'unsupported_hardware')===null&&mp_hw_measurement($cpuJob+['output'=>'{"AddressWidth":32}'],'unsupported_hardware')===null,'32-bit OS address width never proves a physical processor hardware limit');
    $pdo->exec('UPDATE agents SET update_held=1 WHERE id=23');
    hw_refuse(fn()=>mp_hw_record($pdo,$workflow,11517,'unsupported_hardware','replace_computer','native_x64_requirement','Unused automatic reason.',0),'an explicit update hold removes the automatic selected-workload conclusion');
    $pdo->exec('UPDATE agents SET update_held=0,target_version=NULL WHERE id=23');
    hw_refuse(fn()=>mp_hw_record($pdo,$workflow,11517,'unsupported_hardware','replace_computer','native_x64_requirement','Unused automatic reason.',0),'cleared selected requirement is rechecked even after a prior automatic issue');
    // The controller creates a capacity issue itself from completed checks and a permitted bounded repair.
    foreach(['rule_key VARCHAR(80)','compare_op VARCHAR(8)','threshold DOUBLE','status VARCHAR(20)'] as $column)$pdo->exec('ALTER TABLE alerts ADD '.$column);
    foreach(['session_id INTEGER','owner_kind VARCHAR(24)','approval_fingerprint VARCHAR(64)'] as $column)$pdo->exec('ALTER TABLE repair_executions ADD '.$column);
    $pdo->exec('CREATE TABLE automation_runs(id INTEGER PRIMARY KEY,agent_id INTEGER,alert_id INTEGER,job_id INTEGER);
        CREATE TABLE automation_run_outcomes(automation_run_id INTEGER PRIMARY KEY,outcome_state VARCHAR(24),reason_code VARCHAR(32),approval_fingerprint VARCHAR(64),trigger_rule_key VARCHAR(80));
        CREATE TABLE westy_repair_attempts(workflow_id VARCHAR(36),tenant_id INTEGER,automation_run_id INTEGER,
            prestate_state VARCHAR(20),prestate_json TEXT,prestate_sha256 VARCHAR(64));
        CREATE TABLE alert_state(agent_id INTEGER,rule_key VARCHAR(80),last_val DOUBLE,breach_level VARCHAR(20),last_eval_at DATETIME);
        CREATE TABLE repair_observations(generation INTEGER,observed_at DATETIME,healthy INTEGER);');
    $capacityWorkflow='88888888-8888-4888-8888-888888888888';$approval=str_repeat('c',64);$now=time();
    $pdo->exec("INSERT INTO alerts VALUES(3177,23,'disk_pct:C:','gt',85,'open');INSERT INTO westy_diag_sessions VALUES(34,1,23,'$capacityWorkflow');
        INSERT INTO westy_alert_workflows SELECT '$capacityWorkflow',tenant_id,agent_id,3177,34,tenant_slug,customer_id,ticket_id,ticket_url,remote_version,remote_state,NULL,updated_at FROM westy_alert_workflows WHERE id='$workflow';
        INSERT INTO westy_diag_probes VALUES(5,34,11518,'auto',1);
        INSERT INTO automation_runs VALUES(1,23,3177,11519);INSERT INTO automation_run_outcomes VALUES(1,'not_healed','alert_still_open','$approval','disk_pct:C:');
        INSERT INTO westy_repair_attempts(workflow_id,tenant_id,automation_run_id) VALUES('$capacityWorkflow',1,1);");
    $jobInsert=$pdo->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?,?,?)');
    $jobInsert->execute([11518,23,'done',0,gmdate('Y-m-d H:i:s',$now-1300),$source,'{"DeviceID":"C:","Size":100000000000,"FreeSpace":1000000000}','powershell']);
    $temp='';foreach(mp_builtin_script_catalog() as $entry)if($entry['key']==='maint_clear_temp')$temp=$entry['body'];
    $prestate = '{"free_bytes":1000000000,"size_bytes":100000000000,"candidate_files":1,"candidate_bytes":4096}';
    $pdo->prepare("UPDATE westy_repair_attempts SET prestate_state='captured',prestate_json=?,prestate_sha256=? WHERE tenant_id=? AND workflow_id=?")
        ->execute([$prestate,hash('sha256',$prestate),1,$capacityWorkflow]);
    $jobInsert->execute([11519,23,'done',0,gmdate('Y-m-d H:i:s',$now-1100),$temp,
        "MP-PRESTATE-V1 ".$prestate."\nTemporary files older than 7 days total less than 100 MB. Nothing was changed.",'powershell']);
    $q=$pdo->prepare('INSERT INTO repair_executions(generation,tenant_id,agent_id,client_id,customer_id,job_id,script_sha256,delivered_at,refused_at,session_id,owner_kind,approval_fingerprint) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
    $q->execute([5,1,23,4,'11111111-1111-4111-8111-111111111111',11518,hash('sha256',$source),gmdate('Y-m-d H:i:s',$now-1350),null,34,'westy',null]);
    $q->execute([6,1,23,4,'11111111-1111-4111-8111-111111111111',11519,hash('sha256',$temp),gmdate('Y-m-d H:i:s',$now-1150),null,34,'automation',$approval]);
    $q=$pdo->prepare("INSERT INTO alert_state VALUES(23,'disk_pct:C:',93,'critical',?)");$q->execute([gmdate('Y-m-d H:i:s',$now-5)]);
    $q=$pdo->prepare('INSERT INTO repair_observations VALUES(6,?,0)');$q->execute([gmdate('Y-m-d H:i:s',$now-75)]);
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'one pressure sample after cleanup cannot create an automatic capacity issue');
    $sampleTime = $pdo->prepare('UPDATE repair_observations SET observed_at=? WHERE generation=6 AND observed_at=?');
    $sampleTime->execute([gmdate('Y-m-d H:i:s',$now-64),gmdate('Y-m-d H:i:s',$now-75)]);
    $q->execute([gmdate('Y-m-d H:i:s',$now-5)]);
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'two fresh pressure samples only 59 seconds apart cannot raise the finding');
    $sampleTime->execute([gmdate('Y-m-d H:i:s',$now-75),gmdate('Y-m-d H:i:s',$now-64)]);
    $pdo->exec('UPDATE jobs SET exit_code=1 WHERE id=11519');
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'exit one with two fresh pressure samples cannot raise the finding');
    $pdo->exec('UPDATE jobs SET exit_code=0 WHERE id=11519');
    $setBody = $pdo->prepare('UPDATE jobs SET payload=? WHERE id=11519');
    $setHash = $pdo->prepare('UPDATE repair_executions SET script_sha256=? WHERE generation=6');
    $setBody->execute([$oldTemp]); $setHash->execute([hash('sha256',$oldTemp)]);
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'a delivered pre-S12 cleanup with its authentic digest cannot raise the finding');
    $setBody->execute([$preDisk]); $setHash->execute([hash('sha256',$preDisk)]);
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'a delivered outgoing cleanup cannot raise the current capacity finding');
    $setBody->execute([$temp]); $setHash->execute([hash('sha256',$temp)]);
    $pdo->exec("UPDATE automation_run_outcomes SET outcome_state='no_fresh_evidence'");
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'missing repair verification is not proof of persistent capacity pressure');
    $pdo->exec("UPDATE automation_run_outcomes SET outcome_state='not_healed';UPDATE repair_executions SET approval_fingerprint=NULL WHERE generation=6");
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'capacity recommendation requires the actual permitted repair approval identity');
    $pdo->exec("UPDATE repair_executions SET approval_fingerprint='$approval' WHERE generation=6;UPDATE jobs SET status='error' WHERE id=11519");
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'failed cleanup cannot establish exhausted repair or an automatic capacity recommendation');
    $pdo->exec("UPDATE jobs SET status='done' WHERE id=11519;UPDATE alerts SET rule_key='disk_pct:E:' WHERE id=3177");
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'system-drive cleanup cannot support a different-volume capacity conclusion');
    $pdo->exec("UPDATE alerts SET rule_key='disk_pct:C:' WHERE id=3177;UPDATE repair_observations SET healthy=1");
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'intervening healthy monitoring prevents a sustained pressure conclusion');
    $pdo->exec('UPDATE repair_observations SET healthy=0');
    $stamp=$pdo->query('SELECT last_eval_at FROM alert_state')->fetchColumn();$pdo->exec("UPDATE alert_state SET last_eval_at='2020-01-01 00:00:00'");
    hw_check(!mp_hw_session_conclusion($pdo,['id'=>34]),'stale capacity monitoring cannot establish a current hardware recommendation');
    $pdo->prepare('UPDATE alert_state SET last_eval_at=?')->execute([$stamp]);
    hw_check(mp_hw_session_conclusion($pdo,['id'=>34]),'normal diagnostic conclusion creates an automatic capacity issue from checks and permitted repair results');
    $auto=$pdo->query("SELECT * FROM westy_hardware_findings WHERE workflow_id='$capacityWorkflow'")->fetch();$proof=json_decode($auto['evidence_json'],true);$notice=json_decode($auto['pending_payload'],true);
    $belowFloorSummary = stripos($notice['summary'], 'less than 100 MB') !== false;
    hw_check($proof['decided_by']===null&&$proof['decision_basis']==='post_repair_capacity'&&$proof['measurement']['capacity_followup']['execution_generation']===6,'automatic capacity finding binds immutable repair, approval, threshold and monitoring evidence without a manual classification');
    hw_check(str_contains($notice['summary'],'other software/storage options')&&!str_contains($notice['summary'],'predictive')&&str_contains($notice['upgrade_options'],'verify the drive interface'),'capacity guidance states bounded evidence and conditional practical upgrade choices');
    $count=(int)$pdo->query('SELECT COUNT(*) FROM westy_hardware_findings')->fetchColumn();mp_hw_session_conclusion($pdo,['id'=>34]);
    hw_check((int)$pdo->query('SELECT COUNT(*) FROM westy_hardware_findings')->fetchColumn()===$count,'repeated automatic capacity conclusion preserves stable finding and notice identity');
    if($mysql){
        // Exercise the actual new HTTP endpoint, including its read-only SQL and signed headers.
        $config=$GLOBALS['CONFIG'];$config['force_https']=false;
        $config['db']=['host'=>getenv('MILEPOST_TEST_DB_HOST'),'port'=>(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306),'name'=>$schema,'user'=>getenv('MILEPOST_TEST_DB_USER'),'pass'=>getenv('MILEPOST_TEST_DB_PASS'),'charset'=>'utf8mb4'];
        file_put_contents($tmp.'/config/config.php','<?php return '.var_export($config,true).';');
        mkdir($tmp.'/public/api/svc',0700,true);copy(__DIR__.'/../public/api/svc/westy_hardware_contact.php',$tmp.'/public/api/svc/westy_hardware_contact.php');
        $listener=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);if(!$listener)throw new RuntimeException('Fixture listener unavailable');
        $address=stream_socket_get_name($listener,false);fclose($listener);
        $server=proc_open([PHP_BINARY,'-S',$address,'-t',$tmp.'/public'],[0=>['pipe','r'],1=>['file',$tmp.'/http.log','a'],2=>['file',$tmp.'/http.log','a']],$pipes);
        if(!is_resource($server))throw new RuntimeException('Fixture HTTP server unavailable');fclose($pipes[0]);
        try{
            $ready=false;for($attempt=0;$attempt<50;$attempt++){$socket=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);if($socket){fclose($socket);$ready=true;break;}usleep(20000);}
            hw_check($ready,'actual resolver HTTP fixture starts on an unused loopback port');
            mp_hw_save_contact($pdo,23,10,'current@example.test',3);
            $request=array_replace($r,['finding_key'=>$change['finding_key'],'decision_revision'=>2,'request_key'=>bin2hex(random_bytes(16))]);
            $call=static function(array $request,bool $bad=false,string $query='')use($address):array{
                $body=json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);$ts=(string)time();$secret=westy_workflow_config()['hmac_secret'];
                $headers=['Content-Type: application/json','X-8W-Service: safeharbor-workflow','X-8W-Timestamp: '.$ts,'X-8W-Signature: '.($bad?str_repeat('0',64):mp_hw_contact_signature($body,$ts,$secret))];
                $raw=file_get_contents('http://'.$address.MP_HW_CONTACT_PATH.$query,false,stream_context_create(['http'=>['method'=>'POST','header'=>implode("\r\n",$headers),'content'=>$body,'ignore_errors'=>true,'timeout'=>10]]));
                $lines=$http_response_header??[];preg_match('/^HTTP\/\S+ ([0-9]{3})/',$lines[0]??'',$status);$responseHeaders=[];
                foreach($lines as $line)if(str_contains($line,':')){[$key,$value]=explode(':',$line,2);$responseHeaders[strtolower($key)]=trim($value);}
                return [(int)($status[1]??0),$raw,$responseHeaders];
            };
            [$status,$raw,$headers]=$call($request);$response=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
            hw_check($status===200&&$response['contact_state']==='present'&&$response['email']==='current@example.test','actual signed HTTP resolver returns only the current explicit relation');
            hw_check(hash_equals(mp_hw_contact_signature($raw,$headers['x-8w-timestamp'],westy_workflow_config()['hmac_secret'],true),$headers['x-8w-signature']),'actual HTTP response signature covers exact returned bytes');
            hw_check(str_contains($headers['cache-control'],'no-store'),'actual contact response cannot be cached');
            hw_check($call($request,true)[0]===401&&$call($request,false,'?forged=1')[0]===401,'actual endpoint refuses forged signatures and unsigned query paths');
            [$status,$raw]=$call(array_replace($request,['device_id'=>24]));$response=json_decode($raw,true);
            hw_check($status===200&&$response['contact_state']==='stale'&&$response['email']===null,'actual endpoint discloses no contact for forged device lineage');
            mp_hw_save_contact($pdo,23,10,'',4);[$status,$raw]=$call($request);$response=json_decode($raw,true);
            hw_check($status===200&&$response['contact_state']==='absent'&&$response['email']===null,'actual delayed HTTP read observes explicit contact removal');
        }finally{
            proc_terminate($server);proc_close($server);unlink($tmp.'/public/api/svc/westy_hardware_contact.php');
            foreach(['public/api/svc','public/api','public'] as $dir)rmdir($tmp.'/'.$dir);if(is_file($tmp.'/http.log'))unlink($tmp.'/http.log');
        }
    }
    // Synthetic matching shape of an existing completed metadata job: stdout JSON interleaved with benign PS progress.
    $metadata=[
        'schema'=>'westy-system-temp-metadata/v2','is_system'=>true,'is_64_bit'=>true,
        'sampled_utc'=>gmdate('Y-m-d\TH:i:s\Z',time()-30),'cutoff_utc'=>gmdate('Y-m-d\TH:i:s\Z',time()-86430),
        'total_bytes'=>2000000000,'free_bytes'=>100000000,'used_percent'=>95.0,'nominal_bytes_needed_for_85_percent'=>200000000,
        'root_verified_non_reparse'=>true,'entries_seen'=>6,'eligible_files'=>2,'eligible_logical_bytes'=>1000000,
        'skipped_directories'=>1,'skipped_reparse'=>0,'skipped_recent_files'=>3,'metadata_errors'=>0,'scan_complete'=>true,'incomplete_reason'=>'none',
        'max_entries'=>50000,'time_budget_ms'=>15000,'time_budget_cooperative'=>true,'elapsed_ms'=>123,
        'deletion_attempted'=>false,'file_contents_opened'=>false,'deletion_or_locked_file_status'=>'not_tested',
        'capacity_limit'=>'Synthetic logical lengths only; actual reclaimable bytes remain unknown.',
    ];
    $metadataJson=json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    $progress='<Objs Version="1.1.0.1" xmlns="http://schemas.microsoft.com/powershell/2004/04"><Obj S="progress" RefId="0"><MS><PR N="Record"><AV>Synthetic module setup</AV><AI>0</AI><S>Completed</S></PR></MS></Obj></Objs>';
    $captured="#< CLIXML\r\n".$metadataJson."\r\n".$progress."\r\n";
    $metaWorkflow='99999999-9999-4999-8999-999999999999';$collector="Write-Output 'synthetic bounded metadata collector'";
    $pdo->exec("INSERT INTO alerts VALUES(3178,23,'disk_pct:C:','gt',85,'open');INSERT INTO westy_diag_sessions VALUES(35,1,23,'$metaWorkflow');
        INSERT INTO westy_alert_workflows SELECT '$metaWorkflow',tenant_id,agent_id,3178,35,tenant_slug,customer_id,ticket_id,ticket_url,remote_version,remote_state,NULL,updated_at FROM westy_alert_workflows WHERE id='$workflow'");
    $pdo->prepare('INSERT INTO jobs VALUES(?,?,?,?,?,?,?,?)')->execute([4200,23,'done',0,gmdate('Y-m-d H:i:s',time()-20),$collector,$captured,'powershell']);
    $pdo->prepare('INSERT INTO repair_executions(generation,tenant_id,agent_id,client_id,customer_id,job_id,script_sha256,delivered_at,refused_at,session_id,owner_kind,approval_fingerprint) VALUES(77,1,23,4,?,?,?,?,NULL,NULL,\'operator\',NULL)')
        ->execute(['11111111-1111-4111-8111-111111111111',4200,hash('sha256',$collector),gmdate('Y-m-d H:i:s',time()-60)]);
    $recordMetadata=static fn()=>mp_hw_record($pdo,$metaWorkflow,4200,'storage_capacity','component_upgrade','owner_preserve_data','Synthetic owner retains required data and selects a storage assessment.',10);
    $pdo->exec('UPDATE repair_executions SET client_id=5 WHERE generation=77');
    hw_refuse($recordMetadata,'framed metadata retains exact historical customer/client receipt validation');
    $pdo->exec('UPDATE repair_executions SET client_id=4 WHERE generation=77');
    $pdo->prepare('UPDATE jobs SET payload=? WHERE id=4200')->execute([$collector.' changed']);
    hw_refuse($recordMetadata,'framed metadata never bypasses the immutable delivered script digest');
    $pdo->prepare('UPDATE jobs SET payload=? WHERE id=4200')->execute([$collector]);
    $metadataFinding=$recordMetadata();$metadataEvidence=json_decode($metadataFinding['evidence_json'],true)['measurement'];
    hw_check($metadataFinding['delivery_state']==='prepared'&&$metadataEvidence['facts']['total_bytes']===2000000000&&$metadataEvidence['facts']['free_bytes']===100000000,'existing completed metadata capture with PowerShell progress can supply bounded numeric capacity facts');
    hw_check($metadataEvidence['execution_generation']===77&&$metadataEvidence['source_job_id']===4200
        &&$metadataEvidence['source_script_sha256']===hash('sha256',$collector)&&$metadataEvidence['source_output_sha256']===hash('sha256',$captured),'metadata extraction preserves the original source job, receipt, script and complete captured-output digests');
    $pdo->exec("INSERT INTO westy_diag_probes VALUES(78,35,4200,'auto',1)");
    hw_check(mp_hw_source_kind($collector)===null,'metadata framing recognition does not expand the automatic diagnostic source-kind catalog');
    hw_refuse(fn()=>mp_hw_record($pdo,$metaWorkflow,4200,'storage_capacity','component_upgrade','owner_preserve_data','Unused automatic prose.',0),'framed metadata does not grant an arbitrary collector automatic diagnostic source authority');
    $metadataJob=['id'=>4200,'status'=>'done','exit_code'=>0,'finished_at'=>gmdate('Y-m-d H:i:s',time()-20),'payload'=>$collector];
    foreach(['clean JSON'=>$metadataJson,'progress before JSON'=>"#< CLIXML\r\n".$progress."\r\n".$metadataJson,
        'progress after JSON'=>$metadataJson."\r\n#< CLIXML\r\n".$progress] as $shape=>$output){
        $measured=mp_hw_measurement($metadataJob+['output'=>$output],'storage_capacity');
        hw_check($measured!==null&&$measured['facts']===$metadataEvidence['facts']&&$measured['source_output_sha256']===hash('sha256',$output),$shape.' retains the same capacity facts and its own complete-output digest');
    }
    $frame=static fn(array $value)=>"#< CLIXML\r\n".json_encode($value,JSON_THROW_ON_ERROR)."\r\n".$progress;
    foreach([
        'arbitrary banner'=>"Synthetic status banner\r\n".$metadataJson,
        'second JSON document'=>$captured.$metadataJson,
        'duplicate escaped field'=>"#< CLIXML\r\n".substr($metadataJson,0,-1).',"free_\\u0062ytes":1}'."\r\n".$progress,
        'error stream'=>"#< CLIXML\r\n".$metadataJson."\r\n".str_replace('S="progress"','S="Error"',$progress),
        'progress mixed with error'=>"#< CLIXML\r\n".$metadataJson."\r\n".str_replace('</Objs>','<S S="Error">Synthetic nonterminating error</S></Objs>',$progress),
        'truncated progress'=>"#< CLIXML\r\n".$metadataJson."\r\n".substr($progress,0,-7),
        'wrong progress namespace'=>"#< CLIXML\r\n".$metadataJson."\r\n".str_replace('http://schemas.microsoft.com/powershell/2004/04','urn:synthetic-unrelated',$progress),
        'XML declaration or entity frame'=>"#< CLIXML\r\n".$metadataJson."\r\n".'<!DOCTYPE Objs [<!ENTITY synthetic SYSTEM "file:///not-read">]>'.$progress,
        'wrong metadata schema'=>$frame(array_replace($metadata,['schema'=>'synthetic-unrelated/v2'])),
        'numeric string'=>$frame(array_replace($metadata,['total_bytes'=>'2000000000'])),
        'impossible free capacity'=>$frame(array_replace($metadata,['free_bytes'=>2000000001])),
        'incomplete scan'=>$frame(array_replace($metadata,['scan_complete'=>false])),
        'deletion attempted'=>$frame(array_replace($metadata,['deletion_attempted'=>true])),
    ] as $fault=>$output)hw_check(mp_hw_measurement($metadataJob+['output'=>$output],'storage_capacity')===null,'framed metadata refuses '.$fault);
    hw_check(mp_hw_measurement(array_replace($metadataJob,['exit_code'=>1,'output'=>$captured]),'storage_capacity')===null,'framed metadata cannot change an unsuccessful job into capacity evidence');
    if($path=getenv('MP_HW_EXPORT'))file_put_contents($path,json_encode(['payload'=>$payload,'raw'=>$f['pending_payload'],'headers'=>westy_workflow_headers($f['pending_payload']),'request'=>$r,'resolved'=>$resolved,'receipt'=>json_decode($f['receipt_json'],true)],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT));
});
if (!$belowFloorSummary) { fwrite(STDERR, "FAIL below-floor exit zero explains in the capacity finding how little cleanup found\n"); exit(1); }
echo 'PASS '.$passes.' hardware producer/resolver/Stop assertions'.($mysql?' (MySQL migration)':' (SQLite)')."\n";
