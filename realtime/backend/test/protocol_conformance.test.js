'use strict';

/**
 * milepost.v1 PROTOCOL CONFORMANCE — Phase 1A (test-only; no runtime source was changed).
 *
 * The existing suites cover the happy paths and the auth/requeue/idempotency edges. These tests
 * close the conformance gaps that were NOT covered at commit 5a468f5:
 *
 *   1. the subprotocol is REQUIRED (missing / wrong -> the connection is not usable)
 *   2. forward compatibility over a LIVE socket (unknown `t`, unknown fields in `d` -> ignored, not fatal)
 *   3. `ts` is advisory only and is never used for authorization
 *   4. transport guards: binary frame -> 1003, oversize frame -> 1009
 *   5. graceful `bye` -> 1000
 *   6. the canonical portal-minted job_id survives the whole round trip unchanged
 *   7. cmd_result_ack is gated on durable persistence
 *   8. the stale-command sweep requeues to polling (the "agent silently ignored it" case)
 *
 * Everything here is synthetic. No network, no database, no production system.
 */

const test = require('node:test');
const assert = require('node:assert');
const { WebSocket } = require('ws');

const { bootBackend, MockAgent, protocol } = require('./helpers');
const { Dispatcher } = require('../src/dispatch');

/** A portal that welcomes any token, for tests that only care about the transport. */
const OK_PORTAL = {
  verify_agent: () => ({
    ok: true,
    agent_id: 42,
    client_id: 1,
    site_id: null,
    site: 'HQ',
    hostname: 'DESK-7',
    display_name: 'DESK-7',
    policy_etag: 'p-abc1234567',
  }),
  metrics_snapshot: () => ({ ok: true }),
};

/** Drive a socket to the point of being welcomed. */
async function connectAndHello(be, token = 'tok-good') {
  const agent = new MockAgent(be.wsUrl);
  await agent.open();
  agent.send('hello', {
    agent_uid: '3F2504E0-4F89-41D3-9A0C-0305E82C3301',
    token,
    agent_version: '1.6.0',
    caps: ['metrics', 'exec'],
  });
  const welcome = await agent.waitFor('welcome');
  return { agent, welcome };
}

const SUBPROTOCOL_REPEAT_COUNT = (() => {
  const configured = process.env.MILEPOST_SUBPROTOCOL_REPEAT_COUNT;
  const raw = configured === undefined
    ? (process.env.GITHUB_ACTIONS === 'true' && process.platform === 'linux' ? '100' : '1')
    : configured;
  if (!/^[1-9][0-9]*$/.test(raw)) {
    throw new Error('MILEPOST_SUBPROTOCOL_REPEAT_COUNT must be an integer from 1 through 100');
  }
  const count = Number(raw);
  if (!Number.isSafeInteger(count) || count > 100) {
    throw new Error('MILEPOST_SUBPROTOCOL_REPEAT_COUNT must be an integer from 1 through 100');
  }
  return count;
})();

async function repeatSubprotocolCase(t, label, run) {
  for (let iteration = 1; iteration <= SUBPROTOCOL_REPEAT_COUNT; iteration += 1) {
    await run(iteration);
  }
  t.diagnostic(
    `${label}: ${SUBPROTOCOL_REPEAT_COUNT} consecutive iteration(s) passed with fresh backend instances`
  );
}

/**
 * Probe only a missing or unsupported subprotocol. The timer is a failure guard, never an acceptance
 * criterion: a conformant result is either a handshake failure before open or an opened unsupported
 * socket closed by the server with protocol-error code 1002.
 */
function probeRejectedSubprotocol(wsUrl, protocols) {
  return new Promise((resolve) => {
    const ws = protocols === undefined ? new WebSocket(wsUrl) : new WebSocket(wsUrl, protocols);
    const outcome = {
      opened: false,
      negotiated: null,
      responseProtocol: null,
      closeCode: null,
      errorMessage: null,
      timedOut: false,
      how: null,
    };
    let settled = false;
    let guard = null;
    const done = (how) => {
      if (settled) return;
      settled = true;
      if (guard) clearTimeout(guard);
      outcome.how = how;
      try {
        ws.removeAllListeners();
        ws.on('error', () => {});
        if (ws.readyState === WebSocket.CONNECTING || ws.readyState === WebSocket.OPEN) ws.terminate();
      } catch (_) {
        /* ignore */
      }
      resolve(Object.assign({}, outcome));
    };
    guard = setTimeout(() => {
      outcome.timedOut = true;
      done('guard_timeout');
    }, 2000);
    ws.on('upgrade', (response) => {
      const selected = response.headers['sec-websocket-protocol'];
      outcome.responseProtocol = Array.isArray(selected) ? selected.join(', ') : (selected || null);
    });
    ws.on('open', () => {
      outcome.opened = true;
      outcome.negotiated = ws.protocol || '';
      if (
        outcome.negotiated === protocol.SUBPROTOCOL ||
        outcome.responseProtocol === protocol.SUBPROTOCOL
      ) {
        done('supported_protocol_negotiated');
      }
    });
    ws.on('error', (err) => {
      outcome.errorMessage = err && err.message ? err.message : String(err);
      if (!outcome.opened) done('handshake_error');
    });
    ws.on('close', (code) => {
      outcome.closeCode = code;
      if (!outcome.opened && outcome.errorMessage) done('handshake_error');
      else done(outcome.opened ? 'closed_after_open' : 'closed_before_open');
    });
  });
}

function assertRejectedSubprotocol(outcome, requestedProtocols, iteration) {
  const diagnostic = JSON.stringify({ iteration, requestedProtocols, outcome });
  assert.equal(outcome.timedOut, false, `unsupported socket reached the failure guard: ${diagnostic}`);
  assert.notEqual(
    outcome.negotiated,
    protocol.SUBPROTOCOL,
    `milepost.v1 was negotiated when it was not requested: ${diagnostic}`
  );
  assert.notEqual(
    outcome.responseProtocol,
    protocol.SUBPROTOCOL,
    `the handshake selected milepost.v1 when it was not requested: ${diagnostic}`
  );
  assert.notEqual(
    outcome.closeCode,
    4408,
    `subprotocol rejection waited for the unrelated hello deadline: ${diagnostic}`
  );

  const handshakeFailed = !outcome.opened && Boolean(outcome.errorMessage);
  const protocolErrorClose =
    outcome.opened && outcome.negotiated !== protocol.SUBPROTOCOL && outcome.closeCode === 1002;
  assert.equal(
    handshakeFailed || protocolErrorClose,
    true,
    `unsupported subprotocol produced neither handshake failure nor close 1002: ${diagnostic}`
  );
}

// ---------------------------------------------------------------------------
// 1. The subprotocol is REQUIRED
// ---------------------------------------------------------------------------

test('the milepost.v1 subprotocol is negotiated and echoed on a good connection', async (t) => {
  await repeatSubprotocolCase(t, 'correct milepost.v1 connection', async (iteration) => {
    const be = await bootBackend({ portalHandlers: OK_PORTAL });
    let agent = null;
    try {
      ({ agent } = await connectAndHello(be));
      assert.equal(
        agent.ws.protocol,
        protocol.SUBPROTOCOL,
        `iteration ${iteration}: the server must echo the pinned subprotocol on a usable session`
      );
      agent.close();
      await agent.waitClose();
    } finally {
      if (agent) agent.close();
      await be.close();
    }
  });
});

test('a connection with NO subprotocol is not served (protocol is version-pinned at the handshake)', async (t) => {
  await repeatSubprotocolCase(t, 'missing subprotocol rejection', async (iteration) => {
    const be = await bootBackend({ portalHandlers: OK_PORTAL });
    try {
      const outcome = await probeRejectedSubprotocol(be.wsUrl, undefined);
      assertRejectedSubprotocol(outcome, [], iteration);
    } finally {
      await be.close();
    }
  });
});

test('a connection with the WRONG subprotocol is rejected (a future milepost.v2 must not be served by a v1 server)', async (t) => {
  await repeatSubprotocolCase(t, 'wrong subprotocol rejection', async (iteration) => {
    const be = await bootBackend({ portalHandlers: OK_PORTAL });
    try {
      const requested = ['milepost.v2'];
      const outcome = await probeRejectedSubprotocol(be.wsUrl, requested);
      assertRejectedSubprotocol(outcome, requested, iteration);
    } finally {
      await be.close();
    }
  });
});

// ---------------------------------------------------------------------------
// 2. Forward compatibility, over a live socket
// ---------------------------------------------------------------------------

test('an UNKNOWN message type is ignored, not fatal — the socket survives (forward-compat)', async () => {
  const be = await bootBackend({ portalHandlers: OK_PORTAL });
  try {
    const { agent } = await connectAndHello(be);

    // A type this backend has never heard of, e.g. one added by a future agent.
    agent.send('quantum_telemetry', { some: 'future payload' });

    // Give the server a chance to (wrongly) close.
    await new Promise((r) => setTimeout(r, 300));
    assert.equal(agent.closed, null, 'an unknown `t` must NOT close the connection');
    assert.equal(agent.ws.readyState, WebSocket.OPEN, 'the socket must still be open');

    // And the connection must still work afterwards.
    agent.send('metrics', { cpu: 10, mem: 20, disk_c: 30 });
    await new Promise((r) => setTimeout(r, 100));
    assert.equal(agent.closed, null, 'the connection must remain usable after an unknown type');

    agent.close();
  } finally {
    await be.close();
  }
});

test('UNKNOWN FIELDS inside `d` are ignored, not rejected (forward-compat, end to end)', async () => {
  const be = await bootBackend({ portalHandlers: OK_PORTAL });
  try {
    const agent = new MockAgent(be.wsUrl);
    await agent.open();

    // A hello from a hypothetical newer agent carrying fields this backend does not know.
    agent.send('hello', {
      agent_uid: '3F2504E0-4F89-41D3-9A0C-0305E82C3301',
      token: 'tok-good',
      agent_version: '9.9.9',
      caps: ['metrics', 'exec', 'teleport'],
      unknown_future_field: { nested: [1, 2, 3] },
      another_one: 'ignore me',
    });

    const welcome = await agent.waitFor('welcome');
    assert.equal(welcome.d.agent_id, 42, 'unknown fields must not prevent a successful hello');

    agent.close();
  } finally {
    await be.close();
  }
});

test('an unknown top-level envelope field is tolerated', async () => {
  const be = await bootBackend({ portalHandlers: OK_PORTAL });
  try {
    const agent = new MockAgent(be.wsUrl);
    await agent.open();

    // Hand-rolled frame with an extra top-level key beyond {t,id,ts,ref,d}.
    agent.sendRaw(
      JSON.stringify({
        t: 'hello',
        id: protocol.uuid(),
        ts: protocol.nowSec(),
        ref: null,
        d: { agent_uid: 'X', token: 'tok-good', agent_version: '1.6.0' },
        future_top_level_key: 'should be ignored',
      })
    );

    const welcome = await agent.waitFor('welcome');
    assert.equal(welcome.t, 'welcome');

    agent.close();
  } finally {
    await be.close();
  }
});

// ---------------------------------------------------------------------------
// 3. `ts` is advisory only — NEVER used for authorization
// ---------------------------------------------------------------------------

test('`ts` is advisory: a wildly skewed agent clock still authenticates', async () => {
  const be = await bootBackend({ portalHandlers: OK_PORTAL });
  try {
    const agent = new MockAgent(be.wsUrl);
    await agent.open();

    // Epoch-zero clock. If `ts` were used for authorization this would be rejected.
    agent.send(
      'hello',
      { agent_uid: 'X', token: 'tok-good', agent_version: '1.6.0' },
      { ts: 0 }
    );

    const welcome = await agent.waitFor('welcome');
    assert.equal(welcome.d.agent_id, 42, 'a bad clock must not break auth (ts is advisory only)');

    agent.close();
  } finally {
    await be.close();
  }
});

// ---------------------------------------------------------------------------
// 4. Transport guards
// ---------------------------------------------------------------------------

test('a BINARY frame is a protocol violation -> close 1003 (text-only transport)', async () => {
  const be = await bootBackend({ portalHandlers: OK_PORTAL });
  try {
    const { agent } = await connectAndHello(be);
    agent.ws.send(Buffer.from([0x00, 0x01, 0x02, 0x03]));

    const closed = await agent.waitClose();
    assert.equal(closed.code, 1003, 'binary frames must close 1003 (unsupported data)');
  } finally {
    await be.close();
  }
});

test('an OVERSIZE frame is rejected -> close 1009 (256 KB cap)', async () => {
  const be = await bootBackend({ cfg: { MAX_WS_PAYLOAD_BYTES: 4096 }, portalHandlers: OK_PORTAL });
  try {
    const { agent } = await connectAndHello(be);
    // Comfortably past the (test-lowered) cap.
    agent.send('metrics', { cpu: 1, blob: 'x'.repeat(20000) });

    const closed = await agent.waitClose();
    assert.equal(closed.code, 1009, 'an oversize frame must close 1009 (too large)');
  } finally {
    await be.close();
  }
});

// ---------------------------------------------------------------------------
// 5. Graceful shutdown
// ---------------------------------------------------------------------------

test('`bye` closes the socket normally (1000)', async () => {
  const be = await bootBackend({ portalHandlers: OK_PORTAL });
  try {
    const { agent } = await connectAndHello(be);
    agent.send('bye', { reason: 'service_stop' });

    const closed = await agent.waitClose();
    assert.equal(closed.code, 1000, 'a graceful bye must close 1000');
  } finally {
    await be.close();
  }
});

// ---------------------------------------------------------------------------
// 6 + 7. Canonical job_id and ack-gated-on-persistence
// ---------------------------------------------------------------------------

test('the canonical portal-minted job_id survives command -> result -> portal -> ack unchanged', async () => {
  const persisted = [];
  const be = await bootBackend({
    portalHandlers: Object.assign({}, OK_PORTAL, {
      job_result: (payload) => {
        persisted.push(payload);
        return { ok: true, already: false };
      },
    }),
  });

  try {
    const { agent } = await connectAndHello(be);

    // The portal is the only minter of job ids. Use a distinctive one.
    const CANONICAL_JOB_ID = 987654;

    const dispatcher = new Dispatcher(be.portal, { persistResult() {}, clearResult() {} }, {
      info() {},
      warn() {},
    });
    const conn = be.app.hub.current(42);
    assert.ok(conn, 'the agent must be registered in the hub after welcome');

    dispatcher.deliver(conn, {
      job_id: CANONICAL_JOB_ID,
      job_type: 'powershell',
      payload: 'Get-Service Spooler',
      timeout_secs: 300,
    });

    const command = await agent.waitFor('command');
    assert.equal(command.d.job_id, CANONICAL_JOB_ID, 'the command must carry the portal-minted job_id verbatim');

    // Agent reports the terminal result, referencing the same canonical id.
    const resultEnv = agent.send(
      'cmd_result',
      { job_id: CANONICAL_JOB_ID, status: 'done', exit_code: 0, output: 'Running' },
      { ref: command.id }
    );
    await dispatcher.onCmdResult(conn, resultEnv);

    assert.equal(persisted.length, 1, 'the result must be persisted to the portal exactly once');
    assert.equal(
      persisted[0].job_id,
      CANONICAL_JOB_ID,
      'the portal must receive the SAME canonical job_id — no re-minting anywhere in the chain'
    );

    const ack = await agent.waitFor('cmd_result_ack');
    assert.equal(ack.d.job_id, CANONICAL_JOB_ID, 'the ack must reference the same canonical job_id');
    assert.equal(ack.d.persisted, true, 'the ack asserts durable persistence');
    assert.equal(dispatcher.pendingCount(42), 0, 'a persisted+acked job must leave the outbox');

    agent.close();
  } finally {
    await be.close();
  }
});

test('no cmd_result_ack is sent when the portal write fails (the REST fallback must remain the backstop)', async () => {
  const calls = [];
  const portal = {
    calls,
    async post(endpoint, payload) {
      calls.push({ endpoint, payload });
      if (endpoint === 'job_result') {
        const e = new Error('portal down');
        e.code = 'NETWORK_ERROR';
        throw e;
      }
      return endpoint === 'job_requeue' ? { ok: true, requeued: true } : { ok: true };
    },
  };

  const sent = [];
  const conn = { agentId: 42, send: (env) => (sent.push(env), true) };
  const dispatcher = new Dispatcher(portal, { persistResult() {}, clearResult() {} }, {
    info() {},
    warn() {},
  });

  await dispatcher.onCmdResult(conn, {
    id: 'res-1',
    d: { job_id: 501, status: 'done', exit_code: 0, output: 'ok' },
  });

  assert.equal(
    sent.filter((e) => e.t === 'cmd_result_ack').length,
    0,
    'the backend must NOT ack a result it failed to persist — the agent must keep it and fall back to REST'
  );
  assert.equal(
    dispatcher.pendingCount(42),
    0,
    'nothing was delivered in this test, so the outbox is empty regardless'
  );
});

// ---------------------------------------------------------------------------
// 8. The stale-command sweep (agent silently ignored the frame)
// ---------------------------------------------------------------------------

test('a delivered command that is never resolved is swept back to polling (no job stuck `running` forever)', async () => {
  const posts = [];
  const portal = {
    async post(endpoint, payload) {
      posts.push({ endpoint, payload });
      return { ok: true };
    },
  };
  const conn = { agentId: 42, send: () => true };
  const dispatcher = new Dispatcher(portal, { persistResult() {}, clearResult() {} }, {
    info() {},
    warn() {},
  });

  dispatcher.deliver(conn, { job_id: 777, job_type: 'powershell', payload: 'x', timeout_secs: 300 });
  assert.equal(dispatcher.pendingCount(42), 1, 'the command sits in the outbox awaiting a result');

  // Not yet past the grace (timeout_secs*2 + 60 = 660 s).
  await dispatcher.sweepStale(Date.now() + 600 * 1000);
  assert.equal(dispatcher.pendingCount(42), 1, 'must NOT requeue before the grace elapses');
  assert.equal(posts.length, 0, 'no requeue call yet');

  // Past the grace.
  await dispatcher.sweepStale(Date.now() + 700 * 1000);
  assert.equal(dispatcher.pendingCount(42), 0, 'the stale command must leave the outbox');
  assert.equal(posts.length, 1, 'exactly one requeue call');
  assert.equal(posts[0].endpoint, 'job_requeue', 'it must be requeued to the polling path');
  assert.equal(posts[0].payload.job_id, 777, 'the requeue must reference the canonical job_id');
});
