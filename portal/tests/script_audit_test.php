<?php
/**
 * Phase 4A.5 — Script Library Safety Audit: portal unit tests. CLI only. FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/script_audit_test.php
 *
 * It builds a unique private tree beneath the OS temp dir, copies the ACTUAL current script_audit.php into
 * it, and requires that COPY. script_audit.php is a standalone PURE library (it requires nothing, calls no
 * db()/cfg()/network/filesystem), so a clean pass here is itself evidence the audit never reaches the
 * database. The whole tree is torn down on shutdown. It never creates, modifies, requires, reads, or deletes
 * the checkout's real portal/config/config.php.
 *
 * The load-bearing safety proof: a script body carrying a SENTINEL secret — even on lines that DO match a
 * risk pattern — must never appear anywhere in the snapshot output.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a5-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;                                   // never delete through a symlinked root
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;            // must be strictly BELOW the temp parent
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
echo "MP_TEMP_ROOT=$root\n";   // the repo guard asserts this path no longer exists after the process exits.

$portalDir = dirname(__DIR__);
if (!@copy($portalDir . '/lib/script_audit.php', $root . '/portal/lib/script_audit.php')) {
    fwrite(STDERR, "copy failed: script_audit.php\n"); exit(2);
}

require_once $root . '/portal/lib/script_audit.php';   // the COPY, confined to the private temp tree

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* Fixtures. Each body carries a SENTINEL that MUST NOT leak — including on lines that DO match a pattern.
   Rows also carry HOSTILE extra keys (payload/stdout/secret) that must never surface. */
$SENTINEL = 'FAKE_SECRET_MUST_NOT_LEAK';
$scripts = [
    // 1 — destructive + remote-exec content; hand-authored; declared low; referenced by an ENABLED schedule.
    ['id' => 1, 'name' => 'Nuke temp', 'language' => 'powershell', 'platform' => 'powershell', 'version' => 4,
     'run_count' => 9, 'updated_at' => '2026-07-01 10:00:00', 'risk_level' => 'low', 'generated_by_ai' => 0,
     'ai_review_status' => 'none', 'body' => "Remove-Item -Recurse C:\\Temp\nInvoke-WebRequest http://x/$SENTINEL", 'payload' => $SENTINEL],
    // 2 — AI-generated, pending review (not approved); undeclared risk (null); no risky content; not referenced.
    ['id' => 2, 'name' => 'AI helper', 'language' => 'powershell', 'platform' => 'powershell', 'version' => 1,
     'run_count' => 0, 'updated_at' => '2026-07-02 10:00:00', 'risk_level' => null, 'generated_by_ai' => 1,
     'ai_review_status' => 'pending', 'body' => "Write-Output 'hello $SENTINEL'", 'stdout' => $SENTINEL],
    // 3 — clean hand-authored; declared medium; referenced but only by a DISABLED schedule.
    ['id' => 3, 'name' => 'Show uptime', 'language' => 'cmd', 'platform' => 'cmd', 'version' => 2,
     'run_count' => 3, 'updated_at' => '2026-07-03 10:00:00', 'risk_level' => 'medium', 'generated_by_ai' => 0,
     'ai_review_status' => 'none', 'body' => "systeminfo | find \"Boot Time\" $SENTINEL"],
    // 4 — AI-generated AND approved; declared high; security-tooling content; referenced by ENABLED automation.
    ['id' => 4, 'name' => 'Reset Defender', 'language' => 'powershell', 'platform' => 'powershell', 'version' => 5,
     'run_count' => 1, 'updated_at' => '2026-07-04 10:00:00', 'risk_level' => 'high', 'generated_by_ai' => 1,
     'ai_review_status' => 'approved', 'body' => "Set-MpPreference -DisableRealtimeMonitoring \$true # $SENTINEL"],
];
$schedules = [
    ['id' => 10, 'script_id' => 1, 'is_enabled' => 1, 'name' => 'Nightly'],   // enables script 1
    ['id' => 11, 'script_id' => 3, 'is_enabled' => 0, 'name' => 'Off sched'], // references script 3 (disabled)
];
$automations = [
    ['id' => 20, 'script_id' => 4, 'is_enabled' => 1, 'name' => 'On defender'], // enables script 4
];

$snap = script_safety_snapshot($scripts, $schedules, $automations);
$byName = [];
foreach ($snap['scripts'] as $r) { $byName[$r['name']] = $r; }

/* ── 1. Pure + DB-free: it produced a well-formed snapshot from injected data alone. ─────────────────── */
t('snapshot is well-formed', is_array($snap) && isset($snap['scripts'], $snap['totals'], $snap['legend']));
t('production_ready is false', $snap['production_ready'] === false);
t('status is Review required', $snap['status'] === 'Review required');

/* ── 2. THE SAFETY PROOF: no body / injected sentinel / hostile key ever leaves the snapshot. ────────── */
$blob = json_encode($snap);
t('no script body / sentinel leaks anywhere in the snapshot', strpos($blob, $SENTINEL) === false);
t('no hostile row keys (body/payload/stdout) leak', strpos($blob, '"body"') === false
    && strpos($blob, '"payload"') === false && strpos($blob, 'stdout') === false);

/* ── 3. Signal detection returns catalogue KEYS only, never body text. ──────────────────────────────── */
$sig1 = mp_script_risk_signals($scripts[0]['body']);
t('destructive content detected', in_array('filesystem_destructive', $sig1, true));
t('remote-exec content detected', in_array('remote_download_exec', $sig1, true));
$catKeys = array_keys(mp_script_risk_catalogue());
t('every returned signal is a catalogue key', count(array_diff($sig1, $catKeys)) === 0);
t('signals never contain the sentinel', strpos(json_encode($sig1), $SENTINEL) === false);
t('a clean body yields no signals', mp_script_risk_signals("Write-Output 'ok'") === []);

/* ── 4. Per-script classification. ──────────────────────────────────────────────────────────────────── */
$s1 = $byName['Nuke temp']; $s2 = $byName['AI helper']; $s3 = $byName['Show uptime']; $s4 = $byName['Reset Defender'];
t('script 1 has risk signals + labels', $s1['signal_count'] >= 2 && count($s1['signals']) === $s1['signal_count']);
t('script 1 declared low', $s1['declared_risk'] === 'low');
t('script 1 referenced by an enabled schedule', $s1['referenced_by_enabled'] === true && $s1['referenced'] === true);
t('script 1 attention high (risky + enabled)', $s1['attention'] === 'high');

t('script 2 undeclared risk (null => undeclared)', $s2['declared_risk'] === 'undeclared');
t('script 2 AI-unreviewed (pending, not approved)', $s2['ai_unreviewed'] === true);
t('script 2 not referenced', $s2['referenced'] === false && $s2['referenced_by_enabled'] === false);
t('script 2 attention elevated (ai-unreviewed, not enabled-reachable)', $s2['attention'] === 'elevated');

t('script 3 declared medium', $s3['declared_risk'] === 'medium');
t('script 3 referenced but NOT by an enabled row', $s3['referenced'] === true && $s3['referenced_by_enabled'] === false);
t('script 3 baseline (clean, not enabled-reachable)', $s3['attention'] === 'baseline' && $s3['signal_count'] === 0);

t('script 4 AI-approved => not AI-unreviewed', $s4['ai_generated'] === true && $s4['ai_unreviewed'] === false);
t('script 4 declared high + enabled-reachable => high', $s4['attention'] === 'high' && $s4['referenced_by_enabled'] === true);
t('script 4 has a security-tooling signal', in_array('Security tooling / firewall / boot changes', $s4['signals'], true));

/* ── 5. Findings are review prompts, never verdicts of unsafe/safe/approved. ────────────────────────── */
$allFindings = [];
foreach ($snap['scripts'] as $r) { foreach ($r['findings'] as $f) { $allFindings[] = $f; } }
t('every finding ends "requires explicit review."', (static function () use ($allFindings): bool {
    foreach ($allFindings as $f) { if (stripos($f, 'requires explicit review') === false) return false; }
    return true;
})());
// The audit must never render a VERDICT of unsafe/safe or a production sign-off. ("approved" legitimately
// appears as the factual ai_review_status value — that is AI-review metadata, not a production approval.)
$blobLower = strtolower($blob);
foreach (['unsafe', 'prohibited', 'malicious', 'production-ready', 'production ready', '"safe"'] as $bad) {
    t("audit text never says '$bad'", strpos($blobLower, $bad) === false);
}
// Belt-and-suspenders: no row is labelled a production approval / "approved for production".
t('no row claims production approval', stripos($blob, 'approved for production') === false
    && stripos($blob, 'production approved') === false);
t('script 2 carries the AI-not-approved finding', (static function () use ($s2): bool {
    foreach ($s2['findings'] as $f) { if (stripos($f, 'not AI-approved') !== false) return true; }
    return false;
})());
t('script 2 carries the undeclared-risk finding', (static function () use ($s2): bool {
    foreach ($s2['findings'] as $f) { if (stripos($f, 'no declared risk level') !== false) return true; }
    return false;
})());
t('a clean, unreferenced-by-enabled, declared script has no reachability-risk finding', (static function () use ($s3): bool {
    foreach ($s3['findings'] as $f) { if (stripos($f, 'reachable by an enabled') !== false) return false; }
    return true;
})());

/* ── 6. Totals + legend. ────────────────────────────────────────────────────────────────────────────── */
t('totals.scripts = 4', $snap['totals']['scripts'] === 4);
t('totals.with_risk_signals = 2', $snap['totals']['with_risk_signals'] === 2);   // scripts 1 and 4
t('totals.ai_unreviewed = 1', $snap['totals']['ai_unreviewed'] === 1);           // script 2
t('totals.undeclared_risk = 1', $snap['totals']['undeclared_risk'] === 1);       // script 2
t('totals.referenced_by_enabled = 2', $snap['totals']['referenced_by_enabled'] === 2); // scripts 1, 4
t('totals.high_attention = 2', $snap['totals']['high_attention'] === 2);         // scripts 1, 4
t('legend equals the catalogue labels', $snap['legend'] === (static function (): array {
    $out = []; foreach (mp_script_risk_catalogue() as $k => $d) { $out[$k] = $d['label']; } return $out;
})());

/* ── 7. Empty library + malformed rows fail closed, not fatal. ──────────────────────────────────────── */
$empty = script_safety_snapshot([], [], []);
t('empty library => zero scripts, still not production_ready', $empty['totals']['scripts'] === 0 && $empty['production_ready'] === false);
$malformed = script_safety_snapshot([['id' => 99]], [], []);   // no name/body/risk keys at all
t('a row with no body/name/risk is tolerated', count($malformed['scripts']) === 1
    && $malformed['scripts'][0]['declared_risk'] === 'undeclared'
    && $malformed['scripts'][0]['signal_count'] === 0);

/* ── 8. Method policy: strict GET-only (pure). ──────────────────────────────────────────────────────── */
t('GET allowed', mp_script_audit_method_allowed('GET') === true);
t('lowercase get allowed', mp_script_audit_method_allowed('get') === true);
t('null method behaves as GET', mp_script_audit_method_allowed(null) === true);
t('empty method behaves as GET', mp_script_audit_method_allowed('') === true);
t('POST rejected', mp_script_audit_method_allowed('POST') === false);
t('HEAD rejected (strict GET-only)', mp_script_audit_method_allowed('HEAD') === false);
t('DELETE rejected', mp_script_audit_method_allowed('DELETE') === false);

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A.5 SCRIPT AUDIT TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A.5 SCRIPT AUDIT TESTS PASSED: all $PASS checks passed.\n";
exit(0);
