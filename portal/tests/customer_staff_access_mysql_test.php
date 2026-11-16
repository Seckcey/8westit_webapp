<?php
/**
 * MSP staff on any client PC (Frank, 2026-11-15): automatic provider-staff access is computed, never
 * stored; it follows the staff role, an explicit grant always wins, every use is audited, and the
 * Companion pairing lookup acts only for the computer's own provider and company.
 */
declare(strict_types=1);
require __DIR__.'/desktop_sessions_mysql_test.php';
$sql=file_get_contents(__DIR__.'/../db/migrations/2026-10-06_customer_subject_access.sql');
if(!preg_match('/CREATE TABLE customer_subject_access \([\s\S]*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;/',$sql,$match))throw new RuntimeException('Missing real grant schema');
$p->exec($match[0]);
$p->exec("CREATE TABLE audit_log(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED NULL,user_id INT UNSIGNED NULL,agent_id INT UNSIGNED NULL,
    action VARCHAR(64) NOT NULL,detail VARCHAR(512) NOT NULL DEFAULT '',ip VARCHAR(45) NOT NULL DEFAULT '',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
dx_feed();tenant_bind(1);
$cfg=mp_cp_config(cfg('customer_portal',[]));
$why=static function(callable $run):?string{try{$run();return null;}catch(DesktopRefused|CustomerPortalRefused $error){return $error->reason;}};
$staff=static fn(string $role,string $subject='t10u13',string $slug='8west')=>['subject'=>$subject,'session_version'=>'1.1','identity_tenant_slug'=>$slug,'role'=>$role];
$list=static function(array $actor)use($p,$cfg):array{$items=mp_ca_list($p,$cfg,$actor)['items'];tenant_bind(1);return $items;};
$byCustomer=static fn(array $items):array=>array_column($items,null,'customer_id');
$audits=static fn(string $action):int=>(int)$p->query("SELECT COUNT(*) FROM audit_log WHERE action='".$action."'")->fetchColumn();
$windowsSession=40;
$fresh=static function()use($p,&$windowsSession):array{
    $p->exec('UPDATE desktop_interactive_sessions SET created_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE');$windowsSession++;
    return desktop_pair($p,['id'=>1,'tenant_id'=>1],['contract'=>MP_DESKTOP_CONTRACT,'windows_sid'=>'S-1-5-21-1-2-3-1001',
        'logon_sid'=>'S-1-5-5-9-'.$windowsSession,'windows_session'=>$windowsSession,'companion_version'=>'0.1.0']);
};
$pairingScope=static function(array $actor,string $id)use($p,$cfg):array{$item=mp_ca_staff_pairing_scope($p,$cfg,$actor,$id)['item'];tenant_bind(1);return $item;};
$withActor=static fn(array $item,array $actor)=>$item+['subject'=>$actor['subject'],'session_version'=>$actor['session_version']];
$svcAs=static fn(array $scope)=>static fn(string $action,array $input)=>desktop_service_dispatch($p,['action'=>$action,'scope'=>$scope,'input'=>$input]);

// Staff of the provider get every linked client of their own provider, with a role from their staff role.
$tech=$staff('tech');
$items=$byCustomer($list($tech));
dx_check(isset($items[$uuid(10)],$items[$uuid(11)]) && !isset($items[$uuid(20)]),'provider staff see every linked client of their own provider only');
dx_check($items[$uuid(10)]['role']==='client_staff' && $items[$uuid(10)]['access']['generation']===1
    && $items[$uuid(10)]['access']['identity_role']==='tech','a technician acts as client_staff');
dx_check($byCustomer($list($staff('admin')))[$uuid(10)]['role']==='client_admin' && $byCustomer($list($staff('owner')))[$uuid(10)]['role']==='client_admin',
    'provider owners and admins act as client_admin');
dx_check($byCustomer($list($staff('readonly')))[$uuid(10)]['role']==='client_viewer' && $byCustomer($list($staff('msp_viewer')))[$uuid(10)]['role']==='client_viewer',
    'read-only staff act as client_viewer');
dx_check((int)$p->query('SELECT COUNT(*) FROM customer_subject_access')->fetchColumn()===0,'automatic access stores no grant row');
dx_check($list($staff('client_owner','t10u12','alpha'))===[],'a customer user gets no automatic access');
dx_check($list($staff('owner','t10u13','other'))===[] || !isset($byCustomer($list($staff('owner','t10u13','other')))[$uuid(10)]),
    'another provider\'s staff get none of this provider\'s clients');

// An explicit grant for the same person and customer wins, whatever its status.
$p->prepare("INSERT INTO customer_subject_access(reference,tenant_id,client_id,customer_id,issuer_subject,identity_tenant_slug,identity_role,customer_role,status,changed_by_user_id,reason)
    VALUES(?,1,11,?,'t10u13','8west','tech','client_viewer','active',1,'Explicit synthetic grant')")->execute([str_repeat('c',32),$uuid(11)]);
$items=$byCustomer($list($tech));
dx_check($items[$uuid(11)]['role']==='client_viewer' && $items[$uuid(11)]['access']['reference']===str_repeat('c',32)
    && $items[$uuid(10)]['role']==='client_staff','the explicit grant is used for its client, automatic access for the rest');
$autoBeta=mp_ca_auto_reference(1,$uuid(11),'t10u13','8west','tech');
$forgedBeta=$withActor(['provider_slug'=>'8west','customer_id'=>$uuid(11),'identity_tenant_slug'=>'beta','role'=>'client_staff',
    'access'=>['reference'=>$autoBeta,'generation'=>1,'identity_tenant_slug'=>'8west','identity_role'=>'tech']],$tech);
dx_check($why(fn()=>mp_cp_binding($p,$cfg,$forgedBeta))==='customer_access_changed','automatic access cannot stand in where an explicit grant exists');
$p->exec("UPDATE customer_subject_access SET status='revoked',generation=2,changed_by_user_id=1,reason='Revoked synthetic grant'");
dx_check(!isset($byCustomer($list($tech))[$uuid(11)]) && $why(fn()=>mp_cp_binding($p,$cfg,$forgedBeta))==='customer_access_changed',
    'a revoked explicit grant still wins: no automatic access returns for that client');

// Every automatic use is rechecked from current facts and audited.
$alpha=$withActor($byCustomer($list($tech))[$uuid(10)],$tech);
$before=$audits('customer_auto_access_used');
tenant_bind(1);mp_cp_binding($p,$cfg,$alpha);mp_cp_binding($p,$cfg,$alpha);tenant_bind(1);
dx_check($audits('customer_auto_access_used')>=1 && $audits('customer_auto_access_used')-$before<=1,'automatic access is audited, once per ten minutes per person and client');
foreach([
    'a changed role'=>['role'=>'client_admin'],
    'a tampered reference'=>['access'=>['reference'=>str_repeat('d',32)]+$alpha['access']],
    'another generation'=>['access'=>['generation'=>2]+$alpha['access']],
    'a staff role the reference was not made for'=>['access'=>['identity_role'=>'admin']+$alpha['access']],
] as $name=>$change)
    dx_check($why(fn()=>mp_cp_binding($p,$cfg,array_replace($alpha,$change)))!==null,'automatic access refuses '.$name);
$p->exec("UPDATE tenants SET status='suspended' WHERE id=1");
dx_check($why(fn()=>mp_cp_binding($p,$cfg,$alpha))!==null,'a suspended provider ends automatic access at once');
$p->exec("UPDATE tenants SET status='active' WHERE id=1");

// Companion: the pairing lookup answers with the computer's own company, then the bind works.
$pair=$fresh();
$auditPairs=$audits('customer_staff_pairing_scope');
$scope=$pairingScope($tech,$pair['pairing_id']);
dx_check($scope['customer_id']===$uuid(10) && $scope['role']==='client_staff' && $audits('customer_staff_pairing_scope')===$auditPairs+1,
    'staff get the access of the computer\'s own company for this pairing, audited');
$bound=$svcAs($withActor($scope,$tech))('bind',['session_id'=>$pair['pairing_id']]);
$row=$p->query("SELECT client_id,actor_scope_json FROM desktop_interactive_sessions WHERE session_id='".$pair['pairing_id']."'")->fetch();
$actorScope=json_decode((string)$row['actor_scope_json'],true);
dx_check($bound['state']==='paired' && (int)$row['client_id']===10 && $actorScope['subject']==='t10u13' && $actorScope['access']['identity_tenant_slug']==='8west',
    'the staff member binds; the session belongs to the computer\'s company and records the staff identity');
dx_check($why(fn()=>$pairingScope($tech,$pair['pairing_id']))==='session_unavailable','a used pairing gives no access');
$viewerPair=$fresh();$readonly=$staff('readonly');
$viewerScope=$withActor($pairingScope($readonly,$viewerPair['pairing_id']),$readonly);
$viewerSvc=$svcAs($viewerScope);
dx_check($viewerSvc('bind',['session_id'=>$viewerPair['pairing_id']])['state']==='paired'
    && $why(fn()=>$viewerSvc('start',array_replace($start,['session_id'=>$viewerPair['pairing_id'],'request_key'=>bin2hex(random_bytes(16))])))==='read_only',
    'read-only staff sign in and chat, but cannot act on the computer');
$other=$fresh();
dx_check($why(fn()=>$pairingScope($staff('client_owner','t10u12','alpha'),$other['pairing_id']))==='customer_access_unavailable','a customer user cannot use the staff pairing lookup');
dx_check($why(fn()=>$pairingScope($staff('owner','t10u13','other'),$other['pairing_id']))==='session_unavailable','another provider\'s staff cannot reach this provider\'s pairing');
dx_check($why(fn()=>$pairingScope($staff('client_staff'),$other['pairing_id']))==='customer_access_unavailable','a non-staff role in the provider tenant gets nothing');
$p->exec('UPDATE agents SET isolated=1 WHERE id=1');
dx_check($why(fn()=>$pairingScope($tech,$other['pairing_id']))==='session_unavailable','an isolated computer gives no access');
$p->exec('UPDATE agents SET isolated=0,is_archived=1 WHERE id=1');
dx_check($why(fn()=>$pairingScope($tech,$other['pairing_id']))==='session_unavailable','an archived computer gives no access');
$p->exec('UPDATE agents SET is_archived=0 WHERE id=1');
dx_feed(['t10u12'=>'1.1','t10u13'=>'2.1']);
dx_check($why(fn()=>$pairingScope($tech,$other['pairing_id']))!==null,'a revoked staff session gets nothing');
dx_feed();
dx_check(!str_contains(implode(' ',$p->query('SELECT detail FROM audit_log')->fetchAll(PDO::FETCH_COLUMN)),$other['pairing_id']),'the audit never stores a pairing id');
echo "PASS $checks provider staff automatic access assertions\n";
