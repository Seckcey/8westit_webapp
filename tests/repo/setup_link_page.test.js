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
  copy('lib/setup_link_page.php', 'lib/setup_link_page.php');
  copy('lib/asset_version.php', 'lib/asset_version.php');
  copy('resources/immutable_installer_bootstrap.ps1', 'resources/immutable_installer_bootstrap.ps1');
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
    ];
    return $config[$key] ?? $default;
}
function enforce_https(): void {}
function db(): ?PDO { return null; }
function audit(...$args): void { file_put_contents(APP_ROOT . '/audit.log', implode(' | ', array_map('strval', array_slice($args, 2))) . "\\n", FILE_APPEND); }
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
        'expires_at' => null, 'bundle_rustdesk' => 1, 'enroll_key' => str_repeat(dechex($id), 64)];
    return [1 => $row(1), 2 => $row(2, ['is_active' => 0]), 3 => $row(3, ['expires_at' => '2020-01-01 00:00:00']),
        4 => $row(4, ['guard_blocked' => true]), 5 => $row(5, ['bundle_rustdesk' => 0])];
}
function tenant_resolve_by(string $kind, $value): ?array {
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
  assert.match(first.type, /^text\/html/);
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
  assert.match(fs.readFileSync(path.join(root, 'audit.log'), 'utf8'), /agent_download_immutable \| client=Harbor Dental variant=full/);

  // ── The older key path (legacy delivery) ───────────────────────────────────────────────────────
  const legacy = { 'X-Fixture-Mode': 'legacy' };
  const key = (id) => String(id.toString(16)).repeat(64);
  const legacyFailures = {
    'no key': [400, await ask('', legacy)],
    'a key of the wrong shape': [400, await ask('?k=not-a-key', legacy)],
    'a key nobody has': [404, await ask('?k=' + 'e'.repeat(64), legacy)],
    'a key that was switched off': [404, await ask('?k=' + key(2), legacy)],
    'a key that has expired': [410, await ask('?k=' + key(3), legacy)],
    'a key the customer guard refuses': [404, await ask('?k=' + key(4), legacy)],
  };
  for (const [what, [status, answer]] of Object.entries(legacyFailures)) {
    assert.strictEqual(answer.status, status, `${what}: still ${status}`);
    assert.strictEqual(answer.body, first.body, `${what}: the same page as every other link that cannot be used`);
  }
  const noTemplate = await ask('?k=' + key(1), { ...legacy, 'X-Fixture-Break': 'template' });
  assert.strictEqual(noTemplate.status, 503);
  const noPlaceholder = await ask('?k=' + key(5), legacy);
  assert.strictEqual(noPlaceholder.status, 500);
  for (const answer of [noTemplate, noPlaceholder]) {
    assert.strictEqual(answer.body, notSetUp.base_url[1].body, 'a missing or unusable installer is the same "not available right now" page');
  }
  const later = serverLog();
  assert.match(later, /download\.php: installers\/agent-template-full\.msi is missing \(upload it to \/installers\)/);
  assert.match(later, /download\.php: agent-template-lite\.msi has no key placeholder \(rebuild and re-upload it\)/);
  assert.ok(!later.includes(key(1)) && !later.includes(key(5)), 'the log never holds an enrollment key');

  const msi = await ask('?k=' + key(1), legacy);
  assert.strictEqual(msi.status, 200);
  assert.strictEqual(msi.type, 'application/x-msi');
  assert.strictEqual(msi.disposition, 'attachment; filename="8West-Harbor-Dental-Agent.msi"');
  assert.strictEqual(msi.body, 'MADE-UP-INSTALLER-BYTES ' + key(1) + ' END', 'the installer with this link\'s key in the placeholder, and nothing else changed');
});

test('the page is presentation only, and download.php decides nothing new', () => {
  const lib = read('portal/lib/setup_link_page.php');
  const page = read('portal/public/download.php');
  // two sentences, written once
  assert.ok(lib.includes("const MP_SETUP_LINK_STOPPED     = 'This setup link has stopped working. Ask your IT provider for a new one.';"));
  assert.ok(lib.includes('const MP_SETUP_LINK_UNAVAILABLE = "Setup isn\'t available right now. Ask your IT provider to try again later.";'));
  // the library reads nothing about the request, the database or a session
  const code = lib.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.doesNotMatch(code, /\$_(GET|POST|REQUEST|SERVER|COOKIE|SESSION)\b|\bdb\(\)|\bcfg\(|session_start|setcookie|header\(/);
  assert.match(code, /htmlspecialchars\(\$s, ENT_QUOTES, 'UTF-8'\)/);
  // download.php no longer writes a sentence of its own, and its status codes are the ones it had
  assert.doesNotMatch(page, /exit\('|exit\("/, 'every failure goes through the one page');
  const calls = [...page.matchAll(/mp_setup_link_fail_page\((\d{3}), (true|false)/g)].map((m) => `${m[1]} ${m[2]}`);
  assert.deepStrictEqual(calls, ['404 false', '500 true', '500 true', '503 true', '400 false', '404 false', '410 false', '404 false', '503 true', '500 true']);
  // a link's own failure never writes a reason anywhere; only the server's own faults are logged
  assert.doesNotMatch(page, /mp_setup_link_fail_page\(\d{3}, false, /);
  for (const logged of page.match(/mp_setup_link_fail_page\(\d{3}, true, [^;]*;/g) || []) {
    assert.doesNotMatch(logged, /\$key|\$ticket|\$subkey|\$_GET|\$dep\b|app_secret'\s*\)/, `no key, ticket or token in a log line: ${logged}`);
  }
  // the two delivery paths and the one place bytes are patched are where they were
  assert.ok(page.indexOf('IMMUTABLE ENROLLMENT DELIVERY') > 0 && page.indexOf('LEGACY BYTE-PATCH DELIVERY') > page.indexOf('IMMUTABLE ENROLLMENT DELIVERY'));
  assert.strictEqual(page.split('substr_replace(').length - 1, 1);
  assert.ok(page.indexOf('substr_replace(') > page.indexOf('LEGACY BYTE-PATCH DELIVERY'));
  assert.ok(page.includes("audit(null, null, 'agent_download_immutable',") && page.includes("audit(null, null, 'agent_download', "));
});
