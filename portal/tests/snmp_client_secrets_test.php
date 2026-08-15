<?php
/** DB-free contract tests for client-scoped SNMPv3 secrets and one-target diagnostics. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$tmpParent=realpath(sys_get_temp_dir());if($tmpParent===false)exit(2);$prefix='mp-snmp-client-secrets-';$root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string$dir)use($tmpParent,$prefix):void{if($dir===''||is_link($dir))return;$real=realpath($dir);if($real===false)return;$rn=str_replace('\\','/',$real);$pn=str_replace('\\','/',$tmpParent);if(strpos($rn,$pn.'/')!==0||strncmp(basename($rn),$prefix,strlen($prefix))!==0)return;$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as$p){$path=$p->getPathname();if(is_link($path)||$p->isFile())@unlink($path);elseif($p->isDir())@rmdir($path);}@rmdir($real);};
register_shutdown_function(static function()use($cleanup,$root):void{$cleanup($root);});
if(!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true))exit(2);$portal=dirname(__DIR__);
foreach(['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php','snmp_polling.php',
    'snmp_network_alerts.php','snmp_health_monitoring.php','snmp_health_pilot_stop.php','snmp_health_pilot.php','snmp_client_secrets.php']as$file)
    if(!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file))exit(2);
$config=['network_snmp'=>['credential_master_key_b64'=>base64_encode(str_repeat('K',32))]];
if(file_put_contents($root.'/portal/config/config.php',"<?php\nreturn ".var_export($config,true).";\n")===false)exit(2);
if(!function_exists('mb_internal_encoding')){function mb_internal_encoding($encoding=null){return true;}function mb_substr($s,$start,$len=null,$enc=null){return substr((string)$s,(int)$start,$len===null?null:(int)$len);}function mb_strlen($s,$enc=null){return strlen((string)$s);}}
define('MP_SNMP_CLIENT_SECRETS_TEST_MODE',true);
require_once $root.'/portal/lib/snmp_client_secrets.php';
if(!function_exists('time_ago')){function time_ago(?string $utc):string{return $utc===null||$utc===''?'never':'recently';}}
require_once $portal.'/lib/snmp_client_presentation.php';
$pass=0;$fail=0;function snmp_secret_t(string$name,bool$ok):void{global$pass,$fail;if($ok){$pass++;echo"ok $name\n";}else{$fail++;echo"FAIL $name\n";}}

snmp_secret_t('plain private IPv4 canonicalizes to an exact /32',snmp_client_secret_target('192.168.0.1')==='192.168.0.1/32');
snmp_secret_t('an explicit exact private /32 is retained',snmp_client_secret_target('10.2.3.4/32')==='10.2.3.4/32');
snmp_secret_t('broad, public, loopback, and malformed targets are refused',snmp_client_secret_target('192.168.0.0/24')===null
    &&snmp_client_secret_target('8.8.8.8')===null&&snmp_client_secret_target('127.0.0.1')===null&&snmp_client_secret_target('secret')===null);
$cidrs=snmp_client_secret_cidrs("192.168.2.9/24, 10.5.0.0/24");
snmp_secret_t('disabled profile scope accepts and canonicalizes bounded private CIDRs',$cidrs===['192.168.2.0/24','10.5.0.0/24']);
snmp_secret_t('plain private device address becomes a one-device profile',snmp_client_secret_cidrs('192.168.2.9')===['192.168.2.9/32']);
snmp_secret_t('overlap and public profile scope fail closed',snmp_client_secret_cidrs('10.0.0.0/24 10.0.0.1/32')===null&&snmp_client_secret_cidrs('1.1.1.0/24')===null);
snmp_secret_t('credential label rejects control text and overflow',snmp_client_secret_label(' Router ')==='Router'
    &&snmp_client_secret_label("bad\nlabel")===null&&snmp_client_secret_label(str_repeat('x',65))===null);
$meta=snmp_credential_metadata_sanitize(['protocol'=>'v3','security_level'=>'auth_priv','username'=>'milepost_ro','auth_protocol'=>'sha1','privacy_protocol'=>'aes128'],false);
$payload=is_array($meta)?snmp_client_secret_payload('password-value','password-value',$meta):null;
$decoded=is_string($payload)?json_decode($payload,true):null;
snmp_secret_t('one confirmed authPriv password becomes only the two expected in-memory fields',is_array($decoded)
    &&array_keys($decoded)===['auth_secret','privacy_secret']&&$decoded['auth_secret']==='password-value'&&$decoded['privacy_secret']==='password-value');
snmp_secret_t('password mismatch and short password are refused',is_array($meta)&&snmp_client_secret_payload('password-value','different',$meta)===null
    &&snmp_client_secret_payload('short','short',$meta)===null);
snmp_secret_t('safe result labels are a closed human vocabulary',snmp_client_secret_result_label('passed')==='Connected'
    &&snmp_client_secret_result_label('timeout')==='No response'
    &&snmp_client_secret_result_label('auth_report_rejected')==='Login rejected'
    &&snmp_client_secret_result_label('transport_error')==='Network connection failed'
    &&snmp_client_secret_result_label('protocol_error')==='SNMP settings did not match'
    &&snmp_client_secret_result_label('invented secret detail')==='Not tested');
snmp_secret_t('explicit stop or active-pilot observations close the credential-test lane',
    snmp_credential_test_activation_fenced(true,false)&&snmp_credential_test_activation_fenced(false,true)
    &&snmp_credential_test_activation_fenced(true,true)&&!snmp_credential_test_activation_fenced(false,false)
    &&snmp_credential_test_activation_blocked(true)&&!snmp_credential_test_activation_blocked(false));

$repo=dirname(__DIR__,2);define('MP_SNMP_CLIENT_APPLIER_PURE_TESTS',true);require_once $repo.'/tools/deploy/apply_snmp_client_secrets_migration.php';
$migration=file_get_contents($repo.'/portal/db/migrations/2026-08-13_phase7_3_snmp_client_secrets.sql')?:'';
$lib=file_get_contents($repo.'/portal/lib/snmp_client_secrets.php')?:'';$page=file_get_contents($repo.'/portal/public/network_integrations.php')?:'';
$presentation=file_get_contents($repo.'/portal/lib/snmp_client_presentation.php')?:'';$surface=$page.$presentation;
$heartbeat=file_get_contents($repo.'/portal/public/api/heartbeat.php')?:'';$collector=file_get_contents($repo.'/portal/public/api/snmp_collector.php')?:'';
$report=file_get_contents($repo.'/portal/public/api/snmp_report.php')?:'';$tenancy=file_get_contents($repo.'/portal/lib/tenancy.php')?:'';
snmp_secret_t('verifier normalizes MySQL charset introducers without corrupting enum literals',
    mp_snmp_client_norm_check("event_type = _utf8mb4'test_completed'")==="event_type='test_completed'");
$expectedIndexes=mp_snmp_client_expected_indexes();
snmp_secret_t('verifier includes MySQL foreign-key backing indexes for both client columns',
    isset($expectedIndexes['network_credential_tests']['fk_netcredtest_client'])
    &&isset($expectedIndexes['network_credential_receipts']['fk_netcredreceipt_client']));
snmp_secret_t('migration adds direct-owned test and immutable-receipt tables',str_contains($migration,'CREATE TABLE IF NOT EXISTS network_credential_tests')
    &&str_contains($migration,'CREATE TABLE IF NOT EXISTS network_credential_receipts')
    &&substr_count($migration,'tenant_id          INT UNSIGNED NOT NULL')===2&&substr_count($migration,'client_id          INT UNSIGNED NOT NULL')===2);
snmp_secret_t('persisted test outcome is limited to reviewed categories',str_contains($migration,"ENUM('none','passed','timeout','auth_report_rejected','transport_error','protocol_error')")
    &&!str_contains($migration,'error_detail')&&!str_contains($migration,'raw_packet'));
snmp_secret_t('active test uniqueness fences one agent at a time',str_contains($migration,'active_agent_id')&&str_contains($migration,'uq_netcredtest_one_active_agent'));
snmp_secret_t('receipts expose fixed columns with no free-form detail',str_contains($migration,'network_credential_receipts')
    &&!preg_match('/network_credential_receipts[\s\S]*?\b(detail|message|payload|password)\b/i',$migration));
snmp_secret_t('new direct-owned tables are inside the tenancy closed world',str_contains($tenancy,"'network_credential_receipts'")&&str_contains($tenancy,"'network_credential_tests'"));
$pageDataStart=strpos($lib,'function snmp_client_secret_page_data');$pageDataEnd=strpos($lib,'function snmp_credential_test_pending_for_agent',$pageDataStart?:0);
$pageDataSource=$pageDataStart!==false&&$pageDataEnd!==false?substr($lib,$pageDataStart,$pageDataEnd-$pageDataStart):'';
snmp_secret_t('credential reads select metadata but never encrypted material',str_contains($pageDataSource,'last_test_status,last_test_code,last_tested_at')
    &&!preg_match('/SELECT[^;]*\bsecret_enc\b/i',$pageDataSource));
snmp_secret_t('device inventory read is tenant and client scoped',str_contains($pageDataSource,'FROM network_devices d')
    &&str_contains($pageDataSource,'LEFT JOIN clients dc ON dc.id=d.client_id AND dc.tenant_id=d.tenant_id')
    &&str_contains($pageDataSource,'LEFT JOIN sites s ON s.id=d.site_id AND s.client_id=dc.id')
    &&!str_contains($pageDataSource,'s.tenant_id')
    &&str_contains($pageDataSource,'WHERE d.tenant_id=? AND d.client_id=?')&&str_contains($pageDataSource,"'devices'=>\$devices"));
$authPos=strpos($page,'$user=require_admin($returnTo);');$lookupPos=strpos($page,'client_dashboard_find_client(db(),$clientId)');
snmp_secret_t('page authenticates and authorizes before client lookup',$authPos!==false&&$lookupPos!==false&&$authPos<$lookupPos);
snmp_secret_t('every page mutation uses CSRF and PRG',str_contains($page,'csrf_check();')&&str_contains($page,"header('Location: '.network_integrations_return_path(\$clientId))"));
snmp_secret_t('password inputs are never rendered with a value attribute',preg_match('/type="password"[^>]*\bvalue=/i',$surface)!==1
    &&str_contains($page,"sodium_memzero(\$_POST['password'])"));
snmp_secret_t('page offers no enable action and no v1 or v2c form value',!str_contains($surface,"action==='enable")
    &&!preg_match('/value="v(?:1|2c)"/i',$surface)&&str_contains($surface,'Ongoing monitoring is still off'));
snmp_secret_t('presentation leads with saved devices and plain setup language',str_contains($presentation,'Saved network devices')
    &&str_contains($presentation,'How setup works')&&str_contains($presentation,'Test connection')
    &&str_contains($presentation,'This is not an SSH login or a vendor cloud account'));
snmp_secret_t('presentation removes internal operator terms from visible headings and controls',!preg_match('/<(?:h[1-6]|summary|button|label|th)[^>]*>[^<]*\b(?:credential|collector|scope|receipt)\b/i',$presentation)
    &&!str_contains($presentation,'One private target (/32)'));
ob_start();
render_snmp_client_page(
    ['id'=>1,'name'=>'RPM & Partners'],1,
    ['credentials'=>[],'profiles'=>[],'sites'=>[],'agents'=>[],'tests'=>[],'receipts'=>[],
        'devices'=>[['identity_hostname'=>'','sys_name'=>'<script>router()</script>','vendor'=>'Ubiquiti','model'=>'AC Pro',
            'ip_address'=>'192.168.0.51','site_name'=>'Closet & Shop','device_status'=>'reachable','last_seen_at'=>'2026-08-14 07:00:00']]],
    'csrf-token',true,null
);
$rendered=(string)ob_get_clean();
snmp_secret_t('rendered page presents saved devices before setup instructions',strpos($rendered,'Saved network devices')<strpos($rendered,'How setup works')
    &&str_contains($rendered,'192.168.0.51')&&str_contains($rendered,'Monitoring off'));
snmp_secret_t('rendered device and client text is escaped',str_contains($rendered,'RPM &amp; Partners')
    &&str_contains($rendered,'&lt;script&gt;router()&lt;/script&gt;')&&str_contains($rendered,'Closet &amp; Shop')&&!str_contains($rendered,'<script>router()'));
snmp_secret_t('rendered password fields are blank and safety state remains visible',preg_match('/type="password"[^>]*\bvalue=/i',$rendered)!==1
    &&str_contains($rendered,'ongoing monitoring')&&str_contains($rendered,'This is not an SSH login or a vendor cloud account'));
ob_start();
render_snmp_client_page(
    ['id'=>1,'name'=>'RPM'],1,
    ['credentials'=>[],'sites'=>[],'agents'=>[],'tests'=>[],'receipts'=>[],
        'profiles'=>[['id'=>7,'name'=>'Shop AP','site_id'=>null,'credential_id'=>0,'cidrs_json'=>'["192.168.0.51/32"]','is_enabled'=>1,'collector_enabled'=>1]],
        'devices'=>[['id'=>8,'discovery_profile_id'=>7,'sys_name'=>'Shop AP','vendor'=>'Ubiquiti','model'=>'AC Pro',
            'ip_address'=>'192.168.0.51','device_status'=>'reachable','last_seen_at'=>'2026-08-14 07:00:00']],
        'health_states'=>[8=>['current_status'=>'reachable','last_attempt_at'=>'2026-08-14 08:00:00',
            'sys_uptime_ticks'=>9000,'response_ms'=>12]],'monitoring_ready'=>true],
    'csrf-token',true,null
);
$monitored=(string)ob_get_clean();
snmp_secret_t('rendered device health separates recurring status from discovery evidence',str_contains($monitored,'Responding')
    &&str_contains($monitored,'Last monitoring check')&&str_contains($monitored,'Last found by scan')
    &&str_contains($monitored,'Monitoring enabled')&&str_contains($monitored,'1m')&&str_contains($monitored,'12 ms'));
ob_start();
render_snmp_client_page(
    ['id'=>1,'name'=>'RPM'],1,
    ['credentials'=>[],'profiles'=>[],'sites'=>[],'agents'=>[],'tests'=>[],'receipts'=>[],
        'devices'=>[['id'=>8,'discovery_profile_id'=>7,'sys_name'=>'Shop AP','ip_address'=>'192.168.0.51','device_status'=>'reachable']],
        'interface_runtime_device_ids'=>[8],
        'interface_snapshot'=>['schema_available'=>true,'devices'=>[8=>[
            'run_status'=>'completed','observed_at'=>'2026-08-14 09:00:00','interfaces'=>[
                ['if_index'=>1,'if_alias'=>'Uplink','if_name'=>'eth0','admin_status'=>'up','oper_status'=>'up','high_speed_mbps'=>1000,
                    'rate_state'=>'current','in_bps'=>'125000000','out_bps'=>'10000000','is_present'=>1,'counter_observed_at'=>'2026-08-14 09:00:00'],
                ['if_index'=>2,'if_name'=>'eth1','admin_status'=>'up','oper_status'=>'down','rate_state'=>'learning','is_present'=>1],
                ['if_index'=>3,'if_name'=>'eth2','admin_status'=>'up','oper_status'=>'up','rate_state'=>'reset','is_present'=>1],
                ['if_index'=>4,'if_name'=>'eth3','admin_status'=>'up','oper_status'=>'unknown','rate_state'=>'unavailable','is_present'=>1],
                ['if_index'=>5,'if_name'=>'old-port','admin_status'=>'up','oper_status'=>'up','rate_state'=>'current','in_bps'=>'9999','out_bps'=>'9999','is_present'=>0],
            ],
        ]]]],
    'csrf-token',true,null
);
$interfacesRendered=(string)ob_get_clean();
snmp_secret_t('interface disclosure is nested per saved device and shows only per-interface latest state',
    preg_match('/<article class="network-device-row"[\s\S]*<details class="network-interface-details"[\s\S]*Uplink[\s\S]*<\/article>/',$interfacesRendered)===1
    &&str_contains($interfacesRendered,'125 Mbps')&&str_contains($interfacesRendered,'10 Mbps')
    &&str_contains($interfacesRendered,'Learning')&&str_contains($interfacesRendered,'Reset detected')
    &&str_contains($interfacesRendered,'Unavailable')&&str_contains($interfacesRendered,'Missing from latest snapshot')
    &&!str_contains($interfacesRendered,'<canvas')&&!str_contains($interfacesRendered,'Total traffic'));
ob_start();
render_snmp_client_page(
    ['id'=>1,'name'=>'RPM'],1,
    ['credentials'=>[],'profiles'=>[],'sites'=>[],'agents'=>[],'tests'=>[],'receipts'=>[],
        'devices'=>[
            ['id'=>8,'discovery_profile_id'=>7,'sys_name'=>'Pilot AP','ip_address'=>'192.168.0.51','device_status'=>'reachable'],
            ['id'=>9,'discovery_profile_id'=>8,'sys_name'=>'Other AP','ip_address'=>'192.168.0.52','device_status'=>'reachable'],
        ],
        'interface_runtime_device_ids'=>[8],
        'interface_snapshot'=>['schema_available'=>true,'devices'=>[]]],
    'csrf-token',true,null
);
$interfaceScopeRendered=(string)ob_get_clean();
snmp_secret_t('only the exact pilot device claims it is waiting for interface collection',
    substr_count($interfaceScopeRendered,'Waiting for the first interface check.')===1
    &&substr_count($interfaceScopeRendered,'Interface collection is off.')===1);
snmp_secret_t('absent interface schema is explicit instead of looking like an empty healthy snapshot',
    str_contains($rendered,'Interface information is unavailable.')
    &&str_contains($rendered,'protected interface database update is not installed.'));
ob_start();
render_snmp_client_page(
    ['id'=>1,'name'=>'RPM'],1,
    ['credentials'=>[],'sites'=>[],'agents'=>[],'tests'=>[],'receipts'=>[],
        'profiles'=>[['id'=>7,'name'=>'Shop AP','site_id'=>null,'credential_id'=>0,'cidrs_json'=>'["192.168.0.51/32"]','is_enabled'=>1,'collector_enabled'=>1]],
        'devices'=>[['id'=>8,'discovery_profile_id'=>7,'sys_name'=>'Shop AP','ip_address'=>'192.168.0.51','device_status'=>'reachable']],
        'health_states'=>[8=>['current_status'=>'reachable','last_attempt_at'=>'2026-08-14 08:00:00']],
        'monitoring_ready'=>false],
    'csrf-token',true,null
);
$runtimeOff=(string)ob_get_clean();
snmp_secret_t('configured rows never claim monitoring when the runtime gate is unavailable',
    str_contains($runtimeOff,'Monitoring off')&&str_contains($runtimeOff,'Not monitoring')
    &&str_contains($runtimeOff,'<strong>Off</strong>')&&!str_contains($runtimeOff,'Monitoring enabled'));
snmp_secret_t('plain health labels explain the multi-miss threshold',snmp_client_monitoring_label(true,true,['current_status'=>'degraded','consecutive_failures'=>1])['label']==='Missed 1 check'
    &&snmp_client_monitoring_label(true,true,['current_status'=>'unreachable','consecutive_failures'=>3])['label']==='Not responding');
snmp_secret_t('network alert presentation distinguishes readiness policy and active lifecycle',
    snmp_client_network_alert_label(false,false,null)['label']==='Not ready'
    &&snmp_client_network_alert_label(true,true,null)['label']==='Off'
    &&snmp_client_network_alert_label(true,false,['is_enabled'=>1])['label']==='Globally off'
    &&snmp_client_network_alert_label(true,true,['is_enabled'=>1,'notifications_enabled'=>0])['label']==='On · in-app only'
    &&snmp_client_network_alert_label(true,true,['alert_status'=>'open'])['label']==='Open critical alert'
    &&snmp_client_network_alert_label(true,true,['alert_status'=>'acked'])['label']==='Acknowledged alert');
snmp_secret_t('interface rate presentation keeps each fixed state distinct and never invents a value',
    snmp_client_interface_rate_state(['is_present'=>1,'rate_state'=>'current'])['label']==='Current'
    &&snmp_client_interface_rate_label('125000000',['is_present'=>1,'rate_state'=>'current'])==='125 Mbps'
    &&snmp_client_interface_rate_label(null,['is_present'=>1,'rate_state'=>'learning'])==='Learning'
    &&snmp_client_interface_rate_label('9000',['is_present'=>1,'rate_state'=>'reset'])==='Reset detected'
    &&snmp_client_interface_rate_label('9000',['is_present'=>1,'rate_state'=>'unavailable'])==='Unavailable'
    &&snmp_client_interface_rate_label('9000',['is_present'=>0,'rate_state'=>'current'])==='Missing');
snmp_secret_t('retirement wins over retained green health history',snmp_client_device_monitoring_label(
    ['device_status'=>'retired'],true,true,['current_status'=>'reachable','last_attempt_at'=>'2026-08-14 11:55:00'])['label']==='Retired');
$statusClock=new DateTimeImmutable('2026-08-14 12:00:00',new DateTimeZone('UTC'));
snmp_secret_t('old health evidence never stays green after checks stop',snmp_client_monitoring_label(true,true,
    ['current_status'=>'reachable','last_attempt_at'=>'2026-08-14 10:00:00','next_poll_at'=>'2026-08-14 10:05:00'],$statusClock)['label']==='Check overdue'
    &&snmp_client_monitoring_label(true,true,
        ['current_status'=>'reachable','last_attempt_at'=>'2026-08-14 11:55:00','next_poll_at'=>'2026-08-14 12:00:00'],$statusClock)['label']==='Responding');
snmp_secret_t('heartbeat advertises pilot health only to the exact window-owned canary identity',
    str_contains($heartbeat,'if(snmp_health_pilot_agent_exact($healthAgent))')
    &&str_contains($heartbeat,'$healthWindow=snmp_health_pilot_window_load($healthClock,false)')
    &&str_contains($heartbeat,'snmp_health_pilot_window_allows_agent(')
    &&str_contains($heartbeat,'snmp_health_runtime_ready(null,db(),$healthWindow,$healthClock)')
    &&str_contains($heartbeat,'snmp_polling_runtime_ready()')&&str_contains($heartbeat,'snmp_credential_test_pending_for_agent'));
snmp_secret_t('claim checks explicit diagnostic work before recurring discovery',strpos($collector,'snmp_credential_test_claim')<strpos($collector,'snmp_polling_runtime_ready()'));
snmp_secret_t('rebinding a profile is refused while any one-target test owns it',str_contains($lib,'snmp_client_secret_assert_profile_no_active_test($tx,$tenantId,$clientId,$profileId)'));
$queueStart=strpos($lib,'function snmp_client_credential_test_queue');$pendingStart=strpos($lib,'function snmp_credential_test_pending_for_agent');
$claimStart=strpos($lib,'function snmp_credential_test_claim');$materialStart=strpos($lib,'function snmp_credential_test_materialize');
$renewStart=strpos($lib,'function snmp_credential_test_renew');$releaseStart=strpos($lib,'function snmp_credential_test_release');
$cancelStart=strpos($lib,'function snmp_credential_tests_emergency_cancel_transaction');$outcomeStart=strpos($lib,'function snmp_credential_test_outcome');
$ingestStart=strpos($lib,'function snmp_credential_test_ingest_report');
$queueSource=substr($lib,$queueStart,$pendingStart-$queueStart);$pendingSource=substr($lib,$pendingStart,$claimStart-$pendingStart);
$claimSource=substr($lib,$claimStart,$materialStart-$claimStart);$materialSource=substr($lib,$materialStart,$renewStart-$materialStart);
$renewSource=substr($lib,$renewStart,$releaseStart-$renewStart);$releaseSource=substr($lib,$releaseStart,$cancelStart-$releaseStart);
$cancelSource=substr($lib,$cancelStart,$outcomeStart-$cancelStart);$ingestSource=substr($lib,$ingestStart);
snmp_secret_t('every new-traffic diagnostic path is fenced by stop or any pilot-state object',
    str_contains($lib,'snmp_health_pilot_stop_marker_present()')&&str_contains($lib,'snmp_health_pilot_window_load($now,false)')
    &&str_contains($lib,'file_exists(MP_SNMP_HEALTH_PILOT_STATE_PATH)||is_link(MP_SNMP_HEALTH_PILOT_STATE_PATH)')
    &&str_contains($pendingSource,'snmp_credential_test_activation_blocked')
    &&substr_count($claimSource,'snmp_credential_test_activation_blocked')>=3
    &&substr_count($materialSource,'snmp_credential_test_activation_blocked')>=3
    &&substr_count($renewSource,'snmp_credential_test_activation_blocked')>=3);
snmp_secret_t('queueing serializes with pilot activation and rechecks the fence before insertion',
    str_contains($queueSource,'snmp_health_pilot_lock($pdo)')&&str_contains($queueSource,'finally{snmp_health_pilot_unlock($pdo);}')
    &&substr_count($queueSource,'snmp_credential_test_activation_blocked($runtimeBlocked)')===2
    &&strpos($queueSource,'snmp_credential_test_activation_blocked($runtimeBlocked)')<strpos($queueSource,'INSERT INTO network_credential_tests'));
snmp_secret_t('release remains gate-independent and clears bearer state',
    !str_contains($releaseSource,'snmp_credential_test_activation_blocked')
    &&str_contains($releaseSource,'lease_token_hash=NULL')&&str_contains($collector,"if(\$action==='release')"));
snmp_secret_t('root emergency cleanup is ownership-fenced, tenant-scoped, and terminal',
    str_contains($cancelSource,'snmp_health_pilot_stop_marker_valid($stopRequestToken)')
    &&str_contains($cancelSource,'snmp_health_pilot_operation_lock_owned($operationLockToken)')
    &&str_contains($cancelSource,"WHERE tenant_id=? AND request_status IN ('queued','running')")
    &&str_contains($cancelSource,"request_status='cancelled'")&&str_contains($cancelSource,'lease_token_hash=NULL'));
snmp_secret_t('test reports route before the discovery kill switch',strpos($report,'snmp_credential_test_ingest_report')<strpos($report,'if(!snmp_discovery_enabled())'));
snmp_secret_t('a fenced in-flight terminal report remains idempotent and creates no new work',
    !str_contains($ingestSource,'snmp_credential_test_activation_blocked')
    &&strpos($ingestSource,"request_status']==='completed'")<strpos($ingestSource,"request_status']!=='running'")
    &&str_contains($ingestSource,"return ['status'=>'already_reported','devices'=>0]"));
snmp_secret_t('test completion stores zero inventory devices',str_contains($lib,"return ['status'=>'stored','devices'=>0]")
    &&!preg_match('/snmp_credential_test_ingest_report[\s\S]*?INSERT INTO network_devices/i',$lib));
snmp_secret_t('receipts are append-only in application code',str_contains($lib,'INSERT INTO network_credential_receipts')
    &&!preg_match('/(?:UPDATE|DELETE FROM)\s+network_credential_receipts/i',$lib));

echo"ALL $pass CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
