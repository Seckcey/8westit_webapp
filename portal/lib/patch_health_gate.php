<?php
/**
 * Milepost — Phase 3.2 slice: health-gated ring promotion (PURE decision logic).
 *
 * The original roadmap's "health gates" for patch rollouts: a rollout must not promote from one
 * ring to the next while the current ring's devices are actively alerting — a canary that is on
 * fire has told you everything you need to know. This lib holds only the PURE decisions (config
 * parsing + verdict); the every-minute cron/patch_rollout.php queries the alerts and applies the
 * verdict at its single ring-advance point.
 *
 * DEFAULT OFF, fail-closed: the gate exists only when config.php `patch.rollout_health_gate` is
 * present with `enabled => true`. Absent/malformed config parses to null → the cron's advance
 * decisions are unchanged. The gate only ever HOLDS a promotion (checked
 * again next tick); it never halts, rolls back, or changes rollout state — the existing max_failure_pct
 * auto-halt and the manual recourse are unchanged.
 */
declare(strict_types=1);

/**
 * Parse + validate the health-gate config. Returns null when the gate is OFF (absent, not an
 * array, or not enabled — every invalid shape fails CLOSED to off).
 *
 *   'patch' => [ ..., 'rollout_health_gate' => ['enabled' => true, 'block_on' => 'critical'] ]
 *
 * block_on: 'critical' (default) holds promotion only on critical alerts; 'any' holds on any
 * active alert severity.
 */
function mp_ring_gate_config(array $patchCfg): ?array
{
    $g = $patchCfg['rollout_health_gate'] ?? null;
    if (!is_array($g) || empty($g['enabled'])) return null;
    return ['block_on' => (($g['block_on'] ?? 'critical') === 'any') ? 'any' : 'critical'];
}

/**
 * The promotion verdict for one ring, given the ACTIVE (open or acked) alert severities on the
 * ring's devices. Pure: the caller queries; this decides.
 *
 * @param array $gcfg       mp_ring_gate_config() output (non-null)
 * @param array $severities e.g. ['critical','warning',...] — one entry per active alert
 * @return array ['blocked' => bool, 'reason' => string]
 */
function mp_ring_gate_verdict(array $gcfg, array $severities): array
{
    $critical = 0; $other = 0;
    foreach ($severities as $s) {
        if ($s === 'critical') $critical++;
        else $other++;
    }
    if ($critical > 0) {
        return ['blocked' => true, 'reason' => "$critical active critical alert(s) on this ring"];
    }
    if ($gcfg['block_on'] === 'any' && $other > 0) {
        return ['blocked' => true, 'reason' => "$other active alert(s) on this ring"];
    }
    return ['blocked' => false, 'reason' => ''];
}

/** Decode only our bounded audit payload; legacy/malformed evidence is not a hold. */
function mp_ring_gate_observation_decode(int $rolloutId, string $detail): ?array
{
    $prefix = "rollout#$rolloutId ";
    if (!str_starts_with($detail, $prefix)) return null;
    $event = json_decode(substr($detail, strlen($prefix)), true);
    if (!is_array($event) || !in_array($event['state'] ?? null, ['held', 'released'], true)) return null;
    foreach (['ring', 'ring_started_at', 'started_at', 'observed_at', 'reason'] as $key) {
        if (!isset($event[$key]) || !is_string($event[$key])) return null;
    }
    foreach (['started_at', 'observed_at'] as $key) {
        $ts = strtotime($event[$key] . ' UTC');
        if ($ts === false || gmdate('Y-m-d H:i:s', $ts) !== $event[$key]) return null;
    }
    if ($event['started_at'] > $event['observed_at']) return null;
    return $event;
}

/** Display evidence only. A ring start identifies an episode; it is NEVER its hold start. */
function mp_ring_gate_observation_next(?array $previous, array $rollout, string $ring, array $verdict, string $observedAt): ?array
{
    $sameHold = $previous !== null && $previous['state'] === 'held'
        && $previous['ring'] === $ring
        && $previous['ring_started_at'] === (string)($rollout['ring_started_at'] ?? '');
    if (!$verdict['blocked'] && !$sameHold) return null;
    $state = $verdict['blocked'] ? 'held' : 'released';
    $reason = $verdict['blocked'] ? (string)$verdict['reason'] : 'Promotion is no longer held at the existing advance point.';
    if ($sameHold && $state === 'held' && $previous['reason'] === $reason) return null;
    return [
        'state' => $state, 'ring' => $ring,
        'ring_started_at' => (string)($rollout['ring_started_at'] ?? ''),
        'started_at' => $sameHold ? $previous['started_at'] : $observedAt,
        'observed_at' => $observedAt, 'reason' => $reason,
    ];
}

/** Last recorded decision, not a new health evaluation or authority to promote. */
function mp_ring_gate_observation_view(?array $latest, array $rollout, int $nowTs): array
{
    if ($latest === null) return ['state' => 'not_recorded', 'held' => false, 'started_at' => null, 'age_seconds' => null, 'reason' => '', 'action' => 'Hold start is unknown until a health-gate decision is recorded.'];
    $held = $latest['state'] === 'held' && ($rollout['status'] ?? '') === 'running'
        && $latest['ring'] === (string)($rollout['current_ring'] ?? '')
        && $latest['ring_started_at'] === (string)($rollout['ring_started_at'] ?? '');
    $end = $held ? $nowTs : strtotime($latest['observed_at'] . ' UTC');
    return [
        'state' => $held ? 'held' : ($latest['state'] === 'released' ? 'released' : 'inactive'),
        'held' => $held, 'started_at' => $latest['started_at'],
        // A paused/stopped/advanced plan has no current hold age. Its evidence remains in history.
        'age_seconds' => ($held || $latest['state'] === 'released') ? max(0, $end - strtotime($latest['started_at'] . ' UTC')) : null,
        'reason' => $latest['reason'], 'recorded_at' => $latest['observed_at'],
        'action' => $held ? 'Review active alerts for this stage. Acknowledging an alert does not clear it. The existing health gate checks again on the next rollout tick.' : 'No current hold is asserted by this record. Review the plan status and retained history.',
    ];
}
