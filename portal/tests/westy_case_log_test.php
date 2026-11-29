<?php
declare(strict_types=1);
require __DIR__.'/westy_case_log_fixture.php';
require __DIR__.'/westy_case_log_vectors.php';
require __DIR__.'/westy_case_log_cases.php';
$vectors=s5_vectors();$fixture=file_get_contents(__DIR__.'/fixtures/westy_case_log_v4.json');
s5_check(westy_case_log_json($vectors)===$fixture,'M4/M13 independent shared vectors and signing byte for byte');
$q=json_decode($vectors['log_body'],true,32,JSON_THROW_ON_ERROR);
s5_check(westy_case_log_ref(['outcome'=>9,'job'=>345,'alert'=>4242,'probe'=>null])==='alert:4242;job:345;outcome:9','M4 fixed reference order');
s5_check(westy_case_log_ref([])===null,'M4 absent references are null');
$max=PHP_INT_MAX;$service='a'.str_repeat('9_',31).'z';
$longest=westy_case_log_ref(['service'=>$service,'outcome'=>$max,'ai_action'=>$max,'repair_execution'=>$max,'job'=>$max,'probe'=>$max,'alert'=>$max]);
s5_check($longest==="alert:$max;probe:$max;job:$max;repair_execution:$max;ai_action:$max;outcome:$max;service:$service"
    && preg_match('/\A[a-z_0-9:;]{1,255}\z/D',$longest)===1,'S9 largest reference fits the Safeharbor v4 alphabet and byte limit');
foreach (['','Upper','2fix','_fix','fix;job:1','fix-me',"fix\n",'réparer',str_repeat('a',65),12,false,[],null] as $bad) {
    $refused=false;
    try { westy_case_log_ref(['alert'=>1,'service'=>$bad]); }
    catch (InvalidArgumentException $e) { $refused=$e->getMessage()==='case_log_reference'; }
    s5_check($refused,'S9 malformed service code refused');
}
foreach (['seq'=>2,'occurred_at'=>'2026-11-17T11:50:01Z','actor_key'=>'milepost-user:7','kind'=>'finding','summary'=>'Changed.',
    'cause_code'=>'other','evidence_sha256'=>str_repeat('c',64),'milepost_ref'=>'alert:1','customer_visible'=>false] as $key=>$value) {
    s5_check(westy_case_log_hash($vectors['genesis'],array_replace($q['entries'][0],[$key=>$value]))!==$vectors['entry_sha256'][0],'M4 tampered '.$key.' changes hash');
}
$actors = ['system:milepost','milepost-user:1','milepost-user:4294967295','ai-staff:8west:l1_tech:1','ai-staff:'.str_repeat('a',240)];
$case = ['id'=>$q['workflow_key'],'tenant_slug'=>$q['tenant_slug'],'customer_id'=>$q['customer_id'],'alert_id'=>4242];
$build = static function (mixed $actor) use ($case,$q): array {
    $rows = $q['entries'];
    $rows[1]['actor_key'] = $actor;
    return westy_case_log_request($case,$rows,null,null,$q['event_key'],$q['occurred_at']);
};
foreach ($actors as $actor) {
    s5_check($build($actor)['entries'][1]['actor_key'] === $actor,'M6 valid wire actor preserved');
}
foreach (['system:other','system:milepost ','safeharbor-user:1','milepost-user:0','milepost-user:01','milepost-user:-1',
    'milepost-user:1.5','milepost-user:+1',"milepost-user:1\n",'ai-staff:','ai-staff:Upper','ai-staff:a.b',
    'ai-staff:é','ai-staff:'.str_repeat('a',241),42,null] as $actor) {
    $refused = false;
    try { $build($actor); } catch (InvalidArgumentException $e) { $refused = $e->getMessage() === 'case_log_actor_key'; }
    s5_check($refused,'M6 payload builder refuses invalid actor on a later row');
}

// Independent receiver predicates from the v4 contract. Each has a positive control.
$patterns = [
    'credential'=>'/\b(?:password|passwd|secret|token|(?:access|refresh)[_ -]?token|api[_ -]?key|authorization|client[_ -]?secret)["\x27]?\s*[:=]\s*[^\r\n]+/i',
    'bearer or long run'=>'/\bBearer\s+\S+|\b[A-Za-z0-9+_\/-]{40,}={0,2}/i',
    'url'=>'~https?://[^\s<>"\x27]+~i',
    'email'=>'/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i',
    'ip'=>'/\b(?:\d{1,3}\.){3}\d{1,3}\b/',
];
$emergent = ['credential'=>"to\x01ken: sample",'bearer or long run'=>"Bea\x01rer sample",'url'=>"https:\x01//example.invalid/private",
    'email'=>"person@\x01example.invalid",'ip'=>"192.0.\x012.1"];
foreach ($emergent as $name=>$input) {
    s5_check(preg_match($patterns[$name],$input) === 0 && preg_match($patterns[$name],westy_case_text($input)) === 1,
        'M5 positive control for '.$name.' exposed after control removal');
}
$hash = hash('sha256','synthetic evidence');
$inputs = ['password=synthetic-value','Bearer sample','https://example.invalid/private','person@example.invalid','192.0.2.1',
    'C:\\private\\name.txt','/private/name.txt',"```\nsynthetic code\n```","a\x00\x01\tb\nc",
    "Reference $hash recorded.",str_repeat('a',22)."\x01".str_repeat('b',22),str_repeat('✓',990).' 192.0.2.1z',...array_values($emergent)];
foreach ($inputs as $input) {
    $clean = westy_case_log_material('finding',$input,[])['summary'];
    s5_check($clean !== $input && $clean !== '' && $clean === trim($clean) && mb_strlen($clean,'UTF-8') <= 1000
        && preg_match('/[\p{Cc}\p{Cf}]/u',$clean) === 0,'M5 scrubbed, trimmed, bounded summary');
    foreach ($patterns as $name=>$pattern) s5_check(preg_match($pattern,$clean) === 0,'M5 receiver accepts '.$name.' check');
}
s5_check(westy_case_log_summary('  Safe café.  ') === 'Safe café.','M5 preserves ordinary text after trim');
s5_check(westy_case_log_summary(" \t\x00\n\u{00a0}") === '[details removed]','M5 exact fallback for empty scrubbed text');
s5_check(westy_case_log_summary(str_repeat('✓',999).' word') === str_repeat('✓',999),'M5 trims whitespace exposed by bounding');
s5_check(mb_strlen(westy_case_log_summary(str_repeat('é',1200)))===1000,'M5 Unicode character bound');
$model=['kind'=>'action','cause_code'=>'invented','customer_visible'=>true,'actor_key'=>'ai-staff:other:supervisor:1','actor_type'=>'user'];
// The caller may not request visibility for a disallowed kind, even accidentally.
$refused=false;try{westy_case_log_material('finding','Untrusted model text.',$model);}catch(InvalidArgumentException $e){$refused=$e->getMessage()==='case_log_visibility';}
s5_check($refused,'M6 disallowed customer visibility is refused');
$m=westy_case_log_material('action','Untrusted model text.',array_replace($model,['customer_visible'=>false]));
s5_check($m['kind']==='action' && $m['cause_code']==='unknown' && $m['customer_visible']===false && !isset($m['actor_key']),'M6 model-shaped options cannot assign authority or visibility');
$r=s5_receipt($vectors['log_body']);s5_check(westy_case_log_receipt_valid($q,$r,30),'M10 positive receipt control');
foreach ($r as $key=>$value) {
    $bad=array_replace($r,[$key=>match(true){is_int($value)=>$value+1,is_bool($value)=>'true',$value===null=>str_repeat('c',64),default=>'wrong'}]);
    s5_check(!westy_case_log_receipt_valid($q,$bad,30),'M10 wrong receipt field '.$key.' refused');
}
$p=new S5Sqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
s5_fixture($p);s5_cases($p);
$memoryDb=new S5Sqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
s5_fixture($memoryDb);
$memoryDb->exec('ALTER TABLE westy_repair_attempts ADD state TEXT; ALTER TABLE westy_repair_attempts ADD verified_at DATETIME');
tenant_scope(1,static function()use($memoryDb):void {
    foreach ([1=>'verified',2=>'failed'] as $id=>$final) {
        $w=s5_case($memoryDb,$id);
        $memoryDb->prepare("UPDATE alerts SET rule_key='mem' WHERE id=?")->execute([$id]);
        $memoryDb->prepare('INSERT INTO automation_runs VALUES(?,NULL,1,?)')->execute([$id,$id]);
        $memoryDb->prepare("INSERT INTO westy_repair_attempts VALUES(?,1,?,?,'2026-11-17 11:02:00',NULL,'observing',NULL)")
            ->execute([$w['id'],$id,str_repeat('a',64)]);
        $memoryDb->prepare("INSERT INTO automation_run_outcomes VALUES(?,'healed','alert_resolved','2026-11-17 11:05:00','2026-11-17 11:05:00')")
            ->execute([$id]);
        $rows=static fn()=>westy_case_log_rows($memoryDb,$w['id']);
        s5_check(westy_case_log_sync($memoryDb,$w) && array_column($rows(),'step_key')===['repair_attempt:'.$id],
            'first clear memory reading cannot issue a service code');
        $memoryDb->prepare('UPDATE westy_repair_attempts SET state=?,verified_at=? WHERE automation_run_id=?')
            ->execute([$final,$final==='verified'?'2026-11-17 11:20:00':null,$id]);
        s5_check(westy_case_log_sync($memoryDb,$w) && westy_case_log_sync($memoryDb,$w),'memory billing producer replays');
        $history=$rows();
        $expected="alert:$id;outcome:$id".($final==='verified'?';service:memory_helper_restart':'');
        s5_check(count($history)===2 && $history[1]['milepost_ref']===$expected && $history[1]['kind']===($final==='verified'?'verify':'finding')
            && westy_case_log_verify($w['id'],$history),'only sustained memory recovery receives one hash-bound billing reference');
    }
});
tenant_scope(1,static function()use($memoryDb):void {
    foreach ([3=>'verified',4=>'failed'] as $id=>$final) {
        $w=s5_case($memoryDb,$id);
        $memoryDb->prepare("UPDATE alerts SET rule_key='cpu',status='resolved' WHERE id=?")->execute([$id]);
        $memoryDb->prepare('INSERT INTO automation_runs VALUES(?,NULL,1,?)')->execute([$id,$id]);
        $memoryDb->prepare("INSERT INTO westy_repair_attempts VALUES(?,1,?,?,'2026-11-17 11:02:00',NULL,'observing',NULL)")
            ->execute([$w['id'],$id,str_repeat('b',64)]);
        $memoryDb->prepare("INSERT INTO automation_run_outcomes VALUES(?,'healed','alert_resolved','2026-11-17 11:05:00','2026-11-17 11:05:00')")->execute([$id]);
        $rows=static fn()=>westy_case_log_rows($memoryDb,$w['id']);
        s5_check(westy_case_log_sync($memoryDb,$w) && array_column($rows(),'step_key')===['repair_attempt:'.$id],
            'a resolved CPU alert alone cannot bill');
        $memoryDb->prepare('UPDATE westy_repair_attempts SET state=?,verified_at=? WHERE automation_run_id=?')
            ->execute([$final,$final==='verified'?'2026-11-17 11:20:00':null,$id]);
        s5_check(westy_case_log_sync($memoryDb,$w) && westy_case_log_sync($memoryDb,$w),'CPU billing producer replays');
        $history=$rows();
        $expected="alert:$id;outcome:$id".($final==='verified'?';service:cpu_helper_restart':'');
        s5_check(count($history)===2 && $history[1]['milepost_ref']===$expected && $history[1]['kind']===($final==='verified'?'verify':'finding')
            && westy_case_log_verify($w['id'],$history),'only sustained CPU recovery bills the locked service code once');
    }
});
$memoryDb->exec('ALTER TABLE westy_repair_attempts ADD prestate_state TEXT; ALTER TABLE westy_repair_attempts ADD prestate_json TEXT;
    ALTER TABLE westy_repair_attempts ADD prestate_sha256 TEXT');
tenant_scope(1,static function()use($memoryDb):void {
    $json='{"logical_processors":4,"total_cpu_pct":74,"top_category":"listed_helper","helper":"WmiPrvSE","helper_cpu_pct":30,"action":"none","reason":"not_main_cause"}';
    $digest=hash('sha256',$json);
    $memoryDb->prepare("UPDATE westy_repair_attempts SET prestate_state='captured',prestate_json=?,prestate_sha256=? WHERE automation_run_id IN (2,4)")
        ->execute([$json,str_repeat('0',64)]);
    $workflow=$memoryDb->prepare('SELECT * FROM westy_alert_workflows WHERE tenant_id=1 AND alert_id=?');
    foreach ([2=>'mem',4=>'cpu'] as $id=>$rule) {
        $workflow->execute([$id]); $w=$workflow->fetch(PDO::FETCH_ASSOC);
        $rows=static fn()=>westy_case_log_rows($memoryDb,$w['id']);
        s5_check(westy_case_log_sync($memoryDb,$w) && count($rows())===2,'a mismatched prestate hash cannot add a refusal');
        $memoryDb->prepare('UPDATE westy_repair_attempts SET prestate_sha256=? WHERE tenant_id=1 AND automation_run_id=?')->execute([$digest,$id]);
        s5_check(westy_case_log_sync($memoryDb,$w) && westy_case_log_sync($memoryDb,$w),'refusal sync replays after the monitoring finding');
        $history=$rows();
        if ($rule==='mem') {
            s5_check(count($history)===2,'CPU refusal facts cannot describe a memory case');
        } else {
            s5_check(count($history)===3 && $history[2]['kind']==='finding' && $history[2]['summary']==='No CPU helper was changed.'
                && $history[2]['evidence_sha256']===$digest && !(int)$history[2]['customer_visible']
                && !str_contains($history[2]['milepost_ref'],';service:') && westy_case_log_verify($w['id'],$history),
                'one private, unbilled case finding carries only the fixed CPU refusal sentence');
        }
    }
});
$partial=new S5Sqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
s5_fixture($partial);
$partial->exec('ALTER TABLE westy_alert_workflows RENAME COLUMN log_sealed_seq TO unavailable_seal');
s5_check(tenant_scope(1,static fn()=>westy_case_log_available($partial))===false,'M7 both tables exist but a required column is absent');
$absent=new S5Sqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
s5_fixture($absent,false);
tenant_scope(1,static function()use($absent):void {
    $w=s5_case($absent);
    s5_check(!westy_case_log_available($absent),'M7 absent schema');
    westy_workflow_enqueue($absent,$w,'claim','Pre-migration workflow still queues.');
    s5_check(westy_case_log_case($absent,$w['id'])['pending_payload']!==null,'M7 pre-migration workflow preserved');
    s5_check(westy_case_log_step($absent,$w['id'],'no:table','note','No-op.')===null && westy_case_log_sync($absent,$w)===null
        && westy_case_log_seal($absent,$w)===null && westy_case_log_deliver($absent)===null && westy_case_log_tick($absent)===0
        && westy_case_qa_enqueue($absent,$w,'passed','test')===null && westy_case_log_timeline($absent,1)===null,'M7 all writers delivery QA and timeline no-op');
});

tenant_scope(1, static function () use ($p): void {
    $p->exec('CREATE TABLE caller_writes (marker TEXT)');
    $markers = static fn() => $p->query('SELECT marker FROM caller_writes ORDER BY rowid')->fetchAll(PDO::FETCH_COLUMN);
    $original = new RuntimeException('synthetic hook failure');
    $fail = static function () use ($p, $original): void {
        $p->exec("INSERT INTO caller_writes VALUES ('hook')");
        throw $original;
    };
    $p->beginTransaction();
    $p->exec("INSERT INTO caller_writes VALUES ('before')");
    s5_check(westy_case_log_atomic($p, 'step', $fail) === null && $p->inTransaction() && $markers() === ['before'],
        'M11 a failed hook rolls back only its own write and leaves the caller open');
    $p->rollBack();

    $endAndFail = static function () use ($p, $original): void {
        $p->rollBack();
        throw $original;
    };
    foreach (['flat', 'nested'] as $path) {
        $p->beginTransaction();
        $p->exec("INSERT INTO caller_writes VALUES ('before')");
        $inner = null;
        $caught = null;
        try {
            westy_case_log_atomic($p, 'seal', static function () use ($p, $path, $endAndFail, &$inner): void {
                if ($path === 'flat') $endAndFail();
                try {
                    westy_case_log_atomic($p, 'step', $endAndFail);
                } catch (WestyCaseLogTransactionLost $lost) {
                    $inner = $lost;
                    throw $lost;
                }
            });
            $p->exec("INSERT INTO caller_writes VALUES ('after')");
        } catch (WestyCaseLogTransactionLost $lost) {
            $caught = $lost;
        }
        s5_check($caught?->getPrevious() === $original && westy_stop_retryable_database_error($caught) && ($path === 'flat' || $inner === $caught)
            && !$p->inTransaction() && $markers() === [], 'M11 '.$path.' loss reaches the caller with its original cause');
    }
    s5_check(westy_case_log_atomic($p, 'seal', static fn() => westy_case_log_atomic($p, 'step', $endAndFail)) === null
        && !$p->inTransaction() && $markers() === [], 'M11 the outermost log-owned transaction absorbs its nested loss');

    foreach ([[1205,false], [1205,true], [1213,false]] as [$errno,$rolledBack]) {
        $error = new PDOException('synthetic driver error');
        $error->errorInfo = ['HY000', $errno, 'synthetic'];
        $p->beginTransaction();
        $p->exec("INSERT INTO caller_writes VALUES ('before')");
        $caught = null;
        try {
            $result = westy_case_log_atomic($p, 'step', static function () use ($p, $rolledBack, $error): void {
                if ($rolledBack) $p->rollBack();
                throw $error;
            });
        } catch (WestyCaseLogTransactionLost $lost) {
            $caught = $lost;
        }
        s5_check(($rolledBack || $errno === 1213 ? $caught?->getPrevious() === $error : $caught === null && $result === null)
            && $p->inTransaction() === !$rolledBack && $markers() === ($rolledBack ? [] : ['before']),
            'M11 driver '.$errno.($rolledBack ? ' ended the transaction' : ' with a still-open transaction'));
        if ($p->inTransaction()) $p->rollBack();
    }
});

// Recovery must also fail closed when the transaction survives but one savepoint command does not.
$damaged = new class('sqlite::memory:') extends PDO {
    public string $failCommand = '';
    public function exec(string $statement): int|false
    {
        if ($this->failCommand !== '' && str_starts_with($statement, $this->failCommand)) {
            throw new PDOException('synthetic savepoint failure');
        }
        return parent::exec($statement);
    }
};
s5_fixture($damaged);
tenant_scope(1, static function () use ($damaged): void {
    foreach (['ROLLBACK TO SAVEPOINT', 'RELEASE SAVEPOINT'] as $command) {
        $cause = new RuntimeException('synthetic hook failure');
        $caught = null;
        $damaged->beginTransaction();
        try {
            $damaged->failCommand = $command;
            westy_case_log_atomic($damaged, 'step', static fn() => throw $cause);
        } catch (WestyCaseLogTransactionLost $lost) {
            $caught = $lost;
        } finally {
            $damaged->failCommand = '';
        }
        s5_check($caught?->getPrevious() === $cause && $damaged->inTransaction(), 'M11 failed '.$command.' reaches the owner');
        $damaged->rollBack();
    }
});

// Exercise the public hook and its nested writers with real statement-only and whole-transaction rollbacks.
foreach (['event', 'sync', 'received', 'tick'] as $operation) {
    foreach (['ABORT', 'ROLLBACK'] as $failure) {
        $db = new S5Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        s5_fixture($db);
        tenant_scope(1, static function () use ($db, $operation, $failure): void {
            $w = s5_case($db, 1, gmdate('Y-m-d H:i:s'));
            $request = westy_workflow_payload($w, 'progress', 'Synthetic update.');
            $db->prepare("UPDATE westy_alert_workflows SET remote_state='resolved', pending_payload=? WHERE id=?")
                ->execute([westy_case_log_json($request), $w['id']]);
            $db->exec("CREATE TRIGGER break_step BEFORE INSERT ON westy_case_log_entries BEGIN SELECT RAISE($failure,'synthetic log failure'); END");
            $db->beginTransaction();
            $db->exec("UPDATE alerts SET status='acked' WHERE id=1");
            $args = match ($operation) { 'event' => [$w, $request], 'tick' => [0], default => [$w] };
            $caught = null;
            try {
                westy_workflow_log($db, $operation, ...$args);
                s5_check($db->inTransaction(), 'M11 ordinary '.$operation.' failure keeps the caller open');
                $db->exec("UPDATE alerts SET rule_key='after' WHERE id=1");
                $db->commit();
            } catch (WestyCaseLogTransactionLost $lost) {
                $caught = $lost;
            }
            $state = $db->query('SELECT status,rule_key FROM alerts WHERE id=1')->fetch(PDO::FETCH_NUM);
            $expected = $failure === 'ROLLBACK' ? ['open','svc_running:Spooler'] : ['acked','after'];
            s5_check(($failure === 'ROLLBACK' ? $caught?->getPrevious() instanceof PDOException : $caught === null)
                && $state === $expected && westy_case_log_rows($db, $w['id']) === [],
                'M11 workflow '.$operation.' delivers the correct caller outcome for '.$failure);
        });
    }
}

// Lose the v1 receipt-cache transaction while sealing, after the synthetic receiver has accepted delivery.
$db = new S5Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
s5_fixture($db);
tenant_scope(1, static function () use ($db): void {
    $w = s5_case($db);
    westy_workflow_enqueue($db, $w, 'escalate', 'Synthetic escalation.');
    $frozen = westy_case_log_case($db, $w['id'])['pending_payload'];
    $requests = [];
    $sender = static function (string $body) use (&$requests): array {
        $requests[] = $body;
        return s5_v1_receipt($body);
    };
    $db->sqliteCreateFunction('s5_end_transaction', static fn() => (int)$db->rollBack());
    $db->exec("CREATE TRIGGER lose_seal BEFORE INSERT ON westy_case_log_entries WHEN NEW.step_key LIKE 'seal:%'
        BEGIN SELECT s5_end_transaction(); SELECT RAISE(ABORT,'synthetic seal failure'); END");
    $caught = null;
    try {
        westy_workflow_deliver($db, 1, $sender);
    } catch (WestyCaseLogTransactionLost $lost) {
        $caught = $lost;
    }
    $saved = westy_case_log_case($db, $w['id']);
    s5_check($caught?->getPrevious() instanceof PDOException && !$db->inTransaction() && $requests === [$frozen]
        && $saved['pending_payload'] === $frozen && (int)$saved['remote_version'] === 0 && $saved['log_sealed_seq'] === null,
        'M11 v1 delivery rolls back its receipt update and retains the exact frozen request');
    $db->exec('DROP TRIGGER lose_seal');
    $saved = westy_workflow_deliver($db, 1, $sender);
    s5_check($requests === [$frozen,$frozen] && $saved['pending_payload'] === null && (int)$saved['remote_version'] === 1
        && westy_case_log_verify($w['id'], westy_case_log_rows($db, $w['id']), 2, $saved['log_sha256']),
        'M11 retry of the frozen v1 event advances once and seals the recovered log');
});
// An expired delivery releases the device only on conclusive, bound native evidence.
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE jobs AS SELECT 41 AS id,7 AS agent_id,'expired' AS status,CAST(NULL AS INTEGER) AS exit_code;
    CREATE TABLE repair_executions(tenant_id INTEGER,agent_id INTEGER,job_id INTEGER,session_id INTEGER,generation INTEGER,
        script_sha256 TEXT,owner_kind TEXT,owner_token TEXT,ai_staff_id INTEGER);
    CREATE TABLE westy_diag_sessions(id INTEGER,tenant_id INTEGER,agent_id INTEGER);
    CREATE TABLE westy_diag_probes(id INTEGER,session_id INTEGER,job_id INTEGER,decision TEXT);
    CREATE TABLE endpoint_shell_actions(tenant_id INTEGER,agent_id INTEGER,job_id INTEGER,execution_generation INTEGER,staff_session_id INTEGER,
        state TEXT,origin_channel TEXT,script_sha256 TEXT,action_id TEXT);
    CREATE TABLE desktop_interactive_events(tenant_id INTEGER,agent_id INTEGER,action_id TEXT,event TEXT,details_json TEXT);
    CREATE TABLE ai_actions(id INTEGER,tenant_id INTEGER,agent_id INTEGER,session_id INTEGER,job_id INTEGER,execution_generation INTEGER,
        script_sha256 TEXT,action TEXT,phase TEXT,outcome TEXT);
    INSERT INTO repair_executions VALUES(1,7,41,3,11,'sha','westy','native:fixture',1);
    INSERT INTO westy_diag_sessions VALUES(3,1,7);
    INSERT INTO westy_diag_probes VALUES(9,3,41,'auto');
    INSERT INTO endpoint_shell_actions VALUES(1,7,41,11,3,'cancelled','alert','sha','action');
    INSERT INTO ai_actions VALUES(1,1,7,3,41,11,'sha','execution','delivered','delivered')");
tenant_scope(1,static function()use($db):void{
    s5_check(!repair_execution_not_started($db,7,41),'delivery alone never releases an uncertain execution');
    $event=$db->prepare("INSERT INTO desktop_interactive_events VALUES(1,7,'action','terminal_start_unacknowledged',?)");
    $event->execute([json_encode(['outcome'=>'not started','state'=>'cancelled','job_id'=>41,'generation'=>'11'])]);
    s5_check(repair_execution_not_started_probes($db,3)===[9]&&!repair_execution_not_started($db,8,41),'native event releases exactly its device, generation and probe');
    $db->exec("INSERT INTO ai_actions VALUES(2,1,7,3,41,11,'sha','execution','settled','unknown')");
    s5_check(!repair_execution_not_started($db,7,41),'settled UNKNOWN takes precedence over a stray no-start event');
    $db->exec("DELETE FROM desktop_interactive_events; UPDATE ai_actions SET outcome='not_started' WHERE id=2");
    s5_check(repair_execution_not_started($db,7,41),'durable staff settlement remains authoritative after event pruning');
    $db->exec("UPDATE ai_actions SET execution_generation=12 WHERE id=2");
    s5_check(!repair_execution_not_started($db,7,41),'a different generation cannot release the device');
    $db->exec('DROP TABLE ai_actions');
    $event->execute([json_encode(['outcome'=>'not started','state'=>'cancelled','job_id'=>41,'generation'=>'11'])]);
    s5_check(repair_execution_not_started($db,7,41),'a deployment without the optional ledger still requires the exact native settlement');
});
tenant_scope(2,static function()use($db):void{
    s5_check(!repair_execution_not_started($db,7,41)&&repair_execution_not_started_probes($db,3)===[],'another tenant cannot consume settled history');
});
echo $s5Checks." S5 pure/storage checks passed\n";
