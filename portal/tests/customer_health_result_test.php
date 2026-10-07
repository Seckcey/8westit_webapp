<?php
/** Keep the result boundary closed; progress is suppressed by the recipe, never stripped here. */
declare(strict_types=1);
require_once __DIR__.'/../lib/suite_revocation.php';
require_once __DIR__.'/../lib/customer_device_recipes.php';
const CUSTOMER_HEALTH_PROGRESS_SHA256='47012566a35fb65a9547fd00ee5d9d52c0a41abc80b08dad7db280a6a0de3345';
require_once __DIR__.'/customer_temp_result_test.php';
function health_check(bool $ok,string $message):void {
    if(!$ok)throw new RuntimeException($message);
    echo "PASS $message\n";
}
$wire=base64_decode(trim(file_get_contents(__DIR__.'/fixtures/customer_health_progress_wire.b64')),true);
health_check(is_string($wire)&&strlen($wire)===1040&&hash('sha256',$wire)===CUSTOMER_HEALTH_PROGRESS_SHA256,'captured first-use progress wire retains its exact 1040 bytes and hash');
$lines=explode("\r\n",$wire);
$probe=json_decode($lines[1],true,4,JSON_THROW_ON_ERROR);
$observed=strtotime($probe['observed_at']);$now=$observed+6;
$job=['status'=>'done','exit_code'=>0,'picked_at'=>gmdate('Y-m-d H:i:s',$observed+5),'output'=>$wire];
health_check(mp_co_probe_result($job,$now)===null,'exit-zero captured CLIXML output remains invalid');
$plain=array_replace($job,['output'=>$lines[1]]);
health_check(mp_co_probe_result($plain,$now)===$probe,'the exact version-two JSON measurements satisfy the existing contract');
health_check(mp_co_probe_result($plain,$observed+301)===null,'historical measurements cannot become fresh success');
health_check(mp_co_probe_result(array_replace($plain,['picked_at'=>gmdate('Y-m-d H:i:s',$observed+31)]),$now)===null,'an observation before this delivery window is refused');
health_check(mp_co_probe_result($plain,$observed-31)===null,'a future observation is refused');

$xml=$lines[2];$json=$lines[1];
foreach([
    'progress before JSON'=>"#< CLIXML\r\n$xml\r\n$json\r\n",
    'progress after JSON'=>"$json\r\n#< CLIXML\r\n$xml\r\n",
    'error CLIXML'=>$json."\r\n#< CLIXML\r\n<Objs><S S=\"Error\">failed</S></Objs>\r\n",
    'truncated progress'=>$json."\r\n#< CLIXML\r\n<Objs>",
    'duplicate document'=>$json."\r\n".$json,
    'prefix error'=>"failed\r\n".$json,
    'suffix error'=>$json."\r\nfailed",
    'truncated JSON'=>substr($json,0,-1),
    'oversized output'=>$json.str_repeat(' ',2049-strlen($json)),
    'extra fields'=>json_encode($probe+['private'=>'unexpected']),
    'wrong numeric type'=>json_encode(array_replace($probe,['memory_used_percent'=>'79'])),
    'out of range'=>json_encode(array_replace($probe,['memory_available_bytes'=>$probe['memory_total_bytes']+1])),
    'wrong version'=>json_encode(array_replace($probe,['version'=>3])),
] as $kind=>$output)health_check(mp_co_probe_result(array_replace($job,['output'=>$output]),$now)===null,'rejects '.$kind);
foreach([['status'=>'error'],['status'=>'running'],['exit_code'=>1],['exit_code'=>null]] as $change)
    health_check(mp_co_probe_result(array_replace($plain,$change),$now)===null,'unsuccessful execution cannot expose valid-looking JSON');
foreach(['spooler_verify','temp_verify'] as $kind)
    health_check(mp_co_recipe($kind)['script']===mp_co_recipe('health')['script'],$kind.' uses the same reviewed wire-safe health recipe');

// Optional local cross-runtime proof consumes actual JobRunner output from the Windows test.
$native=getenv('MILEPOST_TEST_HEALTH_WIRE_DIR');
if(is_string($native)&&$native!==''){
    foreach(['before'=>false,'after'=>true,'failed'=>false,'error'=>false] as $name=>$accept){
        $captured=json_decode(file_get_contents($native.'/'.$name.'.json'),true,8,JSON_THROW_ON_ERROR);
        health_check((mp_co_probe_result($captured,time())!==null)===$accept,'actual Windows '.$name.' output has the expected parser outcome');
    }
}
