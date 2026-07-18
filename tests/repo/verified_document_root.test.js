'use strict';

/**
 * VERIFIED vhost DocumentRoot — regression guard (test-only), retargeted to EC2 in Phase 1E.2.
 *
 * WHY. A DocumentRoot that silently reverts to "UNKNOWN", or a measured DocumentRoot that gets lost, puts
 * files at the wrong level on a live host and (on HostGator) re-blocked every deployment via the `.user.ini`
 * coupling. This guard stops that.
 *
 * TWO measured/confirmed DocumentRoots now exist, and BOTH must be preserved:
 *   - CURRENT (EC2): `/srv/8west/apps/milepost/current/public` — the application root's `public/` child,
 *     founder-confirmed 2026-07-17 (the read-only EC2 audit re-verifies it from the live SAPI).
 *   - HISTORICAL (HostGator): `public_html/8westit/webapp/portal/public` — MEASURED 2026-07-17 from the live
 *     LiteSpeed PHP SAPI (`$_SERVER['DOCUMENT_ROOT']`); recorded as `U10` RESOLVED. Preserved as history.
 *
 * WHAT THIS GUARD CANNOT DO. It checks the DOCUMENTED value, not the live server. It cannot detect a vhost
 * reconfiguration; only a fresh measurement can — which is exactly why the docs say the only acceptable
 * correction is re-measurement.
 */

const test = require('node:test');
const assert = require('node:assert');

const { activeDocs, lines } = require('./_helpers');

/** CURRENT (EC2) DocumentRoot, and the historical HostGator one (measured). */
const EC2_DOCROOT = '/srv/8west/apps/milepost/current/public';
const HG_DOCROOT = 'public_html/8westit/webapp/portal/public';

/** The tracked per-directory INI whose HostGator effectiveness depended on the DocumentRoot being portal/public. */
const USER_INI = 'portal/public/.user.ini';

const CLAUDE_MD = 'CLAUDE.md';
const GAPS_DOC = 'docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md';

/** A line may quote the historical UNKNOWN state deliberately (to narrate the resolution). */
const ALLOW_MARKER = '<!-- allow-stale-path -->';

function docByPath(rel) {
  return activeDocs().find((d) => d.relPath.replace(/\\/g, '/') === rel);
}

test('active documentation states the CURRENT (EC2) DocumentRoot and preserves the historical one', () => {
  const claude = docByPath(CLAUDE_MD);
  assert.ok(claude, `${CLAUDE_MD} must be scanned by the doc guards`);
  assert.ok(claude.text.includes(EC2_DOCROOT),
    `${CLAUDE_MD} must state the current EC2 DocumentRoot (${EC2_DOCROOT})`);
  // The measured HostGator DocumentRoot is preserved as history (never erased).
  assert.ok(claude.text.includes(HG_DOCROOT),
    `${CLAUDE_MD} must preserve the historical HostGator DocumentRoot (${HG_DOCROOT}) as measured evidence`);

  const gaps = docByPath(GAPS_DOC);
  assert.ok(gaps, `${GAPS_DOC} must be scanned by the doc guards`);
  assert.ok(gaps.text.includes(HG_DOCROOT),
    `${GAPS_DOC} must record U10's resolution with the measured HostGator DocumentRoot (${HG_DOCROOT})`);
});

test('the vhost DocumentRoot is never re-asserted as UNKNOWN in active documentation', () => {
  // An UNKNOWN claim is a violation only when it is ABOUT the DocumentRoot. Other genuine unknowns (the RT
  // host's fields, `.user.ini` support under EC2/Apache, etc.) are legitimately open and are worded with
  // "UNVERIFIED"/"pending", not "UNKNOWN", so they are not caught here.
  const violations = [];
  for (const doc of activeDocs()) {
    for (const { n, line } of lines(doc.text, ALLOW_MARKER)) {
      if (!/DocumentRoot|document root/i.test(line)) continue;
      const isHistorical = /\b(was|were|had been|until|previously|labell?ed|originally|no longer)\b/i.test(line);
      if (/\bUNKNOWN\b/.test(line) && !isHistorical) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 130)}`);
      }
    }
  }
  assert.deepEqual(violations, [],
    'The vhost DocumentRoot is known — EC2 is founder-confirmed and the HostGator value was measured. Do not\n' +
      'revert active documentation to UNKNOWN; if the vhost genuinely changed, re-measure. Offending line(s):\n  ' +
      violations.join('\n  '));
});

test('the U10 entry is recorded as resolved, with its evidence source', () => {
  const gaps = docByPath(GAPS_DOC);
  assert.ok(gaps, `${GAPS_DOC} must be scanned`);
  assert.ok(/U10[^\n]*RESOLVED|RESOLVED[^\n]*U10/i.test(gaps.text),
    `${GAPS_DOC} must mark U10 RESOLVED — the record of the longest-standing production unknown`);
  assert.ok(/litespeed|PHP SAPI|DOCUMENT_ROOT/i.test(gaps.text),
    `${GAPS_DOC} must name the evidence source (the live PHP SAPI's DOCUMENT_ROOT), not just the value`);
});

test('the documented dependency between the DocumentRoot and .user.ini is stated', () => {
  const claude = docByPath(CLAUDE_MD);
  assert.ok(claude.text.includes(USER_INI), `${CLAUDE_MD} must mention ${USER_INI}`);
  assert.ok(/\.user\.ini/.test(claude.text) && /DocumentRoot/.test(claude.text),
    `${CLAUDE_MD} must explain that ${USER_INI} depends on the DocumentRoot being exactly the public dir`);
});

test('the guard is non-vacuous (coverage self-test)', () => {
  const scanned = activeDocs().map((d) => d.relPath.replace(/\\/g, '/'));
  for (const rel of [CLAUDE_MD, GAPS_DOC]) {
    assert.ok(scanned.includes(rel), `${rel} is not scanned by activeDocs() — the assertions above would be vacuous`);
  }
  // The UNKNOWN detector must genuinely fire on a regression.
  const probe = 'The vhost DocumentRoot is UNKNOWN and must not be guessed.';
  assert.ok(/DocumentRoot|document root/i.test(probe) && /\bUNKNOWN\b/.test(probe));
  assert.ok(!/\b(was|were|had been|until|previously|labell?ed|originally|no longer)\b/i.test(probe),
    'the historical-narration escape must not swallow a genuine regression');
});
