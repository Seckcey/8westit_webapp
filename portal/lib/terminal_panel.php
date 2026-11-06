<?php
/**
 * Compatibility helpers for terminal_action.php queued commands.
 * The device Console uses agent.php's canonical queue_job form. Its former duplicate background
 * terminal renderer is retired; the endpoint's gate, validation, audit and enqueue contract remain.
 * Standalone-loadable: dependencies are resolved at call time by the endpoint or hermetic fixture.
 */
declare(strict_types=1);

/** Max characters of command text accepted per submission (well under the MEDIUMTEXT payload column). */
if (!defined('MP_TERMINAL_MAX_COMMAND_CHARS')) define('MP_TERMINAL_MAX_COMMAND_CHARS', 16000);

/**
 * Phase 5.2 release switch — DEFAULT OFF. A missing config block/key, or a malformed non-array value,
 * is OFF (fail-closed, like every other advanced-subsystem switch). Flipping it on is a release.
 * $t is injectable for tests; null reads cfg('terminal').
 */
function terminal_enabled(?array $t = null): bool
{
    if ($t === null) {
        $c = cfg('terminal', []);
        $t = is_array($c) ? $c : [];
    }
    return !empty($t['enabled']);
}

/** PURE: validate a terminal submission. Only interactive shells — never restart/message/installer types. */
function mp_terminal_validate(string $type, string $payload): array
{
    if (!in_array($type, ['powershell', 'cmd'], true)) {
        return ['ok' => false, 'error' => 'Pick PowerShell or CMD.'];
    }
    if (trim($payload) === '') {
        return ['ok' => false, 'error' => 'Nothing to run — the command was empty.'];
    }
    if (strlen($payload) > MP_TERMINAL_MAX_COMMAND_CHARS) {
        return ['ok' => false, 'error' => 'Command too long (' . number_format(MP_TERMINAL_MAX_COMMAND_CHARS) . ' character limit).'];
    }
    return ['ok' => true];
}

/**
 * PURE: the audit detail line for a terminal run. BY CONSTRUCTION it cannot contain the command text or any
 * output — the function does not accept them. Never widen this signature.
 */
function mp_terminal_audit_detail(string $type, string $via, int $jobId): string
{
    $type = in_array($type, ['powershell', 'cmd'], true) ? $type : 'powershell';
    $via  = $via === 'realtime' ? 'realtime' : 'poll';
    return 'type=' . $type . ' via=' . $via . ' job=' . $jobId;
}

/**
 * Mint one terminal command as a standard job — real-time-first with poll fallback. Phase 1.6
 * slice 4: the third inline copy of the mint→push→demote/fallback pattern is GONE — this now
 * delegates to the SAME shared orchestration queue_job and tool_invoke use
 * (mp_job_dispatch_rt, lib/job_dispatch.php): pre-claimed RT mint, push, the guarded
 * `AND status='running'` demotion on non-delivery (a completed job is never reverted — no
 * double-run), plain polling mint offline. Like every helper this file uses (db(), rt_*), the
 * dispatcher is resolved at CALL time — terminal_action.php loads lib/job_dispatch.php;
 * this file stays standalone-loadable for its hermetic fixture.
 */
function mp_terminal_enqueue(int $agentId, int $userId, string $type, string $payload): array
{
    $d = mp_job_dispatch_rt(db(), $agentId, $userId, $type, $payload);
    return ['job_id' => $d['job_id'], 'via' => $d['via']];
}
