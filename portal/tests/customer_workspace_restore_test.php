<?php
/** Real dump/restore of a disposable predecessor ledger, then the plain-SQL ALTER through the mysql client. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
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
$digest=static function(PDO $pdo):string{
    $hash=hash_init('sha256');$q=$pdo->query('SELECT * FROM customer_device_operations ORDER BY id');
    while($row=$q->fetch(PDO::FETCH_ASSOC))hash_update($hash,json_encode($row,JSON_THROW_ON_ERROR)."\n");
    return hash_final($hash);
};
$recipes=static fn(PDO $pdo):string=>(string)$pdo->query("SELECT check_clause FROM information_schema.check_constraints WHERE constraint_schema=DATABASE() AND constraint_name='ck_cdo_recipe'")->fetchColumn();
$before=$digest($p);
$run(['mysqldump',...$args,'--single-transaction','--skip-comments','--no-tablespaces',$schema],
    [0=>['file','/dev/null','r'],1=>['file',$dump,'w']]);
check(filesize($dump)>0,'predecessor dump is nonempty');
$admin->exec("CREATE DATABASE `$restored` CHARACTER SET utf8mb4");
try{
    $run(['mysql',...$args,$restored],[0=>['file',$dump,'r'],1=>['file','/dev/null','w']]);
    $copy=new PDO($dsn.';dbname='.$restored,$dbConfig['user'],$dbConfig['pass'],$options);
    check(!str_contains($recipes($copy),'temp_preview'),'real scratch restore retains the predecessor recipe guard');
    check(hash_equals($before,$digest($copy)),'dump and scratch restore preserve every operation receipt byte');
    // The same client call `deploy.sh --migrate` makes.
    $run(['mysql',...$args,'--init-command=SET SESSION lock_wait_timeout=60',$restored],
        [0=>['file',__DIR__.'/../db/migrations/2026-10-04_customer_workspace_recipes.sql','r'],1=>['file','/dev/null','w']]);
    check(str_contains($recipes($copy),'temp_preview')&&hash_equals($before,$digest($copy)),'mysql client workspace migration on the restored database preserves receipt content');
    check(!str_contains($recipes($p),'temp_preview')&&hash_equals($before,$digest($p)),'migration rehearsal leaves the backup source unchanged');
    echo "PASS real predecessor dump, scratch restore and plain-SQL workspace migration\n";
}finally{$copy=null;$admin->exec("DROP DATABASE `$restored`");unlink($dump);}
