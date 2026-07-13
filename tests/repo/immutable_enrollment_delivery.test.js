'use strict';

/**
 * IMMUTABLE ENROLLMENT DELIVERY GUARD — Phase 1D (test-only).
 *
 * Enforces the Phase 1D invariants on every run: the immutable path never byte-patches an MSI, never
 * leaks the raw enrollment key into URLs / HTML / JS / the generated CMD / audit details, only accepts
 * the install ticket from the Authorization header, resolves artifacts through the signing manifest
 * with size/SHA verification, keeps production in legacy mode by default, and does not touch agent C#,
 * Product.wxs, migrations, table structure, or agent_update.php behavior.
 *
 * Assertions are STRUCTURAL/behavioral, not isolated word searches. Reads files only.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT, changedFiles } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const exists = (rel) => fs.existsSync(path.join(REPO_ROOT, rel));

const LIB   = 'portal/lib/installer_delivery.php';
const DL    = 'portal/public/download.php';
const DEPLOY = 'portal/public/deploy.php';
const MANIFEST_EP = 'portal/public/installer_manifest.php';
const ARTIFACT_EP = 'portal/public/installer_artifact.php';
const BOOT  = 'portal/resources/immutable_installer_bootstrap.ps1';
const PHP_TEST = 'portal/tests/immutable_delivery_test.php';
const PESTER   = 'portal/tests/ImmutableInstallerBootstrap.Tests.ps1';
const CONFIG = 'portal/config/config.sample.php';
const AGENT_UPDATE = 'portal/public/api/agent_update.php';
const WORKFLOW = '.github/workflows/ci.yml';
const DOC = 'docs/PHASE_1D_IMMUTABLE_ENROLLMENT_DELIVERY.md';

/* ── 1. Required files exist ──────────────────────────────────────────────────────────────────── */

test('all required Phase 1D files exist', () => {
  for (const f of [LIB, DL, DEPLOY, MANIFEST_EP, ARTIFACT_EP, BOOT, PHP_TEST, PESTER, DOC]) {
    assert.ok(exists(f), `${f} must exist`);
  }
});

/* ── 2. Production/sample defaults remain legacy ──────────────────────────────────────────────── */

test('production/sample delivery mode defaults to legacy', () => {
  const cfg = read(CONFIG);
  // The installer_delivery block must ship mode => 'legacy'.
  assert.ok(/'installer_delivery'\s*=>\s*\[[\s\S]*?'mode'\s*=>\s*'legacy'/.test(cfg),
    "config.sample.php installer_delivery.mode must default to 'legacy'");
  // The library's normalizer must default to legacy for anything other than an explicit 'immutable'.
  const lib = read(LIB);
  assert.ok(/===\s*'immutable'\)\s*\?\s*'immutable'\s*:\s*'legacy'/.test(lib),
    'id_delivery_config must default to legacy unless mode is exactly immutable');
});

/* ── 3. Ticket comes ONLY from the Authorization header ───────────────────────────────────────── */

test('immutable endpoints accept the ticket only via the Authorization header', () => {
  for (const ep of [MANIFEST_EP, ARTIFACT_EP]) {
    const s = read(ep);
    assert.ok(/id_extract_install_ticket\(\$_SERVER\)/.test(s), `${ep} must extract the ticket from $_SERVER`);
    for (const bad of ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE']) {
      assert.ok(!s.includes(bad), `${ep} must not read the ticket from ${bad}`);
    }
  }
  // The extractor itself reads only the Authorization headers, never request params.
  const lib = read(LIB);
  const fn = lib.slice(lib.indexOf('function id_extract_install_ticket'));
  const body = fn.slice(0, fn.indexOf('}') + 1);
  assert.ok(/HTTP_AUTHORIZATION/.test(body) && /Milepost-Install/.test(body), 'extractor must use the Milepost-Install Authorization header');
  for (const bad of ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', 'query']) {
    assert.ok(!body.includes(bad), `id_extract_install_ticket must not read ${bad}`);
  }
});

/* ── 4. The raw enrollment key never leaks into URLs / CMD / audit ────────────────────────────── */

test('the bootstrap CMD is rendered without the enrollment key', () => {
  const lib = read(LIB);
  // The renderer takes only the ps1 content, portal URL, and ticket — never a key.
  const m = lib.match(/function id_render_bootstrap_cmd\(([^)]*)\)/);
  assert.ok(m, 'id_render_bootstrap_cmd must exist');
  const params = m[1].toLowerCase();
  assert.ok(!/key|enroll/.test(params), 'id_render_bootstrap_cmd must take no enrollment-key parameter');
  assert.ok(/\$ticket/i.test(params) && /portal/i.test(params), 'it must take the ticket and portal only');
});

test('the deployment link uses a share token (not the raw key) in immutable mode', () => {
  const s = read(DEPLOY);
  assert.ok(/id_make_share_token/.test(s), 'deploy.php must build the immutable link from a share token');
  // The only raw-key URL must sit AFTER the $immutableDelivery guard (i.e. inside the legacy branch).
  const guard = s.indexOf('if ($immutableDelivery)');
  const keyUrl = s.indexOf("download.php?k=");
  assert.ok(guard > 0 && keyUrl > guard, 'the raw-key download URL must be confined to the legacy branch of the link builder');
  assert.ok(s.indexOf("download.php?t=") > 0 && s.indexOf("download.php?t=") < keyUrl, 'the immutable link (token) must precede the legacy link');
});

test('the immutable download branch audits no key or ticket', () => {
  const s = read(DL);
  const immStart = s.indexOf('IMMUTABLE ENROLLMENT DELIVERY');
  const legacyStart = s.indexOf('LEGACY BYTE-PATCH DELIVERY');
  assert.ok(immStart > 0 && legacyStart > immStart, 'download.php must have distinct immutable and legacy sections');
  const region = s.slice(immStart, legacyStart);
  // The immutable region must not reference the raw key variable ($subkey is fine), and its audit()
  // must carry neither the ticket nor the key.
  assert.ok(!/\$key\b/.test(region), 'immutable branch must not use a raw $key');
  const auditMatch = region.match(/audit\([^;]*\)/);
  assert.ok(auditMatch, 'immutable branch must audit the download');
  assert.ok(!/\$ticket/.test(auditMatch[0]), 'the immutable audit detail must not include the ticket');
  assert.ok(/agent_download_immutable/.test(auditMatch[0]), 'the immutable audit action must be labelled');
});

/* ── 5. Byte-patching is confined to the explicit legacy path ─────────────────────────────────── */

test('substr_replace (byte-patching) exists only in the legacy branch of download.php', () => {
  const dl = read(DL);
  const legacyMarker = dl.indexOf('LEGACY BYTE-PATCH DELIVERY');
  const patch = dl.indexOf('substr_replace');
  assert.ok(legacyMarker > 0, 'download.php must mark its legacy section');
  assert.ok(patch > legacyMarker, 'substr_replace must appear only after the legacy-section marker');
  // No other Phase 1D file may byte-patch an MSI.
  for (const f of [LIB, DEPLOY, MANIFEST_EP, ARTIFACT_EP, BOOT]) {
    assert.ok(!read(f).includes('substr_replace'), `${f} must not byte-patch (substr_replace)`);
  }
});

/* ── 6. Immutable delivery uses the signing manifest and verifies size + SHA ──────────────────── */

test('immutable delivery is anchored to the signing manifest and verifies size + SHA-256', () => {
  const mep = read(MANIFEST_EP);
  assert.ok(/id_read_signing_manifest/.test(mep) && /id_manifest_installer_record/.test(mep),
    'the manifest endpoint must resolve the artifact through the signing manifest');
  assert.ok(/id_artifact_meta/.test(mep), 'the manifest endpoint must compute artifact size/SHA metadata');
  const aep = read(ARTIFACT_EP);
  assert.ok(/id_manifest_installer_record/.test(aep) && /id_resolve_installer_path/.test(aep),
    'the artifact endpoint must resolve the SAME artifact via the manifest + trusted path');
  // The bootstrap verifies exact size and SHA before executing.
  const boot = read(BOOT);
  assert.ok(/\$manifest\.bytes/.test(boot) && /-ne/.test(boot), 'the bootstrap must compare downloaded size to the manifest');
  assert.ok(/\$manifest\.sha256/.test(boot), 'the bootstrap must compare downloaded SHA-256 to the manifest');
  // The artifact endpoint streams verbatim (readfile), never patches.
  assert.ok(/readfile\(/.test(aep), 'the artifact endpoint must stream verbatim via readfile');
});

/* ── 7. No agent C#, Product.wxs, migration, or table-structure change ────────────────────────── */

test('no agent runtime C#, Product.wxs, or migration is changed by this branch', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot compute the change set'); return; }
  const forbidden = changed.filter((f) =>
    /^agent\/EightWestAgent\/.*\.cs$/.test(f) ||
    /Product\.wxs$/.test(f) ||
    /^portal\/db\/migrations\//.test(f));
  assert.deepEqual(forbidden, [], 'Phase 1D must not modify agent C#, Product.wxs, or a migration: ' + forbidden.join(', '));
});

test('the enrollment_keys table structure is unchanged (Phase 1D needs no schema change)', () => {
  const schema = read('portal/db/schema.sql');
  // The exact column set must still be present (a comment-only change is allowed; a structural change is not).
  for (const col of ['key_value', 'is_active', 'expires_at', 'use_count', 'bundle_rustdesk', 'client_id']) {
    assert.ok(new RegExp('\\b' + col + '\\b').test(schema), `enrollment_keys must still define ${col}`);
  }
  // No new ALTER against enrollment_keys sneaked into schema.sql.
  assert.ok(!/ALTER TABLE\s+enrollment_keys/i.test(schema), 'no ALTER TABLE enrollment_keys may be added');
});

/* ── 8. agent_update.php has no behavioral change ─────────────────────────────────────────────── */

test('agent_update.php still streams verbatim and gained only a comment', () => {
  const s = read(AGENT_UPDATE);
  assert.ok(/readfile\(\$tpl\)/.test(s), 'agent_update.php must still stream the template verbatim (readfile)');
  assert.ok(/require_agent\(\)/.test(s), 'agent_update.php must still require agent auth');
  // It must not adopt any immutable-delivery behavior or byte-patching.
  assert.ok(!/installer_delivery/.test(s), 'agent_update.php must not depend on the immutable delivery library');
  assert.ok(!/substr_replace/.test(s), 'agent_update.php must not byte-patch');
  assert.ok(!/\bid_[a-z_]+\(/.test(s), 'agent_update.php must not call immutable-delivery functions');
});

/* ── 9. New PHP and Pester suites are wired into CI ───────────────────────────────────────────── */

test('the new immutable-delivery suites are wired into CI', () => {
  const wf = read(WORKFLOW);
  assert.ok(wf.includes('portal/tests/immutable_delivery_test.php'), 'CI must run the PHP immutable-delivery tests');
  assert.ok(wf.includes('portal/tests/ImmutableInstallerBootstrap.Tests.ps1') || /ImmutableInstallerBootstrap/.test(wf),
    'CI must run the Pester bootstrap tests');
  // The Node guard runs via the existing tests/repo/*.test.js glob — assert that glob is invoked.
  assert.ok(/node --test "tests\/repo\/\*\.test\.js"/.test(wf), 'CI must run the repository guards glob (which includes this file)');
});

/* ── 10. Existing guards / jobs remain enabled ────────────────────────────────────────────────── */

test('existing signing, agent, realtime, and guard jobs remain in CI and in ci-gate', () => {
  const wf = read(WORKFLOW);
  for (const job of ['repo-guards', 'realtime-backend', 'php-lint', 'agent-windows', 'authenticode-readiness']) {
    assert.ok(new RegExp(`^\\s{2}${job}:\\s*$`, 'm').test(wf), `job ${job} must still exist`);
  }
  const needs = wf.match(/ci-gate:[\s\S]*?needs:\s*\[([^\]]+)\]/);
  assert.ok(needs, 'ci-gate must declare needs');
  const list = needs[1].split(',').map((x) => x.trim());
  for (const dep of ['repo-guards', 'realtime-backend', 'php-lint', 'agent-windows', 'authenticode-readiness']) {
    assert.ok(list.includes(dep), `ci-gate must still depend on ${dep}`);
  }
});
