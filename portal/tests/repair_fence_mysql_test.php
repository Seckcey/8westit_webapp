<?php
/** Exercise device admission and release against the historical session-94 fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$groups = ['admission','sessions','schedules','legacy','rollouts'];
// The production preflight travels separately from the repository. Exercise it whenever the lab kit includes it.
$probeFile=dirname(__DIR__,2).'/ops-staging/fence_count_probe.php';
if (is_file($probeFile)) $groups[]='probe';
$group = $argv[1] ?? null;
if ($group === null) {
    // Each scenario owns a disposable database, including its legacy schema and synthetic manifest.
    foreach ($groups as $scenario) {
        $child = proc_open([PHP_BINARY, __FILE__, $scenario], [STDIN, STDOUT, STDERR], $pipes);
        if (!is_resource($child) || proc_close($child) !== 0) throw new RuntimeException("Fence fixture failed: $scenario");
    }
    exit(0);
}
if (!in_array($group, $groups, true)) exit(2);
define('WESTY_SETTLEMENT_TEST_FIXTURE', true);
require __DIR__.'/westy_intake_fence_mysql_test.php';
require_once $root.'/lib/repair_settlement.php';
require_once $root.'/lib/repair_reconciliation.php';
require_once $root.'/lib/manual_admin_commands.php';
require_once __DIR__.'/repair_fence_fixture.php';
$p->exec('CREATE TABLE agent_metrics_latest(agent_id INT PRIMARY KEY,uptime_secs BIGINT,sampled_at DATETIME)');
$p->exec("ALTER TABLE users ADD suite_subject VARCHAR(64) NULL");
$p->exec("UPDATE users SET suite_subject='fence-staff' WHERE tenant_id=1 AND id=1");
$GLOBALS['CONFIG']['repair_execution']['scope']='all';
$GLOBALS['CONFIG']['westy_workflow']['agent_ids'][]=13;
$GLOBALS['CONFIG']['westy_workflow']['customer_ids'][]=$owner;
$GLOBALS['CONFIG']['ai']['rate_limit']=1000000;
$p->exec("UPDATE agents SET capabilities_json='[\"powershell_jobs\",\"action_patch_install\"]',agent_version='1.26.24',
    last_seen_at=UTC_TIMESTAMP(),presence='online' WHERE tenant_id=1 AND id IN (3,13)");
fence_seed_closeout($p,$root,$customer);

function fence_transaction(PDO $pdo, callable $test): mixed
{
    $pdo->beginTransaction();
    try { return $test(); }
    finally { $pdo->rollBack(); }
}

check(denied(static fn()=>repair_execution_expired_hold($p,13)), 'a locking hold read requires a transaction');
$expected = ['job_id'=>30964,'since'=>$day.'19:14:00','receipt'=>true,'restart_releases'=>true];
check(fence_transaction($p, static fn()=>repair_execution_expired_hold($p,13)) === $expected,
    'the oldest delivered unknown carries its finish time and closed receipt');
check(repair_execution_expired_hold($p,13,null,null,false) === $expected && !$p->inTransaction(),
    'the display read agrees and releases its snapshot');
check(repair_execution_expired_hold($p,13,94,null,false) === null
    && repair_execution_expired_hold($p,13,95,null,false) === $expected, 'only its own case skips the receipt');
check(repair_execution_expired_hold($p,13,null,30964,false) === null, 'claim may exclude its own job');

if ($group === 'admission') {
    fence_queue_policy($p);
    fence_transaction($p,static function () use ($p,$queue): void {
        $p->exec("UPDATE westy_diag_sessions SET status='active',closed_at=NULL WHERE id=94");
        $p->exec("UPDATE westy_alert_queue_items SET status='active',finished_at=NULL WHERE id=114");
        intake_sql($p,"UPDATE westy_alert_queues SET status='running',active_tenant=1,active_item_id=114 WHERE id=?",[$queue]);
        $review=['decision'=>'ordinary','reason'=>'Synthetic reviewed install','review_available'=>true,'review_sha256'=>hash('sha256','94')];
        intake_sql($p,'UPDATE endpoint_shell_actions SET request_key=?,terminal_json=? WHERE job_id=30964',
            [substr(hash('sha256','staff-probe:117'),0,32),fence_native_meta($review)]);
        check(westy_adaptive_unknown_continuation($p,westy_queue_item_for_session($p,94)),
            'session 94 can continue its own unknown install while its queue item is active');
    });
    $notice = repair_execution_hold_notice($p,13);
    check($notice === ['text'=>REPAIR_EXECUTION_HELD_TEXT,'job_id'=>30964,'since'=>$day.'19:14:00',
        'path'=>'Automatic and scheduled work is paused on this computer. To release it, restart the computer. Milepost confirms the restart and releases it within a few minutes. You can still run a command yourself. A read-only check also releases by itself 24 hours after expiry.'],
        'closed Westy case shows restart and read-only deadline');
    check(repair_execution_hold_notice($p,3)['path'] === 'Automatic and scheduled work is paused on this computer. This older command has no automatic release. An administrator must review it.',
        'the older unreceipted delivery requires administrator review');
    fence_transaction($p,static function () use ($p): void {
        $p->exec("UPDATE westy_diag_sessions SET closed_at=NULL,status='active' WHERE id=94");
        check(repair_execution_hold_notice($p,13)['path'] === 'Automatic and scheduled work is paused on this computer until its open Westy case is finished or handed off.',
            'an open case has its own release instructions');
        $p->exec("UPDATE repair_executions SET session_id=NULL,owner_kind='operator' WHERE job_id=30964");
        check(!str_contains(repair_execution_hold_notice($p,13)['path'],'24 hours'),'an operator receipt has no read-only deadline');
    });
    fence_transaction($p,static function () use ($p): void {
        $p->exec('UPDATE jobs SET picked_at=NULL WHERE id=30964');
        check(repair_execution_expired_hold($p,13)['job_id'] === 30964,'a delivery receipt holds even without pickup');
        $p->exec('UPDATE repair_executions SET delivered_at=NULL WHERE job_id=30964');
        check(repair_execution_expired_hold($p,13) === null,'an undelivered expiry does not hold');
    });
    fence_transaction($p,static function () use ($p,$day): void {
        repair_test_seed_unknown_job($p,43010,13,'Synthetic console observation');
        intake_sql($p,"UPDATE jobs SET job_type='cmd',picked_at=?,finished_at=? WHERE id=43010",[$day.'19:00:00',$day.'19:01:00']);
        check(repair_execution_expired_hold($p,13,94)['job_id']===43010,'the oldest holding command can be an unreceipted cmd from outside the case');
        check(repair_execution_expired_hold($p,13,null,43010)['job_id']===30964,'excluding one command still finds the next holding delivery');
    });
    fence_transaction($p,static function () use ($p): void {
        $p->exec("UPDATE endpoint_shell_actions SET state='cancelled' WHERE job_id=30964");
        $p->exec("INSERT INTO desktop_interactive_events(tenant_id,client_id,agent_id,session_id,action_id,event,details_json,created_at)
            SELECT tenant_id,client_id,agent_id,session_id,action_id,'terminal_start_unacknowledged',
            JSON_OBJECT('outcome','not started','state','cancelled','job_id',job_id,'generation',CAST(execution_generation AS CHAR)),UTC_TIMESTAMP()
            FROM endpoint_shell_actions WHERE job_id=30964");
        check(repair_execution_not_started($p,13,30964) && repair_execution_hold_notice($p,13) === null,
            'a bound zero-frame receipt releases a picked-up command');
    });
    fence_transaction($p,static function () use ($p): void {
        $p->exec('UPDATE agents SET tenant_id=2 WHERE id=13');
        $p->exec('UPDATE repair_executions SET tenant_id=2 WHERE agent_id=13');
        check(repair_execution_hold_notice($p,13) === null && repair_execution_expired_hold($p,1) === null,
            'even a direct lookup cannot expose a foreign device or its holding job');
    });
    fence_transaction($p,static function () use ($p): void {
        intake_sql($p,"INSERT INTO westy_diag_sessions(tenant_id,agent_id,user_id,status) VALUES(1,13,1,'active')");
        $sid=(int)$p->lastInsertId();
        $actor=['tenant_id'=>1,'client_id'=>6,'subject'=>'fence-staff'];
        repair_execution_staff_session_idle($p,13,$sid);
        manual_admin_command_assert_idle($p,13,1);
        repair_execution_assert_idle($p,13,false,null,null,$actor);
        fence_guard($p,6,'deny');
        try { repair_execution_staff_session_idle($p,13,$sid); $staff=null; }
        catch (RepairExecutionStaffRefused $e) { $staff=$e->getMessage(); }
        try { manual_admin_command_assert_idle($p,13,1); $manual=null; }
        catch (MpManualCommandRefused $e) { $manual=$e->reason; }
        try { repair_execution_assert_idle($p,13,false,null,null,$actor); $customer=null; }
        catch (RuntimeException $e) { $customer=$e->getMessage(); }
        check($staff === 'Execution guard Deny requires reconciliation' && $manual === 'execution_unresolved'
            && $customer === 'Device execution requires reconciliation','attended staff, manual admin and customer retain their Deny reasons');
        fence_guard($p,6,'allow');
        $jid=mp_job_insert($p,13,1,'powershell','Synthetic attended check',['execution'=>['kind'=>'operator','subject_id'=>1]]);
        foreach (['queued','running','done'] as $state) {
            intake_sql($p,'UPDATE jobs SET status=?,exit_code=? WHERE id=?',[$state,$state==='done'?0:null,$jid]);
            $candidates=array_map('intval',array_column(repair_settlement_candidates($p),'job_id'));
            check(in_array(30964,$candidates,true) === ($state==='done'),"attended job $state has the expected effect on settlement");
        }
    });
    // New alerts can start a queue even though the historical alert already has its own workflow.
    foreach ([13,3] as $aid) {
        intake_sql($p,"INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message,compare_op,threshold)
            VALUES(?,?,'cpu','cpu','','critical','open',UTC_TIMESTAMP(),'Synthetic observation','gt',85)",[5000+$aid,$aid]);
    }
    fence_each_release($p,static function (int $aid,bool $free) use ($p): void {
        $alert=5000+$aid;
        fence_transaction($p,static function () use ($p,$aid,$alert,$free): void {
            $context=westy_queue_alert($p,$alert);
            $w=['agent_id'=>$aid,'alert_id'=>$alert,'customer_id'=>$context['alert']['suite_customer_id'],'tenant_slug'=>'8west'];
            $h=['session'=>['user_id'=>1],'client_id'=>(int)$context['agent']['client_id'],'rule_key'=>'cpu','rule_sha256'=>westy_queue_rule_hash($context)];
            try { $ready=westy_continuation_ready($p,$w,$h); $reason=null; }
            catch (RuntimeException $e) { $ready=null; $reason=$e->getMessage(); }
            check($free ? isset($ready['context']) : $reason==='continuation_device_busy',"continuation admission on $aid: ".($reason??'ready'));
            $q=westy_queue_start($p,1,[$alert],westy_workflow_uuid());
            $sessions=(int)$p->query('SELECT COUNT(*) FROM westy_diag_sessions')->fetchColumn();
            westy_queue_tick_scoped($p);
            $i=queue_item($q);
            check($free ? ($i['status']==='active' && (int)$i['session_id']>0)
                : ($i['status']==='deferred' && $i['reason']==='device_busy' && $i['session_id']===null
                && (int)$p->query('SELECT COUNT(*) FROM westy_diag_sessions')->fetchColumn()===$sessions),
                "queue dispatch on $aid: ".$i['reason']);
        });
        fence_transaction($p,static function () use ($p,$aid,$alert,$free): void {
            $q=westy_queue_start($p,1,[$alert],westy_workflow_uuid());
            $i=queue_item($q);
            intake_sql($p,"UPDATE westy_alert_queue_items SET status='deferred',reason='device_busy',finished_at=UTC_TIMESTAMP() WHERE id=?",[$i['id']]);
            intake_sql($p,"UPDATE westy_alert_queues SET status='completed',reason='complete',active_tenant=NULL WHERE id=?",[$q['id']]);
            intake_sql($p,'INSERT INTO westy_automatic_queue_origins(tenant_id,queue_id,policy_revision,created_at)
                VALUES(1,?,1,UTC_TIMESTAMP())',[$q['id']]);
            check(westy_automatic_queue_predecessor($p,westy_queue_alert($p,$alert),1) === ($free?(int)$i['id']:false),
                "automatic predecessor observes release on $aid");
        });
        fence_transaction($p,static fn()=>fence_adaptive_case($p,$aid,$alert,$free));
    });
}

if ($group === 'sessions') {
    fence_queue_policy($p);
    $GLOBALS['CONFIG']['westy_repairs']['enabled']=true;
    // These scenarios exercise polling receipts. The historical native install keeps its original route.
    $p->exec("UPDATE agents SET agent_version='1.24.0' WHERE id IN (3,13)");
    $p->exec("UPDATE policy_assignments SET scope_type='global',scope_id=NULL WHERE id=1");
    fence_each_release($p,static function (int $aid,bool $free) use ($p): void {
        $GLOBALS['remote']='working';
        $alert=6000+$aid+($free?100:0);
        intake_sql($p,"INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message)
            VALUES(?,?,'svc_running:Spooler','svc_running','Spooler','critical','open',UTC_TIMESTAMP(),'Synthetic spooler alert')",[$alert,$aid]);
        $context=westy_queue_alert($p,$alert);
        $sid=westy_diag_session_create($p,1,1,$aid,'Synthetic case already in progress','auto');
        $wid=westy_workflow_uuid();
        intake_sql($p,'UPDATE westy_diag_sessions SET workflow_key=? WHERE id=?',[$wid,$sid]);
        intake_sql($p,"INSERT INTO westy_alert_workflows(id,tenant_id,agent_id,session_id,alert_id,tenant_slug,customer_id,remote_state,ticket_id,remote_version)
            VALUES(?,1,?,?,?,'8west',?,'working',10,1)",[$wid,$aid,$sid,$alert,$context['alert']['suite_customer_id']]);
        $qid=westy_workflow_uuid();
        intake_sql($p,"INSERT INTO westy_alert_queues(id,tenant_id,user_id,request_key,selection_sha256,active_tenant)
            VALUES(?,1,1,?,?,1)",[$qid,westy_workflow_uuid(),hash('sha256',(string)$alert)]);
        intake_sql($p,"INSERT INTO westy_alert_queue_items(tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,rule_key,
            device_name,alert_message,status,session_id,started_at) VALUES(1,?,1,?,?,?,?,?,'Test computer','Synthetic alert','active',?,UTC_TIMESTAMP())",
            [$qid,$alert,$aid,$context['agent']['client_id'],$context['alert']['suite_customer_id'],$context['alert']['rule_key'],$sid]);
        $iid=(int)$p->lastInsertId();
        intake_sql($p,'UPDATE westy_alert_queues SET active_item_id=? WHERE id=?',[$iid,$qid]);

        fence_transaction($p,static function () use ($p,$aid,$sid,$free): void {
            $script=westy_workflow_checks()['storage'];
            $probe=westy_diag_probe_add($p,$sid,1,'Synthetic check','Test polling receipt',$script,'read_only','auto');
            $opts=['execution'=>['kind'=>'westy','subject_id'=>(int)$probe['id'],'session_id'=>$sid,'probe_id'=>(int)$probe['id']]];
            $mint=static fn()=>mp_job_insert($p,$aid,1,'powershell',$script,$opts);
            if (!$free) {
                try { $mint(); $reason=null; } catch (RepairExecutionStaffRefused $e) { $reason=$e->getMessage(); }
                check($reason === REPAIR_EXECUTION_HELD_TEXT,'an unattended mint refuses at the device fence');
            }
            // Seed a genuine previously queued job. Bring the older UNKNOWN into view only after its reservation.
            $prior=$aid===13?30964:41001;
            if (!$free) intake_sql($p,"UPDATE jobs SET status='done',exit_code=0 WHERE id=?",[$prior]);
            $jid=$mint();
            if (!$free) intake_sql($p,"UPDATE jobs SET status='expired',exit_code=NULL WHERE id=?",[$prior]);
            check(repair_execution_claim($p,$jid,$aid) === $free,"claim rechecks the fence on $aid");
            $r=intake_sql($p,'SELECT refused_at,delivered_at FROM repair_executions WHERE tenant_id=1 AND agent_id=? AND job_id=?',[$aid,$jid])->fetch();
            check(($r['delivered_at']!==null)===$free && ($r['refused_at']!==null)===!$free,'delivery records the actual refusal or claim');
        });

        intake_sql($p,'UPDATE automations SET scope_id=? WHERE id=1',[$aid]);
        approve('automation',1);
        $script=script_get(1);
        $fp=fence_transaction($p,static fn()=>mp_locked_fingerprint('automation',mp_lock_row($p,'automations',1),$script));
        $card=westy_queue_propose($p,westy_queue_item_for_session($p,$sid),'recipe',1,$script['body'],'Synthetic reviewed recipe',$fp);
        intake_sql($p,"UPDATE westy_queue_approvals SET status='approved',decided_by=1,decided_at=UTC_TIMESTAMP() WHERE id=?",[$card['id']]);
        westy_diag_session_set_open($p,1,$sid,'active');
        $runs=(int)$p->query('SELECT COUNT(*) FROM automation_runs')->fetchColumn();
        $result=automation_dispatch_candidate(1,['id'=>$alert],$sid);
        check($free ? (!empty($result['ok']) && $result['reason']==='fired' && (int)$result['job_id']>0)
            : (empty($result['ok']) && $result['reason']==='safety_blocked'),"session automation on $aid: ".$result['reason']);
        check((int)$p->query('SELECT COUNT(*) FROM automation_runs')->fetchColumn() === $runs+(int)$free,'only an admitted automation reserves a run');
        if (!$free) {
            $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'Synthetic observation','explanation'=>'Read the device',
                'probe_script'=>westy_workflow_checks()['storage'],'done'=>false,'report'=>null]];
            $message=diag_advance($p,1,1,westy_diag_session_get($p,1,$sid),diag_load_agent($p,1,$aid),null);
            check(str_contains((string)$message,'refused the probe') && westy_diag_session_get($p,1,$sid)['status']==='error',
                'an unattended mint refusal closes the diagnostic session');
            for ($tick=0;$tick<4 && westy_queue_item_for_session($p,$sid)['status']==='active';++$tick) westy_queue_tick($p);
            check(westy_queue_item_for_session($p,$sid)['status']==='needs_human'
                && westy_workflow_for_session($p,$sid)['remote_state']==='needs_human','the refused case hands off through its original ticket contract');
        } else {
            queue_finish_job((int)$result['job_id']);
            westy_diag_session_close($p,1,$sid,'done','Synthetic result');
        }
        intake_sql($p,"UPDATE westy_alert_queues SET status='completed',active_item_id=NULL,active_tenant=NULL WHERE id=?",[$qid]);
    });
}

if ($group === 'schedules' || $group === 'legacy') {
    $p->exec('ALTER TABLE script_schedules RENAME COLUMN schedule_type TO recurrence,
        RENAME COLUMN time_of_day TO at_time, RENAME COLUMN days_of_week TO dow');
    mp_test_execute_sql_file($p,mp_test_migration('2026-07-29_phase6a_script_signal.sql'));
    $p->exec("INSERT INTO scripts(id,tenant_id,name,description,language,platform,body,risk_level)
        VALUES(2,1,'Fixture observation','Scheduled fixture','powershell','powershell','Write-Output 1','low')");
    approve('script',2);
    $p->exec("UPDATE script_schedules SET script_id=2,scope_type='device',scope_id=3 WHERE id=1");
    $dispatch=static fn():string=>fence_cron_result(fence_cron_start($root,'script_dispatch'));
    $links=static fn(int $aid):int=>(int)intake_sql($p,'SELECT COUNT(*) FROM script_dispatch_links WHERE agent_id=?',[$aid])->fetchColumn();
    $due=static fn(int $schedule):bool=>intake_sql($p,'SELECT last_run_at FROM script_schedules WHERE id=?',[$schedule])->fetchColumn()===null;
}

if ($group === 'schedules') {
    fence_queue_policy($p);
    $p->exec('UPDATE agents SET group_id=77 WHERE tenant_id=1 AND id IN (1,3,13)');
    $p->exec("UPDATE script_schedules SET scope_type='group',scope_id=77 WHERE id=1");
    $p->exec("INSERT INTO script_schedules(id,tenant_id,script_id,is_enabled,scope_type,scope_id,recurrence,interval_min)
        VALUES(2,1,2,1,'device',13,'interval',60)");
    approve('schedule',1);
    approve('schedule',2);
    $audit=static fn(int $aid,int $schedule,int $job):int=>(int)intake_sql($p,"SELECT COUNT(*) FROM audit_log
        WHERE tenant_id=1 AND agent_id=? AND action='execution_held' AND detail=?",[$aid,"source=schedule schedule=$schedule job=$job"])->fetchColumn();
    $thirteen=fence_counts($p,13);
    $three=fence_counts($p,3);
    check(fence_transaction($p,static fn()=>repair_execution_schedule_busy($p,13)), 'schedules see the expired delivery under Allow');
    $output=$dispatch();
    check(str_contains($output,'fired=1') && str_contains($output,'skipped=1') && str_contains($output,'held_devices=2')
        && $links(1)===1 && $links(3)===0 && $links(13)===0 && !$due(1) && $due(2),
        'one mixed schedule fires only for the free computer and one all-held schedule remains due');
    check($audit(13,1,30964)===1 && $audit(3,1,41001)===1 && $audit(13,2,30964)===1,
        'partial success and full rollback each leave an audit for their exact device, schedule and job');
    fence_guard($p,6,'deny');
    check(fence_transaction($p,static fn()=>repair_execution_schedule_busy($p,13)), 'schedules see the same expired delivery under Deny');
    check(str_contains($dispatch(),'held_devices=1') && $audit(13,2,30964)===1 && $due(2),'a retry under Deny keeps one audit during its rolling day');
    $p->exec("UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 25 HOUR WHERE action='execution_held' AND detail='source=schedule schedule=2 job=30964'");
    check(str_contains($dispatch(),'held_devices=1') && $audit(13,2,30964)===2,'an expired audit window permits one new notice');
    $p->exec("UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 25 HOUR WHERE action='execution_held' AND detail='source=schedule schedule=2 job=30964'");
    $p->exec("CREATE TRIGGER fence_test_audit_failure BEFORE INSERT ON audit_log FOR EACH ROW
        BEGIN IF NEW.action='execution_held' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture audit failure'; END IF; END");
    try {
        $output=$dispatch();
        check(str_contains($output,'internal_error=1') && $links(13)===0 && $due(2),'audit failure is counted after the protected dispatch decision');
    } finally { $p->exec('DROP TRIGGER fence_test_audit_failure'); }
    fence_guard($p,6,'allow');
    intake_sql($p,"INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message)
        VALUES(9013,13,'cpu','cpu','','critical','open',UTC_TIMESTAMP(),'Synthetic simultaneous observation')");
    $q=westy_queue_start($p,1,[9013],westy_workflow_uuid());
    // Observe the real cron waiting on this tenant's admission lock before the queue tries the same computer.
    $child=null;
    try {
        mp_active_tenant_write($p,1,static function () use ($p,$q,$root,&$child): void {
            $child=fence_cron_start($root,'script_dispatch');
            $wait=$p->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB=DATABASE() AND ID<>CONNECTION_ID()
                AND INFO LIKE 'SELECT status FROM tenants WHERE id=%FOR UPDATE'");
            $deadline=microtime(true)+10;
            do { $wait->execute(); $waiting=(bool)$wait->fetchColumn(); if (!$waiting) usleep(20000); }
            while (!$waiting && microtime(true)<$deadline);
            check($waiting,'the scheduler is contending for the same tenant lock');
            westy_queue_tick_scoped($p);
            check(queue_item($q)['reason']==='device_busy','the simultaneous queue tick defers the held device');
            westy_queue_tick_scoped($p);
        });
    } finally { if ($child!==null) $output=fence_cron_result($child); }
    check(str_contains($output,'held_devices=1') && !str_contains($output,'internal_error') && fence_counts($p,13)===$thirteen
        && fence_counts($p,3)===$three,'both workers finish without a deadlock or additional executions on the held computers');
    fence_settle($p);
    check(str_contains($dispatch(),'fired=1') && $links(13)===1 && !$due(2),'the first scheduler tick after settlement reaches the computer');
    fence_reconcile($p);
    $p->exec('UPDATE script_schedules SET last_run_at=NULL WHERE id=1');
    check(str_contains($dispatch(),'fired=1') && $links(3)===1,'the mixed scope reaches the previously held legacy computer after reconciliation');
}

if ($group === 'legacy') {
    $GLOBALS['CONFIG']['repair_execution']['enabled']=false;
    $p->exec('RENAME TABLE repair_executions TO fence_fixture_hidden_executions');
    $p->exec('RENAME TABLE repair_reconciliations TO fence_fixture_hidden_closeout');
    check(!repair_execution_required($p,3) && repair_execution_hold_notice($p,3)['job_id']===41001,
        'the picked-up legacy command holds with coordination off and neither optional table');
    $p->exec('RENAME TABLE fence_fixture_hidden_closeout TO repair_reconciliations');
    approve('schedule',1);
    $p->exec("INSERT INTO automations VALUES(2,1,'Fixture legacy observation',2,1,'device',3,'cpu','any',0,0)");
    approve('automation',2);
    $automate=static fn():array=>automation_dispatch_candidate(2,['id'=>103]);
    $rows=static fn():int=>(int)$p->query('SELECT COUNT(*) FROM automation_runs WHERE automation_id=2')->fetchColumn();
    $before=(int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id=3')->fetchColumn();
    check(str_contains($dispatch(),'held_devices=1') && $due(1) && $links(3)===0,'an unfenced schedule still skips the historical delivery');
    check($automate()['reason']==='safety_blocked' && $rows()===0 && (int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id=3')->fetchColumn()===$before,
        'an unfenced sessionless automation refuses the same delivery without reserving anything');
    fence_reconcile($p);
    check(str_contains($dispatch(),'fired=1') && !$due(1) && $links(3)===1,'the reconciled legacy device receives its schedule');
    $result=$automate();
    check(!empty($result['ok']) && $result['reason']==='fired' && $rows()===1,'the reconciled legacy device admits its sessionless automation');
}

if ($group === 'rollouts') {
    $GLOBALS['CONFIG']['patch']=['enabled'=>true];
    $p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
    mp_test_execute_sql_file($p,mp_test_migration('2026-07-02_phase3_patch_rollout.sql'));
    $p->exec('ALTER TABLE patch_rollouts ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1');
    foreach (['2026-07-02_phase3_patch.sql','2026-07-02_phase3_winget.sql','2026-07-02_phase3_winget_rollout.sql',
        '2026-08-12_phase3_recurring_patch_plans.sql','2026-12-01_patch_schedule_is_default.sql'] as $migration) {
        mp_test_execute_sql_file($p,mp_test_migration($migration));
    }
    foreach ([13,3] as $aid) {
        intake_sql($p,"INSERT INTO patch_rollout_schedules(id,tenant_id,scope_type,scope_id,ring_order,recurrence,is_default)
            VALUES(?,1,'device',?,'[\"broad\"]','weekly',1)",[$aid,$aid]);
        intake_sql($p,"INSERT INTO patch_rollouts(id,tenant_id,schedule_id,scheduled_for,scope_type,scope_id,ring_order,status,max_failure_pct)
            VALUES(?,1,?,UTC_TIMESTAMP(),'device',?,'[\"broad\"]','running',20)",[$aid,$aid,$aid]);
        intake_sql($p,"INSERT INTO agent_patch_status(agent_id,last_scan_at,pending_json) VALUES(?,UTC_TIMESTAMP(),?)",
            [$aid,json_encode([['kb'=>'KB5000001','classification'=>'SecurityUpdates']],JSON_THROW_ON_ERROR)]);
    }
    $p->exec("INSERT INTO patch_rollout_targets(rollout_id,agent_id,ring,state)
        VALUES(13,1,'broad','verified'),(13,3,'broad','verified'),(13,4,'broad','verified'),(13,5,'broad','verified')");
    $tick=static fn():string=>fence_cron_result(fence_cron_start($root,'patch_rollout'));
    $target=static fn(int $aid):array=>intake_sql($p,'SELECT * FROM patch_rollout_targets WHERE rollout_id=? AND agent_id=?',[$aid,$aid])->fetch();
    $state=static fn(int $id):string=>intake_sql($p,'SELECT status FROM patch_rollouts WHERE tenant_id=1 AND id=?',[$id])->fetchColumn();
    $jobs=static fn(int $aid):int=>(int)intake_sql($p,"SELECT COUNT(*) FROM jobs WHERE agent_id=? AND job_type='patch_install'",[$aid])->fetchColumn();
    $tick();
    $display=fence_plan_progress($root);
    foreach ([13,3] as $id) {
        $t=$target($id);
        check($t['state']==='pending' && $t['install_job_id']===null && (int)$t['attempts']===0 && $jobs($id)===0 && $state($id)==='running',
            "weekly plan leaves held computer $id pending and eligible for its next tick");
        check($display[$id]['progress']['held']===1 && $display[$id]['progress']['pending']===1 && $display[$id]['total']===($id===13?5:1),
            "the staff view includes the held computer in pending and counts it only once in the total");
    }
    check((int)$p->query('SELECT COUNT(*) FROM patch_rollout_targets WHERE rollout_id=13')->fetchColumn()===5,'the held computer and four verified targets make a five-computer ring');
    $p->exec("UPDATE patch_rollout_targets SET state='failed' WHERE rollout_id=13 AND agent_id=4");
    $p->exec('UPDATE patch_rollouts SET max_failure_pct=21 WHERE id=13');
    $tick();
    check($state(13)==='running' && $target(13)['state']==='pending','one failure among five is below 21 percent');
    $p->exec('UPDATE patch_rollouts SET max_failure_pct=20 WHERE id=13');
    $tick();
    check($state(13)==='halted' && $target(13)['state']==='pending','one real failure in five reaches the existing 20 percent threshold');
    $p->exec("UPDATE patch_rollout_targets SET state='verified' WHERE rollout_id=13 AND agent_id=4");
    $p->exec("UPDATE patch_rollouts SET status='running' WHERE id=13");
    foreach ([13,3] as $id) {
        if ($id===13) fence_settle($p); else fence_reconcile($p);
        $tick();
        $t=$target($id);
        check($t['state']==='installing' && (int)$t['install_job_id']>0 && (int)$t['attempts']===1 && $jobs($id)===1,
            "weekly plan installs exactly once on computer $id on the first tick after release");
        check(fence_plan_progress($root)[$id]['progress']['held']===0,'the staff count clears on the first eligible install');
    }
}

if ($group === 'probe') {
    $script=westy_workflow_checks()['storage'];
    $sha=hash('sha256',$script);
    repair_test_seed_unknown_job($p,43001,13,$script,172800);
    intake_sql($p,"INSERT INTO westy_diag_probes(session_id,seq,decision,job_id,script,script_sha256)
        VALUES(94,4,'auto',43001,?,?)",[$script,$sha]);
    $probe=(int)$p->lastInsertId();
    intake_sql($p,"INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_kind,owner_token,
        session_id,subject_id,script_sha256,expires_at,delivered_at)
        VALUES(1,13,6,?,43001,'westy','fixture-probe',94,?,?,UTC_TIMESTAMP()-INTERVAL 47 HOUR,UTC_TIMESTAMP()-INTERVAL 48 HOUR)",
        [$owner,$probe,$sha]);
    $before=[fence_counts($p,13),fence_counts($p,3),(int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()];
    file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
    $read=static function () use ($probeFile,$root): array {
        $process=proc_open([PHP_BINARY,$probeFile,$root],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('Could not run the count probe');
        return json_decode(fence_cron_result([$process,$pipes]),true,flags:JSON_THROW_ON_ERROR);
    };
    check($read() === [
        ['tenant_id'=>1,'held_devices'=>2,'expired_c0_probe'=>1,'expired_change'=>1,'no_receipt'=>1,'restart_releases'=>1,'restart_insufficient'=>1],
        ['tenant_id'=>2,'held_devices'=>0,'expired_c0_probe'=>0,'expired_change'=>0,'no_receipt'=>0,'restart_releases'=>0,'restart_insufficient'=>0]],
        'the count probe reports only tenant counts and counts a computer with two reasons once in the total');
    check($before === [fence_counts($p,13),fence_counts($p,3),(int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()],
        'the count probe leaves jobs, receipts, native actions and audits untouched');
    fence_reconcile($p);
    check($read()[0]['no_receipt']===0,'the probe excludes the reviewed legacy release');
}
echo "Device fence MySQL checks passed ($group)\n";
