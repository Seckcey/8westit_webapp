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
    assert.match(phpFunction(src, label), new RegExp(`return ${kind}_apply_toggle\\(\\$id, \\$on, null\\)`));
    const fn = phpFunction(src, kind + '_apply_toggle');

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
  // The question is asked by the shared in-page dialog (assets/js/confirm.js) from data-confirm attributes.
  assert.match(PAGE, /\$enableConfirm\s*=\s*static fn\(string \$kind\)/, 'an enable confirmation must exist');
  const confirmFn = PAGE.slice(PAGE.indexOf('$enableConfirm = static fn('), PAGE.indexOf('$enableConfirm = static fn(') + 400);
  assert.match(confirmFn, /data-confirm=/, 'it must ask in the in-page dialog');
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
    assert.match(form, /\['is_enabled'\]\s*\?\s*''\s*:\s*\$enableConfirm\(/,
      `${act}: the confirm must be attached only when the row is currently OFF (i.e. the action is Turn on)`);
  }
  // Turning off must not be gated behind a confirm.
  assert.ok(!/onsubmit="return confirm\('Turn off/i.test(PAGE) && !/data-confirm="Turn off/i.test(PAGE), 'turning off must not require confirmation');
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
  assert.match(PAGE, /Alert-triggered fixes: master switch is (ON|OFF)/, 'the event banner must remain');
  assert.match(PAGE, /including one whose saved setting says On/i,
    'the OFF banner must say an individually-On schedule still cannot dispatch');
  // The page must keep distinguishing switch-on from production-approved.
  assert.match(PAGE, /not the same as reviewed and approved/i, 'switch-on must not read as production-approved');
});
