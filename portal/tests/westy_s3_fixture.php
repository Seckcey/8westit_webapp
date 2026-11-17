<?php
/** Disposable MySQL fixtures only. Never loaded by an application entry point. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
const S3_FIXTURE_SHELL_STATEMENT="ALTER TABLE endpoint_shell_actions ADD COLUMN ai_staff_id BIGINT UNSIGNED NULL, ALGORITHM=INSTANT;";
/** After a suite installs endpoint_shell_v1.sql: the registry's column on its actions table. Idempotent. */
function s3_fixture_shell(PDO $pdo):void
{
    if($pdo->query("SHOW TABLES LIKE 'endpoint_shell_actions'")->fetchColumn()===false)throw new RuntimeException('S3 fixture: install endpoint_shell_v1.sql first');
    if($pdo->query("SHOW COLUMNS FROM endpoint_shell_actions LIKE 'ai_staff_id'")->fetchColumn()!==false)return;
    $pdo->exec(rtrim(S3_FIXTURE_SHELL_STATEMENT,';'));
}
function s3_fixture_install(PDO $pdo):void
{
    require_once __DIR__.'/sql_file.php';
    // Most suites install the native shell tables later, at the point their own history needs them.
    // Installing them here would change what every suite on this base sees, so the registry is applied
    // without its one endpoint_shell_actions statement, and s3_fixture_shell() adds that column where a
    // suite installs the shell tables. The real file is applied whole by ai_staff_migration_mysql_test.
    $sql=file_get_contents(mp_test_migration('2026-11-18_ai_staff_registry.sql'));
    if(substr_count((string)$sql,S3_FIXTURE_SHELL_STATEMENT)!==1)throw new RuntimeException('S3 fixture: the endpoint_shell_actions statement changed');
    if($pdo->query("SHOW TABLES LIKE 'endpoint_shell_actions'")->fetchColumn()===false)$sql=str_replace(S3_FIXTURE_SHELL_STATEMENT,'',$sql);
    mp_test_execute_sql($pdo,$sql);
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
