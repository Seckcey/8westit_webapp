<?php
/** Synthetic evidence used by the fence MySQL fixture. The stock readers validate all releases. */
declare(strict_types=1);

function fence_seed_closeout(PDO $p, string $root, string $customer, int $age = 86400): void
{
    mp_test_execute_sql_file($p, mp_test_migration('2026-09-17_repair_reconciliation.sql'));
    $now = time();
    $report = ['schema'=>1, 'hostname'=>'Fixture computer', 'boot_at_utc'=>gmdate('c',$now-3600),
        'collected_at_utc'=>gmdate('c',$now-120), 'firewall_query_succeeded'=>true, 'old_drill_firewall_rules'=>[],
        'state_file_exists'=>true, 'old_job_results'=>[],
        'services'=>[['Name'=>'EightWestAgent','State'=>'Running','StartMode'=>'Auto','ProcessId'=>100],
            ['Name'=>'Spooler','State'=>'Running','StartMode'=>'Auto','ProcessId'=>200]],
        'related_processes'=>[['name'=>'EightWestAgent.exe','pid'=>100,'parent_pid'=>1,'created_at_utc'=>gmdate('c',$now-3500),'contains_old_drill_marker'=>false],
            ['name'=>'powershell.exe','pid'=>300,'parent_pid'=>100,'created_at_utc'=>gmdate('c',$now-125),'contains_old_drill_marker'=>false]]];
    $output = json_encode($report,JSON_THROW_ON_ERROR);
    $evidence = 'Synthetic reviewed evidence';
    repair_test_seed_unknown_job($p,41000,3,$evidence);
    intake_sql($p,"UPDATE jobs SET status='done',exit_code=0,picked_at=?,finished_at=?,output=? WHERE id=41000",
        [gmdate('Y-m-d H:i:s',$now-125),gmdate('Y-m-d H:i:s',$now-110),$output]);
    $body = 'Synthetic historical command';
    repair_test_seed_unknown_job($p,41001,3,$body,$age);
    $manifest = ['version'=>1,'tenant_id'=>1,'agent_id'=>3,'client_id'=>1,'customer_id'=>$customer,'hostname'=>'Fixture computer',
        'evidence_job_id'=>41000,'evidence_payload_sha256'=>hash('sha256',$evidence),'evidence_output_sha256'=>hash('sha256',$output),
        'jobs'=>[41001=>['sha256'=>hash('sha256',$body),'picked_at'=>$p->query('SELECT picked_at FROM jobs WHERE id=41001')->fetchColumn(),
            'description'=>'Synthetic reviewed command']]];
    file_put_contents($root.'/resources/repair_reconciliation_20260917.json',json_encode($manifest,JSON_THROW_ON_ERROR));
    $GLOBALS['CONFIG']['repair_reconciliation']=['enabled'=>true];
}

function fence_settle(PDO $p): void
{
    $p->exec("INSERT INTO agent_metrics_latest VALUES(13,15,UTC_TIMESTAMP())");
    $p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id=13');
    check(in_array(30964,array_map('intval',array_column(repair_settlement_candidates($p),'job_id')),true),
        'refusals leave the historical delivery discoverable for settlement');
    check(repair_settlement_tick($p)['settled'] === 1 && repair_execution_hold_notice($p,13) === null,
        'a fresh post-delivery reboot releases the device and removes its warning');
}

function fence_reconcile(PDO $p): void
{
    $p->exec("INSERT INTO agent_metrics_latest VALUES(3,30,UTC_TIMESTAMP())");
    $p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id=3');
    $fingerprint = fence_transaction($p,static fn()=>repair_reconciliation_context($p,41001,true)['fingerprint']);
    $r = repair_reconciliation_record($p,41001,1,$fingerprint);
    check(!$r['already_recorded'] && repair_execution_hold_notice($p,3) === null && !$p->inTransaction(),
        'the manifest closeout alone releases its original job in a display snapshot');
}

function fence_each_release(PDO $p, callable $exercise): void
{
    foreach ([13,3] as $aid) {
        $before = fence_counts($p,$aid);
        $exercise($aid,false);
        check(fence_counts($p,$aid) === $before, "refusals create no job, native action or execution on device $aid");
    }
    fence_settle($p);
    $exercise(13,true);
    fence_reconcile($p);
    $exercise(3,true);
}

function fence_counts(PDO $p, int $aid): array
{
    return intake_sql($p,'SELECT (SELECT COUNT(*) FROM jobs WHERE agent_id=?),
        (SELECT COUNT(*) FROM repair_executions WHERE tenant_id=1 AND agent_id=?),
        (SELECT COUNT(*) FROM endpoint_shell_actions WHERE tenant_id=1 AND agent_id=?)',[$aid,$aid,$aid])->fetch(PDO::FETCH_NUM);
}

function fence_guard(PDO $p, int $client, string $value): void
{
    intake_sql($p,"INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,tool_restrictions_json,updated_at)
        VALUES(1,?,'fence-staff',?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE tool_restrictions_json=VALUES(tool_restrictions_json)",
        [$client,json_encode(['execution_guard'=>$value],JSON_THROW_ON_ERROR)]);
}

/** Keep the original delivery intact and move only the expiry across the configured deadline. */
function fence_window_expiry(PDO $p, int $job, int $minutes): void
{
    intake_sql($p,'UPDATE jobs SET finished_at=TIMESTAMPADD(MINUTE,?,UTC_TIMESTAMP()-INTERVAL ? DAY) WHERE id=?',
        [$minutes,repair_execution_hold_days(),$job]);
}

function fence_native_meta(array $review): string
{
    return json_encode(['version'=>2,'runtime'=>ENDPOINT_TERMINAL_RUNTIME,'execution_context'=>'system','tty'=>false,
        'authority_kind'=>'staff','fingerprint'=>hash('sha256','synthetic grant'),'review'=>$review+['phase'=>'ready']],JSON_THROW_ON_ERROR);
}

/** A second case has its own authenticated UNKNOWN install and a completed symptom check. */
function fence_adaptive_case(PDO $p, int $aid, int $alert, bool $free): void
{
    require_once $GLOBALS['root'].'/lib/endpoint_terminal_alert.php';
    $q=westy_queue_start($p,1,[$alert],westy_workflow_uuid());
    $i=queue_item($q);
    $sid=westy_diag_session_create($p,1,1,$aid,'Synthetic adaptive case','auto');
    intake_sql($p,"UPDATE westy_alert_queue_items SET status='active',session_id=?,started_at=UTC_TIMESTAMP() WHERE id=?",[$sid,$i['id']]);
    intake_sql($p,'UPDATE westy_alert_queues SET active_item_id=? WHERE id=?',[$i['id'],$q['id']]);
    $i=queue_item($q);
    $session=westy_diag_session_get($p,1,$sid);
    $review=['decision'=>'ordinary','reason'=>'Synthetic approved stage','review_available'=>true,'review_sha256'=>hash('sha256','review')];
    $body='Synthetic case-owned delivery';
    $sha=hash('sha256',$body);
    $saved=json_decode(intake_review('install_updates'),true,flags:JSON_THROW_ON_ERROR)
        + ['tenant_id'=>1,'session_id'=>$sid,'agent_id'=>$aid,'user_id'=>1,'script_sha256'=>$sha,
            'policy_sha256'=>endpoint_terminal_alert_policy($p,$session),'review'=>$review];
    repair_test_seed_unknown_job($p,42001,$aid,$body);
    intake_sql($p,"INSERT INTO westy_diag_probes(session_id,seq,decision,job_id,script,script_sha256,terminal_review_json)
        VALUES(?,1,'approved',42001,?,?,?)",[$sid,$body,$sha,json_encode($saved,JSON_THROW_ON_ERROR)]);
    $probe=(int)$p->lastInsertId();
    intake_sql($p,"INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_kind,owner_token,session_id,
        subject_id,script_sha256,expires_at,delivered_at) VALUES(1,?,?,?,42001,'westy',?,?,?,?,UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()-INTERVAL 2 HOUR)",
        [$aid,$i['client_id'],$i['customer_id'],'native:'.$probe,$sid,$probe,$sha]);
    $generation=(int)$p->lastInsertId();
    $action=md5('fence '.$sid);
    intake_sql($p,"INSERT INTO endpoint_shell_actions(action_id,tenant_id,client_id,agent_id,session_id,subject,actor_scope_json,
        conversation_id,run_id,origin_channel,request_key,request_hash,script_sha256,mode,effect,state,job_id,execution_generation,
        staff_session_id,staff_user_id,created_at,expires_at,claimed_at,started_at,terminal_dispatched_at,finished_at,terminal_json)
        SELECT ?,1,?,?,session_id,subject,actor_scope_json,conversation_id,run_id,'alert',?,?,?,'script',effect,'unknown',42001,?,
        ?,1,created_at,expires_at,claimed_at,started_at,terminal_dispatched_at,finished_at,?
        FROM endpoint_shell_actions WHERE tenant_id=1 AND job_id=30964",[$action,$i['client_id'],$aid,
            substr(hash('sha256','staff-probe:'.$probe),0,32),$sha,$sha,$generation,$sid,fence_native_meta($review)]);
    repair_test_seed_unknown_job($p,42002,$aid,'Synthetic symptom check');
    queue_finish_job(42002);
    intake_sql($p,"INSERT INTO westy_diag_probes(session_id,seq,decision,job_id,script,script_sha256,terminal_review_json)
        VALUES(?,2,'approved',42002,?,?,?)",[$sid,'Synthetic symptom check',hash('sha256','Synthetic symptom check'),intake_review('diagnose')]);
    check(westy_queue_unknown_jobs($p,$i) === [42001], 'the second case owns exactly its own unknown');
    check(westy_adaptive_unknown_continuation($p,$i) === $free,"active adaptive case on $aid respects the other case's hold");
    intake_sql($p,"UPDATE westy_diag_sessions SET status='done',closed_at=UTC_TIMESTAMP() WHERE id=?",[$sid]);
    $session=westy_diag_session_get($p,1,$sid);
    check(westy_adaptive_recovery_prerequisites($p,$session) === ($free?[$probe]:[]),"closing adaptive prerequisites on $aid");
    check(westy_adaptive_unknown_continuation($p,$i) === $free,"closing adaptive case on $aid keeps its own exemption");
}

/** Install the existing queue policy and managed-customer fixture for both test computers. */
function fence_queue_policy(PDO $p): void
{
    mp_test_execute_sql_file($p,mp_test_migration('2026-10-04_westy_tenant_policies.sql'));
    $p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
    $p->exec("UPDATE westy_alert_workflows SET tenant_slug='8west' WHERE tenant_id=1");
    $p->exec('ALTER TABLE clients ADD suite_customer_version INT UNSIGNED NOT NULL DEFAULT 1');
    $p->exec('CREATE TABLE managed_customer_identity_bindings(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
    $p->exec("INSERT INTO managed_customer_identity_bindings SELECT tenant_id,suite_customer_id,CONCAT('fixture-',id) FROM clients WHERE tenant_id=1");
    foreach (['managed_customer_outbox','managed_customer_identity_outbox'] as $table) {
        $p->exec("CREATE TABLE $table(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),source_version INT UNSIGNED,status VARCHAR(16),delivered_at DATETIME)");
        $p->exec("INSERT INTO $table SELECT tenant_id,suite_customer_id,1,'active',UTC_TIMESTAMP() FROM clients WHERE tenant_id=1");
    }
    $GLOBALS['CONFIG']['westy_workflow']['escalation_assignees']['8west']=1;
}

function fence_cron_start(string $root, string $name): array
{
    if (!is_dir($root.'/cron')) mkdir($root.'/cron',0700);
    copy(__DIR__.'/../cron/'.$name.'.php',$root.'/cron/'.$name.'.php');
    // The child opens a separate connection to this test's disposable database.
    file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
    $process=proc_open([PHP_BINARY,'-d','allow_url_fopen=0','-d','disable_functions=curl_init',
        '-d','auto_prepend_file='.__DIR__.'/westy_s1_fixture.php',$root.'/cron/'.$name.'.php'],
        [1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException("Could not run fixture $name");
    return [$process,$pipes];
}

/** Poll through the real authenticated GET using the same disposable database as the dispatcher. */
function fence_agent_poll(string $root, string $token): ?array
{
    if (!is_dir($root.'/public/api')) mkdir($root.'/public/api',0700,true);
    copy(__DIR__.'/../public/api/jobs.php',$root.'/public/api/jobs.php');
    $env = base64_encode(json_encode(['method'=>'GET','auth'=>$token],JSON_THROW_ON_ERROR));
    $proc = proc_open([PHP_BINARY,'-d','auto_prepend_file='.__DIR__.'/westy_s1_fixture.php',
        __DIR__.'/run_page.php',$root.'/public/api/jobs.php',$env],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('Could not launch fixture poll');
    $result = json_decode(fence_cron_result([$proc,$pipes]),true,flags:JSON_THROW_ON_ERROR);
    check($result['ok']===true && array_key_exists('job',$result),'the authenticated poll returned a claim decision');
    return $result['job'];
}

/** Ask the staff JSON endpoint for the counters displayed on each weekly plan. */
function fence_plan_progress(string $root): array
{
    if (!is_dir($root.'/public')) mkdir($root.'/public',0700);
    copy(__DIR__.'/../public/patches_data.php',$root.'/public/patches_data.php');
    file_put_contents($root.'/fence_plan.php', <<<'PHP'
<?php
require __DIR__.'/lib/tenancy.php';
tenant_bind(1);
$_SERVER['HTTPS']='on';
$GLOBALS['s1_fixture_user']=['id'=>1,'tenant_id'=>1,'role'=>'admin'];
require __DIR__.'/public/patches_data.php';
PHP);
    $process=proc_open([PHP_BINARY,'-d','auto_prepend_file='.__DIR__.'/westy_s1_fixture.php',$root.'/fence_plan.php'],
        [1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not read fixture plans');
    $response=json_decode(fence_cron_result([$process,$pipes]),true,flags:JSON_THROW_ON_ERROR);
    check($response['ok']===true,'staff received the plan progress response');
    return array_column($response['rollouts'],null,'id');
}

function fence_cron_result(array $child): string
{
    [$process,$pipes]=$child;
    $output=stream_get_contents($pipes[1]); $error=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    if (proc_close($process)!==0 || trim($error)!=='') throw new RuntimeException('Fixture subprocess failed: '.trim($output.' '.$error));
    return $output;
}
