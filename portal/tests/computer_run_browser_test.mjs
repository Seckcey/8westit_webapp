/**
 * The computer page's Run tab (agent.php) in a real browser, against the real page: tools with a Run
 * button that is always in view, a result panel that says what happened and stays in view, and Recent
 * commands in plain columns.
 *
 * Served by the screens gallery's own server (portal/tests/screens_gallery.mjs --serve) over its seeded
 * SQLite data. No outside host is contacted. Names in the data are made up, and nothing is ever sent to
 * a computer. The gallery's data cannot run a tool, so where a case needs a run the test answers for the
 * server and says so: the run request (tools_action.php) and the job's progress (agent_jobs.php?job=).
 *
 * What it proves:
 *   - each tool is one row with its name, what it does, what kind it is and a button in view: "Run" for a
 *     plain check, "Run…" for a tool that asks first;
 *   - a plain check runs at once and sends the request it always sent; a tool that asks first opens the
 *     page's dialog, which also takes its parameters, and then sends them; Cancel sends nothing; for a tool
 *     that may interrupt work the dialog opens on Cancel and Enter in a field does nothing;
 *   - the result panel shows what ran, its state in words (Waiting, Running, Finished, Failed with the
 *     exit code), when it started and how long it took, and what came back; Copy and Close work;
 *   - on a wide screen the panel sits beside the tools while the Run tab is open; on a narrower one, and on
 *     other tabs, it stays in view at the foot of the window;
 *   - Recent commands: What ran, Status, Result, When and "View result", which opens the result in the
 *     panel; a row the page adds later has the same words, and a tool's own name;
 *   - the words: "Run command", when it will run, tools that cannot be loaded (with "Try again"), and an
 *     offline computer;
 *   - a phone: 44px buttons and no sideways scrolling.
 *
 * Run: NODE_PATH=<dir>/node_modules node portal/tests/computer_run_browser_test.mjs
 * Port: MP_COMPUTER_RUN_PORT (default 18981).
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
const port = Number(process.env.MP_COMPUTER_RUN_PORT || 18981);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const base = 'http://127.0.0.1:' + port;
const out = await mkdtemp(path.join(os.tmpdir(), 'mp-computer-run-'));
let browser, log = '';
const errors = [];

const gallery = spawn(process.execPath, [path.join(here, 'screens_gallery.mjs'), '--serve', '--out', out],
  { env: { ...process.env, MP_GALLERY_PORT: String(port) }, stdio: ['ignore', 'pipe', 'pipe'] });
gallery.stdout.on('data', (v) => { log += v; });
gallery.stderr.on('data', (v) => { log += v; });

const utc = (date) => date.toISOString().slice(0, 19).replace('T', ' ');   // the way the server writes a time

try {
  for (let i = 0; i < 900 && !/sign in:/.test(log); i++) await new Promise((r) => setTimeout(r, 200));
  assert.match(log, /sign in:/, 'the screens gallery server started: ' + log.slice(-800));
  browser = await chromium.launch({ headless: true });

  async function open(width, uid, options = {}) {
    const context = await browser.newContext({ viewport: { width, height: 900 }, ...options });
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(width + ': ' + e.message));
    const posts = [];
    page.on('request', (r) => { if (r.method() === 'POST') posts.push({ url: r.url().replace(base, ''), body: Object.fromEntries(new URLSearchParams(r.postData() || '')) }); });
    await page.goto(base + '/__gallery_signin.php?uid=' + uid);
    return { context, page, posts };
  }
  async function computerId(page, name) {
    await page.goto(base + '/computers.php');
    const href = await page.locator('a.cl-name').filter({ hasText: name }).first().getAttribute('href');
    return Number(/id=(\d+)/.exec(href)[1]);
  }
  const texts = (locator) => locator.evaluateAll((list) => list.map((n) => n.innerText.replace(/\s+/g, ' ').trim()));
  const tool = (page, name) => page.locator('#qa-actions .tool-row', { hasText: name });
  const panel = (page) => page.locator('#qa-output-card');
  const tag = (page) => page.locator('#qa-out-tag').innerText();
  const dlg = (page) => page.locator('#cp-confirm');

  /** Test: answer for the server. The run request is accepted as job `jobId`; its progress is `steps`, one per read. */
  async function pretendRun(page, jobId, steps) {
    let read = 0;
    await page.route('**/tools_action.php', (route) => route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, job_id: jobId }) }));
    await page.route('**/agent_jobs.php?*job=' + jobId, (route) => {
      const step = steps[Math.min(read++, steps.length - 1)];
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, job: { id: jobId, job_type: 'powershell', action_name: null, ...step, running: ['queued', 'running'].includes(step.status) } }) });
    });
  }
  const stopPretending = async (page, jobId) => { await page.unroute('**/tools_action.php'); await page.unroute('**/agent_jobs.php?*job=' + jobId); };

  // ---- an administrator, a wide screen
  {
    const { context, page, posts } = await open(1440, 1, { permissions: ['clipboard-read', 'clipboard-write'] });
    const front = await computerId(page, 'Front desk 1');
    const files = await computerId(page, 'File server');
    const offline = await computerId(page, 'Operatory 2');
    const url = base + '/agent.php?id=' + front;

    // the tools: one row each, with a button in view
    await page.goto(url + '&tab=actions');
    await page.locator('#qa-actions .tool-row').first().waitFor();
    const rows = await page.locator('#qa-actions .tool-row').evaluateAll((list) => list.map((r) => ({
      name: r.querySelector('.tool-name').textContent, desc: (r.querySelector('.tool-desc') || {}).textContent || '',
      kind: r.querySelector('.tag').textContent, button: r.querySelector('button').textContent, label: r.querySelector('button').getAttribute('aria-label'),
      height: Math.round(r.getBoundingClientRect().height) })));
    const byName = Object.fromEntries(rows.map((r) => [r.name, r]));
    assert.deepEqual(Object.keys(byName).sort(), ['Clear the DNS cache', 'Disk space', 'Last boot time', 'Restart the print spooler', 'Sign out the current person']);
    assert.equal(byName['Disk space'].kind, 'Checks only'); assert.equal(byName['Clear the DNS cache'].kind, 'Changes this computer');
    assert.equal(byName['Sign out the current person'].kind, 'Admin only');
    assert.equal(byName['Disk space'].button, 'Run', 'a plain check runs at once'); assert.equal(byName['Disk space'].label, 'Run Disk space');
    assert.equal(byName['Restart the print spooler'].button, 'Run…', 'a tool that asks first says so'); assert.equal(byName['Sign out the current person'].button, 'Run…');
    assert.equal(byName['Disk space'].desc, 'List fixed drives with used and free space.');
    assert.ok(rows.every((r) => r.height >= 52), 'rows are at least 52px: ' + rows.map((r) => r.height).join(','));
    assert.equal(await page.locator('#qa-actions .tool-row button:visible').count(), rows.length, 'every Run button is in view, none behind a disclosure');
    assert.equal(await page.locator('#qa-actions details, #qa-actions input, #qa-actions select').count(), 0, 'no disclosure and no field in the list');
    assert.equal(await panel(page).isVisible(), false);

    // a plain check: runs at once, sends what it always sent; the panel follows it to the end
    const started = new Date(Date.now() - 2000), ended = new Date(started.getTime() + 38000);
    await pretendRun(page, 990001, [
      { status: 'queued', exit_code: null, output: '', created_at: utc(started), finished_at: null },
      { status: 'running', exit_code: null, output: 'Checking C:', created_at: utc(started), finished_at: null },
      { status: 'done', exit_code: 0, output: 'C:  476 GB  185 GB free', created_at: utc(started), finished_at: utc(ended) },
    ]);
    posts.length = 0;
    await tool(page, 'Disk space').locator('button').click();
    await panel(page).waitFor();
    assert.equal(await dlg(page).evaluate((d) => d.open), false, 'no question for a plain check');
    assert.equal(await page.locator('#qa-out-title').innerText(), 'Disk space');
    await page.locator('#qa-out-tag', { hasText: 'Waiting' }).waitFor();
    assert.equal(await page.locator('#qa-output').innerText(), 'Waiting for this computer to check in…');
    await page.locator('#qa-out-tag', { hasText: 'Running' }).waitFor();
    assert.equal(await page.locator('#qa-output').innerText(), 'Checking C:');
    await page.locator('#qa-out-tag', { hasText: 'Finished' }).waitFor();
    assert.equal(await page.locator('#qa-out-tag').getAttribute('class'), 'tag tag-done');
    assert.match(await page.locator('#qa-out-when').innerText(), /^today, \d{1,2}:\d{2} (am|pm), took 38 seconds$/, 'when it started, and how long it took');
    assert.equal(await page.locator('#qa-output').innerText(), 'C:  476 GB  185 GB free');
    assert.equal(await page.locator('#qa-out-late').isVisible(), false);
    const sent = posts.filter((p) => p.url === '/tools_action.php');
    assert.equal(sent.length, 1, 'one request');
    assert.deepEqual(Object.keys(sent[0].body).sort(), ['action', 'action_id', 'agent_id', 'confirm', 'csrf', 'params'], 'the same fields as before');
    assert.equal(sent[0].body.action, 'run'); assert.equal(sent[0].body.action_id, 'gallery-disk-space'); assert.equal(Number(sent[0].body.agent_id), front);
    assert.equal(sent[0].body.confirm, '0'); assert.equal(sent[0].body.params, '{}');
    // beside the tools on a wide screen, in view
    assert.equal(await page.locator('[data-run-layout]').getAttribute('class'), 'run-layout is-docked');
    const toolsBox = await page.locator('#ws-panel-actions').boundingBox(), panelBox = await panel(page).boundingBox();
    assert.ok(panelBox.x >= toolsBox.x + toolsBox.width, 'the panel is to the right of the tools');
    assert.ok(panelBox.y >= 0 && panelBox.y < 900, 'and in view');
    // Copy and Close
    await page.locator('#qa-panel-copy').click();
    assert.equal(await page.evaluate(() => navigator.clipboard.readText()), 'C:  476 GB  185 GB free');
    await page.locator('.mp-toast', { hasText: 'Copied' }).waitFor();
    await page.locator('#qa-panel-hide').click();
    assert.equal(await panel(page).isVisible(), false);
    assert.equal(await page.locator('[data-run-layout]').getAttribute('class'), 'run-layout', 'closing gives the room back');
    await stopPretending(page, 990001);

    // a run that fails says so, with the exit code
    await pretendRun(page, 990002, [{ status: 'error', exit_code: 3, output: 'Access is denied.', created_at: utc(started), finished_at: utc(new Date(started.getTime() + 125000)) }]);
    await tool(page, 'Last boot time').locator('button').click();
    await page.locator('#qa-out-tag', { hasText: 'Failed (exit code 3)' }).waitFor();
    assert.equal(await page.locator('#qa-out-tag').getAttribute('class'), 'tag tag-sev-critical');
    assert.match(await page.locator('#qa-out-when').innerText(), /, took 2 minutes$/);
    assert.equal(await page.locator('#qa-output').getAttribute('class'), 'mp-code qa-err');
    await stopPretending(page, 990002);
    // a request the server turns down is said as it is
    await page.route('**/tools_action.php', (route) => route.fulfill({ contentType: 'application/json', body: '{"ok":false,"error":"This computer cannot run that tool."}' }));
    await tool(page, 'Disk space').locator('button').click();
    await page.locator('#qa-output', { hasText: 'This computer cannot run that tool.' }).waitFor();
    assert.equal(await tag(page), 'Failed'); assert.equal(await page.locator('#qa-out-when').innerText(), '');
    await page.unroute('**/tools_action.php');
    await page.locator('#qa-panel-hide').click();

    // a tool that asks first: the page's dialog, then the same request with confirm=1; Cancel sends nothing
    await pretendRun(page, 990003, [{ status: 'done', exit_code: 0, output: '', created_at: utc(started), finished_at: utc(new Date(started.getTime() + 1000)) }]);
    posts.length = 0;
    await tool(page, 'Restart the print spooler').locator('button').click();
    assert.equal(await dlg(page).evaluate((d) => d.open), true);
    assert.equal(await dlg(page).locator('h2').innerText(), 'Run "Restart the print spooler" on this computer now?');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').innerText(), 'Run on this computer');
    assert.equal(await dlg(page).locator('#cp-confirm-fields').isVisible(), false, 'no fields for a tool without parameters');
    await dlg(page).locator('.ep-drawer-actions button', { hasText: 'Cancel' }).click();
    assert.deepEqual(posts, [], 'Cancel: nothing is sent');
    assert.equal(await panel(page).isVisible(), false);
    await tool(page, 'Restart the print spooler').locator('button').click();
    await dlg(page).locator('[data-cp-confirm-ok]').click();
    await page.locator('#qa-out-tag', { hasText: 'Finished' }).waitFor();
    assert.equal(await page.locator('#qa-output').innerText(), 'Nothing was printed.');
    assert.match(await page.locator('#qa-out-when').innerText(), /, took 1 second$/);
    const asked = posts.filter((p) => p.url === '/tools_action.php');
    assert.equal(asked.length, 1); assert.equal(asked[0].body.confirm, '1'); assert.equal(asked[0].body.params, '{}'); assert.equal(asked[0].body.action_id, 'gallery-restart-spooler');
    await stopPretending(page, 990003);
    await page.locator('#qa-panel-hide').click();

    // a tool with parameters: the dialog asks for them (test: the tools list is given a tool that takes three)
    await page.route('**/tools_data.php', async (route) => {
      const real = await route.fetch(), data = await real.json();
      for (const a of data.actions) if (a.id === 'gallery-flush-dns') a.params = [
        { name: 'host', label: 'Address', type: 'string', enum: null, required: true },
        { name: 'count', label: 'How many times', type: 'integer', enum: null, required: false },
        { name: 'mode', label: 'Mode <b>bold</b>', type: 'string', enum: ['quick', 'full'], required: false }];
      await route.fulfill({ response: real, json: data });
    });
    await page.goto(url + '&tab=actions');
    await tool(page, 'Clear the DNS cache').waitFor();
    assert.equal(await tool(page, 'Clear the DNS cache').locator('button').innerText(), 'Run…', 'a tool with parameters asks first');
    await pretendRun(page, 990004, [{ status: 'queued', exit_code: null, output: '', created_at: utc(new Date()), finished_at: null }]);
    posts.length = 0;
    await tool(page, 'Clear the DNS cache').locator('button').click();
    assert.equal(await dlg(page).evaluate((d) => d.open), true);
    assert.deepEqual(await dlg(page).locator('#cp-confirm-fields label').evaluateAll((list) => list.map((l) => l.firstChild.textContent)), ['Address', 'How many times', 'Mode <b>bold</b>'], 'a field for each parameter, its label as text');
    assert.equal(await dlg(page).locator('#cp-confirm-fields b').count(), 0, 'a label is never markup');
    assert.deepEqual(await dlg(page).locator('#cp-confirm-fields :is(input, select)').evaluateAll((list) => list.map((i) => i.tagName + ':' + (i.type || ''))), ['INPUT:text', 'INPUT:number', 'SELECT:select-one']);
    assert.equal(await page.evaluate(() => document.activeElement.name), 'host', 'focus starts on the first field');
    await dlg(page).locator('input[name=host]').fill('fileserver.example.test');
    await dlg(page).locator('input[name=count]').fill('3');
    await dlg(page).locator('select[name=mode]').selectOption('full');
    await dlg(page).locator('input[name=count]').press('Enter');                  // Enter in a field is a yes
    await page.locator('#qa-out-tag', { hasText: 'Waiting' }).waitFor();
    const withParams = posts.filter((p) => p.url === '/tools_action.php');
    assert.equal(withParams.length, 1);
    assert.deepEqual(JSON.parse(withParams[0].body.params), { host: 'fileserver.example.test', count: '3', mode: 'full' }, 'the parameters go as they always went');
    assert.equal(withParams[0].body.confirm, '0', 'confirm still says what the tool requires');
    await stopPretending(page, 990004);
    await page.unroute('**/tools_data.php');
    await page.locator('#qa-panel-hide').click();

    // a tool that may interrupt work, with a parameter: the dialog opens on Cancel, and Enter in its field
    // does nothing; its own button is the only yes (test: one tool is given that kind and a parameter)
    await page.route('**/tools_data.php', async (route) => {
      const real = await route.fetch(), data = await real.json();
      for (const a of data.actions) if (a.id === 'gallery-sign-out') { a.tier = 'destructive'; a.params = [{ name: 'reason', label: 'Reason', type: 'string', enum: null, required: true }]; }
      await route.fulfill({ response: real, json: data });
    });
    await page.goto(url + '&tab=actions');
    await tool(page, 'Sign out the current person').waitFor();
    assert.equal(await tool(page, 'Sign out the current person').locator('.tag').innerText(), 'May interrupt work');
    await pretendRun(page, 990005, [{ status: 'queued', exit_code: null, output: '', created_at: utc(new Date()), finished_at: null }]);
    posts.length = 0;
    await tool(page, 'Sign out the current person').locator('button').click();
    assert.equal(await dlg(page).evaluate((d) => d.open), true);
    assert.equal(await page.evaluate(() => document.activeElement.textContent.trim()), 'Cancel', 'it opens on Cancel, fields or not');
    assert.equal(await dlg(page).locator('[data-cp-confirm-ok]').getAttribute('class'), 'btn-danger');
    await dlg(page).locator('input[name=reason]').fill('Left signed in overnight');
    await dlg(page).locator('input[name=reason]').press('Enter');
    await page.waitForTimeout(300);
    assert.equal(await dlg(page).evaluate((d) => d.open), true, 'Enter in the field does not answer');
    assert.deepEqual(posts.filter((p) => p.url === '/tools_action.php'), [], 'and nothing is sent');
    assert.equal(await dlg(page).locator('input[name=reason]').inputValue(), 'Left signed in overnight', 'what was typed is kept');
    await dlg(page).locator('[data-cp-confirm-ok]').click();
    await page.locator('#qa-out-tag', { hasText: 'Waiting' }).waitFor();
    const careful = posts.filter((p) => p.url === '/tools_action.php');
    assert.equal(careful.length, 1, 'its own button is the yes');
    assert.deepEqual(JSON.parse(careful[0].body.params), { reason: 'Left signed in overnight' }); assert.equal(careful[0].body.confirm, '1');
    await stopPretending(page, 990005);
    await page.unroute('**/tools_data.php');
    await page.locator('#qa-panel-hide').click();

    // the list cannot be loaded: it says so, and "Try again" loads it
    await page.route('**/tools_data.php', (route) => route.fulfill({ status: 500, contentType: 'text/plain', body: 'unavailable' }));
    await page.goto(url + '&tab=actions');
    await page.locator('#qa-actions', { hasText: 'Tools could not be loaded.' }).waitFor();
    await page.unroute('**/tools_data.php');
    await page.locator('#qa-actions button', { hasText: 'Try again' }).click();
    await page.locator('#qa-actions .tool-row').first().waitFor();
    assert.equal(await page.locator('#qa-actions .tool-row').count(), 5);
    assert.equal(await page.locator('[data-cp-tools] button').count(), 5, 'and the head\'s menu has each tool once');

    // the head's menu shows a tool's row, with focus on its Run button; it runs nothing
    posts.length = 0;
    await page.locator('.cp-actions > details', { has: page.locator('summary', { hasText: 'Run a tool' }) }).locator('summary').click();
    await page.locator('[data-cp-tools] button', { hasText: 'Last boot time' }).click();
    assert.equal(await page.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Run Last boot time');
    assert.equal(await tool(page, 'Last boot time').evaluate((r) => r.classList.contains('is-target')), true, 'the row is pointed out');
    assert.deepEqual(posts, []);

    // the words around the command form
    assert.equal(await page.locator('#ws-panel-console form button').innerText(), 'Run command');
    assert.equal(await page.locator('#ws-panel-console form p').innerText(), 'Runs with full system rights the next time this computer checks in, usually within a minute.');

    // Recent commands: plain columns, and the result one press away, in the panel
    await page.goto(base + '/agent.php?id=' + files + '&tab=console');
    const table = page.locator('.jobs-table');
    assert.deepEqual(await texts(table.locator('thead th')), ['What ran', 'Status', 'Result', 'When', '']);
    assert.equal(await table.locator('thead th').last().getAttribute('aria-label'), 'Open the result');
    const first = table.locator('tbody tr').first();
    const cells = await texts(first.locator('td'));
    assert.equal(cells[0], 'Saved script'); assert.equal(cells[1], 'Failed'); assert.equal(cells[2], 'Failed (exit code 1)');
    assert.match(cells[3], /^(today, \d{1,2}:\d{2} (am|pm)|[A-Z][a-z]{2} \d{1,2}, \d{1,2}:\d{2} (am|pm))$/, 'when, on a clock: ' + cells[3]);
    assert.equal(cells[4], 'View result');
    assert.equal(await table.locator('details, pre').count(), 0, 'the table holds no output');
    await first.locator('[data-job-result]').click();
    await page.locator('#qa-out-tag', { hasText: 'Failed (exit code 1)' }).waitFor();
    assert.equal(await page.locator('#qa-out-title').innerText(), 'Saved script');
    assert.match(await page.locator('#qa-output').innerText(), /Print Spooler/);
    assert.match(await page.locator('#qa-out-when').innerText(), /, took \d+ (second|seconds|minute|minutes)$/);
    assert.equal(await page.locator('[data-run-layout]').getAttribute('class'), 'run-layout is-docked', 'Recent commands is on the Run tab: the panel is beside it');

    // a row the page adds later has the same words, and a tool's own name (test: the job list gains one job)
    const jobList = '**/agent_jobs.php?id=' + files;
    await page.route(jobList, async (route) => {
      const real = await route.fetch(), data = await real.json();
      data.jobs.unshift({ id: 990010, job_type: 'powershell', status: 'done', exit_code: 0, output: 'ok', action_name: 'Disk space', created_at: utc(new Date()), finished_at: utc(new Date()), running: false });
      if (data.jobs[1]) data.jobs[1].action_name = 'Restart the print spooler';
      await route.fulfill({ response: real, json: data });
    });
    await page.goto(base + '/agent.php?id=' + files + '&tab=console');
    await table.locator('tr[data-job="990010"]').waitFor({ timeout: 15000 });
    const added = await texts(table.locator('tr[data-job="990010"] td'));
    assert.equal(added[0], 'Disk space', 'a tool\'s own name'); assert.equal(added[1], 'Finished'); assert.equal(added[2], 'No error');
    assert.match(added[3], /^today, \d{1,2}:\d{2} (am|pm)$/); assert.equal(added[4], 'View result');
    assert.equal((await texts(table.locator('tbody tr').nth(1).locator('td')))[0], 'Restart the print spooler', 'a row already there takes the tool\'s name from the same read');
    await page.unroute(jobList);

    // on another tab the panel does not take half the page: it stays in view at the foot of the window
    await page.goto(base + '/agent.php?id=' + files + '&tab=timeline');
    await page.locator('[data-tl-list] .ws-tl-link', { hasText: 'View result' }).first().click();
    await page.locator('#qa-out-tag', { hasText: 'Failed (exit code 1)' }).waitFor();
    assert.equal(await page.locator('[data-run-layout]').getAttribute('class'), 'run-layout');
    const foot = await panel(page).boundingBox();
    assert.ok(foot.y + foot.height <= 901 && foot.y >= 0, 'the panel is in view');

    // an offline computer: what you run will wait
    await page.goto(base + '/agent.php?id=' + offline + '&tab=actions');
    assert.equal(await page.locator('.cp-run-note').innerText(), 'This computer is offline. Anything you run will wait until it checks in.');
    await page.goto(url + '&tab=actions');
    assert.equal(await page.locator('.cp-run-note').count(), 0);
    await context.close();
  }

  // ---- a narrower screen: the panel is under the page, in view; a phone: 44px, nothing sideways
  {
    const { context, page } = await open(1000, 1);
    const files = await computerId(page, 'File server');
    await page.goto(base + '/agent.php?id=' + files + '&tab=actions');
    await page.locator('#qa-actions .tool-row').first().waitFor();
    await page.locator('.jobs-table [data-job-result]').first().click();
    await page.locator('#qa-out-when:not(:empty)').waitFor();
    const toolsBox = await page.locator('#ws-panel-actions').boundingBox(), panelBox = await panel(page).boundingBox();
    assert.ok(panelBox.x < toolsBox.x + toolsBox.width, 'not beside the tools at this width');
    assert.ok(panelBox.y + panelBox.height <= 901, 'in view at the foot of the window');
    await context.close();
  }
  {
    const { context, page } = await open(390, 2);
    const files = await computerId(page, 'File server');
    await page.goto(base + '/agent.php?id=' + files + '&tab=actions');
    await page.locator('#qa-actions .tool-row').first().waitFor();
    assert.deepEqual(await texts(page.locator('#qa-actions .tool-row .tool-name')), ['Disk space', 'Last boot time', 'Clear the DNS cache', 'Restart the print spooler'], 'a technician\'s tools');
    for (const b of await page.locator('#qa-actions .tool-row button').all()) assert.ok((await b.boundingBox()).height >= 44, 'a 44px Run button');
    await page.locator('.jobs-table [data-job-result]').first().scrollIntoViewIfNeeded();
    assert.ok((await page.locator('.jobs-table [data-job-result]').first().boundingBox()).height >= 44);
    await page.locator('.jobs-table [data-job-result]').first().click();
    await page.locator('#qa-out-when:not(:empty)').waitFor();
    for (const b of await page.locator('#qa-output-card .qa-panel-buttons button').all()) assert.ok((await b.boundingBox()).height >= 44);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'no sideways scrolling');
    await context.close();
  }

  assert.deepEqual(errors, []);
  console.log('PASS: the Run tab: one row per tool with a Run button in view; a plain check runs at once with the request it always sent; a tool that asks first opens the dialog, which takes its parameters; the result panel says Waiting, Running, Finished or Failed with the exit code, when and how long, beside the tools on a wide screen and in view elsewhere; Copy and Close; Recent commands in plain columns with View result; rows added later match; tools that cannot load say so; an offline computer says so; a phone gets 44px buttons and no sideways scroll.');
} finally {
  await browser?.close();
  gallery.kill('SIGINT');
  await new Promise((r) => setTimeout(r, 800));
  try { gallery.kill(); } catch {}
  await rm(out, { recursive: true, force: true }).catch(() => {});
}
