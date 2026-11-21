<?php
/** Included by the isolated SQLite S11 suite. */
if(PHP_SAPI!=='cli' || !function_exists('s11_check'))exit(2);
$base = strtotime('2026-11-01 09:00:00 UTC');
$at = static fn(int $days): int => $base + $days * 86400;
$stamp = static fn(int $days): string => gmdate('Y-m-d H:i:s', $base + $days * 86400);
$ages = static fn(array $row, int $now): array => array_values(patch_age_metrics($row, $now));
$security=['kb'=>'KB12345','classification'=>'Security Updates','title'=>'October cumulative update'];
$superseding=['kb'=>'KB67890','classification'=>'Security Updates','title'=>'November cumulative update'];
$critical=['kb'=>'','severity'=>'CRITICAL','title'=>'Out-of-band fix'];
$optional=['kb'=>'KB23456','classification'=>'Drivers','severity'=>'Moderate','title'=>'Optional'];

// A row written before the migration: both conditions already held and neither has a clock.
// Whatever the device sends as a stamp is ignored.
$old=['critical_count'=>1,'reboot_pending'=>1,'critical_pending_since'=>null,'reboot_pending_since'=>null];
$first=patch_scan_snapshot(['pending'=>[$security,$optional],'reboot_pending'=>true,
    'critical_pending_since'=>'1990-01-01 00:00:00','reboot_pending_since'=>'1990-01-01 00:00:00'],$old,$at(0));
s11_check($first['critical_count']===1 && $first['pending_count']===2
    && $first['critical_pending_since']===$stamp(0) && $first['reboot_pending_since']===$stamp(0)
    && $ages($first,$at(0))===[0,0] && !str_contains($first['pending_json'],'1990'),'existing conditions start at the first scan; device stamps are ignored');
// Why the clock belongs to the computer: next month Windows offers a different KB.
$second=patch_scan_snapshot(['pending'=>[$superseding],'reboot_pending'=>true],$first,$at(20));
s11_check($second['critical_pending_since']===$stamp(0) && $second['reboot_pending_since']===$stamp(0)
    && $ages($second,$at(30)-1)===[29,29] && $ages($second,$at(30))===[30,30],'a superseding KB keeps the clock; whole days only');
// Only an optional update is left: that clock clears, the restart clock keeps running.
$third=patch_scan_snapshot(['pending'=>[$optional],'reboot_pending'=>true],$second,$at(31));
s11_check($third['critical_count']===0 && $third['critical_pending_since']===null && $third['reboot_pending_since']===$stamp(0)
    && $ages($third,$at(31))===[0,31],'no critical update pending clears that clock only');
// A condition that comes back starts again from zero. A cleared restart clears its clock.
$fourth=patch_scan_snapshot(['pending'=>[$critical,$optional]],$third,$at(40));
s11_check($fourth['critical_pending_since']===$stamp(40) && $fourth['reboot_pending']===0 && $fourth['reboot_pending_since']===null
    && $ages($fourth,$at(47))===[7,0],'a returning condition starts again from zero');
// A stored stamp that is malformed or in the future is no stamp. The clock restarts now, so an
// age can never be negative or jump ahead.
foreach(['','2026-11-01','2026-11-01T09:00:00','2026-13-01 09:00:00',$stamp(50),20261101,null] as $bad){
    $held=['critical_count'=>1,'reboot_pending'=>1,'critical_pending_since'=>$bad,'reboot_pending_since'=>$bad];
    $row=patch_scan_snapshot(['pending'=>[$critical],'reboot_pending'=>true],$held,$at(45));
    s11_check($row['critical_pending_since']===$stamp(45) && $row['reboot_pending_since']===$stamp(45)
        && $ages($held,$at(45))===[0,0],'unusable stored stamp '.json_encode($bad));
}
// A clock with no condition, and no row at all, both read as zero.
s11_check($ages(['critical_count'=>0,'reboot_pending'=>0,'critical_pending_since'=>$stamp(0),'reboot_pending_since'=>$stamp(0)],$at(60))===[0,0]
    && $ages([],$at(60))===[0,0],'no condition, no age');
// Before the migration the two columns do not exist and are not written.
$legacy=patch_scan_snapshot(['pending'=>[$security],'reboot_pending'=>true],[],$at(0),false);
s11_check($legacy['critical_count']===1 && !array_key_exists('critical_pending_since',$legacy)
    && !array_key_exists('reboot_pending_since',$legacy),'a pre-migration write leaves the clocks out');
s11_check(alert_device_series_key_allowed('eventlog_error_count'),'ordinary service series accepted');
$scheduled=static fn(string $s):int => strtotime($s.' UTC');
foreach (['none'=>0,'daily'=>86400,'weekly'=>604800] as $recurrence=>$offset) {
    $window=['starts_at'=>'2026-11-01 23:55:00','ends_at'=>'2026-11-02 00:10:00','recurrence'=>$recurrence];
    $atWindow=$scheduled('2026-11-02 00:05:00')+$offset;
    s11_check(mw_is_active_now($window,$atWindow,$atWindow+300)
        && !mw_is_active_now($window,$atWindow+1,$atWindow+301) && mw_is_active_now($window,$atWindow+1),
        $recurrence.' window covers the whole warning in the same occurrence, including across midnight');
}
$restartKey='custom_restart_overdue_days';
$restartRule=alert_lookup_rule([],$restartKey,'Windows');
s11_check($restartRule===['op'=>'gte','warning'=>7.0,'critical'=>14.0,'for_min'=>0,'clear_min'=>0]
    && alert_level(6.0,$restartRule)===['none',null] && alert_level(7.0,$restartRule)===['warning',7.0]
    && alert_level(14.0,$restartRule)===['critical',14.0], 'restart alert boundaries');
s11_check(!alert_device_series_key_allowed($restartKey) && alert_metric_label($restartKey,'Windows')==='Restart overdue'
    && alert_metric_unit($restartKey)===' days' && mp_operator_alert_language(['metric_key'=>$restartKey])['title']==='Restart overdue','scheduled restart identity and wording');
$cleanupKey='custom_component_cleanup_due';
$cleanupRule=alert_lookup_rule([],$cleanupKey,'C:');
s11_check($cleanupRule===['op'=>'gte','warning'=>null,'critical'=>1.0,'for_min'=>0,'clear_min'=>0]
    && alert_level(0.0,$cleanupRule)===['none',null] && alert_level(1.0,$cleanupRule)===['critical',1.0], 'low-drive cleanup alarm');
$copy=mp_operator_alert_language(['rule_key'=>'custom_component_cleanup_due:C:']);
s11_check(!alert_device_series_key_allowed($cleanupKey) && alert_metric_label($cleanupKey,'C:')==='System drive cleanup due'
    && alert_metric_unit($cleanupKey)==='' && $copy['title']==='System drive cleanup due'
    && $copy['summary']==='The scheduled check found drive C: critically low on space (under 5 GB free or over 95% used), and clearing old system temporary files would not be enough.',
    'cleanup evidence is scheduled only and the operator sees what it measured');
$printKey='custom_print_jobs_stuck';
$printRule=alert_lookup_rule([],$printKey,'Spooler');
s11_check($printRule===['op'=>'gte','warning'=>null,'critical'=>1.0,'for_min'=>10,'clear_min'=>10]
    && alert_default_thresholds()[$printKey]['clear_min']===10
    && alert_level(1.0,$printRule)===['critical',1.0] && alert_level(0.0,$printRule)===['none',null],'sustained critical print threshold');
s11_check(alert_lookup_rule([$printKey=>['op'=>'gt','warning'=>8]],$printKey,'Spooler')['warning']===8.0
    && alert_lookup_rule([$printKey=>['enabled'=>false]],$printKey,'Spooler')===null,'bare operator rule overrides the print default');
s11_check(!alert_device_series_key_allowed($printKey) && alert_device_series_key_allowed('custom_backup_age_hours')
    && alert_metric_label($printKey,'Spooler')==='Print jobs stuck' && alert_metric_unit($printKey)===' jobs',
    'only a scheduled script can supply the print metric and its label and unit are readable');
foreach(['win_updates_critical_pending_days'=>[14,30,'Security updates waiting'],'win_reboot_pending_days'=>[7,14,'Restart pending']] as $key=>[$warn,$crit,$label]){
    s11_check(alert_default_thresholds()[$key]===['op'=>'gte','warning'=>$warn,'critical'=>$crit,'for_min'=>0],'monitoring defaults '.$key);
    s11_check(str_starts_with(alert_message($key,'',16,null,'gte'),$label.' 16 days') && mp_operator_alert_language(['metric_key'=>$key])['title']!=='A monitoring rule needs review','operator wording '.$key);
    s11_check(!alert_device_series_key_allowed($key) && script_metric_eval('MP-METRIC: '.$key.'=50')===[],'device and script rejected '.$key);
    $native=mp_native_telemetry_normalize(['schema'=>'milepost.native_telemetry.v1',$key=>50,'updates'=>[$key=>50,'available'=>3]]);
    s11_check(!in_array($key,array_column(mp_native_telemetry_samples($native),0),true),'native series rejected '.$key);
}
$failedKey = 'win_patch_install_failed';
$case = ['alert'=>['rule_key'=>$failedKey], 'agent'=>['id'=>1,'client_id'=>1]];
$budget = ['caps'=>AI_STAFF_DIAGNOSE_ONLY_CAP_DEFAULTS, 'counts'=>['tenant'=>0,'clients'=>[],'devices'=>[]]];
s11_check(westy_automatic_route_admit($p, $case, false, $budget) && !westy_automatic_route_admit($p, $case, false, $budget),
    'failed installs consume the same daily device and rule allowance as other diagnosis cases');
foreach ([['tenant'=>15,'clients'=>[],'devices'=>[]], ['tenant'=>5,'clients'=>[1=>5],'devices'=>[]]] as $full) {
    $budget['counts'] = $full;
    s11_check(!westy_automatic_route_admit($p, $case, false, $budget), 'failed install respects the shared client and MSP limits');
}
s11_check(alert_default_thresholds()[$failedKey] === ['op'=>'gte','warning'=>1,'critical'=>1,'for_min'=>0]
    && !alert_device_series_key_allowed($failedKey) && script_metric_eval('MP-METRIC: '.$failedKey.'=1') === [],
    'only the server can supply the install failure rule');
s11_check(alert_metric_label($failedKey, '') === 'Update plans with failed installs'
    && mp_operator_alert_language(['metric_key'=>$failedKey])['title'] === 'Updates failed to install on this computer.',
    'failed installs have a readable alert and investigation text');
s11_check(str_contains(alert_message($failedKey, '', 1, 1, 'gte'), 'Check the install job for an exit code.'),
    'the existing case message includes the investigation guidance');
$f=__DIR__.'/fixtures/svc_alert_vectors.json';
$vectorDigest='66b544f75e1ea81057f67248f56cdb52be0c414ff96dc4ebc6115444b5e47e0f';
s11_check(hash_file('sha256',$f)===$vectorDigest,'byte-pinned shared fixture');
$vectors=json_decode(file_get_contents($f),true,flags:JSON_THROW_ON_ERROR)['vectors'];
foreach($vectors as $v)s11_check(svc_build_payload($v['row'],$v['event'],$v['triage'])===$v['payload'],'wire vector '.$v['name']);
$row=$vectors[2]['row'];
$all=svc_triage_findings(['offline'=>2,'total'=>9999,'job_kind'=>'patch_install','reboot_pending'=>true,'never_checked_in'=>true,'extra'=>'ignored']);
s11_check(array_column($all,'code')===['client_devices_offline','after_job','reboot_was_pending','never_checked_in']
    && $all[0]===['code'=>'client_devices_offline','offline'=>2,'total'=>9999],'fixed order, exact fields, four at most');
foreach(['reboot','patch_install','agent_update'] as $kind)s11_check(svc_triage_findings(['job_kind'=>$kind])===[['code'=>'after_job','kind'=>$kind]],'job kind '.$kind);
foreach([[1,2],[9,8],[2,10000],['2',3],[2,3.5]] as [$offline,$total]){
    s11_check(svc_triage_findings(['offline'=>$offline,'total'=>$total,'job_kind'=>'untrusted','reboot_pending'=>'yes'])===[],'invalid triage omitted');
}
foreach(['resolved','opened'] as $event){
    s11_check(!isset(svc_build_payload(array_replace($row,['rule_key'=>'cpu']),$event,$all)['alert']['triage']),'other alert has no triage');
}
s11_check(!isset(svc_build_payload($row,'resolved',$all)['alert']['triage']) && !isset(svc_build_payload($row,'opened',[])['alert']['triage']),'resolved and empty findings omitted');
foreach([null,'','bad',strtoupper($row['suite_customer_id']),substr_replace($row['suite_customer_id'],'7',14,1),$row['suite_customer_id']."\n"] as $invalid){
    foreach(['opened','resolved'] as $event)s11_check(svc_build_payload(array_replace($row,['suite_customer_id'=>$invalid]),$event)['client']===['name'=>$row['client_name'],'customer_id'=>null],'invalid binding emits null');
}
$defaults=AI_STAFF_DIAGNOSE_ONLY_CAP_DEFAULTS;
s11_check(ai_staff_diagnose_only_caps()===$defaults,'default caps');
foreach(['invalid',null,(object)[]] as $bucket){
    $GLOBALS['s11config']['ai_staff']=['caps'=>$bucket];
    s11_check(ai_staff_diagnose_only_caps()===$defaults,'invalid config bucket');
}
$GLOBALS['s11config']['ai_staff']=['caps'=>['diagnose_only_device_rule_day'=>4,'diagnose_only_client_day'=>'9']];
s11_check(ai_staff_diagnose_only_caps()===array_replace($defaults,['diagnose_only_device_rule_day'=>4]),'only the malformed key falls back');
foreach([0,9,1000,-1,1001,'5',true,4.5,null,[]] as $value){
    $GLOBALS['s11config']['ai_staff']['caps']=array_fill_keys(array_keys($defaults),$value);
    $valid=is_int($value)&&$value>=0&&$value<=1000;
    s11_check(ai_staff_diagnose_only_caps()===($valid?array_fill_keys(array_keys($defaults),$value):$defaults),'config bounds and types');
}
