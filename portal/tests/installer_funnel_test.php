<?php
/** Pure ticket, beacon and audit contracts. No config or database. */
declare(strict_types=1);
require_once __DIR__.'/../lib/installer_delivery.php';
require_once __DIR__.'/../lib/installer_funnel.php';

$checks = 0;
function check(bool $ok, string $what): void {
    global $checks;
    if (!$ok) throw new RuntimeException($what);
    ++$checks;
}
$subkey = id_derive_subkey(str_repeat('synthetic.', 8));
$now = 1700000000;
$nonce = str_repeat("\x93", 16);
$ticket = id_make_install_ticket($subkey, 9, 60, $now, $nonce);
$claims = id_install_ticket_claims($subkey, $ticket);
check($claims === ['kid'=>9, 'iat'=>$now, 'exp'=>$now+60, 'nonce'=>$nonce], 'authentic claims with raw nonce');
check(id_verify_install_ticket($subkey, $ticket, $now+59) === 9, 'last valid second');
check(id_verify_install_ticket($subkey, $ticket, $now+60) === null, 'expiry stays exclusive');
check(id_verify_install_ticket($subkey, $ticket, $now-ID_CLOCK_SKEW-1) === null, 'future issuance denied');
$attempt = mp_if_attempt($subkey, $ticket);
$id = substr(hash_hmac('sha256', 'milepost:install-funnel:attempt:v1'.$nonce, $subkey), 0, 16);
check($attempt['dl'] === $id && preg_match('/^[a-f0-9]{16}$/D',$id) === 1, 'domain-separated raw nonce HMAC');
check(mp_if_attempt($subkey,$ticket) === $attempt && !isset($attempt['nonce']), 'stable secret-free attempt');
check(!str_contains($ticket,$id) && !str_contains(bin2hex($nonce),$id), 'opaque ID');
check(mp_if_attempt($subkey,id_make_install_ticket($subkey,9,60,$now))['dl'] !== $id, 'fresh download gets a new ID');
foreach (['','invalid',$ticket.'.x',id_make_share_token($subkey,9),id_make_install_ticket('wrong',9,60,$now)] as $bad)
    check(id_install_ticket_claims($subkey,$bad) === null && mp_if_attempt($subkey,$bad) === null, 'unusable ticket');
$payload = id_open_payload($subkey,$ticket);
foreach ([['unexpected'=>1],['kid'=>'9'],['nonce'=>'a'],['exp'=>$now],['exp'=>$now+14401],['purpose'=>'other']] as $change)
    check(id_install_ticket_claims($subkey,id_sign_payload($subkey,array_replace($payload,$change))) === null,'malformed signed ticket');
check(mp_if_in_grace($attempt,$now+60+604800) && !mp_if_in_grace($attempt,$now+61+604800), 'inclusive grace edge');
check(!mp_if_in_grace($attempt,$now-ID_CLOCK_SKEW-1), 'future-issued beacon refused');

$base = ['v'=>1,'stage'=>'bootstrap_start','status'=>'started','exit_code'=>0];
$parse = static fn(array $changes) => mp_if_parse_stage(json_encode(array_replace($base,$changes),JSON_THROW_ON_ERROR));
foreach (array_keys($base) as $required) {
    $missing = $base;
    unset($missing[$required]);
    check(mp_if_parse_stage(json_encode($missing)) === null, 'missing '.$required);
}
foreach (['null','[]','{}','{','42',str_repeat(' ',2049)] as $bad) check(mp_if_parse_stage($bad) === null,'bad JSON or size');
$json = json_encode($base);
check(mp_if_parse_stage(str_pad($json,2048)) !== null && mp_if_parse_stage(str_pad($json,2049)) === null,'wire byte bound');
foreach ([['extra'=>true],['v'=>true],['v'=>'1'],['v'=>2],['status'=>'unknown'],['stage'=>'input_validation'],
    ['exit_code'=>-2147483649],['exit_code'=>4294967296],['exit_code'=>'1'],['detail'=>null],['detail'=>'raw path'],
    ['av'=>'Defender'],['av'=>(object)['0'=>'Defender']],['av'=>array_fill(0,9,'x')],['av'=>[25]],['av'=>[str_repeat('a',65)]]] as $bad)
    check($parse($bad) === null, 'invalid field '.array_key_first($bad));
check(mp_if_parse_stage(str_replace('"exit_code":0','"exit_code":0.0',$json)) === null, 'integer is exact');
foreach (['elapsed_ms'=>86400000,'duration_ms'=>86400000,'bytes'=>2000000000,'os_build'=>999999] as $key=>$max) {
    foreach ([0,$max] as $v) check($parse([$key=>$v]) !== null, 'accept boundary '.$key);
    foreach ([-1,$max+1,null,'0'] as $v) check($parse([$key=>$v]) === null, 'reject boundary '.$key);
}
foreach ([0,100,599] as $v) check($parse(['http_status'=>$v]) !== null,'valid HTTP code');
foreach ([-1,1,99,600,'200',null] as $v) check($parse(['http_status'=>$v]) === null,'invalid HTTP code');
foreach ([-2147483648,4294967295] as $v) check($parse(['exit_code'=>$v]) !== null,'exit code edges');
foreach (array_keys(MP_IF_STAGES) as $stage) check($parse(['stage'=>$stage]) !== null,'stage '.$stage);
foreach (MP_IF_STATUSES as $status) check($parse(['status'=>$status]) !== null,'status '.$status);
foreach (array_keys(MP_IF_CACHE_STEPS) as $step) check($parse(['detail'=>$step]) !== null,'cache step '.$step);
foreach (['Microsoft Defender'=>'defender','BITDEFENDER Endpoint'=>'bitdefender','Avast'=>'avast','AVG Business'=>'avg','Norton'=>'norton',
    'McAfee'=>'mcafee','Sophos'=>'sophos','ESET Endpoint'=>'eset','Kaspersky'=>'kaspersky','Trend Micro'=>'trendmicro',
    'Malwarebytes'=>'malwarebytes','Webroot'=>'webroot','CrowdStrike Falcon'=>'crowdstrike','SentinelOne'=>'sentinelone','custom'=>'other'] as $name=>$slug)
    check($parse(['av'=>[$name]])['av'] === $slug,'product normalization '.$slug);
$stage = $parse(['av'=>['unrecognized private name','Microsoft Defender','Defender','Avast']]);
check($stage['av'] === 'avast,defender,other', 'sorted unique product categories');
check(mp_if_detail('installer_stage',$attempt,'A & B',$stage) === "dl=$id src=bootstrap stage=bootstrap_start status=started exit=0 detail=- ms=0 dur=0 bytes=0 http=0 os=0 av=avast,defender,other client=A & B", 'canonical stage row');
check(mp_if_detail('installer_manifest',$attempt,'A',['result'=>'ok','reason'=>'ok','layout'=>'embedded','variant'=>'lite']) === "dl=$id result=ok reason=ok layout=embedded variant=lite client=A",'manifest fields');
check(mp_if_detail('installer_artifact',$attempt,'A',['result'=>'ok','module'=>'core','bytes'=>42,'sent'=>42,'aborted'=>0]) === "dl=$id result=ok module=core bytes=42 sent=42 aborted=0 client=A",'stream fields');
check(mp_if_detail('installer_enrollment_check',$attempt,'A',['phase'=>'verify','result'=>'unavailable']) === "dl=$id phase=verify result=unavailable client=A",'enrollment fields');
check(mp_if_detail('installer_manifest',$attempt,'A',['result'=>'refused','reason'=>'raw reason','layout'=>'embedded','variant'=>'lite']) === null,'no unclassified reason can enter storage');
foreach (['7'=>7,'14'=>14,'30'=>30,'90'=>90,'07'=>14,'90bad'=>14,''=>14] as $input=>$days)
    check(mp_if_days((string)$input)===$days,'exact day selection');
check(mp_if_days(['7'])===14,'array filter defaults safely');
check((MP_IF_CACHE_STEPS['programdata_acl'] ?? null)==='Checking ProgramData permissions',
    'protected-cache detail has a technician-readable label');
$events = [];
$add = static function (string $action,string $detail,string $day='2026-01-02') use (&$events): void {
    $events[] = ['id'=>count($events)+1,'created_at'=>$day.' 09:00:00','action'=>$action,'detail'=>$detail];
};
$client = 'Example & Co variant=lite';
$add('agent_download_immutable',"client=$client variant=full dl=$id",'2026-01-01');
$add('installer_stage',mp_if_detail('installer_stage',$attempt,$client,$parse(['os_build'=>22631])));
$add('installer_manifest',mp_if_detail('installer_manifest',$attempt,$client,['result'=>'ok','reason'=>'ok','layout'=>'embedded','variant'=>'full']));
foreach ([['stage'=>'security_preflight','av'=>['Microsoft Defender']],['stage'=>'artifact_download','bytes'=>2000000,'duration_ms'=>1000],
    ['stage'=>'complete','elapsed_ms'=>3500]] as $event) {
    $add('installer_stage',mp_if_detail('installer_stage',$attempt,$client,$parse($event+['status'=>'completed'])));
}
$report = mp_if_summarize($events,['2026-01-01'=>0,'2026-01-02'=>2],false);
$view = $report['attempts'][0];
check($report['downloads']===1 && $report['started']===1 && $report['finished']===1,'period counts independent of day');
check($report['days']['2026-01-01']['downloads']===1 && $report['days']['2026-01-02']['instructions']===1
    && $report['days']['2026-01-02']['installed']===1 && $report['days']['2026-01-02']['windows']===2,'UTC event-day buckets');
check($view['result']==='Installed' && $view['client']===$client && $view['ms']===3500 && $view['speed']===2.0
    && $view['av']==='defender' && $view['os']===22631,'complete attempt measurements');
check(mp_if_summarize($events,[],true)['attempts']===[],'failed-only filter');
foreach (['failed'=>'Failed','restart_required'=>'Installed, restart needed','pending'=>'Installed, check-in not confirmed'] as $status=>$expected) {
    $fields = $parse(['stage'=>$status==='failed'?'protected_cache':'complete','status'=>$status,'exit_code'=>$status==='failed'?224:3010]);
    $add('installer_stage',mp_if_detail('installer_stage',$attempt,$client,$fields));
    check(mp_if_summarize($events,[],false)['attempts'][0]['result']===$expected,'terminal result '.$status);
}
check(mp_if_summarize(array_slice($events,0,1),[],false)['attempts'][0]['result']==='Downloaded, not started','only download observed');
check(mp_if_summarize(array_slice($events,0,2),[],false)['attempts'][0]['result']==='Stopped','started without final beacon');
check(mp_if_summarize([$events[2]],[],false)['started']===1,'authentic older CMD request is start evidence');
echo "PASS install funnel: $checks checks\n";
