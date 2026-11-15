const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');
const LIB = read('portal/lib/onboarding.php');
const PAGE = read('portal/public/onboarding.php');
const INDEX = read('portal/public/index.php');
const DEPLOY = read('portal/public/deploy.php');
const CLIENTS = read('portal/public/clients.php');
const STATE = read('portal/public/onboarding_state.php');
const RENDER = read('portal/lib/render.php');
const TOUR = read('portal/public/assets/js/onboarding-tour.js');
const ROUTE = read('portal/resources/views/home_first_steps.php');
const TOUR_CSS = read('portal/public/assets/css/onboarding-tour.css');
const MIGRATION = read('portal/db/migrations/2026-08-12_onboarding_tutorial_state.sql');
const bytes = (p) => fs.readFileSync(path.join(ROOT, p));
const sha256 = (p) => crypto.createHash('sha256').update(bytes(p)).digest('hex').toUpperCase();

test('automatic onboarding is receipt-bound and tenant scoped', () => {
  assert.match(LIB, /tenant_provision_requests WHERE tenant_id = \?/);
  assert.match(LIB, /\$tenantId === MP_SINGLE_TENANT_ID/);
  assert.match(LIB, /clients c WHERE c\.tenant_id = \?/);
  assert.match(LIB, /JOIN clients c ON c\.id = k\.client_id AND c\.tenant_id = \?/);
  assert.match(LIB, /a\.tenant_id = \? OR \(a\.tenant_id = \? AND a\.origin_tenant_id = \?\)/);
  assert.match(LIB, /execute\(\[\$tenantId, MP_SINGLE_TENANT_ID, \$tenantId\]\)/);
  // Progress counts every computer of this MSP that ever checked in, archived or not, so archiving one can
  // never undo a finished setup. (mp_onboarding_first_computer() picks a computer to show at the end, a
  // display choice read on its own, outside the progress facts.)
  const snapshot = LIB.slice(LIB.indexOf('function mp_onboarding_snapshot('), LIB.indexOf('function mp_onboarding_tutorial_default_state('));
  assert.ok(snapshot.length > 200, 'the progress reader was found');
  assert.doesNotMatch(snapshot, /is_archived/);
});

test('new admins resume setup while technicians and completed tenants reach the dashboard', () => {
  // Home never redirects: a tour that ends before a computer checks in is saved as "active", and a redirect
  // on that sent an administrator back to Get set up every time they chose Home. A tour the person started
  // (saved and active; the unsaved default is not) gets a reminder that continues it.
  assert.doesNotMatch(INDEX, /header\('Location:/);
  assert.match(INDEX, /\$tourRunning = \$guidedSetup && !empty\(\$onboardingPresentation\['persisted'\]\) && \$onboardingPresentation\['status'\] === 'active';/);
  assert.match(INDEX, /\(\$user\['role'\] \?\? ''\) === 'admin'/);
  assert.match(INDEX, /\$onboarding\['eligible'\] && !\$onboarding\['complete'\]/);
  assert.match(INDEX, /\$onboardingPresentation\['status'\] === 'active'/);
  assert.match(INDEX, /<\?php if \(\$tourRunning\): \?>\s*<a class="btn-sm [^\n]*" href="onboarding\.php\?tour=1">Continue the tour<\/a>\s*<\?php else: \?>/);
  assert.match(INDEX, /in_array\(\$onboardingPresentation\['status'\], \['paused', 'skipped'\], true\)/);
  assert.match(INDEX, /data-mp-onboarding-reminder/);
});

test('wizard reuses the existing client deployment dashboard and ID team surfaces', () => {
  for (const href of ['clients.php?onboarding=1', 'deploy.php?onboarding=1', 'onboarding.php']) assert.match(PAGE, new RegExp(href.replace('?', '\\?')));
  assert.match(LIB, /suite_logout_url\(\)/);
  assert.match(LIB, /\/users\.php/);
  // Get set up writes nothing: no SQL write in any spelling (INSERT IGNORE, a quoted or aliased UPDATE, a
  // multi-table DELETE), and no write helper (an exec, a tutorial save, the card's dismissal).
  assert.doesNotMatch(PAGE, /\b(INSERT\s+(IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE\s+[`\w]+(\s+\w+)?\s+SET|DELETE\s+(\w+\s+)?FROM)\b/i, 'Get set up writes nothing');
  assert.doesNotMatch(PAGE, /->exec\(|_save\(|_dismiss\(/, 'Get set up calls no write helper');
  assert.match(DEPLOY, /\$fromOnboarding/);
  assert.match(DEPLOY, /\$redirectQuery = \$fromOnboarding \? \['onboarding' => '1'\]/);
  assert.match(DEPLOY, /Location: deploy\.php' \. \(\$redirectQuery \? '\?' \. http_build_query\(\$redirectQuery\)/);
  assert.match(DEPLOY, /href="onboarding\.php<\?= \$tourLive \? '\?tour=1' : '' \?>">Back to Get set up/);
  assert.match(CLIENTS, /\$redirectQuery = \$fromOnboarding \? \['onboarding' => '1'\]/);
  assert.match(CLIENTS, /Location: clients\.php' \. \(\$redirectQuery \? '\?' \. http_build_query\(\$redirectQuery\)/);
  assert.match(CLIENTS, /href="onboarding\.php<\?= \$tourLive \? '\?tour=1' : '' \?>">Back to Get set up/);
  // D11: setup ends on the new computer's own page (the computer list only when this MSP has none of its own to show)
  assert.ok(PAGE.includes(`data-mp-tour="onboarding-computer" href="<?= $firstComputer !== null ? 'agent.php?id=' . (int)$firstComputer['id'] : 'computers.php' ?>">Show me my computer`),
    'the final computer CTA opens the new computer, because index.php is now Home');
  assert.ok(PAGE.includes('$firstComputer = mp_onboarding_first_computer(db(), $tenantId);'), 'the computer is read through the onboarding lib');
});

test('Westy spotlights stable production targets and never operates a business control', () => {
  for (const target of ['onboarding-overview', 'onboarding-wait',
    'onboarding-poll', 'onboarding-success', 'onboarding-computer']) {
    assert.match(PAGE, new RegExp(`data-mp-tour="${target}"`));
  }
  // the current step's button is drawn by the shared route, which Get set up asks to mark for the tour
  assert.match(ROUTE, /\$tourTarget = !empty\(\$route\['tour'\]\) \? ' data-mp-tour="onboarding-navigate"' : '';/);
  assert.match(PAGE, /'tour' => true/);
  assert.match(PAGE, /require __DIR__ \. '\/\.\.\/resources\/views\/home_first_steps\.php';/);
  for (const target of ['clients-name', 'clients-submit', 'clients-success', 'clients-navigate']) {
    assert.match(CLIENTS, new RegExp(`data-mp-tour="${target}"`));
  }
  for (const target of ['deploy-client', 'deploy-options', 'deploy-submit', 'deploy-ready',
    'deploy-windows', 'deploy-mac', 'deploy-existing', 'deploy-navigate']) {
    assert.match(DEPLOY, new RegExp(`data-mp-tour="${target}"`));
  }
  assert.match(RENDER, /assets\/vendor\/driver\/driver\.css\?v=1\.8\.0/);
  assert.match(RENDER, /assets\/vendor\/driver\/driver\.js\.iife\.js\?v=1\.8\.0/);
  assert.match(RENDER, /assets\/js\/onboarding-tour\.js/);
  assert.match(TOUR, /disableActiveInteraction:\s*true/);
  assert.match(TOUR, /overlayOpacity:\s*0\.65/);
  assert.match(TOUR, /prefers-reduced-motion:\s*reduce/);
  assert.match(TOUR_CSS, /@media \(max-width:\s*640px\)/);
  assert.match(TOUR_CSS, /min-height:\s*44px/);
  assert.doesNotMatch(TOUR, /\.click\s*\(|\.submit\s*\(|requestSubmit\s*\(/);
  assert.equal((TOUR.match(/window\.fetch\(/g) || []).length, 2, 'only state save and status poll may fetch');
  assert.doesNotMatch(TOUR, /clients\.php|deploy\.php|action\.php|job_dispatch/);
});

test('tutorial state is a tenant/user-scoped presentation layer, never product progress', () => {
  assert.match(MIGRATION, /PRIMARY KEY \(tenant_id, user_id, tutorial_key\)/);
  assert.match(MIGRATION, /status\s+ENUM\('active','paused','skipped','completed'\)/);
  assert.match(MIGRATION, /last_scene\s+ENUM\('welcome','add_client','create_deployment','connect_computer','complete'\)/);
  assert.match(STATE, /\$expected = \['csrf', 'scene', 'status', 'version'\]/);
  assert.match(STATE, /mp_onboarding_tutorial_request_valid\(/);
  assert.match(STATE, /if \(!\$presentation\['persisted'\]\)/);
  assert.match(LIB, /\$status !== 'completed' \|\| !empty\(\$facts\['complete'\]\)/);
  assert.match(LIB, /k\.is_active = 1[\s\S]*?\(k\.expires_at IS NULL OR k\.expires_at > CURRENT_TIMESTAMP\)/);
});

test('vendored Driver.js and Westy artwork are the reviewed local copies', () => {
  const expected = new Map([
    ['portal/public/assets/vendor/driver/driver.js.iife.js', 'C6ADE0B831C6C043DAF480861208CD2FA45EA4AAC581CC8BB8E234281C011DDF'],
    ['portal/public/assets/vendor/driver/driver.css', 'D095D440021FCF133AD46D37F18A2745FB76440F14F5208D17E203C039F765C9'],
    ['portal/public/assets/vendor/driver/LICENSE.txt', 'EC3CE3A08736FEFD6A03A6D5B52B0705E6919FE06DE9D7BD3FB63DCFB492D76D'],
    ['portal/public/assets/img/westy/westy-wave.png', '51461E2426488958930112FFA7BA74A71560E088D1DE7125074980CA5DBB3AF5'],
    ['portal/public/assets/img/westy/westy-point.png', '86300229FB0792F20E67CA0BB3E9BE7C4DECB3A43C059F05EBD098256CB6DF35'],
    ['portal/public/assets/img/westy/westy-approve.png', 'DE693274DBEBDCFDAA0C8DE73CCC511998DE53FAD64ADD4D700C4642A5708D98'],
    ['portal/public/assets/img/westy/westy-heal.png', '4068737F70F784E87E8DED6EB1075A5D54834FEB808715A7D60D32AFA05B0F5D'],
  ]);
  for (const [file, hash] of expected) assert.equal(sha256(file), hash, file);
});

test('the executable onboarding isolation suite passes', (t) => {
  let out;
  try {
    out = execFileSync('php', ['portal/tests/onboarding_test.php'], { cwd: ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (process.env.CI) assert.fail('php unavailable in CI');
      t.skip('php unavailable');
      return;
    }
    assert.fail(`onboarding suite failed:\n${(e.stdout || '')}${(e.stderr || '')}`);
  }
  assert.match(out, /PASS=9 FAIL=0/);
});

test('the guided tour starts only when the person asks for it', () => {
  // Get set up: the button under the route, or a link that carries tour=1. Never by itself.
  assert.match(PAGE, /data-autostart="<\?= \(string\)\(\$_GET\['tour'\] \?\? ''\) === '1' \? '1' : '0' \?>"/);
  assert.doesNotMatch(PAGE, /\$presentation\['status'\] === 'active'/);
  assert.match(PAGE, /<button type="button" class="btn-sm btn-ghost" data-mp-tour-replay>Show me around<\/button>/);
  // The pages on the path follow a tour the person started (a saved, still active position) and no other.
  for (const page of [CLIENTS, DEPLOY]) {
    assert.match(page, /\$tourLive = !empty\(\$onboardingPresentation\['persisted'\]\) && \(\$onboardingPresentation\['status'\] \?\? ''\) === 'active';/);
    assert.match(page, /data-autostart="<\?= \$tourLive \? '1' : '0' \?>"/);
    assert.doesNotMatch(page, /data-autostart="<\?= \$onboardingPresentation\['status'\] === 'active'/);
  }
  // The reminders open the route itself; they do not start the tour again for someone who paused it.
  assert.match(INDEX, /href="onboarding\.php">Continue setup<\/a>/);
  // ...and steps back to a quiet button while the route under it carries the page's one filled button
  assert.match(INDEX, /<a class="btn-sm <\?= \$showFirstComputer && \$home\['top_items'\] === \[\] && \$home\['network_alerts'\] === 0 \? 'btn-ghost' : 'btn-primary' \?>" href="onboarding\.php">Continue setup<\/a>/);
  // the one link on Home that starts the tour belongs to a tour that is still running
  assert.strictEqual(INDEX.split('onboarding.php?tour=1').length - 1, 1);
  assert.ok(INDEX.lastIndexOf('<?php if ($tourRunning): ?>', INDEX.indexOf('onboarding.php?tour=1')) > INDEX.lastIndexOf('<?php endif; ?>', INDEX.indexOf('onboarding.php?tour=1')));
  assert.doesNotMatch(read('portal/public/computers.php'), /onboarding\.php\?tour=1/);
});

test('one first-run route: the same component, words and hand-off everywhere', () => {
  // Get set up and Home render the same view; the route's styles are shared, not copied.
  assert.match(INDEX, /require __DIR__ \. '\/\.\.\/resources\/views\/home_first_steps\.php';/);
  assert.match(ROUTE, /<ol class="mp-route" aria-label="<\?= e\(\$route\['label'\]\) \?>" data-home-first-steps>/);
  assert.doesNotMatch(read('portal/public/assets/css/home.css'), /\.home-route/);
  for (const words of ['Add a client', 'Connect its first computer', 'Invite your team', 'Waiting for the first computer to check in.',
    'Continue setup', 'Add computer', 'Invite a teammate']) assert.ok(ROUTE.includes(words), words);
  assert.match(PAGE, /layout_header\('Get set up', \$user\);/);
  assert.match(PAGE, /<\?php mp_page_head\('Get set up', \[/);
  for (const old of ['Get started', 'Create a deployment link', 'Create deployment', 'Manage team', 'Show the Westy tutorial']) {
    assert.ok(!PAGE.includes(old), old);
  }
  // Step 2 knows the client (or the link that is already waiting), so nobody is asked twice.
  // Both pages take the names and addresses from one function, so they cannot disagree.
  assert.match(PAGE, /\$route = mp_home_first_steps_route\(mp_home_snapshot\(/);
  // the third argument: only an administrator may reopen a setup link, so a technician's route never offers one
  assert.match(INDEX, /\$route = mp_home_first_steps_route\(\$home, \$guidedSetup, \$canAddClient\);/);
  assert.doesNotMatch(PAGE, /mp_house_reclaim_client_row_reserved|count\(\$usable\)/, 'no second way of naming step 1');
  const HOME_LIB = read('portal/lib/home.php');
  assert.match(HOME_LIB, /if \(\$link > 0 && \$canReopen\) \$query\['resume'\] = \$link;\s*elseif \(\$link > 0\) \$query\['client_id'\] = \$linkClient;\s*elseif \(count\(\$usable\) === 1\) \$query\['client_id'\] = \(int\)\$usable\[0\]\['id'\];/);
  assert.strictEqual(HOME_LIB.split("$query['resume']").length - 1, 1, 'one place offers a link to reopen, and only to someone who may');
  assert.match(HOME_LIB, /count\(\$usable\) > 1 \? count\(\$usable\) \. ' clients' : ''/);
  // Every "Add client" on a new MSP's Home stays on the path.
  assert.match(INDEX, /href="<\?= \$guidedSetup \? 'clients\.php\?onboarding=1' : 'clients\.php\?add=1' \?>">Add client<\/a>/);
  // The tour's navigate target always exists: with steps 1 and 2 done it is the step that is left.
  assert.match(ROUTE, /rel="noopener"<\?= \$secondDone \? \$tourTarget : '' \?>>Invite a teammate<\/a>/);
  // Add client hands over both the client and the path.
  assert.match(CLIENTS, /href="deploy\.php\?client_id=<\?= \(int\)\$createdClient\['id'\] \?><\?= \$fromOnboarding \? '&amp;onboarding=1' : '' \?>"/);
  assert.ok(!CLIENTS.includes('Continue to Add Computers'));
  // The tour speaks the route's words.
  const scenes = TOUR.slice(TOUR.indexOf('var SCENES = {'), TOUR.indexOf('var SEQUENCES = {'));
  for (const word of ['endpoint', 'deployment', 'Milepost property', 'Add Computers']) assert.ok(!scenes.includes(word), word);
});
