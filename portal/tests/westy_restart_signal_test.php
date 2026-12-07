<?php
declare(strict_types=1);
if (($argv[1]??null)==='--parse-checks') {
    require __DIR__.'/westy_restart_signal_fixture_test.php';
    return;
}
require_once __DIR__.'/../lib/westy_case_verdict.php';
require_once __DIR__.'/../lib/script_catalog_pins.php';
require_once __DIR__.'/../lib/westy_workflow_policy.php';
function signal_expect(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); }
$rule='script_signal';
$key='diag_restart_signal_state';
$entry=array_column(mp_builtin_script_catalog(),null,'key')[$key];
signal_expect(westy_case_verdict_checks('restart_signal')===[$rule=>['check'=>$key,'kind'=>'restart_signal']],
    'only the script signal route uses this read-only check');
signal_expect($entry['risk_level']==='low' && !isset($entry['self_heal']) && westy_repair_recipe($rule)===null
    && MP_SCRIPT_CATALOG_PINS[$key]===hash('sha256',$entry['body']),'pinned read-only check');
$base=['workstation'=>true,'cbs_pending'=>false,'wu_pending'=>false,'file_renames'=>false,'rename_pending'=>false,'uptime_days'=>10];
$context=['restart_alert_open'=>false,'restart_check_fresh'=>false];
$parse=static fn(array $v):array=>westy_case_check_parse('restart_signal','script_signal','MP-CHECK-V1 '.json_encode($v));
$baseJson=json_encode($base,JSON_THROW_ON_ERROR);
$baseLine='MP-CHECK-V1 '.$baseJson;
$captured=['state'=>'captured','values'=>$base,'json'=>$baseJson,'sha256'=>hash('sha256',$baseJson)];
$missing=['state'=>'missing','values'=>null,'json'=>null,'sha256'=>null];
$invalid=['state'=>'invalid','values'=>null,'json'=>null,'sha256'=>null];
foreach ([$baseLine,"\xEF\xBB\xBF".$baseLine,"\xEF\xBB\xBF".$baseLine."\r\n"] as $wire) {
    signal_expect(westy_case_check_parse('restart_signal',$rule,$wire)===$captured,'0 or 1 leading BOM accepted');
}
foreach (["\xEF\xBB\xBF\xEF\xBB\xBF".$baseLine,"\n\xEF\xBB\xBF".$baseLine,"\r\n\xEF\xBB\xBF".$baseLine,
    "\xEF\xBB\xBF\n\xEF\xBB\xBF".$baseLine,"first\n\xEF\xBB\xBF".$baseLine] as $wire) {
    $bad=westy_case_check_parse('restart_signal',$rule,$wire);
    signal_expect($bad===$missing && westy_case_verdict($rule,$bad,$context)===['verdict'=>'person','reason'=>'unreadable'],
        'second or non-first-line BOM rejected');
}
signal_expect(westy_case_check_parse('restart_signal',$rule,'MP-CHECK-V1 '."\xEF\xBB\xBF".$baseJson)===$invalid,
    'BOM after marker is invalid');
foreach ([
    [[],[],'seen_no_action','not_pending_now'],
    [['workstation'=>false],[],'person','not_workstation'],
    [['file_renames'=>true],[],'person','other_restart_reason'],
    [['rename_pending'=>true],[],'person','other_restart_reason'],
    [['cbs_pending'=>true],['restart_alert_open'=>true],'seen_no_action','deferred'],
    [['wu_pending'=>true,'file_renames'=>true],['restart_check_fresh'=>true],'seen_no_action','watched'],
    [['wu_pending'=>true],[],'person','restart_check_missing'],
] as [$over,$ctx,$verdict,$reason]) {
    signal_expect(westy_case_verdict($rule,$parse(array_replace($base,$over)),array_replace($context,$ctx))===compact('verdict','reason'),$reason);
    signal_expect(westy_case_verdict_sentence($reason,'restart_signal')!=='','fixed sentence');
    if ($verdict==='person') signal_expect(westy_workflow_escalation_valid('escalation:'.$reason),'registered handoff for '.$reason);
}
signal_expect(westy_case_verdict($rule,[],[])===['verdict'=>'person','reason'=>'unreadable'],'missing typed evidence');
foreach (['unreadable','seen_repeated'] as $reason) {
    signal_expect(westy_workflow_escalation_valid('escalation:'.$reason),'registered handoff for '.$reason);
}
signal_expect(westy_case_verdict_sentence('watched','restart_signal')===
    'A restart is pending. The restart-overdue check reported on this computer in the last three hours and has not raised its alert. No action was taken.',
    'the close states the observed check and its result');
for ($mask=0;$mask<32;++$mask) {
    $v=$base;
    foreach (array_slice(array_keys($v),0,5) as $i=>$field) $v[$field]=(bool)($mask & (1<<$i));
    foreach ([true,false] as $open) foreach ([true,false] as $fresh)
        signal_expect(westy_case_verdict($rule,$parse($v),['restart_alert_open'=>$open,'restart_check_fresh'=>$fresh])['verdict']!=='repair','no restart verdict');
}
require __DIR__.'/westy_restart_signal_catalog_fixture.php';
echo "Restart signal verdicts passed.\n";
