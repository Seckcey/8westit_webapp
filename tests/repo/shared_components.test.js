'use strict';
/**
 * Shared component guard: the fixes every page inherits from the shell and the shared sheets.
 *
 * Each test pins one thing a screenshot review found broken on several pages at once, at the place it
 * was fixed (the shared stylesheet or the shell), so a later page cannot bring the fault back:
 *   - the offline dot and the "no scan" chip are readable in the dark theme;
 *   - a line written inside a page head sits under the title;
 *   - page content keeps clear of the floating Westy helper;
 *   - a rail label stays on one line;
 *   - a signed-in page drawn without the rail is one centred, themed column;
 *   - text for screen readers is hidden on every page, not only where a page sheet says so;
 *   - a screen has one filled button.
 *
 * Source-only. The screens gallery (portal/tests/screens_gallery.mjs) is where these are looked at.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const APP_CSS = read('portal/public/assets/css/app.css');
const SHELL_CSS = read('portal/public/assets/css/experience.css');
const APPJS = read('portal/public/assets/js/app.js');
const RENDER = read('portal/lib/render.php');

/** The declarations of the first rule whose selector list is exactly `selector`. */
function rule(css, selector) {
  // the selector must be the whole selector list of a rule: it starts where the previous rule, a comment
  // or a line ends, and the brace follows it directly
  for (let at = css.indexOf(selector); at >= 0; at = css.indexOf(selector, at + 1)) {
    const before = at === 0 ? '\n' : css[at - 1];
    const after = css.slice(at + selector.length).match(/^ ?\{/);
    if (!/[\n}/]/.test(before) || !after) continue;
    const open = at + selector.length + after[0].length - 1;
    return css.slice(open + 1, css.indexOf('}', open));
  }
  return assert.fail(`no rule whose selector is exactly ${selector}`);
}

/** Filled buttons in a page's source: a class attribute that contains btn-primary as a literal. */
function filledButtons(source) {
  return (source.match(/class="[^"<]*\bbtn-primary\b[^"]*"/g) || []).length;
}

test('offline is a ring in a readable ink, not a pale fill', () => {
  const off = rule(APP_CSS, '.dot-off');
  assert.match(off, /background:transparent/);
  assert.match(off, /box-shadow:inset 0 0 0 2px var\(--ink-3\)/);
  assert.doesNotMatch(off, /--line-strong/, 'the old fill was 1.85:1 on the dark surface');
});

test('the "no scan" chip is the plain tag at full strength', () => {
  const chip = RENDER.match(/<span class="tag"[^>]*>no scan<\/span>/);
  assert.ok(chip, 'render_agent_patch_state() prints the "no scan" tag');
  assert.doesNotMatch(chip[0], /opacity/, 'dimming the tag takes its text under 4.5:1');
});

test('a line inside a page head sits under the title, never pulled up into it', () => {
  assert.match(rule(SHELL_CSS, '.experience-shell .page-head h1,.experience-shell .page-head h2'), /margin:0/);
  const sub = rule(SHELL_CSS, '.experience-shell .page-head .page-sub,.experience-shell .page-head :is(h1,h2)+p');
  assert.match(sub, /margin:4px 0 0/);
  // order matters: this must come after the general .page-sub rule with the negative top margin
  assert.ok(SHELL_CSS.indexOf('.experience-shell .page-head .page-sub') > SHELL_CSS.indexOf('.experience-shell .page-sub {'));
});

test('page content keeps clear of the floating Westy helper', () => {
  assert.match(APPJS, /if \(document\.getElementById\('westy-root'\)\) document\.body\.classList\.add\('has-westy-helper'\)/);
  const clear = rule(SHELL_CSS, '  body.has-westy-helper.experience-shell main.container');
  assert.match(clear, /padding-right:max\(32px, calc\(92px - /, 'the helper is 56px wide and 20px from the edge');
});

test('a rail label stays on one line', () => {
  const label = rule(APP_CSS, '.nav-txt');
  assert.match(label, /white-space:nowrap/);
  assert.match(label, /text-overflow:ellipsis/);
  assert.match(label, /overflow:hidden/);
});

test('a signed-in page without the rail is one centred column in the chosen theme', () => {
  assert.match(rule(APP_CSS, '  body.mp-plain'), /display:block/);
  const page = read('portal/public/suite_customer_metadata.php');
  assert.match(page, /<body class="mp-plain">/);
  assert.match(page, /assets\/css\/app\.css\?v=<\?= e\(MP_ASSET_VER\) \?>/);
  assert.match(page, /data-theme|mp-theme/, 'the page applies the saved theme before it paints');
});

test('screen-reader text is hidden by the shared sheet on every page', () => {
  const hidden = rule(APP_CSS, '.sr-only');
  assert.match(hidden, /position:absolute/);
  assert.match(hidden, /clip:rect\(0,0,0,0\)/);
});

test('buttons in a row of actions and table headers do not break inside a word', () => {
  assert.match(rule(APP_CSS, '.row-actions .btn-sm'), /white-space:nowrap/);
  assert.doesNotMatch(rule(APP_CSS, '.btn-sm'), /nowrap/, 'a long label alone on a phone must be able to wrap');
  const head = rule(APP_CSS, '.grid thead th');
  assert.match(head, /overflow-wrap:normal/);
  assert.match(head, /word-break:normal/);
});

test('My Milepost preferences has one filled button', () => {
  const page = read('portal/public/account.php');
  assert.strictEqual(filledButtons(page), 1);
  assert.match(page, /<button class="btn-ghost" type="submit">Update password<\/button>/);
});

test('setup steps are a route, and only the step you are on is filled', () => {
  const page = read('portal/public/onboarding.php');
  assert.match(page, /<ol class="mp-route" aria-label="Setup steps">/);
  assert.match(page, /\$isNow = !\$done && !\$optional && !\$nowShown;/);
  assert.match(page, /class="btn-sm <\?= \$isNow \? 'btn-primary' : 'btn-ghost' \?>"/);
  assert.doesNotMatch(page, /&#9675;|&#8226;/, 'no raw glyph beside the step number');
  // the tour still finds the steps it could find before
  assert.match(page, /<\?= !\$done && !\$optional \? 'data-mp-tour="onboarding-navigate"' : '' \?>/);
  for (const part of ['.mp-route', '.mp-route-mark', '.mp-route .is-done .mp-route-mark', '.mp-route .is-now .mp-route-mark']) rule(APP_CSS, part);
});

test('Clients: the head button steps back while the add form carries the filled one', () => {
  const page = read('portal/public/clients.php');
  assert.match(page, /class="<\?= \$showAdd \|\| \$customerOnboardingPlan !== null \? 'btn-ghost' : 'btn-primary' \?>" href="clients\.php\?<\?= e\(\$addQuery\) \?>#add-client"/);
  assert.match(page, /<a class="btn-ghost" href="clients\.php\?add=1#add-client">Add client →<\/a>/);
  // the empty state is a title, a sentence and one button, each on its own line
  assert.match(rule(APP_CSS, '.mp-empty>b'), /display:block/);
  assert.match(rule(APP_CSS, '.mp-empty>b+span'), /display:block/);
});

test('Home: the empty "Your clients" card does not repeat the first-steps filled button', () => {
  const page = read('portal/public/index.php');
  assert.match(page, /<a class="btn btn-ghost" href="clients\.php\?add=1">Add client<\/a>/);
});

test('Team and MSPs: boxes show whole values and a row of buttons shares one line', () => {
  const users = read('portal/public/users.php');
  assert.match(users, /<label class="users-email"><span class="mp-visually-hidden">Sign-in email<\/span><input type="email" name="email"/);
  assert.match(users, /<div class="row-actions users-actions">/);
  assert.match(rule(APP_CSS, '.inline-form .users-email'), /min-width:260px/);
  assert.match(rule(APP_CSS, '.users-actions'), /flex-wrap:nowrap/);

  const tenants = read('portal/public/tenants.php');
  assert.match(tenants, /<table class="grid tenants-grid">/);
  assert.match(tenants, /<thead><tr><th>MSP<\/th><th>Status<\/th><th>In use<\/th><th>Alert email<\/th><th>Actions<\/th><\/tr><\/thead>/);
  assert.match(rule(APP_CSS, '.tenants-grid th,.tenants-grid code,.tenants-use'), /white-space:nowrap/);
  // every action the page had is still a POST form with its confirmation
  for (const action of ['tenant_rename', 'tenant_recipients', 'tenant_suspend', 'tenant_close', 'tenant_reactivate']) {
    assert.ok(tenants.includes(`name="action" value="${action}"`), `${action} form is still on the page`);
  }
});

test('UniFi: status is a word in a tag, and the caption is not drawn twice', () => {
  const view = read('portal/lib/unifi_view.php');
  assert.match(view, /<span class="tag <\?= \$deviceState === 'online' \? 'tag-done' : \(\$deviceState === 'offline' \? 'tag-error' : ''\) \?>"><\?= e\(ucfirst\(\$deviceState\)\) \?><\/span>/);
  const sheet = read('portal/public/assets/css/provider-views.css');
  assert.match(sheet, /\.unifi-stack \.unifi-actions :is\(a,button\):is\(\.btn-primary,\.btn-ghost\)\{min-height:36px\}/);
  assert.match(sheet, /\.unifi-account \.unifi-account-form :is\(input,select,button\)\{min-height:40px\}/);
});
