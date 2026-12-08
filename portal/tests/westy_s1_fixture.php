<?php
/** Synthetic authentication boundary only. Acceptance still uses the settings POST transaction. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
function current_user():?array{return $GLOBALS['s1_fixture_user']??null;}
function csrf_check():void{
    if(!is_string($_POST['csrf']??null)||!hash_equals('synthetic-s1-csrf',$_POST['csrf']))throw new RuntimeException('Invalid CSRF token');
}
/** Keep the staged auth library's other functions while using this process's synthetic sign-in. */
function s1_fixture_stage_auth(string $root): void
{
    $path=$root.'/lib/auth.php';
    $auth=str_replace(['function current_user(', 'function csrf_check('],
        ['function s1_unused_current_user(', 'function s1_unused_csrf_check('],file_get_contents($path),$count);
    if ($count!==2 || file_put_contents($path,$auth)===false) throw new RuntimeException('Could not stage fixture authentication');
}
function s1_fixture_sponsor(PDO $pdo,int $uid=1,bool $accept=true):void
{
    $before=[$_SERVER['REQUEST_METHOD']??null,$_POST,$GLOBALS['s1_fixture_user']??null];
    try{
        $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$uid]);$GLOBALS['s1_fixture_user']=$q->fetch(PDO::FETCH_ASSOC)?:null;
        $_SERVER['REQUEST_METHOD']='POST';$_POST=['csrf'=>'synthetic-s1-csrf','action'=>$accept?'sponsor_accept':'sponsor_withdraw'];
        $lock=diag_lock($pdo,'queue');
        try{if($lock===null)throw new RuntimeException('Fixture queue is busy');westy_sponsor_settings_post($pdo);}
        finally{diag_unlock($pdo,$lock);}
    }finally{[$_SERVER['REQUEST_METHOD'],$_POST,$GLOBALS['s1_fixture_user']]=$before;}
}

/** A real device-scoped restarts-only window for synthetic unattended install scenarios. */
function s1_fixture_install_window(PDO $pdo,bool $open=true,int $agentId=3):void
{
    $pdo->prepare("INSERT INTO maintenance_windows(id,tenant_id,scope_type,scope_id,starts_at,ends_at,recurrence,is_enabled,purpose)
        VALUES(?,1,'device',?,UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP()+INTERVAL 2 HOUR,'none',?,'restarts_only')
        ON DUPLICATE KEY UPDATE starts_at=VALUES(starts_at),ends_at=VALUES(ends_at),is_enabled=VALUES(is_enabled)")
        ->execute([97000+$agentId,$agentId,(int)$open]);
}
