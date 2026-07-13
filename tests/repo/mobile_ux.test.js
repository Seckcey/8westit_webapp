'use strict';

/**
 * MOBILE NAV + RESPONSIVE TABLE GUARD (test-only).
 *
 * These are static assertions over app.css / app.js / render.php / _style-preview.html. They cannot
 * replace a real browser — Fable does the visual pass — but they DO pin the two specific defects that
 * this branch exists to fix, so neither can silently come back:
 *
 *   1. The responsive-table regression. The first cut forced `.grid{min-width:520px}` on EVERY table at
 *      <=780px but only gave a scroll box to `.card:has(> .grid)` — a DIRECT-CHILD selector. A table one
 *      level deeper (inside a <form>, e.g. agent.php's patch/winget tables) got the forced width with
 *      nowhere to scroll, so it pushed the whole PAGE sideways. That is strictly worse than doing
 *      nothing. The invariant: no blanket min-width on `.grid` unless every matching table is guaranteed
 *      a contained scroll box.
 *
 *   2. `:has()` in a selector LIST. CSS error-recovery discards the ENTIRE list if one selector fails to
 *      parse, so `.card:has(> .grid),.folder details{...}` silently took `.folder details` down with it
 *      on any browser without :has(). Essential behavior must not depend on :has() at all.
 *
 * Reads files only. No network, no database, no production system, no Mission Control.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');

const CSS_RAW = read('portal/public/assets/css/app.css');
const JS = read('portal/public/assets/js/app.js');
const RENDER = read('portal/lib/render.php');
const PREVIEW = read('portal/public/_style-preview.html');

/**
 * Strip /* … *\/ comments before analysing CSS. Without this the guards fire on their own
 * documentation — the comments in app.css necessarily quote the very selector they warn against.
 * We assert on RULES, not on prose.
 */
const CSS = CSS_RAW.replace(/\/\*[\s\S]*?\*\//g, '');

/**
 * The nav block this branch adds, isolated from the rest of app.js.
 *
 * Scoping matters. app.js ALREADY uses innerHTML on `main` to mount the chart SVG (canvas.innerHTML
 * = buildSvg(...)), from a fixed client-side palette with no server strings. That is pre-existing,
 * untouched by this branch, and out of scope here. Asserting over the whole file would fail on code
 * this branch never wrote — and a guard that fails for the wrong reason gets deleted.
 */
const NAV_BLOCK = (() => {
  const start = JS.indexOf('var navToggle');
  const end = JS.indexOf('// Appearance:');
  return start >= 0 && end > start ? JS.slice(start, end) : '';
})();

/* ── 1. The responsive-table regression ────────────────────────────────────────────────── */

/**
 * Find every rule that forces a BLANKET min-width on a table.
 *
 * Parses RULES, not lines. The first cut of this guard scanned line-by-line and anchored on `^`, so
 * it only ever saw a rule written entirely on one line — the exact form the offending commit happened
 * to use. Reformat that same rule across three lines and the guard went quiet while the regression
 * sailed through. Fable demonstrated the miss; this is the repair.
 *
 * "Blanket" means the selector targets the table class and NOTHING else — `.grid`, `.grid.mini`,
 * `.agents-grid`. Those hit every table in the portal regardless of where it sits, which is precisely
 * what made the original bug page-wide. A scoped or unrelated selector (`.inline-form label`,
 * `.grid-wrap`, `.card .grid`) is somebody else's business and is deliberately NOT flagged — a guard
 * that cries wolf on unrelated CSS gets deleted.
 *
 * Returns the offending "selector { body }" strings, so a failure names the culprit.
 */
function findBlanketGridMinWidth(cssText) {
  const css = cssText.replace(/\/\*[\s\S]*?\*\//g, '');   // comments never declare anything
  const flat = css.replace(/\s+/g, ' ');                  // a rule is a rule however it is wrapped

  // Innermost blocks only: a body containing no braces. This walks rules inside @media untouched.
  const RULE = /([^{}]+)\{([^{}]*)\}/g;
  // The table classes, standing alone (optionally with extra classes, e.g. .grid.mini).
  const BLANKET = /^\.(grid|agents-grid)(\.[A-Za-z0-9_-]+)*$/;
  const MIN_WIDTH = /(^|;)\s*min-width\s*:/;

  const offenders = [];
  let m;
  while ((m = RULE.exec(flat)) !== null) {
    const selectors = m[1].split(',').map((s) => s.trim()).filter(Boolean);
    const body = m[2].trim();
    if (!MIN_WIDTH.test(body)) continue;
    if (selectors.some((s) => BLANKET.test(s))) {
      offenders.push(`${selectors.join(', ')} { ${body} }`);
    }
  }
  return offenders;
}

test('no blanket min-width is forced on .grid tables (the audited page-overflow regression)', () => {
  // A min-width on a table with no scroll container forces horizontal scroll onto the PAGE.
  assert.deepEqual(
    findBlanketGridMinWidth(CSS_RAW), [],
    'A blanket min-width on .grid re-introduces the audited regression: every table gets the forced\n' +
      'width, but tables nested inside a <form> or <details> have no scroll box, so the PAGE scrolls\n' +
      'sideways. If you need a min-width, first guarantee a contained scroll box for EVERY .grid.'
  );
});

test('the blanket-min-width guard catches the rule however it is formatted (guard self-test)', () => {
  // Synthetic probes. Each MUST be caught — the middle two are the formats that defeated the old
  // line-based scan, which is how this regression could have come back unnoticed.
  const MUST_CATCH = [
    ['single line', '@media(max-width:780px){.grid{min-width:520px}}'],
    ['multi-line', '@media (max-width: 780px) {\n  .grid {\n    min-width: 520px;\n  }\n}'],
    ['whitespace-heavy, multi-selector', '.grid,\n.other {\n  min-width:\n    520px;\n}'],
    ['.grid.mini variant', '.grid.mini {\n  min-width: 480px;\n}'],
    ['.agents-grid variant', '.agents-grid\n{\nmin-width : 680px ;\n}'],
    ['hidden behind a comment', '/* .grid{color:red} */\n.grid {\n  min-width: 520px;\n}'],
  ];
  const missed = MUST_CATCH.filter(([, css]) => findBlanketGridMinWidth(css).length === 0).map(([n]) => n);
  assert.deepEqual(
    missed, [],
    'The guard FAILED to catch a blanket .grid min-width in these formats, so the audited\n' +
      'page-overflow regression could return without any test failing:\n  ' + missed.join('\n  ')
  );

  // And it must stay quiet on CSS that has nothing to do with the table-width regression, or it
  // becomes noise and gets switched off.
  const MUST_IGNORE = [
    ['unrelated selector with min-width', '.inline-form label {\n  min-width: 100%;\n}'],
    ['different class that merely starts with grid', '.grid-wrap {\n  min-width: 520px;\n}'],
    ['scoped descendant selector', '.card .grid {\n  min-width: 520px;\n}'],
    ['.grid rule with no min-width', '.grid {\n  display: block;\n  overflow-x: auto;\n}'],
    ['min-width on a non-table component', '.nav-toggle {\n  min-width: 44px;\n}'],
  ];
  const falsePositives = MUST_IGNORE.filter(([, css]) => findBlanketGridMinWidth(css).length > 0).map(([n]) => n);
  assert.deepEqual(
    falsePositives, [],
    'The guard flagged CSS unrelated to the blanket-table-width regression. False positives get\n' +
      'guards disabled:\n  ' + falsePositives.join('\n  ')
  );
});

test('every .grid table is its own scroll container at the mobile breakpoint', () => {
  // Containment must not depend on where the table sits in the DOM.
  assert.ok(
    /\.grid\{[^}]*display:\s*block[^}]*overflow-x:\s*auto/.test(CSS.replace(/\s+/g, ' ')) ||
      /\.grid\{[^}]*overflow-x:\s*auto[^}]*display:\s*block/.test(CSS.replace(/\s+/g, ' ')),
    '.grid must become its own scroll box (display:block + overflow-x:auto) inside the mobile media\n' +
      'query, so a wide table scrolls INSIDE itself no matter how deeply it is nested.'
  );
});

/* ── 2. :has() must not be load-bearing ────────────────────────────────────────────────── */

test('essential mobile behavior does not depend on :has()', () => {
  assert.ok(
    !/:has\(/.test(CSS),
    'app.css uses :has(). Essential overflow behavior must not depend on it — a browser that rejects\n' +
      ':has() would lose the rule. If :has() is ever reintroduced as progressive enhancement, it must\n' +
      'sit ALONE in its own rule (see the next test) and nothing essential may rely on it.'
  );
});

test('no :has() selector shares a rule with a universally supported selector', () => {
  // CSS error-recovery drops the WHOLE selector list if any selector in it is unparseable.
  const bad = CSS.split(/\r?\n/)
    .map((line, i) => ({ n: i + 1, line: line.trim() }))
    .filter(({ line }) => line.includes(':has(') && line.includes(',') && line.includes('{'));

  assert.deepEqual(
    bad.map((b) => `app.css:${b.n}  ${b.line}`), [],
    'A :has() selector is sharing a comma-separated selector list. A browser that cannot parse :has()\n' +
      'discards the ENTIRE rule, silently taking the other selectors with it. Give :has() its own rule.'
  );
});

test('.folder details keeps its scroll behavior in a :has()-free rule', () => {
  const flat = CSS.replace(/\s+/g, ' ');
  const rule = /\.folder details\{[^}]*overflow-x:\s*auto/.test(flat);
  assert.ok(rule, '.folder details must retain overflow-x:auto in a rule that does not involve :has().');
});

/* ── 3. Nav markup / JS contract ───────────────────────────────────────────────────────── */

test('the nav toggle and the nav it controls agree on ids and ARIA', () => {
  assert.ok(/id="nav-toggle"/.test(RENDER), 'render.php must emit the toggle with id="nav-toggle"');
  assert.ok(/id="topnav"/.test(RENDER), 'render.php must emit the nav with id="topnav"');
  assert.ok(/aria-controls="topnav"/.test(RENDER), 'the toggle must point aria-controls at the nav id');
  assert.ok(/type="button"/.test(RENDER), 'the toggle must be type="button" so it never submits a form');
  assert.ok(/aria-expanded="false"/.test(RENDER), 'the toggle must start collapsed (aria-expanded="false")');
  assert.ok(/aria-label="[^"]+"/.test(RENDER), 'the toggle must carry a meaningful aria-label');

  // The JS must address exactly those ids, or the toggle is inert.
  assert.ok(/getElementById\(['"]nav-toggle['"]\)/.test(JS), 'app.js must look up #nav-toggle');
  assert.ok(/getElementById\(['"]topnav['"]\)/.test(JS), 'app.js must look up #topnav');
});

test('the nav script is null-safe, keyboard-operable, and resets on resize to desktop', () => {
  assert.ok(/if \(navToggle && topnav\)/.test(JS), 'the nav block must no-op when the header is absent');
  assert.ok(/['"]Escape['"]/.test(JS), 'Escape must close the menu');
  assert.ok(/aria-expanded/.test(JS), 'the script must keep aria-expanded accurate');
  assert.ok(/matchMedia/.test(JS), 'the script must reset the open state when the viewport returns to desktop');
});

test('the mobile nav introduces no unsafe DOM sink and no inline handler', () => {
  assert.ok(NAV_BLOCK.length > 0, 'could not locate the nav block in app.js — update the slice markers');

  for (const sink of ['innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function']) {
    assert.ok(
      !NAV_BLOCK.includes(sink),
      `the mobile-nav code must not use ${sink} (CLAUDE.md: build DOM with textContent/createElement)`
    );
  }
  // No server data reaches this code at all — it only flips a class and two ARIA attributes.
  assert.ok(
    !/\son(click|error|load|mouseover)\s*=/i.test(
      RENDER.slice(Math.max(0, RENDER.indexOf('nav-toggle') - 200), RENDER.indexOf('</nav>'))
    ),
    'the nav markup must not carry inline event handlers'
  );
});

test('the Users nav link stays server-side admin-gated', () => {
  // The hamburger only toggles CSS on a server-rendered nav — it must never surface a link that the
  // server withheld. This pins the gate itself.
  assert.ok(
    /\$u\['role'\]\s*\?\?\s*''\)\s*===\s*'admin'[\s\S]{0,120}users\.php/.test(RENDER),
    'the Users link in the topnav must remain inside a server-side admin role check'
  );
});

/* ── 4. Style preview parity ───────────────────────────────────────────────────────────── */

test('_style-preview.html mirrors the real header, so its nav is reachable on mobile', () => {
  assert.ok(
    /id="nav-toggle"/.test(PREVIEW) && /id="topnav"/.test(PREVIEW),
    '_style-preview.html loads the same app.css, so at <=780px its .topnav is display:none. Without a\n' +
      'matching #nav-toggle and #topnav the preview has no way to open the menu — and it stops\n' +
      'representing the real header it exists to preview.'
  );
  assert.ok(/assets\/js\/app\.js/.test(PREVIEW), 'the preview must load app.js for the toggle to work');
});

/* ── 5. Cache-buster ───────────────────────────────────────────────────────────────────── */

test('MP_ASSET_VER was bumped for this css/js change', () => {
  const m = RENDER.match(/define\('MP_ASSET_VER',\s*'([^']+)'\)/);
  assert.ok(m, 'MP_ASSET_VER must be defined in render.php');
  assert.notEqual(
    m[1], '20260706c',
    'MP_ASSET_VER still holds the value that shipped before this css/js change. Browsers would serve\n' +
      'the STALE cached app.css/app.js and the mobile nav would appear broken in production.'
  );
});
