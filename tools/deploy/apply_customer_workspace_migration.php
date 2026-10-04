<?php
/** Protected runner applier. Production authority is deploy-production.yml, never this CLI alone. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('MP_CDO_APPLIER_LIBRARY_ONLY',true);
require_once __DIR__.'/apply_customer_device_operations_migration.php';
require_once __DIR__.'/customer_workspace_migration_contract.php';
$action=$argv[1]??'';
if($action==='validate-manifest'){
    $file=cdo_applier_arg($argv,'--manifest');
    if(!$file||!is_file($file)||is_link($file)||filesize($file)>4096)cdo_applier_fail('manifest required');
    try{$manifest=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);}
    catch(Throwable){cdo_applier_fail('manifest invalid');}
    if(!is_array($manifest)||cw_manifest_errors($manifest)!==[])cdo_applier_fail('manifest values mismatch');
    echo $manifest['targetSha'],"\n";exit(0);
}
$portal=cdo_applier_arg($argv,'--portal-root');
if(!in_array($action,['plan','introspect','backup-defaults','apply'],true)||!$portal)cdo_applier_fail('use a protected applier subcommand with --portal-root');
$db=cdo_applier_db_config($portal);
if($action==='backup-defaults'){
    $out=cdo_applier_arg($argv,'--out');if(!$out)cdo_applier_fail('backup defaults path required');
    echo cdo_applier_write_backup_config($db,$out),"\n";exit(0);
}
$pdo=cdo_applier_connect($db);
if($action==='plan'||$action==='introspect'){
    try{cdo_applier_emit(cw_runner_snapshot($pdo,$db['name']));}
    catch(Throwable){cdo_applier_fail('workspace introspection failed');}
}
$sqlFile=cdo_applier_arg($argv,'--migration-file');$receipt=cdo_applier_arg($argv,'--receipt');
$confirm=cdo_applier_arg($argv,'--confirm');
$rows=cdo_applier_arg($argv,'--expect-rows');$digest=cdo_applier_arg($argv,'--expect-data-sha256');
if($confirm!=='APPLY REVIEWED WORKSPACE CONSTRAINTS UNDER WRITE FREEZE'||!$sqlFile||!is_file($sqlFile)||is_link($sqlFile)||!$receipt||file_exists($receipt)||is_link($receipt)
    ||!is_string($rows)||preg_match('/^(0|[1-9][0-9]*)$/D',$rows)!==1||!is_string($digest)||preg_match('/^[a-f0-9]{64}$/D',$digest)!==1)cdo_applier_fail('exact confirmation, preflight digest, payload and fresh receipt path required');
$sql=file_get_contents($sqlFile);
if(!is_string($sql)||!cw_payload_valid($sql))cdo_applier_fail('workspace payload integrity failed');
$handle=null;$locked=false;
try{
    $locked=cdo_migration_lock($pdo);if(!$locked)throw new RuntimeException('Migration lock held');
    $pre=cw_runner_snapshot($pdo,$db['name']);
    if($pre['recovery_state']!=='W0'||(string)$pre['row_count']!==$rows||!hash_equals($digest,$pre['data_sha256']))throw new RuntimeException('Workspace preflight changed');
    $old=umask(0077);$handle=fopen($receipt,'x');umask($old);if(!$handle)throw new RuntimeException('Receipt reservation failed');
    $intent=['state'=>'started','at'=>gmdate('c'),'sql_sha256'=>MP_CW_SQL_SHA256,'row_count'=>(int)$rows,'data_sha256'=>$digest];
    if(fwrite($handle,json_encode($intent,JSON_THROW_ON_ERROR)."\n")===false||!fflush($handle)||!fsync($handle))throw new RuntimeException('Intent persistence failed');
    $result=cw_apply($pdo,$db['name'],$sql);$post=cw_runner_snapshot($pdo,$db['name']);
    if($post['recovery_state']!=='W1'||(string)$post['row_count']!==$rows||!hash_equals($digest,$post['data_sha256']))throw new RuntimeException('Workspace verification changed');
    if(fwrite($handle,json_encode(['state'=>'verified','at'=>gmdate('c')]+$result,JSON_THROW_ON_ERROR)."\n")===false||!fflush($handle)||!fsync($handle))throw new RuntimeException('Receipt persistence failed');
    fclose($handle);$handle=null;cdo_migration_unlock($pdo);$locked=false;
    cdo_applier_emit(['ok'=>true]+$post+$result);
}catch(Throwable){
    if(is_resource($handle)){fwrite($handle,json_encode(['state'=>'not_verified','at'=>gmdate('c')])."\n");fclose($handle);}
    if($locked)cdo_migration_unlock($pdo);
    cdo_applier_fail('workspace migration not verified; inspect schema and retain the original receipt, backup and write freeze');
}
