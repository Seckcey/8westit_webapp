const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT: ROOT } = require('./_helpers.js');
const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8');

const deploy = read('portal/public/deploy.php');
const clients = read('portal/public/clients.php');
const setup = read('portal/lib/computer_setup.php');

test('setup resumes only under authentication and the active tenant boundary', () => {
  assert.ok(deploy.indexOf('require_login()') < deploy.indexOf('mp_computer_setup_find(db()'));
  assert.match(setup, /c\.tenant_id = \? AND t\.status = \\'active\\'/);
  assert.match(setup, /k\.is_active = 1 AND \(k\.expires_at IS NULL OR k\.expires_at > UTC_TIMESTAMP\(\)\)/);
  assert.match(deploy, /layout_header\('Add a computer', \$user, true, \$newReady\)/);
  assert.match(deploy, /layout_footer\(\$newReady\)/);
  const overview = deploy.slice(deploy.indexOf('$keys = tenant_query'), deploy.indexOf('$csrf ='));
  assert.doesNotMatch(overview, /key_value|k\.\*/);
});

test('guided setup retains reviewed identity and explicit installation boundaries', () => {
  assert.match(clients, /mp_managed_customer_web_onboarding_plan\(/);
  assert.match(clients, /mp_managed_customer_web_onboarding_apply\(/);
  assert.match(clients, /Edit details/);
  assert.match(clients, /It does not create another Milepost tenant/);
  assert.match(deploy, /'Choose client', 2 => 'Choose system', 3 => 'Connect computer'/);
  assert.match(deploy, /Creating a link does not connect a computer/);
  assert.match(deploy, /automatically asks for administrator approval/);
  assert.match(deploy, /administrator's credentials if the client uses a standard account/);
  assert.match(deploy, /error stays visible and gives the location of a local result log/);
  assert.match(deploy, /mp_enrollment_receipts\(db\(\), tenant_require\(\), \$selectedClientId, \$newKeyId\)/);
  assert.match(deploy, /Older computers are still available in the client’s computer list/);
  assert.match(deploy, /<details class="setup-details">\s*<summary>Technical details<\/summary>/);
  assert.doesNotMatch(read('portal/public/assets/js/setup.js'), /fetch\(|XMLHttpRequest|innerHTML/);
});

test('technician setup explains admin-only client creation instead of offering a dead end', () => {
  assert.match(deploy, /\$canAddClient = \(\$user\['role'\] \?\? ''\) === 'admin'/);
  assert.match(deploy, /if \(\$canAddClient\):[\s\S]*?<p class="setup-add-client"><a href="clients\.php\?add=1/);
  assert.match(deploy, /else:.*?Client missing\? Ask an administrator to add the business/);
});

test('scoped resume and honest progress work against a real isolated database', (t) => {
  try {
    const output = execFileSync('php', ['portal/tests/computer_setup_test.php'], { cwd: ROOT, encoding: 'utf8' });
    assert.match(output, /PASS=\d+ FAIL=0/);
  } catch (error) {
    if (error.code === 'ENOENT' && !process.env.CI) return t.skip('PHP unavailable locally');
    assert.fail(`Setup scope tests failed: ${error.stdout || ''}${error.stderr || error.message}`);
  }
});

test('step 3 keeps checking only when asked, for a bounded time, with nothing secret in the address', () => {
  // started by the person, counted down on the server, clamped to a whole number in range
  assert.match(deploy, /const MP_SETUP_WATCH_MAX = 30;/);
  assert.match(deploy, /\$watch = \$newReady && is_string\(\$watchRaw\) && ctype_digit\(\$watchRaw\) \? min\(MP_SETUP_WATCH_MAX, \(int\)\$watchRaw\) : 0;/);
  assert.match(deploy, /if \(\$watch > 0\) \{\s*header\('Refresh: 10; url=' \. \$stepUrl\(\$watch > 1 \? \['watch' => \$watch - 1\] : \[\]\) \. '#setup-status'\);/);
  assert.ok(deploy.indexOf("header('Refresh: 10;") < deploy.indexOf("layout_header('Add a computer'"), 'sent before the page is drawn');
  // the address it reloads carries the link's row number and nothing else about the link
  const stepUrl = deploy.slice(deploy.indexOf('$stepUrl = static function'), deploy.indexOf('if ($watch > 0)'));
  assert.match(stepUrl, /http_build_query\(\['resume' => \$newKeyId, 'system' => \$system\]/);
  assert.doesNotMatch(stepUrl, /\$newKey\b|\$newUrl|\$url\b|key_value|token|\$deployLink|OneLiner/);
  // no script does the checking, and nothing reloads by a tag in the page
  const js = read('portal/public/assets/js/setup.js');
  assert.doesNotMatch(js, /fetch\(|XMLHttpRequest|innerHTML|setInterval|setTimeout|location\.reload|location\.href/);
  assert.doesNotMatch(deploy, /http-equiv/i);
  // the person can start it and stop it, and is told how long it runs
  assert.match(deploy, /<a href="<\?= e\(\$stepUrl\(\['watch' => MP_SETUP_WATCH_MAX\]\)\) \?>#setup-status">Keep checking for me<\/a>/);
  assert.match(deploy, /<a href="<\?= e\(\$stepUrl\(\)\) \?>#setup-status">Stop checking<\/a>/);
  assert.match(deploy, /Checking every 10 seconds, for about <\?= \$minutes \?> more minute/);
  assert.match(deploy, /Checked when this page opened\./);
  assert.match(deploy, /<a class="btn-sm btn-ghost" href="<\?= e\(\$stepUrl\(\)\) \?>#setup-status">Refresh status<\/a>/);
});

test('step 3 lists each computer on one row and says plainly what is known', () => {
  const step3 = deploy.slice(deploy.indexOf('<?php if ($newReady): $url = $newUrl;'), deploy.indexOf('<?php elseif ($step === 1): ?>'));
  assert.match(step3, /<h4>Computers connected with this link<\/h4>/);
  assert.match(step3, /<strong>Waiting for the first computer\.<\/strong>\s*<p>If the installer shows an error, it stays on that computer’s screen\.<\/p>/);
  assert.match(step3, /\['reporting' => 'tag-done', 'inventory' => 'tag-queued', 'waiting' => 'tag-queued', 'stale' => 'tag-error'\]/);
  assert.match(step3, /<a class="setup-computer-name" href="agent\.php\?id=<\?= \(int\)\$receipt\['agent_id'\] \?>">/);
  assert.match(step3, /'checked in ' \. \$agoWords\(\$receipt\['last_seen_at'\] \?\? null\)/);
  assert.doesNotMatch(step3, /mp-panel is-info|Last check-in \(UTC\): <\?=/, 'no left-bar panels, no raw UTC line in the row');
  // the system switch is a filter of links to the same link, shown when more than one system is on
  assert.match(step3, /<div class="seg setup-system-seg" role="group" aria-label="Which system does the computer use\?">/);
  assert.match(step3, /href="<\?= e\(\$stepUrl\(\['system' => \$key\]\)\) \?>"/);
  assert.doesNotMatch(deploy, /setup-system-picker|selected<\/span>|>Change<\/summary>/);
  // the pinned sentences: once each, the link note as a quiet line, the release notes in Technical details
  for (const once of ['A link is ready. Creating a link does not connect a computer.', 'Older computers are still available in the client’s computer list.',
    'Milepost for Mac 0.5 adds health reports', 'Milepost for Linux 0.2 supports', 'A computer administrator must run the first upgrade from an older agent locally.',
    'Run a downloaded Windows installer within four hours.']) {
    assert.strictEqual(step3.split(once).length - 1, 1, once);
  }
  const technical = step3.slice(step3.indexOf('<summary>Technical details</summary>'));
  for (const inside of ['Milepost for Mac 0.5 adds health reports', 'Milepost for Linux 0.2 supports', 'A computer administrator must run the first upgrade',
    'automatically asks for administrator approval', 'error stays visible and gives the location of a local result log', 'within four hours']) {
    assert.ok(technical.includes(inside), `${inside} is inside Technical details`);
  }
  assert.match(step3, /<p class="setup-quiet">A link is ready\. Creating a link does not connect a computer\.<\/p>/);
  // the setup link is printed where it always was and nowhere new: the download button, the QR
  // code's data, and the copy box inside Technical details
  assert.strictEqual(step3.split('e($url)').length - 1, 3);
  assert.ok(technical.includes('<code id="dl-url"><?= e($url) ?></code>'));
  assert.ok(step3.indexOf('<details class="setup-details setup-not-showing">') < step3.indexOf('<summary>Technical details</summary>'));
});

test('"It didn\'t show up?" says what to check, in order, without blame or a secret', () => {
  const help = read('portal/resources/views/setup_not_showing.php');
  const order = ['Look at that computer first.', 'Was the installer downloaded more than four hours ago?', 'Is the computer online?', 'Was it already in Milepost under another client?', 'Still stuck?'];
  let at = -1;
  for (const line of order) { const next = help.indexOf(line); assert.ok(next > at, line); at = next; }
  assert.match(help, /It has to reach <strong><\?= e\(\$notShowingHost\) \?><\/strong>/);
  assert.match(help, /<a href="westy\.php">Ask Westy<\/a>/, 'a plain link: step 3 never loads Westy');
  assert.doesNotMatch(help, /\$url|download\.php|key_value|token|<script|data-mp-ask-westy/);
  assert.doesNotMatch(help, /you forgot|your fault|you failed|wrong|should have/i);
  for (const page of [deploy, read('portal/public/client.php')]) {
    assert.match(page, /<summary>It didn’t show up\?<\/summary>/);
    assert.match(page, /require __DIR__ \. '\/\.\.\/resources\/views\/setup_not_showing\.php';/);
  }
  // the helper beside step 3 no longer sends the person to "an experienced teammate"
  assert.doesNotMatch(deploy, /ask an experienced teammate/);
  assert.match(deploy, /If the computer does not appear: look at that computer first\./);
  // the client page shows it only for a client with a waiting link and no computer, and reads no link secret
  const client = read('portal/public/client.php');
  assert.match(client, /if \(\$total === 0\) \{/);
  // only an administrator is sent back to the link; a technician gets Add a computer for this client (deploy.php refuses resume= for them)
  assert.match(client, /\$waitingAction = client_dashboard_waiting_setup_action\(\$clientId, \$waitingLink, \(\$user\['role'\] \?\? ''\) === 'admin'\);\s*\$notShowingFresh = \$waitingAction\['href'\];/);
  assert.ok(!client.includes('resume='), 'the page builds no reopen link of its own');
  assert.match(read('portal/lib/client_dashboard.php'), /return \$mayReopen && \$waitingLink > 0\s*\? \['href' => 'deploy\.php\?resume=' \. \$waitingLink, 'label' => 'Continue setup'\]\s*: \['href' => 'deploy\.php\?client_id=' \. \$clientId, 'label' => 'Add a computer'\];/);
  assert.doesNotMatch(client, /key_value|id_make_share_token/);
  // the lookup is in the library the page already loads (a page that needs a new file breaks every
  // cut-down copy of the app), selects the row number only, and goes through the tenant seam
  assert.doesNotMatch(client, /lib\/home\.php/);
  assert.match(client, /\$waitingLink = client_dashboard_waiting_setup_link\(db\(\), \$clientId\);/);
  const lookup = read('portal/lib/client_dashboard.php');
  const body = lookup.slice(lookup.indexOf('function client_dashboard_waiting_setup_link'), lookup.indexOf('function client_dashboard_find_agents'));
  assert.match(body, /tenant_prepare\(\$pdo,\s*'SELECT k\.id FROM enrollment_keys k JOIN clients c ON c\.id = k\.client_id AND c\.tenant_id = \?/);
  assert.match(body, /WHERE c\.tenant_id = \? AND k\.client_id = \? AND k\.is_active = 1/);
  assert.doesNotMatch(body, /key_value|k\.\*/);
});
