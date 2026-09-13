'use strict';
/**
 * w365 vendoring guard — the shared 8 West IT 365 suite chrome under portal/public/assets/w365/ must
 * be EXACTLY the pinned release of Seckcey/8_west_suite_ui. It fails when the vendored copy is
 * edited in place, half-synced, carries a stray file, or is not the release this app has pinned.
 *
 * Bumping to a new release is: run tools/w365/sync-suite-ui.sh --tag vX.Y.Z --dest
 * portal/public/assets/w365, update the two pins below from the script's output, bump
 * MP_ASSET_VER, commit together. Never hand-edit a file under assets/w365/.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { REPO_ROOT } = require('./_helpers');

const VENDORED_DIR = path.join(REPO_ROOT, 'portal', 'public', 'assets', 'w365');
const PINNED_VERSION = '0.2.0';
const PINNED_MANIFEST_SHA256 = 'f70a308b0646ac03e4e6e6d6cc55e79bde98d591536d43c5b56277e657760e17';

// Text files are hashed with LF line endings: the manifest was built from LF files, and a Windows
// checkout with core.autocrlf rewrites them as CRLF. Binary files (png, woff2) are hashed as-is.
const TEXT = /\.(css|js|json|mjs|svg|txt|md)$/i;
const sha256 = (buf, file = '') => crypto.createHash('sha256')
  .update(TEXT.test(file) ? Buffer.from(buf.toString('utf8').replace(/\r\n/g, '\n'), 'utf8') : buf).digest('hex');
const walk = (dir) => fs.readdirSync(dir, { withFileTypes: true })
  .flatMap((e) => (e.isDirectory() ? walk(path.join(dir, e.name)) : [path.join(dir, e.name)]));
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

test('the vendored w365 package is exactly the pinned release', () => {
  const manifestPath = path.join(VENDORED_DIR, 'w365-manifest.json');
  assert.ok(fs.existsSync(manifestPath), `missing ${manifestPath}: run tools/w365/sync-suite-ui.sh`);
  const raw = fs.readFileSync(manifestPath);
  assert.strictEqual(sha256(raw, manifestPath), PINNED_MANIFEST_SHA256,
    'the vendored manifest is not the pinned release (update the pin only via the sync script)');
  const manifest = JSON.parse(raw.toString('utf8'));
  assert.strictEqual(manifest.name, 'w365');
  assert.strictEqual(manifest.version, PINNED_VERSION, 'the vendored version is not the pinned version');

  const listed = new Set(Object.keys(manifest.files));
  const present = walk(VENDORED_DIR)
    .map((f) => path.relative(VENDORED_DIR, f).split(path.sep).join('/'))
    .filter((f) => f !== 'w365-manifest.json');
  const stray = present.filter((f) => !listed.has(f));
  assert.deepStrictEqual(stray, [], `files under assets/w365 that the release does not contain: ${stray.join(', ')}`);
  for (const [file, meta] of Object.entries(manifest.files)) {
    const full = path.join(VENDORED_DIR, file);
    assert.ok(fs.existsSync(full), `missing vendored file: ${file}`);
    assert.strictEqual(sha256(fs.readFileSync(full), file), meta.sha256, `vendored file edited in place or corrupt: ${file}`);
  }
});

test('the layout loads the package from this origin, before the app stylesheet, with the cache-buster', () => {
  const render = readN('portal/lib/render.php');
  const css = render.indexOf('assets/w365/w365.css?v=<?= MP_ASSET_VER ?>');
  const app = render.indexOf('assets/css/app.css?v=<?= MP_ASSET_VER ?>');
  assert.ok(css > 0 && app > css, 'w365.css, then app.css — the app overrides the package, never the reverse');
  assert.match(render, /assets\/w365\/w365-launcher\.js\?v=<\?= MP_ASSET_VER \?>" defer/, 'the shared launcher is loaded (deferred) with the cache-buster');
  assert.doesNotMatch(render, /https?:\/\/[^"']*w365/, 'the package is never hot-loaded from another origin');
});

test('the app drawer and the account menu sit together at the right end of the page header', () => {
  const render = readN('portal/lib/render.php');
  const bar = render.slice(render.indexOf('<div class="workspace-bar">'), render.indexOf('<main class="container"'));
  assert.ok(bar.length > 0, 'the workspace bar is the page header row');
  const add = bar.indexOf('workspace-add');
  const cluster = bar.indexOf('<div class="w365-cluster">');
  const drawer = bar.indexOf('mp_app_drawer();');
  const account = bar.indexOf('mp_account_menu($u, !$sensitiveResponse);');
  assert.ok(add > 0 && cluster > add && drawer > cluster && account > drawer,
    "order at the right end of the header: the app's own control, then the squares, then the account menu");
  const sidebar = render.slice(render.indexOf('<nav class="topnav"'), render.indexOf('</nav>', render.indexOf('<nav class="topnav"')));
  assert.doesNotMatch(sidebar, /nav-signout|class="who"|logout\.php/, 'the sidebar no longer carries identity or sign-out; the account menu does');
  assert.match(render, /function mp_account_menu\(array \$u[^)]*\)[\s\S]*href="logout\.php">Sign out</, 'the account menu carries Sign out');
  assert.match(render, /Suite settings/, 'the account menu links suite settings when a suite session exists');
});

test('the account menu shows the 8 West ID identity and may load its picture only from id.8westit.com', () => {
  const render = readN('portal/lib/render.php');
  const auth = readN('portal/lib/auth.php');
  const bootstrap = readN('portal/lib/bootstrap.php');
  assert.match(auth, /\$_SESSION\['suite_name'\] = trim\(\(string\)\(\$claims\['name'\] \?\? ''\)\);/, 'the ID name claim is captured from the verified token');
  assert.match(auth, /\$_SESSION\['suite_email'\] = trim\(\(string\)\(\$claims\['email'\] \?\? ''\)\);/, 'the ID email claim is captured from the verified token');
  assert.match(render, /str_starts_with\(\$avatar, 'https:\/\/id\.8westit\.com\/'\)/, 'a remote picture is accepted only from the 8 West ID origin');
  const csp = bootstrap.match(/header\("Content-Security-Policy: ([^"]+)"\);/);
  assert.ok(csp, 'the CSP header stays statically inspectable');
  const img = csp[1].split(';').map((p) => p.trim()).find((p) => p.startsWith('img-src'));
  assert.strictEqual(img, "img-src 'self' data: https://id.8westit.com", 'img-src allows exactly self, data: and the 8 West ID origin (for the profile picture)');
  assert.match(render, /mp_account_menu\(\$u, !\$sensitiveResponse\)/, 'sensitive responses render initials instead of a remote picture');
});

test('the cluster takes Milepost colours through the hooks; the vendored files are not edited in place', () => {
  const app = readN('portal/public/assets/css/app.css');
  assert.match(app, /--w365-surface:var\(--surface\)/, 'panel surface follows the theme surface');
  assert.match(app, /--w365-text:var\(--ink\)/, 'panel text follows the theme ink');
  assert.doesNotMatch(app, /\.app-drawer/, 'the old local drawer styles are gone');
  const experience = readN('portal/public/assets/css/experience.css');
  assert.doesNotMatch(experience, /app-drawer|nav-signout|\.who/, 'the old drawer skin and sidebar identity styles are gone');
  const js = readN('portal/public/assets/js/app.js');
  assert.doesNotMatch(js, /data-app-drawer/, 'the local drawer script is gone; the shared launcher wires it');
});
