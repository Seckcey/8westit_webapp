<?php
/** Real queue/driver/review bindings/SYSTEM transport. Provider and endpoint output are synthetic. */
declare(strict_types=1);
require __DIR__.'/endpoint_shell_alert_mysql_test.php';
$p->exec(file_get_contents(__DIR__.'/../db/migrations/endpoint_terminal_v2.sql'));
$system=static fn(int $agent,string $op,array $data=[]):array=>endpoint_terminal_agent($p,['tenant_id'=>1,'id'=>$agent],['contract'=>ENDPOINT_TERMINAL_CONTRACT,'operation'=>$op,'data'=>$data]);
$resetV2=static function()use($p,$system):void{
    foreach($p->query('SELECT payload_id FROM endpoint_shell_actions')->fetchAll(PDO::FETCH_COLUMN) as $id)try{desktop_transient_forget($id);}catch(Throwable){}
    $p->exec('DELETE FROM endpoint_shell_actions');$p->exec('DELETE FROM endpoint_shell_preferences');queue_reset();alert_feed();
    $p->exec("UPDATE agents SET agent_version='1.26.6' WHERE id IN (1,3)");
    $p->exec("UPDATE desktop_interactive_sessions SET state='revoked'");
    $p->exec('DELETE FROM endpoint_shell_presence');
    $p->exec('DELETE FROM westy_tenant_policies');
    $policy=westy_policy_defaults();$policy['screen_read']=false;$policy['computer_use']=false;
    $p->prepare('INSERT INTO westy_tenant_policies(tenant_id,revision,capabilities_json,updated_by,updated_at) VALUES(1,1,?,1,UTC_TIMESTAMP())')->execute([json_encode($policy)]);
    $system(1,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]);$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false]);
};
$propose=static function(string $script,string $decision='ordinary',?callable $duringReview=null):void{
    $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'Check the actual alert evidence','explanation'=>'Inspect or repair the synthetic task target','probe_script'=>$script,'done'=>false,'report'=>null]];
    // The real driver makes two distinct provider calls: proposal then independent review.
    $GLOBALS['queue_provider_hook']=static function()use($decision,$duringReview):void{
        $GLOBALS['queue_provider_hook']=static function()use($decision,$duringReview):void{
            if($duringReview)$duringReview();
            $GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['decision'=>$decision,'reason'=>$decision==='ordinary'?'Ordinary action within the assigned synthetic task.':'This exact action interrupts the named service.']];
        };
    };
};
$finish=static function(int $agent,array $claim,int $exit=0)use($system):void{
    $identity=['action_id'=>json_decode($claim['payload_json'],true)['action_id'],'fingerprint'=>$claim['fingerprint']];
    $system($agent,'terminal_start',$identity+['approved'=>false]);
    $system($agent,'terminal_progress',$identity+['progress'=>$identity+['state'=>'completed','sequence'=>1,'input_sequence'=>0,'exit_code'=>$exit,'stdout'=>'actual synthetic endpoint result','stderr'=>'','duration_ms'=>10,'truncated'=>false]]);
};
$resetV2();$q=queue_start_one();$propose("New-Item -ItemType Directory -Path 'C:\\Synthetic\\TaskCache' -Force");westy_queue_tick($p);
$job=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();$row=endpoint_shell_alert_for_job($p,3,$job);
check($job>0&&$row!==null&&$row['mode']==='script','general ordinary alert maintenance creates one v2 action and original job');
check((int)$p->query('SELECT COUNT(*) FROM westy_queue_approvals')->fetchColumn()===0,'ordinary maintenance has no per-command approval');
check((int)$p->query("SELECT COUNT(*) FROM desktop_interactive_sessions WHERE state<>'revoked'")->fetchColumn()===0&&!westy_policy_allows($p,'screen_read'),'unattended SYSTEM work needs neither companion login nor screen permission');
$meta=endpoint_terminal_metadata($row);check($meta['execution_context']==='system'&&$meta['authority_kind']==='staff','staff command is bound to the service context');
$p->beginTransaction();check(!repair_execution_claim($p,$job,3),'generic delivery cannot take the v2 native job');$p->commit();
$claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
check(!$claim['approval_required'],'ordinary staff action runs without Session 0 approval');
check(!isset($system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal']),'lost staff claim response never redelivers');
$finish(3,$claim);$actual=$p->query('SELECT * FROM jobs WHERE id='.$job)->fetch();
check($actual['status']==='done'&&(int)$actual['exit_code']===0&&str_contains($actual['output'],'actual synthetic'),'v2 completion settles the original job from endpoint evidence');
$GLOBALS['queue_provider_reply']=['ok'=>true,'data'=>['hypothesis'=>'','explanation'=>'','probe_script'=>null,'done'=>true,'report'=>'Changes completed. Fresh monitoring must verify recovery.']];westy_queue_tick($p);
check(queue_item($q)['status']==='active','v2 command success and model report alone never close an alert');
$sid=(int)queue_item($q)['session_id'];
$p->exec("UPDATE westy_diag_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE id=$sid");
$p->exec("UPDATE jobs SET finished_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=$job");
$p->exec("UPDATE alerts SET status='resolved',resolved_at=UTC_TIMESTAMP()-INTERVAL 20 SECOND WHERE id=100");
$p->exec("INSERT INTO alert_state(agent_id,rule_key,breach_level,last_val,last_eval_at) VALUES(3,'disk_free_gb:E:','none',10,UTC_TIMESTAMP()-INTERVAL 1 HOUR)");
westy_queue_tick($p);check(queue_item($q)['status']==='active','stale monitoring cannot verify a v2 repair');
$p->exec("UPDATE alert_state SET last_eval_at=UTC_TIMESTAMP()-INTERVAL 10 SECOND WHERE rule_key='disk_free_gb:E:'");westy_queue_tick($p);
check(queue_item($q)['status']==='verified','fresh original-device monitoring verifies v2 repair through the existing workflow');
check((int)$p->query("SELECT COUNT(*) FROM desktop_interactive_events WHERE event='terminal_started' AND origin_channel='alert'")->fetchColumn()>0,'central audit identifies the staff runtime action');

// One device waits; the next alert on that same device remains fenced while another device progresses.
$resetV2();$q=westy_queue_start($p,1,[100,103,1],westy_workflow_uuid());westy_queue_tick($p);
$propose('Restart-Service -Name Spooler','approval');westy_queue_tick($p);$first=queue_item($q);
$approval=$p->query("SELECT * FROM westy_queue_approvals WHERE status='pending'")->fetch();westy_queue_tick($p);
check(westy_queue_get($p,$q['id'])['active_item_id']===null&&westy_queue_device_fenced($p,3),'parked approval releases scheduling pointer but retains device fence');
check(!westy_queue_session_can_dispatch($p,(int)$first['session_id']),'parked item cannot dispatch without reselection');
westy_queue_tick($p);$items=westy_queue_snapshot($p,westy_queue_get($p,$q['id']))['items'];
check(array_column($items,'status')===['active','pending','active']&&(int)westy_queue_get($p,$q['id'])['active_item_id']===(int)$items[2]['id'],'different device starts while same-device successor remains pending');
$propose("Write-Output 'second device evidence'");westy_queue_tick($p);
$secondJob=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
check($secondJob>0&&(int)$p->query('SELECT agent_id FROM jobs WHERE id='.$secondJob)->fetchColumn()===1,'ordinary diagnostics continue on the independent device');
westy_queue_decide($p,$q['id'],1,'admin',(int)$approval['id'],$approval['script_sha256'],true);
check((int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id=3')->fetchColumn()===0,'approving a parked device does not dispatch around current execution ownership');
check(denied(fn()=>westy_queue_decide($other,$q['id'],2,'admin',(int)$approval['id'],$approval['script_sha256'],true)),'competing repeated approval cannot consume the same action');
$finish(1,$system(1,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal']);
westy_queue_control($p,$q['id'],1,'admin','skip',(int)$items[2]['id']);westy_queue_tick($p);
$remote='working'; // The fixture has one remote-state variable; the first device's ticket remains Westy-owned.
westy_queue_tick($p);
$firstJob=(int)$p->query('SELECT id FROM jobs WHERE agent_id=3')->fetchColumn();
check($firstJob>0&&(int)westy_queue_get($p,$q['id'])['active_item_id']===(int)$first['id'],'approved held item is selected under queue lock before job creation');
$approvedClaim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
check(!$approvedClaim['approval_required'],'exact staff approval is bound to runtime fingerprint without a Session 0 prompt');$finish(3,$approvedClaim);
check((int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id=3')->fetchColumn()===1,'parked approval produces exactly one original job');

// Multiple cards survive parking; Stop settles every waiting item, not just the selected one.
$resetV2();$q=westy_queue_start($p,1,[100,1],westy_workflow_uuid());westy_queue_tick($p);
$propose('Restart-Service -Name Spooler','approval');westy_queue_tick($p);westy_queue_tick($p);westy_queue_tick($p);
$propose('Restart-Service -Name OtherSyntheticService','approval');westy_queue_tick($p);westy_queue_tick($p);
$snapshot=westy_queue_snapshot($p,westy_queue_get($p,$q['id']));
check(count($snapshot['approvals'])===2&&$snapshot['queue']['active_item_id']===null,'all parked approvals remain visible with independent item and script bindings');
westy_queue_tick($p);check(westy_queue_get($p,$q['id'])['status']==='running'&&westy_queue_active($p)!==null,'only parked work cannot be mistaken for a completed queue');
westy_queue_control($p,$q['id'],1,'admin','pause');
foreach($snapshot['approvals'] as $a)check(denied(fn()=>westy_queue_decide($p,$q['id'],1,'admin',(int)$a['id'],$a['script_sha256'],true)),'global Pause revokes each parked approval');
westy_queue_control($p,$q['id'],1,'admin','stop');
for($n=0;$n<6;$n++)westy_queue_tick($p);
check(westy_queue_get($p,$q['id'])['status']==='stopped'&&(int)$p->query("SELECT COUNT(*) FROM westy_alert_queue_items WHERE status IN ('active','draining')")->fetchColumn()===0,'global Stop drains every parked item and releases only settled queue');
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,'Stop cannot execute any parked approval');

foreach(['policy','script','staff','device','generation'] as $change){
    $resetV2();$q=queue_start_one();$propose("Write-Output 'current state'");westy_queue_tick($p);
    $row=$p->query('SELECT * FROM endpoint_shell_actions ORDER BY created_at DESC LIMIT 1')->fetch();
    $claim=$system(3,'terminal_poll',['runtime'=>ENDPOINT_TERMINAL_RUNTIME,'tty_supported'=>false])['terminal'];
    if($change==='policy')$p->exec('UPDATE westy_tenant_policies SET revision=revision+1');
    if($change==='script')$p->exec("UPDATE westy_diag_probes SET script=CONCAT(script,'; changed')");
    if($change==='staff')$p->exec('UPDATE users SET is_active=0 WHERE id=1');
    if($change==='device')$p->exec('UPDATE agents SET client_id=2 WHERE id=3');
    if($change==='generation')$p->exec('UPDATE endpoint_shell_actions SET execution_generation=execution_generation+1');
    check(denied(fn()=>$system(3,'terminal_start',['action_id'=>$row['action_id'],'fingerprint'=>$claim['fingerprint'],'approved'=>false])),"$change drift refuses queued staff action before execution");
}

$resetV2();$q=queue_start_one();$propose("Write-Output 'review race'",'ordinary',static fn()=>westy_queue_control($other,$q['id'],2,'admin','stop'));westy_queue_tick($p);
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0&&(int)$p->query('SELECT COUNT(*) FROM westy_diag_probes')->fetchColumn()===0,'Stop from a second connection during independent review wins without execution');

$resetV2();$q=westy_queue_start($p,1,[100,1],westy_workflow_uuid());westy_queue_tick($p);
$p->exec('DELETE FROM endpoint_shell_presence WHERE agent_id=3');westy_queue_tick($p);westy_queue_tick($p);
check(queue_item($q)['reason']==='terminal_offline'&&(int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id=3')->fetchColumn()===0,'missing SYSTEM runtime parks upgraded device without generic fallback');
check((int)$p->query("SELECT COUNT(*) FROM westy_alert_queue_items WHERE agent_id=1 AND status='active'")->fetchColumn()===1,'offline runtime does not starve independent device');

// Exercise the real generic HTTP poll with a native-only command ahead of inventory.
$resetV2();$q=queue_start_one();$propose("Write-Output 'native only'");westy_queue_tick($p);
$nativeJob=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
$p->exec("ALTER TABLE agents ADD auth_token_hash CHAR(64) NULL");$token=str_repeat('7',64);
$p->prepare("UPDATE agents SET auth_token_hash=?,capabilities_json='[\"powershell_jobs\",\"winget_scan\"]' WHERE id=3")->execute([hash('sha256',$token)]);
$p->exec("INSERT INTO jobs(agent_id,job_type,payload) VALUES(3,'winget_scan','{}')");$inventoryJob=(int)$p->lastInsertId();
mkdir($root.'/public/api',0700,true);copy(__DIR__.'/../public/api/jobs.php',$root.'/public/api/jobs.php');
$GLOBALS['CONFIG']['force_https']=false;file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
$poll=proc_open([PHP_BINARY,__DIR__.'/run_page.php',$root.'/public/api/jobs.php',base64_encode(json_encode(['method'=>'GET','auth'=>$token]))],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
fclose($pipes[0]);$raw=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($poll);
check($exit===0&&$err==='','real generic poll executes without bootstrap failures');$polled=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
check(($polled['job']['id']??null)===$inventoryJob,'generic inventory is not starved by an offline native-only command: '.$raw);
check($p->query('SELECT status FROM jobs WHERE id='.$nativeJob)->fetchColumn()==='queued'&&$p->query('SELECT delivered_at FROM repair_executions WHERE job_id='.$nativeJob)->fetchColumn()===null,'skipped native route remains untouched and undelivered');

echo "PASS $pass alert SYSTEM v2 assertions\n";
