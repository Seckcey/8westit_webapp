<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../lib/bitdefender_provisioning.php';
$n=0;
function provision_check(bool $ok,string $name): void {global $n;$n++;if(!$ok)throw new RuntimeException($name);}
$raw=['enabled'=>true,'base_url'=>'https://gateway.example.test','key_id'=>'reader','hmac_secret'=>str_repeat('r',32),'tenant_slugs'=>['tenant-a'],
 'customer_companies_enabled'=>true,'customer_tenant_slugs'=>['tenant-a'],'customer_provisioning_enabled'=>true,'customer_provisioning_key_id'=>'creator','customer_provisioning_hmac_secret'=>str_repeat('p',32)];
$config=mp_bd_provision_config($raw);
provision_check($config!==null && $config['can_mutate']===false,'narrow write identity');
$bad=$raw;$bad['customer_provisioning_enabled']=false;provision_check(mp_bd_provision_config($bad)===null,'default off');
$bad=$raw;$bad['customer_provisioning_hmac_secret']=$raw['hmac_secret'];provision_check(mp_bd_provision_config($bad)===null,'reader key cannot become writer');
$admin=['id'=>7,'role'=>'admin'];
$input=['kind'=>'company','name'=>'New Client','protection_model'=>'mspSecurePlus','confirmation'=>'CREATE BITDEFENDER CLIENT'];
$payload=mp_bd_provision_payload($input,$admin);
provision_check($payload!==null && $payload['actor']['role']==='admin','company payload');
provision_check(mp_bd_provision_payload($input,['id'=>7,'role'=>'tech'])===null,'tech denied');
$bad=$input;$bad['confirmation']='yes';provision_check(mp_bd_provision_payload($bad,$admin)===null,'exact confirmation');
$bad=$input;$bad['protection_model']='unapproved';provision_check(mp_bd_provision_payload($bad,$admin)===null,'closed product vocabulary');
$bad=$input;$bad['name']=['array'];provision_check(mp_bd_provision_payload($bad,$admin)===null,'malformed name rejected');
$package=['kind'=>'package','name'=>'Client Windows','modules'=>['antimalware','edrSensor'],'remove_competitors'=>'1','confirmation'=>'CREATE BITDEFENDER PACKAGE'];
$p=mp_bd_provision_payload($package,$admin);
provision_check($p!==null && count($p['modules'])===8 && $p['modules']['edrSensor']===true && $p['modules']['firewall']===false,'all modules explicit');
provision_check($p['remove_competitors']===true && $p['scan_before_install']===false,'installation choices explicit');
$bad=$package;$bad['modules'][]='uninstallPassword';provision_check(mp_bd_provision_payload($bad,$admin)===null,'unsupported modules rejected');
$bad=$package;$bad['modules']=['edrSensor'];provision_check(mp_bd_provision_payload($bad,$admin)===null,'antimalware required');
$uuid='01234567-89ab-4def-8123-456789abcdef';
$op=['operation_ref'=>'op_'.str_repeat('a',32),'customer_id'=>$uuid,'kind'=>'company','name'=>'New Client','state'=>'created','created_at'=>'2026-09-22T12:00:00Z','updated_at'=>'2026-09-22T12:00:00Z'];
provision_check(mp_bd_provision_operation($op,$uuid)!==null,'operation decoded');
$bad=$op;$bad['external_id']='private';provision_check(mp_bd_provision_operation($bad,$uuid)===null,'provider ids cannot escape');
provision_check(mp_bd_provision_operation($op,'11234567-89ab-4def-8123-456789abcdef')===null,'foreign operation rejected');
$calls=0;
$transport=static function($url,$headers,$timeout,$max,$method,$body)use(&$calls,$op){$calls++;provision_check($method==='POST' && str_ends_with($url,'/company'),'fixed create route');return ['status'=>200,'body'=>json_encode(['operation'=>$op]),'error'=>''];};
$result=mp_security_gateway_request('tenant-a','customer_create',$config,$transport,null,null,$uuid,$payload);
provision_check($result['ok'] && $calls===1,'one signed request');
$reader=mp_security_gateway_config($raw);
provision_check(!mp_security_gateway_request('tenant-a','customer_create',$reader,$transport,null,null,$uuid,$payload)['ok'] && $calls===1,'reader sends no mutation');
provision_check(!mp_security_gateway_request('tenant-b','customer_create',$config,$transport,null,null,$uuid,$payload)['ok'] && $calls===1,'cross tenant sends no request');
$now=time();
$review=['operation_ref'=>'op_'.str_repeat('a',32),'binding'=>['tenant'=>'tenant-a','customer_id'=>$uuid,'company_ref'=>'cmp_'.str_repeat('b',32),'mapping_revision'=>1],
 'package_ref'=>'pkg_'.str_repeat('c',32),'evidence'=>['name'=>'Synthetic Windows','description'=>'','product_type'=>0,'modules'=>array_fill_keys(array_keys(MP_BD_PROVISION_MODULES),false),'remove_competitors'=>true,'scan_before_install'=>false],
 'unknown_modules'=>['edrSensor'],'facts_hash'=>str_repeat('d',64),'reviewed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now+300)];
$review['evidence']['modules']['antimalware']=true;$review['evidence']['modules']['edrSensor']=null;
provision_check(mp_bd_provision_review($review,'tenant-a',$uuid,$review['operation_ref'],$now)!==null,'unreported EDR remains null in bounded review');
foreach (['foreign','raw-id','false-inference','wrong-expiry','missing-enabled'] as $case) {
    $bad=$review;
    if ($case==='foreign') $bad['binding']['tenant']='tenant-b';
    if ($case==='raw-id') $bad['external_id']='PRIVATE_PROVIDER_ID';
    if ($case==='false-inference') $bad['evidence']['modules']['edrSensor']=false;
    if ($case==='wrong-expiry') $bad['expires_at']=gmdate('Y-m-d\TH:i:s\Z',$now+600);
    if ($case==='missing-enabled') $bad['evidence']['modules']['antimalware']=null;
    provision_check(mp_bd_provision_review($bad,'tenant-a',$uuid,$review['operation_ref'],$now)===null,'review rejects '.$case);
}
$owner=['tenant_id'=>1,'tenant_slug'=>'tenant-a','client_id'=>6,'customer_id'=>$uuid,'user_id'=>7,'operation_ref'=>$review['operation_ref']];
$session=['csrf'=>str_repeat('e',64)];$token=mp_bd_provision_review_token($session,$review,$owner,$now);
$post=['csrf'=>$session['csrf'],'client_id'=>'6','kind'=>'package','operation_ref'=>$review['operation_ref'],'review_token'=>$token,'confirmation'=>'LINK EXISTING BITDEFENDER PACKAGE','acknowledge_unknown'=>'1'];
foreach (['expired','tech','other-user','other-client','csrf','no-ack','wrong-token','wrong-confirm','injected-package'] as $case) {
    $s=$session;$p=$post;$o=$owner;$u=$admin;$at=$now;
    if ($case==='expired') $at+=300;
    if ($case==='tech') $u['role']='tech';
    if ($case==='other-user') $u['id']=8;
    if ($case==='other-client') $o['client_id']=7;
    if ($case==='csrf') $p['csrf']='wrong';
    if ($case==='no-ack') unset($p['acknowledge_unknown']);
    if ($case==='wrong-token') $p['review_token']=str_repeat('0',64);
    if ($case==='wrong-confirm') $p['confirmation']='yes';
    if ($case==='injected-package') $p['package_ref']='pkg_'.str_repeat('f',32);
    provision_check(mp_bd_provision_adoption_payload($s,$p,$o,$u,$at)===null,'adoption rejects '.$case);
}
$adopt=mp_bd_provision_adoption_payload($session,$post,$owner,$admin,$now);
provision_check($adopt!==null && $adopt['unknown_modules']===['edrSensor'] && $adopt['package_ref']===$review['package_ref'],'server-owned reviewed facts only');
provision_check(mp_bd_provision_adoption_payload($session,$post,$owner,$admin,$now)===null,'review token is one-use');
$pending=$op;$pending['kind']='package';$pending['object_ref']=$review['package_ref'];$pending['error_code']='package_verification_pending';
provision_check(mp_bd_provision_operation($pending,$uuid)!==null && str_contains(mp_bd_provision_status('created','package_verification_pending'),'pending'),'linked is not verified ready');
foreach (['review','adopt'] as $action) {
    $route='customer_provision_'.$action;$path=mp_security_gateway_route('tenant-a',$route,$uuid.'/'.$review['operation_ref']);
    provision_check($path!==null && str_ends_with($path['path'],'/'.$action),'fixed recovery route');
    provision_check(mp_security_gateway_route('tenant-a',$route,$uuid.'/'.$review['operation_ref'].'/extra')===null,'path injection blocked');
    $before=$calls;
    provision_check(!mp_security_gateway_request('tenant-a',$route,$reader,$transport,null,null,$uuid.'/'.$review['operation_ref'],$adopt)['ok'] && $calls===$before,'reader cannot recover receipt');
}
echo "BITDEFENDER PROVISIONING TESTS PASSED: $n checks\n";
