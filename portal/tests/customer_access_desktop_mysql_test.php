<?php
/** Real native capability and service boundaries after membership revocation. */
declare(strict_types=1);
require __DIR__.'/desktop_sessions_mysql_test.php';
$sql=file_get_contents(__DIR__.'/../db/migrations/2026-10-06_customer_subject_access.sql');
if(!preg_match('/CREATE TABLE customer_subject_access \([\s\S]*?\) ENGINE=InnoDB;/',$sql,$match))throw new RuntimeException('Missing real grant schema');
$p->exec($match[0]);
$reference=str_repeat('a',32);
$p->prepare("INSERT INTO customer_subject_access(reference,tenant_id,client_id,customer_id,issuer_subject,identity_tenant_slug,identity_role,customer_role,status,changed_by_user_id,reason) VALUES(?,1,10,?,'t10u12','8west','owner','client_owner','active',1,'Synthetic desktop permission')")
    ->execute([$reference,$uuid(10)]);
dx_feed();
$scope=['provider_slug'=>'8west','customer_id'=>$uuid(10),'identity_tenant_slug'=>'alpha','subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner',
    'access'=>['reference'=>$reference,'generation'=>1,'identity_tenant_slug'=>'8west','identity_role'=>'owner']];
$pair=desktop_pair($p,['id'=>1,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001','logon_sid'=>'S-1-5-5-1-2','windows_session'=>1,'companion_version'=>'0.1.0']);
$input=['session_id'=>$pair['pairing_id']];
$bound=desktop_service_dispatch($p,['action'=>'bind','scope'=>$scope,'input'=>$input]);
dx_check($bound['session_id']===$pair['pairing_id'],'explicit membership pairs the real native capability');
$legacy=$scope;unset($legacy['access']);
dx_check(!desktop_actor_matches($scope,$legacy),'legacy scope cannot acquire a membership pairing');
$p->exec("UPDATE customer_subject_access SET generation=2,status='revoked'");
dx_check(dx_denied(fn()=>desktop_native_dispatch($p,$pair['native_capability'],['contract'=>MP_DESKTOP_CONTRACT,'pairing_id'=>$pair['pairing_id'],'operation'=>'poll','data'=>[]])),'native poll rechecks grant revocation');
$p->exec("UPDATE customer_subject_access SET generation=3,status='active'");
$new=$scope;$new['access']['generation']=3;
dx_check(!desktop_actor_matches($scope,$new),'new generation cannot take over an existing desktop task');
dx_check(dx_denied(fn()=>desktop_service_dispatch($p,['action'=>'bind','scope'=>$new,'input'=>$input])),'old pairing cannot be rebound after regrant');
echo "PASS membership native delivery, actor matching and pairing revocation\n";
