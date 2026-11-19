/**
 * Milepost satisfies the live shared-Westy layout contract under its real CSP.
 *
 *   node portal/tests/westy_layout_contract_test.mjs
 *
 * Set MP_REQUIRE_WESTY_LAYOUT=1 in CI/release validation so an unreachable or
 * CSP-blocked shared asset is a failure rather than a developer-offline skip.
 */
import { createRequire } from 'node:module';
import { mkdir, readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const require = createRequire(import.meta.url);
let chromium;
try {
  ({ chromium } = require('playwright'));
} catch (error) {
  if (process.env.MP_REQUIRE_PLAYWRIGHT === '1' || process.env.MP_REQUIRE_WESTY_LAYOUT === '1') throw error;
  console.log('SKIP  Playwright is not installed; set MP_REQUIRE_WESTY_LAYOUT=1 to make that a failure.');
  process.exit(0);
}

const PORTAL = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const LAYOUT_ORIGIN = 'https://westy.8westit.com';
const LAYOUT = `${LAYOUT_ORIGIN}/v1/westy-layout.js`;
const REQUIRED = process.env.MP_REQUIRE_WESTY_LAYOUT === '1';
const SCREENSHOT_DIR = process.env.MP_WESTY_SCREENSHOT_DIR || '';

const bootstrap = await readFile(path.join(PORTAL, 'lib', 'bootstrap.php'), 'utf8');
const cspMatch = bootstrap.match(/header\("Content-Security-Policy: ([^"]+)"\);/);
if (!cspMatch) throw new Error('Milepost CSP header is not statically readable');
const CSP = cspMatch[1];

const results = [];
const check = (name, pass, detail = '') => {
  results.push(pass);
  console.log(`${pass ? 'PASS' : 'FAIL'}  ${name}${detail ? ` — ${detail}` : ''}`);
};

/* This is Milepost's real Westy structure and local app CSS. The inline event
   wiring models assets/js/westy.js without invoking chat or apply endpoints. */
const PAGE = `<!doctype html><html><head><meta charset="utf-8"><title>Milepost Westy contract</title>
<link rel="stylesheet" href="/assets/w365/w365.css"><link rel="stylesheet" href="/assets/css/app.css"></head><body>
<main><h1>Milepost</h1><p>Shared Westy layout integration fixture.</p></main>
<div id="westy-root" data-csrf="t" data-uid="1">
  <button type="button" id="westy-bubble" aria-expanded="false" aria-controls="westy-panel"
          aria-label="Ask Westy — Milepost helper"><img src="/assets/img/westy-avatar.png" alt="Westy" width="56" height="56"></button>
  <section id="westy-panel" hidden aria-label="Chat with Westy">
    <header class="westy-head">
      <img class="westy-head-avatar" src="/assets/img/westy-avatar.png" alt="" width="28" height="28">
      <b>Westy</b><span class="westy-sub">Milepost helper · advises, never acts</span>
      <button type="button" id="westy-close" aria-label="Close chat">&times;</button>
    </header>
    <div class="westy-log" id="westy-log"></div>
    <form id="westy-form"><textarea id="westy-input" rows="1"></textarea><button id="westy-send" type="submit">Send</button></form>
  </section>
</div>
<script>
  document.getElementById('westy-bubble').addEventListener('click', function () {
    var p = document.getElementById('westy-panel'); p.hidden = !p.hidden; });
  document.getElementById('westy-close').addEventListener('click', function () {
    document.getElementById('westy-panel').hidden = true; });
</script>
<script src="${LAYOUT}" defer></script></body></html>`;

const MIME = { '.css': 'text/css', '.js': 'text/javascript', '.png': 'image/png' };

async function fixturePage(browser, viewport) {
  const context = await browser.newContext({ viewport });
  const page = await context.newPage();
  const pageErrors = [];
  const consoleErrors = [];
  const failedRequests = [];
  const sharedResponses = new Map();

  page.on('pageerror', (error) => pageErrors.push(error.message));
  page.on('console', (message) => {
    if (message.type() === 'error') consoleErrors.push(message.text());
  });
  page.on('requestfailed', (request) => failedRequests.push(`${request.url()}: ${request.failure()?.errorText || 'failed'}`));
  page.on('response', (response) => {
    if (response.url().startsWith(`${LAYOUT_ORIGIN}/v1/`)) sharedResponses.set(response.url(), response.status());
  });

  await page.route('**/*', async (route) => {
    const url = new URL(route.request().url());
    if (url.hostname === 'westy.8westit.com') return route.continue();
    if (url.pathname === '/') {
      return route.fulfill({
        contentType: 'text/html',
        headers: { 'Content-Security-Policy': CSP },
        body: PAGE,
      });
    }
    try {
      const file = path.join(PORTAL, 'public', url.pathname);
      return route.fulfill({ contentType: MIME[path.extname(file)] || 'application/octet-stream', body: await readFile(file) });
    } catch {
      return route.fulfill({ status: 404, body: '' });
    }
  });

  await page.goto('http://milepost.test/');
  const loaded = await page.waitForFunction(() => window.__westyLayoutLoaded === true, null, { timeout: 8000 })
    .then(() => true, () => false);
  return { context, page, loaded, pageErrors, consoleErrors, failedRequests, sharedResponses };
}

async function drag(page, selector, dx, dy) {
  const start = await page.locator(selector).boundingBox();
  if (!start) throw new Error(`${selector} has no box`);
  const x = start.x + start.width / 2;
  const y = start.y + start.height / 2;
  await page.mouse.move(x, y);
  await page.mouse.down();
  await page.mouse.move(x + dx, y + dy, { steps: 8 });
  await page.mouse.up();
  return start;
}

const browser = await chromium.launch();
const desktop = await fixturePage(browser, { width: 1280, height: 900 });
if (!desktop.loaded) {
  const detail = [...desktop.failedRequests, ...desktop.consoleErrors].join(' | ') || 'layout did not initialize';
  if (!REQUIRED) {
    console.log(`SKIP  shared layout unavailable outside required validation — ${detail}`);
    await browser.close();
    process.exit(0);
  }
  check('the shared layout file loaded under Milepost CSP', false, detail);
} else {
  const { page } = desktop;
  check('page identity is Milepost', (await page.title()) === 'Milepost Westy contract' && (await page.locator('h1').textContent()) === 'Milepost');
  check('the shared layout file loaded under Milepost CSP', true);
  check('running Westy version is stamped', /^\d+\.\d+\.\d+$/.test(await page.locator('#westy-root').getAttribute('data-westy-version') || ''));
  check('shared script returned HTTP 200', desktop.sharedResponses.get(LAYOUT) === 200);
  const sharedCss = await page.locator(`link[href="${LAYOUT_ORIGIN}/v1/westy-layout.css"]`).count();
  check('the matching shared stylesheet was injected', sharedCss === 1);
  check('shared stylesheet returned HTTP 200', desktop.sharedResponses.get(`${LAYOUT_ORIGIN}/v1/westy-layout.css`) === 200);

  const b0 = await page.locator('#westy-bubble').boundingBox();
  await drag(page, '#westy-bubble', -420, -300);
  const b1 = await page.locator('#westy-bubble').boundingBox();
  check('Westy drags in Milepost', !!b0 && !!b1 && Math.abs(b1.x - (b0.x - 420)) < 12 && Math.abs(b1.y - (b0.y - 300)) < 12,
    b0 && b1 ? `${Math.round(b0.x)},${Math.round(b0.y)} → ${Math.round(b1.x)},${Math.round(b1.y)}` : 'missing box');
  const saved = await page.evaluate(() => JSON.parse(localStorage.getItem('8west.westy.layout.v1') || 'null'));
  check('drag position is remembered in shared local storage', Number.isFinite(saved?.left) && Number.isFinite(saved?.top));

  await page.reload();
  await page.waitForFunction(() => window.__westyLayoutLoaded === true);
  const restored = await page.locator('#westy-bubble').boundingBox();
  check('saved position survives navigation', !!b1 && !!restored && Math.abs(restored.x - b1.x) < 3 && Math.abs(restored.y - b1.y) < 3);

  await page.click('#westy-bubble');
  const panel0 = await page.locator('#westy-panel').boundingBox();
  const viewport = page.viewportSize();
  check('panel opens fully on screen', !!panel0 && panel0.x >= -1 && panel0.y >= -1
    && panel0.x + panel0.width <= viewport.width + 1 && panel0.y + panel0.height <= viewport.height + 1);
  const flip = await page.locator('#westy-root').getAttribute('data-westy-flip');
  const side = await page.locator('#westy-root').getAttribute('data-westy-side');
  const grip = await page.locator('.westy-resize').boundingBox();
  check('resize grip is present and styled', !!grip && Math.round(grip.width) === 16 && Math.round(grip.height) === 16);
  await drag(page, '.westy-resize', side === 'right' ? -70 : 70, flip === 'up' ? -50 : 50);
  const panel1 = await page.locator('#westy-panel').boundingBox();
  check('panel resizes from its free corner', !!panel0 && !!panel1 && panel1.width > panel0.width + 45 && panel1.height > panel0.height + 30,
    panel0 && panel1 ? `${Math.round(panel0.width)}x${Math.round(panel0.height)} → ${Math.round(panel1.width)}x${Math.round(panel1.height)}` : 'missing box');
  await page.click('#westy-close');
  check('existing close behavior still works', await page.locator('#westy-panel').isHidden());

  if (SCREENSHOT_DIR) {
    await mkdir(SCREENSHOT_DIR, { recursive: true });
    await page.click('#westy-bubble');
    await page.screenshot({ path: path.join(SCREENSHOT_DIR, 'westy-desktop.png') });
  }
}

const mobile = await fixturePage(browser, { width: 390, height: 844 });
if (mobile.loaded) {
  const { page } = mobile;
  await page.click('#westy-bubble');
  const bubble = await page.locator('#westy-bubble').boundingBox();
  const panel = await page.locator('#westy-panel').boundingBox();
  const gripDisplay = await page.locator('.westy-resize').evaluate((element) => getComputedStyle(element).display);
  const rightInset = bubble ? 390 - (bubble.x + bubble.width) : null;
  const bottomInset = bubble ? 844 - (bubble.y + bubble.height) : null;
  check('mobile keeps Westy at the safe bottom-right inset', !!bubble && Math.abs(rightInset - 16) < 3 && bottomInset >= 16 && bottomInset <= 24,
    bubble ? `${Math.round(bubble.x)},${Math.round(bubble.y)} ${Math.round(bubble.width)}x${Math.round(bubble.height)}` : 'missing box');
  check('mobile uses an on-screen near-full-sheet panel', !!panel && panel.x >= 15 && panel.y >= 8 && panel.width >= 356 && panel.height >= 720
    && panel.x + panel.width <= 375 && panel.y + panel.height <= 829);
  check('mobile disables the desktop resize grip', gripDisplay === 'none');
  if (SCREENSHOT_DIR) {
    await mkdir(SCREENSHOT_DIR, { recursive: true });
    await page.screenshot({ path: path.join(SCREENSHOT_DIR, 'westy-mobile.png') });
  }
} else {
  check('shared layout also loads on mobile', !REQUIRED, mobile.failedRequests.join(' | '));
}

check('no browser page errors', desktop.pageErrors.length === 0 && mobile.pageErrors.length === 0,
  [...desktop.pageErrors, ...mobile.pageErrors].join(' | '));
check('no CSP or console errors', desktop.consoleErrors.length === 0 && mobile.consoleErrors.length === 0,
  [...desktop.consoleErrors, ...mobile.consoleErrors].join(' | '));
check('no required browser requests failed', desktop.failedRequests.length === 0 && mobile.failedRequests.length === 0,
  [...desktop.failedRequests, ...mobile.failedRequests].join(' | '));

await desktop.context.close();
await mobile.context.close();
await browser.close();

const failed = results.filter((result) => !result).length;
console.log(`\n${results.length - failed}/${results.length} passed`);
process.exit(failed ? 1 : 0);
