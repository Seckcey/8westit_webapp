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
  assert.match(code, /if \(mp_token_rotated\(\$a\['capabilities_json'\] \?\? null\)\) json_out\(\['ok' => false, 'error' => 'unknown token'\]\);/,
    'a rotated agent is refused on the raw-token path');
  assert.match(LIB, /hash_equals\(\$expected, \$presented\)/, 'constant-time compare');
  assert.match(LIB, /hash_hmac\('sha256', MP_RT_HELLO_CONTEXT \. \$agentUid, \(string\)hex2bin\(\$tokenDigestHex\)\)/,
    'rt_cred = HMAC(raw sha256(token), context | uid)');
});

test('the rotation marker is server-side only and gates the terminal key and v2 grants', () => {
  assert.match(ENROLL, /\$enrollCaps = mp_enroll_capabilities_json\(\$ver\);/, 'enroll.php derives the marker from the enrolling version');
  assert.match(ENROLL, /agent_version=\?, capabilities_json=\?, rustdesk_status_json=NULL,/, 're-enrollment writes it');
  assert.match(ENROLL, /os_name, os_version, agent_version, capabilities_json, last_seen_at\)/, 'a first enrollment writes it');
  assert.match(HB, /\$capSet = mp_heartbeat_keep_rotation\(\$capSet, \$agent\['capabilities_json'\] \?\? null\);/,
    'the heartbeat drops a claimed marker and keeps a stored one');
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
  assert.match(WORKER, /RotateTokenForHelloV2\(\);/, 'startup runs the one-time rotation');
  assert.match(WORKER, /_state\.TokenRotatedForVersion = Version;/, 'and records it only after a successful re-enrollment');
});
