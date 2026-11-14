/**
 * The shared in-page confirm dialog (assets/js/confirm.js, audit B P11) in a real browser, against the real
 * pages that use it in place of the browser's confirm box.
 *
 * Served by the screens gallery's own server (portal/tests/screens_gallery.mjs --serve) over its seeded
 * SQLite data. Every POST is answered by the test itself, so nothing is changed or sent anywhere.
 *
 * What it proves:
 *   - the dialog's script is in <head>, so it is listening before any form exists;
 *   - a form marked data-confirm is held: pressing its button opens the dialog and sends nothing;
 *   - Cancel, Escape, a click on the dimmed page and Enter on a dangerous question all close it, send
 *     nothing, and put focus back on the button that was pressed;
 *   - the dialog's own button sends the form once, as the form always sent it (same fields, same button);
 *   - a yes is for one submission: if the browser stops it (a required field left empty), the next press asks again;
 *   - what deletes opens on Cancel with a red button; anything else opens on its own button, with Enter a yes;
 *   - the browser's own confirm box is never used, except in a browser without <dialog>, where it is, so
 *     the question is never skipped;
 *   - each converted page holds its marked forms and has no inline confirm() left;
 *   - on a phone the dialog is on the screen with 44px buttons.
 *
 * Run: NODE_PATH=<dir>/node_modules node portal/tests/confirm_dialog_browser_test.mjs
 * Port: MP_CONFIRM_DIALOG_PORT (default 18981).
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
const port = Number(process.env.MP_CONFIRM_DIALOG_PORT || 18981);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const base = 'http://127.0.0.1:' + port;
const out = await mkdtemp(path.join(os.tmpdir(), 'mp-confirm-dialog-'));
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

  async function open(width, init) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    if (init) await context.addInitScript(init);
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(width + ': ' + e.message));
    const posts = [], native = [];
    await page.goto(base + '/__gallery_signin.php?uid=1');
    // Every POST is recorded and answered here: nothing reaches the gallery's data.
    await page.route('**/*', (route) => {
      const r = route.request();
      if (r.method() !== 'POST') return route.continue();
      posts.push({ url: r.url().replace(base, ''), body: Object.fromEntries(new URLSearchParams(r.postData() || '')) });
      if (/_action\.php/.test(r.url())) return route.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true,"targets":2}' });
      return route.fulfill({ status: 200, contentType: 'text/html', body: '<!doctype html><title>sent</title>' });
    });
    page.on('dialog', async (d) => { native.push(d.message()); await (page.__answer === 'accept' ? d.accept(d.type() === 'prompt' ? d.defaultValue() : undefined) : d.dismiss()); });
    return { context, page, posts, native };
  }
  const dlg = (page) => page.locator('#mp-confirm');
  const isOpen = (page) => page.evaluate(() => { const d = document.getElementById('mp-confirm'); return Boolean(d && d.open); });
  const focusText = (page) => page.evaluate(() => (document.activeElement.textContent || '').trim());
  const okButton = (page) => dlg(page).locator('.mp-confirm-actions button').last();
  const cancelButton = (page) => dlg(page).locator('.mp-confirm-actions button', { hasText: 'Cancel' });
  const scheduleDelete = (page) => page.locator('form:has(input[name=action][value=schedule_delete])').first();
  async function showForm(page, form) {
    await form.evaluate((f) => { for (let up = f.parentElement; up; up = up.parentElement) if (up.tagName === 'DETAILS') up.open = true; });
  }
  async function pageChecks(page, file, minimum) {
    await page.goto(base + '/' + file);
    assert.ok(await page.evaluate(() => Boolean(document.head.querySelector('script[src*="assets/js/confirm.js"]')) && !document.head.querySelector('script[src*="assets/js/confirm.js"][defer], script[src*="assets/js/confirm.js"][async]')),
      file + ': the dialog script is in <head>, without defer');
    assert.equal(await page.locator('[onsubmit], [onclick]').evaluateAll((list) => list.filter((n) => /confirm(Enable)?\(/.test((n.getAttribute('onsubmit') || '') + (n.getAttribute('onclick') || ''))).length), 0, file + ': no inline confirm is left');
    const marked = await page.locator('form[data-confirm]').evaluateAll((list) => list.map((f) => ({
      title: f.getAttribute('data-confirm') || '', ok: f.getAttribute('data-confirm-ok') || '' })));
    assert.ok(marked.length >= minimum, file + ': at least ' + minimum + ' marked form(s), found ' + marked.length);
    for (const f of marked) assert.ok(/\?/.test(f.title) && f.ok.length > 2, file + ': each marked form asks a question and names its button: ' + JSON.stringify(f));
    return marked.length;
  }

  // ---- an administrator on Scripts and fixes
  {
    const { context, page, posts, native } = await open(1440);
    await pageChecks(page, 'automation.php', 3);
    const form = scheduleDelete(page);
    await showForm(page, form);
    const del = form.locator('button', { hasText: 'Delete' });
    await del.click();
    assert.equal(await isOpen(page), true, 'the dialog opens');
    assert.deepEqual(posts, [], 'and nothing is sent');
    assert.equal(await dlg(page).locator('h2').innerText(), 'Delete this scheduled task?');
    assert.equal(await dlg(page).locator('.mp-confirm-body').innerText(), 'It will not run again.');
    assert.equal(await okButton(page).innerText(), 'Delete task');
    assert.equal(await okButton(page).getAttribute('class'), 'btn-danger');
    assert.equal(await focusText(page), 'Cancel', 'what deletes starts on Cancel');
    assert.equal(await dlg(page).getAttribute('aria-labelledby'), 'mp-confirm-title');
    const radius = await dlg(page).evaluate((d) => getComputedStyle(d).borderTopLeftRadius);
    assert.equal(radius, '20px', 'the dialog has the 20px radius of DESIGN.md');
    await page.keyboard.press('Escape');
    assert.equal(await isOpen(page), false, 'Escape closes it');
    assert.equal(await focusText(page), 'Delete', 'focus is back on the button');
    await del.click();
    await cancelButton(page).click();
    assert.equal(await isOpen(page), false, 'Cancel closes it');
    await del.click();
    const box = await dlg(page).boundingBox();
    await page.mouse.click(box.x + 6, box.y + box.height - 6);   // the dialog's own padding, not the page
    assert.equal(await isOpen(page), true, 'a click on the dialog\'s own padding does not close it');
    await page.mouse.click(4, 4);                          // the dimmed page, outside the dialog
    assert.equal(await isOpen(page), false, 'a click on the dimmed page closes it');
    await del.click();
    await page.keyboard.press('Enter');                    // focus is on Cancel: Enter cancels
    assert.equal(await isOpen(page), false);
    assert.deepEqual(posts, [], 'none of those sent anything');
    assert.deepEqual(native, [], 'and the browser\'s own confirm box was not used');

    // the dialog's own button sends the form once, as it always sent it
    const fields = await form.evaluate((f) => Object.fromEntries(new FormData(f)));
    await del.click();
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST'), okButton(page).click()]);
    await page.waitForLoadState('load');
    assert.equal(posts.length, 1, 'the form is sent once');
    assert.ok(posts[0].url.startsWith('/automation.php'), 'to the page it always posted to: ' + posts[0].url);
    assert.deepEqual(posts[0].body, fields, 'with exactly the fields it had');
    assert.equal(posts[0].body.action, 'schedule_delete');
    assert.ok(posts[0].body.csrf.length >= 16, 'with its token');

    // a yes is for one submission: if the browser stops it (a required field left empty), the next press asks again
    await page.goto(base + '/automation.php');
    await showForm(page, scheduleDelete(page));
    await scheduleDelete(page).evaluate((f) => { const i = document.createElement('input'); i.name = 'note'; i.required = true; i.id = 'test-required'; f.insertBefore(i, f.querySelector('button')); });
    posts.length = 0;
    await page.locator('#test-required').fill('x');
    await scheduleDelete(page).locator('button', { hasText: 'Delete' }).click();
    assert.equal(await isOpen(page), true);
    await page.locator('#test-required').evaluate((i) => { i.value = ''; });        // emptied while the question is open
    await okButton(page).click();
    await page.waitForTimeout(300);
    assert.deepEqual(posts, [], 'the browser stopped the yes: nothing is sent');
    await page.locator('#test-required').fill('x');
    await scheduleDelete(page).locator('button', { hasText: 'Delete' }).click();
    assert.equal(await isOpen(page), true, 'and the next press asks again: the earlier yes is not kept');
    assert.deepEqual(posts, [], 'nothing is sent without a new yes');
    await page.keyboard.press('Escape');

    // a question that is not dangerous opens on its own button, and Enter is a yes; asking again replaces it
    const answers = page.evaluate(() => {
      window.__first = window.mpConfirm({ title: 'Turn this scheduled task on?', body: 'It can run.', ok: 'Turn on' });
      return window.__first;
    });
    await dlg(page).locator('h2', { hasText: 'Turn this scheduled task on?' }).waitFor();
    assert.equal(await okButton(page).getAttribute('class'), 'btn-primary');
    assert.equal(await focusText(page), 'Turn on', 'it starts on its own button');
    await page.keyboard.press('Enter');
    assert.equal(await answers, true, 'Enter on its own button is a yes');
    const replaced = await page.evaluate(async () => {
      const a = window.mpConfirm({ title: 'First?' });
      const b = window.mpConfirm({ title: 'Second?', danger: true });
      document.querySelector('#mp-confirm .mp-confirm-actions button').click();      // Cancel
      return [await a, await b];
    });
    assert.deepEqual(replaced, [false, false], 'a second question answers the first one no');

    // a question that asks for a line of text (the Script assistant's "Save to the script library"): it opens
    // in the field with the suggested text, Enter is a yes with what was typed, Escape is a no
    const named = page.evaluate(() => window.mpConfirm({ title: 'Save to the script library?', field: { label: 'Name', value: 'Clear temp files' }, ok: 'Save script' }));
    await dlg(page).locator('h2', { hasText: 'Save to the script library?' }).waitFor();
    assert.equal(await page.evaluate(() => document.activeElement.id), 'mp-confirm-input', 'it starts in the field');
    assert.equal(await page.locator('#mp-confirm-input').inputValue(), 'Clear temp files');
    assert.equal(await dlg(page).locator('.mp-confirm-field span').innerText(), 'Name');
    await page.locator('#mp-confirm-input').fill('Clear browser caches');
    await page.keyboard.press('Enter');
    assert.equal(await named, 'Clear browser caches', 'Enter is a yes with the typed text');
    const escaped = page.evaluate(() => window.mpConfirm({ title: 'Name it?', field: { label: 'Name' } }));
    await dlg(page).locator('h2', { hasText: 'Name it?' }).waitFor();
    await page.locator('#mp-confirm-input').fill('x');
    await page.keyboard.press('Escape');
    assert.equal(await escaped, false, 'Escape is a no');
    const careful = page.evaluate(() => window.mpConfirm({ title: 'Type the name to delete it?', field: { label: 'Name' }, danger: true }));
    await dlg(page).locator('h2', { hasText: 'Type the name to delete it?' }).waitFor();
    await page.locator('#mp-confirm-input').fill('x');
    await page.keyboard.press('Enter');
    assert.equal(await isOpen(page), true, 'Enter in the field of a dangerous question is not a yes');
    await okButton(page).click();
    assert.equal(await careful, 'x', 'only its own button is');
    assert.equal(await page.evaluate(async () => {
      const p = window.mpConfirm({ title: 'Plain?' });
      return [document.querySelector('#mp-confirm .mp-confirm-field').hidden, (document.querySelector('#mp-confirm .mp-confirm-actions button').click(), await p)];
    }).then((r) => r.join()), 'true,false', 'a question without a field hides it');
    assert.deepEqual(native, [], 'the browser\'s own confirm box was never used');
    await context.close();
  }

  // ---- Updates: the plan row's Stop and Delete ask in the dialog before anything is posted
  {
    const { context, page, posts, native } = await open(1440);
    await page.goto(base + '/patches.php?tab=plans');   // the plans are the Update plans tab of Updates
    const row = page.locator('#ro-list tbody tr').first();
    await row.locator('button').first().waitFor();
    // Stop and Delete sit under "More": open it only when the button is not already showing.
    const press = async (label) => {
      const b = row.locator('button', { hasText: label });
      if (!(await b.isVisible())) await row.locator('button.upd-more').click();
      await b.click();
    };
    await press('Delete');
    assert.equal(await isOpen(page), true, 'Delete plan asks first');
    assert.equal(await dlg(page).locator('h2').innerText(), 'Delete this plan?');
    assert.equal(await okButton(page).innerText(), 'Delete plan');
    assert.equal(await okButton(page).getAttribute('class'), 'btn-danger');
    assert.equal(await focusText(page), 'Cancel');
    await page.keyboard.press('Escape');
    assert.deepEqual(posts, [], 'Escape: nothing is posted');
    await press('Stop');
    assert.equal(await dlg(page).locator('h2').innerText(), 'Stop this plan?');
    assert.equal(await okButton(page).getAttribute('class'), 'btn-primary', 'stopping is not red: it can be started again');
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('patches_action.php')), okButton(page).click()]);
    assert.equal(posts.length, 1, 'a yes posts once');
    assert.equal(posts[0].body.action, 'rollout_status'); assert.equal(posts[0].body.to, 'halted');
    assert.deepEqual(native, [], 'the browser\'s own boxes are not used');
    await context.close();
  }

  // ---- Alerts: deleting an alert rule asks in the dialog before anything is posted
  {
    const { context, page, posts, native } = await open(1440);
    await page.goto(base + '/alerts.php');
    await page.locator('#alert-settings-open').click();
    const del = page.locator('#rules-list button', { hasText: 'Delete' }).first();
    await del.waitFor();
    await del.click();
    assert.equal(await isOpen(page), true, 'Delete rule asks first');
    assert.equal(await dlg(page).locator('h2').innerText(), 'Delete this alert rule?');
    assert.equal(await okButton(page).innerText(), 'Delete rule');
    assert.equal(await okButton(page).getAttribute('class'), 'btn-danger');
    assert.equal(await focusText(page), 'Cancel');
    await page.keyboard.press('Escape');
    assert.deepEqual(posts, [], 'Escape: nothing is posted');
    await del.click();
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST' && r.url().includes('alerts_action.php')), okButton(page).click()]);
    assert.equal(posts.length, 1, 'a yes posts once');
    assert.equal(posts[0].body.action, 'rule_delete');
    assert.ok(Number(posts[0].body.policy_id) > 0 && !('client' in posts[0].body), 'with the rule, and no client');
    assert.deepEqual(native, [], 'the browser\'s own boxes are not used');
    await context.close();
  }

  // ---- the other converted pages hold their marked forms
  {
    const { context, page, posts, native } = await open(1440);
    for (const [file, minimum] of [['software.php', 1], ['tenants.php', 1], ['clients.php', 1], ['network.php', 0], ['unifi_account.php', 0], ['branding.php', 0]]) {
      const count = await pageChecks(page, file, minimum);
      if (!count) continue;
      const first = page.locator('form[data-confirm]').first();
      const title = await first.getAttribute('data-confirm');
      await first.evaluate((f) => f.requestSubmit());
      assert.equal(await isOpen(page), true, file + ': the first marked form is held');
      assert.equal(await dlg(page).locator('h2').innerText(), title, file + ': with its own question');
      assert.equal(await okButton(page).innerText(), await first.getAttribute('data-confirm-ok'));
      await page.keyboard.press('Escape');
      assert.equal(await isOpen(page), false);
    }
    assert.deepEqual(posts, [], 'nothing was sent');
    assert.deepEqual(native, [], 'and the browser\'s own confirm box was not used');
    await context.close();
  }

  // ---- a browser without <dialog>: its own confirm box asks, once, so the question is never skipped
  {
    const { context, page, posts, native } = await open(1440, () => { delete window.HTMLDialogElement; delete HTMLElement.prototype.showModal; });
    await page.goto(base + '/automation.php');
    await showForm(page, scheduleDelete(page));
    page.__answer = 'dismiss';
    await scheduleDelete(page).locator('button', { hasText: 'Delete' }).click();
    await page.waitForTimeout(300);
    assert.equal(native.length, 1, 'the browser asked once');
    assert.equal(native[0], 'Delete this scheduled task?\n\nIt will not run again.');
    assert.deepEqual(posts, [], 'a no sends nothing');
    page.__answer = 'accept';
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST'), scheduleDelete(page).locator('button', { hasText: 'Delete' }).click()]);
    await page.waitForLoadState('load');
    assert.equal(native.length, 2, 'and asked once more for the second press');
    assert.equal(posts.length, 1, 'a yes sends it once');
    assert.equal(posts[0].body.action, 'schedule_delete');
    // a question with a field is asked with the browser's own prompt box: a no is false, a yes the text
    // (back on a real page first: the yes above left the browser on this test's own "sent" page)
    await page.goto(base + '/automation.php');
    page.__answer = 'dismiss';
    assert.equal(await page.evaluate(() => window.mpConfirm({ title: 'Name it?', field: { label: 'Name', value: 'A' } })), false);
    page.__answer = 'accept';
    assert.equal(await page.evaluate(() => window.mpConfirm({ title: 'Name it?', field: { label: 'Name', value: 'A' } })), 'A');
    assert.equal(native.length, 4, 'each asked once');
    await context.close();
  }

  // ---- a browser with <dialog> but no form.requestSubmit() (Safari 15.4 to 15.6): after a yes in the
  // dialog the form would go by form.submit(), which drops the pressed button, so its own box asks instead,
  // inside the submit event, and the pressed button is sent
  {
    const { context, page, posts, native } = await open(1440, () => { HTMLFormElement.prototype.requestSubmit = undefined; });
    await page.goto(base + '/automation.php');
    await showForm(page, scheduleDelete(page));
    await scheduleDelete(page).evaluate((f) => { const b = f.querySelector('button'); b.name = 'pressed'; b.value = 'delete-button'; });
    page.__answer = 'dismiss';
    await scheduleDelete(page).locator('button', { hasText: 'Delete' }).click();
    await page.waitForTimeout(300);
    assert.equal(await page.locator('#mp-confirm').count(), 0, 'the in-page dialog is not used');
    assert.deepEqual(native, ['Delete this scheduled task?\n\nIt will not run again.'], 'the browser asks, once');
    assert.deepEqual(posts, [], 'a no sends nothing');
    page.__answer = 'accept';
    await Promise.all([page.waitForRequest((r) => r.method() === 'POST'), scheduleDelete(page).locator('button', { hasText: 'Delete' }).click()]);
    assert.equal(posts.length, 1, 'a yes sends it once');
    assert.equal(posts[0].body.pressed, 'delete-button', 'with the button that was pressed');
    assert.equal(posts[0].body.action, 'schedule_delete');
    await context.close();
  }

  // ---- a phone: the dialog is on the screen, with 44px buttons
  {
    const { context, page } = await open(390);
    await page.goto(base + '/automation.php');
    await showForm(page, scheduleDelete(page));
    await scheduleDelete(page).locator('button', { hasText: 'Delete' }).click();
    const box = await dlg(page).boundingBox();
    assert.ok(box && box.x >= 0 && box.x + box.width <= 390 && box.y >= 0 && box.y + box.height <= 900, 'the dialog is on the screen: ' + JSON.stringify(box));
    for (const b of await dlg(page).locator('.mp-confirm-actions button').all()) {
      const r = await b.boundingBox();
      assert.ok(r.height >= 44, 'each button is at least 44px tall: ' + r.height);
    }
    await context.close();
  }

  assert.deepEqual(errors, [], 'no page errors');
  console.log('PASS confirm dialog: Scripts and fixes, the other converted pages, no-<dialog> fallback, phone');
} catch (e) {
  console.error(log.slice(-2000));
  throw e;
} finally {
  if (browser) await browser.close();
  gallery.kill();
  await rm(out, { recursive: true, force: true });
}
