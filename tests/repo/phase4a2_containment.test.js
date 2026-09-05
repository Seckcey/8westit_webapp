'use strict';

/**
 * PHASE 4A.2 — AUTOMATION EXECUTION CONTAINMENT GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job (no workflow change).
 * It proves, without a database, a network, production, or Mission Control:
 *
 *   1. the hermetic PHP containment test passes, and never touches the checkout's real config.php;
 *   2. the scheduled-script master gate exists, is DEFAULT-OFF in config.sample.php, and is documented as a
 *      release requiring approval;
 *   3. cron/script_dispatch.php checks that gate BEFORE it ever calls db();
 *   4. neither save path can activate: new rows are forced OFF and an edit never writes is_enabled;
 *   5. both toggles consult the master gate BEFORE mutating, use an ATOMIC conditional update, and return a
 *      truthful ok/changed/error result distinguishing a real transition from a confirmed same-state no-op;
 *   6. the page audits ONLY a transition that actually happened (ok AND changed); a same-state request gets
 *      truthful "already / no change" copy and NO audit entry, and failures are reported honestly;
 *   7. the editors carry no enabled control, Turn on confirms, Turn off does not;
 *   8. the event engine (matching / cooldown / cap / reservation / dispatch) is BYTE-IDENTICAL;
 *   9. no migration, schema, agent, installer, real-time, Mission Control, or deployment-infrastructure file
 *      is touched, and PR #9's files do not appear in this sprint's diff.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles, withCheckoutConfigLock } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) {
  return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
}
/** Normalize line endings so a CRLF (Windows) checkout hashes and matches identically to a LF one. */
function readN(rel) {
  return read(rel).replace(/\r\n/g, '\n');
}

const SCRIPTS = readN('portal/lib/scripts.php');
const LIB = readN('portal/lib/automation.php');
const PAGE = readN('portal/public/automation.php');
const CRON = readN('portal/cron/script_dispatch.php');
const SAMPLE = readN('portal/config/config.sample.php');

const PHP_TEST_REL = 'portal/tests/phase4a2_containment_test.php';
const CHECKOUT_CFG = path.join(REPO_ROOT, 'portal/config/config.php');

test('automation scope names cannot close the inline script element', (t) => {
  const encoding = PAGE.match(/var SCOPES = <\?= json_encode\(\$scopes, ([A-Z_| ]+)\) \?>;/);
  assert.ok(encoding, 'scope data must use an explicit inline-script JSON encoding');
  for (const flag of ['JSON_HEX_TAG', 'JSON_HEX_AMP', 'JSON_HEX_APOS', 'JSON_HEX_QUOT']) {
    assert.ok(encoding[1].split('|').map(s => s.trim()).includes(flag), `${flag} must protect saved scope names`);
  }
  const scope = { clients: [{ id: 7, name: '</script><script>alert("name")</script>&\' office' }] };
  let encoded;
  try {
    encoded = execFileSync('php', ['-r',
      `$scopes = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR); echo json_encode($scopes, ${encoding[1]});`],
    { cwd: REPO_ROOT, encoding: 'utf8', input: JSON.stringify(scope) });
  } catch (e) {
    if (e && e.code === 'ENOENT' && !IN_CI) return t.skip('php CLI not available locally');
    assert.fail(`PHP scope encoding failed: ${e.stderr || e.message}`);
  }
  assert.doesNotMatch(encoded, /[<>&]/, 'stored names must not become HTML or close the script');
  assert.deepEqual(JSON.parse(encoded), scope, 'encoding must preserve the original names for safe textContent use');
});

function sha256(s) {
  return crypto.createHash('sha256').update(s).digest('hex');
}
function sha256File(p) {
  return crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex');
}

/**
 * Extract a PHP function: from `function NAME(` through the first line that is exactly `}`. Deliberately
 * excludes surrounding docblocks, so a comment edit above or below a function cannot masquerade as a change
 * to its code — or hide one.
 */
/** Strip PHP block and line comments, so prose that merely NAMES a table/column is not read as code. */
function stripPhpComments(src) {
  return src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

function phpFunction(src, name) {
  const i = src.indexOf(`function ${name}(`);
  assert.ok(i >= 0, `function ${name}() must exist`);
  const end = src.indexOf('\n}\n', i);
  assert.ok(end >= 0, `function ${name}() must terminate`);
  return src.slice(i, end + 3);
}

/** Run the hermetic PHP containment test. Fail-closed in CI; skip locally when php is absent. */
function runPhpContainment(t) {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the containment behavioral test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP containment test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}

function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. The behavioral proof, and its hermeticity ─────────────────────────────────────────────────── */

// Both CHECKOUT_CFG-observing tests hold the cross-process sentinel lock: the readiness guard's
// twin tests use the SAME path from a parallel node:test process, and an unserialized overlap
// flakes innocent PRs (see withCheckoutConfigLock in _helpers.js).
test('the PHP containment test passes and is hermetic (temp fixture outside the checkout)', (t) => withCheckoutConfigLock(() => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  const r = runPhpContainment(t);
  if (r.skipped) return;

  assert.match(r.stdout, /PHASE 4A\.2 CONTAINMENT TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot, 'the test must report its MP_TEMP_ROOT fixture path');
  assert.ok(outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p4a2-[0-9a-f]+$/i, `the fixture must use the mp-p4a2- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
  assert.ok(!fs.existsSync(CHECKOUT_CFG), 'the PHP test must not create/leave a checkout config.php');
}));

test('the PHP containment test never reads, modifies, or deletes a checkout config.php (sentinel)', (t) => withCheckoutConfigLock(() => {
  if (fs.existsSync(CHECKOUT_CFG)) {
    // A real local config exists — never touch it. Hash-guard it read-only instead.
    const before = sha256File(CHECKOUT_CFG);
    const r = runPhpContainment(t);
    if (r.skipped) return;
    assert.match(r.stdout, /PHASE 4A\.2 CONTAINMENT TESTS PASSED/, r.stdout);
    assert.ok(fs.existsSync(CHECKOUT_CFG), 'a pre-existing config.php must still exist after the test');
    assert.equal(sha256File(CHECKOUT_CFG), before, 'the test must not modify a pre-existing config.php');
    return;
  }
  const sentinel = '<?php /* SENTINEL - harmless, not a real config, must remain byte-identical */ return array("mp_sentinel" => "keep");\n';
  const sentinelHash = sha256(sentinel);
  fs.writeFileSync(CHECKOUT_CFG, sentinel);
  try {
    const r = runPhpContainment(t);
    if (r.skipped) return;
    assert.match(r.stdout, /PHASE 4A\.2 CONTAINMENT TESTS PASSED/, r.stdout);
    assert.ok(fs.existsSync(CHECKOUT_CFG), 'the sentinel config.php must not be deleted by the test');
    assert.equal(sha256File(CHECKOUT_CFG), sentinelHash, 'the sentinel config.php must be byte-identical');
    assert.ok(r.tempRoot && !fs.existsSync(r.tempRoot), 'the temp fixture must be cleaned up');
  } finally {
    if (fs.existsSync(CHECKOUT_CFG) && sha256File(CHECKOUT_CFG) === sentinelHash) fs.unlinkSync(CHECKOUT_CFG);
  }
}));

test('the PHP containment test source is hermetic and stubs no database', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /sys_get_temp_dir\s*\(/, 'must build its fixture under the OS temp dir');
  assert.match(SRC, /mp-p4a2-/, 'must use a unique fixture prefix');
  assert.match(SRC, /register_shutdown_function/, 'must register cleanup immediately');
  assert.match(SRC, /is_link\s*\(/, 'cleanup must not follow symlinked targets');
  assert.ok(!/dirname\(__DIR__\)\s*\.\s*['"]\/config/.test(SRC), 'must not construct the checkout config path');
  // The fixture DB must be unreachable — that is what makes "the gate runs before db()" provable — and the
  // test must never stub db() away (which would prove nothing).
  assert.match(SRC, /127\.0\.0\.1/, 'the fixture DB must point at an unreachable local endpoint');
  assert.ok(!/function\s+db\s*\(/.test(SRC), 'the test must not stub db() — the real call path must be exercised');
});

/* ── 2. The scheduled-script master gate: exists, DEFAULT OFF, documented as a release ────────────── */

test('config.sample.php ships automation.scheduled_enabled DEFAULT OFF alongside automation.enabled', () => {
  assert.match(SAMPLE, /'automation'\s*=>\s*\[/, 'the automation section must exist');
  assert.match(SAMPLE, /'enabled'\s*=>\s*false/, 'automation.enabled must default to false');
  assert.match(SAMPLE, /'scheduled_enabled'\s*=>\s*false/, 'automation.scheduled_enabled must default to false');
  // Never shipped on.
  assert.doesNotMatch(SAMPLE, /'scheduled_enabled'\s*=>\s*true/, 'the sample must never ship the gate on');
  // Documented as an approval-gated release.
  const sec = SAMPLE.slice(SAMPLE.indexOf('Automation & self-healing'), SAMPLE.indexOf("'ai' =>"));
  assert.match(sec, /release/i, 'the sample must say turning a gate on is a release');
  assert.match(sec, /approval|Mary|Frankie/i, 'the sample must say enabling requires approval');
});

test('scheduled_scripts_enabled() is pure, fail-closed, and independent of automation.enabled', () => {
  const fn = phpFunction(SCRIPTS, 'scheduled_scripts_enabled');
  assert.match(fn, /scheduled_enabled/, 'it must read the scheduled_enabled key');
  assert.match(fn, /is_array\s*\(/, 'a malformed (non-array) section must fail closed');
  assert.match(fn, /!empty\s*\(/, 'a missing/falsey value must fail closed');
  // It must NOT fall back to the event gate — the two gates are independent.
  assert.ok(!/\$section\['enabled'\]/.test(fn), 'the scheduled gate must not read automation.enabled');
  // Pure: no DB, no network.
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /curl_/, /file_get_contents/]) {
    assert.doesNotMatch(fn, forbidden, `the gate helper must be pure — no ${forbidden}`);
  }
});

/* ── 3. The dispatcher checks the gate BEFORE it touches the database ─────────────────────────────── */

test('cron/script_dispatch.php gates before db(), and exits 0 without any database access', () => {
  const gateAt = CRON.search(/if\s*\(\s*!\s*scheduled_scripts_enabled\s*\(\s*\)\s*\)/);
  const dbAt = CRON.search(/\bdb\s*\(\s*\)/);
  const requireAt = CRON.indexOf("require_once __DIR__ . '/../lib/scripts.php'");

  assert.ok(gateAt >= 0, 'the dispatcher must check scheduled_scripts_enabled()');
  assert.ok(dbAt >= 0, 'the dispatcher still calls db() when the gate is on');
  assert.ok(requireAt >= 0, 'the dispatcher must load the scripts library');
  assert.ok(gateAt > requireAt, 'the gate must come after the library is loaded');
  assert.ok(gateAt < dbAt, 'the gate MUST be checked BEFORE db() is ever called');

  // Nothing that touches data may precede the gate. Comments are stripped first: a comment that NAMES a
  // column ("stamps no last_run_at") is documentation, not database access, and must not trip this check.
  const beforeGate = stripPhpComments(CRON.slice(0, gateAt));
  for (const forbidden of [/\bdb\s*\(/, /script_schedules/, /->query\(/, /->prepare\(/, /last_run_at/, /script_run_on_agent/]) {
    assert.doesNotMatch(beforeGate, forbidden, `nothing touching the database may precede the gate: ${forbidden}`);
  }
  // The OFF branch exits cleanly (a cron failure would page an operator for a deliberate state).
  const offBranch = CRON.slice(gateAt, gateAt + 400);
  assert.match(offBranch, /exit\s*\(\s*0\s*\)/, 'the OFF branch must exit 0');
  assert.match(offBranch, /scheduled_enabled/, 'the OFF branch must name the switch it is reporting');
});

/* ── 4. A save can NEVER activate ─────────────────────────────────────────────────────────────────── */

test('saved_is_enabled_value() forces new rows OFF and leaves an edit untouched, ignoring the POST', () => {
  const fn = phpFunction(SCRIPTS, 'saved_is_enabled_value');
  assert.match(fn, /return\s+\$id\s*>\s*0\s*\?\s*null\s*:\s*0\s*;/, 'new => 0, edit => null (do not touch)');
  // It must not consult the submitted value at all.
  assert.ok(!/\$in\[/.test(fn), 'the policy must ignore $in — a crafted is_enabled must not reach it');
});

for (const [label, file, table] of [
  ['schedule_save', 'portal/lib/scripts.php', 'script_schedules'],
  ['automation_save', 'portal/lib/automation.php', 'automations'],
]) {
  test(`${label}(): new rows save OFF; an edit never writes is_enabled`, () => {
    const src = file.endsWith('scripts.php') ? SCRIPTS : LIB;
    const fn = phpFunction(src, label);

    // The save path derives enablement ONLY from the pure policy.
    assert.match(fn, /saved_is_enabled_value\s*\(/, `${label} must use the save-time policy helper`);
    // The old "default to enabled when absent" behaviour must be gone.
    assert.ok(!/array_key_exists\s*\(\s*'is_enabled'/.test(fn),
      `${label} must not read a submitted is_enabled at all`);
    assert.ok(!/\?\s*\(int\)!!\$in\['is_enabled'\]\s*:\s*1/.test(fn),
      `${label} must not default a new row to enabled`);

    // The UPDATE (edit) statement must not mention is_enabled — editing cannot enable or disable.
    const update = fn.match(/UPDATE\s+\w+\s+SET[^']*/i);
    assert.ok(update, `${label} must contain an UPDATE statement`);
    assert.ok(!/is_enabled/i.test(update[0]),
      `${label}'s UPDATE must not write is_enabled (an edit must never activate or deactivate): ${update[0]}`);
    assert.match(update[0], new RegExp(`UPDATE\\s+${table}`, 'i'), `${label} must update ${table}`);

    // The INSERT binds the policy value, never a submitted one.
    const insert = fn.match(/INSERT INTO[^']*/i);
    assert.ok(insert, `${label} must contain an INSERT statement`);
    assert.match(insert[0], /is_enabled/i, `${label}'s INSERT must set is_enabled explicitly`);
    assert.match(fn, /\(int\)\$newEnabled/, `${label}'s INSERT must bind the policy value`);
  });
}

/* ── 5. Toggles are master-gated server-side, and truthful ────────────────────────────────────────── */

for (const [label, file, gate, kind] of [
  ['schedule_set_enabled', 'portal/lib/scripts.php', 'scheduled_scripts_enabled', 'schedule'],
  ['automation_set_enabled', 'portal/lib/automation.php', 'automation_enabled', 'automation'],
]) {
  test(`${label}(): refuses ON before mutating when its master gate is off, and returns a result`, () => {
    const src = file.endsWith('scripts.php') ? SCRIPTS : LIB;
    const fn = phpFunction(src, label);

    // It returns a structured result — never void, never a silent swallow.
    assert.match(src, new RegExp(`function\\s+${label}\\s*\\([^)]*\\)\\s*:\\s*array`),
      `${label} must return an array result, not void`);

    // The gate decision happens FIRST, and the mutation only after it.
    const decideAt = fn.search(/mp_toggle_decision\s*\(/);
    const mutateAt = fn.search(/mp_set_row_enabled\s*\(/);
    assert.ok(decideAt >= 0, `${label} must consult mp_toggle_decision()`);
    assert.ok(mutateAt >= 0, `${label} must apply the change via mp_set_row_enabled()`);
    assert.ok(decideAt < mutateAt, `${label} must decide BEFORE it mutates`);
    assert.match(fn, /if\s*\(\s*!\s*\$d\['ok'\]\s*\)\s*return\s+\$d\s*;/, `${label} must return the refusal without touching the row`);
    assert.match(fn, new RegExp(`mp_toggle_decision\\s*\\(\\s*'${kind}'\\s*,\\s*\\$on\\s*,\\s*${gate}\\s*\\(`),
      `${label} must gate on ${gate}()`);
    // It must not write is_enabled directly, bypassing the gated path.
    assert.ok(!/UPDATE\s+\w+\s+SET\s+is_enabled/i.test(fn),
      `${label} must not write is_enabled directly — it must go through mp_set_row_enabled()`);
  });
}

test('mp_toggle_decision(): OFF is always allowed; ON requires the gate; no config leaks into the message', () => {
  const fn = phpFunction(SCRIPTS, 'mp_toggle_decision');
  // Turning OFF short-circuits to allowed BEFORE the gate is consulted.
  assert.match(fn, /if\s*\(\s*!\$on\s*\)\s*return\s*\[\s*'ok'\s*=>\s*true/, 'turning OFF must always be allowed');
  assert.match(fn, /if\s*\(\s*\$gateOn\s*\)\s*return\s*\[\s*'ok'\s*=>\s*true/, 'turning ON must require the gate');
  assert.match(fn, /'ok'\s*=>\s*false/, 'a refusal must be representable');
  // Pure: it reads no config and touches no DB — the caller injects the gate state.
  for (const forbidden of [/\bcfg\s*\(/, /\bdb\s*\(/, /->prepare\(/, /->query\(/]) {
    assert.doesNotMatch(fn, forbidden, `the decision must be pure — no ${forbidden}`);
  }
  // The operator-facing message must not carry config internals.
  assert.ok(!/config\.php/.test(fn), 'the refusal message must not name the config file');
  assert.ok(!/api_key|password|secret/i.test(fn), 'the refusal message must not mention secret material');
});

test('mp_set_row_enabled(): whitelists the table, uses an ATOMIC conditional update, and CONFIRMS the state', () => {
  const fn = phpFunction(SCRIPTS, 'mp_set_row_enabled');
  assert.match(fn, /in_array\s*\(\s*\$table\s*,\s*\[\s*'script_schedules'\s*,\s*'automations'\s*\]/,
    'the table must be whitelisted, never interpolated from caller input');
  // The mutation is an ATOMIC conditional update — a same-state request matches zero rows, so the
  // affected-row count itself distinguishes a real transition from a confirmed no-op.
  // T-7 (2026-08-10): "UPDATE $table" became TWO literal statements — an interpolated table name
  // is invisible to both tenancy scanners — and each gained the strict tenant predicate, so only
  // the owning tenant can flip a row. The conditional shape is unchanged.
  assert.match(fn, /UPDATE script_schedules SET is_enabled=\? WHERE id=\? AND is_enabled <> \? AND tenant_id=\?/,
    'schedules: literal conditional UPDATE (real-change detection), tenant-predicated');
  assert.match(fn, /UPDATE automations SET is_enabled=\? WHERE id=\? AND is_enabled <> \? AND tenant_id=\?/,
    'automations: literal conditional UPDATE (real-change detection), tenant-predicated');
  assert.match(fn, /->rowCount\s*\(\s*\)/, 'it must read the affected-row count');
  assert.match(fn, /SELECT is_enabled FROM/, 'it must read the row back to confirm the final state');
  // The verdict is delegated to the PURE classifier — the DB function must not re-implement the policy.
  assert.match(fn, /return\s+mp_classify_toggle\s*\(/, 'it must defer the verdict to mp_classify_toggle()');
  assert.match(fn, /'changed'\s*=>\s*false/, 'a pre-DB rejection must still return the changed=false triad');
  assert.match(fn, /'error'\s*=>\s*'Update failed\.'/, 'a failure must be generic (no driver detail)');
  // It must NOT report a bare ok without also stating whether a change occurred.
  assert.ok(!/return\s*\[\s*'ok'\s*=>\s*true\s*,\s*'error'/.test(fn),
    'it must never report ok without a changed flag (the no-op-audited-as-transition defect)');
});

test('mp_classify_toggle(): PURE verdict — transition vs confirmed no-op vs failure', () => {
  const fn = phpFunction(SCRIPTS, 'mp_classify_toggle');
  // Pure: it only interprets the facts it is handed — no DB, no I/O, no config.
  for (const forbidden of [/\bdb\s*\(/, /->query\(/, /->prepare\(/, /->rowCount\(/, /\bcfg\s*\(/, /file_get_contents/]) {
    assert.doesNotMatch(fn, forbidden, `the classifier must be pure — no ${forbidden}`);
  }
  // An affected count outside {0,1} is impossible for a single id and must fail.
  assert.match(fn, /\$affected\s*!==\s*0\s*&&\s*\$affected\s*!==\s*1/, 'an impossible affected count must fail');
  // A missing row, or a final state that is not the one requested, must fail.
  assert.match(fn, /!\$rowFound\s*\|\|\s*\$finalState\s*===\s*null/, 'a missing row must fail');
  assert.match(fn, /\$finalState\s*!==\s*\$want/, 'an unconfirmed final state must fail');
  // changed is true ONLY when exactly one row was affected.
  assert.match(fn, /'changed'\s*=>\s*\$affected\s*===\s*1/, 'changed must be true only for exactly one affected row');
  assert.match(fn, /'error'\s*=>\s*'Update failed\.'/, 'failures use the generic operator-safe message');
});

/* ── 6. The page reports truthfully and audits only real transitions ──────────────────────────────── */

for (const [action, fn, prefix] of [
  ['schedule_toggle', 'schedule_set_enabled', 'schedule#'],
  ['automation_toggle', 'automation_set_enabled', 'automation#'],
]) {
  test(`the page's ${action} audits ONLY a real transition; a same-state no-op is truthful and unaudited`, () => {
    const i = PAGE.indexOf(`$action === '${action}'`);
    assert.ok(i >= 0, `the ${action} branch must exist`);
    // Bound the branch to exactly this handler so a later action's audit() can't be miscounted here.
    const nextIdx = PAGE.indexOf('$action === ', i + 10);
    const branch = PAGE.slice(i, nextIdx > i ? nextIdx : i + 1200);

    assert.match(branch, new RegExp(`\\$r\\s*=\\s*${fn}\\s*\\(`), `${action} must call ${fn}()`);
    // The audit is gated on BOTH ok AND changed — a confirmed no-op must never be recorded as a transition.
    const gateRe = /if\s*\(\s*\$r\['ok'\]\s*&&\s*!empty\s*\(\s*\$r\['changed'\]\s*\)\s*\)/;
    assert.match(branch, gateRe, "the audit must require both $r['ok'] AND $r['changed']");
    const gateAt = branch.search(gateRe);
    const auditAt = branch.search(/audit\s*\(/);
    assert.ok(auditAt > gateAt, 'the audit must sit inside the ok-AND-changed branch');
    // Exactly one audit() call — the no-op and failure paths must not audit.
    const auditCount = (branch.match(/audit\s*\(/g) || []).length;
    assert.equal(auditCount, 1, `${action} must audit on the transition path only (found ${auditCount})`);
    // The audited detail is the exact, safe transition string.
    assert.match(branch, new RegExp(`'${prefix}'\\s*\\.\\s*\\$\\w+\\s*\\.\\s*\\(\\$on\\s*\\?\\s*' enabled'\\s*:\\s*' disabled'\\)`),
      `${action} must audit exactly "${prefix}<id> enabled|disabled"`);
    // The confirmed no-op path: an elseif on ok ALONE, truthful "already / No change" copy, and NO audit.
    assert.match(branch, /elseif\s*\(\s*\$r\['ok'\]\s*\)/, 'a confirmed no-op must be handled as ok-but-not-changed');
    assert.match(branch, /already (on|off)\. No change was made\./i, 'the no-op copy must say the row was already in that state');
    // The failure branch surfaces the returned error instead of a false success.
    assert.match(branch, /'err'/, 'a failed toggle must flash an error, not a success');
    assert.match(branch, /\$r\['error'\]/, 'the failure branch must surface the returned message');
    // No script body, payload, or config content may be flashed or audited.
    for (const forbidden of [/body/i, /payload/i, /config/i, /csrf/i]) {
      assert.doesNotMatch(branch.replace(/\$_POST\['on'\]/g, ''), forbidden, `the ${action} branch must not audit ${forbidden}`);
    }
  });
}

/* ── 7. UI: no enabled control in the editors; Turn on confirms; Turn off does not ────────────────── */

test('neither editor carries an enabled checkbox or submits is_enabled', () => {
  assert.ok(!/name="is_enabled"/.test(PAGE), 'no form field may submit is_enabled');
  assert.ok(!/id="sc-enabled"/.test(PAGE), 'the schedule editor must not carry an Enabled checkbox');
  assert.ok(!/id="au-enabled"/.test(PAGE), 'the automation editor must not carry an Enabled checkbox');
  assert.ok(!/type="checkbox"[^>]*is_enabled/.test(PAGE), 'no enabled checkbox may remain');
  // The editors explain the new rule.
  assert.match(PAGE, /stay Off|remain Off|stays Off/i, 'the editors must say a saved item stays Off');
  assert.match(PAGE, /separate\s+Turn on/i, 'the editors must point at the separate Turn on action');
});

test('the editor JavaScript no longer treats enablement as a field (create or edit)', () => {
  // The reset/edit helpers must not set or default an enabled control.
  for (const fnName of ['scReset', 'editSched', 'auReset', 'editAuto']) {
    const i = PAGE.indexOf(`function ${fnName}(`);
    assert.ok(i >= 0, `${fnName} must exist`);
    const body = PAGE.slice(i, PAGE.indexOf('\n', PAGE.indexOf('}', i)));
    assert.ok(!/enabled/i.test(body), `${fnName} must not read, set, or default an enabled control`);
  }
  // Specifically, "Clear" must not default a NEW row to enabled (the old bug).
  assert.ok(!/checked\s*=\s*true/.test(PAGE), 'no control may be defaulted to checked/enabled');
});

test('Turn ON requires an explicit confirmation; Turn OFF requires none', () => {
  assert.match(PAGE, /function\s+confirmEnable\s*\(/, 'an enable confirmation must exist');
  const confirmFn = PAGE.slice(PAGE.indexOf('function confirmEnable('), PAGE.indexOf('function confirmEnable(') + 400);
  assert.match(confirmFn, /SYSTEM/, 'the confirmation must warn that it can run scripts as SYSTEM');

  // Each toggle form attaches the confirm ONLY on the enable direction (rendered when the row is currently
  // off), and never on the disable direction.
  for (const act of ['schedule_toggle', 'automation_toggle']) {
    const i = PAGE.indexOf(`value="${act}"`);
    assert.ok(i >= 0);
    const formStart = PAGE.lastIndexOf('<form', i);
    const form = PAGE.slice(formStart, i);
    // The confirm is attached by a ternary on the row's CURRENT state: enabled => no confirm (the button is
    // "Turn off"); disabled => confirm (the button is "Turn on").
    assert.match(form, /\['is_enabled'\]\s*\?\s*''\s*:\s*' onsubmit="return confirmEnable\(/,
      `${act}: the confirm must be attached only when the row is currently OFF (i.e. the action is Turn on)`);
  }
  // Turning off must not be gated behind a confirm.
  assert.ok(!/onsubmit="return confirm\('Turn off/i.test(PAGE), 'turning off must not require confirmation');
});

test('the page still cannot edit configuration or expose a switch control', () => {
  // The banners may NAME a switch, but the page must never offer a control that changes one.
  assert.ok(!/name="action"\s+value="[a-z_]*(config|switch|gate)[a-z_]*"/i.test(PAGE),
    'the page must expose no configuration-changing POST action');
  assert.ok(!/cfg\s*\(\s*['"]db['"]/.test(PAGE), 'the page must not read database configuration');
  assert.ok(!/api_key|password|service_secret|app_secret/i.test(PAGE), 'no secret key may appear on the page');
});

test('the readiness panel reports the scheduled gate, and both operational banners exist', () => {
  assert.match(LIB, /'gate'\s*=>\s*'automation\.scheduled_enabled'/, 'the scheduled surface must name its gate');
  assert.match(LIB, /'automation\.scheduled_enabled'\s*=>\s*\$scheduledOn/, 'gates must carry the scheduled gate');
  assert.match(LIB, /scheduled_scripts_enabled\s*\(\s*\$config\['automation'\]\s*\?\?\s*null\s*\)/,
    'the snapshot must derive the scheduled gate from the INJECTED config (so it stays DB-free/testable)');
  // Phase 4A.9: readiness is computed, but the snapshot never carries a literal true — the ONLY true
  // literal in the file is the PURE computed helper's all-approved return; a true value may only flow
  // from phase4_computed_readiness() with complete injected approval evidence, and the default
  // (null evidence) stays literal false.
  const trueLits = LIB.match(/'production_ready'\s*=>\s*true/g) || [];
  assert.equal(trueLits.length, 1, 'exactly one production_ready=true literal may exist (the computed all-approved return)');
  assert.ok(LIB.indexOf("'production_ready' => true") > LIB.indexOf('function phase4_computed_readiness'),
    'a production_ready=true literal may appear ONLY inside phase4_computed_readiness (never in the snapshot)');
  assert.match(LIB, /\?array \$evidence = null/, 'computed readiness is opt-in via injected evidence (null = legacy false)');
  assert.match(LIB, /phase4_computed_readiness\(\$evidence\)/, 'a true value may only flow from phase4_computed_readiness()');

  // Both banners: scheduled + event, each stating what OFF means.
  assert.match(PAGE, /Scheduled tasks: master switch is (ON|OFF)/, 'a scheduled-task banner must exist');
  assert.match(PAGE, /Event-driven automatic fixes: master switch is (ON|OFF)/, 'the event banner must remain');
  assert.match(PAGE, /including one whose saved setting says On/i,
    'the OFF banner must say an individually-On schedule still cannot dispatch');
  // The page must keep distinguishing switch-on from production-approved.
  assert.match(PAGE, /not the same as reviewed and approved/i, 'switch-on must not read as production-approved');
});

/* ── 8. ENGINE FREEZE — matching / cooldown / cap / reservation / dispatch are byte-identical ──────── */

// Pinned SHA-256 of each function's exact source (docblocks excluded), verified equal to the pre-sprint base
// d699c26e3a02fd0698bf45975408a6b2046cb1cf. Phase 4A.2 is CONTAINMENT ONLY: it may gate execution, but it may
// not alter how a rule matches, how a cooldown or daily cap is computed, how a run is reserved, what a job
// payload contains, or when a schedule is due. A failure here means behaviour changed — re-review, do not
// simply re-pin the hash.
// Eight functions re-pinned 2026-08-09 (Phase 7 / Slice B — the cron per-tenant loop, part of the
// founder-approved endgame run; same reviewed-re-pin procedure as the T-3 script_save precedent
// below). The WHOLE diff to each is mechanical tenancy-seam routing, reviewed one by one against
// the containment contract before re-pinning:
//   - identical SQL text now runs through tenant_query()/tenant_prepare() instead of a raw
//     db()->prepare()/query() (the closed-world ledger in tenancy_seam.test.js reached 0/0);
//   - the tolerant catch blocks gained the standard TenantScopeMissing/TenantNotScoped re-throw
//     carve-out (a seam refusal must never read as an empty list / silent no-op);
//   - automation_matches' per-request memo key gained the effective-tenant prefix (wrong-bind =
//     miss, never a poisoned cross-tenant hit) — the row fetched and every comparison are
//     byte-identical.
// No matching, cooldown, cap, reservation, dispatch, payload, or due-ness semantic changed; saves
// still never activate; turning OFF is still unconditional. schedule_is_due and
// schedule_scope_agents remain byte-identical to the pre-sprint base (Slice B composes its tenant
// filter at the dispatcher call site — mp_tenant_scope_agents — exactly like the Mac-eligibility
// filter before it).
// Seven functions re-pinned 2026-08-10 (Phase 7 / T-7 — explicit tenant predicates; same
// reviewed-re-pin procedure). The WHOLE diff to each is the ownership/catalogue predicate the
// T-7 seam verifier now REQUIRES, reviewed one by one against this contract before re-pinning:
//   - reads gained tenant predicates (automations_list, automation_recent_runs, schedules_list);
//     run-count bumps use the catalogue form — `tenant_id IS NULL OR tenant_id=?` — so a built-in
//     NULL-tenant script stays runnable by any tenant;
//   - writes gained strict ownership predicates (automation_delete, schedule_delete,
//     script_save's UPDATE branches — a built-in NULL-tenant row is deliberately NOT editable
//     through that path, per T-0 §4; vacuous today, every production script row is tenant 1);
//   - script_run_on_agent's job mint and dispatch flow are untouched — only its run-count bump
//     carries the catalogue predicate.
// is_enabled remains ABSENT from every edit UPDATE; INSERTs still take the forced-OFF value;
// turning OFF is still unconditional for the OWNING tenant (refusing a cross-tenant OFF is
// containment working, not blocked containment). No matching, cooldown, cap, reservation,
// dispatch, payload, or due-ness semantic changed.
const ENGINE_FROZEN = {
  'portal/lib/automation.php': {
    automation_matches: '45d6326e0840091528064961114094f1a93d5f0f5a46f233b680e34cac03ae17',
    automation_recent_runs: '98623fa794b82d1e0161f899c3e8a3bf655245af202294f21e26701c1fb0b119',
    automations_list: '5159dcd9dc2df789d2113eca79d584f53e217fb8a7da0b6d067d0845d1c2e98f',
    automation_delete: '66d98ba72818aadf7c264f6f9ee3a87d41ff3985ca989b988a3aac9ae8733dac',
    automation_enabled: 'b64bc13f00d5b065cc715bbdbc40d991d94113bc016939b8f4dbad2f72c6c3e0',
    phase4_gate_is_on: '4535ee8b2ef445cf8ace3b1f6be920fdb984ede8e198b75f7a25297e2ee04e56',
    automation_playbook_templates: '5293dcf9a0b4d17d76ea4efb3bd50977f820e5e2c8ef041362064f893eee9502',
  },
  'portal/lib/scripts.php': {
    schedule_is_due: '9e65b8e4237ece35c63b267506fcb575a05cae938dbc0e887e3cd2b701e8159d',
    schedule_scope_agents: 'cd889b0c5f3c80538a3fa1abfd5339a6b680bddc2a978ae5b5af68070c9d1c09',
    // Re-pinned for the Stage-B lifecycle slice: the only behavioural change is routing the job
    // mint through mp_job_insert(), which locks the active tenant and current endpoint first.
    script_run_on_agent: '39c1da38af2eac2434960d7ea508dcaf2e05b085971549bf943c70329ea3ebfb',
    // Re-pinned 2026-08-09 (Phase 7 / T-3 follow-up, founder-approved): the create-branch INSERT
    // now names tenant_id and binds tenant_require() (founder ruling R2 — an unstamped INSERT is a
    // silent cross-tenant write once a second MSP exists). Reviewed against the containment
    // contract before re-pinning: the AI-metadata defaults, the update-path column set, the
    // PDOException mapping, and every matching/dispatch semantic are byte-identical. (The 4A.4
    // meta-guard that once byte-pinned this whole table against main was retired by the same
    // founder ruling — see phase4a4_automation_approval.test.js §10.) Re-pinned again in Slice B
    // per the header note (seam routing only), and in T-7 per the 2026-08-10 header note (strict
    // ownership predicate on the UPDATE branches). Re-pinned 2026-08-21 for the reviewed Community
    // publish/withdraw slice: the only new save behavior is an explicit human risk declaration. It is
    // stored with review_required on the same tenant-owned version bump; AI-created rows retain mandatory
    // review, omitted legacy metadata preserves the prior value, invalid explicit risk refuses before SQL,
    // and no enablement, matching, dispatch,
    // cooldown, reservation, payload, or schedule behavior changed.
    script_save: 'a934d8f7f1a7735ec2b66bab78ec462e6d112f9f4a4fa7dd070252f76f0998d9',
    schedules_list: '01adff7266ef05ee93e47ea557e0d87b510b543d1164e50cd20d2d1e0d248888',
    schedule_delete: 'b02c2716496762139e86640293ee8730573f1c5449bbd2ce3b0588d4644625aa',
  },
};

test('the event engine (matching, cooldown, cap, reservation, dispatch) is byte-identical', () => {
  const drift = [];
  for (const [rel, fns] of Object.entries(ENGINE_FROZEN)) {
    const src = readN(rel);
    for (const [name, want] of Object.entries(fns)) {
      const got = sha256(phpFunction(src, name));
      if (got !== want) drift.push(`${rel}:${name}  expected ${want}  got ${got}`);
    }
  }
  assert.deepEqual(drift, [],
    'Phase 4A.2 is containment-only — engine behaviour must not change:\n  ' + drift.join('\n  '));
});

test('the cooldown / daily-cap / reservation engine file is not modified at all', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }
  // This freeze was written WITHOUT the sprint-marker gate its sibling scope tests use, so it false-failed
  // every LATER sprint that legitimately modifies automation_run.php (e.g. Phase 4A.4's mandated
  // event-dispatch approval enforcement). Gate it on the Phase 4A.2 marker: it still fully forbids an
  // automation_run.php change WITHIN a Phase 4A.2 diff, but self-skips on other sprints instead of imposing a
  // permanent repository-wide freeze. (Authorized narrow correction — Phase 4A.4.)
  if (!changed.includes('portal/tests/phase4a2_containment_test.php')) { t.skip('not the Phase 4A.2 change set'); return; }
  assert.ok(!changed.includes('portal/cron/automation_run.php'),
    'portal/cron/automation_run.php holds the cooldown, daily-cap, and duplicate-reservation logic — it must not change in this sprint');
});

/* ── 9. Scope: no forbidden file, no PR #9 overlap, no migration ──────────────────────────────────── */

const SPRINT_MARKER = 'portal/tests/phase4a2_containment_test.php';

test('Phase 4A.2 touches no migration, schema, agent, installer, real-time, or deploy-infrastructure file', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.2 change set'); return; }

  const FORBIDDEN = [
    [/^portal\/db\//, 'database migration / schema'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^\.github\/workflows\/deploy-production\.yml$/, 'production deployment workflow'],
    [/^\.gitattributes$/, 'line-ending configuration (deferred CRLF follow-up)'],
    [/^tests\/repo\/ci_workflow\.test\.js$/, 'the inherited ShellCheck guard (deferred CRLF follow-up)'],
    [/^\.github\/workflows\/ci\.yml$/, 'CI workflow'],
  ];
  const hits = [];
  for (const f of changed) {
    for (const [re, why] of FORBIDDEN) if (re.test(f)) hits.push(`${f}  (${why})`);
  }
  assert.deepEqual(hits, [], 'Phase 4A.2 must not touch:\n  ' + hits.join('\n  '));
});

/* RETIRED 2026-08-08 (founder decision, Frankie) — the fourth stale slice-scope freeze.
 *
 * `Phase 4A.2 diff is self-contained and does not overlap PR #9` kept the 4A.2 pull request
 * reviewable while it was under review. Its own allow-list already carried two apologetic exceptions
 * for INHERITED files it had to update, which is the shape of a rule outliving its purpose. It is
 * triggered by this sprint's own test file, so any later change to the containment suite — such as
 * adding the Mac-eligibility checks — woke it and demanded the entire unrelated change set be 4A.2's
 * declared paths.
 *
 * ENGINE_FROZEN above is NOT retired and was NOT re-pinned. schedule_scope_agents() stays
 * byte-identical; the new eligibility filter is composed at the dispatcher's call site instead.
 * A freeze that is still doing its job should be worked with, not edited away because my own change
 * tripped it.
 *
 * Retained: the 25 tests here that assert PROPERTIES — the two master gates, saves never activating,
 * turning OFF always permitted, confirm-on-enable, the engine hashes, and documentation honesty.
 */

/* ── 10. Documentation is honest ──────────────────────────────────────────────────────────────────── */

test('the Phase 4A.2 doc records the finding, the two gates, and claims no completion', () => {
  const rel = 'docs/PHASE_4A2_AUTOMATION_EXECUTION_CONTAINMENT.md';
  const text = readN(rel);
  const lower = text.toLowerCase();

  assert.match(text, /automation\.scheduled_enabled/, 'it must name the new gate');
  assert.match(text, /automation\.enabled/, 'it must name the existing gate');
  assert.match(lower, /founder-supplied|founder supplied/, 'it must attribute the finding to founder-supplied evidence');
  assert.match(lower, /not a complete database inventory|not a complete inventory/, 'it must state the finding is not a full inventory');
  assert.match(lower, /manually turned .{0,40}\boff\b|turned .{0,40}\boff\b manually/,
    'it must record that the active rule was manually turned off');
  assert.match(lower, /not deleted and not edited|not deleted, not edited/,
    'it must record that the rule was preserved, not deleted or edited');
  assert.match(lower, /no production activation|nothing was activated|activated nothing/, 'it must state no activation occurred');
  assert.match(lower, /separate approval|separately approved/, 'the next slice must need separate approval');

  for (const claim of [
    'phase 4a is complete', 'phase 4a is production-ready', 'phase 4a is production ready',
    'phase 4 is production-ready', 'phase 4 is production ready',
  ]) {
    assert.ok(!lower.includes(claim), `the doc must not claim: ${claim}`);
  }
  // No sensitive production detail.
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(text), 'the doc must not contain an IP address');
  assert.ok(!/password|api_key|secret\s*=/i.test(text), 'the doc must not contain credential material');
});

test('CLAUDE.md carries the permanent save-never-activates safety rule', () => {
  const text = readN('CLAUDE.md').toLowerCase();
  assert.ok(text.includes('never activate') || text.includes('never activates'),
    'CLAUDE.md must state that creating/editing a schedule or automation never activates it');
  assert.ok(text.includes('separate') && text.includes('toggle'),
    'CLAUDE.md must state that activation is a separate toggle');
  assert.ok(text.includes('master switch') || text.includes('master gate'),
    'CLAUDE.md must state the toggle sits behind a master switch');
});
