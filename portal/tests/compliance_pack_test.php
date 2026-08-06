<?php
/**
 * Phase 6.3 slice 2 (6.3b) — compliance evidence pack core: portal unit tests. CLI only. HERMETIC
 * and DB-FREE.
 *
 *   php portal/tests/compliance_pack_test.php
 *
 * lib/compliance.php is pure, so this requires the REAL file and exercises it directly: the fixed
 * evidence label, referential integrity of the catalog against the signal registry, the
 * no-silent-drop invariant (every area has exactly one of signals[] or a >=40-char
 * not_evidenced_reason), the three-state resolution fold, the fail-closed framework gate (PCI/CMMC
 * and unknown frameworks never carry a mapping), the fail-closed state label, and a scan for
 * verdict language across every string the lib returns.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/compliance.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

$NOW = 1750000000; // fixed for determinism (unused directly here; kept for parity with sibling suites)

/* ── A. The fixed evidence label — verbatim, em dash. ────────────────────────────────────────── */
t('A1: evidence label is exact', compliance_evidence_label() === "Evidence for review \xE2\x80\x94 not a compliance assessment");

/* ── B. Framework registry: HIPAA + SOC2 sourced, PCI + CMMC unsourced. ─────────────────────────── */
$frameworks = compliance_frameworks();
t('B1: hipaa sourced', ($frameworks['hipaa']['sourced'] ?? null) === true);
t('B2: soc2 sourced', ($frameworks['soc2']['sourced'] ?? null) === true);
t('B3: pci NOT sourced', ($frameworks['pci']['sourced'] ?? null) === false);
t('B4: cmmc NOT sourced', ($frameworks['cmmc']['sourced'] ?? null) === false);
foreach ($frameworks as $key => $fw) {
    t("B5[$key]: has a non-empty source_note", trim((string)($fw['source_note'] ?? '')) !== '');
}

/* ── C. Referential integrity of the catalog against the signal registry. ──────────────────────── */
$registry = compliance_signal_registry();
$areas = compliance_control_areas();
t('C0: catalog is non-trivially sized', count($areas) >= 20);

$seenKeys = [];
$evidencedAreaCount = 0;
$notEvidencedAreaCount = 0;
foreach ($areas as $area) {
    $key = (string)($area['key'] ?? '');
    t("C1[$key]: unique key", !isset($seenKeys[$key]));
    $seenKeys[$key] = true;

    $signals = is_array($area['signals'] ?? null) ? $area['signals'] : null;
    t("C2[$key]: signals is an array", $signals !== null);
    foreach ($signals ?? [] as $sk) {
        t("C3[$key/$sk]: signal id exists in the registry", array_key_exists($sk, $registry));
    }

    $reason = (string)($area['not_evidenced_reason'] ?? '');
    $hasSignals = ($signals ?? []) !== [];
    $hasReason = mb_strlen($reason) >= 40;
    t("C4[$key]: exactly one of signals[] non-empty OR reason >= 40 chars, never both, never neither",
        $hasSignals xor $hasReason);
    if ($hasSignals) $evidencedAreaCount++; else $notEvidencedAreaCount++;

    foreach (['hipaa', 'soc2'] as $fwKey) {
        foreach (($area['refs'][$fwKey] ?? []) as $ref) {
            t("C5[$key/$fwKey]: ref has a non-empty source", trim((string)($ref['source'] ?? '')) !== '');
            t("C6[$key/$fwKey]: ref has a non-empty id", trim((string)($ref['id'] ?? '')) !== '');
        }
    }
    // PCI and CMMC are unsourced: the catalog itself must carry no refs for them (belt and braces —
    // compliance_framework_refs() enforces this again at read time regardless).
    t("C7[$key]: no pci refs in the catalog", !array_key_exists('pci', $area['refs'] ?? []));
    t("C8[$key]: no cmmc refs in the catalog", !array_key_exists('cmmc', $area['refs'] ?? []));
}
t('C9: at least one evidenced-capable area', $evidencedAreaCount > 0);
t('C10: at least one permanently not-evidenced area', $notEvidencedAreaCount > 0);

/* ── D. Three-state resolution: empty bag. ──────────────────────────────────────────────────────── */
$emptyBagStates = [];
foreach ($areas as $area) $emptyBagStates[] = compliance_area_state($area, []);
t('D1: empty bag never yields evidenced', !in_array('evidenced', $emptyBagStates, true));
t('D2: empty bag yields only unavailable/not_evidenced', count(array_diff($emptyBagStates, ['unavailable', 'not_evidenced'])) === 0);

/* ── E. Three-state resolution: full bag (every registry key present) can never satisfy a
        not-evidenced area — there is no path from not_evidenced to evidenced. ─────────────────────── */
$fullBag = array_keys($registry);
foreach ($areas as $area) {
    $signals = is_array($area['signals'] ?? null) ? $area['signals'] : [];
    $state = compliance_area_state($area, $fullBag);
    if ($signals === []) {
        t('E1[' . $area['key'] . ']: no-signal area stays not_evidenced even with a full signal bag', $state === 'not_evidenced');
    } else {
        t('E2[' . $area['key'] . ']: signal-bearing area is evidenced with a full signal bag', $state === 'evidenced');
    }
}

/* Partial bag: an area is 'unavailable' only when it has mapped signals but none are present. */
t('E3: unavailable when signals are mapped but absent', compliance_area_state(
    ['signals' => ['av_rtp', 'av_sig_age']], ['some_other_signal']
) === 'unavailable');
t('E4: evidenced when at least one mapped signal is present', compliance_area_state(
    ['signals' => ['av_rtp', 'av_sig_age']], ['av_sig_age']
) === 'evidenced');
t('E5: not_evidenced when signals key is missing entirely', compliance_area_state([], []) === 'not_evidenced');

/* ── F. Fail-closed framework gate. ─────────────────────────────────────────────────────────────── */
$malwareArea = null;
foreach ($areas as $a) { if ($a['key'] === 'malware_protection') { $malwareArea = $a; break; } }
t('F0: found the malware_protection fixture area', $malwareArea !== null);
t('F1: hipaa (sourced) returns refs', compliance_framework_refs($malwareArea, 'hipaa', $frameworks) !== []);
t('F2: soc2 (sourced) returns refs', compliance_framework_refs($malwareArea, 'soc2', $frameworks) !== []);
t('F3: pci (unsourced) returns NO refs', compliance_framework_refs($malwareArea, 'pci', $frameworks) === []);
t('F4: cmmc (unsourced) returns NO refs', compliance_framework_refs($malwareArea, 'cmmc', $frameworks) === []);
t('F5: unknown framework key returns NO refs (never a default)', compliance_framework_refs($malwareArea, 'nonexistent', $frameworks) === []);
t('F6: empty framework key returns NO refs', compliance_framework_refs($malwareArea, '', $frameworks) === []);

/* ── G. compliance_state_label(): fail-closed for unknown states. ──────────────────────────────── */
t('G1: evidenced label', compliance_state_label('evidenced') === 'Evidence present');
t('G2: not_evidenced label', compliance_state_label('not_evidenced') === 'Not evidenced by Milepost');
t('G3: unavailable label', compliance_state_label('unavailable') === 'Signal unavailable');
t('G4: unknown state fails closed to not-evidenced, never to evidenced', compliance_state_label('bogus') === 'Not evidenced by Milepost');
t('G5: empty-string state fails closed', compliance_state_label('') === 'Not evidenced by Milepost');

/* ── H. No percentages, no ratios, no scores anywhere in the lib's output surface. ─────────────── */
$verdictSurface = compliance_evidence_label() . "\n";
foreach ($frameworks as $fw) { $verdictSurface .= ($fw['name'] ?? '') . ' ' . ($fw['source_note'] ?? '') . "\n"; }
foreach (['evidenced', 'not_evidenced', 'unavailable', 'bogus'] as $st) { $verdictSurface .= compliance_state_label($st) . "\n"; }
foreach ($registry as $sig) { $verdictSurface .= ($sig['label'] ?? '') . ' ' . ($sig['caveat'] ?? '') . "\n"; }
foreach ($areas as $area) {
    $verdictSurface .= ($area['title'] ?? '') . ' ' . ($area['note'] ?? '') . ' ' . ($area['not_evidenced_reason'] ?? '') . "\n";
}
t('H1: no percent sign anywhere in the verdict surface', strpos($verdictSurface, '%') === false);
t('H2: no bare "percent" word', preg_match('/\bpercent/i', $verdictSurface) !== 1);
t('H3: no "score" word', preg_match('/\bscore\b/i', $verdictSurface) !== 1);
t('H4: no "grade" word', preg_match('/\bgrade\b/i', $verdictSurface) !== 1);
t('H5: no "rating" word', preg_match('/\brating\b/i', $verdictSurface) !== 1);
t('H6: no "certif" fragment', preg_match('/\bcertif/i', $verdictSurface) !== 1);
t('H7: no bare "compliant"/"non-compliant"', preg_match('/\bnon-?compliant\b/i', $verdictSurface) !== 1
    && preg_match('/\bcompliant\b/i', $verdictSurface) !== 1);
t('H8: no "pass/fail" verdict words', preg_match('/\bpass(ed|ing|es)?\b/i', $verdictSurface) !== 1
    && preg_match('/\bfail(ed|ing|s|ure)?\b/i', $verdictSurface) !== 1);
t('H9: no "attest"/"assurance"/"validated" verdict words', preg_match('/\battest/i', $verdictSurface) !== 1
    && preg_match('/\bassur(ed|ance)\b/i', $verdictSurface) !== 1
    && preg_match('/\bvalidat(ed|ion)\b/i', $verdictSurface) !== 1);

echo "\n";
if ($FAIL > 0) { echo "PHASE 6.3B COMPLIANCE PACK TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "PHASE 6.3B COMPLIANCE PACK TESTS PASSED: all $PASS checks passed.\n";
