<?php
/** Decisions use a fixed UTC clock and the synthetic v1 fixture. No database or transport. */
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(2);
require_once __DIR__.'/../lib/westy_workflow_learning.php';
require_once __DIR__.'/../lib/capabilities.php';
require_once __DIR__.'/../lib/westy_workflow_continuation.php';
require_once __DIR__.'/../lib/westy_self_recovery.php';

function cfg(string $key,mixed $default=null): mixed { return $GLOBALS['handoff_config'][$key]??$default; }
function hr_check(bool $ok,string $name): void { if (!$ok) throw new RuntimeException($name); }

$contract=json_decode(file_get_contents(__DIR__.'/fixtures/westy_self_recovered_contract.json'),true,32,JSON_THROW_ON_ERROR);
$request=$contract['after_handoff']['request'];
$now=strtotime($request['occurred_at']);
$ago=static fn(int $seconds):string=>gmdate('Y-m-d H:i:s',$now-$seconds);
$policy=westy_self_recovery_policy();
$facts=['workflow_id'=>$request['workflow_key'],'tenant_id'=>1,'agent_id'=>4,'alert_id'=>6,'remote_version'=>2,
    'rule_key'=>'mem','metric_key'=>'mem','remote_state'=>'needs_human','pending_payload'=>null,'attempts'=>0,
    'binding_ok'=>true,'context_ok'=>true,'handoff_item_ok'=>true,'hardware_outcome'=>false,'handoff_at'=>$ago(2700),
    'is_archived'=>0,'os_name'=>'Windows 11','fenced'=>false,'paused'=>false,'session_status'=>'done','closed_at'=>$ago(2700),
    'single_current'=>true,'pending_work'=>false,'can_clear'=>true,'execution_unknown'=>false,'repairs_clear'=>true,
    'person_decision'=>false,'foreign_job'=>false,'foreign_run'=>false,'remote_work_clear'=>true,'alert_status'=>'resolved',
    'resolved_at'=>$ago(1800),'created_at'=>$ago(100000),'acked_by'=>null,'manual_resolve'=>false,'heartbeat_secs'=>60,
    'last_seen_at'=>$ago(1),'breach_level'=>'none','breach_since'=>null,'clear_since'=>null,'last_eval_at'=>$ago(30),
    'last_val'=>45,'compare_op'=>'gt','threshold'=>90,'competing_alert'=>false,'sample_count'=>3,'sample_at'=>$ago(30),
    'previous_closes'=>2,'recurring_handoff'=>false,'queued_count'=>2];
$decide=static fn(array $changes=[],bool $statusOk=true,array $options=[]):array=>
    westy_handoff_recovery_decide(array_replace($facts,$changes),$statusOk,array_replace($policy,$options),$now);
$want=static function(array $changes,string $decision,string $reason) use ($decide):void {
    hr_check($decide($changes)===['decision'=>$decision,'reason'=>$reason],$reason.' '.json_encode($changes));
};
$want([],'close','monitored');
foreach (['execution_unknown','permission_changed','approval_denied'] as $itemReason) {
    $item=['status'=>'needs_human','reason'=>$itemReason];
    $want(['handoff_item_ok'=>westy_handoff_recovery_item_ok($item)],'final','case_changed');
}
foreach (['needs_human','time_limit'] as $itemReason) {
    $want(['handoff_item_ok'=>westy_handoff_recovery_item_ok(['status'=>'needs_human','reason'=>$itemReason])],'close','monitored');
}
$want(['rule_key'=>'disk_pct'],'none','out_of_scope');
$want(['alert_status'=>'open'],'none','alert_open');
foreach ([
    'case_changed'=>['remote_state'=>'working','pending_payload'=>'{}','attempts'=>10,'binding_ok'=>false,'context_ok'=>false,
        'remote_version'=>0,'metric_key'=>'cpu','handoff_item_ok'=>false,'hardware_outcome'=>true],
    'device_unavailable'=>['is_archived'=>1,'os_name'=>'Windows Server','paused'=>true,'fenced'=>true],
    'session_unsettled'=>['session_status'=>'active','closed_at'=>null,'single_current'=>false,'pending_work'=>true],
    'change_or_intervention'=>['can_clear'=>false,'execution_unknown'=>true,'repairs_clear'=>false,'foreign_job'=>true,
        'foreign_run'=>true,'person_decision'=>true],
    'remote_work_unproven'=>['remote_work_clear'=>false],
    'not_monitoring_resolution'=>['acked_by'=>1,'manual_resolve'=>true,'ignored_resolution'=>true,'resolved_at'=>$ago(-1)],
    'cleared_before_handoff'=>['handoff_at'=>$ago(1800)],
    'repeated'=>['previous_closes'=>3],
    'close_limit'=>['queued_count'=>3],
] as $reason=>$changes) {
    foreach ($changes as $key=>$value) $want([$key=>$value],'final',$reason);
}
$want(['handoff_at'=>$ago(1799)],'final','cleared_before_handoff');
$want(['handoff_at'=>$ago(1801)],'close','monitored');
$want(['review_handoff'=>true],'final','cleared_before_handoff');
$want(['resolved_at'=>$ago(86400),'handoff_at'=>$ago(90000)],'close','monitored');
$want(['resolved_at'=>$ago(86401),'handoff_at'=>$ago(90000)],'final','expired');
$want(['previous_closes'=>3,'recurring_handoff'=>true],'final','repeated');
foreach (['resolved_at'=>$ago(29*60),'last_seen_at'=>$ago(151),'last_eval_at'=>$ago(301),'sample_at'=>$ago(301),
    'last_val'=>95,'competing_alert'=>true,'sample_count'=>2] as $key=>$value) $want([$key=>$value],'wait','monitoring_window');
$want(['sample_count'=>1,'resolved_at'=>$ago(7200),'handoff_at'=>$ago(7300)],'wait','monitoring_window');
$want(['rule_key'=>'baseline:cpu','metric_key'=>'cpu','baseline_status'=>'normal'],'close','monitored');
$want(['rule_key'=>'baseline:cpu','metric_key'=>'cpu','baseline_status'=>'elevated'],'wait','monitoring_window');
hr_check($decide(['resolved_at'=>$ago(900)],true,['window_min'=>15])['decision']==='close'
    && $decide(['resolved_at'=>$ago(899)],true,['window_min'=>15])['decision']==='wait','inclusive 900 second minimum');

$w=['id'=>$request['workflow_key'],'customer_id'=>$request['customer_id'],'tenant_slug'=>'fixture',
    'alert_id'=>6,'ticket_id'=>10,'remote_version'=>2];
$v2=westy_continuation_request($w);
$ticket=['status'=>'open','assignee_id'=>null,'client_id'=>1,'merged_into_id'=>null,'resolved_at'=>null];
$status=array_intersect_key($v2,array_flip(['schema_version','action','event_key','workflow_key','tenant_slug','customer_id','alert_key']))
    +['ok'=>true,'version'=>2,'state'=>'needs_human','ticket_id'=>10,'ticket_url'=>$contract['receipt']['ticket_url'],
        'receipt_id'=>null,'replayed'=>false,'binding'=>['client_id'=>1,'status'=>'active'],'ticket'=>$ticket,
        'pending_grant'=>null,'accepted_continuation'=>null];
hr_check(westy_handoff_recovery_status_ok($w,$status)
    && westy_handoff_recovery_status_ok($w,array_replace_recursive($status,['ticket'=>['assignee_id'=>1]])),'assigned or unassigned open ticket');
$grant=['grant_key'=>westy_workflow_uuid(),'assignee_id'=>1,'expected_version'=>2,'created_at'=>$request['occurred_at']];
foreach ([['state'=>'human_owned'],['version'=>3],['ticket_id'=>11],['action'=>'resume'],['replayed'=>true],
    ['tenant_slug'=>'other'],['customer_id'=>westy_workflow_uuid()],['workflow_key'=>westy_workflow_uuid()],['alert_key'=>'alert:7'],
    ['ticket'=>['merged_into_id'=>1]],['ticket'=>['status'=>'in_progress']],['ticket'=>['resolved_at'=>$request['occurred_at']]],
    ['ticket'=>['assignee_id'=>1],'pending_grant'=>$grant],['ticket'=>['assignee_id'=>1],'pending_grant'=>$grant+['issuer'=>'system']]] as $change) {
    $ok=westy_handoff_recovery_status_ok($w,array_replace_recursive($status,$change));
    hr_check(!$ok && $decide([],$ok)===['decision'=>'final','reason'=>'ticket_touched'],'H0 '.json_encode($change));
}
hr_check($policy['after_handoff']===true,'absent option enables handoff recovery');
$GLOBALS['handoff_config']['westy_workflow']=['self_recovered'=>['after_handoff'=>false]];
$p=westy_self_recovery_policy();
$working=array_replace($facts,['remote_state'=>'working','queued_count'=>0]);
hr_check($decide([],true,$p)['decision']==='none' && westy_self_recovery_decide($working,$p,$now)['decision']==='close','handoff-only switch');
foreach ([['after_handoff'=>'true'],['enabled'=>false]] as $options) {
    $GLOBALS['handoff_config']['westy_workflow']=['self_recovered'=>$options];
    $p=westy_self_recovery_policy();
    hr_check(!$p['enabled'] && $decide([],true,$p)['decision']==='none'
        && westy_self_recovery_decide($working,$p,$now)['decision']==='none','both paths disabled');
}
$report=str_repeat('observed ',75); $findings=str_repeat('finding ',350);
hr_check(westy_handoff_recovery_summary(30,$report,$findings)===$request['summary']."\n".westy_case_text($report,300)."\n".westy_case_text($findings,1600),
    'exact fixed text and bounded report and findings');
$proof=westy_handoff_recovery_proof($facts,30);
foreach ($proof as $key=>$value) hr_check($request[$key]===$value,'contract proof '.$key);
foreach (['handoff_at'=>$ago(2701),'remote_version'=>3] as $key=>$value)
    hr_check(westy_handoff_recovery_proof(array_replace($facts,[$key=>$value]),30)['evidence_sha256']!==$proof['evidence_sha256'],'digest binds '.$key);
hr_check(westy_self_recovery_proof($facts,30)['evidence_sha256']!==$proof['evidence_sha256'],'distinct from the working proof');
echo "After-handoff recovery decisions passed\n";
