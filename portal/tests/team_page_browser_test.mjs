/**
 * The Team page in a real browser: one Manage menu a row, and every action it holds still works.
 *
 * Serves the REAL public/users.php and the REAL lib/user_accounts.php over a small SQLite file with three
 * made-up people. Only the page shell, sign-in and the tenancy seam are stand-ins. It proves what a
 * rendered page cannot: that a menu opens one at a time and closes on Escape or a click elsewhere, that
 * "Change sign-in email" and "Set backup password" open that person's own row and put the cursor in it,
 * that Cancel hands focus back, that removing someone takes two deliberate clicks, and that the forms
 * inside the menu still post what they always posted. At 1440 and 390 pixels wide.
 *
 * Run: NODE_PATH=<dir>/node_modules MP_REQUIRE_PLAYWRIGHT=1 node portal/tests/team_page_browser_test.mjs
 */
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtemp, mkdir, copyFile, cp, readFile, writeFile, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
let chromium;
try { ({ chromium } = require('playwright')); } catch (error) {
  if (process.env.MP_REQUIRE_PLAYWRIGHT === '1' || process.env.GITHUB_ACTIONS === 'true') throw error;
  console.log('SKIP team page browser: Playwright is not installed');
  process.exit(0);
}
const portal = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const root = await mkdtemp(path.join(os.tmpdir(), 'mp-team-browser-'));
const shots = path.join(os.tmpdir(), 'mp-team-shots');
const PORT = 18987;
const base = 'http://127.0.0.1:' + PORT;
let server, browser, stderr = '';
const errors = [];

// The real initials helper, cut out of the real shell.
const realShell = (await readFile(path.join(portal, 'lib', 'render.php'), 'utf8')).replace(/\r\n/g, '\n');
const initialsAt = realShell.indexOf('function mp_name_initials(string $name): string');
assert.ok(initialsAt > 0, 'the initials helper is in the real shell');
const initials = realShell.slice(initialsAt, realShell.indexOf('\n}\n', initialsAt) + 3);

const shell = `<?php
session_start();
function enforce_https(): void {}
function require_admin(): array { return ['id' => 1, 'role' => 'admin', 'tenant_id' => 1, 'username' => 'avery']; }
function csrf_token(): string { return 'fixture-csrf'; }
function csrf_check(): void { if (($_POST['csrf'] ?? '') !== 'fixture-csrf') { http_response_code(403); exit('CSRF'); } }
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
require_once ${JSON.stringify(path.join(portal,'tests','page_head_standin.php'))};eval(page_head_source());   // the real page head (lib/render.php)
function db(): PDO {
    static $p; if ($p) return $p;
    $file = __DIR__ . '/../team.sqlite'; $new = !is_file($file);
    $p = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    if ($new) {
        $p->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER, username TEXT, full_name TEXT, email TEXT, password_hash TEXT,
            role TEXT, is_active INTEGER, last_login_at TEXT, removed_at TEXT, suite_subject TEXT);
          CREATE UNIQUE INDEX users_email ON users (email);
          INSERT INTO users (id, tenant_id, username, full_name, email, role, is_active, last_login_at) VALUES
            (1, 1, 'avery', 'Avery Quinn', 'avery.quinn@example.test', 'admin', 1, '2026-11-10 09:00:00'),
            (2, 1, 'jordan', 'Jordan Reyes', 'jordan.reyes@example.test', 'tech', 1, '2026-11-09 09:00:00'),
            (3, 1, 'sam', 'Sam Okafor', 'sam.okafor@example.test', 'tech', 0, NULL),
            (4, 2, 'elsewhere', 'Someone Elsewhere', 'someone@elsewhere.example.test', 'tech', 1, NULL);");
    }
    return $p;
}
function audit(...$args): void {}
function set_password(int $id, string $password): void { db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute(['set', $id]); }
function time_ago(?string $utc): string { return $utc ? 'a while ago' : 'never'; }
function suite_issuer_base_url(): string { return 'https://id.example.test'; }
${initials}
function layout_header(string $title, ?array $user = null, ...$rest): void {
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . e($title)
      . '</title><link rel="stylesheet" href="assets/css/app.css"><link rel="stylesheet" href="assets/css/experience.css"></head>'
      . '<body style="display:block"><main class="container" style="width:100%;max-width:1200px;margin:auto;padding:24px">';
}
function layout_footer(): void { echo '</main></body></html>'; }
`;
const seam = `<?php
const MP_SINGLE_TENANT_ID = 1;
class TenantScopeMissing extends RuntimeException {}
class TenantNotScoped extends LogicException {}
function tenant_require(): int { return 1; }
function tenant_query(PDO $p, string $sql, array $args = [], ?int $tenantId = null): PDOStatement { $s = $p->prepare($sql); $s->execute($args); return $s; }
function tenant_prepare(PDO $p, string $sql, ?int $tenantId = null): PDOStatement { return $p->prepare($sql); }
function mp_login_identity(string $typed): ?string { $v = strtolower(trim($typed)); return $v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : null; }
`;

try {
  await mkdir(path.join(root, 'lib')); await mkdir(path.join(root, 'public')); await mkdir(shots, { recursive: true });
  await writeFile(path.join(root, 'lib', 'render.php'), shell);
  await writeFile(path.join(root, 'lib', 'tenancy.php'), seam);
  await copyFile(path.join(portal, 'lib', 'user_accounts.php'), path.join(root, 'lib', 'user_accounts.php'));
  await copyFile(path.join(portal, 'public', 'users.php'), path.join(root, 'public', 'users.php'));
  await cp(path.join(portal, 'public', 'assets'), path.join(root, 'public', 'assets'), { recursive: true });
  server = spawn(process.env.MP_PHP_BINARY || 'php', ['-S', '127.0.0.1:' + PORT, '-t', path.join(root, 'public')], { stdio: ['ignore', 'ignore', 'pipe'] });
  server.stderr.on('data', (d) => { stderr += d; });
  for (let i = 0; i < 50; i++) { try { if ((await fetch(base + '/users.php')).ok) break; } catch { /* not up yet */ } await new Promise((r) => setTimeout(r, 100)); }

  browser = await chromium.launch();
  for (const width of [1440, 390]) {
    await rm(path.join(root, 'team.sqlite'), { force: true });   // each width starts from the same three people
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    const page = await context.newPage();
    page.on('pageerror', (e) => errors.push(e.message));
    const posts = []; page.on('request', (r) => { if (r.method() === 'POST') posts.push(r.postData() || ''); });
    const fits = async (what) => assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), what + ' does not widen the page at ' + width);
    const active = () => page.evaluate(() => { const a = document.activeElement; return a ? (a.getAttribute('aria-label') || a.getAttribute('name') || a.tagName) : ''; });
    const person = (name) => page.locator('table.users-grid > tbody > tr', { has: page.locator('td.users-person strong', { hasText: name }) });
    const manage = (name) => person(name).locator('[data-users-manage]');
    const items = async (name) => (await manage(name).locator('.users-manage-menu button').allTextContents()).map((s) => s.trim());

    await page.goto(base + '/users.php');
    assert.equal(await page.locator('table.users-grid > tbody > tr:not([hidden])').count(), 3, 'three people of this workspace, one row each');
    assert.equal(await page.getByText('Someone Elsewhere').count(), 0, 'another workspace\'s person is not here');
    assert.deepEqual(await page.locator('.users-avatar').allTextContents(), ['AQ', 'JR', 'SO']);
    assert.equal(await page.locator('table.users-grid input:visible').count(), 0, 'no box to type in until one is asked for');
    assert.equal(await page.locator('[data-users-manage]').count(), 2, 'one menu a row, for everyone but yourself');
    assert.equal(await manage('Avery Quinn').count(), 0, 'your own row has no menu: nothing there could lock you out');
    assert.equal(await person('Avery Quinn').locator('button, form, input').count(), 0);
    assert.equal(await person('Avery Quinn').getByRole('link', { name: 'My preferences' }).getAttribute('href'), 'account.php');
    assert.equal(await page.locator('#email-row-1, #reset-row-1').count(), 0);
    assert.equal(await page.locator('[data-users-manage][open]').count(), 0);
    assert.equal(await person('Sam Okafor').locator('.tag', { hasText: 'Access off' }).count(), 1);
    assert.equal(await person('Jordan Reyes').locator('.tag').count(), 0);
    assert.ok(await person('Jordan Reyes').getByText('jordan.reyes@example.test').isVisible(), 'what they sign in with is under the name');
    await fits('the list');
    await page.screenshot({ path: path.join(shots, 'team-' + width + '.png'), fullPage: true });

    // One menu at a time; Escape and a click elsewhere close it.
    await manage('Jordan Reyes').locator('summary').click();
    assert.deepEqual(await items('Jordan Reyes'), ['Turn off access', 'Change sign-in email', 'Set backup password', 'Remove from the team']);
    await fits('an open menu');
    await page.screenshot({ path: path.join(shots, 'team-menu-' + width + '.png'), fullPage: true });
    await manage('Sam Okafor').locator('summary').click();
    assert.equal(await manage('Jordan Reyes').evaluate((d) => d.open), false, 'opening another menu closes the first');
    assert.deepEqual(await items('Sam Okafor'), ['Turn access back on', 'Change sign-in email', 'Set backup password', 'Remove from the team']);
    await page.keyboard.press('Escape');
    assert.equal(await page.locator('[data-users-manage][open]').count(), 0, 'Escape closes it');
    assert.equal(await active(), 'Manage Sam Okafor', 'and focus is back on its button');
    await manage('Jordan Reyes').locator('summary').click();
    await page.locator('h1', { hasText: 'Team' }).click();
    assert.equal(await page.locator('[data-users-manage][open]').count(), 0, 'a click elsewhere closes it');

    // The two rows: that person's own, one at a time, cursor in the box, Cancel hands focus back.
    await manage('Jordan Reyes').locator('summary').click();
    await manage('Jordan Reyes').getByRole('button', { name: 'Change sign-in email' }).click();
    assert.equal(await page.locator('#email-row-2').isVisible(), true);
    assert.equal(await manage('Jordan Reyes').evaluate((d) => d.open), false, 'choosing an item closes the menu');
    assert.equal(await active(), 'email');
    assert.equal(await page.locator('#email-row-2 input[type=email]').inputValue(), 'jordan.reyes@example.test');
    assert.ok(await page.locator('#email-row-2').getByText('Sign-in email for Jordan Reyes').isVisible(), 'the row says whose it is');
    await page.locator('#email-row-2 input[type=email]').fill('typed.but.not.saved@example.test');
    await manage('Jordan Reyes').locator('summary').click();
    await manage('Jordan Reyes').getByRole('button', { name: 'Set backup password' }).click();
    assert.equal(await page.locator('#reset-row-2').isVisible(), true);
    assert.equal(await page.locator('#email-row-2').isVisible(), false, 'one row at a time');
    assert.equal(await active(), 'password');
    await fits('an open row');
    await page.locator('#reset-row-2 [data-reset-cancel]').click();
    assert.equal(await page.locator('#reset-row-2').isVisible(), false);
    assert.equal(await active(), 'Manage Jordan Reyes', 'Cancel hands focus back to that row\'s Manage');
    await manage('Jordan Reyes').locator('summary').click();
    await manage('Jordan Reyes').getByRole('button', { name: 'Change sign-in email' }).click();
    await page.locator('#email-row-2 input[type=email]').fill('typed.but.not.saved@example.test');
    await page.locator('#email-row-2 [data-email-cancel]').click();
    assert.equal(await page.locator('#email-row-2 input[type=email]').inputValue(), 'jordan.reyes@example.test', 'an address typed and not saved is dropped');
    assert.equal(await active(), 'Manage Jordan Reyes');
    assert.deepEqual(posts, [], 'nothing was sent by any of that');

    // Turn off access, and back on: the same form it always was.
    await manage('Jordan Reyes').locator('summary').click();
    await Promise.all([page.waitForNavigation(), manage('Jordan Reyes').getByRole('button', { name: 'Turn off access' }).click()]);
    assert.match(posts.at(-1), /action=toggle/); assert.match(posts.at(-1), /(^|&)id=2(&|$)/); assert.match(posts.at(-1), /is_active=0/);
    assert.ok(await page.getByText('Access turned off. They can no longer open Milepost.').isVisible());
    assert.equal(await person('Jordan Reyes').locator('.tag', { hasText: 'Access off' }).count(), 1);
    await manage('Jordan Reyes').locator('summary').click();
    await Promise.all([page.waitForNavigation(), manage('Jordan Reyes').getByRole('button', { name: 'Turn access back on' }).click()]);
    assert.ok(await page.getByText('Access turned back on. They can open Milepost again.').isVisible());
    assert.equal(await person('Jordan Reyes').locator('.tag').count(), 0);

    // A new sign-in email is saved from its row.
    await manage('Jordan Reyes').locator('summary').click();
    await manage('Jordan Reyes').getByRole('button', { name: 'Change sign-in email' }).click();
    await page.locator('#email-row-2 input[type=email]').fill('jordan.new@example.test');
    await Promise.all([page.waitForNavigation(), page.locator('#email-row-2 button', { hasText: 'Save' }).click()]);
    assert.match(posts.at(-1), /action=set_email/);
    assert.ok(await page.getByText('Email saved. They sign in with it.').isVisible());
    assert.ok(await person('Jordan Reyes').getByText('jordan.new@example.test').isVisible());
    // Clearing a saved address takes a second, deliberate click.
    await manage('Jordan Reyes').locator('summary').click();
    await manage('Jordan Reyes').getByRole('button', { name: 'Change sign-in email' }).click();
    await page.locator('#email-row-2 input[type=email]').fill('');
    const before = posts.length;
    await page.locator('#email-row-2 button', { hasText: 'Save' }).click();
    assert.equal(posts.length, before, 'the first click sends nothing');
    assert.ok(await page.locator('#email-row-2 button', { hasText: 'Confirm clear' }).isVisible());
    await page.locator('#email-row-2 [data-email-cancel]').click();

    // The server is what refuses your own account, whatever the page shows: a request made by hand
    // for your own number changes nothing and says why.
    for (const [fields, words] of [
      // (the value is twelve repeated letters: long enough for the form, and nothing anyone could use)
      [{ action: 'reset', id: '1', password: 'p'.repeat(12) }, "You can't set your own backup password on this page."],
      [{ action: 'set_email', id: '1', email: 'someone.else@example.test' }, "You can't change your own sign-in email on this page"],
      [{ action: 'set_email', id: '1', email: '' }, "You can't change your own sign-in email on this page"],
      [{ action: 'toggle', id: '1', is_active: '0' }, "You can't deactivate your own account."],
      [{ action: 'delete', id: '1' }, "You can't delete your own account."],
    ]) {
      const answer = await page.request.post(base + '/users.php', { form: { csrf: 'fixture-csrf', ...fields } });
      assert.equal(answer.status(), 200);
      assert.ok((await answer.text()).includes(words.replace("'", '&#039;')), fields.action + ' on your own account is refused');
    }
    await page.goto(base + '/users.php');
    assert.ok(await person('Avery Quinn').getByText('avery.quinn@example.test').isVisible(), 'your own sign-in email is as it was');
    assert.equal(await person('Avery Quinn').locator('.tag', { hasText: 'Access off' }).count(), 0, 'and you are still switched on');

    // Removing someone: two deliberate clicks, and then they are under Removed people.
    await manage('Sam Okafor').locator('summary').click();
    const remove = manage('Sam Okafor').locator('[data-confirm-delete]');
    assert.ok(await manage('Sam Okafor').getByText('until someone puts them back').isVisible(), 'the menu says what removing does');
    const sent = posts.length;
    await remove.click();
    assert.equal(posts.length, sent, 'the first click only arms it');
    assert.equal((await remove.textContent()).trim(), 'Confirm: remove from the team');
    assert.equal(await manage('Sam Okafor').evaluate((d) => d.open), true, 'the menu stays open while it is armed');
    await manage('Sam Okafor').locator('.users-manage-menu p').click();
    assert.equal((await remove.textContent()).trim(), 'Remove from the team', 'a click anywhere else takes it back');
    await remove.click();
    await remove.click({ delay: 0 });
    assert.equal(posts.length, sent, 'a double-click does not remove anybody');
    await page.waitForTimeout(650);
    await Promise.all([page.waitForNavigation(), remove.click()]);
    assert.match(posts.at(-1), /action=delete/); assert.match(posts.at(-1), /(^|&)id=3(&|$)/);
    assert.ok(await page.getByText('Removed. They are signed out and can no longer sign in to Milepost, including through 8 West ID.').isVisible());
    assert.equal(await page.locator('table.users-grid td.users-person strong', { hasText: 'Sam Okafor' }).count(), 0, 'no longer on the team list');
    await page.locator('details[data-users-removed] > summary').click();
    assert.ok(await page.locator('details[data-users-removed]').getByText('Sam Okafor').isVisible());
    assert.ok(await page.locator('details[data-users-removed]').getByText('choose Manage, then Turn access back on').isVisible());
    await fits('the removed list');
    await context.close();
  }
  assert.deepEqual(errors, []);
  assert.doesNotMatch(stderr, /PHP (?:Warning|Fatal error|Deprecated|Notice)/);
  console.log('PASS team page browser: one Manage menu a row, both rows, two-click remove, saves and focus at 1440px and 390px; screenshots ' + shots);
} finally {
  if (browser) await browser.close();
  if (server) server.kill();
  await rm(root, { recursive: true, force: true });
}
