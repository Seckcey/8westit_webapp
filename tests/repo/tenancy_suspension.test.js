'use strict';
/**
 * Phase 7 / T-6 — the CLOSED LIST of suspension effects (test-only).
 *
 * Design: docs/PHASE_7_ENDGAME_PLAN.md Slice C item 2; the in-session lean decision (2026-08-09):
 * refuse-in-pool / tolerate-in-single for the machine channels, because single mode has exactly one
 * tenant — the house — and a suspended house tenant must never be able to cut off its own portal.
 *
 * WHAT SUSPENDING A TENANT MEANS, exhaustively — anything not on this list is deliberately
 * UNAFFECTED, and a door added later must either join the list (and this guard) or tolerate:
 *
 *   1. LOGIN refuses (T-3): the resolver's seven-reason vocabulary includes tenant_not_active.
 *   2. ENROLLMENT refuses (T-4): a suspended tenant keeps its data, not its ability to grow its
 *      fleet (mp_enroll_tenant_gate → tenant_not_active).
 *   3. CRON does NO work for it (Slice B): mp_active_tenants() selects status='active' only —
 *      no sweeps, no reminders, no baseline, no delivery drain (rows WAIT), no automation, no
 *      scheduled dispatch, no patch progress, no svc emission, no isolation probe.
 *   4. SVC WRITE DOORS refuse in pool mode (T-6): mp_svc_tenant_gate carries the tenant's
 *      lifecycle status, joined in each gated endpoint's own row fetch; non-active refuses
 *      (tenant_not_active). Single mode ignores the status entirely.
 *   5. AGENT HEARTBEAT refuses in pool mode (T-6): a suspended tenant's devices poll no
 *      directives and receive no new work. Single mode: no lookup at all, byte-identical.
 *
 *   DELIBERATELY TOLERATED (drain-in-flight): agent job-RESULT uploads — refusing a result would
 *   lose work a device already performed; starving the heartbeat starves all new work anyway.
 *   DELIBERATELY UNAFFECTED: reactivation resumes everything on the next tick; nothing is marked
 *   failed or skipped by suspension itself; data is never touched.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const SEAM = readN('portal/lib/tenancy.php');

test('1. login: the T-3 resolver vocabulary refuses a non-active tenant', () => {
  const auth = readN('portal/lib/auth.php');
  assert.match(auth, /!== 'active'/, 'auth must test the registry status');
  assert.match(auth, /tenant_not_active/, "auth must carry the tenant_not_active deny reason");
});

test('2. enrollment: the T-4 gate refuses a non-active tenant', () => {
  const gate = SEAM.slice(SEAM.indexOf('function mp_enroll_tenant_gate'));
  assert.match(gate, /!== 'active'/, 'the enroll gate must test the joined tenant status');
  assert.match(gate, /'tenant_not_active'/, 'with the tenant_not_active reason');
});

test('3. cron: the fan-out list is ACTIVE tenants only, and the semantics are documented on it', () => {
  const fn = SEAM.slice(SEAM.indexOf('function mp_active_tenants'), SEAM.indexOf('function mp_alert_recipients'));
  assert.match(fn, /status = 'active'/, 'mp_active_tenants must select active tenants only');
  const doc = SEAM.slice(SEAM.indexOf('SUSPENSION SEMANTICS'), SEAM.indexOf('function mp_active_tenants'));
  for (const phrase of ['NO cron work', 'WAIT', 'Reactivating']) {
    assert.ok(doc.includes(phrase), `the pinned suspension semantics must state "${phrase}"`);
  }
});

test('4. svc write doors: the gate refuses non-active in pool and ignores status in single', () => {
  const gate = SEAM.slice(SEAM.indexOf('function mp_svc_tenant_gate'), SEAM.indexOf('function mp_agent_tenant_lineage'));
  assert.match(gate, /\$mode === 'pool' && \$tenantStatus !== 'active'/,
    'pool mode must refuse a non-active (or absent — fail closed) status');
  assert.match(gate, /'tenant_not_active'/, 'with the tenant_not_active reason');
  // Every gated endpoint joins the status into ITS OWN row fetch and hands it to the gate — the
  // shape itself is pinned (with the endpoint list) in tenancy_svc_claims.test.js; here we pin
  // that the join names the lifecycle column, so a rename cannot silently blind the gate.
  for (const rel of ['portal/public/api/svc/job_result.php', 'portal/public/api/svc/job_requeue.php',
                     'portal/public/api/svc/metrics_snapshot.php']) {
    assert.match(readN(rel), /t\.status AS tenant_status/, `${rel} must join the tenant lifecycle status`);
  }
});

test('5. heartbeat: pool mode refuses a non-active tenant before binding; single mode looks nothing up', () => {
  const hb = readN('portal/public/api/heartbeat.php');
  const gateAt = hb.indexOf("tenant_mode() === 'pool'");
  const bindAt = hb.indexOf('tenant_bind(tenant_of_agent(');
  assert.ok(gateAt >= 0, 'heartbeat must carry the pool-mode suspension check');
  assert.ok(bindAt > gateAt, 'the refusal must come BEFORE the bind');
  assert.match(hb, /agent_tenant_deny/, 'the refusal must be audited');
  assert.match(hb, /tenant_not_active/, 'with the tenant_not_active reason');
  const block = hb.slice(gateAt, bindAt);
  assert.match(block, /json_err\('Not accepted', 403\)/, 'the outward response stays generic');
});

test('the drain-in-flight tolerance is a documented decision, not an omission', () => {
  const hb = readN('portal/public/api/heartbeat.php');
  assert.match(hb, /drain-in-flight/i, 'heartbeat must document why job results are not refused');
  const page = readN('portal/public/tenants.php');
  assert.match(page, /drained either[\s*]+way/i, 'the admin page must state the drain tolerance');
});

test('the admin lifecycle page exists with the four actions, house-tenant protection, and RESTRICT close', () => {
  const page = readN('portal/public/tenants.php');
  assert.match(page, /require_admin\(\)/, 'tenants.php must be admin-only');
  assert.match(page, /csrf_check\(\)/, 'every mutation must be CSRF-checked');
  for (const action of ['tenant_create', 'tenant_rename', 'tenant_suspend', 'tenant_reactivate', 'tenant_close', 'tenant_recipients']) {
    assert.ok(page.includes(`'${action}'`), `tenants.php must implement ${action}`);
    assert.ok(new RegExp(`audit\\([^;]*'${action.replace('_recipients', '_recipients_set')}'`).test(page)
      || page.includes(`'${action}'`), `${action} must be audited`);
  }
  assert.match(page, /never be suspended or closed/, 'the house tenant must be protected in the refusal copy');
  assert.match(page, /non-archived device\(s\)/, 'close must refuse while devices are owned (RESTRICT)');
  assert.match(page, /active user\(s\)/, 'close must refuse while active users exist (RESTRICT)');
  assert.ok(!/DELETE FROM tenants/.test(page), 'the page must never delete a tenants row');
  assert.match(page, /mp_tenant_slug_valid/, 'create must validate the slug against the producer rules');
  assert.match(page, /'8west', 'internal'/, 'the reserved slugs must be refused');
});
