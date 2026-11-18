<?php
/** S12 R3/R6/R8-R10. Real migration, dispatch, reconcile, caps and outbox in the disposable repair fixture. */
declare(strict_types=1);
define('WESTY_PRESTATE_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';

$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
$w = westy_workflow_for_session($p,1);
$dispatched = automation_dispatch_candidate(1,['id'=>1,'agent_id'=>1],1);
check(!empty($dispatched['ok']),'R2 existing fixture dispatches the approved Spooler recipe');
$job = (int)$dispatched['job_id'];
$receipt = tenant_query($p,'SELECT * FROM repair_executions WHERE tenant_id=? AND job_id=?',[1,$job])->fetch();
$member = ai_staff_member($p,'l1_tech');
$body = $p->query("SELECT payload FROM jobs WHERE id=$job")->fetchColumn();
check((int)$receipt['ai_staff_id'] === (int)$member['id'] && $body === $recipe['body']
    && $receipt['script_sha256'] === hash('sha256',$body),'R2 exact catalog job and real AI attribution');
// Feed old decisions to the actual approval readers after the import. No approval is written here.
$p->beginTransaction();
try {
    $currentScript = mp_lock_row($p,'scripts',1);
    $automation = mp_lock_row($p,'automations',1);
    $oldBody = substr($body,strpos($body,'Restart-Service Spooler'));
    $oldRevision = mp_catalog_revision(array_replace($recipe,['body'=>$oldBody]));
    $oldScript = array_replace($currentScript,['body'=>$oldBody,'catalog_revision'=>$oldRevision]);
    $oldScriptFp = automation_approval_script_fingerprint($oldScript);
    $oldAutoFp = automation_approval_automation_fingerprint($automation,$oldScriptFp);
    check($oldScriptFp !== '' && $oldAutoFp !== ''
        && automation_approval_script_state($currentScript,[['id'=>1,'fingerprint'=>$oldScriptFp,'decision'=>'approved']]) === MP_APPROVAL_STALE
        && automation_approval_subject_state('automation',$automation,$currentScript,[['id'=>2,'fingerprint'=>$oldAutoFp,'decision'=>'approved']]) === MP_APPROVAL_STALE,
        'R8 old script and automation decisions cannot approve the updated body');
} finally { $p->rollBack(); }
$migration = mp_test_migration('2026-11-21_recipe_prestate.sql');
$fields = ['prestate_state','prestate_json','prestate_sha256','rollback_state','rollback_reason','rollback_job_id'];
$canonical = '{"name":"Spooler","status":"Stopped","start_type":"Automatic"}';
$capture = 'MP-PRESTATE-V1 '.$canonical;
$malicious = '$(Get-Date)';
$invalid = 'MP-PRESTATE-V1 '.json_encode(['name'=>$malicious,'status'=>'Stopped','start_type'=>'Automatic']);
$ordinary = 'The repair did not produce verified sustained recovery. Frankie must review the saved attempt.';
$reason = 'service_not_running_before';
$sentence = westy_repair_rollback_reasons()[$reason];
$resolved = 'Print Spooler recovery completed. Fresh monitoring of the original symptom remained healthy for the full recovery window.';
// The whole escalation is fixed text: the ordinary sentence, what is known about the pre-state, then why nothing was undone.
$said = ['captured'=>'','missing'=>' The computer did not report its state before the fix.',
    'invalid'=>" The computer's record of its state before the fix was not valid and was not saved.",
    'not_run'=>' The fix did not run on the computer.'];

$attempt = static fn()=>westy_repair_current_attempt($p,$w);
$rows = static fn()=>tenant_query($p,"SELECT * FROM ai_actions WHERE tenant_id=? AND job_id=? AND action IN ('recipe_prestate','recipe_rollback') ORDER BY id",
    [1,$job])->fetchAll();
// audit_log carries tenant_id but is not behind the tenancy seam, so it is read directly, as the other suites do.
$audits = static function() use ($p): array {
    $q = $p->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND agent_id=? AND action='westy_repair'
        AND (detail LIKE '% event=prestate!_%' ESCAPE '!' OR detail LIKE '% event=rollback!_%' ESCAPE '!') ORDER BY id");
    $q->execute([1,1]);
    return $q->fetchAll(PDO::FETCH_COLUMN);
};
$pending = static fn()=>json_decode(tenant_query($p,'SELECT pending_payload FROM westy_alert_workflows WHERE tenant_id=? AND id=?',
    [1,$w['id']])->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
$finish = static function(string $status,string $output,bool $delivered=true) use ($p,$job): void {
    if ($delivered) check(repair_execution_claim($p,$job,1),'real fenced delivery in fixture transaction');
    $p->prepare('UPDATE jobs SET status=?,output=?,picked_at=?,exit_code=?,finished_at=UTC_TIMESTAMP() WHERE id=?')
        ->execute([$status,$output,$delivered?gmdate('Y-m-d H:i:s'):null,match ($status) {'done'=>0,'error'=>1,default=>null},$job]);
};
$legacy = static function() use ($p,$w,$finish,$capture,$rows,$audits,$pending,$ordinary): void {
    $p->beginTransaction();
    try {
        check(!westy_repair_prestate_columns($p),'R9 incomplete schema is unavailable');
        $finish('error',$capture);
        check(westy_repair_reconcile($p,$w)['state'] === 'failed' && $pending()['summary'] === $ordinary,'R9 original failed escalation');
        check($rows() === [] && $audits() === [],'R9 no optional writes');
    } finally { $p->rollBack(); }
};
$replayRefused = static function() use ($p,$migration): void {
    try { mp_test_execute_sql_file($p,$migration); }
    catch (PDOException $e) { check((int)$e->errorInfo[1] === 1060,'duplicate column rejects the whole migration'); return; }
    throw new RuntimeException('Duplicate ALTER unexpectedly succeeded');
};
$legacy();
mp_test_execute_sql_file($p,$migration);
check(westy_repair_prestate_columns($p),'fresh migration enables all six columns');
$columnInfo = $p->query("SHOW COLUMNS FROM westy_repair_attempts")->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
$types = ['varchar(16)','varchar(2048)','char(64)','varchar(24)','varchar(64)','int unsigned'];
foreach ($fields as $i=>$field) check($columnInfo[$field]['Type'] === $types[$i] && $columnInfo[$field]['Null'] === 'YES'
    && $columnInfo[$field]['Default'] === null && $attempt()[$field] === null,'fresh nullable column '.$field);
$prior = $attempt();
$replayRefused();
check($attempt() === $prior,'re-apply preserves the pre-existing attempt');
// Simulate manual partial application. The complete migration cannot add just the missing half.
$p->exec('ALTER TABLE westy_repair_attempts DROP COLUMN rollback_state,DROP COLUMN rollback_reason,DROP COLUMN rollback_job_id');
$replayRefused();
$legacy();
check(!array_key_exists('rollback_state',$attempt()) && $attempt()['prestate_state'] === null,'R9 partial ALTER stays partial and untouched');
$p->exec('ALTER TABLE westy_repair_attempts ADD COLUMN rollback_state VARCHAR(24) NULL, ADD COLUMN rollback_reason VARCHAR(64) NULL, ADD COLUMN rollback_job_id INT UNSIGNED NULL');
check(westy_repair_prestate_columns($p),'documented partial recovery restores recording');

// Each rollback restores the same original dispatched job and open session, with no history rewrite in production.
foreach ([
    ['captured',$capture,true,true,'valid'], ['missing',"other\n".$capture,true,true,'valid'],
    ['invalid',$invalid,true,true,'valid'], ['not_run',$capture,false,true,'valid'],
    ['captured',$capture,true,false,'valid'], ['invalid',$capture,true,true,'changed_hash'],
    ['invalid',$capture,true,true,'changed_alert'], [null,$capture,true,true,'unrecognized_rule'],
    ['invalid',$capture,false,true,'picked_without_delivery'], ['not_run',$capture,false,true,'changed_hash'],
] as [$expected,$output,$delivered,$ai,$lineage]) {
    $p->beginTransaction();
    try {
        $finish($delivered?'error':'expired',$output,$delivered);
        if (!$ai) $p->prepare('UPDATE repair_executions SET ai_staff_id=NULL WHERE job_id=?')->execute([$job]);
        if ($lineage === 'changed_hash') $p->prepare('UPDATE jobs SET payload=? WHERE id=?')->execute(['unrelated synthetic job',$job]);
        if ($lineage === 'changed_alert') $p->exec("UPDATE alerts SET rule_key='svc_running:Changed' WHERE id=1");
        if ($lineage === 'unrecognized_rule') $p->exec("UPDATE automation_run_outcomes SET trigger_rule_key='svc_running:Changed'");
        if ($lineage === 'picked_without_delivery') $p->prepare('UPDATE jobs SET picked_at=UTC_TIMESTAMP() WHERE id=?')->execute([$job]);
        check(westy_repair_reconcile($p,$w)['state'] === 'failed','failed recovery for '.($expected ?? 'no record').' '.$lineage);
        $before = [$attempt(),$rows(),$audits(),$pending()];
        $p->prepare('UPDATE jobs SET output=? WHERE id=?')->execute(['different later output',$job]);
        westy_repair_reconcile($p,$w);
        check([$attempt(),$rows(),$audits(),$pending()] === $before,'R10 retry preserves all facts and frozen note');
        [$r,$ledger,$audit,$note] = $before;
        if ($expected === null) {
            // The run's own rule no longer names a recipe: nothing true can be said about it.
            check($r['prestate_state'] === null && $r['rollback_state'] === null && $ledger === [] && $audit === []
                && $note['action'] === 'escalate' && $note['summary'] === $ordinary,'a rule with no recipe records nothing and keeps the ordinary escalation');
            continue;
        }
        // A fix that never reached the computer changed nothing, so there is nothing to undo.
        [$decision,$why]=match ($expected) {
            'not_run'=>['not_needed',null],
            'captured'=>['not_applicable',$reason],
            default=>['unavailable',in_array($lineage,['changed_hash','changed_alert'],true)?'lineage_changed':'prestate_not_recorded'],
        };
        $sha = $expected === 'captured' ? hash('sha256',$canonical) : null;
        check($r['prestate_state'] === $expected && $r['prestate_sha256'] === $sha
            && $r['prestate_json'] === ($sha === null ? null : $canonical),'typed attempt data for '.$expected);
        check($r['rollback_state'] === $decision && $r['rollback_reason'] === $why && $r['rollback_job_id'] === null,'R6 one undo decision');
        check(count($audit) === 2 && str_contains($audit[0],' event=prestate_'.$expected.' ')
            && str_ends_with($audit[1],' event=rollback_'.$decision.' reason='.($why ?? 'fix_not_run')),'exact audit pair');
        check($note['action'] === 'escalate' && $note['summary'] === $ordinary.$said[$expected].($why === null ? '' : ' '.westy_repair_rollback_reasons()[$why]),
            'escalation is exactly the fixed sentences for '.$expected);
        check(!str_contains(json_encode([$before,$p->query('SELECT report FROM westy_diag_sessions WHERE id=1')->fetchColumn()],JSON_THROW_ON_ERROR),$malicious),
            'R3 hostile job output absent from every derived row and note');
        if (!$ai) { check($ledger === [],'ordinary run emits no AI ledger rows'); continue; }
        check(array_column($ledger,'action') === ['recipe_prestate','recipe_rollback'],'R10 exactly one AI row per fact');
        foreach ($ledger as $i=>$row) {
            $detail = json_decode($row['detail'],true,16,JSON_THROW_ON_ERROR);
            $wanted = ['service_code'=>'print_spooler_recovery','cause_code'=>'service_stopped']
                + ($i === 0 ? ['state'=>$expected,'prestate_sha256'=>$sha] : ['decision'=>$decision,'rollback_reason'=>$why]);
            ksort($detail); ksort($wanted); // MySQL JSON does not preserve PHP object ordering.
            check($row['phase'] === 'recorded' && $row['action_class'] === 'C1' && (int)$row['job_id'] === $job
                && $row['script_sha256'] === $receipt['script_sha256'] && (int)$row['ai_staff_id'] === (int)$member['id']
                && $row['actor_user_id'] === null && $detail === $wanted,'R10 ledger identity and data minimization');
        }
    } finally { $p->rollBack(); }
}

// Observe a genuinely healthy window. Exercise both recorded facts against actual cap decisions for another job.
foreach ([['captured',$capture,false],['missing','legacy output',false],['invalid',$invalid,false],['captured',$capture,true]] as [$expected,$output,$fault]) {
    if ($fault) $p->exec("CREATE TRIGGER s12_fixture_prestate BEFORE INSERT ON ai_actions FOR EACH ROW BEGIN
        IF NEW.action='recipe_prestate' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic ledger refusal'; END IF; END");
    $p->beginTransaction();
    try {
        westy_repair_reconcile($p,$w);
        check($attempt()['prestate_state'] === null && $attempt()['rollback_state'] === null,'queued job has no terminal facts');
        $finish('done',$output);
        $stamp = time();
        $at = static fn(int $seconds)=>gmdate('Y-m-d H:i:s',$stamp-$seconds);
        $p->prepare('UPDATE jobs SET finished_at=?,picked_at=? WHERE id=?')->execute([$at(960),$at(1020),$job]);
        $p->prepare('UPDATE automation_run_outcomes SET created_at=? WHERE automation_run_id=?')->execute([$at(1200),$attempt()['automation_run_id']]);
        $p->prepare("UPDATE alerts SET status='resolved',resolved_at=? WHERE id=1")->execute([$at(720)]);
        $p->prepare("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES(1,'svc_running:Spooler','none',1,?)")->execute([$at(120)]);
        for ($ago=900;$ago>=0;$ago-=60) repair_observation_record($p,1,'svc_running:Spooler','none',1.0,$at($ago));
        for ($step=0;$step<3;$step++) westy_repair_reconcile($p,$w);
        check($attempt()['prestate_state'] === ($fault ? null : $expected) && $attempt()['rollback_state'] === null,'pre-state precedes final recovery decision');
        $p->prepare('UPDATE alert_state SET last_eval_at=? WHERE agent_id=1')->execute([$at(0)]);
        check(westy_repair_reconcile($p,$w)['state'] === 'verified','R6 sustained monitoring verifies even with '.$expected.' pre-state');
        $r = $attempt(); $proof = $pending(); $ledger = $rows(); $audit = $audits();
        if ($fault) {
            check($r['prestate_state'] === null && $r['rollback_state'] === null && $ledger === [] && $audit === []
                && $proof['action'] === 'resolve' && $proof['job_id'] === $job && $proof['verification_method'] === 'agent_job_and_alert_recovery'
                && $proof['summary'] === $resolved && $p->query('SELECT status FROM westy_diag_sessions WHERE id=1')->fetchColumn() === 'done',
                'R9 an unavailable ledger preserves the verified session and real resolve');
            continue;
        }
        check($r['rollback_state'] === 'not_needed' && $r['rollback_reason'] === null && $r['rollback_job_id'] === null
            && count($ledger) === 2 && count($audit) === 2 && str_contains($audit[1],'event=rollback_not_needed '),'R6 verified decision once');
        check($proof['action'] === 'resolve' && $proof['job_id'] === $job && $proof['verification_method'] === 'agent_job_and_alert_recovery'
            && preg_match('/\A[a-f0-9]{64}\z/',$proof['evidence_sha256']) && $proof['summary'] === $resolved,
            'a fix that worked keeps its resolve note unchanged, whatever the pre-state record says');
        if ($expected === 'captured') {
            $p->prepare("INSERT INTO jobs(agent_id,job_type,payload) VALUES(1,'powershell',?)")->execute([$body]);
            $nextJob = array_replace($receipt,['job_id'=>(int)$p->lastInsertId()]);
            $p->exec('UPDATE ai_staff_caps SET device_day_actions=2,client_day_actions=2,tenant_day_actions=2 WHERE tenant_id=1');
            check(ai_staff_claim_check($p,$nextJob) === null,'R10 delivered one plus recorded two leaves room for a second job');
            ai_staff_action($p,$member,'delivered','execution',['agent_id'=>1,'client_id'=>1,'action_class'=>'C1']);
            foreach (['device_day_actions','client_day_actions','tenant_day_actions'] as $cap) {
                check(ai_staff_claim_check($p,$nextJob) === 'ai_cap_'.$cap,'positive delivered control for '.$cap);
                $p->exec('UPDATE ai_staff_caps SET '.$cap.'=10 WHERE tenant_id=1');
            }
        }
        $p->prepare('UPDATE westy_repair_attempts SET verified_at=? WHERE automation_run_id=?')->execute([$at(1),$r['automation_run_id']]);
        repair_observation_record($p,1,'svc_running:Spooler','critical',0.0,$at(0));
        westy_repair_recurrences($p);
        check($attempt()['state'] === 'recurrence' && $attempt()['rollback_state'] === 'not_needed'
            && $rows() === $ledger && $audits() === $audit && $pending() === $proof,'recurrence preserves facts and original resolve');
    } finally {
        $p->rollBack();
        if ($fault) $p->exec('DROP TRIGGER s12_fixture_prestate');
    }
}

// A late failure writing the SECOND ledger row rolls back both optional facts, never the ordinary failure/outbox.
// The refusal is one a retry cannot fix. A lock timeout or deadlock goes to the caller instead, as for every ledger write.
$p->exec("CREATE TRIGGER s12_fixture_failure BEFORE INSERT ON ai_actions FOR EACH ROW BEGIN
    IF NEW.action='recipe_rollback' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Synthetic ledger refusal'; END IF; END");
$p->beginTransaction();
$finish('error',$capture);
$p->commit();
check(westy_repair_reconcile($p,$w)['state'] === 'failed' && $pending()['action'] === 'escalate'
    && str_ends_with($pending()['summary'],$sentence),'R9 storage failure preserves real work and the fixed no-undo note');
$originalNote = $pending();
check($attempt()['prestate_state'] === null && $attempt()['rollback_state'] === null && $rows() === [] && $audits() === [],
    'R9 failed savepoint leaves no partial records');
$p->exec('DROP TRIGGER s12_fixture_failure');
westy_repair_reconcile($p,$w);
check($attempt()['prestate_state'] === 'captured' && count($rows()) === 2 && count($audits()) === 2 && $pending() === $originalNote,
    'R9 recording retries independently of the frozen escalation');
echo "PASS repair pre-state migration and reconcile ($pass checks)\n";
