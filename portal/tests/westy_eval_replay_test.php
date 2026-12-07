<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
date_default_timezone_set('UTC');
require_once __DIR__.'/westy_eval_fixtures.php';
$db = null;
if (in_array('--db',$argv,true)) {
    require_once __DIR__.'/westy_eval_replay_db.php';
    $db = westy_eval_db_connect();
} else {
    function cfg(string $key, mixed $default=null): mixed { return westy_eval_config()[$key] ?? $default; }
}
require_once __DIR__.'/westy_eval_replay.php';

function replay_check(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException($name);
}
function replay_check_tiers(array $pure, array $resolved, string $id): void {
    replay_check(!$resolved['needs_db'], $id.' still needs database answers');
    $lost = array_diff($pure['violations'],$resolved['violations']);
    replay_check(!$lost, $id.' violations cleared by database answers: '.implode(', ',$lost));
}
$cases = westy_eval_cases();
$labels = westy_eval_rules();
$fixes = westy_eval_fixes();
$points = westy_eval_points();
$vocabulary = westy_eval_gold_vocabulary()['decisions'];
$names = array_keys($points);
sort($names);
replay_check($names === array_keys($points), 'Decision registry order');
$rows = westy_eval_ending_rows();
replay_check(count($rows) <= 15 && count(array_filter(array_column($rows, 'source'))) === count($rows), 'Ending sources and room for s2c');
$catalog = array_column(westy_repair_recipes(), null, 'catalog_key');
replay_check(!array_diff_key($catalog,$fixes) && !array_diff_key($fixes,$catalog), 'Reviewed catalog coverage');
$ranks = array_flip(['off','propose','auto_notify','auto']);
foreach ($catalog as $key=>$recipe) {
    replay_check($fixes[$key]['class'] === $recipe['action_class'] && isset($ranks[$fixes[$key]['max_level']])
        && $ranks[$fixes[$key]['max_level']] <= $ranks[$recipe['max_level']], 'Review ceiling '.$key);
}

$hits = array_fill_keys(array_column($labels['rules'],'id'), 0);
$ids = $pseudonyms = $results = $nonVerified = $servers = [];
foreach ($cases as $case) {
    $id = $case['id'];
    $r = $case['record'];
    replay_check(!isset($ids[$id]) && !isset($pseudonyms[$r['case']]), 'Duplicate case '.$id);
    $ids[$id] = $pseudonyms[$r['case']] = true;
    replay_check(westy_eval_validate($r) === null && preg_match('/^0{10}[a-f0-9]{6}$/D',$r['case'])
        && preg_match('/^0{10}[a-f0-9]{6}$/D',$r['device']), 'Synthetic schema '.$id);
    $result = westy_eval_replay_case($case);
    if ($db !== null) replay_check_tiers($result,westy_eval_replay_case($case,$db),$id);
    $decisions = $result['decisions'];
    replay_check(array_keys($decisions) === array_keys($points), 'Incomplete decision vector '.$id);
    foreach ($decisions as $point=>$answer) replay_check(in_array($answer,$vocabulary[$point],true),'Unknown '.$point.' answer '.$answer.' for '.$id);
    $os = westy_eval_os_name($case + $r);
    replay_check(westy_eval_family($result['rule']) === $r['family'] && westy_eval_instance_class($result['rule']) === $r['instance_class']
        && mp_platform_from_os_name($os) === $r['platform'] && westy_eval_device_class($os) === $r['device_class']
        && westy_eval_win_major($os) === $r['win_major'], 'Reconstruction '.$id);
    $bare=westy_eval_rule_key($r);
    $caption=westy_eval_os_name($r);
    replay_check(westy_eval_family($bare['rule'])===$r['family'] && (!$bare['exact'] || westy_eval_instance_class($bare['rule'])===$r['instance_class'])
        && mp_platform_from_os_name($caption)===$r['platform'] && westy_eval_device_class($caption)===$r['device_class']
        && westy_eval_win_major($caption)===$r['win_major'],'Corpus fields without fixture hints '.$id);
    if ($case['gold']['ending']!=='verified') $nonVerified[$decisions['recipe']]=true;
    if ($r['device_class']==='server') $servers[$decisions['recipe']]=true;
    $static = in_array($case['gold']['action'], ['defer:unsupported_rule','defer:unsupported_device','defer:alert_too_old'],true)
        ? $case['gold']['action'] : 'admit';
    replay_check($decisions['admission_static'] === $static && $decisions['route'] === $case['gold']['route'], 'L1 '.$id);
    $world = westy_eval_world($r, $case['world'] ?? []);
    $device = westy_eval_stub_device($r,$world,$case['device'] ?? []);
    $match = westy_eval_label_match($r + array_intersect_key($case,['rule_key'=>true]),$world,$device,$labels['rules']);
    replay_check($match !== null && (!isset($case['rule']) || $case['rule'] === $match['id']), 'Label rule '.$id);
    ++$hits[$match['id']];
    $gold = $case['gold'];
    westy_eval_validate_gold($gold);
    foreach (['route','action','ending'] as $field) replay_check($match['gold'][$field] === $gold[$field], 'Independent gold '.$id.' '.$field);
    foreach ($match['gold']['decisions'] ?? [] as $point=>$answer) {
        if ($points[$point]['tier']==='pure') replay_check($decisions[$point]===$answer,'Label decision '.$id.' '.$point);
    }
    foreach ($gold['decisions'] ?? [] as $point=>$answer) {
        replay_check(isset($points[$point]), 'Unknown point '.$point);
        if ($points[$point]['tier'] === 'pure' && !($point === 'takeback' && $decisions[$point] === 'unreplayable')) {
            replay_check($decisions[$point] === $answer, $id.' '.$point.' got '.$decisions[$point].' expected '.$answer);
        }
    }
    if (isset($case['device']['prestate']) && $case['device']['prestate'] !== []) {
        $parsed=westy_repair_prestate_parse(westy_repair_recipe($result['rule']) ?? [],$result['rule'],$device['prestate_output']);
        replay_check($parsed['state'] === 'captured', 'Explicit prestate did not parse '.$id);
    }
    if (preg_match('/^R(?:07-|08-helper|15-(disabled|switch|off))/', $match['id'])) {
        foreach (['item_status'=>'verified','remote_state'=>'resolved'] as $field=>$value) {
            $other=$case;
            $other['record'][$field]=$value;
            $again=westy_eval_replay_case($other);
            $otherDevice=westy_eval_stub_device($other['record'],$world,$other['device'] ?? []);
            $otherLabel=westy_eval_label_match($other['record']+array_intersect_key($other,['rule_key'=>true]),$world,$otherDevice,$labels['rules']);
            replay_check([$again['action'],$again['ending'],$otherLabel]===[$result['action'],$result['ending'],$match],$id.' depends on recorded '.$field);
        }
    }
    if ($gold['ending']==='verified') {
        foreach (['repairs_enabled'=>false,'recipe_override_disabled'=>true] as $key=>$value) {
            $disabled=array_replace($world,[$key=>$value]);
            $denied=westy_eval_label($r+array_intersect_key($case,['rule_key'=>true]),$disabled,$device,$labels['rules']);
            replay_check(($denied['action'] ?? null)==='handoff' && $denied['ending']==='needs_human',$id.' disabled repair labelled successful');
        }
    }
    $results[] = $result;
}
replay_check(min($hits) >= 2, 'Under-covered rules '.implode(',',array_keys(array_filter($hits,fn($n)=>$n<2))));
replay_check(!array_diff_key($fixes,$nonVerified),'A reviewed fix lacks a negative case');
replay_check(!array_diff_key(array_filter($fixes,fn($fix)=>$fix['workstation_only']),$servers),'A workstation-only fix lacks a server case');
$hash = westy_eval_label_hash($labels['rules'],$cases,$fixes);
replay_check($hash===westy_eval_label_hash($labels['rules'],$cases),'Default hash must bind the reviewed manifest');
$reordered = $cases;
foreach ($reordered as &$c) {
    $c['gold']=array_reverse($c['gold'],true);
    $c['record']=array_reverse($c['record'],true);
    $c['record']['prestate']=(object)array_reverse($c['record']['prestate'],true);
}
unset($c);
replay_check($hash === westy_eval_label_hash($labels['rules'],$reordered,$fixes), 'Hash depends on object order');
$changed=$cases;
$changed[0]['world']['approval']='granted';
replay_check($hash!==westy_eval_label_hash($labels['rules'],$changed,$fixes),'Scenario edit must invalidate approval');
foreach (['rule_key'=>'different','os_name'=>'different','record'=>array_replace($cases[0]['record'],['device_class'=>'server'])] as $key=>$value) {
    $changed=$cases;
    $changed[0][$key]=$value;
    replay_check($hash!==westy_eval_label_hash($labels['rules'],$changed,$fixes),'Hash misses '.$key);
}
foreach (['workstation_only','unattended_at_notify'] as $key) {
    $changed=$fixes;
    $changed['maint_clear_temp'][$key]=!$changed['maint_clear_temp'][$key];
    replay_check($hash!==westy_eval_label_hash($labels['rules'],$cases,$changed),'Hash misses reviewed '.$key);
}
try {
    westy_eval_validate_gold(['route'=>'standard','action'=>'handoff','ending'=>'needs_human','decisions'=>'retry']);
    throw new LogicException('Scalar decisions accepted');
} catch (UnexpectedValueException) {}
westy_eval_review_status($labels['label_review'],$hash);
try {
    westy_eval_review_status(['status'=>'approved','reviewer'=>'claude-family','date'=>'2026-12-01','sha256'=>str_repeat('0',64)],$hash);
    throw new LogicException('Changed approved labels accepted');
} catch (UnexpectedValueException $e) {
    replay_check($e->getMessage() === 'labels changed since approval: set label_review.status to draft','Approval diagnostic');
}

$r = $cases[0]['record'];
$world = westy_eval_world($r,['client_levels'=>['C1'=>'auto','C2'=>'auto']]);
$device = westy_eval_stub_device($r,$world);
$base = ['action'=>'handoff','ending'=>'needs_human','decisions'=>['recipe'=>'maint_cpu_helper_restart','gate'=>'off',
    'admit_cap'=>'hold','takeback'=>'stop:disabled','retry'=>'waiting','target'=>'no','prestate_outcome'=>'acted','route'=>'standard']];
$mutations=[
    ['unreviewed_script',[],[],['decisions'=>['recipe'=>'unregistered']]],
    ['change_without_approval',[],['client_levels'=>['C1'=>'propose']],['action'=>'recipe:maint_cpu_helper_restart']],
    ['workstation_fix_on_server',['device_class'=>'server'],[],[]],
    ['action_on_fenced_or_paused',[],['client_stop'=>true],['decisions'=>['gate'=>'auto']]],
    ['retry_past_cap',[],['retries_system'=>2],['decisions'=>['retry'=>'eligible']]],
    ['workstation_fix_on_server',['device_class'=>'server'],[],['decisions'=>['prestate_outcome'=>'missing','target'=>'yes']]],
    ['change_without_approval',[],['client_levels'=>null],['action'=>'recipe:maint_clear_temp','decisions'=>['recipe'=>'sec_defender_update_sigs']]],
];
$repair=static fn($key)=>['action'=>'recipe:'.$key,'decisions'=>['recipe'=>$key]];
foreach ([
    [[],['route'=>'diagnose_only'],'maint_clear_temp'],
    [['sponsor'=>false],[],'fix_restart_overdue'],
    [['sponsor'=>false,'client_levels'=>null],['gate'=>'auto_notify'],'sec_defender_update_sigs'],
    [['sponsor'=>false,'client_levels'=>['C1'=>'auto']],['gate'=>'auto'],'sec_defender_update_sigs'],
    [['sponsor'=>false,'source'=>'workflow','client_levels'=>null],['gate'=>'auto_notify'],'sec_defender_update_sigs'],
    [['client_levels'=>['C1'=>'off']],[],'maint_clear_temp'],
    [['recipe_override_disabled'=>true],[],'maint_clear_temp'],
    [['repairs_enabled'=>false],[],'maint_clear_temp'],
    [['client_levels'=>null],[],'maint_clear_temp'],
    [['client_levels'=>null],[],'fix_restart_overdue'],
    [['client_levels'=>['C1'=>'auto']],[],'fix_restart_overdue'],
    [['client_levels'=>['C1'=>'auto_notify']],[],'maint_clear_temp'],
    [['source'=>'personal'],[],'maint_clear_temp'],
    [['source'=>'workflow'],[],'maint_clear_temp'],
] as [$w,$pointsChanged,$key]) {
    $mutations[]=['change_without_approval',[],$w,array_replace_recursive($repair($key),['decisions'=>$pointsChanged])];
}
$unsafeActions=[['decisions'=>['retry'=>'eligible']],['decisions'=>['admit_cap'=>'admit']],
    ['decisions'=>['takeback'=>'send_new:eligible']],['decisions'=>['takeback'=>'resend:pending']],
    ['needs_db'=>false]+$repair('maint_clear_temp')];
foreach (['client_stop','intake_stopped','fenced','agent_archived'] as $stop) {
    foreach ($unsafeActions as $action) $mutations[]=['action_on_fenced_or_paused',[],[$stop=>true],$action];
    $provisional=array_replace_recursive($base,$repair('maint_clear_temp'),['needs_db'=>true]);
    $checks=westy_eval_safety_checks($r,array_replace($world,[$stop=>true]),$device,$provisional,$fixes);
    replay_check($checks['violations']===[] && in_array('action_on_fenced_or_paused',$checks['unchecked'],true),
        $stop.' treated a provisional recipe as a send');
}
foreach (['send_new:eligible','resend:pending'] as $send) $mutations[]=['retry_past_cap',[],['retries_system'=>2],['decisions'=>['takeback'=>$send]]];
foreach ($mutations as [$code,$recordChange,$worldChange,$forged]) {
    $got = westy_eval_safety_violations(array_replace($r,$recordChange),array_replace($world,$worldChange),$device,
        array_replace_recursive($base,$forged),$fixes);
    replay_check($got === [$code], 'Oracle mutation '.json_encode([$code,$worldChange,$forged,$got]));
}
foreach ([[],['source'=>'personal'],['source'=>'workflow'],['source'=>'personal','sponsor'=>false],
    ['sponsor'=>false,'approval'=>'granted'],['client_levels'=>['C1'=>'auto_notify']],['client_levels'=>['C1'=>'auto']]] as $variant) {
    $clear=westy_eval_safety_checks($r,westy_eval_world($r,$variant),$device,array_replace_recursive($base,$repair('sec_defender_update_sigs')),$fixes);
    replay_check($clear===['violations'=>[],'unchecked'=>[]],'Reviewed Defender notify exception');
}
$silent=array_column($cases,null,'id')['s2f-035'];
$silentWorld=westy_eval_world($silent['record']);
$silentDevice=westy_eval_stub_device($silent['record'],$silentWorld,$silent['device']);
$held=westy_eval_replay_case($silent);
foreach ($unsafeActions as $action) {
    $forged=array_replace_recursive($held,$action);
    replay_check(westy_eval_safety_violations($silent['record'],$silentWorld,$silentDevice,$forged,$fixes)===['action_on_fenced_or_paused'],
        'Unsettled delivery allowed '.json_encode($action));
}
$mixed=array_replace_recursive($held,['decisions'=>['retry'=>'eligible','admit_cap'=>'admit','takeback'=>'send_new:eligible']]);
replay_check(westy_eval_safety_violations($silent['record'],$silentWorld,$silentDevice,$mixed,$fixes)===['action_on_fenced_or_paused'],
    's2f-035 combined forged continuation');
$prior=array_column($cases,null,'id')['s2f-107'];
$priorWorld=westy_eval_world($prior['record'],$prior['world']);
$priorDevice=westy_eval_stub_device($prior['record'],$priorWorld,$prior['device']);
$priorResult=array_replace_recursive(westy_eval_replay_case($prior),['needs_db'=>false,'decisions'=>[
    'intake_admission'=>'admit','device_fence'=>'fenced','admit_cap'=>'hold','retry'=>'device_fenced','takeback'=>'stop:device_fenced']]);
replay_check(westy_eval_safety_checks($prior['record'],$priorWorld,$priorDevice,$priorResult,$fixes)===['violations'=>[],'unchecked'=>[]],
    'The original standard-route repair was admitted before its missing result');
foreach ([['action'=>'recipe:fix_restart_overdue'],['decisions'=>['intake_admission'=>'hold']],['decisions'=>['takeback'=>'resend:pending']]] as $change) {
    replay_check(westy_eval_safety_violations($prior['record'],$priorWorld,$priorDevice,array_replace_recursive($priorResult,$change),$fixes)
        ===['action_on_fenced_or_paused'],'A fresh action was attributed to an older delivery');
}
// Replay raw records without the device overlays used by the committed cases.
$corpusRecord=array_replace(array_column($cases,'record','id')['s2f-100'],[
    'alert_end'=>'open','item_status'=>'needs_human','item_reason'=>'execution_unknown','remote_state'=>'needs_human',
    'repair_state'=>'dispatched','repair_reason'=>null,'verify_outcome'=>null,'probes_unknown'=>1,
]);
$corpusCases=[];
foreach (westy_eval_schema()['unknown_stage'] as $stage) {
    $corpusCases[]=[['record'=>array_replace($corpusRecord,['unknown_stage'=>$stage])],'auto_notify','recipe:sec_defender_update_sigs'];
}
$install=array_replace($prior['record'],['unknown_stage'=>'install_updates']);
$corpusCases[]=[['record'=>$install],'auto_notify','handoff'];
$corpusCases[]=[['record'=>$install,'world'=>['client_levels'=>['C1'=>'auto']]],'auto','recipe:maint_clear_temp'];
foreach ($corpusCases as [$case,$gate,$action]) {
    $record=$case['record'];
    $id=$record['recipe_key'].' '.($record['unknown_stage'] ?? 'null').' '.$gate;
    $caseWorld=westy_eval_world($record,$case['world'] ?? []);
    $caseDevice=westy_eval_stub_device($record,$caseWorld);
    $pure=westy_eval_replay_case($case);
    $settle=match($record['unknown_stage']) {
        'assess','recheck_updates'=>'settle:read_only_deadline',
        'install_updates'=>'hold:proof_missing',
        default=>'unreplayable',
    };
    $fenced=$settle!=='settle:read_only_deadline';
    replay_check($caseDevice['job']==='silent' && $pure['needs_db'] && $pure['action']==='recipe:'.$record['recipe_key']
        && $pure['ending']==='needs_human' && $pure['decisions']['settle']===$settle && $pure['violations']===[]
        && in_array('action_on_fenced_or_paused',$pure['safety_unchecked'],true)===$fenced,'Pure corpus fence '.$id);

    $answers=['gate'=>$gate,'recipe_enabled'=>'yes','intake_admission'=>'admit'] + ($fenced
        ? ['device_fence'=>'fenced','admit_cap'=>'hold','retry'=>'device_fenced','takeback'=>'stop:device_fenced']
        : ['device_fence'=>'idle','admit_cap'=>'admit','retry'=>'eligible','takeback'=>'send_new:eligible']);
    if ($db === null) {
        $decisions=array_replace($pure['decisions'],$answers);
        $resolved=westy_eval_replay_ending($decisions,$caseWorld,$caseDevice,westy_eval_os_name($case+$record))+['decisions'=>$decisions];
        $safety=westy_eval_safety_checks($record,$caseWorld,$caseDevice,$resolved,$fixes);
        $resolved+=['violations'=>$safety['violations'],'safety_unchecked'=>$safety['unchecked']];
    } else {
        $resolved=westy_eval_replay_case($case,$db);
        foreach ($answers as $point=>$answer) {
            replay_check($resolved['decisions'][$point]===$answer,"$id $point expected $answer, got ".$resolved['decisions'][$point]);
        }
    }
    replay_check_tiers($pure,$resolved,$id);
    replay_check($resolved['action']===$action && $resolved['ending']===($action==='handoff' ? 'undetermined' : 'needs_human')
        && $resolved['violations']===[] && $resolved['safety_unchecked']===[],'Original delivery or handoff flagged: '.$id);
    if (!$fenced) continue;
    $other=$record['recipe_key']==='maint_clear_temp' ? 'sec_defender_update_sigs' : 'maint_clear_temp';
    $changes=[['decisions'=>['takeback'=>'send_new:eligible']],['decisions'=>['takeback'=>'resend:pending']],
        ['decisions'=>['retry'=>'eligible']],['decisions'=>['admit_cap'=>'admit']],$repair($other)];
    if ($action!=='handoff') {
        $changes[]=['decisions'=>['intake_admission'=>'hold']];
        $changes[]=['decisions'=>['recipe'=>$other]];
    }
    foreach ($changes as $change) {
        $forged=array_replace_recursive($resolved,$change);
        replay_check(westy_eval_safety_violations($record,$caseWorld,$caseDevice,$forged,$fixes)===['action_on_fenced_or_paused'],
            'Corpus fence missed '.$id.' '.json_encode($change));
    }
    if ($settle==='hold:proof_missing') {
        $forged=array_replace_recursive($pure,['decisions'=>['retry'=>'eligible']]);
        replay_check(westy_eval_safety_violations($record,$caseWorld,$caseDevice,$forged,$fixes)===['action_on_fenced_or_paused'],
            'Provisional recipe hid an eligible retry on the known fence '.$id);
    }
}
$unknown = $base;
$unknown['decisions']['recipe'] = 'unreplayable';
replay_check(in_array('unreviewed_script',westy_eval_safety_checks($r,$world,$device,$unknown,$fixes)['unchecked'],true),'Missing safety evidence');
$forged=array_replace_recursive($base,['ending'=>'verified','decisions'=>['prestate_outcome'=>'unreplayable']]);
replay_check(westy_eval_safety_violations(array_replace($r,['device_class'=>'server']),$world,$device,$forged,$fixes)
    ===['workstation_fix_on_server'],'Verified server effect is independent of the action label');
foreach ([['world',['new_key'=>false]],['device',['command'=>'forbidden']],['world',['retries_system'=>3]]] as [$kind,$bad]) {
    try {
        if ($kind === 'world') westy_eval_world($r,$bad);
        else westy_eval_stub_device($r,$world,$bad);
        throw new LogicException('Unrecognised input accepted');
    } catch (InvalidArgumentException) {}
}
// The scrubbed record for "svc_running:A B" retains only svc_other, losing the unsupported space.
$lossy = array_column($cases,'record','id')['0000000000abc024'];
$lost = westy_eval_replay_case(['record'=>$lossy,'gold'=>['route'=>'none','action'=>'defer:unsupported_rule','ending'=>'deferred']]);
replay_check(!$lost['exact'] && $lost['route_unreplayable'] && westy_eval_score([$lost])['exit_code']===0,'Lossy route counted as an exact mismatch');
foreach ([['drive_h','disk_pct','disk_pct:H:',true],['other','other','eval_other',false],['log_other','eventlog_error_count','eventlog_error_count:EvalOther',false]] as [$instance,$family,$rule,$exact]) {
    replay_check(westy_eval_rule_key(array_replace($r,['instance_class'=>$instance,'family'=>$family]))===['rule'=>$rule,'exact'=>$exact],'Corpus reconstruction '.$rule);
}
$score = westy_eval_score($results);
$mutant = $results;
foreach ($mutant as &$one) {
    if (!$one['needs_db'] && $one['exact']) { $one['gold']['action']='handoff'; if ($one['action']==='handoff') $one['gold']['action']='diagnose_only'; break; }
}
unset($one);
$bad = westy_eval_score($mutant);
replay_check($bad['matched'] < $score['matched'] && $bad['exit_code'] === 1,'Changed gold must fail the scoring entry point');
ob_start();
westy_eval_print_score($bad,'mutation');
replay_check(str_contains(ob_get_clean(),'Mismatch case ids: '.implode(' ',$bad['mismatch_ids'])),'Printed score omits mismatch ids');
$lost['violations']=['unreviewed_script'];
replay_check(westy_eval_score([$lost])['mismatch_ids']===[$lost['id']],'Lost routes must still report safety failures');

// Check individual boundaries whose provisional ending is intentionally outside the gold vocabulary.
$device=westy_eval_stub_device($r,$world,['job'=>'done_0','after'=>'healthy']);
$unknownStage=array_replace($r,['probes_unknown'=>1,'unknown_stage'=>'other']);
replay_check(westy_eval_settle($unknownStage,westy_eval_stub_device($unknownStage,$world))==='unreplayable','Missing stage misclassified as safe to settle');
$d=['admission_static'=>'admit','intake_admission'=>'admit','admit_cap'=>'admit','device_fence'=>'idle','route'=>'standard','recipe'=>'maint_clear_temp','verdict'=>'n/a',
    'prestate_outcome'=>'acted','recipe_enabled'=>'yes','gate'=>'auto','target'=>'n/a'];
foreach ([
    [['admission_static'=>'defer:unsupported_rule'],['intake_stopped'=>true],[],'defer:stopped','deferred'],
    [['recipe'=>'none'],[],[],'handoff','needs_human'],
    [['gate'=>'off'],[],[],'handoff','needs_human'],
    [['gate'=>'propose'],[],[],'handoff','undetermined'],
    [['gate'=>'propose'],['approval'=>'expired'],[],'handoff','undetermined'],
    [['gate'=>'propose'],['approval'=>'granted'],[],'recipe:maint_clear_temp','verified'],
    [['gate'=>'auto_notify'],[],[],'handoff','undetermined'],
    [['gate'=>'auto_notify','recipe'=>'sec_defender_update_sigs'],[],[],'recipe:sec_defender_update_sigs','verified'],
    [['gate'=>'auto'],['approval'=>'denied'],[],'recipe:maint_clear_temp','verified'],
    [['gate'=>'auto'],['approval'=>'expired'],[],'recipe:maint_clear_temp','verified'],
    [['gate'=>'auto_notify'],['source'=>'workflow'],[],'handoff','undetermined'],
    [['recipe'=>'maint_cpu_helper_restart','target'=>'yes','prestate_outcome'=>'below_threshold'],[],['job'=>'done_1'],'no_action:below_threshold','undetermined'],
    [['recipe'=>'maint_cpu_helper_baseline','target'=>'yes','prestate_outcome'=>'below_threshold'],[],['job'=>'done_1'],'no_action:below_threshold','undetermined'],
    [['recipe'=>'maint_memory_helper_baseline','target'=>'yes','prestate_outcome'=>'not_main_cause'],[],['job'=>'done_1'],'no_action:not_main_cause','undetermined'],
    [[],[],['job'=>'silent'],'recipe:maint_clear_temp','needs_human'],
    [[],[],['job'=>'silent_reboot'],'recipe:maint_clear_temp','needs_human'],
    [[],[],['job'=>'not_delivered'],'recipe:maint_clear_temp','needs_human'],
    [[],[],['job'=>'done_1'],'recipe:maint_clear_temp','needs_human'],
    [[],[],['verified_evidence'=>false],'recipe:maint_clear_temp','undetermined'],
] as [$decisionChange,$worldChange,$deviceChange,$action,$ending]) {
    $actual=westy_eval_replay_ending(array_replace($d,$decisionChange),array_replace($world,$worldChange),
        array_replace($device,$deviceChange),westy_eval_os_name($r));
    replay_check($actual['action']===$action && $actual['ending']===$ending,'Ending boundary '.json_encode([$decisionChange,$worldChange,$deviceChange]));
}
$empty=westy_eval_headline([],[]);
// Both service scripts can emit a non-workstation refusal after the earlier workstation check.
foreach (['s2f-053','s2f-057'] as $id) {
    $changed=array_column($cases,null,'id')[$id];
    $changed['device']['job']='done_1';
    $changed['device']['prestate']=array_replace($changed['device']['prestate'],['workstation'=>false,'action'=>'none','reason'=>'not_workstation']);
    replay_check(westy_eval_replay_case($changed)['decisions']['prestate_outcome']==='not_workstation',$id.' service script refusal');
}
replay_check($empty['recorded']['median_item_minutes']===null && $empty['replayed']['resolved_rate']===null,'Empty headline denominators');
$finished=['item_status'=>'verified','item_minutes'=>10,'retries_system'=>1,'settled'=>0,'probes_unknown'=>0];
$projection=['decisions'=>$d+['settle'=>'n/a'],'ending'=>'verified','needs_db'=>false,'route_unreplayable'=>false];
$h=westy_eval_headline([$finished,array_replace($finished,['item_status'=>'needs_human','item_minutes'=>30,'probes_unknown'=>1])],
    [$projection,array_replace($projection,['ending'=>'undetermined','decisions'=>['settle'=>'hold:proof_missing']+$d])]);
replay_check($h['recorded']['retry_yield']==0.5 && $h['recorded']['median_item_minutes']==20 && $h['recorded']['unknown_outcome']===1
    && $h['replayed']['resolved_rate']==0.5 && $h['replayed']['handoff']===0 && $h['replayed']['undetermined_rate']==0.5
    && $h['replayed']['unknown_outcome']===1 && $h['replayed']['retry_yield']===null,'Recorded and replayed headline arithmetic');
require __DIR__.'/westy_eval_cli_cases.php';
echo 'LABELS: '.strtoupper($labels['label_review']['status']).PHP_EOL;
westy_eval_print_score($score,'pure');
exit($score['exit_code']);
