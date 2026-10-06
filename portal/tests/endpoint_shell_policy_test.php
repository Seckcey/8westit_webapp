<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/endpoint_shell_policy.php';
$checks=0;
function shell_check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
$stage=static fn(string $command,array $parameters=[]):array=>['command'=>$command,'parameters'=>array_map(static fn(string $name,array $values):array=>['name'=>$name,'values'=>$values],array_keys($parameters),array_values($parameters))];
$plans=[
 [$stage('Get-Process'),$stage('Sort-Object',['Property'=>['WorkingSet64'],'Descending'=>[]]),$stage('Select-Object',['Property'=>['Id','ProcessName','WorkingSet64'],'First'=>['10']])],
 [$stage('Get-WinEvent',['LogName'=>['System'],'MaxEvents'=>['100']]),$stage('Where-Object',['Property'=>['Level'],'Value'=>['2'],'EQ'=>[]]),$stage('Select-Object',['Property'=>['Id','TimeCreated','Message']])],
 [$stage('Get-CimInstance',['ClassName'=>['Win32_OperatingSystem']]),$stage('Select-Object',['Property'=>['LastBootUpTime','FreePhysicalMemory']])],
 [$stage('Get-Service',['Name'=>["literal' ; Stop-Process -Name *; #",'$(Remove-Item anything)','a|b,c']])],
];
foreach($plans as $plan){$script=endpoint_shell_compile($plan);shell_check(endpoint_shell_script_plan($script)===$plan,'compiler/parser exact roundtrip');
 foreach(['; Stop-Process -Id 1',' | Invoke-Expression',"\n# changed"] as $suffix)shell_check(endpoint_shell_script_plan($script.$suffix)===null,'trailing code refused');
 shell_check(endpoint_shell_script_plan(str_replace('Microsoft.PowerShell.','Evil.PowerShell.',$script))===null,'module substitution refused');
}
$invalid=[[],[$stage('Remove-Item',['Path'=>['C:\\']])],[$stage('Get-Process',['ComputerName'=>['remote']])],
 [$stage('Get-CimInstance',['ClassName'=>['Win32_Product']])],[$stage('Get-WinEvent',['LogName'=>['Security'],'MaxEvents'=>['1']])],
 [$stage('Get-WinEvent',['LogName'=>['System'],'MaxEvents'=>['0']])],[$stage('Get-Process'),$stage('Get-Service')],
 [$stage('Select-Object')],[$stage('Get-Process'),$stage('Select-Object',['Property'=>['@{expression={evil}}']])],
 [$stage('Get-Process'),$stage('Where-Object',['Property'=>['Id'],'Value'=>['1'],'EQ'=>[],'NE'=>[]])],
 [$stage('Get-Process',['Name'=>["line\nnext"]])],[$stage('Get-Process',['Id'=>['1; exit']])],
 [$stage('Get-Service',['Name'=>["literal’; Stop-Process -Name *; ‘"]])]];
foreach($invalid as $plan){$denied=false;try{endpoint_shell_compile($plan);}catch(InvalidArgumentException){$denied=true;}shell_check($denied,'unsafe/invalid plan refused');}
$dup=$stage('Get-Process',['Id'=>['1']]);$dup['parameters'][]=$dup['parameters'][0];
try{endpoint_shell_compile([$dup]);shell_check(false,'duplicate parameters');}catch(InvalidArgumentException){shell_check(true,'duplicate parameters refused');}
$text="password=synthetic-secret\nordinary observation\n".str_repeat('é',10000);
$scrub=endpoint_shell_scrub($text);shell_check(!str_contains($scrub,'synthetic-secret')&&str_contains($scrub,'ordinary observation')&&strlen($scrub)<=16384&&mb_check_encoding($scrub,'UTF-8'),'bounded UTF8 redaction');
if(in_array('--fixtures',$argv,true)){echo json_encode(array_map(static fn(array $plan):array=>['plan'=>$plan,'script'=>endpoint_shell_compile($plan)],$plans),JSON_THROW_ON_ERROR);exit;}
shell_check(json_decode(file_get_contents(__DIR__.'/fixtures/endpoint_shell_policy.json'),true)===array_map(static fn(array $plan):array=>['plan'=>$plan,'script'=>endpoint_shell_compile($plan)],$plans),'hosted Windows parity fixtures match actual PHP compiler');
echo "endpoint_shell_policy_test: $checks checks passed\n";
