'use strict';

/**
 * macOS AGENT GUARD — Phase 7, Slice 7.1 (test-only).
 *
 * Runs in CI via the existing `node --test "tests/repo/*.test.js"` job. Proves, without a Mac:
 *   1. the Go module vets and its unit tests pass (`go vet ./...`, `go test ./...` in agent-mac/);
 *   2. the agent speaks only the three verified portal endpoints (enroll / heartbeat / inventory) and no
 *      other API path — i.e. it does not invent server surface;
 *   3. slice-7.1 scope is honored: no job/command execution, and the heartbeat body omits RustDesk (that's
 *      slice 7.2);
 *   4. the inventory keys match what portal/lib/inventory_view.php renders (contract stays in lockstep);
 *   5. secret hygiene: config/state files are 0600 and no credential is hard-coded;
 *   6. blast radius: slice 7.1 touches only agent-mac/ (+ its guard + .gitignore) — no portal/DB/Windows
 *      changes;
 *   7. the README is honest about scope.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles } = require('./_helpers');
const IN_CI = process.env.GITHUB_ACTIONS === 'true';

const MAC = path.join(REPO_ROOT, 'agent-mac');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const readMac = (f) => fs.readFileSync(path.join(MAC, f), 'utf8');

/* ── 1. Go vet + unit tests. ──────────────────────────────────────────────────────────────────────── */
test('agent-mac go vet + go test pass', (t) => {
  assert.ok(fs.existsSync(path.join(MAC, 'go.mod')), 'agent-mac/go.mod must exist');
  const runGo = (args) => execFileSync('go', args, { cwd: MAC, encoding: 'utf8', env: { ...process.env } });
  try {
    runGo(['vet', './...']);
    const out = runGo(['test', './...']);
    assert.match(out, /\bok\b|no test files/, out);
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('go is unavailable in CI — the macOS agent guard must not skip');
      t.skip('go toolchain not available locally');
      return;
    }
    assert.fail(`go vet/test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
});

/* ── 2. Only the three verified portal endpoints are called. ──────────────────────────────────────── */
test('the agent calls only enroll / heartbeat / inventory', () => {
  const src = ['portal.go', 'main.go', 'inventory.go'].map(readMac).join('\n');
  const paths = [...src.matchAll(/\/api\/([a-z_]+)\.php/g)].map((m) => m[1]);
  const uniq = [...new Set(paths)].sort();
  assert.deepEqual(uniq, ['enroll', 'heartbeat', 'inventory'],
    `agent must hit only enroll/heartbeat/inventory, saw: ${uniq.join(', ')}`);
});

/* ── 3. Slice-7.1 scope: no execution surface; heartbeat omits RustDesk. ──────────────────────────── */
test('slice 7.1 has no job/command execution and no rustdesk in the heartbeat', () => {
  const all = fs.readdirSync(MAC).filter((f) => f.endsWith('.go')).map(readMac).join('\n');
  assert.ok(!/\/api\/jobs\.php/.test(all), 'slice 7.1 must not touch the jobs endpoint');
  const hb = readMac('portal.go');
  const body = hb.slice(hb.indexOf('func heartbeatBody'), hb.indexOf('func heartbeatBody') + 400);
  for (const k of ['rustdesk_id', 'rustdesk_pass', 'rustdesk_status', 'public_ip']) {
    assert.ok(!body.includes(k), `heartbeat body must not send ${k} in slice 7.1`);
  }
});

/* ── 4. Inventory keys stay in lockstep with the portal renderer. ─────────────────────────────────── */
test('inventory keys match portal/lib/inventory_view.php', () => {
  const view = read('portal/lib/inventory_view.php');
  const inv = readMac('inventory.go');
  // Top-level sections the renderer reads.
  for (const section of ['system', 'cpu', 'disks', 'network', 'software']) {
    assert.ok(view.includes(`['${section}']`) || view.includes(`["${section}"]`),
      `renderer should read section ${section}`);
    assert.ok(inv.includes(`"${section}"`), `agent must emit section ${section}`);
  }
  // Field keys the renderer reads must be produced by the agent.
  for (const key of ['manufacturer', 'model', 'serial', 'ram_gb', 'os', 'os_build', 'uptime',
    'size_gb', 'free_gb', 'ipv4', 'mac', 'name', 'version']) {
    assert.ok(inv.includes(`"${key}"`), `agent inventory must emit key "${key}"`);
  }
});

/* ── 5. Secret hygiene. ───────────────────────────────────────────────────────────────────────────── */
test('config/state are 0600 and no credential is hard-coded', () => {
  const cfg = readMac('config.go');
  assert.ok(/0o600/.test(cfg), 'config/state must be written 0600');
  const goSrc = fs.readdirSync(MAC).filter((f) => f.endsWith('.go')).map(readMac).join('\n');
  assert.ok(!/[a-f0-9]{64}/.test(goSrc), 'no 64-hex secret-shaped literal in the Go source');
  // portal URL must be forced to https.
  assert.ok(cfg.includes('https://'), 'config must require https portal_url');
});

/* ── 6. Blast radius. ─────────────────────────────────────────────────────────────────────────────── */
test('slice 7.1 touches only agent-mac/ (+ its guard, .gitignore)', () => {
  const changed = changedFiles();
  if (changed === null) { return; } // git unavailable — skip
  const marker = 'tests/repo/agent_mac.test.js';
  if (!changed.includes(marker)) return; // not this change set
  // agent-mac/ + this guard + .gitignore (build output) + .gitattributes (LF pin) + _helpers.js (the
  // one required doc-guard registration of the module README). Nothing else.
  const allowed = (f) => f.startsWith('agent-mac/') || f === marker || f === '.gitignore'
    || f === '.gitattributes' || f === 'tests/repo/_helpers.js';
  const stray = changed.filter((f) => !allowed(f));
  assert.deepEqual(stray, [], 'slice 7.1 must not touch portal/DB/Windows agent:\n  ' + stray.join('\n  '));
  for (const forbidden of ['portal/', 'agent/', 'realtime/', 'tools/deploy/', '.github/workflows/']) {
    assert.ok(!changed.some((f) => f.startsWith(forbidden)),
      `slice 7.1 must not modify ${forbidden}`);
  }
});

/* ── 7. Doc honesty. ──────────────────────────────────────────────────────────────────────────────── */
test('the README is honest about slice-7.1 scope', () => {
  const r = readMac('README.md').toLowerCase().replace(/\s+/g, ' '); // collapse line-wraps
  for (const phrase of ['no server', 'presence', 'inventory']) {
    assert.ok(r.includes(phrase), `README should state "${phrase}"`);
  }
  assert.ok(/not yet|later slice|7\.2/.test(r), 'README must note remote-in is a later slice');
});
