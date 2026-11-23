/**
 * All computers in a real browser: filter, sort, grouping and the live status read.
 *
 * Serves the REAL computers.php, lib/computer_list.php, computers.css, computers.js and app.js from a
 * temporary folder. Layout, sign-in, tenancy, presence and update readers are synthetic; data is SQLite with
 * made-up names. status.php is a fixture whose answer the test changes, so it can show a computer coming
 * online, a person signing in, a connection becoming unavailable, and the server not answering.
 * Nothing leaves this machine and no real database, agent or provider is touched.
 *
 * Run: NODE_PATH=<dir>/node_modules node portal/tests/computer_list_browser_test.mjs
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, copyFile, cp, readFile, writeFile, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { copyPageHelp } from './help_browser_fixture.mjs';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const portal = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const root = await mkdtemp(path.join(os.tmpdir(), 'mp-computer-list-browser-'));
const port = Number(process.env.MP_COMPUTER_LIST_PORT || 18976);
assert.ok(Number.isInteger(port) && port >= 1024 && port <= 65535);
const base = 'http://127.0.0.1:' + port;
let server, browser, stderr = '';
const errors = [];

/* ── The synthetic shell: what lib/render.php and friends give the page, and nothing more. ── */
const fixture = `<?php
define('MP_ASSET_VER', 'test');
class TenantScopeMissing extends RuntimeException {}
class TenantNotScoped extends LogicException {}
function db(): PDO {
    static $db;
    if ($db) return $db;
    $fresh = !is_file(__DIR__ . '/fixture.sqlite');
    $db = new PDO('sqlite:' . __DIR__ . '/fixture.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    if ($fresh) $db->exec("
CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT);
CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, is_archived INTEGER DEFAULT 0, hostname TEXT,
  display_name TEXT DEFAULT '', site TEXT DEFAULT '', last_user TEXT DEFAULT '', os_name TEXT DEFAULT '', os_version TEXT DEFAULT '',
  last_seen_at TEXT, heartbeat_secs INTEGER DEFAULT 60, isolated INTEGER DEFAULT 0);
CREATE TABLE alerts (id INTEGER PRIMARY KEY, agent_id INTEGER, rule_key TEXT, severity TEXT, status TEXT);
INSERT INTO clients VALUES (1,1,'Harbor Dental'),(3,1,'Tanner Engineering'),(2,2,'Bayside Realty');
INSERT INTO agents (id,tenant_id,client_id,hostname,display_name,site,last_user,os_name,last_seen_at) VALUES
 (10,1,1,'HD-FD-02','FRONTDESK-02','Main office','HARBOR\\\\dana.w','Microsoft Windows 11 Pro','2026-11-09 14:00:00'),
 (11,1,3,'TANNER-SRV-01','','','','Microsoft Windows Server 2022','2026-11-09 09:12:00'),
 (13,1,NULL,'LOOSE-MBP-07','','','omar.h','macOS 15','2026-11-09 13:59:00'),
 (14,1,3,'TANNER-WS-04','','','TANNER\\\\luis.r','Microsoft Windows 11 Pro','2026-11-09 13:58:00'),
 (15,1,1,'HD-OP-01','OPERATORY-01','Main office','','Microsoft Windows 11 Pro','2026-11-02 08:00:00'),
 (20,2,2,'BAYSIDE-LT-01','','','erin.k','Microsoft Windows 11 Pro','2026-11-09 13:00:00');
INSERT INTO alerts VALUES (100,10,'disk_pct:C:','critical','open'),(101,11,'offline','warning','open'),(200,20,'cpu','critical','open');
");
    return $db;
}
/** What the test has told the fixture about each computer right now. */
function fixture_state(): array {
    $file = __DIR__ . '/state.json';
    $state = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    return is_array($state) ? $state : ['mode' => 'ok', 'agents' => []];
}
function fixture_agent(int $id): array {
    $defaults = [10 => ['online' => true, 'remote' => true], 11 => ['online' => false, 'remote' => false],
        13 => ['online' => true, 'remote' => true], 14 => ['online' => true, 'remote' => false], 15 => ['online' => false, 'remote' => false]];
    return (fixture_state()['agents'][(string)$id] ?? []) + ($defaults[$id] ?? ['online' => false, 'remote' => false]) + ['mac' => 'details', 'user' => null];
}
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function enforce_https(): void {}
function require_login(): array { return ['id' => 1, 'role' => 'tech', 'tenant_id' => 1]; }
function csrf_token(): string { return 'synthetic-csrf'; }
function current_user(): ?array { return require_login(); }
function tenant_require(): int { return 1; }
function tenant_effective(): ?int { return 1; }
function tenant_prepare(PDO $p, string $sql, ?int $tenantId = null): PDOStatement { return $p->prepare($sql); }
function tenant_query(PDO $p, string $sql, array $args = [], ?int $tenantId = null): PDOStatement { $s = $p->prepare($sql); $s->execute($args); return $s; }
function rt_enabled(): bool { return false; }
function rt_presence(array $ids, ?int $tenantId = null): array { return []; }
function patch_fleet(): array { return [14 => ['pending_count' => 3, 'critical_count' => 0, 'reboot_pending' => 0]]; }
function mp_onboarding_snapshot(PDO $p, int $t): array { return ['eligible' => false, 'complete' => true]; }
function mp_onboarding_tutorial_default_state(): array { return ['status' => 'completed']; }
function mp_onboarding_presentation(PDO $p, int $t, int $u): array { return ['status' => 'completed']; }
function time_ago(?string $utc): string { return $utc ? 'recently' : 'never'; }
function mp_nav_icon(string $name): string { return '<svg class="nav-ico" viewBox="0 0 24 24"></svg>'; }
function mp_agent_platform(array $a): string { $os = strtolower((string)($a['os_name'] ?? '')); return str_contains($os, 'windows') ? 'windows' : (str_contains($os, 'mac') ? 'macos' : 'linux'); }
function agent_is_online(array $a): bool { return fixture_agent((int)$a['id'])['online']; }
function agent_is_online_with_presence(array $a, array $presence): bool { return agent_is_online($a); }
function mp_remote_latest_receipts(PDO $p, int $t, array $ids): array { return []; }
function mp_remote_access_decision(array $a, ?array $receipt, bool $online): array { return ['launch_allowed' => fixture_agent((int)$a['id'])['remote']]; }
function render_agent_patch_state(?array $patch, bool $active, bool $compact = false, bool $showUnavailable = true): void { if ($patch === null && $active) echo '<span class="tag">no scan</span>'; }
/** The same four outcomes as the real renderer in lib/render.php. */
function render_agent_operator_action(array $a, bool $online): void {
    $id = (int)$a['id']; $now = fixture_agent($id);
    if ($now['remote']) echo '<a class="btn-sm btn-primary" href="remote.php?id=' . $id . '" title="Connect to this computer\\'s screen.">Connect</a>';
    elseif (mp_agent_platform($a) === 'macos' && $now['mac'] === 'none') return;   // a cell with no link: nothing the page can settle the row with
    elseif (mp_agent_platform($a) === 'macos' && $now['mac'] === 'attended' && $now['online']) echo '<a class="btn-sm btn-primary" href="remote.php?id=' . $id . '" title="Connect with the person at this Mac. They click Accept in RustDesk.">Connect</a>';
    elseif (mp_agent_platform($a) === 'macos' && $now['mac'] === 'setup') echo '<a class="btn-sm btn-ghost" href="remote.php?id=' . $id . '" title="Finish remote-access verification for this Mac.">Set&nbsp;up</a>';
    else echo '<a class="btn-sm btn-ghost" href="agent.php?id=' . $id . '">View&nbsp;details</a>';
}
function layout_header(string $title, ?array $user): void {
    echo '<!doctype html><html lang="en" data-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . e($title) . '</title>'
       . '<link rel="stylesheet" href="assets/css/app.css"><link rel="stylesheet" href="assets/css/experience.css"></head><body class="experience-shell"><main class="container" id="main-content">';
}
function layout_footer(): void { echo '</main><script src="assets/js/app.js"></script></body></html>'; }
require_once ${JSON.stringify(path.join(portal, 'tests', 'page_head_standin.php'))}; eval(page_head_source());   // the real page head (lib/render.php), as the page prints it
`;
const statusFixture = `<?php
require_once __DIR__ . '/../lib/render.php';
$state = fixture_state();
if (($state['mode'] ?? 'ok') === 'fail') { http_response_code(500); exit('unavailable'); }
$out = [];
foreach (db()->query('SELECT id, last_user FROM agents WHERE tenant_id = 1 AND is_archived = 0') as $row) {
    $now = fixture_agent((int)$row['id']);
    $user = $now['user'] ?? $row['last_user'];
    $out[] = ['id' => (int)$row['id'], 'online' => $now['online'], 'last_seen' => $now['online'] ? 'just now' : 'recently',
        'user' => $user !== '' ? $user : "\\u{2014}", 'public_ip' => "\\u{2014}", 'can_remote' => $now['remote']];
}
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'agents' => $out]);
`;
const controlFixture = `<?php
// Test control only: replaces what the fixture reports. Never part of the product.
file_put_contents(__DIR__ . '/../lib/state.json', (string)file_get_contents('php://input'));
echo 'ok';
`;

async function prepare() {
  await mkdir(path.join(root, 'lib'));
  await mkdir(path.join(root, 'public', 'assets', 'css'), { recursive: true });
  await mkdir(path.join(root, 'public', 'assets', 'js'), { recursive: true });
  await writeFile(path.join(root, 'lib', 'render.php'), fixture);
  for (const stub of ['auth', 'tenancy', 'realtime', 'patch', 'onboarding']) {
    await writeFile(path.join(root, 'lib', stub + '.php'), "<?php require_once __DIR__ . '/render.php';\n");
  }
  await copyFile(path.join(portal, 'lib', 'computer_list.php'), path.join(root, 'lib', 'computer_list.php'));
  await copyPageHelp(portal, root);
  await copyFile(path.join(portal, 'public', 'computers.php'), path.join(root, 'public', 'computers.php'));
  await writeFile(path.join(root, 'public', 'status.php'), statusFixture);
  await writeFile(path.join(root, 'public', 'fixture_control.php'), controlFixture);
  for (const css of ['app.css', 'experience.css', 'computers.css']) {
    await copyFile(path.join(portal, 'public', 'assets', 'css', css), path.join(root, 'public', 'assets', 'css', css));
  }
  for (const js of ['app.js', 'computers.js']) {
    await copyFile(path.join(portal, 'public', 'assets', 'js', js), path.join(root, 'public', 'assets', 'js', js));
  }
}

/** Tell the fixture what each computer looks like from now on. */
async function report(page, state) {
  const r = await page.request.post(base + '/fixture_control.php', { data: JSON.stringify(state), headers: { 'Content-Type': 'application/json' } });
  assert.equal(r.status(), 200);
}
/** Advance the page's clock by one status interval and wait for that read to come back. */
async function nextPoll(page) {
  const answered = page.waitForResponse((r) => r.url().endsWith('/status.php'));
  await page.clock.runFor(20000);
  await answered;
}
const visibleNames = (page) => page.locator('tr[data-cl-row]:visible .cl-name').allTextContents();
const row = (page, id) => page.locator('tr[data-cl-row][data-id="' + id + '"]');
const count = async (page, kind) => (await page.locator('[data-cl-count="' + kind + '"]').textContent()).trim();

try {
  await prepare();
  server = spawn(process.env.MP_PHP_BINARY || 'php', ['-S', '127.0.0.1:' + port, '-t', path.join(root, 'public')], { stdio: ['ignore', 'ignore', 'pipe'] });
  server.stderr.on('data', (v) => { stderr += v; });
  for (let i = 0; i < 50; i++) {
    try { if ((await fetch(base + '/computers.php')).ok) break; } catch {}
    await new Promise((r) => setTimeout(r, 100));
    if (i === 49) throw new Error('fixture server did not start: ' + stderr);
  }
  browser = await chromium.launch({ headless: true });

  for (const width of [1440, 390]) {
    const phone = width < 781;
    const context = await browser.newContext({ viewport: { width, height: 1000 } });
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(width + ': ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error' && !/Failed to load resource.*500/.test(m.text())) errors.push(width + ': ' + m.text()); });
    const statusReads = [];
    page.on('request', (r) => { if (r.url().endsWith('/status.php')) statusReads.push(r.url()); });
    const pageReads = [];
    page.on('request', (r) => { if (r.url().endsWith('/computers.php')) pageReads.push(r.url()); });
    await report(page, { mode: 'ok', agents: {} });
    await page.clock.install();
    await page.goto(base + '/computers.php');

    // The toolbar appears once its script runs, and only this workspace is listed.
    await page.locator('[data-cl-toolbar]').waitFor();
    assert.deepEqual(await visibleNames(page), ['FRONTDESK-02', 'LOOSE-MBP-07', 'OPERATORY-01', 'TANNER-SRV-01', 'TANNER-WS-04'], 'five computers, by name ' + width);
    assert.equal(await page.getByText('BAYSIDE').count(), 0, 'nothing of the other workspace ' + width);
    assert.equal(await page.locator('#cl-fresh').isVisible(), true, 'says it updates itself ' + width);
    assert.equal(await page.locator('#cl-stale').isVisible(), false);

    // Filter by text: computer, client, person (with or without the domain), system.
    await page.locator('#cl-search').fill('tanner');
    assert.deepEqual(await visibleNames(page), ['TANNER-SRV-01', 'TANNER-WS-04'], 'filter by client or name ' + width);
    assert.equal(await page.locator('#cl-shown').textContent(), '2 of 5 shown');
    assert.equal(await count(page, 'all'), '2', 'segment counts follow the filter ' + width);
    assert.equal(await count(page, 'offline'), '1');
    assert.ok(page.url().endsWith('#q=tanner'), 'the filter is in the address ' + width);
    await page.locator('#cl-search').fill('dana');
    assert.deepEqual(await visibleNames(page), ['FRONTDESK-02'], 'filter by person ' + width);
    await page.locator('#cl-search').fill('harbor\\dana');
    assert.deepEqual(await visibleNames(page), ['FRONTDESK-02'], 'filter by full sign-in name ' + width);
    await page.locator('#cl-search').fill('server 2022 tanner');
    assert.deepEqual(await visibleNames(page), ['TANNER-SRV-01'], 'several words narrow together ' + width);
    await page.locator('#cl-search').fill('zzz');
    assert.equal(await page.locator('#cl-nomatch').isVisible(), true, 'no match says so ' + width);
    assert.equal(await page.locator('#cl-table').isVisible(), false);
    await page.getByRole('button', { name: 'Clear filter', exact: true }).click();
    assert.equal((await visibleNames(page)).length, 5, 'clear filter restores the list ' + width);

    // Status segments, the client select, and the address keeping them across a reload.
    await page.getByRole('button', { name: /^Offline/ }).click();
    assert.deepEqual(await visibleNames(page), ['OPERATORY-01', 'TANNER-SRV-01'], 'offline only ' + width);
    await page.locator('#cl-client').selectOption({ label: 'Tanner Engineering' });
    assert.deepEqual(await visibleNames(page), ['TANNER-SRV-01'], 'offline at one client ' + width);
    assert.ok(/#k=offline&c=3$/.test(page.url()), 'both choices are in the address: ' + page.url());
    await page.reload();
    await page.locator('[data-cl-toolbar]').waitFor();
    assert.deepEqual(await visibleNames(page), ['TANNER-SRV-01'], 'a reload keeps the filter ' + width);
    assert.equal(await page.getByRole('button', { name: /^Offline/ }).getAttribute('aria-pressed'), 'true');
    assert.equal(await page.locator('#cl-client').inputValue(), '3');
    await page.getByRole('button', { name: /^Needs attention/ }).click();
    await page.locator('#cl-client').selectOption('');
    assert.deepEqual(await visibleNames(page), ['FRONTDESK-02', 'TANNER-SRV-01', 'TANNER-WS-04'], 'needs attention: alerts or updates ' + width);
    await page.getByRole('button', { name: /^All/ }).click();

    // Sorting: column heads on a wide screen, a labelled select on a phone.
    if (phone) {
      assert.equal(await page.locator('.cl-sort').first().isVisible(), false, 'column heads are not shown on a phone');
      assert.equal(await page.locator('#cl-table thead').evaluate((el) => getComputedStyle(el).display), 'none', 'and are out of the focus order');
      assert.equal(await page.getByLabel('Sort by').isVisible(), true, 'a labelled sort control instead');
      await page.getByLabel('Sort by').selectOption('status');
      assert.deepEqual((await visibleNames(page)).slice(0, 3), ['FRONTDESK-02', 'LOOSE-MBP-07', 'TANNER-WS-04'], 'online first on a phone');
      await page.getByLabel('Sort by').selectOption('name.desc');
      assert.equal((await visibleNames(page))[0], 'TANNER-WS-04', 'Z to A on a phone');
      assert.ok(page.url().endsWith('#s=name.desc'));
      await page.getByLabel('Sort by').selectOption('name');
    } else {
      assert.equal(await page.getByLabel('Sort by').isVisible(), false, 'no select while every column head is shown');
      await page.getByRole('button', { name: 'Status', exact: true }).click();
      assert.deepEqual((await visibleNames(page)).slice(0, 3), ['FRONTDESK-02', 'LOOSE-MBP-07', 'TANNER-WS-04'], 'online first');
      assert.equal(await page.locator('th.cl-c-status').getAttribute('aria-sort'), 'descending');
      assert.equal(await page.locator('th.cl-c-name').getAttribute('aria-sort'), null);
      await page.getByRole('button', { name: 'Status', exact: true }).click();
      assert.deepEqual((await visibleNames(page)).slice(0, 2), ['OPERATORY-01', 'TANNER-SRV-01'], 'offline first on the second press');
      await page.getByRole('button', { name: 'Signed in', exact: true }).click();
      assert.deepEqual(await visibleNames(page), ['FRONTDESK-02', 'TANNER-WS-04', 'LOOSE-MBP-07', 'OPERATORY-01', 'TANNER-SRV-01'], 'by person (dana, luis, omar), nobody last');
      await page.getByRole('button', { name: 'Computer', exact: true }).click();
      assert.equal(await page.locator('th.cl-c-name').getAttribute('aria-sort'), 'ascending');
      await page.getByRole('button', { name: 'Computer', exact: true }).click();
      assert.equal((await visibleNames(page))[0], 'TANNER-WS-04', 'a second press on Computer reverses the names');
      assert.equal(await page.locator('th.cl-c-name').getAttribute('aria-sort'), 'descending');
      await page.getByRole('button', { name: 'Computer', exact: true }).click();
    }

    // Grouping by client is a choice, keeps filter and sort working, and is remembered.
    await page.getByRole('button', { name: 'Group by client', exact: true }).click();
    assert.deepEqual(await page.locator('.cl-group-head th').allTextContents(),
      ['Harbor Dental1 of 2 online', 'Tanner Engineering1 of 2 online', 'Not linked to a client yet1 of 1 online'], 'a heading per client with its online count ' + width);
    await page.locator('#cl-search').fill('tanner');
    assert.equal(await page.locator('.cl-group-head:visible').count(), 1, 'groups with no match are hidden ' + width);
    await page.locator('#cl-search').fill('');
    await page.reload();
    await page.locator('[data-cl-toolbar]').waitFor();
    assert.equal(await page.getByRole('button', { name: 'Group by client', exact: true }).getAttribute('aria-pressed'), 'true', 'grouping is remembered ' + width);
    await page.getByRole('button', { name: 'Group by client', exact: true }).click();
    assert.equal(await page.locator('.cl-group-head').count(), 0);

    // Live status. One read per interval: app.js leaves this table to the page's own script.
    statusReads.length = 0;
    await report(page, { mode: 'ok', agents: {
      11: { online: true, remote: true, user: 'TANNER\\svc.backup' },   // comes online, someone signs in, can be connected to
      10: { online: false, remote: false },                              // a Windows computer goes offline
      13: { online: true, remote: false, mac: 'setup' },                 // a Mac loses unattended access; the server says "Set up"
    } });
    await nextPoll(page);
    await row(page, 11).locator('[data-cl-status-text]', { hasText: 'Online' }).waitFor();
    assert.equal(statusReads.length, 1, 'one status read per interval ' + width);
    assert.equal(await row(page, 11).getAttribute('class'), 'cl-row is-online');
    assert.equal(await row(page, 11).locator('td[data-cl-user]').textContent(), 'svc.backup', 'the person who signed in');
    assert.equal(await row(page, 11).locator('td[data-cl-user]').getAttribute('title'), 'TANNER\\svc.backup');
    assert.equal(await row(page, 11).locator('.cell-lastseen').textContent(), 'just now');
    assert.equal(await row(page, 11).locator('.cl-c-action a').getAttribute('href'), 'remote.php?id=11', 'Connect appears');
    assert.equal(await row(page, 11).locator('.cl-c-action a').textContent(), 'Connect');
    assert.equal(await row(page, 10).locator('[data-cl-status-text]').textContent(), 'Offline');
    assert.equal(await row(page, 10).locator('.cl-c-action a').getAttribute('href'), 'agent.php?id=10', 'a Windows computer that cannot be connected to offers its details');
    await row(page, 13).locator('.cl-c-action a', { hasText: 'Set' }).waitFor();
    assert.equal(await row(page, 13).locator('.cl-c-action a').getAttribute('href'), 'remote.php?id=13', "a Mac shows the server's own choice, here Set up");
    assert.equal(await row(page, 13).locator('.cl-c-action a').getAttribute('title'), 'Finish remote-access verification for this Mac.');
    assert.equal(await page.locator('[data-cl-total="online"]').textContent(), '3');
    assert.equal(await page.locator('[data-cl-total="offline"]').textContent(), '2');
    assert.equal(await count(page, 'online'), '3', 'segment counts follow the live status ' + width);
    await page.locator('#cl-search').fill('svc.backup');
    assert.deepEqual(await visibleNames(page), ['TANNER-SRV-01'], 'the new person can be searched for at once ' + width);
    await page.locator('#cl-search').fill('');

    // A Mac whose server answer is "connect with the person there" gets that, not a guess.
    await report(page, { mode: 'ok', agents: { 13: { online: true, remote: true } } });
    await nextPoll(page);
    await row(page, 13).locator('.cl-c-action a', { hasText: 'Connect' }).waitFor();
    await report(page, { mode: 'ok', agents: { 13: { online: true, remote: false, mac: 'attended' } } });
    await nextPoll(page);
    await row(page, 13).locator('.cl-c-action a[title^="Connect with the person"]').waitFor();
    assert.equal(await row(page, 13).locator('.cl-c-action a').textContent(), 'Connect');

    // That answer depends on the Mac being online while "can be connected to" stays no, so going
    // offline and coming back are both asked of the server.
    const attendedMac = (online) => ({ online, remote: false, mac: 'attended' });
    await report(page, { mode: 'ok', agents: { 13: attendedMac(false) } });
    await nextPoll(page);
    await row(page, 13).locator('.cl-c-action a[href="agent.php?id=13"]').waitFor();
    assert.equal((await row(page, 13).locator('.cl-c-action a').textContent()).replace(/\s/g, ' '), 'View details', 'an attended Mac that goes offline loses Connect ' + width);
    assert.equal(await row(page, 13).locator('[data-cl-status-text]').textContent(), 'Offline');
    assert.equal(await row(page, 13).getAttribute('data-remote'), '0');
    await report(page, { mode: 'ok', agents: { 13: attendedMac(true) } });
    await nextPoll(page);
    await row(page, 13).locator('.cl-c-action a[title^="Connect with the person"]').waitFor();
    assert.equal(await row(page, 13).locator('.cl-c-action a').getAttribute('href'), 'remote.php?id=13', 'and gets it back when it returns ' + width);
    assert.equal(await row(page, 13).getAttribute('data-remote'), '0', 'the verdict was "no" the whole time');

    // Each step below also changes who is signed in on another computer, so the test can see that a
    // status read has been applied before it counts the page reads that followed it.
    const applied = async (state, mark) => {
      await report(page, { mode: 'ok', agents: { ...state, 11: { online: false, remote: false, user: 'TANNER\\' + mark } } });
      await nextPoll(page);
      await row(page, 11).locator('td[data-cl-user]', { hasText: mark }).waitFor();
    };
    const pageAnswer = () => page.waitForResponse((r) => r.url().endsWith('/computers.php'));

    // One page read at a time. While one is out, a further change waits; the late answer is not used
    // for a row that changed after it was asked for, and the next status read asks again.
    let release;
    const held = new Promise((r) => { release = r; });
    await page.route('**/computers.php', async (route) => { await held; await route.continue(); });
    pageReads.length = 0;
    await applied({ 13: attendedMac(false) }, 'mark.one');
    assert.equal(pageReads.length, 1, 'the change is asked of the server ' + width);
    await applied({ 13: { online: true, remote: false, mac: 'setup' } }, 'mark.two');
    assert.equal(pageReads.length, 1, 'no second page read while the first is out ' + width);
    const late = pageAnswer();
    release();
    await (await late).finished();
    await page.unroute('**/computers.php');
    const second = pageAnswer();
    await applied({ 13: { online: true, remote: false, mac: 'setup' } }, 'mark.three');
    await (await second).finished();
    await row(page, 13).locator('.cl-c-action a', { hasText: 'Set' }).waitFor();
    assert.equal(pageReads.length, 2, 'the row that changed meanwhile is asked about once more ' + width);
    await applied({ 13: { online: true, remote: false, mac: 'setup' } }, 'mark.four');
    assert.equal(pageReads.length, 2, 'a settled row is not asked about again ' + width);

    // A row the fresh page cannot settle is asked about once, then left as it is.
    pageReads.length = 0;
    const unsettled = pageAnswer();
    await applied({ 13: { online: false, remote: false, mac: 'none' } }, 'mark.five');
    await (await unsettled).finished();
    await applied({ 13: { online: false, remote: false, mac: 'none' } }, 'mark.six');
    await applied({ 13: { online: false, remote: false, mac: 'none' } }, 'mark.seven');
    assert.equal(pageReads.length, 1, 'one page read for a row it could not settle, not one every 20 seconds ' + width);
    assert.equal(await row(page, 13).getAttribute('data-action-pending'), null);
    assert.equal(await row(page, 13).locator('.cl-c-action a').count(), 1, 'the row keeps the button it had');

    // The page itself cannot be read: tried on two status reads, then left alone until the row changes.
    await page.route('**/computers.php', (route) => route.fulfill({ status: 500, contentType: 'text/plain', body: 'unavailable' }));
    pageReads.length = 0;
    await applied({ 13: attendedMac(true) }, 'mark.eight');
    await applied({ 13: attendedMac(true) }, 'mark.nine');
    await applied({ 13: attendedMac(true) }, 'mark.ten');
    await applied({ 13: attendedMac(true) }, 'mark.eleven');
    assert.equal(pageReads.length, 2, 'a page that cannot be read is tried twice, not for ever ' + width);
    await page.unroute('**/computers.php');
    await report(page, { mode: 'ok', agents: { 13: attendedMac(false) } });
    await nextPoll(page);
    await row(page, 13).locator('.cl-c-action a[href="agent.php?id=13"]').waitFor();
    await report(page, { mode: 'ok', agents: { 13: attendedMac(true) } });
    await nextPoll(page);
    await row(page, 13).locator('.cl-c-action a[title^="Connect with the person"]').waitFor();

    // The server stops answering: one miss is ignored, two say so, and a good read takes the line away.
    await report(page, { mode: 'fail', agents: {} });
    await nextPoll(page);
    assert.equal(await page.locator('#cl-stale').isVisible(), false, 'one failed read is not announced ' + width);
    await nextPoll(page);
    await page.locator('#cl-stale').waitFor();
    assert.equal((await page.locator('#cl-stale').textContent()).startsWith('Status may be out of date.'), true);
    assert.equal(await page.locator('#cl-fresh').isVisible(), false, 'the page stops claiming it is up to date ' + width);
    await report(page, { mode: 'ok', agents: {} });
    await nextPoll(page);
    await page.locator('#cl-fresh').waitFor();
    assert.equal(await page.locator('#cl-stale').isVisible(), false, 'a good read clears the line ' + width);

    // Layout floors.
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'no sideways scrolling ' + width);
    if (phone) {
      const nameBox = await row(page, 10).locator('.cl-name').boundingBox();
      assert.ok(nameBox.height >= 44, 'the computer name is a 44px target: ' + nameBox.height);
      const tagTarget = await row(page, 10).locator('a.cl-tag').first().evaluate((el) => {
        const after = getComputedStyle(el, '::after');
        return el.getBoundingClientRect().height - parseFloat(after.top) - parseFloat(after.bottom);
      });
      assert.ok(tagTarget >= 44, 'tag links are 44px targets: ' + tagTarget);
      const action = await row(page, 10).locator('.cl-c-action a').boundingBox();
      assert.ok(action.height >= 44, 'the row button is a 44px target');
    }
    await context.close();
  }

  // Between the phone layout and the full table, columns leave to make room and their heads go with
  // them. Whenever a sortable head is hidden the same sorts are offered as the labelled select.
  for (const [width, gone] of [[900, ['client', 'user', 'system']], [1080, ['system']]]) {
    const context = await browser.newContext({ viewport: { width, height: 1000 } });
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(width + ': ' + e.message));
    await report(page, { mode: 'ok', agents: {} });
    await page.goto(base + '/computers.php');
    await page.locator('[data-cl-toolbar]').waitFor();
    const head = (key) => page.locator('button.cl-sort[data-cl-sort="' + key + '"]');
    for (const key of gone) assert.equal(await head(key).isVisible(), false, 'the ' + key + ' head is hidden at ' + width);
    for (const key of ['status', 'name', 'needs', 'seen']) assert.equal(await head(key).isVisible(), true, 'the ' + key + ' head still shows at ' + width);
    assert.equal(await page.getByLabel('Sort by').isVisible(), true, 'the sort select is offered at ' + width);
    await page.getByLabel('Sort by').selectOption('user');
    assert.deepEqual(await visibleNames(page), ['FRONTDESK-02', 'TANNER-WS-04', 'LOOSE-MBP-07', 'OPERATORY-01', 'TANNER-SRV-01'], 'by person through the select at ' + width);
    await page.getByLabel('Sort by').selectOption('client');
    assert.deepEqual(await visibleNames(page), ['FRONTDESK-02', 'OPERATORY-01', 'TANNER-SRV-01', 'TANNER-WS-04', 'LOOSE-MBP-07'], 'by client through the select, no client last, at ' + width);
    assert.ok(page.url().endsWith('#s=client'));
    await page.getByLabel('Sort by').selectOption('system');
    assert.ok(page.url().endsWith('#s=system'), 'by system through the select at ' + width);
    await head('status').click();
    assert.equal(await page.getByLabel('Sort by').inputValue(), 'status', 'a head that is shown and the select stay in step at ' + width);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'no sideways scrolling ' + width);
    await context.close();
  }

  // A browser still holding the previous app.js (it reads status itself and knows nothing of this page's
  // script) must not leave stale words on screen: the page's own read keeps every column current.
  {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push('old app.js: ' + e.message));
    const current = await readFile(path.join(portal, 'public', 'assets', 'js', 'app.js'), 'utf8');
    const standDown = ` && !document.querySelector('.agents-grid[data-status-poll="page"]')`;
    assert.ok(current.includes(standDown), 'app.js leaves a self-reading list alone');
    await page.route('**/assets/js/app.js', (route) => route.fulfill({ contentType: 'application/javascript', body: current.replace(standDown, '') }));
    const statusReads = [];
    page.on('request', (r) => { if (r.url().endsWith('/status.php')) statusReads.push(r.url()); });
    await report(page, { mode: 'ok', agents: {} });
    await page.clock.install();
    await page.goto(base + '/computers.php');
    await page.locator('[data-cl-toolbar]').waitFor();
    await report(page, { mode: 'ok', agents: { 11: { online: true, remote: true, user: 'TANNER\\svc.backup' } } });
    await nextPoll(page);
    await row(page, 11).locator('[data-cl-status-text]', { hasText: 'Online' }).waitFor();
    assert.equal(await row(page, 11).locator('td[data-cl-user]').textContent(), 'svc.backup', 'status words and person stay current with an older app.js');
    assert.equal(await row(page, 11).locator('.dot').getAttribute('class'), 'dot dot-on');
    assert.ok(statusReads.length >= 1 && statusReads.length <= 2, 'the older script may read as well; nothing breaks: ' + statusReads.length);
    await context.close();
  }

  assert.deepEqual(errors, []);
  assert.ok(!/PHP (Warning|Fatal|Parse|Deprecated)/.test(stderr), stderr);
  console.log('PASS: All computers in a browser at 1440 and 390: filter, segments, client, sort (heads, phone select, select at 900 and 1080 where heads are hidden), grouping, address state, live status (online, person, Connect, Mac server choice both ways, one page read at a time), failed reads, 44px targets, older app.js.');
} finally {
  await browser?.close();
  server?.kill();
  await rm(root, { recursive: true, force: true });
}
