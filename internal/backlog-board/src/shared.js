import { validatePlan } from './model.js';
export const PENDING_KEY = 'it365:backlog-pending:v1';
export class SaveError extends Error { constructor(message, code, response) { super(message); this.code = code; this.response = response; } }
export function readPending(storage) {
  let raw = null;
  try {
    storage ??= sessionStorage;
    raw = storage.getItem(PENDING_KEY); const value = raw ? JSON.parse(raw) : null;
    if (raw) {
      if (!value?.request || typeof value.request.account !== 'string' || !value.request.account || !/^[a-f0-9-]{36}$/.test(value.request.operationId) || typeof value.request.expectedRevision !== 'string') throw new Error('Invalid recovery request');
      validatePlan(value.request.plan); validatePlan(value.base);
    }
    return { value, raw, error: '' };
  }
  catch { return { value: null, raw, error: 'A recovery draft could not be read. Browser storage has not been changed.' }; }
}
export function rememberPending(value, storage) {
  try {
    storage ??= sessionStorage;
    const previous = readPending(storage);
    if (previous.error) return 'Older recovery data could not be read and was left untouched. Keep this page open and download the current draft before leaving.';
    if (value) storage.setItem(PENDING_KEY, JSON.stringify(value)); else storage.removeItem(PENDING_KEY); return '';
  }
  catch { return 'This browser cannot keep a recovery draft after closing the page. Keep the page open or download your draft.'; }
}
export async function fingerprint(plan) {
  const canonical = JSON.stringify(validatePlan(plan), (_, item) => item && typeof item === 'object' && !Array.isArray(item) ? Object.fromEntries(Object.keys(item).sort().map(key => [key, item[key]])) : item);
  const bytes = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(canonical));
  return Array.from(new Uint8Array(bytes), byte => byte.toString(16).padStart(2, '0')).join('');
}
export async function loadShared(fetcher = fetch) { return api(undefined, fetcher); }
export async function saveShared(request, fetcher = fetch) { return api(request, fetcher); }
async function api(request, fetcher) {
  const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 20_000);
  try {
    const response = await fetcher('/api/plan', { method: request ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store', signal: controller.signal, ...(request ? { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(request) } : {}) });
    const data = await response.json();
    if (!response.ok) throw new SaveError(data.error || 'Shared saving is unavailable.', data.code || 'unavailable', data);
    if (typeof data.account !== 'string' || !Array.isArray(data.imports)) throw new Error('Invalid response');
    data.plan = validatePlan(data.plan);
    if (request && data.receipt?.operationId !== request.operationId) throw new Error('Missing save receipt');
    return data;
  } catch (error) {
    if (error instanceof SaveError) throw error;
    throw new SaveError(request ? 'The save could not be confirmed. Your draft is kept here; use Check this save when connected.' : 'The shared plan could not be loaded. Reconnect and refresh before editing.', 'unavailable');
  } finally { clearTimeout(timer); }
}
