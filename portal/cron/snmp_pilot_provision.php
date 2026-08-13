<?php
/**
 * CLI-only, owner-operated creation of a disabled SNMPv3 pilot.
 *
 * Dry run performs bounded reads only. Apply requires the exact confirmation phrase plus a real TTY;
 * it reads the same password twice with terminal echo disabled and never accepts secret material in
 * argv or environment variables.
 *
 * This is never scheduled. The owner invokes the deployed copy interactively at
 * /srv/8west/apps/milepost/current/cron/snmp_pilot_provision.php with `sudo php` and an SSH TTY.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const MP_SNMP_PROVISION_USAGE = 'usage: php cron/snmp_pilot_provision.php'
    . ' --tenant-id=N --client-id=N --client-name=NAME --site-name=NAME'
    . ' --agent-id=N --agent-hostname=NAME --cidr=A.B.C.D/NN --username=NAME'
    . ' --credential-label=LABEL --profile-name=NAME'
    . ' [--apply --confirm=PROVISION_DISABLED_SNMPV3_PILOT]';

/** @return array<string,string|bool>|null */
function snmp_provision_cli_args(array $argv): ?array
{
    $allowed = ['tenant-id','client-id','client-name','site-name','agent-id','agent-hostname','cidr',
        'username','credential-label','profile-name','confirm'];
    $out = ['apply'=>false];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--apply') {
            if ($out['apply'] === true) return null;
            $out['apply'] = true;
            continue;
        }
        if (!is_string($arg) || !preg_match('/^--([a-z-]+)=(.*)$/D', $arg, $m)
            || !in_array($m[1], $allowed, true) || array_key_exists($m[1], $out)) return null;
        $out[$m[1]] = $m[2];
    }
    foreach (array_slice($allowed, 0, 10) as $required) if (!array_key_exists($required, $out)) return null;
    if ($out['apply'] === true) {
        if (($out['confirm'] ?? '') !== 'PROVISION_DISABLED_SNMPV3_PILOT') return null;
    } elseif (array_key_exists('confirm', $out)) return null;
    return $out;
}

function snmp_provision_hidden_line(string $prompt): ?string
{
    if (!function_exists('stream_isatty') || !stream_isatty(STDIN) || DIRECTORY_SEPARATOR === '\\') return null;
    fwrite(STDERR, $prompt);
    $ignored = []; $status = 1;
    exec('stty -echo 2>/dev/null', $ignored, $status);
    if ($status !== 0) { fwrite(STDERR, PHP_EOL); return null; }
    try {
        $line = fgets(STDIN);
    } finally {
        $ignored = []; $restore = 1;
        exec('stty echo 2>/dev/null', $ignored, $restore);
        fwrite(STDERR, PHP_EOL);
    }
    return is_string($line) ? rtrim($line, "\r\n") : null;
}

function snmp_provision_emit(array $receipt, int $code): void
{
    echo json_encode($receipt, JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit($code);
}

$parsed = snmp_provision_cli_args(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : []);
if ($parsed === null) { fwrite(STDERR, MP_SNMP_PROVISION_USAGE . PHP_EOL); exit(2); }

$receipt = [
    'kind'=>'milepost-snmp-pilot-provision-v1',
    'mode'=>$parsed['apply'] ? 'apply' : 'preflight',
    'ok'=>false,
    'checks'=>[],
];
$password = null;
$confirmation = null;
$secretJson = null;
$masterSecret = null;

try {
    define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
    $configPath = dirname(__DIR__) . '/config/config.php';
    if (!is_file($configPath) || !is_readable($configPath)) throw new RuntimeException('bootstrap unavailable');
    require_once __DIR__ . '/../lib/snmp_provisioning.php';

    $spec = snmp_provisioning_spec_sanitize([
        'tenant_id'=>$parsed['tenant-id'],'client_id'=>$parsed['client-id'],'client_name'=>$parsed['client-name'],
        'site_name'=>$parsed['site-name'],'agent_id'=>$parsed['agent-id'],'agent_hostname'=>$parsed['agent-hostname'],
        'cidr'=>$parsed['cidr'],'username'=>$parsed['username'],'credential_label'=>$parsed['credential-label'],
        'profile_name'=>$parsed['profile-name'],
    ]);
    if ($spec === null) throw new InvalidArgumentException('invalid invocation');

    $settings = cfg('network_snmp', []);
    $settings = is_array($settings) ? $settings : [];
    $runtime = snmp_provisioning_runtime_preflight($settings);
    $database = snmp_provisioning_db_preflight(db(), $spec, false);
    $receipt['scope'] = [
        'tenant_id'=>$spec['tenant_id'],'client_id'=>$spec['client_id'],'client_name'=>$spec['client_name'],
        'site_name'=>$spec['site_name'],'agent_id'=>$spec['agent_id'],'agent_hostname'=>$spec['agent_hostname'],
        'cidr'=>$spec['cidr'],'protocol'=>'v3','security_level'=>'auth_priv','username'=>$spec['username'],
        'auth_protocol'=>'sha1','privacy_protocol'=>'aes128',
    ];
    $receipt['checks'] = ['runtime'=>$runtime,'database'=>$database];
    if (empty($runtime['ok']) || empty($database['ok'])) snmp_provision_emit($receipt, 1);
    if ($parsed['apply'] !== true) { $receipt['ok'] = true; snmp_provision_emit($receipt, 0); }

    $password = snmp_provision_hidden_line('SNMPv3 password: ');
    $confirmation = snmp_provision_hidden_line('Repeat SNMPv3 password: ');
    if ($password === null || $confirmation === null || !hash_equals($password, $confirmation)) {
        if (is_string($password) && function_exists('sodium_memzero')) sodium_memzero($password);
        if (is_string($confirmation) && function_exists('sodium_memzero')) sodium_memzero($confirmation);
        throw new RuntimeException('secret input refused');
    }

    // Re-read protected runtime state after the interactive pause. No stale preflight may cross it.
    $freshConfig = require $configPath;
    $freshSettings = is_array($freshConfig) && is_array($freshConfig['network_snmp'] ?? null)
        ? $freshConfig['network_snmp'] : [];
    $freshRuntime = snmp_provisioning_runtime_preflight($freshSettings);
    $masterSecret = snmp_polling_master_secret($freshSettings);
    if (empty($freshRuntime['ok']) || $masterSecret === null) throw new RuntimeException('runtime changed');

    $secretJson = snmp_secret_payload_sanitize([
        'auth_secret'=>$password,'privacy_secret'=>$password,
    ], [
        'protocol'=>'v3','security_level'=>'auth_priv','username'=>$spec['username'],
        'auth_protocol'=>'sha1','privacy_protocol'=>'aes128',
    ]);
    if ($secretJson === null) throw new RuntimeException('secret input refused');
    $created = snmp_provisioning_apply(db(), $spec, $secretJson, $masterSecret);
    if (function_exists('sodium_memzero')) {
        sodium_memzero($password); sodium_memzero($confirmation); sodium_memzero($secretJson); sodium_memzero($masterSecret);
    }
    $receipt['ok'] = true;
    $receipt['created'] = $created;
    snmp_provision_emit($receipt, 0);
} catch (InvalidArgumentException $e) {
    foreach (['password','confirmation','secretJson','masterSecret'] as $name) {
        if (is_string($$name) && function_exists('sodium_memzero')) sodium_memzero($$name);
    }
    $receipt['error'] = 'invalid_invocation';
} catch (Throwable $e) {
    foreach (['password','confirmation','secretJson','masterSecret'] as $name) {
        if (is_string($$name) && function_exists('sodium_memzero')) sodium_memzero($$name);
    }
    $receipt['error'] = 'provisioning_refused';
}
snmp_provision_emit($receipt, 1);
