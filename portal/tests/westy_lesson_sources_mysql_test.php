<?php
/** Real case selection, signed-status contract, concurrent mark and request aggregation on disposable storage. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$sqlite = ($argv[1] ?? '') === '--sqlite';
$host = getenv('MILEPOST_TEST_DB_HOST');
$base = getenv('MILEPOST_TEST_DB_NAME');
if (!$sqlite && (getenv('CI') !== 'true' || !in_array($host,['localhost','127.0.0.1'],true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/',(string)$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES')) exit(2);
if (($argv[1] ?? '') === '--repair') {
    require __DIR__.'/fixtures/westy_no_action_mysql.php';
    exit(0);
}
if (!$sqlite) {
    // The repair fixture exercises the real proposal path. It owns a separate disposable schema.
    $child = proc_open([PHP_BINARY,__FILE__,'--repair'],[STDIN,STDOUT,STDERR],$pipes);
    if (!is_resource($child) || proc_close($child) !== 0) exit(1);
}
require_once __DIR__.'/westy_lessons_fixture.php';
require_once $s5Root.'/lib/westy_lesson_sources.php';

function demand_case(PDO $p, int $n, string $rule = 'eventlog_error_count:Application', int $agent = 1,
    bool $seal = true, ?string $openedAt = null): string
{
    $tenant = tenant_require();
    $owner = lesson_sql($p,'SELECT c.suite_customer_id,t.slug FROM agents a
        JOIN clients c ON c.id=a.client_id AND c.tenant_id=a.tenant_id JOIN tenants t ON t.id=a.tenant_id
        WHERE a.tenant_id=? AND a.id=?',[$tenant,$agent])->fetch();
    $id = sprintf('55555555-5555-4555-8555-%012d',$n);
    $at = $openedAt ?? gmdate('Y-m-d H:i:s',time()-86400);
    lesson_sql($p,"INSERT INTO alerts(id,agent_id,status,rule_key) VALUES(?,?,'open',?)",[$n,$agent,$rule]);
    lesson_sql($p,"INSERT INTO westy_diag_sessions(id,tenant_id,workflow_key,agent_id,status,created_at,closed_at)
        VALUES(?,?,?,?,'done',?,?)",[$n,$tenant,$id,$agent,$at,$at]);
    lesson_sql($p,"INSERT INTO westy_alert_workflows(id,tenant_id,agent_id,alert_id,session_id,tenant_slug,customer_id,
        ticket_id,remote_state,remote_version,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,'needs_human',2,?,?)",
        [$id,$tenant,$agent,$n,$n,$owner['slug'],$owner['suite_customer_id'],$n,$at,$at]);
    $entry = westy_case_log_step($p,$id,'finding:1','finding','The alert needs technician review.',
        ['system'=>true,'occurred_at'=>$at]);
    if ($entry === null) throw new RuntimeException('Could not append fixture finding for '.$id);
    if ($seal && westy_case_log_seal($p,westy_case_log_case($p,$id)) !== true) {
        throw new RuntimeException('Could not seal fixture case '.$id);
    }
    return $id;
}

function demand_status(string $raw, string $mode): array
{
    $q = westy_continuation_json($raw);
    s5_check(westy_continuation_request_valid($q) && $q['action'] === 'status' && $q['grant_key'] === null
        && $q['continuation_key'] === null,'only the existing v2 status bytes reach the sender');
    if ($mode === 'invalid') return ['ok'=>true];
    $id = (int)substr($q['alert_key'],6);
    $closed = $mode !== 'open';
    return array_intersect_key($q,array_flip(['schema_version','event_key','action','workflow_key','tenant_slug','customer_id','alert_key']))
        + ['ok'=>true,'ticket_id'=>$id,'ticket_url'=>'https://safeharbor.8westit.com/ticket.php?id='.$id,'version'=>4,
            'state'=>'human_owned','receipt_id'=>null,'replayed'=>false,'binding'=>['client_id'=>5,'status'=>'active'],
            'ticket'=>['client_id'=>5,'status'=>$closed ? 'resolved' : 'open','assignee_id'=>1,'merged_into_id'=>$mode === 'merged' ? 50 : null,
                'resolved_at'=>$closed ? '2026-01-01T12:00:00Z' : null],'pending_grant'=>null,'accepted_continuation'=>null];
}

function demand_checks(PDO $p, PDO $peer): void
{
    tenant_scope(2,static function () use ($p): void {
        foreach ([80,81,82] as $n) demand_case($p,$n,'eventlog_error_count:Application',2);
    });
    tenant_bind(1);
    $first = demand_case($p,1);
    $workflow = westy_case_log_case($p,$first);
    $entries = westy_case_log_rows($p,$first);
    s5_check($entries !== [] && $workflow['log_sealed_at'] !== null && (int)$workflow['log_sealed_seq'] === count($entries)
        && westy_case_log_verify($first,$entries,(int)$workflow['log_sealed_seq'],$workflow['log_sha256']),
        'eligible handoff has a verifiable case-log seal');
    $bad = demand_case($p,2,'script_signal');
    $open = demand_case($p,3);
    $third = demand_case($p,4,'eventlog_error_count:Application',3);
    $merged = demand_case($p,5);
    foreach ([6,7,8] as $n) demand_case($p,$n,'agent_update_stalled');
    demand_case($p,20,'mem');
    demand_case($p,21,'eventlog_error_count:bad/private');
    demand_case($p,22,'EVENTLOG_ERROR_COUNT:System');
    foreach ([23,24,26,27,28,29,30,31] as $n) demand_case($p,$n);
    $unsealed = demand_case($p,25,seal:false);
    $workflow = westy_case_log_case($p,$unsealed);
    s5_check(westy_case_log_rows($p,$unsealed) !== [] && $workflow['log_sealed_seq'] === null
        && $workflow['log_sha256'] === null && $workflow['log_sealed_at'] === null,'unsealed handoff has an open case log');
    $expiredAt = gmdate('Y-m-d H:i:s',time()-61*86400);
    $expired = demand_case($p,32,openedAt:$expiredAt);
    // The seal helper uses the current time. Age its timestamp for the 60-day cutoff.
    lesson_sql($p,'UPDATE westy_alert_workflows SET log_sealed_at=? WHERE tenant_id=? AND id=?',[$expiredAt,tenant_require(),$expired]);
    $baselineCpu = demand_case($p,33,'baseline:cpu');
    $baselineMem = demand_case($p,34,'baseline:mem');
    $p->exec("UPDATE westy_alert_workflows SET remote_state='working' WHERE alert_id=23;
        UPDATE westy_alert_workflows SET remote_state='resolved' WHERE alert_id=24;
        UPDATE westy_alert_workflows SET pending_payload='pending' WHERE alert_id=26;
        UPDATE westy_alert_workflows SET ticket_id=0 WHERE alert_id=27;
        UPDATE westy_alert_workflows SET remote_state='human_owned' WHERE alert_id=4;
        INSERT INTO westy_repair_attempts(tenant_id,workflow_id) SELECT tenant_id,id FROM westy_alert_workflows WHERE alert_id=28;
        INSERT INTO westy_lesson_case_marks(tenant_id,case_id,result,cause_code)
            SELECT tenant_id,id,'not_eligible','unknown' FROM westy_alert_workflows WHERE alert_id=29;
        INSERT INTO ai_supervisor_reviews(tenant_id,case_id,state,verdict)
            SELECT tenant_id,id,'delivered','void' FROM westy_alert_workflows WHERE alert_id=30;
        INSERT INTO ai_supervisor_reviews(tenant_id,case_id,state,verdict)
            SELECT tenant_id,id,'delivered','fault_zero' FROM westy_alert_workflows WHERE alert_id=31");
    $calls = [];
    $modes = [$bad=>'invalid',$open=>'open',$merged=>'merged'];
    $sender = static function (string $raw) use ($p,&$calls,&$modes): array {
        if ($p->inTransaction()) throw new LogicException('Status read inside a write transaction');
        $q = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if ($q['tenant_slug'] !== '8west') throw new LogicException('Foreign MSP status read');
        $calls[] = $q['workflow_key'];
        return demand_status($raw,$modes[$q['workflow_key']] ?? 'resolved');
    };
    $snapshot = static fn() => $p->query('SELECT * FROM westy_alert_workflows ORDER BY id')->fetchAll();
    $marks = static fn() => $p->query('SELECT * FROM westy_lesson_case_marks ORDER BY tenant_id,case_id')->fetchAll();
    $before = $snapshot();
    $beforeMarks = $marks();
    $zero = ['counted'=>0,'open'=>0,'status_unavailable'=>0,'not_eligible'=>0];
    s5_check(westy_demand_run($p,1,25,$sender) === $zero && !$calls,'missing policy storage skips all network reads');
    $p->exec('CREATE TABLE westy_tenant_policies(tenant_id INT,revision INT,capabilities_json TEXT);
        CREATE TABLE westy_automatic_intake(tenant_id INT,revision INT,after_alert_id INT,stopped INT);
        CREATE TABLE westy_automatic_queue_origins(tenant_id INT,queue_id CHAR(36),policy_revision INT)');
    foreach (['run'=>static fn() => westy_demand_run($p,2,25,$sender),
        'candidates'=>static fn() => westy_demand_candidates($p,2),
        'preview'=>static fn() => westy_demand_preview($p,2)] as $name=>$readForeign) {
        $refused = false;
        try { $readForeign(); } catch (InvalidArgumentException) { $refused = true; }
        s5_check($refused && $calls === [],'foreign MSP '.$name.' refuses before any status read');
    }
    s5_check(westy_demand_preview($p,1) === ['diagnose_only_closed_candidates'=>8]
        && $marks() === $beforeMarks && $snapshot() === $before && !$calls,'preview counts just eligible cases with no writes or sends');
    $counts = westy_demand_run($p,1,25,$sender);
    s5_check($counts === ['counted'=>5,'open'=>2,'status_unavailable'=>1,'not_eligible'=>0] && count($calls) === 8
        && in_array($third,$calls,true) && $snapshot() === $before,'one bad status does not stop later cases or change workflows');
    $expectedCalls = array_map(static fn(int $n): string => sprintf('55555555-5555-4555-8555-%012d',$n),range(1,8));
    sort($calls);
    s5_check($calls === $expectedCalls,'ineligible workflows never reach the status sender');
    $marked = array_column($marks(),null,'case_id');
    s5_check(!isset($marked[$baselineCpu]) && !isset($marked[$baselineMem]),'CPU and memory baseline repairs receive no demand mark');
    s5_check($marked[$first]['result'] === 'no_fix' && $marked[$first]['cause_code'] === 'eventlog_error_count:Application'
        && (int)$marked[$first]['client_id'] === 1 && $marked[$first]['lesson_id'] === null && (int)$marked[$third]['client_id'] === 3
        && !isset($marked[$open]) && !isset($marked[$merged]) && !isset($marked[$bad]),'only positively closed unmerged tickets receive marks');
    s5_check(westy_runbooks_recipe_requests($p,1) === 0,'three cases at only one client do not qualify');
    $modes[$open] = 'resolved';
    $calls = [];
    s5_check(westy_demand_run($p,1,25,$sender)['counted'] === 1 && count($calls) === 3 && in_array($open,$calls,true)
        && westy_runbooks_recipe_requests($p,1) === 1,'open ticket is polled again and counts in this pass');
    $requests = static fn() => $p->query('SELECT * FROM westy_recipe_requests ORDER BY id')->fetchAll();
    $saved = $requests();
    s5_check(count($saved) === 1 && $saved[0]['cause_code'] === 'eventlog_error_count:Application'
        && (int)$saved[0]['cases'] === 3 && (int)$saved[0]['clients'] === 2,'three distinct cases at two clients raise one request');
    $calls = [];
    $afterMarks = $marks();
    s5_check(westy_demand_run($p,1,25,$sender)['counted'] === 0 && count($calls) === 2 && !in_array($open,$calls,true)
        && westy_runbooks_recipe_requests($p,1) === 1 && $requests() === $saved && $marks() === $afterMarks
        && $snapshot() === $before && !in_array(2,array_map('intval',array_column($afterMarks,'tenant_id')),true),
        'replay preserves marks, requests, exact workflow rows and the foreign tenant');
    $race = demand_case($p,50);
    $raceSender = static function (string $raw) use ($peer,$race): array {
        lesson_sql($peer,"INSERT INTO westy_lesson_case_marks(tenant_id,case_id,client_id,cause_code,result)
            VALUES(1,?,1,'eventlog_error_count:Application','no_fix')",[$race]);
        return demand_status($raw,'resolved');
    };
    s5_check(westy_demand_step($p,1,['tenant_id'=>1,'id'=>$race],$raceSender) === 'not_eligible'
        && (int)lesson_sql($p,'SELECT COUNT(*) FROM westy_lesson_case_marks WHERE tenant_id=1 AND case_id=?',[$race])->fetchColumn() === 1,
        'a mark committed by a second connection wins the recheck');
    $changed = demand_case($p,51);
    $changedSender = static function (string $raw) use ($peer,$changed): array {
        lesson_sql($peer,'UPDATE westy_alert_workflows SET ticket_id=99 WHERE tenant_id=1 AND id=?',[$changed]);
        return demand_status($raw,'resolved');
    };
    s5_check(westy_demand_step($p,1,['tenant_id'=>1,'id'=>$changed],$changedSender) === 'not_eligible','ticket rebinding invalidates a closed status');
    $reassigned = demand_case($p,53,'script_signal',3);
    $reassignSender = static function (string $raw) use ($peer): array {
        lesson_sql($peer,'UPDATE agents SET client_id=1 WHERE tenant_id=1 AND id=3');
        return demand_status($raw,'resolved');
    };
    s5_check(westy_demand_step($p,1,['tenant_id'=>1,'id'=>$reassigned],$reassignSender) === 'not_eligible'
        && !isset(array_column($marks(),null,'case_id')[$reassigned]),'client reassignment during the status read invalidates the mark');
    $p->exec("UPDATE westy_alert_workflows SET pending_payload='pending' WHERE tenant_id=1");
    $unknown = demand_case($p,52);
    lesson_sql($p,"UPDATE westy_alert_workflows SET customer_id='99999999-9999-4999-8999-999999999999' WHERE id=?",[$unknown]);
    $calls = [];
    s5_check(westy_demand_preview($p,1) === ['diagnose_only_closed_candidates'=>0] && westy_demand_candidates($p,1) === [],
        'a case without a matching client is excluded from the preview and polling page');
    s5_check(westy_demand_run($p,1,10,$sender) === $zero && westy_demand_step($p,1,['tenant_id'=>1,'id'=>$unknown],$sender) === 'not_eligible'
        && $calls === [] && !isset(array_column($marks(),null,'case_id')[$unknown]),'unknown client receives neither a status read nor a mark');

    $ids = [];
    foreach (range(100,124) as $n) $ids[] = demand_case($p,$n,'script_signal');
    foreach ($ids as $id) $modes[$id] = 'open';
    $calls = [];
    s5_check(westy_demand_run($p,1,10,$sender)['open'] === 10 && count($calls) === 10,'ten signed reads per normal batch');
    $seen = [];
    $now = time();
    for ($h=0;$h<3;$h++) {
        $at = $now+$h*3600;
        $offset = (intdiv($at,3600)%3)*10;
        $page = array_column(westy_demand_candidates($p,1,10,$at),'id');
        s5_check($page === array_slice([...$ids,...$ids],$offset,10),'each hour starts at its offset and polls ten distinct cases');
        $seen = array_unique([...$seen,...$page]);
    }
    sort($seen);
    s5_check($seen === $ids && count(westy_demand_candidates($p,1,0)) === 1 && count(westy_demand_candidates($p,1,80)) === 25,
        'hour rotation covers all 25 cases and clamps page size');
    $p->exec('DROP TABLE ai_supervisor_reviews');
    $calls = [];
    s5_check(westy_demand_run($p,1,10,$sender) === $zero && !$calls,'missing workflow dependency skips all signed reads');
}

$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$created = null;
try {
    if ($sqlite) {
        $dsn = 'sqlite:file:demand-'.bin2hex(random_bytes(8)).'?mode=memory&cache=shared';
        $p = new S5Sqlite($dsn,null,null,$options);
        $peer = new S5Sqlite($dsn,null,null,$options);
    } else {
        $dsn = 'mysql:host='.$host.';port='.(getenv('MILEPOST_TEST_DB_PORT') ?: 3306).';charset=utf8mb4';
        $user = getenv('MILEPOST_TEST_DB_USER');
        $pass = getenv('MILEPOST_TEST_DB_PASS') ?: '';
        $admin = new PDO($dsn,$user,$pass,$options);
        $schema = $base.'_demand_'.bin2hex(random_bytes(4));
        $admin->exec('CREATE DATABASE '.$schema.' CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
        $created = $schema;
        $p = new PDO($dsn.';dbname='.$schema,$user,$pass,$options);
        $peer = new PDO($dsn.';dbname='.$schema,$user,$pass,$options);
        $p->exec("SET time_zone='+00:00'");
    }
    lesson_fixture($p,$sqlite);
    demand_checks($p,$peer);
    echo "Closed diagnose-only demand checks passed\n";
} finally {
    if ($created !== null) $admin->exec('DROP DATABASE '.$created);
}
