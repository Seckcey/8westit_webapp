<?php
/**
 * Milepost — Phase 4A.7: Approval coverage roll-up (read-only).
 *
 * Answers one question truthfully: how much of the script library / scheduled scripts / event automations is
 * actually approved under the version-bound Phase 4A.4 system — so the readiness panel can show real coverage
 * instead of only "gate_on_unverified". This is APPROVAL COVERAGE REPORTING ONLY: an "Approved" count is one
 * prerequisite among several (master switch, individual enablement, AI review). It never means anything is
 * turned on, runnable, safe, healthy, or production-ready, and this module changes nothing — it enables no
 * feature, queues no work, writes nothing, and contacts no endpoint or AI provider.
 *
 * SAFETY MODEL (fail closed):
 *   - The PURE helpers take injected rows + decision lists and compute states exclusively through the Phase
 *     4A.4 helpers (automation_approval_script_state / _subject_state / _effective_state / _label). They
 *     contain no DB access and re-implement no approval policy.
 *   - The DB-backed loader returns null (data unavailable → treated as unverified) on ANY query failure,
 *     and its output contains ONLY ids, names, and state labels/counts — never a script body, fingerprint,
 *     decision note, config value, or driver error.
 */
declare(strict_types=1);
require_once __DIR__ . '/automation_approval.php';
require_once __DIR__ . '/tenancy.php';   // Phase 7 / T-1: the scoping seam

/* ── PURE roll-up over injected data (no DB). ──────────────────────────────────────────────────────── */

/**
 * PURE: per-script roll-up items from injected rows. $decisionsById maps script id => its full decision list
 * (arrays with id/fingerprint/decision) or null when approval storage is unavailable for it; a MISSING key is
 * treated as null (fail closed — storage unavailable, never "unreviewed"). Each returned item is
 * ['id'=>int,'name'=>string,'state'=>string,'label'=>string] — safe for presentation (no body/fingerprint).
 */
function automation_rollup_script_items(array $scripts, array $decisionsById, ?array $standing = null): array
{
    $items = [];
    foreach ($scripts as $s) {
        if (!is_array($s)) continue;
        $id    = (int)($s['id'] ?? 0);
        $state = automation_approval_script_state($s, $decisionsById[$id] ?? null, $standing, $source);
        $items[] = ['id' => $id, 'name' => (string)($s['name'] ?? ''), 'state' => $state,
                    'label' => automation_approval_label($state, $source)];
    }
    return $items;
}

/**
 * PURE: per-schedule / per-automation roll-up items from injected rows. Each item reports the EFFECTIVE
 * state (its own decision state combined with its referenced script's state), so coverage can never
 * over-report an item whose script is rejected/unreviewed/stale/AI-blocked/missing. $scriptsById maps script
 * id => the injected script row; a schedule/automation referencing an absent script fails closed as
 * missing_reference. $subjectDecisionsById / $scriptDecisionsById map id => decision list or null (storage
 * unavailable; a missing key is treated as null — fail closed). Items carry only id/name/state/label.
 */
function automation_rollup_subject_items(string $kind, array $subjects, array $scriptsById, array $subjectDecisionsById, array $scriptDecisionsById, ?array $standing = null): array
{
    if (!in_array($kind, ['schedule', 'automation'], true)) return [];
    $items = [];
    foreach ($subjects as $sub) {
        if (!is_array($sub)) continue;
        $id       = (int)($sub['id'] ?? 0);
        $scriptId = (int)($sub['script_id'] ?? 0);
        $script   = $scriptsById[$scriptId] ?? null;
        $scriptDecisions = $scriptDecisionsById[$scriptId] ?? null;
        $subjState = automation_approval_subject_state($kind, $sub, $script, $subjectDecisionsById[$id] ?? null, $standing, $itemSource, $scriptDecisions);
        $scrState  = automation_approval_script_state($script, $scriptDecisions, $standing, $scriptSource);
        $state     = automation_approval_effective_state($subjState, $scrState);
        $label = automation_approval_label($state, $itemSource === 'standing' ? $itemSource : $scriptSource);
        if ($state === MP_APPROVAL_APPROVED && $itemSource !== $scriptSource) {
            $label .= $scriptSource === 'standing' ? ' (script only)' : ' (fix only)';
        }
        $items[] = ['id' => $id, 'name' => (string)($sub['name'] ?? ''), 'state' => $state, 'label' => $label];
    }
    return $items;
}

/**
 * PURE: fold roll-up items into presentation counts. Returns
 * ['total'=>int, 'states'=>[state=>count], 'labels'=>[label=>count]] with only non-zero counts, keyed in the
 * fixed Phase 4A.4 state order so the display is deterministic.
 */
function automation_rollup_counts(array $items): array
{
    $states = [];
    foreach ($items as $it) {
        $st = (string)($it['state'] ?? '');
        $states[$st] = ($states[$st] ?? 0) + 1;
    }
    $orderedStates = [];
    $orderedLabels = [];
    foreach (automation_approval_states() as $st) {
        if (isset($states[$st])) { $orderedStates[$st] = $states[$st]; $orderedLabels[automation_approval_label($st)] = $states[$st]; }
        unset($states[$st]);
    }
    foreach ($states as $st => $n) {   // unknown states last (fail-safe visibility, never dropped)
        $orderedStates[$st] = $n;
        $orderedLabels[automation_approval_label($st)] = ($orderedLabels[automation_approval_label($st)] ?? 0) + $n;
    }
    $policyLabel = automation_approval_label(MP_APPROVAL_APPROVED, 'standing');
    $personLabel = automation_approval_label(MP_APPROVAL_APPROVED);
    $displayCounts = array_count_values(array_column($items, 'label'));
    foreach ([$policyLabel, $policyLabel . ' (script only)', $policyLabel . ' (fix only)'] as $label) {
        $covered = $displayCounts[$label] ?? 0;
        if ($covered === 0) continue;
        $orderedLabels[$personLabel] -= $covered;
        if (!$orderedLabels[$personLabel]) unset($orderedLabels[$personLabel]);
        $orderedLabels[$label] = $covered;
    }
    return ['total' => count($items), 'states' => $orderedStates, 'labels' => $orderedLabels];
}

/* ── DB-backed loader (fail closed; never exposes bodies/fingerprints/notes). ──────────────────────── */

/**
 * Load the whole library + schedules + automations + every approval decision and compute the per-kind
 * roll-up. Returns null on ANY query failure (missing tables, unreachable DB — the caller treats the data as
 * unavailable, i.e. everything is effectively unverified). The returned structure contains ONLY ids, names,
 * states, labels, and counts: script bodies, fingerprints, decision notes, and config never leave this
 * function. Read-only; performs no writes.
 */
function automation_rollup_load(): ?array
{
    try {
        $pdo = db();
        $tid = tenant_require();
        $scripts    = tenant_query($pdo, 'SELECT * FROM scripts WHERE tenant_id IS NULL OR tenant_id = ?', [$tid])->fetchAll();
        $schedules  = tenant_query($pdo, 'SELECT * FROM script_schedules WHERE tenant_id = ?', [$tid])->fetchAll();
        $automations = tenant_query($pdo, 'SELECT * FROM automations WHERE tenant_id = ?', [$tid])->fetchAll();
        $standing = automation_approval_display_policy();
        $enabled = $standing !== null && automation_standing_ceiling($standing) !== null;
        if ($enabled) $automations = self_healing_v2_policy_attach_many($pdo, $automations);
        // Only what the state layer needs — never the operator note.
        $decRows    = tenant_query($pdo, 'SELECT id, subject_type, subject_id, fingerprint, decision FROM automation_approval_decisions WHERE tenant_id = ? ORDER BY id', [$tid])->fetchAll();
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        // NOT a data-availability failure. Returning null here renders a plausible "approval coverage
        // unavailable" panel with zero counts, HTTP 200 and no error — the silent wrong-but-plausible
        // default the seam exists to prevent. Real driver failures still fail closed below.
        throw $e;
    } catch (Throwable $e) {
        return null;   // fail closed — never a driver message
    }

    $decisions = ['script' => [], 'schedule' => [], 'automation' => []];
    if ($enabled) {
        // The full decision query succeeded. An empty range is an unreviewed item eligible for evaluation.
        foreach (['script' => $scripts, 'schedule' => $schedules, 'automation' => $automations] as $kind => $rows) {
            $decisions[$kind] = array_fill_keys(array_column($rows, 'id'), []);
        }
    }
    foreach ($decRows as $d) {
        $type = (string)($d['subject_type'] ?? '');
        if (!isset($decisions[$type])) continue;
        $decisions[$type][(int)($d['subject_id'] ?? 0)][] = $d;
    }

    $scriptsById = [];
    foreach ($scripts as $s) { $scriptsById[(int)($s['id'] ?? 0)] = $s; }

    $kinds = [];
    $kinds['script'] = automation_rollup_script_items($scripts, $decisions['script'], $standing);
    foreach (['schedule' => $schedules, 'automation' => $automations] as $kind => $rows) {
        $kinds[$kind] = automation_rollup_subject_items($kind, $rows, $scriptsById, $decisions[$kind], $decisions['script'], $standing);
    }

    $out = [];
    foreach (['script', 'schedule', 'automation'] as $kind) {
        $out[$kind] = automation_rollup_counts($kinds[$kind]) + ['items' => $kinds[$kind]];
    }
    return $out;
}

/**
 * The presentation-safe aggregate for the readiness panel:
 *   ['data_available' => bool,
 *    'kinds' => ['script'|'schedule'|'automation' =>
 *                  ['total'=>int, 'states'=>[state=>count], 'labels'=>[label=>count],
 *                   'items'=>[['id'=>int,'name'=>string,'state'=>string,'label'=>string], ...]]]]
 * data_available=false (empty counts) whenever the loader failed — the panel must then say the approval
 * status is unavailable and treated as unverified, never imply coverage. This reports APPROVAL COVERAGE only;
 * it never claims production readiness.
 */
function automation_rollup(): array
{
    $blank = ['total' => 0, 'states' => [], 'labels' => [], 'items' => []];
    $loaded = automation_rollup_load();
    if ($loaded === null) {
        return ['data_available' => false, 'kinds' => ['script' => $blank, 'schedule' => $blank, 'automation' => $blank]];
    }
    return ['data_available' => true, 'kinds' => $loaded];
}
