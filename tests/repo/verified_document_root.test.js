'use strict';

/**
 * VERIFIED VHOST DOCUMENTROOT — regression guard (test-only).
 *
 * WHY. From 2026-07-12 to 2026-07-17 the actual vhost DocumentRoot for support.8westit.com was recorded as
 * "UNKNOWN — requires read-only evidence supplied by Frankie" (U10) — correctly, because nobody had measured
 * it and guessing puts files at the wrong level on a live host. On 2026-07-17 it was MEASURED from the live
 * LiteSpeed PHP SAPI (`$_SERVER['DOCUMENT_ROOT']`) as `public_html/8westit/webapp/portal/public`.
 *
 * This guard stops that hard-won fact silently reverting to UNKNOWN in active documentation — the same
 * failure mode `docs_paths.test.js` exists for, one level up: there the risk was a *wrong* path, here it is
 * *losing a verified one* and going back to guessing.
 *
 * IT IS NOW LOAD-BEARING, not trivia. PHP reads a per-directory `.user.ini` only from the script's directory
 * up to the DocumentRoot. `portal/public/.user.ini` routes PHP diagnostics out of the deployable tree and is
 * the only thing keeping the protected deploy unblocked — and it works *because* DocumentRoot is exactly
 * `portal/public`. If that ever changes, the .user.ini silently stops applying and PHP resumes writing
 * `error_log` files into the deployed tree, re-blocking every deployment.
 *
 * WHAT THIS GUARD CANNOT DO. It checks the DOCUMENTED value, not the live server. It cannot detect a vhost
 * reconfiguration; only a fresh measurement can. If the vhost moves, this guard will happily keep asserting
 * a now-false value — so the docs say, and mean, that the only acceptable correction is re-measurement.
 */

const test = require('node:test');
const assert = require('node:assert');

const { activeDocs, lines } = require('./_helpers');

/** The measured value. Repo-relative form, as active documentation states it. */
const VERIFIED_DOCROOT = 'public_html/8westit/webapp/portal/public';

/** The tracked per-directory INI whose effectiveness depends on the DocumentRoot being exactly that. */
const USER_INI = 'portal/public/.user.ini';

/** Documents that must carry the resolution. */
const CLAUDE_MD = 'CLAUDE.md';
const GAPS_DOC = 'docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md';

/** A line may quote the historical UNKNOWN state deliberately (to narrate the resolution). */
const ALLOW_MARKER = '<!-- allow-stale-path -->';

function docByPath(rel) {
  return activeDocs().find((d) => d.relPath.replace(/\\/g, '/') === rel);
}

test('active documentation states the VERIFIED vhost DocumentRoot', () => {
  const claude = docByPath(CLAUDE_MD);
  assert.ok(claude, `${CLAUDE_MD} must be scanned by the doc guards`);
  assert.ok(
    claude.text.includes(VERIFIED_DOCROOT),
    `${CLAUDE_MD} must state the verified vhost DocumentRoot (${VERIFIED_DOCROOT})`
  );

  const gaps = docByPath(GAPS_DOC);
  assert.ok(gaps, `${GAPS_DOC} must be scanned by the doc guards`);
  assert.ok(
    gaps.text.includes(VERIFIED_DOCROOT),
    `${GAPS_DOC} must record U10's resolution with the verified path (${VERIFIED_DOCROOT})`
  );
});

test('the vhost DocumentRoot is never re-asserted as UNKNOWN in active documentation', () => {
  // An UNKNOWN claim is only a violation when it is ABOUT the DocumentRoot. Other genuine unknowns
  // (the RT host's fields, migration cleanliness, fleet ACLs …) are legitimately UNKNOWN and must not
  // be caught here — so the check is scoped to lines that mention the DocumentRoot itself.
  const violations = [];

  for (const doc of activeDocs()) {
    for (const { n, line } of lines(doc.text, ALLOW_MARKER)) {
      const mentionsDocRoot = /DocumentRoot|document root/i.test(line);
      if (!mentionsDocRoot) continue;
      // "was UNKNOWN", "left UNKNOWN until", "labelled UNKNOWN" narrate history — permitted.
      const isHistorical = /\b(was|were|had been|until|previously|labell?ed|originally|no longer)\b/i.test(line);
      if (/\bUNKNOWN\b/.test(line) && !isHistorical) {
        violations.push(`${doc.relPath}:${n}  ->  ${line.trim().slice(0, 130)}`);
      }
    }
  }

  assert.deepEqual(
    violations, [],
    'The vhost DocumentRoot has been MEASURED from the live PHP SAPI and is no longer unknown:\n' +
      `  ${VERIFIED_DOCROOT}\n` +
      'Do not revert active documentation to UNKNOWN. If the vhost genuinely changed, re-measure and update\n' +
      'the value — never replace a measured fact with a guess or with "unknown". Offending line(s):\n  ' +
      violations.join('\n  ')
  );
});

test('the U10 entry is recorded as resolved, not still open', () => {
  const gaps = docByPath(GAPS_DOC);
  assert.ok(gaps, `${GAPS_DOC} must be scanned`);

  assert.ok(
    /U10[^\n]*RESOLVED|RESOLVED[^\n]*U10/i.test(gaps.text),
    `${GAPS_DOC} must mark U10 RESOLVED — it is the record of the longest-standing production unknown`
  );
  assert.ok(
    /litespeed|PHP SAPI|DOCUMENT_ROOT/i.test(gaps.text),
    `${GAPS_DOC} must name the evidence source (the live PHP SAPI's DOCUMENT_ROOT), not just the value — ` +
      'a measured fact without its provenance is indistinguishable from a guess'
  );
});

test('the documented dependency between the DocumentRoot and .user.ini is stated', () => {
  // The two facts are coupled: .user.ini works ONLY because DocumentRoot is exactly portal/public.
  // If a future edit drops that explanation, the next person may move one without the other.
  const claude = docByPath(CLAUDE_MD);
  assert.ok(claude.text.includes(USER_INI), `${CLAUDE_MD} must mention ${USER_INI}`);
  assert.ok(
    /\.user\.ini/.test(claude.text) && /DocumentRoot/.test(claude.text),
    `${CLAUDE_MD} must explain that ${USER_INI} depends on the DocumentRoot being exactly portal/public`
  );
});

test('the guard is non-vacuous (coverage self-test)', () => {
  // If activeDocs() ever stops scanning these two files, every assertion above passes trivially.
  const scanned = activeDocs().map((d) => d.relPath.replace(/\\/g, '/'));
  for (const rel of [CLAUDE_MD, GAPS_DOC]) {
    assert.ok(scanned.includes(rel), `${rel} is not scanned by activeDocs() — the assertions above would be vacuous`);
  }

  // The UNKNOWN detector must genuinely fire on a regression, or test 2 proves nothing.
  const probe = 'The vhost DocumentRoot is UNKNOWN and must not be guessed.';
  assert.ok(/DocumentRoot|document root/i.test(probe) && /\bUNKNOWN\b/.test(probe));
  assert.ok(!/\b(was|were|had been|until|previously|labell?ed|originally|no longer)\b/i.test(probe),
    'the historical-narration escape must not swallow a genuine regression');
});
