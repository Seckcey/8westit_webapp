<?php
/** Membership generations do not replace exact commercial/execution consent. */
declare(strict_types=1);
require __DIR__.'/customer_security_orders_mysql_test.php';
require __DIR__.'/customer_access_fixture.php';
require $root.'/lib/customer_access_operator.php';
ca_install($p);order_feed();tenant_bind(1);
$p->exec("UPDATE users SET role='admin',is_active=1 WHERE id=1");
$customer='99999999-9999-4999-8999-999999999999';
$p->prepare("INSERT INTO clients(id,tenant_id,suite_customer_id,name,notes) VALUES(9,1,?,'Membership customer','')")->execute([$customer]);
$p->prepare("INSERT INTO managed_customer_identity_bindings VALUES(1,?,'member-customer')")->execute([$customer]);
$request=['action'=>'grant','provider_slug'=>'8west','customer_id'=>$customer,'subject'=>'t10u12','session_version'=>'1.1',
    'identity_tenant_slug'=>'8west','identity_role'=>'owner','customer_role'=>'client_owner','actor_user_id'=>1,'reason'=>'Synthetic security permission.'];
$grant=ca_change($p,$request);
$s=['tenant_id'=>1,'client_id'=>9,'provider_slug'=>'8west','customer_id'=>$customer,'identity_tenant_slug'=>'member-customer',
    'subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner','access'=>ca_access($grant,$request)];
$remote->billing=true;$remote->service='active';$remote->after=null;
$device=order_device();
$p->prepare('UPDATE agents SET client_id=9 WHERE id=?')->execute([$device['id']]);
$review=recovery_review($device);
$row=mp_cso_get($p,$s,$review['reference']);
check(mp_ca_receipt_scope($row)['access']===$s['access'],'security review pins membership generation');
check(mp_cso_order_scope($row)['identity_tenant_slug']==='member-customer','commercial service retains exact established business identity');
check(denied(fn()=>$p->prepare('UPDATE customer_security_orders SET customer_access_json=NULL WHERE id=?')->execute([$row['id']])),'security receipt cannot lose its membership context');
$approval=['reference'=>$row['reference'],'approval_fingerprint'=>$review['approval_fingerprint']];
$calls=count($remote->calls);ca_change($p,$request,'revoke');
check(denied(fn()=>mp_cso_accept($p,$s,$approval,$transport)) && count($remote->calls)===$calls,'revoked membership cannot accept commercial approval or contact provider');
$next=ca_change($p,$request);$s['access']=ca_access($next,$request);
check(denied(fn()=>mp_cso_accept($p,$s,$approval,$transport)),'regrant cannot reuse old exact security consent');
check(!mp_cso_projection($row,$s,time())['can_approve'],'old approval card is inactive for new membership generation');
$freshDevice=order_device();$remote->expires=gmdate('Y-m-d\TH:i:s\Z',time()+4);
$p->prepare('UPDATE agents SET client_id=9 WHERE id=?')->execute([$freshDevice['id']]);
$fresh=recovery_review($freshDevice);recovery_approve($fresh);unset($remote->expires);
$accepted=mp_cso_get($p,$s,$fresh['reference']);
check($accepted['state']==='accepted' && mp_ca_receipt_scope($accepted)['access']['generation']===3,'fresh explicit security approval works with current membership');
sleep(max(0,strtotime($accepted['expires_at'].' UTC')-time()+1));
$commercialCalls=recovery_calls('coastmark:accept');
ca_change($p,$request,'revoke');$next=ca_change($p,$request);$s['access']=ca_access($next,$request);
$recovery=recovery_review($freshDevice);
$renewed=mp_cso_get($p,$s,$recovery['reference']);
check(mp_ca_receipt_scope($renewed)['access']['generation']===5 && $renewed['commercial_reference']===$accepted['commercial_reference'],'explicit recovery creates new permission context for the original order');
recovery_approve($recovery);
check(recovery_calls('coastmark:accept')===$commercialCalls,'membership renewal does not repurchase security or bypass consent');
$calls=count($remote->calls);ca_change($p,$request,'revoke');
check(denied(fn()=>mp_csi_install($p,$s,['reference'=>$renewed['reference'],'approval_fingerprint'=>$recovery['approval_fingerprint']],$transport)) && count($remote->calls)===$calls,'revoked membership cannot install previously approved security');
echo "PASS membership security approval, revoke/regrant, exact recovery and commercial idempotency\n";
