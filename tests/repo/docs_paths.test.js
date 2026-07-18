'use strict';

/**
 * DOCUMENTATION PATH VALIDATION — Phase 1A, retargeted to EC2 in Phase 1E.2 (test-only).
 *
 * Production migrated from HostGator to AWS EC2 on 2026-07-17. The CURRENT approved production locations are
 * therefore the EC2 paths; the HostGator `public_html/...` paths are HISTORICAL facts, preserved (never
 * erased) but never the current target.
 *
 *   EC2 application root  :  /srv/8west/apps/milepost/current           (server-side deployment location)
 *   EC2 Apache DocumentRoot: /srv/8west/apps/milepost/current/public    (application root + /public)
 *   repository source path :  portal/public                             (in THIS repo, not a server path)
 *
 * This guard now proves:
 *   1. active documentation STATES the EC2 application root + DocumentRoot (the current production target);
 *   2. no active documentation calls the HostGator portal path the CURRENT production target — the founder's
 *      "approved Milepost production portal path" term is never applied to a `public_html` value except as
 *      clearly-marked history;
 *   3. the authoritative current-truth docs (CLAUDE.md, roadmap) frame HostGator as historical;
 *   4. the permanent stale-path errors never return (the `…/webapp` wrong-level claim; the old sibling
 *      installers dir);
 *   5. the historical HostGator `public_html/...` tokens that DO remain are only the known, allowed ones —
 *      no NEW/wrong `public_html` path can sneak in.
 *
 * HostGator paths remain ALLOWED tokens because "keep historical records historical" — they legitimately
 * appear in the incident record, the EC2 migration inventory, and the historical Phase 1A snapshots as
 * measured facts. What is forbidden is presenting one as the current production target.
 *
 * NOTE WHAT THIS GUARD CANNOT DO: it compares path STRINGS and simple phrasings, not server state. Only the
 * read-only EC2 audit can confirm the live DocumentRoot.
 */

const test = require('node:test');
const assert = require('node:assert');

const { activeDocs, trackedMarkdown, lines } = require('./_helpers');

/** A line carrying this marker may quote a stale/historical path deliberately (to warn against it). */
const ALLOW_MARKER = '<!-- allow-stale-path -->';

/** CURRENT (EC2) production locations. */
const EC2_APP_ROOT = '/srv/8west/apps/milepost/current';
const EC2_DOCROOT = '/srv/8west/apps/milepost/current/public';

/** HISTORICAL HostGator locations (preserved as measured facts; NOT the current target). */
const HG_PORTAL_PATH = 'public_html/8westit/webapp/portal';
const HG_INSTALLERS = 'public_html/8westit/webapp/portal/installers';
const HG_DOCUMENT_ROOT = 'public_html/8westit/webapp/portal/public';

/**
 * `public_html…` tokens that may legitimately appear in active docs — the historical HostGator facts plus the
 * marketing site and the bare hosting root. A token OUTSIDE this set is a genuine stale-path error.
 */
const ALLOWED = new Set([
  HG_INSTALLERS,
  HG_PORTAL_PATH,
  HG_DOCUMENT_ROOT,
  'public_html/8westit',
  'public_html',
]);

/** Words that mark a nearby mention as historical narration rather than a current-target assertion. */
const HISTORICAL = /\b(histor|former|formerly|pre-migration|superseded|no longer|retired|legacy|measured|was|were|until|previously)\b/i;

/** Pull every `public_html…` path token out of a line. */
function extractPaths(line) {
  const matches = line.match(/public_html[A-Za-z0-9_\-./<>]*/g) || [];
  return matches.map((m) => m.replace(/[./`)*,;:]+$/, ''));
}

/* ── 1) The CURRENT (EC2) production target is stated. ──────────────────────────────────────────── */

test('active documentation states the EC2 application root and Apache DocumentRoot (current target)', () => {
  const all = activeDocs().map((d) => d.text).join('\n');
  assert.ok(all.includes(EC2_APP_ROOT),
    `active documentation must state the EC2 application root (${EC2_APP_ROOT})`);
  assert.ok(all.includes(EC2_DOCROOT),
    `active documentation must state the EC2 Apache DocumentRoot (${EC2_DOCROOT})`);
});

test('CLAUDE.md and the roadmap present EC2 as the current target and frame HostGator as historical', () => {
  const byPath = (rel) => activeDocs().find((d) => d.relPath.replace(/\\/g, '/') === rel);
  const claude = byPath('CLAUDE.md');
  const roadmap = byPath('docs/MILEPOST_PRODUCT_ROADMAP.md');
  assert.ok(claude && roadmap, 'CLAUDE.md and the roadmap must be scanned');

  assert.ok(claude.text.includes(EC2_APP_ROOT), 'CLAUDE.md must state the EC2 application root as the current target');
  assert.ok(roadmap.text.includes(EC2_APP_ROOT), 'the roadmap must state the EC2 application root as the current target');

  // HostGator must be explicitly framed historical in CLAUDE.md (not merely dropped) — a line mentioning
  // HostGator alongside a historical marker.
  const hgHistorical = claude.text.split(/\r?\n/).some(
    (l) => /HostGator/i.test(l) && /\b(histor|former|no longer|pre-migration|retired)\b/i.test(l)
  );
  assert.ok(hgHistorical,
    'CLAUDE.md must explicitly mark HostGator as historical (e.g. "HostGator (historical — no longer the production target)")');
});

/* ── 2) HostGator is never asserted as the CURRENT production target. ───────────────────────────── */

/**
 * The docs that state CURRENT operational truth. The negative "HostGator is not current" check applies to
 * THESE. Dated historical snapshots (docs/PHASE_1A_VERIFIED_CURRENT_STATE.md, the stopping-point handoff, the
 * gaps record) legitimately state the HostGator approved path AS OF THEIR DATE — rewriting their past facts
 * would violate "keep historical records historical." They are still covered by tests 3–4 (no NEW/wrong
 * public_html token), just not by this present-tense-target check.
 */
const CURRENT_TRUTH_DOCS = new Set([
  'CLAUDE.md', 'README.md', 'DEPLOYMENT.md',
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_1E_PROTECTED_PRODUCTION_DEPLOYMENT.md',
  'docs/PHASE_1E2_EC2_REBASELINE_AND_DEPLOY_RETARGET.md',
  'docs/deployment/EC2_MIGRATION_INVENTORY.md',
]);

test('no current-truth document calls the HostGator portal path the current production target', () => {
  // The founder's exact current-target term is "approved Milepost production portal path". Applying it to a
  // `public_html` value on the same line, without a historical qualifier or the allow marker, would present
  // HostGator as the current target — the exact regression this guards.
  const violations = [];
  for (const doc of activeDocs()) {
    if (!CURRENT_TRUTH_DOCS.has(doc.relPath.replace(/\\/g, '/'))) continue;
    for (const { n, line } of lines(doc.text, ALLOW_MARKER)) {
      const assertsCurrent = /approved\s+Milepost\s+production\s+portal\s+path/i.test(line)
        || /\bcurrent\b[^\n]*\bproduction\b[^\n]*\bportal\b/i.test(line);
      if (assertsCurrent && /public_html\/8westit\/webapp\/portal/.test(line) && !HISTORICAL.test(line)) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 130)}`);
      }
    }
  }
  assert.deepEqual(violations, [],
    'A HostGator public_html portal path is presented as the CURRENT production target. It is historical —\n' +
      `the current target is the EC2 application root ${EC2_APP_ROOT}. Offending line(s):\n  ` +
      violations.join('\n  '));
});

/* ── 3) No NEW/wrong public_html path (historical tokens must be the known ones). ───────────────── */

test('active documentation contains NO unknown public_html path token', () => {
  const violations = [];
  for (const doc of activeDocs()) {
    for (const { n, line } of lines(doc.text, ALLOW_MARKER)) {
      for (const p of extractPaths(line)) {
        if (!ALLOWED.has(p)) violations.push(`${doc.relPath}:${n}  ->  ${p}`);
      }
    }
  }
  assert.deepEqual(violations, [],
    'Unknown public_html path token(s) in active documentation. The only allowed public_html tokens are the\n' +
      'historical HostGator facts and the marketing root:\n  ' + [...ALLOWED].join('\n  ') +
      '\nOffending lines:\n  ' + violations.join('\n  ') +
      `\n\n(If a line must quote a stale path to warn against it, append "${ALLOW_MARKER}" to that line.)`);
});

test('the known-stale wrong-level portal path is never asserted (permanent)', () => {
  const violations = [];
  for (const doc of activeDocs()) {
    for (const { n, line } of lines(doc.text, ALLOW_MARKER)) {
      // `public_html/8westit/webapp` NOT followed by `/portal` — the dangerous wrong-level claim.
      if (/public_html\/8westit\/webapp(?!\/portal)/.test(line)) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 120)}`);
      }
      // the old sibling installers directory
      if (/public_html\/8westit\/installers/.test(line)) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 120)}`);
      }
    }
  }
  assert.deepEqual(violations, [], `Stale wrong-level portal path / installer claim(s):\n  ${violations.join('\n  ')}`);
});

/* ── 4) Installer template filenames. ──────────────────────────────────────────────────────────── */

test('the production installer template filenames are documented and unchanged', () => {
  const all = activeDocs().map((d) => d.text).join('\n');
  for (const name of ['agent-template-full.msi', 'agent-template-lite.msi']) {
    assert.ok(all.includes(name), `active documentation must name the production template ${name}`);
  }
});

/* ── 5) Coverage self-test. ────────────────────────────────────────────────────────────────────── */

test('the doc guards actually scan every active markdown file (coverage self-test)', (t) => {
  const tracked = trackedMarkdown();
  if (tracked === null) {
    t.skip('git not available — cannot enumerate tracked markdown');
    return;
  }
  const scanned = new Set(activeDocs().map((d) => d.relPath.replace(/\\/g, '/')));
  const unscanned = tracked.filter((p) => !scanned.has(p));
  assert.deepEqual(unscanned, [],
    'These tracked, non-archived markdown files are NOT scanned by the documentation guards. Add them to\n' +
      'ACTIVE_DOC_ROOTS in tests/repo/_helpers.js (or archive them):\n  ' + unscanned.join('\n  '));
});
