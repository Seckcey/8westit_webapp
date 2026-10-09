export const testStatuses = ['Not tested', 'Pass', 'Fail'];
export const blankTest = () => ({ status: 'Not tested', notes: '', history: [] });
export const testsFor = item => item.myTests || blankTest();
const canonical = value => JSON.stringify(value, (_, entry) => entry && typeof entry === 'object' && !Array.isArray(entry) ? Object.fromEntries(Object.keys(entry).sort().map(key => [key, entry[key]])) : entry);

export function validateTests(value) {
  if (!value || typeof value !== 'object' || Array.isArray(value) || !testStatuses.includes(value.status) || typeof value.notes !== 'string' || value.notes.length > 8000 || !Array.isArray(value.history)) throw new Error('Choose Pass, Fail or Not tested and use at most 8000 characters for test notes.');
  const ids = new Set();
  for (const entry of value.history) {
    if (!entry || typeof entry !== 'object' || typeof entry.id !== 'string' || !/^[a-f0-9-]{36}$/.test(entry.id) || ids.has(entry.id) || typeof entry.at !== 'string' || !Number.isFinite(Date.parse(entry.at)) || !testStatuses.includes(entry.status) || typeof entry.notes !== 'string' || entry.notes.length > 8000) throw new Error('Invalid test history. Keep the original file.');
    ids.add(entry.id);
  }
  // Retain extra metadata on test records; a form edit must not strip it.
  return structuredClone(value);
}

export function mergeTestHistory(incoming, current) {
  if (!incoming) return current && structuredClone(current);
  if (!current) return structuredClone(incoming);
  const entries = new Map(current.history.map(entry => [entry.id, entry]));
  for (const entry of incoming.history) {
    if (entries.has(entry.id) && canonical(entries.get(entry.id)) !== canonical(entry)) throw new Error('Two test history entries use the same ID with different content. Keep both original files.');
    entries.set(entry.id, entry);
  }
  return { ...current, ...incoming, history: [...entries.values()] };
}

export function recordTest(value, previous) {
  if (!value) return previous;
  const next = validateTests(value), before = previous || blankTest();
  if (!previous && next.status === 'Not tested' && !next.notes && !next.history.length) return undefined;
  if (next.status !== before.status || next.notes !== before.notes) next.history.push({ id: crypto.randomUUID(), at: new Date().toISOString(), status: next.status, notes: next.notes });
  return mergeTestHistory(next, previous);
}

// Older clients/files omit this optional field. Omission never erases results.
export function preserveTests(incoming, current) {
  const plan = structuredClone(incoming);
  for (const [id, value] of Object.entries(current.overrides)) if (value.myTests) plan.overrides[id] = { ...plan.overrides[id], myTests: mergeTestHistory(plan.overrides[id]?.myTests, value.myTests) };
  const existing = new Map(current.custom.map(item => [item.id, item]));
  for (const item of plan.custom) if (existing.get(item.id)?.myTests) item.myTests = mergeTestHistory(item.myTests, existing.get(item.id).myTests);
  return plan;
}
