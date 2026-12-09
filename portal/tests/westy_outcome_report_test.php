<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
require_once __DIR__.'/../lib/westy_outcome_report.php';
function tenant_require():int{return 1;}
function tenant_query(PDO $p,string $sql,array $args):PDOStatement{$s=$p->prepare($sql);$s->execute($args);return $s;}
function funnel_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$p=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$p->exec("CREATE TABLE westy_alert_queues(id INTEGER,tenant_id INTEGER,created_at TEXT);
    CREATE TABLE westy_alert_queue_items(id INTEGER,queue_id INTEGER,tenant_id INTEGER,alert_id INTEGER,agent_id INTEGER,client_id INTEGER,session_id INTEGER,rule_key TEXT,status TEXT,reason TEXT);
    CREATE TABLE westy_diag_sessions(id INTEGER,tenant_id INTEGER,agent_id INTEGER,workflow_key TEXT);
    CREATE TABLE westy_diag_probes(id INTEGER,session_id INTEGER,job_id INTEGER,terminal_review_json TEXT);
    CREATE TABLE westy_queue_approvals(tenant_id INTEGER,item_id INTEGER,session_id INTEGER,kind TEXT,status TEXT);
    CREATE TABLE agents(id INTEGER,tenant_id INTEGER,client_id INTEGER,site_id INTEGER,group_id INTEGER,is_archived INTEGER);
    CREATE TABLE alerts(id INTEGER,agent_id INTEGER,severity TEXT);
    CREATE TABLE automations(id INTEGER,tenant_id INTEGER,script_id INTEGER,is_enabled INTEGER,scope_type TEXT,scope_id INTEGER,match_rule TEXT,match_severity TEXT);
    CREATE TABLE scripts(id INTEGER,tenant_id INTEGER,catalog_key TEXT);
    CREATE TABLE automation_v2_policies(automation_id INTEGER,match_rule_key TEXT);
    CREATE TABLE westy_repair_attempts(tenant_id INTEGER,workflow_id TEXT,automation_run_id INTEGER,state TEXT,prestate_state TEXT,prestate_json TEXT,prestate_sha256 TEXT);
    CREATE TABLE automation_runs(id INTEGER,alert_id INTEGER,agent_id INTEGER,job_id INTEGER);
    CREATE TABLE repair_executions(tenant_id INTEGER,agent_id INTEGER,session_id INTEGER,job_id INTEGER,owner_kind TEXT,subject_id INTEGER,delivered_at TEXT,refused_at TEXT);
    CREATE TABLE reported_jobs(id INTEGER,agent_id INTEGER,status TEXT,exit_code INTEGER,picked_at TEXT);
    CREATE VIEW jobs AS SELECT * FROM reported_jobs;
    CREATE TABLE audit_log(tenant_id INTEGER,agent_id INTEGER,action TEXT,detail TEXT,created_at TEXT);
    INSERT INTO westy_alert_queues VALUES(1,1,CURRENT_TIMESTAMP),(2,2,CURRENT_TIMESTAMP),(3,1,'2001-01-01');
    INSERT INTO agents VALUES(1,1,10,0,0,0),(2,2,20,0,0,0);
    INSERT INTO alerts VALUES(11,1,'critical'),(12,1,'critical'),(13,1,'critical');
    INSERT INTO westy_alert_queue_items VALUES(1,1,1,11,1,10,21,'mem','needs_human','execution_unknown'),
        (2,1,1,12,1,10,NULL,'mem','deferred','device_offline'),(3,1,1,13,1,10,22,'svc_running:SENSITIVE','verified','verified'),
        (4,2,2,11,2,20,23,'mem','verified','verified'),(5,3,1,11,1,10,NULL,'mem','deferred','device_busy'),
        (6,1,1,14,1,10,NULL,'SENSITIVE','seen','seen'),(7,1,1,15,1,10,NULL,'SENSITIVE','needs_human','SENSITIVE');
    INSERT INTO westy_diag_sessions VALUES(21,1,1,'11111111-1111-4111-8111-111111111111');
    INSERT INTO westy_queue_approvals VALUES(1,1,21,'recipe','expired'),(2,1,21,'recipe','expired');
    INSERT INTO automations VALUES(1,1,1,1,'client',10,'mem','any'),(2,2,2,1,'global',NULL,'mem','any');
    INSERT INTO scripts VALUES(1,1,'maint_memory_helper_restart'),(2,2,'maint_memory_helper_restart');
    INSERT INTO automation_v2_policies VALUES(1,'mem'),(2,'mem');
    INSERT INTO automation_runs VALUES(31,11,1,41);
    INSERT INTO reported_jobs VALUES(41,1,'error',1,CURRENT_TIMESTAMP),(42,1,'expired',NULL,CURRENT_TIMESTAMP);
    INSERT INTO repair_executions VALUES(1,1,21,41,'automation',1,CURRENT_TIMESTAMP,NULL),(1,1,21,42,'westy',51,CURRENT_TIMESTAMP,NULL);
    INSERT INTO audit_log VALUES(1,1,'westy_install_deferred','session=21 reason=outside_window',CURRENT_TIMESTAMP),
        (2,1,'westy_install_deferred','session=21 reason=outside_window',CURRENT_TIMESTAMP),
        (1,2,'westy_install_deferred','session=21 reason=outside_window',CURRENT_TIMESTAMP),
        (1,1,'westy_install_deferred','session=23 reason=outside_window',CURRENT_TIMESTAMP),
        (1,1,'westy_queue_tick_error','item=1 class=PDOException',CURRENT_TIMESTAMP),
        (2,1,'westy_queue_tick_error','item=1 class=PDOException',CURRENT_TIMESTAMP),
        (1,1,'westy_repair','workflow=11111111-1111-4111-8111-111111111111 alert=11 event=refused reason=approval_blocked',CURRENT_TIMESTAMP),
        (1,1,'westy_queue_tick_error','item=1 class=SENSITIVE',CURRENT_TIMESTAMP)");
$stage=westy_adaptive_stage('install_updates',3600,'synthetic',[['id'=>'12345678-1234-4234-8234-123456789abc','revision'=>1,'type'=>'Software']]);
$p->prepare('INSERT INTO westy_diag_probes VALUES(51,21,42,?)')->execute([json_encode(['version'=>3,'stage'=>$stage,'stage_sha256'=>endpoint_terminal_staff_stage_hash($stage)])]);
$facts=json_encode(['total_bytes'=>10000,'top_category'=>'none','helper'=>'none','helper_bytes'=>0,'action'=>'none','reason'=>'below_threshold']);
$p->prepare("INSERT INTO westy_repair_attempts VALUES(1,'11111111-1111-4111-8111-111111111111',31,'failed','captured',?,?)")->execute([$facts,hash('sha256',$facts)]);
$report=westy_outcome_funnel($p,1);
$expected=['install_deferred.outside_window'=>1,'admitted'=>2,'session_started'=>1,'deferred.device_offline'=>1,'recipe_available'=>1,'recipe_refused.approval_blocked'=>1,
    'recipe_enabled_now'=>2,'recipe_no_action.below_threshold'=>1,'approval_expired'=>1,'probe_unknown.install_updates'=>1,
    'tick_error.PDOException'=>1,'tick_error.other'=>1,'needs_human.execution_unknown'=>1];
foreach($expected as $key=>$count)funnel_check(($report['mem'][$key]??null)===$count,$key);
$p->exec('UPDATE automations SET scope_id=20 WHERE tenant_id=1 AND id=1');
$current=westy_outcome_funnel($p,1);
funnel_check(($current['mem']['recipe_no_enabled_match_now']??0)===2 && empty($current['mem']['recipe_enabled_now'])
    && $current['mem']['recipe_available']===1,'current configuration is independent of historical availability');
funnel_check(($report['svc_running']['verified']??0)===1 && ($report['other']['seen']??0)===1
    && ($report['other']['needs_human.other']??0)===1 && empty($report['mem']['verified']),'closed families and terminal outcomes');
funnel_check(!str_contains(json_encode($report),'SENSITIVE'),'no raw device or exception text');
foreach($report as $counts)foreach($counts as $count)funnel_check(is_int($count),'integer counts only');
$p->exec("INSERT INTO westy_alert_queue_items VALUES(8,1,1,16,1,10,NULL,'mem','seen','self_recovered')");
$cleared=westy_outcome_funnel($p,1)['mem'];
funnel_check($cleared['seen']===1 && $cleared['seen.self_recovered']===1 && empty($cleared['verified']),
    'self-recovery appears under seen without counting as a verified repair');
$p->exec("INSERT INTO westy_alert_queue_items VALUES(9,1,1,17,1,10,NULL,'mem','seen','self_recovered_handoff')");
$cleared=westy_outcome_funnel($p,1)['mem'];
funnel_check($cleared['seen']===2 && $cleared['seen.self_recovered']===1 && $cleared['seen.self_recovered_handoff']===1 && empty($cleared['verified']),
    'handed-off and working closures count separately under seen');
echo "Westy outcome funnel cases passed.\n";
