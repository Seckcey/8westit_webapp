<?php
/** Hermetic pure tests for default-off typed SNMP interface rules. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

$fixture=sys_get_temp_dir().'/mp-snmp-network-rules-'.bin2hex(random_bytes(6));
if(!mkdir($fixture.'/lib',0700,true)){fwrite(STDERR,"fixture create failed\n");exit(2);}
register_shutdown_function(static function()use($fixture):void{
    foreach(array_reverse(glob($fixture.'/lib/*')?:[])as$path)@unlink($path);
    @rmdir($fixture.'/lib');@rmdir($fixture);
});
file_put_contents($fixture.'/lib/bootstrap.php',"<?php\nfunction cfg(string \$key, \$fallback=null){return \$fallback;}\n");
foreach(['tenancy.php','snmp_network_alerts.php','snmp_network_rules.php']as$file){
    if(!copy(dirname(__DIR__).'/lib/'.$file,$fixture.'/lib/'.$file)){
        fwrite(STDERR,"fixture copy failed\n");exit(2);
    }
}
require$fixture.'/lib/snmp_network_rules.php';
foreach(['snmp_foundation.php', 'capabilities.php', 'snmp_collector_contract.php', 'snmp_polling.php', 'snmp_health_monitoring.php', 'snmp_health_pilot_stop.php', 'snmp_health_pilot.php']as$file)copy(dirname(__DIR__).'/lib/'.$file,$fixture.'/lib/'.$file);
require_once $fixture.'/lib/snmp_health_pilot.php';


$pass=0;$fail=0;
function snmp_rule_t(string$name,bool$ok):void{
    global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}
}

snmp_rule_t('runtime requires exact independent rule and general-alert gates',
    snmp_network_rules_enabled(['rules_enabled'=>true],['enabled'=>true])
    &&!snmp_network_rules_enabled([],['enabled'=>true])
    &&!snmp_network_rules_enabled(['rules_enabled'=>true],[])
    &&!snmp_network_rules_enabled(['rules_enabled'=>1],['enabled'=>true])
    &&!snmp_network_rules_enabled(['rules_enabled'=>true],['enabled'=>'true']));

$schema=new PDO('sqlite::memory:');$schema->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$absent=!snmp_network_rules_schema_available($schema)&&!snmp_network_rules_lifecycle_schema_present($schema);
$schema->exec('CREATE TABLE network_rule_policies(id INTEGER PRIMARY KEY)');$partial=false;
try{snmp_network_rules_lifecycle_schema_present($schema);}catch(TenantLifecycleInvalid$e){$partial=true;}
foreach(['network_rule_states','network_rule_alerts','network_rule_deliveries']as$table)
    $schema->exec('CREATE TABLE '.$table.'(id INTEGER PRIMARY KEY)');
snmp_rule_t('schema probe accepts absence, refuses partial lifecycle family, and recognizes all four tables',
    $absent&&$partial&&snmp_network_rules_schema_available($schema)
    &&snmp_network_rules_lifecycle_schema_present($schema));

snmp_rule_t('decimal inputs are canonical exact unsigned values only',
    snmp_network_rule_decimal6(12)==='12.000000'
    &&snmp_network_rule_decimal6('12.34')==='12.340000'
    &&snmp_network_rule_decimal6('0.000001')==='0.000001'
    &&snmp_network_rule_decimal6('01')===null
    &&snmp_network_rule_decimal6(1.5)===null
    &&snmp_network_rule_decimal6('-1')===null
    &&snmp_network_rule_decimal6('1.0000000')===null);
snmp_rule_t('exact decimal comparison and long division avoid floating point thresholds',
    snmp_network_rule_decimal_compare('99.999999','100')<0
    &&snmp_network_rule_decimal_compare('100','100.000000')===0
    &&snmp_network_rule_divide6('10000000000000',100000000000)==='100.000000'
    &&snmp_network_rule_utilization_percent('1000000000.0000',1000)==='100.000000'
    &&snmp_network_rule_utilization_percent('500000000.0000','1000')==='50.000000');

$policy=['if_index'=>7,'rule_kind'=>'utilization','direction'=>'any',
    'threshold_value'=>'80.000000','clear_threshold_value'=>'70.000000'];
$interface=['if_name'=>'uplink','is_present'=>1,'admin_status'=>'up','oper_status'=>'up',
    'rate_state'=>'current','high_speed_mbps'=>1000,'in_bps'=>'900000000.0000','out_bps'=>'600000000.0000'];
snmp_rule_t('utilization uses the maximum requested direction and exact link capacity',
    snmp_network_rule_measure($policy,$interface,null)===['state'=>'breach','value'=>'90.000000']
    &&snmp_network_rule_measure(array_replace($policy,['direction'=>'out']),$interface,null)
        ===['state'=>'clear','value'=>'60.000000']
    &&snmp_network_rule_measure($policy,array_replace($interface,['rate_state'=>'learning']),null)
        ===['state'=>'unknown','value'=>null]);

$link=['rule_kind'=>'link_down','direction'=>'any','threshold_value'=>null,'clear_threshold_value'=>null];
snmp_rule_t('link rule uses only present admin-up operational evidence',
    snmp_network_rule_measure($link,$interface,null)===['state'=>'clear','value'=>'0.000000']
    &&snmp_network_rule_measure($link,array_replace($interface,['oper_status'=>'down']),null)
        ===['state'=>'breach','value'=>'1.000000']
    &&snmp_network_rule_measure($link,array_replace($interface,['admin_status'=>'down']),null)
        ===['state'=>'unknown','value'=>null]
    &&snmp_network_rule_measure($link,array_replace($interface,['is_present'=>0]),null)
        ===['state'=>'unknown','value'=>null]);

$eventPolicy=['rule_kind'=>'error_rate','direction'=>'any','threshold_value'=>'5','clear_threshold_value'=>'2'];
$sample=['reliability_state'=>'current','in_errors_per_sec'=>'5.000000','out_errors_per_sec'=>'9.000000',
    'in_discards_per_sec'=>'1.000000','out_discards_per_sec'=>'2.000000'];
snmp_rule_t('error and discard policies consume only current per-interface reliability evidence',
    snmp_network_rule_measure($eventPolicy,$interface,$sample)===['state'=>'breach','value'=>'9.000000']
    &&snmp_network_rule_measure(array_replace($eventPolicy,['rule_kind'=>'discard_rate']),$interface,$sample)
        ===['state'=>'clear','value'=>'2.000000']
    &&snmp_network_rule_measure($eventPolicy,$interface,array_replace($sample,['reliability_state'=>'reset']))
        ===['state'=>'unknown','value'=>null]);

$s1=snmp_network_rule_state_transition(null,['state'=>'breach','value'=>'9']);
$s2=snmp_network_rule_state_transition($s1,['state'=>'breach','value'=>'10']);
$clear=snmp_network_rule_state_transition($s2,['state'=>'clear','value'=>'1']);
snmp_rule_t('sustain and clear streaks are consecutive, bounded, and reset on hold or unknown',
    $s1['breach_streak']===1&&$s2['breach_streak']===2&&$clear['clear_streak']===1
    &&snmp_network_rule_state_transition($s2,['state'=>'hold','value'=>'4'])['breach_streak']===0
    &&snmp_network_rule_state_transition($s2,['state'=>'unknown','value'=>null])
        ===['state'=>'unknown','breach_streak'=>0,'clear_streak'=>0,'value'=>null]
    &&snmp_network_rule_state_transition(['condition_state'=>'breach','breach_streak'=>12],
        ['state'=>'breach','value'=>'11'])['breach_streak']===12);

$valid=snmp_network_rule_policy_sanitize(['device_id'=>11,'if_index'=>7,'rule_kind'=>'utilization',
    'direction'=>'in','severity'=>'critical','threshold_value'=>'80','clear_threshold_value'=>'70',
    'sustain_count'=>3,'clear_count'=>2,'is_enabled'=>true,'notifications_enabled'=>true]);
snmp_rule_t('policy sanitizer enforces exact types, hysteresis, bounds, and notification dependency',
    is_array($valid)&&$valid['threshold_value']==='80.000000'&&$valid['notifications_enabled']===true
    &&snmp_network_rule_policy_sanitize(array_replace($valid,['clear_threshold_value'=>'80']))===null
    &&snmp_network_rule_policy_sanitize(array_replace($valid,['threshold_value'=>'101']))===null
    &&snmp_network_rule_policy_sanitize(array_replace($valid,['device_id'=>'11']))===null
    &&snmp_network_rule_policy_sanitize(['device_id'=>11,'if_index'=>7,'rule_kind'=>'link_down',
        'direction'=>'any','severity'=>'warning','threshold_value'=>null,'clear_threshold_value'=>null,
        'sustain_count'=>3,'clear_count'=>2,'is_enabled'=>false,'notifications_enabled'=>true])['notifications_enabled']===false);

$message=snmp_network_rule_message($valid,$interface,'90.000000');
snmp_rule_t('incident message is bounded and contains only the reviewed interface condition',
    strlen($message)<=255&&str_contains($message,'uplink')&&str_contains($message,'90.000000%')
    &&!str_contains($message,'password'));

$migration=file_get_contents(dirname(__DIR__).'/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql');
$withoutComments=is_string($migration)?preg_replace('~/\*.*?\*/~s','',$migration):'';
snmp_rule_t('migration is four additive empty default-off tables with active uniqueness',
    is_string($migration)&&preg_match_all('/^CREATE TABLE IF NOT EXISTS /m',$migration)===4
    &&preg_match('/^\s*(?:INSERT|UPDATE|DELETE|ALTER|DROP)\b/im',(string)$withoutComments)!==1
    &&str_contains($migration,'is_enabled            TINYINT(1) NOT NULL DEFAULT 0')
    &&str_contains($migration,'notifications_enabled TINYINT(1) NOT NULL DEFAULT 0')
    &&str_contains($migration,'UNIQUE KEY uq_netrulealert_active'));


$at=new DateTimeImmutable('2026-11-16T12:00:00Z');
$scope=['kind'=>MP_SNMP_HEALTH_MONITORING_KIND,'status'=>'active','tenant_id'=>1,'client_id'=>11,'agent_id'=>10,
 'duration_hours'=>null,'started_at'=>'2026-11-16T10:00:00Z','expires_at'=>null,'admission_id'=>str_repeat('a',32),
 'targets'=>[['profile_id'=>2,'collector_id'=>3,'device_id'=>1,'ip'=>'192.168.0.145','credential_id'=>7,
  'protocol_version'=>'v3','security_level'=>'auth_priv','auth_protocol'=>'sha1','privacy_protocol'=>'aes128','polling_interval_sec'=>300]]];
$scope=snmp_health_admission_with_opt_in($scope,'interfaces_enabled',[1],$at);
$opted=snmp_health_admission_with_opt_in($scope,'rules_enabled',[1],$at);
snmp_rule_t('evaluation requires the exact opted-in device, profile, tenant and client',
 snmp_network_evaluation_scope($opted,'rules_enabled',1,11,2,1,$at)!==null
 &&snmp_network_evaluation_scope($scope,'rules_enabled',1,11,2,1,$at)===null
 &&snmp_network_evaluation_scope($opted,'rules_enabled',2,11,2,1,$at)===null
 &&snmp_network_evaluation_scope($opted,'rules_enabled',1,12,2,1,$at)===null
 &&snmp_network_evaluation_scope($opted,'rules_enabled',1,11,3,1,$at)===null
 &&snmp_network_evaluation_scope($opted,'rules_enabled',1,11,2,2,$at)===null
 &&snmp_network_evaluation_scope(null,'rules_enabled',1,11,2,1,$at)===null);

echo"SNMP network rules: {$pass} passed, {$fail} failed\n";
exit($fail===0?0:1);
