/**
 * Hermetic visual/interaction contract for the first-endpoint Westy tour.
 *
 * It renders the real vendored Driver.js, the real onboarding-tour.js, the
 * real onboarding CSS, and stable anchors shaped like the production pages.
 * No database, application config, provider, or production endpoint is used.
 *
 * Local run (Codex desktop runtime example):
 *   set NODE_PATH=<path-to-node_modules>
 *   set MP_REQUIRE_PLAYWRIGHT=1
 *   node portal/tests/onboarding_tour_browser_test.mjs
 */
import { createRequire } from 'node:module';
import { mkdir, readFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
let chromium;
try {
  ({ chromium } = require('playwright'));
} catch (error) {
  if (process.env.MP_REQUIRE_PLAYWRIGHT === '1') throw error;
  console.log('SKIP  Playwright is not installed; set MP_REQUIRE_PLAYWRIGHT=1 to make that a failure.');
  process.exit(0);
}

const PORTAL = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'public');
const SCREENSHOTS = process.env.MP_ONBOARDING_SCREENSHOT_DIR
  ? path.resolve(process.env.MP_ONBOARDING_SCREENSHOT_DIR)
  : path.join(os.tmpdir(), 'milepost-onboarding-tour');
await mkdir(SCREENSHOTS, { recursive: true });

const mime = {
  '.css': 'text/css; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.png': 'image/png',
  '.txt': 'text/plain; charset=utf-8'
};

const fixture = (missing = false, dark = false, scenario = 'clients') => {
  let page = 'clients';
  let scene = 'add_client';
  let clientCreated = '0';
  let deploymentCreated = '0';
  let setupStep = '';
  let content = `<div class="page-head"><div><p class="eyebrow">First endpoint setup</p><h1>Add your first client</h1>
  <p>Clients keep every computer and policy inside the correct workspace.</p></div></div>
  <section class="card" data-mp-tour="clients-card">
    <form><div class="form-grid">
      ${missing ? '' : '<label data-mp-tour="clients-name">Client name<input name="name" value=""></label>'}
      <label>Notes<input name="notes" value=""></label>
    </div><button class="btn" type="button" data-mp-tour="clients-submit">Add client</button></form>
  </section>`;

  if (scenario === 'onboarding-client') {
    page = 'onboarding';
    scene = 'add_client';
    clientCreated = '1';
    content = `<div class="page-head"><div><p class="eyebrow">First endpoint setup</p><h1>Set up Acme in Milepost</h1></div></div>
      <section class="card" data-mp-tour="onboarding-overview"><p>Your client is ready. Create its deployment next.</p></section>
      <a class="btn" href="#deploy" data-mp-tour="onboarding-navigate">Create deployment</a>`;
  } else if (scenario === 'deploy-client-step') {
    page = 'deploy';
    scene = 'create_deployment';
    clientCreated = '1';
    setupStep = '1';
    content = `<section class="card"><div data-mp-tour="deploy-client"><label>Client<select><option>Acme</option></select></label></div>
      <button class="btn" type="button" data-mp-tour="deploy-continue">Continue</button></section>`;
  } else if (scenario === 'deploy-system-step') {
    page = 'deploy';
    scene = 'create_deployment';
    clientCreated = '1';
    setupStep = '2';
    content = `<section class="card"><fieldset data-mp-tour="deploy-system"><legend>System</legend><label><input type="radio" checked> Windows</label></fieldset>
      <details data-mp-tour="deploy-options"><summary>Optional setup details</summary><p>Location</p></details>
      <button class="btn" type="button" data-mp-tour="deploy-submit">Create setup link</button></section>`;
  } else if (scenario === 'deploy-resume') {
    page = 'deploy';
    scene = 'create_deployment';
    clientCreated = '1';
    deploymentCreated = '1';
    content = `<div class="page-head"><div><p class="eyebrow">First endpoint setup</p><h1>Add computers</h1></div></div>
      <section class="card" data-mp-tour="deploy-client"><label>Client<select><option>Acme</option></select></label></section>
      <section class="card" data-mp-tour="deploy-options"><p>Deployment options</p></section>
      <button class="btn" type="button" data-mp-tour="deploy-submit">Generate deployment</button>
      <section class="card" data-mp-tour="deploy-existing"><h2>Your download links</h2><p>Windows link for Acme</p></section>
      <a class="btn" href="#onboarding" data-mp-tour="deploy-navigate">Return to setup</a>`;
  }

  return `<!doctype html>
<html lang="en"${dark ? ' data-theme="dark"' : ''}><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Clients - Milepost</title>
<link rel="stylesheet" href="/assets/w365/w365.css">
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="stylesheet" href="/assets/vendor/driver/driver.css">
<link rel="stylesheet" href="/assets/css/onboarding-tour.css">
</head><body>
<header class="topbar">
  <a class="brand" href="#"><span class="brand-mark">MP</span><span>Milepost</span></a>
  <nav class="topnav"><a href="#">Dashboard</a><a href="#">Clients</a><a href="#">Add Computers</a></nav>
</header>
<main class="container">
  ${content}
  <p><button type="button" class="btn-ghost" data-mp-tour-replay>Replay guide</button></p>
</main>
<div id="westy-root"><button id="westy-bubble" type="button">Westy</button></div>
<div id="mp-westy-onboarding"
 data-page="${page}" data-autostart="1" data-status="active" data-scene="${scene}"
 data-state-url="/onboarding_state.php" data-csrf="fixture-token"
 data-client-created="${clientCreated}" data-deployment-created="${deploymentCreated}" data-agent-seen="0"
 data-new-ready="0" data-mac-enabled="1" data-setup-step="${setupStep}"></div>
<script src="/assets/vendor/driver/driver.js.iife.js"></script>
<script src="/assets/js/onboarding-tour.js"></script>
</body></html>`;
};

const checks = [];
function check(name, pass, detail = '') {
  checks.push(Boolean(pass));
  console.log(`${pass ? 'PASS' : 'FAIL'}  ${name}${detail ? ` - ${detail}` : ''}`);
}

const browser = await chromium.launch({ headless: true });
const browserErrors = [];
const writes = [];
const businessRequests = [];
let businessSubmits = 0;
let businessClicks = 0;

async function newPage(viewport, reducedMotion = 'no-preference') {
  const context = await browser.newContext({ viewport, reducedMotion });
  const page = await context.newPage();
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (request.method() !== 'GET' && url.pathname !== '/onboarding_state.php') {
      businessRequests.push(`${request.method()} ${url.pathname}`);
    }
  });
  page.on('pageerror', (error) => browserErrors.push(error.message));
  page.on('console', (message) => {
    if (message.type() === 'error') browserErrors.push(message.text());
  });
  await page.route('**/*', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.pathname === '/') {
      return route.fulfill({ contentType: 'text/html; charset=utf-8',
        body: fixture(url.searchParams.has('missing'), url.searchParams.has('dark'), url.searchParams.get('scenario') || 'clients') });
    }
    if (url.pathname === '/onboarding_state.php') {
      if (request.method() === 'POST') writes.push(new URLSearchParams(request.postData() || ''));
      return route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ ok: true, eligible: true, complete: false, persisted: true,
          status: 'active', last_scene: 'add_client', version: 1,
          client_created: false, deployment_created: false, agent_seen: false })
      });
    }
    const relative = decodeURIComponent(url.pathname).replace(/^\/+/, '');
    const file = path.resolve(PORTAL, relative);
    if (!file.startsWith(PORTAL + path.sep)) return route.fulfill({ status: 404, body: '' });
    try {
      return route.fulfill({ contentType: mime[path.extname(file)] || 'application/octet-stream', body: await readFile(file) });
    } catch {
      return route.fulfill({ status: 404, body: '' });
    }
  });
  await page.addInitScript(() => {
    window.__mpBusinessSubmits = 0;
    window.__mpBusinessClicks = 0;
    document.addEventListener('submit', (event) => {
      if (!event.target?.closest?.('#mp-westy-onboarding')) window.__mpBusinessSubmits += 1;
    }, true);
    document.addEventListener('click', (event) => {
      if (event.target?.closest?.('[data-mp-tour="clients-submit"],[data-mp-tour="deploy-submit"]')) {
        window.__mpBusinessClicks += 1;
      }
    }, true);
  });
  return { context, page };
}

try {
  const desktop = await newPage({ width: 1440, height: 900 });
  await desktop.page.goto('http://milepost.test/');
  const popover = desktop.page.locator('.driver-popover.mp-westy-tour-popover');
  await popover.waitFor({ state: 'visible' });
  await desktop.page.waitForTimeout(500);

  check('the real tour auto-opens', await popover.isVisible());
  check('the first real client field is spotlighted',
    await desktop.page.locator('[data-mp-tour="clients-name"].driver-active-element').count() === 1);
  check('Westy is visible above the card', await popover.locator('.mp-westy-tour-image').isVisible());
  check('the separate chat bubble is hidden during the tour',
    await desktop.page.locator('#westy-root').evaluate((el) => Number.parseFloat(getComputedStyle(el).opacity) === 0));
  check('keyboard focus begins inside the tutorial dialog',
    await desktop.page.evaluate(() => document.querySelector('.driver-popover')?.contains(document.activeElement) === true));
  const focusStayedInside = await desktop.page.evaluate(() => {
    const dialog = document.querySelector('.driver-popover');
    if (!dialog) return false;
    for (let index = 0; index < 12; index += 1) {
      document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', keyCode: 9, bubbles: true }));
      if (!dialog.contains(document.activeElement)) return false;
    }
    return true;
  });
  check('Tab focus stays inside the tutorial while it is open', focusStayedInside);

  const geometry = await desktop.page.evaluate(() => {
    const target = document.querySelector('[data-mp-tour="clients-name"]');
    const stage = document.querySelector('.driver-overlay path');
    const targetBox = target?.getBoundingClientRect();
    const popoverBox = document.querySelector('.driver-popover')?.getBoundingClientRect();
    return { targetWidth: targetBox?.width || 0, targetHeight: targetBox?.height || 0,
      stage: Boolean(stage), popoverWidth: popoverBox?.width || 0 };
  });
  check('spotlight geometry resolves around a visible target',
    geometry.stage && geometry.targetWidth > 100 && geometry.targetHeight > 20,
    `${Math.round(geometry.targetWidth)}x${Math.round(geometry.targetHeight)}`);
  check('desktop card stays within the approved compact width', geometry.popoverWidth <= 421,
    `${Math.round(geometry.popoverWidth)}px`);

  await desktop.page.screenshot({ path: path.join(SCREENSHOTS, 'westy-onboarding-desktop.png'), fullPage: true });
  await popover.locator('.driver-popover-next-btn').click();
  await desktop.page.waitForFunction(() => {
    const card = document.querySelector('.driver-popover.mp-westy-tour-popover');
    return card && getComputedStyle(card).display !== 'none'
      && card.querySelector('.driver-popover-title')?.textContent?.includes('Add the client');
  });
  await desktop.page.waitForTimeout(450);
  check('Next advances to the submit explanation',
    (await popover.locator('.driver-popover-title').textContent())?.includes('Add the client'));
  await desktop.page.keyboard.press('Escape');
  await popover.waitFor({ state: 'hidden' });
  await desktop.page.waitForFunction(() => !window.MilepostOnboardingTour?.isActive());
  check('Escape closes the guide and restores the page', !(await popover.isVisible()));
  await desktop.page.locator('[data-mp-tour-replay]').click();
  await popover.waitFor({ state: 'visible' });
  check('the replay control restarts the guide', await popover.isVisible());
  await popover.locator('.driver-popover-next-btn').click();
  await desktop.page.waitForTimeout(450);
  await popover.locator('.driver-popover-next-btn').click();
  await popover.waitFor({ state: 'hidden' });
  for (let i = 0; i < 40 && !writes.some((body) => body.get('status') === 'active'
    && body.get('scene') === 'create_deployment'); i += 1) {
    await desktop.page.waitForTimeout(25);
  }
  check('Finish closes the chapter without pretending setup is complete',
    writes.some((body) => body.get('status') === 'active' && body.get('scene') === 'create_deployment')
      && !writes.some((body) => body.get('status') === 'completed'));
  await desktop.page.locator('[data-mp-tour-replay]').click();
  await popover.waitFor({ state: 'visible' });
  await popover.locator('.mp-westy-tour-pause').click();
  await popover.waitFor({ state: 'hidden' });
  for (let i = 0; i < 40 && !writes.some((body) => body.get('status') === 'paused'); i += 1) {
    await desktop.page.waitForTimeout(25);
  }
  check('Pause records only tutorial presentation state',
    writes.some((body) => body.get('status') === 'paused'),
    writes.map((body) => body.get('status')).join(','));
  const desktopActions = await desktop.page.evaluate(() => ({
    submits: window.__mpBusinessSubmits,
    clicks: window.__mpBusinessClicks
  }));
  businessSubmits += desktopActions.submits;
  businessClicks += desktopActions.clicks;
  await desktop.context.close();

  const missing = await newPage({ width: 1280, height: 800 });
  await missing.page.goto('http://milepost.test/?missing=1');
  const recovery = missing.page.locator('.driver-popover[data-recovery="1"]');
  await recovery.waitFor({ state: 'visible' });
  check('a missing selector becomes a centered recovery card',
    (await recovery.locator('.driver-popover-title').textContent())?.includes('not available'));
  check('the missing-selector fallback never blocks the whole page with a fake target',
    await missing.page.locator('[data-mp-tour].driver-active-element').count() === 0
      && await missing.page.locator('#driver-dummy-element.driver-active-element').count() === 1);
  await missing.context.close();

  const clientDone = await newPage({ width: 1280, height: 800 });
  const clientDoneWrites = writes.length;
  await clientDone.page.goto('http://milepost.test/?scenario=onboarding-client');
  const clientDonePopover = clientDone.page.locator('.driver-popover.mp-westy-tour-popover');
  await clientDonePopover.waitFor({ state: 'visible' });
  check('a saved client advances Westy to deployment-specific guidance',
    (await clientDonePopover.locator('.driver-popover-title').textContent())?.includes('Continue with the deployment'));
  await clientDonePopover.locator('.driver-popover-next-btn').click();
  await clientDonePopover.waitFor({ state: 'hidden' });
  for (let i = 0; i < 40 && writes.length === clientDoneWrites; i += 1) await clientDone.page.waitForTimeout(25);
  check('finishing that chapter saves the deployment scene, not the client scene',
    writes.slice(clientDoneWrites).some((body) => body.get('status') === 'active' && body.get('scene') === 'create_deployment'));
  await clientDone.context.close();

  const deploymentDone = await newPage({ width: 1280, height: 800 });
  await deploymentDone.page.goto('http://milepost.test/?scenario=deploy-resume');
  const deploymentDonePopover = deploymentDone.page.locator('.driver-popover.mp-westy-tour-popover');
  await deploymentDonePopover.waitFor({ state: 'visible' });
  check('an existing deployment wins over stale presentation state',
    (await deploymentDonePopover.locator('.driver-popover-title').textContent())?.includes('still here')
      && await deploymentDone.page.locator('[data-mp-tour="deploy-existing"].driver-active-element').count() === 1);
  await deploymentDone.context.close();

  const chooseClient = await newPage({ width: 1280, height: 800 });
  await chooseClient.page.goto('http://milepost.test/?scenario=deploy-client-step');
  const chooseClientPopover = chooseClient.page.locator('.driver-popover.mp-westy-tour-popover');
  await chooseClientPopover.waitFor({ state: 'visible' });
  check('guided client step spotlights its visible client selector',
    await chooseClient.page.locator('[data-mp-tour="deploy-client"].driver-active-element').count() === 1);
  await chooseClientPopover.locator('.driver-popover-next-btn').click();
  check('guided client step continues without looking for controls on a later page',
    await chooseClient.page.locator('[data-mp-tour="deploy-continue"].driver-active-element').count() === 1
      && (await chooseClientPopover.locator('.driver-popover-title').textContent())?.includes('system choice'));
  await chooseClient.context.close();

  const chooseSystem = await newPage({ width: 1280, height: 800 });
  await chooseSystem.page.goto('http://milepost.test/?scenario=deploy-system-step');
  const chooseSystemPopover = chooseSystem.page.locator('.driver-popover.mp-westy-tour-popover');
  await chooseSystemPopover.waitFor({ state: 'visible' });
  check('guided system step begins with its system choices, not the previous page selector',
    await chooseSystem.page.locator('[data-mp-tour="deploy-system"].driver-active-element').count() === 1);
  await chooseSystemPopover.locator('.driver-popover-next-btn').click();
  check('optional setup details remain discoverable without submitting or expanding controls',
    await chooseSystem.page.locator('[data-mp-tour="deploy-options"].driver-active-element').count() === 1
      && await chooseSystem.page.locator('[data-mp-tour="deploy-options"][open]').count() === 0);
  await chooseSystem.context.close();

  const dark = await newPage({ width: 1280, height: 800 });
  await dark.page.goto('http://milepost.test/?dark=1');
  const darkPopover = dark.page.locator('.driver-popover.mp-westy-tour-popover');
  await darkPopover.waitFor({ state: 'visible' });
  await dark.page.waitForTimeout(500);
  const darkColors = await darkPopover.evaluate((el) => ({
    background: getComputedStyle(el).backgroundColor,
    color: getComputedStyle(el).color
  }));
  check('the tutorial follows Milepost dark-theme tokens',
    darkColors.background === 'rgb(20, 27, 44)' && darkColors.color === 'rgb(231, 236, 245)',
    `${darkColors.background} / ${darkColors.color}`);
  await dark.page.screenshot({ path: path.join(SCREENSHOTS, 'westy-onboarding-dark.png'), fullPage: true });
  await dark.context.close();

  const mobile = await newPage({ width: 390, height: 844 });
  await mobile.page.goto('http://milepost.test/');
  const mobilePopover = mobile.page.locator('.driver-popover.mp-westy-tour-popover');
  await mobilePopover.waitFor({ state: 'visible' });
  await mobile.page.waitForTimeout(500);
  const mobileBox = await mobilePopover.boundingBox();
  const minButtonHeight = await mobilePopover.locator('button').evaluateAll((buttons) =>
    Math.min(...buttons.map((button) => button.getBoundingClientRect().height)));
  check('phone layout becomes an on-screen bottom sheet', Boolean(mobileBox)
    && mobileBox.x >= 7 && mobileBox.x + mobileBox.width <= 383
    && mobileBox.y + mobileBox.height <= 836,
    mobileBox ? `${Math.round(mobileBox.width)}x${Math.round(mobileBox.height)}` : 'missing');
  check('every phone tutorial action is at least 44px tall', minButtonHeight >= 44, `${Math.round(minButtonHeight)}px`);
  await mobile.page.screenshot({ path: path.join(SCREENSHOTS, 'westy-onboarding-mobile.png'), fullPage: true });
  await mobile.context.close();

  const reduced = await newPage({ width: 1024, height: 768 }, 'reduce');
  await reduced.page.goto('http://milepost.test/');
  await reduced.page.locator('.driver-popover.mp-westy-tour-popover').waitFor({ state: 'visible' });
  check('reduced-motion removes Westy arrival animation',
    await reduced.page.locator('.mp-westy-tour-guide').evaluate((el) => getComputedStyle(el).animationName === 'none'));
  await reduced.context.close();

  check('no page or console errors occurred', browserErrors.length === 0, browserErrors.join('; '));
  check('the browser test writes no business endpoint', writes.every((body) =>
    ['active', 'paused', 'skipped', 'completed'].includes(body.get('status') || '')
    && body.get('csrf') === 'fixture-token'
    && body.get('version') === '1'));
  check('tour actions never click or submit a product control',
    businessRequests.length === 0 && businessSubmits === 0 && businessClicks === 0,
    [...businessRequests, `submits=${businessSubmits}`, `clicks=${businessClicks}`].join(', '));
} finally {
  await browser.close();
}

const failed = checks.filter((pass) => !pass).length;
console.log(`\n${checks.length - failed}/${checks.length} passed`);
console.log(`Screenshots: ${SCREENSHOTS}`);
process.exit(failed ? 1 : 0);
