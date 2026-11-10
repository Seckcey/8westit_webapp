/**
 * The review tables in a real browser: a wide table scrolls inside its own frame and never widens the page.
 *
 * automation_review.php, script_audit.php and automation_closeout.php keep names, rule keys and scopes in
 * whole words (a key such as svc_running:Spooler is never cut in two). The price is that one very long
 * word widens its column. This test proves what happens then: the table gets wider than its frame, the
 * frame scrolls sideways, and neither the card nor the page grows.
 *
 * It lays out the REAL app.css, experience.css and review-tables.css around markup that uses the same
 * classes as the three pages, and first checks in the pages' source that they still use those classes,
 * so the markup here cannot drift away from them unnoticed. No server, no database. Names are made up.
 *
 * Run: NODE_PATH=<dir>/node_modules node portal/tests/review_tables_fit_browser_test.mjs
 */
import assert from 'node:assert/strict';
import { mkdtemp, readFile, writeFile, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const portal = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const root = await mkdtemp(path.join(os.tmpdir(), 'mp-review-fit-browser-'));
const LONG_WORD = 'Reinstallthelineofbusinessprintqueuemonitoringagentandrestartspooler';
let browser;
let checks = 0;

// The classes this test's markup stands on, as the three pages write them.
const uses = {
  'automation_review.php': ['<div class="review-table-wrap" tabindex="0" role="region"', '<table class="grid mini review-table">',
    '<td class="review-col-name"><b>', 'class="muted small review-col-text"', '<td class="review-col-state"><span class="tag ', '<tr class="review-flags-row"><td colspan="9">'],
  'script_audit.php': ['<div class="review-table-wrap" tabindex="0" role="region"', '<table class="grid mini review-table">', '<td class="review-col-name"><b>', 'class="review-col-signals"'],
  'automation_closeout.php': ['<div class="review-table-wrap" tabindex="0" role="region"', '<table class="grid mini review-table">', '<td class="review-col-name"><b>'],
};
for (const [file, needles] of Object.entries(uses)) {
  const source = (await readFile(path.join(portal, 'public', file), 'utf8')).replace(/\r\n/g, '\n');
  for (const needle of needles) { assert.ok(source.includes(needle), `${file} still writes ${needle}`); checks += 1; }
}

const row = (name, key) => `<tr class="has-flags">
  <td class="review-col-name"><b>${name}</b></td>
  <td class="muted small review-col-text">contains “<span data-key>${key}</span>”</td>
  <td class="muted small">warning</td>
  <td class="muted small review-col-text">${name}</td>
  <td class="muted small review-col-text">Client #20</td>
  <td class="muted small">60 min</td>
  <td class="muted small">3</td>
  <td><span class="tag">Off</span></td>
  <td class="review-col-state"><span class="tag tag-st-acked">On · runs only once approved</span></td>
</tr>
<tr class="review-flags-row"><td colspan="9"><div><span class="tag tag-st-acked">Review</span> Global scope — applies to all computers; requires explicit review.</div></td></tr>`;

function documentFor(column) {
  const base = pathToFileURL(path.join(portal, 'public') + path.sep).href;
  return `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<base href="${base}">
<link rel="stylesheet" href="assets/css/app.css">
<link rel="stylesheet" href="assets/css/experience.css">
<link rel="stylesheet" href="assets/css/review-tables.css">
<style>html,body{margin:0}main.container{width:auto;max-width:none;margin:0;padding:0}#card{box-sizing:border-box;width:${column}px;max-width:100%}</style>
</head><body class="experience-shell"><main class="container"><section class="card" id="card">
<div class="review-table-wrap" tabindex="0" role="region" aria-label="Alert-triggered fixes review matrix">
<table class="grid mini review-table">
<thead><tr><th class="review-col-name">Name</th><th class="review-col-text">When</th><th>Severity</th><th class="review-col-text">Script</th><th class="review-col-text">Applies&nbsp;to</th><th>Cooldown</th><th>Max/day</th><th>Its own switch</th><th>Can it run?</th></tr></thead>
<tbody>
${row('Restart Print Spooler when it stops', 'svc_running:Spooler')}
${row(LONG_WORD, 'svc_running:Spooler')}
</tbody></table></div></section></main></body></html>`;
}

try {
  browser = await chromium.launch({ headless: true });
  for (const [width, column] of [[1440, 1070], [1280, 924], [390, 326]]) {
    const context = await browser.newContext({ viewport: { width, height: 900 }, javaScriptEnabled: false, deviceScaleFactor: 1 });
    const page = await context.newPage();
    const file = path.join(root, `review-${width}.html`);
    await writeFile(file, documentFor(column));
    await page.goto(pathToFileURL(file).href, { waitUntil: 'load' });
    const m = await page.evaluate(() => {
      const card = document.getElementById('card'), wrap = card.querySelector('.review-table-wrap'), table = wrap.querySelector('table');
      const cr = card.getBoundingClientRect(), wr = wrap.getBoundingClientRect();
      return {
        overflowX: getComputedStyle(wrap).overflowX, cardRight: Math.round(cr.right), wrapRight: Math.round(wr.right), cardWidth: Math.round(cr.width),
        frameHas: wrap.clientWidth, tableNeeds: wrap.scrollWidth, tableWidth: Math.round(table.getBoundingClientRect().width),
        pageWide: document.documentElement.scrollWidth, window: window.innerWidth,
        keyLines: Array.from(document.querySelectorAll('[data-key]')).map((k) => k.getClientRects().length),
        longWordLines: document.querySelectorAll('.review-col-name b')[1].getClientRects().length,
      };
    });
    const where = `${width}px window (card ${column}px)`;
    console.log(`  ${where}: the table needs ${m.tableNeeds}px, its frame has ${m.frameHas}px, the page is ${m.pageWide}px wide`);
    assert.equal(m.overflowX, 'auto', `${where}: the frame scrolls sideways when it has to`);
    assert.ok(m.tableNeeds > m.frameHas, `${where}: a ${LONG_WORD.length}-letter word makes the table wider than its frame (this is the case under test)`);
    assert.ok(m.wrapRight <= m.cardRight, `${where}: the frame ends at ${m.wrapRight}px, inside its card (${m.cardRight}px)`);
    assert.ok(m.cardWidth <= column, `${where}: the card stays ${column}px wide; the table did not stretch it to ${m.cardWidth}px`);
    assert.ok(m.pageWide <= m.window, `${where}: the page is ${m.pageWide}px wide in a ${m.window}px window, so it does not scroll sideways`);
    for (const lines of m.keyLines) assert.equal(lines, 1, `${where}: the rule key svc_running:Spooler is on one line, not cut in two`);
    assert.equal(m.longWordLines, 1, `${where}: the long one-word name is whole`);
    checks += 6 + m.keyLines.length;
    await context.close();
  }
  console.log(`Review tables fit: ${checks} checks passed`);
} finally {
  if (browser) await browser.close();
  await rm(root, { recursive: true, force: true });
}
