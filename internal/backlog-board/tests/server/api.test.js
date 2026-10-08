import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import { Miniflare } from 'miniflare';
import { emptyPlan } from '../../src/model.js';

let runtime, db;
before(async () => {
  runtime = new Miniflare({ modules: true, scriptPath: 'dist/server/index.js', compatibilityDate: '2026-05-15', d1Databases: { DB: 'backlog-synthetic-api' } });
  db = await runtime.getD1Database('DB');
  for (const file of (await readdir('drizzle')).filter(file => file.endsWith('.sql')).sort()) {
    for (const statement of (await readFile(`drizzle/${file}`, 'utf8')).split('--> statement-breakpoint').filter(value => value.trim())) await db.prepare(statement).run();
  }
});
after(async () => { await runtime?.dispose(); });
const account = () => `synthetic-${crypto.randomUUID()}`;
const change = (owner, expectedRevision = '', plan = emptyPlan(), extra = {}) => ({ account: owner, operationId: crypto.randomUUID(), expectedRevision, plan, ...extra });
async function request(owner, body, headers = {}) {
  const response = await runtime.dispatchFetch('https://board.test/api/plan', { method: body ? 'POST' : 'GET', headers: { ...(owner ? { 'oai-authenticated-user-id': owner } : {}), ...(body ? { Origin: 'https://board.test', 'Content-Type': 'application/json' } : {}), ...headers }, ...(body ? { body: JSON.stringify(body) } : {}) });
  return { status: response.status, data: await response.json(), headers: response.headers };
}
test('requires identity and keeps account data separate', async () => {
  assert.equal((await request(null)).status, 401);
  const a = account(), b = account();
  const plan = { ...emptyPlan(), overrides: { 'MP-PRE-005': { notes: 'Owner A only' } } };
  assert.equal((await request(a, change(a, '', plan))).status, 200);
  assert.deepEqual((await request(b)).data.plan, emptyPlan());
  assert.equal((await request(b, change(a, '', plan))).status, 400);
  assert.equal((await request(a)).data.plan.overrides['MP-PRE-005'].notes, 'Owner A only');
});
test('rejects cross-origin writes and unsupported source mutation without creating records', async () => {
  const a = account();
  assert.equal((await request(a, change(a), { Origin: 'https://foreign.test' })).status, 403);
  assert.equal((await request(a, change(a, '', { ...emptyPlan(), evidence: 'accepted' }))).status, 400);
  assert.equal((await request(a, change(a, '', { ...emptyPlan(), overrides: { 'MP-PRE-005': { outcome: 'Overwrite source' } } }))).status, 400);
  assert.deepEqual((await request(a)).data.plan, emptyPlan());
});
test('simultaneous stale saves have exactly one winner and retain the other draft as conflict', async () => {
  const a = account();
  const inputs = ['one', 'two'].map(notes => change(a, '', { ...emptyPlan(), overrides: { 'MP-PRE-005': { notes } } }));
  const results = await Promise.all(inputs.map(input => request(a, input)));
  assert.deepEqual(results.map(result => result.status).sort(), [200, 409]);
  assert.equal((await db.prepare('SELECT COUNT(*) AS count FROM backlog_revisions WHERE owner_id = ?').bind(a).first()).count, 1);
});
test('lost-response retry returns original receipt plus newer head, without duplicate revisions', async () => {
  const a = account(), first = change(a, '', { ...emptyPlan(), overrides: { 'MP-PRE-005': { notes: 'First' } } });
  const committed = await request(a, first); assert.equal(committed.status, 200);
  const second = change(a, first.operationId, { ...committed.data.plan, overrides: { 'MP-PRE-005': { notes: 'Newer' } } });
  assert.equal((await request(a, second)).status, 200);
  const replay = await request(a, first);
  assert.equal(replay.status, 200); assert.equal(replay.data.receipt.operationId, first.operationId);
  assert.equal(replay.data.receipt.replayed, true); assert.equal(replay.data.plan.revision, second.operationId);
  assert.equal(replay.data.plan.overrides['MP-PRE-005'].notes, 'Newer');
  assert.equal((await db.prepare('SELECT COUNT(*) AS count FROM backlog_revisions WHERE owner_id = ?').bind(a).first()).count, 2);
  assert.equal((await request(a, { ...first, plan: emptyPlan() })).data.code, 'operation_reused');
});
test('parallel identical operation retries produce one receipt and one revision', async () => {
  const a = account(), input = change(a);
  const results = await Promise.all(Array.from({ length: 6 }, () => request(a, input)));
  assert.ok(results.every(result => result.status === 200 && result.data.receipt.operationId === input.operationId));
  assert.equal((await db.prepare('SELECT COUNT(*) AS count FROM backlog_revisions WHERE owner_id = ?').bind(a).first()).count, 1);
});
test('import receipt and stable remapping are atomic with plan; repeated import is not duplicated', async () => {
  const a = account(), id = 'LOCAL-aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', oldId = 'LOCAL-bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
  const plan = { ...emptyPlan(), custom: [{ id, app: 'id', title: 'Imported task', outcome: 'Keep it', status: 'Planned', priority: 'P2', owner: '', next: '', notes: '', dependencies: [] }] };
  const input = change(a, '', plan, { importDigest: 'a'.repeat(64), importMapping: { [oldId]: id } });
  const results = await Promise.all([request(a, input), request(a, { ...input, operationId: crypto.randomUUID() })]);
  assert.deepEqual(results.map(result => result.status).sort(), [200, 409]);
  assert.equal(results.find(result => result.status === 409).data.code, 'already_imported');
  const stored = await db.prepare('SELECT import_mapping, plan_json FROM backlog_revisions WHERE owner_id = ?').bind(a).first();
  assert.deepEqual(JSON.parse(stored.import_mapping), { [oldId]: id });
  assert.equal(JSON.parse(stored.plan_json).custom.length, 1);
});
test('schema and D1 failures return unavailable, not an empty or successful plan', async () => {
  const broken = new Miniflare({ modules: true, scriptPath: 'dist/server/index.js', compatibilityDate: '2026-05-15', d1Databases: { DB: 'missing-schema' } });
  try { const response = await broken.dispatchFetch('https://board.test/api/plan', { headers: { 'oai-authenticated-user-id': account() } }); assert.equal(response.status, 503); assert.equal((await response.json()).code, 'unavailable'); }
  finally { await broken.dispose(); }
});
test('worker serves the exact client through authenticated routes and never serves source/schema files', async () => {
  const headers = { 'oai-authenticated-user-id': account() };
  const home = await runtime.dispatchFetch('https://board.test/', { headers });
  assert.equal(home.status, 200); assert.match(await home.text(), /<title>/);
  assert.equal(home.headers.get('cache-control'), 'no-store');
  for (const path of ['/server/worker.js', '/.openai/hosting.json', '/drizzle/0000.sql']) assert.equal((await runtime.dispatchFetch(`https://board.test${path}`, { headers })).status, 404);
});

test('a near-limit plan cannot commit a revision that exceeds the readable save limit', async () => {
  const a = account(), plan = emptyPlan();
  plan.custom = Array.from({ length: 200 }, () => ({ id: `LOCAL-${crypto.randomUUID()}`, app: 'id', title: 'Bounded task', outcome: 'Keep data readable', status: 'Planned', priority: 'P2', owner: '', next: '', notes: '', dependencies: [] }));
  let remaining = 999_990 - Buffer.byteLength(JSON.stringify(plan));
  for (const item of plan.custom) { const added = Math.min(remaining, 8000); item.notes = 'x'.repeat(added); remaining -= added; }
  assert.equal(Buffer.byteLength(JSON.stringify(plan)), 999_990);
  const result = await request(a, change(a, '', plan));
  assert.equal(result.status, 400); assert.equal(result.data.code, 'invalid');
  assert.deepEqual((await request(a)).data.plan, emptyPlan());
});
