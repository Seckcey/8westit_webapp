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

/**
 * The set of files that make up this branch's change set: committed-vs-base, staged, untracked, and
 * unstaged-tracked. This is what the secret and prohibited-artifact guards scan, so its integrity is a
 * security property, not a convenience.
 *
 * FAIL-CLOSED IN CI (F3). Fable found that the old version returned `null` (→ the guards `t.skip`) whenever
 * it could not resolve a base or a git command failed — and it also coerced individual command failures
 * into empty strings, which could silently produce an empty change set. On a fork PR, where the secret
 * scan matters most, that is exactly the wrong outcome. Now:
 *
 *   - When GITHUB_ACTIONS=true, any inability to resolve a base, or any failure of a required git command,
 *     THROWS. An unknown change set can never degrade into an empty list, and the guards can never skip.
 *   - Locally (not CI), if git is genuinely unavailable, it returns `null` and the caller may skip.
 *   - The PR base ref GitHub provides (GITHUB_BASE_REF) is preferred, and every ref is passed as an
 *     execFile ARGUMENT (never interpolated into a shell), so an attacker-controlled base ref cannot
 *     become shell code.
 *   - No fetch or network call is made here; providing enough history is the workflow's job.
 *
 * `runGit`/`env` are injectable purely for the self-tests.
 */
function computeChangedFiles(runGit = defaultRunGit, env = process.env) {
  const ci = env.GITHUB_ACTIONS === 'true';
  const failClosed = (msg) => { if (ci) throw new ChangeSetError(msg); return null; };

  // Is git usable at all? This fails only when git is missing or we are not inside a work tree.
  if (!runGit(['rev-parse', '--git-dir']).ok) {
    return failClosed('git is not available in CI — the change-set security guards must not silently skip');
  }

  // Resolve a base commit. In CI, prefer the PR base branch GitHub names in GITHUB_BASE_REF.
  const candidates = [];
  const baseRef = (env.GITHUB_BASE_REF || '').trim();
  if (baseRef) candidates.push(`origin/${baseRef}`, baseRef);
  candidates.push('origin/main', 'main');

  let base = null;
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

  // The four change categories. In CI a failure of ANY of these is fatal: an unknown category must never
  // silently become an empty string.
  const categories = {
    committed: ['diff', '--name-only', `${base}...HEAD`],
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
 * Files changed on this branch relative to the base. Returns null only when git is genuinely unavailable
 * AND we are not in CI (the caller may then skip). In CI it never returns null — it throws instead.
 */
function changedFiles() {
  return computeChangedFiles();
}

module.exports = {
  REPO_ROOT, activeDocs, trackedMarkdown, lines,
  changedFiles, computeChangedFiles, ChangeSetError,
};
