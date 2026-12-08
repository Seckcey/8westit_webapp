<?php
/** S12. Pure parser, metadata, and exact catalog identity with a disposable in-memory script library. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/repair_recipes.php';
require_once __DIR__.'/../lib/westy_cleanup_stop.php';
require_once __DIR__.'/../lib/script_catalog.php';
require_once __DIR__.'/../lib/self_healing.php';
require_once __DIR__.'/../lib/ai_staff.php';
require_once __DIR__.'/../lib/westy_queue_policy.php';
require_once __DIR__.'/../lib/operator_language.php';

function ps_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    $GLOBALS['checks']++;
}
$checks = 0;
$prefix = 'MP-PRESTATE-V1 ';
$spooler = 'svc_running:Spooler';
$disk = 'disk_pct:C:';
$defender = 'av_signature_age_days:Microsoft Defender Antivirus';
$queue = 'custom_print_jobs_stuck:Spooler';
$restart = 'custom_restart_overdue_days:Windows';
$cleanup = 'custom_component_cleanup_due:C:';
$compact = 'custom_compact_os_due:C:';
$metadata = [
    $spooler=>['service_state',null,'service_stopped'],
    $disk=>['system_temp_space','deleted_files_not_restorable','system_drive_low_space'],
    'disk_free_gb:C:'=>['system_temp_space','deleted_files_not_restorable','system_drive_low_space'],
    $defender=>['defender_signatures','rollback_lowers_protection','av_signatures_stale'],
    $queue=>['print_queue','deleted_print_jobs_not_restorable','print_jobs_stuck'],
    $restart=>['restart_pending','restart_not_reversible','restart_overdue'],
    $cleanup=>['component_cleanup','removed_components_not_restorable','system_drive_low'],
    $compact=>['compact_os','compact_os_undo_manual','system_drive_low'],
    'mem'=>['memory_helpers','helper_restarts_itself','memory_helper_runaway'],
    'cpu'=>['cpu_helpers','helper_restarts_itself','cpu_helper_runaway'],
    'baseline:mem'=>['memory_helpers','helper_restarts_itself','memory_helper_runaway'],
    'baseline:cpu'=>['cpu_helpers','helper_restarts_itself','cpu_helper_runaway'],
    'svc_running:Audiosrv'=>['service_state','restart_not_reversible','service_stopped'],
    'svc_running:WSearch'=>['service_state','restart_not_reversible','service_stopped'],
];
$kinds = westy_repair_prestate_kinds();
foreach (['D','E','F','G','H'] as $letter) {
    foreach (['disk_pct','disk_free_gb'] as $metric) {
        $metadata[$metric.':'.$letter.':']=['data_drive_recycle','recycled_items_not_restorable','data_drive_low_space'];
    }
}
foreach (['wuauserv','BITS'] as $name) $metadata['svc_running:'.$name]=['update_service_repair',null,'update_service_disabled'];
$reasons = westy_repair_rollback_reasons();
ps_check($reasons['restart_not_reversible']==='Nothing was undone: starting or restarting a service has no undo.','fixed no-undo sentence');
$driveRule='disk_pct:D:';
$serverJson='{"drive":"D:","free_bytes":2,"size_bytes":9,"candidate_items":0,"candidate_bytes":0,"workstation":false}';
$captured=['prestate_state'=>'captured','prestate_json'=>$serverJson,'prestate_sha256'=>hash('sha256',$serverJson)];
ps_check(westy_repair_data_drive_failure_note($driveRule,$captured,'error',1)===' This computer is a server. Nothing was changed.','server takes precedence over a small bin');
foreach ([['prestate_state'=>'missing'],['prestate_sha256'=>str_repeat('0',64)],['prestate_json'=>$serverJson."\nextra"]] as $damage) {
    ps_check(westy_repair_data_drive_failure_note($driveRule,$damage+$captured,'error',1)==='','no data-drive advice from damaged facts');
}
ps_check(westy_repair_data_drive_failure_note('disk_pct:E:',$captured,'error',1)===''
    && westy_repair_data_drive_failure_note($driveRule,$captured,'done',0)===''
    && westy_repair_data_drive_failure_note($driveRule,$captured,'expired',1)==='','only an exact run and refusal can explain unchanged files');
ps_check(array_keys(westy_repair_recipes()) === array_keys($metadata), 'R6 exact rule keys');
ps_check(array_keys($kinds) === ['service_state','system_temp_space','defender_signatures','print_queue','restart_pending','component_cleanup','compact_os','memory_helpers','cpu_helpers','data_drive_recycle','update_service_repair'], 'R6 closed kinds');
ps_check(array_keys($reasons) === ['deleted_files_not_restorable','deleted_print_jobs_not_restorable','compact_os_undo_manual','removed_components_not_restorable','helper_restarts_itself','recycled_items_not_restorable','rollback_lowers_protection','restart_not_reversible','service_not_running_before',
    'service_running_after','lineage_changed','prestate_not_recorded','undo_not_approved','not_allowed_now','not_started_in_time',
    'undo_done','undo_failed','undo_expired','undo_no_result','startup_unchanged','startup_restored'], 'R6 closed reasons');
foreach ($metadata as $rule=>[$kind,$reason,$cause]) {
    $recipe = westy_repair_recipe($rule);
    ps_check($recipe['prestate_probe'] === $kind && $recipe['cause_code'] === $cause
        && ($reason===null ? $recipe['rollback']===($kind==='update_service_repair'?'undo_update_service_'.strtolower(substr($rule,12)):'undo_start_spooler') && !isset($recipe['rollback_reason'])
            : $recipe['rollback']===null && $recipe['rollback_reason']===$reason && ($rule===$cleanup
                ? $reasons[$reason]==='Removed Windows component versions cannot be restored.' : ($rule===$compact ? $reasons[$reason]===WESTY_COMPACT_UNDO_NOTE : str_starts_with($reasons[$reason],'Nothing was undone: ')))),
        'R6 declared facts for '.$rule);
    foreach (['cause_code','service_code'] as $code) ps_check((bool)preg_match('/\A[a-z][a-z0-9_]{1,63}\z/',$recipe[$code]),'R6 fixed code');
}
// No kind can store free text: every string field is an enum, a pattern or the rule's own instance.
foreach ($kinds as $kind=>$fields) foreach ($fields as $name=>$field) {
    ps_check($field['type'] === 'integer' ? isset($field['min'],$field['max']) && $field['min'] >= ($kind==='restart_pending' && $name==='active_sessions' ? -1 : 0)
        : $field['type'] === 'boolean' || ($field['type'] === 'string' && (isset($field['enum']) || isset($field['pattern']) || isset($field['rule_instance']))),
        'R5 bounded field '.$kind.'.'.$name);
}

// The Defender row is the real never-updated reading: 4294967295 days. The fix must still run then.
$valid = [
    $compact=>['kind'=>'compact_os','free_bytes'=>2147483648,'size_bytes'=>107374182400,'state'=>'not_compact',
        'estimate_bytes'=>1073741824,'cpu_class'=>'standard','workstation'=>true,'on_ac'=>true,'decision'=>'act','reason'=>'act'],
    'mem'=>['total_bytes'=>4294967296,'top_category'=>'listed_helper','helper'=>'WmiPrvSE','helper_bytes'=>805306368,'action'=>'end_process','reason'=>'acted'],
    'cpu'=>['logical_processors'=>65536,'total_cpu_pct'=>75,'top_category'=>'listed_helper','helper'=>'WmiPrvSE','helper_cpu_pct'=>25,'action'=>'end_process','reason'=>'acted'],
    $cleanup=>['kind'=>'component_cleanup','free_bytes'=>0,'size_bytes'=>9007199254740992,'candidate_bytes'=>9007199254740992,'restart_pending'=>false,'servicing_busy'=>true],
    $restart=>['kind'=>'restart_pending','cbs_pending'=>true,'wu_pending'=>false,'uptime_days'=>9999,'active_sessions'=>0,'installer_busy'=>false],
    $spooler=>['name'=>'Spooler','status'=>'Stopped','start_type'=>'Automatic'],
    $disk=>['free_bytes'=>0,'size_bytes'=>9007199254740992,'candidate_files'=>0,'candidate_bytes'=>9007199254740992],
    $defender=>['signature_version'=>'1.2.3','engine_version'=>'1.0','signature_age_days'=>4294967295],
    $queue=>['name'=>'Spooler','status'=>'Running','job_files'=>1000000],
];
foreach ([['reason'=>'localized'],['state'=>'wim'],['decision'=>'other'],['decision'=>'none'],['unreviewed'=>true],['on_ac'=>false]] as $override) {
    $wire='MP-PRESTATE-V1 '.json_encode(array_replace($valid[$compact],$override),JSON_THROW_ON_ERROR);
    ps_check(westy_repair_prestate_parse(westy_repair_recipe($compact),$compact,$wire)['state']==='invalid','reject changed CompactOS shape or enums');
}
$valid['baseline:mem']=$valid['mem'];
$valid['baseline:cpu']=$valid['cpu'];
$serviceRules=array_keys(array_filter(westy_repair_recipes(),static fn(array $r):bool=>$r['value_kind']==='service'));
ps_check($serviceRules===[$spooler,'svc_running:Audiosrv','svc_running:WSearch'],'D13 exact service observation set');
foreach (['bits','Wuauserv','audiosrv','Audiosrv ','AudioEndpointBuilder'] as $excluded)
    ps_check(westy_repair_recipe('svc_running:'.$excluded)===null,'no repair for '.json_encode($excluded));
ps_check(!in_array('fix_reset_search_index',array_column(westy_repair_recipes(),'catalog_key'),true),'manual index reset cannot be selected');
foreach (MP_RESTART_SERVICES as $name=>$entry) {
    $rule='svc_running:'.$name;
    $valid[$rule]=['name'=>$name,'status'=>'Stopped','start_type'=>'Automatic'];
    ps_check(westy_repair_recipe($rule)===['catalog_key'=>$entry['catalog_key'],'title'=>$entry['label'].' recovery','action_class'=>'C1',
        'max_level'=>'auto','prestate_probe'=>'service_state','rollback'=>null,'rollback_reason'=>'restart_not_reversible',
        'service_code'=>'service_restart','cause_code'=>'service_stopped','max_gap_seconds'=>120,'restart'=>true,'value_kind'=>'service'],
        'closed service recipe '.$name);
    $impact='Starts the '.$entry['label'].' service if it has stopped and is set to start automatically, and restarts it only if it does not come up. It never changes how the service starts and never stops another service. There is no automatic rollback. If '.$entry['symptom'].' does not recover, a technician must inspect the service.';
    ps_check(westy_queue_impact('recipe',$rule)===$impact && westy_queue_impact('probe',$rule)!==$impact,'reviewed recipe impact '.$name);
    ps_check(mp_operator_alert_language(['rule_key'=>$rule])['title']===$entry['label'].' needs a check','operator label '.$name);
}
$expect = static function(string $rule, ?string $output, string $state) {
    $result = westy_repair_prestate_parse(westy_repair_recipe($rule),$rule,$output);
    ps_check($result['state'] === $state,'R3-R5 '.$rule.' expected '.$state);
    if ($state !== 'captured') ps_check($result === ['state'=>$state,'values'=>null,'json'=>null,'sha256'=>null],'rejected data escaped');
    return $result;
};
foreach ($valid as $rule=>$values) {
    $json = json_encode($values,JSON_THROW_ON_ERROR);
    $line = $prefix.$json;
    $accepted = $expect($rule,$line,'captured');
    ps_check($accepted['values'] === $values && $accepted['json'] === $json, 'R5 canonical fields');
    ps_check($accepted['sha256'] === hash('sha256',$json), 'R5 the hash covers exactly the stored JSON');
    $expect($rule,$line."\r\nignored",'captured');
    // The line must be the server's own spelling of the values: nothing reordered, padded or respaced.
    foreach ([$prefix.json_encode(array_reverse($values,true),JSON_THROW_ON_ERROR),$prefix.' '.$json,$line.' ',
              $prefix.str_replace(':',': ',$json),$prefix.str_replace(',',', ',$json),$prefix.str_replace('{','{ ',$json),
              str_pad($line,2048),str_pad($line,2049)] as $respelled) $expect($rule,$respelled,'invalid');
    $expect($rule,$prefix.json_encode($values+['extra'=>1]),'invalid');
    $expect($rule,$prefix.substr($json,0,-1).',"'.array_key_first($values).'":null}','invalid');
    $expect($rule,$prefix.'['.$json.']','invalid');
    foreach ($values as $key=>$value) {
        $incomplete = $values;
        unset($incomplete[$key]);
        $expect($rule,$prefix.json_encode($incomplete),'invalid');
        $bad = [null,[],['nested'=>$value], '"; Stop-Computer', '$(Get-Date)', "line\nbreak", 'Ｓpooler'];
        if (!is_bool($value)) $bad[] = true;
        $bad = array_merge($bad,is_int($value) ? [($key==='active_sessions' ? -2 : -1),(string)$value,1.5] : [0,'',str_repeat('9',33)]);
        foreach ($bad as $v) $expect($rule,$prefix.json_encode(array_replace($values,[$key=>$v]),JSON_THROW_ON_ERROR),'invalid');
    }
}
$line = $prefix.json_encode($valid[$spooler],JSON_THROW_ON_ERROR);
foreach ([['logical_processors',0],['logical_processors',65537],['total_cpu_pct',101],['helper_cpu_pct',101],['helper','private.exe']] as [$field,$v]) {
    $expect('cpu',$prefix.json_encode(array_replace($valid['cpu'],[$field=>$v])),'invalid');
}
$refusal=['action'=>'none','reason'=>'not_main_cause'];
$cpuRefusal=array_replace($valid['cpu'],['total_cpu_pct'=>74],$refusal);
$expect('cpu',$prefix.json_encode($cpuRefusal),'captured');
$expect('cpu',$prefix.json_encode(array_diff_key($cpuRefusal,['total_cpu_pct'=>0])),'invalid');
$expect('mem',$prefix.json_encode(array_replace($valid['mem'],$refusal)),'invalid');
$expect('mem',$prefix.json_encode($valid['mem']+['total_cpu_pct'=>75]),'invalid');
$expect('cpu',$prefix.json_encode($valid['mem']),'invalid');
$expect('mem',$prefix.json_encode($valid['cpu']),'invalid');
$mismatch = westy_repair_prestate_parse(westy_repair_recipe($spooler),'svc_running:Other',$line);
ps_check($mismatch === ['state'=>'invalid','values'=>null,'json'=>null,'sha256'=>null],'R5 unsupported instance cannot supply its own service name');
foreach ([null,[],'unknown'] as $kind)
    ps_check(westy_repair_prestate_parse(['prestate_probe'=>$kind],$spooler,$line) === $mismatch,'R5 unknown kind cannot record data');
// SHA-256 of the manually ordered ASCII bytes below, with no BOM, newline, or marker.
// {"name":"Spooler","status":"Stopped","start_type":"Automatic"}
ps_check($expect($spooler,$line,'captured')['sha256'] === 'c78f6297f37cb1d94dd49854edfbccbb51ff9ef3b59a0dae59928408d3c53dff','R5 independent SHA-256 vector');
// A byte-order mark counts only at the very start of the output.
foreach ([null,'',"\r\n\n"," \t\n".$line,' '.$line,'MP-PRESTATE-V1',"\xEF\xBB\xBF\xEF\xBB\xBF".$line,"\n\xEF\xBB\xBF".$line,
          "ordinary output\n".$line,str_repeat('a',3000)."\n".$line] as $wire) $expect($spooler,$wire,'missing');
foreach (["\r\n\n".$line,"\xEF\xBB\xBF\r\n".$line,"\xEF\xBB\xBF".$line."\r\n",$line."\n".$prefix.'{}',
          $line."\n".str_repeat('x',900000)] as $wire) $expect($spooler,$wire,'captured');
foreach ([$prefix.'{}'."\n".$line,$prefix.'null',$prefix.'5',$prefix.'"Spooler"',$prefix.'{"name":',$line.'{}',$line."\xff",
          str_replace('"Spooler"','"Spooler","na\u006de":"Spooler"',$line),
          // Accepted values in another spelling: an escaped letter, a repeated key with the same value.
          str_replace('Spooler','\u0053pooler',$line),str_replace('"name":"Spooler",','"name":"Spooler","name":"Spooler",',$line),
          str_replace('Spooler','spooler',$line),str_replace('Stopped','stopped',$line),str_replace('Automatic','Delayed',$line),
          str_replace('Spooler',"Spoo\xffler",$line)] as $wire) $expect($spooler,$wire,'invalid');
foreach ($kinds['service_state']['status']['enum'] as $enum) $expect($spooler,str_replace('Stopped',$enum,$line),'captured');
foreach ($kinds['service_state']['start_type']['enum'] as $enum) $expect($spooler,str_replace('Automatic',$enum,$line),'captured');
$diskLine = $prefix.json_encode($valid[$disk]);
foreach (['1.0','1e0','-0','00','9007199254740993','9223372036854775808'] as $number)
    $expect($disk,str_replace('"free_bytes":0','"free_bytes":'.$number,$diskLine),'invalid');
foreach ($valid[$disk] as $key=>$value)
    $expect($disk,$prefix.json_encode(array_replace($valid[$disk],[$key=>9007199254740993])),'invalid');
$expect($disk,$prefix.json_encode(array_replace($valid[$disk],['free_bytes'=>1,'size_bytes'=>0])),'invalid');
$expect('disk_free_gb:C:',$diskLine,'captured');
$expect($defender,$prefix.json_encode(array_replace($valid[$defender],['signature_age_days'=>4294967296])),'invalid');
$expect($defender,$prefix.json_encode(array_replace($valid[$defender],['signature_age_days'=>0,'engine_version'=>str_repeat('9',32)])),'captured');
foreach ([['uptime_days',10000],['active_sessions',65536],['kind','other'],['cbs_pending',1],['installer_busy','true']] as [$field,$value])
    $expect($restart,$prefix.json_encode(array_replace($valid[$restart],[$field=>$value])),'invalid');
$expect($restart,$prefix.json_encode(array_replace($valid[$restart],['active_sessions'=>-1])),'captured');
foreach (['free_bytes','size_bytes','candidate_bytes'] as $field)
    $expect($cleanup,$prefix.json_encode(array_replace($valid[$cleanup],[$field=>9007199254740993])),'invalid');
$expect($cleanup,$prefix.json_encode(array_replace($valid[$cleanup],['size_bytes'=>2,'free_bytes'=>3])),'invalid');
$queueLine = $prefix.json_encode($valid[$queue]);
$expect($queue,"ordinary output\n".$queueLine,'missing');
$expect($queue,str_replace('Spooler','BITS',$queueLine),'invalid');
$expect($queue,str_replace('1000000','1000001',$queueLine),'invalid');
$expect($queue,$queueLine."\n".$prefix.'{}','captured');

$manualNote=" Nothing was changed: the service is not set to start automatically on this computer. Remove it from this computer's watched services, or set it to Automatic if it should always run.";
$missingNote=" The fix stopped before it changed anything. If this service is not installed on this computer, remove it from this computer's watched services.";
foreach ($serviceRules as $rule) {
    $name=$valid[$rule]['name'];
    $service=westy_repair_recipe($rule);
    foreach (array_diff(['Audiosrv','WSearch','Spooler',strtolower($name)],[$name]) as $wrong) {
        $expect($rule,$prefix.json_encode(array_replace($valid[$rule],['name'=>$wrong])),'invalid');
    }
    $expect($rule,'ordinary device text','missing');
    foreach (['Automatic','Manual','Disabled','Boot','System'] as $type) {
        $json=json_encode(array_replace($valid[$rule],['start_type'=>$type]),JSON_THROW_ON_ERROR);
        $attempt=['prestate_state'=>'captured','prestate_json'=>$json,'prestate_sha256'=>hash('sha256',$json)];
        ps_check(westy_repair_service_failure_note($rule,$attempt,'error',1)===($rule!==$spooler && $type!=='Automatic'?$manualNote:''),
            'non-Automatic technician sentence '.$rule.' '.$type);
        $badHash=array_replace($attempt,['prestate_sha256'=>str_repeat('0',64)]);
        ps_check(westy_repair_service_failure_note($rule,$badHash,'error',1)==='','changed saved facts cannot advise a watch change');
        if ($rule!==$spooler) ps_check(westy_repair_rollback_decision($service,$rule,$attempt,false,true,0)
            ===['state'=>'none_declared','reason'=>'restart_not_reversible'],'failed service start never enters undoing');
    }
    foreach (['missing','invalid','not_run'] as $state) foreach ([['done',0],['error',1],['done',1],['expired',null]] as [$status,$exit]) {
        $wanted=$rule!==$spooler && $state==='missing' && $exit===1 ? $missingNote : '';
        ps_check(westy_repair_service_failure_note($rule,['prestate_state'=>$state],$status,$exit)===$wanted,
            'missing-read advice for '.$rule.' '.$state.' '.$status.' '.(string)$exit);
    }
}

// What Windows PowerShell 5.1 prints for the fixtures in repair_prestate_recipe_test.ps1, which pins
// the same literals. The scripts and this parser must agree byte for byte, so keep the two lists identical.
foreach ([
    [$spooler,'MP-PRESTATE-V1 {"name":"Spooler","status":"Stopped","start_type":"Automatic"}'],
    ['svc_running:Audiosrv','MP-PRESTATE-V1 {"name":"Audiosrv","status":"Stopped","start_type":"Automatic"}'],
    ['svc_running:WSearch','MP-PRESTATE-V1 {"name":"WSearch","status":"Stopped","start_type":"Automatic"}'],
    [$cleanup,'MP-PRESTATE-V1 {"kind":"component_cleanup","free_bytes":4294967296,"size_bytes":107374182400,"candidate_bytes":0,"restart_pending":false,"servicing_busy":false}'],
    [$queue,'MP-PRESTATE-V1 {"name":"Spooler","status":"Stopped","job_files":2}'],
    [$queue,'MP-PRESTATE-V1 {"name":"Spooler","status":"Stopped","job_files":0}'],
    [$disk,'MP-PRESTATE-V1 {"free_bytes":4294967296,"size_bytes":17179869184,"candidate_files":2,"candidate_bytes":4294967304}'],
    [$disk,'MP-PRESTATE-V1 {"free_bytes":4294967296,"size_bytes":17179869184,"candidate_files":0,"candidate_bytes":0}'],
    [$defender,'MP-PRESTATE-V1 {"signature_version":"1.2.3","engine_version":"4.5.6","signature_age_days":2}'],
    [$defender,'MP-PRESTATE-V1 {"signature_version":"1.2.3","engine_version":"4.5.6","signature_age_days":4294967295}'],
] as [$rule,$printed]) $expect($rule,$printed."\r\nlater output",'captured');

// R8: remove only the new block and pin the reconstructed bytes to the actual pre-S12 LF digest.
// Set the imported body AND the job to those bytes. Matching only the import cannot pass as a recipe.
function tenant_require(): int { return 1; }
function tenant_query(PDO $pdo, string $sql, array $params): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
$pdo = new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE scripts(id INT,tenant_id INT,catalog_key TEXT,body TEXT);
    CREATE TABLE jobs(id INT,agent_id INT,payload TEXT); CREATE TABLE automations(id INT,tenant_id INT,script_id INT,match_rule TEXT);
    INSERT INTO automations VALUES(1,1,1,NULL); INSERT INTO jobs VALUES(1,1,NULL)');
$entryByKey = array_column(mp_builtin_script_catalog(),null,'key');
$oldBodies = [
    'fix_restart_spooler'=>['$service = Get-Service','a8cebb84edc0801e613dbf0c37503530032faf1664d123d1acd534089ca75e78'],
    'maint_clear_temp'=>['$disk = Get-CimInstance','4f5215dac4bf8b3e04403d4d84a672855d23b8c06665fb6efee03a06c012eda5'],
    'sec_defender_update_sigs'=>['if ($status.AntivirusSignatureVersion','20a1f38bbdf2db06545564b45327e8e8d4da9d819def8ecc73991598d30e9dd2'],
    'maint_clear_print_queue'=>['$ErrorActionPreference','7e67705e78a9b1c0f27960f4146df758f86c14b5e6a2910832f97681b8753964'],
];
$receipt = ['subject_id'=>1,'agent_id'=>1,'job_id'=>1,'owner_kind'=>'automation'];
$memoryBody = $entryByKey['maint_memory_helper_restart']['body'];
$pdo->prepare('INSERT INTO scripts VALUES(1,1,?,?)')->execute(['maint_memory_helper_restart',$memoryBody]);
$pdo->prepare('UPDATE jobs SET payload=? WHERE id=1')->execute([$memoryBody]);
foreach (['cpu','mem:x','mem'] as $rule) {
    $pdo->prepare('UPDATE automations SET match_rule=? WHERE id=1')->execute([$rule]);
    ps_check(ai_staff_execution_class($pdo,$receipt) === ($rule==='mem' ? 'C1' : 'C4'), 'exact memory receipt '.$rule);
}
ps_check(ai_staff_execution_recipe($pdo,$receipt,$memoryBody.' ') === null, 'modified memory body is ineligible');
$cpuKey='maint_cpu_helper_restart';
$cpuBody=$entryByKey[$cpuKey]['body'];
foreach ([
    [$cpuKey,'cpu',$cpuBody,true], [$cpuKey,'mem',$cpuBody,false], [$cpuKey,'cpu:x',$cpuBody,false],
    [$cpuKey,'cpu',$cpuBody.' ',false], [$cpuKey,'mem',$memoryBody,false], ['maint_memory_helper_restart','cpu',$cpuBody,false],
] as [$key,$rule,$body,$eligible]) {
    $pdo->prepare('UPDATE scripts SET catalog_key=?,body=? WHERE id=1')->execute([$key,$body]);
    $pdo->prepare('UPDATE jobs SET payload=? WHERE id=1')->execute([$body]);
    $pdo->prepare('UPDATE automations SET match_rule=? WHERE id=1')->execute([$rule]);
    ps_check(ai_staff_execution_recipe($pdo,$receipt,$body)===($eligible?westy_repair_recipe('cpu'):null)
        && ai_staff_execution_class($pdo,$receipt)===($eligible?'C1':'C4'), 'CPU receipt binds rule, key and exact payload');
}
foreach (['mem','cpu'] as $metric) {
    $baselineRule='baseline:'.$metric;
    $body=$entryByKey[MP_DEVICE_WIDE_HELPERS[$metric]]['body'];
    $pdo->prepare('UPDATE jobs SET payload=? WHERE id=1')->execute([$body]);
    foreach ([$metric,$baselineRule] as $catalogRule) foreach ([$metric,$baselineRule] as $automationRule) {
        $pdo->prepare('UPDATE scripts SET catalog_key=?,body=? WHERE id=1')->execute([MP_DEVICE_WIDE_HELPERS[$catalogRule],$body]);
        $pdo->prepare('UPDATE automations SET match_rule=? WHERE id=1')->execute([$automationRule]);
        ps_check(ai_staff_execution_recipe($pdo,$receipt,$body)===($catalogRule===$automationRule?westy_repair_recipe($automationRule):null),
            'shared helper bytes require matching catalog and trigger identities');
    }
}
ps_check(westy_queue_impact('recipe','cpu')==='Westy acts only if measured processes together use at least 75% of total CPU over 10 seconds. One listed Windows helper must use at least 25% and more than every other process after each share is rounded down to a whole percent. If that helper still uses at least 25% on a five-second recheck, Westy ends it or restarts Windows Search. Search or management queries may pause briefly. The WMI and compatibility helpers start again by themselves. If the Windows Search restart fails, check the service.',
    'CPU queue explains the selection and its consequences');
foreach (['D','E','F','G','H'] as $letter) {
    $key='maint_recycle_cleanup_'.strtolower($letter);
    $body=$entryByKey[$key]['body'];
    $pdo->exec('DELETE FROM scripts');
    $pdo->prepare('INSERT INTO scripts VALUES(1,1,?,?)')->execute([$key,$body]);
    $pdo->prepare('UPDATE jobs SET payload=? WHERE id=1')->execute([$body]);
    foreach (['disk_pct','disk_free_gb'] as $metric) {
        $rule="$metric:$letter:";
        $pdo->prepare('UPDATE automations SET match_rule=? WHERE id=1')->execute([$rule]);
        ps_check(ai_staff_execution_recipe($pdo,$receipt,$body)===westy_repair_recipe($rule)
            && ai_staff_execution_class($pdo,$receipt)==='C1','both metrics retain their exact recipe '.$rule);
        ps_check(westy_queue_impact('recipe',$rule)==='Permanently removes Recycle Bin items that were deleted more than 30 days ago on this drive. They cannot be restored.','exact impact '.$rule);
    }
    $pdo->exec("UPDATE automations SET match_rule='disk_pct:I:' WHERE id=1");
    ps_check(ai_staff_execution_class($pdo,$receipt)==='C4','other drive cannot borrow C1');
}
foreach (MP_RESTART_SERVICES as $name=>$entry) {
    $body=$entryByKey[$entry['catalog_key']]['body'];
    $other=$name==='Audiosrv'?'fix_restart_wsearch':'fix_restart_audiosrv';
    foreach ([[$entry['catalog_key'],$body,$body,true],[$other,$body,$body,false],
              [$entry['catalog_key'],$body.' ',$body.' ',false],[$entry['catalog_key'],$body,$body.' ',false],
              [$entry['catalog_key'],$body.' ',$body,false]] as [$key,$stored,$payload,$exact]) {
        $pdo->exec('DELETE FROM scripts');
        $pdo->prepare('INSERT INTO scripts VALUES(1,1,?,?)')->execute([$key,$stored]);
        $pdo->prepare('UPDATE jobs SET payload=? WHERE id=1')->execute([$payload]);
        ps_check(ai_staff_execution_recipe($pdo,$receipt,$payload)===($exact?westy_repair_recipe('svc_running:'.$name):null)
            && ai_staff_execution_class($pdo,$receipt)===($exact?'C1':'C4'),'job, script row and catalog bytes for '.$name);
    }
}
foreach ($oldBodies as $key=>[$start,$digest]) {
    $entry = $entryByKey[$key];
    $body = $entry['body'];
    // Reconstruct the pre-prestate version from the catalog revision that actually introduced prestate.
    $source = $body;
    if ($key === 'maint_clear_temp') {
        $source = str_replace(["\r\n","\r"],"\n",file_get_contents(__DIR__.'/fixtures/maint_clear_temp_pre_disk.ps1'));
        ps_check(hash('sha256',$source) === MP_CLEANUP_PRE_DISK_TEMP_HASHES['lf'],'frozen pre-disk body digest');
    }
    $withoutProgress = preg_replace('/^\$ProgressPreference = \'SilentlyContinue\'\r?\n/m','',$source,1,$removed);
    ps_check($removed === 1,'R8 first-use progress line present');
    $begin = strpos($withoutProgress,$start);
    $marker = strpos($withoutProgress,"'MP-PRESTATE-V1 ");
    ps_check($begin !== false && $marker !== false && $begin < $marker,'R8 block boundaries');
    $old = substr($withoutProgress,0,$begin).substr($withoutProgress,strpos($withoutProgress,"\n",$marker)+1);
    ps_check(hash('sha256',str_replace("\r\n","\n",$old)) === $digest,'R8 original body digest');
    $pdo->exec('DELETE FROM scripts');
    $pdo->prepare('INSERT INTO scripts VALUES(1,1,?,?)')->execute([$key,$body]);
    ps_check(ai_staff_execution_recipe($pdo,$receipt,$body)['catalog_key'] === $key,'R2 current import and job match');
    if ($key === 'maint_clear_print_queue') {
        $pdo->prepare('UPDATE jobs SET payload=? WHERE id=1')->execute([$body]);
        ps_check(ai_staff_execution_recipe($pdo,$receipt,$body)['action_class'] === 'C2'
            && ai_staff_execution_class($pdo,$receipt) === 'C2','the exact queue clear is classified as C2');
    }
    ps_check(ai_staff_execution_recipe($pdo,$receipt,$old) === null,'R8 stale job rejected');
    $pdo->prepare('UPDATE scripts SET body=? WHERE id=1')->execute([$old]);
    $pdo->prepare('UPDATE jobs SET payload=? WHERE id=1')->execute([$old]);
    ps_check(ai_staff_execution_recipe($pdo,$receipt,$old) === null && ai_staff_execution_class($pdo,$receipt) === 'C4','R8 old import and job are C4');
    $previous = $entry;
    $previous['body'] = $old;
    $import = $previous + ['tenant_id'=>1,'catalog_key'=>$key,'catalog_imported_at'=>'2026-11-18 00:00:00',
        'catalog_revision'=>mp_catalog_revision($previous),'platform'=>'powershell','generated_by_ai'=>0,
        'ai_review_status'=>'none','review_required'=>$entry['risk_level']==='low'?0:1];
    ps_check(mp_catalog_self_heal_profile_for_script($import) === null,'R8 previous catalog revision loses its v2 profile');
    $current = array_replace($import,['body'=>$body,'catalog_revision'=>mp_catalog_revision($entry)]);
    ps_check(mp_catalog_self_heal_profile_for_script(array_replace($current,['catalog_revision'=>$import['catalog_revision']])) === null
        && mp_catalog_self_heal_profile_for_script(array_replace($current,['body'=>$old])) === null,'R8 mixed revision and body pairs refused');
    $profile = mp_catalog_self_heal_profile($key);
    foreach ($profile['triggers'] as $trigger) {
        $rule = $trigger['rule_key'];
        $automation = ['id'=>1,'tenant_id'=>1,'match_rule'=>$rule,'cooldown_min'=>$profile['cooldown_min'],
            'max_per_day'=>$profile['max_per_day'],'v2_policy'=>self_healing_v2_profile_bind(1,$profile,$rule)['policy']];
        ps_check(mp_catalog_self_heal_contract($automation,$current)['ok'] && !mp_catalog_self_heal_contract($automation,$import)['ok'],
            'R8 only the new material admits the existing v2 rule '.$rule);
    }
}
echo "PASS repair pre-state registry, parser and exact catalog identity ($checks checks)\n";
