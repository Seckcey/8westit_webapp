'use strict';

/**
 * SCRIPT LIBRARY v1.1 — BUILT-IN SCRIPT CATALOG GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job (no workflow change).
 * It proves, without a database, a network, production, or Mission Control:
 *
 *   1. the hermetic catalog PHP test passes (and in CI its DB import section actually ran — no silent skip);
 *   2. the catalog lib is import-only: every prepared statement targets the `scripts` table, the machinery
 *      never references is_enabled / script_schedules / automations / jobs, and it never calls a
 *      dispatch/toggle/enable function — importing can only ever create inert library rows;
 *   3. the one DB function takes its PDO as a parameter and the lib itself never calls db() — the catalog
 *      definition and every other helper are pure;
 *   4. imported provenance is honest: generated_by_ai=0 and ai_review_status='none' are literals in the
 *      SQL (a catalog import can never masquerade as, or overwrite the review state of, an AI script —
 *      the AI-name-conflict refusal is proven behaviourally by the PHP test);
 *   5. the import page is admin-only BEFORE any data gathering, CSRF-checks every POST, supports only the
 *      'import' action, redirects after POST (PRG), and contains no enable/schedule/run/dispatch control;
 *   6. the Automatic Fixes hub's POST action set is UNCHANGED by this slice (the catalog page adds a
 *      nav link only — the standing 4A.5 guard pins the exact action set, re-asserted here);
 *   7. the catalog doc is honest: import activates nothing, no migration is required, and the Phase 4A
 *      posture (nothing production-ready, gates OFF) is restated, free of secrets/IPs.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }

const LIB_REL = 'portal/lib/script_catalog.php';
const PAGE_REL = 'portal/public/script_catalog.php';
const PHP_TEST_REL = 'portal/tests/script_catalog_test.php';
const DOC_REL = 'docs/SCRIPT_LIBRARY_V1_CATALOG.md';

const LIB = readN(LIB_REL);
const PAGE = readN(PAGE_REL);

/** Strip PHP block and line comments, so prose that merely NAMES a table/function is not read as code. */
function stripPhpComments(src) {
  return src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

/**
 * Every SQL string the import machinery prepares.
 *
 * Matches BOTH shapes: a raw `$pdo->prepare('…')` and the Phase 7 tenancy-seam call
 * `tenant_prepare($pdo, '…')`. `scripts` is a tenant-scoped table, so the import was routed through
 * the seam on 2026-08-09 — and a pattern that only knew the raw shape would have found ZERO
 * statements and silently vacated every invariant below it. Broadening what this FINDS never
 * broadens what the callers ASSERT; each keeps its own `stmts.length >= 2` floor so a future rename
 * that hides the statements again fails loudly instead of passing on an empty list.
 */
function preparedStatements(src) {
  const re = /(?:->\s*prepare|\btenant_prepare)\s*\(\s*(?:\$\w+\s*,\s*)?(['"])([\s\S]*?)\1/g;
  return [...src.matchAll(re)].map((x) => x[2]);
}

/** The lib code BELOW the catalog definition (helpers + import machinery). The PowerShell bodies inside
 *  mp_builtin_script_catalog() legitimately contain words like "jobs"; the boundary invariants apply to
 *  the machinery that touches the database. */
function machinery() {
  const src = stripPhpComments(LIB);
  const i = src.indexOf('function mp_catalog_validate');
  assert.ok(i >= 0, 'mp_catalog_validate() must exist in the lib');
  return src.slice(i);
}

/* ── 1. The hermetic behavioural proof. ───────────────────────────────────────────────────────────── */

test('the catalog PHP test passes (CI must exercise the DB import section)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8', env: { ...process.env } });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the catalog behavioural test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`catalog PHP test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /ALL \d+ ASSERTIONS PASSED/, stdout);
  if (IN_CI) {
    assert.ok(!/pdo_sqlite unavailable/.test(stdout),
      'in CI the import-path (SQLite) section must actually run — a skipped DB test protects nothing');
  }
});

/* ── 2 + 3 + 4. The lib is import-only, pure except one parameterized-PDO function, honest provenance. ─ */

test('every prepared statement targets ONLY the scripts table', () => {
  const m = machinery();
  const stmts = preparedStatements(m);
  assert.ok(stmts.length >= 2, 'the import machinery must prepare its INSERT and UPDATE');
  for (const sql of stmts) {
    assert.match(sql, /^\s*(INSERT\s+INTO\s+scripts\b|UPDATE\s+scripts\b)/i,
      `a prepared statement targets something other than the scripts table:\n${sql}`);
  }
});

test('the machinery never references activation/dispatch surfaces', () => {
  const m = machinery();
  for (const bad of ['is_enabled', 'script_schedules', 'automations']) {
    assert.ok(!m.toLowerCase().includes(bad), `the import machinery must never reference ${bad}`);
  }
  assert.ok(!/\bjobs\b/i.test(m), 'the import machinery must never reference the jobs table');
  for (const fn of ['script_run_on_agent', 'mp_enqueue', 'set_enabled', 'schedule_save', 'automation_save']) {
    assert.ok(!stripPhpComments(LIB).includes(fn), `the lib must never call ${fn}`);
  }
});

test('the lib is pure except one parameterized-PDO import function', () => {
  const code = stripPhpComments(LIB);
  assert.ok(!/\bdb\s*\(\s*\)/.test(code), 'the lib must never call db() — the import PDO is a parameter');
  assert.match(code, /function mp_catalog_import\(PDO \$pdo/, 'mp_catalog_import must take its PDO explicitly');
  for (const io of [/\bcurl_/i, /file_put_contents/, /\bfopen\s*\(/, /\bmail\s*\(/, /\bexec\s*\(/, /shell_exec/, /proc_open/]) {
    assert.ok(!io.test(code), `the lib must not perform I/O beyond the injected PDO (${io})`);
  }
});

test('imported provenance is pinned human-authored in the SQL itself', () => {
  const m = machinery();
  const stmts = preparedStatements(m);
  assert.ok(stmts.length >= 2, 'the provenance pins are vacuous unless both statements were found');
  for (const sql of stmts.filter((s) => /generated_by_ai/i.test(s))) {
    assert.match(sql, /generated_by_ai\s*(=\s*0|,)/i, 'generated_by_ai must be the literal 0');
    assert.match(sql, /ai_review_status\s*(=\s*\\?'none\\?'|,)/i, "ai_review_status must be the literal 'none'");
    assert.ok(!/\?\s*,\s*\?\s*\)\s*ON\s+DUPLICATE/i.test(sql), 'no upsert tricks — create and update are explicit paths');
  }
  // Concatenated across both statements, the literals must be present (never bound parameters).
  const all = stmts.join('\n');
  assert.match(all, /generated_by_ai.*0/is, 'the INSERT must pin generated_by_ai=0');
  assert.match(all, /generated_by_ai\s*=\s*0/i, 'the UPDATE must re-assert generated_by_ai=0');
});

/* ── 5. The import page: admin-first, CSRF, single action, PRG, no activation control. ────────────── */

test('the page authenticates admin-only BEFORE gathering data', () => {
  const iAuth = PAGE.indexOf('require_admin(');
  assert.ok(iAuth >= 0, 'the page must call require_admin()');
  for (const gather of ['mp_builtin_script_catalog(', 'db()', '$_POST']) {
    const iG = PAGE.indexOf(gather);
    if (iG >= 0) assert.ok(iAuth < iG, `require_admin() must precede ${gather}`);
  }
  assert.match(PAGE, /enforce_https\s*\(\s*\)/, 'the page must enforce HTTPS');
});

test('every POST is CSRF-checked, only "import" exists, and PRG follows', () => {
  assert.match(PAGE, /REQUEST_METHOD.*===\s*'POST'/s, 'the POST branch must exist');
  const postIdx = PAGE.indexOf("'POST'");
  const csrfIdx = PAGE.indexOf('csrf_check(');
  assert.ok(csrfIdx > postIdx && csrfIdx >= 0, 'csrf_check() must run inside the POST branch');
  const actions = [...PAGE.matchAll(/name="action"\s+value="([a-z_]+)"/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(actions)], ['import'], 'the page must carry exactly one POST action: import');
  assert.match(PAGE, /header\s*\(\s*'Location:\s*script_catalog\.php'\s*\)/, 'POST must redirect (PRG)');
});

test('the page contains no enable/schedule/run/dispatch control', () => {
  const code = stripPhpComments(PAGE);
  for (const bad of ['is_enabled', 'set_enabled', 'script_run_on_agent', 'mp_enqueue', 'schedule_save',
    'automation_save', 'ai_generate', 'ai_analyze']) {
    assert.ok(!code.includes(bad), `the page must not reference ${bad}`);
  }
  for (const net of [/fetch\s*\(/, /XMLHttpRequest/, /navigator\.sendBeacon/, /\bwebsocket/i]) {
    assert.ok(!net.test(PAGE), `the page must make no JS network call (${net})`);
  }
});

/* ── 6. The hub POST action set is unchanged (nav link only). ─────────────────────────────────────── */

test('the Automatic Fixes hub POST action set is unchanged by the catalog slice', () => {
  const HUB = readN('portal/public/automation.php');
  const actions = [...HUB.matchAll(/name="action"\s+value="([a-z_]+)"/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(actions)].sort(), ['automation_delete', 'automation_save', 'automation_toggle',
    'playbook_add', 'schedule_delete', 'schedule_save', 'schedule_toggle', 'script_delete', 'script_save'],
    'the hub must not gain or lose a POST action for the catalog slice');
  assert.match(HUB, /href="script_catalog\.php"/, 'the hub must link to the catalog page (nav link only)');
});

/* ── 7. Doc honesty. ──────────────────────────────────────────────────────────────────────────────── */

test('the catalog doc exists and is honest about what import does NOT do', () => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, DOC_REL)), `${DOC_REL} must exist`);
  const doc = readN(DOC_REL).toLowerCase();
  for (const phrase of ['activates nothing', 'no migration', 'no automation is production-ready']) {
    assert.ok(doc.includes(phrase), `the doc must state "${phrase}"`);
  }
  assert.ok(!/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/.test(doc.replace(/\b\d+\.\d+\.\d+\b/g, '')),
    'the doc must contain no IP addresses');
  assert.ok(!/[0-9a-f]{64}/.test(doc), 'the doc must contain no 64-hex secret-shaped strings');
});
