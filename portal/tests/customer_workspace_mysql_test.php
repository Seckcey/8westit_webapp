<?php
/** Extends the real signed HTTP / polling / lease / rollback suite on disposable MySQL. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
require __DIR__.'/../../tools/deploy/customer_workspace_migration_contract.php';
$workspaceReceipts=[];
$sql=file_get_contents(__DIR__.'/../db/migrations/2026-10-04_customer_workspace_recipes.sql');
check(cw_snapshot($p,$schema)['state']==='ready','workspace requires exact predecessor schema');
check(denied(static fn()=>cw_apply($p,$schema,$sql."\n")),'workspace rejects payload drift');
$before=$p->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll();
$applied=cw_apply($p,$schema,$sql);
check($applied['after']['state']==='applied'&&$before===$p->query('SELECT * FROM customer_device_operations ORDER BY id')->fetchAll(),'atomic constraint expansion preserves every existing receipt');
check(denied(static fn()=>cw_apply($p,$schema,$sql)),'workspace replay refuses without original protected receipt');
$p->exec('ALTER TABLE customer_device_operations DROP CHECK ck_cdo_expiry,ADD CONSTRAINT ck_cdo_expiry CHECK(expires_at>created_at)');
check(cw_snapshot($p,$schema)['state']==='drift','workspace still detects weakened original expiry guard');
$p->exec('ALTER TABLE customer_device_operations DROP CHECK ck_cdo_expiry,ADD CONSTRAINT ck_cdo_expiry CHECK(expires_at>created_at AND TIMESTAMPDIFF(SECOND,created_at,expires_at)<=600)');
check(cw_snapshot($p,$schema)['state']==='applied','exact expiry restored');
copy(__DIR__.'/../resources/customer_system_temp.ps1',$root.'/resources/customer_system_temp.ps1');
// The preceding suite intentionally fills the hourly window. Move only its
// synthetic timestamps together; the new scenarios still enforce production caps.
$p->exec('UPDATE customer_device_operations SET created_at=created_at-INTERVAL 2 HOUR,expires_at=expires_at-INTERVAL 2 HOUR');
$device=co_device();$request=['device_reference'=>$device['reference'],'request_key'=>bin2hex(random_bytes(16))];
check(denied(static fn()=>mp_co_start($p,$config,$scope,$request,'temp_preview',time())),'cleanup remains closed before explicit activation');
$GLOBALS['CONFIG']['customer_portal']['workspace_enabled']=true;$GLOBALS['CONFIG']['customer_portal']['temp_cleanup_enabled']=true;
file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
co_feed();$started=mp_co_start($p,$config,$scope,$request,'temp_preview',time());tenant_bind(1);$previewRow=mp_co_get($p,$s,$started['reference']);
$workspaceReceipts['preview_queued']=$started;
$job=co_poll($device['token'])['job'];check($job['payload']===mp_co_recipe('temp_preview')['script'],'preview reaches actual agent polling as exact read-only recipe');
$preview=['version'=>1,'kind'=>'temp_preview','observed_at'=>gmdate('Y-m-d\TH:i:s\Z'),'cutoff'=>gmdate('Y-m-d\TH:i:s\Z',time()-7*86400),'manifest_sha256'=>str_repeat('a',64),'eligible_files'=>2,'eligible_bytes'=>2048,'bounded'=>false];
check((co_poll($device['token'],null,['job_id'=>$job['id'],'status'=>'done','exit_code'=>0,'output'=>json_encode($preview)])['ok']??false)===true,'preview receipt accepted through actual result endpoint');
tenant_bind(1);mp_co_reconcile_one($p,(int)$previewRow['id'],time());
$items=mp_co_list($p,$s,time(),$device['reference'])['items'];$proposal=$items[0];
$workspaceReceipts['approval']=$proposal;
check($proposal['recipe']==='temp_cleanup'&&$proposal['state']==='awaiting_approval'&&$proposal['preview']==$preview,'completed preview creates one exact human review without cleanup dispatch');
$approval=['reference'=>$proposal['reference'],'approval_fingerprint'=>$proposal['approval_fingerprint']];
$bad=$scope;$bad['subject']='t10u99';check(denied(static fn()=>mp_co_approve($p,$config,$bad,$approval,time())),'another subject cannot approve the exact preview');
$changed=$approval;$changed['approval_fingerprint']=str_repeat('f',64);check(denied(static fn()=>mp_co_approve($p,$config,$scope,$changed,time())),'model-created or changed approval capability refused');
$approved=mp_co_approve($p,$config,$scope,$approval,time());tenant_bind(1);$cleanup=mp_co_get($p,$s,$approved['reference']);
$workspaceReceipts['cleanup_queued']=$approved;
$job=co_poll($device['token'])['job'];check($job['payload']===mp_co_recipe('temp_cleanup',$preview)['script']&&str_contains($job['payload'],$preview['manifest_sha256']),'actual cleanup command is bound to reviewed inventory and cutoff');
mp_co_approve($p,$config,$scope,$approval,time());check(co_poll($device['token'])['job']===null,'repeated approval cannot deliver cleanup twice');
$result=['version'=>1,'kind'=>'temp_cleanup','observed_at'=>gmdate('Y-m-d\TH:i:s\Z'),'manifest_sha256'=>$preview['manifest_sha256'],'deleted_files'=>2,'deleted_bytes'=>2048,'skipped_files'=>0];
co_poll($device['token'],null,['job_id'=>$job['id'],'status'=>'done','exit_code'=>0,'output'=>json_encode($result)]);
tenant_bind(1);mp_co_reconcile_one($p,(int)$cleanup['id'],time());check(mp_co_get($p,$s,$cleanup['reference'])['state']==='verifying','cleanup exit alone does not assert computer recovery');
$workspaceReceipts['verifying']=mp_co_list($p,$s,time(),$device['reference'])['items'][0];
$p->prepare('UPDATE jobs SET finished_at=UTC_TIMESTAMP()-INTERVAL 31 SECOND WHERE id=?')->execute([$job['id']]);
mp_co_reconcile_one($p,(int)$cleanup['id'],time());$verify=co_poll($device['token'])['job'];
check($verify['payload']===mp_co_recipe('temp_verify')['script'],'cleanup schedules only the fixed read-only post-check');
co_result($device,(int)$verify['id'],'running');tenant_bind(1);mp_co_reconcile_one($p,(int)$cleanup['id'],time());
$final=mp_co_list($p,$s,time(),$device['reference'])['items'][0];
check($final['state']==='cleanup_verified'&&$final['result']['deleted_files']===2&&isset($final['result']['health']),'final receipt separates actual deletion count from subsequent health observation');
$workspaceReceipts['completed']=$final;
// Cancellation preserves ambiguity; only the user's explicit Deny enables the fence.
$setGuard=static function(string $guard)use($p,$scope):void{
    $p->prepare('INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,automatic_diagnostics,tool_restrictions_json,updated_at) VALUES(1,1,?,1,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE tool_restrictions_json=VALUES(tool_restrictions_json)')
        ->execute([$scope['subject'],json_encode(endpoint_terminal_restriction_defaults()+['execution_guard'=>$guard])]);
};
$setGuard('deny');
$undelivered=co_device();$waiting=co_start_health($undelivered);
$workspaceReceipts['health_queued']=mp_co_projection($waiting,time(),$scope);
$cancel=mp_co_cancel($p,$config,$scope,['reference'=>$waiting['reference']],time());
$workspaceReceipts['cancel_undelivered']=$cancel;
check($cancel['state']==='cancelled'&&co_poll($undelivered['token'])['job']===null,'unclaimed command is withdrawn before actual agent delivery');
$delivered=co_device();$running=co_start_health($delivered);co_poll($delivered['token']);
$cancel=mp_co_cancel($p,$config,$scope,['reference'=>$running['reference']],time());
$workspaceReceipts['cancel_delivered']=$cancel;
check($cancel['state']==='cancel_requested','delivered work never claims immediate cancellation');
check(denied(static fn()=>co_start_health($delivered)),'saved Deny preserves the fence after delivered cancellation');
$setGuard('allow');$independent=co_start_health($delivered);tenant_bind(1);
check($independent['job_id']!==$running['job_id']&&mp_co_get($p,$s,$running['reference'])['state']==='cancel_requested','Allow admits a distinct request without settling or replaying cancelled delivery');
mp_co_cancel($p,$config,$scope,['reference'=>$independent['reference']],time());$setGuard('deny');
co_result($delivered,(int)$running['job_id']);tenant_bind(1);mp_co_reconcile_one($p,(int)$running['id'],time());
check(mp_co_get($p,$s,$running['reference'])['state']==='needs_help','cancelled generation does not invent completed repair or recovery');
$workspaceReceipts['cancel_result']=mp_co_projection(mp_co_get($p,$s,$running['reference']),time(),$scope);

// A still-unexpired approval cannot use a stale observation, and authority is
// checked again at actual polling after consent has already been recorded.
$makePreview=static function()use($p,$config,$scope,$s,$preview):array{
    $target=co_device();co_feed();
    $receipt=mp_co_start($p,$config,$scope,['device_reference'=>$target['reference'],'request_key'=>bin2hex(random_bytes(16))],'temp_preview',time());
    $work=co_poll($target['token'])['job'];
    $fresh=array_replace($preview,['observed_at'=>gmdate('Y-m-d\TH:i:s\Z')]);
    co_poll($target['token'],null,['job_id'=>$work['id'],'status'=>'done','exit_code'=>0,'output'=>json_encode($fresh)]);
    tenant_bind(1);$row=mp_co_get($p,$s,$receipt['reference']);mp_co_reconcile_one($p,(int)$row['id'],time());
    return [$target,mp_co_list($p,$s,time(),$target['reference'])['items'][0],$row];
};
[$staleTarget,$staleProposal,$staleBasis]=$makePreview();
$staleResult=array_replace($preview,['observed_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-301)]);
$p->prepare('UPDATE customer_device_operations SET result_json=? WHERE id=?')->execute([json_encode($staleResult),$staleBasis['id']]);
$staleApproval=['reference'=>$staleProposal['reference'],'approval_fingerprint'=>$staleProposal['approval_fingerprint']];
check(denied(static fn()=>mp_co_approve($p,$config,$scope,$staleApproval,time())),'five-minute preview expiry refuses cleanup before job creation');
tenant_bind(1);
check(mp_co_list($p,$s,time(),$staleTarget['reference'])['items'][0]['can_approve']===false,'expired preview cannot present a usable approval');
foreach(['flag','revocation'] as $gate){
    [$target,$proposal]=$makePreview();
    $approved=mp_co_approve($p,$config,$scope,['reference'=>$proposal['reference'],'approval_fingerprint'=>$proposal['approval_fingerprint']],time());
    if($gate==='flag'){$GLOBALS['CONFIG']['customer_portal']['temp_cleanup_enabled']=false;file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');}
    else co_feed(false);
    check(co_poll($target['token'])['job']===null,'actual cleanup delivery refuses changed '.$gate.' after approval');
    $GLOBALS['CONFIG']['customer_portal']['temp_cleanup_enabled']=true;file_put_contents($root.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');co_feed();
}
$unknownTarget=co_device();$unknown=co_start_health($unknownTarget);co_poll($unknownTarget['token']);tenant_bind(1);
mp_co_reconcile_one($p,(int)$unknown['id'],time()+601);
$workspaceReceipts['unknown']=mp_co_projection(mp_co_get($p,$s,$unknown['reference']),time()+601,$scope);
check($workspaceReceipts['unknown']['state']==='needs_help'&&denied(static fn()=>co_start_health($unknownTarget)),'unknown delivered work remains fenced even after UI timeout');
$offline=co_device();$p->prepare('UPDATE agents SET last_seen_at=UTC_TIMESTAMP()-INTERVAL 10 MINUTE WHERE id=?')->execute([$offline['id']]);
check(denied(static fn()=>co_start_health($offline)),'offline computer cannot dispatch a customer check');
if($file=getenv('MILEPOST_WORKSPACE_RECEIPTS_FILE'))file_put_contents($file,json_encode(['synthetic_only'=>true,'source'=>'portal/tests/customer_workspace_mysql_test.php','operations'=>$workspaceReceipts],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo "PASS workspace migration, exact cleanup approval, actual dispatch/post-check, and cancellation fences\n";
