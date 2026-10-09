// Synthetic tests only. This adapter is never bundled or deployed to Sites.
import { createServer } from 'node:http';
import { readFile, readdir } from 'node:fs/promises';
import { Miniflare } from 'miniflare';
if (process.env.BACKLOG_SYNTHETIC !== '1') throw new Error('Use BACKLOG_SYNTHETIC=1 only in the isolated synthetic test container.');
const runtime = new Miniflare({ modules: true, scriptPath: 'dist/server/index.js', compatibilityDate: '2026-05-15', d1Databases: { DB: 'backlog-synthetic-ui' } });
const db = await runtime.getD1Database('DB');
for (const file of (await readdir('drizzle')).filter(file => file.endsWith('.sql')).sort()) {
  for (const statement of (await readFile(`drizzle/${file}`, 'utf8')).split('--> statement-breakpoint').filter(value => value.trim())) await db.prepare(statement).run();
}
const server = createServer(async (req, res) => {
  try {
    const parts = []; for await (const part of req) parts.push(part);
    const response = await runtime.dispatchFetch(`http://127.0.0.1:4173${req.url}`, { method: req.method, headers: req.headers, ...(!['GET', 'HEAD'].includes(req.method) ? { body: Buffer.concat(parts) } : {}) });
    res.writeHead(response.status, Object.fromEntries(response.headers)); res.end(Buffer.from(await response.arrayBuffer()));
  } catch { res.writeHead(500); res.end('Synthetic preview unavailable'); }
});
server.listen(4173, '127.0.0.1');
for (const signal of ['SIGTERM', 'SIGINT']) process.on(signal, async () => { server.close(); await runtime.dispose(); process.exit(0); });
