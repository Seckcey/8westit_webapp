<?php
/** Pure tests for credential delivery and untrusted SNMP report normalization. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$tmpParent=realpath(sys_get_temp_dir());if($tmpParent===false)exit(2);$prefix='mp-snmp-polling-';$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;$rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);};
register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))exit(2);$portal=dirname(__DIR__);
foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php']as$file)if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))exit(2);
if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn [];\n")===false)exit(2);
if(!function_exists('mb_internal_encoding')){function mb_internal_encoding($encoding=null){return true;}function mb_substr($s,$start,$len=null,$enc=null){return substr((string)$s,(int)$start,$len===null?null:(int)$len);}}
require_once $root.'/portal/lib/snmp_polling.php';
$pass=0;$fail=0;
function snmp_poll_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}

$agent=['os_name'=>'Microsoft Windows 11','agent_version'=>'1.17.0','capabilities_json'=>'["snmp_collector"]'];
snmp_poll_t('signed collector floor accepts 1.17.0',snmp_polling_agent_supported($agent));
$agent['agent_version']='1.16.9';snmp_poll_t('pre-collector build is refused',!snmp_polling_agent_supported($agent));
$agent['agent_version']='garbage';snmp_poll_t('malformed version is refused',!snmp_polling_agent_supported($agent));
$agent['agent_version']='1.17.0';$agent['capabilities_json']='[]';snmp_poll_t('version without advertised capability is refused',!snmp_polling_agent_supported($agent));

$key=base64_encode(str_repeat("K",32));
snmp_poll_t('dedicated 32-byte master key is accepted',snmp_polling_master_secret(['credential_master_key_b64'=>$key])===str_repeat('K',32));
snmp_poll_t('missing and wrong-sized keys fail closed',snmp_polling_master_secret([])===null&&snmp_polling_master_secret(['credential_master_key_b64'=>base64_encode('short')])===null);

$bearer=str_repeat('b',43);$expires='2026-08-13 13:00:00';$plain='{"protocol":"v3","auth_secret":"auth1234"}';
$env=snmp_polling_envelope_seal($plain,$bearer,7,3,$expires);
snmp_poll_t('credential envelope round trips in exact lease context',snmp_polling_envelope_open($env,$bearer,7,3)===$plain);
snmp_poll_t('wrong profile and generation cannot unwrap',snmp_polling_envelope_open($env,$bearer,8,3)===null&&snmp_polling_envelope_open($env,$bearer,7,4)===null);
snmp_poll_t('wrong bearer cannot unwrap',snmp_polling_envelope_open($env,str_repeat('x',43),7,3)===null);
$tampered=$env;$tampered['ciphertext']=substr($tampered['ciphertext'],0,-1).($tampered['ciphertext'][-1]==='A'?'B':'A');
snmp_poll_t('ciphertext tamper fails authentication',snmp_polling_envelope_open($tampered,$bearer,7,3)===null);

$v3row=['protocol_version'=>'v3','security_level'=>'auth_priv','username'=>'poller','auth_protocol'=>'sha256','privacy_protocol'=>'aes128'];
$payload=snmp_polling_credential_payload($v3row,'{"auth_secret":"auth1234","privacy_secret":"priv1234"}',false);
snmp_poll_t('v3 credential payload is exact and canonical',is_array($payload)&&$payload['protocol']==='v3'&&$payload['auth_secret']==='auth1234'&&$payload['privacy_secret']==='priv1234');
$v2row=['protocol_version'=>'v2c','security_level'=>'community','username'=>'','auth_protocol'=>'none','privacy_protocol'=>'none'];
snmp_poll_t('v2c delivery requires the independent exception',snmp_polling_credential_payload($v2row,'{"community":"community-value"}',false)===null&&snmp_polling_credential_payload($v2row,'{"community":"community-value"}',true)!==null);

$cidrs=['10.0.0.0/24'];$base=['run_id'=>1,'profile_id'=>7,'generation'=>3,'lease_token'=>str_repeat('A',43),
    'status'=>'completed','failure_code'=>'','hosts_attempted'=>2,'hosts_reachable'=>1,'devices_identified'=>1,'is_truncated'=>false,
    'devices'=>[['ip'=>'10.0.0.5','engine_id'=>'80001F8880AABBCCDDEE','chassis_id'=>'','base_mac'=>'001122334455','serial_number'=>'',
        'sys_object_id'=>'1.3.6.1.4.1.9','sys_name'=>' switch-1 ','sys_description'=>'IOS','vendor'=>'','model'=>'']]];
$report=snmp_polling_report_sanitize($base,11,$cidrs);
snmp_poll_t('bounded in-profile report canonicalizes durable identity',is_array($report)&&$report['devices_identified']===1&&$report['devices'][0]['identity_source']==='engine_id'&&$report['devices'][0]['base_mac']==='00:11:22:33:44:55');
$provisional=$base;$provisional['devices'][0]['engine_id']='';$provisional['devices'][0]['base_mac']='';
$provisionalReport=snmp_polling_report_sanitize($provisional,11,$cidrs);
snmp_poll_t('identity falls back to the profile-bound private address',is_array($provisionalReport)&&$provisionalReport['devices'][0]['identity_source']==='provisional_ip');
$outside=$base;$outside['devices'][0]['ip']='10.1.0.5';snmp_poll_t('out-of-profile address is refused',snmp_polling_report_sanitize($outside,11,$cidrs)===null);
$dishonest=$base;$dishonest['hosts_reachable']=0;snmp_poll_t('dishonest counters are refused',snmp_polling_report_sanitize($dishonest,11,$cidrs)===null);
$failed=$base;$failed['status']='failed';$failed['failure_code']='collector_error';$failed['devices']=[];$failed['hosts_attempted']=0;$failed['hosts_reachable']=0;$failed['devices_identified']=0;
snmp_poll_t('closed failure vocabulary admits an empty failed run',snmp_polling_report_sanitize($failed,11,$cidrs)!==null);
$diagnostic=$failed;$diagnostic['failure_code']='timeout';$diagnostic['hosts_attempted']=1;
snmp_poll_t('fixed timeout diagnostic admits one attempted zero-response target',snmp_polling_report_sanitize($diagnostic,11,$cidrs)!==null);
$diagnostic['failure_code']='auth_report_rejected';
snmp_poll_t('fixed authentication report rejection is accepted without detail',snmp_polling_report_sanitize($diagnostic,11,$cidrs)!==null);
$diagnostic['failure_code']='transport_error';
snmp_poll_t('fixed transport diagnostic is accepted without detail',snmp_polling_report_sanitize($diagnostic,11,$cidrs)!==null);
$diagnostic['failure_code']='protocol_error';
snmp_poll_t('fixed protocol diagnostic is accepted without detail',snmp_polling_report_sanitize($diagnostic,11,$cidrs)!==null);
$diagnostic['error_detail']='credential-like fixture';
snmp_poll_t('extra diagnostic text or packet fields are refused',snmp_polling_report_sanitize($diagnostic,11,$cidrs)===null);
unset($diagnostic['error_detail']);$diagnostic['hosts_reachable']=1;
snmp_poll_t('a diagnostic failure cannot claim a reachable host',snmp_polling_report_sanitize($diagnostic,11,$cidrs)===null);
$failed['failure_code']='secret text';snmp_poll_t('invented failure detail is refused',snmp_polling_report_sanitize($failed,11,$cidrs)===null);
$badPartial=$base;$badPartial['status']='partial';$badPartial['failure_code']='deadline';
snmp_poll_t('partial status requires an honest truncation marker',snmp_polling_report_sanitize($badPartial,11,$cidrs)===null);
snmp_poll_t('public and malformed addresses are never in scope',!snmp_polling_ip_in_cidrs('8.8.8.8',$cidrs)&&!snmp_polling_ip_in_cidrs('garbage',$cidrs));

echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
