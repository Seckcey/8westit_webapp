<?php
/**
 * Phase 1F.2 — Policy authoring validation: portal unit tests. CLI only. FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/policy_admin_test.php
 *
 * Same private-tree pattern as policy_test.php: copies the ACTUAL bootstrap.php + policy.php +
 * policy_admin.php into a temp tree with a throwaway config, requires the COPIES, and exercises
 * ONLY the pure validator — the database is never touched.
 *
 * Load-bearing proofs:
 *   (a) policy_validate_doc() is a strict ALLOWLIST — unknown keys are refused (never dropped),
 *       and the server-only keys (`thresholds`, `patch_settings`) can NEVER be authored here;
 *   (b) every allowlisted key is type- and bounds-checked;
 *   (c) normalization is loss-free for valid docs (dedup only).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p1f2-';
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

if (!@mkdir($root, 0700, true)
    || !@mkdir($root . '/portal/lib', 0700, true)
    || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'policy.php', 'policy_admin.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p1f2_unreachable', 'user' => 'mp_p1f2_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
    'force_https' => false,
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "config write failed\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/bootstrap.php';
require_once $root . '/portal/lib/policy_admin.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── A. Allowlist: unknown + server-only keys are REFUSED ────────────────────────────────── */
t('A: empty doc refused', policy_validate_doc([])['ok'] === false);
t('A: unknown key refused', policy_validate_doc(['surprise' => 1])['ok'] === false);
t('A: thresholds NOT authorable here', policy_validate_doc(['thresholds' => ['cpu' => ['warn' => 90]]])['ok'] === false);
t('A: patch_settings NOT authorable here', policy_validate_doc(['patch_settings' => ['ring' => 'fast']])['ok'] === false);
$r = policy_validate_doc(['allow_remote' => false, 'oops' => 1]);
t('A: a doc with one bad key is refused whole (never silently stripped)', $r['ok'] === false);

/* ── B. Types + bounds per key ───────────────────────────────────────────────────────────── */
t('B: metrics_interval_s in range ok', policy_validate_doc(['metrics_interval_s' => 60])['ok'] === true);
t('B: metrics_interval_s below floor refused', policy_validate_doc(['metrics_interval_s' => 14])['ok'] === false);
t('B: metrics_interval_s above cap refused', policy_validate_doc(['metrics_interval_s' => 3601])['ok'] === false);
t('B: metrics_interval_s string refused', policy_validate_doc(['metrics_interval_s' => '60'])['ok'] === false);
t('B: allow_remote bool ok', policy_validate_doc(['allow_remote' => true])['ok'] === true);
t('B: allow_remote int refused', policy_validate_doc(['allow_remote' => 1])['ok'] === false);
t('B: deny list ok', policy_validate_doc(['deny' => ['cmd', 'powershell']])['ok'] === true);
t('B: deny assoc refused', policy_validate_doc(['deny' => ['a' => 'b']])['ok'] === false);
t('B: deny non-string entry refused', policy_validate_doc(['deny' => [1]])['ok'] === false);
t('B: deny weird name refused', policy_validate_doc(['deny' => ['<script>']])['ok'] === false);
t('B: allowed_tools ok', policy_validate_doc(['allowed_tools' => ['disk_cleanup']])['ok'] === true);
t('B: auto_approve_tiers read+mutate ok', policy_validate_doc(['auto_approve_tiers' => ['read', 'mutate']])['ok'] === true);
t('B: auto_approve_tiers admin refused', policy_validate_doc(['auto_approve_tiers' => ['admin']])['ok'] === false);
t('B: max_blast_radius in range ok', policy_validate_doc(['max_blast_radius' => 5])['ok'] === true);
t('B: max_blast_radius zero refused', policy_validate_doc(['max_blast_radius' => 0])['ok'] === false);
t('B: max_blast_radius over cap refused', policy_validate_doc(['max_blast_radius' => 101])['ok'] === false);

/* ── B4. alert_dependency (Phase 2.3 slice 3): strict shape, one subkey, positive id ─────── */
$r = policy_validate_doc(['alert_dependency' => ['gateway_device' => 12]]);
t('B4: valid gateway_device accepted + normalized', $r['ok'] === true && $r['doc']['alert_dependency'] === ['gateway_device' => 12]);
$r = policy_validate_doc(['alert_dependency' => ['gateway_device' => '12']]);
t('B4: JSON numeric-string id normalizes to int', $r['ok'] === true && $r['doc']['alert_dependency'] === ['gateway_device' => 12]);
t('B4: non-object refused', policy_validate_doc(['alert_dependency' => 12])['ok'] === false);
t('B4: list refused', policy_validate_doc(['alert_dependency' => [12]])['ok'] === false);
t('B4: empty object refused', policy_validate_doc(['alert_dependency' => []])['ok'] === false);
t('B4: unknown subkey refused', policy_validate_doc(['alert_dependency' => ['gateway_device' => 12, 'chain' => true]])['ok'] === false);
t('B4: zero id refused', policy_validate_doc(['alert_dependency' => ['gateway_device' => 0]])['ok'] === false);
t('B4: negative id refused', policy_validate_doc(['alert_dependency' => ['gateway_device' => -1]])['ok'] === false);
t('B4: fractional id refused', policy_validate_doc(['alert_dependency' => ['gateway_device' => 3.5]])['ok'] === false);
t('B4: non-numeric id refused', policy_validate_doc(['alert_dependency' => ['gateway_device' => 'router']])['ok'] === false);

/* ── C. Normalization is loss-free (dedup only) ──────────────────────────────────────────── */
$r = policy_validate_doc(['deny' => ['cmd', 'cmd', 'powershell'], 'allow_remote' => false]);
t('C: valid doc accepted with dedup', $r['ok'] === true && $r['doc']['deny'] === ['cmd', 'powershell']);
t('C: normalized doc keeps every valid key', $r['doc']['allow_remote'] === false && count($r['doc']) === 2);
$full = ['metrics_interval_s' => 120, 'allow_remote' => true, 'allowed_tools' => ['a_b.c-d'],
         'deny' => ['x'], 'auto_approve_tiers' => ['read'], 'max_blast_radius' => 3];
$r = policy_validate_doc($full);
t('C: full valid doc round-trips', $r['ok'] === true && $r['doc'] === $full);

t('B: allowed_tools over the length cap refused', policy_validate_doc(['allowed_tools' => array_map(fn($i) => 't' . $i, range(1, MP_POLICY_MAX_LIST + 1))])['ok'] === false);
t('B: deny AT the length cap accepted', policy_validate_doc(['deny' => array_map(fn($i) => 'd' . $i, range(1, MP_POLICY_MAX_LIST))])['ok'] === true);

/* ── B2. monitor_services (Phase 2.1) — STRICT on the authoring side ─────────────────────── */
$r = policy_validate_doc(['monitor_services' => ['Spooler', '  Print Spooler  ', 'wuauserv']]);
t('B2: valid service list accepted, names trimmed', $r['ok'] === true && $r['doc']['monitor_services'] === ['Spooler', 'Print Spooler', 'wuauserv']);
t('B2: assoc refused', policy_validate_doc(['monitor_services' => ['a' => 'b']])['ok'] === false);
t('B2: non-string entry refused', policy_validate_doc(['monitor_services' => [42]])['ok'] === false);
t('B2: disallowed characters refused outright (authoring is strict, serving is tolerant)',
    policy_validate_doc(['monitor_services' => ['Bad|Name']])['ok'] === false);
t('B2: empty name refused', policy_validate_doc(['monitor_services' => ['   ']])['ok'] === false);
t('B2: over the 32-service cap refused',
    policy_validate_doc(['monitor_services' => array_map(fn($i) => 'Svc' . $i, range(1, 33))])['ok'] === false);
t('B2: duplicates dedup', policy_validate_doc(['monitor_services' => ['Spooler', 'Spooler']])['doc']['monitor_services'] === ['Spooler']);

/* ── B3. mp_monitor_services_sanitize (policy.php) — TOLERANT on the serve side ──────────── */
t('B3: non-array serves as empty (monitor nothing, never an error)', mp_monitor_services_sanitize('Spooler') === [] && mp_monitor_services_sanitize(null) === []);
t('B3: invalid entries are dropped, valid survive',
    mp_monitor_services_sanitize([42, '  Spooler  ', 'Bad|Name<>', '   ']) === ['Spooler', 'BadName']);
t('B3: duplicates collapse case-insensitively', mp_monitor_services_sanitize(['Spooler', 'spooler']) === ['Spooler']);
t('B3: capped at 32', count(mp_monitor_services_sanitize(array_map(fn($i) => 'Svc' . $i, range(1, 40)))) === 32);
t('B3: names capped at 64 chars', strlen(mp_monitor_services_sanitize([str_repeat('a', 100)])[0]) === 64);

/* ── B5. Smarter Alerts v1 process and Event Log policy ─────────────────────────────────── */
$r = policy_validate_doc(['monitor_processes' => ['AcmeAgent.exe', 'Worker Host']]);
t('B5: process names accepted and .exe canonicalized', $r['ok'] === true && $r['doc']['monitor_processes'] === ['AcmeAgent', 'Worker Host']);
t('B5: malformed process list refused', policy_validate_doc(['monitor_processes' => 'AcmeAgent.exe'])['ok'] === false);
t('B5: invalid process punctuation refused by authoring', policy_validate_doc(['monitor_processes' => ['Bad|Name']])['ok'] === false);
t('B5: process list capped at 32', policy_validate_doc(['monitor_processes' => array_map(fn($i) => 'Proc'.$i, range(1, 33))])['ok'] === false);
t('B5: process serving is tolerant and case-insensitively deduped', mp_monitor_processes_sanitize(['Acme.exe','acme','Bad|Name']) === ['Acme','BadName']);
$r = policy_validate_doc(['monitor_event_logs' => ['enabled' => true, 'interval_minutes' => 5]]);
t('B5: Event Log policy accepts enabled + bounded cadence', $r['ok'] === true && $r['doc']['monitor_event_logs']['interval_minutes'] === 5);
t('B5: Event Log policy refuses unknown controls', policy_validate_doc(['monitor_event_logs' => ['enabled' => true, 'logs' => ['Security']]])['ok'] === false);
t('B5: Event Log policy refuses non-bool enabled', policy_validate_doc(['monitor_event_logs' => ['enabled' => 1]])['ok'] === false);
t('B5: Event Log serving is enabled by default', mp_monitor_event_logs_sanitize(null) === ['enabled'=>true,'interval_minutes'=>5,'logs'=>['System','Application']]);
t('B5: explicit Event Log off survives serving', mp_monitor_event_logs_sanitize(['enabled'=>false])['enabled'] === false);

/* ── D. Scope + authorable-key helper surface ────────────────────────────────────────────── */
t('D: scope types mirror the assignments ENUM',
    policy_admin_scope_types() === ['global', 'client', 'site', 'group', 'device']);
// The read-modify-write on the shared policies table depends on this list matching the validator:
// every authorable key must validate, and no server-only key may appear in it.
$authorable = policy_admin_authorable_keys();
t('D: authorable keys exclude the server-only keys (RMW preserves those)',
    !in_array('thresholds', $authorable, true) && !in_array('patch_settings', $authorable, true));
$eachValidates = true;
foreach ($authorable as $k) {
    // a representative valid value per key
    $sample = ['metrics_interval_s' => 60, 'allow_remote' => true, 'allowed_tools' => ['x'],
               'deny' => ['x'], 'auto_approve_tiers' => ['read'], 'max_blast_radius' => 1,
               'monitor_services' => ['Spooler'],
               'monitor_processes' => ['AcmeAgent.exe'],
               'monitor_event_logs' => ['enabled' => true, 'interval_minutes' => 5],
               'alert_dependency' => ['gateway_device' => 5],
               'sensor_av_posture' => ['enabled' => true, 'interval_minutes' => 15],
               'sensor_rw_canary' => ['enabled' => true, 'interval_minutes' => 5],
               'sensor_usb_storage' => ['enabled' => true, 'interval_minutes' => 15]][$k] ?? null;
    if ($sample === null || policy_validate_doc([$k => $sample])['ok'] !== true) $eachValidates = false;
}
t('D: every authorable key is accepted by the validator (list ⇄ validator lockstep)', $eachValidates);

echo "\n";
if ($FAIL > 0) { echo "PHASE 1F.2 POLICY-ADMIN TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 1F.2 POLICY-ADMIN TESTS PASSED: all $PASS checks passed.\n";
exit(0);
