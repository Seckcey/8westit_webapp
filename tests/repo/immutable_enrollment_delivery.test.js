'use strict';

/**
 * IMMUTABLE ENROLLMENT DELIVERY GUARD — Phase 1D (test-only).
 *
 * Enforces the Phase 1D invariants on every run: the immutable path never byte-patches an MSI, never
 * leaks the raw enrollment key into URLs / HTML / JS / the generated CMD / audit details, only accepts
 * the install ticket from the Authorization header, resolves artifacts through release-pinned evidence
 * with size/SHA verification, and keeps production in legacy mode by default. Modular media preserves
 * these trust boundaries while allowing the explicitly approved Agent and MSI packaging changes.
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
    for (const bad of ['$_POST', '$_REQUEST', '$_COOKIE']) {
      assert.ok(!s.includes(bad), `${ep} must not read the ticket from ${bad}`);
    }
    const selectors = [...s.matchAll(/\$_GET\['([^']+)'\]/g)].map(m => m[1]);
    assert.ok(selectors.every(k => (ep === MANIFEST_EP ? ['packages'] : ['catalog', 'module']).includes(k)),
      `${ep} may read only noncredential package selectors`);
  }
  assert.match(read(MANIFEST_EP), /mp_wp_require\(\$_GET === \[\] \|\| \$_GET === \['packages' => '1'\]\)/,
    'manifest query accepts only the exact capability flag or an old bootstrap with no query');
  const packages = read('portal/lib/windows_package.php');
  assert.match(packages, /id_keys_exact\(\$query, \['catalog', 'layout', 'variant', 'module'\]\)/,
    'artifact query is a closed noncredential tuple');
  assert.match(packages, /\$query\['catalog'\].*\$p\['catalog_sha256'\]/,
    'the tuple is bound to the server-selected catalog');
  assert.match(packages, /in_array\(\$query\['module'\], array_merge\(\['core'\], array_column\(\$p\['payloads'\], 'module'\)\), true\)/,
    'only modules in the authorized variant may be selected');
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

test('the manifest 401 is diagnosable in the server log while staying generic on the wire', () => {
  const s = read(MANIFEST_EP);
  // Field lesson 2026-08-07: twelve call sites shared ONE silent generic 401, so a failed enrollment
  // looked identical whether the ticket was bad or the release evidence on the server had gone stale —
  // and nothing was recorded anywhere. The reason is now logged server-side.
  assert.match(s, /\$fail = static function \(string \$reason\)/, '$fail takes a reason');
  assert.match(s, /error_log\('\[milepost\] installer_manifest refused: ' \. \$reason\)/,
    'the reason goes to the server log');
  // Every rejection must still answer the CLIENT identically — one generic 401 body, no distinction.
  const bodies = [...s.matchAll(/json_out\(\['ok' => false, 'error' => '([^']+)'\], (\d+)\)/g)]
    .map((m) => `${m[2]}:${m[1]}`);
  assert.deepEqual([...new Set(bodies)].sort(), ['401:unauthorized', '405:method not allowed'],
    'the wire responses are unchanged — no failure reason ever reaches the client');
  // Reasons are fixed literals, never the ticket, the key, or request-controlled text.
  const reasons = [...s.matchAll(/\$fail\(([^;]*)\);/g)].map((m) => m[1]);
  assert.ok(reasons.length >= 12, 'every rejection path names a reason');
  for (const r of reasons) {
    assert.ok(!/\$ticket|\$row\b|key_value|\$subkey|\$_SERVER|\$_GET|\$_POST/.test(r),
      `a manifest failure reason must never carry secret or request data: ${r}`);
  }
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

test('immutable delivery consumes the RELEASE evidence record (not the policy-only manifest) and verifies size + SHA-256', () => {
  for (const ep of [MANIFEST_EP, ARTIFACT_EP]) {
    const s = read(ep);
    // Classification via the policy manifest, PLUS the release evidence record as the trust anchor.
    assert.ok(/id_manifest_installer_record/.test(s), `${ep} must classify the filename via the signing manifest`);
    assert.ok(/id_read_artifact_evidence/.test(s), `${ep} must read the RELEASE artifact evidence`);
    assert.ok(/id_evidence_record_for_variant/.test(s), `${ep} must select exactly one evidence record`);
    assert.ok(/id_evidence_matches_actual/.test(s), `${ep} must verify the actual file (filename+size+SHA) against the record`);
  }
  // The manifest response must advertise the RECORD's sha/size, never a runtime self-computed digest.
  const mep = read(MANIFEST_EP);
  assert.ok(/\(string\)\$record\['sha256'\]/.test(mep) && /\(int\)\$record\['sizeBytes'\]/.test(mep),
    'the manifest response must use the evidence record sha/size (not a self-authorizing runtime digest)');
  const flat = mep.replace(/\s+/g, ' ');
  assert.ok(!/id_manifest_response\([^;]*\$meta\['sha256'\][^;]*\)/.test(flat),
    "the manifest response must NOT advertise the runtime-computed \\$meta['sha256'] as the trust anchor");
  // Legacy still streams verbatim; catalog media streams the descriptor whose bytes were verified.
  assert.ok(/readfile\(/.test(read(ARTIFACT_EP)), 'the artifact endpoint must stream verbatim via readfile');
  for (const ep of [ARTIFACT_EP, AGENT_UPDATE]) {
    const s = read(ep);
    assert.match(s, /\$handle = mp_wp_open\(/, 'open and verify the selected pinned artifact');
    assert.match(s, /fpassthru\(\$handle\)/, 'stream that same handle without a pathname reopen');
    assert.ok(s.indexOf('mp_wp_request_matches($_GET') < s.indexOf('$handle = mp_wp_open('), 'authorize the exact selector before opening');
  }
  assert.match(read(ARTIFACT_EP), /id_row_is_valid\(\$fresh, time\(\)\)[\s\S]*mp_cp_enrollment_guard\(db\(\), \$fresh, time\(\)\)/,
    'recheck enrollment validity and customer ownership after hashing large modules');
});

test('the drift monitor accepts only evidence the live manifest would accept', () => {
  const lib = read(LIB);
  const i = lib.indexOf('function id_drift_findings');
  assert.ok(i > 0, 'id_drift_findings() must exist');
  const body = lib.slice(i, lib.indexOf('\n}', i));
  assert.match(body, /id_validate_artifact_evidence\s*\(/,
    'the drift monitor must reuse the live manifest envelope validator');
  assert.match(body, /id_validate_evidence_record\s*\(/,
    'the drift monitor must reuse the live manifest record validator so type-invalid or signature-less evidence cannot look healthy');
  const cron = read('portal/cron/installer_drift_check.php');
  assert.match(cron, /id_signing_policy_findings\(\$evidence, \$cfg\)/,
    'production drift monitoring must check the actual delivery signing policy as well as artifact hashes');
});

test('the CMD renderer is NON-cumulative (independent chunks, exit-code propagation)', () => {
  const lib = read(LIB);
  const i = lib.indexOf('function id_render_bootstrap_cmd');
  const fn = lib.slice(i);
  assert.ok(i > 0 && fn.length > 0, 'id_render_bootstrap_cmd must exist');
  assert.ok(!/MP_B64\s*=\s*%MP_B64%/.test(fn), 'the renderer must NOT self-append %MP_B64% (cumulative expansion overflows the CMD limit)');
  assert.match(fn, /\$records\[\] = '::MP_SCRIPT_B64:' \. \$c/,
    'the renderer must emit independent bounded inert base64 records');
  assert.match(fn, /\$payloadSha256 = hash\('sha256', \$payload\)/,
    'the renderer must pin the exact inert payload before emitting the first line');
  assert.match(fn, /call "%%__APPDIR__%%WindowsPowerShell\\v1\.0\\powershell\.exe"[\s\S]*call exit \/b %%ERRORLEVEL%%/,
    'the only executable line must use trusted inbox PowerShell and propagate its exact exit code');
  const outerStart = lib.indexOf("MP_OUTER_POWERSHELL'");
  const outer = lib.slice(outerStart, lib.indexOf('MP_OUTER_POWERSHELL;', outerStart));
  assert.ok(outer.indexOf('Equals($payloadActual,$payloadExpect') > 0
    && outer.indexOf('Equals($payloadActual,$payloadExpect') < outer.indexOf('Start-Process -FilePath $trustedPs'),
  'the renderer-pinned payload digest must be verified before UAC starts any child');
  assert.match(lib, /\$payloadText=\[Text\.Encoding\]::UTF8\.GetString\(\$bytes,\$payloadOffset,\$payloadLength\)[\s\S]*ScriptBlock\]::Create\(\$scriptText\)/,
    'the elevated helper must decode and execute only the doubly verified in-memory payload bytes');
  assert.doesNotMatch(fn, /MP_B64F|MP_PS1|%TEMP%|mkdir|rmdir|del \/|\.ps1"/,
    'the renderer must not stage an executable bootstrap in user-writable storage');
  assert.ok(/id_portal_url_is_cmd_safe/.test(lib), 'the portal URL must be validated CMD-safe rather than raw-interpolated');
});

test('required Authenticode policy is complete or refused (portal + bootstrap), with strict types', () => {
  const lib = read(LIB);
  const mr = lib.slice(lib.indexOf('function id_manifest_response'));
  const body = mr.slice(0, mr.indexOf("\n}"));
  assert.ok(/require_authenticode/.test(body) && /expected_publisher/.test(body) && /allowed_thumbprints/.test(body) && /return null/.test(body),
    'id_manifest_response must refuse required-Authenticode with an incomplete policy');
  const boot = read(BOOT);
  assert.ok(/\$ac\.required -isnot \[bool\]/.test(boot), 'the bootstrap must reject a non-bool required flag (no "false" string truthiness)');
  assert.ok(/\$valid\.Count -lt 1/.test(boot), 'the bootstrap must require >=1 valid thumbprint when Authenticode is required');
});

test('bootstrap URLs are bound to the ORIGINAL trusted portal base', () => {
  const boot = read(BOOT);
  const tm = boot.slice(boot.indexOf('function Test-MpManifest'));
  const body = tm.slice(0, tm.indexOf("\n}"));
  assert.ok(/portal_url\)? -ne \$trustedBase/.test(body), 'portal_url must equal the CMD-supplied trusted base');
  assert.ok(/artifact_url\)? -ne \$expectedArtifactUrl/.test(body) && /\$expectedArtifactUrl = \$trustedBase \+ '\/installer_artifact\.php'/.test(body),
    'legacy artifact URL remains the exact endpoint, with only a validated modular URL replacement');
  assert.ok(/UserInfo\)? -ne ''/.test(body) && /Query\)? -ne ''/.test(body) && /Fragment\)? -ne ''/.test(body),
    'the artifact URL must reject userinfo/fragment and unapproved legacy queries');
  assert.match(body, /Test-MpPackageManifest -Manifest \$Manifest -PortalBaseUrl \$trustedBase/);
  assert.match(boot, /\$a\.url -cne \(Get-MpPackageUrl -Base \$PortalBaseUrl -Package \$p -Module \$name\)/,
    'every cabinet URL must exactly match the trusted origin, catalog, layout, variant and known module');
});

test('immutable mode fails closed on a weak app_secret, and enforces the exclusive expiry + nonce length', () => {
  const lib = read(LIB);
  assert.ok(/function id_app_secret_ok/.test(lib), 'a weak-secret gate must exist');
  for (const ep of [MANIFEST_EP, ARTIFACT_EP, DL]) {
    assert.ok(/id_app_secret_ok/.test(read(ep)), `${ep} must fail closed on a weak app_secret`);
  }
  assert.ok(/\$now >= \$d\['exp'\]/.test(lib), 'ticket expiry must be an EXCLUSIVE boundary');
  assert.ok(/strlen\(\$nb\) !== ID_NONCE_BYTES/.test(lib), 'the decoded nonce length must be validated exactly');
});

test('documentation states the policy manifest is NOT the artifact evidence (corrected claim)', () => {
  const doc = read(DOC);
  assert.ok(/policy\/classification only/i.test(doc), 'the Phase 1D doc must state the signing manifest is policy/classification only');
  assert.ok(/release artifact evidence record/i.test(doc), 'the doc must name the release artifact evidence record as the trust anchor');
  // No active doc may still claim the signing manifest itself supplies the artifact SHA/size evidence.
  for (const d of [DOC, 'agent/signing/README.md', 'docs/PHASE_1C_AUTHENTICODE_READINESS.md', 'docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md']) {
    const s = read(d);
    assert.ok(!/signing manifest (is|as) (the )?authoritative artifact evidence/i.test(s),
      `${d} must not claim the signing manifest is the authoritative artifact evidence`);
  }
});

/* ── 7. No enrollment migration or table-structure change ───────────────────────────────────── */

test('immutable delivery changes require no enrollment migration', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot compute the change set'); return; }
  // Retain the migration boundary. The old Phase 1D Agent/Product freeze was historical scope,
  // and cannot prohibit the approved modular updater and MSI media changes in this release.
  if (!changed.includes(PHP_TEST)) { t.skip('not the Phase 1D change set'); return; }
  const forbidden = changed.filter((f) => /^portal\/db\/migrations\//.test(f));
  assert.deepEqual(forbidden, [], 'immutable delivery must not modify migrations: ' + forbidden.join(', '));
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

/* ── 8. Authenticated updates preserve immutable bytes and current release authority ─────────── */

test('agent_update.php preserves the legacy path and verifies catalog descriptors before streaming', () => {
  const s = read(AGENT_UPDATE);
  assert.ok(/readfile\(\$tpl\)/.test(s), 'agent_update.php must still stream the template verbatim (readfile)');
  assert.ok(/require_agent\(\)/.test(s), 'agent_update.php must still require agent auth');
  assert.ok(!/substr_replace/.test(s), 'agent_update.php must not byte-patch');
  assert.match(s, /\$fresh = agent_update_resolve_current\(db\(\), \$agent\)/,
    'recheck current customer, target, variant, holds and busy work after hashing');
  assert.match(s, /\$fresh !== null && \$fresh === \$directive/,
    'an earlier heartbeat or artifact selector cannot retain revoked update authority');
  assert.match(s, /isset\(\$_GET\['catalog'\]\).*isset\(\$_GET\['module'\]\).*isset\(\$_GET\['layout'\]\)/,
    'stale package selectors cannot fall through to the legacy artifact');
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
