<?php
/** Pure tests for exact-device health assignment; no DB, config, credential, or network access. */
declare(strict_types=1);
$fixture=sys_get_temp_dir().'/mp-snmp-health-assignment-'.bin2hex(random_bytes(4));mkdir($fixture.'/lib',0700,true);
file_put_contents($fixture.'/lib/bootstrap.php',"<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
foreach(['snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php',
    'snmp_health_assignment.php']as$file)copy(dirname(__DIR__).'/lib/'.$file,$fixture.'/lib/'.$file);
require$fixture.'/lib/snmp_health_assignment.php';$pass=0;$fail=0;
function snmp_health_assignment_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}

$collectorSource=file_get_contents(dirname(__DIR__).'/lib/snmp_collector_contract.php');
$healthSource=file_get_contents(dirname(__DIR__).'/lib/snmp_health_assignment.php');
$collectorClaimStart=is_string($collectorSource)?strpos($collectorSource,'function snmp_collector_claim('):false;
$collectorClaimEnd=$collectorClaimStart===false?false:strpos($collectorSource,'function snmp_collector_renew(',$collectorClaimStart);
$healthClaimStart=is_string($healthSource)?strpos($healthSource,'function snmp_health_claim('):false;
$healthClaimEnd=$healthClaimStart===false?false:strpos($healthSource,'function snmp_health_materialize_assignment',$healthClaimStart);
$collectorClaim=$collectorClaimStart===false||$collectorClaimEnd===false?'':substr(
    $collectorSource,$collectorClaimStart,$collectorClaimEnd-$collectorClaimStart
);
$healthClaim=$healthClaimStart===false||$healthClaimEnd===false?'':substr(
    $healthSource,$healthClaimStart,$healthClaimEnd-$healthClaimStart
);
$reclaimStart=is_string($collectorSource)?strpos($collectorSource,'function snmp_collector_reclaim_profile_work('):false;
$reclaimEnd=$reclaimStart===false?false:strpos($collectorSource,'function snmp_collector_health_schema_available',$reclaimStart);
$reclaimSource=$reclaimStart===false||$reclaimEnd===false?'':substr(
    $collectorSource,$reclaimStart,$reclaimEnd-$reclaimStart
);
snmp_health_assignment_t('one locked-profile reclaim seam terminalizes discovery, health, and interface work',
    function_exists('snmp_collector_reclaim_profile_work')
    &&str_contains($reclaimSource,'UPDATE network_scan_runs')
    &&str_contains($reclaimSource,'snmp_collector_health_runs_available($pdo)')
    &&str_contains($reclaimSource,'UPDATE network_poll_runs')
    &&str_contains($reclaimSource,'snmp_collector_interface_runs_available($pdo)')
    &&str_contains($reclaimSource,'snmp_collector_interface_state_available($pdo)')
    &&str_contains($reclaimSource,'UPDATE network_interfaces i')
    &&str_contains($reclaimSource,"failure_code='lease_released'")
    &&str_contains($reclaimSource,'r.id>i.last_interface_run_id')
    &&str_contains($reclaimSource,'UPDATE network_interface_runs'));
$collectorReclaimAt=strpos($collectorClaim,'snmp_collector_reclaim_profile_work(');
$collectorLeaseAt=strpos($collectorClaim,'UPDATE network_scan_profiles');
$healthReclaimAt=strpos($healthClaim,'snmp_collector_reclaim_profile_work(');
$healthLeaseAt=strpos($healthClaim,'UPDATE network_scan_profiles');
snmp_health_assignment_t('health and discovery reclaim all stale operations before advancing the shared generation',
    $collectorReclaimAt!==false&&$collectorLeaseAt!==false&&$collectorReclaimAt<$collectorLeaseAt
    &&$healthReclaimAt!==false&&$healthLeaseAt!==false&&$healthReclaimAt<$healthLeaseAt);

$key=base64_encode(str_repeat('K',32));
$runtimeClock=new DateTimeImmutable('2026-08-14T12:00:00Z');
$runtimeState=['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>1,'agent_id'=>2,
    'duration_hours'=>24,'started_at'=>'2026-08-14T11:00:00Z','expires_at'=>'2026-08-15T11:00:00Z',
    'targets'=>[['profile_id'=>1,'collector_id'=>1,'device_id'=>5,'ip'=>'192.168.0.51','credential_id'=>1,
        'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha256','privacy_protocol'=>'aes128',
        'polling_interval_sec'=>300]]];
snmp_health_assignment_t('health runtime needs the exact polling-only gates, dedicated key and live window',
    snmp_health_runtime_ready(['polling_enabled'=>true,'credential_master_key_b64'=>$key],null,$runtimeState,$runtimeClock)
    &&!snmp_health_runtime_ready(['discovery_enabled'=>true,'credential_master_key_b64'=>$key],null,$runtimeState,$runtimeClock)
    &&!snmp_health_runtime_ready(['polling_enabled'=>true,'discovery_enabled'=>true,'credential_master_key_b64'=>$key],null,$runtimeState,$runtimeClock)
    &&!snmp_health_runtime_ready(['polling_enabled'=>true,'allow_v2c'=>true,'credential_master_key_b64'=>$key],null,$runtimeState,$runtimeClock)
    &&!snmp_health_runtime_ready(['polling_enabled'=>true],null,$runtimeState,$runtimeClock)
    &&!snmp_health_runtime_ready(['polling_enabled'=>true,'credential_master_key_b64'=>$key],null,$runtimeState,new DateTimeImmutable('2026-08-15T11:00:00Z')));
$targets=[['device_id'=>5,'ip'=>'192.168.0.51'],['device_id'=>9,'ip'=>'10.2.3.4']];
snmp_health_assignment_t('exact saved-device targets preserve only id and private IP',
    snmp_health_targets_sanitize($targets)===$targets);
snmp_health_assignment_t('duplicate device and duplicate address are refused',
    snmp_health_targets_sanitize([$targets[0],['device_id'=>5,'ip'=>'10.2.3.4']])===null
    &&snmp_health_targets_sanitize([$targets[0],['device_id'=>9,'ip'=>'192.168.0.51']])===null);
snmp_health_assignment_t('public address and caller OID are refused while key order is irrelevant',
    snmp_health_targets_sanitize([['device_id'=>5,'ip'=>'8.8.8.8']])===null
    &&snmp_health_targets_sanitize([['device_id'=>5,'ip'=>'192.168.0.51','oid'=>'1.3.6']])===null
    &&snmp_health_targets_sanitize([['ip'=>'192.168.0.51','device_id'=>5]])
        ===[['device_id'=>5,'ip'=>'192.168.0.51']]);
$tooMany=[];for($i=1;$i<=129;$i++)$tooMany[]=['device_id'=>$i,'ip'=>'10.0.'.intdiv($i,255).'.'.($i%255)];
snmp_health_assignment_t('health assignment ceiling is 128 exact devices',
    count(snmp_health_targets_sanitize(array_slice($tooMany,0,128))??[])===128
    &&snmp_health_targets_sanitize($tooMany)===null);
$freshAfter=new DateTimeImmutable('2026-08-14 12:00:00',new DateTimeZone('UTC'));
$rows=[
    ['agent_id'=>3,'collector_role'=>'primary','priority_rank'=>0,'last_seen_at'=>'2026-08-14 12:01:00',
        'is_archived'=>0,'os_name'=>'Windows 11','agent_version'=>'1.19.1','capabilities_json'=>'["snmp_collector"]'],
    ['agent_id'=>1,'collector_role'=>'primary','priority_rank'=>1,'last_seen_at'=>'2026-08-14 12:01:00',
        'is_archived'=>0,'os_name'=>'Windows 11','agent_version'=>'1.18.0','capabilities_json'=>'["snmp_collector"]'],
    ['agent_id'=>2,'collector_role'=>'standby','priority_rank'=>2,'last_seen_at'=>'2026-08-14 12:01:00',
        'is_archived'=>0,'os_name'=>'Windows 11','agent_version'=>'1.21.0','capabilities_json'=>'["snmp_collector"]'],
];
$eligible=snmp_health_eligible_candidates($rows,$freshAfter);
snmp_health_assignment_t('non-canary versions cannot block the exact health canary',
    count($eligible)===1&&(int)$eligible[0]['agent_id']===2);

foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item){$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());}rmdir($fixture);
echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
