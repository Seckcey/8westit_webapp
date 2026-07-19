<?php
/**
 * Phase 2.2 — unacked-alert reminder chain: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/alert_reminder_test.php
 *
 * lib/alert_reminders.php is pure, so this proves the config parsing (fail-closed to OFF on every
 * invalid shape), the clamping floors, the severity filter, and the due-ness timeline (first
 * reminder, repeat cadence, once-only mode, stale-evidence rejection).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/alert_reminders.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── A. Config parsing fails CLOSED to off. ─────────────────────────────────────────────────── */
t('A: absent => OFF', mp_reminder_config([]) === null);
t('A: not an array => OFF', mp_reminder_config(['escalation' => true]) === null);
t('A: empty array => OFF', mp_reminder_config(['escalation' => []]) === null);
t('A: after_min 0 => OFF', mp_reminder_config(['escalation' => ['after_min' => 0]]) === null);
t('A: after_min negative => OFF', mp_reminder_config(['escalation' => ['after_min' => -5]]) === null);
t('A: unrelated alerts config alone => OFF', mp_reminder_config(['enabled' => true, 'email_to' => ['a@b']]) === null);

/* ── B. Valid config normalizes + clamps. ───────────────────────────────────────────────────── */
$c = mp_reminder_config(['escalation' => ['after_min' => 30, 'repeat_min' => 60, 'severity' => 'critical']]);
t('B: parses', $c === ['after_min' => 30, 'repeat_min' => 60, 'severity' => 'critical']);
$c2 = mp_reminder_config(['escalation' => ['after_min' => 1, 'repeat_min' => 1]]);
t('B: floors clamp (after>=5, repeat>=5)', $c2['after_min'] === 5 && $c2['repeat_min'] === 5);
$c3 = mp_reminder_config(['escalation' => ['after_min' => 30]]);
t('B: repeat defaults to 0 (once only)', $c3['repeat_min'] === 0);
$c4 = mp_reminder_config(['escalation' => ['after_min' => 30, 'severity' => 'bogus']]);
t('B: unknown severity clamps to critical (the narrow choice)', $c4['severity'] === 'critical');
$c5 = mp_reminder_config(['escalation' => ['after_min' => 30, 'severity' => 'any']]);
t('B: severity any accepted', $c5['severity'] === 'any');

/* ── C. Severity filter. ────────────────────────────────────────────────────────────────────── */
t('C: critical-only config matches critical', mp_reminder_severity_match('critical', $c));
t('C: critical-only config ignores warning', !mp_reminder_severity_match('warning', $c));
t('C: any matches warning', mp_reminder_severity_match('warning', $c5));

/* ── D. Due-ness timeline (after=30m, repeat=60m). ──────────────────────────────────────────── */
$T0 = 1_000_000;
t('D: not due before after_min', !mp_reminder_due($T0, null, $c, $T0 + 29 * 60));
t('D: due exactly at after_min', mp_reminder_due($T0, null, $c, $T0 + 30 * 60));
t('D: after a reminder, not due before repeat_min', !mp_reminder_due($T0, $T0 + 30 * 60, $c, $T0 + 30 * 60 + 59 * 60));
t('D: due again at repeat_min', mp_reminder_due($T0, $T0 + 30 * 60, $c, $T0 + 30 * 60 + 60 * 60));
t('D: once-only never repeats', !mp_reminder_due($T0, $T0 + 30 * 60, $c3, $T0 + 9999 * 60));
t('D: once-only first reminder still fires', mp_reminder_due($T0, null, $c3, $T0 + 31 * 60));

/* ── E. Hostile/degenerate inputs. ──────────────────────────────────────────────────────────── */
t('E: zero opened_ts never due', !mp_reminder_due(0, null, $c, $T0));
t('E: now before opened never due', !mp_reminder_due($T0, null, $c, $T0 - 60));
t('E: evidence older than the alert is treated as "no reminder yet" (due after after_min)',
    mp_reminder_due($T0, $T0 - 5000, $c, $T0 + 31 * 60)
    && !mp_reminder_due($T0, $T0 - 5000, $c, $T0 + 10 * 60));

echo "\n";
if ($FAIL > 0) { echo "PHASE 2.2 REMINDER TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 2.2 REMINDER TESTS PASSED: all $PASS checks passed.\n";
exit(0);
