'use strict';
/**
 * Audit D, D12: the client filter that stays across Alerts, Updates, Software and Network
 * (portal/lib/client_filter.php) only narrows what a list shows. A remembered filter must never narrow or
 * widen a write: every action and bulk action keeps working on exactly the ids it is sent.
 *
 * This guard proves it from the source:
 *   - only the list pages read the filter, and only after their own POST handling has finished;
 *   - no action endpoint, no API endpoint and no library other than the filter itself reads the
 *     remembered value or calls the filter;
 *   - the filter itself writes nothing to the database and reads clients only through the tenancy seam.
 * The behaviour (tenant boundary, memory, clearing, escaping) is tested in portal/tests/client_filter_test.php.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
// The list pages that show the filter. Alerts joins when its page is converted.
const READERS = ['portal/public/patches.php', 'portal/public/software.php', 'portal/public/network.php'];
const MARKERS = /mp_client_filter\b|mp_client_filter\(|MP_CLIENT_FILTER_SESSION_KEY|['"]mp_client_filter['"]/;

function files(dir, out = []) {
  for (const entry of fs.readdirSync(path.join(ROOT, dir), { withFileTypes: true })) {
    const rel = dir + '/' + entry.name;
    if (entry.isDirectory()) { if (!['vendor', 'w365', 'node_modules'].includes(entry.name)) files(rel, out); }
    else if (/\.(php|js)$/.test(entry.name)) out.push(rel);
  }
  return out;
}

test('the filter itself reads clients through the seam and writes nothing', () => {
  const src = read('portal/lib/client_filter.php');
  assert.match(src, /tenant_query\(db\(\), 'SELECT id, name FROM clients WHERE tenant_id = \? ORDER BY name', \[tenant_require\(\)\]\)/);
  assert.ok(!/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i.test(src.replace(/\/\*[\s\S]*?\*\//g, '')), 'no write statement');
  assert.ok(!/->prepare\(|->query\(|->exec\(/.test(src), 'no query outside the seam');
  assert.ok(!/\$_POST|\$_REQUEST/.test(src), 'it reads the address only, never a posted form');
});

test('only the list pages read the filter or the remembered value', () => {
  const users = files('portal/public').concat(files('portal/lib'), files('portal/cron'))
    .filter((f) => f !== 'portal/lib/client_filter.php' && MARKERS.test(read(f)));
  assert.deepEqual(users.sort(), READERS.slice().sort(), 'readers of the client filter');
});

test('no action or API endpoint reads it', () => {
  const actions = files('portal/public').filter((f) => /_action\.php$|\/api\//.test(f) || /\/(alerts|patches)_data\.php$/.test(f));
  assert.ok(actions.length > 10, 'the action and API endpoints are read: ' + actions.length);
  for (const f of actions) assert.ok(!MARKERS.test(read(f)), f + ' must not read the client filter');
});

test('each list page reads it only after its own POST handling has finished', () => {
  for (const f of READERS) {
    const src = read(f);
    const call = src.indexOf('mp_client_filter(');
    assert.ok(call > 0, f + ' calls the filter');
    const post = src.indexOf("REQUEST_METHOD'] ?? '') === 'POST'");
    if (f !== 'portal/public/patches.php') assert.ok(post >= 0, f + ' handles its own POST (and the guard finds it)');
    if (post >= 0) {
      // the POST block always ends in a redirect and exit, before the page reads the filter
      const exit = src.indexOf('exit;', src.indexOf("header('Location: ", post));
      assert.ok(exit > post && exit < call, f + ': the POST block ends before the filter is read');
    }
    assert.ok(!/\$_POST\[[^\]]*\]\s*\??=|\$_POST\s*=/.test(src.slice(call)), f + ': nothing after the filter changes what is posted');
  }
});

test('the chip and the picker are page markup with their own styles, not shared ones', () => {
  for (const css of ['portal/public/assets/css/updates.css', 'portal/public/assets/css/fleet-screens.css']) {
    assert.match(read(css), /\.client-filter\{/, css + ' styles the chip');
  }
  assert.ok(!/client-filter/.test(read('portal/public/assets/css/app.css')), 'app.css is unchanged');
  assert.ok(!/client_filter|client-filter/.test(read('portal/lib/render.php')), 'render.php is unchanged');
});
