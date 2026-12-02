<?php
/** Ordinary enrollment policy on a fixed UTC clock. No bootstrap or database. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/enroll_refusals.php';

function refusal_check(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException('FAIL ' . $name);
}

$now = 1800000000;
$utc = static fn(int $offset): string => gmdate('Y-m-d H:i:s', $now + $offset);
$request = ['agent_uid' => 'aaaaaaaa-bbbb-4444-8888-abcdef123456', 'reason' => 'bad_key',
    'hostname' => 'Synthetic', 'os_name' => 'Microsoft Windows 11', 'agent_version' => '1.24.0',
    'last_ip' => '192.0.2.17', 'public_key_refusal' => true];
$first = mp_enroll_refusal_decide(null, $now, $request, true);
refusal_check($first['status'] === 403 && $first['audit'] && !$first['audit_park']
    && $first['row']['refusal_count'] === 1 && $first['row']['burst_count'] === 0, 'first refusal');
$repeat = mp_enroll_refusal_decide($first['row'], $now + 30, $request, true);
refusal_check(!$repeat['audit'] && $repeat['row']['refusal_count'] === 2 && $repeat['row']['first_seen_at'] === $utc(0)
    && $repeat['row']['last_seen_at'] === $utc(30) && $repeat['row']['last_audited_at'] === $utc(0)
    && $repeat['row']['burst_started_at'] === $utc(30), 'a suppressed repeat preserves the audit clock');
$mature = array_replace($first['row'], ['first_seen_at' => $utc(-86400), 'refusal_count' => 19]);
$decide = static fn(array $row = [], array $flags = [], bool $enabled = true) =>
    mp_enroll_refusal_decide(array_replace($mature, $row), $now, array_replace($request, $flags), $enabled);

foreach (['Microsoft Windows NT 10.0', 'Windows 11'] as $os) {
    $d = $decide([], ['os_name' => $os]);
    refusal_check($d['status'] === 200 && $d['audit_park'] && !$d['audit']
        && $d['row']['park_window_count'] === 1 && $d['row']['burst_count'] === 0
        && $d['row']['burst_started_at'] === null, 'first park is counted only by its audit for ' . $os);
}
foreach (['macOS', 'Linux', 'Darwin Windows', ''] as $os) {
    refusal_check($decide([], ['os_name' => $os])['status'] === 403, 'OS prefix ' . $os);
}
refusal_check($decide(['refusal_count' => 18])['status'] === 403, 'nineteenth refusal');
refusal_check($decide(['first_seen_at' => $utc(-86399)])['status'] === 403, 'one second before 24 hours');
refusal_check($decide([], [], false)['status'] === 403, 'operator switch off');
refusal_check($decide(['park_disabled' => 1])['status'] === 403, 'disabled UID');
refusal_check($decide(['refusal_count' => 0, 'first_seen_at' => $utc(0), 'park_disabled' => 1],
    ['os_name' => 'macOS', 'enroll_stop' => true], false)['status'] === 410, 'stop works independently of every parking gate');
foreach (['bad_key', 'expired_key'] as $reason) {
    foreach ([true, false] as $flag) {
        refusal_check($decide([], ['reason' => $reason, 'enroll_stop' => $flag, 'public_key_refusal' => false])['status'] === 403,
            'generic locked recheck stays generic ' . $reason);
    }
    foreach ([true, 1] as $flag) {
        refusal_check($decide([], ['reason' => $reason, 'enroll_stop' => $flag])['status'] === 410, 'stop ' . $reason);
    }
    refusal_check($decide([], ['reason' => $reason])['status'] === 200, 'legacy park ' . $reason);
}
foreach ([null, false, 0, 2, '1', 'true', 1.0, []] as $flag) {
    refusal_check($decide([], ['enroll_stop' => $flag])['status'] === 200, 'strict stop flag');
}
foreach (['key_without_client', 'tenant_unresolved', 'tenant_not_active', 'reserved_client',
    'customer_enrollment_authority', 'tenant_mismatch', 'customer_mismatch', 'state_changed', 'not_accepted'] as $reason) {
    foreach ([true, false] as $flag) {
        refusal_check($decide([], ['reason' => $reason, 'enroll_stop' => $flag])['status'] === 403, 'gate ' . $reason);
    }
}
$prior = ['park_window_started_at' => $utc(-86399), 'park_window_count' => 29, 'parked_at' => $utc(-120)];
$last = $decide($prior);
refusal_check($last['status'] === 200 && !$last['audit_park'] && $last['row']['park_window_count'] === 30, '30th park');
$disabled = mp_enroll_refusal_decide($last['row'], $now, $request, true);
refusal_check($disabled['status'] === 403 && !$disabled['audit_park'] && $disabled['row']['park_disabled'] === 1
    && $disabled['row']['park_window_count'] === 30, '31st attempt disables without a park answer');
refusal_check(mp_enroll_refusal_decide($disabled['row'], $now + 90000, $request, true)['status'] === 403, 'valve persists');
$resume = $decide(['park_window_started_at' => $utc(-86400), 'park_window_count' => 30, 'parked_at' => $utc(-86400)]);
refusal_check($resume['status'] === 200 && $resume['audit_park'] && $resume['row']['park_window_count'] === 1, 'resumed parking');
refusal_check(!$decide(['last_audited_at' => $utc(-86400)], [], false)['audit']
    && $decide(['last_audited_at' => $utc(-86401)], [], false)['audit'], 'audit strictly older than one day');
refusal_check($decide([], ['reason' => 'expired_key'], false)['audit'], 'audit changed reason');
// A later park without an audit contributes to the address window.
$burst = ['burst_started_at' => $utc(-599), 'burst_count' => 4, 'parked_at' => $utc(-120), 'last_audited_at' => $utc(-120)];
refusal_check($decide($burst)['row']['burst_count'] === 5, 'reuse live burst');
refusal_check($decide($burst, ['reason' => 'expired_key'])['row']['burst_count'] === 4, 'audited refusal counted once');
refusal_check($decide(array_replace($burst, ['burst_started_at' => $utc(-600)]))['row']['burst_count'] === 1, 'expired burst');
$move = $decide($burst, ['last_ip' => '192.0.2.18']);
refusal_check($move['audit'] && !$move['audit_park'] && $move['row']['last_audited_at'] === $utc(0)
    && $move['row']['burst_count'] === 0 && $move['row']['burst_started_at'] === null,
    'a change of address is counted once by its ordinary rejection audit');
$moveAndPark = $decide([], ['last_ip' => '192.0.2.18']);
refusal_check($moveAndPark['status'] === 200 && $moveAndPark['audit'] && !$moveAndPark['audit_park'],
    'a move that starts parking keeps the ordinary rejection audit');
$both = $decide(array_replace($burst, ['parked_at' => $utc(-86400), 'last_audited_at' => $utc(-86401)]),
    ['reason' => 'expired_key']);
refusal_check($both['status'] === 200 && $both['audit_park'] && !$both['audit']
    && $both['row']['burst_count'] === 4 && $both['row']['last_audited_at'] === $utc(0),
    'a resumed park and a due reason audit count one refusal and advance the audit clock');
$rawKey = str_repeat('a', 64);
$rawBearer = str_repeat('b', 48);
refusal_check(mp_enroll_refusal_field(strtoupper($rawKey) . ' ' . $rawBearer, 32, $rawKey, $rawBearer)
    === '[redacted] [redacted]', 'scrub before bounding metadata');
echo "PASS ordinary enrollment refusal decisions\n";
