<?php
/**
 * lib/rt_hello.php: the agent's realtime hello v2 credential and the server-only token-rotation marker.
 * Pure, no database, no network.
 *
 *   php portal/tests/rt_hello_test.php
 *
 * What matters:
 *   - the credential matches the reference value the RT backend's JS suite and the agent's C# harness pin;
 *   - it is compared in constant time and refuses any other uid, token, case or shape;
 *   - the rotation marker can be written only by enroll.php (a hello-v2 version) and is never taken
 *     from an agent's own claim, while a stored marker survives every heartbeat.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__ . '/../lib/rt_hello.php';

$count = 0;
function hello_check(bool $ok, string $why): void { global $count; if (!$ok) throw new RuntimeException($why); ++$count; }

$digest = hash('sha256', str_repeat('0123456789abcdef', 4));   // = agents.auth_token_hash of the sample agent
$uid    = '6f1c2a40-7d1e-4c55-9b0a-2f3e4d5c6b7a';
$cred   = '4bdf2285aa90b656d42d1d29f1a4ad3b6c69a42d3f01cbebe32e187f259afa00';

hello_check(MP_RT_HELLO_CONTEXT === 'milepost-rt-hello-v1|', 'the context is pinned');
hello_check(mp_rt_hello_cred($digest, $uid) === $cred, 'the credential matches the cross-language reference value');
hello_check(mp_rt_hello_cred_ok($digest, $uid, $cred), 'the right credential is accepted');
hello_check(!mp_rt_hello_cred_ok($digest, '6f1c2a40-7d1e-4c55-9b0a-2f3e4d5c6b7b', $cred), 'another uid is refused');
hello_check(!mp_rt_hello_cred_ok(hash('sha256', 'rotated'), $uid, $cred), 'after rotation the old credential is refused');
hello_check(!mp_rt_hello_cred_ok($digest, $uid, strtoupper($cred)), 'upper-case hex is refused');
hello_check(!mp_rt_hello_cred_ok($digest, $uid, ''), 'an empty credential is refused');
hello_check(!mp_rt_hello_cred_ok($digest, $uid, $digest), 'the token hash itself is not a credential');
hello_check(!mp_rt_hello_cred_ok($digest, $uid, str_repeat('0', 64)), 'a guessed credential is refused');
hello_check(mp_rt_hello_cred('', $uid) === '' && mp_rt_hello_cred($digest, 'bad uid!') === '', 'unusable inputs build nothing');
hello_check(mp_rt_hello_uid_ok($uid) && !mp_rt_hello_uid_ok('') && !mp_rt_hello_uid_ok(str_repeat('a', 65)) && !mp_rt_hello_uid_ok("a'b"),
    'agent_uid shape');
hello_check(strpos($cred, $digest) === false && strpos($cred, substr($digest, 0, 16)) === false, 'the credential does not reveal the token hash');

// The rotation marker.
hello_check(mp_enroll_capabilities_json('1.27.0', 'windows') === '["token_rotated_v2"]', 'enrolling 1.27.0 records the marker');
hello_check(mp_enroll_capabilities_json('1.30.2', 'windows') === '["token_rotated_v2"]', 'enrolling a later version records the marker');
hello_check(mp_enroll_capabilities_json('1.26.24', 'windows') === null, 'an older version stores NULL, as before');
hello_check(mp_enroll_capabilities_json('', 'windows') === null && mp_enroll_capabilities_json('1.27.0-beta', 'windows') === null
    && mp_enroll_capabilities_json('9', 'windows') === null, 'an unparseable version never gets the marker');
hello_check(mp_token_rotated('["token_rotated_v2"]') && mp_token_rotated('["exec","token_rotated_v2"]'), 'a stored marker is seen');
hello_check(!mp_token_rotated(null) && !mp_token_rotated('') && !mp_token_rotated('[]') && !mp_token_rotated('{"token_rotated_v2":1}')
    && !mp_token_rotated('not json'), 'nothing else counts as the marker');
hello_check(mp_heartbeat_keep_rotation(['exec', 'token_rotated_v2'], false) === ['exec'], 'an agent cannot claim the marker');
hello_check(mp_heartbeat_keep_rotation(['exec', 'terminal'], true) === ['exec', 'terminal', 'token_rotated_v2'],
    'a stored marker survives the heartbeat');
hello_check(mp_heartbeat_keep_rotation(['token_rotated_v2', 'token_rotated_v2'], true) === ['token_rotated_v2'],
    'the marker is stored once');
hello_check(mp_heartbeat_keep_rotation([], false) === [], 'no stored marker, none added');

// Revocation: an older build sends its raw token to the RT backend again, so the marker no longer holds.
hello_check(mp_heartbeat_rotated('["token_rotated_v2"]', '1.27.0', 'windows') && mp_heartbeat_rotated('["token_rotated_v2"]', '1.30.0', 'windows'),
    'a stored marker holds for a hello-v2 version');
hello_check(!mp_heartbeat_rotated('["token_rotated_v2"]', '', 'windows') && !mp_heartbeat_rotated('["token_rotated_v2"]', 'junk', 'windows')
    && !mp_heartbeat_rotated('["token_rotated_v2"]', '1.27.0-beta', 'windows') && !mp_heartbeat_rotated('["token_rotated_v2"]', '1.27', 'windows'),
    'a heartbeat with no version, an unparseable one or a pre-release tag drops the marker');
hello_check(mp_heartbeat_revoke_reason('1.26.24', 'windows') === 'older_version' && mp_heartbeat_revoke_reason('', 'windows') === 'version_unknown'
    && mp_heartbeat_revoke_reason('1.27.0-beta', 'windows') === 'version_unknown', 'the revocation reason is one of two fixed tokens');

// Decided again under the row lock: a marker revoked since the first read is never put back.
$computed = '["terminal","terminal_v2_capable","terminal_v2","token_rotated_v2"]';
hello_check(mp_heartbeat_caps_under_lock($computed, '["terminal","token_rotated_v2"]', '1.27.0', 'windows') === $computed,
    'when the locked row still carries the marker, what was computed is written unchanged');
hello_check(mp_heartbeat_caps_under_lock($computed, '["terminal"]', '1.27.0', 'windows') === '["terminal"]',
    'when the marker was revoked before the lock, the marker and both v2 capabilities are removed from the write');
hello_check(mp_heartbeat_caps_under_lock($computed, null, '1.27.0', 'windows') === '["terminal"]' && mp_heartbeat_caps_under_lock($computed, '[]', '1.27.0', 'windows') === '["terminal"]',
    'an empty or missing locked cell is treated the same way');
hello_check(mp_heartbeat_caps_under_lock('', '["terminal"]', '1.27.0', 'windows') === '', 'nothing to write stays nothing to write');
hello_check(mp_capabilities_revoked('["terminal","terminal_v2_capable","terminal_v2","token_rotated_v2","exec"]') === '["terminal","exec"]',
    'a revoked list loses the marker and both v2 capabilities, and keeps the rest in order');
hello_check(mp_capabilities_revoked('["token_rotated_v2"]') === '[]' && mp_capabilities_revoked(null) === '[]' && mp_capabilities_revoked('not json') === '[]'
    && mp_capabilities_revoked('["terminal", 7, {"a":1}]') === '["terminal"]', 'an empty, missing, unreadable or mixed cell becomes a clean list');
hello_check(mp_capabilities_revoked(mp_capabilities_revoked('["terminal","terminal_v2","token_rotated_v2"]')) === '["terminal"]',
    'revoking twice changes nothing more');
hello_check(mp_heartbeat_caps_under_lock('["exec"]', '["terminal"]', '1.27.0', 'windows') === '["exec"]', 'a write with no marker in it is unchanged');
hello_check(mp_heartbeat_caps_under_lock('not json', '["terminal"]', '1.27.0', 'windows') === '[]', 'a write that is not a JSON list becomes an empty list');
hello_check(mp_heartbeat_data_acl_failed('failed') && !mp_heartbeat_data_acl_failed('ok') && !mp_heartbeat_data_acl_failed(null)
    && !mp_heartbeat_data_acl_failed(true) && !mp_heartbeat_data_acl_failed(['failed']) && !mp_heartbeat_data_acl_failed('FAILED'),
    'only the fixed token reports a data-folder lock failure');
hello_check(!mp_heartbeat_rotated('["token_rotated_v2"]', '1.26.24', 'windows') && !mp_heartbeat_rotated('["token_rotated_v2"]', '1.0.0', 'windows'),
    'a heartbeat from a version below 1.27.0 revokes the marker');
hello_check(!mp_heartbeat_rotated('["exec"]', '1.27.0', 'windows') && !mp_heartbeat_rotated(null, '1.27.0', 'windows'), 'no stored marker is never rotated');
hello_check(mp_version_below_hello_v2('1.26.24', 'windows') && !mp_version_below_hello_v2('1.27.0', 'windows') && !mp_version_below_hello_v2('', 'windows')
    && !mp_version_below_hello_v2('junk', 'windows') && !mp_version_below_hello_v2('1.26', 'windows'), 'only a parseable older version counts as older');
hello_check(mp_capabilities_without_rotation('["exec","token_rotated_v2","terminal"]') === '["exec","terminal"]'
    && mp_capabilities_without_rotation('["token_rotated_v2"]') === '[]' && mp_capabilities_without_rotation(null) === '[]'
    && mp_capabilities_without_rotation('not json') === '[]' && mp_capabilities_without_rotation('["exec", "token_rotated_v2"]') === '["exec"]',
    'the revocation write removes only the marker');
hello_check(mp_rotation_needed('1.27.0', false, 'windows') && mp_rotation_needed('1.28.3', false, 'windows'), 'a hello-v2 agent without the marker is told to rotate');
hello_check(!mp_rotation_needed('1.27.0', true, 'windows'), 'a rotated agent is not told to rotate');
hello_check(!mp_rotation_needed('1.26.24', false, 'windows') && !mp_rotation_needed('', false, 'windows') && !mp_rotation_needed('junk', false, 'windows'),
    'an older or unknown version is never told to rotate');

hello_check(mp_heartbeat_revoke_reason('1.27.0', 'unknown') === 'platform_unknown',
    'a recognizable version on an unrecognized platform has its own revocation reason');

foreach (['0.3.0', '0.3.1'] as $v) {
    $marker = mp_enroll_capabilities_json($v, 'linux');
    hello_check(mp_token_rotated($marker) && mp_heartbeat_rotated($marker, $v, 'linux')
        && mp_rotation_needed($v, false, 'linux') && !mp_rotation_needed($v, true, 'linux'), 'Linux rotates at its own floor');
}
foreach (['0.2.9', '0.3.0-beta', ''] as $v) {
    hello_check(mp_enroll_capabilities_json($v, 'linux') === null && !mp_heartbeat_rotated('["token_rotated_v2"]', $v, 'linux'), 'old or unknown Linux build cannot keep the marker');
}
foreach (['windows', 'macos', 'android', 'unknown'] as $platform) {
    hello_check(!mp_rotation_needed('0.3.0', false, $platform), 'the Linux floor does not extend to '.$platform);
}
$linuxCaps = '["linux_realtime_ws","linux_terminal","linux_terminal_key","linux_terminal_key_id:0011223344556677","token_rotated_v2"]';
hello_check(mp_heartbeat_caps_under_lock($linuxCaps, $linuxCaps, '0.3.0', 'linux') === $linuxCaps
    && mp_heartbeat_caps_under_lock($linuxCaps, '[]', '0.3.0', 'linux') === '["linux_realtime_ws"]', 'a concurrent revocation cancels Linux terminal readiness');
echo "RT hello v2: $count checks passed\n";
