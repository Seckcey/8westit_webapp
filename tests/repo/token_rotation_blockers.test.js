'use strict';

/**
 * What must hold before any agent 1.27.0 is built or rolled out (token rotation for hello v2).
 * Runs in CI via `node --test "tests/repo/*.test.js"`.
 *
 *   1. A computer that can never rotate does not block its site. A re-enrollment that presents the
 *      bearer token the portal holds for its agent_uid is a rotation; its refusal is recorded on the
 *      computer and is not counted toward the per-address enrollment limit. The heartbeat stops
 *      asking for a day, and the computer page says why. The agent sends that token, and spreads
 *      its first attempt out.
 *   2. A token the portal has replaced is never put back. If the agent cannot save the new one, it
 *      keeps it in memory and retries the save.
 *   3. state.json is protected whenever it holds a secret, not only a terminal key.
 *   4. The realtime backend trusts a hello v2 verify result for a shorter time.
 *   5. A terminal delivery request holds no thread-pool thread.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripPhp = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
const stripCs = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '').replace(/([^:"'])\/\/.*$/gm, '$1');
const ENROLL = stripPhp(read('portal/public/api/enroll.php'));
const HB = read('portal/public/api/heartbeat.php');
const LIB = read('portal/lib/rt_hello.php');
const PAGE = read('portal/public/agent.php');
const WORKER = read('agent/EightWestAgent/Worker.cs');
const STATE = read('agent/EightWestAgent/AgentState.cs');
const API = read('agent/EightWestAgent/ApiClient.cs');
const TERM = read('agent/EightWestAgent/EndpointTerminalWorker.cs');
const CI = read('.github/workflows/ci.yml');

test('enroll.php: a proven rotation that is refused is recorded on the computer, not counted against the address', () => {
  assert.match(ENROLL, /\$rotation = mp_enroll_rotation_agent\(db\(\), \$uid, bearer_token\(\)\);/, 'the rotation is proven with the bearer token');
  assert.match(LIB, /if \(\$stored === '' \|\| !hash_equals\(\$stored, hash\('sha256', \$bearer\)\)\) return null;/, 'in constant time, against the stored hash');
  assert.match(LIB, /'SELECT id, tenant_id, auth_token_hash FROM agents WHERE agent_uid = \? AND is_archived = 0'/, 'for that agent_uid only');
  const refuse = ENROLL.slice(ENROLL.indexOf('$refuse = static function'), ENROLL.indexOf('json_err($message, 403);'));
  assert.match(refuse, /if \(\$rotation !== null\) \{[\s\S]*?mp_audit_write\(db\(\), \(int\)\$rotation\['tenant_id'\], null, \(int\)\$rotation\['id'\], 'token_rotation_refused',\s*'reason=' \. mp_rotation_refusal_reason\(\$reason\), client_ip\(\), false\);[\s\S]*?\} else \{\s*audit\(null, null, 'enroll', \$enrollDetail\);\s*\}/,
    'a refused rotation is written as token_rotation_refused under the tenant of that computer; anything else as before');
  // Every refusal goes through that one function, so none can be counted by mistake.
  assert.equal((ENROLL.match(/audit\(null, null, 'enroll', 'rejected/g) || []).length, 1, 'only the address limit itself still writes a rejected row directly');
  assert.match(ENROLL, /audit\(null, null, 'enroll', 'rejected throttled host=' \. \$hostname\);/);
  assert.equal((ENROLL.match(/\$refuse\(/g) || []).length, 4, 'the four refusal sites all use it');
  // The per-address limit counts only rejected enrollments, and a proven rotation is not held to it.
  assert.match(ENROLL, /WHERE action = 'enroll' AND detail LIKE 'rejected%' AND ip = \?/, 'the limit counts rejected enrollments only');
  const gate = ENROLL.slice(ENROLL.lastIndexOf('if ($rotation !== null) {'), ENROLL.indexOf("$ek = tenant_resolve_by('enrollment_key'"));
  assert.match(gate, /if \(mp_rotation_refusals_since\(db\(\), \(int\)\$rotation\['tenant_id'\], \(int\)\$rotation\['id'\],\s*time\(\) - MP_ROTATION_REFUSED_BURST_SECS\) >= MP_ROTATION_REFUSED_BURST_MAX\) \{\s*json_err\('Too many attempts', 429\);/,
    'a computer that keeps asking is slowed down on its own account');
  assert.match(gate, /\} else \{[\s\S]*?ENROLL_FAIL_MAX[\s\S]*?\}\s*$/, 'and only an ordinary enrollment is held to the per-address limit');
});

test('heartbeat.php and the computer page: a refused computer is not asked again for a day, and its page says why', () => {
  assert.match(HB, /if \(mp_rotation_directive\(db\(\), \$heartbeatTenantId, \(int\)\$agent\['id'\],[\s\S]{0,120}\$rotated, time\(\)\)\) \$resp\['rotate_token'\] = true;/,
    'the rotate directive goes through the refusal check');
  assert.doesNotMatch(HB, /if \(mp_rotation_needed\(/, 'and is no longer sent on need alone');
  assert.match(LIB, /const MP_ROTATION_REFUSED_QUIET_SECS = 86400;/);
  assert.match(LIB, /return mp_rotation_refusals_since\(\$pdo, \$tenantId, \$agentId, \$now - MP_ROTATION_REFUSED_QUIET_SECS\) === 0;[\s\S]{0,80}catch \(Throwable \$e\) \{\s*return true;/,
    'a read problem never withholds the directive');
  for (const fn of ['mp_rotation_refusals_since', 'mp_rotation_last_refusal']) {
    const body = LIB.slice(LIB.indexOf(`function ${fn}(`), LIB.indexOf('\n}\n', LIB.indexOf(`function ${fn}(`)));
    assert.match(body, /FROM audit_log WHERE tenant_id = \? AND agent_id = \? AND action = \?/, `${fn} reads one computer in one tenant`);
  }
  assert.match(PAGE, /\$rotationNotice = mp_rotation_refusal_notice\(db\(\), \$agent, time\(\)\);/, 'the computer page asks for the notice');
  assert.match(PAGE, /<\?php if \(\$rotationNotice !== null\): \?>\s*<div class="alert alert-warning" id="rotation-refused">[\s\S]*?<\?= e\(\$rotationNotice\['text'\]\) \?>/,
    'and shows the reason, escaped, in an existing warning style');
  assert.match(read('portal/lib/audit_trail.php'), /'token_rotation_refused' => 'A computer could not renew its sign-in key',/, 'the activity trail names it plainly');
  assert.match(CI, /php portal\/tests\/rotation_refused_test\.php/, 'its test runs in CI');
});

test('the agent presents its token on a re-enrollment and spreads its first attempt out', () => {
  assert.match(WORKER, /var resp = PostPortal\("\/api\/enroll\.php", body, auth: !string\.IsNullOrEmpty\(_state\.AuthToken\)\);/,
    'a computer that holds a token sends it; a first enrollment sends none');
  assert.match(WORKER, /public static readonly TimeSpan FirstRotationSpread = TimeSpan\.FromMinutes\(15\);/);
  const rotate = stripCs(WORKER.slice(WORKER.indexOf('private void RotateTokenForHelloV2(bool portalAsks)'), WORKER.indexOf('private readonly Random _rotationJitter')));
  const delayAt = rotate.indexOf('if (FirstRotationNeedsDelay(rotated, _state.TokenRotationRefusals, _state.TokenRotationNextAttemptUtc))');
  const dueAt = rotate.indexOf('if (!RotationDue(rotated, portalAsks, now,');
  assert.ok(delayAt > 0 && dueAt > delayAt, 'the first-attempt wait is decided before anything is sent');
  assert.match(rotate, /_state\.TokenRotationNextAttemptUtc = \(now \+ first\)\.ToString\("o"\);\s*SaveStateQuiet\(\);/, 'and the chosen time is kept, so a restart does not draw again');
});

test('a token the portal has replaced is never put back', () => {
  const apply = stripCs(STATE.slice(STATE.indexOf('public bool ApplyEnrollmentToken(string authToken)'), STATE.indexOf('public bool HasPendingTokenSave()')));
  assert.match(apply, /AuthToken = authToken;\s*TerminalAgentId = 0;\s*_tokenSavePending = true;\s*try \{ Save\(\); \}\s*catch \(Exception ex\)\s*\{[\s\S]*?return false;\s*\}/,
    'the new token is adopted first; a failed save is reported, not thrown');
  assert.doesNotMatch(apply, /oldToken|AuthToken = (?!authToken;)/, 'nothing restores the earlier token');
  assert.doesNotMatch(apply, /throw;/, 'and the failure does not escape');
  assert.match(STATE, /File\.Move\(tempPath, FilePath\);\s*_tokenSavePending = false;/, 'any later successful save settles it');
  const beat = stripCs(WORKER.slice(WORKER.indexOf('private int Heartbeat()'), WORKER.indexOf('private int Heartbeat()') + 900));
  assert.match(beat, /var resp = PostPortal\("\/api\/heartbeat\.php", BuildHeartbeatBody\(\)\);\s*_state\.RetryPendingTokenSave\(\);/, 'every heartbeat retries a save that is still owed');
  assert.doesNotMatch(stripCs(WORKER), /_state\.TokenRotatedForVersion = Version;[^}]{0,200}_state\.Save\(\);/,
    'the rotation and first-enrollment paths save quietly, so a failed write cannot abort them');
});

test('state.json is protected whenever it holds a secret', () => {
  assert.match(STATE, /return !testOverride && \(!string\.IsNullOrEmpty\(terminalKey\) \|\| !string\.IsNullOrEmpty\(authToken\)\);/, 'the bearer token counts, not only the terminal key');
  assert.match(STATE, /var protectTerminalState = StateFileNeedsProtection\(TerminalKey, AuthToken,\s*StorageDirectoryOverrideForTests != null\);/, 'and Save() uses that rule');
  assert.doesNotMatch(stripCs(STATE), /protectTerminalState = !string\.IsNullOrEmpty\(TerminalKey\)/, 'the terminal-key-only rule is gone');
});

test('the realtime backend trusts a hello v2 verify result for a shorter time', () => {
  const AUTH = read('realtime/backend/src/wsAuth.js');
  assert.match(read('realtime/backend/src/config.js'), /VERIFY_CACHE_TTL_V2_SECS: intEnv\('VERIFY_CACHE_TTL_V2_SECS', 60\),/, 'default 60 s');
  assert.match(AUTH, /this\.ttlV2Ms = Math\.min\(this\.ttlMs, v2Secs \* 1000\);/, 'never longer than the general TTL');
  const v2 = AUTH.slice(AUTH.indexOf('async verifyV2('), AUTH.indexOf('/** Invalidate a cached entry'));
  assert.equal((v2.match(/this\._cacheSet\(hash, result, this\.ttlV2Ms\);/g) || []).length, 2, 'both the accepted and the refused result use it');
  assert.doesNotMatch(v2, /this\._cacheSet\(hash, result\);/, 'none falls back to the long TTL');
});

test('a terminal delivery request holds no thread-pool thread', () => {
  const term = stripCs(TERM);
  assert.equal((term.match(/return Task\.Factory\.StartNew\(\(\) =>/g) || []).length, 2, 'both senders start on their own thread');
  assert.equal((term.match(/\}, cancellation, TaskCreationOptions\.LongRunning, TaskScheduler\.Default\);/g) || []).length, 2);
  assert.doesNotMatch(term.slice(term.indexOf('private Task<TerminalReply> Send(')), /Task\.Run\(\(\) =>/, 'neither blocks a pool thread');
  const bounded = stripCs(API.slice(API.indexOf('public static bool TryRunBoundedOperation('), API.indexOf('private static bool TryReadBudget(')));
  assert.match(bounded, /var task = Task\.Factory\.StartNew\(\(\) =>[\s\S]*?\}, System\.Threading\.CancellationToken\.None, TaskCreationOptions\.LongRunning, TaskScheduler\.Default\);/,
    'the bounded operation itself runs on its own thread');
  assert.doesNotMatch(bounded, /Task\.Run\(/);
  assert.match(read('agent/EightWestAgent.Tests/TerminalDeliveryApiTests.cs'), /"a delivery request in flight holds no thread-pool thread \(it runs on its own threads\)"/, 'and the harness measures it');
});
