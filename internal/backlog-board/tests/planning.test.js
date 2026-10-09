import test from 'node:test';
import assert from 'node:assert/strict';
import { seedItems, findings, checkpoint, currentUpdate } from '../src/data/seed.js';
import { emptyPlan, materialize, parsePlan, updateItem, validatePlan, filterItems } from '../src/model.js';
import { commitPlan, importPlan, readPlan } from '../src/storage.js';

function memory(value = null) { return { getItem: () => value, setItem: (_, next) => { value = next; } }; }
const draft = id => ({ ...seedItems.find(item => item.id === id) });

test('preserves all thirteen original IDs and unresolved historical findings', () => {
  assert.deepEqual(seedItems.map(item => item.id), Array.from({ length: 13 }, (_, i) => `MP-PRE-${String(i + 1).padStart(3, '0')}`));
  assert.equal(seedItems.filter(item => item.app === 'milepost').length, 13);
  assert.equal(seedItems.filter(item => item.priority === 'P0').length, 4);
  assert.match(findings.find(item => item.id === 'WB-005').meaning, /unknown result/);
  assert.match(findings.find(item => item.id === 'WB-001').result, /no removal/);
  assert.match(findings.find(item => item.id === 'WB-006').title, /STOPPED/);
  assert.ok(seedItems.every(item => item.outcome && Array.isArray(item.requirements) && item.requirements.length));
});

test('manual planning completion survives a round trip without changing source or acceptance', () => {
  const evidenceBefore = JSON.stringify({ checkpoint, findings });
  const edited = updateItem(emptyPlan(), 'MP-PRE-005', { ...draft('MP-PRE-005'), status: 'Complete (planning)', owner: 'Review team', priority: 'P1', notes: 'Next review', outcome: 'malicious replacement', title: 'replacement' });
  const item = materialize(parsePlan(JSON.stringify(edited))).find(item => item.id === 'MP-PRE-005');
  assert.equal(item.owner, 'Review team');
  assert.equal(item.status, 'Complete (planning)');
  assert.equal(draft('MP-PRE-005').status, 'Acceptance pending');
  assert.equal(checkpoint.tiers.find(([name]) => name === 'Laptop acceptance')[1], 'Open');
  assert.equal(JSON.stringify({ checkpoint, findings }), evidenceBefore);
  assert.equal(item.outcome, draft('MP-PRE-005').outcome);
  assert.equal(item.title, 'Connection stability');
  assert.equal(item.requirements[0], draft('MP-PRE-005').requirements[0]);
  assert.equal(materialize(edited).length, 13);
});

test('owner follow-up is additive and does not upgrade the historical readiness checkpoint', () => {
  assert.equal(checkpoint.at, '2026-10-08T21:10:33Z');
  assert.equal(checkpoint.version, '1.26.10');
  assert.deepEqual(findings.slice(0, 7).map(item => item.id), ['WB-001', 'WB-002', 'WB-003', 'WB-004', 'WB-005', 'WB-006', 'Owner report · 1.26.9']);
  assert.deepEqual(findings.slice(7).map(item => item.id), ['WB-007', 'WB-008', 'WB-009', 'WB-010']);
  assert.match(findings.find(item => item.id === 'WB-007').meaning, /test was not repeated/);
  assert.match(findings.find(item => item.id === 'WB-008').meaning, /not an exact operation timestamp/);
  assert.match(findings.find(item => item.id === 'WB-009').meaning, /do not prove Notepad launched/);
  assert.match(findings.find(item => item.id === 'WB-010').result, /any MSP or client/);
  assert.equal(checkpoint.tiers.find(([name]) => name === 'Laptop acceptance')[1], 'Open');
});

test('rejects source mutation, unknown IDs, invalid status, and incompatible snapshots', () => {
  for (const bad of [
    { ...emptyPlan(), overrides: { 'MP-PRE-001': { outcome: 'overwrite' } } },
    { ...emptyPlan(), overrides: { '__proto__x': { notes: 'bad' } } },
    { ...emptyPlan(), overrides: { 'MP-PRE-001': { status: 'Accepted' } } },
    { ...emptyPlan(), seedVersion: 'future' },
    { ...emptyPlan(), evidence: [] },
  ]) assert.throws(() => validatePlan(bad));
});

test('rejects missing, self and cyclic dependencies including indirect cycles', () => {
  assert.throws(() => updateItem(emptyPlan(), 'MP-PRE-001', { ...draft('MP-PRE-001'), dependencies: ['MISSING'] }));
  assert.throws(() => updateItem(emptyPlan(), 'MP-PRE-001', { ...draft('MP-PRE-001'), dependencies: ['MP-PRE-001'] }));
  assert.throws(() => updateItem(emptyPlan(), 'MP-PRE-001', { ...draft('MP-PRE-001'), dependencies: ['MP-PRE-002'] }), /cycle/);
});

test('new app items persist without inventing a source item or allowing duplicate IDs', () => {
  const id = 'LOCAL-aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
  const plan = updateItem(emptyPlan(), id, { ...draft('MP-PRE-001'), status: 'Complete (planning)', title: 'Verified billing follow-up', outcome: 'Owner supplied request', app: 'coastmark' });
  assert.equal(materialize(plan).filter(item => item.app === 'coastmark').length, 1);
  assert.equal(plan.custom[0].id, id);
  assert.equal(parsePlan(JSON.stringify(plan)).custom[0].status, 'Complete (planning)');
  assert.throws(() => validatePlan({ ...plan, custom: [...plan.custom, ...plan.custom] }), /duplicate/);
});

test('search and app filters include shared dependencies without duplicating unique items', () => {
  const items = materialize(emptyPlan());
  const filters = { app: 'id', query: '', priority: '', status: '', owner: '' };
  const result = filterItems(items, filters);
  assert.deepEqual(new Set(result.map(item => item.id)), new Set(['MP-PRE-001', 'MP-PRE-002', 'MP-PRE-006']));
  assert.equal(filterItems(items, { ...filters, app: '', query: 'MP-PRE-005' }).some(item => item.id === 'MP-PRE-005'), true);
  assert.equal(filterItems(items, { ...filters, app: 'coastmark' }).length, 0);
});

test('All Apps survives save/load and reassignment while matching each app once', () => {
  const id = 'LOCAL-aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
  const plan = updateItem(emptyPlan(), id, { ...draft('MP-PRE-001'), app: 'all', title: 'Suite review', outcome: 'Review all apps', scheduledDate: '2026-10-20' });
  const saved = commitPlan(plan, '', memory());
  const loaded = readPlan(memory(JSON.stringify(saved))).plan;
  assert.equal(loaded.custom[0].app, 'all');
  assert.equal(loaded.custom[0].scheduledDate, '2026-10-20');
  const filters = { query: '', priority: '', status: '', owner: '' };
  for (const app of ['', 'milepost', 'id', 'safeharbor', 'coastmark']) {
    assert.equal(filterItems(materialize(loaded), { ...filters, app }).filter(item => item.id === id).length, 1);
  }
  assert.equal(filterItems(materialize(loaded), { ...filters, app: 'id', status: 'Blocked' }).some(item => item.id === id), false);
  const reassigned = updateItem(loaded, id, { ...loaded.custom[0], app: 'coastmark' });
  assert.equal(filterItems(materialize(reassigned), { ...filters, app: 'id' }).some(item => item.id === id), false);
  assert.equal(reassigned.custom[0].scheduledDate, '2026-10-20');
  assert.throws(() => updateItem(loaded, id, { ...loaded.custom[0], app: 'unknown' }), /Unknown app/);
});

test('corrupt or inaccessible storage is reported and never silently overwritten', () => {
  const storage = memory('{bad json');
  const read = readPlan(storage);
  assert.match(read.error, /not been changed/);
  assert.equal(read.raw, '{bad json');
  assert.throws(() => commitPlan(emptyPlan(), '', storage));
  assert.equal(storage.getItem(), '{bad json');
  const blocked = { getItem() { throw new Error('Disabled'); } };
  assert.match(readPlan(blocked).error, /Disabled/);
});

test('revision conflicts and storage quota failures do not report a successful save', () => {
  const storage = memory();
  const first = commitPlan(emptyPlan(), '', storage);
  assert.ok(first.revision);
  assert.throws(() => commitPlan(emptyPlan(), '', storage), /another tab/);
  assert.equal(readPlan(storage).plan.revision, first.revision);
  assert.throws(() => commitPlan(emptyPlan(), '', { getItem: () => null, setItem() { throw new Error('Quota'); } }), /Quota/);
});

test('reviewed import can recover corrupt data but refuses a stale replacement', () => {
  const storage = memory('corrupt');
  const repaired = importPlan(emptyPlan(), 'corrupt', storage);
  assert.equal(readPlan(storage).error, '');
  assert.equal(readPlan(storage).plan.revision, repaired.revision);
  assert.throws(() => importPlan(emptyPlan(), 'corrupt', storage), /changed/);
  assert.throws(() => parsePlan('x'.repeat(1_000_001)), /too large/);
});

test('updated starting next step preserves old overrides and keeps delivery separate from laptop proof', () => {
  assert.match(draft('MP-PRE-005').next, /1\.26\.11 repair/);
  assert.match(draft('MP-PRE-005').next, /both apps’ servers/);
  assert.match(currentUpdate.delivery, /1\.26\.10 installer delivery is complete/);
  assert.match(currentUpdate.delivery, /does not confirm/);
  assert.match(currentUpdate.repair, /running server has not received/);
  assert.match(currentUpdate.references, /merge and release pending/);
  assert.match(currentUpdate.laptop, /Notepad result is uncertain/);
  const oldNext = 'Finish the private 1.26.10 signing handoff, then owner installation and laptop acceptance.';
  const oldPlan = { ...emptyPlan(), overrides: { 'MP-PRE-005': { next: oldNext, notes: 'Keep my plan', status: 'Complete (planning)' } } };
  const storage = memory(JSON.stringify(oldPlan));
  const read = readPlan(storage);
  assert.deepEqual(read.plan, oldPlan);
  assert.equal(materialize(read.plan).find(item => item.id === 'MP-PRE-005').next, oldNext);
  assert.equal(storage.getItem(), JSON.stringify(oldPlan));
  assert.equal(checkpoint.at, '2026-10-08T21:10:33Z');
  assert.equal(checkpoint.tiers.find(([name]) => name === 'Private signing')[1], 'Pending');
  assert.equal(checkpoint.tiers.find(([name]) => name === 'Laptop acceptance')[1], 'Open');
});
