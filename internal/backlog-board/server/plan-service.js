import { preserveTests } from '../src/test-results.js';
import { MAX_BYTES, validatePlan, preserveExtensions } from '../src/model.js';
import { head, receipt, imported, importDigests, insertRevision } from './database.js';
import { preserveOmittedDates } from '../src/calendar.js';

const uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/;
const headers = { 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff', 'Referrer-Policy': 'no-referrer' };
const json = (body, status = 200) => Response.json(body, { status, headers });
const canonical = value => JSON.stringify(value, (_, item) => item && typeof item === 'object' && !Array.isArray(item) ? Object.fromEntries(Object.keys(item).sort().map(key => [key, item[key]])) : item);
export async function digest(value) { return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(canonical(value)))), byte => byte.toString(16).padStart(2, '0')).join(''); }

export async function boundedJson(request) {
  const reader = request.body?.getReader();
  if (!reader) throw new Error('A save body is required.');
  const parts = []; let bytes = 0;
  while (true) {
    const { done, value } = await reader.read(); if (done) break;
    bytes += value.byteLength;
    if (bytes > MAX_BYTES + 50_000) { await reader.cancel(); throw new Error('The save is too large.'); }
    parts.push(value);
  }
  const body = new Uint8Array(bytes); let offset = 0;
  for (const part of parts) { body.set(part, offset); offset += part.byteLength; }
  return JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(body));
}
export function validateRequest(raw, owner) {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw) || Object.keys(raw).some(key => !['operationId', 'expectedRevision', 'account', 'plan', 'importDigest', 'importMapping'].includes(key))) throw new Error('Invalid save request.');
  if (raw.account !== owner) throw new Error('This draft belongs to a different signed-in account.');
  if (!uuid.test(raw.operationId) || typeof raw.expectedRevision !== 'string' || raw.expectedRevision.length > 100) throw new Error('Invalid save identity.');
  const plan = validatePlan(raw.plan);
  if (new TextEncoder().encode(JSON.stringify(plan)).length > MAX_BYTES) throw new Error('Planning data exceeds 1 MB.');
  if (raw.importDigest !== undefined && !/^[a-f0-9]{64}$/.test(raw.importDigest)) throw new Error('Invalid import identity.');
  const mapping = raw.importMapping || {};
  if (!mapping || typeof mapping !== 'object' || Array.isArray(mapping) || Object.keys(mapping).length > 250 || (!raw.importDigest && Object.keys(mapping).length)) throw new Error('Invalid import mapping.');
  const ids = new Set(plan.custom.map(item => item.id));
  for (const [from, to] of Object.entries(mapping)) if (!/^LOCAL-[a-f0-9-]{36}$/.test(from) || typeof to !== 'string' || !ids.has(to) || from === to) throw new Error('Invalid import mapping.');
  return { ...raw, plan, importMapping: mapping };
}
export async function snapshot(db, owner) {
  // Read the head last so an acknowledged write is never replaced by an older receipt.
  const imports = await importDigests(db, owner);
  return { account: owner, imports, plan: await head(db, owner) };
}

export async function saveRequest(db, owner, input, hash) {
  const prior = await receipt(db, owner, input.operationId);
  if (prior) {
    if (prior.request_hash !== hash) return json({ error: 'This save ID was already used for different changes. Keep your draft and reload the latest plan.', code: 'operation_reused' }, 409);
    return json({ ...await snapshot(db, owner), receipt: { operationId: prior.operation_id, savedAt: prior.saved_at, replayed: true } });
  }
  if (input.importDigest && await imported(db, owner, input.importDigest)) return json({ ...await snapshot(db, owner), code: 'already_imported', error: 'This exact file was already merged. It has not been added twice.' }, 409);
  const current = await head(db, owner);
  const plan = validatePlan({ ...preserveExtensions(preserveTests(preserveOmittedDates(input.plan, current), current), current), revision: input.operationId, updatedAt: new Date().toISOString() });
  if (new TextEncoder().encode(JSON.stringify(plan)).length > MAX_BYTES) return json({ error: 'The plan needs a little more room for save details. Shorten a note before saving.', code: 'invalid' }, 400);
  if (await insertRevision(db, owner, input, hash, plan)) return json({ ...await snapshot(db, owner), receipt: { operationId: input.operationId, savedAt: plan.updatedAt, replayed: false } });
  // A simultaneous duplicate request may have won the conditional insert.
  const winner = await receipt(db, owner, input.operationId);
  if (winner && winner.request_hash === hash) return json({ ...await snapshot(db, owner), receipt: { operationId: winner.operation_id, savedAt: winner.saved_at, replayed: true } });
  if (winner) return json({ error: 'This save ID was already used for different changes.', code: 'operation_reused' }, 409);
  const duplicateImport = input.importDigest && await imported(db, owner, input.importDigest);
  return json({ ...await snapshot(db, owner), code: duplicateImport ? 'already_imported' : 'conflict', error: duplicateImport ? 'This exact file was already merged. It has not been added twice.' : 'The shared plan changed. Review the differences before saving.' }, 409);
}

