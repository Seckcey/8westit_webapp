<?php
/** Real create/control controllers and InnoDB races, only inside the existing isolated CI schema. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('CI')!=='true'||!in_array((string)getenv('MILEPOST_TEST_DB_HOST'),['127.0.0.1','localhost'],true)
    ||getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'||!isset($root,$schema,$p)
    ||!preg_match('/^milepost_run_settlement_test_[a-f0-9]{12}$/D',$schema))exit(2);
require_once $root.'/lib/script_run_view.php';
function sru_reset():void {
    global $p;
    $p->exec('UPDATE script_runs SET retry_of_run_id=NULL');
    src_reset();$p->exec("UPDATE scripts SET risk_level='low' WHERE id=3");sra_approve();
    $p->exec("UPDATE agents SET last_seen_at=UTC_TIMESTAMP(),hostname=CONCAT('Synthetic computer ',id),heartbeat_secs=60");
}
function sru_prepare(array $ids=[1,2],array $options=[],?int $source=null,?int $revision=null):array {
    global $p;return script_run_prepare($p,7,3,10,$ids,script_run_options($options),[],$source,$revision);
}
function sru_create(array $review):int { global $p;return script_run_create($p,7,$review['key'],$review['hash'],$review); }
function sru_refused(callable $call,string $label):void {
    global $p;
    try{$call();}catch(ScriptRunRefused|InvalidArgumentException|ScriptRunUnavailable $e){srm_check(!$p->inTransaction(),$label.' rolls back');return;}
    throw new RuntimeException('Expected refusal: '.$label);
}

sru_reset();$review=sru_prepare([2,1,2]);$id=sru_create($review);
srm_check(count(srm_targets($id))===2 && srm_events($id,'created')===1,'create deduplicates exact IDs and audits once');
sra_empty($id,'creation has no child or reservation');
$frozen=srm_row('script_runs',$id);$targets=srm_targets($id);
srm_check(script_run_create($p,7,$review['key'],$review['hash'],null)===$id,'accepted key resolves without review');
sra_switch(false);
srm_check(script_run_create($p,7,$review['key'],$review['hash'],null)===$id,'accepted key resolves with admission off');
sra_switch(true);
sru_refused(static fn()=>script_run_create($p,7,$review['key'],str_repeat('b',64),null),'key/hash collision');
sru_refused(static fn()=>script_run_create($p,8,$review['key'],$review['hash'],null),'other actor cannot recover key');
srm_check($frozen===srm_row('script_runs',$id)&&$targets===srm_targets($id),'duplicate and conflict leave frozen evidence unchanged');

foreach(['expired','script_edit','risk_edit','name_edit','approval_refresh','approval','ai','credential','client','archive','capability','inactive','role','off','foreign']as$change){
    sru_reset();$review=sru_prepare();
    switch($change){
        case'expired':$review['valid_until']=time()-1;break;
        case'script_edit':$p->exec("UPDATE scripts SET body='Write-Output changed',version=version+1 WHERE id=3");sra_approve();break;
        case'risk_edit':$p->exec("UPDATE scripts SET risk_level='high' WHERE id=3");sra_approve();break;
        case'name_edit':$p->exec("UPDATE scripts SET name='Changed name after review' WHERE id=3");break;
        case'approval_refresh':sra_approve();break;
        case'approval':sra_approve(1,3,'rejected');break;
        case'ai':$p->exec("UPDATE scripts SET generated_by_ai=1,review_required=1,ai_review_status='pending' WHERE id=3");break;
        case'credential':$p->exec("UPDATE agents SET auth_token_hash=SHA2('replacement',256) WHERE id=1");break;
        case'client':$p->exec('UPDATE agents SET client_id=11 WHERE id=1');break;
        case'archive':$p->exec('UPDATE agents SET is_archived=1 WHERE id=1');break;
        case'capability':$p->exec("UPDATE agents SET os_name='Linux',capabilities_json='[]' WHERE id=1");break;
        case'inactive':$p->exec('UPDATE users SET is_active=0 WHERE id=7');break;
        case'role':$p->exec("UPDATE users SET role='tech' WHERE id=7");break;
        case'off':sra_switch(false);break;
        case'foreign':$p->exec('UPDATE agents SET tenant_id=2,client_id=20 WHERE id=1');break;
    }
    sru_refused(static fn()=>sru_create($review),'create rechecks '.$change);
    srm_check((int)$p->query('SELECT COUNT(*) FROM script_runs')->fetchColumn()===0,'refusal inserts no parent: '.$change);
    if($change==='foreign')$p->exec('UPDATE agents SET tenant_id=1,client_id=10 WHERE id=1');
}
sru_reset();
sru_refused(static fn()=>script_run_prepare($p,8,3,10,[1],[]),'technician preparation refused');
sru_refused(static fn()=>script_run_prepare($p,7,4,10,[1],[]),'foreign script refused');
sru_refused(static fn()=>sru_prepare([1,13]),'foreign computer refuses whole selection');
sru_refused(static fn()=>sru_prepare(range(1,501)),'501 refused without truncation');
$p->exec("UPDATE agents SET os_name='macOS',capabilities_json='[]' WHERE id=2");
$p->exec("UPDATE agents SET last_seen_at='2000-01-01' WHERE id=3");
$review=sru_prepare([1,2,3],['offline_policy'=>'skip']);$id=sru_create($review);$ts=srm_targets($id);
srm_check($ts[0]['state']==='pending'&&$ts[1]['reason_code']==='platform_not_allowed'&&$ts[2]['reason_code']==='offline','all selected exclusions persist with reasons');
sru_reset();$review=sru_prepare([1],['offline_policy'=>'skip']);$p->exec("UPDATE agents SET last_seen_at='2000-01-01' WHERE id=1");
sru_refused(static fn()=>sru_create($review),'accepted connectivity can leave zero runnable');
sru_reset();$review=sru_prepare([1]);$p->exec("UPDATE agents SET last_seen_at='2000-01-01' WHERE id=1");
$id=sru_create($review);srm_check(srm_targets($id)[0]['state']==='pending','wait policy retains newly offline target');

// Required audit failure after all inserts leaves neither parent nor target rows.
sru_reset();$review=sru_prepare();
$p->exec("CREATE TRIGGER synthetic_ui_audit_fail BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
 IF NEW.action='script_run_created' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic create audit failure'; END IF; END");
try{sru_create($review);throw new RuntimeException('audit accepted');}catch(PDOException $e){srm_check(!$p->inTransaction(),'create audit rolls back');}
$p->exec('DROP TRIGGER synthetic_ui_audit_fail');
srm_check((int)$p->query('SELECT COUNT(*) FROM script_runs')->fetchColumn()===0
    &&(int)$p->query('SELECT COUNT(*) FROM script_run_targets')->fetchColumn()===0,'create audit failure is atomic');

// N6: exact text/approval review, source closure, a surviving delivered child and late receipt.
sru_reset();$old=sru_create(sru_prepare([1,2,3]));$job=sra_claim(1);$delivered=srm_row('jobs',(int)$job['id']);
$p->exec("UPDATE scripts SET body='Write-Output latest',version=version+1 WHERE id=3");sra_approve();
$latest=sru_prepare([2,3],[], $old,src_revision($old));
srm_check($latest['previous_script']['script_body']==='Write-Output fixture'&&$latest['script']['script_body']==='Write-Output latest','latest review retains exact old and new text');
$next=sru_create($latest);$source=srm_targets($old);
srm_check(srm_row('script_runs',$old)['close_reason']==='superseded'&&$source[0]['state']==='sent'
    &&$source[1]['reason_code']==='superseded'&&$source[2]['reason_code']==='superseded'
    &&array_map('intval',array_column(srm_targets($next),'agent_id'))===[2,3]&&srm_row('jobs',(int)$job['id'])===$delivered,'continuation closes only never-delivered remainder atomically');
srm_check((int)srm_row('script_runs',$next)['retry_of_run_id']===$old && srm_events($old,'superseded')===1,'successor linked and source audited');
script_run_receive($p,srm_row('agents',1),(int)$job['id'],'done',0,'old version late result');
srm_check(srm_targets($old)[0]['state']==='succeeded'&&srm_row('script_runs',$old)['close_reason']==='superseded','late result preserves closed source');
srm_check(script_run_create($p,7,$latest['key'],$latest['hash'],null)===$next,'duplicate continuation creates no second successor');
foreach(['second_edit','source_revision','source_audit']as$change){
    sru_reset();$old=sru_create(sru_prepare());$p->exec('UPDATE scripts SET version=version+1 WHERE id=3');sra_approve();
    $latest=sru_prepare([1,2],[],$old,src_revision($old));$before=srm_targets($old);
    if($change==='second_edit'){$p->exec('UPDATE scripts SET version=version+1 WHERE id=3');sra_approve();}
    if($change==='source_revision')script_run_pause($p,$old,7,src_revision($old));
    if($change==='source_audit')$p->exec("CREATE TRIGGER synthetic_ui_source_fail BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
      IF NEW.action='script_run_superseded' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic source audit failure'; END IF; END");
    $refused=false;try{sru_create($latest);}catch(ScriptRunRefused|PDOException){$refused=true;}
    if($change==='source_audit')$p->exec('DROP TRIGGER synthetic_ui_source_fail');
    srm_check($refused&&(int)$p->query('SELECT COUNT(*) FROM script_runs')->fetchColumn()===1&&srm_targets($old)===$before,'latest '.$change.' preserves source and inserts no successor');
}

// The real API controller, real login/CSRF and real services; only the HTTP envelope is simulated.
copy(__DIR__.'/../public/api/script_runs.php',$root.'/public/api/script_runs.php');
foreach(['script_run_export.php','script_run_output.php','agent.php']as$route)copy(__DIR__.'/../public/'.$route,$root.'/public/'.$route);
mkdir($root.'/ui-sessions',0700);
file_put_contents($root.'/ui-controller.php', <<<'PHP'
<?php
$env=json_decode(base64_decode($argv[1]),true,512,JSON_THROW_ON_ERROR);
$route=$env['route']??'api/script_runs.php';
if(!in_array($route,['api/script_runs.php','script_run_export.php','script_run_output.php'],true))exit(2);
$_SERVER=['REQUEST_METHOD'=>$env['method']??'POST','HTTPS'=>'on','HTTP_HOST'=>'test.local','REQUEST_URI'=>'/'.$route,'SCRIPT_NAME'=>'/'.$route,
 'REMOTE_ADDR'=>'127.0.0.1','HTTP_ACCEPT'=>'application/json'];
$_POST=$env['post']??[];$_GET=$env['get']??[];
session_save_path(__DIR__.'/ui-sessions');session_name('EIGHTWEST_RMM');session_id('ui'.bin2hex(random_bytes(10)));session_start();
$_SESSION=['uid'=>$env['uid']??7,'auth_origin'=>'local','csrf'=>'synthetic-csrf','script_run_reviews'=>$env['reviews']??[]];
ob_start();register_shutdown_function(static function(){
 $body=ob_get_clean();$status=http_response_code()?:200;session_destroy();
 echo json_encode(['status'=>$status,'body'=>json_decode($body,true),'text'=>json_decode($body,true)===null?$body:'']);
});
require __DIR__.'/public/'.$route;
PHP);
function sru_http(array $post,array $extra=[]):array {
    global $root;$worker=srm_start_worker([PHP_BINARY,$root.'/ui-controller.php',base64_encode(json_encode($extra+['post'=>$post]))]);
    srm_finish_worker($worker);$response=json_decode($worker['out'],true);
    srm_worker_check(is_array($response),'UI controller returns envelope',$worker);return $response;
}
// The Fix library's normal reviewed run form and results endpoint, with the exact event-log body.
sru_reset();
$manualBody=mp_catalog_eventlog_body();
$p->prepare('UPDATE scripts SET name=?,body=? WHERE tenant_id=? AND id=?')->execute(['Diagnostics — Check System service errors',$manualBody,1,3]);
sra_approve();
$review=sru_prepare([1]);
$response=sru_http(['action'=>'create','csrf'=>'synthetic-csrf','request_key'=>$review['key'],'request_hash'=>$review['hash']],
    ['reviews'=>[$review['key']=>$review]]);
$manualId=(int)tenant_query($p,'SELECT id FROM script_runs WHERE tenant_id=? AND request_key=?',[1,$review['key']])->fetchColumn();
srm_check($response['status']===200 && $response['body']===['ok'=>true,'url'=>'script_run.php?id='.$manualId],'library form opens the results page');
$manualJob=sra_claim(1);
srm_check($manualJob && $manualJob['payload']===$manualBody,'approved manual library job delivers exact read-only check');
$response=sru_http([],['method'=>'GET','get'=>['id'=>$manualId]]);
srm_check($response['status']===200 && $response['body']['rows'][0]['label']==='Sent, waiting for result','results page shows acknowledged delivery');
script_run_receive($p,srm_row('agents',1),(int)$manualJob['id'],'done',0,'');
// PHP CLI discards Location headers. Exercise this form on the loopback HTTP SAPI with a real session.
function sru_device_post(string $origin,int $userId,int $agentId):array {
    global $root;
    $cookie=bin2hex(random_bytes(16)); $csrf=bin2hex(random_bytes(16));
    $sessionFile=$root.'/ui-sessions/sess_'.$cookie;
    file_put_contents($sessionFile,serialize(['uid'=>$userId,'auth_origin'=>'local','csrf'=>$csrf]));
    $context=stream_context_create(['http'=>['method'=>'POST','follow_location'=>0,'ignore_errors'=>true,'timeout'=>10,
        'header'=>['Content-Type: application/x-www-form-urlencoded','Cookie: EIGHTWEST_RMM='.$cookie],
        'content'=>http_build_query(['action'=>'run_script','script_id'=>'3','tab'=>'scripts','csrf'=>$csrf])]]);
    $body=file_get_contents($origin.'/agent.php?id='.$agentId,false,$context);
    srm_check($body!==false && isset($http_response_header[0]),'device form returned an HTTP response');
    $session=unserialize(file_get_contents($sessionFile),['allowed_classes'=>false]);
    return [$http_response_header,$session['mp_flash']??null];
}
$deviceServer=proc_open([PHP_BINARY,'-d','session.save_handler=files','-d','session.serialize_handler=php_serialize',
    '-d','session.save_path='.$root.'/ui-sessions','-S','127.0.0.1:0','-t',$root.'/public'],
    [0=>['pipe','r'],1=>['file',$root.'/device-http.stdout','a'],2=>['pipe','w']],$devicePipes);
srm_check(is_resource($deviceServer),'device HTTP fixture started');
fclose($devicePipes[0]);
try {
    srm_check(preg_match('~\((http://127\.0\.0\.1:[0-9]+)\) started~',(string)fgets($devicePipes[2]),$listen)===1,
        'device HTTP fixture is listening on its assigned port');
    $origin=$listen[1];
    [$foreignHeaders]=sru_device_post($origin,7,13);
    srm_check(preg_match('~^HTTP/\S+ 404\b~',$foreignHeaders[0])===1,'device form hides a computer in another tenant');
    [$techHeaders,$flash]=sru_device_post($origin,8,1);
    srm_check(preg_match('~^HTTP/\S+ 302\b~',$techHeaders[0])===1 && $flash===['err','Only admins can run scripts.'],
        'device form refuses a technician without admin permission');
    foreach ([$manualBody,'Write-Output fixture'] as $index=>$expectedBody) {
        if ($index===1) sru_reset();
        [$headers,$flash]=sru_device_post($origin,7,1);
        srm_check(preg_match('~^HTTP/\S+ 302\b~',$headers[0])===1 && in_array('Location: agent.php?id=1&tab=scripts',$headers,true)
            && $flash===['ok','Script queued — it runs on the next agent check-in.'],
            'the device Run saved script form redirects back with its normal confirmation');
        $operatorJobs=tenant_query($p,"SELECT j.payload,j.delivered_via,j.script_run_id,r.owner_kind,r.session_id,j.created_by
            FROM repair_executions r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
            WHERE r.tenant_id=? AND r.agent_id=? AND j.status='queued'",[1,1])->fetchAll(PDO::FETCH_ASSOC);
        srm_check(count($operatorJobs)===1 && (int)$operatorJobs[0]['created_by']===7
            && $operatorJobs[0]['payload']===$expectedBody && $operatorJobs[0]['delivered_via']==='poll' && $operatorJobs[0]['script_run_id']===null
            && $operatorJobs[0]['owner_kind']==='operator' && $operatorJobs[0]['session_id']===null,
            'device form queues exactly one ordinary operator job with the saved bytes');
    }
} finally {
    proc_terminate($deviceServer); fclose($devicePipes[2]); proc_close($deviceServer);
}
sru_reset();$review=sru_prepare();$post=['action'=>'create','csrf'=>'synthetic-csrf','request_key'=>$review['key'],'request_hash'=>$review['hash']];
foreach([['uid'=>8,'status'=>403],['bad_csrf'=>true,'status'=>403],['forged'=>true,'status'=>409]]as$case){
    $request=$post;if(isset($case['bad_csrf']))$request['csrf']='wrong';if(isset($case['forged']))$request['body']='Write-Output arbitrary';
    $response=sru_http($request,['uid'=>$case['uid']??7,'reviews'=>[$review['key']=>$review]]);
    srm_check($response['status']===$case['status']&&(int)$p->query('SELECT COUNT(*) FROM script_runs')->fetchColumn()===0,'controller permission/CSRF/forged input refuses before writes');
}
$response=sru_http($post,['reviews'=>[$review['key']=>$review]]);
srm_check($response['status']===200&&($response['body']['ok']??false),'actual create controller succeeds');
$id=(int)$p->query('SELECT id FROM script_runs')->fetchColumn();
$response=sru_http($post);srm_check(($response['body']['url']??'')==='script_run.php?id='.$id,'controller duplicate resolves after session review is gone');
$control=static fn(string $action,int $run,array $extra=[])=>sru_http($extra+['action'=>$action,'id'=>(string)$run,'revision'=>(string)src_revision($run),'csrf'=>'synthetic-csrf']);
srm_check(($control('pause',$id)['body']['ok']??false),'actual pause controller');
srm_check(($control('resume',$id)['body']['ok']??false)&&(int)srm_row('script_runs',$id)['resume_sample_floor']===5,'actual resume controller restarts floor');
$foreign=srm_tenant(2,static fn()=>sra_seed(2,src_other()));
$response=sru_http(['action'=>'cancel','id'=>(string)$foreign,'revision'=>'1','csrf'=>'synthetic-csrf']);
srm_check($response['status']===404&&srm_row('script_runs',$foreign)['closed_at']===null,'foreign control ID is 404 and unchanged');
$response=sru_http([],['method'=>'GET','get'=>['id'=>(string)$foreign]]);srm_check($response['status']===404,'foreign result is 404');
sra_switch(false);srm_check(($control('cancel',$id)['body']['ok']??false)&&srm_targets($id)[0]['reason_code']==='cancelled','actual cancel works while admission off');
sru_reset();$id=sru_create(sru_prepare([1,2],['pilot_agent_id'=>1]));$job=sra_claim(1);script_run_receive($p,srm_row('agents',1),(int)$job['id'],'error',1,'pilot failed');
srm_check($control('release',$id)['status']===409,'pilot failure requires acknowledgment');
srm_check(($control('release',$id,['acknowledge'=>'1'])['body']['ok']??false)&&(int)srm_row('script_runs',$id)['resume_sample_floor']===5,'actual release controller records epoch/floor');

sru_reset();$old=sru_create(sru_prepare());$job=sra_claim(1);
$p->exec('UPDATE scripts SET version=version+1 WHERE id=3');sra_approve();
$latest=sru_prepare([2],[],$old,src_revision($old));
$post=['action'=>'create','csrf'=>'synthetic-csrf','request_key'=>$latest['key'],'request_hash'=>$latest['hash']];
$response=sru_http($post,['reviews'=>[$latest['key']=>$latest]]);
$next=(int)$p->query('SELECT MAX(id) FROM script_runs')->fetchColumn();
srm_check($response['status']===200&&(int)srm_row('script_runs',$next)['retry_of_run_id']===$old
    &&srm_targets($old)[0]['state']==='sent'&&srm_targets($old)[1]['reason_code']==='superseded','actual controller accepts atomic latest-version continuation');
srm_check(sru_http($post)['body']===$response['body'],'controller continuation repeat opens same successor');

// Actual downloads retain the original parent tenant after a computer moves.
sru_reset();$id=sru_create(sru_prepare());$job=sra_claim(1);
script_run_receive($p,srm_row('agents',1),(int)$job['id'],'error',9,'<script>synthetic output only</script>');
$p->prepare('UPDATE script_run_targets SET computer_name=? WHERE run_id=? AND agent_id=1')->execute(['=2+2',$id]);
$p->exec('UPDATE agents SET tenant_id=2,client_id=20 WHERE id=1');
$response=sru_http([],['route'=>'script_run_output.php','method'=>'GET','get'=>['id'=>(string)$id,'computer'=>'1','download'=>'1']]);
srm_check($response['status']===200&&$response['text']==='<script>synthetic output only</script>','original tenant retains exact output after move');
$csv=sru_http([],['route'=>'script_run_export.php','method'=>'GET','get'=>['id'=>(string)$id,'filter'=>'failed']]);
$lines=explode("\n",trim(substr($csv['text'],3)));$fields=str_getcsv($lines[1],',','"','');
srm_check($csv['status']===200&&count($lines)===2&&$fields[4]==="'=2+2"&&$fields[7]==='9'&&srm_events($id,'exported')===1,'filtered CSV neutralizes formulas and audits exact scope');
$p->exec("CREATE TRIGGER synthetic_ui_export_fail BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
 IF NEW.action='script_run_exported' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic export audit failure'; END IF; END");
$response=sru_http([],['route'=>'script_run_export.php','method'=>'GET','get'=>['id'=>(string)$id]]);
$p->exec('DROP TRIGGER synthetic_ui_export_fail');
srm_check($response['status']===503&&!str_contains($response['text'],'=2+2')&&srm_events($id,'exported')===1,'failed export audit releases no CSV');
$foreign=srm_tenant(2,static fn()=>sra_seed(1,src_other()));
foreach(['script_run_export.php','script_run_output.php']as$route){
    $response=sru_http([],['route'=>$route,'method'=>'GET','get'=>['id'=>(string)$foreign,'computer'=>'1','download'=>'1']]);
    srm_check($response['status']===404&&!str_contains($response['text'],'synthetic output'),'foreign download is 404');
    $response=sru_http([],['uid'=>8,'route'=>$route,'method'=>'GET','get'=>['id'=>(string)$id,'computer'=>'1','download'=>'1']]);
    srm_check($response['status']===403,'technician download refused');
}
$p->exec('UPDATE agents SET tenant_id=1,client_id=10 WHERE id=1');

// Two simultaneous final submits wait on the tenant mutex, then return one parent.
sru_reset();$review=sru_prepare();file_put_contents($root.'/ui-review.json',json_encode($review));
file_put_contents($root.'/ui-create-worker.php', <<<'PHP'
<?php
require __DIR__.'/lib/tenancy.php';require __DIR__.'/lib/script_run_create.php';tenant_bind(1);$p=db();$p->exec('SET SESSION innodb_lock_wait_timeout=60');
$s=$p->query('SELECT CONNECTION_ID() AS connection,@@autocommit AS autocommit,@@transaction_isolation AS isolation,@@innodb_lock_wait_timeout AS lock_wait_timeout')->fetch();
foreach(['connection','autocommit','lock_wait_timeout']as$key)$s[$key]=(int)$s[$key];echo json_encode($s)."\n";fflush(STDOUT);
$r=json_decode(file_get_contents(__DIR__.'/ui-review.json'),true,512,JSON_THROW_ON_ERROR);
try{$id=script_run_create($p,7,$r['key'],$r['hash'],$r);echo json_encode(['id'=>$id,'open'=>$p->inTransaction()]);}
catch(ScriptRunRefused $e){echo json_encode(['refused'=>true,'open'=>$p->inTransaction()]);}
PHP);
$owner=(int)$p->query('SELECT CONNECTION_ID()')->fetchColumn();$p->beginTransaction();$p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();
$workers=[];for($i=0;$i<2;$i++){$workers[$i]=srm_start_worker([PHP_BINARY,$root.'/ui-create-worker.php']);srm_wait_on_tenant($workers[$i],$owner,'create contender waits on tenant first');}
$p->commit();$a=src_worker_result($workers[0]);$b=src_worker_result($workers[1]);
srm_worker_check(($a['id']??0)>0&&($a['id']??null)===($b['id']??null)&&srm_events((int)$a['id'],'created')===1,'concurrent create accepts exactly once',$workers[1]);
// A script edit that wins while final submit waits must force a new review.
sru_reset();$review=sru_prepare();file_put_contents($root.'/ui-review.json',json_encode($review));
$p->beginTransaction();$p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();
$worker=srm_start_worker([PHP_BINARY,$root.'/ui-create-worker.php']);srm_wait_on_tenant($worker,$owner,'create waits before catalog after review');
$p->exec('UPDATE scripts SET version=version+1 WHERE id=3');$p->commit();$result=src_worker_result($worker);
srm_worker_check(($result['refused']??false)&&(int)$p->query('SELECT COUNT(*) FROM script_runs')->fetchColumn()===0,'concurrent edit never substitutes latest bytes',$worker);

// The advertised maximum is accepted in full, without pre-creating 500 child jobs.
sru_reset();
for($agentId=1001;$agentId<=1500;$agentId++)$agentInsert->execute([$agentId,1,10,
    sprintf('00000000-0000-4000-8000-%012d',$agentId),hash('sha256','synthetic-token-'.$agentId)]);
sru_reset();$id=sru_create(sru_prepare(range(1001,1500)));
srm_check(count(srm_targets($id))===500&&(int)srm_row('script_runs',$id)['target_count']===500,'all 500 selected targets persist');
sra_empty($id,'500 target create has no children');
sru_reset();$p->exec('DELETE FROM agents WHERE id BETWEEN 1001 AND 1500');
sru_reset();sra_switch(false);
