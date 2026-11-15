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
  assert.deepEqual(library.offered, ['house', 'admin'], 'the palette\'s Fix library line must remain inside the server-side admin gate');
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

// ── Search's second version (audit D, D10) ──────────────────────────────────────────────────────
const SECTION = APPJS.slice(APPJS.indexOf('Phase 5.4: global command palette'), APPJS.indexOf('Local-time display'));
const RENDER = readN('portal/lib/render.php');
const WORKSPACE = readN('portal/lib/agent_workspace.php');
const AGENT = readN('portal/public/agent.php');
const fnBody = (src, name) => {
  const at = src.indexOf(`function ${name}(`);
  assert.ok(at !== -1, `${name}() must exist`);
  let depth = 0, i = src.indexOf('{', at);
  for (; i < src.length; i++) { if (src[i] === '{') depth++; else if (src[i] === '}' && --depth === 0) break; }
  return src.slice(at, i + 1);
};

test('D10: search only navigates — one read, no request that could change anything', () => {
  assert.equal((SECTION.match(/\bfetch\(/g) || []).length, 1, 'the palette reads palette_data.php and nothing else');
  for (const forbidden of [/XMLHttpRequest/, /sendBeacon/, /method\s*:/, /\.submit\(/, /requestSubmit/, /FormData/, /csrf/i]) {
    assert.doesNotMatch(SECTION, forbidden, `the palette must not ${forbidden}: every row is a link to a page that makes its own check`);
  }
  // Every way out of the palette is one assignment of a row's (or a rail link's) address.
  assert.deepEqual(SECTION.match(/window\.location\.href = [^;]+;/g),
    ['window.location.href = it.href;', 'window.location.href = link.href;'], 'only a row\'s link or a rail item\'s link is followed');
  // The addresses it builds are existing, guarded pages, filled only with an id made of digits.
  assert.match(SECTION, /function palId\(v\) \{ return String\(Math\.max\(0, parseInt\(v, 10\) \|\| 0\)\); \}/);
  for (const href of ["'remote.php?id=' + id", "'agent.php?id=' + id + '&tab=' + encodeURIComponent(t.tab)",
                      "'deploy.php?client_id=' + id", "String(t.href).split('{id}').join(id)",
                      "'agent.php?id=' + palId(dv.id)", "'client.php?id=' + palId(c.id)"]) {
    assert.ok(SECTION.includes(`href: ${href}`), `the palette builds ${href}`);
  }
  assert.match(fnBody(SECTION, 'palComputerParts'), /if \(!palData\.staff\) return out;/, 'Connect and a computer\'s parts are drawn for staff only');
  assert.match(fnBody(SECTION, 'palClientParts'), /if \(palData\.staff\) \{\s*out\.push\(\{ kind: 'part', name: 'Add computer'/, '"Add computer for" a client is drawn for staff only');
});

test('D10: a computer\'s parts carry its own tab names and agent.php\'s own keys', () => {
  const data = DATA_RAW.slice(DATA_RAW.indexOf('$computerTabs = $staff ? ['), DATA_RAW.indexOf('] : [];', DATA_RAW.indexOf('$computerTabs')));
  const parts = [...data.matchAll(/\['label' => '([^']+)', 'tab' => '([a-z]+)'/g)].map((m) => [m[1], m[2]]);
  const tabs = fnBody(WORKSPACE, 'render_agent_workspace');
  const windows = tabs.slice(tabs.indexOf('$tabs = $windowsSurface'), tabs.indexOf(': [\'overview\''));
  const shown = [...windows.matchAll(/'([a-z]+)' +=> \['([^']+)', '([^']*)', \[/g)].map((m) => [m[2] + m[3], m[1]]);
  assert.equal(parts.length, 5, 'a computer has five parts in search');
  assert.deepEqual(parts, shown, 'search names each part of a computer exactly as its tab does, with the same key');
  // A Mac or Linux computer's page has the same parts: agent.php sends every one of these keys on to it.
  // (Overview is where that page opens by default.)
  const forward = AGENT.slice(AGENT.indexOf('$nativeTab = ['), AGENT.indexOf("?? 'overview';", AGENT.indexOf('$nativeTab = [')));
  assert.ok(forward.length > 0, 'agent.php still forwards a Mac or Linux computer\'s tab keys');
  for (const [, key] of parts.filter(([, k]) => k !== 'overview')) {
    assert.ok(new RegExp(`'${key}' => '[a-z#]+'`).test(forward), `agent.php forwards ?tab=${key} to the Mac and Linux page`);
  }
  assert.match(DATA, /foreach \(client_dashboard_tab_family\(\$u, \$clientSlot\) as \$tab\)/, 'a client\'s tabs are the ones its own pages draw for this person');
  assert.match(DATA, /mp_home_recent_endpoints_read\(db\(\), tenant_require\(\), \(int\)\(\$u\['id'\] \?\? 0\)\)/, 'recent computers are Home\'s own list for this person');
});

test('D10: what a person opened is kept by kind and id only, apart for each MSP and person, and forgotten at sign-out', () => {
  assert.ok(SECTION.includes("return 'mp-pal-recent-' + palId(me.tenant) + '-' + palId(me.user);"), 'the key names the MSP and the person');
  assert.ok(DATA.includes("'me' => ['tenant' => tenant_require(), 'user' => (int)($u['id'] ?? 0)],"), 'the MSP comes from the tenant seam');
  assert.ok(fnBody(SECTION, 'palForget').includes("if (k && k.indexOf('mp-pal-') === 0) localStorage.removeItem(k);"), 'every mp-pal- key is removed');
  assert.ok(SECTION.includes("if (out && /(^|\\/)logout\\.php$/.test(out.getAttribute('href') || '')) palForget();"), 'signing out forgets');
  assert.equal((SECTION.match(/localStorage\.setItem\(/g) || []).length, 2, 'two writes: the recent list and the single-keys choice');
  assert.match(SECTION, /localStorage\.setItem\(palRecentKey\(\), JSON\.stringify\(list\.slice\(0, 10\)\)\)/);
  const recs = [...SECTION.matchAll(/rec: ([^,}]+)/g)].map((m) => m[1].trim());
  assert.ok(recs.length >= 6, 'every row that can be remembered says what it is');
  for (const rec of recs) {
    assert.match(rec, /^'[dc]:' \+ (?:palId\([a-z.]+\)|id)$|^parts\[i\]\.rec$/, `a remembered row is a kind and an id only (${rec})`);
  }
});

test('D10: a page with no search field (it holds a secret) opens no palette and answers no key', () => {
  assert.match(SECTION, /function palOffered\(\) \{ return !!document\.querySelector\('\[data-mp-palette-open\]'\); \}/);
  assert.match(fnBody(SECTION, 'palOpen'), /^function palOpen\(\) \{\s*if \(!palOffered\(\)\) return;/, 'the palette itself refuses to open there');
  assert.match(SECTION, /\(ev\.ctrlKey \|\| ev\.metaKey\) && \(ev\.key === 'k' \|\| ev\.key === 'K'\)\) \{\s*\/\/[^\n]*\n\s*if \(!palOffered\(\)\) return;\s*ev\.preventDefault\(\);/,
    'Ctrl/Cmd-K is left to the browser where there is no search');
  assert.ok(fnBody(SECTION, 'palBusy').includes("document.querySelectorAll('[aria-modal=\"true\"]')"), 'any modal overlay on screen stops the single keys, not only <dialog>');
  assert.match(SECTION, /if \(!palOffered\(\) \|\| !palSingleKeysOn\(\) \|\| palTyping\(ev\.target\) \|\| palBusy\(\)\) \{ palGAt = 0; return; \}/,
    'the single keys answer only where search is offered, when they are on, outside a field and with nothing else asking');
  assert.match(fnBody(SECTION, 'keysShow'), /if \(!palOffered\(\)\) return;/);
  // The rail's Keyboard shortcuts item and the search field are drawn under the same condition.
  const cond = "<?php if ($u && (!$sensitiveResponse || $allowSensitiveLocalPolling === true)): ?>";
  assert.equal(RENDER.split(cond).length - 1, 2, 'the shortcuts item and the search field share one condition');
  assert.match(RENDER, /<button type="button" class="nav-keys" data-mp-shortcuts-open aria-haspopup="dialog">/);
});

test('D10: the single keys can be turned off (WCAG 2.1.4) and never fire while typing', () => {
  assert.match(SECTION, /function palSingleKeysOn\(\) \{\s*try \{ return localStorage\.getItem\(PAL_KEYS_OFF\) !== '1'; \} catch \(e\) \{ return true; \}/);
  assert.match(SECTION, /return tag === 'INPUT' \|\| tag === 'TEXTAREA' \|\| tag === 'SELECT' \|\| !!t\.isContentEditable;/);
  assert.match(SECTION, /if \(ev\.defaultPrevented \|\| ev\.ctrlKey \|\| ev\.metaKey \|\| ev\.altKey \|\| ev\.isComposing\) return;/);
  assert.match(SECTION, /Use the single keys \(\/, g and \?\)\. Ctrl K always works\./);
  // g then a letter only follows a link the rail itself offers this person.
  assert.match(SECTION, /var link = PAL_GO\[i\]\[0\] === ev\.key \? palRailLink\(PAL_GO\[i\]\[1\]\) : null;/);
});
