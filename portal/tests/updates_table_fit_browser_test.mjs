/**
 * Updates in a real browser: the clients table is never wider than its card.
 *
 * Renders the REAL patches.php (behind a synthetic session, with the render and patch libraries stubbed, the
 * same way updates_page_test.php does) for an administrator and a technician, and lays the result out with the
 * REAL app.css, experience.css and updates.css inside a column as wide as the card is in the product:
 * the window less the 246px navigation rail and 64px of page padding, and never more than 1116px.
 *
 * It then checks, at 1280 and 1440, that the table fits its card, that the last column ("Update this
 * client" for an administrator, the status chip for a technician) is whole, and that a client name is on one
 * line at 1440. It repeats the width checks with every letter spaced a little wider, because the product
 * uses the reader's own system font and a table that only just fits one font is cut off in another.
 *
 * No server, no database, no network. Every name here is made up.
 *
 * Run: NODE_PATH=<dir>/node_modules node portal/tests/updates_table_fit_browser_test.mjs
 * MP_UPDATES_FIT_SPACING=.12em widens the letters further, to see how much room the table has left.
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtemp, mkdir, copyFile, writeFile, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const portal = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const root = await mkdtemp(path.join(os.tmpdir(), 'mp-updates-fit-browser-'));
const php = process.env.MP_PHP_BINARY || 'php';
/** How much wider the second pass makes every letter. A larger value shows how much room is left. */
const spacing = /^\.\d{1,2}em$/.test(process.env.MP_UPDATES_FIT_SPACING || '') ? process.env.MP_UPDATES_FIT_SPACING : '.06em';
let browser;
let checks = 0;

/** The card's width in the product for a window this wide (measured in the screens gallery). */
const cardWidth = (windowWidth) => Math.min(windowWidth - 310, 1116);

const renderStub = `<?php
const MP_ASSET_VER = 'test';
function enforce_https(): void {}
function require_login(): array { return $GLOBALS['test_user']; }
function csrf_token(): string { return 'synthetic-csrf'; }
function e(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function mp_nav_icon(string $name): string { return '<svg class="nav-ico" width="16" height="16"></svg>'; }
function layout_header(...$args): void {}
function layout_footer(...$args): void {}
`;
const patchStub = `<?php
function patch_enabled(): bool { return true; }
function patch_compliance_report_or_null(): ?array { return $GLOBALS['test_report']; }
function patch_compliance_report(): array { throw new LogicException('The page must use the read that can report a failure'); }
function patch_fleet(?int $clientId = null): array { return []; }
`;
const runner = `<?php
$site = static fn (string $name, int $devices, int $reporting, int $compliant, int $pending, int $critical, int $reboots, int $critDevices = 0): array =>
    ['site' => $name, 'devices' => $devices, 'reporting' => $reporting, 'avg_compliance' => $reporting > 0 ? 90.7 : null, 'pending' => $pending,
     'critical' => $critical, 'critical_devices' => $critDevices, 'reboots' => $reboots, 'app_updates' => 6, 'compliant' => $compliant];
$client = static fn (int $id, string $name, int $devices, int $reporting, int $compliant, int $pending, int $critical, int $reboots, int $apps, array $sites, int $critDevices = 0): array =>
    ['client_id' => $id, 'name' => $name, 'devices' => $devices, 'reporting' => $reporting, 'pending' => $pending, 'critical' => $critical,
     'critical_devices' => $critDevices, 'reboots' => $reboots, 'app_updates' => $apps, 'compliant' => $compliant,
     'avg_compliance' => $reporting > 0 ? 92.7 : null, 'sites' => $sites];
$GLOBALS['test_user'] = ['id' => 1, 'username' => 'synthetic', 'role' => $argv[1], 'tenant_id' => 1];
$GLOBALS['test_report'] = [
    $client(11, 'Bayside Accounting Group', 9, 8, 5, 7, 6, 1, 6, [$site('Harbor Office', 9, 8, 5, 7, 6, 1, 4)], 4),
    $client(12, 'Pinecrest Animal Clinic', 12, 12, 6, 19, 8, 2, 16, [$site('Clinic', 9, 9, 5, 9, 8, 1, 3), $site('Boarding annex', 3, 3, 1, 10, 0, 1)], 3),
    $client(13, 'Cedar Ridge Dental', 10, 8, 4, 109, 18, 11, 28, [$site('Imaging Suite', 3, 3, 1, 40, 4, 1, 2), $site('Main Street Office', 7, 5, 3, 69, 14, 10, 5)], 7),
    $client(14, 'Larkspur Architects', 12, 8, 6, 5, 4, 1, 6, [$site('Remote staff', 3, 1, 0, 2, 2, 1, 1), $site('Studio', 9, 7, 6, 3, 2, 0, 1)], 2),
    $client(15, 'Example Law', 12, 12, 12, 0, 0, 0, 0, [$site('(no site)', 12, 12, 12, 0, 0, 0)]),
];
$_GET = []; $_SERVER['REQUEST_METHOD'] = 'GET';
require __DIR__ . '/public/patches.php';
`;

function renderPage(role) {
  const r = spawnSync(php, [path.join(root, 'run.php'), role], { encoding: 'utf8' });
  assert.equal(r.status, 0, `patches.php renders for ${role}: ${r.stderr || r.stdout}`);
  assert.equal(r.stderr, '', `patches.php renders for ${role} without warnings`);
  assert.match(r.stdout, /<table class="grid upd-table"/, `the ${role} page has the clients table`);
  return r.stdout;
}

/** A page that is the real shell's content column and nothing else: real stylesheets, real markup. */
function documentFor(html, column, wider) {
  const base = pathToFileURL(path.join(portal, 'public') + path.sep).href;
  return `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<base href="${base}">
<link rel="stylesheet" href="assets/css/app.css">
<link rel="stylesheet" href="assets/css/experience.css">
<style>html,body{margin:0}main.container{width:auto;max-width:none;margin:0;padding:0}
#upd-table-wrap{box-sizing:border-box;width:${column}px;max-width:none}
${wider ? '.upd-table,.upd-table *{letter-spacing:' + spacing + '}' : ''}</style>
</head><body class="experience-shell"><main class="container">${html}</main></body></html>`;
}

async function measure(page) {
  return page.evaluate(() => {
    const wrap = document.getElementById('upd-table-wrap');
    const table = wrap.querySelector('table.upd-table');
    const w = wrap.getBoundingClientRect();
    const last = Array.from(table.querySelectorAll('td.upd-act > *')).map((el) => {
      const r = el.getBoundingClientRect();
      return { text: el.textContent.trim(), right: Math.round(r.right), lines: el.getClientRects().length };
    });
    const names = Array.from(table.querySelectorAll('tbody[data-upd-client] tr:first-child th a')).map((a) => {
      return { text: a.textContent.trim(), lines: a.getClientRects().length };
    });
    return {
      display: getComputedStyle(table).display, sheet: getComputedStyle(wrap).overflowX,
      have: wrap.clientWidth, need: wrap.scrollWidth, wrapRight: Math.round(w.right),
      tableRight: Math.round(table.getBoundingClientRect().right), last, names,
    };
  });
}

try {
  await mkdir(path.join(root, 'public'), { recursive: true });
  await mkdir(path.join(root, 'lib'), { recursive: true });
  await copyFile(path.join(portal, 'public', 'patches.php'), path.join(root, 'public', 'patches.php'));
  await writeFile(path.join(root, 'lib', 'render.php'), renderStub);
  await writeFile(path.join(root, 'lib', 'patch.php'), patchStub);
  await writeFile(path.join(root, 'run.php'), runner);
  const pages = { admin: renderPage('admin'), tech: renderPage('tech') };
  assert.ok(pages.admin.includes('>Update this client</button>'), 'an administrator is offered "Update this client"');
  assert.ok(!pages.tech.includes('data-upd-plan='), 'a technician is not offered "Update this client"');
  assert.ok(pages.tech.includes('<span class="tag tag-sev-warning">Needs updates</span>'), 'a technician sees the "Needs updates" chip in its place');

  browser = await chromium.launch({ headless: true });
  for (const role of ['admin', 'tech']) {
    for (const width of [1280, 1440]) {
      for (const wider of [false, true]) {
        const context = await browser.newContext({ viewport: { width, height: 900 }, javaScriptEnabled: false, deviceScaleFactor: 1 });
        const page = await context.newPage();
        const file = path.join(root, `${role}-${width}${wider ? '-wider' : ''}.html`);
        await writeFile(file, documentFor(pages[role], cardWidth(width), wider));
        await page.goto(pathToFileURL(file).href, { waitUntil: 'load' });
        const m = await measure(page);
        const where = `${role}, ${width}px window (card ${cardWidth(width)}px)${wider ? ', wider letters' : ''}`;
        assert.equal(m.sheet, 'auto', `${where}: updates.css is applied (the table sits in its scroll frame)`);
        assert.equal(m.display, 'table', `${where}: the clients are a table at this width, not cards`);
        assert.equal(m.have, cardWidth(width), `${where}: the card is as wide as in the product`);
        assert.ok(m.need <= m.have + 1, `${where}: the table needs ${m.need}px and its card has ${m.have}px`);
        assert.ok(m.tableRight <= m.wrapRight + 1, `${where}: the table ends at ${m.tableRight}px, its card at ${m.wrapRight}px`);
        assert.ok(m.last.length > 0, `${where}: the last column has something in it`);
        for (const item of m.last) {
          assert.ok(item.right <= m.wrapRight, `${where}: "${item.text}" in the last column ends at ${item.right}px, inside the card (${m.wrapRight}px)`);
          assert.equal(item.lines, 1, `${where}: "${item.text}" in the last column is on one line`);
        }
        if (width === 1440 && !wider) {
          assert.ok(m.names.length >= 4, `${where}: the client names are links`);
          for (const name of m.names) assert.equal(name.lines, 1, `${where}: the client name "${name.text}" is on one line`);
        }
        checks += 5 + m.last.length * 2 + (width === 1440 && !wider ? m.names.length : 0);
        await context.close();
      }
    }
  }
  console.log(`Updates table fit: ${checks} checks passed`);
} finally {
  if (browser) await browser.close();
  await rm(root, { recursive: true, force: true });
}
