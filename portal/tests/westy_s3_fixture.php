<?php
/** Disposable MySQL fixtures only. Never loaded by an application entry point. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
function s3_fixture_install(PDO $pdo):void
{
    require_once __DIR__.'/sql_file.php';
    // All seven real target tables must exist when S3 is applied, even in the legacy transport suite.
    if($pdo->query("SHOW TABLES LIKE 'endpoint_shell_actions'")->fetchColumn()===false)
        mp_test_execute_sql_file($pdo,mp_test_migration('endpoint_shell_v1.sql'));
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-18_ai_staff_registry.sql'));
    require_once $GLOBALS['root'].'/lib/ai_staff.php';
    s3_fixture_post($pdo,1,['action'=>'ai_staff_setup']);
    // Existing suites isolate S0/S1/execution contracts from S3 budget exhaustion. S3's own suite
    // restores real defaults and individually binds each cap with positive controls.
    $pdo->exec('UPDATE ai_staff_caps SET case_micro_usd=1000000000,client_month_micro_usd=1000000000,tenant_day_micro_usd=1000000000,device_day_actions=10000,client_day_actions=10000,tenant_day_actions=10000');
    $GLOBALS['CONFIG']['ai']['rate_limit']=1000000;
}
function s3_fixture_post(PDO $pdo,int $uid,array $post):void
{
    $before=[$_SERVER['REQUEST_METHOD']??null,$_POST,$GLOBALS['s1_fixture_user']??null];
    try{
        $q=$pdo->prepare('SELECT * FROM users WHERE id=?');$q->execute([$uid]);$GLOBALS['s1_fixture_user']=$q->fetch(PDO::FETCH_ASSOC)?:null;
        $_SERVER['REQUEST_METHOD']='POST';$_POST=$post+['csrf'=>'synthetic-s1-csrf'];
        ai_staff_settings_post($pdo);
    }finally{[$_SERVER['REQUEST_METHOD'],$_POST,$GLOBALS['s1_fixture_user']]=$before;}
}
