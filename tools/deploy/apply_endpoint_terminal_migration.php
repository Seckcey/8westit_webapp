<?php
/** Protected runner only; no arbitrary SQL, no automatic partial-DDL resumption. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/endpoint_terminal_migration_contract.php';
define('MP_WAQ_APPLIER_LIBRARY_ONLY',true);
require_once __DIR__.'/apply_westy_alert_queue_migration.php';
$args=$_SERVER['argv']??[];$action=$args[1]??'';
$allowed=match($action){
    'validate-manifest'=>['--manifest'],'plan','introspect'=>['--portal-root'],
    'backup-defaults','backup-config'=>['--portal-root','--out'],
    'apply'=>['--portal-root','--migration-file','--receipt','--expect-rows','--expect-data-sha256','--confirm'],default=>[]};
if(!$allowed||count($args)!==2+2*count($allowed))waq_applier_fail('Invalid terminal migration arguments');
$v=[];for($i=2;$i<count($args);$i+=2){
    if(!in_array($args[$i],$allowed,true)||isset($v[$args[$i]])||$args[$i+1]==='')waq_applier_fail('Invalid terminal migration option');
    $v[$args[$i]]=$args[$i+1];
}
if($action==='validate-manifest'){
    $f=$v['--manifest'];if(!is_file($f)||is_link($f)||filesize($f)>4096)waq_applier_fail('Manifest refused');
    try{$raw=file_get_contents($f);$m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($m)||preg_match_all('/"(?:[^"\\\\]|\\\\.)*"\s*:/',$raw)!==10||et_manifest_errors($m)!==[])throw new RuntimeException();
    }catch(Throwable){waq_applier_fail('Manifest identity refused');}
    echo $m['targetSha'],"\n";exit;
}
$db=waq_applier_db_config($v['--portal-root']);
if(in_array($action,['backup-defaults','backup-config'],true)){echo waq_applier_write_backup_config($db,$v['--out']),"\n";exit;}
$pdo=waq_applier_connect($db);$fd=null;$locked=false;
try{
    if($action!=='apply')waq_applier_emit(et_snapshot($pdo,$db['name']));
    if($v['--confirm']!=='APPLY REVIEWED TERMINAL V2 UNDER WRITE FREEZE'||preg_match('/^(0|[1-9][0-9]*)$/D',$v['--expect-rows'])!==1
        ||preg_match('/^[0-9a-f]{64}$/D',$v['--expect-data-sha256'])!==1)throw new RuntimeException('Preflight proof required');
    $file=$v['--migration-file'];if(!is_file($file)||is_link($file)||filesize($file)!==MP_ET_SIZE)throw new RuntimeException('Payload refused');
    $sql=file_get_contents($file);if(!et_payload_valid($sql))throw new RuntimeException('Payload pins refused');
    // Share v1's database lock. remote_migrate also holds the existing global filesystem release lock.
    $locked=es_migration_lock($pdo);if(!$locked)throw new RuntimeException('Migration busy');
    $pre=et_snapshot($pdo,$db['name']);
    if($pre['recovery_state']!=='T0'||(string)$pre['row_count']!==$v['--expect-rows']||!hash_equals($pre['data_sha256'],$v['--expect-data-sha256']))throw new RuntimeException('Preflight changed');
    $old=umask(0077);$fd=fopen($v['--receipt'],'x');umask($old);if(!$fd)throw new RuntimeException('Receipt already exists');
    $write=static function(array $row)use($fd):void{
        $bytes=json_encode($row,JSON_THROW_ON_ERROR)."\n";
        if(fwrite($fd,$bytes)!==strlen($bytes)||!fflush($fd)||!fsync($fd))throw new RuntimeException('Checkpoint persistence failed');
    };
    $write(['state'=>'started','at'=>gmdate('c'),'payload'=>MP_ET_FULL_SHA256,'rows'=>$pre['row_count'],'data_sha256'=>$pre['data_sha256']]);
    $post=et_apply($pdo,$db['name'],$sql,$pre['row_count'],$pre['data_sha256'],static function(int $step,array $snapshot)use($write):void{
        $write(['state'=>'T'.$step,'at'=>gmdate('c'),'rows'=>$snapshot['row_count'],'data_sha256'=>$snapshot['data_sha256']]);
    });
    $write(['state'=>'verified','at'=>gmdate('c')]);fclose($fd);$fd=null;
    es_migration_unlock($pdo);$locked=false;waq_applier_emit(['ok'=>true]+$post);
}catch(Throwable){
    if(is_resource($fd))fclose($fd);if($locked)es_migration_unlock($pdo);
    waq_applier_fail('Terminal v2 migration refused or incomplete; retain write freeze, original backup, intent and checkpoints for operator recovery');
}
