import test from 'node:test';
import assert from 'node:assert/strict';
import { emptyPlan } from '../src/model.js';
import { fingerprint, readPending, rememberPending, saveShared, loadShared } from '../src/shared.js';
test('pending draft preserves its original account, operation and baseline across tab reload', () => {
  let raw; const storage = { getItem: () => raw, setItem: (_, value) => { raw = value; }, removeItem: () => { raw = null; } };
  const operation = { base: emptyPlan(), request: { account: 'synthetic-owner', operationId: crypto.randomUUID(), expectedRevision: '', plan: emptyPlan() } };
  assert.equal(rememberPending(operation, storage), ''); assert.deepEqual(readPending(storage).value, operation);
  assert.equal(rememberPending(null, storage), ''); assert.equal(readPending(storage).value, null);
});
test('corrupt recovery text and failed writes remain visible; storage is not cleared by a read', () => {
  const storage = { getItem: () => '{broken', removeItem: () => assert.fail('must not clear'), setItem: () => { throw new Error('Quota'); } };
  assert.equal(readPending(storage).raw, '{broken'); assert.ok(readPending(storage).error);
  assert.match(rememberPending({}, storage), /left untouched/);
  assert.match(rememberPending({}, { getItem: () => null, setItem: storage.setItem }), /cannot keep a recovery draft/);
});
test('network/HTML/error responses never imply a successful or empty saved plan', async () => {
  await assert.rejects(saveShared({}, async () => { throw new Error('offline'); }), /could not be confirmed/);
  await assert.rejects(loadShared(async () => new Response('Sign in')), /could not be loaded/);
  await assert.rejects(saveShared({ operationId: 'expected' }, async () => Response.json({ account: 'owner', imports: [], plan: emptyPlan() })), /could not be confirmed/);
});
test('import fingerprint ignores JSON object key order', async () => {
  const a = { ...emptyPlan(), overrides: { 'MP-PRE-005': { notes: 'a' }, 'MP-PRE-003': { owner: 'b' } } };
  const b = { ...emptyPlan(), overrides: { 'MP-PRE-003': { owner: 'b' }, 'MP-PRE-005': { notes: 'a' } } };
  assert.equal(await fingerprint(a), await fingerprint(b));
});
