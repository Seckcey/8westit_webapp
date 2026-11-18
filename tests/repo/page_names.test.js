'use strict';
/**
 * Page names guard: one name per page, the same wherever a person meets it.
 *
 *   - A page a rail item opens carries that item's name: its browser-tab title (the first argument of
 *     layout_header(); render.php adds " · Milepost") and its heading.
 *   - Search (the palette's page list) and the account menu use the same name.
 *   - No tab title carries an old product phrase in front of the page name.
 *   - A computer is called a computer in the sentences this guard lists; phones and tablets keep
 *     their own words.
 *   - Home's attention tile uses the words of the Needs attention headline.
 *
 * Source-only. portal/tests/navigation_shell_test.php and palette_data_test.php render the rail and
 * the search list and check the same names there.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT, screens } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const plain = (html) => html.replace(/&amp;/g, '&').replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim();

const RENDER = read('portal/lib/render.php');

/** Every rail item: [page file, the name the rail shows], from the one list of screens (portal/lib/screens.php). */
const RAIL = screens().rail.map((s) => [s.file, s.label]);

/** Pages whose heading is drawn by a shared view, not in the page file: [page, file with the heading]. */
const HEADING_ELSEWHERE = {
  'mobile_devices.php': 'portal/lib/mobile_devices.php',
  'bitdefender.php': 'portal/lib/bitdefender_workspace_view.php',
};
/** Home greets the person by name instead of repeating "Home"; its tab title still says Home. */
const GREETING = new Set(['index.php']);

test('the rail was read', () => {
  assert.ok(RAIL.length >= 20, `found ${RAIL.length} rail items`);
  assert.ok(RAIL.some(([file, name]) => file === 'msp_settings.php' && name === 'MSP settings'));
});

test('a page a rail item opens has that item\'s name as its tab title', () => {
  for (const [file, name] of RAIL) {
    const page = read(`portal/public/${file}`);
    const title = page.match(/layout_header\(\s*'((?:[^'\\]|\\.)*)'/);
    assert.ok(title, `${file} passes a literal title to layout_header()`);
    assert.strictEqual(plain(title[1]), name, `${file}: the tab title is the rail item's name`);
  }
});

test('a page a rail item opens has that item\'s name as its heading', () => {
  for (const [file, name] of RAIL) {
    if (GREETING.has(file)) continue;
    const source = read(HEADING_ELSEWHERE[file] || `portal/public/${file}`);
    const headings = [
      ...[...source.matchAll(/<h([12])[^>]*>([\s\S]*?)<\/h\1>/g)].map((m) => plain(m[2])),
      // mp_page_head() in render.php prints its first argument as the page's one h1
      ...[...source.matchAll(/mp_page_head\(\s*'((?:[^'\\]|\\.)*)'/g)].map((m) => plain(m[1].replace(/\\'/g, "'"))),
    ];
    assert.ok(headings.includes(name), `${file}: one of its headings is "${name}" (found: ${headings.slice(0, 3).join(' | ')})`);
  }
});

test('search and the account menu use the page names', () => {
  // the palette's page list is the one list of screens: a page's name, file and search words
  assert.match(screens().byFile['msp_settings.php'].keys, /\boverview\b/, 'searching "overview" still finds it');
  assert.match(RENDER, /href="work_queue\.php"[\s\S]{0,120}?>Needs attention<span class="w365-menu-hint">/);
  assert.match(RENDER, /href="msp_settings\.php"[\s\S]{0,120}?>MSP settings<span class="w365-menu-hint">/);
  assert.match(RENDER, /href="tenants\.php"[\s\S]{0,120}?>Platform operations<span class="w365-menu-hint">/);
});

test('no tab title carries an old product phrase', () => {
  const dir = path.join(REPO_ROOT, 'portal', 'public');
  for (const file of fs.readdirSync(dir).filter((f) => f.endsWith('.php'))) {
    const page = read(`portal/public/${file}`);
    for (const m of page.matchAll(/layout_header\(\s*'((?:[^'\\]|\\.)*)'/g)) {
      assert.doesNotMatch(m[1], /Technician Workspace|Platform Operations ·|MSP Admin ·/, `${file}: "${m[1]}"`);
    }
  }
  assert.doesNotMatch(RENDER, />Technician Workspace</, 'the account menu names the page, not the old workspace');
});

test('a link that opens a page says that page\'s name', () => {
  assert.match(read('portal/public/tenants.php'), /href="msp_settings\.php">Edit in MSP settings<\/a>/);
  assert.match(read('portal/public/msp_settings.php'), /href="tenants\.php">Platform operations<\/a>/);
  const keys = read('portal/public/enroll-keys.php');
  assert.match(keys, /layout_header\('Enrollment keys', \$user, false, true\);/);
  assert.match(keys, /mp_page_head\('Enrollment keys', \[/);
});

test('a computer is called a computer', () => {
  const gone = {
    'portal/public/agent.php': [/Every device must belong/, />Device email and hardware outcome</],
    'portal/public/hardware_outcome.php': [/[Dd]evice email/, /earlier device assignment/],
    'portal/public/users.php': [/Can view devices/, /connect to devices/],
    'portal/public/customer_monitoring.php': [/<h2>Device coverage<\/h2>/, /device reports/],
    'portal/public/westy_settings.php': [/read device facts/],
    'portal/public/work_queue.php': [/\(device #/],
    'portal/public/assets/js/westy_queue.js': [/\(device #/],
    'portal/public/audit_trail.php': [/Device id/],
  };
  for (const [file, patterns] of Object.entries(gone)) {
    const source = read(file);
    for (const pattern of patterns) assert.doesNotMatch(source, pattern, `${file} still says ${pattern}`);
  }
  assert.match(read('portal/public/agent.php'), /'Every computer must belong to a client\.'/);
  // a role's line says everything the role can see, not only computers
  const team = read('portal/public/users.php');
  assert.ok(team.includes("'Can view all clients and run approved actions'"), 'short enough for its column, and not only computers');
  assert.ok(team.includes('Technicians can view clients and their computers, phones, tablets and network devices,'), 'the full list is written out once');
  assert.match(read('portal/public/customer_monitoring.php'), /<h2>Computer coverage<\/h2>/);
  assert.match(read('portal/public/work_queue.php'), /' \(computer #'\.\$aid\.'\) · '/);
  // the scope of a schedule or automatic fix, and the Westy diagnostics page
  for (const file of ['portal/public/automation.php', 'portal/public/automation_approvals.php', 'portal/lib/automation_review.php']) {
    assert.ok(!read(file).includes('All devices'), `${file} says "All computers"`);
    assert.ok(read(file).includes('All computers'));
  }
  const diag = read('portal/public/westy_diag.php');
  assert.ok(diag.includes('pick a computer') && diag.includes('Pick a Windows computer…') && diag.includes('<label>Computer'));
  assert.ok(!/pick a device|Pick a Windows device|<label>Device|probe the device|live device/.test(diag));
  assert.ok(read('portal/public/api/assistant_diag.php').includes("json_err('Pick a computer.', 400);"));
  // phones and tablets keep their own words
  assert.match(read('portal/lib/mobile_devices.php'), /<h2>Phones &amp; tablets<\/h2>/);
});

test('Home\'s attention tile names its destination and keeps network alerts separate', () => {
  const home = read('portal/public/index.php');
  const page = read('portal/public/work_queue.php');
  // The destination keeps its headline; the number tile names the page it opens.
  for (const phrase of ['thing on a computer needs', 'things on computers need', 'thing needs', 'things need']) {
    assert.ok(page.includes(`'${phrase}'`), `Needs attention says "${phrase}"`);
  }
  assert.match(page, /' network ' \. \(\$networkAlerts === 1 \? 'alert is' : 'alerts are'\) \. ' open<\/a>\.'/);
  assert.ok(home.includes('<span class="home-number-label">Needs attention</span>'));
  assert.ok(home.includes('href="work_queue.php" data-home-tile="attention"'));
  assert.ok(home.includes("network <?= $home['network_alerts'] === 1 ? 'alert' : 'alerts' ?> also open"));
  // the big number is the computers' share; network alerts are named beside it, never folded in
  assert.ok(home.includes("max(0, (int)$home['attention_count'] - (int)$home['network_alerts'])"));
  assert.doesNotMatch(home, /items need|item needs/);
});

test('Add a client asks one question up front, and the rest is in More options', () => {
  const page = read('portal/public/clients.php');
  const form = page.slice(page.indexOf('<details class="card client-onboarding" id="add-client"'), page.indexOf('<form method="post" id="customer-cancel-form">'));
  const more = form.slice(form.indexOf('<details class="setup-details" id="customer-more-options"'), form.indexOf('</details>'));
  // up front: the name, the report contact, and "later"
  const front = form.slice(0, form.indexOf('<details class="setup-details" id="customer-more-options"'));
  for (const id of ['customer-name', 'customer-report-email', 'customer-portal-only']) assert.ok(front.includes(`id="${id}"`), id);
  assert.ok(front.includes('Who gets this client’s weekly report?') && front.includes('Add the report contact later'));
  assert.ok(front.includes('No report is sent and nobody is invited until you add one.'));
  // Who owns the customer portal is written once and placed by workspace: in plain sight wherever the
  // box starts ticked (nobody may be invited by a control they did not see), inside More options in
  // the house workspace, where it starts unticked and sends nothing.
  assert.ok(front.includes("ob_start(); ?>") && front.includes("<?php $ownerChoice = (string)ob_get_clean(); if (!$houseOwnerChoice) echo $ownerChoice; ?>"));
  assert.ok(more.includes("<?= $ownerChoice ?>") && form.includes('<?php if ($houseOwnerChoice): ?><details class="setup-details" id="customer-more-options"'),
    'More options holds only the house owner choice, so it is shown only in the house workspace');
  assert.strictEqual(form.split('id="customer-invite-owner"').length - 1, 1, 'one box, not two');
  assert.ok(front.includes("<?= ($draft['invite_owner'] ?? !$houseOwnerChoice) ? 'checked' : '' ?>"), 'its starting state did not change');
  // the permanent client ID is generated and only shown on the review: nobody types it (Frank, 2026-11-15)
  assert.ok(!page.includes('id="customer-id-slug"') && !page.includes('name="identity_tenant_slug"'), 'the client ID is never asked');
  assert.ok(more.includes('<summary>More options</summary>'));
  assert.ok(page.includes("<dt>Client ID (permanent)</dt><dd><?= e($customerOnboardingPlan['identity_tenant_slug']) ?></dd>"), 'the review shows the generated client ID');
  assert.ok(front.includes("'Choose who owns the customer portal'") && front.includes("'Invite this contact to the customer portal as its owner'")
    && front.includes("'Make this contact the customer portal owner later'"));
  // the field names the server reads did not change
  for (const name of ['name', 'weekly_report_email', 'portal_only', 'invite_owner', 'owner_invite_email']) assert.ok(form.includes(`name="${name}"`), name);
  for (const action of ['plan_identity', 'apply_identity', 'cancel_identity']) assert.ok(page.includes(`name="action" value="${action}"`), action);
  // a required box inside a closed section must open it, or the browser refuses the form without a word
  // only the first refused box is acted on, so an empty form leaves the person in the business name
  assert.ok(page.includes('if (firstRefused(box.form) !== box) return;') && page.includes('if (control.willValidate && !control.validity.valid) return control;'));
  assert.ok(page.indexOf('if (firstRefused(box.form) !== box) return;') < page.indexOf('more.open = true;', page.indexOf("box.addEventListener('invalid'")), 'decided before the section is opened');
  assert.ok(page.includes("box.addEventListener('invalid', function () {") && page.includes('if (more.open) return;')
    && page.includes('box.focus();') && page.includes("if (typeof box.reportValidity === 'function') box.reportValidity();"),
    'the section opens, the person is put in the box and the message shows on the first submit');
  // Cancel throws the pending client away, so it is not offered beside "Back to review"
  assert.match(page, /<\?php if \(\$editReview\): [^?]*\?><a class="btn-ghost" href="clients\.php\?<\?= e\(\$addQuery\) \?>#add-client">Back to review<\/a><\?php else: \?><button type="submit" class="btn-ghost" form="customer-cancel-form" formnovalidate>Cancel<\/button><\?php endif; \?>/);
  assert.ok(page.includes("$moreOpen = $editReview || ($flash !== null && ($flash[0] ?? '') === 'err' && $draft !== [])"));
  // old words are gone, and no all-capital line sits above a title
  for (const old of ['Permanent client ID name', 'No report contact yet (portal-only)', 'Review client →', '← Edit details',
    'THE BUSINESSES YOU SUPPORT', 'ADD CLIENT · REVIEW', 'setup-eyebrow']) assert.ok(!page.includes(old), old);
});

test('the review shows four facts and one sentence; the caveats are in the disclosure, word for word', () => {
  const page = read('portal/public/clients.php');
  const review = page.slice(page.indexOf('<h3>Review <?= e($customerOnboardingPlan'), page.indexOf('<?php elseif ($isAdmin): ?>'));
  const rows = [...review.matchAll(/<dt>(.*?)<\/dt>/g)].map((m) => m[1]);
  assert.deepStrictEqual(rows, ['Business name', 'Weekly report goes to',
    "Customer portal owner <?= $customerOnboardingPlan['owner_invite_email'] !== null && $providerInvitations ? '(will be invited)' : '(no invitation)' ?>",
    'Client ID (permanent)'], 'the owner row says whether that person will be invited');
  const beforeDisclosure = review.slice(0, review.indexOf('<details class="setup-details">'));
  const disclosure = review.slice(review.indexOf('<details class="setup-details">'));
  assert.ok(beforeDisclosure.includes('<p>Nothing has been created yet.</p>'));
  assert.strictEqual((beforeDisclosure.match(/<p[ >]/g) || []).length, 1, 'one sentence above the buttons, no caveats');
  assert.ok(disclosure.includes('<summary>What else does Add client do?</summary>'));
  for (const sentence of [
    'This adds a client inside your current Milepost organization. It does not create another Milepost tenant.',
    'The client ID name cannot be renamed later. No invitation email is sent by this step.',
    'This saves the selected first-owner address separately from the report contact. The initial owner choice cannot be changed here after saving. It does not queue or send an owner invitation. After saving, review the invitation in 8 West ID, which checks your access before you send it. Delivery and acceptance are separate.',
    'It creates the client record and records the shared customer setup for Safeharbor and 8 West ID together. Their existing delivery rules still apply. This step does not create billing, post an invoice, or control a computer.',
  ]) {
    assert.ok(disclosure.includes(sentence), sentence.slice(0, 40));
    assert.ok(!beforeDisclosure.includes(sentence));
  }
  assert.ok(review.includes('>Edit details</a>') && review.includes('data-mp-tour="clients-submit">Add client<'));
  // after adding: one callout with one button, and the head button steps back
  assert.match(page, /<div class="mp-callout client-saved"><div><h3><\?= e\(\$createdClient\['name'\]\) \?> is saved<\/h3>/);
  assert.ok(page.includes('>Add first computer</a></div>'));
  assert.ok(page.includes("$showAdd = (string)($_GET['add'] ?? '') === '1' || !$clients || $editReview || $draft !== [];"), 'a second empty form does not open under the saved step');
});

// ── Three security decisions (Frankie, 2026-11-11) ──────────────────────────────────────────────
test('Enrollment keys is for administrators only, and is offered to administrators only', () => {
  const keys = read('portal/public/enroll-keys.php');
  assert.ok(keys.includes('$user = require_admin();') && !/\$user = require_login\(\);/.test(keys));
  assert.ok(keys.indexOf('$user = require_admin();') < keys.indexOf('csrf_check();'), 'refused before any POST is read');
  // Search offers it to administrators only, from the one list of screens; the rail has no link to it.
  const keysRow = screens().byFile['enroll-keys.php'];
  assert.deepStrictEqual([keysRow.place, keysRow.offered], ['search', ['house', 'admin']], 'offered by search, to administrators only');
  const palette = read('portal/public/palette_data.php');
  assert.match(palette, /foreach \(mp_screens_search_only\(\$u\) as \$screen\) \$pages\[\] = mp_screen_search_page\(\$screen\);/, 'search reads that table');
  assert.ok(!palette.includes("'enroll-keys.php'"), 'and keeps no second, hand-kept row for it');
  assert.ok(!read('portal/lib/render.php').includes("'enroll-keys.php'"), 'the rail has no link to it');
});

test('MSP settings calls each page by the name the rail gives it', () => {
  const page = read('portal/public/msp_settings.php');
  const rows = [...page.matchAll(/<a class="settings-row-name" href="([^"]+)">([^<]+)<\/a>/g)].map((m) => [m[1], plain(m[2])]);
  assert.strictEqual(rows.length, 15);
  // Alerts is the one page listed here by what it holds for an administrator, not by its rail name
  // (tests/repo/client_navigation.test.js pins that link text).
  const byWhatItHolds = new Set(['alerts.php']);
  let checked = 0;
  for (const [href, name] of rows) {
    const rail = RAIL.find(([file]) => file === href);
    if (!rail || byWhatItHolds.has(href)) continue;
    assert.strictEqual(name, rail[1], `${href} is "${rail[1]}" on the rail`);
    checked++;
  }
  assert.ok(checked >= 8, `compared ${checked} rows with the rail`);
  // and by the tab title of the page it opens
  for (const [href, name] of rows) {
    if (!/^[a-z_]+\.php$/.test(href) || byWhatItHolds.has(href)) continue;
    const title = read(`portal/public/${href}`).match(/layout_header\('([^']+)'/);
    assert.ok(title, href);
    if (href === 'network_integrations.php') continue;   // its first layout_header() is the "unavailable" page
    assert.strictEqual(name, title[1], `${href} is titled "${title[1]}"`);
  }
  assert.doesNotMatch(page, /Milepost staff access|Suite company branding|Overview &amp; recipients|Operational alert recipients/);
});

test('the audit pages read computer names for the viewer\'s workspace only', () => {
  const lib = read('portal/lib/audit_trail.php');
  assert.ok(lib.includes("$st = $pdo->prepare('SELECT id, hostname, display_name FROM agents WHERE tenant_id = ?');"));
  assert.ok(lib.includes('$st->execute([$tenantId]);') && lib.includes('if ($tenantId <= 0) return [];'));
  for (const page of ['portal/public/audit_trail.php', 'portal/public/audit_export.php']) {
    const src = read(page);
    assert.ok(src.includes('$agentsById = mp_audit_agent_labels(db(), tenant_require());'), page);
    assert.doesNotMatch(src, /FROM\s+agents/i, `${page} has no read of its own on computers`);
    // every read on the page carries the workspace (the page also reads people's names; the CSV does not)
    const people = page.endsWith('audit_trail.php') ? 'SELECT id, username, full_name FROM users WHERE tenant_id = ?' : 'SELECT id, username FROM users WHERE tenant_id = ?';
    assert.ok(src.includes(`'${people}', [tenant_require()]`), page);
    assert.ok(src.includes("$where = 'created_at >= ? AND tenant_id = ?';") && src.includes('$bind  = [$fromUtc, tenant_require()];'));
  }
  // the page's two newer reads: which computers have a page to link to, and which actions fill the What list
  assert.ok(lib.includes("$st = $pdo->prepare('SELECT id FROM agents WHERE tenant_id = ? AND is_archived = 0');"));
  const trail = read('portal/public/audit_trail.php');
  assert.ok(trail.includes('$agentPages = mp_audit_agent_pages(db(), tenant_require());'));
  assert.ok(trail.includes("$st = db()->prepare('SELECT DISTINCT action FROM audit_log WHERE created_at >= ? AND tenant_id = ? ORDER BY action LIMIT 500');"));
  assert.ok(trail.includes('$st->execute([$fromUtc, tenant_require()]);'));
  assert.strictEqual((trail.match(/FROM\s+audit_log/g) || []).length, 3, 'three reads of the log, each with the workspace');
  // the client an entry was about is named from this workspace's clients only, through the seam
  assert.ok(trail.includes("tenant_query(db(), 'SELECT id, name FROM clients WHERE tenant_id = ?', [tenant_require()])"));
  assert.doesNotMatch(read('portal/public/audit_export.php'), /FROM\s+clients/i, 'the CSV keeps the stored detail and reads no client names');
  assert.strictEqual((trail.match(/tenant_require\(\)/g) || []).length, 7, 'AI staff names, people, client names, computer names, computer pages, the trail, the What list');
  assert.ok(trail.includes("tenant_query(db(),'SELECT id,display_name FROM ai_staff_members WHERE tenant_id=?',[tenant_require()])"), 'AI staff are named from this workspace only, through the seam');
  // a computer's name is a link only when it is this workspace's and still has a page
  assert.ok(trail.includes("isset($agentPages[$ev['agent_id']], $agentsById[$ev['agent_id']])): ?><a href=\"agent.php?id=<?= (int)$ev['agent_id'] ?>\">"));
});

test('a removed teammate is kept, switched off and stamped, and sign-in refuses them before anything else', () => {
  const team = read('portal/public/users.php');
  const del = team.slice(team.indexOf("} elseif ($action === 'delete') {"), team.indexOf("} elseif ($action === 'restore') {"));
  assert.ok(del.includes("mp_user_remove(db(), tenant_require(), $id, gmdate('Y-m-d H:i:s'));"));
  // Never erase: neither the page nor its helpers contain a statement that deletes a person.
  assert.doesNotMatch(team, /DELETE\s+FROM\s+users/i);
  assert.doesNotMatch(read('portal/lib/user_accounts.php'), /DELETE\s+FROM\s+users/i);
  // Delete goes ahead only when the column is known to be there, and reports only a row that changed.
  assert.ok(del.indexOf("elseif ($removal !== 'yes') {") > 0 && del.indexOf("elseif ($removal !== 'yes') {") < del.indexOf('mp_user_remove('));
  assert.ok(del.indexOf("if ($removed['changed']) {") < del.indexOf("audit((int)$user['id'], null, 'user_delete'"), 'logged only when somebody was removed');
  assert.ok(del.includes("'Nobody was removed: that person is not on this team, or was removed already.'"));
  for (const action of ['toggle', 'reset', 'set_email']) {
    const block = team.slice(team.indexOf(`} elseif ($action === '${action}') {`));
    assert.ok(block.slice(0, block.indexOf('} elseif ($action ===', 10)).includes('elseif ($refuseRemoved($id)) {'), `${action} does not touch a removed person`);
  }
  const accounts = read('portal/lib/user_accounts.php');
  assert.ok(accounts.includes("'UPDATE users SET is_active = 0, removed_at = ? WHERE id = ? AND tenant_id = ? AND removed_at IS NULL'"));
  // put back = the stamp is cleared and nothing else: nobody is enabled by being put back
  assert.ok(accounts.includes("'UPDATE users SET removed_at = NULL WHERE id = ? AND tenant_id = ? AND removed_at IS NOT NULL'"));
  assert.doesNotMatch(accounts, /SET is_active = 1/);
  // fail closed: a check that could not be made is "unknown", and only a missing column is "no"
  assert.ok(accounts.includes("return mp_user_column_missing($e) ? 'no' : 'unknown';"));
  const state = accounts.slice(accounts.indexOf('function mp_user_removal_state('), accounts.indexOf('function mp_user_remove('));
  assert.ok(state.includes("return 'unknown';") && state.includes("if (!is_array($row)) return 'absent';") && state.includes("return empty($row['removed_at']) ? 'present' : 'removed';"));
  assert.ok(team.includes("if ($state === 'present') return false;"), 'only a person known to be on the team may be changed');
  assert.ok(team.includes("$state = $removal === 'yes' ? mp_user_removal_state(db(), tenant_require(), $id) : 'unknown';"));
  // the session lookup finds active rows only, which is what ends a removed person's open sessions
  assert.ok(read('portal/lib/tenancy.php').includes("'user_id'           => 'SELECT * FROM users WHERE id = ? AND is_active = 1',"));
  // Sign-in (Frankie allowed this change to the pinned file, 2026-11-11): a removed row is refused the
  // moment it is found, before any write; it is never claimed; a collision is a refusal.
  const auth = read('portal/lib/auth.php');
  const attempt = auth.slice(auth.indexOf('function suite_sso_attempt(): bool'), auth.indexOf('function logout(): void'));
  const bySubject = attempt.indexOf("if ($user !== null && !empty($user['removed_at'])) {");
  const byAddress = attempt.indexOf("if ($byEmail !== null && !empty($byEmail['removed_at'])) {");
  const bind = attempt.indexOf("'UPDATE users SET suite_subject = ? WHERE id = ? AND tenant_id = ?'");
  const sync = attempt.indexOf("'UPDATE users SET email = ? WHERE id = ? AND tenant_id = ?'");
  const create = attempt.indexOf('INSERT INTO users (tenant_id, username, password_hash');
  assert.ok(bySubject > attempt.indexOf("tenant_resolve_by('suite_subject', $subject)") && bySubject < bind && bySubject < sync && bySubject < create,
    'found by identity: refused before anything is written');
  assert.ok(byAddress > 0 && byAddress < bind, 'found by address: refused before an identity could be tied to the row');
  // by username: a removed row with no address of its own is that person (refused); with an address it is no candidate
  const byName = attempt.slice(attempt.indexOf("if ($byLocal !== null && !empty($byLocal['removed_at'])) {"), attempt.indexOf('$user = suite_sso_pick_user($byEmail, $byLocal);'));
  assert.ok(byName.includes("if ($byEmail === null && trim((string)($byLocal['email'] ?? '')) === '') {") && byName.includes("return suite_sso_refuse('user_removed', $subject);")
    && byName.trimEnd().endsWith("$byLocal = null;\n        }"));
  assert.strictEqual(attempt.split("return suite_sso_refuse('user_removed', $subject);").length - 1, 3);
  // a claim is written together with the address, inside the same try: a refusal leaves the row as it was
  const firstWrite = Math.min(bind, sync, attempt.indexOf("'UPDATE users SET suite_subject = ?, email = ? WHERE id = ? AND tenant_id = ?'"));
  assert.ok(attempt.indexOf('$claimed = $user !== null;') > 0 && attempt.indexOf('$claimed = $user !== null;') < firstWrite, 'nothing is written where the claim is decided');
  assert.ok(attempt.lastIndexOf('try {', firstWrite) > attempt.indexOf('$claimed = $user !== null;'), 'every one of those writes is inside the try');
  assert.ok(attempt.includes("if (!empty($claimed) && $syncEmail) {"));
  // the two writes that can meet somebody else's address refuse instead of raising
  for (const write of [sync, create]) {
    const after = attempt.slice(write, write + 700);
    assert.ok(after.includes('} catch (PDOException $collision) {') && after.includes("if ((string)$collision->getCode() !== '23000') throw $collision;")
      && after.includes("return suite_sso_refuse('account_conflict', $subject);"));
  }
  // no statement names the new column, so sign-in runs the same before the migration is applied
  assert.doesNotMatch(attempt, /(WHERE|AND|SET)[^'\n]*removed_at/);
  assert.ok(attempt.indexOf("if (!(int)$user['is_active']) return suite_sso_refuse('user_inactive', $subject);") > create, 'the disabled check is where it was');
  // the pin on the sign-in file moved with this change, in the same commit
  const pin = read('portal/tests/suite_auth_policy_test.php');
  const canonical = Buffer.from(auth.replace(/\r\n/g, '\n'), 'utf8');
  assert.ok(pin.includes(`[__DIR__ . '/../lib/auth.php', ${canonical.length},`), 'the pinned size is this file\'s');
  assert.ok(pin.includes(require('node:crypto').createHash('sha256').update(canonical).digest('hex')), 'the pinned hash is this file\'s');
  // the migration is one additive column, valid on MySQL 8.0
  const migration = read('portal/db/migrations/2026-11-11_users_removed_at.sql');
  assert.ok(migration.includes('ALTER TABLE users ADD COLUMN removed_at DATETIME NULL DEFAULT NULL;'));
  assert.doesNotMatch(migration.replace(/\/\*[\s\S]*?\*\//g, ''), /IF NOT EXISTS|DROP |DELETE |UPDATE /i);
});

test('setup links are an administrator\'s to list, reopen and switch on or off, decided on the server', () => {
  const page = read('portal/public/deploy.php');
  // reopening by number: refused for a technician before the link is looked up, except the one they just made here
  assert.ok(page.includes('if (!$canAddClient && $newKeyId > 0 && $newKeyId !== $ownLinkId) {'));
  assert.ok(page.indexOf('if (!$canAddClient && $newKeyId > 0 && $newKeyId !== $ownLinkId) {') < page.indexOf('mp_computer_setup_find(db()'));
  // whose link it is: the one shared rule (same person, same workspace, four hours), not a copy of it
  assert.ok(page.includes("$ownLinkId = mp_computer_setup_own_link($_SESSION['mp_deploy_own'] ?? null, (int)($user['id'] ?? 0), tenant_require(), time());"));
  assert.ok(page.indexOf('$ownLinkId = mp_computer_setup_own_link(') < page.indexOf('if (!$canAddClient && $newKeyId > 0 && $newKeyId !== $ownLinkId) {'));
  const shared = read('portal/lib/computer_setup.php');
  assert.ok(shared.includes('const MP_COMPUTER_SETUP_OWN_LINK_SECS = 14400;'));
  assert.ok(shared.includes("&& (int)($note['uid'] ?? 0) === $userId") && shared.includes("&& (int)($note['tenant'] ?? 0) === $tenantId"));
  assert.ok(page.includes("$_SESSION['mp_deploy_own'] = ['id' => $newId, 'at' => time(), 'uid' => (int)$user['id'], 'tenant' => tenant_require()];"));
  // on/off: refused for a technician before either direction is tried
  assert.ok(page.indexOf("} elseif ($action === 'toggle' && !$canAddClient) {") > 0);
  assert.ok(page.indexOf("} elseif ($action === 'toggle' && !$canAddClient) {") < page.indexOf('mp_enrollment_key_activate_atomic(db()'));
  assert.ok(page.indexOf("} elseif ($action === 'toggle' && !$canAddClient) {") < page.indexOf('SET k.is_active = 0'));
  // the list: not read, and not drawn, for a technician
  assert.match(page, /\$keys = \[\];\r?\nif \(\$canAddClient\) \$keys = tenant_query\(db\(\), 'SELECT k\.id, k\.client_id/);
  const list = page.indexOf('<details class="card setup-existing"');
  assert.ok(page.lastIndexOf('<?php if ($canAddClient):', list) > page.lastIndexOf('<?php endif; ?>', list), 'the list sits inside the administrators-only block');
  // making a link is unchanged: a technician can still add a computer
  assert.ok(page.includes("if ($action === 'create') {") && !/\$action === 'create' && \$canAddClient/.test(page));
  // Home does not offer a technician a link that would be refused
  assert.ok(read('portal/public/index.php').includes("if (!$canAddClient && $setup !== null) $setup['href'] = 'deploy.php?client_id=' . (int)$setup['id'];"));
});
