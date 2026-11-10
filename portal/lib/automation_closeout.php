<?php
/**
 * Milepost — Phase 4A.6: Automation Review Closeout (read-only).
 *
 * Two PURE, deterministic snapshot builders for the read-only automation_closeout.php page:
 *
 *   1. playbook_review_snapshot()  — reviews every built-in self-healing playbook: classifies its actions
 *      (reusing the Phase 4A.5 risk-signal catalogue), estimates operational impact, and shows whether it
 *      has been saved into the library and whether any schedule/automation references it (and is enabled).
 *   2. activity_history_snapshot() — verifies recent automation activity honestly: it distinguishes
 *      DISPATCHED / SUCCESSFUL / FAILED / PENDING / MISSING-evidence / NO-JOB, and NEVER reports success
 *      when job evidence is absent. Empty history is reported honestly as zero.
 *
 * HONEST + SAFE BY CONSTRUCTION:
 *   - Both builders perform NO database, network, filesystem, or logging I/O and mutate nothing. Every input
 *     is INJECTED, so the page (which gathers via the existing read functions) and the tests (fixtures) share
 *     one code path with no DB.
 *   - Job evidence is derived STRICTLY from the real jobs.status vocabulary (queued|running|done|error|
 *     expired) plus the two NULL cases. `done` is the ONLY success; a missing/absent job is never success.
 *   - Output is a whitelisted safe schema — booleans, known keys, fixed labels, safe English — never a raw
 *     script body, command payload, secret, token, IP, or raw config.
 *   - production_ready is hard-coded false. This surface changes nothing, runs nothing, and approves nothing.
 */
declare(strict_types=1);
require_once __DIR__ . '/script_audit.php';   // reuse mp_script_risk_signals() + mp_script_risk_catalogue()

/** The recent-history bound for the activity-verification surface — never shows more than this many rows. */
if (!defined('MP_AUTOMATION_CLOSEOUT_RECENT_LIMIT')) define('MP_AUTOMATION_CLOSEOUT_RECENT_LIMIT', 50);

/**
 * PURE: is this HTTP method allowed on the READ-ONLY closeout page? Only GET (a missing/empty REQUEST_METHOD
 * from a CLI fixture behaves as GET); everything else is rejected. No I/O.
 */
function mp_closeout_method_allowed($method): bool
{
    $m = strtoupper(trim((string)($method ?? '')));
    return $m === '' || $m === 'GET';
}

/** PURE: coarse operational-impact level from a set of Phase 4A.5 risk-signal KEYS. Never a safety verdict. */
function mp_playbook_impact(array $signalKeys): string
{
    $high = ['filesystem_destructive', 'registry_write', 'security_tooling', 'shutdown_reboot', 'account_management'];
    $mod  = ['service_disruption', 'remote_download_exec', 'elevation', 'encoded_command'];
    foreach ($signalKeys as $k) { if (in_array($k, $high, true)) return 'high'; }
    foreach ($signalKeys as $k) { if (in_array($k, $mod, true))  return 'moderate'; }
    return 'low';
}

/**
 * Build the read-only self-healing playbook review snapshot.
 *
 * @param array $playbooks   rows shaped like automation_playbook_templates() (key,name,language,desc,body).
 * @param array $scripts     rows shaped like scripts_list() (id,name,...). Used to detect library presence by
 *                           name (playbook_add saves a script named after the template).
 * @param array $schedules   rows shaped like schedules_list() (script_id,is_enabled,name,...).
 * @param array $automations rows shaped like automations_list() (script_id,is_enabled,name,...).
 * @return array whitelisted safe schema (no body/command/secret leaves).
 */
function playbook_review_snapshot(array $playbooks, array $scripts, array $schedules, array $automations): array
{
    $catalogue = mp_script_risk_catalogue();

    // Index library scripts by name and by id (playbook -> library script is matched by name).
    $scriptIdByName = [];
    $scriptNameById = [];
    foreach ($scripts as $s) {
        $id = (int)($s['id'] ?? 0);
        $nm = (string)($s['name'] ?? '');
        if ($nm !== '') $scriptIdByName[$nm] = $id;
        if ($id > 0)   $scriptNameById[$id] = $nm;
    }
    // Index references to a script id: names + enabled state of the schedules/automations pointing at it.
    $refsByScript = [];
    foreach ([['schedule', $schedules], ['automation', $automations]] as [$type, $rows]) {
        foreach ($rows as $r) {
            $sid = (int)($r['script_id'] ?? 0);
            if ($sid <= 0) continue;
            $refsByScript[$sid][] = [
                'type'    => $type,
                'name'    => (string)($r['name'] ?? '') !== '' ? (string)$r['name'] : ('#' . (int)($r['id'] ?? 0)),
                'enabled' => !empty($r['is_enabled']),
            ];
        }
    }

    $rows = [];
    $withSignals = 0; $inLibrary = 0; $reachableEnabled = 0;
    foreach ($playbooks as $p) {
        $signals = mp_script_risk_signals((string)($p['body'] ?? ''));   // KEYS only — body never retained
        $signalLabels = [];
        foreach ($signals as $k) { $signalLabels[] = $catalogue[$k]['label']; }
        $impact = mp_playbook_impact($signals);

        $name = (string)($p['name'] ?? '');
        $libId = $scriptIdByName[$name] ?? 0;
        $isInLibrary = $libId > 0;
        $refs = $isInLibrary ? ($refsByScript[$libId] ?? []) : [];
        $reachEnabled = false;
        foreach ($refs as $rf) { if ($rf['enabled']) { $reachEnabled = true; break; } }

        $findings = [];
        if ($impact === 'high')     { $findings[] = 'High operational impact (changes system state); requires explicit review before wiring it to run on its own.'; }
        elseif ($impact === 'moderate') { $findings[] = 'Moderate operational impact; requires explicit review before wiring it to run on its own.'; }
        if ($reachEnabled)          { $findings[] = 'Already reachable by an ENABLED schedule or alert-triggered fix; requires explicit review.'; }

        if ($signals !== []) { $withSignals++; }
        if ($isInLibrary)    { $inLibrary++; }
        if ($reachEnabled)   { $reachableEnabled++; }

        $rows[] = [
            'key'               => (string)($p['key'] ?? ''),
            'name'              => $name !== '' ? $name : (string)($p['key'] ?? ''),
            'language'          => (string)($p['language'] ?? ''),
            'description'       => (string)($p['desc'] ?? ''),
            'signals'           => $signalLabels,      // catalogue labels only — never body text
            'signal_count'      => count($signals),
            'impact'            => $impact,
            'in_library'        => $isInLibrary,
            'library_script'    => $isInLibrary ? $name : '',
            'referenced_by'     => $refs,              // [{type,name,enabled}]
            'reachable_enabled' => $reachEnabled,
            'findings'          => $findings,
        ];
    }

    return [
        'phase'            => '4A',
        'status'           => 'Review required',
        'production_ready' => false,
        'summary'          => 'Read-only review of every built-in self-healing playbook. It classifies each playbook\'s actions and likely operational impact (reusing the risk signals of the Script safety audit), and shows whether it has been saved to the library and whether any schedule or alert-triggered fix references it. It changes nothing, wires nothing to run, and approves nothing.',
        'totals'           => [
            'playbooks'         => count($rows),
            'with_signals'      => $withSignals,
            'in_library'        => $inLibrary,
            'reachable_enabled' => $reachableEnabled,
        ],
        'playbooks'        => $rows,
    ];
}

/**
 * PURE: classify one run's JOB EVIDENCE. Returns [class, label]. The ONLY success class is a job whose status
 * is exactly 'done'; a NULL/absent job is NEVER success. The jobs.status vocabulary is fixed
 * (queued|running|done|error|expired); an unrecognized value is reported truthfully as 'unknown'.
 */
function mp_job_evidence_class(?string $jobStatus, $jobId): array
{
    $id = (int)($jobId ?? 0);
    if ($id <= 0)                 return ['no_job',  'Dispatched — no job was recorded (reservation only)'];
    if ($jobStatus === null || $jobStatus === '') return ['missing', 'Dispatched — job recorded, but its job evidence is missing'];
    switch ($jobStatus) {
        case 'done':    return ['successful', 'Succeeded'];
        case 'error':   return ['failed',     'Failed (error)'];
        case 'expired': return ['failed',     'Failed (expired — never picked up)'];
        case 'queued':  return ['pending',    'Pending (queued)'];
        case 'running': return ['pending',    'Pending (running)'];
        default:        return ['unknown',    'Dispatched — unrecognized job status'];
    }
}

/**
 * Build the read-only automation activity-history verification snapshot.
 *
 * @param array $recentRuns rows shaped like automation_recent_runs() (created_at,alert_id,job_id,
 *                          automation_name,device,rule_key,severity,job_status). An empty array is honest:
 *                          it means no automation has fired (or the read failed and returned []), and the
 *                          snapshot reports zero — never an invented success.
 * @return array whitelisted safe schema.
 */
function activity_history_snapshot(array $recentRuns): array
{
    $counts = ['dispatched' => 0, 'successful' => 0, 'failed' => 0, 'pending' => 0, 'missing' => 0, 'no_job' => 0, 'unknown' => 0];
    $rows = [];
    foreach ($recentRuns as $r) {
        $jobStatus = isset($r['job_status']) && $r['job_status'] !== null ? (string)$r['job_status'] : null;
        [$class, $label] = mp_job_evidence_class($jobStatus, $r['job_id'] ?? null);
        $counts['dispatched']++;
        $counts[$class] = ($counts[$class] ?? 0) + 1;

        $rows[] = [
            'at'              => (string)($r['created_at'] ?? ''),
            'automation_name' => (string)($r['automation_name'] ?? ''),
            'device'          => (string)($r['device'] ?? ''),
            'trigger'         => (string)($r['rule_key'] ?? '') !== '' ? (string)$r['rule_key'] : ('alert #' . (int)($r['alert_id'] ?? 0)),
            'severity'        => (string)($r['severity'] ?? ''),
            'job_id'          => ($r['job_id'] ?? null) === null ? null : (int)$r['job_id'],
            'job_status'      => $jobStatus === null ? '' : $jobStatus,
            'evidence_class'  => $class,
            'evidence_label'  => $label,
        ];
    }

    $empty = $rows === [];
    return [
        'phase'            => '4A',
        'status'           => 'Review required',
        'production_ready' => false,
        'empty'            => $empty,
        'summary'          => $empty
            ? 'No recent automation activity evidence was returned. This can mean EITHER that no automation activity is recorded, OR that recent history is currently unavailable — the underlying reader returns an empty result for both, so the two are indistinguishable here. No success, no failure, and no all-time dispatch count is inferred.'
            : 'Read-only verification of recent automation activity (the returned recent-history window only, not all-time totals). Every row is a DISPATCH record (an automation fired); its outcome is classified strictly from real job evidence. Success is reported only for a job whose status is exactly "done"; a missing or absent job is never counted as a success.',
        'totals'           => $counts,
        'runs'             => $rows,
    ];
}
