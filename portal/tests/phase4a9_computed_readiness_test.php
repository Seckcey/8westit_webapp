<?php
/**
 * Phase 4A.9 — computed production readiness: portal unit tests. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/phase4a9_computed_readiness_test.php
 *
 * DB-free, web-server-free, and ISOLATED FROM THE CHECKOUT. It builds a unique private portal tree beneath
 * the OS temporary directory, copies the ACTUAL current bootstrap.php + scripts.php + automation.php +
 * automation_approval.php + automation_rollup.php + ai.php into it, and writes a test-only config.php
 * INSIDE that private tree pointing at an UNREACHABLE database. It never creates, modifies, requires,
 * reads, or deletes the checkout's real portal/config/config.php.
 *
 * phase4_computed_readiness() and the $evidence parameter of phase4_readiness_snapshot() are PURE and
 * proven with injected evidence — no database. The default (null-evidence) behavior is proven byte-
 * identical to the pre-4A.9 contract so tests/phase4_readiness_test.php keeps passing UNMODIFIED. Exit 0 =
 * all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a9-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '' || is_link($dir)) return;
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
echo "MP_TEMP_ROOT=$root\n";   // the repo guard asserts this path no longer exists after the process exits.

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'scripts.php', 'automation.php', 'automation_approval.php', 'automation_rollup.php', 'ai.php', 'ai_assistant_routing.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}

/* Unreachable DB placeholder — never a credential (127.0.0.1:1 refuses instantly; obvious fakes; empty pass). */
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p4a9_unreachable', 'user' => 'mp_p4a9_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "could not write the fixture config\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/automation.php';   // the COPY (pulls scripts + bootstrap copies)

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── 1. Default (null-evidence) behavior is byte-identical to the pre-4A.9 contract. ───────────────── */
$cfgOn  = ['automation' => ['enabled' => true, 'scheduled_enabled' => true], 'ai' => ['enabled' => true]];
$cfgOff = ['automation' => ['enabled' => false], 'ai' => ['enabled' => false]];
$a = phase4_readiness_snapshot($cfgOn);
$b = phase4_readiness_snapshot($cfgOn, null);
t('null evidence behaves exactly like the one-argument call', $a === $b);
t('null evidence: production_ready is false', $a['production_ready'] === false);
t('null evidence: no readiness_reasons key (the pre-4A.9 shape)', !array_key_exists('readiness_reasons', $a));
t('null evidence: the summary is unchanged',
    $a['summary'] === 'Scheduled tasks, alert-triggered fixes and the script assistant are built in but not yet approved for production use. The items below are reviewed and switched on one controlled step at a time.');
t('null evidence: items/gates still present and unchanged in count',
    count($a['items']) === 6 && count($a['gates']) === 3 && $a['phase'] === '4A');

/* ── Evidence builders (pure injection — the exact shape automation_rollup() returns). ──────────────── */
$kindApproved = static function (int $n): array {
    return ['total' => $n, 'states' => ['approved' => $n], 'labels' => ['Approved' => $n], 'items' => []];
};
$rollupAllApproved = static function () use ($kindApproved): array {
    return ['data_available' => true, 'kinds' => [
        'script'     => $kindApproved(3),
        'schedule'   => $kindApproved(2),
        'automation' => $kindApproved(1),
    ]];
};
$evidenceReady = ['rollup' => $rollupAllApproved(), 'assistant_state' => 'approved'];

/* ── 2. Ready ONLY in the all-approved case. ────────────────────────────────────────────────────────── */
$r = phase4_computed_readiness($evidenceReady);
t('all surfaces approved + assistant approved => production_ready true', $r['production_ready'] === true);
t('ready: exactly one reason', count($r['readiness_reasons']) === 1);
t('ready: the reason says all surfaces approved at their exact current revisions',
    stripos($r['readiness_reasons'][0], 'approved at their exact current revisions') !== false);
t('ready: the reason still carries the snapshot-not-a-guarantee caveat',
    stripos($r['readiness_reasons'][0], 'snapshot') !== false
    && stripos($r['readiness_reasons'][0], 'not an ongoing guarantee') !== false);
t('ready: the reason still requires a separate release decision',
    stripos($r['readiness_reasons'][0], 'separate release decision') !== false);
$snapReady = phase4_readiness_snapshot($cfgOn, $evidenceReady);
t('snapshot with ready evidence: production_ready true', $snapReady['production_ready'] === true);
t('snapshot with ready evidence: summary switches to the coverage-complete wording',
    stripos($snapReady['summary'], 'approval coverage is complete') !== false
    && stripos($snapReady['summary'], 'separate release decision') !== false);
t('snapshot with ready evidence: items/gates unchanged', $snapReady['items'] === $a['items'] && $snapReady['gates'] === $a['gates']);

/* ── 3. Every not-ready trigger yields false with the right reason. ─────────────────────────────────── */
$with = static function (array $roll, string $asst): array { return ['rollup' => $roll, 'assistant_state' => $asst]; };

// Roll-up unavailable (storage failure).
$r = phase4_computed_readiness($with(['data_available' => false, 'kinds' => ['script' => ['total' => 0, 'states' => [], 'labels' => [], 'items' => []], 'schedule' => ['total' => 0, 'states' => [], 'labels' => [], 'items' => []], 'automation' => ['total' => 0, 'states' => [], 'labels' => [], 'items' => []]]], 'approved'));
t('roll-up unavailable => not ready', $r['production_ready'] === false);
t('roll-up unavailable => storage-unreachable reason', stripos(implode(' ', $r['readiness_reasons']), 'approval storage unreachable') !== false);
t('roll-up missing entirely => not ready (fail closed)', phase4_computed_readiness(['assistant_state' => 'approved'])['production_ready'] === false);

// One unreviewed script.
$roll = $rollupAllApproved();
$roll['kinds']['script'] = ['total' => 3, 'states' => ['approved' => 2, 'unreviewed' => 1], 'labels' => ['Approved' => 2, 'Not reviewed' => 1], 'items' => []];
$r = phase4_computed_readiness($with($roll, 'approved'));
t('one unreviewed script => not ready', $r['production_ready'] === false);
t('unreviewed script reason names the count and the label',
    preg_match('/1 of 3 scripts not approved at the current revision \(not reviewed: 1\)/', implode(' ', $r['readiness_reasons'])) === 1);

// A stale automation (changed since approval).
$roll = $rollupAllApproved();
$roll['kinds']['automation'] = ['total' => 1, 'states' => ['stale' => 1], 'labels' => ['Changed since approval' => 1], 'items' => []];
$r = phase4_computed_readiness($with($roll, 'approved'));
t('a stale automation => not ready', $r['production_ready'] === false);
t('stale automation reason names alert-triggered fixes + the changed-since-approval label',
    stripos(implode(' ', $r['readiness_reasons']), 'alert-triggered fixes') !== false
    && stripos(implode(' ', $r['readiness_reasons']), 'changed since approval: 1') !== false);

// A rejected schedule.
$roll = $rollupAllApproved();
$roll['kinds']['schedule'] = ['total' => 2, 'states' => ['approved' => 1, 'rejected' => 1], 'labels' => ['Approved' => 1, 'Rejected' => 1], 'items' => []];
$r = phase4_computed_readiness($with($roll, 'approved'));
t('a rejected schedule => not ready', $r['production_ready'] === false);
t('rejected schedule reason names scheduled tasks + rejected', stripos(implode(' ', $r['readiness_reasons']), 'scheduled tasks') !== false && stripos(implode(' ', $r['readiness_reasons']), 'rejected: 1') !== false);

// A kind missing from the roll-up.
$roll = $rollupAllApproved(); unset($roll['kinds']['schedule']);
$r = phase4_computed_readiness($with($roll, 'approved'));
t('a missing kind => not ready with a "missing" reason', $r['production_ready'] === false && stripos(implode(' ', $r['readiness_reasons']), 'missing') !== false);

// Assistant states.
foreach ([['unreviewed', 'not reviewed'], ['stale', 'stale after a configuration change'], ['rejected', 'rejected'],
          ['storage_unavailable', 'approval status is unavailable'], ['', 'not approved']] as [$asst, $needle]) {
    $r = phase4_computed_readiness($with($rollupAllApproved(), $asst));
    t("assistant '$asst' => not ready with the right reason",
        $r['production_ready'] === false && stripos(implode(' ', $r['readiness_reasons']), $needle) !== false);
}
// An empty library is not a loophole around the assistant: it still requires assistant approval.
$emptyLib = ['data_available' => true, 'kinds' => ['script' => ['total' => 0, 'states' => [], 'labels' => [], 'items' => []], 'schedule' => ['total' => 0, 'states' => [], 'labels' => [], 'items' => []], 'automation' => ['total' => 0, 'states' => [], 'labels' => [], 'items' => []]]];
t('empty library + approved assistant => ready (vacuous coverage, honestly reported)',
    phase4_computed_readiness($with($emptyLib, 'approved'))['production_ready'] === true);
t('empty library + unreviewed assistant => not ready',
    phase4_computed_readiness($with($emptyLib, 'unreviewed'))['production_ready'] === false);

/* ── 4. Not-ready snapshot: production_ready false, reasons present, the headline summary UNCHANGED. ── */
$roll = $rollupAllApproved();
$roll['kinds']['script'] = ['total' => 3, 'states' => ['approved' => 2, 'unreviewed' => 1], 'labels' => ['Approved' => 2, 'Not reviewed' => 1], 'items' => []];
$snapNot = phase4_readiness_snapshot($cfgOff, $with($roll, 'approved'));
t('not-ready snapshot: production_ready false', $snapNot['production_ready'] === false);
t('not-ready snapshot: reasons are present and non-empty', !empty($snapNot['readiness_reasons']));
t('not-ready snapshot: the not-approved summary is unchanged', $snapNot['summary'] === $a['summary']);

/* ── 5. Reasons never carry a fingerprint, secret, path, or SQL detail. ─────────────────────────────── */
$allReasons = array_merge(
    phase4_computed_readiness($evidenceReady)['readiness_reasons'],
    $snapNot['readiness_reasons'],
    phase4_computed_readiness($with($rollupAllApproved(), 'storage_unavailable'))['readiness_reasons'],
    phase4_computed_readiness(['assistant_state' => ''])['readiness_reasons']
);
foreach ($allReasons as $msg) {
    t('reason is safe (no hex fingerprint/secret/sql/path)',
        is_string($msg) && $msg !== '' && !preg_match('/[0-9a-f]{32}/', $msg)
        && stripos($msg, 'password') === false && stripos($msg, 'api key') === false
        && stripos($msg, 'sqlstate') === false && stripos($msg, 'pdo') === false && strpos($msg, '/') === false);
}

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A.9 COMPUTED READINESS TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A.9 COMPUTED READINESS TESTS PASSED: all $PASS checks passed.\n";
exit(0);
