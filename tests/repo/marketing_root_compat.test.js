'use strict';

/**
 * MARKETING-ROOT COMPATIBILITY ARTIFACTS — guard (test-only).
 *
 * WHY. `ops/marketing-root-compat/metrics_history.php` is LIVE on the 8westit.com marketing root, but it was
 * installed as an operational step, so for a while it existed only on a server: no reviewed source, no
 * committed tests, nothing to diff a future edit against. That is the control gap this guard closes.
 *
 * WHAT IT PROTECTS
 *   1. The tracked artifact stays byte-equivalent to the value accepted in production (pinned SHA-256).
 *   2. It stays inert: no bootstrap/config/db/session/filesystem/network, zero includes, nothing echoed.
 *   3. No secret-bearing input can be forwarded, and neither host nor path can be influenced by input.
 *   4. Installing it requires an explicit bounded operational procedure (the README beside it).
 *   5. It can NEVER drift into the canonical portal release — that would ship a redirect where the real,
 *      authenticated, database-backed `portal/public/metrics_history.php` belongs.
 *
 * WHAT IT CANNOT DO. It checks the repository, not the server. It cannot prove the live file still matches;
 * that is an operational check. If production is re-installed, re-verify the live SHA-256 by hand.
 */

const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');

const DIR = 'ops/marketing-root-compat';
const ARTIFACT = `${DIR}/metrics_history.php`;
const TESTS = `${DIR}/metrics_history_test.php`;
const README = `${DIR}/README.md`;

/** The exact artifact accepted in production on 2026-07-17 (verified live == source at cutover). */
const ACCEPTED_SHA256 = '48c29bbd9c50efe2dacc2088a2999b5cd273ac82e6880a71f96e83c2119e052d';

/** The sole redirect destination. */
const DESTINATION = 'https://support.8westit.com/metrics_history.php';

/** The deployable roots the protected release ships. The artifact must never live under any of them. */
const DEPLOYABLE_ROOTS = ['portal/lib', 'portal/public', 'portal/resources', 'portal/cron'];

function git(args) {
  return execFileSync('git', args, { cwd: REPO_ROOT, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
}
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const sha256 = (rel) => require('node:crypto').createHash('sha256').update(fs.readFileSync(path.join(REPO_ROOT, rel))).digest('hex');
function phpAvailable() {
  try { execFileSync('php', ['-v'], { stdio: 'ignore' }); return true; } catch (_) { return false; }
}

/** Executable PHP tokens only — comments/whitespace stripped, line endings normalised. */
function executableTokens(rel) {
  const php = [
    '$src = stream_get_contents(STDIN);',
    '$src = str_replace("\\r\\n", "\\n", $src);',
    '$skip = [T_COMMENT => 1, T_DOC_COMMENT => 1, T_WHITESPACE => 1];',
    '$out = "";',
    'foreach (token_get_all($src) as $t) {',
    '  if (is_array($t)) { if (isset($skip[$t[0]])) continue; $out .= $t[1]; } else { $out .= $t; }',
    '}',
    'echo $out;',
  ].join('\n');
  return execFileSync('php', ['-r', php], { input: fs.readFileSync(path.join(REPO_ROOT, rel)), encoding: 'utf8' });
}

/* ── 1) Tracked, and equivalent to what production accepted. ────────────────────────────────────── */

test('the marketing-root compatibility artifact and its tests are tracked', () => {
  for (const rel of [ARTIFACT, TESTS, README]) {
    assert.strictEqual(git(['ls-files', rel]).trim(), rel, `${rel} must be tracked — the point of this guard is that a live file has a reviewed source`);
  }
});

test('the tracked artifact is byte-equivalent to the redirect accepted in production', () => {
  assert.strictEqual(
    sha256(ARTIFACT), ACCEPTED_SHA256,
    `${ARTIFACT} no longer matches the artifact accepted in production.\n` +
      'If this change is intentional, it is an OPERATIONAL change: follow the bounded procedure in the\n' +
      'README, re-verify the live file, and update ACCEPTED_SHA256 in the same commit. Never let the repo\n' +
      'and the live marketing root silently diverge.'
  );
});

/* ── 2) It must never enter the canonical portal release. ───────────────────────────────────────── */

test('the artifact lives OUTSIDE every deployable portal root', () => {
  for (const root of DEPLOYABLE_ROOTS) {
    assert.ok(!ARTIFACT.startsWith(root + '/'), `${ARTIFACT} must not live under ${root} — the protected deploy would ship it`);
  }
  assert.ok(ARTIFACT.startsWith('ops/'), 'the artifact must live under ops/, which the release never ships');

  // Nothing anywhere in ops/marketing-root-compat may be tracked under a deployable root.
  const tracked = git(['ls-files', `${DIR}/*`]).split(/\r?\n/).map((s) => s.trim()).filter(Boolean);
  const leaked = tracked.filter((f) => DEPLOYABLE_ROOTS.some((r) => f.startsWith(r + '/')));
  assert.deepEqual(leaked, [], `these compatibility files would be shipped by the deploy: ${leaked.join(', ')}`);
});

test('the canonical portal endpoint is a DIFFERENT file and is not replaced by the redirect', () => {
  // portal/public/metrics_history.php is the REAL authenticated, DB-backed endpoint. If the compatibility
  // redirect were ever copied over it, the portal would redirect to itself forever.
  const canonical = 'portal/public/metrics_history.php';
  assert.strictEqual(git(['ls-files', canonical]).trim(), canonical, 'the canonical endpoint must still be tracked');
  assert.notStrictEqual(sha256(canonical), sha256(ARTIFACT), 'the canonical endpoint must NOT be the compatibility redirect');
  const c = read(canonical);
  assert.ok(/current_user\(\)/.test(c), 'the canonical endpoint must still enforce authentication');
  assert.ok(/require_once __DIR__ \. '\/\.\.\/lib\//.test(c), 'the canonical endpoint must still load the portal lib');
});

/* ── 3) The artifact is inert, and cannot forward a secret or be steered. ───────────────────────── */

test('the destination is a fixed HTTPS constant that no input can influence', () => {
  const src = read(ARTIFACT);
  assert.ok(src.includes(DESTINATION), `${ARTIFACT} must name the canonical destination`);
  assert.ok(DESTINATION.startsWith('https://'), 'the destination must be HTTPS');

  if (!phpAvailable()) { throw new Error('php is required to verify the artifact is inert'); }
  const exec = executableTokens(ARTIFACT);

  // The destination must appear exactly once, as a literal, in EXECUTABLE code.
  assert.strictEqual(
    (exec.match(new RegExp(DESTINATION.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'g')) || []).length, 1,
    'the destination must be a single hard-coded literal in executable code'
  );
  // Nothing may pull a host/scheme/path from the request.
  const FORBIDDEN_SOURCES = [
    'HTTP_HOST', 'SERVER_NAME', 'REQUEST_URI', 'HTTP_REFERER', 'HTTP_X_FORWARDED',
    '$_SERVER', '$_POST', '$_COOKIE', '$_REQUEST', '$_FILES', '$_ENV',
  ];
  for (const src of FORBIDDEN_SOURCES) {
    assert.ok(!exec.includes(src), `executable code must not read ${src} — host/path must be uninfluenceable`);
  }
  // Only $_GET may be read at all, and only for the two allowed keys.
  assert.ok(exec.includes('$_GET'), 'the artifact reads $_GET (the only permitted request source)');
});

test('the artifact is inert: no includes, no bootstrap/config/db/session, no network, nothing echoed', () => {
  if (!phpAvailable()) { throw new Error('php is required to verify the artifact is inert'); }
  const exec = executableTokens(ARTIFACT);

  for (const f of ['bootstrap', 'config.php', 'session_start', 'PDO', 'mysqli', 'db(', '/../lib',
                   'file_get_contents', 'fopen', 'curl_', 'file_put_contents', 'exec(', 'system(', 'eval(']) {
    assert.ok(!exec.includes(f), `executable code must not contain '${f}'`);
  }

  const src = fs.readFileSync(path.join(REPO_ROOT, ARTIFACT));
  const counts = execFileSync('php', ['-r', [
    '$s = stream_get_contents(STDIN); $inc = 0; $echo = 0;',
    'foreach (token_get_all($s) as $t) {',
    '  if (!is_array($t)) continue;',
    '  if (in_array($t[0], [T_REQUIRE,T_REQUIRE_ONCE,T_INCLUDE,T_INCLUDE_ONCE], true)) $inc++;',
    '  if (in_array($t[0], [T_ECHO,T_PRINT], true)) $echo++;',
    '}',
    'echo $inc, ",", $echo;',
  ].join('\n')], { input: src, encoding: 'utf8' }).trim().split(',');
  assert.strictEqual(counts[0], '0', 'the artifact must perform ZERO includes/requires');
  assert.strictEqual(counts[1], '0', 'the artifact must echo/print NOTHING (nothing may be reflected)');
});

test('only a positive-integer id and a whitelisted range survive — a secret-bearing param cannot be forwarded', () => {
  if (!phpAvailable()) { throw new Error('php is required to exercise the artifact'); }
  // Exercise the pure function directly; assert the built URL, never a live request.
  const probe = [
    'require ' + JSON.stringify(path.join(REPO_ROOT, ARTIFACT)) + ';',
    '$cases = [',
    '  ["bare", []],',
    '  ["secret-bearing", ["id" => "5", "token" => "SUPERSECRET", "api_key" => "SUPERSECRET"]],',
    '  ["open-redirect", ["url" => "https://evil.example", "host" => "evil.example"]],',
    '  ["bad-id", ["id" => "0"]],',
    '  ["bad-range", ["range" => "30d"]],',
    '  ["good", ["id" => "9", "range" => "7d"]],',
    '  ["ordering", ["range" => "6h", "id" => "3"]],',
    '];',
    'foreach ($cases as [$n, $g]) { echo $n, "\\t", mp_metrics_history_target($g), "\\n"; }',
  ].join('\n');
  const out = execFileSync('php', ['-r', probe], { encoding: 'utf8' }).trim().split('\n')
    .reduce((acc, l) => { const [k, v] = l.split('\t'); acc[k] = v; return acc; }, {});

  assert.strictEqual(out['bare'], DESTINATION, 'a bare request must go to the destination with no query');
  assert.strictEqual(out['secret-bearing'], `${DESTINATION}?id=5`, 'a secret-bearing parameter must be DISCARDED, not forwarded');
  assert.ok(!/SUPERSECRET/.test(out['secret-bearing']), 'no secret-bearing input may ever reach the Location header');
  assert.strictEqual(out['open-redirect'], DESTINATION, 'an open-redirect attempt must be dropped entirely');
  assert.ok(!/evil\.example/.test(out['open-redirect']), 'input must never be reflected into the destination');
  assert.strictEqual(out['bad-id'], DESTINATION, 'id=0 must be dropped');
  assert.strictEqual(out['bad-range'], DESTINATION, 'range=30d must be dropped');
  assert.strictEqual(out['good'], `${DESTINATION}?id=9&range=7d`, 'valid id+range must be preserved exactly');
  assert.strictEqual(out['ordering'], `${DESTINATION}?id=3&range=6h`, 'ordering must be deterministic: id then range');
});

test('the committed hermetic suite passes (46 checks)', () => {
  if (!phpAvailable()) { throw new Error('php is required to run the hermetic suite'); }
  const out = execFileSync('php', [path.join(REPO_ROOT, TESTS)], { encoding: 'utf8' });
  assert.ok(/ALL HERMETIC REDIRECT TESTS PASSED/.test(out), `the hermetic suite must pass:\n${out.slice(-400)}`);
  const m = out.match(/pass=(\d+) fail=(\d+)/);
  assert.ok(m, 'the suite must report a pass/fail tally');
  assert.strictEqual(m[2], '0', 'zero hermetic failures');
  assert.ok(Number(m[1]) >= 46, `expected at least 46 hermetic checks, got ${m[1]} — coverage must not silently shrink`);
});

/* ── 4) Installation requires an explicit bounded operational procedure. ────────────────────────── */

test('a bounded operational installation procedure is documented, and is not a deploy', () => {
  const r = read(README);
  for (const [needle, why] of [
    ['Bounded operational installation procedure', 'the procedure must be titled and findable'],
    ['Nothing here is deployed by the protected Phase 1E workflow', 'it must state the deploy does NOT install it'],
    ['atomically', 'the install must be atomic'],
    ['Rollback', 'a rollback must be documented'],
    ['mode-700', 'the backup location must be private'],
  ]) {
    assert.ok(r.includes(needle), `${README} must document: ${why}`);
  }
  assert.ok(/marketing/i.test(r) && /not.*portal|NOT part of the Milepost portal/i.test(r),
    'the README must classify the artifact as a MARKETING-root file, not a portal file');
});

/* ── 5) Coverage self-test. ─────────────────────────────────────────────────────────────────────── */

test('the guard is non-vacuous (coverage self-test)', () => {
  assert.ok(phpAvailable(), 'php must be available or every inertness assertion here is vacuous');
  const exec = executableTokens(ARTIFACT);
  assert.ok(exec.length > 200, 'the token extractor returned suspiciously little — assertions would be vacuous');
  assert.ok(exec.includes('mp_metrics_history_target'), 'the pure function under test must exist in executable code');
  // The comment-stripper must genuinely strip: the artifact is comment-heavy by design.
  const raw = read(ARTIFACT);
  assert.ok(raw.length > exec.length + 500, 'the artifact should carry substantial rationale comments that are stripped');
  assert.ok(/bootstrap/.test(raw) && !/bootstrap/.test(exec),
    'the rationale comments mention bootstrap while the code does not — proving the scan is token-based, not textual');
});
