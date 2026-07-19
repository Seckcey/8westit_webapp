<?php
/**
 * Phase 3.2 — health-gated ring promotion: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/patch_health_gate_test.php
 *
 * lib/patch_health_gate.php is pure, so this proves the fail-closed config parsing and the
 * promotion verdict for both block_on modes.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/patch_health_gate.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── A. Config parsing fails CLOSED to off. ─────────────────────────────────────────────────── */
t('A: absent => OFF', mp_ring_gate_config([]) === null);
t('A: not an array => OFF', mp_ring_gate_config(['rollout_health_gate' => true]) === null);
t('A: enabled missing => OFF', mp_ring_gate_config(['rollout_health_gate' => ['block_on' => 'any']]) === null);
t('A: enabled false => OFF', mp_ring_gate_config(['rollout_health_gate' => ['enabled' => false]]) === null);
t('A: unrelated patch config alone => OFF', mp_ring_gate_config(['enabled' => true, 'scan_interval_hours' => 8]) === null);

/* ── B. Valid config normalizes. ────────────────────────────────────────────────────────────── */
$crit = mp_ring_gate_config(['rollout_health_gate' => ['enabled' => true]]);
t('B: default block_on is critical (the narrow choice)', $crit === ['block_on' => 'critical']);
$any = mp_ring_gate_config(['rollout_health_gate' => ['enabled' => true, 'block_on' => 'any']]);
t('B: any accepted', $any === ['block_on' => 'any']);
$bogus = mp_ring_gate_config(['rollout_health_gate' => ['enabled' => true, 'block_on' => 'bogus']]);
t('B: unknown block_on clamps to critical', $bogus === ['block_on' => 'critical']);

/* ── C. Verdicts — critical mode. ───────────────────────────────────────────────────────────── */
t('C: quiet ring promotes', mp_ring_gate_verdict($crit, [])['blocked'] === false);
t('C: warnings alone do not hold in critical mode', mp_ring_gate_verdict($crit, ['warning', 'info'])['blocked'] === false);
$v = mp_ring_gate_verdict($crit, ['warning', 'critical', 'critical']);
t('C: criticals hold, with an honest count', $v['blocked'] === true && strpos($v['reason'], '2 active critical') === 0);

/* ── D. Verdicts — any mode. ────────────────────────────────────────────────────────────────── */
t('D: quiet ring promotes', mp_ring_gate_verdict($any, [])['blocked'] === false);
$v2 = mp_ring_gate_verdict($any, ['warning']);
t('D: a single warning holds in any mode', $v2['blocked'] === true && strpos($v2['reason'], '1 active alert') === 0);
$v3 = mp_ring_gate_verdict($any, ['critical', 'warning']);
t('D: criticals still reported as criticals in any mode', $v3['blocked'] === true && strpos($v3['reason'], '1 active critical') === 0);

echo "\n";
if ($FAIL > 0) { echo "PHASE 3.2 HEALTH-GATE TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 3.2 HEALTH-GATE TESTS PASSED: all $PASS checks passed.\n";
exit(0);
