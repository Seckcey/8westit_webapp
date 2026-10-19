<?php
/** Real dump/restore of a disposable predecessor ledger, then the exact ALTER. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
require __DIR__.'/../../tools/deploy/customer_workspace_migration_contract.php';
$restored=$schema.'_restore';
$dump=$root.'/workspace-predecessor.sql';
$dbConfig=$GLOBALS['CONFIG']['db'];
$args=['--protocol=tcp','--host='.$dbConfig['host'],'--port='.$dbConfig['port'],'--user='.$dbConfig['user']];
$environment=getenv();$environment['MYSQL_PWD']=$dbConfig['pass'];
$run=static function(array $command,array $io)use($environment):void{
    $process=proc_open($command,$io+[2=>['pipe','w']],$pipes,null,$environment);
    if(!is_resource($process))throw new RuntimeException('Disposable database client unavailable');
    $diagnostic=stream_get_contents($pipes[2]);fclose($pipes[2]);
    if(proc_close($process)!==0)throw new RuntimeException('Disposable dump/restore client failed; no raw SQL or credentials logged');
};
$before=cw_data_digest($p);
$run(['mysqldump',...$args,'--single-transaction','--skip-comments','--no-tablespaces',$schema],
    [0=>['file','/dev/null','r'],1=>['file',$dump,'w']]);
check(filesize($dump)>0,'predecessor dump is nonempty');
$admin->exec("CREATE DATABASE `$restored` CHARACTER SET utf8mb4");
try{
    $run(['mysql',...$args,$restored],[0=>['file',$dump,'r'],1=>['file','/dev/null','w']]);
    $copy=new PDO($dsn.';dbname='.$restored,$dbConfig['user'],$dbConfig['pass'],$options);
    check(cw_snapshot($copy,$restored)['state']==='ready','real scratch restore retains the exact predecessor catalog');
    check(hash_equals($before,cw_data_digest($copy)),'dump and scratch restore preserve every operation receipt byte');
    $portal=$root.'/restore';mkdir($portal.'/config',0700,true);
    file_put_contents($portal.'/config/config.php','<?php return '.var_export(['db'=>array_replace($dbConfig,['name'=>$restored])],true).';');
    $invoke=static function(array $arguments)use($portal):array{
        $command=[PHP_BINARY,__DIR__.'/../../tools/deploy/apply_customer_workspace_migration.php',...$arguments,'--portal-root',$portal];
        $process=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        $output=stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        return [proc_close($process),json_decode($output,true)];
    };
    $plan=$invoke(['plan']);check($plan[0]===0&&$plan[1]['state']==='ready','real CLI plans the restored predecessor without changing it');
    $receipt=$root.'/workspace-apply-receipt.jsonl';
    $arguments=['apply','--expect-rows',(string)$plan[1]['row_count'],'--expect-data-sha256',$plan[1]['data_sha256'],'--migration-file',__DIR__.'/../db/migrations/2026-10-04_customer_workspace_recipes.sql','--receipt',$receipt,'--confirm','APPLY REVIEWED WORKSPACE CONSTRAINTS UNDER WRITE FREEZE'];
    $result=$invoke($arguments);
    check($result[0]===0&&$result[1]['after']['state']==='applied'&&hash_equals($before,cw_data_digest($copy)),'real CLI workspace migration on the restored database preserves receipt content');
    $records=array_map(static fn($line)=>json_decode($line,true),file($receipt,FILE_IGNORE_NEW_LINES));
    check(array_column($records,'state')===['started','verified']&&(fileperms($receipt)&0077)===0,'CLI retains protected intent and verified receipt around DDL');
    check($invoke($arguments)[0]!==0,'CLI refuses reuse of its protected receipt');
    check(cw_snapshot($p,$schema)['state']==='ready'&&hash_equals($before,cw_data_digest($p)),'migration rehearsal leaves the backup source unchanged');
    echo "PASS real predecessor dump, scratch restore and exact workspace migration rehearsal\n";
}finally{$copy=null;$admin->exec("DROP DATABASE `$restored`");unlink($dump);}
