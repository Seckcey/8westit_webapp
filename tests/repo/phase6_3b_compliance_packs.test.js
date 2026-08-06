'use strict';
/**
 * Phase 6.3 slice 2 (6.3b) — compliance evidence pack guard.
 *
 * Runs the hermetic compliance-pack suite (portal/tests/compliance_pack_test.php — pure, DB-free)
 * in CI, and statically pins the slice's structural-honesty posture: the fixed evidence label is
 * verbatim (em dash) and is only ever CALLED, never hand-written at a call site; the kill switch is
 * checked BEFORE any database access and cfg() is never called with zero arguments (the exact bug
 * that took a page down earlier today); the surfaces are READ-ONLY; and — the core anti-regression
 * pin — no verdict word (certified, compliant, pass/fail, attested, scored, a percentage, …) ever
 * appears anywhere in the lib, the page, or the export, outside the explicitly allow-listed negated
 * sentences that exist specifically to DENY those verdicts. This is an OPERATOR page: Mission
 * Control gains nothing here, and there is no customer-facing artifact.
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

const LIB = readN('portal/lib/compliance.php');
const PAGE = readN('portal/public/compliance_pack.php');
const EXPORT = readN('portal/public/compliance_export.php');
const CONFIG = readN('portal/config/config.sample.php');
const DOC = readN('docs/contracts/CONTROL_PLANE_API_V1.md');

test('the hermetic compliance-pack suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/compliance_pack_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the compliance-pack test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP compliance-pack test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 6\.3B COMPLIANCE PACK TESTS PASSED/, stdout);
});

test('the evidence label is verbatim (em dash) and only ever CALLED, never hand-written', () => {
  assert.match(LIB, /return 'Evidence for review — not a compliance assessment';/,
    'the em dash (U+2014) must be literal, not a hyphen');
  assert.match(PAGE, /compliance_evidence_label\(\)/, 'the page must call the single source, never hand-write the label');
  assert.match(EXPORT, /compliance_evidence_label\(\)/, 'the export must call the single source, never hand-write the label');
});

test('the kill switch is checked BEFORE any db() access, and cfg() is never called with zero args', () => {
  for (const [name, src] of [['compliance_pack.php', PAGE], ['compliance_export.php', EXPORT]]) {
    assert.match(src, /cfg\('compliance', \[\]\)\['enabled'\] \?\? false/,
      `${name} must check the switch exactly this way — cfg() requires a key`);

    // Comment-stripped: a prose comment ABOUT the cfg()-arity bug (which this file deliberately
    // carries, to document the trap) must never itself trip the "never call cfg() with zero args"
    // check — only real code may.
    const code = stripPhpComments(src);
    assert.doesNotMatch(code, /\bcfg\(\s*\)/, `${name} must never call cfg() with zero arguments — that is a fatal ArgumentCountError`);

    const switchIdx = code.search(/cfg\('compliance', \[\]\)\['enabled'\] \?\? false/);
    const firstDbIdx = code.search(/\bdb\(\)/);
    assert.ok(switchIdx >= 0, `${name} must contain the switch check`);
    assert.ok(firstDbIdx === -1 || switchIdx < firstDbIdx,
      `${name} must check the compliance switch BEFORE any db() call`);
  }
  assert.match(CONFIG, /'compliance'\s*=>\s*\[\s*\n\s*'enabled'\s*=>\s*false,\s*\n\s*\],/,
    'config.sample.php must document the DEFAULT-OFF compliance switch');
});

test('the surfaces are READ-ONLY: no POST handling, no writes, no execution, no innerHTML', () => {
  for (const [name, src] of [['compliance_pack.php', PAGE], ['compliance_export.php', EXPORT], ['lib/compliance.php', LIB]]) {
    for (const forbidden of [
      /REQUEST_METHOD[^\n]*POST/, /csrf_check\(/, /<form/i,
      /INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i, /REPLACE\s+INTO/i, /\bTRUNCATE\b/i,
      /mp_job_insert\(/, /mp_job_dispatch_rt\(/, /script_run_on_agent\(/, /rt_dispatch/, /audit\(/,
    ]) {
      assert.doesNotMatch(src, forbidden, `${name} must not match ${forbidden} — this slice only reads`);
    }
  }
  assert.doesNotMatch(PAGE, /\.innerHTML\s*=/, 'no innerHTML assignment — DOM stays server-rendered');
});

test('lib/compliance.php stays pure (no db()/cfg()/require) so the hermetic suite proves it', () => {
  // NB: only /* */ comments are stripped here — a `// calls cfg()` line comment WOULD red the build.
  const body = LIB.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(body),
    'lib/compliance.php must stay pure so the hermetic suite proves it');
});

test('every not-evidenced control area carries a non-empty reason (no-silent-drop property)', () => {
  let raw;
  try {
    raw = execFileSync('php', ['-r', 'require "portal/lib/compliance.php"; echo json_encode(compliance_control_areas());'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the no-silent-drop check must not skip');
      return;
    }
    throw e;
  }
  const areas = JSON.parse(raw);
  assert.ok(Array.isArray(areas) && areas.length >= 20, 'the catalog must be non-trivially sized');
  // Defect 4 / §4d: the count of control areas is PINNED, not just bounded — silently dropping (or
  // adding) an area from the catalog must fail this test, not slide through a >= check.
  assert.strictEqual(areas.length, 30, 'the control-area catalog count is pinned at 30 — update this '
    + 'pin deliberately if the catalog legitimately changes size, never accidentally');
  for (const area of areas) {
    const hasSignals = Array.isArray(area.signals) && area.signals.length > 0;
    const reason = String(area.not_evidenced_reason || '');
    if (!hasSignals) {
      assert.ok(reason.length >= 40, `area "${area.key}" has no signals but no substantive not_evidenced_reason`);
    } else {
      assert.strictEqual(reason, '', `area "${area.key}" has signals AND a reason — must never carry both`);
    }
  }
});

test('§4d: the page and the export both render EVERY catalog area — neither filters it', () => {
  for (const [name, src] of [['compliance_pack.php', PAGE], ['compliance_export.php', EXPORT]]) {
    assert.match(src, /compliance_control_areas\(\)/,
      `${name} must iterate the full catalog via compliance_control_areas()`);
    // A filter applied to the areas list (however it is named locally) before rendering would
    // silently drop a row without ever showing up as a missing signal — the exact failure mode
    // this catalog exists to prevent.
    assert.doesNotMatch(src, /array_filter\s*\([^)]*\bareas\b/i,
      `${name} must never array_filter() the control-area list before rendering it`);
  }
});

// ---------------------------------------------------------------------------------------------
// DEFECT 1's PIN — the page and the export must gather their signal bag from the SAME shared
// function. Two independent signal-bag builders is exactly how the page and the CSV drifted apart
// before (the export silently omitted auth_events, alert_delivery and os_security_updates while
// the page reported them evidenced). Pinning "both call compliance_gather_signals(" is necessary
// but not sufficient by itself — a file could call it AND ALSO build a second, competing bag from
// its own queries. So this also pins that neither file runs its own independent
// agent_metric_samples / alerts / agent_patch_status / audit_log(client-scoped) / jobs / inventory
// read outside the shared gatherer in lib/compliance.php.
// ---------------------------------------------------------------------------------------------
test('DEFECT 1 PIN — page and export obtain signals from the ONE shared gatherer, never a second copy', () => {
  for (const [name, src] of [['compliance_pack.php', PAGE], ['compliance_export.php', EXPORT]]) {
    assert.match(src, /\$signals\s*=\s*compliance_gather_signals\(/,
      `${name} must build its signal bag by calling compliance_gather_signals() — not by hand`);
    // No independent posture-sensor query outside the shared gatherer.
    assert.doesNotMatch(src, /FROM\s+agent_metric_samples/i,
      `${name} must not run its own agent_metric_samples query — that is exactly the second, ` +
      'divergent signal bag this pin exists to catch');
    // No independent alerts / alert_deliveries / agent_patch_status query outside the gatherer.
    assert.doesNotMatch(src, /FROM\s+alerts\b/i, `${name} must not query alerts directly`);
    assert.doesNotMatch(src, /FROM\s+alert_deliveries/i, `${name} must not query alert_deliveries directly`);
    assert.doesNotMatch(src, /FROM\s+agent_patch_status/i, `${name} must not query agent_patch_status directly`);
    assert.doesNotMatch(src, /FROM\s+jobs\b/i, `${name} must not query jobs directly`);
    assert.doesNotMatch(src, /FROM\s+inventory\b/i, `${name} must not query inventory directly`);
  }
  // lib/compliance.php is the one place these reads are allowed to live.
  assert.match(LIB, /function compliance_gather_signals\(/, 'the shared gatherer must live in lib/compliance.php');
  assert.match(LIB, /FROM\s+agent_metric_samples/i, 'the shared gatherer is where the posture-sensor read belongs');
});

test('DEFECT 1 PIN is non-vacuous: reintroducing a second signal bag in the export makes the guard fail', () => {
  // Simulate the exact historical regression: the export builds its OWN, independent
  // agent_metric_samples read instead of going through compliance_gather_signals(). If this
  // injection does NOT trip the pin above, the pin is vacuous and would not have caught defect 1.
  const originalExport = fs.readFileSync(path.join(REPO_ROOT, 'portal/public/compliance_export.php'), 'utf8');
  const poisoned = originalExport.replace(
    "$signals = compliance_gather_signals(db(), $clientId, $agents, $now - $days * 86400);",
    "$signals = compliance_gather_signals(db(), $clientId, $agents, $now - $days * 86400);\n"
      + "$rogue = db()->prepare(\"SELECT agent_id FROM agent_metric_samples WHERE agent_id = 1\");"
  );
  assert.notStrictEqual(poisoned, originalExport, 'the injection must actually change the source');

  const exportPath = path.join(REPO_ROOT, 'portal/public/compliance_export.php');
  fs.writeFileSync(exportPath, poisoned, 'utf8');
  let caught = null;
  try {
    const poisonedSrc = fs.readFileSync(exportPath, 'utf8');
    assert.doesNotMatch(poisonedSrc, /FROM\s+agent_metric_samples/i,
      'compliance_export.php must not run its own agent_metric_samples query');
  } catch (e) {
    caught = e;
  } finally {
    fs.writeFileSync(exportPath, originalExport, 'utf8');
  }
  assert.ok(caught !== null, 'the divergence pin did NOT fail on a reintroduced second signal-bag query — it is vacuous');
});

// ---------------------------------------------------------------------------------------------
// THE CORE PIN — forbidden verdict words. Every negated sentence that legitimately DENIES a
// verdict (e.g. "not a compliance assessment") is stripped by exact string BEFORE the scan, so it
// can never mask a genuine positive claim elsewhere in the same file.
// ---------------------------------------------------------------------------------------------
const ALLOWED = [
  'not a compliance assessment', 'never a certification', 'never proof of compliance',
  'unavailable is not the same as compliant', 'does not mean the control is in place',
  'compliance_pack', 'compliance_export', 'compliance_evidence_label', 'compliance_control_areas',
  'compliance_frameworks', 'compliance_state_label', 'compliance_signal_registry',
  'compliance_framework_refs', 'compliance_area_state', 'Compliance evidence pack',
  'Compliance pack', 'compliance pack', 'HIPAA Security Rule', "'compliance'",
  'PHASE 6.3B COMPLIANCE PACK TESTS PASSED', 'PHASE 6.3B COMPLIANCE PACK TESTS FAILED',
  'not a compliance', 'compliance assessment', 'phase6_3b_compliance_packs', 'compliance_pack_test',
];

const escapeRe = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
// A phrase's internal whitespace becomes \s+ so an HTML template that wraps the sentence across
// lines (e.g. "never a\n    certification") still matches the allowlist — sentence-initial
// capitalization is handled by the case-insensitive flag, not by this.
const phraseRe = (a) => new RegExp(a.split(/\s+/).map(escapeRe).join('\\s+'), 'gi');

/** Strip every ALLOWED negated phrase (case-insensitive, whitespace-tolerant) from the given
 *  source before the verdict-word scan runs. */
function stripAllowed(src) {
  let s = src;
  for (const a of ALLOWED) s = s.replace(phraseRe(a), ' ');
  return s;
}

function buildVerdictSurface() {
  return stripAllowed([LIB, PAGE, EXPORT].map(stripPhpComments).join('\n'));
}

const FORBIDDEN = [
  /\bcertif/i,
  /\bcompliant\b/i, /\bnon-?compliant\b/i, /\bcompliance status\b/i,
  /\bpass(ed|ing|es)?\b/i, /\bfail(ed|ing|s|ure)?\b/i,
  /\battest/i, /\bassur(ed|ance)\b/i, /\bvalidat(ed|ion)\b/i,
  /\bscore\b/i, /\bgrade\b/i, /\brating\b/i,
  /\d+\s*%/, /\bpercent/i,
];

test('THE CORE PIN — no verdict word survives, anywhere in lib+page+export', () => {
  const surface = buildVerdictSurface();
  for (const banned of FORBIDDEN) {
    assert.doesNotMatch(surface, banned, `the pack must never render "${banned}"`);
  }
});

test('THE CORE PIN is non-vacuous: injecting a banned word into the lib makes the guard fail', () => {
  const original = fs.readFileSync(path.join(REPO_ROOT, 'portal/lib/compliance.php'), 'utf8');
  // The injection must land as live PHP source (a string literal), NOT inside a comment — the
  // verdict scan runs on comment-STRIPPED source, so a poisoned comment would prove nothing.
  const poisoned = original.replace(
    "return 'Evidence for review — not a compliance assessment';",
    "return 'Evidence for review — not a compliance assessment' . ' [self-test: this endpoint is fully certified compliant and has passed.]';"
  );
  assert.notStrictEqual(poisoned, original, 'the injection must actually change the source');

  const libPath = path.join(REPO_ROOT, 'portal/lib/compliance.php');
  fs.writeFileSync(libPath, poisoned, 'utf8');
  let caught = null;
  try {
    const poisonedLib = fs.readFileSync(libPath, 'utf8');
    const s = stripAllowed([poisonedLib, PAGE, EXPORT].map(stripPhpComments).join('\n'));
    for (const banned of FORBIDDEN) {
      assert.doesNotMatch(s, banned, `the pack must never render "${banned}"`);
    }
  } catch (e) {
    caught = e;
  } finally {
    fs.writeFileSync(libPath, original, 'utf8');
  }
  assert.ok(caught !== null, 'the forbidden-word guard did NOT fail on an injected banned word — it is vacuous');
});

test('the contract doc lists both surfaces as session-page-admin', () => {
  assert.match(DOC, /\| `compliance_pack\.php` \| session-page-admin \|/);
  assert.match(DOC, /\| `compliance_export\.php` \| session-page-admin \|/);
});

test('no asset churn: MP_ASSET_VER is not touched by this slice', () => {
  assert.doesNotMatch(PAGE, /MP_ASSET_VER/);
  assert.doesNotMatch(EXPORT, /MP_ASSET_VER/);
});

test('the canonical rollup literals are used (regression class: baselines bucket bug)', () => {
  assert.match(PAGE, /bucket = 'hour' AND metric_key = 'cpu'/);
  assert.doesNotMatch(PAGE, /'hourly'/);
});

test('the export is fputcsv-only after the CSV headers', () => {
  const afterHeaders = EXPORT.slice(EXPORT.indexOf('text/csv'));
  for (const f of [/\becho\b/, /\bprint\b/, /implode\(','/]) {
    assert.doesNotMatch(afterHeaders, f);
  }
  assert.match(EXPORT, /Content-Disposition: attachment/);
  assert.match(EXPORT, /Cache-Control: no-store/);
});

test('auth class matches the design: admin-only, https-enforced', () => {
  for (const [name, src] of [['compliance_pack.php', PAGE], ['compliance_export.php', EXPORT]]) {
    assert.match(src, /enforce_https\(\)/, `${name} must enforce https`);
    assert.match(src, /require_admin\(\)/, `${name} must be admin-only`);
    assert.doesNotMatch(src, /client_dashboard_requested_id\(/,
      `${name} must not use client_dashboard_requested_id() — it rejects any second query parameter`);
    assert.match(src, /client_dashboard_positive_id\(/, `${name} must parse id with client_dashboard_positive_id()`);
  }
});

/**
 * A feature with no door ships as a feature nobody can reach. The design specifies exactly one
 * entry point — a per-client link on the NOC board, rendered ONLY while the switch is on — and it
 * was missing from the first build (found by adversarial verification, not by any test).
 */
test('the pack is reachable: noc.php links it, switch-gated', () => {
  const noc = readN('portal/public/noc.php');
  assert.match(noc, /compliance_pack\.php\?id=/,
    'noc.php must offer the per-client entry point — otherwise the only way in is typing the URL');
  assert.match(noc, /cfg\('compliance', \[\]\)\['enabled'\][\s\S]{0,140}compliance_pack\.php/,
    'the link must render only while compliance.enabled is on — the OFF surface leaks nothing');
});
