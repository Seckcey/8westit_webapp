<?php
/**
 * Milepost Phase 7.3 SNMP foundation.
 *
 * This file is deliberately non-networking. It defines the fail-closed configuration, bounded
 * private-IPv4 scan-profile contract, credential metadata/secret envelope, and durable network
 * device identity used by later collector and ingestion slices. It opens no socket, exposes no
 * endpoint, dispatches no job, and performs no database write.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

/**
 * The runtime interlock. Discovery beside an admission (statePresent) or beside polling closes every
 * path, unless $discoveryOptedIn: scanning is consent-scoped and the health state allows it (no
 * state file, or a readable ongoing admission whose whole runtime preflight is open). Every runtime
 * scan needs a per-client consent admission, so scanning and health polling may then run together.
 * @return array{discovery:bool,polling:bool,v2c:bool}
 */
function snmp_foundation_effective_gates(bool$discovery,bool$polling,bool$v2c,
    bool$runtimeConfig,bool$stopRequested=false,bool$windowReady=true,bool$statePresent=false,
    bool$discoveryOptedIn=false):array
{
    $blockingDiscovery=$discovery&&!$discoveryOptedIn;
    if($runtimeConfig&&($stopRequested||($blockingDiscovery&&$statePresent)||($polling&&($blockingDiscovery||$v2c||!$windowReady))))
        return['discovery'=>false,'polling'=>false,'v2c'=>false];
    return['discovery'=>$discovery,'polling'=>$polling,'v2c'=>$v2c];
}

/** @return array{discovery_enabled:bool,polling_enabled:bool,allow_v2c:bool,max_profile_hosts:int,collector_lease_sec:int,collector_stale_after_sec:int} */
function snmp_foundation_settings(?array $raw = null): array
{
    $fromConfig = $raw === null;
    if ($raw === null) {
        $configured = cfg('network_snmp', []);
        $raw = is_array($configured) ? $configured : [];
    }
    $max = $raw['max_profile_hosts'] ?? 4096;
    $max = is_int($max) ? $max : (is_string($max) && ctype_digit($max) ? (int)$max : 4096);
    $max = max(1, min(4096, $max));
    $lease = $raw['collector_lease_sec'] ?? 180;
    $lease = is_int($lease) ? $lease : (is_string($lease) && ctype_digit($lease) ? (int)$lease : 180);
    $lease = max(60, min(600, $lease));
    $stale = $raw['collector_stale_after_sec'] ?? 180;
    $stale = is_int($stale) ? $stale : (is_string($stale) && ctype_digit($stale) ? (int)$stale : 180);
    $stale = max(60, min(900, $stale));
    $discovery = ($raw['discovery_enabled'] ?? false) === true;
    $polling = ($raw['polling_enabled'] ?? false) === true;
    $v2c = ($raw['allow_v2c'] ?? false) === true;
    /* A fixed stop tombstone closes every real SNMP path, even after polling has been killed. The
       bounded pilot deadline is also authoritative whenever real polling is requested. Explicit
       arrays stay hermetic for migration and contract tests. */
    $stopRequested=false;$windowReady=true;$statePresent=false;$discoveryOptedIn=false;
    if($fromConfig){
        require_once __DIR__.'/snmp_health_pilot_stop.php';
        $stopRequested=snmp_health_pilot_stop_marker_present();
        if(!$stopRequested&&($discovery||$polling)){
            require_once __DIR__.'/snmp_health_pilot.php';
            $statePresent=snmp_health_pilot_state_exists();
            $window=$statePresent?snmp_health_pilot_window_load():null;
            $preflightOk=$window!==null&&$window['kind']===MP_SNMP_HEALTH_MONITORING_KIND
                &&snmp_health_pilot_runtime_preflight($raw,true,true,$window)['ok'];
            if($polling)$windowReady=$window!==null&&($window['kind']!==MP_SNMP_HEALTH_MONITORING_KIND||$preflightOk);
            /* Every runtime scan is consent-scoped (snmp_discovery_scope_runtime), so the switch no
               longer needs a file opt-in. It runs beside an open ongoing admission, or where no
               health state exists. A finite pilot or a refused state file still closes every path. */
            $discoveryOptedIn=$discovery&&($statePresent?$preflightOk:true);
        }
    }
    $gates=snmp_foundation_effective_gates(
        $discovery,$polling,$v2c,$fromConfig,$stopRequested,$windowReady,$statePresent,$discoveryOptedIn
    );
    $discovery=$gates['discovery'];$polling=$gates['polling'];$v2c=$gates['v2c'];
    return [
        'discovery_enabled' => $discovery,
        'polling_enabled'   => $polling,
        'allow_v2c'         => ($discovery || $polling) && $v2c,
        'max_profile_hosts' => $max,
        'collector_lease_sec'       => $lease,
        'collector_stale_after_sec' => $stale,
        /* True only on the runtime path when consent-scoped scanning runs beside admitted health. */
        'discovery_beside_health' => $discovery && $polling && $discoveryOptedIn,
    ];
}

/**
 * Recurring health is valid only with polling on and v2c off, and with discovery off, or on only
 * because the runtime gate admitted consent-scoped scanning beside health. Hermetic arrays stay strict.
 */
function snmp_health_gates_exact(array$settings):bool
{
    return($settings['polling_enabled']??false)===true
        &&(($settings['discovery_enabled']??false)===false||($settings['discovery_beside_health']??false)===true)
        &&($settings['allow_v2c']??false)===false;
}

function snmp_discovery_enabled(?array $raw = null): bool
{
    return snmp_foundation_settings($raw)['discovery_enabled'];
}

function snmp_polling_enabled(?array $raw = null): bool
{
    return snmp_foundation_settings($raw)['polling_enabled'];
}

function snmp_v2c_allowed(?array $raw = null): bool
{
    return snmp_foundation_settings($raw)['allow_v2c'];
}

/** IPv4 text to an unsigned 32-bit integer, or null. */
function snmp_ipv4_u32(string $ip): ?int
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return null;
    $signed = ip2long($ip);
    if ($signed === false) return null;
    return $signed < 0 ? $signed + 4294967296 : $signed;
}

/** True only when the entire inclusive range is RFC1918 private IPv4. */
function snmp_private_ipv4_range(int $start, int $end): bool
{
    foreach ([['10.0.0.0','10.255.255.255'], ['172.16.0.0','172.31.255.255'], ['192.168.0.0','192.168.255.255']] as $r) {
        $lo = snmp_ipv4_u32($r[0]); $hi = snmp_ipv4_u32($r[1]);
        if ($lo !== null && $hi !== null && $start >= $lo && $end <= $hi) return true;
    }
    return false;
}

/**
 * Strict all-or-nothing CIDR sanitizer for an admin-authored scan profile.
 *
 * - list only, 1..16 distinct entries;
 * - IPv4 RFC1918 only (public/loopback/link-local/multicast are refused);
 * - prefix /16../32, canonicalized to the network address;
 * - total address budget <= $maxHosts, whose implementation ceiling is 4096.
 *
 * @return list<string>|null canonical CIDRs, or null on any malformed/unsafe input.
 */
function snmp_profile_cidrs_sanitize($raw, int $maxHosts = 4096): ?array
{
    if (!is_array($raw) || !array_is_list($raw) || count($raw) < 1 || count($raw) > 16) return null;
    if ($maxHosts < 1 || $maxHosts > 4096) return null;
    $out = []; $ranges = []; $total = 0;
    foreach ($raw as $entry) {
        if (!is_string($entry) || !preg_match('/^([^\/]+)\/(\d{1,2})$/', trim($entry), $m)) return null;
        $ip = snmp_ipv4_u32(trim($m[1]));
        $prefix = (int)$m[2];
        if ($ip === null || $prefix < 16 || $prefix > 32) return null;
        $size = 2 ** (32 - $prefix);
        $mask = $prefix === 32 ? 4294967295 : (4294967295 - ($size - 1));
        $start = $ip & $mask; $end = $start + $size - 1;
        if (!snmp_private_ipv4_range($start, $end)) return null;
        $canonical = long2ip($start) . '/' . $prefix;
        if (!in_array($canonical, $out, true)) {
            foreach ($ranges as [$knownStart, $knownEnd]) {
                if ($start <= $knownEnd && $end >= $knownStart) return null;
            }
            $total += $size;
            if ($total > $maxHosts) return null;
            $out[] = $canonical;
            $ranges[] = [$start, $end];
        }
    }
    return $out;
}

/** @return array<string,string>|null non-secret metadata only. */
function snmp_credential_metadata_sanitize($raw, bool $allowV2c): ?array
{
    if (!is_array($raw)) return null;
    $protocol = strtolower(trim((string)($raw['protocol'] ?? '')));
    if ($protocol === 'v3') {
        $username = trim((string)($raw['username'] ?? ''));
        $level = strtolower(trim((string)($raw['security_level'] ?? 'auth_priv')));
        $auth = strtolower(trim((string)($raw['auth_protocol'] ?? 'sha256')));
        $privacy = strtolower(trim((string)($raw['privacy_protocol'] ?? ($level === 'auth_priv' ? 'aes128' : 'none'))));
        if ($username === '' || strlen($username) > 64 || preg_match('//u', $username) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $username)) return null;
        if (!in_array($level, ['auth_priv','auth_no_priv'], true)) return null;
        if (!in_array($auth, ['sha256','sha1'], true)) return null;
        if (($level === 'auth_priv' && $privacy !== 'aes128') || ($level === 'auth_no_priv' && $privacy !== 'none')) return null;
        return ['protocol'=>'v3','security_level'=>$level,'username'=>$username,
            'auth_protocol'=>$auth,'privacy_protocol'=>$privacy];
    }
    if ($protocol === 'v2c' && $allowV2c) {
        return ['protocol'=>'v2c','security_level'=>'community','username'=>'',
            'auth_protocol'=>'none','privacy_protocol'=>'none'];
    }
    return null; // includes SNMPv1 and v2c without the explicit legacy gate
}

function snmp_secret_value_valid($value): bool
{
    return is_string($value) && strlen($value) >= 8 && strlen($value) <= 255
        && preg_match('//u', $value) === 1
        && !preg_match('/[\x00-\x1F\x7F]/', $value);
}

/** Return a minimal canonical JSON secret payload, or null. */
function snmp_secret_payload_sanitize($raw, array $metadata): ?string
{
    if (!is_array($raw)) return null;
    if (($metadata['protocol'] ?? '') === 'v3') {
        $auth = $raw['auth_secret'] ?? null;
        if (!snmp_secret_value_valid($auth)) return null;
        $payload = ['auth_secret'=>$auth];
        if (($metadata['security_level'] ?? '') === 'auth_priv') {
            $privacy = $raw['privacy_secret'] ?? null;
            if (!snmp_secret_value_valid($privacy)) return null;
            $payload['privacy_secret'] = $privacy;
        }
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : null;
    }
    if (($metadata['protocol'] ?? '') === 'v2c' && snmp_secret_value_valid($raw['community'] ?? null)) {
        $json = json_encode(['community'=>$raw['community']], JSON_UNESCAPED_SLASHES);
        return is_string($json) ? $json : null;
    }
    return null;
}

function snmp_secret_aad(int $tenantId, int $clientId, string $protocol, int $keyVersion): string
{
    return "milepost:snmp:v1|tenant=$tenantId|client=$clientId|protocol=$protocol|key=$keyVersion";
}

function snmp_secret_key(string $masterSecret, int $keyVersion): string
{
    if (strlen($masterSecret) < 32 || $keyVersion < 1) throw new InvalidArgumentException('invalid SNMP envelope key context');
    return hash_hkdf('sha256', $masterSecret, 32, 'milepost:snmp-credentials:v' . $keyVersion);
}

/** AES-256-GCM seal: iv(12) || tag(16) || ciphertext, bound to tenant/client/protocol/version AAD. */
function snmp_secret_encrypt(string $plaintext, string $masterSecret, int $tenantId, int $clientId,
                             string $protocol, int $keyVersion = 1): string
{
    if ($plaintext === '' || $tenantId <= 0 || $clientId <= 0 || !in_array($protocol, ['v3','v2c'], true)) {
        throw new InvalidArgumentException('invalid SNMP envelope context');
    }
    $iv = random_bytes(12); $tag = '';
    $aad = snmp_secret_aad($tenantId, $clientId, $protocol, $keyVersion);
    $ct = openssl_encrypt($plaintext, 'aes-256-gcm', snmp_secret_key($masterSecret, $keyVersion),
        OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if ($ct === false || strlen($tag) !== 16) throw new RuntimeException('SNMP credential encryption failed');
    return $iv . $tag . $ct;
}

/** Fail-closed open: null for tamper, malformed data, wrong owner/protocol/version, or wrong key. */
function snmp_secret_decrypt(string $blob, string $masterSecret, int $tenantId, int $clientId,
                             string $protocol, int $keyVersion = 1): ?string
{
    if (strlen($blob) < 29 || $tenantId <= 0 || $clientId <= 0 || !in_array($protocol, ['v3','v2c'], true)) return null;
    try { $key = snmp_secret_key($masterSecret, $keyVersion); } catch (Throwable $e) { return null; }
    $pt = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        substr($blob, 0, 12), substr($blob, 12, 16),
        snmp_secret_aad($tenantId, $clientId, $protocol, $keyVersion));
    return is_string($pt) ? $pt : null;
}

function snmp_hex_identity($value, int $maxBytes): string
{
    if (!is_string($value)) return '';
    $value = trim($value);
    if (strncasecmp($value, '0x', 2) === 0) $value = substr($value, 2);
    if ($value === '' || preg_match('/^[0-9A-Fa-f](?:[0-9A-Fa-f:.\-\s]*[0-9A-Fa-f])?$/', $value) !== 1) return '';
    $hex = strtoupper((string)preg_replace('/[:.\-\s]/', '', $value));
    return $hex !== '' && strlen($hex) <= ($maxBytes * 2) && strlen($hex) % 2 === 0 ? $hex : '';
}

/**
 * Resolve a stable per-client identity in strongest-first order.
 * @return array{source:string,key:string,value:string}|null
 */
function snmp_device_durable_identity(int $clientId, int $profileId, array $facts): ?array
{
    if ($clientId <= 0) return null;
    $source = ''; $value = '';
    $engine = snmp_hex_identity($facts['engine_id'] ?? '', 32);
    $chassis = snmp_hex_identity($facts['chassis_id'] ?? '', 64);
    $serial = mb_substr(trim((string)($facts['serial_number'] ?? '')), 0, 128);
    if (preg_match('//u', $serial) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $serial)) $serial = '';
    $oid = trim((string)($facts['sys_object_id'] ?? ''));
    $mac = snmp_hex_identity($facts['base_mac'] ?? '', 6);
    $ip = trim((string)($facts['ip'] ?? ''));
    $engineValid = strlen($engine) >= 10 && preg_match('/^0+$/', $engine) !== 1;
    $chassisValid = $chassis !== '' && preg_match('/^0+$/', $chassis) !== 1;
    $macValid = strlen($mac) === 12 && !in_array($mac, ['000000000000','FFFFFFFFFFFF'], true)
        && (hexdec(substr($mac, 0, 2)) & 1) === 0;
    $ipU32 = snmp_ipv4_u32($ip);
    if ($engineValid) { $source = 'engine_id'; $value = $engine; }
    elseif ($chassisValid) { $source = 'chassis_id'; $value = $chassis; }
    elseif ($serial !== '' && strlen($oid) <= 128 && preg_match('/^\.?(?:\d+\.)*\d+$/', $oid)) { $source = 'serial'; $value = $oid . '|' . $serial; }
    elseif ($macValid) { $source = 'base_mac'; $value = $mac; }
    elseif ($profileId > 0 && $ipU32 !== null && snmp_private_ipv4_range($ipU32, $ipU32)) {
        $source = 'provisional_ip'; $value = $profileId . '|' . $ip;
    } else return null;
    return ['source'=>$source, 'key'=>hash('sha256', "v1|client=$clientId|$source|$value"), 'value'=>$value];
}
