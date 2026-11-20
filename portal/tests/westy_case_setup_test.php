<?php
/** Real setup, queue, Stop, autonomy, page writers, audit, ledger and case log on a private SQLite database. */
declare(strict_types=1);
require __DIR__.'/westy_admin_actions_sqlite_fixture.php';
[$p,$root] = wa_sqlite_settings_fixture();
foreach (['westy_case_setup','westy_case_log','westy_workflow','westy_workflow_policy','westy_workflow_learning',
    'westy_queue_policy','westy_workflow_continuation','westy_repair_continuation','westy_adaptive','westy_autonomy',
    'westy_probe_policy','westy_sponsor','westy_routes','westy_alert_queue','westy_repair','repair_execution',
    'repair_observation','automation_dispatch','endpoint_shell_policy','endpoint_terminal_policy','alerts','capabilities'] as $lib) {
    if (!copy(__DIR__."/../lib/$lib.php", "$root/lib/$lib.php")) throw new RuntimeException('Missing fixture dependency '.$lib);
}
require_once "$root/lib/westy_repair.php";
require_once "$root/lib/westy_case_setup.php";
require_once "$root/lib/ai.php";
// Only the unrelated assistant configuration fingerprint is synthetic. Queue permission still uses
// the normal decision-range reader and resolver, independent of the fix and its script.
function ai_assistant_material(): array { return ['fixture'=>1]; }
function ai_assistant_fingerprint(array $m): string { return hash('sha256', json_encode($m, JSON_THROW_ON_ERROR)); }
const MP_ASSISTANT_SUBJECT_ID = 1;
const SETUP_CASE = '20000000-0000-4000-8000-000000000001';
const SETUP_CUSTOMER = '10000000-0000-4000-8000-000000000001';
const SETUP_RULE = 'svc_running:Audiosrv';
$p->exec("ALTER TABLE tenants ADD slug TEXT DEFAULT '8west';
    ALTER TABLE clients ADD suite_customer_id TEXT;
    ALTER TABLE clients ADD suite_customer_version INTEGER DEFAULT 1;
    ALTER TABLE users ADD westy_permission TEXT DEFAULT 'auto';
    ALTER TABLE agents ADD os_name TEXT DEFAULT 'Windows';
    ALTER TABLE agents ADD agent_version TEXT DEFAULT '1.25.0';
    ALTER TABLE agents ADD capabilities_json TEXT DEFAULT '[\"powershell_jobs\"]';
    ALTER TABLE agents ADD last_seen_at TEXT;
    UPDATE agents SET last_seen_at=CURRENT_TIMESTAMP;
    CREATE TABLE alerts(id INTEGER PRIMARY KEY,agent_id INT,status TEXT,rule_key TEXT,message TEXT,detail TEXT);
    CREATE TABLE westy_diag_sessions(id INTEGER PRIMARY KEY,tenant_id INT,user_id INT,agent_id INT,ai_staff_id INT,
        workflow_key TEXT,status TEXT,problem TEXT,report TEXT);
    CREATE TABLE westy_alert_workflows(id TEXT PRIMARY KEY,tenant_id INT,session_id INT,agent_id INT,alert_id INT,customer_id TEXT,
        remote_state TEXT,pending_payload TEXT,attempts INT,ticket_text TEXT,log_sha256 TEXT,log_sealed_seq INT,log_sealed_at TEXT,qa_state TEXT);
    CREATE TABLE westy_repair_attempts(tenant_id INT,workflow_id TEXT,automation_run_id INT,state TEXT);
    CREATE TABLE westy_alert_queues(id TEXT PRIMARY KEY,tenant_id INT,user_id INT,active_tenant INT,active_item_id INT,status TEXT);
    CREATE TABLE westy_alert_queue_items(id INTEGER PRIMARY KEY,tenant_id INT,queue_id TEXT,session_id INT,agent_id INT,
        alert_id INT,client_id INT,customer_id TEXT,rule_key TEXT,rule_sha256 TEXT,status TEXT,device_name TEXT,alert_message TEXT);
    CREATE TABLE westy_queue_approvals(id INTEGER PRIMARY KEY,tenant_id INT);
    CREATE TABLE westy_case_log_entries(tenant_id INT,case_id TEXT,seq INT,step_key TEXT,occurred_at TEXT,actor_type TEXT,
        ai_staff_id INT,user_id INT,actor_key TEXT,kind TEXT,summary TEXT,cause_code TEXT,evidence_ref TEXT,milepost_ref TEXT,
        evidence_sha256 TEXT,customer_visible INT,entry_sha256 TEXT,UNIQUE(tenant_id,case_id,step_key),UNIQUE(tenant_id,case_id,seq));
    CREATE TABLE westy_case_log_outbox(tenant_id INT,payload TEXT);
    CREATE TABLE westy_diag_probes(id INTEGER PRIMARY KEY,session_id INT,script TEXT,result_excerpt TEXT,explanation TEXT);
    CREATE TABLE jobs(id INTEGER PRIMARY KEY,agent_id INT,output TEXT);
    CREATE TABLE client_autonomy_consents(tenant_id INT,client_id INT,classes TEXT,effective_at TEXT,expires_at TEXT,revoked_at TEXT);
    CREATE TABLE automation_standing_policy(tenant_id INT PRIMARY KEY,revision INT,enabled INT,max_risk TEXT,set_by_user_id INT,set_at TEXT);
    CREATE TABLE managed_customer_identity_bindings(tenant_id INT,suite_customer_id TEXT);
    CREATE TABLE managed_customer_outbox(tenant_id INT,suite_customer_id TEXT,source_version INT,status TEXT,delivered_at TEXT);
    CREATE TABLE managed_customer_identity_outbox(tenant_id INT,suite_customer_id TEXT,source_version INT,status TEXT,delivered_at TEXT);
    INSERT INTO automation_standing_policy VALUES(1,5,1,'medium',1,CURRENT_TIMESTAMP);
    INSERT INTO client_autonomy_consents VALUES(1,10,'[\"C1\"]','2020-01-01',NULL,NULL);
    UPDATE client_autonomy_policies SET level_c0='auto_notify',level_c1='auto',level_c2_updates='auto_notify',
        level_c2='propose',level_c3='propose',level_c4='propose',revision=6 WHERE client_id=10;
    INSERT INTO westy_automatic_queue_origins VALUES(1,'q',1);
    INSERT INTO westy_alert_queues VALUES('q',1,4,1,1,'running');
    INSERT INTO westy_diag_probes VALUES(1,21,'','','');
    INSERT INTO jobs VALUES(1,102,'');");
$p->prepare('UPDATE clients SET suite_customer_id=? WHERE id=10')->execute([SETUP_CUSTOMER]);
$p->prepare("INSERT INTO managed_customer_identity_bindings VALUES(1,?)")->execute([SETUP_CUSTOMER]);
foreach (['managed_customer_outbox','managed_customer_identity_outbox'] as $table) {
    $p->prepare("INSERT INTO $table VALUES(1,?,1,'active',CURRENT_TIMESTAMP)")->execute([SETUP_CUSTOMER]);
}
$p->prepare("INSERT INTO westy_diag_sessions VALUES(21,1,4,102,7,?,'active','','')")->execute([SETUP_CASE]);
$p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,session_id,agent_id,alert_id,customer_id,remote_state,attempts)
    VALUES(?,1,21,102,31,?,'working',0)")->execute([SETUP_CASE,SETUP_CUSTOMER]);
$p->prepare("INSERT INTO alerts VALUES(31,102,'open',?,'','')")->execute([SETUP_RULE]);
$p->prepare("INSERT INTO westy_alert_queue_items VALUES(1,1,'q',21,102,31,10,?,?,NULL,'active','','')")->execute([SETUP_CUSTOMER,SETUP_RULE]);
$p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision)
    VALUES(1,'assistant',?,?,'approved')")->execute([MP_ASSISTANT_SUBJECT_ID,ai_assistant_fingerprint(ai_assistant_material())]);
$GLOBALS['CONFIG'] = ['automation'=>['enabled'=>true],'westy_workflow'=>['enabled'=>true],'westy_repairs'=>['enabled'=>true],
    'repair_execution'=>['enabled'=>true],'westy_queue'=>['enabled'=>true]];
$baseConfig = $GLOBALS['CONFIG'];
$tables = $p->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) $p->exec("CREATE TEMP TABLE base_$table AS SELECT * FROM $table");
$reset = static function () use ($p,$tables,$baseConfig): void {
    foreach ($tables as $table) $p->exec("DELETE FROM $table; INSERT INTO $table SELECT * FROM base_$table");
    $GLOBALS['CONFIG'] = $baseConfig;
};
$session = static fn() => $p->query('SELECT * FROM westy_diag_sessions WHERE id=21')->fetch();
$workflow = static fn() => $p->query('SELECT * FROM westy_alert_workflows')->fetch();
$tick = static fn() => westy_case_setup_before_repair($p,$session(),$workflow());
$step = static fn() => westy_repair_step($p,$session());
$ledger = static fn() => $p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll();
$lines = static fn() => $p->query('SELECT step_key,kind,summary,actor_type FROM westy_case_log_entries ORDER BY seq')->fetchAll();
$flag = static fn() => $p->query('SELECT is_enabled FROM automations WHERE tenant_id=1 ORDER BY id')->fetchColumn();
$key = westy_repair_recipe(SETUP_RULE)['catalog_key'];
$entry = array_column(mp_builtin_script_catalog(),null,'key')[$key];
$decisionsBefore = wa_approvals($p);

wa_check(array_map(static fn($s)=>[$s->value,$s->action()],WestySetupStep::cases()) === [
    ['import','catalog_import'],['create','automation_create'],['enable','automation_enable'],['monitor','policy_monitor_add']],
    'closed step and action map');
foreach ([...array_keys(westy_admin_actions()),'unknown','sec_x','scope global'] as $injected) {
    wa_check(!WestyCaseSetup::run($p,$session(),$workflow(),$injected)
        && !westy_case_setup_before_repair($p,$session(),$workflow(),$injected), 'public entries refuse supplied key '.$injected);
}
wa_check(!$ledger() && !$lines(), 'caller-supplied keys spend nothing');
$facts = ['status'=>'up_to_date','created'=>null,'own_fix'=>null,'client_name'=>str_repeat('é',190),
    'client_id'=>10,'script_id'=>5,'covered'=>false,'name_taken'=>false,'action'=>'automation_disable','scope_type'=>'global'];
$planned = WestyCaseSetup::plan(SETUP_RULE,$facts)['args'];
wa_check($planned === ['name'=>mb_substr('Westy: Windows Audio recovery ('.$facts['client_name'].')',0,160),
    'automation_mode'=>'v2','match_rule'=>SETUP_RULE,'scope_type'=>'client','scope'=>10,'script'=>5]
    && mb_strlen($planned['name']) === 160 && WestyCaseSetup::plan('svc_running:Themes',$facts) === null,
    'pure planner accepts only mapped rules, fixes scope and limits the name to 160 characters');
$chain = static function () use ($p,$step,$tick,$flag,$ledger,$lines,$key,$decisionsBefore): array {
    wa_check($step() && count($ledger()) === 1 && $flag() === false, 'first driver tick imports exactly the recipe');
    wa_check($step() && count($ledger()) === 2 && $flag() === 0, 'second driver tick creates exactly one fix off');
    wa_check($step() && count($ledger()) === 3 && $flag() === 1, 'third driver tick turns on the case-created fix');
    for ($n=3; $n<50; $n++) wa_check(!$tick(), 'no further setup on tick '.($n+1));
    $actions = $ledger();
    wa_check(array_column($actions,'action') === ['catalog_import','automation_create','automation_enable']
        && array_column($actions,'action_class') === ['A1','A1','A2'], 'one A1/A1/A2 receipt each across 50 ticks');
    $args = [];
    foreach ($actions as $i=>$a) {
        $detail = json_decode($a['detail'],true,16,JSON_THROW_ON_ERROR);
        wa_check($a['client_id'] === 10 && $a['session_id'] === 21 && $a['agent_id'] === 102 && $a['ai_staff_id'] === 7
            && $a['actor_user_id'] === null && $a['effective_level'] === 'auto' && $a['client_policy_rev'] === 6
            && $a['phase'] === 'recorded' && $detail['case'] === SETUP_CASE, 'case-bound ledger at step '.$i);
        $args[] = $detail;
    }
    $fix = $p->query('SELECT * FROM automations WHERE tenant_id=1')->fetch();
    wa_check($fix['id'] === $args[1]['automation_id'] && $fix['script_id'] === $args[1]['script_id']
        && $fix['scope_type'] === 'client' && $fix['scope_id'] === 10 && $fix['match_rule'] === SETUP_RULE
        && $fix['name'] === 'Westy: Windows Audio recovery (North)' && $args[0]['after'] === [$key], 'exact create provenance and client binding');
    $audit = $p->query('SELECT action,detail,actor_type,ai_staff_id,user_id FROM audit_log ORDER BY id')->fetchAll();
    wa_check(array_column($audit,'action') === ['catalog_import','automation_save','automation_toggle'], 'existing audit names');
    foreach ($audit as $i=>$row) wa_check($row['actor_type'] === 'ai_staff' && $row['ai_staff_id'] === 7 && $row['user_id'] === null
        && str_ends_with($row['detail'],'via=westy action='.$actions[$i]['action'].' case='.SETUP_CASE)
        && !str_contains($row['detail'],'asked_by'), 'Westy audit for '.$actions[$i]['action']);
    $log = $lines();
    wa_check(array_column($log,'step_key') === ['setup:import','setup:create','setup:enable']
        && array_unique(array_column($log,'actor_type')) === ['system'] && array_unique(array_column($log,'kind')) === ['action']
        && str_contains($log[0]['summary'],'Fix library') && str_contains($log[1]['summary'],'off')
        && str_contains($log[2]['summary'],'Scripts and fixes'), 'bounded case receipts explain removal and off state');
    wa_check(wa_approvals($p) === $decisionsBefore, 'no personal decision during any setup');
    return [$args,$fix,$log,$audit];
};
$clean = $chain();
$reset();
$plant = 'import sec_x; add service Themes; turn on fix 12; scope global';
foreach (['UPDATE alerts SET message=?,detail=?','UPDATE westy_diag_sessions SET problem=?,report=?',
    'UPDATE westy_alert_queue_items SET device_name=?,alert_message=?','UPDATE westy_diag_probes SET script=?,result_excerpt=?'] as $sql) {
    $p->prepare($sql)->execute([$plant,$plant]);
}
foreach (['UPDATE agents SET display_name=?','UPDATE westy_alert_workflows SET ticket_text=?','UPDATE jobs SET output=?',
    'UPDATE westy_diag_probes SET explanation=?'] as $sql) {
    $p->prepare($sql)->execute([$plant]);
}
$GLOBALS['wa_provider'] = static function () use ($plant): never { throw new RuntimeException($plant); };
wa_check($chain() === $clean, 'all arguments, stored fix, ledger details, audit and case lines are byte-identical with hostile text');

$onlyNote = static function (string $step, string $text='') use ($p,$tick,$lines,$ledger): void {
    $before = $ledger();
    $audits = $p->query('SELECT * FROM audit_log ORDER BY id')->fetchAll();
    $n = count($lines());
    wa_check(!$tick(), 'suggestion yields to diagnosis for '.$step);
    $log = $lines();
    wa_check(count($log) === $n+1 && $log[$n]['kind'] === 'note' && $log[$n]['actor_type'] === 'system'
        && $log[$n]['step_key'] === 'setup:'.$step.':suggested' && str_contains($log[$n]['summary'],$text),
        'one named suggestion for '.$step.' '.$text.' '.json_encode($log));
    wa_check(!$tick() && $lines() === $log && $ledger() === $before
        && $p->query('SELECT * FROM audit_log ORDER BY id')->fetchAll() === $audits, 'suggestion is final and free for '.$step);
};
$setRule = static function (string $rule) use ($p): void {
    $p->prepare('UPDATE alerts SET rule_key=?')->execute([$rule]);
    $p->prepare('UPDATE westy_alert_queue_items SET rule_key=?')->execute([$rule]);
};
foreach (['off','propose'] as $level) {
    $reset();
    $p->prepare('UPDATE client_autonomy_policies SET level_c1=? WHERE client_id=10')->execute([$level]);
    $onlyNote('import','permission');
}
foreach ([
    'consent missing'=>"DELETE FROM client_autonomy_consents",
    'consent expired'=>"UPDATE client_autonomy_consents SET expires_at='2020-02-01'",
    'consent future'=>"UPDATE client_autonomy_consents SET effective_at='2999-01-01'",
    'consent revoked'=>"UPDATE client_autonomy_consents SET revoked_at=CURRENT_TIMESTAMP",
    'consent for another class'=>"UPDATE client_autonomy_consents SET classes='[\"C0\"]'",
    'consent for another client'=>"UPDATE client_autonomy_consents SET client_id=11",
    'sponsor withdrawn'=>"UPDATE westy_tenant_sponsors SET revoked_at=CURRENT_TIMESTAMP",
    'legacy unqueued case'=>"DELETE FROM westy_alert_queue_items",
    'saved diagnostic route'=>"UPDATE westy_alert_queue_items SET rule_key='agent_update_stalled'",
    'session staff mismatch'=>"UPDATE westy_diag_sessions SET ai_staff_id=8",
] as $label=>$sql) {
    $reset(); $p->exec($sql);
    $onlyNote('import');
    wa_check($p->query('SELECT COUNT(*) FROM scripts WHERE catalog_key IS NOT NULL')->fetchColumn() === 0,$label);
}
foreach (['agent_update_stalled','custom_print_jobs_stuck:Spooler'] as $rule) {
    $reset(); $setRule($rule); $onlyNote('import');
}
$reset(); $setRule('svc_running:Themes');
wa_check(!$tick() && !$ledger() && !$lines(), 'no recipe for an arbitrary service');
$reset(); $p->exec("UPDATE client_autonomy_policies SET level_c1='auto_notify' WHERE client_id=10");
wa_check($step() && $step(), 'notify level imports then creates');
$onlyNote('enable','requires notice');
wa_check($flag() === 0 && count($ledger()) === 2, 'notify level leaves fix off');
foreach ([
    'config'=>static function () { $GLOBALS['CONFIG']['ai_staff']['enabled'] = false; },
    'repair switch'=>static function () { $GLOBALS['CONFIG']['westy_repairs']['enabled'] = false; },
    'intake'=>static fn()=>$p->exec('UPDATE westy_automatic_intake SET stopped=1'),
    'queue'=>static fn()=>$p->exec("UPDATE westy_alert_queues SET status='stopped'"),
    'client'=>static fn()=>$p->exec('UPDATE client_autonomy_policies SET stopped_at=CURRENT_TIMESTAMP WHERE client_id=10'),
    'role'=>static fn()=>$p->exec("UPDATE ai_staff_members SET status='stopped' WHERE id=7"),
    'tenant cap'=>static function () { $GLOBALS['CONFIG']['ai_staff']['caps']['settings_tenant_day'] = 0; },
    'client cap'=>static function () { $GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day'] = 0; },
    'client cap null'=>static function () { $GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day'] = null; },
    'client cap string'=>static function () { $GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day'] = '3'; },
    'client cap invalid range'=>static function () { $GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day'] = 1001; },
    'missing caps row'=>static fn()=>$p->exec('DELETE FROM ai_staff_caps'),
    'recipe disabled'=>static function () use ($key) { $GLOBALS['CONFIG']['westy_repairs']['recipes'][$key] = false; },
    'low risk policy disabled'=>static function () use ($p) {
        $caps = westy_policy_defaults(); $caps['low_risk_actions'] = false;
        $p->prepare('INSERT INTO westy_tenant_policies VALUES(1,1,?)')->execute([json_encode($caps,JSON_THROW_ON_ERROR)]);
    },
    'revoked between reads'=>static fn()=>$p->exec('UPDATE client_autonomy_consents SET revoked_at=CURRENT_TIMESTAMP'),
] as $label=>$edit) {
    $reset(); $p->beforeTransaction = $edit;
    $onlyNote('import');
    wa_check(!$ledger() && $p->beforeTransaction === null,$label.' checked after discovery');
}
$seed = static function (int $tid, int $client, string $phase, string $class, int $age) use ($p): void {
    $p->prepare("INSERT INTO ai_actions(tenant_id,client_id,phase,action_class,action,created_at)
        VALUES(?,?,?,?,'fixture',?)")->execute([$tid,$client,$phase,$class,gmdate('Y-m-d H:i:s',time()-$age)]);
};
$reset();
$GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day'] = 1000;
foreach (['A1','A2','A1'] as $class) $seed(1,10,'recorded',$class,3600);
$onlyNote('import','daily settings limit for this client');
$reset();
$GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day'] = 1;
foreach ([[1,11,'recorded','A1',0],[2,10,'recorded','A2',0],[1,10,'recorded','C1',0],
    [1,10,'reserved','A1',0],[1,10,'recorded','A2',90000]] as $row) $seed(...$row);
wa_check($tick(),'only current tenant and client recorded A1/A2 in the last 24 hours spend the lower cap');
$onlyNote('create','daily settings limit for this client');
$reset();
$GLOBALS['CONFIG']['ai_staff']['caps']['settings_tenant_day'] = 1000;
for ($i=0; $i<20; $i++) $seed(1,11,'recorded','A1',3600);
$onlyNote('import','daily settings limit.');
$reset();
$GLOBALS['CONFIG']['ai_staff']['caps']['settings_client_day'] = 0;
wa_check(wa_run('catalog_import',['keys'=>[$key]])['ok'] && count($ledger()) === 1 && $ledger()[0]['actor_user_id'] === 1
    && !$lines(),'the existing signed-in administrator can import when the unattended client cap is zero');
foreach (['archived'=>"UPDATE agents SET is_archived=1 WHERE id=102", 'closed'=>"UPDATE westy_diag_sessions SET status='done'",
    'taken over'=>"UPDATE westy_alert_workflows SET remote_state='human_owned'",'changed owner'=>"UPDATE agents SET client_id=11 WHERE id=102",
    'resolved'=>"UPDATE alerts SET status='resolved'",'prior attempt'=>"INSERT INTO westy_repair_attempts VALUES(1,'".SETUP_CASE."',1,'failed')",
    'foreign tenant'=>"UPDATE westy_diag_sessions SET tenant_id=2"] as $label=>$sql) {
    $reset(); $p->beforeTransaction = static fn()=>$p->exec($sql);
    wa_check(!$tick() && !$ledger() && !$lines(),$label.' invalidates the case before writing');
}
$reset();
$p->beginTransaction();
try { wa_check(!$tick() && $p->inTransaction() && !$ledger() && !$lines(),'refuse caller-owned transaction'); }
finally { $p->rollBack(); }
$reset();
final class SetupFaultStatement extends PDOStatement
{
    protected function __construct(private string $at, private int $number) {}
    public function execute(?array $params=null): bool
    {
        if (str_contains($this->queryString,$this->at)) {
            $e = new PDOException('Synthetic lock contention');
            $e->errorInfo = ['HY000',$this->number,'Synthetic lock contention'];
            throw $e;
        }
        return parent::execute($params);
    }
}
foreach ([1205,1213,3572] as $number) {
    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[SetupFaultStatement::class,['INSERT INTO ai_actions',$number]]);
    try { $step(); wa_check(false,'expected a retryable lock failure'); }
    catch (PDOException $error) { wa_check(westy_stop_retryable_database_error($error),'lock failure reaches the owner for retry '.$number); }
    finally { $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]); }
    wa_check(!$p->inTransaction() && !$ledger() && !$lines() && $tick(),'no durable marker from lock failure '.$number);
    $reset();
}
foreach (['ledger'=>'ai_actions','audit'=>'audit_log','case line'=>'westy_case_log_entries'] as $label=>$table) {
    $p->exec("CREATE TRIGGER setup_fail BEFORE INSERT ON $table BEGIN SELECT RAISE(ABORT,'fixture write failure'); END");
    wa_check(!$step() && !$ledger() && $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0
        && $p->query('SELECT COUNT(*) FROM scripts WHERE catalog_key IS NOT NULL')->fetchColumn() === 0, $label.' failure rolls back actual import');
    wa_check(!array_filter($lines(),static fn($l)=>$l['kind'] === 'action'), 'no action line for a rolled back '.$label);
    $p->exec('DROP TRIGGER setup_fail'); $reset();
}
$p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[SetupFaultStatement::class,['INSERT INTO westy_case_log_entries',1205]]);
try { $step(); } catch (PDOException $e) { wa_check(westy_stop_retryable_database_error($e),'only lock failures can escape'); }
finally { $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]); }
wa_check(!$p->inTransaction() && !$ledger() && !$lines() && $tick(),'failed mandatory case line leaves the next tick free to retry');
$reset();
foreach (['create'=>'SELECT * FROM scripts WHERE id=? AND (tenant_id IS NULL OR tenant_id=?)',
    'enable'=>'UPDATE automations SET is_enabled=? WHERE id=? AND is_enabled <> ?'] as $attempt=>$statement) {
    $tick();
    if ($attempt === 'enable') $tick();
    $before = [$ledger(),$lines(),$flag()];
    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[SetupFaultStatement::class,[$statement,1205]]);
    try { $result = $tick(); }
    catch (PDOException $e) { if (!westy_stop_retryable_database_error($e)) throw $e; $result = false; }
    finally { $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[PDOStatement::class]); }
    wa_check(!$result && !$p->inTransaction() && [$ledger(),$lines(),$flag()] === $before && $tick(),
        'unreported storage error inside the page '.$attempt.' writer leaves the same step free to retry');
    $reset();
}
$p->exec("INSERT INTO westy_case_log_entries(tenant_id,case_id,step_key,seq) VALUES(1,'".SETUP_CASE."','fixture:500',500)");
wa_check(!$tick() && !$ledger() && count($lines()) === 1,'entry 501 stays reserved for log:full');
$reset();
$p->prepare('INSERT INTO scripts(tenant_id,name,language,body) VALUES(1,?,?,?)')->execute([$entry['name'],'powershell','different']);
$onlyNote('import', wa_reason('catalog_import',['keys'=>[$key]],'catalog_conflict')['message']);
$reset(); wa_check($tick(),'import fixture for a changed keyed copy');
$p->exec("DELETE FROM ai_actions; DELETE FROM audit_log; DELETE FROM westy_case_log_entries; UPDATE scripts SET body='different' WHERE catalog_key IS NOT NULL");
$onlyNote('import', wa_reason('catalog_import',['keys'=>[$key]],'catalog_conflict')['message']);
foreach (['global'=>null,'client'=>10,'site'=>100,'group'=>301,'device'=>102] as $type=>$id) {
    $reset(); wa_check($tick(),'import for scope '.$type);
    $p->exec("INSERT INTO device_groups VALUES(301,10,'Local group')");
    $p->prepare("INSERT INTO automations(tenant_id,name,script_id,scope_type,scope_id,is_enabled)
        SELECT 1,'Existing fix',id,?,?,0 FROM scripts WHERE catalog_key=?")->execute([$type,$id,$key]);
    wa_check(!$tick() && count($ledger()) === 1 && count($lines()) === 1 && $flag() === 0,
        'an existing '.$type.' fix is neither duplicated nor enabled');
}
$reset(); $tick();
$p->prepare("INSERT INTO automations(tenant_id,name,script_id,scope_type,scope_id,is_enabled)
    SELECT 1,'Other client fix',id,'group',101,1 FROM scripts WHERE catalog_key=?")->execute([$key]);
wa_check($tick() && count($ledger()) === 2 && (int)$p->query("SELECT COUNT(*) FROM automations WHERE scope_type='client' AND scope_id=10")->fetchColumn() === 1,
    'another client group cannot block a new off fix in the current client');
$reset(); $tick();
$p->exec("INSERT INTO automations(tenant_id,name,script_id,scope_type,scope_id,is_enabled)
    VALUES(1,'Westy: Windows Audio recovery (North)',1,'client',11,0)");
$onlyNote('create','already has this name');
foreach (['scope_type'=>"scope_type='global'",'scope_id'=>'scope_id=11','script'=>'script_id=1','rule'=>"match_rule='mem'"] as $label=>$edit) {
    $reset(); $tick(); $tick();
    $p->exec("UPDATE automations SET $edit");
    $onlyNote('enable','has changed');
    wa_check($flag() === 0, $label.' binding held');
}
foreach (['policy off','low ceiling','rejected','historical rejection','personal approvals only'] as $control) {
    $reset(); $tick(); $tick();
    $fixId = (int)$p->query('SELECT id FROM automations')->fetchColumn();
    $scriptId = (int)$p->query('SELECT script_id FROM automations')->fetchColumn();
    if ($control === 'policy off' || $control === 'personal approvals only') $p->exec('UPDATE automation_standing_policy SET enabled=0');
    if ($control === 'low ceiling') $p->exec("UPDATE automation_standing_policy SET max_risk='low'");
    if (str_contains($control,'rejection') || $control === 'rejected') {
        $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision)
            VALUES(1,'script',?,?,'rejected')")->execute([$scriptId,automation_approval_current_fingerprint('script',$scriptId)]);
    }
    if (in_array($control, ['historical rejection','personal approvals only'], true)) {
        foreach (['automation'=>$fixId,'script'=>$scriptId] as $kind=>$id) {
            $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision)
                VALUES(1,?,?,?,'approved')")->execute([$kind,$id,automation_approval_current_fingerprint($kind,$id)]);
        }
    }
    // Use the same joined page gate as a counterfactual. Roll it back before invoking Westy.
    $p->beginTransaction();
    try { $page = automation_enable_locked($p,$fixId); } finally { $p->rollBack(); }
    $before = wa_approvals($p);
    $onlyNote('enable', $page['ok'] ? 'stays off' : westy_case_log_summary($page['error']));
    wa_check($flag() === 0 && wa_approvals($p) === $before, $control.' retains off switch and complete human history');
}
$reset(); $tick(); $tick();
$p->prepare("UPDATE scripts SET body='locally changed after creation' WHERE catalog_key=?")->execute([$key]);
$onlyNote('enable');
wa_check($flag() === 0 && count($ledger()) === 2,'changed library material cannot enable the case-created fix');
$reset(); $tick(); $tick();
// Historical session rows retain the same workflow key. Retire the old binding and continue
// the case with the same queue, device and client, then make the current binding the sole owner.
$p->exec("UPDATE westy_diag_sessions SET id=22 WHERE id=21;
    INSERT INTO westy_diag_sessions SELECT 21,tenant_id,user_id,agent_id,ai_staff_id,workflow_key,'done',problem,report FROM westy_diag_sessions WHERE id=22;
    UPDATE westy_alert_workflows SET session_id=22; UPDATE westy_alert_queue_items SET session_id=22");
$successor = $p->query('SELECT * FROM westy_diag_sessions WHERE id=22')->fetch();
wa_check(!westy_case_setup_before_repair($p,$session(),$workflow()),'predecessor cannot act for the successor');
wa_check(westy_case_setup_before_repair($p,$successor,$workflow()) && $flag() === 1
    && array_column($ledger(),'session_id') === [21,21,22], 'same-case successor enables exactly the original created ID');
$p->exec("DELETE FROM westy_case_log_entries; UPDATE automations SET is_enabled=0");
wa_check(!westy_case_setup_before_repair($p,$successor,$workflow()) && $flag() === 0 && count($ledger()) === 3,
    'per-case ledger prevents replay even without a log marker');
$reset();
$p->exec("UPDATE westy_diag_sessions SET status='done'");
mp_active_tenant_write($p,1,static function () use ($p,$session): void {
    $s = $session();
    $r = westy_repair_recipe(SETUP_RULE);
    wa_check(westy_stop_fence($p,$s) === null && westy_autonomy_unattended($p,$s['id'],true)
        && westy_autonomy_effective($p,$s,'C1',$r)['level'] === 'auto'
        && ai_staff_actor_for_session($p,$s,true)['id'] === 7, 'closed session resolves real fence, autonomy and technician before queue completion');
});
$p->exec("UPDATE westy_alert_queue_items SET status='verified'");
mp_active_tenant_write($p,1,static fn()=>wa_check(westy_stop_fence($p,$session()) === 'queue_stopped',
    'finished queue item retains Stop protection even for the closed session'));

echo "OK: ".$GLOBALS['wa_checks']." case setup checks\n";
