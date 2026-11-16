<?php
/** Signed bridge, operator audit, queued delivery, enrollment and rollback boundaries. */
declare(strict_types=1);
require __DIR__.'/customer_device_operations_mysql_test.php';
require __DIR__.'/customer_access_fixture.php';
require $root.'/lib/customer_access_operator.php';
$before=(int)$p->query('SELECT COUNT(*) FROM customer_device_operations')->fetchColumn();
ca_install($p);
check((int)$p->query('SELECT COUNT(*) FROM customer_subject_access')->fetchColumn()===0,'migration grants no customer access');
check((int)$p->query('SELECT COUNT(*) FROM customer_device_operations WHERE customer_access_json IS NULL')->fetchColumn()===$before,'migration preserves all legacy receipts without inferred membership');
co_feed();tenant_bind(1);
$p->exec("UPDATE users SET role='admin',is_active=1 WHERE id=1");
$scope=['provider_slug'=>'8west','customer_id'=>$customer,'identity_tenant_slug'=>'alpha','subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner'];
$request=['action'=>'grant','provider_slug'=>'8west','customer_id'=>$customer,'subject'=>'t10u12','session_version'=>'1.1',
    'identity_tenant_slug'=>'8west','identity_role'=>'owner','customer_role'=>'client_owner','actor_user_id'=>1,'reason'=>'Synthetic independent customer permission.'];
$actor=['subject'=>'t10u12','session_version'=>'1.1','identity_tenant_slug'=>'8west','role'=>'owner'];
$config=mp_cp_config(cfg('customer_portal'));
// MSP staff act for every linked client of their own provider (Frank, 2026-11-15): computed, never stored.
$implicit=mp_ca_list($p,$config,$actor)['items'];
check(count($implicit)===1 && $implicit[0]['customer_id']===$customer && $implicit[0]['role']==='client_admin'
    && $implicit[0]['access']['reference']===mp_ca_auto_reference(1,$customer,'t10u12','8west','owner')
    && $implicit[0]['access']['generation']===1
    && (int)$p->query('SELECT COUNT(*) FROM customer_subject_access')->fetchColumn()===0,
    'a provider owner automatically acts as client_admin for a linked client, with no stored grant');
tenant_unbind();tenant_bind(2);
$plan=mp_ca_plan($p,$request);
check(tenant_bound()===2 && $plan['tenant_id']===1,'operator plan uses the verified provider and preserves unrelated ambient scope');
check((int)$p->query('SELECT COUNT(*) FROM customer_subject_access')->fetchColumn()===0,'operator plan is read only');
$grant=mp_ca_apply($p,$request,$plan['sha256']);
check(tenant_bound()===2,'operator apply restores the original tenant scope');
tenant_unbind();tenant_bind(1);
check(denied(fn()=>mp_ca_apply($p,$request,$plan['sha256'])),'reviewed plan cannot replay after its generation changes');
check((int)$p->query('SELECT COUNT(*) FROM customer_subject_access_events')->fetchColumn()===1,'grant records one immutable actor audit');
check(denied(fn()=>$p->exec("UPDATE customer_subject_access SET status='revoked'")),'membership cannot change without generation advance');
check(denied(fn()=>$p->exec('DELETE FROM customer_subject_access_events')),'grant audit cannot be deleted');
tenant_unbind();tenant_bind(2);
$choices=mp_ca_list($p,$config,$actor)['items'];
check(tenant_bound()===2,'explicit discovery does not inherit or overwrite an unrelated ambient tenant');
tenant_unbind();tenant_bind(1);
check(count($choices)===1 && $choices[0]['role']==='client_owner' && $choices[0]['access']['identity_role']==='owner','separate effective role preserves signed owner role');
check(!isset($choices[0]['client_id']) && $choices[0]['customer_id']===$customer,'discovery returns UUID without application-local IDs');
$scope['access']=ca_access($grant,$request);$s=['tenant_id'=>1,'client_id'=>1]+$scope;
foreach(['reference'=>str_repeat('0',32),'generation'=>2,'identity_tenant_slug'=>'other','identity_role'=>'admin'] as $field=>$value){
    $bad=$scope;$bad['access'][$field]=$value;
    check(denied(fn()=>mp_cp_binding($p,$config,$bad)),'altered '.$field.' cannot borrow permission');
}
$bad=$scope;$bad['subject']='t10u13';check(denied(fn()=>mp_cp_binding($p,$config,$bad)),'different employee cannot borrow membership');
$body=json_encode(['action'=>'access_list','scope'=>$actor,'input'=>[]]);
check(mp_cp_request($body)['scope']===$actor,'closed access discovery request accepts server identity');
$bad=$actor;$bad['client_id']=1;
check(denied(fn()=>mp_cp_request(json_encode(['action'=>'access_list','scope'=>$bad,'input'=>[]]))),'caller-selected local ID rejected');
$device=co_device();$operation=co_start_health($device);
check(mp_ca_receipt_scope($operation)['access']===$scope['access'],'queued diagnostic pins original membership generation');
check(str_starts_with($operation['identity_tenant_slug'],'@access:'),'old code cannot resolve a membership receipt as a customer binding');
check(mp_co_scope($operation)['identity_tenant_slug']==='alpha','current code reconstructs the exact customer binding');
$stripped=$operation;$stripped['customer_access_json']=null;
check(denied(fn()=>mp_co_scope($stripped)),'missing receipt metadata fails closed');
check(denied(fn()=>$p->prepare('UPDATE customer_device_operations SET customer_access_json=NULL WHERE id=?')->execute([$operation['id']])),'database preserves original receipt permission');
$GLOBALS['CONFIG']['installer_delivery']=['mode'=>'immutable','require_authenticode'=>true];
$GLOBALS['CONFIG']['app_secret']=str_repeat('a',64);
$enrollmentInput=['request_key'=>bin2hex(random_bytes(16)),'platform'=>'windows'];
$enrollment=mp_cp_enrollment_create($p,$config,$scope,$enrollmentInput,time());
$key=$p->query('SELECT * FROM enrollment_keys ORDER BY id DESC LIMIT 1')->fetch();
check(mp_cp_enrollment_guard($p,$key,time()),'current membership authorizes its enrollment link');
$accessLegacy=getenv('MILEPOST_TEST_ACCESS_LEGACY_PORTAL');
if(!$accessLegacy||!is_file($accessLegacy.'/lib/customer_portal.php'))throw new RuntimeException('Pinned pre-membership runtime required');
$rollback=$root.'/access-rollback';mkdir($rollback.'/config',0700,true);mkdir($rollback.'/public/api',0700,true);
foreach(['lib','resources'] as $directory){
    $source=$accessLegacy.'/'.$directory;mkdir($rollback.'/'.$directory,0700,true);
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST) as $file){
        $target=$rollback.'/'.$directory.'/'.substr($file->getPathname(),strlen($source)+1);
        $file->isDir()?mkdir($target,0700,true):copy($file->getPathname(),$target);
    }
}
file_put_contents($rollback.'/config/config.php','<?php return '.var_export($GLOBALS['CONFIG'],true).';');
copy($accessLegacy.'/public/api/jobs.php',$rollback.'/public/api/jobs.php');
$process=proc_open([PHP_BINARY,__DIR__.'/customer_access_rollback_probe.php',$rollback,(string)$key['id'],json_encode($scope)],
    [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
check(proc_close($process)===0 && $err==='' && json_decode($out,true)===['enrollment'=>false,'scope'=>false],'actual prior release refuses membership installer and native scope during rollback');
$rollbackDevice=co_device();$rollbackOperation=co_start_health($rollbackDevice);
check((co_poll($rollbackDevice['token'],$rollback)['job']??null)===null,'actual pre-membership agent polling cannot deliver membership-backed job');
ca_change($p,$request,'revoke');
check(mp_ca_list($p,$config,$actor)['items']===[],'revoked permission disappears without selecting another customer');
check(denied(fn()=>mp_cp_binding($p,$config,$scope)),'already open portal scope loses authorization');
check(!mp_cp_enrollment_guard($p,$key,time()),'revocation immediately disables previously issued installer link');
check((co_poll($device['token'])['job']??null)===null,'real agent polling refuses queued job after customer membership revocation');
$regrant=ca_change($p,$request);$newScope=$scope;$newScope['access']=ca_access($regrant,$request);
check($regrant['generation']===3 && !mp_ca_same_receipt($operation,$newScope),'regrant cannot revive old diagnostic approval');
check(!mp_cp_enrollment_guard($p,$key,time()),'regrant cannot revive an old enrollment link');
check(mp_cp_enrollments($p,['tenant_id'=>1,'client_id'=>1]+$newScope,time())[0]['state']==='revoked','revoked enrollment card cannot look ready after regrant');
check(denied(fn()=>mp_cp_enrollment_create($p,$config,$newScope,$enrollmentInput,time())),'reused old request cannot acquire the new grant');
check(denied(fn()=>mp_cp_enrollment_action($p,$config,$newScope,'enrollment_download',$enrollment['reference'],time())),'old installer download remains refused after regrant');
check(mp_cp_binding($p,$config,array_diff_key($scope,['access'=>true]))['client_id']===1,'existing customer identity path retains its original behavior');
$newScope['role']='client_staff';
check(denied(fn()=>mp_cp_binding($p,$config,$newScope)),'effective role cannot be changed by the caller');
co_feed(false);check(denied(fn()=>mp_ca_list($p,$config,$actor)),'ID revocation still overrides customer membership');
co_feed();
$request['identity_role']='readonly';$request['customer_role']='client_viewer';
$employee=ca_change($p,$request);$actor['role']='readonly';
check(mp_ca_list($p,$config,$actor)['items'][0]['role']==='client_viewer','ledger supports employee identities without owner or email hardcoding');
echo "PASS explicit customer access migration, actor audit, durable job revocation, enrollment and rollback boundaries\n";
