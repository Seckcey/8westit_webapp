<?php
/** Real stage route before body parsing or database I/O, plus the direct-MSI report grammar. */
declare(strict_types=1);
require_once __DIR__.'/../lib/installer_funnel.php';

function stage_check(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); }
$secret = str_repeat('stage-fixture.', 4);
$uid = '00112233-4455-4677-8899-aabbccddeeff';
$token = mp_et_make($secret, 1);
$forged = substr($token, 0, -1).(str_ends_with($token, '0') ? '1' : '0');
// Row 12. Execute the real endpoint with an auth stub. A resolver or db() call is observable.
$root = sys_get_temp_dir().'/mp-s5-stage-'.bin2hex(random_bytes(8));
mkdir($root.'/lib', 0700, true);
mkdir($root.'/public', 0700);
try {
    foreach (['installer_delivery','installer_funnel'] as $lib) copy(__DIR__.'/../lib/'.$lib.'.php', $root.'/lib/'.$lib.'.php');
    copy(__DIR__.'/../public/installer_stage.php', $root.'/public/installer_stage.php');
    file_put_contents($root.'/lib/auth.php', <<<'PHP'
<?php
function enforce_https(): void {}
function cfg($name, $default = null) { return str_repeat('stage-fixture.', 4); }
function json_out($body, $status) { echo json_encode([$status, $body]); exit; }
function tenant_resolve_by(...$args) { echo 'unexpected lookup'; exit(1); }
function db() { echo 'unexpected database work'; exit(1); }
PHP);
    $script = '$_SERVER["REQUEST_METHOD"]="POST"; $_SERVER["HTTP_AUTHORIZATION"]='.var_export('Milepost-Enroll-Token '.$forged, true)
        .'; require '.var_export($root.'/public/installer_stage.php', true).';';
    $process = proc_open([PHP_BINARY,'-r',$script], [1=>['pipe','w'],2=>['pipe','w']], $pipes);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    stage_check(proc_close($process) === 0 && $err === '' && $out === '[401,{"ok":false}]', 'row 12 bad MAC returns 401 without any query');
} finally {
    foreach (glob($root.'/lib/*.php') as $file) unlink($file);
    unlink($root.'/public/installer_stage.php'); rmdir($root.'/public'); rmdir($root.'/lib'); rmdir($root);
}

$body = ['v'=>1, 'stage'=>'module_fetch', 'status'=>'pending', 'exit_code'=>0, 'detail'=>'blocked', 'agent_uid'=>$uid];
$parse = static fn(array $b) => mp_if_parse_stage(json_encode($b), 'agent');
$fields = $parse($body);
stage_check($fields['src'] === 'agent' && $fields['agent_uid'] === $uid, 'server-selected agent source');
foreach (['agent_start'=>'completed','enroll_exchange'=>'failed','rustdesk_install'=>'pending','module_fetch'=>'completed','complete'=>'completed'] as $stage=>$status) {
    $sample = array_replace($body, ['stage'=>$stage,'status'=>$status]); unset($sample['detail']);
    stage_check($parse($sample) !== null, 'agent stage '.$stage);
}
foreach ([['src'=>'agent'],['agent_uid'=>str_repeat('f', 37)],['agent_uid'=>[]],['detail'=>'private text'],['stage'=>'protected_cache'],
    ['detail'=>'vendor_validation'],['status'=>'restart_required']] as $change)
    stage_check($parse(array_replace($body, $change)) === null, 'closed agent stage fields');
stage_check(mp_if_parse_stage(json_encode($body)) === null, 'ticket never accepts an agent body');
$ticketBody = $body; unset($ticketBody['agent_uid'], $ticketBody['detail']);
stage_check(mp_if_parse_stage(json_encode($ticketBody)) === null, 'ticket never accepts an agent-only stage');
$attempt = ['kid'=>1, 'dl'=>mp_et_attempt($secret, 1, $uid), 'src'=>'agent'];
$row = static fn(string $action, array $fields) => ['action'=>$action, 'created_at'=>'2026-01-01 12:00:00',
    'detail'=>mp_if_detail($action, $attempt, 'Example', $fields)];
$pending = $row('installer_stage', $fields);
stage_check(!str_contains($pending['detail'], $uid) && !str_contains($pending['detail'], $token), 'only opaque identifiers enter the row');
$exchange = $row('installer_enrollment_check', ['phase'=>'exchange','result'=>'refused']);
$report = mp_if_summarize([$pending,$exchange], [], false);
stage_check($report['started'] === 1 && $report['downloads'] === 0 && $report['attempts'][0]['stage'] === 'module_fetch'
    && str_contains(mp_if_where($report['attempts'][0]), MP_IF_AGENT_DETAILS['blocked']), 'furthest agent stage and reason survive a delayed exchange row');
$report = mp_if_summarize([$exchange], [], true);
stage_check($report['attempts'][0]['result'] === 'Failed' && $report['attempts'][0]['detail'] === 'refused', 'exchange-only refusal appears in failed attempts');
$failedExchange = $row('installer_stage', $parse(array_replace($body, ['stage'=>'enroll_exchange','status'=>'failed','detail'=>'refused','http_status'=>403])));
$serverOk = $row('installer_enrollment_check', ['phase'=>'exchange','result'=>'ok']);
$report = mp_if_summarize([$failedExchange,$serverOk], [], false);
stage_check($report['attempts'][0]['stage'] === 'enroll_exchange' && $report['attempts'][0]['result'] === 'Stopped'
    && $report['attempts'][0]['detail'] === '-' && $report['attempts'][0]['http'] === 0
    && mp_if_summarize([$failedExchange,$serverOk], [], true)['attempts'] === [],
    'later server acceptance supersedes an earlier failed agent exchange when the completion report was lost');
$complete = $body; unset($complete['detail']); $complete = array_replace($complete,['stage'=>'complete','status'=>'completed']);
$report = mp_if_summarize([$row('installer_stage', $parse($complete)), $pending], [], false);
stage_check($report['finished'] === 1 && $report['attempts'][0]['result'] === 'Installed', 'late stages cannot undo completion');
$download = ['action'=>'agent_download_immutable', 'created_at'=>'2026-01-01 11:00:00',
    'detail'=>mp_if_detail('agent_download_immutable', [], 'Example', ['variant'=>'core'])];
$report = mp_if_summarize([$download,$pending,$download], [], false);
stage_check($report['days']['2026-01-01']['downloads'] === 2 && $report['downloads'] === 2 && count($report['attempts']) === 1
    && $report['attempts'][0]['download'] === null, 'unjoined MSI downloads count without inventing computer attempts');
foreach ([200=>'ok',201=>'ok',400=>'refused',403=>'refused',410=>'refused',429=>'throttled',500=>'unavailable',503=>'unavailable'] as $status=>$result)
    stage_check(mp_if_exchange_result($status) === $result, 'HTTP classification '.$status);
echo "PASS S5 agent stage and report\n";
