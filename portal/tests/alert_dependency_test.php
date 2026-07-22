<?php
/**
 * Phase 2.3 slice 3 — dependency-aware notification suppression: portal unit tests. CLI only.
 * HERMETIC and DB-FREE.
 *
 *   php portal/tests/alert_dependency_test.php
 *
 * lib/alert_dependency.php is pure, so this proves: the policy parse fails CLOSED (no
 * suppression) on every invalid shape; self-reference never suppresses; a missing, archived,
 * unassigned, or CROSS-CLIENT gateway never suppresses; a healthy gateway never suppresses; and
 * suppression happens ONLY for the exact configured case, with an honest reason string.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/alert_dependency.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── A. Gateway extraction fails CLOSED. ────────────────────────────────────────────────────── */
t('A: absent key => null', mp_alert_dependency_gateway([]) === null);
t('A: non-array value => null', mp_alert_dependency_gateway(['alert_dependency' => 5]) === null);
t('A: empty block => null', mp_alert_dependency_gateway(['alert_dependency' => []]) === null);
t('A: zero => null', mp_alert_dependency_gateway(['alert_dependency' => ['gateway_device' => 0]]) === null);
t('A: negative => null', mp_alert_dependency_gateway(['alert_dependency' => ['gateway_device' => -4]]) === null);
t('A: non-numeric => null', mp_alert_dependency_gateway(['alert_dependency' => ['gateway_device' => 'router']]) === null);
t('A: fractional => null (an id is whole)', mp_alert_dependency_gateway(['alert_dependency' => ['gateway_device' => 3.5]]) === null);
t('A: valid int extracts', mp_alert_dependency_gateway(['alert_dependency' => ['gateway_device' => 12]]) === 12);
t('A: JSON round-trip numeric string extracts', mp_alert_dependency_gateway(['alert_dependency' => ['gateway_device' => '12']]) === 12);
t('A: unrelated keys are ignored', mp_alert_dependency_gateway(['thresholds' => ['cpu' => []], 'deny' => ['x']]) === null);

/* ── B. The decision: every guard fails toward DELIVERY. ────────────────────────────────────── */
$gw = ['id' => 12, 'client_id' => 3, 'is_archived' => 0, 'has_checked_in' => true];

t('B: no dependency configured => deliver', mp_alert_dependency_decide(7, 3, null, $gw, true)['suppress'] === false);
t('B: self-reference => deliver (the gateway itself always pages)',
    mp_alert_dependency_decide(12, 3, 12, $gw, true)['suppress'] === false);
t('B: gateway row missing => deliver', mp_alert_dependency_decide(7, 3, 12, null, true)['suppress'] === false);
t('B: archived gateway => deliver',
    mp_alert_dependency_decide(7, 3, 12, ['id' => 12, 'client_id' => 3, 'is_archived' => 1, 'has_checked_in' => true], true)['suppress'] === false);
t('B: never-checked-in gateway => deliver (a config mistake is not an outage)',
    mp_alert_dependency_decide(7, 3, 12, ['id' => 12, 'client_id' => 3, 'is_archived' => 0, 'has_checked_in' => false], true)['suppress'] === false);
t('B: CROSS-CLIENT gateway => deliver (structural isolation)',
    mp_alert_dependency_decide(7, 4, 12, $gw, true)['suppress'] === false);
t('B: unassigned device (null client) => deliver', mp_alert_dependency_decide(7, null, 12, $gw, true)['suppress'] === false);
t('B: unassigned gateway (null client) => deliver',
    mp_alert_dependency_decide(7, 3, 12, ['id' => 12, 'client_id' => null, 'is_archived' => 0, 'has_checked_in' => true], true)['suppress'] === false);
t('B: gateway healthy => deliver', mp_alert_dependency_decide(7, 3, 12, $gw, false)['suppress'] === false);

/* ── C. The one suppressing case, with an honest reason. ────────────────────────────────────── */
$d = mp_alert_dependency_decide(7, 3, 12, $gw, true);
t('C: same-client device behind an offline gateway => suppress', $d['suppress'] === true);
t('C: the reason names the gateway', $d['reason'] === 'suppressed: dependency gateway agent#12 is offline');
t('C: non-suppressing decisions carry an empty reason', mp_alert_dependency_decide(7, 3, 12, $gw, false)['reason'] === '');

echo "\n";
if ($FAIL > 0) { echo "PHASE 2.3.3 DEPENDENCY-SUPPRESSION TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 2.3.3 DEPENDENCY-SUPPRESSION TESTS PASSED: all $PASS checks passed.\n";
exit(0);
