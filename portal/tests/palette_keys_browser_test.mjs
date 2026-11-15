/**
 * Search's keys (audit D, D10), in a real browser.
 *
 * Loads the REAL portal/public/assets/js/app.js and app.css into a small page that has what the shell
 * gives search: the top bar's search field, rail links, a "Keyboard shortcuts" item and Sign out. The
 * browser asks only http://milepost.test/, answered here: the two assets from disk, palette_data.php from
 * a fixture, every other page a stub that names itself. No PHP, no database, nothing leaves the machine.
 *
 * It proves what reading the source cannot:
 *   - "/" typed in a field is just a character; it opens nothing;
 *   - "g" then "h" does nothing while a modal overlay built from a <div> is open, and goes Home when not;
 *   - the list of keys still closes on Escape, and Tab still moves between its two controls, after a
 *     click on its plain text has taken the focus away from them;
 *   - what a person opens through search is kept under their MSP and their id, and Sign out forgets it
 *     while keeping the browser's choice about single keys.
 *
 * Run: NODE_PATH=<dir>/node_modules MP_REQUIRE_PLAYWRIGHT=1 node portal/tests/palette_keys_browser_test.mjs
 */
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
let chromium;
try { ({ chromium } = require('playwright')); } catch (error) {
  if (process.env.MP_REQUIRE_PLAYWRIGHT === '1' || process.env.GITHUB_ACTIONS === 'true') throw error;
  console.log('SKIP palette keys browser: Playwright is not installed');
  process.exit(0);
}
const portal = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const BASE = 'http://milepost.test/';
const appJs = await readFile(path.join(portal, 'public/assets/js/app.js'), 'utf8');
const appCss = await readFile(path.join(portal, 'public/assets/css/app.css'), 'utf8');

const SHELL = `<!doctype html><html><head><meta charset="utf-8"><title>Computers</title>
<link rel="stylesheet" href="assets/css/app.css"></head><body>
<nav class="topnav" id="topnav" aria-label="Main navigation">
  <a href="index.php"><span class="nav-txt">Home</span></a>
  <a href="work_queue.php"><span class="nav-txt">Needs attention</span></a>
  <a href="clients.php"><span class="nav-txt">Clients &amp; computers</span></a>
  <button type="button" class="nav-keys" data-mp-shortcuts-open aria-haspopup="dialog"><span class="nav-txt">Keyboard shortcuts</span></button>
</nav>
<div class="workspace-bar"><button type="button" class="mp-search" data-mp-palette-open>Find a computer, person or client</button>
  <a class="w365-menu-item" href="logout.php">Sign out</a></div>
<main id="main-content"><h1>All computers</h1><p id="plain">Plain text on the page.</p>
  <label>Filter <input id="filter" type="text"></label>
  <div id="overlay" class="confirm-overlay" role="dialog" aria-modal="true" hidden><p>Restart this computer?</p><button type="button">Cancel</button></div>
</main>
<script src="assets/js/app.js"></script></body></html>`;
const DATA = {
  ok: true,
  pages: [{ label: 'Home', href: 'index.php' }, { label: 'Clients & computers', href: 'clients.php' }],
  clients: [{ id: 10, label: 'Cedar Ridge Dental' }],
  devices: [{ id: 101, label: 'Front desk 1', host: '', client: 'Pelican Dental', user: 'maria.lopez', online: true }],
  recent: [], staff: true,
  computer_tabs: [{ label: 'Overview', tab: 'overview', keys: 'summary' }],
  client_tabs: [{ label: 'Computers', href: 'client.php?id={id}' }, { label: 'Alerts', href: 'alerts.php?client={id}' }],
  me: { tenant: 2, user: 7 },
  devices_capped: false, clients_capped: false,
};

const browser = await chromium.launch();
const failures = [];
try {
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  await context.route('**/*', async (route) => {
    const url = new URL(route.request().url());
    if (url.origin + '/' !== BASE) return route.abort();
    const file = url.pathname.replace(/^\//, '');
    if (file === 'assets/js/app.js') return route.fulfill({ contentType: 'application/javascript', body: appJs });
    if (file === 'assets/css/app.css') return route.fulfill({ contentType: 'text/css', body: appCss });
    if (file === 'palette_data.php') return route.fulfill({ contentType: 'application/json', body: JSON.stringify(DATA) });
    if (file === 'computers.php') return route.fulfill({ contentType: 'text/html', body: SHELL });
    return route.fulfill({ contentType: 'text/html', body: `<!doctype html><title>${file}</title><p id="landed">${file}</p>` });
  });
  const page = await context.newPage();
  page.on('pageerror', (error) => failures.push('page error: ' + error.message));
  const open = async () => {
    await page.goto(BASE + 'computers.php');
    await page.evaluate(() => { try { localStorage.clear(); } catch (e) {} });
  };
  const paletteOpen = () => page.evaluate(() => !!document.querySelector('.mp-palette.open'));
  const keysOpen = () => page.evaluate(() => !!document.querySelector('.mp-keys.open'));

  // 1. "/" typed in a field is a character.
  await open();
  await page.click('#filter');
  await page.keyboard.type('a/b?g');
  await page.keyboard.press('h');
  assert.equal(await page.inputValue('#filter'), 'a/b?gh', 'every key reached the field');
  assert.equal(await paletteOpen(), false, '"/" in a field does not open search');
  assert.equal(await keysOpen(), false, '"?" in a field does not open the list of keys');
  assert.equal(new URL(page.url()).pathname, '/computers.php', '"g" then "h" in a field goes nowhere');
  console.log('  ok  "/", "?" and "g h" typed in a field are only characters');

  // 2. "g" then "h" with a div-based modal open does nothing; with it closed, it goes Home.
  await page.evaluate(() => { document.getElementById('overlay').hidden = false; document.activeElement.blur(); });
  await page.keyboard.press('g'); await page.keyboard.press('h');
  await page.keyboard.press('Slash');
  await page.waitForTimeout(150);
  assert.equal(new URL(page.url()).pathname, '/computers.php', 'g h stays put while a modal overlay is open');
  assert.equal(await paletteOpen(), false, '"/" opens nothing while a modal overlay is open');
  await page.evaluate(() => { document.getElementById('overlay').hidden = true; });
  await Promise.all([page.waitForURL(BASE + 'index.php'), (async () => { await page.keyboard.press('g'); await page.keyboard.press('h'); })()]);
  console.log('  ok  "g h" and "/" do nothing while a <div> modal is open, and "g h" goes Home once it is closed');

  // 3. The list of keys after a click on its text: Tab moves between its controls, Escape closes it.
  await open();
  await page.keyboard.press('Shift+Slash');
  assert.equal(await keysOpen(), true, '"?" opens the list of keys');
  await page.click('.mp-keys-list dd >> nth=0');
  assert.equal(await page.evaluate(() => document.activeElement === document.body), true, 'the click took the focus off its controls');
  await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(() => document.activeElement.classList.contains('mp-keys-close')), true, 'Tab comes back to Close');
  await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(() => document.activeElement.type), 'checkbox', 'and on to the single-keys box');
  await page.click('#mp-keys-title');
  await page.keyboard.press('Escape');
  assert.equal(await keysOpen(), false, 'Escape closes the list after a click on its text');
  // The search panel: Escape after a click on its foot text.
  await page.click('[data-mp-palette-open]');
  await page.waitForSelector('.mp-palette.open');
  await page.click('.mp-palette-note', { force: true });
  await page.keyboard.press('Escape');
  assert.equal(await paletteOpen(), false, 'Escape closes search after a click on its text');
  console.log('  ok  after a click on plain text, Tab stays inside the list of keys and Escape closes it (and search)');

  // 4. Kept under MSP and person; Sign out forgets it and keeps the single-keys choice.
  await open();
  await page.evaluate(() => localStorage.setItem('mp-keys-single-off', '0'));
  await page.keyboard.press('Control+k');
  await page.waitForSelector('.mp-pal-row');
  await page.keyboard.type('cedar');
  await Promise.all([page.waitForURL(/client\.php\?id=10$/), page.keyboard.press('Enter')]);
  const kept = await page.evaluate(() => Object.keys(localStorage).filter((k) => k.startsWith('mp-pal-')));
  assert.deepEqual(kept, ['mp-pal-recent-2-7'], 'the pick is kept under MSP 2, person 7');
  assert.equal(await page.evaluate(() => localStorage.getItem('mp-pal-recent-2-7')), '["c:10"]', 'by kind and id only');
  await page.goto(BASE + 'computers.php');
  await Promise.all([page.waitForURL(BASE + 'logout.php'), page.click('a[href="logout.php"]')]);
  assert.deepEqual(await page.evaluate(() => Object.keys(localStorage).filter((k) => k.startsWith('mp-pal-'))), [], 'Sign out forgets every mp-pal- key');
  assert.equal(await page.evaluate(() => localStorage.getItem('mp-keys-single-off')), '0', 'and keeps the browser\'s single-keys choice');
  console.log('  ok  a pick is kept as mp-pal-recent-<MSP>-<person>, by kind and id, and Sign out forgets it');

  assert.deepEqual(failures, [], 'no script error');
  console.log('  ok  no script error');
  console.log('\nPalette keys browser: all checks passed');
} finally {
  await browser.close();
}
