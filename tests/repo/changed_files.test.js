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

const { computeChangedFiles, ChangeSetError, defaultReadEvent } = require('./_helpers');

const SHA_A = 'a'.repeat(40);
const SHA_B = 'b'.repeat(40);
const ZERO = '0'.repeat(40);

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

/* ── M1: event-aware base ───────────────────────────────────────────────────────────────────────── */

/**
 * A git fake for event-driven runs. `committed` is what `git diff --name-only <base> HEAD` returns; the
 * three-dot merge-base form returns `mergeBaseCommitted` so a test can contrast the retired behaviour.
 */
function eventGit({ verifyOk = true, committed = '', committedOk = true, mergeBaseCommitted = '', calls } = {}) {
  return (args) => {
    if (calls) calls.push(args.join(' '));
    if (args[0] === 'rev-parse' && args[1] === '--git-dir') return OK('.git');
    if (args[0] === 'rev-parse' && args[1] === '--verify') return verifyOk ? OK('ok') : FAIL;
    if (args[0] === 'merge-base') return OK('HEADSHA'); // models origin/main == HEAD after a push
    if (args[0] === 'ls-files') return OK('');
    if (args[0] === 'diff') {
      if (args.includes('--cached')) return OK('');
      if (args.length === 4) return committedOk ? OK(committed) : FAIL; // direct: diff --name-only <base> HEAD
      if (args.some((a) => a.includes('...'))) return OK(mergeBaseCommitted); // three-dot merge-base form
      return OK(''); // plain unstaged diff
    }
    return OK('');
  };
}

test('M1 push-to-main: event.before is used, so the run is NOT vacuous when origin/main already equals HEAD', () => {
  const calls = [];
  const git = eventGit({ committed: 'merged-secret.php\n', mergeBaseCommitted: '', calls });
  const env = { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'push' };
  const files = computeChangedFiles(git, env, () => ({ before: SHA_A, after: 'HEADSHA' }));

  assert.deepEqual(files, ['merged-secret.php'],
    'a file pushed to main must be detected via event.before, not lost to HEAD...HEAD');
  assert.ok(calls.includes(`diff --name-only ${SHA_A} HEAD`),
    'the committed diff must be a DIRECT event.before -> HEAD comparison');

  // Contrast: the retired merge-base approach (base = origin/main = HEAD) yields nothing here — the defect.
  const oldBase = git(['merge-base', 'HEAD', 'origin/main']).out.trim();
  const oldCommitted = git(['diff', '--name-only', `${oldBase}...HEAD`]).out.trim();
  assert.equal(oldCommitted, '', 'sanity: the old merge-base logic WOULD have returned an empty committed set (M1)');
});

test('M1 multi-commit push: the exact event.before is compared with HEAD and every file is returned', () => {
  const calls = [];
  const git = eventGit({ committed: 'a.php\nb.js\nc.md\n', calls });
  const env = { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'push' };
  const files = computeChangedFiles(git, env, () => ({ before: SHA_B, after: 'HEADSHA' })).sort();
  assert.deepEqual(files, ['a.php', 'b.js', 'c.md'], 'all files across the push must be included');
  assert.ok(calls.includes(`diff --name-only ${SHA_B} HEAD`), 'the exact event.before SHA must be the base');
});

test('M1 pull_request: event.pull_request.base.sha is preferred and passed as a discrete git argument', () => {
  const calls = [];
  const git = eventGit({ committed: 'pr-change.php\n', calls });
  const env = { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'pull_request' };
  const files = computeChangedFiles(git, env, () => ({ pull_request: { base: { sha: SHA_A } } }));
  assert.deepEqual(files, ['pr-change.php'], 'the merge-ref changes vs the PR base must be returned');
  // Passed as its own argv element — the SHA is never concatenated into a shell string.
  const diffCall = calls.find((c) => c.startsWith('diff --name-only ') && c.endsWith(' HEAD'));
  assert.equal(diffCall, `diff --name-only ${SHA_A} HEAD`);
});

test('M1 fail-closed: a missing GITHUB_EVENT_PATH throws in CI for pull_request and push', () => {
  for (const name of ['pull_request', 'push']) {
    const git = eventGit({});
    // Use the REAL reader with no GITHUB_EVENT_PATH set — it must throw, and CI must fail closed.
    assert.throws(
      () => computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: name }, defaultReadEvent),
      ChangeSetError, `${name} with no event path must fail closed`
    );
  }
});

test('M1 fail-closed: an unreadable event file throws in CI', () => {
  const git = eventGit({});
  const readEvent = () => { const e = new Error('EACCES: permission denied'); throw e; };
  assert.throws(() => computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'push' }, readEvent), ChangeSetError);
});

test('M1 fail-closed: malformed event JSON throws in CI', () => {
  const git = eventGit({});
  const readEvent = () => { throw new SyntaxError('Unexpected token < in JSON'); };
  assert.throws(() => computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'pull_request' }, readEvent), ChangeSetError);
});

test('M1 fail-closed: missing / malformed / zero / non-resolving base SHA all throw in CI', () => {
  const cases = [
    ['push, missing before', 'push', { after: 'x' }, true],
    ['push, malformed before', 'push', { before: 'not-a-sha' }, true],
    ['push, all-zero before (branch creation)', 'push', { before: ZERO }, true],
    ['pull_request, missing base.sha', 'pull_request', { pull_request: { base: {} } }, true],
    ['pull_request, short SHA', 'pull_request', { pull_request: { base: { sha: 'abc123' } } }, true],
  ];
  for (const [label, name, event] of cases) {
    const git = eventGit({});
    assert.throws(() => computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: name }, () => event),
      ChangeSetError, `${label} must fail closed`);
  }
  // A well-formed SHA that does not resolve to a commit in the checkout also fails closed.
  const git = eventGit({ verifyOk: false });
  assert.throws(() => computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'push' }, () => ({ before: SHA_A })),
    ChangeSetError, 'an unresolvable base SHA must fail closed');
});

test('M1 fail-closed: a failed direct committed-diff throws in CI', () => {
  const git = eventGit({ committedOk: false });
  assert.throws(() => computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'push' }, () => ({ before: SHA_A })),
    ChangeSetError);
});

test('M1 fail-closed: a malformed push base does NOT silently fall back to origin/main', () => {
  const calls = [];
  const git = eventGit({ calls });
  // If the code fell back to merge-base on a bad event base, it would call merge-base and succeed. It must not.
  assert.throws(() => computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'push' }, () => ({ before: 'bad' })),
    ChangeSetError);
  assert.ok(!calls.some((c) => c.startsWith('merge-base')),
    'a malformed event base must fail closed, never fall back to a merge base');
});

test('M1 workflow_dispatch: retains the safe branch-relative merge-base fallback', () => {
  const calls = [];
  const git = (args) => {
    calls.push(args.join(' '));
    if (args[0] === 'rev-parse' && args[1] === '--git-dir') return OK('.git');
    if (args[0] === 'merge-base') return OK('mb\n');
    if (args[0] === 'ls-files') return OK('');
    if (args[0] === 'diff') { if (args.some((a) => a.includes('...'))) return OK('dispatched.md\n'); return OK(''); }
    return OK('');
  };
  const env = { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: 'workflow_dispatch' };
  // No event is read for a dispatch — pass a reader that would throw if called, to prove it is not used.
  const files = computeChangedFiles(git, env, () => { throw new Error('event should not be read for workflow_dispatch'); });
  assert.deepEqual(files, ['dispatched.md']);
  assert.ok(calls.some((c) => c.startsWith('merge-base HEAD')), 'dispatch must use the merge-base fallback');
});

test('M1: no GitHub Actions event can report the security guards as skipped', () => {
  // Across every event, a broken run must throw (never return null → the callers turn null into t.skip).
  const scenarios = [
    ['pull_request', () => { throw new Error('unreadable'); }, eventGit({})],
    ['push', () => ({ before: 'bad' }), eventGit({})],
    ['push', () => ({ before: SHA_A }), eventGit({ verifyOk: false })],
    ['workflow_dispatch', () => ({}), (args) => (args[0] === 'rev-parse' && args[1] === '--git-dir' ? OK('.git') : FAIL)],
  ];
  for (const [name, readEvent, git] of scenarios) {
    let returned = 'THREW';
    try { returned = computeChangedFiles(git, { GITHUB_ACTIONS: 'true', GITHUB_EVENT_NAME: name }, readEvent); } catch (_) { /* expected */ }
    assert.notEqual(returned, null, `${name}: a broken run must throw, never return null`);
  }
});

/**
 * REAL-GIT INTEGRATION — event-agnostic.
 *
 * The retired version of this test simulated a pull_request whose base was `git rev-parse origin/main`, and
 * asserted a hard-coded seven-file set. That was valid only on the ORIGINAL PR branch. On the push-to-main
 * run (push CI #29247387375) origin/main equals HEAD, so the simulated base was HEAD, `git diff HEAD HEAD`
 * was empty, and the seven-file assertion failed — a test-only defect (the helper itself correctly used
 * event.before; every fail-closed / event-base unit test above passed).
 *
 * This replacement instead uses the ACTUAL execution context, INDEPENDENTLY derives the base the helper's
 * contract requires for that event, computes the expected change set with its own git calls, and checks
 * computeChangedFiles() produces the same set. It hard-codes no filenames, assumes no event, and does not
 * skip on a push or merely because origin/main equals HEAD. If the helper ever picked the WRONG base (e.g.
 * fell back to origin/main on a push), the independently-derived set would differ and this would catch it.
 */
test('integration: computeChangedFiles matches an independently computed change set for the actual event', () => {
  const { execFileSync } = require('node:child_process');
  const fs = require('node:fs');
  const path = require('node:path');
  const root = path.resolve(__dirname, '..', '..');
  const runGit = (args) => { try { return { ok: true, out: execFileSync('git', args, { cwd: root, encoding: 'utf8' }) }; } catch (_) { return { ok: false, out: '' }; } };
  const ci = process.env.GITHUB_ACTIONS === 'true';

  // Mirror the helper's local-skip: only a genuinely unavailable git may skip, and only outside CI.
  if (!runGit(['rev-parse', '--git-dir']).ok) {
    if (ci) assert.fail('git is unavailable in CI — the integration check must not skip');
    return;
  }

  // Independently pick the base the helper's CONTRACT requires for the REAL event.
  const eventName = ci ? (process.env.GITHUB_EVENT_NAME || '') : '';
  let base = null;
  let exact = false;
  if (eventName === 'pull_request' || eventName === 'push') {
    const event = JSON.parse(fs.readFileSync(process.env.GITHUB_EVENT_PATH, 'utf8')); // throws → test fails (fail closed)
    const sha = eventName === 'pull_request' ? event.pull_request.base.sha : event.before;
    assert.match(String(sha), /^[0-9a-f]{40}$/i, `${eventName} event base SHA must be a full hex commit SHA`);
    assert.ok(runGit(['rev-parse', '--verify', '--quiet', `${sha}^{commit}`]).ok, `${eventName} event base ${sha} must resolve to a commit`);
    base = sha;
    exact = true;
  } else {
    for (const ref of ['origin/main', 'main']) {
      const mb = runGit(['merge-base', 'HEAD', ref]);
      if (mb.ok && mb.out.trim()) { base = mb.out.trim(); break; }
    }
    assert.ok(base, 'a branch-relative base must resolve for a dispatch/local run');
  }

  // Build the expected set independently: committed (DIRECT for an exact event base, three-dot for a merge
  // base) + staged + untracked + unstaged-tracked — the same four categories, computed here, not via the helper.
  const committedArgs = exact ? ['diff', '--name-only', base, 'HEAD'] : ['diff', '--name-only', `${base}...HEAD`];
  const categories = [committedArgs, ['diff', '--name-only', '--cached'], ['ls-files', '--others', '--exclude-standard'], ['diff', '--name-only']];
  const expected = new Set();
  for (const args of categories) {
    const r = runGit(args);
    assert.ok(r.ok, `independent git command failed: git ${args.join(' ')}`);
    r.out.split(/\r?\n/).map((s) => s.trim()).filter(Boolean).forEach((f) => expected.add(f));
  }

  const actual = computeChangedFiles(); // real env, real git, real event
  assert.ok(Array.isArray(actual), 'computeChangedFiles must return an array in a real execution context');
  assert.deepEqual([...actual].sort(), [...expected].sort(),
    'computeChangedFiles must equal the independently computed change set for the actual event');
});

test('regression: the retired base=origin/main approach is vacuous when origin/main == HEAD (real git)', () => {
  // The concrete reason the old integration test failed on push-to-main, proved with real git: a base equal
  // to HEAD produces an empty committed diff. The event-aware helper avoids this by using event.before.
  const { execFileSync } = require('node:child_process');
  const root = require('node:path').resolve(__dirname, '..', '..');
  let head;
  try { head = execFileSync('git', ['rev-parse', 'HEAD'], { cwd: root, encoding: 'utf8' }).trim(); }
  catch (_) { return; }
  const committed = execFileSync('git', ['diff', '--name-only', head, 'HEAD'], { cwd: root, encoding: 'utf8' }).trim();
  assert.equal(committed, '',
    'diff <HEAD> HEAD is empty: a base equal to HEAD sees no committed change — the exact M1 trap on push-to-main');
});
