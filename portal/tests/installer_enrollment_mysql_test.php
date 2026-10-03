<?php
/** Real ownership checks plus the actual ticket-authenticated POST route. Synthetic data only. */
declare(strict_types=1);
define('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP',true);
require __DIR__.'/customer_portal_mysql_test.php';
require $root.'/lib/installer_enrollment.php';
copy(__DIR__.'/../public/installer_enrollment.php',$root.'/public/installer_enrollment.php');
copy(__DIR__.'/../public/installer_manifest.php',$root.'/public/installer_manifest.php');
mkdir($root.'/installers',0700);
copy(__DIR__.'/../../agent/signing/signing-manifest.json',$root.'/installers/signing-manifest.json');
$fakeMsi='SYNTHETIC-TEST-ONLY-NOT-AN-INSTALLER';$records=[];
foreach(['lite','full'] as $variant){
 file_put_contents($root.'/installers/agent-template-'.$variant.'.msi',$fakeMsi);
 $records[]=['variant'=>$variant,'filename'=>'agent-template-'.$variant.'.msi','sizeBytes'=>strlen($fakeMsi),'sha256'=>hash('sha256',$fakeMsi),
  'signature'=>['status'=>'Valid','signerSubject'=>'CN=Synthetic test','thumbprint'=>str_repeat('A',40),'digestAlgorithm'=>'SHA256','timestamp'=>null]];
}
file_put_contents($root.'/installers/immutable-artifact-evidence.json',json_encode(['kind'=>'milepost-immutable-artifact-evidence','schemaVersion'=>'1.0.0','artifacts'=>$records]));
$config['installer_delivery']['allowed_thumbprints']=[str_repeat('A',40)];
file_put_contents($root.'/config/config.php','<?php return '.var_export($config,true).';');
$grant=mp_cp_enrollment_create($p,$cfg,$scope,['request_key'=>str_repeat('1',32),'platform'=>'windows'],$now);
$key=$p->query('SELECT * FROM enrollment_keys')->fetch();$keyId=(int)$key['id'];
$fresh=['phase'=>'preflight','agent_uid'=>'','auth_token'=>'','proof'=>''];
$baseline=mp_ie_check($p,$keyId,$fresh,$now);
cp_check($baseline['state']==='fresh','empty identity admits fresh setup');
cp_check(!str_contains($baseline['proof'],$key['key_value']),'proof excludes enrollment key');
$verify=$fresh;$verify['phase']='verify';$verify['proof']=$baseline['proof'];
cp_check(mp_ie_check($p,$keyId,$verify,$now)['state']==='pending','MSI completion without identity is not enrollment');
foreach(['bad-json','[]',str_repeat('x',4097),json_encode($fresh+['client_id'=>11])] as $body){cp_check(cp_denied(static fn()=>mp_ie_request($body)),'malformed or expanded contract refused');}
$tampered=$verify;$tampered['proof'].='x';cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$tampered,$now)),'proof tampering refused');
$token=str_repeat('a',64);$uid=$uuid(201);
$p->prepare("INSERT INTO agents(tenant_id,client_id,agent_uid,auth_token_hash,hostname,os_name,last_seen_at) VALUES(1,11,?,?,'Prior customer laptop','Windows 11',?)")->execute([$uid,hash('sha256',$token),gmdate('Y-m-d H:i:s',$now-5)]);
$existing=['phase'=>'preflight','agent_uid'=>$uid,'auth_token'=>$token,'proof'=>''];
$before=$p->query('SELECT * FROM agents')->fetchAll();
cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$existing,$now)),'valid foreign-customer credentials cannot authorize this setup');
cp_check($p->query('SELECT * FROM agents')->fetchAll()===$before,'foreign identity and history unchanged');
$p->exec('UPDATE agents SET client_id=10');
$same=mp_ie_check($p,$keyId,$existing,$now);cp_check($same['state']==='existing','same-customer reinstall preserves existing identity');
$sameVerify=$existing;$sameVerify['phase']='verify';$sameVerify['proof']=$same['proof'];
cp_check(mp_ie_check($p,$keyId,$sameVerify,$now)['state']==='pending','old heartbeat cannot prove reinstall connection');
$p->prepare('UPDATE agents SET last_seen_at=?')->execute([gmdate('Y-m-d H:i:s',$now+1)]);
cp_check(mp_ie_check($p,$keyId,$sameVerify,$now+2)['state']==='connected_existing','fresh heartbeat verifies retained same-customer identity');
cp_check((int)$p->query('SELECT use_count FROM enrollment_keys')->fetchColumn()===0&&$p->query('SELECT consumed_at FROM customer_portal_enrollments')->fetchColumn()===null,'same-customer reinstall does not invent key consumption');
cp_check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE action='enrollment_receipt'")->fetchColumn()===0,'read-only verification never fabricates enrollment receipt');
$bad=$sameVerify;$bad['auth_token']=str_repeat('b',64);cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$bad,$now+2)),'stale or substituted credential refused');
$p->exec('UPDATE agents SET client_id=11');cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$sameVerify,$now+2)),'customer move between preflight and verification refused');$p->exec('UPDATE agents SET client_id=10');
$p->exec('UPDATE agents SET is_archived=1');cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$sameVerify,$now+2)),'archived identity refused');$p->exec('UPDATE agents SET is_archived=0');
cp_feed($root,[]);cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$sameVerify,$now+2)),'issuer revocation invalidates saved proof');cp_feed($root);
$p->exec("UPDATE managed_customer_identity_bindings SET identity_tenant_slug='changed' WHERE tenant_id=1 AND suite_customer_id='".$uuid(10)."'");cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$sameVerify,$now+2)),'current customer binding rechecked');$p->exec("UPDATE managed_customer_identity_bindings SET identity_tenant_slug='alpha' WHERE tenant_id=1 AND suite_customer_id='".$uuid(10)."'");
$enrolled=cp_enroll($root,$key['key_value'],$uuid(202));cp_check(($enrolled['ok']??false)===true,'canonical fresh enrollment succeeds');
$newVerify=['phase'=>'verify','agent_uid'=>$uuid(202),'auth_token'=>$enrolled['token'],'proof'=>$baseline['proof']];
cp_check(mp_ie_check($p,$keyId,$newVerify,time())['state']==='pending','enrollment timestamp alone is not a later check-in');
$receiptAt=(int)strtotime($p->query("SELECT created_at FROM audit_log WHERE action='enrollment_receipt'")->fetchColumn().' UTC');
$seen=max($receiptAt,$now)+1;$p->prepare('UPDATE agents SET last_seen_at=? WHERE agent_uid=?')->execute([gmdate('Y-m-d H:i:s',$seen),$uuid(202)]);
cp_check(mp_ie_check($p,$keyId,$newVerify,$seen+1)['state']==='connected_new','consumed exact grant plus receipt and later heartbeat verifies fresh enrollment');
cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$fresh,$seen+1)),'consumed grant cannot start another install');
$wrong=$newVerify;$wrong['agent_uid']=$uid;$wrong['auth_token']=$token;cp_check(mp_ie_check($p,$keyId,$wrong,$seen+1)['state']==='pending','another same-customer agent cannot borrow fresh receipt');
cp_check(cp_denied(static fn()=>mp_ie_check($p,$keyId,$sameVerify,$seen+1)),'consumed grant cannot verify unrelated retained identity');
$grant2=mp_cp_enrollment_create($p,$cfg,$scope,['request_key'=>str_repeat('2',32),'platform'=>'windows'],time());$key2=(int)$p->query('SELECT MAX(id) FROM enrollment_keys')->fetchColumn();
cp_check(cp_denied(static fn()=>mp_ie_check($p,$key2,$verify,$seen+1)),'proof cannot cross enrollment tickets');
// Exercise actual HTTP input/header parsing. Test force_https=false applies only to this loopback fixture.
$listener=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);$address=stream_socket_get_name($listener,false);fclose($listener);
$process=proc_open([PHP_BINARY,'-S',$address,'-t',$root.'/public'],[0=>['pipe','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$pipes);fclose($pipes[0]);
try{
 for($i=0;$i<50;$i++){$sock=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);if($sock){fclose($sock);break;}usleep(20000);}
 $call=static function(array $request,?string $ticket,string $method='POST',string $query='',string $route='installer_enrollment.php')use($address):array{
  $headers="Content-Type: application/json\r\n".($ticket!==null?'Authorization: Milepost-Install '.$ticket:'');
  $context=stream_context_create(['http'=>['method'=>$method,'header'=>$headers,'content'=>json_encode($request),'ignore_errors'=>true,'timeout'=>5,'follow_location'=>0]]);
  $out=file_get_contents('http://'.$address.'/'.$route.$query,false,$context);preg_match('~HTTP/\S+ ([0-9]+)~',$http_response_header[0]??'',$m);
  return [(int)($m[1]??0),json_decode($out,true,16,JSON_THROW_ON_ERROR),$http_response_header];
 };
 $ticket=id_make_install_ticket(id_derive_subkey($config['app_secret']),$key2,3600,time());
 [$status,$manifestReply]=$call([],$ticket,'GET','','installer_manifest.php');
 cp_check($status===200&&($manifestReply['customer_enrollment_verification']??null)===true,'actual customer manifest requires ownership verification through tenant boundary');
 $p->prepare('INSERT INTO enrollment_keys(client_id,key_value) VALUES(10,?)')->execute([str_repeat('9',64)]);$staffId=(int)$p->lastInsertId();
 $staffTicket=id_make_install_ticket(id_derive_subkey($config['app_secret']),$staffId,3600,time());
 [$status,$staffManifest]=$call([],$staffTicket,'GET','','installer_manifest.php');
 cp_check($status===200&&!array_key_exists('customer_enrollment_verification',$staffManifest),'actual technician manifest retains established flow');
 [$status,$reply,$headers]=$call($fresh,$ticket);cp_check($status===200&&$reply['state']==='fresh','real HTTP valid ticket preflight');
 cp_check(str_contains(strtolower(implode('\n',$headers)),'no-store'),'HTTP verification cannot be cached');
 cp_check($call($fresh,null)[0]===401,'missing header ticket refuses');cp_check($call($fresh,null,'POST','?ticket='.urlencode($ticket))[0]===401,'query ticket refuses');
 cp_check($call($fresh,$ticket,'GET')[0]===405,'GET refuses');
 cp_check($call($existing,$ticket)[1]['state']==='existing','real HTTP exact retained identity verified');
 $foreign=$existing;$foreign['auth_token']=str_repeat('c',64);[$status,$reply]=$call($foreign,$ticket);cp_check($status===409&&$reply===['ok'=>false,'reason'=>'existing_identity'],'invalid identity returns only generic help code');
 mp_cp_enrollment_action($p,$cfg,$scope,'enrollment_revoke',$grant2['reference'],time());cp_check($call($fresh,$ticket)[0]===401,'revoked grant invalidates captured HTTP ticket');
}finally{proc_terminate($process);proc_close($process);}
echo 'PASS installer ownership and enrollment evidence: '.$checks." checks\n";
