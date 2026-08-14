<?php
/** Pure bounded-health controller tests: no DB, config mutation, process, network or credential access. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$tmp=sys_get_temp_dir().'/mp-snmp-health-pilot-'.bin2hex(random_bytes(6));mkdir($tmp.'/portal/lib',0700,true);mkdir($tmp.'/portal/config',0700,true);mkdir($tmp.'/portal/cron',0700,true);
$portal=dirname(__DIR__);
foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php']as$file)copy($portal.'/lib/'.$file,$tmp.'/portal/lib/'.$file);
copy($portal.'/cron/snmp_health_pilot.php',$tmp.'/portal/cron/snmp_health_pilot.php');
$key=base64_encode(str_repeat('P',32));file_put_contents($tmp.'/portal/config/config.php',"<?php\nreturn ['network_snmp'=>['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false,'credential_master_key_b64'=>'$key']];\n");
require$tmp.'/portal/lib/snmp_health_pilot.php';define('MP_SNMP_HEALTH_PILOT_CLI_PURE_TESTS',true);require$tmp.'/portal/cron/snmp_health_pilot.php';
$pass=0;$fail=0;function snmp_pilot_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}

$targets=[
 ['profile_id'=>3,'collector_id'=>4,'device_id'=>2,'ip'=>'192.168.0.51'],
 ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145'],
];
$spec=snmp_health_pilot_spec_sanitize(['tenant_id'=>'1','client_id'=>'1','agent_id'=>'10','duration_hours'=>'24','targets'=>$targets],true);
snmp_pilot_t('exact target spec is canonical and private',is_array($spec)&&array_column($spec['targets'],'profile_id')===[2,3]);
snmp_pilot_t('duration and duplicate device or address are refused',
 snmp_health_pilot_spec_sanitize(['tenant_id'=>1,'client_id'=>1,'agent_id'=>10,'duration_hours'=>12,'targets'=>$targets],true)===null
 &&snmp_health_pilot_targets_sanitize([$targets[0],['profile_id'=>8,'collector_id'=>9,'device_id'=>2,'ip'=>'10.0.0.2']])===null
 &&snmp_health_pilot_targets_sanitize([$targets[0],['profile_id'=>8,'collector_id'=>9,'device_id'=>8,'ip'=>'192.168.0.51']])===null);
snmp_pilot_t('bounded pilot permits exactly one device per profile and one profile per collector',
 snmp_health_pilot_targets_sanitize([
  ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145'],
  ['profile_id'=>3,'collector_id'=>4,'device_id'=>2,'ip'=>'192.168.0.51'],
 ])!==null
 &&snmp_health_pilot_targets_sanitize([
  ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145'],
  ['profile_id'=>2,'collector_id'=>3,'device_id'=>2,'ip'=>'192.168.0.51'],
 ])===null
 &&snmp_health_pilot_targets_sanitize([
  ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145'],
  ['profile_id'=>3,'collector_id'=>3,'device_id'=>2,'ip'=>'192.168.0.51'],
 ])===null);

$config="<?php\nreturn [\n 'unchanged'=>'VALUE',\n 'network_snmp'=>[\n  'discovery_enabled'=>false,\n  'polling_enabled'   => false, // only this token changes\n  'allow_v2c'=>false,\n  'credential_master_key_b64'=>'not-touched',\n ],\n];\n";
$on=snmp_health_pilot_config_transition($config,false,true);$off=is_string($on)?snmp_health_pilot_config_transition($on,true,false):null;
snmp_pilot_t('config transition changes one literal and round-trips every other byte',
 is_string($on)&&$off===$config&&substr_count($on,'polling_enabled')===1&&strlen($config)-strlen($on)===1);
snmp_pilot_t('config transition refuses discovery, v2c, wrong state and duplicate blocks',
 snmp_health_pilot_config_transition(str_replace("'discovery_enabled'=>false","'discovery_enabled'=>true",$config),false,true)===null
 &&snmp_health_pilot_config_transition(str_replace("'allow_v2c'=>false","'allow_v2c'=>true",$config),false,true)===null
 &&snmp_health_pilot_config_transition($config,true,false)===null
 &&snmp_health_pilot_config_transition($config.$config,false,true)===null);
$drifted=str_replace(["'discovery_enabled'=>false","'allow_v2c'=>false","'polling_enabled'   => false"],
 ["'discovery_enabled'=>true","'allow_v2c'=>true","'polling_enabled'   => true"],$config);
$killed=snmp_health_pilot_config_kill_polling($drifted);
snmp_pilot_t('emergency kill turns polling off even when the other gates drifted',is_string($killed)
 &&str_contains($killed,"'discovery_enabled'=>true")&&str_contains($killed,"'allow_v2c'=>true")
 &&snmp_health_pilot_config_literals($killed)['polling_enabled']['value']===false);
$runtime=snmp_health_pilot_runtime_preflight(['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false,'credential_master_key_b64'=>$key],false);
snmp_pilot_t('raw runtime preflight requires all three exact gates and the key',
 $runtime['ok']&&!snmp_health_pilot_runtime_preflight(['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false],false)['ok']);

$clock=new DateTimeImmutable('2026-08-14T12:00:00Z');
$contracts=[
 ['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145','credential_id'=>7,
  'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha1','privacy_protocol'=>'aes128','polling_interval_sec'=>300],
 ['profile_id'=>3,'collector_id'=>4,'device_id'=>2,'ip'=>'192.168.0.51','credential_id'=>8,
  'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha256','privacy_protocol'=>'aes128','polling_interval_sec'=>600],
];
$state=['kind'=>MP_SNMP_HEALTH_PILOT_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>1,'agent_id'=>10,
 'duration_hours'=>24,'started_at'=>'2026-08-14T11:00:00Z','expires_at'=>'2026-08-15T11:00:00Z','targets'=>$contracts];
snmp_pilot_t('strict UTC state admits only its exact owner and profile before expiry',
 snmp_health_pilot_window_sanitize($state,$clock)!==null
 &&snmp_health_pilot_window_allows_agent($state,1,1,10,$clock)
 &&snmp_health_pilot_window_allows($state,1,1,10,2,$clock)
 &&!snmp_health_pilot_window_allows($state,1,1,11,2,$clock)
 &&!snmp_health_pilot_window_allows_agent($state,1,2,10,$clock));
snmp_pilot_t('window pins credential security and approved cadence while identity projection stays minimal',
 snmp_health_pilot_window_contract($state,1,1,10,2,$clock)===$contracts[0]
 &&snmp_health_pilot_contract_targets_identity($contracts)===$spec['targets']);
snmp_pilot_t('missing or drifted pinned contract metadata fails closed',
 snmp_health_pilot_window_sanitize(array_replace($state,['targets'=>$spec['targets']]),$clock)===null
 &&snmp_health_pilot_window_sanitize(array_replace($state,['targets'=>[
  array_replace($contracts[0],['security_level'=>'auth_no_priv']),$contracts[1],
 ]]),$clock)===null
 &&snmp_health_pilot_window_sanitize(array_replace($state,['targets'=>[
  array_replace($contracts[0],['polling_interval_sec'=>29]),$contracts[1],
 ]]),$clock)===null);
snmp_pilot_t('expired, offset, wrong-duration and extra-key state fail closed',
 snmp_health_pilot_window_sanitize($state,new DateTimeImmutable('2026-08-15T11:00:00Z'))===null
 &&snmp_health_pilot_window_sanitize(array_replace($state,['expires_at'=>'2026-08-15T11:00:00+00:00']),$clock)===null
 &&snmp_health_pilot_window_sanitize(array_replace($state,['expires_at'=>'2026-08-15T10:59:59Z']),$clock)===null
 &&snmp_health_pilot_window_sanitize($state+['note'=>'x'],$clock)===null);
snmp_pilot_t('window target projection contains only exact device and IP pairs',
 snmp_health_pilot_window_targets($state,1,1,10,2,$clock)===[['device_id'=>1,'ip'=>'192.168.0.145']]);
$canary=['os_name'=>'Microsoft Windows 11','agent_version'=>'1.18.0','capabilities_json'=>'["snmp_collector"]'];
snmp_pilot_t('pilot canary identity requires the exact agent version and capability',
 snmp_health_pilot_agent_exact($canary)
 &&!snmp_health_pilot_agent_exact(array_replace($canary,['agent_version'=>'1.18.1']))
 &&!snmp_health_pilot_agent_exact(array_replace($canary,['capabilities_json'=>'[]'])));
$opened=['dev'=>7,'ino'=>11,'uid'=>0,'gid'=>33,'mode'=>0100640,'nlink'=>1,'size'=>512,
 'mtime'=>123456,'ctime'=>123456];
snmp_pilot_t('post-read state verification refuses replacement or metadata drift',
 snmp_health_pilot_state_file_unchanged($opened,$opened)
 &&!snmp_health_pilot_state_file_unchanged($opened,array_replace($opened,['ino'=>12]))
 &&!snmp_health_pilot_state_file_unchanged($opened,array_replace($opened,['mode'=>0100660]))
 &&!snmp_health_pilot_state_file_unchanged($opened,array_replace($opened,['size'=>511])));

$expectedTables=['network_poll_runs','network_poll_run_targets','network_device_poll_state',
 'network_device_metric_samples','network_device_metric_rollups'];
$schema=['exit'=>0,'stdout'=>json_encode(['action'=>'introspect','schema_ok'=>true,'drift'=>false,
 'present_tables'=>$expectedTables])];
snmp_pilot_t('protected introspection accepts only the exact five-table post-state',
 snmp_health_pilot_schema_introspection_ok($schema)
 &&!snmp_health_pilot_schema_introspection_ok(['exit'=>0,'stdout'=>'{"action":"introspect","schema_ok":true,"drift":true,"present_tables":[]}'])
 &&!snmp_health_pilot_schema_introspection_ok(['exit'=>0,'stdout'=>json_encode(['action'=>'introspect','schema_ok'=>true,
   'drift'=>false,'present_tables'=>['wrong_one','wrong_two','wrong_three','wrong_four','wrong_five']])])
 &&!snmp_health_pilot_schema_introspection_ok(['exit'=>0,'stdout'=>json_encode(['action'=>'introspect','schema_ok'=>true,
   'drift'=>false,'present_tables'=>$expectedTables,'mismatches'=>['unexpected']]) ]));
$command=snmp_health_pilot_autostop_command($spec);
snmp_pilot_t('auto-stop command is fixed, collected and contains only canonical scope',
 $command[0]==='/usr/bin/systemd-run'&&in_array('--collect',$command,true)
 &&in_array('/srv/8west/apps/milepost/current/cron/snmp_health_pilot.php',$command,true)
 &&in_array('--on-active=24h',$command,true)&&in_array('--target=2:3:1:192.168.0.145',$command,true));

$parsed=snmp_health_pilot_cli_parse(['pilot.php','start','--tenant-id=1','--client-id=1','--agent-id=10',
 '--target=2:3:1:192.168.0.145','--duration-hours=24','--confirm=START_BOUNDED_SNMPV3_HEALTH_PILOT']);
snmp_pilot_t('CLI start requires the exact confirmation and bounded duration',is_array($parsed)
 &&snmp_health_pilot_cli_parse(['pilot.php','start','--tenant-id=1','--client-id=1','--agent-id=10','--target=2:3:1:192.168.0.145','--duration-hours=24'])===null);
snmp_pilot_t('automatic mode exists only for exact-scope stop',
 snmp_health_pilot_cli_parse(['pilot.php','stop','--tenant-id=1','--client-id=1','--agent-id=10','--target=2:3:1:192.168.0.145','--automatic'])!==null
 &&snmp_health_pilot_cli_parse(['pilot.php','audit','--tenant-id=1','--client-id=1','--agent-id=10','--target=2:3:1:192.168.0.145','--automatic'])===null);
$order=[];$fallback=snmp_health_pilot_stop_kill_paths(
 static function()use(&$order):bool{$order[]='config';throw new RuntimeException('fixture');},
 static function()use(&$order):bool{$order[]='window';return true;}
);
snmp_pilot_t('stop removes the hard window even when the config kill path fails',
 $order===['config','window']&&!$fallback['polling_off']&&$fallback['active_window_removed']
 &&$fallback['failures']===['polling_gate']);

foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item){$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());}rmdir($tmp);
echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
