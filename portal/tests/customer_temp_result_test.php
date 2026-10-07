<?php
/** A successful process is insufficient: require a single exact fresh document. */
declare(strict_types=1);
require_once __DIR__.'/../lib/suite_revocation.php';
require_once __DIR__.'/../lib/customer_device_recipes.php';
function temp_result_check(bool $ok,string $label):void {
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
$tempNow=time();
$tempPreview=['version'=>1,'kind'=>'temp_preview','observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$tempNow),
    'cutoff'=>gmdate('Y-m-d\TH:i:s\Z',$tempNow-7*86400),'manifest_sha256'=>str_repeat('a',64),
    'eligible_files'=>1,'eligible_bytes'=>9,'bounded'=>false];
$tempJob=['status'=>'done','exit_code'=>0,'picked_at'=>gmdate('Y-m-d H:i:s',$tempNow),'output'=>json_encode($tempPreview)];
temp_result_check(mp_co_temp_result($tempJob,$tempNow,'temp_preview')===$tempPreview,'exact preview accepted');
$tempJson=$tempJob['output'];
foreach([
    'progress before'=>"#< CLIXML\r\n<Objs><Obj S=\"progress\"/></Objs>\r\n".$tempJson,
    'progress after'=>$tempJson."\r\n#< CLIXML\r\n<Objs><Obj S=\"progress\"/></Objs>",
    'error accompanying JSON'=>$tempJson."\nerror",
    'warning accompanying JSON'=>"WARNING: warning\n".$tempJson,
    'duplicate result'=>$tempJson."\n".$tempJson,
    'truncated result'=>substr($tempJson,0,-1),
    'oversized result'=>$tempJson.str_repeat(' ',2049),
    'unknown field'=>json_encode($tempPreview+['unexpected'=>'value']),
    'wrong kind'=>json_encode(array_replace($tempPreview,['kind'=>'temp_cleanup'])),
    'wrong numeric type'=>json_encode(array_replace($tempPreview,['eligible_files'=>'1'])),
    'invalid manifest'=>json_encode(array_replace($tempPreview,['manifest_sha256'=>'invalid'])),
    'file bound'=>json_encode(array_replace($tempPreview,['eligible_files'=>201])),
    'byte bound'=>json_encode(array_replace($tempPreview,['eligible_bytes'=>268435457])),
] as $label=>$output)temp_result_check(mp_co_temp_result(array_replace($tempJob,['output'=>$output]),$tempNow,'temp_preview')===null,'preview rejects '.$label);
foreach([['status'=>'error'],['status'=>'running'],['exit_code'=>1],['exit_code'=>null],['picked_at'=>gmdate('Y-m-d H:i:s',$tempNow+31)]] as $change)
    temp_result_check(mp_co_temp_result(array_replace($tempJob,$change),$tempNow,'temp_preview')===null,'execution or delivery mismatch refused');
temp_result_check(mp_co_temp_result($tempJob,$tempNow+301,'temp_preview')===null,'stale preview never revived');
temp_result_check(mp_co_temp_result($tempJob,$tempNow-31,'temp_preview')===null,'future preview refused');
$tempCleanup=['version'=>1,'kind'=>'temp_cleanup','observed_at'=>$tempPreview['observed_at'],
    'manifest_sha256'=>$tempPreview['manifest_sha256'],'deleted_files'=>1,'deleted_bytes'=>9,'skipped_files'=>0];
temp_result_check(mp_co_temp_result(array_replace($tempJob,['output'=>json_encode($tempCleanup)]),$tempNow,'temp_cleanup')===$tempCleanup,'exact cleanup accepted');
temp_result_check(mp_co_temp_result(array_replace($tempJob,['output'=>json_encode($tempCleanup)."\nwarning"]),$tempNow,'temp_cleanup')===null,'mixed cleanup output refused');
$tempNative=getenv('MILEPOST_TEST_TEMP_WIRE_DIR');
if(is_string($tempNative)&&$tempNative!=='')foreach(['before'=>false,'after'=>true,'warning'=>false,'error'=>false,'cleanup'=>true,'failed_cleanup'=>false] as $name=>$accept){
    $wire=json_decode(file_get_contents($tempNative.'/'.$name.'.json'),true,8,JSON_THROW_ON_ERROR);
    $kind=str_contains($name,'cleanup')?'temp_cleanup':'temp_preview';
    temp_result_check((mp_co_temp_result($wire,time(),$kind)!==null)===$accept,'actual Windows '.$name.' parser outcome');
}
