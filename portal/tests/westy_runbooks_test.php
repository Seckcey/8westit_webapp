<?php
/** The same review and isolation cases run with two real PDO connections on SQLite and MySQL. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/westy_lessons_fixture.php';
require_once __DIR__.'/../lib/westy_runbook_queue.php';
require_once $s5Root.'/lib/help_westy.php';

function runbook_seed_lesson(PDO $p, int $tenant, int $client, string $cause, int $successes, array $summaries,
    int $caseNumber, string $kind = 'recipe', array $attempts = []): int
{
    $catalog = $kind === 'recipe' ? 'fix_restart_spooler' : 'fixture_queue_fix';
    $key = $kind === 'recipe' ? 'svc_running:Spooler' : $catalog;
    lesson_sql($p, "INSERT INTO westy_lessons(tenant_id,client_id,cause_code,fix_kind,fix_key,catalog_key,script_sha256,
        verify_outcome,summaries,failed_attempts,successes,first_success_at,last_success_at)
        VALUES (?,?,?,?,?,?,?,'healed',?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)",
        [$tenant,$client,$cause,$kind,$key,$catalog,hash('sha256','version one'),json_encode($summaries,JSON_THROW_ON_ERROR),
         json_encode($attempts,JSON_THROW_ON_ERROR),$successes]);
    $id = (int)$p->lastInsertId();
    for ($index = 0; $index < $successes; $index++) {
        $case = sprintf('abcdef00-0000-4000-8000-%012d', $caseNumber+$index);
        lesson_sql($p, "INSERT INTO westy_lesson_case_marks(tenant_id,case_id,client_id,cause_code,result,lesson_id)
            VALUES (?,?,?,?,'lesson',?)", [$tenant,$case,$client,$cause,$id]);
        lesson_sql($p, "INSERT INTO ai_spend_ledger(tenant_id,case_key,purpose,provider) VALUES (?,?,'planner','openai')", [$tenant,$case]);
    }
    return $id;
}

function runbook_checks(PDO $p, PDO $peer): void
{
    $rule = 'svc_running:Spooler';
    foreach ([31,32] as $tenant) {
        lesson_sql($p, 'INSERT INTO tenants(id,slug,status) VALUES (?,?,?)', [$tenant,'fixture-'.$tenant,'active']);
        lesson_sql($p, "INSERT INTO ai_staff_members(id,tenant_id,role_key,status,actor_key) VALUES (?,?,'reviewer','active',?)",
            [$tenant,$tenant,'ai-staff:fixture-'.$tenant.':reviewer:1']);
        lesson_sql($p, 'INSERT INTO ai_staff_caps(tenant_id) VALUES (?)', [$tenant]);
        foreach (['North Practice','East Practice','Other Practice','Fourth Practice'] as $i=>$name) {
            lesson_sql($p, 'INSERT INTO clients(id,tenant_id,name) VALUES (?,?,?)', [$tenant*100+$i+1,$tenant,$name]);
        }
        lesson_sql($p, 'INSERT INTO agents(id,tenant_id,client_id,hostname,display_name) VALUES (?,?,?,?,?)',
            [$tenant,$tenant,$tenant*100+1,'PX-WORK-17','Lobby Station']);
        lesson_sql($p, 'INSERT INTO users(id,tenant_id,full_name,username,email) VALUES (?,?,?,?,?)',
            [$tenant,$tenant,'Avery Example','fixture.operator','dispatch@example.invalid']);
    }
    $first = runbook_seed_lesson($p,31,3101,$rule,2,['Check service state.','Zephyr.','Bravo.','Delta.','Echo.','Foxtrot.'],101);
    $attempt = ['fix_kind'=>'catalog','fix_key'=>'earlier_fix'];
    $second = runbook_seed_lesson($p,31,3102,$rule,1,['Check service state.','Alpha.'],201,'recipe',[$attempt]);
    runbook_seed_lesson($p,32,3201,$rule,3,['Other tenant evidence.'],101);
    $row = static fn($tenant=31, $cause='svc_running:Spooler', $kind='recipe') => lesson_sql($p,
        'SELECT * FROM westy_runbooks WHERE tenant_id=? AND cause_code=? AND fix_kind=?', [$tenant,$cause,$kind])->fetch(PDO::FETCH_ASSOC);
    $review = static fn() => tenant_scope(31, static fn() => westy_runbooks_review($p,31));
    $draft = static fn() => tenant_scope(31, static fn() => westy_runbooks_draft($p,31));
    $sources = static fn($id) => array_map('intval',lesson_sql($p,'SELECT lesson_id FROM westy_runbook_sources
        WHERE tenant_id=31 AND runbook_id=? ORDER BY lesson_id', [$id])->fetchAll(PDO::FETCH_COLUMN));
    $privacy = ['other practice','PX-WORK-17','Lobby Station','Avery Example','fixture.operator','dispatch@example.invalid',
        '192.0.2.4','2001:db8::44','https://example.invalid/a','C:\\Profiles\\demo','/srv/example/private','\\\\fileserver\\demo'];
    s15_reset_ai(['reviewer']);
    $stub = &$GLOBALS['s15_ai'];
    $stub['data'] = ['finding'=>'approve','reason_code'=>'accurate'];
    $draft();
    $draft();
    $base = $row();
    $ageReview = static function (int $hours) use ($p,$base): void {
        lesson_sql($p,'UPDATE westy_runbooks SET updated_at=? WHERE tenant_id=31 AND id=?',
            [gmdate('Y-m-d H:i:s',time()-$hours*3600),$base['id']]);
    };
    s5_check($base && $base['status']==='draft' && $base['drafted_by']==='milepost-template-v1' && (int)$base['successes']===3
        && (int)$base['client_count']===2 && $sources($base['id'])===[$first,$second] && count($stub['calls'])===0,
        'three successes at two clients produce one deterministic draft and two unique source links');
    s5_check(tenant_scope(32,static fn() => westy_runbooks_draft($p,32))['draft']===0 && !$row(32), 'three successes at one client cannot borrow another tenant for quorum');
    s5_check($base['title']==='Print Spooler recovery for Printing needs a check'
        && str_contains($base['body'], "Confirm first\n- Check service state.\n- Alpha.\n- Bravo.\n- Delta.\n- Echo.")
        && !str_contains($base['body'],'Foxtrot.') && str_contains($base['body'],"Didn't work\n- catalog earlier_fix")
        && str_ends_with($base['body'],'Worked 3 times at 2 clients.'), 'template uses the alert title, five ranked checks, failed fixes and counts');
    s5_check(!westy_runbook_fix_resolves($p,32,$base) && !tenant_scope(31,static fn() => westy_runbook_fix_resolves($p,31,array_replace($base,['catalog_key'=>'other']))),
        'read-time resolution checks the owner and the exact recipe catalog identity');

    foreach ($privacy as $n=>$value) {
        $cause = 'privacy_'.$n;
        runbook_seed_lesson($p,31,3101,$cause,2,['Private observation '.$value],1000+$n*10);
        runbook_seed_lesson($p,31,3102,$cause,1,['Observe queue.'],1003+$n*10);
    }
    $draft();
    foreach ($privacy as $n=>$value) {
        $held = $row(31,'privacy_'.$n);
        s5_check($held['status']==='refused_scrub' && $held['title']==='Runbook withheld' && $held['body']==='',
            'privacy hit '.($n+1).' withholds the complete text');
    }
    s5_check(!westy_runbook_private('Read/write access', 'Check TCP/IP and/or read/write permissions.', [])
        && westy_runbook_private('Check files','Look in logs/archive/today.', [])
        && westy_runbook_private('Check files','Inspect /etc and /home.', [])
        && westy_runbook_private('Check files','Check drive C:', []) && westy_runbook_private('Check files','Inspect ./logs.', []),
        'ordinary slash phrases pass while relative paths and known filesystem roots are withheld');
    s15_reset_ai();
    $review();
    s5_check($row()['status']==='needs_reviewer' && !$stub['calls'],
        'an inherited base selection and scrub refusals make zero provider calls');
    $ageReview(23);
    $waiting = $row();
    s5_check($draft()['draft']===0 && array_sum($review())===0 && $row()===$waiting && !$stub['calls'],
        'hourly refresh preserves the waiting row and its original clock before 24 hours');
    s15_reset_ai(['reviewer']);
    $stub['data'] = ['finding'=>'approve','reason_code'=>'accurate'];
    $sourceCase = 'abcdef00-0000-4000-8000-000000000201';
    lesson_sql($p,"INSERT INTO ai_spend_ledger(tenant_id,case_key,purpose,provider) VALUES (31,?,'planner','anthropic')",[$sourceCase]);
    $ageReview(24); $draft();
    s5_check($review()['needs_reviewer']===1 && $row()['status']==='needs_reviewer' && !$stub['calls'],
        'one matching planner among multiple source providers prevents the paid call when the daily retry is due');
    lesson_sql($p,"DELETE FROM ai_spend_ledger WHERE tenant_id=31 AND case_key=? AND provider='anthropic'",[$sourceCase]);
    lesson_sql($p,"DELETE FROM ai_spend_ledger WHERE tenant_id=31 AND case_key=? AND purpose='planner'",[$sourceCase]);
    $ageReview(24); $draft();
    s5_check($review()['needs_reviewer']===1 && !$stub['calls'], 'one missing planner record among three source cases prevents the call');
    lesson_sql($p,"INSERT INTO ai_spend_ledger(tenant_id,case_key,purpose,provider) VALUES (31,?,'planner','openai')",[$sourceCase]);
    lesson_sql($p,"INSERT INTO westy_lesson_case_marks(tenant_id,case_id,client_id,cause_code,result,lesson_id)
        VALUES (31,'failed-note-fixture',3102,?,'failed_note',?)",[$rule,$second]);
    $p->exec("DELETE FROM ai_staff_members WHERE tenant_id=31 AND role_key='reviewer'");
    $ageReview(24); $draft();
    s5_check($review()['needs_reviewer']===1 && !$stub['calls'], 'an active model without a tenant reviewer member makes no call');
    $p->exec("INSERT INTO ai_staff_members(id,tenant_id,role_key,status,actor_key) VALUES (31,31,'reviewer','paused','ai-staff:fixture-31:reviewer:1')");
    $ageReview(24); $draft();
    s5_check($review()['needs_reviewer']===1 && !$stub['calls'], 'a paused reviewer cannot spend');
    $p->exec("UPDATE ai_staff_members SET status='active' WHERE id=31");
    $p->exec('DELETE FROM ai_staff_caps WHERE tenant_id=31');
    $ageReview(24); $draft(); $review();
    s5_check($row()['status']==='needs_reviewer' && $row()['reason_code']==='ai_spend_unavailable'
        && (int)$row()['review_attempts']===0 && !$stub['calls'], 'an unavailable reservation consumes no paid attempt');
    $p->exec('INSERT INTO ai_staff_caps(tenant_id) VALUES (31)');
    $p->exec('UPDATE ai_staff_caps SET tenant_day_micro_usd=0 WHERE tenant_id=31');
    $ageReview(24); $draft(); $review();
    s5_check($row()['status']==='needs_reviewer' && $row()['reason_code']==='ai_cap_tenant' && !$stub['calls'],
        'a spend refusal preserves its exact reason and makes no provider call');
    $ageReview(24);
    s5_check($draft()['draft']===1 && $review()['needs_reviewer']===1 && $row()['reason_code']==='ai_cap_tenant',
        'the unchanged cap gets one check after 24 hours');
    $waiting = $row();
    s5_check($draft()['draft']===0 && array_sum($review())===0 && $row()===$waiting
        && (int)$waiting['review_attempts']===0 && !$stub['calls'], 'a second cap refusal starts a new wait without spending');
    $p->exec('UPDATE ai_staff_caps SET tenant_day_micro_usd=10000000 WHERE tenant_id=31');
    $p->exec('UPDATE ai_staff_caps SET client_month_micro_usd=0 WHERE tenant_id=31');
    lesson_sql($p,"INSERT INTO ai_spend_ledger(tenant_id,case_key,purpose,provider) VALUES (32,?,'planner','anthropic'),(31,?,'reviewer','anthropic'),
        (31,?,'planner','anthropic')",[$sourceCase,$sourceCase,strtoupper($sourceCase)]);
    // A reviewer override can name a model outside the reviewed catalog (a version 2 answer). The runbook
    // reviewer never reads the Assistant gate, so it reviews on such a model only while an administrator's
    // approval of the Assistant's current configuration is in force.
    $ageReview(24); $draft();
    $before = $row();
    $unlisted = ['version'=>2,'provider'=>'anthropic','auth'=>'api_key','model'=>'claude-synthetic-9','effort'=>'low','model_info'=>[
        'label'=>'Synthetic model','efforts'=>['low','high'],'default_effort'=>'low','max_input_tokens'=>200000,'max_output_tokens'=>16000,
        'capabilities'=>['text','structured','tools'],'rates'=>['input'=>2000000,'cached_input'=>500000,'cache_write'=>0,'cache_write_1h'=>0,'output'=>6000000],
        'rates_basis'=>'provider']];
    $stub['change_reply'] = static fn(array $reply, array $request): array => isset($request['role'])
        ? array_replace(array_diff_key($reply,['catalog'=>1]),$unlisted) : $reply;
    $picked = tenant_scope(31, static fn() => ai_resolve_selection([],'reviewer'));
    s5_check($picked['model']==='claude-synthetic-9' && $picked['_tenant_ai_role_source']==='override' && $picked['_tenant_ai_auth']==='api_key'
        && $review()['needs_reviewer']===1 && $row()['status']==='needs_reviewer' && !$stub['calls'],
        'a reviewer on a model outside the reviewed catalog waits for a reviewer and makes no call while no approval is in force');
    $assistant = tenant_scope(31, static fn() => ai_assistant_fingerprint(ai_assistant_material(), true));
    lesson_sql($p,"INSERT INTO automation_approval_decisions(id,tenant_id,subject_type,subject_id,fingerprint,decision)
        VALUES (900,32,'assistant',1,?,'approved'),(901,31,'assistant',1,?,'rejected')",[$assistant,$assistant]);
    $ageReview(24); $draft();
    s5_check($review()['needs_reviewer']===1 && !$stub['calls'], 'another tenant’s approval, or a rejection, is not an approval in force');
    lesson_sql($p,"INSERT INTO automation_approval_decisions(id,tenant_id,subject_type,subject_id,fingerprint,decision)
        VALUES (902,31,'assistant',1,?,'approved')",[$assistant]);
    $ageReview(24); $draft(); $review();
    s5_check(count($stub['calls'])===1 && $stub['calls'][0]['model']==='claude-synthetic-9' && $row()['status']==='approved'
        && $row()['approved_by']==='anthropic:claude-synthetic-9', 'with an administrator’s approval in force that reviewer reviews on its model');
    // Put the draft, the ledger and the fixture back: the cases below review on the reviewed catalog model.
    unset($stub['change_reply']);
    $stub['calls'] = [];
    lesson_sql($p,'DELETE FROM automation_approval_decisions WHERE id IN (900,901,902)');
    lesson_sql($p,"DELETE FROM ai_spend_ledger WHERE tenant_id=31 AND purpose='reviewer' AND ai_staff_id=31");
    lesson_sql($p,'UPDATE westy_runbooks SET status=?,reason_code=?,approved_by=?,approved_at=?,review_attempts=?,title=?,body=?,updated_at=? WHERE id=?',
        [$before['status'],$before['reason_code'],$before['approved_by'],$before['approved_at'],$before['review_attempts'],$before['title'],$before['body'],
            $before['updated_at'],$base['id']]);
    $ageReview(24); $draft();
    $observed = [];
    $stub['during_call'] = static function ($selection,$request) use ($p,$peer,$base,&$observed) {
        $observed['reserved'] = lesson_sql($peer,"SELECT * FROM ai_spend_ledger WHERE tenant_id=31 AND purpose='reviewer' AND ai_staff_id=31")->fetch(PDO::FETCH_ASSOC);
        $observed['claim'] = lesson_sql($peer,'SELECT status FROM westy_runbooks WHERE id=?',[$base['id']])->fetchColumn();
        $observed['competing'] = westy_runbooks_review($peer,31);
        $observed['transaction'] = $p->inTransaction();
        $observed['wire'] = json_decode($request['messages'][0]['content'][0]['text'],true,32,JSON_THROW_ON_ERROR);
        $observed['schema'] = $request['output_config']['format']['schema'];
        $observed['prompt'] = $request['system'];
    };
    $review();
    unset($stub['during_call']);
    $approved = $row();
    $reserved = $observed['reserved'];
    $settled = $reserved ? lesson_sql($peer,'SELECT * FROM ai_spend_ledger WHERE id=?',[$reserved['id']])->fetch(PDO::FETCH_ASSOC) : null;
    s5_check($reserved && (int)$reserved['reserve_micro_usd'] > 0 && $reserved['settled_at'] === null
        && $reserved['case_key'] === 'runbook:'.$base['id'] && $reserved['client_id'] === null && $reserved['session_id'] === null
        && $reserved['agent_id'] === null && $reserved['case_owner_user_id'] === null && $settled['settled_at'] !== null
        && (int)$settled['cost_micro_usd'] > 0 && $settled['usage_json'] !== null,
        'the tenant reviewer reserves before inference and settles the same runbook ledger row from the receipt');
    s5_check($observed['claim']==='reviewing' && !$observed['transaction'] && array_sum($observed['competing'])===0
        && count($stub['calls'])===1 && $approved['status']==='approved' && $approved['reason_code']==='accurate'
        && $approved['approved_by']==='anthropic:claude-sonnet-5-5' && $approved['approved_at'] !== null,
        'a committed claim on two connections permits one different-family approval and records its date');
    s5_check($observed['wire']===['untrusted_data'=>westy_untrusted_fields(['title'=>$base['title'],'body'=>$base['body']])]
        && $observed['schema']['additionalProperties']===false && $observed['schema']['required']===['finding','reason_code']
        && $observed['schema']['properties']['reason_code']['enum']===WESTY_RUNBOOK_REASONS
        && $observed['prompt']===WESTY_RUNBOOK_REVIEW_PROMPT, 'the provider receives the complete draft in untrusted fields and a closed result schema');
    runbook_seed_lesson($p,31,3103,$rule,1,['Later observation.'],301);
    $draft();
    s5_check($row()['body']===$approved['body'] && (int)$row()['successes']===4 && (int)$row()['client_count']===3
        && $sources($base['id'])===[$first,$second], 'approved wording and its reviewed sources stay fixed as live counts grow');
    lesson_sql($p,"UPDATE westy_runbooks SET status='withdrawn',withdrawn_by=31,withdrawn_at=CURRENT_TIMESTAMP WHERE id=?",[$base['id']]);
    $withdrawn = $row();
    $draft(); $review();
    s5_check($row()===$withdrawn && count($stub['calls'])===1, 'a withdrawal leaves every stored field intact and prevents another call');
    lesson_sql($p,'UPDATE westy_runbooks SET allow_again=2 WHERE id=?',[$base['id']]);
    $draft();
    s5_check($row()['status']==='withdrawn' && (int)$row()['allow_again']===2, 'only the explicit Allow again value releases a withdrawal');
    lesson_sql($p,'UPDATE westy_runbooks SET allow_again=1 WHERE id=?',[$base['id']]);
    $draft();
    s5_check($row()['status']==='draft' && (int)$row()['allow_again']===0 && $row()['approved_by']===null
        && str_ends_with($row()['body'],'Worked 4 times at 3 clients.'), 'Allow again consumes the flag and rebuilds from current sources');
    $stub['http']=503;
    $review();
    s5_check($row()['status']==='draft' && $row()['reason_code']===null && count($stub['calls'])===2, 'a provider error returns the row to draft once for the next hour');
    $stub['http']=200;
    $stub['data']=['finding'=>'approve','reason_code'=>'accurate','extra'=>'private reply'];
    $review();
    s5_check($row()['status']==='draft' && !str_contains(json_encode($row()),'private reply'), 'extra model output cannot be published or stored');
    $stub['data']=['finding'=>'refuse','reason_code'=>'unsafe_step'];
    $review();
    $rejected=$row();
    lesson_sql($p,'UPDATE westy_lessons SET successes=successes+1 WHERE id=?',[$first]);
    $draft(); $review();
    s5_check($rejected['status']==='refused' && $rejected['reason_code']==='unsafe_step' && $rejected['approved_by']===null
        && $row()===$rejected && count($stub['calls'])===4, 'a refusal persists when the same lesson only gains successes');
    runbook_seed_lesson($p,31,3104,$rule,1,['New corroboration.'],401);
    $draft();
    s5_check($row()['status']==='draft' && count($sources($base['id']))===4, 'a larger source set reopens a refused draft');
    $stub['during_call']=static function () use ($peer,$base) {
        $status = mp_active_tenant_write($peer, 31, static fn() => mp_westy_runbook_change($peer,31,31,(int)$base['id'],'withdraw'));
        s5_check($status === 303, 'the administrator can withdraw a claimed draft on a second connection');
    };
    $review();
    unset($stub['during_call']);
    $afterWithdraw = $row();
    s5_check($afterWithdraw['status']==='withdrawn' && (int)$afterWithdraw['withdrawn_by']===31
        && $afterWithdraw['withdrawn_at']!==null && (int)$afterWithdraw['allow_again']===0 && $afterWithdraw['approved_at']===null,
        'withdrawal during an in-flight call wins over the late answer');

    // An Allow again request already queued by the previous version can still carry its old count.
    lesson_sql($p,'UPDATE westy_runbooks SET allow_again=1,review_attempts=3 WHERE id=?',[$base['id']]);
    $stub['http']=503;
    $beforeErrors=count($stub['calls']);
    $unknownCharges=static fn() => (int)lesson_sql($p,"SELECT COUNT(*) FROM ai_spend_ledger WHERE tenant_id=31 AND case_key=?
        AND purpose='reviewer' AND cost_micro_usd IS NULL AND reserve_micro_usd>0",['runbook:'.$base['id']])->fetchColumn();
    $beforeCharges=$unknownCharges();
    for ($attempt=1; $attempt<=4; $attempt++) {
        $draft(); $review();
        $retry=$row();
        s5_check((int)$retry['review_attempts']===min(3,$attempt)
            && $retry['status']===($attempt<3?'draft':'needs_reviewer')
            && $retry['reason_code']===($attempt<3?null:'review_failed')
            && count($stub['calls'])===$beforeErrors+min(3,$attempt), 'provider-error pass '.$attempt.' observes the three-attempt limit');
    }
    s5_check($unknownCharges()===$beforeCharges+3,'each ambiguous provider failure retains its own reservation against the runbook and MSP caps');
    lesson_sql($p,"INSERT INTO clients(id,tenant_id,name) VALUES(3105,31,'Fifth Practice')");
    runbook_seed_lesson($p,31,3105,$rule,1,['New independent source.'],451);
    $draft();
    s5_check($row()['status']==='draft' && (int)$row()['review_attempts']===0, 'new sources reset a held draft’s retry counter');
    $stub['http']=200;
    $stub['data']=['finding'=>'approve','reason_code'=>'unsafe_step'];
    $review(); $draft(); $review();
    s5_check($row()['status']==='refused' && $row()['reason_code']==='inconsistent_answer' && count($stub['calls'])===$beforeErrors+4,
        'a schema-valid contradictory decision is refused without another paid attempt');

    // Simulate loss of the worker after commit. Inspect the recovered row without starting a model call.
    $recent=gmdate('Y-m-d H:i:s',time()-3600);
    $expired=gmdate('Y-m-d H:i:s',time()-7201);
    lesson_sql($p,"UPDATE westy_runbooks SET status='reviewing',reason_code='claim_lost',review_attempts=1,updated_at=? WHERE id=?",[$recent,$base['id']]);
    $review();
    s5_check($row()['status']==='reviewing' && (int)$row()['review_attempts']===1, 'a recent review lease stays with its worker');
    lesson_sql($p,'UPDATE westy_runbooks SET updated_at=? WHERE id=?',[$expired,$base['id']]);
    $stub['during_call']=static function () use ($row) {
        s5_check((int)$row()['review_attempts']===2 && $row()['reason_code']!=='claim_lost', 'an expired claim is counted and replaced before the next call');
    };
    $review();
    unset($stub['during_call']);
    s5_check($row()['status']==='refused' && (int)$row()['review_attempts']===2, 'a review pass recovers a two-hour-old claim');
    lesson_sql($p,"UPDATE westy_runbooks SET status='reviewing',reason_code='claim_lost',updated_at=? WHERE id=?",[$expired,$base['id']]);
    $beforeLease=count($stub['calls']);
    $review(); $draft(); $review();
    s5_check($row()['status']==='needs_reviewer' && $row()['reason_code']==='review_failed' && (int)$row()['review_attempts']===3
        && count($stub['calls'])===$beforeLease, 'the third lost review is held without replaying it');

    tenant_scope(31,static function () use ($p,$base): void {
        foreach (['withdraw','allow_again'] as $action) {
            mp_active_tenant_write($p,31,static fn() => mp_westy_runbook_change($p,31,31,(int)$base['id'],$action));
        }
    });
    $draft();
    s5_check($row()['status']==='draft' && (int)$row()['review_attempts']===0, 'Allow again gives the same sources a fresh review budget');
    $stub['data']=['finding'=>'approve','reason_code'=>'accurate'];
    $beforeCalls=count($stub['calls']);
    $beforeCharges=$unknownCharges();
    // Inserts still reserve spend. Only the update recording the successful stub receipt fails.
    $p->exec('CREATE TRIGGER fixture_settle_failure BEFORE UPDATE ON ai_spend_ledger FOR EACH ROW '
        .($p->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ? "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture settlement failure'"
            : "BEGIN SELECT RAISE(ABORT,'fixture settlement failure'); END"));
    try {
        for ($attempt=1; $attempt<=3; $attempt++) {
            $draft(); $review();
            $retry=$row();
            s5_check((int)$retry['review_attempts']===$attempt && $retry['status']===($attempt<3?'draft':'needs_reviewer')
                && $retry['reason_code']===($attempt<3?null:'review_failed') && $retry['approved_by']===null
                && count($stub['calls'])===$beforeCalls+$attempt && $unknownCharges()===$beforeCharges+$attempt,
                'a successful provider call with an unsettled receipt counts once on attempt '.$attempt);
        }
        $ageReview(25); $draft(); $review();
        s5_check($row()['reason_code']==='review_failed' && (int)$row()['review_attempts']===3
            && count($stub['calls'])===$beforeCalls+3, 'the daily retry cannot buy a fourth call after settlement failures');
    } finally {
        $p->exec('DROP TRIGGER fixture_settle_failure');
    }

    $p->exec("UPDATE westy_runbooks SET status='approved',reason_code='accurate' WHERE tenant_id=31 AND cause_code='svc_running:Spooler'");
    $p->exec("UPDATE westy_lessons SET didnt_work_count=successes WHERE tenant_id=31 AND cause_code='svc_running:Spooler'");
    $draft();
    s5_check($row()['status']==='stale' && $row()['reason_code']==='fix_failed', 'surviving failed sources retire a previously approved fix');
    $p->exec("UPDATE westy_lessons SET didnt_work_count=0 WHERE tenant_id=31 AND cause_code='svc_running:Spooler'");
    $p->exec("UPDATE westy_runbooks SET status='withdrawn',allow_again=0 WHERE tenant_id=31 AND cause_code='svc_running:Spooler'");

    $catKey='fixture_queue_fix';
    lesson_sql($p,"INSERT INTO scripts(id,tenant_id,body,catalog_key,catalog_revision,catalog_imported_at,version,language,name)
        VALUES (310,31,'version one',?,?,'2026-01-01 00:00:00',1,'powershell','Queue recovery')",[$catKey,hash('sha256',$catKey)]);
    $script=lesson_sql($p,'SELECT * FROM scripts WHERE id=310')->fetch(PDO::FETCH_ASSOC);
    runbook_seed_lesson($p,31,3101,$rule,2,['Inspect queue.'],501,'catalog');
    runbook_seed_lesson($p,31,3102,$rule,1,['Inspect queue.'],601,'catalog');
    $draft();
    s5_check(!$row(31,$rule,'catalog'), 'matching script bytes without current approval cannot draft');
    lesson_sql($p,"INSERT INTO automation_approval_decisions(id,tenant_id,subject_type,subject_id,fingerprint,decision)
        VALUES (310,31,'script',310,?,'approved')",[automation_approval_script_fingerprint($script)]);
    $draft();
    $stub['data']=['finding'=>'approve','reason_code'=>'accurate'];
    $review();
    $cat=$row(31,$rule,'catalog');
    s5_check($cat['status']==='approved' && $cat['title']==='Queue recovery for Printing needs a check' && westy_runbook_fix_resolves($p,31,$cat),
        'a current tenant catalog approval and its exact body qualify at draft and read time');
    $p->exec("UPDATE scripts SET body='version two' WHERE id=310");
    $revised=lesson_sql($p,'SELECT * FROM scripts WHERE id=310')->fetch(PDO::FETCH_ASSOC);
    lesson_sql($p,"INSERT INTO automation_approval_decisions(id,tenant_id,subject_type,subject_id,fingerprint,decision)
        VALUES (311,31,'script',310,?,'approved')",[automation_approval_script_fingerprint($revised)]);
    s5_check(westy_runbook_recall_block($p,31,$rule,null,32768) === '' && $row(31,$rule,'catalog')['status'] === 'stale',
        'planner lookup marks a changed script stale even when the replacement has its own approval');
    $draft();
    s5_check(!westy_runbook_fix_resolves($p,31,$cat) && $row(31,$rule,'catalog')['status']==='stale',
        'even an approved replacement body cannot inherit the old runbook');
    $p->exec("UPDATE scripts SET body='version one' WHERE id=310");
    $draft(); $review();
    $p->exec('DELETE FROM scripts WHERE id=310');
    $matches = tenant_scope(31, static fn() => mp_help_westy_matches(['role'=>'tech','tenant_id'=>31],'queue recovery',$p));
    s5_check(!$matches && $row(31,$rule,'catalog')['status'] === 'stale', 'chat marks the deleted catalog fix stale before cron runs');
    $draft();
    s5_check(!westy_runbook_fix_resolves($p,31,$cat) && $row(31,$rule,'catalog')['status']==='stale',
        'deleting the reviewed script invalidates read-time resolution and the approved row');

    $addMark=static function(int $tenant,int $number,int $client) use ($p,$rule) {
        lesson_sql($p,"INSERT INTO westy_lesson_case_marks(tenant_id,case_id,client_id,cause_code,result,created_at)
            VALUES (?,?,?,?,'no_fix',?)",[$tenant,sprintf('01234567-0000-4000-8000-%012d',$number),$client,$rule,'2026-11-0'.$number.' 10:00:00']);
    };
    foreach ([31,32] as $tenant) {
        $addMark($tenant,1,$tenant*100+1); $addMark($tenant,2,$tenant*100+1);
        $addMark($tenant,3,$tenant===31 ? 3102 : 3201);
    }
    $requests=static fn($tid) => lesson_sql($p,'SELECT * FROM westy_recipe_requests WHERE tenant_id=?',[$tid])->fetchAll(PDO::FETCH_ASSOC);
    s5_check(westy_runbooks_preview($p,31)['recipe_request_groups']===1 && westy_runbooks_preview($p,32)['recipe_request_groups']===0
        && !$requests(31) && !$requests(32), 'read-only preview counts qualifying groups without writing a request');
    westy_runbooks_recipe_requests($p,31); westy_runbooks_recipe_requests($p,31); westy_runbooks_recipe_requests($p,32);
    $request=$requests(31);
    s5_check(count($request)===1 && (int)$request[0]['cases']===3 && (int)$request[0]['clients']===2 && !$requests(32),
        'identical no-fix cases remain separate and replay does not duplicate requests');
    $addMark(31,4,3103); $addMark(32,4,3202);
    westy_runbooks_recipe_requests($p,31); westy_runbooks_recipe_requests($p,32);
    $updated=$requests(31)[0];
    s5_check($request[0]['id']===$updated['id'] && (int)$updated['cases']===4 && (int)$updated['clients']===3
        && $updated['first_seen_at']==='2026-11-01 10:00:00' && $updated['last_seen_at']==='2026-11-04 10:00:00'
        && (int)$requests(32)[0]['clients']===2, 'request counts and first/last mark times upsert independently for both tenants');
    runbook_seed_lesson($p,32,3202,$rule,1,['Tenant B check.'],201);
    tenant_scope(32,static fn() => westy_runbooks_draft($p,32));
    s5_check((int)$row(32)['successes']===4 && (int)$row(32)['client_count']===2
        && str_contains($row(32)['body'],'Other tenant evidence.') && !str_contains($row(32)['body'],'New corroboration.')
        && !str_contains($row()['body'],'Tenant B check.'), 'two qualified tenants each retain their own runbook and source text');

    $privacyRow=$row(31,'privacy_0');
    lesson_sql($p,"UPDATE westy_lessons SET summaries='[]',successes=successes+1 WHERE tenant_id=31 AND cause_code='privacy_0'");
    $draft();
    s5_check($row(31,'privacy_0')===$privacyRow, 'removing a name from old sources alone cannot reopen a scrub refusal');
    runbook_seed_lesson($p,31,3103,'privacy_0',1,['Check current state.'],2001);
    $draft();
    s5_check($row(31,'privacy_0')['status']==='draft','a new source allows a scrub refusal to be rebuilt and checked again');
    $p->exec("UPDATE westy_lessons SET didnt_work_count=successes WHERE tenant_id=31 AND cause_code='privacy_0' AND client_id IN (3101,3102)");
    $calls=count($stub['calls']);
    $review();
    s5_check($row(31,'privacy_0')['status']==='stale' && count($stub['calls'])===$calls,
        'loss of recallable support between draft and review prevents a paid call');
    $p->exec("DELETE FROM ai_spend_ledger WHERE tenant_id=32 AND purpose='planner'");
    tenant_scope(32,static fn()=>westy_runbooks_review($p,32));
    s5_check($row(32)['status']==='needs_reviewer' && count($stub['calls'])===$calls, 'no source planner history cannot establish independence');
    runbook_seed_lesson($p,32,3203,$rule,1,['Another observation.'],4201);
    tenant_scope(32,static fn()=>westy_runbooks_draft($p,32));
    s5_check($row(32)['status']==='draft' && (int)$row(32)['client_count']===3,
        'a larger source set reopens a waiting runbook immediately');
    for ($i=0; $i<4; $i++) {
        runbook_seed_lesson($p,31,3101,'budget_'.$i,2,['Verify queue.'],3000+$i*10);
        runbook_seed_lesson($p,31,3102,'budget_'.$i,1,['Verify queue.'],3002+$i*10);
    }
    $draft();
    $batch=$review();
    s5_check($batch['approved']===3 && count($stub['calls'])===$calls+3 && westy_runbooks_preview($p,31)['drafts_awaiting_review']===1,
        'the default hourly budget stops after three calls and leaves the next draft queued');

    $cause = 'shared_fixture_alert';
    $caseId = '03000000-0000-4000-8000-000000000001';
    $books = [];
    foreach ([31,32] as $tenant) {
        lesson_sql($p, "INSERT INTO westy_runbooks(tenant_id,cause_code,fix_kind,fix_key,catalog_key,script_sha256,
            title,body,status,drafted_by,successes,client_count) VALUES (?,?,'recipe',?,'fix_restart_spooler',?,
            'Shared fixture title',?,'approved','fixture',3,2)", [$tenant,$cause,$rule,str_repeat('0',64),'Evidence '.$tenant]);
        $books[$tenant] = (int)$p->lastInsertId();
    }
    foreach ($books as $tenant => $id) {
        $other = $tenant === 31 ? 32 : 31;
        $recall = tenant_scope($tenant,static fn() => westy_runbook_recall_block($p,$tenant,$cause,$caseId,32768));
        $repeat = tenant_scope($tenant,static fn() => westy_runbook_recall_block($p,$tenant,$cause,$caseId,32768));
        $entries = json_decode(substr($recall,strlen(WESTY_RUNBOOK_RECALL_SEPARATOR)),true,16,JSON_THROW_ON_ERROR);
        $chat = tenant_scope($tenant,static fn() => mp_help_westy_matches(['role'=>'tech','tenant_id'=>$tenant],'shared fixture title',$p));
        s5_check($recall === $repeat && array_column($entries,'id') === [$id] && $entries[0]['body'] === 'Evidence '.$tenant
            && array_column($chat,'id') === ['runbook-'.$id] && !str_contains(mp_help_westy_block($chat), 'Evidence '.$other),
            'recall and chat use only the signed-in MSP for identical runbook titles and causes, MSP '.$tenant);
        s5_check((int)lesson_sql($p,'SELECT COUNT(*) FROM westy_runbook_recalls WHERE tenant_id=? AND case_id=? AND runbook_id=?',
            [$tenant,$caseId,$id])->fetchColumn() === 1, 'replayed recall has one receipt for MSP '.$tenant);
    }
    tenant_scope(32,static function () use ($p): void {
        $cause='retention_fixture';
        runbook_seed_lesson($p,32,3201,$cause,2,['Confirm state.'],7001);
        runbook_seed_lesson($p,32,3202,$cause,1,['Confirm state.'],7011);
        westy_runbooks_draft($p,32);
        lesson_sql($p,"UPDATE westy_runbooks SET status='approved',approved_by='fixture:reviewer',reason_code='accurate' WHERE tenant_id=32 AND cause_code=?",[$cause]);
        $snapshot=static fn() => lesson_sql($p,'SELECT id,status,title,body,approved_by FROM westy_runbooks WHERE tenant_id=32 AND cause_code=?',[$cause])->fetch(PDO::FETCH_ASSOC);
        $before=$snapshot();
        lesson_sql($p,'UPDATE westy_lessons SET last_success_at=? WHERE tenant_id=32 AND cause_code=?',[gmdate('Y-m-d H:i:s',time()-366*86400),$cause]);
        s5_check(westy_lessons_retention($p,32)===2 && !lesson_sql($p,'SELECT 1 FROM westy_runbook_sources WHERE tenant_id=32 AND runbook_id=?',[$before['id']])->fetchColumn(),
            'retention expires both reviewed lessons and their source links');
        westy_runbooks_draft($p,32);
        s5_check($snapshot()===$before,'retention preserves the approved wording and attribution while the recipe still resolves');
    });
    tenant_scope(31,static function () use ($p,$cause,$caseId,$books): void {
        mp_active_tenant_write($p,31,static fn() => westy_recipe_override_write($p,'fix_restart_spooler',true,31,null));
        $state=static fn() => lesson_sql($p,'SELECT status FROM westy_runbooks WHERE tenant_id=31 AND id=?',[$books[31]])->fetchColumn();
        $restore=static fn() => lesson_sql($p,"UPDATE westy_runbooks SET status='approved' WHERE tenant_id=31 AND id=?",[$books[31]]);
        s5_check(westy_runbook_recall_block($p,31,$cause,$caseId,4000)==='' && $state()==='stale','planner recall skips a recipe turned off for this tenant');
        $restore();
        s5_check(!mp_help_westy_matches(['role'=>'tech','tenant_id'=>31],'shared fixture title',$p) && $state()==='stale','staff chat skips the turned-off recipe');
        $restore();
        westy_runbooks_draft($p,31);
        s5_check($state()==='stale' && lesson_sql($p,'SELECT status FROM westy_runbooks WHERE id=?',[$books[32]])->fetchColumn()==='approved',
            'cron independently marks the disabled recipe stale only for its tenant');
        mp_active_tenant_write($p,31,static fn() => westy_recipe_override_write($p,'fix_restart_spooler',false,31,null));
        $restore();
        westy_runbooks_draft($p,31);
        s5_check($state()==='approved','an approved snapshot survives with no remaining source lessons and its fix still enabled');
        $GLOBALS['CONFIG']['westy_repairs']['recipes']['fix_restart_spooler']=false;
        try {
            s5_check(westy_runbook_read($p,31,$books[31])===null && $state()==='stale','the site configuration can turn off a default recipe before tenant policies are installed');
        } finally {
            unset($GLOBALS['CONFIG']['westy_repairs']['recipes']['fix_restart_spooler']);
        }
    });
    try {
        westy_runbook_record_recalls($p,31,$caseId,[$books[32]]);
        throw new RuntimeException('Mixed-MSP receipt accepted');
    } catch (PDOException $error) {
        s5_check($error->getCode() === '23000', 'composite receipt FK rejects another MSP’s runbook');
    }
    lesson_sql($p,'DELETE FROM westy_runbooks WHERE tenant_id=31 AND id=?',[$books[31]]);
    s5_check(lesson_sql($p,'SELECT tenant_id FROM westy_runbook_recalls WHERE case_id=?',[$caseId])->fetchAll(PDO::FETCH_COLUMN)
        == [32], 'runbook deletion removes only its own receipts');
}

/** Exercise the actual cron entry point on a read-only connection. Any model selection fails the child. */
function runbook_cron_preview(string $root): void
{
    $file = $root.'/preview.sqlite';
    $p = new S5Sqlite('sqlite:'.$file);
    lesson_fixture($p,true);
    runbook_seed_lesson($p,1,1,'svc_running:Spooler',2,['Check state.'],101);
    runbook_seed_lesson($p,1,3,'svc_running:Spooler',1,['Check state.'],201);
    tenant_scope(1,static function () use ($p): void {
        $case = s5_case($p,303);
        lesson_sql($p,"UPDATE alerts SET rule_key='script_signal' WHERE id=?",[$case['alert_id']]);
        lesson_sql($p,"UPDATE westy_alert_workflows SET remote_state='needs_human',log_sealed_at=CURRENT_TIMESTAMP WHERE id=?",[$case['id']]);
    });
    tenant_scope(1,static fn() => westy_runbooks_draft($p,1));
    $p = null;
    mkdir($root.'/cron',0700);
    $cron = $root.'/cron/westy_lessons.php';
    $lock = $root.'/lib/westy_diag_lock.php';
    try {
        copy(__DIR__.'/../cron/westy_lessons.php',$cron);
        copy(__DIR__.'/../lib/westy_diag_lock.php',$lock);
        $boot = $root.'/lib/bootstrap.php';
        $src = str_replace('function db(): PDO','function unused_fixture_db(): PDO',file_get_contents($boot),$count);
        if ($count!==1) throw new LogicException('Missing fixture database seam');
        $dsn = var_export('sqlite:file:'.str_replace('\\','/',$file).'?mode=ro',true);
        file_put_contents($boot,$src."\nfunction db(): PDO { return new PDO(".$dsn."); }\n");
        file_put_contents($root.'/lib/ai.php',"<?php throw new LogicException('A dry run reached model selection');");
        $child=proc_open([PHP_BINARY,$cron,'--dry-run'],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
        $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
        $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
        $exit=proc_close($child);
        $rows=array_map(static fn($line)=>json_decode($line,true,16,JSON_THROW_ON_ERROR),explode("\n",trim($out)));
        s5_check($exit===0 && $err==='' && array_column($rows,'tenant_id')===[1,2]
            && $rows[0]['dry_run']===true && $rows[0]['runbook_groups_to_check']===1 && $rows[0]['drafts_awaiting_review']===1
            && $rows[0]['recipe_request_groups']===0 && $rows[1]['runbook_groups_to_check']===0
            && $rows[0]['diagnose_only_closed_candidates']===1 && $rows[1]['diagnose_only_closed_candidates']===0,
            'actual cron dry run reports both tenants on a read-only database without reaching the model');
    } finally {
        unlink($cron); unlink($lock); rmdir($root.'/cron'); unlink($file);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $dsn = 'sqlite:file:runbooks-'.bin2hex(random_bytes(8)).'?mode=memory&cache=shared';
    $p = new S5Sqlite($dsn);
    lesson_fixture($p,true);
    runbook_checks($p,new S5Sqlite($dsn));
    runbook_cron_preview($s5Root);
    echo $s5Checks." runbook SQLite checks passed.\n";
}
