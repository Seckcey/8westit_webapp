<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/westy_eval_schema.php';

function eval_check(bool $ok, string $case): void { if (!$ok) throw new RuntimeException($case); }
$record = [
    'v'=>1,'tenant'=>1,'case'=>'0123456789abcdef','device'=>'0123456789abcdef','family'=>'disk_pct','instance_class'=>'drive_c',
    'signal_class'=>'none','severity'=>'critical','compare_op'=>'gt','threshold'=>80,'trigger_value'=>88.5,'alert_end'=>'open',
    'open_minutes'=>60,'opened_day'=>0,'platform'=>'windows','device_class'=>'workstation','win_major'=>'11','route'=>'standard',
    'item_status'=>null,'item_reason'=>null,'queue_origin'=>null,'item_minutes'=>null,'remote_state'=>null,'qa_state'=>null,
    'sessions'=>0,'retries_system'=>0,'cause_code'=>null,'recipe_key'=>'maint_clear_temp','repair_state'=>null,'repair_reason'=>null,
    'rollback_state'=>null,'prestate'=>['candidate_files'=>2],'prestate_dropped'=>0,'verify_outcome'=>null,'probes'=>0,
    'probes_unknown'=>0,'unknown_stage'=>null,'settled'=>0,'tick_errors'=>0,
];
$line=json_encode($record,JSON_THROW_ON_ERROR);
eval_check(westy_eval_validate($record)===null && westy_eval_validate_line($line)===null,'canonical valid line');
eval_check(westy_eval_validate(array_replace($record,['remote_state'=>'closed_self_recovered','item_status'=>'seen','item_reason'=>'self_recovered']))===null,
    'self-recovery disposition and reason');
eval_check(westy_eval_validate(array_replace($record,['remote_state'=>'closed_self_recovered','item_status'=>'seen','item_reason'=>'self_recovered_handoff']))===null,
    'handed-off ticket closed by monitoring');
eval_check(westy_eval_validate(array_replace($record,['family'=>'native_failed_services','platform'=>'macos','route'=>'diagnose_only',
    'remote_state'=>'needs_human','item_status'=>'needs_human','item_reason'=>'mac_services','cause_code'=>'escalation:mac_services']))===null,
    'Mac services technician handoff');
$empty=str_replace('"prestate":{"candidate_files":2}','"prestate":{}',$line);
eval_check(westy_eval_validate_line($empty)===null,'canonical empty prestate object');
foreach (['[]','[0]','null','{"candidate_files":{"private":"SENSITIVE"}}'] as $badPrestate) {
    eval_check(westy_eval_validate_line(str_replace('"prestate":{}','"prestate":'.$badPrestate,$empty))==='prestate','invalid prestate wire type or value');
}
foreach (array_keys($record) as $key) {
    $missing=$record;unset($missing[$key]);
    eval_check(westy_eval_validate($missing)===$key,'missing '.$key);
    eval_check(westy_eval_validate(array_replace($record,[$key=>['nested'=>'SENSITIVE']]))!==null,'unexpected nesting '.$key);
}
foreach ([['tenant'=>0],['tenant'=>'1'],['retries_system'=>3],['threshold'=>INF],['trigger_value'=>NAN],['device'=>str_repeat('Z',16)],
    ['case'=>'0123456789abcdef'."\n"],['severity'=>'SENSITIVE'],['prestate'=>['candidate_files'=>'2']],
    ['prestate'=>['candidate_files'=>-1]],['prestate'=>['free_bytes'=>0,'private'=>'SENSITIVE']],['recipe_key'=>'fix_restart_spooler']] as $change)
    eval_check(westy_eval_validate(array_replace($record,$change))!==null,'invalid '.key($change));
eval_check(westy_eval_validate($record+['SENSITIVE'=>1])==='unknown_field','unknown field name stays private');
foreach ([$line.' ', ' '.$line, $line.'x', str_repeat('x',8193), '[]', 'null', '{', '{"v":1,'.substr($line,1),
    str_replace('"candidate_files":2','"candidate_files":1,"candidate_files":2',$line)] as $bad)
    eval_check(westy_eval_validate_line($bad)!==null,'noncanonical or invalid JSON');
$ids=[];
foreach ([[1,'case',7],[2,'case',7],[1,'device',7],[1,'case',8]] as [$tid,$kind,$id]) $ids[]=westy_eval_id('key',$tid,$kind,$id);
eval_check(count(array_unique($ids))===4 && $ids[0]!==westy_eval_id('other',1,'case',7),'key, tenant, kind and id separation');
$ord=westy_eval_ordinals([7,42,9],'key');
eval_check($ord===westy_eval_ordinals([42,7,9,7],'key') && array_values($ord)===[1,2,3],'ordinals have a stable keyed order');
foreach (['memory','cpu'] as $metric) {
    $key='maint_'.$metric.'_helper_';
    $state=['helper'=>'WmiPrvSE','action'=>'end_process','reason'=>'acted','untrusted'=>'private'];
    $ordinary=westy_eval_prestate($key.'restart',$state);
    $baseline=westy_eval_prestate($key.'baseline',$state);
    eval_check($baseline==$ordinary && isset($baseline['prestate']->helper) && $baseline['prestate_dropped']===1,'same typed helper facts for '.$metric);
}
$scrub=westy_eval_prestate('fix_update_service_bits',['name'=>'not-BITS','policy_managed'=>true,'reason'=>'disabled','injected'=>['private']]);
eval_check($scrub['prestate'] instanceof stdClass && get_object_vars($scrub['prestate'])===['policy_managed'=>true,'reason'=>'disabled']
    && $scrub['prestate_dropped']===2,'per-recipe types and literals');

require_once __DIR__.'/../lib/westy_outcome_report.php';
require_once __DIR__.'/../lib/westy_routes.php';
$schema=westy_eval_schema();
foreach (westy_repair_recipes() as $recipe) {
    eval_check(in_array($recipe['catalog_key'],$schema['recipe_key'],true),'catalog drift '.$recipe['catalog_key']);
    eval_check(in_array($recipe['cause_code'],$schema['cause_code'],true),'cause drift '.$recipe['cause_code']);
}
foreach (WESTY_ALERT_ROUTES as $route) eval_check(in_array($route['mode'],$schema['route'],true),'route drift');
// Exercise the literals actually returned by the two production functions, including future additions.
foreach (['westy_queue_reason'=>'item_reason','westy_outcome_family'=>'family'] as $name=>$field) {
    $f=new ReflectionFunction($name);
    $source=implode('',array_slice(file($f->getFileName()),$f->getStartLine()-1,$f->getEndLine()-$f->getStartLine()+1));
    preg_match_all("/'([a-z][a-z0-9_:]*)'/",$source,$m);
    foreach (array_unique($m[1]) as $literal) {
        if ($name==='westy_queue_reason' ? $name($literal)===$name('') : $name($literal)!==$literal) continue;
        eval_check(in_array($literal,$schema[$field],true),'vocabulary drift '.$field.' '.$literal);
    }
}
echo "Eval schema and vocabulary checks passed\n";
