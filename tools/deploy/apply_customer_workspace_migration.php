<?php
/** CLI only. Does not activate customer tools, execute a job, or alter bindings. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('MP_CDO_APPLIER_LIBRARY_ONLY',true);
require_once __DIR__.'/apply_customer_device_operations_migration.php';
require_once __DIR__.'/customer_workspace_migration_contract.php';
$action=$argv[1]??'';$portal=cdo_applier_arg($argv,'--portal-root');
if(!in_array($action,['plan','apply'],true)||!$portal)cdo_applier_fail('use plan or apply with --portal-root');
$db=cdo_applier_db_config($portal);$pdo=cdo_applier_connect($db);
if($action==='plan')cdo_applier_emit(cw_snapshot($pdo,$db['name']));
$sqlFile=cdo_applier_arg($argv,'--migration-file');$receipt=cdo_applier_arg($argv,'--receipt');
$confirm=cdo_applier_arg($argv,'--confirm');
if($confirm!=='APPLY REVIEWED WORKSPACE CONSTRAINTS UNDER WRITE FREEZE'||!$sqlFile||!is_file($sqlFile)||is_link($sqlFile)||!$receipt||file_exists($receipt)||is_link($receipt))cdo_applier_fail('exact confirmation, migration payload and fresh receipt path required');
$sql=file_get_contents($sqlFile);
if(!is_string($sql)||!hash_equals(MP_CW_SQL_SHA256,hash('sha256',$sql)))cdo_applier_fail('workspace payload integrity failed');
$handle=null;$locked=false;
try{
    $locked=cdo_migration_lock($pdo);if(!$locked)throw new RuntimeException('Migration lock held');
    $old=umask(0077);$handle=fopen($receipt,'x');umask($old);if(!$handle)throw new RuntimeException('Receipt reservation failed');
    $intent=['state'=>'started','at'=>gmdate('c'),'sql_sha256'=>MP_CW_SQL_SHA256];
    fwrite($handle,json_encode($intent,JSON_THROW_ON_ERROR)."\n");fflush($handle);fsync($handle);
    $result=cw_apply($pdo,$db['name'],$sql);
    fwrite($handle,json_encode(['state'=>'verified','at'=>gmdate('c')]+$result,JSON_THROW_ON_ERROR)."\n");fflush($handle);fsync($handle);
    fclose($handle);$handle=null;cdo_migration_unlock($pdo);$locked=false;
    cdo_applier_emit(['ok'=>true]+$result);
}catch(Throwable $error){
    if(is_resource($handle)){fwrite($handle,json_encode(['state'=>'not_verified','at'=>gmdate('c')])."\n");fclose($handle);}
    if($locked)cdo_migration_unlock($pdo);
    cdo_applier_fail('workspace migration not verified; inspect schema and retain the original receipt, backup and write freeze');
}
