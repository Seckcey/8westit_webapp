import { build } from 'esbuild';
import { cp, mkdir, readFile, readdir, writeFile } from 'node:fs/promises';
import { extname } from 'node:path';

const assets = {};
const types = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.svg': 'image/svg+xml' };
async function collect(directory, prefix = '') {
  for (const entry of await readdir(directory, { withFileTypes: true })) {
    const path = `${directory}/${entry.name}`, route = `${prefix}/${entry.name}`;
    if (entry.isDirectory()) await collect(path, route);
    else {
      if (!types[extname(entry.name)]) throw new Error(`Unexpected public asset type: ${entry.name}`);
      assets[route] = { body: await readFile(path, 'utf8'), type: types[extname(entry.name)] };
    }
  }
}
await collect('dist/client'); assets['/'] = assets['/index.html'];
await build({ entryPoints: ['server/worker.js'], outfile: 'dist/server/index.js', bundle: true, format: 'esm', platform: 'browser', target: 'es2022', plugins: [{ name: 'board-assets', setup(builder) { builder.onResolve({ filter: /^board-assets$/ }, () => ({ path: 'board-assets', namespace: 'board' })); builder.onLoad({ filter: /.*/, namespace: 'board' }, () => ({ contents: `export const assets = ${JSON.stringify(assets)}`, loader: 'js' })); } }] });
await mkdir('dist/.openai', { recursive: true });
// No Site identity here. The sole publisher preserves it in the managed checkout.
let hosting = { d1: 'DB', r2: null, capabilities: ['mcp'] };
try {
  const source = JSON.parse(await readFile('.openai/hosting.json', 'utf8'));
  if (source.static) throw new Error('Publisher must deliberately convert the same Site from static to Worker mode.');
  if (source.d1 !== 'DB') throw new Error('The Worker requires the logical DB binding.');
  hosting = { ...source, capabilities: [...new Set([...(source.capabilities || []), 'mcp'])] };
} catch (error) { if (error.code !== 'ENOENT') throw error; }
await writeFile('dist/.openai/hosting.json', JSON.stringify(hosting) + '\n');
await cp('drizzle', 'dist/.openai/drizzle', { recursive: true });
