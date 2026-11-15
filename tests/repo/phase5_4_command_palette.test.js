'use strict';
/**
 * Phase 5.4 slice — global command palette guard.
 *
 * Statically pins the palette's safety posture: the data endpoint is a read-only session-JSON
 * surface exposing labels only (admin pages gated server-side, never a payload/credential/job
 * column), and the front-end builds every row with createElement/textContent — server strings
 * never reach innerHTML.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT, screens } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const stripPhp = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
const DATA_RAW = readN('portal/public/palette_data.php');
const DATA = stripPhp(DATA_RAW);   // pins are about CODE — the docblock legitimately names the forbidden words
const APPJS = readN('portal/public/assets/js/app.js');
const CSS = readN('portal/public/assets/css/app.css');

test('palette_data.php is a labels-only, read-only session-JSON endpoint with server-side admin gating', () => {
  assert.match(DATA, /if \(!\$u\) json_err\('Unauthorized', 401\)/, 'session-JSON 401 contract');
  // The pages are chosen SERVER-side for this person, from the one list of screens (portal/lib/screens.php).
  assert.match(DATA, /\$pages = mp_nav_pages\(\$u\);\nforeach \(mp_screens_search_only\(\$u\) as \$screen\) \$pages\[\] = mp_screen_search_page\(\$screen\);/,
    'admin pages must be gated SERVER-side, not hidden client-side');
  const library = screens().byFile['script_library.php'];
  // named as its tab is (D4b), and still found by its old name
  assert.deepEqual([library.label, library.place], ['Fix library', 'search'], 'the tenant-sharing library must be discoverable in the command palette');
  assert.match(library.keys, /\bscript library\b/, 'searching its old name still finds it');
  assert.deepEqual(library.offered, ['house', 'admin'], 'the Script Library palette entry must remain inside the server-side admin gate');
  assert.match(DATA, /is_archived = 0/, 'archived devices must not appear');
  assert.match(DATA, /LIMIT 500/, 'the device list must stay bounded');
  for (const forbidden of [/INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i, /csrf_check\(/,
                           /payload/i, /output/i, /token/i, /rustdesk_pass/i, /body/i]) {
    assert.doesNotMatch(DATA, forbidden, `palette_data.php must not touch ${forbidden} — labels only`);
  }
});

test('the palette front-end is keyboard-first and injection-safe', () => {
  assert.match(APPJS, /\(ev\.ctrlKey \|\| ev\.metaKey\) && \(ev\.key === 'k' \|\| ev\.key === 'K'\)/, 'Ctrl/Cmd-K binding');
  assert.match(APPJS, /fetch\('palette_data\.php', \{ credentials: 'same-origin' \}\)/, 'data comes from the session endpoint');
  // Injection safety: the palette section builds rows with createElement/textContent only.
  const section = APPJS.slice(APPJS.indexOf('Phase 5.4: global command palette'), APPJS.indexOf('Local-time display'));
  assert.ok(section.length > 200, 'the palette section must exist in app.js');
  assert.ok(!/\.innerHTML\s*=/.test(section), 'server strings must never be assigned to innerHTML in the palette');
  assert.match(section, /textContent = it\.label/, 'labels must render via textContent');
  assert.match(CSS, /\.mp-palette\{/, 'the palette styles must exist');
});
