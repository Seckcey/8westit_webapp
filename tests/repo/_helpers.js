'use strict';

/**
 * Shared helpers for the repo-level guard tests (Phase 1A, test-only).
 *
 * These tests read repository FILES only. They never touch a database, a network,
 * a production system, or Mission Control.
 */

const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const REPO_ROOT = path.resolve(__dirname, '..', '..');

/**
 * "Active documentation" = docs that state current truth and are therefore binding.
 *
 * docs/archive/** is deliberately EXCLUDED: it is preserved historical material, explicitly
 * marked stale and non-authoritative. Holding it to current-truth rules would be wrong — the
 * whole point of archiving it was to stop it being read as current.
 *
 * Runtime trees (portal/, agent/, realtime/backend/src/) are also excluded: Phase 1A is
 * forbidden to modify them, and several carry stale path comments that must be fixed in a
 * runtime sprint (tracked in docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md).
 */
const ACTIVE_DOC_ROOTS = [
  'CLAUDE.md',
  'README.md',
  'DEPLOYMENT.md',
  'docs',
  // Active docs that live outside docs/. Omitting these silently narrowed the guard: it asserted
  // "no active documentation contains a stale path" while never opening these four files.
  // `trackedMarkdown()` + the coverage self-test in docs_paths.test.js now keep this list honest.
  'realtime/PHASE1-SPEC.md',
  'realtime/PROTOCOL.md',
  'realtime/backend/README.md',
  'relay/README.md',
  // Phase 1C signing pipeline guide. It lives under agent/ but is active documentation (it states
  // current signing policy and the CLOSED gate), so it is held to the same current-truth rules.
  'agent/signing/README.md',
  // Operational artifacts installed OUTSIDE the portal (marketing-root compatibility files). Their
  // README states a live production installation procedure, so it is active documentation and is held
  // to the same current-truth rules — a stale path there would be copied onto a live server by hand.
  'ops',
];
const EXCLUDED_DIRS = new Set(['archive', 'node_modules', '.git']);

/** Every active-documentation markdown file, as { relPath, text }. */
function activeDocs() {
  const out = [];

  const walk = (abs, rel) => {
    for (const entry of fs.readdirSync(abs, { withFileTypes: true })) {
      if (entry.isDirectory()) {
        if (EXCLUDED_DIRS.has(entry.name)) continue;
        walk(path.join(abs, entry.name), `${rel}/${entry.name}`);
      } else if (entry.name.endsWith('.md')) {
        const p = path.join(abs, entry.name);
        out.push({
          relPath: `${rel}/${entry.name}`.replace(/^\/+/, ''),
          text: fs.readFileSync(p, 'utf8'),
        });
      }
    }
  };

  for (const root of ACTIVE_DOC_ROOTS) {
    const abs = path.join(REPO_ROOT, root);
    if (!fs.existsSync(abs)) continue;
    if (fs.statSync(abs).isDirectory()) walk(abs, root);
    else out.push({ relPath: root, text: fs.readFileSync(abs, 'utf8') });
  }

  return out;
}

/**
 * Every git-tracked markdown file that is NOT archived — the set the doc guards ought to cover.
 * Used by the coverage self-test so a new doc directory cannot silently escape the guards.
 * Returns null when git is unavailable (caller self-skips).
 */
function trackedMarkdown() {
  let out;
  try {
    out = execFileSync('git', ['ls-files', '*.md'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (_) {
    return null;
  }
  return out
    .split(/\r?\n/)
    .map((s) => s.trim())
    .filter(Boolean)
    .filter((p) => !p.startsWith('docs/archive/'));
}

/** Iterate a document's lines as { n, line }, skipping any line carrying `marker`. */
function lines(text, marker) {
  return text
    .split(/\r?\n/)
    .map((line, i) => ({ n: i + 1, line }))
    .filter(({ line }) => !(marker && line.includes(marker)));
}

/**
 * Thrown when the change set cannot be determined and the guard must FAIL rather than skip.
 * The security guards use this to fail closed in CI.
 */
class ChangeSetError extends Error {}

/**
 * Default git runner. Returns { ok, out } so a genuine command FAILURE (non-zero exit / spawn error) is
 * distinguishable from a command that SUCCEEDED with empty output (a valid "nothing changed"). Injectable
 * so the fail-closed behaviour can be unit-tested without a real git.
 */
function defaultRunGit(args) {
  try {
    return { ok: true, out: execFileSync('git', args, { cwd: REPO_ROOT, encoding: 'utf8' }) };
  } catch (_) {
    return { ok: false, out: '' };
  }
}

/** A full 40-char hex commit SHA. */
const SHA_RE = /^[0-9a-f]{40}$/i;
const ZERO_SHA = '0000000000000000000000000000000000000000';

/**
 * Read and parse the GitHub event payload. GitHub writes the event JSON to GITHUB_EVENT_PATH on every run.
 * Throws (caught by the caller and turned into a fail-closed error) if the path is unset, the file is
 * unreadable, or the JSON is malformed. Injectable for the self-tests.
 */
function defaultReadEvent(env) {
  const p = env.GITHUB_EVENT_PATH;
  if (!p) throw new Error('GITHUB_EVENT_PATH is not set');
  return JSON.parse(fs.readFileSync(p, 'utf8'));
}

/**
 * The set of files that make up this run's change set: the committed diff against the correct base, plus
 * staged / untracked / unstaged-tracked (all empty after a clean CI checkout, kept for local runs). This
 * is what the secret and prohibited-artifact guards scan, so its integrity is a security property.
 *
 * EVENT-AWARE BASE (M1). The base a change set is measured against depends on the EVENT, not on a fixed
 * ref. The old merge-base-with-main approach was correct for pull_request but VACUOUS on push-to-main:
 * after a push, origin/main already points at HEAD, so `merge-base HEAD origin/main` collapses to HEAD and
 * `HEAD...HEAD` finds nothing — a secret introduced by a merge or direct push would sail through a green
 * push run. So in CI we read the exact base from GitHub's event payload:
 *
 *   - pull_request     → event.pull_request.base.sha, diffed DIRECTLY against HEAD (the checkout is the
 *                        merge ref, so base→HEAD is exactly the PR's changes).
 *   - push             → event.before (the prior tip), diffed directly against HEAD — captures every
 *                        commit in a multi-commit push. NOT origin/main, which may already equal HEAD.
 *   - workflow_dispatch→ no change range exists; fall back to the branch-relative merge base. An empty
 *                        committed set on a manual main run is acceptable (nothing new is being evaluated).
 *
 * FAIL-CLOSED IN CI (F3, still). Any unreadable/malformed event, any missing/malformed/zero/unresolvable
 * base SHA, or any failed git command THROWS in CI — never null, never an empty list, never a silent
 * fallback from a malformed event base to origin/main. Locally (not CI), a genuinely unavailable git
 * returns null so a developer can skip.
 *
 * SAFETY. Every SHA/ref is validated (40-hex) and passed as an execFile ARGUMENT — never concatenated into
 * a shell string — and each event base is verified to resolve to a real commit before it is used. No fetch
 * or network call is made here; providing enough history (fetch-depth: 0) is the workflow's job.
 *
 * `runGit` / `env` / `readEvent` are injectable purely for the self-tests.
 */
function computeChangedFiles(runGit = defaultRunGit, env = process.env, readEvent = defaultReadEvent) {
  const ci = env.GITHUB_ACTIONS === 'true';
  const failClosed = (msg) => { if (ci) throw new ChangeSetError(msg); return null; };

  // Is git usable at all? This fails only when git is missing or we are not inside a work tree.
  if (!runGit(['rev-parse', '--git-dir']).ok) {
    return failClosed('git is not available in CI — the change-set security guards must not silently skip');
  }

  const eventName = ci ? (env.GITHUB_EVENT_NAME || '') : '';
  let base = null;
  let exactBase = false; // an exact event base uses a DIRECT base→HEAD diff; a merge base uses three-dot.

  if (eventName === 'pull_request' || eventName === 'push') {
    // Read the exact base from the event payload. A read/parse failure is fatal in CI.
    let event;
    try {
      event = readEvent(env);
    } catch (e) {
      return failClosed(`could not read the ${eventName} event payload (GITHUB_EVENT_PATH): ${e.message}`);
    }
    if (!event || typeof event !== 'object') {
      return failClosed(`the ${eventName} event payload was empty or not an object`);
    }

    let sha;
    if (eventName === 'pull_request') {
      sha = event.pull_request && event.pull_request.base && event.pull_request.base.sha;
    } else {
      sha = event.before;
      if (sha === ZERO_SHA) {
        return failClosed('push event.before is the all-zero SHA (branch creation): no prior tip to scope the change set against');
      }
    }
    if (!SHA_RE.test(String(sha == null ? '' : sha))) {
      return failClosed(`the ${eventName} event base SHA is missing or malformed: ${JSON.stringify(sha)}`);
    }
    // Verify the base resolves to a commit in THIS checkout (fetch-depth must be deep enough).
    if (!runGit(['rev-parse', '--verify', '--quiet', `${sha}^{commit}`]).ok) {
      return failClosed(`the ${eventName} event base ${sha} does not resolve to a commit in the checkout (fetch-depth too shallow?)`);
    }
    base = sha;
    exactBase = true;
  } else {
    // workflow_dispatch in CI, or any local run: branch-relative merge base.
    const candidates = [];
    const baseRef = (env.GITHUB_BASE_REF || '').trim();
    if (baseRef) candidates.push(`origin/${baseRef}`, baseRef);
    candidates.push('origin/main', 'main');
    for (const ref of candidates) {
      const mb = runGit(['merge-base', 'HEAD', ref]); // ref is an argv element, never shell-interpolated
      if (mb.ok && mb.out.trim()) { base = mb.out.trim(); break; }
    }
    if (!base) {
      return failClosed(
        'Could not resolve a base commit to diff against (tried: ' + candidates.join(', ') + '). The secret ' +
        'and prohibited-artifact guards must FAIL CLOSED, not skip. Ensure the workflow checks out enough ' +
        'history (fetch-depth: 0) and that the base branch is present.'
      );
    }
  }

  // Committed diff: an exact event base is compared DIRECTLY (git diff base HEAD), so a base that equals a
  // merge-base cannot collapse the range to nothing; a merge base keeps the three-dot form.
  const committedArgs = exactBase
    ? ['diff', '--name-only', base, 'HEAD']
    : ['diff', '--name-only', `${base}...HEAD`];

  // In CI a failure of ANY category is fatal: an unknown category must never silently become empty.
  const categories = {
    committed: committedArgs,
    staged: ['diff', '--name-only', '--cached'],
    untracked: ['ls-files', '--others', '--exclude-standard'],
    unstaged: ['diff', '--name-only'],
  };
  const parts = [];
  for (const [label, args] of Object.entries(categories)) {
    const r = runGit(args);
    if (!r.ok) {
      return failClosed(`the '${label}' git command failed in CI; refusing to report a possibly-empty change set`);
    }
    parts.push(r.out);
  }

  return [...new Set(parts.join('\n').split(/\r?\n/).map((s) => s.trim()).filter(Boolean))];
}

/**
 * Files changed on this run relative to the correct event base. Returns null only when git is genuinely
 * unavailable AND we are not in CI (the caller may then skip). In CI it never returns null — it throws.
 */
function changedFiles() {
  return computeChangedFiles();
}

module.exports = {
  REPO_ROOT, activeDocs, trackedMarkdown, lines,
  changedFiles, computeChangedFiles, ChangeSetError, defaultReadEvent,
};
