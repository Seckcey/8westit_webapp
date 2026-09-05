<?php
/**
 * LAN push-deploy (PR 2): portal unit tests for lib/lan_deploy.php. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/lan_deploy_test.php
 *
 * DB-free, web-server-free, fully ISOLATED FROM THE CHECKOUT (private temp tree; copies the
 * ACTUAL bootstrap.php + capabilities.php + lan.php + lan_deploy.php; fixture config inside that
 * tree). Covers the
 * credential crypto (round-trip, tamper, wrong-key), the gate, payload build/redact, and the
 * deployable-node rule. The PDO plumbing (ld_cred_* rows, claim injection) is thin by design;
 * its security invariant — decryption only into the claim response, client-matched — lives in
 * ld_cred_decrypt_for(), whose client-match branch is proven here with a stub PDO subclass.
 * Exit 0 = all pass. NEVER deploy portal/tests/ to the web host (CLI harness only).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-landepl-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
    if (strlen($realN) <= strlen($parentN) + 1) return;
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true) || !@mkdir($root . '/portal/lib', 0700, true) || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'capabilities.php', 'lan.php', 'lan_deploy.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
$fixture = "<?php\nreturn " . var_export([
    'app_secret' => str_repeat('a5', 32),   // fixture-only, obviously not a real secret
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $fixture) === false) {
    fwrite(STDERR, "could not write the fixture config\n"); exit(2);
}

if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
    function mb_substr($s, $start, $len = null, $enc = null) { return substr((string)$s, (int)$start, $len === null ? null : (int)$len); }
}

require_once $root . '/portal/lib/lan.php';
require_once $root . '/portal/lib/lan_deploy.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}
$setCfg = static function ($v): void { global $CONFIG; $CONFIG['lan_deploy'] = $v; };

echo "lan push-deploy: gate, crypto, payload\n";

/* ── Gate ──────────────────────────────────────────────────────────────────── */
$setCfg(null);                 t('gate absent => off', lan_deploy_enabled() === false);
$setCfg('garbage');            t('gate malformed => off', lan_deploy_enabled() === false);
$setCfg(['enabled' => true]);  t('enabled=true => on', lan_deploy_enabled() === true);
$setCfg(['enabled' => false]); t('enabled=false => off', lan_deploy_enabled() === false);

/* ── Placeholder ───────────────────────────────────────────────────────────── */
t('placeholder is 64 chars', strlen(ld_placeholder()) === 64);
t('placeholder has the marker', str_starts_with(ld_placeholder(), '8WESTIT-ENROLLKEY-PLACEHOLDER-'));

/* ── Credential crypto (needs the openssl extension; skipped where unavailable) ────────────── */
$HAVE_OPENSSL = function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
if (!$HAVE_OPENSSL) {
    echo "  --  openssl/aes-256-gcm unavailable in this PHP — crypto + client-match assertions skipped (covered in production/CI PHP)\n";
}
if ($HAVE_OPENSSL) {
$blob = ld_encrypt('S3cret!pass');
t('round-trip', ld_decrypt($blob) === 'S3cret!pass');
t('iv randomizes ciphertext', ld_encrypt('S3cret!pass') !== $blob);
$tampered = $blob; $tampered[20] = chr(ord($tampered[20]) ^ 1);
t('tampered blob => null (fail closed)', ld_decrypt($tampered) === null);
t('short blob => null', ld_decrypt('tiny') === null);
$goodKey = ld_key();
$CONFIG['app_secret'] = str_repeat('b6', 32);
t('wrong key => null (rotation fails closed)', ld_decrypt($blob) === null);
$CONFIG['app_secret'] = str_repeat('a5', 32);
t('key is deterministic per secret', hash_equals($goodKey, ld_key()));

/* ── ld_cred_decrypt_for client match (stub PDO) ───────────────────────────── */
class LdStubStatement extends PDOStatement
{
    public $result;
    // PUBLIC on purpose: PDOStatement declares __construct protected, and copying that visibility
    // made LdStubPdo::prepare()'s own `new LdStubStatement(...)` a fatal Error — this suite died
    // there on every run. Widening visibility in a subclass is legal; narrowing it broke the stub.
    public function __construct($row) { $this->result = $row; }
    public function execute($params = null): bool { return true; }
    public function fetch($mode = null, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0): mixed { return $this->result; }
}
class LdStubPdo extends PDO
{
    private $row;
    public function __construct($row) { $this->row = $row; }
    public function prepare($query, $options = []): PDOStatement|false { return new LdStubStatement($this->row); }
}
$secretRow = ['client_id' => 7, 'username' => 'ACME\\admin', 'secret_enc' => ld_encrypt('pw123')];
$ok = ld_cred_decrypt_for(new LdStubPdo($secretRow), 5, 7);
t('decrypts for the matching client', is_array($ok) && $ok['username'] === 'ACME\\admin' && $ok['password'] === 'pw123');
t('refuses a different client', ld_cred_decrypt_for(new LdStubPdo($secretRow), 5, 8) === null);
t('refuses a null-client agent', ld_cred_decrypt_for(new LdStubPdo($secretRow), 5, null) === null);
t('missing row => null', ld_cred_decrypt_for(new LdStubPdo(false), 5, 7) === null);
} // HAVE_OPENSSL

/* ── Payload build ─────────────────────────────────────────────────────────── */
$p = json_decode(ld_build_payload(
    ['10.0.0.5', '10.0.0.6', 'not-an-ip', '10.0.0.5'], 'https://portal.test/installer_patched.php',
    'TICKET123', strtoupper(hash('sha256', 'x')), null, true), true);
t('targets validated+deduped', $p['targets'] === ['10.0.0.5', '10.0.0.6']);
t('sha lowercased', $p['sha256'] === hash('sha256', 'x'));
t('cred_ref omitted when none', !isset($p['cred_ref']));
t('interactive flag kept', $p['allow_interactive'] === true);
$p2 = json_decode(ld_build_payload(['10.0.0.5'], 'https://u/', 'T', hash('sha256', 'x'), 9, false), true);
t('cred_ref included when set', ($p2['cred_ref'] ?? null) === 9 && $p2['allow_interactive'] === false);
$manyTargets = [];
for ($i = 1; $i <= 40; $i++) $manyTargets[] = '10.0.0.' . $i;
$many = ld_build_payload($manyTargets, 'https://u/', 'T', hash('sha256', 'x'), null, false);
t('32-target cap', count(json_decode($many, true)['targets']) === 32);

/* ── Payload redaction (job display) ───────────────────────────────────────── */
$full = ld_build_payload(['10.0.0.5', '10.0.0.6'], 'https://u/', 'SECRET-TICKET', hash('sha256', 'x'), 9, true);
$red = ld_redact_payload($full);
t('redact has no ticket', strpos($red, 'SECRET-TICKET') === false);
t('redact has no cred id', strpos($red, '9') === false || strpos($red, 'cred_ref') === false);
t('redact summarizes', str_contains($red, '2 target(s)') && str_contains($red, 'stored creds'));

/* ── Deployable-node rule ──────────────────────────────────────────────────── */
t('windows online unmanaged => deployable', lan_node_deployable(['is_online' => 1, 'matched_agent_id' => null, 'os_guess' => 'windows']) === true);
t('windows? => deployable', lan_node_deployable(['is_online' => 1, 'matched_agent_id' => null, 'os_guess' => 'windows?']) === true);
t('offline => not', lan_node_deployable(['is_online' => 0, 'matched_agent_id' => null, 'os_guess' => 'windows']) === false);
t('managed => not', lan_node_deployable(['is_online' => 1, 'matched_agent_id' => 4, 'os_guess' => 'windows']) === false);
t('linux => not', lan_node_deployable(['is_online' => 1, 'matched_agent_id' => null, 'os_guess' => 'linux/ssh']) === false);

/* ── Per-target outcome parsing (agent LanDeployer.BuildOutput format) ─────── */
$sampleOut = "lan_deploy: 1 installed, 1 auth-failed, 1 smb-unreachable, 2 failed, 1 skipped (budget) of 6 targets\n"
    . "10.0.0.5: installed (exit 0)\n"
    . "10.0.0.6: installed (exit 3010, reboot required)\n"
    . "10.0.0.7: auth failed (identity+creds)\n"
    . "10.0.0.8: smb unreachable\n"
    . "10.0.0.9: msiexec exit 1603\n"
    . "10.0.0.10: skipped (budget)\n"
    . "10.0.0.11: something the future agent says\n"
    . "garbage line without ip\n";
$parsed = ld_parse_target_outcomes($sampleOut);
t('summary line skipped, 7 targets parsed', count($parsed) === 7);
t('installed exit 0', ($parsed['10.0.0.5']['kind'] ?? '') === 'installed');
t('installed 3010 counts as installed', ($parsed['10.0.0.6']['kind'] ?? '') === 'installed');
t('auth failed', ($parsed['10.0.0.7']['kind'] ?? '') === 'auth-failed');
t('smb unreachable', ($parsed['10.0.0.8']['kind'] ?? '') === 'smb-unreachable');
t('msiexec failure', ($parsed['10.0.0.9']['kind'] ?? '') === 'failed');
t('skipped', ($parsed['10.0.0.10']['kind'] ?? '') === 'skipped');
t('unknown detail never guessed', ($parsed['10.0.0.11']['kind'] ?? '') === 'unknown');
t('empty output => empty', ld_parse_target_outcomes('') === []);
t('detail preserved', ($parsed['10.0.0.9']['detail'] ?? '') === 'msiexec exit 1603');

/* ── Deploy verdict ────────────────────────────────────────────────────────── */
$NOW = 1700000000;
$jobDone = static fn(string $output, int $finished): array =>
    ['status' => 'done', 'output' => $output, 'finished_at' => gmdate('Y-m-d H:i:s', $finished)];
$out5 = "lan_deploy: 1 installed of 1 targets\n10.0.0.5: installed (exit 0)";

t('no job => none', ld_deploy_verdict(null, '10.0.0.5', null, $NOW)['state'] === 'none');
t('queued job => queued', ld_deploy_verdict(['status' => 'queued', 'output' => null, 'finished_at' => null], '10.0.0.5', null, $NOW)['state'] === 'queued');
t('running job => running', ld_deploy_verdict(['status' => 'running', 'output' => null, 'finished_at' => null], '10.0.0.5', null, $NOW)['state'] === 'running');
$vFail = ld_deploy_verdict($jobDone("lan_deploy: 1 failed of 1 targets\n10.0.0.5: msiexec exit 1603", $NOW - 100), '10.0.0.5', null, $NOW);
t('target failed => not_installed with detail', $vFail['state'] === 'not_installed' && ($vFail['detail'] ?? '') === 'msiexec exit 1603');
t('target absent from output => not_installed',
    ld_deploy_verdict($jobDone($out5, $NOW - 100), '10.0.0.99', null, $NOW)['state'] === 'not_installed');
t('installed, no finish time => not_installed',
    ld_deploy_verdict(['status' => 'done', 'output' => $out5, 'finished_at' => null], '10.0.0.5', null, $NOW)['state'] === 'not_installed');
t('installed, inside grace => installed_waiting',
    ld_deploy_verdict($jobDone($out5, $NOW - 600), '10.0.0.5', null, $NOW)['state'] === 'installed_waiting');
t('installed at grace boundary => installed_waiting',
    ld_deploy_verdict($jobDone($out5, $NOW - 3600), '10.0.0.5', null, $NOW)['state'] === 'installed_waiting');
t('installed, past grace, no enrollment => never_enrolled',
    ld_deploy_verdict($jobDone($out5, $NOW - 7200), '10.0.0.5', null, $NOW)['state'] === 'never_enrolled');
$vEnr = ld_deploy_verdict($jobDone($out5, $NOW - 500), '10.0.0.5', $NOW - 400, $NOW);
t('enrolled after install => enrolled', $vEnr['state'] === 'enrolled' && ($vEnr['seconds'] ?? null) === 100);
t('stale enrollment (before install) does not count',
    ld_deploy_verdict($jobDone($out5, $NOW - 500), '10.0.0.5', $NOW - 600, $NOW)['state'] === 'installed_waiting');
t('stale enrollment past grace => never_enrolled',
    ld_deploy_verdict($jobDone($out5, $NOW - 7200), '10.0.0.5', $NOW - 8000, $NOW)['state'] === 'never_enrolled');

/* ── Verdict text: a real sentence for every state ─────────────────────────── */
foreach (['queued', 'running', 'not_installed', 'installed_waiting', 'enrolled', 'never_enrolled'] as $st) {
    t("verdict text non-empty for $st", ld_deploy_verdict_text(['state' => $st, 'seconds' => 120]) !== '');
}
t('unknown state => empty text', ld_deploy_verdict_text(['state' => 'bogus']) === '');

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
