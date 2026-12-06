<?php
/** Review regressions, included only by the guarded, disposable MySQL lifecycle suite. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true'
    || !in_array((string)getenv('MILEPOST_TEST_DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES' || !isset($root, $schema, $p)
    || !preg_match('/^milepost_run_settlement_test_[a-f0-9]{12}$/D', $schema)) exit(2);
require_once $root . '/lib/script_run_controls.php';

/** Test-only SQL fault injection on a real MySQL connection, never a production hook. */
final class SrrObservedPDO extends PDO
{
    public string $failNeedle = '';
    public int $indexProbes = 0;
    public array $statements = [];
    public int $transactions = 0;
    public string $refuseMintContractOnce = '';
    public int $mintContractFaults = 0;
    private function observe(string $sql): void
    {
        $this->statements[] = $sql;
        if (str_contains($sql, 'information_schema.STATISTICS')) $this->indexProbes++;
        if ($this->refuseMintContractOnce !== '' && preg_match(
            '/SELECT id, os_name, capabilities_json, agent_version, client_id\s+FROM agents\s+WHERE id = \? AND tenant_id = \? AND is_archived = 0 FOR UPDATE/', $sql)) {
            // Force real mint-time contract loss after the earlier admission check.
            // The same-transaction fixture write must roll back with the mint savepoint.
            if (!$this->inTransaction()) throw new LogicException('Mint fault requires a transaction');
            $change = match ($this->refuseMintContractOnce) {
                'unknown_platform' => "os_name='Managed endpoint'",
                'capability_missing' => "capabilities_json='[]'",
                default => throw new LogicException('Unknown synthetic mint fault'),
            };
            $this->refuseMintContractOnce = '';$this->mintContractFaults++;
            parent::exec('UPDATE agents SET '.$change.' WHERE id=1');
        }
        if ($this->failNeedle !== '' && str_contains($sql, $this->failNeedle)) {
            parent::exec("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic private SQL and credential detail'");
        }
    }
    public function beginTransaction(): bool
    {
        $this->transactions++;
        return parent::beginTransaction();
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->observe($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->observe($query);
        return parent::prepare($query, $options);
    }
}
function srr_connection(): SrrObservedPDO
{
    $db = cfg('db');
    $pdo = new SrrObservedPDO('mysql:host='.$db['host'].';port='.$db['port'].';dbname='.$db['name'].';charset=utf8mb4',
        $db['user'], $db['pass'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec("SET time_zone='+00:00'");
    return $pdo;
}
function srr_snapshot(int $run): array
{
    global $p;
    $parent=srm_row('script_runs',$run);
    $script=automation_approval_fetch_subject('script',(int)$parent['script_id']);
    $decisions=automation_approval_decisions_for('script',(int)$parent['script_id']);
    $fingerprint=$script===null?'':automation_approval_script_fingerprint($script);
    return ['run'=>$parent,'targets'=>srm_targets($run),
        'catalog'=>['script_id'=>$parent['script_id'],'catalog_key'=>$script['catalog_key']??null,
            'catalog_revision'=>$script['catalog_revision']??null,'catalog_imported_at'=>$script['catalog_imported_at']??null,
            'fingerprint'=>$fingerprint,'frozen_fingerprint_matches'=>hash_equals($parent['approval_fingerprint'],$fingerprint),
            'approval_state'=>automation_approval_script_state($script,$decisions)],
        'jobs'=>$p->query('SELECT id,script_run_id,status,picked_at FROM jobs ORDER BY id')->fetchAll(),
        'repairs'=>(int)$p->query('SELECT COUNT(*) FROM repair_executions')->fetchColumn(),
        'audits'=>(int)$p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
        'in_transaction'=>$p->inTransaction()];
}
function srr_held(int $run, string $label): void
{
    global $p;
    $before = srr_snapshot($run);
    for ($i=0; $i<3; $i++) {
        srm_check(script_run_heartbeat_hint($p,srm_row('agents',1))===0 && sra_claim()===null,
            $label.' suppresses repeat hint/claim',srr_snapshot($run));
    }
    srm_check($before===srr_snapshot($run),$label.' repeats make no writes',srr_snapshot($run));
}

// M1: every optional-hint query, including the schema probe, stays inside the fallback.
sra_reset();sra_approve();$run=sra_seed();
$p->exec("INSERT INTO jobs(agent_id,created_by,job_type,payload,status) VALUES(1,7,'agent_update','synthetic update','queued')");
$legacy=(int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id=1 AND status=\'queued\' AND script_run_id IS NULL')->fetchColumn();
$before=srr_snapshot($run);$priorLog=ini_get('error_log');$log=$root.'/hint-errors.log';
ini_set('error_log',$log);
try {
    foreach (['information_schema.STATISTICS','idx_script_run_targets_tenant_slot','SELECT st.run_id'] as $needle) {
        $probe=srr_connection();$probe->failNeedle=$needle;
        for($i=0;$i<2;$i++) srm_check($legacy+script_run_heartbeat_hint($probe,srm_row('agents',1))===$legacy,
            'hint failure preserves ordinary count '.$needle,['legacy'=>$legacy,'in_transaction'=>$probe->inTransaction()]);
        $probe->failNeedle='';
        srm_check(script_run_heartbeat_hint($probe,srm_row('agents',1))===1,'hint recovers after '.$needle);
        srm_check(!$probe->inTransaction() && $before===srr_snapshot($run),'hint failure is read only '.$needle,srr_snapshot($run));
    }
} finally {ini_set('error_log',(string)$priorLog);}
$logged=(string)file_get_contents($log);
srm_check(substr_count($logged,'script_run_hint_failed')===3 && !str_contains($logged,'synthetic private')
    && !str_contains($logged,'credential') && strlen($logged)<1024,'hint diagnostics are bounded, redacted and once per connection');
// The ordinary claim path must still surface SQL failures, without moving on to another run.
$probe->failNeedle='SELECT st.run_id';
try {script_run_claim($probe,srm_row('agents',1));throw new LogicException('SQL failure hidden');}
catch(PDOException $error){srm_check((int)$error->errorInfo[1]===1644 && $before===srr_snapshot($run),'claim SQL errors remain errors');}
$probe->failNeedle='';unset($probe);

// Low: the existing index probe is already connection/request cached, including empty polls.
sra_reset();$probe=srr_connection();
for($i=0;$i<3;$i++) srm_check(script_run_heartbeat_hint($probe,srm_row('agents',1))===0
    && script_run_claim($probe,srm_row('agents',1))===null,'empty paths remain empty');
srm_check($probe->indexProbes===1,'heartbeat and empty claim share one information_schema probe',['probes'=>$probe->indexProbes]);
unset($probe);

// M2: run-wide waits are recorded for all pending siblings, without rotating unconsidered targets.
foreach (['review','version','storage','actor'] as $case) {
    sra_reset();if($case!=='review')sra_approve();$run=sra_seed();
    if($case==='version'){$p->exec('UPDATE scripts SET version=2 WHERE id=3');sra_approve();}
    if($case==='actor')$p->exec("UPDATE script_runs SET admission_actor_id=8,admission_actor_json='{\"id\":8}' WHERE id=$run");
    if($case==='storage')$p->exec('RENAME TABLE automation_approval_decisions TO srr_saved_decisions');
    try {
        srm_check(sra_claim()===null,'initial run-wide hold '.$case);
        $reason=match($case){'review'=>'script_review_required','version'=>'script_version_changed',
            'storage'=>'script_approval_unavailable','actor'=>'admission_access_changed'};
        $targets=srm_targets($run);
        srm_check(array_column($targets,'reason_code')===[$reason,$reason]
            && $targets[0]['last_considered_at']!==null && $targets[1]['last_considered_at']===null,
            'hold reaches siblings without synthetic consideration '.$case,['targets'=>$targets]);
        srr_held($run,$case);
        srm_check(script_run_heartbeat_hint($p,srm_row('agents',2))===0,'unpolled sibling does not hint '.$case);
    } finally {if($case==='storage')$p->exec('RENAME TABLE srr_saved_decisions TO automation_approval_decisions');}
    if($case==='review')sra_approve();
    if($case==='actor')$p->exec("UPDATE users SET role='admin' WHERE id=8");
    script_run_reconcile($p,$run);
    srm_check(script_run_heartbeat_hint($p,srm_row('agents',1))===($case==='version'?0:1),
        'cron re-arms resolved holds but never adopts changed version '.$case,srr_snapshot($run));
    if($case==='version') {
        $other=sra_seed(2,['script_version'=>2]);$job=sra_claim();
        srm_check($job!==null && (int)srm_row('jobs',(int)$job['id'])['script_run_id']===$other,
            'held old version does not starve a new approved run',srr_snapshot($run));
    }
}
// Resume clears a replaced admission actor's hold, without waiting for cron or changing any preference.
sra_reset();sra_approve();$run=sra_seed(2,['admission_actor_id'=>8,'admission_actor_json'=>'{"id":8}']);
srm_check(sra_claim()===null,'invalid admission actor establishes hold');
$revision=(int)srm_row('script_runs',$run)['revision'];
srm_check(script_run_resume($p,$run,7,$revision)['ok'] && script_run_heartbeat_hint($p,srm_row('agents',1))===1,
    'accepted replacement actor immediately re-arms held targets',srr_snapshot($run));
sra_reset();sra_approve();$run=sra_seed(2,['admission_actor_json'=>'{"id":8}']);
srm_check(sra_claim()===null,'mismatched actor snapshot establishes hold');
script_run_reconcile($p,$run);srr_held($run,'mismatched actor snapshot');
srm_check(script_run_resume($p,$run,7,(int)srm_row('script_runs',$run)['revision'])['ok']
    && script_run_heartbeat_hint($p,srm_row('agents',1))===1,'explicit Resume replaces mismatched actor snapshot');

// Held rows do not consume the bounded candidate pages and starve later eligible parents.
sra_reset();sra_approve();
for($i=0;$i<40;$i++) {
    $held=sra_seed(1);
    $p->exec("UPDATE script_run_targets SET reason_code='script_version_changed' WHERE run_id=$held");
}
$good=sra_seed(1);$candidates=script_run_candidates($p,srm_row('agents',1));
srm_check(count($candidates)===1 && (int)$candidates[0]['run_id']===$good && script_run_heartbeat_hint($p,srm_row('agents',1))===1,
    'held candidates do not fill the bounded pages',['candidates'=>$candidates]);
srm_check(sra_claim()!==null,'eligible candidate beyond forty holds claims');

foreach(['isolated','capability'] as $case) {
    sra_reset();sra_approve();$run=sra_seed();$authenticated=srm_row('agents',1);
    $p->exec($case==='isolated'?'UPDATE agents SET isolated=1 WHERE id=1':"UPDATE agents SET os_name='Linux' WHERE id=1");
    srm_check(script_run_claim($p,$authenticated)===null && srm_targets($run)[0]['reason_code']===($case==='isolated'?'stopped':'capability_changed'),
        'locked current agent establishes '.$case.' hold',srr_snapshot($run));
    script_run_reconcile($p,$run);srr_held($run,$case);
    $p->exec("UPDATE agents SET isolated=0,os_name='Windows 11' WHERE id=1");script_run_reconcile($p,$run);
    srm_check(script_run_heartbeat_hint($p,srm_row('agents',1))===1 && sra_claim()!==null,'resolved '.$case.' re-arms');
}

// Target-specific Stop persists quietly and re-arms only when the actual instruction changes.
foreach(mp_test_sql_statements(file_get_contents(mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'))) as $sql) {
    if(preg_match('/CREATE TABLE westy_device_cleanup_stops\s*\(/',$sql))$p->exec($sql);
}
// Use the real all-or-none provenance schema. A key alone makes approval malformed,
// so that fixture would stop at script_review_required before reaching the Stop reason.
mp_test_execute_sql_file($p,mp_test_migration('2026-08-21_script_catalog_provenance.sql'));
sra_reset();
$p->exec("UPDATE scripts SET catalog_key='maint_clear_temp',catalog_revision=SHA2('synthetic cleanup revision',256),
    catalog_imported_at='2026-11-16 00:00:00' WHERE id=3");
sra_approve();$run=sra_seed();
$p->exec("UPDATE clients SET suite_customer_id='00000000-0000-4000-8000-000000000010' WHERE id=10");
$p->exec("INSERT INTO westy_device_cleanup_stops SELECT 1,id,10,'00000000-0000-4000-8000-000000000010',SHA2(agent_uid,256),
    1,1,'synthetic Stop','synthetic owner',7,UTC_TIMESTAMP() FROM agents WHERE id=1");
$fixture=srr_snapshot($run);
srm_check($fixture['catalog']['approval_state']===MP_APPROVAL_APPROVED && $fixture['catalog']['frozen_fingerprint_matches']
    && mp_cleanup_payload_stopped($p,1,$fixture['run']['script_body'])
    && !mp_cleanup_payload_stopped($p,2,$fixture['run']['script_body']),
    'cleanup Stop fixture has valid approval and matches only its selected computer',
    $fixture+['stop'=>mp_cleanup_stop_row($p,1)]);
srm_check(sra_claim()===null && srm_targets($run)[0]['reason_code']==='stopped','cleanup Stop establishes exact wait',srr_snapshot($run));
script_run_reconcile($p,$run);srr_held($run,'Stop');
srm_check(script_run_heartbeat_hint($p,srm_row('agents',2))===1,'one computer Stop does not hold its sibling');
$p->exec('UPDATE westy_device_cleanup_stops SET stopped=0,revision=2 WHERE agent_id=1');
script_run_reconcile($p,$run);
srm_check(script_run_heartbeat_hint($p,srm_row('agents',1))===1 && sra_claim()!==null,'lifting Stop resumes eligibility');
$p->exec('DELETE FROM westy_device_cleanup_stops');
$p->exec('UPDATE scripts SET catalog_key=NULL,catalog_revision=NULL,catalog_imported_at=NULL');
$p->exec('UPDATE clients SET suite_customer_id=NULL');

// Both a changed preference and resolved uncertainty may release Deny; no automatic preference write.
foreach (['allow','receipt','portal','companion'] as $resolution) {
    sra_reset();sra_approve();$run=sra_seed();
    $p->exec("INSERT INTO endpoint_shell_preferences VALUES(1,10,'synthetic-subject-7','{\"execution_guard\":\"deny\"}')");
    if (in_array($resolution,['portal','companion'],true)) {
        $actionId=sra_native_action($resolution,'unknown');
    } else {
        $p->exec("INSERT INTO jobs(agent_id,created_by,job_type,payload,status,picked_at) VALUES(1,7,'powershell','unknown','expired',UTC_TIMESTAMP())");
        $oldJob=(int)$p->lastInsertId();
    }
    srm_check(sra_claim()===null && srm_targets($run)[0]['reason_code']==='execution_guard_deny','Deny wait '.$resolution,srr_snapshot($run));
    script_run_reconcile($p,$run);srr_held($run,'Deny '.$resolution);
    if($resolution==='allow')$p->exec("UPDATE endpoint_shell_preferences SET tool_restrictions_json='{\"execution_guard\":\"allow\"}'");
    elseif($resolution==='receipt')$p->exec("UPDATE jobs SET status='done',exit_code=0 WHERE id=$oldJob");
    else $p->prepare("UPDATE endpoint_shell_actions SET state='completed',finished_at=UTC_TIMESTAMP()
        WHERE tenant_id=1 AND agent_id=1 AND action_id=?")->execute([$actionId]);
    $preference=$p->query('SELECT tool_restrictions_json FROM endpoint_shell_preferences')->fetchColumn();
    script_run_reconcile($p,$run);
    srm_check(script_run_heartbeat_hint($p,srm_row('agents',1))===1 && sra_claim()!==null
        && $preference===$p->query('SELECT tool_restrictions_json FROM endpoint_shell_preferences')->fetchColumn(),
        'resolved Deny re-arms without editing preference '.$resolution,srr_snapshot($run));
}

// M3: an inconsistent first run is recorded locally; the same poll still claims the next run.
sra_reset();sra_approve();$bad=sra_seed();$good=sra_seed();
$p->exec('UPDATE script_runs SET target_count=3 WHERE id='.$bad);
$job=sra_claim();$target=srm_targets($bad)[0];
srm_check($job!==null && (int)srm_row('jobs',(int)$job['id'])['script_run_id']===$good
    && srm_row('script_runs',$bad)['pause_reason']==='delivery_inconsistent'
    && $target['state']==='unavailable' && $target['sent_at']===null && $target['job_id']===null
    && srm_events($bad,'paused')===1 && srm_events($bad,'target_closed')===1
    && !$p->inTransaction() && ScriptRunAdmission::current($p)===null,'bad run does not block healthy run',srr_snapshot($bad));

// Refusal recording rechecks the revision after rollback, preserving a newer successful transition.
sra_reset();sra_approve();$run=sra_seed();$revision=(int)srm_row('script_runs',$run)['revision'];
srm_check(sra_claim()!==null,'new transition for stale refusal test');$before=srr_snapshot($run);
script_run_record_claim_refusal($p,$run,1,$revision);
srm_check($before===srr_snapshot($run),'stale refusal cannot quarantine a newer dispatch',srr_snapshot($run));

// A due late-result reconsider commits a new revision before the next locked attempt refuses.
// Corrupt only that committed parent through a test-only trigger, without altering delivery evidence.
sra_reset();sra_approve();
[$bad,$jobs]=srm_seed(3,1,400,['approval_fingerprint'=>automation_approval_script_fingerprint(sra_script())]);
$p->prepare("UPDATE jobs SET status='done',exit_code=0,output='synthetic reconsider result' WHERE id=?")->execute([$jobs[0]]);
$good=sra_seed();$revision=(int)srm_row('script_runs',$bad)['revision'];
$p->exec("CREATE TRIGGER srr_refuse_reconsider BEFORE UPDATE ON script_runs FOR EACH ROW
    BEGIN IF OLD.id=$bad AND OLD.revision=$revision AND NEW.revision=OLD.revision+1 THEN
        SET NEW.target_count=OLD.target_count+1;
    END IF; END");
try {$job=sra_claim(2);} finally {$p->exec('DROP TRIGGER srr_refuse_reconsider');}
$targets=srm_targets($bad);$parent=srm_row('script_runs',$bad);
$diagnostic=srr_snapshot($bad)+['returned_job'=>$job,'expected_next_run'=>$good,'expected_revision'=>$revision+2,
    'events'=>['result'=>srm_events($bad,'result'),'late_result'=>srm_events($bad,'late_result'),
        'paused'=>srm_events($bad,'paused'),'target_closed'=>srm_events($bad,'target_closed')]];
srm_check($targets[0]['state']==='succeeded' && srm_events($bad,'late_result')===1 && srm_events($bad,'result')===0,
    'reconsider records the receipt after its six-minute slot as one late result',$diagnostic);
srm_check($job!==null && (int)srm_row('jobs',(int)$job['id'])['script_run_id']===$good
    && $targets[0]['state']==='succeeded' && $targets[1]['state']==='unavailable'
    && $parent['pause_reason']==='delivery_inconsistent' && (int)$parent['revision']===$revision+2
    && srm_events($bad,'paused')===1 && srm_events($bad,'target_closed')===1
    && !$p->inTransaction() && ScriptRunAdmission::current($p)===null,
    'refusal after reconsider uses the failed locked revision and continues',$diagnostic);
$before=srr_snapshot($bad);
srm_check(sra_claim(2)===null && $before===srr_snapshot($bad),
    'quarantined reconsider is not retried on every poll',srr_snapshot($bad));

// Refusal after tentative mint rolls back job, reservation, link and count before recording the target.
sra_reset();sra_approve();$bad=sra_seed();$good=sra_seed();
$p->exec("CREATE TRIGGER srr_refuse_claim AFTER UPDATE ON script_run_targets FOR EACH ROW
    BEGIN IF NEW.run_id=$bad AND OLD.job_id IS NULL AND NEW.job_id IS NOT NULL THEN
        UPDATE repair_executions SET refused_at=UTC_TIMESTAMP() WHERE job_id=NEW.job_id;
    END IF; END");
try {$job=sra_claim();} finally {$p->exec('DROP TRIGGER srr_refuse_claim');}
$target=srm_targets($bad)[0];
srm_check($job!==null && (int)srm_row('jobs',(int)$job['id'])['script_run_id']===$good
    && $target['state']==='unavailable' && $target['reason_code']==='delivery_inconsistent'
    && $target['job_id']===null && $target['sent_at']===null && srm_events($bad,'dispatched')===0
    && (int)$p->query('SELECT COUNT(*) FROM repair_executions')->fetchColumn()===1 && (int)sra_script()['run_count']===1
    && !$p->inTransaction() && ScriptRunAdmission::current($p)===null,'refused mint is atomic and next run claims',srr_snapshot($bad));

// Recording the refusal is required evidence: failure rolls back and remains an infrastructure error.
sra_reset();sra_approve();$bad=sra_seed();$good=sra_seed();$p->exec('UPDATE script_runs SET target_count=3 WHERE id='.$bad);
$before=srr_snapshot($bad);
$p->exec("CREATE TRIGGER srr_fail_refusal BEFORE INSERT ON audit_log FOR EACH ROW
    BEGIN IF NEW.action='script_run_target_closed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic refusal audit failure'; END IF; END");
try {sra_claim();throw new LogicException('refusal audit failure hidden');}
catch(PDOException $error){srm_check((int)$error->errorInfo[1]===1644 && $before===srr_snapshot($bad)
    && !$p->inTransaction(),'refusal recording cannot hide a database failure',srr_snapshot($bad));}
finally {$p->exec('DROP TRIGGER srr_fail_refusal');}

// Current authentication is global to the poll, not authority to quarantine a replacement-token run.
sra_reset();sra_approve();$old=srm_row('agents',1);$obsolete=sra_seed();
$p->exec("UPDATE agents SET auth_token_hash=SHA2('synthetic replacement',256) WHERE id=1");$current=sra_seed();
srm_check(script_run_claim($p,$old)===null && srm_targets($obsolete)[0]['reason_code']==='credential_changed'
    && srm_targets($current)[0]['state']==='pending' && srm_targets($current)[0]['reason_code']==='',
    'stale authentication settles old intent without changing new intent',srr_snapshot($current));
$job=sra_claim();srm_check($job!==null && (int)srm_row('jobs',(int)$job['id'])['script_run_id']===$current,
    'replacement authentication may claim its own frozen intent',srr_snapshot($current));
sra_reset();sra_approve();$run=sra_seed();$authenticated=srm_row('agents',1);$p->exec('UPDATE agents SET is_archived=1 WHERE id=1');
srm_check(script_run_claim($p,$authenticated)===null && srm_targets($run)[0]['reason_code']==='access_changed',
    'archive after authentication closes only undelivered intent',srr_snapshot($run));

// A client row in another tenant cannot authorize this intent, even with an unchanged numeric binding.
sra_reset();sra_approve();$run=sra_seed();$p->exec('UPDATE clients SET tenant_id=2 WHERE id=10');
try {srm_check(sra_claim()===null && srm_targets($run)[0]['reason_code']==='assignment_changed',
    'client binding refusal is recorded instead of aborting poll',srr_snapshot($run));}
finally {$p->exec('UPDATE clients SET tenant_id=1 WHERE id=10');}

// A refused candidate still starts at the tenant row; two-session diagnostics retain the actual wait.
sra_reset();sra_approve();$bad=sra_seed();$good=sra_seed();$p->exec('UPDATE script_runs SET target_count=3 WHERE id='.$bad);
$owner=(int)$p->query('SELECT CONNECTION_ID()')->fetchColumn();$p->beginTransaction();
$p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();
$worker=srm_start_worker([PHP_BINARY,$root.'/admission-worker.php','1','1']);
srm_wait_on_tenant($worker,$owner,'refused-run poll waits on tenant before recording or claiming');
srm_check(srm_events($bad,'target_closed')===0 && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,
    'waiting refusal path makes no early writes',['worker'=>srm_worker_diagnostic($worker)]);
$p->commit();$job=sra_worker_job($worker);
srm_worker_check($job!==null && (int)srm_row('jobs',(int)$job['id'])['script_run_id']===$good
    && srm_events($bad,'paused')===1,'waiting poll records bad run and claims next candidate',$worker);

sra_reset();sra_switch(false);
