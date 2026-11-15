'use strict';

/**
 * How long the backend trusts a verify result without asking the portal again.
 *
 * A raw-token (hello v1) result is kept for VERIFY_CACHE_TTL_SECS. A hello v2 credential is derived
 * from the agent's token and dies when that token is rotated, so its result is kept for the shorter
 * VERIFY_CACHE_TTL_V2_SECS: a credential the portal has just retired stops working here within a
 * minute.
 */

const test = require('node:test');
const assert = require('node:assert');
const { AgentAuthenticator } = require('../src/wsAuth');

const UID = '6f1c2a40-7d1e-4c55-9b0a-2f3e4d5c6b7a';
const CRED = 'ab'.repeat(32);
const OK = { ok: true, agent_id: 42, client_id: 3, site_id: null, site: 'HQ', hostname: 'PC', display_name: 'PC', policy_etag: 'p', tenant_id: 5 };

function build(cfg = {}) {
  const state = { now: 1_000_000, calls: [], answer: OK };
  const portal = { post: async (name, body) => { state.calls.push({ name, body }); return state.answer; } };
  const log = { warn() {}, info() {}, error() {}, debug() {} };
  const auth = new AgentAuthenticator(portal, { VERIFY_CACHE_TTL_SECS: 300, VERIFY_CACHE_TTL_V2_SECS: 60, ...cfg }, log, { now: () => state.now });
  return { auth, state };
}

test('a hello v2 result is cached for 60 s, a raw-token result for 300 s', async () => {
  const { auth, state } = build();
  assert.strictEqual((await auth.verifyV2(UID, CRED)).ok, true);
  state.now += 59_999;
  assert.strictEqual((await auth.verifyV2(UID, CRED)).ok, true);
  assert.strictEqual(state.calls.length, 1, 'inside 60 s the portal is not asked again');
  state.now += 1;
  await auth.verifyV2(UID, CRED);
  assert.strictEqual(state.calls.length, 2, 'at 60 s it is');

  const raw = build();
  await raw.auth.verify('a-raw-credential-value');
  raw.state.now += 299_999;
  await raw.auth.verify('a-raw-credential-value');
  assert.strictEqual(raw.state.calls.length, 1, 'a raw-token result is still kept for the full 300 s');
  raw.state.now += 1;
  await raw.auth.verify('a-raw-credential-value');
  assert.strictEqual(raw.state.calls.length, 2);
});

test('a credential the portal retires stops working within the short window', async () => {
  const { auth, state } = build();
  assert.strictEqual((await auth.verifyV2(UID, CRED)).ok, true);
  state.answer = { ok: false, error: 'unknown token' };   // the agent rotated its token: the portal now refuses this credential
  state.now += 30_000;
  assert.strictEqual((await auth.verifyV2(UID, CRED)).ok, true, 'still served from the cache for now');
  state.now += 30_000;
  const after = await auth.verifyV2(UID, CRED);
  assert.deepStrictEqual(after, { ok: false, reason: 'unknown_token' }, 'a minute after it was first verified it is refused');
  assert.strictEqual(state.calls.length, 2);
});

test('a refused hello v2 credential is also remembered only for the short window', async () => {
  const { auth, state } = build();
  state.answer = { ok: false, error: 'unknown token' };
  assert.strictEqual((await auth.verifyV2(UID, CRED)).ok, false);
  state.now += 59_000;
  await auth.verifyV2(UID, CRED);
  assert.strictEqual(state.calls.length, 1, 'a flood of one bad credential does not hammer the portal');
  state.answer = OK;
  state.now += 1_000;
  assert.strictEqual((await auth.verifyV2(UID, CRED)).ok, true, 'and a credential that becomes good is accepted a minute later');
});

test('the short window is never longer than the general one, and defaults to 60 s', async () => {
  const short = build({ VERIFY_CACHE_TTL_SECS: 30, VERIFY_CACHE_TTL_V2_SECS: 600 });
  assert.strictEqual(short.auth.ttlV2Ms, 30_000, 'capped at the general TTL');
  const unset = build({ VERIFY_CACHE_TTL_V2_SECS: undefined });
  assert.strictEqual(unset.auth.ttlV2Ms, 60_000, 'a missing setting means 60 s');
  const zero = build({ VERIFY_CACHE_TTL_V2_SECS: 0 });
  await zero.auth.verifyV2(UID, CRED);
  await zero.auth.verifyV2(UID, CRED);
  assert.strictEqual(zero.state.calls.length, 2, '0 turns the hello v2 cache off');
  const bad = build({ VERIFY_CACHE_TTL_V2_SECS: -5 });
  assert.strictEqual(bad.auth.ttlV2Ms, 60_000, 'a nonsense setting falls back to 60 s');
});

test('the token and the credential never appear in a cache key', async () => {
  const { auth } = build();
  await auth.verifyV2(UID, CRED);
  await auth.verify('a-raw-credential-value');
  for (const key of auth.cache.keys()) {
    assert.match(key, /^[a-f0-9]{64}$/, 'keys are digests');
    assert.ok(!key.includes(CRED) && !key.includes('a-raw-credential-value'));
  }
});

test('the cache never holds more than its limit: expired results go first, then the oldest', async () => {
  const { auth, state } = build({ VERIFY_CACHE_MAX_ENTRIES: 3 });
  const cred = (n) => String(n).repeat(64).slice(0, 64).replace(/[^a-f0-9]/g, 'a');
  await auth.verifyV2(UID, cred(1));
  await auth.verifyV2(UID, cred(2));
  state.now += 59_000;
  await auth.verify('a-raw-credential-value');           // kept for 300 s
  assert.strictEqual(auth.cache.size, 3);
  state.now += 2_000;                                     // the two hello v2 results have now expired
  await auth.verifyV2(UID, cred(3));
  assert.strictEqual(auth.cache.size, 2, 'expired results are dropped to make room');
  await auth.verifyV2(UID, cred(4));
  await auth.verifyV2(UID, cred(5));
  assert.strictEqual(auth.cache.size, 3, 'the limit holds');
  const calls = state.calls.length;
  await auth.verify('a-raw-credential-value');
  assert.strictEqual(state.calls.length, calls + 1, 'the oldest live result was the one dropped, so it is asked again');
  await auth.verifyV2(UID, cred(5));
  assert.strictEqual(state.calls.length, calls + 1, 'and the newest is still served from the cache');
  assert.ok(auth.cache.size <= 3);

  const unset = build({ VERIFY_CACHE_MAX_ENTRIES: undefined });
  assert.strictEqual(unset.auth.maxEntries, 10000, 'a missing setting means 10000');
  const bad = build({ VERIFY_CACHE_MAX_ENTRIES: 0 });
  assert.strictEqual(bad.auth.maxEntries, 10000, 'a nonsense setting falls back to 10000');
});
