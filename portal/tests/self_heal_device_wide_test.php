<?php
/** Memory helper recipe and whole-computer (no instance) self-heal triggers. Pure: no database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/repair_recipes.php';
require_once __DIR__.'/../lib/script_catalog.php';
require_once __DIR__.'/../lib/self_healing.php';
$settings=[]; $n=0;
function cfg($key,$default=[]){global $settings;return $settings[$key]??$default;}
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

// 4. The memory recipe contract.
dw_check(westy_repair_recipe('mem')===['catalog_key'=>'maint_memory_helper_restart','title'=>'Windows helper memory recovery',
    'action_class'=>'C1','max_level'=>'auto','prestate_probe'=>'memory_helpers','rollback'=>null,'rollback_reason'=>'helper_restarts_itself',
    'service_code'=>'memory_helper_restart','cause_code'=>'memory_helper_runaway','max_gap_seconds'=>120,'restart'=>false,'value_kind'=>'mem_pct'],
    'exact memory recipe contract');
dw_check(westy_repair_recipe('cpu')===null,'no CPU recipe in this release');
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

// 5. The catalogue script.
$entry=null; foreach (mp_builtin_script_catalog() as $e) if ($e['key']==='maint_memory_helper_restart') $entry=$e;
dw_check($entry!==null,'catalogue carries maint_memory_helper_restart');
dw_check(($entry['risk_level']??null)==='medium','memory helper restart is medium risk');
dw_check(($entry['self_heal']['triggers']??null)===[['rule_key'=>'mem','metric_key'=>'mem','instance'=>'']],'exactly one mem trigger');
dw_check(mp_catalog_self_heal_profile('maint_memory_helper_restart')!==null,'profile survives strict validation');
foreach (['WmiPrvSE.exe','SearchIndexer.exe','CompatTelRunner.exe','WSearch'] as $needle)
    dw_check(str_contains((string)$entry['body'],$needle),'script names '.$needle);
foreach (['Set-Service','-StartupType','Remove-Item','Stop-Computer','Restart-Computer'] as $never)
    dw_check(!str_contains((string)$entry['body'],$never),'script never uses '.$never);

echo "self_heal_device_wide_test: $n checks passed\n";
