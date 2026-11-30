<?php
/** Real retirement proof and adversarial ownership checks in the disposable MySQL schema. */
declare(strict_types=1);
if(!defined('WESTY_QUEUE_TEST_BOOTSTRAP'))exit(2);
$retiredDevice=co_device();$retiredWorkflow='77777777-7777-4777-8777-777777777777';
$p->prepare("INSERT INTO westy_diag_sessions (tenant_id,user_id,agent_id,status,workflow_key,closed_at) VALUES(1,1,?,'aborted',?,UTC_TIMESTAMP())")
    ->execute([$retiredDevice['id'],$retiredWorkflow]);$retiredSession=(int)$p->lastInsertId();
$frozenClaim=json_encode(['action'=>'claim','expected_version'=>0,'workflow_key'=>$retiredWorkflow,'tenant_slug'=>'8west',
    'customer_id'=>$customer,'alert_key'=>'alert:900'],JSON_THROW_ON_ERROR);
$p->prepare("INSERT INTO westy_alert_workflows (id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,pending_payload,attempts) VALUES(?,1,900,?,?,'8west',?,?,10)")
    ->execute([$retiredWorkflow,$retiredDevice['id'],$retiredSession,$customer,$frozenClaim]);
tenant_bind(1);
$eligibility=mp_co_list($p,$s,time(),$retiredDevice['reference'])['eligibility'];
check($eligibility['can_check']&&!$eligibility['can_propose_repair']&&$eligibility['repair_reason']==='support_review','closed exhausted claim reserves changes but permits fixed health diagnostics');
tenant_bind(1);
westy_workflow_retire_unclaimed($p,$retiredSession,1,$retiredWorkflow,hash('sha256',$frozenClaim),'synthetic-customer-operation',
    static fn(string $body):array=>['ok'=>false,'error'=>'workflow_not_found']);
$workflowBefore=$p->query("SELECT * FROM westy_alert_workflows WHERE id='$retiredWorkflow'")->fetch();
$auditBefore=$p->query("SELECT * FROM audit_log WHERE action='westy_workflow_retire' ORDER BY id")->fetchAll();
$retiredHealth=co_start_health($retiredDevice);
check((co_poll($retiredDevice['token'])['job']['id']??null)===$retiredHealth['job_id'],'actual customer request and agent delivery recognize canonical empty-history retirement');
co_result($retiredDevice,(int)$retiredHealth['job_id']);tenant_bind(1);mp_co_reconcile_one($p,(int)$retiredHealth['id'],time());
check($p->query("SELECT * FROM westy_alert_workflows WHERE id='$retiredWorkflow'")->fetch()===$workflowBefore,'customer check preserves original pending claim and retirement row byte for byte');
check($p->query("SELECT * FROM audit_log WHERE action='westy_workflow_retire' ORDER BY id")->fetchAll()===$auditBefore,'customer check preserves canonical retirement audit without rewriting or manufacturing ownership');

// Change one proof at a time; never infer release from a local closure or assignment change.
$workflowChanges=[
    'digest'=>'last_error=NULL', 'exhaustion'=>'attempts=9', 'version'=>'remote_version=1',
    'ticket'=>'ticket_id=614', 'ticket_url'=>"ticket_url='https://support.invalid/ticket/614'",
    'working'=>"remote_state='working'", 'human_owned'=>"remote_state='human_owned'",
    'needs_human'=>"remote_state='needs_human'", 'resolved_pending'=>"remote_state='resolved'",
    'customer'=>"customer_id='99999999-9999-4999-8999-999999999999'",
];
$sessionChanges=['session_not_aborted'=>"status='closed'",'session_not_closed'=>'closed_at=NULL',
    'session_binding'=>"workflow_key='88888888-8888-4888-8888-888888888888'",'agent_binding'=>'agent_id=1',
    'tenant_binding'=>'tenant_id=2'];
foreach(array_merge(array_keys($workflowChanges),array_keys($sessionChanges),['probe_history','repair_history','queue_history']) as $change){
    tenant_bind(1);$p->beginTransaction();
    try{
        if(isset($workflowChanges[$change]))$p->exec("UPDATE westy_alert_workflows SET ".$workflowChanges[$change]." WHERE id='$retiredWorkflow'");
        if(isset($sessionChanges[$change]))$p->exec('UPDATE westy_diag_sessions SET '.$sessionChanges[$change].' WHERE id='.$retiredSession);
        if($change==='probe_history')$p->prepare("INSERT INTO westy_diag_probes (id,session_id,script,script_sha256,decision) VALUES(900,?,'Read-only prior probe',?,'auto')")
            ->execute([$retiredSession,str_repeat('a',64)]);
        if($change==='repair_history'){
            $p->prepare('INSERT INTO automation_runs (id,automation_id,alert_id,agent_id,job_id) VALUES(900,1,900,?,?)')->execute([$retiredDevice['id'],$retiredHealth['job_id']]);
            $p->prepare('INSERT INTO westy_repair_attempts (workflow_id,tenant_id,automation_run_id,script_sha256) VALUES(?,1,900,?)')->execute([$retiredWorkflow,str_repeat('b',64)]);
        }
        if($change==='queue_history'){
            $p->prepare("INSERT INTO westy_alert_queues (id,tenant_id,user_id,request_key,selection_sha256,status) VALUES(?,1,1,?,?,'completed')")
                ->execute([$retiredWorkflow,$retiredWorkflow,str_repeat('c',64)]);
            $p->prepare("INSERT INTO westy_alert_queue_items (tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,rule_key,device_name,alert_message,status,session_id) VALUES(1,?,1,900,?,1,?,'svc_running:Spooler','Synthetic','Synthetic','completed',?)")
                ->execute([$retiredWorkflow,$retiredDevice['id'],$customer,$retiredSession]);
        }
        $agent=$p->query('SELECT * FROM agents WHERE id='.(int)$retiredDevice['id'])->fetch();
        try{mp_co_authority($p,array_replace($retiredHealth,['recipe'=>'spooler_restart']),$agent,time());$reason=null;}
        catch(CustomerPortalRefused $e){$reason=$e->reason;}
        check($reason==='support_busy','customer ownership refuses '.$change.' with the generic support hold');
    }finally{$p->rollBack();}
}

// A support case reserves changes without suppressing a fixed read or changing its ownership.
$p->prepare("INSERT INTO westy_diag_sessions (tenant_id,user_id,agent_id,status,workflow_key,closed_at) VALUES(1,1,?,'aborted','88888888-8888-4888-8888-888888888888',UTC_TIMESTAMP())")
    ->execute([$retiredDevice['id']]);$oldSession=(int)$p->lastInsertId();
$p->prepare("INSERT INTO westy_alert_workflows (id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,remote_version,ticket_id) VALUES('88888888-8888-4888-8888-888888888888',1,901,?,?,'8west','99999999-9999-4999-8999-999999999999','needs_human',2,614)")
    ->execute([$retiredDevice['id'],$oldSession]);
$unrelatedQueue='66666666-6666-4666-8666-666666666666';
$p->prepare('INSERT INTO westy_alert_queues(id,tenant_id,user_id,request_key,selection_sha256,active_tenant) VALUES(?,1,1,?,?,1)')->execute([$unrelatedQueue,$unrelatedQueue,str_repeat('d',64)]);
$pendingHealth=co_start_health($retiredDevice);
$p->exec("UPDATE westy_alert_workflows SET remote_state='human_owned' WHERE alert_id=901");
$heldCase=$p->query('SELECT * FROM westy_alert_workflows WHERE alert_id=901')->fetch();
check((co_poll($retiredDevice['token'])['job']['id']??null)===$pendingHealth['job_id'],'actual agent delivery permits fixed diagnostics during a staff-owned case and unrelated active tenant queue');
$receipt=$p->query('SELECT delivered_at,refused_at FROM repair_executions WHERE job_id='.(int)$pendingHealth['job_id'])->fetch();
check($receipt['delivered_at']!==null&&$receipt['refused_at']===null,'fixed diagnostic delivery keeps its own durable receipt');
co_result($retiredDevice,(int)$pendingHealth['job_id']);tenant_bind(1);mp_co_reconcile_one($p,(int)$pendingHealth['id'],time());
check($p->query('SELECT * FROM westy_alert_workflows WHERE alert_id=901')->fetch()===$heldCase,'fixed check leaves human ownership and prior-customer evidence unchanged');
$target=co_device();$jobCount=(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
check(denied(static fn()=>mp_job_insert($p,$target['id'],null,'powershell',mp_co_recipe('health')['script'],['execution'=>['kind'=>'automation','subject_id'=>null,'session_id'=>null]])),'generic automation cannot bypass an active queue by omitting its subject');
check(denied(static fn()=>mp_job_insert($p,$target['id'],null,'powershell',mp_co_recipe('health')['script'],['execution'=>['kind'=>'automation','subject_id'=>null,'session_id'=>null,'customer_operation'=>str_repeat('f',32),'fingerprint'=>str_repeat('f',64)]])),'forged customer operation key creates no authority');
check(denied(static fn()=>mp_active_tenant_write($p,1,static function()use($p,$s,$retiredDevice,$target):void{
    $r=mp_co_insert($p,$s,(int)$retiredDevice['id'],'health',hash('sha256',random_bytes(16)),time());
    mp_job_insert($p,$target['id'],null,'powershell',mp_co_recipe('health')['script'],['execution'=>['kind'=>'automation','subject_id'=>null,'session_id'=>null,'customer_operation'=>$r['reference'],'fingerprint'=>$r['approval_fingerprint']]]);
})),'valid customer approval cannot mint a command for a different computer');
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$jobCount,'forged and wrong-device contexts roll back without persistent jobs');
$p->prepare("UPDATE westy_alert_queues SET status='completed',active_tenant=NULL WHERE id=?")->execute([$unrelatedQueue]);

// Fresh status is required only at mutation enqueue and delivery. It cannot
// rewrite local case history, and fixed reads never need support connectivity.
function co_ownership_fixture(array $override=[]):void{
    global $root;file_put_contents($root.'/ownership.json',json_encode(['override'=>$override],JSON_THROW_ON_ERROR));
}
function co_case(array $device,int $alert,string $state='needs_human'):array{
    global $p,$customer;$key=westy_workflow_uuid();
    $p->prepare("INSERT INTO westy_diag_sessions(tenant_id,user_id,agent_id,status,workflow_key,closed_at) VALUES(1,1,?,'done',?,UTC_TIMESTAMP())")->execute([$device['id'],$key]);$session=(int)$p->lastInsertId();
    $p->prepare('INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,remote_version,ticket_id) VALUES(?,1,?,?,?,\'8west\',?,?,2,614)')
        ->execute([$key,$alert,$device['id'],$session,$customer,$state]);
    return $p->query("SELECT * FROM westy_alert_workflows WHERE id='$key'")->fetch();
}
function co_repair_proposal(array $device):array{
    global $p,$config,$scope;$health=co_start_health($device);co_poll($device['token']);co_result($device,(int)$health['job_id']);tenant_bind(1);mp_co_reconcile_one($p,(int)$health['id'],time());
    return mp_co_start($p,$config,$scope,['device_reference'=>$device['reference'],'request_key'=>bin2hex(random_bytes(16)),'health_reference'=>$health['reference']],'spooler_restart',time());
}
// Earlier independent scenarios already exercise the hourly rate limit. Move
// their synthetic timestamps together so these cases get a separate test hour.
$p->exec('UPDATE customer_device_operations SET created_at=created_at-INTERVAL 2 HOUR,expires_at=expires_at-INTERVAL 2 HOUR');
$held=co_device();$history=co_case($held,920,'resolved');$proposal=co_repair_proposal($held);
check($proposal['state']==='awaiting_approval','closed case history permits fresh diagnosis and exact repair review without a remote status read');
$approval=['reference'=>$proposal['reference'],'approval_fingerprint'=>$proposal['approval_fingerprint']];
foreach([['state'=>'human_owned'],['ticket_id'=>99999],['version'=>1]] as $override){
    co_ownership_fixture($override);
    try{mp_co_approve($p,$config,$scope,$approval,time());$reason=null;}catch(CustomerPortalRefused $e){$reason=$e->reason;}
    check($reason===(isset($override['state'])?'support_busy':'support_status_unavailable'),'fresh takeover or mismatched ownership refuses mutation enqueue');
}
unlink($root.'/ownership.json');
check(denied(static fn()=>mp_co_approve($p,$config,$scope,$approval,time())),'missing support status never authorizes a repair');
co_ownership_fixture(['state'=>'human_owned','ticket_status'=>'resolved']);
check(mp_co_approve($p,$config,$scope,$approval,time())['state']==='queued','explicit operator ticket resolution permits exact approved repair while preserving takeover history');
co_ownership_fixture(['state'=>'human_owned']);
check((co_poll($held['token'])['job']??null)===null,'new human takeover between approval and polling refuses actual repair delivery');
check($p->query("SELECT * FROM westy_alert_workflows WHERE id='".$history['id']."'")->fetch()===$history,'status authorization never reconciles or rewrites historical case ownership');
$seenDevice=co_device();co_case($seenDevice,925,'closed_no_action');
co_ownership_fixture(['state'=>'closed_no_action','ticket_status'=>'resolved']);
require_once $root.'/lib/desktop_control_v2.php';
require_once $root.'/lib/desktop_execution_guard.php';
$seenProposal=co_repair_proposal($seenDevice);
$seenApproval=['reference'=>$seenProposal['reference'],'approval_fingerprint'=>$seenProposal['approval_fingerprint']];
$reads=0;
foreach (['open'=>'support_busy','in_progress'=>'support_busy','waiting'=>'support_busy','resolved'=>null] as $ticketStatus=>$expected) {
    co_ownership_fixture(['state'=>'closed_no_action','ticket_status'=>$ticketStatus]);
    tenant_bind(1);
    mp_active_tenant_write($p,1,static function()use($p,$seenDevice,$scope,$ticketStatus,$expected,&$reads):void{
        foreach ([1,2] as $version) {
            $reason=null;
            try {
                desktop_execution_clear($p,['tenant_id'=>1,'agent_id'=>$seenDevice['id'],'client_id'=>1,'control_version'=>$version,'actor_scope_json'=>json_encode($scope)],
                    ['kind'=>'click'],static function(string $body)use(&$reads):array{++$reads;return mp_co_ownership_send($body);});
            } catch (DesktopRefused $e) { $reason=$e->reason; }
            check($reason===$expected,"desktop v$version checks seen-close ownership for a $ticketStatus ticket");
        }
    });
    if ($expected!==null) {
        try { mp_co_approve($p,$config,$scope,$seenApproval,time()); $reason=null; }
        catch (CustomerPortalRefused $e) { $reason=$e->reason; }
        check($reason===$expected,"a reopened $ticketStatus ticket reserves the computer at repair approval");
    }
}
check($reads===8,'both desktop control versions read fresh seen-close ownership for every ticket status');
$seenApproved=mp_co_approve($p,$config,$scope,$seenApproval,time());
tenant_bind(1);
$seenRow=mp_co_get($p,$s,$seenApproved['reference']);
check((co_poll($seenDevice['token'])['job']['id']??null)===$seenRow['job_id'],'customer operation passes enqueue and delivery after a seen close');
$p->prepare('UPDATE customer_device_operations SET created_at=created_at-INTERVAL 2 HOUR,expires_at=expires_at-INTERVAL 2 HOUR
    WHERE tenant_id=? AND agent_id=?')->execute([1,$seenDevice['id']]);
$clear=co_device();$clearHistory=[];
for($case=0;$case<11;$case++)$clearHistory[]=co_case($clear,930+$case);
$proposal=co_repair_proposal($clear);co_ownership_fixture();
$approved=mp_co_approve($p,$config,$scope,['reference'=>$proposal['reference'],'approval_fingerprint'=>$proposal['approval_fingerprint']],time());
tenant_bind(1);$approvedRow=mp_co_get($p,$s,$approved['reference']);
check((co_poll($clear['token'])['job']['id']??null)===$approvedRow['job_id'],'eleven closed needs-human histories do not reserve an exactly approved repair');
foreach($clearHistory as $history)check($p->query("SELECT * FROM westy_alert_workflows WHERE id='".$history['id']."'")->fetch()===$history,'approved action preserves each historical needs-human record');

$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-10-04_westy_tenant_policies.sql'));
$policyDevice=co_device();$policyHealth=co_start_health($policyDevice);
$capabilities=array_fill_keys(array_keys(westy_capability_catalog()),true);$capabilities['diagnostics']=false;
tenant_bind(1);westy_policy_save($p,1,0,$capabilities);
check((co_poll($policyDevice['token'])['job']??null)===null,'capability revoked after customer reservation blocks actual agent delivery');
$capabilities['diagnostics']=true;westy_policy_save($p,1,1,$capabilities);
