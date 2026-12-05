<?php
/** Actual B-shaped retained repair, v2 continuation, approval, dispatcher and migration; synthetic transport only. */
declare(strict_types=1);
require __DIR__.'/westy_capability_policy_mysql_test.php';
require_once $root.'/lib/westy_automatic_retry.php';
$beforeMigration=$repairHistory();
$originalAttempt=$p->query('SELECT * FROM westy_repair_attempts')->fetch();$originalRun=(int)$originalAttempt['automation_run_id'];
$oldSid=(int)$i['session_id'];$oldJob=$job;$oldQueue=$q;$oldItem=$i;
$schemaState=westy_repair_continuation_schema($p);
check($schemaState['state']==='original'&&count($schemaState['migrations'])===2,'original exact schema selects both committed migration files in order');
$runStatements=mp_test_sql_statements((string)file_get_contents(mp_test_migration(basename($schemaState['migrations'][0]))));
$attemptStatements=mp_test_sql_statements((string)file_get_contents(mp_test_migration(basename($schemaState['migrations'][1]))));
check(count($runStatements)===3&&count($attemptStatements)===3,'each successor migration contains two session pins and one atomic MySQL ALTER');
$statements=array_merge($runStatements,$attemptStatements);
foreach($runStatements as $sql)$p->exec($sql);
$schemaState=westy_repair_continuation_schema($p);
check($schemaState['state']==='runs_only'&&$schemaState['migrations']===['portal/db/migrations/2026-11-04_westy_unsent_repair_attempts.sql'],
    'an interrupted first ALTER selects only the missing attempts file without a duplicate-column retry');
check(!westy_repair_continuation_installed($p),'half-applied successor schema cannot authorize a continuation');
$partial=null;try{westy_continuation_prepare($p,$w['id'],$statusReply);}catch(RuntimeException $e){$partial=$e->getMessage();}
check($partial==='continuation_existing_repair','partial schema preserves the existing repair hold without a new intent');
foreach($attemptStatements as $sql)$p->exec($sql);
check(westy_repair_continuation_installed($p),'complete actual MySQL migration is recognized');
for($n=0;$n<2;$n++)check(westy_repair_continuation_schema($p)===['state'=>'complete','migrations'=>[]],
    'preapplied and repeated complete classification selects no SQL '.$n);
$cli=[];$cliExit=0;
exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../tools/deploy/westy_unsent_repair_schema.php')
    .' --portal-root '.escapeshellarg($root),$cli,$cliExit);
$cliResult=json_decode(implode("\n",$cli),true);
check($cliExit===0&&$cliResult['state']==='complete'&&$cliResult['migrations']===[]
    &&$cliResult['read_only']===true&&$cliResult['transaction_rolled_back']===true,
    'the actual metadata-only CLI selects no repeat SQL and rolls back its read-only transaction');
$p->exec('ALTER TABLE automation_runs ALTER CHECK ck_autorun_unsent_key NOT ENFORCED');
check(westy_repair_continuation_schema($p)===['state'=>'unexpected','migrations'=>[]],
    'a disabled lineage constraint holds rather than selecting a duplicate-column migration');
$p->exec('ALTER TABLE automation_runs ALTER CHECK ck_autorun_unsent_key ENFORCED');
foreach(['attempt_key(8)','created_at DESC'] as $extraPart){
    $p->exec('ALTER TABLE automation_runs DROP FOREIGN KEY fk_autorun_unsent_predecessor');
    $p->exec('ALTER TABLE automation_runs DROP INDEX uq_autorun_unsent_predecessor,ADD UNIQUE KEY uq_autorun_unsent_predecessor(predecessor_run_id,'.$extraPart.')');
    $p->exec('ALTER TABLE automation_runs ADD CONSTRAINT fk_autorun_unsent_predecessor FOREIGN KEY(predecessor_run_id) REFERENCES automation_runs(id) ON DELETE RESTRICT');
    $p->beginTransaction();
    try{
        $insert=$p->prepare('INSERT INTO automation_runs(automation_id,alert_id,agent_id,attempt_key,predecessor_run_id,created_at) VALUES(3,2001,3,?,?,?)');
        $insert->execute(['11111111-1111-4111-8111-111111111111',$originalRun,'2026-01-01 00:00:00']);
        $insert->execute(['22222222-2222-4222-8222-222222222222',$originalRun,'2026-01-01 00:00:01']);
        check((int)$p->query('SELECT COUNT(*) FROM automation_runs WHERE predecessor_run_id='.$originalRun)->fetchColumn()===2,
            'malformed extra index part really weakens parent uniqueness: '.$extraPart);
        check(westy_repair_continuation_schema($p)===['state'=>'unexpected','migrations'=>[]],
            'every selected index part must match, including prefix or descending additions: '.$extraPart);
    }finally{$p->rollBack();}
    $p->exec('ALTER TABLE automation_runs DROP FOREIGN KEY fk_autorun_unsent_predecessor');
    $p->exec('ALTER TABLE automation_runs DROP INDEX uq_autorun_unsent_predecessor,ADD UNIQUE KEY uq_autorun_unsent_predecessor(predecessor_run_id)');
    $p->exec('ALTER TABLE automation_runs ADD CONSTRAINT fk_autorun_unsent_predecessor FOREIGN KEY(predecessor_run_id) REFERENCES automation_runs(id) ON DELETE RESTRICT');
}
$stripColumns=static function(array $rows):array{
    foreach(['automation_runs','westy_repair_attempts'] as $table)foreach($rows[$table] as &$row){unset($row['attempt_key'],$row['predecessor_run_id']);}unset($row);
    return $rows;
};
check($stripColumns($repairHistory())===$beforeMigration,'migration preserves every pre-existing field and row');
check(denied(static fn()=>$p->exec('INSERT INTO automation_runs(automation_id,alert_id,agent_id) SELECT automation_id,alert_id,agent_id FROM automation_runs WHERE id='.$originalRun)),
    'empty-key original automation and alert uniqueness survives migration');
check(denied(static fn()=>$p->exec("INSERT INTO automation_runs(automation_id,alert_id,agent_id,attempt_key,predecessor_run_id) VALUES(3,2001,3,'11111111-1111-4111-8111-111111111111',999999)")),
    'successor cannot reference a missing predecessor run');
// The inverse is permitted only while the fixture has no successor identities.
check((int)$p->query("SELECT (SELECT COUNT(*) FROM automation_runs WHERE attempt_key<>'' OR predecessor_run_id IS NOT NULL)
    +(SELECT COUNT(*) FROM westy_repair_attempts WHERE attempt_key<>'')")->fetchColumn()===0,
    'pre-successor inverse proves no appended run identity exists');
$p->exec("ALTER TABLE westy_repair_attempts DROP CHECK ck_westy_repair_attempt_key,DROP PRIMARY KEY,ADD PRIMARY KEY(workflow_id),DROP COLUMN attempt_key");
$p->exec("ALTER TABLE automation_runs DROP FOREIGN KEY fk_autorun_unsent_predecessor,DROP CHECK ck_autorun_unsent_key,
    DROP INDEX uq_autorun,DROP INDEX uq_autorun_unsent_predecessor,ADD UNIQUE KEY uq_autorun(automation_id,alert_id),
    DROP COLUMN attempt_key,DROP COLUMN predecessor_run_id");
check(!westy_repair_continuation_installed($p)&&$repairHistory()===$beforeMigration,
    'pre-successor inverse restores the original schema without changing a historical value');
foreach($statements as $sql)$p->exec($sql);
check(westy_repair_continuation_installed($p)&&$stripColumns($repairHistory())===$beforeMigration,
    'reapplying the exact migration after its tested inverse still preserves originals');

$p->exec('UPDATE automations SET is_enabled=1 WHERE id=3');
$server=['state'=>'needs_human','version'=>(int)$w['remote_version'],'grant'=>westy_workflow_uuid(),'accepted'=>null,'resume_calls'=>0,'bodies'=>[]];
$receiver=static function(string $body)use(&$server,$w):array{
    $request=westy_continuation_json($body);$server['bodies'][]=$body;
    check(is_array($request)&&westy_continuation_request_valid($request),'successor transport receives the exact v2 protocol');
    if($request['action']==='resume'){
        $server['resume_calls']++;
        check($request['grant_key']===$server['grant']&&$request['expected_version']===$server['version'],'resume consumes only the current assignee grant');
        $server['state']='working';$server['version']++;
        $r=['schema_version'=>2,'ok'=>true]+array_intersect_key($request,array_flip(['action','event_key','workflow_key','tenant_slug','customer_id','alert_key','grant_key','continuation_key']))
            +['ticket_id'=>(int)$w['ticket_id'],'ticket_url'=>$w['ticket_url'],'version'=>$server['version'],'state'=>'working','receipt_id'=>$request['event_key'],
                'replayed'=>false,'accepted_at'=>gmdate('Y-m-d\TH:i:s\Z'),'request_sha256'=>hash('sha256',$body)];
        $server['accepted']=['grant_key'=>$request['grant_key'],'continuation_key'=>$request['continuation_key'],'event_key'=>$request['event_key'],
            'version'=>$r['version'],'accepted_at'=>$r['accepted_at'],'request_sha256'=>$r['request_sha256'],'original_receipt'=>$r];
        return $r;
    }
    return ['schema_version'=>2,'ok'=>true]+array_intersect_key($request,array_flip(['action','event_key','workflow_key','tenant_slug','customer_id','alert_key']))
        +['ticket_id'=>(int)$w['ticket_id'],'ticket_url'=>$w['ticket_url'],'version'=>$server['version'],'state'=>$server['state'],'receipt_id'=>null,'replayed'=>false,
            'binding'=>['client_id'=>41,'status'=>'active'],'ticket'=>['client_id'=>41,'status'=>$server['state']==='working'?'in_progress':'open',
                'assignee_id'=>$server['state']==='working'?null:7,'merged_into_id'=>null,'resolved_at'=>null],
            'pending_grant'=>$server['accepted']===null?['grant_key'=>$server['grant'],'assignee_id'=>7,'expected_version'=>$server['version'],'created_at'=>gmdate('Y-m-d\TH:i:s\Z')]:null,
            'accepted_continuation'=>$server['accepted']];
};
$GLOBALS['continuation_receiver']=$receiver;
if(!westy_repair_prestate_columns($p))mp_test_execute_sql_file($p,mp_test_migration('2026-11-21_recipe_prestate.sql'));
$originalRows=static fn():array=>[
    $p->query('SELECT * FROM jobs WHERE id='.$oldJob)->fetch(),
    $p->query('SELECT * FROM repair_executions WHERE job_id='.$oldJob)->fetch(),
    $p->query('SELECT * FROM westy_queue_approvals WHERE job_id='.$oldJob)->fetch(),
    $p->query('SELECT * FROM automation_runs WHERE id='.$originalRun)->fetch(),
    $p->query('SELECT * FROM westy_repair_attempts WHERE automation_run_id='.$originalRun)->fetch(),
    $p->query('SELECT * FROM westy_diag_sessions WHERE id='.$oldSid)->fetch(),queue_item($oldQueue),westy_queue_get($p,$oldQueue['id']),
];
$lock=diag_lock($p,'queue');check($lock!==null,'successor fixture holds the ordinary queue mutex');
try{
    $before=$originalRows();$early=westy_continuation_step($p,$w['id'],$receiver);
    check($early['state']==='ineligible'&&$server['resume_calls']===0&&$originalRows()===$before,
        'actual B cooldown still counts its never-delivered reservation and sends no resume');
    // A disposable fixture represents the same retained attempt after its existing
    // 360-minute window. Application code never adjusts this recorded timestamp.
    $p->exec('UPDATE automation_runs SET created_at=UTC_TIMESTAMP()-INTERVAL 361 MINUTE WHERE id='.$originalRun);
    check(westy_retry_policy()===['max_attempts'=>2,'backoff_minutes'=>[360,1440]],'two default waits measured from handoff');
    $early=westy_continuation_step($p,$w['id'],$receiver);
    check($early['state']==='ineligible' && $server['resume_calls']===0,'grant waits after the repair cooldown has elapsed');
    $p->prepare('UPDATE westy_alert_queue_items SET finished_at=UTC_TIMESTAMP()-INTERVAL 361 MINUTE WHERE tenant_id=1 AND id=?')->execute([$oldItem['id']]);
    $p->beginTransaction();
    try{
        foreach([1,2] as $count){
            westy_continuation_record($p,$w['id'],westy_workflow_uuid(),'activated',['session_id'=>12340+$count],1,3);
            $item=westy_queue_item_for_session($p,$oldSid);
            $reason=westy_retry_eligible($p,$w,$item,time());
            check(westy_retry_attempts($p,$w['id'])===$count && $reason===($count===1?'backoff':'attempt_limit'),'second wait and third attempt ceiling');
        }
    }finally{$p->rollBack();}
    $before=$originalRows();
    foreach(['done','error','expired'] as $ended){
        $p->beginTransaction();
        try{
            $p->prepare("UPDATE jobs SET status=?,exit_code=?,picked_at=UTC_TIMESTAMP()-INTERVAL 4 HOUR,finished_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE id=?")
                ->execute([$ended,$ended==='expired'?null:($ended==='done'?0:1),$oldJob]);
            $p->prepare("UPDATE repair_executions SET refused_at=NULL,delivered_at=UTC_TIMESTAMP()-INTERVAL 4 HOUR WHERE tenant_id=1 AND job_id=?")->execute([$oldJob]);
            if($ended==='expired'){
                check(denied(static fn()=>westy_continuation_history($p,$w)),'a delivered recipe with an unknown result still holds');
                require_once $root.'/lib/repair_settlement.php';
                $r=tenant_query($p,'SELECT * FROM repair_executions WHERE tenant_id=? AND job_id=?',[1,$oldJob])->fetch();
                mp_audit_write($p,1,null,3,'repair_auto_settled',repair_settlement_detail($r).'reboot_proven','',true);
            }
            $original=$originalRows();$history=westy_continuation_history($p,$w);
            check($history['repair']['execution']['status']===$ended && $originalRows()===$original,'closed recipe history is immutable: '.$ended);
            if($ended==='done'){
                $p->prepare('DELETE FROM westy_queue_approvals WHERE tenant_id=1 AND session_id=? AND job_id=?')->execute([$oldSid,$oldJob]);
                $p->prepare('UPDATE repair_executions SET ai_staff_id=NULL WHERE tenant_id=1 AND job_id=?')->execute([$oldJob]);
                check(denied(static fn()=>westy_continuation_history($p,$w)),'a result alone cannot rebind an unattributed repair');
                $p->prepare("UPDATE repair_executions SET ai_staff_id=(SELECT MIN(id) FROM ai_staff_members WHERE tenant_id=1) WHERE tenant_id=1 AND job_id=?")->execute([$oldJob]);
                $delivery=$p->prepare("INSERT INTO ai_actions(tenant_id,ai_staff_id,actor_key,session_id,client_id,agent_id,job_id,execution_generation,script_sha256,phase,action_class,action)
                    SELECT tenant_id,ai_staff_id,'synthetic-role',session_id,?,agent_id,job_id,generation,script_sha256,'delivered','C1','execution'
                    FROM repair_executions WHERE tenant_id=1 AND job_id=?");
                $p->exec('SAVEPOINT before_delivery');
                $delivery->execute([null,$oldJob]);
                check(denied(static fn()=>westy_continuation_history($p,$w)),'a delivery without the original client binding cannot authorize a retry');
                $p->exec('ROLLBACK TO SAVEPOINT before_delivery');
                $delivery->execute([westy_queue_item_for_session($p,$oldSid)['client_id'],$oldJob]);
                check(isset(westy_continuation_history($p,$w)['repair']['delivery_action']),'an automatic recipe uses its original case delivery receipt');
                $p->prepare("UPDATE repair_executions SET approval_fingerprint=? WHERE tenant_id=1 AND job_id=?")->execute([str_repeat('9',64),$oldJob]);
                check(denied(static fn()=>westy_continuation_history($p,$w)),'the original run must acknowledge the same automation revision');
            }
            if($ended==='error'){
                $undoJob=41111;$undoScript='Synthetic prior undo';
                repair_test_seed_unknown_job($p,$undoJob,3,$undoScript,10000);
                $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,subject_id,session_id,script_sha256,expires_at,delivered_at)
                    VALUES(1,3,1,?,?,'synthetic-undo','rollback',?,?,?,UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()-INTERVAL 3 HOUR)")
                    ->execute([$w['customer_id'],$undoJob,$originalRun,$oldSid,hash('sha256',$undoScript)]);
                $p->prepare("UPDATE westy_repair_attempts SET rollback_job_id=?,rollback_state='unavailable' WHERE tenant_id=1 AND automation_run_id=?")->execute([$undoJob,$originalRun]);
                check(denied(static fn()=>westy_continuation_history($p,$w)),'an unsettled undo holds a completed repair');
                $p->prepare("UPDATE repair_executions SET delivered_at=NULL,refused_at=UTC_TIMESTAMP()-INTERVAL 2 HOUR WHERE tenant_id=1 AND job_id=?")->execute([$undoJob]);
                $p->prepare("UPDATE jobs SET picked_at=NULL WHERE agent_id=3 AND id=?")->execute([$undoJob]);
                check(count(westy_continuation_history($p,$w)['executions'])===2,'the bound refused and never dispatched undo is covered by the history');
                $p->prepare("UPDATE repair_executions SET delivered_at=UTC_TIMESTAMP()-INTERVAL 3 HOUR,refused_at=NULL WHERE tenant_id=1 AND job_id=?")->execute([$undoJob]);
                $p->prepare("UPDATE jobs SET status='done',exit_code=0,picked_at=UTC_TIMESTAMP()-INTERVAL 3 HOUR,finished_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE agent_id=3 AND id=?")->execute([$undoJob]);
                check(count(westy_continuation_history($p,$w)['executions'])===2,'the bound terminal undo is covered by the history');
            }
        }finally{$p->rollBack();}
    }
    foreach(['picked job','delivered receipt','unexpired own lease','changed job material','changed approval material','another consumed job',
        'another receipt customer','another automation','bound native action','expired foreign native binding'] as $fault){
        $p->beginTransaction();
        try{$repairDispositionChanges[$fault]();check(denied(static fn()=>westy_continuation_history($p,$w)),
            $fault.' cannot become a confirmed-unsent predecessor');}finally{$p->rollBack();}
    }
    $p->beginTransaction();
    try{$p->exec("UPDATE jobs SET output='Synthetic execution evidence' WHERE id=".$oldJob);
        check(denied(static fn()=>westy_continuation_history($p,$w)),'nonempty execution output excludes a successor');}finally{$p->rollBack();}
    check($originalRows()===$before,'all predecessor proof inverses restore the retained fixture');
    $readyChanges=[
        'Stop'=>static function()use($p):void{$state=westy_intake_state($p);westy_intake_update($p,$state['revision'],$state['after_alert_id'],true,1);},
        'actual staff Deny'=>static function()use($p):void{
            $p->exec("UPDATE users SET suite_subject='successor-staff' WHERE id=1");
            $p->exec("INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,tool_restrictions_json,updated_at)
                VALUES(1,1,'successor-staff','{\"execution_guard\":\"deny\"}',UTC_TIMESTAMP())");
        },
        'foreign live lease'=>static fn()=>$liveLease(2),
        'foreign native owner'=>static fn()=>$nativeOwner(2),
        'daily limit'=>static function()use($p):void{
            $count=$p->query("SELECT COUNT(*) FROM automation_runs WHERE automation_id=3 AND created_at>=UTC_DATE()")->fetchColumn();
            for($n=(int)$count;$n<2;$n++){
                $p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message)
                    VALUES(".(900+$n).",5,'disk_pct:C:','disk_pct','C:','critical','open',UTC_TIMESTAMP(),'Synthetic other historical run')");
                $p->exec('INSERT INTO automation_runs(automation_id,alert_id,agent_id) VALUES(3,'.(900+$n).',5)');
            }
        },
    ];
    foreach($readyChanges as $name=>$change){
        $p->beginTransaction();
        try{$change();$history=westy_continuation_history($p,$w);
            check(denied(static fn()=>westy_continuation_ready($p,$w,$history)),$name.' holds the successor before a grant can be consumed');
            check($originalRows()===$before,$name.' preserves the original attempt without a counter or timestamp refund');
        }finally{$p->rollBack();}
    }
    $continued=westy_continuation_step($p,$w['id'],$receiver);
    check($continued['state']==='active'&&$continued['session_id']!==$oldSid&&$continued['queue_id']!==$oldQueue['id']&&$server['resume_calls']===1,
        'fresh current assignee grant creates a distinct session and queue for the same case');
    $newSid=$continued['session_id'];$newQueue=westy_queue_get($p,$continued['queue_id']);$newItem=queue_item($newQueue);
    check($originalRows()===$before&&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,
        'grant and activation preserve B and create no endpoint command');
    $again=westy_continuation_step($p,$w['id'],$receiver);
    check($again['session_id']===$newSid&&$again['queue_id']===$newQueue['id']&&$server['resume_calls']===1,'repeated grant processing reuses the exact activation');
    westy_repair_step($p,westy_diag_session_get($p,1,$newSid));
    $fresh=$p->query('SELECT * FROM westy_queue_approvals WHERE session_id='.$newSid)->fetch();
    check($fresh&&$fresh['status']==='pending'&&(int)$fresh['id']!==(int)$approval['id']
        &&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,'successor requires fresh exact action approval without borrowing B approval');
    $unapproved=automation_dispatch_candidate(3,westy_workflow_alert($p,2001),$newSid);
    check(empty($unapproved['ok'])&&(int)$p->query('SELECT COUNT(*) FROM automation_runs')->fetchColumn()===1,
        'unapproved successor cannot leave a reserved run or command');
    westy_queue_decide($p,$newQueue['id'],1,'admin',(int)$fresh['id'],$fresh['script_sha256'],true);
    check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1,'fresh action approval itself still creates no job');
    // The dispatcher owns its transaction. A fixture-only final-binding failure
    // proves that its earlier run, job, receipt and approval writes all roll back.
    $p->exec("CREATE TRIGGER synthetic_successor_bind_failure BEFORE INSERT ON westy_repair_attempts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic final binding failure'");
    try{
        check(denied(static fn()=>westy_queue_approval_step($p,$newItem)),'the actual dispatcher reports a final-binding failure');
    }finally{$p->exec('DROP TRIGGER synthetic_successor_bind_failure');}
    check((int)$p->query('SELECT COUNT(*) FROM automation_runs')->fetchColumn()===1
        &&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===1&&$originalRows()===$before,
        'rollback removes the whole new run and job while preserving the consumed predecessor');
    westy_queue_approval_step($p,$newItem);
    $newRun=$p->query('SELECT * FROM automation_runs WHERE id<>'.$originalRun)->fetch();
    check($newRun&&(int)$newRun['predecessor_run_id']===$originalRun&&$newRun['attempt_key']===$server['accepted']['continuation_key']
        &&(int)$newRun['job_id']!==$oldJob&&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===2,
        'approved successor atomically appends one distinct run and job under the grant identity');
    $newJob=(int)$newRun['job_id'];$newWorkflow=westy_workflow_for_session($p,$newSid);
    $newAttempt=westy_repair_current_attempt($p,$newWorkflow);
    check($newAttempt&&(int)$newAttempt['automation_run_id']===(int)$newRun['id']&&$newAttempt['attempt_key']===$newRun['attempt_key']
        &&(int)$p->query('SELECT COUNT(*) FROM westy_repair_attempts')->fetchColumn()===2,'both immutable attempt identities remain recorded');
    $p->beginTransaction();
    try{
        $p->query('SELECT id FROM automation_runs WHERE id='.(int)$newRun['id'].' FOR UPDATE')->fetch();
        $other->exec('SET SESSION innodb_lock_wait_timeout=1');$conflict=null;
        try{$other->prepare('INSERT INTO automation_runs(automation_id,alert_id,agent_id,attempt_key,predecessor_run_id) VALUES(3,2001,3,?,?)')
            ->execute([$newRun['attempt_key'],$originalRun]);}catch(PDOException $e){$conflict=(int)($e->errorInfo[1]??0);}
        check(in_array($conflict,[1062,1205,1213],true),'a competing connection cannot insert a duplicate grant or predecessor reservation');
    }finally{$p->rollBack();}
    $repeated=automation_dispatch_candidate(3,westy_workflow_alert($p,2001),$newSid);
    check(!empty($repeated['ok'])&&(int)$repeated['job_id']===$newJob&&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===2,
        'dispatch retry reconciles only its own new attempt without minting another');
    $deliveryChanges=[
        'changed successor run identity'=>static fn()=>$p->prepare('UPDATE automation_runs SET attempt_key=? WHERE id=?')->execute([westy_workflow_uuid(),$newRun['id']]),
        'self-referencing successor parent'=>static fn()=>$p->prepare('UPDATE automation_runs SET predecessor_run_id=id WHERE id=?')->execute([$newRun['id']]),
        'erased successor lineage'=>static fn()=>$p->prepare("UPDATE automation_runs SET attempt_key='',predecessor_run_id=NULL,alert_id=999999 WHERE id=?")->execute([$newRun['id']]),
        'changed attempt identity'=>static fn()=>$p->prepare('UPDATE westy_repair_attempts SET attempt_key=? WHERE automation_run_id=?')->execute([westy_workflow_uuid(),$newRun['id']]),
        'changed predecessor approval'=>static fn()=>$p->exec("UPDATE westy_queue_approvals SET approval_fingerprint=REPEAT('0',64) WHERE job_id=".$oldJob),
        'new evidence of predecessor delivery'=>static fn()=>$p->exec('UPDATE repair_executions SET delivered_at=UTC_TIMESTAMP() WHERE job_id='.$oldJob),
        'changed predecessor customer'=>static fn()=>$p->exec("UPDATE repair_executions SET customer_id='22222222-2222-4222-8222-222222222222' WHERE job_id=".$oldJob),
        'predecessor in another tenant'=>static fn()=>$p->exec('UPDATE repair_executions SET tenant_id=2 WHERE job_id='.$oldJob),
        'predecessor in another automation'=>static fn()=>$p->exec('UPDATE automation_runs SET automation_id=2 WHERE id='.$originalRun),
        'predecessor on another device'=>static fn()=>$p->exec('UPDATE automation_runs SET agent_id=5 WHERE id='.$originalRun),
        'predecessor for another alert'=>static fn()=>$p->exec('UPDATE automation_runs SET alert_id=999999 WHERE id='.$originalRun),
        'changed predecessor session'=>static fn()=>$p->exec("UPDATE westy_diag_sessions SET report='Synthetic changed old report' WHERE id=".$oldSid),
        'changed predecessor queue'=>static fn()=>$p->prepare("UPDATE westy_alert_queues SET reason='changed' WHERE id=?")->execute([$oldQueue['id']]),
    ];
    foreach($deliveryChanges as $name=>$change){
        $p->beginTransaction();
        try{$change();check(!repair_execution_claim($p,$newJob,3),$name.' cannot pass the actual delivery authority');}
        finally{$p->rollBack();}
    }
    foreach(['Stop','actual staff Deny','foreign live lease','foreign native owner'] as $name){
        $p->beginTransaction();
        try{
            $readyChanges[$name]();
            check(!repair_execution_claim($p,$newJob,3)&&$originalRows()===$before,
                $name.' after reservation still prevents delivery and preserves B');
        }finally{$p->rollBack();}
    }
    $p->beginTransaction();
    try{
        $p->exec('UPDATE automations SET is_enabled=0 WHERE id=3');
        check(!repair_execution_claim($p,$newJob,3),'existing recipe-off containment refuses the new job on the schema-compatible runtime');
        $contained=westy_repair_reconcile($p,$newWorkflow);
        check($contained['state']==='failed'&&$originalRows()===$before
            &&(int)$p->query('SELECT COUNT(*) FROM westy_repair_attempts')->fetchColumn()===2,
            'containment reconciles only the new attempt and retains both identities and the whole predecessor');
    }finally{$p->rollBack();}
    $p->beginTransaction();
    try{
        check(westy_repair_reconcile($p,$newWorkflow)['state']==='dispatched','new monitoring selects only the successor and preserves consumed approval authority');
        check(repair_execution_claim($p,$newJob,3),'new approved successor passes the actual delivery authority');
        check($originalRows()===$before,'successor reconciliation and delivery cannot rewrite B history');
    }finally{$p->rollBack();}
    check($originalRows()===$before,'full normal continuation approval and dispatch preserve every original B record');
    $limits=$p->query('SELECT cooldown_min,max_per_day FROM automations WHERE id=3')->fetch();
    check((int)$limits['cooldown_min']===360&&(int)$limits['max_per_day']===2,'successor never changes configured cooldown or daily limits');

    // Exercise the actual authenticated service route in fresh request contexts.
    // Only the external Safeharbor status seam is synthetic; includes, approval,
    // lineage, job claim and receipt delivery are the application's real code.
    $p->exec('ALTER TABLE agents ADD auth_token_hash CHAR(64) NULL');$httpToken=str_repeat('7',64);
    $p->prepare('UPDATE agents SET auth_token_hash=? WHERE id=3')->execute([hash('sha256',$httpToken)]);
    mkdir($root.'/public/api',0700,true);copy(__DIR__.'/../public/api/jobs.php',$root.'/public/api/jobs.php');
    $GLOBALS['CONFIG']['force_https']=false;
    file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
    file_put_contents($root.'/successor-http-status.json',json_encode(westy_continuation_status($newWorkflow,$receiver),JSON_THROW_ON_ERROR));
    $httpWorkflow=file_get_contents($root.'/lib/westy_workflow.php');
    $httpWorkflow=str_replace('return repair_test_receiver($body);','return fixture_successor_http_status($body);',$httpWorkflow);
    $httpWorkflow.=<<<'PHP'

function fixture_successor_http_status(string $body):array{
    $request=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    if($request['action']!=='status')return ['ok'=>false];
    $status=json_decode((string)file_get_contents(__DIR__.'/../successor-http-status.json'),true,32,JSON_THROW_ON_ERROR);
    return array_replace($status,array_intersect_key($request,array_flip(['action','event_key','workflow_key','tenant_slug','customer_id','alert_key'])));
}

PHP;
    file_put_contents($root.'/lib/westy_workflow.php',$httpWorkflow);
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    if($socket===false)throw new RuntimeException('Synthetic HTTP port unavailable');
    $address=stream_socket_get_name($socket,false);fclose($socket);
    $httpServer=proc_open([PHP_BINARY,'-S',$address,'-t',$root.'/public'],
        [0=>['pipe','r'],1=>['file',$root.'/successor-http.stdout','a'],2=>['file',$root.'/successor-http.stderr','a']],$httpPipes);
    if(!is_resource($httpServer))throw new RuntimeException('Synthetic HTTP server unavailable');
    fclose($httpPipes[0]);
    $httpPoll=static function(string $credential)use($address):array{
        $curl=curl_init('http://'.$address.'/api/jobs.php');
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>1,CURLOPT_TIMEOUT=>5,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$credential]]);
        $raw=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
        return ['status'=>$status,'body'=>is_string($raw)?json_decode($raw,true):null];
    };
    try{
        for($n=0;$n<50;$n++){$reply=$httpPoll(str_repeat('8',64));if($reply['status']!==0)break;usleep(20000);}
        check($reply['status']===401,'cold successor HTTP route rejects a foreign credential');
        $reply=$httpPoll($httpToken);
        check($reply['status']===200&&($reply['body']['job']['id']??null)===$newJob,
            'cold authenticated HTTP route delivers the exact successor through its real include chain: '.json_encode($reply));
        check($p->query('SELECT status FROM jobs WHERE id='.$newJob)->fetchColumn()==='running'
            &&$p->query('SELECT delivered_at FROM repair_executions WHERE job_id='.$newJob)->fetchColumn()!==null,
            'cold service delivery records only the new job and receipt');
        $reply=$httpPoll($httpToken);
        check($reply['status']===200&&($reply['body']['job']??null)===null&&$originalRows()===$before,
            'another cold poll cannot replay the successor or change its predecessor');
    }finally{proc_terminate($httpServer);proc_close($httpServer);}

    // The real composite-key schema retains B while the current approved successor supplies capacity evidence.
    mp_test_execute_sql_file($p,mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'));
    $p->exec("ALTER TABLE agents ADD agent_uid VARCHAR(36) DEFAULT '77777777-7777-4777-8777-777777777777',ADD target_version VARCHAR(32) NULL,ADD update_held INT DEFAULT 0");
    $primary=$p->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='westy_repair_attempts' AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    check($primary===['workflow_id','attempt_key']&&westy_repair_continuation_schema($p)['state']==='complete','capacity regression uses the actual complete composite-key repair schema');
    $historyBefore=[$originalRows(),$p->query('SELECT * FROM automation_run_outcomes WHERE automation_run_id='.$originalRun)->fetch()];
    $stamp=time();$finished=gmdate('Y-m-d H:i:s',$stamp-1100);$latest=gmdate('Y-m-d H:i:s',$stamp-5);
    $p->prepare("UPDATE jobs SET status='done',exit_code=0,finished_at=?,output='Synthetic successful bounded cleanup result.' WHERE id=?")->execute([$finished,$newJob]);
    $p->prepare('UPDATE repair_executions SET delivered_at=? WHERE job_id=?')->execute([gmdate('Y-m-d H:i:s',$stamp-1150),$newJob]);
    $p->prepare("UPDATE automation_run_outcomes SET outcome_state='not_healed',reason_code='alert_still_open',created_at=?,job_terminal_at=?,verification_due_at=?,evidence_observed_at=?,terminal_at=UTC_TIMESTAMP() WHERE automation_run_id=?")
        ->execute([gmdate('Y-m-d H:i:s',$stamp-1200),$finished,gmdate('Y-m-d H:i:s',$stamp-200),$latest,$newRun['id']]);
    $p->exec("UPDATE alerts SET compare_op='gt',threshold=85 WHERE id=2001");
    $p->prepare("INSERT INTO alert_state(agent_id,rule_key,last_val,breach_level,last_eval_at) VALUES(3,'disk_pct:C:',93,'critical',?) ON DUPLICATE KEY UPDATE last_val=93,breach_level='critical',last_eval_at=VALUES(last_eval_at)")->execute([$latest]);
    repair_observation_record($p,3,'disk_pct:C:','critical',93,gmdate('Y-m-d H:i:s',$stamp-75));repair_observation_record($p,3,'disk_pct:C:','critical',93,$latest);
    $measurement=['facts'=>[['drive'=>'C:','total_bytes'=>100000000000,'free_bytes'=>7000000000]],'measured_at'=>gmdate('Y-m-d\TH:i:s\Z',$stamp-5)];
    $proof=mp_hw_capacity_after_repair($p,$newWorkflow,$measurement);
    $generation=(int)$p->query('SELECT generation FROM repair_executions WHERE job_id='.$newJob)->fetchColumn();
    check($proof!==null&&$proof['automation_run_id']===(int)$newRun['id']&&$proof['execution_generation']===$generation
        &&$proof['attempt_key']===$newRun['attempt_key']&&$proof['session_id']===$newSid,
        'automatic capacity selects the exact current successor despite its retained failed unsent predecessor');
    check((int)$p->query('SELECT COUNT(*) FROM westy_repair_attempts')->fetchColumn()===2
        &&[$originalRows(),$p->query('SELECT * FROM automation_run_outcomes WHERE automation_run_id='.$originalRun)->fetch()]===$historyBefore,
        'current capacity evidence neither consumes nor rewrites any retained predecessor job receipt attempt or outcome');
    $p->beginTransaction();
    try{
        $p->exec('UPDATE jobs SET exit_code=1 WHERE id='.$newJob);
        check(mp_hw_capacity_after_repair($p,$newWorkflow,$measurement)===null,'failed current attempt cannot borrow capacity evidence from retained history');
    }finally{$p->rollBack();}
    echo 'CAPACITY_CURRENT_ATTEMPT_SCHEMA '.json_encode(['primary'=>$primary,'retained_run'=>$originalRun,'current_run'=>(int)$newRun['id'],
        'attempt_key'=>$proof['attempt_key'],'session_id'=>$newSid,'generation'=>$generation,'retained_history_unchanged'=>true],JSON_THROW_ON_ERROR)."\n";
}finally{diag_unlock($p,$lock);unset($GLOBALS['continuation_receiver']);}
echo "$pass explicit unsent repair continuation checks passed\n";
