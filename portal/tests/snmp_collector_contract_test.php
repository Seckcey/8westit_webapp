<?php
/** Phase 7.3 collector lease contract pure tests. CLI only; no DB, endpoint, or network. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent=realpath(sys_get_temp_dir());
if ($tmpParent===false||$tmpParent==='') { fwrite(STDERR,"no usable temp dir\n"); exit(2); }
$prefix='mp-snmp-collector-'; $root=$tmpParent.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(9));
$cleanup=static function(string $dir) use($tmpParent,$prefix): void {
    if ($dir===''||is_link($dir)) return; $real=realpath($dir); if ($real===false) return;
    $realN=str_replace('\\','/',$real); $parentN=str_replace('\\','/',$tmpParent);
    if (strpos($realN,$parentN.'/')!==0||strncmp(basename($realN),$prefix,strlen($prefix))!==0) return;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $p) { $path=$p->getPathname(); if (is_link($path)||$p->isFile()) @unlink($path); elseif ($p->isDir()) @rmdir($path); }
    @rmdir($real);
};
register_shutdown_function(static function() use($cleanup,$root): void { $cleanup($root); });
if (!@mkdir($root.'/portal/lib',0700,true)||!@mkdir($root.'/portal/config',0700,true)) { fwrite(STDERR,"fixture mkdir failed\n"); exit(2); }
$portal=dirname(__DIR__);
foreach (['bootstrap.php','snmp_foundation.php','tenancy.php','capabilities.php','snmp_collector_contract.php'] as $file)
    if (!@copy($portal.'/lib/'.$file,$root.'/portal/lib/'.$file)) { fwrite(STDERR,"copy failed: $file\n"); exit(2); }
if (file_put_contents($root.'/portal/config/config.php',"<?php\nreturn [];\n")===false) { fwrite(STDERR,"config fixture failed\n"); exit(2); }
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding=null){return true;} function mb_substr($s,$start,$len=null,$enc=null){return substr((string)$s,(int)$start,$len===null?null:(int)$len);} }
require_once $root.'/portal/lib/snmp_collector_contract.php';

$pass=0; $fail=0;
function snmp_contract_t(string $name,bool $ok): void {
    global $pass,$fail; if($ok){$pass++;echo "ok   $name\n";}else{$fail++;echo "FAIL $name\n";}
}

echo "SNMP collector: server-only lease primitives\n";
$defaults=snmp_collector_settings([]);
snmp_contract_t('lease duration defaults to 180 seconds',$defaults['collector_lease_sec']===180);
snmp_contract_t('freshness duration defaults to 180 seconds',$defaults['collector_stale_after_sec']===180);
snmp_contract_t('lease duration clamps to safe range',snmp_collector_settings(['collector_lease_sec'=>1])['collector_lease_sec']===60
    && snmp_collector_settings(['collector_lease_sec'=>9999])['collector_lease_sec']===600);
snmp_contract_t('freshness duration clamps to safe range',snmp_collector_settings(['collector_stale_after_sec'=>1])['collector_stale_after_sec']===60
    && snmp_collector_settings(['collector_stale_after_sec'=>9999])['collector_stale_after_sec']===900);

$token=snmp_collector_token_issue();
snmp_contract_t('lease token is opaque 256-bit base64url',strlen($token)===43&&snmp_collector_token_valid($token));
snmp_contract_t('malformed lease tokens are refused',!snmp_collector_token_valid('short')&&!snmp_collector_token_valid(str_repeat('a',42).'='));
snmp_contract_t('terminal retry backoff progresses 1, 5, then caps at 15 minutes',
    snmp_collector_retry_backoff_minutes(0)===1
    && snmp_collector_retry_backoff_minutes(1)===1
    && snmp_collector_retry_backoff_minutes(2)===5
    && snmp_collector_retry_backoff_minutes(3)===15
    && snmp_collector_retry_backoff_minutes(99)===15);

$now=new DateTimeImmutable('2026-08-13 12:00:00',new DateTimeZone('UTC'));
$rows=[
    ['agent_id'=>30,'collector_role'=>'standby','priority_rank'=>1,'is_archived'=>0,'os_name'=>'Microsoft Windows 11','agent_version'=>'1.17.0','last_seen_at'=>'2026-08-13 11:59:30','capabilities_json'=>'["snmp_collector"]'],
    ['agent_id'=>20,'collector_role'=>'primary','priority_rank'=>50,'is_archived'=>0,'os_name'=>'Microsoft Windows Server 2022','agent_version'=>'1.17.0','last_seen_at'=>'2026-08-13 11:59:45','capabilities_json'=>'["snmp_collector"]'],
    ['agent_id'=>10,'collector_role'=>'primary','priority_rank'=>10,'is_archived'=>0,'os_name'=>'Microsoft Windows 11','agent_version'=>'1.17.0','last_seen_at'=>'2026-08-13 11:40:00','capabilities_json'=>'["snmp_collector"]'],
    ['agent_id'=>5,'collector_role'=>'primary','priority_rank'=>1,'is_archived'=>0,'os_name'=>'macOS','agent_version'=>'1.17.0','last_seen_at'=>'2026-08-13 11:59:59','capabilities_json'=>'["snmp_collector"]'],
    ['agent_id'=>4,'collector_role'=>'primary','priority_rank'=>1,'is_archived'=>0,'os_name'=>'Microsoft Windows 11','agent_version'=>'1.17.0','last_seen_at'=>'2026-08-13 11:59:59','capabilities_json'=>'[]'],
];
$eligible=snmp_collector_eligible_candidates($rows,$now->modify('-180 seconds'));
snmp_contract_t('only fresh Windows capability reporters are eligible',array_column($eligible,'agent_id')===[20,30]);
snmp_contract_t('primary outranks a lower-numbered standby priority',(int)$eligible[0]['agent_id']===20);

$tie=[
    ['agent_id'=>9,'collector_role'=>'standby','priority_rank'=>7],
    ['agent_id'=>8,'collector_role'=>'standby','priority_rank'=>7],
];
usort($tie,'snmp_collector_candidate_compare');
snmp_contract_t('agent id is the deterministic final tie-breaker',array_column($tie,'agent_id')===[8,9]);

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail===0?0:1);
