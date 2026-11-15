/**
 * One address for every computer (P16 slice 5), in a real browser.
 *
 * Runs the REAL portal in the screens gallery's server (portal/tests/screens_gallery.mjs --serve: PHP's built-in
 * server, a throwaway SQLite database, made-up people and computers). Nothing leaves the machine.
 *
 * It proves:
 *   - a Mac and a Linux computer open at agent.php, for an administrator and a technician, in each of the five
 *     sections, with the strict headers of a page that holds secrets (no-store, no-referrer, a policy that names no
 *     other address and lets scripts connect to this site only), and the browser blocks nothing on them: no
 *     securitypolicyviolation event at all (the recorder is checked first, on a blocked image);
 *   - a made-up platform, operating system or role in the address changes nothing: the stored platform decides;
 *   - a Windows computer keeps its own headers, unchanged;
 *   - a GET of native_device.php goes on to agent.php with only the id, a known section, a positive job number
 *     and a known part of a section: never to another address;
 *   - a POST to native_device.php that fails, and a question to Westy, still answer with the page and the same
 *     strict headers.
 *
 * Run: NODE_PATH=<dir>/node_modules MP_REQUIRE_PLAYWRIGHT=1 node portal/tests/computer_entry_browser_test.mjs
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
let chromium;
try { ({ chromium } = require('playwright')); } catch (error) {
  if (process.env.MP_REQUIRE_PLAYWRIGHT === '1' || process.env.GITHUB_ACTIONS === 'true') throw error;
  console.log('SKIP computer entry browser: Playwright is not installed');
  process.exit(0);
}
const here = path.dirname(fileURLToPath(import.meta.url));
const port = Number(process.env.MP_COMPUTER_ENTRY_PORT || 18983);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const base = 'http://127.0.0.1:' + port;
const out = await mkdtemp(path.join(os.tmpdir(), 'mp-computer-entry-'));
let browser, log = '';
const errors = [];

const gallery = spawn(process.execPath, [path.join(here, 'screens_gallery.mjs'), '--serve', '--out', out],
  { env: { ...process.env, MP_GALLERY_PORT: String(port) }, stdio: ['ignore', 'pipe', 'pipe'] });
gallery.stdout.on('data', (v) => { log += v; });
gallery.stderr.on('data', (v) => { log += v; });

// The Mac and Linux page: the head's read-only checks are forms that post to native_device.php.
const NATIVE = '.cp-actions form[action^="native_device.php"]';
const SECTIONS = ['overview', 'software', 'run', 'activity', 'details'];
// The strict page's policy: what render.php sends for a secret page that may poll this site.
function strict(headers, what) {
  const csp = headers['content-security-policy'] || '';
  assert.match(csp, /default-src 'self'/, what + ': ' + csp);
  assert.match(csp, /connect-src 'self'(;|$)/, what + ': scripts connect to this site only: ' + csp);
  assert.doesNotMatch(csp, /https?:\/\/|wss?:\/\//, what + ': the policy names no other address: ' + csp);
  assert.match(headers['cache-control'] || '', /no-store/, what + ': not stored');
  assert.equal(headers['referrer-policy'], 'no-referrer', what + ': no referrer');
}

try {
  for (let i = 0; i < 600 && !/sign in:/.test(log); i++) await new Promise((r) => setTimeout(r, 200));
  assert.match(log, /sign in:/, 'the screens gallery server started: ' + log.slice(-800));
  browser = await chromium.launch({ headless: true });

  async function open(uid) {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    // every policy violation the browser reports, from the first moment of each page
    await context.addInitScript(() => {
      window.__csp = [];
      document.addEventListener('securitypolicyviolation', (e) => { window.__csp.push(e.violatedDirective + ' ' + e.blockedURI); }, true);
    });
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(uid + ': ' + e.message));
    const r = await context.request.get(base + '/__gallery_signin.php?uid=' + uid);
    assert.equal(r.status(), 200, 'signed in as ' + uid);
    return { context, page };
  }
  async function computerId(page, name) {
    await page.goto(base + '/computers.php');
    const href = await page.locator('a.cl-name').filter({ hasText: name }).first().getAttribute('href');
    return Number(/id=(\d+)/.exec(href)[1]);
  }
  // Open a page, let its scripts start, and return what the browser blocked.
  async function visit(page, url) {
    const response = await page.goto(base + url);
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(300);
    return { response, blocked: await page.evaluate(() => window.__csp.slice()) };
  }

  const { context, page } = await open(1);
  const mac = await computerId(page, "Dr. Patel's laptop");
  const linux = await computerId(page, 'Backup appliance');
  const windows = await computerId(page, 'Front desk 1');

  // 0. The recorder works: an image from another address on the strict page is blocked and reported.
  await visit(page, '/agent.php?id=' + mac);
  await page.evaluate(() => { const i = new Image(); i.src = 'https://blocked.example.invalid/x.png'; document.body.appendChild(i); });
  await page.waitForFunction(() => window.__csp.length > 0, null, { timeout: 5000 });
  assert.match((await page.evaluate(() => window.__csp))[0], /^img-src https:\/\/blocked\.example\.invalid/);
  console.log('  ok  the recorder sees a blocked image on the strict page');

  // 1. Mac and Linux, every section, administrator and technician: the page at agent.php, nothing blocked.
  const tech = await open(2);
  for (const [who, p] of [['administrator', page], ['technician', tech.page]]) {
    for (const [kind, id] of [['Mac', mac], ['Linux', linux]]) {
      for (const tab of SECTIONS) {
        const url = '/agent.php?id=' + id + '&tab=' + tab;
        const { response, blocked } = await visit(p, url);
        const what = who + ', ' + kind + ', ' + tab;
        assert.equal(response.status(), 200, what);
        assert.equal(new URL(p.url()).pathname, '/agent.php', what + ': stays at agent.php');
        strict(response.headers(), what);
        assert.ok(await p.locator(NATIVE).count() > 0, what + ': the Mac and Linux page (its checks post to native_device.php)');
        assert.deepEqual(blocked, [], what + ': the browser blocked nothing');
      }
    }
  }
  console.log('  ok  a Mac and a Linux computer open at agent.php in all five sections, strict headers, nothing blocked (administrator and technician)');

  // 2. A made-up platform, system or role in the address changes nothing.
  {
    const { response } = await visit(page, '/agent.php?id=' + mac + '&platform=windows&os=windows&role=viewer&tab[]=run');
    strict(response.headers(), 'made-up values');
    assert.ok(await page.locator(NATIVE).count() > 0, 'still the Mac page');
  }
  console.log('  ok  values in the address do not choose the page: the stored platform does');

  // 3. Windows keeps its own headers.
  {
    const { response } = await visit(page, '/agent.php?id=' + windows);
    const csp = response.headers()['content-security-policy'] || '';
    assert.match(csp, /https:\/\/westy\.8westit\.com/, 'the Windows page keeps its own policy: ' + csp);
    assert.notEqual(response.headers()['referrer-policy'], 'no-referrer', 'and its own referrer rule');
    assert.equal(await page.locator(NATIVE).count(), 0, 'and its own page');
  }
  console.log('  ok  a Windows computer keeps its own page and headers');

  // 4. A GET of native_device.php goes to agent.php, with nothing but the id, a known section, a job and a part.
  const moves = [
    ['?id=' + mac, 'agent.php?id=' + mac],
    ['?id=' + mac + '&tab=run', 'agent.php?id=' + mac + '&tab=run'],
    ['?id=' + mac + '&tab=services', 'agent.php?id=' + mac + '&tab=run#services'],
    ['?id=' + linux + '&tab=performance', 'agent.php?id=' + linux + '&tab=details#performance'],
    ['?id=' + mac + '&tab=activity&job=42', 'agent.php?id=' + mac + '&tab=activity&job=42'],
    ['?id=' + mac + '&tab=%2F%2Fevil.example&next=https%3A%2F%2Fevil.example&job=0x1', 'agent.php?id=' + mac],
    ['?id=' + mac + '&tab=run%0D%0ALocation:%20https://evil.example&job=-5', 'agent.php?id=' + mac],
  ];
  for (const [query, to] of moves) {
    const r = await context.request.get(base + '/native_device.php' + query, { maxRedirects: 0 });
    assert.equal(r.status(), 302, query);
    assert.equal(r.headers().location, to, query + ' goes to ' + to);
  }
  {
    const { response } = await visit(page, '/native_device.php?id=' + mac + '&tab=activity');
    assert.equal(new URL(page.url()).pathname + new URL(page.url()).search, '/agent.php?id=' + mac + '&tab=activity', 'an old address lands at agent.php');
    strict(response.headers(), 'after the move');
  }
  console.log('  ok  native_device.php sends a GET to agent.php with only known values');

  // 5. POSTs that answer with the page keep the strict headers: one that fails, and a question to Westy.
  {
    await visit(page, '/agent.php?id=' + mac + '&tab=run');
    const csrf = await page.locator('form[action^="native_device.php"] input[name="csrf"]').first().inputValue();
    assert.ok(csrf.length > 10, 'the page\'s forms post to native_device.php with their token');
    const failed = await context.request.post(base + '/native_device.php?id=' + mac,
      { form: { csrf, operation: 'not_an_operation', request_key: 'k-' + Date.now() }, maxRedirects: 0 });
    assert.equal(failed.status(), 200, 'a failed request answers with the page');
    strict(failed.headers(), 'a failed POST');
    assert.match(await failed.text(), /<div class="ep-notice" role="status">/, 'and says why');
    const westy = await context.request.post(base + '/native_device.php?id=' + mac,
      { form: { csrf, action: 'westy_advice', problem: 'The Mac is slow after an update.', preview_key: 'none' }, maxRedirects: 0 });
    assert.equal(westy.status(), 200, 'a question to Westy answers with the page');
    strict(westy.headers(), 'a Westy question');
    const refused = await context.request.post(base + '/native_device.php?id=' + mac, { form: { csrf: 'wrong', operation: 'diagnostics' }, maxRedirects: 0 });
    assert.equal(refused.status(), 403, 'a POST without the token is still refused');
  }
  console.log('  ok  a failed POST and a Westy question still answer with the strict headers; a POST without the token is refused');

  await tech.context.close();
  await context.close();
  assert.deepEqual(errors, [], 'no script error');
  console.log('  ok  no script error');
  console.log('\nComputer entry browser: all checks passed');
} finally {
  if (browser) await browser.close();
  gallery.kill();
  await rm(out, { recursive: true, force: true });
}
