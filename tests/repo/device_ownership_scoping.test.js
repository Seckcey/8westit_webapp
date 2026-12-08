'use strict';
/**
 * Phase 7 — DEVICE OWNERSHIP GUARD (test-only).
 *
 * WHAT THIS PROTECTS. Ten operator-facing surfaces take a device id straight from the request and
 * then decide whether the caller may act on it. Until 2026-08-09 every one of them asked
 * "does this device exist" — `SELECT id FROM agents WHERE id=? AND is_archived=0` — and nothing
 * anywhere asked "is this device MINE". Under one tenant that is harmless, because every device is
 * ours. Under two it means an admin at one MSP can change one number in a form post and isolate, or
 * LIFT CONTAINMENT ON MID-INCIDENT, a machine belonging to another — more cross-tenant power than
 * the deliberate break-glass grant confers on anyone, since that grant is read-only and explicitly
 * excludes remote action (docs/PHASE_7_T0_TENANCY_DECISIONS.md §2.2).
 *
 * THE FIX THIS PINS. Each of these lookups resolves the device through the tenancy seam by joining
 * `clients`, which is a tenant-scoped table. That does two things at once: it makes the statement
 * pass through tenant_prepare() (so T-2's tenant predicate lands with NO further edit to these ten
 * files), and its INNER join fails closed for a device with no client row — correct for a
 * destructive action, and consistent with the founder ruling that a device is never customer-less.
 *
 * WHY A GUARD RATHER THAN A ONE-TIME EDIT. The original weakness was not a bug anyone introduced;
 * it was the natural thing to write in a single-tenant product, and it is exactly what the next
 * person will write again. This is the same closed-world technique already protecting the ransomware
 * sensor, governed host isolation and the tenancy seam itself.
 *
 * DELIBERATELY NOT COVERED: the portal/public/api/svc/* endpoints. Their binding landed with T-5
 * (2026-08-09, blocker 3 closed) but takes a DIFFERENT, deliberate shape: the tenant derives from
 * agents.tenant_id (the R3 authoritative device owner) cross-checked against the channel's claim
 * via mp_svc_tenant_gate(), NOT from a clients join — agents.client_id is nullable, and a result
 * write for a client-less device must still land. Their pins live in
 * tests/repo/tenancy_svc_claims.test.js; adding them to SURFACES here would demand the wrong
 * (clients-join) shape of them.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripPhpComments = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');

/** Every surface that resolves a device from a request-supplied id and then acts on it. */
const SURFACES = [
  ['portal/lib/tools.php', 'governed quick actions — isolate / lift isolation'],
  ['portal/public/remote.php', 'remote desktop session'],
  ['portal/public/agent_jobs.php', 'stored job output, incl. isolation receipts'],
  // Added by T-7 (2026-08-10). The 2026-08-09 pass hardened ten surfaces and MISSED this one — it
  // serves the same stored job output as agent_jobs.php to the same console, and went on deciding
  // entitlement by existence alone (T-SR pre-flight finding #6). A surface list that omits a
  // surface protects nothing, so the fix and the pin land together.
  ['portal/public/job_status.php', 'stored job output (live console poll)'],
  ['portal/public/agent_timeline.php', 'device activity timeline'],
  ['portal/public/agent_live.php', 'live device status'],
  ['portal/public/metrics_history.php', 'metric history'],
  ['portal/public/policy_preview.php', 'effective policy preview'],
  ['portal/public/network.php', 'LAN scan dispatch'],
  ['portal/public/policies.php', 'device group membership'],
];

// These request-id lookups check agents.tenant_id directly. A client's matching
// tenant in a JOIN cannot stand in for the device's current owner.
const AGENT_OWNER_LOOKUPS = [
  ['portal/public/agent.php'],
  ['portal/public/agent_update_policy.php'],
  ['portal/lib/native_page.php', 'mp_native_page_agent'],
  ['portal/public/terminal_open.php', 'mp_term_open_find_agent'],
  ['portal/lib/native_management.php', 'mp_native_request'],
  ['portal/lib/jobs.php', 'mp_job_insert_scoped'],
  ['portal/lib/westy_diag_driver.php', 'diag_load_agent'],
];

test('staff device lookups require the agent id, its current tenant and an unarchived device', () => {
  for (const [file, name] of AGENT_OWNER_LOOKUPS) {
    let code = stripPhpComments(readN(file));
    if (name) {
      const start = code.indexOf('function ' + name + '(');
      assert.ok(start >= 0, file + ' missing ' + name);
      code = code.slice(start).split(/\nfunction\s/)[0];
    }
    const reads = [...code.matchAll(/\bFROM\s+agents\b(?:\s+(a)\b)?[^'";]*?\bWHERE\s+([^'";]+)/gi)];
    assert.ok(reads.length, file + ' missing device lookup');
    for (const [, alias, where] of reads) {
      const column = alias ? 'a\\.' : '';
      for (const predicate of ['id\\s*=\\s*\\?', 'tenant_id\\s*=\\s*\\?', 'is_archived\\s*=\\s*0\\b']) {
        assert.match(where, new RegExp('(?:^|\\bAND\\s+)' + column + predicate, 'i'), file);
      }
    }
  }
});

/** The exact weakness this guard exists to prevent coming back. */
const EXISTENCE_ONLY = /(?:db\(\)|\$\w+)\s*->\s*(?:query|prepare)\s*\(\s*(['"])[^'"]*\bFROM\s+agents\s+WHERE\s+id\s*=\s*\?/i;

test('network enrollment dates are read within the acting tenant', () => {
  const code = stripPhpComments(readN('portal/public/network.php'));
  const reads = code.split(';').filter(sql => /\bFROM\s+agents\s+WHERE\b/i.test(sql) && /\bid\s+IN\s*\(/i.test(sql));
  assert.ok(reads.some(sql => /\bSELECT\s+id\s*,\s*enrolled_at\b/i.test(sql)), 'missing enrollment-date lookup');
  for (const sql of reads) {
    assert.match(sql, /\btenant_id\s*=\s*\?/, 'scope the network device list to its tenant');
    assert.match(sql, /->prepare\s*\(/, 'bind the device ids on the enrollment read');
  }
});

test('every request-id device lookup resolves OWNERSHIP, not mere existence', () => {
  const offenders = [];
  for (const [rel, what] of SURFACES) {
    const code = stripPhpComments(readN(rel));
    if (EXISTENCE_ONLY.test(code)) offenders.push(`${rel} (${what})`);
  }
  assert.deepEqual(offenders, [],
    'These surfaces resolve a device with a bare existence check against a request-supplied id.\n'
    + 'Route the lookup through the seam and join `clients`, e.g.\n'
    + "  tenant_prepare(db(), 'SELECT a.id FROM agents a JOIN clients c ON c.id = a.client_id "
    + "WHERE a.id=? AND a.is_archived=0')\n"
    + 'so the tenant predicate applies and a client-less device fails closed:\n  ' + offenders.join('\n  '));
});

test('each surface joins clients through the seam, so T-2 scopes it with no further edit', () => {
  const missing = [];
  for (const [rel, what] of SURFACES) {
    const code = stripPhpComments(readN(rel));
    // Most pages use db() directly. Lifecycle-serialized writers correctly pass the
    // transaction PDO into the same seam, so accept either exact connection shape.
    const seamJoin = /tenant_prepare\s*\(\s*(?:db\(\)|\$\w+)\s*,\s*(['"])[^'"]*FROM\s+agents\s+a\s+JOIN\s+clients\s+c\s+ON\s+c\.id\s*=\s*a\.client_id/i;
    if (!seamJoin.test(code)) missing.push(`${rel} (${what})`);
  }
  assert.deepEqual(missing, [],
    'These surfaces no longer resolve the device through the tenancy seam via a clients join:\n  '
    + missing.join('\n  '));
});

test('each surface actually loads the seam it calls', () => {
  const missing = [];
  for (const [rel] of SURFACES) {
    const code = readN(rel);
    // Either an explicit require, or auth.php/render.php which require tenancy.php themselves.
    const ok = /require_once __DIR__ \. '\/(?:\.\.\/)?lib\/tenancy\.php'/.test(code)
      || /require_once __DIR__ \. '\/(?:\.\.\/)?lib\/(?:auth|render)\.php'/.test(code)
      || /require_once __DIR__ \. '\/tenancy\.php'/.test(code);
    if (!ok) missing.push(rel);
  }
  assert.deepEqual(missing, [],
    'These call tenant_prepare() without loading portal/lib/tenancy.php — an undefined-function '
    + 'fatal at runtime that php -l cannot catch:\n  ' + missing.join('\n  '));
});

test('the service endpoints are covered by the T-5 svc-claim guard, not this one', () => {
  // Blocker 3 closed with T-5: the svc endpoints bind via mp_svc_tenant_gate() (lineage +
  // cross-checked claim), a deliberately different shape from the clients-join pinned here. Their
  // guard must exist and cover them — this test only proves the hand-off is real, so neither
  // guard can silently believe the other one has them. (The two caller-less endpoints,
  // agent_policy.php and job_create.php, were RETIRED outright 2026-08-09; the svc guard now
  // pins their ABSENCE instead of their gates.)
  const svcGuard = readN('tests/repo/tenancy_svc_claims.test.js');
  const gatedEndpoints = svcGuard.match(/const GATED = \[([\s\S]*?)\];/)?.[1] ?? '';
  for (const name of ['job_result.php', 'job_requeue.php', 'metrics_snapshot.php']) {
    assert.ok(gatedEndpoints.includes(`'portal/public/api/svc/${name}'`), `tenancy_svc_claims.test.js must exercise ${name}`);
  }
  for (const name of ['agent_policy.php', 'job_create.php']) {
    assert.ok(svcGuard.includes(name),
      `tenancy_svc_claims.test.js must pin retired ${name} as absent (resurrection guard)`);
  }
});
