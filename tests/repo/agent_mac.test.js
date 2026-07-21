'use strict';

/**
 * macOS AGENT GUARD — Phase 7, Slices 7.1 + 7.2 (test-only).
 *
 * Runs in CI via the existing `node --test "tests/repo/*.test.js"` job. Proves, without a Mac:
 *   1. the Go module vets and its unit tests pass (`go vet ./...`, `go test ./...` in agent-mac/);
 *   2. the agent speaks only the three verified portal endpoints (enroll / heartbeat / inventory) and no
 *      other API path — i.e. it does not invent server surface;
 *   3. scope is honored: no job/command execution; the RustDesk provisioning (slice 7.2) is hash-pinned
 *      to an official release asset and reports the password only with the verified-apply discipline;
 *   4. the inventory keys match what portal/lib/inventory_view.php renders (contract stays in lockstep);
 *   5. secret hygiene: config/state files are 0600 and no credential is hard-coded;
 *   6. blast radius: the mac-agent slices touch only agent-mac/ (+ its guards, docs, .gitignore) — no
 *      portal/DB/Windows changes;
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
  const src = fs.readdirSync(MAC).filter((f) => f.endsWith('.go')).map(readMac).join('\n');
  const paths = [...src.matchAll(/\/api\/([a-z_]+)\.php/g)].map((m) => m[1]);
  const uniq = [...new Set(paths)].sort();
  assert.deepEqual(uniq, ['enroll', 'heartbeat', 'inventory'],
    `agent must hit only enroll/heartbeat/inventory, saw: ${uniq.join(', ')}`);
});

/* ── 3. Scope: no execution surface; RustDesk (7.2) is pinned + verified-password disciplined. ────── */
test('no job/command execution; rustdesk provisioning is hash-pinned with Windows semantics', () => {
  const all = fs.readdirSync(MAC).filter((f) => f.endsWith('.go')).map(readMac).join('\n');
  assert.ok(!/\/api\/jobs\.php/.test(all), 'the mac agent must not touch the jobs endpoint');
  const rd = readMac('rustdesk.go');
  // Installer pinning: official RustDesk release URLs only, each with a 64-hex SHA-256 pin, and the
  // download must be refused on mismatch. 8 West never re-signs the third-party binary.
  const urls = [...rd.matchAll(/https:\/\/[^\s"']+/g)].map((m) => m[0]);
  for (const u of urls) {
    assert.match(u, /^https:\/\/github\.com\/rustdesk\/rustdesk\/releases\/download\//,
      `non-official installer URL: ${u}`);
  }
  assert.ok(/[0-9A-F]{64}/.test(rd), 'installer SHA-256 pins must be present (uppercase hex)');
  assert.ok(rd.includes('sha256 mismatch') && rd.includes('refusing to install'),
    'a hash mismatch must refuse the install');
  assert.ok(!/codesign\s+.*-s|productsign/.test(rd), 'never re-sign the third-party binary');
  // Password discipline: report only after verified apply (heartbeat "" keeps the server value).
  assert.ok(rd.includes('verifiably apply') || rd.includes('verified'),
    'password apply must be verified before the value is reported');
  const hb = readMac('portal.go');
  const body = hb.slice(hb.indexOf('func heartbeatBody'), hb.indexOf('func heartbeatBody') + 700);
  assert.ok(body.includes('rustdesk_id') && body.includes('rustdesk_pass'),
    'slice 7.2 heartbeat must carry the rustdesk fields');
  assert.ok(!body.includes('public_ip'), 'public_ip is server-derived — never sent');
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
test('mac-agent slices touch only agent-mac/ (+ guards, docs, .gitignore)', () => {
  const changed = changedFiles();
  if (changed === null) { return; } // git unavailable — skip
  const marker = 'tests/repo/agent_mac.test.js';
  if (!changed.includes(marker)) return; // not this change set
  // agent-mac/ + the mac guards + .gitignore (build output) + .gitattributes (LF pin) + _helpers.js
  // (doc-guard registration) + the Phase 7 plan (status updates). Nothing else.
  const allowed = (f) => f.startsWith('agent-mac/') || f === marker || f === '.gitignore'
    || f === '.gitattributes' || f === 'tests/repo/_helpers.js'
    || f === 'tests/repo/mac_install.test.js' || f === 'docs/PHASE_7_MAC_COVERAGE_PLAN.md';
  const stray = changed.filter((f) => !allowed(f));
  assert.deepEqual(stray, [], 'mac-agent slices must not touch portal/DB/Windows agent:\n  ' + stray.join('\n  '));
  for (const forbidden of ['portal/', 'agent/', 'realtime/', 'tools/deploy/', '.github/workflows/']) {
    assert.ok(!changed.some((f) => f.startsWith(forbidden)),
      `mac-agent slices must not modify ${forbidden}`);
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
