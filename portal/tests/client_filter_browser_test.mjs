/**
 * The client filter that stays across the cross-client lists (lib/client_filter.php, audit D, D12), in a
 * real browser against the real pages.
 *
 * Served by the screens gallery's own server (portal/tests/screens_gallery.mjs --serve) over its seeded
 * SQLite data. Every POST is answered by the test itself, so nothing is changed. Names are made up.
 *
 * What it proves:
 *   - a client picked on Updates is shown there (its chip in the page head, its row only);
 *   - Software and Network then open on the same client without being told, and write it into the
 *     address, so a reload keeps it;
 *   - "Show all clients" forgets it on every page;
 *   - another MSP's client in the address is ignored: every client is shown and nothing is remembered;
 *   - a remembered filter does not change what a form posts (Software's license form, sent from a filtered page).
 *
 * Run: NODE_PATH=<dir>/node_modules node portal/tests/client_filter_browser_test.mjs
 * Port: MP_CLIENT_FILTER_PORT (default 18982).
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const here = path.dirname(fileURLToPath(import.meta.url));
const port = Number(process.env.MP_CLIENT_FILTER_PORT || 18982);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const base = 'http://127.0.0.1:' + port;
const out = await mkdtemp(path.join(os.tmpdir(), 'mp-client-filter-'));
let browser, log = '';
const errors = [];

const gallery = spawn(process.execPath, [path.join(here, 'screens_gallery.mjs'), '--serve', '--out', out],
  { env: { ...process.env, MP_GALLERY_PORT: String(port) }, stdio: ['ignore', 'pipe', 'pipe'] });
gallery.stdout.on('data', (v) => { log += v; });
gallery.stderr.on('data', (v) => { log += v; });

try {
  for (let i = 0; i < 600 && !/sign in:/.test(log); i++) await new Promise((r) => setTimeout(r, 200));
  assert.match(log, /sign in:/, 'the screens gallery server started: ' + log.slice(-800));
  browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const page = await context.newPage();
  page.on('pageerror', (e) => errors.push(e.message));
  await page.goto(base + '/__gallery_signin.php?uid=1');
  const posts = [];
  await page.route('**/*', (route) => {
    const r = route.request();
    if (r.method() !== 'POST') return route.continue();
    posts.push({ url: r.url().replace(base, ''), body: Object.fromEntries(new URLSearchParams(r.postData() || '')) });
    if (/_action\.php/.test(r.url())) return route.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true}' });
    return route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>sent</title>' });
  });
  const chip = () => page.locator('.client-filter-chip');
  // The chip's words as read (it is a flex box, so innerText puts its parts on separate lines).
  const chipText = async () => String(await chip().textContent()).replace(/\s+/g, ' ').trim();
  const query = () => new URL(page.url()).searchParams.get('client');

  // Updates, every client: a picker in the head
  await page.goto(base + '/patches.php');
  const allRows = await page.locator('tbody[data-upd-client]').count();
  assert.ok(allRows >= 2, 'Updates lists several clients: ' + allRows);
  assert.equal(await chip().count(), 0);
  await page.locator('form.client-filter-pick select[name=client]').selectOption({ label: 'Cedar Ridge Dental' });
  await Promise.all([page.waitForURL(/client=10/), page.locator('form.client-filter-pick button').click()]);
  assert.equal(await chipText(), 'Client: Cedar Ridge Dental', 'the chip names the client');
  assert.ok(await page.locator('.page-head .client-filter-chip').count() === 1, 'in the page head');
  assert.equal(await page.locator('tbody[data-upd-client]').count(), 1, 'one client\'s row');
  assert.match(await page.locator('tbody[data-upd-client]').innerText(), /Cedar Ridge Dental/);
  assert.equal(await page.locator('[data-client-filter-note]').count(), 1, 'and it says plans and rules are for every client');

  // Software opens on the same client, and writes it into the address
  await page.goto(base + '/software.php');
  assert.equal(await chipText(), 'Client: Cedar Ridge Dental', 'Software opens on the remembered client');
  assert.equal(query(), '10', 'and the address now says so');
  assert.equal(await page.locator('select[name=client]').inputValue(), '10', 'its own picker shows it');
  await page.reload();
  assert.equal(await chipText(), 'Client: Cedar Ridge Dental', 'a reload keeps it');

  // a remembered filter does not change a form: the license form posts what it always posted
  await page.goto(base + '/software.php?tab=licences');
  assert.equal(await chip().count(), 0, 'the licenses tab is not filtered and shows no chip');
  const del = page.locator('form:has(input[name=action][value=license_delete])').first();
  if (await del.count()) {
    const fields = await del.evaluate((f) => Object.fromEntries(new FormData(f)));
    await del.evaluate((f) => f.removeAttribute('data-confirm'));   // the question is tested elsewhere; here only what is posted
    // Wait for the answer, not the request: the request event comes before this test's own route handler
    // has recorded the post; the answer comes after it.
    const sent = posts.length;
    await Promise.all([page.waitForResponse((r) => r.request().method() === 'POST'), del.evaluate((f) => f.requestSubmit())]);
    // The post is a navigation of its own, to the form's address (the address the page is already on, so
    // waiting for the URL would not wait). Wait until the page is this test's own answer to the post, and has
    // loaded, before the next page is opened.
    await page.waitForFunction(() => document.title === 'sent' && document.readyState === 'complete');
    assert.equal(posts.length, sent + 1, 'the form is sent once');
    assert.deepEqual(posts.at(-1).body, fields, 'the form posts exactly its own fields');
    assert.ok(!('client' in posts.at(-1).body), 'and no client');
  }

  // Alerts opens on the same client: its own Client choice shows it, and the list is asked for by that client
  const asked = [];
  page.on('request', (r) => { if (r.url().includes('/alerts_data.php')) asked.push(r.url()); });
  await page.goto(base + '/alerts.php');
  await page.locator('#alert-client option[value="10"]').waitFor({ state: 'attached' });
  assert.equal(await page.locator('#alert-client').inputValue(), '10', 'Alerts opens on the remembered client');
  assert.equal(await chipText(), 'Client: Cedar Ridge Dental', 'with its chip in the head');
  assert.equal(query(), '10', 'and the address says so');
  assert.ok(asked.some((u) => /[?&]client=10(&|$)/.test(u)), 'the list is asked for by that client: ' + asked.join(' '));
  // a new Client choice there is remembered for the other lists, and the list is asked for by that client
  const before = asked.length, postsBefore = posts.length;
  await page.locator('#alert-client').selectOption('20');
  const byNew = (u) => /[?&]client=20(&|$)/.test(u);
  for (let i = 0; i < 50 && !asked.slice(before).some(byNew); i++) await page.waitForTimeout(100);
  assert.ok(asked.slice(before).some(byNew), 'after a new choice the list is asked for by that client');
  assert.equal(query(), '20', 'the address follows the choice');
  await page.waitForTimeout(500);   // the choice is remembered by a plain read of the page in the background
  await page.goto(base + '/software.php');
  assert.equal(await chipText(), 'Client: Bayside Accounting Group', 'Software opens on the client chosen on Alerts');
  assert.equal(posts.length, postsBefore, 'choosing a client on Alerts sends no action');
  // A typed address (Sec-Fetch-Site: none, as page.goto sends) shows the client it names on that page only:
  // it does not change what the other lists open on.
  await page.goto(base + '/patches.php?client=10');
  assert.equal(await chipText(), 'Client: Cedar Ridge Dental', 'a typed address shows its client');

  // Network opens on the remembered client: the one chosen on Alerts, not the typed one
  await page.goto(base + '/network.php');
  assert.equal(query(), '20', 'Network opens on the remembered client');
  assert.equal(await chipText(), 'Client: Bayside Accounting Group');

  // Show all clients forgets it everywhere
  await Promise.all([page.waitForURL(/client=all/), page.locator('a.client-filter-clear').click()]);
  assert.equal(await chip().count(), 0, 'Network shows every client again');
  await page.goto(base + '/patches.php');
  assert.equal(await page.locator('tbody[data-upd-client]').count(), allRows, 'and so does Updates');
  await page.goto(base + '/software.php');
  assert.equal(await chip().count(), 0);
  assert.equal(query(), null, 'nothing is written into the address');

  // another MSP's client is ignored, and never remembered
  await page.goto(base + '/patches.php?client=50');
  assert.equal(await chip().count(), 0, 'another MSP\'s client is not shown as a filter');
  assert.equal(await page.locator('tbody[data-upd-client]').count(), allRows, 'every client of this MSP is listed');
  await page.goto(base + '/software.php');
  assert.equal(await chip().count(), 0, 'and it was not remembered');

  assert.deepEqual(errors, [], 'no page errors');
  await context.close();
  console.log('PASS client filter: Updates, Software and Network share one remembered client; clearing and the tenant boundary hold');
} catch (e) {
  console.error(log.slice(-2000));
  throw e;
} finally {
  if (browser) await browser.close();
  gallery.kill();
  await rm(out, { recursive: true, force: true });
}
