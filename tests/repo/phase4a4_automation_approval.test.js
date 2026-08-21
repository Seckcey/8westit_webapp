'use strict';

/**
 * PHASE 4A.4 — VERSION-BOUND AUTOMATION APPROVAL GUARD (test-only).
 *
 * Runs in CI via the existing `node --test "tests/repo/*.test.js"` job (no workflow change). It proves,
 * without a database, a network, production, or Mission Control:
 *
 *   1. the hermetic Phase 4A.4 PHP test passes (pure fingerprint/state/gate logic + DB fail-closed);
 *   2. the migration is append-only, inserts NO approval, alters no row, and is MySQL-8 safe;
 *   3. the fingerprint helpers bind only whitelisted material fields (never a whole row, never runtime-only
 *      fields) and fold the body to a hash — the raw body never enters a fingerprint, decision, or audit;
 *   4. only `approved` satisfies the gate; every other state / storage failure / malformed input fails closed;
 *   5. the ON toggle runs the master gate then the ATOMIC guarded approval context — locking subject +
 *      referenced script + both decision ranges (deterministic order), recomputing both states under lock,
 *      enabling only when BOTH are approved, INSIDE one transaction; OFF is unconditional and never consults
 *      approval storage; the decision recorder is likewise transactional (locked-row fingerprint, read-back,
 *      recompute-under-lock, newest-decision + effective-state confirmation) before it commits;
 *   6. BOTH autonomous dispatchers dispatch ONLY through that atomic context, from the LOCKED script snapshot
 *      (never the manual runner script_run_on_agent, never a refetch), and print only safe aggregate reason
 *      counts (no names/ids/bodies/fingerprints/SQL/driver text), exiting non-zero on a top-level failure;
 *   7. the admin approval page is admin-only, CSRF+PRG, typed-phrase, server-side-fingerprint, append-only,
 *      badges the EFFECTIVE state (subject AND referenced script) and flags an enabled-but-unapproved row,
 *      with no activation/master/execution/AI/job/history-mutation control and no JS network request;
 *   8. production_ready stays false, nothing is approved or activated, no feature switch changes;
 *   9. the diff is exactly the fourteen expected paths (twelve implementation files + two authorized inherited
 *      guard corrections), and every frozen runtime / client-route / Mission Control / workflow / deploy file
 *      stays byte-identical to main;
 *  10. the inherited Phase 4A.2 engine-file freeze is corrected to be sprint-marker-gated — it still forbids
 *      an automation_run.php change WITHIN a Phase 4A.2 diff, and its ENGINE_FROZEN hashes are untouched;
 *  11. the inherited Phase 1D branch-scope freeze is corrected to be sprint-marker-gated — it still forbids an
 *      agent-C#/Product.wxs/migration change WITHIN a Phase 1D diff, and its predicates are untouched.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles, CURRENT_PRODUCTION_SHA } = require('./_helpers');
const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }
function sha256(s) { return crypto.createHash('sha256').update(s).digest('hex'); }
function stripPhpComments(src) { return src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1'); }

/** From `function NAME(` through the first line that is exactly `}` — excludes docblocks. */
function phpFunction(src, name) {
  const i = src.indexOf(`function ${name}(`);
  assert.ok(i >= 0, `function ${name}() must exist`);
  const end = src.indexOf('\n}\n', i);
  assert.ok(end >= 0, `function ${name}() must terminate`);
  return src.slice(i, end + 3);
}

const LIB   = readN('portal/lib/automation_approval.php');
const PAGE  = readN('portal/public/automation_approvals.php');
const HUB   = readN('portal/public/automation.php');
const SCR   = readN('portal/lib/scripts.php');
const AUTO  = readN('portal/lib/automation.php');
const CRON1 = readN('portal/cron/script_dispatch.php');
const CRON2 = readN('portal/cron/automation_run.php');
const MIG   = readN('portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql');

const PHP_TEST_REL = 'portal/tests/phase4a4_automation_approval_test.php';
// The Phase 4A.4 behavioural test legitimately evolves as later approval contracts gain fields. Gate the
// historical fourteen-file scope freeze on the sprint's unique migration instead, so later test hardening
// does not masquerade as reopening the completed Phase 4A.4 implementation change set.
const SPRINT_MARKER = 'portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql';

/* ── 1. The hermetic behavioural proof. ────────────────────────────────────────────────────────────── */

test('the Phase 4A.4 PHP test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 4A.4 test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP approval test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 4A\.4 APPROVAL TESTS PASSED/, stdout);
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  assert.ok(m, 'the test must report its MP_TEMP_ROOT fixture path');
  const tempRoot = m[1].trim();
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  assert.ok(!norm(tempRoot).startsWith(norm(REPO_ROOT) + '/'), `the fixture must live outside the checkout: ${tempRoot}`);
  assert.match(tempRoot, /[\\/]mp-p4a4-[0-9a-f]+$/i, `the fixture must use the mp-p4a4- prefix: ${tempRoot}`);
  assert.ok(!fs.existsSync(tempRoot), 'the test must remove its temporary fixture on exit');
});

test('the Phase 4A.4 PHP test source is hermetic and stubs no database', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /sys_get_temp_dir\s*\(/, 'must build its fixture under the OS temp dir');
  assert.match(SRC, /mp-p4a4-/, 'must use a unique fixture prefix');
  assert.match(SRC, /register_shutdown_function/, 'must register cleanup immediately');
  assert.match(SRC, /127\.0\.0\.1/, 'the fixture DB must point at an unreachable local endpoint');
  assert.ok(!/function\s+db\s*\(/.test(SRC), 'the test must not stub db() — the DB wrappers are proven fail-closed against the real path');
});

/* ── 2. The migration is append-only, inserts nothing, and is MySQL-8 safe. ────────────────────────── */

test('the migration creates one append-only table, inserts no approval, and alters no row', () => {
  // Scan STATEMENTS (block comments stripped) so `ON DELETE SET NULL` and prose about "no UPDATE/DELETE
  // path" are not mistaken for statements.
  const MIG_SQL = MIG.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.match(MIG, /CREATE TABLE IF NOT EXISTS\s+automation_approval_decisions/i, 'must CREATE TABLE IF NOT EXISTS the decision table');
  assert.ok(!/\bINSERT\s+INTO\b/i.test(MIG_SQL), 'the migration must INSERT no approval');
  assert.ok(!/\bUPDATE\s+[`\w]+\s+SET\b/i.test(MIG_SQL), 'the migration must UPDATE no existing row');
  assert.ok(!/\bDELETE\s+FROM\b/i.test(MIG_SQL), 'the migration must run no DELETE statement');
  assert.ok(!/ADD COLUMN IF NOT EXISTS/i.test(MIG_SQL), 'must not use MariaDB-only ADD COLUMN IF NOT EXISTS');
  assert.match(MIG, /subject_type\s+ENUM\('script','schedule','automation'\)/i, 'subject_type must be the strict enum');
  assert.match(MIG, /decision\s+ENUM\('approved','rejected'\)/i, 'decision must be the strict enum');
  assert.match(MIG, /fingerprint\s+CHAR\(64\)/i, 'fingerprint must be CHAR(64)');
  // Efficient lookup by subject + fingerprint + newest id, and by subject history.
  assert.match(MIG, /KEY\s+\w+\s*\(subject_type,\s*subject_id,\s*fingerprint,\s*id\)/i, 'must index (subject_type, subject_id, fingerprint, id)');
  assert.match(MIG, /KEY\s+\w+\s*\(subject_type,\s*subject_id,\s*id\)/i, 'must index (subject_type, subject_id, id) for history');
  // A uniquely-named users FK for decided_by; NO FK on the heterogeneous subject_id.
  assert.match(MIG, /CONSTRAINT\s+fk_aad_decided_by\s+FOREIGN KEY\s*\(decided_by\)\s+REFERENCES\s+users\(id\)/i, 'decided_by must have a uniquely-named users FK');
  assert.ok(!/FOREIGN KEY\s*\(subject_id\)/i.test(MIG), 'the heterogeneous subject_id must carry no foreign key');
});

/* ── 2b. The migration's LEADING OPERATIONAL COMMENT carries no manual-import / hosting-panel / production-DB
      procedure, states the artifact is unapplied and needs a protected mechanism, and its EXECUTABLE SQL
      section stays byte-frozen to prior head 7979513. Only the leading comment may change. ─────────────── */

// SHA-256 of the migration's EXECUTABLE section — from `SET NAMES utf8mb4;` through EOF, LF-normalized — at
// prior exact head 7979513ae8ab2855c3932ab13ee2632349668701. The Phase 4A.4 migration-instruction correction
// may rewrite ONLY the leading operational comment above `SET NAMES utf8mb4;`; every executable byte (SQL
// statements, ordering, table name, columns, types, enums, defaults, indexes, constraints, foreign keys,
// storage engine, character set, whitespace, and comments INSIDE the executable section) must remain
// identical. This guard fails if any executable byte moves.
const MIG_EXEC_SHA256_PRIOR_HEAD = 'e59d32363046493874454adeedf2042a862a101d04ce5c72407e3bb4b119db1b';

function migExecutableSection() {
  const idx = MIG.indexOf('SET NAMES utf8mb4;');
  assert.ok(idx >= 0, 'the migration must retain its executable section beginning at "SET NAMES utf8mb4;"');
  return MIG.slice(idx);
}

test('the migration leading comment carries no manual-import / hosting-panel / production-DB / execution recipe', () => {
  const forbidden = [
    [/cPanel/i, 'a cPanel reference'],
    [/phpMyAdmin/i, 'a phpMyAdmin reference'],
    [/qygiabte/i, 'the production database name (qygiabte_8westit_webapp)'],
    [/\/home1\//i, 'a HostGator /home1/ host-specific path'],
    [/\bssh\b/i, 'an interactive SSH reference'],
    [/\bimport\b/i, 'a manual "import this SQL" instruction'],
    [/\bpaste\b/i, 'a manual "paste this SQL" instruction'],
    [/HOW TO RUN/i, 'a HOW TO RUN recipe'],
    [/Import\s*>/i, 'a phpMyAdmin "Import >" step'],
    [/>\s*Go\b/i, 'a phpMyAdmin "> Go" step'],
    [/\bmysql\s+-/i, 'a mysql CLI command'],
    [/mysqldump/i, 'a mysqldump command'],
    [/mysqli?:\/\//i, 'a DB connection string'],
    [/DB_(?:HOST|USER|PASS|PASSWORD|NAME)/i, 'connection credentials'],
    [/\bpassword\b/i, 'a credential value/procedure'],
  ];
  for (const [re, why] of forbidden) {
    assert.ok(!re.test(MIG), `the migration comment must not carry ${why} (${re})`);
  }
  // No production database name, host, or IP anywhere in the migration.
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(MIG), 'the migration must contain no IP address');
});

test('the migration comment states it is unapplied, defines no production execution path, and needs a protected mechanism', () => {
  assert.match(MIG, /does NOT apply it/, 'the comment must state Phase 4A.4 adds the artifact but does not apply it');
  assert.match(MIG, /does not authorize or define a production execution procedure/i, 'the comment must state it authorizes/defines no production execution procedure');
  assert.match(MIG, /separately approved, protected, and auditable migration mechanism/i, 'the comment must require a separately approved, protected, and auditable migration mechanism');
  assert.match(MIG, /no hosting control[\s\S]{0,160}manually pasted SQL[\s\S]{0,80}authorized/i, 'the comment must state no hosting-panel/console/shell/direct-session/manual-SQL path is authorized');
  assert.match(MIG, /approval storage remains[\s\S]{0,20}unavailable and the Phase 4A\.4 runtime fails closed/i, 'the comment must state the runtime fails closed while the table is absent');
});

test('the migration executable SQL section is byte-identical to prior head 7979513 — only the leading comment may change', () => {
  const exec = migExecutableSection();
  assert.equal(sha256(exec), MIG_EXEC_SHA256_PRIOR_HEAD,
    'the executable SQL section (SET NAMES utf8mb4; … EOF) must be byte-identical to prior head 7979513 — no executable byte may change');
  // The executable contract still holds structurally after the comment-only edit.
  assert.match(exec, /^SET NAMES utf8mb4;/, 'the executable section must begin at SET NAMES utf8mb4;');
  assert.match(exec, /CREATE TABLE IF NOT EXISTS\s+automation_approval_decisions/, 'the executable section must still CREATE TABLE IF NOT EXISTS the decision table');
});

/* ── 3. Fingerprints bind whitelisted material fields only; the raw body is never present. ──────────── */

test('fingerprint helpers never serialize a whole row and never bind runtime-only fields', () => {
  for (const fn of ['automation_approval_script_fingerprint', 'automation_approval_schedule_fingerprint', 'automation_approval_automation_fingerprint']) {
    const body = phpFunction(LIB, fn);
    for (const runtime of ['is_enabled', 'last_run_at', 'run_count', 'created_at', 'updated_at', 'job_status']) {
      assert.ok(!body.includes(`'${runtime}'`), `${fn} must not bind the runtime-only field ${runtime}`);
    }
    assert.ok(!/serialize\s*\(/.test(body), `${fn} must not serialize a whole row`);
    assert.ok(!/json_encode\s*\(\s*\$[a-z]+\s*\)/i.test(body), `${fn} must not JSON-encode a whole row`);
  }
  // The script body is folded to a hash — the raw body value is never placed into the canonical structure.
  const scriptFn = phpFunction(LIB, 'automation_approval_script_fingerprint');
  assert.match(scriptFn, /mp_approval_body_hash\s*\(/, 'the script fingerprint must fold the body to a hash');
  assert.ok(!/\['body'\]\s*\]/.test(scriptFn) && !/,\s*\(string\)\$s\['body'\]\s*\]/.test(scriptFn),
    'the raw body must never be a canonical field value (only its hash)');
  // Body hash normalizes line endings (so a pure CRLF/LF change is not material).
  assert.match(phpFunction(LIB, 'mp_approval_body_hash'), /str_replace\(\s*\["\\r\\n",\s*"\\r"\]/, 'the body hash must normalize CRLF/LF');
  assert.match(scriptFn, /\['catalog_contract', 'v1'\]/, 'provenanced fingerprints must use a versioned contract');
  for (const field of ['tenant_id', 'catalog_key', 'catalog_revision']) {
    assert.match(scriptFn, new RegExp(`\\['${field}'`), `provenanced fingerprints must bind ${field}`);
  }
  assert.ok(!/\$pairs\[\]\s*=\s*\['catalog_imported_at'/.test(scriptFn),
    'the validated operational import timestamp must not churn approval revisions');
  assert.match(scriptFn, /mp_catalog_imported_at_valid\(/,
    'malformed or partial provenance must fail closed through the strict timestamp validator');
});

/* ── 4. Only "approved" satisfies the gate; everything else fails closed. ──────────────────────────── */

test('the pure gate permits ON only when BOTH states are approved, and fails closed otherwise', () => {
  const gate = phpFunction(LIB, 'automation_approval_gate');
  assert.match(gate, /\$subjectState === MP_APPROVAL_APPROVED && \$scriptState === MP_APPROVAL_APPROVED/, 'both must be approved to permit');
  // The DB wrappers catch Throwable and return null / refuse — never a driver message.
  for (const fn of ['automation_approval_decisions_for', 'automation_approval_fetch_subject']) {
    const body = phpFunction(LIB, fn);
    assert.match(body, /catch\s*\(\s*Throwable/, `${fn} must catch Throwable and fail closed`);
    assert.match(body, /return null/, `${fn} must return null on failure (fail closed)`);
  }
  // Only 'approved'/'rejected' are honoured as decision values; anything else is malformed (fail closed).
  const resolve = phpFunction(LIB, 'automation_approval_resolve');
  assert.match(resolve, /return MP_APPROVAL_MALFORMED/, 'an unknown decision value must fail closed as malformed');
  // production_ready is never set true anywhere in the library.
  assert.ok(!/production_ready['"]?\s*(=>|[:=])\s*true/i.test(LIB), 'the library must never set production_ready true');
});

/* ── 5. Toggle enforcement: ON runs master gate + the ATOMIC version-bound approval context; OFF is
      unconditional and never consults approval storage. ─────────────────────────────────────────────── */

test('schedule/automation ON toggles apply the version-bound approval gate ATOMICALLY; OFF is unconditional', () => {
  const s = phpFunction(SCR, 'schedule_set_enabled');
  const a = phpFunction(AUTO, 'automation_set_enabled');
  for (const [name, fn, table] of [['schedule_set_enabled', s, 'script_schedules'], ['automation_set_enabled', a, 'automations']]) {
    // The Phase 4A.2 master gate stays FIRST and returns its refusal before any mutation.
    assert.match(fn, /mp_toggle_decision\(/, `${name} must keep the Phase 4A.2 master-gate check first`);
    assert.match(fn, /if\s*\(\s*!\$d\['ok'\]\s*\)\s*return \$d;/, `${name} must return the master-gate refusal before touching the row`);
    // OFF is unconditional containment: mp_set_row_enabled(...false), returned BEFORE the approval context.
    assert.match(fn, new RegExp(`if\\s*\\(\\s*!\\$on\\s*\\)\\s*return mp_set_row_enabled\\('${table}', \\$id, false\\)`), `${name}: OFF must be an unconditional mp_set_row_enabled(false)`);
    // ON path: fail closed if the approval library is absent, then enter the ATOMIC guarded context, and
    // enable INSIDE its callback from the LOCKED subject — so approval never writes is_enabled outside it.
    assert.match(fn, /function_exists\('automation_approval_guarded'\)/, `${name} must fail closed when the approval library is absent`);
    assert.match(fn, /automation_approval_guarded\(/, `${name} must apply the approval gate via the atomic guarded context`);
    assert.ok(fn.indexOf('automation_approval_guarded') > fn.indexOf('if (!$on)'), `${name}: OFF must not reach the approval context`);
    assert.match(fn.slice(fn.indexOf('automation_approval_guarded')),
      new RegExp(`mp_set_row_enabled\\('${table}', \\(int\\)\\$ctx\\['subject'\\]\\['id'\\], true\\)`),
      `${name}: the ON enable must run inside the guarded callback, from the LOCKED subject row`);
  }
  // The transactionally-stable context: opens a transaction, locks subject + referenced script + BOTH decision
  // ranges in a deterministic order, recomputes BOTH states from the LOCKED rows, permits ONLY when both are
  // approved, and commits ONLY after the protected op succeeds (else rolls back). Never nests; leaks no error.
  const guarded = phpFunction(LIB, 'automation_approval_guarded');
  assert.match(guarded, /beginTransaction\s*\(/, 'the guarded context must open a transaction');
  assert.match(guarded, /mp_lock_row\(\$pdo, \$subjTable, \$id\)/, 'must lock the subject row FOR UPDATE');
  assert.match(guarded, /mp_lock_row\(\$pdo, 'scripts', \$scriptId\)/, 'must lock the referenced script row FOR UPDATE');
  assert.match(guarded, /mp_lock_decisions\(\$pdo, \$kind, \$id\)/, 'must lock the subject decision range');
  assert.match(guarded, /mp_lock_decisions\(\$pdo, 'script', \$scriptId\)/, 'must lock the script decision range');
  assert.match(guarded, /automation_approval_subject_state\(/, 'must recompute the subject state from locked data');
  assert.match(guarded, /automation_approval_script_state\(/, 'must recompute the script state from locked data');
  assert.match(guarded, /\$subjectState !== MP_APPROVAL_APPROVED \|\| \$scriptState !== MP_APPROVAL_APPROVED/, 'must permit ONLY when BOTH are approved');
  assert.match(guarded, /rollBack\s*\(/, 'must roll back on refusal / failure');
  assert.match(guarded, /->commit\s*\(\)/, 'must commit only after the protected op succeeds');
  assert.match(guarded, /inTransaction\s*\(\)/, 'must refuse to nest inside an existing transaction');
  assert.ok(!/getMessage\s*\(/.test(guarded), 'the guarded context must not surface a driver/lock message');
  // Deterministic, deadlock-safe lock order: subject row → script row → subject decisions → script decisions.
  assert.ok(guarded.indexOf("mp_lock_row($pdo, $subjTable") < guarded.indexOf("mp_lock_row($pdo, 'scripts'"), 'lock order: subject row before script row');
  assert.ok(guarded.indexOf("mp_lock_row($pdo, 'scripts'") < guarded.indexOf('mp_lock_decisions($pdo, $kind'), 'lock order: script row before subject decisions');
  // The lock helpers use FOR UPDATE on whitelisted tables/ranges only.
  assert.match(phpFunction(LIB, 'mp_lock_row'), /FOR UPDATE/, 'mp_lock_row must SELECT ... FOR UPDATE');
  // T-7 (2026-08-10): the in_array whitelist + interpolated "FROM $table" became a CLOSED match()
  // with three literal branches — an interpolated table name is invisible to both tenancy
  // scanners — refusing any other table exactly as before, and each lock now carries its
  // ownership predicate (scripts use the catalogue form: a built-in NULL-tenant script is
  // lockable by the tenant approving it).
  assert.match(phpFunction(LIB, 'mp_lock_row'),
    /'scripts'\s*=>\s*tenant_prepare\(\$pdo, 'SELECT \* FROM scripts WHERE id=\? AND \(tenant_id IS NULL OR tenant_id=\?\) FOR UPDATE'\)/,
    'scripts lock: literal, catalogue-predicated');
  assert.match(phpFunction(LIB, 'mp_lock_row'),
    /'script_schedules'\s*=>\s*tenant_prepare\(\$pdo, 'SELECT \* FROM script_schedules WHERE id=\? AND tenant_id=\? FOR UPDATE'\)/,
    'schedule lock: literal, strict ownership');
  assert.match(phpFunction(LIB, 'mp_lock_row'),
    /'automations'\s*=>\s*tenant_prepare\(\$pdo, 'SELECT \* FROM automations WHERE id=\? AND tenant_id=\? FOR UPDATE'\)/,
    'automation lock: literal, strict ownership');
  assert.match(phpFunction(LIB, 'mp_lock_row'), /default\s*=>\s*null/,
    'any other table refuses — the whitelist stays closed');
  assert.match(phpFunction(LIB, 'mp_lock_decisions'), /ORDER BY id FOR UPDATE/, 'mp_lock_decisions must lock the ordered decision range FOR UPDATE');
  // The approval library never DIRECTLY writes is_enabled (the enable happens only via the injected callback).
  assert.ok(!/UPDATE[^;]*is_enabled/i.test(LIB), 'the approval library must never directly UPDATE is_enabled');
});

/* ── 6. Dispatch enforcement: both engines run the ATOMIC guarded context before any job, dispatch the
      LOCKED script snapshot, never call the manual runner, and print only safe aggregate reasons. ────── */

test('both autonomous dispatchers gate every job through the atomic approval context and print safe reasons', () => {
  for (const [name, cron] of [['script_dispatch.php', CRON1], ['automation_run.php', CRON2]]) {
    // Loads the approval library defensively (is_file guard so the hermetic containment tests do not break).
    assert.match(cron, /is_file\(\$mpApprovalLib\)\s*\)\s*require_once/, `${name} must load the approval library with an is_file guard`);
    // Fails closed when the approval context is unavailable, and reserves/dispatches ONLY through it.
    assert.match(cron, /function_exists\('automation_approval_guarded'\)/, `${name} must fail closed if the approval context is absent`);
    assert.match(cron, /automation_approval_guarded\(/, `${name} must gate dispatch through the atomic guarded context`);
    // The autonomous job is enqueued from the LOCKED script snapshot, using the GUARDED transaction PDO, INSIDE
    // the guarded callback. The cron NEVER calls the manual runner script_run_on_agent (human-only, byte-identical).
    assert.match(cron, /mp_enqueue_locked_script\(\$ctx\['pdo'\], \$ctx\['script'\],/, `${name} must enqueue the LOCKED snapshot through the guarded transaction PDO`);
    assert.ok(!/script_run_on_agent\s*\(/.test(cron), `${name} must NOT call the manual runner script_run_on_agent`);
    // Correction 1 — the enqueue RESULT is inspected: a failed enqueue returns a failed protected result, so the
    // whole guarded transaction rolls back (claim/reservation + every job + run_count) and it is never "fired".
    assert.match(cron, /empty\(\$enq\['ok'\]\)\)\s*return \['ok' => false/, `${name} must fail the protected result when an enqueue fails (full rollback)`);
    // The enqueue happens AFTER the guarded context opens (i.e. after the approval revalidation), never before.
    // Match the precise CALL (…($ctx['pdo']…) so a header comment that merely names the helper can't skew it.
    assert.ok(cron.indexOf('automation_approval_guarded') < cron.indexOf("mp_enqueue_locked_script($ctx"), `${name}: the approval context must precede the enqueue`);
    // Safe aggregate output ONLY: bounded reason counts via $bump, no raw driver/PDO/exception message, and
    // never the approval error text / fingerprint / per-state detail (the cron reads only $res ok/reason).
    assert.match(cron, /\$bump\(/, `${name} must count safe aggregate reason buckets`);
    assert.ok(!/getMessage\s*\(/.test(cron), `${name} must not print a raw exception/PDO message`);
    assert.ok(!/\$res\['(?:error|fingerprint|subject_state|script_state)'\]/.test(cron), `${name} must not surface the approval error/fingerprint/state`);
    // A top-level failure exits non-zero WITHOUT leaking details (safe aggregate line + exit code only).
    assert.match(cron, /catch\s*\(\s*Throwable[^)]*\)\s*\{\s*\$bump\('internal_error'\)/, `${name} must catch a top-level Throwable into a safe bucket`);
    assert.match(cron, /exit\(\$hadError \? 1 : 0\)/, `${name} must exit non-zero on a top-level failure, without detail`);
  }
  // The scheduled dispatcher claims last_run_at INSIDE the guarded transaction (a non-approved schedule is
  // never stamped): the claim UPDATE appears after the guarded context opens.
  assert.ok(CRON1.indexOf('automation_approval_guarded') < CRON1.indexOf('last_run_at=?'), 'script_dispatch: the approval context must precede the last_run_at claim');
  // The event dispatcher reserves the automation_runs row INSIDE the guarded transaction, before the job.
  assert.ok(CRON2.indexOf('automation_approval_guarded') < CRON2.indexOf('INSERT INTO automation_runs'), 'automation_run: the approval context must precede the reservation');
  // Correction 1 — the event dispatcher binds the CONFIRMED positive job id to the reservation and confirms the
  // binding update landed before reporting fired (so a reservation without a real job can never read as fired).
  assert.match(CRON2, /UPDATE automation_runs SET job_id=\? WHERE id=\?/, 'automation_run must bind the job id to the reservation');
  assert.match(CRON2, /\$bind->rowCount\(\) !== 1\)\s*return \['ok' => false/, 'automation_run must confirm the job-id binding landed before fired');
  assert.ok(CRON2.indexOf("mp_enqueue_locked_script($ctx") < CRON2.indexOf('SET job_id=?'), 'automation_run: the job id is bound only after a confirmed enqueue');
  // Approved candidate-alert hardening — the alert is re-read (still open, agent still non-archived) inside the
  // protected transaction BEFORE the reservation, so a stale list entry cannot fire.
  assert.match(CRON2, /FROM alerts a JOIN agents ag[^;]*a\.status='open' AND ag\.is_archived=0/, 'automation_run must re-read the candidate alert (open, non-archived) under the transaction');
  assert.ok(CRON2.indexOf("a.status='open' AND ag.is_archived=0") < CRON2.indexOf('INSERT INTO automation_runs'), 'automation_run: the alert re-read must precede the reservation');
  // Both engines still enqueue with the ARRAY-returning helper and read its structured result (never a 0).
  assert.match(CRON1, /\$enq = mp_enqueue_locked_script\(/, 'script_dispatch must capture the structured enqueue result');
  assert.match(CRON2, /\$enq = mp_enqueue_locked_script\(/, 'automation_run must capture the structured enqueue result');
});

test('the autonomous enqueue helper takes the guarded PDO, returns a structured result, and confirms job id + run-count', () => {
  const enq = phpFunction(SCR, 'mp_enqueue_locked_script');
  assert.match(enq, /function mp_enqueue_locked_script\(PDO \$pdo, array \$script, int \$agentId\): array/, 'must take the guarded PDO and return an array');
  assert.ok(!/\bdb\(\)/.test(enq), 'must use the injected PDO, never db()');
  assert.match(enq, /mp_enqueue_precheck\(/, 'must validate the snapshot + target via the pure precheck');
  assert.match(enq, /\$jid <= 0\)\s*return \['ok' => false/, 'must require a positive job id (never return 0)');
  assert.match(enq, /run_count=run_count\+1/, 'must increment run_count after the insert');
  assert.match(enq, /\$upd->rowCount\(\) !== 1\)\s*return \['ok' => false/, 'must confirm the run-count update affected the locked script row');
  assert.ok(!/getMessage\s*\(/.test(enq), 'must not surface a driver message');
  // The pure precheck enumerates the runnable contract with no database access.
  const pre = phpFunction(SCR, 'mp_enqueue_precheck');
  assert.match(pre, /in_array\(\$platform, \['powershell', 'cmd'\], true\)/, 'precheck must require a runnable platform');
  assert.match(pre, /in_array\(\(string\)\(\$script\['language'\] \?\? ''\), \['powershell', 'cmd'\], true\)/, 'precheck must require a runnable language');
  assert.match(pre, /array_key_exists\('body', \$script\)/, 'precheck must require the body field');
  assert.match(pre, /\$agentId <= 0/, 'precheck must require a positive agent id');
  assert.ok(!/->prepare\(|\bdb\(\)/.test(pre), 'precheck must be pure (no DB)');
  // The scheduled dispatcher rolls last_run_at + earlier jobs back on any enqueue failure (returns a failed
  // protected result rather than "fired").
  assert.match(CRON1, /if \(empty\(\$enq\['ok'\]\)\) return \['ok' => false/, 'script_dispatch must fail the protected result (and roll back the claim + earlier jobs) on an enqueue failure');
});

test('a scheduled dispatch fires only when at least one job was created (zero-target schedules never fire)', () => {
  const cb = CRON1;
  // Closeout Correction 1 — targets are resolved from the LOCKED row BEFORE the last_run_at claim; a zero-target
  // schedule returns skipped before claiming, so the whole transaction rolls back (no claim, no job, not fired).
  assert.ok(cb.indexOf('schedule_scope_agents(') < cb.indexOf('last_run_at=?'), 'targets must be resolved before the last_run_at claim');
  assert.match(cb, /if \(!\$agents\) return \['ok' => false, 'reason' => 'skipped'\]/, 'a zero-target schedule must return skipped');
  assert.ok(cb.indexOf('if (!$agents)') < cb.indexOf('last_run_at=?'), 'the zero-target check must precede the claim (leaving last_run_at unchanged)');
  // Confirmed successful enqueues are counted, and "fired" requires the count to be greater than zero.
  assert.match(cb, /\$made\+\+;/, 'the dispatcher must count confirmed successful enqueues');
  assert.match(cb, /if \(\$made < 1\) return \['ok' => false, 'reason' => 'skipped'\]/, 'fired requires at least one job created');
  assert.ok(cb.indexOf('if ($made < 1)') < cb.indexOf("['ok' => true, 'reason' => 'fired']"), 'the made>0 check must precede the fired return');
  // Still no leak of target ids, schedule ids, names, SQL, or driver text.
  assert.ok(!/getMessage\s*\(/.test(cb), 'script_dispatch must not surface a driver message');
});

test('every operator-visible material field is rendered from the review context, never from a collection list row', () => {
  // Closeout Correction 2 — the collection lists may establish iteration order + subject id ONLY; every material
  // field comes from the one automation_approval_review_context() result behind the token.
  assert.ok(!/\$s\['(?:name|version|language|platform|risk_level|generated_by_ai|review_required|ai_review_status|body)'\]/.test(PAGE),
    'no script material field may be read from the $s list row');
  assert.ok(!/\$sc\['(?:name|script_name|scope_type|scope_id|recurrence|at_time|dow|interval_min|is_enabled)'\]/.test(PAGE),
    'no schedule material field may be read from the $sc list row');
  assert.ok(!/\$au\['(?:name|script_name|match_rule|match_severity|scope_type|scope_id|cooldown_min|max_per_day|is_enabled)'\]/.test(PAGE),
    'no automation material field may be read from the $au list row');
  // The rendered subject/script/referenced-script come from the fetched context.
  assert.match(PAGE, /\$sub\s*=\s*\$ctx\['script'\]/, 'the script renderer takes its subject from $ctx[script]');
  assert.match(PAGE, /\$sub\s*=\s*\$ctx\['subject'\]/, 'the schedule/automation renderer takes its subject from $ctx[subject]');
  assert.match(PAGE, /\$scr\s*=\s*\$ctx\['script'\]/, 'the referenced-script name comes from $ctx[script]');
  // History + the "matches current revision" comparison use the SAME context — no separate current-fingerprint fetch.
  assert.ok(!/automation_approval_current_fingerprint\s*\(/.test(PAGE), 'the page must not perform a separate current-fingerprint fetch');
  assert.match(PAGE, /\$decisionUi\(\$ctx, \$token, \$focus === /, 'the decision UI + history are built from the review context (with a server-side focus flag)');
  const dui = PAGE.slice(PAGE.indexOf('$decisionUi = static'), PAGE.indexOf('$issueReviewToken'));
  assert.match(dui, /\$ctx\['history'\]/, 'the history table must use $ctx[history]');
  assert.match(dui, /\$ctx\['fingerprint'\]/, 'the "matches current" label must use $ctx[fingerprint]');
  // A non-reviewable subject renders a neutral unavailable state (no fall-back to a stale collection-row field).
  assert.match(PAGE, /Current revision unavailable/, 'a non-reviewable subject must render a neutral unavailable state');
  // The review context exposes its own decision history so badge/history/fields/token share ONE fetch.
  assert.match(phpFunction(LIB, 'automation_approval_review_context'), /'history' =>/, 'review_context must return the subject decision history');
});

/* ── 7b. Corrections 2/3/4 — reviewed-revision binding, approval-cannot-activate, truthful effective copy. ── */

test('a decision is bound to a server-side single-use review token, never to whatever is current at POST', () => {
  // A server-side, single-use, opaque review token bound to (subject, expected fingerprint, admin, expiry).
  assert.match(PAGE, /mp_review_tokens/, 'the page must keep a server-side review-token store');
  assert.match(PAGE, /random_bytes\(/, 'the review token must be cryptographically random');
  assert.match(PAGE, /\$_POST\['review_token'\]/, 'the POST must carry only the opaque review token');
  assert.match(PAGE, /unset\(\$_SESSION\['mp_review_tokens'\]\[\$token\]\)/, 'the review token must be single-use (consumed on a decision attempt)');
  // Validated against THIS admin + subject type + id + expiry before recording.
  assert.match(PAGE, /\(string\)\(\$tmeta\['t'\] \?\? ''\) === \$kind/, 'the token must match the subject type');
  assert.match(PAGE, /\(int\)\(\$tmeta\['id'\] \?\? 0\) === \$id/, 'the token must match the subject id');
  assert.match(PAGE, /\(int\)\(\$tmeta\['uid'\] \?\? -1\) === \(int\)\$user\['id'\]/, 'the token must belong to the deciding admin');
  assert.match(PAGE, /\(int\)\(\$tmeta\['exp'\] \?\? 0\) > time\(\)/, 'the token must be unexpired');
  // Closeout Correction 3: the POST also requires the server-stored token fingerprint to be well-formed 64-hex.
  assert.match(PAGE, /preg_match\('\/\^\[0-9a-f\]\{64\}\$\/', \(string\)\(\$tmeta\['fp'\] \?\? ''\)\) === 1/, 'the POST must require the stored token fingerprint to be 64-hex');
  // The server-stored expected fingerprint (never a browser value) is passed into the recorder.
  assert.match(PAGE, /automation_approval_record\(\$kind, \$id, \$want, \$note, \(int\)\$user\['id'\], \(string\)\(\$tmeta\['fp'\] \?\? ''\)\)/, 'the expected fingerprint must be passed from the server-side token, not the browser');
  assert.ok(!/\$_POST\[['"]fingerprint/.test(PAGE), 'the page must never read a fingerprint from the browser');
  // Bounded store: pruned of expired tokens and capped.
  assert.match(PAGE, /\(int\)\(\$meta\['exp'\] \?\? 0\) <= \$nowTs\)\s*unset/, 'the token store must prune expired tokens');
  assert.match(PAGE, /array_slice\(\$_SESSION\['mp_review_tokens'\]/, 'the token store must be capped (oldest dropped)');
  // GET renders the body + the token expected fingerprint from ONE review context, so they cannot diverge.
  assert.match(PAGE, /automation_approval_review_context\(/, 'the page must build one internally-consistent review context');
  assert.match(PAGE, /\$issueReviewToken\(\$ctx\)/, 'the token expected fingerprint must come from the review context');
});

test('record binds the reviewed revision under lock and refuses to be the activation of an already-live item', () => {
  const rec = phpFunction(LIB, 'automation_approval_record');
  // Correction 2: the decision is bound to the server-stored expected fingerprint, compared UNDER LOCK; a
  // changed revision rolls back. The inserted fingerprint is always the recomputed locked $fp (never a browser value).
  assert.match(rec, /string \$expectedFp = ''/, 'record must take a server-stored expected fingerprint');
  // Closeout Correction 3: a reviewed-revision fingerprint is MANDATORY — a missing/malformed expectedFp fails
  // closed BEFORE any DB work, and the under-lock comparison is UNCONDITIONAL (no "!== ''" bypass).
  assert.match(rec, /preg_match\('\/\^\[0-9a-f\]\{64\}\$\/', \$expectedFp\) !== 1/, 'record must require a valid 64-hex expected fingerprint before any DB work');
  assert.match(rec, /if \(!hash_equals\(\$fp, \$expectedFp\)\)/, 'record must ALWAYS compare the locked fingerprint to the expected one');
  assert.ok(!/\$expectedFp !== ''/.test(rec), 'record must not skip revision binding when the expected fingerprint is empty');
  assert.ok(rec.indexOf('$expectedFp') < rec.indexOf('INSERT INTO automation_approval_decisions'), 'the expected-fingerprint gate must precede the insert');
  assert.ok(!/\$_POST/.test(rec), 'record must never read a browser value directly');
  // Correction 3: an APPROVAL is refused (under lock) when it would complete prerequisites for a live item.
  assert.match(rec, /mp_approval_activation_guard\(\$kind, \$decision, \(int\)\(\$subject\['is_enabled'\] \?\? 0\), \$refEnabled\)/, 'an approval must run the activation guard from the locked subject');
  assert.match(rec, /COUNT\(\*\) FROM script_schedules WHERE script_id=\? AND is_enabled=1/, 'a script approval must count enabled referencing schedules');
  assert.match(rec, /COUNT\(\*\) FROM automations WHERE script_id=\? AND is_enabled=1/, 'a script approval must count enabled referencing automations');
  assert.ok(rec.indexOf('mp_approval_activation_guard') < rec.indexOf('INSERT INTO automation_approval_decisions'), 'the activation guard must precede the insert');
  // Correction 4: the recorder surfaces the effective + subject/script states so the caller can be truthful.
  assert.match(rec, /'effective_state' => \$effective/, 'record must return the effective state');
  assert.match(rec, /'subject_state' => \$subjStateOut/, 'record must return the subject state');
  // Still append-only, still no browser-fingerprint authority, still no driver message.
  assert.ok(!/\bUPDATE\b/.test(rec) && !/\bDELETE\b/.test(rec), 'recording stays append-only — no UPDATE/DELETE of a decision');
});

test('the pure activation guard blocks a live-item approval, and the success copy never implies activation', () => {
  const g = phpFunction(LIB, 'mp_approval_activation_guard');
  assert.match(g, /\$decision !== 'approved'\) return null/, 'rejection is always allowed (safe containment)');
  assert.match(g, /\$enabledReferencingCount > 0/, 'a script referenced by an enabled item blocks its approval');
  assert.match(g, /\$subjectEnabled === 1/, 'an On schedule/automation blocks its own approval');
  // Truthful success copy lives in the pure composer + the page uses it with the returned effective state.
  const flash = phpFunction(LIB, 'mp_approval_success_flash');
  assert.match(flash, /Nothing was turned on\./, 'the success copy must state nothing was turned on');
  for (const claim of [/\brunnable\b/i, /\bactivated\b/i, /production-ready/i, /\bhealthy\b/i]) {
    assert.doesNotMatch(flash, claim, `the success copy must not imply ${claim}`);
  }
  assert.match(PAGE, /mp_approval_success_flash\(\$want, mp_approval_effective_label\(\$eff,/, 'the page flash must use the returned effective state');
  assert.match(PAGE, /\$r\['effective_state'\]/, 'the page must read the recorded effective state for the flash');
  // The old copy that ignored the effective state is gone.
  assert.ok(!/This does not turn anything on\./.test(PAGE), 'the page must no longer use the effective-state-blind success copy');
});

/* ── 7. The admin approval page contract. ─────────────────────────────────────────────────────────── */

test('the approval page is admin-only, CSRF+PRG, confirm-popup, server-side-fingerprint, append-only, no activation', () => {
  const code = stripPhpComments(PAGE);
  assert.match(code, /require_admin\s*\(/, 'the page must be admin-only');
  assert.match(code, /enforce_https\s*\(/, 'the page must enforce HTTPS');
  assert.match(code, /csrf_check\s*\(/, 'POST must be CSRF-checked');
  // Post/Redirect/Get.
  assert.match(code, /header\('Location: automation_approvals\.php'\)/, 'must Post/Redirect/Get');
  // Confirmation is a plain browser "Are you sure?" popup on each decision form (founder decision
  // 2026-07-29 — typed phrases removed everywhere). The typed-phrase input and its server-side check
  // must be gone; the real boundary stays server-side (CSRF + single-use review token + recomputed
  // fingerprint), never the popup.
  assert.match(PAGE, /onsubmit="return confirm\('Approve this exact revision\?/, 'approve must use a plain Are-you-sure popup');
  assert.match(PAGE, /onsubmit="return confirm\('Reject this exact revision\?/, 'reject must use a plain Are-you-sure popup');
  assert.doesNotMatch(PAGE, /confirm_phrase/, 'the typed-phrase input must be gone from the markup');
  assert.doesNotMatch(code, /\$phrase/, 'the server must no longer check a typed phrase');
  // Only approve/reject; NO master/enable/toggle/execution/history-mutation/AI/job control.
  assert.match(code, /automation_approval_record\(/, 'the only mutation is recording an approve/reject decision');
  for (const forbidden of [/schedule_set_enabled\s*\(/, /automation_set_enabled\s*\(/, /mp_set_row_enabled\s*\(/,
    /script_run_on_agent\s*\(/, /->\s*query\(\s*['"]\s*UPDATE/i, /DELETE\s+FROM/i, /scheduled_enabled/, /automation\.enabled/]) {
    assert.doesNotMatch(code, forbidden, `the approval page must not carry a mutation/activation/AI/history-delete path (${forbidden})`);
  }
  // Phase 4A.8: the page also reviews/decides the assistant approval SUBJECT, so the read-only approval
  // helpers ai_assistant_review_context() / ai_assistant_record_decision() / ai_provider_catalog() /
  // ai_enabled() are legitimate. But it must never INVOKE AI: any ai_* call outside that exact
  // allow-list (generation, analysis, provider dispatch, HTTP) fails closed.
  const aiAllowed = new Set(['ai_assistant_review_context', 'ai_assistant_record_decision', 'ai_provider_catalog', 'ai_enabled']);
  const aiCalls = [...new Set([...code.matchAll(/(ai_[a-z_]*)\s*\(/g)].map((m) => m[1]))].sort();
  assert.deepEqual(aiCalls.filter((f) => !aiAllowed.has(f)), [],
    'the approval page must never invoke an AI path (only the 4A.8 approval helpers are allowed)');
  // Never trust a browser-submitted fingerprint; the server recomputes it.
  assert.ok(!/\$_POST\[['"]fingerprint/.test(PAGE), 'the page must never read a fingerprint from the browser');
  // No client-side network call.
  for (const net of [/fetch\s*\(/, /XMLHttpRequest/, /navigator\.sendBeacon/, /<script/i]) {
    assert.doesNotMatch(PAGE, net, `the page must issue no JS network request (${net})`);
  }
  // The body is shown ESCAPED in a non-editable <pre> (no <textarea> for the body), from the review context.
  assert.match(PAGE, /<pre[^>]*>[^<]*<\?= e\(\(string\)\$sub\['body'\]\)/, 'the body must be shown escaped in a read-only <pre> from $ctx');
  assert.ok(!/<textarea/i.test(PAGE), 'the page must not make the body editable');
  const auditLine = PAGE.match(/audit\([^;]*;/);
  assert.ok(auditLine, 'the page must audit a decision');
  assert.ok(!/body/i.test(auditLine[0]) && !/fingerprint/i.test(auditLine[0]) && !/note/i.test(auditLine[0]),
    'the audit line must not include the body, fingerprint, or note');
});

test('automation_approval_record records append-only INSIDE a locked transaction and confirms before success', () => {
  const rec = phpFunction(LIB, 'automation_approval_record');
  // Transactional: opens a transaction, locks the material subject row + decision range, computes the
  // fingerprint from the LOCKED rows (never a browser value), and inserts append-only.
  assert.match(rec, /beginTransaction\s*\(/, 'must record inside a transaction');
  assert.match(rec, /mp_lock_row\(\$pdo, \$subjTable, \$id\)/, 'must lock the subject row FOR UPDATE');
  assert.match(rec, /mp_lock_decisions\(\$pdo, \$kind, \$id\)/, 'must gap-lock the decision range it inserts into');
  assert.match(rec, /mp_locked_fingerprint\(\$kind, \$subject, \$script\)/, 'must compute the fingerprint from the LOCKED rows');
  assert.match(rec, /preg_match\('\/\^\[0-9a-f\]\{64\}\$\/'/, 'must validate the fingerprint shape');
  assert.match(rec, /rejected['"]\s*&&\s*trim\(\$note\) === ''/, 'rejection must require a non-empty reason');
  assert.match(rec, /INSERT INTO automation_approval_decisions/, 'a decision is an append-only INSERT');
  assert.match(rec, /SELECT[^;]*FROM automation_approval_decisions WHERE id=\?/, 'must read the inserted row back');
  assert.match(rec, /hash_equals\(\$fp,\s*\(string\)\$row\['fingerprint'\]\)/, 'must confirm the stored fingerprint on read-back');
  // Recompute the fingerprint while the rows remain locked and confirm it is UNCHANGED (no concurrent edit),
  // and confirm the inserted row is the NEWEST decision for that fingerprint.
  assert.match(rec, /hash_equals\(\$fp,\s*mp_locked_fingerprint\(/, 'must recompute + confirm the fingerprint under lock');
  assert.match(rec, /\$bestId !== \$newId/, 'must confirm the inserted row is the newest decision for the fingerprint');
  // COMMIT only after all confirmation; any anomaly rolls back (no success, no audit — the caller audits only
  // a returned ok). Append-only: no UPDATE/DELETE of a decision; never surfaces a driver message.
  assert.match(rec, /->commit\s*\(\)/, 'must commit only after confirmation');
  assert.match(rec, /rollBack\s*\(/, 'any mismatch/failure must roll back');
  assert.ok(!/\bUPDATE\b/.test(rec) && !/\bDELETE\b/.test(rec), 'recording is append-only — no UPDATE/DELETE');
  assert.ok(!/getMessage\s*\(/.test(rec), 'must not surface a driver message');
});

test('the approval page badges the EFFECTIVE state and flags an enabled-but-unapproved subject', () => {
  // The schedule/automation headline badge combines subject + referenced-script state, so it cannot read
  // "Approved" while the referenced script is not approved; the separate "script:" badge stays for detail.
  assert.match(PAGE, /automation_approval_effective_state\(/, 'the page must badge the effective (subject + script) state');
  assert.match(PAGE, /'script: '/, 'the page must keep the separate referenced-script badge');
  assert.match(PAGE, /On but blocked by approval/, 'an enabled-but-unapproved subject must be flagged');
  assert.match(PAGE, /the referenced script is not approved/, 'the page must attribute a block to the referenced script when applicable');
  // The page still activates nothing (no enablement writer anywhere on it).
  assert.ok(!/mp_set_row_enabled\s*\(/.test(stripPhpComments(PAGE)), 'the approval page must not enable anything');
});

/* ── 8. Truthful readiness: production_ready stays false; nothing approved/activated. ──────────────── */

test('the Automatic Fixes page shows the EFFECTIVE approval state, names the blocking side, and stays truthful', () => {
  assert.match(HUB, /href="automation_approvals\.php"/, 'the hub must link to the approval page');
  assert.match(HUB, /\$approvalBadge\(/, 'the hub must show version-bound approval badges');
  // Truthful combined state: a schedule/automation badge is the EFFECTIVE state (subject AND referenced
  // script), so it can never read "Approved" while the referenced script is not approved; an enabled-but-
  // unapproved row is plainly labelled and the blocking side is named.
  assert.match(HUB, /automation_approval_effective_state\(/, 'the hub must combine subject + script into an effective state');
  assert.match(HUB, /On but blocked by approval/, 'an enabled-but-unapproved row must be labelled "On but blocked by approval"');
  assert.match(HUB, /the referenced script/, 'the hub must be able to attribute a block to the referenced script');
  assert.match(HUB, /Version-bound approval enforcement is installed in code/, 'the readiness copy must state approval enforcement is installed');
  assert.match(HUB, /Approval is one prerequisite/, 'the copy must state approval is one prerequisite, not authorization');
  assert.match(HUB, /No automation has been approved or activated/, 'the copy must state nothing was approved or activated');
  // The hub must not gain or lose a POST action (the read-only/containment action set is unchanged).
  const actions = [...HUB.matchAll(/name="action"\s+value="([a-z_]+)"/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(actions)].sort(), ['automation_delete', 'automation_save', 'automation_toggle',
    'playbook_add', 'schedule_delete', 'schedule_save', 'schedule_toggle', 'script_delete', 'script_save'],
    'the hub must not gain or lose a POST action');
});

test('the Phase 4A.4 doc + roadmap are honest: installed, activates nothing, production_ready false, phase incomplete', () => {
  const doc = readN('docs/PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md').toLowerCase();
  assert.match(doc, /installed in code|installs? the mechanism|installed the/, 'the doc must state the mechanism is installed in code');
  assert.match(doc, /activat/, 'the doc must address activation');
  assert.match(doc, /turns nothing on|activates nothing|no automation .*approved|approves nothing/, 'the doc must state it turns nothing on');
  assert.match(doc, /production_ready.{0,20}false|production_ready` remains false|always false/, 'the doc must state production_ready stays false');
  assert.match(doc, /append-only/, 'the doc must describe the append-only decision model');
  assert.match(doc, /fail closed|fail-closed/, 'the doc must describe fail-closed behaviour');
  assert.match(doc, /atomic|transaction|under lock|for update/, 'the doc must describe the atomic/transactional approval boundary that closes the approve→execute race');
  assert.match(doc, /migration.{0,40}(not|separate).{0,40}(applied|authoriz)|not run the migration|applying it/, 'the doc must state the migration is not applied by this sprint');
  assert.match(doc, /phase 4a remains incomplete|remains incomplete/, 'the doc must state Phase 4A remains incomplete');
  // No sensitive material in the doc.
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(doc), 'the doc must contain no IP address');

  // The roadmap records 4A.4 and names the CURRENT accepted production. The SHA comes from the shared
  // constant in _helpers.js — this test previously hard-coded 28b7b8c, which stayed frozen while production
  // advanced twice, so the guard began demanding a SHA that was no longer live.
  const roadmap = readN('docs/MILEPOST_PRODUCT_ROADMAP.md');
  assert.match(roadmap, /4A\.4/, 'the roadmap must record the Phase 4A.4 slice');
  assert.ok(roadmap.includes(CURRENT_PRODUCTION_SHA),
    `the roadmap must name the CURRENT accepted production SHA (${CURRENT_PRODUCTION_SHA})`);
  assert.match(roadmap, new RegExp('expected_current_sha=' + CURRENT_PRODUCTION_SHA),
    `the roadmap must set the next expected_current_sha to ${CURRENT_PRODUCTION_SHA}`);
  assert.match(roadmap, /Phase 4A[^.\n]*NOT complete|remains NOT complete|remains incomplete/i, 'Phase 4A must remain incomplete');
});

/* ── 9. Scope + frozen freeze. ────────────────────────────────────────────────────────────────────── */

const EXPECTED = [
  'docs/MILEPOST_PRODUCT_ROADMAP.md',
  'docs/PHASE_4A4_VERSION_BOUND_AUTOMATION_APPROVAL.md',
  'portal/db/migrations/2026-07-15_phase4a4_automation_approval_decisions.sql',
  'portal/lib/automation_approval.php',
  'portal/lib/scripts.php',
  'portal/lib/automation.php',
  'portal/cron/script_dispatch.php',
  'portal/cron/automation_run.php',
  'portal/public/automation.php',
  'portal/public/automation_approvals.php',
  'portal/tests/phase4a4_automation_approval_test.php',
  'tests/repo/phase4a4_automation_approval.test.js',
  // 13th file — Mary + Frankie-authorized narrow correction of an over-broad inherited Phase 4A.2 guard that
  // unconditionally froze automation_run.php (which this sprint must modify for event-dispatch enforcement).
  'tests/repo/phase4a2_containment.test.js',
  // 14th file — Mary + Frankie-authorized narrow correction of an over-broad inherited Phase 1D guard that
  // unconditionally froze all migrations (which this sprint must add: the approval-decisions table).
  'tests/repo/immutable_enrollment_delivery.test.js',
];

// Runtime / client-route / Mission Control / workflow / deploy paths that must stay byte-identical to main.
const FROZEN = [
  'portal/public/automation_review.php',
  'portal/lib/automation_review.php',
  'portal/tests/phase4a3_automation_review_test.php',
  'tests/repo/phase4a3_automation_review.test.js',
  'portal/public/client.php',
  'portal/lib/client_dashboard.php',
  'portal/lib/auth.php',
  'portal/lib/patch.php',
  'portal/lib/render.php',
  'portal/public/index.php',
  'portal/public/login.php',
  'portal/tests/client_dashboard_test.php',
  'docs/contracts/MILEPOST_CLIENT_DASHBOARD_ROUTE_V1.md',
  'docs/contracts/MISSION_CONTROL_READ_CONTRACT_V1.md',
  '.github/workflows/ci.yml',
  '.github/workflows/deploy-production.yml',
];

test('Phase 4A.4 touches exactly the fourteen expected paths, and nothing forbidden', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable — cannot determine the change set'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.4 change set'); return; }

  const outside = changed.filter((f) => !EXPECTED.includes(f));
  assert.deepEqual(outside, [], 'Phase 4A.4 must touch only its fourteen declared files:\n  ' + outside.join('\n  '));

  const FORBIDDEN = [
    [/^\.github\/workflows\//, 'CI/deploy workflow'],
    [/^tools\/deploy\//, 'deployment tooling'],
    [/^agent\//, 'agent or installer'],
    [/^realtime\//, 'real-time backend'],
    [/^portal\/config\//, 'config / feature switch'],
    [/^portal\/public\/assets\//, 'CSS/JS asset'],
    [/^docs\/contracts\//, 'Mission Control / client-route contract'],
    // Only the ONE new 4A.4 migration is allowed under portal/db/.
    [/^portal\/db\/(?!migrations\/2026-07-15_phase4a4_automation_approval_decisions\.sql$)/, 'other db / migration'],
  ];
  const hits = [];
  for (const f of changed) for (const [re, why] of FORBIDDEN) if (re.test(f)) hits.push(`${f} (${why})`);
  assert.deepEqual(hits, [], 'Phase 4A.4 must not touch:\n  ' + hits.join('\n  '));
  // MP_ASSET_VER (cache-buster) must not change — no CSS/JS asset was touched.
  assert.ok(!changed.includes('portal/lib/render.php'), 'render.php (MP_ASSET_VER) must not change — no asset was modified');
});

test('every frozen runtime / client-route / Mission Control / workflow path stays byte-identical to main', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.4 change set'); return; }
  const violated = FROZEN.filter((f) => changed.includes(f));
  assert.deepEqual(violated, [], 'these frozen paths must not change:\n  ' + violated.join('\n  '));

  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    for (const f of FROZEN) {
      let mainBlob;
      try { mainBlob = execFileSync('git', ['show', `${base}:${f}`], { cwd: REPO_ROOT, encoding: 'utf8' }); }
      catch { continue; }
      assert.equal(sha256(readN(f)), sha256(mainBlob.replace(/\r\n/g, '\n')), `${f} must be byte-identical to origin/main`);
    }
  }
});

test('no execution-engine bypass and no unrelated automation library changed', (t) => {
  const changed = changedFiles();
  if (changed === null) { t.skip('git unavailable'); return; }
  if (!changed.includes(SPRINT_MARKER)) { t.skip('not the Phase 4A.4 change set'); return; }
  // The AI library and the raw script runner are NOT part of this approval sprint.
  for (const f of ['portal/lib/ai.php', 'portal/lib/policy.php']) {
    assert.ok(!changed.includes(f), `${f} must not change in Phase 4A.4`);
  }
  // Manual script execution stays behaviourally unchanged: script_run_on_agent (the shared runner) is not
  // modified except by the callers; the function itself must be byte-identical to main (it lives in the
  // changed scripts.php, so assert its body is unchanged vs main).
  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    let mainScr;
    try { mainScr = execFileSync('git', ['show', `${base}:portal/lib/scripts.php`], { cwd: REPO_ROOT, encoding: 'utf8' }).replace(/\r\n/g, '\n'); } catch { return; }
    const nowRun = phpFunction(readN('portal/lib/scripts.php'), 'script_run_on_agent');
    const mainRun = phpFunction(mainScr, 'script_run_on_agent');
    assert.equal(nowRun, mainRun, 'script_run_on_agent (manual + autonomous shared runner) must be unchanged');
  }
});

/* ── 10. The authorized inherited Phase 4A.2 guard correction. ─────────────────────────────────────── */

test('the inherited Phase 4A.2 engine-file freeze is corrected: marker-gated, still forbids automation_run.php within a 4A.2 diff, ENGINE_FROZEN present', () => {
  const src = readN('tests/repo/phase4a2_containment.test.js');
  const i = src.indexOf('the cooldown / daily-cap / reservation engine file is not modified at all');
  assert.ok(i >= 0, 'the inherited engine-file freeze test must still exist');
  const block = src.slice(i, src.indexOf('});', i) + 3);

  const markerGate = "!changed.includes('portal/tests/phase4a2_containment_test.php')";
  const skip = "t.skip('not the Phase 4A.2 change set')";
  const freeze = "!changed.includes('portal/cron/automation_run.php')";

  // (3) It now gates on the Phase 4A.2 sprint marker (self-skips on later sprints)...
  assert.ok(block.includes(markerGate) && block.includes(skip), 'the freeze test must gate on the Phase 4A.2 sprint marker');
  // (4) ...but the original assertion forbidding automation_run.php during Phase 4A.2 REMAINS present...
  assert.ok(block.includes(freeze), 'the Phase 4A.2 freeze of automation_run.php must remain');
  // ...and the gate precedes the freeze, so a 4A.2-marked diff still fails closed while others self-skip.
  assert.ok(block.indexOf(markerGate) < block.indexOf(freeze), 'the marker gate must precede the automation_run.php freeze assertion');
  // Enduring merged invariant (independent of origin/main): the marker gate and its self-skip each appear
  // exactly once in the block, so the gating is present and unduplicated on PR commits AND on merged main.
  assert.equal(block.split(markerGate).length - 1, 1, 'the Phase 4A.2 marker gate must appear exactly once in the block');
  assert.equal(block.split(skip).length - 1, 1, 'the Phase 4A.2 self-skip must appear exactly once in the block');

  // (5) The ENGINE_FROZEN function-hash checks remain present and are not globally skipped.
  assert.match(src, /const ENGINE_FROZEN\s*=\s*\{/, 'ENGINE_FROZEN must remain');
  assert.match(src, /the event engine \(matching, cooldown, cap, reservation, dispatch\) is byte-identical/, 'the engine-hash byte-identical test must remain');

  // (7) RETIRED 2026-08-09 (founder ruling, Frankie — Phase 7 T-3 follow-up): a further assertion here
  // required the ENGINE_FROZEN table to be BYTE-IDENTICAL to origin/main. That was written to prove the
  // one-time 4A.4 correction re-pinned nothing — a fact about THAT sprint — but stated as a permanent
  // invariant it forbade every FUTURE reviewed re-pin: the 4A.2 guard's own contract ("a failure here
  // means behaviour changed — re-review, do not simply re-pin") presumes re-pinning after review is the
  // process, and the freeze-of-the-freeze made that process structurally impossible through a PR (first
  // hit: stamping script_save's INSERT with tenant_id under founder ruling R2). It was the same
  // pathology as the removed "sanity" assertion described below: a sprint-relative fact promoted to a
  // permanent rule. What endures instead: ENGINE_FROZEN must exist, the engine-hash test must run, the
  // marker gate and freeze must be present (asserted above) — and any hash change still fails the 4A.2
  // guard until deliberately re-pinned WITH its justification in the diff, which is the review working.
  //
  // A former "sanity" assertion here required origin/main NOT to already contain the marker gate — a
  // pre-merge-only fact about a moving branch relationship. Once this guard is on main it inverts and
  // false-fails (PR-green, then push-to-main-red). It is intentionally removed. This test now enforces
  // the PERMANENT merged invariants only — marker gate present exactly once, self-skip once, freeze
  // assertion present, ENGINE_FROZEN present — never a byte-pin against a moving branch.
});

test('the inherited Phase 1D branch-scope freeze is corrected: marker-gated, predicates + deepEqual intact, not globally skipped', () => {
  const src = readN('tests/repo/immutable_enrollment_delivery.test.js');
  // (a) Retains the Phase 1D sprint-marker constant.
  assert.match(src, /const PHP_TEST\s*=\s*'portal\/tests\/immutable_delivery_test\.php'/, 'PHP_TEST (the Phase 1D marker) must remain');

  const i = src.indexOf('no agent runtime C#, Product.wxs, or migration is changed by this branch');
  assert.ok(i >= 0, 'the Phase 1D branch-scope freeze test must still exist');
  const block = src.slice(i, src.indexOf('});', i) + 3);

  const markerGate = '!changed.includes(PHP_TEST)';
  const skip = "t.skip('not the Phase 1D change set')";
  // (b/c) It now checks the Phase 1D marker, and that check precedes computing/asserting the forbidden paths.
  assert.ok(block.includes(markerGate) && block.includes(skip), 'the freeze test must gate on the Phase 1D marker (PHP_TEST)');
  const filterAt = block.indexOf('changed.filter(');
  const assertAt = block.indexOf('assert.deepEqual(forbidden');
  assert.ok(filterAt >= 0 && block.indexOf(markerGate) < filterAt, 'the PHP_TEST marker check must precede the forbidden-path filter');
  assert.ok(assertAt > filterAt, 'the deepEqual assertion must follow the forbidden filter');
  // Enduring merged invariant (independent of origin/main): the PHP_TEST marker gate and its self-skip each
  // appear exactly once in the block, so the gating is present and unduplicated on PR commits AND merged main.
  assert.equal(block.split(markerGate).length - 1, 1, 'the Phase 1D marker gate must appear exactly once in the block');
  assert.equal(block.split(skip).length - 1, 1, 'the Phase 1D self-skip must appear exactly once in the block');
  // (d/e/f) The three forbidden predicates and the original deepEqual failure behaviour are retained.
  assert.ok(block.includes('EightWestAgent') && block.includes('.cs'), 'the agent-C# predicate must remain');
  assert.ok(block.includes('Product') && block.includes('wxs'), 'the Product.wxs predicate must remain');
  assert.ok(block.includes('portal') && block.includes('db') && block.includes('migrations'), 'the portal/db/migrations predicate must remain');
  assert.match(block, /assert\.deepEqual\(forbidden,\s*\[\]/, 'the deepEqual(forbidden, []) failure behaviour must remain');
  // (4) The file is not globally skipped/disabled (per-test `t.skip(...)` runtime skips are fine).
  assert.ok(!/\btest\.skip\s*\(|\bdescribe\.skip\s*\(|\bit\.skip\s*\(/.test(src), 'no test in the file may be globally skipped/disabled');

  // The correction changed ONLY the narrow marker gating vs main — additive only, no other line altered.
  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    let mainSrc;
    try { mainSrc = execFileSync('git', ['show', `${base}:tests/repo/immutable_enrollment_delivery.test.js`], { cwd: REPO_ROOT, encoding: 'utf8' }).replace(/\r\n/g, '\n'); } catch { return; }
    // A former "sanity" assertion here required origin/main NOT to already contain the PHP_TEST marker gate —
    // a pre-merge-only fact that inverts and false-fails once this guard is on main (PR-green, then
    // push-to-main-red). It is intentionally removed. The permanent structural invariants above (marker gate
    // present exactly once, self-skip once, predicates + deepEqual intact) plus the preservation check below
    // enforce enduring behaviour, never whether origin/main predates the correction.
    // Every pre-existing line present on main must still be present (no guard line removed or altered).
    const removed = mainSrc.split('\n').filter((ln) => ln.trim() !== '' && !src.includes(ln));
    assert.deepEqual(removed, [], 'no pre-existing line of the Phase 1D guard may be removed or altered:\n  ' + removed.join('\n  '));
  }
});
