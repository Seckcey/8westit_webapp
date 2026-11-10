/**
 * Open alerts on this computer, in a real browser, against the real pages.
 *
 * The block at the top of the Activity panel (agent.php) and of the Activity tab on the Mac and Linux
 * page (native_device.php) lets a technician close an alert where the fix happens. This test drives it
 * end to end: the real agent.php, native_device.php, alerts_data.php and alerts_action.php, served by the
 * screens gallery's own server (portal/tests/screens_gallery.mjs --serve) over its seeded SQLite data.
 * Nothing is stubbed in the page; no outside host is contacted. Names in the data are made up.
 *
 * What it proves:
 *   - a computer with two open alerts lists both, with plain titles, the status line and the right buttons;
 *   - a link to one alert (#alert-<id>) brings that row into view and outlines it, for about two seconds;
 *   - "I'm on it" records it and the row then says who is reviewing it; the button is gone;
 *   - "Mark resolved" says "Marked resolved", the row leaves the block, and the history shows it resolved;
 *   - with no open alert the block is not on the page at all;
 *   - the Mac page shows the same block with the same words, and its buttons work the same way;
 *   - the posts are the Alerts page's own: action=ack or action=resolve, id, and the CSRF token;
 *   - a phone gets 44px buttons and no sideways scrolling.
 *
 * Run: NODE_PATH=<dir>/node_modules node portal/tests/computer_alerts_browser_test.mjs
 * Port: MP_COMPUTER_ALERTS_PORT (default 18978).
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
const port = Number(process.env.MP_COMPUTER_ALERTS_PORT || 18978);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const base = 'http://127.0.0.1:' + port;
const out = await mkdtemp(path.join(os.tmpdir(), 'mp-computer-alerts-'));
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

  async function open(width) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(width + ': ' + e.message));
    const posts = [];
    page.on('request', (r) => { if (r.method() === 'POST' && r.url().endsWith('/alerts_action.php')) posts.push(Object.fromEntries(new URLSearchParams(r.postData() || ''))); });
    await page.goto(base + '/__gallery_signin.php?uid=1');
    return { context, page, posts };
  }
  /** The computers the seed knows by name: read from All computers, so the test follows the data. */
  async function computerId(page, name) {
    await page.goto(base + '/computers.php');
    const href = await page.locator('a.cl-name', { hasText: new RegExp('^' + name + '$') }).first().getAttribute('href');
    return Number(/id=(\d+)/.exec(href)[1]);
  }
  const rows = (page) => page.locator('[data-open-alerts] .oa-row');
  const toastText = (page) => page.evaluate(() => [...document.querySelectorAll('.mp-toast, [class*="toast"]')].map((n) => n.textContent.trim()).filter(Boolean).join(' | '));

  // ---- a Windows computer with two open alerts: one open, one being reviewed
  {
    const { context, page, posts } = await open(1440);
    const server = await computerId(page, 'Practice server');
    const quiet = await computerId(page, 'Front desk 1');

    await page.goto(base + '/agent.php?id=' + server + '&tab=timeline');
    await rows(page).first().waitFor();
    assert.equal(await rows(page).count(), 2, 'both open alerts are listed');
    assert.equal(await page.locator('[data-open-alerts] .oa-heading').first().textContent(), 'Open alerts on this computer');
    const first = rows(page).nth(0), second = rows(page).nth(1);
    assert.equal(await first.locator('.oa-title').textContent(), 'Storage space needs a check (C:)', 'a plain title, not the rule key');
    assert.equal(await first.locator('.oa-severity').textContent(), 'Urgent');
    assert.match(await first.locator('.oa-state').textContent(), /^Open, (nobody assigned|assigned to \S)/);
    assert.match(await first.locator('.oa-when').textContent(), /^Opened (today, |[A-Z][a-z]{2} \d)/);
    assert.deepEqual(await first.locator('.oa-actions > *').allTextContents(), ['Troubleshoot with Westy', "I'm on it", 'Mark resolved']);
    assert.equal(await second.locator('.oa-title').textContent(), 'Windows Update needs a check');
    assert.match(await second.locator('.oa-state').textContent(), /^Being reviewed/, 'an acknowledged alert says who is on it');
    assert.deepEqual(await second.locator('.oa-actions > *').allTextContents(), ['Troubleshoot with Westy', 'Mark resolved'], 'nothing to take on twice');
    assert.equal(await page.locator('[data-open-alerts] .btn-primary').count(), 1, 'one filled button in the block');
    assert.equal(await first.locator('.btn-primary').textContent(), 'Mark resolved', 'and it is Mark resolved on the first alert');
    assert.equal(await page.locator('.oa-note').textContent(), 'Resolving closes the alert after you have checked the computer. It does not change the computer.');
    const firstId = Number((await first.getAttribute('id')).replace('alert-', ''));
    assert.equal(await first.locator('.oa-actions a').getAttribute('href'), 'westy_diag.php?alert_id=' + firstId);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'no sideways scrolling at 1440');

    // a link to one alert brings its row into view and outlines it, briefly
    await page.goto(base + '/computers.php');
    await page.goto(base + '/agent.php?id=' + server + '&tab=timeline#alert-' + firstId);
    const target = page.locator('#alert-' + firstId);
    await page.locator('#alert-' + firstId + '.is-target').waitFor();
    assert.ok(await target.evaluate((el) => { const r = el.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; }), 'the row is in view');
    await page.locator('#alert-' + firstId + ':not(.is-target)').waitFor({ timeout: 6000 });

    // "I'm on it": recorded with the Alerts page's own request, and the row then says who is on it
    await first.getByRole('button', { name: "I'm on it", exact: true }).click();
    await page.locator('#alert-' + firstId + ' .oa-state', { hasText: 'Being reviewed' }).waitFor();
    assert.deepEqual(Object.keys(posts[0]).sort(), ['action', 'csrf', 'id']);
    assert.equal(posts[0].action, 'ack'); assert.equal(Number(posts[0].id), firstId); assert.ok(posts[0].csrf.length >= 16);
    assert.equal(await page.locator('#alert-' + firstId).getByRole('button', { name: "I'm on it", exact: true }).count(), 0);
    assert.match(await toastText(page), /you're on it/i);

    // "Mark resolved": the toast, the row leaves the block, the history shows it resolved
    await page.locator('#alert-' + firstId).getByRole('button', { name: 'Mark resolved', exact: true }).click();
    await page.locator('#alert-' + firstId).waitFor({ state: 'detached' });
    assert.equal(posts[1].action, 'resolve'); assert.equal(Number(posts[1].id), firstId);
    assert.match(await toastText(page), /Marked resolved/);
    assert.equal(await rows(page).count(), 1, 'one open alert is left');
    assert.equal(await rows(page).first().locator('.btn-primary').textContent(), 'Mark resolved', 'the filled button moves to the alert that is now first');
    await page.locator('[data-tl-list] .ws-tl-item', { hasText: 'Resolved' }).first().waitFor();

    // the second one too: with none left the block is gone, and a reload agrees
    await rows(page).first().getByRole('button', { name: 'Mark resolved', exact: true }).click();
    await page.locator('[data-open-alerts]').waitFor({ state: 'hidden' });
    await page.reload();
    await page.locator('[data-tl-list] .ws-tl-item').first().waitFor();
    assert.equal(await page.locator('[data-open-alerts]').isVisible(), false, 'no open alerts: no block');

    // a computer that never had an open alert: no block, and the panel looks as it always did
    await page.goto(base + '/agent.php?id=' + quiet + '&tab=timeline');
    await page.locator('[data-tl-list] .ws-tl-item').first().waitFor();
    assert.equal(await page.locator('[data-open-alerts]').isVisible(), false);
    assert.equal(await page.getByText('Open alerts on this computer').isVisible(), false);

    // the Overview is not where the block lives, and the page did not ask for alerts until Activity opened
    const asked = [];
    page.on('request', (r) => { if (r.url().includes('/alerts_data.php')) asked.push(r.url()); });
    await page.goto(base + '/agent.php?id=' + quiet);
    await page.waitForLoadState('networkidle');
    assert.equal(asked.length, 0, 'the alert list is read only when the Activity panel opens');
    await page.getByRole('tab', { name: 'Activity', exact: true }).click();
    await page.locator('[data-tl-list] .ws-tl-item').first().waitFor();
    assert.equal(asked.length, 1, 'and once when it does');
    await context.close();
  }

  // ---- the Mac page: the same block, words and actions; on a phone
  {
    const { context, page, posts } = await open(390);
    const mac = await computerId(page, "Dr. Patel's laptop").catch(() => null);
    assert.ok(mac, 'the Mac is in the list');
    await page.goto(base + '/native_device.php?id=' + mac + '&tab=activity');
    await rows(page).first().waitFor();
    assert.equal(await page.locator('[data-open-alerts] h2').textContent(), 'Open alerts on this computer');
    assert.equal(await rows(page).count(), 1);
    assert.equal(await rows(page).first().locator('.oa-state').textContent(), 'Open, nobody assigned');
    assert.deepEqual(await rows(page).first().locator('.oa-actions > *').allTextContents(), ['Troubleshoot with Westy', "I'm on it", 'Mark resolved']);
    assert.equal(await page.locator('.oa-note').textContent(), 'Resolving closes the alert after you have checked the computer. It does not change the computer.');
    assert.equal(await page.getByText('Monitoring alerts').count(), 0, 'the old list without actions is gone');
    for (const b of await rows(page).first().locator('.oa-actions > *').all()) assert.ok((await b.boundingBox()).height >= 44, 'a 44px target on a phone');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'no sideways scrolling on a phone');
    const tabs = await page.locator('.ep-tabs a').evaluateAll((list) => list.map((a) => { const r = a.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth + 1; }));
    assert.ok(tabs.length >= 6 && tabs.every(Boolean), 'every section tab is inside the screen');
    await rows(page).first().getByRole('button', { name: 'Mark resolved', exact: true }).click();
    await page.locator('[data-open-alerts]').waitFor({ state: 'hidden' });
    assert.equal(posts[0].action, 'resolve');
    await context.close();
  }

  assert.deepEqual(errors, []);
  console.log('PASS: open alerts on the computer page and the Mac page: two alerts listed with plain titles and status lines, a link outlines its row, "I\'m on it" and "Mark resolved" post what the Alerts page posts, a resolved alert leaves the block and shows in the history, no block with no alert, the alert list is read only when Activity opens, 44px buttons and no sideways scroll on a phone.');
} finally {
  await browser?.close();
  gallery.kill('SIGINT');
  await new Promise((r) => setTimeout(r, 800));
  try { gallery.kill(); } catch {}
  await rm(out, { recursive: true, force: true }).catch(() => {});
}
