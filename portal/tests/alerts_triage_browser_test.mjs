/** Item 33: real Alerts page and existing action endpoints over the gallery's disposable data.
 * No external services or real accounts. Only the failed-read case intercepts a response.
 * Run with Playwright on NODE_PATH; MP_ALERTS_TRIAGE_PORT may override the test's port.
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
const here = path.dirname(fileURLToPath(import.meta.url));
const out = await mkdtemp(path.join(os.tmpdir(), 'mp-alerts-triage-'));
const port = Number(process.env.MP_ALERTS_TRIAGE_PORT || 18991), base = 'http://127.0.0.1:' + port;
let log = '', browser;
const gallery = spawn(process.execPath, [path.join(here, 'screens_gallery.mjs'), '--serve', '--out', out],
  { env: { ...process.env, MP_GALLERY_PORT: String(port) }, stdio: ['ignore', 'pipe', 'pipe'] });
gallery.stdout.on('data', (v) => { log += v; }); gallery.stderr.on('data', (v) => { log += v; });
try {
  for (let i = 0; i < 900 && !/sign in:/.test(log); i++) await new Promise((r) => setTimeout(r, 200));
  assert.match(log, /sign in:/, 'gallery ready: ' + log.slice(-800));
  browser = await chromium.launch({ headless: true });
  const errors = [];
  for (const uid of [1, 2]) {
    const context = await browser.newContext({ viewport: { width: uid === 1 ? 1440 : 390, height: 900 } });
    const page = await context.newPage(), posts = [];
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('request', (r) => { if (r.method() === 'POST' && r.url().endsWith('/alerts_action.php')) posts.push(Object.fromEntries(new URLSearchParams(r.postData()))); });
    await page.goto(base + '/__gallery_signin.php?uid=' + uid);
    await page.goto(base + '/alerts.php');
    await page.locator('#alerts-body .alert-c-device a').first().waitFor();
    const data = await (await page.request.get(base + '/alerts_data.php?status=active')).json();
    const rows = page.locator('#alerts-body tr:has(.alert-c-device)');
    assert.equal(await rows.count(), data.alerts.length);
    assert.equal(await page.locator('#alert-settings-open').count(), uid === 1 ? 1 : 0);
    assert.equal(await page.locator('#section-tabs').count(), uid === 1 ? 1 : 0);
    assert.ok(await page.locator('#section-tabs').isVisible() === false);
    assert.ok(await page.locator('#alerts-body .btn-primary').count() <= 1);

    // Combine all four filters. Counts come from the actual response, including network clients.
    const chosen = data.alerts.find((a) => a.resource_kind === 'agent' && a.status === 'open' && !a.is_ignored);
    assert.ok(chosen, 'a computer alert is available');
    const client = String(data.scopes.agents.find((a) => Number(a.id) === Number(chosen.agent_id)).client_id);
    await page.locator('#alert-client').selectOption(client);
    await page.locator('#alert-priority').selectOption(chosen.severity);
    await page.locator('#alert-assignee').selectOption(String(Number(chosen.assigned_user_id || 0)));
    await page.locator('#alert-search').fill(chosen.device);
    const expected = data.alerts.filter((a) => a.resource_kind === 'agent' && a.device.includes(chosen.device)
      && a.severity === chosen.severity && Number(a.assigned_user_id || 0) === Number(chosen.assigned_user_id || 0)
      && String(data.scopes.agents.find((c) => Number(c.id) === Number(a.agent_id))?.client_id) === client);
    assert.equal(await rows.count(), expected.length);
    assert.equal(await page.locator('#alert-filter-count').textContent(), expected.length + ' of ' + data.alerts.length + ' alerts shown.');
    await page.locator('#alert-search').fill('no-matching-computer-example');
    assert.equal(await rows.count(), 0);
    assert.match(await page.locator('#alerts-body').textContent(), /No alerts match these filters/);
    await page.locator('#alert-filter-clear').click();
    assert.equal(await rows.count(), data.alerts.length);
    assert.ok(await page.locator('#alert-filter-clear').isHidden());

    const resource = 'agent.php?id=' + chosen.agent_id + '&tab=timeline#alert-' + chosen.id;
    const row = page.locator('#alerts-body tr').filter({ has: page.locator('a[href="' + resource + '"]') });
    const firstPost = async (action, click) => {
      const before = posts.length;
      const loaded = page.waitForResponse((r) => r.url().includes('/alerts_data.php') && r.request().method() === 'GET');
      await click(); await loaded;
      await page.waitForFunction((id) => !document.querySelector('#alerts-body .mp-skel'), chosen.id);
      assert.equal(posts.length, before + 1); assert.equal(posts[before].action, action);
      assert.equal(Number(posts[before].id), Number(chosen.id)); assert.ok(posts[before].csrf.length >= 16);
      return posts[before];
    };
    let sent = await firstPost('ack', () => row.locator('.alert-actions > button').click());
    assert.deepEqual(Object.keys(sent).sort(), ['action', 'csrf', 'id']);
    await row.getByText('Being reviewed', { exact: true }).waitFor();
    assert.equal(await row.locator('.alert-actions > button').textContent(), 'Mark resolved');
    await row.locator('.attention-menu > summary').click();
    await row.locator('.alert-menu-mute select').selectOption('15');
    sent = await firstPost('workflow_mute', () => row.getByRole('button', { name: 'Pause', exact: true }).click());
    assert.equal(sent.minutes, '15'); assert.equal(sent.source, chosen.workflow_source);
    await row.locator('.attention-menu > summary').click();
    await row.getByRole('button', { name: 'Resume notifications', exact: true }).waitFor();
    sent = await firstPost('workflow_mute', () => row.getByRole('button', { name: 'Resume notifications', exact: true }).click());
    assert.equal(sent.minutes, '0'); assert.equal(sent.source, chosen.workflow_source);
    await row.locator('.attention-menu > summary').click();
    const assignee = data.workflow_users.find((u) => Number(u.id) !== Number(chosen.assigned_user_id || 0));
    sent = await firstPost('workflow_assign', () => row.locator('.alert-menu-assign select').selectOption(String(assignee.id)));
    assert.equal(sent.assignee_id, String(assignee.id)); assert.equal(sent.source, chosen.workflow_source);
    await row.locator('.alert-actions > button').waitFor();
    sent = await firstPost('resolve', () => row.locator('.alert-actions > button').click());
    assert.deepEqual(Object.keys(sent).sort(), ['action', 'csrf', 'id']);
    await row.waitFor({ state: 'detached' });
    await page.locator('[data-status="resolved"]').click();
    await row.waitFor();
    assert.equal(await row.locator('.alert-actions > button').count(), 0);
    await page.locator('[data-status="active"]').click();
    await row.waitFor({ state: 'detached' });

    // Network incidents offer acknowledgement only; recovery remains determined by readings.
    const network = data.alerts.find((a) => a.resource_kind !== 'agent');
    assert.ok(network, 'network fixture exists');
    const networkRows = rows.filter({ has: page.locator('a[href="' + network.resource_url + '"]') });
    const networkRow = networkRows.first();
    await networkRow.locator('.attention-menu > summary').click();
    assert.equal(await networkRow.getByRole('button', { name: 'Mark resolved', exact: true }).count(), 0);
    await page.keyboard.press('Escape');
    assert.equal(await networkRow.locator('details.attention-menu[open]').count(), 0);
    await page.locator('#alert-client').selectOption(new URL(network.resource_url, base).searchParams.get('id'));
    assert.ok(await networkRows.count() > 0, 'the client filter retains this client network incident');
    await page.locator('#alert-filter-clear').click();

    if (uid === 1) {
      await page.locator('#alert-settings-open').click();
      assert.ok(await page.locator('.seg-switched[data-section="rules"]').isVisible());
      await page.locator('#section-tabs [data-section="windows"]').click();
      assert.ok(await page.locator('#mw-list').isVisible());
      await page.locator('#section-tabs [data-section="alerts"]').click();
      assert.ok(await page.locator('#alerts-body').isVisible());
    } else {
      await page.locator('.alerts-explainer > summary').click();
      assert.ok(!(await page.locator('.alerts-explainer').textContent()).includes('config.php'));
      for (const control of await page.locator('.alert-triage-filters select, .alert-triage-filters input, .alert-actions > button').all()) {
        const height = (await control.boundingBox()).height;
        assert.ok(height >= 44, 'phone control has a 44px target: ' + await control.evaluate((n) => n.outerHTML) + ' is ' + height);
      }
    }
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'no sideways scrolling');
    const beforeFailure = await rows.count();
    await page.route('**/alerts_data.php?*', (route) => route.fulfill({ status: 503, body: 'unavailable' }));
    await page.locator('[data-status="all"]').click();
    await page.locator('#alert-load-error').waitFor();
    assert.equal(await rows.count(), beforeFailure, 'a failed read keeps the previous rows with its warning');
    await page.unroute('**/alerts_data.php?*');
    await page.locator('#alert-retry').click();
    await page.locator('#alert-load-error').waitFor({ state: 'hidden' });
    await context.close();
  }
  assert.deepEqual(errors, []);
  console.log('PASS: Alerts filters, exact single-action payloads, network recovery boundary, administrator settings, failure recovery, and phone layout.');
} finally {
  await browser?.close(); gallery.kill('SIGINT');
  await new Promise((r) => setTimeout(r, 800));
  try { gallery.kill(); } catch {}
}
