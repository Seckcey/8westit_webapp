<?php
/** Reproduce the shipped packet failure; resume its exact empty prefix with no repair DDL. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
require __DIR__.'/customer_access_fixture.php';
require_once __DIR__.'/../../tools/deploy/customer_subject_access_migration_contract.php';
ca_prerequisites($p);
copy(__DIR__.'/../resources/customer_system_temp.ps1',$root.'/resources/customer_system_temp.ps1');
$tempDevice=co_device();tenant_bind(1);$p->beginTransaction();
try{mp_co_insert($p,$s,(int)$tempDevice['id'],'temp_preview',hash('sha256','collation-preservation'),time());$p->commit();}
catch(Throwable $error){if($p->inTransaction())$p->rollBack();throw $error;}
$history=[];
foreach(['customer_device_operations','customer_portal_enrollments','customer_security_orders'] as $table)
    $history[$table]=$p->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();

$oldRoot=getenv('MILEPOST_TEST_ACCESS_MIGRATION_LEGACY');
if(!is_string($oldRoot)||!is_file($oldRoot.'/tools/deploy/apply_customer_subject_access_migration.php'))
    throw new RuntimeException('Exact 54c95f3 migration packet required');
check(hash_file('sha256',$oldRoot.'/portal/db/migrations/2026-10-06_customer_subject_access.sql')==='0f4678466e1200c10c6958134b69c9db5044cde2ee5565cc5720e82e1b65d430'
    && hash_file('sha256',$oldRoot.'/tools/deploy/customer_subject_access_migration_catalog.json')==='0455724aae08cbcf4ed5504a446e464c5f059e459f51c74793449c5b1c19fce8',
    'failure reproduction uses the original shipped SQL and catalog bytes');
$cli=static function(string $path,array $options)use($root):array{
    $process=proc_open([PHP_BINARY,$path,'--portal-root='.$root,...$options],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Migration CLI could not start');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);
    return ['exit'=>proc_close($process),'out'=>json_decode($out,true),'error'=>json_decode($err,true)];
};
$oldCli=$oldRoot.'/tools/deploy/apply_customer_subject_access_migration.php';
$newCli=__DIR__.'/../../tools/deploy/apply_customer_subject_access_migration.php';
// Alter only this disposable database's default, leaving all historical tables/rows intact.
$p->exec('ALTER DATABASE `'.$schema.'` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$oldPlan=$cli($oldCli,['--mode=plan']);
check($oldPlan['exit']===0 && $oldPlan['out']['result']['completed_statements']===0,'old packet admits the exact existing receipt schema under the alternate database default');
$oldHash=$oldPlan['out']['result']['sha256'];$oldReceipt=$root.'/original-collation-failure.jsonl';
$failure=$cli($oldCli,['--mode=apply','--plan='.$oldHash,'--receipt='.$oldReceipt]);
check($failure['exit']===1 && $failure['error']['reason']==='Post-statement catalog verification failed','original real CLI stops after the inherited-collation CREATE');
$oldBytes=file_get_contents($oldReceipt);
$oldEvents=array_map(static fn(string $line):array=>json_decode($line,true,64,JSON_THROW_ON_ERROR),file($oldReceipt,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES));
check(array_column($oldEvents,'event')===['begin','verified','verified'] && array_column($oldEvents,'completed_statements')===[1,2],
    'old receipt records only verified session pins and remains incomplete');
$partial=csa_plan($p);
check($partial['completed_statements']===3 && !$partial['complete'] && $partial['row_counts']['customer_subject_access']===0
    && !isset($partial['row_counts']['customer_subject_access_events']),'new strict catalog recognizes exactly the existing empty first table');
$first=csa_actual($p,$schema)['tables']['customer_subject_access'];
check($first['meta']['collation']==='utf8mb4_unicode_ci'
    && $first['columns']['status']['collation']==='utf8mb4_unicode_ci'
    && $first['columns']['reason']['collation']==='utf8mb4_unicode_ci','recognized partial table has the exact observed table and text collations');
check(denied(fn()=>csa_apply($p,$oldHash,static function(array $event):void{})),'old reviewed hash cannot authorize the revised packet');
check($cli($oldCli,['--mode=plan'])['exit']===1,'original packet still refuses its mismatched partial state');

$resumeCollation=getenv('MILEPOST_TEST_ACCESS_RESUME_COLLATION')?:'utf8mb4_unicode_ci';
if(!in_array($resumeCollation,['utf8mb4_unicode_ci','utf8mb4_0900_ai_ci'],true))throw new RuntimeException('Unsupported synthetic database default');
$p->exec('ALTER DATABASE `'.$schema.'` DEFAULT CHARACTER SET utf8mb4 COLLATE '.$resumeCollation);
$resumePlan=$cli($newCli,['--mode=plan']);
check($resumePlan['exit']===0 && $resumePlan['out']['result']['completed_statements']===3,'new real CLI plans the exact partial state under '.$resumeCollation);
$newReceipt=$root.'/reviewed-collation-resume.jsonl';
$finished=$cli($newCli,['--mode=apply','--plan='.$resumePlan['out']['result']['sha256'],'--receipt='.$newReceipt]);
check($finished['exit']===0 && $finished['out']['result']['complete'],'new real CLI resumes through statement 16 under '.$resumeCollation);
$newEvents=array_map(static fn(string $line):array=>json_decode($line,true,64,JSON_THROW_ON_ERROR),file($newReceipt,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES));
check(array_column($newEvents,'completed_statements')===range(4,16),'resume executes only the remaining statements, without recreating the existing access table');
check((fileperms($newReceipt)&0777)===0600 && end($newEvents)['event']==='complete'
    && file_get_contents($oldReceipt)===$oldBytes,'new private completion receipt preserves the original failed receipt byte for byte');
check($cli($newCli,['--mode=verify'])['exit']===0,'real verify command accepts the exact completed schema');
$actual=csa_actual($p,$schema);
foreach(CSA_NEW_TABLES as $table)check($actual['tables'][$table]['meta']['collation']==='utf8mb4_unicode_ci'
    && (int)$p->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'explicit collation and empty access state are independent of database defaults: '.$table);
foreach($history as $table=>$before){
    $after=$p->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();
    foreach($after as &$row){check($row['customer_access_json']===null,'historical receipt remains unbound');unset($row['customer_access_json']);}unset($row);
    check($after===$before,'all historical receipt fields survive exact prefix recovery: '.$table);
}
echo "PASS shipped collation failure reproduction and exact prefix-3 resume under $resumeCollation\n";
