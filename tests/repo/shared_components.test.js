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
  assert.ok(clear.includes('--mp-helper-clear:max(32px, calc(92px - '), 'the helper is 56px wide and 20px from the edge');
  assert.ok(clear.includes('padding-right:var(--mp-helper-clear)'));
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

test('My preferences has one filled button', () => {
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
  assert.match(rule(APP_CSS, '.inline-form .users-email'), /min-width:240px/);
  assert.match(rule(APP_CSS, '.users-quiet'), /width:0;min-width:100%/);
  assert.doesNotMatch(APP_CSS, /\.users-actions\{flex-wrap:nowrap\}/, 'on a wide font the row wraps; the table must stay inside its card');

  const tenants = read('portal/public/tenants.php');
  assert.match(tenants, /<table class="grid tenants-grid" data-phone="stack">/);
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

// ── Tables on a phone ────────────────────────────────────────────────────────────────────────────
// One shared behaviour, set in app.css and app.js: a table marked data-phone="stack" becomes one card per
// row with each value under its column's name; every other table that is cut off scrolls sideways and
// says so. Both live inside the phone breakpoint, so a wide screen is untouched.

/** The body of the "Tables on a phone" @media block in app.css. */
function phoneTableBlock() {
  const start = APP_CSS.indexOf('/* ══ Tables on a phone');
  assert.ok(start >= 0, 'app.css has the "Tables on a phone" section');
  const media = APP_CSS.indexOf('@media(max-width:780px){', start);
  assert.ok(media > start, 'the section has a phone breakpoint');
  return { before: APP_CSS.slice(start, media), inside: APP_CSS.slice(media) };
}

test('a stacked table is a card per row, only on a phone', () => {
  const { before, inside } = phoneTableBlock();
  assert.doesNotMatch(before, /table\[data-phone="stack"\][^{]*\{/, 'no stacking rule applies outside the phone breakpoint');
  assert.match(inside, /table\[data-phone="stack"\] thead\{position:absolute;width:1px;height:1px/, 'the header row stays for screen readers');
  assert.match(inside, /table\[data-phone="stack"\] tbody tr\{display:grid/);
  assert.match(inside, /table\[data-phone="stack"\] td\[data-label\]::before\{content:attr\(data-label\)/);
  assert.match(inside, /table\[data-phone="stack"\] td\[data-blank\]\{display:none\}/);
});

test('app.js names each stacked cell after its column', () => {
  assert.match(APPJS, /mpMain\.querySelectorAll\('table\[data-phone="stack"\]'\)/);
  assert.match(APPJS, /cell\.setAttribute\('data-label', label\)/);
  assert.match(APPJS, /cell\.getAttribute\('data-label'\) \|\| \(col > 0 && span === 1 \? heads\[col\] : ''\)/, 'a label written by the page wins; the first cell is the row title');
});

test('a table that is cut off says it scrolls sideways', () => {
  const { before, inside } = phoneTableBlock();
  assert.match(before, /\.mp-scroll-hint\{display:none\}/, 'the hint is never drawn on a wide screen');
  assert.match(inside, /\.mp-scroll-hint\{display:block/);
  assert.match(inside, /\.mp-scrolls:not\(\.is-at-end\)\{-webkit-mask-image:linear-gradient\(to right/);
  assert.match(APPJS, /hint\.textContent = 'Scroll sideways to see more \\u2192'/);
  assert.match(APPJS, /var cut = mpPhone\.matches && box\.scrollWidth - box\.clientWidth > 4;/, 'only on a phone, and only where content really is cut off');
  assert.match(APPJS, /var mpPhone = window\.matchMedia\('\(max-width: 780px\)'\);/);
  assert.match(APPJS, /if \(!cut && hint\) hint\.parentNode\.removeChild\(hint\);/, 'on a wider screen the line is not in the page at all');
  assert.match(APPJS, /mpPhone\.addEventListener\('change', mpScrollLater\)/);
  assert.match(APPJS, /mpMain\.querySelectorAll\('table:not\(\[data-phone="stack"\]\)'\)/, 'every other table is looked at');
});

test('the tables people act on from a phone are stacked', () => {
  const stacked = {
    'portal/public/clients.php': 1,
    'portal/public/users.php': 1,
    'portal/public/tenants.php': 1,
    'portal/public/enroll-keys.php': 1,
    'portal/public/deploy.php': 1,
    'portal/public/audit_trail.php': 1,
    'portal/public/customer_monitoring.php': 1,
    'portal/lib/mobile_devices.php': 2,
    'portal/lib/android_management_view.php': 2,
  };
  for (const [file, count] of Object.entries(stacked)) {
    assert.strictEqual((read(file).match(/<table[^>]*\bdata-phone="stack"/g) || []).length, count, file);
  }
  // a stacked table cannot also be sortable: its header row is not on screen on a phone
  for (const file of Object.keys(stacked)) assert.doesNotMatch(read(file), /<table[^>]*data-phone="stack"[^>]*data-sortable|<table[^>]*data-sortable[^>]*data-phone="stack"/, file);
});

test('Audit trail: full-height controls in one font, the product\'s words, every column on a phone', () => {
  const page = read('portal/public/audit_trail.php');
  assert.match(page, /<div class="seg" role="group" aria-label="Time range">/);
  assert.match(page, /<a class="seg-btn<\?= \$d === \$f\['days'\] \? ' is-on' : '' \?>"/);
  assert.match(page, /<button type="submit" class="btn-primary">Filter<\/button>/);
  assert.match(page, /<a class="btn-ghost" href="audit_trail\.php\?days=<\?= \(int\)\$f\['days'\] \?>">Clear<\/a>/);
  assert.match(page, /<a class="btn-ghost" href="audit_export\.php\?<\?= e\(\$qs\) \?>">Export CSV<\/a>/);
  assert.doesNotMatch(page, /class="pill"/, 'a pill is a 24px status chip, not a control');
  assert.match(page, /<label>Computer number <input type="number" name="agent_id"/);
  assert.match(page, /<label>Person number <input type="number" name="user_id"/);
  assert.doesNotMatch(page, /Device id|User id/);
  // the filter still sends the same three fields
  for (const field of ['name="days"', 'name="action"', 'name="user_id"', 'name="agent_id"']) assert.ok(page.includes(field), field);
});

test('the screens gallery shows the phone menu and the search panel', () => {
  const gallery = read('portal/tests/screens_gallery.mjs');
  assert.match(gallery, /\{ state: 'menu-open', open: 'menu', views: \['mobile-light'\] \}/);
  assert.match(gallery, /\{ state: 'search-open', open: 'search' \}/);
  assert.match(gallery, /await page\.click\('#nav-toggle'/);
  assert.match(gallery, /await page\.click\('\[data-mp-palette-open\]'/);
  assert.match(gallery, /search_has_focus: document\.activeElement === input/);
  assert.match(gallery, /if \(job\.views && !job\.views\.includes\(view\.key\)\) continue;/);
});

// ── Review round on #827 ────────────────────────────────────────────────────────────────────────

test('a rail label that is cut says its full name', () => {
  assert.match(APPJS, /if \(label\.scrollWidth > label\.clientWidth \+ 1\) link\.title = label\.textContent\.replace\(\/\\s\+\/g, ' '\)\.trim\(\);/);
  assert.match(APPJS, /else link\.removeAttribute\('title'\);/, 'a label that fits gets no tooltip');
  assert.match(APPJS, /topnav\.addEventListener\('mouseover', navFullName\);/);
  assert.match(APPJS, /topnav\.addEventListener\('focusin', navFullName\);/);
});

test('an identifier wraps inside a stacked card', () => {
  const { inside } = phoneTableBlock();
  assert.match(inside, /table\[data-phone="stack"\] code\{white-space:normal;overflow-wrap:anywhere\}/);
});

test('on a phone the page ends with room under its last control for the Westy helper', () => {
  const at = SHELL_CSS.indexOf('body.has-westy-helper.experience-shell main.container {padding-bottom:96px}');
  assert.ok(at > 0, 'the phone rule exists');
  assert.match(SHELL_CSS.slice(0, at).split('@media').pop(), /^\(max-width:780px\)/, 'and sits inside the phone breakpoint');
});

test('the screens gallery also closes the menu and the search panel with Escape', () => {
  const gallery = read('portal/tests/screens_gallery.mjs');
  assert.match(gallery, /\{ state: 'menu-closed-by-escape', open: 'menu', escape: true, views: \['mobile-light'\] \}/);
  assert.match(gallery, /\{ state: 'search-closed-by-escape', open: 'search', type: 'ca', escape: true,/);
  assert.strictEqual((gallery.match(/await page\.keyboard\.press\('Escape'\);/g) || []).length, 2);
  assert.match(gallery, /focus_on_menu_button: document\.activeElement === button/);
  assert.match(gallery, /focus_on_search_button:/);
});

test('the Home card speaks of computers to a screen reader too', () => {
  const view = read('portal/resources/views/home_recent_endpoints.php');
  assert.match(view, /aria-label="Your most recently accessed computers"/);
  assert.doesNotMatch(view, /endpoints</, 'no sentence on the card still says endpoints');
});

test('a button keeps its label whole: no break inside a word, no shrinking in a one-line form', () => {
  assert.match(rule(APP_CSS, '.btn-primary,.btn-ghost,.btn-danger,.btn-sm'), /overflow-wrap:normal;word-break:normal/);
  const inForm = rule(APP_CSS, '.inline-form :is(button,.btn-sm,.btn-ghost,.btn-primary)');
  assert.match(inForm, /flex-shrink:0/, 'the box beside the button yields, not the button');
  assert.match(inForm, /max-width:100%/, 'and on a phone a long label can still wrap between words');
  assert.doesNotMatch(APP_CSS, /\.tenants-grid \.row-actions\{flex-wrap:nowrap\}/, 'the workspace actions may wrap rather than squeeze the row');
});

test('last gallery pass: small things that looked unfinished', () => {
  // Westy: the search button sits beside its box at the same size, not under it
  const westy = read('portal/public/westy.php');
  assert.match(westy, /<form method="get" action="westy\.php" class="inline-form">\n    <label for="westy-search">Find a computer or client\n      <input id="westy-search" name="q"/);
  assert.match(westy, /<button type="submit" class="btn-ghost">Search<\/button>/);
  const feedback = read('portal/lib/westy_feedback_render.php');
  assert.match(feedback, /<button class="btn-ghost" type="submit">Apply filters<\/button>/);
  assert.match(feedback, /placeholder="Any model"/);
  // Platform operations: the hint fits its box
  assert.match(read('portal/public/tenants.php'), /placeholder="None: in-app alerts only"/);
  // Clients: the dot keeps a gap from the words after it
  assert.match(read('portal/public/clients.php'), /<span class="dot dot-lead <\?= \$online > 0 \? 'dot-on' : 'dot-off' \?>"/);
  assert.match(rule(APP_CSS, '.dot-lead'), /margin-right:6px/);
  // Add a computer on a phone: the help control is a button, not a bare strip
  const setup = read('portal/public/assets/css/setup.css');
  assert.doesNotMatch(setup, /\.setup-helper summary \{ padding: \.3rem 0; border: 0;/);
  // Team: a username that is the sign-in email is not printed a second time
  assert.match(read('portal/public/users.php'), /!\(\$hasEmail && strcasecmp\(\(string\)\$u\['username'\], \(string\)\(\$u\['email'\] \?\? ''\)\) === 0\)/);

});

// ── Buttons stay on one line (measured in the screens gallery) ───────────────────────────────────
// The source rules above keep a button from breaking inside a word. Whether a button really is one
// line can only be measured in a browser: the screens gallery reads it for every screenshot, and
// portal/tests/screens_gallery_button_check.mjs fails its job for the screens below at 1440, 1280
// and 390 wide. These tests pin that wiring and the check's own logic.

test('the gallery measures button lines, and the listed screens are checked at three widths', async () => {
  const { pathToFileURL } = require('node:url');
  const check = await import(pathToFileURL(path.join(REPO_ROOT, 'portal', 'tests', 'screens_gallery_button_check.mjs')).href);
  for (const screen of ['tenants.php', 'users.php', 'policies.php', 'clients.php']) {
    assert.ok(check.ONE_LINE_BUTTON_SCREENS.includes(screen), `${screen} is on the list`);
  }
  const gallery = read('portal/tests/screens_gallery.mjs');
  assert.ok(gallery.includes('entry.wrapped_buttons = await page.evaluate(scanWrappedButtons);'), 'read for every screenshot (1440 and 390)');
  assert.ok(gallery.includes("await page.setViewportSize({ width: 1280, height: view.height });"), 'and once more at 1280');
  assert.ok(gallery.includes('entry.wrapped_buttons_at_1280 = await page.evaluate(scanWrappedButtons);'));
  const workflow = read('.github/workflows/browser.yml');
  assert.ok(workflow.includes('node portal/tests/screens_gallery_button_check.mjs "${RUNNER_TEMP:?}/screens-gallery/manifest.json"'), 'the workflow runs the check');

  // the check itself, on made-up manifests
  const shot = (over) => ({ screen: 'tenants.php', role: 'admin', state: 'default', viewport: '1440x900', theme: 'light', ok: true,
    wrapped_buttons: { buttons: 6, wrapped: [] }, wrapped_buttons_at_1280: { buttons: 6, wrapped: [] }, ...over });
  const phone = shot({ viewport: '390x844', wrapped_buttons_at_1280: undefined });
  assert.deepStrictEqual(check.buttonProblems({ shots: [shot({}), phone] }, ['tenants.php']), [], 'one line everywhere: no problem');

  const squeezed = { buttons: 6, wrapped: [{ label: 'Rename', lines: 6, size: '34x108' }] };
  const at1440 = check.buttonProblems({ shots: [shot({ wrapped_buttons: squeezed }), phone] }, ['tenants.php']);
  assert.strictEqual(at1440.length, 1);
  assert.ok(at1440[0].includes('1440 wide') && at1440[0].includes('"Rename" takes 6 lines (34x108)'), at1440[0]);

  const at1280 = check.buttonProblems({ shots: [shot({ wrapped_buttons_at_1280: squeezed }), phone] }, ['tenants.php']);
  assert.ok(at1280.length === 1 && at1280[0].includes('1280 wide'), 'the 1280 reading is checked too');

  const at390 = check.buttonProblems({ shots: [shot({}), { ...phone, wrapped_buttons: squeezed }] }, ['tenants.php']);
  assert.ok(at390.length === 1 && at390[0].includes('390 wide'), 'and the phone reading');

  // a check that silently skips its subject proves nothing
  assert.ok(check.buttonProblems({ shots: [] }, ['tenants.php'])[0].includes('no screenshot'));
  assert.ok(check.buttonProblems({ shots: [shot({ wrapped_buttons: undefined })] }, ['tenants.php']).some((p) => p.includes('no button reading')));
  assert.ok(check.buttonProblems({ shots: [phone] }, ['tenants.php']).some((p) => p.includes('no reading at 1280 wide')));
  // a screen a technician is refused, or one that failed to render, is not counted as checked
  assert.ok(check.buttonProblems({ shots: [shot({ tech_refused: true })] }, ['tenants.php'])[0].includes('no screenshot'));
});

// ── Release fixes from the desktop sweep ─────────────────────────────────────────────────────────

test('the personal page is "My preferences" on the rail, in search, in the menu and as its heading', () => {
  assert.ok(RENDER.includes("mp_nav_link('account.php', 'person', 'My preferences', $mpActive, 'nav-settings')"), 'rail');
  assert.ok(RENDER.includes("['label' => 'My preferences', 'href' => 'account.php', 'keys' => 'settings account password profile milepost']"), 'search, still found by "milepost"');
  const page = read('portal/public/account.php');
  assert.ok(page.includes("layout_header('My preferences', $user);"), 'tab title');
  assert.ok(page.includes('<div class="page-head"><h1>My preferences</h1></div>'), 'heading');
  for (const file of ['portal/lib/render.php', 'portal/public/account.php', 'portal/public/msp_settings.php', 'portal/public/westy_diag.php', 'portal/public/westy_settings.php']) {
    assert.ok(!read(file).includes('My Milepost preferences'), `${file} no longer uses the old, longer name`);
  }
});

test('Team: no email broken under a name, and the row of actions has room for all three buttons', () => {
  const users = read('portal/public/users.php');
  assert.ok(users.includes("!($hasEmail && strcasecmp((string)$u['username'], (string)($u['email'] ?? '')) === 0)"), 'a username that is the sign-in email is not printed again');
  assert.ok(users.includes('<table class="grid users-grid" data-phone="stack">'));
  assert.match(rule(APP_CSS, '.users-grid th,.users-grid td'), /padding-left:12px;padding-right:12px/);
  assert.match(rule(APP_CSS, '.users-grid .users-actions .btn-sm'), /padding-left:8px;padding-right:8px/);
  assert.match(rule(APP_CSS, '.users-person .tag'), /display:block;width:max-content/, 'the "you" tag does not widen the Person column');
});

test('Platform operations: the hint in the alert-email box fits the box', () => {
  const page = read('portal/public/tenants.php');
  assert.ok(page.includes('placeholder="None: in-app alerts only"'));
  assert.ok(!page.includes('in-app only until addresses are stored'));
});

// ── Release fixes from the phone and dark sweeps ─────────────────────────────────────────────────

test('the scroll hint sits above the table, and the fade covers only the column that is cut', () => {
  assert.ok(APPJS.includes("box.insertAdjacentElement('beforebegin', hint);"), 'above: a long table\'s foot can be far below its first row');
  assert.ok(!APPJS.includes("box.insertAdjacentElement('afterend', hint);"));
  assert.ok(APPJS.includes('var hint = box.previousElementSibling;'));
  // the fade's width is measured, never a fixed strip over text that is whole
  assert.ok(APPJS.includes('if (cellBox.left < edge - 1 && cellBox.right > edge + 1) { fade = Math.min(44, Math.max(0, edge - cellBox.left)); break; }'));
  assert.ok(APPJS.includes("box.style.setProperty('--mp-fade', Math.round(fade) + 'px');"));
  const { inside } = phoneTableBlock();
  assert.ok(inside.includes('mask-image:linear-gradient(to right,#000 calc(100% - var(--mp-fade,0px)),transparent)'));
  assert.ok(!inside.includes('calc(100% - 44px)'), 'no fixed 44px fade');
  assert.ok(inside.includes('.mp-scroll-hint{display:block;margin:0 2px 6px;'), 'the gap is under the hint now');
});

test('a stacked value too wide for half a card takes the full width, and a tag never leaves the card', () => {
  assert.ok(APPJS.includes("if (cell.scrollWidth > cell.clientWidth + 1) cell.setAttribute('data-wide', '');"));
  assert.ok(APPJS.includes('if (mpPhone.matches) mpStackFit();'), 'measured while the table is drawn as cards');
  const { inside } = phoneTableBlock();
  assert.ok(inside.includes('table[data-phone="stack"] .tag{max-width:100%;white-space:normal;overflow-wrap:anywhere;text-align:left}'));
});

test('Audit trail keeps "(UTC)" on its time, and Enrollment keys labels the state "Status"', () => {
  assert.ok(read('portal/public/audit_trail.php').includes('<td class="muted small" data-label="When (UTC)"><?= e($ev[\'ts\']) ?></td>'));
  const keys = read('portal/public/enroll-keys.php');
  assert.ok(keys.includes('<th>Key</th><th>Status</th><th>Created</th>'));
  assert.ok(!keys.includes('<th>Active</th>'), 'a disabled key no longer reads "Active: disabled"');
});

test('page head: title, then the line under it, then the controls', () => {
  assert.ok(APPJS.includes("if (line && !line.classList.contains('page-sub')) line = null;"), 'a summary written after the head is moved in under the title');
  assert.ok(APPJS.includes("copy.classList.add('page-head-copy');"), 'the block a page wrote itself gets the same rule');
  assert.ok(APPJS.includes('if (line) copy.appendChild(line);'));
  assert.ok(rule(APP_CSS, '.page-head-copy').includes('flex:1 1 0%;min-width:min(420px,100%)'), 'a basis of 0: in a stacked head a length would become a height');
  // the head stays in line with the cards under it: no negative margin into the helper's clear space
  assert.ok(!SHELL_CSS.includes('main.container > .page-head'), 'the head is not widened past the page content');
});

test('on a phone the Westy helper slides aside while it would rest on a control', () => {
  assert.ok(APPJS.includes("var westyControl = 'a[href],button,input,select,textarea,summary,label,[role=\"button\"]';"));
  assert.ok(APPJS.includes("westyRoot.classList.toggle('mp-aside', covers);"));
  assert.ok(APPJS.includes("var open = !bubble || bubble.getAttribute('aria-expanded') === 'true';"), 'never while its panel is open');
  assert.ok(APPJS.includes('if (westyPhone.matches && !open && box.width > 0) {'), 'phones only');
  assert.ok(APPJS.includes("window.addEventListener('scroll', westyLater, { passive: true });"));
  const { inside } = phoneTableBlock();
  assert.ok(inside.includes('#westy-root.mp-aside #westy-bubble{transform:translateX(var(--mp-westy-aside,0px)) scale(.26);'), 'the rule lives inside the phone breakpoint');
  assert.ok(APPJS.includes('var slide = toRight ? window.innerWidth - box.right : -box.left;'), 'to the screen edge, never past it');
});

test('the first-run setup form shows a made-up name', () => {
  const setup = read('portal/public/setup.php');
  assert.ok(setup.includes('placeholder="Avery Quinn"'));
  assert.ok(!/placeholder="Frank/.test(setup));
});
