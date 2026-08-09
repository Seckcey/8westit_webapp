'use strict';

const { test } = require('node:test');
const assert = require('node:assert');
const crypto = require('crypto');
const { computeSign, signedPath, verify, NonceStore, safeEqual } = require('../src/serviceSign');

const SECRET = 'b'.repeat(64);

function makeHeaders({ secret = SECRET, method = 'POST', path = '/api/svc/job_result.php', body = '{}', ts, nonce } = {}) {
  ts = ts || String(Math.floor(Date.now() / 1000));
  nonce = nonce || crypto.randomUUID();
  const sign = computeSign(secret, method, path, ts, nonce, body);
  return {
    headers: {
      'x-milepost-service': secret,
      'x-milepost-timestamp': ts,
      'x-milepost-nonce': nonce,
      'x-milepost-sign': sign,
    },
    method,
    path,
    body,
  };
}

test('sign/verify round-trips a valid request', () => {
  const h = makeHeaders();
  const store = new NonceStore(300);
  const res = verify({ secret: SECRET, method: h.method, path: h.path, body: h.body, headers: h.headers, windowSecs: 300, nonceStore: store });
  assert.strictEqual(res.ok, true);
});

test('a tampered body breaks the signature', () => {
  const h = makeHeaders({ body: '{"a":1}' });
  const store = new NonceStore(300);
  const res = verify({ secret: SECRET, method: h.method, path: h.path, body: '{"a":2}', headers: h.headers, windowSecs: 300, nonceStore: store });
  assert.strictEqual(res.ok, false);
  assert.strictEqual(res.code, 'bad_signature');
});

test('a wrong secret is rejected (constant-time compare)', () => {
  const h = makeHeaders();
  h.headers['x-milepost-service'] = 'c'.repeat(64);
  const store = new NonceStore(300);
  const res = verify({ secret: SECRET, method: h.method, path: h.path, body: h.body, headers: h.headers, windowSecs: 300, nonceStore: store });
  assert.strictEqual(res.ok, false);
  assert.strictEqual(res.code, 'unauthorized');
});

test('a stale timestamp is rejected', () => {
  const old = String(Math.floor(Date.now() / 1000) - 1000);
  const h = makeHeaders({ ts: old });
  const store = new NonceStore(300);
  const res = verify({ secret: SECRET, method: h.method, path: h.path, body: h.body, headers: h.headers, windowSecs: 300, nonceStore: store });
  assert.strictEqual(res.ok, false);
  assert.strictEqual(res.code, 'stale');
});

test('a malformed nonce is rejected', () => {
  const h = makeHeaders({ nonce: 'not-a-uuid' });
  // Re-sign with the bad nonce so only the nonce shape is wrong.
  h.headers['x-milepost-sign'] = computeSign(SECRET, h.method, h.path, h.headers['x-milepost-timestamp'], 'not-a-uuid', h.body);
  h.headers['x-milepost-nonce'] = 'not-a-uuid';
  const store = new NonceStore(300);
  const res = verify({ secret: SECRET, method: h.method, path: h.path, body: h.body, headers: h.headers, windowSecs: 300, nonceStore: store });
  assert.strictEqual(res.ok, false);
  assert.strictEqual(res.code, 'bad_nonce');
});

test('a replayed nonce is rejected the second time', () => {
  const h = makeHeaders();
  const store = new NonceStore(300);
  const first = verify({ secret: SECRET, method: h.method, path: h.path, body: h.body, headers: h.headers, windowSecs: 300, nonceStore: store });
  assert.strictEqual(first.ok, true);
  const second = verify({ secret: SECRET, method: h.method, path: h.path, body: h.body, headers: h.headers, windowSecs: 300, nonceStore: store });
  assert.strictEqual(second.ok, false);
  assert.strictEqual(second.code, 'replay');
});

test('safeEqual handles unequal lengths without throwing', () => {
  assert.strictEqual(safeEqual('abc', 'abcd'), false);
  assert.strictEqual(safeEqual('abc', 'abc'), true);
});

// ── Query-aware signed path ─────────────────────────────────────────────────
// The signed path is `pathname` for an empty query and `pathname + '?' +
// rawQuery` otherwise. verify() accepts ONLY this base — the transitional
// path-only fallback was removed 2026-08-09 (T-5 tail) once both the portal
// signer and this verifier ran the query-aware rule.

function verifyPresence({ rawQuery, sign, ts, nonce, store }) {
  return verify({
    secret: SECRET,
    method: 'GET',
    path: '/internal/presence',
    rawQuery,
    body: '',
    headers: {
      'x-milepost-service': SECRET,
      'x-milepost-timestamp': ts,
      'x-milepost-nonce': nonce,
      'x-milepost-sign': sign,
    },
    windowSecs: 300,
    nonceStore: store || new NonceStore(300),
  });
}

test('an empty query signs identically to the legacy path-only base', () => {
  // Byte-compatibility anchor: with no query there is no bare '?' in the base,
  // so the four query-less backend->portal POST calls are unchanged.
  assert.strictEqual(signedPath('/internal/presence', ''), '/internal/presence');
  assert.strictEqual(signedPath('/internal/presence?agent_ids=42', ''), '/internal/presence?agent_ids=42');
  const ts = String(Math.floor(Date.now() / 1000));
  const nonce = crypto.randomUUID();
  const legacy = computeSign(SECRET, 'POST', '/api/svc/job_result.php', ts, nonce, '{}');
  const viaRule = computeSign(SECRET, 'POST', signedPath('/api/svc/job_result.php', ''), ts, nonce, '{}');
  assert.strictEqual(viaRule, legacy);
});

test('a query-carrying request verifies against the new query-aware base', () => {
  const ts = String(Math.floor(Date.now() / 1000));
  const nonce = crypto.randomUUID();
  const sign = computeSign(SECRET, 'GET', '/internal/presence?agent_ids=42,43', ts, nonce, '');
  const res = verifyPresence({ rawQuery: 'agent_ids=42,43', sign, ts, nonce });
  assert.strictEqual(res.ok, true);
});

test('a retired path-only signature over a query-carrying request is REJECTED', () => {
  // The transitional fallback is gone: a signature that ignores the query can
  // no longer authenticate a request that carries one, so agent_ids/tenant_id
  // gain real integrity protection (the whole point of the T-5 tail).
  const ts = String(Math.floor(Date.now() / 1000));
  const nonce = crypto.randomUUID();
  const legacySign = computeSign(SECRET, 'GET', '/internal/presence', ts, nonce, '');
  const res = verifyPresence({ rawQuery: 'agent_ids=42,43', sign: legacySign, ts, nonce });
  assert.strictEqual(res.ok, false);
  assert.strictEqual(res.code, 'bad_signature');
});

test('a signature over the WRONG query is rejected (agent_ids tampered)', () => {
  const ts = String(Math.floor(Date.now() / 1000));
  const nonce = crypto.randomUUID();
  // Signed for agent_ids=42,43 but the request carries 42,44: the query-aware
  // base mismatches, and there is no fallback to fall through to.
  const sign = computeSign(SECRET, 'GET', '/internal/presence?agent_ids=42,43', ts, nonce, '');
  const res = verifyPresence({ rawQuery: 'agent_ids=42,44', sign, ts, nonce });
  assert.strictEqual(res.ok, false);
  assert.strictEqual(res.code, 'bad_signature');
});
