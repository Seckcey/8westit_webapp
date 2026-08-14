<?php
/** Pure tests for exact-device health assignment; no DB, config, credential, or network access. */
declare(strict_types=1);
$fixture=sys_get_temp_dir().'/mp-snmp-health-assignment-'.bin2hex(random_bytes(4));mkdir($fixture.'/lib',0700,true);
file_put_contents($fixture.'/lib/bootstrap.php',"<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
foreach(['snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_health_assignment.php']as$file)copy(dirname(__DIR__).'/lib/'.$file,$fixture.'/lib/'.$file);
require$fixture.'/lib/snmp_health_assignment.php';$pass=0;$fail=0;
function snmp_health_assignment_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}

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
        'is_archived'=>0,'os_name'=>'Windows 11','agent_version'=>'1.18.1','capabilities_json'=>'["snmp_collector"]'],
    ['agent_id'=>1,'collector_role'=>'primary','priority_rank'=>1,'last_seen_at'=>'2026-08-14 12:01:00',
        'is_archived'=>0,'os_name'=>'Windows 11','agent_version'=>'1.17.1','capabilities_json'=>'["snmp_collector"]'],
    ['agent_id'=>2,'collector_role'=>'standby','priority_rank'=>2,'last_seen_at'=>'2026-08-14 12:01:00',
        'is_archived'=>0,'os_name'=>'Windows 11','agent_version'=>'1.18.0','capabilities_json'=>'["snmp_collector"]'],
];
$eligible=snmp_health_eligible_candidates($rows,$freshAfter);
snmp_health_assignment_t('non-canary versions cannot block the exact health canary',
    count($eligible)===1&&(int)$eligible[0]['agent_id']===2);

foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item){$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());}rmdir($fixture);
echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
