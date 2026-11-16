<?php
/** Pure bounded-health controller tests: no DB, config mutation, process, network or credential access. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$tmp=sys_get_temp_dir().'/mp-snmp-health-pilot-'.bin2hex(random_bytes(6));mkdir($tmp.'/portal/lib',0700,true);mkdir($tmp.'/portal/config',0700,true);mkdir($tmp.'/portal/cron',0700,true);
$portal=dirname(__DIR__);
foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_monitoring_gate_notice.php']as$file)copy($portal.'/lib/'.$file,$tmp.'/portal/lib/'.$file);
copy($portal.'/cron/snmp_health_pilot.php',$tmp.'/portal/cron/snmp_health_pilot.php');
$key=base64_encode(str_repeat('P',32));file_put_contents($tmp.'/portal/config/config.php',"<?php\nreturn ['network_snmp'=>['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false,'credential_master_key_b64'=>'$key']];\n");
define('MP_SNMP_HEALTH_PILOT_STATE_PATH',$tmp.'/snmp-health-pilot-window.json');require$tmp.'/portal/lib/snmp_health_pilot.php';define('MP_SNMP_HEALTH_PILOT_CLI_PURE_TESTS',true);require$tmp.'/portal/cron/snmp_health_pilot.php';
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
$legacyConfig="<?php\nreturn array(\n 'unchanged'=>'VALUE',\n 'network_snmp'=>array(\n  'discovery_enabled'=>false,\n  'polling_enabled'   => false, // only this token changes\n  'allow_v2c'=>false,\n  'nested'=>array('polling_enabled'=>true),\n  'short_nested'=>['allow_v2c'=>true],\n  'credential_master_key_b64'=>'not-touched',\n ),\n);\n";
$legacyOn=snmp_health_pilot_config_transition($legacyConfig,false,true);
$legacyOff=is_string($legacyOn)?snmp_health_pilot_config_transition($legacyOn,true,false):null;
snmp_pilot_t('legacy array syntax changes only the direct polling literal and round-trips exactly',
 is_string($legacyOn)&&$legacyOff===$legacyConfig
 &&$legacyOn===str_replace("'polling_enabled'   => false","'polling_enabled'   => true",$legacyConfig)
 &&str_contains($legacyOn,"'short_nested'=>['allow_v2c'=>true]"));
snmp_pilot_t('legacy array syntax still refuses duplicate direct gates and malformed nesting',
 snmp_health_pilot_config_transition(str_replace("'allow_v2c'=>false,","'allow_v2c'=>false,'allow_v2c'=>false,",$legacyConfig),false,true)===null
 &&snmp_health_pilot_config_transition(str_replace("'nested'=>array('polling_enabled'=>true),","'nested'=>array('polling_enabled'=>true],",$legacyConfig),false,true)===null);
snmp_pilot_t('long-array parsing tolerates trivia and ignores nested calls and parenthesized values',
 ($triviaOn=snmp_health_pilot_config_transition(str_replace("'network_snmp'=>array(","'network_snmp'=>array /* trivia */ (",$legacyConfig),false,true))!==null
 &&str_contains($triviaOn,"'polling_enabled'   => true")
 &&snmp_health_pilot_config_transition(str_replace("'nested'=>array('polling_enabled'=>true),","'nested'=>wrapper(array('polling_enabled'=>true)),",$legacyConfig),false,true)!==null);
snmp_pilot_t('mixed duplicate blocks and non-literal gate values remain refused',
 snmp_health_pilot_config_transition($config.$legacyConfig,false,true)===null
 &&snmp_health_pilot_config_transition(str_replace("'polling_enabled'   => false","'polling_enabled'   => getenv('POLLING')",$legacyConfig),false,true)===null
 &&snmp_health_pilot_config_transition(str_replace("'polling_enabled'   => false","'polling_enabled'   => 0",$legacyConfig),false,true)===null);
$unsafeGateValues=['false || true','false && strlen("x")','false ? true : false','false ?? true','(false)',
 '$flag','0','"false"','null','getenv("POLLING")'];$unsafeGateValuesRefused=true;
foreach($unsafeGateValues as$unsafeValue)$unsafeGateValuesRefused=$unsafeGateValuesRefused
 &&snmp_health_pilot_config_transition(str_replace("'polling_enabled'   => false","'polling_enabled'   => ".$unsafeValue,$legacyConfig),false,true)===null;
snmp_pilot_t('gate values must be one literal boolean token with no expression tail',$unsafeGateValuesRefused);
$mixedLongShort="<?php\nreturn array('network_snmp'=>['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false]);\n";
$mixedShortLong="<?php\nreturn ['network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false)];\n";
$mixedLongShortOn=snmp_health_pilot_config_transition($mixedLongShort,false,true);
$mixedShortLongOn=snmp_health_pilot_config_transition($mixedShortLong,false,true);
snmp_pilot_t('root and network arrays may independently use either PHP array syntax',
 is_string($mixedLongShortOn)&&snmp_health_pilot_config_transition($mixedLongShortOn,true,false)===$mixedLongShort
 &&is_string($mixedShortLongOn)&&snmp_health_pilot_config_transition($mixedShortLongOn,true,false)===$mixedShortLong);
$duplicateMixed="<?php return ['network_snmp'=>['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false],"
 ."'network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false)];";
$unpackedRoot="<?php return [...['network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false)]];";
$unpackedNetwork="<?php return array('network_snmp'=>array(...array('polling_enabled'=>true),"
 ."'discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false));";
$computedRoot="<?php return array('network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false),"
 ."('network_'.'snmp')=>array('discovery_enabled'=>true,'polling_enabled'=>true,'allow_v2c'=>true));";
$computedGate="<?php return array('network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,"
 ."('polling_'.'enabled')=>true,'allow_v2c'=>false));";
$escapedAlias='<?php return array(\'network_snmp\'=>array(\'discovery_enabled\'=>false,\'polling_enabled\'=>false,"polling_\\x65nabled"=>true,\'allow_v2c\'=>false));';
snmp_pilot_t('duplicate, computed, escaped and unpacked keys cannot override the exact gate block',
 snmp_health_pilot_config_transition($duplicateMixed,false,true)===null
 &&snmp_health_pilot_config_transition($unpackedRoot,false,true)===null
 &&snmp_health_pilot_config_transition($unpackedNetwork,false,true)===null
 &&snmp_health_pilot_config_transition($computedRoot,false,true)===null
 &&snmp_health_pilot_config_transition($computedGate,false,true)===null
 &&snmp_health_pilot_config_transition($escapedAlias,false,true)===null);
$nestedOnly="<?php return ['decoy'=>['network_snmp'=>['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false]]];";
$missingDirect=str_replace("  'allow_v2c'=>false,\n",'',$legacyConfig);
$expressionBlock=str_replace("),\n);",") + array('polling_enabled'=>true),\n);",$legacyConfig);
$rootExpression="<?php return array('network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false))"
 ." + array('network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>true,'allow_v2c'=>false));";
$rootConditional="<?php return array('network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false))"
 ." == array() ? array('network_snmp'=>array('discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false))"
 ." : array('network_snmp'=>array('discovery_enabled'=>true,'polling_enabled'=>true,'allow_v2c'=>true));";
snmp_pilot_t('only one exact direct returned network block is accepted',
 snmp_health_pilot_config_transition($nestedOnly,false,true)===null
 &&snmp_health_pilot_config_transition($missingDirect,false,true)===null
 &&snmp_health_pilot_config_transition($expressionBlock,false,true)===null
 &&snmp_health_pilot_config_transition($rootExpression,false,true)===null
 &&snmp_health_pilot_config_transition($rootConditional,false,true)===null
 &&snmp_health_pilot_config_kill_polling(str_replace("'polling_enabled'=>false","'polling_enabled'=>true",$rootConditional))===null);

$composed=<<<'PHP'
<?php
$defaults=['from_default'=>['keep'=>true],'network_snmp'=>['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false]];
return ['root_override'=>['keep'=>true]] + array_replace(
    array_replace_recursive($defaults, require __DIR__.'/dynamic-config.php',
        ['network_snmp'=>['discovery_enabled'=>false,'polling_enabled' => false,'allow_v2c'=>false]]),
    array('keep_overlay'=>['nested'=>123]),
    ['endpoint_terminal_delivery'=>['enrollment_scopes'=>[['tenant_id'=>1]]]],
);
PHP;
$composed=str_replace("\r\n","\n",$composed);
file_put_contents($tmp.'/dynamic-config.php',<<<'PHP'
<?php
$GLOBALS['snmp_fixture_require_count']=($GLOBALS['snmp_fixture_require_count']??0)+1;
return ['dynamic'=>['kept'=>true],'root_override'=>['keep'=>false],
    'network_snmp'=>['collector_lease_sec'=>180,'credential_master_key_b64'=>'synthetic-config-fixture']];
PHP);
$composedOn=snmp_health_pilot_config_transition($composed,false,true);
snmp_pilot_t('composed config edits exactly one literal and preserves its dynamic source unevaluated',
 is_string($composedOn)&&$composedOn===str_replace("'polling_enabled' => false","'polling_enabled' => true",$composed)
 &&snmp_health_pilot_config_transition($composedOn,true,false)===$composed
 &&snmp_health_pilot_config_kill_polling($composedOn)===$composed
 &&!isset($GLOBALS['snmp_fixture_require_count']));
$unadapted=str_replace(",\n        ['network_snmp'=>['discovery_enabled'=>false,'polling_enabled' => false,'allow_v2c'=>false]]",'',$composed);
file_put_contents($tmp.'/composed-unadapted.php',$unadapted);
file_put_contents($tmp.'/composed-before.php',$composed);
file_put_contents($tmp.'/composed-after.php',$composedOn??'<?php return [];');
$unadaptedConfig=require $tmp.'/composed-unadapted.php';
$composedBefore=require $tmp.'/composed-before.php';
$composedAfter=require $tmp.'/composed-after.php';
$expectedComposed=$composedBefore;$expectedComposed['network_snmp']['polling_enabled']=true;
snmp_pilot_t('the dark overlay keeps the full typed config identical and activation only changes polling',
 $unadaptedConfig===$composedBefore&&$composedAfter===$expectedComposed
 &&$composedBefore['network_snmp']['polling_enabled']===false
 &&$composedBefore['dynamic']===['kept'=>true]&&$composedBefore['root_override']===['keep'=>true]
 &&$composedBefore['network_snmp']['credential_master_key_b64']==='synthetic-config-fixture'
 &&$composedBefore['endpoint_terminal_delivery']===['enrollment_scopes'=>[['tenant_id'=>1]]]
 &&$GLOBALS['snmp_fixture_require_count']===3);

$late='[\'network_snmp\'=>[\'discovery_enabled\'=>false,\'polling_enabled\'=>false,\'allow_v2c\'=>false]]';
$withLater=str_replace("['endpoint_terminal_delivery'=>['enrollment_scopes'=>[['tenant_id'=>1]]]]",$late,$composed);
$withLeft=str_replace("['root_override'=>['keep'=>true]]",$late,$composed);
snmp_pilot_t('a higher-precedence outer or leading SNMP member prevents editing the inner overlay',
 snmp_health_pilot_config_transition($withLater,false,true)===null
 &&snmp_health_pilot_config_transition($withLeft,false,true)===null
 &&snmp_health_pilot_config_kill_polling($withLater)===null
 &&snmp_health_pilot_config_kill_polling($withLeft)===null);

$unsafeComposed=[
 str_replace(' + array_replace(',' + array_merge(',$composed),
 str_replace(' + array_replace(',' + array_replace_recursive(',$composed),
 str_replace("['endpoint_terminal_delivery'=>['enrollment_scopes'=>[['tenant_id'=>1]]]]",'$dynamicOverride',$composed),
 str_replace("['endpoint_terminal_delivery'=>['enrollment_scopes'=>[['tenant_id'=>1]]]]","...['arbitrary_override']",$composed),
 str_replace("['endpoint_terminal_delivery'=>['enrollment_scopes'=>[['tenant_id'=>1]]]]","[('network_'.'snmp')=>[]]",$composed),
 str_replace("['network_snmp'=>['discovery_enabled'","['network_snmp'=>[],'network_snmp'=>['discovery_enabled'",$composed),
 str_replace("['network_snmp'=>['discovery_enabled'","['unrelated'=>false,'network_snmp'=>['discovery_enabled'",$composed),
 str_replace("'polling_enabled' => false","'polling_enabled' => false || true",$composed),
 str_replace(",'allow_v2c'=>false]]",']]',$composed),
 str_replace(",'allow_v2c'=>false]]",",'allow_v2c'=>false,'unknown_enabled'=>false]]",$composed),
 str_replace("\n);","\n) + ['later'=>[]];",$composed),
 str_replace('<?php','<?php namespace Fixture;', $composed),
 str_replace('<?php','<?php use function Fixture\array_replace;', $composed),
 $unadapted,
];
snmp_pilot_t('composed config rejects dynamic or ambiguous effective gates, aliases and expression tails',
 array_reduce($unsafeComposed,static fn(bool $ok,string $fixture):bool=>$ok
    &&snmp_health_pilot_config_transition($fixture,false,true)===null
    &&snmp_health_pilot_config_kill_polling($fixture)===null,true));

$interpolatedBracketSpoof=<<<'PHP'
<?php
$name='fixture';
return ['network_snmp'=>[
 'discovery_enabled'=>false,
 'polling_enabled'=>false,
 'open'=>"{$name}[",
 'polling_enabled'=>true,
 'close'=>"{$name}]",
 'allow_v2c'=>false,
]];
PHP;
snmp_pilot_t('interpolated bracket text cannot hide a duplicate direct polling gate',
 snmp_health_pilot_config_transition($interpolatedBracketSpoof,false,true)===null
 &&snmp_health_pilot_config_kill_polling($interpolatedBracketSpoof)===null);
$crlfMultibyte=str_replace("\n","\r\n",str_replace("'unchanged'=>'VALUE'","'unchanged'=>'Mañana'",$legacyConfig));
$crlfOn=snmp_health_pilot_config_transition($crlfMultibyte,false,true);
snmp_pilot_t('byte offsets remain exact across CRLF and multibyte text',
 is_string($crlfOn)&&snmp_health_pilot_config_transition($crlfOn,true,false)===$crlfMultibyte);
$legacyDrifted=str_replace(["'discovery_enabled'=>false","'allow_v2c'=>false","'polling_enabled'   => false"],
 ["'discovery_enabled'=>true","'allow_v2c'=>true","'polling_enabled'   => true"],$legacyConfig);
$legacyKilled=snmp_health_pilot_config_kill_polling($legacyDrifted);
snmp_pilot_t('emergency kill preserves a legacy config except for its direct polling token',
 is_string($legacyKilled)
 &&$legacyKilled===str_replace("'polling_enabled'   => true","'polling_enabled'   => false",$legacyDrifted));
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
snmp_pilot_t('raw runtime preflight requires exact health gates, interface-off isolation and the key',
 $runtime['ok']
 &&!snmp_health_pilot_runtime_preflight(['discovery_enabled'=>false,'polling_enabled'=>false,
    'allow_v2c'=>false,'interfaces_enabled'=>true,'credential_master_key_b64'=>$key],false)['ok']
 &&!snmp_health_pilot_runtime_preflight(['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false],false)['ok']);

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
$ongoing=array_replace($state,['kind'=>MP_SNMP_HEALTH_MONITORING_KIND,'duration_hours'=>null,'expires_at'=>null,
 'admission_id'=>str_repeat('a',32)]);
$later=$clock->modify('+7 days');$shortExpiry=$later->modify('+180 seconds');
snmp_pilot_t('ongoing admission survives the old pilot deadline but still uses short operation expiry',
 snmp_health_pilot_window_sanitize($ongoing,$later)===$ongoing
 &&snmp_health_poll_expiry($ongoing,$shortExpiry,$later)===$shortExpiry
 &&snmp_health_pilot_window_deadline($ongoing,$later)===null
 &&snmp_health_poll_expiry($state,$shortExpiry,$later)===null
 &&snmp_health_poll_expiry($ongoing,$later,$later)===null);
snmp_pilot_t('ongoing admission has its own exact identity and scope',
 snmp_health_pilot_window_sanitize(array_replace($state,['duration_hours'=>null,'expires_at'=>null]),$clock)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['duration_hours'=>24]),$clock)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['expires_at'=>$state['expires_at']]),$clock)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['admission_id'=>'bad']),$clock)===null
 &&snmp_health_pilot_window_contract($ongoing,1,1,10,2,$later)===$contracts[0]
 &&snmp_health_pilot_window_contract($ongoing,2,1,10,2,$later)===null
 &&snmp_health_pilot_window_contract($ongoing,1,2,10,2,$later)===null
 &&snmp_health_pilot_window_contract($ongoing,1,1,11,2,$later)===null
 &&snmp_health_pilot_window_contract($ongoing,1,1,10,1,$later)===null);
$retired=array_replace($ongoing,['status'=>'stopping']);
snmp_pilot_t('retired admission preserves Stop scope without permitting new health work',
 snmp_health_pilot_window_sanitize($retired,$later,true,true)===$retired
 &&snmp_health_pilot_window_sanitize($retired,$later)===null
 &&snmp_health_poll_expiry($retired,$shortExpiry,$later)===null
 &&!snmp_health_poll_admission_current($ongoing,$retired,$later)
 &&!snmp_health_poll_admission_current($ongoing,array_replace($ongoing,['admission_id'=>str_repeat('b',32)]),$later)
 &&snmp_health_poll_admission_current($ongoing,$ongoing,$later));
$ongoingConfig=['discovery_enabled'=>false,'polling_enabled'=>true,'allow_v2c'=>false,'credential_master_key_b64'=>$key];
snmp_pilot_t('ongoing preflight accepts only the health-only posture',
 snmp_health_pilot_runtime_preflight($ongoingConfig,true,true)['ok']
 &&array_reduce(['discovery_enabled','allow_v2c','interfaces_enabled','lldp_topology_enabled','alerts_enabled','rules_enabled'],
    static fn(bool $ok,string $gate):bool=>$ok&&!snmp_health_pilot_runtime_preflight(array_replace($ongoingConfig,[$gate=>true]),true,true)['ok'],true));
$canary=['os_name'=>'Microsoft Windows 11','agent_version'=>'1.21.0','capabilities_json'=>'["snmp_collector","snmp_interface_polling","snmp_lldp_topology"]'];
snmp_pilot_t('health accepts the original contract floor and current signed Windows collector',
 snmp_health_pilot_agent_supported($canary)
 &&snmp_health_pilot_agent_supported(array_replace($canary,['agent_version'=>'1.26.24'])));
snmp_pilot_t('health refuses unsupported versions, platforms and missing capabilities',
 array_reduce(['1.20.99','1.26.24-beta.1','1.026.24','1.26','2.0.0',''],static fn(bool $ok,string $version):bool=>
   $ok&&!snmp_health_pilot_agent_supported(array_replace($canary,['agent_version'=>$version])),true)
 &&!snmp_health_pilot_agent_supported(array_replace($canary,['os_name'=>'Ubuntu Linux']))
 &&!snmp_health_pilot_agent_supported(array_replace($canary,['capabilities_json'=>'[]'])));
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
$args=['--tenant-id=1','--client-id=1','--agent-id=10','--target=2:3:1:192.168.0.145'];
$moveArgs=['pilot.php','move-collector','--tenant-id=1','--client-id=1','--from-agent-id=10','--to-agent-id=28',
 '--target=2:3:1:192.168.0.145','--target=3:4:2:192.168.0.51'];
$moveDry=snmp_health_pilot_cli_parse($moveArgs);
$moveApply=snmp_health_pilot_cli_parse([...$moveArgs,'--confirm=MOVE_SNMP_COLLECTORS_TO_REPLACEMENT_AGENT','--source-retired']);
snmp_pilot_t('collector move defaults to dry run and requires its exact confirmation to apply',
 $moveDry!==null&&$moveDry['move']===['to_agent_id'=>28,'source_retired'=>false,'apply'=>false]
 &&$moveDry['spec']['agent_id']==='10'&&count($moveDry['spec']['targets'])===2
 &&$moveApply!==null&&$moveApply['move']===['to_agent_id'=>28,'source_retired'=>true,'apply'=>true]);
snmp_pilot_t('collector move refuses extra, missing, ambiguous and start-only arguments',
 snmp_health_pilot_cli_parse([...$moveArgs,'--confirm=START_ONGOING_SNMPV3_HEALTH_MONITORING'])===null
 &&snmp_health_pilot_cli_parse([...$moveArgs,'--confirm='])===null
 &&snmp_health_pilot_cli_parse([...$moveArgs,'--agent-id=10'])===null
 &&snmp_health_pilot_cli_parse([...$moveArgs,'--to-agent-id=29'])===null
 &&snmp_health_pilot_cli_parse([...$moveArgs,'--source-retired','--source-retired'])===null
 &&snmp_health_pilot_cli_parse([...$moveArgs,'--duration-hours=24'])===null
 &&snmp_health_pilot_cli_parse([...$moveArgs,'--automatic'])===null
 &&snmp_health_pilot_cli_parse(array_values(array_filter($moveArgs,static fn($a)=>$a!=='--to-agent-id=28')))===null
 &&snmp_health_pilot_cli_parse(array_map(static fn($a)=>$a==='--to-agent-id=28'?'--to-agent-id=10':$a,$moveArgs))===null
 &&snmp_health_pilot_cli_parse(array_map(static fn($a)=>$a==='--to-agent-id=28'?'--to-agent-id=0':$a,$moveArgs))===null
 &&snmp_health_pilot_cli_parse(array_values(array_filter($moveArgs,static fn($a)=>!str_starts_with($a,'--target='))))===null
 &&snmp_health_pilot_cli_parse(['pilot.php','audit',...$args,'--source-retired'])===null);
$monitoringStart=['pilot.php','start-monitoring',...$args];
$confirmation='--confirm=START_ONGOING_SNMPV3_HEALTH_MONITORING';
snmp_pilot_t('ongoing monitoring requires a separate explicit start and rejects finite arguments',
 snmp_health_pilot_cli_parse(['pilot.php','audit-monitoring',...$args])!==null
 &&snmp_health_pilot_cli_parse([...$monitoringStart,$confirmation])['spec']['duration_hours']===null
 &&snmp_health_pilot_cli_parse($monitoringStart)===null
 &&snmp_health_pilot_cli_parse([...$monitoringStart,'--confirm=START_BOUNDED_SNMPV3_HEALTH_PILOT'])===null
 &&snmp_health_pilot_cli_parse([...$monitoringStart,$confirmation,'--duration-hours=24'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','start',...$args,'--duration-hours=24',$confirmation])===null);
$order=[];$fallback=snmp_health_pilot_stop_kill_paths(
 static function()use(&$order):bool{$order[]='config';throw new RuntimeException('fixture');},
 static function()use(&$order):bool{$order[]='window';return true;}
);
snmp_pilot_t('stop removes the hard window even when the config kill path fails',
 $order===['config','window']&&!$fallback['polling_off']&&$fallback['active_window_removed']
 &&$fallback['failures']===['polling_gate']);


/* Silent gate drop visibility: the status names exactly what the effective gate refuses. */
require$tmp.'/portal/lib/snmp_monitoring_gate_notice.php';
$gateSwitches=static fn(array$status):array=>array_column($status['blocking'],'switch');
$gateMirrors=static function(array$raw,array$window,array$status):bool{
 $ongoingKind=$window['kind']===MP_SNMP_HEALTH_MONITORING_KIND;
 $ready=!$ongoingKind||snmp_health_pilot_runtime_preflight($raw,true,true,$window)['ok'];
 /* Mirrors snmp_foundation_settings(): consent-scoped scanning rides beside an open ongoing admission. */
 $scoped=$ongoingKind&&($raw['discovery_enabled']??false)===true&&$ready;
 $gate=snmp_foundation_effective_gates(($raw['discovery_enabled']??false)===true,($raw['polling_enabled']??false)===true,
  ($raw['allow_v2c']??false)===true,true,false,$ready,true,$scoped);
 return$status['blocked']===!$gate['polling'];
};
$healthy=snmp_health_monitoring_gate_status($ongoingConfig,$ongoing,false);
snmp_pilot_t('gate status reports a healthy ongoing admission as polling allowed',
 $healthy['admitted']&&!$healthy['blocked']&&$healthy['blocking']===[]&&$healthy['tenant_id']===1&&$healthy['client_id']===1
 &&$healthy['targets']===2&&$gateMirrors($ongoingConfig,$ongoing,$healthy)
 &&$healthy['line']==='snmp-monitoring-gate: polling allowed (ongoing admission tenant=1 client=1 targets=2)');
$none=snmp_health_monitoring_gate_status($ongoingConfig,null,false);
snmp_pilot_t('gate status without an admission blocks nothing and names no tenant',
 !$none['admitted']&&!$none['blocked']&&$none['tenant_id']===null&&$none['line']==='snmp-monitoring-gate: no active admission');
$eachNamed=true;
foreach(['allow_v2c','interfaces_enabled','lldp_topology_enabled']as$switch){
 $raw=array_replace($ongoingConfig,[$switch=>true]);$status=snmp_health_monitoring_gate_status($raw,$ongoing,false);
 $eachNamed=$eachNamed&&$status['admitted']&&$status['blocked']&&$gateSwitches($status)===[$switch]
  &&$status['blocking'][0]['state']===(isset(MP_SNMP_HEALTH_OPT_INS[$switch])?'on_without_opt_in':'on')&&$status['blocking'][0]['label']===MP_SNMP_MONITORING_GATE_LABELS[$switch]
  &&str_contains($status['line'],'blocked by '.$switch.' (')&&$gateMirrors($raw,$ongoing,$status);
 if(!$eachNamed){echo"  switch=$switch\n";break;}
}
snmp_pilot_t('gate status names each blocking network_snmp switch on an ongoing admission',$eachNamed);
/* Every runtime scan is consent-scoped per client, so the scanning switch alone never blocks health. */
$scanRaw=array_replace($ongoingConfig,['discovery_enabled'=>true]);$scanStatus=snmp_health_monitoring_gate_status($scanRaw,$ongoing,false);
snmp_pilot_t('scanning on beside an ongoing admission without a file opt-in leaves health polling allowed',
 $scanStatus['admitted']&&!$scanStatus['blocked']&&$scanStatus['blocking']===[]&&$gateMirrors($scanRaw,$ongoing,$scanStatus)
 &&snmp_health_pilot_runtime_preflight($scanRaw,true,true,$ongoing)['ok']&&!snmp_health_pilot_runtime_preflight($scanRaw,false,false)['ok']);
$keyless=$ongoingConfig;unset($keyless['credential_master_key_b64']);$keyStatus=snmp_health_monitoring_gate_status($keyless,$ongoing,false);
$pollingOff=snmp_health_monitoring_gate_status(array_replace($ongoingConfig,['polling_enabled'=>false]),$ongoing,false);
$unsetDiscovery=$ongoingConfig;unset($unsetDiscovery['discovery_enabled']);$unsetStatus=snmp_health_monitoring_gate_status($unsetDiscovery,$ongoing,false);
snmp_pilot_t('gate status names a missing key, polling off and a switch that is not literally off',
 $keyStatus['blocked']&&$gateSwitches($keyStatus)===['credential_master_key_b64']&&$keyStatus['blocking'][0]['state']==='missing'
 &&$pollingOff['blocked']&&$gateSwitches($pollingOff)===['polling_enabled']&&$pollingOff['blocking'][0]['state']==='off'
 &&$unsetStatus['blocked']&&$gateSwitches($unsetStatus)===['discovery_enabled']&&$unsetStatus['blocking'][0]['state']==='not_off'
 &&$gateMirrors($keyless,$ongoing,$keyStatus)&&$gateMirrors($unsetDiscovery,$ongoing,$unsetStatus));
$several=snmp_health_monitoring_gate_status(array_replace($ongoingConfig,
 ['discovery_enabled'=>true,'allow_v2c'=>true,'interfaces_enabled'=>true,'lldp_topology_enabled'=>true,'rules_enabled'=>true]),$ongoing,false);
snmp_pilot_t('gate status lists every blocking switch together in a fixed order',
 $gateSwitches($several)===['allow_v2c','interfaces_enabled','lldp_topology_enabled']
 &&str_contains($several['line'],'blocked by allow_v2c,interfaces_enabled,lldp_topology_enabled (')
 &&$several['warnings'][0]['switch']==='rules_enabled'&&$several['warnings'][0]['state']==='on_without_opt_in');
$pilotRaw=array_replace($ongoingConfig,['interfaces_enabled'=>true]);$pilotStatus=snmp_health_monitoring_gate_status($pilotRaw,$state,false);
$pilotDiscovery=array_replace($ongoingConfig,['discovery_enabled'=>true]);$pilotBlocked=snmp_health_monitoring_gate_status($pilotDiscovery,$state,false);
snmp_pilot_t('bounded pilot status keeps the unchanged pilot gate semantics',
 !$pilotStatus['blocked']&&$gateMirrors($pilotRaw,$state,$pilotStatus)
 &&$pilotBlocked['blocked']&&$gateSwitches($pilotBlocked)===['discovery_enabled']&&$gateMirrors($pilotDiscovery,$state,$pilotBlocked)
 &&str_contains($pilotBlocked['line'],'bounded pilot admission'));
$stopped=snmp_health_monitoring_gate_status($ongoingConfig,$ongoing,true);
snmp_pilot_t('an unfinished Stop is reported without exposing any admission owner',
 $stopped['blocked']&&!$stopped['admitted']&&$stopped['tenant_id']===null&&$gateSwitches($stopped)===['stop_requested']
 &&str_starts_with($stopped['line'],'snmp-monitoring-gate: blocked by stop_requested'));
$blockedStatus=snmp_health_monitoring_gate_status(array_replace($ongoingConfig,['interfaces_enabled'=>true]),$ongoing,false);
$admin=['role'=>'admin'];$tech=['role'=>'technician'];
snmp_pilot_t('the notice is admin-only and scoped to the owning tenant and client',
 snmp_monitoring_gate_notice_visible($blockedStatus,$admin,1)
 &&snmp_monitoring_gate_notice_visible($blockedStatus,$admin,1,1)
 &&!snmp_monitoring_gate_notice_visible($blockedStatus,$tech,1)
 &&!snmp_monitoring_gate_notice_visible($blockedStatus,$admin,2)
 &&!snmp_monitoring_gate_notice_visible($blockedStatus,$admin,1,2)
 &&!snmp_monitoring_gate_notice_visible($healthy,$admin,1)
 &&!snmp_monitoring_gate_notice_visible($stopped,$admin,1)
 &&snmp_monitoring_gate_notice($tech,1,null,$blockedStatus)===null
 &&snmp_monitoring_gate_notice($admin,1,1,$blockedStatus)===$blockedStatus
 &&snmp_monitoring_gate_notice($admin,2,null,$blockedStatus)===null);
ob_start();render_snmp_monitoring_gate_notice($blockedStatus);$noticeHtml=(string)ob_get_clean();
ob_start();render_snmp_monitoring_gate_notice(null);$emptyHtml=(string)ob_get_clean();
snmp_pilot_t('the notice says checks are not running and names the switch',
 str_contains($noticeHtml,'role="alert"')&&str_contains($noticeHtml,'Network health checks are not running')
 &&str_contains($noticeHtml,'Port listing (interfaces_enabled)</strong> is on')&&str_contains($noticeHtml,'2 network devices')
 &&$emptyHtml==='');


/* Port listing beside ongoing monitoring: an explicit per-device opt-in inside the admission. */
$withIf=array_replace($ongoing,['interfaces_device_ids'=>[1]]);
snmp_pilot_t('an ongoing admission may carry a canonical per-device interface opt-in',
 snmp_health_pilot_window_sanitize($withIf,$later)===$withIf
 &&snmp_health_admission_opt_in($withIf,'interfaces_enabled',$later)===[1]
 &&snmp_health_admission_opt_in($ongoing,'interfaces_enabled',$later)===[]
 &&snmp_health_admission_opt_in($withIf,'unknown_enabled',$later)===[]
 &&snmp_health_pilot_window_sanitize(array_replace($withIf,['interfaces_device_ids'=>[1,2]]),$later)!==null);
snmp_pilot_t('a malformed, empty, unsorted, foreign or pilot interface opt-in fails the admission closed',
 snmp_health_pilot_window_sanitize(array_replace($withIf,['interfaces_device_ids'=>[]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($withIf,['interfaces_device_ids'=>[2,1]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($withIf,['interfaces_device_ids'=>[1,1]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($withIf,['interfaces_device_ids'=>[3]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($withIf,['interfaces_device_ids'=>['1']]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($withIf,['interfaces_device_ids'=>1]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($state,['interfaces_device_ids'=>[1]]),$clock)===null);
$builtIf=snmp_health_admission_with_opt_in($ongoing,'interfaces_enabled',[2,1],$later);
snmp_pilot_t('opt-in edits are canonical and removable, and never change the health core',
 $builtIf!==null&&$builtIf['interfaces_device_ids']===[1,2]
 &&snmp_health_admission_with_opt_in($builtIf,'interfaces_enabled',[],$later)===$ongoing
 &&snmp_health_admission_with_opt_in($ongoing,'interfaces_enabled',[9],$later)===null
 &&snmp_health_admission_with_opt_in($state,'interfaces_enabled',[1],$clock)===null
 &&snmp_health_admission_core($builtIf)===$ongoing);
snmp_pilot_t('an in-flight health generation stays current when only the opt-in changes',
 snmp_health_poll_admission_current($ongoing,$withIf,$later)
 &&snmp_health_poll_admission_current($withIf,$ongoing,$later)
 &&!snmp_health_poll_admission_current($withIf,array_replace($withIf,['admission_id'=>str_repeat('c',32)]),$later)
 &&!snmp_health_poll_admission_current($withIf,array_replace($withIf,['interfaces_device_ids'=>[9]]),$later));
$ifOn=array_replace($ongoingConfig,['interfaces_enabled'=>true]);
snmp_pilot_t('preflight accepts interfaces beside ongoing health only with an admission opt-in',
 snmp_health_pilot_runtime_preflight($ifOn,true,true,$withIf)['ok']
 &&snmp_health_pilot_runtime_preflight($ifOn,true,true,$withIf)['interfaces_opted_in']===1
 &&!snmp_health_pilot_runtime_preflight($ifOn,true,true,$ongoing)['ok']
 &&!snmp_health_pilot_runtime_preflight($ifOn,true,true)['ok']
 &&!snmp_health_pilot_runtime_preflight($ifOn,true,false,$withIf)['ok']
 &&!snmp_health_pilot_runtime_preflight($ifOn,true,true,$state)['ok']
 &&!snmp_health_pilot_runtime_preflight($ifOn,true,true,array_replace($withIf,['status'=>'stopping']))['ok']
 &&!snmp_health_pilot_runtime_preflight(array_replace($ifOn,['lldp_topology_enabled'=>true]),true,true,$withIf)['ok']
 &&snmp_health_pilot_runtime_preflight($ongoingConfig,true,true,$withIf)['ok']);
snmp_pilot_t('start-monitoring stays strict: no admission means interfaces must be off',
 !snmp_health_pilot_runtime_preflight(array_replace($ifOn,['polling_enabled'=>false]),false,true)['ok']
 &&snmp_health_pilot_runtime_preflight(array_replace($ongoingConfig,['polling_enabled'=>false]),false,true)['ok']);
$optedStatus=snmp_health_monitoring_gate_status($ifOn,$withIf,false);
$unoptedStatus=snmp_health_monitoring_gate_status($ifOn,$ongoing,false);
snmp_pilot_t('gate status lets opted-in interfaces through and names a switch with no opt-in',
 !$optedStatus['blocked']&&$optedStatus['blocking']===[]
 &&$unoptedStatus['blocked']&&$gateSwitches($unoptedStatus)===['interfaces_enabled']
 &&$unoptedStatus['blocking'][0]['state']==='on_without_opt_in'&&$gateMirrors($ifOn,$withIf,$optedStatus));

$extraConfig="<?php\nreturn [\n 'network_snmp'=>[\n  'discovery_enabled'=>false,\n  'polling_enabled'=>true,\n  'interfaces_enabled' => false, // port listing\n  'allow_v2c'=>false,\n  'credential_master_key_b64'=>'not-touched',\n ],\n];\n";
$extraOn=snmp_health_pilot_config_extra_transition($extraConfig,'interfaces_enabled',false,true);
snmp_pilot_t('the extra switch edit changes one literal and round-trips every other byte',
 is_string($extraOn)&&$extraOn===str_replace("'interfaces_enabled' => false","'interfaces_enabled' => true",$extraConfig)
 &&snmp_health_pilot_config_extra_transition($extraOn,'interfaces_enabled',true,false)===$extraConfig
 &&snmp_health_pilot_config_literals($extraOn)['polling_enabled']['value']===true);
/* Discovery may be on beside health by its own opt-in; the controller's runtime-after check decides. */
snmp_pilot_t('switching an extra on needs polling on and v2c off; switching it off works in any drift',
 snmp_health_pilot_config_extra_transition(str_replace("'polling_enabled'=>true","'polling_enabled'=>false",$extraConfig),'interfaces_enabled',false,true)===null
 &&is_string(snmp_health_pilot_config_extra_transition(str_replace("'discovery_enabled'=>false","'discovery_enabled'=>true",$extraConfig),'interfaces_enabled',false,true))
 &&snmp_health_pilot_config_extra_transition(str_replace("'allow_v2c'=>false","'allow_v2c'=>true",$extraConfig),'interfaces_enabled',false,true)===null
 &&snmp_health_pilot_config_extra_transition($extraConfig,'interfaces_enabled',true,false)===null
 &&snmp_health_pilot_config_extra_transition($extraConfig,'rules_enabled',false,true)===null
 &&is_string(snmp_health_pilot_config_extra_transition(str_replace("'discovery_enabled'=>false","'discovery_enabled'=>true",$extraOn),'interfaces_enabled',true,false)));
$dupExtra=str_replace("'allow_v2c'=>false,","'allow_v2c'=>false,\n  'interfaces_enabled'=>true,",$extraConfig);
$exprExtra=str_replace("'interfaces_enabled' => false","'interfaces_enabled' => getenv('X')==='1'",$extraConfig);
snmp_pilot_t('an ambiguous extra switch is never editable but never breaks the core parse or Stop',
 snmp_health_pilot_config_extra_transition($dupExtra,'interfaces_enabled',true,false)===null
 &&snmp_health_pilot_config_extra_transition($exprExtra,'interfaces_enabled',false,true)===null
 &&snmp_health_pilot_config_literals($dupExtra)!==null&&!isset(snmp_health_pilot_config_literals($dupExtra)['interfaces_enabled'])
 &&is_string(snmp_health_pilot_config_kill_polling($dupExtra))&&is_string(snmp_health_pilot_config_kill_polling($exprExtra))
 &&snmp_health_pilot_config_extra_transition(str_replace("  'interfaces_enabled' => false, // port listing\n",'',$extraConfig),'interfaces_enabled',false,true)===null);
$composedExtra="<?php\n\$CONFIG=[];\nreturn ['db'=>[]] + array_replace(array_replace_recursive(\$CONFIG, require __DIR__.'/base.php', ['network_snmp'=>['discovery_enabled'=>false,'polling_enabled'=>true,'allow_v2c'=>false,'interfaces_enabled'=>false]]), ['app'=>[]]);\n";
$composedOn=snmp_health_pilot_config_extra_transition($composedExtra,'interfaces_enabled',false,true);
snmp_pilot_t('a composed config may carry the extra switch in its gate overlay',
 is_string($composedOn)&&str_contains($composedOn,"'interfaces_enabled'=>true]")
 &&snmp_health_pilot_config_kill_polling($composedOn)!==null
 &&snmp_health_pilot_config_literals(str_replace("'interfaces_enabled'=>false","'unknown_enabled'=>false",$composedExtra))===null);
$insertedAlerts=snmp_health_pilot_config_extra_transition($composedExtra,'alerts_enabled',false,true);
$insertedBoth=snmp_health_pilot_config_extra_transition($insertedAlerts,'rules_enabled',false,true);
$removedRules=snmp_health_pilot_config_extra_transition($insertedBoth,'rules_enabled',true,false);
snmp_pilot_t('missing notification literals are inserted only in the parsed overlay and disable restores exact original bytes',
 $insertedAlerts!==null&&$insertedBoth!==null&&$removedRules===$insertedAlerts
 &&snmp_health_pilot_config_extra_transition($removedRules,'alerts_enabled',true,false)===$composedExtra
 &&snmp_health_pilot_config_extra_transition(
    snmp_health_pilot_config_extra_transition($insertedBoth,'alerts_enabled',true,false),'rules_enabled',true,false)===$composedExtra
 &&snmp_health_pilot_config_kill_polling($insertedBoth)!==null
 &&snmp_health_pilot_config_extra_transition($config,'alerts_enabled',false,true)===null
 &&snmp_health_pilot_config_extra_transition($withLater,'alerts_enabled',false,true)===null
 &&snmp_health_pilot_config_extra_transition($withLeft,'alerts_enabled',false,true)===null);
$crlfOverlay=str_replace("\n","\r\n",$composedExtra);
$crlfAlerts=snmp_health_pilot_config_extra_transition($crlfOverlay,'alerts_enabled',false,true);
snmp_pilot_t('inserted literal inverse preserves CRLF and refuses a changed ownership tag',
 snmp_health_pilot_config_extra_transition($crlfAlerts,'alerts_enabled',true,false)===$crlfOverlay
 &&snmp_health_pilot_config_extra_transition(str_replace("'alerts_enabled'=>true,","'alerts_enabled' =>true,",$crlfAlerts),
    'alerts_enabled',true,false)===null);

$scopeArgs=['--tenant-id=1','--client-id=1','--agent-id=10','--target=2:3:1:192.168.0.145'];
snmp_pilot_t('the interface steps need their own typed confirmation and at least one target',
 snmp_health_pilot_cli_parse(['pilot.php','enable-interfaces',...$scopeArgs,'--confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'])!==null
 &&snmp_health_pilot_cli_parse(['pilot.php','disable-interfaces',...$scopeArgs,'--confirm=DISABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'])!==null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-interfaces',...$scopeArgs])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-interfaces',...$scopeArgs,'--confirm=DISABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-interfaces',...$scopeArgs,'--confirm=START_ONGOING_SNMPV3_HEALTH_MONITORING'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-interfaces','--tenant-id=1','--client-id=1','--agent-id=10','--confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-interfaces',...$scopeArgs,'--duration-hours=24','--confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-interfaces',...$scopeArgs,'--automatic','--confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','start-monitoring',...$scopeArgs,'--confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'])===null);
$liveOngoing=array_replace($ongoing,['started_at'=>'2026-08-14T11:00:00Z']);
$oneTarget=['tenant_id'=>1,'client_id'=>1,'agent_id'=>10,'targets'=>[['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145']]];
$bothTargets=['tenant_id'=>1,'client_id'=>1,'agent_id'=>10,'targets'=>$spec['targets']];
snmp_pilot_t('the step scope must be exact admitted targets of an active ongoing admission',
 snmp_health_extra_scope_device_ids($liveOngoing,$oneTarget)===[1]
 &&snmp_health_extra_scope_device_ids($liveOngoing,$bothTargets)===[1,2]
 &&snmp_health_extra_scope_device_ids($liveOngoing,$oneTarget,true)===null
 &&snmp_health_extra_scope_device_ids($liveOngoing,$bothTargets,true)===[1,2]
 &&snmp_health_extra_scope_device_ids($liveOngoing,array_replace($oneTarget,['agent_id'=>11]))===null
 &&snmp_health_extra_scope_device_ids($liveOngoing,array_replace($oneTarget,['client_id'=>2]))===null
 &&snmp_health_extra_scope_device_ids($liveOngoing,['tenant_id'=>1,'client_id'=>1,'agent_id'=>10,
   'targets'=>[['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.146']]])===null
 &&snmp_health_extra_scope_device_ids($state,$oneTarget)===null
 &&snmp_health_extra_scope_device_ids(null,$oneTarget)===null
 &&snmp_health_extra_scope_device_ids(array_replace($liveOngoing,['status'=>'stopping']),$oneTarget)===null);


/* Link mapping beside ongoing monitoring: its own opt-in, independent of port listing. */
$withLldp=array_replace($ongoing,['lldp_device_ids'=>[2]]);
$withBoth=snmp_health_admission_with_opt_in($withIf,'lldp_topology_enabled',[2],$later);
snmp_pilot_t('an ongoing admission may carry its own canonical LLDP opt-in beside the interface one',
 snmp_health_pilot_window_sanitize($withLldp,$later)===$withLldp
 &&snmp_health_admission_opt_in($withLldp,'lldp_topology_enabled',$later)===[2]
 &&snmp_health_admission_opt_in($withLldp,'interfaces_enabled',$later)===[]
 &&$withBoth!==null&&array_keys($withBoth)===array_merge(array_keys($ongoing),['interfaces_device_ids','lldp_device_ids'])
 &&snmp_health_pilot_window_sanitize(array_replace($withLldp,['lldp_device_ids'=>[]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($withLldp,['lldp_device_ids'=>[7]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($state,['lldp_device_ids'=>[2]]),$clock)===null
 &&snmp_health_admission_core($withBoth)===$ongoing
 &&snmp_health_poll_admission_current($ongoing,$withBoth,$later));
$lldpOn=array_replace($ongoingConfig,['lldp_topology_enabled'=>true]);
$lldpRulesOn=array_replace($lldpOn,['rules_enabled'=>true]);
$lldpRulesPre=snmp_health_pilot_runtime_preflight($lldpRulesOn,true,true,$withBoth);
$lldpRulesGate=snmp_health_monitoring_gate_status($lldpRulesOn,$withBoth,false);
snmp_pilot_t('preflight accepts LLDP beside ongoing health only with its own opt-in and never needs interfaces',
 snmp_health_pilot_runtime_preflight($lldpOn,true,true,$withLldp)['ok']
 &&snmp_health_pilot_runtime_preflight($lldpOn,true,true,$withLldp)['lldp_opted_in']===1
 &&!snmp_health_pilot_runtime_preflight($lldpOn,true,true,$withIf)['ok']
 &&!snmp_health_pilot_runtime_preflight($lldpOn,true,true)['ok']
 &&!snmp_health_pilot_runtime_preflight($lldpOn,true,false,$withLldp)['ok']
 &&!snmp_health_pilot_runtime_preflight(array_replace($lldpOn,['interfaces_enabled'=>true]),true,true,$withLldp)['ok']
 &&snmp_health_pilot_runtime_preflight(array_replace($lldpOn,['interfaces_enabled'=>true]),true,true,$withBoth)['ok']
 &&$lldpRulesPre['ok']&&!$lldpRulesPre['rules_ok']&&$lldpRulesPre['rules_opted_in']===0
 &&!$lldpRulesGate['blocked']&&$lldpRulesGate['blocking']===[]&&$lldpRulesGate['warnings']===[
  ['switch'=>'rules_enabled','label'=>MP_SNMP_MONITORING_GATE_LABELS['rules_enabled'],'state'=>'on_without_opt_in']]);
snmp_pilot_t('one operation\'s opt-in never admits another operation',
 snmp_health_extra_window_admits($withLldp,'lldp_topology_enabled',2,$later)
 &&!snmp_health_extra_window_admits($withLldp,'lldp_topology_enabled',1,$later)
 &&!snmp_health_extra_window_admits($withLldp,'interfaces_enabled',2,$later)
 &&!snmp_health_extra_window_admits($withIf,'lldp_topology_enabled',1,$later)
 &&!snmp_health_extra_window_admits($withLldp,'rules_enabled',2,$later)
 &&snmp_health_extra_window_admits($state,'lldp_topology_enabled',1,$clock)
 &&!snmp_health_extra_window_admits($state,'lldp_topology_enabled',1,new DateTimeImmutable('2026-08-15T11:00:00Z')));
$lldpStatus=snmp_health_monitoring_gate_status($lldpOn,$ongoing,false);
snmp_pilot_t('gate status names LLDP on without its opt-in and lets an opted-in LLDP through',
 $lldpStatus['blocked']&&$gateSwitches($lldpStatus)===['lldp_topology_enabled']
 &&$lldpStatus['blocking'][0]['state']==='on_without_opt_in'
 &&!snmp_health_monitoring_gate_status($lldpOn,$withLldp,false)['blocked']);
$acq=new DateTimeImmutable('2026-08-20T00:00:00Z');
$capAt=static fn(int$s):?string=>($e=snmp_health_extra_lease_expiry($ongoing,$acq->modify("+$s seconds"),$acq,180,300))===null?null:$e->format('H:i:s');
snmp_pilot_t('an extra lease never outlives its total cap from the claim, and a pilot never its deadline',
 $capAt(0)==='00:03:00'&&$capAt(100)==='00:04:40'&&$capAt(250)==='00:05:00'&&$capAt(299)==='00:05:00'
 &&$capAt(300)===null&&$capAt(400)===null
 &&snmp_health_extra_lease_expiry($ongoing,$acq,$acq->modify('+1 second'),180,300)===null
 &&snmp_health_extra_lease_expiry($retired,$acq,$acq,180,300)===null
 &&snmp_health_extra_lease_expiry($state,new DateTimeImmutable('2026-08-15T10:59:00Z'),
   new DateTimeImmutable('2026-08-15T10:58:00Z'),180,300)?->format('Y-m-d\TH:i:s\Z')==='2026-08-15T11:00:00Z');
$lldpConfig=str_replace("  'allow_v2c'=>false,\n","  'allow_v2c'=>false,\n  'lldp_topology_enabled'=>false,\n",$extraConfig);
$lldpConfigOn=snmp_health_pilot_config_extra_transition($lldpConfig,'lldp_topology_enabled',false,true);
snmp_pilot_t('the LLDP switch edit changes only its literal and leaves the interface literal alone',
 is_string($lldpConfigOn)&&$lldpConfigOn===str_replace("'lldp_topology_enabled'=>false","'lldp_topology_enabled'=>true",$lldpConfig)
 &&snmp_health_pilot_config_literals($lldpConfigOn)['interfaces_enabled']['value']===false
 &&snmp_health_pilot_config_extra_transition($lldpConfigOn,'lldp_topology_enabled',true,false)===$lldpConfig
 &&snmp_health_pilot_config_extra_transition($extraConfig,'lldp_topology_enabled',false,true)===null);
snmp_pilot_t('the LLDP steps need their own typed confirmation',
 snmp_health_pilot_cli_parse(['pilot.php','enable-lldp',...$scopeArgs,'--confirm=ENABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES'])!==null
 &&snmp_health_pilot_cli_parse(['pilot.php','disable-lldp',...$scopeArgs,'--confirm=DISABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES'])!==null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-lldp',...$scopeArgs,'--confirm=ENABLE_SNMP_INTERFACES_FOR_ADMITTED_DEVICES'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-interfaces',...$scopeArgs,'--confirm=ENABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-lldp',...$scopeArgs])===null
 &&MP_SNMP_HEALTH_EXTRA_MODES['enable-lldp']['audit']==='snmp_lldp_enabled'
 &&MP_SNMP_HEALTH_EXTRA_MODES['disable-lldp']['audit']==='snmp_lldp_disabled');
/* Notification opt-ins: strict start, separate evidence windows, no lost in-flight health. */
$withAlerts=snmp_health_admission_with_opt_in($ongoing,'alerts_enabled',[1],$later);
$withRules=snmp_health_admission_with_opt_in($builtIf,'rules_enabled',[2],$later);
$withNotifications=snmp_health_admission_with_opt_in($withRules,'alerts_enabled',[1],$later);
foreach(['alerts_enabled'=>'alerts','rules_enabled'=>'rules']as$switch=>$name){
 $window=$name==='alerts'?$withAlerts:$withRules;
 $raw=array_replace($ongoingConfig,[$switch=>true]);if($name==='rules')$raw['interfaces_enabled']=true;
 $pre=snmp_health_pilot_runtime_preflight($raw,true,true,$window);
 snmp_pilot_t($name.' opt-in is reported; start/audit and malformed booleans stay strict',
  $window!==null&&$pre['ok']&&$pre[$name.'_ok']&&!$pre[$name.'_off']&&$pre[$name.'_opted_in']===1
  &&!snmp_health_pilot_runtime_preflight($raw,true,true)['ok']
  &&!snmp_health_pilot_runtime_preflight($raw,true,false,$window)['ok']
  &&!snmp_health_pilot_runtime_preflight($raw,true,true,$state)['ok']
  &&!snmp_health_pilot_runtime_preflight(array_replace($raw,[$switch=>'true']),true,true,$window)['ok']
  &&snmp_health_pilot_runtime_preflight($ongoingConfig,true,true,$window)['ok']);
 $unoptedRaw=array_replace($ongoingConfig,[$switch=>true]);
 $unopted=snmp_health_monitoring_gate_status($unoptedRaw,$ongoing,false);
 $unoptedPre=snmp_health_pilot_runtime_preflight($unoptedRaw,true,true,$ongoing);
 snmp_pilot_t($name.' without an opt-in warns without blocking or cancelling admitted health',
  !$unopted['blocked']&&$unopted['blocking']===[]&&$unopted['warnings']===[
   ['switch'=>$switch,'label'=>MP_SNMP_MONITORING_GATE_LABELS[$switch],'state'=>'on_without_opt_in']]
  &&$unoptedPre['ok']&&!$unoptedPre[$name.'_ok']&&$unoptedPre[$name.'_opted_in']===0
  &&str_contains($unopted['line'],$switch.' warning: on_without_opt_in (health polling unaffected)')
  &&$gateMirrors($unoptedRaw,$ongoing,$unopted)
  &&!snmp_health_pilot_runtime_preflight(array_replace($unoptedRaw,[$switch=>'true']),true,true,$ongoing)['ok']
  &&!snmp_health_monitoring_gate_status($raw,$window,false)['blocked']
  &&snmp_health_poll_admission_current($ongoing,$window,$later));
 $off=snmp_health_admission_with_opt_in($window,$switch,[],$later);
 snmp_pilot_t($name.' opt-in is removable and requires a valid paired evidence start',
  !isset($off[$name.'_device_ids'])&&!isset($off[$name.'_started_at'])
  &&snmp_health_pilot_window_sanitize(array_replace($window,[$name.'_started_at'=>'bad']),$later)===null
  &&snmp_health_pilot_window_sanitize(array_replace($ongoing,[$name.'_device_ids'=>[1]]),$later)===null
  &&snmp_health_pilot_window_sanitize(array_replace($window,[$name.'_device_ids'=>[9]]),$later)===null
  &&snmp_health_pilot_window_sanitize(array_replace($window,[$name.'_started_at'=>$later->modify('+1 second')->format('Y-m-d\TH:i:s\Z')]),$later)===null);
 foreach(['enable','disable']as$action){
  $mode=$action.'-'.$name;$confirm=strtoupper($action).'_SNMP_'.strtoupper($name).'_FOR_ADMITTED_DEVICES';
  snmp_pilot_t($mode.' requires exactly its typed confirmation and target scope',
   snmp_health_pilot_cli_parse(['pilot.php',$mode,...$scopeArgs,'--confirm='.$confirm])!==null
   &&snmp_health_pilot_cli_parse(['pilot.php',$mode,...$scopeArgs])===null
   &&snmp_health_pilot_cli_parse(['pilot.php',$mode,...$scopeArgs,'--confirm=ENABLE_SNMP_LLDP_FOR_ADMITTED_DEVICES'])===null
   &&snmp_health_pilot_cli_parse(['pilot.php',$mode,...$scopeArgs,'--duration-hours=24','--confirm='.$confirm])===null
   &&snmp_health_pilot_cli_parse(['pilot.php',$mode,'--tenant-id=1','--client-id=1','--agent-id=10','--confirm='.$confirm])===null);
 }
 $source=str_replace("'interfaces_enabled' => false","'".$switch."' => false",$extraConfig);
 $switched=snmp_health_pilot_config_extra_transition($source,$switch,false,true);
 snmp_pilot_t($name.' controller changes one literal and preserves the rest of the config',
  is_string($switched)&&snmp_health_pilot_config_extra_transition($switched,$switch,true,false)===$source);
 $mixedCase=str_replace("'".$switch."' => false","'".$switch."' => FaLsE",$source);
 $mixedCaseOn=snmp_health_pilot_config_extra_transition($mixedCase,$switch,false,true);
 snmp_pilot_t($name.' inverse restores the exact spelling of a pre-existing false literal',
  is_string($mixedCaseOn)&&snmp_health_pilot_config_extra_transition($mixedCaseOn,$switch,true,false)===$mixedCase);
}
snmp_pilot_t('rules need interface admission for every rule device, then both switches may run with alerts',
 snmp_health_admission_with_opt_in($ongoing,'rules_enabled',[1],$later)===null
 &&snmp_health_admission_with_opt_in($withIf,'rules_enabled',[2],$later)===null
 &&snmp_health_admission_with_opt_in($withRules,'interfaces_enabled',[],$later)===null
 &&snmp_health_pilot_runtime_preflight(array_replace($ongoingConfig,['rules_enabled'=>true]),true,true,$withRules)['ok']
 &&snmp_health_pilot_runtime_preflight(array_replace($ongoingConfig,
  ['interfaces_enabled'=>true,'rules_enabled'=>true,'alerts_enabled'=>true]),true,true,$withNotifications)['ok']);

$missingInterfaces=snmp_health_monitoring_gate_status(array_replace($ongoingConfig,['rules_enabled'=>true]),$withRules,false);
snmp_pilot_t('rules report a non-blocking interface warning when opted in but collection is off',
 !$missingInterfaces['blocked']&&$missingInterfaces['blocking']===[]&&$missingInterfaces['warnings'][0]['state']==='interfaces_required'
 &&str_contains(snmp_monitoring_gate_state_words('interfaces_required'),'port listing'));
foreach([false,true,null]as$interfaceSwitch)foreach([false,true]as$alertSwitch)foreach([false,true]as$ruleSwitch){
 $raw=array_replace($ongoingConfig,['interfaces_enabled'=>$interfaceSwitch,'alerts_enabled'=>$alertSwitch,'rules_enabled'=>$ruleSwitch]);
 if($interfaceSwitch===null)unset($raw['interfaces_enabled']);
 $pre=snmp_health_pilot_runtime_preflight($raw,true,true,$withNotifications);
 $gate=snmp_health_monitoring_gate_status($raw,$withNotifications,false);
 snmp_pilot_t('health truth table with notification opt-ins: '.json_encode([$interfaceSwitch,$alertSwitch,$ruleSwitch]),
  $pre['ok']&&$pre['alerts_ok']&&$pre['rules_ok']&&!$gate['blocked']
  &&count($gate['warnings'])===($ruleSwitch&&$interfaceSwitch!==true?1:0));
}
foreach([false,true]as$alertSwitch)foreach([false,true]as$ruleSwitch){
 $raw=array_replace($ongoingConfig,['alerts_enabled'=>$alertSwitch,'rules_enabled'=>$ruleSwitch]);
 $pre=snmp_health_pilot_runtime_preflight($raw,true,true,$ongoing);
 $gate=snmp_health_monitoring_gate_status($raw,$ongoing,false);
 snmp_pilot_t('health truth table without notification opt-ins: '.json_encode([$alertSwitch,$ruleSwitch]),
  $pre['ok']&&$pre['alerts_ok']===!$alertSwitch&&$pre['rules_ok']===!$ruleSwitch
  &&!$gate['blocked']&&$gate['blocking']===[]&&$gateMirrors($raw,$ongoing,$gate)
  &&count($gate['warnings'])===(int)$alertSwitch+(int)$ruleSwitch
  &&snmp_health_pilot_runtime_preflight($raw,true,true)['ok']===(!$alertSwitch&&!$ruleSwitch)
  &&snmp_health_pilot_runtime_preflight(array_replace($raw,['polling_enabled'=>false]),false,true)['ok']===(!$alertSwitch&&!$ruleSwitch));
}
/* A present but refused admission file must never read as "no admission": health is off. */

$forged=array_replace($ongoing,['interfaces_device_ids'=>[9]]);
$forgedOwner=snmp_health_pilot_refused_state_owner($forged);
$unreadable=snmp_health_monitoring_gate_status($ongoingConfig,snmp_health_pilot_window_sanitize($forged,$later),false,$forgedOwner);
snmp_pilot_t('a refused admission file blocks, names itself and keeps its claimed owner for scoping',
 snmp_health_pilot_window_sanitize($forged,$later)===null&&$forgedOwner===['tenant_id'=>1,'client_id'=>1]
 &&$unreadable['blocked']&&$unreadable['admission_unreadable']&&!$unreadable['admitted']
 &&$gateSwitches($unreadable)===['admission_unreadable']&&$unreadable['blocking'][0]['state']==='unreadable'
 &&$unreadable['tenant_id']===1&&$unreadable['client_id']===1
 &&str_starts_with($unreadable['line'],'snmp-monitoring-gate: blocked by admission_unreadable')
 &&str_contains($unreadable['line'],'tenant=1 client=1'));
$unknownOwner=snmp_health_monitoring_gate_status($ongoingConfig,null,false,snmp_health_pilot_refused_state_owner(['tenant_id'=>'1']));
snmp_pilot_t('a refused file with no usable owner still blocks in the audit line but shows on no page',
 $unknownOwner['blocked']&&$unknownOwner['tenant_id']===null&&str_contains($unknownOwner['line'],'tenant=unknown client=unknown')
 &&!snmp_monitoring_gate_notice_visible($unknownOwner,$admin,1)
 &&snmp_health_pilot_refused_state_owner(['tenant_id'=>0,'client_id'=>-1])===['tenant_id'=>null,'client_id'=>null]);
snmp_pilot_t('a valid admission or a Stop takes precedence over a refused-file peek',
 !snmp_health_monitoring_gate_status($ongoingConfig,$ongoing,false,$forgedOwner)['admission_unreadable']
 &&snmp_health_monitoring_gate_status($ongoingConfig,null,true,$forgedOwner)['blocking'][0]['switch']==='stop_requested'
 &&snmp_health_monitoring_gate_status($ongoingConfig,null,false,null)['line']==='snmp-monitoring-gate: no active admission');
snmp_pilot_t('the unreadable-admission notice reaches only the owning tenant and client admins',
 snmp_monitoring_gate_notice_visible($unreadable,$admin,1)&&snmp_monitoring_gate_notice_visible($unreadable,$admin,1,1)
 &&!snmp_monitoring_gate_notice_visible($unreadable,$admin,2)&&!snmp_monitoring_gate_notice_visible($unreadable,$admin,1,2)
 &&!snmp_monitoring_gate_notice_visible($unreadable,$tech,1));
ob_start();render_snmp_monitoring_gate_notice($unreadable);$unreadableHtml=(string)ob_get_clean();
snmp_pilot_t('the unreadable-admission notice says the approval record cannot be used',
 str_contains($unreadableHtml,'cannot use the approval record')
 &&str_contains($unreadableHtml,'snmp-health-pilot-window.json)</strong> exists but cannot be read')
 &&!str_contains($unreadableHtml,'0 network devices'));
@unlink(MP_SNMP_HEALTH_PILOT_STATE_PATH);$peekAbsent=snmp_health_pilot_refused_state_peek();
file_put_contents(MP_SNMP_HEALTH_PILOT_STATE_PATH,'{not json');$peekGarbage=snmp_health_pilot_refused_state_peek();
file_put_contents(MP_SNMP_HEALTH_PILOT_STATE_PATH,json_encode($forged));$peekForged=snmp_health_pilot_refused_state_peek();
file_put_contents(MP_SNMP_HEALTH_PILOT_STATE_PATH,str_repeat(' ',8193));$peekHuge=snmp_health_pilot_refused_state_peek();
@unlink(MP_SNMP_HEALTH_PILOT_STATE_PATH);
snmp_pilot_t('the peek reads only an owner from the fixed path and treats anything odd as unknown',
 $peekAbsent===null&&$peekGarbage===['tenant_id'=>null,'client_id'=>null]
 &&$peekForged===['tenant_id'=>1,'client_id'=>1]&&$peekHuge===['tenant_id'=>null,'client_id'=>null]);

/* Network scanning beside ongoing monitoring: a per-profile discovery opt-in, disjoint from health profiles 2 and 3. */
$withScan=array_replace($ongoing,['discovery_profile_ids'=>[1]]);
snmp_pilot_t('an ongoing admission may carry a canonical discovery profile opt-in without changing the health core',
 snmp_health_pilot_window_sanitize($withScan,$later)===$withScan
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>[1,4,9]]),$later)!==null
 &&snmp_health_admission_core(snmp_health_pilot_window_sanitize($withScan,$later))===snmp_health_admission_core(snmp_health_pilot_window_sanitize($ongoing,$later))
 &&snmp_health_pilot_window_sanitize(array_replace($withIf,['discovery_profile_ids'=>[1]]),$later)!==null);
snmp_pilot_t('an overlapping, empty, unsorted, typed-wrong or pilot discovery opt-in fails the admission closed',
 snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>[2]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>[1,3]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>[]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>[4,1]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>[1,1]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>['1']]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>[0]]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($ongoing,['discovery_profile_ids'=>1]),$later)===null
 &&snmp_health_pilot_window_sanitize(array_replace($state,['discovery_profile_ids'=>[1]]),$clock)===null);
snmp_pilot_t('a claim scope refuses overlap and bad ids, and an explicit bad scope allows nothing',
 snmp_discovery_scope_sanitize(['restricted'=>true,'profile_ids'=>[1],'health_profile_ids'=>[2,3],'health_device_ids'=>[1,2]])!==null
 &&snmp_discovery_scope_sanitize(['restricted'=>true,'profile_ids'=>[1],'health_profile_ids'=>[2,3]])===null
 &&snmp_discovery_scope_sanitize(['restricted'=>true,'profile_ids'=>[1],'health_profile_ids'=>[2,3],'health_device_ids'=>[]])===null
 &&snmp_discovery_scope_sanitize(['restricted'=>true,'profile_ids'=>[2],'health_profile_ids'=>[2,3],'health_device_ids'=>[1,2]])===null
 &&snmp_discovery_scope_sanitize(['restricted'=>'yes','profile_ids'=>[1],'health_profile_ids'=>[],'health_device_ids'=>[]])===null
 &&snmp_discovery_scope_sanitize(['restricted'=>true,'profile_ids'=>['1'],'health_profile_ids'=>[],'health_device_ids'=>[]])===null
 &&snmp_discovery_scope_resolve(['restricted'=>true,'profile_ids'=>[2],'health_profile_ids'=>[2],'health_device_ids'=>[1]],null,1,1,10)
  ===snmp_discovery_scope_none()
 &&snmp_discovery_scope_resolve(null,['discovery_enabled'=>true],1,1,10)['restricted']===false);
/* The discovery literal: one byte edit, on needs the ongoing posture, off works in any drift. */
$discOn=snmp_health_pilot_config_discovery_transition($extraConfig,false,true);
snmp_pilot_t('the discovery literal edit changes one literal and round-trips every other byte',
 is_string($discOn)&&$discOn===str_replace("'discovery_enabled'=>false","'discovery_enabled'=>true",$extraConfig)
 &&snmp_health_pilot_config_discovery_transition($discOn,true,false)===$extraConfig
 &&snmp_health_pilot_config_discovery_transition($extraConfig,true,false)===null
 &&snmp_health_pilot_config_discovery_transition(str_replace("'polling_enabled'=>true","'polling_enabled'=>false",$extraConfig),false,true)===null
 &&snmp_health_pilot_config_discovery_transition(str_replace("'allow_v2c'=>false","'allow_v2c'=>true",$extraConfig),false,true)===null
 &&is_string(snmp_health_pilot_config_discovery_transition(str_replace(["'polling_enabled'=>true","'allow_v2c'=>false"],["'polling_enabled'=>false","'allow_v2c'=>true"],$discOn),true,false)));
$discScope=['--tenant-id=1','--client-id=1','--agent-id=10','--target=2:3:1:192.168.0.145','--target=3:4:2:192.168.0.51'];
$discEnable=snmp_health_pilot_cli_parse(['pilot.php','enable-discovery',...$discScope,'--discovery-profile=1','--approver-user-id=7',
 '--range=192.168.0.0/24','--confirm=ENABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH']);
$discCheck=snmp_health_pilot_cli_parse(['pilot.php','enable-discovery',...$discScope,'--discovery-profile=1','--approver-user-id=7','--range=192.168.0.0/24','--check']);
$discOff=snmp_health_pilot_cli_parse(['pilot.php','disable-discovery',...$discScope,'--confirm=DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH']);
snmp_pilot_t('enable-discovery takes one profile, an explicit approver and the exact ranges; --check needs no confirmation',
 ($discEnable['discovery']??null)===['profile_ids'=>[1],'ranges'=>['192.168.0.0/24'],'check'=>false,'approver_user_id'=>7]
 &&($discCheck['discovery']['check']??false)===true&&($discOff['discovery']['profile_ids']??null)===[]
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-discovery',...$discScope,'--discovery-profile=1','--range=192.168.0.0/24','--confirm=ENABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-discovery',...$discScope,'--discovery-profile=1','--approver-user-id=7','--confirm=ENABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-discovery',...$discScope,'--discovery-profile=1','--discovery-profile=2','--approver-user-id=7','--range=192.168.0.0/24','--confirm=ENABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-discovery',...$discScope,'--discovery-profile=1','--approver-user-id=7','--range=192.168.0.0/24','--check','--confirm=ENABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','enable-discovery',...$discScope,'--discovery-profile=1','--approver-user-id=7','--range=192.168.0.0/24','--confirm=DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','disable-discovery',...$discScope,'--check','--confirm=DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','disable-discovery',...$discScope,'--range=192.168.0.0/24','--confirm=DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'])===null
 &&snmp_health_pilot_cli_parse(['pilot.php','disable-discovery','--tenant-id=1','--client-id=1','--agent-id=10','--confirm=DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH'])===null);
$scanStatePath=MP_SNMP_HEALTH_PILOT_STATE_PATH;$scanStateHad=file_exists($scanStatePath);
if(!$scanStateHad){
 $scopeAbsent=snmp_discovery_scope_runtime(1,1,10);
 file_put_contents($scanStatePath,json_encode($withScan));$scopeUntrusted=snmp_discovery_scope_runtime(1,1,10);
 file_put_contents($scanStatePath,'{not json');$scopeGarbage=snmp_discovery_scope_runtime(1,1,10);@unlink($scanStatePath);
 /* Without the reviewed Stop parent the marker reads as present (fail closed), so even "no state" allows nothing. */
 /* No state file is never the old unrestricted scope: every runtime scan needs a consent admission. */
 snmp_pilot_t('runtime scan scope: no state file is consent-restricted, never unrestricted; any unreadable state file allows nothing',
  $scopeAbsent===(snmp_health_pilot_stop_marker_present()
   ?snmp_discovery_scope_none():snmp_discovery_scope_consented([],[]))
  &&$scopeAbsent['restricted']===true
  &&$scopeUntrusted===snmp_discovery_scope_none()
  &&$scopeGarbage===snmp_discovery_scope_none());
}else snmp_pilot_t('runtime scan scope fixture path is unexpectedly present',false);

foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item){$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());}rmdir($tmp);
echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
