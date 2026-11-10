<?php
/**
 * Milepost — Phase 4A.3: Automation Safety Inventory (read-only review packet).
 *
 * A single PURE, deterministic snapshot builder for the read-only automation_review.php page. It lets an
 * authenticated operator understand the CURRENT automation configuration — what is contained, what is
 * execution-capable, what is broad, what is still unreviewed — BEFORE any future, separately-approved
 * controlled activation. It is a REVIEW surface, not an approval system and not an activation workflow.
 *
 * HONEST + SAFE BY CONSTRUCTION:
 *   - automation_review_snapshot() performs NO database, network, filesystem, or logging I/O and mutates
 *     nothing. Every input is INJECTED, so the page (which gathers via the existing list/read functions) and
 *     the tests (which pass fixtures) share one code path with no DB.
 *   - It does not re-implement schedule or event MATCHING, and it changes no execution engine. It only reads
 *     the same NON-SECRET gate booleans the readiness panel already uses (via phase4_gate_is_on() and
 *     scheduled_scripts_enabled(), the single source of truth for those gates).
 *   - It builds its output field-by-field from a WHITELIST. A raw config array, a script body, a command
 *     payload, a credential/token/secret, enrollment data, or a provider diagnostic can never leave through
 *     it — even if such a field is present (or maliciously injected) on an input row, it is simply never read.
 *   - production_ready is hard-coded false. A switch being on is an operational state, never Phase 4A approval.
 */
declare(strict_types=1);
require_once __DIR__ . '/automation.php';   // phase4_gate_is_on(), scheduled_scripts_enabled() — pure gates

/** The recent-history bound for the review page — never shows more than this many rows. */
if (!defined('MP_AUTOMATION_REVIEW_RECENT_LIMIT')) define('MP_AUTOMATION_REVIEW_RECENT_LIMIT', 30);

/**
 * PURE row containment verdict, shared by schedules and event automations.
 *
 *   enabled=false                 → 'individually_off'            (row is Off, whatever the gate)
 *   enabled=true  + gate off      → 'contained_by_master_switch'  (cannot run while the master switch is off)
 *   enabled=true  + gate on       → 'execution_capable_unverified' (can run — still Phase 4A-unverified)
 *
 * Turning-off is never blocked, so an individually-Off row is always reported Off regardless of gate state.
 */
function mp_review_containment(bool $enabled, bool $gateOn): string
{
    if (!$enabled) return 'individually_off';
    return $gateOn ? 'execution_capable_unverified' : 'contained_by_master_switch';
}

/** Safe, non-sensitive scope label from type + id only (no name lookup, so the helper stays DB-free). */
function mp_review_scope_label(string $type, $id): string
{
    if ($type === 'global') return 'All computers';
    $known = ['client' => 'Client', 'site' => 'Site', 'group' => 'Group', 'device' => 'Computer'];
    $word = $known[$type] ?? 'Scope';
    $idN = ($id === null || $id === '') ? 0 : (int)$id;
    return $word . ' #' . $idN;
}

/**
 * PURE: is this HTTP method allowed on the READ-ONLY review page? Only GET is allowed; a missing/empty
 * REQUEST_METHOD (CLI test fixtures) behaves as GET. Everything else (POST/PUT/PATCH/DELETE/…) is rejected.
 * No I/O — the page uses this to emit a 405 after authenticating and before it gathers any data.
 */
function mp_review_method_allowed($method): bool
{
    $m = strtoupper(trim((string)($method ?? '')));
    return $m === '' || $m === 'GET';
}

/** PURE: is $v an integer value (int, or a string of digits with an optional sign) within [$lo,$hi]? */
function mp_review_int_in_range($v, int $lo, int $hi): bool
{
    if (is_bool($v)) return false;
    if (is_int($v)) { $n = $v; }
    elseif (is_string($v) && preg_match('/^-?[0-9]+$/', $v)) { $n = (int)$v; }
    else return false;
    return $n >= $lo && $n <= $hi;
}

/** PURE: strict 24-hour time — exactly HH:MM or HH:MM:SS with hour 00-23, minute 00-59, second 00-59. */
function mp_review_time_valid($t): bool
{
    if (!is_string($t)) return false;
    if (!preg_match('/^([0-9]{2}):([0-9]{2})(?::([0-9]{2}))?$/', $t, $m)) return false;
    $h = (int)$m[1]; $min = (int)$m[2]; $s = isset($m[3]) ? (int)$m[3] : 0;
    return $h <= 23 && $min <= 59 && $s <= 59;
}

/**
 * PURE, deterministic recurrence validity for the review surface. It NEVER repairs, normalizes, or mutates
 * the row — it only reports whether the stored cadence fields are internally consistent, so a malformed one
 * can be flagged for explicit review. It does not touch the scheduler/dispatch engine.
 *
 *   interval → recurrence 'interval' AND interval_min an integer >= 1;
 *   daily    → recurrence 'daily'    AND at_time a strict HH:MM[:SS];
 *   weekly   → recurrence 'weekly'   AND at_time a strict HH:MM[:SS] AND dow an integer 0-6;
 *   anything else (unknown recurrence or a malformed supporting field) → false.
 */
function mp_review_schedule_valid(array $s): bool
{
    $rec = (string)($s['recurrence'] ?? '');
    if ($rec === 'interval') return mp_review_int_in_range($s['interval_min'] ?? null, 1, PHP_INT_MAX);
    if ($rec === 'daily')    return mp_review_time_valid($s['at_time'] ?? null);
    if ($rec === 'weekly')   return mp_review_time_valid($s['at_time'] ?? null) && mp_review_int_in_range($s['dow'] ?? null, 0, 6);
    return false;
}

/**
 * Build the read-only Automation Safety Inventory snapshot. See file header for the safety contract.
 *
 * @param array $config      injected config: only $config['automation'] and $config['ai'] gate sections are read.
 * @param array $scripts     rows shaped like scripts_list() (id,name,language,version,description,run_count,updated_at).
 * @param array $schedules   rows shaped like schedules_list() (id,script_id,name,scope_type,scope_id,recurrence,at_time,dow,interval_min,is_enabled,last_run_at).
 * @param array $automations rows shaped like automations_list() (id,name,match_rule,match_severity,scope_type,scope_id,script_id,cooldown_min,max_per_day,is_enabled).
 * @param array $recentRuns  rows shaped like automation_recent_runs() (created_at,automation_name,device,rule_key,severity,job_id,job_status).
 * @return array a fixed, safe schema — booleans, known keys, safe English, and whitelisted metadata only.
 */
function automation_review_snapshot(array $config, array $scripts, array $schedules, array $automations, array $recentRuns): array
{
    // --- Gates (fail-closed; the two automation gates are independent). Only booleans leave here. ---------
    $eventOn = phase4_gate_is_on($config['automation'] ?? null);
    $schedOn = scheduled_scripts_enabled($config['automation'] ?? null);
    $aiOn    = phase4_gate_is_on($config['ai'] ?? null);

    $gate = static function (string $key, bool $on): array {
        return [
            'key'    => $key,
            'on'     => $on,
            // ON is "operational but unverified" — never approved/healthy/safe/ready. OFF explains containment.
            'state'  => $on ? 'operational_unverified' : 'contained',
            'label'  => $on ? 'On, not yet signed off' : 'Off — nothing that depends on it can run',
            'detail' => $on
                ? 'The master switch is on. What depends on it still runs only after approval on the Automation Approvals page, and a scheduled task or alert-triggered fix must also be turned on itself. The switch being on is not a sign-off for production.'
                : 'The master switch is off: nothing that depends on it can run, and an item that depends on it cannot be turned on.',
        ];
    };

    // --- Referenced-script index (a script is "referenced" if a schedule or automation points at it). -----
    $scriptById = [];
    foreach ($scripts as $s) { $scriptById[(int)($s['id'] ?? 0)] = $s; }
    $referenced = [];
    foreach ($schedules as $sc)   { $referenced[(int)($sc['script_id'] ?? 0)] = true; }
    foreach ($automations as $au) { $referenced[(int)($au['script_id'] ?? 0)] = true; }

    // --- Script inventory (safe metadata only; body/command/payload/env/secret are never read). -----------
    $scriptRows = [];
    $scriptsOn = 0;   // (informational count placeholder — scripts have no on/off state)
    foreach ($scripts as $s) {
        $id = (int)($s['id'] ?? 0);
        $scriptRows[] = [
            'name'        => (string)($s['name'] ?? ''),
            'language'    => (string)($s['language'] ?? ''),
            'version'     => (int)($s['version'] ?? 0),
            'description' => (string)($s['description'] ?? ''),
            'run_count'   => (int)($s['run_count'] ?? 0),
            'updated_at'  => (string)($s['updated_at'] ?? ''),
            'referenced'  => !empty($referenced[$id]),
        ];
    }

    // --- Schedule review matrix. ------------------------------------------------------------------------
    $schedRows = []; $schedOnCount = 0; $schedOffCount = 0;
    foreach ($schedules as $sc) {
        $enabled = !empty($sc['is_enabled']);
        $enabled ? $schedOnCount++ : $schedOffCount++;
        $sid = (int)($sc['script_id'] ?? 0);
        $scriptMissing = !isset($scriptById[$sid]);
        $scriptName = $scriptMissing ? '' : (string)($scriptById[$sid]['name'] ?? '');

        // M2: strictly validate the fields that determine daily/weekly/interval cadence (pure, no mutation).
        $recValid = mp_review_schedule_valid($sc);
        $cadence = mp_review_cadence($sc, $recValid);
        $scopeType = (string)($sc['scope_type'] ?? 'global');

        $findings = [];
        if ($scopeType === 'global') $findings[] = 'Global scope — applies to all computers; requires explicit review.';
        if ($scriptMissing)          $findings[] = 'Missing referenced script; requires explicit review.';
        if (!$recValid)              $findings[] = 'Unrecognized recurrence data; requires explicit review.';

        $schedRows[] = [
            'name'            => (string)($sc['name'] ?? '') !== '' ? (string)$sc['name'] : ('#' . (int)($sc['id'] ?? 0)),
            'script_name'     => $scriptName,
            'script_missing'  => $scriptMissing,
            'scope_type'      => $scopeType,
            'scope_display'   => mp_review_scope_label($scopeType, $sc['scope_id'] ?? null),
            'cadence'         => $cadence,
            'recurrence_valid'=> $recValid,
            'last_run'        => (string)($sc['last_run_at'] ?? ''),
            'enabled'         => $enabled,
            'gate_on'         => $schedOn,
            'containment'     => mp_review_containment($enabled, $schedOn),
            'findings'        => $findings,
        ];
    }

    // --- Event-automation review matrix. ----------------------------------------------------------------
    $autoRows = []; $autoOnCount = 0; $autoOffCount = 0;
    foreach ($automations as $au) {
        $enabled = !empty($au['is_enabled']);
        $enabled ? $autoOnCount++ : $autoOffCount++;
        $sid = (int)($au['script_id'] ?? 0);
        $scriptMissing = !isset($scriptById[$sid]);
        $scriptName = $scriptMissing ? '' : (string)($scriptById[$sid]['name'] ?? '');

        $rule = trim((string)($au['match_rule'] ?? ''));
        // M3: report an unknown stored severity TRUTHFULLY as 'unrecognized' — never normalize it to 'any',
        // never surface the raw malformed value, and never treat it as broad/execution-capable by severity.
        $sevRaw   = (string)($au['match_severity'] ?? 'any');
        $sevKnown = in_array($sevRaw, ['any', 'warning', 'critical'], true);
        $severity = $sevKnown ? $sevRaw : 'unrecognized';
        $sevAny   = $sevRaw === 'any';
        $cool = (int)($au['cooldown_min'] ?? 0);
        $maxd = (int)($au['max_per_day'] ?? 0);
        $scopeType = (string)($au['scope_type'] ?? 'global');

        $findings = [];
        if ($scopeType === 'global') $findings[] = 'Global scope — applies to all computers; requires explicit review.';
        if ($rule === '')            $findings[] = 'Blank alert-name condition — matches any alert name; requires explicit review.';
        if ($sevAny)                 $findings[] = 'Any severity — matches every severity; requires explicit review.';
        if (!$sevKnown)              $findings[] = 'Unrecognized severity condition; requires explicit review.';
        if ($cool === 0)             $findings[] = 'Cooldown of zero — no wait between runs; requires explicit review.';
        if ($maxd === 0)             $findings[] = 'Maximum-per-day of zero — no configured daily cap; requires explicit review.';
        if ($scriptMissing)          $findings[] = 'Missing referenced script; requires explicit review.';

        $autoRows[] = [
            'name'           => (string)($au['name'] ?? '') !== '' ? (string)$au['name'] : ('#' . (int)($au['id'] ?? 0)),
            'match_rule'     => $rule,
            'match_any'      => $rule === '',
            'severity'       => $severity,
            'severity_valid' => $sevKnown,
            'severity_any'   => $sevAny,
            'script_name'    => $scriptName,
            'script_missing' => $scriptMissing,
            'scope_type'     => $scopeType,
            'scope_display'  => mp_review_scope_label($scopeType, $au['scope_id'] ?? null),
            'cooldown_min'   => $cool,
            'max_per_day'    => $maxd,
            'enabled'        => $enabled,
            'gate_on'        => $eventOn,
            'containment'    => mp_review_containment($enabled, $eventOn),
            'findings'       => $findings,
        ];
    }

    // --- Recent execution evidence (bounded; safe columns only — no payload/stdout/IP/secret). -----------
    $limit = MP_AUTOMATION_REVIEW_RECENT_LIMIT;
    $recentRows = [];
    foreach (array_slice(array_values($recentRuns), 0, $limit) as $r) {
        $recentRows[] = [
            'at'              => (string)($r['created_at'] ?? ''),
            'automation_name' => (string)($r['automation_name'] ?? ''),
            'device'          => (string)($r['device'] ?? ''),
            'rule_key'        => (string)($r['rule_key'] ?? ''),
            'severity'        => (string)($r['severity'] ?? ''),
            'job_id'          => ($r['job_id'] ?? null) === null ? null : (int)$r['job_id'],
            'job_status'      => (string)($r['job_status'] ?? ''),
        ];
    }

    return [
        'phase'            => '4A',
        'status'           => 'Review required',
        'production_ready' => false,   // ALWAYS false — a switch state never means Phase 4A-approved.
        'summary'          => 'Read-only inventory of the current automation configuration. It changes nothing and runs nothing. A master switch that is on is an operational state, not a production approval — activation remains a separate release decision by the product owners.',
        'gates'            => [
            'event'     => $gate('automation.enabled', $eventOn),
            'scheduled' => $gate('automation.scheduled_enabled', $schedOn),
            'ai'        => $gate('ai.enabled', $aiOn),
        ],
        'totals'           => [
            'scripts'         => count($scriptRows),
            'schedules'       => count($schedRows),
            'schedules_on'    => $schedOnCount,
            'schedules_off'   => $schedOffCount,
            'automations'     => count($autoRows),
            'automations_on'  => $autoOnCount,
            'automations_off' => $autoOffCount,
            'recent_runs'     => count($recentRows),
        ],
        'scripts'          => $scriptRows,
        'schedules'        => $schedRows,
        'automations'      => $autoRows,
        'recent'           => $recentRows,
    ];
}

/** PURE, deterministic cadence label (display only — NOT schedule matching). No clock, no I/O. */
function mp_review_cadence(array $sc, bool $recValid): string
{
    if (!$recValid) return 'unrecognized schedule';
    $rec = (string)($sc['recurrence'] ?? '');
    if ($rec === 'interval') return 'every ' . max(1, (int)($sc['interval_min'] ?? 0)) . ' min';
    $at = substr((string)($sc['at_time'] ?? '00:00:00'), 0, 5);
    if ($at === '') $at = '00:00';
    if ($rec === 'weekly') {
        $dowNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $dow = (int)($sc['dow'] ?? 0);
        $day = $dowNames[$dow] ?? '?';
        return 'weekly ' . $day . ' ' . $at . ' UTC';
    }
    return 'daily ' . $at . ' UTC';
}
