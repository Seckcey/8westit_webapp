<?php
/** Synthetic authentication boundary only. Acceptance still uses the settings POST transaction. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
function current_user():?array{return $GLOBALS['s1_fixture_user']??null;}
function csrf_check():void{
    if(!is_string($_POST['csrf']??null)||!hash_equals('synthetic-s1-csrf',$_POST['csrf']))throw new RuntimeException('Invalid CSRF token');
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
