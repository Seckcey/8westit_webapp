'use strict';
/**
 * Phase 7 / T-2 — tenant-stamped WRITE guard (test-only).
 *
 * Design: docs/PHASE_7_T0_TENANCY_DECISIONS.md §5. Founder ruling R2 (Frankie, 2026-08-09).
 *
 * WHAT THIS PROTECTS, AND WHY IT IS A SEPARATE GUARD FROM tenancy_seam.test.js.
 * T-2 lands `tenant_id` as NOT NULL DEFAULT 1. That default is deliberate and load-bearing: it makes
 * every ALTER instant and keeps the portal up (portal/lib/tenancy.php tenant_resolve() branches on
 * array_key_exists('tenant_id', $user) and current_user() does SELECT *, so the instant the column
 * exists every session reads it — a NULLable column, or a nullable-then-backfill sequence, would make
 * every already-migrated page throw TenantScopeMissing and take the operator UI down).
 *
 * But a DEFAULT is fail-OPEN on the write side. An INSERT that does not name `tenant_id` does not
 * error — it lands in tenant 1. Today that is invisible because tenant 1 is the only tenant. With a
 * second MSP it is a cross-tenant WRITE with no exception, no log line, and no way to tell afterwards
 * which rows were misfiled.
 *
 * THE SEAM CANNOT FIX THIS, WHICH IS THE WHOLE REASON THIS FILE EXISTS. tenant_prepare() returns
 * `$pdo->prepare($sql)` and never receives the params array — it can REFUSE an unscoped statement and
 * it can rewrite SQL to add a predicate, but it cannot supply a value it was never handed. So
 * "routed through the seam" is worth nothing here: a tenant_prepare()'d INSERT that omits the column
 * is exactly as fail-open as a raw one. Section 2 pins that premise, so if the seam is ever taught to
 * stamp centrally, this file gets revisited rather than quietly enforcing a world that moved on.
 *
 * Hence: an INSERT against a tenant-scoped table that does not name `tenant_id` is a build failure
 * unless the file is on the migration ledger below.
 *
 * THE LEDGER IS DEBT, AND IT ONLY SHRINKS. It starts at its MAXIMUM — 16 files / 24 INSERTs, i.e.
 * every scoped INSERT in the codebase — because when this guard was written the column did not exist
 * yet, so nothing COULD be stamped. Each T-2 follow-up slice stamps some sites and deletes the
 * paid-off entries. The assertion is an EXACT match in both directions, as in tenancy_seam.test.js:
 *   - a file not on the ledger with an unstamped scoped INSERT → NEW debt, blocked immediately;
 *   - a file on the ledger whose scoped INSERTs are all stamped → stale debt, must be removed in the
 *     same PR that stamped it, so the ledger cannot rot into a permanent allowlist.
 * The unstamped total is pinned too, so debt cannot grow inside an already-listed file. Adding an
 * entry is NOT the fix; naming the column is.
 *
 * Runs in CI via the existing `node --test "tests/repo/*.test.js"` job. That quoted glob is already
 * pinned by tests/repo/ci_workflow.test.js, so this file does not re-assert it — a duplicated
 * constant is exactly how the production-SHA guards came to enforce a falsehood (see
 * tests/repo/_helpers.js), and a second copy of an invariant is a second thing to forget.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const SEAM_FILE = 'portal/lib/tenancy.php';
const SEAM = readN(SEAM_FILE);

/** Scanned for scoped INSERTs. Identical to tenancy_seam.test.js on purpose — one world, not two. */
const SCAN_ROOTS = ['portal/lib', 'portal/public', 'portal/cron'];

/** The seam owns this SQL vocabulary. (It holds no INSERT today; exempt for the same reason.) */
const EXEMPT = new Set([SEAM_FILE]);

/**
 * MIGRATION LEDGER — files holding an INSERT against a tenant-scoped table that does not name
 * `tenant_id`. Frozen at 16 files / 24 INSERTs on 2026-08-09 alongside the T-2 schema; T-3 cleared
 * 21 of the 24 the same day (session-derivable sites via tenant_require(), setup.php from the
 * explicit bootstrap constant, SSO provisioning from the resolved `8west:tenant` claim, and two
 * dead pre-migration INSERT variants removed outright).
 *
 * NOT THE SAME LIST as tenancy_seam.test.js's ledger. That one lists files whose SQL bypasses the
 * seam (reads included, cron-heavy); this one lists files whose WRITES are unstamped. Paying off
 * one does not pay off the other: routing an INSERT through tenant_query() clears the seam ledger
 * and changes NOTHING here.
 *
 * THE THREE THAT REMAIN are each blocked by something REAL, not by neglect:
 *   - portal/lib/alerts.php — the alert_enqueue() INSERT into alert_deliveries, and
 *   - portal/lib/svc_notify.php — the svc_outbox INSERT (whose catch(Throwable) → error_log now
 *     re-throws tenancy refusals, so a missed stamp can no longer fail silently):
 *     both are reached from cron and the svc ingest channel with no session and no bound tenant,
 *     so their tenant must be derived from DATA LINEAGE (alert → agent → client → tenant), which
 *     lands with the cron per-tenant loop / service-channel tenant claim — NOT by guessing here;
 *   - portal/lib/scripts.php — script_save()'s INSERT is session-derivable and WAS stamped during
 *     T-3, then reverted: script_save is inside the Phase 4A.2 ENGINE_FROZEN hash pin, and the
 *     Phase 4A.4 meta-guard (phase4a4_automation_approval.test.js §10) pins ENGINE_FROZEN itself
 *     byte-identical to origin/main — so ANY re-pin structurally fails PR CI. Resolving that
 *     guard collision is a founder decision (recorded in NEXT.md), not something a tenancy batch
 *     may decide by editing a safety meta-guard.
 * (portal/public/api/enroll.php stays outside this guard's reach only because `agents` is not in
 * the seam's scoped world today; it enters automatically the moment tenant_scoped_tables() gains
 * it, which is the point of reading that list rather than copying it.)
 *
 * Remove an entry in the same PR that stamps its INSERTs. Do not add entries.
 */
const LEDGER = [
  'portal/lib/alerts.php',
  'portal/lib/scripts.php',
  'portal/lib/svc_notify.php',
];

/** Total unstamped scoped INSERTs across the ledger. It must never rise. */
const LEDGER_TOTAL_UNSTAMPED = 3;

/** Parse the scoped-table world out of the seam, so this guard and the runtime share one list. */
function scopedTablesFromSeam() {
  const body = SEAM.slice(SEAM.indexOf('function tenant_scoped_tables'));
  const block = body.slice(body.indexOf('return ['), body.indexOf('];'));
  return [...block.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
}

const SCOPED = scopedTablesFromSeam();

// A FAILED PARSE MUST NOT PRODUCE A VACUOUSLY GREEN GUARD. If tenant_scoped_tables() is renamed or
// reformatted past the reader above, SCOPED becomes [] — and an empty alternation builds the regex
// `INSERT INTO ()`, which finds nothing, reports no violations and passes. The pinned total would
// catch it a moment later; refusing to load catches it immediately and says why.
assert.ok(SCOPED.length >= 14,
  `could not read the scoped-table list out of ${SEAM_FILE} (got ${SCOPED.length}). This guard scans `
  + 'for INSERTs against that list, so an empty list is not "no violations" — it is no guard.');

/**
 * PHP comments removed; the raw source otherwise untouched.
 *
 * Same reasoning as tenancy_seam.test.js, and the same trap it fell into: in PHP a single-quoted
 * string is exactly where the SQL LIVES, so stripping literals here would delete the statements this
 * guard hunts. Comments do go — an INSERT written in prose is not an INSERT, and a docblock hit that
 * could never be stamped would make its file's ledger entry impossible to pay off.
 */
function phpCode(text) {
  return text.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
}

/**
 * The columns an INSERT names, or null when its shape does not reveal them.
 *
 * Handles the two shapes MySQL accepts — `(a, b, c) VALUES …` and `SET a = ?, b = ?` — and returns
 * null for anything else (`INSERT … SELECT`, a column list assembled from variables). The caller
 * treats null as UNSTAMPED, not as "can't tell, assume fine": a write whose columns cannot be read
 * cannot be proven to carry the tenant, and if unreadable passed, the way around this guard would be
 * to write the INSERT differently.
 */
function insertColumns(rest) {
  const cols = /^\s*\(([^()]*)\)/.exec(rest);
  if (cols) return cols[1].split(',');
  const set = /^\s+SET\s+([\s\S]*?)(?:\bON\s+DUPLICATE\b|;|$)/i.exec(rest);
  if (set) return set[1].split(',').map((p) => p.split('=')[0]);
  return null;
}

/**
 * Every INSERT in this text that targets a tenant-scoped table, as { table, stamped }.
 *
 * REPLACE INTO counts as well. There is none in the tree today, so including it costs nothing now —
 * but it writes rows exactly as INSERT does, and the cheapest moment to close that door is before
 * anyone walks through it.
 *
 * A column counts as the stamp only as a WHOLE token. Matching a substring would let
 * `origin_tenant_id` — precisely the column R3's remembered-original-owner work invites — be mistaken
 * for `tenant_id`, and a guard that accepts the wrong column is worse than no guard, because it
 * reports success.
 */
function scopedInserts(text) {
  const code = phpCode(text);
  const re = new RegExp(
    '\\b(?:INSERT|REPLACE)\\s*(?:\\b(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\\b\\s*)*'
    + '\\bINTO\\s+`?(' + SCOPED.join('|') + ')`?\\b', 'gi');
  const hits = [];
  let m;
  while ((m = re.exec(code)) !== null) {
    const cols = insertColumns(code.slice(m.index + m[0].length));
    const names = (cols || []).map((c) => c.trim().replace(/`/g, '').toLowerCase());
    hits.push({ table: m[1].toLowerCase(), stamped: names.includes('tenant_id') });
  }
  return hits;
}

/** The violations this guard counts: scoped INSERTs that do not name tenant_id. */
function unstampedInserts(text) {
  return scopedInserts(text).filter((h) => !h.stamped);
}

function phpFilesUnder(rel) {
  const out = [];
  const walk = (dir) => {
    for (const entry of fs.readdirSync(path.join(REPO_ROOT, dir), { withFileTypes: true })) {
      const next = `${dir}/${entry.name}`;
      if (entry.isDirectory()) walk(next);
      else if (entry.name.endsWith('.php')) out.push(next);
    }
  };
  walk(rel);
  return out;
}

/* ── 0) The scanner self-test: it must actually match, and actually reject. ─────────────────────── */

test('the scanner sees a scoped INSERT and can tell stamped from unstamped', () => {
  const unstamped = "db()->prepare('INSERT INTO clients (name, notes) VALUES (?,?)')->execute($a);";
  const stamped = "db()->prepare('INSERT INTO clients (tenant_id, name, notes) VALUES (?,?,?)')->execute($a);";
  assert.equal(unstampedInserts(unstamped).length, 1, 'an INSERT omitting tenant_id is the violation');
  assert.equal(unstampedInserts(stamped).length, 0,
    'naming tenant_id clears it. Progress MUST register: the seam guard\'s first ledger counted '
    + 'table mentions, so migrating a file changed nothing and the only way to "shrink" it was to '
    + 'delete entries by hand — the permanent allowlist both guards exist to prevent');

  // Quoting styles. All three carry real SQL in this codebase.
  assert.equal(unstampedInserts('$pdo->prepare("INSERT INTO users (username) VALUES (?)")').length, 1,
    'double-quoted SQL must be seen');
  assert.equal(unstampedInserts("$sql = <<<SQL\nINSERT INTO policies (name)\nSQL;").length, 1,
    'heredoc SQL must be seen');
  assert.equal(unstampedInserts("db()->exec('INSERT INTO `software_licenses` (product) VALUES (1)')").length, 1,
    'a backticked table name must be seen');

  // Multi-line, which is how the longer statements are actually written.
  const wrapped = "$pdo->prepare(\n  'INSERT INTO patch_rollouts\n     (name, scope_type)\n   VALUES (?,?)'\n)";
  assert.equal(unstampedInserts(wrapped).length, 1, 'a column list on a later line must still be read');
});

test('the scanner rejects the near-misses that would make it cry wolf, or lie', () => {
  // Not a scoped table — not this guard's business, however it is written.
  assert.equal(scopedInserts("db()->prepare('INSERT INTO jobs (agent_id, payload) VALUES (?,?)')").length, 0,
    'jobs is not in the seam\'s scoped world; flagging it would make the ledger noise, and a noisy '
    + 'guard gets switched off');
  assert.equal(scopedInserts("db()->prepare('INSERT INTO agents (client_id, hostname) VALUES (?,?)')").length, 0,
    'agents reaches a tenant through client_id today. If T-2 adds it to tenant_scoped_tables(), this '
    + 'guard picks up enroll.php automatically — the point of reading the seam\'s list, not copying it');

  // The substring trap. R3 wants the ORIGINAL owner remembered, which invites exactly this column.
  assert.equal(unstampedInserts("db()->prepare('INSERT INTO clients (origin_tenant_id, name) VALUES (?,?)')").length, 1,
    'origin_tenant_id is a DIFFERENT column. Accepting it as the stamp would bless the precise write '
    + 'this guard exists to block, and do it while reporting green');

  // A shape whose columns cannot be read must fail closed, not pass by default.
  assert.equal(unstampedInserts("db()->exec('INSERT INTO scripts SELECT * FROM scripts_import')").length, 1,
    'an INSERT … SELECT names no columns here, so the tenant cannot be proven present — unreadable '
    + 'must count as unstamped');

  // The SET form is an INSERT too, and must read correctly in both directions.
  assert.equal(unstampedInserts("db()->exec('INSERT INTO clients SET name = ?')").length, 1,
    'the SET form omitting the tenant is still a violation');
  assert.equal(unstampedInserts("db()->exec('INSERT INTO clients SET tenant_id = ?, name = ?')").length, 0,
    'the SET form naming the tenant is stamped');

  // REPLACE INTO — none in the tree today; closed before it is opened.
  assert.equal(unstampedInserts("db()->exec('REPLACE INTO tool_actions (id, display_name) VALUES (?,?)')").length, 1,
    'REPLACE INTO writes rows exactly as INSERT does');

  // Prose is not SQL. A docblock hit that could never be stamped would make a ledger entry unpayable.
  assert.equal(scopedInserts('/* INSERT INTO clients (name) — how enrollment used to work */').length, 0,
    'a commented-out or narrated INSERT is not a write');
});

test('going through the seam does NOT excuse an unstamped INSERT', () => {
  // THE PREMISE OF THIS ENTIRE FILE, asserted rather than assumed. tenancy_seam.test.js treats
  // "wrapped in tenant_query()" as evidence a statement is scoped, and for a SELECT it is. For an
  // INSERT it is not: tenant_prepare() never sees the params, so it cannot supply the value. If this
  // guard inherited the seam guard's exemption, every scoped INSERT in the codebase could be
  // migrated, green, and still fail open on the first day a second MSP existed.
  const viaPrepare = "tenant_prepare(db(), 'INSERT INTO users (username, role) VALUES (?,?)')";
  const viaQuery = "tenant_query(db(), 'INSERT INTO users (username, role) VALUES (?,?)', $p)";
  assert.equal(unstampedInserts(viaPrepare).length, 1, 'tenant_prepare() cannot stamp — it never sees the params');
  assert.equal(unstampedInserts(viaQuery).length, 1, 'nor can tenant_query(); it forwards params to execute()');
});

/* ── 1) The closed world, enforced against the ledger. ──────────────────────────────────────────── */

test('no file outside the ledger writes an unstamped row to a tenant-scoped table', () => {
  const offenders = [];
  let total = 0;
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (EXEMPT.has(rel)) continue;
      const bad = unstampedInserts(readN(rel));
      if (bad.length === 0) continue;
      total += bad.length;
      if (!LEDGER.includes(rel)) {
        offenders.push(`${rel} (${bad.length}: ${[...new Set(bad.map((b) => b.table))].join(', ')})`);
      }
    }
  }
  assert.deepEqual(offenders, [],
    'These INSERTs against tenant-scoped tables do not name tenant_id, and their files are not on the\n'
    + 'migration ledger. tenant_id is NOT NULL DEFAULT 1 (founder ruling R2), so this does NOT error —\n'
    + 'the row silently lands in tenant 1, which once a second MSP exists is a cross-tenant write with\n'
    + 'nothing to detect it afterwards. Name the column and bind it from tenant_require(); where there\n'
    + 'is no session, bind it from an explicit, deliberate source (the enrollment key\'s client), never\n'
    + 'from the request. Adding the file to the ledger is NOT the fix — the ledger is frozen debt from\n'
    + '2026-08-09 and only shrinks:\n  ' + offenders.join('\n  '));
  assert.equal(total, LEDGER_TOTAL_UNSTAMPED,
    `unstamped scoped INSERTs changed: expected ${LEDGER_TOTAL_UNSTAMPED}, found ${total}. If you `
    + 'STAMPED some, lower this number and drop the cleaned files from the ledger in the same commit. '
    + 'If it went UP, new fail-open debt was added to an already-listed file — name the column instead.');
});

test('the ledger contains no stale entries', () => {
  const stale = LEDGER.filter((rel) => {
    const abs = path.join(REPO_ROOT, rel);
    if (!fs.existsSync(abs)) return true;
    return unstampedInserts(readN(rel)).length === 0;
  });
  assert.deepEqual(stale, [],
    'These ledger entries no longer hold an unstamped scoped INSERT (or no longer exist). Remove them\n'
    + 'from LEDGER in the same PR that stamped them — a ledger that keeps entries after the debt is\n'
    + 'paid decays into a permanent allowlist, which is the failure mode this guard exists to prevent:\n  '
    + stale.join('\n  '));
});

/* ── 2) The premise: the seam still cannot do this job, and the list is still the seam's. ───────── */

test('tenant_prepare() is still given no params, so stamping remains the call site\'s obligation', () => {
  // If this ever fails it is not necessarily a bug — it may mean someone taught the seam to stamp
  // INSERTs centrally, which would be strictly better than 24 call sites each remembering. But THIS
  // FILE is then the thing to revisit, because a guard whose premise has quietly changed keeps
  // enforcing the old world: it would go on demanding an explicit column at every call site while the
  // seam supplies one anyway, and the first person to hit that friction deletes the guard.
  const sig = /function tenant_prepare\(([^)]*)\)/.exec(SEAM);
  assert.ok(sig, `${SEAM_FILE} must define tenant_prepare()`);
  assert.ok(!/array\s+\$params/.test(sig[1]),
    'tenant_prepare() has gained a params array. It can now see the values an INSERT binds, so it '
    + 'COULD stamp centrally — re-read this guard\'s header before leaving it as it is.');
});

test('the scoped-table list is read from the seam, never copied into this file', () => {
  // One list. A guard carrying its own hard-coded table names drifts the first time a table is added,
  // and drifts SILENTLY in the safe-looking direction — fewer tables watched, still green.
  const self = fs.readFileSync(__filename, 'utf8').replace(/\r\n/g, '\n');
  assert.ok(!/const\s+SCOPED\s*=\s*\[/.test(self),
    'SCOPED must be parsed from portal/lib/tenancy.php by scopedTablesFromSeam(), not written out '
    + 'here. Two lists is how agents or audit_log ends up watched by the runtime and not by the build.');
});
