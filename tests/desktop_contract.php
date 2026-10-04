<?php
declare(strict_types=1);
require_once __DIR__.'/../portal/lib/desktop_contract.php';
$checks=0;
function check(bool $ok,string $label):void{global $checks;$checks++;if(!$ok)throw new RuntimeException($label);}
function refuses(callable $call,string $reason):void{try{$call();}catch(DesktopRefused $e){check($e->reason===$reason,$reason);return;}throw new RuntimeException('accepted '.$reason);}
$id=static fn(string $c)=>str_repeat($c,32);
$action=['contract'=>MP_DESKTOP_CONTRACT,'action_id'=>$id('f'),'session_id'=>$id('a'),'task_id'=>$id('b'),'epoch'=>$id('d'),
    'observation_id'=>$id('e'),'expires_at'=>1800000020,'kind'=>'click','window'=>'123','process_id'=>45,
    'x'=>20,'y'=>30,'amount'=>0,'text'=>'é💻','key'=>null,'url'=>null,'effect'=>'Open the help navigation'];
check(desktop_action_fingerprint($action)==='ea3b7b1d2d4c7b1a94bfa3ab74419cb25a89471ab48b17f6b6e45685facc8268','native Unicode fingerprint');
foreach(['action_id','epoch','observation_id','effect','expires_at','x'] as $field){$copy=$action;$copy[$field]=is_int($copy[$field])?$copy[$field]+1:$copy[$field].'x';check(desktop_action_fingerprint($copy)!==desktop_action_fingerprint($action),'binding '.$field);}
foreach([$id('a')."\n",strtoupper($id('a')),'',null,42] as $value)check(!desktop_id($value),'strict id');
$tool=['kind'=>'click','observation_id'=>$id('e'),'x'=>20,'y'=>30,'amount'=>null,'text'=>null,'key'=>null,'url'=>null,'effect'=>'Open help'];
check(desktop_tool_action($tool)['amount']===0,'nullable numeric conversion');
refuses(fn()=>desktop_tool_action($tool+['tenant_id'=>7]),'invalid_action');
refuses(fn()=>desktop_tool_action(array_replace($tool,['text'=>'hidden'])),'invalid_action');
refuses(fn()=>desktop_tool_action(array_replace($tool,['x'=>'20'])),'invalid_action');
refuses(fn()=>desktop_tool_action(array_replace($tool,['x'=>-1])),'outside_target');
foreach(['http://example.com','https://localhost','https://127.0.0.1','https://user@example.com','javascript:alert(1)','https://example.com:444','https://example.com\\@evil.test'] as $url)
    check(desktop_origin($url)===null,'origin refused');
refuses(fn()=>desktop_origins(['https://example.com/']),'invalid_origins');
refuses(fn()=>desktop_origins(['https://example.com','https://example.com']),'invalid_origins');
check(desktop_origins(['https://example.com'])===['https://example.com'],'canonical origins');
$obs=['observation_id'=>$id('e'),'observed_at'=>1800000000,'window'=>'123','process_id'=>45,'application'=>'notepad',
    'left'=>0,'top'=>0,'width'=>100,'height'=>100,'dpi'=>96,'browser_origin'=>null,'sensitive'=>false,
    'available'=>false,'reason'=>'sensitive_input','elements'=>[],'image_png'=>null];
check(desktop_observation($obs,1800000000)===$obs,'honest unavailable observation');
refuses(fn()=>desktop_observation(array_replace($obs,['image_png'=>'anything']),1800000000),'invalid_observation');
refuses(fn()=>desktop_observation(array_replace($obs,['observed_at'=>1799999900]),1800000000),'invalid_observation');
refuses(fn()=>desktop_observation(array_replace($obs,['available'=>true,'reason'=>null,'image_png'=>'invalid']),1800000000),'invalid_image');
echo "PASS $checks PHP desktop contract assertions\n";
