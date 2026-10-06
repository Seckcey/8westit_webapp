<?php
/** Fixed endpoint shell DDL only; receiver roots, backup, intent and receipts remain in remote_migrate.sh. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/endpoint_shell_migration_contract.php';
// Reuse the established private config/connection/0600 backup-options helpers only.
define('MP_WAQ_APPLIER_LIBRARY_ONLY',true);
require_once __DIR__.'/apply_westy_alert_queue_migration.php';
$args=$_SERVER['argv']??[];$action=$args[1]??'';
$allowed=match($action){
    'validate-manifest'=>['--manifest'],
    'introspect','plan'=>['--portal-root'],
    'backup-defaults','backup-config'=>['--portal-root','--out'],
    'apply'=>['--portal-root','--migration-file'],default=>[],
};
if(!$allowed||count($args)!==2+count($allowed)*2)waq_applier_fail('invalid endpoint shell migration arguments');
$values=[];
for($i=2;$i<count($args);$i+=2){
    if(!in_array($args[$i],$allowed,true)||isset($values[$args[$i]])||$args[$i+1]==='')waq_applier_fail('invalid endpoint shell migration option');
    $values[$args[$i]]=$args[$i+1];
}
if($action==='validate-manifest'){
    $file=$values['--manifest'];
    if(!is_file($file)||is_link($file)||filesize($file)>4096)waq_applier_fail('endpoint shell manifest refused');
    $raw=(string)file_get_contents($file);
    try{$manifest=json_decode($raw,true,16,JSON_THROW_ON_ERROR);}
    catch(Throwable){waq_applier_fail('endpoint shell manifest refused');}
    if(!is_array($manifest)||preg_match_all('/"(?:[^"\\\\]|\\\\.)*"\s*:/',$raw)!==10||es_manifest_errors($manifest)!==[])waq_applier_fail('endpoint shell manifest identity refused');
    echo $manifest['targetSha'],"\n";exit(0);
}
$db=waq_applier_db_config($values['--portal-root']);
if(in_array($action,['backup-defaults','backup-config'],true)){
    echo waq_applier_write_backup_config($db,$values['--out']),"\n";exit(0);
}
if($action==='apply'){
    $file=$values['--migration-file'];
    if(!is_file($file)||is_link($file)||filesize($file)!==MP_ES_MIGRATION_SIZE_BYTES)waq_applier_fail('endpoint shell payload refused');
    $sql=file_get_contents($file);
    if(!is_string($sql)||es_payload_errors($sql,true)!==[])waq_applier_fail('endpoint shell payload pins refused');
}
$pdo=waq_applier_connect($db);
try{
    if($action!=='apply')waq_applier_emit(['action'=>$action]+es_migration_snapshot($pdo,$db['name']));
    if(!es_migration_lock($pdo))throw new RuntimeException('endpoint shell database lock busy');
    try{$result=es_apply_statements($pdo,$db['name'],es_split_statements(es_exec_section($sql)));}
    finally{es_migration_unlock($pdo);}
    waq_applier_emit(['action'=>'apply','ok'=>true,'resumed_from'=>'S0']+$result['post']);
}catch(Throwable){waq_applier_fail('endpoint shell migration refused or incomplete; preserve the write freeze, original backup and intent for operator review');}
