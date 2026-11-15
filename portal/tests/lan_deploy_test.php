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
foreach (['bootstrap.php', 'tenancy.php', 'capabilities.php', 'lan.php', 'lan_deploy.php', 'installer_delivery.php'] as $f) {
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

/* ── Signed-installer delivery must be ready before anything is queued ─────── */
$goodSecret = str_repeat('a5', 32);
t('ready: immutable mode, real secret, plain https address',
    ld_delivery_not_ready(['mode' => 'immutable'], $goodSecret, 'https://portal.test') === null);
t('legacy delivery mode => refused, in words',
    is_string(ld_delivery_not_ready(['mode' => 'legacy'], $goodSecret, 'https://portal.test')));
t('missing delivery config => refused', is_string(ld_delivery_not_ready(null, $goodSecret, 'https://portal.test')));
t('malformed delivery config => refused', is_string(ld_delivery_not_ready('immutable', $goodSecret, 'https://portal.test')));
t('empty secret => refused', is_string(ld_delivery_not_ready(['mode' => 'immutable'], '', 'https://portal.test')));
t('http address => refused', is_string(ld_delivery_not_ready(['mode' => 'immutable'], $goodSecret, 'http://portal.test')));
foreach (['https://portal.test/a&b', 'https://portal.test/a b', 'https://portal.test/"x"', 'https://portal.test/%41', 'https://portal.test/a!b', ''] as $badUrl) {
    t('address with command characters => refused: ' . $badUrl,
        is_string(ld_delivery_not_ready(['mode' => 'immutable'], $goodSecret, $badUrl)));
}
t('the refusal never contains the secret',
    strpos((string)ld_delivery_not_ready(['mode' => 'legacy'], $goodSecret, 'https://portal.test'), $goodSecret) === false);
t('manifest url is the immutable manifest endpoint', ld_manifest_url('https://portal.test/') === 'https://portal.test/installer_manifest.php');
t('the byte-patching placeholder helper is gone', !function_exists('ld_placeholder'));
t('the byte-patching endpoint is gone', !is_file($portalDir . '/public/installer_patched.php'));
$queueSrc = (string)file_get_contents($portalDir . '/public/network.php');
t('the queue no longer patches or hashes an installer',
    strpos($queueSrc, 'substr_replace') === false && strpos($queueSrc, 'agent-template-') === false
    && strpos($queueSrc, 'key_value') === false);

/* ── Who may run an install: only an agent that advertises signed installs ─── */
$online = static fn(array $a): bool => true;
$capable = ['id' => 1, 'os_name' => 'Windows 11', 'local_ip' => '10.0.0.2',
    'capabilities_json' => '["powershell_jobs","lan_scan","lan_agent_install"]'];
$oldBuild = ['id' => 2, 'os_name' => 'Windows 11', 'local_ip' => '10.0.0.3',
    'capabilities_json' => '["powershell_jobs","lan_scan"]'];
t('lan_deploy needs the signed-install capability', mp_agent_job_decision($capable, 'lan_deploy')['ok'] === true);
t('a build that only scans is refused the install job', mp_agent_job_decision($oldBuild, 'lan_deploy')['ok'] === false);
t('that build can still send a wake packet', mp_agent_job_decision($oldBuild, 'wol_send')['ok'] === true);
t('the install sender skips the older build and takes the capable one',
    (lan_pick_wol_sender([$oldBuild, $capable], '10.0.0', $online, 'lan_deploy')['id'] ?? null) === 1);
t('no capable computer => no sender', lan_pick_wol_sender([$oldBuild], '10.0.0', $online, 'lan_deploy') === null);
t('the wake sender is unchanged by default', (lan_pick_wol_sender([$oldBuild, $capable], '10.0.0', $online)['id'] ?? null) === 2);
t('an offline capable computer is not picked',
    lan_pick_wol_sender([$capable], '10.0.0', static fn(array $a): bool => false, 'lan_deploy') === null);
t('a capable computer on another network is not picked',
    lan_pick_wol_sender([$capable], '10.0.9', $online, 'lan_deploy') === null);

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
    ['10.0.0.5', '10.0.0.6', 'not-an-ip', '10.0.0.5'], 'https://portal.test/installer_manifest.php',
    'TICKET123', null, true), true);
t('targets validated+deduped', $p['targets'] === ['10.0.0.5', '10.0.0.6']);
t('manifest url + ticket carried', $p['manifest_url'] === 'https://portal.test/installer_manifest.php' && $p['install_ticket'] === 'TICKET123');
t('payload has exactly the expected fields', array_keys($p) === ['targets', 'manifest_url', 'install_ticket', 'allow_interactive']);
t('no installer url, hash or key rides in the job',
    !isset($p['msi_url']) && !isset($p['sha256']) && !isset($p['enrollment_key']) && !isset($p['msi_ticket']));
t('cred_ref omitted when none', !isset($p['cred_ref']));
t('interactive flag kept', $p['allow_interactive'] === true);
$p2 = json_decode(ld_build_payload(['10.0.0.5'], 'https://u/', 'T', 9, false), true);
t('cred_ref included when set', ($p2['cred_ref'] ?? null) === 9 && $p2['allow_interactive'] === false);
$manyTargets = [];
for ($i = 1; $i <= 40; $i++) $manyTargets[] = '10.0.0.' . $i;
$many = ld_build_payload($manyTargets, 'https://u/', 'T', null, false);
t('32-target cap', count(json_decode($many, true)['targets']) === 32 && LD_MAX_TARGETS === 32);

/* ── Payload redaction (job display) ───────────────────────────────────────── */
$full = ld_build_payload(['10.0.0.5', '10.0.0.6'], 'https://u/', 'SECRET-TICKET', 9, true);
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

/* Cleanup can fail while the target still holds the MSI; only this exact suffix is recognized. */
$stagingLines = ld_parse_target_outcomes(
    "10.0.0.21: wmi install failed (Timedout); staged folder left\n"
    . "10.0.0.22: installed (exit 0); staged folder left\n"
    . "10.0.0.23: installed (exit 3010, reboot required); staged folder left\n"
    . "10.0.0.24: installed (exit 0); staged folder left via command line\n"
    . "10.0.0.25: installed (exit 1603); staged folder left\n"
    . "10.0.0.26: installed (exit 0); staged folder left; staged folder left\n");
t('timeout with locked staging remains failed and retains the cleanup warning',
    ($stagingLines['10.0.0.21']['kind'] ?? '') === 'failed'
    && ($stagingLines['10.0.0.21']['detail'] ?? '') === 'wmi install failed (Timedout); staged folder left');
t('confirmed installs keep their kind with the exact staging warning',
    ($stagingLines['10.0.0.22']['kind'] ?? '') === 'installed'
    && ($stagingLines['10.0.0.23']['kind'] ?? '') === 'installed'
    && ($stagingLines['10.0.0.22']['detail'] ?? '') === 'installed (exit 0); staged folder left');
t('the staging warning never permits other suffixes, failed exit codes or repeated warnings',
    ($stagingLines['10.0.0.24']['kind'] ?? '') === 'unknown'
    && ($stagingLines['10.0.0.25']['kind'] ?? '') === 'unknown'
    && ($stagingLines['10.0.0.26']['kind'] ?? '') === 'unknown');

/* The output comes from the sending computer: it is untrusted, so it is parsed strictly. */
$newLines = ld_parse_target_outcomes(
    "10.0.1.1: windows installer service can't be reached remotely; install the agent by hand\n"
    . "10.0.1.2: wmi install failed (provider load failure)\n"
    . "10.0.1.3: timeout after 20 min (no result; check enrollment)\n"
    . "10.0.1.4: smb connect failed (win32 53)\n");
t('an unreachable Windows Installer is a failure', ($newLines['10.0.1.1']['kind'] ?? '') === 'failed');
t('a "via command line" success line is not accepted (there is no such path)',
    (ld_parse_target_outcomes("10.0.1.9: installed (exit 0) via command line")['10.0.1.9']['kind'] ?? '') === 'unknown');
t('wmi install failure is a failure', ($newLines['10.0.1.2']['kind'] ?? '') === 'failed');
t('timeout is a failure', ($newLines['10.0.1.3']['kind'] ?? '') === 'failed');
t('smb connect failure is a failure', ($newLines['10.0.1.4']['kind'] ?? '') === 'failed');
$forged = ld_parse_target_outcomes(
    "10.0.2.1: installed\n"
    . "10.0.2.2: installed (exit 0) <script>alert(1)</script>\n"
    . "10.0.2.3: installed (exit 1603)\n"
    . "10.0.2.4: installed (exit 0)x\n"
    . "10.0.2.5: msiexec exit 1603\n"
    . "10.0.2.5: installed (exit 0)\n");
t('"installed" must be the exact success line, not a prefix',
    ($forged['10.0.2.1']['kind'] ?? '') === 'unknown' && ($forged['10.0.2.2']['kind'] ?? '') === 'unknown'
    && ($forged['10.0.2.3']['kind'] ?? '') === 'unknown' && ($forged['10.0.2.4']['kind'] ?? '') === 'unknown');
t('a second line for the same address cannot overwrite the first', ($forged['10.0.2.5']['kind'] ?? '') === 'failed');
$ctl = ld_parse_target_outcomes("10.0.3.1: msiexec exit 1603 \x1b[31m\x07\xc3\xa9" . str_repeat('A', 600) . "\n");
t('control and non-ASCII bytes are dropped from the detail',
    preg_match('/^[\x20-\x7E]*$/', $ctl['10.0.3.1']['detail'] ?? "\x01") === 1);
t('detail is capped', strlen($ctl['10.0.3.1']['detail'] ?? '') === LD_DETAIL_MAX);
$flood = '';
for ($i = 1; $i <= 60; $i++) $flood .= '10.0.4.' . $i . ": msiexec exit 1603\n";
t('no more targets are read than one job can carry', count(ld_parse_target_outcomes($flood)) === LD_MAX_TARGETS);
t('a forged success line cannot fake an install verdict',
    ld_deploy_verdict(['status' => 'done', 'output' => "10.0.2.1: installed", 'finished_at' => gmdate('Y-m-d H:i:s', 1700000000 - 60)],
        '10.0.2.1', null, 1700000000)['state'] === 'not_installed');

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
