'use strict';
/**
 * Phase 7 / T-5 — SERVICE-CHANNEL TENANT CLAIM GUARD (test-only).
 *
 * WHAT THIS PROTECTS. The api/svc/* endpoints that take agent_id from the request were the
 * last machine door with no tenant discipline (blocker 3): require_service() proves possession of
 * ONE global secret, so binding tenant-of(request agent_id) would authenticate existence, not
 * entitlement. T-5's answer, pinned here:
 *
 *   1. the portal DERIVES the tenant from its own agents row and cross-checks the request's claim
 *      via the pure gate mp_svc_tenant_gate() — the claim is never the source of the bind;
 *   2. every gated endpoint binds (or per-item scopes) BEFORE its writes;
 *   3. verify_agent.php carries tenant_id in its response — the claim's origin: the backend only
 *      ever echoes what the portal itself asserted at hello time;
 *   4. the two outbox INSERTs stamp their LINEAGE tenant (alert → agents.tenant_id, ruling R3 —
 *      never clients, whose FK is nullable; never the bound tenant, which cron lacks or the
 *      future per-tenant loop would set to the wrong device's visitor).
 *
 * WHY A GUARD. The natural next edit to one of these files is exactly the pre-T-5 shape (trust
 * agent_id, skip the gate) — same closed-world technique as the seam, resolver, and ownership
 * guards.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripPhpComments = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');

/** The request-supplied-agent_id endpoints, each of which must gate then bind/scope. */
const GATED = [
  'portal/public/api/svc/job_result.php',
  'portal/public/api/svc/job_requeue.php',
  'portal/public/api/svc/metrics_snapshot.php',
];

/**
 * RETIRED 2026-08-09 (founder decision, T-5 doc §8 Q1): both were caller-less — measured in T-5,
 * nothing in this repository or the RT backend ever called them — so they were removed outright
 * rather than carried as gated-but-dead surface (job minting lives in lib/job_dispatch.php;
 * policy directives reach agents via api/heartbeat.php).
 */
const RETIRED = [
  'portal/public/api/svc/job_create.php',
  'portal/public/api/svc/agent_policy.php',
];

test('the retired caller-less svc endpoints stay retired', () => {
  for (const rel of RETIRED) {
    assert.ok(!fs.existsSync(path.join(REPO_ROOT, rel)),
      `${rel} was retired 2026-08-09 (caller-less; founder decision). Reintroducing a `
      + 'machine-channel endpoint is a NEW surface: it needs its own review, the svc tenant '
      + 'gate, and a row in docs/contracts/CONTROL_PLANE_API_V1.md — not a resurrection.');
  }
});

test('every gated svc endpoint derives via its own agents row + mp_svc_tenant_gate, then binds', () => {
  for (const rel of GATED) {
    const code = stripPhpComments(readN(rel));
    assert.match(code, /require_once __DIR__ \. '\/\.\.\/\.\.\/\.\.\/lib\/tenancy\.php'/,
      `${rel} must load the seam (undefined-function fatal otherwise, invisible to php -l)`);
    // T-6: the row fetch also joins the tenant's lifecycle status, which the gate refuses on in
    // pool mode (suspension = the svc write doors close; single mode ignores it, byte-identical).
    assert.match(code, /SELECT a\.id, a\.tenant_id, t\.status AS tenant_status FROM agents a LEFT JOIN tenants t ON t\.id = a\.tenant_id WHERE a\.id\s*=\s*\?/,
      `${rel} must fetch ITS OWN agents row (id + tenant_id + tenant status) for the derivation`);
    assert.match(code, /mp_svc_tenant_gate\([^;]*tenant_status/, `${rel} must run the claim gate WITH the tenant status`);
    // The REFUSAL EXIT itself is pinned — a gate that audits but proceeds is the failure mode
    // this guard exists to prevent (in metrics_snapshot a dropped `continue` would even fail
    // quietly: the per-item writes commit and the later scope TypeError is swallowed).
    assert.match(code, /if \(!\$gate\['ok'\]\)/, `${rel} must branch on the gate verdict`);
    if (rel.endsWith('metrics_snapshot.php')) {
      // A batch spans tenants: per-item scope for the alert evaluation, never a process bind.
      assert.match(code, /if \(!\$gate\['ok'\]\) \{[^}]*continue;/s,
        `${rel} must SKIP a refused item before its writes`);
      assert.match(code, /tenant_scope\(\$tenantByAgent/, `${rel} must per-item scope the alert evaluation`);
      assert.match(code, /\$tenantByAgent\[\$aid\] = \$gate\['tenant_id'\]/,
        'the alert scope must come from the accepted gate result');
      const auditAt = code.indexOf("audit(null, null, 'svc_tenant_deny'");
      const commitAt = code.indexOf('$pdo->commit()');
      assert.ok(commitAt >= 0 && auditAt > commitAt, 'only committed attempts may audit denials');
      assert.ok(!/tenant_bind\(/.test(code), `${rel} must NOT process-bind — one batch, many tenants`);
    } else {
      assert.match(code, /if \(!\$gate\['ok'\]\) \{[\s\S]{0,220}?json_err\('Not accepted'/,
        `${rel} must refuse outward (generic message) on a failed gate`);
      assert.match(code, /tenant_bind\(\$gate\['tenant_id'\]\)/,
        `${rel} must bind the GATE'S derived tenant (never a request field)`);
    }
    // The bind/scope source is the gate result; the raw claim must never reach tenant_bind.
    assert.ok(!/tenant_bind\(\s*(?:\(int\))?\s*\$(?:_GET|_POST|in)\b/.test(code),
      `${rel} must never bind a request-supplied value`);
  }
});

test('refusals are audited with the reason vocabulary, and the gate itself keeps it', () => {
  for (const rel of GATED) {
    const code = stripPhpComments(readN(rel));
    assert.match(code, /svc_tenant_deny/, `${rel} must audit gate refusals as svc_tenant_deny`);
  }
  const seam = stripPhpComments(readN('portal/lib/tenancy.php'));
  // Slice ends at the next function so the pin cannot be satisfied by mp_enroll_tenant_gate's
  // identical 'tenant_unresolved' string further down the file.
  const gate = seam.slice(seam.indexOf('function mp_svc_tenant_gate'), seam.indexOf('function mp_agent_tenant_lineage'));
  for (const reason of ['agent_unknown', 'tenant_unresolved', 'claim_missing', 'claim_invalid', 'tenant_mismatch']) {
    assert.ok(gate.includes(`'${reason}'`), `mp_svc_tenant_gate must keep the '${reason}' refusal`);
  }
  // Pool mode must refuse a claim-less request; single mode's tolerance is the deploy-ordering
  // bridge (old RT container), not a permanent hole.
  assert.match(gate, /'pool'\)\s*return \['ok' => false, 'reason' => 'claim_missing'/,
    'pool mode must refuse claim-less svc requests');
});

test('verify_agent asserts the tenant the backend will echo, from the token-authenticated row', () => {
  const code = stripPhpComments(readN('portal/public/api/svc/verify_agent.php'));
  assert.match(code, /tenant_of_agent\(\$a\)/, 'the tenant must derive from the token-matched row');
  assert.match(code, /'tenant_id'\s*=>\s*\$tenantId/, 'the response must carry tenant_id');
  assert.match(code, /tenant_bind\(\$tenantId\)/, 'verify_agent must bind its derived tenant');
});

test('the ONE device-to-tenant derivation is shared — the gate cannot diverge from tenant_of_agent', () => {
  const seam = stripPhpComments(readN('portal/lib/tenancy.php'));
  const toa = seam.slice(seam.indexOf('function tenant_of_agent'), seam.indexOf('function mp_svc_tenant_gate'));
  assert.match(toa, /mp_agent_row_tenant\(\$agent, tenant_mode\(\)\)/,
    'tenant_of_agent must resolve through mp_agent_row_tenant');
  const gate = seam.slice(seam.indexOf('function mp_svc_tenant_gate'));
  assert.match(gate, /mp_agent_row_tenant\(\$agentRow, \$mode\)/,
    'mp_svc_tenant_gate must resolve through mp_agent_row_tenant');
  // R3: the row derivation reads the agents row's own column, never a clients join.
  const mart = seam.slice(seam.indexOf('function mp_agent_row_tenant'), seam.indexOf('function tenant_of_agent'));
  assert.ok(!/clients/i.test(mart), 'the device derivation must not reach through clients (nullable FK)');
});

test('both outbox stamps are LINEAGE-derived and refuse on missing lineage', () => {
  const alerts = stripPhpComments(readN('portal/lib/alerts.php'));
  const enq = alerts.slice(alerts.indexOf('function alert_enqueue'), alerts.indexOf('function alert_dependency_suppression'));
  assert.match(enq, /SELECT ag\.tenant_id FROM alerts a JOIN agents ag ON ag\.id = a\.agent_id WHERE a\.id = \?/,
    'alert_enqueue must derive from the alert\'s device (agents.tenant_id)');
  assert.match(enq, /throw new TenantScopeMissing/, 'no lineage must refuse, not default');
  assert.match(enq, /\$boundTenantId\s*=\s*tenant_require\(\)/,
    'alert_enqueue must capture the admitted tenant scope');
  assert.match(enq, /\$tenantId\s*!==\s*\$boundTenantId/,
    'lineage must agree with the admitted scope before and after the lifecycle lock');
  assert.match(enq, /mp_active_tenant_write\(\$pdo,\s*\$tenantId/,
    'enqueue must serialize with suspend and close');
  assert.match(enq, /tenant_prepare\(\$transactionPdo,\s*\n?\s*"INSERT INTO alert_deliveries \(tenant_id,/,
    'the delivery INSERT must go through the locked seam, stamped first');

  const svc = stripPhpComments(readN('portal/lib/svc_notify.php'));
  assert.match(svc, /ag\.tenant_id/, 'svc_alert_join_row must project the device owner');
  const notify = svc.slice(svc.indexOf('function svc_notify_alert_event'), svc.indexOf('function svc_alert_join_row'));
  assert.match(notify, /throw new TenantScopeMissing/, 'no lineage must refuse, not default');
  assert.match(notify, /\$boundTenantId\s*=\s*tenant_require\(\)/,
    'svc enqueue must capture the admitted tenant scope');
  assert.match(notify, /\$tenantId\s*!==\s*\$boundTenantId/,
    'svc lineage must agree with the admitted scope before and after the lifecycle lock');
  assert.match(notify, /mp_active_tenant_write\(\$pdo,\s*\$tenantId/,
    'svc enqueue must serialize with suspend and close');
  assert.match(notify, /\$lockedRow\s*=\s*svc_alert_join_row\(\$transactionPdo,\s*\$alertId\)/,
    'svc enqueue must re-read lineage after taking the lifecycle lock');
  assert.match(notify, /tenant_query\(\$transactionPdo,\s*\n?\s*'INSERT INTO svc_outbox \(tenant_id,/,
    'the outbox INSERT must go through the locked seam, stamped first');
});

test('the portal passes DEVICE lineage (never the session) to the RT backend', () => {
  const seam = stripPhpComments(readN('portal/lib/tenancy.php'));
  const lin = seam.slice(seam.indexOf('function mp_agent_tenant_lineage'));
  assert.match(lin, /SELECT id, tenant_id FROM agents WHERE id = \?/,
    'the lineage helper must read the agents row');
  const jd = stripPhpComments(readN('portal/lib/job_dispatch.php'));
  assert.match(jd, /mp_agent_tenant_lineage\(\$pdo, \$agentId\)/,
    'the dispatcher must forward the device\'s lineage tenant');
  assert.ok(!/tenant_require\(\)|tenant_effective\(\)/.test(jd),
    'the dispatcher must never forward a session tenant — cron dispatches too');
});

/**
 * T-7 (2026-08-10): NO PRESENCE READ MAY OMIT ITS TENANT.
 *
 * T-5 made the backend's tenant filter optional-and-additive, so "no filter" meant "today's
 * behaviour". T-7 hardened it to strict agreement — a one-sided pair now reads OFFLINE, because a
 * check you can skip by omission is not a check. That inverted the cost of forgetting the argument:
 * an unfiltered caller used to get the right answer and now deterministically gets "offline".
 *
 * It cost us one real defect before this guard existed. portal/cron/isolation_watch.php probed
 * `rt_agent_online($aid)` with no tenant; had it shipped, the Phase 6.1c isolation probe could never
 * report ANSWERED, and every latched critical `isolated_device_silent` alert would have carried
 * "no answer (agent dark or management plane down)" for a device that was alive and reachable — a
 * false diagnostic on a containment alert, at the exact moment an operator is trusting it. No alert
 * was lost; the DIAGNOSIS was. php -l cannot see this, no unit test covered it, and with one tenant
 * every other gate stays green. So it is pinned here.
 */
test('every presence read passes a tenant — omission is not a bypass, it is a wrong answer', () => {
  const CALLERS = /\b(rt_agent_online|rt_presence_one|rt_presence)\s*\(\s*([^;]*?)\)\s*[;,)]/g;
  const offenders = [];
  for (const rel of ['portal/lib', 'portal/public', 'portal/cron'].flatMap((dir) => {
    const out = [];
    const walk = (d) => {
      for (const e of fs.readdirSync(path.join(REPO_ROOT, d), { withFileTypes: true })) {
        const next = `${d}/${e.name}`;
        if (e.isDirectory()) walk(next);
        else if (e.name.endsWith('.php')) out.push(next);
      }
    };
    walk(dir);
    return out;
  })) {
    const code = stripPhpComments(readN(rel));
    for (const m of code.matchAll(CALLERS)) {
      // The definitions themselves live in realtime.php and legitimately declare the parameter.
      if (rel === 'portal/lib/realtime.php' && /function\s+$/.test(code.slice(0, m.index))) continue;
      const args = m[2];
      if (!args.includes(',')) {
        offenders.push(`${rel}: ${m[1]}(${args.trim().slice(0, 40)}) — no tenant argument`);
      }
    }
  }
  assert.deepEqual(offenders, [],
    'These presence reads omit the tenant. Since T-7 the backend answers a read only when the\n'
    + "caller's tenant and the connection's portal-verified tenant AGREE, so an omitted tenant reads\n"
    + 'OFFLINE for every agent — silently wrong, not merely unfiltered. Pass the DEVICE lineage\n'
    + '(mp_agent_tenant_lineage) from cron//machine paths and tenant_effective() from session pages:\n  '
    + offenders.join('\n  '));
});
