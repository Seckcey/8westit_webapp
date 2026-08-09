'use strict';

/**
 * Phase 7 / T-5 — tenant-aware routing (routing discipline only; the backend still has no DB).
 *
 * What is proven here:
 *  1. The tenant asserted by the portal's verify_agent response rides the connection identity and
 *     is echoed on every later portal call for that agent (metrics_snapshot items, job_result,
 *     job_requeue).
 *  2. /internal/dispatch refuses delivery (delivered:false → polling floor) when the request's
 *     tenant and the connection's verified tenant disagree, and delivers when they agree.
 *  3. /internal/presence with a tenant filter reports only matching agents as live; a mismatched
 *     or UNKNOWN tenant reads as offline (fail closed).
 *  4. Old-wire compatibility: with no tenant anywhere (pre-T-5 portal identity, claim-less
 *     requests) behaviour is byte-identical to today — additive, never load-bearing.
 */

const { test } = require('node:test');
const assert = require('node:assert');
const { bootBackend, MockAgent, signedRequest } = require('./helpers');

const GOOD_T1 = {
  ok: true, agent_id: 42, client_id: 7, site_id: 3, site: 'HQ',
  hostname: 'DESK-7', display_name: 'DESK-7', is_archived: false, policy_etag: 'p-1',
  tenant_id: 1,
};

// A pre-T-5 portal response: no tenant_id field at all.
const GOOD_LEGACY = {
  ok: true, agent_id: 42, client_id: 7, site_id: 3, site: 'HQ',
  hostname: 'DESK-7', display_name: 'DESK-7', is_archived: false, policy_etag: 'p-1',
};

async function connectAgent(ctx) {
  const agent = new MockAgent(ctx.wsUrl);
  await agent.open();
  agent.send('hello', { token: 'tok' });
  await agent.waitFor('welcome');
  return agent;
}

test('the verified tenant is echoed on metrics_snapshot items and job_result', async () => {
  const ctx = await bootBackend({
    cfg: { METRICS_SNAPSHOT_THROTTLE_SECS: 1 },
    portalHandlers: {
      verify_agent: () => ({ ...GOOD_T1 }),
      metrics_snapshot: () => ({ ok: true, updated: 1 }),
      job_result: () => ({ ok: true, already: false }),
    },
  });
  try {
    const agent = await connectAgent(ctx);
    agent.send('metrics', { cpu: 10 }, { id: null });

    // Deliver a command and return its result, so job_result fires.
    const disp = await signedRequest(ctx.httpBase, 'POST', '/internal/dispatch',
      { agent_id: 42, job_id: 9001, job_type: 'powershell', payload: 'echo hi' });
    assert.strictEqual(disp.json.delivered, true);
    const cmd = await agent.waitFor('command');
    agent.send('cmd_result', { job_id: cmd.d.job_id, status: 'done', exit_code: 0, output: 'hi' });
    await agent.waitFor('cmd_result_ack');

    const jr = ctx.portal.callsTo('job_result');
    assert.strictEqual(jr.length, 1);
    assert.strictEqual(jr[0].payload.tenant_id, 1, 'job_result must echo the verified tenant');

    // Snapshot flush (throttle=1s; the flush timer runs every ~5s — wait for it).
    let items = null;
    for (let i = 0; i < 70 && !items; i++) {
      await new Promise((r) => setTimeout(r, 100));
      const calls = ctx.portal.callsTo('metrics_snapshot');
      if (calls.length) items = calls[0].payload.items;
    }
    assert.ok(items && items.length >= 1, 'a snapshot must flush');
    const item = items.find((i) => i.agent_id === 42);
    assert.strictEqual(item.tenant_id, 1, 'snapshot items must carry the tenant claim');
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('dispatch refuses on tenant mismatch and delivers on match', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD_T1 }) } });
  try {
    const agent = await connectAgent(ctx);

    const wrong = await signedRequest(ctx.httpBase, 'POST', '/internal/dispatch',
      { agent_id: 42, job_id: 1, job_type: 'powershell', payload: 'x', tenant_id: 2 });
    assert.strictEqual(wrong.status, 200);
    assert.strictEqual(wrong.json.ok, true);
    assert.strictEqual(wrong.json.delivered, false, 'a mismatched tenant must not be delivered');

    const right = await signedRequest(ctx.httpBase, 'POST', '/internal/dispatch',
      { agent_id: 42, job_id: 2, job_type: 'powershell', payload: 'x', tenant_id: 1 });
    assert.strictEqual(right.json.delivered, true, 'a matching tenant must deliver');

    const none = await signedRequest(ctx.httpBase, 'POST', '/internal/dispatch',
      { agent_id: 42, job_id: 3, job_type: 'powershell', payload: 'x' });
    assert.strictEqual(none.json.delivered, true, 'an absent tenant must behave as today');
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('presence honours the tenant filter, failing closed on mismatch', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD_T1 }) } });
  try {
    const agent = await connectAgent(ctx);
    agent.send('metrics', { cpu: 5 }, { id: null });
    await new Promise((r) => setTimeout(r, 100));

    const match = await signedRequest(ctx.httpBase, 'GET', '/internal/presence?agent_ids=42&tenant_id=1', undefined);
    assert.strictEqual(match.json.agents['42'].online, true, 'the owning tenant sees its agent live');

    const other = await signedRequest(ctx.httpBase, 'GET', '/internal/presence?agent_ids=42&tenant_id=2', undefined);
    assert.strictEqual(other.json.agents['42'].online, false, 'another tenant reads offline');
    assert.strictEqual(other.json.agents['42'].cpu, undefined, 'no metrics leak on a filtered read');

    const nofilter = await signedRequest(ctx.httpBase, 'GET', '/internal/presence?agent_ids=42', undefined);
    assert.strictEqual(nofilter.json.agents['42'].online, true, 'no filter = today\'s behaviour');
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('a refused cmd_ack requeues with the tenant claim attached', async () => {
  const ctx = await bootBackend({
    portalHandlers: {
      verify_agent: () => ({ ...GOOD_T1 }),
      job_requeue: () => ({ ok: true }),
    },
  });
  try {
    const agent = await connectAgent(ctx);
    await signedRequest(ctx.httpBase, 'POST', '/internal/dispatch',
      { agent_id: 42, job_id: 77, job_type: 'powershell', payload: 'x', tenant_id: 1 });
    const cmd = await agent.waitFor('command');
    agent.send('cmd_ack', { job_id: cmd.d.job_id, accepted: false, reason: 'busy' });

    let rq = [];
    for (let i = 0; i < 30 && rq.length === 0; i++) {
      await new Promise((r) => setTimeout(r, 100));
      rq = ctx.portal.callsTo('job_requeue');
    }
    assert.strictEqual(rq.length, 1, 'the refused command must requeue');
    assert.strictEqual(rq[0].payload.tenant_id, 1, 'the requeue must carry the tenant claim');
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('old wire: no tenant anywhere behaves exactly as today', async () => {
  const ctx = await bootBackend({
    cfg: { METRICS_SNAPSHOT_THROTTLE_SECS: 1 },
    portalHandlers: {
      verify_agent: () => ({ ...GOOD_LEGACY }),
      metrics_snapshot: () => ({ ok: true, updated: 1 }),
    },
  });
  try {
    const agent = await connectAgent(ctx);
    agent.send('metrics', { cpu: 7 }, { id: null });
    await new Promise((r) => setTimeout(r, 100));

    // Dispatch WITH a tenant param against a legacy (tenant-less) connection identity: the check
    // needs both sides, so it must deliver (mixed-version tolerance while tenancy is 'single').
    const disp = await signedRequest(ctx.httpBase, 'POST', '/internal/dispatch',
      { agent_id: 42, job_id: 5, job_type: 'powershell', payload: 'x', tenant_id: 1 });
    assert.strictEqual(disp.json.delivered, true);

    // Presence with a filter against an unknown-tenant connection: fail closed (offline)...
    const filtered = await signedRequest(ctx.httpBase, 'GET', '/internal/presence?agent_ids=42&tenant_id=1', undefined);
    assert.strictEqual(filtered.json.agents['42'].online, false);
    // ...and without the filter, unchanged.
    const plain = await signedRequest(ctx.httpBase, 'GET', '/internal/presence?agent_ids=42', undefined);
    assert.strictEqual(plain.json.agents['42'].online, true);

    // Snapshot items must NOT invent a claim.
    let items = null;
    for (let i = 0; i < 70 && !items; i++) {
      await new Promise((r) => setTimeout(r, 100));
      const calls = ctx.portal.callsTo('metrics_snapshot');
      if (calls.length) items = calls[0].payload.items;
    }
    assert.ok(items && items.length >= 1);
    assert.strictEqual(items.find((i) => i.agent_id === 42).tenant_id, undefined,
      'no verified tenant → no claim field');
    agent.close();
  } finally {
    await ctx.close();
  }
});
