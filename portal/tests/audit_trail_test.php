<?php
/**
 * Phase 6.3 — audit-trail review: portal unit tests. CLI only. HERMETIC and DB-FREE.
 *
 *   php portal/tests/audit_trail_test.php
 *
 * lib/audit_trail.php is pure, so this requires the REAL file and proves the fail-closed filter
 * sanitation (whitelist window, strict action charset, positive-int ids) and the honest row
 * normalization (system actor, deleted-actor labeling, order preservation, malformed tolerance).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/audit_trail.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── A. Filters: whitelist + fail-closed shapes. ────────────────────────────────────────────── */
$f = mp_audit_filters([]);
t('A1: defaults', $f === ['days' => 7, 'action' => null, 'user_id' => null, 'agent_id' => null]);
t('A2: whitelisted day accepted', mp_audit_filters(['days' => '90'])['days'] === 90);
t('A3: off-whitelist day falls back', mp_audit_filters(['days' => '13'])['days'] === 7);
t('A4: negative day falls back', mp_audit_filters(['days' => '-7'])['days'] === 7);
t('A5: valid action passes', mp_audit_filters(['action' => 'rustdesk_repair'])['action'] === 'rustdesk_repair');
t('A6: dotted/hyphenated action passes', mp_audit_filters(['action' => 'job.create-v2'])['action'] === 'job.create-v2');
t('A7: injection-shaped action DROPPED', mp_audit_filters(['action' => "x' OR 1=1 --"])['action'] === null);
t('A8: overlong action DROPPED', mp_audit_filters(['action' => str_repeat('a', 65)])['action'] === null);
t('A9: whitespace action DROPPED', mp_audit_filters(['action' => '   '])['action'] === null);
t('A10: array action DROPPED', mp_audit_filters(['action' => ['x']])['action'] === null);
t('A11: numeric user_id passes', mp_audit_filters(['user_id' => '4'])['user_id'] === 4);
t('A12: zero user_id DROPPED', mp_audit_filters(['user_id' => '0'])['user_id'] === null);
t('A13: decorated int DROPPED (strict shape)', mp_audit_filters(['user_id' => '4abc'])['user_id'] === null);
t('A14: agent_id mirrors the same rules', mp_audit_filters(['agent_id' => '17'])['agent_id'] === 17
    && mp_audit_filters(['agent_id' => '-1'])['agent_id'] === null);

/* ── B. Normalization: labels, honesty, order, tolerance. ───────────────────────────────────── */
$users  = [4 => 'mary', 9 => ''];
$agents = [17 => 'FRONT-DESK', 21 => ''];
$rows = [
    ['id' => 1, 'user_id' => 4,    'agent_id' => 17,   'action' => 'login',   'detail' => 'ok',        'ip' => '10.0.0.5', 'created_at' => '2026-07-19 01:00:00'],
    ['id' => 2, 'user_id' => null, 'agent_id' => null, 'action' => 'prune',   'detail' => '',          'ip' => '',         'created_at' => '2026-07-19 02:00:00'],
    ['id' => 3, 'user_id' => 77,   'agent_id' => 88,   'action' => 'archive', 'detail' => '<b>x</b>',  'ip' => '10.0.0.6', 'created_at' => '2026-07-19 03:00:00'],
    ['id' => 4, 'user_id' => 9,    'agent_id' => 21,   'action' => 'edit',    'detail' => 'd',         'ip' => '',         'created_at' => '2026-07-19 04:00:00'],
];
$n = mp_audit_normalize($rows, $users, $agents);
t('B1: count preserved', count($n) === 4);
t('B2: known labels join', $n[0]['user'] === 'mary' && $n[0]['agent'] === 'FRONT-DESK');
t('B3: NULL actor is system', $n[1]['user'] === 'system' && $n[1]['agent'] === '');
t('B4: deleted actor labeled, never blank', $n[2]['user'] === 'user #77' && $n[2]['agent'] === 'agent #88');
t('B5: EMPTY label falls to the honest form', $n[3]['user'] === 'user #9' && $n[3]['agent'] === 'agent #21');
t('B6: detail passes through UNCHANGED (renderer escapes)', $n[2]['detail'] === '<b>x</b>');
t('B7: order preserved', $n[0]['action'] === 'login' && $n[3]['action'] === 'edit');
t('B8: ts/ip carried', $n[0]['ts'] === '2026-07-19 01:00:00' && $n[0]['ip'] === '10.0.0.5');
$n2 = mp_audit_normalize(['junk', 42, ['action' => 'only']], [], []);
t('B9: malformed rows tolerated', count($n2) === 1 && $n2[0]['action'] === 'only' && $n2[0]['user'] === 'system');
t('B10: empty everything is empty', mp_audit_normalize([], [], []) === []);

/* ── C. Constants are the contract the pages rely on. ───────────────────────────────────────── */
t('C1: page limit sane', MP_AUDIT_PAGE_LIMIT === 500);
t('C2: export limit sane', MP_AUDIT_EXPORT_LIMIT === 10000);
t('C3: whitelist windows', MP_AUDIT_DAYS_ALLOWED === [1, 7, 30, 90]);

echo "\n";
if ($FAIL > 0) { echo "PHASE 6.3 AUDIT TRAIL TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "PHASE 6.3 AUDIT TRAIL TESTS PASSED: all $PASS checks passed.\n";
