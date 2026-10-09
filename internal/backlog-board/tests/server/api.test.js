import { after, before, test } from 'node:test';
import assert from 'node:assert/strict';
import { readFile, readdir } from 'node:fs/promises';
import { Miniflare } from 'miniflare';
import { emptyPlan, materialize, updateItem } from '../../src/model.js';
import { blankTest } from '../../src/test-results.js';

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
test('test results round-trip and older API saves retain tests, unknown fields and history', async () => {
  const a = account(), id = 'MP-PRE-005';
  const plan = updateItem(emptyPlan(), id, { ...materialize(emptyPlan()).find(item => item.id === id), myTests: { ...blankTest(), status: 'Pass', notes: 'Synthetic API check' } });
  plan.futurePlan = { keep: true }; plan.overrides[id].futureTask = 'keep';
  const first = await request(a, change(a, '', plan)); assert.equal(first.status, 200);
  const old = await request(a, change(a, first.data.plan.revision, { ...emptyPlan(), overrides: { [id]: { notes: 'Older save' } } }));
  assert.equal(old.status, 200);
  const loaded = (await request(a)).data.plan;
  assert.deepEqual(loaded.overrides[id].myTests, plan.overrides[id].myTests);
  assert.deepEqual(loaded.futurePlan, plan.futurePlan); assert.equal(loaded.overrides[id].futureTask, 'keep');
  const stale = await request(a, change(a, first.data.plan.revision, plan));
  assert.equal(stale.status, 409); assert.equal(stale.data.code, 'conflict');
  assert.deepEqual(stale.data.plan.overrides[id].myTests, plan.overrides[id].myTests);
});
async function mcp(owner, method, params = {}, extra = {}) {
  const response = await runtime.dispatchFetch('https://board.test/mcp', { method: 'POST', headers: { 'Content-Type': 'application/json', ...(owner ? { 'oai-authenticated-user-id': owner } : {}), ...extra }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }) });
  const body = await response.json();
  return { status: response.status, body, value: body.result?.content ? JSON.parse(body.result.content[0].text) : body.result };
}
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

test('legacy API omissions preserve dates, explicit clear works, invalid dates cannot commit', async () => {
  const a = account(), first = change(a, '', { ...emptyPlan(), overrides: { 'MP-PRE-005': { scheduledDate: '2026-10-12' } } });
  assert.equal((await request(a, first)).status, 200);
  const old = change(a, first.operationId, { ...emptyPlan(), overrides: { 'MP-PRE-005': { notes: 'Old client' } } });
  const saved = await request(a, old); assert.equal(saved.data.plan.overrides['MP-PRE-005'].scheduledDate, '2026-10-12');
  const invalid = change(a, old.operationId, { ...saved.data.plan, overrides: { 'MP-PRE-005': { scheduledDate: '2026-02-29' } } });
  assert.equal((await request(a, invalid)).status, 400);
  const clear = change(a, old.operationId, { ...saved.data.plan, overrides: { 'MP-PRE-005': { scheduledDate: '' } } });
  assert.equal((await request(a, clear)).data.plan.overrides['MP-PRE-005'].scheduledDate, '');
});

test('MCP requires trusted identity, narrow tool arguments and supports discovery without private content', async () => {
  assert.equal((await mcp(null, 'tools/list')).status, 401);
  const a = account();
  const init = await mcp(a, 'initialize'); assert.equal(init.value.protocolVersion, '2025-03-26');
  const listed = await mcp(a, 'tools/list'); assert.deepEqual(listed.value.tools.map(tool => tool.name), ['list_tasks', 'schedule_task']);
  assert.equal((await mcp(a, 'tools/call', { name: 'list_tasks', arguments: { account: 'other' } })).body.result.isError, true);
  assert.equal((await mcp(a, 'tools/call', { name: 'list_tasks' }, { Origin: 'https://other.test' })).status, 403);
  assert.equal((await mcp(a, 'tools/call', { name: 'list_tasks' })).value.tasks.length, 13);
});

test('All Apps API persistence, MCP filters and scheduling use one shared task', async () => {
  const a = account(), id = `LOCAL-${crypto.randomUUID()}`;
  const task = { id, app: 'all', title: 'Suite review', outcome: 'Review all four apps', status: 'Planned', priority: 'P2', owner: 'Reviewer', next: '', notes: '', dependencies: [], scheduledDate: '' };
  const first = await request(a, change(a, '', { ...emptyPlan(), custom: [task] }));
  assert.equal(first.status, 200);
  assert.deepEqual((await request(a)).data.plan.custom, [task]);
  for (const app of [undefined, 'milepost', 'id', 'safeharbor', 'coastmark']) {
    const listed = await mcp(a, 'tools/call', { name: 'list_tasks', arguments: app ? { app } : {} });
    assert.equal(listed.body.result.isError, false);
    assert.deepEqual(listed.value.tasks.filter(item => item.id === id).map(item => item.app), ['all']);
  }
  const scheduled = await mcp(a, 'tools/call', { name: 'schedule_task', arguments: { taskId: id, scheduledDate: '2026-10-20', expectedRevision: first.data.plan.revision, operationId: crypto.randomUUID() } });
  assert.equal(scheduled.body.result.isError, false);
  const current = (await request(a)).data.plan;
  assert.deepEqual(current.custom, [{ ...task, scheduledDate: '2026-10-20' }]);
  const dated = await mcp(a, 'tools/call', { name: 'list_tasks', arguments: { app: 'id', from: '2026-10-20', through: '2026-10-20' } });
  assert.deepEqual(dated.value.tasks.map(item => item.id), [id]);
  const revised = { ...current, custom: [{ ...current.custom[0], app: 'coastmark' }] };
  assert.equal((await request(a, change(a, current.revision, revised))).status, 200);
  const idView = await mcp(a, 'tools/call', { name: 'list_tasks', arguments: { app: 'id' } });
  assert.equal(idView.value.tasks.some(item => item.id === id), false);
  assert.equal((await request(account())).data.plan.custom.length, 0);
});

test('MCP schedule/reschedule/clear uses same board, isolates owners, retries safely and rejects stale conflicts', async () => {
  const a = account(), b = account();
  const args = { taskId: 'MP-PRE-005', scheduledDate: '2026-10-12', expectedRevision: '', operationId: crypto.randomUUID() };
  const schedule = value => mcp(a, 'tools/call', { name: 'schedule_task', arguments: value });
  const first = await schedule(args); assert.equal(first.body.result.isError, false);
  assert.equal((await request(a)).data.plan.overrides[args.taskId].scheduledDate, args.scheduledDate);
  assert.deepEqual((await request(b)).data.plan, emptyPlan());
  const changed = { ...args, scheduledDate: '2026-10-14', expectedRevision: args.operationId, operationId: crypto.randomUUID() };
  assert.equal((await schedule(changed)).body.result.isError, false);
  const replay = await schedule(args); assert.equal(replay.value.receipt.replayed, true); assert.equal(replay.value.revision, changed.operationId);
  assert.equal((await schedule({ ...args, scheduledDate: '' })).value.code, 'operation_reused');
  assert.equal((await schedule({ ...args, operationId: crypto.randomUUID() })).value.code, 'conflict');
  const filtered = await mcp(a, 'tools/call', { name: 'list_tasks', arguments: { from: '2026-10-14', through: '2026-10-14' } });
  assert.deepEqual(filtered.value.tasks.map(item => item.id), [args.taskId]);
  assert.equal((await schedule({ ...changed, expectedRevision: changed.operationId, operationId: crypto.randomUUID(), scheduledDate: '' })).body.result.isError, false);
  const listed = await mcp(a, 'tools/call', { name: 'list_tasks', arguments: { unscheduled: true } }); assert.equal(listed.value.tasks.length, 13);
  assert.equal((await db.prepare('SELECT COUNT(*) AS count FROM backlog_revisions WHERE owner_id = ?').bind(a).first()).count, 3);
});

test('simultaneous MCP and UI updates have one winner with all existing task data retained', async () => {
  const a = account(), baseline = change(a, '', { ...emptyPlan(), overrides: { 'MP-PRE-005': { notes: 'Keep this note' } } });
  const start = await request(a, baseline);
  const ui = change(a, baseline.operationId, { ...start.data.plan, overrides: { 'MP-PRE-005': { notes: 'Keep this note', scheduledDate: '2026-10-15' } } });
  const results = await Promise.all([request(a, ui), mcp(a, 'tools/call', { name: 'schedule_task', arguments: { taskId: 'MP-PRE-005', scheduledDate: '2026-10-16', expectedRevision: baseline.operationId, operationId: crypto.randomUUID() } })]);
  assert.equal(Number(results[0].status === 200) + Number(!results[1].body.result.isError), 1);
  assert.equal((await request(a)).data.plan.overrides['MP-PRE-005'].notes, 'Keep this note');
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
