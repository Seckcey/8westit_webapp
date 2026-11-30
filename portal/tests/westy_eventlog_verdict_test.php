<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/westy_case_verdict.php';
require_once __DIR__.'/../lib/westy_workflow_policy.php';
require_once __DIR__.'/../lib/script_catalog_pins.php';
require_once __DIR__.'/../lib/westy_autonomy.php';

function event_expect(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$rule='eventlog_error_count:System';
$kind='eventlog_services';
$key='diag_eventlog_system_services';
$entry=array_column(mp_builtin_script_catalog(),null,'key')[$key];
event_expect($entry['category']==='diagnostics' && $entry['risk_level']==='low' && !isset($entry['self_heal'])
    && hash_equals(MP_SCRIPT_CATALOG_PINS[$key],hash('sha256',$entry['body'])), 'read-only pinned check');
event_expect((westy_case_verdict_checks()[$rule]??null)===['check'=>$key,'kind'=>$kind]
    && westy_case_verdict_checks($kind)===[$rule=>['check'=>$key,'kind'=>$kind]]
    && array_keys(westy_case_verdict_checks('update_service'))===['svc_running:wuauserv','svc_running:BITS']
    && !isset(westy_case_verdict_checks()['eventlog_error_count:Application'])
    && westy_repair_recipe($rule)===null, 'one exact check and no event-log recipe');
$v=['log'=>'System','window_minutes'=>60,'errors'=>1,'listed'=>1,'workstation'=>true];
foreach (['Spooler','Audiosrv','WSearch'] as $name) {
    event_expect(westy_repair_recipe('svc_running:'.$name)['catalog_key']==='fix_restart_'.strtolower($name),'listed service has its exact reviewed recipe');
    $v[$name.'_events']=(int)($name==='Spooler');
    $v[$name.'_status']='Running';
    $v[$name.'_start_type']='Automatic';
}
$line=static fn(array $values):string=>'MP-CHECK-V1 '.json_encode($values,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
$parse=static fn(array $values):array=>westy_case_check_parse($kind,$rule,$line($values));
$context=['opened_at'=>'2026-11-30 10:00:00','job_finished_at'=>'2026-11-30 10:50:00','open_rules'=>[]];
if (($argv[1]??null)==='--parse-checks') {
    event_expect($argc===4,'expected a Windows fixture file and its SHA-256');
    $payload=file_get_contents($argv[2]);
    event_expect($payload!==false && hash_equals($argv[3],hash('sha256',$payload)),'Windows fixture bytes changed in transit');
    $lines=explode("\n",$payload);
    $reasons=['unlisted','recovered','unlisted','unlisted','unlisted','recovered',
        'unreadable','unreadable','unreadable','unreadable','not_workstation'];
    event_expect(array_pop($lines)==='' && count($lines)===count($reasons),'expected exactly eleven LF-terminated Windows results');
    foreach ($reasons as $i=>$reason) {
        $bytes=$lines[$i];
        $parsed=westy_case_check_parse($kind,$rule,$bytes);
        if ($reason==='unreadable') {
            event_expect($parsed['state']==='missing' && $bytes==='The System event log or service state could not be checked.',
                'failed Windows read has only its fixed sentence');
        } else {
            event_expect($parsed['state']==='captured' && 'MP-CHECK-V1 '.$parsed['json']===$bytes,'Windows output round trip '.($i+1));
        }
        event_expect(westy_case_verdict($rule,$parsed,$context)['reason']===$reason,'verdict for Windows output '.($i+1));
    }
    echo "All 11 Windows check outputs passed the server parser and verdict.\n";
    return;
}
$test=static function(array $values,array $changes,string $verdict,string $reason)use($parse,$v,$context,$rule):void {
    $parsed=$parse(array_replace($v,$values));
    event_expect($parsed['state']==='captured','valid closed line');
    event_expect(westy_case_verdict($rule,$parsed,array_replace($context,$changes))===compact('verdict','reason'),$reason);
};
$test([],[],'seen_no_action','recovered');
$test([],['job_finished_at'=>$context['opened_at']],'seen_no_action','recovered');
foreach (['2026-11-30 10:50:01','2026-11-30 09:59:59',null] as $at) $test([],['job_finished_at'=>$at],'continue','stale');
$test(['workstation'=>false],[],'continue','not_workstation');
$test(['errors'=>0,'listed'=>0,'Spooler_events'=>0],[],'continue','unlisted');
$test(['errors'=>2],[],'continue','unlisted');
$test(['Audiosrv_events'=>1],[],'continue','unlisted');
$test(['Spooler_status'=>'Stopped'],[],'person','service_down');
$open=['open_rules'=>['svc_running:Spooler']];
$test(['Spooler_status'=>'Stopped'],$open,'seen_no_action','deferred');
$test([],$open,'seen_no_action','deferred');
$test([],['open_rules'=>['svc_running:WSearch']],'seen_no_action','recovered');
$two=['errors'=>2,'listed'=>2,'Audiosrv_events'=>1,'Audiosrv_status'=>'Paused'];
$test($two,$open,'person','service_down');
$test($two,['open_rules'=>['svc_running:Audiosrv']],'seen_no_action','deferred');
$test(['errors'=>500,'listed'=>500,'Spooler_events'=>500],[],'seen_no_action','recovered');
foreach ([['log'=>'Application'],['window_minutes'=>59],['errors'=>501],['listed'=>-1],['Spooler_events'=>1.0],
    ['errors'=>'1'],['workstation'=>1],['WSearch_status'=>'Other'],['Audiosrv_start_type'=>'Other'],['private'=>'text']] as $bad) {
    $parsed=$parse(array_replace($v,$bad));
    event_expect($parsed['state']==='invalid' && westy_case_verdict($rule,$parsed,$context)===['verdict'=>'continue','reason'=>'unreadable'],'invalid field');
}
foreach (['', 'MP-CHECK-V1 {}', $line(array_reverse($v,true))] as $bad)
    event_expect(westy_case_verdict($rule,westy_case_check_parse($kind,$rule,$bad),$context)===['verdict'=>'continue','reason'=>'unreadable'],'absent or non-canonical evidence');
event_expect(westy_case_check_parse($kind,'eventlog_error_count:Application',$line($v))['state']==='invalid'
    && westy_case_check_parse('update_service',$rule,$line($v))['state']==='invalid','line cannot cross rule or kind');
foreach (['Automatic','Manual','Disabled','Missing'] as $start) foreach (['Running','Stopped','StartPending','Missing'] as $state)
    foreach ([true,false] as $ws) foreach ([[],$open] as $ctx)
        event_expect(westy_case_verdict($rule,$parse(array_replace($v,['Spooler_start_type'=>$start,'Spooler_status'=>$state,'workstation'=>$ws])),
            array_replace($context,$ctx))['verdict']!=='repair','an event-log check cannot select repair');
$digest=MP_SCRIPT_CATALOG_PINS[$key];
$failure='The System event log or service state could not be checked.';
event_expect(westy_case_verdict_sentence('unreadable',$kind)===$failure.' A technician must review this computer.',
    'unreadable event-log handoff tells the technician what to review');
event_expect(westy_update_service_output($digest,$line($v)."\nPrivate path",$failure."\nPrivate event") === $line($v)."\n".$failure
    && westy_update_service_output($digest,'MP-CHECK-V1 {"text":"private"}')==='MP-CHECK-V1 {}'
    && westy_update_service_output($digest,'Private detail')==='', 'only canonical output and fixed sentences survive');
event_expect(westy_autonomy_identity($entry['body'])===['key'=>'check:'.$key,'script'=>$entry['body'],'class'=>'read_only']
    && westy_autonomy_class($entry['body'])==='C0','reviewed C0 check');
foreach (['westy','operator','schedule','automation','rollback'] as $owner)
    event_expect(mp_catalog_update_service_owner_allowed($digest,$owner,12)===($owner==='westy')
        && mp_catalog_update_service_owner_allowed($digest,$owner,null)===($owner==='operator'),'only a human operator or an owned case probe can run the check');
echo "Event-log parsing, verdicts and output boundaries passed.\n";
