'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync, mkdtempSync, mkdirSync, copyFileSync, writeFileSync, rmSync } = require('node:fs');
const { execFileSync } = require('node:child_process');
const { tmpdir } = require('node:os');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = (file) => readFileSync(path.join(root, 'portal/public', file), 'utf8');
const html = (file) => read(file).replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');
const attrs = (tag) => Object.fromEntries([...tag.matchAll(/([\w-]+)="([^"]*)"/g)].map((m) => [m[1], m[2]]));

test('entry forms preserve their POST destinations, field names and action values', () => {
  const forms = (file) => [...html(file).matchAll(/<form\b([^>]*)>([\s\S]*?)<\/form>/g)].map((m) => ({
    method: attrs(m[1]).method, action: attrs(m[1]).action || '',
    fields: [...m[2].matchAll(/<input\b[^>]*>/g)].map((i) => {
      const a = attrs(i[0]);
      return a.name === 'action' ? `${a.name}=${a.value}` : a.name;
    }),
  }));
  assert.deepEqual(forms('login.php'), [{ method: 'post', action: '', fields: ['csrf', 'return', 'username', 'password'] }]);
  assert.deepEqual(forms('password_reset.php'), [
    { method: 'post', action: '', fields: ['csrf', 'action=perform', 't', 'password', 'password2'] },
    { method: 'post', action: '', fields: ['csrf', 'action=request', 'email'] },
  ]);
  assert.deepEqual(forms('setup.php'), [{ method: 'post', action: '', fields: ['full_name', 'email', 'password', 'password_confirm'] }]);
});

test('password managers can distinguish existing and new credentials', () => {
  for (const [file, expected] of Object.entries({
    'login.php': [['username', 'username'], ['password', 'current-password']],
    'password_reset.php': [['email', 'username'], ['password', 'new-password'], ['password2', 'new-password']],
    'setup.php': [['email', 'username'], ['password', 'new-password'], ['password_confirm', 'new-password']],
  })) {
    assert.doesNotMatch(html(file), /autocomplete="off"/);
    const inputs = [...html(file).matchAll(/<input\b[^>]*>/g)].map((m) => attrs(m[0]));
    for (const [name, value] of expected) assert.equal(inputs.find((i) => i.name === name).autocomplete, value);
  }
});

test('the real reset page keeps identical generic notices for found, missing and capped accounts', () => {
  const dir = mkdtempSync(path.join(tmpdir(), 'mp-entry-pages-'));
  try {
    mkdirSync(path.join(dir, 'lib')); mkdirSync(path.join(dir, 'public'));
    for (const f of ['public/password_reset.php', 'lib/asset_version.php']) copyFileSync(path.join(root, 'portal', f), path.join(dir, f));
    writeFileSync(path.join(dir, 'lib/auth.php'), `<?php
function enforce_https(): void {}
function csrf_check(): void {}
function csrf_token(): string { return 'synthetic'; }
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function cfg($key, $default = null) { return $key === 'app_secret' ? $GLOBALS['key'] : $default; }
function audit(...$args): void {}
function db() { return new class {
    function prepare($sql) { return $this; }
    function execute($args): void {}
    function fetchColumn() { return $GLOBALS['case'] === 'capped' ? 5 : 0; }
}; }
function tenant_resolve_by($kind, $value) {
    if ($GLOBALS['case'] === 'missing') return null;
    if ($GLOBALS['case'] === 'unavailable') throw new RuntimeException('Synthetic unavailable database');
    return ['id' => 1, 'username' => 'synthetic', 'email' => 'test@example.test', 'password_hash' => 'not-a-password-hash'];
}
`);
    writeFileSync(path.join(dir, 'lib/mailer.php'), '<?php function mailer_send(...$args): bool { return true; }');
    writeFileSync(path.join(dir, 'run.php'), `<?php
$GLOBALS['case'] = $argv[1]; $GLOBALS['key'] = random_bytes(32);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['action' => 'request', 'email' => 'test@example.test'];
if ($argv[1] === 'invalid-email') $_POST['email'] = 'invalid';
if ($argv[1] === 'bad-link') $_POST = ['action' => 'perform', 't' => 'invalid'];
if (in_array($argv[1], ['short-password', 'mismatched-password'], true)) {
    $exp = time() + 600;
    $token = '1.' . $exp . '.' . hash_hmac('sha256', 'pwreset|1|' . $exp . '|not-a-password-hash', $GLOBALS['key']);
    $_POST = ['action' => 'perform', 't' => $token, 'password' => $argv[1] === 'short-password' ? 'short' : 'synthetic-password', 'password2' => 'different'];
}
require __DIR__ . '/public/password_reset.php';
`);
    const render = (state) => execFileSync('php', [path.join(dir, 'run.php'), state], { encoding: 'utf8' });
    const notice = (out) => out.match(/<div class="alert(?: alert-ok)?">([^<]*)<\/div>/)?.[1];
    const generic = 'If that email belongs to an active Milepost account, a reset link is on its way. It expires in 30 minutes — check spam if it doesn&#039;t arrive.';
    for (const state of ['found', 'missing', 'capped', 'unavailable', 'invalid-email']) assert.equal(notice(render(state)), generic, state);
    assert.equal(notice(render('bad-link')), 'This reset link is invalid or has expired. Request a new one below.');
    assert.equal(notice(render('short-password')), 'The new password must be at least 10 characters.');
    assert.equal(notice(render('mismatched-password')), 'The two passwords do not match.');
  } finally { rmSync(dir, { recursive: true, force: true }); }
});
