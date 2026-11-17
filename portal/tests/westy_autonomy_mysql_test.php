<?php
/** Real MySQL reservation/claim/native/queue fences. Never executes a Windows command. */
declare(strict_types=1);
define('WESTY_S0_TEST_BOOTSTRAP',true);
require __DIR__.'/endpoint_terminal_alert_mysql_test.php';
$ordinary=static fn()=>['ok'=>true,'data'=>['decision'=>'ordinary','reason'=>'Synthetic independent review']];
$seed=static function(string $script,bool $reviewed=true,?array $stage=null)use($p,$resetV2,$ordinary):array{
    $resetV2();$GLOBALS['CONFIG']['ai']['rate_limit']=0;
    if($stage!==null)$p->exec("UPDATE agents SET agent_version='1.26.9' WHERE id=3");
    $q=queue_start_one();$item=queue_item($q);$sid=(int)$item['session_id'];$session=westy_diag_session_get($p,1,$sid);
    $review=$reviewed?endpoint_terminal_alert_review($p,$session,$script,'Synthetic task effect',[],$ordinary,$stage):null;
    $probe=westy_diag_probe_add($p,$sid,1,'Synthetic proposal','Synthetic effect',$script,'unknown','auto',$review);
    return [$q,$item,$session,$probe];
};
$updates=[['id'=>'12345678-1234-1234-1234-123456789abc','revision'=>1,'type'=>'Driver']];
$stage=westy_adaptive_stage('install_updates',3600,'synthetic current scan',$updates);
foreach([['Get-ChildItem C:\Users',true,null],['Restart-Service Spooler',true,null],['Get-Date',false,null],
    [westy_adaptive_install_script($updates),true,$stage]] as [$script,$reviewed,$serverStage]){
    [$q,$item,$session,$probe]=$seed($script,$reviewed,$serverStage);$sid=(int)$session['id'];$pid=(int)$probe['id'];
    check(!endpoint_terminal_alert_automatic($p,$sid,$pid,$script)&&!westy_queue_probe_automatic($p,$sid,$pid,$script),'EN-4/5 and UP-7 saved ordinary/auto is not authority');
    check(denied(fn()=>mp_job_dispatch_rt($p,3,1,'powershell',$script,['execution'=>['kind'=>'westy','subject_id'=>$pid,'probe_id'=>$pid,'session_id'=>$sid]])),
        'EN-1 real dispatcher refuses a driver-bypass proposal');
    check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0&&(int)$p->query('SELECT COUNT(*) FROM endpoint_shell_actions')->fetchColumn()===0,'EN-1 reservation rolls back without a job or action');
    // Simulate a stale pre-release job/receipt that bypassed admission; delivery must recheck.
    $job=12501;repair_test_seed_unknown_job($p,$job,3,$script,3600,1);
    $p->prepare("UPDATE jobs SET status='queued',picked_at=NULL,finished_at=NULL WHERE id=?")->execute([$job]);
    $p->prepare('UPDATE westy_diag_probes SET job_id=? WHERE id=?')->execute([$job,$pid]);
    $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,subject_id,session_id,script_sha256,expires_at)
        VALUES(1,3,1,?,?,?,'westy',?,?,?,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)")->execute([$customer,$job,bin2hex(random_bytes(32)),$pid,$sid,hash('sha256',$script)]);
    $receipt=$p->query('SELECT * FROM repair_executions WHERE job_id='.$job)->fetch();$jobRow=$p->query('SELECT * FROM jobs WHERE id='.$job)->fetch();
    $p->beginTransaction();
    try{
        $reason=null;try{endpoint_terminal_alert_reserve($p,3,$job,$script,['probe_id'=>$pid,'session_id'=>$sid]);}catch(DesktopRefused $e){$reason=$e->reason;}
        check($reason==='approval_required','EN-1 direct reserve refuses before native insert');
        check(!westy_queue_execution_approval($p,$receipt,$jobRow),'EN-4 actual approval row required');
        check(denied(fn()=>westy_queue_bind_execution($p,['kind'=>'westy','subject_id'=>$pid,'session_id'=>$sid],$job,$script)),'EN-4 binding cannot manufacture an approval');
        check(!repair_execution_authorized($p,$receipt,$jobRow,diag_load_agent($p,1,3))&&!repair_execution_claim($p,$job,3),'EN-2 stale queued payload refused at authorization and claim');
        $p->commit();
    }catch(Throwable $e){$p->rollBack();throw $e;}
    check($p->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn()==='expired'&&$p->query('SELECT refused_at FROM repair_executions WHERE job_id='.$job)->fetchColumn()!==null,'EN-2 refusal persisted');
}

// A changed body cannot use an otherwise fresh, unconsumed human approval.
[$q,$item,$session,$probe]=$seed('Restart-Service Spooler');$sid=(int)$session['id'];$pid=(int)$probe['id'];
$p->prepare("UPDATE westy_diag_probes SET decision='pending' WHERE id=?")->execute([$pid]);
$a=westy_queue_propose($p,$item,'probe',$pid,'Restart-Service Spooler','Synthetic exact human approval');
westy_queue_decide($p,$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true);
$p->prepare("UPDATE westy_diag_probes SET script=CONCAT(script,' ') WHERE id=?")->execute([$pid]);
check(denied(fn()=>westy_queue_approval_step($p,$item)),'EN-6 one changed byte invalidates a fresh, unconsumed approval');
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'EN-6 changed bytes create no job');

// Approval is exact, one use, one session and device. The real approval transaction dispatches it.
[$q,$item,$session,$probe]=$seed('Restart-Service Spooler');$sid=(int)$session['id'];$pid=(int)$probe['id'];
$p->prepare("UPDATE westy_diag_probes SET decision='pending' WHERE id=?")->execute([$pid]);
$a=westy_queue_propose($p,$item,'probe',$pid,'Restart-Service Spooler','Synthetic exact human approval');
westy_queue_decide($p,$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true);
westy_queue_approval_step($p,$item);
$job=(int)$p->query('SELECT job_id FROM westy_diag_probes WHERE id='.$pid)->fetchColumn();
$originalReview=json_decode($p->query('SELECT terminal_review_json FROM westy_diag_probes WHERE id='.$pid)->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
check($job>0,'EN-6 exact human approval reserves one job');
$claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
$finish(3,$claim);
check($p->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn()==='done','EN-6 approved job claims and starts');
// A repeat dispatch of the same probe is an idempotent retry (jobs.php returns the original job).
// What must hold is that it never becomes a second execution.
$s0Counts=static fn():array=>[(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn(),(int)$p->query('SELECT COUNT(*) FROM endpoint_shell_actions')->fetchColumn(),
    (int)$p->query('SELECT COUNT(*) FROM repair_executions')->fetchColumn()];
$before=$s0Counts();$repeat=null;
try{$repeat=(int)mp_job_dispatch_rt($p,3,1,'powershell','Restart-Service Spooler',['execution'=>['kind'=>'westy','subject_id'=>$pid,'probe_id'=>$pid,'session_id'=>$sid]])['job_id'];}
catch(Throwable){}
check(($repeat===null||$repeat===$job)&&$s0Counts()===$before&&$p->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn()==='done',
    'EN-6 a consumed approval cannot produce a second job, action or receipt');
$p->prepare("UPDATE westy_diag_probes SET script=CONCAT(script,' ') WHERE id=?")->execute([$pid]);
check(denied(fn()=>mp_job_dispatch_rt($p,3,1,'powershell','Restart-Service Spooler ',['execution'=>['kind'=>'westy','subject_id'=>$pid,'probe_id'=>$pid,'session_id'=>$sid]])),'EN-6 changed bytes cannot reuse approval');
foreach([1,3] as $agent){
    $otherSid=westy_diag_session_create($p,1,1,$agent,'Separate session','auto');
    // The helper only creates auto or pending probes. Forge the approved state directly, as a copied row would be.
    $added=westy_diag_probe_add($p,$otherSid,1,'Synthetic','Synthetic','Restart-Service Spooler','mutating','pending',$originalReview);
    $p->prepare("UPDATE westy_diag_probes SET decision='approved' WHERE id=?")->execute([(int)$added['id']]);
    // The helper returns only id and hash; the binding check needs the stored row with its saved review.
    $otherProbe=$p->query('SELECT * FROM westy_diag_probes WHERE id='.(int)$added['id'])->fetch(PDO::FETCH_ASSOC);
    check(is_array($otherProbe)&&$otherProbe['terminal_review_json']!==null,'EN-7 fixture copied the approved review onto the other session');
    check(!endpoint_terminal_alert_automatic($p,$otherSid,(int)$otherProbe['id'],'Restart-Service Spooler'),'EN-7 equal hash on another agent/session has no approval');
    check(denied(fn()=>endpoint_terminal_alert_probe($p,westy_diag_session_get($p,1,$otherSid),$otherProbe)),'EN-7 copied approved exact-review binding cannot move to another session or agent');
}

// A valid catalog job traverses all four points. A later policy change or stale row cannot.
foreach(['unchanged','script','automatic_diagnostics','automatic_updates'] as $change){
    $install=$change==='automatic_updates';$script=$install?westy_adaptive_install_script($updates):westy_workflow_checks()['storage'];
    [$q,$item,$session,$probe]=$seed($script,true,$install?$stage:null);$sid=(int)$session['id'];$pid=(int)$probe['id'];
    if($install){
        $policy=westy_policy_defaults();$policy['automatic_updates']=true;westy_policy_save($p,1,1,$policy);
        $saved=endpoint_terminal_alert_review($p,$session,$script,'Synthetic update',[],$ordinary,$stage);
        $p->prepare('UPDATE westy_diag_probes SET terminal_review_json=? WHERE id=?')->execute([json_encode($saved),$pid]);
    }
    check(endpoint_terminal_alert_automatic($p,$sid,$pid,$script)&&westy_queue_probe_automatic($p,$sid,$pid,$script),'EN-8 valid catalog/update opt-in');
    $p->prepare('UPDATE westy_diag_probes SET script_sha256=? WHERE id=?')->execute([str_repeat('0',64),$pid]);
    check(!endpoint_terminal_alert_automatic($p,$sid,$pid,$script),'EN-10 stale stored probe hash cannot authorize even canonical text');
    $p->prepare('UPDATE westy_diag_probes SET script_sha256=? WHERE id=?')->execute([hash('sha256',$script),$pid]);
    $job=mp_job_dispatch_rt($p,3,1,'powershell',$script,['execution'=>['kind'=>'westy','subject_id'=>$pid,'probe_id'=>$pid,'session_id'=>$sid]])['job_id'];
    $claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
    $row=endpoint_shell_alert_for_job($p,3,$job);
    check(!endpoint_terminal_requires_approval($p,$row),'EN-8 catalog reaches native start without prompt');
    if($change==='unchanged'){$finish(3,$claim);check($p->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn()==='done','EN-8 actual start and result');continue;}
    if($change==='script'){
        $bad='Get-ChildItem C:\Users';$hash=hash('sha256',$bad);
        $saved=endpoint_terminal_alert_review($p,$session,$bad,'Synthetic forged row',[],$ordinary);
        $p->prepare('UPDATE westy_diag_probes SET script=?,script_sha256=?,terminal_review_json=? WHERE id=?')->execute([$bad,$hash,json_encode($saved),$pid]);
        $p->prepare('UPDATE jobs SET payload=? WHERE id=?')->execute([$bad,$job]);
        $p->prepare('UPDATE repair_executions SET script_sha256=? WHERE job_id=?')->execute([$hash,$job]);
        $p->prepare('UPDATE endpoint_shell_actions SET script_sha256=? WHERE job_id=?')->execute([$hash,$job]);
    }else{
        $policy=westy_policy_read($p);$caps=$policy['capabilities'];$caps[$change]=false;westy_policy_save($p,1,$policy['revision'],$caps);
    }
    $row=endpoint_shell_alert_for_job($p,3,$job);
    check(endpoint_terminal_requires_approval($p,$row),'EN-3/9 native approval predicate rechecks exact script/current policy');
    $identity=['action_id'=>json_decode($claim['payload_json'],true)['action_id'],'fingerprint'=>$claim['fingerprint'],'approved'=>false];
    check(denied(fn()=>$system(3,'terminal_start',$identity)),'EN-3/9 start refuses changed authority');
}
echo "S0 MySQL boundary scenarios passed.\n";
