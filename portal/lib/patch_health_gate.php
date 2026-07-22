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
 * behaviour is byte-identical to before this slice. The gate only ever HOLDS a promotion (checked
 * again next tick); it never halts, rolls back, or mutates state — the existing max_failure_pct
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
