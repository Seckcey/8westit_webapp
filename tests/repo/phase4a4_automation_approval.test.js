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
 *   5. the ON toggle requires master gate + version-bound approval; OFF never consults approval storage;
 *   6. BOTH autonomous dispatchers reconfirm approval before creating a job, skip on any non-approved state,
 *      and print only safe aggregate reasons (no names/bodies/fingerprints/SQL);
 *   7. the admin approval page is admin-only, CSRF+PRG, typed-phrase, server-side-fingerprint, append-only,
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

const { REPO_ROOT, changedFiles } = require('./_helpers');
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
const SPRINT_MARKER = PHP_TEST_REL;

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

/* ── 5. Toggle enforcement: ON requires approval; OFF never consults approval storage. ─────────────── */

test('schedule/automation ON toggles require the version-bound approval gate; OFF does not', () => {
  const s = phpFunction(SCR, 'schedule_set_enabled');
  const a = phpFunction(AUTO, 'automation_set_enabled');
  for (const [name, fn] of [['schedule_set_enabled', s], ['automation_set_enabled', a]]) {
    // The master gate stays first (Phase 4A.2), then the approval gate is applied ONLY on the ON path.
    assert.match(fn, /mp_toggle_decision\(/, `${name} must keep the Phase 4A.2 master-gate check`);
    assert.match(fn, /if\s*\(\s*\$on\s*\)\s*\{[\s\S]*mp_toggle_approval_gate\(/, `${name} must apply the approval gate on the ON path only`);
    // The approval gate is guarded so it is reached only when turning ON (never for OFF/containment).
    assert.ok(fn.indexOf('mp_toggle_approval_gate') > fn.indexOf('if ($on)'), `${name}: OFF must not reach the approval gate`);
  }
  // mp_toggle_approval_gate fails closed if the approval library is unavailable, and never writes is_enabled.
  const gate = phpFunction(SCR, 'mp_toggle_approval_gate');
  assert.match(gate, /function_exists\('automation_approval_can_enable'\)/, 'must fail closed when the approval library is absent');
  assert.ok(!/is_enabled/.test(gate), 'the approval gate must never touch is_enabled');
  // Approval decisions never modify is_enabled (the approval library issues no UPDATE of is_enabled).
  assert.ok(!/UPDATE[^;]*is_enabled/i.test(LIB), 'the approval library must never UPDATE is_enabled');
});

/* ── 6. Dispatch enforcement: both engines reconfirm approval before creating a job. ──────────────── */

test('both autonomous dispatchers reconfirm approval before any job, skip on non-approved, and print safe reasons', () => {
  for (const [name, cron] of [['script_dispatch.php', CRON1], ['automation_run.php', CRON2]]) {
    // Loads the approval library defensively (is_file guard so the hermetic containment tests do not break).
    assert.match(cron, /is_file\(\$mpApprovalLib\)\s*\)\s*require_once/, `${name} must load the approval library with an is_file guard`);
    // Calls the SAME shared approval check the ON toggle uses, and fails closed when it is unavailable.
    assert.match(cron, /automation_approval_can_enable\(/, `${name} must reconfirm approval via automation_approval_can_enable`);
    assert.match(cron, /function_exists\('automation_approval_can_enable'\)/, `${name} must fail closed if the approval library is absent`);
    // The approval check comes BEFORE any job is created (the script_run_on_agent CALL, not the header
    // comment that merely names it) or slot reserved.
    const gateAt = cron.indexOf('automation_approval_can_enable');
    const runAt = cron.indexOf('script_run_on_agent(');
    assert.ok(gateAt >= 0 && runAt >= 0 && gateAt < runAt, `${name}: the approval check must precede script_run_on_agent`);
    // A blocked row is skipped (continue) — no job, no run count. Reason buckets only, never sensitive text.
    assert.match(cron, /\$blocked\[[^\]]+\]\s*=\s*\(\$blocked\[[^\]]+\]\s*\?\?\s*0\)\s*\+\s*1;\s*continue;/, `${name}: a blocked row must be counted and skipped`);
    // No raw driver/PDO/exception message is printed, and the cron reads ONLY $ap['ok'] / $ap['reason']
    // (a safe bucket) — never the approval error text, fingerprint, or per-state detail.
    assert.ok(!/getMessage\s*\(/.test(cron), `${name} must not print a raw exception/PDO message`);
    assert.ok(!/\$ap\['(?:error|fingerprint|subject_state|script_state)'\]/.test(cron), `${name} must not surface the approval error/fingerprint/state`);
  }
  // The blocked path in the scheduled dispatcher precedes the atomic claim (no last_run_at stamp on a skip).
  const claimAt = CRON1.indexOf('last_run_at=? WHERE id=? AND last_run_at IS NULL');
  const gateAt1 = CRON1.indexOf('automation_approval_can_enable');
  assert.ok(gateAt1 >= 0 && claimAt >= 0 && gateAt1 < claimAt, 'script_dispatch: the approval check must precede the claim (no stamp on a skip)');
});

/* ── 7. The admin approval page contract. ─────────────────────────────────────────────────────────── */

test('the approval page is admin-only, CSRF+PRG, typed-phrase, server-side-fingerprint, append-only, no activation', () => {
  const code = stripPhpComments(PAGE);
  assert.match(code, /require_admin\s*\(/, 'the page must be admin-only');
  assert.match(code, /enforce_https\s*\(/, 'the page must enforce HTTPS');
  assert.match(code, /csrf_check\s*\(/, 'POST must be CSRF-checked');
  // Post/Redirect/Get.
  assert.match(code, /header\('Location: automation_approvals\.php'\)/, 'must Post/Redirect/Get');
  // Typed confirmation phrases enforced server-side.
  assert.match(PAGE, /APPROVE CURRENT REVISION/, 'approval must require the exact typed phrase');
  assert.match(PAGE, /REJECT CURRENT REVISION/, 'rejection must require the exact typed phrase');
  // Only approve/reject; NO master/enable/toggle/execution/history-mutation/AI/job control.
  assert.match(code, /automation_approval_record\(/, 'the only mutation is recording an approve/reject decision');
  for (const forbidden of [/schedule_set_enabled\s*\(/, /automation_set_enabled\s*\(/, /mp_set_row_enabled\s*\(/,
    /script_run_on_agent\s*\(/, /->\s*query\(\s*['"]\s*UPDATE/i, /DELETE\s+FROM/i, /ai_[a-z_]*\s*\(/, /scheduled_enabled/, /automation\.enabled/]) {
    assert.doesNotMatch(code, forbidden, `the approval page must not carry a mutation/activation/AI/history-delete path (${forbidden})`);
  }
  // Never trust a browser-submitted fingerprint; the server recomputes it.
  assert.ok(!/\$_POST\[['"]fingerprint/.test(PAGE), 'the page must never read a fingerprint from the browser');
  // No client-side network call.
  for (const net of [/fetch\s*\(/, /XMLHttpRequest/, /navigator\.sendBeacon/, /<script/i]) {
    assert.doesNotMatch(PAGE, net, `the page must issue no JS network request (${net})`);
  }
  // The body is shown ESCAPED in a non-editable <pre> (no <textarea> for the body), and audit carries no body.
  assert.match(PAGE, /<pre[^>]*>[^<]*<\?= e\(\(string\)\$full\['body'\]\)/, 'the body must be shown escaped in a read-only <pre>');
  assert.ok(!/<textarea/i.test(PAGE), 'the page must not make the body editable');
  const auditLine = PAGE.match(/audit\([^;]*;/);
  assert.ok(auditLine, 'the page must audit a decision');
  assert.ok(!/body/i.test(auditLine[0]) && !/fingerprint/i.test(auditLine[0]) && !/note/i.test(auditLine[0]),
    'the audit line must not include the body, fingerprint, or note');
});

test('automation_approval_record recomputes the fingerprint server-side and confirms the insert before success', () => {
  const rec = phpFunction(LIB, 'automation_approval_record');
  assert.match(rec, /automation_approval_current_fingerprint\(/, 'must recompute the fingerprint server-side');
  assert.match(rec, /preg_match\('\/\^\[0-9a-f\]\{64\}\$\/'/, 'must validate the fingerprint shape');
  assert.match(rec, /rejected['"]\s*&&\s*\$note === ''/, 'rejection must require a non-empty reason');
  assert.match(rec, /INSERT INTO automation_approval_decisions/, 'a decision is an append-only INSERT');
  assert.match(rec, /SELECT[^;]*FROM automation_approval_decisions WHERE id=\?/, 'must read the inserted row back');
  assert.match(rec, /hash_equals\(\$fp,\s*\(string\)\$row\['fingerprint'\]\)/, 'must confirm the stored fingerprint before success');
  assert.ok(!/\bUPDATE\b/.test(rec) && !/\bDELETE\b/.test(rec), 'recording is append-only — no UPDATE/DELETE');
});

/* ── 8. Truthful readiness: production_ready stays false; nothing approved/activated. ──────────────── */

test('the Automatic Fixes page links to approvals, shows approval badges, and stays truthful', () => {
  assert.match(HUB, /href="automation_approvals\.php"/, 'the hub must link to the approval page');
  assert.match(HUB, /\$approvalBadge\(/, 'the hub must show version-bound approval badges');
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
  assert.match(doc, /migration.{0,40}(not|separate).{0,40}(applied|authoriz)|not run the migration|applying it/, 'the doc must state the migration is not applied by this sprint');
  assert.match(doc, /phase 4a remains incomplete|remains incomplete/, 'the doc must state Phase 4A remains incomplete');
  // No sensitive material in the doc.
  assert.ok(!/\b(?:\d{1,3}\.){3}\d{1,3}\b/.test(doc), 'the doc must contain no IP address');

  // The roadmap records 4A.4 as installed/not-activated and keeps accepted production at 28b7b8c.
  const roadmap = readN('docs/MILEPOST_PRODUCT_ROADMAP.md');
  assert.match(roadmap, /4A\.4/, 'the roadmap must record the Phase 4A.4 slice');
  assert.ok(roadmap.includes('28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3'), 'accepted production must remain 28b7b8c');
  assert.match(roadmap, /expected_current_sha=28b7b8cdb2ee31ebdc2ace21940aab5fbfbb35d3/, 'next expected_current_sha must remain 28b7b8c');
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

test('the inherited Phase 4A.2 engine-file freeze is corrected: marker-gated, still forbids automation_run.php within a 4A.2 diff, ENGINE_FROZEN untouched', () => {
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

  // (5) The ENGINE_FROZEN function-hash checks remain present and are not globally skipped.
  assert.match(src, /const ENGINE_FROZEN\s*=\s*\{/, 'ENGINE_FROZEN must remain');
  assert.match(src, /the event engine \(matching, cooldown, cap, reservation, dispatch\) is byte-identical/, 'the engine-hash byte-identical test must remain');

  // (7) The correction changed ONLY the narrow marker gating — no function hash was re-pinned or removed, and
  // no other assertion was relaxed. Prove the ENGINE_FROZEN table and the freeze assertion are unchanged vs main.
  let base = null;
  try { base = execFileSync('git', ['rev-parse', 'origin/main'], { cwd: REPO_ROOT, encoding: 'utf8' }).trim(); } catch { /* offline */ }
  if (base) {
    let mainSrc;
    try { mainSrc = execFileSync('git', ['show', `${base}:tests/repo/phase4a2_containment.test.js`], { cwd: REPO_ROOT, encoding: 'utf8' }).replace(/\r\n/g, '\n'); } catch { return; }
    const grabEngine = (s) => { const a = s.indexOf('const ENGINE_FROZEN'); const b = s.indexOf('};', a); return a >= 0 && b >= 0 ? s.slice(a, b + 2) : null; };
    assert.equal(grabEngine(src), grabEngine(mainSrc), 'ENGINE_FROZEN must be byte-identical to main (no re-pinned/removed hashes)');
    assert.equal(mainSrc.includes(freeze), src.includes(freeze), 'the automation_run.php freeze assertion must be preserved');
    // main lacked the marker gate on this test; the correction adds it (proving the change is exactly this).
    assert.ok(!mainSrc.slice(mainSrc.indexOf('the cooldown / daily-cap / reservation engine file is not modified at all'),
      mainSrc.indexOf('});', mainSrc.indexOf('the cooldown / daily-cap / reservation engine file is not modified at all')) + 3).includes(markerGate),
      'sanity: main did not already gate this test (the correction is genuinely additive)');
  }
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
    const grabBlock = (s) => { const a = s.indexOf('no agent runtime C#, Product.wxs, or migration is changed by this branch'); return s.slice(a, s.indexOf('});', a) + 3); };
    assert.ok(!grabBlock(mainSrc).includes(markerGate), 'sanity: main did not already gate this test (the correction is genuinely additive)');
    // Every line present on main must still be present (only additive marker gating + a comment were added).
    const removed = mainSrc.split('\n').filter((ln) => ln.trim() !== '' && !src.includes(ln));
    assert.deepEqual(removed, [], 'no pre-existing line of the Phase 1D guard may be removed or altered:\n  ' + removed.join('\n  '));
  }
});
