'use strict';

/**
 * FAIL-CLOSED CHANGE-SET GUARD — Phase 1B (test-only, F3 regression coverage).
 *
 * The secret and prohibited-artifact guards scan the branch's change set. If that change set can't be
 * determined, the guards must FAIL, not silently pass. Fable found the old helper returned `null` (→ the
 * guards `t.skip`) and coerced individual git failures into empty strings — so on a fork PR, where the
 * scan matters most, a missing base could make the secret guard vanish while CI stayed green.
 *
 * These tests drive `computeChangedFiles()` with an INJECTED fake git, so the fail-closed behaviour is
 * proven deterministically without touching a real repository, network, or remote.
 */

const test = require('node:test');
const assert = require('node:assert');

const { computeChangedFiles, ChangeSetError } = require('./_helpers');

const CI = { GITHUB_ACTIONS: 'true', GITHUB_BASE_REF: 'main' };
const LOCAL = {}; // not CI

/** Build a fake git runner from a map of "first arg[+second]" → { ok, out }. Unlisted commands succeed empty. */
function fakeGit(spec) {
  return (args) => {
    const key2 = args.slice(0, 2).join(' ');
    const key1 = args[0];
    if (key2 in spec) return spec[key2];
    if (key1 in spec) return spec[key1];
    return { ok: true, out: '' };
  };
}

const OK = (out = '') => ({ ok: true, out });
const FAIL = { ok: false, out: '' };

/* ── Fail-closed in CI ──────────────────────────────────────────────────────────────────────────── */

test('CI: an unresolvable base fails closed (throws), never skips', () => {
  const git = fakeGit({
    'rev-parse': OK('.git'),
    'merge-base': FAIL, // no base ref resolves
  });
  assert.throws(() => computeChangedFiles(git, CI), ChangeSetError,
    'a missing base in CI must throw, so the secret guard cannot silently skip');
});

test('CI: a failed committed-diff command fails closed', () => {
  const git = fakeGit({
    'rev-parse': OK('.git'),
    'merge-base': OK('basesha'),
    'diff --name-only': FAIL, // the committed diff (base...HEAD) is the first diff invoked
  });
  assert.throws(() => computeChangedFiles(git, CI), ChangeSetError);
});

test('CI: a failed staged/untracked/unstaged command fails closed', () => {
  // ls-files (untracked) fails; everything else succeeds. Must still throw rather than drop that category.
  const git = (args) => {
    if (args[0] === 'rev-parse') return OK('.git');
    if (args[0] === 'merge-base') return OK('basesha');
    if (args[0] === 'ls-files') return FAIL;
    return OK('');
  };
  assert.throws(() => computeChangedFiles(git, CI), ChangeSetError);
});

test('CI: the security guards can never be reported as skipped', () => {
  // In CI, computeChangedFiles either returns an array or throws — it must NEVER return null (which is
  // what the callers turn into t.skip). Prove it across every failure point.
  const brokenRunners = [
    (args) => (args[0] === 'rev-parse' ? FAIL : OK('')),                                   // git missing
    (args) => (args[0] === 'merge-base' ? FAIL : OK('.git')),                              // no base
    (args) => (args[0] === 'diff' ? FAIL : OK('x')),                                       // a diff fails
  ];
  for (const git of brokenRunners) {
    let returned = 'THREW';
    try { returned = computeChangedFiles(git, CI); } catch (_) { /* expected */ }
    assert.notEqual(returned, null, 'computeChangedFiles must never return null in CI');
  }
});

/* ── Local behaviour is preserved ───────────────────────────────────────────────────────────────── */

test('local: genuinely missing git may skip (returns null)', () => {
  const git = fakeGit({ 'rev-parse': FAIL });
  assert.equal(computeChangedFiles(git, LOCAL), null,
    'outside CI, a missing git may still skip — developers without git should not be blocked');
});

/* ── A valid base returns the union of all four categories ──────────────────────────────────────── */

test('a resolved base returns the union of committed, staged, untracked and unstaged files', () => {
  const git = (args) => {
    if (args[0] === 'rev-parse') return OK('.git');
    if (args[0] === 'merge-base') return OK('basesha\n');
    if (args[0] === 'ls-files') return OK('new-untracked.txt\n');
    if (args[0] === 'diff') {
      if (args.includes('--cached')) return OK('staged.php\n');
      if (args.some((a) => a.includes('...'))) return OK('committed-a.md\ncommitted-b.md\n');
      return OK('unstaged.js\n'); // plain `diff --name-only`
    }
    return OK('');
  };
  const files = computeChangedFiles(git, CI).sort();
  assert.deepEqual(
    files,
    ['committed-a.md', 'committed-b.md', 'new-untracked.txt', 'staged.php', 'unstaged.js'].sort(),
    'all four change categories must be unioned and de-duplicated'
  );
});

test('the PR base ref is preferred and passed as an argv element (no shell interpolation)', () => {
  const seenRefs = [];
  // A distinct base ref makes the candidate ORDER observable: origin/<base>, <base>, then the
  // origin/main fallback (which is the one that resolves here).
  const git = (args) => {
    if (args[0] === 'rev-parse') return OK('.git');
    if (args[0] === 'merge-base') { seenRefs.push(args[2]); return args[2] === 'origin/main' ? OK('b') : FAIL; }
    return OK('');
  };
  computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_BASE_REF: 'develop' });
  assert.deepEqual(seenRefs, ['origin/develop', 'develop', 'origin/main'],
    'the PR base ref must be tried first, then the origin/main fallback');
  // Every ref reached git as a discrete argument — never concatenated into a command string.
  for (const r of seenRefs) assert.ok(typeof r === 'string' && !r.includes(' '));
});
