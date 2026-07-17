'use strict';

/**
 * DOCUMENTATION PATH VALIDATION — Phase 1A (test-only).
 *
 * Founder decision (2026-07-12): the sole approved Milepost production paths are
 *
 *     approved Milepost production portal path :  public_html/8westit/webapp/portal
 *     approved production installer directory  :  public_html/8westit/webapp/portal/installers
 *
 * "Any other Milepost production portal path or installer directory in active documentation is stale."
 *
 * TERMINOLOGY (2026-07-13) — three DIFFERENT things; this guard only polices the first two:
 *
 *   1. approved Milepost production portal path    server-side deployment location
 *   2. approved production installer directory     server-side
 *   3. repository source-tree public web directory  `portal/public` — a path in THIS REPO
 *
 * And a fourth thing that is NOT any of the above and is deliberately NOT asserted anywhere:
 *
 *   4. the actual web-server vhost DocumentRoot    UNKNOWN — requires read-only evidence from Frankie
 *
 * The docs used to call (1) "the portal document root", which quietly implied (4). It is not (4). No
 * server has been inspected, so which directory the vhost actually serves is unverified. NOTE WHAT THIS
 * GUARD CANNOT DO: it compares path STRINGS, so it cannot detect a wrong-LEVEL claim. It would pass a
 * document that used the approved string to assert a DocumentRoot nobody has verified. Tracked as U10.
 *
 * This guard exists because at commit 5a468f5 essentially EVERY file in the repository stated the
 * OLD layout (`public_html/8westit/webapp`, installers `public_html/8westit/installers/`).
 * That is the single most dangerous stale fact in the project: it puts files at the wrong level on
 * a live server.
 *
 * Scope note: this checks ACTIVE DOCUMENTATION only. Runtime files (cron header comments,
 * config.sample.php, migration comments, build-templates.ps1, portal/installers/README.txt) still
 * carry the stale path and could not be corrected in Phase 1A, which is forbidden to modify runtime
 * source. They are tracked in docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md and must be fixed in a runtime
 * sprint. Widen ALLOWED_ROOTS in _helpers.js to cover them once that is done.
 */

const test = require('node:test');
const assert = require('node:assert');

const { activeDocs, trackedMarkdown, lines } = require('./_helpers');

/** A line carrying this marker may quote a stale path deliberately (to warn against it). */
const ALLOW_MARKER = '<!-- allow-stale-path -->';

const APPROVED_PORTAL_PATH = 'public_html/8westit/webapp/portal';
const APPROVED_INSTALLERS = 'public_html/8westit/webapp/portal/installers';

/**
 * The VERIFIED vhost DocumentRoot (measured 2026-07-17 from the live LiteSpeed PHP SAPI; U10 resolved).
 * It is a legitimate, approved value in active documentation — NOT a stale path. It nests inside the
 * approved portal path but remains a DIFFERENT TERM (see the terminology note above); it is listed here so
 * documenting the measured fact does not trip the stale-path check. Regression of this value back to
 * "UNKNOWN" is policed separately by tests/repo/verified_document_root.test.js.
 */
const VERIFIED_DOCUMENT_ROOT = 'public_html/8westit/webapp/portal/public';

/**
 * Paths that may legitimately appear in active docs.
 *  - the two approved Milepost paths
 *  - `public_html/8westit` — the MARKETING front site, a separate product (per the approved
 *    identity decision record). It is not a Milepost portal path.
 *  - bare `public_html` — a generic mention of the hosting root; claims no Milepost portal path.
 */
const ALLOWED = new Set([
  APPROVED_INSTALLERS,
  APPROVED_PORTAL_PATH,
  VERIFIED_DOCUMENT_ROOT,
  'public_html/8westit',
  'public_html',
]);

/** Pull every `public_html…` path token out of a line. */
function extractPaths(line) {
  const matches = line.match(/public_html[A-Za-z0-9_\-./<>]*/g) || [];
  // Strip trailing punctuation/separators that markdown prose glues on.
  return matches.map((m) => m.replace(/[./`)*,;:]+$/, ''));
}

test('the approved production paths are actually stated somewhere in active documentation', () => {
  const all = activeDocs()
    .map((d) => d.text)
    .join('\n');

  assert.ok(
    all.includes(APPROVED_PORTAL_PATH),
    `active documentation must state the approved Milepost production portal path (${APPROVED_PORTAL_PATH})`
  );
  assert.ok(
    all.includes(APPROVED_INSTALLERS),
    `active documentation must state the approved installer directory (${APPROVED_INSTALLERS})`
  );
});

test('active documentation contains NO stale Milepost production portal path or installer directory', () => {
  const violations = [];

  for (const doc of activeDocs()) {
    for (const { n, line } of lines(doc.text, ALLOW_MARKER)) {
      for (const p of extractPaths(line)) {
        if (!ALLOWED.has(p)) {
          violations.push(`${doc.relPath}:${n}  ->  ${p}`);
        }
      }
    }
  }

  assert.deepEqual(
    violations,
    [],
    'Stale production path(s) found in active documentation.\n' +
      `Approved portal path: ${APPROVED_PORTAL_PATH}\n` +
      `Approved installers: ${APPROVED_INSTALLERS}\n` +
      'Offending lines:\n  ' +
      violations.join('\n  ') +
      `\n\n(If a line must quote a stale path to warn against it, append "${ALLOW_MARKER}" to that line.)`
  );
});

test('the known-stale production portal path is never asserted as current in active documentation', () => {
  // The specific historical error: `…/webapp` used AS the Milepost portal path (missing the /portal segment).
  const violations = [];

  for (const doc of activeDocs()) {
    for (const { n, line } of lines(doc.text, ALLOW_MARKER)) {
      // `public_html/8westit/webapp` NOT followed by `/portal`
      if (/public_html\/8westit\/webapp(?!\/portal)/.test(line)) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 120)}`);
      }
      // the old sibling installers directory
      if (/public_html\/8westit\/installers/.test(line)) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 120)}`);
      }
    }
  }

  assert.deepEqual(violations, [], `Stale production portal path / installer claim(s):\n  ${violations.join('\n  ')}`);
});

test('the production installer template filenames are documented and unchanged', () => {
  const all = activeDocs()
    .map((d) => d.text)
    .join('\n');

  for (const name of ['agent-template-full.msi', 'agent-template-lite.msi']) {
    assert.ok(all.includes(name), `active documentation must name the production template ${name}`);
  }
});

/**
 * COVERAGE SELF-TEST.
 *
 * The tests above assert a property of "active documentation". That claim is only worth as much as
 * the file list behind it. The first cut of activeDocs() scanned CLAUDE.md, README.md, DEPLOYMENT.md
 * and docs/** only — so realtime/PHASE1-SPEC.md, realtime/PROTOCOL.md, realtime/backend/README.md and
 * relay/README.md were never opened, while the assertion name still promised they were. They happened
 * to be clean, so the guard passed and the gap stayed invisible.
 *
 * This fails the moment a tracked, non-archived .md exists that the guards do not scan.
 */
test('the doc guards actually scan every active markdown file (coverage self-test)', (t) => {
  const tracked = trackedMarkdown();
  if (tracked === null) {
    t.skip('git not available — cannot enumerate tracked markdown');
    return;
  }

  const scanned = new Set(activeDocs().map((d) => d.relPath.replace(/\\/g, '/')));
  const unscanned = tracked.filter((p) => !scanned.has(p));

  assert.deepEqual(
    unscanned, [],
    'These tracked, non-archived markdown files are NOT scanned by the documentation guards, so the\n' +
      '"active documentation" assertions above silently do not apply to them. Add them to\n' +
      'ACTIVE_DOC_ROOTS in tests/repo/_helpers.js (or archive them):\n  ' +
      unscanned.join('\n  ')
  );
});
