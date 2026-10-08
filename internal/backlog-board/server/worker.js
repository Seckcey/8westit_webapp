import { MAX_BYTES, validatePlan } from '../src/model.js';
import { head, receipt, imported, importDigests, insertRevision } from './database.js';
import { assets } from 'board-assets';

const uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/;
const headers = { 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff', 'Referrer-Policy': 'no-referrer' };
const json = (body, status = 200) => Response.json(body, { status, headers });
const canonical = value => JSON.stringify(value, (_, item) => item && typeof item === 'object' && !Array.isArray(item) ? Object.fromEntries(Object.keys(item).sort().map(key => [key, item[key]])) : item);
async function digest(value) { return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(canonical(value)))), byte => byte.toString(16).padStart(2, '0')).join(''); }

async function boundedJson(request) {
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
function validateRequest(raw, owner) {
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
async function snapshot(db, owner) {
  // Read the head last so an acknowledged write is never replaced by an older receipt.
  const imports = await importDigests(db, owner);
  return { account: owner, imports, plan: await head(db, owner) };
}

export default {
  async fetch(request, env) {
    // Only the Sites dispatcher may supply this identity in production.
    // The existing owner-private audience is a separate required deployment gate.
    const owner = request.headers.get('oai-authenticated-user-id');
    if (!owner || owner.length > 512) return json({ error: 'Sign in to open your private work board.', code: 'sign_in' }, 401);
    const url = new URL(request.url);
    if (url.pathname !== '/api/plan') {
      if (url.pathname.startsWith('/api/')) return json({ error: 'Not found.' }, 404);
      if (!['GET', 'HEAD'].includes(request.method)) return json({ error: 'Method not allowed.' }, 405);
      const asset = assets[url.pathname];
      if (!asset) return new Response('Not found', { status: 404, headers });
      return new Response(request.method === 'HEAD' ? null : asset.body, { headers: { ...headers, 'Content-Type': asset.type, 'Content-Security-Policy': "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'" } });
    }
    if (!env.DB) return json({ error: 'Shared saving is unavailable. Your draft has not been discarded.', code: 'unavailable' }, 503);
    try {
      if (request.method === 'GET') return json(await snapshot(env.DB, owner));
      if (request.method !== 'POST') return json({ error: 'Method not allowed.' }, 405);
      if (request.headers.get('Origin') !== url.origin || !request.headers.get('Content-Type')?.startsWith('application/json')) return json({ error: 'Open this board to save changes.', code: 'origin' }, 403);
      let input;
      try { input = validateRequest(await boundedJson(request), owner); }
      catch (error) { return json({ error: error instanceof SyntaxError ? 'Invalid save data.' : error.message, code: 'invalid' }, 400); }
      const hash = await digest(input);
      const prior = await receipt(env.DB, owner, input.operationId);
      if (prior) {
        if (prior.request_hash !== hash) return json({ error: 'This save ID was already used for different changes. Keep your draft and reload the latest plan.', code: 'operation_reused' }, 409);
        return json({ ...await snapshot(env.DB, owner), receipt: { operationId: prior.operation_id, savedAt: prior.saved_at, replayed: true } });
      }
      if (input.importDigest && await imported(env.DB, owner, input.importDigest)) return json({ ...await snapshot(env.DB, owner), code: 'already_imported', error: 'This exact file was already merged. It has not been added twice.' }, 409);
      const plan = validatePlan({ ...input.plan, revision: input.operationId, updatedAt: new Date().toISOString() });
      if (new TextEncoder().encode(JSON.stringify(plan)).length > MAX_BYTES) return json({ error: 'The plan needs a little more room for save details. Shorten a note before saving.', code: 'invalid' }, 400);
      if (await insertRevision(env.DB, owner, input, hash, plan)) return json({ ...await snapshot(env.DB, owner), receipt: { operationId: input.operationId, savedAt: plan.updatedAt, replayed: false } });
      // A simultaneous duplicate request may have won the conditional insert.
      const winner = await receipt(env.DB, owner, input.operationId);
      if (winner && winner.request_hash === hash) return json({ ...await snapshot(env.DB, owner), receipt: { operationId: winner.operation_id, savedAt: winner.saved_at, replayed: true } });
      if (winner) return json({ error: 'This save ID was already used for different changes.', code: 'operation_reused' }, 409);
      const duplicateImport = input.importDigest && await imported(env.DB, owner, input.importDigest);
      return json({ ...await snapshot(env.DB, owner), code: duplicateImport ? 'already_imported' : 'conflict', error: duplicateImport ? 'This exact file was already merged. It has not been added twice.' : 'The shared plan changed. Review the differences before saving.' }, 409);
    } catch {
      // Database exceptions may contain SQL/values. Do not return or log them.
      console.error('backlog_storage_unavailable');
      return json({ error: 'Shared saving could not be confirmed. Keep this draft and check the save again.', code: 'unavailable' }, 503);
    }
  },
};
