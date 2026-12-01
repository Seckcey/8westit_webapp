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
check(mp_if_detail('agent_download_immutable',$attempt,'A',['variant'=>'full']) === "client=A variant=full dl=$id",'correlated legacy download detail');
check(mp_if_detail('agent_download_immutable',[],'A',['variant'=>'lite']) === 'client=A variant=lite','original download detail when the attempt is unknown');
check(mp_if_detail('agent_download_immutable',['dl'=>'bad'],'A',['variant'=>'full'])===null
    && mp_if_detail('agent_download_immutable',$attempt,'A',['variant'=>'bad'])===null,'gallery and delivery reject malformed download details');
check(mp_if_record($attempt,['tenant'=>1,'client'=>'A'],'agent_download_immutable',['variant'=>'full'])===400,'legacy download is never written or capped as a new funnel event');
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
$report = mp_if_summarize($events,['2026-01-02 00:01:00','2026-01-02 00:02:00'],false);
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

$at = static fn(string $action, string $detail, string $utc): array => ['action'=>$action,'detail'=>$detail,'created_at'=>$utc];
$manifest = static fn(string $reason): array => $at('installer_manifest',mp_if_detail('installer_manifest',$attempt,$client,
    ['result'=>$reason==='ok'?'ok':'refused','reason'=>$reason,'layout'=>'embedded','variant'=>'full']),'2026-01-02 00:00:00');
$failure = $at('installer_stage',mp_if_detail('installer_stage',$attempt,$client,
    $parse(['stage'=>'manifest_request','status'=>'failed','http_status'=>401,'exit_code'=>1])),'2026-01-02 00:00:01');
$where = static fn(array $rows): string => mp_if_where(mp_if_summarize($rows, [], false)['attempts'][0]);
foreach (['ticket_expired'=>'The downloaded installer was more than four hours old',
    'key_inactive'=>'The setup link was turned off or had expired', 'customer_guard'=>'Client enrollment was not available',
    'catalog'=>'The installer files on the server did not pass their check (tell 8 West IT)',
    'evidence'=>'The installer files on the server did not pass their check (tell 8 West IT)'] as $reason=>$words) {
    check($where([$manifest('other'),$manifest($reason),$failure])===$words,'latest refusal explains the failure without an HTTP code: '.$reason);
    check($where([$manifest($reason)])===$words,'server refusal alone explains where setup stopped: '.$reason);
}
check($where([$failure,$manifest('ticket_expired')])==='The downloaded installer was more than four hours old','deferred server reason joins the failure beacon');
check($where([$manifest('key_inactive'),$manifest('other'),$failure])==='Requesting instructions (HTTP 401)','unclassified refusal keeps the HTTP fallback');
check($where([$manifest('ticket_expired'),$manifest('ok'),$failure])==='Requesting instructions (HTTP 401)','a successful retry clears an earlier refusal');
check($where([$manifest('ticket_expired'),$events[1],$failure])==='Requesting instructions (HTTP 401)','a fresh bootstrap run clears an earlier refusal');

$midnightRows = [
    $at('agent_download_immutable',$events[0]['detail'],'2026-01-01 23:59:59'),
    $at('installer_stage',$events[1]['detail'],'2026-01-02 00:00:01'),
];
foreach (['America/Los_Angeles'=>['2026-01-01','2026-01-02 07:59:59','2026-01-02 08:00:00','2026-01-02'],
    'Asia/Tokyo'=>['2026-01-02','2026-01-01 14:59:59','2026-01-01 15:00:00','2026-01-01']] as $zone=>[$day,$before,$after,$otherDay]) {
    $local = mp_if_summarize($midnightRows,[$before,$after,$after],false,new DateTimeZone($zone));
    check($local['days'][$day]['downloads']===1 && $local['days'][$day]['started']===1,'both sides of UTC midnight share the local event day in '.$zone);
    check($local['days']['2026-01-01']['windows']===1 && $local['days']['2026-01-02']['windows']===2,'new computers use local midnight in '.$zone);
    check(array_keys($local['days'])===['2026-01-02','2026-01-01'] && $local['days'][$otherDay]['started']===0,'only active dates in descending order, including computer-only days in '.$zone);
}
$sparse = mp_if_summarize([$midnightRows[0]],['2026-01-05 10:00:00'],false);
check(array_keys($sparse['days'])===['2026-01-05','2026-01-01'] && mp_if_summarize([],[],false)['days']===[],'no zero days between activities or in an empty report');

$yearBoundary = new DateTimeImmutable('2027-01-01 00:30:00 UTC');
$losAngeles = $yearBoundary->setTimezone(new DateTimeZone('America/Los_Angeles'));
$tokyo = $yearBoundary->setTimezone(new DateTimeZone('Asia/Tokyo'));
$yearDays = mp_if_summarize([], ['2026-12-01 12:00:00', '2027-01-01 00:00:00'], false, $tokyo->getTimezone())['days'];
check(array_keys($yearDays) === ['2027-01-01', '2026-12-01'], 'days stay keyed and ordered by ISO date across New Year');
check(mp_if_day_label('2026-12-01', $losAngeles) === 'Tue, Dec 1', 'omit the current local year in Los Angeles');
check(mp_if_day_label('2026-12-01', $tokyo) === 'Tue, Dec 1, 2026', 'include the prior year once Tokyo reaches January');
check(mp_if_day_label('2027-01-01', $tokyo) === 'Fri, Jan 1', 'omit the new local year in Tokyo');

foreach ([800=>'0.8 s',2600=>'2.6 s',52000=>'52 s',60000=>'1 min',172000=>'2 min 52 s'] as $ms=>$words) {
    check(mp_if_duration($ms)===$words && mp_if_duration($ms,true)==='at least '.$words,'elapsed time and stopped lower bound: '.$words);
}
check(mp_if_duration(null,true)==='—' && mp_if_windows_build(null)==='—','missing measurements stay empty');
foreach ([19045=>'Windows 10 (19045)',21999=>'Windows 10 (21999)',22000=>'Windows 11 (22000)',26100=>'Windows 11 (26100)'] as $build=>$words)
    check(mp_if_windows_build($build)===$words,'Windows name at build '.$build);
$stream = static fn(int $sent,int $aborted): array => $at('installer_artifact',mp_if_detail('installer_artifact',$attempt,$client,
    ['result'=>'ok','module'=>'core','bytes'=>5200000,'sent'=>$sent,'aborted'=>$aborted]),'2026-01-02 00:00:00');
check($where([$stream(5200000,0)])==='The server sent an installer file (5.2 MB)','completed server transfer uses decimal megabytes');
check($where([$stream(1000,1)])==='The download was cut off before it finished','interrupted transfer explains the last step');
echo "PASS install funnel: $checks checks\n";
