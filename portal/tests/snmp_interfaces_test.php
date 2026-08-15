<?php
/** Pure tests for default-off exact-device interface snapshots and Counter64 rate math. */
declare(strict_types=1);

$fixture=sys_get_temp_dir().'/mp-snmp-interfaces-'.bin2hex(random_bytes(6));
if(!mkdir($fixture.'/lib',0700,true)){fwrite(STDERR,"fixture mkdir failed\n");exit(2);}
file_put_contents($fixture.'/lib/bootstrap.php',"<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
$portal=dirname(__DIR__);
foreach(['snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php',
    'snmp_health_assignment.php','snmp_interfaces.php']as$file){
    if(!copy($portal.'/lib/'.$file,$fixture.'/lib/'.$file)){fwrite(STDERR,"fixture copy failed\n");exit(2);}
}
require$fixture.'/lib/snmp_interfaces.php';
$pass=0;$fail=0;
function snmp_if_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}
function snmp_if_report(array$replace=[]):array{
    $base=['kind'=>MP_SNMP_INTERFACE_REPORT_KIND,'run_id'=>41,'profile_id'=>7,'device_id'=>11,
        'generation'=>3,'lease_token'=>str_repeat('a',43),'status'=>'completed','failure_code'=>'none',
        'sys_uptime_ticks'=>190000,'is_truncated'=>false,'interfaces'=>[[
            'if_index'=>1,'if_name'=>'Ethernet1','if_descr'=>'Uplink','if_alias'=>'Core',
            'if_type'=>6,'admin_status'=>'up','oper_status'=>'up','high_speed_mbps'=>1000,
            'mac_address'=>'001122aabbcc','in_octets'=>'18446744073709550000','out_octets'=>'9000',
            'counter_discontinuity_ticks'=>75000,
        ]]];
    return array_replace($base,$replace);
}

$key=base64_encode(str_repeat('I',32));$clock=new DateTimeImmutable('2026-08-14T12:00:00Z');
$window=['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>2,'agent_id'=>3,
    'duration_hours'=>24,'started_at'=>'2026-08-14T11:00:00Z','expires_at'=>'2026-08-15T11:00:00Z',
    'targets'=>[['profile_id'=>7,'collector_id'=>8,'device_id'=>11,'ip'=>'192.168.0.51','credential_id'=>9,
        'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha256','privacy_protocol'=>'aes128',
        'polling_interval_sec'=>300]]];
$on=['polling_enabled'=>true,'interfaces_enabled'=>true,'discovery_enabled'=>false,'allow_v2c'=>false,
    'credential_master_key_b64'=>$key];
snmp_if_t('interface runtime requires every exact default-off gate, key and live pilot window',
    snmp_interface_runtime_ready($on,null,$window,$clock)
    &&!snmp_interface_runtime_ready(array_replace($on,['interfaces_enabled'=>1]),null,$window,$clock)
    &&!snmp_interface_runtime_ready(array_replace($on,['interfaces_enabled'=>'true']),null,$window,$clock)
    &&!snmp_interface_runtime_ready(array_replace($on,['discovery_enabled'=>true]),null,$window,$clock)
    &&!snmp_interface_runtime_ready(array_replace($on,['allow_v2c'=>true]),null,$window,$clock)
    &&!snmp_interface_runtime_ready(array_replace($on,['credential_master_key_b64'=>'']),null,$window,$clock)
    &&!snmp_interface_runtime_ready($on,null,$window,new DateTimeImmutable('2026-08-15T11:00:00Z')));

$interfaceSchema=new PDO('sqlite::memory:');
$interfaceSchema->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$interfaceAbsent=!snmp_interface_lifecycle_schema_present($interfaceSchema);
$interfaceSchema->exec('CREATE TABLE network_interface_runs(id INTEGER PRIMARY KEY)');
$interfacePartialRefused=false;
try{snmp_interface_lifecycle_schema_present($interfaceSchema);}catch(TenantLifecycleInvalid $e){$interfacePartialRefused=true;}
$interfaceSchema->exec('CREATE TABLE network_interfaces(id INTEGER PRIMARY KEY)');
snmp_if_t('retirement schema probe accepts true absence and refuses partial interface families',
    $interfaceAbsent&&$interfacePartialRefused&&snmp_interface_lifecycle_schema_present($interfaceSchema));

snmp_if_t('assignment target is exactly one saved private-address device',
    snmp_interface_target_sanitize(['device_id'=>11,'ip'=>'192.168.0.51'])===['device_id'=>11,'ip'=>'192.168.0.51']
    &&snmp_interface_target_sanitize(['device_id'=>11,'ip'=>'8.8.8.8'])===null
    &&snmp_interface_target_sanitize(['device_id'=>11,'ip'=>'192.168.0.51','oid'=>'1.3.6'])===null);
$agent=['is_archived'=>0,'os_name'=>'Microsoft Windows 11','agent_version'=>'1.19.0',
    'last_seen_at'=>'2026-08-14 12:00:00','capabilities_json'=>'["snmp_collector","snmp_interface_polling"]'];
snmp_if_t('only the exact combined pilot build with dedicated capability is supported',
    snmp_interface_agent_supported($agent)
    &&!snmp_interface_agent_supported(array_replace($agent,['agent_version'=>'1.19.1']))
    &&!snmp_interface_agent_supported(array_replace($agent,['capabilities_json'=>'["snmp_collector"]'])));

snmp_if_t('Counter64 input is a canonical unsigned decimal string only',
    snmp_interface_uint64('0')==='0'&&snmp_interface_uint64(MP_SNMP_UINT64_MAX)===MP_SNMP_UINT64_MAX
    &&snmp_interface_uint64('18446744073709551616')===null&&snmp_interface_uint64('01')===null
    &&snmp_interface_uint64(12)===null&&snmp_interface_uint64('-1')===null);
snmp_if_t('decimal helpers preserve values above PHP signed integer range',
    snmp_interface_decimal_subtract('18446744073709551615','18446744073709550000')==='1615'
    &&snmp_interface_decimal_multiply_small('18446744073709551615',8)==='147573952589676412920'
    &&snmp_interface_decimal_divide4('7200000',90000)==='80.0000');

$prior=['is_present'=>1,'if_type'=>6,'mac_address'=>'001122aabbcc','in_octets'=>'1000','out_octets'=>'2000',
    'counter_discontinuity_ticks'=>75000,'sys_uptime_ticks'=>100000,
    'counter_observed_at'=>'2026-08-14 12:00:00'];
$current=snmp_interface_rate_transition($prior,'10000','11000',190000,'2026-08-14 12:15:00',75000,6,'001122aabbcc');
snmp_if_t('continuous Counter64 samples with unchanged discontinuity evidence use sysUpTime centiseconds for current rates',
    $current===['state'=>'current','in_bps'=>'80.0000','out_bps'=>'80.0000']);
snmp_if_t('first sighting, prior missing counter evidence or discontinuity evidence, and reappearance learn a baseline',
    snmp_interface_rate_transition(null,'1','2',100,'2026-08-14 12:00:00',50,6,'') ['state']==='learning'
    &&snmp_interface_rate_transition(array_replace($prior,['in_octets'=>null]),
        '10000','11000',190000,'2026-08-14 12:15:00',75000,6,'001122aabbcc')['state']==='learning'
    &&snmp_interface_rate_transition(array_replace($prior,['counter_discontinuity_ticks'=>null]),
        '10000','11000',190000,'2026-08-14 12:15:00',75000,6,'001122aabbcc')['state']==='learning'
    &&snmp_interface_rate_transition(array_replace($prior,['is_present'=>0]),'10000','11000',190000,
        '2026-08-14 12:15:00',75000,6,'001122aabbcc')['state']==='learning');
snmp_if_t('missing current discontinuity or HC counters and unsafe uptime deltas are unavailable',
    snmp_interface_rate_transition($prior,'10000','11000',190000,'2026-08-14 12:15:00',null,6,'001122aabbcc')['state']==='unavailable'
    &&snmp_interface_rate_transition($prior,null,'11000',190000,'2026-08-14 12:15:00',75000,6,'001122aabbcc')['state']==='unavailable'
    &&snmp_interface_rate_transition($prior,'10000','11000',100000,'2026-08-14 12:15:00',75000,6,'001122aabbcc')['state']==='unavailable'
    &&snmp_interface_rate_transition($prior,'10000','11000',300001,'2026-08-14 12:30:00',75000,6,'001122aabbcc')['state']==='unavailable');
snmp_if_t('changed discontinuity, uptime or counter evidence is reset without wrap arithmetic',
    snmp_interface_rate_transition($prior,'10000','11000',190000,'2026-08-14 12:15:00',75001,6,'001122aabbcc')['state']==='reset'
    &&snmp_interface_rate_transition($prior,'10000','11000',99999,'2026-08-14 12:15:00',75000,6,'001122aabbcc')['state']==='reset'
    &&snmp_interface_rate_transition($prior,'999','11000',190000,'2026-08-14 12:15:00',75000,6,'001122aabbcc')['state']==='reset');
snmp_if_t('material ifIndex identity change learns a new baseline instead of carrying rates',
    snmp_interface_rate_transition($prior,'10000','11000',190000,'2026-08-14 12:15:00',75000,7,'001122aabbcc')['state']==='learning'
    &&snmp_interface_rate_transition($prior,'10000','11000',190000,'2026-08-14 12:15:00',75000,6,'ffeeddccbbaa')['state']==='learning'
    &&snmp_interface_rate_transition($prior,'10000','11000',190000,'2026-08-14 12:15:00',75001,7,'001122aabbcc')['state']==='learning');

$valid=snmp_interface_report_sanitize(snmp_if_report());
$validWithoutDiscontinuity=snmp_interface_report_sanitize(array_replace_recursive(
    snmp_if_report(),['interfaces'=>[0=>['counter_discontinuity_ticks'=>null]]]
));
$validZeroDiscontinuity=snmp_interface_report_sanitize(array_replace_recursive(
    snmp_if_report(),['interfaces'=>[0=>['counter_discontinuity_ticks'=>0]]]
));
$validMaxDiscontinuity=snmp_interface_report_sanitize(array_replace_recursive(
    snmp_if_report(),['interfaces'=>[0=>['counter_discontinuity_ticks'=>4294967295]]]
));
snmp_if_t('completed report accepts one full fixed-column snapshot and sorts by ifIndex',
    is_array($valid)&&count($valid['interfaces'])===1
    &&$valid['interfaces'][0]['in_octets']==='18446744073709550000'
    &&$valid['interfaces'][0]['counter_discontinuity_ticks']===75000
    &&is_array($validWithoutDiscontinuity)
    &&$validWithoutDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']===null
    &&$validZeroDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']===0
    &&$validMaxDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']===4294967295);
$missingDiscontinuity=snmp_if_report();unset($missingDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']);
snmp_if_t('completed report refuses zero interfaces, partial/truncated data and non-exact rows',
    snmp_interface_report_sanitize(snmp_if_report(['interfaces'=>[]]))===null
    &&snmp_interface_report_sanitize(snmp_if_report(['is_truncated'=>true]))===null
    &&snmp_interface_report_sanitize(snmp_if_report()+['observed_at'=>'2026-08-14 12:00:00'])===null
    &&snmp_interface_report_sanitize($missingDiscontinuity)===null
    &&snmp_interface_report_sanitize(array_replace_recursive(snmp_if_report(),['interfaces'=>[0=>['oid'=>'1.3.6']]]))===null);
$numericCounter=snmp_if_report();$numericCounter['interfaces'][0]['in_octets']=123;
$badMac=snmp_if_report();$badMac['interfaces'][0]['mac_address']='00:11:22:aa:bb:cc';
$badType=snmp_if_report();$badType['interfaces'][0]['if_type']=0;
$numericStatus=snmp_if_report();$numericStatus['interfaces'][0]['admin_status']=1;
$overflowDiscontinuity=snmp_if_report();$overflowDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']=4294967296;
$negativeDiscontinuity=snmp_if_report();$negativeDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']=-1;
$stringDiscontinuity=snmp_if_report();$stringDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']='75000';
$boolDiscontinuity=snmp_if_report();$boolDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']=true;
$floatDiscontinuity=snmp_if_report();$floatDiscontinuity['interfaces'][0]['counter_discontinuity_ticks']=75000.0;
snmp_if_t('Counter32-shaped numbers, invalid discontinuity ticks, raw statuses, MACs and ifTypes are refused',
    snmp_interface_report_sanitize($numericCounter)===null&&snmp_interface_report_sanitize($badMac)===null
    &&snmp_interface_report_sanitize($badType)===null&&snmp_interface_report_sanitize($numericStatus)===null
    &&snmp_interface_report_sanitize($overflowDiscontinuity)===null
    &&snmp_interface_report_sanitize($negativeDiscontinuity)===null
    &&snmp_interface_report_sanitize($stringDiscontinuity)===null
    &&snmp_interface_report_sanitize($boolDiscontinuity)===null
    &&snmp_interface_report_sanitize($floatDiscontinuity)===null);
$failed=snmp_if_report(['status'=>'failed','failure_code'=>'interface_limit','sys_uptime_ticks'=>null,'interfaces'=>[]]);
snmp_if_t('bounded failure is evidence without a partial snapshot',snmp_interface_report_sanitize($failed)!==null);
$sameToken=snmp_interface_report_sanitize(array_replace(snmp_if_report(),['lease_token'=>str_repeat('b',43)]));
$changed=snmp_interface_report_sanitize(array_replace_recursive(snmp_if_report(),
    ['interfaces'=>[0=>['counter_discontinuity_ticks'=>75001]]]));
snmp_if_t('canonical replay hash omits lease token but detects discontinuity-evidence drift',
    snmp_interface_report_fingerprint($valid)===snmp_interface_report_fingerprint($sameToken)
    &&snmp_interface_report_fingerprint($valid)!==snmp_interface_report_fingerprint($changed));

$migration=file_get_contents($portal.'/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql');
snmp_if_t('migration is exactly two additive zero-row tables with tightened invariants',
    is_string($migration)&&preg_match_all('/^CREATE TABLE IF NOT EXISTS /m',$migration)===2
    &&preg_match('/^\s*(?:INSERT|UPDATE|DELETE|ALTER|DROP)\b/im',preg_replace('~/\*.*?\*/~s','',$migration))!==1
    &&str_contains($migration,'interface_count BETWEEN 1 AND 256')
    &&str_contains($migration,'if_type BETWEEN 1 AND 2147483647')
    &&str_contains($migration,'counter_discontinuity_ticks BIGINT UNSIGNED NULL')
    &&str_contains($migration,'counter_discontinuity_ticks IS NULL OR counter_discontinuity_ticks <= 4294967295')
    &&substr_count($migration,'AND counter_discontinuity_ticks IS NOT NULL')===2
    &&str_contains($migration,"rate_state IN ('learning','reset') AND is_present = 1\n      AND in_octets IS NOT NULL AND out_octets IS NOT NULL"));

$claimApi=file_get_contents($portal.'/public/api/snmp_collector.php');
$reportApi=file_get_contents($portal.'/public/api/snmp_report.php');
$pilotLib=file_get_contents($portal.'/lib/snmp_health_pilot.php');
$rollup=file_get_contents($portal.'/cron/snmp_health_rollup.php');
$interfaceLib=file_get_contents($portal.'/lib/snmp_interfaces.php');
snmp_if_t('collector API preserves credential-test then health then interface then discovery priority',
    is_string($claimApi)
    &&strpos($claimApi,'snmp_credential_test_claim')<strpos($claimApi,'snmp_health_claim')
    &&strpos($claimApi,'snmp_health_claim')<strpos($claimApi,'snmp_interface_claim')
    &&strpos($claimApi,'snmp_interface_claim')<strpos($claimApi,'snmp_collector_claim'));
snmp_if_t('report route, shared pilot stop/preflight and retention are explicitly interface-aware',
    is_string($reportApi)&&strpos($reportApi,'MP_SNMP_INTERFACE_REPORT_KIND')<strpos($reportApi,'MP_SNMP_HEALTH_REPORT_KIND')
    &&is_string($pilotLib)&&str_contains($pilotLib,"'no_interface_work'")
    &&str_contains($pilotLib,"'interface_runs_cancelled'")
    &&is_string($rollup)&&str_contains($rollup,"snmp_interface_prune_runs(\$pdo,\$tenantId,\$cuts['raw'])"));
snmp_if_t('producer paths lock the active tenant first and presentation exposes exact-device runtime scope',
    function_exists('snmp_interface_client_runtime_device_ids')&&is_string($interfaceLib)
    &&substr_count($interfaceLib,'snmp_interface_active_agent_context($pdo,')===4
    &&str_contains($interfaceLib,'mp_active_tenant_write($pdo,$tenantId')
    &&str_contains($interfaceLib,'snmp_collector_agent_context($pdo,$agentId,false)')
    &&str_contains($interfaceLib,'snmp_health_pilot_runtime_contract_row($pdo,$tenantId,$clientId,$agentId,$contract)'));

foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture,FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST)as$item){$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());}
rmdir($fixture);
echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
