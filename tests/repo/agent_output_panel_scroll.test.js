'use strict';

/**
 * AGENT OUTPUT PANEL — SCROLL DISCIPLINE GUARD (test-only).
 *
 * Reported 2026-08-07: opening a device page (RPM-DC1) scrolled itself down repeatedly.
 *
 * Root cause: showOutput() called outCard.scrollIntoView() unconditionally. showOutput() runs on
 * EVERY poll tick (every 1.5–6s for the life of a running job), and watchLatest() auto-opens an
 * already-running job on page load — so arriving at a device with a long-running job (a DC mid
 * patch-install) yanked the page to the output card on load and then again on every tick, forever.
 *
 * The rule this pins: the page may only be scrolled in response to a click the operator just made.
 * A poll update and a page-load auto-resume must never move the viewport.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');
const WS = fs.readFileSync(path.join(ROOT, 'portal/lib/agent_workspace.php'), 'utf8');

/** Body of a `function name(...) { ... }` by brace matching (the file is inline JS inside PHP). */
function fnBody(src, name) {
  const start = src.indexOf('function ' + name + '(');
  assert.notStrictEqual(start, -1, `function ${name}() should exist`);
  const open = src.indexOf('{', start);
  let depth = 0;
  for (let i = open; i < src.length; i++) {
    if (src[i] === '{') depth++;
    else if (src[i] === '}' && --depth === 0) return src.slice(open, i + 1);
  }
  throw new Error(`unbalanced braces in ${name}()`);
}

test('showOutput() renders but never scrolls (it runs on every poll tick)', () => {
  const body = fnBody(WS, 'showOutput');
  assert.ok(!/scrollIntoView/.test(body),
    'showOutput() must not scroll — it is called from pollJob() on every tick');
  assert.match(body, /outCard\.hidden = false/, 'showOutput() still reveals the panel');
});

test('pollJob() never scrolls the page', () => {
  const body = fnBody(WS, 'pollJob');
  assert.ok(!/scrollIntoView|revealOutput\(\)/.test(body),
    'a poll update must never move the viewport under the operator');
});

test('scrolling is funnelled through exactly one helper', () => {
  const calls = WS.match(/scrollIntoView/g) || [];
  assert.strictEqual(calls.length, 1, 'only revealOutput() should call scrollIntoView');
  assert.match(fnBody(WS, 'revealOutput'), /scrollIntoView/, 'revealOutput() is that helper');
});

test('watch() scrolls only when its caller opts in', () => {
  assert.match(WS, /function watch\(jobId, title, reveal\)/, 'watch() takes an explicit reveal flag');
  assert.match(fnBody(WS, 'watch'), /if \(reveal\) revealOutput\(\)/, 'watch() scrolls only when asked');
});

test('page-load auto-resume does not scroll; operator clicks do', () => {
  // watchLatest() runs on load — this is the exact call that caused the reported bug.
  assert.match(fnBody(WS, 'watchLatest'), /watch\(j\.id, j\.action_name \|\| j\.job_type, false\)/,
    'the page-load auto-resume must pass reveal=false');
  // Quick Action button and Timeline "view output" are genuine clicks — they should bring it into view.
  assert.match(WS, /watch\(d\.job_id, a\.display_name, true\)/, 'running a Quick Action scrolls to the output');
  assert.match(WS, /watch\(jid, ttl, true\)/, 'Timeline "view output" scrolls to the output');
});
