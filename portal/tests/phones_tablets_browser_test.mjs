/**
 * Phones & tablets in a real browser, on the screens gallery's made-up data (no Microsoft call: the
 * gallery stands in for Intune when its "connected" cookie is set).
 *
 * What it proves:
 *   - the page says "client" and never "customer";
 *   - "Last reported" is told on the signed-in person's own clock, not the browser's, with the exact
 *     UTC time in the hover title;
 *   - the how-to is one closed line once a client is connected, opens on a click, and is open on the
 *     page where no client is connected;
 *   - the device list's filter hides the rows that do not match, says how many do, and sends nothing;
 *   - the heading wraps from the page stylesheet (it has no inline style), and nothing runs off a phone.
 *
 *   NODE_PATH=<playwright>/node_modules node portal/tests/phones_tablets_browser_test.mjs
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
const port = Number(process.env.MP_PHONES_PORT || 18975);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const base = 'http://127.0.0.1:' + port;
const out = await mkdtemp(path.join(os.tmpdir(), 'mp-phones-'));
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

  async function open(width, uid, connected) {
    // the browser is in Tokyo; the person's zone comes from their preferences
    const context = await browser.newContext({ viewport: { width, height: 900 }, timezoneId: 'Asia/Tokyo' });
    if (connected) await context.addCookies([{ name: 'mp_gallery_setup', value: '1', url: base }]);   // test: Intune stands in as connected
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(width + ': ' + e.message));
    const sent = [];
    page.on('request', (r) => { if (['xhr', 'fetch'].includes(r.resourceType()) || r.method() !== 'GET') sent.push(r.method() + ' ' + r.url()); });
    await page.goto(base + '/__gallery_signin.php?uid=' + uid);
    return { context, page, sent };
  }
  const texts = (locator) => locator.evaluateAll((list) => list.map((n) => n.innerText.replace(/\s+/g, ' ').trim()));
  const shownDevices = (page) => texts(page.locator('#mobile-devices-list tbody tr:visible td:first-child strong'));
  const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

  // ---- a technician, a client whose Intune is connected
  {
    const { context, page, sent } = await open(1440, 2, true);
    await page.goto(base + '/mobile_devices.php?client=40');
    const main = await page.locator('main').innerText();
    assert.ok(!/customer/i.test(main), 'the page never says "customer"');
    assert.ok(main.includes('Connected clients') && /reported by each client.s own Microsoft Intune\. Read-only\./.test(main), 'it says "client", and "Read-only" stays');
    assert.equal(await page.locator('.phones-head .seg').count(), 0, 'a technician has one view, so no switch');

    // Last reported: the person's clock, with the exact UTC time in the title
    const zone = await page.evaluate(() => document.documentElement.dataset.timeZone);
    assert.ok(zone && zone !== 'Asia/Tokyo', 'the person\'s zone is not the browser\'s: ' + zone);
    const all = await shownDevices(page);
    assert.ok(all.length >= 5, 'the devices are listed: ' + all.length);
    const times = await page.locator('#mobile-devices-list tbody time').evaluateAll((list) => list.map((t) => ({ text: t.textContent, iso: t.getAttribute('datetime'), title: t.title })));
    assert.equal(times.length, all.length, 'every device has a time');
    for (const t of times) {
      assert.match(t.text, /^(Today|Yesterday|[A-Z][a-z]{2} \d{1,2}(, \d{4})?), \d{1,2}:\d\d (am|pm)$/, t.text);
      const p = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: zone, hour: 'numeric', minute: 'numeric', hourCycle: 'h23' })
        .formatToParts(new Date(t.iso)).filter((x) => x.type !== 'literal').map((x) => [x.type, Number(x.value)]));
      assert.ok(t.text.endsWith(', ' + (p.hour % 12 || 12) + ':' + String(p.minute).padStart(2, '0') + (p.hour < 12 ? ' am' : ' pm')), 'in the person\'s zone: ' + t.text + ' for ' + t.iso);
      assert.equal(t.title, t.iso.replace('T', ' ').replace('Z', '') + ' UTC', 'the exact UTC time is in the title');
    }
    assert.ok(!/\d\d:\d\d:\d\d UTC/.test(await page.locator('#mobile-devices-list').innerText()), 'no UTC stamp is printed as the reading');

    // the how-to: one closed line, which opens
    const howto = page.locator('details.phones-howto');
    assert.equal(await howto.evaluate((d) => d.open), false, 'closed once a client is connected');
    assert.equal(await howto.locator('summary').innerText(), 'How to connect a client');
    assert.equal(await howto.locator('ol').isVisible(), false);
    await howto.locator('summary').click();
    assert.equal(await howto.locator('ol li').count(), 5);
    assert.equal(await howto.locator('ol').isVisible(), true);

    // the filter
    const filter = page.locator('[data-phones-search]');
    const status = page.locator('[data-phones-status]');
    assert.equal(await page.locator('label.phones-filter').innerText(), 'Search this list');
    assert.equal(await status.isVisible(), false, 'nothing is said until something is typed');
    await filter.fill('hygiene');
    assert.deepEqual(await shownDevices(page), ['Hygiene tablet 1', 'Hygiene tablet 2'].filter((n) => all.includes(n)).sort((a, b) => all.indexOf(a) - all.indexOf(b)));
    assert.equal(await status.innerText(), '2 of ' + all.length + ' devices');
    await filter.fill('  NEEDS attention ');
    assert.deepEqual(await shownDevices(page), ['Hygiene tablet 2'], 'it matches what the row says, whatever the case');
    await filter.fill('zzz');
    assert.deepEqual(await shownDevices(page), []);
    assert.equal(await status.innerText(), 'No device matches.');
    await filter.fill('');
    assert.deepEqual(await shownDevices(page), all, 'cleared, every device is back in the same order');
    assert.equal(await status.isVisible(), false);
    assert.deepEqual(sent, [], 'the filter and the how-to send nothing');
    await context.close();
  }

  // ---- an administrator: the view switch, with the heading wrapping from the page stylesheet
  {
    const { context, page } = await open(1440, 1, true);
    await page.goto(base + '/mobile_devices.php');
    assert.deepEqual(await texts(page.locator('.phones-head .seg a')), ['Intune devices', 'Google Android']);
    assert.equal(await page.locator('.phones-head').evaluate((el) => el.getAttribute('style')), null, 'no inline style');
    assert.equal(await page.locator('.phones-head').evaluate((el) => getComputedStyle(el).flexWrap), 'wrap');
    assert.equal(await page.locator('.phones-head .seg').evaluate((el) => getComputedStyle(el).flexGrow + ' ' + getComputedStyle(el).flexShrink), '0 0');
    await page.goto(base + '/android_devices.php');
    assert.equal(await page.locator('.phones-head').evaluate((el) => getComputedStyle(el).flexWrap), 'wrap', 'the Google Android view has the same heading');
    await context.close();
  }

  // ---- no client connected: the how-to is open, where the panel above points at it
  {
    const { context, page } = await open(1440, 2, false);
    await page.goto(base + '/mobile_devices.php');
    assert.equal(await page.locator('.mp-panel-title', { hasText: 'No client is connected yet' }).count(), 1);
    assert.equal(await page.locator('details.phones-howto').evaluate((d) => d.open), true);
    assert.equal(await page.locator('details.phones-howto ol').isVisible(), true);
    assert.ok(!/customer/i.test(await page.locator('main').innerText()));
    await context.close();
  }

  // ---- a phone: nothing runs off the side, and the filter is usable
  {
    const { context, page } = await open(390, 2, true);
    await page.goto(base + '/mobile_devices.php?client=40');
    assert.ok(await fits(page), 'the page fits a phone');
    await page.locator('[data-phones-search]').fill('ipad');
    assert.ok((await shownDevices(page)).length >= 1);
    assert.ok(await fits(page));
    await page.locator('details.phones-howto summary').click();
    assert.ok(await fits(page), 'the open how-to fits too');
    await context.close();
  }

  assert.deepEqual(errors, []);
  console.log('PASS: Phones & tablets: "client" throughout; Last reported on the person\'s own clock with the UTC time in the title; the how-to closed once a client is connected and open before; a row filter that says how many match and sends nothing; a heading with no inline style; nothing off the side of a phone.');
} finally {
  await browser?.close();
  gallery.kill('SIGINT');
  await new Promise((r) => setTimeout(r, 800));
  try { gallery.kill(); } catch {}
  await rm(out, { recursive: true, force: true }).catch(() => {});
}
