'use strict';

/**
 * What must hold before any agent 1.27.0 is built or rolled out (token rotation for hello v2).
 * Runs in CI via `node --test "tests/repo/*.test.js"`.
 *
 *   1. A computer that can never rotate does not block its site. A re-enrollment that presents the
 *      bearer token the portal holds for its agent_uid is a rotation; its refusal is recorded on the
 *      computer and is not counted toward the per-address enrollment limit. Nothing is refused
 *      before the enrollment key is evaluated, so a leaked old token cannot block the real
 *      computer's rotation. The portal never stops asking for a rotation that is owed; the agent
 *      remembers the request, sends its token, and spreads its first attempt out. The computer
 *      page says why a rotation was refused.
 *   2. A token the portal has replaced is never put back. If the agent cannot save the new one, it
 *      keeps it in memory, retries the save every cycle, and does not restart itself meanwhile.
 *   3. state.json is protected whenever it holds a secret, not only a terminal key.
 *   4. The realtime backend trusts a hello v2 verify result for a shorter time, in a bounded cache.
 *   5. A terminal delivery request runs on its own thread, not a second thread-pool thread.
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
  assert.match(ENROLL, /WHERE action = 'enroll' AND detail LIKE 'rejected%' AND ip = \?/, 'the address limit counts rejected enrollments only');
});

test('enroll.php: a rotation is never refused before its key is evaluated, so a good key always gets through', () => {
  const refuse = ENROLL.slice(ENROLL.indexOf('$refuse = static function'), ENROLL.indexOf('json_err($message, 403);'));
  // Past the burst limit a REFUSAL is answered 429 and no row is written. That is the only place.
  assert.match(refuse, /if \(mp_rotation_refusals_since\(db\(\), \(int\)\$rotation\['tenant_id'\], \(int\)\$rotation\['id'\],\s*time\(\) - MP_ROTATION_REFUSED_BURST_SECS\) >= MP_ROTATION_REFUSED_BURST_MAX\) \{\s*json_err\('Too many attempts', 429\);\s*\}\s*mp_audit_write\(/,
    'past the burst limit a refusal is answered 429 before any row is written');
  const afterRefuse = ENROLL.indexOf('json_err($message, 403);');
  const beforeKey = ENROLL.slice(afterRefuse, ENROLL.indexOf("$ek = tenant_resolve_by('enrollment_key'"));
  assert.ok(afterRefuse > 0 && beforeKey.length > 0, 'the slice between the refuse function and the key lookup exists');
  assert.doesNotMatch(beforeKey, /mp_rotation_refusals_since|MP_ROTATION_REFUSED_BURST/, 'nothing about refusals is checked before the key is looked up');
  assert.match(beforeKey, /if \(\$rotation === null\) \{[\s\S]*?ENROLL_FAIL_MAX[\s\S]*?\}\s*$/, 'only an ordinary enrollment is held to the per-address limit there');
  assert.equal((ENROLL.match(/json_err\('Too many attempts', 429\)/g) || []).length, 2, 'the only two 429 answers are the address limit and the refusal burst');
  assert.match(read('portal/tests/rt_hello_mysql_test.php'), /'a rotation with a good key gets through in the middle of a burst of refused ones'/, 'and the endpoint test proves it against MySQL');
});

test('the portal never stops asking for a rotation that is owed, and the computer page says why one was refused', () => {
  assert.match(HB, /if \(mp_rotation_needed\(\$ver !== '' \? \$ver : \(string\)\(\$agent\['agent_version'\] \?\? ''\), \$rotated, \$heartbeatPlatform\)\) \$resp\['rotate_token'\] = true;/,
    'the rotate directive is sent whenever a rotation is owed');
  assert.doesNotMatch(HB + LIB, /mp_rotation_directive|MP_ROTATION_REFUSED_QUIET_SECS/, 'a refusal on record never silences it');
  assert.doesNotMatch(stripPhp(HB), /token_rotation_refused|mp_rotation_refusals_since|mp_rotation_last_refusal/, 'the heartbeat does not read refusals at all');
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

test('the agent presents its token, remembers the portal’s request, and spreads its first attempt out', () => {
  assert.match(WORKER, /var resp = PostPortal\(instruction == null \? "\/api\/enroll\.php" : "\/api\/enroll_exchange\.php",\s*body, auth: !string\.IsNullOrEmpty\(_state\.AuthToken\)\);/,
    'both enrollment routes send an existing bearer on rotation and omit it on first enrollment');
  assert.match(WORKER, /if \(resp\.ContainsKey\("rotate_token"\) && resp\["rotate_token"\] is bool && \(bool\)resp\["rotate_token"\]\)\s*_portalAsksRotation = true;/,
    'a request from the portal is only ever switched on by a heartbeat');
  assert.equal((stripCs(WORKER).match(/_portalAsksRotation = false;/g) || []).length, 1, 'and switched off in one place');
  const rotate = stripCs(WORKER.slice(WORKER.indexOf('private void RotateTokenForHelloV2(bool portalAsks)'), WORKER.indexOf('private readonly Random _rotationJitter')));
  assert.match(rotate, /if \(Enroll\(\)\)\s*\{[\s\S]*?_portalAsksRotation = false;/, 'which is a rotation that succeeded');
  assert.match(WORKER, /public static readonly TimeSpan FirstRotationSpread = TimeSpan\.FromMinutes\(15\);/);
  const delayAt = rotate.indexOf('if (FirstRotationNeedsDelay(rotated, _state.TokenRotationRefusals, _state.TokenRotationNextAttemptUtc))');
  const dueAt = rotate.indexOf('if (!RotationDue(rotated, portalAsks, now,');
  assert.ok(delayAt > 0 && dueAt > delayAt, 'the first-attempt wait is decided before anything is sent');
  assert.match(rotate, /_state\.TokenRotationNextAttemptUtc = \(now \+ first\)\.ToString\("o"\);\s*SaveStateQuiet\(\);/, 'and the chosen time is kept, so a restart does not draw again');
});

test('a token the portal has replaced is never put back, and nothing restarts the agent until it is saved', () => {
  const apply = stripCs(STATE.slice(STATE.indexOf('public bool ApplyEnrollmentToken(string authToken)'), STATE.indexOf('public bool HasPendingTokenSave()')));
  assert.match(apply, /AuthToken = authToken;\s*TerminalAgentId = 0;\s*_tokenSavePending = true;\s*try \{ Save\(\); \}\s*catch \(Exception ex\)\s*\{[\s\S]*?return false;\s*\}/,
    'the new token is adopted first; a failed save is reported, not thrown');
  assert.doesNotMatch(apply, /oldToken|AuthToken = (?!authToken;)/, 'nothing restores the earlier token');
  assert.doesNotMatch(apply, /throw;/, 'and the failure does not escape');
  assert.match(STATE, /File\.Move\(tempPath, FilePath\);\s*_tokenSavePending = false;/, 'any later successful save settles it');
  assert.doesNotMatch(stripCs(WORKER), /_state\.TokenRotatedForVersion = Version;[^}]{0,200}_state\.Save\(\);/,
    'the rotation and first-enrollment paths save quietly, so a failed write cannot abort them');
  const loopAt = WORKER.indexOf('private void MainLoop()');
  const loop = stripCs(WORKER.slice(loopAt, loopAt + 6000));
  assert.match(loop, /bool portalContact = false;\s*_state\.RetryPendingTokenSave\(\);\s*try/, 'the save is retried every cycle, whether or not the portal answers');
  assert.match(loop, /bool restartsHeld = RestartsHeld\(_state\.HasPendingTokenSave\(\)\);/, 'the loop knows when a token is only in memory');
  // S6 passes the hold through every answered cycle, including a withdrawn offer.
  assert.match(loop, /portalContact = true;\s*PublishUpdate\(_pendingUpdate\);/);
  assert.match(WORKER, /var held = RestartsHeld\(_state\.HasPendingTokenSave\(\)\);[\s\S]{0,120}Updater\.MaybeUpdate\(directive, _cfg, _state, held\);/);
  const session = read('agent/EightWestAgent/UpdateSession.cs');
  assert.match(stripCs(session), /if \(ops\.RestartsHeld\(\) \|\| !CurrentForLaunch\(offer, seen\) \|\| Expired\(\)\s*\|\| Interlocked\.CompareExchange\(ref admitted, 1, 0\) != 0\) return;\s*ops\.Record\(/);
  assert.match(loop, /if \(!restartsHeld && \(DateTime\.UtcNow - _lastSelfHealCheck\)\.TotalMinutes >= 5\)\s*\{\s*_lastSelfHealCheck = DateTime\.UtcNow;\s*SelfHeal\.CheckStaleBinary\(_state\);/,
    'and no self-restart');
  assert.equal((stripCs(WORKER).match(/Updater\.MaybeUpdate\(/g) || []).length, 1, 'that is the only place the agent updates itself');
  assert.match(WORKER, /public static bool RestartsHeld\(bool tokenSavePending\) => tokenSavePending;/);
});

test('state.json is protected whenever it holds a secret', () => {
  assert.match(STATE, /return !testOverride && \(!string\.IsNullOrEmpty\(terminalKey\) \|\| !string\.IsNullOrEmpty\(authToken\)\);/, 'the bearer token counts, not only the terminal key');
  assert.match(STATE, /var protectTerminalState = StateFileNeedsProtection\(TerminalKey, AuthToken,\s*StorageDirectoryOverrideForTests != null\);/, 'and Save() uses that rule');
  assert.doesNotMatch(stripCs(STATE), /protectTerminalState = !string\.IsNullOrEmpty\(TerminalKey\)/, 'the terminal-key-only rule is gone');
});

test('the realtime backend trusts a hello v2 verify result for a shorter time, in a bounded cache', () => {
  const AUTH = read('realtime/backend/src/wsAuth.js');
  const CONFIG = read('realtime/backend/src/config.js');
  assert.match(CONFIG, /VERIFY_CACHE_TTL_V2_SECS: intEnv\('VERIFY_CACHE_TTL_V2_SECS', 60\),/, 'default 60 s');
  assert.match(AUTH, /this\.ttlV2Ms = Math\.min\(this\.ttlMs, v2Secs \* 1000\);/, 'never longer than the general TTL');
  const v2 = AUTH.slice(AUTH.indexOf('async verifyV2('), AUTH.indexOf('/** Invalidate a cached entry'));
  assert.equal((v2.match(/this\._cacheSet\(hash, result, this\.ttlV2Ms\);/g) || []).length, 2, 'both the accepted and the refused result use it');
  assert.doesNotMatch(v2, /this\._cacheSet\(hash, result\);/, 'none falls back to the long TTL');
  assert.match(CONFIG, /VERIFY_CACHE_MAX_ENTRIES: intEnv\('VERIFY_CACHE_MAX_ENTRIES', 10000\),/, 'the cache has a size limit');
  assert.match(AUTH, /while \(this\.cache\.size >= this\.maxEntries\) this\.cache\.delete\(this\.cache\.keys\(\)\.next\(\)\.value\);/, 'and drops its oldest results to stay inside it');
});

test('a terminal delivery request runs on its own thread, not a second thread-pool thread', () => {
  const bounded = stripCs(API.slice(API.indexOf('public static bool TryRunBoundedOperation('), API.indexOf('private static bool TryReadBudget(')));
  assert.match(bounded, /var task = Task\.Factory\.StartNew\(\(\) =>[\s\S]*?\}, System\.Threading\.CancellationToken\.None, TaskCreationOptions\.LongRunning, TaskScheduler\.Default\);/,
    'the request itself runs on a dedicated thread');
  assert.doesNotMatch(bounded, /Task\.Run\(/);
  const term = stripCs(TERM);
  const senders = term.slice(term.indexOf('private Task<TerminalReply> Send('), term.indexOf('public void Dispose()'));
  assert.equal((senders.match(/return Task\.Run\(\(\) =>/g) || []).length, 2, 'each sender uses one pool thread, which only watches the deadline');
  assert.doesNotMatch(senders, /LongRunning/, 'and does not start a second dedicated thread for that');
  assert.match(read('agent/EightWestAgent.Tests/TerminalDeliveryApiTests.cs'), /"a delivery request in flight holds at most one thread-pool thread \(the request itself runs on its own thread\)"/,
    'and the harness measures it');
});
