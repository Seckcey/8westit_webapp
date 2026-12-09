'use strict';
/**
 * 8 West IT 365 app drawer guard (test-only).
 *
 * The drawer is presentation, but it makes one substantive promise: it shows ONLY the suite apps the
 * signed-in person is entitled to, read from the VERIFIED 8 West ID token. The failure this guard
 * exists to prevent is someone "simplifying" it into a fixed list — which would advertise apps the
 * viewer may not be licensed for, on a page that customers' data flows through.
 *
 * It also pins the honest fallback: a local Milepost login (no suite token) gets a sign-in prompt,
 * never a guessed list.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripPhpComments = (src) => src.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, '');

const LIB = readN('portal/lib/suite_apps.php');
const RENDER = readN('portal/lib/render.php');
const AUTH = readN('portal/lib/auth.php');
const CSS = readN('portal/public/assets/w365/w365.css');       // the vendored shared package
const JS = readN('portal/public/assets/w365/w365-launcher.js'); // the vendored shared package

test('the hermetic app-drawer suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/suite_apps_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the app-drawer test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP app-drawer test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /SUITE APP DRAWER TESTS PASSED/, stdout);
});

test('lib/suite_apps.php stays PURE (so the suite can prove it without a token or a DB)', () => {
  const code = stripPhpComments(LIB);
  for (const forbidden of [/\bdb\(\)/, /\bcfg\(/, /require(_once)?\s/, /\$_SESSION/, /\$_GET/, /\$_POST/]) {
    assert.doesNotMatch(code, forbidden,
      `lib/suite_apps.php must not match ${forbidden} — it is pure and takes its inputs as arguments`);
  }
});

test('THE PIN: the drawer is entitlement-driven and can never render a fixed list', () => {
  const code = stripPhpComments(LIB);
  // The claim is filtered against the registry, closed-world.
  assert.match(code, /function suite_apps_entitled\(/, 'the entitlement filter must exist');
  assert.match(code, /array_key_exists\(\$value, \$registry\)/,
    'an entitlement naming a product this registry does not know must be DROPPED, never rendered');
  assert.match(code, /if \(!is_array\(\$claim\)\)\s*\{\s*return \[\];/,
    'a malformed claim must fail closed to no apps');
  // The renderer must go through the filter, not the registry directly.
  const renderCode = stripPhpComments(RENDER);
  assert.match(renderCode, /suite_apps_drawer\(/, 'the topbar must render via suite_apps_drawer()');
  assert.doesNotMatch(renderCode, /foreach \(suite_app_registry\(\)/,
    'the topbar must NEVER iterate the raw registry — that would show every app to everyone');
});

test('no suite session yields the honest prompt, never a guessed list', () => {
  const code = stripPhpComments(LIB);
  assert.match(code, /if \(!\$hasSuiteSession\)\s*\{\s*return \['state' => 'no_suite', 'apps' => \[\]\];/,
    'without a verified suite token the drawer must return no apps at all');
  assert.match(RENDER, /Sign in with 8 West ID/,
    'the local-login state must invite an 8 West ID sign-in rather than inventing apps');
});

test('entitlements come from the VERIFIED token and do not outlive the session', () => {
  assert.match(AUTH, /\$_SESSION\['suite_products'\] = is_array\(\$claims\['8west:products'\] \?\? null\)/,
    'the entitlement list must be taken from the verified claims');
  assert.match(AUTH, /unset\(\$_SESSION\['suite_products'\]\)/,
    'a request with no valid suite token must CLEAR the entitlements — a stale list would keep offering apps');
  assert.match(AUTH, /8west:products[\s\S]{0,400}\$etag =/,
    'the entitlement list must ride the claims etag so a grant or revocation takes effect on the next token');
});

test('the drawer is presentation only — no execution surface, no remote assets', () => {
  const renderCode = stripPhpComments(RENDER);
  const drawerFn = renderCode.slice(renderCode.indexOf('function mp_app_drawer'),
    renderCode.indexOf('function mp_nav_link'));
  assert.ok(drawerFn.length > 200, 'coverage self-test: the drawer function must be found');
  for (const forbidden of [/<form/i, /\$_POST/, /csrf/i, /INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i,
    /DELETE\s+FROM/i, /mp_job_insert\(/, /audit\(/]) {
    assert.doesNotMatch(drawerFn, forbidden,
      `the drawer must not match ${forbidden} — it renders links and nothing else`);
  }
  // Product logos ARE rendered, but must be SAME-ORIGIN. The CSP is img-src 'self', so a
  // cross-origin logo would be blocked outright — and would leak a request to that host on every
  // page load. This replaced a blanket "no <img> at all" pin, which was too blunt: it would have
  // forced letter marks forever. The property that matters is the origin, not the tag.
  const imgSrcs = [...drawerFn.matchAll(/<img[^>]*src="([^"]*)"/gi)].map((m) => m[1]);
  assert.ok(imgSrcs.length > 0, 'the drawer renders product logos');
  for (const src of imgSrcs) {
    assert.doesNotMatch(src, /^https?:|^\/\//i,
      `drawer logo "${src}" must be same-origin — a remote logo is CSP-blocked and leaks a request`);
    assert.match(src, /^assets\/w365\/marks\//,
      `drawer logo "${src}" must come from the vendored package's marks directory on this origin`);
  }
  assert.match(drawerFn, /rel="noopener noreferrer"/, 'cross-origin links must carry noopener noreferrer');
  assert.match(drawerFn, /e\(\$app\['url'\]\)/, 'every rendered value must be escaped');
});

test('the waffle is always available to a signed-in user, and is wired up', () => {
  assert.match(RENDER, /<\?php if \(\$u\): \?>\s*<div class="w365-cluster">\s*<\?php mp_app_drawer\(\); \?>\s*<\?php mp_account_menu\(\$u, !\$sensitiveResponse\); \?>/,
    'the drawer must render for every signed-in user, on every page that uses the shared layout, inside the shared cluster');
  assert.match(CSS, /\.w365-waffle \{/, 'the button must be styled by the shared package');
  assert.match(CSS, /\.w365-drawer, \.w365-menu \{[\s\S]{0,400}background: var\(--w365-surface, /,
    'the panel must take its surface from the --w365-surface hook (mapped to the themed Milepost --surface) so it works in dark mode');
  assert.match(JS, /\[data-w365-drawer-button\]/, 'the open/close behaviour must be wired by the shared launcher');
  assert.match(JS, /aria-expanded/, 'aria-expanded must track the panel state');
});

/**
 * ORPHAN GUARD. Tonight a suite shipped that CI never ran (portal/tests/vuln_test.php) — the file
 * existed, passed locally, and looked covered. A suite nothing executes protects nothing.
 */

// Every consumer serves the actual reviewed release, including future Windows checkouts.
test('w365 matches the locked release manifest and every payload', () => {
  const crypto = require('node:crypto');
  const lock = JSON.parse(fs.readFileSync(path.join(REPO_ROOT, 'tools/w365/w365.lock.json')));
  const base = path.join(REPO_ROOT, 'portal/public/assets/w365');
  const hash = bytes => crypto.createHash('sha256').update(bytes).digest('hex');
  const bytes = fs.readFileSync(path.join(base, 'w365-manifest.json'));
  assert.equal(hash(bytes), lock.manifest_sha256.toLowerCase());
  const manifest = JSON.parse(bytes);
  assert.equal('v' + manifest.version, lock.tag);
  const walk = root => fs.readdirSync(root, { withFileTypes: true }).flatMap(entry => {
    const file = path.join(root, entry.name);
    if (entry.isDirectory()) return walk(file);
    assert.ok(entry.isFile(), file);
    return path.relative(base, file).split(path.sep).join('/');
  });
  assert.deepEqual(walk(base).sort(), [...Object.keys(manifest.files), 'w365-manifest.json'].sort());
  for (const [name, info] of Object.entries(manifest.files)) {
    assert.equal(hash(fs.readFileSync(path.join(base, name))), info.sha256.toLowerCase(), name);
  }
});
