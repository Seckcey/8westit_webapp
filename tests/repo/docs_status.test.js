'use strict';

/**
 * PHASE 1 STATUS WORDING GUARD — Phase 1A (test-only).
 *
 * Founder decision (2026-07-12). The official Phase 1 status is EXACTLY:
 *
 *   "Phase 1: Real-Time Foundation and Core Hardening. Significant Phase 1 functionality has already
 *    been implemented in code and exercised in production, while verification, documentation,
 *    architectural consolidation, security hardening, and rollout controls remain in progress."
 *
 * Phase 1 must NOT be described as unbuilt, NOR as complete and ready for unrestricted rollout.
 *
 * Both errors are live risks:
 *   - "Phase 1 is DONE / LIVE" (what CLAUDE.md used to say) invites unrestricted rollout of an agent
 *     that is still unsigned and whose rollout controls are unverified.
 *   - "Phase 1 is unbuilt" would invite rebuilding a system that is already running in production.
 *
 * A line that must QUOTE a forbidden phrasing in order to forbid it may carry the allow marker.
 */

const test = require('node:test');
const assert = require('node:assert');

const { activeDocs, lines } = require('./_helpers');

const ALLOW_MARKER = '<!-- allow-status-phrase -->';

/** The official sentence, normalized (markdown bolding and whitespace are stripped before compare). */
const OFFICIAL =
  'Phase 1: Real-Time Foundation and Core Hardening. Significant Phase 1 functionality has already ' +
  'been implemented in code and exercised in production, while verification, documentation, ' +
  'architectural consolidation, security hardening, and rollout controls remain in progress.';

/** Strip markdown emphasis, blockquote markers, and collapse whitespace. */
function normalize(text) {
  return text
    .replace(/[*_`>]/g, '')
    .replace(/\s+/g, ' ')
    .trim();
}

/**
 * `Phase 1` but NOT `Phase 1A` (the sprint name) — the sprint is allowed to be "complete".
 * Also excludes "Phase 1A" written as "Phase 1a".
 */
const PHASE_1 = String.raw`\bPhase\s*1\b(?![Aa]\b)`;

const FORBIDDEN = [
  {
    why: 'claims Phase 1 is finished',
    re: new RegExp(`${PHASE_1}[^\\n]{0,80}?\\b(DONE|COMPLETE|COMPLETED|FINISHED)\\b`, 'i'),
  },
  {
    why: 'claims Phase 1 is unbuilt',
    re: new RegExp(`${PHASE_1}[^\\n]{0,80}?\\b(unbuilt|not built|never built|not implemented|unimplemented)\\b`, 'i'),
  },
  {
    why: 'claims Phase 1 is ready for unrestricted rollout',
    re: new RegExp(`${PHASE_1}[^\\n]{0,80}?\\bready\\b[^\\n]{0,40}\\brollout\\b`, 'i'),
  },
];

test('the official Phase 1 status wording appears verbatim in CLAUDE.md', () => {
  const claude = activeDocs().find((d) => d.relPath === 'CLAUDE.md');
  assert.ok(claude, 'CLAUDE.md must exist');

  assert.ok(
    normalize(claude.text).includes(normalize(OFFICIAL)),
    'CLAUDE.md must carry the official Phase 1 status wording verbatim (do not paraphrase it)'
  );
});

test('the official Phase 1 status wording appears verbatim in the authoritative current-state doc', () => {
  const state = activeDocs().find((d) => d.relPath === 'docs/PHASE_1A_VERIFIED_CURRENT_STATE.md');
  assert.ok(state, 'docs/PHASE_1A_VERIFIED_CURRENT_STATE.md must exist');

  assert.ok(
    normalize(state.text).includes(normalize(OFFICIAL)),
    'the current-state doc must carry the official Phase 1 status wording verbatim'
  );
});

test('no active document claims Phase 1 is complete, ready for unrestricted rollout, or unbuilt', () => {
  const violations = [];

  for (const doc of activeDocs()) {
    for (const { n, line } of lines(doc.text, ALLOW_MARKER)) {
      for (const rule of FORBIDDEN) {
        if (rule.re.test(line)) {
          violations.push(`${doc.relPath}:${n}  [${rule.why}]  ${line.trim().slice(0, 120)}`);
        }
      }
    }
  }

  assert.deepEqual(
    violations,
    [],
    'Stale Phase 1 status claim(s) in active documentation:\n  ' +
      violations.join('\n  ') +
      `\n\n(A line that must quote a forbidden phrasing in order to forbid it may append "${ALLOW_MARKER}".)`
  );
});

test('the archived status history is clearly marked non-authoritative', () => {
  // The archive is excluded from the active-doc scans, so it must announce that loudly itself —
  // otherwise a reader could mistake it for current truth.
  const fs = require('node:fs');
  const path = require('node:path');
  const { REPO_ROOT } = require('./_helpers');

  const archive = path.join(REPO_ROOT, 'docs', 'archive', 'CLAUDE_STATUS_HISTORY_PRE_PHASE_1A.md');
  assert.ok(fs.existsSync(archive), 'the archived status history must exist');

  const text = fs.readFileSync(archive, 'utf8');
  const upper = text.toUpperCase();

  for (const token of ['HISTORICAL', 'NOT AUTHORITATIVE', 'STALE']) {
    assert.ok(upper.includes(token), `the archive must be marked "${token}"`);
  }
  assert.ok(
    text.includes('PHASE_1A_VERIFIED_CURRENT_STATE.md'),
    'the archive must point readers at the authoritative current-state document'
  );
});
