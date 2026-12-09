<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
if ($argc===1) {
    foreach (['history','card'] as $mode) {
        $child=proc_open([PHP_BINARY,__FILE__,$mode],[STDIN,STDOUT,STDERR],$pipes);
        if (!is_resource($child) || proc_close($child)!==0) exit(1);
    }
    exit(0);
}
if ($argc!==2 || !in_array($argv[1],['history','card'],true)) exit(2);
define('WESTY_QUEUE_TEST_BOOTSTRAP', true);
define('WESTY_S4_TEST_BOOTSTRAP', true);
require __DIR__.'/repair_execution_mysql_test.php';

mp_test_execute_sql_file($p, mp_test_migration('2026-11-21_recipe_prestate.sql'));
mp_test_execute_sql_file($p, mp_test_migration('2026-07-29_phase6a_script_signal.sql'));
if ($argv[1]==='card') {
    compact_test_card($p,$root,$customer);
    exit(0);
}
$failures = 0;
$expect = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
    if (!$ok) $failures++;
};
$now = strtotime('2026-11-21 04:30:00 UTC');
$expect(westy_compact_prior_run($p, 1) === null, 'an untouched computer has no previous CompactOS run');
$expect(!westy_compact_in_flight($p, 1), 'an untouched computer has no outstanding CompactOS verification');
$expect(!westy_temp_cleanup_tried($p, 1, $now - 7*86400), 'no delivered temp evidence on a new computer');
$window = westy_repair_local_window($p, 1, $now);
$expect(!$window['open'] && !$window['unattended'], 'both clock sources missing closes the window');

// Use the shipped L10 schema and a real device inventory. At this instant Pacific time is 20:30.
mp_test_execute_sql_file($p, mp_test_migration('2026-12-08_client_update_time_zone.sql'));
$device = $p->prepare('INSERT INTO inventory(agent_id,data_json,updated_at) VALUES(1,?,?)
    ON DUPLICATE KEY UPDATE data_json=VALUES(data_json),updated_at=VALUES(updated_at)');
$reportClock = static function (int $at) use ($device): void {
    $device->execute([json_encode(['computer_clock'=>['schema'=>'milepost.computer_clock.v1', 'timezone_kind'=>'iana',
        'timezone_id'=>'America/Los_Angeles', 'utc_offset_seconds'=>-28800, 'supports_dst'=>true,
        'observed_at'=>gmdate('Y-m-d\TH:i:s\Z', $at)]], JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s', $at)]);
};
$reportClock($now);
$zone = $p->prepare('UPDATE clients SET update_time_zone=? WHERE tenant_id=? AND id=?');
foreach ([null, 'America/Los_Angeles', 'America/New_York'] as $clientZone) {
    $zone->execute([$clientZone, 1, 1]);
    $window = westy_repair_local_window($p, 1, $now);
    $expect($window['open'] && $window['unattended'] === false, '20:30 device time with client zone '.($clientZone ?? 'absent'));
}
$zone->execute(['America/Los_Angeles',1,1]);
foreach (['03:59'=>449, '04:00'=>450, '04:30'=>480] as $time=>$minutes) {
    $at = $now + $minutes*60;
    $reportClock($at);
    $window = westy_repair_local_window($p, 1, $at);
    $expect($window['open'] === ($time === '03:59') && $window['unattended'] === false,
        "card only in this slice, even with an agreeing client zone at $time local");
}
$rule = 'custom_compact_os_due:C:';
$recipe = westy_repair_recipe($rule);
$expect(($recipe['catalog_key'] ?? null) === 'fix_compact_os' && ($recipe['action_class'] ?? null) === 'C2', 'exact C2 recipe registered');
$profile = mp_catalog_self_heal_profile('fix_compact_os');
$expect($profile !== null && $profile['cooldown_min'] === 10080 && $profile['max_per_day'] === 1
    && $profile['circuit_failure_limit'] === 1 && $profile['circuit_window_min'] === 1440
    && $profile['tenant_hourly_cap'] === 1 && $profile['verification_timeout_min'] === 240, 'once-per-week profile validates with a four-hour verification window');
$catalog = array_column(mp_builtin_script_catalog(), null, 'key');
$bodies = array_column($catalog, 'body', 'key');
$body = $bodies['fix_compact_os'] ?? null;
$expect(is_string($body) && mp_catalog_compact_os($rule, $body)
    && !mp_catalog_compact_os($rule, $body.' ') && !mp_catalog_compact_os('disk_pct:C:', $body), 'CompactOS matcher binds the rule and reviewed body');
$undo = $bodies['undo_compact_os'] ?? null;
$expect(is_string($body) && is_string($undo), 'reviewed fix and undo are available for the delivered-history cases');
if (is_string($body) && is_string($undo)) {
    $entry = $catalog['fix_compact_os'];
    $p->prepare('UPDATE scripts SET name=?,description=?,body=?,catalog_key=?,catalog_revision=?,risk_level=? WHERE tenant_id=1 AND id=1')
        ->execute([$entry['name'],$entry['description'],$body,$entry['key'],mp_catalog_revision($entry),$entry['risk_level']]);
    $p->prepare('UPDATE automations SET match_rule=?,cooldown_min=?,max_per_day=? WHERE tenant_id=1 AND id=1')
        ->execute([$rule,10080,1]);
    repair_test_seed_unknown_job($p, 80, 1, $body, 600);
    $p->exec("UPDATE jobs SET status='done',exit_code=0 WHERE agent_id=1 AND id=80");
    $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,session_id,subject_id,script_sha256,expires_at,delivered_at)
        VALUES(1,1,1,?,80,?,'automation',1,1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 10 MINUTE)")
        ->execute([$customer,hash('sha256','compact-history'),hash('sha256',$body)]);
    $p->exec("UPDATE alerts SET rule_key='custom_compact_os_due:C:',metric_key='custom_compact_os_due',instance='C:' WHERE agent_id=1 AND id=1");
    $p->exec("INSERT INTO automation_runs(id,automation_id,agent_id,alert_id,job_id) VALUES(80,1,1,1,80)");
    $p->prepare("INSERT INTO westy_repair_attempts(workflow_id,tenant_id,automation_run_id,script_sha256) VALUES(?,1,80,?)")
        ->execute([$wf,hash('sha256',$body)]);
    $expect(westy_compact_prior_run($p,1) === 'fix', 'delivered fix with no captured prestate counts as a prior run');
    $save = $p->prepare("UPDATE westy_repair_attempts SET prestate_state='captured',prestate_json=?,prestate_sha256=? WHERE tenant_id=1 AND workflow_id=?");
    foreach ([['none','on_battery',null],['act','act','fix']] as [$decision,$reason,$prior]) {
        $facts = ['kind'=>'compact_os','free_bytes'=>2147483648,'size_bytes'=>107374182400,'state'=>'not_compact',
            'estimate_bytes'=>2147483648,'cpu_class'=>'standard','workstation'=>true,'on_ac'=>$decision==='act',
            'decision'=>$decision,'reason'=>$reason];
        $captured = westy_repair_prestate_parse($recipe ?? [], $rule, 'MP-PRESTATE-V1 '.json_encode($facts, JSON_THROW_ON_ERROR));
        $expect($captured['state'] === 'captured', "history accepts the closed $decision prestate");
        $save->execute([$captured['json'],$captured['sha256'],$wf]);
        $expect(westy_compact_prior_run($p,1) === $prior, "prior fix distinguishes a delivered $decision");
    }
    $p->beginTransaction();
    try {
        westy_compact_undo_note($p,1,80);
        westy_compact_undo_note($p,1,80);
        $msg=$p->query('SELECT message FROM alerts WHERE agent_id=1 AND id=1')->fetchColumn();
        $expect(substr_count($msg,WESTY_COMPACT_UNDO_NOTE)===1 && (int)$p->query("SELECT COUNT(*) FROM audit_log WHERE tenant_id=1 AND agent_id=1 AND action='compact_os_undo'")->fetchColumn()===1,
            'repeat delivery annotation retains one alert sentence and one per-job audit event');
        $expect(westy_compact_in_flight($p,1),'a delivered attempt remains in flight without an endpoint result');
        $p->exec("UPDATE westy_repair_attempts SET state='failed' WHERE tenant_id=1 AND automation_run_id=80");
        $expect(!westy_compact_in_flight($p,1),'a terminal attempt releases the fence');
    } finally { $p->rollBack(); }
    // Isolate the undo case from the fix so the test does not prescribe precedence between the two.
    $p->exec('UPDATE repair_executions SET delivered_at=NULL WHERE tenant_id=1 AND job_id=80');
    repair_test_seed_unknown_job($p, 81, 1, $undo, 60, 1);
    $p->exec("UPDATE jobs SET status='done',exit_code=0 WHERE agent_id=1 AND id=81");
    $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,script_sha256,expires_at,delivered_at)
        VALUES(1,1,1,?,81,?,'operator',?,UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 1 MINUTE)")
        ->execute([$customer,hash('sha256','compact-undo'),hash('sha256',$undo)]);
    $expect(westy_compact_prior_run($p,1) === 'undo', 'completed manual undo closes the unattended path');
    $p->beginTransaction();
    try {
        $p->exec('UPDATE agents SET tenant_id=2 WHERE id=1 AND tenant_id=1');
        tenant_unbind();
        $expect(tenant_scope(2,static fn()=>westy_compact_prior_run($p,1))===null,'reassigning the same computer does not import its former tenant\'s receipt or actor');
    } finally { $p->rollBack(); tenant_bind(1); }
    tenant_unbind();
    $expect(tenant_scope(2, static fn()=>westy_compact_prior_run($p,1)) === null, 'another tenant cannot see either historical run');
    tenant_bind(1);
}
exit($failures ? 1 : 0);


/** Exercise the public decision, reservation, claim, scheduled metric and ticket paths with disposable rows. */
function compact_test_card(PDO $p,string $root,string $customer): void
{
    require_once __DIR__.'/repair_policy_queue_fixture.php';
    require_once $root.'/lib/script_metric.php';
    require_once $root.'/lib/westy_cleanup_stop.php';
    $p->exec("ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id), ADD name VARCHAR(80) DEFAULT 'Synthetic client'");
    mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
    repair_test_queue_policy($p,$customer);
    foreach (['2026-11-20_standing_script_approval.sql','2026-07-01_phase2_telemetry.sql',
        '2026-07-01_phase2_alerting.sql','2026-12-08_client_update_time_zone.sql'] as $file) mp_test_execute_sql_file($p,mp_test_migration($file));
    $p->exec('ALTER TABLE alert_deliveries ADD tenant_id INT UNSIGNED NOT NULL');
    $p->exec('ALTER TABLE scripts ADD created_by INT UNSIGNED NULL');
    $p->exec("ALTER TABLE agents ADD agent_uid VARCHAR(64) NOT NULL DEFAULT 'fixture-device', ADD target_version VARCHAR(20), ADD update_held INT DEFAULT 0");
    $baseSql=file_get_contents(mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'));
    check(preg_match('/^CREATE TABLE westy_device_cleanup_stops \([\s\S]*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/m',$baseSql,$definition)===1,'real cleanup Stop schema');
    $p->exec($definition[0]);
    $GLOBALS['CONFIG']['alerts']=['enabled'=>true];

    $metric='custom_compact_os_due';
    $rule=$metric.':C:';
    $keys=['diag_compact_os_due','fix_compact_os','fix_component_cleanup_low_disk','fix_restart_overdue'];
    $catalog=mp_builtin_script_catalog();
    $plan=mp_catalog_import_plan($catalog,$keys,mp_catalog_owned_rows_index($p->query('SELECT * FROM scripts')->fetchAll(),1));
    $import=mp_catalog_import($p,$plan,1,1);
    check($import['ok'] && $import['created']===4,'ordinary catalog imports the check, fix and two competing recipes');
    $scripts=array_column($p->query('SELECT * FROM scripts')->fetchAll(),null,'catalog_key');
    [$diag,$fix]=[$scripts[$keys[0]],$scripts[$keys[1]]];
    approve('script',(int)$fix['id']);
    approve('script',(int)$diag['id']);
    $p->prepare('UPDATE script_schedules SET script_id=? WHERE id=1')->execute([$diag['id']]);
    approve('schedule',1);
    $profile=mp_catalog_self_heal_profile('fix_compact_os');
    foreach ([2,3] as $id) {
        $p->prepare("INSERT INTO automations VALUES(?,1,'Synthetic CompactOS',?,1,'device',1,?,'critical',?,1)")
            ->execute([$id,$fix['id'],$rule,$profile['cooldown_min']]);
        $bound=self_healing_v2_profile_bind($id,$profile,$rule);
        check($bound['ok'],'v2 accepts the exact CompactOS profile');
        $p->beginTransaction(); self_healing_v2_policy_save($p,$id,$bound['policy']); $p->commit();
        approve('automation',$id);
    }
    $p->prepare("UPDATE alerts SET metric_key=?,instance='C:',rule_key=?,compare_op='gte',threshold=2 WHERE id=1 AND agent_id=1")->execute([$metric,$rule]);
    $queue=repair_test_selected_queue($p,$customer,1,$rule,'Windows system compression due');
    $w=westy_workflow_for_session($p,1);
    $session=westy_diag_session_get($p,1,1);
    $policy=westy_policy_read($p);
    $caps=$policy['capabilities'];
    $caps['component_cleanup']=$caps['computer_restart']=true;
    westy_policy_save($p,1,$policy['revision'],$caps);
    $p->exec("INSERT INTO client_autonomy_policies(tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,revision,reason,updated_at)
        VALUES(1,1,'auto','auto','propose','auto','propose','propose',1,'Synthetic client decision',UTC_TIMESTAMP())");
    $dispatch=static fn(bool $preview=false,?int $sid=1,int $id=2,int $alert=1):array=>automation_dispatch_candidate($id,['id'=>$alert,'agent_id'=>1],$sid,$preview);
    $report=static function(int $desiredHour) use ($p):void {
        $now=time(); $delta=(($desiredHour-(int)gmdate('G',$now)+36)%24)-12;
        $zone=$delta===0?'UTC':'Etc/GMT'.($delta>0?'-':'+').abs($delta);
        $clock=['schema'=>'milepost.computer_clock.v1','timezone_kind'=>'iana','timezone_id'=>$zone,'utc_offset_seconds'=>$delta*3600,
            'supports_dst'=>false,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now)];
        $p->prepare('INSERT INTO inventory(agent_id,data_json,updated_at) VALUES(1,?,?) ON DUPLICATE KEY UPDATE data_json=VALUES(data_json),updated_at=VALUES(updated_at)')
            ->execute([json_encode(['computer_clock'=>$clock],JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s',$now)]);
        $p->prepare('UPDATE clients SET update_time_zone=? WHERE tenant_id=1 AND id=1')->execute([$zone]);
    };
    $report(22);
    $pin=MP_SCRIPT_CATALOG_PINS['fix_compact_os'];
    $p->prepare("INSERT INTO audit_log(tenant_id,user_id,action,detail,actor_type) VALUES(1,1,'client_recipe_allow',?,'user')")
        ->execute(["client=1 recipe=fix_compact_os pin=$pin state=allowed"]);
    check(westy_recipe_allowed($p,1,'fix_compact_os') && !westy_repair_local_window($p,1,time())['unattended'],
        'a saved human allow and agreeing zones still require one card');

    // Real historical lineage, first under tenant two and then under tenant one.
    $p->prepare("INSERT INTO clients(id,tenant_id,suite_customer_id) VALUES(2,2,?)")->execute([westy_workflow_uuid()]);
    $p->exec('UPDATE agents SET client_id=2 WHERE id=2 AND tenant_id=2');
    $temp=array_column($catalog,'body','key')['maint_clear_temp'];
    $seedTemp=static function(int $tid,int $agent,int $id) use ($p,$temp):void {
        $client=$p->prepare('SELECT c.id,c.suite_customer_id FROM agents ag JOIN clients c ON c.tenant_id=ag.tenant_id AND c.id=ag.client_id WHERE ag.tenant_id=? AND ag.id=?');
        $client->execute([$tid,$agent]); $c=$client->fetch();
        $wf=westy_workflow_uuid();
        $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at) VALUES(?,?,'disk_pct:C:','disk_pct','C:','critical','open',UTC_TIMESTAMP()-INTERVAL 1 DAY)")->execute([$id,$agent]);
        $p->prepare("INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id,status,workflow_key) VALUES(?,?,1,?,'done',?)")->execute([$id,$tid,$agent,$wf]);
        $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state) VALUES(?,?,?,?,?,'fixture',?,'resolved')")
            ->execute([$wf,$tid,$id,$agent,$id,$c['suite_customer_id']]);
        repair_test_seed_unknown_job($p,$id,$agent,$temp,3600);
        $p->prepare("UPDATE jobs SET status='done',exit_code=0 WHERE id=? AND agent_id=?")->execute([$id,$agent]);
        $p->prepare('INSERT INTO automation_runs(id,automation_id,agent_id,alert_id,job_id,created_at) VALUES(?,1,?,?,?,UTC_TIMESTAMP()-INTERVAL 2 HOUR)')->execute([$id,$agent,$id,$id]);
        $hash=hash('sha256',$temp);
        $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,session_id,subject_id,script_sha256,expires_at,delivered_at)
            VALUES(?,?,?,?,?,?,'automation',?,1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 2 HOUR)")
            ->execute([$tid,$agent,$c['id'],$c['suite_customer_id'],$id,hash('sha256','temp '.$id),$id,$hash]);
        $facts='{"free_bytes":2147483648,"size_bytes":107374182400,"candidate_files":0,"candidate_bytes":0}';
        $p->prepare("INSERT INTO westy_repair_attempts(workflow_id,tenant_id,automation_run_id,script_sha256,state,prestate_state,prestate_json,prestate_sha256)
            VALUES(?,?,?,?,'failed','captured',?,?)")->execute([$wf,$tid,$id,$hash,$facts,hash('sha256',$facts)]);
    };
    $seedTemp(2,2,40);
    foreach ([41=>'fix_compact_os',42=>'undo_compact_os'] as $id=>$key) {
        $body=array_column($catalog,'body','key')[$key];
        repair_test_seed_unknown_job($p,$id,2,$body,600);
        $p->prepare("UPDATE jobs SET status='done',exit_code=0 WHERE id=? AND agent_id=2")->execute([$id]);
        $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,script_sha256,expires_at,delivered_at)
            SELECT 2,2,2,suite_customer_id,?,?,'operator',?,UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 10 MINUTE FROM clients WHERE tenant_id=2 AND id=2")
            ->execute([$id,hash('sha256','foreign '.$id),hash('sha256',$body)]);
    }
    $p->prepare("INSERT INTO audit_log(tenant_id,user_id,action,detail,actor_type) VALUES(2,1,'client_recipe_allow',?,'user')")
        ->execute(["client=2 recipe=fix_compact_os pin=$pin state=allowed"]);
    $p->exec("UPDATE clients SET update_time_zone='America/Los_Angeles' WHERE tenant_id=2 AND id=2");
    $p->exec('INSERT INTO inventory SELECT 2,data_json,updated_at FROM inventory WHERE agent_id=1');
    check(!westy_temp_cleanup_tried($p,2,time()-7*86400) && !westy_compact_disk_alert_open($p,2)
        && westy_compact_prior_run($p,2)===null && !westy_recipe_allowed($p,2,'fix_compact_os')
        && !westy_repair_local_window($p,2,time())['open'] && !$dispatch(true)['ok'],'foreign job, alert, allow and clocks supply no authority');
    $seedTemp(1,1,50);
    check(westy_temp_cleanup_tried($p,1,time()-7*86400) && westy_compact_disk_alert_open($p,1),'local captured temp attempt and open disk alert');
    $trial=static function(callable $fn) use($p):void {
        $p->beginTransaction();
        try { $fn(); } finally { $p->rollBack(); $GLOBALS['remote']='working'; }
    };
    $trial(static function() use($p,$dispatch):void {
        $p->exec("UPDATE repair_executions SET delivered_at=UTC_TIMESTAMP()-INTERVAL 8 DAY WHERE tenant_id=1 AND job_id=50");
        check(!$dispatch(true)['ok'],'an eight-day-old temp run cannot support a proposal');
    });
    $trial(static function() use($p,$dispatch):void {
        $p->exec("UPDATE alerts SET status='resolved' WHERE agent_id=1 AND id=50");
        check(!$dispatch(true)['ok'],'a resolved original disk alert cannot support a proposal');
    });
    check(!$dispatch()['ok'] && !$dispatch(false,null)['ok'] && !$dispatch(false,1,3)['ok'],'C2 auto, another automation and a cron tick cannot mint');
    $report(12);
    check(westy_repair_step($p,$session),'can show an exact card outside its approval window');
    $card=$p->query("SELECT * FROM westy_queue_approvals WHERE tenant_id=1 AND kind='recipe' AND status='pending'")->fetch();
    check((bool)$card,'pending card exists');
    $snapshot=westy_queue_snapshot($p,westy_queue_get($p,$queue));
    check(str_contains($snapshot['approval']['window_message']??'','20:00'),'pending card shows when approval opens');
    $decide=static fn()=>westy_queue_decide($p,$queue,1,'admin',(int)$card['id'],$card['script_sha256'],true);
    $denied=false; try { $decide(); } catch (WestyQueueRefused $e) { $denied=$e->reason==='compact_window_closed'; }
    check($denied,'out-of-window approval refused by the server');
    $report(22); $decide();
    check(westy_queue_approval_step($p,westy_queue_item_for_session($p,1)),'approved card dispatches through the normal path');
    $card=$p->query("SELECT * FROM westy_queue_approvals WHERE tenant_id=1 AND kind='recipe' AND status='consumed'")->fetch();
    $job=(int)($card['job_id']??0);
    $r=westy_repair_current_attempt($p,$w);
    check($job>0 && $r && !westy_compact_in_flight($p,1),'one job bound to the consumed card; reservation has not reached the device');
    $run=(int)$r['automation_run_id'];
    foreach (['clock','temp','disk'] as $changed) $trial(static function() use($p,$report,$job,$changed):void {
        if ($changed==='clock') $report(12);
        if ($changed==='temp') $p->exec("UPDATE repair_executions SET delivered_at=NULL WHERE tenant_id=1 AND job_id=50");
        if ($changed==='disk') $p->exec("UPDATE alerts SET status='resolved' WHERE agent_id=1 AND id=50");
        check(!repair_execution_claim($p,$job,1) && !westy_compact_in_flight($p,1),'delivery rechecks '.$changed);
    });
    $trial(static function() use($p,$job,$fix):void {
        $p->exec("DELETE FROM audit_log WHERE tenant_id=1 AND action='client_recipe_allow'");
        check(!westy_recipe_allowed($p,1,'fix_compact_os') && repair_execution_claim($p,$job,1),
            'the approved one-time card works without a standing allow');
        $receipt=tenant_query($p,'SELECT * FROM repair_executions WHERE tenant_id=? AND agent_id=1 AND job_id=?',[1,$job])->fetch();
        check(!westy_recipe_allow_delivery_ok($p,$receipt,['id'=>$job+1,'payload'=>$fix['body']],['id'=>1,'client_id'=>1]),
            'the consumed card cannot authorize a different job with identical bytes');
    });
    $p->beginTransaction();
    check(repair_execution_claim($p,$job,1),'approved exact job reaches delivery');
    $p->commit();
    $message=$p->query('SELECT message FROM alerts WHERE id=1 AND agent_id=1')->fetchColumn();
    check(substr_count($message,WESTY_COMPACT_UNDO_NOTE)===1 && westy_compact_in_flight($p,1),
        'undo instruction exists and fence holds before any endpoint result');
    $trial(static function() use($p,$dispatch,$rule):void {
        $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at) VALUES(90,1,?,'custom_compact_os_due','C:','critical','open',UTC_TIMESTAMP())")->execute([$rule]);
        check(westy_compact_prior_run($p,1)==='fix' && !$dispatch(false,null,3,90)['ok'],'recreated automation and new alert cannot borrow a delivery');
    });

    foreach (['fix_component_cleanup_low_disk'=>'custom_component_cleanup_due:C:','fix_restart_overdue'=>'custom_restart_overdue_days:Windows'] as $key=>$otherRule) {
        $trial(static function() use($p,$w,$run,$job,$scripts,$key,$otherRule):void {
            [$metric,$instance]=explode(':',$otherRule,2);
            $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at) VALUES(91,1,?,?,?,'critical','open',UTC_TIMESTAMP())")
                ->execute([$otherRule,$metric,$instance]);
            $p->prepare('UPDATE westy_alert_workflows SET alert_id=91 WHERE tenant_id=1 AND id=?')->execute([$w['id']]);
            $p->prepare('UPDATE westy_alert_queue_items SET alert_id=91,rule_key=? WHERE tenant_id=1 AND session_id=1')->execute([$otherRule]);
            $p->exec("UPDATE client_autonomy_policies SET level_c2='propose' WHERE tenant_id=1 AND client_id=1");
            $p->prepare('INSERT INTO policies VALUES(2,1,?)')->execute([json_encode(['patch_settings'=>['reboot'=>['policy'=>'if_required']]],JSON_THROW_ON_ERROR)]);
            $p->exec("INSERT INTO policy_assignments VALUES(2,1,2,'client',1,100,1)");
            $script=$scripts[$key];
            $profile=mp_catalog_self_heal_profile($key);
            $bound=self_healing_v2_profile_bind(4,$profile,$otherRule);
            check($bound['ok'],'bind competing recipe '.$key);
            $p->prepare("INSERT INTO automations VALUES(4,1,'Fence control',?,1,'device',1,?,'critical',?,?)")
                ->execute([$script['id'],$otherRule,$profile['cooldown_min'],$profile['max_per_day']]);
            self_healing_v2_policy_save($p,4,$bound['policy']);
            $subject=mp_lock_row($p,'automations',4);
            $canPropose=static fn():bool=>westy_repair_authority($p,1,$subject,$script,true);
            check(!$canPropose(),$key.' is blocked while delivered CompactOS is being verified');
            $p->prepare("UPDATE jobs SET status='error',exit_code=1,finished_at=UTC_TIMESTAMP() WHERE agent_id=1 AND id=?")->execute([$job]);
            self_healing_v2_outcome_reconcile_one($p,$run);
            $p->prepare("UPDATE westy_repair_attempts SET state='failed' WHERE tenant_id=1 AND automation_run_id=?")->execute([$run]);
            check(!westy_compact_in_flight($p,1) && $canPropose(),$key.' becomes eligible after the CompactOS outcome is terminal');
        });
    }

    $wire='MP-PRESTATE-V1 {"kind":"compact_os","free_bytes":2147483648,"size_bytes":107374182400,"state":"not_compact","estimate_bytes":2147483648,"cpu_class":"standard","workstation":true,"on_ac":true,"decision":"act","reason":"act"}';
    foreach (['refused','acted','missing','invalid'] as $outcome) {
        $trial(static function() use($p,$w,$job,$wire,$outcome):void {
            $output=match ($outcome) {
                'refused'=>str_replace('"decision":"act","reason":"act"','"decision":"none","reason":"outside_hours"',$wire),
                'acted'=>$wire, 'missing'=>'', 'invalid'=>'MP-PRESTATE-V1 {broken',
            };
            $p->prepare("UPDATE jobs j JOIN agents ag ON ag.id=j.agent_id SET j.status='error',j.exit_code=1,j.output=?,j.finished_at=UTC_TIMESTAMP()
                WHERE ag.tenant_id=? AND ag.id=? AND j.id=?")->execute([$output,1,1,$job]);
            $next=westy_repair_reconcile($p,$w);
            $event=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true);
            $q=$p->prepare('SELECT a.message FROM alerts a JOIN agents ag ON ag.id=a.agent_id WHERE ag.tenant_id=? AND ag.id=? AND a.id=?');
            $q->execute([1,1,$w['alert_id']]);
            $message=$q->fetchColumn();
            check($next['state']==='failed' && $event['action']==='escalate',$outcome.' settles the delivered job');
            if ($outcome==='refused') {
                check(str_contains($event['summary'],WESTY_COMPACT_NO_CHANGE) && !str_contains($event['summary'],WESTY_COMPACT_UNDO_NOTE)
                    && substr_count($event['summary'],WESTY_COMPACT_REFUSALS['outside_hours'])===1,'trusted refusal has one reason and no undo');
                check(str_ends_with($message,'Job '.$job.' refused. '.WESTY_COMPACT_NO_CHANGE),'the originating alert identifies the refused job');
            } else {
                check(substr_count($event['summary'],WESTY_COMPACT_UNDO_NOTE)===1 && str_ends_with($message,WESTY_COMPACT_UNDO_NOTE),
                    $outcome.' retains manual recovery on the ticket and alert');
            }
        });
    }
    $at=static fn(int $ts):string=>gmdate('Y-m-d H:i:s',$ts);
    foreach (['verified','metric one','insufficient','no gain','unattributed','foreign schedule','foreign script','edited check'] as $scenario) {
        $trial(static function() use($p,$w,$diag,$job,$run,$wire,$metric,$rule,$at,$scenario):void {
            $now=time(); $finish=$now-5*3600;
            $p->prepare('UPDATE westy_diag_sessions SET created_at=? WHERE tenant_id=1 AND id=1')->execute([$at($finish-180)]);
            $p->prepare('UPDATE westy_alert_queue_items SET started_at=? WHERE tenant_id=1 AND id=1')->execute([$at($finish-180)]);
            $p->prepare('UPDATE alerts SET opened_at=? WHERE agent_id=1 AND id=1')->execute([$at($finish-7200)]);
            foreach (['automation_runs'=>'id','automation_run_outcomes'=>'automation_run_id','westy_repair_attempts'=>'automation_run_id'] as $table=>$column)
                $p->prepare("UPDATE $table SET created_at=? WHERE $column=?")->execute([$at($finish-60),$run]);
            $p->prepare('UPDATE repair_executions SET created_at=?,delivered_at=?,expires_at=? WHERE tenant_id=1 AND job_id=?')
                ->execute([$at($finish-60),$at($finish-30),$at($finish+240),$job]);
            $p->prepare("UPDATE jobs SET created_at=?,queued_at=?,picked_at=?,finished_at=?,status='done',exit_code=0,output=? WHERE agent_id=1 AND id=?")
                ->execute([$at($finish-60),$at($finish-60),$at($finish-30),$at($finish),$wire,$job]);
            $p->prepare("UPDATE westy_queue_approvals SET created_at=?,decided_at=?,expires_at=? WHERE tenant_id=1 AND job_id=? AND status='consumed'")
                ->execute([$at($finish-120),$at($finish-65),$at($finish+600),$job]);
            foreach (['job_done','verification_pending'] as $expected)
                check(self_healing_v2_outcome_reconcile_one($p,$run,$finish)['state']===$expected,'successful process exit only reaches '.$expected);
            if ($scenario==='verified') {
                $active=westy_queue_active($p);
                check(westy_queue_print_verify_agent($p,$active,$diag['body'])===1
                    && westy_queue_print_verify_agent($p,$active,$diag['body'].' ')===null
                    && westy_queue_print_verify_agent($p,$active,null,$job+1)===null,
                    'only the pinned scheduled check and this completed card may supply recovery');
            }
            $flag=(int)($scenario==='metric one');
            for ($hour=1;$hour<=5;$hour++) {
                $when=$finish+$hour*3600; $id=100+$hour; $output="MP-METRIC: $metric=$flag";
                repair_test_seed_unknown_job($p,$id,1,$diag['body'],60);
                $p->prepare("UPDATE jobs SET status='done',finished_at=?,exit_code=0,output=? WHERE id=? AND agent_id=1")->execute([$at($when),$output,$id]);
                $p->prepare('INSERT INTO script_dispatch_links(job_id,schedule_id,script_id,agent_id) VALUES(?,1,?,1)')->execute([$id,$diag['id']]);
                script_metric_handle_completion($p,$id,1,'done',$output);
                self_healing_v2_outcome_reconcile_one($p,$run,$when);
            }
            if ($scenario==='unattributed') $p->exec('DELETE FROM script_dispatch_links WHERE agent_id=1 AND job_id=105');
            if ($scenario==='foreign schedule') $p->exec('UPDATE script_schedules SET tenant_id=2 WHERE id=1 AND tenant_id=1');
            if ($scenario==='foreign script') $p->prepare('UPDATE scripts SET tenant_id=2 WHERE id=? AND tenant_id=1')->execute([$diag['id']]);
            if ($scenario==='edited check') $p->exec("UPDATE jobs SET payload=CONCAT(payload,' ') WHERE agent_id=1 AND id=105");
            if ($scenario!=='no gain') $p->prepare("INSERT INTO agent_metric_samples(agent_id,metric_key,instance,value,sampled_at) VALUES(1,'disk_free_gb','C:',?,?)")
                ->execute([$scenario==='insufficient'?2.5:4,$at($now)]);
            $next=westy_repair_reconcile($p,$w);
            if ($scenario==='verified') {
                $event=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true);
                check($next['state']==='verified' && $event['action']==='resolve' && str_contains($event['summary'],'C: gained about 2.0 GB.')
                    && substr_count($event['summary'],WESTY_COMPACT_UNDO_NOTE)===1,'full proof settles ticket with measured gain and undo sentence');
                check(!westy_compact_in_flight($p,1),'verification ends the fence');
            } else {
                check($next['state']!=='verified',$scenario.' cannot verify');
                $late=$next['state']==='failed'?$next:westy_repair_reconcile($p,$w,static fn():int=>$now+5*3600);
                check($late['state']==='failed' && $late['reason']==='recovery_not_verified',$scenario.' ends with recovery_not_verified');
                $event=json_decode(westy_workflow_for_session($p,1)['pending_payload'],true);
                check(substr_count($event['summary'],WESTY_COMPACT_UNDO_NOTE)===1,'failed ticket retains manual undo');
            }
        });
    }
}
