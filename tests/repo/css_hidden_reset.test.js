'use strict';

/**
 * UX GUARD — the HTML `hidden` attribute must actually hide (founder directive 2026-07-29).
 *
 * Root cause this guards: author CSS such as `.rule-editor-row label{display:flex}` outranks the UA
 * stylesheet's `[hidden]{display:none}`, so form fields JavaScript marks `hidden = true` (e.g. the
 * schedule form's recurrence-dependent fields — At (UTC) / Day / Every (min)) stayed visible. The fix is
 * one global reset in app.css; this guard proves it exists and that the schedule form's scToggle()
 * flips `hidden` on all three conditional wraps, so "fields that do not apply disappear" everywhere the
 * platform uses the `hidden` property.
 *
 * Test-only: reads static files; no browser, server, or database.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

test('app.css has a global [hidden] reset that beats author display rules', () => {
  const css = read('portal/public/assets/css/app.css');
  assert.match(css, /\[hidden\]\s*\{\s*display\s*:\s*none\s*!important\s*;?\s*\}/,
    'app.css must contain [hidden]{display:none !important} so JS-hidden fields actually hide');
});

test('schedule form scToggle() hides every non-applicable recurrence field', () => {
  const page = read('portal/public/automation.php');
  const m = page.match(/function scToggle\(\)\{[^}]*\}/);
  assert.ok(m, 'scToggle() must exist');
  const fn = m[0];
  for (const wrap of ['sc-time-wrap', 'sc-dow-wrap', 'sc-int-wrap']) {
    assert.ok(fn.includes(`getElementById('${wrap}').hidden=`),
      `scToggle() must set hidden on #${wrap}`);
  }
  // Interval => only Every(min); Daily => only At(UTC); Weekly => At(UTC)+Day.
  assert.ok(fn.includes("(r==='interval')"), 'At(UTC) hidden exactly when interval');
  assert.ok(fn.includes("(r!=='weekly')"), 'Day hidden unless weekly');
  assert.ok(fn.includes("(r!=='interval')"), 'Every(min) hidden unless interval');
});
