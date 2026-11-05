<?php
/** Included by the real queue/native suite. All endpoint outputs and provider replies are synthetic. */
declare(strict_types=1);
$adaptiveDriver=['id'=>'12345678-1234-1234-1234-123456789abc','revision'=>2,'type'=>'Driver'];
$adaptiveFacts=static fn(string $stage,bool $pending=false,bool $reboot=false):array=>[
    'schema'=>1,'stage'=>$stage,'observed_at'=>gmdate('c'),
    'os'=>['name'=>'Windows 11 Pro','build'=>26200,'product_type'=>1,'last_boot'=>gmdate('c',time()-3600)],
    'hardware'=>['memory_bytes'=>17179869184,'system_disk_bytes'=>512000000000,'system_disk_free_bytes'=>100000000000,'tpm_version'=>'2.0','secure_boot_enabled'=>true,'disks'=>[]],
    'interactive_user_present'=>false,'reboot_pending'=>$reboot,
    'update_scan'=>['state'=>'complete','installer_busy'=>false,'total'=>$pending?1:0,'remaining'=>0,'updates'=>$pending?[$adaptiveDriver+['title'=>'Synthetic network driver','kb'=>'']]:[]]];
$adaptiveBegin=static function()use($p,$resetV2,$setStaffGuard):array{
    $resetV2();$setStaffGuard(null);$GLOBALS['CONFIG']['ai']['rate_limit']=0;
    $p->exec("UPDATE agents SET agent_version='1.26.24',capabilities_json='[\"powershell_jobs\",\"action_patch_install\"]' WHERE id=3");
    $p->exec("UPDATE alerts SET rule_key='svc_running:SyntheticService',metric_key='svc_running',instance='SyntheticService',message='SyntheticService is stopped' WHERE id=100");
    return queue_start_one();
};
$adaptiveNext=static function(array $queue,string $stage)use($p,$system):array{
    $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['decision'=>'ordinary','reason'=>'Requested update-first stage within the synthetic task.']];
    westy_queue_tick($p);
    $claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal']??null;
    check(is_array($claim),'adaptive '.$stage.' produces one actual native grant');
    $probe=$p->query('SELECT * FROM westy_diag_probes WHERE session_id='.(int)queue_item($queue)['session_id'].' ORDER BY seq DESC LIMIT 1')->fetch();
    check(westy_adaptive_saved_stage($probe)['name']===$stage,'adaptive '.$stage.' binds its server-owned stage before dispatch');
    return $claim;
};
$adaptiveComplete=static function(array $claim,array $facts)use($finishLearning):void{$finishLearning($claim,json_encode($facts,JSON_THROW_ON_ERROR));};
$q=$adaptiveBegin();$ticketMessages=[];
$GLOBALS['queue_handoff_receiver']=static function(string $body)use(&$ticketMessages):?array{$ticketMessages[]=json_decode($body,true,32,JSON_THROW_ON_ERROR);return null;};
$claim=$adaptiveNext($q,'assess');$adaptiveComplete($claim,$adaptiveFacts('assess',true));
$claim=$adaptiveNext($q,'install_updates');$grant=json_decode($claim['payload_json'],true,32,JSON_THROW_ON_ERROR);
check($grant['timeout_seconds']===3600&&$grant['lease_version']===1&&str_contains($grant['command'],$adaptiveDriver['id']),
    'full queue path selects the no-KB driver by exact identity with a renewable long grant');
$installJob=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
$patchBlocked=false;
try{mp_job_insert($p,3,1,'patch_install','{"kbs":["KB123456"]}');}catch(WestyAdaptiveUpdateBusy){$patchBlocked=true;}
check($patchBlocked,'ordinary patch allocation cannot race a queued adaptive update on the same device');
$adaptiveComplete($claim,['schema'=>1,'stage'=>'install_updates','observed_at'=>gmdate('c'),'state'=>'complete','reboot_pending'=>false,
    'results'=>[$adaptiveDriver+['state'=>'installed','download_code'=>2,'install_code'=>2,'hresult'=>0,'reboot_required'=>false]]]);
$claim=$adaptiveNext($q,'recheck_updates');$adaptiveComplete($claim,$adaptiveFacts('recheck_updates'));
foreach([
    ['Get-Service -Name SyntheticService | Select-Object Status','SyntheticService=Stopped; original symptom still present.'],
    ['Restart-Service -Name SyntheticService','SyntheticService restart completed.'],
    ['Get-Service -Name SyntheticService | Select-Object Name,Status','SyntheticService=Running; fresh verification after repair.'],
] as [$script,$output]){
    $propose($script);westy_queue_tick($p);
    $claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];$finishLearning($claim,$output);
}
$sid=(int)queue_item($q)['session_id'];$session=westy_diag_session_get($p,1,$sid);
$plan=westy_adaptive_plan($p,$session,diag_load_agent($p,1,3));
check($plan['reasoning_count']===3&&count($plan['history'])===6,'OS/install/recheck prerequisites preserve all eight adaptive diagnosis steps');
check((int)$p->query('SELECT COUNT(*) FROM westy_repair_attempts')->fetchColumn()===0,'new supported sessions use the shared driver before the legacy recipe selector');
$GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'','explanation'=>'','probe_script'=>null,'done'=>true,
    'report'=>'The driver update completed. The service was still stopped, so it was restarted. A new check returned Running. Original monitoring must verify recovery.']];
westy_queue_tick($p);
check(queue_item($q)['status']==='active'&&westy_workflow_for_session($p,$sid)['remote_state']==='working','updates, repair and a report alone cannot resolve the original alert');
check(count(array_filter($ticketMessages,static fn(array $m):bool=>$m['action']==='progress'&&str_contains($m['summary'],'install_updates')&&str_contains($m['summary'],$adaptiveDriver['id'])))>0,
    'same-ticket progress preserves actual update identity and installation outcome');
$p->exec("UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE id=$sid");
$p->exec("UPDATE jobs SET finished_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id IN (SELECT job_id FROM westy_diag_probes WHERE session_id=$sid)");
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 20 SECOND WHERE id=100");
$p->exec("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES(3,'svc_running:SyntheticService','none',1,UTC_TIMESTAMP()-INTERVAL 10 SECOND)");
westy_queue_tick($p);westy_queue_tick($p);
check(queue_item($q)['status']==='verified','one synthetic shared-flow case reaches accepted fresh original-rule recovery');
$resolved=array_values(array_filter($ticketMessages,static fn(array $m):bool=>$m['action']==='resolve'));
check(count($resolved)===1&&str_contains($resolved[0]['summary'],'SyntheticService')&&str_contains($resolved[0]['summary'],'fresh verification')
    &&$resolved[0]['workflow_key']===westy_workflow_for_session($p,$sid)['id'],'accepted resolution carries useful saved findings to the original ticket');
unset($GLOBALS['queue_handoff_receiver']);

// Competing patch work can win between planning and independent review. No orphan probe or retry install.
$q=$adaptiveBegin();$adaptiveComplete($adaptiveNext($q,'assess'),$adaptiveFacts('assess',true));
$GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['decision'=>'ordinary','reason'=>'Synthetic install approved.']];
$GLOBALS['queue_provider_hook']=static function()use($p):void{
    mp_job_insert($p,3,1,'patch_install','{"kbs":["KB123456"]}');
};
westy_queue_tick($p);
check((int)$p->query('SELECT COUNT(*) FROM westy_diag_probes')->fetchColumn()===1&&westy_diag_session_get($p,1,(int)queue_item($q)['session_id'])['status']==='active',
    'update admission race rolls back the unsent staged probe and preserves the active case');

// A lost install result is retained; a new independent read is allowed only after all active leases end.
$q=$adaptiveBegin();$adaptiveComplete($adaptiveNext($q,'assess'),$adaptiveFacts('assess',true));
$claim=$adaptiveNext($q,'install_updates');$grant=json_decode($claim['payload_json'],true);
$identity=['action_id'=>$grant['action_id'],'fingerprint'=>$claim['fingerprint']];
$system(3,'terminal_start',$identity+['approved'=>false]);
$system(3,'terminal_progress',$identity+['progress'=>$identity+['state'=>'unknown','sequence'=>1,'input_sequence'=>0,'exit_code'=>null,
    'stdout'=>'Synthetic transport lost during driver install.','stderr'=>'','duration_ms'=>50,'truncated'=>false]]);
$oldJob=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
check(!westy_adaptive_unknown_continuation($p,queue_item($q)),'an unexpired update execution lease cannot be treated as historical uncertainty');
$p->exec('UPDATE repair_executions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE job_id='.$oldJob);
$p->prepare('UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE action_id=?')->execute([$identity['action_id']]);
$retained=static fn():array=>[$p->query('SELECT * FROM jobs WHERE id='.$oldJob)->fetch(),$p->query('SELECT * FROM repair_executions WHERE job_id='.$oldJob)->fetch(),$p->query('SELECT * FROM endpoint_shell_actions WHERE job_id='.$oldJob)->fetch()];
$before=$retained();$setStaffGuard('deny');
check(!westy_adaptive_unknown_continuation($p,queue_item($q)),'explicit staff Deny remains effective for interrupted update continuation');
$setStaffGuard(null);$claim=$adaptiveNext($q,'recheck_updates');
check($retained()===$before,'fresh post-interruption assessment preserves every original uncertain execution byte');
$adaptiveComplete($claim,$adaptiveFacts('recheck_updates',true));
$propose('Get-Service -Name SyntheticService | Select-Object Status');westy_queue_tick($p);
check((int)$p->query("SELECT COUNT(*) FROM westy_diag_probes WHERE JSON_UNQUOTE(JSON_EXTRACT(terminal_review_json,'$.stage.name'))='install_updates'")->fetchColumn()===1,
    'still-pending attempted identity is never automatically reinstalled after unknown');

// Staff projections carry measured recommendations and current tenant/customer visibility.
$q=$adaptiveBegin();$win10=$adaptiveFacts('assess');$win10['os']=['name'=>'Windows 10 Pro','build'=>19045,'product_type'=>1];
$win10['update_scan']['state']='not_required';$win10['hardware']['tpm_version']=null;
$adaptiveComplete($adaptiveNext($q,'assess'),$win10);
require_once $root.'/lib/westy_hub.php';require_once $root.'/lib/westy_opportunities_render.php';
$items=mp_westy_hub_opportunities($p,1,['id'=>1,'role'=>'admin'],3);
check(count($items)===1&&$items[0]['kind']==='windows11_upgrade'&&$items[0]['status']==='open'&&$items[0]['ticket_id']>0,
    'staff opportunity identifies the current client/device/case/ticket with open upgrade work');
check(str_contains($items[0]['coverage'],'Unknown')&&in_array('TPM2.0 availability',$items[0]['missing_facts'],true),
    'opportunity preserves missing compatibility and unknown service coverage');
check(mp_westy_hub_opportunities($p,1,['id'=>2,'role'=>'tech'],3)===[]&&mp_westy_hub_opportunities($p,1,['id'=>1,'role'=>'admin'],3,2)===[],
    'opportunity projection respects case-owner and explicit client filtering');
$p->exec('UPDATE agents SET client_id=2 WHERE id=3');
check(mp_westy_hub_opportunities($p,1,['id'=>1,'role'=>'admin'],3)===[],'reassigned device cannot expose the previous customer case recommendation');
$p->exec('UPDATE agents SET client_id=1 WHERE id=3');
if(!function_exists('e')){function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}}
$items[0]['device_name']='<script>unsafe</script>';ob_start();mp_westy_opportunities_render($items);$html=ob_get_clean();
check(!str_contains($html,'<script>unsafe')&&str_contains($html,'Still needed:')&&str_contains($html,'Next step:')&&str_contains($html,'Saved case'),
    'staff recommendation rendering escapes endpoint text and presents evidence, uncertainty and follow-through');

// Automatic rollout admits only the actual shared-driver capability and current runtime.
require_once $root.'/lib/westy_automatic_queue.php';
$resetV2();$setStaffGuard(null);$p->exec("UPDATE alerts SET status='resolved' WHERE id<>100");
$p->exec("UPDATE agents SET agent_version='1.25.2' WHERE id=3");
check(westy_automatic_queue_start($p)===null&&(int)$p->query('SELECT COUNT(*) FROM westy_alert_queues')->fetchColumn()===0,
    'new automatic intake cannot send old Windows agents into legacy repair instead of the shared driver');
$resetCursor=static function()use($p):void{$state=westy_intake_state($p);westy_intake_update($p,$state['revision'],0,false);};
$resetCursor();$p->exec("UPDATE agents SET agent_version='1.26.24' WHERE id=3");$p->exec('DELETE FROM endpoint_shell_presence WHERE agent_id=3');
check(westy_automatic_queue_start($p)===null,'version inventory alone is not current SYSTEM runtime presence');
$resetCursor();$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]);
$automatic=westy_automatic_queue_start($p);
check($automatic!==null&&westy_queue_is_automatic($p,$automatic['id']),'supported present native runtime enters the existing automatic queue');
$p->exec("UPDATE agents SET agent_version='1.25.2' WHERE id=3");westy_queue_tick($p);westy_queue_tick($p);
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0&&queue_item($automatic)['reason']==='terminal_offline',
    'runtime capability loss after intake parks the existing case without legacy dispatch');
$p->exec("UPDATE agents SET agent_version='1.26.24' WHERE id=3");$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]);
$claim=$adaptiveNext($automatic,'assess');$grant=json_decode($claim['payload_json'],true);
$p->exec("UPDATE agents SET agent_version='1.26.6' WHERE id=3");
check(denied(fn()=>$system(3,'terminal_start',['action_id'=>$grant['action_id'],'fingerprint'=>$claim['fingerprint'],'approved'=>false])),
    'queued staged grant cannot execute after a downgrade below its renewable protocol floor');
$p->exec('DELETE FROM westy_automatic_queue_origins');$p->exec('DELETE FROM westy_automatic_intake');

// Existing accepted storage advice is projected without another endpoint job or contact/status request.
$resetV2();$setStaffGuard(null);$q=queue_start_one();
$propose('Get-Volume -DriveLetter E | Select-Object Size,SizeRemaining');westy_queue_tick($p);
$finishLearning($system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'],'E: has 1 GB free of 120 GB.');
$hardwareJob=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
$p->exec("ALTER TABLE agents ADD agent_uid VARCHAR(36) DEFAULT '77777777-7777-4777-8777-777777777777',ADD target_version VARCHAR(32) NULL,ADD update_held INT DEFAULT 0");
mp_test_execute_sql_file($p,mp_test_migration('2026-11-04_westy_hardware_outcomes.sql'));
$sid=(int)queue_item($q)['session_id'];$workflow=westy_workflow_for_session($p,$sid);
$p->prepare('UPDATE westy_alert_workflows SET tenant_slug=?,ticket_url=? WHERE id=?')->execute(['8west','https://safeharbor.8westit.com/ticket.php?id='.(int)$workflow['ticket_id'],$workflow['id']]);
[$workflow,$device]=mp_hw_lineage($p,$workflow['id'],false);
$issue=westy_workflow_uuid();$finding=westy_workflow_uuid();$binding=mp_hw_binding($workflow,$device);
$record=['schema'=>'milepost-hardware-evidence-v1','workflow_key'=>$workflow['id'],'device_binding_key'=>$binding,
    'constraint_code'=>'storage_capacity','decision_revision'=>1,'decision_code'=>'component_upgrade','decision_basis'=>'owner_preserve_data',
    'decision_reason'=>'Owner requires the retained files; assess larger compatible storage.','decided_by'=>1,
    'measurement'=>['measured_at'=>gmdate('c'),'facts'=>['drive'=>'E:','total_bytes'=>120000000000,'free_bytes'=>1000000000]]];
$evidence=json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
$p->prepare("INSERT INTO westy_hardware_issues(issue_key,tenant_id,workflow_id,constraint_code,decision_revision,decision_code,decision_basis,decision_reason,decision_sha256,decided_by,created_at,updated_at)
    VALUES(?,1,?,'storage_capacity',1,'component_upgrade','owner_preserve_data',?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$issue,$workflow['id'],$record['decision_reason'],hash('sha256','synthetic retained owner decision')]);
$p->prepare("INSERT INTO westy_hardware_findings(finding_key,tenant_id,workflow_id,issue_key,decision_revision,device_binding_key,evidence_sha256,source_job_id,evidence_json,pending_payload,receipt_json,delivery_state,created_at)
    VALUES(?,1,?,?,1,?,?,?,?,?,'{}','accepted',UTC_TIMESTAMP())")
    ->execute([$finding,$workflow['id'],$issue,$binding,hash('sha256',$evidence),$hardwareJob,$evidence,'{}']);
$hardwareBefore=$p->query('SELECT * FROM westy_hardware_findings')->fetchAll();$jobsBefore=$p->query('SELECT * FROM jobs ORDER BY id')->fetchAll();
$items=mp_westy_hub_opportunities($p,1,['id'=>1,'role'=>'admin'],3);
$hardwareItems=array_values(array_filter($items,static fn(array $i):bool=>$i['kind']==='storage_capacity'));
check(count($hardwareItems)===1&&$hardwareItems[0]['status']==='open'&&str_contains(implode(' ',$hardwareItems[0]['facts']),'1.0 GB free of 120.0 GB'),
    'existing accepted owner storage-upgrade evidence becomes a staff opportunity without a new v3 inspection');
check(!westy_adaptive_has_stages($p,$sid),'historical recommendation does not require the new staged route');
check($hardwareBefore===$p->query('SELECT * FROM westy_hardware_findings')->fetchAll()&&$jobsBefore===$p->query('SELECT * FROM jobs ORDER BY id')->fetchAll()
    &&(int)$p->query('SELECT COUNT(*) FROM westy_hardware_deliveries')->fetchColumn()===0,
    'staff reads preserve accepted hardware history and never contact the endpoint, ticket delivery or client');
$p->exec("UPDATE agents SET agent_uid='88888888-8888-4888-8888-888888888888' WHERE id=3");
check(mp_westy_hardware_opportunities($p,1,['id'=>1,'role'=>'admin'],3)===[],'a replaced device identity cannot inherit the old accepted hardware finding');
