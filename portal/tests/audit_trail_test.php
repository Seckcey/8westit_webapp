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

/* ── D. The row's own numbers ride along, so the page can link a computer. ──────────────────── */
t('D1: ids carried', $n[0]['user_id'] === 4 && $n[0]['agent_id'] === 17);
t('D2: no actor and no computer are null, never 0', $n[1]['user_id'] === null && $n[1]['agent_id'] === null);
t('D3: an unknown number is still the number', $n[2]['user_id'] === 77 && $n[2]['agent_id'] === 88);
t('D4: the six CSV fields are unchanged', array_slice(array_keys($n[0]), 0, 6) === ['ts', 'user', 'agent', 'action', 'detail', 'ip']);

/* ── E. Which page: a plain positive whole number, or page 1. ───────────────────────────────── */
t('E1: no page is page 1', mp_audit_page([]) === 1);
t('E2: a whole number passes', mp_audit_page(['page' => '3']) === 3 && mp_audit_page(['page' => 12]) === 12);
foreach (['0', '-1', '1.5', '2abc', ' 2', '2 ', '02', '1e3', '0x10', '', "2\n", '9999999', '2;DROP', '2 OR 1=1'] as $i => $bad) {
    t('E3.' . $i . ': ' . json_encode($bad) . ' is page 1', mp_audit_page(['page' => $bad]) === 1);
}
t('E4: an array, a float, null and true are page 1', mp_audit_page(['page' => ['2']]) === 1 && mp_audit_page(['page' => 2.0]) === 1
    && mp_audit_page(['page' => null]) === 1 && mp_audit_page(['page' => true]) === 1);
t('E5: the filters ignore it (the export has no pages)', mp_audit_filters(['page' => '3']) === $f);

$w = mp_audit_page_window(1, 1204);
t('E6: first of three pages', $w === ['page' => 1, 'pages' => 3, 'offset' => 0, 'first' => 1, 'last' => 500, 'newer' => null, 'older' => 2]);
$w = mp_audit_page_window(3, 1204);
t('E7: the last page is short and has no Older', $w === ['page' => 3, 'pages' => 3, 'offset' => 1000, 'first' => 1001, 'last' => 1204, 'newer' => 2, 'older' => null]);
$w = mp_audit_page_window(999999, 1204);
t('E8: a page past the end is the last page, never an empty one', $w['page'] === 3 && $w['offset'] === 1000 && $w['last'] === 1204);
$w = mp_audit_page_window(5, 0);
t('E9: nothing at all is one empty page', $w === ['page' => 1, 'pages' => 1, 'offset' => 0, 'first' => 0, 'last' => 0, 'newer' => null, 'older' => null]);
$w = mp_audit_page_window(-4, 500);
t('E10: exactly one full page has no Older', $w['page'] === 1 && $w['older'] === null && $w['last'] === 500);
t('E11: one more row makes a second page', mp_audit_page_window(1, 501)['older'] === 2 && mp_audit_page_window(2, 501)['first'] === 501);
t('E12: the offset is always a multiple of the page limit', mp_audit_page_window(7, 100000)['offset'] === 6 * MP_AUDIT_PAGE_LIMIT);

/* ── F. Plain words for an action; the code itself when there are none. ─────────────────────── */
t('F1: known codes read as sentences', mp_audit_action_label('login') === 'Signed in'
    && mp_audit_action_label('deploy_create') === 'Created a setup link' && mp_audit_action_label('user_delete') === 'Removed a person');
t('F2: an unknown code is shown as the code, never hidden or guessed', mp_audit_action_label('some_future_action') === 'some_future_action'
    && mp_audit_action_label('') === '');
t('F3: a refused setup does not read as a computer being set up', mp_audit_action_label('enroll', 'rejected bad key host=FRONT-DESK') === 'Refused a computer setup'
    && mp_audit_action_label('enroll', 'host=FRONT-DESK') === 'Set up a computer' && mp_audit_action_label('enroll') === 'Set up a computer');
t('F4: the detail changes no other code', mp_audit_action_label('login', 'rejected') === 'Signed in');
$emptyOrCode = array_filter(MP_AUDIT_ACTION_LABELS, static fn(string $words, string $code): bool =>
    trim($words) === '' || $words === $code || preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $code) !== 1, ARRAY_FILTER_USE_BOTH);
t('F5: every listed code is a storable code with real words', $emptyOrCode === []);
$jargon = array_filter(MP_AUDIT_ACTION_LABELS, static fn(string $words): bool => preg_match('/\b(endpoint|device|agent|tenant|deploy(ment)?|enroll(ed|ment)?)\b/i', $words) === 1);
t('F6: the words are the product\'s: computer, workspace, setup', $jargon === []);
t('F7: no label can carry markup', array_filter(MP_AUDIT_ACTION_LABELS, static fn(string $words): bool => strpbrk($words, '<>&"') !== false) === []);

$opts = mp_audit_action_options(['login', 'zzz_unknown', 'deploy_create', 'login'], null);
t('F8: options are code => words, sorted by the words, each code once',
    $opts === ['deploy_create' => 'Created a setup link', 'login' => 'Signed in', 'zzz_unknown' => 'zzz_unknown']);
t('F9: the selected code is offered even when it did not occur', array_key_exists('archive', mp_audit_action_options(['login'], 'archive')));
t('F10: codes that share their words are told apart by the code',
    mp_audit_action_options(['job_result', 'job_result_rt'], null) === ['job_result' => 'Reported a command\'s result (job_result)', 'job_result_rt' => 'Reported a command\'s result (job_result_rt)']);
t('F11: a value that is not a storable code is never offered', mp_audit_action_options(["x' OR 1=1 --", '<b>', '', 42, null, ['login'], str_repeat('a', 65)], null) === []);
t('F12: nothing seen and nothing selected is no options', mp_audit_action_options([], null) === []);

/* ── H. Who an entry is by, when no person was signed in. ───────────────────────────────────── */
t('H1: a person is the person, whatever the action', mp_audit_actor_label(4, 'Maya Reyes', 'login') === 'Maya Reyes'
    && mp_audit_actor_label(4, 'Maya Reyes', 'westy_repair') === 'Maya Reyes' && mp_audit_actor_label(77, 'user #77', 'job_result') === 'user #77');
t('H2: Westy\'s own records are Westy\'s', mp_audit_actor_label(null, 'system', 'westy_repair') === 'Westy'
    && mp_audit_actor_label(null, 'system', 'westy_queue') === 'Westy' && mp_audit_actor_label(null, 'system', 'westy_some_future_record') === 'Westy');
foreach (MP_AUDIT_COMPUTER_REPORTED as $code) {
    t("H3: $code is the computer reporting about itself", mp_audit_actor_label(null, 'system', $code) === 'The computer');
}
t('H4: a reported result is never credited to Westy by guess', mp_audit_actor_label(null, 'system', 'job_result') !== 'Westy'
    && mp_audit_actor_label(null, 'system', 'tool_action') === 'Milepost');
t('H5: everything else with no person is Milepost', mp_audit_actor_label(null, 'system', 'enroll') === 'Milepost'
    && mp_audit_actor_label(null, 'system', 'sso_deny') === 'Milepost' && mp_audit_actor_label(null, 'system', '') === 'Milepost'
    && mp_audit_actor_label(null, 'system', 'assistant_chat') === 'Milepost' && mp_audit_actor_label(null, 'system', 'xwesty_') === 'Milepost');
t('H6: each who-and-what reads as a sentence', 'The computer ' . lcfirst(mp_audit_action_label('job_result')) === 'The computer reported a command\'s result'
    && 'Westy ' . lcfirst(mp_audit_action_label('westy_repair')) === 'Westy recorded a step of a repair'
    && 'The computer ' . lcfirst(mp_audit_action_label('agent_update')) === 'The computer asked for its Milepost update');
t('H7: every computer-reported code has words', array_filter(MP_AUDIT_COMPUTER_REPORTED, static fn(string $c): bool => !isset(MP_AUDIT_ACTION_LABELS[$c])) === []);

/* ── G. The reader's time zone, with the stored UTC value untouched. ────────────────────────── */
t('G1: a real zone is kept', mp_audit_zone('America/New_York') === 'America/New_York' && mp_audit_zone('UTC') === 'UTC');
foreach ([null, '', 'Not/AZone', 'America/New York', '../../etc/passwd', ['UTC'], 7, str_repeat('A', 65), "UTC\n"] as $i => $bad) {
    t('G2.' . $i . ': an unusable zone is UTC', mp_audit_zone($bad) === 'UTC');
}
$now = gmmktime(20, 0, 0, 11, 10, 2026);   // 2026-11-10 20:00 UTC = 3:00 pm in New York
$at = static fn(string $utc, string $zone = 'America/New_York', bool $h24 = false): array => mp_audit_when($utc, $zone, $now, $h24);
t('G3: today, in the reader\'s zone', $at('2026-11-10 19:14:02')['label'] === 'Today, 2:14 pm');
t('G4: the UTC value and an ISO form ride along unchanged', $at('2026-11-10 19:14:02')['utc'] === '2026-11-10 19:14:02'
    && $at('2026-11-10 19:14:02')['iso'] === '2026-11-10T19:14:02Z');
t('G5: yesterday', $at('2026-11-09 21:40:00')['label'] === 'Yesterday, 4:40 pm');
t('G6: the day is the reader\'s day, not the UTC day', $at('2026-11-10 03:30:00')['label'] === 'Yesterday, 10:30 pm'
    && $at('2026-11-10 03:30:00', 'UTC')['label'] === 'Today, 3:30 am');
t('G7: earlier this year', $at('2026-11-03 21:40:00')['label'] === 'Nov 3, 4:40 pm');
t('G8: another year says the year', $at('2025-12-31 23:00:00')['label'] === 'Dec 31, 2025, 6:00 pm');
t('G9: a 24-hour clock when asked', $at('2026-11-10 19:14:02', 'America/New_York', true)['label'] === 'Today, 14:14');
t('G10: midnight and noon', $at('2026-11-10 05:00:00')['label'] === 'Today, 12:00 am' && $at('2026-11-10 17:00:00')['label'] === 'Today, 12:00 pm');
t('G11: an unusable zone falls back to UTC, not to a guess', $at('2026-11-10 19:14:02', 'Not/AZone')['label'] === 'Today, 7:14 pm');
t('G12: a value that is not a strict UTC time is shown as stored and marked UTC',
    $at('2026-13-45 99:99:99') === ['label' => '2026-13-45 99:99:99 UTC', 'utc' => '2026-13-45 99:99:99', 'iso' => '']
    && $at('yesterday')['label'] === 'yesterday UTC' && $at('yesterday')['iso'] === '');
t('G13: no time at all says so', $at('') === ['label' => 'Time not recorded', 'utc' => '', 'iso' => '']);
t('G14: the clocks changing does not move an entry (New York, 1 Nov 2026)',
    mp_audit_when('2026-11-01 05:30:00', 'America/New_York', $now)['label'] === 'Nov 1, 1:30 am'
    && mp_audit_when('2026-11-01 06:30:00', 'America/New_York', $now)['label'] === 'Nov 1, 1:30 am');

/* ── H. Every action Milepost records has plain words. ──────────────────────────────────────────
   The page shows an unlisted code as the code (F2), so a missing label hides nothing; this keeps the
   list complete anyway. It reads every audit() call in lib/, public/ and cron/. A call whose action
   is a literal needs a label. A call that builds its action from a prefix ('unifi_' . $action) is a
   family: the family must be listed below with each action it can record, and each of those needs a
   label. A new family fails until it is listed. */
$families = [
    'alert_ignore_'  => ['alert_ignore_ignore', 'alert_ignore_restore'],
    'bitdefender_'   => ['bitdefender_company_create', 'bitdefender_package_create'],
    'snmp_client_'   => ['snmp_client_create_credential', 'snmp_client_rotate_credential', 'snmp_client_disable_credential',
        'snmp_client_create_profile', 'snmp_client_bind_profile', 'snmp_client_test_credential', 'snmp_client_cancel_test',
        'snmp_client_retire_device', 'snmp_client_save_network_rule'],
    'tenant_'        => ['tenant_suspend', 'tenant_reactivate', 'tenant_close'],
    'unifi_'         => ['unifi_create', 'unifi_rotate', 'unifi_enable', 'unifi_disable', 'unifi_remove', 'unifi_refresh'],
    'unifi_account_' => ['unifi_account_save', 'unifi_account_refresh', 'unifi_account_map', 'unifi_account_unmap'],
];
$portalDir = dirname(__DIR__);
$literal = []; $built = [];
foreach (['lib', 'public', 'cron'] as $dir) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($portalDir . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if ($file->getExtension() !== 'php' || str_contains($path, '/public/assets/')) continue;
        preg_match_all("~\\baudit\\(\\s*[^,;]*,\\s*[^,;]*,\\s*'([a-z0-9_.:-]+)'\\s*([,.])~", (string)file_get_contents($path), $calls, PREG_SET_ORDER);
        foreach ($calls as $call) {
            if ($call[2] === '.') { $built[$call[1]][] = substr($path, strlen($portalDir) + 1); }
            else { $literal[$call[1]][] = substr($path, strlen($portalDir) + 1); }
        }
    }
}
$unlabelled = array_values(array_filter(array_keys($literal), static fn(string $c): bool => !isset(MP_AUDIT_ACTION_LABELS[$c])));
sort($unlabelled);
t('H1: the audit() calls were found (' . count($literal) . ' literal actions, ' . count($built) . ' families)', count($literal) >= 130 && count($built) >= 6);
t('H2: every literal action has words (' . implode(', ', $unlabelled) . ')', $unlabelled === []);
$unlisted = array_values(array_diff(array_keys($built), array_keys($families)));
t('H3: every family of built actions is listed here (' . implode(', ', $unlisted) . ')', $unlisted === []);
$missing = [];
foreach ($families as $prefix => $codes) {
    foreach ($codes as $code) { if (!str_starts_with($code, $prefix) || !isset(MP_AUDIT_ACTION_LABELS[$code])) $missing[] = $code; }
}
t('H4: every action a family can record has words (' . implode(', ', $missing) . ')', $missing === []);
// Where a family's action comes straight from a page's $action branches, every branch is listed.
$branches = static function (string $file) use ($portalDir): array {
    preg_match_all("~\\\$action\\s*===\\s*'([a-z_]+)'~", (string)file_get_contents($portalDir . '/' . $file), $m);
    return array_values(array_unique($m[1]));
};
foreach (['snmp_client_' => 'public/network_integrations.php', 'unifi_' => 'public/unifi_network.php',
    'unifi_account_' => 'public/unifi_account.php'] as $prefix => $file) {
    $extra = array_values(array_diff(array_map(static fn(string $a): string => $prefix . $a, $branches($file)), $families[$prefix]));
    t("H5: each action $file handles is listed under $prefix (" . implode(', ', $extra) . ')', $extra === [] && $branches($file) !== []);
}
/* ── I. Who or what an entry was about, by name. ─────────────────────────────────────────────── */
$clients = [12 => 'Harbor Dental', 30 => 'Tanner Engineering', 44 => '  '];
$people = [7 => 'Jordan Silva', 8 => 'Maya Reyes'];
t('I1: a setup link names its client', mp_audit_subject('client=12 site= bundle=1', $clients, $people) === 'Harbor Dental');
t('I2: the client#N shape too', mp_audit_subject('client#30 connection#3', $clients, $people) === 'Tanner Engineering');
t('I3: a teammate change names the teammate', mp_audit_subject('user_id=7 removed', $clients, $people) === 'Jordan Silva');
t('I4: a client and a person both: clients first, then people, each once',
    mp_audit_subject('client=12 user_id=8 client#12', $clients, $people) === 'Harbor Dental, Maya Reyes');
t('I5: a number that is not one of this MSP\'s is left unnamed, never guessed',
    mp_audit_subject('client=99 user_id=99', $clients, $people) === '' && mp_audit_subject('client=44', $clients, $people) === '');
t('I6: only whole keys and whole numbers count',
    mp_audit_subject('oldclient=12 subclient#30 user_id=77 client=120', $clients, $people) === ''
    && mp_audit_subject('xuser_id=7', $clients, $people) === '');
t('I7: free text in the detail is never read as a name',
    mp_audit_subject('site=Harbor Dental name=Jordan Silva', $clients, $people) === '' && mp_audit_subject('', $clients, $people) === '');
t('I8: no lists, no names', mp_audit_subject('client=12 user_id=7', [], []) === '');

t('H6: a few of the new words', mp_audit_action_label('tenant_suspend') === 'Suspended an MSP'
    && mp_audit_action_label('android_enrollment_created') === 'Created a setup code for an Android phone or tablet'
    && mp_audit_action_label('unifi_account_map') === 'Matched a UniFi site to a client'
    && mp_audit_action_label('snmp_client_test_credential') === 'Started a network connection test'
    && mp_audit_action_label('tenant_rename') === 'Renamed an MSP');

echo "\n";
if ($FAIL > 0) { echo "PHASE 6.3 AUDIT TRAIL TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " checks failed.\n"; exit(1); }
echo "PHASE 6.3 AUDIT TRAIL TESTS PASSED: all $PASS checks passed.\n";
