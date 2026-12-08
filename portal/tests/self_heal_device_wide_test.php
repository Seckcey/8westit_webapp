<?php
/** Memory and CPU helper recipes and whole-computer self-heal triggers. No external database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/repair_recipes.php';
require_once __DIR__.'/../lib/script_catalog.php';
require_once __DIR__.'/../lib/self_healing.php';
$settings=[]; $n=0;
function cfg($key,$default=[]){global $settings;return $settings[$key]??$default;}
function tenant_require(): int { return 1; }
function tenant_query(PDO $pdo,string $sql,array $params): PDOStatement {
    if ($pdo === ($GLOBALS['standingProbe'] ?? null) && str_contains($sql,'FROM automation_standing_policy')) {
        $GLOBALS['standingReads'][] = $sql;
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
    throw new LogicException('A refused synthetic save must never reach a tenant table');
}
function dw_check(bool $ok,string $message):void{global $n;if(!$ok)throw new RuntimeException($message);$n++;}

$limits=['cooldown_min'=>30,'max_per_day'=>3,'verification_timeout_min'=>10,'circuit_failure_limit'=>3,
    'circuit_window_min'=>60,'tenant_hourly_cap'=>10,'eligible_seen_within_min'=>10];
$profile=static fn(array $t):array=>['triggers'=>[$t]]+$limits;

// 1. Catalogue profile validation: one exception, nothing wider.
dw_check(mp_catalog_self_heal_profile_validate($profile(['rule_key'=>'mem','metric_key'=>'mem','instance'=>'']))===[],'mem with empty instance is a valid trigger');
dw_check(mp_catalog_self_heal_profile_validate($profile(['rule_key'=>'cpu','metric_key'=>'cpu','instance'=>'']))===[],'cpu with empty instance is a valid trigger');
foreach ([
    ['rule_key'=>'disk_pct','metric_key'=>'disk_pct','instance'=>''],
    ['rule_key'=>'svc_running','metric_key'=>'svc_running','instance'=>''],
    ['rule_key'=>'cpu','metric_key'=>'mem','instance'=>''],
    ['rule_key'=>'mem:','metric_key'=>'mem','instance'=>''],
    ['rule_key'=>'MEM','metric_key'=>'MEM','instance'=>''],
    ['rule_key'=>'mem','metric_key'=>'mem','instance'=>' '],
] as $bad) dw_check(mp_catalog_self_heal_profile_validate($profile($bad))!==[],'refused trigger '.json_encode($bad));
dw_check(mp_catalog_self_heal_profile_validate($profile(['rule_key'=>'disk_pct:C:','metric_key'=>'disk_pct','instance'=>'C:']))===[],'instanced triggers unchanged');

// 2. Runtime policy validation mirrors the catalogue.
$policy=static fn(string $rule,string $metric,?string $instance):array=>['automation_id'=>7,'match_rule_key'=>$rule,'match_metric_key'=>$metric,
    'match_instance'=>$instance,'verification_timeout_min'=>10,'circuit_failure_limit'=>3,'circuit_window_min'=>60,'tenant_hourly_cap'=>10,'eligible_seen_within_min'=>10];
foreach (['mem','cpu'] as $m) foreach (['',null] as $empty) dw_check(self_healing_v2_policy_validate($policy($m,$m,$empty),7)['ok'],"$m policy with empty instance valid");
foreach ([['disk_pct','disk_pct',''],['svc_running','svc_running',null],['cpu','mem',''],['mem:','mem','']] as [$r,$m,$i])
    dw_check(!self_healing_v2_policy_validate($policy($r,$m,$i),7)['ok'],"policy $r/$m refused");
dw_check(self_healing_v2_policy_validate($policy('disk_pct:C:','disk_pct','C:'),7)['ok'],'instanced policy unchanged');

// 3. Exact matching, both directions.
$auto=[MP_SELF_HEALING_V2_POLICY_KEY=>$policy('mem','mem',''),'id'=>7];
$yes=static fn():bool=>true;
dw_check(self_healing_v2_trigger_matches($auto,['rule_key'=>'mem','metric_key'=>'mem','instance'=>''],$yes),'mem alert matches mem policy');
dw_check(self_healing_v2_trigger_matches($auto,['rule_key'=>'mem','metric_key'=>'mem','instance'=>null],$yes),'null instance is empty');
dw_check(!self_healing_v2_trigger_matches($auto,['rule_key'=>'cpu','metric_key'=>'cpu','instance'=>''],$yes),'cpu alert never matches mem policy');
dw_check(!self_healing_v2_trigger_matches($auto,['rule_key'=>'mem:x','metric_key'=>'mem','instance'=>'x'],$yes),'instanced alert never matches device-wide policy');
$cpuAuto=[MP_SELF_HEALING_V2_POLICY_KEY=>$policy('cpu','cpu',''),'id'=>7];
dw_check(self_healing_v2_trigger_matches($cpuAuto,['rule_key'=>'cpu','metric_key'=>'cpu','instance'=>''],$yes)
    && !self_healing_v2_trigger_matches($cpuAuto,['rule_key'=>'mem','metric_key'=>'mem','instance'=>''],$yes)
    && !self_healing_v2_trigger_matches($cpuAuto,['rule_key'=>'cpu','metric_key'=>'mem','instance'=>''],$yes),
    'only the matching whole-computer alert can bind the CPU policy');

// 4. The memory recipe contract.
dw_check(westy_repair_recipe('mem')===['catalog_key'=>'maint_memory_helper_restart','title'=>'Windows helper memory recovery',
    'action_class'=>'C1','max_level'=>'auto','prestate_probe'=>'memory_helpers','rollback'=>null,'rollback_reason'=>'helper_restarts_itself',
    'service_code'=>'memory_helper_restart','cause_code'=>'memory_helper_runaway','max_gap_seconds'=>120,'restart'=>false,'value_kind'=>'mem_pct'],
    'exact memory recipe contract');
dw_check(westy_repair_recipe('cpu')===['catalog_key'=>'maint_cpu_helper_restart','title'=>'Windows helper CPU recovery',
    'action_class'=>'C1','max_level'=>'auto','prestate_probe'=>'cpu_helpers','rollback'=>null,'rollback_reason'=>'helper_restarts_itself',
    'service_code'=>'cpu_helper_restart','cause_code'=>'cpu_helper_runaway','max_gap_seconds'=>120,'restart'=>false,'value_kind'=>'cpu_pct'],
    'exact CPU recipe contract');
dw_check((westy_repair_rollback_reasons()['helper_restarts_itself']??null)==='Nothing was undone: the Windows helper starts again by itself.','fixed sentence');
$size=['type'=>'integer','min'=>0,'max'=>9007199254740992];
dw_check((westy_repair_prestate_kinds()['memory_helpers']??null)===[
    'total_bytes'=>$size,
    'top_category'=>['type'=>'string','enum'=>['listed_helper','windows_component','ordinary_program','none']],
    'helper'=>['type'=>'string','enum'=>['WmiPrvSE','SearchIndexer','CompatTelRunner','none']],
    'helper_bytes'=>$size,
    'action'=>['type'=>'string','enum'=>['end_process','restart_service','none']],
    'reason'=>['type'=>'string','enum'=>['acted','below_threshold','not_workstation','service_unavailable']],
],'closed memory prestate: no names, no paths, no free text');
dw_check((westy_repair_prestate_kinds()['cpu_helpers']??null)===[
    'logical_processors'=>['type'=>'integer','min'=>1,'max'=>65536],
    'total_cpu_pct'=>['type'=>'integer','min'=>0,'max'=>100],
    'top_category'=>['type'=>'string','enum'=>['listed_helper','windows_component','ordinary_program','none']],
    'helper'=>['type'=>'string','enum'=>['WmiPrvSE','SearchIndexer','CompatTelRunner','none']],
    'helper_cpu_pct'=>['type'=>'integer','min'=>0,'max'=>100],
    'action'=>['type'=>'string','enum'=>['end_process','restart_service','none']],
    'reason'=>['type'=>'string','enum'=>['acted','below_threshold','not_workstation','service_unavailable','not_main_cause']],
],'closed CPU prestate with a valid denominator and bounded total and helper shares');

$searchWarning='Windows Search may be stopped and must be checked.';
$captureMemory=static function(string $helper,string $action,string $reason='acted'): array {
    $json=json_encode(['total_bytes'=>4294967296,'top_category'=>'listed_helper','helper'=>$helper,
        'helper_bytes'=>805306368,'action'=>$action,'reason'=>$reason],JSON_THROW_ON_ERROR);
    return ['prestate_state'=>'captured','prestate_json'=>$json,'prestate_sha256'=>hash('sha256',$json)];
};
dw_check(westy_repair_memory_failure_sentence($captureMemory('SearchIndexer','restart_service'))===$searchWarning,
    'a failed Search restart tells the technician to check the service');
foreach (['WmiPrvSE','CompatTelRunner'] as $helper) {
    dw_check(westy_repair_memory_failure_sentence($captureMemory($helper,'end_process'))
        ==='Nothing was undone: the Windows helper starts again by itself.','the original process-helper note for '.$helper);
}
dw_check(westy_repair_memory_failure_sentence($captureMemory('SearchIndexer','none','service_unavailable'))
    ==='No memory helper was changed.','a known refusal reports that no action ran');
$processAttempt=$captureMemory('WmiPrvSE','end_process');
$extra=$processAttempt['prestate_json']."\nUntrusted device text";
foreach ([[],['prestate_state'=>'missing'],['prestate_state'=>'invalid']+$processAttempt,
    ['prestate_sha256'=>str_repeat('0',64)]+$processAttempt,
    ['prestate_json'=>$extra,'prestate_sha256'=>hash('sha256',$extra)]+$processAttempt,
    $captureMemory('SearchIndexer','end_process'),$captureMemory('WmiPrvSE','end_process','below_threshold')] as $unknown) {
    dw_check(westy_repair_memory_failure_sentence($unknown)===$searchWarning,'untrusted or inconsistent action gets the fixed Search warning');
}

$cpuAttempt=static function(string $helper,string $action,string $reason='acted'):array {
    $json=json_encode(['logical_processors'=>4,'total_cpu_pct'=>75,'top_category'=>'listed_helper','helper'=>$helper,
        'helper_cpu_pct'=>25,'action'=>$action,'reason'=>$reason],JSON_THROW_ON_ERROR);
    return ['prestate_state'=>'captured','prestate_json'=>$json,'prestate_sha256'=>hash('sha256',$json)];
};
foreach (['WmiPrvSE','CompatTelRunner'] as $helper) {
    dw_check(westy_repair_helper_failure_sentence('cpu',$cpuAttempt($helper,'end_process'))===
        'Nothing was undone: the Windows helper starts again by itself.','verified CPU process-helper failure');
}
dw_check(westy_repair_helper_failure_sentence('cpu',$cpuAttempt('SearchIndexer','none','service_unavailable'))
    ==='No CPU helper was changed.','a CPU refusal describes only the CPU action');
$noCause=$cpuAttempt('WmiPrvSE','none','not_main_cause');
dw_check(westy_repair_helper_failure_sentence('cpu',$noCause)==='No CPU helper was changed.','a helper tied for first gets only the fixed failure note');
$cpuValues=json_decode($noCause['prestate_json'],true,8,JSON_THROW_ON_ERROR);
$memValues=json_decode($captureMemory('WmiPrvSE','none','below_threshold')['prestate_json'],true,8,JSON_THROW_ON_ERROR);
foreach ([['cpu',$cpuValues,'captured'],['cpu',array_diff_key($cpuValues,['total_cpu_pct'=>0]),'invalid'],
    ['mem',array_replace($memValues,['reason'=>'not_main_cause']),'invalid'],['mem',$memValues+['total_cpu_pct'=>75],'invalid']] as [$rule,$values,$state]) {
    $parsed=westy_repair_prestate_parse(westy_repair_recipe($rule),$rule,'MP-PRESTATE-V1 '.json_encode($values,JSON_THROW_ON_ERROR));
    dw_check($parsed['state']===$state,'only CPU accepts a measured total and the main-cause refusal');
}
foreach ([[], $processAttempt, $cpuAttempt('SearchIndexer','restart_service'), $cpuAttempt('SearchIndexer','end_process'),
    ['prestate_sha256'=>str_repeat('a',64)]+$cpuAttempt('WmiPrvSE','end_process')] as $unknown) {
    dw_check(westy_repair_helper_failure_sentence('cpu',$unknown)===$searchWarning,'untrusted or Search CPU action must be checked');
}
// 5. The catalogue scripts.
$entry=null; foreach (mp_builtin_script_catalog() as $e) if ($e['key']==='maint_memory_helper_restart') $entry=$e;
dw_check($entry!==null,'catalogue carries maint_memory_helper_restart');
dw_check(($entry['risk_level']??null)==='medium','memory helper restart is medium risk');
dw_check(($entry['self_heal']['triggers']??null)===[['rule_key'=>'mem','metric_key'=>'mem','instance'=>'']],'exactly one mem trigger');
dw_check(mp_catalog_self_heal_profile('maint_memory_helper_restart')!==null,'profile survives strict validation');
foreach (['WmiPrvSE.exe','SearchIndexer.exe','CompatTelRunner.exe','WSearch'] as $needle)
    dw_check(str_contains((string)$entry['body'],$needle),'script names '.$needle);
foreach (['Set-Service','-StartupType','Remove-Item','Stop-Computer','Restart-Computer'] as $never)
    dw_check(!str_contains((string)$entry['body'],$never),'script never uses '.$never);

foreach ([' ', "\t", 0, false, []] as $badInstance) {
    dw_check(!self_healing_v2_policy_validate(['match_instance'=>$badInstance] + $policy('mem','mem',''),7)['ok'],
        'malformed instance never normalizes to a device-wide policy');
    dw_check(!self_healing_v2_trigger_matches($auto,['rule_key'=>'mem','metric_key'=>'mem','instance'=>$badInstance],$yes),
        'malformed alert instance never matches');
}
dw_check(!self_healing_v2_trigger_matches($auto,['rule_key'=>'mem','metric_key'=>'mem'],$yes),'missing identity is refused');
$sqlite = new PDO('sqlite::memory:');
dw_check(!self_healing_v2_device_wide_ready($sqlite),'unknown driver is refused');
$sqlite->beginTransaction();
$saveReason=null;
dw_check(!self_healing_v2_policy_save($sqlite,7,$policy('mem','mem',''),$saveReason), 'absent migration refuses save');
dw_check($saveReason==='device_wide_unavailable','a direct save reports the missing storage capability');
$sqlite->rollBack();
dw_check(self_healing_v2_profile_bind(7,$entry,'mem',$sqlite)['reason_code']==='device_wide_unavailable','absent migration refuses binding');

// Exercise the actual metadata query and per-connection cache without a MySQL server.
$metadata = static function (): PDO {
    $pdo = new class('sqlite::memory:') extends PDO {
        public function getAttribute(int $attribute): mixed {
            return $attribute===PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
        }
    };
    $pdo->sqliteCreateFunction('DATABASE',static fn()=>'fixture');
    $pdo->exec("ATTACH DATABASE ':memory:' AS information_schema");
    return $pdo;
};
$probe=$metadata();
dw_check(!self_healing_v2_device_wide_ready($probe),'unavailable metadata view fails closed');
$probe->exec("CREATE TABLE information_schema.CHECK_CONSTRAINTS(CONSTRAINT_SCHEMA,CONSTRAINT_NAME);
    CREATE TABLE information_schema.TABLE_CONSTRAINTS(CONSTRAINT_SCHEMA,CONSTRAINT_NAME,TABLE_NAME,CONSTRAINT_TYPE,ENFORCED);
    INSERT INTO information_schema.CHECK_CONSTRAINTS VALUES('fixture','ck_autov2policy_trigger_v2'),('fixture','ck_autorunoutcome_snapshot_v2');
    INSERT INTO information_schema.TABLE_CONSTRAINTS VALUES('fixture','ck_autov2policy_trigger_v2','automation_v2_policies','CHECK','YES'),
        ('fixture','ck_autorunoutcome_snapshot_v2','automation_run_outcomes','CHECK','NO'),
        ('other','ck_autorunoutcome_snapshot_v2','automation_run_outcomes','CHECK','YES')");
dw_check(!self_healing_v2_device_wide_ready($probe),'partially installed, disabled or foreign checks never grant readiness');
$probe->exec("UPDATE information_schema.TABLE_CONSTRAINTS SET ENFORCED='YES' WHERE CONSTRAINT_SCHEMA='fixture'");
$probe->exec("INSERT INTO information_schema.CHECK_CONSTRAINTS VALUES('fixture','ck_autorunoutcome_snapshot');
    INSERT INTO information_schema.TABLE_CONSTRAINTS VALUES('fixture','ck_autorunoutcome_snapshot','automation_run_outcomes','CHECK','YES')");
dw_check(!self_healing_v2_device_wide_ready($probe),'a remaining old snapshot check still blocks device-wide inserts');
$probe->exec("DELETE FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_NAME='ck_autorunoutcome_snapshot'");
dw_check(self_healing_v2_profile_bind(7,$entry,'mem',$probe)['ok'],'a refused connection retries successfully');
$standingProbe=$probe;
$standingReads=[];
$probe->exec('CREATE TABLE automation_standing_policy(tenant_id,enabled,max_risk,revision,set_by_user_id,set_at)');
$probe->beginTransaction();
dw_check(!westy_repair_recipe_enabled(westy_repair_recipe('mem'),$probe),'empty standing policy still refuses memory recovery');
dw_check(count($standingReads)===1 && stripos($standingReads[0],'FOR SHARE')===false && stripos($standingReads[0],'FOR UPDATE')===false,
    'checking memory eligibility inside a transaction reads standing approval without a row lock');
$cpuEntry=array_column(mp_builtin_script_catalog(),null,'key')['maint_cpu_helper_restart'];
dw_check(self_healing_v2_profile_bind(7,$cpuEntry,'cpu',$probe)['ok']
    && !self_healing_v2_profile_bind(7,$cpuEntry,'mem',$probe)['ok'] && !self_healing_v2_profile_bind(7,$entry,'cpu',$probe)['ok'],
    'each reviewed profile binds only its own bare rule');
dw_check(!westy_repair_recipe_enabled(westy_repair_recipe('cpu'),$probe) && count($standingReads)===2
    && stripos($standingReads[1],'FOR SHARE')===false && stripos($standingReads[1],'FOR UPDATE')===false,
    'CPU eligibility also requires standing coverage through the lock-free read');
$probe->rollBack();
$probe->exec('DELETE FROM information_schema.TABLE_CONSTRAINTS');
dw_check(self_healing_v2_device_wide_ready($probe) && !self_healing_v2_device_wide_ready($metadata()),
    'only a positive result on the same connection is cached');
dw_check(!self_healing_v2_profile_bind(7,$entry,' mem ',$probe)['ok'],'only the literal device-wide rule can bind');

if (in_array('--parse-prestates',$argv,true)) {
    $count=0;
    $rule=$argv[2]??'mem';
    $expected=['mem'=>34,'cpu'=>73];
    dw_check(isset($expected[$rule]),'known PowerShell fixture');
    $sawMainCauseRefusal=false;
    while (($line=fgets(STDIN))!==false) {
        $parsed=westy_repair_prestate_parse(westy_repair_recipe($rule),$rule,$line);
        dw_check($parsed['state']==='captured','the PHP parser accepts each exact PowerShell prestate');
        $baseline='baseline:'.$rule;
        dw_check(westy_repair_prestate_parse(westy_repair_recipe($baseline),$baseline,$line)===$parsed,
            'the baseline helper parses exactly the same prestate');
        if ($rule==='cpu' && $parsed['values']['reason']==='not_main_cause') $sawMainCauseRefusal=true;
        ++$count;
    }
    dw_check($count===$expected[$rule],'received all synthetic PowerShell results for '.$rule);
    if ($rule==='cpu') dw_check($sawMainCauseRefusal,'received a main-cause refusal from the shipped CPU script');
}
echo "self_heal_device_wide_test: $n checks passed\n";
