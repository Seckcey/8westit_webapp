'use strict';

const { test } = require('node:test');
const assert = require('node:assert');
const { bootBackend, MockAgent, signedRequest, plainGet, TEST_SECRET } = require('./helpers');

const GOOD = {
  ok: true, agent_id: 42, client_id: 7, site_id: 3, site: 'HQ',
  hostname: 'DESK-7', display_name: 'DESK-7', is_archived: false, policy_etag: 'p-1',
};

function metricsViewer(ctx) {
  const { WebSocket } = require('ws');
  const ws = new WebSocket(ctx.wsUrl + '?view=metrics', ['milepost.v1']);
  const inbox = [], waiters = [];
  ws.on('message', (raw) => { inbox.push(JSON.parse(raw)); while (inbox.length && waiters.length) waiters.shift()(inbox.shift()); });
  return {
    ws,
    open: () => new Promise((resolve, reject) => { ws.once('open', resolve); ws.once('error', reject); }),
    read: () => new Promise((resolve, reject) => {
      if (inbox.length) return resolve(inbox.shift());
      const timer = setTimeout(() => reject(new Error('viewer frame timed out')), 2000);
      waiters.push((value) => { clearTimeout(timer); resolve(value); });
    }),
    closed: () => new Promise((resolve) => ws.once('close', (code, reason) => resolve({ code, reason: reason.toString() }))),
  };
}

test('scoped one-use viewer tickets push actual samples and release cadence after the last view closes', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD, tenant_id: 7 }) } });
  const sockets = [];
  try {
    const agent = new MockAgent(ctx.wsUrl); sockets.push(agent.ws);
    await agent.open(); agent.send('hello', { token: 'tok', min_metrics_interval: 2 }); await agent.waitFor('welcome');
    const mint = async (tenant_id = 7) => (await signedRequest(ctx.httpBase, 'POST', '/internal/viewer-open', { agent_id: 42, tenant_id })).json;
    assert.equal((await mint(8)).ok, false); assert.equal((await mint(null)).ok, false);
    assert.equal((await signedRequest(ctx.httpBase, 'POST', '/internal/viewer-open', [])).status, 400);
    assert.equal((await plainGet(ctx.httpBase, '/internal/viewer-open')).status, 401);
    const ticket = await mint();
    const first = metricsViewer(ctx); sockets.push(first.ws); await first.open();
    first.ws.send(JSON.stringify({ t: 'metrics_view', d: { ticket: ticket.ticket } })); await first.read();
    assert.equal((await agent.waitFor('set_metrics_interval')).d.seconds, 2);
    const replay = metricsViewer(ctx); sockets.push(replay.ws); await replay.open();
    const replayClosed = replay.closed(); replay.ws.send(JSON.stringify({ t: 'metrics_view', d: { ticket: ticket.ticket } }));
    assert.equal((await replayClosed).code, 1008);
    const second = metricsViewer(ctx); sockets.push(second.ws); await second.open();
    second.ws.send(JSON.stringify({ t: 'metrics_view', d: { ticket: (await mint()).ticket } })); await second.read();
    agent.send('metrics', { sampled_at: 1700000000, cpu: 12, mem: 34,
      series: [{ k: 'disk_read_bps', i: '', v: 4096 }, { k: 'net_down_kbps', i: '', v: 850 }] });
    const pushed = (await first.read()).d; await second.read();
    assert.equal(pushed.cpu, 12); assert.equal(pushed.sampled_at, 1700000000);
    assert.equal(pushed.series[0].v, 4096); assert.ok(pushed.received_at > 1700000000);
    const firstClosed = first.closed(); first.ws.close(); await firstClosed;
    await new Promise((r) => setTimeout(r, 10));
    assert.equal(ctx.app.hub.current(42).metricsInterval, 2, 'second view still owns fast cadence');
    const secondClosed = second.closed(); second.ws.close(); await secondClosed;
    assert.equal((await agent.waitFor('set_metrics_interval')).d.seconds, 60);
  } finally { sockets.forEach((s) => s.terminate()); await ctx.close(); }
});

test('old agents retain five-second minimum; viewer authorization expires and read-only viewers cannot send commands', async () => {
  const ctx = await bootBackend({ serverOverrides: { viewerLifetimeMs: 150 }, portalHandlers: { verify_agent: () => ({ ...GOOD, tenant_id: 7 }) } });
  const sockets = [];
  try {
    const agent = new MockAgent(ctx.wsUrl); sockets.push(agent.ws); await agent.open();
    agent.send('hello', { token: 'tok' }); await agent.waitFor('welcome');
    const open = async () => {
      const ticket = (await signedRequest(ctx.httpBase, 'POST', '/internal/viewer-open', { agent_id: 42, tenant_id: 7 })).json.ticket;
      const v = metricsViewer(ctx); sockets.push(v.ws); await v.open();
      v.ws.send(JSON.stringify({ t: 'metrics_view', d: { ticket } })); await v.read(); return v;
    };
    const view = await open(); assert.equal((await agent.waitFor('set_metrics_interval')).d.seconds, 5);
    const expired = await view.closed(); assert.equal(expired.reason, 'renew portal authorization');
    assert.equal((await agent.waitFor('set_metrics_interval')).d.seconds, 60);
    const other = await open(); await agent.waitFor('set_metrics_interval');
    const refused = other.closed(); other.ws.send(JSON.stringify({ t: 'command', d: { job_type: 'cmd' } }));
    assert.equal((await refused).code, 1008); assert.equal((await agent.waitFor('set_metrics_interval')).d.seconds, 60);
  } finally { sockets.forEach((s) => s.terminate()); await ctx.close(); }
});

test('viewer backpressure drops samples without queuing or altering the real latest value', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD, tenant_id: 7 }) } });
  let agent, view;
  try {
    agent = new MockAgent(ctx.wsUrl); await agent.open(); agent.send('hello', { token: 'tok' }); await agent.waitFor('welcome');
    const ticket = (await signedRequest(ctx.httpBase, 'POST', '/internal/viewer-open', { agent_id: 42, tenant_id: 7 })).json.ticket;
    view = metricsViewer(ctx); await view.open(); view.ws.send(JSON.stringify({ t: 'metrics_view', d: { ticket } })); await view.read();
    const serverView = [...ctx.app.wss.clients].find((s) => s !== ctx.app.hub.current(42).ws);
    Object.defineProperty(serverView, 'bufferedAmount', { value: 2000000, configurable: true });
    agent.send('metrics', { cpu: 55 }); await new Promise((r) => setTimeout(r, 25));
    assert.equal(ctx.app.store.getPresence([42], 7)[42].cpu, 55);
    Object.defineProperty(serverView, 'bufferedAmount', { value: 0, configurable: true });
    agent.send('metrics', { cpu: 66 }); assert.equal((await view.read()).d.cpu, 66, 'blocked sample was never queued');
    serverView.send = () => { throw new Error('viewer disappeared'); };
    ctx.app.store.recordMetrics(42, { cpu: 77 }, 7);
    assert.equal(ctx.app.store.getPresence([42], 7)[42].cpu, 77, 'viewer send failure cannot interrupt metrics recording');
  } finally { agent?.ws.terminate(); view?.ws.terminate(); await ctx.close(); }
});

test('backend shutdown closes both admitted and still-authenticating metric viewers', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD, tenant_id: 7 }) } });
  let agent, admitted, pending, stopped = false;
  try {
    agent = new MockAgent(ctx.wsUrl); await agent.open(); agent.send('hello', { token: 'tok' }); await agent.waitFor('welcome');
    const ticket = (await signedRequest(ctx.httpBase, 'POST', '/internal/viewer-open', { agent_id: 42, tenant_id: 7 })).json.ticket;
    admitted = metricsViewer(ctx); await admitted.open();
    admitted.ws.send(JSON.stringify({ t: 'metrics_view', d: { ticket } })); await admitted.read();
    pending = metricsViewer(ctx); await pending.open();
    const closed = [admitted.closed(), pending.closed()];
    const shutdown = ctx.close();
    for (const outcome of await Promise.all(closed)) { assert.equal(outcome.code, 1001); assert.equal(outcome.reason, 'server shutdown'); }
    await shutdown; stopped = true;
  } finally { agent?.ws.terminate(); admitted?.ws.terminate(); pending?.ws.terminate(); if (!stopped) await ctx.close(); }
});

test('connect → presence online → /internal/presence reports live metrics', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD }) } });
  try {
    const agent = new MockAgent(ctx.wsUrl);
    await agent.open();
    agent.send('hello', { token: 'tok' });
    await agent.waitFor('welcome');

    // Push a metrics frame.
    agent.send('metrics', { cpu: 13.5, mem: 42.0, disk_c: 68.3, uptime_secs: 864000, logged_user: 'DESK-7\\frank', local_ip: '10.0.0.7' }, { id: null });
    // Give the server a tick to record it.
    await new Promise((r) => setTimeout(r, 100));

    const res = await signedRequest(ctx.httpBase, 'GET', '/internal/presence?agent_ids=42,43', undefined);
    assert.strictEqual(res.status, 200);
    assert.strictEqual(res.json.ok, true);
    assert.strictEqual(res.json.agents['42'].online, true);
    assert.strictEqual(res.json.agents['42'].cpu, 13.5);
    assert.strictEqual(res.json.agents['42'].disk_c, 68.3);
    assert.strictEqual(res.json.agents['43'].online, false);
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('/internal/presence requires the service signature', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD }) } });
  try {
    // Unsigned plain GET → 401.
    const res = await plainGet(ctx.httpBase, '/internal/presence?agent_ids=42');
    assert.strictEqual(res.status, 401);
    assert.strictEqual(res.json.ok, false);

    // Wrong secret → 401.
    const bad = await signedRequest(ctx.httpBase, 'GET', '/internal/presence?agent_ids=42', undefined, 'f'.repeat(64));
    assert.strictEqual(bad.status, 401);
  } finally {
    await ctx.close();
  }
});

test('/healthz is public and reports connection count', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD }) } });
  try {
    let res = await plainGet(ctx.httpBase, '/healthz');
    assert.strictEqual(res.status, 200);
    assert.strictEqual(res.json.ok, true);
    assert.strictEqual(res.json.connections, 0);

    const agent = new MockAgent(ctx.wsUrl);
    await agent.open();
    agent.send('hello', { token: 'tok' });
    await agent.waitFor('welcome');

    res = await plainGet(ctx.httpBase, '/healthz');
    assert.strictEqual(res.json.connections, 1);
    assert.strictEqual(res.json.portal_reachable, true);
    agent.close();
  } finally {
    await ctx.close();
  }
});

test('disconnect flags the agent offline in presence', async () => {
  const ctx = await bootBackend({ portalHandlers: { verify_agent: () => ({ ...GOOD }) } });
  try {
    const agent = new MockAgent(ctx.wsUrl);
    await agent.open();
    agent.send('hello', { token: 'tok' });
    await agent.waitFor('welcome');
    agent.send('bye', { reason: 'service_stop' }, { id: null });
    await agent.waitClose();
    await new Promise((r) => setTimeout(r, 100));

    const res = await signedRequest(ctx.httpBase, 'GET', '/internal/presence?agent_ids=42', undefined);
    assert.strictEqual(res.json.agents['42'].online, false);
  } finally {
    await ctx.close();
  }
});
