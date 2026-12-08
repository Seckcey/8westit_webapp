<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/westy_lesson_sources.php';
require_once __DIR__.'/../lib/westy_workflow_learning.php';

function cfg(string $key, mixed $default = null): mixed { return $GLOBALS['settings'][$key] ?? $default; }
function source_check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); }
function source_attempt(string $rule, array $facts): array
{
    $parsed = westy_repair_prestate_parse(westy_repair_recipe($rule),$rule,'MP-PRESTATE-V1 '.json_encode($facts,JSON_THROW_ON_ERROR));
    source_check($parsed['state'] === 'captured','valid fixture for '.$rule);
    return ['state'=>'failed','prestate_state'=>'captured','prestate_json'=>$parsed['json'],
        'prestate_sha256'=>$parsed['sha256'],'job_status'=>'error','exit_code'=>1];
}
$memory = ['total_bytes'=>4294967296,'top_category'=>'listed_helper','helper'=>'WmiPrvSE','helper_bytes'=>1000,
    'action'=>'none','reason'=>'below_threshold'];
$cpu = ['logical_processors'=>4,'total_cpu_pct'=>74,'top_category'=>'listed_helper','helper'=>'WmiPrvSE',
    'helper_cpu_pct'=>30,'action'=>'none','reason'=>'not_main_cause'];
$service = ['name'=>'WSearch','status'=>'Stopped','start_type'=>'Manual'];
$drive = ['drive'=>'D:','free_bytes'=>50,'size_bytes'=>1000,'candidate_items'=>1,'candidate_bytes'=>500,'workstation'=>true];
foreach ([['mem',$memory,'below_threshold'],['cpu',$cpu,'not_main_cause'],['svc_running:WSearch',$service,'nonautomatic'],
    ['disk_pct:D:',$drive,'below_threshold'],['disk_pct:D:',array_replace($drive,['workstation'=>false]),null],
    ['disk_pct:D:',array_replace($drive,['candidate_bytes'=>1073741824]),null],
    ['svc_running:WSearch',array_replace($service,['start_type'=>'Automatic']),null]] as [$rule,$facts,$expected]) {
    $row = source_attempt($rule,$facts);
    source_check(westy_no_action_reason($rule,$row) === $expected,$rule.' classification');
    source_check(westy_no_action_reason($rule,array_replace($row,['job_status'=>'done','exit_code'=>'1'])) === $expected,
        $rule.' classification with done/1');
}
foreach (['acted','not_workstation','service_unavailable'] as $reason) {
    $facts = array_replace($memory,['reason'=>$reason,'action'=>$reason === 'acted' ? 'end_process' : 'none']);
    source_check(westy_no_action_reason('mem',source_attempt('mem',$facts)) === null,'excluded '.$reason);
}
$attempt = source_attempt('mem',$memory);
foreach ([['prestate_sha256'=>str_repeat('0',64)],['prestate_json'=>$attempt['prestate_json']."\nextra"],['prestate_state'=>'missing'],
    ['exit_code'=>0],['exit_code'=>2],['exit_code'=>null],['job_status'=>'expired'],['state'=>'verified'],['state'=>'observing']] as $change) {
    source_check(westy_no_action_reason('mem',array_replace($attempt,$change)) === null,'unproven '.json_encode($change));
}
source_check(westy_no_action_reason('offline',$attempt) === null,'no recipe');
foreach (['below_threshold','not_main_cause'] as $reason) {
    source_check(WESTY_NO_ACTION_SENTENCES[$reason] === westy_repair_no_action_sentence($reason),'existing helper wording');
}
source_check(WESTY_NO_ACTION_SENTENCES['nonautomatic'] === trim(westy_repair_service_failure_note('svc_running:WSearch',
    source_attempt('svc_running:WSearch',$service),'error',1)), 'existing service wording');
$now = strtotime('2026-12-01 12:00:00 UTC');
$hash = str_repeat('a',64);
$row = static fn(string $why,int $days): array => ['rule'=>$why === 'nonautomatic' ? 'svc_running:WSearch' : 'cpu',
    'reason'=>$why,'script_sha256'=>$hash,'created_at'=>gmdate('Y-m-d H:i:s',$now-$days*86400),'verified'=>false];
foreach (WESTY_NO_ACTION_HOLD_DAYS as $reason=>$days) {
    foreach ([$days-1,$days,$days+1] as $age) {
        $recent = $row($reason,$age);
        $expected = $age < $days ? ['reason'=>$reason,'date'=>substr($recent['created_at'],0,10)] : null;
        source_check(westy_no_action_hold([$recent],$hash,$now) === $expected,"$reason at $age days");
    }
}
$previous = $row('nonautomatic',1);
source_check(westy_no_action_hold([],$hash,$now) === null && westy_no_action_hold([$previous],str_repeat('b',64),$now) === null,
    'empty history or revised body releases the hold');
foreach ([['reason'=>null],['verified'=>true]] as $change) {
    source_check(westy_no_action_hold([array_replace($previous,$change),$previous],$hash,$now) === null,'latest attempt wins');
}
foreach ([[],['no_action_hold'=>false],['no_action_hold'=>true],['no_action_hold'=>0],['no_action_hold'=>'false']] as $config) {
    $GLOBALS['settings']['westy_repairs'] = $config;
    source_check(westy_no_action_hold_enabled() === (($config['no_action_hold'] ?? true) !== false),'literal operator switch');
}
$rows = [$row('nonautomatic',0),$row('nonautomatic',1),$row('below_threshold',2),$row('not_main_cause',3)];
$notes = westy_no_action_note_block($rows,4000);
source_check(str_starts_with($notes,WESTY_NO_ACTION_RECALL_SEPARATOR) && substr_count($notes,trim(WESTY_NO_ACTION_RECALL_SEPARATOR)) === 1,'one note heading');
$records = json_decode(substr($notes,strlen(WESTY_NO_ACTION_RECALL_SEPARATOR)),true,32,JSON_THROW_ON_ERROR);
source_check(array_column($records,'result') === ['nonautomatic','below_threshold'],'two newest distinct reasons');
foreach ([$rows[0],$rows[2]] as $i=>$recent) source_check($records[$i] === ['fix'=>'recipe '.$recent['rule'],'result'=>$recent['reason'],
    'date'=>substr($recent['created_at'],0,10),'meaning'=>WESTY_NO_ACTION_SENTENCES[$recent['reason']]], 'only fixed note fields');
$driveMeaning = 'The fix changed nothing. Recycle Bin items older than 30 days totaled less than 1 GB.';
foreach (['disk_pct:D:'=>$driveMeaning, 'disk_free_gb:H:'=>$driveMeaning, 'mem'=>westy_repair_no_action_sentence('below_threshold')] as $rule=>$meaning) {
    $recent = array_replace($row('below_threshold',1),['rule'=>$rule]);
    $block = westy_no_action_note_block([$recent],4000);
    $note = json_decode(substr($block,strlen(WESTY_NO_ACTION_RECALL_SEPARATOR)),true,16,JSON_THROW_ON_ERROR)[0];
    source_check($note['fix'] === 'recipe '.$rule && $note['result'] === 'below_threshold' && $note['meaning'] === $meaning,
        'threshold note names the finding for '.$rule);
}
source_check(westy_no_action_note_block([array_replace($row('below_threshold',1),['rule'=>'disk_pct:C:'])],4000) === '',
    'a system temp cleanup cannot produce a helper or data-drive threshold note');
source_check(westy_no_action_note_block($rows,8) === '' && westy_no_action_note_block([],4000) === '', 'no partial notes');
foreach (['not a timestamp','2026-02-30 12:00:00',null] as $invalidDate) {
    $invalid = array_replace($previous,['created_at'=>$invalidDate]);
    source_check(westy_no_action_note_block([$invalid],4000) === '' && westy_no_action_hold([$invalid],$hash,$now) === null,
        'only a real retained timestamp can enter a note or hold');
}
source_check(!str_contains(westy_case_reference_json(['text'=>WESTY_NO_ACTION_RECALL_SEPARATOR]),trim(WESTY_NO_ACTION_RECALL_SEPARATOR)),
    'a stored note heading cannot create a new section');
foreach (WESTY_DEMAND_KEYED_ROUTES as $rule) {
    source_check(westy_route_diagnose_only($rule) && westy_repair_recipe($rule) === null,'demand SQL includes a repair route: '.$rule);
}
foreach (['agent_update_stalled','win_patch_install_failed','script_signal',
    'eventlog_error_count:Application','eventlog_error_count:System'] as $rule) source_check(westy_demand_cause($rule) === $rule,'demand '.$rule);
source_check(westy_demand_cause('eventlog_error_count:Security') === 'eventlog_error_count:other','other event log');
foreach (['mem','baseline:cpu','baseline:mem','svc_running:Spooler','offline','','eventlog_error_count:',"eventlog_error_count:System\n"] as $rule) {
    source_check(westy_demand_cause($rule) === null,'ineligible route '.$rule);
}
$ticket = ['status'=>'resolved','resolved_at'=>'2026-12-01T12:00:00Z','merged_into_id'=>null];
foreach (['resolved','needs_human','human_owned','working','closed_no_action'] as $state) {
    source_check(westy_demand_closed(['state'=>$state,'ticket'=>$ticket]) === in_array($state,['resolved','needs_human','human_owned'],true),$state);
}
foreach ([['status'=>'open'],['status'=>'in_progress'],['status'=>'waiting'],['merged_into_id'=>9],['resolved_at'=>null]] as $change) {
    source_check(!westy_demand_closed(['state'=>'human_owned','ticket'=>array_replace($ticket,$change)]),'insufficient closure');
}
echo "Lesson source checks passed\n";
