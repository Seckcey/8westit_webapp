<?php
/**
 * Phase 7.3 bounded SNMP discovery-polling protocol.
 *
 * This server-side boundary materializes a previously fenced collector lease, wraps one
 * credential for that lease, sanitizes an untrusted scan report, and ingests only system
 * identity into the six-table SNMP foundation. It never opens a network socket and never
 * accepts a tenant/client/site id from an agent request.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_collector_contract.php';

const MP_SNMP_CREDENTIAL_TTL_SEC = 120;
const MP_SNMP_MAX_REPORT_DEVICES = 512;

function snmp_polling_agent_supported(array $agent): bool
{
    $version = trim((string)($agent['agent_version'] ?? ''));
    return mp_agent_platform($agent) === 'windows'
        && mp_agent_has_capability($agent, MP_SNMP_COLLECTOR_CAPABILITY)
        && snmp_collector_agent_version_supported($agent);
}

function snmp_polling_b64url_encode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function snmp_polling_b64url_decode(string $text): ?string
{
    if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $text) !== 1) return null;
    $pad = (4 - strlen($text) % 4) % 4;
    $decoded = base64_decode(strtr($text . str_repeat('=', $pad), '-_', '+/'), true);
    return is_string($decoded) ? $decoded : null;
}

/** Return the dedicated 32-byte credential-at-rest key, never an application/service secret. */
function snmp_polling_master_secret(?array $raw = null): ?string
{
    if ($raw === null) {
        $configured = cfg('network_snmp', []);
        $raw = is_array($configured) ? $configured : [];
    }
    $encoded = trim((string)($raw['credential_master_key_b64'] ?? ''));
    if ($encoded === '') return null;
    $decoded = base64_decode($encoded, true);
    return is_string($decoded) && strlen($decoded) === 32 ? $decoded : null;
}

function snmp_polling_runtime_ready(?array $raw = null): bool
{
    return snmp_discovery_enabled($raw) && snmp_polling_master_secret($raw) !== null;
}

function snmp_polling_envelope_aad(int $profileId, int $generation, string $expiresAt): string
{
    if ($profileId <= 0 || $generation <= 0 || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $expiresAt) !== 1) {
        throw new InvalidArgumentException('invalid SNMP credential delivery context');
    }
    return "milepost:snmp-agent:v1|profile=$profileId|generation=$generation|expires=$expiresAt";
}

/** @return array{algorithm:string,salt:string,iv:string,ciphertext:string,mac:string,expires_at:string} */
function snmp_polling_envelope_seal(
    string $plaintext,
    string $agentBearer,
    int $profileId,
    int $generation,
    string $expiresAt
): array {
    if ($plaintext === '' || strlen($agentBearer) < 32) throw new InvalidArgumentException('invalid SNMP credential delivery material');
    $salt = random_bytes(16); $iv = random_bytes(16);
    $aad = snmp_polling_envelope_aad($profileId, $generation, $expiresAt);
    $keys = hash_hkdf('sha256', $agentBearer, 64, $aad, $salt);
    if (!is_string($keys) || strlen($keys) !== 64) throw new RuntimeException('SNMP credential key derivation failed');
    $ciphertext = openssl_encrypt($plaintext, 'aes-256-cbc', substr($keys, 0, 32), OPENSSL_RAW_DATA, $iv);
    if (!is_string($ciphertext) || $ciphertext === '') throw new RuntimeException('SNMP credential wrapping failed');
    $mac = hash_hmac('sha256', $aad . $salt . $iv . $ciphertext, substr($keys, 32, 32), true);
    return [
        'algorithm' => 'A256CBC-HS256-HKDF',
        'salt' => snmp_polling_b64url_encode($salt),
        'iv' => snmp_polling_b64url_encode($iv),
        'ciphertext' => snmp_polling_b64url_encode($ciphertext),
        'mac' => snmp_polling_b64url_encode($mac),
        'expires_at' => $expiresAt,
    ];
}

/** Pure test/compatibility seam; the production portal only seals. */
function snmp_polling_envelope_open(array $envelope, string $agentBearer, int $profileId, int $generation): ?string
{
    if (($envelope['algorithm'] ?? '') !== 'A256CBC-HS256-HKDF' || strlen($agentBearer) < 32) return null;
    $expiresAt = (string)($envelope['expires_at'] ?? '');
    try { $aad = snmp_polling_envelope_aad($profileId, $generation, $expiresAt); }
    catch (Throwable $e) { return null; }
    $salt = snmp_polling_b64url_decode((string)($envelope['salt'] ?? ''));
    $iv = snmp_polling_b64url_decode((string)($envelope['iv'] ?? ''));
    $ciphertext = snmp_polling_b64url_decode((string)($envelope['ciphertext'] ?? ''));
    $mac = snmp_polling_b64url_decode((string)($envelope['mac'] ?? ''));
    if ($salt === null || strlen($salt) !== 16 || $iv === null || strlen($iv) !== 16
        || $ciphertext === null || $ciphertext === '' || $mac === null || strlen($mac) !== 32) return null;
    $keys = hash_hkdf('sha256', $agentBearer, 64, $aad, $salt);
    if (!is_string($keys) || strlen($keys) !== 64) return null;
    $want = hash_hmac('sha256', $aad . $salt . $iv . $ciphertext, substr($keys, 32, 32), true);
    if (!hash_equals($want, $mac)) return null;
    $plain = openssl_decrypt($ciphertext, 'aes-256-cbc', substr($keys, 0, 32), OPENSSL_RAW_DATA, $iv);
    return is_string($plain) ? $plain : null;
}

/** @return array<string,string>|null canonical in-memory agent credential payload. */
function snmp_polling_credential_payload(array $row, string $secretJson, bool $allowV2c): ?array
{
    $metadata = snmp_credential_metadata_sanitize([
        'protocol' => $row['protocol_version'] ?? '',
        'security_level' => $row['security_level'] ?? '',
        'username' => $row['username'] ?? '',
        'auth_protocol' => $row['auth_protocol'] ?? '',
        'privacy_protocol' => $row['privacy_protocol'] ?? '',
    ], $allowV2c);
    $secret = json_decode($secretJson, true);
    if ($metadata === null || !is_array($secret)) return null;
    $canonical = snmp_secret_payload_sanitize($secret, $metadata);
    if ($canonical === null) return null;
    $values = json_decode($canonical, true);
    return is_array($values) ? $metadata + array_map('strval', $values) : null;
}

function snmp_polling_clean_text($value, int $max): string
{
    if (!is_string($value) && !is_numeric($value)) return '';
    $text = trim((string)$value);
    if ($text === '' || preg_match('//u', $text) !== 1) return '';
    $text = (string)preg_replace('/[\x00-\x1F\x7F]/u', '', $text);
    return mb_substr($text, 0, $max);
}

function snmp_polling_ip_in_cidrs(string $ip, array $cidrs): bool
{
    $value = snmp_ipv4_u32($ip);
    if ($value === null) return false;
    foreach ($cidrs as $cidr) {
        if (!is_string($cidr) || !preg_match('/^([^\/]+)\/(\d{1,2})$/D', $cidr, $m)) continue;
        $start = snmp_ipv4_u32($m[1]); $prefix = (int)$m[2];
        if ($start === null || $prefix < 16 || $prefix > 32) continue;
        $size = 2 ** (32 - $prefix);
        if ($value >= $start && $value <= $start + $size - 1) return true;
    }
    return false;
}

function snmp_polling_prefix_for_ip(string $ip, array $cidrs): ?int
{
    foreach ($cidrs as $cidr) {
        if (!is_string($cidr) || !preg_match('/^([^\/]+)\/(\d{1,2})$/D', $cidr, $m)) continue;
        if (snmp_polling_ip_in_cidrs($ip, [$cidr])) return (int)$m[2];
    }
    return null;
}

/** @return array<string,mixed>|null strict, bounded scan result. */
function snmp_polling_report_sanitize($raw, int $clientId, array $cidrs): ?array
{
    if (!is_array($raw) || $clientId <= 0 || snmp_profile_cidrs_sanitize($cidrs, 4096) === null) return null;
    foreach (['run_id','profile_id','generation','hosts_attempted','hosts_reachable','devices_identified'] as $key) {
        if (!isset($raw[$key]) || filter_var($raw[$key], FILTER_VALIDATE_INT) === false || (int)$raw[$key] < 0) return null;
    }
    $runId=(int)$raw['run_id']; $profileId=(int)$raw['profile_id']; $generation=(int)$raw['generation'];
    if ($runId<=0 || $profileId<=0 || $generation<=0) return null;
    $token=(string)($raw['lease_token']??''); if(!snmp_collector_token_valid($token))return null;
    $status=(string)($raw['status']??''); if(!in_array($status,['completed','partial','failed'],true))return null;
    $failure=(string)($raw['failure_code']??'');
    $diagnosticFailures=['timeout','auth_report_rejected','transport_error','protocol_error'];
    $allowedFailures=array_merge(['','deadline','collector_error','credential_unavailable','lease_lost'],$diagnosticFailures);
    if(!in_array($failure,$allowedFailures,true)||($status==='failed'&&$failure==='')||($status!=='failed'&&$failure!=='deadline'&&$failure!==''))return null;
    $attempted=(int)$raw['hosts_attempted'];$reachable=(int)$raw['hosts_reachable'];$identified=(int)$raw['devices_identified'];
    if($attempted>4096||$reachable>$attempted||$identified>$reachable||$identified>MP_SNMP_MAX_REPORT_DEVICES)return null;
    $nodes=$raw['devices']??null;if(!is_array($nodes)||!array_is_list($nodes)||count($nodes)>MP_SNMP_MAX_REPORT_DEVICES)return null;
    $truncatedRaw=$raw['is_truncated']??false;if(!in_array($truncatedRaw,[false,true,0,1],true))return null;
    $truncated=$truncatedRaw===true||$truncatedRaw===1;
    if(($status==='completed'&&($failure!==''||$truncated))
        ||($status==='partial'&&($failure!=='deadline'||!$truncated)))return null;
    if($status==='failed'&&$nodes!==[])return null;
    if(in_array($failure,$diagnosticFailures,true)
        &&($attempted<1||$reachable!==0||$identified!==0||$truncated))return null;
    $reportKeys=['run_id','profile_id','generation','lease_token','status','failure_code',
        'hosts_attempted','hosts_reachable','devices_identified','is_truncated','devices'];
    foreach(array_keys($raw)as$key)if(!is_string($key)||!in_array($key,$reportKeys,true))return null;
    $clean=[];$seen=[];
    foreach($nodes as$node){
        if(!is_array($node))return null;$ip=trim((string)($node['ip']??''));
        if(!snmp_polling_ip_in_cidrs($ip,$cidrs))return null;
        $facts=[
            'ip'=>$ip,
            'engine_id'=>snmp_hex_identity($node['engine_id']??'',32),
            'chassis_id'=>snmp_hex_identity($node['chassis_id']??'',64),
            'base_mac'=>snmp_hex_identity($node['base_mac']??'',6),
            'serial_number'=>snmp_polling_clean_text($node['serial_number']??'',128),
            'sys_object_id'=>snmp_polling_clean_text($node['sys_object_id']??'',128),
        ];
        $identity=snmp_device_durable_identity($clientId,$profileId,$facts);if($identity===null)return null;
        if(isset($seen[$identity['key']]))continue;$seen[$identity['key']]=true;
        $clean[]=[
            'ip'=>$ip,'prefix_length'=>snmp_polling_prefix_for_ip($ip,$cidrs),
            'durable_key'=>$identity['key'],'identity_source'=>$identity['source'],
            'engine_id_hex'=>$facts['engine_id'],'chassis_id_hex'=>$facts['chassis_id'],
            'base_mac'=>$facts['base_mac']===''?'':implode(':',str_split($facts['base_mac'],2)),
            'serial_number'=>$facts['serial_number'],'sys_object_id'=>$facts['sys_object_id'],
            'sys_name'=>snmp_polling_clean_text($node['sys_name']??'',255),
            'sys_description'=>snmp_polling_clean_text($node['sys_description']??'',512),
            'vendor'=>snmp_polling_clean_text($node['vendor']??'',128),
            'model'=>snmp_polling_clean_text($node['model']??'',128),
        ];
    }
    if(count($clean)!==$identified)return null;
    return [
        'run_id'=>$runId,'profile_id'=>$profileId,'generation'=>$generation,'lease_token'=>$token,
        'status'=>$status,'failure_code'=>$failure,'hosts_attempted'=>$attempted,
        'hosts_reachable'=>$reachable,'devices_identified'=>count($clean),
        'is_truncated'=>$truncated,
        'devices'=>$clean,
    ];
}

/**
 * The `limits` the collector API sends with a discovery lease. A claim beside health sets its own,
 * gentler limits in the lease, and those always win; the discovery-only scope keeps the old defaults.
 * @return array<string,int>
 */
function snmp_polling_discovery_api_limits(array $claimLease): array
{
    $defaults=['max_hosts'=>4096,'max_concurrency'=>32,'timeout_ms'=>1000,'retries'=>1,'deadline_sec'=>90,
        'max_report_devices'=>MP_SNMP_MAX_REPORT_DEVICES];
    $claimed=$claimLease['limits']??null;
    return is_array($claimed)?array_replace($defaults,$claimed):$defaults;
}

/** @return array{run_id:int,credential:array<string,string>} */
function snmp_polling_materialize_assignment(PDO $pdo,int $agentId,string $agentBearer,array $lease,?array $rawSettings=null,?array $discoveryScope=null):array
{
    $settings=snmp_foundation_settings($rawSettings);$master=snmp_polling_master_secret($rawSettings);
    if(!$settings['discovery_enabled']||$master===null)throw new RuntimeException('SNMP polling is unavailable');
    $profileId=(int)($lease['profile_id']??0);$generation=(int)($lease['generation']??0);$token=(string)($lease['lease_token']??'');
    if($profileId<=0||$generation<=0||!snmp_collector_token_valid($token))throw new InvalidArgumentException('invalid collector lease');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('SNMP assignment transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$agentId,true);if(!snmp_polling_agent_supported($agent))throw new RuntimeException('unsupported collector');
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];$hash=hash('sha256',$token);
        $st=tenant_prepare($pdo,"SELECT p.id,p.lease_generation,p.lease_expires_at,p.client_id,p.site_id,
                    cr.protocol_version,cr.security_level,cr.username,cr.auth_protocol,cr.privacy_protocol,
                    cr.secret_enc,cr.key_version
               FROM network_scan_profiles p
               JOIN network_credentials cr ON cr.id=p.credential_id AND cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id
              WHERE p.tenant_id=? AND cr.tenant_id=? AND p.id=? AND p.client_id=?
                AND p.lease_owner_agent_id=? AND p.lease_token_hash=? AND p.lease_generation=?
                AND p.lease_expires_at>NOW() AND p.is_enabled=1 AND cr.is_active=1 FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$tenantId,$profileId,$clientId,$agentId,$hash,$generation]);$row=$st->fetch();
        if(!is_array($row)||($row['site_id']!==null&&(int)$row['site_id']!==(int)($agent['site_id']??0)))throw new RuntimeException('collector lease is not materializable');
        $secret=snmp_secret_decrypt((string)$row['secret_enc'],$master,$tenantId,$clientId,(string)$row['protocol_version'],(int)$row['key_version']);
        $payload=$secret===null?null:snmp_polling_credential_payload($row,$secret,$settings['allow_v2c']);
        if($payload===null)throw new RuntimeException('collector credential is unavailable');
        $replace=tenant_prepare($pdo,"UPDATE network_scan_runs SET run_status='failed',failure_code='lease_replaced',finished_at=NOW()
                        WHERE tenant_id=? AND profile_id=? AND run_status IN ('queued','running')",$tenantId);
        $replace->execute([$tenantId,$profileId]);
        $insert=tenant_prepare($pdo,"INSERT INTO network_scan_runs
            (tenant_id,profile_id,collector_agent_id,run_status,queued_at,started_at)
            VALUES(?,?,?,'running',NOW(),NOW())",$tenantId);
        $insert->execute([$tenantId,$profileId,$agentId]);$runId=(int)$pdo->lastInsertId();if($runId<=0)throw new RuntimeException('scan run was not created');
        if(snmp_discovery_scope_resolve($discoveryScope,$rawSettings,$tenantId,$clientId,$agentId)['restricted'])
            mp_audit_write($pdo,$tenantId,null,$agentId,'snmp_discovery_run_started','run='.$runId.' profile='.$profileId.' collector='.$agentId,'',true);
        $leaseExpiry=new DateTimeImmutable((string)$row['lease_expires_at'],new DateTimeZone('UTC'));
        $ttl=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+'.MP_SNMP_CREDENTIAL_TTL_SEC.' seconds');
        $expiresAt=snmp_collector_db_time($ttl<$leaseExpiry?$ttl:$leaseExpiry);
        $json=json_encode($payload,JSON_UNESCAPED_SLASHES);if(!is_string($json))throw new RuntimeException('credential payload encoding failed');
        $envelope=snmp_polling_envelope_seal($json,$agentBearer,$profileId,$generation,$expiresAt);
        if(!$pdo->commit())throw new RuntimeException('SNMP assignment commit failed');
        return ['run_id'=>$runId,'credential'=>$envelope];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * Health owns a device once health monitoring has touched it: it has a latest-health row, or its
 * owning profile has ever had a health run. A discovery report never writes such a device — not
 * its owner profile, status, identity, last-seen time nor addresses — and never saves a second
 * device on a health-owned primary IP. Matching is by durable identity or by that primary IP.
 * The shared row lock keeps a concurrent ownership change from slipping between check and write.
 */
function snmp_polling_health_owned_match(PDO $pdo,int $tenantId,int $clientId,string $durableKey,string $ip):bool
{
    $st=tenant_prepare($pdo,"SELECT d.id FROM network_devices d
        WHERE d.tenant_id=? AND d.client_id=?
          AND (d.durable_key=? OR EXISTS(SELECT 1 FROM network_device_addresses a
                WHERE a.tenant_id=? AND a.device_id=d.id AND a.is_primary=1 AND a.ip_address=?))
          AND (EXISTS(SELECT 1 FROM network_device_poll_state s WHERE s.tenant_id=? AND s.device_id=d.id)
            OR EXISTS(SELECT 1 FROM network_poll_runs r WHERE r.tenant_id=? AND r.profile_id=d.discovery_profile_id))
        LIMIT 1 FOR SHARE",$tenantId);
    $st->execute([$tenantId,$clientId,$durableKey,$tenantId,$ip,$tenantId,$tenantId]);
    return $st->fetchColumn()!==false;
}

/** @return array{status:string,devices:int} */
function snmp_polling_ingest_report(PDO $pdo,int $agentId,array $raw,?array $rawSettings=null,?array $discoveryScope=null):array
{
    $settings=snmp_foundation_settings($rawSettings);if(!$settings['discovery_enabled'])return ['status'=>'disabled','devices'=>0];
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('SNMP report transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$agentId,true);if(!snmp_polling_agent_supported($agent))throw new RuntimeException('unsupported collector');
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        $profileId=(int)($raw['profile_id']??0);$generation=(int)($raw['generation']??0);$token=(string)($raw['lease_token']??'');
        if($profileId<=0||$generation<=0||!snmp_collector_token_valid($token))throw new RuntimeException('invalid scan report lease');
        $st=tenant_prepare($pdo,"SELECT id,client_id,site_id,cidrs_json,max_hosts FROM network_scan_profiles
            WHERE tenant_id=? AND id=? AND client_id=? AND lease_owner_agent_id=? AND lease_token_hash=?
              AND lease_generation=? AND lease_expires_at>NOW() AND is_enabled=1 FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$profileId,$clientId,$agentId,hash('sha256',$token),$generation]);$profile=$st->fetch();
        if(!is_array($profile)||($profile['site_id']!==null&&(int)$profile['site_id']!==(int)($agent['site_id']??0)))throw new RuntimeException('scan report lease is no longer valid');
        $decoded=json_decode((string)$profile['cidrs_json'],true);$cidrs=snmp_profile_cidrs_sanitize($decoded,min((int)$profile['max_hosts'],$settings['max_profile_hosts']));
        $report=$cidrs===null?null:snmp_polling_report_sanitize($raw,$clientId,$cidrs);if($report===null)throw new InvalidArgumentException('invalid scan report');
        $run=tenant_prepare($pdo,'SELECT run_status,failure_code,hosts_attempted,hosts_reachable,devices_identified,is_truncated
            FROM network_scan_runs WHERE tenant_id=? AND id=? AND profile_id=? AND collector_agent_id=? FOR UPDATE',$tenantId);
        $run->execute([$tenantId,$report['run_id'],$profileId,$agentId]);$runRow=$run->fetch();
        $runStatus=is_array($runRow)?(string)$runRow['run_status']:'';
        if(in_array($runStatus,['completed','partial','failed'],true)){
            $same=$runStatus===$report['status']&&(string)$runRow['failure_code']===$report['failure_code']
                &&(int)$runRow['hosts_attempted']===$report['hosts_attempted']
                &&(int)$runRow['hosts_reachable']===$report['hosts_reachable']
                &&(int)$runRow['devices_identified']===$report['devices_identified']
                &&(int)$runRow['is_truncated']===($report['is_truncated']?1:0);
            if(!$same)throw new RuntimeException('terminal scan report does not match stored summary');
            $pdo->rollBack();return ['status'=>'already_reported','devices'=>(int)$report['devices_identified']];
        }
        if($runStatus!=='running')throw new RuntimeException('scan run is not reportable');
        $healthSchema=snmp_collector_health_runs_available($pdo);
        foreach($report['devices']as$node){
            if($healthSchema&&snmp_polling_health_owned_match($pdo,$tenantId,$clientId,$node['durable_key'],$node['ip']))continue;
            $device=tenant_prepare($pdo,"INSERT INTO network_devices
                (tenant_id,client_id,site_id,discovery_profile_id,durable_key,identity_source,engine_id_hex,
                 chassis_id_hex,base_mac,serial_number,sys_object_id,sys_name,sys_description,vendor,model,
                 device_status,first_seen_at,last_seen_at,updated_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'reachable',NOW(),NOW(),NOW())
                ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id),site_id=VALUES(site_id),
                 discovery_profile_id=VALUES(discovery_profile_id),identity_source=VALUES(identity_source),
                 engine_id_hex=VALUES(engine_id_hex),chassis_id_hex=VALUES(chassis_id_hex),base_mac=VALUES(base_mac),
                 serial_number=VALUES(serial_number),sys_object_id=VALUES(sys_object_id),sys_name=VALUES(sys_name),
                 sys_description=VALUES(sys_description),vendor=VALUES(vendor),model=VALUES(model),
                 device_status=IF(network_devices.device_status='retired','retired',VALUES(device_status)),
                 last_seen_at=NOW(),updated_at=NOW()",$tenantId);
            $device->execute([$tenantId,$clientId,$profile['site_id'],$profileId,$node['durable_key'],$node['identity_source'],
                $node['engine_id_hex'],$node['chassis_id_hex'],$node['base_mac'],$node['serial_number'],$node['sys_object_id'],
                $node['sys_name'],$node['sys_description'],$node['vendor'],$node['model']]);
            $deviceId=(int)$pdo->lastInsertId();if($deviceId<=0)throw new RuntimeException('network device upsert failed');
            $demote=tenant_prepare($pdo,'UPDATE network_device_addresses SET is_primary=0 WHERE tenant_id=? AND device_id=? AND is_primary=1',$tenantId);
            $demote->execute([$tenantId,$deviceId]);
            $address=tenant_prepare($pdo,"INSERT INTO network_device_addresses
                (tenant_id,device_id,ip_address,prefix_length,is_primary,first_seen_at,last_seen_at)
                VALUES(?,?,?,?,1,NOW(),NOW()) ON DUPLICATE KEY UPDATE prefix_length=VALUES(prefix_length),is_primary=1,last_seen_at=NOW()",$tenantId);
            $address->execute([$tenantId,$deviceId,$node['ip'],$node['prefix_length']]);
        }
        $finish=tenant_prepare($pdo,"UPDATE network_scan_runs SET run_status=?,failure_code=?,hosts_attempted=?,
            hosts_reachable=?,devices_identified=?,is_truncated=?,finished_at=NOW()
            WHERE tenant_id=? AND id=? AND profile_id=? AND collector_agent_id=? AND run_status='running'",$tenantId);
        $finish->execute([$report['status'],$report['failure_code'],$report['hosts_attempted'],$report['hosts_reachable'],
            $report['devices_identified'],$report['is_truncated']?1:0,$tenantId,$report['run_id'],$profileId,$agentId]);
        if($finish->rowCount()!==1)throw new RuntimeException('scan run completion lost ownership');
        if(snmp_discovery_scope_resolve($discoveryScope,$rawSettings,$tenantId,$clientId,$agentId)['restricted'])
            mp_audit_write($pdo,$tenantId,null,$agentId,'snmp_discovery_run_finished','run='.$report['run_id'].' profile='.$profileId
                .' status='.$report['status'].' attempted='.$report['hosts_attempted'].' reachable='.$report['hosts_reachable']
                .' identified='.$report['devices_identified'].' truncated='.($report['is_truncated']?1:0),'',true);
        if($report['status']!=='failed'){
            $collector=tenant_prepare($pdo,'UPDATE network_collectors SET last_success_at=NOW() WHERE tenant_id=? AND profile_id=? AND agent_id=?',$tenantId);
            $collector->execute([$tenantId,$profileId,$agentId]);
        }
        if(!$pdo->commit())throw new RuntimeException('SNMP report commit failed');
        return ['status'=>'stored','devices'=>(int)$report['devices_identified']];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}
