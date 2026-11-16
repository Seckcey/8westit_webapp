<?php
/** Included by the existing guarded disposable lifecycle suite; no real computers or hosts. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true'
    || !in_array((string)getenv('MILEPOST_TEST_DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES' || !isset($root, $schema, $p)
    || !preg_match('/^milepost_run_settlement_test_[a-f0-9]{12}$/D', $schema)) exit(2);
require_once $root . '/lib/script_run_controls.php';
require_once $root . '/lib/scripts.php';

function src_reset(): void
{
    global $p;
    $p->exec("INSERT IGNORE INTO scripts(id,tenant_id,name,body) VALUES(3,1,'Synthetic script','Write-Output fixture')");
    $p->exec('UPDATE agents SET tenant_id=2,client_id=20 WHERE id IN (13,14)');
    sra_reset();
}
function src_other(): array
{
    return ['tenant_id'=>2,'created_by'=>9,'creator_snapshot_json'=>'{"id":9}',
        'admission_actor_id'=>9,'admission_actor_json'=>'{"id":9}','script_id'=>4];
}
function src_pending_job(int $run, int $index): int
{
    global $p; $target=srm_targets($run)[$index];
    $q=$p->prepare("INSERT INTO jobs(agent_id,created_by,job_type,payload,status,script_run_id)
        VALUES(?,?,'powershell','Write-Output fixture','queued',?)");
    $q->execute([(int)$target['agent_id'],srm_row('script_runs',$run)['created_by'],$run]);$job=(int)$p->lastInsertId();
    $p->prepare('UPDATE script_run_targets SET job_id=? WHERE run_id=? AND agent_id=?')->execute([$job,$run,$target['agent_id']]);
    return $job;
}
function src_revision(int $run): int { return (int)srm_row('script_runs',$run)['revision']; }

// Both real deletion entry points close all pending intentions, including an unclaimed child.
foreach (['script_delete_routed','script_delete'] as $delete) {
    src_reset();sra_approve();[$run,$jobs]=srm_seed(3,1);$queued=src_pending_job($run,2);
    $delivered=srm_row('jobs',$jobs[0]);sra_switch(false);
    $result=$delete(3);$targets=srm_targets($run);
    srm_check(($delete==='script_delete'||$result['ok']) && $targets[0]['state']==='sent'
        && $targets[1]['reason_code']==='script_withdrawn' && $targets[2]['state']==='not_started'
        && srm_row('jobs',$queued)['status']==='expired' && srm_row('jobs',$jobs[0])===$delivered
        && srm_row('script_runs',$run)['script_id']===null && srm_events($run,'withdrawn')===1,
        $delete.' preserves delivered evidence and atomically closes pending targets');
    script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'after delete');
    srm_check(srm_targets($run)[0]['state']==='succeeded','legitimate delivered receipt survives deletion');
    $delete(3);srm_check(srm_events($run,'withdrawn')===1,'repeated deletion has no second withdrawal');
}
src_reset();sra_approve();$run=sra_seed();$before=[srm_row('script_runs',$run),srm_targets($run)];
$p->exec('CREATE TABLE synthetic_retained_script(script_id INT UNSIGNED PRIMARY KEY,
    FOREIGN KEY(script_id) REFERENCES scripts(id)) ENGINE=InnoDB');$p->exec('INSERT INTO synthetic_retained_script VALUES(3)');
$result=script_delete_routed(3);
srm_check(!$result['ok'] && str_contains($result['error'],'history') && $before===[srm_row('script_runs',$run),srm_targets($run)]
    && srm_events($run,'withdrawn')===0,'retained-history FK rolls deletion and withdrawal back together');
$p->exec('DROP TABLE synthetic_retained_script');

// The script decision branch uses the same roots. A stale review changes neither decisions nor runs.
src_reset();sra_approve();$run=sra_seed();$before=srm_targets($run);
$result=automation_approval_record('script',3,'rejected','Synthetic reason',7,str_repeat('a',64));
srm_check(!$result['ok'] && srm_targets($run)===$before && srm_events($run,'withdrawn')===0,'stale rejection has no run effects');
$result=automation_approval_record('script',3,'rejected','Synthetic reason',7,automation_approval_script_fingerprint(sra_script()));
srm_check($result['ok'] && $result['state']===MP_APPROVAL_REJECTED && srm_targets($run)[0]['reason_code']==='script_withdrawn',
    'real rejection closes never-delivered targets');
src_reset();$p->exec('UPDATE scripts SET tenant_id=NULL WHERE id=3');sra_approve(1);sra_approve(2);
$run=sra_seed();$other=srm_tenant(2,fn()=>sra_seed(2,array_replace(src_other(),['script_id'=>3])));
srm_check(!script_run_delete_catalog($p,3),'ordinary tenant delete cannot delete built-in');
$result=automation_approval_record('script',3,'rejected','Synthetic reason',7,automation_approval_script_fingerprint(sra_script()));
srm_check($result['ok'] && srm_targets($run)[0]['state']==='not_started' && srm_targets($other)[0]['state']==='pending',
    'built-in rejection affects only the rejecting tenant');
srm_check(mp_script_run_builtin_delete($p,3) && srm_targets($other)[0]['reason_code']==='script_withdrawn'
    && tenant_bound()===1,'CLI built-in deletion closes remaining tenants and restores ambient scope');

// Audit failures are hard failures, not partially accepted withdrawal or rejection.
foreach (['delete','reject'] as $operation) {
    src_reset();sra_approve();$run=sra_seed();$before=[srm_row('script_runs',$run),srm_targets($run)];
    $p->exec("CREATE TRIGGER synthetic_control_failure BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
        IF NEW.action='script_run_withdrawn' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic withdrawal audit failure'; END IF; END");
    $result=$operation==='delete'?script_delete_routed(3):automation_approval_record('script',3,'rejected','Synthetic',7,automation_approval_script_fingerprint(sra_script()));
    srm_check(!$result['ok'] && sra_script()['id']==3 && $before===[srm_row('script_runs',$run),srm_targets($run)]
        && (int)$p->query("SELECT COUNT(*) FROM automation_approval_decisions WHERE decision='rejected'")->fetchColumn()===0,
        $operation.' required audit failure rolls back every effect');
    $p->exec('DROP TRIGGER synthetic_control_failure');
}

// Minimal real lifecycle surfaces. Optional subsystem families are completely absent.
$p->exec("ALTER TABLE agents ADD origin_tenant_id INT UNSIGNED NULL, ADD origin_client_id INT UNSIGNED NULL,
    ADD origin_client_name VARCHAR(128) NOT NULL DEFAULT '', ADD reclaimed_at DATETIME NULL, ADD target_version VARCHAR(32) NOT NULL DEFAULT ''");
foreach ([
    'CREATE TABLE alert_deliveries(tenant_id INT UNSIGNED,status VARCHAR(20),last_error TEXT) ENGINE=InnoDB',
    'CREATE TABLE svc_outbox(tenant_id INT UNSIGNED,attempts INT,max_attempts INT,last_error TEXT,next_attempt_at DATETIME,delivered_at DATETIME) ENGINE=InnoDB',
    'CREATE TABLE tool_invocations(agent_id INT UNSIGNED,status VARCHAR(20),reason TEXT,decided_at DATETIME) ENGINE=InnoDB',
    'CREATE TABLE patch_rollout_targets(agent_id INT UNSIGNED,state VARCHAR(20),last_error TEXT) ENGINE=InnoDB',
    'CREATE TABLE patch_rollouts(tenant_id INT UNSIGNED,status VARCHAR(20)) ENGINE=InnoDB',
    'CREATE TABLE patch_rollout_schedules(tenant_id INT UNSIGNED,is_enabled INT) ENGINE=InnoDB',
] as $sql) $p->exec($sql);
foreach (['suspend','close'] as $action) {
    src_reset();sra_approve(2,4);[$run,$jobs]=srm_tenant(2,fn()=>srm_seed(2,1,0,src_other()));$queued=src_pending_job($run,1);
    $delivered=srm_row('jobs',$jobs[0]);$slot=srm_targets($run)[0]['slot_expires_at'];sra_switch(false);
    $result=mp_tenant_lifecycle_atomic($p,2,$action,static function():void{});
    srm_check($result['script_run_targets_closed']===1 && $result['agents_reclaimed']===2 && tenant_bound()===1
        && srm_targets($run)[1]['reason_code']==='tenant_access_changed' && srm_row('jobs',$queued)['status']==='expired'
        && srm_row('jobs',$jobs[0])===$delivered && srm_targets($run)[0]['slot_expires_at']===$slot,
        $action.' delegates before reclaim, expires only unsent work, preserves delivery clock');
    script_run_retry_transaction($p,static function()use($p):void{
        $p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();mp_script_run_lifecycle_validate_links($p,1);
    });
    srm_check(true,'reclaimed computer retained original-tenant history is not an orphan');
    srm_refuses(fn()=>script_run_receive($p,srm_row('agents',13),$jobs[0],'done',0,'foreign'), 'reclaimed computer cannot submit to former tenant');
    $p->exec("UPDATE jobs SET picked_at=UTC_TIMESTAMP()-INTERVAL 400 SECOND WHERE id=".$jobs[0]);
    $p->exec("UPDATE repair_executions SET delivered_at=UTC_TIMESTAMP()-INTERVAL 400 SECOND WHERE job_id=".$jobs[0]);
    $p->exec("UPDATE script_run_targets SET sent_at=UTC_TIMESTAMP()-INTERVAL 400 SECOND,slot_expires_at=UTC_TIMESTAMP()-INTERVAL 40 SECOND WHERE run_id=$run AND agent_id=13");
    // Exact one-clock fields avoid a second-boundary mismatch in the test itself.
    $picked=srm_row('jobs',$jobs[0])['picked_at'];
    $p->prepare('UPDATE script_run_targets SET sent_at=?,slot_expires_at=DATE_ADD(?,INTERVAL 360 SECOND) WHERE run_id=? AND agent_id=13')->execute([$picked,$picked,$run]);
    $p->prepare('UPDATE repair_executions SET delivered_at=? WHERE job_id=?')->execute([$picked,$jobs[0]]);
    $counts=srm_tenant(2,fn()=>script_run_reconcile_tenant($p));
    srm_check($counts['internal_error']===0 && srm_targets($run)[0]['state']==='unknown','original tenant settles delivered timeout after reclaim');
}
src_reset();[$run,$jobs]=srm_tenant(2,fn()=>srm_seed(2,1,0,src_other()));$before=[srm_targets($run),srm_row('agents',13),srm_row('jobs',$jobs[0])];
try {mp_tenant_lifecycle_atomic($p,2,'suspend',static function():void{throw new RuntimeException('synthetic lifecycle audit failure');});throw new LogicException('audit accepted');}
catch(RuntimeException $e){srm_check($e->getMessage()==='synthetic lifecycle audit failure' && !$p->inTransaction()
    && tenant_bound()===1 && $before===[srm_targets($run),srm_row('agents',13),srm_row('jobs',$jobs[0])],'lifecycle audit rolls roots, jobs and ownership back');}

// Cron discovers offline pending credential/access/assignment/catalog changes without a claim.
foreach (['credential','assignment','archived','creator','actor','deleted','rejected','edited'] as $change) {
    src_reset();sra_approve();$run=sra_seed();
    $expected=match($change){'credential'=>'credential_changed','assignment'=>'assignment_changed','archived','creator'=>'access_changed',
        'actor'=>'admission_access_changed','deleted','rejected'=>'script_withdrawn','edited'=>'script_review_required'};
    match($change){
        'credential'=>script_run_reset_token($p,1,7),
        'assignment'=>$p->exec('UPDATE agents SET client_id=11 WHERE id=1'),
        'archived'=>$p->exec('UPDATE agents SET is_archived=1 WHERE id=1'),
        'creator'=>$p->exec('UPDATE users SET is_active=0 WHERE id=7'),
        'actor'=>$p->exec("UPDATE script_runs SET admission_actor_id=8,admission_actor_json='{\"id\":8}' WHERE id=$run"),
        'deleted'=>$p->exec('DELETE FROM scripts WHERE id=3'),
        'rejected'=>sra_approve(1,3,'rejected'),
        'edited'=>$p->exec('UPDATE scripts SET version=version+1 WHERE id=3'),
    };
    sra_switch(false);$counts=script_run_reconcile_tenant($p);
    srm_check($counts['internal_error']===0 && srm_targets($run)[0]['reason_code']===$expected,
        'off-switch cron notices '.$change,['counts'=>$counts,'targets'=>srm_targets($run)]);
    srm_check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'pending cron never mints');
}
src_reset();sra_approve();$run=sra_seed();$job=sra_claim(1);$old=srm_row('agents',1);
script_run_reset_token($p,1,7);
srm_refuses(fn()=>script_run_receive($p,$old,(int)$job['id'],'done',0,'stale token'),'reset invalidates already-authenticated old token');
script_run_receive($p,srm_row('agents',1),(int)$job['id'],'done',0,'new token');
srm_check(srm_targets($run)[0]['state']==='succeeded','new authenticated token may settle previously delivered child');
srm_refuses(fn()=>script_run_reset_token($p,2,8),'token reset remains admin only');

// Continuations persist actor, revision, epoch and a fixed floor, without scanning personal guards.
foreach (['resume','release'] as $action) {
    src_reset();sra_approve();$run=sra_seed(4,['phase'=>$action==='release'?'pilot':'all','pilot_agent_id'=>$action==='release'?1:null]);
    $pilot=sra_claim(1);script_run_receive($p,srm_row('agents',1),(int)$pilot['id'],'error',1,'synthetic failure');
    $p->exec("UPDATE users SET role='admin' WHERE id=8");
    $p->exec("INSERT INTO endpoint_shell_preferences VALUES(1,10,'synthetic-subject-8','{\"execution_guard\":\"deny\"}')");
    $revision=src_revision($run);$deadline=srm_row('script_runs',$run)['expires_at'];$targets=srm_targets($run);
    if($action==='release')srm_refuses(fn()=>script_run_release($p,$run,8,$revision),'failed pilot requires acknowledgment');
    srm_refuses(fn()=>script_run_continue($p,$run,8,$revision-1,$action,true),'stale continuation revision');
    $result=script_run_continue($p,$run,8,$revision,$action,true);$after=srm_row('script_runs',$run);
    srm_check($result['ok'] && (int)$after['review_epoch']===2 && (int)$after['resume_sample_floor']===5
        && (int)$after['admission_actor_id']===8 && (int)$after['admission_revision']===2 && $after['expires_at']===$deadline
        && $after['paused_at']===null && ($action!=='release'||$after['phase']==='rest')
        && srm_targets($run)[0]['review_epoch']===$targets[0]['review_epoch'], $action.' starts a new epoch without replaying prior evidence');
    $result=script_run_continue($p,$run,8,$revision,$action,true);
    srm_check($result['ok']&&!$result['changed'] && src_revision($run)===$revision+1
        && srm_events($run,$action==='release'?'released':'resumed')===1,$action.' repeated accepted revision is a no-op');
}
// Sent-within-grace targets are carried; previously acknowledged unknowns are not.
src_reset();sra_approve();[$run,$jobs]=srm_seed(4,2,0,['approval_fingerprint'=>automation_approval_script_fingerprint(sra_script())]);
$p->exec("UPDATE script_runs SET paused_at=UTC_TIMESTAMP(),pause_reason='outcome_threshold' WHERE id=$run");
$result=script_run_resume($p,$run,7,src_revision($run));
srm_check($result['ok'] && count(array_filter(srm_targets($run),fn($t)=>(int)$t['review_epoch']===2))===4,'resume carries pending and outstanding deliveries');
script_run_receive($p,srm_row('agents',1),$jobs[0],'error',1,'new epoch failure');
srm_check(srm_row('script_runs',$run)['paused_at']===null,'one new failure below floor does not immediately re-pause');
src_reset();sra_approve();[$run,$jobs]=srm_seed(3,1,400,['approval_fingerprint'=>automation_approval_script_fingerprint(sra_script())]);
$revision=src_revision($run);$result=script_run_resume($p,$run,7,$revision);
srm_check(!$result['ok'] && $result['changed'] && srm_targets($run)[0]['state']==='unknown','due outcome commits and invalidates stale displayed review');
$result=script_run_resume($p,$run,7,src_revision($run));
script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'old late success');
srm_check($result['ok'] && (int)srm_targets($run)[0]['review_epoch']===1 && srm_row('script_runs',$run)['paused_at']===null,'late acknowledged outcome never joins the new epoch');

// Real continuation floor boundaries, including maximum target count; no target-list JSON.
for($id=100;$id<600;$id++)$agentInsert->execute([$id,1,10,sprintf('00000000-0000-4000-8000-%012d',$id),hash('sha256','synthetic-token-'.$id)]);
foreach (['resume','release'] as $action) foreach ([1,4,5,240,251,499] as $remaining) {
    src_reset();sra_approve();
    if($action==='resume')$run=sra_seed($remaining,['paused_at'=>'2020-01-01','pause_reason'=>'outcome_threshold']);
    else {$run=sra_seed($remaining+1,['phase'=>'pilot','pilot_agent_id'=>1]);$job=sra_claim();script_run_receive($p,srm_row('agents',1),(int)$job['id'],'done',0,'pilot');}
    $result=script_run_continue($p,$run,7,src_revision($run),$action,true);
    srm_check($result['ok'] && $result['floor']===max(5,(int)ceil($remaining*.02)),$action.' stores floor for R='.$remaining);
}
src_reset();sra_approve();$run=sra_seed(500,['paused_at'=>'2020-01-01','pause_reason'=>'outcome_threshold']);
srm_check(script_run_resume($p,$run,7,src_revision($run))['floor']===10,'R=500 freezes floor ten');
// Exactly three new timeout-only unknowns pause independently of the floor, after both actions.
foreach(['resume','release'] as $action){
    src_reset();sra_approve();$run=sra_seed(500,['phase'=>$action==='release'?'pilot':'all','pilot_agent_id'=>$action==='release'?1:null,
        'paused_at'=>$action==='resume'?'2020-01-01':null]);
    if($action==='release'){$job=sra_claim();script_run_receive($p,srm_row('agents',1),(int)$job['id'],'done',0,'pilot');}
    script_run_continue($p,$run,7,src_revision($run),$action,true);
    foreach([2,3,4] as $agent){$job=sra_claim($agent);srm_check($job!==null,'post-continuation child is admitted');
        $picked=(string)$p->query('SELECT UTC_TIMESTAMP()-INTERVAL 400 SECOND')->fetchColumn();
        $p->prepare('UPDATE jobs SET picked_at=? WHERE id=?')->execute([$picked,$job['id']]);
        $p->prepare('UPDATE repair_executions SET delivered_at=? WHERE job_id=?')->execute([$picked,$job['id']]);
        $p->prepare('UPDATE script_run_targets SET sent_at=?,slot_expires_at=DATE_ADD(?,INTERVAL 360 SECOND) WHERE run_id=? AND agent_id=?')->execute([$picked,$picked,$run,$agent]);
        script_run_reconcile($p,$run);
        srm_check((srm_row('script_runs',$run)['paused_at']!==null)===($agent===4),$action.' independently pauses on third unknown');
    }
}

foreach(['resume','release'] as $action){
    src_reset();sra_approve();$run=sra_seed(40,['phase'=>$action==='release'?'pilot':'all','pilot_agent_id'=>$action==='release'?1:null,
        'paused_at'=>$action==='resume'?'2020-01-01':null]);
    if($action==='release'){$job=sra_claim();script_run_receive($p,srm_row('agents',1),(int)$job['id'],'done',0,'pilot');}
    script_run_continue($p,$run,7,src_revision($run),$action,true);
    foreach([2,3,4,5,6,7,8]as$i=>$agent){
        $job=sra_claim($agent);srm_check($job!==null,'floor child admitted');
        script_run_receive($p,srm_row('agents',$agent),(int)$job['id'],$i<2?'done':'error',$i<2?0:1,'floor result');
        srm_check((srm_row('script_runs',$run)['paused_at']!==null)===($i===6),$action.' waits through N-1 bad outcomes and pauses at N');
    }
}
foreach(['off','tech','creator','catalog','closed','deadline','audit']as$refusal){
    src_reset();sra_approve();$run=sra_seed(2,['paused_at'=>'2020-01-01','pause_reason'=>'outcome_threshold']);
    if($refusal==='off')sra_switch(false);
    if($refusal==='tech')$p->exec("UPDATE users SET role='tech' WHERE id=7");
    if($refusal==='creator')$p->exec('UPDATE users SET is_active=0 WHERE id=7');
    if($refusal==='catalog')$p->exec('UPDATE scripts SET version=version+1 WHERE id=3');
    if($refusal==='closed')script_run_cancel($p,$run,7);
    if($refusal==='deadline')$p->exec("UPDATE script_runs SET expires_at='2000-01-01' WHERE id=$run");
    if($refusal==='audit')$p->exec("CREATE TRIGGER synthetic_control_failure BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
        IF NEW.action='script_run_resumed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic resume audit failure'; END IF; END");
    $before=[srm_row('script_runs',$run),srm_targets($run)];$refused=false;
    try{$result=script_run_resume($p,$run,7,src_revision($run));$refused=!$result['ok'];}
    catch(ScriptRunRefused|ScriptRunUnavailable|PDOException){$refused=true;}
    srm_check($refused && !$p->inTransaction() && srm_events($run,'resumed')===0,'resume refuses '.$refusal);
    if($refusal!=='deadline')srm_check($before===[srm_row('script_runs',$run),srm_targets($run)],$refusal.' leaves no continuation writes');
    else srm_check(srm_targets($run)[0]['reason_code']==='deadline','expired continuation closes intent without reopening');
    if($refusal==='audit')$p->exec('DROP TRIGGER synthetic_control_failure');
}
// The saved resumer's Deny is checked only for a computer affected by its unresolved history.
src_reset();sra_approve();$p->exec("UPDATE users SET role='admin' WHERE id=8");
$run=sra_seed(2,['paused_at'=>'2020-01-01','pause_reason'=>'outcome_threshold']);
$p->exec("INSERT INTO endpoint_shell_preferences VALUES(1,10,'synthetic-subject-8','{\"execution_guard\":\"deny\"}')");
$p->exec("INSERT INTO jobs(agent_id,created_by,job_type,payload,status,picked_at) VALUES(1,7,'powershell','synthetic old work','expired','2020-01-01')");
srm_check(script_run_resume($p,$run,8,src_revision($run))['ok'],'resumer Deny does not veto the whole action');
srm_check(sra_claim(1)===null && srm_targets($run)[0]['reason_code']==='execution_guard_deny','saved resumer Deny holds affected target');
$job=sra_claim(2);$target=srm_targets($run)[1];
srm_check($job!==null && (int)srm_row('jobs',(int)$job['id'])['created_by']===7
    && (int)json_decode($target['admission_actor_json'],true)['id']===8,'unaffected target dispatch records creator and separate admission actor');

// A real action worker. Connection, isolation, waits, process exit and stderr are diagnosed by srm_*.
file_put_contents($root.'/controls-worker.php', <<<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/lib/tenancy.php';require __DIR__.'/lib/script_run_controls.php';require __DIR__.'/lib/scripts.php';require __DIR__.'/lib/automation_approval.php';
tenant_bind((int)$argv[1]);$p=db();$p->exec('SET SESSION innodb_lock_wait_timeout=60');
$s=$p->query('SELECT CONNECTION_ID() AS connection,@@autocommit AS autocommit,@@transaction_isolation AS isolation,@@innodb_lock_wait_timeout AS lock_wait_timeout')->fetch();
foreach(['connection','autocommit','lock_wait_timeout']as$key)$s[$key]=(int)$s[$key];
echo json_encode($s,JSON_THROW_ON_ERROR)."\n";fflush(STDOUT);
try{
    $operation=$argv[2];$id=(int)$argv[3];
    if($operation==='reject'){$q=$p->prepare('SELECT * FROM scripts WHERE id=?');$q->execute([$id]);$fp=automation_approval_script_fingerprint($q->fetch());}
    $result=match($operation){
        'delete'=>script_delete_routed($id),
        'reject'=>automation_approval_record('script',$id,'rejected','Synthetic rejection',7,$fp),
        'builtin'=>['ok'=>mp_script_run_builtin_delete($p,$id)],
        'lifecycle'=>mp_tenant_lifecycle_atomic($p,$id,'suspend',static function():void{}),
        'reconcile'=>script_run_reconcile_tenant($p),
        'reset'=>['ok'=>script_run_reset_token($p,$id,7)],
        'resume'=>script_run_resume($p,$id,7,(int)$argv[4]),
        'release'=>script_run_release($p,$id,7,(int)$argv[4],true),
        'receive'=>script_run_receive($p,['id'=>(int)$argv[4],'tenant_id'=>(int)$argv[1],
            'auth_token_hash'=>hash('sha256','synthetic-token-'.$argv[4])],$id,'done',0,'racing receipt'),
    };
    echo json_encode(['result'=>$result,'open'=>$p->inTransaction()],JSON_THROW_ON_ERROR)."\n";
}catch(ScriptRunRefused $e){echo json_encode(['refused'=>true,'open'=>$p->inTransaction()],JSON_THROW_ON_ERROR)."\n";}
catch(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage());exit(1);}
PHP);
function src_worker_result(array &$worker): array
{
    srm_finish_worker($worker);$lines=explode("\n",trim($worker['out']));$result=json_decode(end($lines),true);
    srm_worker_check(is_array($result)&&($result['open']??true)===false,'control worker returns with no open transaction',$worker);
    return $result;
}
// New runs accepted while deletion/rejection waits must be found AFTER tenant locking.
foreach(['delete','reject','builtin']as$operation){
    src_reset();if($operation==='builtin')$p->exec('UPDATE scripts SET tenant_id=NULL WHERE id=3');sra_approve();$run=sra_seed();
    $p->beginTransaction();$p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();
    $worker=srm_start_worker([PHP_BINARY,$root.'/controls-worker.php','1',$operation,'3']);
    srm_wait_on_tenant($worker,$owner,$operation.' waits on tenant before touching script or run');
    $newRun=sra_seed();$p->commit();$result=src_worker_result($worker);
    srm_worker_check(($result['result']['ok']??false) && srm_targets($run)[0]['state']==='not_started'
        && srm_targets($newRun)[0]['state']==='not_started',$operation.' revalidates newly accepted affected runs',$worker);
}

// Actual withdrawal/lifecycle wins before a waiting claim. A synthetic audit barrier holds its real transaction.
$p->exec('CREATE TABLE synthetic_control_barrier(id INT PRIMARY KEY,touched INT NOT NULL) ENGINE=InnoDB');
$p->exec('INSERT INTO synthetic_control_barrier VALUES(1,0)');
foreach(['delete','reject','lifecycle']as$operation){
    src_reset();$tenant=$operation==='lifecycle'?2:1;$agent=$tenant===2?14:2;$script=$tenant===2?4:3;sra_approve($tenant,$script);
    [$run,$jobs]=$tenant===2?srm_tenant(2,fn()=>srm_seed(2,1,0,src_other())):srm_seed(3,1);
    $p->exec("CREATE TRIGGER synthetic_control_wait BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
        IF NEW.action='script_run_target_closed' THEN UPDATE synthetic_control_barrier SET touched=touched+1 WHERE id=1; END IF; END");
    $p->beginTransaction();$p->exec('UPDATE synthetic_control_barrier SET touched=touched+1 WHERE id=1');
    $withdraw=srm_start_worker([PHP_BINARY,$root.'/controls-worker.php','1',$operation,(string)($operation==='lifecycle'?2:3)]);
    srm_wait_on_row($withdraw,$owner,$operation.' reaches required audit with ordered roots','synthetic_control_barrier','1');
    $claim=srm_start_worker([PHP_BINARY,$root.'/admission-worker.php',(string)$tenant,(string)$agent]);
    srm_wait_on_row($claim,$withdraw['connection'],'claim waits behind '.$operation,'tenants',(string)$tenant);
    $receipt=srm_start_worker([PHP_BINARY,$root.'/controls-worker.php',(string)$tenant,'receive',(string)$jobs[0],(string)($agent-1)]);
    srm_wait_on_row($receipt,$withdraw['connection'],'receipt waits behind '.$operation,'tenants',(string)$tenant);
    $p->commit();$result=src_worker_result($withdraw);$job=sra_worker_job($claim);$received=src_worker_result($receipt);
    srm_worker_check($job===null && srm_targets($run)[1]['state']==='not_started',$operation.' commits before claim revalidates',$claim);
    srm_worker_check($operation==='lifecycle'?($received['refused']??false):srm_targets($run)[0]['state']==='succeeded',
        $operation.' receipt preserves original tenant and committed delivery',$receipt);
    $p->exec('DROP TRIGGER synthetic_control_wait');
}
// The opposite race: claim has committed handoff before delete/reject/reclaim can close admission.
foreach(['delete','reject','lifecycle']as$operation){
    src_reset();$tenant=$operation==='lifecycle'?2:1;$agent=$tenant===2?13:1;$script=$tenant===2?4:3;sra_approve($tenant,$script);
    $run=$tenant===2?srm_tenant(2,fn()=>sra_seed(2,src_other())):sra_seed();
    $p->exec("CREATE TRIGGER synthetic_control_wait BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
        IF NEW.action='script_run_dispatched' THEN UPDATE synthetic_control_barrier SET touched=touched+1 WHERE id=1; END IF; END");
    $p->beginTransaction();$p->exec('UPDATE synthetic_control_barrier SET touched=touched+1 WHERE id=1');
    $claim=srm_start_worker([PHP_BINARY,$root.'/admission-worker.php',(string)$tenant,(string)$agent]);
    srm_wait_on_row($claim,$owner,'winning claim reaches dispatch audit','synthetic_control_barrier','1');
    $withdraw=srm_start_worker([PHP_BINARY,$root.'/controls-worker.php','1',$operation,(string)($operation==='lifecycle'?2:3)]);
    srm_wait_on_row($withdraw,$claim['connection'],$operation.' waits behind winning claim','tenants',(string)$tenant);
    $p->commit();$job=sra_worker_job($claim);src_worker_result($withdraw);
    srm_worker_check($job!==null && srm_targets($run)[0]['state']==='sent' && srm_targets($run)[1]['state']==='not_started'
        && srm_row('jobs',(int)$job['id'])['status']==='running',$operation.' preserves winning committed handoff',$withdraw);
    $p->exec('DROP TRIGGER synthetic_control_wait');
}
// Receipt/reset contention in BOTH orders: no agent-first inversion, no replay, and a replacement-token receipt works.
foreach(['reset','receive']as$first){
    src_reset();sra_approve();$run=sra_seed();$job=sra_claim();$jobId=(int)$job['id'];
    $event=$first==='reset'?'token_reset':'script_run_result';
    $p->exec("CREATE TRIGGER synthetic_control_wait BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
        IF NEW.action='$event' THEN UPDATE synthetic_control_barrier SET touched=touched+1 WHERE id=1; END IF; END");
    $p->beginTransaction();$p->exec('UPDATE synthetic_control_barrier SET touched=touched+1 WHERE id=1');
    $a=srm_start_worker([PHP_BINARY,$root.'/controls-worker.php','1',$first,(string)($first==='reset'?1:$jobId),'1']);
    srm_wait_on_row($a,$owner,$first.' reaches audit barrier','synthetic_control_barrier','1');
    $second=$first==='reset'?'receive':'reset';
    $b=srm_start_worker([PHP_BINARY,$root.'/controls-worker.php','1',$second,(string)($second==='reset'?1:$jobId),'1']);
    srm_wait_on_row($b,$a['connection'],$second.' waits on tenant before agent','tenants','1');
    $p->commit();$ra=src_worker_result($a);$rb=src_worker_result($b);
    srm_worker_check($first!=='reset'||($rb['refused']??false),'old authenticated receipt refuses only when reset wins',$b);
    $p->exec('DROP TRIGGER synthetic_control_wait');
    if($first==='reset')script_run_receive($p,srm_row('agents',1),$jobId,'done',0,'replacement token');
    srm_check(srm_targets($run)[0]['state']==='succeeded' && srm_events($run,'result')===1,'receipt/reset race settles exactly once');
}
$p->exec('DROP TABLE synthetic_control_barrier');
foreach(['resume','release']as$action){
    src_reset();sra_approve();$run=sra_seed(3,['phase'=>$action==='release'?'pilot':'all','pilot_agent_id'=>$action==='release'?1:null,
        'paused_at'=>$action==='resume'?'2020-01-01':null]);
    if($action==='release'){$job=sra_claim();script_run_receive($p,srm_row('agents',1),(int)$job['id'],'done',0,'pilot');}
    $revision=src_revision($run);$p->beginTransaction();$p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();
    $workers=[];
    for($i=0;$i<2;$i++){$workers[$i]=srm_start_worker([PHP_BINARY,$root.'/controls-worker.php','1',$action,(string)$run,(string)$revision]);
        srm_wait_on_tenant($workers[$i],$owner,$action.' contender waits on tenant');}
    $p->commit();$a=src_worker_result($workers[0]);$b=src_worker_result($workers[1]);
    srm_worker_check(($a['result']['ok']??false)&&($b['result']['ok']??false)
        && ($a['result']['changed']!==$b['result']['changed']) && (int)srm_row('script_runs',$run)['review_epoch']===2,
        $action.' concurrent repeated revision accepts once',$workers[1]);
}
// Brief 4: a large job history must not become a per-row lifecycle lock walk.
// Inspect the actual transaction before commit, including a team with no script runs.
foreach (['suspend','close'] as $action) {
    src_reset();$run=null;$queued=null;$delivered=null;
    if ($action==='suspend') {
        sra_approve(2,4);[$run,$jobs]=srm_tenant(2,fn()=>srm_seed(2,1,0,src_other()));
        $delivered=srm_row('jobs',$jobs[0]);$queued=src_pending_job($run,1);
    }
    $insert=$p->prepare("INSERT INTO jobs(agent_id,created_by,job_type,payload,status,picked_at,finished_at,exit_code,output)
        VALUES(?,9,'powershell','synthetic history',?,'2020-01-01','2020-01-01',0,?)");
    $history=[];$p->beginTransaction();
    for($i=0;$i<900;$i++) {
        $insert->execute([13+($i%2),['done','error','expired'][$i%3],'history-'.$i]);
        $history[]=(int)$p->lastInsertId();
    }
    $p->commit();
    $first=$history[0];$last=end($history);
    $readHistory=static fn()=>$p->query("SELECT * FROM jobs WHERE id BETWEEN $first AND $last ORDER BY id")->fetchAll();
    $before=$readHistory();$active=[];
    foreach(['queued','running']as$status){
        $p->prepare("INSERT INTO jobs(agent_id,created_by,job_type,payload,status) VALUES(13,9,'powershell','synthetic active',?)")->execute([$status]);
        $active[]=(int)$p->lastInsertId();
    }
    $expected=$queued===null?$active:array_merge($active,[$queued]);sort($expected,SORT_NUMERIC);
    $connection=(int)$p->query('SELECT CONNECTION_ID()')->fetchColumn();$locks=[];
    $counts=mp_tenant_lifecycle_atomic($p,2,$action,static function()use($admin,$schema,$connection,$expected,&$locks):void{
        $q=$admin->prepare("SELECT l.INDEX_NAME,l.LOCK_TYPE,l.LOCK_MODE,l.LOCK_STATUS,l.LOCK_DATA
            FROM performance_schema.data_locks l JOIN performance_schema.threads t ON t.THREAD_ID=l.THREAD_ID
            WHERE t.PROCESSLIST_ID=? AND l.OBJECT_SCHEMA=? AND l.OBJECT_NAME='jobs'
              AND l.INDEX_NAME='PRIMARY' AND l.LOCK_TYPE='RECORD' AND l.LOCK_STATUS='GRANTED'");
        $q->execute([$connection,$schema]);$locks=$q->fetchAll();$locked=[];
        foreach($locks as$lock)if(ctype_digit((string)$lock['LOCK_DATA']))$locked[]=(int)$lock['LOCK_DATA'];
        $locked=array_values(array_unique($locked));sort($locked,SORT_NUMERIC);
        srm_check($locked===$expected,'lifecycle holds only active legacy and pending linked job rows',
            ['connection'=>$connection,'expected'=>$expected,'locked'=>$locked,'locks'=>$locks]);
    });
    srm_check($counts['jobs_expired']===2 && $readHistory()===$before
        && $counts['script_run_targets_closed']===($run===null?0:1)
        && ($delivered===null || srm_row('jobs',(int)$delivered['id'])===$delivered)
        && ($queued===null || srm_row('jobs',$queued)['status']==='expired'),
        $action.' preserves 900 historical jobs and delivered evidence',['counts'=>$counts,'locks'=>$locks]);
    foreach($active as$job)srm_check(srm_row('jobs',$job)['status']==='expired','active legacy job expires');
}

// Healthy/paused runs need one indexed preview, including on a fresh connection.
src_reset();sra_approve();$idle=sra_seed(500);$paused=sra_seed(500,['paused_at'=>'2020-01-01','pause_reason'=>'outcome_threshold']);
$probe=srr_connection();$snapshots=[srr_snapshot($idle),srr_snapshot($paused)];$previewSql='';
foreach([$idle,$paused]as$run){
    $probe->statements=[];$probe->transactions=0;
    srm_check(!script_run_reconcile_needed($probe,$run) && count($probe->statements)===1 && $probe->transactions===0,
        'idle or paused 500-target run costs one snapshot even on a fresh connection',
        ['run'=>$run,'statements'=>$probe->statements,'transactions'=>$probe->transactions]);
    $previewSql=$probe->statements[count($probe->statements)-1];
    srm_check(preg_match('/FOR UPDATE|FOR SHARE/i',implode("\n",$probe->statements))!==1,'idle preview takes no locking reads');
}
$explain=$p->prepare('EXPLAIN '.$previewSql);$explain->execute([1,$idle]);$plan=$explain->fetchAll();
$targetPlans=array_values(array_filter($plan,static fn(array $row):bool=>$row['table']==='t'));
srm_check(count($targetPlans)===1 && $targetPlans[0]['key']==='idx_script_run_targets_run_state'
    && in_array($targetPlans[0]['type'],['ref','range'],true),'idle preview uses bounded run target index',['plan'=>$plan]);
$p->beginTransaction();$p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();
$worker=srm_start_worker([PHP_BINARY,$root.'/controls-worker.php','1','reconcile','0']);
try {$result=src_worker_result($worker);} finally {$p->rollBack();}
srm_worker_check(($result['result']['examined']??-1)===0 && ($result['result']['changed']??-1)===0
    && ($result['result']['internal_error']??-1)===0 && $snapshots===[srr_snapshot($idle),srr_snapshot($paused)],
    'idle cron completes while another session holds the team mutex without changing evidence',$worker);

// A persistent catalog hold is equally quiet; only a newly resolvable wait enters reconciliation.
src_reset();$run=sra_seed(500);script_run_reconcile($p,$run);$before=srr_snapshot($run);
$probe->statements=[];$probe->transactions=0;
srm_check(!script_run_reconcile_needed($probe,$run) && count($probe->statements)===1 && $probe->transactions===0,
    'unresolved catalog hold is one read without locks',['statements'=>$probe->statements]);
$counts=script_run_reconcile_tenant($probe);
srm_check($counts['examined']===0 && $counts['internal_error']===0 && $before===srr_snapshot($run),
    'unresolved hold never repeats its full locked review',['counts'=>$counts]);
sra_approve();srm_check(script_run_reconcile_needed($probe,$run),'new approval makes the wait resolvable');
$counts=script_run_reconcile_tenant($probe);
srm_check($counts['changed']===1 && srm_targets($run)[0]['reason_code']==='' && srm_targets($run)[499]['reason_code']==='',
    'resolved catalog hold re-arms every pending sibling',['counts'=>$counts]);

// Device-specific waits also skip locks until their actual cause resolves.
foreach(['stopped','capability_changed','execution_guard_deny']as$reason){
    src_reset();sra_approve();$run=sra_seed();
    $p->prepare('UPDATE script_run_targets SET reason_code=? WHERE run_id=? AND agent_id=1')->execute([$reason,$run]);
    if($reason==='stopped')$p->exec('UPDATE agents SET isolated=1 WHERE id=1');
    elseif($reason==='capability_changed')$p->exec("UPDATE agents SET os_name='Linux' WHERE id=1");
    else {
        $p->exec("INSERT INTO endpoint_shell_preferences VALUES(1,10,'synthetic-subject-7','{\"execution_guard\":\"deny\"}')");
        $p->exec("INSERT INTO jobs(agent_id,created_by,job_type,payload,status,picked_at) VALUES(1,7,'powershell','synthetic unresolved','expired','2020-01-01')");
    }
    $before=srr_snapshot($run);$probe->statements=[];$probe->transactions=0;
    srm_check(!script_run_reconcile_needed($probe,$run) && $probe->transactions===0
        && preg_match('/FOR UPDATE|FOR SHARE/i',implode("\n",$probe->statements))!==1 && $before===srr_snapshot($run),
        'unresolved '.$reason.' stays read only',['statements'=>$probe->statements]);
    if($reason==='stopped')$p->exec('UPDATE agents SET isolated=0 WHERE id=1');
    elseif($reason==='capability_changed')$p->exec("UPDATE agents SET os_name='Windows 11' WHERE id=1");
    else $p->exec("UPDATE endpoint_shell_preferences SET tool_restrictions_json='{\"execution_guard\":\"allow\"}'");
    srm_check(script_run_reconcile_needed($probe,$run),'resolved '.$reason.' is due');
    $counts=script_run_reconcile_tenant($probe);
    srm_check($counts['changed']===1 && $counts['internal_error']===0 && srm_targets($run)[0]['reason_code']==='',
        'resolved '.$reason.' re-arms under the original locks',['counts'=>$counts]);
}

// Time, delivery and parent completion remain due even while paused.
foreach(['deadline','slot','result','credential','complete']as$cause){
    src_reset();sra_approve();
    [$run,$jobs]=srm_seed(2,$cause==='complete'?2:(in_array($cause,['slot','result'],true)?1:0),$cause==='slot'?400:0,
        ['approval_fingerprint'=>automation_approval_script_fingerprint(sra_script()),
         'paused_at'=>'2020-01-01','pause_reason'=>'outcome_threshold']);
    if($cause==='deadline')$p->exec("UPDATE script_runs SET expires_at='2000-01-01' WHERE id=$run");
    if($cause==='result')$p->prepare("UPDATE jobs SET status='done',exit_code=0,output='synthetic result' WHERE id=?")->execute([$jobs[0]]);
    if($cause==='credential')script_run_reset_token($p,1,7);
    srm_check(script_run_reconcile_needed($probe,$run),'paused '.$cause.' is still due');
    $counts=script_run_reconcile_tenant($probe);$targets=srm_targets($run);
    $ok=match($cause){'deadline'=>$targets[0]['reason_code']==='deadline','slot'=>$targets[0]['state']==='unknown',
        'result'=>$targets[0]['state']==='succeeded','credential'=>$targets[0]['reason_code']==='credential_changed',
        'complete'=>srm_row('script_runs',$run)['close_reason']==='complete' && $targets[0]['state']==='sent'};
    srm_check($ok && $counts['changed']===1 && $counts['internal_error']===0,'paused '.$cause.' converges',
        ['counts'=>$counts,'targets'=>$targets]);
}
// A positive advisory snapshot is discarded; only the later locked observation can change intent.
src_reset();sra_approve();$run=sra_seed();$original=srm_row('agents',1)['auth_token_hash'];
script_run_reset_token($p,1,7);srm_check(script_run_reconcile_needed($probe,$run),'changed credential triggers preview');
$p->prepare('UPDATE agents SET auth_token_hash=? WHERE id=1')->execute([$original]);$before=srr_snapshot($run);
srm_check(!script_run_reconcile($probe,$run)['changed'] && $before===srr_snapshot($run),
    'locked review ignores a stale positive preview',srr_snapshot($run));

/** Compare the advisory decision with a real committed locked reconciliation on unchanged input. */
function src_preview_review(SrrObservedPDO $probe, int $run, string $label, bool $expectedChanged,
    string $expectedReason, string $expectedState='pending'): void
{
    global $p;
    // Do not query approval storage here: one scenario deliberately removes that table.
    $snapshot=static fn()=>['run'=>srm_row('script_runs',$run),'targets'=>srm_targets($run),
        'jobs'=>$p->query('SELECT * FROM jobs ORDER BY id')->fetchAll(),
        'repairs'=>$p->query('SELECT * FROM repair_executions ORDER BY job_id')->fetchAll(),
        'audits'=>(int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
        'preferences'=>$p->query('SELECT * FROM endpoint_shell_preferences ORDER BY subject')->fetchAll()];
    $before=$snapshot();$probe->statements=[];$probe->transactions=0;
    $needed=script_run_reconcile_needed($probe,$run);$queries=$probe->statements;
    srm_check($probe->transactions===0 && !$probe->inTransaction()
        && preg_match('/FOR UPDATE|FOR SHARE/i',implode("\n",$queries))!==1 && $snapshot()===$before,
        $label.': preview is nonlocking and write-free',['preview'=>$needed,'queries'=>$queries,'before'=>$before]);
    $review=script_run_reconcile($probe,$run);$after=$snapshot();
    $diagnostic=['preview'=>$needed,'review'=>$review,'expected_changed'=>$expectedChanged,
        'expected_reason'=>$expectedReason,'before'=>$before,'after'=>$after];
    srm_check(!$review['changed'] || $needed,$label.': preview never skips a change made by locked review',$diagnostic);
    srm_check($review['changed']===$expectedChanged && $after['targets'][0]['reason_code']===$expectedReason
        && $after['targets'][0]['state']===$expectedState && !$probe->inTransaction(),
        $label.': locked review makes exactly the expected transition',$diagnostic);
    srm_check($after['jobs']===$before['jobs'] && $after['repairs']===$before['repairs']
        && $after['preferences']===$before['preferences'], $label.': review preserves children and personal preferences',$diagnostic);
    if(!$expectedChanged)srm_check($after===$before,$label.': unchanged hold leaves all evidence intact',$diagnostic);
}

// Brief 5/7: every persisted hold agrees with locked review on the installed schema (no agents.platform).
$probe=srr_connection();
try {
    foreach(['script_review_required','script_version_changed','script_approval_unavailable',
        'admission_access_changed','stopped','execution_guard_deny','capability_changed']as$reason){
        foreach([false,true]as$paused)foreach(['held','resolved','withdrawn']as$mode){
            src_reset();sra_approve();
            $run=sra_seed(2,['paused_at'=>$paused?'2020-01-01':null,'pause_reason'=>$paused?'outcome_threshold':'']);
            $p->prepare('UPDATE script_run_targets SET reason_code=? WHERE run_id=? AND agent_id=1')->execute([$reason,$run]);
            $hidden=false;
            try {
                if($reason==='script_review_required')$p->exec('DELETE FROM automation_approval_decisions');
                elseif($reason==='script_version_changed'){$p->exec('UPDATE scripts SET version=2 WHERE id=3');sra_approve();}
                elseif($reason==='script_approval_unavailable'){
                    $p->exec('RENAME TABLE automation_approval_decisions TO src_preview_decisions');$hidden=true;
                } elseif($reason==='admission_access_changed'){
                    $p->exec("UPDATE script_runs SET admission_actor_id=8,admission_actor_json='{\"id\":8}' WHERE id=$run");
                } elseif($reason==='stopped')$p->exec('UPDATE agents SET isolated=1 WHERE id=1');
                elseif($reason==='capability_changed'){
                    $p->exec("UPDATE agents SET os_name='Managed endpoint',agent_version='1.26.12' WHERE id=1");
                } else {
                    $p->exec("INSERT INTO endpoint_shell_preferences VALUES(1,10,'synthetic-subject-7','{\"execution_guard\":\"deny\"}')");
                    $p->exec("INSERT INTO jobs(agent_id,created_by,job_type,payload,status,picked_at)
                        VALUES(1,7,'powershell','synthetic unresolved','expired','2020-01-01')");
                }
                if($mode!=='held' && $hidden){$p->exec('RENAME TABLE src_preview_decisions TO automation_approval_decisions');$hidden=false;}
                if($mode==='resolved'){
                    if($reason==='script_review_required')sra_approve();
                    elseif($reason==='script_version_changed'){$p->exec('UPDATE scripts SET version=1 WHERE id=3');sra_approve();}
                    elseif($reason==='admission_access_changed')$p->exec("UPDATE users SET role='admin' WHERE id=8");
                    elseif($reason==='stopped')$p->exec('UPDATE agents SET isolated=0 WHERE id=1');
                    elseif($reason==='capability_changed')$p->exec("UPDATE agents SET os_name='Windows 11' WHERE id=1");
                    elseif($reason==='execution_guard_deny')$p->exec("UPDATE endpoint_shell_preferences SET tool_restrictions_json='{\"execution_guard\":\"allow\"}'");
                } elseif($mode==='withdrawn')sra_approve(1,3,'rejected');
                // Run-wide holds apply to siblings too, so seed the same recorded reason there.
                if(in_array($reason,['script_review_required','script_version_changed','script_approval_unavailable','admission_access_changed'],true))
                    $p->prepare('UPDATE script_run_targets SET reason_code=? WHERE run_id=?')->execute([$reason,$run]);
                $changed=$mode==='withdrawn'||($mode==='resolved'&&!$paused);
                $expected=$mode==='withdrawn'?'script_withdrawn':($changed?'':$reason);
                $label='installed schema '.$reason.' '.$mode.($paused?' paused':' active');
                src_preview_review($probe,$run,$label,$changed,$expected,$mode==='withdrawn'?'not_started':'pending');
                if($paused && $mode==='resolved'){
                    $continued=script_run_resume($probe,$run,7,src_revision($run));
                    $counts=script_run_reconcile_tenant($probe);
                    srm_check($continued['ok'] && srm_row('script_runs',$run)['paused_at']===null
                        && $counts['internal_error']===0 && srm_targets($run)[0]['reason_code']===''
                        && script_run_heartbeat_hint($p,srm_row('agents',1))===1,
                        $label.': continuation permits resolved wait recovery',['continuation'=>$continued,'counts'=>$counts]);
                }
                if($reason==='capability_changed' && $mode==='resolved' && !$paused){
                    // Read the actual preview SQL's agent object, including fields with no current script version floor.
                    $sql=array_values(array_filter($probe->statements,static fn(string $sql):bool=>str_contains($sql,'AS reconcile_targets')))[0];
                    $q=$p->prepare($sql);$q->execute([1,$run]);$row=$q->fetch();
                    $evidence=json_decode($row['reconcile_targets'],true,512,JSON_THROW_ON_ERROR);
                    $agent=array_values(array_filter($evidence,static fn(array $item):bool=>(int)$item['target']['agent_id']===1))[0]['agent'];
                    $lockedAgent=srm_row('agents',1);
                    srm_check(mp_agent_job_decision($lockedAgent,'powershell')['ok']
                        && $lockedAgent['os_name']==='Windows 11' && !array_key_exists('platform',$lockedAgent),
                        $label.': recovery fixture is explicitly compatible before mint',
                        ['decision'=>mp_agent_job_decision($lockedAgent,'powershell')]);
                    foreach(['id','client_id','is_archived','agent_uid','auth_token_hash','isolated','os_name','agent_version','capabilities_json']as$field)
                        srm_check(array_key_exists($field,$agent)===array_key_exists($field,$lockedAgent)
                            && ($agent[$field]??null)===($lockedAgent[$field]??null),$label.': complete agent field '.$field,
                            ['field'=>$field,'preview_value'=>$agent[$field]??null,'locked_value'=>$lockedAgent[$field]??null]);
                    $p->exec("UPDATE script_run_targets SET reason_code='capability_changed' WHERE run_id=$run AND agent_id=1");
                    $counts=script_run_reconcile_tenant($probe);
                    srm_check($counts['examined']===1 && $counts['changed']===1 && $counts['internal_error']===0
                        && srm_targets($run)[0]['reason_code']==='', $label.': actual cron clears the capability hold',['counts'=>$counts]);
                    srm_check(script_run_heartbeat_hint($p,srm_row('agents',1))===1 && sra_claim()!==null,
                        $label.': cron recovery makes the held computer claimable',srr_snapshot($run));
                }
            } finally {if($hidden)$p->exec('RENAME TABLE src_preview_decisions TO automation_approval_decisions');}
        }
    }
} finally {unset($probe);}

/** Fresh incompatible intent must reach admission, record a wait, and never enter the mint. */
function src_fresh_capability_wait(SrrObservedPDO $probe, int $run, string $label): void
{
    global $p;
    // Independent diagnostic read of the exact canonical mint fields, not the full-row classifier.
    $contract=$p->query('SELECT id, os_name, capabilities_json, agent_version, client_id FROM agents WHERE id=1')->fetch();
    $decision=mp_agent_job_decision($contract,'powershell');$agent=srm_row('agents',1);
    srm_check(!$decision['ok'],$label.': fixture is incompatible',['decision'=>$decision]);
    $before=srr_snapshot($run);
    srm_check(script_run_heartbeat_hint($probe,$agent)===0 && $before===srr_snapshot($run),
        $label.': incompatible fresh intent never advertises a hint');
    $probe->statements=[];$probe->transactions=0;
    $job=script_run_claim($probe,$agent);
    srm_check($job===null && !$probe->inTransaction() && srm_targets($run)[0]['state']==='pending'
        && srm_targets($run)[0]['reason_code']==='capability_changed'
        && srm_targets($run)[0]['last_considered_at']!==null
        && !str_contains(implode("\n",$probe->statements),'WHERE id = ? AND tenant_id = ? AND is_archived = 0'),
        $label.': claim records a wait without reaching canonical mint',
        ['decision'=>$decision,'statements'=>$probe->statements,'snapshot'=>srr_snapshot($run)]);
    sra_empty($run,$label.': no child, repair or dispatch evidence');
    src_preview_review($probe,$run,$label.' held',false,'capability_changed');
    srr_held($run,$label);
}

// Brief 6/7: no optional column, including the exact Managed endpoint failure from CI.
foreach([
    ['Managed endpoint','["powershell_jobs"]'],['Windows Subsystem for Linux','["powershell_jobs"]'],
    ['Linux','["powershell_jobs"]'],['macOS','["powershell_jobs"]'],['','["powershell_jobs"]'],['Windows 11','[]'],
]as[$os,$capabilities]){
    src_reset();sra_approve();$probe=srr_connection();
    $p->prepare('UPDATE agents SET os_name=?,capabilities_json=? WHERE id=1')->execute([$os,$capabilities]);
    $run=sra_seed();$label='installed schema fresh OS '.$os.' capabilities '.$capabilities;
    src_fresh_capability_wait($probe,$run,$label);
    $p->exec("UPDATE agents SET os_name='Windows 11',capabilities_json='[\"powershell_jobs\"]' WHERE id=1");
    src_preview_review($probe,$run,$label.' recovered',true,'');
    srm_check(script_run_heartbeat_hint($p,srm_row('agents',1))===1 && sra_claim()!==null,
        $label.': compatible recovery can dispatch',srr_snapshot($run));
    unset($probe);
}

// Candidate discovery must not trust the authentication-time capability snapshot over the locked row.
src_reset();sra_approve();$p->exec("UPDATE agents SET os_name='Managed endpoint' WHERE id=1");
$run=sra_seed();$stale=srm_row('agents',1);$p->exec("UPDATE agents SET os_name='Windows 11' WHERE id=1");
srm_check(script_run_claim($p,$stale)!==null && srm_targets($run)[0]['state']==='sent',
    'fresh locked OS recovery is claimable despite an older incompatible authentication snapshot',srr_snapshot($run));

// One hypothetical future-column case. This column is NOT present in the production schema.
// Until the canonical mint contract changes, an added column cannot override OS-name admission.
$p->exec('ALTER TABLE agents ADD platform VARCHAR(16) NULL');
$probe=srr_connection();
try {
    src_reset();sra_approve();
    $p->exec("UPDATE agents SET os_name='Managed endpoint',platform='windows' WHERE id=1");
    $run=sra_seed();src_fresh_capability_wait($probe,$run,'hypothetical platform column');
    $p->exec("UPDATE agents SET platform='linux' WHERE id=1");
    src_preview_review($probe,$run,'hypothetical platform-only change',false,'capability_changed');
    $p->exec("UPDATE agents SET os_name='Windows 11' WHERE id=1");
    src_preview_review($probe,$run,'hypothetical column cannot override recovered Windows OS',true,'');
    srm_check(script_run_heartbeat_hint($p,srm_row('agents',1))===1 && sra_claim()!==null,
        'hint, review, admission and mint all use OS even with a hypothetical conflicting column',srr_snapshot($run));
} finally {unset($probe);$p->exec('ALTER TABLE agents DROP COLUMN platform');}

// A defensive mint refusal uses the real contract, rolls back, and leaves the next run claimable.
foreach(['unknown_platform','capability_missing']as$fault){
    src_reset();sra_approve();$held=sra_seed();$healthy=sra_seed();$agent=srm_row('agents',1);
    $probe=srr_connection();$probe->refuseMintContractOnce=$fault;
    $job=script_run_claim($probe,$agent);
    srm_check($probe->mintContractFaults===1 && !$probe->inTransaction() && $job!==null
        && (int)srm_row('jobs',(int)$job['id'])['script_run_id']===$healthy
        && srm_targets($held)[0]['state']==='pending' && srm_targets($held)[0]['reason_code']==='capability_changed'
        && srm_targets($held)[0]['job_id']===null && srm_targets($held)[0]['sent_at']===null
        && srm_row('agents',1)===$agent && srm_events($held,'dispatched')===0
        && srm_events($held,'target_closed')===0 && srm_events($held,'paused')===0
        && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1
        && (int)$p->query('SELECT COUNT(*) FROM repair_executions')->fetchColumn()===1
        && (int)sra_script()['run_count']===1,
        $fault.': real mint refusal rolls back and the same poll claims the next run',
        ['faults'=>$probe->mintContractFaults,'held'=>srr_snapshot($held),'healthy'=>srr_snapshot($healthy)]);
    srr_held($held,$fault.' after mint refusal');
    script_run_receive($p,$agent,(int)$job['id'],'done',0,'synthetic result');
    src_preview_review($probe,$held,$fault.' after mint recovery',true,'');
    $recovered=sra_claim();
    srm_check($recovered!==null && (int)srm_row('jobs',(int)$recovered['id'])['script_run_id']===$held,
        $fault.': held intent remains recoverable',srr_snapshot($held));
    unset($probe);
}
// Only contract refusals are waits: a SQL failure at the same mint read aborts and rolls back.
src_reset();sra_approve();$held=sra_seed();$healthy=sra_seed();$before=[srr_snapshot($held),srr_snapshot($healthy)];
$probe=srr_connection();$probe->failNeedle='WHERE id = ? AND tenant_id = ? AND is_archived = 0';
try {script_run_claim($probe,srm_row('agents',1));throw new LogicException('Mint SQL failure hidden');}
catch(PDOException $error){
    srm_check((int)$error->errorInfo[1]===1644 && !$probe->inTransaction()
        && $before===[srr_snapshot($held),srr_snapshot($healthy)],
        'mint SQL error stays visible and does not become a capability wait',
        ['held'=>srr_snapshot($held),'healthy'=>srr_snapshot($healthy)]);
}
unset($probe);src_reset();sra_switch(false);
