import { assets } from 'board-assets';
import { handleMcp } from './mcp.js';
import { snapshot, saveRequest, validateRequest, boundedJson, digest } from './plan-service.js';
const headers = { 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff', 'Referrer-Policy': 'no-referrer' };
const json = (body, status = 200) => Response.json(body, { status, headers });

export default {
  async fetch(request, env) {
    // Only the Sites dispatcher may supply this identity in production.
    // The existing owner-private audience is a separate required deployment gate.
    const owner = request.headers.get('oai-authenticated-user-id');
    if (!owner || owner.length > 512) return json({ error: 'Sign in to open your private work board.', code: 'sign_in' }, 401);
    const url = new URL(request.url);
    if (url.pathname === '/mcp') return handleMcp(request, env, owner);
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
      return await saveRequest(env.DB, owner, input, hash);
    } catch {
      // Database exceptions may contain SQL/values. Do not return or log them.
      console.error('backlog_storage_unavailable');
      return json({ error: 'Shared saving could not be confirmed. Keep this draft and check the save again.', code: 'unavailable' }, 503);
    }
  },
};
