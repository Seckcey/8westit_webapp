<?php
/** No database or mail transport. All times and evidence are fixed. */
declare(strict_types=1);
require __DIR__.'/ai_supervisor_fixture.php';
$config=ai_supervisor_config([]);
$opened='2026-11-16 11:00:00'; $resolved='2026-11-17 11:00:00';
$now=strtotime($resolved.' UTC')+86400;
foreach([-1=>false,0=>true,1=>true] as $seconds=>$expected)
    s5_check(ai_supervisor_due($resolved,24,$now+$seconds)===$expected,'recurrence wait edge '.$seconds);
foreach(['recurrence_hours'=>[24,168,24],'fault_lookback_hours'=>[1,168,24],'spike_agents'=>[2,50,3],'digest_hour_utc'=>[0,23,15]]
    as $key=>[$min,$max,$default]){
    foreach([$min,$max] as $bound)s5_check(ai_supervisor_config([$key=>$bound])[$key]===$bound,$key.' accepts '.$bound);
    foreach([$min-1,$max+1,(string)$min,1.5,null,true] as $bad)
        s5_check(ai_supervisor_config([$key=>$bad])[$key]===$default,$key.' invalid value uses default');
}
foreach(['auto'=>'auto_notify','auto_notify'=>'propose','propose'=>null,'off'=>null] as $from=>$to)
    s5_check(client_autonomy_lower_step($from)===$to,'one strictly lower step from '.$from);
foreach(['restart'=>'own_reboot','patch_install'=>'own_patch','patch_rollback'=>'own_patch','winget_install'=>'own_job',
    'rustdesk_update'=>'own_job','bitdefender_install'=>'own_job','linux_operation'=>'own_job','macos_operation'=>'own_job',
    'lan_deploy'=>'own_job',...array_fill_keys(array_keys(mp_isolation_actions()),'own_job'),'powershell'=>null,'cmd'=>null,
    'patch_scan'=>null,'winget_scan'=>null,'lan_scan'=>null,'message'=>null,'wol_send'=>null,'rustdesk_refresh'=>null] as $type=>$reason)
    s5_check(ai_supervisor_job_reason(['job_type'=>$type])===$reason,'job type '.$type);
foreach(['powershell','cmd'] as $type)foreach(['script_run_id','repair_job','automation_job'] as $field)
    s5_check(ai_supervisor_job_reason(['job_type'=>$type,$field=>1])==='own_job',$type.' linked by '.$field);
foreach(['linux_operation','macos_operation'] as $type)
    s5_check(ai_supervisor_job_reason(['job_type'=>$type,'operation'=>'reboot'])==='own_reboot',$type.' reboot');

$alert=['id'=>7,'agent_id'=>1,'client_id'=>2,'site_id'=>3,'group_id'=>4,'rule_key'=>'cpu','metric_key'=>'sample','instance'=>'a',
    'status'=>'resolved','opened_at'=>$opened,'resolved_at'=>$resolved];
foreach(['global'=>true,'device:1'=>true,'device:2'=>false,'client:2'=>true,'client:5'=>false,'site:3'=>true,'site:4'=>false,
    'group:4'=>true,'group:3'=>false,'group:bad'=>true,'unrecognized'=>true] as $scope=>$applies)
    s5_check(ai_supervisor_rule_applies(['detail'=>'policy#1 '.$scope,'scope_exists'=>1],$alert)===$applies,'rule scope '.$scope);
s5_check(ai_supervisor_rule_applies(['detail'=>'policy#1 group:3','scope_exists'=>0],$alert),'missing target counts');
$case='22222222-2222-4222-8222-000000000001';
$proof=['id'=>5,'seq'=>1,'occurred_at'=>$resolved,'actor_key'=>'system:milepost','kind'=>'verify','summary'=>'Monitoring confirmed recovery.',
    'cause_code'=>'unknown','evidence_sha256'=>str_repeat('a',64),'customer_visible'=>1,'step_key'=>'event:synthetic'];
$proof['entry_sha256']=westy_case_log_hash(westy_case_log_genesis($case),$proof);
$w=['id'=>$case,'log_sealed_seq'=>1,'log_sha256'=>$proof['entry_sha256']];
$related=array_replace($alert,['id'=>8,'opened_at'=>ai_supervisor_at($now)]);
$job=['id'=>9,'job_type'=>'restart','created_at'=>$opened];
$update=['id'=>10,'source'=>'audit','action'=>'agent_update','created_at'=>$opened];
$action=['id'=>11,'phase'=>'delivered','action_class'=>'C1','created_at'=>$opened];
$rule=['id'=>12,'action'=>'alert_rule_save','detail'=>'policy#5 global','created_at'=>$opened];
$spike=[];
foreach([2,3,4] as $agent)$spike[]=array_replace($alert,['id'=>$agent+20,'agent_id'=>$agent]);
$sources=['alert'=>$alert,'recurrence'=>[$related],'jobs'=>[$job],'agent_update'=>[$update],'ai_action'=>[$action],
    'rule_change'=>[$rule],'tenant_spike'=>$spike];
$decide=static fn(array $input,array $entries,array $workflow)=>ai_supervisor_decide($workflow,$entries,$config,
    static fn(string $kind)=>$input[$kind]??[]);
$tail=array_replace($proof,['seq'=>2,'kind'=>'note','step_key'=>'seal:1:1']);
$tail['entry_sha256']=westy_case_log_hash($proof['entry_sha256'],$tail);
foreach(['hash'=>[array_replace($proof,['summary'=>'Changed'])],'unsealed tail'=>[$proof,$tail],
    'empty'=>[],'corrupt without proof'=>[array_replace($proof,['evidence_sha256'=>null])]] as $kind=>$entries){
    s5_check($decide($sources,$entries,$w)['reason_code']==='log_mismatch','integrity check precedes proof lookup: '.$kind);
}
foreach(['outcome only'=>['step_key'=>'outcome:4'],'event without evidence'=>['evidence_sha256'=>null],
    'checkpoint only'=>['kind'=>'note','step_key'=>'seal:1:0']] as $kind=>$changes){
    $row=array_replace($proof,$changes);
    $row['entry_sha256']=westy_case_log_hash(westy_case_log_genesis($case),$row);
    $decision=$decide([],[$row],array_replace($w,['log_sha256'=>$row['entry_sha256']]));
    s5_check($decision['verdict']===null && $decision['reason_code']==='no_ai_resolution','valid seal without AI proof: '.$kind);
}
foreach(['recurrence'=>['void','recurrence'],'jobs'=>['fault_zero','own_reboot'],'agent_update'=>['fault_zero','agent_update'],
    'ai_action'=>['fault_zero','ai_action'],'rule_change'=>['fault_zero','rule_change'],'tenant_spike'=>['fault_zero','tenant_spike']]
    as $kind=>[$verdict,$reason]){
    $r=$decide($sources,[$proof],$w);
    s5_check($r['verdict']===$verdict && $r['reason_code']===$reason,'precedence: '.$reason);
    $sources[$kind]=[];
}
s5_check($decide($sources,[$proof],$w)['reason_code']==='checks_passed','all checks pass');
$sources['alert']['status']='open';$sources['jobs']=[$job];
s5_check($decide($sources,[$proof],$w)['reason_code']==='alert_open','open alert precedes fault');
foreach([0=>false,1=>true,86399=>true,86400=>true,86401=>false] as $delta=>$match){
    $other=array_replace($related,['opened_at'=>ai_supervisor_at($now-86400+$delta)]);
    s5_check((ai_supervisor_recurrence($alert,[$other],24)!==null)===$match,'recurrence boundary '.$delta);
}
foreach(['id'=>7,'agent_id'=>77,'rule_key'=>'other','metric_key'=>'other','instance'=>'other'] as $key=>$value)
    s5_check(ai_supervisor_recurrence($alert,[array_replace($related,[$key=>$value])],24)===null,'recurrence requires exact '.$key);
$start=ai_supervisor_at(strtotime($opened.' UTC')-86400);
foreach(['created_at','picked_at','finished_at'] as $col)foreach([-86401=>false,-86400=>true,-1=>true,0=>true,1=>false] as $delta=>$match){
    $row=['job_type'=>'restart','id'=>1,$col=>ai_supervisor_at(strtotime($opened.' UTC')+$delta)];
    s5_check((ai_supervisor_job_fault([$row],$start,$opened)!==null)===$match,$col.' window '.$delta);
}
s5_check(ai_supervisor_spike([$spike[0],$spike[0],$spike[1],$alert],$alert,$start,$resolved,3)===null,'spike counts distinct other agents');
s5_check(ai_supervisor_spike($spike,$alert,$start,$resolved,3)!==null,'spike at threshold');
foreach(['agent_update','agent_update_automatic','update_agent_version','other'] as $name)
    s5_check((ai_supervisor_record_fault('agent_update',[array_replace($update,['action'=>$name])],$alert,$start,$opened)!==null)===($name!=='other'),'update audit '.$name);
s5_check(ai_supervisor_record_fault('ai_action',[array_replace($action,['phase'=>'reserved']),array_replace($action,['action_class'=>'C0'])],
    $alert,$start,$opened)===null,'read-only and undelivered actions excluded');
foreach([14=>false,15=>true,23=>true] as $hour=>$due)
    s5_check(ai_supervisor_digest_due(15,null,strtotime("2026-11-17 $hour:00 UTC"))===$due,'daily send hour '.$hour);
$empty=['cases'=>[],'verdicts'=>[],'waiting'=>[],'holds'=>[],'changes'=>[],'roles'=>[],
    'cleared'=>0,'not_applicable'=>0,'spend'=>['day_cost'=>0,'today_cost'=>0,'month_cost'=>0],'delivered'=>0];
$text=ai_supervisor_digest_text($empty,false,24,$now);
s5_check(str_contains($text,"Clients paused now: 0\n")&&str_contains($text,"Alert intake: running\n"),'digest reports clear intake and zero current pauses');
s5_check(str_starts_with($text,'Cases opened: 0') && str_contains($text,'Supervisor: off') && str_contains($text,'Cleared for billing: 0')
    && str_contains($text,'Cases without AI resolution proof: 0') && substr_count($text,'not configured')===7
    && str_contains($text,'Runbook Reviewer — not configured'),'empty digest counts, roles and disabled state');
$busy=$empty;$busy['cleared']=7;$busy['spend']=['day_cost'=>14999,'today_cost'=>4999,'month_cost'=>4105000];
$busy['not_applicable']=3;$busy['roles']=['supervisor'=>'active'];$busy['verdicts']=[['verdict'=>'fault_zero','reason_code'=>'own_patch','total'=>6]];
for($i=1;$i<=21;$i++)$busy['holds'][]=['case_id'=>'case-'.$i,'ticket_id'=>$i,'reason_code'=>'log_mismatch','state'=>'held','total'=>21];
$busy['changes'][]=['kind'=>'demote','client_id'=>1,'name'=>'Synthetic client','action_class'=>'C1',
    'detail'=>json_encode(['from'=>'auto','to'=>'auto_notify']),'total'=>1];
$busy['intake']=['reason'=>'device_busy','session_id'=>94,'job_id'=>30964,'kind'=>'stuck','since'=>$opened,'alarm'=>true];
for($i=1;$i<=22;$i++)$busy['paused'][]=['name'=>'Paused client '.$i,'since'=>$opened,'by'=>$i===22?'Example Admin':'the AI Supervisor'];
$text=ai_supervisor_digest_text($busy,true,24,$now);
s5_check(str_contains($text,"Clients paused now: 22\n")&&str_contains($text,"\nPaused clients\n")
    &&str_contains($text,'Paused client 22 (paused by Example Admin on '.$opened.' UTC)')
    &&str_contains($text,'Alert intake: blocked since '.$opened.' UTC')&&str_contains($text,'no confirmed result')
    &&!str_contains($text,'device_busy'),'all current pauses and the plain-language intake reason reach the digest');
s5_check(str_contains($text,'Held: 21') && substr_count($text,'log_mismatch')===20 && !str_contains($text,'case-21')
    && str_contains($text,'Cleared for billing: 7') && str_contains($text,'6 Zero charge') && str_contains($text,'own_patch')
    && str_contains($text,'Cases without AI resolution proof: 3')
    && str_contains($text,'Synthetic client (C1)') && str_contains($text,'Supervisor — active'),'busy digest totals, capped examples, reasons and changes');
s5_check(str_contains($text,'$0.01 in 24 hours, $0.00 today UTC, $4.11 this UTC month.'),'all three spend totals round to cents');
echo $s5Checks." Supervisor pure checks passed.\n";
