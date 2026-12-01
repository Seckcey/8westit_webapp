<?php
/** Actual HTTP routes on a disposable pool database with two synthetic tenants. */
declare(strict_types=1);
define('MP_INSTALLER_ENROLLMENT_TEST_BOOTSTRAP',true);
require __DIR__.'/customer_portal_mysql_test.php';
require_once $root.'/lib/installer_funnel.php';
require_once $root.'/lib/windows_package.php';
foreach (['download','installer_manifest','installer_artifact','installer_enrollment','installer_stage','install_report'] as $route)
    copy(__DIR__.'/../public/'.$route.'.php',$root.'/public/'.$route.'.php');
mkdir($root.'/installers',0700);
mkdir($root.'/resources',0700);
copy(__DIR__.'/../resources/immutable_installer_bootstrap.ps1',$root.'/resources/immutable_installer_bootstrap.ps1');
copy(__DIR__.'/../../agent/signing/signing-manifest.json',$root.'/installers/signing-manifest.json');
$media = 'Inert synthetic installer fixture';
$evidencePath = $root.'/installers/immutable-artifact-evidence.json';
$records = [];
foreach (['lite','full'] as $variant) {
    $filename = 'agent-template-'.$variant.'.msi';
    file_put_contents($root.'/installers/'.$filename,$media);
    $records[] = ['variant'=>$variant,'filename'=>$filename,'sizeBytes'=>strlen($media),'sha256'=>hash('sha256',$media),
        'signature'=>['status'=>'Valid','signerSubject'=>'CN=Synthetic test','thumbprint'=>str_repeat('A',40),'digestAlgorithm'=>'SHA256','timestamp'=>null]];
}
file_put_contents($evidencePath,json_encode(['kind'=>'milepost-immutable-artifact-evidence','schemaVersion'=>'1.0.0','artifacts'=>$records]));
$config['installer_delivery']['allowed_thumbprints'] = [str_repeat('A',40)];
$saveConfig = static function () use (&$config,$root): void {
    file_put_contents($root.'/config/config.php','<?php return '.var_export($config,true).';');
};
$saveConfig();
$key = bin2hex(random_bytes(32));
$p->prepare('INSERT INTO enrollment_keys(client_id,key_value) VALUES(10,?)')->execute([$key]);
$kid = (int)$p->lastInsertId();
$subkey = id_derive_subkey($config['app_secret']);
$share = id_make_share_token($subkey,$kid);
$stage = ['v'=>1,'stage'=>'bootstrap_start','status'=>'started','exit_code'=>0,'os_build'=>22631];
$preflight = ['phase'=>'preflight','agent_uid'=>'','auth_token'=>'','proof'=>''];
$p->exec('CREATE TABLE users(id INT PRIMARY KEY,tenant_id INT,is_active INT,role VARCHAR(16),username VARCHAR(64),full_name VARCHAR(64))');
$p->exec("INSERT INTO users VALUES(7,1,1,'tech','test-tech','Test technician')");
mkdir($root.'/sessions',0700);
$sessionId = bin2hex(random_bytes(16));
file_put_contents($root.'/sessions/sess_'.$sessionId,'uid|i:7;auth_origin|s:5:"local";suite_preferences|'
    .serialize(['time_zone'=>'Asia/Tokyo','time_format'=>'24h']));
file_put_contents($root.'/public/ready.txt','ready');
$staffCookie = 'EIGHTWEST_RMM='.$sessionId;
$listener = stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);
$address = stream_socket_get_name($listener,false);
fclose($listener);
$process = proc_open([PHP_BINARY,'-d','opcache.enable_cli=0','-d','session.save_path='.$root.'/sessions','-S',$address,'-t',$root.'/public'],
    [0=>['pipe','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$pipes);
fclose($pipes[0]);
try {
    for ($i=0;$i<100;$i++) {
        $sock = @stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
        if ($sock) { fclose($sock); break; }
        usleep(20000);
    }
    $secrets = [$key,$share,$uuid(99)];
    $request = static function (string $route, ?string $credential=null, string $method='GET', array|string|null $body=null, string $cookie='') use ($address,$subkey,&$secrets): array {
        $headers = ['Content-Type: application/json'];
        if ($credential !== null) {
            $headers[] = 'Authorization: Milepost-Install '.$credential;
            $claims = id_install_ticket_claims($subkey,$credential);
            if ($claims !== null) array_push($secrets,$credential,$claims['nonce'],bin2hex($claims['nonce']),id_b64url_encode($claims['nonce']));
        }
        parse_str(parse_url($route,PHP_URL_QUERY) ?? '',$query);
        if (isset($query['t'])) $secrets[]=$query['t'];
        if ($cookie !== '') $headers[] = 'Cookie: '.$cookie;
        $opts = ['method'=>$method,'header'=>$headers,'ignore_errors'=>true,'follow_location'=>0,'timeout'=>5];
        if ($body !== null) $opts['content'] = is_string($body) ? $body : json_encode($body);
        $data = file_get_contents('http://'.$address.'/'.$route, false, stream_context_create(['http'=>$opts]));
        preg_match('~HTTP/\S+ (\d+)~',$http_response_header[0] ?? '',$m);
        $code = (int)($m[1] ?? 0);
        if (parse_url($route,PHP_URL_PATH) === 'installer_stage.php') {
            cp_check(str_contains(strtolower(implode(' ',$http_response_header ?? [])),'no-store'),'every stage response is no-store');
            cp_check($data === ($code===204 ? '' : '{"ok":false}'),'generic stage response body');
        }
        return [$code,$data,$http_response_header ?? []];
    };
    $beacon = static fn(?string $t,array|string $b) => $request('installer_stage.php',$t,'POST',$b);
    $rows = static function () use ($p,$request): array {
        // The single-worker test server finishes the preceding response's shutdown callbacks first.
        cp_check($request('ready.txt')[0]===200,'fixture server finished the preceding request');
        return $p->query("SELECT tenant_id,user_id,agent_id,action,detail FROM audit_log WHERE action IN
            ('agent_download_immutable','installer_manifest','installer_artifact','installer_enrollment_check','installer_stage') ORDER BY id")->fetchAll();
    };
    [$status,$cmd] = $request('download.php?t='.rawurlencode($share));
    cp_check($status===200 && str_starts_with($cmd,'@'), 'real download');
    $download = $rows()[0];
    cp_check((int)$download['tenant_id']===1 && preg_match('/^client=alpha variant=full dl=[a-f0-9]{16}$/D',$download['detail'])===1,'download tenant and ID');
    // The ticket on the existing immutable CMD record is the credential used by the remaining steps.
    cp_check(preg_match('~^::MP_TICKET_B64:([A-Za-z0-9+/=]+)\r?$~m',$cmd,$match)===1,'rendered ticket record');
    $ticket = base64_decode($match[1],true);
    $id = mp_if_attempt($subkey,$ticket)['dl'];
    cp_check(str_ends_with($download['detail'],'dl='.$id),'one ID for the download and its ticket');
    $manifest = static fn(string $t) => $request('installer_manifest.php',$t);
    $artifact = static fn(string $t) => $request('installer_artifact.php',$t);
    [$code,$empty,$headers] = $beacon($ticket,$stage);
    cp_check($code===204 && $empty==='' && str_contains(strtolower(implode(' ',$headers)),'no-store'),'accepted empty no-store beacon');
    [, , $errorHeaders] = $request('installer_stage.php',$ticket);
    foreach (['X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy', 'Content-Security-Policy'] as $name) {
        $matches = array_filter($errorHeaders, static fn($line) => stripos($line, $name.':') === 0);
        cp_check(count($matches) === 1 && in_array(reset($matches), $headers, true), '204 carries the same '.$name.' as a JSON refusal');
    }
    $products = ['Private test product','Microsoft Defender'];
    $beacon($ticket,['v'=>1,'stage'=>'security_preflight','status'=>'completed','exit_code'=>0,'av'=>$products]);
    cp_check($manifest($ticket)[0]===200 && $artifact($ticket)[1]===$media,'old and current bootstrap URLs retain exact media');
    foreach ([
        ['artifact_download','completed',['bytes'=>1000000,'duration_ms'=>1000]],
        ['installer_launch','started',[]],['installer_launch','completed',['duration_ms'=>500]],
        ['complete','completed',['elapsed_ms'=>2600]],
    ] as [$name,$status,$extra]) cp_check($beacon($ticket,['v'=>1,'stage'=>$name,'status'=>$status,'exit_code'=>0]+$extra)[0]===204,'success stage '.$name);
    $successRows = $rows();
    $counts = array_count_values(array_column($successRows,'action'));
    cp_check(($counts['agent_download_immutable'] ?? 0)===1 && ($counts['installer_manifest'] ?? 0)===1
        && ($counts['installer_artifact'] ?? 0)===1 && ($counts['installer_stage'] ?? 0)===6,'exact rows for one embedded attempt');
    $stages = [];
    foreach ($successRows as $row) {
        $event=mp_if_event($row);
        cp_check($event['dl']===$id,'all success events identify the issued download');
        if ($row['action']==='installer_stage') $stages[]=$event['stage'].'/'.$event['status'];
    }
    cp_check($stages===['bootstrap_start/started','security_preflight/completed','artifact_download/completed',
        'installer_launch/started','installer_launch/completed','complete/completed'],'ordered stage rows');
    $details = array_column($successRows,'detail');
    cp_check(in_array("dl=$id result=ok module=core bytes=".strlen($media).' sent='.strlen($media).' aborted=0 client=alpha',$details,true),'actual streamed bytes');
    cp_check(in_array("dl=$id result=ok reason=ok layout=embedded variant=full client=alpha",$details,true),'old embedded manifest audit');
    // Publish four synthetic catalog entries and fetch every selected Full file through its actual URL.
    $digest = hash('sha256',$media);
    $catalog = ['schema'=>MP_WP_SCHEMA,'source_clean'=>true,'source_commit'=>str_repeat('c',40),
        'versions'=>['agent'=>'1.26.19','msi'=>'1.26.19.0','companion'=>'0.1.14','executor'=>'0.160.1'],
        'features'=>['included'=>['agent','westy','execution'],'agent_exe_sha256'=>$digest,'companion_exe_sha256'=>$digest,
            'executor_sha256'=>$digest,'source_inventory_sha256'=>$digest]];
    foreach (['embedded','modular'] as $layout) foreach (['lite','full'] as $variant) {
        $package=['filename'=>id_installer_filename($variant),'sha256'=>$digest,'bytes'=>strlen($media),'payloads'=>[],
            'signature'=>['status'=>'Valid','digestAlgorithm'=>'SHA256','timestamp'=>'test-only',
                'signerSubject'=>'CN=8 West Ventures, LLC','thumbprint'=>str_repeat('A',40)]];
        if ($layout==='modular') foreach (mp_wp_modules($variant) as $module) $package['payloads'][]=[
            'module'=>$module,'filename'=>'milepost-'.$module.'.cab','bytes'=>strlen($media),'sha256'=>$digest];
        $catalog['packages'][$layout][$variant]=$package;
        $dir=$root.'/installers/packages/'.$catalog['source_commit'].'/'.$layout.'/'.$variant;
        mkdir($dir,0700,true);
        foreach ([$package,...$package['payloads']] as $file) file_put_contents($dir.'/'.$file['filename'],$media);
    }
    $catalogJson=json_encode($catalog,JSON_THROW_ON_ERROR);
    file_put_contents($root.'/installers/windows-package-catalog.json',$catalogJson);
    $config['installer_delivery']['package_catalog_sha256']=hash('sha256',$catalogJson); $saveConfig();
    $oldTicket = id_make_install_ticket($subkey,$kid,3600,time()-120);
    $oldId = mp_if_attempt($subkey,$oldTicket)['dl'];
    $old = json_decode($manifest($oldTicket)[1],true,16,JSON_THROW_ON_ERROR);
    cp_check($old['package']['layout']==='embedded' && $artifact($oldTicket)[1]===$media,'pre-deploy bootstrap embedded bridge under pinned catalog');
    $oldRows = array_filter($rows(),static fn($row) => str_starts_with($row['detail'],'dl='.$oldId.' '));
    cp_check(array_column($oldRows,'action')===['installer_manifest','installer_artifact'],'legacy calls work with server events alone');
    [$code,$json]=$request('installer_manifest.php?packages=1',$ticket);
    $modular=json_decode($json,true,16,JSON_THROW_ON_ERROR);
    cp_check($code===200 && $modular['package']['layout']==='modular','modern manifest');
    foreach (['core'=>$modular['artifact_url'],...array_column($modular['package']['payloads'],'url','module')] as $module=>$url) {
        cp_check($request('installer_artifact.php?'.parse_url($url,PHP_URL_QUERY),$ticket)[1]===$media,'catalog stream '.$module);
        $expected="dl=$id result=ok module=$module bytes=".strlen($media).' sent='.strlen($media).' aborted=0 client=alpha';
        cp_check(in_array($expected,array_column($rows(),'detail'),true),'catalog stream telemetry '.$module);
    }
    unset($config['installer_delivery']['package_catalog_sha256']); $saveConfig();
    $before = count($rows());
    foreach ([null,'malformed',id_make_install_ticket('wrong',$kid,60,$now),$share] as $bad) {
        foreach (['installer_stage.php','installer_manifest.php','installer_artifact.php','installer_enrollment.php'] as $route) {
            [$s] = $request($route.'?ticket='.urlencode($ticket),$bad,in_array($route,['installer_stage.php','installer_enrollment.php'],true)?'POST':'GET',$stage);
            cp_check($s===401,'unusable credential '.$route);
        }
    }
    cp_check($beacon($ticket,$stage+['unknown'=>1])[0]===400 && $beacon($ticket,str_repeat(' ',2049))[0]===400,'bad body');
    cp_check($request('installer_stage.php',$ticket)[0]===405 && count($rows())===$before,'bad method and forged requests add no rows');
    $expired = id_make_install_ticket($subkey,$kid,60,time()-61);
    $refused = '{"ok":false,"error":"unauthorized"}';
    cp_check(array_slice($manifest($expired),0,2)===[401,$refused], 'manifest expiry response byte-for-byte');
    cp_check($artifact($expired)[0]===401 && $request('installer_enrollment.php',$expired,'POST',$preflight)[0]===401,'delivery and enrollment still expire');
    cp_check($beacon($expired,['v'=>1,'stage'=>'manifest_request','status'=>'failed','exit_code'=>1,'http_status'=>401])[0]===204,'expired failure accepted');
    cp_check($beacon(id_make_install_ticket($subkey,$kid,60,time()-60-MP_IF_GRACE_SECS+5),$stage)[0]===204,'inside grace');
    cp_check($beacon(id_make_install_ticket($subkey,$kid,60,time()-61-MP_IF_GRACE_SECS),$stage)[0]===401,'outside grace');
    $inactiveTicket=id_make_install_ticket($subkey,$kid,3600,time());
    $p->prepare('UPDATE enrollment_keys SET is_active=0 WHERE id=?')->execute([$kid]);
    cp_check($manifest($inactiveTicket)[0]===401 && $beacon($inactiveTicket,$stage)[0]===204,'inactive row is telemetry only');
    $p->prepare('UPDATE enrollment_keys SET is_active=1 WHERE id=?')->execute([$kid]);
    cp_check($request('installer_manifest.php?bad=1',$ticket)[0]===401,'catalog refusal');
    rename($evidencePath,$evidencePath.'.away');
    cp_check($manifest($ticket)[0]===401,'evidence refusal');
    rename($evidencePath.'.away',$evidencePath);
    $config['base_url']='http://invalid.test'; $saveConfig();
    cp_check($manifest($ticket)[0]===401,'field validation refusal');
    $config['base_url']='https://support.8westit.com'; $saveConfig();
    $grant=mp_cp_enrollment_create($p,$cfg,$scope,['request_key'=>str_repeat('3',32),'platform'=>'windows'],time());
    $grantId=(int)$p->query('SELECT MAX(id) FROM enrollment_keys')->fetchColumn();
    $customerTicket=id_make_install_ticket($subkey,$grantId,3600,time());
    [$code,$json]=$request('installer_enrollment.php',$customerTicket,'POST',$preflight);
    cp_check($code===200,'enrollment check accepted');
    $verify=array_replace($preflight,['phase'=>'verify','proof'=>json_decode($json,true,16,JSON_THROW_ON_ERROR)['proof']]);
    cp_check($request('installer_enrollment.php',$customerTicket,'POST',$verify)[0]===200,'verification check accepted');
    foreach (['string'=>'"x"', 'number'=>'5', 'boolean'=>'true', 'list'=>'[1]', 'empty'=>'',
        '4097 bytes'=>str_pad(json_encode($preflight),4097)] as $kind=>$body) {
        $response = $request('installer_enrollment.php', $customerTicket, 'POST', $body);
        cp_check(array_slice($response,0,2) === [400,'{"ok":false,"reason":"unavailable"}'], 'original enrollment status and JSON for '.$kind);
    }
    cp_check($request('installer_enrollment.php',$customerTicket,'POST',array_replace($preflight,['agent_uid'=>$uuid(99),'auth_token'=>str_repeat('a',64)]))[0]===409,'existing identity');
    cp_feed($root,[]);
    cp_check($manifest($customerTicket)[0]===401,'customer guard refusal');
    cp_feed($root);
    $all = $rows(); $details = implode("\n",array_column($all,'detail'));
    foreach (['ticket_expired','key_inactive','customer_guard','catalog','evidence','other'] as $reason)
        cp_check(str_contains($details,'result=refused reason='.$reason.' '),'refusal class '.$reason);
    foreach (['phase=preflight result=ok','phase=preflight result=existing_identity','phase=preflight result=unavailable'] as $result)
        cp_check(str_contains($details,$result),'enrollment classification '.$result);
    foreach ($all as $row) cp_check((int)$row['tenant_id']===1 && $row['user_id']===null && $row['agent_id']===null,'attribution');
    foreach ([$ticket,$expired,$customerTicket,$key,$share,$products[0],$uuid(99),id_install_ticket_claims($subkey,$ticket)['nonce'],
        id_b64url_encode(id_install_ticket_claims($subkey,$ticket)['nonce'])] as $private)
        cp_check(!str_contains($details,$private),'no credentials or raw device inputs in audit');
    $capped = id_make_install_ticket($subkey,$kid,3600,time());
    for ($i=0;$i<60;$i++) cp_check($beacon($capped,$stage)[0]===204,'under cap');
    $count = count($rows());
    cp_check($beacon($capped,$stage)[0]===429 && $manifest($capped)[0]===200 && $artifact($capped)[1]===$media,'cap affects only telemetry');
    cp_check(count($rows())===$count,'cap is shared across actions');
    $p->prepare('UPDATE audit_log SET created_at=UTC_TIMESTAMP()-INTERVAL 8 DAY WHERE tenant_id=? AND detail LIKE ?')
        ->execute([1,'dl='.mp_if_attempt($subkey,$capped)['dl'].' %']);
    cp_check($beacon($capped,$stage)[0]===204,'cap window rolls');
    $capAttempt = mp_if_attempt($subkey,$capped);
    $capPrefix = 'dl='.$capAttempt['dl'].' %';
    $dateCapRows = $p->prepare('UPDATE audit_log SET created_at=? WHERE tenant_id=? AND detail LIKE ?');
    $firstPossible = $capAttempt['iat'] - ID_CLOCK_SKEW;
    $dateCapRows->execute([gmdate('Y-m-d H:i:s',$firstPossible),1,$capPrefix]);
    cp_check($beacon($capped,$stage)[0]===429,'rows at issuance minus clock skew count toward the cap');
    $dateCapRows->execute([gmdate('Y-m-d H:i:s',$firstPossible-1),1,$capPrefix]);
    cp_check($beacon($capped,$stage)[0]===204,'rows a second before the earliest possible event do not count');
    // This authentic ticket was issued before the seven-day cutoff and still falls within reporting grace.
    $older = id_make_install_ticket($subkey,$kid,14400,time()-MP_IF_GRACE_SECS-7200);
    $olderDetail = mp_if_detail('installer_stage',mp_if_attempt($subkey,$older),'alpha',mp_if_parse_stage(json_encode($stage)));
    $outsideWindow = $p->prepare("INSERT INTO audit_log (tenant_id,action,detail,created_at)
        SELECT tenant_id,'installer_stage',?,UTC_TIMESTAMP()-INTERVAL 7 DAY-INTERVAL 1 HOUR
        FROM audit_log WHERE tenant_id=? AND detail LIKE ? LIMIT 60");
    $outsideWindow->execute([$olderDetail,1,$capPrefix]);
    cp_check($outsideWindow->rowCount()===60 && $beacon($older,$stage)[0]===204,'seven days limits the count even when the ticket is older');
    $orphan=id_make_install_ticket($subkey,888888,60,time());
    $count=count($rows());
    cp_check($beacon($orphan,$stage)[0]===401 && $manifest($orphan)[0]===401 && count($rows())===$count,'deleted key writes nothing');
    $report = mp_if_report($p,1,14,false);
    cp_check(in_array('Installed',array_column($report['attempts'],'result'),true),'completed bootstrap appears');
    cp_check(mp_if_report($p,2,14,false)['attempts']===[],'cross-tenant attempts excluded');
    $p->prepare('INSERT INTO enrollment_keys(client_id,key_value) VALUES(20,?)')->execute([bin2hex(random_bytes(32))]);
    $foreignId=(int)$p->lastInsertId();
    $foreignTicket=id_make_install_ticket($subkey,$foreignId,60,time());
    $request('download.php?t='.urlencode(id_make_share_token($subkey,$foreignId)));
    $beacon($foreignTicket,['v'=>1,'stage'=>'artifact_hash','status'=>'failed','exit_code'=>1]);
    foreach ([[1,10,'Windows 11'],[2,20,'Microsoft Windows 11'],[2,20,'Windows 10'],[1,10,'Linux']] as [$tid,$client,$os]) {
        $p->prepare('INSERT INTO agents(tenant_id,client_id,os_name) VALUES(?,?,?)')->execute([$tid,$client,$os]);
        $agentId=(int)$p->lastInsertId();
        $p->prepare("INSERT INTO audit_log(tenant_id,agent_id,action,detail) VALUES(?,?,'enroll','')")->execute([$tid,$agentId]);
        if ($tid===2) $p->prepare("INSERT INTO audit_log(tenant_id,agent_id,action,detail) VALUES(1,?,'enroll','')")->execute([$agentId]);
    }
    $a=mp_if_report($p,1,14,false); $b=mp_if_report($p,2,14,false);
    cp_check(!in_array('gamma',array_column($a['attempts'],'client'),true) && array_unique(array_column($b['attempts'],'client'))===['gamma'],'both report directions isolated');
    cp_check($b['downloads']===1 && $b['started']===1 && $b['finished']===0
        && array_sum(array_column($a['days'],'windows'))===1 && array_sum(array_column($b['days'],'windows'))===2,'daily and period counts stay in tenant');
    $request('download.php?t='.urlencode($share)); // a download with no later activity
    foreach (['restart_required','pending'] as $status) {
        $t=id_make_install_ticket($subkey,$kid,60,time());
        $beacon($t,['v'=>1,'stage'=>'complete','status'=>$status,'exit_code'=>$status==='pending'?0:3010]);
    }
    $where = ['protected_cache'=>[224,['detail'=>'programdata_acl']],'manifest_request'=>[1,['http_status'=>401]],
        'artifact_hash'=>[1,[]],'installer_launch'=>[1603,[]]];
    foreach ($where as $stageName=>[$exit,$extra]) {
        $t=id_make_install_ticket($subkey,$kid,60,time());
        $beacon($t,['v'=>1,'stage'=>$stageName,'status'=>'failed','exit_code'=>$exit]+$extra);
    }
    [$code,$page]=$request('install_report.php',null,'GET',null,$staffCookie);
    cp_check($code===200 && str_contains($page,'1.00 MB/s') && str_contains($page,'2.6 s') && !str_contains($page,'gamma'),'authenticated page speed, time and isolation');
    $downloadedAt = $p->prepare("SELECT created_at FROM audit_log WHERE tenant_id=1 AND action='agent_download_immutable' AND detail=?");
    $downloadedAt->execute([$download['detail']]);
    $utc = $downloadedAt->fetchColumn();
    $tokyo = (new DateTimeImmutable($utc.' UTC'))->setTimezone(new DateTimeZone('Asia/Tokyo'));
    cp_check(preg_match('~<time datetime="[^"]+" title="'.preg_quote($utc,'~').' UTC">[^<]*'.preg_quote($tokyo->format('H:i'),'~').'</time>~',$page)===1,
        'download time uses the signed-in reader’s clock and zone, with UTC in the title');
    cp_check(str_contains($page,'data-phone="stack"') && str_contains($page,'data-label="Result"')
        && str_contains($page,'data-label="Where it stopped"') && str_contains($page,'data-label="Exit code">0</td>'),'stacked attempts retain result, reason and zero exit');
    foreach (['Installed','Installed, restart needed','Installed, check-in not confirmed','Failed','Stopped','Downloaded, not started'] as $label)
        cp_check(str_contains($page,'>'.htmlspecialchars($label,ENT_QUOTES).'</td>'),'rendered '.$label);
    [$code,$failedPage]=$request('install_report.php?days=7&show=failed',null,'GET',null,$staffCookie);
    cp_check($code===200 && !str_contains($failedPage,'>Installed</td>') && str_contains($failedPage,'HTTP 401')
        && str_contains($failedPage,'Checking ProgramData permissions') && str_contains($failedPage,'>1603</td>'),'failed filter and failure details');
    cp_check(str_contains($failedPage,'The downloaded installer was more than four hours old'),'failed page explains the expired download');
    cp_check($request('install_report.php',null,'POST',null,$staffCookie)[0]===405,'authenticated report is GET only');
    // A staff-issued share still delivers on the old path when the extra audit attribution is unavailable.
    $checkDownloadAudit = static function (int $rowId, string $client, bool $hasTenantColumn) use ($p,$request,$subkey): void {
        $lastId = (int)$p->query('SELECT MAX(id) FROM audit_log')->fetchColumn();
        [$code,$cmd] = $request('download.php?t='.rawurlencode(id_make_share_token($subkey,$rowId)));
        cp_check($code===200 && preg_match('~^::MP_TICKET_B64:([A-Za-z0-9+/=]+)\r?$~m',$cmd,$m)===1,'download remains usable without audit attribution');
        $dl = mp_if_attempt($subkey,base64_decode($m[1],true))['dl'];
        cp_check($request('ready.txt')[0]===200,'deferred fallback audit finished');
        $read = $p->prepare('SELECT * FROM audit_log WHERE id>? ORDER BY id');
        $read->execute([$lastId]);
        $rows = $read->fetchAll(PDO::FETCH_ASSOC);
        cp_check(count($rows)===1 && $rows[0]['action']==='agent_download_immutable'
            && $rows[0]['detail']==="client=$client variant=full dl=$dl",'exact legacy audit with the matching download ID');
        cp_check(array_key_exists('tenant_id',$rows[0])===$hasTenantColumn && ($rows[0]['tenant_id'] ?? null)===null,
            'fallback retains legacy tenant attribution');
    };
    $p->exec("UPDATE tenants SET status='suspended' WHERE id=2");
    try { $checkDownloadAudit($foreignId,'gamma',true); }
    finally { $p->exec("UPDATE tenants SET status='active' WHERE id=2"); }
    $p->exec('ALTER TABLE audit_log RENAME COLUMN tenant_id TO legacy_tenant_id');
    try { $checkDownloadAudit($kid,'alpha',false); }
    finally { $p->exec('ALTER TABLE audit_log RENAME COLUMN legacy_tenant_id TO tenant_id'); }
    // Compare exact responses on the same endpoint with audit writes made impossible.
    $beforeManifest = $manifest($ticket); $beforeArtifact = $artifact($ticket);
    $beforeVerify = $request('installer_enrollment.php',$customerTicket,'POST',$verify);
    $beforeCheck = $request('installer_enrollment.php',$customerTicket,'POST',array_replace($preflight,['agent_uid'=>$uuid(99),'auth_token'=>str_repeat('a',64)]));
    $p->exec("CREATE TRIGGER no_funnel_insert BEFORE INSERT ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit outage'");
    foreach ([[$beforeManifest,$manifest($ticket)],[$beforeArtifact,$artifact($ticket)],[$beforeVerify,$request('installer_enrollment.php',$customerTicket,'POST',$verify)],[$beforeCheck,
        $request('installer_enrollment.php',$customerTicket,'POST',array_replace($preflight,['agent_uid'=>$uuid(99),'auth_token'=>str_repeat('a',64)]))]] as [$before,$after])
        cp_check(array_slice($before,0,2)===array_slice($after,0,2),'response survives failed audit insertion');
    cp_check($request('download.php?t='.rawurlencode($share))[0]===200,'download survives audit outage');
    cp_check($request('install_report.php')[0]===302,'real report login boundary');
    $stored = implode("\n",array_column($rows(),'detail'));
    foreach (array_unique([...$secrets,...$p->query('SELECT key_value FROM enrollment_keys')->fetchAll(PDO::FETCH_COLUMN),$products[0]]) as $private) {
        cp_check(!str_contains($stored,$private),'no raw credential, nonce or endpoint-supplied name in any final funnel row');
    }
} finally {
    proc_terminate($process);
    proc_close($process);
}
echo "PASS install funnel HTTP and tenant checks: $checks\n";
