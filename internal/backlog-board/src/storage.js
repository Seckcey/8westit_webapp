import { emptyPlan, parsePlan, STORAGE_KEY, validatePlan, MAX_BYTES } from './model.js';

export function readPlan(storage) {
  let raw = null;
  try {
    storage ??= localStorage;
    raw = storage.getItem(STORAGE_KEY);
    return { plan: raw ? parsePlan(raw) : emptyPlan(), error: '', raw };
  } catch (error) {
    return { plan: emptyPlan(), error: `Saved data could not be read. It has not been changed. ${error.message}`, raw };
  }
}

export function commitPlan(plan, expectedRevision, storage = localStorage) {
  const previous = storage.getItem(STORAGE_KEY);
  const current = previous ? parsePlan(previous) : emptyPlan();
  if (current.revision !== expectedRevision) throw new Error('Planning changed in another tab. Close this drawer and reopen the item to review the latest version before saving.');
  const updated = validatePlan({ ...plan, revision: crypto.randomUUID(), updatedAt: new Date().toISOString() });
  const encoded = JSON.stringify(updated);
  if (new TextEncoder().encode(encoded).length > MAX_BYTES) throw new Error('Planning data exceeds 1 MB. Export it and shorten notes before saving.');
  storage.setItem(STORAGE_KEY, encoded);
  return updated;
}

// Serialize cooperating tabs on browsers with Web Locks; compare revisions too.
export function savePlan(plan, expectedRevision) {
  const save = () => commitPlan(plan, expectedRevision);
  return navigator.locks ? navigator.locks.request(STORAGE_KEY, save) : Promise.resolve().then(save);
}

export function importPlan(plan, expectedRaw, storage = localStorage) {
  if (storage.getItem(STORAGE_KEY) !== expectedRaw) throw new Error('Saved planning changed after this import was opened. Close and reopen Export / Import to review the latest version.');
  const updated = validatePlan({ ...plan, revision: crypto.randomUUID(), updatedAt: new Date().toISOString() });
  const encoded = JSON.stringify(updated);
  if (new TextEncoder().encode(encoded).length > MAX_BYTES) throw new Error('Planning data exceeds 1 MB.');
  storage.setItem(STORAGE_KEY, encoded);
  return updated;
}

export function downloadJson(value, name) {
  const url = URL.createObjectURL(new Blob([typeof value === 'string' ? value : JSON.stringify(value, null, 2)], { type: 'application/json' }));
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = name;
  anchor.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
