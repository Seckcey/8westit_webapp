<?php
/** Inputs and observations for the disposable InnoDB repair fixture. */
declare(strict_types=1);

function repair_test_set_standing(PDO $pdo,string $choice,int $revision,string $startingIds=''): void
{
    $before=[$_SERVER['REQUEST_METHOD']??null,$_POST,$GLOBALS['s1_fixture_user']??null];
    try {
        $GLOBALS['s1_fixture_user']=$pdo->query('SELECT * FROM users WHERE tenant_id=1 AND id=1')->fetch();
        $_SERVER['REQUEST_METHOD']='POST';
        $_POST=['csrf'=>'synthetic-s1-csrf'];
        $result=automation_standing_set_by_admin($pdo,$choice,$revision,$startingIds!=='',$startingIds);
        check($result===['ok'=>true,'revision'=>$revision+1],'signed admin saved '.$choice.' at revision '.($revision+1));
    } finally {
        [$_SERVER['REQUEST_METHOD'],$_POST,$GLOBALS['s1_fixture_user']]=$before;
    }
}

function repair_test_policy_audits(PDO $pdo): array
{
    return $pdo->query("SELECT detail FROM audit_log WHERE tenant_id=1 AND agent_id=1 AND action='standing_approval_used' ORDER BY id")
        ->fetchAll(PDO::FETCH_COLUMN);
}

function repair_test_break_policy_audit(PDO $pdo): void
{
    $pdo->exec("CREATE TRIGGER reject_standing_audit BEFORE INSERT ON audit_log FOR EACH ROW
        BEGIN IF NEW.action='standing_approval_used' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'; END IF; END");
}

/** Seed an exact personal refusal inside an isolated test transaction. */
function repair_test_reject_current(PDO $pdo,string $kind,int $id): void
{
    $subject=mp_lock_row($pdo,$kind==='script'?'scripts':'automations',$id);
    $script=$kind==='script'?null:mp_lock_row($pdo,'scripts',(int)$subject['script_id']);
    $pdo->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision)
        VALUES(1,?,?,?,'rejected')")->execute([$kind,$id,mp_locked_fingerprint($kind,$subject,$script)]);
}
