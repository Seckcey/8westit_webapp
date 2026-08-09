<?php
/**
 * Phase 4A.7 — approval coverage roll-up (read-only): portal unit tests. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/phase4a7_approval_rollup_test.php
 *
 * DB-free, web-server-free, and ISOLATED FROM THE CHECKOUT. It builds a unique private portal tree beneath
 * the OS temporary directory, copies the ACTUAL current bootstrap.php + automation_approval.php +
 * automation_rollup.php into it, and writes a test-only config.php INSIDE that private tree pointing at an
 * UNREACHABLE database. It never creates, modifies, requires, reads, or deletes the checkout's real
 * portal/config/config.php.
 *
 * The roll-up logic lives in PURE helpers (per-kind items over injected rows + decisions, counting, label
 * mapping), proven here with injected fixtures covering every state — approved-current, stale-fingerprint
 * after edit, rejected, unreviewed, AI-blocked — and NO database. The DB-backed loader is proven to FAIL
 * CLOSED against the unreachable fixture DB (a query attempt fails, so data_available=false — never silent
 * coverage). Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a7-';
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
foreach (['bootstrap.php', 'tenancy.php', 'automation_approval.php', 'automation_rollup.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}

/* Unreachable DB placeholder — never a credential (127.0.0.1:1 refuses instantly; obvious fakes; empty pass). */
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p4a7_unreachable', 'user' => 'mp_p4a7_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "could not write the fixture config\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/automation_rollup.php';   // the COPY (pulls in the bootstrap + approval copies)

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── Fixtures: one script per state + subjects referencing them. ───────────────────────────────────── */
$mk = static function (int $id, array $over = []): array {
    return array_merge([
        'id' => $id, 'name' => 'Script ' . $id, 'language' => 'powershell', 'platform' => 'powershell',
        'risk_level' => 'low', 'generated_by_ai' => 0, 'review_required' => 0, 'ai_review_status' => 'none',
        'version' => 1, 'body' => "Write-Output 's$id'",
    ], $over);
};
$sApproved   = $mk(1);                                    // approved for the exact current fingerprint
$sStale      = $mk(2);                                    // approved for an OLDER fingerprint (edited since)
$sRejected   = $mk(3);                                    // rejected for the current fingerprint
$sUnreviewed = $mk(4);                                    // no decisions at all
$sAiBlocked  = $mk(5, ['generated_by_ai' => 1, 'review_required' => 1, 'ai_review_status' => 'pending']);
$scripts = [$sApproved, $sStale, $sRejected, $sUnreviewed, $sAiBlocked];

$dec = static fn (int $id, string $fp, string $d): array => ['id' => $id, 'fingerprint' => $fp, 'decision' => $d];
$fpA   = automation_approval_script_fingerprint($sApproved);
$fpAi  = automation_approval_script_fingerprint($sAiBlocked);
// The stale script's approval is bound to the fingerprint of its pre-edit revision (version 0 body variant).
$fpStaleOld = automation_approval_script_fingerprint(array_merge($sStale, ['version' => 0]));

$scriptDecisions = [
    1 => [$dec(1, $fpA, 'approved')],
    2 => [$dec(2, $fpStaleOld, 'approved')],              // stale — never authorizes the current revision
    3 => [$dec(3, automation_approval_script_fingerprint($sRejected), 'rejected')],
    // 4: no decisions key at all → treated as storage-unavailable (fail closed), proven separately below
    5 => [$dec(5, $fpAi, 'approved')],                    // operator-approved but AI review still pending
];

/* ── 1. PURE script roll-up: one item per script, correct state per fixture. ───────────────────────── */
// Give script 4 an explicit empty decision list so it is genuinely "unreviewed" (not storage-unavailable).
$decAll = $scriptDecisions + [4 => []];
$items  = automation_rollup_script_items($scripts, $decAll);
t('script roll-up yields one item per script', count($items) === 5);
$byId = [];
foreach ($items as $it) { $byId[$it['id']] = $it; }
t('approved-current script => approved',  $byId[1]['state'] === MP_APPROVAL_APPROVED);
t('edited-since-approval script => stale', $byId[2]['state'] === MP_APPROVAL_STALE);
t('rejected-current script => rejected',  $byId[3]['state'] === MP_APPROVAL_REJECTED);
t('no-decision script => unreviewed',     $byId[4]['state'] === MP_APPROVAL_UNREVIEWED);
t('AI script awaiting AI review => ai_review_required even when operator-approved', $byId[5]['state'] === MP_APPROVAL_AI_REVIEW);
t('a script id MISSING from the decisions map fails closed as storage_unavailable',
    $byId[4] && automation_rollup_script_items([$sUnreviewed], $scriptDecisions)[0]['state'] === MP_APPROVAL_STORAGE);
t('null decisions for a script fail closed as storage_unavailable',
    automation_rollup_script_items([$sApproved], [1 => null])[0]['state'] === MP_APPROVAL_STORAGE);
t('script roll-up items expose only id/name/state/label (no body/fingerprint/decision)',
    count($byId[1]) === 4 && !isset($byId[1]['body'], $byId[1]['fingerprint'], $byId[1]['decision']));

/* ── 2. Labels map to the fixed safe Phase 4A.4 label set. ─────────────────────────────────────────── */
foreach ($byId as $id => $it) {
    t("script $id label matches automation_approval_label", $it['label'] === automation_approval_label($it['state']));
}

/* ── 3. PURE counts: per-state and per-label, fixed order, only non-zero. ──────────────────────────── */
$counts = automation_rollup_counts($items);
t('counts: total is the item count', $counts['total'] === 5);
t('counts: one of each fixture state', $counts['states'] === [
    MP_APPROVAL_APPROVED => 1, MP_APPROVAL_REJECTED => 1, MP_APPROVAL_UNREVIEWED => 1,
    MP_APPROVAL_STALE => 1, MP_APPROVAL_AI_REVIEW => 1,
]);
t('counts: labels mirror the states', $counts['labels'] === [
    'Approved' => 1, 'Rejected' => 1, 'Not reviewed' => 1, 'Changed since approval' => 1, 'AI review required' => 1,
]);
t('counts: empty items => zero total and no states', automation_rollup_counts([]) === ['total' => 0, 'states' => [], 'labels' => []]);
// Storage-unavailable states surface in the counts (coverage never silently drops an unavailable item).
$withStorage = automation_rollup_counts(automation_rollup_script_items([$sApproved, $sUnreviewed], [1 => null, 4 => null]));
t('counts: storage-unavailable items are counted, not dropped',
    $withStorage['total'] === 2 && ($withStorage['states'][MP_APPROVAL_STORAGE] ?? 0) === 2);

/* ── 4. PURE subject roll-up: the EFFECTIVE state combines the subject AND its referenced script. ───── */
$schedApprovedSubj = ['id' => 11, 'script_id' => 1, 'name' => 'Nightly', 'scope_type' => 'global', 'scope_id' => null,
                      'recurrence' => 'daily', 'at_time' => '02:00:00', 'dow' => null, 'interval_min' => null];
$schedUnreviewed   = ['id' => 12, 'script_id' => 1, 'name' => 'Weekly', 'scope_type' => 'global', 'scope_id' => null,
                      'recurrence' => 'daily', 'at_time' => '03:00:00', 'dow' => null, 'interval_min' => null];
$schedBadRef       = ['id' => 13, 'script_id' => 3, 'name' => 'Bad ref', 'scope_type' => 'global', 'scope_id' => null,
                      'recurrence' => 'daily', 'at_time' => '04:00:00', 'dow' => null, 'interval_min' => null];
$schedMissingRef   = ['id' => 14, 'script_id' => 99, 'name' => 'Missing ref', 'scope_type' => 'global', 'scope_id' => null,
                      'recurrence' => 'daily', 'at_time' => '05:00:00', 'dow' => null, 'interval_min' => null];
$scriptsById = [];
foreach ($scripts as $s) { $scriptsById[$s['id']] = $s; }
$fpSched11 = automation_approval_schedule_fingerprint($schedApprovedSubj, $fpA);
$subjDecisions = [11 => [$dec(21, $fpSched11, 'approved')], 12 => [], 13 => [], 14 => []];

$subjItems = automation_rollup_subject_items('schedule', [$schedApprovedSubj, $schedUnreviewed, $schedBadRef, $schedMissingRef],
                                             $scriptsById, $subjDecisions, $decAll);
$sById = [];
foreach ($subjItems as $it) { $sById[$it['id']] = $it; }
t('schedule: subject + script both approved => approved', $sById[11]['state'] === MP_APPROVAL_APPROVED);
t('schedule: subject unreviewed => unreviewed (even with an approved script)', $sById[12]['state'] === MP_APPROVAL_UNREVIEWED);
t('schedule: subject approved-shape but referenced script rejected => script blocks (rejected)',
    automation_rollup_subject_items('schedule', [$schedBadRef], $scriptsById,
        [13 => [$dec(22, automation_approval_schedule_fingerprint($schedBadRef, automation_approval_script_fingerprint($sRejected)), 'approved')]],
        $decAll)[0]['state'] === MP_APPROVAL_REJECTED);
t('schedule: unreviewed subject with a rejected script surfaces the SUBJECT state first (unreviewed)',
    $sById[13]['state'] === MP_APPROVAL_UNREVIEWED);
t('schedule: referencing an absent script fails closed as missing_reference', $sById[14]['state'] === MP_APPROVAL_MISSING_REFERENCE);
t('schedule: missing subject decisions key fails closed as storage_unavailable',
    automation_rollup_subject_items('schedule', [$schedUnreviewed], $scriptsById, [], $decAll)[0]['state'] === MP_APPROVAL_STORAGE);
t('subject roll-up: an invalid kind yields no items', automation_rollup_subject_items('device', [$schedApprovedSubj], $scriptsById, $subjDecisions, $decAll) === []);
t('schedule roll-up items expose only id/name/state/label', count($sById[11]) === 4 && !isset($sById[11]['fingerprint']));

// Automations use their own fingerprint inputs (rule/severity/limits) but the same effective-state rules.
$auto = ['id' => 21, 'script_id' => 1, 'name' => 'Low disk', 'match_rule' => 'disk', 'match_severity' => 'warning',
         'scope_type' => 'global', 'scope_id' => null, 'cooldown_min' => 60, 'max_per_day' => 10];
$autoItems = automation_rollup_subject_items('automation', [$auto], $scriptsById, [21 => []], $decAll);
t('automation: unreviewed => unreviewed', $autoItems[0]['state'] === MP_APPROVAL_UNREVIEWED);
$fpAuto = automation_approval_automation_fingerprint($auto, $fpA);
t('automation: approved current fingerprint + approved script => approved',
    automation_rollup_subject_items('automation', [$auto], $scriptsById, [21 => [$dec(31, $fpAuto, 'approved')]], $decAll)[0]['state'] === MP_APPROVAL_APPROVED);
// Editing the referenced SCRIPT after the automation's approval makes the automation stale (script fp is bound).
$decAllEditedScript = $decAll;
$sApprovedEdited = array_merge($sApproved, ['version' => 2]);
$scriptsByIdEdited = $scriptsById; $scriptsByIdEdited[1] = $sApprovedEdited;
$decAllEditedScript[1] = [$dec(1, automation_approval_script_fingerprint($sApprovedEdited), 'approved')]; // script re-approved
t('automation: editing the referenced script after approval => automation stale (version binding)',
    automation_rollup_subject_items('automation', [$auto], $scriptsByIdEdited, [21 => [$dec(31, $fpAuto, 'approved')]], $decAllEditedScript)[0]['state'] === MP_APPROVAL_STALE);

/* ── 5. Per-kind counts over the subject fixtures. ─────────────────────────────────────────────────── */
$subjCounts = automation_rollup_counts($subjItems);
t('schedule counts: total 4 with approved/unreviewed/missing_reference',
    $subjCounts['total'] === 4 && ($subjCounts['states'][MP_APPROVAL_APPROVED] ?? 0) === 1
    && ($subjCounts['states'][MP_APPROVAL_UNREVIEWED] ?? 0) === 2
    && ($subjCounts['states'][MP_APPROVAL_MISSING_REFERENCE] ?? 0) === 1);

/* ── 6. Coverage copy never claims readiness: labels carry no 'safe/healthy/production-ready' synonyms. */
foreach (array_merge($items, $subjItems, $autoItems) as $it) {
    t("label '{$it['label']}' never implies production readiness",
        stripos($it['label'], 'production-ready') === false && stripos($it['label'], 'healthy') === false
        && stripos($it['label'], 'safe') === false && stripos($it['label'], 'ready') === false);
}

/* ── 7. The DB-backed loader FAILS CLOSED against the unreachable fixture DB. ──────────────────────── */
t('rollup_load() on an unreachable DB => null (fail closed)', automation_rollup_load() === null);
$agg = automation_rollup();
t('rollup() on an unreachable DB => data_available=false', $agg['data_available'] === false);
t('rollup() unavailable => empty per-kind counts for all three kinds',
    isset($agg['kinds']['script'], $agg['kinds']['schedule'], $agg['kinds']['automation'])
    && $agg['kinds']['script'] === ['total' => 0, 'states' => [], 'labels' => [], 'items' => []]
    && $agg['kinds']['schedule'] === ['total' => 0, 'states' => [], 'labels' => [], 'items' => []]
    && $agg['kinds']['automation'] === ['total' => 0, 'states' => [], 'labels' => [], 'items' => []]);
// The aggregate structure is exactly the presentation-safe shape (no extra keys, no bodies/fingerprints).
t('rollup() aggregate exposes only data_available + kinds', count($agg) === 2 && isset($agg['data_available'], $agg['kinds']));

/* ── 8. The pure helpers touch no database: they must work identically with the DB unreachable (they do —
      every check above ran against the unreachable fixture DB), and the loader's null is the ONLY failure
      signal (never an exception, never a driver message). ───────────────────────────────────────────── */
$threw = false;
try { $r = automation_rollup(); } catch (Throwable $e) { $threw = true; }
t('rollup() never throws on DB failure (fail closed, no driver message)', !$threw && $r['data_available'] === false);

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A.7 APPROVAL ROLL-UP TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A.7 APPROVAL ROLL-UP TESTS PASSED: all $PASS checks passed.\n";
exit(0);
