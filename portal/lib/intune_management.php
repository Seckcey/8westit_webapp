<?php
/** Customer-owned Intune connection. Read-only Graph v1.0; no provider mutations. */
declare(strict_types=1);

final class IntuneUnavailable extends RuntimeException
{
    public function __construct(public readonly string $reason = 'provider_unavailable')
    { parent::__construct($reason); }
}

function mp_intune_uuid(mixed $value): bool
{
    return is_string($value) && $value !== '00000000-0000-0000-0000-000000000000'
        && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $value) === 1;
}

/** A Microsoft tenant belongs to one MSP/customer binding, never a shared flat MSP inventory. */
function mp_intune_binding(array $scope, mixed $root): ?array
{
    if (!is_array($root) || !is_array($root['bindings'] ?? null)) return null;
    $matches = [];
    foreach ($root['bindings'] as $value) {
        if (is_array($value) && ($value['provider_slug'] ?? null) === $scope['provider_slug']
            && ($value['suite_customer_id'] ?? null) === $scope['customer_id']) $matches[] = $value;
    }
    if (count($matches) !== 1) return null;
    $binding = $matches[0];
    if (!mp_intune_uuid($binding['entra_tenant_id'] ?? null)
        || !is_string($binding['credential_file'] ?? null)) return null;
    $owners = 0;
    foreach ($root['bindings'] as $value) {
        if (is_array($value) && ($value['entra_tenant_id'] ?? null) === $binding['entra_tenant_id']) $owners++;
    }
    if ($owners !== 1) return null;
    return $binding;
}

/** The secret file is outside source/web roots; no credentials in the customer response or database. */
function mp_intune_credentials(array $binding, string $sourceRoot): array
{
    $path = $binding['credential_file'];
    if (str_contains($path, '://') || (!str_starts_with($path, '/') && preg_match('/^[A-Za-z]:[\\\\\/]/D', $path) !== 1)
        || is_link($path)) throw new IntuneUnavailable('connection_unavailable');
    $canonical = realpath($path); $root = realpath($sourceRoot);
    if ($canonical === false || $root === false) throw new IntuneUnavailable('connection_unavailable');
    $normalized = str_replace('\\', '/', $canonical); $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
    if (DIRECTORY_SEPARATOR === '\\') { $normalized = strtolower($normalized); $root = strtolower($root); }
    if (str_starts_with($normalized, $root)) throw new IntuneUnavailable('connection_unavailable');
    clearstatcache(true, $path); $before = @lstat($path);
    if (!is_array($before) || ($before['mode'] & 0170000) !== 0100000 || $before['size'] > 16384
        || (DIRECTORY_SEPARATOR === '/' && ($before['mode'] & 0077) !== 0)) throw new IntuneUnavailable('connection_unavailable');
    $handle = @fopen($path, 'rb');
    if ($handle === false) throw new IntuneUnavailable('connection_unavailable');
    try {
        $stat = fstat($handle);
        if (!is_array($stat) || $stat['ino'] !== $before['ino'] || $stat['dev'] !== $before['dev']) {
            throw new IntuneUnavailable('connection_unavailable');
        }
        $raw = stream_get_contents($handle, 16385);
    } finally { fclose($handle); }
    try { $value = is_string($raw) && strlen($raw) <= 16384 ? json_decode($raw, true, 4, JSON_THROW_ON_ERROR) : null; }
    catch (JsonException) { $value = null; }
    if (!is_array($value) || ($value['tenant_id'] ?? null) !== $binding['entra_tenant_id']
        || !mp_intune_uuid($value['client_id'] ?? null) || !is_string($value['client_secret'] ?? null)
        || strlen($value['client_secret']) < 16 || strlen($value['client_secret']) > 4096
        || preg_match('/[\x00-\x20\x7f]/', $value['client_secret'])) throw new IntuneUnavailable('connection_unavailable');
    return $value;
}

function mp_intune_http(string $method, string $url, array $headers, string $body, int $timeoutMs): array
{
    $response = ''; $overflow = false; $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_CONNECTTIMEOUT_MS=>min(2000, $timeoutMs), CURLOPT_TIMEOUT_MS=>$timeoutMs,
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_MAXREDIRS=>0, CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_WRITEFUNCTION=>static function ($ch, string $chunk) use (&$response, &$overflow): int {
            if (strlen($response) + strlen($chunk) > 1048576) { $overflow = true; return 0; }
            $response .= $chunk; return strlen($chunk);
        }]);
    if ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    try {
        $ok = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $overflow) throw new IntuneUnavailable();
        return ['status'=>$status, 'body'=>$response];
    } finally { curl_close($ch); }
}

function mp_intune_json(array $response): array
{
    if (($response['status'] ?? null) !== 200) {
        throw new IntuneUnavailable(match ($response['status'] ?? 0) {
            401,403 => 'provider_access_required', 429 => 'provider_busy', default => 'provider_unavailable',
        });
    }
    $raw = $response['body'] ?? null;
    if (!is_string($raw) || strlen($raw) > 1048576) throw new IntuneUnavailable();
    try { $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new IntuneUnavailable(); }
    if (!is_array($data)) throw new IntuneUnavailable();
    return $data;
}

/** Graph pagination must stay on the exact read-only collection. Never follow a provider redirect. */
function mp_intune_page_url(mixed $url): bool
{
    if (!is_string($url) || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f]/', $url)) return false;
    $p = parse_url($url);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') !== 'graph.microsoft.com'
        || ($p['path'] ?? '') !== '/v1.0/deviceManagement/managedDevices'
        || isset($p['user'], $p['pass']) || isset($p['user']) || isset($p['port']) || isset($p['fragment'])) return false;
    parse_str($p['query'] ?? '', $query);
    foreach ($query as $key=>$value) {
        if (!in_array($key, ['$select','$top','$skiptoken','$skip'], true) || !is_string($value)) return false;
    }
    return true;
}

function mp_intune_time(mixed $value): ?string
{
    // Graph DateTimeOffset allows Z or a numeric offset up to +/-14:00.
    // Validate the offset ourselves: PHP otherwise accepts out-of-range offsets.
    if (!is_string($value) || preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d{1,7})?(Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/D', $value, $m) !== 1) return null;
    $offset = $m[2] === 'Z' ? '+00:00' : $m[2];
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $m[1].$offset);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y') < '2000') return null;
    $utc = $date->setTimezone(new DateTimeZone('UTC'));
    if ((int)$utc->format('Y') < 2000 || (int)$utc->format('Y') > 9999) return null;
    return $utc->format('Y-m-d\TH:i:s\Z');
}

/** Deliberately excludes user names, emails, phone numbers, serials, apps, and raw provider objects. */
function mp_intune_device(array $raw): ?array
{
    $platform = match ($raw['operatingSystem'] ?? '') {
        'iOS','iPadOS'=>'ios', 'macOS','MacOS'=>'macos', 'Android','AndroidEnterprise','AndroidForWork'=>'android', default=>null,
    };
    if ($platform === null) return null;
    if (!mp_intune_uuid($raw['id'] ?? null)) throw new IntuneUnavailable();
    $name = $raw['deviceName'] ?? ''; $version = $raw['osVersion'] ?? '';
    $maker = $raw['manufacturer'] ?? ''; $model = $raw['model'] ?? '';
    if (!is_string($name) || !is_string($version) || !is_string($maker) || !is_string($model)
        || preg_match('//u', $name.$version.$maker.$model) !== 1) throw new IntuneUnavailable();
    $clean = static fn(string $v, int $n): string => mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $v)), 0, $n);
    $hardware = trim($clean($maker, 64).' '.$clean($model, 64));
    $fallback = match ($platform) { 'ios'=>'iPhone or iPad', 'macos'=>'Mac', default=>$hardware !== '' ? $hardware : 'Android device' };
    return ['id'=>$raw['id'], 'label'=>$clean($name, 128) ?: $fallback,
        'platform'=>$platform, 'os_version'=>$clean($version, 64), 'hardware'=>$hardware,
        'ownership'=>match ($raw['managedDeviceOwnerType'] ?? '') { 'company'=>'company', 'personal'=>'personal', default=>'unknown' },
        'compliance'=>match ($raw['complianceState'] ?? '') { 'compliant'=>'compliant', 'noncompliant'=>'attention', default=>'unknown' },
        'last_reported_at'=>mp_intune_time($raw['lastSyncDateTime'] ?? null),
        'enrollment_type'=>is_string($raw['deviceEnrollmentType'] ?? null) ? $raw['deviceEnrollmentType'] : '',
        'supervised'=>($raw['isSupervised'] ?? null) === true];
}

/** Protected operator evidence, not a runtime assertion about Microsoft's opaque token. */
function mp_intune_permission_review(array $binding, array $credentials, int $now): bool
{
    $review = $binding['permission_review'] ?? null;
    if (!is_array($review) || ($review['status'] ?? null) !== 'approved'
        || ($review['tenant_id'] ?? null) !== $binding['entra_tenant_id']
        || ($review['tenant_id'] ?? null) !== $credentials['tenant_id']
        || ($review['client_id'] ?? null) !== $credentials['client_id']
        || ($review['application_permissions'] ?? null) !== ['DeviceManagementManagedDevices.Read.All']
        || !is_string($review['evidence_reference'] ?? null)
        || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $review['evidence_reference']) !== 1) return false;
    $checked = mp_intune_time($review['checked_at'] ?? null);
    // A review-due reminder is not credential expiry or current provider authorization.
    return $checked !== null && strtotime($checked) <= $now;
}

/** Validate documented OAuth response metadata and header safety, never token internals. */
function mp_intune_bearer(array $response, float $requestedAt, float $now): string
{
    $bearer = $response['access_token'] ?? null;
    $lifetime = $response['expires_in'] ?? null;
    if (array_key_exists('error', $response) || !is_string($bearer) || $bearer === '' || strlen($bearer) > 16384
        || preg_match('/[^\x21-\x7e]/', $bearer) || !is_string($response['token_type'] ?? null)
        || strcasecmp($response['token_type'], 'Bearer') !== 0 || !is_int($lifetime)
        || $lifetime <= 30 || $lifetime > 86400 || $requestedAt + $lifetime <= $now + 30) {
        throw new IntuneUnavailable('provider_access_required');
    }
    return $bearer;
}

/** Complete bounded inventory or an explicit error. Partial scans never imply a device was removed. */
function mp_intune_devices(array $binding, string $sourceRoot, ?callable $transport = null): array
{
    $transport ??= 'mp_intune_http'; $deadline = microtime(true) + 9;
    $credentials = mp_intune_credentials($binding, $sourceRoot);
    if (!mp_intune_permission_review($binding, $credentials, time())) throw new IntuneUnavailable('provider_access_required');
    $requestedAt = microtime(true);
    $token = mp_intune_json($transport('POST', 'https://login.microsoftonline.com/'.$binding['entra_tenant_id'].'/oauth2/v2.0/token',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['client_id'=>$credentials['client_id'], 'client_secret'=>$credentials['client_secret'],
            'grant_type'=>'client_credentials', 'scope'=>'https://graph.microsoft.com/.default'], '', '&', PHP_QUERY_RFC3986), 3000));
    $bearer = mp_intune_bearer($token, $requestedAt, microtime(true));
    $fields = 'id,deviceName,operatingSystem,osVersion,managedDeviceOwnerType,complianceState,lastSyncDateTime,deviceEnrollmentType,isSupervised,manufacturer,model';
    $url = 'https://graph.microsoft.com/v1.0/deviceManagement/managedDevices?'.http_build_query(['$select'=>$fields,'$top'=>100], '', '&', PHP_QUERY_RFC3986);
    $seen = []; $devices = []; $count = 0;
    for ($page = 0; $page < 10; $page++) {
        $remaining = (int)(($deadline - microtime(true)) * 1000);
        if ($remaining < 1 || !mp_intune_page_url($url) || isset($seen[$url])) throw new IntuneUnavailable();
        $seen[$url] = true;
        $data = mp_intune_json($transport('GET', $url, ['Authorization: Bearer '.$bearer, 'Accept: application/json'], '', min(3000, $remaining)));
        if (!is_array($data['value'] ?? null) || !array_is_list($data['value']) || count($data['value']) > 1000) throw new IntuneUnavailable();
        foreach ($data['value'] as $raw) {
            if (++$count > 1000 || !is_array($raw)) throw new IntuneUnavailable();
            $device = mp_intune_device($raw);
            if ($device === null) continue;
            if (isset($devices[$device['id']])) throw new IntuneUnavailable();
            $devices[$device['id']] = $device;
        }
        if (!array_key_exists('@odata.nextLink', $data)) {
            if (!mp_intune_permission_review($binding, $credentials, time())) throw new IntuneUnavailable('provider_access_required');
            return array_values($devices);
        }
        $url = $data['@odata.nextLink'];
    }
    throw new IntuneUnavailable('inventory_limit');
}

/** Operator-reviewed artifact for the customer's sign-in domain; this function never publishes it. */
function mp_intune_discovery(string $tenantId): array
{
    if (!mp_intune_uuid($tenantId)) throw new InvalidArgumentException('An exact Microsoft tenant ID is required.');
    return ['Servers'=>[['Version'=>'mdm-byod',
        'BaseURL'=>'https://manage.microsoft.com/EnrollmentServer/PostReportDeviceInfoForUEV2?aadTenantId='.$tenantId]]];
}

/** Time-bounded operator evidence for prerequisites that a Graph inventory response cannot prove. */
function mp_intune_enrollment_review(array $binding, string $method, int $now): ?array
{
    $review=$binding['enrollment_review']??null;
    if(!is_array($review)||!is_array($review['methods']??null)||!array_is_list($review['methods'])
        ||!in_array($method,$review['methods'],true)||!is_string($review['account_domain']??null)
        ||preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$review['account_domain'])!==1)return null;
    foreach($review['methods']as$value)if(!in_array($value,['apple_account_driven_user','apple_automated_device','macos_company_portal','macos_automated_device',
        'android_work_profile','android_fully_managed'],true))return null;
    $checked=mp_intune_time($review['checked_at']??null);$expires=mp_intune_time($review['expires_at']??null);
    if($checked===null||$expires===null||strtotime($checked)>$now||strtotime($checked)<$now-2592000
        ||strtotime($expires)<=$now||strtotime($expires)>strtotime($checked)+2592000)return null;
    return ['account_domain'=>$review['account_domain']];
}
