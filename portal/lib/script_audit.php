<?php
/**
 * Milepost — Phase 4A.5: Script Library Safety Audit (read-only).
 *
 * A single PURE, deterministic snapshot builder for the read-only script_audit.php page. It lets an
 * authenticated operator understand the RISK POSTURE of every saved library script — what carries
 * destructive / elevation / remote-execution signals, what is AI-generated and not yet AI-approved, what has
 * no declared risk level, and what is reachable by an ENABLED schedule or alert-triggered fix — BEFORE any future,
 * separately-approved controlled activation. It is a REVIEW surface: not an approval system, not an
 * activation workflow, and not an execution path.
 *
 * HONEST + SAFE BY CONSTRUCTION:
 *   - script_safety_snapshot() performs NO database, network, filesystem, or logging I/O and mutates
 *     nothing. Every input is INJECTED, so the page (which gathers via the existing list/read functions) and
 *     the tests (which pass fixtures) share one code path with no DB.
 *   - It READS each script body ONLY to derive non-reversible risk SIGNALS (via mp_script_risk_signals()),
 *     and it NEVER emits the body, a matched substring, a command payload, a credential/token/secret, or any
 *     raw field. Output rows are built field-by-field from a WHITELIST of safe metadata + FIXED catalogue
 *     labels + FIXED English findings, so a body that contains a secret can never leave through this snapshot.
 *   - It re-implements no schedule/event matching and changes no execution engine. "Reachable" is derived
 *     only from is_enabled + script_id on the injected schedule/automation rows.
 *   - production_ready is hard-coded false. A detected signal is a PROMPT FOR REVIEW, never a verdict of
 *     "unsafe"; the absence of signals is never a verdict of "safe" or "approved".
 */
declare(strict_types=1);

/**
 * PURE: is this HTTP method allowed on the READ-ONLY audit page? Only GET is allowed (a missing/empty
 * REQUEST_METHOD from a CLI fixture behaves as GET); everything else (POST/PUT/PATCH/DELETE/HEAD/…) is
 * rejected. No I/O — the page uses this to emit a 405 after authenticating and before it gathers any data.
 */
function mp_script_audit_method_allowed($method): bool
{
    $m = strtoupper(trim((string)($method ?? '')));
    return $m === '' || $m === 'GET';
}

/**
 * The FIXED risk-signal catalogue. Each entry has a safe display label, a fixed review finding, and the
 * case-insensitive patterns whose presence in a script body raises the signal. This is a heuristic REVIEW
 * AID, not a safety guarantee: matched text is NEVER returned — only the signal KEY/label ever leaves this
 * module. Patterns intentionally err toward flagging (a false positive costs a human a glance; a false
 * negative would hide a risk the operator needed to see).
 */
function mp_script_risk_catalogue(): array
{
    return [
        'filesystem_destructive' => [
            'label'   => 'Destructive file operations',
            'finding' => 'Contains destructive file operations (delete/format); requires explicit review.',
            'patterns' => ['/\bRemove-Item\b/i', '/\brm\s+-[rf]/i', '/\bdel\s+\/[a-z]/i', '/\brd\s+\/s/i',
                           '/\bFormat-Volume\b/i', '/\bClear-Disk\b/i', '/\bdiskpart\b/i', '/\bformat\s+[a-z]:/i'],
        ],
        'service_disruption' => [
            'label'   => 'Service / process disruption',
            'finding' => 'Starts, stops, restarts, or reconfigures services or processes; requires explicit review.',
            'patterns' => ['/\bStart-Service\b/i', '/\bStop-Service\b/i', '/\bRestart-Service\b/i',
                           '/\bSet-Service\b/i', '/\bsc\s+delete\b/i', '/\bnet\s+stop\b/i',
                           '/\bStop-Process\b/i', '/\btaskkill\b/i'],
        ],
        'shutdown_reboot' => [
            'label'   => 'Shutdown / reboot',
            'finding' => 'Shuts down or restarts the machine; requires explicit review.',
            'patterns' => ['/\bRestart-Computer\b/i', '/\bStop-Computer\b/i', '/\bshutdown\b/i'],
        ],
        'registry_write' => [
            'label'   => 'Registry deletion / write',
            'finding' => 'Deletes or writes registry keys; requires explicit review.',
            'patterns' => ['/\breg\s+delete\b/i', '/\breg\s+add\b/i', '/\bRemove-ItemProperty\b/i',
                           '/\bNew-ItemProperty\b/i', '/\bSet-ItemProperty\b/i', '/\bHK(?:LM|CU|CR|U)\b/i'],
        ],
        'security_tooling' => [
            'label'   => 'Security tooling / firewall / boot changes',
            'finding' => 'Modifies antivirus, firewall, or boot configuration; requires explicit review.',
            'patterns' => ['/\bSet-MpPreference\b/i', '/\bAdd-MpPreference\b/i', '/\bnetsh\s+advfirewall\b/i',
                           '/\bDefender\b/i', '/\bbcdedit\b/i'],
        ],
        'remote_download_exec' => [
            'label'   => 'Remote download / dynamic execution',
            'finding' => 'Downloads or dynamically executes remote content; requires explicit review.',
            'patterns' => ['/\bInvoke-Expression\b/i', '/(?<![A-Za-z])iex(?![A-Za-z])/i', '/\bDownloadString\b/i',
                           '/\bDownloadFile\b/i', '/\bInvoke-WebRequest\b/i', '/(?<![A-Za-z])iwr(?![A-Za-z])/i',
                           '/\bStart-BitsTransfer\b/i', '/\bcurl\b/i', '/\bwget\b/i', '/\bcertutil\b/i'],
        ],
        'elevation' => [
            'label'   => 'Privilege elevation',
            'finding' => 'Requests privilege elevation; requires explicit review.',
            'patterns' => ['/-Verb\s+RunAs/i', '/\bRunAs\b/i'],
        ],
        'account_management' => [
            'label'   => 'Account / group management',
            'finding' => 'Creates users or changes group membership; requires explicit review.',
            'patterns' => ['/\bNew-LocalUser\b/i', '/\bAdd-LocalGroupMember\b/i', '/\bnet\s+user\b/i',
                           '/\bnet\s+localgroup\b/i'],
        ],
        'encoded_command' => [
            'label'   => 'Encoded / obfuscated command',
            'finding' => 'Uses an encoded or base64 command; requires explicit review.',
            'patterns' => ['/-EncodedCommand\b/i', '/\s-enc\b/i', '/FromBase64String/i'],
        ],
    ];
}

/**
 * PURE: derive the set of matched risk-signal KEYS from a script body. Returns ONLY catalogue keys — never a
 * matched substring, a line, or any part of the body. Deterministic; no I/O; order follows the catalogue.
 */
function mp_script_risk_signals(string $body): array
{
    $hits = [];
    foreach (mp_script_risk_catalogue() as $key => $def) {
        foreach ($def['patterns'] as $re) {
            if (preg_match($re, $body) === 1) { $hits[] = $key; break; }
        }
    }
    return $hits;
}

/**
 * Build the read-only Script Library Safety Audit snapshot. See the file header for the safety contract.
 *
 * @param array $scripts     full script rows (id,name,language,platform,version,run_count,updated_at,
 *                           risk_level,generated_by_ai,ai_review_status, AND body). The body is read ONLY to
 *                           derive risk signals and is NEVER emitted.
 * @param array $schedules   rows shaped like schedules_list() — only script_id + is_enabled are read.
 * @param array $automations rows shaped like automations_list() — only script_id + is_enabled are read.
 * @return array a fixed, safe schema — booleans, known keys, fixed catalogue labels, fixed English findings,
 *               and whitelisted metadata only. No body, matched text, payload, or secret can leave.
 */
function script_safety_snapshot(array $scripts, array $schedules, array $automations): array
{
    $catalogue = mp_script_risk_catalogue();

    // Reachability: "referenced" = some schedule/automation points at the script; "referenced_by_enabled" =
    // some ENABLED one does. Derived only from is_enabled + script_id — no matching engine, no DB, no body.
    $referenced = []; $referencedEnabled = [];
    foreach (array_merge(array_values($schedules), array_values($automations)) as $r) {
        $sid = (int)($r['script_id'] ?? 0);
        if ($sid <= 0) continue;
        $referenced[$sid] = true;
        if (!empty($r['is_enabled'])) $referencedEnabled[$sid] = true;
    }

    $rows = [];
    $withSignals = 0; $aiUnreviewed = 0; $undeclared = 0; $refEnabledCount = 0; $highCount = 0;
    foreach ($scripts as $s) {
        $id = (int)($s['id'] ?? 0);
        // The body is read ONLY here to derive KEYS; it is never assigned into an output row.
        $signals = mp_script_risk_signals((string)($s['body'] ?? ''));
        $signalLabels = [];
        foreach ($signals as $k) { $signalLabels[] = $catalogue[$k]['label']; }

        $declared = in_array($s['risk_level'] ?? null, ['low', 'medium', 'high'], true) ? (string)$s['risk_level'] : 'undeclared';
        $aiGen    = !empty($s['generated_by_ai']);
        $aiStatus = in_array($s['ai_review_status'] ?? 'none', ['none', 'pending', 'approved', 'rejected'], true) ? (string)($s['ai_review_status'] ?? 'none') : 'none';
        // AI-unreviewed = AI-generated and NOT AI-approved. A hand-authored script is never AI-unreviewed.
        $aiUnrev  = $aiGen && $aiStatus !== 'approved';

        $refd        = !empty($referenced[$id]);
        $refdEnabled = !empty($referencedEnabled[$id]);
        $riskyContent = $signals !== [];

        // Attention is a REVIEW-PRIORITY hint, never a safety verdict. Highest when a risky/AI-unreviewed/
        // declared-high script is already reachable by an enabled schedule or alert-triggered fix.
        if ($refdEnabled && ($riskyContent || $aiUnrev || $declared === 'high')) { $attention = 'high'; }
        elseif ($riskyContent || $aiUnrev || $declared === 'high')               { $attention = 'elevated'; }
        else                                                                     { $attention = 'baseline'; }

        $findings = [];
        foreach ($signals as $k) { $findings[] = $catalogue[$k]['finding']; }
        if ($aiUnrev)                    { $findings[] = 'AI-generated and not AI-approved (review status: ' . $aiStatus . '); requires explicit review.'; }
        if ($aiStatus === 'rejected')    { $findings[] = 'AI review status is rejected; requires explicit review.'; }
        if ($declared === 'undeclared')  { $findings[] = 'No declared risk level; requires explicit review.'; }
        if ($declared === 'high')        { $findings[] = 'Declared high risk; requires explicit review.'; }
        if ($refdEnabled && $riskyContent) { $findings[] = 'Reachable by an ENABLED schedule or alert-triggered fix while carrying risk signals; requires explicit review before activation.'; }

        if ($riskyContent)              { $withSignals++; }
        if ($aiUnrev)                   { $aiUnreviewed++; }
        if ($declared === 'undeclared') { $undeclared++; }
        if ($refdEnabled)               { $refEnabledCount++; }
        if ($attention === 'high')      { $highCount++; }

        $rows[] = [
            'name'                  => (string)($s['name'] ?? '') !== '' ? (string)$s['name'] : ('#' . $id),
            'language'              => (string)($s['language'] ?? ''),
            'platform'              => (string)($s['platform'] ?? ($s['language'] ?? '')),
            'version'               => (int)($s['version'] ?? 0),
            'run_count'             => (int)($s['run_count'] ?? 0),
            'updated_at'            => (string)($s['updated_at'] ?? ''),
            'declared_risk'         => $declared,
            'ai_generated'          => $aiGen,
            'ai_review_status'      => $aiStatus,
            'ai_unreviewed'         => $aiUnrev,
            'referenced'            => $refd,
            'referenced_by_enabled' => $refdEnabled,
            'signals'               => $signalLabels,   // catalogue labels only — never body text
            'signal_count'          => count($signals),
            'attention'             => $attention,
            'findings'              => $findings,
        ];
    }

    $legend = [];
    foreach ($catalogue as $k => $def) { $legend[$k] = $def['label']; }

    return [
        'phase'            => '4A',
        'status'           => 'Review required',
        'production_ready' => false,   // ALWAYS false — a risk audit is not a production approval.
        'summary'          => 'Read-only risk posture of every saved library script. It reads each script only to derive risk signals; it never shows a script body, command, or secret, and it changes nothing, runs nothing, and approves nothing. A detected signal is a prompt for human review, not a verdict; the absence of signals is not a verdict of "safe". Activation remains a separate release decision by the product owners.',
        'legend'           => $legend,
        'totals'           => [
            'scripts'               => count($rows),
            'with_risk_signals'     => $withSignals,
            'ai_unreviewed'         => $aiUnreviewed,
            'undeclared_risk'       => $undeclared,
            'referenced_by_enabled' => $refEnabledCount,
            'high_attention'        => $highCount,
        ],
        'scripts'          => $rows,
    ];
}
