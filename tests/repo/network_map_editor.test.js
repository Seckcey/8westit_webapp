'use strict';
// Guards for the network map editor: the layout script builds no markup from strings and talks only
// to the edit endpoint through its own form (with the CSRF token), and the endpoint keeps its gates.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8').replace(/\r\n/g, '\n');
const code = src => src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:])\/\/[^\n]*/g, '$1');

test('the layout script never builds markup from strings or runs strings as code', () => {
  const js = code(read('portal/public/assets/js/network_map.js'));
  for (const banned of [/\.innerHTML\b/, /\.outerHTML\b/, /insertAdjacentHTML/, /document\.write/, /\beval\s*\(/, /new\s+Function\s*\(/, /setTimeout\s*\(\s*['"`]/]) {
    assert.doesNotMatch(js, banned);
  }
  assert.match(js, /\.textContent\s*=/);
});

test('the layout script posts only to its own form action, with that form\'s fields', () => {
  const js = code(read('portal/public/assets/js/network_map.js'));
  const fetches = js.match(/fetch\s*\(/g) || [];
  assert.equal(fetches.length, 1);
  assert.match(js, /fetch\(form\.getAttribute\('action'\)/);
  assert.match(js, /new URLSearchParams\(new FormData\(form\)\)/);
  assert.match(js, /credentials: 'same-origin'/);
  assert.doesNotMatch(js, /https?:\/\//);
  assert.doesNotMatch(js, /XMLHttpRequest|sendBeacon|WebSocket/);
});

test('the layout form is rendered by the server with the CSRF token and the fixed endpoint', () => {
  const view = read('portal/lib/network_map_presentation.php');
  assert.match(view, /<form method="post" action="network_map_edit\.php" class="nm-layout-form" data-nm-layout-form hidden><\?php render_network_map_edit_fields\(\$csrf/);
  assert.match(view, /name="csrf" value="<\?= e\(\$csrf\) \?>"/);
  assert.doesNotMatch(view, /action="(?!network_map_edit\.php")[^"]*"/);
});

test('the edit endpoint is POST-only and checks role, CSRF and the tenant-scoped client before the change', () => {
  const ep = code(read('portal/public/network_map_edit.php'));
  const at = s => { const i = ep.indexOf(s); assert.ok(i >= 0, s); return i; };
  assert.ok(at("!== 'POST'") < at('require_admin('));
  assert.ok(at('require_admin(') < at('csrf_check()'));
  assert.ok(at('csrf_check()') < at('client_dashboard_find_client('));
  assert.ok(at('client_dashboard_find_client(') < at('network_map_edit_handle('));
  assert.match(ep, /network_map_edit_handle\(db\(\), tenant_require\(\), \$clientId, \(int\)\$user\['id'\]/);
});

test('the map builder never writes edits, and edit storage goes through the tenancy seam', () => {
  for (const file of ['portal/lib/network_map_build.php', 'portal/lib/network_map_sources.php', 'portal/lib/network_map_store.php', 'portal/cron/network_map_build.php']) {
    assert.doesNotMatch(read(file), /(INTO|UPDATE|FROM)\s+network_map_edits/i, file);
  }
  const store = read('portal/lib/network_map_edits_store.php');
  assert.doesNotMatch(store, /->\s*(prepare|query|exec)\s*\(/);
  assert.match(store, /tenant_prepare\(\$pdo, 'INSERT INTO network_map_edits/);
});
