'use strict';

/**
 * RT hello v2 + the token-rotation marker (docs/TERMINAL_USER_SHELL_DESIGN.md §6.1), pinned at the
 * places that decide them. Runs in CI via `node --test "tests/repo/*.test.js"`.
 *
 *   1. verify_agent.php accepts { agent_uid, rt_cred }, checks it with lib/rt_hello.php in constant time,
 *      answers an unknown uid and a wrong credential identically, and refuses a raw-token hello for a
 *      rotated agent;
 *   2. the marker is written by enroll.php only (from the enrolling version), dropped from an agent's own
 *      heartbeat claim and kept when stored; the terminal key and v2 terminal grants need it;
 *   3. the agent's hello sends rt_cred and never its token, and the agent re-enrolls once on the new version.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');

const VERIFY = read('portal/public/api/svc/verify_agent.php');
const ENROLL = read('portal/public/api/enroll.php');
const HB = read('portal/public/api/heartbeat.php');
const OPEN = read('portal/public/terminal_open.php');
const LIB = read('portal/lib/rt_hello.php');
const RT = read('agent/EightWestAgent/RealtimeClient.cs');
const WORKER = read('agent/EightWestAgent/Worker.cs');

test('verify_agent.php: hello v2 is checked in constant time, with one answer for every refusal', () => {
  const code = strip(VERIFY);
  assert.match(code, /require_once __DIR__ \. '\/\.\.\/\.\.\/\.\.\/lib\/rt_hello\.php';/);
  assert.match(code, /\$helloV2 = array_key_exists\('rt_cred', \$in\);/, 'a hello with rt_cred takes the v2 path');
  assert.match(code, /FROM agents WHERE agent_uid = \? AND is_archived = 0/, 'v2 looks the agent up by its uid');
  assert.match(code, /if \(!\$a \|\| !mp_rt_hello_cred_ok\(\(string\)\$a\['auth_token_hash'\], \$uid, \$cred\)\) \{\s*json_out\(\['ok' => false, 'error' => 'unknown token'\]\);/,
    'unknown uid and wrong credential get the same answer');
  assert.match(code, /if \(mp_token_rotated\(\$a\['capabilities_json'\] \?\? null\)\) \{[\s\S]{0,1600}json_out\(\['ok' => false, 'error' => 'unknown token'\]\);\s*\}/,
    'a rotated agent is refused on the raw-token path (after the marker is revoked)');
  // The revocation is a read-modify-write under the agent's row lock (the row heartbeat.php locks).
  const revoke = code.slice(code.indexOf("if (mp_token_rotated($a['capabilities_json'] ?? null)) {"), code.indexOf('$tenantId = tenant_of_agent($a);'));
  const at = (needle) => { const i = revoke.indexOf(needle); assert.ok(i >= 0, `${needle} must be in the revocation`); return i; };
  const beginAt = at('$pdo->beginTransaction();');
  const lockAt = at('AND is_archived = 0 FOR UPDATE');
  const decideAt = at('if (is_string($lockedCaps) && mp_token_rotated($lockedCaps)) {');
  const writeAt = at("'UPDATE agents SET capabilities_json = ? WHERE id = ? AND tenant_id = ? AND auth_token_hash = ?'");
  const commitAt = at('$pdo->commit();');
  assert.ok(beginAt < lockAt && lockAt < decideAt && decideAt < writeAt && writeAt < commitAt,
    'begin, lock the row, decide from the locked row, write, commit');
  assert.match(revoke, /SELECT capabilities_json FROM agents\s+WHERE id = \? AND tenant_id = \? AND auth_token_hash = \? AND is_archived = 0 FOR UPDATE/,
    'the lock is scoped to that agent, tenant and token');
  assert.match(revoke, /\$revoke->execute\(\[mp_capabilities_revoked\(\$lockedCaps\), \(int\)\$a\['id'\], \$revokedTenant, \$hash\]\);/,
    'the list written is built from the locked row and loses terminal_v2 and terminal_v2_capable with the marker');
  assert.doesNotMatch(revoke, /mp_capabilities_without_rotation/, 'not the marker-only removal');
  assert.match(revoke, /catch \(Throwable \$e\) \{\s*if \(\$pdo->inTransaction\(\)\) \$pdo->rollBack\(\);\s*throw \$e;/, 'a failure rolls back');
  assert.match(revoke, /if \(\$revoked\) audit\(null, \(int\)\$a\['id'\], 'token_rotation_revoked', 'reason=raw_token_hello'\);/,
    'audited only when this call changed the row');
  assert.match(LIB, /hash_equals\(\$expected, \$presented\)/, 'constant-time compare');
  assert.match(LIB, /hash_hmac\('sha256', MP_RT_HELLO_CONTEXT \. \$agentUid, \(string\)hex2bin\(\$tokenDigestHex\)\)/,
    'rt_cred = HMAC(raw sha256(token), context | uid)');
});

test('the rotation marker is server-side only and gates the terminal key and v2 grants', () => {
  assert.match(ENROLL, /\$enrollCaps = mp_enroll_capabilities_json\(\$ver, mp_platform_from_os_name\(\$osName\)\);/, 'enroll.php derives the marker from the enrolling platform and version');
  assert.match(ENROLL, /agent_version=\?, capabilities_json=\?, rustdesk_status_json=NULL,/, 're-enrollment writes it');
  assert.match(ENROLL, /os_name, os_version, agent_version, capabilities_json, last_seen_at\)/, 'a first enrollment writes it');
  assert.match(HB, /\$rotated     = mp_heartbeat_rotated\(\$storedCaps, \$ver, \$heartbeatPlatform\);/, 'the marker holds only while the agent is on a supported version for its platform');
  assert.match(HB, /\$capSet = mp_heartbeat_keep_rotation\(\$capSet, \$rotated\);/, 'the heartbeat drops a claimed marker and keeps a stored one');
  assert.match(HB, /if \(\$revokeMarker\) \{[\s\S]{0,300}mp_capabilities_without_rotation\(\$storedCaps\);[\s\S]{0,120}'token_rotation_revoked', 'reason=' \. mp_heartbeat_revoke_reason\(\$ver, \$heartbeatPlatform\)\);/,
    'a heartbeat that is not from a hello-v2 version revokes the stored marker even with no capability list, and it is audited');
  assert.match(LIB, /return mp_token_rotated\(\$storedJson\) && mp_version_sends_hello_v2\(\$reportedVersion, \$platform\);/,
    'the marker requires the stored receipt and a supported platform version');
  assert.match(HB, /'SELECT id, rustdesk_pass, capabilities_json FROM agents\s+WHERE id = \? AND tenant_id = \? AND is_archived = 0 AND auth_token_hash = \? FOR UPDATE'/,
    'the capability cell is re-read under the heartbeat row lock');
  const lockAt = HB.indexOf("'SELECT id, rustdesk_pass, capabilities_json FROM agents");
  const againAt = HB.indexOf('$capJson = mp_heartbeat_caps_under_lock($capJson,');
  const writeAt = HB.indexOf("'UPDATE agents SET last_seen_at = NOW()");
  assert.ok(lockAt > 0 && againAt > lockAt && writeAt > againAt, 'and the write is decided again from the locked row before the UPDATE');
  assert.match(HB, /if \(\$rotated && !mp_heartbeat_rotated\(is_string\(\$lockedCaps\) \? \$lockedCaps : null, \$ver, \$heartbeatPlatform\)\) \{\s*\$rotated = false;\s*\$termKeyToSend = '';/,
    'a marker revoked before the lock also cancels the key and brings back the rotate directive');
  assert.match(HB, /if \(mp_heartbeat_data_acl_failed\(\$in\['data_acl'\] \?\? null\)\)/, 'a reported data-folder lock failure is recorded');
  assert.match(HB, /\$resp\['agent_id'\] = \(int\)\$agent\['id'\];/, 'the heartbeat response carries the integer agent id');
  assert.match(HB, /if \(mp_rotation_needed\([^;]*\$rotated, \$heartbeatPlatform\)\) \$resp\['rotate_token'\] = true;/, 'a hello-v2 agent without the marker is told to rotate');
  assert.match(VERIFY, /'UPDATE agents SET capabilities_json = \? WHERE id = \? AND tenant_id = \? AND auth_token_hash = \?'/,
    'a raw-token hello that proves the current token revokes the marker');
  assert.match(VERIFY, /audit\(null, \(int\)\$a\['id'\], 'token_rotation_revoked', 'reason=raw_token_hello'\);/, 'and it is audited');
  // What the heartbeat decides under the lock is what everything after the lock uses.
  const closure = HB.slice(HB.indexOf('static function (PDO $transactionPdo) use ('), HB.indexOf('): void {', HB.indexOf('static function (PDO $transactionPdo) use (')));
  assert.match(closure, /\$heartbeatPlatform\b/, 'the locked rotation check uses the authenticated heartbeat platform');
  assert.match(closure, /\$watchWithoutCapabilityList\b/, 'the locked capability update receives the inbound-watch decision');
  assert.match(closure, /&\$capJson/, 'the heartbeat closure captures the capability list by reference');
  assert.doesNotMatch(closure, /[^&]\$capJson/, 'and never by value');
  const afterLock = HB.slice(HB.indexOf('$capJson = mp_heartbeat_caps_under_lock($capJson,'));
  assert.match(afterLock, /if \(\$capJson !== ''\) \$pendingAgent\['capabilities_json'\] = \$capJson;/, 'the pending-job count works from that list');
  assert.match(afterLock, /if\(\$capJson!==''\)\$healthAgent\[\$capabilityStorageKey\]=\$capJson;/, 'and so does the SNMP health snapshot');
  const locked = LIB.slice(LIB.indexOf('function mp_heartbeat_caps_under_lock'), LIB.indexOf('\n}', LIB.indexOf('function mp_heartbeat_caps_under_lock')));
  assert.match(locked, /if \(\$capJson === '' \|\| mp_heartbeat_rotated\(\$lockedStoredJson, \$reportedVersion, \$platform\)\) return \$capJson;\s*return mp_capabilities_revoked\(\$capJson\);/,
    'both revocation writes build their list with the same function');
  assert.match(ENROLL, /\$existing \? 'enroll_reattach' : 'enroll', 'host=' \. \$hostname\s*\. \(\$existing \? ' version=' /,
    're-enrollment of an existing agent_uid is audited with the version and whether the marker was set');
  assert.match(HB, /\$rotated \? mp_term_agent_key\(\$agent\) : ''/, 'the terminal key is offered only to a rotated agent');
  assert.match(OPEN, /&& mp_token_rotated\(\$agent\['capabilities_json'\] \?\? null\);/, 'v2 terminal grants need the marker');
  for (const [name, src] of [['verify_agent.php', VERIFY], ['enroll.php', ENROLL], ['heartbeat.php', HB]]) {
    assert.doesNotMatch(strip(src), /'token_rotated_v2'/, `${name} names the marker only through lib/rt_hello.php`);
  }
});

test('the agent sends rt_cred, never its token, and re-enrolls once on the new version', () => {
  const hello = RT.slice(RT.indexOf('private Task SendHello('), RT.indexOf('private async Task<bool> AwaitWelcome('));
  assert.ok(hello.length > 0, 'SendHello exists');
  assert.match(hello, /\["rt_cred"\] = RtHelloCredential\(token, _state\.AgentUid \?\? ""\),/);
  assert.doesNotMatch(hello, /\["token"\]/, 'the hello never carries the bearer token');
  assert.match(RT, /"milepost-rt-hello-v1\|"/, 'the agent uses the pinned context');
  assert.match(WORKER, /RotateTokenForHelloV2\(portalAsks: false\);/, 'startup runs the rotation when it is still owed');
  assert.match(WORKER, /if \(heartbeat == null\) RotateTokenForHelloV2\(_portalAsksRotation\);/, 'and the main loop retries it after each good heartbeat');
  assert.match(WORKER, /if \(resp\.ContainsKey\("rotate_token"\) && resp\["rotate_token"\] is bool && \(bool\)resp\["rotate_token"\]\)\s*_portalAsksRotation = true;/,
    'the portal can ask for another rotation (it revoked the marker)');
  // Attempts are spaced out, and the spacing survives a restart: the next allowed time and the
  // count of refusals in a row live in the state file, not in memory.
  assert.doesNotMatch(WORKER, /_nextRotationAttemptUtc/, 'the next attempt time is not kept only in memory');
  assert.match(WORKER, /if \(!RotationDue\(rotated, portalAsks, now, NextRotationAttempt\(_state\.TokenRotationNextAttemptUtc, now\)\)\) return;/,
    'the persisted next-attempt time gates every attempt');
  assert.match(WORKER, /bool refused = _lastEnrollFailure != null && _lastEnrollFailure\.StartsWith\("refused", StringComparison\.Ordinal\);\s*if \(refused\) _state\.TokenRotationRefusals = Math\.Min\(_state\.TokenRotationRefusals \+ 1, 30\);/,
    'only a refusal by the portal lengthens the wait');
  assert.match(WORKER, /var wait = RotationDelay\(refused \? _state\.TokenRotationRefusals : 0, _rotationJitter\.NextDouble\(\)\);\s*_state\.TokenRotationNextAttemptUtc = \(now \+ wait\)\.ToString\("o"\);/,
    'and the wait is stored');
  assert.match(WORKER, /public static readonly TimeSpan RotationRetryInterval = TimeSpan\.FromHours\(1\);\s*public static readonly TimeSpan RotationRetryCap = TimeSpan\.FromHours\(24\);/,
    'the wait starts at an hour and is capped at a day');
  assert.match(WORKER, /_state\.TokenRotationRefusals = 0;\s*_state\.TokenRotationNextAttemptUtc = "";/, 'a successful rotation clears the back-off');
  const STATE = read('agent/EightWestAgent/AgentState.cs');
  assert.match(STATE, /public int TokenRotationRefusals \{ get; set; \}/, 'the refusal count is persisted');
  assert.match(STATE, /public string TokenRotationNextAttemptUtc \{ get; set; \} = "";/, 'and so is the next allowed attempt');
  // A data folder that could not be locked is reported in the heartbeat as a fixed word only.
  assert.match(WORKER, /_dataAclFailed = !dataAclOk;/, 'the start-up result is kept');
  assert.match(WORKER, /if \(_dataAclFailed\) body\["data_acl"\] = "failed";/, 'and sent in the heartbeat, never the reason text');
  assert.doesNotMatch(WORKER, /body\["data_acl"\] = (?!"failed";)/, 'nothing else is ever sent in that field');
  assert.match(WORKER, /_lastEnrollFailure = EnrollFailureCause\(ex\);/, 'the real cause of a failed enrollment is kept for the log');
  assert.match(WORKER, /ProtectedRuntimeStaging\.TrySecureAgentDataDirectories\(out dataAclReason\);/, 'the data folder is locked and verified at every start');
  assert.match(WORKER, /_state\.TokenRotatedForVersion = Version;/, 'and records it only after a successful re-enrollment');
});
