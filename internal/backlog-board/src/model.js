import { priorities, statuses, seedItems, SEED_VERSION } from './data/seed.js';
import { appAssignments, matchesApp } from './app-assignment.js';
import { validDate } from './calendar.js';

export const STORAGE_KEY = 'it365:backlog-planning:v1';
export const MAX_BYTES = 1_000_000;
const seeds = new Set(seedItems.map(item => item.id));
const editable = ['status', 'priority', 'owner', 'next', 'notes', 'dependencies', 'scheduledDate'];
const customFields = ['id', 'app', 'title', 'outcome', ...editable];
const textLimits = { owner: 100, next: 1000, notes: 8000, title: 160, outcome: 2000 };
export const emptyPlan = () => ({ version: 1, seedVersion: SEED_VERSION, revision: '', updatedAt: null, overrides: {}, custom: [] });

function object(value) { return value !== null && typeof value === 'object' && !Array.isArray(value); }
function exactKeys(value, keys) {
  if (!object(value) || Object.keys(value).some(key => !keys.includes(key))) throw new Error('Unexpected fields in planning data. Source evidence cannot be imported or replaced.');
}
function fields(value, required = false) {
  const result = {};
  for (const key of editable) {
    if (!(key in value)) {
      if (required && key !== 'scheduledDate') throw new Error(`Missing ${key}.`);
      continue;
    }
    const field = value[key];
    if (key === 'scheduledDate' && !validDate(field)) throw new Error('Choose a real planned date from 1900 to 9999, or clear it.');
    if (key === 'priority' && !priorities.includes(field)) throw new Error('Choose a valid priority.');
    if (key === 'status' && !statuses.includes(field)) throw new Error('Choose a valid planning status.');
    if (key === 'dependencies') {
      if (!Array.isArray(field) || field.length > 100 || field.some(id => typeof id !== 'string') || new Set(field).size !== field.length) throw new Error('Invalid or duplicate dependencies.');
      result[key] = [...field];
    } else {
      if (textLimits[key] && (typeof field !== 'string' || field.length > textLimits[key])) throw new Error(`${key} must be text of at most ${textLimits[key]} characters.`);
      result[key] = field;
    }
  }
  return result;
}

export function validatePlan(raw) {
  exactKeys(raw, ['version', 'seedVersion', 'revision', 'updatedAt', 'overrides', 'custom']);
  if (raw.version !== 1 || raw.seedVersion !== SEED_VERSION) throw new Error('This file uses a different board format or source snapshot. Keep it and use the matching board.');
  if (typeof raw.revision !== 'string' || raw.revision.length > 100 || (raw.updatedAt !== null && (typeof raw.updatedAt !== 'string' || !Number.isFinite(Date.parse(raw.updatedAt))))) throw new Error('Invalid save metadata.');
  if (!object(raw.overrides) || !Array.isArray(raw.custom) || raw.custom.length > 250) throw new Error('Invalid planning collection (maximum 250 local items).');
  const overrides = {};
  for (const [id, value] of Object.entries(raw.overrides)) {
    if (!seeds.has(id)) throw new Error(`Unknown source item: ${id}.`);
    exactKeys(value, editable);
    overrides[id] = fields(value);
  }
  const ids = new Set(seeds);
  const custom = raw.custom.map(item => {
    exactKeys(item, customFields);
    if (typeof item.id !== 'string' || !/^LOCAL-[a-f0-9-]{36}$/.test(item.id) || ids.has(item.id)) throw new Error('Invalid or duplicate local item ID.');
    if (!appAssignments.some(app => app.id === item.app)) throw new Error('Unknown app.');
    for (const key of ['title', 'outcome']) {
      if (typeof item[key] !== 'string' || !item[key].trim() || item[key].length > textLimits[key]) throw new Error(`${key} is required (maximum ${textLimits[key]} characters).`);
    }
    ids.add(item.id);
    return { id: item.id, app: item.app, title: item.title, outcome: item.outcome, ...fields(item, true) };
  });
  const result = { version: 1, seedVersion: SEED_VERSION, revision: raw.revision, updatedAt: raw.updatedAt, overrides, custom };
  const items = materialize(result);
  for (const item of items) {
    if (item.dependencies.some(id => id === item.id || !ids.has(id))) throw new Error('A dependency must refer to another existing item.');
  }
  const byId = new Map(items.map(item => [item.id, item]));
  const visited = new Set();
  function walk(id, active) {
    if (active.has(id)) throw new Error('These dependencies form a cycle. Remove the circular link.');
    if (visited.has(id)) return;
    const next = new Set(active).add(id);
    byId.get(id).dependencies.forEach(dep => walk(dep, next));
    visited.add(id);
  }
  items.forEach(item => walk(item.id, new Set()));
  return result;
}

export function parsePlan(text) {
  if (new TextEncoder().encode(text).length > MAX_BYTES) throw new Error('Planning file is too large (maximum 1 MB).');
  let raw;
  try { raw = JSON.parse(text); } catch { throw new Error('This is not a valid JSON planning file.'); }
  return validatePlan(raw);
}

export function materialize(plan) {
  return [
    ...seedItems.map(item => ({ scheduledDate: '', ...item, ...plan.overrides[item.id], edited: Boolean(plan.overrides[item.id]) })),
    ...plan.custom.map(item => ({ scheduledDate: '', ...item, custom: true, relatedApps: [], requirements: [], edited: true })),
  ];
}

export function updateItem(plan, id, draft) {
  const next = { ...plan, overrides: { ...plan.overrides }, custom: [...plan.custom] };
  if (seeds.has(id)) next.overrides[id] = fields(draft, true);
  else {
    const item = { id, app: draft.app, title: draft.title.trim(), outcome: draft.outcome.trim(), ...fields(draft, true) };
    const index = next.custom.findIndex(value => value.id === id);
    if (index < 0) next.custom.push(item); else next.custom[index] = item;
  }
  return validatePlan(next);
}

export function filterItems(items, filters) {
  const query = filters.query.trim().toLowerCase();
  return items.filter(item =>
    matchesApp(item, filters.app) &&
    (!filters.priority || item.priority === filters.priority) &&
    (!filters.status || item.status === filters.status) &&
    (!filters.owner || item.owner === filters.owner) &&
    (!query || [item.id, item.title, item.outcome, item.owner, item.next, item.notes, ...item.dependencies].join(' ').toLowerCase().includes(query)),
  ).sort((a, b) => a.priority.localeCompare(b.priority) || a.id.localeCompare(b.id));
}

export function resetItem(plan, id) {
  const overrides = { ...plan.overrides };
  delete overrides[id];
  // Explicit clear distinguishes a current reset from a date-unaware old client.
  if (plan.overrides[id]?.scheduledDate) overrides[id] = { scheduledDate: '' };
  return validatePlan({ ...plan, overrides });
}
