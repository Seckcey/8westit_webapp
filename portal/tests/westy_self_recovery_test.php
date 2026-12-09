<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/westy_workflow_learning.php';
require_once __DIR__.'/../lib/capabilities.php';
require_once __DIR__.'/../lib/westy_self_recovery.php';

function cfg(string $key, mixed $default=null): mixed { return $GLOBALS['sr_config'][$key] ?? $default; }
function sr_check(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); }

$policy=westy_self_recovery_policy();
sr_check($policy===['enabled'=>true,'window_min'=>30,'max_wait_min'=>60,'repeat_limit'=>3,'after_handoff'=>true],'default policy');
foreach ([false, null, 'on', ['enabled'=>false], ['enabled'=>1], ['window_min'=>'30'], ['max_wait_min'=>null],
    ['repeat_limit'=>3.5], ['unexpected'=>true]] as $bad) {
    $GLOBALS['sr_config']['westy_workflow']=['self_recovered'=>$bad];
    sr_check(!westy_self_recovery_policy()['enabled'],'malformed or disabled policy');
}
foreach ([[1,0,1,15,30,2],[300,1000,25,240,480,10],[240,60,3,240,255,3]] as [$win,$wait,$limit,$a,$b,$c]) {
    $GLOBALS['sr_config']['westy_workflow']=['self_recovered'=>['window_min'=>$win,'max_wait_min'=>$wait,'repeat_limit'=>$limit]];
    sr_check(array_values(westy_self_recovery_policy())===[true,$a,$b,$c,true],'policy clamps');
}
$now=1800000000;
$ago=static fn(int $seconds): string => gmdate('Y-m-d H:i:s',$now-$seconds);
$pc=['os_name'=>'Windows 11','rustdesk_id'=>'','rustdesk_version'=>'','heartbeat_secs'=>60];
$absent=['installed'=>false,'service'=>'not-installed','id_present'=>false,'credential_present_current_heartbeat'=>false,
    'status_received_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-5)];
$absence=static fn(array $device,array $status):bool=>westy_self_recovery_rustdesk_absent(
    array_replace($pc,$device,['rustdesk_status_json'=>json_encode($status)]),$now-1800,$now);
sr_check($absence([],$absent),'fresh device report confirms RustDesk absent');
foreach ([['rustdesk_id'=>'123'],['rustdesk_version'=>'1.4']] as $known)
    sr_check(!$absence($known,$absent),'reported RustDesk allows a direct viewer');
foreach ([[],['installed'=>true],['service'=>'not-probed'],['id_present'=>true],['credential_present_current_heartbeat'=>true],
    ['status_received_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-1900)]] as $change)
    sr_check(!$absence([],$change?array_replace($absent,$change):[]),'unavailable or contradictory RustDesk history cannot prove absence');
sr_check($absence(['os_name'=>'Linux'],[]) && $absence(['os_name'=>'macOS'],array_replace($absent,['remote'=>['artifact'=>['installed'=>'missing']]])),
    'unsupported Linux route and confirmed missing Mac app');
$facts=['workflow_id'=>'77358d12-845d-4703-bf0b-4e920d8b4203','tenant_id'=>1,'agent_id'=>4,'alert_id'=>6,
    'rule_key'=>'mem','metric_key'=>'mem','remote_state'=>'working','pending_payload'=>null,'attempts'=>0,
    'binding_ok'=>true,'context_ok'=>true,'is_archived'=>0,'os_name'=>'Windows 11','fenced'=>false,'paused'=>false,
    'session_status'=>'done','closed_at'=>$ago(1700),'single_current'=>true,'pending_work'=>false,
    'can_clear'=>true,'execution_unknown'=>false,'repairs_clear'=>true,'person_decision'=>false,
    'foreign_job'=>false,'foreign_run'=>false,'remote_work_clear'=>true,'alert_status'=>'resolved','resolved_at'=>$ago(1800),
    'created_at'=>$ago(3600),'acked_by'=>null,'manual_resolve'=>false,'heartbeat_secs'=>60,'last_seen_at'=>$ago(5),
    'breach_level'=>'none','breach_since'=>null,'clear_since'=>null,'last_eval_at'=>$ago(30),'last_val'=>45,
    'compare_op'=>'gt','threshold'=>90,'competing_alert'=>false,'sample_count'=>3,'sample_at'=>$ago(30),
    'previous_closes'=>2,'recurring_handoff'=>false,'queued_count'=>0];
$decide=static fn(array $changes=[],array $p=[]) => westy_self_recovery_decide(array_replace($facts,$changes),array_replace($policy,$p),$now)['decision'];
sr_check(westy_self_recovery_ineligible($facts,$now)===null && westy_self_recovery_ineligible($facts,$now,'working')===null,
    'the original working fixture still qualifies with the default entry state');
sr_check($decide()==='close' && $decide(['session_status'=>'error'])==='close','eligible closed session');
sr_check($decide([],['enabled'=>false])==='none','disabled falls through');
foreach (['remote_state'=>'needs_human','pending_payload'=>'{}','attempts'=>10,'binding_ok'=>false,'context_ok'=>false,
    'rule_key'=>'disk_pct','metric_key'=>'cpu','os_name'=>'Windows Server 2022','is_archived'=>1,'fenced'=>true,'paused'=>true,
    'session_status'=>'active','closed_at'=>null,'single_current'=>false,'pending_work'=>true,'can_clear'=>false,
    'execution_unknown'=>true,'repairs_clear'=>false,'person_decision'=>true,'foreign_job'=>true,'foreign_run'=>true,'remote_work_clear'=>false,
    'alert_status'=>'open','resolved_at'=>null,'created_at'=>$ago(100),'acked_by'=>2,'manual_resolve'=>true] as $key=>$v) {
    sr_check($decide([$key=>$v])==='none','ineligible '.$key);
}
sr_check($decide(['os_name'=>' '])==='none','unknown OS');
sr_check($decide(['resolved_at'=>$ago(-1)])==='none','future resolution');
foreach (['last_seen_at'=>$ago(151),'last_eval_at'=>$ago(301),'breach_level'=>'warning','breach_since'=>$ago(3),
    'clear_since'=>$ago(4),'last_val'=>91,'threshold'=>null,'compare_op'=>'unknown','sample_count'=>2,
    'sample_at'=>$ago(301),'competing_alert'=>true] as $key=>$v) sr_check($decide([$key=>$v])==='wait','missing proof '.$key);
foreach (['last_eval_at'=>$ago(-1),'last_seen_at'=>$ago(-1),'sample_at'=>$ago(-1)] as $key=>$v)
    sr_check($decide([$key=>$v])==='wait','future reading '.$key);
sr_check($decide(['last_seen_at'=>$ago(150),'last_eval_at'=>$ago(300),'sample_at'=>$ago(300)])==='close','inclusive freshness');
sr_check($decide(['last_eval_at'=>$ago(1801),'resolved_at'=>$ago(1800)])==='wait','evaluation predates resolution');
foreach ([['gt',90,'close'],['gte',90,'wait'],['lt',90,'close'],['lte',90,'wait'],['eq',89,'close'],['eq',90,'wait']] as [$op,$val,$want])
    sr_check($decide(['last_val'=>$val,'compare_op'=>$op])===$want,'threshold '.$op.'/'.$val);
foreach ([29=>'wait',30=>'close'] as $minutes=>$want) sr_check($decide(['resolved_at'=>$ago(60*$minutes)])===$want,'window '.$minutes);
foreach ([59=>'wait',60=>'handoff_cleared',61=>'handoff_cleared'] as $minutes=>$want)
    sr_check($decide(['resolved_at'=>$ago(60*$minutes),'created_at'=>$ago(7200),'sample_count'=>1])===$want,'deadline '.$minutes);
sr_check($decide(['previous_closes'=>3])==='handoff_recurring' && $decide(['previous_closes'=>3,'recurring_handoff'=>true])==='close','repeat limit and one weekly handoff');
sr_check($decide(['queued_count'=>2])==='handoff_cleared','two frozen close attempts');
foreach (['normal'=>'close','elevated'=>'wait','anomalous'=>'wait','insufficient'=>'wait','no_data'=>'wait'] as $band=>$want)
    sr_check($decide(['rule_key'=>'baseline:cpu','metric_key'=>'cpu','baseline_status'=>$band,'threshold'=>null,'last_eval_at'=>null])===$want,'baseline '.$band);
$prefix='The alert cleared on its own. Westy checked the computer and changed nothing. Monitoring has stayed clear for 30 minutes.';
sr_check(westy_self_recovery_summary(30,true,'','')===$prefix,'a finished probe supports the check claim');
sr_check(westy_self_recovery_summary(30,false,'The alert cleared while Westy was checking this computer.','')==='The alert cleared on its own. Westy changed nothing. Monitoring has stayed clear for 30 minutes.',
    'monitoring alone makes no check claim');
$report=str_repeat('word ',75); $findings=str_repeat('fact ',350);
sr_check(westy_self_recovery_summary(30,true,$report,$findings)===$prefix."\n".westy_case_text($report,300)."\n".westy_case_text($findings,1600),'only bounded report and findings');
$proof=westy_self_recovery_proof($facts,30);
sr_check($proof['verification_method']==='alert_self_recovery' && $proof['job_id']===null && $proof['job_completed_at']===null
    && $proof['alert_resolved_at']===gmdate('Y-m-d\TH:i:s\Z',$now-1800),'monitoring proof with no job');
foreach (['workflow_id'=>'other','tenant_id'=>2,'agent_id'=>5,'alert_id'=>7,'rule_key'=>'baseline:mem','resolved_at'=>$ago(1801),'sample_at'=>$ago(31)] as $key=>$v)
    sr_check(westy_self_recovery_proof(array_replace($facts,[$key=>$v]),30)['evidence_sha256']!==$proof['evidence_sha256'],'digest binds '.$key);
sr_check(westy_self_recovery_proof($facts,31)['evidence_sha256']!==$proof['evidence_sha256'],'digest binds window');
$contract=json_decode(file_get_contents(__DIR__.'/fixtures/westy_self_recovered_contract.json'),true,32,JSON_THROW_ON_ERROR);
$example=westy_self_recovery_proof(array_replace($facts,['resolved_at'=>'2026-12-06 12:00:00','sample_at'=>'2026-12-06 12:29:30']),30);
foreach ($example as $field=>$value) sr_check($contract['request'][$field]===$value,'shared contract proof '.$field);
$case=westy_case_project(['id'=>6,'bound_workflow'=>$facts['workflow_id'],'status'=>'done','remote_state'=>'closed_self_recovered',
    'closed_at'=>$ago(1),'pending_payload'=>null,'problem'=>'Memory alert','report'=>'Monitoring clear.'],[],[],[]);
sr_check($case['outcome']==='self_recovered' && !$case['verification']['accepted_monitoring_recovery'],'learning records self-recovery without a verified fix');
// The switch must bypass database access for every old state and every receiver outcome.
$GLOBALS['sr_config']['westy_workflow']=['self_recovered'=>['enabled'=>false]];
$unused=new class extends PDO { public function __construct() {} };
foreach (['active','done','error'] as $state) {
    sr_check(westy_self_recovery_step($unused,['status'=>$state],[])===null,'disabled reconcile bypasses all self-recovery reads');
    sr_check(!westy_self_recovery_release($unused,['status'=>$state],[]),'disabled diagnostic release makes no reads');
}
echo "Self-recovery decisions passed\n";
