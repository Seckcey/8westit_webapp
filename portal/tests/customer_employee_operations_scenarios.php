<?php
/** Appended after the unchanged owner/history tests; actual agent polling, no device execution. */
declare(strict_types=1);
// Other migration suites reuse the owner suite as a pre-employee schema fixture.
// Exercise the new migration only in this suite's direct entry point; never
// change the historical prerequisite schema handed to those existing suites.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== realpath(__DIR__.'/customer_device_operations_mysql_test.php')) return;
$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-10-09_customer_device_access.sql'));
$employeeScope=array_replace($scope,['subject'=>'t10u999','role'=>'client_staff']);
$employeeFeed=json_encode(['generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),'count'=>0,'revoked'=>[],
    'authorization_count'=>2,'authorizations'=>[['sub'=>$scope['subject'],'session_version'=>'1.1'],['sub'=>$employeeScope['subject'],'session_version'=>'1.1']]],JSON_THROW_ON_ERROR);
check(suite_revocation_write_cache($root.'/feed.json',time(),$employeeFeed,hash_hmac('sha256',$employeeFeed,str_repeat('f',64))),'employee fixture has current signed authority');
// This independent scenario has its own rate window; only synthetic timestamps move.
$p->exec('UPDATE customer_device_operations SET created_at=created_at-INTERVAL 2 HOUR,expires_at=expires_at-INTERVAL 2 HOUR');
$employeeDevice=co_device(); tenant_bind(1);
$employeeInput=['device_reference'=>$employeeDevice['reference'],'request_key'=>bin2hex(random_bytes(16))];
// Staff use every computer of their own company, with no per-device invite (Frank, 2026-11-15).
$started=mp_co_start($p,$config,$employeeScope,$employeeInput,'health',time());
$employeeBound=mp_cp_binding($p,$config,$employeeScope);tenant_bind(1);
$employeeOperation=mp_co_get($p,$employeeBound,$started['reference']);
check($started['state']==='queued'&&$employeeOperation['issuer_subject']==='t10u999'&&$employeeOperation['issuer_role']==='client_staff','staff without an invite queue under their own subject and role');
$delivered=co_poll($employeeDevice['token']);
check(($delivered['job']['id']??null)==$employeeOperation['job_id'],'actual agent poll delivers a staff diagnostic with no invite');
co_result($employeeDevice,(int)$employeeOperation['job_id']);
tenant_bind(1);mp_co_reconcile_one($p,(int)$employeeOperation['id'],time());
check(mp_co_get($p,$employeeBound,$started['reference'])['state']==='completed','staff diagnostic preserves normal recorded-result reconciliation');
// An invite issued and then revoked does not take a staff member's own-company computer away.
$link=mp_da_dispatch($p,$config,$scope,'device_access_create',$employeeInput,time());
$employeeGrant=mp_da_dispatch($p,$config,$employeeScope,'device_access_redeem',['token'=>$link['token'],'display_name'=>'Synthetic employee'],time());
mp_da_dispatch($p,$config,$scope,'device_access_revoke',['reference'=>$employeeGrant['reference']],time());
tenant_bind(1);
$queued=mp_co_start($p,$config,$employeeScope,array_replace($employeeInput,['request_key'=>bin2hex(random_bytes(16))]),'health',time());
check($queued['state']==='queued','a revoked invite does not stop staff using their own company computer');
// A viewer still cannot run anything on a computer, invited or not.
$viewerScope=array_replace($employeeScope,['role'=>'client_viewer']);
check(denied(static fn()=>mp_co_start($p,$config,$viewerScope,array_replace($employeeInput,['request_key'=>bin2hex(random_bytes(16))]),'health',time())),'a viewer cannot queue diagnostics');
