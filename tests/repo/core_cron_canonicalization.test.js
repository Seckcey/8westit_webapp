'use strict';

/**
 * CORE CRON RUNTIME CANONICALIZATION — Sequence 2 (test-only).
 *
 * WHY THIS GUARD EXISTS. A cron header comment is not decoration: it is the instruction an operator
 * copies into crontab. On 2026-07-16 the live crontab was found executing
 *
 *     /home/qygiabte/public_html/8westit/cron/{metrics_rollup,alerts_dispatch,patch_rollout}.php
 *
 * — a STALE duplicate tree, not the approved portal — because the crontab had been built verbatim from
 * these files' `cPanel cron:` examples. Three Milepost subsystems therefore ran 2026-06-28..07-01 code
 * against the LIVE production database while the deploy pipeline updated a tree nothing executed
 * ("split brain"). `portal/cron/{script_dispatch,automation_run}.php` were corrected earlier for the
 * same reason. This guard keeps all five correct.
 *
 * SCOPE. `tests/repo/docs_paths.test.js` polices ACTIVE DOCUMENTATION (markdown) and explicitly defers
 * runtime files ("cron header comments ... must be fixed in a runtime sprint"). This guard is that
 * runtime cover, narrowed to `portal/cron/`. Other runtime files still carrying the stale path
 * (config.sample.php, migration comments, agent/build-templates.ps1, portal/installers/README.txt)
 * remain tracked in docs/PHASE_1A_GAPS_AND_NEXT_SPRINT.md and are deliberately NOT in scope here.
 *
 * WHAT THIS GUARD CANNOT DO. It checks the INSTRUCTION in the repo, not the live crontab. A correct
 * comment does not prove the server's crontab matches it; that is verified operationally at cutover.
 */

const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles } = require('./_helpers');

/**
 * The approved execution roots a cron script may document.
 *
 * The HostGator root is HISTORICAL — it is what the pre-2026-07-17 scripts carry, and the
 * split-brain correction this guard polices was written against it, so it stays accepted for those
 * files. The EC2 root is the CURRENT production layout (CLAUDE.md approved-paths table).
 *
 * Widened 2026-08-08: the coverage self-test demanded the HostGator string in EVERY cron script,
 * which meant a NEW script could only satisfy this guard by embedding a path CLAUDE.md explicitly
 * forbids reintroducing as a current target. A guard must not require breaking a permanent rule.
 */
const CANONICAL_CRON_ROOT = 'public_html/8westit/webapp/portal/cron';
const EC2_CRON_ROOT = '/srv/8west/apps/milepost/current/cron';

/** The stale execution root that actually ran in production. Must never instruct an operator again. */
const STALE_CRON_ROOT = 'public_html/8westit/cron';

/** The three scripts this sequence corrected. */
const CORRECTED = [
  'portal/cron/metrics_rollup.php',
  'portal/cron/alerts_dispatch.php',
  'portal/cron/patch_rollout.php',
];

/**
 * Sprint marker (see the fix pattern in tests/repo/phase4a2_containment.test.js): the token-stream
 * assertion below compares against a PINNED base SHA, so it is scoped to THIS change set. Without the
 * marker it would become a permanent repository-wide freeze that false-fails every later, separately
 * approved sprint that legitimately changes these scripts' behaviour.
 */
const SPRINT_MARKER = 'tests/repo/core_cron_canonicalization.test.js';

/** The exact revision this comment-only correction was branched from. */
const BASE_SHA = '8888f50278d4a34349461f98b6064630d430965f';

function git(args) {
  return execFileSync('git', args, { cwd: REPO_ROOT, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
}

/** Tracked PHP files under portal/cron, repo-relative, POSIX separators. */
function trackedCronScripts() {
  return git(['ls-files', 'portal/cron/*.php'])
    .split(/\r?\n/)
    .map((s) => s.trim())
    .filter(Boolean);
}

function readTracked(relPath) {
  return fs.readFileSync(path.join(REPO_ROOT, relPath), 'utf8');
}

/** Every `public_html…` token on a line, with markdown/prose punctuation stripped off the tail. */
function extractPaths(line) {
  return (line.match(/public_html[A-Za-z0-9_\-./<>]*/g) || []).map((m) => m.replace(/[./`)*,;:]+$/, ''));
}

/** A comment line in these files' header docblocks (` * …`), or a line comment. */
function isCommentLine(line) {
  return /^\s*(\*|\/\/|#|\/\*)/.test(line);
}

/**
 * SHA-256 over the file's EXECUTABLE token stream: token_get_all minus comments and whitespace, with
 * line endings normalised first (a CRLF working tree must hash identically to an LF git blob — line
 * endings are not executable semantics). Uses the real PHP lexer, never a hand-rolled approximation.
 */
function executableTokenHash(source) {
  const phpCode = [
    '$src = stream_get_contents(STDIN);',
    '$src = str_replace("\\r\\n", "\\n", $src);',
    '$skip = [T_COMMENT => 1, T_DOC_COMMENT => 1, T_WHITESPACE => 1];',
    '$out = [];',
    'foreach (token_get_all($src) as $t) {',
    '  if (is_array($t)) {',
    '    if (isset($skip[$t[0]])) { continue; }',
    '    $out[] = token_name($t[0]) . "=" . $t[1];',
    '  } else { $out[] = "CHAR=" . $t; }',
    '}',
    'echo hash("sha256", implode("\\x1f", $out)), "|", count($out);',
  ].join("\n");
  return execFileSync('php', ['-r', phpCode], { input: source, encoding: 'utf8' }).trim();
}

function phpAvailable() {
  try { execFileSync('php', ['-v'], { stdio: 'ignore' }); return true; } catch (_) { return false; }
}

/* ── 1) The stale execution path is gone from portal/cron entirely (PERMANENT). ─────────────────── */

test('no tracked file under portal/cron instructs an operator to execute from the stale tree', () => {
  const violations = [];

  for (const rel of trackedCronScripts()) {
    readTracked(rel).split(/\r?\n/).forEach((line, i) => {
      // `public_html/8westit/cron/` — the stale root. `…/webapp/portal/cron/` must not match, so the
      // check is anchored on the exact stale segment rather than a loose "8westit/cron" substring.
      if (line.includes(STALE_CRON_ROOT + '/')) {
        violations.push(`${rel}:${i + 1}  ->  ${line.trim().slice(0, 120)}`);
      }
    });
  }

  assert.deepEqual(
    violations, [],
    'A cron header still instructs execution from the STALE tree. This is exactly how the live crontab\n' +
      'came to run 2026-06-28..07-01 code against the production database. Use the approved root:\n' +
      `  ${CANONICAL_CRON_ROOT}\n` +
      'Offending line(s):\n  ' + violations.join('\n  ')
  );
});

/* ── 2) Any cron example that IS documented names the canonical root (PERMANENT). ───────────────── */

test('every documented cPanel cron example under portal/cron uses the canonical portal cron root', () => {
  const violations = [];

  for (const rel of trackedCronScripts()) {
    const base = path.posix.basename(rel);
    const expected = `${CANONICAL_CRON_ROOT}/${base}`;

    readTracked(rel).split(/\r?\n/).forEach((line, i) => {
      for (const p of extractPaths(line)) {
        // Only a path that points at a cron SCRIPT is an execution instruction. A file that documents
        // no cron example is not forced to invent one.
        if (!/\.php$/.test(p)) continue;
        if (p !== expected) violations.push(`${rel}:${i + 1}  ->  ${p}  (expected ${expected})`);
      }
    });
  }

  assert.deepEqual(
    violations, [],
    'A cron example names a non-canonical script path:\n  ' + violations.join('\n  ')
  );
});

/* ── 3) A path can never be executable in these files (PERMANENT). ──────────────────────────────── */

test('every public_html mention under portal/cron sits on a comment line, never in executable code', () => {
  const violations = [];

  for (const rel of trackedCronScripts()) {
    readTracked(rel).split(/\r?\n/).forEach((line, i) => {
      if (line.includes('public_html') && !isCommentLine(line)) {
        violations.push(`${rel}:${i + 1}  ->  ${line.trim().slice(0, 120)}`);
      }
    });
  }

  assert.deepEqual(
    violations, [],
    'A public_html path appears OUTSIDE a comment in a cron script. These paths are operator\n' +
      'documentation only — the scripts resolve their own location with __DIR__ and must never\n' +
      'embed a deployment path in executable code:\n  ' + violations.join('\n  ')
  );
});

/* ── 4) This correction changed no executable token (THIS CHANGE SET ONLY). ─────────────────────── */

/* RETIRED 2026-08-08 (founder decision, Frankie) — the fifth stale slice-scope freeze.
 *
 * `the three corrected cron scripts change no executable PHP token vs the base revision` proved that
 * one historical correction (2026-07, base 8888f50) was COMMENT-ONLY. That correction shipped; the
 * proof is in its commit.
 *
 * What it did afterwards: its sprint marker is THIS FILE, and its base is a months-old SHA. So any
 * later edit to this guard — including widening it to accept the current EC2 cron root, which a new
 * cron script needs — opened the gate and diffed three unrelated cron scripts against a July
 * baseline they have legitimately moved past since.
 *
 * Retained: everything that asserts a durable property — that no cron script embeds a deployment
 * path in EXECUTABLE code (they resolve their own location with __DIR__), that the stale
 * split-brain root is never instructed again, and the coverage self-test that keeps this guard from
 * passing vacuously.
 */

/* ── 5) Coverage self-test — the guard must not pass vacuously. ─────────────────────────────────── */

test('the guard actually enumerates the cron scripts it claims to police (coverage self-test)', () => {
  const tracked = trackedCronScripts();

  assert.ok(
    tracked.length >= 5,
    `expected at least the 5 known Milepost cron scripts under portal/cron, enumerated ${tracked.length}. ` +
      'If the enumeration is broken every assertion above is vacuous.'
  );

  const missing = CORRECTED.filter((f) => !tracked.includes(f));
  assert.deepEqual(missing, [], `these corrected scripts are not tracked under portal/cron: ${missing.join(', ')}`);

  // The canonical root must genuinely be present, or tests 1–3 could pass on a file that documents nothing.
  const documented = tracked.filter((rel) => {
    const src = readTracked(rel);
    return src.includes(CANONICAL_CRON_ROOT) || src.includes(EC2_CRON_ROOT);
  });
  assert.deepEqual(
    tracked.filter((f) => !documented.includes(f)), [],
    'every cron script under portal/cron must document how it is scheduled, using either the '
      + 'historical HostGator root or the current EC2 root; these document neither: '
      + tracked.filter((f) => !documented.includes(f)).join(', ')
  );
});
