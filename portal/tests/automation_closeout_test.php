<?php
/**
 * Phase 4A.6 — Automation Review Closeout: portal unit tests. CLI only. FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/automation_closeout_test.php
 *
 * It builds a unique private tree beneath the OS temp dir, copies the ACTUAL current automation_closeout.php
 * and its dependency script_audit.php into it, and requires the COPY. Both are standalone PURE libraries
 * (no db()/cfg()/network/fs), so a clean pass is itself evidence the snapshots never reach a database. The
 * tree is torn down on shutdown. It never touches the checkout's real portal/config/config.php.
 *
 * The load-bearing proofs: (a) job evidence is honest — success is reported ONLY for status 'done', and a
 * missing/absent job is never a success; (b) no playbook body / secret sentinel leaks into either snapshot.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a6-';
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

if (!@mkdir($root, 0700, true) || !@mkdir($root . '/portal/lib', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['script_audit.php', 'automation_closeout.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
require_once $root . '/portal/lib/automation_closeout.php';   // the COPY (which requires the copied script_audit.php)

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$SENTINEL = 'FAKE_SECRET_MUST_NOT_LEAK';

/* ═══════════════════ PART A — Self-healing playbook review ═══════════════════ */

$playbooks = [
    // destructive (Remove-Item) + carries a sentinel on a matching line → high impact, must not leak.
    ['key' => 'clear_temp', 'name' => 'Clear temporary files', 'language' => 'powershell',
     'desc' => 'Deletes temp to reclaim disk.', 'body' => "Remove-Item -Recurse -Force C:\\Temp # $SENTINEL"],
    // benign (no catalogue signal) → low impact.
    ['key' => 'flush_dns', 'name' => 'Flush DNS cache', 'language' => 'powershell',
     'desc' => 'Clears the DNS resolver cache.', 'body' => "Clear-DnsClientCache $SENTINEL"],
];
$scripts = [
    ['id' => 5, 'name' => 'Clear temporary files'],   // library copy of clear_temp (matched by name)
    ['id' => 6, 'name' => 'Unrelated script'],
];
$schedules   = [['id' => 30, 'script_id' => 5, 'is_enabled' => 1, 'name' => 'Nightly cleanup']]; // enables clear_temp
$automations = [['id' => 40, 'script_id' => 6, 'is_enabled' => 0, 'name' => 'Off rule']];

$pb = playbook_review_snapshot($playbooks, $scripts, $schedules, $automations);
$pbByKey = [];
foreach ($pb['playbooks'] as $r) { $pbByKey[$r['key']] = $r; }

t('A: production_ready false', $pb['production_ready'] === false);
t('A: totals.playbooks = 2', $pb['totals']['playbooks'] === 2);
$ct = $pbByKey['clear_temp']; $fd = $pbByKey['flush_dns'];
t('A: clear_temp has a destructive signal', in_array('Destructive file operations', $ct['signals'], true));
t('A: clear_temp impact high', $ct['impact'] === 'high');
t('A: clear_temp is in the library (matched by name)', $ct['in_library'] === true && $ct['library_script'] === 'Clear temporary files');
t('A: clear_temp reachable by an enabled schedule', $ct['reachable_enabled'] === true);
t('A: clear_temp carries a high-impact review finding', (static function () use ($ct): bool {
    foreach ($ct['findings'] as $f) { if (stripos($f, 'high operational impact') !== false) return true; }
    return false;
})());
t('A: flush_dns has no signals + low impact', $fd['signals'] === [] && $fd['impact'] === 'low');
t('A: flush_dns not in the library', $fd['in_library'] === false && $fd['reachable_enabled'] === false);
$pbBlob = json_encode($pb);
t('A: SAFETY — no playbook body / sentinel leaks into the snapshot', strpos($pbBlob, $SENTINEL) === false);
t('A: no hostile "body" key leaks', strpos($pbBlob, '"body"') === false);

/* ═══════════════════ PART B — Activity history verification ═══════════════════ */

// Exhaustive job-evidence coverage (job_status is what automation_recent_runs() returns from the LEFT JOIN).
$runs = [
    ['created_at' => '2026-07-17 01:00:00', 'automation_name' => 'A', 'device' => 'PC1', 'rule_key' => 'disk', 'severity' => 'critical', 'alert_id' => 1, 'job_id' => 101, 'job_status' => 'done',    'payload' => $SENTINEL],
    ['created_at' => '2026-07-17 02:00:00', 'automation_name' => 'A', 'device' => 'PC2', 'rule_key' => 'disk', 'severity' => 'critical', 'alert_id' => 2, 'job_id' => 102, 'job_status' => 'error',   'stdout'  => $SENTINEL],
    ['created_at' => '2026-07-17 03:00:00', 'automation_name' => 'A', 'device' => 'PC3', 'rule_key' => 'disk', 'severity' => 'critical', 'alert_id' => 3, 'job_id' => 103, 'job_status' => 'expired'],
    ['created_at' => '2026-07-17 04:00:00', 'automation_name' => 'A', 'device' => 'PC4', 'rule_key' => 'disk', 'severity' => 'warning',  'alert_id' => 4, 'job_id' => 104, 'job_status' => 'queued'],
    ['created_at' => '2026-07-17 05:00:00', 'automation_name' => 'A', 'device' => 'PC5', 'rule_key' => 'disk', 'severity' => 'warning',  'alert_id' => 5, 'job_id' => 105, 'job_status' => 'running'],
    // job_id set but job row absent (LEFT JOIN => job_status NULL) → MISSING evidence, NOT success.
    ['created_at' => '2026-07-17 06:00:00', 'automation_name' => 'A', 'device' => 'PC6', 'rule_key' => 'disk', 'severity' => 'warning',  'alert_id' => 6, 'job_id' => 106, 'job_status' => null,      'ip' => '10.0.0.6'],
    // reservation only, job_id NULL → NO_JOB, NOT success.
    ['created_at' => '2026-07-17 07:00:00', 'automation_name' => 'A', 'device' => 'PC7', 'rule_key' => 'disk', 'severity' => 'warning',  'alert_id' => 7, 'job_id' => null, 'job_status' => null],
    // an out-of-vocabulary status → UNKNOWN, NOT success.
    ['created_at' => '2026-07-17 08:00:00', 'automation_name' => 'A', 'device' => 'PC8', 'rule_key' => 'disk', 'severity' => 'warning',  'alert_id' => 8, 'job_id' => 108, 'job_status' => 'weird'],
];
$act = activity_history_snapshot($runs);
$tt = $act['totals'];

t('B: production_ready false', $act['production_ready'] === false);
t('B: not empty', $act['empty'] === false);
t('B: dispatched counts every run', $tt['dispatched'] === 8);
t('B: successful counts ONLY status=done', $tt['successful'] === 1);
t('B: failed = error + expired', $tt['failed'] === 2);
t('B: pending = queued + running', $tt['pending'] === 2);
t('B: missing = job_id set, job row absent', $tt['missing'] === 1);
t('B: no_job = job_id NULL', $tt['no_job'] === 1);
t('B: unknown = out-of-vocabulary status', $tt['unknown'] === 1);
t('B: totals add up to dispatched', ($tt['successful'] + $tt['failed'] + $tt['pending'] + $tt['missing'] + $tt['no_job'] + $tt['unknown']) === $tt['dispatched']);

// Per-class helper, exhaustive (the honesty core).
t('B: done => successful', mp_job_evidence_class('done', 1)[0] === 'successful');
t('B: error => failed', mp_job_evidence_class('error', 1)[0] === 'failed');
t('B: expired => failed', mp_job_evidence_class('expired', 1)[0] === 'failed');
t('B: queued => pending', mp_job_evidence_class('queued', 1)[0] === 'pending');
t('B: running => pending', mp_job_evidence_class('running', 1)[0] === 'pending');
t('B: NULL status + job id => missing (NEVER successful)', mp_job_evidence_class(null, 1)[0] === 'missing');
t('B: NULL job id => no_job (NEVER successful)', mp_job_evidence_class(null, null)[0] === 'no_job');
t('B: NULL job id + a status still => no_job', mp_job_evidence_class('done', 0)[0] === 'no_job');   // job_id 0/absent wins
t('B: unknown status => unknown (NEVER successful)', mp_job_evidence_class('banana', 9)[0] === 'unknown');

// NO INVENTED SUCCESS: the only successful row is the single done row.
$successRows = 0;
foreach ($act['runs'] as $r) { if ($r['evidence_class'] === 'successful') $successRows++; }
t('B: exactly one row is classified successful', $successRows === 1);

$actBlob = json_encode($act);
t('B: SAFETY — no payload/stdout sentinel leaks', strpos($actBlob, $SENTINEL) === false);
t('B: no IP address leaks', preg_match('/\b10\.0\.0\.\d+\b/', $actBlob) === 0);
t('B: no hostile keys (payload/stdout) leak', strpos($actBlob, '"payload"') === false && strpos($actBlob, 'stdout') === false);
$actLower = strtolower($actBlob);
foreach (['production-ready', 'production ready'] as $bad) { t("B: activity text never says '$bad'", strpos($actLower, $bad) === false); }

/* ── Empty history is honest — zero, never an invented success. ── */
$emptyAct = activity_history_snapshot([]);
t('B: empty history => empty flag true', $emptyAct['empty'] === true);
t('B: empty history => all counts zero', $emptyAct['totals']['dispatched'] === 0 && $emptyAct['totals']['successful'] === 0);
t('B: empty history => runs empty', $emptyAct['runs'] === []);
t('B: empty history still not production_ready', $emptyAct['production_ready'] === false);
// The engine reader returns [] for BOTH "no rows" and "query failed", so an empty result is AMBIGUOUS: it must
// not be reported as "nothing dispatched" and must not infer success/failure/all-time counts.
$emptyLower = strtolower($emptyAct['summary']);
t('B: empty summary flags ambiguity (unavailable + indistinguishable)',
    strpos($emptyLower, 'unavailable') !== false && strpos($emptyLower, 'indistinguishable') !== false);
t('B: empty summary NEVER claims nothing dispatched / zero-as-fact', strpos($emptyLower, 'nothing') === false);
t('B: empty summary infers no success/failure/all-time count', strpos($emptyLower, 'no success') !== false);

/* ── Method policy: strict GET-only (pure). ── */
t('GET allowed', mp_closeout_method_allowed('GET') === true);
t('null method behaves as GET', mp_closeout_method_allowed(null) === true);
t('POST rejected', mp_closeout_method_allowed('POST') === false);
t('HEAD rejected (strict GET-only)', mp_closeout_method_allowed('HEAD') === false);

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A.6 CLOSEOUT TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A.6 CLOSEOUT TESTS PASSED: all $PASS checks passed.\n";
exit(0);
