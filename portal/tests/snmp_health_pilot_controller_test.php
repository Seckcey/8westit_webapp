<?php
/** Pure controller safety regressions: no DB, systemd, production path, config mutation, or network. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$tmp=sys_get_temp_dir().'/mp-snmp-health-controller-'.bin2hex(random_bytes(6));
mkdir($tmp.'/portal/lib',0700,true);mkdir($tmp.'/portal/config',0700,true);mkdir($tmp.'/portal/cron',0700,true);
$portal=dirname(__DIR__);
foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php']as$file)
    copy($portal.'/lib/'.$file,$tmp.'/portal/lib/'.$file);
copy($portal.'/cron/snmp_health_pilot.php',$tmp.'/portal/cron/snmp_health_pilot.php');
$key=base64_encode(str_repeat('C',32));
file_put_contents($tmp.'/portal/config/config.php',"<?php\nreturn array('network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false,'credential_master_key_b64'=>'$key'));\n");
require$tmp.'/portal/lib/snmp_health_pilot.php';define('MP_SNMP_HEALTH_PILOT_CLI_PURE_TESTS',true);
require$tmp.'/portal/cron/snmp_health_pilot.php';
$pass=0;$fail=0;
function snmp_controller_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}
function snmp_controller_throws(callable$fn):bool{try{$fn();}catch(Throwable$ignored){return true;}return false;}
function snmp_controller_error(callable$fn):string{try{$fn();}catch(Throwable$error){return$error->getMessage();}return'';}
function snmp_controller_has_mutation_call(string$source):bool
{
    $names=['rename'=>true,'file_put_contents'=>true,'fopen'=>true,'unlink'=>true,'copy'=>true,
        'chmod'=>true,'chown'=>true,'chgrp'=>true];$tokens=token_get_all($source);$count=count($tokens);
    for($i=0;$i<$count;$i++){
        $token=$tokens[$i];
        if(!is_array($token)||$token[0]!==T_STRING||!isset($names[strtolower($token[1])]))continue;
        for($next=$i+1;$next<$count;$next++){
            $candidate=$tokens[$next];
            if(is_array($candidate)&&in_array($candidate[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true))continue;
            if($candidate==='(')return true;
            break;
        }
    }
    return false;
}

$productionStyleConfig=file_get_contents($tmp.'/portal/config/config.php');
$productionStyleOn=is_string($productionStyleConfig)?snmp_health_pilot_config_transition($productionStyleConfig,false,true):null;
snmp_controller_t('controller accepts production long-array config with an exact reversible gate transition',
 is_string($productionStyleOn)&&snmp_health_pilot_config_transition($productionStyleOn,true,false)===$productionStyleConfig);

$request='stop-123-'.str_repeat('a',24);$payload=snmp_health_pilot_stop_marker_payload($request);
snmp_controller_t('stop marker path and shared deploy operation lock are fixed',
 MP_SNMP_HEALTH_PILOT_STOP_MARKER_PATH==='/srv/8west/apps/milepost/snmp-health-pilot-stop-requested'
 &&MP_SNMP_HEALTH_PILOT_OPERATION_LOCK_PATH==='/srv/8west/apps/milepost/deploy-state/.snmp-health-pilot-operation.lock');
snmp_controller_t('marker payload is canonical, owned, and rejects extra or malformed fields',
 snmp_health_pilot_stop_marker_payload_token($payload)===$request
 &&snmp_health_pilot_stop_marker_payload_token(rtrim($payload).',')===null
 &&snmp_health_pilot_stop_marker_payload_token('{"kind":"milepost-snmp-health-pilot-stop-v1","request":"bad","extra":1}')===null);
snmp_controller_t('start needs both operation-lock ownership and proven marker absence',
 snmp_health_pilot_start_gate(true,false)&&!snmp_health_pilot_start_gate(false,false)
 &&!snmp_health_pilot_start_gate(true,true));
$emptyTokenKnown=false;$emptyTokenOff=false;
snmp_controller_t('empty-token emergency writers refuse before reading or staging config',
 snmp_controller_error(static fn()=>snmp_health_pilot_config_write(true,false,'',true))==='config operation lock refused'
 &&snmp_controller_error(static fn()=>snmp_health_pilot_stop_config_kill($emptyTokenKnown,$emptyTokenOff,''))==='stop config operation lock refused');

$order=[];$fallback=snmp_health_pilot_stop_kill_paths(
 static function()use(&$order):bool{$order[]='config';throw new RuntimeException('fixture');},
 static function()use(&$order):bool{$order[]='window';return true;}
);
snmp_controller_t('a config-kill failure cannot prevent the independent window kill',
 $order===['config','window']&&!$fallback['polling_off']&&$fallback['active_window_removed']
 &&$fallback['failures']===['polling_gate']);

$units=[];
$absentUnits=static function(array $command)use(&$units):array{
 $units[]=$command[2];return ['exit'=>0,'stdout'=>"LoadState=not-found\nActiveState=inactive\n"];
};
snmp_controller_t('ongoing start requires both old auto-stop units to be absent',
 snmp_health_monitoring_autostop_absent($absentUnits)
 &&$units===[MP_SNMP_HEALTH_PILOT_TIMER,MP_SNMP_HEALTH_PILOT_SERVICE]
 &&!snmp_health_monitoring_autostop_absent(static fn(array $command):array=>['exit'=>0,'stdout'=>
   ($command[2]===MP_SNMP_HEALTH_PILOT_TIMER?"LoadState=not-found\n":"LoadState=loaded\n")."ActiveState=inactive\n"])
 &&snmp_controller_throws(static fn()=>snmp_health_monitoring_autostop_absent(
   static fn(array $command):array=>['exit'=>1,'stdout'=>''])));

snmp_controller_t('config reader uses the dedicated runtime group without a shared-frontend fallback',
 MP_SNMP_HEALTH_PILOT_CONFIG_GROUP==='eightwest-milepost');
$identity=['uid'=>1001,'gid'=>1601];
$configDir=['dev'=>1,'ino'=>2,'uid'=>1001,'gid'=>1601,'mode'=>0040750];
$configFile=['dev'=>1,'ino'=>3,'uid'=>1001,'gid'=>1601,'mode'=>0100640,'nlink'=>1,'size'=>9,'mtime'=>10,'ctime'=>11];
snmp_controller_t('config metadata accepts only the reviewed deployment identity and exact modes',
 snmp_health_pilot_config_directory_exact($configDir,$identity)
 &&!snmp_health_pilot_config_directory_exact(array_replace($configDir,['uid'=>0]),$identity)
 &&!snmp_health_pilot_config_directory_exact(array_replace($configDir,['gid'=>33]),$identity)
 &&!snmp_health_pilot_config_directory_exact(array_replace($configDir,['mode'=>0040755]),$identity)
 &&snmp_health_pilot_config_file_exact($configFile,$identity)
 &&!snmp_health_pilot_config_file_exact(array_replace($configFile,['uid'=>0]),$identity)
 &&!snmp_health_pilot_config_file_exact(array_replace($configFile,['gid'=>33]),$identity)
 &&!snmp_health_pilot_config_file_exact(array_replace($configFile,['mode'=>0100600]),$identity)
 &&!snmp_health_pilot_config_file_exact(array_replace($configFile,['nlink'=>2]),$identity));
$snapshot=['dir_dev'=>1,'dir_ino'=>2,'dir_uid'=>1001,'dir_gid'=>33,'dir_mode'=>0750,
 'dev'=>1,'ino'=>3,'uid'=>1001,'gid'=>33,'mode'=>0640,'nlink'=>1,'size'=>9,'mtime'=>10,'ctime'=>11,
 'sha256'=>str_repeat('b',64),'source'=>'private'];
snmp_controller_t('config CAS binds directory, inode, metadata, link count, size, and content hash',
 snmp_health_pilot_config_snapshot_matches($snapshot,$snapshot)
 &&!snmp_health_pilot_config_snapshot_matches($snapshot,array_replace($snapshot,['ino'=>4]))
 &&!snmp_health_pilot_config_snapshot_matches($snapshot,array_replace($snapshot,['dir_ino'=>4]))
 &&!snmp_health_pilot_config_snapshot_matches($snapshot,array_replace($snapshot,['nlink'=>2]))
 &&!snmp_health_pilot_config_snapshot_matches($snapshot,array_replace($snapshot,['sha256'=>str_repeat('c',64)]))
 &&!snmp_health_pilot_config_snapshot_matches($snapshot,array_replace($snapshot,['acl'=>'user:65534:r--'])));

$syncLog=[];
snmp_health_pilot_directory_sync($tmp,static function(string$directory)use(&$syncLog):bool{$syncLog[]=$directory;return true;});
snmp_controller_t('namespace durability requires a successful exact-directory fsync',
 $syncLog===[$tmp]
 &&snmp_controller_throws(static fn()=>snmp_health_pilot_directory_sync($tmp,static fn(string$directory):bool=>false)));

$fixtureOperationToken='fixture-'.'operation-token';
$finalizeOrder=[];$finalizeToken=$fixtureOperationToken;
snmp_health_pilot_start_finalize($finalizeToken,['ok'=>true],
 static function(string$token)use(&$finalizeOrder):void{$finalizeOrder[]='release';},
 static function(array$receipt)use(&$finalizeOrder):void{$finalizeOrder[]='receipt';});
$failedFinalizeOrder=[];$failedFinalizeToken=$fixtureOperationToken;
$releaseRefusal=snmp_controller_throws(static function()use(&$failedFinalizeOrder,&$failedFinalizeToken):void{
 snmp_health_pilot_start_finalize($failedFinalizeToken,['ok'=>true],
  static function(string$token)use(&$failedFinalizeOrder):void{$failedFinalizeOrder[]='release';throw new RuntimeException('fixture');},
  static function(array$receipt)use(&$failedFinalizeOrder):void{$failedFinalizeOrder[]='receipt';});
});
snmp_controller_t('successful receipt follows verified operation-lock release and release refusal writes nothing',
 $finalizeOrder===['release','receipt']&&$finalizeToken===''&&$releaseRefusal
 &&$failedFinalizeOrder===['release']&&$failedFinalizeToken===$fixtureOperationToken);

$cron=file_get_contents($portal.'/cron/snmp_health_pilot.php');$stopLib=file_get_contents($portal.'/lib/snmp_health_pilot_stop.php');
$configMutationFiles=[];
foreach(['cron','lib','public']as$productionDirectory){
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($portal.'/'.$productionDirectory,
        FilesystemIterator::SKIP_DOTS));
    foreach($iterator as$file){
        if(!$file->isFile()||strtolower($file->getExtension())!=='php')continue;
        $source=file_get_contents($file->getPathname());
        if(is_string($source)&&str_contains($source,'config.php')&&snmp_controller_has_mutation_call($source))
            $configMutationFiles[]=str_replace('\\','/',substr($file->getPathname(),strlen($portal)+1));
    }
}
sort($configMutationFiles,SORT_STRING);
snmp_controller_t('production config mutation surface remains closed to the reviewed pilot controller',
 $configMutationFiles===['cron/snmp_health_pilot.php']);
$configFn=substr($cron,strpos($cron,'function snmp_health_pilot_config_write'),
 strpos($cron,'function snmp_health_pilot_schema_check')-strpos($cron,'function snmp_health_pilot_config_write'));
$jsonFn=substr($cron,strpos($cron,'function snmp_health_pilot_fixed_json_write'),
 strpos($cron,'function snmp_health_pilot_state_remove')-strpos($cron,'function snmp_health_pilot_fixed_json_write'));
$removeFn=substr($cron,strpos($cron,'function snmp_health_pilot_state_remove'),
 strpos($cron,'function snmp_health_pilot_receipt')-strpos($cron,'function snmp_health_pilot_state_remove'));
$stopWindowFn=substr($cron,strpos($cron,'$removeFailed=false;'),
 strpos($cron,'return false;',strpos($cron,'$removeFailed=false;'))-strpos($cron,'$removeFailed=false;')+strlen('return false;'));
$stopConfigFn=substr($cron,strpos($cron,'function snmp_health_pilot_stop_config_kill'),
 strpos($cron,'function snmp_health_pilot_start_gate')-strpos($cron,'function snmp_health_pilot_stop_config_kill'));
snmp_controller_t('secret-bearing config staging is 0600 before bytes and CAS precedes publication',
 strpos($configFn,'@chmod($tmp,0600)')<strpos($configFn,'fwrite($handle,$updated)')
 &&strpos($configFn,'fwrite($handle,$updated)')<strpos($configFn,'config publish metadata refused')
 &&strpos($configFn,'$current=snmp_health_pilot_config_snapshot()')<strpos($configFn,'@rename($tmp,$path)'));
snmp_controller_t('state and config namespace publication and state removal require parent-directory fsync',
 strpos($jsonFn,'@rename($tmp,$path)')<strpos($jsonFn,'snmp_health_pilot_directory_sync(dirname($path))')
 &&strpos($configFn,'@rename($tmp,$path)')<strpos($configFn,'snmp_health_pilot_directory_sync(dirname($path))')
 &&strpos($removeFn,'snmp_health_pilot_directory_sync(dirname($path))')<strpos($removeFn,'return;')
 &&strrpos($removeFn,'@unlink($path)')<strrpos($removeFn,'snmp_health_pilot_directory_sync(dirname($path))')
 &&strpos($stopWindowFn,'if($removeFailed)throw')<strpos($stopWindowFn,'return true;'));
$verifiedOff=strpos($stopConfigFn,"if(!\$writeFailed&&\$after['polling_enabled']['value']===false){");
snmp_controller_t('a no-op retry syncs the config namespace and a sync failure cannot report polling killed',
 $verifiedOff!==false
 &&strpos($stopConfigFn,'snmp_health_pilot_directory_sync(dirname(MP_SNMP_HEALTH_PILOT_CONFIG))',$verifiedOff)
    <strpos($stopConfigFn,'return true;',$verifiedOff)
 &&strpos($stopConfigFn,"if(\$writeFailed)throw new RuntimeException('stop config publish refused');")!==false);
snmp_controller_t('every config writer requires a nonempty owned operation lock, including emergency kill',
 strpos($configFn,"if(\$operationToken===''||!snmp_health_pilot_operation_lock_owned(\$operationToken))")!==false
 &&strpos($stopConfigFn,"if(\$operationToken===''||!snmp_health_pilot_operation_lock_owned(\$operationToken))")!==false
 &&substr_count($configFn,'!snmp_health_pilot_operation_lock_owned($operationToken)')===4 // polling, discovery and extra writers, shared publish
 &&strpos($configFn,'function snmp_health_pilot_config_write_discovery')<strpos($configFn,"if(\$operationToken===''||!snmp_health_pilot_operation_lock_owned(\$operationToken))",strpos($configFn,'function snmp_health_pilot_config_write_discovery'))
 &&strpos($configFn,'function snmp_health_pilot_config_write_extra')<strpos($configFn,"if(\$operationToken===''||!snmp_health_pilot_operation_lock_owned(\$operationToken))",strpos($configFn,'function snmp_health_pilot_config_write_extra'))
 &&substr_count($stopConfigFn,'!snmp_health_pilot_operation_lock_owned($operationToken)')===2
 &&strrpos($configFn,'!snmp_health_pilot_operation_lock_owned($operationToken)')
    <strpos($configFn,'$current=snmp_health_pilot_config_snapshot()')
 &&strrpos($stopConfigFn,'!snmp_health_pilot_operation_lock_owned($operationToken)')
    <strrpos($stopConfigFn,"throw new RuntimeException('stop config verification refused')")
 &&strpos($configFn,"(!\$killOnly||\$operationToken!=='')")===false
 &&strpos($stopConfigFn,"\$operationToken!==''&&!snmp_health_pilot_operation_lock_owned")===false);
snmp_controller_t('all unpublished controller staging files are unconditionally removed',
 substr_count($configFn,'if(!$published)@unlink($tmp)')===1
 &&substr_count($jsonFn,'if(!$published)@unlink($tmp)')===1);
$markerCreate=substr($stopLib,strpos($stopLib,'function snmp_health_pilot_stop_marker_create'),
 strpos($stopLib,'function snmp_health_pilot_stop_marker_remove')-strpos($stopLib,'function snmp_health_pilot_stop_marker_create'));
$markerRemove=substr($stopLib,strpos($stopLib,'function snmp_health_pilot_stop_marker_remove'),
 strpos($stopLib,'function snmp_health_pilot_operation_parent_identity')-strpos($stopLib,'function snmp_health_pilot_stop_marker_remove'));
$markerNew=substr($markerCreate,strpos($markerCreate,"\$token='stop-'"));
$lockRelease=substr($stopLib,strpos($stopLib,'function snmp_health_pilot_operation_lock_release'));
snmp_controller_t('a valid existing marker is durably adopted instead of replaced',
 substr_count($markerCreate,"snmp_health_pilot_directory_sync(dirname(\$path));return\$existing['request'];")===2);
snmp_controller_t('stop-marker creation durably commits its entry and payload, and removal commits its unlink',
 substr_count($markerNew,'snmp_health_pilot_directory_sync(dirname($path))')===3
 &&strpos($markerNew,'snmp_health_pilot_directory_sync(dirname($path))')<strpos($markerNew,'fwrite($handle,$payload)')
 &&strpos($markerNew,'fsync($handle)')<strrpos($markerNew,'snmp_health_pilot_directory_sync(dirname($path))')
 &&strpos($markerRemove,'@unlink($path)')<strpos($markerRemove,'snmp_health_pilot_directory_sync(dirname($path))'));
snmp_controller_t('verified operation-lock release commits the parent namespace before reporting absence',
 strpos($lockRelease,'@rmdir($path)')<strpos($lockRelease,'snmp_health_pilot_directory_sync(dirname($path))')
 &&strpos($lockRelease,'snmp_health_pilot_directory_sync(dirname($path))')<strpos($lockRelease,'operation lock release verification failed'));

$catchStart=strpos($cron,'}catch(InvalidArgumentException$e)');
$catch=substr($cron,$catchStart,strpos($cron,'if($lock&&isset($pdo))',$catchStart)-$catchStart);
$startFailureMarker=strpos($catch,'if($stateCreationStarted)');
$mainStart=strpos($cron,'$parsed=snmp_health_pilot_cli_parse');
$earlyMarker=strpos($cron,"snmp_health_pilot_stop_marker_create();",$mainStart);
$configSnapshot=strpos($cron,'$bootstrapConfigSnapshot=snmp_health_pilot_config_snapshot();',$mainStart);
$libraryLoad=strpos($cron,"require_once __DIR__.'/../lib/snmp_health_pilot.php';",$mainStart);
snmp_controller_t('stop marker precedes config/bootstrap and bootstrap executes only exact reviewed metadata',
 $earlyMarker!==false&&$earlyMarker<$configSnapshot&&$configSnapshot<$libraryLoad
 &&strpos($cron,'snmp_health_pilot_config_snapshot_matches($bootstrapConfigSnapshot,$bootstrapConfigConfirmed)',$libraryLoad)!==false
 &&strpos($cron,'snmp_health_pilot_config_snapshot_matches($bootstrapConfigConfirmed,$lockedConfigSnapshot)',$libraryLoad)!==false);
snmp_controller_t('start failure retains the stop marker before every compensation path',
 $startFailureMarker!==false
 &&strpos($catch,'snmp_health_pilot_stop_marker_create()',$startFailureMarker)<strpos($catch,'if($configAttempted)',$startFailureMarker)
 &&strpos($catch,'snmp_health_pilot_stop_marker_create()',$startFailureMarker)<strpos($catch,'snmp_health_pilot_db_stop',$startFailureMarker)
 &&strpos($catch,'snmp_health_pilot_stop_marker_create()',$startFailureMarker)<strpos($catch,'snmp_health_pilot_timer_disarm',$startFailureMarker)
 &&strpos($catch,'snmp_health_pilot_stop_marker_create()',$startFailureMarker)<strpos($catch,'snmp_health_pilot_state_remove',$startFailureMarker)
 &&strpos($catch,'snmp_health_pilot_stop_marker_remove',$startFailureMarker)===false);
snmp_controller_t('post-release start compensation reacquires lock ownership before DB timer or state cleanup',
 strpos($catch,'snmp_health_pilot_operation_lock_acquire(30000)',$startFailureMarker)!==false
 &&strpos($catch,"(\$compensationMarkerToken!==''||\$configAttempted)",$startFailureMarker)!==false
 &&strpos($catch,'snmp_health_pilot_operation_lock_acquire(30000)',$startFailureMarker)<strpos($catch,'snmp_health_pilot_db_stop',$startFailureMarker)
 &&strpos($catch,'$compensationOwned&&$timerAttempted',$startFailureMarker)!==false
 &&strpos($catch,'$compensationOwned&&$stateCreationStarted',$startFailureMarker)!==false);
snmp_controller_t('start compensation never changes config after lock reacquisition fails',
 strpos($catch,'if($configAttempted)',$startFailureMarker)!==false
 &&strpos($catch,'snmp_health_pilot_stop_config_kill($ignoredKnown,$ignoredOff,$operationToken)',$startFailureMarker)!==false
 &&strpos($catch,'snmp_health_pilot_config_write(true,false',$startFailureMarker)===false
 &&strpos($catch,"\$compensationOwned?\$operationToken:''",$startFailureMarker)===false
 &&strpos($catch,'snmp_health_pilot_stop_config_kill($ignoredKnown,$ignoredOff)',$startFailureMarker)===false);
snmp_controller_t('ongoing compensation after lock release verifies the same admission before killing config',
 strpos($catch,"\$compensationAllowed=(\$pending['admission_id']??null)===\$state['admission_id'];")
    <strpos($catch,'if($compensationAllowed)$compensationMarkerToken=snmp_health_pilot_stop_marker_create();')
 &&str_contains($catch,'if($compensationAllowed)snmp_health_pilot_stop_config_kill('));
$stopFlowStart=strpos($cron,"if(\$parsed['mode']==='stop'){");
$stopFlow=substr($cron,$stopFlowStart,strpos($cron,'snmp_health_pilot_emit($receipt',$stopFlowStart)-$stopFlowStart);
$operationAcquireAt=strpos($stopFlow,'snmp_health_pilot_operation_lock_acquire(30000)');
$immediateConfigKillAt=strpos($stopFlow,'snmp_health_pilot_stop_config_kill($otherGatesKnown,$otherGatesOff,$operationToken)');
snmp_controller_t('emergency stop publishes STOP before waiting, then owns the lock before config kill',
 $operationAcquireAt!==false&&$immediateConfigKillAt!==false&&$operationAcquireAt<$immediateConfigKillAt
 &&strpos($stopFlow,'snmp_health_pilot_stop_config_kill($otherGatesKnown,$otherGatesOff);')===false);
/* Stop's database part is one library call; the order inside it is pinned on the library source. */
$dbStopAt=strpos($stopFlow,'snmp_health_pilot_stop_database($pdo,$spec,$existing,$stateScopeMatched,$stopRequestToken,$operationToken,$stopped);');
$databaseStoppedAt=$dbStopAt===false?false:strpos($stopFlow,'$databaseStopped=true;',$dbStopAt);
$dbUnlockAt=$databaseStoppedAt===false?false:strpos($stopFlow,'snmp_health_pilot_unlock($pdo)',$databaseStoppedAt);
$timerCleanupAt=$dbUnlockAt===false?false:strpos($stopFlow,'snmp_health_pilot_timer_disarm',$dbUnlockAt);
$markerClearAt=$timerCleanupAt===false?false:strpos($stopFlow,'snmp_health_pilot_stop_marker_remove',$timerCleanupAt);
$controllerLib=str_replace("\r\n","\n",(string)file_get_contents(dirname(__DIR__).'/lib/snmp_discovery_controller.php'));
$stopDbFnAt=strpos($controllerLib,'function snmp_health_pilot_stop_database(');
$stopDbBody=$stopDbFnAt===false?'':substr($controllerLib,$stopDbFnAt,(int)strpos($controllerLib,"\n}\n",$stopDbFnAt)-$stopDbFnAt);
$libDbStopAt=strpos($stopDbBody,'$stopped=snmp_health_pilot_db_stop(');
$libTenantsAt=$libDbStopAt===false?false:strpos($stopDbBody,'snmp_health_pilot_tenant_ids($pdo)',$libDbStopAt);
$libCancelAt=$libTenantsAt===false?false:strpos($stopDbBody,'snmp_credential_tests_emergency_cancel(',$libTenantsAt);
$libScansAt=$libCancelAt===false?false:strpos($stopDbBody,'snmp_discovery_quiet_all_scans(',$libCancelAt);
snmp_controller_t('stop cancels every tenant credential test, then every client\'s scans, before DB unlock timer cleanup or marker removal',
 strpos($cron,"require_once __DIR__.'/../lib/snmp_client_secrets.php';")!==false
 &&$dbStopAt!==false&&$databaseStoppedAt!==false&&$dbUnlockAt!==false&&$timerCleanupAt!==false&&$markerClearAt!==false
 &&$dbStopAt<$databaseStoppedAt&&$databaseStoppedAt<$dbUnlockAt&&$dbUnlockAt<$timerCleanupAt&&$timerCleanupAt<$markerClearAt
 &&$libDbStopAt!==false&&$libTenantsAt!==false&&$libCancelAt!==false&&$libScansAt!==false
 &&substr_count($stopDbBody,'snmp_discovery_quiet_all_scans(')===1&&strpos($stopFlow,'snmp_discovery_quiet_all_scans(')===false);
$retireAt=strpos($stopFlow,'snmp_health_monitoring_retire($existing,$gid,$operationToken,$stopRequestToken)');
$retiredCleanupAt=strpos($stopFlow,'if($retiredAdmission&&$failures===[])');
snmp_controller_t('ongoing Stop retires the admission before DB cleanup and keeps scope until successful cleanup',
 $retireAt!==false&&$retiredCleanupAt!==false&&$retireAt<$dbStopAt
 &&$timerCleanupAt<$retiredCleanupAt&&$retiredCleanupAt<$markerClearAt);
snmp_controller_t('credential-test cancellation failure leaves database stop incomplete and retains STOP',
 substr_count($stopFlow,'$databaseStopped=true;')===1
 &&strpos($stopFlow,"catch(Throwable\$ignored){\$failures[]='database_cleanup';}",$dbStopAt)!==false
 &&strpos($stopFlow,"if(\$failures===[]&&snmp_health_pilot_operation_lock_owned",$databaseStoppedAt)!==false);
snmp_controller_t('every controller catch forces a failed receipt before classifying the error',
 substr_count($catch,"\$receipt['ok']=false;")===2
 &&strpos($catch,"\$receipt['ok']=false;\$receipt['error']='pilot_refused';")!==false);
snmp_controller_t('timer verification accepts only the exact canonical ExecStart argv',
 snmp_health_pilot_execstart_exact(
  "LoadState=loaded\nTransient=yes\nType=oneshot\nExecStart={ path=/usr/bin/php ; argv[]=/usr/bin/php /fixed/stop.php stop --tenant-id=1 ; ignore_errors=no ; }\n",
  ['/usr/bin/php','/fixed/stop.php','stop','--tenant-id=1'])
 &&!snmp_health_pilot_execstart_exact(
  "ExecStart={ path=/usr/bin/php ; argv[]=/usr/bin/php /fixed/stop.php stop --tenant-id=1 --extra ; ignore_errors=no ; }\n",
  ['/usr/bin/php','/fixed/stop.php','stop','--tenant-id=1']));

$automaticLog=[];$automaticState='active';
$automaticRunner=static function(array$command)use(&$automaticLog,&$automaticState):array{
 $automaticLog[]=$command;
 if($command[1]==='show'){
  if($command[2]!==MP_SNMP_HEALTH_PILOT_TIMER)throw new RuntimeException('automatic stop inspected its own service');
  return['exit'=>0,'stdout'=>"LoadState=loaded\nActiveState=$automaticState\n",'stderr'=>''];
 }
 if($command[1]==='stop'&&$command[2]===MP_SNMP_HEALTH_PILOT_TIMER){$automaticState='inactive';return['exit'=>0,'stdout'=>'','stderr'=>''];}
 throw new RuntimeException('unexpected automatic command');
};
snmp_health_pilot_timer_disarm(true,$automaticRunner);
snmp_controller_t('automatic cleanup verifies the timer without inspecting or stopping its own service',
 $automaticState==='inactive'&&count(array_filter($automaticLog,static fn(array$c):bool=>in_array(MP_SNMP_HEALTH_PILOT_SERVICE,$c,true)))===0);

$manualState=[MP_SNMP_HEALTH_PILOT_TIMER=>'active',MP_SNMP_HEALTH_PILOT_SERVICE=>'active'];$manualLog=[];
$manualRunner=static function(array$command)use(&$manualState,&$manualLog):array{
 $manualLog[]=$command;
 if($command[1]==='show')return['exit'=>0,'stdout'=>"LoadState=loaded\nActiveState=".$manualState[$command[2]]."\n",'stderr'=>''];
 if($command[1]==='stop'){$manualState[$command[2]]='inactive';return['exit'=>0,'stdout'=>'','stderr'=>''];}
 if($command[1]==='reset-failed')return['exit'=>0,'stdout'=>'','stderr'=>''];
 throw new RuntimeException('unexpected manual command');
};
snmp_health_pilot_timer_disarm(false,$manualRunner);
snmp_controller_t('manual cleanup checks process results and verifies timer plus service inactive',
 $manualState[MP_SNMP_HEALTH_PILOT_TIMER]==='inactive'&&$manualState[MP_SNMP_HEALTH_PILOT_SERVICE]==='inactive'
 &&count(array_filter($manualLog,static fn(array$c):bool=>($c[1]??'')==='reset-failed'))===1);

$failedRunner=static function(array$command):array{
 if($command[1]==='show')return['exit'=>0,'stdout'=>"LoadState=loaded\nActiveState=active\n",'stderr'=>''];
 return['exit'=>1,'stdout'=>'','stderr'=>''];
};
snmp_controller_t('timer cleanup refuses a failed systemctl stop result',
 snmp_controller_throws(static fn()=>snmp_health_pilot_timer_disarm(true,$failedRunner)));

/* Stop closes scanning with health: its config step turns a true discovery literal off, and its DB
   step quiets the admission's opted-in profiles without touching their consent. */
$stopDbStart=strpos($stopDbBody,'$stopped=snmp_health_pilot_db_stop($pdo,$spec,$stateScopeMatched);');
snmp_controller_t('Stop turns the discovery literal off and quiets opted-in profiles, leaving consent alone',
 strpos($stopConfigFn,"if(\$literals['discovery_enabled']['value']===true){")!==false
 &&strpos($stopConfigFn,'snmp_health_pilot_config_write_discovery(true,false,$operationToken)')!==false
 &&strpos($stopConfigFn,'snmp_health_pilot_config_write_discovery(true,false,$operationToken)')<strpos($stopConfigFn,'$afterSnapshot=snmp_health_pilot_config_snapshot()')
 &&$stopDbStart!==false&&strpos($stopDbBody,'snmp_discovery_stop_cleanup($pdo,$spec[\'tenant_id\'],$spec[\'client_id\'],$scanProfiles,$existing)',$stopDbStart)!==false
 &&strpos($cron,'snmp_discovery_consent_revoke')===false&&strpos($stopDbBody,'snmp_discovery_consent_revoke')===false);
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item)
 {$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());}rmdir($tmp);
echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
