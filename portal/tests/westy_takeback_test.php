<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/westy_workflow_policy.php';
require_once __DIR__.'/../lib/westy_workflow_continuation.php';

function tb_check(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
}
function cfg(string $key, mixed $default = null): mixed { return $GLOBALS['tb_config'][$key] ?? $default; }

$fixture = json_decode(file_get_contents(__DIR__.'/fixtures/westy_takeback_contract.json'), true, 32, JSON_THROW_ON_ERROR);
['request'=>$request, 'granted'=>$granted, 'refusal'=>$refusal] = $fixture;
$w = ['id'=>$request['workflow_key'], 'tenant_slug'=>'fixture', 'customer_id'=>$request['customer_id'], 'alert_id'=>17];
$made = westy_takeback_request($w, 4, $request['grant_key'], 1);
tb_check(westy_takeback_request_valid($made) && array_replace($made, array_intersect_key($request, array_flip(['event_key','occurred_at']))) === $request, 'exact pinned request');
foreach (array_keys($request) as $field) {
    $bad = $request;
    unset($bad[$field]);
    tb_check(!westy_takeback_request_valid($bad), 'missing '.$field);
}
foreach ([['attempt'=>0], ['attempt'=>3], ['attempt'=>'1'], ['expected_version'=>0], ['extra'=>true], ['grant_key'=>null], ['summary'=>'text'], ['continuation_key'=>$request['grant_key']]] as $change)
    tb_check(!westy_takeback_request_valid(array_replace($request, $change)), 'invalid request '.key($change));
tb_check(westy_takeback_request_valid(array_replace($request, ['attempt'=>2])), 'second attempt');
foreach ([false,true] as $replayed) {
    $reply = array_replace($granted, ['replayed'=>$replayed]);
    tb_check(westy_takeback_reply($request, $reply, 88) === ['result'=>'granted','status'=>$reply], 'exact granted reply and replay');
}
$statusRequest = westy_continuation_request($w);
$status = array_replace($granted, ['action'=>'status','event_key'=>$statusRequest['event_key']]);
tb_check(westy_continuation_status_valid($statusRequest, $status, 88), 'status with system issuer');
$selfClosed=array_replace($status,['state'=>'closed_self_recovered','pending_grant'=>null,'version'=>5,
    'ticket'=>array_replace($status['ticket'],['status'=>'resolved','assignee_id'=>null,'resolved_at'=>'2026-12-06T12:30:00Z'])]);
tb_check(westy_continuation_status_valid($statusRequest,$selfClosed,88),'v2 status observes self-recovered close');
foreach (['assignee','',null,false,'other'] as $issuer) {
    $bad = $status;
    $bad['pending_grant']['issuer'] = $issuer;
    tb_check(!westy_continuation_status_valid($statusRequest, $bad, 88), 'invalid issuer');
}
$bad = $status;
$bad['pending_grant']['extra'] = null;
tb_check(!westy_continuation_status_valid($statusRequest, $bad, 88), 'no sixth grant field');
unset($status['pending_grant']['issuer']);
tb_check(westy_continuation_status_valid($statusRequest, $status, 88), 'original assignee status');
$key = westy_workflow_uuid();
$manual = $status['pending_grant'];
tb_check(westy_continuation_request($w,$manual,$key)['summary'] ===
    'The current assignee requested continuation. The saved prior commands were never dispatched; their history is retained. A fresh session starts only after current authority is rechecked.', 'original assignee summary');
tb_check(westy_continuation_request($w,$manual,$key,true)['summary'] ===
    'The current assignee requested continuation. Previously delivered commands finished or were settled. Their original histories and any unknown results are retained. A fresh session requires current authority.', 'original delivered assignee summary');
$systemSummary=westy_continuation_request($w,$granted['pending_grant'],$key)['summary'];
tb_check(str_contains($systemSummary,'automatically') && !str_contains($systemSummary,'assignee'), 'system grant identifies the automatic take-back');
foreach (['ticket_touched','too_soon','limit_reached','not_needs_human','version_conflict','binding_changed'] as $code) {
    $body = array_replace($refusal, ['error'=>$code]);
    tb_check(westy_takeback_http_refusal(409, $request, $body) === $code && westy_takeback_reply($request, $body, 88) === ['result'=>$code,'status'=>null], $code);
}
foreach ([[409,$refusal+['extra'=>1]], [422,$refusal], [200,$refusal], [409,['ok'=>false,'error'=>'unknown']]] as [$http,$body])
    tb_check(westy_takeback_http_refusal($http, $request, $body) === null, 'unavailable HTTP reply');
tb_check(westy_takeback_http_refusal(409, $statusRequest, $refusal) === null, 'status refusal cannot authorize takeback');
$bad = $granted;
$bad['pending_grant']['grant_key'] = westy_workflow_uuid();
foreach ([$bad, $granted+['extra'=>1], array_replace($granted,['receipt_id'=>$request['event_key']]), ['ok'=>false,'error'=>'handoff_http_422']] as $reply)
    tb_check(westy_takeback_reply($request, $reply, 88) === ['result'=>'unavailable','status'=>null], 'unbound or malformed reply');
tb_check(westy_takeback_enabled(), 'absent switch defaults on');
foreach ([true,false,null,'true',1] as $value) {
    $GLOBALS['tb_config']['westy_queue'] = ['retry'=>['takeback_enabled'=>$value]];
    tb_check(westy_takeback_enabled() === ($value === true), 'literal switch');
}

$now = 1800000000;
$policy = ['takeback_enabled'=>true, 'max_attempts'=>2, 'backoff_minutes'=>[360,1440]];
$empty = ['open'=>null,'granted'=>0,'last_granted_at'=>null,'final'=>null,'last_result'=>null,'last_send_at'=>null,'conflicts'=>0];
$decide = static fn(array $state, ?string $eligible = null, ?int $at = null, array $overrides = []) =>
    westy_takeback_decide(array_replace($empty, $state), $eligible, $at, array_replace($policy, $overrides), $now);
tb_check($decide([], null, null, ['takeback_enabled'=>false]) === ['action'=>'stop','reason'=>'disabled'], 'switch first');
tb_check($decide([], 'waiting', $now+60)['action'] === 'wait' && $decide([], 'client_paused')['action'] === 'stop', 'local eligibility');
tb_check($decide([],null,$now+60)['action']==='wait' && $decide([],null,$now)['action']==='send_new', 'local handoff backoff boundary');
foreach (['ticket_touched','limit_reached','binding_changed'] as $final)
    tb_check($decide(['final'=>$final]) === ['action'=>'stop','reason'=>$final], 'terminal '.$final);
tb_check($decide(['granted'=>2]) === ['action'=>'stop','reason'=>'limit_reached'], 'grant ceiling');
foreach ([1439=>'wait',1440=>'send_new'] as $minutes=>$action)
    tb_check($decide(['granted'=>1,'last_granted_at'=>$now-60*$minutes])['action'] === $action, 'grant backoff '.$minutes);
foreach (['version_conflict','not_needs_human','too_soon'] as $code) {
    foreach ($code === 'too_soon' ? [0,1,2] : [1,2] as $conflicts) {
        $state = ['last_result'=>$code,'conflicts'=>$conflicts];
        foreach ([0=>'wait',59=>'wait',60=>'send_new'] as $minutes=>$action)
            tb_check($decide($state+['last_send_at'=>$now-60*$minutes]) === ['action'=>$action,'reason'=>$code], "$code $conflicts $minutes");
    }
    if ($code === 'too_soon') continue;
    $limit = ['last_result'=>$code,'conflicts'=>3];
    foreach ([$now,$now-2*86400] as $lastSend) {
        foreach ([null,$now+3600] as $retryAt) {
            $state = $limit+['last_send_at'=>$lastSend,'granted'=>1,'last_granted_at'=>$now];
            tb_check($decide($state,null,$retryAt) === ['action'=>'stop','reason'=>'refusal_limit'], 'refusals end retries despite backoff');
        }
    }
    tb_check($decide($limit+['final'=>'ticket_touched']) === ['action'=>'stop','reason'=>'ticket_touched'], 'recorded final takes precedence');
}
foreach ([[359,359,'wait'],[360,360,'resend'],[1439,360,'resend'],[1440,1,'send_new']] as [$age,$since,$action]) {
    $state = ['open'=>['created_at'=>gmdate('Y-m-d\TH:i:s\Z', $now-60*$age)],'last_result'=>'unavailable','last_send_at'=>$now-60*$since];
    tb_check($decide($state)['action'] === $action, 'open record '.$age.'/'.$since);
}
tb_check($decide([])['action'] === 'send_new', 'first attempt');
echo "Take-back contract and decision checks passed\n";
