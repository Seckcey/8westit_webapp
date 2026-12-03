'use strict';
/**
 * The page behind a setup link: what a client's employee sees when the link cannot be used.
 *
 * Serves the REAL portal/public/download.php with the real lib/installer_delivery.php and
 * lib/setup_link_page.php from a temporary folder, over PHP's own web server, and asks it the way a
 * browser would. Only configuration, the database lookup and the audit log are stand-ins. Made-up
 * values throughout; nothing here is a real key, token or address.
 *
 * It proves that every way a link can fail to be usable is one identical page (so a failure never says
 * whether a link exists), that a server that is not set up says so without saying why, that the why
 * goes to the server's log and never holds a key or a token, and that the status codes and the two
 * successful downloads are what they were.
 *
 * The Mac and Linux installer addresses (mac-install.php, linux-install.php) are served the same way.
 * A Terminal fetches those, so they give the same two sentences as plain text.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawn, execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const PORT = 18991;
const BASE = `http://127.0.0.1:${PORT}`;
const PORT_INSTALLERS = 18992;
const STOPPED_TEXT = 'This setup link has stopped working. Ask your IT provider for a new one.';
const UNAVAILABLE_TEXT = "Setup isn't available right now. Ask your IT provider to try again later.";
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const STOPPED = '<h1>This setup link has stopped working.</h1><p>Ask your IT provider for a new one.</p>';
const UNAVAILABLE = '<h1>Setup isn&#039;t available right now.</h1><p>Ask your IT provider to try again later.</p>';

function phpAvailable() {
  try { execFileSync('php', ['-v'], { stdio: 'ignore' }); return true; } catch { return false; }
}

function buildFixture() {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-setup-link-'));
  for (const dir of ['public', 'lib', 'resources', 'installers']) fs.mkdirSync(path.join(root, dir));
  const copy = (from, to) => fs.copyFileSync(path.join(REPO_ROOT, 'portal', from), path.join(root, to));
  copy('public/download.php', 'public/download.php');
  copy('lib/installer_delivery.php', 'lib/installer_delivery.php');
  copy('lib/installer_funnel.php', 'lib/installer_funnel.php');
  copy('lib/setup_link_page.php', 'lib/setup_link_page.php');
  copy('lib/asset_version.php', 'lib/asset_version.php');
  copy('resources/immutable_installer_bootstrap.ps1', 'resources/immutable_installer_bootstrap.ps1');
  copy('public/mac-install.php', 'public/mac-install.php');
  copy('public/linux-install.php', 'public/linux-install.php');
  copy('lib/mac_installer.php', 'lib/mac_installer.php');
  copy('lib/linux_installer.php', 'lib/linux_installer.php');
  // Made-up packages. The Mac one for the other chip is deliberately absent, and the Linux one for the
  // other chip is deliberately not the one that was reviewed.
  fs.mkdirSync(path.join(root, 'installers', 'mac'));
  fs.mkdirSync(path.join(root, 'installers', 'linux'));
  fs.writeFileSync(path.join(root, 'installers', 'mac', 'milepost-agent-arm64'), 'MADE-UP-MAC-AGENT-BYTES');
  fs.writeFileSync(path.join(root, 'installers', 'linux', 'milepost-agent-amd64.deb'), 'MADE-UP-LINUX-PACKAGE-BYTES');
  fs.writeFileSync(path.join(root, 'installers', 'linux', 'milepost-agent-arm64.deb'), 'NOT-THE-REVIEWED-PACKAGE');
  // A made-up installer template: some bytes, the placeholder the legacy path fills in, some more bytes.
  const placeholder = '8WESTIT-ENROLLKEY-PLACEHOLDER-'.padEnd(64, '0');
  fs.writeFileSync(path.join(root, 'installers', 'agent-template-full.msi'), 'MADE-UP-INSTALLER-BYTES ' + placeholder + ' END');
  fs.writeFileSync(path.join(root, 'installers', 'agent-template-lite.msi'), 'MADE-UP-INSTALLER-BYTES WITH NO PLACEHOLDER');
  // Configuration, the audit log and the server's own log. What is "broken" is chosen per request.
  fs.writeFileSync(path.join(root, 'lib', 'bootstrap.php'), `<?php
declare(strict_types=1);
define('APP_ROOT', dirname(__DIR__));
ini_set('log_errors', '1'); ini_set('error_log', APP_ROOT . '/server.log'); ini_set('display_errors', '0');
function fixture_break(): string { return (string)($_SERVER['HTTP_X_FIXTURE_BREAK'] ?? ''); }
function cfg(string $key, $default = null) {
    $config = [
        'installer_delivery' => ['mode' => ($_SERVER['HTTP_X_FIXTURE_MODE'] ?? 'immutable')],
        'base_url' => fixture_break() === 'base_url' ? 'http://plain.example.test' : 'https://portal.example.test',
        'app_secret' => fixture_break() === 'app_secret' ? 'short' : str_repeat('s', 64),
        'mac_agent' => fixture_break() === 'mac_off' ? ['enabled' => false] : ['enabled' => true,
            'sha256_arm64' => fixture_break() === 'mac_pins' ? '' : hash_file('sha256', APP_ROOT . '/installers/mac/milepost-agent-arm64'),
            'sha256_amd64' => fixture_break() === 'mac_pins' ? '' : str_repeat('b', 64),
            'companion_sha256' => fixture_break() === 'companion_pin' ? str_repeat('c', 64) : null],
        'linux_agent' => fixture_break() === 'linux_off' ? ['enabled' => 1] : ['enabled' => true,
            'sha256_amd64' => hash_file('sha256', APP_ROOT . '/installers/linux/milepost-agent-amd64.deb'),
            'sha256_arm64' => str_repeat('a', 64),
            'package_version' => fixture_break() === 'linux_release' ? '' : '1.2.3',
            'source_commit' => str_repeat('d', 40)],
        'native_agent_management' => ['update_public_key' => fixture_break() === 'update_key' ? 'not-a-public-key' : ''],
    ];
    return $config[$key] ?? $default;
}
function enforce_https(): void {}
function db(): ?PDO { return null; }
function mp_audit_has_tenant_column(): bool { return fixture_break() !== 'tenant_column'; }
function audit(...$args): void {
    if (fixture_break() === 'audit') throw new RuntimeException('fixture audit unavailable');
    $scope = $GLOBALS['fixture_tenant'] ?? 'unscoped';
    file_put_contents(APP_ROOT . '/audit.log', $scope . ' | ' . implode(' | ', array_map('strval', array_slice($args, 2))) . "\\n", FILE_APPEND);
}
if (fixture_break() === 'ps1') { @rename(APP_ROOT . '/resources/immutable_installer_bootstrap.ps1', APP_ROOT . '/resources/away.ps1'); }
elseif (is_file(APP_ROOT . '/resources/away.ps1')) { @rename(APP_ROOT . '/resources/away.ps1', APP_ROOT . '/resources/immutable_installer_bootstrap.ps1'); }
if (fixture_break() === 'template') { @rename(APP_ROOT . '/installers/agent-template-full.msi', APP_ROOT . '/installers/away.msi'); }
elseif (is_file(APP_ROOT . '/installers/away.msi')) { @rename(APP_ROOT . '/installers/away.msi', APP_ROOT . '/installers/agent-template-full.msi'); }
`);
  fs.writeFileSync(path.join(root, 'lib', 'customer_portal.php'), `<?php
function mp_cp_enrollment_guard($db, ?array $row, int $now): bool { return empty($row['guard_blocked']); }
`);
  // Four setup links: 1 is good, 2 is switched off, 3 has expired, 4 is refused by the customer guard.
  // Link 5 is good and delivers the installer without the remote tool (the template with no placeholder).
  fs.writeFileSync(path.join(root, 'lib', 'tenancy.php'), `<?php
function fixture_rows(): array {
    $row = static fn(int $id, array $more = []): array => $more + ['id' => $id, 'client_name' => 'Harbor Dental', 'is_active' => 1,
        'expires_at' => null, 'bundle_rustdesk' => 1, 'enroll_key' => str_repeat(dechex($id), 64),
        'key_value' => str_repeat(dechex($id), 64)];
    return [1 => $row(1), 2 => $row(2, ['is_active' => 0]), 3 => $row(3, ['expires_at' => '2020-01-01 00:00:00']),
        4 => $row(4, ['guard_blocked' => true]), 5 => $row(5, ['bundle_rustdesk' => 0])];
}
function mp_enroll_tenant_gate(?array $row): array {
    $ok = $row !== null && fixture_break() !== 'owner';
    return ['ok' => $ok, 'tenant_id' => $ok ? 1 : null];
}
function tenant_scope(int $tenant, callable $run) {
    $GLOBALS['fixture_tenant'] = $tenant;
    try { return $run(); } finally { unset($GLOBALS['fixture_tenant']); }
}
function tenant_resolve_by(string $kind, $value): ?array {
    file_put_contents(APP_ROOT . '/lookups.log', "lookup\\n", FILE_APPEND);
    $rows = fixture_rows();
    if ($kind === 'enrollment_key_id') return $rows[(int)$value] ?? null;
    foreach ($rows as $row) { if ($row['is_active'] === 1 && hash_equals($row['enroll_key'], (string)$value)) return $row; }   // active keys only, as the real one
    return null;
}
`);
  // Test-only: a share token for a link's row number, made by the real function.
  fs.writeFileSync(path.join(root, 'public', '__token.php'), `<?php
require __DIR__ . '/../lib/installer_delivery.php';
echo id_make_share_token(id_derive_subkey(str_repeat('s', 64)), (int)($_GET['id'] ?? 0));
`);
  // Test-only: a short-lived install ticket for a link's row number, made by the real function.
  fs.writeFileSync(path.join(root, 'public', '__ticket.php'), `<?php
require __DIR__ . '/../lib/installer_delivery.php';
echo id_make_install_ticket(id_derive_subkey(str_repeat('s', 64)), (int)($_GET['id'] ?? 0), 300, time());
`);
  return root;
}

test('the page behind a setup link: one page for every link that cannot be used, and the downloads as they were', async (t) => {
  if (!phpAvailable()) {
    if (IN_CI) assert.fail('php is unavailable in CI: the setup link page test must not skip');
    t.skip('php CLI not available locally');
    return;
  }
  const root = buildFixture();
  const server = spawn('php', ['-S', `127.0.0.1:${PORT}`, '-t', path.join(root, 'public')], { stdio: 'ignore' });
  t.after(() => { server.kill(); fs.rmSync(root, { recursive: true, force: true }); });
  for (let i = 0; i < 60; i++) {
    try { if ((await fetch(`${BASE}/__token.php?id=1`)).ok) break; } catch { /* not up yet */ }
    if (i === 59) assert.fail('the test web server did not start');
    await new Promise((r) => setTimeout(r, 100));
  }
  const token = async (id) => (await (await fetch(`${BASE}/__token.php?id=${id}`)).text()).trim();
  const ask = async (query, headers = {}) => {
    const response = await fetch(`${BASE}/download.php${query}`, { headers, redirect: 'manual' });
    return { status: response.status, body: await response.text(), type: response.headers.get('content-type') || '',
      disposition: response.headers.get('content-disposition') || '', cache: response.headers.get('cache-control') || '' };
  };
  const serverLog = () => (fs.existsSync(path.join(root, 'server.log')) ? fs.readFileSync(path.join(root, 'server.log'), 'utf8') : '');
  const good = await token(1);

  // ── The signed-link path (immutable delivery) ──────────────────────────────────────────────────
  const failures = {
    'no token at all': await ask(''),
    'a token that is not one': await ask('?t=not-a-token'),
    'a real token with one letter changed': await ask('?t=' + good.slice(0, -1) + (good.endsWith('A') ? 'B' : 'A')),
    'a link that does not exist': await ask('?t=' + await token(99)),
    'a link that was switched off': await ask('?t=' + await token(2)),
    'a link that has expired': await ask('?t=' + await token(3)),
    'a link the customer guard refuses': await ask('?t=' + await token(4)),
  };
  const first = failures['no token at all'];
  assert.ok(first.body.startsWith('<!doctype html>') && first.body.includes(STOPPED), 'the page says the link has stopped working and what to do');
  assert.ok(first.body.includes('alt="Milepost"') && first.body.includes('<meta name="robots" content="noindex, nofollow">'));
  assert.strictEqual(first.type, 'text/html; charset=utf-8', 'the page says it is a page');
  for (const [what, answer] of Object.entries(failures)) {
    assert.strictEqual(answer.status, 404, `${what}: still 404`);
    assert.strictEqual(answer.body, first.body, `${what}: the same page, byte for byte, so a failure never says whether a link exists`);
  }
  assert.doesNotMatch(first.body, /deployment|token|disabled|expired|not valid|client|Harbor|script|<form|<a /i, 'the page explains nothing about the link, names nobody, and offers nothing to press');

  // The server is not set up: a different sentence, no reason on the page, the reason in the server's log.
  const before = serverLog();
  const notSetUp = {
    base_url: [500, await ask('?t=' + good, { 'X-Fixture-Break': 'base_url' })],
    app_secret: [500, await ask('?t=' + good, { 'X-Fixture-Break': 'app_secret' })],
    ps1: [503, await ask('?t=' + good, { 'X-Fixture-Break': 'ps1' })],
  };
  for (const [what, [status, answer]] of Object.entries(notSetUp)) {
    assert.strictEqual(answer.status, status, `${what}: still ${status}`);
    assert.ok(answer.body.includes(UNAVAILABLE), `${what}: says setup is not available right now`);
    assert.strictEqual(answer.body, notSetUp.base_url[1].body, `${what}: the same page whatever the reason`);
    assert.strictEqual(answer.type, 'text/html; charset=utf-8');
    assert.doesNotMatch(answer.body, /base_url|app_secret|HTTPS|bootstrap|\.ps1|configured|Admin|installers/i, `${what}: the reason is not on the page`);
  }
  assert.notStrictEqual(notSetUp.base_url[1].body, first.body, 'a server that is not set up does not read as a link that stopped working');
  const logged = serverLog().slice(before.length);
  assert.match(logged, /\[milepost setup link\] download\.php: base_url is not an HTTPS address a \.cmd can carry/);
  assert.match(logged, /\[milepost setup link\] download\.php: app_secret is not usable for immutable delivery/);
  assert.match(logged, /\[milepost setup link\] download\.php: resources\/immutable_installer_bootstrap\.ps1 is missing/);
  assert.ok(!logged.includes(good) && !/s{64}/.test(logged), 'the log holds the reason and never the token or the secret');
  assert.strictEqual(serverLog().split('[milepost setup link]').length - 1, 3, 'a link that stopped working writes nothing to the server log');

  // The download itself is what it was: a .cmd, never cached, with no key in it.
  const cmd = await ask('?t=' + good);
  assert.strictEqual(cmd.status, 200);
  assert.strictEqual(cmd.type, 'application/octet-stream');
  assert.match(cmd.disposition, /^attachment; filename="[^"]+\.cmd"$/);
  assert.match(cmd.cache, /no-store/);
  assert.ok(!cmd.body.includes('<!doctype') && !cmd.body.includes('<html') && cmd.body.length > 200, 'a script, not a page');
  assert.ok(!cmd.body.includes('1'.repeat(64)), 'with no enrollment key in it');
  // The single-worker fixture serves its next request after the download's deferred audit finishes.
  await token(1);
  assert.match(fs.readFileSync(path.join(root, 'audit.log'), 'utf8'), /agent_download_immutable \| client=Harbor Dental variant=full/);
  assert.match(fs.readFileSync(path.join(root, 'audit.log'), 'utf8'), / variant=full dl=[a-f0-9]{16}$/m);
  const auditLog = () => fs.readFileSync(path.join(root, 'audit.log'), 'utf8');
  assert.match(auditLog(), /^1 \| agent_download_immutable /m);
  for (const missing of ['owner', 'tenant_column']) {
    const before = auditLog();
    const download = await ask('?t=' + good, { 'X-Fixture-Break': missing });
    assert.strictEqual(download.status, 200);
    assert.strictEqual(download.type, 'application/octet-stream');
    await token(1);
    assert.match(auditLog().slice(before.length), /^unscoped \| agent_download_immutable \| client=Harbor Dental variant=full dl=[a-f0-9]{16}\n$/, missing);
  }
  const noAudit = await ask('?t=' + good, { 'X-Fixture-Break': 'audit' });
  assert.strictEqual(noAudit.status, 200);
  assert.strictEqual(noAudit.type, 'application/octet-stream');
  assert.ok(noAudit.body.startsWith('@setlocal'));

  // A working share link exercises the lookup observer before we check either refusal path.
  const legacy = { 'X-Fixture-Mode': 'legacy' };
  const key = (id) => String(id.toString(16)).repeat(64);
  const lookupSize = () => fs.statSync(path.join(root, 'lookups.log'), { throwIfNoEntry: false })?.size ?? 0;
  const beforeControl = lookupSize();
  assert.strictEqual((await ask('?t=' + good)).status, 200);
  await token(1);   // finish the control's deferred audit before measuring the logs
  const afterControl = lookupSize();
  assert.ok(afterControl > beforeControl, 'the valid share link caused a lookup');

  const auditBeforeLegacy = auditLog();
  const logBeforeLegacy = serverLog();
  for (const query of ['', '?k=not-a-key', '?k=' + 'e'.repeat(64), '?k=' + key(2), '?k=' + key(3),
    '?k=' + key(4), '?k=' + key(1), '?key=' + key(1), '?k=' + key(5), '?t=' + good]) {
    const answer = await ask(query, legacy);
    assert.strictEqual(answer.status, 503);
    assert.strictEqual(answer.type, 'text/html; charset=utf-8');
    assert.strictEqual(answer.disposition, '');
    assert.strictEqual(answer.body, notSetUp.base_url[1].body);
    assert.ok(!answer.body.includes('MADE-UP-INSTALLER-BYTES') && !answer.body.includes(key(1)) && !answer.body.includes(key(5)));
  }
  await token(1);   // the single worker has finished the last refusal before we read its logs
  const legacyLog = serverLog().slice(logBeforeLegacy.length);
  const lines = legacyLog.trimEnd().split(/\r?\n/).map(line => line.replace(/^\[[^\]]+\] (?=\[milepost setup link\])/, ''));
  assert.deepStrictEqual(lines, Array(10).fill('[milepost setup link] Windows installer delivery requires installer_delivery.mode to be immutable.'));
  assert.doesNotMatch(legacyLog, /agent-template|not-a-key|[a-f0-9]{64}/i);
  assert.ok(!legacyLog.includes(good), 'the diagnostic never contains the share token');
  assert.strictEqual(lookupSize(), afterControl);
  assert.strictEqual(auditLog(), auditBeforeLegacy);

  const keyOnly = await ask('?k=' + key(1));
  assert.strictEqual(keyOnly.status, 404);
  assert.strictEqual(keyOnly.body, first.body);
  assert.strictEqual(lookupSize(), afterControl);
});

test('the Mac and Linux installer addresses: the same two sentences as plain text, and the installers as they were', async (t) => {
  if (!phpAvailable()) {
    if (IN_CI) assert.fail('php is unavailable in CI: the installer address test must not skip');
    t.skip('php CLI not available locally');
    return;
  }
  const root = buildFixture();
  const base = `http://127.0.0.1:${PORT_INSTALLERS}`;
  const server = spawn('php', ['-S', `127.0.0.1:${PORT_INSTALLERS}`, '-t', path.join(root, 'public')], { stdio: 'ignore' });
  t.after(() => { server.kill(); fs.rmSync(root, { recursive: true, force: true }); });
  for (let i = 0; i < 60; i++) {
    try { if ((await fetch(`${base}/__token.php?id=1`)).ok) break; } catch { /* not up yet */ }
    if (i === 59) assert.fail('the test web server did not start');
    await new Promise((r) => setTimeout(r, 100));
  }
  const made = async (what, id) => (await (await fetch(`${base}/__${what}.php?id=${id}`)).text()).trim();
  const ask = async (file, query, headers = {}) => {
    const response = await fetch(`${base}/${file}${query}`, { headers, redirect: 'manual' });
    return { status: response.status, body: await response.text(), type: response.headers.get('content-type') || '',
      disposition: response.headers.get('content-disposition') || '', cache: response.headers.get('cache-control') || '' };
  };
  const serverLog = () => (fs.existsSync(path.join(root, 'server.log')) ? fs.readFileSync(path.join(root, 'server.log'), 'utf8') : '');
  const good = await made('token', 1);
  const ticket = await made('ticket', 1);
  const withTicket = (value, more = {}) => ({ Authorization: 'Milepost-Install ' + value, ...more });
  const seen = [good, ticket];   // nothing that lets a computer in may reach a log or a failure

  for (const [file, off, packageQuery] of [['mac-install.php', 'mac_off', '?bin=sparc'], ['linux-install.php', 'linux_off', '?package=sparc']]) {
    // ── A link that cannot be used: one sentence, 404, whatever the reason ─────────────────────────
    const failures = {
      'no token at all': await ask(file, ''),
      'a token that is not one': await ask(file, '?t=not-a-token'),
      'a real token with one letter changed': await ask(file, '?t=' + good.slice(0, -1) + (good.endsWith('A') ? 'B' : 'A')),
      'a link that does not exist': await ask(file, '?t=' + await made('token', 99)),
      'a link that was switched off': await ask(file, '?t=' + await made('token', 2)),
      'a link that has expired': await ask(file, '?t=' + await made('token', 3)),
      'a link the customer guard refuses': await ask(file, '?t=' + await made('token', 4)),
      'delivery switched off on the server': await ask(file, '?t=' + good, { 'X-Fixture-Break': off }),
      'a server whose secret is not usable': await ask(file, '?t=' + good, { 'X-Fixture-Break': 'app_secret' }),
      'the key asked for with no ticket': await ask(file, '?key=1'),
      'the key asked for with a ticket that is not one': await ask(file, '?key=1', withTicket('not-a-ticket')),
      'the key asked for with a ticket for a link that was switched off': await ask(file, '?key=1', withTicket(await made('ticket', 2))),
      'a package for a chip nobody makes': await ask(file, packageQuery, withTicket(ticket)),
    };
    for (const [what, answer] of Object.entries(failures)) {
      assert.strictEqual(answer.status, 404, `${file}, ${what}: still 404`);
      assert.strictEqual(answer.body, STOPPED_TEXT, `${file}, ${what}: the one sentence, so a failure never says whether a link exists`);
      assert.strictEqual(answer.type, 'text/plain; charset=utf-8', `${file}, ${what}: plain text for a Terminal`);
    }
  }
  assert.strictEqual(serverLog().split('[milepost setup link]').length - 1, 0, 'a link that cannot be used writes nothing to the server log');

  // ── A server that is not set up to deliver: the other sentence, the reason only in the server's log ──
  const notSetUp = [
    ['mac-install.php', 500, await ask('mac-install.php', '?t=' + good, { 'X-Fixture-Break': 'base_url' }), 'mac-install.php: base_url is not a supported HTTPS origin and path'],
    ['mac-install.php', 503, await ask('mac-install.php', '?t=' + good, { 'X-Fixture-Break': 'mac_pins' }), 'mac-install.php: mac_agent has no reviewed binary digests'],
    ['mac-install.php', 503, await ask('mac-install.php', '?key=1', withTicket(ticket, { 'X-Fixture-Break': 'mac_pins' })), 'mac-install.php: mac_agent has no reviewed binary digests'],
    ['mac-install.php', 503, await ask('mac-install.php', '?bin=amd64', withTicket(ticket)), 'mac-install.php: installers/mac/milepost-agent-amd64 is missing (place it in installers/mac)'],
    ['mac-install.php', 503, await ask('mac-install.php', '?companion=1', withTicket(ticket, { 'X-Fixture-Break': 'companion_pin' })), 'mac-install.php: installers/mac/westy-companion.zip is missing (place it in installers/mac)'],
    ['mac-install.php', 500, await ask('mac-install.php', '?t=' + good, { 'X-Fixture-Break': 'update_key' }), 'mac-install.php: the installer script could not be rendered safely'],
    ['linux-install.php', 500, await ask('linux-install.php', '?t=' + good, { 'X-Fixture-Break': 'base_url' }), 'linux-install.php: base_url is not a supported HTTPS origin and path'],
    ['linux-install.php', 503, await ask('linux-install.php', '?t=' + good, { 'X-Fixture-Break': 'linux_release' }), 'linux-install.php: linux_agent has no reviewed package evidence'],
    ['linux-install.php', 503, await ask('linux-install.php', '?key=1', withTicket(ticket, { 'X-Fixture-Break': 'linux_release' })), 'linux-install.php: linux_agent has no reviewed package evidence'],
    ['linux-install.php', 503, await ask('linux-install.php', '?package=arm64', withTicket(ticket)), 'linux-install.php: installers/linux/milepost-agent-arm64.deb does not match its reviewed digest'],
    ['linux-install.php', 500, await ask('linux-install.php', '?t=' + good, { 'X-Fixture-Break': 'update_key' }), 'linux-install.php: the installer script could not be rendered safely'],
  ];
  const logged = serverLog();
  for (const [file, status, answer, reason] of notSetUp) {
    assert.strictEqual(answer.status, status, `${reason}: still ${status}`);
    assert.strictEqual(answer.body, UNAVAILABLE_TEXT, `${reason}: says setup is not available right now, and not why`);
    assert.strictEqual(answer.type, 'text/plain; charset=utf-8');
    assert.ok(logged.includes('[milepost setup link] ' + reason), `${file}: the reason is in the server's log: ${reason}`);
  }
  assert.strictEqual(logged.split('[milepost setup link]').length - 1, notSetUp.length, 'one log line for each, and no other');
  for (const secret of [...seen, '1'.repeat(64), 's'.repeat(64)]) {
    assert.ok(!logged.includes(secret), 'the log never holds a token, a ticket, a key or the secret');
  }

  // ── What a working link gives is what it gave ──────────────────────────────────────────────────
  const macScript = await ask('mac-install.php', '?t=' + good);
  const linuxScript = await ask('linux-install.php', '?t=' + good);
  for (const [name, script, address] of [['Mac', macScript, 'mac-install.php'], ['Linux', linuxScript, 'linux-install.php']]) {
    assert.strictEqual(script.status, 200, `${name}: a working link still gives the installer script`);
    assert.strictEqual(script.type, 'text/plain; charset=utf-8');
    assert.match(script.cache, /no-store/);
    assert.ok(script.body.startsWith('#!') && script.body.includes("BASE='https://portal.example.test'") && script.body.includes('${BASE}/' + address + '?'), `${name}: a script, for this portal`);
    assert.ok(!script.body.includes('1'.repeat(64)) && !script.body.includes(STOPPED_TEXT) && !script.body.includes(UNAVAILABLE_TEXT), `${name}: with no enrollment key in it`);
  }
  for (const file of ['mac-install.php', 'linux-install.php']) {
    const key = await ask(file, '?key=1', withTicket(ticket));
    assert.strictEqual(key.status, 200);
    assert.strictEqual(key.body, '1'.repeat(64), `${file}: the key, to a valid ticket only`);
  }
  const macAgent = await ask('mac-install.php', '?bin=arm64', withTicket(ticket));
  assert.deepStrictEqual([macAgent.status, macAgent.type, macAgent.body], [200, 'application/octet-stream', 'MADE-UP-MAC-AGENT-BYTES']);
  const linuxPackage = await ask('linux-install.php', '?package=amd64', withTicket(ticket));
  assert.deepStrictEqual([linuxPackage.status, linuxPackage.type, linuxPackage.body], [200, 'application/vnd.debian.binary-package', 'MADE-UP-LINUX-PACKAGE-BYTES']);
  assert.strictEqual(linuxPackage.disposition, 'attachment; filename="milepost-agent-1.2.3-amd64.deb"');
  const audit = fs.readFileSync(path.join(root, 'audit.log'), 'utf8');
  assert.match(audit, /mac_agent_download \| client=Harbor Dental/);
  assert.match(audit, /linux_agent_download \| client=Harbor Dental/);
});

test('the installer addresses write no sentence of their own, and decide nothing new', () => {
  const expected = {
    'portal/public/mac-install.php': ['404 false', '500 true', '503 true', '503 true', '503 true', '503 true', '503 true', '503 true', '503 true', '503 true', '500 true'],
    'portal/public/linux-install.php': ['404 false', '500 true', '503 true', '503 true', '503 true', '503 true', '503 true', '500 true'],
  };
  for (const [file, statuses] of Object.entries(expected)) {
    const page = read(file);
    assert.ok(page.includes("require_once __DIR__ . '/../lib/setup_link_page.php';"), file);
    assert.doesNotMatch(page, /exit\('|exit\("|http_response_code\(/, `${file}: every failure goes through the two sentences`);
    assert.doesNotMatch(page, /mp_setup_link_fail_page\(/, `${file}: plain text, because a Terminal fetches it`);
    // the status codes are the ones each failure had, in the order they are written
    const calls = [...page.matchAll(/mp_setup_link_fail_text\((\$code|\$status|\d{3}), (true|false)/g)]
      .map((m) => `${/^\d/.test(m[1]) ? m[1] : '404'} ${m[2]}`);
    assert.deepStrictEqual(calls, statuses, file);
    // a link's own failure writes no reason anywhere; only the server's own faults are logged, and
    // a log line holds nothing but fixed words and one of two fixed chip names
    assert.doesNotMatch(page, /mp_setup_link_fail_text\((\$code|\$status|\d{3}), false, /);
    for (const logged of page.match(/mp_setup_link_fail_text\(\d{3}, true, [^;]*;/g) || []) {
      assert.doesNotMatch(logged, /\$key|\$ticket|\$subkey|\$_GET|\$_SERVER|\$dep\b|\$deployment\b|\$rowId|\$e\b|getMessage/, `no key, ticket, token or link in a log line: ${logged}`);
      const variables = logged.match(/\$[A-Za-z_]+/g) || [];
      assert.ok(variables.every((name) => name === '$arch' || name === '$architecture'), `only the chip name: ${logged}`);
    }
  }
  const mac = read('portal/public/mac-install.php');
  const linux = read('portal/public/linux-install.php');
  // the chip name reaches a log line only after it is checked against the two it may be
  assert.ok(mac.indexOf("if ($arch !== 'arm64' && $arch !== 'amd64') { mac_fail(404); }") > 0
    && mac.indexOf("if ($arch !== 'arm64' && $arch !== 'amd64') { mac_fail(404); }") < mac.indexOf("'mac-install.php: installers/mac/milepost-agent-' . $arch"));
  assert.ok(linux.indexOf("if (!in_array($architecture, ['amd64', 'arm64'], true)) linux_install_fail();") > 0
    && linux.indexOf("if (!in_array($architecture, ['amd64', 'arm64'], true)) linux_install_fail();") < linux.indexOf("'linux-install.php: installers/linux/milepost-agent-' . $architecture"));
  // the existence-hiding failure is still the one function each address had, and still 404 unless told
  assert.match(mac, /function mac_fail\(int \$code = 404\): void\n\{\n    mp_setup_link_fail_text\(\$code, false\);\n\}/);
  assert.match(linux, /function linux_install_fail\(int \$status = 404\): never\n\{\n    mp_setup_link_fail_text\(\$status, false\);\n\}/);
  assert.doesNotMatch(mac + linux, /mac_fail\((?!404\)|int )|linux_install_fail\((?!\)|int )/, 'no caller passes another status');
  // the ticket is still read from the header only, and the audit line still names the client only
  for (const page of [mac, linux]) {
    assert.match(page, /id_extract_install_ticket\(\$_SERVER\)/);
    assert.doesNotMatch(page, /audit\([^\n]*(?:\$ticket|\$key|key_value)/);
  }
});

test('the page is presentation only, and download.php decides nothing new', () => {
  const lib = read('portal/lib/setup_link_page.php');
  const page = read('portal/public/download.php');
  // two sentences, written once
  assert.ok(lib.includes("const MP_SETUP_LINK_STOPPED     = 'This setup link has stopped working. Ask your IT provider for a new one.';"));
  assert.ok(lib.includes('const MP_SETUP_LINK_UNAVAILABLE = "Setup isn\'t available right now. Ask your IT provider to try again later.";'));
  // the library reads nothing about the request, the database or a session
  const code = lib.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.doesNotMatch(code, /\$_(GET|POST|REQUEST|SERVER|COOKIE|SESSION)\b|\bdb\(\)|\bcfg\(|session_start|setcookie/);
  // the only headers it sets say what the answer is: a page, or plain text
  assert.deepStrictEqual(code.match(/\bheader\('[^']*'\);/g), ["header('Content-Type: text/html; charset=utf-8');", "header('Content-Type: text/plain; charset=utf-8');"]);
  assert.match(code, /function mp_setup_link_fail_page\([^)]*\): never\n\{\n    if \(\$serverSide\) mp_setup_link_log\(\$logDetail\);\n    http_response_code\(\$status\);\n    header\('Content-Type: text\/html; charset=utf-8'\);/);
  assert.match(code, /function mp_setup_link_fail_text\([^)]*\): never\n\{\n    if \(\$serverSide\) mp_setup_link_log\(\$logDetail\);\n    http_response_code\(\$status\);\n    header\('Content-Type: text\/plain; charset=utf-8'\);/);
  assert.match(code, /htmlspecialchars\(\$s, ENT_QUOTES, 'UTF-8'\)/);
  // download.php no longer writes a sentence of its own, and its status codes are the ones it had
  assert.doesNotMatch(page, /exit\('|exit\("/, 'every failure goes through the one page');
  const calls = [...page.matchAll(/mp_setup_link_fail_page\((\d{3}), (true|false)/g)].map((m) => `${m[1]} ${m[2]}`);
  assert.deepStrictEqual(calls, ['404 false', '500 true', '500 true', '503 true', '503 true']);
  assert.ok(page.trimEnd().endsWith("mp_setup_link_fail_page(503, true, 'Windows installer delivery requires installer_delivery.mode to be immutable.');"));
  // a link's own failure never writes a reason anywhere; only the server's own faults are logged
  assert.doesNotMatch(page, /mp_setup_link_fail_page\(\d{3}, false, /);
  for (const logged of page.match(/mp_setup_link_fail_page\(\d{3}, true, [^;]*;/g) || []) {
    assert.doesNotMatch(logged, /\$key|\$ticket|\$subkey|\$_GET|\$dep\b|app_secret'\s*\)/, `no key, ticket or token in a log line: ${logged}`);
  }
  assert.ok(page.includes('IMMUTABLE ENROLLMENT DELIVERY') && !page.includes('LEGACY BYTE-PATCH DELIVERY'));
  assert.strictEqual(page.split('substr_replace(').length - 1, 0);
  assert.ok(page.includes("audit(null, null, 'agent_download_immutable',") && !page.includes("'agent_download',"));
  assert.doesNotMatch(page, /\$_GET\s*\[\s*['"](?:k|key)['"]\s*\]/);
});
