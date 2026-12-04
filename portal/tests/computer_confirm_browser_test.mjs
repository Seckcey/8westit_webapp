/**
 * The computer page (agent.php) asks before it changes a computer, in a dialog of its own instead of
 * the browser's confirm box. In a real browser, against the real page.
 *
 * Served by the screens gallery's own server (portal/tests/screens_gallery.mjs --serve) over its seeded
 * SQLite data. Nothing is stubbed in the page; no outside host is contacted. Names in the data are made
 * up, and nothing is ever sent to a computer.
 *
 * What it proves:
 *   - a form that changes the computer is held: pressing its button opens the dialog and sends nothing;
 *   - Cancel, the close button, Escape and a click on the dimmed page all close it, send nothing, and put
 *     focus back on the button that was pressed;
 *   - the dialog's own button sends the form once, as the form always sent it (same fields, same button);
 *   - a yes is for one submission: if the browser stops it (a required field left empty), the next press asks again;
 *   - what cannot be undone opens on Cancel with a red button; everything else opens on its own button;
 *   - every form on the page that posts one of the guarded actions is marked, and no inline confirm is left;
 *   - a tool that needs a confirmation is asked about the same way, and one that does not runs at once;
 *   - the browser's own confirm box is never used, except in a browser without <dialog>, where it is, so
 *     the question is never skipped;
 *   - on a phone the dialog is on the screen with 44px buttons;
 *   - the Mac and Linux page (native_device.php) asks in the same dialog, by the same rules: Remove and,
 *     on Linux, Revoke access are held, open on Cancel with a red button, and are sent once on a yes;
 *     endpoint.js no longer asks with the browser's box, so a browser without <dialog> is asked once.
 *
 * Run: NODE_PATH=<dir>/node_modules node portal/tests/computer_confirm_browser_test.mjs
 * Port: MP_COMPUTER_CONFIRM_PORT (default 18980).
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
const port = Number(process.env.MP_COMPUTER_CONFIRM_PORT || 18980);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const base = 'http://127.0.0.1:' + port;
const out = await mkdtemp(path.join(os.tmpdir(), 'mp-computer-confirm-'));
let browser, log = '';
const errors = [];

const gallery = spawn(process.execPath, [path.join(here, 'screens_gallery.mjs'), '--serve', '--out', out],
  { env: { ...process.env, MP_GALLERY_PORT: String(port) }, stdio: ['ignore', 'pipe', 'pipe'] });
gallery.stdout.on('data', (v) => { log += v; });
gallery.stderr.on('data', (v) => { log += v; });

// The actions on this page that change the computer or remove it. Each form that posts one must ask first.
const GUARDED = ['patch_install', 'patch_rollback', 'winget_install', 'rustdesk_repair', 'rustdesk_update', 'update_agent_version', 'bitdefender_deploy', 'run_script', 'reset_token', 'archive'];

try {
  for (let i = 0; i < 600 && !/sign in:/.test(log); i++) await new Promise((r) => setTimeout(r, 200));
  assert.match(log, /sign in:/, 'the screens gallery server started: ' + log.slice(-800));
  browser = await chromium.launch({ headless: true });

  async function open(width, uid, init) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    if (init) await context.addInitScript(init);
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(width + ': ' + e.message));
    const posts = [], native = [];
    page.on('request', (r) => { if (r.method() === 'POST') posts.push({ url: r.url().replace(base, ''), body: Object.fromEntries(new URLSearchParams(r.postData() || '')) }); });
    page.on('dialog', async (d) => { native.push(d.message()); await (page.__answer === 'accept' ? d.accept() : d.dismiss()); });
    await page.goto(base + '/__gallery_signin.php?uid=' + uid);
    return { context, page, posts, native };
  }
  async function computerId(page, name) {
    await page.goto(base + '/computers.php');
    const href = await page.locator('a.cl-name').filter({ hasText: name }).first().getAttribute('href');
    return Number(/id=(\d+)/.exec(href)[1]);
  }
  const dlg = (page) => page.locator('#cp-confirm');
  const isOpen = (page) => dlg(page).evaluate((d) => d.open);
  const focusText = (page) => page.evaluate(() => (document.activeElement.textContent || '').trim());

  // ---- an administrator
  {
    const { context, page, posts, native } = await open(1440, 1);
    const front = await computerId(page, 'Front desk 1');
    const url = base + '/agent.php?id=' + front;

    // every form that posts a guarded action asks first, and nothing on the page uses an inline confirm
    await page.goto(url + '&tab=details');
    await page.locator('#bitdefender-deploy:not([data-bd-panel-src])').waitFor({ state: 'attached', timeout: 65000 });
    const forms = await page.locator('form').evaluateAll((list) => list.map((f) => ({
      action: (f.querySelector('input[name=action]') || {}).value || '', asks: f.hasAttribute('data-cp-confirm'),
      title: f.getAttribute('data-cp-confirm') || '', ok: f.getAttribute('data-cp-confirm-ok') || '' })));
    const guarded = forms.filter((f) => GUARDED.includes(f.action));
    assert.ok(guarded.length >= 3, 'the page has guarded forms to check: ' + forms.map((f) => f.action).join(','));
    for (const f of guarded) assert.ok(f.asks && /\?$/.test(f.title) && f.ok.length > 2, f.action + ' asks first, with a question and a named button');
    for (const f of forms.filter((x) => x.asks)) assert.ok(GUARDED.includes(f.action), 'only guarded actions ask: ' + f.action);
    assert.equal(await page.locator('[onsubmit], [onclick]').evaluateAll((list) => list.filter((n) => /confirm\(/.test((n.getAttribute('onsubmit') || '') + (n.getAttribute('onclick') || ''))).length), 0, 'no inline confirm is left');
    assert.equal(await isOpen(page), false);
    assert.ok(await page.evaluate(() => document.getElementById('cp-confirm').compareDocumentPosition(document.querySelector('form')) & Node.DOCUMENT_POSITION_FOLLOWING), 'the dialog and its script come before every form');

    // Remove this computer: held, opens on Cancel with a red button, and every way out sends nothing
    await page.locator('#remove-computer').evaluate((d) => { d.open = true; for (let up = d.parentElement; up; up = up.parentElement) if (up.tagName === 'DETAILS') up.open = true; });
    const remove = page.locator('#remove-computer button', { hasText: 'Remove from Milepost' });
    posts.length = 0;
    await remove.click();
    assert.equal(await isOpen(page), true, 'the dialog opens');
    assert.deepEqual(posts, [], 'and nothing is sent');
    assert.equal(await dlg(page).locator('h2').innerText(), 'Remove this computer from Milepost?');
    assert.equal(await dlg(page).locator('p strong').innerText(), 'Front desk 1', 'it names the computer');
    assert.match(await dlg(page).locator('p').first().innerText(), /Cedar Ridge Dental/, 'and its client');
    assert.equal(await dlg(page).locator('.cp-confirm-body').innerText(), 'Milepost will stop showing and monitoring it here. Its history is kept.');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').innerText(), 'Remove computer');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').getAttribute('class'), 'btn-danger');
    assert.equal(await focusText(page), 'Cancel', 'what cannot be undone starts on Cancel');
    assert.equal(await dlg(page).getAttribute('aria-labelledby'), 'cp-confirm-title');
    await page.keyboard.press('Escape');
    assert.equal(await isOpen(page), false, 'Escape closes it');
    assert.equal(await focusText(page), 'Remove from Milepost', 'focus is back on the button');
    await remove.click();
    await dlg(page).locator('.ep-drawer-actions button', { hasText: 'Cancel' }).click();
    assert.equal(await isOpen(page), false, 'Cancel closes it');
    await remove.click();
    await dlg(page).locator('.ep-close').click();
    assert.equal(await isOpen(page), false, 'the close button closes it');
    await remove.click();
    const drawer = await dlg(page).boundingBox();
    await page.mouse.click(drawer.x + 8, drawer.y + drawer.height - 8);   // the drawer's own padding
    assert.equal(await isOpen(page), true, 'a click on the drawer\'s own padding does not close it');
    await page.mouse.click(40, 450);                       // the dimmed page, left of the drawer
    assert.equal(await isOpen(page), false, 'a click on the dimmed page closes it');
    await remove.click();
    await page.keyboard.press('Enter');                    // focus is on Cancel: Enter cancels
    assert.equal(await isOpen(page), false);
    assert.deepEqual(posts, [], 'none of those sent anything');
    assert.deepEqual(native, [], 'and the browser\'s own confirm box was not used');

    // Run a saved script: opens on its own button; that button sends the form once, as the form always sent it
    await page.goto(url + '&tab=scripts');
    const scriptForm = page.locator('#ws-panel-scripts form');
    const scriptId = await scriptForm.locator('select[name=script_id]').inputValue();
    posts.length = 0;
    await scriptForm.locator('button', { hasText: 'Run script' }).click();
    assert.equal(await isOpen(page), true);
    assert.equal(await dlg(page).locator('h2').innerText(), 'Run this saved script on this computer now?');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').getAttribute('class'), 'btn-primary');
    assert.equal(await focusText(page), 'Run script', 'it starts on its own button');
    assert.ok(await page.evaluate(() => document.getElementById('cp-confirm').contains(document.activeElement)));
    assert.deepEqual(posts, []);
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('/agent.php')), dlg(page).locator('[data-cp-confirm-ok]').click()]);
    await page.waitForLoadState('load');
    const sent = posts.filter((p) => p.url.startsWith('/agent.php'));
    assert.equal(sent.length, 1, 'the form is sent once');
    assert.equal(sent[0].body.action, 'run_script'); assert.equal(sent[0].body.script_id, scriptId); assert.equal(sent[0].body.tab, 'scripts');
    assert.ok(sent[0].body.csrf.length >= 16, 'with its token');
    assert.deepEqual(Object.keys(sent[0].body).sort(), ['action', 'csrf', 'script_id', 'tab'], 'and nothing the form did not have');

    // a yes is for one submission: if the browser stops that submission (a required field left empty), the
    // next press asks again (test: a required field is added to the form, which has none of its own)
    await page.goto(url + '&tab=scripts');
    await page.locator('#ws-panel-scripts form').evaluate((f) => { const i = document.createElement('input'); i.name = 'note'; i.required = true; i.id = 'test-required'; f.insertBefore(i, f.querySelector('button')); });
    posts.length = 0;
    await page.locator('#ws-panel-scripts form button', { hasText: 'Run script' }).click();
    assert.equal(await isOpen(page), false, 'an incomplete form is stopped by the browser before any question');
    await page.locator('#test-required').fill('x');
    await page.locator('#ws-panel-scripts form button', { hasText: 'Run script' }).click();
    assert.equal(await isOpen(page), true);
    await page.locator('#test-required').evaluate((i) => { i.value = ''; });        // emptied while the question is open
    await dlg(page).locator('[data-cp-confirm-ok]').click();
    await page.waitForTimeout(300);
    assert.deepEqual(posts.filter((p) => p.url.startsWith('/agent.php')), [], 'the browser stopped the yes: nothing is sent');
    await page.locator('#test-required').fill('x');
    await page.locator('#ws-panel-scripts form button', { hasText: 'Run script' }).click();
    assert.equal(await isOpen(page), true, 'and the next press asks again: the earlier yes is not kept');
    assert.deepEqual(posts.filter((p) => p.url.startsWith('/agent.php')), [], 'nothing is sent without a new yes');
    await page.keyboard.press('Escape');

    // a tool that needs a confirmation is asked about; one that does not runs at once
    await page.goto(url + '&tab=actions');
    const tool = (name) => page.locator('#qa-actions .tool-row', { hasText: name });
    await tool('Restart the print spooler').waitFor();
    posts.length = 0;
    await tool('Restart the print spooler').locator('button').click();
    assert.equal(await isOpen(page), true);
    assert.equal(await dlg(page).locator('h2').innerText(), 'Run "Restart the print spooler" on this computer now?');
    assert.equal(await dlg(page).locator('.cp-confirm-body').innerText(), 'Restarts printing when jobs are stuck in the queue.');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').innerText(), 'Run on this computer');
    await page.keyboard.press('Escape');
    assert.deepEqual(posts, [], 'Escape: the tool is not run');
    await tool('Restart the print spooler').locator('button').click();
    await Promise.all([page.waitForRequest((r) => r.url().endsWith('/tools_action.php')), dlg(page).locator('[data-cp-confirm-ok]').click()]);
    const ran = posts.filter((p) => p.url === '/tools_action.php');
    assert.equal(ran.length, 1); assert.equal(ran[0].body.action_id, 'gallery-restart-spooler'); assert.equal(ran[0].body.confirm, '1');
    assert.equal(await isOpen(page), false);
    posts.length = 0;
    await Promise.all([page.waitForRequest((r) => r.url().endsWith('/tools_action.php')), tool('Disk space').locator('button').click()]);
    assert.equal(await isOpen(page), false, 'a check that needs no confirmation runs at once');
    assert.equal(posts.filter((p) => p.url === '/tools_action.php')[0].body.confirm, '0');
    assert.deepEqual(native, [], 'the browser\'s own confirm box was never used');
    await context.close();
  }

  // ---- the Mac and Linux page: the same dialog, by the same rules (P16 slice 1)
  {
    const { context, page, posts, native } = await open(1440, 1);
    const mac = await computerId(page, "Dr. Patel's laptop");
    const linux = await computerId(page, 'Backup appliance');
    const asking = (p) => p.locator('form[data-cp-confirm]').evaluateAll((list) => list.map((f) => (f.querySelector('input[name=action]') || {}).value));
    const disclosure = (p, summary) => p.locator('details.ep-disclosure', { has: p.locator('summary', { hasText: summary }) });

    await page.goto(base + '/native_device.php?id=' + mac + '&tab=details');
    assert.equal(await page.locator('[data-ep-confirm]').count(), 0, 'no form asks with the browser box');
    assert.ok(await page.evaluate(() => [...document.querySelectorAll('form')].every((f) => document.getElementById('cp-confirm').compareDocumentPosition(f) & Node.DOCUMENT_POSITION_FOLLOWING)), 'the dialog and its script come before every form');
    assert.deepEqual(await asking(page), ['archive'], 'on a Mac, Remove is the form that asks');
    await disclosure(page, 'Remove from Milepost').evaluate((d) => { d.open = true; });
    const remove = page.locator('form[data-cp-confirm] button', { hasText: 'Remove this computer' });
    posts.length = 0;
    await remove.click();
    assert.equal(await isOpen(page), true, 'the dialog opens');
    assert.deepEqual(posts, [], 'and nothing is sent');
    assert.equal(await dlg(page).locator('h2').innerText(), 'Remove this computer from Milepost?');
    assert.equal(await dlg(page).locator('p strong').innerText(), "Dr. Patel's laptop", 'it names the computer');
    assert.match(await dlg(page).locator('p').first().innerText(), /Cedar Ridge Dental/, 'and its client');
    assert.equal(await dlg(page).locator('.cp-confirm-body').innerText(), 'Milepost will stop showing and monitoring it here. Its history is kept.');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').innerText(), 'Remove computer');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').getAttribute('class'), 'btn-danger');
    assert.equal(await focusText(page), 'Cancel', 'what cannot be undone starts on Cancel');
    await page.keyboard.press('Escape');
    assert.equal(await isOpen(page), false, 'Escape closes it');
    assert.equal(await focusText(page), 'Remove this computer', 'focus is back on the button');
    await remove.click();
    await dlg(page).locator('.ep-close').click();
    assert.equal(await isOpen(page), false, 'the close button closes it');
    await remove.click();
    const drawer = await dlg(page).boundingBox();
    await page.mouse.click(drawer.x + 8, drawer.y + drawer.height - 8);   // the drawer's own padding
    assert.equal(await isOpen(page), true, 'a click on the drawer\'s own padding does not close it');
    await page.mouse.click(40, 450);                       // the dimmed page, left of the drawer
    assert.equal(await isOpen(page), false, 'a click on the dimmed page closes it');
    assert.deepEqual(posts, [], 'none of those sent anything');

    // the page's own review drawers still open as before, and are not asked about a second time
    await page.goto(base + '/native_device.php?id=' + mac);
    const runMenu = page.locator('.cp-actions > details', { has: page.locator('summary', { hasText: 'Run a tool' }) });
    await runMenu.locator('summary').click();
    await runMenu.locator('button', { hasText: 'Collect recent logs' }).click();
    assert.equal(await page.locator('#ep-dialog-logs').evaluate((d) => d.open), true, 'a review drawer opens');
    assert.equal(await isOpen(page), false, 'and the question is not shown with it');
    await page.keyboard.press('Escape');

    // Linux: Revoke access asks the same way; the dialog's button sends the form once, as it always sent it
    await page.goto(base + '/native_device.php?id=' + linux + '&tab=details');
    assert.deepEqual(await asking(page), ['archive', 'reset_token'], 'on Linux, Remove and Revoke access ask');
    await disclosure(page, 'Revoke agent access').evaluate((d) => { d.open = true; });
    posts.length = 0;
    await page.locator('form[data-cp-confirm] button', { hasText: 'Revoke access' }).click();
    assert.equal(await isOpen(page), true);
    assert.equal(await dlg(page).locator('h2').innerText(), "Revoke this Linux agent's access?");
    assert.equal(await dlg(page).locator('p strong').innerText(), 'Backup appliance');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').innerText(), 'Revoke access');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').getAttribute('class'), 'btn-danger');
    assert.equal(await focusText(page), 'Cancel', 'what cannot be undone starts on Cancel');
    assert.deepEqual(posts, []);
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('/agent.php?id=' + linux)), dlg(page).locator('[data-cp-confirm-ok]').click()]);
    await page.waitForLoadState('load');
    const sent = posts.filter((p) => p.url.startsWith('/agent.php'));
    assert.equal(sent.length, 1, 'the form is sent once');
    assert.equal(sent[0].body.action, 'reset_token');
    assert.deepEqual(Object.keys(sent[0].body).sort(), ['action', 'csrf'], 'and nothing the form did not have');
    assert.deepEqual(native, [], 'the browser\'s own confirm box was never used');
    await context.close();
  }

  // ---- a browser without <dialog>: the question is still asked, with the browser's own box
  {
    const { context, page, posts, native } = await open(1440, 1, () => { HTMLDialogElement.prototype.showModal = undefined; });
    const front = await computerId(page, 'Front desk 1');
    await page.goto(base + '/agent.php?id=' + front + '&tab=scripts');
    posts.length = 0;
    await page.locator('#ws-panel-scripts form button', { hasText: 'Run script' }).click();
    await page.waitForTimeout(300);
    assert.equal(native.length, 1, 'the browser asks');
    assert.match(native[0], /^Run this saved script on this computer now\?\n\nIt runs on the next check-in\.$/);
    assert.deepEqual(posts.filter((p) => p.url.startsWith('/agent.php')), [], 'declined: nothing is sent');
    page.__answer = 'accept';
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('/agent.php')), page.locator('#ws-panel-scripts form button', { hasText: 'Run script' }).click()]);
    assert.equal(posts.filter((p) => p.url.startsWith('/agent.php')).length, 1, 'accepted: sent once');
    // the Mac page asks once, in the browser's box: endpoint.js no longer asks a second time
    const mac = await computerId(page, "Dr. Patel's laptop");
    await page.goto(base + '/native_device.php?id=' + mac + '&tab=details');
    await page.locator('details.ep-disclosure', { has: page.locator('summary', { hasText: 'Remove from Milepost' }) }).evaluate((d) => { d.open = true; });
    page.__answer = 'dismiss'; native.length = 0; posts.length = 0;
    await page.locator('form[data-cp-confirm] button', { hasText: 'Remove this computer' }).click();
    await page.waitForTimeout(300);
    assert.deepEqual(native, ['Remove this computer from Milepost?\n\nMilepost will stop showing and monitoring it here. Its history is kept.'], 'asked once, with the same words');
    assert.deepEqual(posts.filter((p) => p.url.startsWith('/agent.php')), [], 'declined: nothing is sent');
    await context.close();
  }

  // ---- <dialog> but no form.requestSubmit() (Safari 15.4 to 15.6): the browser's own box asks, inside the
  // submit event, so the pressed button is still the one sent (form.submit() would drop it)
  {
    const { context, page, posts, native } = await open(1440, 1, () => { HTMLFormElement.prototype.requestSubmit = undefined; });
    const front = await computerId(page, 'Front desk 1');
    await page.goto(base + '/agent.php?id=' + front + '&tab=scripts');
    const runForm = page.locator('#ws-panel-scripts form');
    await runForm.evaluate((f) => { const b = f.querySelector('button'); b.name = 'pressed'; b.value = 'run-button'; });
    posts.length = 0;
    await runForm.locator('button', { hasText: 'Run script' }).click();
    await page.waitForTimeout(300);
    assert.equal(await isOpen(page), false, 'the drawer is not used');
    assert.equal(native.length, 1, 'the browser asks, once');
    assert.deepEqual(posts.filter((p) => p.url.startsWith('/agent.php')), [], 'declined: nothing is sent');
    page.__answer = 'accept';
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('/agent.php')), runForm.locator('button', { hasText: 'Run script' }).click()]);
    const sent = posts.filter((p) => p.url.startsWith('/agent.php'));
    assert.equal(sent.length, 1, 'accepted: sent once');
    assert.equal(sent[0].body.pressed, 'run-button', 'with the button that was pressed');
    await context.close();
  }

  // ---- a phone
  {
    const { context, page, posts } = await open(390, 1);
    const front = await computerId(page, 'Front desk 1');
    await page.goto(base + '/agent.php?id=' + front + '&tab=scripts');
    await page.locator('#ws-panel-scripts form button', { hasText: 'Run script' }).click();
    const box = await dlg(page).boundingBox();
    assert.ok(box.x >= 0 && box.x + box.width <= 391, 'the dialog is on the screen');
    for (const b of await dlg(page).locator('.ep-drawer-actions button').all()) assert.ok((await b.boundingBox()).height >= 44, 'a 44px button');
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'no sideways scrolling');
    await dlg(page).locator('.ep-drawer-actions button', { hasText: 'Cancel' }).click();
    assert.deepEqual(posts.filter((p) => p.url.startsWith('/agent.php')), []);
    // the Mac page's question, on a phone
    const mac = await computerId(page, "Dr. Patel's laptop");
    await page.goto(base + '/native_device.php?id=' + mac + '&tab=details');
    await page.locator('details.ep-disclosure', { has: page.locator('summary', { hasText: 'Remove from Milepost' }) }).evaluate((d) => { d.open = true; });
    await page.locator('form[data-cp-confirm] button', { hasText: 'Remove this computer' }).click();
    const macBox = await dlg(page).boundingBox();
    assert.ok(macBox.x >= 0 && macBox.x + macBox.width <= 391, 'the Mac page\'s dialog is on the screen');
    for (const b of await dlg(page).locator('.ep-drawer-actions button').all()) assert.ok((await b.boundingBox()).height >= 44, 'a 44px button');
    await dlg(page).locator('.ep-drawer-actions button', { hasText: 'Cancel' }).click();
    assert.deepEqual(posts.filter((p) => p.url.startsWith('/agent.php')), []);
    await context.close();
  }

  assert.deepEqual(errors, []);
  console.log('PASS: the computer page asks in its own dialog: guarded forms are held and marked, with no inline confirm left; Cancel, close, Escape and the dimmed page send nothing and return focus; the dialog\'s button sends the form once, unchanged; what cannot be undone opens on Cancel with a red button; tools that need a confirmation are asked about and others run at once; the browser\'s box is used only where <dialog> is missing; a phone gets 44px buttons on screen; the Mac and Linux page asks in the same dialog by the same rules, and only once without <dialog>.');
} finally {
  await browser?.close();
  gallery.kill('SIGINT');
  await new Promise((r) => setTimeout(r, 800));
  try { gallery.kill(); } catch {}
  await rm(out, { recursive: true, force: true }).catch(() => {});
}
