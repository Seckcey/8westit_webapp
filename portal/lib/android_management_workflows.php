<?php
/** Tenant-bound AMAPI enterprise signup, policy, enrollment, and local secret-free workflow state. */
declare(strict_types=1);

require_once __DIR__ . '/android_management.php';

const MP_ANDROID_PROVIDER_RESPONSE_LIMIT = 1048576;

final class AndroidProviderFailure extends RuntimeException
{
    public string $safeCode;
    public int $httpStatus;
    public ?int $retryAfterSeconds;
    public bool $outcomeUnknown;

    public function __construct(string $safeCode, int $httpStatus = 0, ?int $retryAfterSeconds = null, bool $outcomeUnknown = false)
    {
        $this->safeCode = preg_match('/^[a-z0-9_]{1,64}$/D', $safeCode) === 1 ? $safeCode : 'provider_error';
        $this->httpStatus = $httpStatus;
        $this->retryAfterSeconds = $retryAfterSeconds;
        $this->outcomeUnknown = $outcomeUnknown;
        parent::__construct($this->safeCode);
    }
}

function android_uuid_v4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $hex = bin2hex($bytes);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function android_operations_schema_available(PDO $pdo, int $tenantId): bool
{
    try {
        if($tenantId<=0)return false;
        $tables=['android_device_operations','android_enrollment_sessions','android_enterprise_signups','android_policy_revisions','android_security_alerts'];
        $marks=implode(',',array_fill(0,count($tables),'?'));
        if((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $q=$pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name IN ($marks) ORDER BY name");$q->execute($tables);$actual=$q->fetchAll(PDO::FETCH_COLUMN);
        }else{
            $schema=$pdo->query('SELECT DATABASE()')->fetchColumn();
            if(!is_string($schema)||preg_match('/^[A-Za-z0-9_]{1,64}$/D',$schema)!==1)return false;
            $q=$pdo->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema=? AND table_name IN ($marks) ORDER BY table_name");$q->execute(array_merge([$schema],$tables));$actual=$q->fetchAll(PDO::FETCH_COLUMN);
        }
        return $actual===$tables;
    } catch (Throwable $e) { return false; }
}

/** Trusted signup allowlist. It authorizes one canonical suite customer, never a posted enterprise name. */
function android_signup_binding(string $ref, ?array $root = null): ?array
{
    $ref = android_connection_ref($ref);
    $root ??= cfg('android_management', []);
    if ($ref === null || !is_array($root) || !is_array($root['signup_bindings'] ?? null)) return null;
    $value = $root['signup_bindings'][$ref] ?? null;
    if (!is_array($value)) return null;
    $connection = android_connection_ref($value['connection_ref'] ?? null);
    $customer = $value['suite_customer_id'] ?? null;
    $callback = $value['callback_url'] ?? null;
    $display = android_text($value['enterprise_display_name'] ?? '', 100);
    $email = trim((string)($value['admin_email'] ?? ''));
    if ($connection === null || android_connection_config($connection, $root) === null || $display === ''
        || !is_string($customer) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$customer)!==1
        || !is_string($callback) || strlen($callback) > 1000) return null;
    $parts = parse_url($callback);
    $baseParts=parse_url((string)cfg('base_url',''));
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || !is_array($baseParts) || strtolower((string)($baseParts['scheme']??''))!=='https'
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || !hash_equals(strtolower((string)$baseParts['host']),strtolower((string)$parts['host']))
        || (int)($baseParts['port']??443)!==(int)($parts['port']??443)
        || (string)($parts['path']??'')!=='/api/admin/android_signup_callback.php') return null;
    if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) return null;
    $configuredDomains=$value['allowed_domains']??null;
    if(!is_array($configuredDomains)||!array_is_list($configuredDomains)||$configuredDomains===[]||count($configuredDomains)>20)return null;
    $domains = [];
    foreach ($configuredDomains as $domain) {
        if (!is_string($domain) || preg_match('/^(?:\*\.)?(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/D',$domain)!==1) return null;
        $domains[] = strtolower($domain);
    }
    if(count($domains)!==count(array_unique($domains)))return null;
    $emailDomain=strtolower(substr($email,(int)strrpos($email,'@')+1));$emailAllowed=false;
    foreach($domains as$domain){if($domain===$emailDomain||str_starts_with($domain,'*.')&&$emailDomain!==substr($domain,2)&&str_ends_with($emailDomain,'.'.substr($domain,2))){$emailAllowed=true;break;}}
    if(!$emailAllowed)return null;
    return ['binding_ref'=>$ref,'connection_ref'=>$connection,'suite_customer_id'=>$customer,
        'callback_url'=>$callback,'enterprise_display_name'=>$display,'admin_email'=>$email,'allowed_domains'=>$domains];
}

function android_available_signup_bindings(PDO $pdo, int $tenantId): array
{
    $root = cfg('android_management', []); $out = [];
    if (!is_array($root) || !is_array($root['signup_bindings'] ?? null)) return [];
    $customers = android_managed_customers($pdo, $tenantId); $byCustomer = [];
    foreach ($customers as $customer) $byCustomer[(string)$customer['suite_customer_id']] = $customer;
    foreach (array_keys($root['signup_bindings']) as $ref) {
        if (!is_string($ref)) continue;
        $binding = android_signup_binding($ref, $root);
        if ($binding === null || !isset($byCustomer[$binding['suite_customer_id']])) continue;
        $customer = $byCustomer[$binding['suite_customer_id']];
        $out[] = $binding + ['client_id'=>(int)$customer['id'],'client_name'=>(string)$customer['name']];
    }
    return $out;
}

function android_provider_error_code(int $status): string
{
    return match ($status) {
        400 => 'provider_invalid_request', 401 => 'provider_unauthorized', 403 => 'provider_forbidden',
        404 => 'provider_not_found', 409 => 'provider_conflict', 429 => 'provider_quota',
        500,502,503,504 => 'provider_temporary', default => 'provider_http_error'
    };
}

/** A bounded provider request. Callers construct every path and body from closed validators. */
function android_provider_call(array $connection, string $method, string $path, array $query = [], ?array $body = null,
    ?callable $transport = null, ?callable $tokenProvider = null, bool $mutation = false, int $timeoutMs = 15000): array
{
    if (!in_array($method, ['GET','POST','PATCH'], true) || !str_starts_with($path, '/')
        || str_contains($path, '..') || preg_match('/[\r\n?#]/', $path)) throw new AndroidManagementInvalid('Invalid Android provider request.');
    foreach ($query as $key=>$value) {
        if (!is_string($key) || preg_match('/^[A-Za-z][A-Za-z0-9]*$/D',$key)!==1
            || !(is_string($value) || is_int($value) || (is_array($value) && array_is_list($value))))
            throw new AndroidManagementInvalid('Invalid Android provider query.');
    }
    $transport ??= 'android_http';
    $providerRequestStarted = false;
    try {
        $token = $tokenProvider === null ? android_access_token($connection, $transport) : $tokenProvider($connection, $transport);
        if (!is_string($token) || strlen($token)<20 || strlen($token)>8192 || preg_match('/[\r\n]/',$token))
            throw new AndroidProviderFailure('oauth_invalid_response');
        $url = MP_ANDROID_API_ROOT.$path;
        if ($query !== []) {$parts=[];foreach($query as$key=>$value){foreach(is_array($value)?$value:[$value]as$item)$parts[]=rawurlencode($key).'='.rawurlencode((string)$item);}$url .= '?'.implode('&',$parts);}
        $encoded = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $headers = ['Authorization: Bearer '.$token, 'Accept: application/json'];
        if ($body !== null) $headers[] = 'Content-Type: application/json';
        $providerRequestStarted = true;
        $response = $transport($method,$url,$headers,$encoded,MP_ANDROID_PROVIDER_RESPONSE_LIMIT,max(1,min(15000,$timeoutMs)));
    } catch (AndroidProviderFailure $e) { throw $e; }
      catch (AndroidManagementUnavailable $e) { throw new AndroidProviderFailure($e->safeCode,0,null,$mutation && $providerRequestStarted); }
      catch (Throwable $e) { throw new AndroidProviderFailure('transport_error',0,null,$mutation && $providerRequestStarted); }
    $status = (int)($response['status'] ?? 0);
    $retry = isset($response['retry_after']) && is_int($response['retry_after']) ? max(0,min(86400,$response['retry_after'])) : null;
    if ($status < 200 || $status >= 300) {
        $unknown = $mutation && ($status === 0 || $status === 408 || $status >= 500);
        throw new AndroidProviderFailure(android_provider_error_code($status),$status,$retry,$unknown);
    }
    $raw = $response['body'] ?? '';
    if (!is_string($raw) || strlen($raw) > MP_ANDROID_PROVIDER_RESPONSE_LIMIT) throw new AndroidProviderFailure('provider_invalid_response',$status,null,$mutation);
    if ($raw === '') return [];
    try { $json = json_decode($raw,true,32,JSON_THROW_ON_ERROR); }
    catch (Throwable $e) { throw new AndroidProviderFailure('provider_invalid_response',$status,null,$mutation); }
    if (!is_array($json)) throw new AndroidProviderFailure('provider_invalid_response',$status,null,$mutation);
    return $json;
}

function android_signup_start(PDO $pdo, int $tenantId, int $clientId, string $bindingRef, int $actorId,
    ?callable $transport = null, ?callable $tokenProvider = null): array
{
    $binding = android_signup_binding($bindingRef) ?? throw new AndroidManagementInvalid('Choose an approved Android signup binding.');
    $state = android_uuid_v4().android_uuid_v4();
    $publicId = android_uuid_v4(); $stateHash = hash('sha256',$state); $expires = gmdate('Y-m-d H:i:s',time()+1800);
    $id = mp_active_tenant_write($pdo,$tenantId,static function(PDO $tx) use($tenantId,$clientId,$binding,$actorId,$publicId,$stateHash,$expires): int {
        $suffix=(string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        $customer=tenant_query($tx,'SELECT id,suite_customer_id FROM clients WHERE tenant_id=? AND id=? AND suite_customer_id IS NOT NULL AND suite_customer_version>0'.$suffix,[$tenantId,$clientId],$tenantId)->fetch();
        if(!is_array($customer)||!hash_equals((string)$binding['suite_customer_id'],(string)$customer['suite_customer_id']))
            throw new AndroidManagementInvalid('That signup binding is not approved for this customer.');
        $existing=tenant_query($tx,"SELECT id FROM android_enterprise_mappings WHERE tenant_id=? AND client_id=?$suffix",[$tenantId,$clientId],$tenantId)->fetch();
        if(is_array($existing))throw new AndroidManagementInvalid('This customer already has an Android enterprise mapping.');
        $signups=tenant_query($tx,"SELECT signup_status,expires_at FROM android_enterprise_signups WHERE tenant_id=? AND client_id=? AND binding_ref=? ORDER BY id DESC$suffix",[$tenantId,$clientId,$binding['binding_ref']],$tenantId)->fetchAll();
        foreach($signups as$signup){$status=(string)($signup['signup_status']??'');$unresolved=in_array($status,['completing','unknown'],true);$current=in_array($status,['prepared','ready'],true)&&(strtotime((string)($signup['expires_at']??''))?:0)>=time();if($unresolved||$current)throw new AndroidManagementInvalid('This customer already has an active or unresolved Android signup.');}
        $st=tenant_prepare($tx,'INSERT INTO android_enterprise_signups (tenant_id,client_id,public_id,suite_customer_id,binding_ref,connection_ref,state_hash,expires_at,created_by) VALUES (?,?,?,?,?,?,?,?,?)',$tenantId);
        $st->execute([$tenantId,$clientId,$publicId,$customer['suite_customer_id'],$binding['binding_ref'],$binding['connection_ref'],$stateHash,$expires,$actorId]);
        return (int)$tx->lastInsertId();
    });
    $callback=$binding['callback_url'].(str_contains($binding['callback_url'],'?')?'&':'?').http_build_query(['state'=>$state,'signup'=>$publicId],'','&',PHP_QUERY_RFC3986);
    $connection=android_connection_config($binding['connection_ref']) ?? throw new AndroidProviderFailure('connection_not_configured');
    $query=['projectId'=>$connection['project_id'],'callbackUrl'=>$callback];
    if($binding['admin_email']!=='')$query['adminEmail']=$binding['admin_email'];
    if($binding['allowed_domains']!==[])$query['allowedDomains']=$binding['allowed_domains'];
    try {$response=android_provider_call($connection,'POST','/signupUrls',$query,null,$transport,$tokenProvider,true);
        $name=$response['name']??null;$url=$response['url']??null;
        $signupParts=is_string($url)?parse_url($url):false;
        if(!is_string($name)||strlen($name)>256||preg_match('/^signupUrls\/[A-Za-z0-9._-]+$/D',$name)!==1
            ||!is_string($url)||strlen($url)>4096||!is_array($signupParts)
            ||strtolower((string)($signupParts['scheme']??''))!=='https'||strtolower((string)($signupParts['host']??''))!=='play.google.com'
            ||!str_starts_with((string)($signupParts['path']??''),'/work/adminsignup')||isset($signupParts['user'])||isset($signupParts['pass'])||isset($signupParts['fragment']))
            throw new AndroidProviderFailure('provider_invalid_response',200,null,true);
        tenant_query($pdo,"UPDATE android_enterprise_signups SET signup_url_name=?,signup_status='ready' WHERE id=? AND tenant_id=? AND signup_status='prepared'",[$name,$id,$tenantId],$tenantId);
        return ['signup_id'=>$id,'public_id'=>$publicId,'url'=>$url,'expires_at'=>$expires];
    } catch(AndroidProviderFailure $e) {
        tenant_query($pdo,"UPDATE android_enterprise_signups SET signup_status=?,failure_code=? WHERE id=? AND tenant_id=?",[$e->outcomeUnknown?'unknown':'failed',$e->safeCode,$id,$tenantId],$tenantId);
        throw $e;
    }
}

function android_signup_complete(PDO $pdo, int $tenantId, string $publicId, string $state, string $enterpriseToken, int $actorId,
    ?callable $transport = null, ?callable $tokenProvider = null): array
{
    if(preg_match('/^[0-9a-f-]{36}$/D',$publicId)!==1||strlen($state)!==72||strlen($enterpriseToken)<8||strlen($enterpriseToken)>4096||preg_match('/[\r\n]/',$enterpriseToken))
        throw new AndroidManagementInvalid('Android signup callback is invalid.');
    $row=mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$publicId,$state):array{
        $suffix=(string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        $row=tenant_query($tx,"SELECT * FROM android_enterprise_signups WHERE tenant_id=? AND public_id=?$suffix",[$tenantId,$publicId],$tenantId)->fetch();
        if(!is_array($row)||!hash_equals((string)$row['state_hash'],hash('sha256',$state)))throw new AndroidManagementInvalid('Android signup callback is invalid.');
        if($row['signup_status']!=='ready'||strtotime((string)$row['expires_at'])<time())throw new AndroidManagementInvalid('Android signup is no longer available.');
        tenant_query($tx,"UPDATE android_enterprise_signups SET signup_status='completing' WHERE id=? AND tenant_id=? AND signup_status='ready'",[(int)$row['id'],$tenantId],$tenantId);
        return$row;
    });
    $binding=android_signup_binding((string)$row['binding_ref']);
    if($binding===null||!hash_equals($binding['suite_customer_id'],(string)$row['suite_customer_id']))throw new AndroidProviderFailure('binding_not_approved');
    $connection=android_connection_config((string)$row['connection_ref'])??throw new AndroidProviderFailure('connection_not_configured');
    $body=['enterpriseDisplayName'=>$binding['enterprise_display_name']];
    try{$response=android_provider_call($connection,'POST','/enterprises',['projectId'=>$connection['project_id'],'signupUrlName'=>(string)$row['signup_url_name'],'enterpriseToken'=>$enterpriseToken],$body,$transport,$tokenProvider,true);
        $enterprise=android_enterprise_name($response['name']??null);
        if($enterprise===null)throw new AndroidProviderFailure('provider_invalid_response',200,null,true);
        $mappingId=mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$row,$binding,$enterprise,$actorId):int{
            $suffix=(string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
            $fresh=tenant_query($tx,"SELECT signup_status FROM android_enterprise_signups WHERE id=? AND tenant_id=?$suffix",[(int)$row['id'],$tenantId],$tenantId)->fetch();
            if(!is_array($fresh)||$fresh['signup_status']!=='completing')throw new AndroidManagementInvalid('Android signup state changed.');
            $st=tenant_prepare($tx,'INSERT INTO android_enterprise_mappings (tenant_id,client_id,suite_customer_id,binding_ref,enterprise_name,connection_ref,created_by) VALUES (?,?,?,?,?,?,?)',$tenantId);
            $st->execute([$tenantId,(int)$row['client_id'],$row['suite_customer_id'],$binding['binding_ref'],$enterprise,$binding['connection_ref'],$actorId]);$mappingId=(int)$tx->lastInsertId();
            tenant_query($tx,"UPDATE android_enterprise_signups SET mapping_id=?,enterprise_name=?,signup_status='complete',failure_code='',completed_at=? WHERE id=? AND tenant_id=?",[$mappingId,$enterprise,gmdate('Y-m-d H:i:s'),(int)$row['id'],$tenantId],$tenantId);
            return$mappingId;
        });return['mapping_id'=>$mappingId,'enterprise_name'=>$enterprise];
    }catch(AndroidProviderFailure$e){tenant_query($pdo,"UPDATE android_enterprise_signups SET signup_status=?,failure_code=? WHERE id=? AND tenant_id=?",[$e->outcomeUnknown?'unknown':'failed',$e->safeCode,(int)$row['id'],$tenantId],$tenantId);throw$e;}
}

function android_canonicalize(mixed $value): mixed
{
    if(!is_array($value))return$value;
    if(array_is_list($value))return array_map('android_canonicalize',$value);
    ksort($value,SORT_STRING);foreach($value as$key=>$item)$value[$key]=android_canonicalize($item);return$value;
}

/** Build the only policy shape Milepost accepts; no provider JSON passthrough. */
function android_policy_payload(array $input): array
{
    $quality=(string)($input['password_quality']??'NUMERIC_COMPLEX');
    if(!in_array($quality,['NUMERIC_COMPLEX','ALPHABETIC','ALPHANUMERIC','COMPLEX'],true))throw new AndroidManagementInvalid('Choose a supported password quality.');
    $length=max(4,min(32,(int)($input['minimum_password_length']??6)));
    $payload=['passwordPolicies'=>[['passwordQuality'=>$quality,'passwordMinimumLength'=>$length,'passwordScope'=>'SCOPE_DEVICE']],
        'screenCaptureDisabled'=>!empty($input['screen_capture_disabled']),
        'advancedSecurityOverrides'=>['untrustedAppsPolicy'=>'DISALLOW_INSTALL','developerSettings'=>'DEVELOPER_SETTINGS_DISABLED'],
        'playStoreMode'=>'WHITELIST'];
    $package=trim((string)($input['package_name']??''));
    if($package!==''){
        if(strlen($package)>200||preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)+$/D',$package)!==1)throw new AndroidManagementInvalid('Managed app package name is invalid.');
        $install=(string)($input['install_type']??'FORCE_INSTALLED');
        if(!in_array($install,['AVAILABLE','PREINSTALLED','FORCE_INSTALLED','REQUIRED_FOR_SETUP','BLOCKED'],true))throw new AndroidManagementInvalid('Choose a supported managed app install type.');
        $app=['packageName'=>$package,'installType'=>$install,'autoUpdateMode'=>'AUTO_UPDATE_HIGH_PRIORITY'];
        $key=trim((string)($input['managed_config_key']??''));$rawValue=$input['managed_config_value']??'';
        if(!is_string($rawValue)||!mb_check_encoding($rawValue,'UTF-8')||mb_strlen($rawValue)>1000||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$rawValue))throw new AndroidManagementInvalid('Managed configuration value is invalid.');
        $value=trim($rawValue);
        if($key!==''&&!preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,127}$/D',$key))throw new AndroidManagementInvalid('Managed configuration key is invalid.');
        if($key!=='')$app['managedConfiguration']=[$key=>$value];
        $payload['applications']=[$app];
    }
    return android_canonicalize($payload);
}

function android_policy_publish(PDO $pdo,int $tenantId,int $mappingId,string $policyId,array $input,int $actorId,?callable$transport=null,?callable$tokenProvider=null):array
{
    if(preg_match('/^[a-z][a-z0-9_-]{0,63}$/D',$policyId)!==1)throw new AndroidManagementInvalid('Policy id must use lowercase letters, numbers, underscores, or dashes.');
    $payload=android_policy_payload($input);$json=json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$hash=hash('sha256',$json);
    $row=mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$mappingId,$policyId,$payload,$json,$hash,$actorId):array{
        $mapping=android_mapping_lock($tx,$tenantId,$mappingId);if($mapping===null)throw new AndroidManagementInvalid('Android enterprise mapping was not found.');
        if(!android_binding_matches_mapping(android_enterprise_binding((string)$mapping['binding_ref']),$mapping)){
            $signup=android_signup_binding((string)$mapping['binding_ref']);if($signup===null||!hash_equals($signup['suite_customer_id'],(string)$mapping['suite_customer_id'])||!hash_equals($signup['connection_ref'],(string)$mapping['connection_ref']))throw new AndroidProviderFailure('binding_not_approved');
        }
        $q=tenant_query($tx,"SELECT COALESCE(MAX(revision),0)+1 FROM android_policy_revisions WHERE tenant_id=? AND mapping_id=? AND policy_id=?",[$tenantId,$mappingId,$policyId],$tenantId);$revision=(int)$q->fetchColumn();
        $name=$mapping['enterprise_name'].'/policies/'.$policyId;
        $st=tenant_prepare($tx,"INSERT INTO android_policy_revisions (tenant_id,client_id,mapping_id,policy_id,revision,policy_name,policy_json,policy_sha256,publish_status,created_by) VALUES (?,?,?,?,?,?,?,?, 'sending',?)",$tenantId);
        $st->execute([$tenantId,(int)$mapping['client_id'],$mappingId,$policyId,$revision,$name,$json,$hash,$actorId]);
        return['id'=>(int)$tx->lastInsertId(),'mapping'=>$mapping,'revision'=>$revision,'name'=>$name,'payload'=>$payload];
    });
    $connection=android_connection_config((string)$row['mapping']['connection_ref'])??throw new AndroidProviderFailure('connection_not_configured');
    $path='/'.str_replace('%2F','/',rawurlencode((string)$row['name']));
    try{$response=android_provider_call($connection,'PATCH',$path,[],$row['payload'],$transport,$tokenProvider,true);
        if(!is_string($response['name']??null)||!hash_equals((string)$row['name'],(string)$response['name'])||!android_array_contains($response,$row['payload']))throw new AndroidProviderFailure('provider_invalid_response',200,null,true);
        $version=$response['version']??'';if(!is_string($version)||strlen($version)>64)$version='';
        tenant_query($pdo,"UPDATE android_policy_revisions SET publish_status='published',provider_version=?,failure_code='',published_at=? WHERE id=? AND tenant_id=?",[$version,gmdate('Y-m-d H:i:s'),(int)$row['id'],$tenantId],$tenantId);
        return['id'=>(int)$row['id'],'policy_name'=>$row['name'],'revision'=>$row['revision'],'provider_version'=>$version];
    }catch(AndroidProviderFailure$e){tenant_query($pdo,"UPDATE android_policy_revisions SET publish_status=?,failure_code=? WHERE id=? AND tenant_id=?",[$e->outcomeUnknown?'unknown':'failed',$e->safeCode,(int)$row['id'],$tenantId],$tenantId);throw$e;}
}

function android_policies(PDO $pdo,int $tenantId):array
{
    return tenant_query($pdo,'SELECT p.*,c.name AS client_name FROM android_policy_revisions p JOIN clients c ON c.tenant_id=p.tenant_id AND c.id=p.client_id WHERE p.tenant_id=? ORDER BY p.created_at DESC,p.id DESC',[$tenantId],$tenantId)->fetchAll();
}

function android_array_contains(mixed $actual,mixed $expected):bool
{
    if(!is_array($expected))return$actual===$expected;
    if(!is_array($actual))return false;
    if(array_is_list($expected)){if(!array_is_list($actual)||count($actual)<count($expected))return false;foreach($expected as$i=>$value)if(!array_key_exists($i,$actual)||!android_array_contains($actual[$i],$value))return false;return true;}
    foreach($expected as$key=>$value)if(!array_key_exists($key,$actual)||!android_array_contains($actual[$key],$value))return false;return true;
}

/** Reconcile an ambiguous deterministic policies.patch by reading the exact policy; never resends it. */
function android_policy_reconcile(PDO$pdo,int$tenantId,int$policyRevisionId,int$actorId,?callable$transport=null,?callable$tokenProvider=null):array
{
    if($actorId<=0)throw new AndroidManagementInvalid('Administrator identity is required.');
    $row=tenant_query($pdo,"SELECT p.*,m.connection_ref,m.binding_ref,m.suite_customer_id,m.enterprise_name FROM android_policy_revisions p JOIN android_enterprise_mappings m ON m.tenant_id=p.tenant_id AND m.client_id=p.client_id AND m.id=p.mapping_id WHERE p.tenant_id=? AND p.id=?",[$tenantId,$policyRevisionId],$tenantId)->fetch();
    if(!is_array($row))throw new AndroidManagementInvalid('Android policy revision was not found.');
    if(!in_array($row['publish_status'],['unknown','sending'],true))return$row;
    if(!android_binding_matches_mapping(android_enterprise_binding((string)$row['binding_ref']),$row))throw new AndroidProviderFailure('binding_not_approved');
    $connection=android_connection_config((string)$row['connection_ref'])??throw new AndroidProviderFailure('connection_not_configured');$path='/'.str_replace('%2F','/',rawurlencode((string)$row['policy_name']));
    $response=android_provider_call($connection,'GET',$path,[],null,$transport,$tokenProvider,false);$expected=json_decode((string)$row['policy_json'],true,32,JSON_THROW_ON_ERROR);
    $match=is_array($expected)&&android_array_contains($response,$expected);$version=$response['version']??'';if(!is_string($version)||strlen($version)>64)$version='';
    tenant_query($pdo,"UPDATE android_policy_revisions SET publish_status=?,provider_version=?,failure_code=?,published_at=? WHERE tenant_id=? AND id=?",[$match?'published':'failed',$version,$match?'':'provider_policy_mismatch',$match?gmdate('Y-m-d H:i:s'):null,$tenantId,$policyRevisionId],$tenantId);
    return tenant_query($pdo,'SELECT * FROM android_policy_revisions WHERE tenant_id=? AND id=?',[$tenantId,$policyRevisionId],$tenantId)->fetch();
}

function android_enrollment_create(PDO$pdo,int$tenantId,int$policyRevisionId,string$mode,int$minutes,string$requestKey,int$actorId,?callable$transport=null,?callable$tokenProvider=null):array
{
    if(!in_array($mode,['work_profile','fully_managed','dedicated'],true))throw new AndroidManagementInvalid('Choose a supported enrollment mode.');
    if(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$requestKey)!==1)throw new AndroidManagementInvalid('Enrollment request key is invalid.');$minutes=max(10,min(60,$minutes));
    $public=$requestKey;$expires=gmdate('Y-m-d H:i:s',time()+$minutes*60);
    $row=mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$policyRevisionId,$mode,$minutes,$actorId,$public,$expires):array{
        $suffix=(string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        $existing=tenant_query($tx,"SELECT id FROM android_enrollment_sessions WHERE tenant_id=? AND public_id=?$suffix",[$tenantId,$public],$tenantId)->fetch();if(is_array($existing))throw new AndroidManagementInvalid('This enrollment request was already used. Reconcile the existing session; no replacement token was created.');
        $p=tenant_query($tx,"SELECT p.*,m.enterprise_name,m.connection_ref,m.suite_customer_id,m.binding_ref FROM android_policy_revisions p JOIN android_enterprise_mappings m ON m.tenant_id=p.tenant_id AND m.client_id=p.client_id AND m.id=p.mapping_id WHERE p.tenant_id=? AND p.id=? AND p.publish_status='published'$suffix",[$tenantId,$policyRevisionId],$tenantId)->fetch();
        if(!is_array($p))throw new AndroidManagementInvalid('Choose a published Android policy revision.');
        if(!android_binding_matches_mapping(android_enterprise_binding((string)$p['binding_ref']),$p))throw new AndroidProviderFailure('binding_not_approved');
        $st=tenant_prepare($tx,"INSERT INTO android_enrollment_sessions (tenant_id,client_id,mapping_id,policy_revision_id,public_id,enrollment_mode,session_status,expires_at,created_by) VALUES (?,?,?,?,?,?,'sending',?,?)",$tenantId);
        $st->execute([$tenantId,(int)$p['client_id'],(int)$p['mapping_id'],$policyRevisionId,$public,$mode,$expires,$actorId]);return['id'=>(int)$tx->lastInsertId(),'policy'=>$p];
    });
    $usage=match($mode){'work_profile'=>'PERSONAL_USAGE_ALLOWED','dedicated'=>'PERSONAL_USAGE_DISALLOWED_USERLESS',default=>'PERSONAL_USAGE_DISALLOWED'};
    $payload=['policyName'=>(string)$row['policy']['policy_name'],'duration'=>(string)($minutes*60).'s','allowPersonalUsage'=>$usage,'oneTimeOnly'=>true,'additionalData'=>'milepost:'.$public];
    $connection=android_connection_config((string)$row['policy']['connection_ref'])??throw new AndroidProviderFailure('connection_not_configured');
    $path='/'.str_replace('%2F','/',rawurlencode((string)$row['policy']['enterprise_name'])).'/enrollmentTokens';
    try{$response=android_provider_call($connection,'POST',$path,[],$payload,$transport,$tokenProvider,true);
        $name=$response['name']??'';$value=$response['value']??'';$qr=$response['qrCode']??'';
        if(!is_string($name)||strlen($name)>320||!str_starts_with($name,(string)$row['policy']['enterprise_name'].'/enrollmentTokens/')
            ||!is_string($value)||$value===''||strlen($value)>8192||!is_string($qr)||$qr===''||strlen($qr)>32768)throw new AndroidProviderFailure('provider_invalid_response',200,null,true);
        tenant_query($pdo,"UPDATE android_enrollment_sessions SET token_name=?,token_fingerprint=?,qr_fingerprint=?,session_status='ready',failure_code='',revealed_at=? WHERE id=? AND tenant_id=?",[$name,hash('sha256',$value),hash('sha256',$qr),gmdate('Y-m-d H:i:s'),(int)$row['id'],$tenantId],$tenantId);
        return['public_id'=>$public,'token'=>$value,'qr_code'=>$qr,'expires_at'=>$expires,'mode'=>$mode,'policy_name'=>$row['policy']['policy_name']];
    }catch(AndroidProviderFailure$e){tenant_query($pdo,"UPDATE android_enrollment_sessions SET session_status=?,failure_code=? WHERE id=? AND tenant_id=?",[$e->outcomeUnknown?'unknown':'failed',$e->safeCode,(int)$row['id'],$tenantId],$tenantId);throw$e;}
}

function android_enrollment_sessions(PDO$pdo,int$tenantId):array
{
    return tenant_query($pdo,'SELECT s.*,p.policy_id,p.revision,c.name AS client_name FROM android_enrollment_sessions s JOIN android_policy_revisions p ON p.id=s.policy_revision_id AND p.tenant_id=s.tenant_id JOIN clients c ON c.tenant_id=s.tenant_id AND c.id=s.client_id WHERE s.tenant_id=? ORDER BY s.created_at DESC,s.id DESC',[$tenantId],$tenantId)->fetchAll();
}

/** Reconcile create ambiguity by the nonsecret additionalData correlation id; never creates another token. */
function android_enrollment_reconcile(PDO$pdo,int$tenantId,int$sessionId,int$actorId,?callable$transport=null,?callable$tokenProvider=null):array
{
    if($actorId<=0)throw new AndroidManagementInvalid('Administrator identity is required.');
    $row=tenant_query($pdo,"SELECT s.*,m.enterprise_name,m.connection_ref,m.binding_ref,m.suite_customer_id FROM android_enrollment_sessions s JOIN android_enterprise_mappings m ON m.tenant_id=s.tenant_id AND m.client_id=s.client_id AND m.id=s.mapping_id WHERE s.tenant_id=? AND s.id=?",[$tenantId,$sessionId],$tenantId)->fetch();
    if(!is_array($row))throw new AndroidManagementInvalid('Android enrollment session was not found.');
    if(!in_array($row['session_status'],['unknown','sending'],true))return['session'=>$row,'token'=>null,'qr_code'=>null];
    if(!android_binding_matches_mapping(android_enterprise_binding((string)$row['binding_ref']),$row))throw new AndroidProviderFailure('binding_not_approved');
    $connection=android_connection_config((string)$row['connection_ref'])??throw new AndroidProviderFailure('connection_not_configured');$pageToken='';$match=null;$deadline=microtime(true)+30.0;
    for($page=0;$page<10;$page++){$remaining=(int)floor(($deadline-microtime(true))*1000);if($remaining<=0)throw new AndroidProviderFailure('reconciliation_deadline_exceeded');$query=['pageSize'=>100];if($pageToken!=='')$query['pageToken']=$pageToken;$path='/'.str_replace('%2F','/',rawurlencode((string)$row['enterprise_name'])).'/enrollmentTokens';$response=android_provider_call($connection,'GET',$path,$query,null,$transport,$tokenProvider,false,$remaining);$tokens=$response['enrollmentTokens']??[];if(!is_array($tokens)||!array_is_list($tokens))throw new AndroidProviderFailure('provider_invalid_response');foreach($tokens as$token)if(is_array($token)&&hash_equals('milepost:'.(string)$row['public_id'],(string)($token['additionalData']??''))){$match=$token;break 2;}$next=$response['nextPageToken']??'';if($next==='')break;if(!is_string($next)||strlen($next)>2048||preg_match('/[\x00-\x20\x7f]/',$next))throw new AndroidProviderFailure('provider_invalid_response');$pageToken=$next;}
    if($match===null){tenant_query($pdo,"UPDATE android_enrollment_sessions SET session_status='unknown',failure_code='provider_token_not_found' WHERE tenant_id=? AND id=?",[$tenantId,$sessionId],$tenantId);return['session'=>tenant_query($pdo,'SELECT * FROM android_enrollment_sessions WHERE tenant_id=? AND id=?',[$tenantId,$sessionId],$tenantId)->fetch(),'token'=>null,'qr_code'=>null];}
    $name=$match['name']??'';$value=$match['value']??'';$qr=$match['qrCode']??'';if(!is_string($name)||strlen($name)>320||!str_starts_with($name,(string)$row['enterprise_name'].'/enrollmentTokens/')||!is_string($value)||$value===''||strlen($value)>8192||!is_string($qr)||$qr===''||strlen($qr)>32768)throw new AndroidProviderFailure('provider_invalid_response');
    tenant_query($pdo,"UPDATE android_enrollment_sessions SET token_name=?,token_fingerprint=?,qr_fingerprint=?,session_status='ready',failure_code='',revealed_at=? WHERE tenant_id=? AND id=?",[$name,hash('sha256',$value),hash('sha256',$qr),gmdate('Y-m-d H:i:s'),$tenantId,$sessionId],$tenantId);
    return['session'=>tenant_query($pdo,'SELECT * FROM android_enrollment_sessions WHERE tenant_id=? AND id=?',[$tenantId,$sessionId],$tenantId)->fetch(),'token'=>$value,'qr_code'=>$qr];
}
