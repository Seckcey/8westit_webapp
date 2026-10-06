<?php
/** Exact schema state, lock, partial DDL recovery and legacy row preservation. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
require __DIR__.'/customer_access_fixture.php';
require_once __DIR__.'/../../tools/deploy/customer_subject_access_migration_contract.php';
ca_prerequisites($p,false);
check(denied(fn()=>csa_plan($p)),'access migration refuses the schema before the reviewed workspace successor');
ca_prerequisites($p);
copy(__DIR__.'/../resources/customer_system_temp.ps1',$root.'/resources/customer_system_temp.ps1');
$tempDevice=co_device();tenant_bind(1);
$p->beginTransaction();
try{
    $tempReceipt=mp_co_insert($p,$s,(int)$tempDevice['id'],'temp_preview',hash('sha256','migration-temp-preview'),time());
    $p->commit();
}catch(Throwable $error){if($p->inTransaction())$p->rollBack();throw $error;}
check($tempReceipt['recipe']==='temp_preview','migration fixture includes a real workspace receipt alongside legacy history');
$legacy=$p->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll();
$plan=csa_plan($p);
check(!$plan['complete'] && $plan['completed_statements']===0,'migration plan recognizes exact prerequisite schema');
check($plan['target']['schema']===$schema && $plan['target']['server_uuid']!=='','plan binds exact database server and schema');
check(denied(fn()=>csa_apply($p,str_repeat('0',64),static function(){})),'wrong reviewed plan changes no schema');
$migrationDb=cfg('db');
$lockPeer=new PDO('mysql:host='.$migrationDb['host'].';dbname='.$schema,$migrationDb['user'],$migrationDb['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$lockPeer->query("SELECT GET_LOCK('milepost:migration:customer_subject_access',0)");
try{check(denied(fn()=>csa_apply($p,$plan['sha256'],static function(){})),'competing migration owner holds the technical lock');}
finally{$lockPeer->query("SELECT RELEASE_LOCK('milepost:migration:customer_subject_access')");}
$p->exec('CREATE TABLE customer_subject_access (unexpected INT) ENGINE=InnoDB');
check(denied(fn()=>csa_plan($p)),'unexpected partial schema cannot be adopted or overwritten');
$p->exec('DROP TABLE customer_subject_access');
$events=[];
check(denied(function()use($p,$plan,&$events){csa_apply($p,$plan['sha256'],static function(array $event)use(&$events):void{
    $events[]=$event;if(($event['completed_statements']??null)===4)throw new RuntimeException('Synthetic process interruption after table DDL');
});}),'interrupted DDL retains a verified exact prefix');
$partial=csa_plan($p);
check($partial['completed_statements']===4 && !$partial['complete'] && $partial['sha256']!==$plan['sha256'],'resume needs a freshly reviewed partial-state plan');
check(denied(fn()=>csa_apply($p,$plan['sha256'],static function(){})),'old pristine approval cannot authorize a resume');
$receipt=$root.'/customer-access-resume.jsonl';
$process=proc_open([PHP_BINARY,__DIR__.'/../../tools/deploy/apply_customer_subject_access_migration.php',
    '--portal-root='.$root,'--mode=apply','--plan='.$partial['sha256'],'--receipt='.$receipt],
    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
check(proc_close($process)===0 && $err==='' && (json_decode($out,true)['result']['complete']??false),'real CLI resumes only the reviewed plan');
check((fileperms($receipt)&0777)===0600 && str_contains(file_get_contents($receipt),'"event":"complete"'),'real CLI writes a private durable completion receipt');
$after=csa_plan($p);
check($after['complete'] && $after['row_counts']['customer_subject_access']===0,'reviewed resume verifies all exact columns constraints and triggers without grants');
$rows=$p->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll();
foreach($rows as &$row){check($row['customer_access_json']===null,'legacy receipt remains explicitly unbound');unset($row['customer_access_json']);}unset($row);
check($rows===$legacy,'migration preserves every legacy and workspace receipt field');
$p->exec('DROP TRIGGER cdo_customer_access_immutable');
check(denied(fn()=>csa_plan($p)),'missing earlier guard among later objects is drift, not a resumable prefix');
echo "PASS protected customer access migration plan, target identity, lock, interrupted resume and existing data\n";
