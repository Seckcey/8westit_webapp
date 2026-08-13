<?php
/** Hermetic tests for the protected SNMPv3 pilot input and runtime gates. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent=realpath(sys_get_temp_dir());$prefix='mp-snmp-provision-';
if($tmpParent===false)exit(2);$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;$rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);};
register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))exit(2);
$portal=dirname(__DIR__);
foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php','snmp_provisioning.php']as$file)if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))exit(2);
if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn [];\n")===false)exit(2);
if(!function_exists('mb_internal_encoding')){function mb_internal_encoding($encoding=null){return true;}function mb_substr($s,$start,$len=null,$enc=null){return substr((string)$s,(int)$start,$len===null?null:(int)$len);}}
require_once $root.'/portal/lib/snmp_provisioning.php';

$pass=0;$fail=0;function snmp_prov_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}
$good=[
 'tenant_id'=>'1','client_id'=>'1','client_name'=>'RPM','site_name'=>'9647 Prospect Dr.',
 'agent_id'=>'10','agent_hostname'=>'RPM-DC1','cidr'=>'192.168.0.1/32','username'=>'milepost_ro',
 'credential_label'=>'RPM UDM Pro SNMPv3','profile_name'=>'RPM UDM Pro compatibility pilot',
];
$spec=snmp_provisioning_spec_sanitize($good);
snmp_prov_t('exact RPM pilot input is canonical',is_array($spec)&&$spec['cidr']==='192.168.0.1/32'&&$spec['protocol_version']==='v3'&&$spec['security_level']==='auth_priv'&&$spec['auth_protocol']==='sha1'&&$spec['privacy_protocol']==='aes128');
$wide=$good;$wide['cidr']='192.168.0.0/24';snmp_prov_t('anything wider than one host is refused',snmp_provisioning_spec_sanitize($wide)===null);
$public=$good;$public['cidr']='8.8.8.8/32';snmp_prov_t('public target is refused',snmp_provisioning_spec_sanitize($public)===null);
$v1Name=$good;$v1Name['username']="bad\nname";snmp_prov_t('control characters in identity metadata are refused',snmp_provisioning_spec_sanitize($v1Name)===null);

$key=base64_encode(str_repeat('K',32));
$off=['discovery_enabled'=>false,'polling_enabled'=>false,'allow_v2c'=>false,'credential_master_key_b64'=>$key];
snmp_prov_t('all stored runtime gates off with a dedicated key is accepted',!empty(snmp_provisioning_runtime_preflight($off)['ok']));
foreach(['discovery_enabled','polling_enabled','allow_v2c']as$gate){$latent=$off;$latent[$gate]=true;snmp_prov_t("stored $gate true is refused even if another gate masks it",empty(snmp_provisioning_runtime_preflight($latent)['ok']));}
$noKey=$off;$noKey['credential_master_key_b64']='';snmp_prov_t('missing credential key is refused',empty(snmp_provisioning_runtime_preflight($noKey)['ok']));

$cli=(string)file_get_contents($portal.'/cron/snmp_pilot_provision.php');
snmp_prov_t('CLI requires a real TTY and disables terminal echo',str_contains($cli,'stream_isatty(STDIN)')&&str_contains($cli,"stty -echo"));
snmp_prov_t('CLI has no secret argv or environment option',!str_contains($cli,'--password')&&!str_contains($cli,'getenv('));
snmp_prov_t('apply confirmation is exact and named',str_contains($cli,MP_SNMP_PROVISION_CONFIRMATION));

echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
