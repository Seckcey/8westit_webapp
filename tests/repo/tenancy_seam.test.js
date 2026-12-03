'use strict';
/**
 * Phase 7 / T-1 — tenancy scoping seam guard (test-only).
 *
 * Design: docs/PHASE_7_T0_TENANCY_DECISIONS.md §5.
 *
 * WHAT THIS PROTECTS. A missing tenant predicate is a cross-tenant disclosure that FAILS SILENTLY —
 * the page renders, the query succeeds, the rows are simply wrong — and it cannot be undone by a
 * rollback. Correctness must therefore not depend on every file being right forever, including files
 * written long after this project ends. So: raw SQL against a tenant-scoped table is a build failure
 * unless the file is on the migration ledger below.
 *
 * THE LEDGER IS DEBT, AND IT ONLY SHRINKS. T-1 stage 1 builds the seam and freezes the existing
 * violations; later stages move them onto the seam and delete their ledger entries. The assertion is
 * an EXACT match in both directions on purpose:
 *   - a file not on the ledger that touches a scoped table  → a NEW violation, blocked immediately;
 *   - a file on the ledger that no longer touches one       → stale debt, must be removed in the
 *     same PR that cleaned it, so the ledger cannot quietly rot into a permanent allowlist.
 * The total call count is pinned as well, so debt cannot grow inside an already-listed file.
 * (Per-file counts are deliberately NOT pinned — that would turn every unrelated edit to these files
 * into a guard failure, which is how a guard gets switched off.)
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const SEAM_FILE = 'portal/lib/tenancy.php';
const SEAM = readN(SEAM_FILE);

test('locked maintenance blockers keep the window kind and evaluate quiet hours only', () => {
  const healing = readN('portal/lib/self_healing.php');
  assert.match(healing, /SELECT mw\.\*[\s\S]*?JOIN maintenance_windows mw ON mw\.tenant_id = a\.tenant_id[\s\S]*?FOR UPDATE[\s\S]*?self_healing_v2_matching_windows_active\(\$windows, \$nowTs\)/);
  for (const [file, evaluator, count] of [
    ['repair_execution', 'self_healing_v2_window_active', 2],
    ['customer_device_operations', 'self_healing_v2_matching_windows_active', 1],
    ['customer_security_orders', 'self_healing_v2_matching_windows_active', 1],
  ]) {
    const source = readN('portal/lib/' + file + '.php');
    const readers = [...source.matchAll(/SELECT \* FROM maintenance_windows WHERE tenant_id=\? AND is_enabled=1 FOR UPDATE/g)];
    assert.equal(readers.length, count, file + ' reads full locked tenant rows, including their kind');
    for (const reader of readers) {
      const decision = source.slice(reader.index, source.indexOf('\n}', reader.index));
      assert.match(decision, /self_healing_v2_scope_matches\(/, file + ' checks device scope');
      assert.ok(decision.includes(evaluator + '('), file + ' checks quiet hours');
    }
  }
  for (const [name, exclusion] of [
    ['self_healing_v2_window_active', /\(\$window\['purpose'\] \?\? null\) === 'restarts_only'\) return false;/],
    ['self_healing_v2_matching_windows_active', /\(\$window\['purpose'\] \?\? null\) === 'restarts_only'\) continue;/],
  ]) {
    const start = healing.indexOf('function ' + name + '(');
    assert.match(healing.slice(start, healing.indexOf('\n}', start)), exclusion, name + ' excludes restart-only rows');
  }
  const alerts = readN('portal/lib/alerts.php');
  assert.match(alerts, /'quiet' => \$purpose !== 'restarts_only'/);
  assert.match(alerts, /'restart' => in_array\(\$purpose, \['quiet_hours', 'restarts_only'\], true\)/);
});

/** Roots scanned for raw scoped SQL. */
// portal/cron ADDED 2026-08-08. The guard had never watched it: 16 raw scoped driver calls across
// four cron scripts sat outside the closed world — in exactly the directory where tenant binding is
// about to land. A closed world with a whole directory outside it is not closed.
const SCAN_ROOTS = ['portal/lib', 'portal/public', 'portal/cron'];

/** Files exempt from the closed world: the seam itself owns this SQL vocabulary. */
const EXEMPT = new Set([SEAM_FILE]);

/**
 * MIGRATION LEDGER — files whose RAW driver calls still reach a tenant-scoped table (see
 * rawScopedCalls). **CLOSED at 0 files / 0 calls** — Slice B (2026-08-09) paid off the last
 * eleven entries (47/156 -> 37/146 -> 31/129 -> 22/80 -> 26/96 -> 16/76 -> 13/60 -> 11/54 -> 0/0;
 * the rise to 26/96 was a SCOPE EXTENSION that discovered pre-existing debt when portal/cron
 * entered SCAN_ROOTS on 2026-08-08, not new debt).
 *
 * The pay-down history: T-3 (2026-08-09) cleared the "login is how a user is found" class through
 * the ENUMERATED RESOLVERS (tenant_resolve_by — pinned by tests/repo/tenancy_resolvers.test.js);
 * T-4 (2026-08-09) cleared the installer pages the same way; T-5 (2026-08-09) landed the
 * service-channel tenant claim and the lineage-stamped outbox INSERTs (11/54); and Slice B
 * (2026-08-09) landed the per-tenant cron loop — every cron driver iterates
 * `mp_active_tenants()` inside `tenant_scope()`, the drivers' driving reads carry explicit
 * tenant predicates, the cron-shared libraries route every scoped statement through
 * tenant_query()/tenant_prepare(), and the five per-request caches are keyed by
 * (effective tenant, agent).
 *
 * THE LEDGER MUST STAY EMPTY. A new raw scoped call anywhere in SCAN_ROOTS is a build failure —
 * there is no debt left to hide behind, and adding an entry here is never the fix.
 */
const LEDGER = [];

/** Total raw scoped driver calls across the ledger. Zero since Slice B — it must never rise. */
const LEDGER_TOTAL_REFERENCES = 0;

/** Parse the scoped-table world out of the seam, so this guard and the runtime share one list. */
function scopedTablesFromSeam() {
  const body = SEAM.slice(SEAM.indexOf('function tenant_scoped_tables'));
  const block = body.slice(body.indexOf('return ['), body.indexOf('];'));
  return [...block.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
}

const SCOPED = scopedTablesFromSeam();

/**
 * Keyword + table position, over the RAW PHP source.
 *
 * Deliberately does NOT strip single-quoted strings — the opposite of what the runtime scanner
 * tenant_sql_scoped_tables() does, because the two read different languages. The runtime one is
 * handed SQL, where a quoted literal is DATA to be ignored. This one is handed PHP, where a
 * single-quoted string is exactly where the SQL LIVES. Stripping here deleted the queries: the first
 * version of this guard reported 80 references in 30 files when the truth was 177 in 48, and 18
 * files were invisible to it entirely — a closed world with holes in it protects nothing.
 *
 * PHP COMMENTS are stripped, though — prose is not SQL, and executing SQL never lives in a comment.
 * Without this, a file whose only hit is a docblock sentence ("resolved from tool_actions and
 * rendered…") could never be removed from the ledger no matter how thoroughly it was migrated, and
 * a ledger entry that cannot be paid off is the permanent allowlist this guard exists to prevent.
 */
function scopedRefsIn(text) {
  const code = text.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
  const re = new RegExp('\\b(?:FROM|JOIN|INTO|UPDATE)\\s+`?(' + SCOPED.join('|') + ')`?\\b', 'gi');
  return code.match(re) || [];
}

/**
 * The violations this guard actually counts: RAW driver calls whose SQL reaches a scoped table.
 *
 * Counting scoped-table mentions alone cannot measure migration, because routing a query through
 * tenant_query() leaves its SQL text exactly where it was — the ledger simply never shrank. The
 * invariant that matters is not "is this table named here" but "does this statement bypass the
 * seam", so the unit is a `db()->query(...)` / `db()->prepare(...)` / `$pdo->prepare(...)` call
 * whose SQL argument references a scoped table. A `tenant_query(db(), '…')` call is not a match,
 * which is what makes migration visible.
 *
 * The SQL argument is the first quoted string of the call. Every scoped statement in this codebase
 * is written that way; a query assembled from concatenated variables would slip past, which is why
 * the seam ALSO refuses at runtime rather than trusting this scan alone.
 */
function rawScopedCalls(text) {
  const code = text.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
  // Any variable receiver, not just $pdo/$db — a handle can be named anything. And exec() alongside
  // query/prepare: exec() reaches no scoped table today, so widening costs nothing now, and cron is
  // exactly where exec() is attractive because there is no result set to fetch.
  const call = /(?:db\(\)|\$[A-Za-z_]\w*)\s*->\s*(?:query|prepare|exec)\s*\(\s*(['"])([\s\S]*?)\1/g;
  const hits = [];
  let m;
  while ((m = call.exec(code)) !== null) {
    if (scopedRefsIn(m[2]).length > 0) hits.push(m[2].slice(0, 60));
  }
  return hits;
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

/* ── 0) The scanner reads PHP, not SQL. ────────────────────────────────────────────────────────── */

test('the scanner finds SQL that lives inside a single-quoted PHP string', () => {
  // THE BLIND SPOT THIS GUARD SHIPPED WITH. Copying the runtime scanner's literal-stripping into a
  // guard that reads PHP deleted the very thing it was hunting: in PHP, SQL lives inside quotes.
  // It reported 80 references in 30 files when there were 177 in 48.
  const php = "db()->prepare('INSERT INTO clients (name) VALUES (?)')->execute([$n]);";
  assert.equal(scopedRefsIn(php).length, 1,
    'SQL inside a single-quoted PHP string must be seen — that is where nearly all of it is');

  const doubleQuoted = 'db()->query("SELECT * FROM users WHERE id = 1");';
  assert.equal(scopedRefsIn(doubleQuoted).length, 1, 'double-quoted SQL must be seen too');

  const heredoc = "$sql = <<<SQL\nSELECT * FROM policies\nSQL;";
  assert.equal(scopedRefsIn(heredoc).length, 1, 'heredoc SQL must be seen too');

  // And it must still distinguish tables, or the ledger becomes noise.
  assert.equal(scopedRefsIn("db()->query('SELECT * FROM script_dispatch_links')").length, 0,
    'a table that is not tenant-scoped must not be counted');
});

test('migration is visible: a seam call is not a violation, a raw call is', () => {
  // WHY THIS EXISTS. The first ledger counted scoped-table MENTIONS, so wrapping a query in
  // tenant_query() left the SQL text in place and the ledger never moved — ten migrated files still
  // showed as debt. A progress metric that cannot register progress is worse than none: it would
  // have been "fixed" by deleting entries by hand, which is precisely the permanent allowlist.
  const raw = "$r = db()->query('SELECT id, name FROM clients ORDER BY name')->fetchAll();";
  const migrated = "$r = tenant_query(db(), 'SELECT id, name FROM clients ORDER BY name')->fetchAll();";
  assert.equal(rawScopedCalls(raw).length, 1, 'a raw db() call reaching a scoped table is a violation');
  assert.equal(rawScopedCalls(migrated).length, 0, 'the same query through the seam is not');

  // Unscoped tables are never violations, however they are called.
  assert.equal(rawScopedCalls("db()->query('SELECT * FROM agents')").length, 0,
    'agents inherits tenancy through client_id — a raw read of it is not this guard\'s business');

  // The PDO-injected pattern (mp_job_insert style) counts too — it is the same bypass.
  assert.equal(rawScopedCalls("$pdo->prepare('UPDATE users SET is_active=? WHERE id=?')").length, 1,
    'an injected PDO handle bypasses the seam exactly as db() does');
});

/* ── 1) The seam exists and is shaped the way the design requires. ──────────────────────────────── */

test('the seam exposes the functions the design names', () => {
  for (const fn of ['tenant_scoped_tables', 'tenant_sql_scoped_tables', 'tenant_mode',
                    'tenant_resolve', 'tenant_current', 'tenant_require', 'tenant_query',
                    'tenant_prepare']) {
    assert.match(SEAM, new RegExp(`function ${fn}\\s*\\(`), `${SEAM_FILE} must define ${fn}()`);
  }
});

test('the scoped-table world matches the founder ruling', () => {
  for (const must of ['clients', 'users', 'policies', 'policy_assignments', 'script_schedules',
                      'scripts', 'automations', 'automation_approval_decisions', 'assistant_approval_routing', 'maintenance_windows',
                      'patch_rollouts', 'patch_rollout_schedules', 'software_licenses', 'alert_deliveries', 'svc_outbox',
                      'tool_actions', 'ai_staff_members', 'ai_staff_member_events', 'ai_staff_caps', 'ai_actions', 'ai_spend_ledger']) {
    assert.ok(SCOPED.includes(must), `${must} is per-tenant (T-0 §3.2/§3.4) and must be scoped`);
  }
  // Ruled GLOBAL — scoping it would add a replay-boundary failure mode for no confidentiality gain.
  assert.ok(!SCOPED.includes('service_nonces'), 'service_nonces is global (T-0 §3.3)');
  assert.ok(!SCOPED.includes('enroll_refusals'), 'ordinary refusals are platform records before a tenant is bound');
  // Ruled INHERITING — a second tenant_id on these is a copy of the parent that can disagree.
  for (const inherits of ['agents', 'jobs', 'alerts', 'inventory', 'audit_log', 'agent_metric_samples']) {
    assert.ok(!SCOPED.includes(inherits), `${inherits} inherits tenancy through its parent (T-0 §3.1)`);
  }
});

/* ── 2) Fail-closed, pinned in the source so it cannot be quietly relaxed. ──────────────────────── */

/**
 * One function's CODE: its declaration through the next top-level `function `, comments stripped.
 *
 * Comments must go, or the slice reads prose as code. The trailing slice carries the NEXT function's
 * docblock, and tenant_prepare's docblock quotes `db()->prepare($sql); … $st->execute($p);` as an
 * example — which made the "tenant_query must not touch the driver" assertion fail on a sentence.
 */
function seamFunction(name) {
  const i = SEAM.indexOf('function ' + name + '(');
  assert.ok(i >= 0, `tenancy.php must define ${name}()`);
  const next = SEAM.indexOf('\nfunction ', i + 1);
  const raw = next < 0 ? SEAM.slice(i) : SEAM.slice(i, next);
  return raw.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
}

test('the seam refuses a scoped statement when no tenant resolves', () => {
  // ANCHORED TO tenant_prepare's OWN BODY. This assertion and the next used to slice from
  // `function tenant_query` to the END OF FILE, so both were satisfied by text living in a
  // DIFFERENT function: an early-return bypass added inside tenant_query() would have left every
  // fail-closed assertion green. The gate is in tenant_prepare(); assert it there, and assert
  // separately (below) that tenant_query() cannot reach the driver on its own.
  const fn = seamFunction('tenant_prepare');
  assert.match(fn, /throw new TenantScopeMissing/,
    'tenant_query() must refuse when no tenant is in scope — a forgotten scope has to yield an empty '
    + 'screen, never everyone rows');
  assert.match(fn, /\$tenantId === null \|\| \$tenantId <= 0/,
    'the refusal must trigger on a missing OR non-positive tenant, not merely on null');
});

test('the seam refuses to launder an unscoped statement', () => {
  const fn = seamFunction('tenant_prepare');
  assert.match(fn, /throw new TenantNotScoped/,
    'a statement touching no scoped table must be refused — the guard treats "went through the seam" '
    + 'as evidence a statement is scoped, so laundering unscoped SQL through it destroys that evidence');
});

test('tenant_query() cannot reach the driver without going through the gate', () => {
  const fn = seamFunction('tenant_query');
  assert.match(fn, /tenant_prepare\s*\(/,
    'tenant_query() must delegate to tenant_prepare() — one gate, not two');
  assert.ok(!/->\s*(?:prepare|query|exec)\s*\(/.test(fn),
    'tenant_query() must not touch the driver itself. If it does, the gate can be bypassed by a '
    + 'single early return, and the fail-closed assertions above — which read tenant_prepare() — '
    + 'would not notice.');
});

test('the single-tenant fallback cannot survive into pool mode', () => {
  const fn = seamFunction('tenant_resolve');
  assert.match(fn, /\$mode === 'single' \? MP_SINGLE_TENANT_ID : null/,
    'in pool mode a user with no tenant is a BUG; answering MP_SINGLE_TENANT_ID would silently hand '
    + "them 8 West's data. The fallback must be conditional on single mode.");
});

/* ── 2b) Binding is a SCOPE, never a bypass. ───────────────────────────────────────────────────── */

test('tenant_bind takes exactly one positive int — there is no syntax for "none" or "all"', () => {
  assert.match(SEAM, /function tenant_bind\(int \$tenantId\): void/,
    'the signature must be exactly `int $tenantId` returning void. `?int`, `= null`, `= 1`, '
    + '`= MP_SINGLE_TENANT_ID` or an array form each give "bind nothing" or "bind everything" a '
    + 'spelling — every widening mutation appears in the signature before it appears in the body');
  const fn = seamFunction('tenant_bind');
  assert.match(fn, /\$tenantId <= 0/,
    'a non-positive id must be refused, or someone will store 0 / -1 to mean "system" or "all"');
  assert.match(fn, /throw new TenantBindInvalid/, 'and it must throw, not silently ignore');
  assert.match(fn, /\$current !== null && \$current !== \$tenantId/,
    're-binding a DIFFERENT tenant must be refused rather than stacked: a stack lets an unbalanced '
    + 'inner unbind silently restore an outer scope, where refusing leaves the work UNBOUND and it '
    + 'fails closed loudly instead of running under the wrong tenant');
});

test('no wildcard vocabulary exists anywhere', () => {
  const BANNED = ['tenant_bind_all', 'tenant_bind_any', 'tenant_bind_global', 'tenant_unscoped(',
                  'tenant_bypass(', 'TENANT_ALL', 'TENANT_ANY', 'MP_TENANT_ALL'];
  const hits = [];
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      const code = readN(rel).replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
      for (const b of BANNED) if (code.includes(b)) hits.push(`${rel}: ${b}`);
    }
  }
  assert.deepEqual(hits, [],
    'A cross-tenant escape hatch. It will be asked for as "the loop is slow" or "the admin needs a '
    + 'fleet view". T-0 §2.2 rejected the role-shaped version (superadmin); this rejects the '
    + 'function-shaped one before it is written. Work spanning tenants LOOPS:\n  ' + hits.join('\n  '));
});

test('a tenant is never taken from the request', () => {
  const REQUEST = ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_SERVER', 'php://input', 'read_json_body'];
  const hits = [];
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      const code = readN(rel).replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
      // the bind argument, and the explicit-tenant argument of either seam function
      const calls = code.match(/(?:tenant_bind|tenant_scope)\s*\([^;]{0,200}/g) || [];
      for (const c of calls) for (const r of REQUEST) if (c.includes(r)) hits.push(`${rel}: ${c.slice(0, 70)}`);
    }
  }
  assert.deepEqual(hits, [],
    'The tenant must derive from an AUTHENTICATED identity, never from something the caller supplies. '
    + '`tenant_bind((int)$_POST["tenant_id"])` is an authorisation bypass wearing a helpful hat:\n  '
    + hits.join('\n  '));
});

test('the precedence chain is bound, then session, then nothing', () => {
  const fn = seamFunction('tenant_effective');
  assert.match(fn, /return tenant_bound\(\) \?\? tenant_current\(\);/,
    'exactly `tenant_bound() ?? tenant_current()`. Reversing it silently breaks break-glass; '
    + 'appending anything re-arms the ambient default in every sessionless path at once');
  assert.ok(!/\?\?\s*(?:MP_SINGLE_TENANT_ID|1)\b/.test(fn) && !/\?:\s*1\b/.test(fn),
    'nothing may follow the session in the chain — no `?? MP_SINGLE_TENANT_ID`, no `?: 1`');
  // One resolution entry point: an authorisation-style check must not pass under one tenant while
  // the queries run under another.
  for (const name of ['tenant_prepare', 'tenant_require']) {
    const body = seamFunction(name);
    assert.match(body, /tenant_effective\(\)/, `${name}() must resolve through tenant_effective()`);
    assert.ok(!/tenant_current\(\)/.test(body), `${name}() must not call tenant_current() directly`);
  }
});

test('the binding is process-local and cannot be persisted', () => {
  const code = SEAM.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
  for (const bad of ['$_SESSION', 'setcookie', 'putenv', 'apcu_', 'file_put_contents', '$GLOBALS']) {
    assert.ok(!code.includes(bad),
      `tenancy.php must not use ${bad}. A session-persisted bind is standing cross-tenant access `
      + 'that survives logout — the shape T-0 §2.2 rejected — and a global is writable from any file '
      + 'without calling tenant_bind(), which makes every assertion above unenforceable at a stroke');
  }
  assert.match(code, /private static \?int \$bound = null;/,
    'the holder must be a PRIVATE static, so the only way to change it is the guarded function');
});

test('the refusal is logged before it is thrown', () => {
  const fn = seamFunction('tenant_prepare');
  const logIdx = fn.indexOf('error_log(');
  const throwIdx = fn.indexOf('throw new TenantScopeMissing');
  assert.ok(logIdx >= 0 && logIdx < throwIdx,
    'Several libraries wrap their reads in a tolerant `catch (Throwable) { return <default>; }` from '
    + 'the pre-migration era. Those would swallow this refusal into a wrong-but-plausible default — '
    + 'policy.php would hand back DEFAULT POLICY FOR EVERY DEVICE with no exception and no empty '
    + 'screen. Until each of those learns to re-throw, this log line is the only evidence it happened.');
});

/* ── 3) The closed world, enforced against the ledger. ──────────────────────────────────────────── */

test('no file outside the ledger holds raw SQL against a tenant-scoped table', () => {
  const offenders = [];
  let total = 0;
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (EXEMPT.has(rel)) continue;
      const refs = rawScopedCalls(readN(rel));
      if (refs.length === 0) continue;
      total += refs.length;
      if (!LEDGER.includes(rel)) offenders.push(`${rel} (${refs.length})`);
    }
  }
  assert.deepEqual(offenders, [],
    'These files reach a tenant-scoped table with raw SQL and are not on the migration ledger.\n'
    + 'Route them through tenant_query() in portal/lib/tenancy.php. Adding them to the ledger is NOT\n'
    + 'the fix — the ledger is frozen debt from 2026-08-08 and only shrinks:\n  ' + offenders.join('\n  '));
  assert.equal(total, LEDGER_TOTAL_REFERENCES,
    `raw scoped-SQL references changed: expected ${LEDGER_TOTAL_REFERENCES}, found ${total}. If you `
    + 'MIGRATED some, lower this number and drop the cleaned files from the ledger in the same commit. '
    + 'If it went UP, new debt was added to an already-listed file — route it through the seam instead.');
});

test('the ledger contains no stale entries', () => {
  const stale = LEDGER.filter((rel) => {
    const abs = path.join(REPO_ROOT, rel);
    if (!fs.existsSync(abs)) return true;
    return rawScopedCalls(readN(rel)).length === 0;
  });
  assert.deepEqual(stale, [],
    'These ledger entries no longer hold raw scoped SQL (or no longer exist). Remove them from LEDGER\n'
    + 'in the same PR that cleaned them — a ledger that keeps entries after the debt is paid decays\n'
    + 'into a permanent allowlist, which is the failure mode this guard exists to prevent:\n  '
    + stale.join('\n  '));
});

/* ── 3b) First-run setup's gate: a pinned yes/no read across every tenant. ─────────────────────── */

/**
 * setup.php is public and makes a house-tenant admin, so it must stay closed once an account exists
 * in ANY tenant. The seam cannot run that read (a `users` statement with no tenant predicate is
 * refused), which is how the T-3 migration quietly narrowed the gate to a house-tenant count: in pool
 * mode a house tenant with no user rows would have reopened setup on the public site while other MSPs
 * still had users (found 2026-10-31, following up MP-01). So the read lives in the seam and is pinned
 * here the way the resolvers are. portal/tests/setup_gate_test.php runs the page against the cases.
 */
const SETUP_GATE_SQL = 'SELECT 1 FROM users LIMIT 1';
const SETUP_GATE_CALLERS = ['portal/public/setup.php'];

test('setup\'s any-user gate is one pinned yes/no read, with no catch and one caller', () => {
  assert.match(SEAM, /\nfunction mp_setup_any_user_exists\(PDO \$pdo\): bool\n/,
    'the gate takes only the PDO and returns a bool: no count, id or tenant fact leaves the seam, and '
    + 'there is no argument a caller could narrow it with');
  const fn = seamFunction('mp_setup_any_user_exists');
  const statements = [...fn.matchAll(/->\s*(?:query|prepare|exec)\s*\(\s*(['"])([\s\S]*?)\1/g)]
    .map((m) => m[2]);
  assert.deepEqual(statements, [SETUP_GATE_SQL],
    'the gate runs exactly this statement. A WHERE (house tenant only, active users only) is how it '
    + 'reopens setup, and selected columns are how it starts to leak. Changing it is a reviewed decision');
  assert.ok(!/\b(?:try|catch|finally)\b/.test(fn),
    'no catch: a database error must end in an error page. Caught and read as "no users", it would '
    + 'reopen the public setup page whenever the database fails');
  const callers = [];
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (EXEMPT.has(rel)) continue;
      const code = readN(rel).replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');
      if (/\bmp_setup_any_user_exists\s*\(/.test(code)) callers.push(rel);
    }
  }
  assert.deepEqual(callers, SETUP_GATE_CALLERS,
    'only first-run setup may ask whether anyone exists in any tenant. Anywhere else it is a '
    + 'cross-tenant read with no tenant in sight; per-tenant questions go through tenant_query()');
});

/* ── 4) Orphan guard.──────────────────────────────────────────────────────────────────────────── */

