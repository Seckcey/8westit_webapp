<?php
/** Tenant-safe, read-only Google Android Management API inventory connector. */
declare(strict_types=1);

require_once __DIR__ . '/tenancy.php';

const MP_ANDROID_API_SCOPE = 'https://www.googleapis.com/auth/androidmanagement';
const MP_ANDROID_API_ROOT = 'https://androidmanagement.googleapis.com/v1';
const MP_ANDROID_MAX_PAGES = 100;
const MP_ANDROID_MAX_DEVICES = 10000;
const MP_ANDROID_SYNC_DEADLINE_SECONDS = 45;

final class AndroidManagementInvalid extends DomainException {}
final class AndroidManagementUnavailable extends RuntimeException
{
    public string $safeCode;
    public function __construct(string $safeCode)
    {
        $this->safeCode = preg_match('/^[a-z0-9_]{1,64}$/D', $safeCode) === 1
            ? $safeCode : 'provider_unavailable';
        parent::__construct($this->safeCode);
    }
}

function android_enterprise_name($value): ?string
{
    if (!is_string($value) || preg_match('/[\x00-\x20\x7f]/', $value)) return null;
    $value = trim($value);
    return preg_match('/^enterprises\/[A-Za-z0-9._-]{1,100}$/D', $value) === 1 ? $value : null;
}

function android_connection_ref($value): ?string
{
    if (!is_string($value)) return null;
    $value = trim($value);
    return preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $value) === 1 ? $value : null;
}

function android_resource_name($value, string $enterprise): ?string
{
    if (!is_string($value) || strlen($value) > 256) return null;
    $quoted = preg_quote($enterprise, '/');
    return preg_match('/^' . $quoted . '\/devices\/[A-Za-z0-9._-]{1,128}$/D', $value) === 1
        ? $value : null;
}

function android_text($value, int $max): string
{
    if (!is_string($value) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) return '';
    return trim(mb_substr($value, 0, $max));
}

function android_enum_text($value, int $max = 64): string
{
    if (!is_string($value) || strlen($value) > $max
        || preg_match('/^[A-Z][A-Z0-9_]*$/D', $value) !== 1) return '';
    return $value;
}

function android_api_time($value): ?string
{
    if (!is_string($value) || strlen($value) > 40
        || preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/D',$value,$m)!==1)return null;
    $fraction=str_pad(substr((string)($m[2]??''),0,6),6,'0');$zone=$m[3]==='Z'?'+00:00':$m[3];
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP',$m[1].'.'.$fraction.$zone);
    $errors=DateTimeImmutable::getLastErrors();
    if(!$date instanceof DateTimeImmutable||!($errors===false||((int)$errors['warning_count']===0&&(int)$errors['error_count']===0)))return null;
    return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/** @return array<string,mixed>|null */
function android_device_projection(array $raw, string $enterprise): ?array
{
    $name = android_resource_name($raw['name'] ?? null, $enterprise);
    if ($name === null) return null;
    $hardware = is_array($raw['hardwareInfo'] ?? null) ? $raw['hardwareInfo'] : [];
    $deviceId = substr($name, strrpos($name, '/') + 1);
    $compliant = array_key_exists('policyCompliant', $raw) && is_bool($raw['policyCompliant'])
        ? $raw['policyCompliant'] : null;
    $apiLevel = is_int($raw['apiLevel'] ?? null) && $raw['apiLevel'] >= 1 && $raw['apiLevel'] <= 1000
        ? $raw['apiLevel'] : null;
    $securityAlerts=[];
    if($compliant===false)$securityAlerts[]=['category'=>'policy_noncompliance','severity'=>'warning','reason'=>'POLICY_NOT_COMPLIANT','summary'=>'Google reports this device is not compliant with its assigned policy.'];
    $details=$raw['nonComplianceDetails']??[];
    if(is_array($details)&&array_is_list($details))foreach(array_slice($details,0,100)as$detail){
        if(!is_array($detail))continue;$reason=android_enum_text($detail['nonComplianceReason']??'',64);$setting=android_text($detail['settingName']??'',100);
        if($reason==='')continue;$summary='Policy setting needs attention'.($setting!==''?': '.$setting:'').'.';
        $securityAlerts[]=['category'=>'policy_noncompliance','severity'=>in_array($reason,['MANAGEMENT_MODE','INVALID_VALUE'],true)?'critical':'warning','reason'=>$reason,'summary'=>$summary];
    }
    $posture=is_array($raw['securityPosture']??null)?android_enum_text($raw['securityPosture']['devicePosture']??'',64):'';
    if($posture!==''&&!in_array($posture,['SECURE','POSTURE_SECURE'],true))$securityAlerts[]=['category'=>'device_posture','severity'=>'critical','reason'=>$posture,'summary'=>'Google reports a device security posture that needs attention.'];
    return [
        'resource_name' => $name,
        'device_id' => $deviceId,
        /* userName is a Google user resource name, not a human/device display label. */
        'display_name' => '',
        'manufacturer' => android_text($hardware['manufacturer'] ?? '', 128),
        'model' => android_text($hardware['model'] ?? '', 128),
        'serial_number' => android_text($hardware['serialNumber'] ?? '', 128),
        'management_mode' => android_enum_text($raw['managementMode'] ?? ''),
        'desired_state' => android_enum_text($raw['state'] ?? '', 32),
        'applied_state' => android_enum_text($raw['appliedState'] ?? '', 32),
        'policy_compliant' => $compliant,
        'api_level' => $apiLevel,
        'enrollment_time' => android_api_time($raw['enrollmentTime'] ?? null),
        'last_status_report_at' => android_api_time($raw['lastStatusReportTime'] ?? null),
        'last_policy_sync_at' => android_api_time($raw['lastPolicySyncTime'] ?? null),
        'security_alerts' => $securityAlerts,
    ];
}

/** Configuration contains references only; the service-account JSON stays outside the repository/web root. */
function android_connection_config(string $ref, ?array $root = null): ?array
{
    $root ??= cfg('android_management', []);
    if (!is_array($root) || !is_array($root['connections'] ?? null)) return null;
    $value = $root['connections'][$ref] ?? null;
    if (!is_array($value)) return null;
    $path = $value['credential_file'] ?? null;
    $project = $value['project_id'] ?? null;
    $absolute = is_string($path) && (str_starts_with($path, '/')
        || preg_match('/^[A-Za-z]:[\\\\\/]/D', $path) === 1);
    if (!is_string($path) || !is_string($project)
        || !$absolute || str_contains($path, '://')
        || preg_match('/^[a-z][a-z0-9-]{4,61}[a-z0-9]$/D', $project) !== 1) return null;
    if(is_link($path))return null;
    $canonical=realpath($path);$repoRoot=realpath(dirname(APP_ROOT));
    if($canonical===false||$repoRoot===false)return null;
    $normalized=str_replace('\\','/',$canonical);$rootNormalized=rtrim(str_replace('\\','/',$repoRoot),'/').'/';
    if(DIRECTORY_SEPARATOR==='\\'){$normalized=strtolower($normalized);$rootNormalized=strtolower($rootNormalized);}
    if(str_starts_with($normalized,$rootNormalized))return null;
    return ['credential_file' => $canonical, 'project_id' => $project];
}

/** Trusted server binding. This is the authorization boundary for enterprise discovery. */
function android_enterprise_binding(string $ref, ?array $root = null): ?array
{
    $ref=android_connection_ref($ref); if($ref===null)return null;
    $root??=cfg('android_management',[]);
    if(!is_array($root)||!is_array($root['enterprise_bindings']??null))return null;
    $value=$root['enterprise_bindings'][$ref]??null;
    if(!is_array($value))return null;
    $enterprise=android_enterprise_name($value['enterprise_name']??null);
    $connection=android_connection_ref($value['connection_ref']??null);
    $customer=$value['suite_customer_id']??null;
    if($enterprise===null||$connection===null||android_connection_config($connection,$root)===null
        ||!is_string($customer)||preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$customer)!==1)return null;
    return ['binding_ref'=>$ref,'enterprise_name'=>$enterprise,'connection_ref'=>$connection,'suite_customer_id'=>$customer];
}

function android_binding_matches_mapping(?array $binding,array $mapping):bool
{
    if($binding===null&&function_exists('android_signup_binding')){
        $signup=android_signup_binding((string)($mapping['binding_ref']??''));
        if($signup!==null
            &&isset($mapping['connection_ref'],$mapping['suite_customer_id'],$mapping['enterprise_name'])
            &&android_enterprise_name($mapping['enterprise_name'])!==null
            &&hash_equals((string)$signup['connection_ref'],(string)$mapping['connection_ref'])
            &&hash_equals((string)$signup['suite_customer_id'],(string)$mapping['suite_customer_id']))return true;
    }
    if($binding===null)return false;
    foreach(['binding_ref','enterprise_name','connection_ref','suite_customer_id']as$key)
        if(!isset($mapping[$key])||!hash_equals((string)$binding[$key],(string)$mapping[$key]))return false;
    return true;
}

/** @return array{type:string,project_id:string,client_email:string,private_key:string,token_uri:string}|null */
function android_service_account_read(string $path): ?array
{
    clearstatcache(true, $path);
    $before = @lstat($path);
    if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000 || $before['size'] > 32768
        || (($before['mode'] & 0077) !== 0 && DIRECTORY_SEPARATOR === '/')) return null;
    $handle = @fopen($path, 'rb');
    if ($handle === false) return null;
    try {
        $stat = fstat($handle);
        if (!is_array($stat) || $stat['ino'] !== $before['ino'] || $stat['dev'] !== $before['dev']
            || ($stat['mode'] & 0170000) !== 0100000) return null;
        $raw = stream_get_contents($handle, 32769);
    } finally { fclose($handle); }
    if (!is_string($raw) || strlen($raw) > 32768) return null;
    try { $json = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { return null; }
    if (!is_array($json) || ($json['type'] ?? null) !== 'service_account'
        || !is_string($json['project_id'] ?? null) || preg_match('/^[a-z][a-z0-9-]{4,61}[a-z0-9]$/D',$json['project_id'])!==1
        || !is_string($json['client_email'] ?? null)
        || preg_match('/^[^\s@]+@[^\s@]+\.iam\.gserviceaccount\.com$/D', $json['client_email']) !== 1
        || !is_string($json['private_key'] ?? null) || strlen($json['private_key']) > 16384
        || !str_starts_with($json['private_key'], '-----BEGIN'.chr(32).'PRIVATE'.chr(32).'KEY-----')
        || ($json['token_uri'] ?? null) !== 'https://oauth2.googleapis.com/token') return null;
    return ['type'=>'service_account','project_id'=>$json['project_id'],'client_email'=>$json['client_email'],
        'private_key'=>$json['private_key'],'token_uri'=>$json['token_uri']];
}

function android_b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function android_service_assertion(array $account, int $now): ?string
{
    if (!function_exists('openssl_sign')) return null;
    $header = android_b64url('{"alg":"RS256","typ":"JWT"}');
    $payload = json_encode(['iss'=>$account['client_email'],'scope'=>MP_ANDROID_API_SCOPE,
        'aud'=>$account['token_uri'],'iat'=>$now,'exp'=>$now + 3600], JSON_UNESCAPED_SLASHES);
    if (!is_string($payload)) return null;
    $unsigned = $header . '.' . android_b64url($payload);
    $signature = '';
    if (!openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) return null;
    return $unsigned . '.' . android_b64url($signature);
}

/** Transport signature: fn(method,url,headers,body,maxBytes): [status=>int,body=>string]. */
function android_http(string $method, string $url, array $headers, string $body, int $maxBytes, int $timeoutMs = 15000): array
{
    if (!function_exists('curl_init')) throw new AndroidManagementUnavailable('transport_unavailable');
    $timeoutMs=max(1,min(15000,$timeoutMs));
    $response = ''; $tooLarge = false; $retryAfter = null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_POSTFIELDS=>$body === '' ? null : $body, CURLOPT_RETURNTRANSFER=>false,
        CURLOPT_CONNECTTIMEOUT_MS=>min(5000,$timeoutMs), CURLOPT_TIMEOUT_MS=>$timeoutMs, CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_MAXREDIRS=>0,
        CURLOPT_HEADERFUNCTION=>static function($h,string$line)use(&$retryAfter):int{
            if(preg_match('/^Retry-After:\s*([0-9]{1,6})\s*$/i',trim($line),$m)===1)$retryAfter=max(0,min(86400,(int)$m[1]));
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION=>static function ($h, string $chunk) use (&$response,&$tooLarge,$maxBytes): int {
            if (strlen($response)+strlen($chunk)>$maxBytes) {$tooLarge=true;return 0;}
            $response.=$chunk; return strlen($chunk);
        }]);
    $ok = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($tooLarge) throw new AndroidManagementUnavailable('response_too_large');
    if ($ok === false) throw new AndroidManagementUnavailable('transport_error');
    return ['status'=>$status,'body'=>$response,'retry_after'=>$retryAfter];
}

function android_access_token(array $connection, ?callable $transport = null, ?int $now = null): string
{
    $account = android_service_account_read($connection['credential_file']);
    if ($account === null) throw new AndroidManagementUnavailable('credential_unavailable');
    if(!hash_equals((string)$connection['project_id'],$account['project_id']))
        throw new AndroidManagementUnavailable('credential_project_mismatch');
    $assertion = android_service_assertion($account, $now ?? time());
    if ($assertion === null) throw new AndroidManagementUnavailable('credential_signing_failed');
    $transport ??= 'android_http';
    $response = $transport('POST', $account['token_uri'], ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$assertion], '', '&', PHP_QUERY_RFC3986), 32768);
    if (($response['status'] ?? 0) !== 200 || !is_string($response['body'] ?? null))
        throw new AndroidManagementUnavailable('oauth_rejected');
    try { $json=json_decode($response['body'],true,8,JSON_THROW_ON_ERROR); } catch(Throwable $e) {
        throw new AndroidManagementUnavailable('oauth_invalid_response');
    }
    $token=$json['access_token']??null; $type=$json['token_type']??null;
    if (!is_string($token) || strlen($token)<20 || strlen($token)>8192 || preg_match('/[\r\n]/',$token)
        || !is_string($type) || strcasecmp($type,'Bearer')!==0)
        throw new AndroidManagementUnavailable('oauth_invalid_response');
    return $token;
}

/** @return list<array<string,mixed>> */
function android_provider_devices(string $enterprise, array $connection, ?callable $transport = null, ?callable $tokenProvider = null): array
{
    $enterprise = android_enterprise_name($enterprise) ?? throw new AndroidManagementInvalid('invalid enterprise');
    $transport ??= 'android_http'; $deadline=microtime(true)+MP_ANDROID_SYNC_DEADLINE_SECONDS;
    $token = $tokenProvider===null?android_access_token($connection,$transport):$tokenProvider($connection,$transport);
    if(!is_string($token)||strlen($token)<20||strlen($token)>8192||preg_match('/[\r\n]/',$token))
        throw new AndroidManagementUnavailable('oauth_invalid_response');
    $devices=[]; $pageToken='';
    for($page=0;$page<MP_ANDROID_MAX_PAGES;$page++) {
        $remainingMs=(int)floor(($deadline-microtime(true))*1000);
        if($remainingMs<=0)throw new AndroidManagementUnavailable('sync_deadline_exceeded');
        $query=['pageSize'=>100]; if($pageToken!=='')$query['pageToken']=$pageToken;
        $url=MP_ANDROID_API_ROOT.'/'.str_replace('%2F','/',rawurlencode($enterprise)).'/devices?'
            .http_build_query($query,'','&',PHP_QUERY_RFC3986);
        $response=$transport('GET',$url,['Authorization: Bearer '.$token],'',1048576,min(15000,$remainingMs));
        if(microtime(true)>$deadline)throw new AndroidManagementUnavailable('sync_deadline_exceeded');
        $status=(int)($response['status']??0);
        if($status!==200) throw new AndroidManagementUnavailable($status===403?'provider_forbidden':($status===404?'enterprise_not_found':'provider_http_error'));
        $responseBody=(string)($response['body']??'');
        try{$shape=json_decode($responseBody,false,32,JSON_THROW_ON_ERROR);$json=json_decode($responseBody,true,32,JSON_THROW_ON_ERROR);}catch(Throwable$e){
            throw new AndroidManagementUnavailable('provider_invalid_response');
        }
        $shapeDevices=is_object($shape)&&property_exists($shape,'devices')?$shape->devices:[];
        if(!is_object($shape)||!is_array($shapeDevices)||!is_array($json)||!is_array($json['devices']??[])
            ||!array_is_list($json['devices']??[]))throw new AndroidManagementUnavailable('provider_invalid_response');
        foreach($json['devices']??[] as$raw){
            if(!is_array($raw))throw new AndroidManagementUnavailable('provider_invalid_response');
            $projection=android_device_projection($raw,$enterprise);
            if($projection===null)throw new AndroidManagementUnavailable('provider_scope_mismatch');
            $devices[$projection['resource_name']]=$projection;
            if(count($devices)>MP_ANDROID_MAX_DEVICES)throw new AndroidManagementUnavailable('device_limit_exceeded');
        }
        $next=$json['nextPageToken']??'';
        if($next==='')return array_values($devices);
        if(!is_string($next)||strlen($next)>2048||preg_match('/[\x00-\x20\x7f]/',$next))
            throw new AndroidManagementUnavailable('provider_invalid_response');
        $pageToken=$next;
    }
    throw new AndroidManagementUnavailable('page_limit_exceeded');
}

function android_schema_available(PDO $pdo,int $tenantId): bool
{
    try { tenant_query($pdo,'SELECT 1 FROM android_enterprise_mappings WHERE tenant_id=? AND 1=0',[$tenantId],$tenantId);
        tenant_query($pdo,'SELECT 1 FROM android_devices WHERE tenant_id=? AND 1=0',[$tenantId],$tenantId); return true; }
    catch (Throwable $e) { return false; }
}

/** Canonical managed customers only: a live clients row with non-null suite identity. */
function android_managed_customers(PDO $pdo, int $tenantId): array
{
    return tenant_query($pdo,'SELECT id,name,suite_customer_id,suite_customer_version FROM clients
        WHERE tenant_id=? AND suite_customer_id IS NOT NULL AND suite_customer_version>0 ORDER BY name,id',
        [$tenantId],$tenantId)->fetchAll();
}

function android_available_bindings(PDO $pdo,int $tenantId): array
{
    $root=cfg('android_management',[]);$out=[];
    if(!is_array($root)||!is_array($root['enterprise_bindings']??null))return$out;
    $customers=android_managed_customers($pdo,$tenantId);$byId=[];
    foreach($customers as$c)$byId[(string)$c['suite_customer_id']]=$c;
    foreach(array_keys($root['enterprise_bindings'])as$ref){
        if(!is_string($ref))continue;$binding=android_enterprise_binding($ref,$root);
        if($binding===null||!isset($byId[$binding['suite_customer_id']]))continue;
        $out[]=$binding+['client_id'=>(int)$byId[$binding['suite_customer_id']]['id'],'client_name'=>(string)$byId[$binding['suite_customer_id']]['name']];
    }
    return$out;
}

function android_mapping_create(PDO $pdo,int $tenantId,int $clientId,string $bindingRef,int $actorId): int
{
    $binding=android_enterprise_binding($bindingRef)??throw new AndroidManagementInvalid('Choose an operator-approved Android enterprise binding.');
    return mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$clientId,$binding,$actorId):int{
        $suffix=(string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        $customer=tenant_query($tx,'SELECT id,suite_customer_id,suite_customer_version FROM clients
            WHERE id=? AND tenant_id=? AND suite_customer_id IS NOT NULL AND suite_customer_version>0'.$suffix,
            [$clientId,$tenantId],$tenantId)->fetch();
        if(!is_array($customer))throw new AndroidManagementInvalid('Choose an active suite-managed customer.');
        if(!hash_equals((string)$customer['suite_customer_id'],$binding['suite_customer_id']))
            throw new AndroidManagementInvalid('That Android enterprise is not approved for this customer.');
        $stmt=tenant_prepare($tx,'INSERT INTO android_enterprise_mappings
            (tenant_id,client_id,suite_customer_id,binding_ref,enterprise_name,connection_ref,created_by)
            VALUES (?,?,?,?,?,?,?)',$tenantId);
        $stmt->execute([$tenantId,$clientId,$customer['suite_customer_id'],$binding['binding_ref'],
            $binding['enterprise_name'],$binding['connection_ref'],$actorId]);
        return(int)$tx->lastInsertId();
    });
}

function android_mappings(PDO $pdo,int $tenantId): array
{
    return tenant_query($pdo,'SELECT m.*,c.name AS client_name FROM android_enterprise_mappings m
        JOIN clients c ON c.id=m.client_id AND c.tenant_id=m.tenant_id
        WHERE m.tenant_id=? AND c.suite_customer_id=m.suite_customer_id ORDER BY c.name,m.enterprise_name',
        [$tenantId],$tenantId)->fetchAll();
}

function android_devices_for_tenant(PDO $pdo,int $tenantId,?int $clientId=null): array
{
    if($clientId!==null)return tenant_query($pdo,'SELECT d.*,c.name AS client_name,m.enterprise_name FROM android_devices d
        JOIN clients c ON c.id=d.client_id AND c.tenant_id=d.tenant_id
        JOIN android_enterprise_mappings m ON m.id=d.mapping_id AND m.tenant_id=d.tenant_id
          AND m.client_id=d.client_id AND m.suite_customer_id=c.suite_customer_id
        WHERE d.tenant_id=? AND d.client_id=?
        ORDER BY c.name,d.inventory_state,d.last_status_report_at DESC,d.resource_name',[$tenantId,$clientId],$tenantId)->fetchAll();
    return tenant_query($pdo,'SELECT d.*,c.name AS client_name,m.enterprise_name FROM android_devices d
        JOIN clients c ON c.id=d.client_id AND c.tenant_id=d.tenant_id
        JOIN android_enterprise_mappings m ON m.id=d.mapping_id AND m.tenant_id=d.tenant_id
          AND m.client_id=d.client_id AND m.suite_customer_id=c.suite_customer_id
        WHERE d.tenant_id=?
        ORDER BY c.name,d.inventory_state,d.last_status_report_at DESC,d.resource_name',[$tenantId],$tenantId)->fetchAll();
}

function android_mapping_owned(PDO $pdo,int $tenantId,int $mappingId): ?array
{
    $row=tenant_query($pdo,'SELECT m.*,c.name AS client_name FROM android_enterprise_mappings m
        JOIN clients c ON c.id=m.client_id AND c.tenant_id=m.tenant_id
        WHERE m.id=? AND m.tenant_id=? AND c.suite_customer_id=m.suite_customer_id',
        [$mappingId,$tenantId],$tenantId)->fetch();
    return is_array($row)?$row:null;
}

/** Lock canonical client first, then its mapping, inside an active-tenant transaction. */
function android_mapping_lock(PDO $pdo,int $tenantId,int $mappingId): ?array
{
    $suffix=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
    $client=tenant_query($pdo,'SELECT c.id,c.suite_customer_id FROM clients c
        JOIN android_enterprise_mappings m ON m.client_id=c.id AND m.tenant_id=c.tenant_id
        WHERE m.id=? AND c.tenant_id=? AND c.suite_customer_id=m.suite_customer_id'.$suffix,
        [$mappingId,$tenantId],$tenantId)->fetch();
    if(!is_array($client))return null;
    $mapping=tenant_query($pdo,'SELECT * FROM android_enterprise_mappings
        WHERE id=? AND tenant_id=? AND client_id=? AND suite_customer_id=?'.$suffix,
        [$mappingId,$tenantId,(int)$client['id'],(string)$client['suite_customer_id']],$tenantId)->fetch();
    return is_array($mapping)?$mapping:null;
}

function android_sync(PDO $pdo,int $tenantId,int $mappingId,?callable $transport=null,?callable $beforeStore=null,?callable $tokenProvider=null): array
{
    $started=gmdate('Y-m-d H:i:s');
    $claim=mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$mappingId,$started):array{
        $mapping=android_mapping_lock($tx,$tenantId,$mappingId);
        if($mapping===null)throw new AndroidManagementInvalid('Android enterprise mapping was not found.');
        $revision=(int)$mapping['sync_revision']+1;
        tenant_query($tx,"UPDATE android_enterprise_mappings SET sync_revision=?,last_sync_status='never',
            last_sync_error='',last_sync_started_at=? WHERE id=? AND tenant_id=? AND sync_revision=?",
            [$revision,$started,$mappingId,$tenantId,(int)$mapping['sync_revision']],$tenantId);
        $mapping['sync_revision']=$revision;return$mapping;
    });
    try{
        if(!android_binding_matches_mapping(android_enterprise_binding((string)$claim['binding_ref']),$claim))
            throw new AndroidManagementUnavailable('binding_not_approved');
        $connection=android_connection_config((string)$claim['connection_ref']);
        if($connection===null)throw new AndroidManagementUnavailable('connection_not_configured');
        $devices=android_provider_devices((string)$claim['enterprise_name'],$connection,$transport,$tokenProvider);
    }
    catch(AndroidManagementUnavailable $e){
        mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$mappingId,$claim,$e):void{
            tenant_query($tx,"UPDATE android_enterprise_mappings SET last_sync_status='failed',last_sync_error=?,last_sync_finished_at=?
                WHERE id=? AND tenant_id=? AND sync_revision=?",[$e->safeCode,gmdate('Y-m-d H:i:s'),$mappingId,$tenantId,(int)$claim['sync_revision']],$tenantId);
        });throw$e;
    }
    if($beforeStore!==null)$beforeStore($pdo,$claim);
    $now=gmdate('Y-m-d H:i:s');
    try{mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$mappingId,$claim,$devices,$now):void{
        $mapping=android_mapping_lock($tx,$tenantId,$mappingId);
        foreach(['client_id','suite_customer_id','binding_ref','enterprise_name','connection_ref','sync_revision']as$key)
            if($mapping===null||(string)$mapping[$key]!== (string)$claim[$key])throw new AndroidManagementUnavailable('stale_sync');
        if(!android_binding_matches_mapping(android_enterprise_binding((string)$claim['binding_ref']),$claim))
            throw new AndroidManagementUnavailable('binding_not_approved');
        $seen=[];
        foreach($devices as$d){
            $seen[]=$d['resource_name'];
            $ownerSuffix=(string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
            $owner=tenant_query($tx,'SELECT id FROM android_devices WHERE tenant_id=? AND client_id=?
                AND mapping_id=? AND resource_name=?'.$ownerSuffix,
                [$tenantId,(int)$mapping['client_id'],$mappingId,$d['resource_name']],$tenantId)->fetch();
            if(is_array($owner)){
                tenant_query($tx,"UPDATE android_devices SET device_id=?,display_name=?,manufacturer=?,model=?,serial_number=?,
                    management_mode=?,desired_state=?,applied_state=?,policy_compliant=?,api_level=?,enrollment_time=?,
                    last_status_report_at=?,last_policy_sync_at=?,inventory_state='reported',last_seen_in_sync_at=?,missing_since=NULL
                    WHERE id=? AND tenant_id=? AND client_id=? AND mapping_id=?",
                    [$d['device_id'],$d['display_name'],$d['manufacturer'],$d['model'],$d['serial_number'],$d['management_mode'],
                     $d['desired_state'],$d['applied_state'],$d['policy_compliant'],$d['api_level'],$d['enrollment_time'],
                     $d['last_status_report_at'],$d['last_policy_sync_at'],$now,(int)$owner['id'],$tenantId,
                     (int)$mapping['client_id'],$mappingId],$tenantId);
                continue;
            }
            try{tenant_query($tx,"INSERT INTO android_devices
                (tenant_id,client_id,mapping_id,resource_name,device_id,display_name,manufacturer,model,serial_number,
                 management_mode,desired_state,applied_state,policy_compliant,api_level,enrollment_time,
                 last_status_report_at,last_policy_sync_at,inventory_state,last_seen_in_sync_at,missing_since)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'reported',?,NULL)",
                [$tenantId,(int)$mapping['client_id'],$mappingId,$d['resource_name'],$d['device_id'],
                 $d['display_name'],$d['manufacturer'],$d['model'],$d['serial_number'],$d['management_mode'],$d['desired_state'],
                 $d['applied_state'],$d['policy_compliant'],$d['api_level'],$d['enrollment_time'],$d['last_status_report_at'],
                 $d['last_policy_sync_at'],$now],$tenantId);}
            catch(PDOException$e){if((string)$e->getCode()==='23000')throw new AndroidManagementUnavailable('resource_owner_collision');throw$e;}
        }
        if($seen===[])tenant_query($tx,"UPDATE android_devices SET inventory_state='missing',missing_since=COALESCE(missing_since,?)
            WHERE tenant_id=? AND mapping_id=?",[$now,$tenantId,$mappingId],$tenantId);
        else{$placeholders=implode(',',array_fill(0,count($seen),'?'));tenant_query($tx,"UPDATE android_devices
            SET inventory_state='missing',missing_since=COALESCE(missing_since,?)
            WHERE tenant_id=? AND mapping_id=? AND resource_name NOT IN ($placeholders)",array_merge([$now,$tenantId,$mappingId],$seen),$tenantId);}
        tenant_query($tx,"UPDATE android_enterprise_mappings SET provider_verified_at=?,last_sync_status='ok',
            last_sync_error='',last_sync_finished_at=? WHERE id=? AND tenant_id=? AND sync_revision=?",
            [$now,$now,$mappingId,$tenantId,(int)$claim['sync_revision']],$tenantId);
    });}catch(AndroidManagementUnavailable$e){
        mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$mappingId,$claim,$e):void{
            tenant_query($tx,"UPDATE android_enterprise_mappings SET last_sync_status='failed',last_sync_error=?,last_sync_finished_at=?
                WHERE id=? AND tenant_id=? AND sync_revision=?",[$e->safeCode,gmdate('Y-m-d H:i:s'),$mappingId,$tenantId,(int)$claim['sync_revision']],$tenantId);
        });
        throw$e;
    }
    return ['status'=>'ok','devices'=>count($devices),'finished_at'=>$now,'projected_devices'=>$devices];
}

function android_setup_state(PDO $pdo,int $tenantId): array
{
    $schema=android_schema_available($pdo,$tenantId); $connections=[];
    $root=cfg('android_management',[]);
    if(is_array($root)&&is_array($root['connections']??null))foreach(array_keys($root['connections'])as$ref)
        if(is_string($ref)&&android_connection_ref($ref)!==null)$connections[$ref]=android_connection_config($ref)!==null;
    $mappings=$schema?android_mappings($pdo,$tenantId):[];$bindings=$schema?android_available_bindings($pdo,$tenantId):[];
    $verifiedCount=0;$latestFailed=false;$lastVerifiedAt=null;$connectionsReady=true;
    foreach($mappings as&$m){$bindingReady=android_binding_matches_mapping(android_enterprise_binding((string)$m['binding_ref']),$m);
        $m['setup_ready']=$bindingReady&&(($connections[(string)$m['connection_ref']]??false)===true);
        if($m['provider_verified_at']!==null&&$m['setup_ready']){if($lastVerifiedAt===null||(string)$m['provider_verified_at']>$lastVerifiedAt)$lastVerifiedAt=(string)$m['provider_verified_at'];}
        if($m['provider_verified_at']!==null&&$m['setup_ready'])$verifiedCount++;if($m['last_sync_status']==='failed')$latestFailed=true;
        if(!$m['setup_ready'])$connectionsReady=false;}unset($m);
    $allVerified=$mappings!==[]&&$verifiedCount===count($mappings)&&$connectionsReady;
    return ['schema_ready'=>$schema,'connections'=>$connections,'bindings'=>$bindings,'mappings'=>$mappings,'provider_verified'=>$allVerified,
        'last_verified_at'=>$lastVerifiedAt,'latest_failed'=>$latestFailed,
        'state'=>!$schema||$bindings===[]||$mappings===[]||!$connectionsReady?'setup_required':($latestFailed?'configured_with_error':($allVerified?'configured':'configured_unverified'))];
}
