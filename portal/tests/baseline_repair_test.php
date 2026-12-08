<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/baseline_repair.php';
function expect_state(array $out,string $state,string $reason): void {
    if ($out['state']!==$state || $out['reason']!==$reason) throw new RuntimeException(json_encode($out));
}
$finish=1800000000;
$at=static fn(int $offset):string=>gmdate('Y-m-d H:i:s',$finish+$offset);
$r=['state'=>'dispatched','reason'=>'none','healthy_since'=>null,'last_evidence_at'=>null,'verified_at'=>null];
$samples=[];
foreach ([900,1800,2700,3600,4500] as $t) $samples[]=['observed_at'=>$at($t),'healthy'=>1];
$e=['lineage_valid'=>true,'rule_key'=>'baseline:mem','job_status'=>'done','exit_code'=>0,'finished_at'=>$at(0),
    'alert_status'=>'resolved','resolved_at'=>$at(900),'active_same_rule_count'=>0,'outcome_state'=>'healed',
    'verification_timeout_min'=>360,'samples'=>$samples,'last_eval_at'=>$at(4500),'breach_level'=>'none'];
$decide=static fn(array $extra=[],int $offset=4500,array $attempt=[])=>westy_baseline_recovery($attempt+$r,$extra+$e,$finish+$offset);
foreach (['failed','recurrence','undoing'] as $state) expect_state($decide([],4500,['state'=>$state]),$state,'none');
foreach ([['lineage_valid'=>false],['rule_key'=>'baseline:disk']] as $invalid) expect_state($decide($invalid),'failed','lineage_changed');
foreach ([['job_status'=>'expired'],['job_status'=>'error'],['exit_code'=>1]] as $bad) expect_state($decide($bad),'failed','execution_not_successful');
expect_state($decide(['job_status'=>'running']),'dispatched','none');
$verified=$decide();
expect_state($verified,'verified','sustained_monitoring');
expect_state($decide([],5700),'verified','sustained_monitoring');
expect_state($decide([],5701),'observing','none');
foreach ([['samples'=>[]],['outcome_state'=>'verification_pending'],['active_same_rule_count'=>1],
    ['resolved_at'=>$at(0)],['resolved_at'=>$at(901)],['alert_status'=>'open'],['breach_level'=>'warning']] as $short)
    expect_state($decide($short),'observing','none');
$broken=$samples; $broken[2]['healthy']=0;
expect_state($decide(['samples'=>$broken]),'observing','none');
$gap=$samples; $gap[2]['observed_at']=$at(3060);
expect_state($decide(['samples'=>$gap]),'observing','none');
$edge=[];
foreach ([18000,18900,19800,20700,21600,22500] as $t) $edge[]=['observed_at'=>$at($t),'healthy'=>1];
$atEdge=['samples'=>$edge,'last_eval_at'=>$at(22500),'resolved_at'=>$at(18000)];
expect_state($decide($atEdge,22500),'verified','sustained_monitoring');
expect_state($decide(['resolved_at'=>$at(18900)]+$atEdge,22500),'observing','none');
$late=['samples'=>[['observed_at'=>$at(4510),'healthy'=>0]],'last_eval_at'=>$at(4510),'breach_level'=>'warning'];
expect_state($decide($late,4510,$verified),'recurrence','symptom_returned');
$waitingEvidence=['delivered_at'=>$at(-30),'samples'=>[]]+$e;
$observing=['state'=>'observing']+$r;
if (!baseline_repair_waiting_evidence($observing,$waitingEvidence,$finish+26399)
    || baseline_repair_waiting_evidence($observing,$waitingEvidence,$finish+26400)
    || westy_baseline_recovery($observing,$waitingEvidence,$finish+26400)['state']!=='failed') {
    throw new RuntimeException('The last waiting second is 26399 and the recovery deadline is 26400.');
}
// Even a full healthy series cannot promote a still-observing attempt on the expiry tick.
$throughDeadline=$edge;
foreach ([23400,24300,25200,26100] as $offset) $throughDeadline[]=['observed_at'=>$at($offset),'healthy'=>1];
$ready=['samples'=>$throughDeadline,'last_eval_at'=>$at(26100)]+$atEdge;
expect_state($decide($ready,26399,$observing),'verified','sustained_monitoring');
expect_state($decide($ready,26400,$observing),'failed','recovery_window_incomplete');
expect_state($decide(['samples'=>[]],26399),'observing','none');
expect_state($decide(['samples'=>[]],26400),'failed','recovery_not_verified');
expect_state($decide(['samples'=>[]],26401),'failed','recovery_not_verified');
expect_state($decide(['last_eval_at'=>$at(26399),'samples'=>[['healthy'=>1,'observed_at'=>$at(26399)]]],26401),'failed','recovery_window_incomplete');
echo "Baseline sweep recovery boundaries passed.\n";
