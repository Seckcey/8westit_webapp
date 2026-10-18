'use strict';

/**
 * macOS AGENT GUARD — 0.5 native operations + controlled Remote In readiness (test-only).
 *
 * Runs in CI via the existing `node --test "tests/repo/*.test.js"` job. Proves, without a Mac:
 *   1. the Go module vets and its unit tests pass (`go vet ./...`, `go test ./...` in agent-mac/);
 *   2. the agent speaks only the six reviewed portal endpoints and does not invent server surface;
 *   3. native work is macos_operation-only, closed-decoded, durably journaled, result-retried, and runs
 *      arbitrary scripts only through the isolated account; RustDesk remains hash-pinned and password-free;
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

/* ── 2. Only the seven reviewed portal endpoints are called. ─────────────────────────────────────── */
test('the agent calls exactly the seven reviewed native Mac endpoints', () => {
  const src = fs.readdirSync(MAC).filter((f) => f.endsWith('.go')).map(readMac).join('\n');
  const paths = [...src.matchAll(/\/api\/([a-z_]+)\.php/g)].map((m) => m[1]);
  const uniq = [...new Set(paths)].sort();
  assert.deepEqual(uniq, ['desktop_native', 'desktop_pair', 'enroll', 'heartbeat', 'inventory', 'jobs', 'native_telemetry', 'native_update'],
    `agent must hit only the seven reviewed endpoints (plus the companion's validated native path), saw: ${uniq.join(', ')}`);
  // 0.6.0 Westy Companion broker: the agent itself calls only desktop_pair. desktop_native is the
  // companion's endpoint, which the broker validates in the pairing reply and never calls.
  const runtime = fs.readdirSync(MAC).filter((f) => f.endsWith('.go') && !f.endsWith('_test.go')).map(readMac).join('\n');
  const broker = readMac('westy_broker.go');
  assert.equal((runtime.match(/\/api\/desktop_native\.php/g) || []).length, 1,
    'desktop_native must appear in runtime code only as the validated companion path');
  assert.match(broker, /westyNativePath\s*=\s*"\/api\/desktop_native\.php"/);
  assert.equal((runtime.match(/\/api\/desktop_pair\.php/g) || []).length, 1, 'desktop_pair has exactly one runtime caller');
  assert.match(broker, /cli\.postContext\(ctx, "\/api\/desktop_pair\.php", true, westyPairBody\(peer\)\)/,
    'the broker sends only the fixed Mac pairing identity to desktop_pair');
});

/* ── 2b. The Westy Companion broker is local, console-user-only, and chat-only. ──────────────────── */
test('the Westy Companion broker is a local console-user socket with an exact pairing allowlist', () => {
  const broker = readMac('westy_broker.go');
  const darwin = readMac('westy_broker_darwin.go');
  const runtime = fs.readdirSync(MAC).filter((f) => f.endsWith('.go') && !f.endsWith('_test.go')).map(readMac).join('\n');
  // The only listener in the agent is this Unix socket; there is no network server.
  assert.deepEqual([...runtime.matchAll(/net\.Listen[A-Za-z]*\(/g)].map((m) => m[0]), ['net.ListenUnix(']);
  assert.match(darwin, /net\.ListenUnix\("unix"/);
  assert.match(broker, /westyBrokerSocketDir\s*=\s*"\/var\/run\/com\.8westit\.agent"/);
  assert.match(darwin, /os\.Mkdir\(dir, 0o755\)[\s\S]*st\.Uid != 0[\s\S]*os\.Chmod\(path, 0o666\)/,
    'the socket lives in a root-owned 0755 directory');
  // Kernel peer identity (connect-time xucred + audit token) must match the console user.
  assert.match(darwin, /westyLocalPeerCred\s*=\s*0x001/);
  assert.match(darwin, /westyLocalPeerToken\s*=\s*0x006/);
  assert.match(broker, /if cred\[0\] != 0 \|\| token\[1\] != uid \|\| token\[3\] != uid/);
  assert.match(broker, /peer\.UID != b\.deps\.consoleUID\(\)[\s\S]*writer != peer[\s\S]*peer\.UID != b\.deps\.consoleUID\(\)/,
    'the console user is checked on connect, after the request, and again before replying');
  // Exactly two requests, and the pairing reply is an exact allowlist.
  assert.match(broker, /action != "pair" && action != "remote_status"/);
  assert.match(broker, /allowed := map\[string\]bool\{"ok": true, "reason": true, "contract": true, "pairing_id": true,\s*"native_capability": true, "native_url": true, "portal_url": true, "expires_at": true\}/);
  assert.match(broker, /strings\.EqualFold\(parsed\.Host, portal\.Host\)/, 'the native endpoint is pinned to the agent portal origin');
  // The bearer token never leaves the agent through the broker.
  assert.doesNotMatch(broker, /bearerToken\(|\.token\b|Authorization/);
});

/* ── 3. Native execution is closed, durable, bounded, and isolated. ──────────────────────────────── */
test('native jobs are macos_operation-only, closed-decoded, durable, and isolated from agent identity', () => {
  const jobs = readMac('native_jobs.go');
  const operations = readMac('native_operations_darwin.go');
  const main = readMac('main.go');
  assert.match(jobs, /nativeJobSchema\s*=\s*"milepost\.native_job\.v1"/);
  assert.match(jobs, /j\.JobType != "macos_operation"/,
    'the runner must refuse every non-macOS portal job type');
  assert.match(jobs, /func parseNativeJobPayload[\s\S]*DisallowUnknownFields\(\)[\s\S]*trailing JSON data/,
    'the outer job payload must be a closed single JSON object');
  assert.match(jobs, /func decodeArgs[\s\S]*DisallowUnknownFields\(\)[\s\S]*io\.EOF/,
    'every operation argument object must reject extra fields and trailing JSON');
  assert.match(jobs, /j = &jobJournal\{[\s\S]*Phase: "claimed"\}[\s\S]*saveJobJournal\(m\.path, \*j\)[\s\S]*m\.executeClaimed/,
    'the at-most-once claim marker must be durable before execution');
  assert.match(jobs, /Execution outcome is unknown after an agent restart; the job was not re-executed\./,
    'an interrupted execution must become an explicit uncertainty result instead of running twice');
  assert.match(jobs, /postNativeJobResult\(\*j\.Result\)[\s\S]*if ack[\s\S]*removeJobJournal/,
    'completed results must retry from the journal until the portal acknowledges them');
  assert.match(jobs, /maxJobOutputBytes\s*=\s*64 \* 1024/);
  assert.match(main, /go newNativeJobManager\(cli\)\.run\(ctx\)[\s\S]*go runNativeTelemetryLoop\(ctx, cli\)/,
    'job retries and telemetry must run independently of the heartbeat loop');
  assert.doesNotMatch(main, /job execution is unsupported on Mac/,
    'operator logs must not describe the supported 0.5 native worker as unavailable');
  assert.match(main, /native job\(s\) pending; worker polls independently/);

  const commandStart = operations.indexOf('func executeIsolatedCommand');
  const commandEnd = operations.indexOf('func executeDiagnostics', commandStart);
  assert.ok(commandStart >= 0 && commandEnd > commandStart, 'isolated command implementation must exist');
  const command = operations.slice(commandStart, commandEnd);
  assert.match(operations, /const nativeJobUser = "_milepostjobs"/);
  assert.match(command, /syscall\.Credential\{Uid: uint32\(uid\), Gid: uint32\(gid\), Groups: \[\]uint32\{\}\}/,
    'the command identity must have no supplemental groups');
  assert.match(command, /runNative\(ctx, "\/bin\/sh", \[\]string\{"-s"\}, a\.Script, cred, dir\)/,
    'v1 commands must use the fixed isolated /bin/sh contract');
  assert.doesNotMatch(command, /json:"(?:argv|env|cwd)"|configPath|bearerToken|enrollment/i,
    'the command contract must not accept process overrides or expose agent credentials/config');
  assert.match(operations, /trustedOperationsPolicyPresent\(\)/,
    'privileged capability advertisement must remain gated by the root-owned local policy');
});

test('RustDesk provisioning is exact, pinned, and password-free', () => {
  const all = fs.readdirSync(MAC).filter((f) => f.endsWith('.go')).map(readMac).join('\n');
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
  // Password discipline (founder decision 2026-10-18): Mac 0.6.0 sets RustDesk's permanent password
  // itself, as the Windows agent does. The value reaches exactly one direct, unlogged RustDesk call, is
  // never persisted, and rides the heartbeat only as the in-memory handoff awaiting the portal digest.
  const hb = readMac('portal.go');
  const body = hb.slice(hb.indexOf('func heartbeatBody'), hb.indexOf('func heartbeatBody') + 1100);
  assert.ok(body.includes('rustdesk_id') && body.includes('rustdesk_status'),
    'M1 heartbeat must carry the ID and bounded readiness status');
  assert.match(body, /["']rustdesk_pass["']\s*:\s*rd\.ManagedCredential,/,
    'Mac heartbeat may carry only the offered managed credential');
  const credential = readMac('rustdesk_credential.go');
  const runtime = fs.readdirSync(MAC).filter((f) => f.endsWith('.go') && !f.endsWith('_test.go'))
    .map(readMac).join('\n');
  assert.equal((runtime.match(/"--password"/g) || []).length, 1,
    'the unattended password may reach exactly one RustDesk argument list');
  assert.match(credential, /exec\.CommandContext\(commandCtx, rustDeskBin, "--password", password\)/,
    'the only password call executes the trusted binary directly');
  assert.doesNotMatch(credential, /\/bin\/sh|\blog\./, 'the credential path never uses a shell or logs');
  assert.match(credential, /func \(h \*rdCredentialHandoff\) offer[\s\S]*remote\.Configuration\.Credential != "agent_managed"/,
    'the pending value is offered only beside a same-heartbeat agent_managed fact');
  const config = readMac('config.go');
  assert.match(config, /RustDeskCredentialRotate bool `json:"-"`/, 'the rotation request is never persisted');
  assert.doesNotMatch(config, /json:"rustdesk_credential_(?:pending|value|password)/,
    'state must never persist a managed password');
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
test('the README is honest about 0.6 operations and remaining physical Mac acceptance', () => {
  const r = readMac('README.md').toLowerCase().replace(/\s+/g, ' '); // collapse line-wraps
  for (const phrase of ['0.6.0', 'native operations', 'managed unattended password', 'attended',
    'westy companion', 'durable native jobs', 'isolated script identity',
    'constrained locally allowlisted root operations', 'independent recovery watchdog', 'no server',
    'matching successful operator receipt', "apple's privacy grants", 'real lab evidence']) {
    assert.ok(r.includes(phrase), `README should state "${phrase}"`);
  }
  assert.ok(r.includes('not proof of production-ready unattended mac support'),
    'README must distinguish implemented operations from physical Mac and remote-consent acceptance');
});
