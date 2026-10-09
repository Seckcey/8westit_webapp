import { test } from 'node:test';
import assert from 'node:assert/strict';
import { today, validDate, monthDays, shiftMonth, dateLabel, preserveOmittedDates } from '../src/calendar.js';
import { emptyPlan, validatePlan, materialize, updateItem, resetItem } from '../src/model.js';
import { applyEdit, reviewEdit, applyImport, reviewImport } from '../src/merge.js';
const id = 'MP-PRE-005';
const withDate = date => ({ ...emptyPlan(), overrides: { [id]: { scheduledDate: date } } });
test('all-day dates validate leap years without normalizing impossible or timestamp input', () => {
  for (const value of ['', '2028-02-29', '2026-10-08']) assert.ok(validDate(value));
  for (const value of [null, undefined, 20261008, '2026-02-29', '2026-04-31', '2026-13-01', '2026-1-1', '2026-10-08T00:00:00Z', '0099-01-01']) assert.equal(validDate(value), false);
  assert.throws(() => validatePlan(withDate('2026-02-29')));
});
test('Pacific today crosses midnight correctly through both daylight saving transitions', () => {
  assert.equal(today(new Date('2026-03-08T07:59:00Z')), '2026-03-07');
  assert.equal(today(new Date('2026-03-08T08:01:00Z')), '2026-03-08');
  assert.equal(today(new Date('2026-11-01T07:01:00Z')), '2026-11-01');
  assert.equal(dateLabel('2026-11-01'), 'Nov 1, 2026');
  assert.equal(shiftMonth('2026-12', 1), '2027-01');
  assert.equal(monthDays('2028-02').filter(Boolean).length, 29);
  assert.equal(monthDays('2026-02').filter(Boolean).length, 28);
});
test('old plans remain byte-shape compatible and default unscheduled; schedule/reschedule/clear/reset retain evidence', () => {
  const old = emptyPlan(); assert.deepEqual(validatePlan(old), old);
  assert.equal(materialize(old).filter(item => !item.scheduledDate).length, 13);
  const item = materialize(old).find(item => item.id === id);
  let plan = updateItem(old, id, { ...item, scheduledDate: '2026-10-09' });
  plan = updateItem(plan, id, { ...materialize(plan).find(item => item.id === id), scheduledDate: '2026-10-12' });
  assert.equal(plan.overrides[id].scheduledDate, '2026-10-12');
  assert.deepEqual(materialize(plan).find(item => item.id === id).requirements, item.requirements);
  assert.equal(resetItem(plan, id).overrides[id].scheduledDate, '');
});
test('legacy full saves and imports cannot clear dates by omission', () => {
  const current = withDate('2026-10-09');
  assert.equal(preserveOmittedDates(emptyPlan(), current).overrides[id].scheduledDate, '2026-10-09');
  assert.equal(preserveOmittedDates(withDate(''), current).overrides[id].scheduledDate, '');
  assert.equal(applyImport(reviewImport(current, emptyPlan())).plan.overrides[id].scheduledDate, '2026-10-09');
  const custom = { id: `LOCAL-${crypto.randomUUID()}`, app: 'id', title: 'Custom', outcome: 'Keep', status: 'Planned', priority: 'P2', owner: '', notes: '', next: '', dependencies: [], scheduledDate: '2026-10-10' };
  const shared = { ...emptyPlan(), custom: [custom] }, older = structuredClone(shared); delete older.custom[0].scheduledDate; older.custom[0].notes = 'Imported';
  const review = reviewImport(shared, older);
  const merged = applyImport(review, { [`custom:${custom.id}`]: 'incoming' }).plan;
  assert.equal(merged.custom[0].scheduledDate, '2026-10-10'); assert.equal(merged.custom[0].notes, 'Imported');
});
test('concurrent date and note edits merge, while competing schedules need a choice', () => {
  const base = emptyPlan(), desired = withDate('2026-10-09');
  const current = { ...emptyPlan(), overrides: { [id]: { notes: 'Keep current notes' } } };
  const review = reviewEdit(base, desired, current);
  assert.ok(review.rows.every(row => !row.conflict));
  assert.deepEqual(applyEdit(review).overrides[id], { notes: 'Keep current notes', scheduledDate: '2026-10-09' });
  const competing = reviewEdit(base, desired, withDate('2026-10-12'));
  assert.equal(competing.rows[0].conflict, true);
  assert.throws(() => applyEdit(competing));
  assert.equal(applyEdit(competing, { [`override:${id}:scheduledDate`]: 'current' }).overrides[id].scheduledDate, '2026-10-12');
});
