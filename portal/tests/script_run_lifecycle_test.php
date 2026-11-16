<?php
/** No config, database or network: receipt identity, evidence and epoch contracts. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../lib/script_run_lifecycle.php';
$checks = 0;
function srl_check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($label);
    $checks++;
}
srl_check(!defined('APP_ROOT'), 'including lifecycle opens no bootstrap or connection');
foreach (['admin' => true, 'tech' => false, 'viewer' => false] as $role => $allowed) {
    srl_check(script_run_can_execute(['id'=>7,'tenant_id'=>1,'role'=>$role,'is_active'=>1], 1) === $allowed, 'admin-only before PR T');
}
foreach ([['id'=>7,'tenant_id'=>2,'role'=>'admin','is_active'=>1], ['id'=>7,'tenant_id'=>1,'role'=>'admin','is_active'=>0], []] as $user) {
    srl_check(!script_run_can_execute($user, 1), 'current active same-tenant operator required');
}
$output = "synthetic\0output\n";
srl_check(script_run_result_digest('done', null, $output) !== script_run_result_digest('done', 0, $output), 'NULL exit is not zero');
srl_check(script_run_result_digest('done', 1, $output) !== script_run_result_digest('error', 1, $output), 'status participates in receipt digest');
$long = str_repeat('x', 1_000_010);
$truncated = script_run_result_output($long);
srl_check($truncated === str_repeat('x', 1_000_000) . "\n...[truncated]", 'bounded canonical output');
srl_check(script_run_result_output($truncated) === $truncated, 'truncation is idempotent across API and service');
srl_check(script_run_result_digest('done', 0, $long) === script_run_result_digest('done', 0, $truncated), 'same persisted output deduplicates');

$run = ['id'=>1,'tenant_id'=>1,'creator_snapshot_json'=>'{"id":7}', 'script_language'=>'powershell',
    'script_sha256'=>hash('sha256','Write-Output fixture'),'review_epoch'=>2];
$target = ['run_id'=>1,'tenant_id'=>1,'agent_id'=>11,'job_id'=>31,'state'=>'sent',
    'sent_at'=>'2026-11-15 12:00:00','slot_expires_at'=>'2026-11-15 12:06:00'];
$job = ['id'=>31,'agent_id'=>11,'script_run_id'=>1,'created_by'=>7,'picked_at'=>$target['sent_at'],
    'job_type'=>'powershell','payload'=>'Write-Output fixture','delivered_via'=>'poll'];
$repair = ['tenant_id'=>1,'agent_id'=>11,'job_id'=>31,'owner_kind'=>'operator','subject_id'=>7,
    'session_id'=>null,'approval_fingerprint'=>null,'script_sha256'=>$run['script_sha256'],
    'delivered_at'=>$target['sent_at'],'refused_at'=>null];
srl_check(script_run_delivery_matches($run,$target,$job,$repair), 'exact committed polling delivery');
srl_check(!script_run_delivery_matches($run,array_replace($target,['slot_expires_at'=>null]),$job,$repair), 'missing sent-slot evidence refuses');
srl_check(!script_run_delivery_matches($run,array_replace($target,['slot_expires_at'=>'2026-11-15 12:15:00']),$job,$repair), 'sent slot is exactly six minutes');
foreach ([['run_id',2],['tenant_id',2],['agent_id',12],['job_id',32],['sent_at',null]] as [$key,$value]) {
    srl_check(!script_run_delivery_matches($run,array_replace($target,[$key=>$value]),$job,$repair), 'target identity cannot be substituted: '.$key);
}
foreach ([['script_run_id',2],['agent_id',12],['picked_at','2026-11-15 12:00:01'],['delivered_via','realtime'],['job_type','cmd'],['payload','different'],['created_by',8]] as [$key,$value]) {
    srl_check(!script_run_delivery_matches($run,$target,array_replace($job,[$key=>$value]),$repair), 'job binding cannot be substituted: '.$key);
}
foreach ([['tenant_id',2],['agent_id',12],['job_id',32],['subject_id',8],['owner_kind','schedule'],['session_id',4],['approval_fingerprint',str_repeat('a',64)],['delivered_at',null],['refused_at',$target['sent_at']]] as [$key,$value]) {
    srl_check(!script_run_delivery_matches($run,$target,$job,array_replace($repair,[$key=>$value])), 'delivery receipt cannot be substituted: '.$key);
}
srl_check(script_run_delivery_matches($run,$target,array_replace($job,['created_by'=>null]),$repair), 'creator deletion retains frozen provenance');
srl_check(!script_run_delivery_matches($run,$target,null,$repair) && !script_run_delivery_matches($run,$target,$job,null), 'missing delivery evidence refuses');

$rows = [];
foreach ([['succeeded',1,true],['failed',1,true],['unknown',1,false],['failed',2,true],['unknown',2,false],
    ['unknown',2,true],['sent',2,false],['pending',2,false],['skipped',2,false],['not_started',2,false],['unavailable',2,false]] as [$state,$epoch,$received]) {
    $rows[] = ['state'=>$state,'review_epoch'=>$epoch,'sent_at'=>in_array($state,['pending','skipped','not_started'],true)?null:'2026-11-15 12:00:00',
        'result_received_at'=>$received?'2026-11-15 12:01:00':null];
}
$outcomes = script_run_outcomes($run,$rows);
srl_check($outcomes['epoch'] === ['succeeded'=>0,'failed'=>1,'unknown'=>3,'received'=>2], 'old acknowledged outcomes stay outside epoch; unavailable delivery is unknown');
srl_check($outcomes['totals']['unknown'] === 4 && $outcomes['totals']['received'] === 4, 'unknown and received are separate counts');
srl_check(script_run_should_pause(0,1,3,10), 'third unknown pauses independently of floor ten');
$rows[4]['state'] = 'succeeded'; $rows[4]['result_received_at'] = '2026-11-15 12:10:00';
$outcomes = script_run_outcomes($run,$rows);
srl_check($outcomes['epoch'] === ['succeeded'=>1,'failed'=>1,'unknown'=>2,'received'=>3], 'late success replaces category, never adds a target');
srl_check(!script_run_should_pause(1,1,2,5), 'success does not advance failures-plus-unknown floor');

final class SrlNestedPDO extends PDO
{
    public function __construct() {}
    public function inTransaction(): bool { return true; }
}
try {
    script_run_transaction(new SrlNestedPDO(), 1, static fn() => throw new RuntimeException('callback must not execute'));
    throw new RuntimeException('nested transaction accepted');
} catch (LogicException $e) {
    srl_check($e->getMessage() === 'Script-run settlement requires a fresh transaction', 'job-first/agent-first nesting refused before I/O');
}
echo "script-run lifecycle pure tests: $checks passed\n";
