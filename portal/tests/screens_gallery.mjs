/**
 * Milepost screens gallery — every signed-in screen, rendered with a made-up MSP, saved as PNGs.
 * TEST TOOLING ONLY: nothing here is deployed, and nothing reaches MySQL, an agent, a provider or
 * production.
 *
 * How it works (the same approach as the portal browser tests):
 *   1. Copy portal/lib, portal/public and portal/resources into a temporary folder.
 *   2. Build a SQLite database from db/schema.sql + db/migrations (screens_gallery_db.php) and fill
 *      three copies with screens_gallery_seed.php: "full" (a working day), "empty" and "first_run".
 *   3. In the COPY only: point db() at that SQLite file through a small MySQL-dialect shim, write a
 *      throwaway config.php (sample config, features on, every outside URL made unreachable), and
 *      add a synthetic sign-in page for the two seeded people. Production code is otherwise unchanged.
 *   4. Serve the copy with PHP's built-in server and visit every screen with Playwright (Chromium) as
 *      the administrator and, where the page lets them in, the technician: 1440x900 light, 1440x900
 *      dark and 390x844 light, full page. Requests to any other host are blocked.
 *   5. Write <out>/<screen>__<role>__<state>__<viewport>-<theme>.png, manifest.json (status, title,
 *      console and page errors, PHP errors and refused SQL per screenshot), summary.md and index.html.
 *
 * Run it (Playwright 1.62.0 + Chromium, PHP 8.3 with pdo_sqlite):
 *   NODE_PATH=<dir>/node_modules node portal/tests/screens_gallery.mjs --out <folder>
 * Options:
 *   --out <dir>        where the gallery goes (default: <tmp>/milepost-screens-gallery)
 *   --only a.php,b.php render just these screens
 *   --views desktop-light,desktop-dark,mobile-light   pick viewports (default all three)
 *   --serve            build the copy, print the URL and keep serving (no screenshots)
 * Environment: MP_PHP_BINARY (php), MP_GALLERY_PORT (18990), MP_GALLERY_KEEP=1 keeps the temp copy.
 *
 * Exit code: 0 when the gallery was produced, even if some screens failed (those are findings and
 * are listed in summary.md); non-zero only when the gallery itself could not run.
 */
import { spawn, spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { cp, mkdir, mkdtemp, readFile, readdir, realpath, rm, stat, writeFile, copyFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const argv = process.argv.slice(2);
const arg = (name, fallback = null) => {
  const i = argv.indexOf(name);
  return i >= 0 && argv[i + 1] && !argv[i + 1].startsWith('--') ? argv[i + 1] : fallback;
};
const PORTAL = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PHP = process.env.MP_PHP_BINARY || 'php';
const PORT = Number(process.env.MP_GALLERY_PORT || 18990);
const BASE = `http://127.0.0.1:${PORT}`;
const OUT = path.resolve(arg('--out', path.join(os.tmpdir(), 'milepost-screens-gallery')));
const ONLY = (arg('--only', '') || '').split(',').map((s) => s.trim()).filter(Boolean);
const SERVE = argv.includes('--serve');
const VIEWS = [
  { key: 'desktop-light', width: 1440, height: 900, theme: 'light' },
  { key: 'desktop-dark', width: 1440, height: 900, theme: 'dark' },
  { key: 'mobile-light', width: 390, height: 844, theme: 'light' },
].filter((v) => !arg('--views') || arg('--views').split(',').includes(v.key));

// The two seeded people (screens_gallery_seed.php).
const ROLES = { admin: 1, tech: 2 };

/**
 * Files in portal/public that are not screens a signed-in person looks at. Everything else in
 * portal/public/*.php is treated as a screen, so a new page shows up in the gallery by itself.
 */
const SKIP = {
  'agent_jobs.php': 'JSON endpoint (job list for the device page)',
  'agent_live.php': 'JSON endpoint (live device status)',
  'agent_timeline.php': 'JSON endpoint (device timeline)',
  'agent_update_policy.php': 'form action (POST-only, redirects back)',
  'alerts_action.php': 'JSON action endpoint',
  'alerts_data.php': 'JSON endpoint (alerts table data)',
  'assistant_action.php': 'JSON action endpoint',
  'attention_action.php': 'form action (POST-only, redirects back)',
  'audit_export.php': 'file download (CSV)',
  'bitdefender_provision.php': 'form action (POST-only, redirects to the review page)',
  'compliance_export.php': 'file download (compliance export)',
  'download.php': 'file download (agent installer)',
  'installer_artifact.php': 'file download (installer artifact for agents)',
  'installer_enrollment.php': 'JSON endpoint for installers',
  'installer_manifest.php': 'JSON endpoint for installers',
  'installer_patched.php': 'file download (installer)',
  'job_status.php': 'JSON endpoint (job status polling)',
  'linux-install.php': 'shell script download for the Linux installer',
  'logout.php': 'action (signs out and redirects)',
  'mac-install.php': 'shell script download for the macOS installer',
  'metrics_history.php': 'JSON endpoint (metric charts)',
  'noc_data.php': 'JSON endpoint (NOC wall data)',
  'onboarding_state.php': 'JSON endpoint (setup-guide state)',
  'palette_data.php': 'JSON endpoint (command palette)',
  'patches_action.php': 'JSON action endpoint',
  'patches_data.php': 'JSON endpoint (updates table data)',
  'patches_export.php': 'file download (CSV)',
  'snmp_interface_history_data.php': 'JSON endpoint (interface charts)',
  'status.php': 'JSON health endpoint',
  'suite_client_company.php': 'HMAC-signed suite service endpoint',
  'tenant-brand-logo.php': 'image endpoint (tenant logo)',
  'terminal_action.php': 'JSON action endpoint',
  'terminal_open.php': 'JSON action endpoint',
  'tools_action.php': 'JSON action endpoint',
  'tools_data.php': 'JSON endpoint (quick actions)',
  'westy_feedback_export.php': 'file download (CSV)',
  'westy_feedback_scope.php': 'JSON endpoint',
  // Form steps: these pages are the answer to a submitted form, so a plain visit cannot show them.
  'script_library_import.php': 'form step: shown only as the answer to a submitted import (GET answers 405)',
  'script_library_publish.php': 'form step: shown only as the answer to a submitted publish (GET answers 405)',
  'script_library_upgrade.php': 'form step: shown only as the answer to a submitted replacement (GET answers 405)',
  'script_library_withdraw.php': 'form step: shown only as the answer to a submitted withdrawal (GET answers 405)',
  'script_library_publish_review.php': 'form step: review page that needs the one-time review token a publish request creates (GET answers 400)',
  'script_library_upgrade_review.php': 'form step: review page that needs the one-time review token a replacement request creates (GET answers 400)',
  'bitdefender_provision_review.php': 'form step: review page that needs the operation reference bitdefender_provision.php creates (GET answers 404)',
};

/** Screens that need something the gallery cannot provide: captured anyway, reported apart from failures. */
const NEEDS = {
  'suite_customer_metadata.php': 'needs an 8 West ID (suite) session; the gallery signs in locally, so the editor answers 503',
};

/** Screens that are reached signed out. */
const PUBLIC_SCREENS = ['login.php', 'setup.php', 'password_reset.php'];

/**
 * Per-screen query strings and extra states. `{agent.online}` style tokens are filled from the
 * seed's output. Screens not listed render as /<file> with state "default".
 */
const SCREEN_STATES = {
  'agent.php': [
    { state: 'online', query: 'id={agent.online_windows}' },
    { state: 'offline', query: 'id={agent.offline_windows}' },
    { state: 'server-disk-full', query: 'id={agent.server}' },
    { state: 'never-checked-in', query: 'id={agent.never}' },
    { state: 'failed-script-run', query: 'id={agent.fs}&tab=console', openDetails: true },
    { state: 'activity', query: 'id={agent.online_windows}&tab=timeline' },
  ],
  'native_device.php': [
    { state: 'mac', query: 'id={agent.mac}' },
    { state: 'linux', query: 'id={agent.linux}' },
  ],
  'remote.php': [{ state: 'default', query: 'id={agent.online_windows}' }],
  'terminal.php': [{ state: 'default', query: 'id={agent.online_windows}' }],
  'policy_preview.php': [{ state: 'default', query: 'agent_id={agent.server}' }],
  'hardware_outcome.php': [{ state: 'default', query: 'id={agent.online_windows}' }],
  'client.php': [{ state: 'default', query: 'id=10' }],
  'client_report.php': [{ state: 'default', query: 'id=10' }],
  'customer_monitoring.php': [{ state: 'default', query: 'id=10' }],
  'unifi_network.php': [{ state: 'default', query: 'id=30' }],
  'network_integrations.php': [{ state: 'default', query: 'id=30' }],
  'clients.php': [{ state: 'default' }, { state: 'add-client', query: 'add=1' }],
  'deploy.php': [{ state: 'default' }],
  'westy_diag.php': [{ state: 'report', query: 'session=1' }],
  'westy_queue.php': [{ state: 'awaiting-approval', query: 'id=7e57a11e-0b5e-4c1a-9d2e-00000000a11e' }],
  'compliance_pack.php': [{ state: 'default', query: 'id=10' }],
  'setup.php': [],
  'suite_customer_metadata.php': [{ state: 'default', query: 'customer_id={client10.customer_id}' }],
  'mobile_devices.php': [{ state: 'default' }, { state: 'clinic', query: 'client=40' }],
  'security.php': [{ state: 'default' }],
  'work_queue.php': [{ state: 'default' }],
  'automation.php': [{ state: 'default' }],
};

/** Extra datasets: [screen, dataset, state]. */
const DATASET_STATES = [
  ['index.php', 'empty', 'empty-workspace'],
  ['clients.php', 'empty', 'empty-workspace'],
  ['computers.php', 'empty', 'empty-workspace'],
  ['work_queue.php', 'empty', 'empty-workspace'],
  ['index.php', 'first_run', 'first-run'],
  ['onboarding.php', 'first_run', 'first-run'],
  ['deploy.php', 'first_run', 'first-run'],
  ['setup.php', 'fresh_install', 'fresh-install'],
];

const log = (...a) => console.log('[gallery]', ...a);
const parent = await realpath(os.tmpdir());
const root = await mkdtemp(path.join(parent, 'mp-screens-gallery-'));
let server = null;
let browser = null;
let serverLog = '';

function runPhp(args, opts = {}) {
  const r = spawnSync(PHP, args, { encoding: 'utf8', ...opts });
  if (r.status !== 0) throw new Error(`php ${args.join(' ')} failed (${r.status}):\n${r.stdout}\n${r.stderr}`);
  return r.stdout;
}

async function prepareCopy() {
  for (const dir of ['lib', 'public', 'resources']) {
    await cp(path.join(PORTAL, dir), path.join(root, dir), { recursive: true });
  }
  await mkdir(path.join(root, 'config'));
  await mkdir(path.join(root, 'data'));
  await mkdir(path.join(root, 'gallery'));
  await mkdir(path.join(root, 'logs'));
  await copyFile(path.join(PORTAL, 'config', 'config.sample.php'), path.join(root, 'config', 'config.sample.php'));
  await copyFile(path.join(PORTAL, 'tests', 'screens_gallery_db.php'), path.join(root, 'gallery', 'db.php'));
  // Production's .user.ini sends errors to a server path; the copy logs to its own file instead.
  await rm(path.join(root, 'public', '.user.ini'), { force: true });

  // db() → the gallery SQLite file for the dataset this browser context asked for.
  const bootstrapFile = path.join(root, 'lib', 'bootstrap.php');
  const bootstrap = await readFile(bootstrapFile, 'utf8');
  const signature = /function db\(\): PDO\s*\{/;
  if (!signature.test(bootstrap)) throw new Error('lib/bootstrap.php no longer defines db() as expected; update screens_gallery.mjs');
  await writeFile(bootstrapFile, bootstrap.replace(signature, 'function mp_gallery_unused_mysql_db(): PDO\n{') + `
// ── screens gallery (temporary copy only) ──
require_once APP_ROOT . '/gallery/db.php';
function db(): PDO
{
    static $pdo = [];
    $set = (string)($_COOKIE['mp_gallery_dataset'] ?? 'full');
    if (!in_array($set, ['full', 'empty', 'first_run', 'fresh_install'], true)) $set = 'full';
    return $pdo[$set] ??= mp_gallery_pdo(APP_ROOT . '/data/' . $set . '.sqlite', APP_ROOT . '/data/information_schema.sqlite');
}
`);

  // Throwaway config: the sample config, features on, every outside service unreachable. Random keys
  // are made per run and written next to the copy's config only.
  const on = { enabled: true };
  const randomKey = (encoding = 'hex') => randomBytes(32).toString(encoding);
  const overrides = {
    db: { host: 'gallery-sqlite.invalid', name: 'gallery', user: 'gallery', pass: '', charset: 'utf8mb4' },
    app_secret: randomKey(),
    service_secret: randomKey(),
    base_url: BASE,
    force_https: false,
    tenancy: { mode: 'pool' },
    realtime: { enabled: false },
    suite_sso: { enabled: false },
    alerts: on, patch: on, winget: on, lan_discovery: on, unifi_network: on,
    automation: { enabled: true, scheduled_enabled: true },
    tools: on, terminal: on, vuln: on, compliance: on,
    mac_agent: on, linux_agent: on,
    network_snmp: { discovery_enabled: true, polling_enabled: true, interfaces_enabled: true, lldp_topology_enabled: true,
      allow_v2c: true, alerts_enabled: true, rules_enabled: true, credential_master_key_b64: randomKey('base64') },
    westy_queue: on, westy_workflow: on,
    // Westy and the script assistant answer from the portal's built-in test provider, never a real model.
    ai: { enabled: true, provider: 'stub', allow_stub: true, api_key: '' },
    // Bitdefender pages read the gateway at an unreachable address, so they show their real "cannot reach" states.
    security_gateway: { enabled: true, base_url: 'https://gallery-blocked.invalid', key_id: 'gallery-reader', hmac_secret: randomKey(), tenant_slugs: ['8west'], timeout_seconds: 1 },
  };
  await writeFile(path.join(root, 'config', 'gallery-overrides.json'), JSON.stringify(overrides, null, 2));
  await writeFile(path.join(root, 'config', 'config.php'), `<?php
$c = require __DIR__ . '/config.sample.php';
// Every absolute URL in the sample becomes unreachable: nothing the copy does can reach a real host.
array_walk_recursive($c, static function (&$v): void {
    if (is_string($v) && preg_match('~^(https?|wss?)://~i', $v)) $v = preg_replace('~^((?:https?|wss?)://)[^/]+~i', '$1gallery-blocked.invalid', $v);
});
return array_replace_recursive($c, json_decode((string)file_get_contents(__DIR__ . '/gallery-overrides.json'), true, 32, JSON_THROW_ON_ERROR));
`);

  // Synthetic sign-in for the seeded people only (the copy's public folder; never in the repo tree).
  await writeFile(path.join(root, 'public', '__gallery_signin.php'), `<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/auth.php';
$uid = (int)($_GET['uid'] ?? 0);
if (!in_array($uid, [${Object.values(ROLES).join(', ')}], true)) { http_response_code(400); exit('unknown gallery user'); }
session_start_secure();
session_regenerate_id(true);
$_SESSION = ['uid' => $uid, 'auth_origin' => 'local'];
header('Content-Type: text/plain; charset=utf-8');
echo 'signed in';
`);
}

async function buildData() {
  const report = JSON.parse(runPhp([path.join(root, 'gallery', 'db.php'), 'build', PORTAL, path.join(root, 'data', 'schema.sqlite'), path.join(root, 'data', 'information_schema.sqlite')]));
  log(`schema: ${report.tables} tables${report.notes.length ? `, notes: ${report.notes.join('; ')}` : ''}`);
  const seeds = {};
  for (const set of ['full', 'empty', 'first_run', 'fresh_install']) {
    seeds[set] = JSON.parse(runPhp([path.join(PORTAL, 'tests', 'screens_gallery_seed.php'), path.join(root, 'data', 'schema.sqlite'), path.join(root, 'data', `${set}.sqlite`), set]).trim().split('\n').pop());
  }
  return { schema: report, seeds };
}

async function startServer() {
  const phpLog = path.join(root, 'logs', 'php.log');
  server = spawn(PHP, [
    '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', `error_log=${phpLog}`, '-d', 'error_reporting=E_ALL',
    '-d', `session.save_path=${path.join(root, 'logs')}`, '-d', 'max_execution_time=60',
    '-S', `127.0.0.1:${PORT}`, '-t', path.join(root, 'public'),
  ], { cwd: root, stdio: ['ignore', 'ignore', 'pipe'], env: { ...process.env, MP_GALLERY_FAILURES: path.join(root, 'logs', 'sql-failures.jsonl') } });
  server.stderr.on('data', (d) => { serverLog += d; });
  for (let i = 0; i < 100; i++) {
    try { const r = await fetch(`${BASE}/login.php`); if (r.status < 500) return; } catch {}
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error(`PHP server did not start:\n${serverLog}`);
}

async function fileSize(file) { try { return (await stat(file)).size; } catch { return 0; } }
async function readFrom(file, offset) {
  try { const buf = await readFile(file); return buf.subarray(offset).toString('utf8'); } catch { return ''; }
}

async function screenList() {
  const files = (await readdir(path.join(PORTAL, 'public'))).filter((f) => f.endsWith('.php')).sort();
  const screens = files.filter((f) => !SKIP[f]);
  const skipped = files.filter((f) => SKIP[f]).map((f) => ({ file: f, reason: SKIP[f] }));
  for (const f of (await readdir(path.join(PORTAL, 'public', 'api'))).filter((x) => x.endsWith('.php')).sort()) {
    skipped.push({ file: `api/${f}`, reason: 'API endpoint (agent, service or JSON)' });
  }
  for (const d of ['assets']) skipped.push({ file: `${d}/`, reason: 'static assets' });
  for (const f of files.filter((x) => !x.endsWith('.php'))) skipped.push({ file: f, reason: 'not PHP' });
  return { screens: ONLY.length ? screens.filter((s) => ONLY.includes(s)) : screens, skipped };
}

function fill(query, seed) {
  return (query || '').replace(/\{([a-z0-9_.]+)\}/gi, (_, key) => {
    const v = key.split('.').reduce((o, k) => (o == null ? undefined : o[k]), seed);
    return v == null ? '' : String(v);
  });
}

async function signedInContext(role, view, dataset) {
  const context = await browser.newContext({
    viewport: { width: view.width, height: view.height }, colorScheme: view.theme, reducedMotion: 'reduce',
    deviceScaleFactor: 1, locale: 'en-US', timezoneId: 'UTC', isMobile: view.width < 768, hasTouch: view.width < 768,
  });
  await context.addCookies([{ name: 'mp_gallery_dataset', value: dataset, url: BASE }]);
  await context.addInitScript((theme) => { try { localStorage.setItem('mp-theme', theme); } catch {} }, view.theme);
  const blocked = [];
  await context.route('**/*', (route) => {
    const u = new URL(route.request().url());
    if (u.origin === BASE) return route.continue();
    blocked.push(u.origin + u.pathname);
    return route.abort('blockedbyclient');
  });
  if (role) {
    const r = await context.request.get(`${BASE}/__gallery_signin.php?uid=${ROLES[role]}`);
    if (r.status() !== 200) throw new Error(`synthetic sign-in failed for ${role}: ${r.status()} ${await r.text()}`);
  }
  return { context, blocked };
}

const manifest = { generated_at: new Date().toISOString(), base: BASE, commit: process.env.GITHUB_SHA || gitHead(), screens: [], skipped: [], shots: [] };
function gitHead() {
  const r = spawnSync('git', ['-C', PORTAL, 'rev-parse', 'HEAD'], { encoding: 'utf8' });
  return r.status === 0 ? r.stdout.trim() : null;
}

async function capture(ctx, { screen, role, state, dataset, view, query, openDetails }) {
  const name = `${screen.replace(/\.php$/, '')}__${role || 'signed-out'}__${state}__${view.key}`;
  const file = `${name}.png`;
  const url = `/${screen}${query ? `?${query}` : ''}`;
  const phpLog = path.join(root, 'logs', 'php.log');
  const sqlLog = path.join(root, 'logs', 'sql-failures.jsonl');
  const phpStart = await fileSize(phpLog);
  const sqlStart = await fileSize(sqlLog);
  const blockedStart = ctx.blocked.length;
  const page = await ctx.context.newPage();
  const consoleErrors = [];
  const pageErrors = [];
  const failedRequests = [];
  page.on('console', (m) => {
    if (m.type() !== 'error') return;
    const t = m.text();
    if (/ERR_BLOCKED_BY_CLIENT/.test(t)) return; // requests the gallery blocks on purpose (listed separately)
    consoleErrors.push(t);
  });
  page.on('pageerror', (e) => pageErrors.push(String(e && e.message || e)));
  const pendingBodies = [];
  page.on('response', (r) => {
    const u = new URL(r.url());
    if (u.origin !== BASE || r.status() < 400 || r.request().resourceType() === 'document') return;
    const item = { status: r.status(), method: r.request().method(), path: u.pathname + u.search, action: new URLSearchParams(r.request().postData() || '').get('action') || undefined };
    failedRequests.push(item);
    pendingBodies.push(r.text().then((t) => { item.body = t.replace(/\s+/g, ' ').slice(0, 300); }).catch(() => {}));
  });
  const entry = { file, screen, url, role: role || 'signed-out', state, dataset, viewport: `${view.width}x${view.height}`, theme: view.theme };
  try {
    const response = await page.goto(BASE + url, { waitUntil: 'load', timeout: 45000 });
    await page.waitForLoadState('networkidle', { timeout: 2500 }).catch(() => {});
    await page.evaluate(() => document.fonts && document.fonts.ready).catch(() => {});
    if (openDetails) { await page.evaluate(() => document.querySelectorAll('main details').forEach((d) => { d.open = true; })); await page.waitForTimeout(300); }
    const chain = [];
    for (let req = response?.request(); req; req = req.redirectedFrom()) chain.unshift(new URL(req.url()).pathname);
    entry.status = response ? response.status() : null;
    entry.final_path = new URL(page.url()).pathname + new URL(page.url()).search;
    entry.redirected = chain.length > 1 ? chain : undefined;
    entry.title = await page.title();
    await page.screenshot({ path: path.join(OUT, file), fullPage: true, animations: 'disabled', caret: 'hide', timeout: 60000 });
    const box = await page.evaluate(() => ({ w: document.documentElement.scrollWidth, h: document.documentElement.scrollHeight, iw: innerWidth }));
    entry.page_size = `${box.w}x${box.h}`;
    entry.horizontal_overflow = box.w > box.iw + 1;
  } catch (e) {
    entry.capture_error = String(e && e.message || e).split('\n')[0];
  }
  await Promise.all(pendingBodies);
  await page.close();
  await new Promise((r) => setTimeout(r, 50));
  entry.console_errors = consoleErrors;
  entry.page_errors = pageErrors;
  entry.failed_requests = failedRequests;
  entry.blocked_requests = [...new Set(ctx.blocked.slice(blockedStart))];
  entry.php_errors = (await readFrom(phpLog, phpStart)).split('\n').map((l) => l.replace(/^\[[^\]]+\]\s*/, '').trim()).filter(Boolean);
  entry.sql_refused = (await readFrom(sqlLog, sqlStart)).split('\n').filter(Boolean).map((l) => { try { return JSON.parse(l); } catch { return { error: l }; } });
  if (NEEDS[screen] && entry.status >= 400) entry.limitation = NEEDS[screen];
  entry.ok = !entry.capture_error && entry.status !== null && entry.status < 400 && entry.php_errors.every((l) => !/PHP (Fatal|Parse) error/.test(l));
  manifest.shots.push(entry);
  return entry;
}

function sqliteLimit(entry) {
  // A screen that fails only because SQLite refused MySQL-only SQL is reported as that, not as a bug.
  const fatal = entry.php_errors.find((l) => /PHP Fatal error/.test(l)) || '';
  if (entry.ok || !/gallery sqlite|SQLSTATE\[HY000\]/.test(fatal)) return null;
  return entry.sql_refused.length ? entry.sql_refused[entry.sql_refused.length - 1] : { error: fatal.slice(0, 300) };
}

async function main() {
  await mkdir(OUT, { recursive: true });
  for (const f of await readdir(OUT)) if (/\.(png|json|md|html)$/.test(f)) await rm(path.join(OUT, f));
  await prepareCopy();
  const data = await buildData();
  const seed = data.seeds.full;
  seed.client10 = { customer_id: '6a1b000a-0d1e-4a5b-9c2d-5ca1ab1e000a' };
  await startServer();
  log(`serving ${root} at ${BASE}`);
  if (SERVE) {
    log(`sign in: ${BASE}/__gallery_signin.php?uid=1 (administrator) or ?uid=2 (technician), then open any page`);
    await new Promise((resolve) => { process.once('SIGINT', resolve); process.once('SIGTERM', resolve); });
    return;
  }
  browser = await chromium.launch({ headless: true });
  const { screens, skipped } = await screenList();
  manifest.skipped = skipped;
  manifest.schema = data.schema;

  const jobs = [];
  for (const screen of screens) {
    const isPublic = PUBLIC_SCREENS.includes(screen);
    const states = (SCREEN_STATES[screen] || [{ state: 'default' }]).map((s) => ({ ...s, dataset: 'full' }));
    for (const [s, dataset, state] of DATASET_STATES) if (s === screen) states.push({ state, dataset, query: '' });
    manifest.screens.push({ screen, public: isPublic, states: states.map((s) => s.state) });
    for (const s of states) {
      for (const role of isPublic ? [null] : ['admin', 'tech']) jobs.push({ screen, role, ...s, query: fill(s.query, seed) });
    }
  }
  if (PUBLIC_SCREENS.some((s) => screens.includes(s))) {
    // The sign-in page as someone who has never signed in, and setup on an installed portal.
    jobs.push({ screen: 'password_reset.php', role: null, state: 'bad-link', dataset: 'full', query: 't=expired-gallery-link' });
  }

  const contexts = new Map();
  const techRefused = new Map();
  let n = 0;
  for (const view of VIEWS) {
    for (const job of jobs) {
      const key = `${job.role}|${view.key}|${job.dataset}`;
      if (job.role === 'tech') {
        const refusedKey = `${job.screen}|${job.state}`;
        if (techRefused.has(refusedKey)) continue;
      }
      if (!contexts.has(key)) contexts.set(key, await signedInContext(job.role, view, job.dataset));
      const entry = await capture(contexts.get(key), { ...job, view });
      n++;
      if (job.role === 'tech' && view === VIEWS[0]) {
        const refused = entry.status === 403 || entry.status === 401 || entry.status === 409 || (entry.redirected && /login\.php|index\.php/.test(entry.final_path) && !entry.url.startsWith(entry.final_path));
        if (refused) {
          techRefused.set(`${job.screen}|${job.state}`, entry.status);
          entry.tech_refused = true;
          entry.ok = true;
          await rm(path.join(OUT, entry.file), { force: true });
          entry.file = null;
        }
      }
      const flag = entry.tech_refused ? 'TECH' : entry.limitation ? 'NEED' : entry.ok ? (entry.console_errors.length || entry.page_errors.length ? 'WARN' : 'OK  ') : 'FAIL';
      log(`${flag} ${String(n).padStart(4)} ${entry.file || entry.url} ${entry.status ?? '-'}${entry.capture_error ? ` ${entry.capture_error}` : ''}`);
    }
    for (const [k, c] of [...contexts]) if (k.includes(`|${view.key}|`)) { await c.context.close(); contexts.delete(k); }
  }
  manifest.tech_refused = [...techRefused].map(([k, status]) => ({ screen: k.split('|')[0], state: k.split('|')[1], status }));
  for (const shot of manifest.shots) { const lim = sqliteLimit(shot); if (lim) shot.sqlite_limitation = lim; }

  await writeFile(path.join(OUT, 'manifest.json'), JSON.stringify(manifest, null, 2));
  await writeFile(path.join(OUT, 'summary.md'), summary());
  await writeFile(path.join(OUT, 'index.html'), contactSheet());
  log(`done: ${manifest.shots.length} screenshots in ${OUT}`);
}

function summary() {
  const shots = manifest.shots.filter((s) => !s.tech_refused);
  const failed = shots.filter((s) => !s.ok && !s.limitation);
  const limited = new Map(shots.filter((s) => s.limitation).map((s) => [s.screen, s.limitation]));
  const errs = shots.filter((s) => s.ok && (s.console_errors.length || s.page_errors.length || s.failed_requests.length));
  const php = shots.filter((s) => s.php_errors.length);
  const lines = [
    `# Milepost screens gallery`, '',
    `Commit \`${manifest.commit || 'unknown'}\` · ${shots.length} screenshots of ${manifest.screens.length} screens · ${failed.length} failed · ${manifest.skipped.length} files skipped`, '',
  ];
  if (failed.length) {
    lines.push('## Screens that did not render', '', '| Screen | Role | State | View | Status | Why |', '|---|---|---|---|---|---|');
    for (const s of failed) {
      const why = s.capture_error || (s.sqlite_limitation ? `SQLite cannot run this SQL: ${String(s.sqlite_limitation.error).slice(0, 160)}` : (s.php_errors.find((l) => /Fatal/.test(l)) || '').slice(0, 200)) || `HTTP ${s.status}`;
      lines.push(`| ${s.screen} | ${s.role} | ${s.state} | ${s.viewport} ${s.theme} | ${s.status ?? '-'} | ${why.replace(/\|/g, '\\|')} |`);
    }
    lines.push('');
  }
  if (limited.size) {
    lines.push('## Screens the gallery cannot fully show', '', ...[...limited].map(([screen, why]) => `- \`${screen}\`: ${why}`), '');
  }
  if (errs.length) {
    lines.push('## Console errors, page errors and failed requests', '');
    const seen = new Set();
    for (const s of errs) for (const e of [...s.page_errors.map((x) => `page error: ${x}`), ...s.console_errors.filter((x) => !/^Failed to load resource/.test(x)).map((x) => `console: ${x}`), ...s.failed_requests.map((r) => `request failed: ${r.status} ${r.method} ${r.path}${r.action ? ` (action ${r.action})` : ''}${r.body ? ` → ${r.body}` : ''}`)]) {
      const k = `${s.screen}|${e}`;
      if (seen.has(k)) continue;
      seen.add(k);
      lines.push(`- \`${s.screen}\` (${s.role}, ${s.state}): ${e.slice(0, 300)}`);
    }
    lines.push('');
  }
  if (php.length) {
    lines.push('## PHP warnings and errors', '');
    const seen = new Set();
    for (const s of php) for (const e of s.php_errors) {
      const k = `${s.screen}|${e}`;
      if (seen.has(k)) continue;
      seen.add(k);
      lines.push(`- \`${s.screen}\`: ${e.slice(0, 300)}`);
    }
    lines.push('');
  }
  if (manifest.tech_refused.length) {
    lines.push('## Screens the technician may not open (captured as administrator only)', '', [...new Set(manifest.tech_refused.map((t) => `\`${t.screen}\` (${t.status === 200 ? 'redirected away' : t.status})`))].join(', '), '');
  }
  lines.push('## Skipped files', '', '| File | Why |', '|---|---|', ...manifest.skipped.map((s) => `| ${s.file} | ${s.reason} |`), '');
  return lines.join('\n');
}

function contactSheet() {
  const esc = (s) => String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
  const groups = new Map();
  for (const s of manifest.shots.filter((x) => x.file)) {
    if (!groups.has(s.screen)) groups.set(s.screen, []);
    groups.get(s.screen).push(s);
  }
  const sections = [...groups].map(([screen, shots]) => `<section id="${esc(screen)}"><h2>${esc(screen)}</h2><div class="row">${shots.map((s) => `
    <figure class="${s.ok ? '' : 'bad'}${s.console_errors.length || s.page_errors.length ? ' warn' : ''}"><a href="${esc(s.file)}"><img loading="lazy" src="${esc(s.file)}" alt="${esc(s.file)}"></a>
    <figcaption>${esc(s.role)} · ${esc(s.state)} · ${esc(s.viewport)} ${esc(s.theme)} · ${esc(s.status ?? '-')}${s.title ? ` · ${esc(s.title)}` : ''}${s.page_errors.length + s.console_errors.length ? ` · ${s.page_errors.length + s.console_errors.length} errors` : ''}</figcaption></figure>`).join('')}</div></section>`).join('\n');
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Milepost screens gallery</title>
<style>:root{color-scheme:light dark;--bg:#f6f7f9;--fg:#18202b;--card:#fff;--line:#d9dee5}@media (prefers-color-scheme:dark){:root{--bg:#0f141b;--fg:#e6ebf2;--card:#18202b;--line:#2a3441}}
body{margin:0;padding:16px 24px;background:var(--bg);color:var(--fg);font:14px/1.4 system-ui,sans-serif}h1{font-size:20px}h2{font-size:16px;margin:28px 0 8px}
nav{columns:4 180px;font-size:13px}nav a{color:inherit}.row{display:flex;gap:12px;overflow-x:auto;padding-bottom:8px}
figure{margin:0;flex:0 0 auto;background:var(--card);border:1px solid var(--line);border-radius:8px;padding:6px;width:260px}figure.bad{border-color:#d33}figure.warn{border-color:#d9a400}
img{display:block;width:100%;height:220px;object-fit:cover;object-position:top;border-radius:4px}figcaption{font-size:12px;margin-top:6px;word-break:break-word}</style></head>
<body><h1>Milepost screens gallery</h1><p>Commit <code>${esc(manifest.commit)}</code> · ${manifest.shots.length} screenshots · generated ${esc(manifest.generated_at)} · red = did not render, yellow = console or page errors. Details in <a href="manifest.json">manifest.json</a> and <a href="summary.md">summary.md</a>.</p>
<nav>${[...groups.keys()].map((s) => `<a href="#${esc(s)}">${esc(s)}</a><br>`).join('')}</nav>${sections}</body></html>`;
}

try {
  await main();
} catch (e) {
  console.error('[gallery] could not produce the gallery:', e);
  if (serverLog) console.error(serverLog.slice(-4000));
  process.exitCode = 1;
} finally {
  if (browser) await browser.close();
  if (server) { server.kill(); await new Promise((r) => server.once('exit', r)); }
  if (process.env.MP_GALLERY_KEEP === '1') log(`kept temporary copy: ${root}`);
  else await rm(root, { recursive: true, force: true }).catch(() => {});
}
