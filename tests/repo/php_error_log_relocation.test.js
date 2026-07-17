'use strict';

/**
 * PHP ERROR-LOG RELOCATION — systemic fix (test-only).
 *
 * WHY. cPanel's system php.ini ships `error_log = error_log` — a RELATIVE filename — so PHP writes its log
 * into the erroring script's own directory. On 2026-07-17 one transient PDOException in
 * public/api/heartbeat.php created `public/api/error_log`; the protected deploy flagged it as UNEXPECTED
 * drift and refused, in BOTH audit mode (remote_apply.sh:178) and deploy mode (remote_apply.sh:313/316).
 * A single uncaught error thus blocked every future portal deployment.
 *
 * THE FIX is `portal/public/.user.ini`, tracked. Measured on the live host: the web SAPI is LiteSpeed
 * (LSAPI) and DOCUMENT_ROOT is exactly `portal/public`, so PHP reads that file before any application code
 * runs. Rejected on evidence: the system php.ini is cPanel-owned; a `~/php.ini` is ignored by this host's
 * LSAPI *and* CLI; `public/.htaccess` is tracked, so editing it would itself be drift.
 *
 * It is TRACKED deliberately. `portal/public` is inside the deploy-policed tree, so an untracked .user.ini
 * would recreate the very drift being removed. Tracked, the deploy installs it and the audit baseline
 * contains it — it can never become drift.
 *
 * WHAT THIS GUARD CANNOT DO. It is static. It cannot prove the live web SAPI honours the file, that the CLI
 * `-d` flags are present in the live crontab, or that no error_log has reappeared on the server — those are
 * operational checks performed at cutover against the running host.
 */

const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');

/** The tracked per-directory INI. Lives in DOCUMENT_ROOT (verified on the live host). */
const USER_INI = 'portal/public/.user.ini';

/** The sole approved destination — outside public_html and outside the portal tree. */
const EXTERNAL_LOG = '/home1/qygiabte/php-runtime-logs/php-error.log';

/** Exactly these three directives, exactly these values. Nothing else may appear. */
const APPROVED = Object.freeze({
  log_errors: 'On',
  display_errors: 'Off',
  error_log: EXTERNAL_LOG,
});

/** The deployable roots the release ships and the audit polices. */
const DEPLOYABLE_ROOTS = ['lib', 'public', 'resources', 'cron'];

function git(args) {
  return execFileSync('git', args, { cwd: REPO_ROOT, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
}
function readRepo(rel) {
  return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
}

/** Parse INI directives, ignoring `;`/`#` comments and blank lines. Returns [{n, key, value}]. */
function directives(text) {
  const out = [];
  text.split(/\r?\n/).forEach((line, i) => {
    const s = line.trim();
    if (s === '' || s.startsWith(';') || s.startsWith('#')) return;
    const m = s.match(/^([A-Za-z0-9_.]+)\s*=\s*(.*)$/);
    if (!m) { out.push({ n: i + 1, key: null, value: s }); return; }
    out.push({ n: i + 1, key: m[1], value: m[2].trim().replace(/^"(.*)"$/, '$1') });
  });
  return out;
}

/* ── 1) The file exists and is tracked. ─────────────────────────────────────────────────────────── */

test('the PHP error-log relocation .user.ini is tracked in the repository', () => {
  const tracked = git(['ls-files', USER_INI]).trim();
  assert.strictEqual(
    tracked, USER_INI,
    `${USER_INI} must be TRACKED. Untracked, it would live inside the deploy-policed tree and register as ` +
      'UNEXPECTED drift — recreating the exact failure it exists to fix.'
  );
  assert.ok(fs.existsSync(path.join(REPO_ROOT, USER_INI)), `${USER_INI} is missing from the working tree`);
});

/* ── 2) It declares EXACTLY the three approved directives. ──────────────────────────────────────── */

test('the .user.ini declares exactly the three approved directives and nothing else', () => {
  const parsed = directives(readRepo(USER_INI));

  const malformed = parsed.filter((d) => d.key === null);
  assert.deepEqual(
    malformed.map((d) => `line ${d.n}: ${d.value.slice(0, 60)}`), [],
    'every non-comment line must be a `key = value` directive'
  );

  const keys = parsed.map((d) => d.key);
  assert.deepEqual(
    [...keys].sort(), Object.keys(APPROVED).sort(),
    `${USER_INI} must declare EXACTLY these directives: ${Object.keys(APPROVED).join(', ')} — found: ${keys.join(', ')}`
  );

  assert.strictEqual(new Set(keys).size, keys.length, 'a directive is declared more than once');

  for (const d of parsed) {
    assert.strictEqual(
      d.value, APPROVED[d.key],
      `${USER_INI}:${d.n} — ${d.key} must be exactly "${APPROVED[d.key]}", found "${d.value}"`
    );
  }
});

/* ── 3) No secret, credential, or other environment-specific value. ─────────────────────────────── */

test('the .user.ini carries no secret, credential, or database identity', () => {
  const text = readRepo(USER_INI);
  const parsed = directives(text);

  // (a) DIRECTIVE VALUES. The only absolute path any directive may carry is the approved destination.
  // Scoped to values on purpose: the rationale comments legitimately cite other paths (the offending
  // public/api/error_log, remote_apply.sh, the rejected ~/php.ini) and must stay readable.
  const valuePaths = parsed.flatMap((d) => (d.value.match(/\/[A-Za-z0-9_./-]{4,}/g) || []));
  const unexpected = [...new Set(valuePaths)].filter((p) => p !== EXTERNAL_LOG);
  assert.deepEqual(
    unexpected, [],
    `the only absolute path any directive may carry is ${EXTERNAL_LOG}; found: ${unexpected.join(', ')}`
  );

  // (b) A credential-shaped LITERAL must not appear anywhere, comments included. Directive NAMES need no
  // separate check — the exact-key-set assertion above already makes any other directive impossible.
  const SECRET_SHAPES = [
    [/\b(pass(word|wd)?|secret|api[_-]?key|token|private[_-]?key)\s*[:=]\s*\S/i, 'assigned credential'],
    [/\b[A-Za-z0-9+/]{40,}={0,2}\b/, 'long base64-like blob'],
    [/\b[0-9a-f]{32,}\b/i, 'long hex blob'],
    [/\bmysql:\/\/|\b[A-Za-z0-9._-]+:[^@\s]+@[A-Za-z0-9.-]+/, 'DSN / user:pass@host'],
    [/-----BEGIN [A-Z ]*PRIVATE KEY-----/, 'private key block'],
  ];
  const leaks = SECRET_SHAPES.filter(([re]) => re.test(text)).map(([, label]) => label);
  assert.deepEqual(
    leaks, [],
    `${USER_INI} must never contain a credential-shaped literal (found: ${leaks.join(', ')}). It is a ` +
      'deployed, tracked file: everything in it is public to anyone who can read the repository.'
  );
});

/* ── 4) The destination is genuinely outside every public and deployable tree. ──────────────────── */

test('the external log destination is outside public_html and outside the portal tree', () => {
  assert.ok(EXTERNAL_LOG.startsWith('/'), 'the destination must be an ABSOLUTE path — a relative one is the original bug');
  assert.ok(!EXTERNAL_LOG.includes('/public_html/'), 'the destination must not be inside public_html — it would be web-reachable');
  assert.ok(!EXTERNAL_LOG.includes('/webapp/portal'), 'the destination must not be inside the portal tree — it would be deploy drift');
  for (const d of DEPLOYABLE_ROOTS) {
    assert.ok(!EXTERNAL_LOG.includes(`/portal/${d}/`), `the destination must not be inside the deployable directory ${d}/`);
  }
  assert.strictEqual(directives(readRepo(USER_INI)).find((x) => x.key === 'error_log').value, EXTERNAL_LOG);
});

/* ── 5) It is carried by the protected deploy package. ──────────────────────────────────────────── */

test('the .user.ini is inside a deployable root and ships as a normal regular blob', () => {
  const rel = USER_INI.replace(/^portal\//, '');
  const root = rel.split('/')[0];
  assert.ok(
    DEPLOYABLE_ROOTS.includes(root),
    `${USER_INI} must live under one of the deployable roots (${DEPLOYABLE_ROOTS.join(', ')}) or the deploy would never install it`
  );

  // build_release.sh ships GIT-TRACKED files only and fails closed on any non-regular blob mode
  // (symlink/gitlink). Assert git records a normal regular blob.
  const mode = git(['ls-files', '-s', USER_INI]).trim().split(/\s+/)[0];
  assert.ok(
    mode === '100644' || mode === '100755',
    `${USER_INI} must be a normal regular blob (100644/100755) — build_release.sh fails closed otherwise; got ${mode}`
  );

  // Dotfiles genuinely ship: .htaccess files under the deployable roots are already tracked and are part
  // of the live audit baseline. If that ever stopped being true, this guard's premise would be void.
  const dotfiles = git(['ls-files', 'portal/lib/.htaccess', 'portal/public/.htaccess']).trim().split(/\r?\n/).filter(Boolean);
  assert.ok(
    dotfiles.includes('portal/public/.htaccess'),
    'expected tracked dotfiles under the deployable roots — the premise that the deploy carries dotfiles must hold'
  );
});

/* ── 6) The deployment drift gate is NOT weakened, and never learns to ignore error_log. ────────── */

test('the deploy drift gate still refuses on ANY discrepancy, in both audit and deploy mode', () => {
  const apply = readRepo('tools/deploy/remote_apply.sh');

  // Audit mode must still die on a non-zero discrepancy count.
  assert.ok(
    /AUDIT found \$DISC discrepancy/.test(apply),
    'audit mode must still fail on any discrepancy — the drift gate must not be weakened'
  );
  // Deploy mode must still refuse on a non-zero discrepancy count. Both call sites must survive.
  const refusals = (apply.match(/\[\[ "\$MP_DISC" -eq 0 \]\] \|\| fail_deploy/g) || []).length;
  assert.ok(
    refusals >= 2,
    `deploy mode must still refuse on drift at BOTH the state-matches and no-state call sites; found ${refusals}`
  );
  // The baseline walk must still flag unknown files.
  assert.ok(/mp_log "UNEXPECTED \$app"/.test(apply), 'the baseline walk must still report UNEXPECTED files');
});

test('nothing teaches the drift gate or the release builder to ignore error_log or .user.ini', () => {
  const offenders = [];
  for (const rel of ['tools/deploy/remote_apply.sh', 'tools/deploy/build_release.sh', 'tools/deploy/lib.sh']) {
    const text = readRepo(rel);
    text.split(/\r?\n/).forEach((line, i) => {
      // An exclusion would look like a skip/ignore/prune/continue keyed on these names.
      if (/error_log|\.user\.ini/.test(line) && /(exclude|ignore|skip|prune|--exclude|continue)/i.test(line)) {
        offenders.push(`${rel}:${i + 1}  ->  ${line.trim().slice(0, 110)}`);
      }
    });
  }
  assert.deepEqual(
    offenders, [],
    'The fix is to STOP PHP writing into the tree — never to blind the gate. An exclusion here would let a\n' +
      'real unexpected file hide behind the allowance:\n  ' + offenders.join('\n  ')
  );
});

/* ── 7) Coverage self-test. ─────────────────────────────────────────────────────────────────────── */

test('the relocation guard is non-vacuous (coverage self-test)', () => {
  const parsed = directives(readRepo(USER_INI));
  assert.strictEqual(parsed.length, 3, 'expected exactly 3 parsed directives — if parsing broke, the assertions above are vacuous');

  // The parser must actually ignore comments: the file is deliberately comment-heavy.
  const raw = readRepo(USER_INI).split(/\r?\n/);
  assert.ok(raw.filter((l) => l.trim().startsWith(';')).length >= 5, 'expected the rationale comments to be present');

  // And it must genuinely reject a bad file, or test 2 proves nothing.
  assert.deepEqual(directives('; c\n\nlog_errors = On\n').map((d) => [d.key, d.value]), [['log_errors', 'On']]);
  assert.strictEqual(directives('bogus line\n')[0].key, null, 'the parser must flag a malformed line');
});
