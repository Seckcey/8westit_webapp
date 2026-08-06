<?php
declare(strict_types=1);
/**
 * PHASE 6.3 slice 2 (6.3b) — COMPLIANCE EVIDENCE PACKS — hermetic pure suite (DB-free). CLI only.
 *
 *   php portal/tests/compliance_pack_test.php
 *
 * Requires ONLY portal/lib/compliance.php. That file must stay pure (no `require`, no db()/cfg())
 * so this suite never touches bootstrap.php or a database.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/compliance.php';

$pass = 0; $fail = 0;
function check(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "ok   - $name\n"; }
    else { $fail++; echo "FAIL - $name\n"; }
}

/* ── forbidden verdict-word scanner (mirrors the planned repo guard's allowlisted scan) ──────
 * Applied only to actual returned string VALUES (catalog/registry/label content), never to PHP
 * source or comments — this file requires nothing but the pure lib, so there is no raw source to
 * scan here in the first place. The allowlist covers the deliberately-negated sentences that must
 * be permitted to contain a banned root word ("compliance" itself is fine — it is not "compliant"
 * and is not banned). */
$FORBIDDEN_PATTERNS = [
    '/\bcertif\w*/i',
    '/\bcompliant\b/i',
    '/\bnon-?compliant\b/i',
    '/\bpass(ed|ing|es)?\b/i',
    '/\bfail(ed|ing|s|ure)?\b/i',
    '/\battest\w*/i',
    '/\bassur(ed|ance)?\b/i',
    '/\bvalidat(e|ed|ion|es|ing)?\b/i',
    '/\bscore\b/i',
    '/\bgrade\b/i',
    '/\brating\b/i',
    '/\bpercent\w*/i',
    '/\d+\s*%/',
];
$ALLOWLIST_SENTENCES = [
    'not a compliance assessment',
];
function scan_for_forbidden_words(string $text, array $patterns, array $allowlist): array {
    foreach ($allowlist as $allowed) {
        $text = str_ireplace($allowed, '', $text);
    }
    $hits = [];
    foreach ($patterns as $p) {
        if (preg_match($p, $text, $m)) {
            $hits[] = $m[0];
        }
    }
    return $hits;
}
/** Recursively collect every string leaf from an arbitrarily nested array. */
function collect_strings($value): array {
    if (is_string($value)) {
        return [$value];
    }
    if (!is_array($value)) {
        return [];
    }
    $out = [];
    foreach ($value as $v) {
        $out = array_merge($out, collect_strings($v));
    }
    return $out;
}

/* ── label ─────────────────────────────────────────────────────────────────────────────── */
check(compliance_evidence_label() === 'Evidence for review — not a compliance assessment',
      'label is pinned verbatim, including the em dash (U+2014)');

/* ── frameworks ────────────────────────────────────────────────────────────────────────── */
$frameworks = compliance_frameworks();
foreach (['hipaa', 'soc2', 'pci', 'cmmc'] as $fwKey) {
    check(array_key_exists($fwKey, $frameworks), "frameworks registry contains '$fwKey'");
    $fw = $frameworks[$fwKey];
    check(isset($fw['name']) && is_string($fw['name']) && $fw['name'] !== '', "$fwKey has a non-empty name");
    check(array_key_exists('sourced', $fw) && is_bool($fw['sourced']), "$fwKey has a boolean 'sourced' flag");
    check(isset($fw['source_note']) && is_string($fw['source_note']) && $fw['source_note'] !== '', "$fwKey has a non-empty source_note");
}
check($frameworks['hipaa']['sourced'] === true, 'hipaa is sourced => true');
check($frameworks['soc2']['sourced'] === true, 'soc2 is sourced => true');
check($frameworks['pci']['sourced'] === false, 'pci is sourced => false');
check($frameworks['cmmc']['sourced'] === false, 'cmmc is sourced => false');

/* ── signal registry ───────────────────────────────────────────────────────────────────── */
$signalRegistry = compliance_signal_registry();
check(is_array($signalRegistry) && count($signalRegistry) > 0, 'signal registry is non-empty');
$expectedSignals = [
    'agents_enrolled', 'agent_version_currency', 'presence', 'capability_reported', 'patch_status',
    'os_security_updates', 'av_rtp', 'av_sig_age', 'av_tamper', 'rw_canary', 'rw_velocity',
    'usb_storage', 'svc_running', 'update_stalled', 'alert_lifecycle', 'alert_delivery',
    'audit_actions', 'auth_events', 'remote_access', 'job_history', 'isolation_state',
    'inventory_software',
];
foreach ($expectedSignals as $sigKey) {
    check(array_key_exists($sigKey, $signalRegistry), "signal registry contains '$sigKey'");
}
foreach ($signalRegistry as $sigKey => $sig) {
    check(isset($sig['label']) && is_string($sig['label']) && $sig['label'] !== '', "signal '$sigKey' has a non-empty label");
    check(isset($sig['source']) && is_string($sig['source']) && $sig['source'] !== '', "signal '$sigKey' has a non-empty source");
    check(isset($sig['caveat']) && is_string($sig['caveat']) && $sig['caveat'] !== '', "signal '$sigKey' has a non-empty caveat");
    check(isset($sig['platform']) && is_string($sig['platform']) && $sig['platform'] !== '', "signal '$sigKey' has a non-empty platform");
}

/* ── control areas: structural shape ──────────────────────────────────────────────────── */
$areas = compliance_control_areas();
check(is_array($areas) && count($areas) >= 28 && count($areas) <= 32, 'catalog has ~28-30 control areas (' . count($areas) . ' found)');

$requiredKeys = ['key', 'title', 'signals', 'refs', 'not_evidenced_reason', 'note'];
$seenKeys = [];
foreach ($areas as $area) {
    $areaKey = $area['key'] ?? '(missing key)';
    foreach ($requiredKeys as $rk) {
        check(array_key_exists($rk, $area), "area '$areaKey' has required key '$rk'");
    }
    check(is_string($area['key'] ?? null) && $area['key'] !== '', "area '$areaKey' has a non-empty string key");
    check(!in_array($area['key'], $seenKeys, true), "area key '$areaKey' is unique");
    $seenKeys[] = $area['key'];
    check(is_string($area['title'] ?? null) && $area['title'] !== '', "area '$areaKey' has a non-empty title");
    check(is_array($area['signals'] ?? null), "area '$areaKey' signals is an array");
    check(is_array($area['refs'] ?? null), "area '$areaKey' refs is an array");
}

/* ── structural invariant: empty signals <=> non-empty not_evidenced_reason (both directions,
 *   for EVERY area — the no-silent-drop property) ────────────────────────────────────────── */
foreach ($areas as $area) {
    $areaKey = $area['key'];
    $signalsEmpty = count($area['signals']) === 0;
    $reasonEmpty = trim((string)$area['not_evidenced_reason']) === '';
    if ($signalsEmpty) {
        check(!$reasonEmpty, "area '$areaKey' has empty signals => non-empty not_evidenced_reason");
    } else {
        check($reasonEmpty, "area '$areaKey' has non-empty signals => empty not_evidenced_reason");
    }
    // never both empty, never both filled (redundant with the above, kept explicit per spec)
    check(!($signalsEmpty && $reasonEmpty), "area '$areaKey' is not both signals-empty AND reason-empty (silent drop)");
    check(!(!$signalsEmpty && !$reasonEmpty), "area '$areaKey' is not both signals-filled AND reason-filled");
}

/* ── referential integrity: every signal key an area references exists in the registry ───── */
foreach ($areas as $area) {
    foreach ($area['signals'] as $sigKey) {
        check(array_key_exists($sigKey, $signalRegistry), "area '{$area['key']}' signal '$sigKey' exists in the signal registry (no dangling reference)");
    }
}

/* ── refs: every entry has a non-empty source; pci/cmmc carry no refs anywhere ────────────── */
foreach ($areas as $area) {
    foreach ($area['refs'] as $fwKey => $entries) {
        check(in_array($fwKey, ['hipaa', 'soc2', 'pci', 'cmmc'], true), "area '{$area['key']}' refs key '$fwKey' is a known framework");
        foreach ($entries as $entry) {
            check(isset($entry['id']) && is_string($entry['id']) && $entry['id'] !== '', "area '{$area['key']}' ref in '$fwKey' has a non-empty id");
            check(isset($entry['source']) && is_string($entry['source']) && $entry['source'] !== '', "area '{$area['key']}' ref in '$fwKey' has a non-empty source");
        }
    }
    check(!array_key_exists('pci', $area['refs']), "area '{$area['key']}' carries no 'pci' refs in the catalog (unsourced framework)");
    check(!array_key_exists('cmmc', $area['refs']), "area '{$area['key']}' carries no 'cmmc' refs in the catalog (unsourced framework)");
}

/* ── compliance_framework_refs(): the fail-closed gate, proven even when refs exist ───────── */
$maliciousArea = [
    'key' => 'test_area',
    'title' => 'Test area',
    'signals' => ['agents_enrolled'],
    'refs' => [
        'hipaa' => [['id' => 'H1', 'source' => 'src']],
        'soc2' => [['id' => 'S1', 'source' => 'src']],
        // Simulate refs existing for an unsourced framework, to prove the gate — not the absence
        // of data — is what blocks the mapping.
        'pci' => [['id' => 'P1', 'source' => 'src']],
        'cmmc' => [['id' => 'C1', 'source' => 'src']],
    ],
    'not_evidenced_reason' => '',
    'note' => '',
];
check(compliance_framework_refs($maliciousArea, 'hipaa', $frameworks) === [['id' => 'H1', 'source' => 'src']],
      'framework_refs returns hipaa refs (sourced => true)');
check(compliance_framework_refs($maliciousArea, 'soc2', $frameworks) === [['id' => 'S1', 'source' => 'src']],
      'framework_refs returns soc2 refs (sourced => true)');
check(compliance_framework_refs($maliciousArea, 'pci', $frameworks) === [],
      'framework_refs returns [] for pci even though the area HAS pci refs (fail-closed gate proven)');
check(compliance_framework_refs($maliciousArea, 'cmmc', $frameworks) === [],
      'framework_refs returns [] for cmmc even though the area HAS cmmc refs (fail-closed gate proven)');
check(compliance_framework_refs($maliciousArea, 'unknown_framework', $frameworks) === [],
      'framework_refs returns [] for an unknown framework key');

// Also verify against the real catalog: no area actually ships pci/cmmc refs, so the gate has
// nothing to hide behind in production data either.
foreach ($areas as $area) {
    check(compliance_framework_refs($area, 'pci', $frameworks) === [], "real catalog area '{$area['key']}': pci refs are [] via the gate");
    check(compliance_framework_refs($area, 'cmmc', $frameworks) === [], "real catalog area '{$area['key']}': cmmc refs are [] via the gate");
}

/* ── compliance_area_state(): the three cases ─────────────────────────────────────────────── */
$areaWithSignals = ['key' => 'x', 'title' => 'x', 'signals' => ['av_rtp', 'av_tamper'], 'refs' => [], 'not_evidenced_reason' => '', 'note' => ''];
$areaWithoutSignals = ['key' => 'y', 'title' => 'y', 'signals' => [], 'refs' => [], 'not_evidenced_reason' => 'no signal at all, and this says nothing about whether the control is in place', 'note' => ''];

check(compliance_area_state($areaWithoutSignals, []) === 'not_evidenced',
      'area with no mapped signals => not_evidenced, regardless of available signals');
check(compliance_area_state($areaWithoutSignals, ['av_rtp']) === 'not_evidenced',
      'area with no mapped signals => not_evidenced even when unrelated signals are available');
check(compliance_area_state($areaWithSignals, []) === 'unavailable',
      'area with mapped signals but none available => unavailable');
check(compliance_area_state($areaWithSignals, ['some_other_signal']) === 'unavailable',
      'area with mapped signals, none of which are in the available set => unavailable');
check(compliance_area_state($areaWithSignals, ['av_rtp']) === 'evidenced',
      'area with at least one mapped signal available => evidenced');
check(compliance_area_state($areaWithSignals, ['av_rtp', 'av_tamper']) === 'evidenced',
      'area with all mapped signals available => evidenced');

// Every not-evidenced catalog area stays not_evidenced no matter what is available (a signal bag
// can never satisfy an area with no mapped signals).
$allSignalKeys = array_keys($signalRegistry);
foreach ($areas as $area) {
    if (count($area['signals']) === 0) {
        check(compliance_area_state($area, $allSignalKeys) === 'not_evidenced',
              "area '{$area['key']}' stays not_evidenced even given every possible signal");
    } else {
        check(compliance_area_state($area, []) === 'unavailable',
              "area '{$area['key']}' is unavailable when no signals are present");
        check(compliance_area_state($area, $allSignalKeys) === 'evidenced',
              "area '{$area['key']}' is evidenced when all signals are present");
        check(in_array(compliance_area_state($area, $area['signals']), ['evidenced'], true),
              "area '{$area['key']}' is evidenced when exactly its own mapped signals are present");
    }
}

/* ── compliance_state_label(): never a verdict word, fails closed on unknown states ───────── */
check(compliance_state_label('evidenced') === 'Evidence present', "state_label('evidenced')");
check(compliance_state_label('not_evidenced') === 'Not evidenced by Milepost', "state_label('not_evidenced')");
check(compliance_state_label('unavailable') === 'Signal unavailable', "state_label('unavailable')");
check(compliance_state_label('bogus_state') === 'Not evidenced by Milepost', 'unknown state fails closed to the not-evidenced label, never to evidenced');
check(compliance_state_label('') === 'Not evidenced by Milepost', 'empty state string fails closed');

foreach (['evidenced', 'not_evidenced', 'unavailable', 'bogus', ''] as $s) {
    $label = compliance_state_label($s);
    $hits = scan_for_forbidden_words($label, $FORBIDDEN_PATTERNS, $ALLOWLIST_SENTENCES);
    check($hits === [], "state_label('$s') = '$label' contains no forbidden verdict word");
}

/* ── forbidden verdict-word scan over the whole catalog / registry / label surface ────────── */
$verdictSurface = array_merge(
    [compliance_evidence_label()],
    collect_strings($frameworks),
    collect_strings($signalRegistry),
    collect_strings($areas)
);
$totalHits = [];
foreach ($verdictSurface as $s) {
    $hits = scan_for_forbidden_words($s, $FORBIDDEN_PATTERNS, $ALLOWLIST_SENTENCES);
    foreach ($hits as $h) { $totalHits[] = $h . ' :: ' . $s; }
}
check($totalHits === [], 'no forbidden verdict word appears anywhere in frameworks/registry/catalog/label ('
    . count($totalHits) . ' hit(s)' . ($totalHits ? ': ' . implode(' | ', array_slice($totalHits, 0, 5)) : '') . ')');

/* ── every not_evidenced_reason states plainly that Milepost collects no signal, and that this
 *   says nothing about whether the control is actually in place ─────────────────────────────── */
foreach ($areas as $area) {
    if (trim($area['not_evidenced_reason']) === '') {
        continue;
    }
    $reason = $area['not_evidenced_reason'];
    check(stripos($reason, 'no') !== false && (stripos($reason, 'signal') !== false || stripos($reason, 'collects') !== false),
          "area '{$area['key']}' reason states Milepost collects no signal");
    check(stripos($reason, 'says nothing about') !== false,
          "area '{$area['key']}' reason states this says nothing about whether the control is actually in place");
}

/* ── purity spot-check: the functions are callable repeatedly with no side effects, and this
 *   file never defined db()/cfg()/e() — proving the lib under test did not either ─────────── */
check(!function_exists('db'), 'lib/compliance.php never defines db() (purity)');
check(!function_exists('cfg'), 'lib/compliance.php never defines cfg() (purity)');

/* ── result ───────────────────────────────────────────────────────────────────────────── */
echo "\n";
if ($fail === 0) {
    echo "PHASE 6.3B COMPLIANCE PACK TESTS PASSED\n";
    echo "($pass checks passed)\n";
} else {
    echo "FAILED ($pass passed, $fail failed)\n";
}
exit($fail === 0 ? 0 : 1);
