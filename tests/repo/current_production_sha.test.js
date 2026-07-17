'use strict';

/**
 * CURRENT ACCEPTED PRODUCTION SHA — single-source guard (test-only).
 *
 * WHY THIS EXISTS. Two sprint-era guards each hard-coded the then-current production SHA
 * (`28b7b8c`). Production advanced twice — `28b7b8c` → `8888f50` → `28b8d537` — and the constants did not.
 * The guards therefore began asserting that active documentation **must** state a SHA that had not been
 * production for two releases: they enforced a falsehood, and they blocked every truthful correction of the
 * roadmap. Duplicating the value in each sprint's guard is what made that possible.
 *
 * The fix is one named constant, `CURRENT_PRODUCTION_SHA` in `_helpers.js`. This guard keeps it honest:
 *
 *   1. the shared constant is well-formed, and is NOT any superseded SHA;
 *   2. the active current-state documents reference it;
 *   3. no superseded SHA can reappear as a "current"/"expected_current_sha" claim in those documents;
 *   4. no guard re-introduces a hard-coded current-production SHA of its own.
 *
 * WHAT IT CANNOT DO. It compares the repository against a constant a human maintains. It does **not** read
 * the live server, so it cannot prove the constant matches production — only that the docs and the guards
 * agree with each other. When a deployment is accepted, update the constant in the SAME PR as the docs; the
 * coupling is the point.
 */

const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, CURRENT_PRODUCTION_SHA, HISTORICAL_PRODUCTION_SHAS } = require('./_helpers');

/** Documents that state what is live RIGHT NOW, and must therefore track the shared constant. */
const CURRENT_STATE_DOCS = [
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md',
];

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
function git(args) {
  return execFileSync('git', args, { cwd: REPO_ROOT, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
}

/* ── 1) The constant itself. ────────────────────────────────────────────────────────────────────── */

test('the shared CURRENT_PRODUCTION_SHA is a well-formed, non-superseded commit SHA', () => {
  assert.match(CURRENT_PRODUCTION_SHA, /^[0-9a-f]{40}$/, 'must be a full 40-hex commit SHA');
  assert.ok(Array.isArray(HISTORICAL_PRODUCTION_SHAS) && HISTORICAL_PRODUCTION_SHAS.length > 0,
    'the historical list must exist — it is what makes "superseded" checkable');
  for (const old of HISTORICAL_PRODUCTION_SHAS) {
    assert.match(old, /^[0-9a-f]{40}$/, `historical entry ${old} must be a full 40-hex SHA`);
    assert.notStrictEqual(
      CURRENT_PRODUCTION_SHA, old,
      'the current production SHA must not also be listed as superseded — that is the exact confusion this guard prevents'
    );
  }
  assert.strictEqual(new Set(HISTORICAL_PRODUCTION_SHAS).size, HISTORICAL_PRODUCTION_SHAS.length,
    'the historical list must not contain duplicates');
});

/* ── 2) The active current-state docs reference the shared constant. ────────────────────────────── */

test('every active current-state document names the shared CURRENT_PRODUCTION_SHA', () => {
  for (const rel of CURRENT_STATE_DOCS) {
    const text = read(rel);
    assert.ok(
      text.includes(CURRENT_PRODUCTION_SHA),
      `${rel} must name the current accepted production SHA (${CURRENT_PRODUCTION_SHA}).\n` +
        'If a deployment was just accepted, update CURRENT_PRODUCTION_SHA in tests/repo/_helpers.js and these\n' +
        'documents in the SAME commit.'
    );
    assert.match(
      text, new RegExp('expected_current_sha=' + CURRENT_PRODUCTION_SHA),
      `${rel} must set the next expected_current_sha to ${CURRENT_PRODUCTION_SHA}`
    );
  }
});

/* ── 3) A superseded SHA can never be re-presented as current. ──────────────────────────────────── */

test('no superseded production SHA is presented as current, or as the next expected_current_sha', () => {
  const violations = [];
  for (const rel of CURRENT_STATE_DOCS) {
    const text = read(rel);
    for (const old of HISTORICAL_PRODUCTION_SHAS) {
      if (text.includes('expected_current_sha=' + old)) {
        violations.push(`${rel}: sets expected_current_sha to the superseded ${old.slice(0, 7)}`);
      }
      if (new RegExp('current accepted production( sha)?[\\s`*:=]*' + old, 'i').test(text)) {
        violations.push(`${rel}: presents the superseded ${old.slice(0, 7)} as current accepted production`);
      }
      if (new RegExp('accepted production (stays|remains)[\\s`*:=]*' + old, 'i').test(text)) {
        violations.push(`${rel}: says accepted production stays/remains at the superseded ${old.slice(0, 7)}`);
      }
    }
  }
  assert.deepEqual(
    violations, [],
    'A superseded production SHA is being presented as the CURRENT state:\n  ' + violations.join('\n  ') +
      `\n\nCurrent accepted production is ${CURRENT_PRODUCTION_SHA}. Superseded SHAs must be kept ONLY as\n` +
      'historical release evidence — labelled as history, never as "current" and never as the next\n' +
      'expected_current_sha.'
  );
});

test('superseded SHAs are still PRESERVED as historical evidence, not erased', () => {
  // The opposite failure mode: "fixing" the drift by deleting the history. Release evidence must survive.
  const roadmap = read('docs/MILEPOST_PRODUCT_ROADMAP.md');
  for (const old of HISTORICAL_PRODUCTION_SHAS) {
    assert.ok(
      roadmap.includes(old),
      `the roadmap must PRESERVE the superseded SHA ${old.slice(0, 7)} as historical release evidence. ` +
        'Correcting a current-state claim must never rewrite the historical record.'
    );
  }
});

/* ── 4) No guard may hard-code a current-production SHA again. ──────────────────────────────────── */

test('no repo guard re-introduces a hard-coded current-production SHA', () => {
  const files = git(['ls-files', 'tests/repo/*.test.js']).split(/\r?\n/).map((s) => s.trim()).filter(Boolean);
  const offenders = [];

  for (const rel of files) {
    if (rel.endsWith('current_production_sha.test.js')) continue;   // this file legitimately names them
    read(rel).split(/\r?\n/).forEach((line, i) => {
      if (line.trim().startsWith('*') || line.trim().startsWith('//')) return;   // prose may cite history
      // A literal 40-hex assigned to a CURRENT-state name is the pattern that broke. A SHA that evidences a
      // PAST release is legitimate and must stay hard-coded — so names that denote history are exempt.
      const m = line.match(/(?:const|let|var)\s+([A-Z_0-9]*(?:PRODUCTION|PROD|CURRENT)[A-Z_0-9]*)\s*=\s*'([0-9a-f]{40})'/);
      if (!m) return;
      const HISTORY_NAME = /(PRIOR|PREVIOUS|OLD|HISTORIC|RELEASE_|BOOTSTRAP|SNAPSHOT|_4A\d|LEGACY|SUPERSEDED)/;
      if (HISTORY_NAME.test(m[1])) return;   // e.g. PRIOR_PROD_SHA — historical evidence, correctly pinned
      offenders.push(`${rel}:${i + 1}  ${m[1]} = '${m[2].slice(0, 7)}…'`);
    });
  }

  assert.deepEqual(
    offenders, [],
    'A guard hard-codes a production SHA in a current-state constant. Import CURRENT_PRODUCTION_SHA from\n' +
      './_helpers instead. Hard-coding is what let two guards freeze at 28b7b8c while production advanced\n' +
      'twice, until they demanded that the docs state a SHA that was no longer live:\n  ' + offenders.join('\n  ') +
      '\n\n(A SHA that evidences a PAST release is fine — name it for that release, e.g. RELEASE_4A3_SHA.)'
  );
});

/* ── 5) Coverage self-test. ─────────────────────────────────────────────────────────────────────── */

test('the guard is non-vacuous (coverage self-test)', () => {
  for (const rel of CURRENT_STATE_DOCS) {
    assert.ok(fs.existsSync(path.join(REPO_ROOT, rel)), `${rel} must exist or the assertions above are vacuous`);
  }
  // The scan must actually see the guards it polices.
  const files = git(['ls-files', 'tests/repo/*.test.js']).split(/\r?\n/).filter(Boolean);
  assert.ok(files.length >= 10, `expected the guard suite to be enumerated, found ${files.length}`);
  for (const expected of ['tests/repo/phase4a3_automation_review.test.js', 'tests/repo/phase4a4_automation_approval.test.js']) {
    assert.ok(files.includes(expected), `${expected} must be in the scanned set — it is one of the two that froze`);
  }
  // And the two formerly-frozen guards must now consume the shared constant rather than a literal.
  for (const rel of ['tests/repo/phase4a3_automation_review.test.js', 'tests/repo/phase4a4_automation_approval.test.js']) {
    assert.ok(read(rel).includes('CURRENT_PRODUCTION_SHA'),
      `${rel} must import and use the shared CURRENT_PRODUCTION_SHA`);
  }
});
