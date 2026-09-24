'use strict';

/**
 * macOS AGENT GUARD — read-only host health + M1 controlled Remote In readiness (test-only).
 *
 * Runs in CI via the existing `node --test "tests/repo/*.test.js"` job. Proves, without a Mac:
 *   1. the Go module vets and its unit tests pass (`go vet ./...`, `go test ./...` in agent-mac/);
 *   2. the agent speaks only the three verified portal endpoints (enroll / heartbeat / inventory) and no
 *      other API path — i.e. it does not invent server surface;
 *   3. scope is honored: no job/command execution; the RustDesk provisioning is hash-pinned to an
 *      official release asset and Mac heartbeats never transmit the unattended password;
 *   4. inventory keys match what the portal renders, including the closed read-only health contract;
 *   5. secret hygiene: config/state files are 0600 and no credential is hard-coded;
 *   6. blast radius: Mac M1 does not modify the Windows agent, realtime service, DB schema, or SNMP
 *      implementation;
 *   7. the README is honest about the controlled Remote In pilot and its remaining boundaries.
 */

const test = require('node:test');
const { selected } = require('../../tools/ci/plan');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const IN_CI = process.env.GITHUB_ACTIONS === 'true';

const MAC = path.join(REPO_ROOT, 'agent-mac');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const readMac = (f) => fs.readFileSync(path.join(MAC, f), 'utf8');

/* ── 1. Go vet + unit tests. ──────────────────────────────────────────────────────────────────────── */
test('agent-mac go vet + go test pass', { skip: !selected('mac') && 'macOS agent inputs unchanged' }, (t) => {
  assert.ok(fs.existsSync(path.join(MAC, 'go.mod')), 'agent-mac/go.mod must exist');
  const runGo = (args) => execFileSync('go', args, { cwd: MAC, encoding: 'utf8', env: { ...process.env } });
  try {
    runGo(['vet', './...']);
    const out = runGo(['test', '-count=1', '-timeout=120s', './...']);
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

/* ── 3. Scope: no execution surface; RustDesk is pinned and password-free on the wire. ───────────── */
test('no job/command execution; RustDesk provisioning is exact, pinned, and password-free', () => {
  const all = fs.readdirSync(MAC).filter((f) => f.endsWith('.go')).map(readMac).join('\n');
  assert.ok(!/\/api\/jobs\.php/.test(all), 'the mac agent must not touch the jobs endpoint');
  const rd = readMac('rustdesk.go');
  // Installer pinning: official RustDesk release URLs only, each with a 64-hex SHA-256 pin, and the
  // download must be refused on mismatch. 8 West never re-signs the third-party binary.
  const urls = [...rd.matchAll(/rustDeskURL(?:ARM64|AMD64)\s*=\s*"([^"]+)"/g)]
    .map((m) => m[1]).sort();
  assert.deepEqual(urls, [
    'https://github.com/rustdesk/rustdesk/releases/download/1.4.8/rustdesk-1.4.8-aarch64.dmg',
    'https://github.com/rustdesk/rustdesk/releases/download/1.4.8/rustdesk-1.4.8-x86_64.dmg',
  ].sort(), 'only the two reviewed RustDesk 1.4.8 DMGs may be selected');
  for (const u of urls) {
    assert.match(u, /^https:\/\/github\.com\/rustdesk\/rustdesk\/releases\/download\//,
      `non-official installer URL: ${u}`);
  }
  const pins = [...rd.matchAll(/rustDeskSHA(?:ARM64|AMD64)\s*=\s*"([0-9A-F]{64})"/g)]
    .map((m) => m[1]);
  assert.equal(pins.length, 2, 'both architecture-specific SHA-256 pins must be present');
  assert.equal(new Set(pins).size, 2, 'architecture-specific SHA-256 pins must be distinct');
  assert.ok(rd.includes('sha256 mismatch') && rd.includes('refusing to install'),
    'a hash mismatch must refuse the install');
  assert.ok(!/codesign\s+.*-s|productsign/.test(rd), 'never re-sign the third-party binary');
  // Password discipline: the protected portal workflow owns the operator credential. The Mac agent
  // reports only bounded readiness facts and keeps the historical password field empty.
  const hb = readMac('portal.go');
  const body = hb.slice(hb.indexOf('func heartbeatBody'), hb.indexOf('func heartbeatBody') + 900);
  assert.ok(body.includes('rustdesk_id') && body.includes('rustdesk_status'),
    'M1 heartbeat must carry the ID and bounded readiness status');
  assert.match(body, /["']rustdesk_pass["']\s*:\s*["']["']/,
    'Mac heartbeat must keep the legacy rustdesk_pass field explicitly empty');
  assert.ok(!/--password\b/.test(all), 'the Mac agent must never pass the unattended password on argv');
  assert.ok(!body.includes('public_ip'), 'public_ip is server-derived — never sent');
});

/* ── 4. Inventory keys stay in lockstep with the portal renderer. ─────────────────────────────────── */
test('inventory keys match portal/lib/inventory_view.php', () => {
  const view = read('portal/lib/inventory_view.php');
  const inv = readMac('inventory.go');
  // Top-level sections the renderer reads.
  for (const section of ['system', 'cpu', 'disks', 'network', 'software', 'macos_health']) {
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

test('macOS host health is closed, bounded, read-only, and independent of Remote In', () => {
  const health = readMac('macos_health.go');
  const inv = readMac('inventory.go');
  const portal = readMac('portal.go');
  assert.ok(inv.includes('collectMacOSHealth()'), 'inventory must collect host health independently');
  assert.match(portal, /"macos_host_health"/,
    '0.4.0 must advertise its host-health capability');
  assert.match(health, /macOSHealthSchema\s*=\s*"milepost\.macos_health\.v1"/);
  for (const field of ['uptime_seconds', 'load_1m', 'load_5m', 'load_15m',
    'memory_total_bytes', 'memory_available_bytes', 'filevault_enabled', 'sip_enabled',
    'application_firewall_enabled', 'collection_status']) {
    assert.ok(health.includes(`"${field}"`), `health contract must include ${field}`);
  }
  for (const command of ['/usr/sbin/sysctl', '/usr/bin/vm_stat', '/usr/bin/fdesetup',
    '/usr/bin/csrutil', '/usr/libexec/ApplicationFirewall/socketfilterfw']) {
    assert.ok(health.includes(`"${command}"`), `collector must pin absolute command ${command}`);
  }
  assert.match(health, /macOSHealthTimeout\s*=\s*3 \* time\.Second/);
  assert.match(health, /cmd\.WaitDelay\s*=\s*macOSHealthWaitDelay/,
    'a descendant inheriting stdout must not extend command lifetime indefinitely');
  assert.match(health, /macOSHealthOutputLimit\s*=\s*16 \* 1024/);
  assert.match(health, /stdout\.truncated/,
    'bounded output truncation must remain an explicit incomplete observation');
  assert.match(health, /"LC_ALL=C", "LANG=C"/,
    'native posture parsers require a stable C locale');
  assert.doesNotMatch(health, /rustdesk|remoteEndpoint|os\.WriteFile|os\.Remove|exec\.Command\(/i,
    'host-health collector must remain independent of Remote In and local mutation');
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
test('Mac runtime remains independent of Windows, realtime, DB, and SNMP implementations', () => {
  const goSrc = fs.readdirSync(MAC).filter((f) => f.endsWith('.go')).map(readMac).join('\n');
  for (const forbidden of ['agent/EightWestAgent', 'realtime/backend', 'portal/migrations',
    'portal/db', 'snmp_collector', 'snmp_poll']) {
    assert.ok(!goSrc.includes(forbidden), `Mac runtime must not depend on ${forbidden}`);
  }
  assert.doesNotMatch(readMac('go.mod'), /^\s*require(?:\s|\()/m,
    'the Mac runtime must remain standard-library only');
});

/* ── 7. Doc honesty. ──────────────────────────────────────────────────────────────────────────────── */
test('the README is honest about the controlled Mac Remote In pilot', () => {
  const r = readMac('README.md').toLowerCase().replace(/\s+/g, ' '); // collapse line-wraps
  for (const phrase of ['no server', 'presence', 'inventory', 'host health', 'remote in readiness pilot',
    'matching, controlled real-session receipt', 'jamf is an optional future']) {
    assert.ok(r.includes(phrase), `README should state "${phrase}"`);
  }
  assert.ok(r.includes('not yet') && r.includes('job/command execution'),
    'README must keep job/command execution outside the Mac pilot');
});
