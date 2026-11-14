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
      require 'portal/tests/page_head_standin.php'; eval(page_head_source());   // the real page head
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

test('the client list narrows as you type without asking the server, and says only what needs saying', () => {
  const list = read('portal/public/clients.php');
  // the box and its script: names already on the page, and no request of any kind
  assert.ok(list.includes('<input type="search" id="client-filter" autocomplete="off" placeholder="Type a name" data-client-filter>'));
  assert.ok(list.includes('<table class="grid" data-phone="stack" data-client-list>'));
  const script = list.slice(list.indexOf('// Find a client: narrows the list as you type.'), list.indexOf('</script>', list.indexOf('// Find a client: narrows the list as you type.')));
  assert.ok(script.length > 200);
  assert.doesNotMatch(script, /fetch\(|XMLHttpRequest|location|innerHTML|\.submit\(|sendBeacon/);
  assert.ok(script.includes('name.textContent.toLowerCase().indexOf(want) !== -1'));
  // a tag only where something needs saying
  assert.ok(list.includes("$note = $reserved ? 'Used by Milepost for recovered computers'"));
  assert.ok(list.includes(": ($state === 'inactive' ? 'Inactive' : ($state === 'active' ? '' : 'Status unavailable')));"));
  assert.doesNotMatch(list, /Shared client ·|Shared name &amp; status|Milepost only ·|Internal · not a shared client/);
  // the shared details moved into the row menu; removing a client is still an administrator's, and not for the reserved client
  assert.match(list, /<\?php if \(\$isAdmin && !mp_house_reclaim_client_row_reserved\(\$c\)\): \?><form method="post" data-confirm="Remove /,
    'the removal form is written under its own rule, exactly as before (portal/tests/managed_customer_test.php pins it)');
  assert.strictEqual(list.split('name="action" value="delete"').length - 1, 1, 'one removal form in the list');
  assert.ok(list.includes('">Shared details</a>'));
});

test('MSP settings is a list: one link a row, what is set beside it, and nothing invented when a read fails', t => {
  const template = between(SETTINGS, "<?php mp_page_head('MSP settings'", '<?php layout_footer();');
  const state = { version: 'synthetic', email_to: ['a@example.invalid', 'b@example.invalid'] };
  const rows = html => [...html.matchAll(/<li class="settings-row( is-external)?">([\s\S]*?)<\/li>/g)];
  const value = (html, href) => {
    const row = rows(html).find(r => r[2].includes(`href="${href}"`));
    assert.ok(row, href);
    const m = row[2].match(/<span class="settings-row-value">([^<]*)<\/span>/);
    return m ? m[1] : null;
  };
  for (const platform of [false, true]) {
    const html = render(t, template, { user: { platform }, state, saved: false, error: '', summary: { people: 4, clients: 7, logo: true } });
    if (html === null) return;
    const all = rows(html);
    assert.equal(all.length, platform ? 15 : 13);
    for (const [, , inner] of all) {
      assert.equal((inner.match(/<a /g) || []).length, 1, 'one link a row');
      assert.match(inner, /^<span class="settings-row-icon" aria-hidden="true"><\/span><a class="settings-row-name" href="[^"]+">[^<]+<\/a><span class="settings-row-what">[^<]+<\/span>/);
    }
    // rows that leave Milepost say so and are the only ones marked
    assert.deepEqual(all.filter(r => r[1]).map(r => r[2].match(/href="([^"]+)"/)[1]),
      ['https://id.8westit.com/users.php', 'https://id.8westit.com/ai-settings.php']);
    assert.equal(value(html, 'users.php'), '4 people');
    assert.equal(value(html, 'clients.php'), '7 clients');
    assert.equal(value(html, 'branding.php'), 'Your logo');
    assert.equal(value(html, '#alert-emails'), '2 addresses');
    assert.equal(value(html, 'policies.php'), null, 'a row with nothing cheap to say has no value');
    // the alert emails row opens the form on this page
    assert.match(html, /<section class="card settings-section" id="alert-emails"/);
    assert.equal((html.match(/id="alert-emails"/g) || []).length, 1);
    assert.equal((html.match(/<form /g) || []).length, 1);
  }
  // singular, zero, and the logo that is not set
  let html = render(t, template, { user: { platform: false }, state: { version: 'v', email_to: ['a@example.invalid'] }, saved: false, error: '', summary: { people: 1, clients: 1, logo: false } });
  assert.equal(value(html, 'users.php'), '1 person');
  assert.equal(value(html, 'clients.php'), '1 client');
  assert.equal(value(html, 'branding.php'), 'The Milepost logo', 'what clients see when it is not the company\'s own');
  assert.equal(value(html, '#alert-emails'), '1 address');
  html = render(t, template, { user: { platform: false }, state: { version: 'v', email_to: [] }, saved: false, error: '', summary: { people: 0, clients: 0, logo: false } });
  assert.equal(value(html, 'users.php'), '0 people');
  assert.equal(value(html, 'clients.php'), '0 clients');
  assert.equal(value(html, '#alert-emails'), 'No one');
  // a read that failed leaves its value out; the row and the page are still there
  html = render(t, template, { user: { platform: false }, state: null, saved: false, error: '', summary: { people: null, clients: null, logo: null } });
  assert.equal(rows(html).length, 13);
  for (const href of ['users.php', 'clients.php', 'branding.php', '#alert-emails', 'westy_settings.php']) assert.equal(value(html, href), null, href);
  assert.doesNotMatch(html, /settings-row-value/);
  // Westy settings says how many of Westy's switches are on, when its policy could be read
  html = render(t, template, { user: { platform: false }, state, saved: false, error: '', summary: { people: 4, clients: 7, logo: true, westy: { on: 10, all: 12 } } });
  assert.equal(value(html, 'westy_settings.php'), '10 of 12 on');
  html = render(t, template, { user: { platform: false }, state, saved: false, error: '', summary: { people: 4, clients: 7, logo: true, westy: null } });
  assert.equal(value(html, 'westy_settings.php'), null, 'no policy read, no number');
  // it is read the way Westy settings reads it, for this MSP, and a refusal is never swallowed
  assert.ok(SETTINGS.includes("$summary['westy'] = mp_msp_westy_switches(westy_policy_read(db()));"));
  assert.match(SETTINGS, /\} catch \(TenantScopeMissing\|TenantNotScoped \$refusal\) \{\s+throw \$refusal;/);
  // the page reads the numbers through the one summary function, after the save, and never from the request
  assert.match(SETTINGS, /\$summary = mp_msp_settings_summary\(db\(\), \$tenantId\);/);
  // what the summary leans on is loaded: Team's helper by the page, the two logo checks by the shell
  assert.ok(SETTINGS.includes("require_once __DIR__ . '/../lib/user_accounts.php';"));
  const shell = read('portal/lib/render.php');
  assert.ok(shell.includes("require_once __DIR__ . '/suite_managed_provider.php';") && shell.includes("require_once __DIR__ . '/tenant_branding.php';"));
  const lib = read('portal/lib/msp_settings.php');
  const summary = lib.slice(lib.indexOf('function mp_msp_settings_summary('));
  // "Your logo" only when clients really see it: the two checks tenant-brand-logo.php makes
  assert.ok(summary.includes("$logo = mp_brand_current_provider($pdo) !== null && mp_brand_read($pdo, $tenantId)['logo'] !== null;"));
  assert.doesNotMatch(summary, /brand_logo IS NOT NULL/);
  assert.match(read('portal/public/tenant-brand-logo.php'), /mp_brand_current_provider\(db\(\)\) === null\) throw[\s\S]{0,120}mp_brand_read\(db\(\), tenant_require\(\)\)\['logo'\]/);
  // the people count falls back only when Team's own check says the column is missing
  assert.ok(summary.includes("$removal = mp_user_removal_support($pdo, $tenantId);"));
  assert.match(summary, /if \(\$removal === 'yes'\) \{\s+\$people = \$count\([^\n]*AND is_active=1 AND removed_at IS NULL'/);
  assert.match(summary, /\} elseif \(\$removal === 'no'\) \{\s+\$people = \$count\([^\n]*WHERE tenant_id=\? AND is_active=1'/);
  assert.doesNotMatch(summary, /\?\? \$count\(/, 'no count is a fallback for a failed one');
  assert.ok(SETTINGS.indexOf('$summary = mp_msp_settings_summary(') > SETTINGS.indexOf('mp_msp_recipient_state(db(), $tenantId);'));
  assert.equal((SETTINGS.match(/\$_(GET|REQUEST|COOKIE)\b/g) || []).length, 0);
});

test('MSP Admin keeps one client directory link, monitoring guidance and independent controls', t => {
  assert.match(SETTINGS, /\$user = require_admin\(\);/);
  assert.match(SETTINGS, /\$tenantId = tenant_require\(\);/);
  const template = between(SETTINGS, "<?php mp_page_head('MSP settings'", '<?php layout_footer();');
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
