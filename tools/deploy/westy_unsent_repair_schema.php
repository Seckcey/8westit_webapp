<?php
/** CLI-only read-only classifier. Does not apply migrations or authorize a release. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(count($argv)!==3||$argv[1]!=='--portal-root'){
    fwrite(STDERR,"Usage: php tools/deploy/westy_unsent_repair_schema.php --portal-root /exact/portal\n");exit(2);
}
require_once __DIR__.'/../../portal/lib/westy_repair_continuation.php';
$pdo=null;
try{
    $root=realpath($argv[2]);
    if($root===false||!is_file($root.'/config/config.php'))throw new RuntimeException('configuration unavailable');
    $config=require $root.'/config/config.php';$db=$config['db']??null;
    if(!is_array($db)||!preg_match('/^[A-Za-z0-9_]{1,64}$/D',(string)($db['name']??'')))throw new RuntimeException('configuration unavailable');
    $pdo=new PDO('mysql:host='.$db['host'].';port='.(int)($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',
        $db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
    $pdo->exec("SET SESSION time_zone='+00:00'");
    $pdo->exec('SET SESSION MAX_EXECUTION_TIME=5000');
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $result=westy_repair_continuation_schema($pdo);
    $result['read_only']=true;
    $result['observed_at']=$pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    $pdo->rollBack();
    $result['transaction_rolled_back']=true;
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";
    exit($result['state']==='unexpected'?1:0);
}catch(Throwable){
    if($pdo instanceof PDO&&$pdo->inTransaction())$pdo->rollBack();
    // No credentials, connection strings or database exception details in output.
    fwrite(STDERR,"Schema classification unavailable; hold migration selection.\n");exit(1);
}
