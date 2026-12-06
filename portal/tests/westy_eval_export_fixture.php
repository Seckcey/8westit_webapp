<?php
declare(strict_types=1);

/** Minimal projection of the production columns shared by both SQL engines. */
function eval_seed(PDO $p, int $now): array
{
    $definitions=[
        'tenants'=>'id INT,slug VARCHAR(64),status VARCHAR(16)',
        'agents'=>'id INT,tenant_id INT,os_name VARCHAR(80),hostname VARCHAR(80),client_id INT',
        'alerts'=>'id INT,agent_id INT,rule_key VARCHAR(120),message TEXT,severity VARCHAR(16),compare_op VARCHAR(8),threshold DOUBLE,trigger_value DOUBLE,status VARCHAR(16),opened_at DATETIME,resolved_at DATETIME',
        'westy_alert_queue_items'=>'id INT,tenant_id INT,queue_id VARCHAR(36),agent_id INT,alert_id INT,rule_key VARCHAR(120),status VARCHAR(24),reason VARCHAR(64),started_at DATETIME,finished_at DATETIME',
        'westy_automatic_queue_origins'=>'queue_id VARCHAR(36),tenant_id INT',
        'westy_alert_workflows'=>'id VARCHAR(36),tenant_id INT,alert_id INT,agent_id INT,remote_state VARCHAR(24),qa_state VARCHAR(24)',
        'westy_repair_attempts'=>'tenant_id INT,workflow_id VARCHAR(36),automation_run_id INT,state VARCHAR(24),reason VARCHAR(64),rollback_state VARCHAR(24),prestate_json TEXT,created_at DATETIME',
        'automation_runs'=>'id INT,agent_id INT,alert_id INT',
        'automation_run_outcomes'=>'automation_run_id INT,outcome_state VARCHAR(32),trigger_rule_key VARCHAR(120)',
        'westy_case_log_entries'=>'tenant_id INT,case_id VARCHAR(36),seq INT,cause_code VARCHAR(64)',
        'westy_diag_sessions'=>'tenant_id INT,id INT,workflow_key VARCHAR(36),agent_id INT',
        'westy_diag_probes'=>'id INT,session_id INT,job_id INT,terminal_review_json TEXT',
        'repair_executions'=>'generation INT,tenant_id INT,agent_id INT,session_id INT,job_id INT,owner_kind VARCHAR(20),subject_id INT,script_sha256 VARCHAR(64),delivered_at DATETIME,refused_at DATETIME',
        'audit_log'=>'id INT,tenant_id INT,agent_id INT,action VARCHAR(64),detail VARCHAR(512),created_at DATETIME',
    ];
    foreach ($definitions as $table=>$columns) $p->exec("CREATE TABLE $table ($columns)");
    // The report sees a read-only, expired synthetic job. No command is minted in this fixture.
    $p->exec("CREATE VIEW jobs AS SELECT 41 AS id,7 AS agent_id,'expired' AS status,NULL AS exit_code,CURRENT_TIMESTAMP AS picked_at");
    $wf='12345678-1234-4234-8234-123456789abc';
    $opened=gmdate('Y-m-d H:i:s',$now-3600);
    $p->exec("INSERT INTO tenants VALUES(1,'8west','active'),(2,'fixture','active'),(3,'empty','active')");
    $p->exec("INSERT INTO agents VALUES(7,1,'Windows 11 SENSITIVE','SENSITIVE',10),(8,2,'Linux SENSITIVE','SENSITIVE',20)");
    $p->exec("INSERT INTO westy_alert_queue_items VALUES(31,1,'q',7,11,'cpu','deferred','device_offline',NULL,NULL),
            (32,1,'q',7,11,'cpu','needs_human','SENSITIVE',NULL,NULL),(33,2,'q',8,11,'mem','seen','seen',NULL,NULL)");
    $p->exec("INSERT INTO westy_automatic_queue_origins VALUES('q',2)");
    $p->exec("INSERT INTO westy_diag_probes VALUES(52,51,41,NULL)");
    $p->exec("INSERT INTO audit_log VALUES(1,1,7,'westy_queue_tick_error','item=32 class=SENSITIVE',CURRENT_TIMESTAMP),
            (2,2,8,'westy_queue_tick_error','item=32 class=SENSITIVE',CURRENT_TIMESTAMP)");
    $p->prepare('INSERT INTO alerts VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([11,7,'svc_running:SENSITIVE','SENSITIVE','critical','gt',80,90,'open',$opened,null]);
    $p->prepare('INSERT INTO alerts VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([11,8,'mem','SENSITIVE','warning','gt',70,85,'open',$opened,null]);
    $p->prepare('INSERT INTO alerts VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([12,7,'offline','SENSITIVE','warning','eq',1,1,'open',gmdate('Y-m-d H:i:s',$now-91*86400),null]);
    $p->prepare('INSERT INTO westy_alert_workflows VALUES(?,1,11,7,?,?)')->execute([$wf,'needs_human','pending']);
    $p->prepare('INSERT INTO westy_case_log_entries VALUES(?, ?, ?, ?)')->execute([1,$wf,1,'SENSITIVE']);
    $p->prepare('INSERT INTO westy_case_log_entries VALUES(?, ?, ?, ?)')->execute([2,$wf,2,'service_stopped']);
    $p->prepare('INSERT INTO westy_repair_attempts VALUES(1,?,20,?,?,?,?,?)')->execute([$wf,'failed','SENSITIVE',null,'{"reason":"SENSITIVE","total_cpu_pct":91,"note":"SENSITIVE"}',$opened]);
    $p->exec('INSERT INTO automation_runs VALUES(20,7,11)');
    $p->exec("INSERT INTO automation_run_outcomes VALUES(20,'not_healed','cpu')");
    $p->prepare('INSERT INTO westy_diag_sessions VALUES(1,51,?,7)')->execute([$wf]);
    $sha=str_repeat('a',64);
    $p->prepare("INSERT INTO repair_executions VALUES(21,1,7,51,41,'westy',52,?,?,NULL)")->execute([$sha,$opened]);
    $p->prepare("INSERT INTO audit_log VALUES(3,1,7,'repair_auto_settled',?,?)")->execute(["job=41 generation=21 sha=$sha outcome=ended_unknown basis=reboot_proven",$opened]);
    $audit=$p->prepare('INSERT INTO audit_log VALUES(?,1,7,?,?,?)');
    $id=4;
    foreach ([['session_id'=>51],['session_id'=>52,'retry_source'=>'system']] as $activation) {
        $key=westy_workflow_uuid();
        $prefix="v1|$wf|$key|activated|";
        $raw=json_encode(['tenant_id'=>1,'workflow_key'=>$wf,'continuation_key'=>$key,'phase'=>'activated','data'=>$activation],JSON_THROW_ON_ERROR);
        $chunks=str_split(base64_encode($raw),300);
        foreach ($chunks as $n=>$piece) $audit->execute([$id++,'westy_continue_data',$prefix.($n+1).'/'.count($chunks).'|'.$piece,$opened]);
        $audit->execute([$id++,'westy_continue_record',$prefix.hash('sha256',$raw).'|'.count($chunks),$opened]);
    }
    return [...array_keys($definitions),'jobs'];
}
