import { preserveTests, mergeTestHistory } from './test-results.js';
import { validatePlan, preserveExtensions } from './model.js';
import { seedItems } from './data/seed.js';
import { preserveOmittedDates } from './calendar.js';

const fields = ['status', 'priority', 'owner', 'next', 'notes', 'dependencies', 'scheduledDate', 'myTests'];
export const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
const clone = value => structuredClone(value);
const has = (object, key) => Object.hasOwn(object, key);

// Import has no common baseline. Omitted records/fields can never mean deletion.
export function reviewImport(current, incoming, makeId = () => `LOCAL-${crypto.randomUUID()}`) {
  validatePlan(current); validatePlan(incoming);
  incoming = preserveTests(preserveOmittedDates(incoming, { overrides: {}, custom: current.custom }), { overrides: {}, custom: current.custom });
  const rows = [], mapping = {};
  for (const [field, value] of Object.entries(incoming)) {
    if (['version', 'seedVersion', 'revision', 'updatedAt', 'overrides', 'custom'].includes(field) || same(current[field], value)) continue;
    rows.push({ key: `plan:${field}`, kind: 'plan', id: 'Plan', field, current: current[field], incoming: value, conflict: has(current, field), choice: has(current, field) ? '' : 'incoming' });
  }
  const currentCustom = new Map(current.custom.map(item => [item.id, item]));
  const collisions = new Set(incoming.custom.filter(item => currentCustom.has(item.id) && !same(item, currentCustom.get(item.id))).map(item => item.id));
  // Any accepted keep-both choice can affect equal tasks farther down the graph.
  let changed = true;
  while (changed) { changed = false; for (const item of incoming.custom) if (currentCustom.has(item.id) && !collisions.has(item.id) && item.dependencies.some(id => collisions.has(id))) { collisions.add(item.id); changed = true; } }
  const used = new Set([...current.custom, ...incoming.custom].map(item => item.id));
  for (const item of incoming.custom) {
    const existing = currentCustom.get(item.id);
    if (existing && same(existing, item) && !item.dependencies.some(id => collisions.has(id))) continue;
    if (existing) {
      let replacement = makeId();
      if (used.has(replacement)) throw new Error('A replacement task ID collided. Reopen this import.');
      used.add(replacement); mapping[item.id] = replacement;
    }
    rows.push({ key: `custom:${item.id}`, kind: 'custom', id: item.id, current: existing, incoming: item, conflict: Boolean(existing), choice: existing ? '' : 'incoming' });
  }
  for (const [id, overrides] of Object.entries(incoming.overrides)) {
    for (const [field, value] of Object.entries(overrides)) {
      const existing = current.overrides[id] || {};
      const equal = has(existing, field) && same(existing[field], value);
      const remappable = field === 'dependencies' && value.some(dep => collisions.has(dep));
      if (equal && !remappable) continue;
      rows.push({ key: `override:${id}:${field}`, kind: 'override', id, field, current: existing[field], incoming: value, conflict: has(existing, field) && (!equal || remappable), choice: has(existing, field) ? '' : 'incoming' });
    }
  }
  return { current: clone(current), incoming: clone(incoming), rows, mapping };
}

export function applyImport(review, choices = {}) {
  const result = clone(review.current), acceptedMapping = {};
  const selected = row => choices[row.key] ?? row.choice;
  for (const row of review.rows) {
    const choice = selected(row);
    if (!['current', 'incoming', ...(row.kind === 'custom' && row.current ? ['both'] : [])].includes(choice)) throw new Error('Choose what to keep for each difference.');
    if (choice === 'both') acceptedMapping[row.id] = review.mapping[row.id];
  }
  const remap = values => values.map(id => acceptedMapping[id] || id);
  for (const row of review.rows) {
    const choice = selected(row);
    if (choice === 'current') continue;
    if (row.kind === 'custom') {
      const item = { ...clone(row.incoming), id: choice === 'both' ? acceptedMapping[row.id] : row.id, dependencies: remap(row.incoming.dependencies) };
      const index = result.custom.findIndex(value => value.id === item.id);
      if (index < 0) result.custom.push(item); else result.custom[index] = item;
    } else if (row.kind === 'plan') {
      result[row.field] = clone(row.incoming);
    } else {
      result.overrides[row.id] = { ...result.overrides[row.id], [row.field]: row.field === 'dependencies' ? remap(row.incoming) : clone(row.incoming) };
    }
  }
  return { plan: validatePlan(preserveExtensions(preserveTests(result, review.current), review.current)), mapping: acceptedMapping };
}

// Normal edits DO have a baseline: a removed override is an intentional reset.
export function reviewEdit(base, desired, current) {
  [base, desired, current].forEach(validatePlan);
  const result = clone(current), rows = [];
  for (const id of new Set([...Object.keys(base.overrides), ...Object.keys(desired.overrides)])) {
    for (const field of fields) {
      const before = base.overrides[id]?.[field], after = desired.overrides[id]?.[field], latest = current.overrides[id]?.[field];
      // The existing form materializes every field. An unchanged starting value
      // is not a new local edit merely because it was previously implicit.
      if (before === undefined && after !== undefined && same(after, field === 'scheduledDate' ? '' : seedItems.find(item => item.id === id)?.[field])) continue;
      if (same(before, after) || same(after, latest)) continue;
      const starting = field === 'scheduledDate' ? '' : seedItems.find(item => item.id === id)?.[field];
      const conflict = !same(before === undefined ? starting : before, latest === undefined ? starting : latest);
      rows.push({ key: `override:${id}:${field}`, kind: 'override', id, field, current: latest, incoming: after, conflict, choice: conflict ? '' : 'incoming' });
    }
  }
  const beforeCustom = new Map(base.custom.map(item => [item.id, item]));
  const latestCustom = new Map(current.custom.map(item => [item.id, item]));
  for (const item of desired.custom) {
    const before = beforeCustom.get(item.id), latest = latestCustom.get(item.id);
    if (same(before, item) || same(latest, item)) continue;
    if (!before || !latest) {
      rows.push({ key: `custom:${item.id}`, kind: 'custom', id: item.id, current: latest, incoming: item, conflict: Boolean(latest), choice: latest ? '' : 'incoming' });
    } else {
      for (const field of ['app', 'title', 'outcome', ...fields]) {
        if (field === 'scheduledDate' && before[field] === undefined && item[field] === '') continue;
        if (same(before[field], item[field]) || same(latest[field], item[field])) continue;
        rows.push({ key: `field:${item.id}:${field}`, kind: 'field', id: item.id, field, current: latest[field], incoming: item[field], conflict: !same(before[field], latest[field]), choice: same(before[field], latest[field]) ? 'incoming' : '' });
      }
    }
  }
  return { current: result, rows };
}

export function applyEdit(review, choices = {}) {
  const result = clone(review.current);
  for (const row of review.rows) {
    const choice = choices[row.key] ?? row.choice;
    if (!['current', 'incoming'].includes(choice)) throw new Error('Choose what to keep for each difference.');
    if (choice === 'current') continue;
    if (row.kind === 'custom') {
      const index = result.custom.findIndex(item => item.id === row.id);
      if (index < 0) result.custom.push(clone(row.incoming)); else result.custom[index] = clone(row.incoming);
    } else if (row.kind === 'field') {
      result.custom.find(item => item.id === row.id)[row.field] = clone(row.incoming);
    } else {
      const overrides = { ...result.overrides[row.id] };
      if (row.incoming === undefined) delete overrides[row.field]; else overrides[row.field] = clone(row.incoming);
      if (Object.keys(overrides).length) result.overrides[row.id] = overrides; else delete result.overrides[row.id];
    }
  }
  // Keep both submitted histories even when the reviewer chooses the shared result.
  for (const row of review.rows) if (row.field === 'myTests' && row.incoming) {
    const item = row.kind === 'field' ? result.custom.find(item => item.id === row.id) : result.overrides[row.id];
    if (item?.myTests) item.myTests = mergeTestHistory(item.myTests, row.incoming);
  }
  return validatePlan(preserveTests(result, review.current));
}
