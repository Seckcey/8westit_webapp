'use strict';
/**
 * Audit B, P11: Milepost asks in its own in-page dialog, never in the browser's grey confirm, alert or
 * prompt box. The shared dialog is portal/public/assets/js/confirm.js (data-confirm on a form or button,
 * or window.mpConfirm()); the computer pages keep theirs, portal/public/assets/js/computer_confirm.js.
 * Those two files call window.confirm only as the fallback for a browser without <dialog>.
 *
 * This guard reads the staff app's own source (portal/public, portal/lib, portal/resources; vendored code
 * is left out) and fails on any new browser confirm(), alert() or prompt() call, so the grey box cannot
 * come back. A page still waiting to move over is listed in PENDING with its exact count; the count may
 * only go down, and the entry goes when it reaches zero.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', '..');
const DIRS = ['portal/public', 'portal/lib', 'portal/resources'];
const SKIP_DIRS = new Set(['vendor', 'w365', 'node_modules']);
// The two dialogs fall back to the browser's box when <dialog> is missing, so the question is never skipped.
const FALLBACK = new Set(['portal/public/assets/js/confirm.js', 'portal/public/assets/js/computer_confirm.js']);
// Pages not yet moved to the dialog (audit B P11, later pull requests). Counts may only go down.
const PENDING = {
  'portal/public/patches.php': 6,
  'portal/public/alerts.php': 2,
  // "Name this script for the library": a typed answer, which the dialog does not take yet.
  'portal/public/automation_assistant.php': 1,
};
// A call: confirm( / alert( / prompt(, alone or as window.x(, not a method, a $variable or part of a longer
// name. The bracket must follow the name directly (prose such as "an alert (and ..." is not a call), and
// "alert(s)" is a plural in a sentence.
const CALL = /(^|[^\w.$])(?:window\s*\.\s*)?(confirm|alert|prompt)\((?!s\))/g;

function files(dir, out = []) {
  for (const entry of fs.readdirSync(path.join(ROOT, dir), { withFileTypes: true })) {
    const rel = dir + '/' + entry.name;
    if (entry.isDirectory()) { if (!SKIP_DIRS.has(entry.name)) files(rel, out); }
    else if (/\.(php|js|mjs|html)$/.test(entry.name)) out.push(rel);
  }
  return out;
}
/** Calls on lines that are code, not comments (a line starting with //, #, /* or *). */
function calls(text) {
  const found = [];
  text.split(/\r?\n/).forEach((line, i) => {
    if (/^\s*(\/\/|#|\/\*|\*)/.test(line)) return;
    for (const m of line.matchAll(CALL)) found.push({ line: i + 1, name: m[2], text: line.trim().slice(0, 140) });
  });
  return found;
}

const ALL = DIRS.flatMap((d) => files(d));

test('the guard reads the staff app and finds both dialogs', () => {
  assert.ok(ALL.length > 300, 'it reads the source: ' + ALL.length + ' files');
  for (const f of FALLBACK) assert.ok(ALL.includes(f), f + ' exists');
  assert.equal(calls("x = 1; window.confirm('a'); alert(\"b\"); prompt('c');").length, 3, 'it sees calls');
  assert.equal(calls("tool_requires_confirm($row); mpConfirm({}); f.confirm(); $confirm(); mp_event_from_alert($r);").length, 0, 'and not other names');
  assert.equal(calls(' *   action=run  confirm(0|1)').length, 0, 'and not comments');
  assert.equal(calls("'reason' => \"2 active alert(s)\", 'opens an alert (and a ticket)', 'the system prompt (as a hash)'").length, 0, 'and not prose');
});

test('no browser confirm, alert or prompt box outside the two dialogs and the pages still pending', () => {
  const unexpected = [];
  for (const f of ALL) {
    if (FALLBACK.has(f)) continue;
    const found = calls(fs.readFileSync(path.join(ROOT, f), 'utf8'));
    const allowed = PENDING[f] || 0;
    if (found.length > allowed) unexpected.push(f + ' has ' + found.length + ' (allowed ' + allowed + '):\n    ' + found.map((c) => c.line + ': ' + c.text).join('\n    '));
  }
  assert.deepEqual(unexpected, [], 'Ask in the in-page dialog instead: data-confirm on the form (see assets/js/confirm.js) or window.mpConfirm().');
});

test('each pending page still has exactly its count, so the list shrinks as pages move over', () => {
  for (const [f, n] of Object.entries(PENDING)) {
    const found = calls(fs.readFileSync(path.join(ROOT, f), 'utf8')).length;
    assert.equal(found, n, f + ' now has ' + found + ' browser box call(s): lower its PENDING count (remove it at zero)');
  }
});

test('the shared dialog is loaded in <head>, before any form, on every page layout_header() prints', () => {
  const render = fs.readFileSync(path.join(ROOT, 'portal/lib/render.php'), 'utf8');
  const head = render.slice(render.indexOf('<head>'), render.indexOf('</head>'));
  assert.match(head, /<script src="assets\/js\/confirm\.js\?v=<\?= MP_ASSET_VER \?>"><\/script>/, 'confirm.js is in <head>, without defer or async');
  const js = fs.readFileSync(path.join(ROOT, 'portal/public/assets/js/confirm.js'), 'utf8');
  assert.ok(!/innerHTML|insertAdjacentHTML|outerHTML/.test(js), 'the dialog builds its text with textContent only');
  assert.match(js, /addEventListener\('submit',[\s\S]*\}, true\);/, 'it listens in the capture phase');
});
