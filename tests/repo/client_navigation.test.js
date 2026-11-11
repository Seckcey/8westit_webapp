'use strict';

// Render the actual page markup with synthetic inputs, without bootstrapping a session/DB or POST.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const ROOT = path.resolve(__dirname, '..', '..');
const read = file => fs.readFileSync(path.join(ROOT, file), 'utf8');
const HOME = read('portal/public/index.php');
const SETTINGS = read('portal/public/msp_settings.php');

function between(source, start, end) {
  const first = source.indexOf(start);
  const last = source.indexOf(end, first);
  assert.ok(first >= 0 && last > first, 'actual page markup boundaries must exist');
  return source.slice(first, last);
}

function render(t, template, vars) {
  try {
    return execFileSync('php', ['-r', `
      function e($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
      function mp_nav_icon($name) { return ''; }
      function csrf_token() { return 'synthetic'; }
      function mp_settings_platform($user) { return $user['platform']; }
      $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
      extract($input['vars'], EXTR_SKIP);
      eval('?>' . $input['template']);
    `], { cwd: ROOT, input: JSON.stringify({ template, vars }), encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'] });
  } catch (error) {
    if (error.code === 'ENOENT' && !process.env.CI && process.env.GITHUB_ACTIONS !== 'true') {
      t.skip('PHP not installed');
      return null;
    }
    assert.fail(`${error.stdout || ''}\n${error.stderr || error.message}`);
  }
}

const clientSection = between(HOME, '  <section class="home-clients"', '  <aside class="home-help"');
const addPermission = HOME.match(/\$canAddClient = [^;]+;/)?.[0];
assert.ok(addPermission, 'render with the actual Home add-client permission expression');

test('Your clients, empty, for a new MSP on the guided path: Add client stays on that path', t => {
  const html = render(t, `<?php ${addPermission} ?>${clientSection}`, {
    user: { role: 'admin' }, guidedSetup: true, home: { clients: [], sources: { clients: true, agents: true } },
  });
  if (html === null) return;
  assert.equal((html.match(/href="clients\.php\?onboarding=1"/g) || []).length, 1);
  assert.equal((html.match(/href="clients\.php\?add=1"/g) || []).length, 0);
});

for (const role of ['admin', 'tech']) {
  for (const state of ['unavailable', 'empty', 'one', 'six', 'seven']) {
    test(`Your clients has one directory link for ${role}, ${state}`, t => {
      const count = { unavailable: 0, empty: 0, one: 1, six: 6, seven: 7 }[state];
      const clients = Array.from({ length: count }, (_, i) => ({
        href: `client.php?id=${i + 1}`, initials: 'AC', name: `Client ${i + 1}`,
        computers: 1, tone: 'online', status: 'Computers online',
      }));
      const html = render(t, `<?php ${addPermission} ?>${clientSection}`, {
        user: { role }, guidedSetup: false, home: { clients, sources: { clients: state !== 'unavailable', agents: true } },
      });
      if (html === null) return;
      assert.equal((html.match(/href="clients\.php"/g) || []).length, 1);
      assert.equal((html.match(/href="clients\.php\?add=1"/g) || []).length, role === 'admin' && state === 'empty' ? 1 : 0);
      assert.equal((html.match(/class="home-client-name"/g) || []).length, Math.min(count, 6));
      for (let i = 1; i <= Math.min(count, 6); i++) {
        assert.equal(html.split(`href="client.php?id=${i}"`).length - 1, 2, 'name and detail links survive');
      }
      if (state === 'seven') {
        assert.match(html, /View all 7 clients/);
        assert.doesNotMatch(html, /client\.php\?id=7"/);
      }
      if (state === 'unavailable') assert.match(html, /could not load.*View all clients to try again/);
      if (state === 'empty') assert.match(html, role === 'admin' ? /Add the first business/ : /Ask an administrator to add the first client/);
    });
  }
}

test('MSP Admin keeps one client directory link, monitoring guidance and independent controls', t => {
  assert.match(SETTINGS, /\$user = require_admin\(\);/);
  assert.match(SETTINGS, /\$tenantId = tenant_require\(\);/);
  const template = between(SETTINGS, '<div class="page-head">', '<?php layout_footer();');
  for (const platform of [false, true]) {
    for (const state of [null, { version: 'synthetic', email_to: ['test@example.invalid'] }]) {
      const html = render(t, template, { user: { platform }, state, saved: false, error: '' });
      if (html === null) return;
      assert.equal((html.match(/href="clients\.php"/g) || []).length, 1);
      assert.match(html, /href="clients\.php">Clients &amp; computers/);
      assert.match(html, /For client monitoring settings, select a client through Clients &amp; computers under Team and company/);
      assert.match(html, /href="alerts\.php">Monitoring rules and maintenance/);
      assert.equal(html.includes('href="tenants.php"'), platform);
      assert.equal(html.includes('href="email_test.php"'), platform);
      assert.equal(html.includes('<form method="post">'), state !== null);
      if (state) assert.match(html, /name="recipients"/);
      else assert.match(html, /Current recipients could not be loaded/);
    }
  }
});
