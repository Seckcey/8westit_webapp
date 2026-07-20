'use strict';

/**
 * EC2 PROTECTED-DEPLOYMENT RETARGETING GUARD — Phase 1E.2 (test-only).
 *
 * Proves the properties required when the protected deployment model was retargeted from HostGator/cPanel to
 * AWS EC2, without a database, a network, production, or Mission Control:
 *
 *   1. the deploy tooling enforces the EC2 relationship — DocumentRoot is exactly <application-root>/public,
 *      and cannot target a broad/critical path (/, /srv, /srv/8west, /home, …);
 *   2. deploy state / backups / locks resolve OUTSIDE the application root (external state);
 *   3. the release excludes config, db/migrations, installers, logs, backups, state, locks, and secrets;
 *   4. audit and the new adopt mode cannot mutate the live deployable tree; adopt writes only external state
 *      and refuses mismatched content or a pre-existing state file;
 *   5. the drift gate remains strict (refuses on any discrepancy, both modes);
 *   6. the EC2 migration feature freeze is NOT still active in the authoritative docs;
 *   7. the unresolved service_secret / database-credential claims are not falsely marked resolved;
 *   8. active operational docs do not present the old HostGator /home path as the current target.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT, activeDocs, lines } = require('./_helpers');
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');

const LIB = read('tools/deploy/lib.sh');
const APPLY = read('tools/deploy/remote_apply.sh');
const MIGRATE = read('tools/deploy/remote_migrate.sh');
const RECEIVER = read('tools/deploy/receiver.sh');
const CONFEX = read('tools/deploy/receiver.conf.example');
const stripComments = (s) => s.replace(/^\s*#.*$/gm, '');

/* ── 1) EC2 relationship + broad-root denylist are enforced in code. ───────────────────────────── */

test('the DocumentRoot must be exactly <application-root>/public (relationship enforced)', () => {
  assert.match(LIB, /mp_docroot_matches_approot\(\)/, 'lib.sh must define mp_docroot_matches_approot');
  assert.match(LIB, /"\$2" == "\$1\/public"/, 'the relationship must require docroot == approot/public');
  assert.match(LIB, /mp_validate_ec2_roots\(\)/, 'lib.sh must define mp_validate_ec2_roots');
  assert.match(LIB, /not exactly <application-root>\/public/, 'a wrong DocumentRoot relationship must be refused');
  assert.match(APPLY, /mp_validate_ec2_roots "\$MP_PORTAL_ROOT" "\$MP_DOCROOT"/, 'remote_apply must validate EC2 roots');
  assert.match(MIGRATE, /mp_validate_ec2_roots "\$MP_PORTAL_ROOT" "\$MP_DOCROOT"/, 'remote_migrate must validate EC2 roots');
});

test('the deploy tooling refuses a broad/critical or too-shallow production root', () => {
  assert.match(LIB, /mp_root_is_broad\(\)/, 'lib.sh must define mp_root_is_broad');
  for (const broad of ['/srv', '/srv/8west', '/srv/8west/apps', '/srv/8west/apps/milepost', '/home', '/tmp', '/usr', '/var']) {
    assert.ok(LIB.includes(broad), `the broad-root denylist must include ${broad}`);
  }
  // bare "/" and a minimum-depth (>=4 segments) floor.
  assert.match(LIB, /\(\(\s*\$\{#segs\[@\]\}\s*>=\s*4\s*\)\)/, 'a minimum path-depth floor must be enforced');
  assert.match(LIB, /broad\/critical path; refusing/, 'a broad application root/DocumentRoot must be refused');
});

test('the EC2 example config uses the EC2 layout and NOT the HostGator layout', () => {
  assert.match(CONFEX, /MP_PORTAL_ROOT="\/srv\/8west\/apps\/milepost\/current"/, 'app root must be the EC2 path');
  assert.match(CONFEX, /MP_DOCROOT="\/srv\/8west\/apps\/milepost\/current\/public"/, 'docroot must be app-root/public');
  assert.ok(!/MP_PUBLIC_HTML_ROOT/.test(CONFEX), 'the HostGator MP_PUBLIC_HTML_ROOT variable must be gone');
  assert.ok(!/public_html/.test(CONFEX), 'the example config must not reference public_html');
  assert.ok(!/\/home\/<acct>/.test(CONFEX), 'the example config must not reference a HostGator home directory');
});

/* ── 2) External deploy state (outside the application root). ───────────────────────────────────── */

test('deploy state / backups / lock / tooling resolve OUTSIDE the application root', () => {
  assert.match(LIB, /resolves inside the application root/, 'a path inside the app root must be refused');
  // mp_validate_ec2_roots checks each of state/backup/lock/tooling against the app root.
  for (const label of ['state', 'backup', 'lock', 'tooling']) {
    assert.ok(LIB.includes(`${label}:`), `mp_validate_ec2_roots must check the ${label} path against the app root`);
  }
});

/* ── 3) The release excludes config / db / installers / logs / backups / state / secrets. ──────── */

test('the deployable set is exactly lib/public/resources/cron (nothing else can enter the release)', () => {
  assert.match(LIB, /MP_DEPLOY_AREAS=\(portal\/lib portal\/public portal\/resources portal\/cron\)/,
    'the deployable areas must be exactly lib/public/resources/cron');
  // The archive entry allow-list admits only files/{lib,public,resources,cron}/** + the four manifests.
  assert.match(LIB, /files\/lib\|files\/public\|files\/resources\|files\/cron/, 'archive entries confined to the four areas');
  assert.match(LIB, /mp_ext_is_forbidden/, 'forbidden extensions (msi/exe/keys/archives) are rejected');
  // config.php is only hashed by remote_apply, never written.
  const applyCode = stripComments(APPLY);
  assert.ok(!/>\s*"\$CONFIG_PHP"|>>\s*"\$CONFIG_PHP"/.test(applyCode), 'remote_apply must never write config.php');
  for (const bad of [/\bmysql\b/i, /\bmigrat/i, /installers\//, /ENROLLKEY=/, /\.msi\b/]) {
    assert.ok(!bad.test(applyCode), `remote_apply code must not reference ${bad}`);
  }
});

/* ── 4) audit + adopt cannot mutate the live deployable tree; adopt refuses mismatch. ──────────── */

test('audit is read-only and adopt writes ONLY external state (never the deployable tree/config)', () => {
  // adopt mode exists and is state-only.
  assert.match(APPLY, /if \[\[ "\$MODE" == "adopt" \]\]; then/, 'remote_apply must implement adopt mode');
  assert.match(APPLY, /ADOPT OK: deployment state initialized/, 'adopt must report state-only success');
  // adopt writes the state file atomically and asserts config.php is byte-identical.
  assert.match(APPLY, /STATE_TMP="\$MP_STATE_FILE\.mp-tmp\.\$\$"[\s\S]*?mv -f "\$STATE_TMP" "\$MP_STATE_FILE"/,
    'adopt must write state via a temp sibling + atomic rename');
  assert.match(APPLY, /adopt: config\.php changed during adoption/, 'adopt must assert config.php is byte-identical');
  // adopt must NOT contain any write into the portal tree (no cp/mv/chmod/rm targeting MP_PORTAL_ROOT in the block).
  const adoptStart = APPLY.indexOf('if [[ "$MODE" == "adopt" ]]; then');
  const adoptEnd = APPLY.indexOf('# =========================== DEPLOY');
  const adoptBlock = APPLY.slice(adoptStart, adoptEnd);
  assert.ok(adoptStart > 0 && adoptEnd > adoptStart, 'the adopt block must be locatable');
  assert.ok(!/\b(cp|mv|chmod|rm|mkdir)\b[^\n]*MP_PORTAL_ROOT/.test(adoptBlock),
    'adopt must never write/delete/chmod anything under the application root');
});

test('adopt refuses a mismatch, a pre-existing state file, and a target != expected_current', () => {
  assert.match(APPLY, /adopt refused: the live deployable tree does NOT match the accepted baseline/,
    'adopt must refuse when the live tree does not match the accepted baseline');
  assert.match(APPLY, /do NOT reconcile, delete, overwrite, or deploy automatically/,
    'adopt must not reconcile/delete/overwrite/deploy on a mismatch');
  assert.match(APPLY, /adopt refused: deployment state already exists/,
    'adopt must never overwrite an already-recorded accepted SHA');
  assert.match(APPLY, /adopt refused: target[^\n]*!= expected_current/,
    'adopt must require target == expected_current (state-only, no delta)');
  // The receiver dispatches milepost-adopt to the apply runner in adopt mode.
  assert.match(RECEIVER, /milepost-adopt\)\s*RUNNER=apply;\s*MODE=adopt/, 'the receiver must map milepost-adopt to adopt mode');
});

/* ── 5) The drift gate remains strict. ─────────────────────────────────────────────────────────── */

test('the drift gate still refuses on ANY discrepancy in both audit and deploy modes', () => {
  assert.match(APPLY, /AUDIT found \$DISC discrepancy/, 'audit must still fail on any discrepancy');
  const refusals = (APPLY.match(/\[\[ "\$MP_DISC" -eq 0 \]\] \|\| fail_deploy/g) || []).length;
  assert.ok(refusals >= 2, `deploy must still refuse on drift at both call sites; found ${refusals}`);
  assert.match(APPLY, /mp_log "UNEXPECTED \$app"/, 'the baseline walk must still report UNEXPECTED files');
});

/* ── 6) The EC2 migration feature freeze is NOT still active. ───────────────────────────────────── */

test('the EC2 migration feature freeze is lifted (not presented as active) in the authoritative docs', () => {
  for (const rel of ['CLAUDE.md', 'docs/MILEPOST_PRODUCT_ROADMAP.md']) {
    const text = read(rel);
    assert.ok(/freeze[^\n]*LIFTED|LIFTED[^\n]*freeze/i.test(text),
      `${rel} must state the EC2 migration feature freeze is LIFTED`);
    // No present-tense active-freeze assertion may remain (a historical "was frozen" is fine).
    const active = text.split(/\r?\n/).filter(
      (l) => (/\b(is|remains|stays)\s+FROZEN\b/i.test(l) || /\bfreeze\s+holds\b/i.test(l))
        && !/\b(lifted|historical|no longer|was|were)\b/i.test(l)
    );
    assert.deepEqual(active, [], `${rel} must not present the freeze as still active:\n  ${active.join('\n  ')}`);
  }
});

/* ── 7) service_secret + DB credential — rotation RECORDED WITH EVIDENCE; the exposed value is dead. ──
   Renegotiated 2026-07-20: both secrets were genuinely rotated/verified (incident doc §6). This guard
   originally pinned them as UNRESOLVED to prevent a premature "resolved" claim; now that the rotation is
   real, it flips to protect the OPPOSITE failure — (a) the incident doc must carry the dated, evidenced
   resolution, and (b) NO active doc may reintroduce the retired/exposed secret as if it were current. */

test('the incident secrets are recorded as ROTATED with evidence, and the exposed value is never revived', () => {
  const incident = read('docs/security/INCIDENT_2026_07_PUBLIC_BACKUP_EXPOSURE.md');
  // (a) The resolution must be present, dated, and evidence-based — not a bare assertion.
  assert.match(incident, /`service_secret`[^\n]*ROTATED \(2026-07-20\)/i,
    'the incident record must state service_secret ROTATED 2026-07-20');
  assert.match(incident, /Database credential[^\n]*RESOLVED[^\n]*2026-07-20/i,
    'the incident record must state the DB credential RESOLVED (verified 2026-07-20)');
  // The evidence anchors must survive (fingerprint-diff proof + the retired value marked dead).
  assert.match(incident, /differently from the retired\b|different[^\n]*from the retired/i,
    'the rotation evidence (new value differs from the retired/exposed one) must stay recorded');

  // (b) The retired/exposed fingerprint may appear ONLY as dead/retired — never as the live/current value.
  const violations = [];
  for (const doc of activeDocs()) {
    for (const { n, line } of lines(doc.text)) {
      if (/bdc39a0448a503eaeb7fe0d771f02ab11b19847a8992ff9f564410c3b668b25d/i.test(line)
        && !/\b(retired|exposed|dead|old|compromised|former|no longer)\b/i.test(line)) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 120)}`);
      }
    }
  }
  assert.deepEqual(violations, [],
    'The retired/exposed service_secret fingerprint appears without being marked dead/retired — it must\n' +
      'never be presented as the current value:\n  ' + violations.join('\n  '));

  // The live secret's fingerprint must never be committed (hygiene: no hash of a live secret in the repo).
  const liveLeak = [];
  for (const doc of activeDocs()) {
    if (/52cf59f8ad86091e68af33ab69b96c8f124f9ac9fbec7a1a35588ed4bc40b18e/i.test(doc.text)) liveLeak.push(doc.relPath);
  }
  assert.deepEqual(liveLeak, [], 'the LIVE service_secret fingerprint must not be committed anywhere: ' + liveLeak.join(', '));
});

/* ── 8) The old HostGator /home path is not the current target in active operational docs. ─────── */

test('active operational docs do not present a HostGator /home path as the current target', () => {
  const OPERATIONAL = new Set(['CLAUDE.md', 'README.md', 'docs/MILEPOST_PRODUCT_ROADMAP.md',
    'docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md', 'docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md']);
  const violations = [];
  for (const doc of activeDocs()) {
    if (!OPERATIONAL.has(doc.relPath.replace(/\\/g, '/'))) continue;
    for (const { n, line } of lines(doc.text)) {
      // A HostGator home path presented with a current-target verb, without historical framing.
      if (/\/home1\/qygiabte|\/home\/<acct>/.test(line)
        && /\b(current|deploy to|deploys to|runs on|hosted on|approved)\b/i.test(line)
        && !/\b(histor|former|no longer|pre-migration|retired|was|were|measured)\b/i.test(line)) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 120)}`);
      }
    }
  }
  assert.deepEqual(violations, [], `A HostGator /home path is presented as the current target:\n  ${violations.join('\n  ')}`);
});
