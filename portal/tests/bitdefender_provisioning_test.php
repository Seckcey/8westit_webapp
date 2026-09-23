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
echo "BITDEFENDER PROVISIONING TESTS PASSED: $n checks\n";
