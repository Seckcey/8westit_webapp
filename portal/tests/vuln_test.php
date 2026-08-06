<?php
declare(strict_types=1);
/**
 * PHASE 6.2a — VULNERABILITY / USB VISIBILITY — hermetic pure suite (DB-free). CLI only.
 *
 *   php portal/tests/vuln_test.php
 *
 * Requires ONLY portal/lib/vuln.php. That file must stay pure (no `require`, no db()/cfg()) so
 * this suite never touches bootstrap.php or a database.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/vuln.php';

$pass = 0; $fail = 0;
function check(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}

/* ── label ────────────────────────────────────────────────────────────────────────────── */
check(vuln_evidence_label() === 'Evidence for review — not a scan result',
      'label is pinned verbatim, including the em dash');

/* ── security update findings ────────────────────────────────────────────────────────── */
$now = new DateTimeImmutable('2026-08-06T00:00:00Z');

check(vuln_security_update_findings(null, $now) === [],
      'null patch row => []');

check(vuln_security_update_findings(['last_scan_at' => '2026-08-01T00:00:00Z', 'pending_json' => []], $now) === [],
      'no scan items => []');

$patch = [
    'last_scan_at' => '2026-07-30T00:00:00Z',
    'pending_json' => [
        ['kb' => 'KB1', 'title' => 'Security update A', 'classification' => 'Security Updates', 'severity' => 'Critical', 'reboot_required' => true],
        ['kb' => 'KB2', 'title' => 'Security update B', 'classification' => 'Security Updates', 'severity' => 'Important', 'reboot_required' => false],
        ['kb' => 'KB3', 'title' => 'Definition update', 'classification' => 'Definition Updates', 'severity' => 'Low', 'reboot_required' => false],
    ],
];
$findings = vuln_security_update_findings($patch, $now);
check(count($findings) === 1, 'pending list with 2 security + 1 definition => exactly one finding');
check(($findings[0]['security_pending'] ?? null) === 2, 'security_pending counts only the 2 security items, excluding the definition update');
check(($findings[0]['critical'] ?? null) === 1, 'critical counts only the Critical-severity item');
check(($findings[0]['oldest_scan_age_days'] ?? null) === 7, 'oldest_scan_age_days computed from last_scan_at to now');
check(count($findings[0]['items'] ?? []) === 2, 'items list carries only the 2 counted security items');
check(($findings[0]['label'] ?? null) === vuln_evidence_label(), 'os_updates finding carries the pinned label');

/* ── classification token matching (6.2a defect fix) ─────────────────────────────────────
 * The WUA COM API joins ALL of an update's categories with commas (PatchManager.cs), so the
 * stored classification field is routinely multi-valued, e.g. "Security Updates,SQL Server
 * Feature Pack". Strict equality against the whole field silently drops these. The fix must
 * split on ',', trim, and compare each TOKEN case/space-insensitively — while still excluding
 * "Definition Updates,Windows Security platform" (the word "Security" appears only as part of
 * the PRODUCT name "Windows Security platform", not as a real classification token).
 * Real strings below are taken verbatim from a live Windows 11 WUA scan. ────────────────── */
$allowed = vuln_security_update_classifications();

check(vuln_classification_matches('Security Updates,SQL Server Feature Pack', $allowed) === true,
      'multi-valued: "Security Updates,SQL Server Feature Pack" matches (Security Updates token present)');
check(vuln_classification_matches('Critical Updates,Office 365 Client Update,Office 365 Click-to-Run', $allowed) === true,
      'multi-valued: "Critical Updates,Office 365 Client Update,Office 365 Click-to-Run" matches (Critical Updates token present)');
check(vuln_classification_matches('.NET 10.0,Security Updates', $allowed) === true,
      'multi-valued: ".NET 10.0,Security Updates" matches (Security Updates token present, trailing position)');
check(vuln_classification_matches('.NET 8.0,Security Updates', $allowed) === true,
      'multi-valued: ".NET 8.0,Security Updates" matches (Security Updates token present, trailing position)');
check(vuln_classification_matches('Security Updates', $allowed) === true,
      'lone token: "Security Updates" still matches (unchanged behavior)');
check(vuln_classification_matches(
        'EU Browser Choice Update-For Europe Only,Update Rollups,Windows 10,Security Updates',
        $allowed
      ) === true,
      'long multi-valued (128-char-class real string family) matches when a Security Updates token is present');

check(vuln_classification_matches('Definition Updates,Windows Security platform', $allowed) === false,
      'PRODUCT name "Windows Security platform" must NOT re-admit Definition Updates via substring match');
check(vuln_classification_matches('Update Rollups,Windows 10', $allowed) === false,
      'pure product/category string with no allowed token => no match');

check(vuln_classification_matches('security updates', $allowed) === true,
      'case-insensitive: "security updates" (all lowercase) matches');
check(vuln_classification_matches('Security  Updates', $allowed) === true,
      'space-insensitive: "Security  Updates" (double space) matches');
check(vuln_classification_matches(' Critical Updates ', $allowed) === true,
      'trims surrounding whitespace: " Critical Updates " matches');

check(vuln_classification_matches('', $allowed) === false, 'empty classification string => no match');
check(vuln_classification_matches(',,,', $allowed) === false, 'garbage/comma-only classification => no match');
check(vuln_classification_matches('Feature Packs,Tools', $allowed) === false,
      'unrelated multi-valued classification => no match');

/* ── vuln_security_update_findings() end-to-end with real multi-valued classification strings ── */
$patchRealWorld = [
    'last_scan_at' => '2026-07-30T00:00:00Z',
    'pending_json' => [
        ['kb' => 'KB1', 'title' => 'A', 'classification' => 'Security Updates,SQL Server Feature Pack', 'severity' => 'Important'],
        ['kb' => 'KB2', 'title' => 'B', 'classification' => 'Critical Updates,Office 365 Client Update,Office 365 Click-to-Run', 'severity' => 'Critical'],
        ['kb' => 'KB3', 'title' => 'C', 'classification' => '.NET 10.0,Security Updates', 'severity' => 'Important'],
        ['kb' => 'KB4', 'title' => 'D', 'classification' => '.NET 8.0,Security Updates', 'severity' => 'Important'],
        ['kb' => 'KB5', 'title' => 'E', 'classification' => 'Definition Updates,Windows Security platform', 'severity' => 'Low'],
        ['kb' => 'KB6', 'title' => 'F', 'classification' => 'Security Updates', 'severity' => 'Important'],
        ['kb' => 'KB7', 'title' => 'G', 'classification' => 'EU Browser Choice Update-For Europe Only,Update Rollups,Windows 10,Security Updates', 'severity' => 'Important'],
        ['kb' => 'KB8', 'title' => 'H', 'classification' => 'Update Rollups,Windows 10', 'severity' => 'Low'],
    ],
];
$realFindings = vuln_security_update_findings($patchRealWorld, $now);
check(count($realFindings) === 1, 'real-world mixed list => exactly one os_updates finding');
check(($realFindings[0]['security_pending'] ?? null) === 6,
      'real-world mixed list: 6 of 8 items carry a Security/Critical Updates token (KB5 definition-update and KB8 pure-rollup excluded) — matches a human count');
check(($realFindings[0]['critical'] ?? null) === 1,
      'real-world mixed list: critical count reflects only the Critical-severity item (KB2)');

/* ── curated catalog ──────────────────────────────────────────────────────────────────── */
$catalog = vuln_curated_catalog();
check(count($catalog) >= 6, 'curated catalog defines at least the 6 specced entries');
$names = [];
foreach ($catalog as $c) { $names = array_merge($names, $c['match_names']); }
check(in_array('Google Chrome', $names, true), 'catalog covers Chrome');
check(in_array('Microsoft Edge', $names, true), 'catalog covers Edge');
check(in_array('7-Zip', $names, true), 'catalog covers 7-Zip');

/* ── curated findings: honest blanks + real matches ─────────────────────────────────────── */
$software = [['name' => 'Google Chrome', 'version' => '120.0.1', 'publisher' => 'Google LLC']];

// (c) every entry in the REAL catalog currently ships verified === false (fail-closed default).
$allUnverified = true;
foreach ($catalog as $c) {
    if (($c['verified'] ?? null) !== false) { $allUnverified = false; }
}
check($allUnverified, 'every entry in the real vuln_curated_catalog() currently has verified === false');

// (a) an outdated version against an UNVERIFIED entry (the real catalog, as shipped) => NO finding.
check(vuln_curated_findings($software, $catalog) === [],
      'unverified catalog entry (unsourced placeholder fixed_version) never produces a finding, even when outdated');

// (b) the SAME entry, with a test-local catalog carrying verified => true, DOES produce a finding.
// Constructed inline — the real catalog is never mutated.
$verifiedTestCatalog = [[
    'match_names' => ['Google Chrome'],
    'display' => 'Google Chrome',
    'fixed_version' => '126.0.6478.126',
    'as_of' => '2026-08-06',
    'note' => 'test-only verified entry',
    'verified' => true,
]];
$hits = vuln_curated_findings($software, $verifiedTestCatalog);
check(count($hits) === 1, 'outdated Chrome 120.0.1 vs fixed 126.0.6478.126, verified => true => 1 finding');
check(($hits[0]['label'] ?? null) === vuln_evidence_label(), 'curated finding carries the pinned label');
check(($hits[0]['installed_version'] ?? null) === '120.0.1', 'curated finding reports the installed version verbatim');

$softwareUpToDate = [['name' => 'Google Chrome', 'version' => '126.0.6478.126', 'publisher' => 'Google LLC']];
check(vuln_curated_findings($softwareUpToDate, $verifiedTestCatalog) === [],
      'Chrome exactly at the fixed version => no finding');

$softwareGarbageVersion = [['name' => 'Google Chrome', 'version' => '—', 'publisher' => 'Google LLC']];
check(vuln_curated_findings($softwareGarbageVersion, $verifiedTestCatalog) === [],
      'unparseable garbage version => no finding (honest blank, never fabricated)');

$softwareUnknownApp = [['name' => 'Totally Unknown App', 'version' => '1.2.3', 'publisher' => 'Nobody']];
check(vuln_curated_findings($softwareUnknownApp, $verifiedTestCatalog) === [],
      'unknown app not in the catalog => no finding');

/* ── USB presence count phrasing (plural-aware; the value is a COUNT, never a boolean) ──── */
check(vuln_usb_presence_text(0) === 'None detected', 'usb presence: 0 => "None detected"');
check(vuln_usb_presence_text(1) === '1 device', 'usb presence: 1 => "1 device" (singular)');
check(vuln_usb_presence_text(2) === '2 devices', 'usb presence: 2 => "2 devices" (plural, not "No")');

/* ── render gate (impure layer; hermetic — shims cfg()/db()/e(), never touches a real DB) ── */
// Task 2's vuln_render_device_section() must stay OFF by default: with the switch absent,
// it must return before rendering anything and before ever calling db(). The shim db() below
// throws if invoked at all, so any code path that reaches it fails this check loudly.
// The shim MUST mirror lib/bootstrap.php's real signature — cfg(string $key, $default = null),
// a FLAT top-level lookup. It originally took no arguments, which let `cfg()['vuln']['enabled']`
// pass here while throwing ArgumentCountError (a fatal 500 on every device page) in production.
// A shim that is laxer than the real function tests nothing; keep these signatures identical.
function cfg(string $key, $default = null) { return $default; } // no 'vuln' => gate closed
function db(): void { throw new RuntimeException('db() must not be called while vuln.enabled is off'); }
function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

ob_start();
vuln_render_device_section(1, []);
$out = ob_get_clean();
check($out === '', 'vuln_render_device_section() with vuln.enabled absent renders nothing (and never calls db())');

/* ── result ───────────────────────────────────────────────────────────────────────────── */
echo "\n" . ($fail === 0 ? 'ALL PASS' : 'FAILED') . " ($pass checks" . ($fail > 0 ? ", $fail failed" : '') . ")\n";
exit($fail === 0 ? 0 : 1);
