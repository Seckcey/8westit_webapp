import test from 'node:test';
import assert from 'node:assert/strict';
import { emptyPlan, materialize, parsePlan, updateItem, resetItem, preserveExtensions } from '../src/model.js';
import { blankTest, testsFor, preserveTests } from '../src/test-results.js';
import { reviewEdit, applyEdit, reviewImport, applyImport } from '../src/merge.js';
import { summaryFor } from '../src/presentation.js';
const id = 'MP-PRE-005';
const task = plan => materialize(plan).find(item => item.id === id);
const result = (plan, status, notes) => updateItem(plan, id, { ...task(plan), myTests: { ...testsFor(task(plan)), status, notes } });

test('old plans default Not tested without changing stored shape or source evidence', () => {
  const old = emptyPlan(), copy = JSON.stringify(old), original = task(old);
  assert.deepEqual(testsFor(original), blankTest());
  assert.equal(JSON.stringify(parsePlan(copy)), copy);
  const saved = result(old, 'Pass', 'Synthetic test passed');
  assert.equal(task(saved).status, original.status);
  assert.deepEqual(task(saved).requirements, original.requirements);
  assert.equal(task(saved).myTests.history.length, 1);
  assert.deepEqual(parsePlan(JSON.stringify(saved)), saved);
  const again = result(saved, 'Fail', 'Retest failed');
  assert.equal(task(again).myTests.history.length, 2);
  assert.equal(task(result(again, 'Fail', 'Retest failed')).myTests.history.length, 2);
  assert.deepEqual(task(resetItem(again, id)).myTests, task(again).myTests);
});

test('test metadata and unknown planning extensions survive edits, round trips and old saves', () => {
  const saved = result(emptyPlan(), 'Fail', 'Keep me');
  saved.futurePlan = { retained: [1, 2] };
  saved.overrides[id].futureTask = { original: true };
  saved.overrides[id].myTests.futureTest = { device: 'synthetic' };
  saved.overrides[id].myTests.history[0].futureEntry = 'unchanged';
  const edited = result(parsePlan(JSON.stringify(saved)), 'Pass', 'Retested');
  assert.deepEqual(edited.futurePlan, saved.futurePlan);
  assert.deepEqual(edited.overrides[id].futureTask, saved.overrides[id].futureTask);
  assert.deepEqual(edited.overrides[id].myTests.futureTest, saved.overrides[id].myTests.futureTest);
  assert.equal(edited.overrides[id].myTests.history[0].futureEntry, 'unchanged');
  const olderSave = preserveExtensions(preserveTests(emptyPlan(), edited), edited);
  assert.deepEqual(olderSave.overrides[id], { myTests: edited.overrides[id].myTests, futureTask: edited.overrides[id].futureTask });
  assert.deepEqual(olderSave.futurePlan, edited.futurePlan);
});

test('different edits merge and competing results require a choice while retaining both histories', () => {
  const base = emptyPlan(), mine = result(base, 'Pass', 'Browser A'), other = result(base, 'Fail', 'Browser B');
  const review = reviewEdit(base, mine, other);
  const conflict = review.rows.find(row => row.field === 'myTests');
  assert.equal(conflict.conflict, true);
  assert.throws(() => applyEdit(review), /Choose/);
  for (const choice of ['current', 'incoming']) {
    const merged = applyEdit(review, { [conflict.key]: choice });
    assert.equal(task(merged).myTests.status, choice === 'current' ? 'Fail' : 'Pass');
    assert.deepEqual(new Set(task(merged).myTests.history.map(entry => entry.notes)), new Set(['Browser A', 'Browser B']));
  }
  const note = updateItem(base, id, { ...task(base), notes: 'Different field' });
  const merged = applyEdit(reviewEdit(base, note, mine));
  assert.equal(task(merged).notes, 'Different field');
  assert.equal(task(merged).myTests.status, 'Pass');
});

test('old custom imports preserve tests and keep-both remains additive', () => {
  const customId = `LOCAL-${crypto.randomUUID()}`;
  let plan = updateItem(emptyPlan(), customId, { ...task(emptyPlan()), title: 'Suite test', outcome: 'Check all apps.', app: 'all', dependencies: [] });
  plan = updateItem(plan, customId, { ...materialize(plan).find(item => item.id === customId), myTests: { ...blankTest(), status: 'Pass', notes: 'Retain' } });
  const old = structuredClone(plan); delete old.custom[0].myTests; old.custom[0].notes = 'Older client note';
  const review = reviewImport(plan, old), row = review.rows[0];
  const merged = applyImport(review, { [row.key]: 'incoming' }).plan;
  assert.deepEqual(merged.custom[0].myTests, plan.custom[0].myTests);
  const both = applyImport(review, { [row.key]: 'both' }).plan;
  assert.equal(both.custom.length, 2); assert.notEqual(both.custom[0].id, both.custom[1].id);
  assert.deepEqual(both.custom[1].myTests, plan.custom[0].myTests);
});

test('summary is one bounded sentence while complete custom wording remains unchanged', () => {
  const item = { custom: true, outcome: 'Make sign-in easier. Full technical requirements stay here.' };
  assert.equal(summaryFor(item), 'Make sign-in easier.');
  assert.match(item.outcome, /Full technical/);
  assert.ok(summaryFor({ custom: true, outcome: 'word '.repeat(100) }).length <= 180);
});

test('unknown imported plan fields require review and existing custom extensions are not dropped', () => {
  const customId = `LOCAL-${crypto.randomUUID()}`;
  const current = updateItem(emptyPlan(), customId, { ...task(emptyPlan()), title: 'Suite test', outcome: 'Check all apps.', app: 'all', dependencies: [] });
  current.futurePlan = { value: 'current' }; current.custom[0].futureTask = { keep: true };
  const incoming = structuredClone(current); incoming.futurePlan = { value: 'incoming' }; delete incoming.custom[0].futureTask; incoming.custom[0].notes = 'Old import';
  const review = reviewImport(current, incoming);
  assert.throws(() => applyImport(review), /Choose/);
  const choices = Object.fromEntries(review.rows.map(row => [row.key, 'incoming']));
  const merged = applyImport(review, choices).plan;
  assert.deepEqual(merged.futurePlan, incoming.futurePlan);
  assert.deepEqual(merged.custom[0].futureTask, current.custom[0].futureTask);
});
