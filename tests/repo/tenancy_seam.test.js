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
 * The total reference count is pinned as well, so debt cannot grow inside an already-listed file.
 * (Per-file counts are deliberately NOT pinned — that would turn every unrelated edit to these 30
 * files into a guard failure, which is how a guard gets switched off.)
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const SEAM_FILE = 'portal/lib/tenancy.php';
const SEAM = readN(SEAM_FILE);

/** Roots scanned for raw scoped SQL. */
const SCAN_ROOTS = ['portal/lib', 'portal/public'];

/** Files exempt from the closed world: the seam itself owns this SQL vocabulary. */
const EXEMPT = new Set([SEAM_FILE]);

/**
 * MIGRATION LEDGER — files still holding raw SQL against a tenant-scoped table, frozen 2026-08-08.
 * Remove an entry in the same PR that routes that file through the seam. Do not add entries.
 */
const LEDGER = [
  'portal/lib/ai.php',
  'portal/lib/alerts.php',
  'portal/lib/auth.php',
  'portal/lib/automation.php',
  'portal/lib/automation_approval.php',
  'portal/lib/automation_rollup.php',
  'portal/lib/client_dashboard.php',
  'portal/lib/patch.php',
  'portal/lib/policy_admin.php',
  'portal/lib/script_catalog.php',
  'portal/lib/scripts.php',
  'portal/lib/svc_notify.php',
  'portal/lib/tools.php',
  'portal/lib/work_queue.php',
  'portal/public/agent.php',
  'portal/public/agent_timeline.php',
  'portal/public/alerts_action.php',
  'portal/public/alerts_data.php',
  'portal/public/automation.php',
  'portal/public/clients.php',
  'portal/public/download.php',
  'portal/public/network.php',
  'portal/public/palette_data.php',
  'portal/public/password_reset.php',
  'portal/public/patches_action.php',
  'portal/public/patches_data.php',
  'portal/public/policies.php',
  'portal/public/script_catalog.php',
  'portal/public/tools_action.php',
  'portal/public/users.php',
];

/** Total raw scoped-SQL references across the ledger, frozen 2026-08-08. It must never rise. */
const LEDGER_TOTAL_REFERENCES = 80;

/** Parse the scoped-table world out of the seam, so this guard and the runtime share one list. */
function scopedTablesFromSeam() {
  const body = SEAM.slice(SEAM.indexOf('function tenant_scoped_tables'));
  const block = body.slice(body.indexOf('return ['), body.indexOf('];'));
  return [...block.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
}

const SCOPED = scopedTablesFromSeam();

/** Same matching rule as tenant_sql_scoped_tables(): keyword + table position, literals stripped. */
function scopedRefsIn(text) {
  const stripped = text.replace(/'(?:[^'\\]|\\.)*'/g, "''");
  const re = new RegExp('\\b(?:FROM|JOIN|INTO|UPDATE)\\s+`?(' + SCOPED.join('|') + ')`?\\b', 'gi');
  return stripped.match(re) || [];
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

/* ── 1) The seam exists and is shaped the way the design requires. ──────────────────────────────── */

test('the seam exposes the functions the design names', () => {
  for (const fn of ['tenant_scoped_tables', 'tenant_sql_scoped_tables', 'tenant_mode',
                    'tenant_resolve', 'tenant_current', 'tenant_require', 'tenant_query']) {
    assert.match(SEAM, new RegExp(`function ${fn}\\s*\\(`), `${SEAM_FILE} must define ${fn}()`);
  }
});

test('the scoped-table world matches the founder ruling', () => {
  for (const must of ['clients', 'users', 'policies', 'policy_assignments', 'script_schedules',
                      'scripts', 'automations', 'automation_approval_decisions', 'maintenance_windows',
                      'patch_rollouts', 'software_licenses', 'alert_deliveries', 'svc_outbox',
                      'tool_actions']) {
    assert.ok(SCOPED.includes(must), `${must} is per-tenant (T-0 §3.2/§3.4) and must be scoped`);
  }
  // Ruled GLOBAL — scoping it would add a replay-boundary failure mode for no confidentiality gain.
  assert.ok(!SCOPED.includes('service_nonces'), 'service_nonces is global (T-0 §3.3)');
  // Ruled INHERITING — a second tenant_id on these is a copy of the parent that can disagree.
  for (const inherits of ['agents', 'jobs', 'alerts', 'inventory', 'audit_log', 'agent_metric_samples']) {
    assert.ok(!SCOPED.includes(inherits), `${inherits} inherits tenancy through its parent (T-0 §3.1)`);
  }
});

/* ── 2) Fail-closed, pinned in the source so it cannot be quietly relaxed. ──────────────────────── */

test('the seam refuses a scoped statement when no tenant resolves', () => {
  const fn = SEAM.slice(SEAM.indexOf('function tenant_query'));
  assert.match(fn, /throw new TenantScopeMissing/,
    'tenant_query() must refuse when no tenant is in scope — a forgotten scope has to yield an empty '
    + 'screen, never everyone rows');
  assert.match(fn, /\$tenantId === null \|\| \$tenantId <= 0/,
    'the refusal must trigger on a missing OR non-positive tenant, not merely on null');
});

test('the seam refuses to launder an unscoped statement', () => {
  const fn = SEAM.slice(SEAM.indexOf('function tenant_query'));
  assert.match(fn, /throw new TenantNotScoped/,
    'a statement touching no scoped table must be refused — the guard treats "went through the seam" '
    + 'as evidence a statement is scoped, so laundering unscoped SQL through it destroys that evidence');
});

test('the single-tenant fallback cannot survive into pool mode', () => {
  const fn = SEAM.slice(SEAM.indexOf('function tenant_resolve'), SEAM.indexOf('function tenant_current'));
  assert.match(fn, /\$mode === 'single' \? MP_SINGLE_TENANT_ID : null/,
    'in pool mode a user with no tenant is a BUG; answering MP_SINGLE_TENANT_ID would silently hand '
    + "them 8 West's data. The fallback must be conditional on single mode.");
});

/* ── 3) The closed world, enforced against the ledger. ──────────────────────────────────────────── */

test('no file outside the ledger holds raw SQL against a tenant-scoped table', () => {
  const offenders = [];
  let total = 0;
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (EXEMPT.has(rel)) continue;
      const refs = scopedRefsIn(readN(rel));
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
    return scopedRefsIn(readN(rel)).length === 0;
  });
  assert.deepEqual(stale, [],
    'These ledger entries no longer hold raw scoped SQL (or no longer exist). Remove them from LEDGER\n'
    + 'in the same PR that cleaned them — a ledger that keeps entries after the debt is paid decays\n'
    + 'into a permanent allowlist, which is the failure mode this guard exists to prevent:\n  '
    + stale.join('\n  '));
});

/* ── 4) Orphan guard. ──────────────────────────────────────────────────────────────────────────── */

test('CI actually executes the tenancy suite', () => {
  const ci = readN('.github/workflows/ci.yml');
  assert.match(ci, /php\s+portal\/tests\/tenancy_test\.php/,
    'ci.yml must run portal/tests/tenancy_test.php — a suite CI never invokes cannot fail, so it '
    + 'guards nothing');
});
