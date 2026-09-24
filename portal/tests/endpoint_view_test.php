<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../lib/endpoint_view.php';
require_once __DIR__.'/../lib/native_telemetry.php';
function e(string $s): string { return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
$checks=0;
function check(bool $ok,string $message): void { global $checks; $checks++; if(!$ok) { fwrite(STDERR,"FAIL: $message\n"); exit(1); } }
$job=['operation'=>'package_scan','status'=>'done','exit_code'=>0,'output'=>"curl\t8.5.0\tii\nopenssl\t3.0\trc"];
$result=mp_endpoint_result($job);
check($result['kind']==='installed'&&$result['rows'][1][2]==='Removed; settings retained','old installed-package results are never presented as update candidates');
$payload=['schema'=>'milepost.package_scan.v1','complete'=>true,'updates'=>[['name'=>'curl','installed'=>'8.5','available'=>'8.6']]];
$job['output']=json_encode($payload);$result=mp_endpoint_result($job);
check($result['kind']==='updates'&&$result['rows'][0]===['curl','8.5','8.6'],'complete scan returns selectable version evidence');
foreach([['complete'=>false],['updates'=>null],['updates'=>[['name'=>'curl']]],['updates'=>[['name'=>'','available'=>'1']]]] as $change) {
  $job['output']=json_encode(array_replace($payload,$change));check(mp_endpoint_result($job)['kind']==='partial_updates','malformed or incomplete scan must not claim no updates');
}
$job['output']=json_encode($payload);
foreach(['error','queued','running','expired'] as $status) check(mp_endpoint_result(array_replace($job,['status'=>$status]))['kind']==='text','unfinished and failed scan output cannot authorize candidates');
check(mp_endpoint_result(array_replace($job,['exit_code'=>1]))['kind']==='text','nonzero exit cannot authorize candidates');
check(mp_endpoint_status(['status'=>'done','exit_code'=>1])===['Failed','error'],'nonzero exit is failed even with done status');
check(mp_endpoint_status(['status'=>'expired'])[1]==='warning','expired result remains unconfirmed');
$job['output']="Software Update Tool\n* Label: Safari18.0SonomaAuto-18.0\n  Title: Safari, Version: 18.0, Size: 123KiB, Recommended: YES";
$mac=mp_endpoint_result($job);check($mac['kind']==='updates'&&$mac['rows'][0]===['Safari18.0SonomaAuto-18.0','Safari','18.0'],'Mac update label preserved for review');
$service=['operation'=>'services','status'=>'done','exit_code'=>0,'output'=>"  ssh.service loaded active running OpenSSH server\n"];
check(mp_endpoint_result($service)['rows'][0]===['ssh.service','Running','OpenSSH server'],'Linux services are readable');
$service['output']="PID Status Label\n123 0 com.apple.example\n- 0 com.apple.idle";
check(mp_endpoint_result($service)['rows'][1][1]==='Not running','Mac idle services are not described as failed');
$process=['operation'=>'processes','status'=>'done','exit_code'=>0,'output'=>'123 1 root S 60 2.3 1.2 test-daemon'];
check(mp_endpoint_result($process)['rows'][0]===['test-daemon','2.3%','1.2%','root','123'],'Linux process columns stay aligned');
$process['output']='123 root 2.3 1.2 00:01 test-daemon';
check(mp_endpoint_result($process)['rows'][0]===['test-daemon','2.3%','1.2%','root','123'],'Mac process columns stay aligned');
ob_start();mp_endpoint_table(['Name'],[['<img src=x onerror=alert(1)>']]);$html=ob_get_clean();
check(!str_contains($html,'<img')&&str_contains($html,'&lt;img'),'device output is escaped before rendering');
ob_start();mp_endpoint_meter('Memory',null,'Not reported','Current reading unavailable');$html=ob_get_clean();
check(!str_contains($html,'<meter'),'unavailable data must not become a zero reading');
check(!mp_native_capacity_disk(['fs_type'=>'sysfs','total_bytes'=>0]),'system filesystem excluded from capacity monitoring');
check(!mp_native_capacity_disk(['fs_type'=>'tmpfs','total_bytes'=>100000]),'temporary filesystem excluded from capacity monitoring');
check(mp_native_capacity_disk(['fs_type'=>'ext4','total_bytes'=>100000]),'real small partitions remain monitored');
echo "Endpoint view: $checks checks passed\n";
