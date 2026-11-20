<?php
/** Ordinary authenticated poll, from a separate PHP connection after a committed repair reservation. */
declare(strict_types=1);
define('WESTY_PRESTATE_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_standing_fixture.php';

// A cron-originated fix has no Westy session. The real endpoint authenticates the device bearer.
$p->exec("DELETE FROM westy_alert_workflows WHERE alert_id=1");
$p->exec("UPDATE westy_diag_sessions SET status='done',closed_at=UTC_TIMESTAMP() WHERE id=1");
$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
$p->exec('ALTER TABLE agents ADD auth_token_hash CHAR(64)');
$token=bin2hex(random_bytes(32));
$p->prepare('UPDATE agents SET auth_token_hash=? WHERE id=1')->execute([hash('sha256',$token)]);
mkdir($root.'/public/api',0700,true);
copy(__DIR__.'/../public/api/jobs.php',$root.'/public/api/jobs.php');
$poll=static function() use ($root,$token): array {
    $env=base64_encode(json_encode(['method'=>'GET','auth'=>$token],JSON_THROW_ON_ERROR));
    $proc=proc_open([PHP_BINARY,'-d','auto_prepend_file='.__DIR__.'/westy_s1_fixture.php',__DIR__.'/run_page.php',$root.'/public/api/jobs.php',$env],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('Could not launch the synthetic device poll');
    fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (proc_close($proc)!==0) throw new RuntimeException('Poll failed: '.$err);
    return json_decode($out,true,16,JSON_THROW_ON_ERROR);
};
if (in_array('--schedule',$argv,true)) {
    if (!$standingOnly) throw new LogicException('Scheduled fixture needs --standing');
    mkdir($root.'/cron',0700);
    copy(__DIR__.'/../cron/script_dispatch.php',$root.'/cron/script_dispatch.php');
    // The historical repair fixture records only the older fields. Supply the current due-schedule shape.
    $p->exec("ALTER TABLE script_schedules ADD recurrence VARCHAR(16) DEFAULT 'interval', ADD at_time TIME, ADD dow INT");
    $tick=static function() use ($root): string {
        $proc=proc_open([PHP_BINARY,'-d','auto_prepend_file='.__DIR__.'/westy_s1_fixture.php',$root.'/cron/script_dispatch.php'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('Could not start the scheduled dispatcher');
        fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
        $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
        if (proc_close($proc)!==0) throw new RuntimeException('Scheduled dispatch failed: '.$out.' '.$err);
        return $out;
    };
    $unclaimed=static fn()=>$p->query('SELECT last_run_at FROM script_schedules WHERE id=1')->fetchColumn()===null
        && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0 && repair_test_policy_audits($other)===[];
    check(str_contains($tick(),'approval_blocked=1') && $unclaimed(),'scheduled tick needs a personal schedule decision');
    approve('schedule',1);
    repair_test_set_standing($p,'low',1);
    check(str_contains($tick(),'approval_blocked=1') && $unclaimed(),'lower ceiling refuses scheduled reservation without advancing cadence');
    repair_test_set_standing($p,'medium',2,'a1,s1');
    $p->beginTransaction(); repair_test_reject_current($p,'script',1); $p->commit();
    check(str_contains($tick(),'approval_blocked=1') && $unclaimed(),'human script rejection also blocks the scheduled reservation');
    $p->exec("DELETE FROM automation_approval_decisions WHERE tenant_id=1 AND subject_type='script' AND decision='rejected'");
    check(str_contains($tick(),'fired=1'),'scheduled dispatcher reserves the personally reviewed task with its covered script');
    $events=['schedule#1 script#1 item=person script=standing rev=3'];
    $job=(int)$p->query('SELECT id FROM jobs')->fetchColumn();
    check($job>0 && repair_test_policy_audits($other)===$events,'schedule receipt identifies both actual approval sources');
    $reply=$poll();
    check($reply['ok'] && (int)$reply['job']['id']===$job && repair_test_policy_audits($other)===$events,
        'scheduled delivery rechecks approval and creates no managed-automation claim event');
    echo "PASS scheduled policy reservation and delivery ($pass checks)\n";
    return;
}
$withdraw=in_array('--withdraw',$argv,true);
$rejectedVersion=in_array('--rejected-version',$argv,true);
if ($rejectedVersion) {
    $original = script_get(1);
    $previousFp = automation_approval_script_fingerprint($original);
    check(script_save(1, $original['name'], $original['description'], $original['language'], $original['body'], 1)['ok'],
        'the normal script writer saves the same built-in body');
    $current = script_get(1);
    check($current['body'] === $original['body'] && (int)$current['version'] === (int)$original['version'] + 1
        && automation_approval_script_fingerprint($current) !== $previousFp, 'the queued fixture uses the new version of the same material');
}
// Exercise a mixed-source receipt as well as two standing sources. The medium script still needs the policy.
if ($standingOnly && !$withdraw && !$rejectedVersion) approve('automation',1);
$dispatch=automation_dispatch_candidate(1,['id'=>1,'agent_id'=>1]);
check(!empty($dispatch['ok']),'committed a managed sessionless repair reservation');
$job=(int)$dispatch['job_id'];
$detail='automation#1 script#1 item='.($withdraw || $rejectedVersion?'standing':'person').' script=standing rev=1';
$status=static fn()=>$other->query('SELECT status FROM jobs WHERE id='.$job)->fetchColumn();
$delivered=static fn()=>$other->query('SELECT delivered_at FROM repair_executions WHERE job_id='.$job)->fetchColumn();
if (!$standingOnly) {
    check(repair_test_policy_audits($other)===[],'personally approved repair reservation has no standing audit');
    $reply=$poll();
    check($reply['ok'] && (int)$reply['job']['id']===$job && $reply['job']['payload']===script_get(1)['body']
        && $status()==='running' && $delivered()!==null,'personal decisions deliver the same exact managed payload');
    check($poll()===['ok'=>true,'job'=>null] && repair_test_policy_audits($other)===[],'personal claim has no standing events on either poll');
    echo "PASS managed personal approval poll ($pass checks)\n";
    return;
}
check(repair_test_policy_audits($other)===[$detail],'independent connection observes one reservation audit');
if ($rejectedVersion) {
    // Start with a real, valid current-version receipt. Vary only the decision history so a stale
    // queued fingerprint, an invalid repair origin or a missing lease cannot explain the refusal.
    $authority = static function () use ($p, $job): bool {
        $p->beginTransaction();
        try {
            $p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchColumn();
            $agent = $p->query('SELECT * FROM agents WHERE id=1 AND tenant_id=1 FOR UPDATE')->fetch();
            $queued = $p->query('SELECT * FROM jobs WHERE id=' . $job . ' FOR UPDATE')->fetch();
            $receipt = $p->query('SELECT * FROM repair_executions WHERE job_id=' . $job . ' FOR UPDATE')->fetch();
            return repair_execution_check_authority($p, $receipt, $queued, $agent, null, null, null);
        } finally { $p->rollBack(); }
    };
    check($authority(), 'the queued repair has current authority before the earlier rejection is present');
    $other->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision)
        VALUES(1,'script',1,?,'rejected')")->execute([$previousFp]);
    check(!$authority(), 'repair authority refuses the same receipt when the last decision rejected the previous version');
    $next = automation_dispatch_candidate(1, ['id'=>1, 'agent_id'=>1]);
    check(!$next['ok'] && $next['subject_state'] === MP_APPROVAL_UNREVIEWED && $next['script_state'] === MP_APPROVAL_STALE,
        'the actual dispatcher refuses the exact-profile fix at approval');
    $reply = $poll();
    check($reply['ok'] && $reply['job'] === null && $status() === 'expired' && $delivered() === null
        && repair_test_policy_audits($other) === [$detail], 'a current-fingerprint job with a prior script rejection never reaches the device');
} elseif ($withdraw) {
    repair_test_set_standing($p,'low',1);
    $reply=$poll();
    check($reply['ok'] && $reply['job']===null && $status()==='expired' && $delivered()===null,
        'second connection refuses the queued medium job after committed withdrawal');
    check(repair_test_policy_audits($other)===[$detail],'refused claim leaves only the earlier reservation audit');
} else {
    repair_test_break_policy_audit($p);
    try {
        $reply=$poll();
        check($reply['ok']===false && $status()==='queued' && $delivered()===null
            && repair_test_policy_audits($other)===[$detail], 'audit failure rolls back claim, delivery and audit together');
    } finally { $p->exec('DROP TRIGGER reject_standing_audit'); }
    $reply=$poll();
    check($reply['ok'] && (int)$reply['job']['id']===$job && $status()==='running' && $delivered()!==null
        && repair_test_policy_audits($other)===[$detail,$detail], 'one successful managed claim and its exact mixed-source audit');
    $again=$poll();
    check($again['ok'] && $again['job']===null && repair_test_policy_audits($other)===[$detail,$detail],
        'later ordinary polls cannot claim or audit the same running job');
}
echo "PASS managed standing approval poll ($pass checks)\n";
