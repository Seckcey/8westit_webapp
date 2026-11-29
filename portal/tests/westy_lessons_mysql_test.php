<?php
/** Exercise the real S5 log writer, lesson builder and case marks in a disposable database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$sqlite = ($argv[1] ?? null) === '--sqlite';
$host = getenv('MILEPOST_TEST_DB_HOST');
$base = getenv('MILEPOST_TEST_DB_NAME');
if (!$sqlite && (getenv('CI') !== 'true' || !in_array($host, ['127.0.0.1','localhost'], true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/', (string)$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES')) {
    fwrite(STDERR, "Lesson tests require an explicitly enabled disposable loopback MySQL database.\n");
    exit(2);
}
require_once __DIR__.'/westy_lessons_fixture.php';

/** Create the immutable dispatch receipt and let S5 generate the paired action/outcome steps. */
function lesson_attempt(PDO $p, array $w, int $run, int $scriptId, string $outcome, string $rule, int $when): void
{
    $body = lesson_sql($p, 'SELECT * FROM scripts WHERE id=?', [$scriptId])->fetch(PDO::FETCH_ASSOC);
    $automation = lesson_sql($p, 'SELECT * FROM automations WHERE id=?', [$scriptId])->fetch(PDO::FETCH_ASSOC);
    $automation['v2_policy'] = lesson_sql($p, 'SELECT * FROM automation_v2_policies WHERE automation_id=?', [$scriptId])->fetch(PDO::FETCH_ASSOC);
    $fingerprint = automation_approval_automation_fingerprint($automation, automation_approval_script_fingerprint($body));
    $at = gmdate('Y-m-d H:i:s', $when);
    $end = gmdate('Y-m-d H:i:s', $when + 1);
    lesson_sql($p, 'INSERT INTO automation_runs(id,automation_id,agent_id,alert_id) VALUES (?,?,?,?)',
        [$run, $scriptId, $w['agent_id'], $w['alert_id']]);
    lesson_sql($p, 'INSERT INTO westy_repair_attempts(workflow_id,tenant_id,automation_run_id,script_sha256,created_at) VALUES (?,?,?,?,?)',
        [$w['id'], $w['tenant_id'], $run, hash('sha256', $body['body']), $at]);
    lesson_sql($p, 'INSERT INTO automation_run_outcomes
        (automation_run_id,outcome_state,reason_code,terminal_at,evidence_observed_at,trigger_rule_key,approval_fingerprint)
        VALUES (?,?,?,?,?,?,?)', [$run, $outcome, $outcome === 'healed' ? 'alert_resolved' : 'alert_still_open', $end, $end, $rule, $fingerprint]);
}

function lesson_case(PDO $p, int $id, int $tenant, int $agent, array $attempts, array $options = []): string
{
    $case = sprintf('22222222-2222-4222-8222-%012d', $id);
    $rule = $options['rule'] ?? 'svc_running:Spooler';
    $when = $options['when'] ?? (strtotime('today UTC') - 30 * 86400 + 100 * $id);
    $at = gmdate('Y-m-d H:i:s', $when);
    $client = lesson_sql($p, 'SELECT c.suite_customer_id FROM agents a JOIN clients c ON c.id=a.client_id WHERE a.id=?', [$agent])->fetchColumn();
    lesson_sql($p, "INSERT INTO alerts(id,agent_id,status,rule_key) VALUES (?,?,'resolved',?)", [$id, $agent, $rule]);
    lesson_sql($p, "INSERT INTO westy_diag_sessions(id,tenant_id,workflow_key,agent_id,status,created_at) VALUES (?,?,?,?,'done',?)",
        [$id, $tenant, $case, $agent, $at]);
    lesson_sql($p, "INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,customer_id,remote_state,created_at,updated_at)
        VALUES (?,?,?,?,?,?,'resolved',?,?)", [$case, $tenant, $id, $agent, $id, $client, $at, $at]);
    tenant_scope($tenant, static function () use ($p, $case, $rule, $id, $agent, $options, $at, $when, $attempts, $tenant): void {
        $w = westy_case_log_case($p, $case);
        $opts = ['system' => true, 'recipe_rule' => $rule, 'occurred_at' => $at];
        foreach ($options['summaries'] ?? ['Check the service state.'] as $i => $text) {
            if (!westy_case_log_step($p, $case, 'hypothesis:'.$i, 'hypothesis', $text, $opts)) throw new RuntimeException('fixture hypothesis');
        }
        if (!empty($options['probe'])) {
            $job = mp_job_insert($p, $agent, null, 'message', 'Synthetic diagnostic fixture.');
            lesson_sql($p, "UPDATE jobs SET status='done',output='PRIVATE DEVICE TEXT',finished_at=? WHERE id=?", [$at, $job]);
            lesson_sql($p, 'INSERT INTO westy_diag_probes(id,session_id,seq,hypothesis,job_id) VALUES (?,?,1,?,?)',
                [$id, $id, 'Check the queue.', $job]);
        }
        foreach ($attempts as $i => [$index, $outcome]) {
            lesson_attempt($p, $w, $id * 100 + $i, $tenant * 10 + $index, $outcome, $rule, $when + 2 + $i * 2);
        }
        if (westy_case_log_seal($p, $w) !== true) throw new RuntimeException('fixture seal');
    });
    lesson_sql($p, 'UPDATE westy_alert_workflows SET log_sealed_at=? WHERE id=?', [$at, $case]);
    if (($options['review'] ?? true) === true) {
        lesson_sql($p, 'INSERT INTO ai_supervisor_reviews VALUES (?,?,?,?)',
            [$tenant, $case, $options['verdict'] ?? 'passed', $options['state'] ?? 'delivered']);
    }
    if (isset($options['sample'])) lesson_sql($p, 'INSERT INTO ai_supervisor_samples VALUES (?,?,?)', [$tenant, $case, $options['sample']]);
    return $case;
}

function lesson_read(PDO $p, int $tenant, int $client, string $kind = 'recipe'): array
{
    return lesson_sql($p, 'SELECT * FROM westy_lessons WHERE tenant_id=? AND client_id=? AND fix_kind=?',
        [$tenant, $client, $kind])->fetch(PDO::FETCH_ASSOC) ?: [];
}

function lesson_mark(PDO $p, int $tenant, string $id): mixed
{
    return lesson_sql($p, 'SELECT result FROM westy_lesson_case_marks WHERE tenant_id=? AND case_id=?', [$tenant, $id])->fetchColumn();
}

function lesson_checks(PDO $p, bool $sqlite): void
{
    tenant_scope(1,static function()use($p):void{
        $w=s5_case($p,901);
        westy_case_log_step($p,$w['id'],'finding:901','finding','Synthetic service finding.',['system'=>true,'recipe_rule'=>'svc_running:Spooler']);
        mp_audit_write($p,1,null,(int)$w['agent_id'],'westy_session_closed','session='.$w['session_id'].' cause=escalation:stopped','',true);
        westy_case_log_event($p,$w,westy_workflow_payload($w,'escalate','Synthetic handoff.'));
        $rows=westy_case_log_rows($p,$w['id']);
        s5_check(end($rows)['cause_code']==='escalation:stopped'
            &&westy_lessons_log($p,1,['id'=>$w['id'],'log_sealed_seq'=>count($rows)])['cause']==='svc_running:Spooler',
            'an escalation never replaces the observed problem cause for learning');
    });
    $heal = [[1,'healed']];
    $mixed = [[2,'not_healed'],[1,'healed']];
    $a = lesson_case($p, 1, 1, 1, $mixed, ['probe' => true, 'summaries' => [
        'Check WS-SYNTHETIC-01 at Example North with Example Technician.', str_repeat('é', 149).'💻 end',
    ]]);
    $b = lesson_case($p, 2, 2, 2, $mixed);
    lesson_sql($p, "INSERT INTO ai_supervisor_samples VALUES (2,?,'needs_person')", [$a]);
    $p->beginTransaction();
    try {
        westy_lessons_build($p, 1);
        throw new RuntimeException('unexpected use of caller transaction');
    } catch (LogicException $e) {
        s5_check($p->inTransaction() && lesson_mark($p,1,$a) === false, 'case batches preserve caller-owned transactions');
    } finally {
        $p->rollBack();
    }
    $preview = westy_lessons_preview($p, 1);
    s5_check($preview['passed_candidates'] === 1 && (int)$p->query('SELECT COUNT(*) FROM westy_lesson_case_marks')->fetchColumn() === 0
        && (int)$p->query('SELECT COUNT(*) FROM westy_lessons')->fetchColumn() === 0, 'dry run counts only the tenant and writes nothing');
    s5_check(westy_lessons_build($p, 1)['lesson'] === 1 && lesson_mark($p, 1, $a) === 'lesson', 'passed case creates one marked lesson');
    $lesson = lesson_read($p, 1, 1);
    $rule = $lesson['cause_code'];
    s5_check(array_column(westy_lessons_for_recall($p, 1, 1, $rule), 'fix_key') === [$lesson['fix_key']]
        && westy_lessons_for_recall($p, 1, 1, strtolower($rule)) === []
        && westy_lessons_for_recall($p, 1, 1, $rule.' ') === [], 'recall matches the built cause exactly, including case and trailing spaces');
    $summaries = json_decode($lesson['summaries'], true, 16, JSON_THROW_ON_ERROR);
    s5_check($lesson['fix_key'] === 'svc_running:Spooler' && $lesson['catalog_key'] === 'fix_restart_spooler'
        && $lesson['verify_outcome'] === 'healed' && $lesson['script_sha256'] === hash('sha256', 'synthetic fixture body'), 'dispatch-bound recipe, SHA and outcome');
    s5_check($summaries[0] === 'Check [redacted name] at [redacted name] with [redacted name].'
        && $summaries[1] === str_repeat('é', 149) && in_array('Check the queue.', $summaries, true)
        && !str_contains($lesson['summaries'], 'PRIVATE DEVICE TEXT'), 'summaries are ordered, name-scrubbed and cut at a UTF-8 boundary, with no probe output');
    $failed = json_decode($lesson['failed_attempts'], true, 16, JSON_THROW_ON_ERROR);
    s5_check(count($failed) === 1 && $failed[0]['fix_kind'] === 'catalog' && $failed[0]['fix_key'] === 'alternate_reviewed_fix', 'only reviewed failed attempts are stored');
    s5_check(westy_lessons_build($p, 1)['lesson'] === 0 && westy_lessons_fail_notes($p, 1) === 0
        && (int)lesson_read($p,1,1)['successes'] === 1 && !lesson_read($p,2,2) && lesson_mark($p,2,$b) === false,
        'replay is idempotent and tenant B has no lessons or marks');
    s5_check(westy_lessons_build($p, 2)['lesson'] === 1 && lesson_mark($p,2,$b) === 'lesson'
        && (int)lesson_read($p,2,2)['successes'] === 1 && lesson_mark($p,1,$b) === false, 'identical repair at tenant B has its own lesson and mark');
    lesson_case($p, 3, 1, 1, [[1,'healed'],[2,'not_healed']], ['summaries' => ['Newest check.','Two.','Three.','Four.','Five.','Six.','Discard seven.']]);
    westy_lessons_build($p, 1);
    $lesson = lesson_read($p, 1, 1);
    s5_check((int)$lesson['successes'] === 2 && json_decode($lesson['summaries'],true) === ['Newest check.','Two.','Three.','Four.','Five.','Six.']
        && count(json_decode($lesson['failed_attempts'],true)) === 1, 'second case increments once, replaces six summaries and de-duplicates failures');
    $sample = lesson_case($p, 4, 1, 1, $heal, ['sample' => 'needs_person']);
    $free = lesson_case($p, 5, 1, 1, [], ['probe' => true]);
    $unknown = lesson_case($p, 6, 1, 1, $heal, ['rule' => 'not_a_known_rule']);
    $unkeyed = lesson_case($p, 7, 1, 1, [[3,'healed']]);
    $ownCatalog = lesson_case($p, 8, 1, 1, [[2,'healed']]);
    $counts = westy_lessons_build($p, 1);
    s5_check($counts === ['lesson'=>1,'no_fix'=>2,'needs_person'=>1,'failed_note'=>0,'not_eligible'=>1]
        && lesson_mark($p,1,$sample) === 'needs_person' && lesson_mark($p,1,$free) === 'no_fix'
        && lesson_mark($p,1,$unkeyed) === 'no_fix' && lesson_mark($p,1,$unknown) === 'not_eligible'
        && (int)lesson_read($p,1,1)['successes'] === 2, 'S15, free-form probes, unkeyed scripts and unknown causes are permanently marked');
    s5_check(lesson_mark($p,1,$ownCatalog) === 'lesson' && lesson_read($p,1,1,'catalog')['fix_key'] === 'alternate_reviewed_fix', 'reviewed catalog fix is distinct from the alert recipe');
    $void = lesson_case($p, 9, 1, 1, $heal, ['verdict' => 'void']);
    s5_check(westy_lessons_fail_notes($p,1) === 1 && lesson_mark($p,1,$void) === 'failed_note' && westy_lesson_recallable(lesson_read($p,1,1)), 'first later void keeps a twice-successful fix recallable');
    $fault = lesson_case($p, 10, 1, 1, $heal, ['verdict' => 'fault_zero']);
    s5_check(westy_lessons_fail_notes($p,1) === 1 && lesson_mark($p,1,$fault) === 'failed_note'
        && lesson_read($p,1,1)['last_failed_at'] === lesson_sql($p,'SELECT log_sealed_at FROM westy_alert_workflows WHERE id=?',[$fault])->fetchColumn()
        && (int)lesson_read($p,1,1)['didnt_work_count'] === 2 && !westy_lesson_recallable(lesson_read($p,1,1))
        && westy_lessons_fail_notes($p,1) === 0, 'fault_zero reaches the recall cutoff exactly once');
    $defer = lesson_case($p, 11, 1, 3, [[2,'not_healed']], ['verdict' => 'void','state' => 'enqueued']);
    $noReview = lesson_case($p, 12, 1, 3, [[2,'not_healed']], ['review' => false]);
    $negative = lesson_case($p, 13, 1, 1, [[2,'not_healed']]);
    s5_check(westy_lessons_build($p,1)['no_fix'] === 0 && westy_lessons_fail_notes($p,1,1) === 1
        && lesson_mark($p,1,$negative) === 'failed_note' && lesson_mark($p,1,$defer) === false && lesson_mark($p,1,$noReview) === false,
        'terminal finding reaches the matching lesson past a whole page of deferred cases');
    lesson_sql($p, "UPDATE ai_supervisor_reviews SET state='delivered' WHERE tenant_id=1 AND case_id=?", [$defer]);
    westy_lessons_fail_notes($p,1);
    s5_check(lesson_mark($p,1,$defer) === 'not_eligible' && lesson_mark($p,1,$noReview) === false, 'unmatched failure is finalized only after its review finishes');
    $rebound = lesson_case($p, 14, 1, 1, $heal);
    $p->exec('UPDATE automations SET script_id=12 WHERE id=11');
    s5_check(westy_lessons_build($p,1)['no_fix'] === 1 && lesson_mark($p,1,$rebound) === 'no_fix', 'same-bytes script replacement cannot inherit a dispatch approval');
    $p->exec('UPDATE automations SET script_id=11 WHERE id=11');
    $otherClient = lesson_case($p, 15, 1, 3, $heal);
    $before = lesson_read($p,1,1);
    $oldSeal = strtotime($before['first_success_at'].' UTC') - 86400;
    lesson_case($p, 16, 1, 1, $heal, ['when' => $oldSeal, 'summaries' => ['Older case.']]);
    westy_lessons_build($p,1);
    $current = lesson_read($p,1,1);
    s5_check($before['summaries'] === $current['summaries'] && $current['last_success_at'] === $before['last_success_at']
        && $current['first_success_at'] === gmdate('Y-m-d H:i:s',$oldSeal) && (int)$current['successes'] === 3, 'out-of-order review cannot replace the newest evidence');
    tenant_scope(1,static fn() => westy_runbooks_draft($p,1));
    $book = lesson_sql($p,'SELECT * FROM westy_runbooks WHERE tenant_id=1 AND cause_code=?',[$rule])->fetch(PDO::FETCH_ASSOC);
    s5_check($book && $book['status']==='draft' && (int)$book['successes']===4 && (int)$book['client_count']===2
        && (int)lesson_sql($p,'SELECT COUNT(*) FROM westy_runbook_sources WHERE tenant_id=1 AND runbook_id=?',[$book['id']])->fetchColumn()===2
        && (int)$p->query('SELECT COUNT(*) FROM westy_runbooks WHERE tenant_id=2')->fetchColumn()===0,
        'sealed S5 cases flow through the lesson builder into a single two-client runbook for their own MSP');
    $moved = lesson_case($p, 17, 1, 3, $heal);
    $p->exec('UPDATE agents SET client_id=1 WHERE id=3');
    westy_lessons_build($p,1);
    s5_check(lesson_mark($p,1,$moved) === 'not_eligible' && (int)lesson_read($p,1,1)['successes'] === 3, 'moving a device cannot teach its former customer case to its new client');
    $p->exec('DELETE FROM clients WHERE tenant_id=1 AND id=3');
    s5_check(!lesson_read($p,1,3) && lesson_mark($p,1,$otherClient) === 'lesson' && lesson_read($p,1,1) && lesson_read($p,2,2), 'client deletion cascades only its lessons and retains the idempotency mark');
    $retry = lesson_case($p, 18, 1, 1, $heal);
    tenant_scope(1, static function () use ($p, $retry): void {
        if (!westy_case_log_step($p,$retry,'hypothesis:post_seal','hypothesis','Unsealed evidence.', ['system'=>true])) {
            throw new RuntimeException('fixture post-seal entry');
        }
    });
    $p->exec($sqlite ? "CREATE TRIGGER reject_mark BEFORE INSERT ON westy_lesson_case_marks BEGIN SELECT RAISE(ABORT,'fixture mark failure'); END"
        : "CREATE TRIGGER reject_mark BEFORE INSERT ON westy_lesson_case_marks FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture mark failure'");
    try {
        westy_lessons_build($p,1);
        throw new RuntimeException('fixture mark failure did not fire');
    } catch (PDOException $e) {
        s5_check(str_contains($e->getMessage(), 'fixture mark failure') && lesson_mark($p,1,$retry) === false
            && (int)lesson_read($p,1,1)['successes'] === 3, 'a mark failure rolls back the success increment');
    }
    $p->exec('DROP TRIGGER reject_mark');
    s5_check(westy_lessons_build($p,1)['lesson'] === 1 && (int)lesson_read($p,1,1)['successes'] === 4
        && !str_contains(lesson_read($p,1,1)['summaries'],'Unsealed evidence'), 'retry commits once and excludes post-seal evidence');
    $expired = gmdate('Y-m-d H:i:s', time() - 366 * 86400);
    lesson_sql($p, "UPDATE westy_lessons SET last_success_at=? WHERE fix_kind='recipe'", [$expired]);
    s5_check(westy_lessons_preview($p,1)['expired_lessons'] === 1 && westy_lessons_retention($p,1) === 1 && westy_lessons_retention($p,1) === 0
        && !lesson_read($p,1,1) && lesson_read($p,1,1,'catalog') && lesson_read($p,2,2)
        && lesson_sql($p, 'SELECT lesson_id FROM westy_lesson_case_marks WHERE tenant_id=1 AND case_id=?', [$a])->fetchColumn() === null
        && westy_lessons_build($p,1)['lesson'] === 0, 'retention removes only expired lessons in the requested tenant and marks prevent rebuilding them');
    if (!$sqlite) {
        try {
            $p->exec('CREATE TABLE composite_mark_probe(tenant_id INT UNSIGNED NOT NULL, lesson_id BIGINT UNSIGNED NULL,
                FOREIGN KEY(tenant_id,lesson_id) REFERENCES westy_lessons(tenant_id,id) ON DELETE SET NULL) ENGINE=InnoDB');
            throw new RuntimeException('MySQL accepted SET NULL on a mandatory tenant id');
        } catch (PDOException $e) {
            s5_check((int)$e->errorInfo[1]===1830, 'MySQL rejects a composite SET NULL foreign key with the required tenant ID');
        }
        $p->exec("INSERT INTO westy_runbooks(tenant_id,cause_code,fix_kind,fix_key,catalog_key,script_sha256,title,body,drafted_by)
            SELECT tenant_id,cause_code,fix_kind,fix_key,catalog_key,script_sha256,'Synthetic','Synthetic','fixture' FROM westy_lessons WHERE tenant_id=1");
        $runbook = $p->lastInsertId();
        $foreign = lesson_read($p,2,2)['id'];
        try {
            lesson_sql($p, 'INSERT INTO westy_runbook_sources VALUES (1,?,?)', [$runbook, $foreign]);
            throw new RuntimeException('mixed tenant source accepted');
        } catch (PDOException $e) {
            s5_check((int)($e->errorInfo[1] ?? 0) === 1452, 'composite source FK rejects another tenant lesson');
        }
    }
    $add = $p->prepare("INSERT INTO westy_lessons(tenant_id,client_id,cause_code,fix_kind,fix_key,catalog_key,script_sha256,
        verify_outcome,summaries,failed_attempts,successes,first_success_at,last_success_at)
        VALUES (1,1,'synthetic','catalog',?,'synthetic',?,'healed','[]','[]',1,?,?)");
    for ($i = 0; $i < 501; $i++) $add->execute(['synthetic_'.$i, str_repeat('a',64), $expired, $expired]);
    s5_check(westy_lessons_retention($p,1) === 500 && westy_lessons_retention($p,1) === 1 && lesson_read($p,2,2), 'each retention transaction deletes at most 500 eligible rows');
}

$admin = null;
$createdSchema = null;
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
try {
    if ($sqlite) {
        $p = new S5Sqlite('sqlite::memory:', null, null, $options);
    } else {
        $dsn = 'mysql:host='.$host.';port='.(getenv('MILEPOST_TEST_DB_PORT') ?: 3306).';charset=utf8mb4';
        $user = getenv('MILEPOST_TEST_DB_USER');
        $pass = getenv('MILEPOST_TEST_DB_PASS') ?: '';
        $admin = new PDO($dsn, $user, $pass, $options);
        $schema = $base.'_lessons_'.bin2hex(random_bytes(4));
        $admin->exec('CREATE DATABASE '.$schema.' CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
        $createdSchema = $schema;
        $p = new PDO($dsn.';dbname='.$schema, $user, $pass, $options);
        $p->exec("SET time_zone='+00:00'");
    }
    lesson_fixture($p, $sqlite);
    lesson_checks($p, $sqlite);
    if (!$sqlite) {
        require_once __DIR__.'/westy_runbooks_test.php';
        runbook_checks($p, new PDO($dsn.';dbname='.$schema, $user, $pass, $options));
    }
    printf("%d lesson checks passed (%s).\n", $s5Checks, $sqlite ? 'SQLite' : 'MySQL');
} finally {
    if ($createdSchema !== null) $admin->exec('DROP DATABASE '.$createdSchema);
}
