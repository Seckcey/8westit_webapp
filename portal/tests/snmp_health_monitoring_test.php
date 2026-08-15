<?php
/** Pure tests for the default-off SNMP health report and retention contract. */
declare(strict_types=1);
$fixture=sys_get_temp_dir().'/mp-snmp-health-'.bin2hex(random_bytes(4));
mkdir($fixture.'/lib',0700,true);
file_put_contents($fixture.'/lib/bootstrap.php',"<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
foreach(['snmp_foundation.php','snmp_collector_contract.php','snmp_network_alerts.php',
    'snmp_health_monitoring.php','tenancy.php','capabilities.php']as$file){
    copy(dirname(__DIR__).'/lib/'.$file,$fixture.'/lib/'.$file);
}
require $fixture.'/lib/snmp_health_monitoring.php';
$pass=0;$fail=0;
function snmp_health_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}
function snmp_health_report(array$overrides=[]):array{
    $base=['kind'=>MP_SNMP_HEALTH_REPORT_KIND,'run_id'=>41,'profile_id'=>7,'generation'=>3,
        'lease_token'=>str_repeat('a',43),'status'=>'partial','targets_attempted'=>2,
        'targets_reachable'=>1,'is_truncated'=>false,'results'=>[
            ['device_id'=>11,'ip'=>'192.168.0.51','status'=>'reachable','failure_code'=>'none',
                'sys_uptime_ticks'=>123456,'response_ms'=>18],
            ['device_id'=>12,'ip'=>'192.168.0.145','status'=>'failed','failure_code'=>'timeout',
                'sys_uptime_ticks'=>null,'response_ms'=>null],
        ]];
    return array_replace($base,$overrides);
}

$supportedAgent=['os_name'=>'Microsoft Windows 11 Pro','agent_version'=>'1.18.0',
    'capabilities_json'=>'["snmp_collector"]'];
snmp_health_t('health reports require the reviewed next agent contract',
    snmp_health_agent_supported($supportedAgent)
    &&!snmp_health_agent_supported(array_replace($supportedAgent,['agent_version'=>'1.17.1']))
    &&!snmp_health_agent_supported(array_replace($supportedAgent,['capabilities_json'=>'[]'])));

snmp_health_t('private address sanitizer accepts only canonical RFC1918 IPv4',
    snmp_health_private_ipv4(' 192.168.0.51 ')==='192.168.0.51'
    &&snmp_health_private_ipv4('10.2.3.4')==='10.2.3.4'
    &&snmp_health_private_ipv4('172.31.255.254')==='172.31.255.254'
    &&snmp_health_private_ipv4('8.8.8.8')===null
    &&snmp_health_private_ipv4('::1')===null);

$retention=snmp_health_retention();
snmp_health_t('retention defaults widen from raw to hourly to daily',
    $retention===['raw_days'=>30,'hour_days'=>180,'day_days'=>730]
    &&snmp_health_retention_is_sane($retention));
snmp_health_t('retention values clamp to reviewed bounds',
    snmp_health_retention(['health_raw_days'=>1,'health_hour_days'=>999,'health_day_days'=>9999])
        ===['raw_days'=>2,'hour_days'=>366,'day_days'=>1825]);
$cuts=snmp_health_retention_cutoffs(strtotime('2026-08-14 12:00:00 UTC'));
snmp_health_t('retention cutoffs are deterministic UTC database timestamps',
    $cuts===['raw'=>'2026-07-15 12:00:00','hour'=>'2026-02-15 00:00:00','day'=>'2024-08-14 00:00:00']);
$offBoundary=snmp_health_retention_cutoffs(strtotime('2026-08-14 12:37:42 UTC'));
snmp_health_t('retention never cuts a raw hour or rollup day in half',
    str_ends_with($offBoundary['raw'],':00:00')
    &&str_ends_with($offBoundary['hour'],'00:00:00')
    &&str_ends_with($offBoundary['day'],'00:00:00'));

snmp_health_t('one miss degrades and three consecutive misses become unreachable',
    snmp_health_state_after_result(false,0)===['status'=>'degraded','consecutive_failures'=>1]
    &&snmp_health_state_after_result(false,1)===['status'=>'degraded','consecutive_failures'=>2]
    &&snmp_health_state_after_result(false,2)===['status'=>'unreachable','consecutive_failures'=>3]
    &&snmp_health_state_after_result(true,99)===['status'=>'reachable','consecutive_failures'=>0]);
snmp_health_t('failed-device cadence is bounded and healthy cadence is preserved',
    snmp_health_next_delay_seconds(300,0)===300
    &&snmp_health_next_delay_seconds(300,1)===300
    &&snmp_health_next_delay_seconds(300,2)===600
    &&snmp_health_next_delay_seconds(300,9)===3600
    &&snmp_health_next_delay_seconds(1,2)===60);

$clean=snmp_health_report_sanitize(snmp_health_report());
snmp_health_t('strict mixed health report is accepted and derives failed count',
    is_array($clean)&&$clean['status']==='partial'&&$clean['targets_failed']===1
    &&$clean['results'][0]['sys_uptime_ticks']===123456
    &&snmp_health_report_failure_code($clean)==='');
$failed=snmp_health_report(['status'=>'failed','targets_attempted'=>1,'targets_reachable'=>0,
    'results'=>[['device_id'=>11,'ip'=>'192.168.0.51','status'=>'failed','failure_code'=>'auth_report_rejected',
        'sys_uptime_ticks'=>null,'response_ms'=>null]]]);
$failedClean=snmp_health_report_sanitize($failed);
snmp_health_t('fully failed report keeps only a deterministic safe category',
    is_array($failedClean)&&snmp_health_report_failure_code($failedClean)==='auth_report_rejected');
$complete=snmp_health_report(['status'=>'completed','targets_reachable'=>2,'results'=>[
    ['device_id'=>11,'ip'=>'192.168.0.51','status'=>'reachable','failure_code'=>'none','sys_uptime_ticks'=>1,'response_ms'=>0],
    ['device_id'=>12,'ip'=>'192.168.0.145','status'=>'reachable','failure_code'=>'none','sys_uptime_ticks'=>4294967295,'response_ms'=>60000],
]]);
snmp_health_t('closed numeric boundaries accept TimeTicks and response ceilings',
    snmp_health_report_sanitize($complete)!==null);

$extra=snmp_health_report();$extra['raw_packet']='no';
snmp_health_t('extra report and result fields are refused',
    snmp_health_report_sanitize($extra)===null
    &&snmp_health_report_sanitize(snmp_health_report(['results'=>[
        ['device_id'=>11,'ip'=>'192.168.0.51','status'=>'reachable','failure_code'=>'none','sys_uptime_ticks'=>1,'response_ms'=>1,'secret'=>'x'],
        ['device_id'=>12,'ip'=>'192.168.0.145','status'=>'failed','failure_code'=>'timeout','sys_uptime_ticks'=>null,'response_ms'=>null],
    ]]))===null);
snmp_health_t('duplicate devices or addresses are refused',
    snmp_health_report_sanitize(snmp_health_report(['results'=>[
        ['device_id'=>11,'ip'=>'192.168.0.51','status'=>'reachable','failure_code'=>'none','sys_uptime_ticks'=>1,'response_ms'=>1],
        ['device_id'=>11,'ip'=>'192.168.0.145','status'=>'failed','failure_code'=>'timeout','sys_uptime_ticks'=>null,'response_ms'=>null],
    ]]))===null);
snmp_health_t('failure rows cannot carry metrics or unknown failure text',
    snmp_health_report_sanitize(snmp_health_report(['results'=>[
        ['device_id'=>11,'ip'=>'192.168.0.51','status'=>'failed','failure_code'=>'bad password','sys_uptime_ticks'=>1,'response_ms'=>1],
        ['device_id'=>12,'ip'=>'192.168.0.145','status'=>'failed','failure_code'=>'timeout','sys_uptime_ticks'=>null,'response_ms'=>null],
    ],'targets_reachable'=>0,'status'=>'failed']))===null);
snmp_health_t('status, counts, token, and target ceiling are cross-checked',
    snmp_health_report_sanitize(snmp_health_report(['status'=>'completed']))===null
    &&snmp_health_report_sanitize(snmp_health_report(['lease_token'=>'bad']))===null
    &&snmp_health_report_sanitize(snmp_health_report(['targets_attempted'=>129]))===null);

foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item){$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());}rmdir($fixture);
echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
