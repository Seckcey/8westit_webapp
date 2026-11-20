<?php
/** Runs inside repair_rollback_mysql_test.php --standing with the real workflow, gates and transaction owners. */
declare(strict_types=1);

$dispatch=static fn()=>automation_dispatch_candidate(1,['id'=>1,'agent_id'=>1],1);
$fixAudit='automation#1 script#1 item=standing script=standing rev=1';
$undoAudit='automation#1 script#2 item=standing script=standing rev=1';
$p->beginTransaction();
repair_test_reject_current($p, 'script', 1);
$rejectionId = $p->lastInsertId();
$p->commit();
$older = [];
foreach ([1, 2] as $scriptId) {
    $row = script_get($scriptId);
    $older[$scriptId] = automation_approval_script_fingerprint($row);
    check(script_save($scriptId, $row['name'], $row['description'], $row['language'], $row['body'], 1)['ok'],
        'save the exact shipped repair material at a new local version');
}
$refused = $dispatch();
check(!$refused['ok'] && $refused['subject_state'] === MP_APPROVAL_UNREVIEWED && $refused['script_state'] === MP_APPROVAL_STALE
    && $jobs() === 0 && repair_test_policy_audits($p) === [], 'a rejection followed by an unchanged save prevents an actual repair reservation');
// Restore the fixture history before minting the valid current-version receipts used below.
$p->prepare('DELETE FROM automation_approval_decisions WHERE id=? AND tenant_id=1')->execute([$rejectionId]);
$rejectEarlier = static function (int $scriptId) use ($p, $older): void {
    $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision)
        VALUES(1,'script',?,?,'rejected')")->execute([$scriptId, $older[$scriptId]]);
};
$mutations=[
    'low ceiling'=>static fn()=>$p->exec("UPDATE automation_standing_policy SET max_risk='low' WHERE tenant_id=1"),
    'current item rejection'=>static fn()=>repair_test_reject_current($p,'automation',1),
    'current script rejection'=>static fn()=>repair_test_reject_current($p,'script',1),
    'earlier fix-script rejection'=>static fn()=>$rejectEarlier(1),
    'drifted profile'=>static fn()=>$p->exec('UPDATE automations SET cooldown_min=cooldown_min+1 WHERE id=1'),
];
$script=script_get(1);
$schedule=$p->query('SELECT * FROM script_schedules WHERE id=1')->fetch();
$ctx=['kind'=>'schedule','subject_id'=>1,'fingerprint'=>mp_locked_fingerprint('schedule',$schedule,$script)];
check(denied(static fn()=>mp_job_insert($p,1,null,'powershell',$script['body'],['execution'=>$ctx])),
    'policy cannot reserve a scheduled repair without a personal schedule approval');
repair_test_break_policy_audit($p);
try {
    check(empty($dispatch()['ok']) && $jobs()===0 && repair_test_policy_audits($p)===[]
        && (int)$p->query('SELECT COUNT(*) FROM repair_executions')->fetchColumn()===0
        && (int)$p->query('SELECT COUNT(*) FROM automation_runs')->fetchColumn()===0,
        'failed policy audit rolls back the entire repair reservation');
} finally { $p->exec('DROP TRIGGER reject_standing_audit'); }
foreach ($mutations as $label=>$mutate) {
    // The reservation owns its transaction. Commit each temporary fixture condition before dispatch,
    // then restore it before the following independent run.
    $p->beginTransaction(); $mutate(); $p->commit();
    check(empty($dispatch()['ok']) && $jobs()===0 && repair_test_policy_audits($p)===[], $label.' refuses dispatch');
    $p->exec("UPDATE automation_standing_policy SET max_risk='medium' WHERE tenant_id=1");
    $p->exec('UPDATE automations SET cooldown_min=60 WHERE id=1');
    $p->exec("DELETE FROM automation_approval_decisions WHERE decision='rejected' AND tenant_id=1");
}
[$w,$job]=$newCase();
check((int)$dispatch()['job_id']===$job && repair_test_policy_audits($p)===[$fixAudit],
    'retry returns the original repair and one committed reservation audit');
$deliveryMutations=$mutations+['unreviewed schedule'=>static fn()=>$p->prepare("UPDATE repair_executions
    SET owner_kind='schedule',subject_id=1,session_id=NULL,approval_fingerprint=? WHERE job_id=?")->execute([$ctx['fingerprint'],$job])];
foreach ($deliveryMutations as $label=>$mutate) {
    $isolated(static function() use ($p,$job,$mutate,$label): void {
        $mutate();
        check(!repair_execution_claim($p,$job,1),$label.' refuses repair delivery');
    });
    $isolated(static function() use ($p,$w,$mutate,$label): void {
        $mutate();
        check(westy_repair_reconcile($p,$w)['state']==='failed',$label.' refuses repair revalidation');
    });
}
$pending($w,$job);
$run=(int)$attempt($w)['automation_run_id'];
$material=static fn()=>ai_staff_defer_role_lock($p,static fn()=>ai_staff_job_scope($p,1,
    static fn()=>repair_execution_rollback_material($p,1,1,$run)));
$undoMutations=$mutations+[
    'current undo rejection'=>static fn()=>repair_test_reject_current($p,'script',2),
    'earlier undo-script rejection'=>static fn()=>$rejectEarlier(2),
    'scheduled origin'=>static fn()=>$p->prepare("UPDATE repair_executions SET owner_kind='schedule' WHERE job_id=?")->execute([$job]),
];
foreach ($undoMutations as $label=>$mutate) {
    $isolated(static function() use ($mutate,$material,$label): void {
        $mutate();
        check(!isset($material()['body']),$label.' withholds undo material');
    });
}
$isolated(static function() use ($material,$entry): void {
    check($material()['body']===$entry['body'],'covered undo returns only the pinned catalog bytes');
});
check(repair_test_policy_audits($p)===[$fixAudit],'delivery, reconciliation and material checks write no policy audit');
$step($w); $step($w);
$undo=(int)$attempt($w)['rollback_job_id'];
check($undo>0 && $undo!==$job && $jobs()===2 && repair_test_policy_audits($p)===[$fixAudit,$undoAudit],
    'one undo reservation and one execution audit across two attempts');
foreach ($undoMutations as $label=>$mutate) {
    $isolated(static function() use ($p,$undo,$mutate,$label): void {
        $mutate();
        check(!repair_execution_claim($p,$undo,1),$label.' refuses undo delivery');
    });
}
$p->beginTransaction(); check(repair_execution_claim($p,$undo,1),'covered undo delivered'); $p->commit();
check(repair_test_policy_audits($p)===[$fixAudit,$undoAudit],'undo delivery does not duplicate its reservation audit');
echo "PASS standing policy through repair and rollback ($pass checks)\n";
