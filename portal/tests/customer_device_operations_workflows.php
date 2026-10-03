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
check(denied(static fn()=>co_start_health($retiredDevice)),'closed exhausted claim without canonical retirement still reserves the computer');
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
        try{mp_co_authority($p,$retiredHealth,$agent,time());$reason=null;}
        catch(CustomerPortalRefused $e){$reason=$e->reason;}
        check($reason==='support_busy','customer ownership refuses '.$change.' with the generic support hold');
    }finally{$p->rollBack();}
}

// A different unresolved workflow still wins even when a valid retired row is also present.
$p->prepare("INSERT INTO westy_diag_sessions (tenant_id,user_id,agent_id,status,workflow_key,closed_at) VALUES(1,1,?,'aborted','88888888-8888-4888-8888-888888888888',UTC_TIMESTAMP())")
    ->execute([$retiredDevice['id']]);$oldSession=(int)$p->lastInsertId();
$p->prepare("INSERT INTO westy_alert_workflows (id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,remote_version,ticket_id) VALUES('88888888-8888-4888-8888-888888888888',1,901,?,?,'8west','99999999-9999-4999-8999-999999999999','needs_human',2,614)")
    ->execute([$retiredDevice['id'],$oldSession]);
check(denied(static fn()=>co_start_health($retiredDevice)),'closed former-customer case still blocks beside a valid retired workflow');
$p->exec("UPDATE westy_alert_workflows SET remote_state='resolved' WHERE alert_id=901");
$pendingHealth=co_start_health($retiredDevice);
$p->exec("UPDATE westy_alert_workflows SET remote_state='human_owned' WHERE alert_id=901");
check((co_poll($retiredDevice['token'])['job']??null)===null,'actual agent delivery refuses a staff case reopened after customer authorization');
$receipt=$p->query('SELECT delivered_at,refused_at FROM repair_executions WHERE job_id='.(int)$pendingHealth['job_id'])->fetch();
check($receipt['delivered_at']===null&&$receipt['refused_at']!==null,'staff ownership refusal keeps a durable undelivered receipt');
