<?php
/** Actual repair and page writers in the existing private InnoDB repair fixture. CI only. */
declare(strict_types=1);
$host = getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || !in_array($host,['127.0.0.1','localhost'],true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D',$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
require_once __DIR__.'/automation_standing_race_cases.php';
if (($argv[1] ?? '') === 'participant') {
    [,,$schema,$root,$sid] = $argv;
    if (!preg_match('/\A'.preg_quote($base,'/').'_repair_[a-f0-9]{6}\z/D',$schema)
        || realpath(dirname($root)) !== realpath(sys_get_temp_dir()) || !preg_match('/\Amp-repair-[a-f0-9]{12}\z/D',basename($root))) exit(2);
    require_once __DIR__.'/westy_s1_fixture.php';
    require_once "$root/lib/westy_diag_driver.php";
    require_once "$root/lib/westy_case_setup.php";
    tenant_bind(1);
    $p = db();
    if ($p->query('SELECT DATABASE()')->fetchColumn() !== $schema) exit(2);
    $GLOBALS['CONFIG']['westy_queue']['enabled'] = true;
    $s = westy_diag_session_get($p,1,(int)$sid);
    $w = westy_workflow_for_session($p,(int)$sid);
    standing_race_participant($p,false,static fn()=>westy_case_setup_before_repair($p,$s,$w));
    exit;
}
$mode = $argv[1] ?? '';
if (!in_array($mode,['chain','adaptive','stops','rollback','race'],true) || !in_array('--standing',$argv,true)) exit(2);
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';
require_once "$root/lib/westy_case_setup.php";
repair_test_queue_policy($p,$customer);
mp_test_execute_sql($p, "ALTER TABLE clients ADD name VARCHAR(160), ADD UNIQUE KEY fixture_client(tenant_id,id);
    ALTER TABLE agents ADD hostname VARCHAR(160), ADD display_name VARCHAR(160), ADD policy_etag CHAR(12);
    ALTER TABLE policies ADD name VARCHAR(160), ADD description TEXT;
    ALTER TABLE scripts ADD created_by INT UNSIGNED NULL, ADD UNIQUE KEY fixture_script_key(tenant_id,catalog_key);
    ALTER TABLE automation_v2_policies DROP FOREIGN KEY fk_autov2policy_automation;
    ALTER TABLE automations MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT, ADD created_by INT UNSIGNED NULL;
    ALTER TABLE automation_v2_policies ADD CONSTRAINT fk_autov2policy_automation FOREIGN KEY (automation_id)
        REFERENCES automations(id) ON DELETE CASCADE ON UPDATE RESTRICT;
    CREATE TABLE sites(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL);
    CREATE TABLE device_groups(id INT UNSIGNED PRIMARY KEY,client_id INT UNSIGNED NOT NULL);
    UPDATE clients SET name='Synthetic north office' WHERE id=1;
    UPDATE policies SET name='Device monitoring',description='' WHERE id=1;
    INSERT INTO policies(id,tenant_id,doc_json,name,description) VALUES(2,1,'{}','Client monitoring','');
    INSERT INTO policy_assignments VALUES(2,1,2,'client',1,100,1);");
foreach (['2026-11-19_client_autonomy.sql','2026-11-19_westy_admin_actions.sql','2026-11-20_westy_case_log.sql',
    '2026-11-21_recipe_prestate.sql'] as $file) {
    mp_test_execute_sql_file($p,mp_test_migration($file));
}
$rule = 'svc_running:Audiosrv';
$catalogKey = westy_repair_recipe($rule)['catalog_key'];
$p->prepare("UPDATE alerts SET rule_key=?,metric_key='svc_running',instance='Audiosrv',compare_op='lt',threshold=1 WHERE id=1")->execute([$rule]);
$p->exec("UPDATE policies SET doc_json=JSON_SET(doc_json,'$.monitor_services',JSON_ARRAY('Spooler','Audiosrv')) WHERE id=1");
$q = repair_test_selected_queue($p,$customer,1,$rule,'Synthetic audio alert');
$p->exec("UPDATE client_autonomy_policies SET level_c1='auto',revision=4,reason='Synthetic test choice' WHERE tenant_id=1 AND client_id=1");
$createCase = static function (int $n) use ($p,$customer,$q,$rule): array {
    $id = westy_workflow_uuid();
    $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,compare_op,threshold,opened_at)
        VALUES(?,1,?,'svc_running','Audiosrv','critical','open','lt',1,UTC_TIMESTAMP())")->execute([$n,$rule]);
    $p->prepare("INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id,status,workflow_key) VALUES(?,1,1,1,'active',?)")->execute([$n,$id]);
    $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,ticket_id)
        VALUES(?,1,?,1,?,'8west',?,'working',?)")->execute([$id,$n,$n,$customer,$n]);
    $p->prepare("INSERT INTO westy_alert_queue_items(id,tenant_id,queue_id,position,alert_id,agent_id,client_id,customer_id,rule_key,device_name,
        alert_message,status,session_id,started_at) VALUES(?,1,?,?,?,1,1,?,?,'Fixture computer','Synthetic alert','active',?,UTC_TIMESTAMP())")
        ->execute([$n,$q,$n,$n,$customer,$rule,$n]);
    return [westy_diag_session_get($p,1,$n),westy_workflow_for_session($p,$n)];
};
$s = westy_diag_session_get($p,1,1);
$w = westy_workflow_for_session($p,1);
$ledger = static fn()=>$p->query("SELECT action FROM ai_actions WHERE session_id IS NOT NULL AND action_class IN ('A1','A2') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$copies = static function () use ($p,$catalogKey):int {
    $st = $p->prepare('SELECT COUNT(*) FROM scripts WHERE tenant_id=1 AND catalog_key=?');
    $st->execute([$catalogKey]);
    return (int)$st->fetchColumn();
};
$tick = static fn()=>westy_case_setup_before_repair($p,$s,$w);
if ($mode === 'chain' || $mode === 'adaptive') {
    $drive = static fn() => westy_repair_step($p,$s);
    if ($mode === 'adaptive') {
        $p->exec("ALTER TABLE agents ADD os_version VARCHAR(80), ADD last_user VARCHAR(80);
            ALTER TABLE westy_diag_probes ADD seq INT, ADD hypothesis TEXT, ADD explanation TEXT, ADD class VARCHAR(20),
                ADD result_excerpt TEXT, ADD created_at DATETIME, ADD decided_at DATETIME;
            UPDATE agents SET agent_version='1.26.9' WHERE id=1");
        foreach (['desktop_interactive_sessions_v1.sql','endpoint_shell_v1.sql','endpoint_terminal_v2.sql'] as $file) {
            mp_test_execute_sql_file($p,mp_test_migration($file));
        }
        s3_fixture_shell($p);
        $presence = $p->prepare("INSERT INTO endpoint_shell_presence(session_id,tenant_id,agent_id,policy_version,last_seen_at)
            VALUES(?,1,1,2,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_seen_at=UTC_TIMESTAMP()");
        $poll = static function () use ($p,$presence): ?string {
            $presence->execute([substr(hash('sha256','terminal-service:1:1'),0,32)]);
            return diag_poll_step($p,1,1,westy_diag_session_get($p,1,1),true);
        };
        $drive = static fn() => $poll() === null;
        $execution = static fn() => $p->query("SELECT (SELECT COUNT(*) FROM jobs), (SELECT COUNT(*) FROM westy_diag_probes),
            (SELECT COUNT(*) FROM westy_repair_attempts), (SELECT COUNT(*) FROM westy_queue_approvals),
            (SELECT COUNT(*) FROM automation_runs), (SELECT COUNT(*) FROM endpoint_shell_actions)")->fetch(PDO::FETCH_NUM);
        $before = $execution();
    }
    $decisions = $p->query('SELECT * FROM automation_approval_decisions ORDER BY id')->fetchAll();
    check($drive() && $copies() === 1 && $ledger() === ['catalog_import'],'driver tick 1 imports');
    check($drive() && $ledger() === ['catalog_import','automation_create'],'driver tick 2 creates');
    $target = $p->prepare('SELECT a.* FROM automations a JOIN scripts s ON s.id=a.script_id AND s.tenant_id=a.tenant_id
        WHERE a.tenant_id=1 AND s.catalog_key=?');
    $target->execute([$catalogKey]); $created = $target->fetch();
    check((int)$created['is_enabled'] === 0 && $created['scope_type'] === 'client' && (int)$created['scope_id'] === 1,'new client fix starts off');
    check($drive() && $ledger() === ['catalog_import','automation_create','automation_enable'],'driver tick 3 enables');
    $choices = westy_repair_choices($p,$w);
    check(array_column($choices,'automation_id') === [(int)$created['id']], 'tick 4 finds the new fix through real dispatch preview');
    check($p->query('SELECT * FROM automation_approval_decisions ORDER BY id')->fetchAll() === $decisions,'case never records a human decision');
    check(!$tick() && count($ledger()) === 3,'idempotent at the spent client cap');
    if ($mode === 'adaptive') {
        check($execution() === $before,'adaptive setup creates no probe, approval, attempt, run, job or native action');
        $plan = westy_adaptive_plan($p,$s,diag_load_agent($p,1,1));
        check(($plan['stage']['name'] ?? null) === 'assess','the same session still plans its first assessment with the enabled fix');
        // Stop at the diagnostic budget check so the fourth poll cannot contact a provider or a device.
        $GLOBALS['CONFIG']['ai']['rate_limit'] = 1;
        mp_audit_write($p,1,1,1,'assistant_diag','Synthetic diagnostic budget sample.','',true);
        check(str_contains((string)$poll(),'assistant rate limit') && $execution() === $before && count($ledger()) === 3,
            'fourth poll advances diagnostics despite a real runnable recipe and leaves the recipe unselected');
        exit;
    }
    setup_test_verify_monitor($p,$other,$w,'spent cap');
    exit;
}
if ($mode === 'stops') {
    $staff = (int)ai_staff_member($p,'l1_tech')['id'];
    $seed = static function (PDO $db, ?int $client, ?int $sid=null, array $detail=[]) use ($staff): void {
        $db->prepare("INSERT INTO ai_actions(tenant_id,ai_staff_id,actor_key,client_id,session_id,phase,action_class,action,detail)
            VALUES(1,?,'ai-staff:fixture',?,?,'recorded','A1','catalog_import',?)")->execute([$staff,$client,$sid,json_encode($detail,JSON_THROW_ON_ERROR)]);
    };
    $serial = 10;
    $setupCounts = static fn()=>[$copies(),$ledger(),$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
        $p->query('SELECT COUNT(*) FROM westy_case_log_entries')->fetchColumn()];
    foreach (['config','intake','queue','role','client','case cap','tenant cap','client cap'] as $condition) {
        [$session,$workflow] = $createCase(++$serial);
        $p->prepare("UPDATE westy_alert_queues SET status='running',active_item_id=? WHERE tenant_id=1")->execute([$serial]);
        $p->exec('UPDATE westy_automatic_intake SET stopped=0 WHERE tenant_id=1');
        $p->exec("UPDATE ai_staff_members SET status='active' WHERE tenant_id=1 AND role_key='l1_tech'");
        $p->exec('UPDATE client_autonomy_policies SET stopped_at=NULL WHERE tenant_id=1 AND client_id=1');
        unset($GLOBALS['CONFIG']['ai_staff']['caps']['settings_tenant_day']);
        $GLOBALS['CONFIG']['ai_staff']['enabled'] = true;
        if ($condition === 'tenant cap') $GLOBALS['CONFIG']['ai_staff']['caps']['settings_tenant_day'] = count($ledger()) + 1;
        $crossed = false;
        $before = static function (string $sql) use ($condition,$other,&$crossed,$seed,$serial,$workflow): void {
            if ($crossed || !preg_match('/SELECT status FROM tenants WHERE id\s*=\s*\? FOR UPDATE/i',$sql)) return;
            $crossed = true;
            mp_active_tenant_write($other,1,static function (PDO $db) use ($condition,$seed,$serial,$workflow): void {
                switch ($condition) {
                    // Config is request-local. The independent transaction supplies the fixture
                    // value, then the suspended request changes its own cfg() input at this barrier.
                    case 'config': $GLOBALS['CONFIG']['ai_staff']['enabled'] = (bool)$db->query('SELECT 0')->fetchColumn(); break;
                    case 'intake': $db->exec("INSERT INTO westy_automatic_intake(tenant_id,revision,after_alert_id,stopped,updated_at)
                        VALUES(1,1,0,1,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE stopped=1"); break;
                    case 'queue': $db->exec("UPDATE westy_alert_queues SET status='stopped' WHERE tenant_id=1"); break;
                    case 'role': $db->exec("UPDATE ai_staff_members SET status='stopped' WHERE tenant_id=1 AND role_key='l1_tech'"); break;
                    case 'client': $db->exec('UPDATE client_autonomy_policies SET stopped_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND client_id=1'); break;
                    case 'case cap': $seed($db,1,$serial,['case'=>$workflow['id'],'step'=>'import']); break;
                    case 'tenant cap': $seed($db,null); break;
                    case 'client cap': $seed($db,1); $seed($db,1); break;
                }
            });
        };
        $prior = $setupCounts();
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StandingRaceStatement::class,[$before,static function(){}]]);
        check(!westy_case_setup_before_repair($p,$session,$workflow) && $crossed && $copies() === 0,$condition.' committed between discovery and write');
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]);
        $notes = $p->prepare('SELECT step_key FROM westy_case_log_entries WHERE tenant_id=1 AND case_id=?');
        $notes->execute([$workflow['id']]);
        check($notes->fetchAll(PDO::FETCH_COLUMN) === (in_array($condition,['tenant cap','client cap'],true) ? ['setup:import:suggested'] : []),
            $condition.' produces only its allowed case evidence');
        if (in_array($condition,['config','intake','queue','role','client'],true)) {
            check($setupCounts() === $prior,$condition.' leaves the setting, ledger, audit and log untouched');
        }
    }
    setup_test_verify_monitor($p,$other,$w,'ordinary failure');
    exit;
}

if ($mode === 'rollback') {
    $auditCount = static fn()=>(int)$p->query("SELECT COUNT(*) FROM audit_log WHERE tenant_id=1 AND action='catalog_import'")->fetchColumn();
    $auditBefore = $auditCount();
    foreach (['ai_actions','audit_log','westy_case_log_entries'] as $index=>$table) {
        $id = 20+$index;
        [$session,$workflow] = $createCase($id);
        $p->prepare('UPDATE westy_alert_queues SET active_item_id=? WHERE tenant_id=1')->execute([$id]);
        $p->exec("CREATE TRIGGER setup_fixture_failure BEFORE INSERT ON $table FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic evidence failure'");
        try {
            check(!westy_case_setup_before_repair($p,$session,$workflow) && $copies() === 0
                && !$ledger() && $auditCount() === $auditBefore,$table.' failure rolls back the real setting and evidence');
            $kinds = $p->prepare('SELECT kind FROM westy_case_log_entries WHERE tenant_id=1 AND case_id=?');
            $kinds->execute([$workflow['id']]);
            check($kinds->fetchAll(PDO::FETCH_COLUMN) === [],$table.' failure leaves the case unmarked for a retry');
        } finally { $p->exec('DROP TRIGGER setup_fixture_failure'); }
    }
    // Force a real statement-only InnoDB timeout inside the optional log helper's savepoint.
    $p->exec('CREATE TABLE setup_fixture_barrier(id INT PRIMARY KEY,n INT) ENGINE=InnoDB');
    $p->exec('INSERT INTO setup_fixture_barrier VALUES(1,0)');
    $p->exec('CREATE TRIGGER setup_fixture_wait BEFORE INSERT ON westy_case_log_entries FOR EACH ROW
        UPDATE setup_fixture_barrier SET n=n+1 WHERE id=1');
    $p->exec('SET SESSION innodb_lock_wait_timeout=1');
    $other->beginTransaction();
    try {
        $other->query('SELECT id FROM setup_fixture_barrier WHERE id=1 FOR UPDATE')->fetchColumn();
        try { $saved = westy_case_setup_before_repair($p,$session,$workflow); }
        catch (PDOException $e) { if (!westy_stop_retryable_database_error($e)) throw $e; $saved = false; }
        check(!$saved && !$p->inTransaction() && $copies() === 0 && !$ledger() && $auditCount() === $auditBefore,
            'native case-log timeout leaves no setting, ledger, audit or partial transaction');
    } finally { $other->rollBack(); }
    check(westy_case_setup_before_repair($p,$session,$workflow) && $copies() === 1 && $ledger() === ['catalog_import'],
        'the same step can retry after releasing the timed-out case-log row');
    $other->beginTransaction();
    try {
        $busy = $other->prepare('SELECT id FROM scripts WHERE tenant_id=1 AND catalog_key=? FOR UPDATE');
        $busy->execute([$catalogKey]); $busy->fetchColumn();
        setup_test_refused_with_held_script($p,$createCase,$ledger);
        $p->prepare('UPDATE westy_alert_queues SET active_item_id=? WHERE tenant_id=1')->execute([$session['id']]);
        try {
            westy_case_setup_before_repair($p,$session,$workflow);
            check(false,'a busy script must defer the create');
        } catch (PDOException $e) {
            check(westy_stop_retryable_database_error($e) && (int)($e->getPrevious()->errorInfo[1] ?? 0) === 3572
                && $ledger() === ['catalog_import'],'a parent or script editor causes NOWAIT, with no permanent refusal');
        }
    } finally { $other->rollBack(); }
    check(westy_case_setup_before_repair($p,$session,$workflow) && $ledger() === ['catalog_import','automation_create'],
        'the create succeeds after the competing script editor releases the row');
    setup_test_verify_monitor($p,$other,$w,'lock timeout');
    exit;
}

// Both cases discover the same missing result. While case one holds the tenant, the second
// request blocks on it. Rotate the selection after the first receipt, before releasing the
// tenant, so both pass the real selected-item gate at their own turn.
[$secondSession] = $createCase(2);
$live = null;
$pipes = [];
$cleanup = static function () use (&$live,&$pipes): void {
    if (!is_resource($live)) return;
    proc_terminate($live);
    foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    proc_close($live); $live = null;
};
register_shutdown_function($cleanup);
try {
    foreach (['import','create'] as $attempt) {
        $p->exec('UPDATE westy_alert_queues SET active_item_id=1 WHERE tenant_id=1');
        $after = static function (string $sql) use ($p,$other,$root,$schema,$secondSession,&$live,&$pipes): void {
            if ($live === null && preg_match('/SELECT status FROM tenants WHERE id\s*=\s*\? FOR UPDATE/i',$sql)) {
                $live = proc_open([PHP_BINARY,__FILE__,'participant',$schema,$root,(string)$secondSession['id']],
                    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                if (!is_resource($live)) throw new RuntimeException('Could not open second setup request');
                stream_set_timeout($pipes[1],10);
                if (trim((string)fgets($pipes[1])) !== 'WAITING') throw new RuntimeException('Second request did not reach the tenant lock');
                $wait = $other->prepare("SELECT COUNT(*) FROM performance_schema.data_lock_waits w
                    JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID
                    WHERE l.OBJECT_SCHEMA=? AND l.OBJECT_NAME='tenants'");
                $deadline = microtime(true) + 4;
                do {
                    $wait->execute([$schema]);
                    $waiting = (int)$wait->fetchColumn() > 0;
                    if (!$waiting) usleep(10000);
                } while (!$waiting && microtime(true) < $deadline);
                check($waiting,'observed concurrent setup waiting on the InnoDB tenant row');
            }
            if (str_contains($sql,'SELECT entry_sha256 FROM westy_case_log_entries')) {
                $p->exec('UPDATE westy_alert_queues SET active_item_id=2 WHERE tenant_id=1');
            }
        };
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StandingRaceStatement::class,[static function(){},$after]]);
        $won = $tick();
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]);
        check($won && is_resource($live),'first case completed '.$attempt);
        fclose($pipes[0]); $result = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
        $code = proc_close($live); $live = null;
        check($code === 0 && $errors === '' && json_decode($result,true,4,JSON_THROW_ON_ERROR) === ['ok'=>false],
            'second eligible case did not duplicate or advance '.$attempt);
        check(count($ledger()) === ($attempt === 'import' ? 1 : 2) && $copies() === 1,'one setting and receipt per contended step');
    }
} finally { $cleanup(); }
setup_test_verify_monitor($p,$other,$w,'concurrent Stop');

/** The editor on the second connection already holds the candidate script exclusively. */
function setup_test_refused_with_held_script(PDO $p, Closure $createCase, Closure $ledger): void
{
    [$legacy,$legacyWorkflow] = $createCase(41);
    $p->exec('UPDATE westy_alert_queue_items SET session_id=NULL WHERE tenant_id=1 AND id=41');
    $receipts = $ledger();
    $audits = $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    $notes = $p->prepare('SELECT step_key FROM westy_case_log_entries WHERE tenant_id=1 AND case_id=? ORDER BY seq');
    $lockingReads = [];
    $trace = static function (string $sql) use (&$lockingReads): void {
        if (preg_match('/\b(?:FOR (?:UPDATE|SHARE)|LOCK IN SHARE MODE)\b/i',$sql)) $lockingReads[] = $sql;
    };
    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StandingRaceStatement::class,[$trace,static function () {}]]);
    try {
        check(!westy_case_setup_before_repair($p,$legacy,$legacyWorkflow) && $lockingReads === [] && !$p->inTransaction(),
            'legacy session with an edited script performs no locking read or setup transaction');
        $notes->execute([$legacyWorkflow['id']]);
        check($notes->fetchAll(PDO::FETCH_COLUMN) === [],'legacy session writes no case line');
        foreach ([42=>'staff',43=>'authority'] as $id=>$reason) {
            [$s,$w] = $createCase($id);
            $p->prepare('UPDATE westy_alert_queues SET active_item_id=? WHERE tenant_id=1')->execute([$id]);
            if ($reason === 'staff') $GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day'] = 0;
            else $p->exec("UPDATE client_autonomy_policies SET level_c1='propose' WHERE tenant_id=1 AND client_id=1");
            $lockingReads = [];
            check(!westy_case_setup_before_repair($p,$s,$w) && $lockingReads !== []
                && !preg_grep('/NOWAIT|\b(?:scripts|automations)\b/i',$lockingReads),
                $reason.' refusal with a held script performs no locked target lookup');
            $notes->execute([$w['id']]);
            check($notes->fetchAll(PDO::FETCH_COLUMN) === ['setup:create:suggested'],
                $reason.' refusal records the discovered create suggestion while the editor still holds the script');
            unset($GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day']);
        }
        check($ledger() === $receipts && $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === $audits
            && $p->query("SELECT COUNT(*) FROM automations WHERE name LIKE 'Westy:%'")->fetchColumn() == 0,
            'refused and unqueued cases add no fix, ledger or settings audit');
    } finally {
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]);
        unset($GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day']);
        $p->exec("UPDATE client_autonomy_policies SET level_c1='auto' WHERE tenant_id=1 AND client_id=1");
    }
}

/** A real delivered service job, with the same sustained recovery evidence as the repair suite. */
function setup_test_recovered_case(PDO $p, array $w): int
{
    $rule = 'svc_running:Audiosrv';
    $key = westy_repair_recipe($rule)['catalog_key'];
    // Other scenarios in this private schema have finished. Leave one active alert and queue item.
    $p->exec("UPDATE westy_alert_queues SET active_item_id=1 WHERE tenant_id=1;
        UPDATE westy_alert_queue_items SET status='verified' WHERE tenant_id=1 AND id<>1;
        UPDATE westy_diag_sessions SET status='done' WHERE tenant_id=1 AND id<>1;
        UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP() WHERE agent_id=1 AND id<>1;
        UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id=1");
    // New selections in production persist this hash, which exercises the locked policy
    // read inside queue readiness even after the alert resolves.
    mp_active_tenant_write($p,1,static function (PDO $db): void {
        $item = westy_queue_item_for_session($db,1);
        $hash = westy_queue_rule_hash(westy_queue_context($db,$item));
        $db->prepare('UPDATE westy_alert_queue_items SET rule_sha256=? WHERE tenant_id=1 AND id=?')->execute([$hash,$item['id']]);
    });
    $target = $p->prepare("SELECT a.id,a.is_enabled FROM automations a JOIN scripts s ON s.id=a.script_id AND s.tenant_id=a.tenant_id
        WHERE a.tenant_id=1 AND s.catalog_key=? AND a.scope_type='client' AND a.scope_id=1");
    $target->execute([$key]);
    $fix = $target->fetch();
    if (!$fix) {
        // The Stop suite ends with an empty library and spent caps. Set up its repair as an operator.
        $index = mp_catalog_owned_rows_index($p->query('SELECT * FROM scripts')->fetchAll(),1);
        $plan = mp_catalog_import_plan(mp_builtin_script_catalog(),[$key],$index);
        check(mp_catalog_import($p,$plan,1,1)['created'] === 1,'fixture operator imports the service repair');
        $script = $p->prepare('SELECT id FROM scripts WHERE tenant_id=1 AND catalog_key=?');
        $script->execute([$key]);
        $saved = automation_save_routed(['automation_mode'=>'v2','name'=>'Fixture audio repair','scope_type'=>'client',
            'scope_id'=>1,'script_id'=>(int)$script->fetchColumn(),'match_rule'=>$rule,'match_severity'=>'any'],1);
        check($saved['ok'],'fixture operator creates the client repair through the normal writer');
        $target->execute([$key]); $fix = $target->fetch();
    }
    if (!(int)$fix['is_enabled']) check(automation_set_enabled((int)$fix['id'],true)['ok'],'fixture repair passes the normal page enable gate');
    check(westy_repair_step($p,westy_diag_session_get($p,1,1)),'selected service repair dispatches');
    $job = (int)$p->query('SELECT job_id FROM automation_runs WHERE agent_id=1 AND alert_id=1')->fetchColumn();
    $p->beginTransaction();
    try {
        check($job > 0 && repair_execution_claim($p,$job,1),'service repair is claimed');
        $p->commit();
    } finally { if ($p->inTransaction()) $p->rollBack(); }
    repair_test_recovered_job($p,$w,$job,$rule,1.0,'MP-PRESTATE-V1 {"name":"Audiosrv","status":"Stopped","start_type":"Automatic"}');
    return $job;
}

function setup_test_verify_monitor(PDO $p, PDO $other, array $w, string $scenario): void
{
    $job = setup_test_recovered_case($p,$w);
    $healRows = static function (PDO $db) use ($w): array {
        $attempt = $db->prepare('SELECT * FROM westy_repair_attempts WHERE tenant_id=1 AND workflow_id=?');
        $attempt->execute([$w['id']]);
        return [$attempt->fetch(),$db->query('SELECT * FROM westy_diag_sessions WHERE tenant_id=1 AND id=1')->fetch(),
            $db->query('SELECT * FROM westy_alert_workflows WHERE tenant_id=1 AND session_id=1')->fetch()];
    };
    $monitorRows = static fn(PDO $db)=>[
        $db->query('SELECT doc_json FROM policies WHERE tenant_id=1 AND id=2')->fetchColumn(),
        $db->query("SELECT id FROM ai_actions WHERE tenant_id=1 AND action='policy_monitor_add'")->fetchAll(),
        $db->query("SELECT id FROM audit_log WHERE tenant_id=1 AND action='policy_save'")->fetchAll(),
        $db->query("SELECT step_key FROM westy_case_log_entries WHERE tenant_id=1 AND step_key LIKE 'setup:monitor%'")->fetchAll(PDO::FETCH_COLUMN),
    ];
    $discoverySql = 'SELECT s.id,s.tenant_id,s.user_id,s.agent_id,s.ai_staff_id,s.workflow_key';
    $seen = 0;
    $observe = static function (string $sql) use ($discoverySql,&$seen): void { if (str_contains($sql,$discoverySql)) $seen++; };
    $before = $monitorRows($other);
    $p->beginTransaction();
    try {
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StandingRaceStatement::class,[$observe,static function () {}]]);
        check(westy_repair_reconcile($p,$w)['state'] === 'verified' && $p->inTransaction() && $seen === 0
            && $monitorRows($p) === $before && $healRows($other)[0]['state'] === 'dispatched',
            'caller-owned verification never invokes the monitor and remains private until commit');
    } finally { $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]); $p->rollBack(); }

    // Snapshot the unmodified heal from the second connection immediately before setup. This
    // compares the actual UUID, timestamps, evidence and message without any clock normalization.
    $committed = null;
    $atLock = false;
    $GLOBALS['race_lock_errors'] = 0;
    $barrier = static function (string $sql) use ($p,$other,$discoverySql,$healRows,$scenario,&$committed,&$atLock): void {
        if ($committed === null && str_contains($sql,$discoverySql) && !$p->inTransaction()) {
            $committed = $healRows($other);
        }
        if ($committed === null || $atLock || !preg_match('/SELECT status FROM tenants WHERE id\s*=\s*\? FOR UPDATE/i',$sql)) return;
        $atLock = true;
        if ($scenario === 'concurrent Stop') {
            mp_active_tenant_write($other,1,static fn(PDO $db)=>$db->exec(
                'UPDATE client_autonomy_policies SET stopped_at=UTC_TIMESTAMP() WHERE tenant_id=1 AND client_id=1'));
        } elseif ($scenario === 'lock timeout') {
            $other->beginTransaction();
            $other->query('SELECT id FROM policies WHERE tenant_id=1 AND id=2 FOR UPDATE')->fetchColumn();
        } elseif ($scenario === 'ordinary failure') {
            throw new RuntimeException('Synthetic monitor failure after verification committed');
        }
    };
    $p->exec('SET SESSION innodb_lock_wait_timeout=1');
    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StandingRaceStatement::class,[$barrier,static function () {}]]);
    try { $result = westy_repair_reconcile($p,$w); }
    finally {
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]);
        if ($other->inTransaction()) $other->rollBack();
    }
    check($atLock && $committed !== null && $committed === $healRows($other) && !$p->inTransaction(),
        $scenario.' leaves the committed attempt, session close and resolve rows byte-identical');
    [$attempt,$session,$workflow] = $committed;
    $proof = json_decode($workflow['pending_payload'],true,32,JSON_THROW_ON_ERROR);
    $expected = [];
    foreach (['state','reason','healthy_since','last_evidence_at','verified_at'] as $field) $expected[$field] = $attempt[$field];
    check($result === $expected && $result['state'] === 'verified' && $session['status'] === 'done' && $session['closed_at'] !== null
        && $proof['action'] === 'resolve' && $proof['job_id'] === $job
        && $other->query('SELECT status FROM westy_alert_queue_items WHERE tenant_id=1 AND id=1')->fetchColumn() === 'active',
        $scenario.' returns the original result and resolve message while the item is active');
    if ($scenario === 'spent cap') {
        $before[3][] = 'setup:monitor:suggested';
        check(str_contains($p->query("SELECT summary FROM westy_case_log_entries WHERE tenant_id=1 AND step_key='setup:monitor:suggested'")->fetchColumn(),
            'daily settings limit for this client'),'three actual setup steps consume the monitor budget');
    }
    check($monitorRows($p) === $before,$scenario.' leaves exactly the permitted policy and receipts');
    if ($scenario === 'lock timeout') check($GLOBALS['race_lock_errors'] === 1,'real retryable monitor timeout is swallowed after the verify commit');
    if ($scenario === 'concurrent Stop') {
        check($other->query('SELECT stopped_at FROM client_autonomy_policies WHERE tenant_id=1 AND client_id=1')->fetchColumn() !== null,
            'second connection committed the Stop before the hook acquired its tenant lock');
        $other->exec('UPDATE client_autonomy_policies SET stopped_at=NULL WHERE tenant_id=1 AND client_id=1');
    }
    $seen = 0;
    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StandingRaceStatement::class,[$observe,static function () {}]]);
    try { check(westy_repair_reconcile($p,$w)['state'] === 'verified' && $seen === 0,'an already verified poll never triggers the monitor'); }
    finally { $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]); }
    if (in_array($scenario,['lock timeout','concurrent Stop'],true)) {
        $other->exec("INSERT INTO agents(id,tenant_id,client_id,os_name) VALUES(83,1,1,'Microsoft Windows 10 Pro')");
        $order = [];
        $recordLock = static function (string $sql) use (&$order): void {
            if (!str_contains($sql,'FOR UPDATE')) return;
            foreach (['policy'=>'SELECT id,doc_json FROM policies','assignments'=>'SELECT id,scope_type,scope_id FROM policy_assignments',
                'queue rule'=>'SELECT pa.id AS assignment_id','client agents'=>'SELECT os_name FROM agents'] as $name=>$query) {
                if (str_contains($sql,$query) && !in_array($name,$order,true)) $order[] = $name;
            }
        };
        $peerLocked = false;
        $probe = static function (string $sql) use ($other,&$peerLocked): void {
            if (!str_contains($sql,'SELECT os_name FROM agents') || !str_contains($sql,'FOR UPDATE')) return;
            $other->beginTransaction();
            try {
                $other->query('SELECT id FROM agents WHERE id=83 FOR UPDATE NOWAIT')->fetchColumn();
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 3572) throw $e;
                $peerLocked = true;
            } finally { $other->rollBack(); }
        };
        $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StandingRaceStatement::class,[$recordLock,$probe]]);
        try {
            check(westy_case_setup_after_repair($p,$w) && json_decode($monitorRows($p)[0],true)['monitor_services'] === ['Audiosrv'],
                'positive control adds the service after releasing '.$scenario);
            check($order === ['policy','assignments','client agents','queue rule'] && $peerLocked,
                'monitor holds the second workstation after the private policy and assignments, before the queued rule hash');
        } finally { $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]); }
    }
}
