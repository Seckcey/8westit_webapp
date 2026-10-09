import test from 'node:test';
import assert from 'node:assert/strict';
import { emptyPlan, updateItem, materialize, resetItem } from '../src/model.js';
import { reviewImport, applyImport, reviewEdit, applyEdit } from '../src/merge.js';
const custom = (id, extra = {}) => ({ id: `LOCAL-${id.repeat(8)}-${id.repeat(4)}-${id.repeat(4)}-${id.repeat(4)}-${id.repeat(12)}`, app: 'coastmark', title: `Task ${id}`, outcome: 'Keep it', status: 'Planned', priority: 'P2', owner: '', next: '', notes: '', dependencies: [], ...extra });
const field = (plan, id, values) => updateItem(plan, id, { ...materialize(plan).find(item => item.id === id), ...values });

test('All Apps imports and concurrent app edits retain existing merge semantics', () => {
  const task = custom('a', { app: 'all', scheduledDate: '2026-10-20' });
  const base = applyImport(reviewImport(emptyPlan(), { ...emptyPlan(), custom: [task] })).plan;
  assert.deepEqual(base.custom, [task]);
  const desired = field(base, task.id, { app: 'coastmark' });
  const unrelated = field(base, task.id, { notes: 'Other browser' });
  const merged = applyEdit(reviewEdit(base, desired, unrelated));
  assert.equal(merged.custom[0].app, 'coastmark');
  assert.equal(merged.custom[0].notes, 'Other browser');
  assert.equal(merged.custom[0].scheduledDate, task.scheduledDate);
  const competing = field(base, task.id, { app: 'id' });
  const review = reviewEdit(base, desired, competing);
  assert.throws(() => applyEdit(review), /Choose/);
  assert.equal(applyEdit(review, { [`field:${task.id}:app`]: 'current' }).custom[0].app, 'id');
});

test('legacy import retains absent shared tasks and fields and requires divergent choices', () => {
  const current = { ...emptyPlan(), overrides: { 'MP-PRE-005': { notes: 'Shared', owner: 'Shared owner' } }, custom: [custom('a')] };
  const incoming = { ...emptyPlan(), overrides: { 'MP-PRE-005': { notes: 'Laptop', next: 'Next from laptop' } }, custom: [custom('b')] };
  const review = reviewImport(current, incoming);
  assert.throws(() => applyImport(review), /Choose/);
  const { plan } = applyImport(review, { 'override:MP-PRE-005:notes': 'incoming' });
  assert.deepEqual(plan.custom, [custom('a'), custom('b')]);
  assert.equal(plan.overrides['MP-PRE-005'].owner, 'Shared owner');
  assert.equal(plan.overrides['MP-PRE-005'].notes, 'Laptop');
  assert.equal(current.overrides['MP-PRE-005'].notes, 'Shared');
});
test('keep both creates one stable ID and remaps only accepted incoming dependencies', () => {
  const a = custom('a'), b = custom('b', { dependencies: [a.id] }), c = custom('c', { dependencies: [a.id] }), d = custom('d');
  const current = { ...emptyPlan(), custom: [a, b] }, incoming = { ...emptyPlan(), custom: [{ ...a, title: 'Different laptop task' }, c] };
  const review = reviewImport(current, incoming, () => d.id);
  const selected = { [`custom:${a.id}`]: 'both' };
  const first = applyImport(review, selected), second = applyImport(review, selected);
  assert.deepEqual(first, second);
  assert.equal(first.plan.custom.length, 4);
  assert.deepEqual(first.plan.custom.find(item => item.id === b.id).dependencies, [a.id]);
  assert.deepEqual(first.plan.custom.find(item => item.id === c.id).dependencies, [d.id]);
  assert.equal(first.mapping[a.id], d.id);
  assert.deepEqual(current.custom, [a, b]);
});
test('import choices can reject an addition that would create a merged dependency cycle', () => {
  const a = custom('a'), b = custom('b');
  const current = { ...emptyPlan(), custom: [{ ...a, dependencies: [b.id] }, b] };
  const incoming = { ...emptyPlan(), custom: [a, { ...b, dependencies: [a.id] }] };
  const review = reviewImport(current, incoming);
  assert.throws(() => applyImport(review, { [`custom:${a.id}`]: 'current', [`custom:${b.id}`]: 'incoming' }), /cycle/);
  assert.deepEqual(applyImport(review, { [`custom:${a.id}`]: 'current', [`custom:${b.id}`]: 'current' }).plan, current);
});
test('three-way edit retains newer unrelated fields and surfaces a same-field conflict', () => {
  const base = field(emptyPlan(), 'MP-PRE-005', { notes: 'Base' });
  const desired = field(base, 'MP-PRE-005', { notes: 'Mine' });
  const current = field(base, 'MP-PRE-005', { owner: 'Other browser', notes: 'Theirs' });
  const review = reviewEdit(base, desired, current);
  assert.throws(() => applyEdit(review), /Choose/);
  const result = applyEdit(review, { 'override:MP-PRE-005:notes': 'incoming' });
  assert.equal(result.overrides['MP-PRE-005'].owner, 'Other browser');
  assert.equal(result.overrides['MP-PRE-005'].notes, 'Mine');
});
test('reset is an intentional removal and conflicts with a newer change', () => {
  const base = field(emptyPlan(), 'MP-PRE-005', { notes: 'Base' });
  const desired = resetItem(base, 'MP-PRE-005');
  const current = field(base, 'MP-PRE-005', { notes: 'Newer' });
  const review = reviewEdit(base, desired, current);
  assert.throws(() => applyEdit(review), /Choose/);
  const result = applyEdit(review, { 'override:MP-PRE-005:notes': 'incoming' });
  assert.equal(result.overrides['MP-PRE-005'], undefined);
});

test('first edits from different browsers preserve unrelated changed fields without a false conflict', () => {
  const base = emptyPlan(), desired = field(base, 'MP-PRE-005', { notes: 'My note' });
  const current = field(base, 'MP-PRE-005', { owner: 'New responsible person' });
  const result = applyEdit(reviewEdit(base, desired, current));
  assert.equal(result.overrides['MP-PRE-005'].owner, 'New responsible person');
  assert.equal(result.overrides['MP-PRE-005'].notes, 'My note');
});
test('keep-both review includes equal tasks through the full incoming dependency chain', () => {
  const a = custom('a'), b = custom('b', { dependencies: [a.id] }), c = custom('c', { dependencies: [b.id] });
  const current = { ...emptyPlan(), custom: [a,b,c] }, incoming = { ...emptyPlan(), custom: [{ ...a, title: 'Other A' }, b,c] };
  const ids = [custom('d').id,custom('e').id,custom('f').id];
  const review = reviewImport(current,incoming,()=>ids.shift());
  assert.equal(review.rows.length,3);
  const result = applyImport(review,Object.fromEntries(review.rows.map(row=>[row.key,'both'])));
  assert.equal(result.plan.custom.length,6);
  const copyC = result.plan.custom.find(item=>item.id===result.mapping[c.id]);
  assert.deepEqual(copyC.dependencies,[result.mapping[b.id]]);
  assert.deepEqual(result.plan.custom.find(item=>item.id===c.id).dependencies,[b.id]);
});
