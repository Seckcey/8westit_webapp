<?php
/** Immutable installer telemetry. Only the download ID crosses from ticket claims to audit detail. */
declare(strict_types=1);
require_once __DIR__.'/installer_delivery.php';

const MP_IF_GRACE_SECS = 604800;
const MP_IF_STAGES = [
    'bootstrap_start'=>'Starting setup', 'protected_cache'=>'Preparing protected storage',
    'security_preflight'=>'Checking security software', 'manifest_request'=>'Requesting instructions',
    'manifest_validation'=>'Checking instructions', 'customer_scope'=>'Checking the selected business',
    'artifact_download'=>'Downloading installer files', 'artifact_verification'=>'Verifying installer files',
    'artifact_size'=>'Checking file size', 'artifact_hash'=>'Checking file contents',
    'artifact_signature'=>'Checking the digital signature', 'artifact_publisher'=>'Checking the publisher',
    'artifact_signer_pin'=>'Checking the signing certificate', 'cache_promotion'=>'Saving verified files',
    'installer_launch'=>'Running Windows Installer', 'enrollment_verification'=>'Checking enrollment',
    'complete'=>'Setup finished',
];
const MP_IF_STATUSES = ['started','completed','failed','restart_required','pending'];
const MP_IF_CACHE_STEPS = [
    'not_started'=>'Before protected storage was set up',
    'paths_resolution'=>'Locating setup folders',
    'programdata_path'=>'Checking the ProgramData folder',
    'programdata_owner'=>'Checking the ProgramData owner',
    'programdata_acl'=>'Checking ProgramData permissions',
    'residue_inspection'=>'Looking for files from an earlier setup',
    'residue_evidence'=>'Checking files from an earlier setup',
    'residue_removal'=>'Removing leftover setup files',
    'vendor_validation'=>'Checking the 8WestIT folder',
    'vendor_security'=>'Securing the 8WestIT folder',
    'vendor_creation'=>'Creating the 8WestIT folder',
    'vendor_verification'=>'Verifying the 8WestIT folder',
    'cache_validation'=>'Checking the installer cache',
    'cache_security'=>'Securing the installer cache',
    'cache_creation'=>'Creating the installer cache',
    'cache_verification'=>'Verifying the installer cache',
    'result_log_validation'=>'Checking the setup result log',
    'result_log_create'=>'Creating the setup result log',
    'result_log_security'=>'Securing the setup result log',
    'result_log_verification'=>'Verifying the setup result log',
];
// Match Bitdefender before Defender, which is also part of its name.
const MP_IF_PRODUCTS = ['bitdefender'=>'Bitdefender','defender'=>'Microsoft Defender','avast'=>'Avast','avg'=>'AVG',
    'norton'=>'Norton','mcafee'=>'McAfee','sophos'=>'Sophos','eset'=>'ESET','kaspersky'=>'Kaspersky',
    'trendmicro'=>'Trend Micro','malwarebytes'=>'Malwarebytes','webroot'=>'Webroot','crowdstrike'=>'CrowdStrike',
    'sentinelone'=>'SentinelOne','other'=>'Other'];

function mp_if_attempt(string $subkey, ?string $ticket): ?array
{
    $claims = $ticket === null ? null : id_install_ticket_claims($subkey,$ticket);
    if ($claims === null) return null;
    $claims['dl'] = substr(hash_hmac('sha256','milepost:install-funnel:attempt:v1'.$claims['nonce'],$subkey),0,16);
    unset($claims['nonce']);
    return $claims;
}

function mp_if_in_grace(array $attempt, int $now): bool
{
    return $attempt['iat'] <= $now + ID_CLOCK_SKEW && $attempt['exp'] >= $now - MP_IF_GRACE_SECS;
}

function mp_if_int(mixed $value, int $min, int $max): bool
{
    return is_int($value) && $value >= $min && $value <= $max;
}

/** Normalize only the finite fields we can persist. json_decode in object mode distinguishes {} from []. */
function mp_if_parse_stage(string $body): ?array
{
    if (strlen($body) > 2048) return null;
    $object = json_decode($body,false,8);
    if (!$object instanceof stdClass) return null;
    $r = get_object_vars($object);
    $bounds = ['elapsed_ms'=>86400000,'duration_ms'=>86400000,'bytes'=>2000000000,'http_status'=>599,'os_build'=>999999];
    if (array_diff(array_keys($r), ['v','stage','status','exit_code','detail','av',...array_keys($bounds)])
        || ($r['v'] ?? null) !== 1 || !in_array($r['stage'] ?? null,array_keys(MP_IF_STAGES),true)
        || !in_array($r['status'] ?? null,MP_IF_STATUSES,true) || !mp_if_int($r['exit_code'] ?? null,-2147483648,4294967295)) return null;
    foreach ($bounds as $field=>$max) {
        if (array_key_exists($field,$r) && !mp_if_int($r[$field],0,$max)) return null;
    }
    $http = $r['http_status'] ?? 0;
    if ($http > 0 && $http < 100) return null;
    if (array_key_exists('detail',$r) && !in_array($r['detail'],array_keys(MP_IF_CACHE_STEPS),true)) return null;
    if (array_key_exists('av',$r) && (!is_array($r['av']) || count($r['av']) > 8)) return null;
    $slugs = [];
    foreach ($r['av'] ?? [] as $product) {
        if (!is_string($product) || mb_strlen($product,'UTF-8') > 64) return null;
        $name = preg_replace('/[\s_-]+/u','',strtolower($product));
        $slug = 'other';
        foreach (array_keys(MP_IF_PRODUCTS) as $vendor) {
            if (str_contains($name,$vendor)) { $slug = $vendor; break; }
        }
        $slugs[$slug] = true;
    }
    ksort($slugs,SORT_STRING);
    return ['src'=>'bootstrap','stage'=>$r['stage'],'status'=>$r['status'],'exit'=>$r['exit_code'],'detail'=>$r['detail'] ?? '-',
        'ms'=>$r['elapsed_ms'] ?? 0,'dur'=>$r['duration_ms'] ?? 0,'bytes'=>$r['bytes'] ?? 0,
        'http'=>$http,'os'=>$r['os_build'] ?? 0,'av'=>implode(',',array_keys($slugs)) ?: '-'];
}

/** Internal callers supply classified fields. Reject a bad value even if a future caller skips the parser. */
function mp_if_detail(string $action, array $attempt, string $client, array $fields): ?string
{
    if (!preg_match('/^[a-f0-9]{16}$/D',$attempt['dl'] ?? '')) return null;
    $enums = match ($action) {
        'installer_manifest'=>['result'=>['ok','refused'],'reason'=>['ok','ticket_expired','key_inactive','customer_guard','catalog','evidence','other'],
            'layout'=>['embedded','modular'],'variant'=>['lite','full']],
        'installer_artifact'=>['result'=>['ok','refused'],'module'=>['core','execution','remote']],
        'installer_enrollment_check'=>['phase'=>['preflight','verify'],'result'=>['ok','existing_identity','unavailable']],
        'installer_stage'=>['src'=>['bootstrap'],'stage'=>array_keys(MP_IF_STAGES),'status'=>MP_IF_STATUSES,'detail'=>['-',...array_keys(MP_IF_CACHE_STEPS)]],
        default=>null,
    };
    if ($enums === null) return null;
    foreach ($enums as $key=>$allowed) if (!in_array($fields[$key] ?? null,$allowed,true)) return null;
    $bounds = match ($action) {
        'installer_artifact'=>['bytes'=>[0,PHP_INT_MAX],'sent'=>[0,PHP_INT_MAX],'aborted'=>[0,1]],
        'installer_stage'=>['exit'=>[-2147483648,4294967295],'ms'=>[0,86400000],'dur'=>[0,86400000],
            'bytes'=>[0,2000000000],'http'=>[0,599],'os'=>[0,999999]],
        default=>[],
    };
    foreach ($bounds as $key=>[$min,$max]) if (!mp_if_int($fields[$key] ?? null,$min,$max)) return null;
    $order = [...array_keys($enums),...array_keys($bounds)];
    if ($action === 'installer_stage') {
        $av = $fields['av'] ?? null;
        if (!is_string($av) || ($av !== '-' && (count(explode(',',$av)) > 8 || array_diff(explode(',',$av),array_keys(MP_IF_PRODUCTS))))
            || ($fields['http'] > 0 && $fields['http'] < 100)) return null;
        $order = ['src','stage','status','exit','detail','ms','dur','bytes','http','os','av'];
    }
    $parts = ['dl='.$attempt['dl']];
    foreach ($order as $key) $parts[] = $key.'='.$fields[$key];
    $parts[] = 'client='.$client;
    return implode(' ',$parts);
}

/** Resolve only the signed row id. Never retain the resolver's key or other credential fields. */
function mp_if_owner(array $attempt): ?array
{
    try {
        $row = tenant_resolve_by('enrollment_key_id',$attempt['kid']);
        $gate = mp_enroll_tenant_gate($row);
        if (!$gate['ok'] || $gate['tenant_id'] < 1) return null;
        return ['tenant'=>$gate['tenant_id'],'client'=>(string)$row['client_name'],'variant'=>id_variant_for_row($row)];
    } catch (Throwable) { return null; }
}

/** Serialize the count and insert for this attempt only. Delivery never takes an enrollment lock. */
function mp_if_record(array $attempt, array $owner, string $action, array $fields): int
{
    try {
        if ($action === 'installer_manifest') $fields['variant'] ??= $owner['variant'];
        $detail = mp_if_detail($action,$attempt,$owner['client'],$fields);
        if ($detail === null) return 400;
        $pdo = db();
        $lock = 'mp:install-funnel:'.$owner['tenant'].':'.$attempt['dl'];
        $acquire = $pdo->prepare('SELECT GET_LOCK(?, 1)');
        $acquire->execute([$lock]);
        $locked = (int)$acquire->fetchColumn() === 1;
        try {
            $count = $pdo->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id = ?
                AND created_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY AND detail LIKE ?
                AND action IN ('installer_manifest','installer_artifact','installer_enrollment_check','installer_stage')");
            $count->execute([$owner['tenant'],'dl='.$attempt['dl'].' %']);
            if ((int)$count->fetchColumn() >= 60) return 429;
            if ($locked) mp_audit_write($pdo,$owner['tenant'],null,null,$action,$detail,null,true);
        } finally {
            if ($locked) {
                try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); } catch (Throwable) { }
            }
        }
    } catch (Throwable) { /* A failed audit is never an installer failure. */ }
    return 204;
}

/** Finish the response on PHP-FPM before any telemetry I/O. Other SAPIs run this at shutdown. */
function mp_if_defer(callable $write): void
{
    register_shutdown_function(static function () use ($write): void {
        try {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            $write();
        } catch (Throwable) { }
    });
}

function mp_if_after_response(?array $attempt, string $action, array $fields): void
{
    if ($attempt === null) return;
    mp_if_defer(static function () use ($attempt,$action,$fields): void {
        $owner = mp_if_owner($attempt);
        if ($owner !== null) mp_if_record($attempt,$owner,$action,$fields);
    });
}

function mp_if_days(mixed $value): int
{
    return in_array($value,['7','14','30','90'],true) ? (int)$value : 14;
}

/** The client is the only free-text field. Its contents never participate in parsing another field. */
function mp_if_event(array $row): ?array
{
    if ($row['action'] === 'agent_download_immutable') {
        if (!preg_match('/^client=(.*) variant=(?:lite|full) dl=([a-f0-9]{16})$/sD',$row['detail'],$m)) return null;
        return ['dl'=>$m[2],'client'=>$m[1]];
    }
    if (!preg_match('/^dl=([a-f0-9]{16}) ([^\r\n]*?) client=(.*)$/sD',$row['detail'],$m)) return null;
    $event = ['dl'=>$m[1],'client'=>$m[3]];
    foreach (explode(' ',$m[2]) as $pair) {
        $parts = explode('=',$pair,2);
        if (count($parts) !== 2 || isset($event[$parts[0]])) return null;
        $event[$parts[0]] = $parts[1];
    }
    return $event;
}

const MP_IF_DAY = ['downloads'=>0,'started'=>0,'instructions'=>0,'downloaded'=>0,'installed'=>0,'failed'=>0,'windows'=>0];
const MP_IF_SERVER_STEPS = [
    'download'=>'Downloaded setup file', 'installer_manifest'=>'Requested setup instructions',
    'installer_artifact'=>'Requested an installer file', 'installer_enrollment_check'=>'Checked enrollment',
];

/** Fold the chronological events for one download. A repeat event counts only once on its UTC day. */
function mp_if_add_attempt(array &$report, array $events, bool $failedOnly): void
{
    if (!$events) return;
    $run = ['download'=>null,'client'=>$events[0]['client'],'result'=>'Downloaded, not started','stage'=>'download','stream'=>null,
        'detail'=>'-','http'=>0,'exit'=>null,'ms'=>null,'speed'=>null,'av'=>'-','os'=>null];
    $days = [];
    $startDay = null;
    $explicitStart = false;
    $finished = false;
    $terminal = false;
    foreach ($events as $e) {
        $day = substr($e['time'],0,10);
        if ($e['action'] === 'agent_download_immutable') {
            $days[$day]['downloads'] = true;
            $run['download'] ??= $e['time'];
            continue;
        }
        $startDay ??= $day; // Also covers a pre-deploy CMD which can only produce server events.
        if (!$terminal) $run['result'] = 'Stopped';
        if ($e['action'] !== 'installer_stage') {
            if (!$terminal) {
                $run['stage'] = $e['action'];
                $run['stream'] = null;
                if ($e['action'] === 'installer_artifact' && ($e['result'] ?? '') === 'ok') {
                    $run['stream'] = (int)($e['aborted'] ?? 0) ? 'Server detected a disconnect'
                        : 'Server streamed '.number_format((int)($e['sent'] ?? 0)).' bytes';
                }
            }
            if ($e['action'] === 'installer_manifest' && ($e['result'] ?? '') === 'ok') $days[$day]['instructions'] = true;
            continue;
        }
        $stage = $e['stage'] ?? '';
        $status = $e['status'] ?? '';
        if (!isset(MP_IF_STAGES[$stage]) || !in_array($status,MP_IF_STATUSES,true)) continue;
        if ($stage === 'bootstrap_start' && $status === 'started') {
            $explicitStart = true;
            $days[$day]['started'] = true;
            $terminal = false;
            $run = array_replace($run,['result'=>'Stopped','exit'=>null,'ms'=>null,'speed'=>null,'av'=>'-','os'=>null,'detail'=>'-','http'=>0]);
        }
        if (!$terminal || $status === 'failed' || $stage === 'complete') {
            $run['stage'] = $stage;
            $run['stream'] = null;
            if ((int)($e['ms'] ?? 0) > 0) $run['ms'] = (int)$e['ms'];
        }
        if (($e['av'] ?? '-') !== '-') $run['av'] = $e['av'];
        if ((int)($e['os'] ?? 0) > 0) $run['os'] = (int)$e['os'];
        if ($stage === 'artifact_download' && $status === 'completed') {
            $days[$day]['downloaded'] = true;
            if ((int)($e['dur'] ?? 0) > 0 && (int)($e['bytes'] ?? 0) > 0) $run['speed'] = (float)$e['bytes'] / (int)$e['dur'] / 1000;
        }
        if ($stage === 'installer_launch' && in_array($status,['completed','restart_required'],true)) {
            $run['exit'] = (int)$e['exit'];
        }
        if ($status === 'failed') {
            $days[$day]['failed'] = true;
            $run['result'] = 'Failed';
            $run['detail'] = $e['detail'] ?? '-';
            $run['http'] = (int)($e['http'] ?? 0);
        } elseif ($stage === 'complete' && in_array($status,['completed','restart_required','pending'],true)) {
            $finished = true;
            $days[$day]['installed'] = true;
            $run['result'] = match ($status) {
                'restart_required'=>'Installed, restart needed', 'pending'=>'Installed, check-in not confirmed', default=>'Installed',
            };
            $run['detail'] = '-';
            $run['http'] = 0;
        } else { continue; }
        $terminal = true;
        $run['exit'] = (int)$e['exit'];
    }
    if ($startDay !== null && !$explicitStart) $days[$startDay]['started'] = true;
    if ($run['download'] !== null) ++$report['downloads'];
    if ($startDay !== null) ++$report['started'];
    if ($finished) ++$report['finished'];
    foreach ($days as $day=>$counts) {
        $report['days'][$day] ??= MP_IF_DAY;
        foreach ($counts as $key=>$_) ++$report['days'][$day][$key];
    }
    if ((!$failedOnly || $run['result'] === 'Failed') && count($report['attempts']) < 100) $report['attempts'][] = $run;
}

/** Rows arrive grouped by download, newest attempt first. Only one attempt's events need buffering. */
function mp_if_summarize(iterable $rows, array $windows, bool $failedOnly): array
{
    $report = ['downloads'=>0,'started'=>0,'finished'=>0,'days'=>[],'attempts'=>[]];
    foreach ($windows as $day=>$n) $report['days'][$day] = array_replace(MP_IF_DAY,['windows'=>(int)$n]);
    $current = null;
    $group = [];
    foreach ($rows as $row) {
        $event = mp_if_event($row);
        if ($event === null) continue;
        if ($current !== $event['dl']) {
            mp_if_add_attempt($report,$group,$failedOnly);
            $current = $event['dl'];
            $group = [];
        }
        $group[] = ['action'=>$row['action'],'time'=>$row['created_at']]+$event;
    }
    mp_if_add_attempt($report,$group,$failedOnly);
    krsort($report['days'],SORT_STRING);
    return $report;
}

function mp_if_report(PDO $pdo, int $tenant, int $days, bool $failedOnly): array
{
    $days = mp_if_days((string)$days);
    $today = new DateTimeImmutable('today',new DateTimeZone('UTC'));
    $from = $today->modify('-'.($days-1).' days')->format('Y-m-d');
    $until = $today->modify('+1 day')->format('Y-m-d');
    $bind = [$tenant,$from,$until];
    $enroll = $pdo->prepare("SELECT DATE(a.created_at) AS day, COUNT(*) AS computers FROM audit_log a
        JOIN agents g ON g.id=a.agent_id AND g.tenant_id=a.tenant_id WHERE a.tenant_id = ?
        AND a.created_at >= ? AND a.created_at < ? AND a.action='enroll' AND g.os_name LIKE '%Windows%' GROUP BY DATE(a.created_at)");
    $enroll->execute($bind);
    $windows = $enroll->fetchAll(PDO::FETCH_KEY_PAIR);
    for ($offset=0;$offset<$days;++$offset) $windows[$today->modify("-$offset days")->format('Y-m-d')] ??= 0;
    $buffered = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
    if ($buffered) $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    try {
        $stmt = $pdo->prepare("WITH events AS (
            SELECT id,created_at,action,detail,CASE WHEN action='agent_download_immutable' THEN SUBSTR(detail,-16)
                ELSE SUBSTR(detail,4,16) END AS attempt_id
            FROM audit_log WHERE tenant_id = ? AND created_at >= ? AND created_at < ?
            AND action IN ('agent_download_immutable','installer_manifest','installer_artifact','installer_enrollment_check','installer_stage')
        ) SELECT id,created_at,action,detail FROM events
          ORDER BY MAX(created_at) OVER (PARTITION BY attempt_id) DESC, MAX(id) OVER (PARTITION BY attempt_id) DESC, created_at,id");
        $stmt->execute($bind);
        return mp_if_summarize($stmt,$windows,$failedOnly);
    } finally {
        if (isset($stmt)) $stmt->closeCursor();
        if ($buffered) $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);
    }
}
