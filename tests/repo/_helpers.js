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
 * Files changed on this branch relative to main — the Phase 1A change set.
 * Falls back to an empty list if git is unavailable (the test then self-skips).
 */
function changedFiles() {
  const tryGit = (args) => {
    try {
      return execFileSync('git', args, { cwd: REPO_ROOT, encoding: 'utf8' });
    } catch (_) {
      return null;
    }
  };

  // Prefer the merge-base with main; fall back to origin/main.
  let base = null;
  for (const ref of ['main', 'origin/main']) {
    const mb = tryGit(['merge-base', 'HEAD', ref]);
    if (mb && mb.trim()) {
      base = mb.trim();
      break;
    }
  }
  if (!base) return null;

  const committed = tryGit(['diff', '--name-only', `${base}...HEAD`]) || '';
  const staged = tryGit(['diff', '--name-only', '--cached']) || '';
  const untracked = tryGit(['ls-files', '--others', '--exclude-standard']) || '';
  // Unstaged edits to already-tracked files. Without this the guard is blind to a secret pasted into
  // a tracked file and not yet staged — i.e. it would pass right up until the moment you commit it.
  const unstaged = tryGit(['diff', '--name-only']) || '';

  const set = new Set(
    [committed, staged, untracked, unstaged]
      .join('\n')
      .split(/\r?\n/)
      .map((s) => s.trim())
      .filter(Boolean)
  );

  return [...set];
}

module.exports = { REPO_ROOT, activeDocs, trackedMarkdown, lines, changedFiles };
