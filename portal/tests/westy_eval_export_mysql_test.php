<?php
declare(strict_types=1);
require_once __DIR__.'/westy_eval_export_fixture.php';
require_once __DIR__.'/../lib/westy_eval_export.php';
$host=getenv('MILEPOST_TEST_DB_HOST');
$base=(string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI!=='cli' || !$host || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D',$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES') exit(2);
$schema='milepost_eval_test_'.bin2hex(random_bytes(6));
$config=['tenancy'=>['mode'=>'pool'],'db'=>['host'=>$host,'port'=>(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306),'name'=>$schema,
    'charset'=>'utf8mb4','user'=>getenv('MILEPOST_TEST_DB_USER'),'pass'=>getenv('MILEPOST_TEST_DB_PASS')?:'']];
$dsn='mysql:host='.$host.';port='.$config['db']['port'].';charset=utf8mb4';
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO($dsn,$config['db']['user'],$config['db']['pass'],$opts);
$admin->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
$root=sys_get_temp_dir().'/mp-eval-'.bin2hex(random_bytes(8));
function ex_mysql_check(bool $ok,string $case):void {if (!$ok) throw new RuntimeException($case);}
try {
    foreach ([$root,$root.'/lib',$root.'/cron',$root.'/config'] as $dir) mkdir($dir,0700);
    foreach (glob(__DIR__.'/../lib/*.php') as $f) copy($f,$root.'/lib/'.basename($f));
    copy(__DIR__.'/../cron/westy_eval_export.php',$root.'/cron/westy_eval_export.php');
    file_put_contents($root.'/config/config.php','<?php return '.var_export($config,true).';');
    $p=new PDO($dsn.';dbname='.$schema,$config['db']['user'],$config['db']['pass'],$opts);
    $p->exec("SET time_zone='+00:00'");
    $tables=eval_seed($p,time());
    // A saved review from a producer with a stage name outside the current vocabulary.
    $stage=['version'=>1,'name'=>'fixture_unlisted_stage','timeout_seconds'=>60,'evidence_sha256'=>str_repeat('b',64),'updates'=>[]];
    $review=['version'=>3,'stage'=>$stage,'stage_sha256'=>hash('sha256',json_encode($stage,JSON_THROW_ON_ERROR))];
    $p->prepare('UPDATE westy_diag_probes SET terminal_review_json=? WHERE id=52 AND session_id=51')
        ->execute([json_encode($review,JSON_THROW_ON_ERROR)]);
    $counts=static function () use ($p,$tables): array {
        $result=[];
        foreach ($tables as $table) $result[$table]=(int)$p->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        return $result;
    };
    $before=$counts();
    $reader=new PDO($dsn.';dbname='.$schema,$config['db']['user'],$config['db']['pass'],$opts);
    westy_eval_read_only_begin($reader);
    $errno=null;
    try {$reader->exec("INSERT INTO audit_log(id) VALUES(99)");} catch (PDOException $e) {$errno=(int)$e->errorInfo[1];}
    finally {westy_eval_read_only_end($reader);}
    ex_mysql_check($errno===1792 && !$reader->inTransaction(),'server refused the write in a read-only snapshot');
    $run=static function(array $args) use ($root):array {
        $proc=proc_open([PHP_BINARY,$root.'/cron/westy_eval_export.php',...$args],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
        $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        return [proc_close($proc),$out,$err];
    };
    [$code,$out,$err]=$run(['--days','90']);
    ex_mysql_check($code===0 && !str_contains($out,'SENSITIVE') && $counts()===$before,'actual two-tenant CLI output and unchanged table counts');
    $lines=explode("\n",rtrim($out,"\n"));
    ex_mysql_check(count($lines)===2 && str_contains($err,'records=2'),'one record per in-window alert');
    $records=array_map(static fn($l)=>json_decode($l,true,16,JSON_THROW_ON_ERROR),$lines);
    ex_mysql_check($code===0 && !str_contains($err,'invalid_unknown_stage') && !str_contains($out,$stage['name'])
        && array_sum(array_column($records,'probes_unknown'))===1
        && (array_column($records,'unknown_stage','family')['svc_running']??null)==='unstaged'
        && array_map('westy_eval_validate_line',$lines)===[null,null],'the service alert with an unrecognised saved review exports as unstaged');
    $ordinals=array_column($records,'tenant');
    ex_mysql_check($ordinals===[1,2] && count(array_unique(array_column($records,'case')))===2,'only contributing tenants receive ordinals and pseudonyms');
    $p->exec("UPDATE alerts SET resolved_at='2000-01-01 00:00:00',status='resolved' WHERE agent_id=8");
    [$code,$partial,$error]=$run([]);
    ex_mysql_check($code===2 && $partial==='' && trim($error)==='records=0 invalid=1 tenant_id=2 reason=invalid_alert_duration',
        'one invalid row discards the whole export and identifies the tenant and fixed reason only');
    $p->exec("UPDATE alerts SET resolved_at=NULL,status='open' WHERE agent_id=8");
    $p->exec("UPDATE westy_repair_attempts SET prestate_json='SENSITIVE bad JSON' WHERE tenant_id=1");
    [$code,$partial,$error]=$run([]);
    ex_mysql_check($code===2 && $partial==='' && trim($error)==='records=0 invalid=1 tenant_id=1 reason=invalid_prestate',
        'a parse error never reports the private value or another tenant');
    $p->exec("UPDATE westy_repair_attempts SET prestate_json=NULL WHERE tenant_id=1");
    $p->exec("UPDATE westy_alert_queue_items SET started_at='2026-01-01 00:00:00',finished_at='1900-01-01 00:00:00' WHERE tenant_id=1 AND id=32");
    [$code,$partial,$error]=$run([]);
    ex_mysql_check($code===2 && $partial==='' && trim($error)==='records=0 invalid=1 tenant_id=1 reason=invalid_item_duration',
        'fixed error codes distinguish alert, prestate and queue data');
    $p->exec("UPDATE westy_alert_queue_items SET started_at='1000-01-01 00:00:00',finished_at='9999-01-01 00:00:00' WHERE tenant_id=1 AND id=32");
    [$code,$partial,$error]=$run([]);
    ex_mysql_check($code===2 && $partial==='' && trim($error)==='records=0 invalid=1 tenant_id=1 reason=invalid_item_minutes',
        'schema validation after rollback identifies the failing field and suppresses even previously buffered rows');
    foreach ([['--tenant','1'],['--days','0'],['--days','366'],['--output','file']] as $args) {
        [$code,$partial]=$run($args);ex_mysql_check($code===2 && $partial==='','unsupported arguments');
    }
    unlink($root.'/config/config.php');
    $sample=$root.'/sample.jsonl';
    file_put_contents($sample,$out);
    [$code,,$stats]=$run(['--validate',$sample]);
    ex_mysql_check($code===0 && str_contains($stats,'records=2'),'standalone validator runs without config');
    file_put_contents($sample,$lines[0]."\n".$lines[1]." SENSITIVE\n");
    [$code,$stdout,$stderr]=$run(['--validate',$sample]);
    ex_mysql_check($code===2 && $stdout==='' && trim($stderr)==='records=2 invalid=1','standalone validation of an altered line prints only counts');
} finally {
    $admin->exec("DROP DATABASE $schema");
    foreach (['lib','cron','config'] as $part) if (is_dir($root.'/'.$part)) {
        foreach (glob($root.'/'.$part.'/*') as $f) unlink($f);
        rmdir($root.'/'.$part);
    }
    if (is_file($root.'/sample.jsonl')) unlink($root.'/sample.jsonl');
    if (is_dir($root)) rmdir($root);
}
echo "Read-only MySQL export and standalone validation passed\n";
