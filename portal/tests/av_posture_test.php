<?php
declare(strict_types=1);
/**
 * PHASE 6.1a — AV/EDR POSTURE SENSOR — hermetic pure suite (DB-free). CLI only.
 *
 *   php portal/tests/av_posture_test.php
 *
 * Same private-tree pattern as policy_admin_test.php: copies the ACTUAL bootstrap.php + policy.php
 * + policy_admin.php + alerts.php into a temp tree with a throwaway config, requires the COPIES,
 * and exercises ONLY the pure seams — the database is never touched. capabilities.php is required
 * directly (it is pure by construction and its own suite does the same).
 *
 * Load-bearing proofs:
 *   (a) the SERVE side is TOLERANT: malformed/absent/disabled => [] => the heartbeat omits the
 *       directive entirely (DEFAULT-OFF by omission — byte-identical agent behavior);
 *   (b) the AUTHORING side is STRICT: unknown sub-keys and out-of-range values are refused;
 *   (c) the two default alert rules ship with the documented shapes, and instance-labeled samples
 *       resolve through the standard engine;
 *   (d) the capability registry row records the 1.10.0 minimum (Windows only);
 *   (e) the sensor key is AGENT-FACING: it changes the agent etag (never stripped like
 *       thresholds/patch_settings/alert_dependency are).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p61a-';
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
foreach (['bootstrap.php', 'tenancy.php', 'policy.php', 'policy_admin.php', 'alerts.php', 'alert_rule_keys.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p61a_unreachable', 'user' => 'mp_p61a_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
    'force_https' => false,
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "config write failed\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/bootstrap.php';
require_once $root . '/portal/lib/policy_admin.php';   // pulls policy.php
require_once $root . '/portal/lib/alerts.php';         // svc_notify.php absent in the fixture => no-op
require_once $portalDir . '/lib/capabilities.php';     // pure by construction

$pass = 0; $fail = 0;
function check(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}

/* ── A. serve side TOLERANT (mp_sensor_av_posture_sanitize) ─────────────────────────── */
check(mp_sensor_av_posture_sanitize(null) === [], 'A1 absent value => [] (directive omitted)');
check(mp_sensor_av_posture_sanitize('enabled') === [], 'A2 non-array => [] (never served)');
check(mp_sensor_av_posture_sanitize(['enabled' => false]) === [], 'A3 disabled => [] (DEFAULT-OFF by omission)');
check(mp_sensor_av_posture_sanitize([]) === [], 'A4 empty doc => [] (nothing was authored)');
check(mp_sensor_av_posture_sanitize(['enabled' => true]) === ['enabled' => true, 'interval_minutes' => 15],
      'A5 enabled with no interval defaults to 15 minutes');
check(mp_sensor_av_posture_sanitize(['enabled' => true, 'interval_minutes' => 3])['interval_minutes'] === 5,
      'A6 interval below the floor clamps to 5');
check(mp_sensor_av_posture_sanitize(['enabled' => true, 'interval_minutes' => 5000])['interval_minutes'] === 1440,
      'A7 interval above the ceiling clamps to 1440');
check(mp_sensor_av_posture_sanitize(['enabled' => true, 'interval_minutes' => '30'])['interval_minutes'] === 30,
      'A8 a numeric-string interval is tolerated serve-side');
check(mp_sensor_av_posture_sanitize(['enabled' => true, 'interval_minutes' => 'abc'])['interval_minutes'] === 15,
      'A9 a garbage interval falls back to 15 (never served raw)');
$extra = mp_sensor_av_posture_sanitize(['enabled' => true, 'interval_minutes' => 20, 'evil' => 'x']);
check($extra === ['enabled' => true, 'interval_minutes' => 20],
      'A10 unknown sub-keys are dropped serve-side (exact two-key directive)');

/* ── B. authoring side STRICT (policy_validate_doc) ─────────────────────────────────── */
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => true, 'interval_minutes' => 20]]);
check($v['ok'] && $v['doc']['sensor_av_posture'] === ['enabled' => true, 'interval_minutes' => 20],
      'B1 a valid sensor doc validates and normalizes loss-free');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => true]]);
check($v['ok'] && $v['doc']['sensor_av_posture'] === ['enabled' => true, 'interval_minutes' => 15],
      'B2 interval_minutes may be omitted (defaults to 15)');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => false]]);
check($v['ok'] && $v['doc']['sensor_av_posture']['enabled'] === false,
      'B3 authoring an explicit OFF is legitimate (serve side then omits the directive)');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled', 'interval_minutes']]);
check(!$v['ok'], 'B4 a list (non-object) value is refused');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => true, 'aggressive' => true]]);
check(!$v['ok'] && strpos($v['error'], 'aggressive') !== false,
      'B5 an unknown sub-key is refused and NAMED (the admin sees the mistake)');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => 'yes']]);
check(!$v['ok'], 'B6 a non-boolean enabled is refused');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => true, 'interval_minutes' => 3]]);
check(!$v['ok'], 'B7 an interval below 5 is refused (strict — no silent clamp while authoring)');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => true, 'interval_minutes' => 5000]]);
check(!$v['ok'], 'B8 an interval above 1440 is refused');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => true, 'interval_minutes' => 'abc']]);
check(!$v['ok'], 'B9 a non-integer interval is refused');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => true], 'thresholds' => ['cpu' => ['critical' => 50]]]);
check(!$v['ok'], 'B10 thresholds can NEVER be smuggled through this page (allowlist holds)');
$v = policy_validate_doc(['sensor_av_posture' => ['enabled' => true], 'monitor_services' => ['Spooler']]);
check($v['ok'] && count($v['doc']) === 2, 'B11 the sensor composes with other authorable keys in one doc');

/* ── C. allowlist lockstep ──────────────────────────────────────────────────────────── */
check(in_array('sensor_av_posture', policy_admin_authorable_keys(), true),
      'C1 sensor_av_posture is in the authorable-keys list (lockstep with the validator)');

/* ── D. default alert rules + labels ────────────────────────────────────────────────── */
$defs = alert_default_thresholds();
check(($defs['av_rtp_enabled'] ?? null) === ['op' => 'lt', 'critical' => 1, 'for_min' => 5],
      'D1 the RTP default rule ships exactly as specced (lt / critical 1 / 5 min)');
check(($defs['av_signature_age_days'] ?? null) === ['op' => 'gt', 'warning' => 7, 'critical' => 14, 'for_min' => 360],
      'D2 the signature-age default rule ships exactly as specced (gt / 7 warn / 14 crit / 6h)');
$rule = alert_lookup_rule([], 'av_rtp_enabled', 'Microsoft Defender Antivirus');
check($rule !== null && $rule['op'] === 'lt' && $rule['critical'] === 1.0,
      'D3 an instance-labeled av sample resolves through the standard engine (bare-key fallback)');
check(!isset($defs['av_tamper_protected']),
      'D4 tamper state ships NO default rule (reported, not paged — the founder can add one)');
check(alert_metric_label('av_rtp_enabled', 'Microsoft Defender Antivirus') === 'AV real-time protection Microsoft Defender Antivirus',
      'D5 the alert label carries the product identity (instance) for humans');
check(alert_metric_unit('av_signature_age_days') === ' days'
      && strpos(alert_message('av_signature_age_days', 'Microsoft Defender Antivirus', 9.0, 7.0, 'gt'), '9 days') !== false,
      'D6 signature age renders in days in the alert message');

/* ── E. capability registry row ─────────────────────────────────────────────────────── */
$reg = mp_capabilities_registry();
check(isset($reg['sensor_av_posture'])
      && $reg['sensor_av_posture']['platforms'] === ['windows']
      && $reg['sensor_av_posture']['min_version'] === '1.10.0',
      'E1 the 6.1a sensor row records its 1.10.0 minimum, Windows-only');

/* ── F. the key is AGENT-FACING (etag behavior) ─────────────────────────────────────── */
check(policy_agent_etag(['sensor_av_posture' => ['enabled' => true, 'interval_minutes' => 15]]) !== policy_agent_etag([]),
      'F1 enabling the sensor changes the agent etag (the device re-pulls within one cycle)');
check(policy_agent_etag(['thresholds' => ['cpu' => ['critical' => 1]]]) === policy_agent_etag([])
      && policy_agent_etag(['alert_dependency' => ['gateway_device' => 7]]) === policy_agent_etag([]),
      'F2 the server-only strip list is unchanged (thresholds/alert_dependency still etag-inert)');

/* ── result ─────────────────────────────────────────────────────────────────────────── */
echo "\n" . ($fail === 0 ? 'PHASE 6.1A AV POSTURE TESTS PASSED' : 'PHASE 6.1A AV POSTURE TESTS FAILED') . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
