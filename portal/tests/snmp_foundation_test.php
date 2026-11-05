<?php
/**
 * Phase 7.3 SNMP foundation — hermetic pure tests. CLI only; no DB or network.
 *
 *   php portal/tests/snmp_foundation_test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$prefix = 'mp-snmp-foundation-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(9));
$cleanup = static function (string $dir) use ($tmpParent, $prefix): void {
    if ($dir === '' || is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN = str_replace('\\', '/', $real); $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0 || strlen($realN) <= strlen($parentN) + 1
        || strncmp(basename($realN), $prefix, strlen($prefix)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) @unlink($path);
        elseif ($p->isDir()) @rmdir($path);
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($cleanup, $root): void { $cleanup($root); });

if (!@mkdir($root . '/portal/lib', 0700, true) || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create private fixture tree\n"); exit(2);
}
$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'snmp_foundation.php'] as $file) {
    if (!@copy($portalDir . '/lib/' . $file, $root . '/portal/lib/' . $file)) {
        fwrite(STDERR, "copy failed: $file\n"); exit(2);
    }
}
if (file_put_contents($root . '/portal/config/config.php', "<?php\nreturn [];\n") === false) {
    fwrite(STDERR, "could not write fixture config\n"); exit(2);
}
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
    function mb_substr($s, $start, $len = null, $enc = null) { return substr((string)$s, (int)$start, $len === null ? null : (int)$len); }
}
require_once $root . '/portal/lib/snmp_foundation.php';

$pass = 0; $fail = 0;
function snmp_t(string $name, bool $ok): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "ok   $name\n"; }
    else { $fail++; echo "FAIL $name\n"; }
}

echo "SNMP foundation: gates, bounds, secrets, identity\n";

/* Default-off gates. */
$defaults = snmp_foundation_settings([]);
snmp_t('all gates default off', !$defaults['discovery_enabled'] && !$defaults['polling_enabled'] && !$defaults['allow_v2c']);
snmp_t('string truth never enables', !snmp_discovery_enabled(['discovery_enabled'=>'true']));
snmp_t('polling has its own explicit gate after inventory exists', snmp_polling_enabled(['polling_enabled'=>true]));
snmp_t('v2c cannot outrun both read paths', !snmp_v2c_allowed(['allow_v2c'=>true]));
snmp_t('discovery stays off when only polling is enabled', !snmp_discovery_enabled(['polling_enabled'=>true]));
snmp_t('explicit discovery and v2c enables legacy gate', snmp_v2c_allowed(['discovery_enabled'=>true,'allow_v2c'=>true]));
snmp_t('pilot health requires polling alone with discovery and v2c off',
    snmp_health_gates_exact(snmp_foundation_settings(['polling_enabled'=>true]))
    && !snmp_health_gates_exact(snmp_foundation_settings(['polling_enabled'=>true,'discovery_enabled'=>true]))
    && !snmp_health_gates_exact(snmp_foundation_settings(['polling_enabled'=>true,'allow_v2c'=>true])));
$stoppedGates=snmp_foundation_effective_gates(true,false,true,true,true,true);
snmp_t('a real stop tombstone closes discovery and v2c even after polling is already off',
    $stoppedGates===['discovery'=>false,'polling'=>false,'v2c'=>false]
    &&snmp_foundation_effective_gates(true,false,true,false,true,false)
        ===['discovery'=>true,'polling'=>false,'v2c'=>true]);
snmp_t('health state blocks discovery even if the polling config bit has drifted off',
    snmp_foundation_effective_gates(true,false,false,true,false,true,true)
        ===['discovery'=>false,'polling'=>false,'v2c'=>false]
    &&snmp_foundation_effective_gates(true,false,false,true,false,true,false)
        ===['discovery'=>true,'polling'=>false,'v2c'=>false]);
snmp_t('host ceiling clamps low', snmp_foundation_settings(['max_profile_hosts'=>0])['max_profile_hosts'] === 1);
snmp_t('host ceiling clamps high', snmp_foundation_settings(['max_profile_hosts'=>99999])['max_profile_hosts'] === 4096);
snmp_t('collector lease duration clamps to reviewed bounds', snmp_foundation_settings(['collector_lease_sec'=>1])['collector_lease_sec'] === 60
    && snmp_foundation_settings(['collector_lease_sec'=>99999])['collector_lease_sec'] === 600);
snmp_t('collector freshness duration clamps to reviewed bounds', snmp_foundation_settings(['collector_stale_after_sec'=>1])['collector_stale_after_sec'] === 60
    && snmp_foundation_settings(['collector_stale_after_sec'=>99999])['collector_stale_after_sec'] === 900);

/* Private IPv4 profile bounds. */
snmp_t('CIDR canonicalizes', snmp_profile_cidrs_sanitize(['192.168.4.91/24']) === ['192.168.4.0/24']);
snmp_t('duplicate canonical range collapses', snmp_profile_cidrs_sanitize(['10.1.2.9/24','10.1.2.0/24']) === ['10.1.2.0/24']);
snmp_t('disjoint private ranges pass', snmp_profile_cidrs_sanitize(['10.0.0.0/24','172.16.8.0/24']) === ['10.0.0.0/24','172.16.8.0/24']);
snmp_t('overlapping ranges fail closed', snmp_profile_cidrs_sanitize(['10.0.0.0/24','10.0.0.128/25']) === null);
snmp_t('host budget is enforced', snmp_profile_cidrs_sanitize(['10.0.0.0/20'], 4095) === null);
snmp_t('implementation ceiling is enforced', snmp_profile_cidrs_sanitize(['10.0.0.1/32'], 4097) === null);
snmp_t('public IPv4 is refused', snmp_profile_cidrs_sanitize(['8.8.8.0/24']) === null);
snmp_t('loopback is refused', snmp_profile_cidrs_sanitize(['127.0.0.0/24']) === null);
snmp_t('link-local is refused', snmp_profile_cidrs_sanitize(['169.254.0.0/24']) === null);
snmp_t('IPv6 is refused', snmp_profile_cidrs_sanitize(['fd00::/64']) === null);
snmp_t('prefix wider than contract is refused', snmp_profile_cidrs_sanitize(['10.0.0.0/15']) === null);
snmp_t('associative input is refused', snmp_profile_cidrs_sanitize(['cidr'=>'10.0.0.0/24']) === null);
snmp_t('empty profile is refused', snmp_profile_cidrs_sanitize([]) === null);

/* Credential policy and secret envelope. */
$v3 = snmp_credential_metadata_sanitize([
    'protocol'=>'V3', 'security_level'=>'auth_priv', 'username'=>'poller',
    'auth_protocol'=>'sha256', 'privacy_protocol'=>'aes128',
], false);
snmp_t('v3 authPriv metadata canonicalizes', $v3 === [
    'protocol'=>'v3','security_level'=>'auth_priv','username'=>'poller',
    'auth_protocol'=>'sha256','privacy_protocol'=>'aes128',
]);
$v3NoPriv = snmp_credential_metadata_sanitize([
    'protocol'=>'v3','security_level'=>'auth_no_priv','username'=>'legacy-poller',
    'auth_protocol'=>'sha1','privacy_protocol'=>'none',
], false);
snmp_t('explicit v3 authNoPriv compatibility passes', is_array($v3NoPriv) && $v3NoPriv['auth_protocol'] === 'sha1');
snmp_t('v3 noAuth is outside vocabulary', snmp_credential_metadata_sanitize(['protocol'=>'v3','security_level'=>'no_auth','username'=>'poller'], false) === null);
snmp_t('v2c requires explicit legacy gate', snmp_credential_metadata_sanitize(['protocol'=>'v2c'], false) === null);
$v2c = snmp_credential_metadata_sanitize(['protocol'=>'v2c'], true);
snmp_t('v2c passes only with gate', is_array($v2c) && $v2c['security_level'] === 'community');
snmp_t('v1 is always refused', snmp_credential_metadata_sanitize(['protocol'=>'v1'], true) === null);
snmp_t('control character in username is refused', snmp_credential_metadata_sanitize(['protocol'=>'v3','username'=>"bad\nname"], false) === null);

$authValue = 'auth-' . str_repeat('a', 12);
$privacyValue = 'privacy-' . str_repeat('p', 12);
$v3Secret = snmp_secret_payload_sanitize(['auth_secret'=>$authValue,'privacy_secret'=>$privacyValue,'extra'=>'drop'], $v3 ?? []);
snmp_t('v3 secret payload is minimal canonical JSON', $v3Secret === json_encode(['auth_secret'=>$authValue,'privacy_secret'=>$privacyValue]));
snmp_t('short v3 secret is refused', snmp_secret_payload_sanitize(['auth_secret'=>str_repeat('s', 7),'privacy_secret'=>$privacyValue], $v3 ?? []) === null);
snmp_t('invalid UTF-8 secret is refused', !snmp_secret_value_valid("valid123\xFF"));
$communityValue = 'community-' . str_repeat('c', 12);
$v2Secret = snmp_secret_payload_sanitize(['community'=>$communityValue,'extra'=>'drop'], $v2c ?? []);
snmp_t('v2c community payload is minimal', $v2Secret === json_encode(['community'=>$communityValue]));

$master = str_repeat('Milepost-test-key-', 3);
$plain = $v3Secret ?? '';
$sealed1 = snmp_secret_encrypt($plain, $master, 7, 41, 'v3', 1);
$sealed2 = snmp_secret_encrypt($plain, $master, 7, 41, 'v3', 1);
snmp_t('AES-GCM round trip succeeds in exact context', snmp_secret_decrypt($sealed1, $master, 7, 41, 'v3', 1) === $plain);
snmp_t('fresh IV makes ciphertext non-deterministic', $sealed1 !== $sealed2);
snmp_t('wrong tenant fails authentication', snmp_secret_decrypt($sealed1, $master, 8, 41, 'v3', 1) === null);
snmp_t('wrong client fails authentication', snmp_secret_decrypt($sealed1, $master, 7, 42, 'v3', 1) === null);
snmp_t('wrong protocol fails authentication', snmp_secret_decrypt($sealed1, $master, 7, 41, 'v2c', 1) === null);
snmp_t('wrong key version fails authentication', snmp_secret_decrypt($sealed1, $master, 7, 41, 'v3', 2) === null);
snmp_t('wrong master key fails authentication', snmp_secret_decrypt($sealed1, str_repeat('x', 40), 7, 41, 'v3', 1) === null);
$tampered = $sealed1; $tampered[strlen($tampered) - 1] = chr(ord($tampered[strlen($tampered) - 1]) ^ 1);
snmp_t('ciphertext tamper fails authentication', snmp_secret_decrypt($tampered, $master, 7, 41, 'v3', 1) === null);
snmp_t('truncated envelope fails closed', snmp_secret_decrypt(substr($sealed1, 0, 20), $master, 7, 41, 'v3', 1) === null);

/* Strongest-first, per-client durable identity. */
$facts = ['engine_id'=>'80:00:1F:88:80:59:DC:48:61:45:59:42:6F','chassis_id'=>'AABBCCDDEEFF',
    'serial_number'=>'SER-1','sys_object_id'=>'.1.3.6.1.4.1.9','base_mac'=>'00:11:22:33:44:55','ip'=>'10.0.0.9'];
$engineIdentity = snmp_device_durable_identity(41, 9, $facts);
snmp_t('engine ID wins identity precedence', is_array($engineIdentity) && $engineIdentity['source'] === 'engine_id');
$chassisIdentity = snmp_device_durable_identity(41, 9, array_merge($facts, ['engine_id'=>'']));
snmp_t('chassis ID is second choice', is_array($chassisIdentity) && $chassisIdentity['source'] === 'chassis_id');
$serialIdentity = snmp_device_durable_identity(41, 9, array_merge($facts, ['engine_id'=>'','chassis_id'=>'']));
snmp_t('serial plus sysObjectID is third choice', is_array($serialIdentity) && $serialIdentity['source'] === 'serial');
$macIdentity = snmp_device_durable_identity(41, 9, ['base_mac'=>'00-11-22-33-44-55','ip'=>'10.0.0.9']);
snmp_t('unicast base MAC is fourth choice', is_array($macIdentity) && $macIdentity['source'] === 'base_mac');
$provisional = snmp_device_durable_identity(41, 9, ['base_mac'=>'01:11:22:33:44:55','ip'=>'10.0.0.9']);
snmp_t('multicast MAC is refused and private IP is provisional', is_array($provisional) && $provisional['source'] === 'provisional_ip');
snmp_t('non-hex identity text is refused rather than stripped', snmp_device_durable_identity(41, 9, ['engine_id'=>'junk-80001F88','ip'=>'10.0.0.9'])['source'] === 'provisional_ip');
snmp_t('public IP cannot become provisional identity', snmp_device_durable_identity(41, 9, ['ip'=>'8.8.8.8']) === null);
snmp_t('client boundary changes durable hash', ($engineIdentity['key'] ?? '') !== (snmp_device_durable_identity(42, 9, $facts)['key'] ?? ''));
snmp_t('invalid client refuses identity', snmp_device_durable_identity(0, 9, $facts) === null);

echo "ALL $pass CHECKS PASSED; FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
