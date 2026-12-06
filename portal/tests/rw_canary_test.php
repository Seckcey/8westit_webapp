<?php
declare(strict_types=1);
/**
 * PHASE 6.1b — RANSOMWARE CANARY + WRITE-VELOCITY — hermetic pure suite (DB-free). CLI only.
 *
 *   php portal/tests/rw_canary_test.php
 *
 * Same private-tree pattern as av_posture_test.php: copies the ACTUAL bootstrap.php + policy.php
 * + policy_admin.php + alerts.php into a temp tree with a throwaway config, requires the COPIES,
 * and exercises ONLY the pure seams — the database is never touched. capabilities.php is required
 * directly (it is pure by construction and its own suite does the same).
 *
 * Load-bearing proofs:
 *   (a) the SERVE side is TOLERANT: malformed/absent/disabled => [] => the heartbeat omits the
 *       directive entirely (DEFAULT-OFF by omission — byte-identical agent behavior);
 *   (b) the AUTHORING side is STRICT: unknown sub-keys and out-of-range values are refused;
 *   (c) the two default alert rules ship EXACTLY as ruled (D2/D4, founder 2026-08-02): the canary
 *       trip is the platform's one zero-sustain rule (gte 1, for_min 0) and velocity is
 *       critical-ONLY at gte 200 for 2 min — no warning tier, ever;
 *   (d) the capability registry row exists Windows-only with NO minimum yet (recorded at b2 ship);
 *   (e) the sensor key is AGENT-FACING: it changes the agent etag (never stripped like
 *       thresholds/patch_settings/alert_dependency are).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p61b-';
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
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p61b_unreachable', 'user' => 'mp_p61b_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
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

/* ── A. serve side TOLERANT (mp_sensor_rw_canary_sanitize) ──────────────────────────── */
check(mp_sensor_rw_canary_sanitize(null) === [], 'A1 absent value => [] (directive omitted)');
check(mp_sensor_rw_canary_sanitize('enabled') === [], 'A2 non-array => [] (never served)');
check(mp_sensor_rw_canary_sanitize(['enabled' => false]) === [], 'A3 disabled => [] (DEFAULT-OFF by omission)');
check(mp_sensor_rw_canary_sanitize([]) === [], 'A4 empty doc => [] (nothing was authored)');
check(mp_sensor_rw_canary_sanitize(['enabled' => true]) === ['enabled' => true, 'interval_minutes' => 5],
      'A5 enabled with no interval defaults to 5 minutes (the trip promise: inside one interval)');
check(mp_sensor_rw_canary_sanitize(['enabled' => true, 'interval_minutes' => 0])['interval_minutes'] === 1,
      'A6 interval below the floor clamps to 1');
check(mp_sensor_rw_canary_sanitize(['enabled' => true, 'interval_minutes' => 500])['interval_minutes'] === 60,
      'A7 interval above the ceiling clamps to 60 (the canary cadence band sits below the AV sensor\'s)');
check(mp_sensor_rw_canary_sanitize(['enabled' => true, 'interval_minutes' => '10'])['interval_minutes'] === 10,
      'A8 a numeric-string interval is tolerated serve-side');
check(mp_sensor_rw_canary_sanitize(['enabled' => true, 'interval_minutes' => 'abc'])['interval_minutes'] === 5,
      'A9 a garbage interval falls back to 5 (never served raw)');
$extra = mp_sensor_rw_canary_sanitize(['enabled' => true, 'interval_minutes' => 10, 'kill_process' => true]);
check($extra === ['enabled' => true, 'interval_minutes' => 10],
      'A10 unknown sub-keys are dropped serve-side (a response action can never ride the directive)');

/* ── B. authoring side STRICT (policy_validate_doc) ─────────────────────────────────── */
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => true, 'interval_minutes' => 10]]);
check($v['ok'] && $v['doc']['sensor_rw_canary'] === ['enabled' => true, 'interval_minutes' => 10],
      'B1 a valid sensor doc validates and normalizes loss-free');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => true]]);
check($v['ok'] && $v['doc']['sensor_rw_canary'] === ['enabled' => true, 'interval_minutes' => 5],
      'B2 interval_minutes may be omitted (defaults to 5)');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => false]]);
check($v['ok'] && $v['doc']['sensor_rw_canary']['enabled'] === false,
      'B3 authoring an explicit OFF is legitimate (serve side then omits the directive)');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled', 'interval_minutes']]);
check(!$v['ok'], 'B4 a list (non-object) value is refused');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => true, 'isolate_on_trip' => true]]);
check(!$v['ok'] && strpos($v['error'], 'isolate_on_trip') !== false,
      'B5 an unknown sub-key is refused and NAMED (no response action is authorable, ever)');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => 'yes']]);
check(!$v['ok'], 'B6 a non-boolean enabled is refused');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => true, 'interval_minutes' => 0]]);
check(!$v['ok'], 'B7 an interval below 1 is refused (strict — no silent clamp while authoring)');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => true, 'interval_minutes' => 500]]);
check(!$v['ok'], 'B8 an interval above 60 is refused');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => true, 'interval_minutes' => 'abc']]);
check(!$v['ok'], 'B9 a non-integer interval is refused');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => true], 'thresholds' => ['cpu' => ['critical' => 50]]]);
check(!$v['ok'], 'B10 thresholds can NEVER be smuggled through this page (allowlist holds)');
$v = policy_validate_doc(['sensor_rw_canary' => ['enabled' => true], 'sensor_av_posture' => ['enabled' => true]]);
check($v['ok'] && count($v['doc']) === 2, 'B11 the two 6.1 sensors compose in one doc');

/* ── C. allowlist lockstep ──────────────────────────────────────────────────────────── */
check(in_array('sensor_rw_canary', policy_admin_authorable_keys(), true),
      'C1 sensor_rw_canary is in the authorable-keys list (lockstep with the validator)');

/* ── D. default alert rules + labels (D2/D4 as ruled) ───────────────────────────────── */
$defs = alert_default_thresholds();
check(($defs['rw_canary_tripped'] ?? null) === ['op' => 'gte', 'critical' => 1, 'for_min' => 0],
      'D1 the canary-trip rule is the platform\'s ONE zero-sustain rule (gte 1, for_min 0)');
check(($defs['rw_write_velocity'] ?? null) === ['op' => 'gte', 'critical' => 200, 'for_min' => 2],
      'D2 the velocity rule ships exactly as ruled (gte 200 sustained 2 min)');
check(!isset($defs['rw_write_velocity']['warning']),
      'D3 velocity has NO warning tier (critical-only — a noisy gauge never occupies the warning band)');
$zeroSustain = 0;
foreach ($defs as $mk => $r) { if (($r['for_min'] ?? null) === 0 && strpos($mk, 'rw_') === 0) $zeroSustain++; }
check($zeroSustain === 1, 'D4 exactly one rw_ rule is zero-sustain (the trip; velocity always sustains)');
$rule = alert_lookup_rule([], 'rw_canary_tripped', 'C:');
check($rule !== null && $rule['op'] === 'gte' && $rule['critical'] === 1.0 && $rule['for_min'] === 0,
      'D5 a volume-instanced trip sample resolves through the standard engine (bare-key fallback)');
check(alert_metric_label('rw_canary_tripped', 'C:') === 'Ransomware canary C:'
      && alert_metric_label('rw_write_velocity', 'C:') === 'File-write velocity C:',
      'D6 alert labels carry the volume instance for humans (never a file path)');
check(alert_metric_unit('rw_write_velocity') === ' writes/min'
      && alert_metric_unit('rw_canary_tripped') === '',
      'D7 velocity renders in writes/min; the trip is unitless (1 = tripped)');
check(($defs['rw_watch_overflow'] ?? null) === ['op' => 'gte', 'critical' => 1, 'for_min' => 2],
      'D8 the b4 overflow rule ships critical-only, velocity-shaped sustain (never zero-sustain — D4 keeps ONE)');
check(!isset($defs['rw_canary_count']),
      'D9 the coverage gauge has NO default alert rule (informational telemetry, stays out of the Westy vocabulary)');
check(alert_metric_label('rw_watch_overflow', 'C:') === 'File-activity overflow C:'
      && alert_metric_label('rw_canary_count', 'C:') === 'Ransomware canaries C:',
      'D10 the two b4 metrics carry human labels (volume instance, never a path)');
check(($defs['agent_update_stalled'] ?? null) === ['op' => 'gte', 'warning' => 1, 'for_min' => 0],
      'D11 (F6) a stalled agent update warns — the agent already served the 30-min grace, so no second sustain');
check(!isset($defs['agent_update_stalled']['critical']),
      'D12 (F6) a stalled update is a WARNING, never critical — it is an operational failure, not a security event');
check(alert_metric_label('agent_update_stalled', '') === 'Agent update stalled',
      'D13 (F6) the stall carries a human label and no instance (a per-device fact)');

/* ── E. capability registry row ─────────────────────────────────────────────────────── */
$reg = mp_capabilities_registry();
check(isset($reg['sensor_rw_canary'])
      && $reg['sensor_rw_canary']['platforms'] === ['windows']
      && $reg['sensor_rw_canary']['min_version'] === '1.12.0',
      'E1 the 6.1b sensor row records its 1.12.0 minimum, Windows-only (pin moved null -> 1.12.0 at b2 ship)');

/* ── F. the key is AGENT-FACING (etag behavior) ─────────────────────────────────────── */
check(policy_agent_etag(['sensor_rw_canary' => ['enabled' => true, 'interval_minutes' => 5]]) !== policy_agent_etag([]),
      'F1 enabling the sensor changes the agent etag (the device re-pulls within one cycle)');
check(policy_agent_etag(['thresholds' => ['cpu' => ['critical' => 1]]]) === policy_agent_etag([])
      && policy_agent_etag(['alert_dependency' => ['gateway_device' => 7]]) === policy_agent_etag([]),
      'F2 the server-only strip list is unchanged (thresholds/alert_dependency still etag-inert)');

/* ── result ─────────────────────────────────────────────────────────────────────────── */
echo "\n" . ($fail === 0 ? 'PHASE 6.1B RW CANARY TESTS PASSED' : 'PHASE 6.1B RW CANARY TESTS FAILED') . " ($pass pass, $fail fail)\n";
exit($fail === 0 ? 0 : 1);
